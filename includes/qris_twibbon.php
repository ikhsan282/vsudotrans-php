<?php
/**
 * Generator Twibbon QRIS Dinamis bermerek (900x1240 PNG + fallback SVG) untuk dikirim langsung ke WhatsApp.
 * Memanfaatkan `qr_encode_matrix()` lokal (tanpa ketergantungan eksternal) + PHP GD + font DejaVu Sans ter-bundle.
 */

require_once __DIR__ . '/qr_svg.php';
require_once __DIR__ . '/payment_gateway_direct.php';

/** Ekstrak Nama Merchant (Tag 59), Kota (Tag 60), dan NMID (Tag 26-51 sub-tag 02) dari string EMVCo QRIS. */
function qris_extract_meta(string $qrisString): array
{
    $meta = [
        'merchant_name' => '',
        'merchant_city' => '',
        'nmid'          => '',
    ];
    $clean = preg_replace('/[\r\n\t]+/', '', trim($qrisString)) ?? '';
    if ($clean === '') {
        return $meta;
    }
    $tlvs = qris_parse_tlv($clean);
    if (!$tlvs) {
        return $meta;
    }

    $tag51Nmid = '';
    $anyNmid   = '';
    foreach ($tlvs as [$tag, $val]) {
        if ($tag === '59' && $val !== '') {
            $meta['merchant_name'] = trim($val);
        } elseif ($tag === '60' && $val !== '') {
            $meta['merchant_city'] = trim($val);
        } else {
            $num = (int) $tag;
            if ($num >= 26 && $num <= 51 && $val !== '') {
                $sub = qris_parse_tlv($val);
                if ($sub) {
                    foreach ($sub as [$sTag, $sVal]) {
                        if ($sTag === '02' && $sVal !== '') {
                            if ($tag === '51') {
                                $tag51Nmid = trim($sVal);
                            } elseif ($anyNmid === '' && str_starts_with(strtoupper(trim($sVal)), 'ID')) {
                                $anyNmid = trim($sVal);
                            }
                        }
                    }
                }
            }
        }
    }
    $meta['nmid'] = $tag51Nmid !== '' ? $tag51Nmid : $anyNmid;
    return $meta;
}

/** Lokasi font TrueType ter-bundle Dompdf (`DejaVuSans` & `DejaVuSans-Bold`). */
function qris_ttf_paths(): array
{
    $dir = __DIR__ . '/vendor/dompdf/vendor/dompdf/dompdf/lib/fonts';
    return [
        'regular' => $dir . '/DejaVuSans.ttf',
        'bold'    => $dir . '/DejaVuSans-Bold.ttf',
    ];
}

/** Dekode Data URI menjadi binary mentah. */
function qris_decode_data_uri(string $uri): ?string
{
    if (!str_starts_with($uri, 'data:') || !str_contains($uri, ',')) {
        return null;
    }
    $parts = explode(',', $uri, 2);
    $raw = base64_decode($parts[1], true);
    return ($raw !== false && $raw !== '') ? $raw : null;
}

/** Gambar persegi panjang membulat padat (opsional garis tepi) pada resource GD. */
function qris_draw_rounded_rect($im, int $x1, int $y1, int $x2, int $y2, int $r, int $fillColor, ?int $borderColor = null): void
{
    $r = max(0, min($r, (int) floor(($x2 - $x1) / 2), (int) floor(($y2 - $y1) / 2)));
    if ($borderColor !== null) {
        qris_draw_rounded_rect($im, $x1, $y1, $x2, $y2, $r, $borderColor, null);
        qris_draw_rounded_rect($im, $x1 + 2, $y1 + 2, $x2 - 2, $y2 - 2, max(0, $r - 2), $fillColor, null);
        return;
    }
    if ($r === 0) {
        imagefilledrectangle($im, $x1, $y1, $x2, $y2, $fillColor);
        return;
    }
    imagefilledrectangle($im, $x1 + $r, $y1, $x2 - $r, $y2, $fillColor);
    imagefilledrectangle($im, $x1, $y1 + $r, $x2, $y2 - $r, $fillColor);
    $d = $r * 2;
    imagefilledellipse($im, $x1 + $r, $y1 + $r, $d, $d, $fillColor);
    imagefilledellipse($im, $x2 - $r, $y1 + $r, $d, $d, $fillColor);
    imagefilledellipse($im, $x1 + $r, $y2 - $r, $d, $d, $fillColor);
    imagefilledellipse($im, $x2 - $r, $y2 - $r, $d, $d, $fillColor);
}

