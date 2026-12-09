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
        font-size: 0.72rem;
        font-weight: 700;
        letter-spacing: 0.04em;
        text-transform: uppercase;
        padding: 0.85rem 1rem;
        white-space: nowrap;
    }
    .pelanggan-table tbody td {
        padding: 1rem;
        border-bottom: 1px solid #f2f4f8;
        vertical-align: middle;
    }
    .pelanggan-table tbody tr:last-child td {
        border-bottom: none;
    }
    .tag-mini {
        font-size: 0.65rem;
        font-weight: 700;
        letter-spacing: 0.03em;
        padding: 0.22rem 0.55rem;
        border-radius: 6px;
        text-transform: uppercase;
        display: inline-block;
    }
    .filter-pill-btn {
        border: 1px solid #e5e9f0;
        background-color: #fff;
        color: #495057;
        font-size: 0.8rem;
        font-weight: 600;
        padding: 0.35rem 0.9rem;
        border-radius: 999px;
        transition: all 0.15s ease;
    }
    .filter-pill-btn:hover {
        background-color: #f8f9fa;
    }
    .filter-pill-btn.active {
        background-color: #2563eb;
        border-color: #2563eb;
        color: #fff;
    }
    .toggle-pill {
        cursor: pointer;
        font-size: 0.78rem;
        font-weight: 700;
        transition: transform 0.15s ease, box-shadow 0.15s ease;
    }
    .toggle-pill:hover {
        transform: translateY(-1px);
        box-shadow: 0 4px 10px rgba(15, 23, 42, 0.08);
    }
    .toggle-chevron {
        transition: transform 0.2s ease;
    }
    .toggle-pill.is-open .toggle-chevron {
        transform: rotate(180deg);
    }
</style>

<?php if ($branchError): ?>
    <div class="alert alert-warning rounded-4"><?= admin_escape($branchError) ?></div>
<?php endif; ?>

<section class="card border-0 shadow-sm rounded-4 mb-4">
    <div class="card-body p-3 p-md-4">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <h5 class="fw-bold text-dark mb-1">Menunggu Verifikasi</h5>
                <small class="text-muted">Akun pelanggan baru yang perlu diverifikasi sebelum melakukan penyewaan</small>
            </div>
            <button type="button"
                    id="togglePending"
                    class="btn border-0 badge <?= $totalPending > 0 ? 'bg-warning-subtle text-warning-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' ?> rounded-pill px-3 py-2 d-inline-flex align-items-center gap-2 toggle-pill"
                    aria-expanded="false"
                    aria-controls="bodyPending">
                <span><?= $totalPending ?> Akun Menunggu</span>
                <i class="bi bi-chevron-down toggle-chevron"></i>
            </button>
        </div>

        <div id="bodyPending" class="d-none mt-3 pt-3 border-top">
            <?php if (!$pending): ?>
                <p class="text-muted mb-0">Tidak ada akun yang menunggu verifikasi.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover pelanggan-table mb-0" id="tabelPending">
                        <thead>
                            <tr>
                                <th>Pelanggan</th>
                                <th>No. WhatsApp</th>
                                <th>Tanggal Daftar</th>
                                <th class="text-center">Status</th>
                                <th class="text-end">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($pending as $customer): ?>
                                <tr class="pending-row">
                                    <td>
                                        <div class="mb-1">
                                            <span class="tag-mini bg-warning-subtle text-warning-emphasis">Akun Baru</span>
                                        </div>
                                        <div class="fw-bold text-dark"><?= admin_escape($customer['nama']) ?></div>
                                        <small class="text-muted"><?= admin_escape($customer['email']) ?></small>
                                    </td>
                                    <td class="text-nowrap text-dark">
                                        <?php if (!empty($customer['no_wa'])): ?>
                                            <i class="bi bi-whatsapp text-success me-1"></i><?= admin_escape($customer['no_wa']) ?>
                                        <?php else: ?>
                                            <span class="text-muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-nowrap text-muted"><?= admin_escape(admin_format_datetime($customer['created_at'])) ?></td>
                                    <td class="text-center text-nowrap">
                                        <span class="badge bg-warning-subtle text-warning-emphasis rounded-pill px-3 py-1">Menunggu</span>
                                    </td>
                                    <td class="text-end text-nowrap">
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
                        </tbody>
                    </table>
                </div>
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3 pt-2">
                    <small class="text-muted" id="infoPending"></small>
                    <ul class="pagination pagination-sm mb-0" id="pagingPending"></ul>
                </div>
            <?php endif; ?>
        </div>
    </div>
