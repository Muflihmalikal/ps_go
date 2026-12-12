<?php
require_once __DIR__ . '/_common.php';
require_role(['operator']);

$user = current_user();
[$branches, $branchId, $branch, $branchError] = admin_branch_context($pdo, $user);
$cari = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 60);
$rentals = [];
$error = null;

if ($branchId) {
    try {
        $filters = ['s.id_cabang = :branch', "s.status_sewa = 'selesai'"];
        $params = ['branch' => $branchId];
        if ($cari !== '') {
            $filters[] = '(s.id_sewa ILIKE :kode_q OR pelanggan.nama ILIKE :nama_q OR paket.nama_paket ILIKE :paket_q OR alloc.daftar_serial ILIKE :serial_q)';
            $term = '%' . $cari . '%';
            $params += ['kode_q' => $term, 'nama_q' => $term, 'paket_q' => $term, 'serial_q' => $term];
        }
        $statement = $pdo->prepare(
            "SELECT s.id_sewa, s.tipe_layanan, s.waktu_mulai,
                    s.waktu_kembali_rencana, s.waktu_kembali_aktual,
                    pelanggan.nama AS nama_pelanggan, paket.nama_paket,
                    alloc.daftar_serial
               FROM penyewaan s
               JOIN users pelanggan ON pelanggan.id_user = s.id_user
               JOIN paket_sewa paket ON paket.id_paket = s.id_paket
               LEFT JOIN LATERAL (
                    SELECT string_agg(u.kode_barcode, ', ' ORDER BY u.kode_barcode) AS daftar_serial
                      FROM penyewaan_unit pu
                      JOIN unit_ps u ON u.id_unit = pu.id_unit
                     WHERE pu.id_sewa = s.id_sewa
               ) alloc ON TRUE
              WHERE " . implode(' AND ', $filters) . "
              ORDER BY s.waktu_kembali_aktual DESC NULLS LAST, s.created_at DESC
              LIMIT 200"
        );
        $statement->execute($params);
        $rentals = $statement->fetchAll();
    } catch (PDOException $e) {
        error_log('Riwayat selesai operator gagal dimuat: ' . $e->getMessage());
        $error = 'Riwayat penyewaan selesai belum bisa dimuat. Coba muat ulang halaman.';
    }
}

admin_page_header('Riwayat Selesai', 'history', $branch, $branches, $branchId);
?>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Instrument+Sans:wght@400;500;600&family=Mulish:wght@600;700;800&family=Source+Code+Pro:wght@500;600&display=swap">

<div class="dash">
    <section class="ps-hero" aria-label="Riwayat sewa selesai">
        <div>
            <h2>Riwayat Selesai</h2>
            <p class="ps-hero-ket">Pesanan yang sudah check-out di cabang <?= admin_escape($branch['nama_cabang'] ?? '') ?> · hanya baca</p>
            <div class="ps-hero-meta">
                <span class="ps-pil"><i class="bi bi-check2-circle" aria-hidden="true"></i> <?= number_format(count($rentals), 0, ',', '.') ?> pesanan ditampilkan</span>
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
                    <p class="ps-card-ket">Maksimal 200 pesanan terbaru · tidak menampilkan nominal transaksi</p>
                </div>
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
            <?php else: ?>
                <div class="row row-cols-1 row-cols-md-2 row-cols-xl-3 g-3">
                    <?php foreach ($rentals as $rental): ?>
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
            <?php endif; ?>
        </section>
    <?php endif; ?>
</div>
<?php admin_page_footer(); ?>
