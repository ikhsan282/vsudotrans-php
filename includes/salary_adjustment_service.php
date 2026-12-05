<?php
/**
 * Layanan Modul Upah & Gaji Harian (`salary_adjustments` + `salary_adjustment_employees`):
 * - Lazy DDL idempoten dengan index penuh & foreign key ter-scope perusahaan.
 * - Auto-sync idempoten ke Buku Kas / Pengeluaran (`cash_transactions`, source_type='salary_adjustment').
 * - Enforcement periode Tutup Buku (`finance_assert_unlocked`) pada tambah/ubah/hapus.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/finance_sync.php';

function salary_adj_can_view(): bool
{
    return can('employees.view') || can('finance.view') || can('hr.view');
}

function salary_adj_can_manage(): bool
{
    return can('finance.manage') || can('employees.manage') || can('hr.manage');
}

function salary_adj_require_view(): void
{
    auth_check();
    if (!salary_adj_can_view()) {
        http_response_code(403);
        include __DIR__ . '/403.php';
        exit;
    }
}

function salary_adj_require_manage(): void
{
    auth_check();
    if (!salary_adj_can_manage()) {
        http_response_code(403);
        include __DIR__ . '/403.php';
        exit;
    }
}

function salary_adj_ensure_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    finance_ensure_schema();
    $db = db();

    $db->query(
        "CREATE TABLE IF NOT EXISTS `payroll_components` (
            `id` INT(11) NOT NULL AUTO_INCREMENT,
            `company_id` INT(11) NOT NULL,
            `code` VARCHAR(15) NOT NULL,
            `name` VARCHAR(100) NOT NULL,
            `is_active` TINYINT(1) NOT NULL DEFAULT 1,
            `note` VARCHAR(2000) DEFAULT NULL,
            `created_user` VARCHAR(255) DEFAULT NULL,
            `created_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `modified_user` VARCHAR(255) DEFAULT NULL,
            `modified_date` DATETIME DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_payroll_comp_code` (`company_id`, `code`),
            KEY `ix_payroll_comp_company` (`company_id`),
            CONSTRAINT `fk_payroll_comp_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $db->query(
        "CREATE TABLE IF NOT EXISTS `salary_adjustments` (
            `id` INT(11) NOT NULL AUTO_INCREMENT,
            `company_id` INT(11) NOT NULL,
            `document_number` VARCHAR(40) NOT NULL,
            `date` DATE NOT NULL,
            `payroll_component_id` INT(11) DEFAULT NULL,
            `component_name` VARCHAR(100) NOT NULL DEFAULT 'Upah Dasar Harian',
            `total_amount` DECIMAL(18,2) NOT NULL DEFAULT 0.00,
            `employee_count` INT(11) NOT NULL DEFAULT 0,
            `note` VARCHAR(2000) DEFAULT NULL,
            `proof_blob_path` VARCHAR(255) DEFAULT NULL,
            `created_user` VARCHAR(255) DEFAULT NULL,
            `created_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `modified_user` VARCHAR(255) DEFAULT NULL,
            `modified_date` DATETIME DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_sal_adj_doc` (`company_id`, `document_number`),
            KEY `ix_sal_adj_comp_date` (`company_id`, `date`),
            KEY `ix_sal_adj_payroll_comp` (`payroll_component_id`),
            CONSTRAINT `fk_sal_adj_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_sal_adj_payroll_comp` FOREIGN KEY (`payroll_component_id`) REFERENCES `payroll_components` (`id`) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $db->query(
        "CREATE TABLE IF NOT EXISTS `salary_adjustment_employees` (
            `id` INT(11) NOT NULL AUTO_INCREMENT,
            `salary_adjustment_id` INT(11) NOT NULL,
            `company_id` INT(11) NOT NULL,
            `employee_id` INT(11) NOT NULL,
            `amount` DECIMAL(18,2) NOT NULL DEFAULT 0.00,
            `note` VARCHAR(500) DEFAULT NULL,
            `created_user` VARCHAR(255) DEFAULT NULL,
            `created_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `modified_user` VARCHAR(255) DEFAULT NULL,
            `modified_date` DATETIME DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `ix_sae_adj` (`salary_adjustment_id`),
            KEY `ix_sae_comp_emp` (`company_id`, `employee_id`),
            CONSTRAINT `fk_sae_adj` FOREIGN KEY (`salary_adjustment_id`) REFERENCES `salary_adjustments` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_sae_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`id`) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $hasPcCol = $db->query("SHOW COLUMNS FROM `salary_adjustments` LIKE 'payroll_component_id'")->num_rows > 0;
    if (!$hasPcCol) {
        $db->query(
            "ALTER TABLE `salary_adjustments`
                ADD COLUMN `payroll_component_id` INT(11) DEFAULT NULL AFTER `date`,
                ADD KEY `ix_sal_adj_payroll_comp` (`payroll_component_id`),
                ADD CONSTRAINT `fk_sal_adj_payroll_comp` FOREIGN KEY (`payroll_component_id`) REFERENCES `payroll_components` (`id`) ON DELETE SET NULL"
        );
    }

    $nullRows = $db->query(
        'SELECT code, name, is_active, note FROM payroll_components WHERE company_id IS NULL ORDER BY id ASC'
    )->fetch_all(MYSQLI_ASSOC);
    $companyRows = $db->query('SELECT id FROM companies ORDER BY id ASC')->fetch_all(MYSQLI_ASSOC);
    $companyIds = array_map(static fn (array $r): int => (int) $r['id'], $companyRows);

    if ($nullRows) {
        foreach ($companyIds as $cid) {
            salary_adj_seed_company_components($cid, true, $nullRows);
        }
        $db->query(
            'UPDATE salary_adjustments sa
               JOIN payroll_components pc_old
                 ON pc_old.id = sa.payroll_component_id
                AND pc_old.company_id IS NULL
               JOIN payroll_components pc_new
                 ON pc_new.company_id = sa.company_id
                AND (LOWER(TRIM(pc_new.name)) = LOWER(TRIM(pc_old.name)) OR UPPER(pc_new.code) = UPPER(pc_old.code))
                SET sa.payroll_component_id = pc_new.id'
        );
        $db->query('DELETE FROM payroll_components WHERE company_id IS NULL');
    }

    foreach ($companyIds as $cid) {
        salary_adj_seed_company_components($cid, false);
    }

    // Backfill relasi payroll_component_id bila masih NULL strictly terhadap perusahaan terkait
    $db->query(
        'UPDATE salary_adjustments sa
           JOIN payroll_components pc
             ON pc.company_id = sa.company_id
            AND LOWER(TRIM(pc.name)) = LOWER(TRIM(sa.component_name))
            SET sa.payroll_component_id = pc.id
          WHERE sa.payroll_component_id IS NULL'
    );

    $colInfo = $db->query("SHOW COLUMNS FROM `payroll_components` LIKE 'company_id'")->fetch_assoc();
    if ($colInfo && strtoupper((string) ($colInfo['Null'] ?? '')) === 'YES') {
        $nullCount = (int) $db->query('SELECT COUNT(*) FROM payroll_components WHERE company_id IS NULL')->fetch_column();
        if ($nullCount === 0) {
            $db->query('ALTER TABLE `payroll_components` MODIFY COLUMN `company_id` INT(11) NOT NULL');
        }
    }
}

/**
 * Daftar komponen gaji bawaan untuk di-seed ke masing-masing perusahaan.
 *
 * @return array<int, array{0:string, 1:string}>
 */
