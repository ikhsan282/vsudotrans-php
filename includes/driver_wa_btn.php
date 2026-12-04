<?php
/**
 * Helper & Komponen Tombol 1-Klik "Kirim Info Jemputan ke Sopir via WA"
 * Dipakai pada detail Travel/Rental/Tour serta modal Kalender Operasional.
 */

/**
 * Susun pesan WA terstruktur berisi detail penugasan/jemputan untuk sopir/guide.
 *
 * @param array<string,mixed> $ctx
 */
function wa_build_driver_dispatch_draft(array $ctx): string
{
    $driverName = trim((string) ($ctx['driver_name'] ?? ''));
    $drvClean   = trim((string) preg_replace('/^(?:bapak|pak|mas|bang|ibu|bu)\.?\s+/i', '', $driverName));
    $firstDrv   = $drvClean !== '' ? (preg_split('/\s+/', $drvClean)[0] ?? $drvClean) : '';
    $sapaan     = $firstDrv !== '' ? ('Pak/Mas ' . $firstDrv) : 'Pak/Mas';

    $bType   = (string) ($ctx['booking_type'] ?? 'travel');
    $typeLbl = match ($bType) {
        'rental' => 'SEWA KENDARAAN',
        'tour'   => 'PAKET WISATA',
        default  => 'TRAVEL DOOR TO DOOR',
    };

    $docNo    = trim((string) ($ctx['document_number'] ?? ''));
    $compName = trim((string) ($ctx['company_name'] ?? '')) ?: APP_NAME;
    $dateRaw  = trim((string) ($ctx['date'] ?? ''));
    $endRaw   = trim((string) ($ctx['end_date'] ?? ''));
    $dateStr  = $dateRaw !== '' ? tanggal_indo($dateRaw) : '-';
    if ($endRaw !== '' && $endRaw !== $dateRaw) {
        $dateStr .= ' s/d ' . tanggal_indo($endRaw);
    }
    $timeRaw = trim((string) ($ctx['time'] ?? ''));
    $timeStr = ($timeRaw !== '' && $timeRaw !== '00:00:00') ? (substr($timeRaw, 0, 5) . ' WIB') : '-';

    $paxName  = trim((string) ($ctx['passenger_name'] ?? '-'));
    $paxPhone = trim((string) ($ctx['passenger_phone'] ?? '-'));
    $paxCount = max(1, (int) ($ctx['pax_count'] ?? 1));

    $pickup   = trim((string) ($ctx['pickup_full'] ?? '-')) ?: '-';
    $delivery = trim((string) ($ctx['delivery_full'] ?? '-')) ?: '-';
    $vehLabel = trim((string) ($ctx['vehicle_label'] ?? ''));
    $note     = trim((string) ($ctx['note'] ?? ''));

    $total     = max(0.0, (float) ($ctx['total_price'] ?? 0));
    $paid      = max(0.0, (float) ($ctx['paid_amount'] ?? 0));
    $remaining = max(0.0, $total - $paid);
    $paySt     = (string) ($ctx['pay_status'] ?? '');

    if ($paySt === 'paid' || ($total > 0 && $remaining <= 0.01)) {
        $payText = 'LUNAS (tidak perlu tagih ke tamu)';
    } elseif ($paid > 0.01) {
        $payText = 'Sudah DP ' . rupiah($paid) . ' — Sisa Tagihan (COD): ' . rupiah($remaining);
    } elseif ($total > 0) {
        $payText = 'Belum Bayar / Tagih di Tempat (COD): ' . rupiah($total);
    } else {
        $payText = '-';
    }

    $lines = [
        "*INFO JEMPUTAN {$typeLbl}*",
        "Dari: {$compName}" . ($docNo !== '' ? " (#{$docNo})" : ''),
        '',
        "Halo {$sapaan}, berikut jadwal tugas & penjemputan:",
        "- Tanggal : {$dateStr}",
        "- Jam     : {$timeStr}",
        "- Tamu    : {$paxName} ({$paxCount} org)",
        "- No. WA  : {$paxPhone}",
    ];
    if ($bType === 'tour') {
        $pkgName = trim((string) ($ctx['package_name'] ?? ''));
        if ($pkgName !== '') {
            $lines[] = "- Paket   : {$pkgName}";
        }
        $lines[] = "- Titik Kumpul : {$pickup}";
    } else {
        $lines[] = "- Jemput  : {$pickup}";
        $lines[] = "- Tujuan  : {$delivery}";
    }
    if ($vehLabel !== '') {
        $lines[] = "- Armada  : {$vehLabel}";
    }
    $lines[] = "- Pembayaran : {$payText}";
    if ($note !== '') {
        $lines[] = "- Catatan : {$note}";
    }
    $lines[] = '';
    $lines[] = 'Mohon konfirmasi bila sudah menerima jadwal dan kabari saat menuju titik jemput ya. Terima kasih 🙏';

    return implode("\n", $lines);
}

