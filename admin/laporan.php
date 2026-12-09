<?php
require_once __DIR__ . '/_common.php';
require_role(['owner', 'admin']);

$user = current_user();
[$branches, $branchId, $branch, $branchError] = admin_branch_context($pdo, $user);
$month = trim((string) ($_REQUEST['bulan'] ?? date('Y-m')));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
    $month = date('Y-m');
}
$startDate = $month . '-01';
$endDate = (new DateTimeImmutable($startDate))->modify('+1 month')->format('Y-m-d');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $redirectMonth = $month;
    if (!$branchId || !verify_csrf_token()) {
        admin_flash(!$branchId ? ($branchError ?: 'Cabang belum ditentukan.') : 'Form kedaluwarsa. Muat ulang halaman, lalu coba lagi.');
    } else {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'pay_fine') {
            $rentalId = trim((string) ($_POST['id_sewa'] ?? ''));
            if ($rentalId === '' || strlen($rentalId) > 30) {
                admin_flash('Data denda tidak valid.');
            } else {
                try {
                    $pdo->beginTransaction();
                    $fineQuery = $pdo->prepare(
                        "SELECT d.status_denda
                           FROM denda d
                           JOIN penyewaan s ON s.id_sewa = d.id_sewa
                          WHERE d.id_sewa = :rental AND s.id_cabang = :branch
                          FOR UPDATE OF d"
                    );
                    $fineQuery->execute(['rental' => $rentalId, 'branch' => $branchId]);
                    $fine = $fineQuery->fetch();
                    if (!$fine || $fine['status_denda'] !== 'belum_bayar') {
                        throw new InvalidArgumentException('Denda tidak ditemukan atau sudah lunas.');
                    }

                    $paid = $pdo->prepare(
                        "UPDATE denda
                            SET status_denda = 'lunas', waktu_bayar = CURRENT_TIMESTAMP, id_operator_bayar = :operator
                          WHERE id_sewa = :rental AND status_denda = 'belum_bayar'"
                    );
                    $paid->execute(['operator' => (int) $user['id_user'], 'rental' => $rentalId]);
                    if ($paid->rowCount() !== 1) {
                        throw new InvalidArgumentException('Status pembayaran denda sudah berubah. Muat ulang laporan.');
                    }
                    $pdo->commit();
                    admin_flash('Pembayaran denda berhasil dicatat.');
                    $redirectMonth = date('Y-m');
                } catch (InvalidArgumentException $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    admin_flash($e->getMessage());
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Pencatatan pembayaran denda gagal: ' . $e->getMessage());
                    admin_flash('Pembayaran denda gagal dicatat. Silakan coba kembali.');
                }
            }
        } elseif ($action === 'create_expense') {
            $category = trim((string) ($_POST['kategori'] ?? ''));
            $amount = filter_var($_POST['jumlah_biaya'] ?? null, FILTER_VALIDATE_FLOAT);
            $description = trim((string) ($_POST['keterangan'] ?? ''));
            $date = trim((string) ($_POST['tanggal'] ?? ''));
            $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            $dateErrors = DateTimeImmutable::getLastErrors();

            if ($category === '' || strlen($category) > 100) {
                admin_flash('Kategori wajib diisi dan maksimal 100 karakter.');
            } elseif ($amount === false || $amount <= 0 || $amount > 9999999999.99) {
                admin_flash('Jumlah pengeluaran harus lebih dari Rp 0 dan tidak melebihi batas.');
            } elseif (strlen($description) > 2000) {
                admin_flash('Keterangan maksimal 2.000 karakter.');
            } elseif (!$parsedDate || ($dateErrors !== false && ($dateErrors['warning_count'] || $dateErrors['error_count'])) || $parsedDate->format('Y-m-d') !== $date) {
                admin_flash('Tanggal pengeluaran tidak valid.');
            } else {
                try {
                    $insert = $pdo->prepare(
                        'INSERT INTO pengeluaran (id_cabang, id_operator, kategori, jumlah_biaya, keterangan, tanggal)
                         VALUES (:branch, :user, :category, :amount, :description, :date)'
                    );
                    $insert->execute([
                        'branch' => $branchId,
                        'user' => (int) $user['id_user'],
                        'category' => $category,
                        'amount' => $amount,
                        'description' => $description !== '' ? $description : null,
                        'date' => $date,
                    ]);
                    admin_flash('Pengeluaran berhasil dicatat.');
                    $redirectMonth = substr($date, 0, 7);
                } catch (PDOException $e) {
                    error_log('Pencatatan pengeluaran gagal: ' . $e->getMessage());
                    admin_flash('Pengeluaran gagal disimpan. Silakan coba kembali.');
                }
            }
        } else {
            admin_flash('Aksi laporan tidak dikenali.');
        }
    }

    $redirectParams = ['bulan' => $redirectMonth];
    if ($branchId) {
        $redirectParams['branch_id'] = $branchId;
    }
    header('Location: laporan.php?' . http_build_query($redirectParams));
    exit;
}

