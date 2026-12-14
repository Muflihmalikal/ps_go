<?php
require_once __DIR__ . '/_common.php';
require_role(['operator']);

$user = current_user();
[$branches, $branchId, $branch, $branchError] = admin_branch_context($pdo, $user);
$cari = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 60);

$desktopPerPage = 10;
$mobilePerPage  = 2;
$hal = max(1, (int) ($_GET['hal'] ?? 1));

$rentals = [];
$error = null;
$totalItems = 0;
$totalPagesDesktop = 1;
$totalPagesMobile  = 1;

if ($branchId) {
    try {
        $filters = ['s.id_cabang = :branch', "s.status_sewa = 'selesai'"];
        $params = ['branch' => $branchId];
        if ($cari !== '') {
            $filters[] = '(s.id_sewa ILIKE :kode_q OR pelanggan.nama ILIKE :nama_q OR paket.nama_paket ILIKE :paket_q OR alloc.daftar_serial ILIKE :serial_q)';
            $term = '%' . addcslashes($cari, '%_\\') . '%';
            $params += ['kode_q' => $term, 'nama_q' => $term, 'paket_q' => $term, 'serial_q' => $term];
        }

        $fromSql = "FROM penyewaan s
                    JOIN users pelanggan ON pelanggan.id_user = s.id_user
                    JOIN paket_sewa paket ON paket.id_paket = s.id_paket
                    LEFT JOIN LATERAL (
                         SELECT string_agg(u.kode_barcode, ', ' ORDER BY u.kode_barcode) AS daftar_serial
                           FROM penyewaan_unit pu
                           JOIN unit_ps u ON u.id_unit = pu.id_unit
                          WHERE pu.id_sewa = s.id_sewa
                    ) alloc ON TRUE";
        $whereSql = ' WHERE ' . implode(' AND ', $filters);

        $stCount = $pdo->prepare("SELECT COUNT(*) {$fromSql}{$whereSql}");
        $stCount->execute($params);
        $totalItems = (int) $stCount->fetchColumn();
        $totalPagesDesktop = max(1, (int) ceil($totalItems / $desktopPerPage));
        $totalPagesMobile  = max(1, (int) ceil($totalItems / $mobilePerPage));
        $maxPages = max($totalPagesDesktop, $totalPagesMobile);
        if ($hal > $maxPages) {
            $hal = $maxPages;
        }

        $statement = $pdo->prepare(
            "SELECT s.id_sewa, s.tipe_layanan, s.waktu_mulai,
                    s.waktu_kembali_rencana, s.waktu_kembali_aktual,
                    pelanggan.nama AS nama_pelanggan, paket.nama_paket,
                    alloc.daftar_serial
               {$fromSql}
               {$whereSql}
              ORDER BY s.waktu_kembali_aktual DESC NULLS LAST, s.created_at DESC"
        );
        foreach ($params as $k => $v) {
            $statement->bindValue($k, $v);
        }
        $statement->execute();
        $rentals = $statement->fetchAll();
    } catch (PDOException $e) {
        error_log('Riwayat selesai operator gagal dimuat: ' . $e->getMessage());
        $error = 'Riwayat penyewaan selesai belum bisa dimuat. Coba muat ulang halaman.';
    }
}

$url = function (array $ubah = []) use ($cari, $branchId, $hal): string {
    $query = array_merge(
        ['branch_id' => $branchId, 'q' => $cari, 'hal' => $hal],
        $ubah
    );
    if (!array_key_exists('hal', $ubah) && count($ubah) > 0) {
        unset($query['hal']);
    }
    $query = array_filter($query, fn($value) => $value !== '' && $value !== 0 && $value !== 1);
    return 'riwayat-selesai.php' . ($query ? '?' . http_build_query($query) : '');
};

