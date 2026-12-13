<?php
require_once __DIR__ . '/_common.php';
require_role(['owner']);

function monitor_sisa_teks(int $detik): string
{
    $detik = abs($detik);
    if ($detik >= 86400) {
        return intdiv($detik, 86400) . ' hari ' . intdiv($detik % 86400, 3600) . ' jam';
    }
    return sprintf('%02d:%02d:%02d', intdiv($detik, 3600), intdiv($detik % 3600, 60), $detik % 60);
}

function monitor_terlambat(array $r, int $akhirTs, int $sekarang): bool
{
    return in_array($r['status_sewa'], ['aktif', 'habis', 'terlambat'], true)
        && ($r['status_sewa'] === 'terlambat' || $akhirTs < $sekarang);
}

function monitor_status(array $r, bool $terlambat): array
{
    if ($terlambat) {
        return ['Terlambat', 'koral'];
    }
    return match ($r['status_sewa']) {
        'menunggu' => ['Menunggu Konfirmasi', 'amber'],
        'siap'     => [$r['tipe_layanan'] === 'delivery' ? 'Persiapan Pengantaran' : 'Siap Diambil', 'biru'],
        'diantar'  => ['Sedang Diantar', 'biru'],
        'sampai'   => ['Sudah Sampai', 'biru'],
        'aktif'    => ['Aktif', 'hijau'],
        'habis'    => ['Waktu Habis', 'amber'],
        default    => [ucfirst((string) $r['status_sewa']), 'abu'],
    };
}

function monitor_bayar(?string $status): array
{
    return match ($status) {
        'lunas'               => ['Lunas', 'hijau'],
        'menunggu_verifikasi' => ['Menunggu Verifikasi', 'amber'],
        'ditolak'             => ['Pembayaran Ditolak', 'koral'],
        default               => ['Belum Bayar', 'amber'],
    };
}

function monitor_bool($v): bool
{
    return $v === true || $v === 't' || $v === 'true' || $v === 1 || $v === '1';
}

$user        = current_user();
$sekarang    = time();
$validStatus = ['all', 'menunggu', 'proses', 'aktif', 'lewat'];
$status      = (string) ($_GET['status'] ?? 'all');
if (!in_array($status, $validStatus, true)) {
    $status = 'all';
}
$cari = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 60);

// 2 item per halaman baik di desktop maupun mobile
$perPage = 2;
$hal     = max(1, (int) ($_GET['hal'] ?? 1));

$dasarAktif   = "s.status_sewa NOT IN ('selesai', 'ditolak', 'dibatalkan')";
$sqlTerlambat = "(s.status_sewa IN ('aktif', 'habis', 'terlambat') AND (s.status_sewa = 'terlambat' OR s.waktu_kembali_rencana < now()))";
$sqlBerjalan  = "(s.status_sewa IN ('aktif', 'habis', 'terlambat') AND NOT (s.status_sewa = 'terlambat' OR s.waktu_kembali_rencana < now()))";

$galat      = null;
$ringkasan  = [];
$rows       = [];
$totalItems = 0;
$totalPages = 1;
$cabangId   = 0;

