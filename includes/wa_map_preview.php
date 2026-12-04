<?php
/**
 * Helper Preview Peta Mini & Alamat Ringkas untuk kartu lokasi Google Maps di Inbox WA.
 * Fitur:
 * - Whitelist ketat URL Google Maps & Google shortlink (anti-SSRF).
 * - Resolve shortlink (`maps.app.goo.gl`, `goo.gl/maps`) hop-per-hop secara aman.
 * - Ekstraksi koordinat & nama tempat dari URL Google Maps.
 * - Reverse geocode Nominatim OSM + cache disk 30 hari.
 * - Render komposit PNG peta mini `320x140` via GD dari tile Carto Voyager / OSM + pin lokasi.
 */

const WA_MAP_CACHE_TTL = 2592000; // 30 hari

/** Validasi ketat apakah URL merupakan tautan Google Maps yang diizinkan. */
function wa_map_is_allowed_url(string $url): bool
{
    $u = trim($url);
    if ($u === '' || strlen($u) > 2048) {
        return false;
    }
    $parts = @parse_url($u);
    if (!is_array($parts)) {
        return false;
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    if ($scheme !== 'http' && $scheme !== 'https') {
        return false;
    }
    $host = strtolower((string) ($parts['host'] ?? ''));
    $path = (string) ($parts['path'] ?? '');
    if ($host === 'maps.google.com' || $host === 'maps.app.goo.gl') {
        return true;
    }
    if (($host === 'www.google.com' || $host === 'google.com' || $host === 'goo.gl') && str_starts_with($path, '/maps')) {
        return true;
    }
    return false;
}

/**
 * Ekstrak koordinat `lat`, `lng`, `place_name`, dan `zoom` langsung dari URL Google Maps.
 *
 * @return array{lat:?float,lng:?float,place_name:string,zoom:int}
 */
function wa_map_extract_from_url(string $url): array
{
    $lat   = null;
    $lng   = null;
    $zoom  = 15;
    $place = '';

    // 1. Prioritaskan pin akurat (!3dlat!4dlng)
    if (preg_match('/!3d(-?\d+(?:\.\d+)?)!4d(-?\d+(?:\.\d+)?)/', $url, $m)) {
        $lat = (float) $m[1];
        $lng = (float) $m[2];
    } elseif (preg_match('/[?&](?:q|ll|query)=(-?\d+(?:\.\d+)?)[,%2C]+(-?\d+(?:\.\d+)?)/i', $url, $m)) {
        $lat = (float) $m[1];
        $lng = (float) $m[2];
    } elseif (preg_match('#/search/(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)#', $url, $m)) {
        $lat = (float) $m[1];
        $lng = (float) $m[2];
    } elseif (preg_match('/@(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)(?:,(\d+(?:\.\d+)?)z)?/', $url, $m)) {
        $lat = (float) $m[1];
        $lng = (float) $m[2];
        if (!empty($m[3])) {
            $zoom = (int) round((float) $m[3]);
        }
    }

    if (preg_match('/,(\d+(?:\.\d+)?)z/', $url, $mz)) {
        $zoom = (int) round((float) $mz[1]);
    }
    $zoom = max(12, min(16, $zoom));

    if (preg_match('#/place/([^/@?]+)#', $url, $mp)) {
        $decoded = urldecode(str_replace('+', ' ', $mp[1]));
        $decoded = trim((string) preg_replace('/\s+/', ' ', $decoded));
        if ($decoded !== '' && !preg_match('/^-?\d+\.\d+,\s*-?\d+\.\d+$/', $decoded)) {
            $place = $decoded;
        }
    }

    if ($lat !== null && $lng !== null) {
        if ($lat < -85.0 || $lat > 85.0 || $lng < -180.0 || $lng > 180.0) {
            $lat = null;
            $lng = null;
        }
    }

    return [
        'lat'        => $lat,
        'lng'        => $lng,
        'place_name' => $place,
        'zoom'       => $zoom,
    ];
}

/** Cek apakah URL adalah shortlink Google Maps yang perlu resolve redirect. */
function wa_map_is_shortlink(string $url): bool
{
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    return $host === 'maps.app.goo.gl' || $host === 'goo.gl';
}

/**
 * Ikuti redirect shortlink Google Maps secara aman (manual hop-per-hop maks 5 hop,
 * memvalidasi setiap redirect target terhadap `wa_map_is_allowed_url()`).
 */
function wa_map_resolve_shortlink(string $url): string
{
    $ext = wa_map_extract_from_url($url);
    if ($ext['lat'] !== null && $ext['lng'] !== null) {
        return $url;
    }
    if (!wa_map_is_allowed_url($url) || !wa_map_is_shortlink($url) || !function_exists('curl_init')) {
        return $url;
    }

    $cur = $url;
    for ($hop = 0; $hop < 5; $hop++) {
        $ch = curl_init($cur);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_NOBODY         => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT        => 4,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; VSudoTrans-WAInbox/1.0)',
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $loc  = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        if ($loc === '' && is_string($resp) && preg_match('/^Location:\s*(.+)$/mi', $resp, $lm)) {
            $loc = trim($lm[1]);
        }
        curl_close($ch);

        if ($code >= 300 && $code < 400 && $loc !== '') {
            if (!preg_match('#^https?://#i', $loc)) {
                $base = parse_url($cur);
                $loc  = ($base['scheme'] ?? 'https') . '://' . ($base['host'] ?? '') . '/' . ltrim($loc, '/');
            }
            if (!wa_map_is_allowed_url($loc)) {
                break;
            }
            $cur = $loc;
            $check = wa_map_extract_from_url($cur);
            if ($check['lat'] !== null && $check['lng'] !== null) {
                break;
            }
            continue;
        }
        break;
    }

    return $cur;
}

