<?php
/**
 * Helper bersama antarmuka modul Paket Wisata (`pages/tour/`).
 */
require_once __DIR__ . '/../../includes/tour_service.php';
require_once __DIR__ . '/../../includes/transport_helpers.php';

function tour_mode_badge(string $mode): string
{
    return $mode === 'open_trip'
        ? '<span class="badge bg-info-subtle text-info-emphasis border border-info-subtle">Open Trip</span>'
        : '<span class="badge bg-primary-subtle text-primary-emphasis border border-primary-subtle">Private Trip</span>';
}

function tour_transport_badge(string $tmode): string
{
    return match ($tmode) {
        'own_fleet' => '<span class="badge bg-success-subtle text-success-emphasis border border-success-subtle">Armada Sendiri</span>',
        'hybrid'    => '<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle">Hybrid Armada + Mitra</span>',
        default     => '<span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle">Mitra Lokal</span>',
    };
}

function tour_schedule_status_badge(string $st): string
{
    $map = [
        'open'      => ['bg-success-subtle text-success-emphasis border-success-subtle', 'Dibuka'],
        'full'      => ['bg-warning-subtle text-warning-emphasis border-warning-subtle', 'Penuh'],
        'confirmed' => ['bg-primary-subtle text-primary-emphasis border-primary-subtle', 'Pasti Berangkat'],
        'on_trip'   => ['bg-info-subtle text-info-emphasis border-info-subtle', 'Sedang Jalan'],
        'done'      => ['bg-secondary-subtle text-secondary-emphasis border-secondary-subtle', 'Selesai'],
        'cancelled' => ['bg-danger-subtle text-danger-emphasis border-danger-subtle', 'Dibatalkan'],
    ];
    $cfg = $map[$st] ?? $map['open'];
    return '<span class="badge border ' . $cfg[0] . '">' . e($cfg[1]) . '</span>';
}

function tour_partner_options(int $companyId): array
{
    tour_ensure_schema();
    $st = db()->prepare('SELECT id, code, name, partner_type FROM tour_partners WHERE company_id = ? AND is_active = 1 ORDER BY name ASC');
    $st->bind_param('i', $companyId);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return $rows;
}

function tour_package_options(int $companyId): array
{
    tour_ensure_schema();
    $st = db()->prepare('SELECT id, code, name, trip_mode, transport_mode, destination, meeting_point, duration_days, duration_nights, open_trip_price, min_pax, max_pax FROM tour_packages WHERE company_id = ? AND is_active = 1 ORDER BY trip_mode ASC, name ASC');
    $st->bind_param('i', $companyId);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return $rows;
}

function tour_branch_options(int $companyId): array
{
    $st = db()->prepare('SELECT id, code, name FROM branches WHERE company_id = ? ORDER BY name ASC');
    $st->bind_param('i', $companyId);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return $rows;
}

if (!function_exists('booking_status_badge')) {
    function booking_status_badge(string $s): string
    {
        return status_badge($s);
    }
}
