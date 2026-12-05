<?php
/**
 * Layout: sidebar menu ala Arya Green IPL (fixed, scroll terpisah),
 * dikelompokkan per kategori ERP (Opsi A) dan difilter dengan can().
 * Bergantung pada $active yang diset halaman sebelum include header.
 */
$active = $active ?? '';

/** Menu/entri 'admin_only' hanya untuk Super Admin (digerakkan is_super_admin(), bukan perm). */
if (!function_exists('super_admin_menu')) {
    function super_admin_menu(array $item): bool
    {
        return empty($item['admin_only']) || is_super_admin();
    }
}

/** Cek izin menu: null = bebas, string = can($perm), array = salah satu (OR). */
if (!function_exists('sidebar_perm_ok')) {
    function sidebar_perm_ok($perm): bool
    {
        if ($perm === null) {
            return true;
        }
        if (is_array($perm)) {
            foreach ($perm as $p) {
                if (can((string) $p)) {
                    return true;
                }
            }
            return false;
        }
        return can((string) $perm);
    }
}

/** Cek apakah menu utama atau salah satu key grupnya sedang aktif. */
if (!function_exists('sidebar_is_active')) {
    function sidebar_is_active(array $item, string $active): bool
    {
        if (($item['key'] ?? '') === $active) {
            return true;
        }
        if (!empty($item['keys']) && in_array($active, $item['keys'], true)) {
            return true;
        }
        return false;
    }
}