function salary_adj_default_components(): array
{
    return [
        ['UPH', 'Upah Dasar Harian'],
        ['LMB', 'Lembur'],
        ['BNS', 'Bonus / Insentif'],
        ['TNJ', 'Tunjangan'],
    ];
}

/**
 * Seed komponen gaji bawaan per perusahaan secara idempoten (skip bila kode/nama sudah ada).
 *
 * @param array<int, array<string, mixed>> $extraDefaults
 */
function salary_adj_seed_company_components(int $companyId, bool $forceMerge = false, array $extraDefaults = []): void
{
    if ($companyId <= 0) {
        return;
    }
    $db = db();
    if (!$forceMerge) {
        $chkAny = $db->prepare('SELECT COUNT(*) FROM payroll_components WHERE company_id = ?');
        $chkAny->bind_param('i', $companyId);
        $chkAny->execute();
        $cnt = (int) $chkAny->get_result()->fetch_column();
        $chkAny->close();
        if ($cnt > 0) {
            return;
        }
    }

    $items = [];
    foreach ($extraDefaults as $row) {
        $items[] = [
            'code'      => (string) ($row['code'] ?? ''),
            'name'      => (string) ($row['name'] ?? ''),
            'is_active' => isset($row['is_active']) ? (int) $row['is_active'] : 1,
            'note'      => $row['note'] ?? null,
        ];
    }
    foreach (salary_adj_default_components() as [$code, $name]) {
        $items[] = [
            'code'      => $code,
            'name'      => $name,
            'is_active' => 1,
            'note'      => null,
        ];
    }

    $chk = $db->prepare(
        'SELECT id FROM payroll_components WHERE company_id = ? AND (UPPER(code) = UPPER(?) OR LOWER(TRIM(name)) = LOWER(TRIM(?))) LIMIT 1'
    );
    $ins = $db->prepare(
        "INSERT INTO payroll_components (company_id, code, name, is_active, note, created_user) VALUES (?, ?, ?, ?, ?, 'system')"
    );
    foreach ($items as $item) {
        $code = trim($item['code']);
        $name = trim($item['name']);
        if ($code === '' || $name === '') {
            continue;
        }
        $chk->bind_param('iss', $companyId, $code, $name);
        $chk->execute();
        $exists = $chk->get_result()->num_rows > 0;
        if (!$exists) {
            $isActive = $item['is_active'];
            $note = $item['note'] !== null ? (string) $item['note'] : null;
            $ins->bind_param('issis', $companyId, $code, $name, $isActive, $note);
            $ins->execute();
        }
    }
    $chk->close();
    $ins->close();
}

