<?php
/**
 * Integration & Unit Check — Modul Paket Wisata (`Tour`):
 *  - Skema 9 tabel + RBAC permissions (`tour.view`, `tour.manage`, `tour.finance`)
 *  - Seed Paket Pulau Pari 2H1M (18 komponen HPP/jual + 6 tier harga 2–12 pax)
 *  - Harga Tier Publik (4 pax = 2.600.000, HPP = 2.318.000, profit = 282.000)
 *  - Kalkulator Komponen Aktual untuk pax ganjil (3 pax & 15 pax auto-switch Homestay Besar & Kapal Besar)
 *  - Ketergantungan depends_on (Kamera mati bila Kapal Snorkeling dimatikan) & Add-On (Sepeda Listrik)
 *  - Generator Brosur WA (ID & EN)
 *  - Private Booking + 1 Invoice Grup + DP + Buku Kas (`Pendapatan Paket Wisata`) + Pelunasan
 *  - Open Trip Schedule Batch + Multi-booking kuota & guard kuota penuh
 *  - Settlement Mitra HPP -> Pengeluaran Buku Kas (`Biaya HPP & Mitra Wisata`) & Laporan Profit
 *  - Voucher Wisata PDF A4 + Verifikasi + CRM WA Omnichannel
 *
 * Usage: C:\xampp\php\php.exe tests/tour_module_check.php
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/tour_service.php';
require_once __DIR__ . '/../includes/ticket_render.php';
require_once __DIR__ . '/../includes/wa_omni.php';

tour_ensure_schema();
$db = db();

$fails  = 0;
$passes = 0;
function tour_ok(bool $cond, string $msg): void
{
    global $fails, $passes;
    if ($cond) {
        $passes++;
        echo "  ok    {$msg}\n";
    } else {
        $fails++;
        echo "  FAIL  {$msg}\n";
    }
}

$CID = 993;
$cleanup = static function () use ($db, $CID): void {
    $db->query("DELETE FROM cash_transactions WHERE company_id = {$CID}");
    $db->query("DELETE FROM booking_cost_lines WHERE company_id = {$CID}");
    $db->query("DELETE FROM booking_status_history WHERE company_id = {$CID}");
    $db->query("DELETE FROM booking_passengers WHERE company_id = {$CID}");
    $db->query("DELETE FROM trip_assignments WHERE company_id = {$CID}");
    $db->query("DELETE FROM invoices WHERE company_id = {$CID}");
    $db->query("DELETE FROM document_sequences WHERE company_id = {$CID}");
    $db->query("DELETE FROM tour_partner_settlements WHERE company_id = {$CID}");
    $db->query("DELETE FROM tour_booking_participants WHERE company_id = {$CID}");
    $db->query("DELETE FROM tour_booking_items WHERE company_id = {$CID}");
    $db->query("DELETE FROM tour_bookings WHERE company_id = {$CID}");
    $db->query("DELETE FROM tour_schedules WHERE company_id = {$CID}");
    $db->query("DELETE FROM tour_package_tiers WHERE company_id = {$CID}");
    $db->query("DELETE FROM tour_package_items WHERE company_id = {$CID}");
    $db->query("DELETE FROM tour_packages WHERE company_id = {$CID}");
    $db->query("DELETE FROM tour_partners WHERE company_id = {$CID}");
    $db->query("DELETE FROM wa_messages WHERE company_id = {$CID}");
    $db->query("DELETE FROM wa_conversations WHERE company_id = {$CID}");
    $db->query("DELETE FROM wa_sessions WHERE company_id = {$CID}");
    $db->query("DELETE FROM passengers WHERE company_id = {$CID}");
    $db->query("DELETE FROM employees WHERE company_id = {$CID}");
    $db->query("DELETE FROM branches WHERE company_id = {$CID}");
    $db->query("DELETE FROM companies WHERE id = {$CID}");
};
$cleanup();

try {
    echo "=== 1. Schema & RBAC Check ===\n";
    foreach ([
        'tour_partners', 'tour_packages', 'tour_package_items', 'tour_package_tiers',
        'tour_schedules', 'tour_bookings', 'tour_booking_items', 'tour_booking_participants', 'tour_partner_settlements'
    ] as $tbl) {
        $r = $db->query("SHOW TABLES LIKE '{$tbl}'");
        tour_ok($r && $r->num_rows === 1, "Tabel {$tbl} tersedia");
    }
    $permCnt = (int) $db->query("SELECT COUNT(*) FROM permissions WHERE name IN ('tour.view','tour.manage','tour.finance')")->fetch_row()[0];
    tour_ok($permCnt === 3, 'Permissions tour.view, tour.manage, tour.finance terpasang');

    $db->query("INSERT INTO companies (id, group_id, code, name, phone_number, is_active) VALUES ({$CID}, 1, 'TST993', 'Maura Wisata Test', '082223226007', 1)");
    $db->query("INSERT INTO branches (id, company_id, code, name) VALUES (993001, {$CID}, 'PST', 'Pusat')");
    $db->query("INSERT INTO passengers (id, company_id, code, name, phone_number) VALUES
        (993001, {$CID}, 'PAX-993A', 'Rina Wisata', '6281234567993'),
        (993002, {$CID}, 'PAX-993B', 'Doni OpenTrip', '6281299900993')");

    echo "=== 2. Seed Pulau Pari + Tier vs Odd-Pax Calculator Check ===\n";
    $pkgId  = tour_seed_pulau_pari_sample($CID, 'tour-test');
    $loaded = tour_package_load($pkgId, $CID);
    tour_ok($loaded !== null && count($loaded['items']) === 19 && count($loaded['tiers']) === 6,
        'Seed Pulau Pari 2H1M memuat 19 komponen biaya (Kapal Berangkat & Pulang terpisah) & 6 tier harga');

    $q4 = tour_calculate_quote($loaded['package'], $loaded['items'], $loaded['tiers'], 4);
    tour_ok($q4['pricing_source'] === 'tier'
        && abs($q4['total_price'] - 2600000) < 0.01
        && abs($q4['total_cost_hpp'] - 2318000) < 0.01
        && abs($q4['estimated_profit'] - 282000) < 0.01,
        '4 Pax memakai Tier Brosur: Jual Rp 2.600.000, HPP Rp 2.318.000, Profit Rp 282.000');

    // Pax ganjil 3 org -> Kalkulator Komponen Aktual: 3*272rb + 1.270rb = 2.086.000 (+10% round 1000 = 2.295.000)
    $q3 = tour_calculate_quote($loaded['package'], $loaded['items'], $loaded['tiers'], 3);
    tour_ok($q3['pricing_source'] === 'calculator_actual'
        && abs($q3['default_sell_sum'] - 2086000) < 0.01
        && abs($q3['total_cost_hpp'] - 2056000) < 0.01
        && $q3['total_price'] > $q3['total_cost_hpp'],
        '3 Pax (ganjil) otomatis memakai Kalkulator Komponen Aktual (HPP Rp 2.056.000, Jual ' . rupiah($q3['total_price']) . ')');

    // Pax ganjil 15 org -> switch ke Homestay Besar (750rb) & Kapal Snorkeling Besar (450rb) => Tetap = 1.620.000 + 15*262rb = 5.550.000 HPP
    $q15 = tour_calculate_quote($loaded['package'], $loaded['items'], $loaded['tiers'], 15);
    $itemNames15 = array_column(array_filter($q15['items_resolved'], static fn($x) => !empty($x['is_included'])), 'name');
    tour_ok(abs($q15['total_cost_hpp'] - 5550000) < 0.01
        && in_array('Penginapan / Homestay Besar (13–18 org)', $itemNames15, true)
        && in_array('Kapal Snorkeling Besar (13–20 org)', $itemNames15, true)
        && !in_array('Penginapan / Homestay AC (2–12 org)', $itemNames15, true),
        '15 Pax otomatis switch ke Homestay Besar & Kapal Besar (HPP tepat Rp 5.550.000)');

    // Kelipatan 20 pax (Guide, Sepeda Guide, Kamera) & Kapasitas 18 org/unit (Homestay Besar 13-18 org)
    $qtyMap = static function (array $quote): array {
        $m = [];
        foreach ($quote['items_resolved'] as $ri) {
            if (!empty($ri['is_included'])) {
                $m[$ri['name']] = ['qty' => (int) $ri['qty'], 'cost' => (float) $ri['subtotal_cost']];
            }
        }
        return $m;
    };
    $m18 = $qtyMap(tour_calculate_quote($loaded['package'], $loaded['items'], $loaded['tiers'], 18));
    $m19 = $qtyMap(tour_calculate_quote($loaded['package'], $loaded['items'], $loaded['tiers'], 19));
    $m20 = $qtyMap(tour_calculate_quote($loaded['package'], $loaded['items'], $loaded['tiers'], 20));
    $m36 = $qtyMap(tour_calculate_quote($loaded['package'], $loaded['items'], $loaded['tiers'], 36));
    $m37 = $qtyMap(tour_calculate_quote($loaded['package'], $loaded['items'], $loaded['tiers'], 37));
    $m40 = $qtyMap(tour_calculate_quote($loaded['package'], $loaded['items'], $loaded['tiers'], 40));
    tour_ok(($m18['Penginapan / Homestay Besar (13–18 org)']['qty'] ?? 0) === 1
        && ($m19['Penginapan / Homestay Besar (13–18 org)']['qty'] ?? 0) === 2
        && abs(($m19['Penginapan / Homestay Besar (13–18 org)']['cost'] ?? 0) - 1500000) < 0.01
        && ($m36['Penginapan / Homestay Besar (13–18 org)']['qty'] ?? 0) === 2
        && ($m37['Penginapan / Homestay Besar (13–18 org)']['qty'] ?? 0) === 3,
        'Homestay Besar (kapasitas 13-18 org) menjadi 1 unit (13-18 org), 2 unit (19-36 org), 3 unit (37+ org)');
    tour_ok(($m19['Guide Lokal Khusus Grup']['qty'] ?? 0) === 1
        && ($m19['Sewa Sepeda Guide']['qty'] ?? 0) === 1
        && ($m19['Kamera Bawah Laut (Grup 13+ org)']['qty'] ?? 0) === 1
        && ($m20['Guide Lokal Khusus Grup']['qty'] ?? 0) === 2
        && abs(($m20['Guide Lokal Khusus Grup']['cost'] ?? 0) - 500000) < 0.01
        && ($m20['Sewa Sepeda Guide']['qty'] ?? 0) === 2
        && abs(($m20['Sewa Sepeda Guide']['cost'] ?? 0) - 40000) < 0.01
        && ($m20['Kamera Bawah Laut (Grup 13+ org)']['qty'] ?? 0) === 2
        && abs(($m20['Kamera Bawah Laut (Grup 13+ org)']['cost'] ?? 0) - 300000) < 0.01
        && ($m40['Guide Lokal Khusus Grup']['qty'] ?? 0) === 3
        && ($m40['Sewa Sepeda Guide']['qty'] ?? 0) === 3
        && ($m40['Kamera Bawah Laut (Grup 13+ org)']['qty'] ?? 0) === 3,
        'Kelipatan 20 pax menggandakan Guide Lokal, Sepeda Guide & Kamera Bawah Laut (19 pax=1, 20 pax=2, 40 pax=3)');

    // Test Add-on (Sewa Sepeda Listrik 2 unit @150rb = +300rb) & depends_on (Kamera mati jika Kapal Snorkeling dimatikan)
    $idSepedaListrik = 0;
    $idKapalPulang   = 0;
    $idKapalSmall    = 0;
    $idKameraSmall   = 0;
    $defaultKeepIds  = [];
    foreach ($loaded['items'] as $it) {
        if (str_contains($it['name'], 'Sepeda Listrik')) $idSepedaListrik = (int) $it['id'];
        if (str_contains($it['name'], 'Kapal Pulang')) $idKapalPulang = (int) $it['id'];
        if (str_contains($it['name'], 'Kapal Snorkeling (2–12')) $idKapalSmall = (int) $it['id'];
        if (str_contains($it['name'], 'Kamera Bawah Laut (Underwater)')) $idKameraSmall = (int) $it['id'];
        if ($it['category'] !== 'exclude' && !empty($it['default_selected'])) {
            $defaultKeepIds[] = (int) $it['id'];
        }
    }
    $selWithAddon = array_merge($defaultKeepIds, [$idSepedaListrik]);
    $q4Addon = tour_calculate_quote($loaded['package'], $loaded['items'], $loaded['tiers'], 4, [
        'included_item_ids' => $selWithAddon,
        'custom_qty'        => [$idSepedaListrik => 2],
    ]);
    tour_ok(abs($q4Addon['total_price'] - 2900000) < 0.01 && abs($q4Addon['total_cost_hpp'] - 2618000) < 0.01,
        '4 Pax + 2 Add-on Sepeda Listrik menambah Jual & HPP +Rp 300.000 (Total Rp 2.900.000)');

    $selNoPulang = array_values(array_diff($defaultKeepIds, [$idKapalPulang]));
    $q4OneWay    = tour_calculate_quote($loaded['package'], $loaded['items'], $loaded['tiers'], 4, [
        'included_item_ids' => $selNoPulang,
    ]);
    tour_ok(abs($q4OneWay['total_price'] - 2300000) < 0.01 && abs($q4OneWay['total_cost_hpp'] - 2018000) < 0.01,
        'Melepas Transportasi Kapal Pulang (4 pax) mengurangi Jual & HPP -Rp 300.000 (Jual Rp 2.300.000, HPP Rp 2.018.000)');

    $selNoBoat = array_values(array_diff($defaultKeepIds, [$idKapalSmall]));
    $q4NoBoat  = tour_calculate_quote($loaded['package'], $loaded['items'], $loaded['tiers'], 4, [
        'included_item_ids' => $selNoBoat,
    ]);
    $activeIdsNoBoat = array_column(array_filter($q4NoBoat['items_resolved'], static fn($x) => !empty($x['is_included'])), 'package_item_id');
    tour_ok(!in_array($idKapalSmall, $activeIdsNoBoat, true) && !in_array($idKameraSmall, $activeIdsNoBoat, true),
        'Aturan depends_on menonaktifkan Kamera Bawah Laut otomatis saat Kapal Snorkeling tidak dipilih');

    echo "=== 3. WA Brochure Generator (ID & EN) Check ===\n";
    $brId = tour_generate_brochure_text($pkgId, $CID, 'id');
    $brEn = tour_generate_brochure_text($pkgId, $CID, 'en');
    tour_ok(str_contains($brId, '995.000') && str_contains($brId, 'Belum Termasuk')
        && str_contains($brEn, 'PRIVATE TRIP PARI ISLAND') && str_contains($brEn, 'Excluded (Pay On-Site)'),
        'Generator Brosur WA menghasilkan format rapi dalam Bahasa Indonesia & English');

    echo "=== 4. Private Booking + 1 Invoice + DP + Pelunasan + Buku Kas Check ===\n";
    $_SESSION['user_id'] = 1;
    $_SESSION['role_name'] = 'Super Admin';
    $bkPriv = tour_booking_create(
        [
            'company_id'   => $CID,
            'branch_id'    => 993001,
            'package_id'   => $pkgId,
            'passenger_id' => 993001,
            'date'         => date('Y-m-d', strtotime('+5 days')),
            'pax_count'    => 4,
            'guide_name'   => 'Bang Jali',
            'guide_phone'  => '08123456000',
        ],
        [],
        [
            ['passenger_id' => 993001, 'name' => 'Rina Wisata', 'age' => 29, 'gender' => 'P', 'phone' => '081234567993', 'is_leader' => 1],
            ['name' => 'Siti Peserta 2', 'age' => 26, 'gender' => 'L', 'phone' => '081211112222'],
        ],
        ['amount' => 1000000, 'pay_type' => 'Down Payment (DP)', 'pay_method' => 'Transfer Bank'],
        'tour-test'
    );
    $bkRow = tour_booking_find($bkPriv['id'], $CID);
    $cashIn = (float) $db->query("SELECT COALESCE(SUM(amount),0) FROM cash_transactions WHERE company_id = {$CID} AND direction = 'in' AND category = 'Pendapatan Paket Wisata'")->fetch_row()[0];
    $p0 = $bkRow['participants'][0] ?? [];
    $p1 = $bkRow['participants'][1] ?? [];
    tour_ok($bkRow !== null
        && (int) $bkRow['invoice_id'] === $bkPriv['invoice_id']
        && abs((float) $bkRow['total_payment'] - 1000000) < 0.01
        && abs($cashIn - 1000000) < 0.01
        && count($bkRow['participants']) === 2
        && (int) ($p0['age'] ?? -1) === 29 && ($p0['gender'] ?? '') === 'P'
        && (int) ($p1['age'] ?? -1) === 26 && ($p1['gender'] ?? '') === 'L',
        'Private booking + DP Rp 1.000.000 menerbitkan 1 Invoice grup, simpan umur/gender manifest & sinkron Buku Kas');

    echo "=== 5. Open Trip Batch Schedule + Multi-Booking Quota Guard Check ===\n";
    $db->query("INSERT INTO tour_packages (company_id, code, name, trip_mode, transport_mode, destination, meeting_point, duration_days, duration_nights, open_trip_price, is_active, created_user)
        VALUES ({$CID}, 'DIENG-OT', 'Open Trip Dieng 3H2M', 'open_trip', 'own_fleet', 'Dieng Plateau', 'Rest Area Slipi', 3, 2, 750000, 1, 'tour-test')");
    $otPkgId = (int) $db->insert_id;
    $db->query("INSERT INTO tour_partners (company_id, code, name, partner_type, is_active) VALUES ({$CID}, 'MTR-OT', 'Homestay Dieng Partner', 'homestay', 1)");
    $otPartnerId = (int) $db->insert_id;
    $db->query("INSERT INTO tour_package_items (package_id, company_id, sort_order, name, category, calc_type, partner_id, cost_price, sell_price, default_selected)
        VALUES ({$otPkgId}, {$CID}, 1, 'Penginapan & Makan Dieng', 'wajib', 'per_pax', {$otPartnerId}, 450000, 750000, 1)");
    $db->query("INSERT INTO tour_schedules (company_id, package_id, code, start_date, end_date, quota_max, min_pax_go, status, created_user)
        VALUES ({$CID}, {$otPkgId}, 'OT-DIENG-01', '" . date('Y-m-d', strtotime('+10 days')) . "', '" . date('Y-m-d', strtotime('+12 days')) . "', 5, 2, 'open', 'tour-test')");
    $schedId = (int) $db->insert_id;

    $otBk1 = tour_booking_create(['company_id' => $CID, 'package_id' => $otPkgId, 'schedule_id' => $schedId, 'passenger_id' => 993002, 'date' => date('Y-m-d', strtotime('+10 days')), 'pax_count' => 3], [], [], null, 'tour-test');
    $qAfter1 = tour_schedule_quota_stats($schedId);
    $overflowBlocked = false;
    try {
        tour_booking_create(['company_id' => $CID, 'package_id' => $otPkgId, 'schedule_id' => $schedId, 'passenger_id' => 993001, 'date' => date('Y-m-d', strtotime('+10 days')), 'pax_count' => 4], [], [], null, 'tour-test');
    } catch (RuntimeException $ex) {
        $overflowBlocked = str_contains($ex->getMessage(), 'Sisa kuota');
    }
    tour_ok($qAfter1['booked_pax'] === 3 && $qAfter1['remaining_pax'] === 2 && $overflowBlocked,
        'Open Trip menghitung kuota terisi (3/5) dan menolak booking yang melebihi sisa kuota');

    echo "=== 6. Partner Settlement HPP -> Buku Kas Out + Profit Report Check ===\n";
    $partnerList = tour_partner_balances($CID);
    $pariPartnerId = 0;
    foreach ($partnerList as $pl) {
        if ($pl['code'] === 'MTR-PARI') {
            $pariPartnerId = (int) $pl['id'];
            break;
        }
    }
    $settRes = tour_settlement_create($CID, [
        'partner_id'      => $pariPartnerId,
        'booking_id'      => $bkPriv['id'],
        'settlement_date' => date('Y-m-d'),
        'amount'          => 2318000,
        'payment_method'  => 'Transfer Bank',
        'reference_no'    => 'TRF-993',
    ], 'tour-test');
    $cashOut = (float) $db->query("SELECT COALESCE(SUM(amount),0) FROM cash_transactions WHERE id = " . (int) $settRes['cash_tx_id'] . " AND direction = 'out' AND category = 'Biaya HPP & Mitra Wisata'")->fetch_row()[0];
    $profRep = tour_profit_report($CID, date('Y-m-d'), date('Y-m-d', strtotime('+30 days')));
    tour_ok($cashOut == 2318000 && abs($profRep['summary']['revenue'] - (2600000 + 2250000)) < 0.01 && abs($profRep['summary']['gross_profit'] - (282000 + 900000)) < 0.01,
        'Settlement mitra masuk Buku Kas Pengeluaran & Laporan Profit menghitung omzet, HPP, dan laba dengan akurat');

    echo "=== 7. Voucher PDF A4 & WA Omnichannel CRM Integration Check ===\n";
    $vCtx = ticket_fetch_by_id('tour', $bkPriv['id'], $CID);
    $vHtml = $vCtx ? tour_render_voucher_pdf_html($vCtx) : '';
    tour_ok($vCtx !== null && str_contains($vHtml, 'VOUCHER WISATA') && str_contains($vHtml, 'Rina Wisata'),
        'Voucher Wisata A4 berhasil dirender untuk booking tour');

    $db->query("INSERT INTO wa_sessions (company_id, session_key, label, session_type, status, is_active) VALUES ({$CID}, 'test993_wa', 'WA 993', 'cs_hq', 'connected', 1)");
    $waSid = (int) $db->insert_id;
    $db->query("INSERT INTO wa_conversations (company_id, session_id, remote_jid, phone, contact_name, passenger_id, status) VALUES ({$CID}, {$waSid}, '6281234567993@s.whatsapp.net', '6281234567993', 'Rina WA', 993001, 'open')");
    $waCid = (int) $db->insert_id;
    $crm = wa_omni_crm_context($waCid, $CID);
    $hasTourInCrm = false;
    foreach ($crm['bookings'] as $cb) {
        if ($cb['type'] === 'tour' && $cb['document_number'] === $bkPriv['document_number']) {
            $hasTourInCrm = true;
            break;
        }
    }
    $pdfWaRes = wa_omni_build_ticket_pdf('tour', $bkPriv['id'], $CID);
    tour_ok($hasTourInCrm && !empty($pdfWaRes['ok']) && str_starts_with((string) $pdfWaRes['pdf_binary'], '%PDF-'),
        'WA Omnichannel menampilkan booking wisata di CRM & menghasilkan Voucher Wisata PDF');

    echo "=== 8. Edit Pemesanan Wisata + Sync Invoice + Preserve Pembayaran Check ===\n";
    $updRes = tour_booking_update(
        (int) $bkPriv['id'],
        $CID,
        [
            'branch_id'    => 993001,
            'package_id'   => $pkgId,
            'passenger_id' => 993001,
            'date'         => date('Y-m-d', strtotime('+6 days')),
            'pax_count'    => 5,
            'guide_name'   => 'Bang Jali Updated',
            'guide_phone'  => '08123456001',
            'note'         => 'Edit pax 4 jadi 5',
        ],
        [],
        [
            ['passenger_id' => 993001, 'name' => 'Rina Wisata', 'age' => 30, 'gender' => 'P', 'phone' => '081234567993', 'is_leader' => 1],
            ['name' => 'Siti Peserta 2', 'age' => 26, 'gender' => 'L', 'phone' => '081211112222'],
            ['name' => 'Andi Peserta 3', 'age' => 24, 'gender' => 'L', 'phone' => '081299998888'],
        ],
        'tour-test'
    );
    $bkAfter = tour_booking_find((int) $bkPriv['id'], $CID);
    $otUpdBlocked = false;
    try {
        tour_booking_update((int) $otBk1['id'], $CID, [
            'package_id'   => $otPkgId,
            'schedule_id'  => $schedId,
            'passenger_id' => 993002,
            'date'         => date('Y-m-d', strtotime('+10 days')),
            'pax_count'    => 6,
        ], [], [], 'tour-test');
    } catch (Throwable $e) {
        $otUpdBlocked = str_contains($e->getMessage(), 'Sisa kuota');
    }
    tour_ok($bkAfter !== null
        && (int) $bkAfter['pax_count'] === 5
        && (string) $bkAfter['guide_name'] === 'Bang Jali Updated'
        && abs((float) $bkAfter['total_price'] - (float) $updRes['total_price']) < 0.01
        && abs((float) $bkAfter['invoice_total'] - (float) $updRes['total_price']) < 0.01
        && abs((float) $bkAfter['total_payment'] - 1000000) < 0.01
        && (string) $bkAfter['invoice_status'] === 'issued'
        && count($bkAfter['participants']) === 3
        && $otUpdBlocked,
        'tour_booking_update memperbarui pax/harga/manifest & invoice tanpa menghapus DP serta menjaga batas kuota Open Trip');

    echo "=== 9. Tab Tour Guide (booking_crew_sync) & Pembayaran Trip (booking_payments_sync) Check ===\n";
    tour_ok(tour_column_exists('tour_bookings', 'total_operational_cost'), 'Kolom tour_bookings.total_operational_cost tersedia');
    tour_ok(tour_column_exists('tour_schedules', 'guide_employee_id'), 'Kolom tour_schedules.guide_employee_id tersedia');

    $db->query("INSERT INTO employees (id, company_id, code, name, join_date, phone_number, job_title, job_position, status)
        VALUES (993001, {$CID}, 'TG-993', 'Budi Tour Guide', CURDATE(), '081233344455', 'Tour Wisata', 'Tour Guide', 'aktif')");
    booking_crew_sync('tour', (int) $bkPriv['id'], $CID, 0.0, [
        ['type' => 'Tour Guide', 'employee_id' => 993001, 'amount' => 350000],
        ['type' => 'Dokumentasi', 'employee_id' => 0, 'amount' => 150000],
    ], null, 'tour-test');
    $crewExt = booking_crew_extract('tour', (int) $bkPriv['id'], $bkAfter);
    $bkWithCrew = tour_booking_find((int) $bkPriv['id'], $CID);
    $taTourCnt = (int) $db->query("SELECT COUNT(*) FROM trip_assignments WHERE booking_type = 'tour' AND booking_id = " . (int) $bkPriv['id'])->fetch_row()[0];
    tour_ok(
        count($crewExt['crew_rows']) === 2
        && abs((float) ($bkWithCrew['total_operational_cost'] ?? 0) - 500000) < 0.01
        && (string) ($bkWithCrew['guide_name'] ?? '') === 'Budi Tour Guide'
        && (string) ($bkWithCrew['guide_phone'] ?? '') === '081233344455'
        && $taTourCnt === 0,
        'booking_crew_sync menyimpan Honor Tour Guide, total_operational_cost, guide_name/phone & tidak menyisipkan trip_assignments'
    );

    $invIdPriv = (int) ($bkWithCrew['invoice_id'] ?? 0);
    $newTotPriv = (float) ($bkWithCrew['total_price'] ?? 0);
    $halfPay = round($newTotPriv * 0.4, 2);
    $remPay  = round($newTotPriv - $halfPay, 2);
    $paidSynced = booking_payments_sync('tour', (int) $bkPriv['id'], $invIdPriv, $CID, [
        ['pay_type' => 'Down Payment (DP)', 'pay_method' => 'Transfer', 'pay_date' => date('Y-m-d'), 'amount' => $halfPay],
        ['pay_type' => 'Pelunasan', 'pay_method' => 'QRIS', 'pay_date' => date('Y-m-d'), 'amount' => $remPay],
    ], 'tour-test');
    $invSynced = invoice_find($invIdPriv);
    $overpayBlocked = false;
    try {
        booking_payments_sync('tour', (int) $bkPriv['id'], $invIdPriv, $CID, [
            ['pay_type' => 'Pembayaran Penuh (Full)', 'pay_method' => 'Transfer', 'pay_date' => date('Y-m-d'), 'amount' => $newTotPriv + 50000],
        ], 'tour-test');
    } catch (InvalidArgumentException $ex) {
        $overpayBlocked = str_contains($ex->getMessage(), 'tidak boleh melebihi');
    }
    tour_ok(
        abs($paidSynced - $newTotPriv) < 0.01
        && ($invSynced['status'] ?? '') === 'paid'
        && $overpayBlocked,
        'booking_payments_sync mencatat multi-baris Pembayaran Trip (DP + Pelunasan), status paid & menolak overpay'
    );

    echo "=== 10. Boat Variant Selector (Traditional 75rb / Dishub 50rb / Premium SpeedBoat 200rb) Check ===\n";
    $byName = [];
    foreach ($loaded['items'] as $li) {
        $byName[(string) $li['name']] = $li;
    }
    $boatDepId = (int) ($byName['Transportasi Kapal Berangkat']['id'] ?? 0);
    $boatRetId = (int) ($byName['Transportasi Kapal Pulang']['id'] ?? 0);
    $parsedDepVars = tour_parse_item_variants($byName['Transportasi Kapal Berangkat']['variant_options'] ?? null);
    tour_ok(
        count($parsedDepVars) === 3
        && $parsedDepVars[0]['label'] === 'Traditional' && !empty($parsedDepVars[0]['is_default']) && (int) $parsedDepVars[0]['sell_price'] === 75000
        && $parsedDepVars[1]['label'] === 'Dishub' && (int) $parsedDepVars[1]['sell_price'] === 50000
        && $parsedDepVars[2]['label'] === 'Premium SpeedBoat' && (int) $parsedDepVars[2]['sell_price'] === 200000,
        'Kapal Berangkat/Pulang memiliki 3 varian (Traditional 75rb default, Dishub 50rb, Premium SpeedBoat 200rb)'
    );

    $qDishub = tour_calculate_quote($loaded['package'], $loaded['items'], $loaded['tiers'], 4, [
        'custom_variant' => [$boatDepId => 'Dishub', $boatRetId => 'Dishub'],
    ]);
    $qPrem = tour_calculate_quote($loaded['package'], $loaded['items'], $loaded['tiers'], 4, [
        'custom_variant' => [$boatDepId => 'Premium SpeedBoat', $boatRetId => 'Premium SpeedBoat'],
    ]);
    $qMixed = tour_calculate_quote($loaded['package'], $loaded['items'], $loaded['tiers'], 4, [
        'custom_variant' => [$boatDepId => 'Premium SpeedBoat', $boatRetId => 'Dishub'],
    ]);
    tour_ok(
        (int) $qDishub['total_price'] === 2400000 && (int) $qDishub['total_cost_hpp'] === 2118000
        && (int) $qPrem['total_price'] === 3600000 && (int) $qPrem['total_cost_hpp'] === 3318000
        && (int) $qMixed['total_price'] === 3000000 && (int) $qMixed['total_cost_hpp'] === 2718000,
        'Kalkulator menghitung selisih Dishub (-200rb PP), Premium SpeedBoat (+1jt PP), dan campuran (+400rb)'
    );

    $bkVar = tour_booking_create([
        'company_id'   => $CID,
        'branch_id'    => 993001,
        'package_id'   => $pkgId,
        'passenger_id' => 993001,
        'date'         => date('Y-m-d', strtotime('+8 days')),
        'pax_count'    => 4,
    ], ['custom_variant' => [$boatDepId => 'Premium SpeedBoat', $boatRetId => 'Dishub']], [], null, 'tour-test');
    $bkVarLoaded = tour_booking_find((int) $bkVar['id'], $CID);
    $varByItemName = [];
    foreach (($bkVarLoaded['items'] ?? []) as $vi) {
        $varByItemName[(string) $vi['name']] = (string) ($vi['variant_label'] ?? '');
    }
    $vCtxVar = ticket_fetch_by_id('tour', (int) $bkVar['id'], $CID);
    $vHtmlVar = $vCtxVar ? tour_render_voucher_pdf_html($vCtxVar) : '';
    tour_ok(
        ($varByItemName['Transportasi Kapal Berangkat'] ?? '') === 'Premium SpeedBoat'
        && ($varByItemName['Transportasi Kapal Pulang'] ?? '') === 'Dishub'
        && str_contains($vHtmlVar, 'Premium SpeedBoat')
        && str_contains($vHtmlVar, 'Dishub'),
        'Varian kapal tersimpan di tour_booking_items.variant_label & tampil di Voucher PDF'
    );
} finally {
    $cleanup();
}

echo "\nTotal: {$passes} pass, {$fails} fail\n";
exit($fails > 0 ? 1 : 0);
