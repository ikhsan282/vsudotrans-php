<?php
/**
 * Generator Variasi Caption AI untuk Studio Konten (`content_studio.php`).
 * Mendukung tone: santai, formal, wa_broadcast, hard_sell.
 * Menggunakan AI via `includes/ai.php` dengan fallback template cerdas bila provider AI nonaktif/timeout.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/ai.php';
require_login();

header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method tidak diizinkan.']);
    exit;
}

verify_csrf();

$reqCid = (int) ($_POST['company_id'] ?? 0);
if (is_super_admin() && $reqCid > 0) {
    $cid = $reqCid;
} else {
    $cid = (int) (active_company_id() ?? 0);
}
if ($cid > 0) {
    assert_company_access($cid);
}

$tone = trim((string) ($_POST['tone'] ?? 'santai'));
if (!in_array($tone, ['santai', 'formal', 'wa_broadcast', 'hard_sell'], true)) {
    $tone = 'santai';
}

$vertical = trim((string) ($_POST['vertical'] ?? 'wisata'));
if (!in_array($vertical, ['travel', 'bus', 'wisata'], true)) {
    $vertical = 'wisata';
}

$mode = trim((string) ($_POST['mode'] ?? 'twibbon'));
if (!in_array($mode, ['twibbon', 'rekap', 'schedule', 'carousel'], true)) {
    $mode = 'twibbon';
}

$brandName   = trim((string) ($_POST['brand_name'] ?? APP_NAME));
$brandWa     = trim((string) ($_POST['brand_wa'] ?? '0822-2322-6007'));
$brandWeb    = trim((string) ($_POST['brand_website'] ?? ''));
$brandHandle = ltrim(trim((string) ($_POST['brand_handle'] ?? 'vsudotrans')), '@');
$summary     = mb_substr(trim((string) ($_POST['summary'] ?? '')), 0, 1400, 'UTF-8');

function cs_ai_hashtags(string $vertical, string $brandHandle, string $summary): string
{
    $hTag = '#' . (preg_replace('/[^a-z0-9]/i', '', strtolower($brandHandle)) ?: 'transport');
    if ($vertical === 'bus') {
        return "#sewabuspariwisata #pobus #buspariwisata #bigbus #mediumbus #studytour {$hTag}";
    }
    if ($vertical === 'travel') {
        return "#traveldoortodoor #travelantarkota #travelharian #cartermobil #travelhiace {$hTag}";
    }
    if (stripos($summary, 'pulau pari') !== false) {
        return "#pulaupari #kepulauanseribu #opentrippulaupari #privatetrip #wisatapulau {$hTag}";
    }
    return "#opentrip #privatetrip #paketwisata #wisataindonesia #liburanseru {$hTag}";
}

function cs_ai_fallback_caption(
    string $tone,
    string $vertical,
    string $brandName,
    string $brandWa,
    string $brandWeb,
    string $brandHandle,
    string $summary
): string {
    $tags = cs_ai_hashtags($vertical, $brandHandle, $summary);
    $cleanLines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $summary) ?: [])));
    $headline = $cleanLines[0] ?? ($vertical === 'bus' ? 'Sewa Bus Pariwisata' : ($vertical === 'travel' ? 'Travel Door to Door' : 'Paket Wisata'));
    $points = array_slice($cleanLines, 1, 4);
    $bulletText = $points ? "\n" . implode("\n", array_map(static fn($l) => '• ' . $l, $points)) : '';
    $webPart = $brandWeb !== '' ? " | 🌐 {$brandWeb}" : '';

    if ($tone === 'formal') {
        $svc = $vertical === 'bus'
            ? 'layanan sewa armada Bus Pariwisata (Big Bus & Medium Bus) untuk kebutuhan dinas instansi, study tour sekolah, gathering perusahaan, maupun rombongan keluarga'
            : ($vertical === 'travel'
                ? 'layanan Travel Eksekutif antar kota & carter korporat dengan sistem jemput antar alamat'
                : 'paket wisata & gathering terorganisir untuk instansi, perusahaan, dan rombongan');
        return "Yth. Bapak/Ibu & Rekan Instansi,\n\n"
            . "{$brandName} menyediakan {$svc}.\n"
            . "📌 {$headline}{$bulletText}\n\n"
            . "Unit terawat, kru berpengalaman, serta penjadwalan dapat disesuaikan dengan kebutuhan rombongan Anda.\n\n"
            . "Untuk penawaran harga resmi & ketersediaan jadwal:\n"
            . "📞 WhatsApp Admin: {$brandWa}{$webPart}\n\n"
            . $tags;
    }

    if ($tone === 'wa_broadcast') {
        return "*INFO RESMI — {$brandName}*\n"
            . "*{$headline}*{$bulletText}\n\n"
            . "Siap bantu perjalanan Anda dengan armada bersih, nyaman & tepat waktu.\n"
            . "👉 Info & booking cepat balas pesan ini atau klik WA: {$brandWa}"
            . ($brandWeb !== '' ? "\n🌐 {$brandWeb}" : '');
    }

    if ($tone === 'hard_sell') {
        $urg = $vertical === 'bus'
            ? 'Tanggal favorit cepat penuh — amankan unit bus pilihanmu sebelum kehabisan!'
            : ($vertical === 'travel'
                ? 'Kuota kursi terbatas di setiap jam berangkat — langsung kunci seat sekarang!'
                : 'Kuota keberangkatan terbatas — amankan seat sebelum harga normal kembali!');
        return "🔥 PROMO TERBATAS! {$headline}{$bulletText}\n\n"
            . "⚡ {$urg}\n"
            . "📲 Chat WhatsApp SEKARANG: {$brandWa}{$webPart}\n"
            . "📸 @{$brandHandle}\n\n"
            . $tags;
    }

    // default: santai (TikTok / IG Reels)
    $opener = $vertical === 'bus'
        ? "Mau jalan bareng rombongan tapi bingung cari bus yang nyaman & AC-nya dingin? 🚌✨"
        : ($vertical === 'travel'
            ? "Butuh berangkat antar kota tanpa ribet pindah-pindah terminal? Tinggal duduk manis di rumah! 🚐✨"
            : "Waktunya liburan seru bareng teman atau keluarga tanpa pusing urus transport! ✨");
    return "{$opener}\n\n"
        . "{$headline}{$bulletText}\n\n"
        . "Langsung amankan jadwalmu bareng {$brandName}:\n"
        . "💬 WhatsApp: {$brandWa}{$webPart}\n\n"
        . $tags;
}

$caption = '';
$source  = 'template';

if (ai_has_configured_provider('chat')) {
    $toneDesc = match ($tone) {
        'formal'       => 'Bahasa Indonesia profesional dan sopan untuk ditujukan ke instansi, sekolah, kampus, atau perusahaan (korporat).',
        'wa_broadcast' => 'Format WhatsApp Broadcast singkat, padat, rapi dengan huruf tebal (*teks*) dan call-to-action cepat tanpa tagar berlebihan.',
        'hard_sell'    => 'Copywriting promo urgensi yang kuat (soroti kuota terbatas / harga hemat), persuasif tapi tetap jujur dan enak dibaca.',
        default        => 'Santai, ramah, kekinian dan engaging untuk caption Instagram Reels / TikTok (tanpa gaya kaku atau klise seperti "bukan sekadar X tapi Y").',
    };

    $sysPrompt = "Kamu adalah copywriter profesional untuk perusahaan transportasi & wisata Indonesia ({$brandName}). "
        . "Tulis SATU variasi caption siap pakai dalam Bahasa Indonesia sesuai konteks konten user. "
        . "Aturan ketat:\n"
        . "1. Nada & Gaya: {$toneDesc}\n"
        . "2. Jangan mengarang fakta/harga/rute baru di luar ringkasan konten.\n"
        . "3. Cantumkan kontak WhatsApp ({$brandWa})" . ($brandWeb !== '' ? " dan website ({$brandWeb})" : '') . ".\n"
        . "4. " . ($tone === 'wa_broadcast' ? 'Jangan gunakan hashtag.' : 'Akhiri dengan 5-7 hashtag relevan untuk kategori ' . strtoupper($vertical) . '.') . "\n"
        . "5. Kembalikan HANYA teks caption final tanpa kalimat pembuka/penutup dari AI dan tanpa tanda kutip pembungkus.";

    $userPrompt = "Kategori bisnis: {$vertical}\n"
        . "Jenis konten: {$mode}\n"
        . "Isi materi di desain:\n{$summary}";

    $messages = [
        ['role' => 'system', 'content' => $sysPrompt],
        ['role' => 'user', 'content' => $userPrompt],
    ];

    $providers = _ai_provider_configs('chat');
    foreach ($providers as $prov) {
        $res = _ai_post_chat_completions([
            'model'       => $prov['model'],
            'messages'    => $messages,
            'temperature' => 0.72,
            'max_tokens'  => 450,
        ], 6, 2, $prov);
        if (!empty($res['ok']) && trim((string) ($res['content'] ?? '')) !== '') {
            $parsed = _ai_parse_assistant_reply((string) $res['content'], $prov['model']);
            $txt = !empty($parsed['ok']) ? trim((string) ($parsed['reply'] ?? '')) : trim(ai_strip_reasoning((string) $res['content']));
            if ($txt !== '') {
                $caption = $txt;
                $source  = 'ai';
                break;
            }
        }
    }
}

if ($caption === '') {
    $caption = cs_ai_fallback_caption($tone, $vertical, $brandName, $brandWa, $brandWeb, $brandHandle, $summary);
    $source  = 'template';
}

echo json_encode([
    'ok'      => true,
    'tone'    => $tone,
    'source'  => $source,
    'caption' => $caption,
]);
