<?php
/**
 * Self-check: Laporan Pemasukan & Pengeluaran Harian (`_daily_cash_query.php`).
 * Menguji rekonsiliasi LIZ (2026-12-01 & sparepart 2026-11-28), MTM (2026-12-03),
 * GTM (empty state 2026-12-01), tenant isolation, dan helper klasifikasi kanal/plat.
 */
require_once __DIR__ . '/../config/config.php';
$_SESSION['user_id']        = 1;
$_SESSION['username']       = 'superadmin';
$_SESSION['role_name']      = 'Super Admin';
$_SESSION['is_super_admin'] = true;
$_SESSION['company_id']     = 1;

require_once __DIR__ . '/../pages/reports/_daily_cash_query.php';

$pass = 0;
$fail = 0;
function dcr_ok(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  [PASS] {$label}\n";
    } else {
        $fail++;
        echo "  [FAIL] {$label}\n";
    }
}

echo "=== 1. Unit Helpers ===\n";
dcr_ok(daily_classify_pay_channel(null, 'QRIS-AUTO', 'QRIS Dinamis', 'Pembayaran') === 'qris', 'channel qris via code');
dcr_ok(daily_classify_pay_channel(1, 'CASH', 'Tunai', '') === 'tunai', 'channel tunai via is_cash=1');
dcr_ok(daily_classify_pay_channel(0, 'TRF', 'Bank Transfer', '') === 'transfer', 'channel transfer via is_cash=0');
dcr_ok(daily_classify_pay_channel(null, null, null, 'Down Payment (DP) | Tunai') === 'tunai', 'channel tunai via legacy note');
dcr_ok(daily_classify_pay_channel(null, null, null, 'Pelunasan | Transfer') === 'transfer', 'channel transfer via legacy note');
dcr_ok(daily_classify_pay_channel(null, null, null, 'Bayar via qris') === 'qris', 'channel qris via note');
dcr_ok(daily_classify_pay_channel(null, null, null, 'beli semen dll', 'tunai') === 'tunai', 'channel default fallback');
dcr_ok(daily_extract_plate('beli exhaust fan 24v B 7283 BGA') === 'B 7283 BGA', 'extract plate B 7283 BGA');
dcr_ok(daily_extract_plate('beli kabel 4x6 25m') === '', 'extract plate negative');

echo "\n=== 2. LIZ 2026-12-01 (Match Legacy PDFs) ===\n";
$fLizInc = daily_cash_filter(['date' => '2026-12-01', 'company_id' => 5]);
$incLiz  = daily_income_data($fLizInc);
$sInc    = $incLiz['summary'];
dcr_ok(abs((float) $sInc['booking_total'] - 30900000.0) < 0.01, "LIZ 01-Dec income booking_total=30.900.000 (got {$sInc['booking_total']})");
dcr_ok(abs((float) $sInc['other_total'] - 600000.0) < 0.01, "LIZ 01-Dec income other_total=600.000 (got {$sInc['other_total']})");
dcr_ok(abs((float) $sInc['grand_tunai'] - 600000.0) < 0.01, "LIZ 01-Dec income tunai=600.000 (got {$sInc['grand_tunai']})");
dcr_ok(abs((float) $sInc['grand_transfer'] - 30900000.0) < 0.01, "LIZ 01-Dec income transfer=30.900.000 (got {$sInc['grand_transfer']})");
dcr_ok(abs((float) $sInc['grand_total'] - 31500000.0) < 0.01, "LIZ 01-Dec income grand_total=31.500.000 (got {$sInc['grand_total']})");
dcr_ok(count($incLiz['bookings']) === 19 && count($incLiz['other_incomes']) === 2, 'LIZ 01-Dec income counts=19 bookings + 2 other');

