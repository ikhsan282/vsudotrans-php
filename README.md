# VSudoTrans

Platform manajemen transportasi: **satu aplikasi untuk banyak Agen Travel & PO Bus** (multi-tenant).
Mencakup travel door-to-door, sewa kendaraan (rental), paket wisata (Private & Open Trip), transportasi & komisi, kalender operasional & penugasan driver, WhatsApp Omnichannel multi-perangkat, keuangan & QRIS dinamis, WhatsApp Bot API, hingga manajemen SDM Internal & Mitra.
PHP Native + MySQLi + Bootstrap 5. Konversi dari VSudoTrans.API (ASP.NET Core).

- PHP 8.x Native, tanpa framework
- MySQLi prepared statements di semua query
- Bootstrap 5 (CDN), vanilla JavaScript + Tom Select v2.3.1 (remote search & bounded queries)
- Multi-tenant: semua data operasional di-scope `company_id` (isolasi data antar agen)
- Ekspor laporan: CSV, Excel (XLSX), PDF — semuanya tanpa Composer

## Instalasi

### 1. Import Database

```bash
mysql -u root -p < database/schema.sql
```

> Schema dasar di `database/schema.sql` (**60 tabel**; modul Paket Wisata & WhatsApp Omnichannel turut memastikan skema tabel/kolom tambahannya secara otomatis saat diakses). Mendukung **4 role RBAC** (`Super Admin`, `Admin Perusahaan`, `CS / Admin Booking`, `Koordinator Operasional / Dispatch`) dan username hingga **100 karakter** termasuk format email (`nama@perusahaan.com`).
>
> **Hak akses berbasis RBAC (`role_permissions`)**:
> - `Super Admin` *(Level 1)*: akses penuh lintas perusahaan (`groups.manage`, `roles.manage`, `Backup & Restore`).
> - `Admin Perusahaan` *(Level 2)*: akses penuh operasional, keuangan, SDM, armada, WhatsApp Omnichannel, dan laporan dalam perusahaannya.
> - `CS / Admin Booking` *(Level 3)*: WhatsApp Omnichannel (`wa.view`, `wa.reply`), input & kelola pemesanan Travel/Rental/Wisata, AI booking (`booking.ai_input`), lihat kalender & armada, serta kelola invoice/tagihan.
> - `Koordinator Operasional / Dispatch` *(Level 3)*: kelola Kalender Operasional (`dispatch.view`, `dispatch.manage` — termasuk *Quick Assign* & ubah status perjalanan), Surat Jalan, Armada (`vehicles.*`), serta Karyawan/Mitra (`employees.*`), plus akses lihat booking & laporan operasional — tanpa akses Kas/Keuangan maupun ubah harga tagihan.
>
> **Penting:** file ini sudah memuat `CREATE DATABASE IF NOT EXISTS \`vsudotrans\`` dan `USE \`vsudotrans\``. Jadi:
> - Tidak perlu membuat database dulu; cukup import.
> - Untuk mengganti nama database, edit baris `CREATE DATABASE`/`USE` di paling atas file **atau** ganti nama di cPanel sebelum import.
> - Import ulang akan **menghapus dan mengganti** seluruh tabel (fresh install, bukan migrasi).

### 2. Konfigurasi

File `.env` tidak ikut Git (berisi kredensial DB, Azure Blob, dan AI). Salin dari contoh:

```bash
cp .env.example .env
```

Lalu sesuaikan `.env` untuk database, Azure Blob Storage, dan AI Assistant (`config/config.php` otomatis membaca `.env` dan menyediakan fallback default XAMPP lokal):
```ini
DB_HOST="localhost"
DB_USER="root"
DB_PASS=""
DB_NAME="vsudotrans"

# Opsional: override base URL di hosting/reverse proxy
# VSUDO_APP_URL="https://erp.domainanda.com"

BLOB_STORAGE_CONNECTION_STRING="DefaultEndpointsProtocol=https;AccountName=vsudotransstorage;AccountKey=YOUR_KEY;EndpointSuffix=core.windows.net"
BLOB_STORAGE_CONTAINER="vsudotrans"

# AI Assistant & Isi Cepat (OpenAI-compatible + cadangan DeepSeek)
VSUDO_AI_BASE_URL="http://localhost:20128/v1"
VSUDO_AI_API_KEY=""
VSUDO_AI_MODEL="ikhsan-reason"
VSUDO_AI_CHAT_MODEL=""
# VSUDO_AI_FALLBACK_BASE_URL="https://api.deepseek.com/v1"
# VSUDO_AI_FALLBACK_API_KEY=""

# Opsional: WhatsApp Omnichannel Gateway (Node/Baileys di port 3005)
# WA_GATEWAY_URL="http://127.0.0.1:3005"
# WA_GATEWAY_WS_URL="wss://domainanda.com/wa-ws"
# WA_GATEWAY_SECRET="random_hex_64_karakter"
# WA_WEBHOOK_URL="http://127.0.0.1/api/wa/webhook.php"
```