$menu = [
    // ── UTAMA ───────────────────────────────────────────────────────────────
    ['key' => 'dashboard', 'section' => 'Utama', 'label' => 'Dashboard', 'icon' => 'speedometer2', 'href' => 'pages/dashboard/index.php', 'perm' => null],

    // ── OPERASIONAL & ARMADA ────────────────────────────────────────────────
    ['key' => 'dispatch', 'section' => 'Operasional & Armada', 'label' => 'Kalender Operasional', 'icon' => 'calendar2-check', 'href' => 'pages/dispatch/calendar.php', 'perm' => 'dispatch.view'],
    ['key' => 'wa', 'keys' => ['wa', 'wa_inbox', 'wa_followups', 'wa_sessions', 'wa_sla'], 'section' => 'Operasional & Armada', 'label' => 'WhatsApp Omnichannel', 'icon' => 'whatsapp', 'perm' => 'wa.view', 'sub' => [
        ['key' => 'wa_inbox',     'label' => 'Inbox WhatsApp',       'href' => 'pages/wa/inbox.php',     'perms' => 'wa.view'],
        ['key' => 'wa_followups', 'label' => 'Antrean Follow-Up',    'href' => 'pages/wa/followups.php', 'perms' => 'wa.view'],
        ['key' => 'wa_sessions',  'label' => 'Perangkat & Akses WA', 'href' => 'pages/wa/sessions.php',  'perms' => 'wa.manage'],
        ['key' => 'wa_sla',       'label' => 'Laporan SLA CS',       'href' => 'pages/wa/sla.php',       'perms' => 'wa.view'],
    ]],
    ['key' => 'content_studio', 'section' => 'Operasional & Armada', 'label' => 'Studio Konten', 'icon' => 'palette2', 'href' => 'pages/marketing/content_studio.php', 'perm' => null],
    ['key' => 'travel', 'section' => 'Operasional & Armada', 'label' => 'Travel', 'icon' => 'bus-front', 'perm' => 'travel.view', 'sub' => [
        ['label' => 'Pemesanan Tiket Perjalanan', 'href' => 'pages/travel/bookings/index.php',  'perms' => 'travel.view'],
    ]],
    ['key' => 'rental', 'section' => 'Operasional & Armada', 'label' => 'Rental', 'icon' => 'car-front', 'perm' => 'rental.view', 'sub' => [
        ['label' => 'Pemesanan Sewa Kendaraan', 'href' => 'pages/rental/bookings/index.php',    'perms' => 'rental.view'],
    ]],
    ['key' => 'tour', 'keys' => ['tour', 'tour_bookings', 'tour_packages', 'tour_schedules'], 'section' => 'Operasional & Armada', 'label' => 'Paket Wisata', 'icon' => 'compass', 'perm' => 'tour.view', 'sub' => [
        ['key' => 'tour_bookings',  'label' => 'Pemesanan Wisata',     'href' => 'pages/tour/bookings/index.php',  'perms' => 'tour.view'],
        ['key' => 'tour_packages',  'label' => 'Katalog Paket Wisata', 'href' => 'pages/tour/packages/index.php',  'perms' => 'tour.view'],
        ['key' => 'tour_schedules', 'label' => 'Jadwal Open Trip',     'href' => 'pages/tour/schedules/index.php', 'perms' => 'tour.view'],
    ]],
    ['key' => 'transport', 'keys' => ['transport', 'passengers', 'categories', 'rutes', 'regulations'], 'section' => 'Operasional & Armada', 'label' => 'Transportasi', 'icon' => 'signpost-split', 'perm' => ['travel.view', 'rental.view', 'vehicles.view'], 'sub' => [
        ['key' => 'passengers',  'label' => 'Penumpang',        'href' => 'pages/transport/passengers/index.php',  'perms' => ['travel.view', 'rental.view']],
        ['key' => 'categories',  'label' => 'Kategori Layanan', 'href' => 'pages/transport/categories/index.php',  'perms' => ['travel.view', 'rental.view', 'vehicles.view']],
        ['key' => 'rutes',       'label' => 'Rute & Tarif',     'href' => 'pages/travel/rutes/index.php',          'perms' => ['travel.view', 'rental.view']],
        ['key' => 'regulations', 'label' => 'Peraturan Komisi', 'href' => 'pages/transport/regulations/index.php', 'perms' => ['travel.view', 'rental.view']],
    ]],
    ['key' => 'vehicles',   'section' => 'Operasional & Armada', 'label' => 'Kendaraan',    'icon' => 'truck', 'perm' => 'vehicles.view', 'sub' => [
        ['label' => 'Daftar Kendaraan',   'href' => 'pages/vehicles/index.php',            'perms' => 'vehicles.view'],
        ['label' => 'Merek Kendaraan',    'href' => 'pages/vehicles/brands/index.php',     'perms' => 'vehicles.view'],
        ['label' => 'Model Unit',         'href' => 'pages/vehicles/models/index.php',     'perms' => 'vehicles.view'],
    ]],

    // ── KEUANGAN & AKUNTANSI ────────────────────────────────────────────────
    ['key' => 'finance', 'keys' => ['finance', 'incomes', 'expenses'], 'section' => 'Keuangan & Akuntansi', 'label' => 'Keuangan', 'icon' => 'cash-coin', 'perm' => null, 'sub' => [
        ['label' => 'Buku Kas',          'href' => 'pages/finance/cash/index.php',            'perms' => 'finance.view'],
        ['key' => 'incomes',     'label' => 'Pemasukan',          'href' => 'pages/finance/incomes/index.php',     'perms' => 'finance.view'],
        ['key' => 'expenses',    'label' => 'Pengeluaran',        'href' => 'pages/finance/expenses/index.php',    'perms' => 'finance.view'],
        ['label' => 'Kategori Kas',      'href' => 'pages/finance/cash_categories/index.php', 'perms' => 'finance.view'],
        ['label' => 'Metode Pembayaran', 'href' => 'pages/finance/payment_methods/index.php', 'perms' => 'finance.view'],
    ]],

    // ── SDM ─────────────────────────────────────────────────────────────────
    ['key' => 'employees',          'section' => 'SDM', 'label' => 'Karyawan',           'icon' => 'person-vcard', 'href' => 'pages/employees/index.php',              'perm' => 'employees.view'],
    ['key' => 'salary_adjustments', 'section' => 'SDM', 'label' => 'Upah & Gaji Harian', 'icon' => 'wallet2',      'href' => 'pages/hr/salary_adjustments/index.php', 'perm' => ['employees.view', 'finance.view', 'hr.view']],
    ['key' => 'hr', 'section' => 'SDM', 'label' => 'Master HR', 'icon' => 'briefcase', 'perm' => 'hr.view', 'sub' => [
        ['label' => 'Jabatan',             'href' => 'pages/hr/job_titles/index.php',              'perms' => 'hr.view'],
        ['label' => 'Posisi',              'href' => 'pages/hr/job_positions/index.php',           'perms' => 'hr.view'],
        ['label' => 'Struktur Organisasi', 'href' => 'pages/hr/organization_structures/index.php', 'perms' => 'hr.view'],
        ['label' => 'Komponen Gaji',       'href' => 'pages/hr/payroll_components/index.php',      'perms' => 'hr.view'],
    ]],

    // ── LAPORAN ─────────────────────────────────────────────────────────────
    ['key' => 'reports', 'keys' => ['reports', 'tour_profit'], 'section' => 'Laporan', 'label' => 'Laporan', 'icon' => 'file-earmark-bar-graph', 'perm' => ['reports.view', 'finance.view', 'tour.view'], 'sub' => [
        ['label' => 'Laporan Booking',     'href' => 'pages/reports/bookings.php',      'perms' => 'reports.view'],
        ['label' => 'Laporan Keuangan',    'href' => 'pages/reports/finance.php',       'perms' => 'finance.view'],
        ['label' => 'Laporan Pemasukan',   'href' => 'pages/reports/daily_income.php',  'perms' => 'finance.view'],
        ['label' => 'Laporan Pengeluaran', 'href' => 'pages/reports/daily_expense.php', 'perms' => 'finance.view'],
        ['label' => 'Laporan Operasional', 'href' => 'pages/reports/operations.php',    'perms' => 'reports.view'],
        ['label' => 'Laporan Driver',        'href' => 'pages/reports/dispatch.php',     'perms' => 'reports.view'],
        ['key' => 'tour_profit', 'label' => 'Laporan Profit Wisata', 'href' => 'pages/tour/reports/profit.php', 'perms' => 'tour.view'],
    ]],

    // ── MASTER DATA & ORGANISASI ────────────────────────────────────────────
    ['key' => 'organization', 'keys' => ['groups', 'companies', 'branches'], 'section' => 'Master Data & Organisasi', 'label' => 'Organisasi', 'icon' => 'building', 'perm' => null, 'sub' => [
        ['key' => 'groups',    'label' => 'Grup Perusahaan', 'href' => 'pages/groups/index.php',    'perms' => 'groups.view'],
        ['key' => 'companies', 'label' => 'Perusahaan',      'href' => 'pages/companies/index.php', 'perms' => 'companies.view'],
        ['key' => 'branches',  'label' => 'Cabang',          'href' => 'pages/branches/index.php',  'perms' => 'branches.view'],
    ]],
    ['key' => 'masters', 'section' => 'Master Data & Organisasi', 'label' => 'Referensi Umum', 'icon' => 'list-ul', 'perm' => 'masters.view', 'sub' => [
        ['label' => 'Bank',            'href' => 'pages/masters/banks/index.php',         'perms' => 'masters.view'],
        ['label' => 'Negara',          'href' => 'pages/masters/countries/index.php',     'perms' => 'masters.view'],
        ['label' => 'Provinsi',        'href' => 'pages/masters/provinces/index.php',     'perms' => 'masters.view'],
        ['label' => 'Kota/Kab.',       'href' => 'pages/masters/cities/index.php',        'perms' => 'masters.view'],
        ['label' => 'Kecamatan',       'href' => 'pages/masters/districts/index.php',     'perms' => 'masters.view'],
        ['label' => 'Desa',            'href' => 'pages/masters/villages/index.php',      'perms' => 'masters.view'],
        ['label' => 'Satuan',          'href' => 'pages/masters/unit_measures/index.php', 'perms' => 'masters.view'],
    ]],

    // ── ADMINISTRASI SISTEM ─────────────────────────────────────────────────
    ['key' => 'access', 'keys' => ['users', 'roles', 'audit'], 'section' => 'Administrasi Sistem', 'label' => 'Pengguna & Akses', 'icon' => 'shield-lock', 'perm' => null, 'sub' => [
        ['key' => 'users', 'label' => 'Pengguna',         'href' => 'pages/users/index.php', 'perms' => 'users.view'],
        ['key' => 'roles', 'label' => 'Role & Hak Akses', 'href' => 'pages/roles/index.php', 'perms' => 'roles.manage'],
        ['key' => 'audit', 'label' => 'Audit Trail',      'href' => 'pages/audit/index.php', 'perms' => 'audit.view'],
    ]],
    // Grup "Sistem": khusus Super Admin (id="menu-system" dipertahankan untuk kompatibilitas).
    ['key' => 'system', 'section' => 'Administrasi Sistem', 'label' => 'Sistem', 'icon' => 'gear', 'perm' => null, 'admin_only' => true, 'sub' => [
        ['label' => 'Backup & Restore', 'href' => 'pages/settings/backup.php', 'perms' => null, 'admin_only' => true],
    ]],
];