/**
 * Daftar Komponen Gaji untuk dropdown form milik perusahaan terkait.
 *
 * @return array<int, array{id:int, company_id:int, code:string, name:string, is_active:int}>
 */
function salary_adj_component_options(int $companyId, int $includeId = 0): array
{
    salary_adj_ensure_schema();
    salary_adj_seed_company_components($companyId);
    $st = db()->prepare(
        'SELECT id, company_id, code, name, is_active
           FROM payroll_components
          WHERE company_id = ?
            AND (is_active = 1 OR id = ?)
          ORDER BY code ASC, name ASC'
    );
    $st->bind_param('ii', $companyId, $includeId);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $byName = [];
    foreach ($rows as $r) {
        $key = mb_strtolower(trim((string) $r['name']), 'UTF-8');
        if (!isset($byName[$key]) || (int) $r['id'] === $includeId) {
            $byName[$key] = [
                'id'         => (int) $r['id'],
                'company_id' => (int) $r['company_id'],
                'code'       => (string) $r['code'],
                'name'       => (string) $r['name'],
                'is_active'  => (int) $r['is_active'],
            ];
        }
    }
    return array_values($byName);
}

/**
 * Validasi & resolve komponen gaji dari ID master atau fallback nama komponen.
 *
 * @return array{id:?int, name:string}
 */
