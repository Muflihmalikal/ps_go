<?php
require_once __DIR__ . '/_common.php';
require_role(['owner']);

$user = current_user();
[$branches, $branchId, $branch, $branchError] = admin_branch_context($pdo, $user);
$month = trim((string)($_GET['bulan'] ?? date('Y-m')));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
    $month = date('Y-m');
}
$startDate = $month . '-01';
$endDate = (new DateTimeImmutable($startDate))->modify('+1 month')->format('Y-m-d');
$income = 0;
$expensesTotal = 0;
$paidTransactions = 0;
$expenses = [];
if ($branchId) {
    $incomeQuery = $pdo->prepare(
        "SELECT COALESCE(SUM(p.total_tagihan), 0),
                COUNT(*) FILTER (WHERE p.status_bayar = 'lunas')
           FROM pembayaran p
           JOIN penyewaan s ON s.id_sewa = p.id_sewa
          WHERE s.id_cabang = :branch
            AND p.status_bayar = 'lunas'
            AND p.waktu_bayar >= CAST(:start AS date)
            AND p.waktu_bayar < CAST(:end AS date)"
    );
    $incomeQuery->execute(['branch' => $branchId, 'start' => $startDate, 'end' => $endDate]);
    [$income, $paidTransactions] = $incomeQuery->fetch(PDO::FETCH_NUM);

    $expenseQuery = $pdo->prepare(
        'SELECT COALESCE(SUM(jumlah_biaya), 0)
           FROM pengeluaran
          WHERE id_cabang = :branch AND tanggal >= CAST(:start AS date) AND tanggal < CAST(:end AS date)'
    );
    $expenseQuery->execute(['branch' => $branchId, 'start' => $startDate, 'end' => $endDate]);
    $expensesTotal = $expenseQuery->fetchColumn();

    $listQuery = $pdo->prepare(
        "SELECT e.tanggal, e.kategori, e.keterangan, e.jumlah_biaya, u.nama AS pencatat
           FROM pengeluaran e
           JOIN users u ON u.id_user = e.id_operator
          WHERE e.id_cabang = :branch AND e.tanggal >= CAST(:start AS date) AND e.tanggal < CAST(:end AS date)
          ORDER BY e.tanggal DESC, e.id_pengeluaran DESC"
    );
    $listQuery->execute(['branch' => $branchId, 'start' => $startDate, 'end' => $endDate]);
    $expenses = $listQuery->fetchAll();
}

admin_page_header('Laporan Keuangan', 'reports', $branch, $branches, $branchId);
?>
<?php if ($branchError): ?>
    <div class="alert alert-warning rounded-4"><?= admin_escape($branchError) ?></div>
<?php endif; ?>
<section class="card border-0 shadow-sm rounded-4 mb-4">
    <div class="card-body p-4">
        <form method="get" class="row g-3 align-items-end">
            <?php if ($branchId): ?><input type="hidden" name="branch_id" value="<?= $branchId ?>"><?php endif; ?>
            <div class="col-auto">
                <label for="bulan" class="form-label">Periode laporan</label>
                <input class="form-control" id="bulan" type="month" name="bulan" value="<?= admin_escape($month) ?>">
            </div>
            <div class="col-auto"><button class="btn btn-primary" type="submit">Tampilkan</button></div>
        </form>
    </div>
</section>
<div class="row g-3 mb-4">
    <div class="col-md-4">
        <div class="card border-0 shadow-sm rounded-4 h-100"><div class="card-body p-4">
            <div class="text-muted">Pendapatan lunas</div><div class="fs-4 fw-bold text-success"><?= admin_money($income) ?></div>
            <small class="text-muted"><?= (int)$paidTransactions ?> transaksi lunas</small>
        </div></div>
    </div>
    <div class="col-md-4">
        <div class="card border-0 shadow-sm rounded-4 h-100"><div class="card-body p-4">
            <div class="text-muted">Total pengeluaran</div><div class="fs-4 fw-bold text-danger"><?= admin_money($expensesTotal) ?></div>
            <small class="text-muted"><a href="pengeluaran.php<?= $branchId ? admin_branch_query($branchId) : '' ?>">Kelola pengeluaran</a></small>
        </div></div>
    </div>
    <div class="col-md-4">
        <div class="card border-0 shadow-sm rounded-4 h-100"><div class="card-body p-4">
            <div class="text-muted">Selisih pendapatan - pengeluaran</div><div class="fs-4 fw-bold"><?= admin_money((float)$income - (float)$expensesTotal) ?></div>
        </div></div>
    </div>
</div>
<section class="card border-0 shadow-sm rounded-4">
    <div class="card-body p-4">
        <h2 class="h5 fw-bold mb-3">Rincian pengeluaran · <?= admin_escape($month) ?></h2>
        <?php if (!$expenses): ?>
            <p class="text-muted mb-0">Tidak ada pengeluaran pada periode ini.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead><tr><th>Tanggal</th><th>Kategori</th><th>Keterangan</th><th>Pencatat</th><th>Jumlah</th></tr></thead>
                    <tbody>
                        <?php foreach ($expenses as $expense): ?>
                            <tr>
                                <td><?= admin_escape($expense['tanggal']) ?></td>
                                <td><?= admin_escape($expense['kategori']) ?></td>
                                <td><?= admin_escape($expense['keterangan'] ?: '-') ?></td>
                                <td><?= admin_escape($expense['pencatat']) ?></td>
                                <td><?= admin_money($expense['jumlah_biaya']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php admin_page_footer(); ?>
