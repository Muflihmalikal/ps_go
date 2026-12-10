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
        if ($action === 'create_expense') {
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

$expenseCategories = array_values(array_unique(array_filter(array_map(
    static fn(array $row): string => trim((string) ($row['kategori'] ?? '')),
    $expenses
))));
sort($expenseCategories, SORT_NATURAL | SORT_FLAG_CASE);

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
                    <label for="branch_id" class="form-label fw-semibold small text-muted">Cabang</label>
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
                    <label class="form-label fw-semibold small text-muted">Cabang</label>
                    <div class="form-control bg-light"><?= admin_escape($branch['nama_cabang'] ?? '-') ?></div>
                </div>
            <?php endif; ?>
            <div class="col-md-4 col-lg-3">
                <label for="bulan" class="form-label fw-semibold small text-muted">Periode laporan</label>
                <input class="form-control" id="bulan" type="month" name="bulan" value="<?= admin_escape($month) ?>" required>
            </div>
            <div class="col-auto">
                <button class="btn btn-primary rounded-pill px-4 fw-semibold" type="submit">Tampilkan</button>
            </div>
        </form>
    </div>
</section>

<div class="row g-3 mb-4">
    <div class="col-md-6 col-xl-3">
        <div class="card card-green border-0 shadow-sm rounded-4 h-100">
            <div class="card-body p-4 d-flex justify-content-between align-items-start gap-2">
                <div>
                    <small class="text-muted fw-bold d-block">PENDAPATAN DARI SEWA LUNAS</small>
                    <div class="fs-4 fw-bold text-success mt-2"><?= admin_money($income) ?></div>
                    <small class="text-muted"><?= (int) $paidTransactions ?> transaksi lunas</small>
                </div>
                <div class="bg-white p-2 rounded-3 text-success shadow-xs">
                    <i class="bi bi-cash-stack fs-4"></i>
                </div>
            </div>
        </div>
    </div>
    <div class="col-md-6 col-xl-3">
        <div class="card card-yellow border-0 shadow-sm rounded-4 h-100">
            <div class="card-body p-4 d-flex justify-content-between align-items-start gap-2">
                <div>
                    <small class="text-muted fw-bold d-block">PENDAPATAN DENDA LUNAS</small>
                    <div class="fs-4 fw-bold text-warning-emphasis mt-2"><?= admin_money($fineIncome) ?></div>
                    <small class="text-muted"><?= (int) $paidFinesCount ?> denda lunas</small>
                </div>
                <div class="bg-white p-2 rounded-3 text-warning shadow-xs">
                    <i class="bi bi-alarm fs-4"></i>
                </div>
            </div>
        </div>
    </div>
    <div class="col-md-6 col-xl-3">
        <div class="card card-pink border-0 shadow-sm rounded-4 h-100">
            <div class="card-body p-4 d-flex justify-content-between align-items-start gap-2">
                <div>
                    <small class="text-muted fw-bold d-block">TOTAL PENGELUARAN</small>
                    <div class="fs-4 fw-bold text-danger mt-2"><?= admin_money($expensesTotal) ?></div>
                    <?php if ($branchId): ?>
                        <button class="btn btn-sm btn-outline-danger rounded-pill px-3 mt-2 bg-white" type="button" data-bs-toggle="modal" data-bs-target="#modalPengeluaran">
                            <i class="bi bi-plus-circle me-1"></i> Catat pengeluaran
                        </button>
                    <?php endif; ?>
                </div>
                <div class="bg-white p-2 rounded-3 text-danger shadow-xs">
                    <i class="bi bi-receipt fs-4"></i>
                </div>
            </div>
        </div>
    </div>
    <div class="col-md-6 col-xl-3">
        <div class="card card-blue border-0 shadow-sm rounded-4 h-100">
            <div class="card-body p-4 d-flex justify-content-between align-items-start gap-2">
                <div>
                    <small class="text-muted fw-bold d-block">PENDAPATAN BERSIH</small>
                    <div class="fs-4 fw-bold text-primary mt-2"><?= admin_money((float) $income + (float) $fineIncome - (float) $expensesTotal) ?></div>
                    <small class="text-muted">Periode <?= admin_escape($month) ?></small>
                </div>
                <div class="bg-white p-2 rounded-3 text-primary shadow-xs">
                    <i class="bi bi-graph-up-arrow fs-4"></i>
                </div>
            </div>
        </div>
    </div>
</div>

<section class="card border-0 shadow-sm rounded-4 mb-4">
    <div class="card-body p-4">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
            <div>
                <h2 class="h5 fw-bold mb-1">Rincian Pendapatan Penyewaan · <?= admin_escape($month) ?></h2>
                <small class="text-muted">Daftar pembayaran sewa berstatus lunas pada periode terpilih.</small>
            </div>
            <span class="badge bg-success-subtle text-success-emphasis rounded-pill px-3 py-2">
                <?= count($rentalIncome) ?> Transaksi
            </span>
        </div>

        <?php if (!$rentalIncome): ?>
            <p class="text-muted mb-0">Belum ada pembayaran sewa yang lunas pada periode ini.</p>
        <?php else: ?>
            <div class="row g-2 justify-content-end mb-3">
                <div class="col-6 col-md-3 col-lg-2">
                    <select class="form-select form-select-sm" id="filterMetodeSewa" aria-label="Filter metode pembayaran">
                        <option value="all">Semua metode</option>
                        <option value="cash">Cash</option>
                        <option value="qris">QRIS</option>
                        <option value="transfer">Transfer</option>
                    </select>
                </div>
                <div class="col-12 col-md-5 col-lg-4">
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-white border-end-0"><i class="bi bi-search text-muted"></i></span>
                        <input type="search" class="form-control border-start-0" id="cariSewaLunas" placeholder="Cari kode sewa, pelanggan, atau paket...">
                    </div>
                </div>
            </div>

            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0" id="tabelSewaLunas">
                    <thead class="table-light text-muted">
                        <tr>
                            <th>Waktu Bayar</th>
                            <th>Kode Sewa</th>
                            <th>Pelanggan</th>
                            <th>Paket</th>
                            <th>Metode</th>
                            <th class="text-end">Pendapatan</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rentalIncome as $rental):
                            $metodeRaw = strtolower(trim((string) ($rental['metode_pembayaran'] ?? '')));
                            $metodeBadge = match ($metodeRaw) {
                                'qris'     => 'bg-info-subtle text-info-emphasis',
                                'cash'     => 'bg-success-subtle text-success-emphasis',
                                'transfer' => 'bg-primary-subtle text-primary-emphasis',
                                default    => 'bg-secondary-subtle text-secondary-emphasis',
                            };
                            $searchStr = strtolower(
                                ($rental['id_sewa'] ?? '') . ' ' .
                                ($rental['nama_pelanggan'] ?? '') . ' ' .
                                ($rental['nama_paket'] ?? '') . ' ' .
                                $metodeRaw
                            );
                        ?>
                            <tr class="sewa-lunas-row"
                                data-metode="<?= admin_escape($metodeRaw) ?>"
                                data-search="<?= admin_escape($searchStr) ?>">
                                <td class="text-nowrap"><?= admin_escape(admin_format_datetime($rental['waktu_bayar'])) ?></td>
                                <td class="text-nowrap fw-bold text-primary"><?= admin_escape($rental['id_sewa']) ?></td>
                                <td class="fw-semibold text-dark"><?= admin_escape($rental['nama_pelanggan']) ?></td>
                                <td><?= admin_escape($rental['nama_paket']) ?></td>
                                <td class="text-nowrap">
                                    <span class="badge <?= $metodeBadge ?> rounded-pill px-3 py-1">
                                        <?= admin_escape(strtoupper($rental['metode_pembayaran'])) ?>
                                    </span>
                                </td>
                                <td class="text-end text-nowrap fw-bold text-success"><?= admin_money($rental['total_tagihan']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <tr id="emptySewaLunas" class="d-none">
                            <td colspan="6" class="text-center text-muted py-4">Tidak ada transaksi yang cocok dengan filter pencarian.</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3 pt-2">
                <small class="text-muted" id="infoSewaLunas"></small>
                <ul class="pagination pagination-sm mb-0" id="pagingSewaLunas"></ul>
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="card border-0 shadow-sm rounded-4 mb-4">
    <div class="card-body p-4">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
            <div>
                <h2 class="h5 fw-bold mb-1">Rincian Denda Lunas · <?= admin_escape($month) ?></h2>
                <small class="text-muted">Denda belum dibayar tidak dihitung sebagai pendapatan.</small>
            </div>
            <span class="badge bg-warning-subtle text-warning-emphasis rounded-pill px-3 py-2">
                <?= count($paidFines) ?> Denda
            </span>
        </div>

        <?php if (!$paidFines): ?>
            <p class="text-muted mb-0">Belum ada denda yang dibayar pada periode ini. Denda belum dibayar tidak dihitung sebagai pendapatan.</p>
        <?php else: ?>
            <div class="row g-2 justify-content-end mb-3">
                <div class="col-12 col-md-5 col-lg-4">
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-white border-end-0"><i class="bi bi-search text-muted"></i></span>
                        <input type="search" class="form-control border-start-0" id="cariDendaLunas" placeholder="Cari kode sewa, pelanggan, atau pencatat...">
                    </div>
                </div>
            </div>

            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0" id="tabelDendaLunas">
                    <thead class="table-light text-muted">
                        <tr>
                            <th>Waktu Bayar</th>
                            <th>Kode Sewa</th>
                            <th>Pelanggan</th>
                            <th>Keterlambatan</th>
                            <th>Pencatat Pembayaran</th>
                            <th class="text-end">Jumlah</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($paidFines as $fine):
                            $pencatat = $fine['pencatat_bayar'] ?: 'Tidak tercatat';
                            $searchFine = strtolower(
                                ($fine['id_sewa'] ?? '') . ' ' .
                                ($fine['nama_pelanggan'] ?? '') . ' ' .
                                $pencatat
                            );
                        ?>
                            <tr class="denda-lunas-row" data-search="<?= admin_escape($searchFine) ?>">
                                <td class="text-nowrap"><?= admin_escape(admin_format_datetime($fine['waktu_bayar'])) ?></td>
                                <td class="text-nowrap fw-bold text-primary"><?= admin_escape($fine['id_sewa']) ?></td>
                                <td class="fw-semibold text-dark"><?= admin_escape($fine['nama_pelanggan']) ?></td>
                                <td class="text-nowrap">
                                    <span class="badge bg-danger-subtle text-danger-emphasis rounded-pill px-3 py-1">
                                        <?= (int) $fine['keterlambatan_jam'] ?> jam
                                    </span>
                                </td>
                                <td><?= admin_escape($pencatat) ?></td>
                                <td class="text-end text-nowrap fw-bold text-success"><?= admin_money($fine['total_denda']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <tr id="emptyDendaLunas" class="d-none">
                            <td colspan="6" class="text-center text-muted py-4">Tidak ada denda lunas yang cocok dengan pencarian.</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3 pt-2">
                <small class="text-muted" id="infoDendaLunas"></small>
                <ul class="pagination pagination-sm mb-0" id="pagingDendaLunas"></ul>
            </div>
        <?php endif; ?>
    </div>
</section>

<!-- 3. RINCIAN PENGELUARAN -->
<section class="card border-0 shadow-sm rounded-4">
    <div class="card-body p-4">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3">
            <div>
                <h2 class="h5 fw-bold mb-1">Rincian Pengeluaran · <?= admin_escape($month) ?></h2>
                <small class="text-muted">Daftar biaya operasional yang dicatat pada periode terpilih.</small>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <span class="badge bg-danger-subtle text-danger-emphasis rounded-pill px-3 py-2">
                    <?= count($expenses) ?> Pengeluaran
                </span>
                <?php if ($branchId): ?>
                    <button class="btn btn-sm btn-primary rounded-pill px-3 fw-semibold" type="button" data-bs-toggle="modal" data-bs-target="#modalPengeluaran">
                        <i class="bi bi-plus-circle me-1"></i> Catat pengeluaran
                    </button>
                <?php endif; ?>
            </div>
        </div>

        <?php if (!$expenses): ?>
            <p class="text-muted mb-0">Tidak ada pengeluaran pada periode ini.</p>
        <?php else: ?>
            <div class="row g-2 justify-content-end mb-3">
                <div class="col-6 col-md-3 col-lg-2">
                    <select class="form-select form-select-sm" id="filterKategoriPengeluaran" aria-label="Filter kategori pengeluaran">
                        <option value="all">Semua kategori</option>
                        <?php foreach ($expenseCategories as $cat): ?>
                            <option value="<?= admin_escape(strtolower($cat)) ?>"><?= admin_escape($cat) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12 col-md-5 col-lg-4">
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-white border-end-0"><i class="bi bi-search text-muted"></i></span>
                        <input type="search" class="form-control border-start-0" id="cariPengeluaran" placeholder="Cari kategori, keterangan, atau pencatat...">
                    </div>
                </div>
            </div>

            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0" id="tabelPengeluaran">
                    <thead class="table-light text-muted">
                        <tr>
                            <th>Tanggal</th>
                            <th>Kategori</th>
                            <th>Keterangan</th>
                            <th>Pencatat</th>
                            <th class="text-end">Jumlah</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($expenses as $expense):
                            $katRaw = strtolower(trim((string) ($expense['kategori'] ?? '')));
                            $searchExp = strtolower(
                                ($expense['tanggal'] ?? '') . ' ' .
                                ($expense['kategori'] ?? '') . ' ' .
                                ($expense['keterangan'] ?? '') . ' ' .
                                ($expense['pencatat'] ?? '')
                            );
                        ?>
                            <tr class="pengeluaran-row"
                                data-kategori="<?= admin_escape($katRaw) ?>"
                                data-search="<?= admin_escape($searchExp) ?>">
                                <td class="text-nowrap"><?= admin_escape($expense['tanggal']) ?></td>
                                <td class="text-nowrap">
                                    <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill px-3 py-1">
                                        <?= admin_escape($expense['kategori']) ?>
                                    </span>
                                </td>
                                <td><?= admin_escape($expense['keterangan'] ?: '-') ?></td>
                                <td><?= admin_escape($expense['pencatat']) ?></td>
                                <td class="text-end text-nowrap fw-bold text-danger"><?= admin_money($expense['jumlah_biaya']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <tr id="emptyPengeluaran" class="d-none">
                            <td colspan="5" class="text-center text-muted py-4">Tidak ada pengeluaran yang cocok dengan filter pencarian.</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3 pt-2">
                <small class="text-muted" id="infoPengeluaran"></small>
                <ul class="pagination pagination-sm mb-0" id="pagingPengeluaran"></ul>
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
                    <div class="modal-header border-0 pb-0">
                        <h2 class="modal-title h5 fw-bold" id="judulModalPengeluaran">Catat pengeluaran</h2>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="modal-body">
                        <?= csrf_field() ?>
                        <div class="mb-3">
                            <label for="kategori" class="form-label fw-semibold small text-muted">Kategori</label>
                            <input class="form-control" id="kategori" name="kategori" maxlength="100" required placeholder="Contoh: Listrik">
                        </div>
                        <div class="mb-3">
                            <label for="jumlah_biaya" class="form-label fw-semibold small text-muted">Jumlah (Rp)</label>
                            <input class="form-control" id="jumlah_biaya" name="jumlah_biaya" type="number" min="0.01" max="9999999999.99" step="0.01" required>
                        </div>
                        <div class="mb-3">
                            <label for="tanggal" class="form-label fw-semibold small text-muted">Tanggal</label>
                            <input class="form-control" id="tanggal" name="tanggal" type="date" value="<?= admin_escape($month === date('Y-m') ? date('Y-m-d') : $startDate) ?>" required>
                        </div>
                        <div>
                            <label for="keterangan" class="form-label fw-semibold small text-muted">Keterangan (opsional)</label>
                            <textarea class="form-control" id="keterangan" name="keterangan" rows="3" maxlength="2000"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer border-0 pt-0">
                        <button type="button" class="btn btn-light rounded-pill px-3" data-bs-dismiss="modal">Batal</button>
                        <button class="btn btn-primary rounded-pill px-4" type="submit">Simpan pengeluaran</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php endif; ?>

<script>
    document.addEventListener('DOMContentLoaded', () => {
        function createPageItem(label, targetPage, onSelect, disabled = false, active = false) {
            const li = document.createElement('li');
            li.className = 'page-item' + (disabled ? ' disabled' : '') + (active ? ' active' : '');
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'page-link';
            btn.textContent = label;
            if (!disabled && !active && targetPage !== null) {
                btn.addEventListener('click', () => onSelect(targetPage));
            }
            li.appendChild(btn);
            return li;
        }

        function renderPaginationControls(pagingEl, currentPage, totalPages, onSelect) {
            pagingEl.innerHTML = '';
            if (totalPages <= 1) return;

            pagingEl.appendChild(createPageItem('«', currentPage - 1, onSelect, currentPage === 1));

            const startPage = Math.max(1, currentPage - 2);
            const endPage = Math.min(totalPages, currentPage + 2);

            if (startPage > 1) {
                pagingEl.appendChild(createPageItem('1', 1, onSelect, false, currentPage === 1));
                if (startPage > 2) {
                    pagingEl.appendChild(createPageItem('...', null, onSelect, true));
                }
            }

            for (let p = startPage; p <= endPage; p++) {
                pagingEl.appendChild(createPageItem(String(p), p, onSelect, false, p === currentPage));
            }

            if (endPage < totalPages) {
                if (endPage < totalPages - 1) {
                    pagingEl.appendChild(createPageItem('...', null, onSelect, true));
                }
                pagingEl.appendChild(createPageItem(String(totalPages), totalPages, onSelect, false, currentPage === totalPages));
            }

            pagingEl.appendChild(createPageItem('»', currentPage + 1, onSelect, currentPage === totalPages));
        }

        function setupFilteredTable({
            rowSelector,
            searchId,
            selectId = null,
            dataAttr = null,
            emptyId,
            infoId,
            pagingId,
            itemLabel = 'data',
            perPage = 5
        }) {
            const allRows = Array.from(document.querySelectorAll(rowSelector));
            const searchEl = document.getElementById(searchId);
            const selectEl = selectId ? document.getElementById(selectId) : null;
            const emptyEl = document.getElementById(emptyId);
            const infoEl = document.getElementById(infoId);
            const pagingEl = document.getElementById(pagingId);
            if (!allRows.length || !infoEl || !pagingEl) return;

            let currentPage = 1;

            function render() {
                const q = (searchEl?.value || '').trim().toLowerCase();
                const filterVal = selectEl ? (selectEl.value || 'all').toLowerCase() : 'all';

                const filtered = allRows.filter(tr => {
                    const matchFilter = filterVal === 'all' || !dataAttr || (tr.dataset[dataAttr] || '') === filterVal;
                    const matchSearch = !q || (tr.dataset.search || '').includes(q);
                    return matchFilter && matchSearch;
                });

                const totalItems = filtered.length;
                const totalPages = Math.max(1, Math.ceil(totalItems / perPage));
                if (currentPage > totalPages) currentPage = totalPages;

                const startIdx = (currentPage - 1) * perPage;
                const endIdx = startIdx + perPage;

                allRows.forEach(tr => tr.classList.add('d-none'));
                filtered.slice(startIdx, endIdx).forEach(tr => tr.classList.remove('d-none'));

                if (emptyEl) {
                    emptyEl.classList.toggle('d-none', totalItems > 0);
                }

                infoEl.textContent = totalItems === 0
                    ? `Menampilkan 0 ${itemLabel}`
                    : `Menampilkan ${startIdx + 1}–${Math.min(endIdx, totalItems)} dari ${totalItems} ${itemLabel}`;

                renderPaginationControls(pagingEl, currentPage, totalPages, (page) => {
                    currentPage = page;
                    render();
                });
            }

            searchEl?.addEventListener('input', () => {
                currentPage = 1;
                render();
            });

            selectEl?.addEventListener('change', () => {
                currentPage = 1;
                render();
            });

            render();
        }

        setupFilteredTable({
            rowSelector: '#tabelSewaLunas tbody tr.sewa-lunas-row',
            searchId: 'cariSewaLunas',
            selectId: 'filterMetodeSewa',
            dataAttr: 'metode',
            emptyId: 'emptySewaLunas',
            infoId: 'infoSewaLunas',
            pagingId: 'pagingSewaLunas',
            itemLabel: 'transaksi',
            perPage: 5
        });

        setupFilteredTable({
            rowSelector: '#tabelDendaLunas tbody tr.denda-lunas-row',
            searchId: 'cariDendaLunas',
            emptyId: 'emptyDendaLunas',
            infoId: 'infoDendaLunas',
            pagingId: 'pagingDendaLunas',
            itemLabel: 'denda',
            perPage: 5
        });

        setupFilteredTable({
            rowSelector: '#tabelPengeluaran tbody tr.pengeluaran-row',
            searchId: 'cariPengeluaran',
            selectId: 'filterKategoriPengeluaran',
            dataAttr: 'kategori',
            emptyId: 'emptyPengeluaran',
            infoId: 'infoPengeluaran',
            pagingId: 'pagingPengeluaran',
            itemLabel: 'pengeluaran',
            perPage: 5
        });
    });
</script>
<?php admin_page_footer(); ?>