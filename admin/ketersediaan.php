<?php
require_once __DIR__ . '/_common.php';
require_role(['operator']);

$user = current_user();
[$branches, $branchId, $branch, $branchError] = admin_branch_context($pdo, $user);

$kategoriLabel = [
    'ps3' => 'PS3',
    'ps4' => 'PS4',
    'ps5' => 'PS5',
    'playbox' => 'PlayBox',
    'tv' => 'TV',
];
$statusLabel = [
    'tersedia' => 'Tersedia',
    'dipesan' => 'Dipesan',
    'disewa' => 'Sedang Disewa',
    'terlambat' => 'Terlambat',
    'maintenance' => 'Maintenance',
    'rusak' => 'Rusak',
];
$statusTone = [
    'tersedia' => 'success',
    'dipesan' => 'warning',
    'disewa' => 'primary',
    'terlambat' => 'danger',
    'maintenance' => 'danger',
    'rusak' => 'danger',
];

$filterKategori = (string) ($_GET['jenis'] ?? 'all');
$filterStatus = (string) ($_GET['status'] ?? 'all');
$cari = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 60);
if ($filterKategori !== 'all' && !isset($kategoriLabel[$filterKategori])) {
    $filterKategori = 'all';
}
if ($filterStatus !== 'all' && !isset($statusLabel[$filterStatus])) {
    $filterStatus = 'all';
}

$desktopPerPage = 5;
$mobilePerPage  = 2;
$hal = max(1, (int) ($_GET['hal'] ?? 1));

$units = [];
$error = null;
if ($branchId) {
    try {
        $statement = $pdo->prepare(
            "SELECT u.id_unit, u.kode_barcode, u.nama_unit_ruang, u.status_unit,
                    paket.kategori, paket.nama_paket,
                    cur.id_sewa AS sewa_kini, cur.status_sewa AS status_kini,
                    cur.waktu_kembali_rencana AS kembali_kini, cur.terlambat AS terlambat_kini,
                    nxt.id_sewa AS sewa_berikut, nxt.waktu_mulai AS mulai_berikut
               FROM unit_ps u
               JOIN paket_sewa paket ON paket.id_paket = u.id_paket
               LEFT JOIN LATERAL (
                    SELECT pu.id_sewa, s.status_sewa, pu.waktu_kembali_rencana,
                           (s.status_sewa = 'terlambat'
                            OR (s.status_sewa IN ('aktif', 'habis') AND pu.waktu_kembali_rencana < now())) AS terlambat
                      FROM penyewaan_unit pu
                      JOIN penyewaan s ON s.id_sewa = pu.id_sewa
                     WHERE pu.id_unit = u.id_unit
                       AND pu.aktif
                       AND s.status_sewa IN ('siap', 'diantar', 'sampai', 'aktif', 'habis', 'terlambat')
                       AND pu.waktu_mulai <= now()
                     ORDER BY pu.waktu_mulai DESC
                     LIMIT 1
               ) cur ON TRUE
               LEFT JOIN LATERAL (
                    SELECT pu.id_sewa, pu.waktu_mulai
                      FROM penyewaan_unit pu
                     WHERE pu.id_unit = u.id_unit
                       AND pu.aktif
                       AND pu.waktu_mulai > now()
                     ORDER BY pu.waktu_mulai
                     LIMIT 1
               ) nxt ON TRUE
              WHERE u.id_cabang = :branch
                AND paket.kategori IN ('ps3', 'ps4', 'ps5', 'playbox', 'tv')
              ORDER BY paket.kategori, u.kode_barcode"
        );
        $statement->execute(['branch' => $branchId]);
        foreach ($statement->fetchAll() as $unit) {
            $isLate = in_array($unit['terlambat_kini'], [true, 't', 'true', 1, '1'], true);
            $state = match (true) {
                $unit['status_unit'] === 'maintenance' => 'maintenance',
                $unit['status_unit'] === 'rusak' => 'rusak',
                $unit['sewa_kini'] !== null && $isLate => 'terlambat',
                $unit['sewa_kini'] !== null => 'disewa',
                $unit['sewa_berikut'] !== null => 'dipesan',
                default => 'tersedia',
            };
            $unit['state'] = $state;
            $unit['terlambat'] = $isLate;
            $units[] = $unit;
        }
    } catch (PDOException $e) {
        error_log('Ketersediaan unit operator gagal dimuat: ' . $e->getMessage());
        $error = 'Data ketersediaan unit belum bisa dimuat. Coba muat ulang halaman.';
    }
}

