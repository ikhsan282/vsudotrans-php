<?php
/**
 * Booking service (travel & rental): transaksi booking + invoice otomatis,
 * premi, status, reschedule/cancel, penugasan driver.
 *
 * booking_type: 'travel' | 'rental'. Status kini = to_status terakhir di
 * booking_status_history (skema tidak punya kolom status).
 */
require_once __DIR__ . '/booking.php';
require_once __DIR__ . '/finance_sync.php';

function booking_prefix(string $type): string
{
    return match ($type) {
        'rental' => 'RNT',
        'tour'   => 'WST',
        default  => 'TRV',
    };
}

function booking_table(string $type): string
{
    if (!in_array($type, ['travel', 'rental', 'tour'], true)) {
        throw new InvalidArgumentException('booking_type tidak dikenal');
    }
    return match ($type) {
        'rental' => 'rental_car_bookings',
        'tour'   => 'tour_bookings',
        default  => 'travel_ticket_bookings',
    };
}

/**
 * Deteksi tipe booking ('rental' | 'travel' | 'tour') berdasarkan nomor dokumen.
 * Mendukung format numerik ERP (10000720261110) maupun prefix legacy (RNT-/TRV-/WST-).
 */
function booking_resolve_type_by_doc(string $no, string $company_code = ''): string
{
    $no = strtoupper(trim($no));
    if (str_starts_with($no, 'RNT-')) {
        return 'rental';
    }
    if (str_starts_with($no, 'WST-')) {
        return 'tour';
    }
    if (str_starts_with($no, 'TRV-')) {
        return 'travel';
    }
    $db = db();
    $tables = ['rental' => 'rental_car_bookings', 'travel' => 'travel_ticket_bookings'];
    $chkTour = $db->query("SHOW TABLES LIKE 'tour_bookings'");
    if ($chkTour && $chkTour->num_rows > 0) {
        $tables['tour'] = 'tour_bookings';
    }
    if ($chkTour) {
        $chkTour->close();
    }
    foreach ($tables as $t => $tbl) {
        if ($company_code !== '') {
            $st = $db->prepare("SELECT 1 FROM {$tbl} b JOIN companies c ON c.id = b.company_id WHERE b.document_number = ? AND c.code = ? LIMIT 1");
            $st->bind_param('ss', $no, $company_code);
        } else {
            $st = $db->prepare("SELECT 1 FROM {$tbl} WHERE document_number = ? LIMIT 1");
            $st->bind_param('s', $no);
        }
        $st->execute();
        $found = $st->get_result()->num_rows > 0;
        $st->close();
        if ($found) {
            return $t;
        }
    }
    return 'travel';
}

/**
 * Nomor dokumen numerik unik (12 digit: 4 digit urutan mulai 1001 + YYYYMMDD),
 * contoh: 100120261113. Dicek agar unik di tabel travel, rental, maupun wisata.
 */
function booking_unique_doc(string $type, int $company_id, ?string $date = null): string
{
    booking_table($type);
    $db = db();
    $hasTour = false;
    $chkTour = $db->query("SHOW TABLES LIKE 'tour_bookings'");
    if ($chkTour && $chkTour->num_rows > 0) {
        $hasTour = true;
    }
    if ($chkTour) {
        $chkTour->close();
    }

    $tourUnion = $hasTour
        ? " UNION ALL
            SELECT CAST(LEFT(document_number, 4) AS UNSIGNED) AS seq
              FROM tour_bookings
             WHERE company_id = ?
               AND CHAR_LENGTH(document_number) = 12
               AND document_number BETWEEN '000000000000' AND '999999999999'
               AND document_number REGEXP '^[0-9]{12}$'"
        : '';

    $stMax = $db->prepare(
        "SELECT COALESCE(MAX(seq), 1000) AS max_seq FROM (
            SELECT CAST(LEFT(document_number, 4) AS UNSIGNED) AS seq
              FROM rental_car_bookings
             WHERE company_id = ?
               AND CHAR_LENGTH(document_number) = 12
               AND document_number BETWEEN '000000000000' AND '999999999999'
               AND document_number REGEXP '^[0-9]{12}$'
            UNION ALL
            SELECT CAST(LEFT(document_number, 4) AS UNSIGNED) AS seq
              FROM travel_ticket_bookings
             WHERE company_id = ?
               AND CHAR_LENGTH(document_number) = 12
               AND document_number BETWEEN '000000000000' AND '999999999999'
               AND document_number REGEXP '^[0-9]{12}$'{$tourUnion}
        ) u"
    );
    if ($hasTour) {
        $stMax->bind_param('iii', $company_id, $company_id, $company_id);
    } else {
        $stMax->bind_param('ii', $company_id, $company_id);
    }
    $stMax->execute();
    $maxSeq = (int) ($stMax->get_result()->fetch_assoc()['max_seq'] ?? 1000);
    $stMax->close();

    $baseSeq = max(1000, $maxSeq) + 1;
    $tourCheckSql = $hasTour ? ' UNION ALL SELECT 1 FROM tour_bookings WHERE document_number = ?' : '';

    for ($i = 0; $i < 200; $i++) {
        $doc = booking_numeric_doc_number($baseSeq + $i, $date);
        $st = $db->prepare(
            "SELECT 1 FROM rental_car_bookings WHERE document_number = ?
             UNION ALL
             SELECT 1 FROM travel_ticket_bookings WHERE document_number = ?
             UNION ALL
             SELECT 1 FROM invoices WHERE document_number = ?{$tourCheckSql}
             LIMIT 1"
        );
        if ($hasTour) {
            $st->bind_param('ssss', $doc, $doc, $doc, $doc);
        } else {
            $st->bind_param('sss', $doc, $doc, $doc);
        }
        $st->execute();
        $exists = $st->get_result()->num_rows > 0;
        $st->close();
        if (!$exists) {
            return $doc;
        }
    }
    throw new RuntimeException('Gagal membuat nomor dokumen unik.');
}

