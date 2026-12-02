<?php
/** Import CSV Master HR: Komponen Gaji (`payroll_components`). */
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/salary_adjustment_service.php';

salary_adj_ensure_schema();
$MASTER_KEY = 'payroll_components';
require __DIR__ . '/../../masters/_import.php';
