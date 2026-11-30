<?php
/**
 * GET /api/bot/tours.php
 * Katalog Paket Wisata aktif (`tour_packages`), daftar tier harga, komponen fasilitas/varian,
 * jadwal Open Trip (`tour_schedules` + sisa kuota), brosur WhatsApp, serta simulasi harga (`?quote=1`).
 *
 * Hanya mengembalikan data publik untuk pelanggan/bot (HPP/modal mitra & margin internal disaring keluar).
 */
require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../includes/tour_service.php';
require_once __DIR__ . '/../../includes/payment_gateway.php';

$ctx     = bot_boot(['GET'], false);
$db      = $ctx['db'];
$company = $ctx['company'];
$cid     = (int) $company['id'];
tour_ensure_schema();
tour_ensure_saturday_open_trips($cid, 12, 50);

$reqPkgId    = (int) ($_GET['package_id'] ?? 0);
$reqPkgCode  = strtoupper(trim((string) ($_GET['package_code'] ?? '')));
$reqTripMode = strtolower(trim((string) ($_GET['trip_mode'] ?? '')));
$reqQ        = trim((string) ($_GET['q'] ?? ''));
$wantBrochure = !empty($_GET['include_brochure']) || $reqPkgId > 0 || $reqPkgCode !== '';

$sql = "SELECT *
          FROM tour_packages
         WHERE company_id = ? AND is_active = 1";
$types  = 'i';
$params = [$cid];

if ($reqPkgId > 0) {
    $sql     .= ' AND id = ?';
    $types   .= 'i';
    $params[] = $reqPkgId;
}
if ($reqPkgCode !== '') {
    $sql     .= ' AND UPPER(code) = ?';
    $types   .= 's';
    $params[] = $reqPkgCode;
}
if (in_array($reqTripMode, ['private', 'open_trip'], true)) {
    $sql     .= ' AND trip_mode = ?';
    $types   .= 's';
    $params[] = $reqTripMode;
}
if ($reqQ !== '') {
    $like     = '%' . $reqQ . '%';
    $sql     .= ' AND (code LIKE ? OR name LIKE ? OR name_en LIKE ? OR destination LIKE ? OR meeting_point LIKE ?)';
    $types   .= 'sssss';
    array_push($params, $like, $like, $like, $like, $like);
}
$sql .= ' ORDER BY trip_mode ASC, name ASC, id ASC';

$st = $db->prepare($sql);
$st->bind_param($types, ...$params);
$st->execute();
$rawPackages = $st->get_result()->fetch_all(MYSQLI_ASSOC);
$st->close();

$mapPublicVariants = static function (?string $rawJson): array {
    $vars = tour_parse_item_variants($rawJson);
    $out  = [];
    foreach ($vars as $v) {
        $out[] = [
            'label'      => (string) $v['label'],
            'sell_price' => bot_money((float) $v['sell_price']),
            'is_default' => !empty($v['is_default']),
        ];
    }
    return $out;
};

$loadedByPkgId = [];
$packages      = [];
$stSch = $db->prepare(
    "SELECT id, code, start_date, end_date, departure_time, meeting_point,
            quota_max, min_pax_go, price_per_pax_override, status
       FROM tour_schedules
      WHERE package_id = ? AND company_id = ?
        AND status IN ('open', 'confirmed')
        AND start_date >= CURDATE()
      ORDER BY start_date ASC, id ASC"
);