/** Ukur lebar teks TTF. */
function qris_measure_text(float $size, string $font, string $text): int
{
    $box = @imagettfbbox($size, 0, $font, $text);
    if (!$box) {
        return 0;
    }
    return (int) abs($box[2] - $box[0]);
}

/** Gambar teks rata tengah dengan penyesuaian ukuran / ellipsis otomatis agar tidak melewati $maxWidth. */
function qris_draw_centered_text($im, float $size, int $baselineY, int $color, string $font, string $text, int $cx = 450, int $maxWidth = 760): void
{
    $text = trim($text);
    if ($text === '') {
        return;
    }
    $curSize = $size;
    while ($curSize > 10.0 && qris_measure_text($curSize, $font, $text) > $maxWidth) {
        $curSize -= 1.0;
    }
    while (mb_strlen($text, 'UTF-8') > 8 && qris_measure_text($curSize, $font, $text) > $maxWidth) {
        $text = rtrim(mb_substr($text, 0, mb_strlen($text, 'UTF-8') - 2, 'UTF-8')) . '…';
    }
    $w = qris_measure_text($curSize, $font, $text);
    $x = (int) round($cx - ($w / 2));
    imagettftext($im, $curSize, 0, $x, $baselineY, $color, $font, $text);
}

/** Gambar teks rata kiri dengan pemangkasan otomatis bila melebihi $maxWidth. */
function qris_draw_fitted_text($im, float $size, int $x, int $baselineY, int $color, string $font, string $text, int $maxWidth): void
{
    $text = trim($text);
    if ($text === '') {
        return;
    }
    while (mb_strlen($text, 'UTF-8') > 6 && qris_measure_text($size, $font, $text) > $maxWidth) {
        $text = rtrim(mb_substr($text, 0, mb_strlen($text, 'UTF-8') - 2, 'UTF-8')) . '…';
    }
    imagettftext($im, $size, 0, $x, $baselineY, $color, $font, $text);
}

/** Format nominal Rupiah ringkas untuk tampilan Twibbon. */
function qris_format_rupiah(float $amount): string
{
    return 'Rp ' . number_format((float) round($amount), 0, ',', '.');
}

/**
 * Render gambar Twibbon QRIS beresolusi tinggi (900x1240 PNG) memakai PHP GD.
 * Mengembalikan binary PNG atau `null` bila GD / FreeType / font tidak tersedia.
 */