function salary_adj_resolve_component(int $companyId, int $componentId, string $fallbackName = ''): array
{
    salary_adj_ensure_schema();
    salary_adj_seed_company_components($companyId);
    $db = db();

    if ($componentId > 0) {
        $st = $db->prepare('SELECT id, name FROM payroll_components WHERE id = ? AND company_id = ? LIMIT 1');
        $st->bind_param('ii', $componentId, $companyId);
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$row) {
            throw new InvalidArgumentException('Komponen gaji tidak valid untuk perusahaan ini.');
        }
        return ['id' => (int) $row['id'], 'name' => (string) $row['name']];
    }

    $cleanName = trim($fallbackName);
    if ($cleanName !== '') {
        $st = $db->prepare(
            'SELECT id, name
               FROM payroll_components
              WHERE company_id = ?
                AND LOWER(TRIM(name)) = LOWER(TRIM(?))
              ORDER BY id ASC
              LIMIT 1'
        );
        $st->bind_param('is', $companyId, $cleanName);
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        $st->close();
        if ($row) {
            return ['id' => (int) $row['id'], 'name' => (string) $row['name']];
        }
        return ['id' => null, 'name' => mb_substr($cleanName, 0, 100, 'UTF-8')];
    }

    $opts = salary_adj_component_options($companyId);
    if ($opts) {
        return ['id' => (int) $opts[0]['id'], 'name' => (string) $opts[0]['name']];
    }
    return ['id' => null, 'name' => 'Upah Dasar Harian'];
}

function salary_adj_next_doc_number(int $companyId, string $dateYmd): string
{
    salary_adj_ensure_schema();
    $cleanYmd = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateYmd) ? $dateYmd : date('Y-m-d');
    $prefix = 'GAJI-' . str_replace('-', '', $cleanYmd) . '-';
    $like = $prefix . '%';

    $st = db()->prepare(
        'SELECT document_number FROM salary_adjustments WHERE company_id = ? AND document_number LIKE ? ORDER BY document_number DESC LIMIT 1'
    );
    $st->bind_param('is', $companyId, $like);
    $st->execute();
    $last = (string) ($st->get_result()->fetch_column() ?: '');
    $st->close();

    $seq = 1;
    if ($last !== '' && preg_match('/-(\d+)$/', $last, $m)) {
        $seq = (int) $m[1] + 1;
    }

    $chk = db()->prepare('SELECT 1 FROM salary_adjustments WHERE company_id = ? AND document_number = ? LIMIT 1');
    for ($i = 0; $i < 100; $i++) {
        $candidate = $prefix . str_pad((string) ($seq + $i), 3, '0', STR_PAD_LEFT);
        $chk->bind_param('is', $companyId, $candidate);
        $chk->execute();
        if ($chk->get_result()->num_rows === 0) {
            $chk->close();
            return $candidate;
        }
    }
    $chk->close();
    return $prefix . strtoupper(bin2hex(random_bytes(2)));
}

function salary_adj_find(int $id, ?int $companyId = null): ?array
{
    salary_adj_ensure_schema();
    if ($id <= 0) {
        return null;
    }
    $sql = "SELECT sa.*, c.code AS company_code, c.name AS company_name,
                   ct.id AS cash_tx_id
              FROM salary_adjustments sa
              JOIN companies c ON c.id = sa.company_id
              LEFT JOIN cash_transactions ct ON ct.source_type = 'salary_adjustment' AND ct.source_id = sa.id AND ct.company_id = sa.company_id
             WHERE sa.id = ?";
    if ($companyId !== null && $companyId > 0) {
        $sql .= ' AND sa.company_id = ?';
        $st = db()->prepare($sql . ' LIMIT 1');
        $st->bind_param('ii', $id, $companyId);
    } else {
        $st = db()->prepare($sql . ' LIMIT 1');
        $st->bind_param('i', $id);
    }
    $st->execute();
    $row = $st->get_result()->fetch_assoc() ?: null;
    $st->close();
    return $row;
}

function salary_adj_lines(int $adjId, int $companyId): array
{
    salary_adj_ensure_schema();
    $st = db()->prepare(
        "SELECT sae.*, e.code AS emp_code, e.name AS emp_name,
                COALESCE(e.job_title, '') AS job_title,
                COALESCE(e.job_position, '') AS job_position
           FROM salary_adjustment_employees sae
           JOIN employees e ON e.id = sae.employee_id
          WHERE sae.salary_adjustment_id = ? AND sae.company_id = ?
          ORDER BY sae.id ASC"
    );
    $st->bind_param('ii', $adjId, $companyId);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return $rows;
}

