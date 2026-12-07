<?php
require_once __DIR__ . '/_common.php';

$user = current_user();
[$branches, $branchId, $branch, $branchError] = admin_branch_context($pdo, $user);
admin_page_header('Dashboard ' . ucfirst($user['role']), 'dashboard', $branch, $branches, $branchId);
?>
<section class="mb-4">
    <p class="text-muted">Selamat datang, <?= admin_escape($user['nama'] ?? '') ?>. Pilih menu untuk melanjutkan.</p>
    <?php if ($branchError): ?>
        <div class="alert alert-warning rounded-4"><?= admin_escape($branchError) ?></div>
    <?php endif; ?>
</section>
<div class="row g-3">
    <div class="col-sm-6 col-xl-4">
        <a href="penyewaan.php<?= $branchId ? admin_branch_query($branchId) : '' ?>" class="card card-body h-100 text-decoration-none shadow-sm">
            <span class="fs-2 text-primary"><i class="bi bi-receipt"></i></span>
            <h2 class="h5 text-dark mt-3">Kelola Penyewaan</h2>
            <span class="text-muted">Pantau transaksi, pembayaran, dan status penyewaan.</span>
        </a>
    </div>
    <?php if (in_array(($user['role'] ?? ''), ['owner', 'admin'], true)): ?>
    <div class="col-sm-6 col-xl-4">
        <a href="unit-ps.php<?= $branchId ? admin_branch_query($branchId) : '' ?>" class="card card-body h-100 text-decoration-none shadow-sm">
            <span class="fs-2 text-primary"><i class="bi bi-controller"></i></span>
            <h2 class="h5 text-dark mt-3">Kelola Unit PS</h2>
            <span class="text-muted">Kelola unit, ketersediaan, dan paket sewa.</span>
        </a>
    </div>
    <?php endif; ?>
    <?php if (in_array(($user['role'] ?? ''), ['admin', 'owner'], true)): ?>
        <div class="col-sm-6 col-xl-4">
            <a href="pelanggan.php<?= $branchId ? admin_branch_query($branchId) : '' ?>" class="card card-body h-100 text-decoration-none shadow-sm">
                <span class="fs-2 text-primary"><i class="bi bi-people"></i></span>
                <h2 class="h5 text-dark mt-3">Pelanggan</h2>
                <span class="text-muted">Verifikasi akun dan pantau riwayat transaksi pelanggan.</span>
            </a>
        </div>
        <div class="col-sm-6 col-xl-4">
            <a href="pengeluaran.php<?= $branchId ? admin_branch_query($branchId) : '' ?>" class="card card-body h-100 text-decoration-none shadow-sm">
                <span class="fs-2 text-primary"><i class="bi bi-wallet2"></i></span>
                <h2 class="h5 text-dark mt-3">Pengeluaran</h2>
                <span class="text-muted">Catat biaya operasional cabang.</span>
            </a>
        </div>
        <div class="col-sm-6 col-xl-4">
            <a href="pengguna.php<?= $branchId ? admin_branch_query($branchId) : '' ?>" class="card card-body h-100 text-decoration-none shadow-sm">
                <span class="fs-2 text-primary"><i class="bi bi-person-badge"></i></span>
                <h2 class="h5 text-dark mt-3">Pengguna Staf</h2>
                <span class="text-muted">Kelola akun Admin dan Operator sesuai hak akses cabang.</span>
            </a>
        </div>
    <?php endif; ?>
    <?php if (($user['role'] ?? '') === 'owner'): ?>
        <div class="col-sm-6 col-xl-4">
            <a href="laporan.php<?= $branchId ? admin_branch_query($branchId) : '' ?>" class="card card-body h-100 text-decoration-none shadow-sm">
                <span class="fs-2 text-primary"><i class="bi bi-graph-up"></i></span>
                <h2 class="h5 text-dark mt-3">Laporan Keuangan</h2>
                <span class="text-muted">Lihat pendapatan, pengeluaran, dan saldo bersih.</span>
            </a>
        </div>
    <?php endif; ?>
</div>
<?php admin_page_footer(); ?>