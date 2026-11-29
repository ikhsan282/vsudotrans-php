<?php
/**
 * Seeder idempoten 10 transaksi dummy realistis Modul Paket Wisata
 * (Private Trip Tier, Private Pax Ganjil, Add-on, Grup Besar 13+, Open Trip Batch,
 * Pembayaran DP/Lunas ke Invoice & Buku Kas, Manifest Peserta lengkap dengan Umur & Gender,
 * serta Settlement HPP Mitra) untuk MTM (default company_id = 1).
 *
 * Penggunaan CLI:
 *   php database/seeds/seed_tour_dummy_trx.php
 *   php database/seeds/seed_tour_dummy_trx.php --company=1
 *   php database/seeds/seed_tour_dummy_trx.php --clean
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/tour_service.php';
require_once __DIR__ . '/../../includes/invoice_service.php';

$args      = array_slice($argv ?? [], 1);
$cleanMode = in_array('--clean', $args, true);
$compArg   = '';
foreach ($args as $arg) {
    if (str_starts_with($arg, '--company=')) {
        $compArg = trim(substr($arg, 10));
    }
}

$db = db();
tour_ensure_schema();
$actor = 'tour_dummy_seed';

// Resolve perusahaan target: default kode 'MTM', fallback id = 1
if ($compArg !== '') {
    if (ctype_digit($compArg)) {
        $cidVal = (int) $compArg;
        $stC = $db->prepare('SELECT id, code, name FROM companies WHERE id = ? LIMIT 1');
        $stC->bind_param('i', $cidVal);
    } else {
        $codeVal = strtoupper($compArg);
        $stC = $db->prepare('SELECT id, code, name FROM companies WHERE UPPER(code) = ? LIMIT 1');
        $stC->bind_param('s', $codeVal);
    }
    $stC->execute();
    $company = $stC->get_result()->fetch_assoc();
    $stC->close();
} else {
    $resC = $db->query("SELECT id, code, name FROM companies WHERE UPPER(code) = 'MTM' ORDER BY id ASC LIMIT 1");
    $company = $resC ? $resC->fetch_assoc() : null;
    if (!$company) {
        $resC2 = $db->query('SELECT id, code, name FROM companies WHERE id = 1 LIMIT 1');
        $company = $resC2 ? $resC2->fetch_assoc() : null;
    }
}

if (!$company) {
    fwrite(STDERR, "Gagal: perusahaan target tidak ditemukan.\n");
    exit(1);
}
$cid = (int) $company['id'];

if ($cleanMode) {
    echo "=== Membersihkan Data Dummy Wisata ({$company['code']} id={$cid}) ===\n";
    $bks = $db->query("SELECT id, document_number FROM tour_bookings WHERE company_id = {$cid} AND created_user = '{$actor}' ORDER BY id DESC")->fetch_all(MYSQLI_ASSOC);
    foreach ($bks as $bk) {
        $doc = tour_booking_delete((int) $bk['id'], $cid);
        echo " - Hapus booking {$doc}\n";
    }
    $stts = $db->query("SELECT id FROM tour_partner_settlements WHERE company_id = {$cid} AND created_user = '{$actor}' ORDER BY id DESC")->fetch_all(MYSQLI_ASSOC);
    foreach ($stts as $sr) {
        tour_settlement_delete((int) $sr['id'], $cid);
        echo " - Hapus settlement #{$sr['id']}\n";
    }
    $db->query("DELETE FROM tour_schedules WHERE company_id = {$cid} AND created_user = '{$actor}'");
    $db->query("DELETE FROM tour_packages WHERE company_id = {$cid} AND created_user = '{$actor}'");
    echo "Selesai membersihkan data dummy.\n";
    exit(0);
}

// Cek idempotensi: bila sudah ada booking buatan tour_dummy_seed, jangan duplikat
$stExist = $db->prepare("SELECT COUNT(*) FROM tour_bookings WHERE company_id = ? AND created_user = ?");
$stExist->bind_param('is', $cid, $actor);
$stExist->execute();
$existCnt = (int) ($stExist->get_result()->fetch_column() ?: 0);
$stExist->close();

if ($existCnt > 0) {
    echo "=== Seeder 10 Transaksi Dummy Wisata ({$company['code']}) ===\n";
    echo "Status: SUDAH ADA ({$existCnt} booking buatan {$actor}, idempoten - tidak duplikat).\n";
    echo "Gunakan `--clean` jika ingin mereset dan mengulang seeder.\n";
    exit(0);
}

// Pastikan master Pulau Pari 2H1M & Mitra MTR-PARI tersedia
$privPkgId = tour_seed_pulau_pari_sample($cid, $actor);
$privLoaded = tour_package_load($privPkgId, $cid);
if (!$privLoaded) {
    fwrite(STDERR, "Gagal memuat paket PARI-2H1M-PRV.\n");
    exit(1);
}
$stP = $db->prepare("SELECT id FROM tour_partners WHERE company_id = ? AND code = 'MTR-PARI' LIMIT 1");
$stP->bind_param('i', $cid);
$stP->execute();
$partnerId = (int) ($stP->get_result()->fetch_column() ?: 0);
$stP->close();

// Cari item Sepeda Listrik & Alat Snorkeling dari paket Private untuk simulasi add-on / custom
$elecBikeId = 0;
foreach ($privLoaded['items'] as $it) {
    if (stripos((string) $it['name'], 'Sepeda Listrik') !== false) {
        $elecBikeId = (int) $it['id'];
    }
}

// Cabang & metode bayar aktif perusahaan
$brRes = $db->query("SELECT id FROM branches WHERE company_id = {$cid} AND is_active = 1 ORDER BY id ASC LIMIT 1");
$branchId = $brRes ? (int) ($brRes->fetch_column() ?: 0) : 0;
if ($branchId <= 0) {
    $brRes2 = $db->query("SELECT id FROM branches WHERE company_id = {$cid} ORDER BY id ASC LIMIT 1");
    $branchId = $brRes2 ? (int) ($brRes2->fetch_column() ?: 0) : null;
}

$pmRows = finance_active_payment_methods($cid);
$pmTransferId = null;
$pmTransferNm = 'Transfer Bank';
$pmCashId     = null;
$pmCashNm     = 'Tunai / Cash';
foreach ($pmRows as $pm) {
    $nmLow = strtolower((string) $pm['name']);
    if ($pmTransferId === null && (str_contains($nmLow, 'tf') || str_contains($nmLow, 'transfer') || str_contains($nmLow, 'bca') || str_contains($nmLow, 'bank'))) {
        $pmTransferId = (int) $pm['id'];
        $pmTransferNm = (string) $pm['name'];
    }
    if ($pmCashId === null && (str_contains($nmLow, 'tunai') || str_contains($nmLow, 'cash'))) {
        $pmCashId = (int) $pm['id'];
        $pmCashNm = (string) $pm['name'];
    }
}
if ($pmTransferId === null && $pmRows) {
    $pmTransferId = (int) $pmRows[0]['id'];
    $pmTransferNm = (string) $pmRows[0]['name'];
}
if ($pmCashId === null) {
    $pmCashId = $pmTransferId;
    $pmCashNm = $pmTransferNm;
}

// Buat/cari paket Open Trip Pulau Pari 2H1M
$stOt = $db->prepare("SELECT id FROM tour_packages WHERE company_id = ? AND code = 'PARI-2H1M-OT' LIMIT 1");
$stOt->bind_param('i', $cid);
$stOt->execute();
$otPkgId = (int) ($stOt->get_result()->fetch_column() ?: 0);
$stOt->close();

if ($otPkgId <= 0) {
    $otItin = "Hari 1:\n06.30 - Meeting point Pelabuhan Kali Adem Muara Angke\n08.00 - Kapal berangkat ke Pulau Pari\n10.30 - Check-in homestay sharing & makan siang\n13.00 - Snorkeling gabungan & dokumentasi\n19.30 - Makan malam + BBQ ikan\n\nHari 2:\n06.00 - Sunrise Pantai Pasir Perawan & sepeda\n11.00 - Kembali ke Kali Adem";
    $otTerms = "1. Open Trip berangkat minimal 6 peserta gabungan.\n2. DP Rp 150.000/pax untuk mengunci seat kapal.\n3. Pelunasan H-3 sebelum keberangkatan.";
    $insOt = $db->prepare("INSERT INTO tour_packages
        (company_id, code, name, name_en, trip_mode, transport_mode, destination, meeting_point,
         duration_days, duration_nights, default_margin_pct, rounding_step, open_trip_price, min_pax, max_pax,
         itinerary, terms, notes, is_active, created_user)
        VALUES (?, 'PARI-2H1M-OT', 'Open Trip Pulau Pari 2H1M', 'Open Trip Pari Island (2D1N)', 'open_trip', 'partner_only',
                'Pulau Pari, Kepulauan Seribu', 'Pelabuhan Kali Adem, Muara Angke',
                2, 1, 15.00, 5000, 420000, 1, 25, ?, ?, 'Paket Open Trip gabungan akhir pekan Pulau Pari', 1, ?)");
    $insOt->bind_param('isss', $cid, $otItin, $otTerms, $actor);
    $insOt->execute();
    $otPkgId = (int) $db->insert_id;
    $insOt->close();

    $otItems = [
        [1, 'Transportasi Kapal Berangkat',         'Boat Ticket Depart (Kali Adem – Pari Island)', 'optional', 'per_pax', 75000,  75000,  1],
        [2, 'Transportasi Kapal Pulang',            'Boat Ticket Return (Pari Island – Kali Adem)', 'optional', 'per_pax', 75000,  75000,  1],
        [3, 'Peron Pelabuhan',                      'Port Boarding Fee',                             'wajib',    'per_pax', 2000,   2000,   1],
        [4, 'Homestay AC Sharing & Makan 3x+BBQ',   'Sharing AC Homestay & 3x+BBQ',                'wajib',    'per_pax', 130000, 130000, 1],
        [5, 'Kapal, Alat Snorkeling & Kamera',    'Snorkeling Gear, Boat & Photo',               'wajib',    'per_pax', 55000,  55000,  1],
        [6, 'Sepeda Santai & Guide Lokal',        'Bicycle Rental & Local Guide',                'wajib',    'per_pax', 30000,  30000,  1],
        [7, 'Tiket Pantai Pasir Perawan & Bintang', 'Beach Entrance Fees',                         'exclude',  'per_pax', 10000,  10000,  0],
    ];
    $insOi = $db->prepare('INSERT INTO tour_package_items (package_id, company_id, sort_order, name, name_en, category, calc_type, min_pax, max_pax, partner_id, cost_price, sell_price, default_selected) VALUES (?, ?, ?, ?, ?, ?, ?, 1, NULL, ?, ?, ?, ?)');
    foreach ($otItems as $oi) {
        $insOi->bind_param('iiissssiddi', $otPkgId, $cid, $oi[0], $oi[1], $oi[2], $oi[3], $oi[4], $partnerId, $oi[5], $oi[6], $oi[7]);
        $insOi->execute();
    }
    $insOi->close();
}

// Helper cari / buat jadwal Open Trip
$ensureSched = static function (string $code, string $startDate, string $endDate, string $guide, string $guidePh) use ($db, $cid, $branchId, $otPkgId, $actor): int {
    $st = $db->prepare('SELECT id FROM tour_schedules WHERE company_id = ? AND code = ? LIMIT 1');
    $st->bind_param('is', $cid, $code);
    $st->execute();
    $sid = (int) ($st->get_result()->fetch_column() ?: 0);
    $st->close();
    if ($sid > 0) {
        return $sid;
    }
    $ins = $db->prepare("INSERT INTO tour_schedules
        (company_id, branch_id, package_id, code, start_date, end_date, departure_time, meeting_point, quota_max, min_pax_go, guide_name, guide_phone, status, note, created_user)
        VALUES (?, ?, ?, ?, ?, ?, '06:30:00', 'Pelabuhan Kali Adem, Muara Angke', 15, 6, ?, ?, 'open', 'Batch Open Trip akhir pekan Pulau Pari', ?)");
    $ins->bind_param('iiissssss', $cid, $branchId, $otPkgId, $code, $startDate, $endDate, $guide, $guidePh, $actor);
    $ins->execute();
    $sid = (int) $db->insert_id;
    $ins->close();
    return $sid;
};

// Tanggal tersebar dalam bulan berjalan (+/- hari dari hari ini, tetap dalam range Y-m-01..Y-m-t bila memungkinkan)
$ymBase = date('Y-m-');
$d = static fn(int $dayNum): string => $ymBase . str_pad((string) max(1, min((int) date('t'), $dayNum)), 2, '0', STR_PAD_LEFT);

$schedAId = $ensureSched('OT-PARI-' . date('ym') . 'A', $d(21), $d(22), 'Bang Jali', '081288991101');
$schedBId = $ensureSched('OT-PARI-' . date('ym') . 'B', $d(28), $d(29), 'Mas Fajar', '081288991102');

// Helper cari / buat penumpang master
$ensurePassenger = static function (string $name, string $phone) use ($db, $cid, $actor): int {
    $normPh = normalize_phone_62($phone) ?: $phone;
    $st = $db->prepare('SELECT id FROM passengers WHERE company_id = ? AND phone_number = ? LIMIT 1');
    $st->bind_param('is', $cid, $normPh);
    $st->execute();
    $pid = (int) ($st->get_result()->fetch_column() ?: 0);
    $st->close();
    if ($pid > 0) {
        return $pid;
    }
    $pCode = 'PAX-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
    $ins = $db->prepare('INSERT INTO passengers (company_id, code, name, phone_number, created_user) VALUES (?, ?, ?, ?, ?)');
    $ins->bind_param('issss', $cid, $pCode, $name, $normPh, $actor);
    $ins->execute();
    $pid = (int) $db->insert_id;
    $ins->close();
    return $pid;
};

// Default included ids untuk paket Private (agar mudah simulasi tambah add-on sepeda listrik)
$defaultPrivItemIds = [];
foreach ($privLoaded['items'] as $it) {
    if (!empty($it['default_selected']) && ($it['category'] ?? '') !== 'exclude') {
        $defaultPrivItemIds[] = (int) $it['id'];
    }
}

$scenarios = [
    [
        'pkg_id' => $privPkgId, 'sched_id' => null, 'pax' => 2,
        'date' => $d(2), 'end_date' => $d(3), 'status' => 'done',
        'pay_mode' => 'dp_then_full', 'discount' => 0, 'addon_bike' => 0,
        'leader' => ['Raka Pratama', '6281210001001', 28, 'L', '3174012801980001'],
        'extra_pax' => [
            ['Salsa Amalia', 26, 'P', '081210001002', '3174016605000002'],
        ],
        'guide' => ['Bang Jali', '081288991101'],
        'note'  => 'Trip honeymoon 2 pax (Tier brosurnya 995rb/org)',
        'settle_hpp' => true,
    ],
    [
        'pkg_id' => $privPkgId, 'sched_id' => null, 'pax' => 3,
        'date' => $d(5), 'end_date' => $d(6), 'status' => 'done',
        'pay_mode' => 'full_direct', 'discount' => 0, 'addon_bike' => 0,
        'leader' => ['Bima Santoso', '6281210002001', 32, 'L', '3275013201940003'],
        'extra_pax' => [
            ['Dinda Kartika', 30, 'P', '081210002002', '3275017003960004'],
            ['Kiano Santoso', 7,  'L', '-',            '-'],
        ],
        'guide' => ['Mas Fajar', '081288991102'],
        'note'  => 'Grup keluarga kecil 3 pax (pax ganjil -> Kalkulator Komponen Aktual)',
        'settle_hpp' => true,
    ],
    [
        'pkg_id' => $privPkgId, 'sched_id' => null, 'pax' => 4,
        'date' => $d(8), 'end_date' => $d(9), 'status' => 'done',
        'pay_mode' => 'dp_then_full', 'discount' => 0, 'addon_bike' => 2,
        'leader' => ['Nadira Putri', '6281210003001', 25, 'P', '3173026504010005'],
        'extra_pax' => [
            ['Guntur Wijaya', 27, 'L', '081210003002', '3173022708990006'],
            ['Maya Lestari',  25, 'P', '081210003003', '3173026511010007'],
            ['Reza Maulana',  26, 'L', '081210003004', '3173022602000008'],
        ],
        'guide' => ['Bang Jali', '081288991101'],
        'note'  => '4 Pax Tier + Add-on 2 unit Sepeda Listrik',
        'settle_hpp' => false,
    ],
    [
        'pkg_id' => $privPkgId, 'sched_id' => null, 'pax' => 5,
        'date' => $d(12), 'end_date' => $d(13), 'status' => 'on_trip',
        'pay_mode' => 'dp_half', 'discount' => 0, 'addon_bike' => 0,
        'leader' => ['Fajar Nugroho', '6281210004001', 31, 'L', '3201053103950009'],
        'extra_pax' => [
            ['Tania Kurnia', 29, 'P', '081210004002', ''],
            ['Alif Rahman',  30, 'L', '081210004003', ''],
            ['Citra Dewi',   28, 'P', '081210004004', ''],
            ['Bagas Adi',    31, 'L', '081210004005', ''],
        ],
        'guide' => ['Bang Omen', '081288991103'],
        'note'  => 'Grup 5 pax alumni kampus (Kalkulator Komponen Aktual)',
        'settle_hpp' => false,
    ],
    [
        'pkg_id' => $privPkgId, 'sched_id' => null, 'pax' => 6,
        'date' => $d(15), 'end_date' => $d(16), 'status' => 'scheduled',
        'pay_mode' => 'full_direct', 'discount' => 0, 'addon_bike' => 0,
        'leader' => ['Hendra Kusuma', '6281210005001', 35, 'L', '3671011507910010'],
        'extra_pax' => [
            ['Yuniarti Sari', 33, 'P', '081210005002', ''],
            ['Rafiq Kusuma',  10, 'L', '-',            ''],
            ['Keisya Kusuma', 8,  'P', '-',            ''],
            ['Surya Kusuma',  58, 'L', '081210005005', ''],
            ['Ratna Dewi',    54, 'P', '081210005006', ''],
        ],
        'guide' => ['Bang Jali', '081288991101'],
        'note'  => 'Family gathering 6 pax (Tier 530rb/pax)',
        'settle_hpp' => true,
    ],
    [
        'pkg_id' => $privPkgId, 'sched_id' => null, 'pax' => 8,
        'date' => $d(18), 'end_date' => $d(19), 'status' => 'scheduled',
        'pay_mode' => 'dp_half', 'discount' => 100000, 'addon_bike' => 0,
        'leader' => ['Larasati Indah', '6281210006001', 27, 'P', '3171042709990011'],
        'extra_pax' => [
            ['Kevin Pratama', 28, 'L', '081210006002', ''],
            ['Bella Safira',  26, 'P', '081210006003', ''],
            ['Rendi Putra',   29, 'L', '081210006004', ''],
            ['Vina Melati',   27, 'P', '081210006005', ''],
        ],
        'guide' => ['Mas Fajar', '081288991102'],
        'note'  => 'Outing tim startup 8 pax, diskon repeat order Rp 100.000',
        'settle_hpp' => false,
    ],
    [
        'pkg_id' => $privPkgId, 'sched_id' => null, 'pax' => 14,
        'date' => $d(24), 'end_date' => $d(25), 'status' => 'draft',
        'pay_mode' => 'unpaid', 'discount' => 0, 'addon_bike' => 0,
        'leader' => ['Wahyu Hidayat', '6281210007001', 36, 'L', '3276023606900012'],
        'extra_pax' => [
            ['Eko Yulianto',  34, 'L', '081210007002', ''],
            ['Nadia Safitri', 29, 'P', '081210007003', ''],
            ['Fikri Fauzan',  27, 'L', '081210007004', ''],
        ],
        'guide' => ['Bang Omen', '081288991103'],
        'note'  => 'Corporate gathering 14 pax (auto Homestay Besar & Kapal Besar), menunggu DP',
        'settle_hpp' => false,
    ],
    [
        'pkg_id' => $otPkgId, 'sched_id' => $schedAId, 'pax' => 3,
        'date' => $d(21), 'end_date' => $d(22), 'status' => 'scheduled',
        'pay_mode' => 'full_direct', 'discount' => 0, 'addon_bike' => 0,
        'leader' => ['Kevin Gunawan', '6281210008001', 24, 'L', '3172052408020013'],
        'extra_pax' => [
            ['Sherly Tan',   23, 'P', '081210008002', ''],
            ['Andre Wijaya', 25, 'L', '081210008003', ''],
        ],
        'guide' => ['Bang Jali', '081288991101'],
        'note'  => 'Open Trip Batch A - 3 pax lunas',
        'settle_hpp' => false,
    ],
    [
        'pkg_id' => $otPkgId, 'sched_id' => $schedAId, 'pax' => 4,
        'date' => $d(21), 'end_date' => $d(22), 'status' => 'scheduled',
        'pay_mode' => 'dp_half', 'discount' => 0, 'addon_bike' => 0,
        'leader' => ['Aulia Rahma', '6281210009001', 22, 'P', '3273016212040014'],
        'extra_pax' => [
            ['Zaki Mubarak', 23, 'L', '081210009002', ''],
            ['Putri Ayu',    22, 'P', '081210009003', ''],
            ['Ilham Akbar',  24, 'L', '081210009004', ''],
        ],
        'guide' => ['Bang Jali', '081288991101'],
        'note'  => 'Open Trip Batch A - 4 pax DP 50%',
        'settle_hpp' => false,
    ],
    [
        'pkg_id' => $otPkgId, 'sched_id' => $schedBId, 'pax' => 2,
        'date' => $d(28), 'end_date' => $d(29), 'status' => 'draft',
        'pay_mode' => 'unpaid', 'discount' => 0, 'addon_bike' => 0,
        'leader' => ['Tari Puspita', '6281210010001', 26, 'P', '3175066603000015'],
        'extra_pax' => [
            ['Galih Permana', 27, 'L', '081210010002', ''],
        ],
        'guide' => ['Mas Fajar', '081288991102'],
        'note'  => 'Open Trip Batch B - 2 pax booking baru',
        'settle_hpp' => false,
    ],
];

echo "=== Inject 10 Transaksi Dummy Wisata ({$company['code']} id={$cid}) ===\n";
$createdCount = 0;
$settledCount = 0;

foreach ($scenarios as $idx => $sc) {
    [$lName, $lPhone, $lAge, $lGender, $lKtp] = $sc['leader'];
    $passengerId = $ensurePassenger($lName, $lPhone);

    $participants = [[
        'passenger_id' => $passengerId,
        'name'         => $lName,
        'age'          => $lAge,
        'gender'       => $lGender,
        'phone'        => $lPhone,
        'id_number'    => $lKtp,
        'note'         => 'Ketua Rombongan',
        'is_leader'    => 1,
    ]];
    foreach ($sc['extra_pax'] as $ep) {
        $participants[] = [
            'name'      => $ep[0],
            'age'       => $ep[1],
            'gender'    => $ep[2],
            'phone'     => $ep[3],
            'id_number' => $ep[4],
            'note'      => '',
            'is_leader' => 0,
        ];
    }

    $itemSel = [];
    if ($sc['addon_bike'] > 0 && $elecBikeId > 0) {
        $incIds = $defaultPrivItemIds;
        $incIds[] = $elecBikeId;
        $itemSel = [
            'included_item_ids' => $incIds,
            'custom_qty'        => [$elecBikeId => $sc['addon_bike']],
        ];
    }

    // Hitung estimasi tagihan lebih dulu untuk menentukan nominal DP awal
    $pkgLoaded = tour_package_load($sc['pkg_id'], $cid);
    $quote     = tour_calculate_quote($pkgLoaded['package'], $pkgLoaded['items'], $pkgLoaded['tiers'], $sc['pax'], $itemSel + ['discount' => $sc['discount']]);
    $totTag    = (float) $quote['total_price'];

    $initPay = null;
    if ($sc['pay_mode'] === 'full_direct') {
        $initPay = ['amount' => $totTag, 'payment_method_id' => $pmTransferId, 'pay_type' => 'Pelunasan', 'pay_method' => $pmTransferNm, 'note' => 'Pelunasan langsung dummy'];
    } elseif ($sc['pay_mode'] === 'dp_half' || $sc['pay_mode'] === 'dp_then_full') {
        $dpAmt = round($totTag * 0.5, -3);
        if ($dpAmt > 0 && $dpAmt < $totTag) {
            $initPay = ['amount' => $dpAmt, 'payment_method_id' => $pmTransferId, 'pay_type' => 'Down Payment (DP)', 'pay_method' => $pmTransferNm, 'note' => 'DP 50% booking'];
        }
    }

    $res = tour_booking_create(
        [
            'company_id'      => $cid,
            'branch_id'       => $branchId,
            'package_id'      => $sc['pkg_id'],
            'schedule_id'     => $sc['sched_id'],
            'passenger_id'    => $passengerId,
            'date'            => $sc['date'],
            'end_date'        => $sc['end_date'],
            'time'            => '06:30',
            'pax_count'       => $sc['pax'],
            'meeting_point'   => 'Pelabuhan Kali Adem, Muara Angke',
            'guide_name'      => $sc['guide'][0],
            'guide_phone'     => $sc['guide'][1],
            'discount_amount' => $sc['discount'],
            'note'            => $sc['note'],
        ],
        $itemSel,
        $participants,
        $initPay,
        $actor
    );
    $createdCount++;

    // Jika dp_then_full -> tambahkan pelunasan tahap ke-2 agar riwayat pembayaran tampil 2 baris
    if ($sc['pay_mode'] === 'dp_then_full' && $initPay !== null) {
        $remPay = round($totTag - (float) $initPay['amount'], 2);
        if ($remPay > 0) {
            invoice_add_payment($res['invoice_id'], $cid, $remPay, $pmCashId, 'Pelunasan | ' . $pmCashNm . ' - Pelunasan H-1', $actor, false, null, true);
        }
    }

    // Sesuaikan status booking sesuai skenario (tour_booking_create menyetel draft jika belum bayar, scheduled jika sudah bayar)
    $bkAfter = tour_booking_find($res['id'], $cid);
    if ($bkAfter && $sc['status'] !== $bkAfter['current_status'] && $sc['status'] !== 'draft') {
        if ($sc['status'] === 'done') {
            if ($bkAfter['current_status'] === 'draft') {
                booking_change_status('tour', $res['id'], $cid, 'scheduled', 'Konfirmasi trip', $actor);
            }
            booking_change_status('tour', $res['id'], $cid, 'on_trip', 'Trip dimulai', $actor);
            booking_change_status('tour', $res['id'], $cid, 'done', 'Trip selesai', $actor);
        } elseif ($sc['status'] === 'on_trip') {
            if ($bkAfter['current_status'] === 'draft') {
                booking_change_status('tour', $res['id'], $cid, 'scheduled', 'Konfirmasi trip', $actor);
            }
            booking_change_status('tour', $res['id'], $cid, 'on_trip', 'Sedang berjalan', $actor);
        } elseif ($sc['status'] === 'scheduled' && $bkAfter['current_status'] === 'draft') {
            booking_change_status('tour', $res['id'], $cid, 'scheduled', 'Jadwal dikonfirmasi', $actor);
        }
    }

    // Settlement HPP mitra untuk sebagian booking
    if ($sc['settle_hpp'] && $partnerId > 0 && (float) $res['total_cost_hpp'] > 0) {
        tour_settlement_create($cid, [
            'partner_id'      => $partnerId,
            'booking_id'      => $res['id'],
            'settlement_date' => $sc['date'],
            'amount'          => (float) $res['total_cost_hpp'],
            'payment_method'  => $pmTransferNm,
            'reference_no'    => 'STL-' . date('ym') . '-' . str_pad((string) ($idx + 1), 2, '0', STR_PAD_LEFT),
            'note'            => 'Pelunasan HPP Mitra ' . $res['document_number'],
        ], $actor);
        $settledCount++;
    }

    printf(
        " [%02d] %-14s | %2d pax | %-11s | %-9s | Jual Rp %-10s | HPP Rp %s\n",
        $idx + 1,
        $res['document_number'],
        $sc['pax'],
        $lName,
        $sc['status'],
        number_format($totTag, 0, ',', '.'),
        number_format((float) $res['total_cost_hpp'], 0, ',', '.')
    );
}

echo "\nSelesai: {$createdCount} booking dummy + {$settledCount} settlement mitra HPP berhasil dibuat.\n";