function qris_render_twibbon_png(array $opts): ?string
{
    if (!extension_loaded('gd') || !function_exists('imagettftext') || !function_exists('imagepng')) {
        return null;
    }
    $fonts = qris_ttf_paths();
    if (!is_file($fonts['regular']) || !is_file($fonts['bold'])) {
        return null;
    }

    $qrisString    = trim((string) ($opts['qris_string'] ?? ''));
    $qrisUrl       = trim((string) ($opts['qris_url'] ?? ''));
    $companyName   = trim((string) ($opts['company_name'] ?? 'VSudoTrans')) ?: 'VSudoTrans';
    $companyCode   = trim((string) ($opts['company_code'] ?? ''));
    $companyLogo   = trim((string) ($opts['company_logo'] ?? ''));
    $docNo         = trim((string) ($opts['document_number'] ?? '-'));
    $paxName       = trim((string) ($opts['passenger_name'] ?? '-')) ?: '-';
    $totalAmount   = (float) ($opts['total_amount'] ?? 0);
    $uniqueCode    = (float) ($opts['unique_code'] ?? 0);
    $expiredLabel  = trim((string) ($opts['expired_label'] ?? ''));
    $channelName   = trim((string) ($opts['channel_name'] ?? 'QRIS Dinamis')) ?: 'QRIS Dinamis';

    $meta         = qris_extract_meta($qrisString);
    $merchantName = $meta['merchant_name'] !== '' ? strtoupper($meta['merchant_name']) : strtoupper($companyName);
    $nmid         = $meta['nmid'];

    $W = 900;
    $H = 1240;
    $im = imagecreatetruecolor($W, $H);
    if (!$im) {
        return null;
    }
    imagealphablending($im, true);
    imagesavealpha($im, false);

    // Palet warna
    $bgCanvas    = imagecolorallocate($im, 241, 245, 249); // #F1F5F9
    $white       = imagecolorallocate($im, 255, 255, 255);
    $cardBorder  = imagecolorallocate($im, 203, 213, 225); // #CBD5E1
    $navy        = imagecolorallocate($im, 15, 23, 42);    // #0F172A
    $navyLight   = imagecolorallocate($im, 30, 41, 59);    // #1E293B
    $crimson     = imagecolorallocate($im, 220, 38, 38);   // #DC2626
    $slateDark   = imagecolorallocate($im, 17, 24, 39);    // #111827
    $slateMuted  = imagecolorallocate($im, 100, 116, 139); // #64748B
    $slateSoft   = imagecolorallocate($im, 148, 163, 184); // #94A3B8
    $blueSoft    = imagecolorallocate($im, 239, 246, 255); // #EFF6FF
    $blueBorder  = imagecolorallocate($im, 191, 219, 254); // #BFDBFE
    $bluePrimary = imagecolorallocate($im, 29, 78, 216);   // #1D4ED8
    $gpnBlue     = imagecolorallocate($im, 30, 58, 138);   // #1E3A8A
    $amberDark   = imagecolorallocate($im, 180, 83, 9);    // #B45309
    $black       = imagecolorallocate($im, 0, 0, 0);

    imagefilledrectangle($im, 0, 0, $W - 1, $H - 1, $bgCanvas);

    // Kartu utama putih
    qris_draw_rounded_rect($im, 36, 36, 864, 1204, 24, $white, $cardBorder);

    // Header navy atas twibbon
    qris_draw_rounded_rect($im, 38, 38, 862, 210, 22, $navy, null);
    imagefilledrectangle($im, 38, 160, 862, 210, $navy); // ratakan sudut bawah header
    // Aksen tipis bagian atas agar tetap bersih tanpa keluar bingkai kartu
    imagefilledrectangle($im, 38, 198, 862, 202, $navyLight);
    // Garis merah QRIS di bawah header
    imagefilledrectangle($im, 38, 202, 862, 210, $crimson);

    // Logo perusahaan pada pill putih kiri header (bila tersedia)
    $logoBin = null;
    if (function_exists('resolve_asset_data_uri')) {
        $logoUri = $companyLogo !== '' ? resolve_asset_data_uri($companyLogo) : '';
        $isMtm   = strcasecmp($companyCode, 'MTM') === 0 || str_contains($companyLogo, 'mtm');
        if ($logoUri === '' && $isMtm) {
            $logoUri = resolve_asset_data_uri('assets/brand/logo-mtm.png');
        }
        if ($logoUri !== '') {
            $logoBin = qris_decode_data_uri($logoUri);
        }
    }

    $logoIm = $logoBin ? @imagecreatefromstring($logoBin) : false;
    if ($logoIm !== false) {
        qris_draw_rounded_rect($im, 70, 68, 232, 174, 14, $white, null);
        $lw = imagesx($logoIm);
        $lh = imagesy($logoIm);
        $maxW = 142;
        $maxH = 86;
        $sc = min($maxW / max(1, $lw), $maxH / max(1, $lh));
        $dw = max(1, (int) round($lw * $sc));
        $dh = max(1, (int) round($lh * $sc));
        $dx = 70 + (int) floor((162 - $dw) / 2);
        $dy = 68 + (int) floor((106 - $dh) / 2);
        imagecopyresampled($im, $logoIm, $dx, $dy, 0, 0, $dw, $dh, $lw, $lh);
        imagedestroy($logoIm);

        qris_draw_fitted_text($im, 20, 256, 114, $white, $fonts['bold'], strtoupper($companyName), 580);
        qris_draw_fitted_text($im, 13, 256, 146, $slateSoft, $fonts['regular'], 'OFFICIAL QRIS PAYMENT · TERVERIFIKASI OTOMATIS', 580);
    } else {
        qris_draw_centered_text($im, 23, 114, $white, $fonts['bold'], strtoupper($companyName), 450, 760);
        qris_draw_centered_text($im, 13, 148, $slateSoft, $fonts['regular'], 'OFFICIAL QRIS PAYMENT · TERVERIFIKASI OTOMATIS', 450, 760);
    }

    // Strip identitas QRIS + GPN (Y: 226..298)
    // Wordmark QRIS dengan aksen siku merah
    imagefilledrectangle($im, 70, 234, 98, 239, $crimson);
    imagefilledrectangle($im, 70, 234, 75, 258, $crimson);
    imagettftext($im, 26, 0, 84, 274, $slateDark, $fonts['bold'], 'QRIS');
    imagettftext($im, 11, 0, 84, 295, $slateMuted, $fonts['regular'], 'QR Code Standar Pembayaran Nasional');

    // Badge GPN kanan
    qris_draw_rounded_rect($im, 694, 240, 828, 286, 10, $blueSoft, $gpnBlue);
    qris_draw_centered_text($im, 14, 270, $gpnBlue, $fonts['bold'], 'GPN', 761, 110);

    // Garis pemisah tipis
    imagefilledrectangle($im, 70, 308, 830, 309, $cardBorder);

    // Info Merchant + NMID + Resi (Y: 324..394)
    qris_draw_centered_text($im, 19, 344, $slateDark, $fonts['bold'], $merchantName, 450, 760);
    $subMeta = [];
    if ($nmid !== '') {
        $subMeta[] = 'NMID: ' . $nmid;
    }
    $subMeta[] = 'Resi: ' . $docNo;
    $subMeta[] = $channelName;
    qris_draw_centered_text($im, 12.5, 374, $slateMuted, $fonts['regular'], implode('  ·  ', $subMeta), 450, 780);

    // Frame QRIS putih dengan siku L-bracket merah/navy (192..708 x 398..914 => 516x516)
    $qrBoxX1 = 192;
    $qrBoxY1 = 398;
    $qrBoxSize = 516;
    $qrBoxX2 = $qrBoxX1 + $qrBoxSize;
    $qrBoxY2 = $qrBoxY1 + $qrBoxSize;

    // Corner brackets dekoratif luar kotak QR
    $bLen = 34;
    $bThk = 5;
    $pad  = 8;
    // Kiri atas (merah)
    imagefilledrectangle($im, $qrBoxX1 - $pad, $qrBoxY1 - $pad, $qrBoxX1 - $pad + $bLen, $qrBoxY1 - $pad + $bThk, $crimson);
    imagefilledrectangle($im, $qrBoxX1 - $pad, $qrBoxY1 - $pad, $qrBoxX1 - $pad + $bThk, $qrBoxY1 - $pad + $bLen, $crimson);
    // Kanan atas (navy)
    imagefilledrectangle($im, $qrBoxX2 + $pad - $bLen, $qrBoxY1 - $pad, $qrBoxX2 + $pad, $qrBoxY1 - $pad + $bThk, $navy);
    imagefilledrectangle($im, $qrBoxX2 + $pad - $bThk, $qrBoxY1 - $pad, $qrBoxX2 + $pad, $qrBoxY1 - $pad + $bLen, $navy);
    // Kiri bawah (navy)
    imagefilledrectangle($im, $qrBoxX1 - $pad, $qrBoxY2 + $pad - $bThk, $qrBoxX1 - $pad + $bLen, $qrBoxY2 + $pad, $navy);
    imagefilledrectangle($im, $qrBoxX1 - $pad, $qrBoxY2 + $pad - $bLen, $qrBoxX1 - $pad + $bThk, $qrBoxY2 + $pad, $navy);
    // Kanan bawah (merah)
    imagefilledrectangle($im, $qrBoxX2 + $pad - $bLen, $qrBoxY2 + $pad - $bThk, $qrBoxX2 + $pad, $qrBoxY2 + $pad, $crimson);
    imagefilledrectangle($im, $qrBoxX2 + $pad - $bThk, $qrBoxY2 + $pad - $bLen, $qrBoxX2 + $pad, $qrBoxY2 + $pad, $crimson);

    qris_draw_rounded_rect($im, $qrBoxX1, $qrBoxY1, $qrBoxX2, $qrBoxY2, 12, $white, $cardBorder);

    $qrDrawn = false;
    if ($qrisString !== '') {
        try {
            $mat = qr_encode_matrix($qrisString);
            $n   = count($mat);
            $qz  = 4;
            $totMod = $n + ($qz * 2);
            $innerMax = 472;
            $modPx = max(2, (int) floor($innerMax / $totMod));
            $gridPx = $modPx * $totMod;
            $startX = $qrBoxX1 + (int) floor(($qrBoxSize - $gridPx) / 2);
            $startY = $qrBoxY1 + (int) floor(($qrBoxSize - $gridPx) / 2);

            imagefilledrectangle($im, $startX, $startY, $startX + $gridPx - 1, $startY + $gridPx - 1, $white);
            for ($r = 0; $r < $n; $r++) {
                $py = $startY + (($r + $qz) * $modPx);
                for ($c = 0; $c < $n; $c++) {
                    if ($mat[$r][$c]) {
                        $px = $startX + (($c + $qz) * $modPx);
                        imagefilledrectangle($im, $px, $py, $px + $modPx - 1, $py + $modPx - 1, $black);
                    }
                }
            }
            $qrDrawn = true;
        } catch (Throwable) {
            $qrDrawn = false;
        }
    }

    if (!$qrDrawn && $qrisUrl !== '' && filter_var($qrisUrl, FILTER_VALIDATE_URL)) {
        $qrRaw = @file_get_contents($qrisUrl);
        $qrExt = $qrRaw ? @imagecreatefromstring($qrRaw) : false;
        if ($qrExt !== false) {
            $qw = imagesx($qrExt);
            $qh = imagesy($qrExt);
            $dst = 468;
            $dx = $qrBoxX1 + (int) floor(($qrBoxSize - $dst) / 2);
            $dy = $qrBoxY1 + (int) floor(($qrBoxSize - $dst) / 2);
            imagecopyresampled($im, $qrExt, $dx, $dy, 0, 0, $dst, $dst, $qw, $qh);
            imagedestroy($qrExt);
            $qrDrawn = true;
        }
    }

    if (!$qrDrawn) {
        imagedestroy($im);
        return null;
    }

    // Kotak Highlight Total Bayar Tepat (Y: 934..1054)
    qris_draw_rounded_rect($im, 70, 934, 830, 1054, 16, $blueSoft, $blueBorder);
    qris_draw_centered_text($im, 12, 962, $slateMuted, $fonts['bold'], 'TOTAL BAYAR TEPAT', 450, 700);
    qris_draw_centered_text($im, 32, 1010, $bluePrimary, $fonts['bold'], qris_format_rupiah($totalAmount), 450, 720);
    $subPay = $uniqueCode > 0
        ? ('Nominal terisi otomatis (termasuk kode unik ' . qris_format_rupiah($uniqueCode) . ')')
        : 'Nominal terisi otomatis · Verifikasi instan setelah bayar';
    qris_draw_centered_text($im, 11.5, 1040, $slateMuted, $fonts['regular'], $subPay, 450, 720);

    // Strip Penumpang & Masa Berlaku (Y: 1072..1128)
    imagettftext($im, 12.5, 0, 74, 1094, $slateMuted, $fonts['regular'], 'Penumpang:');
    qris_draw_fitted_text($im, 13.5, 74, 1118, $slateDark, $fonts['bold'], $paxName, 360);

    $expTitle = 'Berlaku sampai:';
    $expTxt   = $expiredLabel !== '' ? $expiredLabel : '15 menit';
    $expTw    = qris_measure_text(12.5, $fonts['regular'], $expTitle);
    $expVw    = qris_measure_text(13.5, $fonts['bold'], $expTxt);
    imagettftext($im, 12.5, 0, 826 - $expTw, 1094, $slateMuted, $fonts['regular'], $expTitle);
    imagettftext($im, 13.5, 0, 826 - $expVw, 1118, $amberDark, $fonts['bold'], $expTxt);

    // Footer e-wallet didukung (Y: 1146..1190)
    imagefilledrectangle($im, 70, 1142, 830, 1143, $cardBorder);
    qris_draw_centered_text($im, 11, 1170, $slateMuted, $fonts['regular'], 'Dapat dipindai via GoPay • OVO • DANA • ShopeePay • LinkAja • Semua m-Banking', 450, 780);

    ob_start();
    imagepng($im, null, 6);
    $png = (string) ob_get_clean();
    imagedestroy($im);

    return $png !== '' ? $png : null;
}