try {
    // Ringkasan per cabang (semua cabang aktif, plus cabang nonaktif yang masih punya transaksi aktif)
    $ringkasan = $pdo->query(
        "SELECT c.id_cabang, c.nama_cabang, c.is_active,
                COUNT(s.id_sewa) AS aktif,
                COUNT(s.id_sewa) FILTER (WHERE s.status_sewa = 'menunggu') AS menunggu,
                COUNT(s.id_sewa) FILTER (WHERE s.status_sewa IN ('siap', 'diantar', 'sampai')) AS proses,
                COUNT(s.id_sewa) FILTER (WHERE $sqlBerjalan) AS berjalan,
                COUNT(s.id_sewa) FILTER (WHERE $sqlTerlambat) AS terlambat,
                COALESCE(SUM(COALESCE(b.total_tagihan, s.total_biaya)), 0) AS nilai
           FROM cabang c
           LEFT JOIN penyewaan s ON s.id_cabang = c.id_cabang AND $dasarAktif
           LEFT JOIN pembayaran b ON b.id_sewa = s.id_sewa
          GROUP BY c.id_cabang, c.nama_cabang, c.is_active
         HAVING c.is_active OR COUNT(s.id_sewa) > 0
          ORDER BY c.is_active DESC, c.nama_cabang"
    )->fetchAll();

    $idCabangAda = array_map(fn($c) => (int) $c['id_cabang'], $ringkasan);
    $cabangId    = (int) (filter_var($_GET['cabang'] ?? 0, FILTER_VALIDATE_INT) ?: 0);
    if (!in_array($cabangId, $idCabangAda, true)) {
        $cabangId = 0;
    }

    $filters = [$dasarAktif];
    $params  = [];
    if ($cabangId) {
        $filters[]        = 's.id_cabang = :cabang';
        $params['cabang'] = $cabangId;
    }
    if ($status === 'menunggu') {
        $filters[] = "s.status_sewa = 'menunggu'";
    } elseif ($status === 'proses') {
        $filters[] = "s.status_sewa IN ('siap', 'diantar', 'sampai')";
    } elseif ($status === 'aktif') {
        $filters[] = $sqlBerjalan;
    } elseif ($status === 'lewat') {
        $filters[] = $sqlTerlambat;
    }
    if ($cari !== '') {
        $like      = '%' . addcslashes($cari, '%_\\') . '%';
        $filters[] = '(s.id_sewa ILIKE :q1 OR u.nama ILIKE :q2 OR alloc.daftar_serial ILIKE :q3)';
        $params['q1'] = $params['q2'] = $params['q3'] = $like;
    }

    $whereSql = implode(' AND ', $filters);
    $joinSql  = "FROM penyewaan s
                 JOIN cabang c         ON c.id_cabang = s.id_cabang
                 JOIN users u          ON u.id_user = s.id_user
                 JOIN paket_sewa paket ON paket.id_paket = s.id_paket
                 LEFT JOIN pembayaran b ON b.id_sewa = s.id_sewa
                 LEFT JOIN LATERAL (
                      SELECT string_agg(up.kode_barcode, ', ' ORDER BY up.id_unit)    AS daftar_serial,
                             string_agg(up.nama_unit_ruang, ', ' ORDER BY up.id_unit) AS daftar_ruang
                        FROM penyewaan_unit pu
                        JOIN unit_ps up ON up.id_unit = pu.id_unit
                       WHERE pu.id_sewa = s.id_sewa
                 ) alloc ON TRUE";

    $stCount = $pdo->prepare("SELECT COUNT(*) {$joinSql} WHERE {$whereSql}");
    $stCount->execute($params);
    $totalItems = (int) $stCount->fetchColumn();
    $totalPages = max(1, (int) ceil($totalItems / $perPage));
    if ($hal > $totalPages) {
        $hal = $totalPages;
    }
    $offset = ($hal - 1) * $perPage;

    $st = $pdo->prepare(
        "SELECT s.id_sewa, s.id_cabang, c.nama_cabang, s.tipe_layanan, s.tipe_sewa, s.durasi, s.status_sewa,
                s.waktu_mulai, s.waktu_kembali_rencana, s.total_biaya,
                u.nama AS nama_pelanggan, u.is_walkin,
                paket.nama_paket,
                b.status_bayar, b.metode_pembayaran, b.total_tagihan,
                alloc.daftar_serial, alloc.daftar_ruang
           {$joinSql}
          WHERE {$whereSql}
          ORDER BY CASE WHEN $sqlTerlambat THEN 0
                        WHEN s.status_sewa IN ('aktif', 'habis') THEN 1
                        WHEN s.status_sewa IN ('siap', 'diantar', 'sampai') THEN 2
                        ELSE 3 END,
                   CASE WHEN s.status_sewa IN ('aktif', 'habis', 'terlambat') THEN s.waktu_kembali_rencana ELSE s.waktu_mulai END,
                   s.id_sewa
          LIMIT :limit OFFSET :offset"
    );
    foreach ($params as $k => $v) {
        $st->bindValue($k, $v);
    }
    $st->bindValue('limit', $perPage, PDO::PARAM_INT);
    $st->bindValue('offset', $offset, PDO::PARAM_INT);
    $st->execute();
    $rows = $st->fetchAll();
} catch (PDOException $e) {
    error_log('Monitor penyewaan gagal dimuat: ' . $e->getMessage());
    $galat = 'Data transaksi belum bisa dimuat. Coba muat ulang halaman.';
}

