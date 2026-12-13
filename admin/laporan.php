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

            if ($category === '' || mb_strlen($category) > 100) {
                admin_flash('Kategori wajib diisi dan maksimal 100 karakter.');
            } elseif ($amount === false || $amount <= 0 || $amount > 9999999999.99) {
                admin_flash('Jumlah pengeluaran harus lebih dari Rp 0 dan tidak melebihi batas.');
            } elseif (mb_strlen($description) > 2000) {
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
$incomeByMethod = [
    'transfer' => ['total' => 0, 'count' => 0],
    'qris' => ['total' => 0, 'count' => 0],
    'cash' => ['total' => 0, 'count' => 0],
];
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

    $methodQuery = $pdo->prepare(
        "SELECT p.metode_pembayaran, COALESCE(SUM(p.total_tagihan), 0) AS total, COUNT(*) AS jumlah
           FROM pembayaran p
           JOIN penyewaan s ON s.id_sewa = p.id_sewa
          WHERE s.id_cabang = :branch
            AND p.status_bayar = 'lunas'
            AND p.waktu_bayar >= CAST(:start AS date)
            AND p.waktu_bayar < CAST(:end AS date)
            AND p.metode_pembayaran IN ('transfer', 'qris', 'cash')
          GROUP BY p.metode_pembayaran"
    );
    $methodQuery->execute(['branch' => $branchId, 'start' => $startDate, 'end' => $endDate]);
    foreach ($methodQuery->fetchAll() as $method) {
        $key = (string) $method['metode_pembayaran'];
        if (isset($incomeByMethod[$key])) {
            $incomeByMethod[$key] = [
                'total' => (float) $method['total'],
                'count' => (int) $method['jumlah'],
            ];
        }
    }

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
<style>
    .laporan-stat-label {
        font-size: 0.72rem;
        letter-spacing: 0.02em;
        line-height: 1.3;
    }

    .laporan-stat-value {
        font-size: clamp(1.15rem, 4.4vw, 1.5rem);
        line-height: 1.25;
    }

    .laporan-card-selaras {
        border-left-width: 4px !important;
        border-left-style: solid !important;
    }

    .laporan-card-selaras.tone-hijau {
        border-left-color: #16a34a !important;
        background: linear-gradient(180deg, rgba(22, 163, 74, 0.08) 0%, #ffffff 52%) !important;
    }

    .laporan-card-selaras.tone-kuning {
        border-left-color: #d97706 !important;
        background: linear-gradient(180deg, rgba(245, 158, 11, 0.08) 0%, #ffffff 52%) !important;
    }

    .laporan-card-selaras.tone-merah {
        border-left-color: #dc2626 !important;
        background: linear-gradient(180deg, rgba(220, 38, 38, 0.08) 0%, #ffffff 52%) !important;
    }

    .laporan-card-selaras.tone-biru {
        border-left-color: #0d6efd !important;
        background: linear-gradient(180deg, rgba(13, 110, 253, 0.08) 0%, #ffffff 52%) !important;
    }

    .laporan-metode-card {
        border-left-width: 4px !important;
        border-left-style: solid !important;
        transition: border-color .15s ease, box-shadow .15s ease;
    }

    .laporan-metode-card.tone-biru {
        border-left-color: #0d6efd !important;
        background: linear-gradient(180deg, rgba(13, 110, 253, 0.05) 0%, #ffffff 55%) !important;
    }

    .laporan-metode-card.tone-info {
        border-left-color: #0284c7 !important;
        background: linear-gradient(180deg, rgba(2, 132, 199, 0.06) 0%, #ffffff 55%) !important;
    }

    .laporan-metode-card.tone-hijau {
        border-left-color: #16a34a !important;
        background: linear-gradient(180deg, rgba(22, 163, 74, 0.06) 0%, #ffffff 55%) !important;
    }

    @media (max-width: 575.98px) {
        .laporan-stat-label {
            font-size: 0.66rem;
        }

        .btn-catat-pengeluaran {
            font-size: 0.72rem;
            padding: 0.25rem 0.65rem;
        }
    }

    .laporan-mobile-card {
        border-left-width: 4px !important;
        border-left-style: solid !important;
        transition: border-color .15s ease, box-shadow .15s ease;
    }

    .laporan-mobile-card.tone-hijau {
        border-left-color: #16a34a !important;
        background: linear-gradient(180deg, rgba(22, 163, 74, 0.05) 0%, #ffffff 42%) !important;
    }

    .laporan-mobile-card.tone-kuning {
        border-left-color: #d97706 !important;
        background: linear-gradient(180deg, rgba(245, 158, 11, 0.05) 0%, #ffffff 42%) !important;
    }

    .laporan-mobile-card.tone-merah {
        border-left-color: #dc2626 !important;
        background: linear-gradient(180deg, rgba(220, 38, 38, 0.05) 0%, #ffffff 42%) !important;
    }
</style>

<?php if ($branchError): ?>
    <div class="alert alert-warning rounded-4"><?= admin_escape($branchError) ?></div>
<?php endif; ?>

<section class="card border-0 shadow-sm rounded-4 mb-4">
    <div class="card-body p-3 p-md-4">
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

<div class="row g-2 g-md-3 mb-4">
    <div class="col-6 col-xl-3">
        <div class="card card-green laporan-card-selaras tone-hijau border-0 shadow-sm rounded-4 h-100">
            <div class="card-body p-3 p-md-4 d-flex flex-column justify-content-between">
                <div>
                    <small class="text-muted fw-bold d-block laporan-stat-label">PENDAPATAN DARI SEWA LUNAS</small>
                    <div class="fw-bold text-success mt-2 laporan-stat-value"><?= admin_money($income) ?></div>
                </div>
                <small class="text-muted d-block mt-1"><?= (int) $paidTransactions ?> transaksi lunas</small>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="card card-yellow laporan-card-selaras tone-kuning border-0 shadow-sm rounded-4 h-100">
            <div class="card-body p-3 p-md-4 d-flex flex-column justify-content-between">
                <div>
                    <small class="text-muted fw-bold d-block laporan-stat-label">PENDAPATAN DENDA LUNAS</small>
                    <div class="fw-bold text-warning-emphasis mt-2 laporan-stat-value"><?= admin_money($fineIncome) ?></div>
                </div>
                <small class="text-muted d-block mt-1"><?= (int) $paidFinesCount ?> denda lunas</small>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="card card-pink laporan-card-selaras tone-merah border-0 shadow-sm rounded-4 h-100">
            <div class="card-body p-3 p-md-4 d-flex flex-column justify-content-between">
                <div>
                    <small class="text-muted fw-bold d-block laporan-stat-label">TOTAL PENGELUARAN</small>
                    <div class="fw-bold text-danger mt-2 laporan-stat-value"><?= admin_money($expensesTotal) ?></div>
                </div>
                <?php if ($branchId): ?>
                    <div class="mt-2">
                        <button class="btn btn-sm btn-outline-danger rounded-pill px-3 bg-white btn-catat-pengeluaran" type="button" data-bs-toggle="modal" data-bs-target="#modalPengeluaran">
                            <i class="bi bi-plus-circle me-1"></i> Catat pengeluaran
                        </button>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="card card-blue laporan-card-selaras tone-biru border-0 shadow-sm rounded-4 h-100">
            <div class="card-body p-3 p-md-4 d-flex flex-column justify-content-between">
                <div>
                    <small class="text-muted fw-bold d-block laporan-stat-label">PENDAPATAN BERSIH</small>
                    <div class="fw-bold text-primary mt-2 laporan-stat-value"><?= admin_money((float) $income + (float) $fineIncome - (float) $expensesTotal) ?></div>
                </div>
                <small class="text-muted d-block mt-1">Periode <?= admin_escape($month) ?></small>
            </div>
        </div>
    </div>
</div>

<section class="card border-0 shadow-sm rounded-4 mb-4">
    <div class="card-body p-3 p-md-4">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
            <div>
                <h2 class="h5 fw-bold mb-1">Omzet per Metode Pembayaran</h2>
                <small class="text-muted">Pendapatan sewa lunas pada periode <?= admin_escape($month) ?>.</small>
            </div>
            <span class="badge bg-primary-subtle text-primary-emphasis rounded-pill px-3 py-2">
                <?= (int) $paidTransactions ?> transaksi
            </span>
        </div>
        <div class="row g-3">
            <?php foreach ([[
                'key' => 'transfer',
                'label' => 'Transfer',
                'icon' => 'bi-bank',
                'class' => 'text-primary',
                'bg' => 'bg-primary-subtle',
                'tone' => 'tone-biru',
            ], [
                'key' => 'qris',
                'label' => 'QRIS',
                'icon' => 'bi-qr-code-scan',
                'class' => 'text-info-emphasis',
                'bg' => 'bg-info-subtle',
                'tone' => 'tone-info',
            ], [
                'key' => 'cash',
                'label' => 'Tunai',
                'icon' => 'bi-cash-stack',
                'class' => 'text-success',
                'bg' => 'bg-success-subtle',
                'tone' => 'tone-hijau',
            ]] as $method): ?>
                <?php $summary = $incomeByMethod[$method['key']]; ?>
                <div class="col-12 col-md-4">
                    <article class="laporan-metode-card <?= $method['tone'] ?> border rounded-4 p-3 h-100">
                        <div class="d-flex align-items-center gap-3">
                            <span class="<?= $method['bg'] ?> <?= $method['class'] ?> rounded-circle d-inline-flex align-items-center justify-content-center" style="width:44px;height:44px;">
                                <i class="bi <?= $method['icon'] ?> fs-5" aria-hidden="true"></i>
                            </span>
                            <div class="min-w-0">
                                <small class="text-muted fw-bold d-block"><?= $method['label'] ?></small>
                                <strong class="d-block fs-5 tnum"><?= admin_escape(admin_money($summary['total'])) ?></strong>
                                <small class="text-muted"><?= (int) $summary['count'] ?> transaksi lunas</small>
                            </div>
                        </div>
                    </article>
                </div>
            <?php endforeach; ?>
        </div>
        <?php
        $methodTotal = array_sum(array_column($incomeByMethod, 'total'));
        $methodCount = array_sum(array_column($incomeByMethod, 'count'));
        ?>
        <?php if ((float) $methodTotal !== (float) $income || (int) $methodCount !== (int) $paidTransactions): ?>
            <div class="alert alert-warning rounded-3 mb-0 mt-3" role="alert">
                Ada transaksi lunas dengan metode pembayaran lain. Nilai tersebut tetap tercantum pada rincian pendapatan.
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="card border-0 shadow-sm rounded-4 mb-4">
    <div class="card-body p-3 p-md-4">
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
                <div class="col-12 col-md-3 col-lg-2">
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

            <?php
            $preparedRentals = [];
            foreach ($rentalIncome as $rental) {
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
                $preparedRentals[] = [
                    'raw'         => $rental,
                    'metodeRaw'   => $metodeRaw,
                    'metodeBadge' => $metodeBadge,
                    'search'      => $searchStr,
                ];
            }
            ?>

            <div class="d-md-none d-flex flex-column gap-3" id="listSewaLunasMobile">
                <?php foreach ($preparedRentals as $item):
                    $rental = $item['raw'];
                ?>
                    <article class="laporan-mobile-card tone-hijau sewa-lunas-card border rounded-4 p-3 bg-white shadow-sm"
                        data-metode="<?= admin_escape($item['metodeRaw']) ?>"
                        data-search="<?= admin_escape($item['search']) ?>">
                        <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                            <span class="fw-bold text-primary"><?= admin_escape($rental['id_sewa']) ?></span>
                            <span class="badge <?= $item['metodeBadge'] ?> rounded-pill px-3 py-1 flex-shrink-0">
                                <?= admin_escape(strtoupper($rental['metode_pembayaran'])) ?>
                            </span>
                        </div>

                        <div class="mb-2">
                            <div class="fw-bold text-dark fs-6 lh-sm"><?= admin_escape($rental['nama_pelanggan']) ?></div>
                            <small class="text-muted d-block mt-1">
                                <i class="bi bi-controller me-1"></i><?= admin_escape($rental['nama_paket']) ?>
                            </small>
                        </div>

                        <div class="row g-2 pt-2 mt-2 border-top align-items-start">
                            <div class="col-6">
                                <small class="text-muted d-block">Pendapatan</small>
                                <div class="fw-bold text-success fs-6 lh-sm my-1"><?= admin_money($rental['total_tagihan']) ?></div>
                            </div>
                            <div class="col-6 text-end">
                                <small class="text-muted d-block">Waktu Bayar</small>
                                <small class="text-dark fw-semibold d-block my-1"><?= admin_escape(admin_format_datetime($rental['waktu_bayar'])) ?></small>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
                <div id="emptySewaLunasCard" class="text-center text-muted py-4 border rounded-4 bg-light d-none">
                    Tidak ada transaksi yang cocok dengan filter pencarian.
                </div>
            </div>

            <div class="table-responsive d-none d-md-block">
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
                        <?php foreach ($preparedRentals as $item):
                            $rental = $item['raw'];
                        ?>
                            <tr class="sewa-lunas-row"
                                data-metode="<?= admin_escape($item['metodeRaw']) ?>"
                                data-search="<?= admin_escape($item['search']) ?>">
                                <td class="text-nowrap"><?= admin_escape(admin_format_datetime($rental['waktu_bayar'])) ?></td>
                                <td class="text-nowrap fw-bold text-primary"><?= admin_escape($rental['id_sewa']) ?></td>
                                <td class="fw-semibold text-dark"><?= admin_escape($rental['nama_pelanggan']) ?></td>
                                <td><?= admin_escape($rental['nama_paket']) ?></td>
                                <td class="text-nowrap">
                                    <span class="badge <?= $item['metodeBadge'] ?> rounded-pill px-3 py-1">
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
    <div class="card-body p-3 p-md-4">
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

            <?php
            $preparedFines = [];
            foreach ($paidFines as $fine) {
                $pencatat = $fine['pencatat_bayar'] ?: 'Tidak tercatat';
                $searchFine = strtolower(
                    ($fine['id_sewa'] ?? '') . ' ' .
                        ($fine['nama_pelanggan'] ?? '') . ' ' .
                        $pencatat
                );
                $preparedFines[] = [
                    'raw'      => $fine,
                    'pencatat' => $pencatat,
                    'search'   => $searchFine,
                ];
            }
            ?>

            <!-- TAMPILAN MOBILE: KARTU VERTIKAL -->
            <div class="d-md-none d-flex flex-column gap-3" id="listDendaLunasMobile">
                <?php foreach ($preparedFines as $item):
                    $fine = $item['raw'];
                ?>
                    <article class="laporan-mobile-card tone-kuning denda-lunas-card border rounded-4 p-3 bg-white shadow-sm"
                        data-search="<?= admin_escape($item['search']) ?>">
                        <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                            <span class="fw-bold text-primary"><?= admin_escape($fine['id_sewa']) ?></span>
                            <span class="badge bg-danger-subtle text-danger-emphasis rounded-pill px-3 py-1 flex-shrink-0">
                                <?= (int) $fine['keterlambatan_jam'] ?> jam
                            </span>
                        </div>

                        <div class="mb-2">
                            <div class="fw-bold text-dark fs-6 lh-sm"><?= admin_escape($fine['nama_pelanggan']) ?></div>
                            <small class="text-muted d-block mt-1">
                                <i class="bi bi-person-check me-1"></i>Pencatat: <?= admin_escape($item['pencatat']) ?>
                            </small>
                        </div>

                        <div class="row g-2 pt-2 mt-2 border-top align-items-start">
                            <div class="col-6">
                                <small class="text-muted d-block">Jumlah Denda</small>
                                <div class="fw-bold text-success fs-6 lh-sm my-1"><?= admin_money($fine['total_denda']) ?></div>
                            </div>
                            <div class="col-6 text-end">
                                <small class="text-muted d-block">Waktu Bayar</small>
                                <small class="text-dark fw-semibold d-block my-1"><?= admin_escape(admin_format_datetime($fine['waktu_bayar'])) ?></small>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
                <div id="emptyDendaLunasCard" class="text-center text-muted py-4 border rounded-4 bg-light d-none">
                    Tidak ada denda lunas yang cocok dengan pencarian.
                </div>
            </div>

            <div class="table-responsive d-none d-md-block">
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
                        <?php foreach ($preparedFines as $item):
                            $fine = $item['raw'];
                        ?>
                            <tr class="denda-lunas-row" data-search="<?= admin_escape($item['search']) ?>">
                                <td class="text-nowrap"><?= admin_escape(admin_format_datetime($fine['waktu_bayar'])) ?></td>
                                <td class="text-nowrap fw-bold text-primary"><?= admin_escape($fine['id_sewa']) ?></td>
                                <td class="fw-semibold text-dark"><?= admin_escape($fine['nama_pelanggan']) ?></td>
                                <td class="text-nowrap">
                                    <span class="badge bg-danger-subtle text-danger-emphasis rounded-pill px-3 py-1">
                                        <?= (int) $fine['keterlambatan_jam'] ?> jam
                                    </span>
                                </td>
                                <td><?= admin_escape($item['pencatat']) ?></td>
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

<section class="card border-0 shadow-sm rounded-4">
    <div class="card-body p-3 p-md-4">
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
                <div class="col-12 col-md-3 col-lg-2">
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

            <?php
            $preparedExpenses = [];
            foreach ($expenses as $expense) {
                $katRaw = strtolower(trim((string) ($expense['kategori'] ?? '')));
                $searchExp = strtolower(
                    ($expense['tanggal'] ?? '') . ' ' .
                        ($expense['kategori'] ?? '') . ' ' .
                        ($expense['keterangan'] ?? '') . ' ' .
                        ($expense['pencatat'] ?? '')
                );
                $preparedExpenses[] = [
                    'raw'    => $expense,
                    'katRaw' => $katRaw,
                    'search' => $searchExp,
                ];
            }
            ?>

            <div class="d-md-none d-flex flex-column gap-3" id="listPengeluaranMobile">
                <?php foreach ($preparedExpenses as $item):
                    $expense = $item['raw'];
                ?>
                    <article class="laporan-mobile-card tone-merah pengeluaran-card border rounded-4 p-3 bg-white shadow-sm"
                        data-kategori="<?= admin_escape($item['katRaw']) ?>"
                        data-search="<?= admin_escape($item['search']) ?>">
                        <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                            <span class="badge bg-secondary-subtle text-secondary-emphasis rounded-pill px-3 py-1">
                                <?= admin_escape($expense['kategori']) ?>
                            </span>
                            <small class="text-muted flex-shrink-0">
                                <i class="bi bi-calendar3 me-1"></i><?= admin_escape($expense['tanggal']) ?>
                            </small>
                        </div>

                        <div class="mb-2">
                            <div class="fw-semibold text-dark fs-6 lh-sm"><?= admin_escape($expense['keterangan'] ?: '-') ?></div>
                            <small class="text-muted d-block mt-1">
                                <i class="bi bi-person me-1"></i>Dicatat oleh: <?= admin_escape($expense['pencatat']) ?>
                            </small>
                        </div>

                        <div class="pt-2 mt-2 border-top d-flex justify-content-between align-items-center">
                            <small class="text-muted">Jumlah Pengeluaran</small>
                            <div class="fw-bold text-danger fs-6"><?= admin_money($expense['jumlah_biaya']) ?></div>
                        </div>
                    </article>
                <?php endforeach; ?>
                <div id="emptyPengeluaranCard" class="text-center text-muted py-4 border rounded-4 bg-light d-none">
                    Tidak ada pengeluaran yang cocok dengan filter pencarian.
                </div>
            </div>

            <!-- TAMPILAN DESKTOP / TABLET: TABEL -->
            <div class="table-responsive d-none d-md-block">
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
                        <?php foreach ($preparedExpenses as $item):
                            $expense = $item['raw'];
                        ?>
                            <tr class="pengeluaran-row"
                                data-kategori="<?= admin_escape($item['katRaw']) ?>"
                                data-search="<?= admin_escape($item['search']) ?>">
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
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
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

        function setupDualFilteredList({
            rowSelector,
            cardSelector,
            searchId,
            selectId = null,
            dataAttr = null,
            emptyRowId,
            emptyCardId,
            infoId,
            pagingId,
            itemLabel = 'data',
            desktopPerPage = 5,
            mobilePerPage = 2,
            mobileBreakpoint = 768
        }) {
            const allRows = Array.from(document.querySelectorAll(rowSelector));
            const allCards = Array.from(document.querySelectorAll(cardSelector));
            const searchEl = document.getElementById(searchId);
            const selectEl = selectId ? document.getElementById(selectId) : null;
            const emptyRowEl = document.getElementById(emptyRowId);
            const emptyCardEl = document.getElementById(emptyCardId);
            const infoEl = document.getElementById(infoId);
            const pagingEl = document.getElementById(pagingId);

            if ((!allRows.length && !allCards.length) || !infoEl || !pagingEl) return;

            let currentPage = 1;
            const getPerPage = () => (window.innerWidth < mobileBreakpoint ? mobilePerPage : desktopPerPage);

            function matchesFilter(el, q, filterVal) {
                const matchFilter = filterVal === 'all' || !dataAttr || (el.dataset[dataAttr] || '') === filterVal;
                const matchSearch = !q || (el.dataset.search || '').includes(q);
                return matchFilter && matchSearch;
            }

            function render() {
                const perPage = getPerPage();
                const q = (searchEl?.value || '').trim().toLowerCase();
                const filterVal = selectEl ? (selectEl.value || 'all').toLowerCase() : 'all';

                const filteredRows = allRows.filter(tr => matchesFilter(tr, q, filterVal));
                const filteredCards = allCards.filter(card => matchesFilter(card, q, filterVal));

                const totalItems = Math.max(filteredRows.length, filteredCards.length);
                const totalPages = Math.max(1, Math.ceil(totalItems / perPage));
                if (currentPage > totalPages) currentPage = totalPages;

                const startIdx = (currentPage - 1) * perPage;
                const endIdx = startIdx + perPage;

                allRows.forEach(tr => tr.classList.add('d-none'));
                filteredRows.slice(startIdx, endIdx).forEach(tr => tr.classList.remove('d-none'));

                allCards.forEach(card => card.classList.add('d-none'));
                filteredCards.slice(startIdx, endIdx).forEach(card => card.classList.remove('d-none'));

                if (emptyRowEl) {
                    emptyRowEl.classList.toggle('d-none', totalItems > 0);
                }
                if (emptyCardEl) {
                    emptyCardEl.classList.toggle('d-none', totalItems > 0);
                }

                infoEl.textContent = totalItems === 0 ?
                    `Menampilkan 0 ${itemLabel}` :
                    `Menampilkan ${startIdx + 1}–${Math.min(endIdx, totalItems)} dari ${totalItems} ${itemLabel}`;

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

            let lastIsMobile = window.innerWidth < mobileBreakpoint;
            window.addEventListener('resize', () => {
                const isMobile = window.innerWidth < mobileBreakpoint;
                if (isMobile !== lastIsMobile) {
                    lastIsMobile = isMobile;
                    currentPage = 1;
                    render();
                }
            });

            render();
        }

        setupDualFilteredList({
            rowSelector: '#tabelSewaLunas tbody tr.sewa-lunas-row',
            cardSelector: '#listSewaLunasMobile article.sewa-lunas-card',
            searchId: 'cariSewaLunas',
            selectId: 'filterMetodeSewa',
            dataAttr: 'metode',
            emptyRowId: 'emptySewaLunas',
            emptyCardId: 'emptySewaLunasCard',
            infoId: 'infoSewaLunas',
            pagingId: 'pagingSewaLunas',
            itemLabel: 'transaksi',
            desktopPerPage: 5,
            mobilePerPage: 2
        });

        setupDualFilteredList({
            rowSelector: '#tabelDendaLunas tbody tr.denda-lunas-row',
            cardSelector: '#listDendaLunasMobile article.denda-lunas-card',
            searchId: 'cariDendaLunas',
            emptyRowId: 'emptyDendaLunas',
            emptyCardId: 'emptyDendaLunasCard',
            infoId: 'infoDendaLunas',
            pagingId: 'pagingDendaLunas',
            itemLabel: 'denda',
            desktopPerPage: 5,
            mobilePerPage: 2
        });

        setupDualFilteredList({
            rowSelector: '#tabelPengeluaran tbody tr.pengeluaran-row',
            cardSelector: '#listPengeluaranMobile article.pengeluaran-card',
            searchId: 'cariPengeluaran',
            selectId: 'filterKategoriPengeluaran',
            dataAttr: 'kategori',
            emptyRowId: 'emptyPengeluaran',
            emptyCardId: 'emptyPengeluaranCard',
            infoId: 'infoPengeluaran',
            pagingId: 'pagingPengeluaran',
            itemLabel: 'pengeluaran',
            desktopPerPage: 5,
            mobilePerPage: 2
        });
    });
</script>
<?php admin_page_footer(); ?>