/**
 * Render versi vektor SVG Twibbon QRIS (900x1240) — digunakan sebagai fallback
 * bila PHP GD tidak tersedia (diraster ke PNG lewat wa-gateway `/render-svg`).
 */
function qris_render_twibbon_svg(array $opts): string
{
    $qrisString   = trim((string) ($opts['qris_string'] ?? ''));
    $companyName  = trim((string) ($opts['company_name'] ?? 'VSudoTrans')) ?: 'VSudoTrans';
    $docNo        = trim((string) ($opts['document_number'] ?? '-'));
    $paxName      = trim((string) ($opts['passenger_name'] ?? '-')) ?: '-';
    $totalAmount  = (float) ($opts['total_amount'] ?? 0);
    $uniqueCode   = (float) ($opts['unique_code'] ?? 0);
    $expiredLabel = trim((string) ($opts['expired_label'] ?? '15 menit'));
    $channelName  = trim((string) ($opts['channel_name'] ?? 'QRIS Dinamis')) ?: 'QRIS Dinamis';

    $meta         = qris_extract_meta($qrisString);
    $merchantName = $meta['merchant_name'] !== '' ? strtoupper($meta['merchant_name']) : strtoupper($companyName);
    $nmid         = $meta['nmid'];
    $subMeta      = ($nmid !== '' ? 'NMID: ' . $nmid . '  ·  ' : '') . 'Resi: ' . $docNo . '  ·  ' . $channelName;
    $subPay       = $uniqueCode > 0
        ? ('Nominal terisi otomatis (termasuk kode unik ' . qris_format_rupiah($uniqueCode) . ')')
        : 'Nominal terisi otomatis · Verifikasi instan setelah bayar';

    $qrPathEl = '';
    if ($qrisString !== '') {
        try {
            $mat = qr_encode_matrix($qrisString);
            $n   = count($mat);
            $qz  = 4;
            $tot = $n + ($qz * 2);
            $scale = 468 / $tot;
            $ox = 216;
            $oy = 422;
            $d = '';
            for ($r = 0; $r < $n; $r++) {
                $c = 0;
                while ($c < $n) {
                    if (!$mat[$r][$c]) {
                        $c++;
                        continue;
                    }
                    $start = $c;
                    while ($c < $n && $mat[$r][$c]) {
                        $c++;
                    }
                    $x = round($ox + (($start + $qz) * $scale), 2);
                    $y = round($oy + (($r + $qz) * $scale), 2);
                    $w = round(($c - $start) * $scale, 2);
                    $h = round($scale, 2);
                    $d .= "M{$x} {$y}h{$w}v{$h}h-{$w}z";
                }
            }
            $qrPathEl = '<path d="' . $d . '" fill="#000000"/>';
        } catch (Throwable) {
            $qrPathEl = '';
        }
    }

    $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');

    return '<?xml version="1.0" encoding="UTF-8"?>'
        . '<svg xmlns="http://www.w3.org/2000/svg" width="900" height="1240" viewBox="0 0 900 1240">'
        . '<rect width="900" height="1240" fill="#F1F5F9"/>'
        . '<rect x="36" y="36" width="828" height="1168" rx="24" fill="#FFFFFF" stroke="#CBD5E1" stroke-width="2"/>'
        . '<path d="M60 36 H840 A24 24 0 0 1 864 60 V210 H36 V60 A24 24 0 0 1 60 36 Z" fill="#0F172A"/>'
        . '<rect x="36" y="202" width="828" height="8" fill="#DC2626"/>'
        . '<text x="450" y="114" text-anchor="middle" font-family="DejaVu Sans, Arial, sans-serif" font-size="30" font-weight="bold" fill="#FFFFFF">' . $esc(strtoupper($companyName)) . '</text>'
        . '<text x="450" y="150" text-anchor="middle" font-family="DejaVu Sans, Arial, sans-serif" font-size="16" fill="#94A3B8">OFFICIAL QRIS PAYMENT · TERVERIFIKASI OTOMATIS</text>'
        . '<path d="M72 236 h28 v5 h-23 v20 h-5 z" fill="#DC2626"/>'
        . '<text x="84" y="272" font-family="DejaVu Sans, Arial, sans-serif" font-size="34" font-weight="bold" fill="#111827">QRIS</text>'
        . '<text x="84" y="294" font-family="DejaVu Sans, Arial, sans-serif" font-size="14" fill="#64748B">QR Code Standar Pembayaran Nasional</text>'
        . '<rect x="694" y="240" width="134" height="46" rx="10" fill="#EFF6FF" stroke="#1E3A8A" stroke-width="2"/>'
        . '<text x="761" y="270" text-anchor="middle" font-family="DejaVu Sans, Arial, sans-serif" font-size="18" font-weight="bold" fill="#1E3A8A">GPN</text>'
        . '<line x1="70" y1="308" x2="830" y2="308" stroke="#CBD5E1" stroke-width="1"/>'
        . '<text x="450" y="346" text-anchor="middle" font-family="DejaVu Sans, Arial, sans-serif" font-size="24" font-weight="bold" fill="#111827">' . $esc($merchantName) . '</text>'
        . '<text x="450" y="376" text-anchor="middle" font-family="DejaVu Sans, Arial, sans-serif" font-size="16" fill="#64748B">' . $esc($subMeta) . '</text>'
        . '<rect x="192" y="398" width="516" height="516" rx="16" fill="#FFFFFF" stroke="#CBD5E1" stroke-width="2"/>'
        . $qrPathEl
        . '<rect x="70" y="934" width="760" height="120" rx="16" fill="#EFF6FF" stroke="#BFDBFE" stroke-width="2"/>'
        . '<text x="450" y="964" text-anchor="middle" font-family="DejaVu Sans, Arial, sans-serif" font-size="15" font-weight="bold" fill="#64748B">TOTAL BAYAR TEPAT</text>'
        . '<text x="450" y="1012" text-anchor="middle" font-family="DejaVu Sans, Arial, sans-serif" font-size="40" font-weight="bold" fill="#1D4ED8">' . $esc(qris_format_rupiah($totalAmount)) . '</text>'
        . '<text x="450" y="1040" text-anchor="middle" font-family="DejaVu Sans, Arial, sans-serif" font-size="14" fill="#64748B">' . $esc($subPay) . '</text>'
        . '<text x="74" y="1094" font-family="DejaVu Sans, Arial, sans-serif" font-size="16" fill="#64748B">Penumpang:</text>'
        . '<text x="74" y="1120" font-family="DejaVu Sans, Arial, sans-serif" font-size="18" font-weight="bold" fill="#111827">' . $esc($paxName) . '</text>'
        . '<text x="826" y="1094" text-anchor="end" font-family="DejaVu Sans, Arial, sans-serif" font-size="16" fill="#64748B">Berlaku sampai:</text>'
        . '<text x="826" y="1120" text-anchor="end" font-family="DejaVu Sans, Arial, sans-serif" font-size="18" font-weight="bold" fill="#B45309">' . $esc($expiredLabel) . '</text>'
        . '<line x1="70" y1="1142" x2="830" y2="1142" stroke="#CBD5E1" stroke-width="1"/>'
        . '<text x="450" y="1172" text-anchor="middle" font-family="DejaVu Sans, Arial, sans-serif" font-size="14" fill="#64748B">Dapat dipindai via GoPay • OVO • DANA • ShopeePay • LinkAja • Semua m-Banking</text>'
        . '</svg>';
}

