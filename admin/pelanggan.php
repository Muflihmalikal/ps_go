<?php
require_once __DIR__ . '/_common.php';
require_role(['owner', 'admin']);

$user = current_user();
[$branches, $branchId, $branch, $branchError] = admin_branch_context($pdo, $user);
$returnUrl = 'pelanggan.php' . ($branchId ? admin_branch_query($branchId) : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? 'verify');
    if (!verify_csrf_token()) {
        admin_flash('Permintaan tidak valid atau form kedaluwarsa. Muat ulang halaman, lalu coba lagi.');
    } else {
        try {
            if ($action === 'verify') {
                $customerId = filter_var($_POST['id_user'] ?? 0, FILTER_VALIDATE_INT);
                if (!$customerId) {
                    throw new InvalidArgumentException('Pelanggan tidak valid.');
                }
                $update = $pdo->prepare(
                    "UPDATE users
                        SET status_verifikasi = 'verified'
                      WHERE id_user = :id
                        AND role = 'pelanggan'
                        AND is_active = TRUE
                        AND status_verifikasi = 'unverified'
                    RETURNING id_user"
                );
                $update->execute(['id' => $customerId]);
                if ($verifiedId = $update->fetchColumn()) {
                    admin_kirim_notifikasi(
                        $pdo,
                        (int)$verifiedId,
                        'Akun Terverifikasi',
                        'Akun Anda telah diverifikasi oleh admin. Sekarang Anda dapat melakukan penyewaan unit PlayStation.',
                        'dashboard.php'
                    );
                    admin_flash('Akun pelanggan berhasil diverifikasi.');
                } else {
                    throw new InvalidArgumentException('Akun tidak ditemukan, sudah diverifikasi, atau tidak aktif.');
                }
            } elseif ($action === 'create_walkin') {
                if (!$branchId) {
                    throw new InvalidArgumentException('Cabang belum ditentukan.');
                }
                $name = trim(preg_replace('/\s+/u', ' ', (string) ($_POST['nama'] ?? '')) ?? '');
                $phone = preg_replace('/\D/', '', (string) ($_POST['no_wa'] ?? ''));
                if (!preg_match('/^[\p{L}\p{M}][\p{L}\p{M} .\'-]*$/u', $name) || mb_strlen($name) < 2 || mb_strlen($name) > 100) {
                    throw new InvalidArgumentException('Nama pelanggan walk-in tidak valid.');
                }
                if ($phone !== '' && !preg_match('/^08[1-9][0-9]{7,10}$/', $phone)) {
                    throw new InvalidArgumentException('Nomor WhatsApp tidak valid.');
                }

                $email = 'walkin-' . $branchId . '-' . bin2hex(random_bytes(8)) . '@ps-go.local';
                $insert = $pdo->prepare(
                    "INSERT INTO users
                     (id_cabang, nama, email, password, no_wa, role, is_walkin, is_active, status_verifikasi)
                     VALUES (:branch, :name, :email, NULL, :phone, 'pelanggan', TRUE, TRUE, 'verified')"
                );
                $insert->execute([
                    'branch' => $branchId,
                    'name' => $name,
                    'email' => $email,
                    'phone' => $phone !== '' ? $phone : null,
                ]);
                admin_flash('Pelanggan walk-in "' . $name . '" berhasil ditambahkan.');
            } elseif ($action === 'update_customer') {
                if (!$branchId) {
                    throw new InvalidArgumentException('Cabang belum ditentukan.');
                }
                $customerId = filter_var($_POST['id_user'] ?? 0, FILTER_VALIDATE_INT);
                $name = trim(preg_replace('/\s+/u', ' ', (string) ($_POST['nama'] ?? '')) ?? '');
                $phone = preg_replace('/\D/', '', (string) ($_POST['no_wa'] ?? ''));
                if (!$customerId) {
                    throw new InvalidArgumentException('Pelanggan tidak valid.');
                }
                if (!preg_match('/^[\p{L}\p{M}][\p{L}\p{M} .\'-]*$/u', $name) || mb_strlen($name) < 2 || mb_strlen($name) > 100) {
                    throw new InvalidArgumentException('Nama pelanggan tidak valid.');
                }
                if ($phone !== '' && !preg_match('/^08[1-9][0-9]{7,10}$/', $phone)) {
                    throw new InvalidArgumentException('Nomor WhatsApp tidak valid.');
                }

                $eligible = $pdo->prepare(
                    "SELECT 1
                       FROM users u
                      WHERE u.id_user = :id
                        AND u.role = 'pelanggan'
                        AND u.is_active = TRUE
                        AND (
                            (u.is_walkin AND u.id_cabang = :branch)
                            OR EXISTS (
                                SELECT 1 FROM penyewaan s
                                 WHERE s.id_user = u.id_user AND s.id_cabang = :branch
                            )
                        )"
                );
                $eligible->execute(['id' => $customerId, 'branch' => $branchId]);
                if (!$eligible->fetchColumn()) {
                    throw new InvalidArgumentException('Pelanggan tidak ditemukan pada cabang ini.');
                }

                $pdo->prepare(
                    'UPDATE users SET nama = :name, no_wa = :phone, updated_at = now() WHERE id_user = :id'
                )->execute([
                    'name' => $name,
                    'phone' => $phone !== '' ? $phone : null,
                    'id' => $customerId,
                ]);
                admin_flash('Data pelanggan berhasil diperbarui.');
            } else {
                throw new InvalidArgumentException('Aksi pelanggan tidak dikenali.');
            }
        } catch (InvalidArgumentException $e) {
            admin_flash($e->getMessage());
        } catch (PDOException $e) {
            error_log('Pengelolaan pelanggan gagal: ' . $e->getMessage());
            admin_flash('Data pelanggan gagal disimpan. Silakan coba kembali.');
        }
    }
    header('Location: ' . $returnUrl);
    exit;
}

