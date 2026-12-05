<?php
/** Entry halaman Master HR: Komponen Gaji (`payroll_components`). */
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/salary_adjustment_service.php';
require_once __DIR__ . '/../../masters/_engine.php';

salary_adj_ensure_schema();
if (($cid = active_company_id()) !== null) {
    salary_adj_seed_company_components((int) $cid);
}
master_list('payroll_components');