function salary_adj_last_template(int $companyId): array
{
    salary_adj_ensure_schema();
    if ($companyId <= 0) {
        return [];
    }
    $st = db()->prepare('SELECT id FROM salary_adjustments WHERE company_id = ? ORDER BY date DESC, id DESC LIMIT 1');
    $st->bind_param('i', $companyId);
    $st->execute();
    $lastId = (int) ($st->get_result()->fetch_column() ?: 0);
    $st->close();
    if ($lastId <= 0) {
        return [];
    }
    return salary_adj_lines($lastId, $companyId);
}

function salary_adj_unsync_cash(int $adjId, int $companyId): void
{
    if ($adjId <= 0 || $companyId <= 0) {
        return;
    }
    salary_adj_ensure_schema();
    $st = db()->prepare("DELETE FROM cash_transactions WHERE company_id = ? AND source_type = 'salary_adjustment' AND source_id = ?");
    $st->bind_param('ii', $companyId, $adjId);
    $st->execute();
    $st->close();
}

function salary_adj_sync_to_cash(int $adjId, int $companyId, ?string $user = null): void
{
    if ($adjId <= 0 || $companyId <= 0) {
        return;
    }
    salary_adj_ensure_schema();
    finance_ensure_global_cash_categories($user ?? 'system');
    $db = db();

    $st = $db->prepare('SELECT * FROM salary_adjustments WHERE id = ? AND company_id = ? LIMIT 1');
    $st->bind_param('ii', $adjId, $companyId);
    $st->execute();
    $adj = $st->get_result()->fetch_assoc();
    $st->close();

    if (!$adj || round((float) ($adj['total_amount'] ?? 0), 2) <= 0.0) {
        salary_adj_unsync_cash($adjId, $companyId);
        return;
    }

    $amt  = round((float) $adj['total_amount'], 2);
    $dt   = (string) $adj['date'];
    $comp = trim((string) ($adj['component_name'] ?? 'Upah Dasar Harian')) ?: 'Upah Dasar Harian';
    $doc  = trim((string) ($adj['document_number'] ?? ('#' . $adjId)));
    $cnt  = (int) ($adj['employee_count'] ?? 0);
    $note = trim((string) ($adj['note'] ?? ''));
    $desc = "{$comp} ({$doc}) — {$cnt} karyawan" . ($note !== '' ? ' | ' . mb_substr($note, 0, 300, 'UTF-8') : '');
    $cat  = 'Biaya Gaji Karyawan';
    $usr  = trim((string) ($user ?? $adj['modified_user'] ?? $adj['created_user'] ?? 'system')) ?: 'system';

    $exSt = $db->prepare("SELECT id FROM cash_transactions WHERE company_id = ? AND source_type = 'salary_adjustment' AND source_id = ? ORDER BY id ASC");
    $exSt->bind_param('ii', $companyId, $adjId);
    $exSt->execute();
    $exRows = $exSt->get_result()->fetch_all(MYSQLI_ASSOC);
    $exSt->close();

    if ($exRows) {
        $keepId = (int) $exRows[0]['id'];
        $upd = $db->prepare(
            "UPDATE cash_transactions
                SET date = ?, direction = 'out', amount = ?, category = ?, description = ?, modified_user = ?, modified_date = NOW()
              WHERE id = ? AND company_id = ?"
        );
        $upd->bind_param('sdsssii', $dt, $amt, $cat, $desc, $usr, $keepId, $companyId);
        $upd->execute();
        $upd->close();

        if (count($exRows) > 1) {
            for ($i = 1; $i < count($exRows); $i++) {
                $dupId = (int) $exRows[$i]['id'];
                $del = $db->prepare('DELETE FROM cash_transactions WHERE id = ? AND company_id = ?');
                $del->bind_param('ii', $dupId, $companyId);
                $del->execute();
                $del->close();
            }
        }
    } else {
        $ins = $db->prepare(
            "INSERT INTO cash_transactions
                (company_id, date, direction, amount, category, description, source_type, source_id, created_user, created_date)
             VALUES (?, ?, 'out', ?, ?, ?, 'salary_adjustment', ?, ?, ?)"
        );
        $cd = (string) ($adj['created_date'] ?? date('Y-m-d H:i:s'));
        $ins->bind_param('isdssiss', $companyId, $dt, $amt, $cat, $desc, $adjId, $usr, $cd);
        $ins->execute();
        $ins->close();
    }
}