admin_page_header('Riwayat Selesai', 'history', $branch, $branches, $branchId);
?>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Instrument+Sans:wght@400;500;600&family=Mulish:wght@600;700;800&family=Source+Code+Pro:wght@500;600&display=swap">
<style>
    .ps-tabel-bersih {
        background-color: #ffffff;
    }
    .ps-tabel-bersih thead th {
        background-color: #f8f9fa !important;
        color: #111827 !important;
        font-size: 0.78rem;
        font-weight: 600;
        letter-spacing: 0.03em;
        border-bottom: 1px solid #e9ecef !important;
        background-image: none !important;
        box-shadow: none !important;
    }
    .ps-tabel-bersih tbody tr,
    .ps-tabel-bersih tbody td {
        background-color: #ffffff !important;
        background-image: none !important;
        box-shadow: none !important;
    }
    .ps-tabel-bersih tbody tr:hover td {
        background-color: #f8f9fa !important;
    }
    .ps-pager-group {
        display: inline-flex;
        align-items: stretch;
        border-radius: 6px;
        overflow: hidden;
        border: 1px solid #d1d5db;
        background: #ffffff;
    }
    .ps-pager-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 34px;
        height: 34px;
        padding: 0 10px;
        font-size: 0.875rem;
        font-weight: 500;
        text-decoration: none;
        color: #0d6efd;
        background: #ffffff;
        border-right: 1px solid #d1d5db;
        line-height: 1;
    }
    .ps-pager-btn:last-child {
        border-right: none;
    }
    .ps-pager-btn:hover:not(.is-disabled):not(.is-active) {
        background: #f3f4f6;
        color: #0a58ca;
    }
    .ps-pager-btn.is-active {
        background: #0d6efd;
        color: #ffffff;
        font-weight: 600;
    }
    .ps-pager-btn.is-disabled {
        background: #f3f4f6;
        color: #6b7280;
        pointer-events: none;
    }
</style>

