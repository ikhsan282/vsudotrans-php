<?php
/**
 * POST /api/bot/booking_create.php
 * Auto-Order Booking Travel, Rental, atau Paket Wisata (Tour) langsung dari Chatbot WhatsApp Hermes.
 *
 * Fitur:
 * 1. Otomatis mendaftarkan/mengambil profil `passengers` berdasarkan nomor WA pengirim (`X-Bot-Phone`).
 * 2. Mendukung pemesanan `travel` (berdasarkan `rute_id` / `rute_code` atau kota/kecamatan), `rental`,
 *    dan `tour` (berdasarkan `package_id` / `package_code` + `pax_count` + opsi `schedule_id` / varian).
 * 3. Membuat booking + status `draft` + `invoices` otomatis dalam satu transaksi.
 * 4. Jika `create_qris = true` (default) dan perusahaan memiliki channel QRIS aktif, langsung
 *    membuatkan QRIS Dinamis sehingga Hermes bisa mengirimkan detail pesanan sekaligus gambar QRIS!
 */
require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../includes/payment_gateway.php';
require_once __DIR__ . '/../../includes/transport_helpers.php';
require_once __DIR__ . '/../../includes/tour_service.php';

$ctx     = bot_boot(['POST']);
$db      = $ctx['db'];
$company = $ctx['company'];
$body    = $ctx['body'];
$cid     = (int) $company['id'];

$bType = strtolower(trim((string) ($body['booking_type'] ?? 'travel')));
if (!in_array($bType, ['travel', 'rental', 'tour'], true)) {
    bot_error(400, 'INVALID_BOOKING_TYPE', "booking_type harus 'travel', 'rental', atau 'tour'.");
}

$paxName = trim((string) ($body['passenger_name'] ?? ($body['name'] ?? '')));
$primaryPax = bot_ensure_passenger($db, $cid, $ctx['phone'], $paxName);
$primaryPaxId = (int) $primaryPax['id'];

// Cabang (default cabang pertama perusahaan aktif)
$branchId = (int) ($body['branch_id'] ?? 0);
if ($branchId <= 0) {
    $stBr = $db->prepare('SELECT id FROM branches WHERE company_id = ? AND is_active = 1 ORDER BY id ASC LIMIT 1');
    $stBr->bind_param('i', $cid);
    $stBr->execute();
    $branchId = (int) $stBr->get_result()->fetch_column();
    $stBr->close();
}
if ($branchId <= 0) {
    bot_error(422, 'NO_BRANCH', 'Perusahaan ini belum memiliki cabang aktif.');
}

$created       = null;
$inv           = null;
$docNo         = '';
$replyDataBase = [];