$fLizExp = daily_cash_filter(['date' => '2026-12-01', 'company_id' => 5, 'comm_mode' => 'auto']);
dcr_ok($fLizExp['resolved_comm_mode'] === 'h1', "LIZ auto comm_mode=h1 (got {$fLizExp['resolved_comm_mode']})");
$expLiz  = daily_expense_data($fLizExp);
$sExp    = $expLiz['summary'];
dcr_ok(count($expLiz['commissions']) === 3, 'LIZ 01-Dec commissions=3 trips departing 02-Dec');
dcr_ok(abs((float) $sExp['comm_total'] - 4340000.0) < 0.01, "LIZ 01-Dec comm_total=4.340.000 (got {$sExp['comm_total']})");
dcr_ok(abs((float) $sExp['sopir_total'] - 1161000.0) < 0.01, "LIZ 01-Dec sopir=1.161.000 (got {$sExp['sopir_total']})");
dcr_ok(abs((float) $sExp['kernet_total'] - 450000.0) < 0.01, "LIZ 01-Dec kernet=450.000 (got {$sExp['kernet_total']})");
dcr_ok(abs((float) $sExp['ceklist_total'] - 450000.0) < 0.01, "LIZ 01-Dec ceklist=450.000 (got {$sExp['ceklist_total']})");
dcr_ok(abs((float) $sExp['bbm_total'] - 2279000.0) < 0.01, "LIZ 01-Dec bbm=2.279.000 (got {$sExp['bbm_total']})");
dcr_ok(abs((float) $sExp['salary_total'] - 3230000.0) < 0.01 && count($expLiz['salary_items']) === 20, 'LIZ 01-Dec salary=3.230.000 (20 emp)');
dcr_ok(abs((float) $sExp['other_total'] - 22504600.0) < 0.01 && count($expLiz['other_expenses']) === 18, 'LIZ 01-Dec other=22.504.600 (18 items)');
dcr_ok(abs((float) $sExp['sparepart_total']) < 0.01, 'LIZ 01-Dec sparepart=0');
dcr_ok(abs((float) $sExp['paid_earlier']) < 0.01, 'LIZ 01-Dec paid_earlier=0');
dcr_ok(abs((float) $sExp['grand_total'] - 30074600.0) < 0.01, "LIZ 01-Dec grand_total=30.074.600 (got {$sExp['grand_total']})");
dcr_ok(abs((float) $sExp['net_day'] - 1425400.0) < 0.01, "LIZ 01-Dec net_day=+1.425.400 (got {$sExp['net_day']})");
dcr_ok($expLiz['crew_cols']['is_bus_mode'] === true, 'LIZ uses Bus mode columns');

echo "\n=== 3. LIZ 2026-11-28 (Sparepart PGSP) ===\n";
$expSp = daily_expense_data(daily_cash_filter(['date' => '2026-11-28', 'company_id' => 5]));
dcr_ok(count($expSp['sparepart_items']) > 0 && (float) $expSp['summary']['sparepart_total'] > 0, 'LIZ 28-Nov has sparepart items');

echo "\n=== 4. MTM 2026-12-03 (Travel Mode Agen/Sopir, 0 BBM) ===\n";
$fMtm = daily_cash_filter(['date' => '2026-12-03', 'company_id' => 1]);
dcr_ok($fMtm['resolved_comm_mode'] === 'same_day', "MTM auto comm_mode=same_day (got {$fMtm['resolved_comm_mode']})");
$incMtm = daily_income_data($fMtm);
$expMtm = daily_expense_data($fMtm);
dcr_ok((float) $incMtm['summary']['booking_travel'] > 0, 'MTM 03-Dec has travel income');
dcr_ok(count($expMtm['commissions']) > 0 && $expMtm['crew_cols']['is_bus_mode'] === false && (float) $expMtm['summary']['agen_total'] > 0, 'MTM 03-Dec uses Travel mode (Agen + Sopir, no BBM/Kernet)');

echo "\n=== 5. GTM Empty State & Tenant Isolation ===\n";
$fGtm   = daily_cash_filter(['date' => '2026-12-01', 'company_id' => 3]);
$incGtm = daily_income_data($fGtm);
$expGtm = daily_expense_data($fGtm);
dcr_ok(count($incGtm['bookings']) === 0 && (float) $incGtm['summary']['grand_total'] == 0.0, 'GTM 01-Dec income empty');
dcr_ok(count($expGtm['commissions']) === 0 && (float) $expGtm['summary']['grand_total'] == 0.0, 'GTM 01-Dec expense empty');

// Non-superadmin session locked to company_id=3 trying company_id=5
$_SESSION['role_name']      = 'Admin Perusahaan';
$_SESSION['is_super_admin'] = false;
$_SESSION['company_id']     = 3;
$fIso   = daily_cash_filter(['date' => '2026-12-01', 'company_id' => 5]);
$incIso = daily_income_data($fIso);
$expIso = daily_expense_data($fIso);
dcr_ok(count($incIso['bookings']) === 0 && (float) $incIso['summary']['grand_total'] == 0.0, 'Tenant isolation blocks GTM user from reading LIZ income');
dcr_ok(count($expIso['commissions']) === 0 && (float) $expIso['summary']['grand_total'] == 0.0, 'Tenant isolation blocks GTM user from reading LIZ expense');

echo "\nSUMMARY: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