/**
 * Render tombol 1-klik "Kirim ke Sopir" (beserta script handler sekali per halaman).
 */
function render_driver_wa_button(string $bookingType, int $bookingId, string $bookingStatus): string
{
    if (!can('wa.reply') || $bookingId <= 0 || $bookingStatus === 'cancelled') {
        return '';
    }

    $btnLabel = $bookingType === 'tour' ? 'Kirim ke Guide/Sopir' : 'Kirim ke Sopir';
    $html = '<button type="button" class="btn btn-outline-success btn-sm js-dispatch-driver-wa"'
        . ' data-btype="' . e($bookingType) . '" data-bid="' . (int) $bookingId . '"'
        . ' title="Siapkan draft info jemputan ke WA Sopir di Inbox">'
        . '<i class="bi bi-whatsapp me-1"></i>' . e($btnLabel) . '</button>';

    static $scriptRendered = false;
    if (!$scriptRendered) {
        $scriptRendered = true;
        $endpoint = APP_URL . '/api/wa/dispatch_driver_wa.php';
        $inboxUrl = APP_URL . '/pages/wa/inbox.php';
        $csrf     = csrf_token();
        $html .= "\n<script>\n(function(){\n"
            . "  if (window.__vstDispatchDriverWaBound) return;\n"
            . "  window.__vstDispatchDriverWaBound = true;\n"
            . "  document.addEventListener('click', function(ev){\n"
            . "    var btn = ev.target && ev.target.closest ? ev.target.closest('.js-dispatch-driver-wa') : null;\n"
            . "    if (!btn || btn.disabled) return;\n"
            . "    var orig = btn.innerHTML;\n"
            . "    btn.disabled = true;\n"
            . "    btn.innerHTML = '<span class=\"spinner-border spinner-border-sm me-1\"></span>Menyiapkan...';\n"
            . "    fetch(" . json_encode($endpoint) . ", {\n"
            . "      method: 'POST',\n"
            . "      headers: {'Content-Type': 'application/json'},\n"
            . "      body: JSON.stringify({\n"
            . "        csrf_token: " . json_encode($csrf) . ",\n"
            . "        booking_type: btn.getAttribute('data-btype') || '',\n"
            . "        booking_id: Number(btn.getAttribute('data-bid') || 0)\n"
            . "      })\n"
            . "    }).then(function(r){ return r.text().then(function(t){ try{ return JSON.parse(t); } catch(e){ return {ok:false, error:'Respons server tidak valid (HTTP ' + r.status + ')'}; } }); })\n"
            . "      .then(function(res){\n"
            . "        if (!res || !res.ok || !res.conv_id) {\n"
            . "          btn.disabled = false; btn.innerHTML = orig;\n"
            . "          alert((res && res.error) ? res.error : 'Gagal menyiapkan chat WA sopir.');\n"
            . "          return;\n"
            . "        }\n"
            . "        try { if (res.draft) sessionStorage.setItem('vst_wa_followup_draft_' + String(res.conv_id), String(res.draft)); } catch(e){}\n"
            . "        window.location.href = " . json_encode($inboxUrl) . " + '?conv_id=' + encodeURIComponent(String(res.conv_id));\n"
            . "      }).catch(function(){\n"
            . "        btn.disabled = false; btn.innerHTML = orig;\n"
            . "        alert('Koneksi gagal saat menyiapkan draft WA sopir.');\n"
            . "      });\n"
            . "  });\n"
            . "})();\n</script>";
    }

    return $html;
}
