<?php
/**
 * Layanan Ringkasan Harian (Daily Digest) untuk Owner per Perusahaan.
 * Bisa dipanggil manual via UI (`pages/wa/sessions.php`) maupun CLI cron (`scripts/daily_digest.php`).
 */

require_once __DIR__ . '/wa_omni.php';
require_once __DIR__ . '/transport_helpers.php';
require_once __DIR__ . '/../pages/reports/_query.php';

/**
 * Kumpulkan data ringkasan operasional & kas satu perusahaan (tanpa bergantung $_SESSION).
 *
 * @return array<string, mixed>
 */
function daily_digest_collect(int $companyId, ?string $date = null): array
{
    $db = db();
    $today    = ($date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) ? $date : date('Y-m-d');
    $tomorrow = date('Y-m-d', strtotime($today . ' +1 day'));
    $hasTour  = report_has_tour_table();

    $stCo = $db->prepare('SELECT id, code, name FROM companies WHERE id = ? LIMIT 1');
    $stCo->bind_param('i', $companyId);
    $stCo->execute();
    $co = $stCo->get_result()->fetch_assoc() ?: ['id' => $companyId, 'code' => '', 'name' => 'Perusahaan #' . $companyId];
    $stCo->close();

    // 1. Booking aktif (non-cancelled) untuk hari ini & besok (Travel, Rental, Tour)
    $parts  = [];
    $types  = '';
    $params = [];

    $notCancelTravel = report_not_cancelled_sql("'travel'", 'b.id');
    $parts[] = "SELECT 'travel' AS booking_type, b.id, b.document_number, b.date AS trip_date,
                       COALESCE(b.time, '00:00:00') AS trip_time,
                       b.total_price, COALESCE(b.total_payment, 0) AS total_payment,
                       (b.total_price - COALESCE(b.total_payment, 0)) AS sisa,
                       COALESCE(b.vehicle_id, 0) AS vehicle_id,
                       px.name AS passenger_name
                FROM travel_ticket_bookings b
                JOIN passengers px ON px.id = b.passenger_id
                WHERE b.company_id = ? AND b.date BETWEEN ? AND ? AND {$notCancelTravel}";
    $types .= 'iss';
    array_push($params, $companyId, $today, $tomorrow);

    $notCancelRental = report_not_cancelled_sql("'rental'", 'b.id');
    $parts[] = "SELECT 'rental' AS booking_type, b.id, b.document_number, COALESCE(b.start_date, b.date) AS trip_date,
                       COALESCE(b.time, '00:00:00') AS trip_time,
                       b.total_price, COALESCE(b.total_payment, 0) AS total_payment,
                       (b.total_price - COALESCE(b.total_payment, 0)) AS sisa,
                       COALESCE(b.vehicle_id, 0) AS vehicle_id,
                       px.name AS passenger_name
                FROM rental_car_bookings b
                JOIN passengers px ON px.id = b.passenger_id
                WHERE b.company_id = ? AND COALESCE(b.start_date, b.date) BETWEEN ? AND ? AND {$notCancelRental}";
    $types .= 'iss';
    array_push($params, $companyId, $today, $tomorrow);

    if ($hasTour) {
        $notCancelTour = report_not_cancelled_sql("'tour'", 'b.id');
        $parts[] = "SELECT 'tour' AS booking_type, b.id, b.document_number, b.date AS trip_date,
                           COALESCE(b.time, '00:00:00') AS trip_time,
                           b.total_price, COALESCE(b.total_payment, 0) AS total_payment,
                           (b.total_price - COALESCE(b.total_payment, 0)) AS sisa,
                           COALESCE(b.vehicle_id, 0) AS vehicle_id,
                           px.name AS passenger_name
                    FROM tour_bookings b
                    JOIN passengers px ON px.id = b.passenger_id
                    WHERE b.company_id = ? AND b.date BETWEEN ? AND ? AND {$notCancelTour}";
        $types .= 'iss';
        array_push($params, $companyId, $today, $tomorrow);
    }

    $unionSql = implode(' UNION ALL ', $parts);
    $stBk = $db->prepare("SELECT * FROM ({$unionSql}) u ORDER BY u.trip_date ASC, u.trip_time ASC, u.id ASC");
    $stBk->bind_param($types, ...$params);
    $stBk->execute();
    $rows = $stBk->get_result()->fetch_all(MYSQLI_ASSOC);
    $stBk->close();

    $todayCount    = 0;
    $todayValue    = 0.0;
    $tomorrowCount = 0;
    $tomorrowValue = 0.0;
    $unpaidItems   = [];
    $unpaidTotal   = 0.0;
    $trIds         = ['travel' => [], 'rental' => []];
    $trVehicles    = [];

    foreach ($rows as $r) {
        $tDate = (string) $r['trip_date'];
        $price = (float) $r['total_price'];
        $sisa  = (float) $r['sisa'];
        if ($tDate === $today) {
            $todayCount++;
            $todayValue += $price;
        } elseif ($tDate === $tomorrow) {
            $tomorrowCount++;
            $tomorrowValue += $price;
        }
        if ($price > 0 && $sisa > 0.001) {
            $unpaidTotal += $sisa;
            $unpaidItems[] = [
                'booking_type'    => (string) $r['booking_type'],
                'document_number' => (string) $r['document_number'],
                'trip_date'       => $tDate,
                'trip_time'       => substr((string) $r['trip_time'], 0, 5),
                'passenger_name'  => (string) $r['passenger_name'],
                'sisa'            => $sisa,
            ];
        }
        $bt = (string) $r['booking_type'];
        if ($bt === 'travel' || $bt === 'rental') {
            $id = (int) $r['id'];
            $trIds[$bt][] = $id;
            $trVehicles[$bt . ':' . $id] = (int) $r['vehicle_id'];
        }
    }

    // 2. Trip belum lengkap armada / driver aktif (Travel & Rental hari ini & besok)
    $assignedSet = [];
    foreach (['travel', 'rental'] as $bt) {
        if (!$trIds[$bt]) {
            continue;
        }
        $ph = implode(',', array_fill(0, count($trIds[$bt]), '?'));
        $ty = 's' . str_repeat('i', count($trIds[$bt]));
        $stAsg = $db->prepare("SELECT DISTINCT booking_id FROM trip_assignments WHERE booking_type = ? AND booking_id IN ({$ph})");
        $stAsg->bind_param($ty, $bt, ...$trIds[$bt]);
        $stAsg->execute();
        foreach ($stAsg->get_result()->fetch_all(MYSQLI_ASSOC) as $ar) {
            $assignedSet[$bt . ':' . (int) $ar['booking_id']] = true;
        }
        $stAsg->close();
    }
    $unassignedCount = 0;
    foreach ($trVehicles as $k => $vehId) {
        if ($vehId <= 0 || empty($assignedSet[$k])) {
            $unassignedCount++;
        }
    }

    // 3. Arus Kas hari ini + saldo berjalan s/d hari ini
    $stCash = $db->prepare("SELECT
            COALESCE(SUM(CASE WHEN date <= ? THEN (CASE WHEN direction = 'in' THEN amount WHEN direction = 'out' THEN -amount ELSE 0 END) ELSE 0 END), 0) AS balance,
            COALESCE(SUM(CASE WHEN direction = 'in'  AND date = ? THEN amount ELSE 0 END), 0) AS cash_in_today,
            COALESCE(SUM(CASE WHEN direction = 'out' AND date = ? THEN amount ELSE 0 END), 0) AS cash_out_today
        FROM cash_transactions
        WHERE company_id = ?");
    $stCash->bind_param('sssi', $today, $today, $today, $companyId);
    $stCash->execute();
    $cashRow = $stCash->get_result()->fetch_assoc() ?: [];
    $stCash->close();

    // 4. Status perangkat WA tertaut (abaikan perangkat yang belum pernah ditautkan)
    $stWa = $db->prepare("SELECT label, status, phone_number
        FROM wa_sessions
        WHERE company_id = ? AND is_active = 1 AND phone_number IS NOT NULL AND phone_number <> ''
        ORDER BY FIELD(session_type, 'cs_hq', 'cs_branch', 'bot_hermes'), id ASC");
    $stWa->bind_param('i', $companyId);
    $stWa->execute();
    $waRows = $stWa->get_result()->fetch_all(MYSQLI_ASSOC);
    $stWa->close();

    $waConnected = 0;
    $waDisc      = [];
    foreach ($waRows as $wr) {
        if (($wr['status'] ?? '') === 'connected') {
            $waConnected++;
        } else {
            $waDisc[] = (string) $wr['label'];
        }
    }

    usort($unpaidItems, static fn(array $a, array $b): int => strcmp($a['trip_date'], $b['trip_date']) ?: ($b['sisa'] <=> $a['sisa']));

    return [
        'company_id'             => $companyId,
        'company_name'           => (string) ($co['name'] ?? ('Perusahaan #' . $companyId)),
        'company_code'           => (string) ($co['code'] ?? ''),
        'date'                   => $today,
        'tomorrow'               => $tomorrow,
        'today_count'            => $todayCount,
        'today_value'            => $todayValue,
        'tomorrow_count'         => $tomorrowCount,
        'tomorrow_value'         => $tomorrowValue,
        'unpaid_count'           => count($unpaidItems),
        'unpaid_total'           => $unpaidTotal,
        'unpaid_items'           => array_slice($unpaidItems, 0, 5),
        'unassigned_count'       => $unassignedCount,
        'cash_in_today'          => (float) ($cashRow['cash_in_today'] ?? 0),
        'cash_out_today'         => (float) ($cashRow['cash_out_today'] ?? 0),
        'cash_balance'           => (float) ($cashRow['balance'] ?? 0),
        'wa_total'               => count($waRows),
        'wa_connected'           => $waConnected,
        'wa_disconnected_labels' => $waDisc,
    ];
}

/** Render ringkasan harian menjadi pesan rapi untuk WhatsApp/Telegram/Webhook. */
function daily_digest_format_text(array $d): string
{
    $tglIndo = tanggal_indo((string) ($d['date'] ?? date('Y-m-d')));
    $coLabel = trim(($d['company_code'] ?? '') !== '' ? ($d['company_code'] . ' — ' . $d['company_name']) : (string) $d['company_name']);

    $lines = [
        "*RINGKASAN HARIAN VSudoTrans*",
        "*{$coLabel}*",
        "Tanggal: {$tglIndo}",
        '',
        '*1. Operasional Booking*',
        "• Berangkat Hari Ini: *{$d['today_count']}* booking (" . rupiah((float) $d['today_value']) . ')',
        "• Berangkat Besok: *{$d['tomorrow_count']}* booking (" . rupiah((float) $d['tomorrow_value']) . ')',
        "• Trip Belum Lengkap Armada/Sopir: *{$d['unassigned_count']}*",
        '',
        '*2. Berangkat Hari Ini/Besok Belum Lunas*',
        "• Total: *{$d['unpaid_count']}* booking · Sisa *" . rupiah((float) $d['unpaid_total']) . '*',
    ];

    if (!empty($d['unpaid_items'])) {
        foreach ($d['unpaid_items'] as $u) {
            $tagT = strtoupper((string) $u['booking_type']);
            $lines[] = "  - [{$tagT}] {$u['document_number']} · {$u['passenger_name']} (" . substr((string) $u['trip_date'], 5) . ') — ' . rupiah((float) $u['sisa']);
        }
    }

    $lines[] = '';
    $lines[] = '*3. Buku Kas Hari Ini*';
    $lines[] = '• Kas Masuk: *' . rupiah((float) $d['cash_in_today']) . '*';
    $lines[] = '• Kas Keluar: ' . rupiah((float) $d['cash_out_today']);
    $lines[] = '• Saldo Akhir: *' . rupiah((float) $d['cash_balance']) . '*';
    $lines[] = '';
    $lines[] = '*4. WhatsApp Omnichannel*';
    $lines[] = "• Perangkat Online: *{$d['wa_connected']}/{$d['wa_total']}*";
    if (!empty($d['wa_disconnected_labels'])) {
        $lines[] = '• Terputus: ' . implode(', ', $d['wa_disconnected_labels']);
    }
    $lines[] = '';
    $lines[] = 'Buka Dashboard: ' . APP_URL . '/pages/dashboard/index.php';

    return implode("\n", $lines);
}

/** Kumpulkan & kirim ringkasan harian melalui semua kanal alert Owner yang aktif. */
function daily_digest_send_for_company(int $companyId, ?string $date = null, bool $updateLastSent = true): array
{
    $data = daily_digest_collect($companyId, $date);
    $text = daily_digest_format_text($data);
    $res  = wa_omni_dispatch_owner_alert($companyId, $text, [
        'event'       => 'daily_digest',
        'date'        => $data['date'],
        'sender_name' => 'Ringkasan Harian',
    ]);
    if ($updateLastSent && !empty($res['ok'])) {
        $st = db()->prepare('UPDATE wa_omni_settings SET last_digest_sent_date = ? WHERE company_id = ?');
        $st->bind_param('si', $data['date'], $companyId);
        $st->execute();
        $st->close();
    }
    $res['data'] = $data;
    return $res;
}
