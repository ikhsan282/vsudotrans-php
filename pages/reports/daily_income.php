<?php
/**
 * Laporan Pemasukan Harian — Rincian Kas Masuk per Tanggal (Pembayaran Booking + Pemasukan Lainnya).
 */
require_once __DIR__ . '/../../config/config.php';
require_permission('finance.view');
require_once __DIR__ . '/_daily_cash_query.php';

$f       = daily_cash_filter($_GET);
$company = daily_company_info($f);
$data    = daily_income_data($f);

$bookings  = $data['bookings'];
$others    = $data['other_incomes'];
$maxTerms  = (int) $data['max_termins'];
$hasQris   = (bool) $data['has_qris'];
$sum       = $data['summary'];
$showPtCol = is_super_admin() && (int) ($f['filter_company_id'] ?? 0) === 0;

$roman = static function (int $idx): string {
    $map = [1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV', 5 => 'V', 6 => 'VI', 7 => 'VII', 8 => 'VIII'];
    return $map[$idx] ?? (string) $idx;
};

$expBase = APP_URL . '/pages/reports/daily_income_export.php?' . http_build_query(daily_cash_query_params($f));
$expUrl  = static fn (int $cid): string => APP_URL . '/pages/reports/daily_income.php?' . http_build_query(daily_cash_query_params($f, ['date' => $f['date'], 'company_id' => $cid ?: null]));
$prevUrl = APP_URL . '/pages/reports/daily_income.php?' . http_build_query(daily_cash_query_params($f, ['date' => $f['prev_date']]));
$nextUrl = APP_URL . '/pages/reports/daily_income.php?' . http_build_query(daily_cash_query_params($f, ['date' => $f['next_date']]));
$todayUrl = APP_URL . '/pages/reports/daily_income.php?' . http_build_query(daily_cash_query_params($f, ['date' => date('Y-m-d')]));
$expPageUrl = APP_URL . '/pages/reports/daily_expense.php?' . http_build_query(daily_cash_query_params($f));

$active = 'reports';
$title  = 'Laporan Pemasukan Harian';
require __DIR__ . '/../../includes/header.php';
?>
<style>
.dc-row-lunas td { background-color: rgba(25, 135, 84, 0.11) !important; }
[data-bs-theme="dark"] .dc-row-lunas td { background-color: rgba(25, 135, 84, 0.20) !important; }
.dc-term-cell { min-width: 96px; font-size: 0.78rem; line-height: 1.25; }
.dc-term-today { background: rgba(13, 110, 253, 0.10); border: 1px solid rgba(13, 110, 253, 0.35); border-radius: 4px; padding: 2px 4px; font-weight: 600; color: #0d6efd; display: inline-block; }
[data-bs-theme="dark"] .dc-term-today { background: rgba(59, 130, 246, 0.22); color: #93c5fd; }
</style>

<main class="p-3 p-lg-4 w-100 flex-grow-1 min-w-0">
    <?= ui_page_header(
        'Laporan Pemasukan',
        ['Dashboard' => 'pages/dashboard/index.php', 'Laporan' => 'pages/reports/finance.php', 'Laporan Pemasukan' => null],
        [['text' => tanggal_indo($f['date']), 'class' => 'bg-light text-secondary border']],
        [
            ['label' => 'Laporan Pengeluaran', 'href' => $expPageUrl, 'icon' => 'arrow-up-right-square', 'class' => 'btn-outline-danger'],
            ['label' => 'PDF',   'href' => $expBase . '&format=pdf',           'icon' => 'filetype-pdf',  'class' => 'btn-outline-danger',  'target' => '_blank'],
            ['label' => 'Cetak', 'href' => $expBase . '&format=html&print=1',  'icon' => 'printer',       'class' => 'btn-outline-primary', 'target' => '_blank'],
            ['label' => 'Excel', 'href' => $expBase . '&format=xlsx',          'icon' => 'file-earmark-spreadsheet', 'class' => 'btn-outline-success'],
        ]
    ) ?>

    <!-- Filter Bar -->
    <div class="card shadow-sm border-0 mb-3">
        <div class="card-body py-2 px-3">
            <form method="get" class="row g-2 align-items-end">
                <?= report_company_filter_col($f) ?>
                <div class="col-12 col-sm-6 col-lg-4">
                    <label class="form-label small mb-1">Tanggal Kas Masuk</label>
                    <div class="input-group input-group-sm">
                        <a class="btn btn-outline-secondary" href="<?= e($prevUrl) ?>" title="Hari Sebelumnya"><i class="bi bi-chevron-left"></i></a>
                        <input type="date" name="date" class="form-control" value="<?= e($f['date']) ?>">
                        <a class="btn btn-outline-secondary" href="<?= e($nextUrl) ?>" title="Hari Berikutnya"><i class="bi bi-chevron-right"></i></a>
                        <a class="btn btn-outline-primary" href="<?= e($todayUrl) ?>">Hari Ini</a>
                    </div>
                </div>
                <div class="col-6 col-sm-4 col-lg-2">
                    <label class="form-label small mb-1">Jenis Layanan</label>
                    <select name="booking_type" class="form-select form-select-sm">
                        <option value="all"<?= $f['booking_type'] === 'all' ? ' selected' : '' ?>>Semua Layanan</option>
                        <option value="rental"<?= $f['booking_type'] === 'rental' ? ' selected' : '' ?>>Sewa / Rental</option>
                        <option value="travel"<?= $f['booking_type'] === 'travel' ? ' selected' : '' ?>>Travel / Paket</option>
                        <option value="tour"<?= $f['booking_type'] === 'tour' ? ' selected' : '' ?>>Paket Wisata</option>
                    </select>
                </div>
                <div class="col-6 col-sm-4 col-lg-2 d-flex gap-1">
                    <button type="submit" class="btn btn-sm btn-primary flex-grow-1"><i class="bi bi-search me-1"></i>Tampilkan</button>
                </div>
            </form>
        </div>
    </div>

    <!-- KPI Cards -->
    <div class="row g-3 mb-3">
        <div class="col-6 col-lg-3">
            <div class="card shadow-sm border-0 h-100 border-start border-4 border-success">
                <div class="card-body py-2 px-3">
                    <div class="small text-muted">Total Pemasukan</div>
                    <div class="fs-5 fw-bold text-success"><?= e(rupiah((float) $sum['grand_total'])) ?></div>
                    <div class="small text-muted"><?= e(tanggal_indo($f['date'])) ?></div>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-body py-2 px-3">
                    <div class="small text-muted">Pembayaran Booking</div>
                    <div class="fs-5 fw-bold"><?= e(rupiah((float) $sum['booking_total'])) ?></div>
                    <div class="small text-muted"><?= count($bookings) ?> booking (<?= (int) $sum['lunas_count'] ?> Lunas · <?= (int) $sum['dp_count'] ?> DP)</div>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-body py-2 px-3">
                    <div class="small text-muted">Pemasukan Lainnya</div>
                    <div class="fs-5 fw-bold"><?= e(rupiah((float) $sum['other_total'])) ?></div>
                    <div class="small text-muted"><?= count($others) ?> transaksi kas non-booking</div>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-body py-2 px-3">
                    <div class="small text-muted">Tunai vs Non-Tunai</div>
                    <div class="small fw-semibold">Tunai: <span class="text-success"><?= e(rupiah((float) $sum['grand_tunai'])) ?></span></div>
                    <div class="small fw-semibold">Transfer: <span class="text-primary"><?= e(rupiah((float) $sum['grand_transfer'])) ?></span></div>
                    <?php if ((float) $sum['grand_qris'] > 0): ?>
                        <div class="small fw-semibold">QRIS: <span class="text-info"><?= e(rupiah((float) $sum['grand_qris'])) ?></span></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Tabel Pembayaran Booking -->
    <div class="card shadow-sm border-0 mb-3">
        <div class="card-header bg-transparent d-flex flex-wrap justify-content-between align-items-center gap-2 py-2">
            <div>
                <span class="fw-semibold"><i class="bi bi-cash-coin me-1 text-success"></i>Pembayaran Booking (Sewa / Travel / Wisata)</span>
                <span class="small text-muted ms-2">Baris hijau = Lunas · Kotak biru = Termin masuk tanggal <?= e(tanggal_indo($f['date'])) ?></span>
            </div>
            <span class="badge bg-light text-secondary border"><?= count($bookings) ?> booking · <?= (int) $sum['sum_trip'] ?> trip/qty</span>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-bordered table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th rowspan="2" class="text-center align-middle" style="width:36px;">#</th>
                        <?php if ($showPtCol): ?><th rowspan="2" class="align-middle">PT</th><?php endif; ?>
                        <th colspan="2" class="text-center">Penyewa / Pemesan</th>
                        <th rowspan="2" class="align-middle">Penjemputan</th>
                        <th rowspan="2" class="align-middle">Pengantaran</th>
                        <th rowspan="2" class="align-middle">Armada / Resi</th>
                        <th colspan="<?= $maxTerms ?>" class="text-center">Riwayat Pembayaran (Termin)</th>
                        <th rowspan="2" class="text-end align-middle">Akumulasi<br>Terbayar</th>
                        <th rowspan="2" class="text-end align-middle">Harga<br>Total</th>
                        <th colspan="<?= $hasQris ? 3 : 2 ?>" class="text-center">Masuk Hari Ini</th>
                        <th rowspan="2" class="text-center align-middle">Jam</th>
                        <th rowspan="2" class="text-nowrap align-middle">Tgl Trip</th>
                        <th rowspan="2" class="text-center align-middle">Trip</th>
                        <th rowspan="2" class="text-end align-middle">Jumlah<br>Hari Ini</th>
                    </tr>
                    <tr>
                        <th>Nama</th>
                        <th>No. HP</th>
                        <?php for ($ti = 1; $ti <= $maxTerms; $ti++): ?>
                            <th class="text-end"><?= $roman($ti) ?></th>
                        <?php endfor; ?>
                        <th class="text-end">Tunai</th>
                        <th class="text-end">Transfer</th>
                        <?php if ($hasQris): ?><th class="text-end">QRIS</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$bookings): ?>
                    <tr><td colspan="<?= ($showPtCol ? 15 : 14) + $maxTerms + ($hasQris ? 1 : 0) ?>" class="text-center text-muted py-4">Tidak ada pembayaran booking masuk pada tanggal <?= e(tanggal_indo($f['date'])) ?>.</td></tr>
                <?php endif; ?>
                <?php foreach ($bookings as $idx => $b): ?>
                    <tr class="<?= $b['is_lunas'] ? 'dc-row-lunas' : '' ?>">
                        <td class="text-center"><?= $idx + 1 ?></td>
                        <?php if ($showPtCol): ?><td><span class="badge bg-secondary-subtle text-secondary-emphasis"><?= e($b['company_code']) ?></span></td><?php endif; ?>
                        <td>
                            <div class="fw-semibold"><?= e($b['passenger_name']) ?></div>
                            <span class="badge <?= $b['is_lunas'] ? 'bg-success' : 'bg-warning text-dark' ?>" style="font-size:0.65rem;"><?= $b['is_lunas'] ? 'LUNAS' : 'DP / Sisa ' . e(rupiah((float) $b['sisa_piutang'])) ?></span>
                        </td>
                        <td class="text-nowrap small"><?= e($b['passenger_phone'] ?: '-') ?></td>
                        <td class="small"><?= e($b['pickup_label']) ?></td>
                        <td class="small"><?= e($b['delivery_label']) ?></td>
                        <td class="text-nowrap small">
                            <div class="fw-semibold"><?= e($b['vehicle_number']) ?></div>
                            <a href="<?= e(APP_URL . '/' . $b['detail_url']) ?>" class="text-decoration-none text-muted" target="_blank">#<?= e($b['document_number']) ?></a>
                        </td>
                        <?php for ($ti = 0; $ti < $maxTerms; $ti++):
                            $tm = $b['termins'][$ti] ?? null;
                        ?>
                            <td class="text-end dc-term-cell text-nowrap">
                                <?php if ($tm): ?>
                                    <span class="<?= !empty($tm['is_today']) ? 'dc-term-today' : '' ?>">
                                        <span class="d-block" style="font-size:0.70rem;"><?= e(daily_format_short_date($tm['date'])) ?></span>
                                        <span><?= e(number_format((float) $tm['amount'], 0, ',', '.')) ?></span>
                                    </span>
                                <?php else: ?>
                                    <span class="text-muted">—</span>
                                <?php endif; ?>
                            </td>
                        <?php endfor; ?>
                        <td class="text-end text-nowrap"><?= e(number_format((float) $b['total_paid'], 0, ',', '.')) ?></td>
                        <td class="text-end text-nowrap"><?= e(number_format((float) $b['total_price'], 0, ',', '.')) ?></td>
                        <td class="text-end text-nowrap"><?= (float) $b['today_tunai'] > 0 ? e(number_format((float) $b['today_tunai'], 0, ',', '.')) : '0' ?></td>
                        <td class="text-end text-nowrap"><?= (float) $b['today_transfer'] > 0 ? e(number_format((float) $b['today_transfer'], 0, ',', '.')) : '0' ?></td>
                        <?php if ($hasQris): ?>
                            <td class="text-end text-nowrap"><?= (float) $b['today_qris'] > 0 ? e(number_format((float) $b['today_qris'], 0, ',', '.')) : '0' ?></td>
                        <?php endif; ?>
                        <td class="text-center text-nowrap small"><?= e($b['time'] ?: '-') ?></td>
                        <td class="text-nowrap small"><?= e(daily_format_trip_date($b['start_date'], $b['end_date'])) ?></td>
                        <td class="text-center"><?= (int) $b['trip'] ?></td>
                        <td class="text-end fw-bold text-nowrap text-success"><?= e(number_format((float) $b['today_total'], 0, ',', '.')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <?php if ($bookings): ?>
                <tfoot class="table-light fw-bold">
                    <tr>
                        <td colspan="<?= $showPtCol ? 7 : 6 ?>" class="text-end">Total :</td>
                        <?php for ($ti = 0; $ti < $maxTerms; $ti++): ?>
                            <td class="text-end text-nowrap"><?= e(number_format((float) ($sum['termin_sums'][$ti] ?? 0), 0, ',', '.')) ?></td>
                        <?php endfor; ?>
                        <td class="text-end text-nowrap"><?= e(number_format((float) $sum['sum_total_paid'], 0, ',', '.')) ?></td>
                        <td class="text-end text-nowrap"><?= e(number_format((float) $sum['sum_total_price'], 0, ',', '.')) ?></td>
                        <td class="text-end text-nowrap"><?= e(number_format((float) $sum['booking_tunai'], 0, ',', '.')) ?></td>
                        <td class="text-end text-nowrap"><?= e(number_format((float) $sum['booking_transfer'], 0, ',', '.')) ?></td>
                        <?php if ($hasQris): ?>
                            <td class="text-end text-nowrap"><?= e(number_format((float) $sum['booking_qris'], 0, ',', '.')) ?></td>
                        <?php endif; ?>
                        <td></td>
                        <td></td>
                        <td class="text-center"><?= (int) $sum['sum_trip'] ?></td>
                        <td class="text-end text-nowrap text-success"><?= e(number_format((float) $sum['booking_total'], 0, ',', '.')) ?></td>
                    </tr>
                </tfoot>
                <?php endif; ?>
            </table>
        </div>
    </div>

    <!-- Pemasukan Lainnya & Kotak Ringkasan -->
    <div class="row g-3">
        <div class="col-12 col-lg-7">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-header bg-transparent d-flex justify-content-between align-items-center py-2">
                    <span class="fw-semibold"><i class="bi bi-plus-circle me-1 text-primary"></i>Pemasukan Lainnya</span>
                    <span class="badge bg-light text-secondary border"><?= count($others) ?> transaksi</span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th class="text-center" style="width:40px;">#</th>
                                <th class="text-nowrap">Tanggal</th>
                                <?php if ($showPtCol): ?><th>PT</th><?php endif; ?>
                                <th>Keterangan</th>
                                <th class="text-center">Kanal</th>
                                <th class="text-end">Jumlah</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (!$others): ?>
                            <tr><td colspan="<?= $showPtCol ? 6 : 5 ?>" class="text-center text-muted py-3">Tidak ada pemasukan lainnya pada tanggal ini.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($others as $i => $oi): ?>
                            <tr>
                                <td class="text-center"><?= $i + 1 ?></td>
                                <td class="text-nowrap small"><?= e(daily_format_short_date($oi['date'])) ?></td>
                                <?php if ($showPtCol): ?><td><span class="badge bg-secondary-subtle text-secondary-emphasis"><?= e($oi['company_code']) ?></span></td><?php endif; ?>
                                <td>
                                    <?= e($oi['description']) ?>
                                    <?php if ($oi['proof_blob_path'] !== ''): ?>
                                        <a href="<?= e(resolve_asset_url($oi['proof_blob_path'])) ?>" target="_blank" class="ms-1 small text-decoration-none"><i class="bi bi-image"></i></a>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center"><span class="badge bg-light text-dark border"><?= e(daily_channel_label($oi['channel'])) ?></span></td>
                                <td class="text-end fw-semibold text-nowrap"><?= e(number_format((float) $oi['amount'], 0, ',', '.')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <?php if ($others): ?>
                        <tfoot class="table-light fw-bold">
                            <tr>
                                <td colspan="<?= $showPtCol ? 5 : 4 ?>" class="text-end">Total :</td>
                                <td class="text-end text-nowrap"><?= e(number_format((float) $sum['other_total'], 0, ',', '.')) ?></td>
                            </tr>
                        </tfoot>
                        <?php endif; ?>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-12 col-lg-5">
            <div class="card shadow-sm border-0 mb-3">
                <div class="card-header bg-transparent fw-semibold py-2"><i class="bi bi-calculator me-1 text-success"></i>JUMLAH PEMASUKAN</div>
                <table class="table table-sm table-bordered mb-0">
                    <tbody>
                        <?php if ((float) $sum['booking_rental'] > 0 || ($sum['booking_travel'] == 0 && $sum['booking_tour'] == 0)): ?>
                            <tr><td>Sewa Kendaraan</td><td class="text-end fw-semibold text-nowrap"><?= e(number_format((float) $sum['booking_rental'], 0, ',', '.')) ?></td></tr>
                        <?php endif; ?>
                        <?php if ((float) $sum['booking_travel'] > 0): ?>
                            <tr><td>Travel &amp; Paket</td><td class="text-end fw-semibold text-nowrap"><?= e(number_format((float) $sum['booking_travel'], 0, ',', '.')) ?></td></tr>
                        <?php endif; ?>
                        <?php if ((float) $sum['booking_tour'] > 0): ?>
                            <tr><td>Paket Wisata</td><td class="text-end fw-semibold text-nowrap"><?= e(number_format((float) $sum['booking_tour'], 0, ',', '.')) ?></td></tr>
                        <?php endif; ?>
                        <tr><td>Pemasukan Lainnya</td><td class="text-end fw-semibold text-nowrap"><?= e(number_format((float) $sum['other_total'], 0, ',', '.')) ?></td></tr>
                        <tr class="table-light"><th>Total Uang Tunai :</th><th class="text-end text-nowrap"><?= e(number_format((float) $sum['grand_tunai'], 0, ',', '.')) ?></th></tr>
                        <tr class="table-light"><th>Total Transfer :</th><th class="text-end text-nowrap"><?= e(number_format((float) $sum['grand_transfer'], 0, ',', '.')) ?></th></tr>
                        <?php if ((float) $sum['grand_qris'] > 0): ?>
                            <tr class="table-light"><th>Total QRIS :</th><th class="text-end text-nowrap"><?= e(number_format((float) $sum['grand_qris'], 0, ',', '.')) ?></th></tr>
                        <?php endif; ?>
                        <tr class="table-success"><th class="fs-6">Total :</th><th class="text-end fs-6 text-nowrap text-success"><?= e(rupiah((float) $sum['grand_total'])) ?></th></tr>
                    </tbody>
                </table>
            </div>

            <div class="card shadow-sm border-0">
                <div class="card-header bg-transparent d-flex justify-content-between align-items-center py-2">
                    <span class="fw-semibold small"><i class="bi bi-safe me-1"></i>Posisi Kas Harian</span>
                    <a href="<?= e($expPageUrl) ?>" class="btn btn-xs btn-outline-danger py-0 px-2 small">Buka Pengeluaran →</a>
                </div>
                <div class="card-body py-2 px-3 small">
                    <div class="d-flex justify-content-between py-1 border-bottom">
                        <span class="text-muted">Saldo Awal Kas (&lt; <?= e(tanggal_indo($f['date'])) ?>)</span>
                        <span class="fw-semibold"><?= e(rupiah((float) $sum['opening_balance'])) ?></span>
                    </div>
                    <div class="d-flex justify-content-between py-1 border-bottom">
                        <span class="text-muted">Pemasukan Hari Ini</span>
                        <span class="fw-semibold text-success">+ <?= e(rupiah((float) $sum['grand_total'])) ?></span>
                    </div>
                    <div class="d-flex justify-content-between py-1 border-bottom">
                        <span class="text-muted">Kas Keluar Tercatat Hari Ini</span>
                        <span class="fw-semibold text-danger">- <?= e(rupiah((float) $sum['day_cash_out'])) ?></span>
                    </div>
                    <div class="d-flex justify-content-between py-1 fw-bold">
                        <span>Saldo Akhir Buku Kas</span>
                        <span><?= e(rupiah((float) $sum['closing_balance'])) ?></span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</main>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