$income = 0;
$paidTransactions = 0;
$rentalIncome = [];
$fineIncome = 0;
$paidFinesCount = 0;
$paidFines = [];
$unpaidFines = [];
$expensesTotal = 0;
$expenses = [];
if ($branchId) {
    $incomeQuery = $pdo->prepare(
        "SELECT COALESCE(SUM(p.total_tagihan), 0), COUNT(*)
           FROM pembayaran p
           JOIN penyewaan s ON s.id_sewa = p.id_sewa
          WHERE s.id_cabang = :branch
            AND p.status_bayar = 'lunas'
            AND p.waktu_bayar >= CAST(:start AS date)
            AND p.waktu_bayar < CAST(:end AS date)"
    );
    $incomeQuery->execute(['branch' => $branchId, 'start' => $startDate, 'end' => $endDate]);
    [$income, $paidTransactions] = $incomeQuery->fetch(PDO::FETCH_NUM);

    $rentalQuery = $pdo->prepare(
        "SELECT p.waktu_bayar, p.total_tagihan, p.metode_pembayaran,
                s.id_sewa, u.nama AS nama_pelanggan, ps.nama_paket
           FROM pembayaran p
           JOIN penyewaan s ON s.id_sewa = p.id_sewa
           JOIN users u ON u.id_user = s.id_user
           JOIN paket_sewa ps ON ps.id_paket = s.id_paket
          WHERE s.id_cabang = :branch
            AND p.status_bayar = 'lunas'
            AND p.waktu_bayar >= CAST(:start AS date)
            AND p.waktu_bayar < CAST(:end AS date)
          ORDER BY p.waktu_bayar DESC, s.id_sewa DESC"
    );
    $rentalQuery->execute(['branch' => $branchId, 'start' => $startDate, 'end' => $endDate]);
    $rentalIncome = $rentalQuery->fetchAll();

    $fineTotalQuery = $pdo->prepare(
        "SELECT COALESCE(SUM(d.total_denda), 0), COUNT(*)
           FROM denda d
           JOIN penyewaan s ON s.id_sewa = d.id_sewa
          WHERE s.id_cabang = :branch
            AND d.status_denda = 'lunas'
            AND d.waktu_bayar >= CAST(:start AS date)
            AND d.waktu_bayar < CAST(:end AS date)"
    );
    $fineTotalQuery->execute(['branch' => $branchId, 'start' => $startDate, 'end' => $endDate]);
    [$fineIncome, $paidFinesCount] = $fineTotalQuery->fetch(PDO::FETCH_NUM);

    $paidFineQuery = $pdo->prepare(
        "SELECT d.waktu_bayar, d.total_denda, d.keterlambatan_jam, d.id_sewa,
                customer.nama AS nama_pelanggan, operator.nama AS pencatat_bayar
           FROM denda d
           JOIN penyewaan s ON s.id_sewa = d.id_sewa
           JOIN users customer ON customer.id_user = s.id_user
           LEFT JOIN users operator ON operator.id_user = d.id_operator_bayar
          WHERE s.id_cabang = :branch
            AND d.status_denda = 'lunas'
            AND d.waktu_bayar >= CAST(:start AS date)
            AND d.waktu_bayar < CAST(:end AS date)
          ORDER BY d.waktu_bayar DESC, d.id_sewa DESC"
    );
    $paidFineQuery->execute(['branch' => $branchId, 'start' => $startDate, 'end' => $endDate]);
    $paidFines = $paidFineQuery->fetchAll();

    $unpaidFineQuery = $pdo->prepare(
        "SELECT d.total_denda, d.keterlambatan_jam, d.id_sewa, d.created_at,
                customer.nama AS nama_pelanggan
           FROM denda d
           JOIN penyewaan s ON s.id_sewa = d.id_sewa
           JOIN users customer ON customer.id_user = s.id_user
          WHERE s.id_cabang = :branch AND d.status_denda = 'belum_bayar'
          ORDER BY d.created_at DESC, d.id_sewa DESC"
    );
    $unpaidFineQuery->execute(['branch' => $branchId]);
    $unpaidFines = $unpaidFineQuery->fetchAll();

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
          WHERE e.id_cabang = :branch
            AND e.tanggal >= CAST(:start AS date)
            AND e.tanggal < CAST(:end AS date)
          ORDER BY e.tanggal DESC, e.id_pengeluaran DESC"
    );
    $listQuery->execute(['branch' => $branchId, 'start' => $startDate, 'end' => $endDate]);
    $expenses = $listQuery->fetchAll();
}