foreach ($rawPackages as $pkgRow) {
    $pid    = (int) $pkgRow['id'];
    $loaded = tour_package_load($pid, $cid);
    if (!$loaded) {
        continue;
    }
    $loadedByPkgId[$pid] = $loaded;

    $tiers = [];
    foreach ($loaded['tiers'] as $tr) {
        $tiers[] = [
            'pax_count'     => (int) $tr['pax_count'],
            'price_per_pax' => bot_money((float) $tr['price_per_pax']),
            'total_price'   => bot_money((float) $tr['total_price']),
            'note'          => $tr['note'] ?: null,
        ];
    }

    $items = [];
    foreach ($loaded['items'] as $it) {
        $items[] = [
            'package_item_id'    => (int) $it['id'],
            'name'               => (string) $it['name'],
            'name_en'            => ($it['name_en'] ?? '') !== '' ? (string) $it['name_en'] : null,
            'category'           => (string) ($it['category'] ?? 'wajib'),
            'calc_type'          => (string) ($it['calc_type'] ?? 'per_pax'),
            'min_pax'            => $it['min_pax'] !== null ? (int) $it['min_pax'] : null,
            'max_pax'            => $it['max_pax'] !== null ? (int) $it['max_pax'] : null,
            'pax_step'           => $it['pax_step'] !== null ? (int) $it['pax_step'] : null,
            'depends_on_item_id' => !empty($it['depends_on_item_id']) ? (int) $it['depends_on_item_id'] : null,
            'sell_price'         => bot_money((float) ($it['sell_price'] ?? 0)),
            'default_selected'   => !empty($it['default_selected']),
            'note'               => ($it['note'] ?? '') !== '' ? (string) $it['note'] : null,
            'variants'           => $mapPublicVariants($it['variant_options'] ?? null),
        ];
    }

    $schedules = [];
    $stSch->bind_param('ii', $pid, $cid);
    $stSch->execute();
    foreach ($stSch->get_result()->fetch_all(MYSQLI_ASSOC) as $sRow) {
        $sid   = (int) $sRow['id'];
        $stats = tour_schedule_quota_stats($sid);
        $pUnit = ($sRow['price_per_pax_override'] !== null && (float) $sRow['price_per_pax_override'] > 0)
            ? (float) $sRow['price_per_pax_override']
            : (float) ($pkgRow['open_trip_price'] ?? 0);
        $schedules[] = [
            'schedule_id'    => $sid,
            'code'           => (string) $sRow['code'],
            'start_date'     => (string) $sRow['start_date'],
            'end_date'       => (string) $sRow['end_date'],
            'departure_time' => !empty($sRow['departure_time']) ? substr((string) $sRow['departure_time'], 0, 5) : null,
            'meeting_point'  => ($sRow['meeting_point'] ?? '') !== '' ? (string) $sRow['meeting_point'] : (string) ($pkgRow['meeting_point'] ?? ''),
            'quota_max'      => (int) $stats['quota_max'],
            'booked_pax'     => (int) $stats['booked_pax'],
            'remaining_pax'  => (int) $stats['remaining_pax'],
            'price_per_pax'  => bot_money($pUnit),
            'status'         => (string) $sRow['status'],
        ];
    }

    $pkgEntry = [
        'package_id'      => $pid,
        'code'            => (string) $pkgRow['code'],
        'name'            => (string) $pkgRow['name'],
        'name_en'         => ($pkgRow['name_en'] ?? '') !== '' ? (string) $pkgRow['name_en'] : null,
        'trip_mode'       => (string) ($pkgRow['trip_mode'] ?? 'private'),
        'transport_mode'  => (string) ($pkgRow['transport_mode'] ?? 'partner_only'),
        'destination'     => (string) ($pkgRow['destination'] ?? ''),
        'meeting_point'   => (string) ($pkgRow['meeting_point'] ?? ''),
        'duration_days'   => (int) ($pkgRow['duration_days'] ?? 1),
        'duration_nights' => (int) ($pkgRow['duration_nights'] ?? 0),
        'open_trip_price' => bot_money((float) ($pkgRow['open_trip_price'] ?? 0)),
        'min_pax'         => (int) ($pkgRow['min_pax'] ?? 1),
        'max_pax'         => $pkgRow['max_pax'] !== null ? (int) $pkgRow['max_pax'] : null,
        'itinerary'       => $pkgRow['itinerary'] ?: null,
        'terms'           => $pkgRow['terms'] ?: null,
        'tiers'           => $tiers,
        'items'           => $items,
        'schedules'       => $schedules,
    ];
    if ($wantBrochure) {
        $pkgEntry['brochure_id'] = tour_generate_brochure_text($pid, $cid, 'id');
        $pkgEntry['brochure_en'] = tour_generate_brochure_text($pid, $cid, 'en');
    }
    $packages[] = $pkgEntry;
}
$stSch->close();

