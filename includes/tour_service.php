<?php
/**
 * Modul Paket Wisata (Tour):
 * - Skema 9 tabel + RBAC permissions (`tour.view`, `tour.manage`, `tour.finance`).
 * - Master Paket Wisata (Private Trip, Open Trip, Wisata Antar Kota / Overland).
 * - Kalkulator Modal Mitra (HPP) & Harga Jual Rincian / Tier / Pax Ganjil (Komponen Aktual).
 * - Jadwal Batch Open Trip (Kuota, Armada, Driver, Guide, Manifest Gabungan).
 * - Pemesanan Wisata (1 Invoice per grup booking, mendukung DP & Pelunasan ke Buku Kas Pola B).
 * - Settlement HPP ke Mitra/Vendor (otomatis mencatat Pengeluaran ke Buku Kas) & Laporan Profit.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/booking_service.php';
require_once __DIR__ . '/invoice_service.php';
require_once __DIR__ . '/finance_sync.php';

/** Konstanta label mode trip & transportasi wisata. */
function tour_trip_modes(): array
{
    return [
        'private'   => 'Private Trip (Tanggal Bebas)',
        'open_trip' => 'Open Trip (Jadwal Batch)',
    ];
}

function tour_transport_modes(): array
{
    return [
        'partner_only' => 'Mitra Lokal / Kapal / Hotel',
        'own_fleet'    => 'Armada & Driver Sendiri (Antar Kota)',
        'hybrid'       => 'Gabungan Armada Sendiri + Mitra',
    ];
}

function tour_item_categories(): array
{
    return [
        'wajib'    => 'Wajib (Masuk Paket)',
        'optional' => 'Optional (Default Aktif, Bisa Dilepas)',
        'addon'    => 'Add-On Tambahan (Berbayar Ekstra)',
        'exclude'  => 'Exclude (Bayar di Tempat)',
    ];
}

function tour_item_calc_types(): array
{
    return [
        'per_pax'   => 'Variabel / Orang (× Pax)',
        'per_group' => 'Tetap / Kelompok (Per Grup)',
    ];
}

function tour_schedule_statuses(): array
{
    return [
        'open'      => 'Dibuka (Open)',
        'full'      => 'Kuota Penuh',
        'confirmed' => 'Pasti Berangkat',
        'on_trip'   => 'Sedang Berlangsung',
        'done'      => 'Selesai',
        'cancelled' => 'Dibatalkan',
    ];
}

function tour_partner_types(): array
{
    return [
        'pulau'     => 'Operator Pulau / Lokal',
        'homestay'  => 'Homestay / Hotel / Villa',
        'kapal'     => 'Kapal / Penyeberangan',
        'guide'     => 'Tour Guide / TL',
        'kuliner'   => 'Katering / Kuliner',
        'po_armada' => 'PO Bus / Armada Rekanan',
        'tiket'     => 'Tiket Wisata / Wahana',
        'lainnya'   => 'Mitra Lainnya',
    ];
}

/** Label manusiawi jenis kelamin peserta manifest ('L' / 'P'). */
function tour_gender_label(?string $g): string
{
    return match (strtoupper(trim((string) $g))) {
        'L' => 'Laki-laki',
        'P' => 'Perempuan',
        default => '-',
    };
}

/** Cek apakah suatu kolom ada pada tabel database saat ini. */
function tour_column_exists(string $table, string $column): bool
{
    $db = db();
    $tblEsc = $db->real_escape_string($table);
    $colEsc = $db->real_escape_string($column);
    $r = $db->query("SHOW COLUMNS FROM `{$tblEsc}` LIKE '{$colEsc}'");
    $ok = (bool) ($r && $r->num_rows > 0);
    if ($r) {
        $r->close();
    }
    return $ok;
}

/** Cek cepat apakah tabel tour_bookings sudah tersedia (tanpa memicu pembuatan skema). */
function tour_table_exists(): bool
{
    static $exists = null;
    if ($exists !== null) {
        return $exists;
    }
    $r = db()->query("SHOW TABLES LIKE 'tour_bookings'");
    $exists = (bool) ($r && $r->num_rows > 0);
    if ($r) {
        $r->close();
    }
    return $exists;
}

/**
 * Buat & upgrade skema modul Wisata + permissions secara idempoten.
 */