$pending = $pdo->query(
    "SELECT id_user, nama, email, no_wa, created_at
       FROM users
      WHERE role = 'pelanggan' AND is_active = TRUE AND status_verifikasi = 'unverified'
      ORDER BY created_at ASC"
)->fetchAll();

$customers = [];
if ($branchId) {
    $customerQuery = $pdo->prepare(
        "SELECT u.id_user, u.nama, u.email, u.no_wa, u.is_walkin,
            COUNT(DISTINCT s.id_sewa) AS jumlah_transaksi,
            COUNT(DISTINCT s.id_sewa) FILTER (WHERE p.status_bayar = 'lunas') AS transaksi_lunas,
            COALESCE(SUM(p.total_tagihan) FILTER (WHERE p.status_bayar = 'lunas'), 0) AS total_pengeluaran,
            MAX(s.created_at) AS transaksi_terakhir
       FROM users u
       LEFT JOIN penyewaan s ON s.id_user = u.id_user AND s.id_cabang = :branch
       LEFT JOIN pembayaran p ON p.id_sewa = s.id_sewa
      WHERE u.role = 'pelanggan'
        AND u.is_active = TRUE
        AND (
            u.is_walkin = TRUE AND u.id_cabang = :branch
            OR u.is_walkin = FALSE
        )
      GROUP BY u.id_user, u.nama, u.email, u.no_wa, u.is_walkin
      ORDER BY total_pengeluaran DESC, u.nama ASC"
    );
    $customerQuery->execute(['branch' => $branchId]);
    $customers = $customerQuery->fetchAll();
}

$totalPending = count($pending);
$totalCustomers = count($customers);