Jika tidak memakai `.env`, nilai fallback juga dapat diatur lewat konstanta di [config/config.php](config/config.php) (`APP_URL` terdeteksi otomatis dari host HTTP).

### 3. Jalankan

```bash
php -S 127.0.0.1:8080 -t /path/ke/parent-folder   # docroot = folder induk proyek
```

Buka `http://localhost:8080/vsudotrans-php/pages/auth/login.php`.

### 4. Akun Login Awal & Production

- **Fresh install (`database/schema.sql`)**: menyediakan akun awal `superadmin`, `admin`, dan `staff` (password `P@ssw0rd`).
- **Setup operasional tiap PT**: mendukung username berformat email (`nama@domainperusahaan.com`, maks 100 karakter) dengan password acak unik per pengguna serta peran khusus (mis. `Admin Perusahaan`, `CS / Admin Booking`, `Koordinator Operasional / Dispatch`). **Wajib ganti password default sebelum production.**

### 5. cPanel / Hosting (Apache & LiteSpeed)

- Upload semua file ke `public_html/vsudotrans-php/` (**sertakan `.htaccess` root dan `uploads/.htaccess`** — lihat catatan keamanan di bawah)
- Import `database/schema.sql` via phpMyAdmin
- Salin `.env.example` menjadi `.env` lalu isi `DB_*`, `BLOB_STORAGE_*`, dan `VSUDO_AI_*` (tidak perlu mengubah `config/config.php` saat deploy ulang / `git pull`)
- Permission: folder `755`, file `644`
- **Azure Blob Storage**: Berkas unggahan (logo, stempel, QRIS, foto armada, STNK, KIR, foto karyawan, KTP, SIM, dan bukti bayar) tersimpan langsung di Azure Blob Storage private container dengan Service SAS Token URL. Pastikan kredensial Azure diisi di file `.env`.
- **Ekstensi PHP**: pastikan `mysqli`, `curl`, `dom`, `mbstring`, dan `zip` aktif (cPanel → *Select PHP Version* → *Extensions*). `curl` untuk Azure Storage REST API, AI Assistant, & integrasi QRIS/Midtrans/WA; `dom`+`mbstring` untuk PDF; bila tidak aktif, tombol ekspor otomatis beralih ke HTML siap-cetak (tidak error).

`.htaccess` memblokir akses web ke `config/`, `includes/`, `tests/`, `database/`, `backup/`, `docs/` dan file `.env`/`.sql`/`.md`, menonaktifkan gzip buffering pada endpoint SSE AI (`api/ai_assistant.php`), serta menambah security headers. Di dalam direktori unggahan, `uploads/.htaccess` turut menonaktifkan eksekusi skrip PHP/CGI. Tanpa file-file ini, skema DB dan source dapat terunduh.

## Status Modul