// Total (mengikuti filter cabang; tidak mengikuti filter status/pencarian)
$tot = ['aktif' => 0, 'menunggu' => 0, 'proses' => 0, 'berjalan' => 0, 'terlambat' => 0, 'nilai' => 0.0];
foreach ($ringkasan as $c) {
    if ($cabangId && (int) $c['id_cabang'] !== $cabangId) {
        continue;
    }
    foreach (['aktif', 'menunggu', 'proses', 'berjalan', 'terlambat'] as $k) {
        $tot[$k] += (int) $c[$k];
    }
    $tot['nilai'] += (float) $c['nilai'];
}

$namaCabangDipilih = null;
foreach ($ringkasan as $c) {
    if ((int) $c['id_cabang'] === $cabangId) {
        $namaCabangDipilih = $c['nama_cabang'];
    }
}

$url = function (array $ubah = []) use ($status, $cabangId, $cari, $hal): string {
    $q = array_merge(['status' => $status, 'cabang' => $cabangId, 'q' => $cari, 'hal' => $hal], $ubah);
    if (!array_key_exists('hal', $ubah) && count($ubah) > 0) {
        unset($q['hal']);
    }
    $q = array_filter($q, fn($v) => $v !== '' && $v !== 0 && $v !== 'all' && $v !== 1);
    return 'monitor-penyewaan.php' . ($q ? '?' . http_build_query($q) : '');
};

$tglSekarang = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('d M Y H:i') . ' WIB';