$counts = array_fill_keys(array_keys($statusLabel), 0);
foreach ($units as $unit) {
    $counts[$unit['state']]++;
}
$totalUnit = count($units);
$filtered = array_values(array_filter($units, function (array $unit) use ($filterKategori, $filterStatus, $cari): bool {
    if ($filterKategori !== 'all' && $unit['kategori'] !== $filterKategori) {
        return false;
    }
    if ($filterStatus !== 'all' && $unit['state'] !== $filterStatus) {
        return false;
    }
    if ($cari !== '') {
        $teks = $unit['kode_barcode'] . ' ' . $unit['nama_unit_ruang'] . ' ' . $unit['nama_paket'];
        if (mb_stripos($teks, $cari) === false) {
            return false;
        }
    }
    return true;
}));

$totalFiltered = count($filtered);
$totalPagesDesktop = max(1, (int) ceil($totalFiltered / $desktopPerPage));
$totalPagesMobile  = max(1, (int) ceil($totalFiltered / $mobilePerPage));
$maxPages = max($totalPagesDesktop, $totalPagesMobile);
if ($hal > $maxPages) {
    $hal = $maxPages;
}

$url = function (array $ubah = []) use ($filterKategori, $filterStatus, $cari, $branchId, $hal): string {
    $query = array_merge(
        ['branch_id' => $branchId, 'jenis' => $filterKategori, 'status' => $filterStatus, 'q' => $cari, 'hal' => $hal],
        $ubah
    );
    if (!array_key_exists('hal', $ubah) && count($ubah) > 0) {
        unset($query['hal']);
    }
    $query = array_filter($query, fn($value) => $value !== '' && $value !== 'all' && $value !== 0 && $value !== 1);
    return 'ketersediaan.php' . ($query ? '?' . http_build_query($query) : '');
};
$diperbarui = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('d M Y H:i') . ' WIB';

