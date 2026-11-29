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