$req_path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
$sidebarCompanyName = trim((string) ($activeName ?? ''));
if ($sidebarCompanyName === '') {
    $sidebarCompanyName = APP_NAME;
}
$sidebarLogoUrl = trim((string) ($activeLogo ?? '')) !== '' ? resolve_asset_url((string) $activeLogo) : '';
$sbUserName = trim((string) ($user['name'] ?? ($user['full_name'] ?? 'User')));
$sbParts    = preg_split('/\s+/', $sbUserName) ?: ['U'];
$sbInitials = strtoupper(substr($sbParts[0], 0, 1) . (isset($sbParts[1]) ? substr($sbParts[1], 0, 1) : ''));
if ($sbInitials === '') {
    $sbInitials = 'U';
}
?>
<nav id="sidebar" class="sidebar d-flex flex-column flex-shrink-0 p-0">
  <a href="<?= e(APP_URL) ?>/pages/dashboard/index.php"
     class="d-flex align-items-center justify-content-center gap-2 px-3 py-3 text-white text-decoration-none sidebar-brand"
     title="<?= e($sidebarCompanyName) ?>">
    <?php if ($sidebarLogoUrl !== ''): ?>
      <img class="sidebar-brand-logo" src="<?= e($sidebarLogoUrl) ?>" alt="" onerror="this.style.display='none'">
    <?php else: ?>
      <img class="sidebar-brand-logo sidebar-brand-logo--vsudo" src="<?= e(APP_URL) ?>/assets/brand/logo-vsudo-white.png" alt="<?= e(APP_NAME) ?>" onerror="this.style.display='none'">
    <?php endif; ?>
    <span class="sidebar-company-name text-center"><?= e($sidebarCompanyName) ?></span>
  </a>

  <div class="nav-scroll">
    <ul class="nav nav-pills flex-column px-2 py-2">
      <?php
      $last_section = null;
      foreach ($menu as $m):
          if (!super_admin_menu($m)) continue;
          if (!sidebar_perm_ok($m['perm'] ?? null)) continue;

          $visible_sub = [];
          if (!empty($m['sub'])) {
              $visible_sub = array_filter($m['sub'], fn($s) =>
                  super_admin_menu($s) && sidebar_perm_ok($s['perms'] ?? null));
              if (!$visible_sub) continue;
          }

          $sec = $m['section'] ?? '';
          if ($sec !== '' && $sec !== 'Utama' && $sec !== $last_section):
              $last_section = $sec;
      ?>
          <li class="sidebar-section"><?= e($sec) ?></li>
      <?php endif; ?>

      <?php if (!empty($m['sub'])):
          $is_open = sidebar_is_active($m, $active);
      ?>
          <li class="nav-item">
            <a class="nav-link text-white d-flex align-items-center<?= $is_open ? ' has-active' : '' ?>"
               data-bs-toggle="collapse" href="#menu-<?= e($m['key']) ?>" role="button"
               aria-expanded="<?= $is_open ? 'true' : 'false' ?>"
               aria-controls="menu-<?= e($m['key']) ?>">
              <span class="sidebar-icon"><i class="bi bi-<?= e($m['icon']) ?>" aria-hidden="true"></i></span>
              <span class="sidebar-label"><?= e($m['label']) ?></span>
              <i class="bi bi-chevron-down ms-auto small"></i>
            </a>
            <div class="collapse<?= $is_open ? ' show' : '' ?>" id="menu-<?= e($m['key']) ?>">
              <ul class="nav flex-column sidebar-tree">
                <?php foreach ($visible_sub as $s):
                    $s_href_clean = explode('?', $s['href'])[0];
                    $s_dir = dirname($s_href_clean);
                    $is_index_entry = basename($s_href_clean) === 'index.php';
                    $req_base = basename($req_path);
                    $req_dir  = str_replace('\\', '/', dirname($req_path));
                    $sub_active = (!empty($s['key']) && $s['key'] === $active)
                        || ($req_path !== '' && (
                            str_ends_with($req_path, '/' . $s_href_clean)
                            || ($is_index_entry && $s_dir !== '.' && str_ends_with($req_dir, '/' . $s_dir) && in_array($req_base, ['index.php', 'form.php', 'detail.php', 'view.php'], true))
                        ));
                ?>
                  <li class="nav-item">
                    <a href="<?= e(APP_URL . '/' . $s['href']) ?>"
                       class="nav-link text-white sidebar-sub<?= $sub_active ? ' active' : '' ?>"><?= e($s['label']) ?></a>
                  </li>
                <?php endforeach; ?>
              </ul>
            </div>
          </li>
      <?php else: ?>
          <li class="nav-item">
            <a href="<?= e(APP_URL . '/' . $m['href']) ?>"
               class="nav-link text-white d-flex align-items-center<?= sidebar_is_active($m, $active) ? ' active' : '' ?>">
              <span class="sidebar-icon"><i class="bi bi-<?= e($m['icon']) ?>" aria-hidden="true"></i></span>
              <span class="sidebar-label"><?= e($m['label']) ?></span>
            </a>
          </li>
      <?php endif; ?>
      <?php endforeach; ?>
    </ul>
  </div>

  <div class="sidebar-footer">
    <div class="sidebar-footer-card d-flex align-items-center gap-2">
      <a href="<?= e(APP_URL) ?>/pages/profile/index.php"
         class="d-flex align-items-center text-white text-decoration-none flex-grow-1 overflow-hidden sidebar-user-link"
         title="Buka Profil Saya">
        <div class="sidebar-user-avatar me-2 flex-shrink-0">
          <?= e($sbInitials) ?>
        </div>
        <div class="text-white lh-1 flex-grow-1 overflow-hidden">
          <div class="fw-semibold text-truncate" style="font-size:.82rem"><?= e($sbUserName) ?></div>
          <small class="sidebar-user-role text-truncate d-block mt-1"><?= e($_SESSION['role_name'] ?? '') ?></small>
        </div>
      </a>
      <button type="button" class="dark-toggle sidebar-theme-toggle text-white flex-shrink-0" aria-label="Ganti tema" title="Ganti tema">
        <i class="bi bi-moon-stars"></i>
      </button>
      <a href="<?= e(APP_URL) ?>/pages/auth/logout.php"
         class="btn btn-sm sidebar-theme-toggle sidebar-logout-btn text-white flex-shrink-0"
         aria-label="Keluar"
         title="Keluar"
         onclick="return confirm('Yakin ingin keluar?')">
        <i class="bi bi-box-arrow-right"></i>
      </a>
    </div>
  </div>
</nav>
