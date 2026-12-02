<?php
/**
 * Migrasi lengkap data PT LIZ Wisata Alam Indah dari dump MSSQL (.sql UTF-16LE/UTF-8)
 * ke database MySQL aplikasi VSudoTrans terbaru (target company_id = 5 / LIZ).
 *
 * Pemakaian CLI:
 *   php scripts/migrate_liz_from_mssql.php <path-ke-dump.sql> [--company-id=5] [--source-company=4] [--reset-liz-tx]
 *
 * Aman & idempoten:
 * - Tidak menyentuh data perusahaan lain (company_id != target).
 * - Wilayah dipetakan lewat kode Kemendagri (bukan ID mentah).
 * - Pembayaran, BBM, Buku Kas, dan SalaryAdjustment ditautkan dengan source_type + source_id
 *   sehingga anti-dobel dan kompatibel dengan finance_sync.php.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Script ini hanya boleh dijalankan lewat CLI.\n");
    exit(1);
}

$args = array_slice($argv, 1);
$sqlPath = '';
$dstCid = 5;
$srcCid = 4;
$resetLizTx = false;
$defaultUserPass = 'Liz@2026!';

foreach ($args as $a) {
    if (str_starts_with($a, '--company-id=')) {
        $dstCid = max(1, (int) substr($a, 13));
    } elseif (str_starts_with($a, '--source-company=')) {
        $srcCid = max(1, (int) substr($a, 17));
    } elseif ($a === '--reset-liz-tx') {
        $resetLizTx = true;
    } elseif (!str_starts_with($a, '--') && $sqlPath === '') {
        $sqlPath = $a;
    }
}

if ($sqlPath === '' || !is_file($sqlPath)) {
    fwrite(STDERR, "Pemakaian: php scripts/migrate_liz_from_mssql.php <path.sql> [--company-id=5] [--source-company=4] [--reset-liz-tx]\n");
    exit(1);
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/finance_sync.php';
require_once __DIR__ . '/../includes/salary_adjustment_service.php';

$db = db();
$db->set_charset('utf8mb4');

$comp = $db->query("SELECT id, code, name FROM companies WHERE id = {$dstCid} LIMIT 1")->fetch_assoc();
if (!$comp) {
    fwrite(STDERR, "Perusahaan target company_id={$dstCid} tidak ditemukan.\n");
    exit(1);
}

echo "Target Company: #{$comp['id']} [{$comp['code']}] {$comp['name']} (source CompanyId={$srcCid})\n";
echo "Source SQL    : {$sqlPath}\n";

function mig_parse_values(string $s): array
{
    $vals = [];
    $len = strlen($s);
    $i = 0;
    while ($i < $len) {
        while ($i < $len && ($s[$i] === ' ' || $s[$i] === "\t" || $s[$i] === "\r" || $s[$i] === "\n")) {
            $i++;
        }
        if ($i >= $len) {
            break;
        }
        if (substr($s, $i, 5) === 'CAST(') {
            $depth = 0;
            $inQ = false;
            $start = $i;
            while ($i < $len) {
                $ch = $s[$i];
                if ($ch === "'") {
                    if ($inQ && $i + 1 < $len && $s[$i + 1] === "'") {
                        $i += 2;
                        continue;
                    }
                    $inQ = !$inQ;
                } elseif (!$inQ) {
                    if ($ch === '(') {
                        $depth++;
                    } elseif ($ch === ')') {
                        $depth--;
                        if ($depth === 0) {
                            $i++;
                            break;
                        }
                    }
                }
                $i++;
            }
            $raw = substr($s, $start, $i - $start);
            if (preg_match("/^CAST\(N?'((?:''|[^'])*)'\s+AS\s+/is", $raw, $cm)) {
                $vals[] = str_replace("''", "'", $cm[1]);
            } elseif (preg_match('/^CAST\(([-0-9.]+)\s+AS\s+/is', $raw, $cm)) {
                $vals[] = $cm[1];
            } else {
                $vals[] = $raw;
            }
            while ($i < $len && $s[$i] !== ',') {
                $i++;
            }
            if ($i < $len && $s[$i] === ',') {
                $i++;
            }
        } elseif (($s[$i] === 'N' && $i + 1 < $len && $s[$i + 1] === "'") || $s[$i] === "'") {
            if ($s[$i] === 'N') {
                $i++;
            }
            $i++;
            $str = '';
            while ($i < $len) {
                if ($s[$i] === "'") {
                    if ($i + 1 < $len && $s[$i + 1] === "'") {
                        $str .= "'";
                        $i += 2;
                        continue;
                    }
                    $i++;
                    break;
                }
                $str .= $s[$i++];
            }
            $vals[] = $str;
            while ($i < $len && $s[$i] !== ',') {
                $i++;
            }
            if ($i < $len && $s[$i] === ',') {
                $i++;
            }
        } else {
            $start = $i;
            while ($i < $len && $s[$i] !== ',') {
                $i++;
            }
            $tok = trim(substr($s, $start, $i - $start));
            $vals[] = strcasecmp($tok, 'NULL') === 0 ? null : $tok;
            if ($i < $len && $s[$i] === ',') {
                $i++;
            }
        }
    }
    return $vals;
}

function mig_sql_complete(string $stmt): bool
{
    $len = strlen($stmt);
    $inQ = false;
    $depth = 0;
    for ($i = 0; $i < $len; $i++) {
        $ch = $stmt[$i];
        if ($ch === "'") {
            if ($inQ && $i + 1 < $len && $stmt[$i + 1] === "'") {
                $i++;
                continue;
            }
            $inQ = !$inQ;
        } elseif (!$inQ) {
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
            }
        }
    }
    return !$inQ && $depth <= 0 && str_ends_with(rtrim($stmt), ')');
}

function mig_dt(?string $v): ?string
{
    $s = trim((string) ($v ?? ''));
    if ($s === '' || str_starts_with($s, '0001-')) {
        return null;
    }
    $s = str_replace('T', ' ', $s);
    if (preg_match('/^(\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}:\d{2})/', $s, $m)) {
        return $m[1];
    }
    if (preg_match('/^(\d{4}-\d{2}-\d{2})$/', $s, $m)) {
        return $m[1] . ' 00:00:00';
    }
    return null;
}

function mig_date(?string $v): ?string
{
    $s = trim((string) ($v ?? ''));
    if ($s === '' || str_starts_with($s, '0001-')) {
        return null;
    }
    if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $s, $m)) {
        return $m[1];
    }
    return null;
}

function mig_time(?string $v): ?string
{
    $s = trim((string) ($v ?? ''));
    if (preg_match('/^(\d{2}:\d{2}:\d{2})/', $s, $m)) {
        return $m[1];
    }
    if (preg_match('/^(\d{2}:\d{2})$/', $s, $m)) {
        return $m[1] . ':00';
    }
    return null;
}

function mig_phone(?string $cc, ?string $pn): ?string
{
    $raw = preg_replace('/\D+/', '', (string) ($pn ?? ''));
    $ccClean = preg_replace('/\D+/', '', (string) ($cc ?? ''));
    if ($raw === '') {
        return null;
    }
    if (str_starts_with($raw, '0')) {
        $raw = ($ccClean !== '' ? $ccClean : '62') . substr($raw, 1);
    } elseif ($ccClean !== '' && !str_starts_with($raw, $ccClean) && strlen($raw) <= 12) {
        $raw = $ccClean . $raw;
    }
    return substr($raw, 0, 20);
}

function mig_norm_name(?string $s): string
{
    $s = mb_strtolower(trim((string) ($s ?? '')), 'UTF-8');
    $s = preg_replace('/\s+/', ' ', $s);
    return $s;
}

function mig_str_or_null(?string $s, int $maxLen = 2000): ?string
{
    if ($s === null) {
        return null;
    }
    $t = trim($s);
    if ($t === '') {
        return null;
    }
    return mb_substr($t, 0, $maxLen, 'UTF-8');
}

// 1. Streaming parse UTF-16LE/UTF-8 dump
echo "[1/7] Membaca & mem-parsing {$sqlPath} ...\n";
$t0 = microtime(true);

$wantedTables = array_flip([
    'Demography.Province',
    'Demography.City',
    'Demography.District',
    'Organization.Company',
    'Organization.Branch',
    'Organization.OrganizationStructure',
    'HumanResource.Bank',
    'HumanResource.JobTitle',
    'HumanResource.JobPosition',
    'HumanResource.Employee',
    'HumanResource.EmployeePersonalData',
    'Vehicle.Brand',
    'Vehicle.ModelUnit',
    'Vehicle.CategoryVehicle',
    'Vehicle.Vehicle',
    'Transportation.Passenger',
    'Rental.RentalCarRegulationEmployee',
    'Rental.RentalCarRegulationEmployeeDetail',
    'Rental.RentalCarBooking',
    'Rental.RentalCarBookingEmployee',
    'Rental.RentalCarBookingPayment',
    'Finance.BudgetTransaction',
    'HumanPayroll.PayrollComponent',
    'HumanPayroll.SalaryAdjustment',
    'HumanPayroll.SalaryAdjustmentEmployee',
    'Identity.User',
]);

$data = [];
foreach (array_keys($wantedTables) as $wt) {
    $data[$wt] = [];
}

$fh = fopen($sqlPath, 'rb');
$bom = fread($fh, 2);
$isUtf16Le = ($bom === "\xFF\xFE");
if (!$isUtf16Le) {
    rewind($fh);
}

$lineBuf = '';
$carryByte = '';
$pendingStmt = '';
$inWantedInsert = false;

$processCompleteInsert = static function (string $stmt) use ($wantedTables, &$data): void {
    if (!preg_match('/^INSERT\s+(?:INTO\s+)?\[([^\]]+)\]\.\[([^\]]+)\]\s*\(([^)]+)\)\s*VALUES\s*\((.+)\)$/is', trim($stmt), $m)) {
        return;
    }
    $tbl = $m[1] . '.' . $m[2];
    if (!isset($wantedTables[$tbl])) {
        return;
    }
    $cols = array_map(static fn ($c) => trim($c, " []"), explode(',', $m[3]));
    $vals = mig_parse_values($m[4]);
    $row = [];
    foreach ($cols as $idx => $col) {
        $row[$col] = $vals[$idx] ?? null;
    }
    $data[$tbl][] = $row;
};

while (!feof($fh)) {
    $chunk = fread($fh, 1024 * 1024);
    if ($chunk === '' || $chunk === false) {
        break;
    }
    if ($isUtf16Le) {
        $chunk = $carryByte . $chunk;
        if ((strlen($chunk) & 1) === 1) {
            $carryByte = substr($chunk, -1);
            $chunk = substr($chunk, 0, -1);
        } else {
            $carryByte = '';
        }
        $utf8 = mb_convert_encoding($chunk, 'UTF-8', 'UTF-16LE');
    } else {
        $utf8 = $chunk;
    }
    $lineBuf .= $utf8;
    $lines = explode("\n", $lineBuf);
    $lineBuf = array_pop($lines);

    foreach ($lines as $rawLine) {
        $trim = rtrim($rawLine, "\r");
        if ($inWantedInsert) {
            $pendingStmt .= "\n" . $trim;
            if (mig_sql_complete($pendingStmt)) {
                $processCompleteInsert($pendingStmt);
                $pendingStmt = '';
                $inWantedInsert = false;
            }
            continue;
        }
        $ltrim = ltrim($trim);
        if (stripos($ltrim, 'INSERT ') !== 0) {
            continue;
        }
        if (!preg_match('/^INSERT\s+(?:INTO\s+)?\[([^\]]+)\]\.\[([^\]]+)\]/i', $ltrim, $tm)) {
            continue;
        }
        $tbl = $tm[1] . '.' . $tm[2];
        if (!isset($wantedTables[$tbl])) {
            continue;
        }
        if (mig_sql_complete($ltrim)) {
            $processCompleteInsert($ltrim);
        } else {
            $pendingStmt = $ltrim;
            $inWantedInsert = true;
        }
    }
}
if ($inWantedInsert && $pendingStmt !== '') {
    $processCompleteInsert($pendingStmt);
}
fclose($fh);

echo sprintf("  Selesai parsing dalam %.2fs.\n", microtime(true) - $t0);

// Filter by CompanyId = $srcCid where applicable
$oldCompany = null;
foreach ($data['Organization.Company'] as $r) {
    if ((int) ($r['Id'] ?? 0) === $srcCid) {
        $oldCompany = $r;
    }
}
$oldBranches = array_values(array_filter($data['Organization.Branch'], fn ($r) => (int) ($r['CompanyId'] ?? 0) === $srcCid));
$oldStructs  = array_values(array_filter($data['Organization.OrganizationStructure'], fn ($r) => (int) ($r['CompanyId'] ?? 0) === $srcCid));
$oldTitles   = array_values(array_filter($data['HumanResource.JobTitle'], fn ($r) => (int) ($r['CompanyId'] ?? 0) === $srcCid));
$oldPos      = array_values(array_filter($data['HumanResource.JobPosition'], fn ($r) => (int) ($r['CompanyId'] ?? 0) === $srcCid));
$oldEmps     = array_values(array_filter($data['HumanResource.Employee'], fn ($r) => (int) ($r['CompanyId'] ?? 0) === $srcCid));
$oldBrands   = array_values(array_filter($data['Vehicle.Brand'], fn ($r) => (int) ($r['CompanyId'] ?? 0) === $srcCid));
$oldModels   = array_values(array_filter($data['Vehicle.ModelUnit'], fn ($r) => (int) ($r['CompanyId'] ?? 0) === $srcCid));
$oldCats     = array_values(array_filter($data['Vehicle.CategoryVehicle'], fn ($r) => (int) ($r['CompanyId'] ?? 0) === $srcCid));
$oldVehs     = array_values(array_filter($data['Vehicle.Vehicle'], fn ($r) => (int) ($r['CompanyId'] ?? 0) === $srcCid));
$oldPaxs     = array_values(array_filter($data['Transportation.Passenger'], fn ($r) => (int) ($r['CompanyId'] ?? 0) === $srcCid));
$oldRegs     = array_values(array_filter($data['Rental.RentalCarRegulationEmployee'], fn ($r) => (int) ($r['CompanyId'] ?? 0) === $srcCid));
$oldBookings = array_values(array_filter($data['Rental.RentalCarBooking'], fn ($r) => (int) ($r['CompanyId'] ?? 0) === $srcCid));
$oldBudgets  = array_values(array_filter($data['Finance.BudgetTransaction'], fn ($r) => (int) ($r['CompanyId'] ?? 0) === $srcCid));
$oldSalAdjs  = array_values(array_filter($data['HumanPayroll.SalaryAdjustment'], fn ($r) => (int) ($r['CompanyId'] ?? 0) === $srcCid));
$oldUsers    = array_values(array_filter($data['Identity.User'], fn ($r) => (int) ($r['CompanyId'] ?? 0) === $srcCid));

$oldEmpPersonalByEmp = [];
foreach ($data['HumanResource.EmployeePersonalData'] as $ep) {
    $oldEmpPersonalByEmp[(int) ($ep['EmployeeId'] ?? 0)] = $ep;
}
$oldBanks = [];
foreach ($data['HumanResource.Bank'] as $b) {
    $oldBanks[(int) ($b['Id'] ?? 0)] = trim((string) ($b['Name'] ?? ''));
}

// Demography map: old ID -> MySQL ID via Kemendagri Code then Name
echo "[2/7] Memetakan wilayah Kemendagri ...\n";
$mysqlProvByCode = [];
$mysqlProvByName = [];
$res = $db->query('SELECT id, code, name FROM provinces');
while ($r = $res->fetch_assoc()) {
    $mysqlProvByCode[trim((string) $r['code'])] = (int) $r['id'];
    $mysqlProvByName[mig_norm_name($r['name'])] = (int) $r['id'];
}
$mysqlCityByCode = [];
$mysqlCityByName = [];
$res = $db->query('SELECT id, province_id, code, name FROM cities');
while ($r = $res->fetch_assoc()) {
    $mysqlCityByCode[trim((string) $r['code'])] = (int) $r['id'];
    $mysqlCityByName[mig_norm_name($r['name']) . '|' . (int) $r['province_id']] = (int) $r['id'];
}
$mysqlDistByCode = [];
$mysqlDistByName = [];
$res = $db->query('SELECT id, city_id, code, name FROM districts');
while ($r = $res->fetch_assoc()) {
    $mysqlDistByCode[trim((string) $r['code'])] = (int) $r['id'];
    $mysqlDistByName[mig_norm_name($r['name']) . '|' . (int) $r['city_id']] = (int) $r['id'];
}

$provMap = [];
foreach ($data['Demography.Province'] as $op) {
    $oid = (int) $op['Id'];
    $code = trim((string) ($op['Code'] ?? ''));
    $nm = mig_norm_name($op['Name'] ?? '');
    if (isset($mysqlProvByCode[$code])) {
        $provMap[$oid] = $mysqlProvByCode[$code];
    } elseif (isset($mysqlProvByName[$nm])) {
        $provMap[$oid] = $mysqlProvByName[$nm];
    }
}
$cityMap = [];
foreach ($data['Demography.City'] as $oc) {
    $oid = (int) $oc['Id'];
    $code = trim((string) ($oc['Code'] ?? ''));
    $pid = $provMap[(int) ($oc['ProvinceId'] ?? 0)] ?? 0;
    $nm = mig_norm_name($oc['Name'] ?? '');
    if (isset($mysqlCityByCode[$code])) {
        $cityMap[$oid] = $mysqlCityByCode[$code];
    } elseif ($pid > 0 && isset($mysqlCityByName[$nm . '|' . $pid])) {
        $cityMap[$oid] = $mysqlCityByName[$nm . '|' . $pid];
    }
}
$distMap = [];
foreach ($data['Demography.District'] as $od) {
    $oid = (int) $od['Id'];
    $code = trim((string) ($od['Code'] ?? ''));
    $cidNew = $cityMap[(int) ($od['CityId'] ?? 0)] ?? 0;
    $nm = mig_norm_name($od['Name'] ?? '');
    if (isset($mysqlDistByCode[$code])) {
        $distMap[$oid] = $mysqlDistByCode[$code];
    } elseif ($cidNew > 0 && isset($mysqlDistByName[$nm . '|' . $cidNew])) {
        $distMap[$oid] = $mysqlDistByName[$nm . '|' . $cidNew];
    }
}
echo sprintf("  Geo mapped: prov=%d/%d, city=%d/%d, dist=%d/%d\n", count($provMap), count($data['Demography.Province']), count($cityMap), count($data['Demography.City']), count($distMap), count($data['Demography.District']));

if ($resetLizTx) {
    echo "[RESET] Menghapus data transaksi LIZ (#{$dstCid}) sebelumnya ...\n";
    salary_adj_ensure_schema();
    $db->query("DELETE FROM cash_transactions WHERE company_id = {$dstCid}");
    $db->query("DELETE FROM salary_adjustments WHERE company_id = {$dstCid}");
    $db->query("DELETE FROM booking_cost_lines WHERE company_id = {$dstCid}");
    $db->query("DELETE FROM booking_status_history WHERE company_id = {$dstCid} AND booking_type = 'rental'");
    $db->query("DELETE FROM invoices WHERE company_id = {$dstCid} AND booking_type = 'rental'");
    $db->query("DELETE FROM rental_car_bookings WHERE company_id = {$dstCid}");
}

// 3. Provision finance defaults & migrate Company/Branch/HR/Vehicles/Passengers/Regulations/Users
echo "[3/7] Migrasi Company, Cabang, SDM, Armada, Penumpang, Peraturan, & Akun User ...\n";
finance_ensure_company_defaults($dstCid, 'migration');

if ($oldCompany) {
    $cPhone = mig_phone($oldCompany['CountryCode'] ?? '', $oldCompany['PhoneNumber'] ?? '');
    $cWeb = mig_str_or_null($oldCompany['Website'] ?? null, 300);
    $cAddr = mig_str_or_null($oldCompany['Address'] ?? null, 1000);
    $cMail = mig_str_or_null($oldCompany['Email'] ?? null, 200);
    $cCity = isset($oldCompany['CityId']) ? ($db->query("SELECT name FROM cities WHERE id = " . (int) ($cityMap[(int) $oldCompany['CityId']] ?? 0))->fetch_row()[0] ?? null) : null;
    $st = $db->prepare("UPDATE companies SET phone_number = COALESCE(NULLIF(phone_number,''), ?), website = COALESCE(NULLIF(website,''), ?), address = COALESCE(NULLIF(address,''), ?), email = COALESCE(NULLIF(email,''), ?), city = COALESCE(NULLIF(city,''), ?) WHERE id = ?");
    $st->bind_param('sssssi', $cPhone, $cWeb, $cAddr, $cMail, $cCity, $dstCid);
    $st->execute();
    $st->close();
}

// Branch
$branchMap = [];
foreach ($oldBranches as $ob) {
    $oldId = (int) $ob['Id'];
    $code = substr(trim((string) $ob['Code']), 0, 15);
    $name = substr(trim((string) $ob['Name']), 0, 255);
    $phone = mig_phone($ob['CountryCode'] ?? '', $ob['PhoneNumber'] ?? '');
    $note = mig_str_or_null($ob['Note'] ?? null, 2000);
    $ex = $db->query("SELECT id FROM branches WHERE company_id = {$dstCid} AND code = '" . $db->real_escape_string($code) . "' LIMIT 1")->fetch_assoc();
    if (!$ex) {
        $ex = $db->query("SELECT id FROM branches WHERE company_id = {$dstCid} ORDER BY id LIMIT 1")->fetch_assoc();
    }
    if ($ex) {
        $bid = (int) $ex['id'];
        $st = $db->prepare("UPDATE branches SET code=?, name=?, phone_number=COALESCE(NULLIF(phone_number,''), ?), note=COALESCE(note, ?) WHERE id=?");
        $st->bind_param('ssssi', $code, $name, $phone, $note, $bid);
        $st->execute();
        $st->close();
        $branchMap[$oldId] = $bid;
    } else {
        $st = $db->prepare("INSERT INTO branches (company_id, code, name, phone_number, note, is_active, created_user) VALUES (?, ?, ?, ?, ?, 1, 'migration')");
        $st->bind_param('issss', $dstCid, $code, $name, $phone, $note);
        $st->execute();
        $branchMap[$oldId] = (int) $db->insert_id;
        $st->close();
    }
}
$defaultBranchId = reset($branchMap) ?: null;

// OrganizationStructure (2-pass)
$structMap = [];
$structNameByOldId = [];
foreach ($oldStructs as $os) {
    $oid = (int) $os['Id'];
    $code = substr(trim((string) $os['Code']), 0, 15);
    $name = substr(trim((string) $os['Name']), 0, 255);
    $lvl = (int) ($os['Level'] ?? 1);
    $note = mig_str_or_null($os['Note'] ?? null, 2000);
    $cu = mig_str_or_null($os['CreatedUser'] ?? null, 255);
    $cd = mig_dt($os['CreatedDate'] ?? null) ?? date('Y-m-d H:i:s');
    $ex = $db->query("SELECT id FROM organization_structures WHERE company_id = {$dstCid} AND code = '" . $db->real_escape_string($code) . "' LIMIT 1")->fetch_assoc();
    if ($ex) {
        $nid = (int) $ex['id'];
    } else {
        $st = $db->prepare("INSERT INTO organization_structures (company_id, parent_id, code, name, level, note, is_active, created_user, created_date) VALUES (?, NULL, ?, ?, ?, ?, 1, ?, ?)");
        $st->bind_param('ississs', $dstCid, $code, $name, $lvl, $note, $cu, $cd);
        $st->execute();
        $nid = (int) $db->insert_id;
        $st->close();
    }
    $structMap[$oid] = $nid;
    $structNameByOldId[$oid] = $name;
}
foreach ($oldStructs as $os) {
    $opid = (int) ($os['ParentId'] ?? 0);
    if ($opid > 0 && isset($structMap[$opid], $structMap[(int) $os['Id']])) {
        $db->query("UPDATE organization_structures SET parent_id = " . (int) $structMap[$opid] . " WHERE id = " . (int) $structMap[(int) $os['Id']] . " AND parent_id IS NULL");
    }
}

// JobTitle
$titleMap = [];
$titleNameByOldId = [];
foreach ($oldTitles as $ot) {
    $oid = (int) $ot['Id'];
    $code = substr(trim((string) $ot['Code']), 0, 15);
    $name = substr(trim((string) $ot['Name']), 0, 255);
    $lvl = (int) ($ot['Level'] ?? 1);
    $note = mig_str_or_null($ot['Note'] ?? null, 2000);
    $cu = mig_str_or_null($ot['CreatedUser'] ?? null, 255);
    $cd = mig_dt($ot['CreatedDate'] ?? null) ?? date('Y-m-d H:i:s');
    $ex = $db->query("SELECT id FROM job_titles WHERE company_id = {$dstCid} AND code = '" . $db->real_escape_string($code) . "' LIMIT 1")->fetch_assoc();
    if ($ex) {
        $nid = (int) $ex['id'];
    } else {
        $st = $db->prepare("INSERT INTO job_titles (company_id, code, name, level, note, is_active, created_user, created_date) VALUES (?, ?, ?, ?, ?, 1, ?, ?)");
        $st->bind_param('ississs', $dstCid, $code, $name, $lvl, $note, $cu, $cd);
        $st->execute();
        $nid = (int) $db->insert_id;
        $st->close();
    }
    $titleMap[$oid] = $nid;
    $titleNameByOldId[$oid] = $name;
}

// JobPosition (2-pass)
$posMap = [];
$posNameByOldId = [];
foreach ($oldPos as $op) {
    $oid = (int) $op['Id'];
    $code = substr(trim((string) $op['Code']), 0, 15);
    $name = substr(trim((string) $op['Name']), 0, 255);
    $lvl = (int) ($op['Level'] ?? 1);
    $jtNew = $titleMap[(int) ($op['JobTitleId'] ?? 0)] ?? null;
    $note = mig_str_or_null($op['Note'] ?? null, 2000);
    $cu = mig_str_or_null($op['CreatedUser'] ?? null, 255);
    $cd = mig_dt($op['CreatedDate'] ?? null) ?? date('Y-m-d H:i:s');
    $ex = $db->query("SELECT id FROM job_positions WHERE company_id = {$dstCid} AND code = '" . $db->real_escape_string($code) . "' LIMIT 1")->fetch_assoc();
    if ($ex) {
        $nid = (int) $ex['id'];
    } else {
        $st = $db->prepare("INSERT INTO job_positions (company_id, job_title_id, parent_id, code, name, level, note, is_active, created_user, created_date) VALUES (?, ?, NULL, ?, ?, ?, ?, 1, ?, ?)");
        $st->bind_param('iississs', $dstCid, $jtNew, $code, $name, $lvl, $note, $cu, $cd);
        $st->execute();
        $nid = (int) $db->insert_id;
        $st->close();
    }
    $posMap[$oid] = $nid;
    $posNameByOldId[$oid] = $name;
}
foreach ($oldPos as $op) {
    $opid = (int) ($op['ParentId'] ?? 0);
    if ($opid > 0 && isset($posMap[$opid], $posMap[(int) $op['Id']])) {
        $db->query("UPDATE job_positions SET parent_id = " . (int) $posMap[$opid] . " WHERE id = " . (int) $posMap[(int) $op['Id']] . " AND parent_id IS NULL");
    }
}

// Employees
$empMap = [];
$religionEnum = ['0' => 'Islam', '1' => 'Kristen', '2' => 'Katolik', '3' => 'Hindu', '4' => 'Buddha', '5' => 'Konghucu'];
$maritalEnum  = ['0' => 'Belum Menikah', '1' => 'Menikah', '2' => 'Cerai'];
foreach ($oldEmps as $oe) {
    $oid = (int) $oe['Id'];
    $code = substr(trim((string) $oe['Code']), 0, 15);
    $ex = $db->query("SELECT id FROM employees WHERE company_id = {$dstCid} AND code = '" . $db->real_escape_string($code) . "' LIMIT 1")->fetch_assoc();
    if ($ex) {
        $empMap[$oid] = (int) $ex['id'];
        continue;
    }
    $ep = $oldEmpPersonalByEmp[$oid] ?? [];
    $brId = $branchMap[(int) ($oe['BranchId'] ?? 0)] ?? $defaultBranchId;
    $name = substr(trim((string) $oe['Name']), 0, 255);
    $email = mig_str_or_null($oe['Email'] ?? null, 200);
    $phone = mig_phone($oe['CountryCode'] ?? '', $oe['PhoneNumber'] ?? '');
    $joinDate = mig_date($oe['JoinDate'] ?? null) ?: (mig_date($oe['CreatedDate'] ?? null) ?: '2025-01-01');
    $resDate = mig_date($oe['ResignationDate'] ?? null);
    $jtName = $titleNameByOldId[(int) ($oe['JobTitleId'] ?? 0)] ?? null;
    $jpName = $posNameByOldId[(int) ($oe['JobPositionId'] ?? 0)] ?? null;
    $osName = $structNameByOldId[(int) ($oe['OrganizationStructureId'] ?? 0)] ?? null;
    $bankName = mig_str_or_null($oldBanks[(int) ($oe['BankId'] ?? 0)] ?? null, 100);
    $accNo = mig_str_or_null($oe['AccountNumber'] ?? null, 50);
    $accName = mig_str_or_null($oe['AccountName'] ?? null, 100);
    $idNo = mig_str_or_null($ep['NoKTP'] ?? null, 30);
    $kkNo = mig_str_or_null($ep['NoKK'] ?? null, 30);
    $npwp = mig_str_or_null($ep['NPWP'] ?? null, 30);
    $bDate = mig_date($ep['BirthDay'] ?? null);
    $bPlace = mig_str_or_null($ep['BirthPlace'] ?? null, 100);
    $gender = ((string) ($ep['Gender'] ?? '0')) === '1' ? 'P' : 'L';
    $relKey = (string) ($ep['Religion'] ?? '');
    $religion = $religionEnum[$relKey] ?? null;
    $marKey = (string) ($ep['MaritalStatus'] ?? '');
    $marital = $maritalEnum[$marKey] ?? null;
    $addr = mig_str_or_null($ep['PresentAddress'] ?? null, 500) ?: mig_str_or_null($ep['Address'] ?? null, 500);
    $status = $resDate ? 'resign' : 'aktif';
    $empType = ((int) ($oe['Ownership'] ?? 0)) === 1 ? 'Eksternal' : 'Internal';
    $cu = mig_str_or_null($oe['CreatedUser'] ?? null, 255);
    $cd = mig_dt($oe['CreatedDate'] ?? null) ?? date('Y-m-d H:i:s');

    $st = $db->prepare(
        "INSERT INTO employees
            (company_id, branch_id, code, name, email, phone_number, join_date, resignation_date,
             job_title, job_position, organization_structure, bank_name, account_number, account_name,
             id_number, family_number, tax_number, birth_date, birth_place, gender, religion, marital_status,
             address, status, employment_type, created_user, created_date)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $st->bind_param(
        'iisssssssssssssssssssssssss',
        $dstCid, $brId, $code, $name, $email, $phone, $joinDate, $resDate,
        $jtName, $jpName, $osName, $bankName, $accNo, $accName,
        $idNo, $kkNo, $npwp, $bDate, $bPlace, $gender, $religion, $marital,
        $addr, $status, $empType, $cu, $cd
    );
    $st->execute();
    $empMap[$oid] = (int) $db->insert_id;
    $st->close();
}

// Vehicle Brands
$brandMap = [];
foreach ($oldBrands as $ob) {
    $oid = (int) $ob['Id'];
    $code = substr(trim((string) $ob['Code']), 0, 15);
    $name = substr(trim((string) $ob['Name']), 0, 255);
    $note = mig_str_or_null($ob['Note'] ?? null, 2000);
    $cu = mig_str_or_null($ob['CreatedUser'] ?? null, 255);
    $cd = mig_dt($ob['CreatedDate'] ?? null) ?? date('Y-m-d H:i:s');
    $ex = $db->query("SELECT id FROM brand_vehicles WHERE company_id = {$dstCid} AND code = '" . $db->real_escape_string($code) . "' LIMIT 1")->fetch_assoc();
    if ($ex) {
        $brandMap[$oid] = (int) $ex['id'];
    } else {
        $st = $db->prepare("INSERT INTO brand_vehicles (company_id, code, name, note, is_active, created_user, created_date) VALUES (?, ?, ?, ?, 1, ?, ?)");
        $st->bind_param('isssss', $dstCid, $code, $name, $note, $cu, $cd);
        $st->execute();
        $brandMap[$oid] = (int) $db->insert_id;
        $st->close();
    }
}

// Vehicle ModelUnits
$modelMap = [];
foreach ($oldModels as $om) {
    $oid = (int) $om['Id'];
    $code = substr(trim((string) $om['Code']), 0, 15);
    $name = substr(trim((string) $om['Name']), 0, 255);
    $brNew = $brandMap[(int) ($om['BrandId'] ?? 0)] ?? null;
    $note = mig_str_or_null($om['Note'] ?? null, 2000);
    $cu = mig_str_or_null($om['CreatedUser'] ?? null, 255);
    $cd = mig_dt($om['CreatedDate'] ?? null) ?? date('Y-m-d H:i:s');
    $ex = $db->query("SELECT id FROM model_units WHERE company_id = {$dstCid} AND code = '" . $db->real_escape_string($code) . "' LIMIT 1")->fetch_assoc();
    if ($ex) {
        $modelMap[$oid] = (int) $ex['id'];
    } else {
        $st = $db->prepare("INSERT INTO model_units (company_id, brand_id, code, name, note, is_active, created_user, created_date) VALUES (?, ?, ?, ?, ?, 1, ?, ?)");
        $st->bind_param('iisssss', $dstCid, $brNew, $code, $name, $note, $cu, $cd);
        $st->execute();
        $modelMap[$oid] = (int) $db->insert_id;
        $st->close();
    }
}

// Vehicle CategoryVehicles (BS -> Medium Bus, BB -> Big Bus)
$catMap = [];
$catCodeByOldId = [];
foreach ($oldCats as $oc) {
    $oid = (int) $oc['Id'];
    $code = substr(trim((string) $oc['Code']), 0, 15);
    $name = substr(trim((string) $oc['Name']), 0, 255);
    $note = mig_str_or_null($oc['Note'] ?? null, 2000);
    $cu = mig_str_or_null($oc['CreatedUser'] ?? null, 255);
    $cd = mig_dt($oc['CreatedDate'] ?? null) ?? date('Y-m-d H:i:s');
    $ex = $db->query("SELECT id FROM category_vehicles WHERE company_id = {$dstCid} AND code = '" . $db->real_escape_string($code) . "' LIMIT 1")->fetch_assoc();
    if ($ex) {
        $catMap[$oid] = (int) $ex['id'];
    } else {
        $st = $db->prepare("INSERT INTO category_vehicles (company_id, code, name, service_type, pricing_unit, note, is_active, created_user, created_date) VALUES (?, ?, ?, 'rental', 'per_day', ?, 1, ?, ?)");
        $st->bind_param('isssss', $dstCid, $code, $name, $note, $cu, $cd);
        $st->execute();
        $catMap[$oid] = (int) $db->insert_id;
        $st->close();
    }
    $catCodeByOldId[$oid] = strtoupper($code);
}

// Vehicles (handle duplicate placeholder FrameNumber / MachineNumber safely)
$vehMap = [];
$usedFrames = [];
$usedMachines = [];
$exVRes = $db->query("SELECT id, vehicle_number, frame_number, machine_number FROM vehicles WHERE company_id = {$dstCid}");
while ($r = $exVRes->fetch_assoc()) {
    if (!empty($r['frame_number'])) $usedFrames[$r['frame_number']] = true;
    if (!empty($r['machine_number'])) $usedMachines[$r['machine_number']] = true;
}
foreach ($oldVehs as $ov) {
    $oid = (int) $ov['Id'];
    $plate = substr(trim((string) $ov['VehicleNumber']), 0, 15);
    $ex = $db->query("SELECT id FROM vehicles WHERE company_id = {$dstCid} AND vehicle_number = '" . $db->real_escape_string($plate) . "' LIMIT 1")->fetch_assoc();
    if ($ex) {
        $vehMap[$oid] = (int) $ex['id'];
        continue;
    }
    $brNew = $brandMap[(int) ($ov['BrandId'] ?? 0)] ?? null;
    $muNew = $modelMap[(int) ($ov['ModelUnitId'] ?? 0)] ?? null;
    $catOld = (int) ($ov['CategoryVehicleId'] ?? 0);
    $catNew = $catMap[$catOld] ?? null;
    $catCode = $catCodeByOldId[$catOld] ?? '';
    $vehCatEnum = $catCode === 'BS' ? 'Medium Bus' : 'Big Bus';

    $frame = mig_str_or_null($ov['FrameNumber'] ?? null, 50);
    $machine = mig_str_or_null($ov['MachineNumber'] ?? null, 50);
    $extraNote = [];
    if ($frame === null) {
        $frame = 'LIZ-F-' . str_pad((string) $oid, 4, '0', STR_PAD_LEFT);
    } elseif (isset($usedFrames[$frame])) {
        if ($frame !== 'MK01111111111111') $extraNote[] = "No Rangka (duplikat): {$frame}";
        $frame = 'LIZ-F-' . str_pad((string) $oid, 4, '0', STR_PAD_LEFT);
    }
    $usedFrames[$frame] = true;

    if ($machine === null) {
        $machine = 'LIZ-M-' . str_pad((string) $oid, 4, '0', STR_PAD_LEFT);
    } elseif (isset($usedMachines[$machine])) {
        if ($machine !== 'MK01111111111111') $extraNote[] = "No Mesin (duplikat): {$machine}";
        $machine = 'LIZ-M-' . str_pad((string) $oid, 4, '0', STR_PAD_LEFT);
    }
    $usedMachines[$machine] = true;

    $note = mig_str_or_null($ov['Note'] ?? null, 1800);
    if ($extraNote) {
        $note = trim(($note ? $note . "\n" : '') . implode(' | ', $extraNote));
    }
    $seat = isset($ov['Seat']) && is_numeric($ov['Seat']) ? (int) $ov['Seat'] : null;
    $year = isset($ov['ProductionYear']) && is_numeric($ov['ProductionYear']) && (int) $ov['ProductionYear'] > 1900 ? (int) $ov['ProductionYear'] : 2020;
    $color = mig_str_or_null($ov['VehicleColor'] ?? null, 50) ?: '-';
    $bpkb = mig_str_or_null($ov['BpkbNumber'] ?? null, 50);
    $taxDue = mig_date($ov['TaxDue'] ?? null);
    $stnkDue = mig_date($ov['StnkDue'] ?? null);
    $kirDue = mig_date($ov['KirDue'] ?? null);
    $own = ((int) ($ov['Ownership'] ?? 0)) === 1 ? 'Mitra / Sewa' : 'Milik Sendiri';
    $cu = mig_str_or_null($ov['CreatedUser'] ?? null, 255);
    $cd = mig_dt($ov['CreatedDate'] ?? null) ?? date('Y-m-d H:i:s');

    $st = $db->prepare(
        "INSERT INTO vehicles
            (company_id, brand_id, model_unit_id, vehicle_category, category_vehicle_id,
             frame_number, machine_number, seat, production_year, vehicle_color, vehicle_number,
             bpkb_number, tax_due, stnk_due, kir_due, ownership, note, is_active, created_user, created_date)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)"
    );
    $st->bind_param(
        'iiisissiissssssssss',
        $dstCid, $brNew, $muNew, $vehCatEnum, $catNew,
        $frame, $machine, $seat, $year, $color, $plate,
        $bpkb, $taxDue, $stnkDue, $kirDue, $own, $note, $cu, $cd
    );
    $st->execute();
    $vehMap[$oid] = (int) $db->insert_id;
    $st->close();
}

// Passengers (batch insert missing codes)
$paxMap = [];
$exPaxRes = $db->query("SELECT id, code FROM passengers WHERE company_id = {$dstCid}");
while ($r = $exPaxRes->fetch_assoc()) {
    // store existing code -> id in temp map
    $paxCodeToId[$r['code']] = (int) $r['id'];
}
$insPax = $db->prepare("INSERT INTO passengers (company_id, code, name, phone_number, email, note, created_user, created_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
foreach ($oldPaxs as $op) {
    $oid = (int) $op['Id'];
    $code = substr(trim((string) $op['Code']), 0, 15);
    if (isset($paxCodeToId[$code])) {
        $paxMap[$oid] = $paxCodeToId[$code];
        continue;
    }
    $name = substr(trim((string) $op['Name']), 0, 255);
    $phone = mig_phone($op['CountryCode'] ?? '', $op['PhoneNumber'] ?? '');
    $email = mig_str_or_null($op['Email'] ?? null, 100);
    $note = mig_str_or_null($op['Note'] ?? null, 2000);
    $cu = mig_str_or_null($op['CreatedUser'] ?? null, 255);
    $cd = mig_dt($op['CreatedDate'] ?? null) ?? date('Y-m-d H:i:s');
    $insPax->bind_param('isssssss', $dstCid, $code, $name, $phone, $email, $note, $cu, $cd);
    $insPax->execute();
    $nid = (int) $db->insert_id;
    $paxMap[$oid] = $nid;
    $paxCodeToId[$code] = $nid;
}
$insPax->close();

// Commission Regulations
$regDetailsByReg = [];
foreach ($data['Rental.RentalCarRegulationEmployeeDetail'] as $rd) {
    $regDetailsByReg[(int) ($rd['RentalCarRegulationEmployeeId'] ?? 0)][] = $rd;
}
$roleEnumMap = ['0' => 'Sopir', '1' => 'Kernet', '2' => 'Montir', '3' => 'BBM', '4' => 'Agen'];
$exRegKeys = [];
$resR = $db->query("SELECT category_vehicle_id, trip, start_date FROM rental_car_regulation_employees WHERE company_id = {$dstCid}");
while ($rr = $resR->fetch_assoc()) {
    $exRegKeys[(int) $rr['category_vehicle_id'] . '|' . (int) $rr['trip'] . '|' . $rr['start_date']] = true;
}
$insReg = $db->prepare(
    "INSERT INTO rental_car_regulation_employees
        (company_id, category_vehicle_id, trip, start_date, end_date, type, amount, note, created_user, created_date)
     VALUES (?, ?, ?, ?, ?, 'Komisi', ?, ?, ?, ?)"
);
$insRegDet = $db->prepare(
    "INSERT INTO rental_car_regulation_employee_details
        (regulation_id, line_no, employee_type, calc_type, amount, created_user, created_date)
     VALUES (?, ?, ?, ?, ?, ?, ?)"
);
foreach ($oldRegs as $or) {
    $oid = (int) $or['Id'];
    $catNew = $catMap[(int) ($or['CategoryVehicleId'] ?? 0)] ?? null;
    if (!$catNew) continue;
    $trip = (int) ($or['Trip'] ?? 1);
    $sd = mig_date($or['StartDate'] ?? null) ?? '2025-01-01';
    $rKey = $catNew . '|' . $trip . '|' . $sd;
    if (isset($exRegKeys[$rKey])) {
        continue;
    }
    $exRegKeys[$rKey] = true;
    $ed = mig_date($or['EndDate'] ?? null) ?? '9999-12-31';
    $note = mig_str_or_null($or['Note'] ?? null, 2000);
    $cu = mig_str_or_null($or['CreatedUser'] ?? null, 255);
    $cd = mig_dt($or['CreatedDate'] ?? null) ?? date('Y-m-d H:i:s');
    $dets = $regDetailsByReg[$oid] ?? [];
    $sumAmt = 0.0;
    foreach ($dets as $d) {
        $sumAmt += (float) ($d['Amount'] ?? 0);
    }
    $insReg->bind_param('iiissdsss', $dstCid, $catNew, $trip, $sd, $ed, $sumAmt, $note, $cu, $cd);
    $insReg->execute();
    $newRegId = (int) $db->insert_id;
    $lineNo = 0;
    foreach ($dets as $d) {
        $lineNo++;
        $empType = $roleEnumMap[(string) ($d['EmployeeRole'] ?? '0')] ?? 'Sopir';
        $calcType = ((string) ($d['Type'] ?? '0')) === '1' ? 'Persentase' : 'Tetap';
        $amt = (float) ($d['Amount'] ?? 0);
        $dCu = mig_str_or_null($d['CreatedUser'] ?? null, 255);
        $dCd = mig_dt($d['CreatedDate'] ?? null) ?? $cd;
        $insRegDet->bind_param('iissdss', $newRegId, $lineNo, $empType, $calcType, $amt, $dCu, $dCd);
        $insRegDet->execute();
    }
}
$insReg->close();
$insRegDet->close();

// Users & user_companies (role_id = 2 Admin Perusahaan)
$migratedUsers = [];
$passHash = password_hash($defaultUserPass, PASSWORD_BCRYPT);
foreach ($oldUsers as $ou) {
    $uname = substr(trim((string) ($ou['UserName'] ?? '')), 0, 100);
    if ($uname === '') {
        continue;
    }
    $fullName = trim(trim((string) ($ou['FirstName'] ?? '')) . ' ' . trim((string) ($ou['LastName'] ?? '')));
    if ($fullName === '') $fullName = $uname;
    $email = mig_str_or_null($ou['Email'] ?? null, 100) ?: (preg_replace('/[^a-z0-9._-]/i', '', strtolower($uname)) . '@lizwisata.local');
    $phone = mig_str_or_null($ou['PhoneNumber'] ?? null, 20);
    $isAct = !empty($ou['IsActive']) ? 1 : 0;
    $exU = $db->query("SELECT id FROM users WHERE username = '" . $db->real_escape_string($uname) . "' LIMIT 1")->fetch_assoc();
    if ($exU) {
        $uid = (int) $exU['id'];
        $statusU = 'existing';
    } else {
        $roleId = 2;
        $st = $db->prepare("INSERT INTO users (username, email, password, full_name, phone_number, role_id, company_id, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $st->bind_param('sssssiii', $uname, $email, $passHash, $fullName, $phone, $roleId, $dstCid, $isAct);
        $st->execute();
        $uid = (int) $db->insert_id;
        $st->close();
        $statusU = 'created';
    }
    $db->query("INSERT IGNORE INTO user_companies (user_id, company_id) VALUES ({$uid}, {$dstCid})");
    $migratedUsers[] = "{$uname} (#{$uid}, {$statusU})";
}

echo sprintf(
    "  Master ok: br=%d struct=%d title=%d pos=%d emp=%d brand=%d model=%d cat=%d veh=%d pax=%d users=[%s]\n",
    count($branchMap), count($structMap), count($titleMap), count($posMap), count($empMap),
    count($brandMap), count($modelMap), count($catMap), count($vehMap), count($paxMap), implode(', ', $migratedUsers)
);

// 4. Rental Bookings, Invoices, Status History, Crew, Payments -> Cash
echo "[4/7] Menyiapkan transaksi booking, kru, pembayaran, BBM ...\n";

$usedDocsGlobal = [];
$res = $db->query("SELECT document_number FROM invoices");
while ($r = $res->fetch_row()) $usedDocsGlobal[$r[0]] = true;
$res = $db->query("SELECT document_number FROM rental_car_bookings WHERE company_id = {$dstCid}");
while ($r = $res->fetch_row()) $usedDocsGlobal[$r[0]] = true;

$exBookByDoc = [];
$res = $db->query("SELECT id, document_number FROM rental_car_bookings WHERE company_id = {$dstCid}");
while ($r = $res->fetch_assoc()) $exBookByDoc[$r['document_number']] = (int) $r['id'];

$crewByOldBooking = [];
foreach ($data['Rental.RentalCarBookingEmployee'] as $be) {
    $crewByOldBooking[(int) ($be['RentalCarBookingId'] ?? 0)][] = $be;
}
$payByOldBooking = [];
foreach ($data['Rental.RentalCarBookingPayment'] as $bp) {
    $payByOldBooking[(int) ($bp['RentalCarBookingId'] ?? 0)][] = $bp;
}

// Resolve payment method IDs (TUNAI & TRANSFER)
$pmList = finance_active_payment_methods($dstCid);
$pmTunaiId = null;
$pmTransferId = null;
foreach ($pmList as $pm) {
    $c = strtoupper((string) $pm['code']);
    if (($c === 'TUNAI' || $c === 'CASH') && $pmTunaiId === null) $pmTunaiId = (int) $pm['id'];
    if ($c === 'TRANSFER' && $pmTransferId === null) $pmTransferId = (int) $pm['id'];
}
if (!$pmTransferId) $pmTransferId = finance_resolve_payment_method_id($dstCid, 'Transfer');
if (!$pmTunaiId) $pmTunaiId = finance_resolve_payment_method_id($dstCid, 'Tunai');

usort($oldBookings, static fn ($a, $b) => ((int) $a['Id']) <=> ((int) $b['Id']));

$docSeenInRun = [];
$todayCutoff = '2026-12-02';
$invSeqByYear = [];
$res = $db->query("SELECT invoice_no FROM invoices WHERE company_id = {$dstCid}");
while ($r = $res->fetch_row()) {
    if (preg_match('/(\d{4})\/(\d+)$/', (string) $r[0], $m)) {
        $y = $m[1];
        $invSeqByYear[$y] = max($invSeqByYear[$y] ?? 0, (int) $m[2]);
    }
}

$existingBookingsCount = count($exBookByDoc);
$insertedBookings = 0;
$insertedInvoices = 0;
$insertedCrew = 0;
$insertedPayments = 0;
$insertedBbmCash = 0;
$maxRentalDocNum = 0;

$firstDistByCity = [];
$fallbackDistId = 1;
$resD = $db->query('SELECT id, city_id FROM districts ORDER BY id');
while ($dr = $resD->fetch_assoc()) {
    $dId = (int) $dr['id'];
    $cId = (int) $dr['city_id'];
    if (!isset($firstDistByCity[$cId])) {
        $firstDistByCity[$cId] = $dId;
    }
}
$cip = $db->query("SELECT id FROM districts WHERE code = '36.71.05' LIMIT 1")->fetch_row()[0] ?? null;
if ($cip) $fallbackDistId = (int) $cip;

if ($existingBookingsCount === count($oldBookings) && $existingBookingsCount > 0) {
    echo "  [SKIP] Semua {$existingBookingsCount} booking rental LIZ sudah ada di DB.\n";
} else {
    $db->begin_transaction();
    try {
        $insBk = $db->prepare(
            "INSERT INTO rental_car_bookings
                (company_id, branch_id, document_number, date, start_date, end_date, trip, time,
                 pickup_address, pickup_point_province_id, pickup_point_city_id, pickup_point_district_id,
                 delivery_address, delivery_point_province_id, delivery_point_city_id, delivery_point_district_id,
                 total_price, bbm, total_operational_cost, total_payment,
                 category_vehicle_id, vehicle_id, passenger_id, note, created_user, created_date, modified_user, modified_date)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $insHist = $db->prepare(
            "INSERT INTO booking_status_history (company_id, booking_type, booking_id, from_status, to_status, reason, changed_by, changed_at)
             VALUES (?, 'rental', ?, 'draft', ?, 'Migrasi data LIZ Wisata Alam Indah', ?, ?)"
        );
        $insInv = $db->prepare(
            "INSERT INTO invoices
                (company_id, branch_id, booking_type, booking_id, invoice_no, document_number, status,
                 subtotal, tax_percent, tax_amount, total, payment_method_id, issued_at, note, created_user, created_date, modified_user, modified_date)
             VALUES (?, ?, 'rental', ?, ?, ?, ?, ?, 0.00, 0.00, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $insCrew = $db->prepare(
            "INSERT INTO booking_cost_lines
                (company_id, booking_type, booking_id, cost_type, amount, employee_id, premi_amount, created_user, created_date)
             VALUES (?, 'rental', ?, ?, ?, ?, ?, ?, ?)"
        );
        $insPayLine = $db->prepare(
            "INSERT INTO booking_cost_lines
                (company_id, booking_type, booking_id, cost_type, description, amount, payment_method_id, note, created_user, created_date)
             VALUES (?, 'rental', ?, 'payment', ?, ?, ?, ?, ?, ?)"
        );
        $insCash = $db->prepare(
            "INSERT INTO cash_transactions
                (company_id, date, direction, amount, category, description, source_type, source_id, created_user, created_date)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );

        foreach ($oldBookings as $ob) {
            $oldBkId = (int) $ob['Id'];
            $baseDoc = substr(trim((string) $ob['DocumentNumber']), 0, 32);
            $cnt = ($docSeenInRun[$baseDoc] ?? 0) + 1;
            $docSeenInRun[$baseDoc] = $cnt;
            $docNo = $cnt === 1 ? $baseDoc : ($baseDoc . '-' . str_pad((string) $cnt, 2, '0', STR_PAD_LEFT));
            while ($cnt === 1 && isset($exBookByDoc[$docNo])) {
                // Sudah dimigrasi sebelumnya
                break;
            }
            if (isset($exBookByDoc[$docNo])) {
                continue;
            }
            $sfx = 1;
            while (isset($usedDocsGlobal[$docNo])) {
                $sfx++;
                $docNo = $baseDoc . '-L' . $sfx;
            }
            $usedDocsGlobal[$docNo] = true;
            if (ctype_digit($baseDoc)) {
                $maxRentalDocNum = max($maxRentalDocNum, (int) $baseDoc);
            }

            $brNew = $branchMap[(int) ($ob['BranchId'] ?? 0)] ?? $defaultBranchId;
            $bkDate = mig_date($ob['Date'] ?? null) ?? '2025-01-01';
            $sDate = mig_date($ob['StartDate'] ?? null) ?? $bkDate;
            $eDate = mig_date($ob['EndDate'] ?? null) ?? $sDate;
            $trip = (float) ($ob['Trip'] ?? 1);
            $bkTime = mig_time($ob['Time'] ?? null) ?? '06:00:00';
            $pkAddr = mig_str_or_null($ob['PickupAddress'] ?? null, 2000);
            $pkProv = $provMap[(int) ($ob['PickupPointProvinceId'] ?? 0)] ?? null;
            $pkCity = $cityMap[(int) ($ob['PickupPointCityId'] ?? 0)] ?? null;
            $pkDist = $distMap[(int) ($ob['PickupPointDistrictId'] ?? 0)] ?? ($pkCity ? ($firstDistByCity[$pkCity] ?? $fallbackDistId) : $fallbackDistId);
            $dlAddr = mig_str_or_null($ob['DeliveryAddress'] ?? null, 2000);
            $dlProv = $provMap[(int) ($ob['DeliveryPointProvinceId'] ?? 0)] ?? null;
            $dlCity = $cityMap[(int) ($ob['DeliveryPointCityId'] ?? 0)] ?? null;
            $dlDist = $distMap[(int) ($ob['DeliveryPointDistrictId'] ?? 0)] ?? ($dlCity ? ($firstDistByCity[$dlCity] ?? $fallbackDistId) : $fallbackDistId);

            $totPrice = round((float) ($ob['TotalPrice'] ?? 0), 2);
            $bbm = round((float) ($ob['BBM'] ?? 0), 2);
            $totOps = round((float) ($ob['TotalOperationalCost'] ?? 0), 2);
            $totPay = round((float) ($ob['TotalPayment'] ?? 0), 2);
            $catNew = $catMap[(int) ($ob['CategoryVehicleId'] ?? 0)] ?? null;
            $vehNew = $vehMap[(int) ($ob['VehicleId'] ?? 0)] ?? null;
            $paxNew = $paxMap[(int) ($ob['PassengerId'] ?? 0)] ?? null;
            $note = mig_str_or_null($ob['Note'] ?? null, 2000);
            $cu = mig_str_or_null($ob['CreatedUser'] ?? null, 255);
            $cd = mig_dt($ob['CreatedDate'] ?? null) ?? ($bkDate . ' 00:00:00');
            $mu = mig_str_or_null($ob['ModifiedUser'] ?? null, 255);
            $md = mig_dt($ob['ModifiedDate'] ?? null);

            $insBk->bind_param(
                'iissssdssiiisiiiddddiiisssss',
                $dstCid, $brNew, $docNo, $bkDate, $sDate, $eDate, $trip, $bkTime,
                $pkAddr, $pkProv, $pkCity, $pkDist,
                $dlAddr, $dlProv, $dlCity, $dlDist,
                $totPrice, $bbm, $totOps, $totPay,
                $catNew, $vehNew, $paxNew, $note, $cu, $cd, $mu, $md
            );
            $insBk->execute();
            $newBkId = (int) $db->insert_id;
            $insertedBookings++;

            $bkStatus = $eDate < $todayCutoff ? 'done' : 'scheduled';
            $changedBy = $cu ?? 'migration';
            $insHist->bind_param('iisss', $dstCid, $newBkId, $bkStatus, $changedBy, $cd);
            $insHist->execute();

            // Invoice
            $yr = substr($bkDate, 0, 4);
            $invSeqByYear[$yr] = ($invSeqByYear[$yr] ?? 0) + 1;
            $invNo = 'INV-LIZ/' . $yr . '/' . str_pad((string) $invSeqByYear[$yr], 5, '0', STR_PAD_LEFT);
            $invStatus = ($totPrice <= 0 || $totPay >= $totPrice - 0.01) ? 'paid' : ($totPay > 0.01 ? 'partial' : 'unpaid');
            $invPmId = $pmTransferId;
            $insInv->bind_param(
                'iiisssddissssss',
                $dstCid, $brNew, $newBkId, $invNo, $docNo, $invStatus,
                $totPrice, $totPrice, $invPmId, $cd, $note, $cu, $cd, $mu, $md
            );
            $insInv->execute();
            $newInvId = (int) $db->insert_id;
            $insertedInvoices++;

            // Crew rows (Pola B — tidak masuk cash_transactions)
            foreach ($crewByOldBooking[$oldBkId] ?? [] as $be) {
                $empNew = $empMap[(int) ($be['EmployeeId'] ?? 0)] ?? null;
                $cRole = $roleEnumMap[(string) ($be['EmployeeRole'] ?? '0')] ?? 'Sopir';
                $cAmt = round((float) ($be['Amount'] ?? 0), 2);
                $cCu = mig_str_or_null($be['CreatedUser'] ?? null, 255) ?? $cu;
                $cCd = mig_dt($be['CreatedDate'] ?? null) ?? $cd;
                $insCrew->bind_param('iisdidss', $dstCid, $newBkId, $cRole, $cAmt, $empNew, $cAmt, $cCu, $cCd);
                $insCrew->execute();
                $insertedCrew++;
            }

            // Payment rows + Cash Transactions (booking_payment)
            $invDescKey = 'INV#' . $newInvId;
            foreach ($payByOldBooking[$oldBkId] ?? [] as $bp) {
                $pAmt = round((float) ($bp['Amount'] ?? 0), 2);
                if ($pAmt <= 0.001) {
                    continue;
                }
                $isTunai = ((string) ($bp['PaymentMethod'] ?? '1')) === '0';
                $pmId = $isTunai ? $pmTunaiId : $pmTransferId;
                $pmLbl = $isTunai ? 'Tunai' : 'Transfer';
                $ptLbl = ((string) ($bp['PaymentType'] ?? '0')) === '1' ? 'Pelunasan' : 'Down Payment (DP)';
                $payDate = mig_date($bp['Date'] ?? null) ?? $bkDate;
                $payNote = $ptLbl . ' | ' . $pmLbl;
                $pCu = mig_str_or_null($bp['CreatedUser'] ?? null, 255) ?? $cu;
                $pCd = $payDate . ' 00:00:00';

                $insPayLine->bind_param('iisdisss', $dstCid, $newBkId, $invDescKey, $pAmt, $pmId, $payNote, $pCu, $pCd);
                $insPayLine->execute();
                $newBclId = (int) $db->insert_id;
                $insertedPayments++;

                $cashDir = 'in';
                $cashCat = 'Pendapatan Rental';
                $cashDesc = "Pembayaran {$invNo} ({$docNo}) — {$payNote}";
                $srcType = 'booking_payment';
                $insCash->bind_param('issdsssiss', $dstCid, $payDate, $cashDir, $pAmt, $cashCat, $cashDesc, $srcType, $newBclId, $pCu, $pCd);
                $insCash->execute();
            }

            // BBM Rental -> Cash Transactions (booking_bbm)
            if ($bbm > 0.001) {
                $cashDir = 'out';
                $cashCat = 'BBM';
                $cashDesc = "BBM Sewa {$docNo}";
                $srcType = 'booking_bbm';
                $insCash->bind_param('issdsssiss', $dstCid, $bkDate, $cashDir, $bbm, $cashCat, $cashDesc, $srcType, $newBkId, $cu, $cd);
                $insCash->execute();
                $insertedBbmCash++;
            }
        }

        $insBk->close();
        $insHist->close();
        $insInv->close();
        $insCrew->close();
        $insPayLine->close();
        $insCash->close();
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
    echo "  Inserted: bookings={$insertedBookings}, invoices={$insertedInvoices}, crew={$insertedCrew}, payments={$insertedPayments}, bbm_cash={$insertedBbmCash}\n";
}

// 5. Legacy BudgetTransaction
echo "[5/7] Migrasi Finance.BudgetTransaction ({$dstCid}) ...\n";
$exBtIds = [];
$res = $db->query("SELECT source_id FROM cash_transactions WHERE company_id = {$dstCid} AND source_type = 'legacy_budget_tx' AND source_id IS NOT NULL");
while ($r = $res->fetch_row()) $exBtIds[(int) $r[0]] = true;

$insertedBt = 0;
$db->begin_transaction();
try {
    $insCash = $db->prepare(
        "INSERT INTO cash_transactions
            (company_id, date, direction, amount, category, description, source_type, source_id, created_user, created_date, modified_user, modified_date)
         VALUES (?, ?, ?, ?, ?, ?, 'legacy_budget_tx', ?, ?, ?, ?, ?)"
    );
    foreach ($oldBudgets as $bt) {
        $oldId = (int) ($bt['Id'] ?? 0);
        if ($oldId <= 0 || isset($exBtIds[$oldId])) {
            continue;
        }
        $catId = (int) ($bt['CategoryId'] ?? 6);
        $ind = (int) ($bt['Indicator'] ?? 1);
        $amt = round((float) ($bt['Amount'] ?? 0), 2);
        if ($amt <= 0.001) {
            continue;
        }
        if ($catId === 5) {
            $dir = 'in';
            $catName = 'Pemasukan Lainnya';
        } elseif ($catId === 7) {
            $dir = 'out';
            $catName = 'Pengeluaran Sparepart';
        } else {
            $dir = $ind === 0 ? 'in' : 'out';
            $catName = $ind === 0 ? 'Pemasukan Lainnya' : 'Pengeluaran Lainnya';
        }
        $dt = mig_date($bt['Date'] ?? null) ?? '2025-01-01';
        $desc = mig_str_or_null($bt['Note'] ?? null, 1000) ?: $catName;
        $cu = mig_str_or_null($bt['CreatedUser'] ?? null, 255);
        $cd = mig_dt($bt['CreatedDate'] ?? null) ?? ($dt . ' 00:00:00');
        $mu = mig_str_or_null($bt['ModifiedUser'] ?? null, 255);
        $md = mig_dt($bt['ModifiedDate'] ?? null);

        $insCash->bind_param('issdssissss', $dstCid, $dt, $dir, $amt, $catName, $desc, $oldId, $cu, $cd, $mu, $md);
        $insCash->execute();
        $insertedBt++;
    }
    $insCash->close();
    $db->commit();
} catch (Throwable $e) {
    $db->rollback();
    throw $e;
}
echo "  Inserted BudgetTransaction: {$insertedBt}\n";

// 6. HumanPayroll.SalaryAdjustment + SalaryAdjustmentEmployee -> salary_adjustments + salary_adjustment_employees + cash_transactions (salary_adjustment)
echo "[6/7] Migrasi HumanPayroll.SalaryAdjustment ({$dstCid}) -> modul Upah & Gaji Harian + Buku Kas ...\n";
salary_adj_ensure_schema();

// Hapus entri agregat sementara legacy_salary_adj agar digantikan oleh source_type='salary_adjustment' tanpa duplikasi kas
$db->query("DELETE FROM cash_transactions WHERE company_id = {$dstCid} AND source_type = 'legacy_salary_adj'");

$compIdByOldId   = [];
$compNameByOldId = [];
$chkPcStmt = $db->prepare('SELECT id, name FROM payroll_components WHERE company_id = ? AND (code = ? OR LOWER(TRIM(name)) = LOWER(TRIM(?))) LIMIT 1');
$insPcStmt = $db->prepare('INSERT INTO payroll_components (company_id, code, name, is_active, note, created_user, created_date) VALUES (?, ?, ?, 1, ?, ?, ?)');
foreach ($data['HumanPayroll.PayrollComponent'] as $pc) {
    if ((int) ($pc['CompanyId'] ?? $srcCid) !== $srcCid) {
        continue;
    }
    $oldPcId   = (int) ($pc['Id'] ?? 0);
    $pcName    = mig_str_or_null($pc['Name'] ?? null, 100) ?: 'Upah Dasar Harian';
    $pcCodeRaw = strtoupper(trim((string) ($pc['Code'] ?? '')));
    $pcCode    = mb_substr($pcCodeRaw !== '' ? $pcCodeRaw : ('PC' . $oldPcId), 0, 15, 'UTF-8');
    $pcNote    = mig_str_or_null($pc['Note'] ?? null, 2000);
    $pcCu      = mig_str_or_null($pc['CreatedUser'] ?? null, 255) ?? 'SYS';
    $pcCd      = mig_dt($pc['CreatedDate'] ?? null) ?? date('Y-m-d H:i:s');

    $chkPcStmt->bind_param('iss', $dstCid, $pcCode, $pcName);
    $chkPcStmt->execute();
    $exPc = $chkPcStmt->get_result()->fetch_assoc();
    if ($exPc) {
        $newPcId = (int) $exPc['id'];
        $pcName  = (string) $exPc['name'];
    } else {
        $insPcStmt->bind_param('isssss', $dstCid, $pcCode, $pcName, $pcNote, $pcCu, $pcCd);
        $insPcStmt->execute();
        $newPcId = (int) $db->insert_id;
    }
    $compIdByOldId[$oldPcId]   = $newPcId;
    $compNameByOldId[$oldPcId] = $pcName;
}
$chkPcStmt->close();
$insPcStmt->close();

$saeBySaId = [];
$missingSalEmps = 0;
foreach ($data['HumanPayroll.SalaryAdjustmentEmployee'] as $sae) {
    $saId = (int) ($sae['SalaryAdjustmentId'] ?? 0);
    $oldEid = (int) ($sae['EmployeeId'] ?? 0);
    if (!isset($empMap[$oldEid])) {
        $missingSalEmps++;
        continue;
    }
    $saeBySaId[$saId][] = $sae;
}
if ($missingSalEmps > 0) {
    throw new RuntimeException("Ditemukan {$missingSalEmps} baris SalaryAdjustmentEmployee tanpa padanan EmployeeId.");
}

$exAdjByDoc = [];
$res = $db->query("SELECT id, document_number FROM salary_adjustments WHERE company_id = {$dstCid}");
while ($r = $res->fetch_assoc()) $exAdjByDoc[(string) $r['document_number']] = (int) $r['id'];

$exCashSalIds = [];
$res = $db->query("SELECT source_id FROM cash_transactions WHERE company_id = {$dstCid} AND source_type = 'salary_adjustment' AND source_id IS NOT NULL");
while ($r = $res->fetch_row()) $exCashSalIds[(int) $r[0]] = true;

usort($oldSalAdjs, static fn ($a, $b) => ((int) $a['Id']) <=> ((int) $b['Id']));

$insertedSaDocs = 0;
$insertedSaLines = 0;
$insertedSaCash = 0;
$db->begin_transaction();
try {
    $insAdj = $db->prepare(
        "INSERT INTO salary_adjustments
            (company_id, document_number, date, payroll_component_id, component_name, total_amount, employee_count, note, created_user, created_date, modified_user, modified_date)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $updAdjComp = $db->prepare(
        "UPDATE salary_adjustments
            SET payroll_component_id = ?, component_name = ?
          WHERE id = ? AND company_id = ? AND (payroll_component_id IS NULL OR payroll_component_id != ?)"
    );
    $insAdjLine = $db->prepare(
        "INSERT INTO salary_adjustment_employees
            (salary_adjustment_id, company_id, employee_id, amount, created_user, created_date, modified_user, modified_date)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $insCash = $db->prepare(
        "INSERT INTO cash_transactions
            (company_id, date, direction, amount, category, description, source_type, source_id, created_user, created_date)
         VALUES (?, ?, 'out', ?, 'Biaya Gaji Karyawan', ?, 'salary_adjustment', ?, ?, ?)"
    );

    foreach ($oldSalAdjs as $sa) {
        $oldId = (int) ($sa['Id'] ?? 0);
        if ($oldId <= 0) {
            continue;
        }
        $linesForDoc = $saeBySaId[$oldId] ?? [];
        $totAmt = 0.0;
        foreach ($linesForDoc as $ln) {
            $totAmt += (float) ($ln['Amount'] ?? 0);
        }
        $totAmt = round($totAmt, 2);
        $empCnt = count($linesForDoc);

        $dt = mig_date($sa['Date'] ?? null) ?? '2025-01-01';
        $docNo = mb_substr(trim((string) ($sa['DocumentNumber'] ?? '')), 0, 40, 'UTF-8');
        if ($docNo === '') {
            $docNo = 'GAJI-LEG-' . $oldId;
        }
        $oldPcId  = (int) ($sa['PayrollComponentId'] ?? 0);
        $compName = $compNameByOldId[$oldPcId] ?? 'Upah Dasar Harian';
        $pcId     = $compIdByOldId[$oldPcId] ?? salary_adj_resolve_component($dstCid, 0, $compName)['id'];
        $notePart = mig_str_or_null($sa['Note'] ?? null, 2000);
        $cu = mig_str_or_null($sa['CreatedUser'] ?? null, 255) ?? 'SYS';
        $cd = mig_dt($sa['CreatedDate'] ?? null) ?? ($dt . ' 00:00:00');
        $mu = mig_str_or_null($sa['ModifiedUser'] ?? null, 255);
        $md = mig_dt($sa['ModifiedDate'] ?? null);

        if (isset($exAdjByDoc[$docNo])) {
            $newAdjId = $exAdjByDoc[$docNo];
            if ($pcId !== null) {
                $updAdjComp->bind_param('isiii', $pcId, $compName, $newAdjId, $dstCid, $pcId);
                $updAdjComp->execute();
            }
        } else {
            $insAdj->bind_param('issisdisssss', $dstCid, $docNo, $dt, $pcId, $compName, $totAmt, $empCnt, $notePart, $cu, $cd, $mu, $md);
            $insAdj->execute();
            $newAdjId = (int) $db->insert_id;
            $exAdjByDoc[$docNo] = $newAdjId;
            $insertedSaDocs++;

            foreach ($linesForDoc as $ln) {
                $newEmpId = $empMap[(int) $ln['EmployeeId']];
                $lAmt = round((float) ($ln['Amount'] ?? 0), 2);
                $lCu = mig_str_or_null($ln['CreatedUser'] ?? null, 255) ?? $cu;
                $lCd = mig_dt($ln['CreatedDate'] ?? null) ?? $cd;
                $lMu = mig_str_or_null($ln['ModifiedUser'] ?? null, 255);
                $lMd = mig_dt($ln['ModifiedDate'] ?? null);
                $insAdjLine->bind_param('iiidssss', $newAdjId, $dstCid, $newEmpId, $lAmt, $lCu, $lCd, $lMu, $lMd);
                $insAdjLine->execute();
                $insertedSaLines++;
            }
        }

        if ($totAmt > 0.001 && !isset($exCashSalIds[$newAdjId])) {
            $desc = "{$compName} ({$docNo}) — {$empCnt} karyawan" . ($notePart ? ' | ' . mb_substr($notePart, 0, 300, 'UTF-8') : '');
            $insCash->bind_param('isdsiss', $dstCid, $dt, $totAmt, $desc, $newAdjId, $cu, $cd);
            $insCash->execute();
            $exCashSalIds[$newAdjId] = true;
            $insertedSaCash++;
        }
    }

    $insAdj->close();
    $updAdjComp->close();
    $insAdjLine->close();
    $insCash->close();
    $db->commit();
} catch (Throwable $e) {
    $db->rollback();
    throw $e;
}
echo "  Inserted SalaryAdjustment: docs={$insertedSaDocs}, lines={$insertedSaLines}, cash={$insertedSaCash}\n";

// Update document_sequences for INV LIZ
$maxInvNo = (int) ($db->query("SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(invoice_no, '/', -1) AS UNSIGNED)), 0) FROM invoices WHERE company_id = {$dstCid}")->fetch_row()[0] ?? 0);
if ($maxInvNo > 0) {
    $db->query("INSERT INTO document_sequences (company_id, doc_type, last_no) VALUES ({$dstCid}, 'INV', {$maxInvNo}) ON DUPLICATE KEY UPDATE last_no = GREATEST(last_no, {$maxInvNo})");
}

// 7. Verification / Reconciliation report
echo "\n[7/7] Rekonsiliasi Data Migrasi LIZ (#{$dstCid}) di Database:\n";
$rec = $db->query(
    "SELECT COUNT(*) AS cnt,
            ROUND(COALESCE(SUM(total_price), 0), 2) AS sum_price,
            ROUND(COALESCE(SUM(total_payment), 0), 2) AS sum_pay,
            ROUND(COALESCE(SUM(bbm), 0), 2) AS sum_bbm,
            ROUND(COALESCE(SUM(total_operational_cost), 0), 2) AS sum_ops
       FROM rental_car_bookings WHERE company_id = {$dstCid}"
)->fetch_assoc();
$recInv  = $db->query("SELECT COUNT(*) AS cnt, ROUND(COALESCE(SUM(total), 0), 2) AS sum_tot FROM invoices WHERE company_id = {$dstCid}")->fetch_assoc();
$recCrew = $db->query("SELECT COUNT(*) AS cnt, ROUND(COALESCE(SUM(amount), 0), 2) AS sum_amt FROM booking_cost_lines WHERE company_id = {$dstCid} AND cost_type != 'payment'")->fetch_assoc();
$recPay  = $db->query("SELECT COUNT(*) AS cnt, ROUND(COALESCE(SUM(amount), 0), 2) AS sum_amt FROM booking_cost_lines WHERE company_id = {$dstCid} AND cost_type = 'payment'")->fetch_assoc();
$recSa   = $db->query("SELECT COUNT(*) AS docs, COALESCE(SUM(employee_count), 0) AS emp_cnt, ROUND(COALESCE(SUM(total_amount), 0), 2) AS sum_amt FROM salary_adjustments WHERE company_id = {$dstCid}")->fetch_assoc();
$recSae  = $db->query("SELECT COUNT(*) AS lines_cnt, ROUND(COALESCE(SUM(amount), 0), 2) AS sum_amt FROM salary_adjustment_employees WHERE company_id = {$dstCid}")->fetch_assoc();
$recCash = $db->query(
    "SELECT COALESCE(source_type, 'manual') AS st, direction, COUNT(*) AS cnt, ROUND(COALESCE(SUM(amount), 0), 2) AS sum_amt
       FROM cash_transactions WHERE company_id = {$dstCid}
      GROUP BY COALESCE(source_type, 'manual'), direction ORDER BY st, direction"
)->fetch_all(MYSQLI_ASSOC);

echo "  Vehicles       : " . $db->query("SELECT COUNT(*) FROM vehicles WHERE company_id = {$dstCid}")->fetch_row()[0] . "\n";
echo "  Employees      : " . $db->query("SELECT COUNT(*) FROM employees WHERE company_id = {$dstCid}")->fetch_row()[0] . "\n";
echo "  Passengers     : " . $db->query("SELECT COUNT(*) FROM passengers WHERE company_id = {$dstCid}")->fetch_row()[0] . "\n";
echo "  Regulations    : " . $db->query("SELECT COUNT(*) FROM rental_car_regulation_employees WHERE company_id = {$dstCid}")->fetch_row()[0] . "\n";
echo "  PayrollComps   : " . $db->query("SELECT COUNT(*) FROM payroll_components WHERE company_id = {$dstCid}")->fetch_row()[0] . " (company) + " . $db->query("SELECT COUNT(*) FROM payroll_components WHERE company_id IS NULL")->fetch_row()[0] . " (global)\n";
echo "  RentalBookings : " . json_encode($rec) . "\n";
echo "  Invoices       : " . json_encode($recInv) . "\n";
echo "  CostLines Crew : " . json_encode($recCrew) . "\n";
echo "  CostLines Pay  : " . json_encode($recPay) . "\n";
echo "  SalaryAdj Docs : " . json_encode($recSa) . "\n";
echo "  SalaryAdj Lines: " . json_encode($recSae) . "\n";
echo "  CashTx Groups  :\n";
$inTot = 0.0;
$outTot = 0.0;
foreach ($recCash as $row) {
    if ($row['direction'] === 'in') $inTot += (float) $row['sum_amt'];
    else $outTot += (float) $row['sum_amt'];
    echo "    - {$row['st']} ({$row['direction']}): {$row['cnt']} rows | Rp " . number_format((float) $row['sum_amt'], 2, ',', '.') . "\n";
}
echo sprintf("  SALDO KAS LIZ  : Masuk Rp %s - Keluar Rp %s = Rp %s\n",
    number_format($inTot, 2, ',', '.'),
    number_format($outTot, 2, ',', '.'),
    number_format($inTot - $outTot, 2, ',', '.')
);
echo "Selesai.\n";