<div class="dash">
    <section class="ps-hero" aria-label="Riwayat sewa selesai">
        <div>
            <h2>Riwayat Selesai</h2>
            <p class="ps-hero-ket">Pesanan yang sudah check-out di cabang <?= admin_escape($branch['nama_cabang'] ?? '') ?> · hanya baca</p>
            <div class="ps-hero-meta">
                <span class="ps-pil"><i class="bi bi-check2-circle" aria-hidden="true"></i> <?= number_format($totalItems, 0, ',', '.') ?> pesanan selesai</span>
                <span class="ps-pil"><i class="bi bi-eye" aria-hidden="true"></i> Hanya baca</span>
            </div>
        </div>
        <nav class="d-flex flex-wrap gap-2" aria-label="Akses informasi">
            <a href="<?= admin_escape('ketersediaan.php' . ($branchId ? admin_branch_query($branchId) : '')) ?>" class="ps-chip"><i class="bi bi-controller" aria-hidden="true"></i> Ketersediaan Unit</a>
            <a href="<?= admin_escape('penyewaan.php' . ($branchId ? admin_branch_query($branchId) : '')) ?>" class="ps-chip"><i class="bi bi-card-list" aria-hidden="true"></i> Penyewaan</a>
        </nav>
    </section>

    <?php if ($branchError): ?>
        <div class="alert alert-warning rounded-4" role="alert"><?= admin_escape($branchError) ?></div>
    <?php elseif ($error): ?>
        <div class="alert alert-warning rounded-4" role="alert"><?= admin_escape($error) ?></div>
    <?php else: ?>
        <section class="ps-card" aria-labelledby="judulRiwayatSelesai">
            <div class="ps-card-head">
                <div>
                    <h3 class="ps-card-judul" id="judulRiwayatSelesai">Pesanan Selesai</h3>
                </div>
                <span class="ps-card-angka"><?= number_format($totalItems, 0, ',', '.') ?> pesanan</span>
            </div>
            <form method="get" class="mb-3">
                <input type="hidden" name="branch_id" value="<?= $branchId ?>">
                <label class="form-label small fw-semibold" for="q">Cari pesanan, pelanggan, paket, atau barcode</label>
                <div class="input-group">
                    <input class="form-control" id="q" name="q" value="<?= admin_escape($cari) ?>" placeholder="Contoh: kode pesanan atau nama pelanggan">
                    <button class="btn btn-primary" type="submit"><i class="bi bi-search" aria-hidden="true"></i><span class="visually-hidden">Cari</span></button>
                </div>
            </form>

            <?php if (!$rentals): ?>
                <p class="ps-kosong">Belum ada riwayat selesai yang cocok dengan pencarian.</p>
            <?php else:
                $halDesktop = min($hal, $totalPagesDesktop);
                $halMobile  = min($hal, $totalPagesMobile);
                $tampilDesktop = array_slice($rentals, ($halDesktop - 1) * $desktopPerPage, $desktopPerPage);
                $tampilMobile  = array_slice($rentals, ($halMobile - 1) * $mobilePerPage, $mobilePerPage);
            ?>
                <!-- DESKTOP: TABEL (10 per halaman) -->
                <div class="ps-tabel-bungkus d-none d-md-block" style="margin-top: 0;">
                    <table class="ps-tabel ps-tabel-lega ps-tabel-bersih">
                        <thead>
                            <tr>
                                <th scope="col">Kode</th>
                                <th scope="col">Pelanggan</th>
                                <th scope="col">Paket</th>
                                <th scope="col">Layanan</th>
                                <th scope="col">Unit</th>
                                <th scope="col">Mulai</th>
                                <th scope="col">Check-out</th>
                                <th scope="col">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($tampilDesktop as $rental): ?>
                                <tr>
                                    <td><code class="text-primary fw-semibold"><?= admin_escape($rental['id_sewa']) ?></code></td>
                                    <td><strong><?= admin_escape($rental['nama_pelanggan']) ?></strong></td>
                                    <td><?= admin_escape($rental['nama_paket']) ?></td>
                                    <td><?= admin_escape(ucfirst($rental['tipe_layanan'])) ?></td>
                                    <td><code><?= admin_escape($rental['daftar_serial'] ?: '-') ?></code></td>
                                    <td class="tnum small"><?= admin_escape(admin_format_datetime($rental['waktu_mulai'])) ?></td>
                                    <td class="tnum small"><?= admin_escape(admin_format_datetime($rental['waktu_kembali_aktual'])) ?></td>
                                    <td><span class="badge bg-success-subtle text-success-emphasis rounded-pill">Selesai</span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($totalPagesDesktop > 1): ?>
                    <nav class="d-none d-md-flex flex-wrap justify-content-between align-items-center gap-2 mt-3 pt-3" style="border-top: 1px solid var(--ps-surface-high);" aria-label="Navigasi halaman riwayat selesai desktop">
                        <span class="ps-card-ket tnum">
                            Halaman <?= (int) $halDesktop ?> dari <?= (int) $totalPagesDesktop ?> · <?= (int) $totalItems ?> pesanan
                        </span>
                        <div class="ps-pager-group tnum" role="group" aria-label="Halaman">
                            <a href="<?= admin_escape($url(['hal' => max(1, $halDesktop - 1)])) ?>"
                               class="ps-pager-btn <?= $halDesktop <= 1 ? 'is-disabled' : '' ?>"
                               <?= $halDesktop <= 1 ? 'aria-disabled="true" tabindex="-1"' : '' ?>
                               aria-label="Halaman sebelumnya">«</a>
                            <?php for ($i = 1; $i <= $totalPagesDesktop; $i++): ?>
                                <a href="<?= admin_escape($url(['hal' => $i])) ?>"
                                   class="ps-pager-btn <?= $i === (int) $halDesktop ? 'is-active' : '' ?>"
                                   <?= $i === (int) $halDesktop ? 'aria-current="page"' : '' ?>>
                                    <?= $i ?>
                                </a>
                            <?php endfor; ?>
                            <a href="<?= admin_escape($url(['hal' => min($totalPagesDesktop, $halDesktop + 1)])) ?>"
                               class="ps-pager-btn <?= $halDesktop >= $totalPagesDesktop ? 'is-disabled' : '' ?>"
                               <?= $halDesktop >= $totalPagesDesktop ? 'aria-disabled="true" tabindex="-1"' : '' ?>
                               aria-label="Halaman berikutnya">»</a>
                        </div>
                    </nav>
                <?php endif; ?>

                <!-- MOBILE: CARD (2 per halaman) -->
                <div class="d-md-none row row-cols-1 g-3">
                    <?php foreach ($tampilMobile as $rental): ?>
                        <article class="col">
                            <div class="card h-100 border rounded-4 shadow-sm">
                                <div class="card-body">
                                    <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
                                        <div>
                                            <code class="text-primary fw-semibold"><?= admin_escape($rental['id_sewa']) ?></code>
                                            <h4 class="h6 fw-bold mt-2 mb-0"><?= admin_escape($rental['nama_pelanggan']) ?></h4>
                                        </div>
                                        <span class="badge bg-success-subtle text-success-emphasis rounded-pill">Selesai</span>
                                    </div>
                                    <dl class="small mb-0">
                                        <div class="d-flex justify-content-between gap-2 py-1 border-top">
                                            <dt class="text-muted fw-normal">Paket</dt>
                                            <dd class="mb-0 text-end"><?= admin_escape($rental['nama_paket']) ?></dd>
                                        </div>
                                        <div class="d-flex justify-content-between gap-2 py-1 border-top">
                                            <dt class="text-muted fw-normal">Layanan</dt>
                                            <dd class="mb-0 text-end"><?= admin_escape(ucfirst($rental['tipe_layanan'])) ?></dd>
                                        </div>
                                        <div class="d-flex justify-content-between gap-2 py-1 border-top">
                                            <dt class="text-muted fw-normal">Unit</dt>
                                            <dd class="mb-0 text-end"><?= admin_escape($rental['daftar_serial'] ?: '-') ?></dd>
                                        </div>
                                        <div class="d-flex justify-content-between gap-2 py-1 border-top">
                                            <dt class="text-muted fw-normal">Mulai</dt>
                                            <dd class="mb-0 text-end"><?= admin_escape(admin_format_datetime($rental['waktu_mulai'])) ?></dd>
                                        </div>
                                        <div class="d-flex justify-content-between gap-2 py-1 border-top">
                                            <dt class="text-muted fw-normal">Check-out</dt>
                                            <dd class="mb-0 text-end"><?= admin_escape(admin_format_datetime($rental['waktu_kembali_aktual'])) ?></dd>
                                        </div>
                                    </dl>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>

                <?php if ($totalPagesMobile > 1): ?>
                    <nav class="d-flex d-md-none flex-wrap justify-content-between align-items-center gap-2 mt-3 pt-3" style="border-top: 1px solid var(--ps-surface-high);" aria-label="Navigasi halaman riwayat selesai mobile">
                        <span class="ps-card-ket tnum">
                            Halaman <?= (int) $halMobile ?> dari <?= (int) $totalPagesMobile ?> · <?= (int) $totalItems ?> pesanan
                        </span>
                        <div class="ps-pager-group tnum" role="group" aria-label="Halaman">
                            <a href="<?= admin_escape($url(['hal' => max(1, $halMobile - 1)])) ?>"
                               class="ps-pager-btn <?= $halMobile <= 1 ? 'is-disabled' : '' ?>"
                               <?= $halMobile <= 1 ? 'aria-disabled="true" tabindex="-1"' : '' ?>
                               aria-label="Halaman sebelumnya">«</a>
                            <?php for ($i = 1; $i <= $totalPagesMobile; $i++): ?>
                                <a href="<?= admin_escape($url(['hal' => $i])) ?>"
                                   class="ps-pager-btn <?= $i === (int) $halMobile ? 'is-active' : '' ?>"
                                   <?= $i === (int) $halMobile ? 'aria-current="page"' : '' ?>>
                                    <?= $i ?>
                                </a>
                            <?php endfor; ?>
                            <a href="<?= admin_escape($url(['hal' => min($totalPagesMobile, $halMobile + 1)])) ?>"
                               class="ps-pager-btn <?= $halMobile >= $totalPagesMobile ? 'is-disabled' : '' ?>"
                               <?= $halMobile >= $totalPagesMobile ? 'aria-disabled="true" tabindex="-1"' : '' ?>
                               aria-label="Halaman berikutnya">»</a>
                        </div>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</div>
<?php admin_page_footer(); ?>