/**
 * Simpan atau ubah dokumen Upah & Gaji Harian beserta rincian per karyawan + sinkron otomatis ke Buku Kas.
 *
 * @param array{date:string, component_name?:string, document_number?:string, note?:string} $header
 * @param array<int, array{employee_id:int, amount:float, note?:string}> $lines
 */
function salary_adj_save(int $companyId, ?int $adjId, array $header, array $lines, string $user): int
{
    salary_adj_ensure_schema();
    if ($companyId <= 0) {
        throw new InvalidArgumentException('Perusahaan wajib dipilih.');
    }

    $date = trim((string) ($header['date'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        throw new InvalidArgumentException('Tanggal upah tidak valid (wajib YYYY-MM-DD).');
    }
    finance_assert_unlocked($companyId, $date, 'Upah & Gaji Harian');

    $existing = null;
    if ($adjId !== null && $adjId > 0) {
        $existing = salary_adj_find($adjId, $companyId);
        if (!$existing) {
            throw new RuntimeException('Dokumen upah harian tidak ditemukan.');
        }
        if ((string) $existing['date'] !== $date) {
            finance_assert_unlocked($companyId, (string) $existing['date'], 'Upah & Gaji Harian');
        }
    }

    $compInfo      = salary_adj_resolve_component(
        $companyId,
        (int) ($header['payroll_component_id'] ?? 0),
        trim((string) ($header['component_name'] ?? ''))
    );
    $payrollCompId = $compInfo['id'];
    $component     = mb_substr($compInfo['name'], 0, 100, 'UTF-8');
    $note      = trim((string) ($header['note'] ?? ''));
    $noteOrNull = $note === '' ? null : mb_substr($note, 0, 2000, 'UTF-8');

    $cleanLines = [];
    $empIds = [];
    foreach ($lines as $ln) {
        $eid = (int) ($ln['employee_id'] ?? 0);
        $amt = round((float) ($ln['amount'] ?? 0), 2);
        $lnNote = trim((string) ($ln['note'] ?? ''));
        if ($eid <= 0 && $amt <= 0) {
            continue;
        }
        if ($eid <= 0) {
            throw new InvalidArgumentException('Setiap baris rincian wajib memilih karyawan.');
        }
        if ($amt <= 0) {
            throw new InvalidArgumentException('Nominal upah karyawan harus lebih besar dari 0.');
        }
        $cleanLines[] = [
            'employee_id' => $eid,
            'amount'      => $amt,
            'note'        => $lnNote === '' ? null : mb_substr($lnNote, 0, 500, 'UTF-8'),
        ];
        $empIds[$eid] = true;
    }

    if (!$cleanLines) {
        throw new InvalidArgumentException('Minimal masukkan 1 baris rincian karyawan dengan nominal > 0.');
    }

    $db = db();
    // Validasi seluruh employee_id milik company_id
    $idList = array_keys($empIds);
    $ph = implode(',', array_fill(0, count($idList), '?'));
    $stEmp = $db->prepare("SELECT id FROM employees WHERE company_id = ? AND id IN ({$ph})");
    $stEmp->bind_param('i' . str_repeat('i', count($idList)), $companyId, ...$idList);
    $stEmp->execute();
    $validIds = array_column($stEmp->get_result()->fetch_all(MYSQLI_ASSOC), 'id');
    $stEmp->close();
    $validSet = array_flip(array_map('intval', $validIds));
    foreach ($idList as $eid) {
        if (!isset($validSet[$eid])) {
            throw new InvalidArgumentException("Karyawan #{$eid} tidak terdaftar pada perusahaan ini.");
        }
    }

    $docNo = trim((string) ($header['document_number'] ?? ''));
    if ($docNo === '') {
        $docNo = $existing ? (string) $existing['document_number'] : salary_adj_next_doc_number($companyId, $date);
    } else {
        $docNo = mb_substr($docNo, 0, 40, 'UTF-8');
        $chkDoc = $db->prepare('SELECT id FROM salary_adjustments WHERE company_id = ? AND document_number = ? AND id != ? LIMIT 1');
        $curIdForChk = (int) ($adjId ?? 0);
        $chkDoc->bind_param('isi', $companyId, $docNo, $curIdForChk);
        $chkDoc->execute();
        if ($chkDoc->get_result()->num_rows > 0) {
            $chkDoc->close();
            throw new InvalidArgumentException("Nomor dokumen '{$docNo}' sudah digunakan pada perusahaan ini.");
        }
        $chkDoc->close();
    }

    $totalAmount = 0.0;
    foreach ($cleanLines as $cl) {
        $totalAmount += $cl['amount'];
    }
    $totalAmount = round($totalAmount, 2);
    $empCount = count($cleanLines);

    $db->begin_transaction();
    try {
        if ($existing) {
            $id = (int) $existing['id'];
            $stUp = $db->prepare(
                'UPDATE salary_adjustments
                    SET document_number = ?, date = ?, payroll_component_id = ?, component_name = ?, total_amount = ?, employee_count = ?, note = ?, modified_user = ?, modified_date = NOW()
                  WHERE id = ? AND company_id = ?'
            );
            $stUp->bind_param('ssisdisssi', $docNo, $date, $payrollCompId, $component, $totalAmount, $empCount, $noteOrNull, $user, $id, $companyId);
            $stUp->execute();
            $stUp->close();

            $stDel = $db->prepare('DELETE FROM salary_adjustment_employees WHERE salary_adjustment_id = ? AND company_id = ?');
            $stDel->bind_param('ii', $id, $companyId);
            $stDel->execute();
            $stDel->close();
        } else {
            $stIn = $db->prepare(
                'INSERT INTO salary_adjustments (company_id, document_number, date, payroll_component_id, component_name, total_amount, employee_count, note, created_user)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stIn->bind_param('issisdiss', $companyId, $docNo, $date, $payrollCompId, $component, $totalAmount, $empCount, $noteOrNull, $user);
            $stIn->execute();
            $id = (int) $db->insert_id;
            $stIn->close();
        }

        $stLn = $db->prepare(
            'INSERT INTO salary_adjustment_employees (salary_adjustment_id, company_id, employee_id, amount, note, created_user)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        foreach ($cleanLines as $cl) {
            $stLn->bind_param('iiidss', $id, $companyId, $cl['employee_id'], $cl['amount'], $cl['note'], $user);
            $stLn->execute();
        }
        $stLn->close();

        salary_adj_sync_to_cash($id, $companyId, $user);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }

    audit(
        $existing ? 'hr.salary_adj.update' : 'hr.salary_adj.create',
        ($existing ? 'Ubah' : 'Catat') . " upah harian {$docNo} ({$date}, {$empCount} karyawan, Rp " . number_format($totalAmount, 0, ',', '.') . ')'
    );
    return $id;
}

function salary_adj_delete(int $adjId, int $companyId, string $user): bool
{
    salary_adj_ensure_schema();
    $row = salary_adj_find($adjId, $companyId);
    if (!$row) {
        return false;
    }
    finance_assert_unlocked($companyId, (string) $row['date'], 'Hapus Upah & Gaji Harian');

    $db = db();
    $db->begin_transaction();
    try {
        salary_adj_unsync_cash($adjId, $companyId);
        $st = $db->prepare('DELETE FROM salary_adjustments WHERE id = ? AND company_id = ?');
        $st->bind_param('ii', $adjId, $companyId);
        $st->execute();
        $affected = $st->affected_rows;
        $st->close();
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }

    if ($affected > 0) {
        audit('hr.salary_adj.delete', "Hapus upah harian {$row['document_number']} ({$row['date']}) Rp " . number_format((float) $row['total_amount'], 0, ',', '.'));
    }
    return $affected > 0;
}