| Modul | Skema | Halaman PHP | Catatan |
|-------|-------|-------------|---------|
| Auth, RBAC, tenant scoping | ✅ | ✅ | CSRF + rate limit login |
| **Dashboard** | ✅ | ✅ | Query grafik & ringkasan hari/minggu ini dalam 1x `UNION ALL`, bar 5 status operasional, driver aktif + link booking, piutang jatuh tempo (`issued` + `partial`), tabel pemesanan aktif/terjadwal + kolom Sopir, peringatan dokumen STNK/KIR/Pajak/SIM H-30, ringkasan master aktif, & proteksi RBAC per seksi |
| Perusahaan, Grup, Cabang | ✅ | ✅ | Pengaturan WhatsApp per perusahaan (`pages/companies/detail.php?tab=hermes`), multi-cabang operasional, logo & stempel Azure SAS |
| **Karyawan** | ✅ | ✅ | Tipe kepegawaian **Internal vs Mitra** + filter & badge, berkas KTP/SIM & monitoring jatuh tempo SIM |
| **Pengguna, Role & Hak Akses** | ✅ | ✅ | Username mendukung format email (`VARCHAR(100)`), 4 role RBAC (`Koordinator Operasional / Dispatch`), batas level role (`H1`/`H2`/`M1`) |
| Audit Trail | ✅ | ✅ | Read-only |
| Referensi umum (bank, wilayah, satuan) | ✅ | ✅ | Wilayah berjenjang (`cities.short_name` singkatan kota 3–4 huruf) + remote Tom Select (`opts_*`) |
| Kendaraan (`brands`, `models`, unit) | ✅ | ✅ | Master merek & model dipisah ke halaman terdedikasi; kategori tetap `VEHICLE_CATEGORIES`, kepemilikan `Internal`/`Eksternal`, kapasitas penumpang, foto, STNK, KIR (Azure Blob) |
| Master HR (jabatan, posisi, struktur) | ✅ | ✅ | |
| **Travel** (rute & pemesanan tiket) | ✅ | ✅ | Rute bertarif bertingkat (Daftar Harga terurut tarif termurah) + radius kecamatan; pemesanan tiket + resi + badge penumpang tambahan (`+N`) + kolom **Sopir** |
| **Rental** (sewa kendaraan) | ✅ | ✅ | Booking rental multi-hari + badge penumpang tambahan (`+N`) + komisi kru/sopir + kolom **Sopir** + inline payment & QRIS dinamis |
| **Paket Wisata** (`pages/tour/*`) | ✅ | ✅ | Katalog paket, kalkulator HPP vs Jual + tier harga manual/simulasi, varian kapal (Traditional/Dishub/SpeedBoat), kelipatan unit/grup, Jadwal Open Trip, halaman ERP terpadu `detail.php`, Voucher Wisata PDF A4, & Laporan Profit Wisata |
| **WhatsApp Omnichannel** (`pages/wa/*`, `wa-gateway/`) | ✅ | ✅ | Multi-perangkat Baileys + WebSocket, Inbox CS real-time, sinkronisasi riwayat chat (`history_batch`) + paginasi kronologis, hapus pesan lokal / tarik pesan (*revoke*), panel CRM Travel/Rental/Wisata, & Laporan SLA CS |
| **Transportasi** (penumpang, kategori, rute & komisi) | ✅ | ✅ | Master bersama Penumpang, Kategori Layanan, Rute & Tarif, serta Peraturan Komisi untuk Travel & Rental |
| **Booking service** (5 status operasional) | ✅ | ✅ | Alur 5 status: `draft` → `scheduled` → `on_trip` → `done` / `cancelled`; reschedule, assign driver, cancel otomatis sinkron ke invoice |
| Tiket publik `tiket.php?no=...` | ✅ | ✅ | Tanpa login, logo & stempel dari Azure SAS; blok `Detail Pemesanan` seragam + Syarat & Ketentuan Travel |
| Metode Pembayaran & **Saluran QRIS/GoPay** | ✅ | ✅ | Master `payment_methods` kustom per perusahaan (tanpa memaksa baris global kembali bila sudah dikustomisasi) + gateway QRIS/Midtrans/GoPay Merchant (`payment_channels`) |
| **Invoice & Pembayaran** | ✅ | ✅ | Otomatis saat booking; status `issued` / `partial` / `paid` / `cancelled`; tolak overpay; cetak + **unduh PDF** |
| **Kalender Operasional & Driver** | ✅ | ✅ | Kalender (`pages/dispatch/calendar.php` Bulan/Minggu/Hari/Daftar): tampilkan **merk + model** armada & pencarian merk/model, event Travel/Rental/Wisata, *Quick Assign* & ubah status cepat (terbuka bagi `dispatch.manage`), *drag-reschedule*, & cetak Surat Jalan (`manifest.php`) |
| **WhatsApp Bot API** (`api/bot/*`) | ✅ | ✅ | Endpoint internal bot untuk booking, rute, metode pembayaran, QRIS dinamis, & ringkasan staf |
| **Laporan** (Booking, Keuangan, Operasional, Driver) | ✅ | ✅ | Rekap lintas dimensi + export CSV, XLSX, PDF, & Cetak |
| **Buku Kas** | ✅ | ✅ | Buku besar uang masuk/keluar (tanpa konsep akun kas/bank) + rekap harian di Laporan Keuangan; export CSV, XLSX, PDF, cetak |
| **Backup & Restore** | ✅ | ✅ | Dump/unduh `.sql` + restore dari file; khusus Super Admin |
| **Import CSV master data** | ✅ | ✅ | Template CSV, all-or-nothing, mode upsert |
| **vSudo AI Assistant** (`api/ai_assistant.php`) | ✅ | ✅ | Floating chat widget internal ERP (`Alt+K`) dengan streaming SSE, *page-aware context*, smart lookup (pelanggan, unit kosong per tanggal, tarif rute, kode booking/invoice/nopol), analitik perbandingan bulanan, tombol **Salin** & **Kirim via WhatsApp** (`wa.me`), 5 lapis pengaman anti-jailbreak + Audit Trail `ai.*`, serta isolasi RBAC/multi-perusahaan |

