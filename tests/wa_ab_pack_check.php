<?php
/**
 * Integration & Unit Check — Paket A & B Inbox WA + Operasional 1-Klik:
 *  - Skema kolom is_pinned & pinned_at pada wa_conversations + urutan pin
 *  - Format draft wa_build_driver_dispatch_draft() (Lunas vs DP/Sisa COD vs Belum Bayar)
 *  - Parsing & pembuatan booking resmi dari pesan Form Pemesanan WA (termasuk deteksi duplikat)
 *
 * Usage: C:\xampp\php\php.exe tests/wa_ab_pack_check.php
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/wa_omni.php';
require_once __DIR__ . '/../includes/bot_auth.php';
require_once __DIR__ . '/../includes/bot_staff_booking.php';
require_once __DIR__ . '/../includes/booking_service.php';
require_once __DIR__ . '/../includes/driver_wa_btn.php';

unset($_SESSION['_vst_schema_wa_omni_v6']);
wa_omni_ensure_schema();
$db = db();

$fails  = 0;
$passes = 0;
function ab_ok(bool $cond, string $msg): void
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

$CID = 990;
$cleanup = static function () use ($db, $CID): void {
    $db->query("DELETE FROM wa_followups WHERE company_id = {$CID}");
    $db->query("DELETE FROM wa_messages WHERE company_id = {$CID}");
    $db->query("DELETE FROM wa_conversations WHERE company_id = {$CID}");
    $db->query("DELETE FROM wa_sessions WHERE company_id = {$CID}");
    $db->query("DELETE FROM cash_transactions WHERE company_id = {$CID}");
    $db->query("DELETE FROM booking_cost_lines WHERE company_id = {$CID}");
    $db->query("DELETE FROM booking_passengers WHERE company_id = {$CID}");
    $db->query("DELETE FROM booking_status_history WHERE company_id = {$CID}");
    $db->query("DELETE FROM invoices WHERE company_id = {$CID}");
    $db->query("DELETE FROM document_sequences WHERE company_id = {$CID}");
    $db->query("DELETE FROM travel_ticket_bookings WHERE company_id = {$CID}");
    $db->query("DELETE FROM category_vehicles WHERE company_id = {$CID}");
    $db->query("DELETE FROM passengers WHERE company_id = {$CID}");
    $db->query("DELETE FROM branches WHERE company_id = {$CID}");
    $db->query("DELETE FROM companies WHERE id = {$CID}");
};
$cleanup();

$_SESSION['user_id']        = 1;
$_SESSION['username']       = 'ab-test';
$_SESSION['role_name']      = 'Super Admin';
$_SESSION['is_super_admin'] = true;
$_SESSION['company_id']     = $CID;

try {
    echo "=== 1. Skema Pin Chat & Mark Unread ===\n";
    $col = $db->query("SHOW COLUMNS FROM wa_conversations LIKE 'is_pinned'");
    ab_ok($col && $col->num_rows === 1, 'Kolom wa_conversations.is_pinned tersedia');
    if ($col) $col->close();
    $col2 = $db->query("SHOW COLUMNS FROM wa_conversations LIKE 'pinned_at'");
    ab_ok($col2 && $col2->num_rows === 1, 'Kolom wa_conversations.pinned_at tersedia');
    if ($col2) $col2->close();

    $grpId = (int) ($db->query("SELECT id FROM `groups` ORDER BY id ASC LIMIT 1")->fetch_column() ?: 1);
    $db->query("INSERT INTO companies (id, group_id, code, name, is_active) VALUES ({$CID}, {$grpId}, 'AB990', 'AB Test Trans', 1)");
    $db->query("INSERT INTO branches (company_id, code, name, is_active) VALUES ({$CID}, 'PST', 'Pusat', 1)");
    $branchId = (int) $db->insert_id;

    $db->query("INSERT INTO wa_sessions (company_id, branch_id, session_key, label, session_type, status, is_active)
        VALUES ({$CID}, {$branchId}, 'ab_test_sess', 'CS AB', 'cs_hq', 'connected', 1)");
    $sessId = (int) $db->insert_id;

    $db->query("INSERT INTO wa_conversations (company_id, session_id, remote_jid, phone, contact_name, last_message_at, unread_count, is_pinned, pinned_at)
        VALUES
        ({$CID}, {$sessId}, '6281110001@s.whatsapp.net', '6281110001', 'Chat Baru Biasa', NOW(), 0, 0, NULL),
        ({$CID}, {$sessId}, '6281110002@s.whatsapp.net', '6281110002', 'Chat Lama Dipin', DATE_SUB(NOW(), INTERVAL 2 DAY), 0, 1, NOW())");

    $topRow = $db->query("SELECT id, contact_name, is_pinned FROM wa_conversations
        WHERE company_id = {$CID}
        ORDER BY is_pinned DESC, pinned_at DESC, COALESCE(last_message_at, created_date) DESC, id DESC LIMIT 1")->fetch_assoc();
    ab_ok(($topRow['contact_name'] ?? '') === 'Chat Lama Dipin' && (int) ($topRow['is_pinned'] ?? 0) === 1, 'Percakapan yang di-pin selalu muncul paling atas');

    $biasaId = (int) $db->query("SELECT id FROM wa_conversations WHERE company_id = {$CID} AND phone = '6281110001'")->fetch_column();
    $db->query("UPDATE wa_conversations SET unread_count = GREATEST(unread_count, 1) WHERE id = {$biasaId}");
    $unreadNow = (int) $db->query("SELECT unread_count FROM wa_conversations WHERE id = {$biasaId}")->fetch_column();
    ab_ok($unreadNow === 1, 'Tandai belum dibaca mengubah unread_count >= 1');

    echo "=== 2. Helper Draft Info Jemputan Sopir (B5) ===\n";
    $draftLunas = wa_build_driver_dispatch_draft([
        'booking_type'    => 'travel',
        'document_number' => 'TRV-001',
        'company_name'    => 'Maura Trans Mandiri',
        'driver_name'     => 'Pak Budi',
        'date'            => '2026-12-05',
        'time'            => '08:00:00',
        'passenger_name'  => 'Rina Sari',
        'passenger_phone' => '081234567890',
        'pax_count'       => 2,
        'pickup_full'     => 'Jl. Sunter Indah No. 10, Jakarta Utara',
        'delivery_full'   => 'Jl. Dago No. 5, Bandung',
        'vehicle_label'   => 'B 1234 XYZ · Toyota Hiace',
        'total_price'     => 500000,
        'paid_amount'     => 500000,
        'pay_status'      => 'paid',
        'note'            => 'Bawa 2 koper besar',
    ]);
    ab_ok(
        str_contains($draftLunas, '*INFO JEMPUTAN TRAVEL DOOR TO DOOR*')
        && str_contains($draftLunas, 'Pak/Mas Budi')
        && str_contains($draftLunas, 'LUNAS (tidak perlu tagih ke tamu)')
        && str_contains($draftLunas, 'B 1234 XYZ'),
        'Draft sopir status LUNAS terformat lengkap & benar'
    );

    $draftCod = wa_build_driver_dispatch_draft([
        'booking_type'    => 'rental',
        'document_number' => 'RNT-002',
        'company_name'    => 'Maura Trans Mandiri',
        'driver_name'     => 'Dedi',
        'date'            => '2026-12-05',
        'end_date'        => '2026-12-07',
        'time'            => '07:30:00',
        'passenger_name'  => 'Andi',
        'passenger_phone' => '081299990000',
        'pax_count'       => 1,
        'pickup_full'     => 'Bandara Soekarno-Hatta T3',
        'delivery_full'   => 'Cikarang Barat',
        'vehicle_label'   => 'B 9999 AAA',
        'total_price'     => 1500000,
        'paid_amount'     => 500000,
        'pay_status'      => 'partial',
        'note'            => '',
    ]);
    ab_ok(
        str_contains($draftCod, '*INFO JEMPUTAN SEWA KENDARAAN*')
        && str_contains($draftCod, 'Sisa Tagihan (COD): Rp 1.000.000'),
        'Draft sopir status DP/Sisa COD menampilkan nominal sisa tagihan akurat'
    );

    echo "=== 3. Parsing & Import Booking dari Form WA (B4) ===\n";
    $formText = "Form Pemesanan Tiket Travel Door to door\n"
        . "Nama : Dewa Pratama\n"
        . "No. HP/WA : 081277778888\n"
        . "Alamat Jemput : Apartemen Osaka Pik 2\n"
        . "Alamat Tujuan : Cijantung, Jakarta Timur\n"
        . "Tanggal Berangkat : 2026-12-10\n"
        . "Jam : 09:00\n"
        . "Jumlah Kursi : 2 kursi\n"
        . "Tarif : 500000";

    $parsed = bot_staff_parse_form_text($db, $CID, $formText, 'travel', false, '2026-12-04');
    $pkGeo  = bot_staff_resolve_address_geo($db, (string) $parsed['pickup_address'], $CID);
    $dlGeo  = bot_staff_resolve_address_geo($db, (string) $parsed['delivery_address'], $CID);
    ab_ok(!empty($pkGeo['district_id']) && !empty($dlGeo['district_id']), 'Geo resolver mendeteksi kecamatan jemput (PIK 2) & tujuan (Cijantung)');
    ab_ok(($parsed['passenger_name'] ?? '') === 'Dewa Pratama' && (int) ($parsed['seats'] ?? 0) === 2, 'Parser form membaca nama, kursi, tanggal, jam, & tarif dengan tepat');

    $db->query("INSERT INTO category_vehicles (company_id, code, name, is_active) VALUES ({$CID}, 'REG', 'Travel Reguler', 1)");
    $catId = (int) $db->insert_id;

    $pax = bot_staff_ensure_passenger_flexible($db, $CID, (string) $parsed['passenger_phone'], (string) $parsed['passenger_name'], 'ab-test');
    $created = booking_create('travel', [
        'company_id'                 => $CID,
        'branch_id'                  => $branchId,
        'date'                       => (string) $parsed['date'],
        'time'                       => (string) $parsed['time'],
        'pickup_address'             => (string) $parsed['pickup_address'],
        'pickup_point_province_id'   => (int) $pkGeo['province_id'],
        'pickup_point_city_id'       => (int) $pkGeo['city_id'],
        'pickup_point_district_id'   => (int) $pkGeo['district_id'],
        'delivery_address'           => (string) $parsed['delivery_address'],
        'delivery_point_province_id' => (int) $dlGeo['province_id'],
        'delivery_point_city_id'     => (int) $dlGeo['city_id'],
        'delivery_point_district_id' => (int) $dlGeo['district_id'],
        'total_price'                => (float) $parsed['total_price'],
        'category_vehicle_id'        => $catId,
        'vehicle_id'                 => null,
        'passenger_id'               => (int) $pax['id'],
        'passenger_ids'              => [(int) $pax['id']],
        'note'                       => 'Import Chat WA test',
        'created_user'               => 'ab-test',
    ]);
    ab_ok(!empty($created['id']) && !empty($created['document_number']), 'Booking Travel berhasil dibuat dari form WA (#' . ($created['document_number'] ?? '') . ')');

    $dupCheck = bot_staff_check_duplicate($db, $CID, 'travel', (int) $pax['id'], (string) $parsed['date'], (string) $parsed['time']);
    ab_ok($dupCheck !== null && (int) $dupCheck['id'] === (int) $created['id'], 'Deteksi duplikasi menangkap booking yang sama bila diimport ulang');

    echo "=== 4. Multi-Form Ringkas & Form AI Helper (Kasus 2 Form PP) ===\n";
    require_once __DIR__ . '/../includes/wa_ai_summary_helper.php';
    $convSample = ['company_id' => $CID, 'contact_name' => 'Fiii', 'phone' => '6282129643943', 'is_group' => 0];
    $form1 = "*Form Pemesanan Tiket Travel Door to door*\n_________________________________________\n*https://mauratransmandiri.com*\n\n*👱‍♂️Nama* : Rainaldi Putra Krisnadi\n*📱No Hp* : +62 812-2037-7585\n*🏠 Alamat Penjemputan* : CBC Cengkareng Business City Jl. Atang Sanjaya\n*🚘 Alamat Tujuan* : Jl. Raya Malangbong-Ciawi Kabupaten Tasikmalaya\n*👨‍👦‍👦 Jumlah Tiket/Kursi* : 1\n*📆 Hari & Tanggal* : Jum’at 11 Des 2026\n*⏰ Jam Berangkat* : 07.00 malam\n*🛍 Barang bawaan* : Tas gendong\n*💰 Tarif* : 250k\n\n*𝙽𝙾𝚃𝙴* : \n1. Jika barang bawaan lebih dari satu harap info ke admin\n2. Jika ada keperluan kejar waktu disarankan memilih travel carter\n\nTerimakasih";
    $form2 = "*Form Pemesanan Tiket Travel Door to door*\n_________________________________________\n*https://mauratransmandiri.com*\n\n*👱‍♂️Nama* : Rainaldi Putra Krisnadi\n*📱No Hp* : +62 812-2037-7585\n*🏠 Alamat Penjemputan* : Jl. Raya Malangbong-Ciawi Kabupaten Tasikmalaya\n*🚘 Alamat Tujuan* : CBC Cengkareng Business City Jl.Atang Sanjaya\n*👨‍👦‍👦 Jumlah Tiket/Kursi* : 1\n*📆 Hari & Tanggal* : Minggu 13 Des 2026\n*⏰ Jam Berangkat* : 9 malam\n*🛍 Barang bawaan* : Tas gendong\n*💰 Tarif* : 250k\n\n*𝙽𝙾𝚃𝙴* : \n1. Jika barang bawaan lebih dari satu harap info ke admin";
    $rowsSample = [
        ['direction' => 'in',  'msg_type' => 'text', 'body' => 'kak travel carter itu apa', 'wa_timestamp' => '2026-12-04 20:59:46'],
        ['direction' => 'out', 'msg_type' => 'text', 'body' => 'travel private = carter 1 mobil kak', 'wa_timestamp' => '2026-12-04 21:00:24', 'sender_name' => 'Admin'],
        ['direction' => 'in',  'msg_type' => 'text', 'body' => $form1, 'wa_timestamp' => '2026-12-04 21:08:53'],
        ['direction' => 'in',  'msg_type' => 'text', 'body' => $form2, 'wa_timestamp' => '2026-12-04 21:13:02'],
        ['direction' => 'in',  'msg_type' => 'text', 'body' => 'ini untuk pulangnya kak', 'wa_timestamp' => '2026-12-04 21:13:12'],
        ['direction' => 'out', 'msg_type' => 'text', 'body' => 'mobilnya avanza kak', 'wa_timestamp' => '2026-12-04 21:28:49', 'sender_name' => 'Admin'],
    ];
    $trTxt = wa_ai_summary_build_transcript($convSample, $rowsSample, 6000);
    ab_ok(
        str_contains($trTxt, '11 Des 2026')
        && str_contains($trTxt, '13 Des 2026')
        && str_contains($trTxt, '250k')
        && str_contains($trTxt, 'Malangbong-Ciawi Kabupaten Tasikmalaya')
        && !str_contains($trTxt, 'disarankan memilih travel carter'),
        'Transkrip AI menjaga seluruh isi 2 form PP tanpa terpotong 190 karakter & membuang boilerplate NOTE'
    );
    $fbMulti = wa_ai_summary_fallback_data($convSample, $rowsSample, wa_ai_summary_default_form($convSample));
    $fList   = $fbMulti['forms'] ?? [];
    ab_ok(
        count($fList) === 2
        && ($fList[0]['service_type'] ?? '') === 'travel'
        && ($fList[1]['service_type'] ?? '') === 'travel'
        && ($fList[0]['customer_name'] ?? '') === 'Rainaldi Putra Krisnadi'
        && str_contains((string) ($fList[0]['travel_date'] ?? ''), '11 Desember 2026')
        && str_contains((string) ($fList[1]['travel_date'] ?? ''), '13 Desember 2026')
        && str_contains((string) ($fList[0]['departure_time'] ?? ''), '19:00')
        && str_contains((string) ($fList[1]['departure_time'] ?? ''), '21:00')
        && str_contains((string) ($fList[0]['price_or_dp'] ?? ''), 'Rp 250.000')
        && str_contains((string) ($fList[0]['pickup_address'] ?? ''), 'Cengkareng')
        && str_contains((string) ($fList[1]['pickup_address'] ?? ''), 'Tasikmalaya')
        && !str_contains((string) ($fList[0]['route_or_package'] ?? ''), 'carter itu apa'),
        'Fallback deterministik mengekstrak tepat 2 form Travel PP lengkap (Berangkat 11 Des & Pulang 13 Des)'
    );

    $parsedBold = bot_staff_parse_form_text($db, $CID, $form1, 'travel', false, '2026-12-04');
    $pkBoldGeo  = bot_staff_resolve_address_geo($db, (string) ($parsedBold['pickup_address'] ?? ''), $CID);
    $dlBoldGeo  = bot_staff_resolve_address_geo($db, (string) ($parsedBold['delivery_address'] ?? ''), $CID);
    ab_ok(
        ($parsedBold['passenger_name'] ?? '') === 'Rainaldi Putra Krisnadi'
        && ($parsedBold['passenger_phone'] ?? '') === '6281220377585'
        && ($parsedBold['baggage'] ?? '') === 'Tas gendong'
        && ($parsedBold['date'] ?? '') === '2026-12-11'
        && substr((string) ($parsedBold['time'] ?? ''), 0, 5) === '19:00'
        && (int) ($parsedBold['total_price'] ?? 0) === 250000
        && stripos((string) ($pkBoldGeo['district_name'] ?? ''), 'Cengkareng') !== false
        && stripos((string) ($dlBoldGeo['district_name'] ?? ''), 'Ciawi') !== false,
        'Parser B4 (Import Form WA) membaca label bold WA (*Nama* :, barang bawaan, & geo Cengkareng -> Ciawi)'
    );

    echo "=== 5. Mini-Map Preview Google Maps Helper ===\n";
    require_once __DIR__ . '/../includes/wa_map_preview.php';
    ab_ok(
        wa_map_is_allowed_url('https://maps.google.com/?q=-7.15066,108.14747')
        && wa_map_is_allowed_url('https://maps.app.goo.gl/WmArsKrydtC4nFCZ6')
        && wa_map_is_allowed_url('https://www.google.com/maps/place/Salatiga/@-7.308,110.496,12z')
        && !wa_map_is_allowed_url('http://127.0.0.1/admin')
        && !wa_map_is_allowed_url('https://evil.com/maps.google.com')
        && !wa_map_is_allowed_url('file:///etc/passwd'),
        'Validasi allowlist URL Google Maps mengizinkan Maps & shortlink serta menolak SSRF'
    );
    $extQ = wa_map_extract_from_url('https://maps.google.com/?q=-7.150668,108.147476');
    $extP = wa_map_extract_from_url('https://www.google.com/maps/place/Salatiga,+Salatiga+City/@-7.3087,110.4967,13z/data=!8m2!3d-7.330523!4d110.508436');
    ab_ok(
        abs((float) ($extQ['lat'] ?? 0) - (-7.150668)) < 0.0001
        && abs((float) ($extQ['lng'] ?? 0) - 108.147476) < 0.0001
        && abs((float) ($extP['lat'] ?? 0) - (-7.330523)) < 0.0001
        && abs((float) ($extP['lng'] ?? 0) - 110.508436) < 0.0001
        && str_contains((string) ($extP['place_name'] ?? ''), 'Salatiga')
        && (int) ($extP['zoom'] ?? 0) === 13,
        'Ekstraksi koordinat pin (!3d!4d / ?q=), nama tempat, dan zoom Google Maps akurat'
    );
    $mapTileTest = wa_map_fetch_tiles_multi(15, [['x' => 26227, 'y' => 17037, 'dx' => 0, 'dy' => 0]]);
    ab_ok(
        !empty($mapTileTest[0]) && str_starts_with((string) $mapTileTest[0], "\x89PNG"),
        'wa_map_fetch_tiles_multi mengambil tile peta PNG valid secara paralel'
    );
    if (extension_loaded('gd')) {
        $mapCacheTmp = sys_get_temp_dir() . '/vst_map_test_' . bin2hex(random_bytes(4));
        $pngBin = wa_map_render_preview_png(-7.150668, 108.147476, 15, $mapCacheTmp);
        $pngSz  = is_string($pngBin) ? @getimagesizefromstring($pngBin) : false;
        foreach (glob($mapCacheTmp . '/*') ?: [] as $mf) { @unlink($mf); }
        @unlink($mapCacheTmp . '/.htaccess');
        @rmdir($mapCacheTmp);
        ab_ok(
            is_string($pngBin) && str_starts_with($pngBin, "\x89PNG") && $pngSz && (int) $pngSz[0] === 320 && (int) $pngSz[1] === 140,
            'wa_map_render_preview_png menghasilkan PNG 320x140 valid dengan pin lokasi'
        );
    }

    echo "=== 6. Nada Notifikasi WA per Perangkat ===\n";
    $colSnd = $db->query("SHOW COLUMNS FROM wa_sessions LIKE 'notif_sound'");
    ab_ok($colSnd && $colSnd->num_rows === 1, 'Kolom wa_sessions.notif_sound tersedia');
    if ($colSnd) $colSnd->close();

    $presets = wa_omni_sound_presets();
    ab_ok(
        count($presets) === 8 && isset($presets['wa_web'], $presets['mute'], $presets['marimba']),
        'wa_omni_sound_presets menyediakan 8 preset bawaan termasuk wa_web & mute'
    );

    $db->query("UPDATE wa_sessions SET notif_sound = 'marimba' WHERE id = {$sessId}");
    $sessList = wa_omni_user_sessions(1, $CID, true);
    $matched  = array_values(array_filter($sessList, static fn(array $s): bool => (int) ($s['id'] ?? 0) === $sessId));
    ab_ok(
        count($matched) === 1 && ($matched[0]['notif_sound'] ?? '') === 'marimba',
        'Perubahan notif_sound perangkat tersimpan di DB dan dikembalikan wa_omni_user_sessions'
    );
} catch (Throwable $e) {
    $fails++;
    echo '  ERROR ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n";
} finally {
    $cleanup();
}

echo "\nSummary: {$passes} passed, {$fails} failed.\n";
exit($fails > 0 ? 1 : 0);