</section>

<section class="card border-0 shadow-sm rounded-4">
    <div class="card-body p-3 p-md-4">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <h5 class="fw-bold text-dark mb-1">Statistik Pelanggan</h5>
                <small class="text-muted">Kelola data pelanggan, jumlah transaksi, serta total pembayaran lunas di cabang yang dipilih</small>
            </div>
            <?php if ($branchId): ?>
                <button type="button"
                        id="toggleStatistik"
                        class="btn border-0 badge <?= $totalCustomers > 0 ? 'bg-primary-subtle text-primary' : 'bg-secondary-subtle text-secondary-emphasis' ?> rounded-pill px-3 py-2 d-inline-flex align-items-center gap-2 toggle-pill"
                        aria-expanded="false"
                        aria-controls="bodyStatistik">
                    <span><?= $totalCustomers ?> Pelanggan</span>
                    <i class="bi bi-chevron-down toggle-chevron"></i>
                </button>
            <?php endif; ?>
        </div>

        <div id="bodyStatistik" class="<?= $branchId ? 'd-none' : '' ?> mt-3 pt-3 border-top">
            <?php if (!$branchId): ?>
                <div class="alert alert-warning rounded-4 mb-0"><?= admin_escape($branchError ?: 'Pilih cabang untuk melihat statistik.') ?></div>
            <?php elseif (!$customers): ?>
                <p class="text-muted mb-0">Belum ada data pelanggan.</p>
            <?php else: ?>
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                    <div class="d-flex align-items-center flex-wrap gap-2" id="filterStatusPelanggan">
                        <button type="button" class="filter-pill-btn active" data-filter="all">Semua</button>
                        <button type="button" class="filter-pill-btn" data-filter="active_tx">Pernah Sewa</button>
                        <button type="button" class="filter-pill-btn" data-filter="no_tx">Belum Sewa</button>
                    </div>
                    <div class="input-group input-group-sm" style="max-width: 260px;">
                        <span class="input-group-text bg-light border-end-0 text-muted rounded-start-pill ps-3"><i class="bi bi-search"></i></span>
                        <input type="search" class="form-control bg-light border-start-0 rounded-end-pill pe-3" id="cariPelanggan" placeholder="Cari nama, email, WA...">
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table table-hover pelanggan-table mb-0" id="tabelPelanggan">
                        <thead>
                            <tr>
                                <th>Pelanggan</th>
                                <th>Kontak</th>
                                <th class="text-center">Total Transaksi</th>
                                <th class="text-center">Transaksi Lunas</th>
                                <th class="text-end">Total Dibelanjakan</th>
                                <th class="text-end">Transaksi Terakhir</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($customers as $customer):
                                $hasTx = (int)$customer['jumlah_transaksi'] > 0;
                            ?>
                                <tr class="cust-row"
                                    data-status="<?= $hasTx ? 'active_tx' : 'no_tx' ?>"
                                    data-search="<?= admin_escape(strtolower($customer['nama'] . ' ' . $customer['email'] . ' ' . ($customer['no_wa'] ?? ''))) ?>">
                                    <td>
                                        <div class="mb-1">
                                            <span class="tag-mini <?= $hasTx ? 'bg-primary-subtle text-primary' : 'bg-secondary-subtle text-secondary-emphasis' ?>">
                                                <?= $hasTx ? 'Member Aktif' : 'Pelanggan Baru' ?>
                                            </span>
                                        </div>
                                        <div class="fw-bold text-dark"><?= admin_escape($customer['nama']) ?></div>
                                        <small class="text-muted"><?= admin_escape($customer['email']) ?></small>
                                    </td>
                                    <td class="text-nowrap">
                                        <?php if (!empty($customer['no_wa'])): ?>
                                            <span class="text-dark"><i class="bi bi-whatsapp text-success me-1"></i><?= admin_escape($customer['no_wa']) ?></span>
                                        <?php else: ?>
                                            <span class="text-muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center fw-bold text-dark"><?= (int)$customer['jumlah_transaksi'] ?></td>
                                    <td class="text-center text-nowrap">
                                        <span class="badge bg-success-subtle text-success-emphasis rounded-pill px-3 py-1">
                                            <?= (int)$customer['transaksi_lunas'] ?> Lunas
                                        </span>
                                    </td>
                                    <td class="text-end text-nowrap fw-bold text-primary"><?= admin_money($customer['total_pengeluaran']) ?></td>
                                    <td class="text-end text-nowrap text-muted"><?= admin_escape(admin_format_datetime($customer['transaksi_terakhir'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <tr id="emptyCustRow" class="d-none">
                                <td colspan="6" class="text-center text-muted py-4">Tidak ada pelanggan yang cocok dengan filter atau pencarian.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3 pt-2">
                    <small class="text-muted" id="infoPelanggan"></small>
                    <ul class="pagination pagination-sm mb-0" id="pagingPelanggan"></ul>
                </div>
            <?php endif; ?>
        </div>
    </div>
</section>

<script>
    document.addEventListener('DOMContentLoaded', () => {
        function setupSectionToggle(buttonId, bodyId) {
            const btn = document.getElementById(buttonId);
            const body = document.getElementById(bodyId);
            if (!btn || !body) return;

            btn.addEventListener('click', () => {
                const isHidden = body.classList.toggle('d-none');
                btn.classList.toggle('is-open', !isHidden);
                btn.setAttribute('aria-expanded', String(!isHidden));
            });
        }

        setupSectionToggle('togglePending', 'bodyPending');
        setupSectionToggle('toggleStatistik', 'bodyStatistik');

        function setupTablePagination({
            rowSelector,
            infoId,
            pagingId,
            itemLabel = 'data',
            searchInputId = null,
            filterContainerId = null,
            emptyRowId = null,
            perPage = 5
        }) {
            const allRows = Array.from(document.querySelectorAll(rowSelector));
            const infoEl = document.getElementById(infoId);
            const pagingEl = document.getElementById(pagingId);
            const searchInput = searchInputId ? document.getElementById(searchInputId) : null;
            const filterContainer = filterContainerId ? document.getElementById(filterContainerId) : null;
            const emptyRow = emptyRowId ? document.getElementById(emptyRowId) : null;

            if (!allRows.length || !infoEl || !pagingEl) return;

            let currentPage = 1;
            let activeFilter = 'all';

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
                    const matchSearch = !q || (tr.dataset.search || '').includes(q);
                    const matchFilter = activeFilter === 'all' || (tr.dataset.status || '') === activeFilter;
                    return matchSearch && matchFilter;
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

            filterContainer?.querySelectorAll('[data-filter]').forEach(btn => {
                btn.addEventListener('click', () => {
                    filterContainer.querySelectorAll('[data-filter]').forEach(b => b.classList.remove('active'));
                    btn.classList.add('active');
                    activeFilter = btn.dataset.filter || 'all';
                    currentPage = 1;
                    render();
                });
            });

            render();
        }

        setupTablePagination({
            rowSelector: '#tabelPending tbody tr.pending-row',
            infoId: 'infoPending',
            pagingId: 'pagingPending',
            itemLabel: 'akun',
            perPage: 5
        });

        setupTablePagination({
            rowSelector: '#tabelPelanggan tbody tr.cust-row',
            infoId: 'infoPelanggan',
            pagingId: 'pagingPelanggan',
            itemLabel: 'pelanggan',
            searchInputId: 'cariPelanggan',
            filterContainerId: 'filterStatusPelanggan',
            emptyRowId: 'emptyCustRow',
            perPage: 5
        });
    });
</script>

<?php admin_page_footer(); ?>