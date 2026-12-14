<?php
require_once __DIR__ . '/_common.php';
require_role(['owner', 'admin', 'operator']);

$user = current_user();
[$branches, $branchId, $branch, $branchError] = admin_branch_context($pdo, $user);
$q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 80);
$rows = [];
$error = null;

if ($branchId) {
    try {
        $filters = ['s.id_cabang = :branch'];
        $params = ['branch' => $branchId];
        if ($q !== '') {
            $filters[] = '(l.id_sewa ILIKE :q1 OR u.nama ILIKE :q2 OR op.nama ILIKE :q3 OR p.nama_paket ILIKE :q4)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $params['q1'] = $params['q2'] = $params['q3'] = $params['q4'] = $like;
        }

        $statement = $pdo->prepare(
            "SELECT l.id_log, l.id_sewa, l.jenis_log, l.foto_bukti, l.kondisi_unit, l.catatan, l.waktu_log,
                    u.nama AS nama_pelanggan, op.nama AS nama_operator,
                    p.nama_paket, c.nama_cabang
               FROM log_serah_terima l
               JOIN penyewaan s ON s.id_sewa = l.id_sewa
               JOIN cabang c ON c.id_cabang = s.id_cabang
               JOIN users u ON u.id_user = s.id_user
               JOIN users op ON op.id_user = l.id_operator
               JOIN paket_sewa p ON p.id_paket = s.id_paket
              WHERE " . implode(' AND ', $filters) . "
              ORDER BY l.waktu_log DESC, l.id_log DESC
              LIMIT 301"
        );
        $statement->execute($params);
        $rows = $statement->fetchAll();
    } catch (PDOException $e) {
        error_log('Log serah terima gagal dimuat: ' . $e->getMessage());
        $error = 'Log serah terima belum bisa dimuat. Coba muat ulang halaman.';
    }
}

$truncated = count($rows) > 300;
$rows = array_slice($rows, 0, 300);
admin_page_header('Log Serah Terima', 'handover', $branch, $branches, $branchId);
?>
<form method="get" class="card border-0 shadow-sm rounded-4 mb-4">
    <div class="card-body p-3 p-md-4">
        <div class="row g-2 align-items-end">
            <?php if ($branchId): ?>
                <input type="hidden" name="branch_id" value="<?= $branchId ?>">
            <?php endif; ?>
            <div class="col-md-9">
                <label class="form-label small fw-semibold" for="q">Cari riwayat</label>
                <input class="form-control" id="q" type="search" name="q" maxlength="80" value="<?= admin_escape($q) ?>" placeholder="Kode sewa, pelanggan, operator, atau paket">
            </div>
            <div class="col-md-3 d-grid">
                <button class="btn btn-primary" type="submit"><i class="bi bi-search me-1"></i> Cari</button>
            </div>
        </div>
    </div>
</form>

<?php if ($branchError): ?>
    <div class="alert alert-warning rounded-4"><?= admin_escape($branchError) ?></div>
<?php elseif ($error): ?>
    <div class="alert alert-warning rounded-4"><?= admin_escape($error) ?></div>
<?php elseif (!$rows): ?>
    <div class="card border-0 shadow-sm rounded-4"><div class="card-body p-4 text-muted">Belum ada riwayat serah terima yang cocok.</div></div>