/**
 * Bangun gambar PNG Twibbon QRIS (memakai GD langsung, atau fallback `/render-svg` pada wa-gateway).
 *
 * @return array{binary:string, mime:string}|null
 */
function qris_build_twibbon_image(array $opts): ?array
{
    $png = qris_render_twibbon_png($opts);
    if ($png !== null) {
        return ['binary' => $png, 'mime' => 'image/png'];
    }

    if (function_exists('wa_omni_gateway_request') && trim((string) ($opts['qris_string'] ?? '')) !== '') {
        $svg = qris_render_twibbon_svg($opts);
        $gw  = wa_omni_gateway_request('POST', '/render-svg', ['svg' => $svg], 12);
        if (!empty($gw['ok']) && !empty($gw['data']['png_base64'])) {
            $bin = base64_decode((string) $gw['data']['png_base64'], true);
            if ($bin !== false && $bin !== '') {
                return ['binary' => $bin, 'mime' => 'image/png'];
            }
        }
    }

    // Fallback terakhir: QR PNG/JPG eksternal langsung bila tersedia
    $qrisUrl = trim((string) ($opts['qris_url'] ?? ''));
    if ($qrisUrl !== '' && filter_var($qrisUrl, FILTER_VALIDATE_URL)) {
        $raw = @file_get_contents($qrisUrl);
        if ($raw !== false && $raw !== '') {
            return ['binary' => $raw, 'mime' => 'image/png'];
        }
    }
    return null;
}
