<?php
/**
 * Service Antrean Follow-Up & Win-Back CS WhatsApp Omnichannel.
 *
 * Fitur:
 * - Deteksi otomatis 4 antrean tanpa input tambahan (unpaid_dp, cancelled, h1_confirm, snoozed)
 * - Auto-tag `Cancel` di wa_conversations saat booking dibatalkan & auto-lepas saat re-booking
 * - Pelacakan kontak CS (otomatis saat CS membalas WA) & Recovery / Re-booking omzet
 * - Preset Quick Replies win-back per PT (tanpa menimpa template yang sudah diedit)
 */

require_once __DIR__ . '/wa_omni.php';

/** Pastikan tabel wa_followups tersedia (idempoten, di-cache per session). */
function wa_followup_ensure_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['_vst_schema_wa_followup_v1'])) {
        $done = true;
        return;
    }

    $db = db();
    $chk = $db->query("SHOW TABLES LIKE 'wa_followups'");
    $exists = $chk && $chk->num_rows > 0;
    if ($chk) {
        $chk->close();
    }

    if (!$exists) {
        $sql = "CREATE TABLE IF NOT EXISTS `wa_followups` (
            `id` BIGINT(20) NOT NULL AUTO_INCREMENT,
            `company_id` INT(11) NOT NULL,
            `booking_type` VARCHAR(10) NOT NULL,
            `booking_id` INT(11) NOT NULL,
            `category` VARCHAR(24) NOT NULL,
            `passenger_id` INT(11) DEFAULT NULL,
            `phone` VARCHAR(32) NOT NULL DEFAULT '',
            `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
            `next_followup_at` DATETIME DEFAULT NULL,
            `last_contacted_at` DATETIME DEFAULT NULL,
            `contacted_by` INT(11) DEFAULT NULL,
            `contact_count` INT(11) NOT NULL DEFAULT 0,
            `recovered_booking_type` VARCHAR(10) DEFAULT NULL,
            `recovered_booking_id` INT(11) DEFAULT NULL,
            `recovered_amount` DECIMAL(18,2) NOT NULL DEFAULT 0.00,
            `recovered_at` DATETIME DEFAULT NULL,
            `note` VARCHAR(255) DEFAULT NULL,
            `created_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `modified_date` DATETIME DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_waf_booking_cat` (`company_id`, `booking_type`, `booking_id`, `category`),
            KEY `ix_waf_comp_status` (`company_id`, `status`, `next_followup_at`),
            KEY `ix_waf_comp_pax` (`company_id`, `passenger_id`, `status`),
            KEY `ix_waf_comp_phone` (`company_id`, `phone`, `status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        $db->query($sql);
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['_vst_schema_wa_followup_v1'] = 1;
    }
    $done = true;
}

/**
 * Seed 4 Quick Reply follow-up & win-back default untuk sebuah perusahaan (idempoten, tidak menimpa).
 */
function wa_followup_seed_quick_replies(int $companyId): void
{
    if ($companyId <= 0) {
        return;
    }
    $sessKey = '_vst_qr_seeded_v1_' . $companyId;
    if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION[$sessKey])) {
        return;
    }

    $presets = [
        [
            'shortcut' => 'dp',
            'title'    => 'Pengingat DP Halus',
            'body'     => "Halo Kak [Nama], izin mengingatkan pesanan [Layanan] [Rute] untuk tgl [Tanggal] saat ini masih belum masuk DP ya Kak.\nSupaya jadwal & unitnya tetap aman kami kunci untuk Kakak, boleh dibantu konfirmasi DP-nya hari ini? Terima kasih 🙏",
        ],
        [
            'shortcut' => 'reschedule',
            'title'    => 'Tawarkan Geser Jadwal / Deposit',
            'body'     => "Halo Kak [Nama], kalau tanggal keberangkatan kemarin berhalangan, jadwalnya bisa kami bantu geser (reschedule) atau DP-nya disimpan jadi deposit untuk pemakaian berikutnya ya Kak. Kira-kira ada rencana ganti ke tanggal berapa?",
        ],
        [
            'shortcut' => 'winback',
            'title'    => 'Sapaan Follow-Up Pasca-Cancel',
            'body'     => "Halo Kak [Nama], apa kabar? Izin follow up untuk rencana perjalanan [Rute] kemarin. Apakah ada rencana berangkat lagi dalam waktu dekat? Kalau sudah ada tanggal baru, kabari ya Kak biar kami bantu siapkan unit terbaiknya 😊",
        ],
        [
            'shortcut' => 'h1',
            'title'    => 'Konfirmasi H-1 Keberangkatan',
            'body'     => "Halo Kak [Nama], izin konfirmasi untuk keberangkatan besok tgl [Tanggal] ([Layanan] [Rute]) jam [Jam]. Mohon pastikan titik jemput sudah sesuai ya Kak. Bila ada perubahan atau pertanyaan, silakan kabari kami 🙏",
        ],
    ];

    $db = db();
    $st = $db->prepare("INSERT IGNORE INTO wa_quick_replies (company_id, shortcut, title, body, is_active, created_user)
        VALUES (?, ?, ?, ?, 1, 'system')");
    foreach ($presets as $p) {
        $st->bind_param('isss', $companyId, $p['shortcut'], $p['title'], $p['body']);
        $st->execute();
    }
    $st->close();

    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION[$sessKey] = 1;
    }
}

/** Normalisasi tag string dipisah koma; tambah atau hapus satu tag secara case-insensitive. */
function _wa_followup_mutate_tag_list(string $rawTags, string $targetTag, bool $add): string
{
    $items = array_values(array_filter(array_map('trim', explode(',', $rawTags)), static fn ($v) => $v !== ''));
    $out = [];
    $found = false;
    foreach ($items as $it) {
        if (strcasecmp($it, $targetTag) === 0) {
            $found = true;
            if ($add) {
                $out[] = $targetTag;
            }
            continue;
        }
        $out[] = $it;
    }
    if ($add && !$found) {
        $out[] = $targetTag;
    }
    return substr(implode(',', array_unique($out)), 0, 255);
}

/**
 * Tambah atau lepas tag `Cancel` pada semua percakapan WA 1-on-1 milik customer di perusahaan ini.
 */
function wa_followup_sync_cancel_tag(int $companyId, ?int $passengerId, string $phone62, bool $add): void
{
    if ($companyId <= 0) {
        return;
    }
    $pid = ($passengerId !== null && $passengerId > 0) ? $passengerId : 0;
    $ph  = trim($phone62);
    if ($pid <= 0 && $ph === '') {
        return;
    }

    $db = db();
    $conds = [];
    $types = 'i';
    $params = [$companyId];
    if ($pid > 0) {
        $conds[] = 'passenger_id = ?';
        $types .= 'i';
        $params[] = $pid;
    }
    if ($ph !== '') {
        $conds[] = 'phone = ?';
        $types .= 's';
        $params[] = $ph;
    }

    $sql = 'SELECT id, tags FROM wa_conversations WHERE company_id = ? AND is_group = 0 AND (' . implode(' OR ', $conds) . ')';
    $st = $db->prepare($sql);
    $st->bind_param($types, ...$params);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    if (!$rows) {
        return;
    }

    $up = $db->prepare('UPDATE wa_conversations SET tags = ?, modified_date = NOW() WHERE id = ?');
    foreach ($rows as $r) {
        $oldTags = (string) ($r['tags'] ?? '');
        $newTags = _wa_followup_mutate_tag_list($oldTags, 'Cancel', $add);
        if ($newTags !== $oldTags) {
            $cidRow = (int) $r['id'];
            $up->bind_param('si', $newTags, $cidRow);
            $up->execute();
        }
    }
    $up->close();
}