admin_page_header('Laporan Keuangan', 'reports', $branch, [], $branchId);
?>
<?php if ($branchError): ?>
    <div class="alert alert-warning rounded-4"><?= admin_escape($branchError) ?></div>
<?php endif; ?>
<section class="card border-0 shadow-sm rounded-4 mb-4">
    <div class="card-body p-4">
        <form method="get" class="row g-3 align-items-end">
            <?php if (($user['role'] ?? '') === 'owner'): ?>
                <div class="col-md-5 col-lg-4">
                    <label for="branch_id" class="form-label">Cabang</label>
                    <select class="form-select" id="branch_id" name="branch_id" required>
                        <?php foreach ($branches as $option): ?>
                            <option value="<?= (int) $option['id_cabang'] ?>" <?= (int) $option['id_cabang'] === $branchId ? 'selected' : '' ?>>
                                <?= admin_escape($option['nama_cabang']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php elseif ($branchId): ?>
                <input type="hidden" name="branch_id" value="<?= $branchId ?>">
                <div class="col-md-5 col-lg-4">
                    <label class="form-label">Cabang</label>
                    <div class="form-control bg-light"><?= admin_escape($branch['nama_cabang'] ?? '-') ?></div>
                </div>
            <?php endif; ?>
            <div class="col-md-4 col-lg-3">
                <label for="bulan" class="form-label">Periode laporan</label>
                <input class="form-control" id="bulan" type="month" name="bulan" value="<?= admin_escape($month) ?>" required>
            </div>
            <div class="col-auto"><button class="btn btn-primary" type="submit">Tampilkan</button></div>
        </form>
    </div>
</section>
<div class="row g-3 mb-4">
    <div class="col-md-6 col-xl-3">
        <div class="card border-0 shadow-sm rounded-4 h-100"><div class="card-body p-4">
            <div class="text-muted">Pendapatan dari sewa lunas</div>
            <div class="fs-4 fw-bold text-success"><?= admin_money($income) ?></div>
            <small class="text-muted"><?= (int) $paidTransactions ?> transaksi lunas</small>
        </div></div>
    </div>
    <div class="col-md-6 col-xl-3">
        <div class="card border-0 shadow-sm rounded-4 h-100"><div class="card-body p-4">
            <div class="text-muted">Pendapatan denda lunas</div>
            <div class="fs-4 fw-bold text-success"><?= admin_money($fineIncome) ?></div>
            <small class="text-muted"><?= (int) $paidFinesCount ?> denda lunas</small>
        </div></div>
    </div>
    <div class="col-md-6 col-xl-3">
        <div class="card border-0 shadow-sm rounded-4 h-100"><div class="card-body p-4">
            <div class="text-muted">Total pengeluaran</div>
            <div class="fs-4 fw-bold text-danger"><?= admin_money($expensesTotal) ?></div>
            <?php if ($branchId): ?>
                <button class="btn btn-sm btn-outline-primary mt-2" type="button" data-bs-toggle="modal" data-bs-target="#modalPengeluaran">
                    <i class="bi bi-plus-circle me-1"></i> Catat pengeluaran
                </button>
            <?php endif; ?>
        </div></div>
    </div>
    <div class="col-md-6 col-xl-3">
        <div class="card border-0 shadow-sm rounded-4 h-100"><div class="card-body p-4">
            <div class="text-muted">Pendapatan bersih</div>
            <div class="fs-4 fw-bold"><?= admin_money((float) $income + (float) $fineIncome - (float) $expensesTotal) ?></div>
        </div></div>
    </div>
</div>
<section class="card border-0 shadow-sm rounded-4 mb-4">
    <div class="card-body p-4">
        <h2 class="h5 fw-bold mb-3">Rincian pendapatan penyewaan · <?= admin_escape($month) ?></h2>
        <?php if (!$rentalIncome): ?>
            <p class="text-muted mb-0">Belum ada pembayaran sewa yang lunas pada periode ini.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead><tr><th>Waktu bayar</th><th>Kode sewa</th><th>Pelanggan</th><th>Paket</th><th>Metode</th><th class="text-end">Pendapatan</th></tr></thead>
                    <tbody>
                        <?php foreach ($rentalIncome as $rental): ?>
                            <tr>
                                <td><?= admin_escape(admin_format_datetime($rental['waktu_bayar'])) ?></td>
                                <td><?= admin_escape($rental['id_sewa']) ?></td>
                                <td><?= admin_escape($rental['nama_pelanggan']) ?></td>
                                <td><?= admin_escape($rental['nama_paket']) ?></td>
                                <td><?= admin_escape(strtoupper($rental['metode_pembayaran'])) ?></td>
                                <td class="text-end"><?= admin_money($rental['total_tagihan']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
<section class="card border-0 shadow-sm rounded-4 mb-4">
    <div class="card-body p-4">
        <h2 class="h5 fw-bold mb-3">Rincian denda lunas · <?= admin_escape($month) ?></h2>
        <?php if (!$paidFines): ?>
            <p class="text-muted mb-0">Belum ada denda yang dibayar pada periode ini. Denda belum dibayar tidak dihitung sebagai pendapatan.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead><tr><th>Waktu bayar</th><th>Kode sewa</th><th>Pelanggan</th><th>Keterlambatan</th><th>Pencatat pembayaran</th><th class="text-end">Jumlah</th></tr></thead>
                    <tbody>
                        <?php foreach ($paidFines as $fine): ?>
                            <tr>
                                <td><?= admin_escape(admin_format_datetime($fine['waktu_bayar'])) ?></td>
                                <td><?= admin_escape($fine['id_sewa']) ?></td>
                                <td><?= admin_escape($fine['nama_pelanggan']) ?></td>
                                <td><?= (int) $fine['keterlambatan_jam'] ?> jam</td>
                                <td><?= admin_escape($fine['pencatat_bayar'] ?: 'Tidak tercatat') ?></td>
                                <td class="text-end"><?= admin_money($fine['total_denda']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
<section class="card border-0 shadow-sm rounded-4 mb-4">
    <div class="card-body p-4">
        <h2 class="h5 fw-bold mb-1">Denda belum dibayar</h2>
        <p class="text-muted small mb-3">Denda baru masuk ke pendapatan setelah pembayaran benar-benar diterima dan dikonfirmasi.</p>
        <?php if (!$unpaidFines): ?>
            <p class="text-muted mb-0">Tidak ada denda yang menunggu pembayaran.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead><tr><th>Tanggal dicatat</th><th>Kode sewa</th><th>Pelanggan</th><th>Keterlambatan</th><th class="text-end">Jumlah</th><th></th></tr></thead>
                    <tbody>
                        <?php foreach ($unpaidFines as $fine): ?>
                            <tr>
                                <td><?= admin_escape((new DateTimeImmutable($fine['created_at']))->format('d M Y')) ?></td>
                                <td><?= admin_escape($fine['id_sewa']) ?></td>
                                <td><?= admin_escape($fine['nama_pelanggan']) ?></td>
                                <td><?= (int) $fine['keterlambatan_jam'] ?> jam</td>
                                <td class="text-end"><?= admin_money($fine['total_denda']) ?></td>
                                <td class="text-end">
                                    <form method="post" class="d-inline" onsubmit="return confirm('Pastikan pembayaran denda sudah diterima. Tandai sebagai lunas?')">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="pay_fine">
                                        <input type="hidden" name="branch_id" value="<?= $branchId ?>">
                                        <input type="hidden" name="bulan" value="<?= admin_escape($month) ?>">
                                        <input type="hidden" name="id_sewa" value="<?= admin_escape($fine['id_sewa']) ?>">
                                        <button class="btn btn-sm btn-outline-success" type="submit">Konfirmasi lunas</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
<section class="card border-0 shadow-sm rounded-4">
    <div class="card-body p-4">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
            <h2 class="h5 fw-bold mb-0">Rincian pengeluaran · <?= admin_escape($month) ?></h2>
            <?php if ($branchId): ?>
                <button class="btn btn-sm btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#modalPengeluaran">
                    <i class="bi bi-plus-circle me-1"></i> Catat pengeluaran
                </button>
            <?php endif; ?>
        </div>
        <?php if (!$expenses): ?>
            <p class="text-muted mb-0">Tidak ada pengeluaran pada periode ini.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead><tr><th>Tanggal</th><th>Kategori</th><th>Keterangan</th><th>Pencatat</th><th class="text-end">Jumlah</th></tr></thead>
                    <tbody>
                        <?php foreach ($expenses as $expense): ?>
                            <tr>
                                <td><?= admin_escape($expense['tanggal']) ?></td>
                                <td><?= admin_escape($expense['kategori']) ?></td>
                                <td><?= admin_escape($expense['keterangan'] ?: '-') ?></td>
                                <td><?= admin_escape($expense['pencatat']) ?></td>
                                <td class="text-end"><?= admin_money($expense['jumlah_biaya']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php if ($branchId): ?>
    <div class="modal fade" id="modalPengeluaran" tabindex="-1" aria-labelledby="judulModalPengeluaran" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 rounded-4 shadow">
                <form method="post">
                    <input type="hidden" name="action" value="create_expense">
                    <input type="hidden" name="branch_id" value="<?= $branchId ?>">
                    <input type="hidden" name="bulan" value="<?= admin_escape($month) ?>">
                    <div class="modal-header">
                        <h2 class="modal-title h5 fw-bold" id="judulModalPengeluaran">Catat pengeluaran</h2>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="modal-body">
                        <?= csrf_field() ?>
                        <div class="mb-3">
                            <label for="kategori" class="form-label">Kategori</label>
                            <input class="form-control" id="kategori" name="kategori" maxlength="100" required placeholder="Contoh: Listrik">
                        </div>
                        <div class="mb-3">
                            <label for="jumlah_biaya" class="form-label">Jumlah (Rp)</label>
                            <input class="form-control" id="jumlah_biaya" name="jumlah_biaya" type="number" min="0.01" max="9999999999.99" step="0.01" required>
                        </div>
                        <div class="mb-3">
                            <label for="tanggal" class="form-label">Tanggal</label>
                            <input class="form-control" id="tanggal" name="tanggal" type="date" value="<?= admin_escape($month === date('Y-m') ? date('Y-m-d') : $startDate) ?>" required>
                        </div>
                        <div>
                            <label for="keterangan" class="form-label">Keterangan (opsional)</label>
                            <textarea class="form-control" id="keterangan" name="keterangan" rows="3" maxlength="2000"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
                        <button class="btn btn-primary" type="submit">Simpan pengeluaran</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php endif; ?>
<?php admin_page_footer(); ?>