✅ selesai · ⏳ belum

## Menu & Fitur (Struktur Sidebar ERP)

Menu sidebar (`includes/sidebar.php`) dikelompokkan dalam 7 kategori dan difilter dengan `can()` serta flag `admin_only`:

| Kategori | Menu | Fitur |
|----------|------|-------|
| **1. UTAMA** | **Dashboard** | **Operasional:** booking hari ini & minggu ini (1x query gabungan grafik + KPI), ringkasan **5 status operasional** (`Draft`, `Terjadwal`, `Sedang Jalan`, `Selesai`, `Dibatalkan`), **Driver Sedang Bertugas** (no. WA/kode + link detail booking + status + shortcut ke Kalender), **Piutang Jatuh Tempo** (`issued` & `partial`, link detail invoice, total/jumlah dihitung dari seluruh piutang bukan hanya 8 baris teratas), **Pemesanan Aktif & Terjadwal** lengkap dengan kolom **Sopir**, **Peringatan Dokumen & Legalitas H-30** (STNK, KIR, Pajak, SIM). **Grafik & Statistik:** booking & pendapatan 6 bulan terakhir (disembunyikan bagi role tanpa izin keuangan/laporan) serta ringkasan **Karyawan Aktif**, **Armada Aktif**, **Cabang**, dan **Perusahaan** |
| **2. OPERASIONAL & ARMADA** | **Kalender Operasional** | Agenda bulanan/mingguan/harian/daftar Travel, Rental & Wisata (`pages/dispatch/calendar.php`) lengkap dengan **merk + model** armada, pencarian merk/model, *Quick Assign* unit/sopir, ubah status cepat, *drag-reschedule*, serta cetak Surat Jalan (`manifest.php`) |
| | **WhatsApp Omnichannel** ▾ | **Inbox WhatsApp** (real-time WebSocket/Polling, riwayat chat penuh, hapus/tarik pesan, panel CRM terintegrasi) · **Perangkat & Akses WA** (QR/Pairing & kuota agen CS) · **Laporan SLA CS** |
| | **Travel** ▾ | **Pemesanan Tiket Perjalanan**: CRUD booking, resi acak, invoice otomatis, 5 status operasional, penumpang utama & badge tambahan ringkas (`+N`), kolom **Sopir**, ekspor PDF/XLSX |
| | **Rental** ▾ | **Pemesanan Sewa Kendaraan**: periode `start_date`–`end_date`, lama trip, BBM, premi/komisi kru, badge tambahan (`+N`), kolom **Sopir**, invoice otomatis & QRIS dinamis |
| | **Paket Wisata** ▾ | **Pemesanan Wisata** (Private & Open Trip terpadu + Voucher PDF) · **Katalog Paket Wisata** (kalkulator HPP vs Jual, tier harga, varian kapal) · **Jadwal Open Trip** |
| | **Transportasi** ▾ | **Penumpang** (master pelanggan bersama) · **Kategori Layanan** · **Rute & Tarif** (Daftar Harga + radius kecamatan) · **Peraturan Komisi** |
| | **Kendaraan** ▾ | **Daftar Kendaraan** (kepemilikan `Internal`/`Eksternal`, kapasitas seat, merk & model, STNK/KIR Azure Blob) · **Merek Kendaraan** · **Model Unit** |
| **3. KEUANGAN & AKUNTANSI** | **Keuangan** ▾ | **Buku Kas** · **Pemasukan** (CRUD pemasukan & `Auto Booking`) · **Pengeluaran** (preset kategori & kustom, tersinkron ke Buku Kas & Laporan) · **Kategori Kas** · **Metode Pembayaran** (kustom per perusahaan, mis. `CASH` + `QRIS-AUTO`). *(Gateway QRIS/GoPay di `pages/companies/detail.php?tab=payment`; Invoice & Pembayaran terintegrasi di tiap pemesanan)* |
| **4. SDM** | **Karyawan** | CRUD karyawan + tipe **Internal / Mitra** (filter, badge & ekspor), rekening bank, foto profil, KTP & SIM (Azure Blob) |
| | **Master HR** ▾ | Jabatan, Posisi, Struktur Organisasi + Import CSV |
| **5. LAPORAN** | **Laporan** ▾ | **Laporan Booking** · **Laporan Keuangan** · **Laporan Operasional** · **Laporan Driver** · **Laporan Profit Wisata** (semua export CSV, XLSX, PDF, dan Cetak) |
| **6. MASTER DATA & ORGANISASI** | **Organisasi** ▾ | **Grup Perusahaan** · **Perusahaan** (termasuk pengaturan WA & logo/stempel Azure Blob) · **Cabang** |
| | **Referensi Umum** ▾ | **Bank**, **Wilayah** (`Negara` → `Provinsi` → `Kota/Kab.` + `short_name` 3–4 huruf → `Kecamatan` → `Desa`), **Satuan** — Streaming Grid Export & Import CSV |
| **7. ADMINISTRASI SISTEM** | **Pengguna & Akses** ▾ | **Pengguna** · **Role & Hak Akses** · **Audit Trail** |
| | **Sistem** ▾ | **Backup & Restore** (khusus Super Admin) |

