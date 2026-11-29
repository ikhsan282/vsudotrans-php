<?php
/**
 * Seeder idempoten Paket Wisata Resmi:
 * Private Trip Pulau Pari 2H1M (Start Pelabuhan Kali Adem)
 * beserta Mitra Lokal Pulau Pari, 18 item komponen (Sheet 1 & Sheet 2),
 * dan 6 tier harga publik.
 *
 * Penggunaan CLI:
 *   php database/seeds/seed_tour_pulau_pari.php
 *   php database/seeds/seed_tour_pulau_pari.php --company=1
 *   php database/seeds/seed_tour_pulau_pari.php --company=MTM
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/tour_service.php';

$args = array_slice($argv ?? [], 1);
$companyArg = '';
foreach ($args as $arg) {
    if (str_starts_with($arg, '--company=')) {
        $companyArg = trim(substr($arg, 10));
    }
}

$db = db();
tour_ensure_schema();

// Resolve perusahaan target: default kode 'MTM', fallback id = 1
$company = null;
if ($companyArg !== '') {
    if (ctype_digit($companyArg)) {
        $cidParam = (int) $companyArg;
        $stC = $db->prepare('SELECT id, code, name, phone_number FROM companies WHERE id = ? LIMIT 1');
        $stC->bind_param('i', $cidParam);
    } else {
        $codeParam = strtoupper($companyArg);
        $stC = $db->prepare('SELECT id, code, name, phone_number FROM companies WHERE UPPER(code) = ? LIMIT 1');
        $stC->bind_param('s', $codeParam);
    }
    $stC->execute();
    $company = $stC->get_result()->fetch_assoc();
    $stC->close();
} else {
    $stC = $db->query("SELECT id, code, name, phone_number FROM companies WHERE UPPER(code) = 'MTM' ORDER BY id ASC LIMIT 1");
    $company = $stC ? $stC->fetch_assoc() : null;
    if (!$company) {
        $stC2 = $db->query('SELECT id, code, name, phone_number FROM companies WHERE id = 1 LIMIT 1');
        $company = $stC2 ? $stC2->fetch_assoc() : null;
    }
}

if (!$company) {
    fwrite(STDERR, "Gagal: perusahaan target tidak ditemukan.\n");
    exit(1);
}

$companyId = (int) $company['id'];
$stEx = $db->prepare("SELECT id FROM tour_packages WHERE company_id = ? AND code = 'PARI-2H1M-PRV' LIMIT 1");
$stEx->bind_param('i', $companyId);
$stEx->execute();
$alreadyExisted = (int) ($stEx->get_result()->fetch_column() ?: 0) > 0;
$stEx->close();

$pkgId = tour_seed_pulau_pari_sample($companyId, 'seed-cli');

// Migrasi idempoten paket eksisting: pisahkan 'Transportasi Kapal PP' & 'Kapal PP + Peron Pelabuhan' -> Berangkat + Pulang
$resequencePackageItems = static function (int $pid) use ($db, $companyId): void {
    $stAll = $db->prepare('SELECT id FROM tour_package_items WHERE package_id = ? AND company_id = ? ORDER BY sort_order ASC, id ASC');
    $stAll->bind_param('ii', $pid, $companyId);
    $stAll->execute();
    $rowsAll = $stAll->get_result()->fetch_all(MYSQLI_ASSOC);
    $stAll->close();
    $seq = 1;
    $stUp = $db->prepare('UPDATE tour_package_items SET sort_order = ? WHERE id = ?');
    foreach ($rowsAll as $ra) {
        $iid = (int) $ra['id'];
        $stUp->bind_param('ii', $seq, $iid);
        $stUp->execute();
        $seq++;
    }
    $stUp->close();
};

$migratedItems = 0;
$stOldItems = $db->prepare("SELECT * FROM tour_package_items WHERE company_id = ? AND name IN ('Transportasi Kapal PP', 'Kapal PP + Peron Pelabuhan') ORDER BY id ASC");
$stOldItems->bind_param('i', $companyId);
$stOldItems->execute();
$oldItems = $stOldItems->get_result()->fetch_all(MYSQLI_ASSOC);
$stOldItems->close();

foreach ($oldItems as $oi) {
    $oiId   = (int) $oi['id'];
    $oiPkg  = (int) $oi['package_id'];
    $oiPart = !empty($oi['partner_id']) ? (int) $oi['partner_id'] : null;
    $oiSort = (int) $oi['sort_order'];

    if ($oi['name'] === 'Kapal PP + Peron Pelabuhan') {
        $halfCost = 75000.0;
        $halfSell = 75000.0;
        $up1 = $db->prepare("UPDATE tour_package_items
            SET name = 'Transportasi Kapal Berangkat', name_en = 'Boat Ticket Depart (Kali Adem – Pari Island)',
                category = 'optional', cost_price = ?, sell_price = ?, default_selected = 1
            WHERE id = ?");
        $up1->bind_param('ddi', $halfCost, $halfSell, $oiId);
        $up1->execute();
        $up1->close();

        $shift = $db->prepare('UPDATE tour_package_items SET sort_order = sort_order + 2 WHERE package_id = ? AND company_id = ? AND sort_order > ?');
        $shift->bind_param('iii', $oiPkg, $companyId, $oiSort);
        $shift->execute();
        $shift->close();

        $s2 = $oiSort + 1;
        $s3 = $oiSort + 2;
        $ins2 = $db->prepare("INSERT INTO tour_package_items
            (package_id, company_id, sort_order, name, name_en, category, calc_type, min_pax, max_pax, depends_on_item_id, partner_id, cost_price, sell_price, default_selected)
            VALUES (?, ?, ?, 'Transportasi Kapal Pulang', 'Boat Ticket Return (Pari Island – Kali Adem)', 'optional', 'per_pax', 1, NULL, NULL, ?, ?, ?, 1)");
        $ins2->bind_param('iiiidd', $oiPkg, $companyId, $s2, $oiPart, $halfCost, $halfSell);
        $ins2->execute();
        $ins2->close();

        $peronCost = 2000.0;
        $peronSell = 2000.0;
        $ins3 = $db->prepare("INSERT INTO tour_package_items
            (package_id, company_id, sort_order, name, name_en, category, calc_type, min_pax, max_pax, depends_on_item_id, partner_id, cost_price, sell_price, default_selected)
            VALUES (?, ?, ?, 'Peron Pelabuhan', 'Port Boarding Fee', 'wajib', 'per_pax', 1, NULL, NULL, ?, ?, ?, 1)");
        $ins3->bind_param('iiiidd', $oiPkg, $companyId, $s3, $oiPart, $peronCost, $peronSell);
        $ins3->execute();
        $ins3->close();
    } else {
        $halfCost = round(((float) $oi['cost_price']) / 2, 2);
        $halfSell = round(((float) $oi['sell_price']) / 2, 2);
        $up1 = $db->prepare("UPDATE tour_package_items
            SET name = 'Transportasi Kapal Berangkat', name_en = 'Boat Ticket Depart (Kali Adem – Pari Island)',
                category = 'optional', cost_price = ?, sell_price = ?, default_selected = 1
            WHERE id = ?");
        $up1->bind_param('ddi', $halfCost, $halfSell, $oiId);
        $up1->execute();
        $up1->close();

        $shift = $db->prepare('UPDATE tour_package_items SET sort_order = sort_order + 1 WHERE package_id = ? AND company_id = ? AND sort_order > ?');
        $shift->bind_param('iii', $oiPkg, $companyId, $oiSort);
        $shift->execute();
        $shift->close();

        $s2 = $oiSort + 1;
        $ins2 = $db->prepare("INSERT INTO tour_package_items
            (package_id, company_id, sort_order, name, name_en, category, calc_type, min_pax, max_pax, depends_on_item_id, partner_id, cost_price, sell_price, default_selected)
            VALUES (?, ?, ?, 'Transportasi Kapal Pulang', 'Boat Ticket Return (Pari Island – Kali Adem)', 'optional', 'per_pax', 1, NULL, NULL, ?, ?, ?, 1)");
        $ins2->bind_param('iiiidd', $oiPkg, $companyId, $s2, $oiPart, $halfCost, $halfSell);
        $ins2->execute();
        $ins2->close();
    }
    $resequencePackageItems($oiPkg);
    $migratedItems++;
}

// Pastikan paket Pulau Pari eksisting memiliki pax_step=20 untuk Guide, Sepeda Guide & Kamera Bawah Laut
// serta Homestay Besar (13-18 org) memakai per_unit kapasitas 18 org/unit
$db->query("UPDATE tour_packages SET max_pax = NULL WHERE company_id = {$companyId} AND code = 'PARI-2H1M-PRV' AND max_pax = 18");
$db->query("UPDATE tour_package_items SET pax_step = 20
    WHERE company_id = {$companyId}
      AND package_id = {$pkgId}
      AND pax_step IS NULL
      AND (name IN ('Guide Lokal Khusus Grup', 'Sewa Sepeda Guide') OR name LIKE 'Kamera Bawah Laut%')");
$db->query("UPDATE tour_package_items
    SET name = 'Penginapan / Homestay Besar (13–18 org)',
        name_en = 'Large AC Homestay / Accommodation (13–18 pax/unit)',
        calc_type = 'per_unit',
        min_pax = 13,
        max_pax = NULL,
        pax_step = 18
    WHERE company_id = {$companyId}
      AND package_id = {$pkgId}
      AND name LIKE 'Penginapan / Homestay Besar%'");

$loaded = tour_package_load($pkgId, $companyId);
if (!$loaded) {
    fwrite(STDERR, "Gagal memuat paket setelah seed (package_id={$pkgId}).\n");
    exit(1);
}

$pkg   = $loaded['package'];
$items = $loaded['items'];
$tiers = $loaded['tiers'];

$stPartner = $db->prepare("SELECT id, code, name FROM tour_partners WHERE company_id = ? AND code = 'MTR-PARI' LIMIT 1");
$stPartner->bind_param('i', $companyId);
$stPartner->execute();
$partner = $stPartner->get_result()->fetch_assoc();
$stPartner->close();

echo "=== Seeder Paket Wisata Pulau Pari 2H1M ===\n";
echo "Perusahaan : [{$company['code']}] {$company['name']} (id={$companyId})\n";
echo "Status     : " . ($alreadyExisted ? "SUDAH ADA (idempoten, tidak duplikat)" : "BERHASIL INJECT BARU") . "\n";
echo "Mitra      : " . ($partner ? "[{$partner['code']}] {$partner['name']} (id={$partner['id']})" : '-') . "\n";
echo "Paket      : [{$pkg['code']}] {$pkg['name']} (id={$pkgId}, mode={$pkg['trip_mode']}, transport={$pkg['transport_mode']})\n";
echo "Komponen   : " . count($items) . " item | Tier Harga: " . count($tiers) . " tier\n\n";

echo "Simulasi Kalkulator Harga (2, 3, 4, 5, 6, 8, 10, 12, 13, 14, 16, 18 Pax):\n";
echo str_pad('Pax', 5)
    . str_pad('Sumber Harga', 20)
    . str_pad('Harga/Org', 14)
    . str_pad('Total Jual', 15)
    . str_pad('Modal HPP', 15)
    . str_pad('Est. Profit', 15)
    . "Margin\n";
echo str_repeat('-', 92) . "\n";

$paxSamples = [2, 3, 4, 5, 6, 8, 10, 12, 13, 14, 16, 18];
foreach ($paxSamples as $pax) {
    $q = tour_calculate_quote($pkg, $items, $tiers, $pax);
    echo str_pad((string) $pax, 5)
        . str_pad((string) $q['pricing_source'], 20)
        . str_pad('Rp ' . number_format((float) $q['price_per_pax'], 0, ',', '.'), 14)
        . str_pad('Rp ' . number_format((float) $q['total_price'], 0, ',', '.'), 15)
        . str_pad('Rp ' . number_format((float) $q['total_cost_hpp'], 0, ',', '.'), 15)
        . str_pad('Rp ' . number_format((float) $q['estimated_profit'], 0, ',', '.'), 15)
        . number_format((float) $q['margin_pct'], 1, ',', '.') . "%\n";
}

echo "\nCek DB Row Counts (company_id={$companyId}):\n";
foreach (['tour_partners', 'tour_packages', 'tour_package_items', 'tour_package_tiers'] as $tbl) {
    $stCnt = $db->prepare("SELECT COUNT(*) FROM {$tbl} WHERE company_id = ?");
    $stCnt->bind_param('i', $companyId);
    $stCnt->execute();
    $cnt = (int) ($stCnt->get_result()->fetch_column() ?: 0);
    $stCnt->close();
    echo " - {$tbl}: {$cnt}\n";
}
