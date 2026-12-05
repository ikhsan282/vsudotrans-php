<?php
/**
 * Self-check: Tipe Perhitungan Peraturan Komisi Karyawan (`Per Penumpang` & `Sisa`),
 * serta verifikasi konfigurasi PT Maura Trans Mandiri (REG, PKT, HWN).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/regulation_service.php';

regulation_ensure_schema();
$db = db();
$_SESSION['role_name']  = 'Super Admin';
$_SESSION['company_id'] = 1;

$fails = 0;
function rc_ok(bool $cond, string $msg): void
{
    global $fails;
    echo ($cond ? '  ok  ' : '  FAIL') . "  {$msg}\n";
    if (!$cond) {
        $fails++;
    }
}

$tmpRegId = 0;
$tmpCatId = 0;

$cleanup = static function () use ($db, &$tmpRegId, &$tmpCatId): void {
    if ($tmpRegId > 0) {
        $db->query("DELETE FROM rental_car_regulation_employee_details WHERE regulation_id = {$tmpRegId}");
        $db->query("DELETE FROM rental_car_regulation_employees WHERE id = {$tmpRegId}");
    }
    $db->query("DELETE FROM category_vehicles WHERE code = 'RCCHK-TMP' AND company_id = 1");
};
$cleanup();

try {
    // 1. Unit calc: Travel Reguler style (Per Penumpang 35k + 15k + Sopir Sisa)
    $regTravel = [
        'details' => [
            ['employee_type' => 'Agen',  'calc_type' => 'Per Penumpang', 'amount' => 35000],
            ['employee_type' => 'Agen',  'calc_type' => 'Per Penumpang', 'amount' => 15000],
            ['employee_type' => 'Sopir', 'calc_type' => 'Sisa',          'amount' => 0],
        ],
    ];

    $c1 = regulation_calculate($regTravel, 200000, 1);
    rc_ok($c1['bbm'] === 0.0 && count($c1['crew_rows']) === 3, 'travel 1 pax: BBM 0 dan 3 baris kru');
    rc_ok(
        $c1['crew_rows'][0]['amount'] === 35000.0
        && $c1['crew_rows'][1]['amount'] === 15000.0
        && $c1['crew_rows'][2]['amount'] === 150000.0
        && $c1['total_crew'] === 200000.0,
        'travel 1 pax (Rp 200rb): Agen1=35rb, Agen2=15rb, Sopir=150rb'
    );

    $c3 = regulation_calculate($regTravel, 600000, 3);
    rc_ok(
        $c3['crew_rows'][0]['amount'] === 105000.0
        && $c3['crew_rows'][1]['amount'] === 45000.0
        && $c3['crew_rows'][2]['amount'] === 450000.0
        && $c3['total_crew'] === 600000.0,
        'travel 3 pax (Rp 600rb): Agen1=105rb, Agen2=45rb, Sopir=450rb'
    );

    // 2. Unit calc: Paket Barang / Hewan multi-paket (Per Penumpang 35k + 15k + Sopir Sisa)
    $regPkg = [
        'details' => [
            ['employee_type' => 'Agen',  'calc_type' => 'Per Penumpang', 'amount' => 35000],
            ['employee_type' => 'Agen',  'calc_type' => 'Per Penumpang', 'amount' => 15000],
            ['employee_type' => 'Sopir', 'calc_type' => 'Sisa',          'amount' => 0],
        ],
    ];
    $cp2 = regulation_calculate($regPkg, 250000, 2);
    rc_ok(
        $cp2['bbm'] === 0.0
        && $cp2['crew_rows'][0]['amount'] === 70000.0
        && $cp2['crew_rows'][1]['amount'] === 30000.0
        && $cp2['crew_rows'][2]['amount'] === 150000.0,
        'paket 250rb (2 paket): Agen1=70rb, Agen2=30rb, Sopir=150rb, BBM=0'
    );

    $cp3 = regulation_calculate($regPkg, 300000, 3);
    rc_ok(
        $cp3['bbm'] === 0.0
        && $cp3['crew_rows'][0]['amount'] === 105000.0
        && $cp3['crew_rows'][1]['amount'] === 45000.0
        && $cp3['crew_rows'][2]['amount'] === 150000.0,
        'paket 300rb (3 paket): Agen1=105rb, Agen2=45rb, Sopir=150rb, BBM=0'
    );

    $cLow = regulation_calculate($regPkg, 80000, 2);
    rc_ok(
        $cLow['crew_rows'][2]['amount'] === 0.0,
        'total < total agen (80rb < 100rb untuk 2 paket): Sopir Sisa dikunci minimum Rp 0 (tidak minus)'
    );

    // 3. Regresi rumus lama (Persentase + Tetap + BBM)
    $regLegacy = [
        'details' => [
            ['employee_type' => 'Sopir', 'calc_type' => 'Persentase', 'amount' => 15],
            ['employee_type' => 'BBM',   'calc_type' => 'Persentase', 'amount' => 25],
            ['employee_type' => 'Agen',  'calc_type' => 'Tetap',      'amount' => 20000],
        ],
    ];
    $cl = regulation_calculate($regLegacy, 1000000, 2);
    rc_ok(
        $cl['bbm'] === 250000.0
        && $cl['crew_rows'][0]['amount'] === 150000.0
        && $cl['crew_rows'][1]['amount'] === 20000.0,
        'regresi aturan lama Persentase + Tetap + BBM tetap identik'
    );

    // 4. Round-trip regulation_save + regulation_find untuk Per Penumpang + Sisa
    $db->query("INSERT INTO category_vehicles (company_id, code, name, service_type, is_active) VALUES (1, 'RCCHK-TMP', 'Uji Komisi Sisa', 'travel', 1)");
    $tmpCatId = (int) $db->insert_id;
    $tmpRegId = regulation_save(0, [
        'company_id'          => 1,
        'category_vehicle_id' => $tmpCatId,
        'trip'                => 1,
        'start_date'          => '2026-01-01',
        'end_date'            => '9999-12-31',
        'note'                => '',
    ], $regTravel['details'], 'rc-check');

    $loaded = regulation_find($tmpRegId);
    rc_ok(
        $loaded !== null
        && count($loaded['details']) === 3
        && $loaded['details'][0]['calc_type'] === 'Per Penumpang'
        && $loaded['details'][2]['calc_type'] === 'Sisa'
        && strpos((string) $loaded['note'], 'Sopir Sisa') !== false,
        'regulation_save + find menyimpan Per Penumpang, Sisa, dan summary otomatis'
    );

    // 5. Cek aturan PT Maura Trans Mandiri (REG, PKT, HWN) + kolom item_qty
    require_once __DIR__ . '/../includes/transport_helpers.php';
    travel_qty_ensure_schema();
    $colQty = $db->query("SHOW COLUMNS FROM travel_ticket_bookings LIKE 'item_qty'")->fetch_assoc();
    rc_ok(!empty($colQty), 'skema travel_ticket_bookings.item_qty tersedia');

    $mtm = $db->query("SELECT id FROM companies WHERE code = 'MTM' LIMIT 1")->fetch_assoc();
    if ($mtm) {
        $mtmId = (int) $mtm['id'];
        foreach (['REG', 'PKT', 'HWN'] as $code) {
            $st = $db->prepare("SELECT id FROM category_vehicles WHERE company_id = ? AND code = ? LIMIT 1");
            $st->bind_param('is', $mtmId, $code);
            $st->execute();
            $cat = $st->get_result()->fetch_assoc();
            $st->close();
            $regM = $cat ? regulation_match($mtmId, (int) $cat['id'], 1, date('Y-m-d')) : null;
            $dets = $regM['details'] ?? [];
            $hasOk = count($dets) === 3
                && $dets[0]['employee_type'] === 'Agen' && $dets[0]['calc_type'] === 'Per Penumpang' && (float) $dets[0]['amount'] === 35000.0
                && $dets[1]['employee_type'] === 'Agen' && $dets[1]['calc_type'] === 'Per Penumpang' && (float) $dets[1]['amount'] === 15000.0
                && $dets[2]['employee_type'] === 'Sopir' && $dets[2]['calc_type'] === 'Sisa';
            rc_ok($hasOk, "MTM {$code}: 2x Agen (35k+15k Per Penumpang) + Sopir Sisa tanpa BBM");
        }

        $fixedTiers = [
            'CMB' => [4, 1500000],
            'SMV' => [4, 1500000],
            'CHC' => [7, 2500000],
            'CEL' => [7, 2500000],
            'SHC' => [7, 2500000],
            'SEL' => [7, 2500000],
            'SMB' => [10, 4000000],
            'SBB' => [10, 5000000],
        ];
        foreach ($fixedTiers as $code => [$qty, $sampleTotal]) {
            $expA1 = 35000.0 * $qty;
            $expA2 = 15000.0 * $qty;
            $expS  = (float) $sampleTotal - $expA1 - $expA2;
            $st = $db->prepare("SELECT id FROM category_vehicles WHERE company_id = ? AND code = ? LIMIT 1");
            $st->bind_param('is', $mtmId, $code);
            $st->execute();
            $cat = $st->get_result()->fetch_assoc();
            $st->close();
            $regM = $cat ? regulation_match($mtmId, (int) $cat['id'], 1, date('Y-m-d')) : null;
            $dets = $regM['details'] ?? [];
            $calcM = $regM ? regulation_calculate($regM, (float) $sampleTotal, 2) : null;
            $hasOk = count($dets) === 3
                && $dets[0]['employee_type'] === 'Agen' && $dets[0]['calc_type'] === 'Tetap' && (float) $dets[0]['amount'] === $expA1
                && $dets[1]['employee_type'] === 'Agen' && $dets[1]['calc_type'] === 'Tetap' && (float) $dets[1]['amount'] === $expA2
                && $dets[2]['employee_type'] === 'Sopir' && $dets[2]['calc_type'] === 'Sisa'
                && $calcM && $calcM['bbm'] === 0.0
                && ($calcM['crew_rows'][0]['amount'] ?? 0) === $expA1
                && ($calcM['crew_rows'][1]['amount'] ?? 0) === $expA2
                && ($calcM['crew_rows'][2]['amount'] ?? 0) === $expS;
            rc_ok($hasOk, "MTM {$code} ({$qty} qty): Agen {$expA1}+{$expA2} Tetap + Sopir Sisa ({$expS}), BBM 0");
        }
    }
} finally {
    $cleanup();
}

echo $fails ? "\n{$fails} GAGAL\n" : "\nSEMUA LULUS\n";
exit($fails ? 1 : 0);