/** Status terkini booking (history terakhir; default 'draft'). */
function booking_current_status(string $type, int $booking_id): string
{
    $st = db()->prepare('SELECT to_status FROM booking_status_history
        WHERE booking_type = ? AND booking_id = ? ORDER BY id DESC LIMIT 1');
    $st->bind_param('si', $type, $booking_id);
    $st->execute();
    $s = $st->get_result()->fetch_column();
    $st->close();
    return $s ?: 'draft';
}

/** Tanggal efektif perjalanan / mulai sewa booking (untuk cek Tutup Buku Bulanan). */
function booking_trip_date(string $type, int $booking_id, int $company_id): ?string
{
    $table = booking_table($type);
    $col   = $type === 'rental' ? 'COALESCE(start_date, `date`)' : '`date`';
    $st    = db()->prepare("SELECT {$col} FROM {$table} WHERE id = ? AND company_id = ? LIMIT 1");
    $st->bind_param('ii', $booking_id, $company_id);
    $st->execute();
    $val = $st->get_result()->fetch_column();
    $st->close();
    return $val ? substr((string) $val, 0, 10) : null;
}

/** Kembalikan ID transaksi pengeluaran komisi pertama bila ada baris komisi booking yang sudah dicairkan. */
function booking_paid_commission_tx_id(string $type, int $booking_id, int $company_id): int
{
    finance_ensure_schema();
    $st = db()->prepare("SELECT commission_cash_tx_id FROM booking_cost_lines
        WHERE booking_type = ? AND booking_id = ? AND company_id = ?
          AND cost_type <> 'payment' AND commission_cash_tx_id IS NOT NULL AND commission_cash_tx_id > 0
        ORDER BY id ASC LIMIT 1");
    $st->bind_param('sii', $type, $booking_id, $company_id);
    $st->execute();
    $txId = (int) $st->get_result()->fetch_column();
    $st->close();
    return $txId;
}

/** Pajak perusahaan (%). Belum ada kolom -> default 0. */
function booking_tax_percent(int $company_id): float
{
    // ponytail: tambah kolom tax_percent di companies bila pajak per perusahaan diperlukan
    return 0.0;
}

/** Nomor invoice urut dari document_sequences (doc_type 'INV'), FOR UPDATE. */
function invoice_next_no(int $company_id): string
{
    $db = db();
    // Pastikan baris ada lebih dulu (race-safe), lalu kunci baris untuk urutan.
    $st = $db->prepare("INSERT INTO document_sequences (company_id, doc_type, last_no) VALUES (?, 'INV', 0)
        ON DUPLICATE KEY UPDATE id = id");
    $st->bind_param('i', $company_id);
    $st->execute();
    $st->close();

    $st = $db->prepare("SELECT id, last_no FROM document_sequences
        WHERE company_id = ? AND doc_type = 'INV' FOR UPDATE");
    $st->bind_param('i', $company_id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();

    $next = (int) $row['last_no'] + 1;
    $st = $db->prepare('UPDATE document_sequences SET last_no = ?, modified_date = NOW() WHERE id = ?');
    $st->bind_param('ii', $next, $row['id']);
    $st->execute();
    $st->close();
    return 'INV/' . date('Y') . '/' . str_pad((string) $next, 6, '0', STR_PAD_LEFT);
}

/** Salin Peraturan Komisi Karyawan (untuk rental) atau premi_configs kategori -> booking_cost_lines (snapshot). */
function booking_copy_premi(
    string $type,
    int $booking_id,
    int $company_id,
    ?int $category_vehicle_id,
    float $total_price = 0.0,
    float $trip = 1.0,
    ?string $start_date = null,
    float $existing_bbm = 0.0,
    ?string $user = null
): void {
    if ($category_vehicle_id === null || $category_vehicle_id <= 0) {
        return;
    }
    $db = db();

    if ($type === 'rental') {
        require_once __DIR__ . '/regulation_service.php';
        $reg = regulation_match($company_id, $category_vehicle_id, $trip, $start_date);
        if ($reg && !empty($reg['details'])) {
            $calc = regulation_calculate($reg, $total_price);
            $ins = $db->prepare(
                "INSERT INTO booking_cost_lines
                    (company_id, booking_type, booking_id, cost_type, description, amount, premi_type, premi_value, premi_amount, created_user)
                 VALUES (?, 'rental', ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            foreach ($calc['crew_rows'] as $cr) {
                $ctype  = (string) $cr['type'];
                $desc   = $ctype;
                $amt    = (float) $cr['amount'];
                $ptype  = strcasecmp((string) $cr['calc_type'], 'Persentase') === 0 ? 'persen' : 'nominal';
                $pval   = (float) $cr['raw_value'];
                $ins->bind_param('iissdsdds', $company_id, $booking_id, $ctype, $desc, $amt, $ptype, $pval, $amt, $user);
                $ins->execute();
            }
            $ins->close();

            $finalBbm = $existing_bbm > 0 ? $existing_bbm : (float) $calc['bbm'];
            $totalOp  = round($finalBbm + (float) $calc['total_crew'], 2);
            $up = $db->prepare('UPDATE rental_car_bookings SET bbm = ?, total_operational_cost = ? WHERE id = ? AND company_id = ?');
            $up->bind_param('ddii', $finalBbm, $totalOp, $booking_id, $company_id);
            $up->execute();
            $up->close();
            return;
        }
    }

    $st = $db->prepare('SELECT cost_type, premi_type, premi_value, note FROM premi_configs
        WHERE company_id = ? AND category_vehicle_id = ? AND is_active = 1');
    $st->bind_param('ii', $company_id, $category_vehicle_id);
    $st->execute();
    $configs = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $ins = $db->prepare('INSERT INTO booking_cost_lines
        (company_id, booking_type, booking_id, cost_type, description, amount, premi_type, premi_value, premi_amount)
        VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?)');
    foreach ($configs as $c) {
        $value = (float) $c['premi_value'];
        $premi_amount = $c['premi_type'] === 'persen' ? 0.0 : $value;
        $ins->bind_param('isisssdd', $company_id, $type, $booking_id, $c['cost_type'], $c['note'],
            $c['premi_type'], $value, $premi_amount);
        $ins->execute();
    }
    $ins->close();
}

function booking_insert_history(string $type, int $booking_id, int $company_id, ?string $from, string $to, ?string $reason, ?string $user): void
{
    $st = db()->prepare('INSERT INTO booking_status_history
        (company_id, booking_type, booking_id, from_status, to_status, reason, changed_by)
        VALUES (?, ?, ?, ?, ?, ?, ?)');
    $st->bind_param('isissss', $company_id, $type, $booking_id, $from, $to, $reason, $user);
    $st->execute();
    $st->close();
}

/** Insert invoice; dipanggil DI DALAM transaksi booking_create. */
function invoice_issue(int $company_id, string $type, int $booking_id, ?int $branch_id, string $doc, float $total_price, ?string $user): int
{
    $invoice_no = invoice_next_no($company_id);
    $tax_percent = booking_tax_percent($company_id);
    $subtotal = $total_price;
    $tax_amount = round($subtotal * $tax_percent / 100, 2);
    $total = $subtotal + $tax_amount;

    $st = db()->prepare("INSERT INTO invoices
        (company_id, branch_id, booking_type, booking_id, invoice_no, document_number,
         status, subtotal, tax_percent, tax_amount, total, issued_at, created_user)
        VALUES (?, ?, ?, ?, ?, ?, 'issued', ?, ?, ?, ?, NOW(), ?)");
    $st->bind_param('iisissdddds', $company_id, $branch_id, $type, $booking_id, $invoice_no, $doc,
        $subtotal, $tax_percent, $tax_amount, $total, $user);
    $st->execute();
    $id = (int) $st->insert_id;
    $st->close();
    return $id;
}

/**
 * Buat booking + history 'draft' + premi + invoice otomatis, SATU transaksi.
 * $data sudah discope pemanggil (company_id dari active_company_id()).
 *
 * @return array{id:int, document_number:string, invoice_id:int}
 */
function booking_create(string $type, array $data): array
{
    $db = db();
    $table = booking_table($type);
    $company_id = (int) $data['company_id'];
    $doc_date = (string) ($type === 'rental'
        ? ($data['start_date'] ?? $data['date'] ?? date('Y-m-d'))
        : ($data['date'] ?? date('Y-m-d')));
    finance_assert_unlocked($company_id, $doc_date, 'Pemesanan baru');
    $doc = booking_unique_doc($type, $company_id, $doc_date);

    $db->begin_transaction();
    try {
        // Kolom wajib beda per tipe: rental butuh rentang tanggal & trip, keduanya NOT NULL.
        if ($type === 'rental') {
            foreach (['start_date', 'end_date'] as $k) {
                if (empty($data[$k])) {
                    throw new InvalidArgumentException("Rental wajib $k.");
                }
            }
            $st = $db->prepare("INSERT INTO rental_car_bookings
                (company_id, branch_id, document_number, date, time, start_date, end_date, trip,
                 pickup_address, pickup_point_province_id, pickup_point_city_id, pickup_point_district_id,
                 delivery_address, delivery_point_province_id, delivery_point_city_id, delivery_point_district_id,
                 bbm, total_price, category_vehicle_id, vehicle_id, passenger_id, note, created_user)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
            $trip  = (float) ($data['trip'] ?? 0);
            $bbm   = (float) ($data['bbm'] ?? 0);
            $pProv = !empty($data['pickup_point_province_id']) ? (int) $data['pickup_point_province_id'] : null;
            $dProv = !empty($data['delivery_point_province_id']) ? (int) $data['delivery_point_province_id'] : null;
            $st->bind_param('iisssssdsiiisiiiddiiiss',
                $company_id, $data['branch_id'], $doc, $data['date'], $data['time'],
                $data['start_date'], $data['end_date'], $trip,
                $data['pickup_address'], $pProv, $data['pickup_point_city_id'], $data['pickup_point_district_id'],
                $data['delivery_address'], $dProv, $data['delivery_point_city_id'], $data['delivery_point_district_id'],
                $bbm, $data['total_price'], $data['category_vehicle_id'], $data['vehicle_id'],
                $data['passenger_id'], $data['note'], $data['created_user']);
        } else {
            travel_qty_ensure_schema();
            $itemQty = max(1, min(999, (int) ($data['item_qty'] ?? 1)));
            $st = $db->prepare("INSERT INTO travel_ticket_bookings
                (company_id, branch_id, document_number, date, time,
                 pickup_address, pickup_point_city_id, pickup_point_district_id,
                 delivery_address, delivery_point_city_id, delivery_point_district_id,
                 total_price, category_vehicle_id, vehicle_id, passenger_id, item_qty, note, created_user)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
            $st->bind_param('iissssiisiidiiiiss',
                $company_id, $data['branch_id'], $doc, $data['date'], $data['time'],
                $data['pickup_address'], $data['pickup_point_city_id'], $data['pickup_point_district_id'],
                $data['delivery_address'], $data['delivery_point_city_id'], $data['delivery_point_district_id'],
                $data['total_price'], $data['category_vehicle_id'], $data['vehicle_id'],
                $data['passenger_id'], $itemQty, $data['note'], $data['created_user']);
        }
        $st->execute();
        $booking_id = (int) $db->insert_id;
        $st->close();

        booking_insert_history($type, $booking_id, $company_id, null, 'draft', null, $data['created_user']);
        booking_copy_premi(
            $type,
            $booking_id,
            $company_id,
            !empty($data['category_vehicle_id']) ? (int) $data['category_vehicle_id'] : null,
            (float) ($data['total_price'] ?? 0),
            (float) ($data['trip'] ?? 1),
            (string) ($data['start_date'] ?? $data['date'] ?? date('Y-m-d')),
            (float) ($data['bbm'] ?? 0),
            $data['created_user'] ?? null
        );
        if ($type === 'rental') {
            finance_sync_booking_bbm_to_cash($booking_id, $company_id, $data['created_user'] ?? null);
        }
        // Penumpang: daftar lengkap (opsional) + primary = passenger_id booking.
        $pids = $data['passenger_ids'] ?? [];
        if (!$pids) {
            $pids = [(int) $data['passenger_id']];
        }
        booking_passengers_set($type, $booking_id, $company_id, $pids, (int) $data['passenger_id'], $data['created_user']);
        $invoice_id = invoice_issue($company_id, $type, $booking_id, $data['branch_id'], $doc,
            (float) $data['total_price'], $data['created_user']);

        $db->commit();
    } catch (Throwable $ex) {
        $db->rollback();
        throw $ex;
    }
    try {
        require_once __DIR__ . '/wa_followup_service.php';
        wa_followup_on_booking_active($company_id, $type, $booking_id, (float) ($data['total_price'] ?? 0));
    } catch (Throwable $e) {
        error_log('[wa_followup] booking_create hook: ' . $e->getMessage());
    }
    return ['id' => $booking_id, 'document_number' => $doc, 'invoice_id' => $invoice_id];
}

/** Ubah status booking secara fleksibel (Opsi 2); catat history & sinkronkan invoice/penugasan. */
function booking_change_status(string $type, int $booking_id, int $company_id, string $to, ?string $reason, ?string $user): void
{
    if (!booking_status_valid($to)) {
        throw new RuntimeException("Status pemesanan tidak valid: {$to}.");
    }
    $from = booking_current_status($type, $booking_id);
    if ($from === $to) {
        return;
    }

    $tripDate = booking_trip_date($type, $booking_id, $company_id);
    if ($tripDate !== '') {
        finance_assert_unlocked($company_id, $tripDate, 'Perubahan status pemesanan');
    }
    if ($to === 'cancelled') {
        $paidTxId = booking_paid_commission_tx_id($type, $booking_id, $company_id);
        if ($paidTxId > 0) {
            throw new RuntimeException(
                "Booking tidak dapat dibatalkan karena komisi sopir/kru sudah dicairkan di Pengeluaran (#{$paidTxId}). Hapus dulu transaksi Pengeluaran komisi tersebut."
            );
        }
        $stLockPay = db()->prepare(
            "SELECT DISTINCT ct.date
               FROM cash_transactions ct
               JOIN booking_cost_lines bcl
                 ON ct.source_type = 'booking_payment' AND ct.source_id = bcl.id
              WHERE bcl.booking_type = ? AND bcl.booking_id = ? AND bcl.company_id = ? AND ct.company_id = ?"
        );
        $stLockPay->bind_param('siii', $type, $booking_id, $company_id, $company_id);
        $stLockPay->execute();
        $payDates = $stLockPay->get_result()->fetch_all(MYSQLI_ASSOC);
        $stLockPay->close();
        foreach ($payDates as $pd) {
            if (!empty($pd['date'])) {
                finance_assert_unlocked($company_id, (string) $pd['date'], 'Pembatalan pembayaran pemesanan');
            }
        }
    }

    $db = db();
    $db->begin_transaction();
    try {
        booking_insert_history($type, $booking_id, $company_id, $from, $to, $reason, $user);

        if ($to === 'cancelled') {
            $st = $db->prepare("UPDATE invoices SET status = 'cancelled', modified_user = ?, modified_date = NOW()
                WHERE booking_type = ? AND booking_id = ? AND company_id = ?");
            $st->bind_param('ssii', $user, $type, $booking_id, $company_id);
            $st->execute();
            $st->close();

            $stT = $db->prepare('UPDATE trip_assignments SET ended_at = NOW(), modified_user = ?, modified_date = NOW()
                WHERE booking_type = ? AND booking_id = ? AND company_id = ? AND ended_at IS NULL');
            $stT->bind_param('ssii', $user, $type, $booking_id, $company_id);
            $stT->execute();
            $stT->close();

            finance_unsync_booking($type, $booking_id, $company_id);
        } elseif ($to === 'done') {
            $stT = $db->prepare('UPDATE trip_assignments SET ended_at = NOW(), modified_user = ?, modified_date = NOW()
                WHERE booking_type = ? AND booking_id = ? AND company_id = ? AND ended_at IS NULL');
            $stT->bind_param('ssii', $user, $type, $booking_id, $company_id);
            $stT->execute();
            $stT->close();
        }

        if ($from === 'cancelled' && $to !== 'cancelled') {
            $stInv = $db->prepare('SELECT id, invoice_no, document_number, total, status FROM invoices WHERE booking_type = ? AND booking_id = ? AND company_id = ? LIMIT 1');
            $stInv->bind_param('sii', $type, $booking_id, $company_id);
            $stInv->execute();
            $inv = $stInv->get_result()->fetch_assoc();
            $stInv->close();

            if ($inv) {
                $invId = (int) $inv['id'];
                if (($inv['status'] ?? '') === 'cancelled') {
                    require_once __DIR__ . '/invoice_service.php';
                    $paid  = invoice_paid_total($invId);
                    $tot   = (float) ($inv['total'] ?? 0);
                    $newSt = ($paid > 0.001 && $paid + 0.001 >= $tot) ? 'paid' : ($paid > 0.001 ? 'partial' : 'issued');
                    $uInv  = $db->prepare('UPDATE invoices SET status = ?, modified_user = ?, modified_date = NOW() WHERE id = ?');
                    $uInv->bind_param('ssi', $newSt, $user, $invId);
                    $uInv->execute();
                    $uInv->close();
                }
                finance_sync_invoice_payments_to_cash(
                    $company_id,
                    $invId,
                    (string) ($inv['invoice_no'] ?? ''),
                    $type,
                    (string) ($inv['document_number'] ?? '')
                );
            }
            if ($type === 'rental') {
                finance_sync_booking_bbm_to_cash($booking_id, $company_id, $user);
            }
        }

        $db->commit();
    } catch (Throwable $ex) {
        $db->rollback();
        throw $ex;
    }

    try {
        require_once __DIR__ . '/wa_followup_service.php';
        if ($to === 'cancelled') {
            wa_followup_on_booking_cancelled($company_id, $type, $booking_id);
        } elseif ($from === 'cancelled' && $to !== 'cancelled') {
            $tbl = booking_table($type);
            $stPr = $db->prepare("SELECT total_price FROM {$tbl} WHERE id = ? AND company_id = ? LIMIT 1");
            $stPr->bind_param('ii', $booking_id, $company_id);
            $stPr->execute();
            $recPrice = (float) ($stPr->get_result()->fetch_column() ?: 0);
            $stPr->close();
            wa_followup_on_booking_active($company_id, $type, $booking_id, $recPrice);
        }
    } catch (Throwable $e) {
        error_log('[wa_followup] booking_change_status hook: ' . $e->getMessage());
    }
}

/**
 * Kemajuan status semi-otomatis (5 status, murni operasional — pembayaran tidak mengubah status booking):
 * - Bila masih 'draft' dan kendaraan + minimal 1 sopir/kru sudah terisi -> 'scheduled' (Terjadwal).
 * - Status pembayaran dipantau terpisah pada Invoice (Belum Bayar / Sebagian / Lunas).
 * - Tidak pernah menimpa status 'scheduled', 'on_trip', 'done', atau 'cancelled'.
 */
function booking_auto_advance_status(string $type, int $booking_id, int $company_id, ?string $user = null): string
{
    $cur = booking_current_status($type, $booking_id);
    if ($cur !== 'draft') {
        return $cur;
    }

    $db    = db();
    $table = booking_table($type);
    $st    = $db->prepare("SELECT vehicle_id FROM {$table} WHERE id = ? AND company_id = ? LIMIT 1");
    $st->bind_param('ii', $booking_id, $company_id);
    $st->execute();
    $bk = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$bk) {
        return $cur;
    }

    $hasVehicle = ((int) ($bk['vehicle_id'] ?? 0)) > 0;
    if (!$hasVehicle) {
        return $cur;
    }

    $hasDriver = false;
    $stTa = $db->prepare('SELECT 1 FROM trip_assignments WHERE booking_type = ? AND booking_id = ? AND company_id = ? AND ended_at IS NULL AND employee_id > 0 LIMIT 1');
    $stTa->bind_param('sii', $type, $booking_id, $company_id);
    $stTa->execute();
    if ($stTa->get_result()->num_rows > 0) {
        $hasDriver = true;
    }
    $stTa->close();

    if (!$hasDriver) {
        $stCr = $db->prepare("SELECT 1 FROM booking_cost_lines WHERE booking_type = ? AND booking_id = ? AND company_id = ? AND cost_type <> 'payment' AND employee_id IS NOT NULL AND employee_id > 0 LIMIT 1");
        $stCr->bind_param('sii', $type, $booking_id, $company_id);
        $stCr->execute();
        if ($stCr->get_result()->num_rows > 0) {
            $hasDriver = true;
        }
        $stCr->close();
    }

    if ($hasVehicle && $hasDriver) {
        booking_insert_history($type, $booking_id, $company_id, $cur, 'scheduled', 'Otomatis terjadwal (kendaraan & sopir lengkap)', $user);
        return 'scheduled';
    }

    return $cur;
}

/** Snapshot invoice terbaru ke invoice_revisions (sebelum invoice diubah). */
function invoice_snapshot(int $invoice_id, ?string $reason, ?string $user): void
{
    $st = db()->prepare('SELECT * FROM invoices WHERE id = ?');
    $st->bind_param('i', $invoice_id);
    $st->execute();
    $inv = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$inv) {
        return;
    }
    $st = db()->prepare('SELECT COALESCE(MAX(revision_no), 0) + 1 FROM invoice_revisions WHERE invoice_id = ?');
    $st->bind_param('i', $invoice_id);
    $st->execute();
    $rev = (int) $st->get_result()->fetch_column();
    $st->close();

    $json = json_encode($inv, JSON_UNESCAPED_UNICODE);
    $st = db()->prepare('INSERT INTO invoice_revisions (invoice_id, revision_no, snapshot_json, reason, changed_by)
        VALUES (?, ?, ?, ?, ?)');
    $st->bind_param('iisss', $invoice_id, $rev, $json, $reason, $user);
    $st->execute();
    $st->close();
}

/** Reschedule: ubah tanggal/jam booking, snapshot + perbarui invoice (nomor tetap). */
function booking_reschedule(string $type, int $booking_id, int $company_id, string $date, string $time, ?string $reason, ?string $user): void
{
    $table = booking_table($type);
    $db = db();
    $oldTripDate = booking_trip_date($type, $booking_id, $company_id);
    finance_assert_unlocked($company_id, $oldTripDate, 'Reschedule pemesanan');
    finance_assert_unlocked($company_id, $date, 'Reschedule pemesanan ke');
    $from = booking_current_status($type, $booking_id);
    if (!booking_transition_ok($from, 'rescheduled') && $from !== 'rescheduled') {
        throw new RuntimeException("Tidak bisa reschedule dari status {$from}.");
    }
    $db->begin_transaction();
    try {
        $st = $db->prepare("UPDATE {$table} SET date = ?, time = ?, modified_user = ?, modified_date = NOW() WHERE id = ? AND company_id = ?");
        $st->bind_param('sssii', $date, $time, $user, $booking_id, $company_id);
        $st->execute();
        $st->close();

        $st = $db->prepare('SELECT id, subtotal, tax_percent FROM invoices WHERE booking_type = ? AND booking_id = ? LIMIT 1');
        $st->bind_param('si', $type, $booking_id);
        $st->execute();
        $inv = $st->get_result()->fetch_assoc();
        $st->close();
        if ($inv) {
            invoice_snapshot((int) $inv['id'], 'Reschedule: ' . (string) $reason, $user);
            $st = $db->prepare('UPDATE invoices SET note = ?, modified_user = ?, modified_date = NOW() WHERE id = ?');
            $note = 'Reschedule ke ' . $date . ' ' . $time;
            $st->bind_param('ssi', $note, $user, $inv['id']);
            $st->execute();
            $st->close();
        }
        if ($from !== 'rescheduled') {
            booking_insert_history($type, $booking_id, $company_id, $from, 'rescheduled', $reason, $user);
        }
        if ($type === 'rental') {
            finance_sync_booking_bbm_to_cash($booking_id, $company_id, $user);
        }
        $db->commit();
    } catch (Throwable $ex) {
        $db->rollback();
        throw $ex;
    }
}

/** Ganti driver: tutup penugasan lama (ended_at), buat baru. Tidak UPDATE employee_id. */
function booking_assign_driver(string $type, int $booking_id, int $company_id, int $employee_id, ?int $vehicle_id, ?string $user): void
{
    $db = db();
    // Driver harus karyawan aktif perusahaan ini.
    $st = $db->prepare("SELECT 1 FROM employees WHERE id = ? AND company_id = ? AND status = 'aktif'");
    $st->bind_param('ii', $employee_id, $company_id);
    $st->execute();
    $ok = $st->get_result()->num_rows > 0;
    $st->close();
    if (!$ok) {
        throw new RuntimeException('Driver harus karyawan aktif perusahaan ini.');
    }

    if ($vehicle_id !== null && $vehicle_id > 0) {
        $stVeh = $db->prepare('SELECT 1 FROM vehicles WHERE id = ? AND company_id = ? LIMIT 1');
        $stVeh->bind_param('ii', $vehicle_id, $company_id);
        $stVeh->execute();
        $okVeh = $stVeh->get_result()->num_rows > 0;
        $stVeh->close();
        if (!$okVeh) {
            throw new RuntimeException('Kendaraan harus milik perusahaan ini.');
        }
    }

    $db->begin_transaction();
    try {
        $st = $db->prepare('UPDATE trip_assignments SET ended_at = NOW(), modified_user = ?, modified_date = NOW()
            WHERE booking_type = ? AND booking_id = ? AND company_id = ? AND ended_at IS NULL');
        $st->bind_param('ssii', $user, $type, $booking_id, $company_id);
        $st->execute();
        $st->close();

        $st = $db->prepare('INSERT INTO trip_assignments
            (company_id, booking_type, booking_id, employee_id, vehicle_id, started_at, created_user)
            VALUES (?, ?, ?, ?, ?, NOW(), ?)');
        $st->bind_param('isiiis', $company_id, $type, $booking_id, $employee_id, $vehicle_id, $user);
        $st->execute();
        $st->close();
        $db->commit();
    } catch (Throwable $ex) {
        $db->rollback();
        throw $ex;
    }
}

/** Ambil satu booking scoped tenant. */
function booking_find(string $type, int $id): ?array
{
    $table = booking_table($type);
    [$wsql, $wtypes, $wparams] = company_scope('company_id');
    $st = db()->prepare("SELECT * FROM {$table} WHERE id = ? AND {$wsql} LIMIT 1");
    $st->bind_param('i' . $wtypes, $id, ...$wparams);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    return $row ?: null;
}

/**
 * Daftar penumpang booking (terurut; primary lebih dulu).
 * Jika booking_passengers kosong, fallback ke passenger_id booking lama.
 * @return array<int, array{id:int, passenger_id:int, name:string, phone:?string, is_primary:int}>
 */
function booking_passengers_list(string $type, int $booking_id, ?int $booking_passenger_id = null): array
{
    $st = db()->prepare('SELECT bp.passenger_id, bp.is_primary, p.name, p.phone_number
        FROM booking_passengers bp JOIN passengers p ON p.id = bp.passenger_id
        WHERE bp.booking_type = ? AND bp.booking_id = ?
        ORDER BY bp.is_primary DESC, bp.line_no, bp.id');
    $st->bind_param('si', $type, $booking_id);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    if (!$rows && $booking_passenger_id) {
        $st = db()->prepare('SELECT id, name, phone_number FROM passengers WHERE id = ? LIMIT 1');
        $st->bind_param('i', $booking_passenger_id);
        $st->execute();
        $p = $st->get_result()->fetch_assoc();
        $st->close();
        if ($p) {
            $rows = [['passenger_id' => (int) $p['id'], 'is_primary' => 1, 'name' => $p['name'], 'phone_number' => $p['phone_number']]];
        }
    }
    foreach ($rows as &$r) {
        $r['passenger_id'] = (int) $r['passenger_id'];
        $r['is_primary'] = (int) $r['is_primary'];
    }
    return $rows;
}

/**
 * Ganti daftar penumpang booking (hapus lalu isi ulang). Primary = $primary_id.
 * Dipanggil di dalam transaksi booking_create / update.
 * @param int[] $passenger_ids
 */
function booking_passengers_set(string $type, int $booking_id, int $company_id, array $passenger_ids, int $primary_id, ?string $user): void
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $passenger_ids), static fn($v) => $v > 0)));
    $db = db();
    $st = $db->prepare('DELETE FROM booking_passengers WHERE booking_type = ? AND booking_id = ?');
    $st->bind_param('si', $type, $booking_id);
    $st->execute();
    $st->close();

    $ins = $db->prepare('INSERT INTO booking_passengers
        (company_id, booking_type, booking_id, passenger_id, is_primary, line_no, created_user)
        VALUES (?, ?, ?, ?, ?, ?, ?)');
    $line = 0;
    foreach ($ids as $pid) {
        $line++;
        $is_primary = ($pid === $primary_id) ? 1 : 0;
        $ins->bind_param('isiiiis', $company_id, $type, $booking_id, $pid, $is_primary, $line, $user);
        $ins->execute();
    }
    $ins->close();
}

/**
 * Ambil daftar kru & biaya/premi operasional booking (Sopir, Kernet, Montir, Agen, BBM, dll.)
 * dari booking_cost_lines (selain cost_type = 'payment').
 */
function booking_crew_list(string $type, int $booking_id): array
{
    booking_table($type);
    $st = db()->prepare("SELECT bcl.id, bcl.cost_type, bcl.description, bcl.employee_id,
            bcl.amount, bcl.premi_value, bcl.premi_amount, bcl.commission_cash_tx_id,
            e.code AS emp_code, e.name AS emp_name,
            COALESCE(e.job_title, '') AS job_title,
            COALESCE(e.job_position, '') AS job_position
        FROM booking_cost_lines bcl
        LEFT JOIN employees e ON e.id = bcl.employee_id
        WHERE bcl.booking_type = ?
          AND bcl.booking_id = ?
          AND bcl.cost_type <> 'payment'
        ORDER BY bcl.id ASC");
    $st->bind_param('si', $type, $booking_id);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return $rows;
}

/**
 * Pisahkan nominal BBM dan daftar baris kru/biaya untuk tampilan tab Sopir/Kernet/Montir.
 * Untuk rental, BBM dibaca dari kolom rental_car_bookings.bbm; untuk travel, BBM tidak
 * digunakan (selalu 0) dan baris cost_type='BBM' legacy (tanpa employee_id) dilewati.
 *
 * @return array{bbm:float, crew_rows:array<int, array<string, mixed>>}
 */
function booking_crew_extract(string $type, int $booking_id, array $bookingRow = []): array
{
    $allRows  = booking_crew_list($type, $booking_id);
    $bbm      = $type === 'rental' ? (float) ($bookingRow['bbm'] ?? 0) : 0.0;
    $crewRows = [];

    foreach ($allRows as $row) {
        $ctype = trim((string) ($row['cost_type'] ?? ''));
        $empId = (int) ($row['employee_id'] ?? 0);
        if (in_array($type, ['travel', 'tour'], true) && strcasecmp($ctype, 'BBM') === 0 && $empId <= 0) {
            continue;
        }
        $crewRows[] = $row;
    }

    return [
        'bbm'       => round(max(0.0, $bbm), 2),
        'crew_rows' => $crewRows,
    ];
}

function booking_rental_crew_list(int $booking_id): array
{
    return booking_crew_list('rental', $booking_id);
}

/**
 * Simpan rincian biaya operasional booking (rental atau travel):
 * - Baris kru/premi karyawan (Sopir, Kernet, Montir, Agen) ke booking_cost_lines
 * - BBM & Total Biaya Operasional (untuk rental: bbm + total_operational_cost;
 *   untuk travel: hanya total_operational_cost dari total kru/premi tanpa BBM)
 * - Sinkronisasi seluruh sopir ke trip_assignments
 *
 * @param array<int, array{type:string, employee_id:int, amount:float}> $crew_rows
 */
function booking_crew_sync(string $type, int $booking_id, int $company_id, float $bbm, array $crew_rows, ?int $vehicle_id, ?string $user): void
{
    $table = booking_table($type);
    $db = db();
    $tripDate = booking_trip_date($type, $booking_id, $company_id);
    if ($tripDate !== '') {
        finance_assert_unlocked($company_id, $tripDate, 'ubah biaya & komisi kru booking');
    }

    // Ambil baris biaya kru/non-payment yang ada agar komisi yang sudah dibayar tetap terkunci & utuh
    $existingSt = $db->prepare("SELECT id, cost_type, employee_id, amount, commission_cash_tx_id
        FROM booking_cost_lines
        WHERE booking_type = ? AND booking_id = ? AND company_id = ? AND cost_type <> 'payment'
        ORDER BY id ASC");
    $existingSt->bind_param('sii', $type, $booking_id, $company_id);
    $existingSt->execute();
    $existingRows = $existingSt->get_result()->fetch_all(MYSQLI_ASSOC);
    $existingSt->close();

    // Normalisasi baris input dan validasi kepemilikan karyawan
    $defaultRole = $type === 'tour' ? 'Tour Guide' : 'Sopir';
    $normalizedIncoming = [];
    foreach ($crew_rows as $r) {
        $ctype = trim((string) ($r['type'] ?? $defaultRole));
        if ($ctype === '') {
            $ctype = $defaultRole;
        }
        $emp_id = (int) ($r['employee_id'] ?? 0);
        $amt    = round(max(0.0, (float) ($r['amount'] ?? 0)), 2);
        if ($emp_id <= 0 && $amt <= 0) {
            continue;
        }
        if ($emp_id > 0) {
            $chkEmp = $db->prepare('SELECT 1 FROM employees WHERE id = ? AND company_id = ? LIMIT 1');
            $chkEmp->bind_param('ii', $emp_id, $company_id);
            $chkEmp->execute();
            if ($chkEmp->get_result()->num_rows === 0) {
                $emp_id = 0;
            }
            $chkEmp->close();
        }
        $normalizedIncoming[] = [
            'type'        => $ctype,
            'employee_id' => $emp_id,
            'amount'      => $amt,
        ];
    }

    $crew_total         = 0.0;
    $driver_assignments = [];
    $bbm_clean          = $type === 'rental' ? round(max(0.0, $bbm), 2) : 0.0;
    $matchedIncoming    = [];
    $unpaidIds          = [];

    foreach ($existingRows as $ex) {
        $exTxId = (int) ($ex['commission_cash_tx_id'] ?? 0);
        if ($exTxId > 0) {
            $exType  = trim((string) ($ex['cost_type'] ?? ''));
            $exEmpId = (int) ($ex['employee_id'] ?? 0);
            $exAmt   = round((float) ($ex['amount'] ?? 0), 2);
            $foundIdx = null;
            foreach ($normalizedIncoming as $idx => $inc) {
                if (!empty($matchedIncoming[$idx])) {
                    continue;
                }
                if (strcasecmp($exType, $inc['type']) === 0
                    && $exEmpId === (int) $inc['employee_id']
                    && abs($exAmt - (float) $inc['amount']) < 0.01) {
                    $foundIdx = $idx;
                    break;
                }
            }
            if ($foundIdx === null) {
                throw new RuntimeException(
                    'Komisi kru (' . $exType . ' — ' . rupiah($exAmt) . ') sudah dibayar lewat Pengeluaran #' . $exTxId
                    . ' dan terkunci. Hapus Pengeluaran tersebut terlebih dahulu jika ingin mengubah atau menghapus baris ini.'
                );
            }
            $matchedIncoming[$foundIdx] = true;
            $crew_total += $exAmt;
            if ($exEmpId > 0 && preg_match('/^(sopir|driver)/i', $exType)) {
                if (!in_array($exEmpId, $driver_assignments, true)) {
                    $driver_assignments[] = $exEmpId;
                }
            }
        } else {
            $unpaidIds[] = (int) $ex['id'];
        }
    }

    // Hapus hanya baris kru yang belum dibayar komisinya
    if ($unpaidIds) {
        $ph = implode(',', array_fill(0, count($unpaidIds), '?'));
        $delSql = "DELETE FROM booking_cost_lines WHERE company_id = ? AND id IN ({$ph}) AND (commission_cash_tx_id IS NULL OR commission_cash_tx_id = 0)";
        $del = $db->prepare($delSql);
        $types = 'i' . str_repeat('i', count($unpaidIds));
        $params = array_merge([$company_id], $unpaidIds);
        $del->bind_param($types, ...$params);
        $del->execute();
        $del->close();
    }

    $ins = $db->prepare("INSERT INTO booking_cost_lines
        (company_id, booking_type, booking_id, cost_type, description, amount, employee_id, premi_type, premi_value, premi_amount, created_user)
        VALUES (?, ?, ?, ?, ?, ?, ?, 'nominal', ?, ?, ?)");

    foreach ($normalizedIncoming as $idx => $r) {
        if (!empty($matchedIncoming[$idx])) {
            continue;
        }
        $ctype    = $r['type'];
        $emp_id   = (int) $r['employee_id'];
        $amt      = (float) $r['amount'];
        $emp_null = $emp_id > 0 ? $emp_id : null;
        $desc     = $ctype;
        $ins->bind_param('isissdidds', $company_id, $type, $booking_id, $ctype, $desc, $amt, $emp_null, $amt, $amt, $user);
        $ins->execute();
        $crew_total += $amt;

        // Deteksi seluruh baris sopir (Sopir, Sopir 1, Sopir 2, Sopir Cadangan)
        if ($emp_id > 0 && preg_match('/^(sopir|driver)/i', $ctype)) {
            if (!in_array($emp_id, $driver_assignments, true)) {
                $driver_assignments[] = $emp_id;
            }
        }
    }
    $ins->close();

    $total_op = round($bbm_clean + $crew_total, 2);
    if ($type === 'rental') {
        $up = $db->prepare("UPDATE {$table} SET bbm = ?, total_operational_cost = ?, modified_user = ?, modified_date = NOW() WHERE id = ? AND company_id = ?");
        $up->bind_param('ddsii', $bbm_clean, $total_op, $user, $booking_id, $company_id);
        $up->execute();
        $up->close();
    } elseif ($type === 'tour') {
        $guideEmpIds = [];
        $fallbackEmpIds = [];
        foreach ($normalizedIncoming as $inc) {
            $eId = (int) ($inc['employee_id'] ?? 0);
            if ($eId <= 0) {
                continue;
            }
            if (!in_array($eId, $fallbackEmpIds, true)) {
                $fallbackEmpIds[] = $eId;
            }
            if (preg_match('/^(tour\s*guide|tour\s*leader|guide)/i', (string) ($inc['type'] ?? ''))) {
                if (!in_array($eId, $guideEmpIds, true)) {
                    $guideEmpIds[] = $eId;
                }
            }
        }
        $selectedEmpIds = $guideEmpIds ?: $fallbackEmpIds;
        if ($selectedEmpIds) {
            $phEmp = implode(',', array_fill(0, count($selectedEmpIds), '?'));
            $tyEmp = 'i' . str_repeat('i', count($selectedEmpIds));
            $stEmp = $db->prepare("SELECT id, name, COALESCE(phone_number, '') AS phone_number FROM employees WHERE company_id = ? AND id IN ({$phEmp})");
            $stEmp->bind_param($tyEmp, $company_id, ...$selectedEmpIds);
            $stEmp->execute();
            $empRows = $stEmp->get_result()->fetch_all(MYSQLI_ASSOC);
            $stEmp->close();
            $empById = [];
            foreach ($empRows as $er) {
                $empById[(int) $er['id']] = $er;
            }
            $guideNamesArr = [];
            $primaryPhone  = '';
            foreach ($selectedEmpIds as $selEid) {
                if (isset($empById[$selEid])) {
                    $nm = trim((string) $empById[$selEid]['name']);
                    if ($nm !== '') {
                        $guideNamesArr[] = $nm;
                    }
                    if ($primaryPhone === '' && trim((string) $empById[$selEid]['phone_number']) !== '') {
                        $primaryPhone = trim((string) $empById[$selEid]['phone_number']);
                    }
                }
            }
            $guideNamesStr = $guideNamesArr ? mb_substr(implode(', ', $guideNamesArr), 0, 120) : '';
            if ($guideNamesStr !== '') {
                $up = $db->prepare("UPDATE {$table} SET total_operational_cost = ?, guide_name = ?, guide_phone = ?, modified_user = ?, modified_date = NOW() WHERE id = ? AND company_id = ?");
                $up->bind_param('dsssii', $total_op, $guideNamesStr, $primaryPhone, $user, $booking_id, $company_id);
            } else {
                $up = $db->prepare("UPDATE {$table} SET total_operational_cost = ?, modified_user = ?, modified_date = NOW() WHERE id = ? AND company_id = ?");
                $up->bind_param('dsii', $total_op, $user, $booking_id, $company_id);
            }
        } else {
            $up = $db->prepare("UPDATE {$table} SET total_operational_cost = ?, modified_user = ?, modified_date = NOW() WHERE id = ? AND company_id = ?");
            $up->bind_param('dsii', $total_op, $user, $booking_id, $company_id);
        }
        $up->execute();
        $up->close();
    } else {
        $up = $db->prepare("UPDATE {$table} SET total_operational_cost = ?, modified_user = ?, modified_date = NOW() WHERE id = ? AND company_id = ?");
        $up->bind_param('dsii', $total_op, $user, $booking_id, $company_id);
        $up->execute();
        $up->close();
    }

    if ($type === 'rental') {
        finance_sync_booking_bbm_to_cash($booking_id, $company_id, $user);
    }

    // Sinkronkan seluruh sopir (utama + cadangan) ke trip_assignments
    if ($type !== 'tour' && !empty($driver_assignments)) {
        // Ambil sopir aktif saat ini di trip_assignments
        $chk = $db->prepare('SELECT employee_id FROM trip_assignments WHERE booking_type = ? AND booking_id = ? AND ended_at IS NULL');
        $chk->bind_param('si', $type, $booking_id);
        $chk->execute();
        $curDrivers = array_map('intval', array_column($chk->get_result()->fetch_all(MYSQLI_ASSOC), 'employee_id'));
        $chk->close();

        sort($curDrivers);
        $targetDrivers = $driver_assignments;
        sort($targetDrivers);

        if ($curDrivers !== $targetDrivers) {
            $endSt = $db->prepare('UPDATE trip_assignments SET ended_at = NOW(), modified_user = ?, modified_date = NOW()
                WHERE booking_type = ? AND booking_id = ? AND company_id = ? AND ended_at IS NULL');
            $endSt->bind_param('ssii', $user, $type, $booking_id, $company_id);
            $endSt->execute();
            $endSt->close();

            $addSt = $db->prepare('INSERT INTO trip_assignments
                (company_id, booking_type, booking_id, employee_id, vehicle_id, started_at, created_user)
                VALUES (?, ?, ?, ?, ?, NOW(), ?)');
            foreach ($driver_assignments as $dEmpId) {
                $addSt->bind_param('isiiis', $company_id, $type, $booking_id, $dEmpId, $vehicle_id, $user);
                $addSt->execute();
            }
            $addSt->close();
        }
    }
}

function booking_rental_crew_sync(int $booking_id, int $company_id, float $bbm, array $crew_rows, ?int $vehicle_id, ?string $user): void
{
    booking_crew_sync('rental', $booking_id, $company_id, $bbm, $crew_rows, $vehicle_id, $user);
}

/**
 * Hapus permanen data booking beserta relasinya (invoice, cost lines, penumpang, status history, trip assignments)
 * di dalam 1 transaksi atomik. Mengembalikan document_number booking yang dihapus.
 */
function booking_delete(string $type, int $booking_id, int $company_id): string
{
    $table = booking_table($type);
    $db    = db();

    if ($company_id > 0) {
        $chk = $db->prepare("SELECT id, company_id, document_number FROM {$table} WHERE id = ? AND company_id = ? LIMIT 1");
        $chk->bind_param('ii', $booking_id, $company_id);
    } else {
        $chk = $db->prepare("SELECT id, company_id, document_number FROM {$table} WHERE id = ? LIMIT 1");
        $chk->bind_param('i', $booking_id);
    }
    $chk->execute();
    $row = $chk->get_result()->fetch_assoc();
    $chk->close();

    if (!$row) {
        throw new RuntimeException('Data booking tidak ditemukan atau Anda tidak memiliki akses.');
    }

    $real_cid = (int) $row['company_id'];
    $doc_no   = (string) ($row['document_number'] ?? ('#' . $booking_id));

    $tripDate = booking_trip_date($type, $booking_id, $real_cid);
    if ($tripDate !== '') {
        finance_assert_unlocked($real_cid, $tripDate, 'hapus booking ' . $doc_no);
    }
    $paidCommTxId = booking_paid_commission_tx_id($type, $booking_id, $real_cid);
    if ($paidCommTxId > 0) {
        throw new RuntimeException(
            'Booking ' . $doc_no . ' memiliki komisi kru yang sudah dibayar lewat Pengeluaran #' . $paidCommTxId
            . '. Hapus data Pengeluaran tersebut terlebih dahulu sebelum menghapus booking.'
        );
    }

    $db->begin_transaction();
    try {
        // 1. Hapus order payment gateway terkait
        $st = $db->prepare('DELETE FROM payment_gateway_orders WHERE booking_type = ? AND booking_id = ? AND company_id = ?');
        $st->bind_param('sii', $type, $booking_id, $real_cid);
        $st->execute();
        $st->close();

        // 2. Hapus invoice (invoice_revisions otomatis terhapus via ON DELETE CASCADE)
        $st = $db->prepare('DELETE FROM invoices WHERE booking_type = ? AND booking_id = ? AND company_id = ?');
        $st->bind_param('sii', $type, $booking_id, $real_cid);
        $st->execute();
        $st->close();

        // 3. Hapus transaksi kas tersinkron & rincian biaya/pembayaran (booking_cost_lines)
        finance_unsync_booking($type, $booking_id, $real_cid);

        $st = $db->prepare('DELETE FROM booking_cost_lines WHERE booking_type = ? AND booking_id = ? AND company_id = ?');
        $st->bind_param('sii', $type, $booking_id, $real_cid);
        $st->execute();
        $st->close();

        // 4. Hapus relasi penumpang
        $st = $db->prepare('DELETE FROM booking_passengers WHERE booking_type = ? AND booking_id = ?');
        $st->bind_param('si', $type, $booking_id);
        $st->execute();
        $st->close();

        // 5. Hapus riwayat status
        $st = $db->prepare('DELETE FROM booking_status_history WHERE booking_type = ? AND booking_id = ? AND company_id = ?');
        $st->bind_param('sii', $type, $booking_id, $real_cid);
        $st->execute();
        $st->close();

        // 6. Hapus penugasan perjalanan (trip_assignments)
        $st = $db->prepare('DELETE FROM trip_assignments WHERE booking_type = ? AND booking_id = ? AND company_id = ?');
        $st->bind_param('sii', $type, $booking_id, $real_cid);
        $st->execute();
        $st->close();

        // 7. Hapus data utama booking
        $st = $db->prepare("DELETE FROM {$table} WHERE id = ? AND company_id = ?");
        $st->bind_param('ii', $booking_id, $real_cid);
        $st->execute();
        $st->close();

        $db->commit();
        return $doc_no;
    } catch (Throwable $ex) {
        $db->rollback();
        throw $ex;
    }
}