admin_page_header('Pelanggan', 'customers', $branch, $branches, $branchId);
?>
<?php admin_tabs_akses('customers', $branchId); ?>
<style>
    .pelanggan-table thead th {
        --bs-table-bg: #f8fafc;
        background-color: #f8fafc;
        border-top: none;
        border-bottom: 1px solid #e9ecef;
        color: #8c98a4;
        font-size: 0.68rem;
        font-weight: 700;
        letter-spacing: 0.03em;
        line-height: 1.25;
        text-transform: uppercase;
        padding: 0.75rem 0.5rem;
        vertical-align: middle;
    }

    .pelanggan-table tbody td {
        padding: 0.85rem 0.5rem;
        border-bottom: 1px solid #f2f4f8;
        vertical-align: middle;
    }

    .pelanggan-table tbody tr:last-child td {
        border-bottom: none;
    }

    .cust-truncate-box {
        max-width: 145px;
    }

    @media (min-width: 1400px) {
        .cust-truncate-box {
            max-width: 185px;
        }
    }

    .tag-mini {
        font-size: 0.62rem;
        font-weight: 700;
        letter-spacing: 0.03em;
        padding: 0.2rem 0.5rem;
        border-radius: 6px;
        text-transform: uppercase;
        display: inline-block;
    }

    .search-pill-group .input-group-text,
    .search-pill-group .form-control {
        background-color: #f8fafc;
        border-color: #e9ecef;
    }

    .search-pill-group .form-control:focus {
        background-color: #fff;
        box-shadow: none;
        border-color: #cbd5e1;
    }

    .pending-card,
    .cust-card {
        transition: border-color .15s ease, box-shadow .15s ease;
    }
</style>

<?php if ($branchError): ?>
    <div class="alert alert-warning rounded-4"><?= admin_escape($branchError) ?></div>
<?php endif; ?>

