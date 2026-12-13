<?php
require_once __DIR__ . '/_common.php';
require_role(['admin']);

$user = current_user();
[$branches, $branchId, $branch, $branchError] = admin_branch_context($pdo, $user);
$returnUrl = 'status-paket.php' . ($branchId ? admin_branch_query($branchId) : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$branchId || !verify_csrf_token()) {
        admin_flash(!$branchId ? ($branchError ?: 'Cabang belum ditentukan.') : 'Form kedaluwarsa. Muat ulang halaman, lalu coba lagi.');
    } else {
        $packageId = filter_var($_POST['id_paket'] ?? 0, FILTER_VALIDATE_INT);
        $override = (string) ($_POST['override_status'] ?? '');
        try {
            if (!$packageId || $packageId < 1 || !in_array($override, ['auto', 'Maintenance'], true)) {
                throw new InvalidArgumentException('Paket atau status tidak valid.');
            }

            $update = $pdo->prepare(
                'UPDATE paket_sewa
                    SET override_status = :status
                  WHERE id_paket = :id AND id_cabang = :branch AND is_active = TRUE'
            );
            $update->execute([
                'status' => $override,
                'id' => $packageId,
                'branch' => $branchId,
            ]);
            if ($update->rowCount() !== 1) {
                throw new InvalidArgumentException('Paket tidak ditemukan atau sudah tidak aktif.');
            }
            admin_flash($override === 'Maintenance'
                ? 'Paket berhasil ditutup sementara.'
                : 'Paket kembali mengikuti ketersediaan stok.');
        } catch (InvalidArgumentException $e) {
            admin_flash($e->getMessage());
        } catch (PDOException $e) {
            error_log('Perubahan status paket gagal: ' . $e->getMessage());
            admin_flash('Status paket gagal diperbarui. Silakan coba kembali.');
        }
    }

    header('Location: ' . $returnUrl);
    exit;
}

$packages = [];
$error = null;
if ($branchId) {
    try {
        $statement = $pdo->prepare(
            "SELECT p.id_paket, p.kode_paket, p.nama_paket, p.kategori,
                    p.override_status,
                    COALESCE(v.stok_tersedia, 0) AS stok_tersedia,
                    COUNT(u.id_unit) AS total_unit
               FROM paket_sewa p
               LEFT JOIN v_stok_paket v ON v.id_paket = p.id_paket
               LEFT JOIN unit_ps u ON u.id_paket = p.id_paket
              WHERE p.id_cabang = :branch AND p.is_active = TRUE
              GROUP BY p.id_paket, v.stok_tersedia
              ORDER BY p.kategori, p.nama_paket"
        );
        $statement->execute(['branch' => $branchId]);
        $packages = $statement->fetchAll();
    } catch (PDOException $e) {
        error_log('Daftar status paket gagal dimuat: ' . $e->getMessage());
        $error = 'Status paket belum bisa dimuat. Coba muat ulang halaman.';
    }
}

admin_page_header('Status Paket Cabang', 'packages', $branch, $branches, $branchId);
?>
<style>
    .status-paket-card {
        transition: border-color .15s ease, box-shadow .15s ease;
    }

    .status-paket-card:hover {
        box-shadow: 0 .35rem .9rem rgba(15, 23, 42, .08) !important;
    }

    .status-paket-table thead th {
        font-size: 0.78rem;
        letter-spacing: 0.03em;
        text-transform: uppercase;
    }
</style>

<section class="card border-0 shadow-sm rounded-4 mb-4">
    <div class="card-body p-3 p-md-4">
        <h2 class="h5 fw-bold text-dark mb-1">Status ketersediaan paket</h2>
        <p class="text-muted mb-0">
            Tutup sementara paket saat unit komponennya sedang maintenance. Status otomatis mengikuti stok jika tidak ditutup.
        </p>
    </div>
</section>

