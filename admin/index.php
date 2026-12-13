<?php
require_once __DIR__ . '/_common.php';

function dashboard_owner_data(PDO $pdo, int $hari): array
{
    $sampai  = new DateTimeImmutable('today', new DateTimeZone('Asia/Jakarta'));
    $dari    = $sampai->modify('-' . ($hari - 1) . ' days');
    $rentang = ['dari' => $dari->format('Y-m-d'), 'sampai' => $sampai->format('Y-m-d')];

    $sqlOmzet = <<<'SQL_OMZET'
        WITH r AS (
            SELECT CAST(:dari AS date) AS dari, CAST(:sampai AS date) AS sampai
        ), sewa AS (
            SELECT p.id_cabang,
                   SUM(p.total_biaya) AS omzet_sewa,
                   COUNT(*)           AS jumlah_sewa
              FROM penyewaan p
              JOIN pembayaran b ON b.id_sewa = p.id_sewa AND b.status_bayar = 'lunas'
             CROSS JOIN r
             WHERE p.status_sewa NOT IN ('ditolak', 'dibatalkan')
               AND (p.waktu_mulai AT TIME ZONE 'Asia/Jakarta')::date BETWEEN r.dari AND r.sampai
             GROUP BY p.id_cabang
        ), denda_lunas AS (
            SELECT p.id_cabang, SUM(d.total_denda) AS omzet_denda
              FROM denda d
              JOIN penyewaan p ON p.id_sewa = d.id_sewa
             CROSS JOIN r
             WHERE d.status_denda = 'lunas'
               AND (d.waktu_bayar AT TIME ZONE 'Asia/Jakarta')::date BETWEEN r.dari AND r.sampai
             GROUP BY p.id_cabang
        )
        SELECT c.id_cabang,
               c.nama_cabang,
               COALESCE(s.omzet_sewa, 0)   AS omzet_sewa,
               COALESCE(s.jumlah_sewa, 0)  AS jumlah_sewa,
               COALESCE(dl.omzet_denda, 0) AS omzet_denda
          FROM cabang c
          LEFT JOIN sewa s         ON s.id_cabang  = c.id_cabang
          LEFT JOIN denda_lunas dl ON dl.id_cabang = c.id_cabang
         WHERE c.is_active
         ORDER BY COALESCE(s.omzet_sewa, 0) + COALESCE(dl.omzet_denda, 0) DESC, c.nama_cabang
        SQL_OMZET;

    $sqlTren = <<<'SQL_TREN'
        SELECT to_char(h.tgl, 'YYYY-MM-DD') AS tgl,
               c.id_cabang,
               COUNT(p.id_sewa)             AS jumlah
          FROM cabang c
         CROSS JOIN generate_series(CAST(:dari AS date), CAST(:sampai AS date), interval '1 day') AS h(tgl)
          LEFT JOIN penyewaan p
                 ON p.id_cabang = c.id_cabang
                AND (p.waktu_mulai AT TIME ZONE 'Asia/Jakarta')::date = h.tgl::date
                AND p.status_sewa NOT IN ('menunggu', 'ditolak', 'dibatalkan')
         WHERE c.is_active
         GROUP BY h.tgl, c.id_cabang
         ORDER BY h.tgl, c.id_cabang
        SQL_TREN;

    $sqlOkupansi = <<<'SQL_OKUPANSI'
        WITH unit AS (
            SELECT u.id_unit, c.id_cabang, c.nama_cabang, ps.kategori,
                   (u.status_unit IN ('tersedia', 'disewa')) AS beroperasi,
                   EXISTS (
                       SELECT 1
                         FROM penyewaan_unit pu
                         JOIN penyewaan s ON s.id_sewa = pu.id_sewa
                        WHERE pu.id_unit = u.id_unit
                          AND pu.aktif
                          AND s.status_sewa IN ('siap', 'diantar', 'sampai', 'aktif', 'habis', 'terlambat')
                          AND pu.waktu_mulai <= now()
                   ) AS terpakai
              FROM unit_ps u
              JOIN paket_sewa ps ON ps.id_paket = u.id_paket
              JOIN cabang c      ON c.id_cabang = u.id_cabang AND c.is_active
             WHERE ps.kategori IN ('ps3', 'ps4', 'ps5', 'playbox')
        )
        SELECT kategori, id_cabang, nama_cabang,
               COUNT(*) FILTER (WHERE beroperasi)             AS total_unit,
               COUNT(*) FILTER (WHERE beroperasi AND terpakai) AS unit_terpakai
          FROM unit
         GROUP BY kategori, id_cabang, nama_cabang
         ORDER BY nama_cabang
        SQL_OKUPANSI;

    $sqlTunggakan = <<<'SQL_TUNGGAKAN'
        SELECT COUNT(*)                         AS jumlah,
               COALESCE(SUM(d.total_denda), 0)  AS total
          FROM denda d
          JOIN penyewaan p ON p.id_sewa = d.id_sewa
          JOIN cabang c    ON c.id_cabang = p.id_cabang AND c.is_active
         WHERE d.status_denda = 'belum_bayar'
        SQL_TUNGGAKAN;

    $st = $pdo->prepare($sqlOmzet);
    $st->execute($rentang);
    $omzet = [];
    $namaCabang = [];
    foreach ($st->fetchAll() as $r) {
        $omzet[] = [
            'nama'   => (string) $r['nama_cabang'],
            'sewa'   => (float) $r['omzet_sewa'],
            'denda'  => (float) $r['omzet_denda'],
            'jumlah' => (int) $r['jumlah_sewa'],
        ];
        $namaCabang[(int) $r['id_cabang']] = (string) $r['nama_cabang'];
    }

    $st = $pdo->prepare($sqlTren);
    $st->execute($rentang);
    $labels = [];
    $deret  = [];
    foreach ($st->fetchAll() as $r) {
        $labels[$r['tgl']] = true;
        $deret[(int) $r['id_cabang']][] = (int) $r['jumlah'];
    }
    $labelTampil = [];
    foreach (array_keys($labels) as $tgl) {
        $labelTampil[] = (new DateTimeImmutable($tgl))->format('d M');
    }
    $series = [];
    foreach ($deret as $idCabang => $data) {
        $series[] = ['nama' => $namaCabang[$idCabang] ?? ('Cabang ' . $idCabang), 'data' => $data];
    }

    $okupansi = [];
    foreach (['ps3' => 'PS3', 'ps4' => 'PS4', 'ps5' => 'PS5', 'playbox' => 'PlayBox'] as $kode => $label) {
        $okupansi[$kode] = ['label' => $label, 'total' => 0, 'terpakai' => 0, 'cabang' => []];
    }
    $st = $pdo->query($sqlOkupansi);
    foreach ($st->fetchAll() as $r) {
        $k = $r['kategori'];
        if (!isset($okupansi[$k])) {
            continue;
        }
        $total = (int) $r['total_unit'];
        $pakai = (int) $r['unit_terpakai'];
        $okupansi[$k]['total']    += $total;
        $okupansi[$k]['terpakai'] += $pakai;
        $okupansi[$k]['cabang'][]  = ['nama' => (string) $r['nama_cabang'], 'total' => $total, 'terpakai' => $pakai];
    }
    foreach ($okupansi as &$o) {
        $o['persen'] = $o['total'] > 0 ? (int) round($o['terpakai'] / $o['total'] * 100) : null;
    }
    unset($o);

    $tg = $pdo->query($sqlTunggakan)->fetch();

    return [
        'dari'      => $dari,
        'sampai'    => $sampai,
        'omzet'     => $omzet,
        'tren'      => ['labels' => $labelTampil, 'series' => $series],
        'okupansi'  => $okupansi,
        'tunggakan' => ['jumlah' => (int) ($tg['jumlah'] ?? 0), 'total' => (float) ($tg['total'] ?? 0)],
    ];
}