admin_page_header('Monitor Penyewaan', 'monitor', null, [], 0);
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
    .ps-tabel-bersih tbody th,
    .ps-tabel-bersih tbody td,
    .ps-tabel-bersih tfoot th,
    .ps-tabel-bersih tfoot td {
        background-color: #ffffff !important;
        background-image: none !important;
        box-shadow: none !important;
    }
    .ps-tabel-bersih tbody tr:hover th,
    .ps-tabel-bersih tbody tr:hover td {
        background-color: #f8f9fa !important;
    }
    .ps-tabel-bersih .ps-mono {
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
    <section class="ps-hero" aria-label="Monitor penyewaan">
        <div>
            <h2>Monitor Penyewaan</h2>
            <p class="ps-hero-ket">Transaksi aktif di <?= $namaCabangDipilih ? admin_escape($namaCabangDipilih) : 'semua cabang' ?> · hanya baca, tidak ada tindakan yang bisa dilakukan dari halaman ini</p>
            <div class="ps-hero-meta">
                <span class="ps-pil"><i class="bi bi-eye" aria-hidden="true"></i> Hanya baca</span>
                <span class="ps-pil tnum"><i class="bi bi-clock" aria-hidden="true"></i> Diperbarui <?= admin_escape($tglSekarang) ?></span>
                <span class="ps-pil"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Otomatis tiap 60 detik</span>
            </div>
        </div>
        <nav class="ps-chip-group" aria-label="Muat ulang">
            <a href="<?= admin_escape($url()) ?>" class="ps-chip"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Muat ulang</a>
        </nav>
    </section>

    <?php if ($galat): ?>
        <div class="alert alert-warning" role="alert"><?= admin_escape($galat) ?></div>
    <?php else: ?>
        <div class="row g-3">
            <?php foreach ([
                ['amber', 'bi-collection',  'Transaksi Aktif',       number_format($tot['aktif'], 0, ',', '.'),     'Belum selesai'],
                ['biru',  'bi-play-circle', 'Sedang Berjalan',       number_format($tot['berjalan'], 0, ',', '.'),  'Unit sedang disewa'],
                ['koral', 'bi-alarm',       'Terlambat',             number_format($tot['terlambat'], 0, ',', '.'), 'Lewat jadwal kembali'],
                ['hijau', 'bi-cash-stack',  'Nilai Transaksi Aktif', admin_money($tot['nilai']),                    'Total tagihan transaksi aktif'],
            ] as [$tone, $ikon, $label, $nilai, $ket]): ?>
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

        <section class="ps-card" aria-labelledby="judulCabang">
            <div class="ps-card-head">
                <div>
                    <h3 class="ps-card-judul" id="judulCabang">Ringkasan per Cabang</h3>
                    <p class="ps-card-ket">Pilih nama cabang untuk menyaring daftar di bawah</p>
                </div>
            </div>
            <?php if (!$ringkasan): ?>
                <p class="ps-kosong">Belum ada cabang.</p>
            <?php else: ?>
                <div class="ps-tabel-bungkus" style="margin-top: 0;">
                    <table class="ps-tabel ps-tabel-lega ps-tabel-bersih">
                        <thead>
                            <tr>
                                <th scope="col">Cabang</th>
                                <th scope="col" class="kanan">Aktif</th>
                                <th scope="col" class="kanan">Berjalan</th>
                                <th scope="col" class="kanan">Terlambat</th>
                                <th scope="col" class="kanan d-none d-sm-table-cell">Menunggu</th>
                                <th scope="col" class="kanan d-none d-sm-table-cell">Proses</th>
                                <th scope="col" class="kanan d-none d-md-table-cell">Nilai</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($ringkasan as $c): $dipilih = (int) $c['id_cabang'] === $cabangId; ?>
                                <tr>
                                    <th scope="row">
                                        <a class="ps-tautan" href="<?= admin_escape($url(['cabang' => (int) $c['id_cabang']])) ?>" <?= $dipilih ? 'aria-current="true"' : '' ?>><?= admin_escape($c['nama_cabang']) ?></a>
                                        <?php if (!monitor_bool($c['is_active'])): ?><span class="ps-badge ps-badge-abu">Nonaktif</span><?php endif; ?>
                                    </th>
                                    <td class="kanan"><?= (int) $c['aktif'] ?></td>
                                    <td class="kanan"><?= (int) $c['berjalan'] ?></td>
                                    <td class="kanan"><?php if ((int) $c['terlambat'] > 0): ?><span class="ps-badge ps-badge-koral"><?= (int) $c['terlambat'] ?></span><?php else: ?>0<?php endif; ?></td>
                                    <td class="kanan d-none d-sm-table-cell"><?= (int) $c['menunggu'] ?></td>
                                    <td class="kanan d-none d-sm-table-cell"><?= (int) $c['proses'] ?></td>
                                    <td class="kanan d-none d-md-table-cell"><?= admin_escape(admin_money($c['nilai'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <?php if (count($ringkasan) > 1): ?>
                            <tfoot>
                                <tr>
                                    <th scope="row"><a class="ps-tautan" href="<?= admin_escape($url(['cabang' => 0])) ?>" <?= !$cabangId ? 'aria-current="true"' : '' ?>>Semua cabang</a></th>
                                    <td class="kanan"><strong><?= array_sum(array_map(fn($c) => (int) $c['aktif'], $ringkasan)) ?></strong></td>
                                    <td class="kanan"><strong><?= array_sum(array_map(fn($c) => (int) $c['berjalan'], $ringkasan)) ?></strong></td>
                                    <td class="kanan"><strong><?= array_sum(array_map(fn($c) => (int) $c['terlambat'], $ringkasan)) ?></strong></td>
                                    <td class="kanan d-none d-sm-table-cell"><strong><?= array_sum(array_map(fn($c) => (int) $c['menunggu'], $ringkasan)) ?></strong></td>
                                    <td class="kanan d-none d-sm-table-cell"><strong><?= array_sum(array_map(fn($c) => (int) $c['proses'], $ringkasan)) ?></strong></td>
                                    <td class="kanan d-none d-md-table-cell"><strong><?= admin_escape(admin_money(array_sum(array_map(fn($c) => (float) $c['nilai'], $ringkasan)))) ?></strong></td>
                                </tr>
                            </tfoot>
                        <?php endif; ?>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <section class="ps-card" aria-labelledby="judulFilter">
            <div class="ps-card-head">
                <div>
                    <h3 class="ps-card-judul" id="judulFilter">Saring Transaksi</h3>
                    <p class="ps-card-ket">Cari berdasarkan kode pesanan, nama pelanggan, atau serial unit</p>
                </div>
            </div>
            <form method="get" action="monitor-penyewaan.php" class="ps-filter">
                <input type="hidden" name="status" value="<?= admin_escape($status) ?>">
                <label class="visually-hidden" for="filterCabang">Cabang</label>
                <select class="form-select" id="filterCabang" name="cabang">
                    <option value="0">Semua cabang</option>
                    <?php foreach ($ringkasan as $c): ?>
                        <option value="<?= (int) $c['id_cabang'] ?>" <?= (int) $c['id_cabang'] === $cabangId ? 'selected' : '' ?>><?= admin_escape($c['nama_cabang']) ?></option>
                    <?php endforeach; ?>
                </select>
                <label class="visually-hidden" for="cariMonitor">Cari transaksi</label>
                <input type="search" class="form-control" id="cariMonitor" name="q" maxlength="60" value="<?= admin_escape($cari) ?>" placeholder="Kode, pelanggan, atau serial unit">
                <button type="submit" class="btn btn-primary"><i class="bi bi-search" aria-hidden="true"></i> Cari</button>
            </form>
            <nav class="ps-chip-group ps-chip-baris" aria-label="Status transaksi">
                <?php foreach ([
                    ['all', 'Semua', $tot['aktif']],
                    ['menunggu', 'Menunggu', $tot['menunggu']],
                    ['proses', 'Proses', $tot['proses']],
                    ['aktif', 'Berjalan', $tot['berjalan']],
                    ['lewat', 'Terlambat', $tot['terlambat']],
                ] as [$kode, $nama, $jumlah]): ?>
                    <a href="<?= admin_escape($url(['status' => $kode])) ?>" class="ps-chip ps-chip-terang" <?= $status === $kode ? 'aria-current="true"' : '' ?>><?= admin_escape($nama) ?> <span class="tnum"><?= (int) $jumlah ?></span></a>
                <?php endforeach; ?>
            </nav>
        </section>

        <section class="ps-card" aria-labelledby="judulDaftar">
            <div class="ps-card-head">
                <div>
                    <h3 class="ps-card-judul" id="judulDaftar">Daftar Transaksi Aktif</h3>
                    <p class="ps-card-ket">Terlambat paling atas, lalu yang paling cepat berakhir · <?= $perPage ?> data per halaman</p>
                </div>
                <span class="ps-card-angka"><?= $totalItems ?> transaksi</span>
            </div>

            <?php if (!$rows): ?>
                <p class="ps-kosong">Tidak ada transaksi aktif yang cocok dengan filter.</p>
            <?php else:
                $siap = [];
                foreach ($rows as $r) {
                    $akhirTs  = (new DateTimeImmutable($r['waktu_kembali_rencana']))->getTimestamp();
                    $telat    = monitor_terlambat($r, $akhirTs, $sekarang);
                    [$stLabel, $stWarna]   = monitor_status($r, $telat);
                    [$byrLabel, $byrWarna] = monitor_bayar($r['status_bayar'] ?? null);
                    $siap[] = [
                        'r'        => $r,
                        'akhirTs'  => $akhirTs,
                        'telat'    => $telat,
                        'berjalan' => in_array($r['status_sewa'], ['aktif', 'habis', 'terlambat'], true),
                        'stLabel'  => $stLabel, 'stWarna' => $stWarna,
                        'byrLabel' => $byrLabel, 'byrWarna' => $byrWarna,
                        'total'    => (float) ($r['total_tagihan'] ?? $r['total_biaya']),
                        'layanan'  => match ($r['tipe_layanan']) { 'ditempat' => 'Di tempat', 'delivery' => 'Delivery', default => 'Pickup' },
                        'unit'     => $r['daftar_ruang'] ?: 'Belum dialokasikan',
                        'sisaDet'  => $akhirTs - $sekarang,
                        'durasi'   => (int) $r['durasi'] . ($r['tipe_sewa'] === 'harian' ? ' hari' : ' jam'),
                    ];
                }
            ?>
                <div class="ps-tabel-bungkus d-none d-md-block" style="margin-top: 0;">
                    <table class="ps-tabel ps-tabel-lega ps-tabel-bersih" id="tabelMonitor">
                        <thead>
                            <tr>
                                <th scope="col">Pesanan</th>
                                <th scope="col">Pelanggan</th>
                                <th scope="col">Paket & Unit</th>
                                <th scope="col">Jadwal</th>
                                <th scope="col">Sisa Waktu</th>
                                <th scope="col">Status</th>
                                <th scope="col" class="kanan">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($siap as $x): $r = $x['r']; ?>
                                <tr>
                                    <td>
                                        <span class="ps-mono"><?= admin_escape($r['id_sewa']) ?></span>
                                        <span class="ps-sub"><?= admin_escape($r['nama_cabang']) ?> · <?= admin_escape($x['layanan']) ?></span>
                                    </td>
                                    <td>
                                        <?= admin_escape($r['nama_pelanggan']) ?>
                                        <?php if (monitor_bool($r['is_walkin'])): ?><span class="ps-sub">Walk-in</span><?php endif; ?>
                                    </td>
                                    <td>
                                        <strong><?= admin_escape($r['nama_paket']) ?></strong>
                                        <span class="ps-sub"><?= admin_escape($x['unit']) ?></span>
                                    </td>
                                    <td class="tnum">
                                        <span class="ps-sub" style="margin-top: 0;">Mulai</span><?= admin_escape(admin_format_datetime($r['waktu_mulai'])) ?>
                                        <span class="ps-sub">Kembali</span><?= admin_escape(admin_format_datetime($r['waktu_kembali_rencana'])) ?>
                                        <span class="ps-sub">Durasi <?= admin_escape($x['durasi']) ?></span>
                                    </td>
                                    <td>
                                        <?php if ($x['berjalan']): ?>
                                            <span class="ps-timer<?= $x['telat'] ? ' telat' : '' ?>" data-akhir="<?= (int) $x['akhirTs'] ?>"><?= $x['sisaDet'] < 0 ? 'Terlambat ' : '' ?><?= admin_escape(monitor_sisa_teks($x['sisaDet'])) ?></span>
                                        <?php else: ?>
                                            <span class="ps-sub" style="margin-top: 0;">Belum berjalan</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="ps-badge-tumpuk">
                                            <span class="ps-badge ps-badge-<?= $x['stWarna'] ?>"><?= admin_escape($x['stLabel']) ?></span>
                                            <span class="ps-badge ps-badge-<?= $x['byrWarna'] ?>"><?= admin_escape($x['byrLabel']) ?></span>
                                        </div>
                                    </td>
                                    <td class="kanan tnum">
                                        <strong><?= admin_escape(admin_money($x['total'])) ?></strong>
                                        <?php if (!empty($r['metode_pembayaran'])): ?><span class="ps-sub"><?= admin_escape(strtoupper($r['metode_pembayaran'])) ?></span><?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="ps-daftar-mobile d-md-none">
                    <?php foreach ($siap as $x): $r = $x['r']; ?>
                        <article class="ps-item">
                            <div class="ps-item-atas">
                                <div>
                                    <span class="ps-mono"><?= admin_escape($r['id_sewa']) ?></span>
                                    <span class="ps-sub"><?= admin_escape($r['nama_cabang']) ?> · <?= admin_escape($x['layanan']) ?></span>
                                </div>
                                <span class="ps-badge ps-badge-<?= $x['stWarna'] ?>"><?= admin_escape($x['stLabel']) ?></span>
                            </div>
                            <div class="ps-baris"><span>Pelanggan</span><span><?= admin_escape($r['nama_pelanggan']) ?></span></div>
                            <div class="ps-baris"><span>Paket</span><span><?= admin_escape($r['nama_paket']) ?></span></div>
                            <div class="ps-baris"><span>Unit</span><span><?= admin_escape($x['unit']) ?></span></div>
                            <div class="ps-baris"><span>Mulai</span><span class="tnum"><?= admin_escape(admin_format_datetime($r['waktu_mulai'])) ?></span></div>
                            <div class="ps-baris"><span>Kembali</span><span class="tnum"><?= admin_escape(admin_format_datetime($r['waktu_kembali_rencana'])) ?></span></div>
                            <div class="ps-baris">
                                <span>Sisa waktu</span>
                                <span>
                                    <?php if ($x['berjalan']): ?>
                                        <span class="ps-timer<?= $x['telat'] ? ' telat' : '' ?>" data-akhir="<?= (int) $x['akhirTs'] ?>"><?= $x['sisaDet'] < 0 ? 'Terlambat ' : '' ?><?= admin_escape(monitor_sisa_teks($x['sisaDet'])) ?></span>
                                    <?php else: ?>
                                        Belum berjalan
                                    <?php endif; ?>
                                </span>
                            </div>
                            <div class="ps-item-bawah">
                                <span class="ps-badge ps-badge-<?= $x['byrWarna'] ?>"><?= admin_escape($x['byrLabel']) ?></span>
                                <strong class="tnum"><?= admin_escape(admin_money($x['total'])) ?></strong>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>

                <?php if ($totalPages > 1): ?>
                    <nav class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3 pt-3" style="border-top: 1px solid var(--ps-surface-high);" aria-label="Navigasi halaman daftar transaksi aktif">
                        <span class="ps-card-ket tnum">
                            Halaman <?= (int) $hal ?> dari <?= (int) $totalPages ?> · <?= (int) $totalItems ?> transaksi
                        </span>
                        <div class="ps-pager-group tnum" role="group" aria-label="Halaman">
                            <a href="<?= admin_escape($url(['hal' => max(1, $hal - 1)])) ?>"
                               class="ps-pager-btn <?= $hal <= 1 ? 'is-disabled' : '' ?>"
                               <?= $hal <= 1 ? 'aria-disabled="true" tabindex="-1"' : '' ?>
                               aria-label="Halaman sebelumnya">«</a>
                            <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                                <a href="<?= admin_escape($url(['hal' => $i])) ?>"
                                   class="ps-pager-btn <?= $i === (int) $hal ? 'is-active' : '' ?>"
                                   <?= $i === (int) $hal ? 'aria-current="page"' : '' ?>>
                                    <?= $i ?>
                                </a>
                            <?php endfor; ?>
                            <a href="<?= admin_escape($url(['hal' => min($totalPages, $hal + 1)])) ?>"
                               class="ps-pager-btn <?= $hal >= $totalPages ? 'is-disabled' : '' ?>"
                               <?= $hal >= $totalPages ? 'aria-disabled="true" tabindex="-1"' : '' ?>
                               aria-label="Halaman berikutnya">»</a>
                        </div>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</div>

<script>
    (function() {
        'use strict';
        var offset = <?= (int) $sekarang * 1000 ?> - Date.now();
        var p2 = function(n) {
            return String(n).padStart(2, '0');
        };
        var format = function(detik) {
            if (detik >= 86400) {
                return Math.floor(detik / 86400) + ' hari ' + Math.floor((detik % 86400) / 3600) + ' jam';
            }
            return p2(Math.floor(detik / 3600)) + ':' + p2(Math.floor((detik % 3600) / 60)) + ':' + p2(detik % 60);
        };
        var tick = function() {
            var kini = Date.now() + offset;
            document.querySelectorAll('.ps-timer[data-akhir]').forEach(function(el) {
                var sisa = Math.floor((Number(el.dataset.akhir) * 1000 - kini) / 1000);
                var telat = sisa < 0;
                el.textContent = (telat ? 'Terlambat ' : '') + format(Math.abs(sisa));
                el.classList.toggle('telat', telat);
            });
        };
        tick();
        setInterval(tick, 1000);

        var pilihCabang = document.getElementById('filterCabang');
        if (pilihCabang) {
            pilihCabang.addEventListener('change', function() {
                pilihCabang.form.submit();
            });
        }

        setInterval(function() {
            if (document.visibilityState !== 'visible') return;
            var a = document.activeElement;
            if (a && /^(INPUT|SELECT|TEXTAREA)$/.test(a.tagName)) return;
            window.location.reload();
        }, 60000);
    })();
</script>
<?php admin_page_footer(); ?>