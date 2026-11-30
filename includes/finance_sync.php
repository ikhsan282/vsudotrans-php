<?php
/**
 * Sinkronisasi & master data terpusat modul Keuangan:
 * - Lazy schema ensure (`cash_transactions.source_type/source_id`, `payment_methods.is_cash`, hapus skema lama `cash_accounts`).
 * - Provisioning Metode Pembayaran standar global.
 * - Auto-sync idempoten pembayaran Booking/Invoice/QRIS ke Buku Kas (`cash_transactions`).
 */

require_once __DIR__ . '/../config/config.php';

/**
 * Pastikan kolom linkage sinkronisasi pada `cash_transactions` & `payment_methods` tersedia,
 * serta hapus kolom/tabel `cash_accounts` bila masih tersisa dari versi lama.
 * Aman dipanggil berulang; memakai guard static + session.
 */
function finance_ensure_schema(): void
{
    static $checked = false;
    $hasSess = session_status() === PHP_SESSION_ACTIVE;
    if ($checked || ($hasSess && !empty($_SESSION['_vst_schema_fin_v13']))) {
        $checked = true;
        return;
    }
    $checked = true;
    $db = db();

    $txCols = [];
    $res = $db->query('SHOW COLUMNS FROM `cash_transactions`');
    if ($res) {
        while ($c = $res->fetch_assoc()) {
            $txCols[(string) $c['Field']] = true;
        }
    }
    if (!empty($txCols['cash_account_id'])) {
        $accIdx = $db->query("SHOW INDEX FROM `cash_transactions` WHERE Key_name = 'ix_cashtx_account'");
        if ($accIdx && $accIdx->num_rows > 0) {
            $db->query('ALTER TABLE `cash_transactions` DROP INDEX `ix_cashtx_account`');
        }
        $db->query('ALTER TABLE `cash_transactions` DROP COLUMN `cash_account_id`');
    }
    $vehIdxRes = $db->query("SHOW INDEX FROM `cash_transactions` WHERE Key_name = 'ix_cashtx_vehicle'");
    if ($vehIdxRes && $vehIdxRes->num_rows > 0) {
        $db->query('ALTER TABLE `cash_transactions` DROP INDEX `ix_cashtx_vehicle`');
    }
    if (!empty($txCols['vehicle_id'])) {
        $db->query('ALTER TABLE `cash_transactions` DROP COLUMN `vehicle_id`');
    }
    if (!empty($txCols['payment_method_id'])) {
        $db->query('ALTER TABLE `cash_transactions` DROP COLUMN `payment_method_id`');
    }
    if (empty($txCols['source_type'])) {
        $db->query("ALTER TABLE `cash_transactions` ADD COLUMN `source_type` VARCHAR(30) DEFAULT NULL COMMENT 'booking_payment|crew_commission|NULL=manual' AFTER `description`");
    }
    if (empty($txCols['source_id'])) {
        $db->query("ALTER TABLE `cash_transactions` ADD COLUMN `source_id` INT(11) DEFAULT NULL COMMENT 'id booking_cost_lines' AFTER `source_type`");
    }
    if (empty($txCols['proof_blob_path'])) {
        $db->query("ALTER TABLE `cash_transactions` ADD COLUMN `proof_blob_path` VARCHAR(255) DEFAULT NULL COMMENT 'path berkas bukti struk/nota di Azure Blob Storage' AFTER `source_id`");
    }
    $idxRes = $db->query("SHOW INDEX FROM `cash_transactions` WHERE Key_name = 'ix_cashtx_source'");
    if ($idxRes && $idxRes->num_rows === 0) {
        $db->query('ALTER TABLE `cash_transactions` ADD KEY `ix_cashtx_source` (`source_type`, `source_id`)');
    }

    $bclIdxRes = $db->query("SHOW INDEX FROM `booking_cost_lines` WHERE Key_name = 'ix_bcl_paid_tx'");
    if ($bclIdxRes && $bclIdxRes->num_rows > 0) {
        $db->query('ALTER TABLE `booking_cost_lines` DROP INDEX `ix_bcl_paid_tx`');
    }
    $bclCols = [];
    $bclRes = $db->query('SHOW COLUMNS FROM `booking_cost_lines`');
    if ($bclRes) {
        while ($c = $bclRes->fetch_assoc()) {
            $bclCols[(string) $c['Field']] = true;
        }
    }
    if (!empty($bclCols['paid_cash_tx_id'])) {
        $db->query('ALTER TABLE `booking_cost_lines` DROP COLUMN `paid_cash_tx_id`');
    }
    if (!empty($bclCols['paid_at'])) {
        $db->query('ALTER TABLE `booking_cost_lines` DROP COLUMN `paid_at`');
    }

    $pmCols = [];
    $pmRes = $db->query('SHOW COLUMNS FROM `payment_methods`');
    if ($pmRes) {
        while ($c = $pmRes->fetch_assoc()) {
            $pmCols[(string) $c['Field']] = true;
        }
    }
    if (empty($pmCols['is_cash'])) {
        $db->query("ALTER TABLE `payment_methods` ADD COLUMN `is_cash` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=kas tunai, 0=bank/non-tunai' AFTER `auto_verify`");
        $db->query("UPDATE `payment_methods` SET is_cash = 1 WHERE UPPER(code) IN ('TUNAI','CASH') OR LOWER(name) LIKE '%tunai%'");
    }

    $db->query('DROP TABLE IF EXISTS `cash_accounts`');

    $db->query("CREATE TABLE IF NOT EXISTS `cash_categories` (
        `id` INT(11) NOT NULL AUTO_INCREMENT,
        `company_id` INT(11) DEFAULT NULL COMMENT 'NULL = berlaku semua perusahaan',
        `code` VARCHAR(15) NOT NULL,
        `name` VARCHAR(50) NOT NULL,
        `direction` ENUM('in','out') NOT NULL DEFAULT 'out' COMMENT 'in=Pemasukan, out=Pengeluaran',
        `sort_order` INT(11) NOT NULL DEFAULT 0,
        `is_active` TINYINT(1) NOT NULL DEFAULT 1,
        `note` VARCHAR(2000) DEFAULT NULL,
        `created_user` VARCHAR(255) DEFAULT NULL,
        `created_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `modified_user` VARCHAR(255) DEFAULT NULL,
        `modified_date` DATETIME DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_cash_categories_code` (`company_id`, `code`),
        KEY `ix_cash_categories_company_dir` (`company_id`, `direction`, `is_active`, `sort_order`),
        CONSTRAINT `fk_cash_categories_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $dirColRes = $db->query("SHOW COLUMNS FROM `cash_categories` LIKE 'direction'");
    $dirCol    = $dirColRes ? $dirColRes->fetch_assoc() : null;
    if ($dirCol && str_contains((string) ($dirCol['Type'] ?? ''), 'both')) {
        $db->query("UPDATE `cash_categories` SET `direction` = 'out' WHERE `direction` = 'both'");
        $db->query("ALTER TABLE `cash_categories` MODIFY COLUMN `direction` ENUM('in','out') NOT NULL DEFAULT 'out' COMMENT 'in=Pemasukan, out=Pengeluaran'");
    }

    $db->query(
        "DELETE cc FROM `cash_categories` cc
          WHERE cc.company_id IS NULL
            AND cc.code IN ('CRPAY','STMOD','PLPTG','KMBGH','RFNDR','TOLPK','SRVARM','KMKRU','SWUTL','OPATK','PJARM')
            AND NOT EXISTS (SELECT 1 FROM `cash_transactions` ct WHERE ct.category = cc.name)"
    );
    $sortFix = [
        'PDTRV'   => 10,
        'PDRNT'   => 20,
        'CROPGK'  => 30,
        'PMSL'    => 40,
        'CROKARY' => 50,
        'BBM'     => 60,
        'PGSP'    => 70,
        'GJKRY'   => 80,
        'PGSL'    => 90,
    ];
    $stSortFix = $db->prepare('UPDATE `cash_categories` SET `sort_order` = ? WHERE `company_id` IS NULL AND `code` = ?');
    foreach ($sortFix as $sCode => $sOrd) {
        $stSortFix->bind_param('is', $sOrd, $sCode);
        $stSortFix->execute();
    }
    $stSortFix->close();

    $db->query("UPDATE `cash_categories` SET `name` = 'Biaya Komisi Karyawan', `note` = 'Biaya komisi karyawan / sopir & kru' WHERE `company_id` IS NULL AND `code` = 'CROKARY' AND `name` = 'Biaya Komisi Karyawan & BBM'");
    $db->query("UPDATE `cash_transactions` SET `category` = 'Biaya Komisi Karyawan' WHERE `category` = 'Biaya Komisi Karyawan & BBM'");
    // Pola B Keuangan: komisi kru dicatat sebagai hak di booking & Laporan Driver,
    // tidak lagi otomatis memotong Buku Kas sebelum dibayarkan manual di Pengeluaran.
    $db->query("DELETE FROM `cash_transactions` WHERE `source_type` = 'crew_commission'");

    // Paket 2: pastikan index SARGable & covering tersedia tanpa mengubah fungsionalitas.
    $ensureIdx = static function (mysqli $conn, string $table, string $keyName, string $colsSql): void {
        $chk = $conn->query("SHOW INDEX FROM `{$table}` WHERE Key_name = '{$keyName}'");
        if ($chk && $chk->num_rows === 0) {
            try {
                $conn->query("ALTER TABLE `{$table}` ADD KEY `{$keyName}` ({$colsSql})");
            } catch (Throwable $e) {
                error_log("Index ensure {$table}.{$keyName}: " . $e->getMessage());
            }
        }
    };
    $dropRedundantIdx = static function (mysqli $conn, string $table, string $keyName): void {
        $chk = $conn->query("SHOW INDEX FROM `{$table}` WHERE Key_name = '{$keyName}'");
        if ($chk && $chk->num_rows > 0) {
            try {
                $conn->query("ALTER TABLE `{$table}` DROP INDEX `{$keyName}`");
            } catch (Throwable $e) {
                error_log("Index drop {$table}.{$keyName}: " . $e->getMessage());
            }
        }
    };
    $ensureIdx($db, 'booking_status_history', 'ix_bsh_latest', '`booking_type`, `booking_id`, `changed_at`, `id`, `to_status`');
    $ensureIdx($db, 'booking_cost_lines', 'ix_bcl_company_created', '`company_id`, `created_date`');
    $ensureIdx($db, 'booking_cost_lines', 'ix_bcl_created', '`created_date`');
    $ensureIdx($db, 'rental_car_bookings', 'ix_rental_start_date', '`start_date`');
    $ensureIdx($db, 'trip_assignments', 'ix_ta_company_started', '`company_id`, `started_at`, `booking_type`, `employee_id`');
    $ensureIdx($db, 'trip_assignments', 'ix_ta_started', '`started_at`');
    $dropRedundantIdx($db, 'travel_ticket_bookings', 'ix_travel_bookings_company');
    $dropRedundantIdx($db, 'rental_car_bookings', 'ix_rental_bookings_company');

    // Paket 3: tracking pencairan komisi sopir (Alternatif 1) & Tutup Buku Bulanan (Period Lock)
    $bclCols2Res = $db->query('SHOW COLUMNS FROM `booking_cost_lines`');
    $bclCols2 = [];
    if ($bclCols2Res) {
        while ($c = $bclCols2Res->fetch_assoc()) {
            $bclCols2[(string) $c['Field']] = true;
        }
    }
    if (empty($bclCols2['commission_cash_tx_id'])) {
        $db->query("ALTER TABLE `booking_cost_lines` ADD COLUMN `commission_cash_tx_id` INT(11) DEFAULT NULL COMMENT 'id cash_transactions saat komisi kru dicairkan' AFTER `premi_amount`");
    }
    $ensureIdx($db, 'booking_cost_lines', 'ix_bcl_comm_tx', '`commission_cash_tx_id`');

    $compColsRes = $db->query('SHOW COLUMNS FROM `companies`');
    $compCols = [];
    if ($compColsRes) {
        while ($c = $compColsRes->fetch_assoc()) {
            $compCols[(string) $c['Field']] = true;
        }
    }
    if (empty($compCols['finance_lock_date'])) {
        $db->query("ALTER TABLE `companies` ADD COLUMN `finance_lock_date` DATE DEFAULT NULL COMMENT 'Tutup buku: transaksi & booking <= tanggal ini terkunci' AFTER `bot_phone`");
    }
    if (empty($compCols['finance_lock_note'])) {
        $db->query("ALTER TABLE `companies` ADD COLUMN `finance_lock_note` VARCHAR(255) DEFAULT NULL AFTER `finance_lock_date`");
    }
    if (empty($compCols['finance_lock_by'])) {
        $db->query("ALTER TABLE `companies` ADD COLUMN `finance_lock_by` VARCHAR(100) DEFAULT NULL AFTER `finance_lock_note`");
    }
    if (empty($compCols['finance_lock_at'])) {
        $db->query("ALTER TABLE `companies` ADD COLUMN `finance_lock_at` DATETIME DEFAULT NULL AFTER `finance_lock_by`");
    }

    if ($hasSess) {
        $_SESSION['_vst_schema_fin_v13'] = 1;
    }
    finance_ensure_global_cash_categories();
    finance_backfill_booking_bbm_to_cash();
}

/** Cache in-memory info Tutup Buku per company_id agar tidak query berulang dalam 1 request. */
function finance_lock_cache_clear(?int $companyId = null): void
{
    $GLOBALS['_vst_fin_lock_cache'] ??= [];
    if ($companyId === null) {
        $GLOBALS['_vst_fin_lock_cache'] = [];
    } else {
        unset($GLOBALS['_vst_fin_lock_cache'][$companyId]);
    }
}

/** Ambil informasi Tutup Buku Bulanan milik perusahaan. */
function finance_lock_info(int $companyId): array
{
    if ($companyId <= 0) {
        return ['lock_date' => null, 'lock_note' => null, 'lock_by' => null, 'lock_at' => null];
    }
    finance_ensure_schema();
    $GLOBALS['_vst_fin_lock_cache'] ??= [];
    if (isset($GLOBALS['_vst_fin_lock_cache'][$companyId])) {
        return $GLOBALS['_vst_fin_lock_cache'][$companyId];
    }
    $st = db()->prepare('SELECT finance_lock_date, finance_lock_note, finance_lock_by, finance_lock_at FROM companies WHERE id = ? LIMIT 1');
    $st->bind_param('i', $companyId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc() ?: null;
    $st->close();
    $info = [
        'lock_date' => !empty($row['finance_lock_date']) ? substr((string) $row['finance_lock_date'], 0, 10) : null,
        'lock_note' => $row['finance_lock_note'] ?? null,
        'lock_by'   => $row['finance_lock_by'] ?? null,
        'lock_at'   => $row['finance_lock_at'] ?? null,
    ];
    $GLOBALS['_vst_fin_lock_cache'][$companyId] = $info;
    return $info;
}

/** Cek apakah tanggal YYYY-MM-DD (atau datetime) termasuk periode Tutup Buku perusahaan. */
function finance_is_date_locked(int $companyId, ?string $dateYmd): bool
{
    $info = finance_lock_info($companyId);
    $lockDate = $info['lock_date'] ?? null;
    if ($lockDate === null || $lockDate === '') {
        return false;
    }
    $d = substr(trim((string) $dateYmd), 0, 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
        return false;
    }
    return $d <= $lockDate;
}

/** Lempar RuntimeException bila tanggal berada di dalam periode Tutup Buku perusahaan. */
function finance_assert_unlocked(int $companyId, ?string $dateYmd, string $context = 'Transaksi'): void
{
    if (!finance_is_date_locked($companyId, $dateYmd)) {
        return;
    }
    $info     = finance_lock_info($companyId);
    $lockDate = (string) ($info['lock_date'] ?? '');
    $d        = substr(trim((string) $dateYmd), 0, 10);
    $lockLbl  = function_exists('tanggal_indo') ? tanggal_indo($lockDate) : $lockDate;
    $dateLbl  = function_exists('tanggal_indo') ? tanggal_indo($d) : $d;
    throw new RuntimeException(
        "Periode s/d {$lockLbl} sudah Tutup Buku. {$context} pada tanggal {$dateLbl} tidak dapat diubah. Buka kunci Tutup Buku terlebih dahulu bila diperlukan revisi."
    );
}

/** Atur atau buka kunci tanggal Tutup Buku Bulanan perusahaan (`$lockDate = null` untuk membuka kunci). */
function finance_set_lock_date(int $companyId, ?string $lockDate, string $note = '', ?string $user = null): void
{
    if ($companyId <= 0) {
        throw new InvalidArgumentException('Perusahaan wajib dipilih.');
    }
    finance_ensure_schema();
    $cleanDate = $lockDate !== null ? trim($lockDate) : '';
    if ($cleanDate === '') {
        $cleanDate = null;
    } else {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $cleanDate)
            || !checkdate((int) substr($cleanDate, 5, 2), (int) substr($cleanDate, 8, 2), (int) substr($cleanDate, 0, 4))) {
            throw new InvalidArgumentException('Format tanggal Tutup Buku harus YYYY-MM-DD yang valid.');
        }
    }

    $cleanNote = trim($note);
    $noteOrNull = $cleanNote === '' ? null : mb_substr($cleanNote, 0, 255);
    $byOrNull   = ($user !== null && trim($user) !== '') ? mb_substr(trim($user), 0, 100) : null;

    if ($cleanDate === null) {
        $st = db()->prepare('UPDATE companies SET finance_lock_date = NULL, finance_lock_note = ?, finance_lock_by = ?, finance_lock_at = NOW() WHERE id = ?');
        $st->bind_param('ssi', $noteOrNull, $byOrNull, $companyId);
        $st->execute();
        $st->close();
        finance_lock_cache_clear($companyId);
        audit('finance.period_unlock', "Buka kunci Tutup Buku perusahaan #{$companyId}" . ($noteOrNull ? " ({$noteOrNull})" : ''));
        return;
    }

    $st = db()->prepare('UPDATE companies SET finance_lock_date = ?, finance_lock_note = ?, finance_lock_by = ?, finance_lock_at = NOW() WHERE id = ?');
    $st->bind_param('sssi', $cleanDate, $noteOrNull, $byOrNull, $companyId);
    $st->execute();
    $st->close();
    finance_lock_cache_clear($companyId);
    audit('finance.period_lock', "Tutup Buku perusahaan #{$companyId} s/d {$cleanDate}" . ($noteOrNull ? " ({$noteOrNull})" : ''));
}

/** Render banner info Tutup Buku aktif untuk halaman Keuangan/Laporan. */
function finance_lock_banner_html(int $companyId, bool $showManageLink = true): string
{
    $info = finance_lock_info($companyId);
    if (empty($info['lock_date'])) {
        return '';
    }
    $lbl  = function_exists('tanggal_indo') ? tanggal_indo((string) $info['lock_date']) : (string) $info['lock_date'];
    $note = trim((string) ($info['lock_note'] ?? ''));
    $by   = trim((string) ($info['lock_by'] ?? ''));
    $meta = [];
    if ($note !== '') {
        $meta[] = $note;
    }
    if ($by !== '') {
        $meta[] = 'oleh ' . $by;
    }
    $linkHtml = '';
    if ($showManageLink && function_exists('can') && can('finance.view')) {
        $linkHtml = '<a class="btn btn-sm btn-outline-warning text-dark py-0 px-2 text-nowrap" href="' . e(APP_URL . '/pages/reports/finance.php') . '"><i class="bi bi-lock-fill me-1"></i>Kelola Tutup Buku</a>';
    }
    return '<div class="alert alert-warning py-2 px-3 small mb-3 d-flex flex-wrap align-items-center justify-content-between gap-2">'
        . '<div><i class="bi bi-shield-lock-fill me-1"></i><strong>Tutup Buku Aktif s/d ' . e($lbl) . '</strong>'
        . ($meta ? ' <span class="text-muted">(' . e(implode(' · ', $meta)) . ')</span>' : '')
        . ' — transaksi kas &amp; perubahan booking s/d tanggal ini terkunci.</div>'
        . $linkHtml
        . '</div>';
}

/** Lepas status "Sudah Dibayar" pada baris komisi booking saat transaksi pengeluaran terkait dihapus. */
function finance_unlock_commission_lines(int $cashTxId, int $companyId): int
{
    if ($cashTxId <= 0 || $companyId <= 0) {
        return 0;
    }
    finance_ensure_schema();
    $st = db()->prepare('UPDATE booking_cost_lines SET commission_cash_tx_id = NULL WHERE company_id = ? AND commission_cash_tx_id = ?');
    $st->bind_param('ii', $companyId, $cashTxId);
    $st->execute();
    $affected = $st->affected_rows;
    $st->close();
    return max(0, $affected);
}

/** Hitung jumlah baris komisi tertaut per cash_transactions.id secara batch (anti N+1). */
function finance_cash_tx_commission_counts(array $txIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $txIds), static fn(int $v): bool => $v > 0)));
    if (!$ids) {
        return [];
    }
    finance_ensure_schema();
    $ph  = implode(',', array_fill(0, count($ids), '?'));
    $st  = db()->prepare("SELECT commission_cash_tx_id, COUNT(*) AS cnt FROM booking_cost_lines WHERE commission_cash_tx_id IN ({$ph}) GROUP BY commission_cash_tx_id");
    $typ = str_repeat('i', count($ids));
    $st->bind_param($typ, ...$ids);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    $map = [];
    foreach ($rows as $r) {
        $map[(int) $r['commission_cash_tx_id']] = (int) $r['cnt'];
    }
    return $map;
}

/**
 * Pastikan master Kategori Kas standar global (`company_id IS NULL`) tersedia & idempoten:
 * 9 kategori inti (4 Pemasukan + 5 Pengeluaran).
 */
function finance_ensure_global_cash_categories(?string $user = 'system'): void
{
    static $seeded = false;
    if ($seeded) {
        return;
    }
    $seeded = true;
    finance_ensure_schema();
    $db = db();

    $defaults = [
        // Pemasukan
        ['code' => 'PDTRV',   'name' => 'Pendapatan Travel',           'direction' => 'in',  'sort' => 10, 'note' => 'Pemasukan tiket / charter travel'],
        ['code' => 'PDRNT',   'name' => 'Pendapatan Rental',           'direction' => 'in',  'sort' => 20, 'note' => 'Pemasukan sewa kendaraan'],
        ['code' => 'PDWST',   'name' => 'Pendapatan Paket Wisata',     'direction' => 'in',  'sort' => 25, 'note' => 'Pemasukan paket wisata (private trip, open trip & overland)'],
        ['code' => 'CROPGK',  'name' => 'Pengembalian Gaji Karyawan',  'direction' => 'in',  'sort' => 30, 'note' => 'Pengembalian gaji karyawan'],
        ['code' => 'PMSL',    'name' => 'Pemasukan Lainnya',           'direction' => 'in',  'sort' => 40, 'note' => 'Pemasukan lain-lain'],
        // Pengeluaran
        ['code' => 'CROKARY', 'name' => 'Biaya Komisi Karyawan',       'direction' => 'out', 'sort' => 50, 'note' => 'Biaya komisi karyawan / sopir & kru'],
        ['code' => 'BBM',     'name' => 'BBM',                         'direction' => 'out', 'sort' => 60, 'note' => 'BBM / solar / bensin'],
        ['code' => 'HPPWST',  'name' => 'Biaya HPP & Mitra Wisata',    'direction' => 'out', 'sort' => 65, 'note' => 'Pembayaran modal mitra / HPP operasional paket wisata'],
        ['code' => 'PGSP',    'name' => 'Pengeluaran Sparepart',       'direction' => 'out', 'sort' => 70, 'note' => 'Pembelian sparepart & perawatan armada'],
        ['code' => 'GJKRY',   'name' => 'Biaya Gaji Karyawan',         'direction' => 'out', 'sort' => 80, 'note' => 'Biaya gaji, tunjangan & bonus karyawan'],
        ['code' => 'PGSL',    'name' => 'Pengeluaran Lainnya',         'direction' => 'out', 'sort' => 90, 'note' => 'Pengeluaran lain-lain'],
    ];

    $sel = $db->prepare('SELECT id FROM cash_categories WHERE company_id IS NULL AND code = ? LIMIT 1');
    $ins = $db->prepare('INSERT INTO cash_categories (company_id, code, name, direction, sort_order, is_active, note, created_user) VALUES (NULL, ?, ?, ?, ?, 1, ?, ?)');
    foreach ($defaults as $c) {
        $sel->bind_param('s', $c['code']);
        $sel->execute();
        $found = $sel->get_result()->fetch_assoc();
        if (!$found) {
            $ins->bind_param('sssiss', $c['code'], $c['name'], $c['direction'], $c['sort'], $c['note'], $user);
            $ins->execute();
        }
    }
    $sel->close();
    $ins->close();
}

/**
 * Pastikan metode pembayaran standar global (`company_id IS NULL`) tersedia & idempoten.
 * Catatan: UNIQUE(company_id, code) pada MySQL mengizinkan duplicate NULL, sehingga dicek eksplisit.
 */
function finance_ensure_global_payment_methods(?string $user = 'system'): void
{
    finance_ensure_schema();
    $db = db();
    $existingCnt = (int) ($db->query('SELECT COUNT(*) FROM payment_methods')->fetch_row()[0] ?? 0);
    if ($existingCnt > 0) {
        return;
    }
    $defaults = [
        ['code' => 'TUNAI',    'name' => 'Tunai / Cash',             'is_cash' => 1, 'sort' => 10, 'instr' => 'Pembayaran tunai diterima langsung oleh kasir/sopir dan dicatat ke Kas Tunai.'],
        ['code' => 'TRANSFER', 'name' => 'Transfer Bank',            'is_cash' => 0, 'sort' => 20, 'instr' => 'Transfer ke rekening bank utama perusahaan.'],
        ['code' => 'QRIS',     'name' => 'QRIS Statis / Manual',     'is_cash' => 0, 'sort' => 30, 'instr' => 'Scan QRIS toko/perusahaan lalu lampirkan bukti pembayaran.'],
        ['code' => 'EDC',      'name' => 'EDC / Kartu Debit-Kredit', 'is_cash' => 0, 'sort' => 40, 'instr' => 'Pembayaran melalui mesin EDC / kartu debit atau kredit.'],
    ];

    $sel = $db->prepare('SELECT id FROM payment_methods WHERE company_id IS NULL AND code = ? LIMIT 1');
    $ins = $db->prepare('INSERT INTO payment_methods (company_id, code, name, instructions, sort_order, auto_verify, is_cash, is_active, created_user) VALUES (NULL, ?, ?, ?, ?, 0, ?, 1, ?)');
    foreach ($defaults as $m) {
        $sel->bind_param('s', $m['code']);
        $sel->execute();
        $found = $sel->get_result()->fetch_assoc();
        if (!$found) {
            $ins->bind_param('sssiis', $m['code'], $m['name'], $m['instr'], $m['sort'], $m['is_cash'], $user);
            $ins->execute();
        }
    }
    $sel->close();
    $ins->close();
}

/**
 * Provisioning metode pembayaran standar global agar perusahaan baru langsung siap transaksi.
 */
function finance_ensure_company_defaults(int $company_id, ?string $user = 'system'): void
{
    if ($company_id <= 0) {
        return;
    }
    finance_ensure_schema();
    finance_ensure_global_payment_methods($user);
    finance_ensure_global_cash_categories($user);
}

/** Daftar metode pembayaran aktif milik perusahaan + global, urut sort_order. */
function finance_active_payment_methods(int $company_id): array
{
    finance_ensure_schema();
    $st = db()->prepare(
        'SELECT id, company_id, code, name, account_name, account_number, instructions, qr_blob_path, auto_verify, is_cash, sort_order
           FROM payment_methods
          WHERE is_active = 1 AND (company_id = ? OR company_id IS NULL)
          ORDER BY sort_order ASC, name ASC'
    );
    $st->bind_param('i', $company_id);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return $rows;
}

/** Apakah label/metode tergolong pembayaran tunai (kas). */
function finance_is_cash_method(?string $label, ?array $pmRow = null): bool
{
    if ($pmRow !== null) {
        if (!empty($pmRow['is_cash'])) {
            return true;
        }
        $pmCode = strtoupper((string) ($pmRow['code'] ?? ''));
        $pmName = (string) ($pmRow['name'] ?? '');
        if ($pmCode === 'TUNAI' || $pmCode === 'CASH' || preg_match('/\b(tunai|cash)\b/i', $pmName)) {
            return true;
        }
        if ($label === null || trim($label) === '') {
            return false;
        }
    }
    return $label !== null && (bool) preg_match('/\b(tunai|cash)\b/i', $label);
}

/**
 * Resolusi `payment_methods.id` berdasarkan nama/kode teks dari tab Booking atau catatan.
 */
function finance_resolve_payment_method_id(int $company_id, ?string $methodLabel): ?int
{
    $raw = trim((string) $methodLabel);
    if ($raw === '') {
        return null;
    }
    // Jika formatnya 'DP | Transfer Bank', ambil bagian kanan setelah '|'.
    if (str_contains($raw, '|')) {
        $parts = explode('|', $raw, 2);
        $raw   = trim((string) ($parts[1] ?? $raw));
    }

    $methods = finance_active_payment_methods($company_id);
    if (!$methods) {
        return null;
    }

    $low = mb_strtolower($raw);
    // Urutkan prioritas perusahaan dulu atas global jika sama-sama cocok.
    usort($methods, static function (array $a, array $b): int {
        $ca = !empty($a['company_id']) ? 0 : 1;
        $cb = !empty($b['company_id']) ? 0 : 1;
        return $ca <=> $cb ?: ((int) $a['sort_order'] <=> (int) $b['sort_order']);
    });

    foreach ($methods as $m) {
        $mName = mb_strtolower(trim((string) $m['name']));
        $mCode = mb_strtolower(trim((string) $m['code']));
        if ($low === $mName || $low === $mCode) {
            return (int) $m['id'];
        }
    }

    $wantCode = null;
    if (str_contains($low, 'qris') && (str_contains($low, 'otomatis') || str_contains($low, 'dinamis') || str_contains($low, '#'))) {
        $wantCode = 'QRIS-AUTO';
    } elseif (str_contains($low, 'qris')) {
        $wantCode = 'QRIS';
    } elseif (preg_match('/\b(tunai|cash)\b/i', $low)) {
        $wantCode = 'TUNAI';
    } elseif (str_contains($low, 'edc') || str_contains($low, 'kartu') || str_contains($low, 'debit') || str_contains($low, 'kredit')) {
        $wantCode = 'EDC';
    } elseif (str_contains($low, 'transfer') || str_contains($low, 'va') || str_contains($low, 'bank')) {
        $wantCode = 'TRANSFER';
    }

    if ($wantCode !== null) {
        $wantCodes = match ($wantCode) {
            'TUNAI' => ['TUNAI', 'CASH'],
            'QRIS'  => ['QRIS', 'QRIS-AUTO'],
            default => [$wantCode],
        };
        foreach ($wantCodes as $wc) {
            foreach ($methods as $m) {
                if (strtoupper((string) $m['code']) === $wc) {
                    return (int) $m['id'];
                }
            }
        }
    }

    foreach ($methods as $m) {
        $mName = mb_strtolower((string) $m['name']);
        if (str_contains($mName, $low) || str_contains($low, $mName)) {
            return (int) $m['id'];
        }
    }
    return null;
}

/** Ekstrak label metode pembayaran yang bersih dari string `note` `Tipe | Metode`. */
function finance_extract_method_label(?string $note): string
{
    $raw = trim((string) $note);
    if ($raw === '') {
        return '';
    }
    if (str_contains($raw, '|')) {
        $parts = explode('|', $raw, 2);
        return trim((string) ($parts[1] ?? ''));
    }
    return $raw;
}

/** Hapus entri `cash_transactions` hasil auto-sync untuk daftar ID `booking_cost_lines`. */
function finance_unsync_cost_line_ids(int $company_id, array $cost_line_ids): void
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $cost_line_ids), static fn (int $v): bool => $v > 0)));
    if (!$ids) {
        return;
    }
    finance_ensure_schema();
    $ph     = implode(',', array_fill(0, count($ids), '?'));
    $types  = 'is' . str_repeat('i', count($ids));
    $srcType = 'booking_payment';
    $params = array_merge([$company_id, $srcType], $ids);
    $st = db()->prepare("DELETE FROM cash_transactions WHERE company_id = ? AND source_type = ? AND source_id IN ({$ph})");
    $st->bind_param($types, ...$params);
    $st->execute();
    $st->close();
}

/** Hapus semua transaksi kas yang tersinkron dari suatu booking saat booking dihapus. */
function finance_unsync_booking(string $booking_type, int $booking_id, int $company_id): void
{
    if ($booking_id <= 0 || $company_id <= 0) {
        return;
    }
    finance_ensure_schema();
    $db = db();
    $st = $db->prepare(
        "DELETE ct FROM cash_transactions ct
           JOIN booking_cost_lines bcl
             ON ct.source_type IN ('booking_payment', 'crew_commission') AND ct.source_id = bcl.id
          WHERE bcl.booking_type = ? AND bcl.booking_id = ? AND bcl.company_id = ? AND ct.company_id = ?"
    );
    $st->bind_param('siii', $booking_type, $booking_id, $company_id, $company_id);
    $st->execute();
    $st->close();
    if ($booking_type === 'rental') {
        finance_unsync_booking_bbm($booking_id, $company_id);
    }
}

/** Hapus entri Pengeluaran `booking_bbm` yang tertaut ke BBM pada sebuah pemesanan rental. */
function finance_unsync_booking_bbm(int $booking_id, int $company_id): void
{
    if ($booking_id <= 0 || $company_id <= 0) {
        return;
    }
    finance_ensure_schema();
    $st = db()->prepare("DELETE FROM cash_transactions WHERE company_id = ? AND source_type = 'booking_bbm' AND source_id = ?");
    $st->bind_param('ii', $company_id, $booking_id);
    $st->execute();
    $st->close();
}

/**
 * Sinkronkan nilai BBM pemesanan rental (`rental_car_bookings.bbm > 0`) secara otomatis
 * ke Pengeluaran / Buku Kas (`cash_transactions`, `source_type='booking_bbm'`, `category='BBM'`).
 * Booking berstatus 'cancelled' atau bbm <= 0 otomatis dihapus/tidak disinkronkan.
 */
function finance_sync_booking_bbm_to_cash(int $booking_id, int $company_id, ?string $user = null): void
{
    if ($booking_id <= 0 || $company_id <= 0) {
        return;
    }
    finance_ensure_schema();
    $db = db();

    $stBk = $db->prepare(
        'SELECT document_number, start_date, date, bbm, created_user, created_date
           FROM rental_car_bookings
          WHERE id = ? AND company_id = ? LIMIT 1'
    );
    $stBk->bind_param('ii', $booking_id, $company_id);
    $stBk->execute();
    $bk = $stBk->get_result()->fetch_assoc();
    $stBk->close();
    if (!$bk || round((float) ($bk['bbm'] ?? 0), 2) <= 0) {
        finance_unsync_booking_bbm($booking_id, $company_id);
        return;
    }

    $stHist = $db->prepare(
        "SELECT to_status FROM booking_status_history
          WHERE booking_type = 'rental' AND booking_id = ?
          ORDER BY changed_at DESC, id DESC LIMIT 1"
    );
    $stHist->bind_param('i', $booking_id);
    $stHist->execute();
    $histRow = $stHist->get_result()->fetch_assoc();
    $stHist->close();
    if ($histRow && (string) ($histRow['to_status'] ?? '') === 'cancelled') {
        finance_unsync_booking_bbm($booking_id, $company_id);
        return;
    }

    $amount   = round((float) $bk['bbm'], 2);
    $rawDate  = trim((string) ($bk['start_date'] ?: $bk['date']));
    $txDate   = preg_match('/^\d{4}-\d{2}-\d{2}/', $rawDate) ? substr($rawDate, 0, 10) : date('Y-m-d');
    $docNo    = trim((string) ($bk['document_number'] ?? ''));
    $category = 'BBM';
    $txDesc   = mb_substr('BBM Sewa Kendaraan' . ($docNo !== '' ? ' (' . $docNo . ')' : ''), 0, 1000);
    $txUser   = (string) ($user ?: ($bk['created_user'] ?? 'system'));
    $txCreated = !empty($bk['created_date']) ? (string) $bk['created_date'] : date('Y-m-d H:i:s');

    $stEx = $db->prepare("SELECT id FROM cash_transactions WHERE source_type = 'booking_bbm' AND source_id = ? ORDER BY id ASC");
    $stEx->bind_param('i', $booking_id);
    $stEx->execute();
    $existingRows = $stEx->get_result()->fetch_all(MYSQLI_ASSOC);
    $stEx->close();

    if ($existingRows) {
        $keepId = (int) $existingRows[0]['id'];
        if (count($existingRows) > 1) {
            $dropIds = array_map(static fn (array $r): int => (int) $r['id'], array_slice($existingRows, 1));
            $ph      = implode(',', array_fill(0, count($dropIds), '?'));
            $stDrop  = $db->prepare("DELETE FROM cash_transactions WHERE id IN ({$ph})");
            $stDrop->bind_param(str_repeat('i', count($dropIds)), ...$dropIds);
            $stDrop->execute();
            $stDrop->close();
        }
        $stUpd = $db->prepare(
            'UPDATE cash_transactions
                SET date = ?, amount = ?, category = ?, description = ?, modified_user = ?, modified_date = NOW()
              WHERE id = ? AND company_id = ?'
        );
        $stUpd->bind_param('sdsssii', $txDate, $amount, $category, $txDesc, $txUser, $keepId, $company_id);
        $stUpd->execute();
        $stUpd->close();
    } else {
        $stIns = $db->prepare(
            "INSERT INTO cash_transactions
                (company_id, date, direction, amount, category, description, source_type, source_id, created_user, created_date)
             VALUES (?, ?, 'out', ?, ?, ?, 'booking_bbm', ?, ?, ?)"
        );
        $stIns->bind_param('isdssiss', $company_id, $txDate, $amount, $category, $txDesc, $booking_id, $txUser, $txCreated);
        $stIns->execute();
        $stIns->close();
    }
}

/**
 * Backfill idempoten BBM pemesanan rental yang sudah ada ke Pengeluaran (`cash_transactions`).
 */
function finance_backfill_booking_bbm_to_cash(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $db  = db();
    $res = $db->query(
        "SELECT r.id, r.company_id
           FROM rental_car_bookings r
           LEFT JOIN cash_transactions ct
                  ON ct.source_type = 'booking_bbm' AND ct.source_id = r.id
          WHERE r.bbm > 0
            AND ct.id IS NULL"
    );
    if (!$res) {
        return;
    }
    $targets = $res->fetch_all(MYSQLI_ASSOC);
    $res->close();
    foreach ($targets as $t) {
        finance_sync_booking_bbm_to_cash((int) $t['id'], (int) $t['company_id'], null);
    }
}

/** Hapus entri Pengeluaran `crew_commission` yang tertaut ke penugasan kru pada sebuah booking. */
function finance_unsync_booking_crew(string $booking_type, int $booking_id, int $company_id): void
{
    if ($booking_id <= 0 || $company_id <= 0) {
        return;
    }
    $booking_type = $booking_type === 'rental' ? 'rental' : 'travel';
    finance_ensure_schema();
    $st = db()->prepare(
        "DELETE ct FROM cash_transactions ct
           JOIN booking_cost_lines bcl
             ON ct.source_type = 'crew_commission' AND ct.source_id = bcl.id
          WHERE bcl.booking_type = ? AND bcl.booking_id = ? AND bcl.company_id = ? AND ct.company_id = ?"
    );
    $st->bind_param('siii', $booking_type, $booking_id, $company_id, $company_id);
    $st->execute();
    $st->close();
}

/**
 * Pola B Keuangan: komisi sopir/kru dicatat di `booking_cost_lines` sebagai hak kru
 * & direkap di Laporan Driver, sedangkan pencairannya dicatat manual di Pengeluaran.
 * Helper ini dipertahankan untuk membersihkan sisa entri `crew_commission` lama bila ada.
 */
function finance_sync_booking_crew_to_cash(
    string $booking_type,
    int $booking_id,
    int $company_id,
    ?string $user = null
): void {
    finance_unsync_booking_crew($booking_type, $booking_id, $company_id);
}

/** No-op: Pola B tidak men-backfill komisi kru ke Buku Kas. */
function finance_backfill_booking_crew_to_cash(): void
{
}

/**
 * Sinkronkan baris `booking_cost_lines` (`cost_type='payment'`) milik sebuah invoice ke `cash_transactions`
 * secara idempoten (berdasarkan `source_type='booking_payment'`, `source_id=bcl.id`).
 */
function finance_sync_invoice_payments_to_cash(
    int $company_id,
    int $invoice_id,
    string $invoice_no,
    string $booking_type,
    string $document_number = ''
): void {
    if ($company_id <= 0 || $invoice_id <= 0) {
        return;
    }
    finance_ensure_schema();
    $db = db();

    $descKey = 'INV#' . $invoice_id;
    $stLines = $db->prepare(
        "SELECT bcl.id, bcl.amount, bcl.payment_method_id, bcl.note, bcl.created_user, bcl.created_date,
                pm.name AS pm_name
           FROM booking_cost_lines bcl
           LEFT JOIN payment_methods pm ON pm.id = NULLIF(bcl.payment_method_id, 0)
          WHERE bcl.company_id = ? AND bcl.cost_type = 'payment' AND bcl.description = ?
          ORDER BY bcl.id ASC"
    );
    $stLines->bind_param('is', $company_id, $descKey);
    $stLines->execute();
    $lines = $stLines->get_result()->fetch_all(MYSQLI_ASSOC);
    $stLines->close();

    if (!$lines) {
        return;
    }

    $stInvMeta = $db->prepare('SELECT status, booking_type, booking_id FROM invoices WHERE id = ? AND company_id = ? LIMIT 1');
    $stInvMeta->bind_param('ii', $invoice_id, $company_id);
    $stInvMeta->execute();
    $invMeta = $stInvMeta->get_result()->fetch_assoc();
    $stInvMeta->close();

    $isCancelled = $invMeta && (($invMeta['status'] ?? '') === 'cancelled');
    if (!$isCancelled && $invMeta && !empty($invMeta['booking_type']) && (int) ($invMeta['booking_id'] ?? 0) > 0) {
        $mType = (string) $invMeta['booking_type'];
        $mBid  = (int) $invMeta['booking_id'];
        $stHist = $db->prepare('SELECT to_status FROM booking_status_history WHERE booking_type = ? AND booking_id = ? ORDER BY id DESC LIMIT 1');
        $stHist->bind_param('si', $mType, $mBid);
        $stHist->execute();
        $latestStatus = $stHist->get_result()->fetch_column();
        $stHist->close();
        $isCancelled = ((string) ($latestStatus ?: '')) === 'cancelled';
    }
    if ($isCancelled) {
        finance_unsync_cost_line_ids($company_id, array_map(static fn (array $r): int => (int) $r['id'], $lines));
        return;
    }

    $ids   = array_map(static fn (array $r): int => (int) $r['id'], $lines);
    $ph    = implode(',', array_fill(0, count($ids), '?'));
    $types = 's' . str_repeat('i', count($ids));
    $src   = 'booking_payment';
    $stEx  = $db->prepare("SELECT id, source_id FROM cash_transactions WHERE source_type = ? AND source_id IN ({$ph})");
    $stEx->bind_param($types, $src, ...$ids);
    $stEx->execute();
    $existingMap = [];
    foreach ($stEx->get_result()->fetch_all(MYSQLI_ASSOC) as $ex) {
        $existingMap[(int) $ex['source_id']] = (int) $ex['id'];
    }
    $stEx->close();

    $category = match ($booking_type) {
        'travel' => 'Pendapatan Travel',
        'tour'   => 'Pendapatan Paket Wisata',
        default  => 'Pendapatan Rental',
    };
    $invLabel = $invoice_no !== '' ? $invoice_no : $descKey;
    $docPart  = $document_number !== '' ? ' (' . $document_number . ')' : '';

    $insTx = $db->prepare(
        "INSERT INTO cash_transactions
            (company_id, date, direction, amount, category, description, source_type, source_id, created_user, created_date)
         VALUES (?, ?, 'in', ?, ?, ?, 'booking_payment', ?, ?, ?)"
    );
    $updTx = $db->prepare(
        'UPDATE cash_transactions
            SET date = ?, amount = ?, category = ?, description = ?, modified_user = ?, modified_date = NOW()
          WHERE id = ? AND company_id = ?'
    );
    $updBclPm = $db->prepare('UPDATE booking_cost_lines SET payment_method_id = ? WHERE id = ? AND company_id = ?');

    foreach ($lines as $ln) {
        $bclId  = (int) $ln['id'];
        $amount = round((float) $ln['amount'], 2);
        if ($amount <= 0) {
            continue;
        }

        $methodLabel = finance_extract_method_label((string) ($ln['note'] ?? ''));
        if ($methodLabel === '' && !empty($ln['pm_name'])) {
            $methodLabel = (string) $ln['pm_name'];
        }
        $pmId = (int) ($ln['payment_method_id'] ?? 0);
        if ($pmId <= 0 && $methodLabel !== '') {
            $resolvedPm = finance_resolve_payment_method_id($company_id, $methodLabel);
            if ($resolvedPm !== null && $resolvedPm > 0) {
                $pmId = $resolvedPm;
                $updBclPm->bind_param('iii', $pmId, $bclId, $company_id);
                $updBclPm->execute();
            }
        }

        $rawDate   = (string) ($ln['created_date'] ?? '');
        $txDate    = preg_match('/^\d{4}-\d{2}-\d{2}/', $rawDate) ? substr($rawDate, 0, 10) : date('Y-m-d');
        $txCreated = $rawDate !== '' ? $rawDate : date('Y-m-d H:i:s');
        $noteTxt   = trim((string) ($ln['note'] ?? ''));
        $txDesc    = mb_substr('Pembayaran ' . $invLabel . $docPart . ($noteTxt !== '' ? ' · ' . $noteTxt : ''), 0, 1000);
        $txUser    = (string) ($ln['created_user'] ?? 'system');

        if (!empty($existingMap[$bclId])) {
            $txId = $existingMap[$bclId];
            $updTx->bind_param('sdsssii', $txDate, $amount, $category, $txDesc, $txUser, $txId, $company_id);
            $updTx->execute();
        } else {
            $insTx->bind_param('isdssiss', $company_id, $txDate, $amount, $category, $txDesc, $bclId, $txUser, $txCreated);
            $insTx->execute();
        }
    }

    $insTx->close();
    $updTx->close();
    $updBclPm->close();
}