**Tanpa halaman (logika saja):** rate limit login, tenant scoping, CSRF, level rule role.

**Belum ada / tidak dipakai:** jurnal/neraca double-entry, portal pelanggan/driver, lembur otomatis, antrean/retry otomatis WhatsApp tanpa cron. **Pajak invoice sengaja tidak dipakai** — tarif tetap 0 (`booking_tax_percent()`).

## Pengujian

Self-check tanpa framework (butuh DB lokal sesuai `config/config.php`). Tersedia **45 file `tests/*_check.php`** dan **1 skrip browser E2E CDP** (`tests/browser_ui_e2e.mjs`):

```bash
php tests/ai_assistant_check.php      # AI Assistant: guardrails anti-jailbreak, SSE, lookup, page-aware, WA & RBAC
php tests/dashboard_chart_check.php   # grafik 6 bulan dashboard, scoping tenant & format rupiah_singkat
php tests/booking_check.php           # premi/komisi, transisi 5 status, reschedule, cancel
php tests/calendar_check.php          # kalender operasional: RBAC, scope, merk+model, Quick Assign & Daftar
php tests/tour_module_check.php       # modul paket wisata: tier, varian kapal, open trip, voucher PDF & SLA profit
php tests/wa_omnichannel_check.php    # WhatsApp Omnichannel: multi-session, history sync, revoke/hapus & CRM
php tests/company_scope_check.php     # isolasi data multi-perusahaan (MTM vs LIZ) across HTTP & API
php tests/roles_rbac_check.php        # hierarki level role & pembatasan izin per peran
php tests/bot_staff_group_check.php   # bot grup staf WA: parse form, geo landmark & auto-booking
php tests/ticket_api_check.php        # WordPress Ticket Check API & multi-brand e-tiket
php tests/payment_gateway_check.php   # QRIS dinamis, webhook/polling, saluran pembayaran
php tests/tomselect_scale_check.php   # remote Tom Select, index DB, ekspor, Sopir & UI parity
php tests/masters_engine_check.php    # engine master: save/scope referensi & HR
php tests/master_import_check.php     # import CSV master (all-or-nothing, upsert, RBAC, CSRF)
php tests/masters_reorder_check.php   # ubah urutan item master (naik/turun)
php tests/vehicles_check.php
php tests/level_rule_check.php        # batas level role
php tests/payment_methods_check.php   # metode pembayaran + blob QR
php tests/invoice_check.php           # invoice + pembayaran (partial/lunas/overpay)
php tests/dispatch_check.php          # penjadwalan driver: assign/end, validasi tenant, RBAC
php tests/dispatch_report_check.php   # laporan driver & surat jalan
php tests/incomes_check.php           # modul pemasukan (CRUD, kategori kustom, guard auto-booking & RBAC)
php tests/expenses_check.php          # modul pengeluaran (preset & kustom), Buku Kas, Laporan & RBAC
php tests/reports_check.php           # laporan booking
php tests/reports_finance_check.php   # laporan keuangan
php tests/reports_operations_check.php # laporan operasional
php tests/pdf_reports_check.php       # PDF/Cetak laporan + invoice, RBAC, audit
php tests/backup_check.php            # dump/restore: parsing SQL, tolak DDL & USE berbahaya
```