/** Pastikan folder cache + `.htaccess` `Deny from all` tersedia. */
function wa_map_ensure_cache_dir(string $cacheDir): void
{
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0750, true);
    }
    $hta = $cacheDir . '/.htaccess';
    if (is_dir($cacheDir) && !is_file($hta)) {
        @file_put_contents($hta, "Deny from all\n", LOCK_EX);
    }
}

/**
 * Reverse geocode koordinat melalui Nominatim OSM (dengan cache 30 hari).
 *
 * @return array{title:string,area:string,address:string}
 */
function wa_map_reverse_geocode(float $lat, float $lng, string $cacheDir): array
{
    wa_map_ensure_cache_dir($cacheDir);
    $keyFile = $cacheDir . '/rev_' . md5(sprintf('%.4f,%.4f', $lat, $lng)) . '.json';
    if (is_file($keyFile) && (time() - (int) @filemtime($keyFile)) < WA_MAP_CACHE_TTL) {
        $raw = @file_get_contents($keyFile);
        $dec = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($dec) && isset($dec['address'])) {
            return [
                'title'   => (string) ($dec['title'] ?? ''),
                'area'    => (string) ($dec['area'] ?? ''),
                'address' => (string) ($dec['address'] ?? ''),
            ];
        }
    }

    $empty = ['title' => '', 'area' => '', 'address' => ''];
    if (!function_exists('curl_init')) {
        return $empty;
    }

    $nomUrl = 'https://nominatim.openstreetmap.org/reverse?format=jsonv2'
        . '&lat=' . rawurlencode(sprintf('%.6F', $lat))
        . '&lon=' . rawurlencode(sprintf('%.6F', $lng))
        . '&zoom=16&addressdetails=1&accept-language=id';

    $ch = curl_init($nomUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 4,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_USERAGENT      => 'VSudoTrans-WAInbox/1.0 (admin@vsudotrans.biz.id)',
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($code !== 200 || !is_string($body) || $body === '') {
        return $empty;
    }
    $j = json_decode($body, true);
    if (!is_array($j)) {
        return $empty;
    }

    $a = is_array($j['address'] ?? null) ? $j['address'] : [];
    $road = trim((string) ($a['road'] ?? ($a['pedestrian'] ?? ($a['neighbourhood'] ?? ($a['hamlet'] ?? '')))));
    $sub  = trim((string) ($a['suburb'] ?? ($a['village'] ?? ($a['town'] ?? ($a['city_district'] ?? '')))));
    $city = trim((string) ($a['city'] ?? ($a['county'] ?? ($a['municipality'] ?? ($a['state_district'] ?? '')))));
    $prov = trim((string) ($a['state'] ?? ''));
    $name = trim((string) ($j['name'] ?? ''));

    $addrParts = array_values(array_unique(array_filter([$road, $sub, $city, $prov], static fn(string $v): bool => $v !== '')));
    $addrStr   = $addrParts ? implode(', ', $addrParts) : trim((string) ($j['display_name'] ?? ''));
    if (mb_strlen($addrStr, 'UTF-8') > 140) {
        $addrStr = mb_substr($addrStr, 0, 137, 'UTF-8') . '...';
    }
    $areaParts = array_values(array_unique(array_filter([$sub, $city], static fn(string $v): bool => $v !== '')));
    $areaStr   = implode(', ', $areaParts);
    $titleStr  = $name !== '' ? $name : ($areaStr !== '' ? $areaStr : $city);

    $res = [
        'title'   => $titleStr,
        'area'    => $areaStr,
        'address' => $addrStr,
    ];
    if ($addrStr !== '') {
        @file_put_contents($keyFile, json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }
    return $res;
}

/**
 * Ambil beberapa tile raster secara paralel via `curl_multi` dengan fallback provider.
 *
 * @param array<int,array{x:int,y:int,dx:int,dy:int}> $tiles
 * @return array<int,string> Index sama dengan `$tiles`
 */
function wa_map_fetch_tiles_multi(int $zoom, array $tiles): array
{
    $out = [];
    if (!$tiles || !function_exists('curl_multi_init')) {
        return $out;
    }

    $hosts = ['a.basemaps.cartocdn.com', 'b.basemaps.cartocdn.com', 'c.basemaps.cartocdn.com'];
    $fetchBatch = static function (array $reqs) use ($zoom, $hosts): array {
        $mh      = curl_multi_init();
        $handles = [];
        foreach ($reqs as $idx => $meta) {
            $sub = $hosts[$idx % count($hosts)];
            $url = $meta['fallback']
                ? "https://tile.openstreetmap.org/{$zoom}/{$meta['x']}/{$meta['y']}.png"
                : "https://{$sub}/rastertiles/voyager/{$zoom}/{$meta['x']}/{$meta['y']}.png";
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 4,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_USERAGENT      => 'VSudoTrans-WAInbox/1.0 (admin@vsudotrans.biz.id)',
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$idx] = $ch;
        }
        $running = null;
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running && $status === CURLM_OK) {
                curl_multi_select($mh, 0.25);
            }
        } while ($running > 0 && $status === CURLM_OK);

        $res = [];
        foreach ($handles as $idx => $ch) {
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $bin  = curl_multi_getcontent($ch);
            if ($code === 200 && is_string($bin) && $bin !== '') {
                $res[$idx] = $bin;
            }
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $res;
    };

    $primaryReqs = [];
    foreach ($tiles as $idx => $t) {
        $primaryReqs[$idx] = ['x' => $t['x'], 'y' => $t['y'], 'fallback' => false];
    }
    $out = $fetchBatch($primaryReqs);

    // Fallback ke tile.openstreetmap.org jika ada tile yang gagal
    $missing = [];
    foreach ($tiles as $idx => $t) {
        if (!isset($out[$idx])) {
            $missing[$idx] = ['x' => $t['x'], 'y' => $t['y'], 'fallback' => true];
        }
    }
    if ($missing) {
        foreach ($fetchBatch($missing) as $idx => $bin) {
            $out[$idx] = $bin;
        }
    }

    return $out;
}