<div class="row g-4 align-items-stretch">
    <!-- KOLOM KIRI: MENUNGGU VERIFIKASI -->
    <div class="col-12 col-xl-6">
        <section class="card border-0 shadow-sm rounded-4 h-100">
            <div class="card-body p-3 p-md-4 d-flex flex-column">
                <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
                    <div>
                        <h5 class="fw-bold text-dark mb-1">Menunggu Verifikasi</h5>
                        <small class="text-muted">Akun pelanggan baru yang perlu diverifikasi sebelum menyewa</small>
                    </div>
                    <span class="badge <?= $totalPending > 0 ? 'bg-warning-subtle text-warning-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' ?> rounded-pill px-3 py-2">
                        <?= $totalPending ?> Akun Menunggu
                    </span>
                </div>

                <?php if (!$pending): ?>
                    <p class="text-muted mb-0">Tidak ada akun yang menunggu verifikasi.</p>
                <?php else: ?>
                    <div class="input-group input-group-sm search-pill-group mb-3">
                        <span class="input-group-text border-end-0 text-muted rounded-start-pill ps-3"><i class="bi bi-search"></i></span>
                        <input type="search" class="form-control border-start-0 rounded-end-pill pe-3" id="cariPending" placeholder="Cari nama, email, WA...">
                    </div>

                    <?php
                    $preparedPending = [];
                    foreach ($pending as $customer) {
                        $searchPending = strtolower(
                            ($customer['nama'] ?? '') . ' ' .
                                ($customer['email'] ?? '') . ' ' .
                                ($customer['no_wa'] ?? '')
                        );
                        $preparedPending[] = [
                            'raw'    => $customer,
                            'search' => $searchPending,
                        ];
                    }
                    ?>

                    <!-- TAMPILAN MOBILE: KARTU VERTIKAL -->
                    <div class="d-md-none d-flex flex-column gap-3" id="listPendingMobile">
                        <?php foreach ($preparedPending as $item):
                            $customer = $item['raw'];
                        ?>
                            <article class="pending-card border rounded-4 p-3 bg-white shadow-sm" data-search="<?= admin_escape($item['search']) ?>">
                                <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                                    <span class="tag-mini bg-warning-subtle text-warning-emphasis">Akun Baru</span>
                                    <small class="text-muted">
                                        <i class="bi bi-clock me-1"></i><?= admin_escape(admin_format_datetime($customer['created_at'])) ?>
                                    </small>
                                </div>

                                <div class="mb-2">
                                    <div class="fw-bold text-dark fs-6 lh-sm"><?= admin_escape($customer['nama']) ?></div>
                                    <small class="text-muted d-block mt-1 text-truncate">
                                        <i class="bi bi-envelope me-1"></i><?= admin_escape($customer['email']) ?>
                                    </small>
                                    <small class="d-block mt-1">
                                        <?php if (!empty($customer['no_wa'])): ?>
                                            <span class="text-dark"><i class="bi bi-whatsapp text-success me-1"></i><?= admin_escape($customer['no_wa']) ?></span>
                                        <?php else: ?>
                                            <span class="text-muted"><i class="bi bi-whatsapp me-1"></i>-</span>
                                        <?php endif; ?>
                                    </small>
                                </div>

                                <div class="pt-2 mt-2 border-top">
                                    <form method="post">
                                        <?= csrf_field() ?>
                                        <?php if ($branchId): ?><input type="hidden" name="branch_id" value="<?= $branchId ?>"><?php endif; ?>
                                        <input type="hidden" name="id_user" value="<?= (int)$customer['id_user'] ?>">
                                        <button class="btn btn-sm btn-success rounded-pill w-100 shadow-sm fw-semibold" type="submit">
                                            <i class="bi bi-check2-circle me-1"></i> Verifikasi Akun
                                        </button>
                                    </form>
                                </div>
                            </article>
                        <?php endforeach; ?>
                        <div id="emptyPendingCard" class="text-center text-muted py-4 border rounded-4 bg-light d-none">
                            Tidak ada akun yang cocok dengan pencarian.
                        </div>
                    </div>

                    <!-- TAMPILAN DESKTOP / TABLET: TABEL -->
                    <div class="table-responsive d-none d-md-block">
                        <table class="table table-hover pelanggan-table mb-0" id="tabelPending">
                            <thead>
                                <tr>
                                    <th>Pelanggan</th>
                                    <th>No. WhatsApp</th>
                                    <th>Tanggal Daftar</th>
                                    <th class="text-center">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($preparedPending as $item):
                                    $customer = $item['raw'];
                                ?>
                                    <tr class="pending-row" data-search="<?= admin_escape($item['search']) ?>">
                                        <td>
                                            <div class="cust-truncate-box">
                                                <div class="mb-1">
                                                    <span class="tag-mini bg-warning-subtle text-warning-emphasis">Akun Baru</span>
                                                </div>
                                                <div class="fw-bold text-dark text-truncate" title="<?= admin_escape($customer['nama']) ?>">
                                                    <?= admin_escape($customer['nama']) ?>
                                                </div>
                                                <small class="text-muted d-block text-truncate" title="<?= admin_escape($customer['email']) ?>">
                                                    <?= admin_escape($customer['email']) ?>
                                                </small>
                                            </div>
                                        </td>
                                        <td class="text-nowrap text-dark small">
                                            <?php if (!empty($customer['no_wa'])): ?>
                                                <i class="bi bi-whatsapp text-success me-1"></i><?= admin_escape($customer['no_wa']) ?>
                                            <?php else: ?>
                                                <span class="text-muted">-</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-muted small"><?= admin_escape(admin_format_datetime($customer['created_at'])) ?></td>
                                        <td class="text-center text-nowrap">
                                            <form method="post" class="d-inline">
                                                <?= csrf_field() ?>
                                                <?php if ($branchId): ?><input type="hidden" name="branch_id" value="<?= $branchId ?>"><?php endif; ?>
                                                <input type="hidden" name="id_user" value="<?= (int)$customer['id_user'] ?>">
                                                <button class="btn btn-sm btn-success rounded-pill px-3 shadow-sm fw-semibold" type="submit">
                                                    <i class="bi bi-check2-circle me-1"></i> Verifikasi
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                <tr id="emptyPendingRow" class="d-none">
                                    <td colspan="4" class="text-center text-muted py-4">Tidak ada akun yang cocok dengan pencarian.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-auto pt-3">
                        <small class="text-muted" id="infoPending"></small>
                        <ul class="pagination pagination-sm mb-0" id="pagingPending"></ul>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    </div>

    <!-- KOLOM KANAN: STATISTIK PELANGGAN -->
    <div class="col-12 col-xl-6">
        <section class="card border-0 shadow-sm rounded-4 h-100">
            <div class="card-body p-3 p-md-4 d-flex flex-column">
                <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
                    <div>
                        <h5 class="fw-bold text-dark mb-1">Statistik Pelanggan</h5>
                        <small class="text-muted">Jumlah transaksi dan total pembayaran lunas di cabang ini</small>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <?php if ($branchId): ?>
                            <button class="btn btn-sm btn-primary rounded-pill" type="button" data-bs-toggle="modal" data-bs-target="#modalWalkin">
                                <i class="bi bi-person-plus me-1"></i> Tambah walk-in
                            </button>
                            <span class="badge <?= $totalCustomers > 0 ? 'bg-primary-subtle text-primary' : 'bg-secondary-subtle text-secondary-emphasis' ?> rounded-pill px-3 py-2">
                                <?= $totalCustomers ?> Pelanggan
                            </span>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if (!$branchId): ?>
                    <div class="alert alert-warning rounded-4 mb-0"><?= admin_escape($branchError ?: 'Pilih cabang untuk melihat statistik.') ?></div>
                <?php elseif (!$customers): ?>
                    <p class="text-muted mb-0">Belum ada data pelanggan.</p>
                <?php else: ?>
                    <div class="input-group input-group-sm search-pill-group mb-3">
                        <span class="input-group-text border-end-0 text-muted rounded-start-pill ps-3"><i class="bi bi-search"></i></span>
                        <input type="search" class="form-control border-start-0 rounded-end-pill pe-3" id="cariPelanggan" placeholder="Cari nama, email, WA...">
                    </div>

                    <?php
                    $preparedCustomers = [];
                    foreach ($customers as $customer) {
                        $hasTx = (int)$customer['jumlah_transaksi'] > 0;
                        $searchCust = strtolower(
                            ($customer['nama'] ?? '') . ' ' .
                                ($customer['email'] ?? '') . ' ' .
                                ($customer['no_wa'] ?? '')
                        );
                        $preparedCustomers[] = [
                            'raw'    => $customer,
                            'hasTx'  => $hasTx,
                            'search' => $searchCust,
                        ];
                    }
                    ?>

                    <!-- TAMPILAN MOBILE: KARTU VERTIKAL -->
                    <div class="d-md-none d-flex flex-column gap-3" id="listPelangganMobile">
                        <?php foreach ($preparedCustomers as $item):
                            $customer = $item['raw'];
                        ?>
                            <article class="cust-card border rounded-4 p-3 bg-white shadow-sm" data-search="<?= admin_escape($item['search']) ?>">
                                <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                                    <span class="tag-mini <?= $customer['is_walkin'] ? 'bg-warning-subtle text-warning-emphasis' : ($item['hasTx'] ? 'bg-primary-subtle text-primary' : 'bg-secondary-subtle text-secondary-emphasis') ?>">
                                        <?= $customer['is_walkin'] ? 'Walk-in' : ($item['hasTx'] ? 'Member Aktif' : 'Pelanggan Baru') ?>
                                    </span>
                                    <small class="text-muted">
                                        <?= admin_escape(admin_format_datetime($customer['transaksi_terakhir'])) ?>
                                    </small>
                                </div>

                                <div class="mb-2">
                                    <div class="fw-bold text-dark fs-6 lh-sm"><?= admin_escape($customer['nama']) ?></div>
                                    <small class="text-muted d-block mt-1 text-truncate">
                                        <i class="bi bi-envelope me-1"></i><?= admin_escape($customer['email']) ?>
                                    </small>
                                    <?php if (!empty($customer['no_wa'])): ?>
                                        <small class="text-dark d-block mt-1">
                                            <i class="bi bi-whatsapp text-success me-1"></i><?= admin_escape($customer['no_wa']) ?>
                                        </small>
                                    <?php endif; ?>
                                </div>

                                <div class="row g-2 pt-2 mt-2 border-top align-items-start">
                                    <div class="col-6">
                                        <small class="text-muted d-block">Total Transaksi</small>
                                        <div class="fw-bold text-dark fs-6 lh-sm my-1"><?= (int)$customer['jumlah_transaksi'] ?></div>
                                    </div>
                                    <div class="col-6 text-end">
                                        <small class="text-muted d-block">Total Dibelanjakan</small>
                                        <div class="fw-bold text-primary fs-6 lh-sm my-1"><?= admin_money($customer['total_pengeluaran']) ?></div>
                                    </div>
                                </div>
                                <button type="button" class="btn btn-sm btn-outline-primary rounded-pill mt-3 w-100 btn-edit-pelanggan"
                                    data-bs-toggle="modal" data-bs-target="#modalEditPelanggan"
                                    data-id="<?= (int) $customer['id_user'] ?>"
                                    data-name="<?= admin_escape($customer['nama']) ?>"
                                    data-phone="<?= admin_escape($customer['no_wa'] ?? '') ?>">
                                    <i class="bi bi-pencil-square me-1"></i> Edit data
                                </button>
                            </article>
                        <?php endforeach; ?>
                        <div id="emptyCustCard" class="text-center text-muted py-4 border rounded-4 bg-light d-none">
                            Tidak ada pelanggan yang cocok dengan pencarian.
                        </div>
                    </div>

                    <!-- TAMPILAN DESKTOP / TABLET: TABEL -->
                    <div class="table-responsive d-none d-md-block">
                        <table class="table table-hover pelanggan-table mb-0" id="tabelPelanggan">
                            <thead>
                                <tr>
                                    <th>Pelanggan</th>
                                    <th class="text-center">Total Transaksi</th>
                                    <th class="text-end">Total Dibelanjakan</th>
                                    <th class="text-end">Transaksi Terakhir</th>
                                    <th class="text-end">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($preparedCustomers as $item):
                                    $customer = $item['raw'];
                                ?>
                                    <tr class="cust-row" data-search="<?= admin_escape($item['search']) ?>">
                                        <td>
                                            <div class="cust-truncate-box">
                                                <div class="mb-1">
                                                    <span class="tag-mini <?= $customer['is_walkin'] ? 'bg-warning-subtle text-warning-emphasis' : ($item['hasTx'] ? 'bg-primary-subtle text-primary' : 'bg-secondary-subtle text-secondary-emphasis') ?>">
                                                        <?= $customer['is_walkin'] ? 'Walk-in' : ($item['hasTx'] ? 'Member Aktif' : 'Pelanggan Baru') ?>
                                                    </span>
                                                </div>
                                                <div class="fw-bold text-dark text-truncate" title="<?= admin_escape($customer['nama']) ?>">
                                                    <?= admin_escape($customer['nama']) ?>
                                                </div>
                                                <small class="text-muted d-block text-truncate" title="<?= admin_escape($customer['email']) ?>">
                                                    <?= admin_escape($customer['email']) ?>
                                                </small>
                                            </div>
                                        </td>
                                        <td class="text-center fw-bold text-dark"><?= (int)$customer['jumlah_transaksi'] ?></td>
                                        <td class="text-end text-nowrap fw-bold text-primary small"><?= admin_money($customer['total_pengeluaran']) ?></td>
                                        <td class="text-end text-muted small"><?= admin_escape(admin_format_datetime($customer['transaksi_terakhir'])) ?></td>
                                        <td class="text-end">
                                            <button type="button" class="btn btn-sm btn-outline-primary rounded-pill btn-edit-pelanggan"
                                                data-bs-toggle="modal" data-bs-target="#modalEditPelanggan"
                                                data-id="<?= (int) $customer['id_user'] ?>"
                                                data-name="<?= admin_escape($customer['nama']) ?>"
                                                data-phone="<?= admin_escape($customer['no_wa'] ?? '') ?>">
                                                Edit
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                <tr id="emptyCustRow" class="d-none">
                                    <td colspan="5" class="text-center text-muted py-4">Tidak ada pelanggan yang cocok dengan pencarian.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-auto pt-3">
                        <small class="text-muted" id="infoPelanggan"></small>
                        <ul class="pagination pagination-sm mb-0" id="pagingPelanggan"></ul>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    </div>