> Beberapa test menguji lewat HTTP (`http://127.0.0.1:8080/vsudotrans-php` atau `PDF_BASE`/`IV_BASE`), jadi Apache/PHP dev server dan MariaDB lokal harus aktif.
>
> `tests/backup_restore_http_check.php` bersifat **destruktif** dan otomatis SKIP kecuali env `VSUDO_ALLOW_DESTRUCTIVE=1` diset — jangan dijalankan di database produksi.

Export XLSX ditulis native tanpa Composer (`includes/xlsx.php`) — ZIP metode STORED + CRC32 manual, satu sheet, tanpa dependensi eksternal.

PDF server-side memakai Dompdf 3.1.6 yang di-vendor ke `includes/vendor/dompdf` (PHP murni, tanpa Composer). Butuh ekstensi PHP `dom` + `mbstring`; bila tidak tersedia, halaman otomatis turun ke mode HTML siap-cetak, bukan error.

## Struktur

```
vsudotrans-php/
├── api/
│   ├── ai_assistant.php # endpoint AI Assistant internal ERP (SSE streaming, RBAC & lookup)
│   ├── ticket.php       # API cek e-tiket publik / integrasi WordPress
│   ├── bot/             # endpoint WhatsApp Bot API (bookings, qris, dispatch, routes, summary)
│   └── wa/              # endpoint Omnichannel WA (webhook, poll, send, action, sessions, qr)
├── config/            # APP_URL + DB (dari .env) + session
├── database/
│   ├── schema.sql       # 60 tabel dasar + seed awal
│   └── seeds/           # seeder operasional & import form WA (`seed_travel_from_wa_forms.php`)
├── includes/          # auth.php (RBAC, company scope), booking.php, booking_service.php,
│                      # tour_service.php, wa_omni.php, invoice_service.php, dispatch_service.php,
│                      # payment_gateway.php, finance_sync.php, transport_helpers.php, backup.php,
│                      # ai.php, ai_assistant_widget.php, xlsx.php, pdf.php (Dompdf), header/sidebar/footer
│   └── vendor/dompdf/ # Dompdf 3.1.6 (vendored, tanpa Composer)
├── pages/
│   ├── auth/ dashboard/ profile/
│   ├── companies/ groups/ branches/ employees/ users/ roles/ audit/
│   ├── masters/       # referensi umum, engine: _engine.php + _import.php + subfolder per tabel
│   ├── vehicles/      # daftar unit + subfolder brands, models
│   ├── hr/            # master HR (jabatan, posisi, struktur)
│   ├── finance/       # cash, incomes, expenses, cash_categories, payment_methods
│   ├── dispatch/      # kalender operasional, penugasan driver, surat jalan (manifest.php)
│   ├── transport/     # passengers, categories, regulations
│   ├── travel/        # rutes, bookings
│   ├── rental/        # bookings
│   ├── tour/          # packages, schedules, bookings, reports (Paket Wisata)
│   ├── wa/            # inbox, sessions, sla (WhatsApp Omnichannel)
│   ├── reports/       # 4 laporan: bookings, finance, operations, dispatch
│   └── settings/      # backup.php (Backup & Restore, khusus Super Admin)
├── wa-gateway/        # service Node.js Baileys multi-session + WebSocket (PM2 port 3005)
├── tests/             # 45 file *_check.php + browser_ui_e2e.mjs (+ helper scripts)
├── index.php          # landing publik platform multi-agen
└── tiket.php          # halaman tiket publik
```

## Aturan Skema & Keamanan

- Tabel operasional wajib `company_id` + FK ke `companies`; referensi umum (bank, wilayah, satuan) tanpa `company_id`.
- `company_id` saat create selalu dari perusahaan aktif (session), tidak pernah dari POST.
- UPDATE/DELETE tabel ber-`company_id` di-scope tenant di SQL (`company_id = ?` atau `company_id IS NULL` untuk baris global) + `assert_company_access()` di PHP.
- Semua POST wajib `verify_csrf()`; semua query prepared statements; output lewat `e()`.
- Nomor booking/invoice pelanggan (`document_number`) acak seperti resi, unik global; dipakai tiket publik tanpa login.
- Nomor invoice internal (`invoice_no`) berurutan dari `document_sequences`.