function tour_ensure_schema(): void
{
    static $done = false;
    $hasSess = session_status() === PHP_SESSION_ACTIVE;
    if ($done || ($hasSess && !empty($_SESSION['_vst_schema_tour_v7']))) {
        $done = true;
        return;
    }

    finance_ensure_schema();
    $db = db();

    $hasTables = $db->query("SHOW TABLES LIKE 'tour_partner_settlements'");
    $tblOk     = $hasTables && $hasTables->num_rows > 0;
    if ($hasTables) {
        $hasTables->close();
    }

    if (!$tblOk) {
        $ddls = [
            "CREATE TABLE IF NOT EXISTS `tour_partners` (
              `id` INT(11) NOT NULL AUTO_INCREMENT,
              `company_id` INT(11) NOT NULL,
              `code` VARCHAR(32) NOT NULL DEFAULT '',
              `name` VARCHAR(160) NOT NULL,
              `partner_type` VARCHAR(32) NOT NULL DEFAULT 'pulau',
              `contact_person` VARCHAR(120) DEFAULT NULL,
              `phone` VARCHAR(40) DEFAULT NULL,
              `bank_name` VARCHAR(80) DEFAULT NULL,
              `bank_account` VARCHAR(64) DEFAULT NULL,
              `bank_holder` VARCHAR(120) DEFAULT NULL,
              `address` VARCHAR(255) DEFAULT NULL,
              `note` TEXT DEFAULT NULL,
              `is_active` TINYINT(1) NOT NULL DEFAULT 1,
              `created_user` VARCHAR(100) DEFAULT NULL,
              `created_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `modified_user` VARCHAR(100) DEFAULT NULL,
              `modified_date` DATETIME DEFAULT NULL,
              PRIMARY KEY (`id`),
              KEY `ix_tp_company_active` (`company_id`, `is_active`, `name`),
              CONSTRAINT `fk_tp_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `tour_packages` (
              `id` INT(11) NOT NULL AUTO_INCREMENT,
              `company_id` INT(11) NOT NULL,
              `code` VARCHAR(40) NOT NULL,
              `name` VARCHAR(180) NOT NULL,
              `name_en` VARCHAR(180) DEFAULT NULL,
              `trip_mode` ENUM('private','open_trip') NOT NULL DEFAULT 'private',
              `transport_mode` ENUM('partner_only','own_fleet','hybrid') NOT NULL DEFAULT 'partner_only',
              `destination` VARCHAR(160) NOT NULL DEFAULT '',
              `meeting_point` VARCHAR(200) NOT NULL DEFAULT '',
              `duration_days` INT(11) NOT NULL DEFAULT 1,
              `duration_nights` INT(11) NOT NULL DEFAULT 0,
              `default_margin_pct` DECIMAL(6,2) NOT NULL DEFAULT 10.00,
              `rounding_step` INT(11) NOT NULL DEFAULT 1000,
              `open_trip_price` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
              `min_pax` INT(11) NOT NULL DEFAULT 1,
              `max_pax` INT(11) DEFAULT NULL,
              `itinerary` MEDIUMTEXT DEFAULT NULL,
              `terms` TEXT DEFAULT NULL,
              `notes` TEXT DEFAULT NULL,
              `is_active` TINYINT(1) NOT NULL DEFAULT 1,
              `created_user` VARCHAR(100) DEFAULT NULL,
              `created_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `modified_user` VARCHAR(100) DEFAULT NULL,
              `modified_date` DATETIME DEFAULT NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_tpkg_company_code` (`company_id`, `code`),
              KEY `ix_tpkg_company_mode` (`company_id`, `trip_mode`, `is_active`),
              CONSTRAINT `fk_tpkg_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `tour_package_items` (
              `id` INT(11) NOT NULL AUTO_INCREMENT,
              `package_id` INT(11) NOT NULL,
              `company_id` INT(11) NOT NULL,
              `sort_order` INT(11) NOT NULL DEFAULT 1,
              `name` VARCHAR(180) NOT NULL,
              `name_en` VARCHAR(180) DEFAULT NULL,
              `category` ENUM('wajib','optional','addon','exclude') NOT NULL DEFAULT 'wajib',
              `calc_type` ENUM('per_pax','per_group','per_unit') NOT NULL DEFAULT 'per_pax',
              `min_pax` INT(11) DEFAULT NULL,
              `max_pax` INT(11) DEFAULT NULL,
              `pax_step` INT(11) DEFAULT NULL,
              `depends_on_item_id` INT(11) DEFAULT NULL,
              `partner_id` INT(11) DEFAULT NULL,
              `cost_price` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
              `sell_price` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
              `default_selected` TINYINT(1) NOT NULL DEFAULT 1,
              `note` VARCHAR(255) DEFAULT NULL,
              `variant_options` TEXT DEFAULT NULL,
              PRIMARY KEY (`id`),
              KEY `ix_tpi_pkg_sort` (`package_id`, `sort_order`, `id`),
              KEY `ix_tpi_partner` (`partner_id`),
              CONSTRAINT `fk_tpi_package` FOREIGN KEY (`package_id`) REFERENCES `tour_packages` (`id`) ON DELETE CASCADE,
              CONSTRAINT `fk_tpi_partner` FOREIGN KEY (`partner_id`) REFERENCES `tour_partners` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `tour_package_tiers` (
              `id` INT(11) NOT NULL AUTO_INCREMENT,
              `package_id` INT(11) NOT NULL,
              `company_id` INT(11) NOT NULL,
              `pax_count` INT(11) NOT NULL,
              `price_per_pax` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
              `total_price` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
              `note` VARCHAR(160) DEFAULT NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_tpt_pkg_pax` (`package_id`, `pax_count`),
              CONSTRAINT `fk_tpt_package` FOREIGN KEY (`package_id`) REFERENCES `tour_packages` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `tour_schedules` (
              `id` INT(11) NOT NULL AUTO_INCREMENT,
              `company_id` INT(11) NOT NULL,
              `branch_id` INT(11) DEFAULT NULL,
              `package_id` INT(11) NOT NULL,
              `code` VARCHAR(48) NOT NULL,
              `start_date` DATE NOT NULL,
              `end_date` DATE NOT NULL,
              `departure_time` TIME DEFAULT NULL,
              `meeting_point` VARCHAR(200) DEFAULT NULL,
              `quota_max` INT(11) NOT NULL DEFAULT 20,
              `min_pax_go` INT(11) NOT NULL DEFAULT 1,
              `price_per_pax_override` DECIMAL(15,2) DEFAULT NULL,
              `vehicle_id` INT(11) DEFAULT NULL,
              `driver_id` INT(11) DEFAULT NULL,
              `guide_employee_id` INT(11) DEFAULT NULL,
              `guide_name` VARCHAR(120) DEFAULT NULL,
              `guide_phone` VARCHAR(40) DEFAULT NULL,
              `status` ENUM('open','full','confirmed','on_trip','done','cancelled') NOT NULL DEFAULT 'open',
              `note` TEXT DEFAULT NULL,
              `created_user` VARCHAR(100) DEFAULT NULL,
              `created_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `modified_user` VARCHAR(100) DEFAULT NULL,
              `modified_date` DATETIME DEFAULT NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_tsch_company_code` (`company_id`, `code`),
              KEY `ix_tsch_pkg_date` (`company_id`, `package_id`, `start_date`),
              CONSTRAINT `fk_tsch_package` FOREIGN KEY (`package_id`) REFERENCES `tour_packages` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `tour_bookings` (
              `id` INT(11) NOT NULL AUTO_INCREMENT,
              `company_id` INT(11) NOT NULL,
              `branch_id` INT(11) DEFAULT NULL,
              `document_number` VARCHAR(32) NOT NULL,
              `package_id` INT(11) NOT NULL,
              `schedule_id` INT(11) DEFAULT NULL,
              `trip_mode` ENUM('private','open_trip') NOT NULL DEFAULT 'private',
              `passenger_id` INT(11) NOT NULL,
              `date` DATE NOT NULL,
              `end_date` DATE NOT NULL,
              `time` TIME DEFAULT NULL,
              `pax_count` INT(11) NOT NULL DEFAULT 1,
              `meeting_point` VARCHAR(200) DEFAULT NULL,
              `pickup_address` VARCHAR(255) DEFAULT NULL,
              `vehicle_id` INT(11) DEFAULT NULL,
              `driver_id` INT(11) DEFAULT NULL,
              `guide_name` VARCHAR(120) DEFAULT NULL,
              `guide_phone` VARCHAR(40) DEFAULT NULL,
              `pricing_source` VARCHAR(40) NOT NULL DEFAULT 'calculator',
              `base_sell_total` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
              `addon_total` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
              `discount_amount` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
              `total_price` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
              `total_cost_hpp` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
              `estimated_profit` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
              `total_payment` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
              `total_operational_cost` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
              `note` TEXT DEFAULT NULL,
              `created_user` VARCHAR(100) DEFAULT NULL,
              `created_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `modified_user` VARCHAR(100) DEFAULT NULL,
              `modified_date` DATETIME DEFAULT NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_tbk_doc` (`document_number`),
              KEY `ix_tbk_company_date` (`company_id`, `date`),
              KEY `ix_tbk_schedule` (`schedule_id`),
              KEY `ix_tbk_package` (`package_id`),
              KEY `ix_tbk_pax` (`passenger_id`),
              CONSTRAINT `fk_tbk_package` FOREIGN KEY (`package_id`) REFERENCES `tour_packages` (`id`) ON DELETE RESTRICT,
              CONSTRAINT `fk_tbk_schedule` FOREIGN KEY (`schedule_id`) REFERENCES `tour_schedules` (`id`) ON DELETE SET NULL,
              CONSTRAINT `fk_tbk_passenger` FOREIGN KEY (`passenger_id`) REFERENCES `passengers` (`id`) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `tour_booking_items` (
              `id` INT(11) NOT NULL AUTO_INCREMENT,
              `booking_id` INT(11) NOT NULL,
              `company_id` INT(11) NOT NULL,
              `package_item_id` INT(11) DEFAULT NULL,
              `partner_id` INT(11) DEFAULT NULL,
              `name` VARCHAR(180) NOT NULL,
              `variant_label` VARCHAR(120) DEFAULT NULL,
              `category` ENUM('wajib','optional','addon','exclude') NOT NULL DEFAULT 'wajib',
              `calc_type` ENUM('per_pax','per_group','per_unit') NOT NULL DEFAULT 'per_pax',
              `qty` INT(11) NOT NULL DEFAULT 1,
              `unit_cost` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
              `unit_sell` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
              `subtotal_cost` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
              `subtotal_sell` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
              `is_included` TINYINT(1) NOT NULL DEFAULT 1,
              `settlement_id` INT(11) DEFAULT NULL,
              PRIMARY KEY (`id`),
              KEY `ix_tbi_booking` (`booking_id`),
              KEY `ix_tbi_partner` (`company_id`, `partner_id`, `settlement_id`),
              CONSTRAINT `fk_tbi_booking` FOREIGN KEY (`booking_id`) REFERENCES `tour_bookings` (`id`) ON DELETE CASCADE,
              CONSTRAINT `fk_tbi_partner` FOREIGN KEY (`partner_id`) REFERENCES `tour_partners` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `tour_booking_participants` (
              `id` INT(11) NOT NULL AUTO_INCREMENT,
              `booking_id` INT(11) NOT NULL,
              `company_id` INT(11) NOT NULL,
              `passenger_id` INT(11) DEFAULT NULL,
              `name` VARCHAR(160) NOT NULL,
              `age` TINYINT UNSIGNED DEFAULT NULL,
              `gender` VARCHAR(1) DEFAULT NULL,
              `phone` VARCHAR(40) DEFAULT NULL,
              `id_number` VARCHAR(40) DEFAULT NULL,
              `note` VARCHAR(160) DEFAULT NULL,
              `is_leader` TINYINT(1) NOT NULL DEFAULT 0,
              PRIMARY KEY (`id`),
              KEY `ix_tbp_booking` (`booking_id`),
              CONSTRAINT `fk_tbp_booking` FOREIGN KEY (`booking_id`) REFERENCES `tour_bookings` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `tour_partner_settlements` (
              `id` INT(11) NOT NULL AUTO_INCREMENT,
              `company_id` INT(11) NOT NULL,
              `branch_id` INT(11) DEFAULT NULL,
              `partner_id` INT(11) NOT NULL,
              `booking_id` INT(11) DEFAULT NULL,
              `schedule_id` INT(11) DEFAULT NULL,
              `settlement_date` DATE NOT NULL,
              `amount` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
              `payment_method` VARCHAR(64) NOT NULL DEFAULT 'Transfer Bank',
              `reference_no` VARCHAR(100) DEFAULT NULL,
              `cash_tx_id` INT(11) DEFAULT NULL,
              `note` VARCHAR(255) DEFAULT NULL,
              `created_user` VARCHAR(100) DEFAULT NULL,
              `created_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `ix_tps_partner_date` (`company_id`, `partner_id`, `settlement_date`),
              KEY `ix_tps_booking` (`booking_id`),
              KEY `ix_tps_cash_tx` (`cash_tx_id`),
              CONSTRAINT `fk_tps_partner` FOREIGN KEY (`partner_id`) REFERENCES `tour_partners` (`id`) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
        foreach ($ddls as $sql) {
            $db->query($sql);
        }
    }

    // Migrasi kolom umur & jenis kelamin pada tabel manifest peserta (idempoten)
    if (!tour_column_exists('tour_booking_participants', 'age')) {
        $db->query("ALTER TABLE `tour_booking_participants` ADD COLUMN `age` TINYINT UNSIGNED DEFAULT NULL AFTER `name`");
    }
    if (!tour_column_exists('tour_booking_participants', 'gender')) {
        $db->query("ALTER TABLE `tour_booking_participants` ADD COLUMN `gender` VARCHAR(1) DEFAULT NULL AFTER `age`");
    }
    if (!tour_column_exists('tour_package_items', 'pax_step')) {
        $db->query("ALTER TABLE `tour_package_items` ADD COLUMN `pax_step` INT(11) DEFAULT NULL AFTER `max_pax`");
    }
    foreach (['tour_package_items', 'tour_booking_items'] as $calcTbl) {
        $colRes = $db->query("SHOW COLUMNS FROM `{$calcTbl}` LIKE 'calc_type'");
        $colRow = $colRes ? $colRes->fetch_assoc() : null;
        if ($colRes) {
            $colRes->close();
        }
        if ($colRow && !str_contains((string) ($colRow['Type'] ?? ''), 'per_unit')) {
            $db->query("ALTER TABLE `{$calcTbl}` MODIFY COLUMN `calc_type` ENUM('per_pax','per_group','per_unit') NOT NULL DEFAULT 'per_pax'");
        }
    }

    if (!tour_column_exists('tour_bookings', 'total_operational_cost')) {
        $db->query("ALTER TABLE `tour_bookings` ADD COLUMN `total_operational_cost` DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER `total_payment`");
    }
    if (!tour_column_exists('tour_package_items', 'variant_options')) {
        $db->query("ALTER TABLE `tour_package_items` ADD COLUMN `variant_options` TEXT DEFAULT NULL AFTER `note`");
    }
    if (!tour_column_exists('tour_booking_items', 'variant_label')) {
        $db->query("ALTER TABLE `tour_booking_items` ADD COLUMN `variant_label` VARCHAR(120) DEFAULT NULL AFTER `name`");
    }
    if (!tour_column_exists('tour_schedules', 'guide_employee_id')) {
        $db->query("ALTER TABLE `tour_schedules` ADD COLUMN `guide_employee_id` INT(11) DEFAULT NULL AFTER `driver_id`");
    }

    $boatVarJson = json_encode(tour_boat_default_variants(), JSON_UNESCAPED_UNICODE);
    $stBoatBf = $db->prepare("UPDATE `tour_package_items` SET `variant_options` = ? WHERE `name` IN ('Transportasi Kapal Berangkat', 'Transportasi Kapal Pulang') AND (`variant_options` IS NULL OR `variant_options` = '')");
    $stBoatBf->bind_param('s', $boatVarJson);
    $stBoatBf->execute();
    $stBoatBf->close();

    $pRes = $db->query("SELECT COUNT(*) FROM permissions WHERE name IN ('tour.view','tour.manage','tour.finance')");
    $pCnt = $pRes ? (int) $pRes->fetch_row()[0] : 0;
    if ($pRes) {
        $pRes->close();
    }
    if ($pCnt < 3) {
        $db->query("INSERT IGNORE INTO permissions (name, description, module) VALUES
            ('tour.view',    'Lihat katalog paket wisata, jadwal & pemesanan wisata', 'tour'),
            ('tour.manage',  'Kelola paket wisata, jadwal open trip & pemesanan wisata', 'tour'),
            ('tour.finance', 'Kelola HPP mitra, settlement & laporan profit wisata', 'tour')");
        $db->query("INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r JOIN permissions p ON p.module = 'tour' WHERE r.id IN (1, 2)");
        $db->query("INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT 4, p.id FROM permissions p WHERE p.name IN ('tour.view','tour.manage')");
        if ($hasSess && !empty($_SESSION['user_id']) && !empty($_SESSION['role_name']) && function_exists('load_permissions')) {
            $_SESSION['permissions'] = load_permissions((int) $_SESSION['user_id'], (string) $_SESSION['role_name']);
        }
    }

    finance_ensure_global_cash_categories();

    if ($hasSess) {
        $_SESSION['_vst_schema_tour_v7'] = 1;
    }
    $done = true;
}

/** Pilihan varian default Transportasi Kapal (Pulau Pari). */
function tour_boat_default_variants(): array
{
    return [
        ['label' => 'Traditional',       'cost_price' => 75000.0,  'sell_price' => 75000.0,  'is_default' => true],
        ['label' => 'Dishub',            'cost_price' => 50000.0,  'sell_price' => 50000.0,  'is_default' => false],
        ['label' => 'Premium SpeedBoat', 'cost_price' => 200000.0, 'sell_price' => 200000.0, 'is_default' => false],
    ];
}

/**
 * Parse daftar varian item komponen (dari JSON DB maupun teks input "Label:Harga, ...").
 * Mendukung format: "Traditional:75000, Dishub:50000, Premium SpeedBoat:200000"
 * atau "Label:Modal:Jual" serta penanda default "*".
 *
 * @return array<int, array{label:string, cost_price:float, sell_price:float, is_default:bool}>
 */
function tour_parse_item_variants(?string $raw): array
{
    $raw = trim((string) $raw);
    if ($raw === '') {
        return [];
    }
    $out = [];
    if (str_starts_with($raw, '[')) {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            foreach ($decoded as $v) {
                if (!is_array($v)) continue;
                $lbl = trim((string) ($v['label'] ?? $v['name'] ?? ''));
                if ($lbl === '') continue;
                $cost = round(max(0.0, (float) ($v['cost_price'] ?? $v['cost'] ?? 0)), 2);
                $sell = round(max(0.0, (float) ($v['sell_price'] ?? $v['sell'] ?? $cost)), 2);
                $out[] = [
                    'label'      => $lbl,
                    'cost_price' => $cost,
                    'sell_price' => $sell,
                    'is_default' => !empty($v['is_default']),
                ];
            }
        }
    } else {
        $chunks = preg_split('/[\r\n,;]+/', $raw) ?: [];
        foreach ($chunks as $chunk) {
            $chunk = trim((string) $chunk);
            if ($chunk === '') continue;
            $parts = array_map('trim', explode(':', $chunk));
            $lbl = (string) ($parts[0] ?? '');
            $isDef = false;
            if (str_ends_with($lbl, '*')) {
                $isDef = true;
                $lbl = trim(substr($lbl, 0, -1));
            } elseif (stripos($lbl, '(default)') !== false) {
                $isDef = true;
                $lbl = trim((string) preg_replace('/\s*\(default\)/i', '', $lbl));
            }
            if ($lbl === '') continue;
            $cost = isset($parts[1]) ? (float) preg_replace('/[^0-9.]/', '', $parts[1]) : 0.0;
            $sell = isset($parts[2]) ? (float) preg_replace('/[^0-9.]/', '', $parts[2]) : $cost;
            $out[] = [
                'label'      => $lbl,
                'cost_price' => round(max(0.0, $cost), 2),
                'sell_price' => round(max(0.0, $sell), 2),
                'is_default' => $isDef,
            ];
        }
    }
    if (!$out) {
        return [];
    }
    $hasDef = false;
    foreach ($out as &$v) {
        if ($v['is_default'] && !$hasDef) {
            $hasDef = true;
        } else {
            $v['is_default'] = false;
        }
    }
    unset($v);
    if (!$hasDef) {
        $out[0]['is_default'] = true;
    }
    return $out;
}

/** Format array/JSON varian item menjadi string ringkas untuk form paket wisata. */
function tour_format_item_variants_text(?string $json): string
{
    $vars = tour_parse_item_variants($json);
    if (!$vars) {
        return '';
    }
    $parts = [];
    foreach ($vars as $idx => $v) {
        $lbl = $v['label'] . ($v['is_default'] && $idx > 0 ? '*' : '');
        $c   = (int) round($v['cost_price']);
        $s   = (int) round($v['sell_price']);
        $parts[] = ($c === $s) ? "{$lbl}:{$s}" : "{$lbl}:{$c}:{$s}";
    }
    return implode(', ', $parts);
}

/** Muat detail 1 paket wisata beserta item komponen & tier harga. */
function tour_package_load(int $packageId, int $companyId): ?array
{
    tour_ensure_schema();
    $db = db();
    $st = $db->prepare('SELECT * FROM tour_packages WHERE id = ? AND company_id = ? LIMIT 1');
    $st->bind_param('ii', $packageId, $companyId);
    $st->execute();
    $pkg = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$pkg) {
        return null;
    }

    $stI = $db->prepare('SELECT i.*, tp.name AS partner_name
        FROM tour_package_items i
        LEFT JOIN tour_partners tp ON tp.id = i.partner_id
        WHERE i.package_id = ? AND i.company_id = ?
        ORDER BY i.sort_order ASC, i.id ASC');
    $stI->bind_param('ii', $packageId, $companyId);
    $stI->execute();
    $items = $stI->get_result()->fetch_all(MYSQLI_ASSOC);
    $stI->close();

    $stT = $db->prepare('SELECT * FROM tour_package_tiers WHERE package_id = ? AND company_id = ? ORDER BY pax_count ASC');
    $stT->bind_param('ii', $packageId, $companyId);
    $stT->execute();
    $tiers = $stT->get_result()->fetch_all(MYSQLI_ASSOC);
    $stT->close();

    return ['package' => $pkg, 'items' => $items, 'tiers' => $tiers];
}

/** Hitung qty default item komponen (per_pax, per_unit kapasitas maks/unit, per_group kelipatan). */
function tour_item_default_qty(string $calcType, int $paxCount, ?int $paxStep = null): int
{
    $paxCount = max(1, $paxCount);
    $step     = (int) ($paxStep ?? 0);
    if ($calcType === 'per_unit') {
        return $step > 0 ? (int) ceil($paxCount / $step) : 1;
    }
    if ($calcType === 'per_group') {
        return $step > 0 ? (intdiv($paxCount, $step) + 1) : 1;
    }
    return $paxCount;
}

/** Helper pembulatan ke atas sesuai kelipatan (default Rp 1.000). */
function tour_round_up(float $amount, int $step = 1000): float
{
    if ($amount <= 0) {
        return 0.0;
    }
    if ($step <= 1) {
        return round($amount, 0);
    }
    return ceil($amount / $step) * $step;
}

/**
 * Mesin kalkulasi harga jual & Modal Mitra (HPP) wisata.
 * Mendukung:
 *  - Biaya variabel (per_pax) & tetap (per_group) berdasarkan rentang min_pax..max_pax
 *  - Ketergantungan item (depends_on_item_id, mis. Kamera Bawah Laut hanya aktif jika Kapal Snorkeling aktif)
 *  - Exclude (bayar di tempat) -> tidak dihitung di tagihan, ditampilkan terpisah di brosur/voucher
 *  - Harga Tier Publik (Private Trip bila jumlah pax cocok) vs Kalkulator Komponen Aktual (untuk pax ganjil / custom)
 *  - Open Trip (harga flat per pax × jumlah pax + add-on tambahan)
 *
 * @param array{included_item_ids?:?array, custom_qty?:array<int|string,int>, discount?:float, schedule_price_override?:?float} $opts
 */
function tour_calculate_quote(array $package, array $items, array $tiers, int $paxCount, array $opts = []): array
{
    $paxCount       = max(1, $paxCount);
    $tripMode       = (string) ($package['trip_mode'] ?? 'private');
    $marginPct      = max(0.0, (float) ($package['default_margin_pct'] ?? 10.0));
    $roundingStep   = max(1, (int) ($package['rounding_step'] ?? 1000));
    $discount       = max(0.0, round((float) ($opts['discount'] ?? 0), 2));
    $hasCustomSel   = array_key_exists('included_item_ids', $opts) && is_array($opts['included_item_ids']);
    $selectedMap    = [];
    if ($hasCustomSel) {
        foreach ($opts['included_item_ids'] as $sid) {
            $idInt = (int) $sid;
            if ($idInt > 0) {
                $selectedMap[$idInt] = true;
            }
        }
    }
    $customQtyMap = [];
    foreach (($opts['custom_qty'] ?? []) as $k => $v) {
        $idInt = (int) $k;
        if ($idInt > 0) {
            $customQtyMap[$idInt] = max(0, (int) $v);
        }
    }
    $customVariantMap = [];
    foreach (($opts['custom_variant'] ?? []) as $k => $v) {
        $idInt = (int) $k;
        $lbl   = trim((string) $v);
        if ($idInt > 0 && $lbl !== '') {
            $customVariantMap[$idInt] = $lbl;
        }
    }

    $inRange = static function (array $it, int $pax): bool {
        $minP = isset($it['min_pax']) && $it['min_pax'] !== '' && $it['min_pax'] !== null ? (int) $it['min_pax'] : null;
        $maxP = isset($it['max_pax']) && $it['max_pax'] !== '' && $it['max_pax'] !== null ? (int) $it['max_pax'] : null;
        if ($minP !== null && $pax < $minP) {
            return false;
        }
        if ($maxP !== null && $pax > $maxP) {
            return false;
        }
        return true;
    };

    // Pass 1: tentukan apakah item berada pada rentang pax & sedang terpilih (default maupun custom)
    $defaultActiveById = [];
    $actualActiveById  = [];
    $excludedItems     = [];
    $rangeById         = [];

    foreach ($items as $it) {
        $itemId   = (int) ($it['id'] ?? 0);
        $cat      = (string) ($it['category'] ?? 'wajib');
        $defSel   = !empty($it['default_selected']);
        $isInRng  = $inRange($it, $paxCount);
        $rangeById[$itemId] = $isInRng;

        if ($cat === 'exclude') {
            $excludedItems[] = [
                'package_item_id' => $itemId,
                'name'            => (string) $it['name'],
                'name_en'         => (string) ($it['name_en'] ?? ''),
                'calc_type'       => (string) ($it['calc_type'] ?? 'per_pax'),
                'unit_sell'       => (float) ($it['sell_price'] ?? 0),
                'unit_cost'       => (float) ($it['cost_price'] ?? 0),
                'note'            => (string) ($it['note'] ?? ''),
            ];
            $defaultActiveById[$itemId] = false;
            $actualActiveById[$itemId]  = false;
            continue;
        }

        $defActive = $isInRng && ($cat === 'wajib' ? true : $defSel);
        if (!$isInRng) {
            $actActive = false;
        } elseif ($hasCustomSel) {
            if ($cat === 'wajib') {
                // Item wajib tetap aktif, kecuali punya parent depends_on yang dimatikan
                $actActive = true;
            } else {
                $actActive = isset($selectedMap[$itemId]);
            }
        } else {
            $actActive = $defActive;
        }

        $defaultActiveById[$itemId] = $defActive;
        $actualActiveById[$itemId]  = $actActive;
    }

    // Pass 2: selesaikan depends_on_item_id (mis. Kamera Bawah Laut hanya aktif jika Kapal Snorkeling aktif)
    foreach ($items as $it) {
        $itemId = (int) ($it['id'] ?? 0);
        $depId  = !empty($it['depends_on_item_id']) ? (int) $it['depends_on_item_id'] : 0;
        if ($depId > 0) {
            if (empty($defaultActiveById[$depId])) {
                $defaultActiveById[$itemId] = false;
            }
            if (empty($actualActiveById[$depId])) {
                $actualActiveById[$itemId] = false;
            }
        }
    }

    // Pass 3: hitung qty & subtotal default vs aktual
    $resolvedItems   = [];
    $defaultSellSum  = 0.0;
    $actualSellSum   = 0.0;
    $actualCostSum   = 0.0;
    $hasChangedItems = false;

    foreach ($items as $it) {
        $itemId   = (int) ($it['id'] ?? 0);
        $cat      = (string) ($it['category'] ?? 'wajib');
        if ($cat === 'exclude') {
            continue;
        }
        $calcType = (string) ($it['calc_type'] ?? 'per_pax');
        $paxStep  = (isset($it['pax_step']) && $it['pax_step'] !== '' && $it['pax_step'] !== null && (int) $it['pax_step'] > 0)
            ? (int) $it['pax_step']
            : null;
        $unitCost = round((float) ($it['cost_price'] ?? 0), 2);
        $unitSell = round((float) ($it['sell_price'] ?? 0), 2);
        $defUnitSell = $unitSell;
        $variants = tour_parse_item_variants($it['variant_options'] ?? null);
        $selectedVarLabel = null;
        if ($variants) {
            $defaultVar = $variants[0];
            foreach ($variants as $vr) {
                if (!empty($vr['is_default'])) {
                    $defaultVar = $vr;
                    break;
                }
            }
            $activeVar = $defaultVar;
            if (isset($customVariantMap[$itemId])) {
                $wantVar = mb_strtolower($customVariantMap[$itemId], 'UTF-8');
                foreach ($variants as $vr) {
                    if (mb_strtolower((string) $vr['label'], 'UTF-8') === $wantVar) {
                        $activeVar = $vr;
                        break;
                    }
                }
            }
            $defUnitSell      = round((float) $defaultVar['sell_price'], 2);
            $unitCost         = round((float) $activeVar['cost_price'], 2);
            $unitSell         = round((float) $activeVar['sell_price'], 2);
            $selectedVarLabel = (string) $activeVar['label'];
            if (strcasecmp($selectedVarLabel, (string) $defaultVar['label']) !== 0) {
                $hasChangedItems = true;
            }
        }
        $isInRng  = $rangeById[$itemId] ?? true;

        $defActive = !empty($defaultActiveById[$itemId]);
        $actActive = !empty($actualActiveById[$itemId]);

        $autoQty = tour_item_default_qty($calcType, $paxCount, $paxStep);
        $defQty  = $defActive ? $autoQty : 0;
        if (!$actActive) {
            $actQty = 0;
        } elseif (isset($customQtyMap[$itemId])) {
            $actQty = $customQtyMap[$itemId];
            if ($actQty === 0) {
                $actActive = false;
            }
        } else {
            $actQty = $autoQty;
        }

        if ($actActive !== $defActive || $actQty !== $defQty) {
            $hasChangedItems = true;
        }

        $defaultSellSum += round($defUnitSell * $defQty, 2);
        $subSell = $actActive ? round($unitSell * $actQty, 2) : 0.0;
        $subCost = $actActive ? round($unitCost * $actQty, 2) : 0.0;
        if ($actActive) {
            $actualSellSum += $subSell;
            $actualCostSum += $subCost;
        }

        $resolvedItems[] = [
            'package_item_id'    => $itemId,
            'partner_id'         => !empty($it['partner_id']) ? (int) $it['partner_id'] : null,
            'partner_name'       => (string) ($it['partner_name'] ?? ''),
            'name'               => (string) $it['name'],
            'name_en'            => (string) ($it['name_en'] ?? ''),
            'selected_variant'   => $selectedVarLabel,
            'variants'           => $variants,
            'category'           => $cat,
            'calc_type'          => $calcType,
            'pax_step'           => $paxStep,
            'in_pax_range'       => $isInRng,
            'depends_on_item_id' => !empty($it['depends_on_item_id']) ? (int) $it['depends_on_item_id'] : null,
            'default_selected'   => $defActive,
            'is_included'        => $actActive,
            'qty'                => $actQty,
            'unit_cost'          => $unitCost,
            'unit_sell'          => $unitSell,
            'subtotal_cost'      => $subCost,
            'subtotal_sell'      => $subSell,
            'note'               => (string) ($it['note'] ?? ''),
        ];
    }

    $addonDelta    = round($actualSellSum - $defaultSellSum, 2);
    $pricingSource = 'calculator';
    $baseSellTotal = 0.0;
    $addonTotal    = 0.0;

    if ($tripMode === 'open_trip') {
        $unitOpen = isset($opts['schedule_price_override']) && $opts['schedule_price_override'] !== null && (float) $opts['schedule_price_override'] > 0
            ? (float) $opts['schedule_price_override']
            : (float) ($package['open_trip_price'] ?? 0);
        if ($unitOpen <= 0 && $defaultSellSum > 0) {
            $unitOpen = tour_round_up(($defaultSellSum * (1 + ($marginPct / 100))) / $paxCount, $roundingStep);
        }
        $baseSellTotal = round($unitOpen * $paxCount, 2);
        $addonTotal    = $addonDelta;
        $pricingSource = 'open_trip';
    } else {
        // Cek apakah jumlah pax cocok persis dengan tabel Tier Harga Publik
        $matchedTier = null;
        foreach ($tiers as $t) {
            if ((int) ($t['pax_count'] ?? 0) === $paxCount && (float) ($t['total_price'] ?? 0) > 0) {
                $matchedTier = $t;
                break;
            }
        }
        if ($matchedTier !== null) {
            $baseSellTotal = round((float) $matchedTier['total_price'], 2);
            $addonTotal    = $addonDelta;
            $pricingSource = $hasChangedItems ? 'tier_plus_addon' : 'tier';
        } else {
            // Jumlah pax ganjil / belum ada di tier -> pakai Kalkulator Komponen Aktual!
            $computedBase = $defaultSellSum > 0 ? $defaultSellSum : $actualSellSum;
            if ($marginPct > 0) {
                $computedBase = tour_round_up($computedBase * (1 + ($marginPct / 100)), $roundingStep);
            } else {
                $computedBase = round($computedBase, 2);
            }
            $baseSellTotal = $computedBase;
            $addonTotal    = $addonDelta;
            $pricingSource = 'calculator_actual';
        }
    }

    $grossTotal      = max(0.0, round($baseSellTotal + $addonTotal, 2));
    $totalPrice      = max(0.0, round($grossTotal - $discount, 2));
    $pricePerPax     = round($totalPrice / $paxCount, 2);
    $totalCostHpp    = round($actualCostSum, 2);
    $estimatedProfit = round($totalPrice - $totalCostHpp, 2);
    $actualMarginPct = $totalPrice > 0 ? round(($estimatedProfit / $totalPrice) * 100, 2) : 0.0;

    return [
        'pax_count'          => $paxCount,
        'trip_mode'          => $tripMode,
        'pricing_source'     => $pricingSource,
        'default_sell_sum'   => round($defaultSellSum, 2),
        'actual_sell_sum'    => round($actualSellSum, 2),
        'base_sell_total'    => $baseSellTotal,
        'addon_total'        => $addonTotal,
        'discount_amount'    => $discount,
        'total_price'        => $totalPrice,
        'price_per_pax'      => $pricePerPax,
        'total_cost_hpp'     => $totalCostHpp,
        'estimated_profit'   => $estimatedProfit,
        'margin_pct'         => $actualMarginPct,
        'items_resolved'     => $resolvedItems,
        'excluded_items'     => $excludedItems,
    ];
}

/** Format brosur WhatsApp siap salin/kirim (Bahasa Indonesia atau English). */
function tour_generate_brochure_text(int $packageId, int $companyId, string $lang = 'id'): string
{
    $loaded = tour_package_load($packageId, $companyId);
    if (!$loaded) {
        return '';
    }
    $pkg   = $loaded['package'];
    $items = $loaded['items'];
    $tiers = $loaded['tiers'];
    $isEn  = strtolower($lang) === 'en';

    $stC = db()->prepare('SELECT name, phone_number FROM companies WHERE id = ? LIMIT 1');
    $stC->bind_param('i', $companyId);
    $stC->execute();
    $comp = $stC->get_result()->fetch_assoc() ?: [];
    $stC->close();
    $compPhone = trim((string) ($comp['phone_number'] ?? '')) ?: 'Admin kami';
    $compName  = trim((string) ($comp['name'] ?? '')) ?: APP_NAME;

    $days   = max(1, (int) ($pkg['duration_days'] ?? 1));
    $nights = max(0, (int) ($pkg['duration_nights'] ?? 0));
    $durLbl = $isEn ? "{$days}D{$nights}N" : "{$days}H{$nights}M";
    $title  = ($isEn && !empty($pkg['name_en'])) ? (string) $pkg['name_en'] : (string) $pkg['name'];
    $modeEn = $pkg['trip_mode'] === 'open_trip' ? 'OPEN TRIP' : 'PRIVATE TRIP';

    $lines   = [];
    $lines[] = "*" . mb_strtoupper($title, 'UTF-8') . " ({$durLbl})* 🏝️";
    if (!empty($pkg['meeting_point'])) {
        $lines[] = ($isEn ? 'Meeting Point / Start: ' : 'Berangkat dari: ') . trim((string) $pkg['meeting_point']);
    }
    if ($pkg['trip_mode'] === 'open_trip') {
        $lines[] = $isEn
            ? 'Open Trip · Follows scheduled batch dates'
            : 'Open Trip · Berangkat sesuai jadwal batch kuota';
    } else {
        $lines[] = $isEn
            ? 'Flexible dates · Private group (not combined with other guests)'
            : 'Tanggal fleksibel · Private group (tidak digabung tamu lain)';
    }
    $lines[] = '';

    if ($pkg['trip_mode'] === 'open_trip') {
        $lines[] = $isEn ? '*Package Price:*' : '*Harga Paket:*';
        $lines[] = '• ' . ($isEn ? 'Open Trip Rate: ' : 'Tarif Open Trip: ') . '*' . rupiah((float) $pkg['open_trip_price']) . ($isEn ? '/person*' : '/orang*');
    } elseif ($tiers) {
        $lines[] = $isEn ? "*Package Price List ({$days} Days {$nights} Nights):*" : "*Daftar Harga Paket ({$days} Hari {$nights} Malam):*";
        foreach ($tiers as $t) {
            $px  = (int) $t['pax_count'];
            $ppx = rupiah((float) $t['price_per_pax']);
            $tot = rupiah((float) $t['total_price']);
            $lines[] = $isEn
                ? "* {$px} Pax: *{$ppx}/person* (Total {$tot})"
                : "* {$px} Orang: *{$ppx}/orang* (Total {$tot})";
        }
        $lines[] = $isEn
            ? '_Other group sizes / custom add-ons? Available via actual quote calculation._'
            : '_Jumlah peserta lain / custom fasilitas tersedia — dihitung menyesuaikan jumlah peserta._';
    }
    $lines[] = '';

    $inc = [];
    $exc = [];
    $seenNames = [];
    foreach ($items as $it) {
        $cat = (string) ($it['category'] ?? 'wajib');
        $nm  = ($isEn && !empty($it['name_en'])) ? trim((string) $it['name_en']) : trim((string) $it['name']);
        if ($nm === '') {
            continue;
        }
        if ($cat === 'exclude') {
            $priceHint = (float) ($it['sell_price'] ?? 0) > 0 ? (' (' . rupiah((float) $it['sell_price']) . ')') : '';
            $exc[]     = $nm . $priceHint;
        } elseif ($cat === 'wajib' || ($cat === 'optional' && !empty($it['default_selected']))) {
            $cleanKey = mb_strtolower(preg_replace('/\s*\([^)]*\)/', '', $nm), 'UTF-8');
            if (!isset($seenNames[$cleanKey])) {
                $seenNames[$cleanKey] = true;
                $inc[] = $nm;
            }
        }
    }

    if ($inc) {
        $lines[] = $isEn ? '*Facilities Included:*' : '*Fasilitas Sudah Termasuk:*';
        foreach ($inc as $iName) {
            $lines[] = "✅ {$iName}";
        }
        $lines[] = '';
    }

    if ($exc) {
        $lines[] = $isEn ? '*Excluded (Pay On-Site):*' : '*Belum Termasuk (Bayar di Tempat):*';
        foreach ($exc as $eName) {
            $lines[] = "* {$eName}";
        }
        $lines[] = '';
    }

    if ($isEn) {
        $lines[] = "Ready for a hassle-free getaway with *{$compName}*? 🌊✨";
        $lines[] = "👉 Book & check availability now: *{$compPhone}* 📲";
    } else {
        $lines[] = "Siap liburan praktis bersama *{$compName}*? 🌊✨";
        $lines[] = "👉 Cek ketersediaan tanggal & booking sekarang: *{$compPhone}* 📲";
    }

    return implode("\n", $lines);
}

/**
 * Seed contoh nyata dari data user: Private Trip Pulau Pari 2H1M (Start Kali Adem)
 * lengkap dengan 17 item variabel/tetap/optional/addon/exclude & 6 tier harga publik.
 */
function tour_seed_pulau_pari_sample(int $companyId, string $user = 'system'): int
{
    tour_ensure_schema();
    $db = db();

    $code = 'PARI-2H1M-PRV';
    $chk  = $db->prepare('SELECT id FROM tour_packages WHERE company_id = ? AND code = ? LIMIT 1');
    $chk->bind_param('is', $companyId, $code);
    $chk->execute();
    $existingId = (int) ($chk->get_result()->fetch_column() ?: 0);
    $chk->close();
    if ($existingId > 0) {
        return $existingId;
    }

    // Buat/cari mitra contoh Pulau Pari
    $stP = $db->prepare("SELECT id FROM tour_partners WHERE company_id = ? AND code = 'MTR-PARI' LIMIT 1");
    $stP->bind_param('i', $companyId);
    $stP->execute();
    $partnerId = (int) ($stP->get_result()->fetch_column() ?: 0);
    $stP->close();
    if ($partnerId <= 0) {
        $insP = $db->prepare("INSERT INTO tour_partners
            (company_id, code, name, partner_type, contact_person, phone, note, is_active, created_user)
            VALUES (?, 'MTR-PARI', 'Mitra Lokal Pulau Pari', 'pulau', 'Koordinator Pulau Pari', '081200001122', 'Vendor kapal Kali Adem, homestay AC, makan 3x+BBQ & snorkeling Pulau Pari', 1, ?)");
        $insP->bind_param('is', $companyId, $user);
        $insP->execute();
        $partnerId = (int) $db->insert_id;
        $insP->close();
    }

    $itinerary = "Hari 1:\n"
        . "06.30 - Kumpul di Pelabuhan Kali Adem, Muara Angke\n"
        . "08.00 - Berangkat menuju Pulau Pari (estimasi 1,5–2 jam)\n"
        . "10.30 - Tiba, check-in Homestay AC & makan siang\n"
        . "13.00 - Snorkeling (Bintang Rama / APL / Pulau Tikus) + dokumentasi underwater\n"
        . "17.00 - Hunting sunset di Pantai Pasir Perawan / LIPI\n"
        . "19.30 - Makan malam + BBQ ikan bakar\n\n"
        . "Hari 2:\n"
        . "05.30 - Sunrise & sepedaan santai keliling pulau\n"
        . "08.00 - Sarapan & persiapan check-out\n"
        . "11.00 - Kembali ke Pelabuhan Kali Adem";

    $terms = "1. DP minimal 30%–50% saat pemesanan untuk penguncian jadwal homestay & kuota kapal.\n"
        . "2. Pelunasan paling lambat H-3 sebelum keberangkatan atau sebelum naik kapal di Kali Adem.\n"
        . "3. Jadwal kapal dan spot snorkeling menyesuaikan kondisi cuaca laut setempat.\n"
        . "4. Biaya tiket pantai & watersport opsional dibayar langsung di lokasi oleh peserta.";

    $insPkg = $db->prepare("INSERT INTO tour_packages
        (company_id, code, name, name_en, trip_mode, transport_mode, destination, meeting_point,
         duration_days, duration_nights, default_margin_pct, rounding_step, open_trip_price, min_pax, max_pax,
         itinerary, terms, notes, is_active, created_user)
        VALUES (?, ?, 'Private Trip Pulau Pari 2H1M', 'Private Trip Pari Island', 'private', 'partner_only',
                'Pulau Pari, Kepulauan Seribu', 'Pelabuhan Kali Adem, Muara Angke',
                2, 1, 10.00, 1000, 0, 2, NULL, ?, ?, 'Paket contoh sesuai rincian modal mitra & price list resmi Pulau Pari', 1, ?)");
    $insPkg->bind_param('issss', $companyId, $code, $itinerary, $terms, $user);
    $insPkg->execute();
    $pkgId = (int) $db->insert_id;
    $insPkg->close();

    // 19 item komponen sesuai CSV user (Kapal Berangkat & Pulang dipisah + kapal snorkeling 13-20)
    $boatVars = tour_boat_default_variants();
    $rawItems = [
        ['sort' => 1,  'name' => 'Transportasi Kapal Berangkat',           'name_en' => 'Boat Ticket Depart (Kali Adem – Pari Island)', 'cat' => 'optional', 'calc' => 'per_pax',   'min' => 1,  'max' => null, 'dep' => null,  'cost' => 75000,  'sell' => 75000,  'def' => 1, 'variants' => $boatVars],
        ['sort' => 2,  'name' => 'Transportasi Kapal Pulang',              'name_en' => 'Boat Ticket Return (Pari Island – Kali Adem)', 'cat' => 'optional', 'calc' => 'per_pax',   'min' => 1,  'max' => null, 'dep' => null,  'cost' => 75000,  'sell' => 75000,  'def' => 1, 'variants' => $boatVars],
        ['sort' => 3,  'name' => 'Makan 3x + BBQ (Prasmanan)',             'name_en' => '3x Meals + BBQ (Grilled Fish)',                    'cat' => 'wajib',    'calc' => 'per_pax',   'min' => 1,  'max' => null, 'dep' => null,  'cost' => 80000,  'sell' => 80000,  'def' => 1],
        ['sort' => 4,  'name' => 'Peron Pelabuhan',                        'name_en' => 'Port Boarding Fee',                                'cat' => 'wajib',    'calc' => 'per_pax',   'min' => 1,  'max' => null, 'dep' => null,  'cost' => 2000,   'sell' => 2000,   'def' => 1],
        ['sort' => 5,  'name' => 'Alat Snorkeling',                        'name_en' => 'Complete Snorkeling Gear',                         'cat' => 'optional', 'calc' => 'per_pax',   'min' => 1,  'max' => null, 'dep' => null,  'cost' => 15000,  'sell' => 20000,  'def' => 1],
        ['sort' => 6,  'name' => 'Sewa Sepeda 2 Hari',                     'name_en' => '2-Day Bicycle Rental',                             'cat' => 'optional', 'calc' => 'per_pax',   'min' => 1,  'max' => null, 'dep' => null,  'cost' => 15000,  'sell' => 20000,  'def' => 1],
        ['sort' => 7,  'name' => 'Sewa Sepeda Listrik (Add-On)',           'name_en' => 'Electric Bicycle Rental (Add-On)',                 'cat' => 'addon',    'calc' => 'per_pax',   'min' => 1,  'max' => null, 'dep' => null,  'cost' => 150000, 'sell' => 150000, 'def' => 0],
        ['sort' => 8,  'name' => 'Sewa Motor (Add-On)',                    'name_en' => 'Motorbike Rental (Add-On)',                        'cat' => 'addon',    'calc' => 'per_pax',   'min' => 1,  'max' => null, 'dep' => null,  'cost' => 250000, 'sell' => 250000, 'def' => 0],
        ['sort' => 9,  'name' => 'Tiket Pantai Pasir Perawan',             'name_en' => 'Pasir Perawan Beach Entrance',                     'cat' => 'exclude',  'calc' => 'per_pax',   'min' => 1,  'max' => null, 'dep' => null,  'cost' => 5000,   'sell' => 5000,   'def' => 0],
        ['sort' => 10, 'name' => 'Tiket Pantai Bintang',                   'name_en' => 'Bintang Beach Entrance',                           'cat' => 'exclude',  'calc' => 'per_pax',   'min' => 1,  'max' => null, 'dep' => null,  'cost' => 2500,   'sell' => 2500,   'def' => 0],
        ['sort' => 11, 'name' => 'Tiket Pantai Rengge',                    'name_en' => 'Rengge Beach Entrance',                            'cat' => 'exclude',  'calc' => 'per_pax',   'min' => 1,  'max' => null, 'dep' => null,  'cost' => 2500,   'sell' => 2500,   'def' => 0],
        ['sort' => 12, 'name' => 'Penginapan / Homestay AC (2–12 org)',    'name_en' => 'AC Homestay / Accommodation',                      'cat' => 'wajib',    'calc' => 'per_group', 'min' => 1,  'max' => 12,   'dep' => null,  'cost' => 500000, 'sell' => 500000, 'def' => 1],
        ['sort' => 13, 'name' => 'Penginapan / Homestay Besar (13–18 org)', 'name_en' => 'Large AC Homestay / Accommodation (13–18 pax/unit)', 'cat' => 'wajib', 'calc' => 'per_unit', 'min' => 13, 'max' => null, 'step' => 18, 'dep' => null, 'cost' => 750000, 'sell' => 750000, 'def' => 1],
        ['sort' => 14, 'name' => 'Guide Lokal Khusus Grup',                'name_en' => 'Dedicated Local Tour Guide',                       'cat' => 'wajib',    'calc' => 'per_group', 'min' => 1,  'max' => null, 'step' => 20,   'dep' => null,  'cost' => 250000, 'sell' => 250000, 'def' => 1],
        ['sort' => 15, 'name' => 'Sewa Sepeda Guide',                      'name_en' => 'Guide Bicycle Rental',                             'cat' => 'wajib',    'calc' => 'per_group', 'min' => 1,  'max' => null, 'step' => 20,   'dep' => null,  'cost' => 20000,  'sell' => 20000,  'def' => 1],
        ['sort' => 16, 'name' => 'Kapal Snorkeling (2–12 org)',            'name_en' => 'Private Snorkeling Boat (2–12 pax)',               'cat' => 'optional', 'calc' => 'per_group', 'min' => 1,  'max' => 12,   'dep' => null,  'cost' => 350000, 'sell' => 350000, 'def' => 1, 'ref' => 'boat_small'],
        ['sort' => 17, 'name' => 'Kapal Snorkeling Besar (13–20 org)',     'name_en' => 'Private Snorkeling Boat (13–20 pax)',              'cat' => 'optional', 'calc' => 'per_group', 'min' => 13, 'max' => null, 'dep' => null,  'cost' => 450000, 'sell' => 450000, 'def' => 1, 'ref' => 'boat_large'],
        ['sort' => 18, 'name' => 'Kamera Bawah Laut (Underwater)',         'name_en' => 'Underwater Documentation (Underwater Camera)',       'cat' => 'wajib',    'calc' => 'per_group', 'min' => 1,  'max' => 12,   'step' => 20,   'dep' => 'boat_small', 'cost' => 150000, 'sell' => 150000, 'def' => 1],
        ['sort' => 19, 'name' => 'Kamera Bawah Laut (Grup 13+ org)',       'name_en' => 'Underwater Documentation (13+ pax)',               'cat' => 'wajib',    'calc' => 'per_group', 'min' => 13, 'max' => null, 'step' => 20,   'dep' => 'boat_large', 'cost' => 150000, 'sell' => 150000, 'def' => 1],
    ];

    $insIt = $db->prepare('INSERT INTO tour_package_items
        (package_id, company_id, sort_order, name, name_en, category, calc_type, min_pax, max_pax, pax_step, depends_on_item_id, partner_id, cost_price, sell_price, default_selected, variant_options)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?)');
    $boatSmallId = 0;
    $boatLargeId = 0;
    $depUpdates  = [];
    foreach ($rawItems as $ri) {
        $stepVal = isset($ri['step']) ? (int) $ri['step'] : null;
        $varJson = !empty($ri['variants']) ? json_encode($ri['variants'], JSON_UNESCAPED_UNICODE) : null;
        $insIt->bind_param(
            'iiissssiiiiddis',
            $pkgId,
            $companyId,
            $ri['sort'],
            $ri['name'],
            $ri['name_en'],
            $ri['cat'],
            $ri['calc'],
            $ri['min'],
            $ri['max'],
            $stepVal,
            $partnerId,
            $ri['cost'],
            $ri['sell'],
            $ri['def'],
            $varJson
        );
        $insIt->execute();
        $newItemId = (int) $db->insert_id;
        if (($ri['ref'] ?? '') === 'boat_small') {
            $boatSmallId = $newItemId;
        } elseif (($ri['ref'] ?? '') === 'boat_large') {
            $boatLargeId = $newItemId;
        }
        if ($ri['dep'] !== null) {
            $depUpdates[] = ['id' => $newItemId, 'dep' => $ri['dep']];
        }
    }
    $insIt->close();

    foreach ($depUpdates as $du) {
        $targetDep = $du['dep'] === 'boat_large' ? $boatLargeId : $boatSmallId;
        if ($targetDep > 0) {
            $db->query("UPDATE tour_package_items SET depends_on_item_id = {$targetDep} WHERE id = " . (int) $du['id']);
        }
    }

    $tiers = [
        [2,  995000, 1990000],
        [4,  650000, 2600000],
        [6,  530000, 3180000],
        [8,  470000, 3760000],
        [10, 430000, 4300000],
        [12, 400000, 4800000],
    ];
    $insTier = $db->prepare('INSERT INTO tour_package_tiers (package_id, company_id, pax_count, price_per_pax, total_price) VALUES (?, ?, ?, ?, ?)');
    foreach ($tiers as $tr) {
        $insTier->bind_param('iiidd', $pkgId, $companyId, $tr[0], $tr[1], $tr[2]);
        $insTier->execute();
    }
    $insTier->close();

    return $pkgId;
}

/** Hitung statistik kuota jadwal Open Trip (menghindari booking berstatus cancelled). */
function tour_schedule_quota_stats(int $scheduleId, ?int $excludeBookingId = null): array
{
    tour_ensure_schema();
    $db = db();
    $stS = $db->prepare('SELECT id, quota_max, min_pax_go, status FROM tour_schedules WHERE id = ? LIMIT 1');
    $stS->bind_param('i', $scheduleId);
    $stS->execute();
    $sch = $stS->get_result()->fetch_assoc();
    $stS->close();
    if (!$sch) {
        return ['quota_max' => 0, 'booked_pax' => 0, 'remaining_pax' => 0, 'booking_count' => 0];
    }

    $exSql = $excludeBookingId && $excludeBookingId > 0 ? (' AND b.id <> ' . (int) $excludeBookingId) : '';
    $stB = $db->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(b.pax_count), 0) AS booked_pax
        FROM tour_bookings b
        WHERE b.schedule_id = ? {$exSql}
          AND COALESCE((SELECT h.to_status FROM booking_status_history h
                         WHERE h.booking_type = 'tour' AND h.booking_id = b.id
                         ORDER BY h.id DESC LIMIT 1), 'draft') <> 'cancelled'");
    $stB->bind_param('i', $scheduleId);
    $stB->execute();
    $agg = $stB->get_result()->fetch_assoc() ?: ['cnt' => 0, 'booked_pax' => 0];
    $stB->close();

    $quotaMax  = max(1, (int) $sch['quota_max']);
    $bookedPax = max(0, (int) ($agg['booked_pax'] ?? 0));
    return [
        'quota_max'     => $quotaMax,
        'booked_pax'    => $bookedPax,
        'remaining_pax' => max(0, $quotaMax - $bookedPax),
        'booking_count' => (int) ($agg['cnt'] ?? 0),
    ];
}

/** Sinkronkan status open/full jadwal Open Trip secara otomatis sesuai sisa kuota. */
function tour_schedule_refresh_full_status(int $scheduleId): void
{
    $db = db();
    $st = $db->prepare('SELECT status FROM tour_schedules WHERE id = ? LIMIT 1');
    $st->bind_param('i', $scheduleId);
    $st->execute();
    $curStatus = (string) ($st->get_result()->fetch_column() ?: '');
    $st->close();
    if (!in_array($curStatus, ['open', 'full'], true)) {
        return;
    }
    $stats     = tour_schedule_quota_stats($scheduleId);
    $nextState = ($stats['remaining_pax'] <= 0) ? 'full' : 'open';
    if ($nextState !== $curStatus) {
        $up = $db->prepare('UPDATE tour_schedules SET status = ?, modified_date = NOW() WHERE id = ?');
        $up->bind_param('si', $nextState, $scheduleId);
        $up->execute();
        $up->close();
    }
}

/**
 * Pastikan paket Open Trip berdurasi 2 hari 1 malam memiliki jadwal batch tiap hari Sabtu
 * (Sabtu–Minggu) ke depan dengan kuota default 50 pax tanpa menimpa jadwal yang sudah ada.
 */
function tour_ensure_saturday_open_trips(?int $companyId = null, int $weeksAhead = 12, int $quotaMax = 50): int
{
    static $ran = [];
    $weeksAhead = max(1, min(52, $weeksAhead));
    $quotaMax   = max(1, $quotaMax);
    $memoKey    = (int) ($companyId ?? 0) . ':' . $weeksAhead . ':' . $quotaMax;
    if (isset($ran[$memoKey])) {
        return 0;
    }
    $ran[$memoKey] = true;

    $db = db();
    $where  = ["tp.is_active = 1", "tp.trip_mode IN ('open_trip', 'both')", "tp.duration_days = 2", "tp.duration_nights = 1"];
    $types  = '';
    $params = [];
    if ($companyId !== null && $companyId > 0) {
        $where[]  = 'tp.company_id = ?';
        $types   .= 'i';
        $params[] = $companyId;
    }

    $sql = "SELECT tp.id, tp.company_id, tp.code, tp.meeting_point
            FROM tour_packages tp
            JOIN companies c ON c.id = tp.company_id AND c.is_active = 1
            WHERE " . implode(' AND ', $where);
    $st = $db->prepare($sql);
    if ($types !== '') {
        $st->bind_param($types, ...$params);
    }
    $st->execute();
    $packages = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    if (!$packages) {
        return 0;
    }

    $todayStr   = date('Y-m-d');
    $firstSatTs = (date('N') === '6') ? strtotime($todayStr) : strtotime('next Saturday');
    $saturdays  = [];
    for ($i = 0; $i < $weeksAhead; $i++) {
        $satTs = strtotime("+{$i} week", $firstSatTs);
        $saturdays[] = [
            'start' => date('Y-m-d', $satTs),
            'end'   => date('Y-m-d', strtotime('+1 day', $satTs)),
            'ymd'   => date('Ymd', $satTs),
        ];
    }

    $guideCache = [];
    $codeCache  = [];
    $created    = 0;

    $stExist = $db->prepare('SELECT start_date FROM tour_schedules WHERE package_id = ? AND start_date >= ?');
    $stIns   = $db->prepare(
        "INSERT INTO tour_schedules
            (company_id, package_id, code, start_date, end_date, departure_time, meeting_point,
             quota_max, min_pax_go, price_per_pax_override, guide_employee_id, guide_name, guide_phone,
             status, created_user)
         VALUES (?, ?, ?, ?, ?, '06:30:00', ?, ?, 1, NULL, ?, ?, ?, 'open', 'system-auto')"
    );

    foreach ($packages as $pkg) {
        $pkgId  = (int) $pkg['id'];
        $pkgCid = (int) $pkg['company_id'];
        $meet   = (string) ($pkg['meeting_point'] ?? '');

        if (!array_key_exists($pkgCid, $guideCache)) {
            $stGd = $db->prepare("SELECT id, name, phone_number FROM employees WHERE company_id = ? AND code = 'MTR-GD-01' LIMIT 1");
            $stGd->bind_param('i', $pkgCid);
            $stGd->execute();
            $guideCache[$pkgCid] = $stGd->get_result()->fetch_assoc() ?: null;
            $stGd->close();
        }
        $gd       = $guideCache[$pkgCid];
        $gdId     = $gd ? (int) $gd['id'] : null;
        $gdName   = $gd ? (string) ($gd['name'] ?? '') : '';
        $gdPhone  = $gd ? (string) ($gd['phone_number'] ?? '') : '';

        if (!isset($codeCache[$pkgCid])) {
            $stC = $db->prepare('SELECT code FROM tour_schedules WHERE company_id = ?');
            $stC->bind_param('i', $pkgCid);
            $stC->execute();
            $codeSet = [];
            foreach ($stC->get_result()->fetch_all(MYSQLI_ASSOC) as $cr) {
                $codeSet[strtoupper((string) $cr['code'])] = true;
            }
            $stC->close();
            $codeCache[$pkgCid] = $codeSet;
        }

        $stExist->bind_param('is', $pkgId, $todayStr);
        $stExist->execute();
        $existingDates = [];
        foreach ($stExist->get_result()->fetch_all(MYSQLI_ASSOC) as $er) {
            $existingDates[(string) $er['start_date']] = true;
        }

        $short = preg_replace('/[^A-Z0-9]+/', '', str_ireplace(['-2H1M', '-OT', '-OPEN', '-TRIP', 'OPEN_TRIP', '-PRV'], '', strtoupper((string) $pkg['code'])));
        $short = substr($short ?: 'TRIP', 0, 12);

        foreach ($saturdays as $sat) {
            if (isset($existingDates[$sat['start']])) {
                continue;
            }
            $baseCode = "OT-{$short}-{$sat['ymd']}";
            $code     = $baseCode;
            $sfx      = 2;
            while (isset($codeCache[$pkgCid][strtoupper($code)])) {
                $code = substr($baseCode, 0, 42) . '-' . $sfx;
                $sfx++;
            }
            $codeCache[$pkgCid][strtoupper($code)] = true;

            $stIns->bind_param(
                'iissssiiss',
                $pkgCid,
                $pkgId,
                $code,
                $sat['start'],
                $sat['end'],
                $meet,
                $quotaMax,
                $gdId,
                $gdName,
                $gdPhone
            );
            $stIns->execute();
            $created++;
        }
    }

    $stExist->close();
    $stIns->close();
    return $created;
}

/**
 * Buat Pemesanan Wisata + Snapshot Item + Manifest Peserta + History + 1 Invoice + DP Opsional (1 transaksi).
 *
 * @param array{
 *   company_id:int, branch_id:?int, package_id:int, schedule_id:?int,
 *   passenger_id:int, date:string, end_date?:?string, time?:?string, pax_count:int,
 *   meeting_point?:string, pickup_address?:string, vehicle_id:?int, driver_id:?int,
 *   guide_name?:string, guide_phone?:string, discount_amount?:float,
 *   total_price_override?:?float, note?:string, initial_status?:string
 * } $data
 * @param array{included_item_ids?:?array, custom_qty?:array} $itemSelection
 * @param array<int, array{passenger_id?:?int, name:string, phone?:string, id_number?:string, note?:string, is_leader?:int}> $participants
 * @param array{amount:float, payment_method_id:?int, pay_type?:string, pay_method?:string, note?:string}|null $initialPayment
 * @return array{id:int, document_number:string, invoice_id:int, total_price:float, total_cost_hpp:float}
 */
function tour_booking_create(array $data, array $itemSelection, array $participants = [], ?array $initialPayment = null, ?string $user = null): array
{
    tour_ensure_schema();
    $db        = db();
    $companyId = (int) ($data['company_id'] ?? 0);
    $packageId = (int) ($data['package_id'] ?? 0);
    $scheduleId = !empty($data['schedule_id']) ? (int) $data['schedule_id'] : null;
    $paxCount  = max(1, (int) ($data['pax_count'] ?? 1));
    $passengerId = (int) ($data['passenger_id'] ?? 0);
    $branchId  = !empty($data['branch_id']) ? (int) $data['branch_id'] : null;
    $date      = trim((string) ($data['date'] ?? date('Y-m-d')));

    if ($companyId <= 0 || $packageId <= 0 || $passengerId <= 0) {
        throw new InvalidArgumentException('Perusahaan, Paket Wisata, dan Pemesan wajib dipilih.');
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        throw new InvalidArgumentException('Tanggal keberangkatan tidak valid.');
    }

    finance_assert_unlocked($companyId, $date, 'Pemesanan paket wisata baru');

    $loaded = tour_package_load($packageId, $companyId);
    if (!$loaded) {
        throw new RuntimeException('Paket wisata tidak ditemukan.');
    }
    $pkg = $loaded['package'];

    $schedPriceOverride = null;
    $endDate = trim((string) ($data['end_date'] ?? ''));
    $time    = trim((string) ($data['time'] ?? ''));
    $meetPt  = trim((string) ($data['meeting_point'] ?? ''));
    $vehId   = !empty($data['vehicle_id']) ? (int) $data['vehicle_id'] : null;
    $drvId   = !empty($data['driver_id']) ? (int) $data['driver_id'] : null;
    $guideNm = trim((string) ($data['guide_name'] ?? ''));
    $guidePh = trim((string) ($data['guide_phone'] ?? ''));

    if ($scheduleId !== null) {
        $stS = $db->prepare('SELECT ts.*, ge.name AS emp_guide_name, ge.phone_number AS emp_guide_phone
            FROM tour_schedules ts
            LEFT JOIN employees ge ON ge.id = ts.guide_employee_id
            WHERE ts.id = ? AND ts.company_id = ? LIMIT 1');
        $stS->bind_param('ii', $scheduleId, $companyId);
        $stS->execute();
        $sch = $stS->get_result()->fetch_assoc();
        $stS->close();
        if (!$sch || (int) $sch['package_id'] !== $packageId) {
            throw new RuntimeException('Jadwal Open Trip tidak valid untuk paket ini.');
        }
        if (in_array((string) $sch['status'], ['cancelled', 'done'], true)) {
            throw new RuntimeException('Jadwal Open Trip sudah ditutup / dibatalkan.');
        }
        $qStats = tour_schedule_quota_stats($scheduleId);
        if ($paxCount > $qStats['remaining_pax']) {
            throw new RuntimeException("Sisa kuota Open Trip ({$sch['code']}) tinggal {$qStats['remaining_pax']} pax.");
        }
        $date    = (string) $sch['start_date'];
        $endDate = (string) $sch['end_date'];
        if ($time === '' && !empty($sch['departure_time'])) {
            $time = (string) $sch['departure_time'];
        }
        if ($meetPt === '' && !empty($sch['meeting_point'])) {
            $meetPt = (string) $sch['meeting_point'];
        }
        if ($vehId === null && !empty($sch['vehicle_id'])) {
            $vehId = (int) $sch['vehicle_id'];
        }
        if ($drvId === null && !empty($sch['driver_id'])) {
            $drvId = (int) $sch['driver_id'];
        }
        $effGuideName  = trim((string) ($sch['emp_guide_name'] ?? '')) ?: trim((string) ($sch['guide_name'] ?? ''));
        $effGuidePhone = trim((string) ($sch['emp_guide_phone'] ?? '')) ?: trim((string) ($sch['guide_phone'] ?? ''));
        if ($guideNm === '' && $effGuideName !== '') {
            $guideNm = $effGuideName;
        }
        if ($guidePh === '' && $effGuidePhone !== '') {
            $guidePh = $effGuidePhone;
        }
        if ($sch['price_per_pax_override'] !== null && (float) $sch['price_per_pax_override'] > 0) {
            $schedPriceOverride = (float) $sch['price_per_pax_override'];
        }
    }

    if ($endDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
        $durDays = max(1, (int) ($pkg['duration_days'] ?? 1));
        $endDate = date('Y-m-d', strtotime($date . ' +' . ($durDays - 1) . ' days'));
    }
    if ($meetPt === '') {
        $meetPt = (string) ($pkg['meeting_point'] ?? '');
    }
    if ($time === '') {
        $time = '07:00:00';
    } elseif (strlen($time) === 5) {
        $time .= ':00';
    }

    $quote = tour_calculate_quote($pkg, $loaded['items'], $loaded['tiers'], $paxCount, [
        'included_item_ids'       => $itemSelection['included_item_ids'] ?? null,
        'custom_qty'              => $itemSelection['custom_qty'] ?? [],
        'custom_variant'          => $itemSelection['custom_variant'] ?? [],
        'discount'                => (float) ($data['discount_amount'] ?? 0),
        'schedule_price_override' => $schedPriceOverride,
    ]);

    $pricingSource = (string) $quote['pricing_source'];
    $baseSell      = (float) $quote['base_sell_total'];
    $addonTotal    = (float) $quote['addon_total'];
    $discount      = (float) $quote['discount_amount'];
    $totalPrice    = (float) $quote['total_price'];
    $totalHpp      = (float) $quote['total_cost_hpp'];
    if (isset($data['total_price_override']) && $data['total_price_override'] !== null && (float) $data['total_price_override'] > 0) {
        $totalPrice    = round((float) $data['total_price_override'], 2);
        $pricingSource = 'manual_override';
    }
    $estProfit = round($totalPrice - $totalHpp, 2);
    $doc       = booking_unique_doc('tour', $companyId, $date);
    $tripMode  = (string) ($pkg['trip_mode'] ?? 'private');
    $pickup    = trim((string) ($data['pickup_address'] ?? ''));
    $note      = trim((string) ($data['note'] ?? ''));
    $initStat  = (string) ($data['initial_status'] ?? '');
    if (!in_array($initStat, ['draft', 'scheduled'], true)) {
        $initStat = ($scheduleId !== null || $guideNm !== '' || ($vehId !== null && $drvId !== null)) ? 'scheduled' : 'draft';
    }

    $db->begin_transaction();
    try {
        $st = $db->prepare('INSERT INTO tour_bookings
            (company_id, branch_id, document_number, package_id, schedule_id, trip_mode, passenger_id,
             date, end_date, time, pax_count, meeting_point, pickup_address, vehicle_id, driver_id,
             guide_name, guide_phone, pricing_source, base_sell_total, addon_total, discount_amount,
             total_price, total_cost_hpp, estimated_profit, total_payment, note, created_user)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?)');
        $st->bind_param(
            'iisiisssssissiisssddddddss',
            $companyId,
            $branchId,
            $doc,
            $packageId,
            $scheduleId,
            $tripMode,
            $passengerId,
            $date,
            $endDate,
            $time,
            $paxCount,
            $meetPt,
            $pickup,
            $vehId,
            $drvId,
            $guideNm,
            $guidePh,
            $pricingSource,
            $baseSell,
            $addonTotal,
            $discount,
            $totalPrice,
            $totalHpp,
            $estProfit,
            $note,
            $user
        );
        $st->execute();
        $bookingId = (int) $db->insert_id;
        $st->close();

        _tour_booking_write_children($db, $bookingId, $companyId, $quote['items_resolved'], $participants, $passengerId);

        booking_insert_history('tour', $bookingId, $companyId, null, $initStat, 'Pemesanan paket wisata dibuat', $user);
        booking_passengers_set('tour', $bookingId, $companyId, [$passengerId], $passengerId, $user);

        if ($vehId !== null && $drvId !== null) {
            $stTa = $db->prepare('INSERT INTO trip_assignments (company_id, booking_type, booking_id, employee_id, vehicle_id, started_at, created_user)
                VALUES (?, \'tour\', ?, ?, ?, NOW(), ?)');
            $stTa->bind_param('iiiis', $companyId, $bookingId, $drvId, $vehId, $user);
            $stTa->execute();
            $stTa->close();
        }

        // 1 Invoice per group booking
        $invoiceId = invoice_issue($companyId, 'tour', $bookingId, $branchId, $doc, $totalPrice, $user);

        $db->commit();
    } catch (Throwable $ex) {
        $db->rollback();
        throw $ex;
    }

    try {
        require_once __DIR__ . '/wa_followup_service.php';
        wa_followup_on_booking_active($companyId, 'tour', $bookingId, (float) $totalPrice);
    } catch (Throwable $e) {
        error_log('[wa_followup] tour_booking_create hook: ' . $e->getMessage());
    }

    if ($initialPayment !== null && (float) ($initialPayment['amount'] ?? 0) > 0) {
        $dpAmt   = round((float) $initialPayment['amount'], 2);
        $pmId    = !empty($initialPayment['payment_method_id']) ? (int) $initialPayment['payment_method_id'] : null;
        $pType   = trim((string) ($initialPayment['pay_type'] ?? 'Down Payment (DP)'));
        $pMethod = trim((string) ($initialPayment['pay_method'] ?? 'Transfer'));
        $pNote   = trim((string) ($initialPayment['note'] ?? ''));
        $fullNote = trim($pType . ' | ' . $pMethod . ($pNote !== '' ? ' - ' . $pNote : ''));
        invoice_add_payment($invoiceId, $companyId, $dpAmt, $pmId, $fullNote, $user, false, null, true);
    }

    if ($scheduleId !== null) {
        tour_schedule_refresh_full_status($scheduleId);
    }

    return [
        'id'              => $bookingId,
        'document_number' => $doc,
        'invoice_id'      => $invoiceId,
        'total_price'     => $totalPrice,
        'total_cost_hpp'  => $totalHpp,
    ];
}

/** Tulis ulang snapshot item biaya dan manifest peserta untuk satu booking wisata. */
function _tour_booking_write_children(mysqli $db, int $bookingId, int $companyId, array $itemsResolved, array $participants, int $passengerId): void
{
    $insBi = $db->prepare('INSERT INTO tour_booking_items
        (booking_id, company_id, package_item_id, partner_id, name, variant_label, category, calc_type, qty, unit_cost, unit_sell, subtotal_cost, subtotal_sell, is_included)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($itemsResolved as $ri) {
        if (empty($ri['is_included'])) {
            continue;
        }
        $pkgItId = (int) $ri['package_item_id'];
        $prtId   = !empty($ri['partner_id']) ? (int) $ri['partner_id'] : null;
        $varLbl  = isset($ri['selected_variant']) && trim((string) $ri['selected_variant']) !== ''
            ? trim((string) $ri['selected_variant'])
            : null;
        $qty     = (int) $ri['qty'];
        $incFlag = 1;
        $insBi->bind_param(
            'iiiissssiddddi',
            $bookingId,
            $companyId,
            $pkgItId,
            $prtId,
            $ri['name'],
            $varLbl,
            $ri['category'],
            $ri['calc_type'],
            $qty,
            $ri['unit_cost'],
            $ri['unit_sell'],
            $ri['subtotal_cost'],
            $ri['subtotal_sell'],
            $incFlag
        );
        $insBi->execute();
    }
    $insBi->close();

    if (!$participants) {
        $stPx = $db->prepare('SELECT name, phone_number FROM passengers WHERE id = ? LIMIT 1');
        $stPx->bind_param('i', $passengerId);
        $stPx->execute();
        $pxRow = $stPx->get_result()->fetch_assoc() ?: ['name' => 'Koordinator Grup', 'phone_number' => ''];
        $stPx->close();
        $participants[] = [
            'passenger_id' => $passengerId,
            'name'         => (string) $pxRow['name'],
            'phone'        => (string) ($pxRow['phone_number'] ?? ''),
            'id_number'    => '',
            'note'         => 'Ketua Rombongan',
            'is_leader'    => 1,
        ];
    }
    $insBp = $db->prepare('INSERT INTO tour_booking_participants
        (booking_id, company_id, passenger_id, name, age, gender, phone, id_number, note, is_leader)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($participants as $idx => $pt) {
        $pName = trim((string) ($pt['name'] ?? ''));
        if ($pName === '') {
            continue;
        }
        $pPid    = !empty($pt['passenger_id']) ? (int) $pt['passenger_id'] : null;
        $rawAge  = $pt['age'] ?? null;
        $pAge    = ($rawAge !== null && $rawAge !== '' && is_numeric($rawAge)) ? max(0, min(120, (int) $rawAge)) : null;
        $rawGnd  = strtoupper(trim((string) ($pt['gender'] ?? '')));
        $pGender = in_array($rawGnd, ['L', 'P'], true) ? $rawGnd : null;
        $pPh     = trim((string) ($pt['phone'] ?? ''));
        $pIdNo   = trim((string) ($pt['id_number'] ?? ''));
        $pNote   = trim((string) ($pt['note'] ?? ''));
        $isLdr   = !empty($pt['is_leader']) || $idx === 0 ? 1 : 0;
        $insBp->bind_param('iiisissssi', $bookingId, $companyId, $pPid, $pName, $pAge, $pGender, $pPh, $pIdNo, $pNote, $isLdr);
        $insBp->execute();
    }
    $insBp->close();
}

/**
 * Perbarui pemesanan paket wisata beserta snapshot item, manifest, kuota jadwal, & sinkronisasi invoice.
 * Riwayat pembayaran (DP/pelunasan) tetap dipertahankan; status invoice disesuaikan otomatis.
 *
 * @return array{id:int, document_number:string, total_price:float, total_cost_hpp:float, estimated_profit:float}
 */
function tour_booking_update(int $bookingId, int $companyId, array $data, array $itemSelection = [], array $participants = [], string $user = 'system'): array
{
    tour_ensure_schema();
    $db = db();
    $existing = tour_booking_find($bookingId, $companyId);
    if (!$existing) {
        throw new RuntimeException('Pemesanan wisata tidak ditemukan.');
    }

    $packageId   = (int) ($data['package_id'] ?? 0);
    $scheduleId  = !empty($data['schedule_id']) ? (int) $data['schedule_id'] : null;
    $paxCount    = max(1, (int) ($data['pax_count'] ?? 1));
    $passengerId = (int) ($data['passenger_id'] ?? 0);
    $branchId    = !empty($data['branch_id']) ? (int) $data['branch_id'] : null;
    $date        = trim((string) ($data['date'] ?? date('Y-m-d')));

    if ($companyId <= 0 || $packageId <= 0 || $passengerId <= 0) {
        throw new InvalidArgumentException('Perusahaan, Paket Wisata, dan Pemesan wajib dipilih.');
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        throw new InvalidArgumentException('Tanggal keberangkatan tidak valid.');
    }

    finance_assert_unlocked($companyId, (string) ($existing['date'] ?? ''), 'Perubahan pemesanan wisata');
    finance_assert_unlocked($companyId, $date, 'Tanggal pemesanan wisata');

    $loaded = tour_package_load($packageId, $companyId);
    if (!$loaded) {
        throw new RuntimeException('Paket wisata tidak ditemukan.');
    }
    $pkg = $loaded['package'];

    $schedPriceOverride = null;
    $endDate = trim((string) ($data['end_date'] ?? ''));
    $time    = trim((string) ($data['time'] ?? ''));
    $meetPt  = trim((string) ($data['meeting_point'] ?? ''));
    $guideNm = trim((string) ($data['guide_name'] ?? ''));
    $guidePh = trim((string) ($data['guide_phone'] ?? ''));
    $oldScheduleId = !empty($existing['schedule_id']) ? (int) $existing['schedule_id'] : null;

    if ($scheduleId !== null) {
        $stS = $db->prepare('SELECT * FROM tour_schedules WHERE id = ? AND company_id = ? LIMIT 1');
        $stS->bind_param('ii', $scheduleId, $companyId);
        $stS->execute();
        $sch = $stS->get_result()->fetch_assoc();
        $stS->close();
        if (!$sch || (int) $sch['package_id'] !== $packageId) {
            throw new RuntimeException('Jadwal Open Trip tidak valid untuk paket ini.');
        }
        if ($scheduleId !== $oldScheduleId && in_array((string) $sch['status'], ['cancelled', 'done'], true)) {
            throw new RuntimeException('Jadwal Open Trip sudah ditutup / dibatalkan.');
        }
        $qStats = tour_schedule_quota_stats($scheduleId, $bookingId);
        if ($paxCount > $qStats['remaining_pax']) {
            throw new RuntimeException("Sisa kuota Open Trip ({$sch['code']}) tinggal {$qStats['remaining_pax']} pax.");
        }
        if ($date === '') {
            $date = (string) $sch['start_date'];
        }
        if ($endDate === '') {
            $endDate = (string) $sch['end_date'];
        }
        if ($time === '' && !empty($sch['departure_time'])) {
            $time = (string) $sch['departure_time'];
        }
        if ($meetPt === '' && !empty($sch['meeting_point'])) {
            $meetPt = (string) $sch['meeting_point'];
        }
        if ($guideNm === '' && !empty($sch['guide_name'])) {
            $guideNm = (string) $sch['guide_name'];
        }
        if ($guidePh === '' && !empty($sch['guide_phone'])) {
            $guidePh = (string) $sch['guide_phone'];
        }
        if ($sch['price_per_pax_override'] !== null && (float) $sch['price_per_pax_override'] > 0) {
            $schedPriceOverride = (float) $sch['price_per_pax_override'];
        }
    }

    if ($endDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
        $durDays = max(1, (int) ($pkg['duration_days'] ?? 1));
        $endDate = date('Y-m-d', strtotime($date . ' +' . ($durDays - 1) . ' days'));
    }
    if ($meetPt === '') {
        $meetPt = (string) ($pkg['meeting_point'] ?? '');
    }
    if ($time === '') {
        $time = '07:00:00';
    } elseif (strlen($time) === 5) {
        $time .= ':00';
    }

    $quote = tour_calculate_quote($pkg, $loaded['items'], $loaded['tiers'], $paxCount, [
        'included_item_ids'       => $itemSelection['included_item_ids'] ?? null,
        'custom_qty'              => $itemSelection['custom_qty'] ?? [],
        'custom_variant'          => $itemSelection['custom_variant'] ?? [],
        'discount'                => (float) ($data['discount_amount'] ?? 0),
        'schedule_price_override' => $schedPriceOverride,
    ]);

    $pricingSource = (string) $quote['pricing_source'];
    $baseSell      = (float) $quote['base_sell_total'];
    $addonTotal    = (float) $quote['addon_total'];
    $discount      = (float) $quote['discount_amount'];
    $totalPrice    = (float) $quote['total_price'];
    $totalHpp      = (float) $quote['total_cost_hpp'];
    if (isset($data['total_price_override']) && $data['total_price_override'] !== null && (float) $data['total_price_override'] > 0) {
        $totalPrice    = round((float) $data['total_price_override'], 2);
        $pricingSource = 'manual_override';
    }
    $estProfit = round($totalPrice - $totalHpp, 2);
    $tripMode  = (string) ($pkg['trip_mode'] ?? 'private');
    $note      = trim((string) ($data['note'] ?? ''));

    $db->begin_transaction();
    try {
        $st = $db->prepare('UPDATE tour_bookings
            SET branch_id=?, package_id=?, schedule_id=?, trip_mode=?, passenger_id=?,
                date=?, end_date=?, time=?, pax_count=?, meeting_point=?, guide_name=?, guide_phone=?,
                pricing_source=?, base_sell_total=?, addon_total=?, discount_amount=?,
                total_price=?, total_cost_hpp=?, estimated_profit=?, note=?,
                modified_user=?, modified_date=NOW()
            WHERE id=? AND company_id=?');
        $st->bind_param(
            'iiisisssissssddddddssii',
            $branchId,
            $packageId,
            $scheduleId,
            $tripMode,
            $passengerId,
            $date,
            $endDate,
            $time,
            $paxCount,
            $meetPt,
            $guideNm,
            $guidePh,
            $pricingSource,
            $baseSell,
            $addonTotal,
            $discount,
            $totalPrice,
            $totalHpp,
            $estProfit,
            $note,
            $user,
            $bookingId,
            $companyId
        );
        $st->execute();
        $st->close();

        $delBi = $db->prepare('DELETE FROM tour_booking_items WHERE booking_id = ? AND company_id = ?');
        $delBi->bind_param('ii', $bookingId, $companyId);
        $delBi->execute();
        $delBi->close();

        $delBp = $db->prepare('DELETE FROM tour_booking_participants WHERE booking_id = ? AND company_id = ?');
        $delBp->bind_param('ii', $bookingId, $companyId);
        $delBp->execute();
        $delBp->close();

        _tour_booking_write_children($db, $bookingId, $companyId, $quote['items_resolved'], $participants, $passengerId);
        booking_passengers_set('tour', $bookingId, $companyId, [$passengerId], $passengerId, $user);

        $stInv = $db->prepare("SELECT id, status, tax_percent FROM invoices WHERE booking_type = 'tour' AND booking_id = ? AND company_id = ? LIMIT 1");
        $stInv->bind_param('ii', $bookingId, $companyId);
        $stInv->execute();
        $invRow = $stInv->get_result()->fetch_assoc();
        $stInv->close();
        if ($invRow) {
            $invId  = (int) $invRow['id'];
            $taxPct = (float) ($invRow['tax_percent'] ?? 0);
            $taxAmt = round($totalPrice * $taxPct / 100, 2);
            $newTot = round($totalPrice + $taxAmt, 2);
            $nextInvStat = (string) ($invRow['status'] ?? 'issued');
            if ($nextInvStat !== 'void') {
                $paidTotal   = invoice_paid_total($invId);
                $nextInvStat = ($paidTotal + 0.001 >= $newTot && $newTot > 0) ? 'paid' : 'issued';
            }
            $upInv = $db->prepare('UPDATE invoices SET branch_id=?, subtotal=?, tax_amount=?, total=?, status=?, modified_user=?, modified_date=NOW() WHERE id=?');
            $upInv->bind_param('idddssi', $branchId, $totalPrice, $taxAmt, $newTot, $nextInvStat, $user, $invId);
            $upInv->execute();
            $upInv->close();
        }

        $db->commit();
    } catch (Throwable $ex) {
        $db->rollback();
        throw $ex;
    }

    if ($oldScheduleId !== null) {
        tour_schedule_refresh_full_status($oldScheduleId);
    }
    if ($scheduleId !== null && $scheduleId !== $oldScheduleId) {
        tour_schedule_refresh_full_status($scheduleId);
    }

    return [
        'id'               => $bookingId,
        'document_number'  => (string) $existing['document_number'],
        'total_price'      => $totalPrice,
        'total_cost_hpp'   => $totalHpp,
        'estimated_profit' => $estProfit,
    ];
}

/** Ambil detail lengkap pemesanan wisata + paket + invoice + item + peserta + settlement. */
function tour_booking_find(int $bookingId, int $companyId): ?array
{
    tour_ensure_schema();
    $db = db();
    $st = $db->prepare("SELECT tb.*,
            tp.code AS package_code, tp.name AS package_name, tp.name_en AS package_name_en,
            tp.destination, tp.duration_days, tp.duration_nights, tp.transport_mode, tp.itinerary, tp.terms,
            ts.code AS schedule_code, ts.quota_max,
            p.name AS passenger_name, p.phone_number AS passenger_phone, p.code AS passenger_code,
            v.vehicle_number, bv.name AS brand_name, mu.name AS model_name,
            e.name AS driver_name, e.phone_number AS driver_phone,
            br.name AS branch_name,
            c.code AS company_code, c.name AS company_name, c.website AS company_website,
            inv.id AS invoice_id, inv.invoice_no, inv.status AS invoice_status, inv.total AS invoice_total,
            COALESCE((SELECT bsh.to_status FROM booking_status_history bsh
                       WHERE bsh.booking_type = 'tour' AND bsh.booking_id = tb.id
                       ORDER BY bsh.id DESC LIMIT 1), 'draft') AS current_status
        FROM tour_bookings tb
        JOIN tour_packages tp ON tp.id = tb.package_id
        JOIN companies c ON c.id = tb.company_id
        JOIN passengers p ON p.id = tb.passenger_id
        LEFT JOIN tour_schedules ts ON ts.id = tb.schedule_id
        LEFT JOIN branches br ON br.id = tb.branch_id
        LEFT JOIN vehicles v ON v.id = tb.vehicle_id
        LEFT JOIN brand_vehicles bv ON bv.id = v.brand_id
        LEFT JOIN model_units mu ON mu.id = v.model_unit_id
        LEFT JOIN employees e ON e.id = tb.driver_id
        LEFT JOIN invoices inv ON inv.booking_type = 'tour' AND inv.booking_id = tb.id
        WHERE tb.id = ? AND tb.company_id = ? LIMIT 1");
    $st->bind_param('ii', $bookingId, $companyId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$row) {
        return null;
    }

    $stI = $db->prepare('SELECT tbi.*, tpr.name AS partner_name, tpr.phone AS partner_phone,
            tpr.bank_name, tpr.bank_account, tpr.bank_holder
        FROM tour_booking_items tbi
        LEFT JOIN tour_partners tpr ON tpr.id = tbi.partner_id
        WHERE tbi.booking_id = ? AND tbi.company_id = ?
        ORDER BY tbi.id ASC');
    $stI->bind_param('ii', $bookingId, $companyId);
    $stI->execute();
    $row['items'] = $stI->get_result()->fetch_all(MYSQLI_ASSOC);
    $stI->close();

    $stE = $db->prepare("SELECT * FROM tour_package_items WHERE package_id = ? AND company_id = ? AND category = 'exclude' ORDER BY sort_order ASC, id ASC");
    $pkgIdInt = (int) $row['package_id'];
    $stE->bind_param('ii', $pkgIdInt, $companyId);
    $stE->execute();
    $row['excluded_items'] = $stE->get_result()->fetch_all(MYSQLI_ASSOC);
    $stE->close();

    $stP = $db->prepare('SELECT * FROM tour_booking_participants WHERE booking_id = ? AND company_id = ? ORDER BY is_leader DESC, id ASC');
    $stP->bind_param('ii', $bookingId, $companyId);
    $stP->execute();
    $row['participants'] = $stP->get_result()->fetch_all(MYSQLI_ASSOC);
    $stP->close();

    $stS = $db->prepare('SELECT tps.*, tpr.name AS partner_name
        FROM tour_partner_settlements tps
        JOIN tour_partners tpr ON tpr.id = tps.partner_id
        WHERE tps.booking_id = ? AND tps.company_id = ?
        ORDER BY tps.settlement_date DESC, tps.id DESC');
    $stS->bind_param('ii', $bookingId, $companyId);
    $stS->execute();
    $row['settlements'] = $stS->get_result()->fetch_all(MYSQLI_ASSOC);
    $stS->close();

    return $row;
}

/** Hapus pemesanan wisata beserta invoice, pembayaran Buku Kas, settlement & histori status. */
function tour_booking_delete(int $bookingId, int $companyId): string
{
    tour_ensure_schema();
    $db = db();
    $bk = tour_booking_find($bookingId, $companyId);
    if (!$bk) {
        throw new RuntimeException('Pemesanan wisata tidak ditemukan.');
    }
    finance_assert_unlocked($companyId, (string) $bk['date'], 'Hapus pemesanan wisata');
    $paidCommTxId = booking_paid_commission_tx_id('tour', $bookingId, $companyId);
    if ($paidCommTxId > 0) {
        throw new RuntimeException(
            'Pemesanan ini memiliki komisi Tour Guide yang sudah dibayar lewat Pengeluaran #' . $paidCommTxId
            . '. Hapus data Pengeluaran tersebut terlebih dahulu sebelum menghapus pemesanan.'
        );
    }

    $db->begin_transaction();
    try {
        finance_unsync_booking('tour', $bookingId, $companyId);

        // Hapus settlement terkait booking + cash_transactions pengeluarannya
        $stS = $db->prepare('SELECT id, cash_tx_id FROM tour_partner_settlements WHERE booking_id = ? AND company_id = ?');
        $stS->bind_param('ii', $bookingId, $companyId);
        $stS->execute();
        $setRows = $stS->get_result()->fetch_all(MYSQLI_ASSOC);
        $stS->close();
        foreach ($setRows as $sr) {
            if (!empty($sr['cash_tx_id'])) {
                $txId = (int) $sr['cash_tx_id'];
                $db->query("DELETE FROM cash_transactions WHERE id = {$txId} AND company_id = {$companyId} AND source_type = 'tour_settlement'");
            }
        }
        $db->query("DELETE FROM tour_partner_settlements WHERE booking_id = {$bookingId} AND company_id = {$companyId}");

        $db->query("DELETE FROM booking_cost_lines WHERE booking_type = 'tour' AND booking_id = {$bookingId} AND company_id = {$companyId}");
        $db->query("DELETE FROM booking_passengers WHERE booking_type = 'tour' AND booking_id = {$bookingId}");
        $db->query("DELETE FROM trip_assignments WHERE booking_type = 'tour' AND booking_id = {$bookingId} AND company_id = {$companyId}");
        $db->query("DELETE FROM booking_status_history WHERE booking_type = 'tour' AND booking_id = {$bookingId} AND company_id = {$companyId}");
        $db->query("DELETE FROM invoices WHERE booking_type = 'tour' AND booking_id = {$bookingId} AND company_id = {$companyId}");

        $del = $db->prepare('DELETE FROM tour_bookings WHERE id = ? AND company_id = ?');
        $del->bind_param('ii', $bookingId, $companyId);
        $del->execute();
        $del->close();

        $db->commit();
    } catch (Throwable $ex) {
        $db->rollback();
        throw $ex;
    }

    if (!empty($bk['schedule_id'])) {
        tour_schedule_refresh_full_status((int) $bk['schedule_id']);
    }
    return (string) $bk['document_number'];
}

/**
 * Catat pembayaran Settlement HPP ke Mitra/Vendor Wisata
 * dan otomatis buat transaksi Pengeluaran di Buku Kas (`cash_transactions`).
 *
 * @param array{partner_id:int, booking_id?:?int, schedule_id?:?int, branch_id?:?int, settlement_date:string, amount:float, payment_method?:string, reference_no?:string, note?:string} $data
 */
function tour_settlement_create(int $companyId, array $data, ?string $user = null): array
{
    tour_ensure_schema();
    $db        = db();
    $partnerId = (int) ($data['partner_id'] ?? 0);
    $bookingId = !empty($data['booking_id']) ? (int) $data['booking_id'] : null;
    $schedId   = !empty($data['schedule_id']) ? (int) $data['schedule_id'] : null;
    $branchId  = !empty($data['branch_id']) ? (int) $data['branch_id'] : null;
    $sDate     = trim((string) ($data['settlement_date'] ?? date('Y-m-d')));
    $amount    = round((float) ($data['amount'] ?? 0), 2);
    $method    = trim((string) ($data['payment_method'] ?? 'Transfer Bank')) ?: 'Transfer Bank';
    $refNo     = trim((string) ($data['reference_no'] ?? ''));
    $note      = trim((string) ($data['note'] ?? ''));

    if ($partnerId <= 0 || $amount <= 0) {
        throw new InvalidArgumentException('Mitra dan nominal pembayaran HPP wajib diisi (> Rp 0).');
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $sDate)) {
        throw new InvalidArgumentException('Tanggal settlement tidak valid.');
    }
    finance_assert_unlocked($companyId, $sDate, 'Settlement HPP mitra wisata');

    $stP = $db->prepare('SELECT name FROM tour_partners WHERE id = ? AND company_id = ? LIMIT 1');
    $stP->bind_param('ii', $partnerId, $companyId);
    $stP->execute();
    $partnerName = (string) ($stP->get_result()->fetch_column() ?: '');
    $stP->close();
    if ($partnerName === '') {
        throw new RuntimeException('Mitra wisata tidak ditemukan.');
    }

    $docSuffix = '';
    if ($bookingId !== null) {
        $stB = $db->prepare('SELECT document_number, branch_id FROM tour_bookings WHERE id = ? AND company_id = ? LIMIT 1');
        $stB->bind_param('ii', $bookingId, $companyId);
        $stB->execute();
        $bkRow = $stB->get_result()->fetch_assoc();
        $stB->close();
        if ($bkRow) {
            $docSuffix = ' (' . $bkRow['document_number'] . ')';
            if ($branchId === null && !empty($bkRow['branch_id'])) {
                $branchId = (int) $bkRow['branch_id'];
            }
        }
    }

    $db->begin_transaction();
    try {
        $insS = $db->prepare('INSERT INTO tour_partner_settlements
            (company_id, branch_id, partner_id, booking_id, schedule_id, settlement_date, amount, payment_method, reference_no, note, created_user)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $insS->bind_param('iiiiisdssss', $companyId, $branchId, $partnerId, $bookingId, $schedId, $sDate, $amount, $method, $refNo, $note, $user);
        $insS->execute();
        $settlementId = (int) $db->insert_id;
        $insS->close();

        $catName = 'Biaya HPP & Mitra Wisata';
        $txDesc  = mb_substr(
            'Settlement HPP Mitra: ' . $partnerName . $docSuffix
            . ($method !== '' ? ' · ' . $method : '')
            . ($refNo !== '' ? ' [Ref: ' . $refNo . ']' : '')
            . ($note !== '' ? ' — ' . $note : ''),
            0,
            1000
        );
        $insTx = $db->prepare("INSERT INTO cash_transactions
            (company_id, date, direction, amount, category, description, source_type, source_id, created_user)
            VALUES (?, ?, 'out', ?, ?, ?, 'tour_settlement', ?, ?)");
        $insTx->bind_param('isdssis', $companyId, $sDate, $amount, $catName, $txDesc, $settlementId, $user);
        $insTx->execute();
        $cashTxId = (int) $db->insert_id;
        $insTx->close();

        $up = $db->prepare('UPDATE tour_partner_settlements SET cash_tx_id = ? WHERE id = ?');
        $up->bind_param('ii', $cashTxId, $settlementId);
        $up->execute();
        $up->close();

        $db->commit();
    } catch (Throwable $ex) {
        $db->rollback();
        throw $ex;
    }

    return ['id' => $settlementId, 'cash_tx_id' => $cashTxId];
}

/** Hapus settlement mitra beserta entri Buku Kas Pengeluaran terkait. */
function tour_settlement_delete(int $settlementId, int $companyId): void
{
    tour_ensure_schema();
    $db = db();
    $st = $db->prepare('SELECT id, settlement_date, cash_tx_id FROM tour_partner_settlements WHERE id = ? AND company_id = ? LIMIT 1');
    $st->bind_param('ii', $settlementId, $companyId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$row) {
        return;
    }
    finance_assert_unlocked($companyId, (string) $row['settlement_date'], 'Hapus settlement HPP mitra');

    $db->begin_transaction();
    try {
        if (!empty($row['cash_tx_id'])) {
            $txId = (int) $row['cash_tx_id'];
            $db->query("DELETE FROM cash_transactions WHERE id = {$txId} AND company_id = {$companyId} AND source_type = 'tour_settlement'");
        }
        $db->query("DELETE FROM tour_partner_settlements WHERE id = {$settlementId} AND company_id = {$companyId}");
        $db->commit();
    } catch (Throwable $ex) {
        $db->rollback();
        throw $ex;
    }
}

/** Ringkasan kewajiban HPP per mitra (Total HPP Trip vs Sudah Dibayar vs Sisa Hutang Mitra). */
function tour_partner_balances(int $companyId): array
{
    tour_ensure_schema();
    $st = db()->prepare("SELECT tp.id, tp.code, tp.name, tp.partner_type, tp.contact_person, tp.phone,
            tp.bank_name, tp.bank_account, tp.bank_holder, tp.is_active,
            COALESCE((
                SELECT SUM(tbi.subtotal_cost)
                FROM tour_booking_items tbi
                JOIN tour_bookings tb ON tb.id = tbi.booking_id
                WHERE tbi.company_id = tp.company_id
                  AND tbi.partner_id = tp.id
                  AND tbi.is_included = 1
                  AND COALESCE((SELECT h.to_status FROM booking_status_history h
                                 WHERE h.booking_type = 'tour' AND h.booking_id = tb.id
                                 ORDER BY h.id DESC LIMIT 1), 'draft') <> 'cancelled'
            ), 0) AS total_hpp_due,
            COALESCE((
                SELECT SUM(tps.amount)
                FROM tour_partner_settlements tps
                WHERE tps.company_id = tp.company_id AND tps.partner_id = tp.id
            ), 0) AS total_settled
        FROM tour_partners tp
        WHERE tp.company_id = ?
        ORDER BY tp.is_active DESC, tp.name ASC");
    $st->bind_param('i', $companyId);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    foreach ($rows as &$r) {
        $due     = round((float) $r['total_hpp_due'], 2);
        $settled = round((float) $r['total_settled'], 2);
        $r['total_hpp_due'] = $due;
        $r['total_settled'] = $settled;
        $r['balance_due']   = round($due - $settled, 2);
    }
    unset($r);
    return $rows;
}

/** Laporan Profitabilitas Paket Wisata & Batch Open Trip (`$companyId <= 0` = semua perusahaan). */
function tour_profit_report(int $companyId, string $from, string $to, string $tripModeFilter = ''): array
{
    tour_ensure_schema();
    $db = db();
    $modeSql = in_array($tripModeFilter, ['private', 'open_trip'], true) ? " AND tb.trip_mode = '" . $db->real_escape_string($tripModeFilter) . "'" : '';

    $bindCid = $companyId > 0;
    $tbCidSql = $bindCid ? 'tb.company_id = ?' : 'tb.company_id > 0';
    $stCidSql = $bindCid ? 'company_id = ?' : 'company_id > 0';
    $tsCidSql = $bindCid ? 'ts.company_id = ?' : 'ts.company_id > 0';
    $types    = $bindCid ? 'iss' : 'ss';
    $params   = $bindCid ? [$companyId, $from, $to] : [$from, $to];

    $stKpi = $db->prepare("SELECT
            COUNT(*) AS booking_count,
            COALESCE(SUM(tb.pax_count), 0) AS total_pax,
            COALESCE(SUM(tb.total_price), 0) AS revenue,
            COALESCE(SUM(tb.total_payment), 0) AS collected,
            COALESCE(SUM(tb.total_cost_hpp), 0) AS total_hpp,
            COALESCE(SUM(tb.estimated_profit), 0) AS gross_profit
        FROM tour_bookings tb
        WHERE {$tbCidSql} AND tb.date BETWEEN ? AND ? {$modeSql}
          AND COALESCE((SELECT h.to_status FROM booking_status_history h
                         WHERE h.booking_type = 'tour' AND h.booking_id = tb.id
                         ORDER BY h.id DESC LIMIT 1), 'draft') <> 'cancelled'");
    $stKpi->bind_param($types, ...$params);
    $stKpi->execute();
    $kpi = $stKpi->get_result()->fetch_assoc() ?: [];
    $stKpi->close();

    $rev  = (float) ($kpi['revenue'] ?? 0);
    $col  = (float) ($kpi['collected'] ?? 0);
    $hpp  = (float) ($kpi['total_hpp'] ?? 0);
    $prof = (float) ($kpi['gross_profit'] ?? 0);

    $stSett = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM tour_partner_settlements WHERE {$stCidSql} AND settlement_date BETWEEN ? AND ?");
    $stSett->bind_param($types, ...$params);
    $stSett->execute();
    $settledPeriod = (float) ($stSett->get_result()->fetch_column() ?: 0);
    $stSett->close();

    $stPkg = $db->prepare("SELECT tp.id, tp.code, tp.name, tp.trip_mode, tp.destination,
            COUNT(tb.id) AS bookings,
            COALESCE(SUM(tb.pax_count), 0) AS pax,
            COALESCE(SUM(tb.total_price), 0) AS revenue,
            COALESCE(SUM(tb.total_payment), 0) AS collected,
            COALESCE(SUM(tb.total_cost_hpp), 0) AS total_hpp,
            COALESCE(SUM(tb.estimated_profit), 0) AS profit
        FROM tour_bookings tb
        JOIN tour_packages tp ON tp.id = tb.package_id
        WHERE {$tbCidSql} AND tb.date BETWEEN ? AND ? {$modeSql}
          AND COALESCE((SELECT h.to_status FROM booking_status_history h
                         WHERE h.booking_type = 'tour' AND h.booking_id = tb.id
                         ORDER BY h.id DESC LIMIT 1), 'draft') <> 'cancelled'
        GROUP BY tp.id, tp.code, tp.name, tp.trip_mode, tp.destination
        ORDER BY revenue DESC");
    $stPkg->bind_param($types, ...$params);
    $stPkg->execute();
    $byPackage = $stPkg->get_result()->fetch_all(MYSQLI_ASSOC);
    $stPkg->close();

    $stSch = $db->prepare("SELECT ts.id, ts.code, ts.start_date, ts.end_date, ts.quota_max, ts.status,
            tp.name AS package_name,
            COUNT(tb.id) AS bookings,
            COALESCE(SUM(tb.pax_count), 0) AS booked_pax,
            COALESCE(SUM(tb.total_price), 0) AS revenue,
            COALESCE(SUM(tb.total_cost_hpp), 0) AS total_hpp,
            COALESCE(SUM(tb.estimated_profit), 0) AS profit
        FROM tour_schedules ts
        JOIN tour_packages tp ON tp.id = ts.package_id
        LEFT JOIN tour_bookings tb ON tb.schedule_id = ts.id
          AND COALESCE((SELECT h.to_status FROM booking_status_history h
                         WHERE h.booking_type = 'tour' AND h.booking_id = tb.id
                         ORDER BY h.id DESC LIMIT 1), 'draft') <> 'cancelled'
        WHERE {$tsCidSql} AND ts.start_date BETWEEN ? AND ?
        GROUP BY ts.id, ts.code, ts.start_date, ts.end_date, ts.quota_max, ts.status, tp.name
        ORDER BY ts.start_date DESC");
    $stSch->bind_param($types, ...$params);
    $stSch->execute();
    $bySchedule = $stSch->get_result()->fetch_all(MYSQLI_ASSOC);
    $stSch->close();

    $stBk = $db->prepare("SELECT tb.id, tb.company_id, tb.document_number, tb.date, tb.trip_mode,
            tb.pax_count, tb.total_price, tb.total_payment, tb.total_cost_hpp, tb.estimated_profit,
            tp.name AS package_name, COALESCE(p.name, '-') AS passenger_name,
            COALESCE((SELECT h.to_status FROM booking_status_history h
                       WHERE h.booking_type = 'tour' AND h.booking_id = tb.id
                       ORDER BY h.id DESC LIMIT 1), 'draft') AS status
        FROM tour_bookings tb
        JOIN tour_packages tp ON tp.id = tb.package_id
        LEFT JOIN passengers p ON p.id = tb.passenger_id
        WHERE {$tbCidSql} AND tb.date BETWEEN ? AND ? {$modeSql}
          AND COALESCE((SELECT h.to_status FROM booking_status_history h
                         WHERE h.booking_type = 'tour' AND h.booking_id = tb.id
                         ORDER BY h.id DESC LIMIT 1), 'draft') <> 'cancelled'
        ORDER BY tb.date DESC, tb.id DESC");
    $stBk->bind_param($types, ...$params);
    $stBk->execute();
    $bookings = $stBk->get_result()->fetch_all(MYSQLI_ASSOC);
    $stBk->close();

    return [
        'summary' => [
            'booking_count'  => (int) ($kpi['booking_count'] ?? 0),
            'total_pax'      => (int) ($kpi['total_pax'] ?? 0),
            'revenue'        => $rev,
            'collected'      => $col,
            'receivable'     => max(0.0, $rev - $col),
            'total_hpp'      => $hpp,
            'gross_profit'   => $prof,
            'margin_pct'     => $rev > 0 ? round(($prof / $rev) * 100, 1) : 0.0,
            'settled_period' => $settledPeriod,
        ],
        'by_package'  => $byPackage,
        'by_schedule' => $bySchedule,
        'bookings'    => $bookings,
    ];
}