if ($bType === 'tour') {
    tour_ensure_schema();
    $pkgId   = (int) ($body['package_id'] ?? 0);
    $pkgCode = strtoupper(trim((string) ($body['package_code'] ?? '')));

    $pkg = null;
    if ($pkgId > 0) {
        $stP = $db->prepare('SELECT * FROM tour_packages WHERE id = ? AND company_id = ? AND is_active = 1 LIMIT 1');
        $stP->bind_param('ii', $pkgId, $cid);
        $stP->execute();
        $pkg = $stP->get_result()->fetch_assoc() ?: null;
        $stP->close();
    } elseif ($pkgCode !== '') {
        $stP = $db->prepare('SELECT * FROM tour_packages WHERE company_id = ? AND UPPER(code) = ? AND is_active = 1 LIMIT 1');
        $stP->bind_param('is', $cid, $pkgCode);
        $stP->execute();
        $pkg = $stP->get_result()->fetch_assoc() ?: null;
        $stP->close();
    }
    if (!$pkg) {
        bot_error(404, 'PACKAGE_NOT_FOUND', 'Paket wisata tidak ditemukan atau sedang tidak aktif.');
    }
    $pkgId = (int) $pkg['id'];

    $scheduleId   = !empty($body['schedule_id']) ? (int) $body['schedule_id'] : null;
    $scheduleCode = strtoupper(trim((string) ($body['schedule_code'] ?? '')));
    $schRow       = null;
    if ($scheduleId !== null && $scheduleId > 0) {
        $stS = $db->prepare('SELECT * FROM tour_schedules WHERE id = ? AND company_id = ? AND package_id = ? LIMIT 1');
        $stS->bind_param('iii', $scheduleId, $cid, $pkgId);
        $stS->execute();
        $schRow = $stS->get_result()->fetch_assoc() ?: null;
        $stS->close();
        if (!$schRow) {
            bot_error(404, 'SCHEDULE_NOT_FOUND', 'Jadwal Open Trip tidak valid untuk paket wisata ini.');
        }
    } elseif ($scheduleCode !== '') {
        $stS = $db->prepare('SELECT * FROM tour_schedules WHERE company_id = ? AND package_id = ? AND UPPER(code) = ? LIMIT 1');
        $stS->bind_param('iis', $cid, $pkgId, $scheduleCode);
        $stS->execute();
        $schRow = $stS->get_result()->fetch_assoc() ?: null;
        $stS->close();
        if (!$schRow) {
            bot_error(404, 'SCHEDULE_NOT_FOUND', 'Kode jadwal Open Trip tidak ditemukan untuk paket wisata ini.');
        }
        $scheduleId = (int) $schRow['id'];
    }

    $paxCount = max(1, min(200, (int) ($body['pax_count'] ?? ($body['pax'] ?? ($body['seats'] ?? ($pkg['min_pax'] ?? 1))))));
    $dateRaw  = trim((string) ($body['date'] ?? ($schRow['start_date'] ?? date('Y-m-d'))));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateRaw)) {
        bot_error(400, 'INVALID_DATE', 'Format tanggal harus YYYY-MM-DD.');
    }
    $endDateRaw = trim((string) ($body['end_date'] ?? ($schRow['end_date'] ?? '')));
    if ($endDateRaw !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDateRaw)) {
        bot_error(400, 'INVALID_DATE', 'Format end_date harus YYYY-MM-DD.');
    }
    $timeRaw = trim((string) ($body['time'] ?? ($schRow['departure_time'] ?? '07:00')));
    if (preg_match('/^\d{2}:\d{2}$/', $timeRaw)) {
        $timeRaw .= ':00';
    }

    $itemSelection = [
        'included_item_ids' => (isset($body['included_item_ids']) && is_array($body['included_item_ids']))
            ? array_values(array_filter(array_map('intval', $body['included_item_ids']), static fn (int $x): bool => $x > 0))
            : null,
        'custom_qty'        => is_array($body['custom_qty'] ?? null) ? $body['custom_qty'] : [],
        'custom_variant'    => is_array($body['custom_variant'] ?? null) ? $body['custom_variant'] : [],
    ];

    $participants = [];
    if (!empty($body['participants']) && is_array($body['participants'])) {
        $hasLeader = false;
        foreach (array_slice($body['participants'], 0, 200) as $idx => $pItem) {
            if (!is_array($pItem)) continue;
            $pName = trim((string) ($pItem['name'] ?? ''));
            if ($pName === '') continue;
            $pPhone  = !empty($pItem['phone']) ? (bot_normalize_phone((string) $pItem['phone']) ?? trim((string) $pItem['phone'])) : '';
            $isLead  = !empty($pItem['is_leader']) ? 1 : 0;
            if ($isLead) {
                $hasLeader = true;
            }
            $participants[] = [
                'passenger_id' => ($idx === 0 || $isLead) ? $primaryPaxId : null,
                'name'         => $pName,
                'age'          => isset($pItem['age']) && is_numeric($pItem['age']) ? (int) $pItem['age'] : null,
                'gender'       => isset($pItem['gender']) ? strtoupper(substr(trim((string) $pItem['gender']), 0, 1)) : null,
                'phone'        => $pPhone,
                'id_number'    => trim((string) ($pItem['id_number'] ?? '')),
                'note'         => trim((string) ($pItem['note'] ?? '')),
                'is_leader'    => $isLead,
            ];
        }
        if ($participants && !$hasLeader) {
            $participants[0]['is_leader']    = 1;
            $participants[0]['passenger_id'] = $primaryPaxId;
        }
    }
    if (!$participants) {
        $participants = [[
            'passenger_id' => $primaryPaxId,
            'name'         => $primaryPax['name'],
            'phone'        => $primaryPax['phone_number'],
            'is_leader'    => 1,
        ]];
    }

    $isStaffActor = !empty($ctx['actor']['is_staff']);
    $discAmt      = ($isStaffActor && isset($body['discount_amount']) && is_numeric($body['discount_amount']))
        ? max(0.0, (float) $body['discount_amount'])
        : 0.0;
    $priceOv      = ($isStaffActor && isset($body['total_price']) && is_numeric($body['total_price']) && (float) $body['total_price'] > 0)
        ? (float) $body['total_price']
        : null;

    $meetPt     = mb_substr(trim((string) ($body['meeting_point'] ?? ($schRow['meeting_point'] ?? ($pkg['meeting_point'] ?? '')))), 0, 200);
    $pickupAddr = mb_substr(trim((string) ($body['pickup_address'] ?? '')), 0, 255);
    $tourNote   = mb_substr(trim((string) ($body['note'] ?? ("Auto-order Wisata via WhatsApp ({$paxCount} pax)"))), 0, 2000);

    try {
        $created = tour_booking_create([
            'company_id'           => $cid,
            'branch_id'            => $branchId,
            'package_id'           => $pkgId,
            'schedule_id'          => $scheduleId,
            'passenger_id'         => $primaryPaxId,
            'date'                 => $dateRaw,
            'end_date'             => $endDateRaw !== '' ? $endDateRaw : null,
            'time'                 => $timeRaw,
            'pax_count'            => $paxCount,
            'meeting_point'        => $meetPt,
            'pickup_address'       => $pickupAddr,
            'discount_amount'      => $discAmt,
            'total_price_override' => $priceOv,
            'note'                 => $tourNote,
            'initial_status'       => 'draft',
        ], $itemSelection, $participants, null, 'hermes-bot');
    } catch (InvalidArgumentException|RuntimeException $e) {
        bot_error(422, 'TOUR_BOOKING_INVALID', $e->getMessage());
    } catch (Throwable $e) {
        bot_error(500, 'BOOKING_CREATE_FAILED', 'Gagal membuat pesanan wisata: ' . $e->getMessage());
    }

    $savedTour = tour_booking_find((int) $created['id'], $cid);
    $replyDataBase = [
        'package_id'    => $pkgId,
        'package_code'  => (string) $pkg['code'],
        'package_name'  => (string) $pkg['name'],
        'trip_mode'     => (string) ($pkg['trip_mode'] ?? 'private'),
        'schedule_id'   => $scheduleId,
        'date'          => (string) ($savedTour['date'] ?? $dateRaw),
        'end_date'      => (string) ($savedTour['end_date'] ?? $dateRaw),
        'time'          => substr((string) ($savedTour['time'] ?? $timeRaw), 0, 5),
        'pax_count'     => $paxCount,
        'seats'         => $paxCount,
        'meeting_point' => (string) ($savedTour['meeting_point'] ?? $meetPt),
    ];
    $totalPrice  = (float) $created['total_price'];
    $radiusExtra = 0.0;
} else {
    // Daftar penumpang tambahan bila seats > 1 atau dikirim array `passengers`
    $seats = max(1, min(20, (int) ($body['seats'] ?? ($body['passengers_count'] ?? 1))));
    $paxIds = [$primaryPaxId];
    if (!empty($body['passengers']) && is_array($body['passengers'])) {
        foreach (array_slice($body['passengers'], 0, 20) as $idx => $pItem) {
            if (!is_array($pItem)) continue;
            $pPhone = !empty($pItem['phone']) ? bot_normalize_phone((string) $pItem['phone']) : null;
            $pName  = trim((string) ($pItem['name'] ?? ''));
            if ($pPhone && $pPhone !== $ctx['phone']) {
                $subPax = bot_ensure_passenger($db, $cid, $pPhone, $pName);
                $paxIds[] = (int) $subPax['id'];
            }
        }
        $paxIds = array_values(array_unique($paxIds));
        $seats  = max($seats, count($paxIds));
    }

    // Tanggal & Jam Keberangkatan
    $date = trim((string) ($body['date'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        bot_error(400, 'INVALID_DATE', 'Format tanggal harus YYYY-MM-DD.');
    }
    $time = trim((string) ($body['time'] ?? '08:00'));
    if (!empty($body['schedule_id'])) {
        $schId = (int) $body['schedule_id'];
        $schStart = null;
        try {
            require_once __DIR__ . '/../../includes/transport_helpers.php';
            rute_schedule_ensure_schema();
            $stRs = $db->prepare('SELECT departure_time FROM rute_schedules WHERE id = ? AND company_id = ? LIMIT 1');
            $stRs->bind_param('ii', $schId, $cid);
            $stRs->execute();
            $schStart = $stRs->get_result()->fetch_column();
            $stRs->close();
        } catch (Throwable $ignore) {
        }
        if (!$schStart) {
            $stSch = $db->prepare('SELECT start FROM schedules WHERE id = ? AND company_id = ? LIMIT 1');
            $stSch->bind_param('ii', $schId, $cid);
            $stSch->execute();
            $schStart = $stSch->get_result()->fetch_column();
            $stSch->close();
        }
        if ($schStart) {
            $time = substr((string) $schStart, 0, 5);
        }
    }
    if (preg_match('/^\d{2}:\d{2}$/', $time)) {
        $time .= ':00';
    }

    // Resolusi Rute / Kota / Kecamatan & Harga
    $rute = null;
    if (!empty($body['rute_id'])) {
        $rid = (int) $body['rute_id'];
        $stR = $db->prepare('SELECT * FROM rutes WHERE id = ? AND company_id = ? AND is_active = 1 LIMIT 1');
        $stR->bind_param('ii', $rid, $cid);
        $stR->execute();
        $rute = $stR->get_result()->fetch_assoc() ?: null;
        $stR->close();
    } elseif (!empty($body['rute_code'])) {
        $rc = strtoupper(trim((string) $body['rute_code']));
        $stR = $db->prepare('SELECT * FROM rutes WHERE company_id = ? AND code = ? AND is_active = 1 LIMIT 1');
        $stR->bind_param('is', $cid, $rc);
        $stR->execute();
        $rute = $stR->get_result()->fetch_assoc() ?: null;
        $stR->close();
    } elseif ($bType === 'travel') {
        // Fallback ke rute aktif pertama milik perusahaan bila hanya ada 1 rute atau tidak dikirim spesifik
        $stR = $db->prepare('SELECT * FROM rutes WHERE company_id = ? AND is_active = 1 ORDER BY id ASC LIMIT 1');
        $stR->bind_param('i', $cid);
        $stR->execute();
        $rute = $stR->get_result()->fetch_assoc() ?: null;
        $stR->close();
    }

    $pickupCityId   = (int) ($body['pickup_city_id'] ?? ($rute['pickup_point_city_id'] ?? 0));
    $deliveryCityId = (int) ($body['delivery_city_id'] ?? ($rute['delivery_point_city_id'] ?? 0));
    $catVehicleId   = !empty($body['category_vehicle_id']) ? (int) $body['category_vehicle_id'] : null;
    if ($catVehicleId === null && !empty($rute['category_vehicle_id'])) {
        $candCat = (int) $rute['category_vehicle_id'];
        if (category_service_type_for_id($cid, $candCat) === $bType) {
            $catVehicleId = $candCat;
        }
    }

    // Cari district_id dari city_id bila tidak dikirim eksplisit
    $resolveDistrict = static function (mysqli $db, int $cityId, int $explicitDistId): int {
        if ($explicitDistId > 0) return $explicitDistId;
        if ($cityId > 0) {
            $st = $db->prepare('SELECT id FROM districts WHERE city_id = ? ORDER BY id ASC LIMIT 1');
            $st->bind_param('i', $cityId);
            $st->execute();
            $did = (int) $st->get_result()->fetch_column();
            $st->close();
            if ($did > 0) return $did;
        }
        return (int) $db->query('SELECT id FROM districts ORDER BY id ASC LIMIT 1')->fetch_column();
    };

    $pickupDistId   = $resolveDistrict($db, $pickupCityId, (int) ($body['pickup_district_id'] ?? 0));
    $deliveryDistId = $resolveDistrict($db, $deliveryCityId, (int) ($body['delivery_district_id'] ?? 0));
    $lookupCityId = static function (mysqli $db, int $distId): int {
        $st = $db->prepare('SELECT city_id FROM districts WHERE id = ? LIMIT 1');
        $st->bind_param('i', $distId);
        $st->execute();
        $cid = (int) $st->get_result()->fetch_column();
        $st->close();
        return $cid;
    };
    if ($pickupCityId <= 0 && $pickupDistId > 0) {
        $pickupCityId = $lookupCityId($db, $pickupDistId);
    }
    if ($deliveryCityId <= 0 && $deliveryDistId > 0) {
        $deliveryCityId = $lookupCityId($db, $deliveryDistId);
    }
    if ($pickupDistId <= 0 || $deliveryDistId <= 0) {
        bot_error(422, 'MISSING_LOCATION', 'Data kota/kecamatan jemput & tujuan belum tersedia.');
    }

    $startDate = trim((string) ($body['start_date'] ?? $date));
    $endDate   = trim((string) ($body['end_date'] ?? ($startDate !== '' ? $startDate : $date)));
    if ($startDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
        bot_error(400, 'INVALID_DATE', 'Format start_date harus YYYY-MM-DD.');
    }
    if ($endDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
        bot_error(400, 'INVALID_DATE', 'Format end_date harus YYYY-MM-DD.');
    }
    $rentalDays = $bType === 'rental'
        ? rental_duration_days($startDate !== '' ? $startDate : $date, $endDate !== '' ? $endDate : ($startDate !== '' ? $startDate : $date))
        : 0;

    // Hitung harga total (perhatikan tarif kategori, satuan tarif per_seat/per_vehicle/per_package/per_day & biaya radius)
    $ruteTariffPrice = (float) ($rute['price'] ?? 0);
    $radiusExtra     = 0.0;
    $quote           = null;
    if ($rute) {
        $quote = rute_calculate_travel_quote(
            $cid,
            $rute,
            $catVehicleId,
            $seats,
            $pickupDistId,
            $deliveryDistId,
            $rentalDays
        );
        $ruteTariffPrice = $quote['unit_price'];
        $radiusExtra     = (float) ($quote['radius_extra'] ?? 0.0);
    }
    $qtyFactor = $bType === 'rental' ? $rentalDays : $seats;
    $billQty = isset($quote['billable_qty'])
        ? (int) $quote['billable_qty']
        : category_pricing_unit_multiplier(category_pricing_unit_for_id($cid, $catVehicleId), $qtyFactor);
    $unitPrice = isset($body['price']) && is_numeric($body['price'])
        ? (float) $body['price']
        : $ruteTariffPrice;
    $totalPrice = isset($body['total_price']) && is_numeric($body['total_price'])
        ? (float) $body['total_price']
        : round(($unitPrice * $billQty) + $radiusExtra, 2);

    if ($totalPrice <= 0) {
        bot_error(400, 'INVALID_PRICE', 'Harga rute/booking harus lebih dari Rp 0. Pilih rute yang valid.');
    }

    $pickupAddr   = mb_substr(trim((string) ($body['pickup_address'] ?? 'Titik jemput sesuai kesepakatan WA')), 0, 2000);
    $deliveryAddr = mb_substr(trim((string) ($body['delivery_address'] ?? 'Titik antar sesuai kesepakatan WA')), 0, 2000);
    $note         = mb_substr(trim((string) ($body['note'] ?? ("Auto-order via WhatsApp ({$seats} kursi)"))), 0, 2000);

    try {
        $createData = [
            'company_id'                 => $cid,
            'branch_id'                  => $branchId,
            'date'                       => $date,
            'time'                       => $time,
            'start_date'                 => $startDate !== '' ? $startDate : $date,
            'end_date'                   => $endDate !== '' ? $endDate : ($startDate !== '' ? $startDate : $date),
            'trip'                       => (float) ($body['trip'] ?? 1),
            'bbm'                        => 0.0,
            'pickup_address'             => $pickupAddr,
            'pickup_point_city_id'       => $pickupCityId ?: null,
            'pickup_point_district_id'   => $pickupDistId,
            'delivery_address'           => $deliveryAddr,
            'delivery_point_city_id'     => $deliveryCityId ?: null,
            'delivery_point_district_id' => $deliveryDistId,
            'total_price'                => $totalPrice,
            'category_vehicle_id'        => $catVehicleId,
            'vehicle_id'                 => null,
            'passenger_id'               => $primaryPaxId,
            'passenger_ids'              => $paxIds,
            'note'                       => $note,
            'created_user'               => 'hermes-bot',
        ];
        $created = booking_create($bType, $createData);
    } catch (Throwable $e) {
        bot_error(500, 'BOOKING_CREATE_FAILED', 'Gagal membuat pesanan: ' . $e->getMessage());
    }

    $replyDataBase = [
        'date'         => $date,
        'time'         => substr($time, 0, 5),
        'seats'        => $seats,
        'radius_extra' => bot_money($radiusExtra),
    ];
}

$inv = invoice_find((int) $created['invoice_id']);
$docNo = (string) $created['document_number'];
$baseUrl = bot_base_url();

// Opsional: langsung buat order QRIS Dinamis bila perusahaan memiliki channel QRIS aktif
$wantQris = !isset($body['create_qris']) || (bool) $body['create_qris'];
$qrisInfo = null;
if ($wantQris && $inv) {
    $channel = gateway_active_channel($cid, isset($body['provider']) ? (string) $body['provider'] : null);
    if ($channel) {
        $fee    = gateway_fee($channel, (float) $inv['total']);
        $charge = gateway_charge_total($channel, (float) $inv['total']);
        $ordId  = gateway_make_order_id((int) $inv['id']);
        $qRes   = gateway_create($channel, $ordId, $charge, 'Tiket ' . $docNo);
        if ($qRes['ok']) {
            gateway_store_order($cid, (int) $channel['id'], $ordId, $inv, $charge, $qRes['data'], 'whatsapp_bot', 'hermes-bot');
            $qTotal = (float) $qRes['data']['total_amount'];
            $qUnique = max(0.0, round($qTotal - $charge, 2));
            $qrisInfo = [
                'order_id'       => $ordId,
                'provider'       => $channel['provider'],
                'channel_name'   => $channel['name'],
                'qris_image_url' => $qRes['data']['qris_url'],
                'qris_string'    => $qRes['data']['qris_string'] ?? null,
                'breakdown'      => [
                    'bill'        => bot_money((float) $inv['total']),
                    'fee'         => bot_money($fee),
                    'unique_code' => (int) $qUnique,
                ],
                'total'          => bot_money($qTotal),
                'expires_at'     => $qRes['data']['expired_at'] ?? null,
            ];
        }
    }
}

bot_reply(201, array_merge([
    'company'         => ['id' => $cid, 'code' => $company['code'], 'name' => $company['name']],
    'booking_id'      => (int) $created['id'],
    'booking_type'    => $bType,
    'document_number' => $docNo,
    'invoice_id'      => (int) $created['invoice_id'],
    'invoice_no'      => $inv['invoice_no'] ?? null,
    'passenger_name'  => $primaryPax['name'],
], $replyDataBase, [
    'total'           => bot_money((float) ($inv['total'] ?? $totalPrice)),
    'booking_status'  => 'draft',
    'payment_status'  => 'unpaid',
    'tiket_url'       => $baseUrl . '/tiket.php?no=' . rawurlencode($docNo) . '&company=' . rawurlencode($company['code']),
    'verifikasi_url'  => $baseUrl . '/verifikasi.php?no=' . rawurlencode($docNo) . '&company=' . rawurlencode($company['code']),
    'pay_web_url'     => $baseUrl . '/pages/finance/invoices/gateway_pay.php?no=' . rawurlencode($docNo),
    'qris'            => $qrisInfo,
    'payment_methods' => bot_payment_methods($cid),
]));