function dashboard_branch_data(PDO $pdo, int $branchId, bool $canViewRevenue, int $perPage = 3, int $page = 1): array
{
    $perPage = in_array($perPage, [2, 3], true) ? $perPage : 3;
    $page    = max(1, $page);

    $summary = $pdo->prepare(
        "SELECT
                COUNT(*) FILTER (
                    WHERE s.status_sewa = 'menunggu'
                ) AS menunggu_verifikasi,
                COUNT(*) FILTER (
                    WHERE s.status_sewa IN ('siap', 'diantar', 'sampai', 'aktif', 'habis', 'terlambat')
                      AND (s.waktu_mulai AT TIME ZONE 'Asia/Jakarta')::date = CURRENT_DATE
                ) AS unit_keluar,
                COUNT(*) FILTER (
                    WHERE s.status_sewa IN ('aktif', 'habis', 'terlambat')
                      AND (s.status_sewa = 'terlambat' OR s.waktu_kembali_rencana < now())
                ) AS terlambat
           FROM penyewaan s
          WHERE s.id_cabang = :branch"
    );
    $summary->execute(['branch' => $branchId]);
    $summaryRow = $summary->fetch();

    $revenue = ['omzet_sewa' => 0, 'omzet_denda' => 0];
    if ($canViewRevenue) {
        $revenueQuery = $pdo->prepare(
            "SELECT
                COALESCE((
                    SELECT SUM(p.total_tagihan)
                      FROM pembayaran p
                      JOIN penyewaan s ON s.id_sewa = p.id_sewa
                     WHERE s.id_cabang = :branch
                       AND p.status_bayar = 'lunas'
                       AND (p.waktu_bayar AT TIME ZONE 'Asia/Jakarta')::date = CURRENT_DATE
                ), 0) AS omzet_sewa,
                COALESCE((
                    SELECT SUM(d.total_denda)
                      FROM denda d
                      JOIN penyewaan s ON s.id_sewa = d.id_sewa
                     WHERE s.id_cabang = :branch
                       AND d.status_denda = 'lunas'
                       AND (d.waktu_bayar AT TIME ZONE 'Asia/Jakarta')::date = CURRENT_DATE
                ), 0) AS omzet_denda"
        );
        $revenueQuery->execute(['branch' => $branchId]);
        $revenue = $revenueQuery->fetch();
    }

    $totalPending = (int) ($summaryRow['menunggu_verifikasi'] ?? 0);
    $totalPages   = max(1, (int) ceil($totalPending / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $offset = ($page - 1) * $perPage;

    $amountColumn = $canViewRevenue ? ', s.total_biaya' : '';
    $pending = $pdo->prepare(
        "SELECT s.id_sewa, s.tipe_layanan, s.waktu_mulai{$amountColumn},
                u.nama AS nama_pelanggan, p.nama_paket, b.metode_pembayaran
           FROM penyewaan s
           JOIN users u ON u.id_user = s.id_user
           JOIN paket_sewa p ON p.id_paket = s.id_paket
           LEFT JOIN pembayaran b ON b.id_sewa = s.id_sewa
          WHERE s.id_cabang = :branch AND s.status_sewa = 'menunggu'
          ORDER BY s.created_at ASC
          LIMIT :limit OFFSET :offset"
    );
    $pending->bindValue('branch', $branchId, PDO::PARAM_INT);
    $pending->bindValue('limit', $perPage, PDO::PARAM_INT);
    $pending->bindValue('offset', $offset, PDO::PARAM_INT);
    $pending->execute();

    $summaryData = [
        'menunggu'  => $totalPending,
        'keluar'    => (int) ($summaryRow['unit_keluar'] ?? 0),
        'terlambat' => (int) ($summaryRow['terlambat'] ?? 0),
    ];
    if ($canViewRevenue) {
        $summaryData['omzet'] = (float) ($revenue['omzet_sewa'] ?? 0) + (float) ($revenue['omzet_denda'] ?? 0);
    }

    return [
        'summary'    => $summaryData,
        'pending'    => $pending->fetchAll(),
        'pagination' => [
            'page'        => $page,
            'per_page'    => $perPage,
            'total_items' => $totalPending,
            'total_pages' => $totalPages,
        ],
    ];
}

$user = current_user();
[$branches, $branchId, $branch, $branchError] = admin_branch_context($pdo, $user);

$isOwner = ($user['role'] ?? '') === 'owner';
$hari = (int) ($_GET['hari'] ?? 30);
if (!in_array($hari, [7, 30, 90], true)) {
    $hari = 30;
}

$isMobile = isset($_GET['per_page'])
    ? ((int) $_GET['per_page'] === 2)
    : (isset($_COOKIE['ps_per_page']) && (int) $_COOKIE['ps_per_page'] === 2);

$defaultPerPage = $isMobile ? 2 : 3;
$perPage = (int) ($_GET['per_page'] ?? $defaultPerPage);
if (!in_array($perPage, [2, 3], true)) {
    $perPage = $defaultPerPage;
}
$hal = max(1, (int) ($_GET['hal'] ?? 1));

$dash      = null;
$dashError = null;
if ($isOwner) {
    try {
        $dash = dashboard_owner_data($pdo, $hari);
    } catch (PDOException $e) {
        error_log('Dashboard owner gagal dimuat: ' . $e->getMessage());
        $dashError = 'Ringkasan cabang belum bisa dimuat. Coba muat ulang halaman.';
    }
} elseif ($branchId) {
    try {
        $dash = dashboard_branch_data($pdo, $branchId, ($user['role'] ?? '') === 'admin', $perPage, $hal);
    } catch (PDOException $e) {
        error_log('Dashboard cabang gagal dimuat: ' . $e->getMessage());
        $dashError = 'Ringkasan cabang belum bisa dimuat. Coba muat ulang halaman.';
    }
}

admin_page_header('Dashboard ' . ucfirst($user['role']), 'dashboard', $branch, $branches, $branchId);
?>
<?php
$sekarang = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('d M Y H:i') . ' WIB';
$fmtTgl   = fn(DateTimeImmutable $d) => $d->format('d M Y');
$urlHari  = fn(int $h) => '?' . http_build_query(array_filter(['hari' => $h, 'branch_id' => $branchId ?: null]));
$cabangQ  = $branchId ? admin_branch_query($branchId) : '';
$peran    = ucfirst((string) ($user['role'] ?? ''));
?>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Instrument+Sans:wght@400;500;600&family=Mulish:wght@600;700;800&display=swap">
<style>
    .ps-kpi-selaras {
        text-align: left;
        display: flex;
        flex-direction: column;
        gap: 6px;
        border-left-width: 4px !important;
        border-left-style: solid !important;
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
    .ps-aksi-selaras {
        text-align: left;
        border-left: 4px solid #0d6efd !important;
        background: linear-gradient(180deg, rgba(13, 110, 253, 0.05) 0%, #ffffff 55%) !important;
    }
    .ps-aksi-selaras .ps-ikon {
        background: rgba(13, 110, 253, 0.14);
        color: #0d6efd;
    }
    .ps-tile-selaras {
        text-align: left;
        border-left: 4px solid #1A3273 !important;
        background: linear-gradient(180deg, rgba(26, 50, 115, 0.06) 0%, #ffffff 52%) !important;
    }
    .ps-tile-selaras .ps-bar > span {
        background: #0d6efd;
    }
    .ps-tabel-menunggu-bersih {
        background-color: #ffffff;
    }
    .ps-tabel-menunggu-bersih thead.table-light th,
    .ps-tabel-menunggu-bersih thead.table-light.text-muted th {
        background-color: #f8f9fa !important;
        color: #111827 !important;
        font-size: 0.78rem;
        font-weight: 600;
        letter-spacing: 0.03em;
        border-bottom: 1px solid #e9ecef !important;
        background-image: none !important;
        box-shadow: none !important;
    }
    .ps-tabel-menunggu-bersih tbody tr,
    .ps-tabel-menunggu-bersih tbody th,
    .ps-tabel-menunggu-bersih tbody td {
        background-color: #ffffff !important;
        background-image: none !important;
        box-shadow: none !important;
    }
    .ps-tabel-menunggu-bersih tbody tr:hover th,
    .ps-tabel-menunggu-bersih tbody tr:hover td {
        background-color: #f8f9fa !important;
    }
    .ps-tabel-menunggu-bersih .ps-mono {
        background: transparent !important;
        padding: 0 !important;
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
    <section class="ps-hero" aria-label="Sambutan">
        <div>
            <h2>Selamat datang, <?= admin_escape($user['nama'] ?? '') ?></h2>
            <?php if ($isOwner && $dash): ?>
                <p class="ps-hero-ket">Ringkasan semua cabang · <?= admin_escape($fmtTgl($dash['dari'])) ?> – <?= admin_escape($fmtTgl($dash['sampai'])) ?></p>
            <?php elseif ($branch): ?>
                <p class="ps-hero-ket">Ringkasan operasional hari ini · <?= admin_escape($branch['nama_cabang']) ?></p>
            <?php else: ?>
                <p class="ps-hero-ket">Pilih menu untuk melanjutkan.</p>
            <?php endif; ?>
            <div class="ps-hero-meta">
                <span class="ps-pil"><i class="bi bi-person-badge" aria-hidden="true"></i> <?= admin_escape($peran) ?></span>
                <?php if (!$isOwner && $branch): ?>
                    <span class="ps-pil"><i class="bi bi-geo-alt" aria-hidden="true"></i> <?= admin_escape($branch['nama_cabang']) ?></span>
                <?php endif; ?>
                <span class="ps-pil tnum"><i class="bi bi-clock" aria-hidden="true"></i> <?= admin_escape($sekarang) ?></span>
            </div>
        </div>
        <?php if ($isOwner && $dash): ?>
            <nav class="ps-chip-group" aria-label="Periode ringkasan">
                <?php foreach ([7, 30, 90] as $opsi): ?>
                    <a href="<?= admin_escape($urlHari($opsi)) ?>" class="ps-chip" <?= $opsi === $hari ? 'aria-current="true"' : '' ?>><?= $opsi ?> hari</a>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>
    </section>

    <?php if ($branchError): ?>
        <div class="alert alert-warning" role="alert"><?= admin_escape($branchError) ?></div>
    <?php endif; ?>

    <?php if ($dashError): ?>
        <div class="alert alert-warning" role="alert"><?= admin_escape($dashError) ?></div>
    <?php elseif (!$isOwner && $dash):
        $summary = $dash['summary'];
        $isOperator = ($user['role'] ?? '') === 'operator';
        $branchKpi = [
            ['amber', 'bi-hourglass-split', 'Menunggu Verifikasi', number_format($summary['menunggu'], 0, ',', '.'), 'Pesanan perlu diproses'],
            ['biru', 'bi-box-arrow-up-right', 'Unit Keluar Hari Ini', number_format($summary['keluar'], 0, ',', '.'), 'Unit telah diserahkan'],
            ['koral', 'bi-alarm', 'Terlambat', number_format($summary['terlambat'], 0, ',', '.'), 'Lewat jadwal kembali'],
        ];
        if (!$isOperator) {
            $branchKpi[] = ['hijau', 'bi-cash-stack', 'Omzet Hari Ini', admin_money($summary['omzet']), 'Sewa dan denda lunas'];
        }
        $pg = $dash['pagination'];
        $makePageUrl = function (int $targetPage) use ($branchId, $perPage): string {
            $params = array_filter([
                'branch_id' => $branchId ?: null,
                'per_page'  => $perPage,
                'hal'       => $targetPage > 1 ? $targetPage : null,
            ]);
            return '?' . http_build_query($params);
        };
    ?>
        <div class="row g-3">
            <?php foreach ($branchKpi as [$tone, $icon, $label, $value, $description]): ?>
                <div class="col-6 <?= $isOperator ? 'col-xl-4' : 'col-xl-3' ?>">
                    <div class="ps-kpi ps-kpi-selaras ps-kpi-<?= $tone ?>">
                        <div class="ps-kpi-head">
                            <span><?= admin_escape($label) ?></span>
                            <span class="ps-kpi-ikon"><i class="bi <?= $icon ?>" aria-hidden="true"></i></span>
                        </div>
                        <div class="ps-kpi-nilai"><?= admin_escape($value) ?></div>
                        <div class="ps-kpi-ket"><?= admin_escape($description) ?></div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if ($isOperator): ?>
            <nav class="d-flex flex-wrap gap-2 my-3" aria-label="Akses cepat operator">
                <a href="penyewaan.php<?= $cabangQ ?>" class="btn btn-primary rounded-pill"><i class="bi bi-cash-coin me-1" aria-hidden="true"></i> Penyewaan & Kasir</a>
                <a href="penyewaan.php<?= $cabangQ ?>&open_scanner=1" class="btn btn-outline-primary rounded-pill"><i class="bi bi-upc-scan me-1" aria-hidden="true"></i> Scan Barcode / QR</a>
                <a href="ketersediaan.php<?= $cabangQ ?>" class="btn btn-outline-primary rounded-pill"><i class="bi bi-controller me-1" aria-hidden="true"></i> Ketersediaan Unit</a>
                <a href="riwayat-selesai.php<?= $cabangQ ?>" class="btn btn-outline-primary rounded-pill"><i class="bi bi-check2-circle me-1" aria-hidden="true"></i> Riwayat Selesai</a>
            </nav>
        <?php elseif (($user['role'] ?? '') === 'admin'): ?>
            <nav class="d-flex flex-wrap gap-2 my-3" aria-label="Akses cepat Admin">
                <a href="penyewaan.php<?= $cabangQ ?>&open_scanner=1" class="btn btn-outline-primary rounded-pill"><i class="bi bi-upc-scan me-1" aria-hidden="true"></i> Scan Barcode / QR</a>
            </nav>
        <?php endif; ?>

        <section class="ps-card" aria-labelledby="judulMenunggu">
            <div class="ps-card-head">
                <div>
                    <h3 class="ps-card-judul" id="judulMenunggu">Pesanan Menunggu Verifikasi</h3>
                    <p class="ps-card-ket">Pesanan terlama ditampilkan terlebih dahulu</p>
                </div>
                <a href="penyewaan.php<?= $cabangQ ?>" class="btn btn-sm btn-outline-primary rounded-pill">Buka penyewaan</a>
            </div>

            <?php if (!$dash['pending']): ?>
                <p class="ps-kosong">Tidak ada pesanan yang menunggu verifikasi.</p>
            <?php else: ?>
                <!-- Mobile (< md): Card -->
                <div class="d-md-none ps-daftar-mobile">
                    <?php foreach ($dash['pending'] as $rental): ?>
                        <div class="ps-item">
                            <div class="ps-item-atas">
                                <span class="ps-mono"><?= admin_escape($rental['id_sewa']) ?></span>
                                <?php if (!$isOperator): ?>
                                    <span class="ps-badge ps-badge-biru tnum"><?= admin_escape(admin_money($rental['total_biaya'])) ?></span>
                                <?php endif; ?>
                            </div>
                            <div class="ps-baris">
                                <span>Pelanggan</span>
                                <span><?= admin_escape($rental['nama_pelanggan']) ?></span>
                            </div>
                            <div class="ps-baris">
                                <span>Paket</span>
                                <span><?= admin_escape($rental['nama_paket']) ?></span>
                            </div>
                            <div class="ps-baris">
                                <span>Mulai</span>
                                <span class="tnum"><?= admin_escape(admin_format_datetime($rental['waktu_mulai'])) ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- Desktop (>= md): Tabel -->
                <div class="d-none d-md-block ps-tabel-bungkus" style="margin-top: 0;">
                    <table class="ps-tabel ps-tabel-lega ps-tabel-menunggu-bersih">
                        <thead class="table-light">
                            <tr>
                                <th scope="col">Kode</th>
                                <th scope="col">Pelanggan</th>
                                <th scope="col">Paket</th>
                                <th scope="col">Mulai</th>
                                <?php if (!$isOperator): ?>
                                    <th scope="col" class="kanan">Tagihan</th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($dash['pending'] as $rental): ?>
                                <tr>
                                    <th scope="row"><span class="ps-mono"><?= admin_escape($rental['id_sewa']) ?></span></th>
                                    <td><?= admin_escape($rental['nama_pelanggan']) ?></td>
                                    <td><?= admin_escape($rental['nama_paket']) ?></td>
                                    <td class="tnum"><?= admin_escape(admin_format_datetime($rental['waktu_mulai'])) ?></td>
                                    <?php if (!$isOperator): ?>
                                        <td class="kanan tnum"><strong><?= admin_escape(admin_money($rental['total_biaya'])) ?></strong></td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($pg['total_pages'] > 1): ?>
                    <nav class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3 pt-3" style="border-top: 1px solid var(--ps-surface-high);" aria-label="Navigasi halaman pesanan menunggu verifikasi">
                        <span class="ps-card-ket tnum">
                            Halaman <?= (int) $pg['page'] ?> dari <?= (int) $pg['total_pages'] ?> · <?= (int) $pg['total_items'] ?> pesanan
                        </span>
                        <div class="ps-pager-group tnum" role="group" aria-label="Halaman">
                            <a href="<?= admin_escape($makePageUrl(max(1, $pg['page'] - 1))) ?>"
                               class="ps-pager-btn <?= $pg['page'] <= 1 ? 'is-disabled' : '' ?>"
                               <?= $pg['page'] <= 1 ? 'aria-disabled="true" tabindex="-1"' : '' ?>
                               aria-label="Halaman sebelumnya">«</a>
                            <?php for ($i = 1; $i <= $pg['total_pages']; $i++): ?>
                                <a href="<?= admin_escape($makePageUrl($i)) ?>"
                                   class="ps-pager-btn <?= $i === (int) $pg['page'] ? 'is-active' : '' ?>"
                                   <?= $i === (int) $pg['page'] ? 'aria-current="page"' : '' ?>>
                                    <?= $i ?>
                                </a>
                            <?php endfor; ?>
                            <a href="<?= admin_escape($makePageUrl(min($pg['total_pages'], $pg['page'] + 1))) ?>"
                               class="ps-pager-btn <?= $pg['page'] >= $pg['total_pages'] ? 'is-disabled' : '' ?>"
                               <?= $pg['page'] >= $pg['total_pages'] ? 'aria-disabled="true" tabindex="-1"' : '' ?>
                               aria-label="Halaman berikutnya">»</a>
                        </div>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php elseif ($isOwner && $dash):
        $omzet       = $dash['omzet'];
        $totalOmzet  = array_sum(array_map(fn($c) => $c['sewa'] + $c['denda'], $omzet));
        $totalSewa   = array_sum(array_map(fn($s) => array_sum($s['data']), $dash['tren']['series']));
        $omzetKosong = $totalOmzet <= 0;
        $trenKosong  = $totalSewa === 0;
        $unitTotal   = array_sum(array_column($dash['okupansi'], 'total'));
        $unitPakai   = array_sum(array_column($dash['okupansi'], 'terpakai'));
        $tg          = $dash['tunggakan'];
        $kpi = [
            ['hijau', 'bi-cash-stack',         'Total Omzet',     admin_money($totalOmzet),             'Sewa + denda lunas, ' . $hari . ' hari'],
            ['amber', 'bi-receipt',            'Total Sewa',      number_format($totalSewa, 0, ',', '.'), 'Sewa terkonfirmasi, ' . $hari . ' hari'],
            ['biru',  'bi-controller',         'Unit Dipakai',    $unitPakai . ' / ' . $unitTotal,      'Kondisi saat ini'],
            ['koral', 'bi-exclamation-circle', 'Tunggakan Denda', admin_money($tg['total']),            $tg['jumlah'] . ' denda belum lunas'],
        ];
        $grafik = [
            'omzet' => [
                'labels' => array_column($omzet, 'nama'),
                'sewa'   => array_column($omzet, 'sewa'),
                'denda'  => array_column($omzet, 'denda'),
            ],
            'tren' => $dash['tren'],
        ];
    ?>
        <div class="row g-3">
            <?php foreach ($kpi as [$tone, $ikon, $label, $nilai, $ket]): ?>
                <div class="col-6 col-xl-3">
                    <div class="ps-kpi ps-kpi-selaras ps-kpi-<?= $tone ?>">
                        <div class="ps-kpi-head">
                            <span><?= admin_escape($label) ?></span>
                            <span class="ps-kpi-ikon"><i class="bi <?= $ikon ?>" aria-hidden="true"></i></span>
                        </div>
                        <div class="ps-kpi-nilai"><?= admin_escape($nilai) ?></div>
                        <div class="ps-kpi-ket"><?= admin_escape($ket) ?></div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <div id="grafikGagal" class="alert alert-warning d-none" role="alert">Grafik tidak bisa dimuat. Angka tetap tersedia pada tabel dan kartu.</div>

        <div class="row g-3">
            <div class="col-lg-5">
                <section class="ps-card" aria-labelledby="judulOmzet">
                    <div class="ps-card-head">
                        <div>
                            <h3 class="ps-card-judul" id="judulOmzet">Perbandingan Omzet Antar Cabang</h3>
                            <p class="ps-card-ket">Sewa lunas + denda lunas, <?= $hari ?> hari terakhir</p>
                        </div>
                        <span class="ps-card-angka"><?= admin_escape(admin_money($totalOmzet)) ?></span>
                    </div>
                    <?php if ($omzetKosong): ?>
                        <p class="ps-kosong">Belum ada transaksi lunas pada periode ini.</p>
                    <?php else: ?>
                        <div class="ps-grafik" style="height: 260px;">
                            <canvas id="grafikOmzet" role="img" aria-label="Grafik batang omzet sewa dan denda per cabang"></canvas>
                        </div>
                        <div class="ps-tabel-bungkus">
                            <table class="ps-tabel">
                                <thead>
                                    <tr>
                                        <th scope="col">Cabang</th>
                                        <th scope="col" class="kanan">Sewa</th>
                                        <th scope="col" class="kanan">Denda</th>
                                        <th scope="col" class="kanan">Total</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($omzet as $c): ?>
                                        <tr>
                                            <th scope="row"><?= admin_escape($c['nama']) ?></th>
                                            <td class="kanan"><?= admin_escape(admin_money($c['sewa'])) ?></td>
                                            <td class="kanan"><?= admin_escape(admin_money($c['denda'])) ?></td>
                                            <td class="kanan"><strong><?= admin_escape(admin_money($c['sewa'] + $c['denda'])) ?></strong></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>
            </div>

            <div class="col-lg-7">
                <section class="ps-card" aria-labelledby="judulTren">
                    <div class="ps-card-head">
                        <div>
                            <h3 class="ps-card-judul" id="judulTren">Grafik Tren Sewa</h3>
                            <p class="ps-card-ket">Jumlah sewa terkonfirmasi per hari, per cabang</p>
                        </div>
                        <span class="ps-card-angka"><?= number_format($totalSewa, 0, ',', '.') ?> sewa</span>
                    </div>
                    <?php if ($trenKosong): ?>
                        <p class="ps-kosong">Belum ada penyewaan pada periode ini.</p>
                    <?php else: ?>
                        <div class="ps-grafik" style="height: 340px;">
                            <canvas id="grafikTren" role="img" aria-label="Grafik garis jumlah sewa harian per cabang"></canvas>
                        </div>
                        <details class="ps-tabel-fallback">
                            <summary>Lihat data tren sewa</summary>
                            <div class="ps-tabel-bungkus">
                                <table class="ps-tabel">
                                    <thead>
                                        <tr>
                                            <th scope="col">Tanggal</th>
                                            <?php foreach ($dash['tren']['series'] as $series): ?>
                                                <th scope="col" class="kanan"><?= admin_escape($series['nama']) ?></th>
                                            <?php endforeach; ?>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($dash['tren']['labels'] as $index => $label): ?>
                                            <tr>
                                                <th scope="row"><?= admin_escape($label) ?></th>
                                                <?php foreach ($dash['tren']['series'] as $series): ?>
                                                    <td class="kanan"><?= (int) ($series['data'][$index] ?? 0) ?></td>
                                                <?php endforeach; ?>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    <?php endif; ?>
                </section>
            </div>
        </div>

        <section class="ps-card" aria-labelledby="judulOkupansi">
            <div class="ps-card-head">
                <div>
                    <h3 class="ps-card-judul" id="judulOkupansi">Tingkat Okupansi PS3 / PS4 / PS5 / PlayBox</h3>
                    <p class="ps-card-ket">Kondisi saat ini: unit yang sedang dipakai dibanding unit yang beroperasi (tanpa maintenance dan rusak)</p>
                </div>
            </div>
            <div class="row g-3">
                <?php foreach ($dash['okupansi'] as $o): ?>
                    <div class="col-6 col-xl-3">
                        <div class="ps-tile ps-tile-selaras">
                            <div class="ps-tile-head">
                                <h4><?= admin_escape($o['label']) ?></h4>
                                <span class="ps-tile-pct"><?= $o['persen'] === null ? '–' : (int) $o['persen'] . '%' ?></span>
                            </div>
                            <?php if ($o['total'] > 0): ?>
                                <div class="ps-bar" role="progressbar" aria-label="Okupansi <?= admin_escape($o['label']) ?>"
                                    aria-valuenow="<?= (int) $o['persen'] ?>" aria-valuemin="0" aria-valuemax="100">
                                    <span style="width: <?= (int) $o['persen'] ?>%"></span>
                                </div>
                                <p class="ps-tile-ket tnum"><?= (int) $o['terpakai'] ?> dari <?= (int) $o['total'] ?> unit sedang dipakai</p>
                                <?php if (count($o['cabang']) > 1): ?>
                                    <ul class="ps-rinci">
                                        <?php foreach ($o['cabang'] as $cb): ?>
                                            <li><span><?= admin_escape($cb['nama']) ?></span><span><?= (int) $cb['terpakai'] ?>/<?= (int) $cb['total'] ?></span></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                            <?php else: ?>
                                <p class="ps-tile-ket" style="margin-top: 12px;">Belum ada unit yang beroperasi.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <div class="row g-3">
        <div class="col-sm-6 col-xl-4">
            <?php if ($isOwner): ?>
                <a href="monitor-penyewaan.php" class="ps-aksi ps-aksi-selaras">
                    <span class="ps-ikon"><i class="bi bi-binoculars" aria-hidden="true"></i></span>
                    <h3>Monitor Penyewaan</h3>
                    <p>Pantau transaksi aktif di semua cabang. Hanya baca.</p>
                </a>
            <?php else: ?>
                <a href="penyewaan.php<?= $cabangQ ?>" class="ps-aksi ps-aksi-selaras">
                    <span class="ps-ikon"><i class="bi bi-receipt" aria-hidden="true"></i></span>
                    <h3>Kelola Penyewaan</h3>
                    <p>Pantau transaksi, pembayaran, dan status penyewaan.</p>
                </a>
            <?php endif; ?>
        </div>
        <?php if (in_array(($user['role'] ?? ''), ['owner', 'admin'], true)): ?>
            <div class="col-sm-6 col-xl-4">
                <?php if ($isOwner): ?>
                    <a href="stok-unit.php" class="ps-aksi ps-aksi-selaras">
                        <span class="ps-ikon"><i class="bi bi-hdd-stack" aria-hidden="true"></i></span>
                        <h3>Stok & Status Unit</h3>
                        <p>Cek ketersediaan fisik unit konsol dan TV di seluruh cabang. Hanya baca.</p>
                    </a>
                <?php else: ?>
                    <a href="unit-ps.php<?= $cabangQ ?>" class="ps-aksi ps-aksi-selaras">
                        <span class="ps-ikon"><i class="bi bi-controller" aria-hidden="true"></i></span>
                        <h3>Kelola Unit PS</h3>
                        <p>Kelola unit, ketersediaan, dan paket sewa.</p>
                    </a>
                <?php endif; ?>
            </div>
            <div class="col-sm-6 col-xl-4">
                <a href="pelanggan.php<?= $cabangQ ?>" class="ps-aksi ps-aksi-selaras">
                    <span class="ps-ikon"><i class="bi bi-people" aria-hidden="true"></i></span>
                    <h3>Pelanggan</h3>
                    <p>Verifikasi akun dan pantau riwayat transaksi pelanggan.</p>
                </a>
            </div>
            <div class="col-sm-6 col-xl-4">
                <a href="pengguna.php<?= $cabangQ ?>" class="ps-aksi ps-aksi-selaras">
                    <span class="ps-ikon"><i class="bi bi-person-badge" aria-hidden="true"></i></span>
                    <h3>Pengguna Staf</h3>
                    <p>Kelola akun Admin dan Operator sesuai hak akses cabang.</p>
                </a>
            </div>
            <div class="col-sm-6 col-xl-4">
                <a href="laporan.php<?= $cabangQ ?>" class="ps-aksi ps-aksi-selaras">
                    <span class="ps-ikon"><i class="bi bi-graph-up" aria-hidden="true"></i></span>
                    <h3>Laporan Keuangan</h3>
                    <p>Lihat pendapatan sewa, pengeluaran, dan saldo bersih cabang.</p>
                </a>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php if (!$isOwner && $branchId && $dash && !$dashError): ?>
    <script>
        (function() {
            'use strict';
            var mq = window.matchMedia('(max-width: 767.98px)');
            var desired = mq.matches ? 2 : 3;
            document.cookie = 'ps_per_page=' + desired + '; path=/; SameSite=Lax';

            var url = new URL(window.location.href);
            var currentPerPage = parseInt(url.searchParams.get('per_page') || '0', 10);
            if (currentPerPage !== desired) {
                url.searchParams.set('per_page', String(desired));
                url.searchParams.delete('hal');
                window.location.replace(url.toString());
            }
        })();
    </script>
<?php endif; ?>

<?php if ($isOwner && $dash && !$dashError): ?>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <script>
        (function() {
            'use strict';
            var data = <?= json_encode($grafik, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            if (!window.Chart) {
                var gagal = document.getElementById('grafikGagal');
                if (gagal) gagal.classList.remove('d-none');
                return;
            }

            // Biru dan netral saja: hijau, kuning, dan merah dicadangkan untuk status operasional.
            var warna = ['#0B5ED7', '#1A3273', '#465B9E', '#6F7280', '#7C9AE6', '#122C6D'];
            var garis = [[], [6, 4], [2, 3], [10, 4, 2, 4], [], [6, 4]];
            var rp = function(v) {
                return 'Rp ' + Math.round(v).toLocaleString('id-ID');
            };
            var singkat = function(v) {
                if (v >= 1000000) return (v / 1000000).toLocaleString('id-ID', {
                    maximumFractionDigits: 1
                }) + ' jt';
                if (v >= 1000) return Math.round(v / 1000).toLocaleString('id-ID') + ' rb';
                return String(v);
            };

            var akar = document.querySelector('.dash');
            Chart.defaults.font.family = getComputedStyle(akar || document.body).fontFamily;
            Chart.defaults.font.size = 12;
            Chart.defaults.color = '#424654';
            Chart.defaults.borderColor = 'rgba(194, 198, 214, .45)';
            if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                Chart.defaults.animation = false;
            }

            var elOmzet = document.getElementById('grafikOmzet');
            if (elOmzet) {
                new Chart(elOmzet, {
                    type: 'bar',
                    data: {
                        labels: data.omzet.labels,
                        datasets: [{
                            label: 'Sewa',
                            data: data.omzet.sewa,
                            backgroundColor: '#0B5ED7'
                        }, {
                            label: 'Denda',
                            data: data.omzet.denda,
                            backgroundColor: '#1A3273'
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        scales: {
                            x: {
                                stacked: true,
                                grid: {
                                    display: false
                                }
                            },
                            y: {
                                stacked: true,
                                beginAtZero: true,
                                ticks: {
                                    callback: singkat
                                }
                            }
                        },
                        plugins: {
                            legend: {
                                position: 'bottom',
                                labels: {
                                    usePointStyle: true,
                                    boxWidth: 8
                                }
                            },
                            tooltip: {
                                callbacks: {
                                    label: function(c) {
                                        return c.dataset.label + ': ' + rp(c.parsed.y);
                                    },
                                    footer: function(items) {
                                        return 'Total: ' + rp(items.reduce(function(a, i) {
                                            return a + i.parsed.y;
                                        }, 0));
                                    }
                                }
                            }
                        }
                    }
                });
            }

            var elTren = document.getElementById('grafikTren');
            if (elTren) {
                var banyakTitik = data.tren.labels.length > 31;
                new Chart(elTren, {
                    type: 'line',
                    data: {
                        labels: data.tren.labels,
                        datasets: data.tren.series.map(function(s, i) {
                            return {
                                label: s.nama,
                                data: s.data,
                                borderColor: warna[i % warna.length],
                                backgroundColor: warna[i % warna.length],
                                borderDash: garis[i % garis.length],
                                borderWidth: 2,
                                tension: .3,
                                pointRadius: banyakTitik ? 0 : 3,
                                pointHoverRadius: 5
                            };
                        })
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        interaction: {
                            mode: 'index',
                            intersect: false
                        },
                        scales: {
                            x: {
                                grid: {
                                    display: false
                                },
                                ticks: {
                                    maxRotation: 0,
                                    autoSkip: true,
                                    maxTicksLimit: 10
                                }
                            },
                            y: {
                                beginAtZero: true,
                                ticks: {
                                    precision: 0
                                }
                            }
                        },
                        plugins: {
                            legend: {
                                position: 'bottom',
                                labels: {
                                    usePointStyle: true,
                                    boxWidth: 8
                                }
                            }
                        }
                    }
                });
            }
        })();
    </script>
<?php endif; ?>
<?php admin_page_footer(); ?>