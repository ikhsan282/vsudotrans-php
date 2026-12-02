<?php
/**
 * Endpoint daftar paket wisata, jadwal open trip mendatang & tier harga private
 * untuk Mode 3 Studio Konten (Poster Jadwal & Promo 1080x1350).
 */
require_once __DIR__ . '/../../config/config.php';
require_login();

header('Content-Type: application/json; charset=UTF-8');

$reqCid = (int) ($_GET['company_id'] ?? 0);
if (is_super_admin() && $reqCid > 0) {
    $cid = $reqCid;
} else {
    $cid = (int) (active_company_id() ?? 0);
}
if ($cid > 0) {
    assert_company_access($cid);
}

if ($cid <= 0) {
    echo json_encode(['ok' => true, 'company_id' => 0, 'packages' => []]);
    exit;
}

$db = db();

$stPkg = $db->prepare(
    'SELECT id, code, name, name_en, trip_mode, destination, meeting_point, duration_days, duration_nights, open_trip_price
       FROM tour_packages
      WHERE company_id = ? AND is_active = 1
      ORDER BY (trip_mode = \'open_trip\') DESC, id ASC'
);
$stPkg->bind_param('i', $cid);
$stPkg->execute();
$pkgs = $stPkg->get_result()->fetch_all(MYSQLI_ASSOC);
$stPkg->close();

$monthsId = [
    1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun',
    7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
];
$fmtRange = static function (string $s, string $e) use ($monthsId): string {
    $t1 = strtotime($s);
    if (!$t1) {
        return $s;
    }
    $t2 = $e !== '' ? strtotime($e) : $t1;
    if (!$t2 || $t2 < $t1) {
        $t2 = $t1;
    }
    $d1 = date('d', $t1);
    $d2 = date('d', $t2);
    $m1 = $monthsId[(int) date('n', $t1)] ?? date('M', $t1);
    $m2 = $monthsId[(int) date('n', $t2)] ?? date('M', $t2);
    $y1 = date('Y', $t1);
    $y2 = date('Y', $t2);
    if ($s === $e || $e === '') {
        return "{$d1} {$m1} {$y1}";
    }
    if ($m1 === $m2 && $y1 === $y2) {
        return "{$d1}–{$d2} {$m1} {$y1}";
    }
    if ($y1 === $y2) {
        return "{$d1} {$m1}–{$d2} {$m2} {$y1}";
    }
    return "{$d1} {$m1} {$y1}–{$d2} {$m2} {$y2}";
};

$fmtK = static function (float $amt): string {
    if ($amt <= 0) {
        return 'Hubungi Admin';
    }
    if ($amt >= 1000 && fmod($amt, 1000) < 0.01) {
        return 'Rp ' . number_format($amt / 1000, 0, ',', '.') . 'K';
    }
    return 'Rp ' . number_format($amt, 0, ',', '.');
};

$fmtFull = static function (float $amt): string {
    if ($amt <= 0) {
        return 'Hubungi Admin';
    }
    return 'Rp ' . number_format($amt, 0, ',', '.');
};

// Cek ketersediaan kolom variant_options secara aman (kompatibel lintas versi migrasi)
$hasVariantCol = false;
$colRes = $db->query("SHOW COLUMNS FROM `tour_package_items` LIKE 'variant_options'");
if ($colRes) {
    $hasVariantCol = $colRes->num_rows > 0;
    $colRes->close();
}

$itemCols = $hasVariantCol
    ? 'name, category, sell_price, variant_options'
    : 'name, category, sell_price, NULL AS variant_options';

$stItems = $db->prepare(
    "SELECT {$itemCols}
       FROM tour_package_items
      WHERE company_id = ? AND package_id = ?
      ORDER BY sort_order ASC, id ASC"
);

$stSch = $db->prepare(
    "SELECT ts.id, ts.code, ts.start_date, ts.end_date, ts.quota_max, ts.price_per_pax_override, ts.status,
            COALESCE((
                SELECT SUM(GREATEST(1, COALESCE(tb.pax_count, 1)))
                  FROM tour_bookings tb
                 WHERE tb.schedule_id = ts.id
                   AND COALESCE((SELECT h.to_status FROM booking_status_history h WHERE h.booking_type = 'tour' AND h.booking_id = tb.id ORDER BY h.changed_at DESC, h.id DESC LIMIT 1), '') != 'cancelled'
            ), 0) AS booked_pax
       FROM tour_schedules ts
      WHERE ts.company_id = ? AND ts.package_id = ? AND ts.status != 'cancelled' AND ts.start_date >= CURDATE()
      ORDER BY ts.start_date ASC, ts.id ASC
      LIMIT 6"
);
$stSchFallback = $db->prepare(
    "SELECT ts.id, ts.code, ts.start_date, ts.end_date, ts.quota_max, ts.price_per_pax_override, ts.status,
            0 AS booked_pax
       FROM tour_schedules ts
      WHERE ts.company_id = ? AND ts.package_id = ? AND ts.status != 'cancelled'
      ORDER BY ts.start_date DESC, ts.id DESC
      LIMIT 6"
);
$stTier = $db->prepare(
    'SELECT pax_count, price_per_pax, total_price, note
       FROM tour_package_tiers
      WHERE company_id = ? AND package_id = ?
      ORDER BY pax_count ASC
      LIMIT 6'
);

$out = [];
foreach ($pkgs as $p) {
    $pid   = (int) $p['id'];
    $baseP = (float) ($p['open_trip_price'] ?? 0);

    $stSch->bind_param('ii', $cid, $pid);
    $stSch->execute();
    $schRows = $stSch->get_result()->fetch_all(MYSQLI_ASSOC);
    if (!$schRows) {
        $stSchFallback->bind_param('ii', $cid, $pid);
        $stSchFallback->execute();
        $schRows = array_reverse($stSchFallback->get_result()->fetch_all(MYSQLI_ASSOC));
    }

    $schedules = [];
    foreach ($schRows as $s) {
        $price = $s['price_per_pax_override'] !== null ? (float) $s['price_per_pax_override'] : $baseP;
        $qMax  = (int) ($s['quota_max'] ?? 0);
        $bkd   = (int) ($s['booked_pax'] ?? 0);
        $rem   = max(0, $qMax - $bkd);
        $note  = $s['status'] === 'full' || ($qMax > 0 && $rem === 0)
            ? 'Penuh'
            : ($qMax > 0 ? "Sisa {$rem} seat" : 'Tersedia');
        $schedules[] = [
            'id'         => (int) $s['id'],
            'date_label' => $fmtRange((string) $s['start_date'], (string) ($s['end_date'] ?? '')),
            'price'      => $price,
            'price_text' => $fmtK($price),
            'remaining'  => $rem,
            'status'     => (string) $s['status'],
            'note'       => $note,
        ];
    }

    $stTier->bind_param('ii', $cid, $pid);
    $stTier->execute();
    $tierRows = $stTier->get_result()->fetch_all(MYSQLI_ASSOC);
    $tiers = [];
    $minTierPrice = null;
    foreach ($tierRows as $t) {
        $pp = (float) $t['price_per_pax'];
        if ($minTierPrice === null || ($pp > 0 && $pp < $minTierPrice)) {
            $minTierPrice = $pp;
        }
        $tiers[] = [
            'pax_count'  => (int) $t['pax_count'],
            'label'      => (int) $t['pax_count'] . ' Orang',
            'price'      => $pp,
            'price_text' => $fmtK($pp) . ' / pax',
            'note'       => trim((string) ($t['note'] ?? '')) ?: 'Private Group',
        ];
    }

    $durDays   = (int) ($p['duration_days'] ?? 2);
    $durNights = (int) ($p['duration_nights'] ?? 1);
    $durLabel  = $durNights > 0 ? "{$durDays} HARI {$durNights} MALAM" : "{$durDays} HARI";
    $headlinePrice = $baseP > 0 ? $baseP : (float) ($minTierPrice ?? 0);

    // Tarik item paket wisata untuk highlight fasilitas/destinasi & kalkulasi dual-opsi kapal
    $highlights      = [];
    $variantDelta    = 0.0;
    $hasBoatVariants = false;
    $defaultVarLbl   = '';
    $upgradeVarLbl   = '';

    if ($stItems) {
        $stItems->bind_param('ii', $cid, $pid);
        $stItems->execute();
        $itemRows = $stItems->get_result()->fetch_all(MYSQLI_ASSOC);
        foreach ($itemRows as $ir) {
            $iName = trim((string) ($ir['name'] ?? ''));
            $iCat  = (string) ($ir['category'] ?? 'wajib');
            if ($iName !== '' && $iCat === 'wajib' && count($highlights) < 5) {
                $cleanName = preg_replace('/\s*\(.*?\)\s*/', ' ', $iName);
                $cleanName = trim(preg_replace('/\s+/', ' ', (string) $cleanName));
                if ($cleanName !== '' && !in_array($cleanName, $highlights, true)) {
                    $highlights[] = $cleanName;
                }
            }
            $rawVar = trim((string) ($ir['variant_options'] ?? ''));
            if ($rawVar !== '' && str_starts_with($rawVar, '[')) {
                $decoded = json_decode($rawVar, true);
                if (is_array($decoded) && count($decoded) >= 2) {
                    $defVar = $decoded[0];
                    $maxVar = $decoded[0];
                    foreach ($decoded as $vr) {
                        if (!is_array($vr)) continue;
                        if (!empty($vr['is_default'])) {
                            $defVar = $vr;
                        }
                        if ((float) ($vr['sell_price'] ?? 0) > (float) ($maxVar['sell_price'] ?? 0)) {
                            $maxVar = $vr;
                        }
                    }
                    $defSell = (float) ($defVar['sell_price'] ?? 0);
                    $maxSell = (float) ($maxVar['sell_price'] ?? 0);
                    if ($maxSell > $defSell) {
                        $hasBoatVariants = true;
                        $variantDelta += ($maxSell - $defSell);
                        if ($defaultVarLbl === '') {
                            $defaultVarLbl = trim((string) ($defVar['label'] ?? 'Traditional'));
                        }
                        if ($upgradeVarLbl === '') {
                            $upgradeVarLbl = trim((string) ($maxVar['label'] ?? 'SpeedBoat'));
                        }
                    }
                }
            }
        }
    }

    $mpRaw = trim((string) ($p['meeting_point'] ?? ''));
    if ($hasBoatVariants && $variantDelta > 0 && $headlinePrice > 0) {
        $opt2Price = $headlinePrice + $variantDelta;
        $dualOptions = [
            [
                'title'       => 'VIA ANGKE',
                'sub'         => ($defaultVarLbl ?: 'Traditional') . ' (Kapal Fery)',
                'price'       => $headlinePrice,
                'price_text'  => $fmtFull($headlinePrice),
                'start_point' => 'Start ' . ($mpRaw !== '' ? $mpRaw : 'Pelabuhan Kali Adem, Angke'),
            ],
            [
                'title'       => 'VIA SPEEDBOAT',
                'sub'         => ($upgradeVarLbl ?: 'Premium SpeedBoat') . ' (Dermaga Marina)',
                'price'       => $opt2Price,
                'price_text'  => $fmtFull($opt2Price),
                'start_point' => 'Start Dermaga Marina Ancol / Speedboat',
            ],
        ];
    } elseif (count($tiers) >= 2) {
        $t0 = $tiers[0];
        $t1 = $tiers[1];
        $p1 = $baseP > 0 ? $baseP : (float) $t0['price'];
        $p2 = (float) $t1['price'];
        $dualOptions = [
            [
                'title'       => $baseP > 0 ? 'OPEN TRIP' : strtoupper((string) $t0['label']),
                'sub'         => $baseP > 0 ? 'Gabung Rombongan' : (string) $t0['note'],
                'price'       => $p1,
                'price_text'  => $fmtFull($p1),
                'start_point' => 'Start ' . ($mpRaw !== '' ? $mpRaw : 'Meeting Point Utama'),
            ],
            [
                'title'       => strtoupper((string) $t1['label']),
                'sub'         => (string) ($t1['note'] ?: 'Private Group'),
                'price'       => $p2,
                'price_text'  => $fmtFull($p2),
                'start_point' => 'Tanggal Bebas • Rombongan Sendiri',
            ],
        ];
    } else {
        $dualOptions = [
            [
                'title'       => $p['trip_mode'] === 'open_trip' ? 'OPEN TRIP' : 'PAKET HEMAT',
                'sub'         => $durLabel,
                'price'       => $headlinePrice,
                'price_text'  => $headlinePrice > 0 ? $fmtFull($headlinePrice) : 'Hubungi Admin',
                'start_point' => 'Start ' . ($mpRaw !== '' ? $mpRaw : 'Meeting Point Utama'),
            ],
            [
                'title'       => 'PRIVATE TRIP',
                'sub'         => 'Grup & Keluarga (Bebas Tanggal)',
                'price'       => 0.0,
                'price_text'  => 'Hubungi Admin',
                'start_point' => 'Custom Jadwal & Rombongan',
            ],
        ];
    }

    $out[] = [
        'id'              => $pid,
        'code'            => (string) $p['code'],
        'name'            => (string) $p['name'],
        'trip_mode'       => (string) $p['trip_mode'],
        'destination'     => (string) ($p['destination'] ?? ''),
        'meeting_point'   => $mpRaw,
        'duration_label'  => $durLabel,
        'headline_price'  => $headlinePrice,
        'headline_text'   => $headlinePrice > 0 ? (($baseP > 0 ? 'CUMA ' : 'MULAI ') . str_replace('Rp ', '', $fmtK($headlinePrice))) : 'HUBUNGI ADMIN',
        'schedules'       => $schedules,
        'tiers'           => $tiers,
        'dual_options'    => $dualOptions,
        'highlights'      => $highlights,
    ];
}

if ($stItems) {
    $stItems->close();
}
$stSch->close();
$stSchFallback->close();
$stTier->close();

echo json_encode([
    'ok'         => true,
    'company_id' => $cid,
    'packages'   => $out,
]);
