<?php
/**
 * Self-test: Filter multi-pilih Status Operasional pada pemesanan Travel, Rental, dan Paket Wisata.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/transport_helpers.php';

$pass = 0;
$fail = 0;
function check_sf(bool $cond, string $label, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "ok  {$label}\n";
    } else {
        $fail++;
        echo "FAIL {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

check_sf(parse_booking_statuses_filter(null) === [], 'null input returns empty array');
check_sf(parse_booking_statuses_filter('draft') === ['draft'], 'single string parses cleanly');
check_sf(parse_booking_statuses_filter('draft, scheduled , on_trip,bogus,draft') === ['draft', 'scheduled', 'on_trip'], 'comma-separated string filters invalid & duplicate values');
check_sf(parse_booking_statuses_filter(['SCHEDULED', 'done', 'invalid', 'scheduled']) === ['scheduled', 'done'], 'array input normalizes & deduplicates');

$html0 = ui_status_multiselect([]);
check_sf(str_contains($html0, 'Semua Status') && str_contains($html0, 'name="status[]"') && str_contains($html0, 'data-ms-preset="active"'), '0 selected renders placeholder & presets');

$html1 = ui_status_multiselect(['scheduled']);
check_sf(str_contains($html1, '<span class="vst-status-ms-label">' . booking_status_label('scheduled') . '</span>') && str_contains($html1, 'value="scheduled" data-label="' . booking_status_label('scheduled') . '" checked'), '1 selected renders status label & checked box');

$html2 = ui_status_multiselect(['draft', 'done']);
check_sf(str_contains($html2, booking_status_label('draft') . ', ' . booking_status_label('done')), '2 selected joins labels cleanly');

$html3 = ui_status_multiselect(['draft', 'scheduled', 'on_trip']);
check_sf(str_contains($html3, '3 Status'), '3+ selected summarizes as count');

foreach ([
    'travel' => __DIR__ . '/../pages/travel/bookings/index.php',
    'rental' => __DIR__ . '/../pages/rental/bookings/index.php',
    'tour'   => __DIR__ . '/../pages/tour/bookings/index.php',
] as $kind => $path) {
    $src = file_get_contents($path) ?: '';
    check_sf(
        str_contains($src, 'parse_booking_statuses_filter(')
        && str_contains($src, 'ui_status_multiselect($statuses)')
        && str_contains($src, 'IN ({$inPh})'),
        "{$kind}/bookings/index.php implements multi-status parse, UI dropdown, and SQL IN clause"
    );
}

echo "\nSummary: {$pass} passed, {$fail} failed.\n";
exit($fail > 0 ? 1 : 0);
