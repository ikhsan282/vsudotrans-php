<?php
/**
 * Integration & Unit Check — Omnichannel WhatsApp Web (Fase 1 & Fase 2):
 *  - Skema 6 tabel + RBAC permissions (wa.view, wa.reply, wa.manage)
 *  - Checklist akses user per nomor WA (Pusat, 2 Cabang, Bot Hermes — tanpa toggle)
 *  - HMAC webhook signature verification & timestamp window
 *  - Penggabungan @lid Multi-Device + auto-link passenger
 *  - Chat Grup (@g.us) dengan subject & participant_name
 *  - Pola B Mirror Bot Hermes (bot_hermes / phone_device) + anti-duplikat wamid
 *  - Monotonic ack status & SHA-256 deduplikasi media (+ local fallback cleanup)
 *  - CRM context (E-Tiket & QRIS), SLA Report, dan WS token HMAC
 *
 * Usage: C:\xampp\php\php.exe tests/wa_omnichannel_check.php
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/wa_omni.php';
require_once __DIR__ . '/../includes/booking_service.php';

wa_omni_ensure_schema();
$c = db();

$fails  = 0;
$passes = 0;
function wa_ok(bool $cond, string $msg): void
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

$CID = 992;
$cleanup = static function () use ($c, $CID): void {
    $c->query("DELETE FROM wa_followups WHERE company_id = {$CID}");
    $c->query("DELETE FROM wa_omni_settings WHERE company_id = {$CID}");
    $c->query("DELETE FROM wa_media_blobs WHERE company_id = {$CID}");
    $c->query("DELETE FROM wa_quick_replies WHERE company_id = {$CID}");
    $c->query("DELETE FROM wa_messages WHERE company_id = {$CID}");
    $c->query("DELETE FROM wa_conversations WHERE company_id = {$CID}");
    $c->query("DELETE FROM wa_sessions WHERE company_id = {$CID}");
    $c->query("DELETE FROM user_companies WHERE company_id = {$CID}");
    $c->query("DELETE FROM users WHERE id IN (992001, 992002)");
    $c->query("DELETE FROM booking_passengers WHERE passenger_id = 992000");
    $c->query("DELETE FROM invoices WHERE company_id = {$CID}");
    $c->query("DELETE FROM booking_status_history WHERE company_id = {$CID}");
    $c->query("DELETE FROM booking_cost_lines WHERE company_id = {$CID}");
    $c->query("DELETE FROM travel_ticket_bookings WHERE company_id = {$CID}");
    $c->query("DELETE FROM document_sequences WHERE company_id = {$CID}");
    $c->query("DELETE FROM passengers WHERE company_id = {$CID}");
    $c->query("DELETE FROM branches WHERE company_id = {$CID}");
    $c->query("DELETE FROM companies WHERE id = {$CID}");

    $mediaDir = dirname(__DIR__) . '/storage/wa_media/' . $CID;
    if (is_dir($mediaDir)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($mediaDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            if ($f->isDir()) {
                @rmdir($f->getPathname());
            } else {
                @unlink($f->getPathname());
            }
        }
        @rmdir($mediaDir);
    }
};
$cleanup();

try {
    echo "=== 1. Schema & RBAC Check ===\n";
    foreach (['wa_sessions', 'wa_session_agents', 'wa_conversations', 'wa_messages', 'wa_media_blobs', 'wa_quick_replies'] as $tbl) {
        $r = $c->query("SHOW TABLES LIKE '{$tbl}'");
        wa_ok($r && $r->num_rows === 1, "Tabel {$tbl} tersedia");
    }
    $pCnt = (int) $c->query("SELECT COUNT(*) FROM permissions WHERE name IN ('wa.view','wa.reply','wa.manage')")->fetch_row()[0];
    wa_ok($pCnt === 3, 'Permission wa.view, wa.reply, wa.manage terpasang');

    // Setup company 992, 2 branches, 2 CS users (Staff Pusat & Staff Cabang 1), 1 passenger, 1 booking
    $c->query("INSERT INTO companies (id, group_id, code, name, is_active) VALUES ({$CID}, 1, 'WA992', 'Tenant WA Test', 1)");
    $c->query("INSERT INTO branches (id, company_id, code, name) VALUES (992001, {$CID}, 'BR-A', 'Cabang A'), (992002, {$CID}, 'BR-B', 'Cabang B')");
    $pwHash = password_hash('Test123!', PASSWORD_BCRYPT);
    $c->query("INSERT INTO users (id, username, email, password, full_name, role_id, company_id, is_active) VALUES
        (992001, 'wa_pusat_992', 'wapusat@local', '{$pwHash}', 'CS Pusat 992', 4, {$CID}, 1),
        (992002, 'wa_caba_992', 'wacaba@local', '{$pwHash}', 'CS Cabang A 992', 4, {$CID}, 1)");
    $c->query("INSERT INTO passengers (id, company_id, code, name, phone_number) VALUES (992000, {$CID}, 'PAX-992', 'Budi Penumpang', '6281299988777')");
    $c->query("INSERT INTO travel_ticket_bookings
        (id, company_id, branch_id, document_number, date, time, pickup_point_district_id, delivery_point_district_id, total_price, total_payment, passenger_id, created_user)
        VALUES (992000, {$CID}, 992001, 'TRV-WA-992', '2026-12-20', '08:30:00', 1, 1, 250000, 100000, 992000, 'wa-test')");

    // Create 4 WA sessions (Pusat, Cabang A, Cabang B, Bot Hermes)
    $c->query("INSERT INTO wa_sessions (company_id, branch_id, session_key, label, session_type, phone_number, status, is_active) VALUES
        ({$CID}, NULL,   'test992_pusat',  'Admin Pusat',    'cs_hq',      '628111111111', 'connected', 1),
        ({$CID}, 992001, 'test992_caba',   'Admin Cabang A', 'cs_branch',  '628222222222', 'connected', 1),
        ({$CID}, 992002, 'test992_cabb',   'Admin Cabang B', 'cs_branch',  '628333333333', 'connected', 1),
        ({$CID}, NULL,   'test992_hermes', 'CS Bot Hermes',  'bot_hermes', '628444444444', 'connected', 1)");
    $sids = [];
    $rs = $c->query("SELECT id, session_key FROM wa_sessions WHERE company_id = {$CID}");
    while ($rw = $rs->fetch_assoc()) {
        $sids[$rw['session_key']] = (int) $rw['id'];
    }

    // Checklist akses: CS Cabang A hanya akses caba; CS Pusat akses pusat+caba+cabb (balas) & hermes (pantau)
    $c->query("INSERT INTO wa_session_agents (session_id, user_id, can_reply) VALUES
        ({$sids['test992_caba']},   992002, 1),
        ({$sids['test992_pusat']},  992001, 1),
        ({$sids['test992_caba']},   992001, 1),
        ({$sids['test992_cabb']},   992001, 1),
        ({$sids['test992_hermes']}, 992001, 0)");

    echo "=== 2. Checklist Access Scoping Check ===\n";
    $_SESSION['user_id']     = 992002;
    $_SESSION['role_name']   = 'Staff';
    $_SESSION['company_id']  = $CID;
    $_SESSION['permissions'] = ['wa.view', 'wa.reply'];
    $cabaSess = wa_omni_user_sessions(992002, $CID, true);
    wa_ok(count($cabaSess) === 1 && $cabaSess[0]['session_key'] === 'test992_caba',
        'Admin Cabang A ketat hanya melihat nomor Cabang A');

    $_SESSION['user_id'] = 992001;
    $pusatMap = wa_omni_user_session_map(992001, $CID, true);
    wa_ok(count($pusatMap) === 4
        && (int) $pusatMap[$sids['test992_caba']]['access_can_reply'] === 1
        && (int) $pusatMap[$sids['test992_hermes']]['access_can_reply'] === 0,
        'Admin Pusat melihat 4 nomor: bisa balas Cabang A & pantau saja Bot Hermes');

    $threwReadonly = false;
    try {
        wa_omni_assert_session_access($sids['test992_hermes'], true);
    } catch (RuntimeException $ex) {
        $threwReadonly = str_contains($ex->getMessage(), 'Pantau Saja');
    }
    wa_ok($threwReadonly, 'wa_omni_assert_session_access menolak balas bila can_reply=0');

    echo "=== 3. Webhook HMAC + @lid Merge + Group + Pola B Check ===\n";
    $sampleBody = '{"event":"ping"}';
    $nowTs = (string) time();
    $goodSig = wa_omni_sign($sampleBody, $nowTs);
    wa_ok(wa_omni_verify_sig(['X-Wa-Timestamp' => $nowTs, 'X-Wa-Signature' => $goodSig], $sampleBody), 'HMAC signature valid diterima');
    wa_ok(!wa_omni_verify_sig(['X-Wa-Timestamp' => $nowTs, 'X-Wa-Signature' => 'deadbeef'], $sampleBody), 'HMAC signature palsu ditolak');
    wa_ok(!wa_omni_verify_sig(['X-Wa-Timestamp' => (string) (time() - 600), 'X-Wa-Signature' => $goodSig], $sampleBody), 'HMAC timestamp kedaluwarsa ditolak');

    // @lid inbound 1 -> lalu phone JID inbound 2 harus menyatu
    $t1 = time() - 600; // 10 menit lalu -> juga sekaligus menguji SLA > 5 menit
    $resLid1 = wa_omni_ingest_webhook([
        'event'          => 'message',
        'session_key'    => 'test992_caba',
        'wa_message_id'  => 'WAMID_LID_1',
        'remote_jid'     => '9988776655@lid',
        'remote_jid_alt' => '6281299988777@s.whatsapp.net',
        'from_me'        => false,
        'push_name'      => 'Budi WA',
        'msg_type'       => 'text',
        'body'           => 'Halo min, besok travel ke Bandung masih ada kursi?',
        'timestamp'      => $t1,
    ]);
    $resLid2 = wa_omni_ingest_webhook([
        'event'         => 'message',
        'session_key'   => 'test992_caba',
        'wa_message_id' => 'WAMID_LID_2',
        'remote_jid'    => '6281299988777@s.whatsapp.net',
        'from_me'       => false,
        'push_name'     => 'Budi WA',
        'msg_type'      => 'text',
        'body'          => 'Untuk 2 orang ya',
        'timestamp'     => $t1 + 30,
    ]);
    $cntConv = (int) $c->query("SELECT COUNT(*) FROM wa_conversations WHERE session_id = {$sids['test992_caba']} AND is_group = 0")->fetch_row()[0];
    $convRow = $c->query("SELECT * FROM wa_conversations WHERE session_id = {$sids['test992_caba']} AND is_group = 0 LIMIT 1")->fetch_assoc();
    wa_ok(!empty($resLid1['ok']) && !empty($resLid2['ok']) && $cntConv === 1 && (int) ($convRow['passenger_id'] ?? 0) === 992000,
        '@lid dan @s.whatsapp.net tergabung ke 1 conversation & auto-link passenger #992000');

    // Dedup check on same wamid
    $resDup = wa_omni_ingest_webhook([
        'event'         => 'message',
        'session_key'   => 'test992_caba',
        'wa_message_id' => 'WAMID_LID_2',
        'remote_jid'    => '6281299988777@s.whatsapp.net',
        'from_me'       => false,
        'msg_type'      => 'text',
        'body'          => 'duplikat',
        'timestamp'     => $t1 + 30,
    ]);
    wa_ok(!empty($resDup['dedup']), 'Pesan dengan wa_message_id yang sama otomatis dideduplikasi');

    // Group chat (@g.us)
    $resGrp = wa_omni_ingest_webhook([
        'event'            => 'message',
        'session_key'      => 'test992_pusat',
        'wa_message_id'    => 'WAMID_GRP_1',
        'remote_jid'       => '120363992000111@g.us',
        'from_me'          => false,
        'group_subject'    => 'Koordinasi Sopir Bandara',
        'participant_jid'  => '62813999000@s.whatsapp.net',
        'participant_name' => 'Pak Hendra',
        'msg_type'         => 'text',
        'body'             => 'Unit D 1234 AB siap berangkat',
        'timestamp'        => $t1 + 60,
    ]);
    $grpConv = $c->query("SELECT * FROM wa_conversations WHERE session_id = {$sids['test992_pusat']} AND is_group = 1 LIMIT 1")->fetch_assoc();
    $grpMsg  = $c->query("SELECT * FROM wa_messages WHERE wa_message_id = 'WAMID_GRP_1' LIMIT 1")->fetch_assoc();
    wa_ok(!empty($resGrp['ok']) && $grpConv && $grpConv['contact_name'] === 'Koordinasi Sopir Bandara' && $grpConv['passenger_id'] === null && $grpMsg['participant_name'] === 'Pak Hendra',
        'Chat Grup (@g.us) menyimpan nama grup, nama pengirim peserta, tanpa salah link passenger');

    // Pola B fromMe on Hermes vs phone_device on Cabang A
    wa_omni_ingest_webhook([
        'event'         => 'message',
        'session_key'   => 'test992_hermes',
        'wa_message_id' => 'WAMID_HERMES_IN',
        'remote_jid'    => '628551234567@s.whatsapp.net',
        'from_me'       => false,
        'push_name'     => 'Tanya Bot',
        'msg_type'      => 'text',
        'body'          => 'Jadwal jam berapa?',
        'timestamp'     => $t1,
    ]);
    wa_omni_ingest_webhook([
        'event'         => 'message',
        'session_key'   => 'test992_hermes',
        'wa_message_id' => 'WAMID_HERMES_OUT',
        'remote_jid'    => '628551234567@s.whatsapp.net',
        'from_me'       => true,
        'msg_type'      => 'text',
        'body'          => 'Halo, jadwal berangkat jam 08.00 & 14.00 WIB.',
        'timestamp'     => $t1 + 5,
    ]);
    $hmOut = $c->query("SELECT sender_type, first_response_sec FROM wa_messages WHERE wa_message_id = 'WAMID_HERMES_OUT' LIMIT 1")->fetch_assoc();
    wa_ok($hmOut && $hmOut['sender_type'] === 'bot_hermes' && (int) $hmOut['first_response_sec'] === 5,
        'Pola B Mirror pada session bot_hermes tercatat sender_type=bot_hermes & first_response_sec=5');

    wa_omni_ingest_webhook([
        'event'         => 'message',
        'session_key'   => 'test992_caba',
        'wa_message_id' => 'WAMID_HP_OUT',
        'remote_jid'    => '6281299988777@s.whatsapp.net',
        'from_me'       => true,
        'msg_type'      => 'text',
        'body'          => 'Masih ada Kak, langsung dibantu CS.',
        'timestamp'     => $t1 + 400, // 400s (> 5 menit) setelah pesan 1
    ]);
    $hpOut = $c->query("SELECT sender_type FROM wa_messages WHERE wa_message_id = 'WAMID_HP_OUT' LIMIT 1")->fetch_assoc();
    wa_ok($hpOut && $hpOut['sender_type'] === 'phone_device',
        'Balasan langsung dari HP cabang tercatat sender_type=phone_device');

    // Ack monotonic
    wa_omni_ingest_webhook(['event' => 'ack', 'session_key' => 'test992_caba', 'wa_message_id' => 'WAMID_HP_OUT', 'ack_status' => 'read']);
    wa_omni_ingest_webhook(['event' => 'ack', 'session_key' => 'test992_caba', 'wa_message_id' => 'WAMID_HP_OUT', 'ack_status' => 'sent']);
    $ackAfter = $c->query("SELECT ack_status FROM wa_messages WHERE wa_message_id = 'WAMID_HP_OUT' LIMIT 1")->fetch_column();
    wa_ok($ackAfter === 'read', 'Ack status bergerak monotonic (read tidak mundur ke sent)');

    echo "=== 4. Media SHA-256 Deduplication + Security MIME Check ===\n";
    $pngBin = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==');
    $m1 = wa_omni_store_media($CID, $pngBin, 'image/png', 'bukti1.png');
    $m2 = wa_omni_store_media($CID, $pngBin, 'image/png', 'bukti2.png');
    $blobCnt = (int) $c->query("SELECT COUNT(*) FROM wa_media_blobs WHERE company_id = {$CID}")->fetch_row()[0];
    $mHtml   = wa_omni_store_media($CID, '<html><script>alert(1)</script></html>', 'text/html', 'evil.html');
    wa_ok($m1 !== null && $m2 !== null && $m1['path'] === $m2['path'] && $blobCnt === 1,
        'Deduplikasi media SHA-256 menyimpan 1 file fisik & 1 baris wa_media_blobs');
    wa_ok($mHtml === null, 'Upload MIME berbahaya (text/html) ditolak');

    echo "=== 5. CRM Context, SLA Report & WS Token ===\n";
    $crm = wa_omni_crm_context((int) $convRow['id'], $CID);
    wa_ok($crm['passenger'] && (int) $crm['passenger']['id'] === 992000 && count($crm['bookings']) === 1
        && str_contains($crm['bookings'][0]['tpl_ticket'], 'TRV-WA-992')
        && str_contains((string) ($crm['bookings'][0]['qris_url'] ?? ''), 'gateway_pay.php')
        && !str_contains((string) $crm['bookings'][0]['tpl_bill'], 'gateway_pay.php')
        && !str_contains((string) $crm['bookings'][0]['tpl_bill'], APP_URL),
        'CRM context menampilkan penumpang #992000, booking TRV-WA-992, tanpa menempelkan link APP_URL ke pesan WA');

    $sla = wa_omni_sla_report($CID, date('Y-m-d', time() - 86400), date('Y-m-d', time() + 86400), array_values($sids));
    wa_ok((int) ($sla['summary']['msg_in'] ?? 0) === 4 && (int) ($sla['summary']['msg_bot'] ?? 0) === 1 && (int) ($sla['summary']['msg_phone'] ?? 0) === 1,
        'SLA report menghitung msg_in=4, bot_hermes=1, phone_device=1 secara akurat');

    $wsTok = wa_omni_ws_token(992001, $CID, ['test992_pusat', 'test992_caba']);
    $parts = explode('.', $wsTok['token']);
    wa_ok(count($parts) === 2 && hash_equals(hash_hmac('sha256', $parts[0], wa_omni_secret()), $parts[1]),
        'wa_omni_ws_token menghasilkan token HMAC-SHA256 valid');

    echo "=== 6. Paket 4 Alert Koneksi, Tags & PDF E-Tiket Check ===\n";
    wa_omni_settings_save($CID, [
        'owner_alert_phone'        => '081234567890',
        'alert_disconnect_enabled' => 1,
    ], 'wa-test');
    $cfgLoaded = wa_omni_settings_get($CID);
    wa_ok($cfgLoaded['owner_alert_phone'] === '6281234567890'
        && (int) $cfgLoaded['alert_disconnect_enabled'] === 1,
        'wa_omni_settings menyimpan & menormalisasi nomor alert Owner 628...');

    $c->query("UPDATE wa_conversations SET tags = 'Hot Lead,VIP' WHERE id = " . (int) $convRow['id']);
    $tagFound = (int) $c->query("SELECT COUNT(*) FROM wa_conversations WHERE id = " . (int) $convRow['id'] . " AND FIND_IN_SET('VIP', tags) > 0")->fetch_row()[0];
    wa_ok($tagFound === 1, 'Tag percakapan (Hot Lead,VIP) tersimpan & dapat difilter');

    $pdfRes = wa_omni_build_ticket_pdf('travel', 992000, $CID);
    wa_ok(!empty($pdfRes['ok']) && str_starts_with((string) ($pdfRes['pdf_binary'] ?? ''), '%PDF-'),
        'wa_omni_build_ticket_pdf menghasilkan PDF E-Tiket valid (' . strlen((string) ($pdfRes['pdf_binary'] ?? '')) . ' bytes)');

    echo "=== 7. Regression Audit Checks (Timezone, SLA Filter, Safe @lid Merge) ===\n";
    $dbNow = (string) $c->query('SELECT NOW()')->fetch_row()[0];
    wa_ok(abs(time() - strtotime($dbNow)) <= 5, 'MySQL session timezone selaras dengan PHP Asia/Jakarta (+07:00)');

    $slaFiltered = wa_omni_sla_report($CID, date('Y-m-d', time() - 86400), date('Y-m-d', time() + 86400), [$sids['test992_caba']]);
    wa_ok(count($slaFiltered['sessions']) === 1 && (int) $slaFiltered['sessions'][0]['id'] === $sids['test992_caba'],
        'wa_omni_sla_report() menyaring tabel sessions sesuai $sessionIds');

    $slaEmpty = wa_omni_sla_report($CID, '2020-01-01', '2020-01-02', [$sids['test992_caba']]);
    wa_ok(array_key_exists('sla_pct', $slaEmpty['summary']) && $slaEmpty['summary']['sla_pct'] === null,
        'wa_omni_sla_report() mengembalikan sla_pct=null saat 0 balasan (bukan 100%)');

    // Simulasi dua baris (@s.whatsapp.net sudah ada + @lid terpisah dengan nomor sama) agar tidak crash Duplicate entry
    $c->query("INSERT INTO wa_conversations (company_id, session_id, remote_jid, is_group, phone, contact_name, status)
        VALUES ({$CID}, {$sids['test992_cabb']}, '628771234567@s.whatsapp.net', 0, '628771234567', 'Existing Canonical', 'open'),
               ({$CID}, {$sids['test992_cabb']}, '888999000111@lid', 0, '', '888999000111@lid', 'open')");
    $safeMergeRes = wa_omni_ingest_webhook([
        'event'          => 'message',
        'session_key'    => 'test992_cabb',
        'wa_message_id'  => 'WAMID_SAFE_MERGE',
        'remote_jid'     => '888999000111@lid',
        'remote_jid_alt' => '628771234567@s.whatsapp.net',
        'from_me'        => false,
        'push_name'      => 'Safe Merge',
        'msg_type'       => 'text',
        'body'           => 'Halo tes merge aman',
        'timestamp'      => time(),
    ]);
    wa_ok(!empty($safeMergeRes['ok']), 'Penggabungan @lid saat canonical @s.whatsapp.net sudah ada tidak memicu Duplicate entry');

    $gwSrc = (string) file_get_contents(__DIR__ . '/../wa-gateway/server.js');
    wa_ok(str_contains($gwSrc, 'makeCacheableSignalKeyStore')
        && str_contains($gwSrc, 'rememberMessage')
        && str_contains($gwSrc, 'lookupMessage')
        && str_contains($gwSrc, '_sent_cache.json')
        && !str_contains($gwSrc, 'getMessage: async () => undefined'),
        'wa-gateway/server.js memakai makeCacheableSignalKeyStore, store _sent_cache.json, dan getMessage nyata');

    $omniSrc = (string) file_get_contents(__DIR__ . '/../includes/wa_omni.php');
    wa_ok(str_contains($omniSrc, "str_ends_with(\$lidJid, '@lid')")
        && str_contains($omniSrc, "'fallback_to'"),
        'includes/wa_omni.php memprioritaskan @lid untuk 1-on-1 dengan fallback_to canonical JID');

    echo "=== 8. Official E-Tiket PDF, Twibbon QRIS & Neat Templates Check ===\n";
    require_once __DIR__ . '/../includes/ticket_render.php';
    require_once __DIR__ . '/../includes/qris_twibbon.php';
    $ctxOfficial = ticket_fetch_by_id('travel', 992000, $CID);
    $htmlOfficial = $ctxOfficial ? ticket_render_official_pdf_html($ctxOfficial) : '';
    wa_ok($ctxOfficial !== null
        && str_contains($htmlOfficial, 'E-TIKET')
        && str_contains($htmlOfficial, 'Detail Pemesanan')
        && str_contains($htmlOfficial, 'Detail Penumpang')
        && str_contains($htmlOfficial, 'Alamat / Titik Penjemputan')
        && str_contains($htmlOfficial, 'Syarat &amp; Ketentuan Perjalanan')
        && str_contains($htmlOfficial, 'Cek keaslian melalui'),
        'ticket_render_official_pdf_html menghasilkan struktur resmi identik tiket.php');

    $tag26 = '0015ID.CO.GOPAY.WWW' . '0118936009140000123456' . '0215ID1020304050607';
    $sampleQris = qris_build_tlv([
        ['00', '01'],
        ['01', '12'],
        ['26', $tag26],
        ['52', '4112'],
        ['53', '360'],
        ['54', '150321'],
        ['58', 'ID'],
        ['59', 'MAURA TRAVEL'],
        ['60', 'JAKARTA'],
    ]);
    $twSvg = qris_render_twibbon_svg([
        'qris_string'     => $sampleQris,
        'company_name'    => 'Maura Trans Mandiri',
        'document_number' => 'TRV-WA-992',
        'passenger_name'  => 'Budi WA',
        'total_amount'    => 150321,
        'unique_code'     => 321,
        'expired_label'   => '29 Nov 2026, 21:00 WIB',
        'channel_name'    => 'QRIS Dinamis',
    ]);
    wa_ok(str_contains($twSvg, '<svg')
        && str_contains($twSvg, 'MAURA TRAVEL')
        && str_contains($twSvg, 'NMID: ID1020304050607')
        && str_contains($twSvg, 'Rp 150.321')
        && str_contains($twSvg, 'fill="#000000"'),
        'qris_render_twibbon_svg merender SVG Twibbon QRIS lengkap dengan NMID & QR path');

    if (extension_loaded('gd')) {
        $twPng = qris_render_twibbon_png([
            'qris_string'     => $sampleQris,
            'company_name'    => 'Maura Trans Mandiri',
            'document_number' => 'TRV-WA-992',
            'passenger_name'  => 'Budi WA',
            'total_amount'    => 150321,
            'unique_code'     => 321,
            'expired_label'   => '29 Nov 2026, 21:00 WIB',
            'channel_name'    => 'QRIS Dinamis',
        ]);
        $sz = $twPng ? @getimagesizefromstring($twPng) : false;
        wa_ok($twPng !== null && str_starts_with($twPng, "\x89PNG") && $sz && (int) $sz[0] === 900 && (int) $sz[1] === 1240,
            'qris_render_twibbon_png menghasilkan PNG 900x1240 valid');
    }

    wa_ok(str_contains((string) $crm['bookings'][0]['tpl_bill'], '*TAGIHAN PEMBAYARAN*')
        && str_contains((string) $crm['bookings'][0]['tpl_driver'], '*INFO PENJEMPUTAN & DRIVER*')
        && str_contains((string) $crm['bookings'][0]['tpl_driver'], '*Detail Armada & Driver*'),
        'Template CRM Tagihan QRIS & Info Sopir terformat rapi');

    $inboxSrc = (string) file_get_contents(__DIR__ . '/../pages/wa/inbox.php');
    wa_ok(!str_contains($inboxSrc, '>E-Tiket</button>')
        && str_contains($inboxSrc, 'wa-send-qris')
        && str_contains($inboxSrc, 'send_booking_qris'),
        'pages/wa/inbox.php menghapus tombol E-Tiket teks dan memasang tombol Kirim QRIS');

    wa_ok(!str_contains((string) ($pdfRes['caption'] ?? ''), APP_URL)
        && !str_contains($omniSrc, 'Atau buka halaman pembayaran:'),
        'Caption E-Tiket PDF (tanpa website PT) & caption QRIS bebas dari link APP_URL');

    $qrisRouteTravel = wa_omni_qris_route_label([
        'city_from' => 'Kota Tangerang',
        'city_to'   => 'Kabupaten Indramayu',
        'dist_from' => 'Benda',
        'dist_to'   => 'Indramayu',
    ]);
    $qrisRouteTour = wa_omni_qris_route_label([
        'city_from' => '',
        'city_to'   => '',
        'dist_from' => 'Stasiun Gambir',
        'dist_to'   => 'Dieng Plateau',
    ]);
    wa_ok($qrisRouteTravel === 'Kota Tangerang -> Kabupaten Indramayu'
        && $qrisRouteTour === 'Stasiun Gambir -> Dieng Plateau',
        'Rute caption Kirim QRIS memprioritaskan nama kota dan fallback untuk Tour');

    echo "=== 9. Reply Own Message & Click-to-Jump Quote Check ===\n";
    // Buat pesan outbound dengan wa_message_id lalu simulasi reply dari HP/self tanpa quoted_body eksplisit
    $c->query("INSERT INTO wa_messages (company_id, session_id, conversation_id, wa_message_id, direction, sender_type, sender_name, msg_type, body, ack_status, wa_timestamp)
        VALUES ({$CID}, {$sids['test992_caba']}, " . (int) $convRow['id'] . ", 'WAMID_SELF_OWN_1', 'out', 'agent', 'CS Cabang A', 'text', 'Harga tiket Rp 250.000 ya Kak', 'sent', NOW())");
    $resSelfReply = wa_omni_ingest_webhook([
        'event'            => 'message',
        'session_key'      => 'test992_caba',
        'wa_message_id'    => 'WAMID_SELF_REPLY_1',
        'remote_jid'       => '6281299988777@s.whatsapp.net',
        'from_me'          => true,
        'msg_type'         => 'text',
        'body'             => 'Tipe armada Hiace Premio Kak',
        'quoted_wa_msg_id' => 'WAMID_SELF_OWN_1',
        'quoted_body'      => '',
        'timestamp'        => time(),
    ]);
    $rowSelfReply = $c->query("SELECT quoted_wa_msg_id, quoted_body FROM wa_messages WHERE wa_message_id = 'WAMID_SELF_REPLY_1' LIMIT 1")->fetch_assoc();
    wa_ok(!empty($resSelfReply['ok'])
        && ($rowSelfReply['quoted_wa_msg_id'] ?? '') === 'WAMID_SELF_OWN_1'
        && str_contains((string) ($rowSelfReply['quoted_body'] ?? ''), 'Harga tiket Rp 250.000'),
        'Webhook reply dengan quoted_body kosong otomatis mengisi quoted_body dari pesan outbound asli');

    $pollSrc = (string) file_get_contents(__DIR__ . '/../api/wa/poll.php');
    wa_ok(str_contains($pollSrc, 'SELECT id, wa_message_id, ack_status, error_msg')
        && str_contains($pollSrc, "'wa_message_id'"),
        'api/wa/poll.php mengembalikan wa_message_id di ack_updates agar bubble pending segera punya tombol Reply');

    wa_ok(str_contains($inboxSrc, 'wa-quote-jump')
        && str_contains($inboxSrc, 'data-jump-wamid')
        && str_contains($inboxSrc, 'data-wamid')
        && str_contains($inboxSrc, 'wa-reply-slot')
        && str_contains($inboxSrc, 'wa-jump-highlight')
        && str_contains($inboxSrc, 'hydrateBubbleWamid'),
        'pages/wa/inbox.php mendukung hydrate tombol Reply & klik-untuk-menuju pesan yang dibalas');

    wa_ok(str_contains($gwSrc, 'quoted_body: quotedBody')
        && str_contains($gwSrc, 'isUsableQuotedMessage')
        && str_contains($gwSrc, 'normalizeJidUser'),
        'wa-gateway/server.js mendukung fallback quoted_body & @lid self-reply userJid normalization');

    // Regression: membalas pesan sendiri yang panjang (> 240 karakter, mis. E-Tiket / QRIS / Info Sopir)
    $longBody = str_repeat('Informasi tiket & rute penjemputan Maura Trans Mandiri. ', 10); // > 500 chars
    $c->query("INSERT INTO wa_messages (company_id, session_id, conversation_id, wa_message_id, direction, sender_type, sender_name, msg_type, body, ack_status, wa_timestamp)
        VALUES ({$CID}, {$sids['test992_caba']}, " . (int) $convRow['id'] . ", 'WAMID_SELF_LONG_1', 'out', 'agent', 'CS Cabang A', 'document', '" . $c->real_escape_string($longBody) . "', 'read', NOW())");
    $longReplyRes = wa_omni_send_message((int) $convRow['id'], 992002, 'Catatan tindak lanjut pesan panjang', [
        'is_note'          => true,
        'quoted_wa_msg_id' => 'WAMID_SELF_LONG_1',
    ]);
    $longReplyRow = !empty($longReplyRes['message_id'])
        ? $c->query('SELECT quoted_wa_msg_id, quoted_body FROM wa_messages WHERE id = ' . (int) $longReplyRes['message_id'])->fetch_assoc()
        : null;
    wa_ok(!empty($longReplyRes['ok'])
        && $longReplyRow !== null
        && ($longReplyRow['quoted_wa_msg_id'] ?? '') === 'WAMID_SELF_LONG_1'
        && ($longReplyRow['quoted_body'] ?? '') !== ''
        && mb_strlen((string) $longReplyRow['quoted_body'], 'UTF-8') <= 240,
        'Membalas pesan panjang (> 240 karakter) memotong quoted_body <= 240 karakter tanpa error SQL');

    echo "=== 10. History Sync & Chronological Cursor Pagination Check ===\n";
    // Refresh schema index check outside session guard
    $ixCheck = $c->query("SHOW INDEX FROM `wa_messages` WHERE Key_name = 'ix_wam_conv_ts'");
    wa_ok($ixCheck && $ixCheck->num_rows > 0, 'Indeks kronologis ix_wam_conv_ts tersedia pada tabel wa_messages');
    if ($ixCheck) {
        $ixCheck->close();
    }

    $cidExisting = (int) $convRow['id'];
    $beforeSnap = $c->query("SELECT unread_count, last_message_preview FROM wa_conversations WHERE id = {$cidExisting}")->fetch_assoc();
    $oldTs = time() - 7 * 86400;
    $histRes = wa_omni_ingest_webhook([
        'event'       => 'history_batch',
        'session_key' => 'test992_caba',
        'items'       => [
            [
                'wa_message_id' => 'WAMID_HIST_OLD_1',
                'remote_jid'    => '6281299988777@s.whatsapp.net',
                'from_me'       => false,
                'push_name'     => 'Budi WA',
                'msg_type'      => 'text',
                'body'          => 'Pesan minggu lalu sebelum scan QR',
                'timestamp'     => $oldTs,
            ],
            [
                'wa_message_id' => 'WAMID_HIST_OLD_2',
                'remote_jid'    => '6281299988777@s.whatsapp.net',
                'from_me'       => true,
                'msg_type'      => 'text',
                'body'          => 'Balasan minggu lalu via HP',
                'timestamp'     => $oldTs + 120,
            ],
            [
                'wa_message_id' => 'WAMID_HIST_LEGACY_1',
                'remote_jid'    => '6281999000111@s.whatsapp.net',
                'from_me'       => false,
                'contact_name'  => 'Kontak Lama',
                'msg_type'      => 'image',
                'body'          => 'Foto lama tanpa download media',
                'timestamp'     => time() - 5 * 86400,
            ],
        ],
    ]);
    $afterSnap = $c->query("SELECT unread_count, last_message_preview FROM wa_conversations WHERE id = {$cidExisting}")->fetch_assoc();
    $histRow1 = $c->query("SELECT first_response_sec, wa_timestamp FROM wa_messages WHERE wa_message_id = 'WAMID_HIST_OLD_2' LIMIT 1")->fetch_assoc();
    wa_ok(!empty($histRes['ok']) && (int) ($histRes['inserted'] ?? 0) === 3,
        'history_batch mengimpor 3 pesan riwayat lama ke database');
    wa_ok((int) ($afterSnap['unread_count'] ?? -1) === (int) ($beforeSnap['unread_count'] ?? -2)
        && (string) ($afterSnap['last_message_preview'] ?? '') === (string) ($beforeSnap['last_message_preview'] ?? '')
        && $histRow1 !== null && $histRow1['first_response_sec'] === null,
        'history_batch pesan lama tidak menimpa preview terbaru, tidak menambah unread, dan first_response_sec=NULL');

    // Kirim ulang batch yang sama -> harus dedup penuh
    $histDup = wa_omni_ingest_webhook([
        'event'       => 'history_batch',
        'session_key' => 'test992_caba',
        'items'       => [
            [
                'wa_message_id' => 'WAMID_HIST_OLD_1',
                'remote_jid'    => '6281299988777@s.whatsapp.net',
                'from_me'       => false,
                'msg_type'      => 'text',
                'body'          => 'Duplikat',
                'timestamp'     => $oldTs,
            ],
        ],
    ]);
    wa_ok(!empty($histDup['ok']) && (int) ($histDup['inserted'] ?? -1) === 0 && (int) ($histDup['skipped'] ?? 0) === 1,
        'history_batch melakukan deduplikasi bersih saat batch dikirim ulang');

    // Percakapan lama (>24 jam) dibuat status=resolved & unread=0 agar tidak memicu SLA overdue palsu
    $legacyConv = $c->query("SELECT status, unread_count, contact_name FROM wa_conversations WHERE session_id = {$sids['test992_caba']} AND phone = '6281999000111' LIMIT 1")->fetch_assoc();
    wa_ok($legacyConv !== null && ($legacyConv['status'] ?? '') === 'resolved' && (int) ($legacyConv['unread_count'] ?? -1) === 0,
        'Percakapan baru dari history > 24 jam diset status=resolved & unread=0 (bebas SLA palsu)');

    // Urutan kronologis & cursor pagination (wa_timestamp, id) meski pesan lama punya id lebih besar
    $chronoRows = $c->query("SELECT wa_message_id, wa_timestamp FROM wa_messages WHERE conversation_id = {$cidExisting} ORDER BY wa_timestamp ASC, id ASC")->fetch_all(MYSQLI_ASSOC);
    $firstCh = $chronoRows[0]['wa_message_id'] ?? '';
    $lastCh  = $chronoRows[count($chronoRows) - 1]['wa_message_id'] ?? '';
    wa_ok($firstCh === 'WAMID_HIST_OLD_1' && $lastCh !== 'WAMID_HIST_OLD_1' && $lastCh !== 'WAMID_HIST_OLD_2',
        'Urutan wa_timestamp ASC menempatkan pesan history ber-ID besar di paling awal kronologis');

    $cursorRef = $c->query("SELECT id, wa_timestamp FROM wa_messages WHERE wa_message_id = 'WAMID_HIST_OLD_2' LIMIT 1")->fetch_assoc();
    $curPrev = [];
    if ($cursorRef) {
        $stCurT = $c->prepare('SELECT wa_message_id FROM wa_messages WHERE conversation_id = ? AND (wa_timestamp < ? OR (wa_timestamp = ? AND id < ?)) ORDER BY wa_timestamp DESC, id DESC LIMIT 5');
        $curTsParam = (string) $cursorRef['wa_timestamp'];
        $curIdParam = (int) $cursorRef['id'];
        $stCurT->bind_param('issi', $cidExisting, $curTsParam, $curTsParam, $curIdParam);
        $stCurT->execute();
        $curPrev = $stCurT->get_result()->fetch_all(MYSQLI_ASSOC);
        $stCurT->close();
    }
    wa_ok(count($curPrev) === 1 && ($curPrev[0]['wa_message_id'] ?? '') === 'WAMID_HIST_OLD_1',
        'Cursor pagination (wa_timestamp, id) menarik WAMID_HIST_OLD_1 sebelum WAMID_HIST_OLD_2');

    wa_ok(str_contains($gwSrc, 'syncFullHistory: SYNC_FULL_HISTORY')
        && str_contains($gwSrc, "sock.ev.on('messaging-history.set'")
        && str_contains($gwSrc, "event: 'history_batch'"),
        'wa-gateway/server.js mendukung syncFullHistory & event messaging-history.set -> history_batch');

    echo "=== 11. Delete Message (Local & Revoke) Check ===\n";
    $delConvRes = wa_omni_ingest_webhook([
        'event'         => 'message',
        'session_key'   => 'test992_caba',
        'wa_message_id' => 'WAMID_DEL_IN_1',
        'remote_jid'    => '6281555666777@s.whatsapp.net',
        'from_me'       => false,
        'push_name'     => 'Tester Hapus',
        'msg_type'      => 'text',
        'body'          => 'Pesan pertama sebelum dihapus',
        'timestamp'     => time() - 30,
    ]);
    $delConvId = (int) ($delConvRes['conversation_id'] ?? 0);
    $delInMid  = (int) ($delConvRes['message_id'] ?? 0);
    $delOutRes = wa_omni_ingest_webhook([
        'event'         => 'message',
        'session_key'   => 'test992_caba',
        'wa_message_id' => 'WAMID_DEL_OUT_2',
        'remote_jid'    => '6281555666777@s.whatsapp.net',
        'from_me'       => true,
        'msg_type'      => 'text',
        'body'          => 'Pesan kedua akan di-revoke',
        'timestamp'     => time() - 10,
    ]);
    $delOutMid = (int) ($delOutRes['message_id'] ?? 0);

    // Simulasi event revoke dari WhatsApp -> soft-delete & update preview
    $revHook = wa_omni_ingest_webhook([
        'event'         => 'revoke',
        'session_key'   => 'test992_caba',
        'wa_message_id' => 'WAMID_DEL_OUT_2',
        'remote_jid'    => '6281555666777@s.whatsapp.net',
    ]);
    $revRow = $c->query("SELECT msg_type, body FROM wa_messages WHERE id = {$delOutMid} LIMIT 1")->fetch_assoc();
    $revConv = $c->query("SELECT last_message_preview FROM wa_conversations WHERE id = {$delConvId} LIMIT 1")->fetch_assoc();
    wa_ok(!empty($revHook['ok']) && ($revRow['msg_type'] ?? '') === 'deleted' && ($revRow['body'] ?? 'x') === ''
        && ($revConv['last_message_preview'] ?? '') === 'Pesan ini telah dihapus',
        'Webhook revoke mengubah pesan menjadi deleted & memperbarui preview percakapan');

    // Hapus lokal pesan kedua -> preview kembali ke pesan pertama
    $delLocalRes = wa_omni_delete_message($delConvId, $delOutMid, 992002, 'local');
    $stillThere  = $c->query("SELECT id FROM wa_messages WHERE id = {$delOutMid} LIMIT 1")->num_rows;
    $afterDelConv = $c->query("SELECT last_message_preview FROM wa_conversations WHERE id = {$delConvId} LIMIT 1")->fetch_assoc();
    wa_ok(!empty($delLocalRes['ok']) && $stillThere === 0
        && ($afterDelConv['last_message_preview'] ?? '') === 'Pesan pertama sebelum dihapus',
        'wa_omni_delete_message(local) menghapus pesan & menghitung ulang preview dari pesan sebelumnya');

    // Guard: pesan masuk & note internal ditolak untuk scope for_everyone
    $noteRes = wa_omni_send_message($delConvId, 992002, 'Catatan internal test hapus', ['is_note' => true]);
    $noteMid = (int) ($noteRes['message_id'] ?? 0);
    $denyIn  = wa_omni_delete_message($delConvId, $delInMid, 992002, 'for_everyone');
    $denyNt  = wa_omni_delete_message($delConvId, $noteMid, 992002, 'for_everyone');
    wa_ok(empty($denyIn['ok']) && empty($denyNt['ok']),
        'wa_omni_delete_message(for_everyone) menolak pesan masuk & catatan internal');

    $actSrc   = (string) file_get_contents(__DIR__ . '/../api/wa/action.php');
    $pollSrc2 = (string) file_get_contents(__DIR__ . '/../api/wa/poll.php');
    $inbSrc2  = (string) file_get_contents(__DIR__ . '/../pages/wa/inbox.php');
    $gwSrc2   = (string) file_get_contents(__DIR__ . '/../wa-gateway/server.js');
    wa_ok(str_contains($actSrc, "action === 'delete_message'")
        && str_contains($pollSrc2, "'revoked_ids'")
        && str_contains($inbSrc2, 'waDeleteModal')
        && str_contains($inbSrc2, 'markBubbleRevoked')
        && str_contains($gwSrc2, "app.post('/delete'")
        && str_contains($gwSrc2, "event: 'revoke'"),
        'Endpoint action.php, poll.php, inbox.php & wa-gateway/server.js mendukung hapus pesan lokal & revoke WA');
} finally {
    $cleanup();
}

echo "\nTotal: {$passes} pass, {$fails} fail\n";
exit($fails > 0 ? 1 : 0);
