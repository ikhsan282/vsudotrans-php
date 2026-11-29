<?php
/**
 * Pengingat Jadwal Penumpang H-1 Otomatis (Cron harian pukul 18:00 WIB):
 * - Mengirim pesan WA pengingat ke penumpang yang jadwal berangkatnya BESOK (date/start_date = tomorrow)
 * - Mengecualikan booking berstatus 'cancelled'
 * - Idempoten: mencatat event_id = 'remind_h1_<type>_<id>' ke `wa_outbox` agar tidak kirim dua kali.
 *
 * Usage: php scripts/wa_trip_reminder.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/wa_omni.php';

wa_omni_ensure_schema();
$db       = db();
$tomorrow = date('Y-m-d', strtotime('+1 day'));

$rsCfg = $db->query('SELECT * FROM wa_omni_settings WHERE reminder_h1_enabled = 1');
if (!$rsCfg) {
    exit(0);
}

$sentTotal = 0;
while ($cfg = $rsCfg->fetch_assoc()) {
    $cid        = (int) $cfg['company_id'];
    $sessKey    = trim((string) ($cfg['reminder_session_key'] ?? ''));
    $tpl        = trim((string) ($cfg['reminder_h1_template'] ?? '')) ?: wa_omni_default_reminder_template();

    $cSt = $db->prepare('SELECT code FROM companies WHERE id = ? LIMIT 1');
    $cSt->bind_param('i', $cid);
    $cSt->execute();
    $cCode = (string) ($cSt->get_result()->fetch_column() ?: '');
    $cSt->close();

    foreach (['travel', 'rental'] as $btype) {
        $table   = $btype === 'rental' ? 'rental_car_bookings' : 'travel_ticket_bookings';
        $dateCol = $btype === 'rental' ? 'b.start_date' : 'b.date';
        $sql = "SELECT b.id, b.document_number, {$dateCol} AS trip_date, b.time,
                p.name AS pax_name, p.phone_number AS pax_phone,
                d1.name AS asal, d2.name AS tujuan,
                v.vehicle_number,
                (SELECT e.name FROM trip_assignments ta JOIN employees e ON e.id = ta.employee_id
                  WHERE ta.booking_type = '{$btype}' AND ta.booking_id = b.id ORDER BY ta.id DESC LIMIT 1) AS driver_name,
                COALESCE((SELECT bsh.to_status FROM booking_status_history bsh
                           WHERE bsh.booking_type = '{$btype}' AND bsh.booking_id = b.id
                           ORDER BY bsh.id DESC LIMIT 1), 'draft') AS current_status
            FROM {$table} b
            JOIN passengers p ON p.id = b.passenger_id
            LEFT JOIN districts d1 ON d1.id = b.pickup_point_district_id
            LEFT JOIN districts d2 ON d2.id = b.delivery_point_district_id
            LEFT JOIN vehicles v ON v.id = b.vehicle_id
            WHERE b.company_id = ?
              AND {$dateCol} = ?
              AND p.phone_number IS NOT NULL AND p.phone_number <> ''";
        $st = $db->prepare($sql);
        $st->bind_param('is', $cid, $tomorrow);
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();

        foreach ($rows as $b) {
            if (($b['current_status'] ?? '') === 'cancelled') {
                continue;
            }
            $bid     = (int) $b['id'];
            $eventId = "remind_h1_{$btype}_{$bid}";

            // Cek idempoten di wa_outbox
            $chk = $db->prepare("SELECT 1 FROM wa_outbox WHERE company_id = ? AND event_id = ? AND status = 'sent' LIMIT 1");
            $chk->bind_param('is', $cid, $eventId);
            $chk->execute();
            $already = $chk->get_result()->num_rows > 0;
            $chk->close();
            if ($already) {
                continue;
            }

            $doc    = (string) $b['document_number'];
            $verUrl = APP_URL . '/verifikasi.php?no=' . rawurlencode($doc) . ($cCode !== '' ? '&company=' . rawurlencode($cCode) : '');
            $vars = [
                'nama'      => (string) ($b['pax_name'] ?? ''),
                'nomor'     => $doc,
                'tanggal'   => tanggal_indo((string) $b['trip_date']),
                'jam'       => !empty($b['time']) ? substr((string) $b['time'], 0, 5) : '-',
                'jenis'     => $btype === 'rental' ? 'Rental Mobil' : 'Travel',
                'asal'      => (string) ($b['asal'] ?? '-'),
                'tujuan'    => (string) ($b['tujuan'] ?? '-'),
                'armada'    => (string) ($b['vehicle_number'] ?: 'Menunggu konfirmasi'),
                'sopir'     => (string) ($b['driver_name'] ?: 'Menunggu penugasan'),
                'tiket_url' => $verUrl,
            ];
            $msg = wa_render($tpl, $vars);
            $res = wa_omni_send_by_phone($cid, (string) $b['pax_phone'], $msg, $sessKey !== '' ? $sessKey : null, [
                'sender_type' => 'system',
                'sender_name' => 'Pengingat H-1',
            ]);
            $okSend = !empty($res['ok']);
            $status = $okSend ? 'sent' : 'failed';
            $resp   = substr((string) ($res['error'] ?? ('omni msg_id=' . ($res['message_id'] ?? ''))), 0, 900);
            $phone62 = wa_phone_normalize((string) $b['pax_phone']);

            $log = $db->prepare("INSERT INTO wa_outbox (company_id, booking_type, booking_id, event_id, event_type, phone, message, status, response)
                VALUES (?, ?, ?, ?, 'reminder_h1', ?, ?, ?, ?)");
            $log->bind_param('isisssss', $cid, $btype, $bid, $eventId, $phone62, $msg, $status, $resp);
            $log->execute();
            $log->close();

            if ($okSend) {
                $sentTotal++;
            }
        }
    }
}

echo "[wa_trip_reminder] Tanggal {$tomorrow} selesai. Terkirim: {$sentTotal}\n";