/**
 * Render gambar PNG peta mini (`320x140`) berpusat pada `(lat, lng)` + pin merah gaya Maps.
 */
function wa_map_render_preview_png(float $lat, float $lng, int $zoom, string $cacheDir): ?string
{
    if (!extension_loaded('gd')) {
        return null;
    }
    if ($lat < -85.0 || $lat > 85.0 || $lng < -180.0 || $lng > 180.0) {
        return null;
    }
    $zoom = max(10, min(17, $zoom));
    wa_map_ensure_cache_dir($cacheDir);

    $cacheFile = $cacheDir . '/tile_' . sprintf('%.4f_%.4f_z%d', $lat, $lng, $zoom) . '.png';
    if (is_file($cacheFile) && (time() - (int) @filemtime($cacheFile)) < WA_MAP_CACHE_TTL) {
        $cached = @file_get_contents($cacheFile);
        if (is_string($cached) && str_starts_with($cached, "\x89PNG")) {
            return $cached;
        }
    }

    $w = 320;
    $h = 140;
    $n = 1 << $zoom;

    // Proyeksi Web Mercator ke koordinat pixel global
    $latRad = deg2rad($lat);
    $xTileF = ($lng + 180.0) / 360.0 * $n;
    $yTileF = (1.0 - log(tan($latRad) + 1.0 / cos($latRad)) / M_PI) / 2.0 * $n;

    $cxPx = $xTileF * 256.0;
    $cyPx = $yTileF * 256.0;
    $topLeftX = $cxPx - ($w / 2.0);
    $topLeftY = $cyPx - ($h / 2.0);

    $minTx = (int) floor($topLeftX / 256.0);
    $maxTx = (int) floor(($topLeftX + $w - 1) / 256.0);
    $minTy = (int) floor($topLeftY / 256.0);
    $maxTy = (int) floor(($topLeftY + $h - 1) / 256.0);

    $tileList = [];
    for ($tx = $minTx; $tx <= $maxTx; $tx++) {
        for ($ty = $minTy; $ty <= $maxTy; $ty++) {
            if ($ty < 0 || $ty >= $n) {
                continue;
            }
            $wrapTx = (($tx % $n) + $n) % $n;
            $tileList[] = [
                'x'  => $wrapTx,
                'y'  => $ty,
                'dx' => (int) round(($tx * 256.0) - $topLeftX),
                'dy' => (int) round(($ty * 256.0) - $topLeftY),
            ];
        }
    }

    $tileBins = wa_map_fetch_tiles_multi($zoom, $tileList);
    if (!$tileBins) {
        return null;
    }

    $canvas = imagecreatetruecolor($w, $h);
    if (!$canvas) {
        return null;
    }
    imagealphablending($canvas, true);
    $bgCol = imagecolorallocate($canvas, 229, 236, 240);
    imagefill($canvas, 0, 0, $bgCol);

    $copiedAny = false;
    foreach ($tileList as $idx => $meta) {
        if (empty($tileBins[$idx])) {
            continue;
        }
        $tImg = @imagecreatefromstring($tileBins[$idx]);
        if ($tImg) {
            imagecopy($canvas, $tImg, $meta['dx'], $meta['dy'], 0, 0, imagesx($tImg), imagesy($tImg));
            imagedestroy($tImg);
            $copiedAny = true;
        }
    }
    if (!$copiedAny) {
        imagedestroy($canvas);
        return null;
    }

    // Gambar pin lokasi merah di pusat (160, 70)
    $px = 160;
    $py = 70;
    $shadowCol = imagecolorallocatealpha($canvas, 0, 0, 0, 92);
    imagefilledellipse($canvas, $px, $py + 2, 16, 7, $shadowCol);

    $red    = imagecolorallocate($canvas, 234, 67, 53);
    $darkR  = imagecolorallocate($canvas, 185, 40, 30);
    $white  = imagecolorallocate($canvas, 255, 255, 255);
    $tipY   = $py;
    $headY  = $py - 16;

    // Ekor segitiga pin
    imagefilledpolygon($canvas, [$px - 7, $headY + 3, $px + 7, $headY + 3, $px, $tipY], $red);
    // Kepala pin bertepi putih halus
    imagefilledellipse($canvas, $px, $headY, 20, 20, $white);
    imagefilledellipse($canvas, $px, $headY, 17, 17, $red);
    imageellipse($canvas, $px, $headY, 17, 17, $darkR);
    imagefilledellipse($canvas, $px, $headY, 6, 6, $white);

    // Watermark kecil di pojok kanan bawah
    $attrBg = imagecolorallocatealpha($canvas, 255, 255, 255, 45);
    $attrFg = imagecolorallocate($canvas, 60, 64, 67);
    imagefilledrectangle($canvas, $w - 72, $h - 14, $w - 2, $h - 2, $attrBg);
    imagestring($canvas, 1, $w - 68, $h - 12, 'OSM | CARTO', $attrFg);

    ob_start();
    imagepng($canvas, null, 6);
    $png = ob_get_clean();
    imagedestroy($canvas);

    if (!is_string($png) || !str_starts_with($png, "\x89PNG")) {
        return null;
    }
    @file_put_contents($cacheFile, $png, LOCK_EX);
    return $png;
}

