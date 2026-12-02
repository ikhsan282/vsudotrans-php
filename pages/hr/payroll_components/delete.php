<?php
/** Hapus Master HR: Komponen Gaji (POST + CSRF). */
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/salary_adjustment_service.php';
require_once __DIR__ . '/../../masters/_engine.php';

salary_adj_ensure_schema();
master_delete('payroll_components');
