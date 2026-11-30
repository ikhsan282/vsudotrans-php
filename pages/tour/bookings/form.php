<?php
require_once __DIR__ . '/../../../config/config.php';
$qs = http_build_query($_GET);
redirect('pages/tour/bookings/detail.php' . ($qs !== '' ? ('?' . $qs) : ''));