</div>

<div class="modal fade" id="modalWalkin" tabindex="-1" aria-labelledby="judulModalWalkin" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" class="modal-content border-0 rounded-4 shadow">
            <div class="modal-header">
                <div>
                    <h2 class="modal-title h5 fw-bold" id="judulModalWalkin">Tambah pelanggan walk-in</h2>
                    <p class="text-muted small mb-0">Pelanggan akan langsung terverifikasi untuk transaksi di cabang ini.</p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create_walkin">
                <input type="hidden" name="branch_id" value="<?= $branchId ?>">
                <div class="mb-3">
                    <label class="form-label" for="namaWalkin">Nama pelanggan</label>
                    <input class="form-control" id="namaWalkin" name="nama" maxlength="100" required>
                </div>
                <div>
                    <label class="form-label" for="waWalkin">WhatsApp <span class="text-muted">(opsional)</span></label>
                    <input class="form-control" id="waWalkin" name="no_wa" maxlength="20" placeholder="08xxxxxxxxxx">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary">Tambah pelanggan</button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="modalEditPelanggan" tabindex="-1" aria-labelledby="judulModalEditPelanggan" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" class="modal-content border-0 rounded-4 shadow">
            <div class="modal-header">
                <div>
                    <h2 class="modal-title h5 fw-bold" id="judulModalEditPelanggan">Edit data pelanggan</h2>
                    <p class="text-muted small mb-0">Email tidak dapat diubah dari halaman ini.</p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="update_customer">
                <input type="hidden" name="branch_id" value="<?= $branchId ?>">
                <input type="hidden" name="id_user" id="editPelangganId">
                <div class="mb-3">
                    <label class="form-label" for="editPelangganNama">Nama pelanggan</label>
                    <input class="form-control" id="editPelangganNama" name="nama" maxlength="100" required>
                </div>
                <div>
                    <label class="form-label" for="editPelangganWa">WhatsApp <span class="text-muted">(opsional)</span></label>
                    <input class="form-control" id="editPelangganWa" name="no_wa" maxlength="20" placeholder="08xxxxxxxxxx">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary">Simpan perubahan</button>
            </div>
        </form>
    </div>