// Cabang aktif
$stBr = $db->prepare('SELECT id, code, name, phone_number FROM branches WHERE company_id = ? AND is_active = 1 ORDER BY id ASC');
$stBr->bind_param('i', $cid);
$stBr->execute();
$branches = $stBr->get_result()->fetch_all(MYSQLI_ASSOC);
$stBr->close();

// Simulasi harga (?quote=1)
$quoteResult = null;
if (!empty($_GET['quote'])) {
    $qLoaded = null;
    if ($reqPkgId > 0 && isset($loadedByPkgId[$reqPkgId])) {
        $qLoaded = $loadedByPkgId[$reqPkgId];
    } elseif ($reqPkgCode !== '') {
        foreach ($loadedByPkgId as $cand) {
            if (strtoupper((string) $cand['package']['code']) === $reqPkgCode) {
                $qLoaded = $cand;
                break;
            }
        }
    } elseif (count($loadedByPkgId) === 1) {
        $qLoaded = reset($loadedByPkgId);
    }

    if ($qLoaded) {
        $qPkg    = $qLoaded['package'];
        $qPid    = (int) $qPkg['id'];
        $defPax  = max(2, (int) ($qPkg['min_pax'] ?? 1));
        $rawPax  = $_GET['pax'] ?? ($_GET['pax_count'] ?? $defPax);
        $qPax    = max(1, min(200, (int) $rawPax));
        $qSchId  = !empty($_GET['schedule_id']) ? (int) $_GET['schedule_id'] : null;
        $schOv   = null;
        if ($qSchId !== null) {
            $stQs = $db->prepare('SELECT id, package_id, price_per_pax_override FROM tour_schedules WHERE id = ? AND company_id = ? LIMIT 1');
            $stQs->bind_param('ii', $qSchId, $cid);
            $stQs->execute();
            $qsRow = $stQs->get_result()->fetch_assoc();
            $stQs->close();
            if ($qsRow && (int) $qsRow['package_id'] === $qPid) {
                if ($qsRow['price_per_pax_override'] !== null && (float) $qsRow['price_per_pax_override'] > 0) {
                    $schOv = (float) $qsRow['price_per_pax_override'];
                }
            } else {
                $qSchId = null;
            }
        }

        $qOpts = ['schedule_price_override' => $schOv];

        if (isset($_GET['included_item_ids']) && $_GET['included_item_ids'] !== '') {
            $rawIds = is_array($_GET['included_item_ids'])
                ? $_GET['included_item_ids']
                : explode(',', (string) $_GET['included_item_ids']);
            $qOpts['included_item_ids'] = array_values(array_filter(array_map('intval', $rawIds), static fn (int $x): bool => $x > 0));
        }

        if (!empty($_GET['custom_qty'])) {
            if (is_array($_GET['custom_qty'])) {
                $qOpts['custom_qty'] = $_GET['custom_qty'];
            } elseif (is_string($_GET['custom_qty'])) {
                $decQty = json_decode($_GET['custom_qty'], true);
                if (is_array($decQty)) {
                    $qOpts['custom_qty'] = $decQty;
                }
            }
        }

        if (!empty($_GET['custom_variant'])) {
            if (is_array($_GET['custom_variant'])) {
                $qOpts['custom_variant'] = $_GET['custom_variant'];
            } elseif (is_string($_GET['custom_variant'])) {
                $rawVar = trim($_GET['custom_variant']);
                if (str_starts_with($rawVar, '{')) {
                    $decVar = json_decode($rawVar, true);
                    if (is_array($decVar)) {
                        $qOpts['custom_variant'] = $decVar;
                    }
                } else {
                    $varMap = [];
                    foreach (explode(',', $rawVar) as $pair) {
                        $pair = trim($pair);
                        if ($pair === '' || !str_contains($pair, ':')) {
                            continue;
                        }
                        [$k, $v] = array_map('trim', explode(':', $pair, 2));
                        if (ctype_digit($k) && $v !== '') {
                            $varMap[(int) $k] = $v;
                        }
                    }
                    if ($varMap) {
                        $qOpts['custom_variant'] = $varMap;
                    }
                }
            }
        }

        $calc = tour_calculate_quote($qPkg, $qLoaded['items'], $qLoaded['tiers'], $qPax, $qOpts);

        $pubItems = [];
        foreach ($calc['items_resolved'] as $ri) {
            $pubVars = [];
            foreach ($ri['variants'] ?? [] as $vr) {
                $pubVars[] = [
                    'label'      => (string) $vr['label'],
                    'sell_price' => bot_money((float) $vr['sell_price']),
                    'is_default' => !empty($vr['is_default']),
                ];
            }
            $pubItems[] = [
                'package_item_id'  => (int) $ri['package_item_id'],
                'name'             => (string) $ri['name'],
                'name_en'          => ($ri['name_en'] ?? '') !== '' ? (string) $ri['name_en'] : null,
                'selected_variant' => $ri['selected_variant'],
                'variants'         => $pubVars,
                'category'         => (string) $ri['category'],
                'calc_type'        => (string) $ri['calc_type'],
                'is_included'      => !empty($ri['is_included']),
                'qty'              => (int) $ri['qty'],
                'unit_sell'        => bot_money((float) $ri['unit_sell']),
                'subtotal_sell'    => bot_money((float) $ri['subtotal_sell']),
                'note'             => ($ri['note'] ?? '') !== '' ? (string) $ri['note'] : null,
            ];
        }

        $pubExcluded = [];
        foreach ($calc['excluded_items'] as $ex) {
            $pubExcluded[] = [
                'package_item_id' => (int) $ex['package_item_id'],
                'name'            => (string) $ex['name'],
                'name_en'         => ($ex['name_en'] ?? '') !== '' ? (string) $ex['name_en'] : null,
                'calc_type'       => (string) $ex['calc_type'],
                'unit_sell'       => bot_money((float) $ex['unit_sell']),
                'note'            => ($ex['note'] ?? '') !== '' ? (string) $ex['note'] : null,
            ];
        }

        $quoteResult = [
            'package_id'      => $qPid,
            'package_code'    => (string) $qPkg['code'],
            'package_name'    => (string) $qPkg['name'],
            'trip_mode'       => (string) ($calc['trip_mode'] ?? 'private'),
            'pax_count'       => (int) $calc['pax_count'],
            'schedule_id'     => $qSchId,
            'pricing_source'  => (string) $calc['pricing_source'],
            'base_sell_total' => bot_money((float) $calc['base_sell_total']),
            'addon_total'     => bot_money((float) $calc['addon_total']),
            'discount_amount' => bot_money((float) $calc['discount_amount']),
            'total'           => bot_money((float) $calc['total_price']),
            'price_per_pax'   => bot_money((float) $calc['price_per_pax']),
            'items'           => $pubItems,
            'excluded_items'  => $pubExcluded,
        ];
    }
}

$reply = [
    'company'                => ['id' => $cid, 'code' => $company['code'], 'name' => $company['name']],
    'packages'               => $packages,
    'branches'               => $branches,
    'dynamic_qris_available' => gateway_active_channel($cid) !== null,
    'payment_methods'        => bot_payment_methods($cid),
];
if ($quoteResult !== null) {
    $reply['quote'] = $quoteResult;
}
bot_reply(200, $reply);
