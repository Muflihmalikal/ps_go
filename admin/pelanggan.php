<?php
require_once __DIR__ . '/_common.php';
require_role(['owner', 'admin']);

$user = current_user();
[$branches, $branchId, $branch, $branchError] = admin_branch_context($pdo, $user);
$returnUrl = 'pelanggan.php' . ($branchId ? admin_branch_query($branchId) : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $customerId = filter_var($_POST['id_user'] ?? 0, FILTER_VALIDATE_INT);
    if (!$customerId || !verify_csrf_token()) {
        admin_flash('Permintaan tidak valid atau form kedaluwarsa. Muat ulang halaman, lalu coba lagi.');
    } else {
        try {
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
            if ($update->fetchColumn()) {
                admin_flash('Akun pelanggan berhasil diverifikasi.');
            } else {
                admin_flash('Akun tidak ditemukan, sudah diverifikasi, atau tidak aktif.');
            }
        } catch (PDOException $e) {
            error_log('Verifikasi akun pelanggan gagal: ' . $e->getMessage());
            admin_flash('Verifikasi akun gagal. Silakan coba kembali.');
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
        "SELECT u.id_user, u.nama, u.email, u.no_wa,
                COUNT(DISTINCT s.id_sewa) AS jumlah_transaksi,
                COUNT(DISTINCT s.id_sewa) FILTER (WHERE p.status_bayar = 'lunas') AS transaksi_lunas,
                COALESCE(SUM(p.total_tagihan) FILTER (WHERE p.status_bayar = 'lunas'), 0) AS total_pengeluaran,
                MAX(s.created_at) AS transaksi_terakhir
           FROM users u
           LEFT JOIN penyewaan s ON s.id_user = u.id_user AND s.id_cabang = :branch
           LEFT JOIN pembayaran p ON p.id_sewa = s.id_sewa
          WHERE u.role = 'pelanggan' AND u.is_active = TRUE AND u.is_walkin = FALSE
          GROUP BY u.id_user, u.nama, u.email, u.no_wa
          ORDER BY total_pengeluaran DESC, u.nama ASC"
    );
    $customerQuery->execute(['branch' => $branchId]);
    $customers = $customerQuery->fetchAll();
}

$totalPending = count($pending);
$totalCustomers = count($customers);

admin_page_header('Pelanggan', 'customers', $branch, $branches, $branchId);
?>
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

                    <div class="table-responsive">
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
                                <?php foreach ($pending as $customer):
                                    $searchPending = strtolower(
                                        ($customer['nama'] ?? '') . ' ' .
                                        ($customer['email'] ?? '') . ' ' .
                                        ($customer['no_wa'] ?? '')
                                    );
                                ?>
                                    <tr class="pending-row" data-search="<?= admin_escape($searchPending) ?>">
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
                    <?php if ($branchId): ?>
                        <span class="badge <?= $totalCustomers > 0 ? 'bg-primary-subtle text-primary' : 'bg-secondary-subtle text-secondary-emphasis' ?> rounded-pill px-3 py-2">
                            <?= $totalCustomers ?> Pelanggan
                        </span>
                    <?php endif; ?>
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

                    <div class="table-responsive">
                        <table class="table table-hover pelanggan-table mb-0" id="tabelPelanggan">
                            <thead>
                                <tr>
                                    <th>Pelanggan</th>
                                    <th class="text-center">Total Transaksi</th>
                                    <th class="text-end">Total Dibelanjakan</th>
                                    <th class="text-end">Transaksi Terakhir</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($customers as $customer):
                                    $hasTx = (int)$customer['jumlah_transaksi'] > 0;
                                    $searchCust = strtolower(
                                        ($customer['nama'] ?? '') . ' ' .
                                        ($customer['email'] ?? '') . ' ' .
                                        ($customer['no_wa'] ?? '')
                                    );
                                ?>
                                    <tr class="cust-row" data-search="<?= admin_escape($searchCust) ?>">
                                        <td>
                                            <div class="cust-truncate-box">
                                                <div class="mb-1">
                                                    <span class="tag-mini <?= $hasTx ? 'bg-primary-subtle text-primary' : 'bg-secondary-subtle text-secondary-emphasis' ?>">
                                                        <?= $hasTx ? 'Member Aktif' : 'Pelanggan Baru' ?>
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
                                    </tr>
                                <?php endforeach; ?>
                                <tr id="emptyCustRow" class="d-none">
                                    <td colspan="4" class="text-center text-muted py-4">Tidak ada pelanggan yang cocok dengan pencarian.</td>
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

<script>
    document.addEventListener('DOMContentLoaded', () => {
        function setupTablePagination({
            rowSelector,
            infoId,
            pagingId,
            itemLabel = 'data',
            searchInputId = null,
            emptyRowId = null,
            perPage = 5
        }) {
            const allRows = Array.from(document.querySelectorAll(rowSelector));
            const infoEl = document.getElementById(infoId);
            const pagingEl = document.getElementById(pagingId);
            const searchInput = searchInputId ? document.getElementById(searchInputId) : null;
            const emptyRow = emptyRowId ? document.getElementById(emptyRowId) : null;

            if (!allRows.length || !infoEl || !pagingEl) return;

            let currentPage = 1;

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
                const q = (searchInput?.value || '').trim().toLowerCase();
                const filtered = allRows.filter(tr => {
                    return !q || (tr.dataset.search || '').includes(q);
                });

                const totalItems = filtered.length;
                const totalPages = Math.max(1, Math.ceil(totalItems / perPage));
                if (currentPage > totalPages) currentPage = totalPages;

                const startIdx = (currentPage - 1) * perPage;
                const endIdx = startIdx + perPage;

                allRows.forEach(tr => tr.classList.add('d-none'));
                filtered.slice(startIdx, endIdx).forEach(tr => tr.classList.remove('d-none'));

                if (emptyRow) {
                    emptyRow.classList.toggle('d-none', totalItems > 0);
                }

                infoEl.textContent = totalItems === 0
                    ? `Menampilkan 0 ${itemLabel}`
                    : `Menampilkan ${startIdx + 1}–${Math.min(endIdx, totalItems)} dari ${totalItems} ${itemLabel}`;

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

            render();
        }

        setupTablePagination({
            rowSelector: '#tabelPending tbody tr.pending-row',
            infoId: 'infoPending',
            pagingId: 'pagingPending',
            itemLabel: 'akun',
            searchInputId: 'cariPending',
            emptyRowId: 'emptyPendingRow',
            perPage: 5
        });

        setupTablePagination({
            rowSelector: '#tabelPelanggan tbody tr.cust-row',
            infoId: 'infoPelanggan',
            pagingId: 'pagingPelanggan',
            itemLabel: 'pelanggan',
            searchInputId: 'cariPelanggan',
            emptyRowId: 'emptyCustRow',
            perPage: 5
        });
    });
</script>

<?php admin_page_footer(); ?>