admin_page_header('Ketersediaan Unit', 'availability', $branch, $branches, $branchId);
?>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Instrument+Sans:wght@400;500;600&family=Mulish:wght@600;700;800&family=Source+Code+Pro:wght@500;600&display=swap">
<style>
    .ps-kpi-selaras {
        text-align: left;
        display: flex;
        flex-direction: column;
        gap: 6px;
        border-left-width: 4px !important;
        border-left-style: solid !important;
        border-radius: 12px;
        box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
    }
    .ps-kpi-selaras.ps-kpi-amber {
        border-left-color: #d97706 !important;
        background: linear-gradient(180deg, rgba(245, 158, 11, 0.08) 0%, #ffffff 48%) !important;
    }
    .ps-kpi-selaras.ps-kpi-biru {
        border-left-color: #0d6efd !important;
        background: linear-gradient(180deg, rgba(13, 110, 253, 0.08) 0%, #ffffff 48%) !important;
    }
    .ps-kpi-selaras.ps-kpi-koral {
        border-left-color: #dc2626 !important;
        background: linear-gradient(180deg, rgba(220, 38, 38, 0.08) 0%, #ffffff 48%) !important;
    }
    .ps-kpi-selaras.ps-kpi-hijau {
        border-left-color: #16a34a !important;
        background: linear-gradient(180deg, rgba(22, 163, 74, 0.08) 0%, #ffffff 48%) !important;
    }
    .ps-kpi-selaras .ps-kpi-ikon {
        width: 30px;
        height: 30px;
        border-radius: 999px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        font-size: 0.95rem;
    }
    .ps-kpi-selaras.ps-kpi-amber .ps-kpi-ikon {
        background: rgba(245, 158, 11, 0.16);
        color: #b45309;
    }
    .ps-kpi-selaras.ps-kpi-biru .ps-kpi-ikon {
        background: rgba(13, 110, 253, 0.14);
        color: #0d6efd;
    }
    .ps-kpi-selaras.ps-kpi-koral .ps-kpi-ikon {
        background: rgba(220, 38, 38, 0.14);
        color: #b91c1c;
    }
    .ps-kpi-selaras.ps-kpi-hijau .ps-kpi-ikon {
        background: rgba(22, 163, 74, 0.14);
        color: #15803d;
    }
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
    <section class="ps-hero" aria-label="Ketersediaan unit cabang">
        <div>
            <h2>Ketersediaan Unit</h2>
            <p class="ps-hero-ket">Status unit cabang <?= admin_escape($branch['nama_cabang'] ?? '') ?> · hanya baca</p>
            <div class="ps-hero-meta">
                <span class="ps-pil"><i class="bi bi-eye" aria-hidden="true"></i> Hanya baca</span>
                <span class="ps-pil tnum"><i class="bi bi-clock" aria-hidden="true"></i> Diperbarui <?= admin_escape($diperbarui) ?></span>
            </div>
        </div>
        <a href="<?= admin_escape($url()) ?>" class="ps-chip"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Muat ulang</a>
    </section>

    <?php if ($branchError): ?>
        <div class="alert alert-warning rounded-4" role="alert"><?= admin_escape($branchError) ?></div>
    <?php elseif ($error): ?>
        <div class="alert alert-warning rounded-4" role="alert"><?= admin_escape($error) ?></div>
    <?php else: ?>
        <div class="row g-3 mb-4">
            <?php foreach ([
                ['amber', 'bi-hdd-stack', 'Total Unit', $totalUnit],
                ['hijau', 'bi-check-circle', 'Tersedia', $counts['tersedia']],
                ['biru', 'bi-box-arrow-up-right', 'Dipesan / Disewa', $counts['dipesan'] + $counts['disewa']],
                ['koral', 'bi-tools', 'Terlambat / Perbaikan', $counts['terlambat'] + $counts['maintenance'] + $counts['rusak']],
            ] as [$tone, $icon, $label, $count]): ?>
                <div class="col-6 col-xl-3">
                    <div class="ps-kpi ps-kpi-selaras ps-kpi-<?= $tone ?>">
                        <div class="ps-kpi-head">
                            <span><?= admin_escape($label) ?></span>
                            <span class="ps-kpi-ikon"><i class="bi <?= $icon ?>" aria-hidden="true"></i></span>
                        </div>
                        <div class="ps-kpi-nilai"><?= number_format($count, 0, ',', '.') ?></div>
                        <div class="ps-kpi-ket">Dari <?= number_format($totalUnit, 0, ',', '.') ?> unit fisik</div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <section class="ps-card" aria-labelledby="judulDaftarUnit">
            <div class="ps-card-head">
                <div>
                    <h3 class="ps-card-judul" id="judulDaftarUnit">Status Unit</h3>
                    <p class="ps-card-ket">
                        <?= number_format($totalFiltered, 0, ',', '.') ?> unit cocok ·
                        <span class="d-none d-md-inline"><?= $desktopPerPage ?> unit per halaman</span>
                        <span class="d-md-none"><?= $mobilePerPage ?> unit per halaman</span>
                        · tidak ada tindakan perubahan stok
                    </p>
                </div>
                <span class="ps-card-angka"><?= number_format($totalFiltered, 0, ',', '.') ?> unit</span>
            </div>
            <form method="get" class="row g-2 mb-3">
                <input type="hidden" name="branch_id" value="<?= $branchId ?>">
                <div class="col-12 col-md-4">
                    <label class="form-label small fw-semibold" for="jenis">Jenis</label>
                    <select class="form-select" id="jenis" name="jenis">
                        <option value="all">Semua jenis</option>
                        <?php foreach ($kategoriLabel as $key => $label): ?>
                            <option value="<?= admin_escape($key) ?>" <?= $filterKategori === $key ? 'selected' : '' ?>><?= admin_escape($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12 col-md-4">
                    <label class="form-label small fw-semibold" for="status">Status</label>
                    <select class="form-select" id="status" name="status">
                        <option value="all">Semua status</option>
                        <?php foreach ($statusLabel as $key => $label): ?>
                            <option value="<?= admin_escape($key) ?>" <?= $filterStatus === $key ? 'selected' : '' ?>><?= admin_escape($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12 col-md-4">
                    <label class="form-label small fw-semibold" for="q">Cari unit</label>
                    <div class="input-group">
                        <input class="form-control" id="q" name="q" value="<?= admin_escape($cari) ?>" placeholder="Barcode, ruang, atau paket">
                        <button class="btn btn-primary" type="submit"><i class="bi bi-search" aria-hidden="true"></i><span class="visually-hidden">Cari</span></button>
                    </div>
                </div>
            </form>

            <?php if (!$filtered): ?>
                <p class="ps-kosong">Tidak ada unit yang cocok dengan filter ini.</p>
            <?php else:
                $halDesktop = min($hal, $totalPagesDesktop);
                $halMobile  = min($hal, $totalPagesMobile);
                $tampilDesktop = array_slice($filtered, ($halDesktop - 1) * $desktopPerPage, $desktopPerPage);
                $tampilMobile  = array_slice($filtered, ($halMobile - 1) * $mobilePerPage, $mobilePerPage);
            ?>
                <!-- DESKTOP: TABEL (5 per halaman) -->
                <div class="ps-tabel-bungkus d-none d-md-block" style="margin-top: 0;">
                    <table class="ps-tabel ps-tabel-lega ps-tabel-bersih">
                        <thead>
                            <tr>
                                <th scope="col">Unit / Ruang</th>
                                <th scope="col">Jenis</th>
                                <th scope="col">Barcode</th>
                                <th scope="col">Paket</th>
                                <th scope="col">Status</th>
                                <th scope="col">Jadwal</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($tampilDesktop as $unit): ?>
                                <?php
                                $labelState = $unit['state'] === 'disewa' && in_array($unit['status_kini'], ['siap', 'diantar', 'sampai'], true)
                                    ? 'Siap Diserahkan'
                                    : $statusLabel[$unit['state']];
                                ?>
                                <tr>
                                    <td><strong><?= admin_escape($unit['nama_unit_ruang']) ?></strong></td>
                                    <td><span class="badge text-bg-light border"><?= admin_escape($kategoriLabel[$unit['kategori']] ?? strtoupper($unit['kategori'])) ?></span></td>
                                    <td><code><?= admin_escape($unit['kode_barcode']) ?></code></td>
                                    <td><?= admin_escape($unit['nama_paket']) ?></td>
                                    <td><span class="badge bg-<?= $statusTone[$unit['state']] ?>-subtle text-<?= $statusTone[$unit['state']] ?>-emphasis rounded-pill"><?= admin_escape($labelState) ?></span></td>
                                    <td class="tnum small">
                                        <?php if ($unit['sewa_kini'] !== null): ?>
                                            Kembali: <?= admin_escape(admin_format_datetime($unit['kembali_kini'])) ?>
                                        <?php elseif ($unit['sewa_berikut'] !== null): ?>
                                            Berikutnya: <?= admin_escape(admin_format_datetime($unit['mulai_berikut'])) ?>
                                        <?php else: ?>
                                            <span class="text-muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($totalPagesDesktop > 1): ?>
                    <nav class="d-none d-md-flex flex-wrap justify-content-between align-items-center gap-2 mt-3 pt-3" style="border-top: 1px solid var(--ps-surface-high);" aria-label="Navigasi halaman status unit desktop">
                        <span class="ps-card-ket tnum">
                            Halaman <?= (int) $halDesktop ?> dari <?= (int) $totalPagesDesktop ?> · <?= (int) $totalFiltered ?> unit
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
                    <?php foreach ($tampilMobile as $unit): ?>
                        <?php
                        $labelState = $unit['state'] === 'disewa' && in_array($unit['status_kini'], ['siap', 'diantar', 'sampai'], true)
                            ? 'Siap Diserahkan'
                            : $statusLabel[$unit['state']];
                        ?>
                        <article class="col">
                            <div class="card h-100 border rounded-4 shadow-sm">
                                <div class="card-body">
                                    <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
                                        <div>
                                            <span class="badge text-bg-light border"><?= admin_escape($kategoriLabel[$unit['kategori']] ?? strtoupper($unit['kategori'])) ?></span>
                                            <h4 class="h6 fw-bold mt-2 mb-0"><?= admin_escape($unit['nama_unit_ruang']) ?></h4>
                                        </div>
                                        <span class="badge bg-<?= $statusTone[$unit['state']] ?>-subtle text-<?= $statusTone[$unit['state']] ?>-emphasis rounded-pill"><?= admin_escape($labelState) ?></span>
                                    </div>
                                    <dl class="small mb-0">
                                        <div class="d-flex justify-content-between gap-2 py-1 border-top">
                                            <dt class="text-muted fw-normal">Barcode</dt>
                                            <dd class="mb-0"><code><?= admin_escape($unit['kode_barcode']) ?></code></dd>
                                        </div>
                                        <div class="d-flex justify-content-between gap-2 py-1 border-top">
                                            <dt class="text-muted fw-normal">Paket</dt>
                                            <dd class="mb-0 text-end"><?= admin_escape($unit['nama_paket']) ?></dd>
                                        </div>
                                        <?php if ($unit['sewa_kini'] !== null): ?>
                                            <div class="d-flex justify-content-between gap-2 py-1 border-top">
                                                <dt class="text-muted fw-normal">Kembali</dt>
                                                <dd class="mb-0 text-end"><?= admin_escape(admin_format_datetime($unit['kembali_kini'])) ?></dd>
                                            </div>
                                        <?php elseif ($unit['sewa_berikut'] !== null): ?>
                                            <div class="d-flex justify-content-between gap-2 py-1 border-top">
                                                <dt class="text-muted fw-normal">Jadwal berikutnya</dt>
                                                <dd class="mb-0 text-end"><?= admin_escape(admin_format_datetime($unit['mulai_berikut'])) ?></dd>
                                            </div>
                                        <?php endif; ?>
                                    </dl>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>

                <?php if ($totalPagesMobile > 1): ?>
                    <nav class="d-flex d-md-none flex-wrap justify-content-between align-items-center gap-2 mt-3 pt-3" style="border-top: 1px solid var(--ps-surface-high);" aria-label="Navigasi halaman status unit mobile">
                        <span class="ps-card-ket tnum">
                            Halaman <?= (int) $halMobile ?> dari <?= (int) $totalPagesMobile ?> · <?= (int) $totalFiltered ?> unit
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