/**
 * Resolve URL Google Maps lengkap -> koordinat, alamat ringkas, dan URL gambar preview lokal.
 *
 * @return array<string,mixed>
 */
function wa_map_resolve_preview(string $url, string $cacheDir, string $apiBaseUrl = ''): array
{
    $cleanUrl = trim($url);
    if (!wa_map_is_allowed_url($cleanUrl)) {
        return ['ok' => false, 'error' => 'URL lokasi bukan tautan Google Maps yang valid.'];
    }

    wa_map_ensure_cache_dir($cacheDir);
    $metaFile = $cacheDir . '/meta_' . sha1($cleanUrl) . '.json';
    if (is_file($metaFile) && (time() - (int) @filemtime($metaFile)) < WA_MAP_CACHE_TTL) {
        $raw = @file_get_contents($metaFile);
        $dec = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($dec) && !empty($dec['ok'])) {
            return $dec;
        }
    }

    $resolvedUrl = wa_map_resolve_shortlink($cleanUrl);
    $ext         = wa_map_extract_from_url($resolvedUrl);
    $lat         = $ext['lat'];
    $lng         = $ext['lng'];
    $zoom        = (int) $ext['zoom'];
    $placeName   = trim((string) $ext['place_name']);

    if ($lat === null || $lng === null) {
        return ['ok' => false, 'error' => 'Koordinat belum dapat diekstrak dari tautan Maps ini.'];
    }

    $rev = wa_map_reverse_geocode($lat, $lng, $cacheDir);
    $title = $placeName !== '' ? $placeName : ($rev['title'] !== '' ? $rev['title'] : 'Lokasi Google Maps');
    $base  = $apiBaseUrl !== '' ? $apiBaseUrl : (APP_URL . '/api/wa/map_preview.php');
    $imgUrl = $base . '?mode=img&lat=' . rawurlencode(sprintf('%.6F', $lat))
        . '&lng=' . rawurlencode(sprintf('%.6F', $lng))
        . '&z=' . $zoom;

    $out = [
        'ok'           => true,
        'url'          => $cleanUrl,
        'resolved_url' => $resolvedUrl,
        'lat'          => round($lat, 6),
        'lng'          => round($lng, 6),
        'zoom'         => $zoom,
        'title'        => $title,
        'area'         => $rev['area'],
        'address'      => $rev['address'],
        'coords_label' => sprintf('%.5F, %.5F', $lat, $lng),
        'img_url'      => $imgUrl,
    ];

    if ($rev['address'] !== '') {
        @file_put_contents($metaFile, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }
    return $out;
}