</div>

<script>
    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('.btn-edit-pelanggan').forEach((button) => {
            button.addEventListener('click', () => {
                document.getElementById('editPelangganId').value = button.dataset.id || '';
                document.getElementById('editPelangganNama').value = button.dataset.name || '';
                document.getElementById('editPelangganWa').value = button.dataset.phone || '';
            });
        });

        function setupDualPagination({
            rowSelector,
            cardSelector,
            infoId,
            pagingId,
            itemLabel = 'data',
            searchInputId = null,
            emptyRowId = null,
            emptyCardId = null,
            desktopPerPage = 5,
            mobilePerPage = 2,
            mobileBreakpoint = 768
        }) {
            const allRows = Array.from(document.querySelectorAll(rowSelector));
            const allCards = Array.from(document.querySelectorAll(cardSelector));
            const infoEl = document.getElementById(infoId);
            const pagingEl = document.getElementById(pagingId);
            const searchInput = searchInputId ? document.getElementById(searchInputId) : null;
            const emptyRow = emptyRowId ? document.getElementById(emptyRowId) : null;
            const emptyCard = emptyCardId ? document.getElementById(emptyCardId) : null;

            if ((!allRows.length && !allCards.length) || !infoEl || !pagingEl) return;

            let currentPage = 1;
            const getPerPage = () => (window.innerWidth < mobileBreakpoint ? mobilePerPage : desktopPerPage);

            function createPageItem(label, targetPage, disabled = false, active = false) {
                const li = document.createElement('li');
                li.className = 'page-item' + (disabled ? ' disabled' : '') + (active ? ' active' : '');
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'page-link';
                btn.textContent = label;
                if (!disabled && !active && targetPage !== null) {
                    btn.addEventListener('click', () => {
                        currentPage = targetPage;
                        render();
                    });
                }
                li.appendChild(btn);
                return li;
            }

            function render() {
                const perPage = getPerPage();
                const q = (searchInput?.value || '').trim().toLowerCase();
                const filteredRows = allRows.filter(tr => !q || (tr.dataset.search || '').includes(q));
                const filteredCards = allCards.filter(card => !q || (card.dataset.search || '').includes(q));

                const totalItems = Math.max(filteredRows.length, filteredCards.length);
                const totalPages = Math.max(1, Math.ceil(totalItems / perPage));
                if (currentPage > totalPages) currentPage = totalPages;

                const startIdx = (currentPage - 1) * perPage;
                const endIdx = startIdx + perPage;

                allRows.forEach(tr => tr.classList.add('d-none'));
                filteredRows.slice(startIdx, endIdx).forEach(tr => tr.classList.remove('d-none'));

                allCards.forEach(card => card.classList.add('d-none'));
                filteredCards.slice(startIdx, endIdx).forEach(card => card.classList.remove('d-none'));

                if (emptyRow) {
                    emptyRow.classList.toggle('d-none', totalItems > 0);
                }
                if (emptyCard) {
                    emptyCard.classList.toggle('d-none', totalItems > 0);
                }

                infoEl.textContent = totalItems === 0 ?
                    `Menampilkan 0 ${itemLabel}` :
                    `Menampilkan ${startIdx + 1}–${Math.min(endIdx, totalItems)} dari ${totalItems} ${itemLabel}`;

                pagingEl.innerHTML = '';
                if (totalPages > 1) {
                    pagingEl.appendChild(createPageItem('«', currentPage - 1, currentPage === 1));

                    const startPage = Math.max(1, currentPage - 2);
                    const endPage = Math.min(totalPages, currentPage + 2);

                    if (startPage > 1) {
                        pagingEl.appendChild(createPageItem('1', 1, false, currentPage === 1));
                        if (startPage > 2) {
                            pagingEl.appendChild(createPageItem('...', null, true));
                        }
                    }

                    for (let p = startPage; p <= endPage; p++) {
                        pagingEl.appendChild(createPageItem(String(p), p, false, p === currentPage));
                    }

                    if (endPage < totalPages) {
                        if (endPage < totalPages - 1) {
                            pagingEl.appendChild(createPageItem('...', null, true));
                        }
                        pagingEl.appendChild(createPageItem(String(totalPages), totalPages, false, currentPage === totalPages));
                    }

                    pagingEl.appendChild(createPageItem('»', currentPage + 1, currentPage === totalPages));
                }
            }

            searchInput?.addEventListener('input', () => {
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

        setupDualPagination({
            rowSelector: '#tabelPending tbody tr.pending-row',
            cardSelector: '#listPendingMobile article.pending-card',
            infoId: 'infoPending',
            pagingId: 'pagingPending',
            itemLabel: 'akun',
            searchInputId: 'cariPending',
            emptyRowId: 'emptyPendingRow',
            emptyCardId: 'emptyPendingCard',
            desktopPerPage: 5,
            mobilePerPage: 2
        });

        setupDualPagination({
            rowSelector: '#tabelPelanggan tbody tr.cust-row',
            cardSelector: '#listPelangganMobile article.cust-card',
            infoId: 'infoPelanggan',
            pagingId: 'pagingPelanggan',
            itemLabel: 'pelanggan',
            searchInputId: 'cariPelanggan',
            emptyRowId: 'emptyCustRow',
            emptyCardId: 'emptyCustCard',
            desktopPerPage: 5,
            mobilePerPage: 2
        });
    });
</script>

<?php admin_page_footer(); ?>