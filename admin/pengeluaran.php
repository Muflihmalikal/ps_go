<?php
require_once __DIR__ . '/_common.php';
require_role(['owner', 'admin']);

$user = current_user();
[, $branchId] = admin_branch_context($pdo, $user);
$parameters = [];
$month = trim((string) ($_GET['bulan'] ?? ''));
if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
    $parameters['bulan'] = $month;
}
if ($branchId) {
    $parameters['branch_id'] = $branchId;
}

admin_flash('Pencatatan dan rincian pengeluaran sekarang tersedia di Laporan Keuangan.');
$query = $parameters ? '?' . http_build_query($parameters) : '';
header('Location: laporan.php' . $query, true, 303);
exit;