<?php else: ?>
    <?php if ($truncated): ?>
        <div class="alert alert-info rounded-4">Hanya 300 log terbaru yang ditampilkan. Gunakan pencarian untuk mempersempit hasil.</div>
    <?php endif; ?>
    <div class="d-md-none d-flex flex-column gap-3" id="listLogSerahTerimaMobile">
        <?php foreach ($rows as $row):
            $isReturn = $row['jenis_log'] === 'pengembalian';
            $condition = match ($row['kondisi_unit']) {
                'maint' => 'Maintenance',
                'rusak' => 'Rusak',
                default => 'Baik',
            };
            $adaFoto = !empty($row['foto_bukti']) && $row['foto_bukti'] !== '-';
            $fotoUrl = $adaFoto ? 'bukti_serah_terima.php?id=' . (int)$row['id_log'] : '';
        ?>
            <article class="card border-0 shadow-sm rounded-4 log-serah-terima-card">
                <div class="card-body p-3">
                    <div class="d-flex justify-content-between gap-2">
                        <code class="text-primary fw-bold"><?= admin_escape($row['id_sewa']) ?></code>
                        <span class="badge <?= $isReturn ? 'bg-warning-subtle text-warning-emphasis' : 'bg-success-subtle text-success-emphasis' ?> rounded-pill">
                            <?= $isReturn ? 'Pengembalian' : 'Penyerahan' ?>
                        </span>
                    </div>
                    <h3 class="h6 fw-bold mt-3 mb-1"><?= admin_escape($row['nama_pelanggan']) ?></h3>
                    <p class="text-muted small mb-2"><?= admin_escape($row['nama_paket']) ?> · <?= admin_escape($row['nama_cabang']) ?></p>
                    <div class="small">
                        <div><strong>Operator:</strong> <?= admin_escape($row['nama_operator']) ?></div>
                        <div><strong>Kondisi:</strong> <?= admin_escape($condition) ?></div>
                        <div><strong>Waktu:</strong> <?= admin_escape(admin_format_datetime($row['waktu_log'])) ?></div>
                        <?php if ($row['catatan']): ?><div class="mt-2 text-muted"><?= admin_escape($row['catatan']) ?></div><?php endif; ?>
                    </div>
                    <?php if ($adaFoto): ?>
                        <div class="mt-3">
                            <button type="button"
                                class="btn btn-sm btn-outline-primary rounded-pill w-100 btn-lihat-foto-st"
                                data-bs-toggle="modal"
                                data-bs-target="#modalFotoSerahTerima"
                                data-foto="<?= admin_escape($fotoUrl) ?>"
                                data-kode="<?= admin_escape($row['id_sewa']) ?>"
                                data-jenis="<?= $isReturn ? 'Pengembalian' : 'Penyerahan' ?>">
                                <i class="bi bi-image me-1"></i> Lihat Foto Bukti
                            </button>
                        </div>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>

    <section class="card border-0 shadow-sm rounded-4 d-none d-md-block">
        <div class="table-responsive">
            <table class="table align-middle mb-0" id="tabelLogSerahTerima">
                <thead>
                    <tr>
                        <th>Waktu</th>
                        <th>Kode sewa</th>
                        <th>Pelanggan</th>
                        <th>Paket</th>
                        <th>Jenis</th>
                        <th>Operator</th>
                        <th>Kondisi</th>
                        <th>Foto Bukti</th>
                        <th>Catatan</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row):
                        $isReturn = $row['jenis_log'] === 'pengembalian';
                        $adaFoto  = !empty($row['foto_bukti']) && $row['foto_bukti'] !== '-';
                        $fotoUrl  = $adaFoto ? 'bukti_serah_terima.php?id=' . (int)$row['id_log'] : '';
                    ?>
                        <tr class="log-serah-terima-row">
                            <td class="text-nowrap"><?= admin_escape(admin_format_datetime($row['waktu_log'])) ?></td>
                            <td><code class="text-primary"><?= admin_escape($row['id_sewa']) ?></code></td>
                            <td><?= admin_escape($row['nama_pelanggan']) ?></td>
                            <td><?= admin_escape($row['nama_paket']) ?></td>
                            <td><?= $isReturn ? 'Pengembalian' : 'Penyerahan' ?></td>
                            <td><?= admin_escape($row['nama_operator']) ?></td>
                            <td><?= admin_escape(match ($row['kondisi_unit']) { 'maint' => 'Maintenance', 'rusak' => 'Rusak', default => 'Baik' }) ?></td>
                            <td class="text-nowrap">
                                <?php if ($adaFoto): ?>
                                    <button type="button"
                                        class="btn btn-sm btn-outline-primary rounded-pill btn-lihat-foto-st"
                                        data-bs-toggle="modal"
                                        data-bs-target="#modalFotoSerahTerima"
                                        data-foto="<?= admin_escape($fotoUrl) ?>"
                                        data-kode="<?= admin_escape($row['id_sewa']) ?>"
                                        data-jenis="<?= $isReturn ? 'Pengembalian' : 'Penyerahan' ?>">
                                        <i class="bi bi-image me-1"></i> Lihat Foto
                                    </button>
                                <?php else: ?>
                                    <span class="text-muted small">-</span>
                                <?php endif; ?>
                            </td>
                            <td><?= admin_escape($row['catatan'] ?: '-') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3 pt-1">
        <small class="text-muted" id="infoLogSerahTerima"></small>
        <ul class="pagination pagination-sm mb-0" id="pagingLogSerahTerima"></ul>
    </div>

    <div class="modal fade" id="modalFotoSerahTerima" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content rounded-4 border-0">
                <div class="modal-header border-0 pb-0">
                    <div>
                        <h5 class="modal-title fw-bold">Foto Bukti <span id="stFotoJenis"></span> · <span id="stFotoKode" class="text-primary"></span></h5>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <div class="modal-body text-center">
                    <a id="stFotoLink" href="#" target="_blank" rel="noopener" title="Buka ukuran penuh">
                        <img id="stFotoImg" src="" alt="Foto bukti serah terima" class="img-fluid rounded-3 border bg-light" style="max-height: 70vh; object-fit: contain;">
                    </a>
                    <small class="text-muted d-block mt-2">Klik gambar untuk membuka ukuran penuh di tab baru.</small>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">Tutup</button>
                </div>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            document.querySelectorAll('.btn-lihat-foto-st').forEach((btn) => {
                btn.addEventListener('click', () => {
                    const url = btn.dataset.foto || '';
                    document.getElementById('stFotoKode').textContent = btn.dataset.kode || '';
                    document.getElementById('stFotoJenis').textContent = btn.dataset.jenis || '';
                    document.getElementById('stFotoImg').src = url;
                    document.getElementById('stFotoLink').href = url;
                });
            });

            document.getElementById('modalFotoSerahTerima')?.addEventListener('hidden.bs.modal', () => {
                document.getElementById('stFotoImg').removeAttribute('src');
            });

            const allRows = Array.from(document.querySelectorAll('#tabelLogSerahTerima tbody tr.log-serah-terima-row'));
            const allCards = Array.from(document.querySelectorAll('#listLogSerahTerimaMobile article.log-serah-terima-card'));
            const infoEl = document.getElementById('infoLogSerahTerima');
            const pagingEl = document.getElementById('pagingLogSerahTerima');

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
                    'Menampilkan 0 log' :
                    `Menampilkan ${startIdx + 1}–${Math.min(endIdx, totalItems)} dari ${totalItems} log`;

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