<?php if ($branchError): ?>
    <div class="alert alert-warning rounded-4"><?= admin_escape($branchError) ?></div>
<?php elseif ($error): ?>
    <div class="alert alert-warning rounded-4"><?= admin_escape($error) ?></div>
<?php elseif (!$packages): ?>
    <div class="card border-0 shadow-sm rounded-4">
        <div class="card-body p-4 text-muted text-center">Belum ada paket aktif di cabang ini.</div>
    </div>
<?php else: ?>
    <?php
    $preparedPackages = [];
    foreach ($packages as $package) {
        $maintenance = $package['override_status'] === 'Maintenance';
        $available = !$maintenance && (int) $package['stok_tersedia'] > 0;
        $nextStatus = $maintenance ? 'auto' : 'Maintenance';
        $badgeClass = $maintenance
            ? 'bg-danger-subtle text-danger-emphasis'
            : ($available ? 'bg-success-subtle text-success-emphasis' : 'bg-warning-subtle text-warning-emphasis');
        $badgeText = $maintenance
            ? 'Maintenance'
            : ($available ? 'Tersedia' : 'Habis / Disewa');
        $btnClass = $maintenance ? 'btn-outline-success' : 'btn-outline-danger';
        $btnLabel = $maintenance ? 'Aktifkan kembali' : 'Tutup sementara';

        $preparedPackages[] = [
            'raw'        => $package,
            'nextStatus' => $nextStatus,
            'badgeClass' => $badgeClass,
            'badgeText'  => $badgeText,
            'btnClass'   => $btnClass,
            'btnLabel'   => $btnLabel,
        ];
    }
    ?>

    <div class="d-md-none d-flex flex-column gap-3" id="listStatusPaketMobile">
        <?php foreach ($preparedPackages as $item):
            $package = $item['raw'];
        ?>
            <article class="card status-paket-card border-0 shadow-sm rounded-4 bg-white">
                <div class="card-body p-3">
                    <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                        <div class="d-flex align-items-center gap-2 min-w-0">
                            <span class="badge bg-primary-subtle text-primary-emphasis rounded-pill px-2 py-1">
                                <?= admin_escape(strtoupper($package['kategori'])) ?>
                            </span>
                            <code class="small text-muted text-truncate"><?= admin_escape($package['kode_paket']) ?></code>
                        </div>
                        <span class="badge <?= $item['badgeClass'] ?> rounded-pill px-3 py-1 flex-shrink-0">
                            <?= $item['badgeText'] ?>
                        </span>
                    </div>

                    <h3 class="h6 fw-bold text-dark mb-0"><?= admin_escape($package['nama_paket']) ?></h3>

                    <div class="d-flex justify-content-between align-items-center gap-2 border-top mt-3 pt-3">
                        <small class="text-muted">
                            Stok tersedia: <strong class="text-dark"><?= (int) $package['stok_tersedia'] ?></strong> set/unit
                        </small>
                        <form method="post" class="m-0">
                            <?= csrf_field() ?>
                            <input type="hidden" name="branch_id" value="<?= $branchId ?>">
                            <input type="hidden" name="id_paket" value="<?= (int) $package['id_paket'] ?>">
                            <input type="hidden" name="override_status" value="<?= admin_escape($item['nextStatus']) ?>">
                            <button class="btn btn-sm <?= $item['btnClass'] ?> rounded-pill px-3 fw-semibold" type="submit">
                                <?= $item['btnLabel'] ?>
                            </button>
                        </form>
                    </div>
                </div>
            </article>
        <?php endforeach; ?>
    </div>

    <section class="card border-0 shadow-sm rounded-4 d-none d-md-block">
        <div class="card-body p-3 p-md-4">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 status-paket-table" id="tabelStatusPaket">
                    <thead class="table-light text-muted">
                        <tr>
                            <th>Paket</th>
                            <th>Kategori</th>
                            <th>Stok tersedia</th>
                            <th>Status</th>
                            <th class="text-end">Tindakan</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($preparedPackages as $item):
                            $package = $item['raw'];
                        ?>
                            <tr class="status-paket-row">
                                <td>
                                    <div class="fw-bold text-dark"><?= admin_escape($package['nama_paket']) ?></div>
                                    <code class="small text-muted"><?= admin_escape($package['kode_paket']) ?></code>
                                </td>
                                <td class="text-nowrap">
                                    <span class="badge bg-primary-subtle text-primary-emphasis rounded-pill px-2 py-1">
                                        <?= admin_escape(strtoupper($package['kategori'])) ?>
                                    </span>
                                </td>
                                <td class="text-nowrap fw-semibold text-dark"><?= (int) $package['stok_tersedia'] ?> set/unit</td>
                                <td class="text-nowrap">
                                    <span class="badge <?= $item['badgeClass'] ?> rounded-pill px-3 py-1">
                                        <?= $item['badgeText'] ?>
                                    </span>
                                </td>
                                <td class="text-end text-nowrap">
                                    <form method="post" class="d-inline m-0">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="branch_id" value="<?= $branchId ?>">
                                        <input type="hidden" name="id_paket" value="<?= (int) $package['id_paket'] ?>">
                                        <input type="hidden" name="override_status" value="<?= admin_escape($item['nextStatus']) ?>">
                                        <button class="btn btn-sm <?= $item['btnClass'] ?> rounded-pill px-3 fw-semibold" type="submit">
                                            <?= $item['btnLabel'] ?>
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3 pt-1">
        <small class="text-muted" id="infoStatusPaket"></small>
        <ul class="pagination pagination-sm mb-0" id="pagingStatusPaket"></ul>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const allRows = Array.from(document.querySelectorAll('#tabelStatusPaket tbody tr.status-paket-row'));
            const allCards = Array.from(document.querySelectorAll('#listStatusPaketMobile article.status-paket-card'));
            const infoEl = document.getElementById('infoStatusPaket');
            const pagingEl = document.getElementById('pagingStatusPaket');

            if ((!allRows.length && !allCards.length) || !infoEl || !pagingEl) return;

            const DESKTOP_PER_PAGE = 5;
            const MOBILE_PER_PAGE = 2;
            const MOBILE_BREAKPOINT = 768;

            let currentPage = 1;
            const getPerPage = () => (window.innerWidth < MOBILE_BREAKPOINT ? MOBILE_PER_PAGE : DESKTOP_PER_PAGE);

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

            function renderPagination(totalPages) {
                pagingEl.innerHTML = '';
                if (totalPages <= 1) return;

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

            function render() {
                const perPage = getPerPage();
                const totalItems = Math.max(allRows.length, allCards.length);
                const totalPages = Math.max(1, Math.ceil(totalItems / perPage));
                if (currentPage > totalPages) currentPage = totalPages;

                const startIdx = (currentPage - 1) * perPage;
                const endIdx = startIdx + perPage;

                allRows.forEach((tr, idx) => {
                    tr.classList.toggle('d-none', idx < startIdx || idx >= endIdx);
                });

                allCards.forEach((card, idx) => {
                    card.classList.toggle('d-none', idx < startIdx || idx >= endIdx);
                });

                infoEl.textContent = totalItems === 0 ?
                    'Menampilkan 0 paket' :
                    `Menampilkan ${startIdx + 1}–${Math.min(endIdx, totalItems)} dari ${totalItems} paket`;

                renderPagination(totalPages);
            }

            let lastIsMobile = window.innerWidth < MOBILE_BREAKPOINT;
            window.addEventListener('resize', () => {
                const isMobile = window.innerWidth < MOBILE_BREAKPOINT;
                if (isMobile !== lastIsMobile) {
                    lastIsMobile = isMobile;
                    currentPage = 1;
                    render();
                }
            });

            render();
        });
    </script>
<?php endif; ?>
<?php admin_page_footer(); ?>