/** Cek apakah tabel tour_bookings tersedia pada database aktif. */
function _wa_followup_has_tour_table(): bool
{
    static $has = null;
    if ($has !== null) {
        return $has;
    }
    $chk = db()->query("SHOW TABLES LIKE 'tour_bookings'");
    $has = ($chk && $chk->num_rows > 0);
    if ($chk) {
        $chk->close();
    }
    return $has;
}

/** Ambil passenger_id & nomor HP ter-normalisasi (62...) dari sebuah booking. */
function _wa_followup_booking_contact(int $companyId, string $bookingType, int $bookingId): ?array
{
    $tableMap = [
        'rental' => 'rental_car_bookings',
        'travel' => 'travel_ticket_bookings',
        'tour'   => 'tour_bookings',
    ];
    if (!isset($tableMap[$bookingType]) || $bookingId <= 0) {
        return null;
    }
    if ($bookingType === 'tour' && !_wa_followup_has_tour_table()) {
        return null;
    }
    $table = $tableMap[$bookingType];
    $st = db()->prepare("SELECT b.passenger_id, b.total_price, b.total_payment, p.phone_number
        FROM {$table} b
        LEFT JOIN passengers p ON p.id = b.passenger_id
        WHERE b.id = ? AND b.company_id = ? LIMIT 1");
    $st->bind_param('ii', $bookingId, $companyId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$row) {
        return null;
    }
    $rawPhone = (string) ($row['phone_number'] ?? '');
    $norm = normalize_phone_62($rawPhone);
    $phone62 = $norm !== null ? $norm : (string) preg_replace('/\D+/', '', $rawPhone);
    return [
        'passenger_id'  => $row['passenger_id'] !== null ? (int) $row['passenger_id'] : null,
        'phone'         => substr($phone62, 0, 32),
        'total_price'   => (float) ($row['total_price'] ?? 0),
        'total_payment' => (float) ($row['total_payment'] ?? 0),
    ];
}

/**
 * Hook: dipanggil saat status booking berubah menjadi 'cancelled'.
 */
function wa_followup_on_booking_cancelled(int $companyId, string $bookingType, int $bookingId): void
{
    wa_followup_ensure_schema();
    $contact = _wa_followup_booking_contact($companyId, $bookingType, $bookingId);
    if (!$contact) {
        return;
    }
    $db    = db();
    $paxId = $contact['passenger_id'];
    $phone = $contact['phone'];

    // Tutup antrean belum-DP / H-1 untuk booking yang baru dibatalkan ini
    $upOld = $db->prepare("UPDATE wa_followups
        SET status = 'dismissed', modified_date = NOW()
        WHERE company_id = ? AND booking_type = ? AND booking_id = ? AND category IN ('unpaid_dp', 'h1_confirm')
          AND status IN ('pending', 'contacted', 'snoozed')");
    $upOld->bind_param('isi', $companyId, $bookingType, $bookingId);
    $upOld->execute();
    $upOld->close();

    // Upsert antrean pasca-cancel
    $ins = $db->prepare("INSERT INTO wa_followups
        (company_id, booking_type, booking_id, category, passenger_id, phone, status, next_followup_at)
        VALUES (?, ?, ?, 'cancelled', ?, ?, 'pending', NOW())
        ON DUPLICATE KEY UPDATE
            passenger_id = VALUES(passenger_id),
            phone = VALUES(phone),
            status = 'pending',
            next_followup_at = NOW(),
            recovered_booking_type = NULL,
            recovered_booking_id = NULL,
            recovered_amount = 0.00,
            recovered_at = NULL,
            modified_date = NOW()");
    $ins->bind_param('isiis', $companyId, $bookingType, $bookingId, $paxId, $phone);
    $ins->execute();
    $ins->close();

    wa_followup_sync_cancel_tag($companyId, $paxId, $phone, true);
}

/**
 * Hook: dipanggil saat booking baru dibuat atau booking yang sempat 'cancelled' dipulihkan kembali aktif.
 */
function wa_followup_on_booking_active(int $companyId, string $bookingType, int $bookingId, float $totalPrice): void
{
    wa_followup_ensure_schema();
    $contact = _wa_followup_booking_contact($companyId, $bookingType, $bookingId);
    if (!$contact) {
        return;
    }
    $db    = db();
    $paxId = $contact['passenger_id'];
    $phone = $contact['phone'];
    $amt   = round(max(0.0, $totalPrice > 0 ? $totalPrice : (float) $contact['total_price']), 2);

    $conds = [];
    $types = 'i';
    $params = [$companyId];
    if ($paxId !== null && $paxId > 0) {
        $conds[] = 'passenger_id = ?';
        $types .= 'i';
        $params[] = $paxId;
    }
    if ($phone !== '') {
        $conds[] = 'phone = ?';
        $types .= 's';
        $params[] = $phone;
    }

    if ($conds) {
        // Cari antrean cancelled yang masih terbuka pada customer ini (dalam 45 hari terakhir)
        $sqlFind = "SELECT id FROM wa_followups
            WHERE company_id = ? AND category = 'cancelled'
              AND status IN ('pending', 'contacted', 'snoozed')
              AND created_date >= DATE_SUB(NOW(), INTERVAL 45 DAY)
              AND (" . implode(' OR ', $conds) . ")
            ORDER BY id DESC LIMIT 5";
        $stF = $db->prepare($sqlFind);
        $stF->bind_param($types, ...$params);
        $stF->execute();
        $cancelRows = $stF->get_result()->fetch_all(MYSQLI_ASSOC);
        $stF->close();

        if ($cancelRows) {
            // Booking terbaru dianggap me-recover baris cancel terbaru; baris cancel lama lainnya ikut ditutup sebagai recovered (nominal 0 agar tidak double-count)
            $upRec = $db->prepare("UPDATE wa_followups
                SET status = 'recovered',
                    recovered_booking_type = ?,
                    recovered_booking_id = ?,
                    recovered_amount = ?,
                    recovered_at = NOW(),
                    modified_date = NOW()
                WHERE id = ?");
            foreach ($cancelRows as $idx => $cr) {
                $rowId  = (int) $cr['id'];
                $recAmt = ($idx === 0) ? $amt : 0.0;
                $upRec->bind_param('sidi', $bookingType, $bookingId, $recAmt, $rowId);
                $upRec->execute();
            }
            $upRec->close();
        } elseif ($paxId !== null && $paxId > 0) {
            // Cek booking historis yang pernah cancelled dalam 30 hari terakhir (jika batal sebelum tabel wa_followups ada)
            $tourSql = _wa_followup_has_tour_table()
                ? " UNION ALL SELECT 'tour' AS bt, id FROM tour_bookings WHERE company_id = ? AND passenger_id = ?"
                : '';
            $sqlHist = "SELECT bsh.booking_type, bsh.booking_id
                FROM booking_status_history bsh
                JOIN (
                    SELECT 'rental' AS bt, id FROM rental_car_bookings WHERE company_id = ? AND passenger_id = ?
                    UNION ALL
                    SELECT 'travel' AS bt, id FROM travel_ticket_bookings WHERE company_id = ? AND passenger_id = ?
                    {$tourSql}
                ) cb ON cb.bt = bsh.booking_type AND cb.id = bsh.booking_id
                WHERE bsh.company_id = ? AND bsh.to_status = 'cancelled'
                  AND bsh.changed_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                  AND NOT (bsh.booking_type = ? AND bsh.booking_id = ?)
                ORDER BY bsh.id DESC LIMIT 1";
            $stH = $db->prepare($sqlHist);
            if (_wa_followup_has_tour_table()) {
                $stH->bind_param('iiiiiiisi', $companyId, $paxId, $companyId, $paxId, $companyId, $paxId, $companyId, $bookingType, $bookingId);
            } else {
                $stH->bind_param('iiiiisi', $companyId, $paxId, $companyId, $paxId, $companyId, $bookingType, $bookingId);
            }
            $stH->execute();
            $histCancel = $stH->get_result()->fetch_assoc();
            $stH->close();

            if ($histCancel) {
                $cBt = (string) $histCancel['booking_type'];
                $cId = (int) $histCancel['booking_id'];
                $insRec = $db->prepare("INSERT INTO wa_followups
                    (company_id, booking_type, booking_id, category, passenger_id, phone, status,
                     recovered_booking_type, recovered_booking_id, recovered_amount, recovered_at)
                    VALUES (?, ?, ?, 'cancelled', ?, ?, 'recovered', ?, ?, ?, NOW())
                    ON DUPLICATE KEY UPDATE
                        status = 'recovered',
                        recovered_booking_type = VALUES(recovered_booking_type),
                        recovered_booking_id = VALUES(recovered_booking_id),
                        recovered_amount = VALUES(recovered_amount),
                        recovered_at = NOW(),
                        modified_date = NOW()");
                $insRec->bind_param('isiissid', $companyId, $cBt, $cId, $paxId, $phone, $bookingType, $bookingId, $amt);
                $insRec->execute();
                $insRec->close();
            }
        }
    }

    wa_followup_sync_cancel_tag($companyId, $paxId, $phone, false);
}

/**
 * Hook: dipanggil saat CS mengirim pesan WA asli (non-note).
 * Menandai follow-up sebagai `contacted` dan mencatat jumlah follow-up.
 */
function wa_followup_on_cs_outbound(int $companyId, int $convId, int $userId, int $explicitFollowupId = 0): void
{
    if ($companyId <= 0 || $convId <= 0) {
        return;
    }
    wa_followup_ensure_schema();
    $db = db();
    $uidBind = $userId > 0 ? $userId : null;

    if ($explicitFollowupId > 0) {
        $upEx = $db->prepare("UPDATE wa_followups
            SET status = IF(status IN ('pending', 'snoozed', 'contacted'), 'contacted', status),
                last_contacted_at = NOW(),
                contacted_by = COALESCE(?, contacted_by),
                contact_count = contact_count + 1,
                modified_date = NOW()
            WHERE id = ? AND company_id = ?");
        $upEx->bind_param('iii', $uidBind, $explicitFollowupId, $companyId);
        $upEx->execute();
        $upEx->close();
        return;
    }

    $stC = $db->prepare('SELECT is_group, passenger_id, phone FROM wa_conversations WHERE id = ? AND company_id = ? LIMIT 1');
    $stC->bind_param('ii', $convId, $companyId);
    $stC->execute();
    $conv = $stC->get_result()->fetch_assoc();
    $stC->close();
    if (!$conv || (int) ($conv['is_group'] ?? 0) === 1) {
        return;
    }

    $paxId = !empty($conv['passenger_id']) ? (int) $conv['passenger_id'] : 0;
    $rawPhone = trim((string) ($conv['phone'] ?? ''));
    $normPhone = $rawPhone !== '' ? (normalize_phone_62($rawPhone) ?? $rawPhone) : '';

    $conds = [];
    $types = 'ii';
    $params = [$uidBind, $companyId];
    if ($paxId > 0) {
        $conds[] = 'passenger_id = ?';
        $types .= 'i';
        $params[] = $paxId;
    }
    if ($normPhone !== '') {
        $conds[] = 'phone = ?';
        $types .= 's';
        $params[] = $normPhone;
    }
    if (!$conds) {
        return;
    }

    $sqlUp = "UPDATE wa_followups
        SET status = 'contacted',
            last_contacted_at = NOW(),
            contacted_by = COALESCE(?, contacted_by),
            contact_count = contact_count + 1,
            modified_date = NOW()
        WHERE company_id = ?
          AND status IN ('pending', 'snoozed')
          AND (next_followup_at IS NULL OR next_followup_at <= NOW())
          AND (" . implode(' OR ', $conds) . ")";
    $upMatch = $db->prepare($sqlUp);
    $upMatch->bind_param($types, ...$params);
    $upMatch->execute();
    $upMatch->close();
}

/** Label jenis layanan yang ramah dibaca. */
function wa_followup_service_label(string $bookingType): string
{
    return match ($bookingType) {
        'rental' => 'Rental Mobil',
        'travel' => 'Travel Reguler',
        'tour'   => 'Paket Wisata',
        default  => ucfirst($bookingType),
    };
}

/** URL relatif detail booking berdasarkan jenis layanan. */
function wa_followup_booking_detail_href(string $bookingType, int $bookingId): string
{
    return match ($bookingType) {
        'rental' => 'pages/rental/bookings/detail.php?id=' . $bookingId,
        'travel' => 'pages/travel/bookings/detail.php?id=' . $bookingId,
        'tour'   => 'pages/tour/bookings/detail.php?id=' . $bookingId,
        default  => 'pages/dashboard/index.php',
    };
}

/**
 * Ambil detail ringkas satu booking untuk kebutuhan Follow-Up & draft pesan personal.
 */
function wa_followup_fetch_booking_summary(int $companyId, string $bookingType, int $bookingId): ?array
{
    if (!in_array($bookingType, ['rental', 'travel', 'tour'], true) || $bookingId <= 0) {
        return null;
    }
    if ($bookingType === 'tour' && !_wa_followup_has_tour_table()) {
        return null;
    }
    $db = db();

    if ($bookingType === 'rental') {
        $sql = "SELECT 'rental' AS booking_type, b.id AS booking_id, b.company_id, b.document_number,
                b.start_date AS trip_date, b.end_date, b.time AS trip_time,
                b.total_price, b.total_payment, b.created_date,
                b.passenger_id, p.name AS passenger_name, p.phone_number,
                COALESCE(NULLIF(cv.name, ''), 'Unit Rental') AS unit_name,
                COALESCE(NULLIF(cp1.name, ''), NULLIF(d1.name, ''), b.pickup_address, '') AS from_label,
                COALESCE(NULLIF(cp2.name, ''), NULLIF(d2.name, ''), b.delivery_address, '') AS to_label,
                COALESCE((SELECT h.to_status FROM booking_status_history h WHERE h.booking_type = 'rental' AND h.booking_id = b.id ORDER BY h.id DESC LIMIT 1), 'draft') AS current_status,
                COALESCE((SELECT h.changed_at FROM booking_status_history h WHERE h.booking_type = 'rental' AND h.booking_id = b.id ORDER BY h.id DESC LIMIT 1), b.created_date) AS status_changed_at
            FROM rental_car_bookings b
            LEFT JOIN passengers p ON p.id = b.passenger_id
            LEFT JOIN category_vehicles cv ON cv.id = b.category_vehicle_id
            LEFT JOIN cities cp1 ON cp1.id = b.pickup_point_city_id
            LEFT JOIN cities cp2 ON cp2.id = b.delivery_point_city_id
            LEFT JOIN districts d1 ON d1.id = b.pickup_point_district_id
            LEFT JOIN districts d2 ON d2.id = b.delivery_point_district_id
            WHERE b.id = ? AND b.company_id = ? LIMIT 1";
    } elseif ($bookingType === 'travel') {
        $sql = "SELECT 'travel' AS booking_type, b.id AS booking_id, b.company_id, b.document_number,
                b.date AS trip_date, NULL AS end_date, b.time AS trip_time,
                b.total_price, b.total_payment, b.created_date,
                b.passenger_id, p.name AS passenger_name, p.phone_number,
                COALESCE(NULLIF(cv.name, ''), 'Travel') AS unit_name,
                COALESCE(NULLIF(cp1.name, ''), NULLIF(d1.name, ''), b.pickup_address, '') AS from_label,
                COALESCE(NULLIF(cp2.name, ''), NULLIF(d2.name, ''), b.delivery_address, '') AS to_label,
                COALESCE((SELECT h.to_status FROM booking_status_history h WHERE h.booking_type = 'travel' AND h.booking_id = b.id ORDER BY h.id DESC LIMIT 1), 'draft') AS current_status,
                COALESCE((SELECT h.changed_at FROM booking_status_history h WHERE h.booking_type = 'travel' AND h.booking_id = b.id ORDER BY h.id DESC LIMIT 1), b.created_date) AS status_changed_at
            FROM travel_ticket_bookings b
            LEFT JOIN passengers p ON p.id = b.passenger_id
            LEFT JOIN category_vehicles cv ON cv.id = b.category_vehicle_id
            LEFT JOIN cities cp1 ON cp1.id = b.pickup_point_city_id
            LEFT JOIN cities cp2 ON cp2.id = b.delivery_point_city_id
            LEFT JOIN districts d1 ON d1.id = b.pickup_point_district_id
            LEFT JOIN districts d2 ON d2.id = b.delivery_point_district_id
            WHERE b.id = ? AND b.company_id = ? LIMIT 1";
    } else {
        $sql = "SELECT 'tour' AS booking_type, b.id AS booking_id, b.company_id, b.document_number,
                b.date AS trip_date, b.end_date, b.time AS trip_time,
                b.total_price, b.total_payment, b.created_date,
                b.passenger_id, p.name AS passenger_name, p.phone_number,
                tp.name AS unit_name,
                COALESCE(NULLIF(b.meeting_point, ''), 'Start Point') AS from_label,
                COALESCE(NULLIF(tp.destination, ''), tp.name) AS to_label,
                COALESCE((SELECT h.to_status FROM booking_status_history h WHERE h.booking_type = 'tour' AND h.booking_id = b.id ORDER BY h.id DESC LIMIT 1), 'draft') AS current_status,
                COALESCE((SELECT h.changed_at FROM booking_status_history h WHERE h.booking_type = 'tour' AND h.booking_id = b.id ORDER BY h.id DESC LIMIT 1), b.created_date) AS status_changed_at
            FROM tour_bookings b
            JOIN tour_packages tp ON tp.id = b.package_id
            LEFT JOIN passengers p ON p.id = b.passenger_id
            WHERE b.id = ? AND b.company_id = ? LIMIT 1";
    }

    $st = $db->prepare($sql);
    $st->bind_param('ii', $bookingId, $companyId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$row) {
        return null;
    }

    $rawPhone = (string) ($row['phone_number'] ?? '');
    $norm = normalize_phone_62($rawPhone);
    $row['phone_62'] = $norm !== null ? $norm : (string) preg_replace('/\D+/', '', $rawPhone);
    $row['route_label'] = _wa_followup_format_route_label($row);
    return $row;
}

function _wa_followup_format_route_label(array $row): string
{
    $bt   = (string) ($row['booking_type'] ?? '');
    $from = trim((string) ($row['from_label'] ?? ''));
    $to   = trim((string) ($row['to_label'] ?? ''));
    $unit = trim((string) ($row['unit_name'] ?? ''));
    if ($bt === 'tour') {
        return $unit !== '' ? $unit : ($to !== '' ? $to : 'Paket Wisata');
    }
    if ($from !== '' && $to !== '' && strcasecmp($from, $to) !== 0) {
        return $from . ' - ' . $to;
    }
    if ($to !== '') {
        return $to;
    }
    if ($from !== '') {
        return $from;
    }
    return $unit !== '' ? $unit : wa_followup_service_label($bt);
}

/**
 * Susun draft pesan Follow-Up 1-on-1 personal (Bahasa Indonesia, tanpa nada blast).
 */
function wa_followup_build_draft(array $item, string $category, string $companyName = ''): string
{
    $fullName = trim((string) ($item['passenger_name'] ?? ''));
    $firstName = $fullName !== '' ? (preg_split('/\s+/', $fullName)[0] ?? $fullName) : '';
    $sapaan = $firstName !== '' ? ('Kak ' . $firstName) : 'Kak';

    $bt       = (string) ($item['booking_type'] ?? 'travel');
    $layanan  = wa_followup_service_label($bt);
    $rute     = trim((string) ($item['route_label'] ?? _wa_followup_format_route_label($item)));
    $tglRaw   = trim((string) ($item['trip_date'] ?? ''));
    $tglIndo  = $tglRaw !== '' ? tanggal_indo($tglRaw) : 'rencana kemarin';
    $jamRaw   = trim((string) ($item['trip_time'] ?? ''));
    $jamTxt   = ($jamRaw !== '' && $jamRaw !== '00:00:00') ? (' jam ' . substr($jamRaw, 0, 5) . ' WIB') : '';
    $paid     = (float) ($item['total_payment'] ?? 0);
    $total    = (float) ($item['total_price'] ?? 0);
    $brand    = trim($companyName) !== '' ? trim($companyName) : APP_NAME;

    if ($category === 'unpaid_dp') {
        $nomTxt = $total > 0 ? (' (total ' . rupiah($total) . ')') : '';
        return "Halo {$sapaan}, perkenalkan admin {$brand} 😊\n"
            . "Izin mengingatkan pemesanan {$layanan} ({$rute}) untuk tgl {$tglIndo}{$jamTxt}{$nomTxt} saat ini masih menunggu konfirmasi DP.\n"
            . "Supaya jadwal dan unitnya tetap aman kami kunci untuk Kakak, apakah hari ini bisa dibantu DP-nya? Jika ada perubahan jam/tanggal silakan kabari ya Kak 🙏";
    }

    if ($category === 'h1_confirm') {
        return "Halo {$sapaan}, selamat sore/pagi dari {$brand} 🙏\n"
            . "Izin konfirmasi keberangkatan besok tgl {$tglIndo}{$jamTxt} untuk layanan {$layanan} ({$rute}).\n"
            . "Apakah titik jemput dan jadwalnya masih sesuai, Kak? Nanti info driver/unit akan kami teruskan agar perjalanan lebih nyaman 😊";
    }

    // Default: category === 'cancelled'
    if ($paid > 0) {
        return "Halo {$sapaan}, salam hangat dari {$brand} 😊\n"
            . "Terkait pesanan {$layanan} ({$rute}) tgl {$tglIndo} yang sempat batal kemarin, kalau jadwalnya hanya bergeser, kami bisa bantu atur ulang tanggal atau simpan pembayarannya sebagai deposit untuk pemakaian berikutnya ya Kak.\n"
            . "Kira-kira apakah sudah ada rencana tanggal penggantinya?";
    }

    return "Halo {$sapaan}, apa kabar? Admin {$brand} di sini 😊\n"
        . "Izin follow up rencana perjalanan {$layanan} ({$rute}) untuk tgl {$tglIndo} yang kemarin belum jadi lanjut. Apakah dalam waktu dekat ada rencana berangkat lagi atau butuh opsi unit/jadwal yang lebih pas?\n"
        . "Kalau sudah ada tanggal barunya, kabari ya Kak biar kami bantu cek ketersediaannya 🙏";
}

/**
 * Pastikan baris wa_followups sudah ada (digunakan saat CS menekan Tunda / Tutup / Open Chat).
 */
function wa_followup_upsert_row(
    int $companyId,
    string $bookingType,
    int $bookingId,
    string $category,
    string $status,
    ?string $nextFollowupAt = null,
    ?string $note = null
): int {
    wa_followup_ensure_schema();
    $validCat = in_array($category, ['unpaid_dp', 'cancelled', 'h1_confirm'], true) ? $category : 'cancelled';
    $validSt  = in_array($status, ['pending', 'contacted', 'snoozed', 'recovered', 'dismissed'], true) ? $status : 'pending';
    $contact  = _wa_followup_booking_contact($companyId, $bookingType, $bookingId);
    $paxId    = $contact ? $contact['passenger_id'] : null;
    $phone    = $contact ? $contact['phone'] : '';
    $noteVal  = $note !== null ? substr(trim($note), 0, 255) : null;

    $db = db();
    $st = $db->prepare("INSERT INTO wa_followups
        (company_id, booking_type, booking_id, category, passenger_id, phone, status, next_followup_at, note)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            passenger_id = COALESCE(VALUES(passenger_id), passenger_id),
            phone = IF(VALUES(phone) <> '', VALUES(phone), phone),
            status = VALUES(status),
            next_followup_at = VALUES(next_followup_at),
            note = COALESCE(VALUES(note), note),
            modified_date = NOW()");
    $st->bind_param('isisissss', $companyId, $bookingType, $bookingId, $validCat, $paxId, $phone, $validSt, $nextFollowupAt, $noteVal);
    $st->execute();
    $st->close();

    $q = $db->prepare('SELECT id FROM wa_followups WHERE company_id = ? AND booking_type = ? AND booking_id = ? AND category = ? LIMIT 1');
    $q->bind_param('isis', $companyId, $bookingType, $bookingId, $validCat);
    $q->execute();
    $id = (int) ($q->get_result()->fetch_column() ?: 0);
    $q->close();
    return $id;
}

/**
 * Ambil data antrean 4 tab + hitungan per tab untuk halaman Antrean Follow-Up.
 *
 * @param array{tab?:string,service?:string,q?:string,show_contacted?:bool} $opts
 * @return array{counts:array<string,int>,items:array<int,array<string,mixed>>}
 */
function wa_followup_get_queue(int $companyId, array $opts = []): array
{
    wa_followup_ensure_schema();
    $db = db();

    $activeTab     = (string) ($opts['tab'] ?? 'unpaid_dp');
    $serviceFilter = (string) ($opts['service'] ?? 'all');
    $searchQ       = trim((string) ($opts['q'] ?? ''));
    $showContacted = !empty($opts['show_contacted']);

    $hasTour = _wa_followup_has_tour_table();
    $typesList = $hasTour ? ['rental', 'travel', 'tour'] : ['rental', 'travel'];

    // Ambil semua kandidat aktif dari masing-masing tabel booking (rental/travel/tour)
    // Cukup jendela waktu relevan (unpaid_dp & h1_confirm trip >= today; cancelled changed >= H-30; plus yang ada di wa_followups snoozed)
    $rawItems = [];
    foreach ($typesList as $bt) {
        if ($serviceFilter !== 'all' && $serviceFilter !== $bt) {
            continue;
        }
        if ($bt === 'rental') {
            $sql = "SELECT 'rental' AS booking_type, b.id AS booking_id, b.document_number,
                    b.start_date AS trip_date, b.end_date, b.time AS trip_time,
                    b.total_price, b.total_payment, b.created_date,
                    b.passenger_id, p.name AS passenger_name, p.phone_number,
                    COALESCE(NULLIF(cv.name, ''), 'Rental') AS unit_name,
                    COALESCE(NULLIF(cp1.name, ''), NULLIF(d1.name, ''), b.pickup_address, '') AS from_label,
                    COALESCE(NULLIF(cp2.name, ''), NULLIF(d2.name, ''), b.delivery_address, '') AS to_label,
                    COALESCE((SELECT h.to_status FROM booking_status_history h WHERE h.booking_type = 'rental' AND h.booking_id = b.id ORDER BY h.id DESC LIMIT 1), 'draft') AS current_status,
                    COALESCE((SELECT h.changed_at FROM booking_status_history h WHERE h.booking_type = 'rental' AND h.booking_id = b.id ORDER BY h.id DESC LIMIT 1), b.created_date) AS status_changed_at
                FROM rental_car_bookings b
                LEFT JOIN passengers p ON p.id = b.passenger_id
                LEFT JOIN category_vehicles cv ON cv.id = b.category_vehicle_id
                LEFT JOIN cities cp1 ON cp1.id = b.pickup_point_city_id
                LEFT JOIN cities cp2 ON cp2.id = b.delivery_point_city_id
                LEFT JOIN districts d1 ON d1.id = b.pickup_point_district_id
                LEFT JOIN districts d2 ON d2.id = b.delivery_point_district_id
                WHERE b.company_id = ?
                  AND (b.start_date >= CURDATE() OR b.modified_date >= DATE_SUB(NOW(), INTERVAL 35 DAY) OR b.created_date >= DATE_SUB(NOW(), INTERVAL 35 DAY))";
        } elseif ($bt === 'travel') {
            $sql = "SELECT 'travel' AS booking_type, b.id AS booking_id, b.document_number,
                    b.date AS trip_date, NULL AS end_date, b.time AS trip_time,
                    b.total_price, b.total_payment, b.created_date,
                    b.passenger_id, p.name AS passenger_name, p.phone_number,
                    COALESCE(NULLIF(cv.name, ''), 'Travel') AS unit_name,
                    COALESCE(NULLIF(cp1.name, ''), NULLIF(d1.name, ''), b.pickup_address, '') AS from_label,
                    COALESCE(NULLIF(cp2.name, ''), NULLIF(d2.name, ''), b.delivery_address, '') AS to_label,
                    COALESCE((SELECT h.to_status FROM booking_status_history h WHERE h.booking_type = 'travel' AND h.booking_id = b.id ORDER BY h.id DESC LIMIT 1), 'draft') AS current_status,
                    COALESCE((SELECT h.changed_at FROM booking_status_history h WHERE h.booking_type = 'travel' AND h.booking_id = b.id ORDER BY h.id DESC LIMIT 1), b.created_date) AS status_changed_at
                FROM travel_ticket_bookings b
                LEFT JOIN passengers p ON p.id = b.passenger_id
                LEFT JOIN category_vehicles cv ON cv.id = b.category_vehicle_id
                LEFT JOIN cities cp1 ON cp1.id = b.pickup_point_city_id
                LEFT JOIN cities cp2 ON cp2.id = b.delivery_point_city_id
                LEFT JOIN districts d1 ON d1.id = b.pickup_point_district_id
                LEFT JOIN districts d2 ON d2.id = b.delivery_point_district_id
                WHERE b.company_id = ?
                  AND (b.date >= CURDATE() OR b.modified_date >= DATE_SUB(NOW(), INTERVAL 35 DAY) OR b.created_date >= DATE_SUB(NOW(), INTERVAL 35 DAY))";
        } else {
            $sql = "SELECT 'tour' AS booking_type, b.id AS booking_id, b.document_number,
                    b.date AS trip_date, b.end_date, b.time AS trip_time,
                    b.total_price, b.total_payment, b.created_date,
                    b.passenger_id, p.name AS passenger_name, p.phone_number,
                    tp.name AS unit_name,
                    COALESCE(NULLIF(b.meeting_point, ''), 'Start Point') AS from_label,
                    COALESCE(NULLIF(tp.destination, ''), tp.name) AS to_label,
                    COALESCE((SELECT h.to_status FROM booking_status_history h WHERE h.booking_type = 'tour' AND h.booking_id = b.id ORDER BY h.id DESC LIMIT 1), 'draft') AS current_status,
                    COALESCE((SELECT h.changed_at FROM booking_status_history h WHERE h.booking_type = 'tour' AND h.booking_id = b.id ORDER BY h.id DESC LIMIT 1), b.created_date) AS status_changed_at
                FROM tour_bookings b
                JOIN tour_packages tp ON tp.id = b.package_id
                LEFT JOIN passengers p ON p.id = b.passenger_id
                WHERE b.company_id = ?
                  AND (b.date >= CURDATE() OR b.modified_date >= DATE_SUB(NOW(), INTERVAL 35 DAY) OR b.created_date >= DATE_SUB(NOW(), INTERVAL 35 DAY))";
        }

        $st = $db->prepare($sql);
        $st->bind_param('i', $companyId);
        $st->execute();
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $rawItems[] = $r;
        }
        $st->close();
    }

    // Ambil seluruh state wa_followups untuk company ini
    $wfMap = [];
    $stWf = $db->prepare("SELECT wf.*, u.full_name AS contacted_by_name
        FROM wa_followups wf
        LEFT JOIN users u ON u.id = wf.contacted_by
        WHERE wf.company_id = ?
          AND (wf.created_date >= DATE_SUB(NOW(), INTERVAL 60 DAY) OR wf.status = 'snoozed')");
    $stWf->bind_param('i', $companyId);
    $stWf->execute();
    foreach ($stWf->get_result()->fetch_all(MYSQLI_ASSOC) as $wf) {
        $key = $wf['booking_type'] . ':' . $wf['booking_id'] . ':' . $wf['category'];
        $wfMap[$key] = $wf;
    }
    $stWf->close();

    // Ambil waktu outbound WA terakhir per passenger_id dan phone (untuk tanda "Sudah chat 24 jam terakhir" pada H-1)
    $waLastOutByPax   = [];
    $waLastOutByPhone = [];
    $waConvByKey      = [];
    $stConv = $db->prepare('SELECT id, passenger_id, phone, last_outbound_at FROM wa_conversations WHERE company_id = ? AND is_group = 0');
    $stConv->bind_param('i', $companyId);
    $stConv->execute();
    foreach ($stConv->get_result()->fetch_all(MYSQLI_ASSOC) as $cv) {
        $lo = (string) ($cv['last_outbound_at'] ?? '');
        $pidCv = (int) ($cv['passenger_id'] ?? 0);
        $phCv  = trim((string) ($cv['phone'] ?? ''));
        if ($pidCv > 0) {
            if (!isset($waLastOutByPax[$pidCv]) || $lo > $waLastOutByPax[$pidCv]) {
                $waLastOutByPax[$pidCv] = $lo;
            }
            $waConvByKey['p:' . $pidCv] = (int) $cv['id'];
        }
        if ($phCv !== '') {
            if (!isset($waLastOutByPhone[$phCv]) || $lo > $waLastOutByPhone[$phCv]) {
                $waLastOutByPhone[$phCv] = $lo;
            }
            $waConvByKey['t:' . $phCv] = (int) $cv['id'];
        }
    }
    $stConv->close();

    // Indeks booking aktif per passenger_id untuk cek otomatis "sudah re-booking setelah cancel"
    $latestActiveByPax = [];
    foreach ($rawItems as $r) {
        $stStr = (string) ($r['current_status'] ?? 'draft');
        $pid   = (int) ($r['passenger_id'] ?? 0);
        if ($pid > 0 && $stStr !== 'cancelled') {
            $cTs = strtotime((string) ($r['created_date'] ?? '')) ?: 0;
            if (!isset($latestActiveByPax[$pid]) || $cTs > $latestActiveByPax[$pid]) {
                $latestActiveByPax[$pid] = $cTs;
            }
        }
    }

    $todayStr    = date('Y-m-d');
    $tomorrowStr = date('Y-m-d', strtotime('+1 day'));
    $nowTs       = time();
    $cutoff2h    = $nowTs - 7200;
    $cutoff30d   = $nowTs - (30 * 86400);
    $cutoff24h   = $nowTs - 86400;

    $buckets = [
        'unpaid_dp'  => [],
        'cancelled'  => [],
        'h1_confirm' => [],
        'snoozed'    => [],
    ];
    $seenSnoozed = [];

    foreach ($rawItems as $r) {
        $bt        = (string) $r['booking_type'];
        $bid       = (int) $r['booking_id'];
        $curStatus = (string) ($r['current_status'] ?? 'draft');
        $tripDate  = (string) ($r['trip_date'] ?? '');
        $createdTs = strtotime((string) ($r['created_date'] ?? '')) ?: 0;
        $changedTs = strtotime((string) ($r['status_changed_at'] ?? $r['created_date'] ?? '')) ?: $createdTs;
        $price     = (float) ($r['total_price'] ?? 0);
        $paid      = (float) ($r['total_payment'] ?? 0);
        $paxId     = (int) ($r['passenger_id'] ?? 0);

        $rawPhone = (string) ($r['phone_number'] ?? '');
        $normPh   = normalize_phone_62($rawPhone);
        $phone62  = $normPh !== null ? $normPh : (string) preg_replace('/\D+/', '', $rawPhone);

        // Filter pencarian teks (jika diisi)
        if ($searchQ !== '') {
            $haystack = strtolower(
                ($r['passenger_name'] ?? '') . ' ' . $rawPhone . ' ' . $phone62 . ' '
                . ($r['document_number'] ?? '') . ' ' . ($r['from_label'] ?? '') . ' ' . ($r['to_label'] ?? '') . ' ' . ($r['unit_name'] ?? '')
            );
            if (!str_contains($haystack, strtolower($searchQ))) {
                continue;
            }
        }

        $r['phone_62']        = $phone62;
        $r['route_label']     = _wa_followup_format_route_label($r);
        $r['service_label']   = wa_followup_service_label($bt);
        $r['detail_href']     = wa_followup_booking_detail_href($bt, $bid);
        $r['existing_conv_id'] = ($paxId > 0 && isset($waConvByKey['p:' . $paxId]))
            ? $waConvByKey['p:' . $paxId]
            : ($phone62 !== '' && isset($waConvByKey['t:' . $phone62]) ? $waConvByKey['t:' . $phone62] : 0);

        $lastOutStr = '';
        if ($paxId > 0 && !empty($waLastOutByPax[$paxId])) {
            $lastOutStr = $waLastOutByPax[$paxId];
        }
        if ($phone62 !== '' && !empty($waLastOutByPhone[$phone62]) && $waLastOutByPhone[$phone62] > $lastOutStr) {
            $lastOutStr = $waLastOutByPhone[$phone62];
        }
        $lastOutTs = $lastOutStr !== '' ? (strtotime($lastOutStr) ?: 0) : 0;
        $r['already_chatted_24h'] = ($lastOutTs >= $cutoff24h);

        $categoriesForRow = [];
        if (in_array($curStatus, ['draft', 'scheduled', 'rescheduled'], true)) {
            if ($paid <= 0.001 && $price > 0 && $createdTs <= $cutoff2h && $tripDate >= $todayStr) {
                $categoriesForRow[] = 'unpaid_dp';
            }
            if ($tripDate === $tomorrowStr) {
                $categoriesForRow[] = 'h1_confirm';
            }
        } elseif ($curStatus === 'cancelled') {
            $hasNewerActive = ($paxId > 0 && isset($latestActiveByPax[$paxId]) && $latestActiveByPax[$paxId] > $changedTs);
            if ($changedTs >= $cutoff30d && !$hasNewerActive) {
                $categoriesForRow[] = 'cancelled';
            }
        }

        foreach ($categoriesForRow as $cat) {
            $wfKey = $bt . ':' . $bid . ':' . $cat;
            $wf    = $wfMap[$wfKey] ?? null;
            $wfSt  = (string) ($wf['status'] ?? 'pending');

            if (in_array($wfSt, ['dismissed', 'recovered'], true)) {
                continue;
            }

            $nextAtStr = (string) ($wf['next_followup_at'] ?? '');
            $nextTs    = $nextAtStr !== '' ? (strtotime($nextAtStr) ?: 0) : 0;

            $entry = $r;
            $entry['category']          = $cat;
            $entry['followup_id']       = (int) ($wf['id'] ?? 0);
            $entry['followup_status']   = $wfSt;
            $entry['contact_count']     = (int) ($wf['contact_count'] ?? 0);
            $entry['last_contacted_at'] = $wf['last_contacted_at'] ?? null;
            $entry['contacted_by_name'] = $wf['contacted_by_name'] ?? null;
            $entry['next_followup_at']  = $nextAtStr !== '' ? $nextAtStr : null;
            $entry['note']              = $wf['note'] ?? null;
            $entry['had_dp']            = ($paid > 0.001);
            $entry['age_hours']         = max(0, (int) floor(($nowTs - ($cat === 'cancelled' ? $changedTs : $createdTs)) / 3600));
            $entry['sort_ts']           = $cat === 'cancelled' ? $changedTs : $createdTs;

            if ($wfSt === 'snoozed') {
                $entry['is_due'] = ($nextTs === 0 || $nextTs <= $nowTs);
                $buckets['snoozed'][] = $entry;
                $seenSnoozed[$wfKey] = true;
                if (!$entry['is_due']) {
                    continue;
                }
            }

            if (!$showContacted && $wfSt === 'contacted') {
                continue;
            }

            $buckets[$cat][] = $entry;
        }
    }

    // Pastikan seluruh item berstatus 'snoozed' di wa_followups tetap tampil di tab Ditunda meski sudah lewat window tanggal
    foreach ($wfMap as $wfKey => $wf) {
        if (($wf['status'] ?? '') !== 'snoozed' || isset($seenSnoozed[$wfKey])) {
            continue;
        }
        $bt = (string) $wf['booking_type'];
        if ($serviceFilter !== 'all' && $serviceFilter !== $bt) {
            continue;
        }
        $summary = wa_followup_fetch_booking_summary($companyId, $bt, (int) $wf['booking_id']);
        if (!$summary) {
            continue;
        }
        if (($summary['current_status'] ?? '') === 'done') {
            continue;
        }
        if ($searchQ !== '') {
            $haystack = strtolower(
                ($summary['passenger_name'] ?? '') . ' ' . ($summary['phone_number'] ?? '') . ' '
                . ($summary['document_number'] ?? '') . ' ' . ($summary['route_label'] ?? '')
            );
            if (!str_contains($haystack, strtolower($searchQ))) {
                continue;
            }
        }
        $nextAtStr = (string) ($wf['next_followup_at'] ?? '');
        $nextTs    = $nextAtStr !== '' ? (strtotime($nextAtStr) ?: 0) : 0;
        $summary['category']          = (string) $wf['category'];
        $summary['followup_id']       = (int) $wf['id'];
        $summary['followup_status']   = 'snoozed';
        $summary['contact_count']     = (int) ($wf['contact_count'] ?? 0);
        $summary['last_contacted_at'] = $wf['last_contacted_at'] ?? null;
        $summary['contacted_by_name'] = $wf['contacted_by_name'] ?? null;
        $summary['next_followup_at']  = $nextAtStr !== '' ? $nextAtStr : null;
        $summary['note']              = $wf['note'] ?? null;
        $summary['had_dp']            = ((float) ($summary['total_payment'] ?? 0) > 0.001);
        $summary['service_label']     = wa_followup_service_label($bt);
        $summary['detail_href']       = wa_followup_booking_detail_href($bt, (int) $wf['booking_id']);
        $summary['is_due']            = ($nextTs === 0 || $nextTs <= $nowTs);
        $summary['already_chatted_24h'] = false;
        $summary['existing_conv_id']  = 0;
        $summary['age_hours']         = 0;
        $summary['sort_ts']           = $nextTs;
        $buckets['snoozed'][] = $summary;
    }

    // Pengurutan masing-masing bucket
    usort($buckets['unpaid_dp'], static fn ($a, $b) => strcmp((string) $a['trip_date'], (string) $b['trip_date']) ?: ($b['sort_ts'] <=> $a['sort_ts']));
    usort($buckets['cancelled'], static fn ($a, $b) => $b['sort_ts'] <=> $a['sort_ts']);
    usort($buckets['h1_confirm'], static fn ($a, $b) => strcmp((string) ($a['trip_time'] ?? ''), (string) ($b['trip_time'] ?? '')));
    usort($buckets['snoozed'], static fn ($a, $b) => strcmp((string) ($a['next_followup_at'] ?? ''), (string) ($b['next_followup_at'] ?? '')));

    $tab = isset($buckets[$activeTab]) ? $activeTab : 'unpaid_dp';
    return [
        'counts' => [
            'unpaid_dp'  => count($buckets['unpaid_dp']),
            'cancelled'  => count($buckets['cancelled']),
            'h1_confirm' => count($buckets['h1_confirm']),
            'snoozed'    => count($buckets['snoozed']),
        ],
        'items' => $buckets[$tab],
    ];
}

/**
 * Hitung 4 metrik Owner untuk halaman Antrean Follow-Up.
 */
function wa_followup_metrics(int $companyId, string $from, string $to): array
{
    wa_followup_ensure_schema();
    $db = db();
    $fromDt = $from . ' 00:00:00';
    $toDt   = $to . ' 23:59:59';

    // 1. Belum DP Aktif saat ini
    $unpaidQueue = wa_followup_get_queue($companyId, ['tab' => 'unpaid_dp', 'show_contacted' => true]);
    $unpaidCount = count($unpaidQueue['items']);
    $unpaidValue = 0.0;
    foreach ($unpaidQueue['items'] as $uItem) {
        $unpaidValue += (float) ($uItem['total_price'] ?? 0);
    }

    // 2. Total Cancel pada periode ($from..$to) dari booking_status_history
    $hasTour = _wa_followup_has_tour_table();
    $tourPriceSql = $hasTour
        ? "WHEN 'tour' THEN COALESCE((SELECT tb.total_price FROM tour_bookings tb WHERE tb.id = sub.booking_id AND tb.company_id = ?), 0)"
        : '';

    $sqlCancel = "SELECT sub.booking_type, sub.booking_id,
            CASE sub.booking_type
                WHEN 'rental' THEN COALESCE((SELECT r.total_price FROM rental_car_bookings r WHERE r.id = sub.booking_id AND r.company_id = ?), 0)
                WHEN 'travel' THEN COALESCE((SELECT t.total_price FROM travel_ticket_bookings t WHERE t.id = sub.booking_id AND t.company_id = ?), 0)
                {$tourPriceSql}
                ELSE 0
            END AS total_price
        FROM (
            SELECT booking_type, booking_id
            FROM booking_status_history
            WHERE company_id = ? AND to_status = 'cancelled' AND changed_at BETWEEN ? AND ?
            GROUP BY booking_type, booking_id
        ) sub";
    $stCan = $db->prepare($sqlCancel);
    if ($hasTour) {
        $stCan->bind_param('iiiiss', $companyId, $companyId, $companyId, $companyId, $fromDt, $toDt);
    } else {
        $stCan->bind_param('iiiss', $companyId, $companyId, $companyId, $fromDt, $toDt);
    }
    $stCan->execute();
    $cancelRows = $stCan->get_result()->fetch_all(MYSQLI_ASSOC);
    $stCan->close();

    $cancelCount = count($cancelRows);
    $cancelValue = 0.0;
    $cancelKeys  = [];
    foreach ($cancelRows as $cr) {
        $cancelValue += (float) ($cr['total_price'] ?? 0);
        $cancelKeys[$cr['booking_type'] . ':' . $cr['booking_id']] = true;
    }

    // 3. Sudah Di-Follow Up CS
    $stTouch = $db->prepare("SELECT booking_type, booking_id, category, contact_count, last_contacted_at
        FROM wa_followups
        WHERE company_id = ? AND contact_count > 0");
    $stTouch->bind_param('i', $companyId);
    $stTouch->execute();
    $touchRows = $stTouch->get_result()->fetch_all(MYSQLI_ASSOC);
    $stTouch->close();

    $cancelContacted = 0;
    $totalContactsInPeriod = 0;
    foreach ($touchRows as $tr) {
        $k = $tr['booking_type'] . ':' . $tr['booking_id'];
        if ($tr['category'] === 'cancelled' && isset($cancelKeys[$k])) {
            $cancelContacted++;
        }
        $lc = (string) ($tr['last_contacted_at'] ?? '');
        if ($lc !== '' && $lc >= $fromDt && $lc <= $toDt) {
            $totalContactsInPeriod++;
        }
    }
    $contactedPct = $cancelCount > 0 ? round(($cancelContacted / $cancelCount) * 100, 1) : 0.0;

    // 4. Berhasil Balik (Recovered) pada periode ($from..$to)
    $stRec = $db->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(recovered_amount), 0) AS val
        FROM wa_followups
        WHERE company_id = ? AND status = 'recovered' AND recovered_at BETWEEN ? AND ?");
    $stRec->bind_param('iss', $companyId, $fromDt, $toDt);
    $stRec->execute();
    $recRow = $stRec->get_result()->fetch_assoc() ?: ['cnt' => 0, 'val' => 0];
    $stRec->close();

    return [
        'unpaid_count'        => $unpaidCount,
        'unpaid_value'        => round($unpaidValue, 2),
        'cancel_count'        => $cancelCount,
        'cancel_value'        => round($cancelValue, 2),
        'cancel_contacted'    => $cancelContacted,
        'contacted_in_period' => $totalContactsInPeriod,
        'contacted_pct'       => $contactedPct,
        'recovered_count'     => (int) ($recRow['cnt'] ?? 0),
        'recovered_value'     => round((float) ($recRow['val'] ?? 0), 2),
    ];
}
