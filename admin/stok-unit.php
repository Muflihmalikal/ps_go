<?php
require_once __DIR__ . '/_common.php';
require_role(['owner']);

const STOK_JENIS = ['ps3' => 'PS3', 'ps4' => 'PS4', 'ps5' => 'PS5', 'playbox' => 'PlayBox', 'tv' => 'TV'];

function stok_bool($v): bool
{
    return $v === true || $v === 't' || $v === 'true' || $v === 1 || $v === '1';
}

function stok_sisa_teks(int $detik): string
{
    $detik = abs($detik);
    if ($detik >= 86400) {
        return intdiv($detik, 86400) . ' hari ' . intdiv($detik % 86400, 3600) . ' jam';
    }
    return sprintf('%02d:%02d:%02d', intdiv($detik, 3600), intdiv($detik % 3600, 60), $detik % 60);
}

/** @return array{0:string,1:string} [label, warna] */
function stok_badge(array $u): array
{
    return match ($u['state']) {
        'tersedia'    => ['Tersedia', 'hijau'],
        'dipesan'     => ['Dipesan', 'amber'],
        'disewa'      => $u['terlambat']
            ? ['Terlambat Kembali', 'koral']
            : (($u['status_kini'] ?? '') === 'siap' ? ['Siap Diserahkan', 'biru'] : ['Sedang Disewa', 'biru']),
        'maintenance' => ['Maintenance', 'koral'],
        default       => ['Rusak', 'koral'],
    };
}

function stok_kelompok(string $state): string
{
    return in_array($state, ['maintenance', 'rusak'], true) ? 'perbaikan' : $state;
}

$user     = current_user();
$sekarang = time();

$validStatus = ['all', 'tersedia', 'dipesan', 'disewa', 'perbaikan'];
$jenis  = (string) ($_GET['jenis'] ?? 'all');
$status = (string) ($_GET['status'] ?? 'all');
if ($jenis !== 'all' && !isset(STOK_JENIS[$jenis])) {
    $jenis = 'all';
}
if (!in_array($status, $validStatus, true)) {
    $status = 'all';
}
$cari = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 60);

$galat    = null;
$cabangList = [];
$units    = [];
$cabangId = 0;

try {
    $cabangList = $pdo->query(
        "SELECT c.id_cabang, c.nama_cabang, c.is_active
           FROM cabang c
           LEFT JOIN unit_ps u ON u.id_cabang = c.id_cabang
          GROUP BY c.id_cabang, c.nama_cabang, c.is_active
         HAVING c.is_active OR COUNT(u.id_unit) > 0
          ORDER BY c.is_active DESC, c.nama_cabang"
    )->fetchAll();

    $unitRows = $pdo->query(
        "SELECT u.id_unit, u.id_cabang, c.nama_cabang, u.kode_barcode, u.nama_unit_ruang, u.status_unit, u.catatan_kondisi,
                ps.kategori, ps.nama_paket,
                cur.id_sewa AS sewa_kini, cur.status_sewa AS status_kini, cur.nama_pelanggan AS pelanggan_kini,
                cur.waktu_kembali_rencana AS kembali_kini, cur.terlambat AS terlambat_kini,
                nxt.id_sewa AS sewa_berikut, nxt.waktu_mulai AS mulai_berikut
           FROM unit_ps u
           JOIN cabang c      ON c.id_cabang = u.id_cabang
           JOIN paket_sewa ps ON ps.id_paket = u.id_paket
           LEFT JOIN LATERAL (
                SELECT pu.id_sewa, s.status_sewa, pu.waktu_kembali_rencana, usr.nama AS nama_pelanggan,
                       (s.status_sewa = 'terlambat'
                        OR (s.status_sewa IN ('aktif', 'habis') AND pu.waktu_kembali_rencana < now())) AS terlambat
                  FROM penyewaan_unit pu
                  JOIN penyewaan s   ON s.id_sewa = pu.id_sewa
                  JOIN users usr     ON usr.id_user = s.id_user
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
                   AND pu.id_sewa IS DISTINCT FROM cur.id_sewa
                 ORDER BY pu.waktu_mulai
                 LIMIT 1
           ) nxt ON TRUE
          WHERE ps.kategori IN ('ps3', 'ps4', 'ps5', 'playbox', 'tv')
          ORDER BY c.nama_cabang, u.kode_barcode"
    )->fetchAll();

    $urutJenis = array_flip(array_keys(STOK_JENIS));
    foreach ($unitRows as $r) {
        $state = match (true) {
            $r['status_unit'] === 'rusak'       => 'rusak',
            $r['status_unit'] === 'maintenance' => 'maintenance',
            $r['sewa_kini'] !== null            => 'disewa',
            $r['sewa_berikut'] !== null         => 'dipesan',
            default                             => 'tersedia',
        };
        $units[] = $r + [
            'state'     => $state,
            'terlambat' => $state === 'disewa' && stok_bool($r['terlambat_kini']),
            'urutJenis' => $urutJenis[$r['kategori']] ?? 99,
        ];
    }
} catch (PDOException $e) {
    error_log('Stok unit gagal dimuat: ' . $e->getMessage());
    $galat = 'Data unit belum bisa dimuat. Coba muat ulang halaman.';
}

$idCabangAda = array_map(fn($c) => (int) $c['id_cabang'], $cabangList);
$cabangId = (int) (filter_var($_GET['cabang'] ?? 0, FILTER_VALIDATE_INT) ?: 0);
if (!in_array($cabangId, $idCabangAda, true)) {
    $cabangId = 0;
}
$namaCabangDipilih = null;
foreach ($cabangList as $c) {
    if ((int) $c['id_cabang'] === $cabangId) {
        $namaCabangDipilih = $c['nama_cabang'];
    }
}

// Matriks per cabang x jenis (selalu semua cabang, tidak terpengaruh filter)
$matriks = [];
foreach ($cabangList as $c) {
    $matriks[(int) $c['id_cabang']] = ['jenis' => [], 'total' => 0, 'tersedia' => 0, 'perbaikan' => 0];
}
foreach ($units as $u) {
    $m = &$matriks[(int) $u['id_cabang']];
    $m['jenis'][$u['kategori']]['total']    = ($m['jenis'][$u['kategori']]['total'] ?? 0) + 1;
    $m['jenis'][$u['kategori']]['tersedia'] = ($m['jenis'][$u['kategori']]['tersedia'] ?? 0) + ($u['state'] === 'tersedia' ? 1 : 0);
    $m['total']++;
    $m['tersedia']  += $u['state'] === 'tersedia' ? 1 : 0;
    $m['perbaikan'] += stok_kelompok($u['state']) === 'perbaikan' ? 1 : 0;
    unset($m);
}

// Saring bertahap: cabang -> jenis -> status -> pencarian (hitungan chip mengikuti tahap sebelumnya)
$unitCabang = array_values(array_filter($units, fn($u) => !$cabangId || (int) $u['id_cabang'] === $cabangId));
$hitungJenis = ['all' => count($unitCabang)];
foreach (array_keys(STOK_JENIS) as $k) {
    $hitungJenis[$k] = count(array_filter($unitCabang, fn($u) => $u['kategori'] === $k));
}
$unitJenis = array_values(array_filter($unitCabang, fn($u) => $jenis === 'all' || $u['kategori'] === $jenis));
$hitungStatus = ['all' => count($unitJenis), 'tersedia' => 0, 'dipesan' => 0, 'disewa' => 0, 'perbaikan' => 0];
foreach ($unitJenis as $u) {
    $hitungStatus[stok_kelompok($u['state'])]++;
}
$tampil = array_values(array_filter($unitJenis, function ($u) use ($status, $cari) {
    if ($status !== 'all' && stok_kelompok($u['state']) !== $status) {
        return false;
    }
    if ($cari !== '') {
        $jerami = $u['kode_barcode'] . ' ' . $u['nama_unit_ruang'] . ' ' . $u['nama_paket'] . ' ' . ($u['sewa_kini'] ?? '');
        return mb_stripos($jerami, $cari) !== false;
    }
    return true;
}));
usort($tampil, function ($a, $b) use ($status) {
    if ($status === 'disewa') {
        return [$b['terlambat'], (string) $a['kembali_kini']] <=> [$a['terlambat'], (string) $b['kembali_kini']];
    }
    return [$a['nama_cabang'], $a['urutJenis'], $a['kode_barcode']] <=> [$b['nama_cabang'], $b['urutJenis'], $b['kode_barcode']];
});
$terpotong = count($tampil) > 300;
$tampil = array_slice($tampil, 0, 300);

// KPI mengikuti filter cabang saja
$kpi = ['total' => count($unitCabang), 'tersedia' => 0, 'dipesan' => 0, 'disewa' => 0, 'terlambat' => 0, 'maintenance' => 0, 'rusak' => 0];
foreach ($unitCabang as $u) {
    $kpi[$u['state']]++;
    $kpi['terlambat'] += $u['terlambat'] ? 1 : 0;
}

$url = function (array $ubah = []) use ($jenis, $status, $cabangId, $cari): string {
    $q = array_merge(['cabang' => $cabangId, 'jenis' => $jenis, 'status' => $status, 'q' => $cari], $ubah);
    $q = array_filter($q, fn($v) => $v !== '' && $v !== 0 && $v !== 'all');
    return 'stok-unit.php' . ($q ? '?' . http_build_query($q) : '');
};
$fmtTgl = fn(?string $v) => $v ? admin_format_datetime($v) : '-';
$tglSekarang = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('d M Y H:i') . ' WIB';

admin_page_header('Stok & Status Unit', 'stock', null, [], 0);
?>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Instrument+Sans:wght@400;500;600&family=Mulish:wght@600;700;800&family=Source+Code+Pro:wght@500;600&display=swap">

<div class="dash">
    <section class="ps-hero" aria-label="Stok dan status unit">
        <div>
            <h2>Stok &amp; Status Unit</h2>
            <p class="ps-hero-ket">Ketersediaan fisik unit konsol dan TV di <?= $namaCabangDipilih ? admin_escape($namaCabangDipilih) : 'seluruh cabang' ?> · hanya baca, tidak ada tindakan yang bisa dilakukan dari halaman ini</p>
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
                ['amber', 'bi-hdd-stack',          'Total Unit',    number_format($kpi['total'], 0, ',', '.'),    'Konsol dan TV, tanpa paket combo'],
                ['hijau', 'bi-check-circle',       'Tersedia',      number_format($kpi['tersedia'], 0, ',', '.'), $kpi['dipesan'] . ' unit lain sudah dipesan'],
                ['biru',  'bi-box-arrow-up-right', 'Sedang Disewa', number_format($kpi['disewa'], 0, ',', '.'),   $kpi['terlambat'] . ' terlambat kembali'],
                ['koral', 'bi-tools',              'Perbaikan',     number_format($kpi['maintenance'] + $kpi['rusak'], 0, ',', '.'), $kpi['maintenance'] . ' maintenance · ' . $kpi['rusak'] . ' rusak'],
            ] as [$tone, $ikon, $label, $nilai, $ket]): ?>
                <div class="col-6 col-xl-3">
                    <div class="ps-kpi ps-kpi-<?= $tone ?>">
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

        <section class="ps-card" aria-labelledby="judulMatriks">
            <div class="ps-card-head">
                <div>
                    <h3 class="ps-card-judul" id="judulMatriks">Ketersediaan per Cabang</h3>
                    <p class="ps-card-ket">Angka = unit tersedia / total unit. Kuning berarti tidak ada unit tersedia. Pilih nama cabang untuk menyaring daftar.</p>
                </div>
            </div>
            <?php if (!$cabangList): ?>
                <p class="ps-kosong">Belum ada cabang.</p>
            <?php else:
                $sel = function (array $cell): string {
                    if (empty($cell['total'])) {
                        return '–';
                    }
                    $teks = (int) $cell['tersedia'] . ' / ' . (int) $cell['total'];
                    return $cell['tersedia'] === 0
                        ? '<span class="ps-badge ps-badge-amber">' . $teks . '</span>'
                        : $teks;
                };
                $totalSemua = ['jenis' => [], 'total' => 0, 'tersedia' => 0, 'perbaikan' => 0];
                foreach ($matriks as $m) {
                    foreach ($m['jenis'] as $k => $cell) {
                        $totalSemua['jenis'][$k]['total']    = ($totalSemua['jenis'][$k]['total'] ?? 0) + $cell['total'];
                        $totalSemua['jenis'][$k]['tersedia'] = ($totalSemua['jenis'][$k]['tersedia'] ?? 0) + $cell['tersedia'];
                    }
                    $totalSemua['total']     += $m['total'];
                    $totalSemua['tersedia']  += $m['tersedia'];
                    $totalSemua['perbaikan'] += $m['perbaikan'];
                }
            ?>
                <div class="ps-tabel-bungkus d-none d-md-block" style="margin-top: 0;">
                    <table class="ps-tabel ps-tabel-lega">
                        <thead>
                            <tr>
                                <th scope="col">Cabang</th>
                                <?php foreach (STOK_JENIS as $label): ?>
                                    <th scope="col" class="kanan"><?= admin_escape($label) ?></th>
                                <?php endforeach; ?>
                                <th scope="col" class="kanan">Total</th>
                                <th scope="col" class="kanan">Perbaikan</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($cabangList as $c): $m = $matriks[(int) $c['id_cabang']]; ?>
                                <tr>
                                    <th scope="row">
                                        <a class="ps-tautan" href="<?= admin_escape($url(['cabang' => (int) $c['id_cabang']])) ?>" <?= (int) $c['id_cabang'] === $cabangId ? 'aria-current="true"' : '' ?>><?= admin_escape($c['nama_cabang']) ?></a>
                                        <?php if (!stok_bool($c['is_active'])): ?><span class="ps-badge ps-badge-abu">Nonaktif</span><?php endif; ?>
                                    </th>
                                    <?php foreach (array_keys(STOK_JENIS) as $k): ?>
                                        <td class="kanan"><?= $sel($m['jenis'][$k] ?? []) ?></td>
                                    <?php endforeach; ?>
                                    <td class="kanan"><strong><?= $sel($m) ?></strong></td>
                                    <td class="kanan"><?= $m['perbaikan'] > 0 ? '<span class="ps-badge ps-badge-koral">' . (int) $m['perbaikan'] . '</span>' : '0' ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <?php if (count($cabangList) > 1): ?>
                            <tfoot>
                                <tr>
                                    <th scope="row"><a class="ps-tautan" href="<?= admin_escape($url(['cabang' => 0])) ?>" <?= !$cabangId ? 'aria-current="true"' : '' ?>>Semua cabang</a></th>
                                    <?php foreach (array_keys(STOK_JENIS) as $k): ?>
                                        <td class="kanan"><?= $sel($totalSemua['jenis'][$k] ?? []) ?></td>
                                    <?php endforeach; ?>
                                    <td class="kanan"><strong><?= $sel($totalSemua) ?></strong></td>
                                    <td class="kanan"><strong><?= (int) $totalSemua['perbaikan'] ?></strong></td>
                                </tr>
                            </tfoot>
                        <?php endif; ?>
                    </table>
                </div>

                <div class="ps-daftar-mobile d-md-none">
                    <?php foreach ($cabangList as $c): $m = $matriks[(int) $c['id_cabang']]; ?>
                        <div class="ps-tile">
                            <div class="ps-tile-head">
                                <h4><a class="ps-tautan" href="<?= admin_escape($url(['cabang' => (int) $c['id_cabang']])) ?>"><?= admin_escape($c['nama_cabang']) ?></a></h4>
                                <span class="ps-tile-pct"><?= (int) $m['tersedia'] ?> / <?= (int) $m['total'] ?></span>
                            </div>
                            <?php foreach (STOK_JENIS as $k => $label): if (empty($m['jenis'][$k]['total'])) continue; ?>
                                <div class="ps-baris"><span><?= admin_escape($label) ?></span><span><?= $sel($m['jenis'][$k]) ?></span></div>
                            <?php endforeach; ?>
                            <?php if ($m['perbaikan'] > 0): ?>
                                <div class="ps-baris"><span>Perbaikan</span><span><span class="ps-badge ps-badge-koral"><?= (int) $m['perbaikan'] ?></span></span></div>
                            <?php endif; ?>
                            <?php if (!stok_bool($c['is_active'])): ?>
                                <div class="ps-baris"><span>Status cabang</span><span>Nonaktif</span></div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <section class="ps-card" aria-labelledby="judulFilter">
            <div class="ps-card-head">
                <div>
                    <h3 class="ps-card-judul" id="judulFilter">Saring Unit</h3>
                    <p class="ps-card-ket">Cari berdasarkan serial, nama ruang, nama paket, atau kode pesanan yang sedang memakai unit</p>
                </div>
            </div>
            <form method="get" action="stok-unit.php" class="ps-filter">
                <input type="hidden" name="jenis" value="<?= admin_escape($jenis) ?>">
                <input type="hidden" name="status" value="<?= admin_escape($status) ?>">
                <label class="visually-hidden" for="filterCabang">Cabang</label>
                <select class="form-select" id="filterCabang" name="cabang">
                    <option value="0">Semua cabang</option>
                    <?php foreach ($cabangList as $c): ?>
                        <option value="<?= (int) $c['id_cabang'] ?>" <?= (int) $c['id_cabang'] === $cabangId ? 'selected' : '' ?>><?= admin_escape($c['nama_cabang']) ?></option>
                    <?php endforeach; ?>
                </select>
                <label class="visually-hidden" for="cariUnit">Cari unit</label>
                <input type="search" class="form-control" id="cariUnit" name="q" maxlength="60" value="<?= admin_escape($cari) ?>" placeholder="Serial, ruang, paket, atau kode pesanan">
                <button type="submit" class="btn btn-primary"><i class="bi bi-search" aria-hidden="true"></i> Cari</button>
            </form>
            <nav class="ps-chip-group ps-chip-baris" aria-label="Jenis unit">
                <a href="<?= admin_escape($url(['jenis' => 'all'])) ?>" class="ps-chip ps-chip-terang" <?= $jenis === 'all' ? 'aria-current="true"' : '' ?>>Semua jenis <span class="tnum"><?= (int) $hitungJenis['all'] ?></span></a>
                <?php foreach (STOK_JENIS as $k => $label): ?>
                    <a href="<?= admin_escape($url(['jenis' => $k])) ?>" class="ps-chip ps-chip-terang" <?= $jenis === $k ? 'aria-current="true"' : '' ?>><?= admin_escape($label) ?> <span class="tnum"><?= (int) $hitungJenis[$k] ?></span></a>
                <?php endforeach; ?>
            </nav>
            <nav class="ps-chip-group ps-chip-baris" aria-label="Status unit">
                <?php foreach ([['all', 'Semua status'], ['tersedia', 'Tersedia'], ['dipesan', 'Dipesan'], ['disewa', 'Sedang disewa'], ['perbaikan', 'Perbaikan']] as [$kode, $nama]): ?>
                    <a href="<?= admin_escape($url(['status' => $kode])) ?>" class="ps-chip ps-chip-terang" <?= $status === $kode ? 'aria-current="true"' : '' ?>><?= admin_escape($nama) ?> <span class="tnum"><?= (int) $hitungStatus[$kode] ?></span></a>
                <?php endforeach; ?>
            </nav>
        </section>

        <section class="ps-card" aria-labelledby="judulDaftar">
            <div class="ps-card-head">
                <div>
                    <h3 class="ps-card-judul" id="judulDaftar">Daftar Unit Fisik</h3>
                    <p class="ps-card-ket">Status dihitung dari kondisi unit dan jadwal sewa saat ini<?= $terpotong ? ' · menampilkan 300 unit pertama, persempit dengan filter' : '' ?></p>
                </div>
                <span class="ps-card-angka"><?= count($tampil) ?> unit</span>
            </div>

            <?php if (!$tampil): ?>
                <p class="ps-kosong">Tidak ada unit yang cocok dengan filter.</p>
            <?php else: ?>
                <div class="ps-tabel-bungkus d-none d-md-block" style="margin-top: 0;">
                    <table class="ps-tabel ps-tabel-lega" id="tabelUnit">
                        <thead>
                            <tr>
                                <th scope="col">Unit</th>
                                <th scope="col">Cabang</th>
                                <th scope="col">Jenis &amp; Paket</th>
                                <th scope="col">Status</th>
                                <th scope="col">Keterangan</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($tampil as $u): [$bLabel, $bWarna] = stok_badge($u); $akhir = $u['kembali_kini'] ? (new DateTimeImmutable($u['kembali_kini']))->getTimestamp() : null; ?>
                                <tr>
                                    <td>
                                        <span class="ps-mono"><?= admin_escape($u['kode_barcode']) ?></span>
                                        <span class="ps-sub"><?= admin_escape($u['nama_unit_ruang'] ?: 'Tanpa nama ruang') ?></span>
                                    </td>
                                    <td><?= admin_escape($u['nama_cabang']) ?></td>
                                    <td>
                                        <strong><?= admin_escape(STOK_JENIS[$u['kategori']] ?? strtoupper($u['kategori'])) ?></strong>
                                        <span class="ps-sub"><?= admin_escape($u['nama_paket']) ?></span>
                                    </td>
                                    <td><span class="ps-badge ps-badge-<?= $bWarna ?>"><?= admin_escape($bLabel) ?></span></td>
                                    <td>
                                        <?php if ($u['state'] === 'disewa'): ?>
                                            <span class="ps-mono"><?= admin_escape($u['sewa_kini']) ?></span>
                                            <span class="ps-sub"><?= admin_escape($u['pelanggan_kini']) ?> · kembali <?= admin_escape($fmtTgl($u['kembali_kini'])) ?></span>
                                            <?php if (($u['status_kini'] ?? '') === 'siap'): ?>
                                                <span class="ps-sub">Menunggu serah terima</span>
                                            <?php elseif ($akhir !== null): ?>
                                                <span class="ps-timer<?= $u['terlambat'] ? ' telat' : '' ?>" data-akhir="<?= (int) $akhir ?>"><?= $akhir < $sekarang ? 'Terlambat ' : '' ?><?= admin_escape(stok_sisa_teks($akhir - $sekarang)) ?></span>
                                            <?php endif; ?>
                                        <?php elseif ($u['state'] === 'dipesan'): ?>
                                            <span class="ps-mono"><?= admin_escape($u['sewa_berikut']) ?></span>
                                            <span class="ps-sub">Dipesan mulai <?= admin_escape($fmtTgl($u['mulai_berikut'])) ?></span>
                                        <?php elseif ($u['state'] === 'maintenance' || $u['state'] === 'rusak'): ?>
                                            <?= admin_escape($u['catatan_kondisi'] ?: 'Tanpa catatan kondisi') ?>
                                        <?php else: ?>
                                            <span class="ps-sub" style="margin-top: 0;">Siap disewa</span>
                                        <?php endif; ?>
                                        <?php if ($u['state'] === 'disewa' && $u['sewa_berikut']): ?>
                                            <span class="ps-sub">Berikutnya: <?= admin_escape($fmtTgl($u['mulai_berikut'])) ?></span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="ps-daftar-mobile d-md-none">
                    <?php foreach ($tampil as $u): [$bLabel, $bWarna] = stok_badge($u); $akhir = $u['kembali_kini'] ? (new DateTimeImmutable($u['kembali_kini']))->getTimestamp() : null; ?>
                        <article class="ps-item">
                            <div class="ps-item-atas">
                                <div>
                                    <span class="ps-mono"><?= admin_escape($u['kode_barcode']) ?></span>
                                    <span class="ps-sub"><?= admin_escape($u['nama_unit_ruang'] ?: 'Tanpa nama ruang') ?></span>
                                </div>
                                <span class="ps-badge ps-badge-<?= $bWarna ?>"><?= admin_escape($bLabel) ?></span>
                            </div>
                            <div class="ps-baris"><span>Cabang</span><span><?= admin_escape($u['nama_cabang']) ?></span></div>
                            <div class="ps-baris"><span>Jenis</span><span><?= admin_escape(STOK_JENIS[$u['kategori']] ?? strtoupper($u['kategori'])) ?> · <?= admin_escape($u['nama_paket']) ?></span></div>
                            <?php if ($u['state'] === 'disewa'): ?>
                                <div class="ps-baris"><span>Pesanan</span><span class="ps-mono" style="text-align: right;"><?= admin_escape($u['sewa_kini']) ?></span></div>
                                <div class="ps-baris"><span>Pelanggan</span><span><?= admin_escape($u['pelanggan_kini']) ?></span></div>
                                <div class="ps-baris"><span>Kembali</span><span class="tnum"><?= admin_escape($fmtTgl($u['kembali_kini'])) ?></span></div>
                                <?php if (($u['status_kini'] ?? '') === 'siap'): ?>
                                    <div class="ps-baris"><span>Keterangan</span><span>Menunggu serah terima</span></div>
                                <?php elseif ($akhir !== null): ?>
                                    <div class="ps-baris"><span>Sisa waktu</span><span><span class="ps-timer<?= $u['terlambat'] ? ' telat' : '' ?>" data-akhir="<?= (int) $akhir ?>"><?= $akhir < $sekarang ? 'Terlambat ' : '' ?><?= admin_escape(stok_sisa_teks($akhir - $sekarang)) ?></span></span></div>
                                <?php endif; ?>
                            <?php elseif ($u['state'] === 'dipesan'): ?>
                                <div class="ps-baris"><span>Pesanan</span><span class="ps-mono" style="text-align: right;"><?= admin_escape($u['sewa_berikut']) ?></span></div>
                                <div class="ps-baris"><span>Mulai</span><span class="tnum"><?= admin_escape($fmtTgl($u['mulai_berikut'])) ?></span></div>
                            <?php elseif ($u['state'] === 'maintenance' || $u['state'] === 'rusak'): ?>
                                <div class="ps-baris"><span>Catatan</span><span><?= admin_escape($u['catatan_kondisi'] ?: 'Tanpa catatan kondisi') ?></span></div>
                            <?php else: ?>
                                <div class="ps-baris"><span>Keterangan</span><span>Siap disewa</span></div>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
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

        // Muat ulang otomatis tiap 60 detik, kecuali tab tersembunyi atau sedang mengisi kolom.
        setInterval(function() {
            if (document.visibilityState !== 'visible') return;
            var a = document.activeElement;
            if (a && /^(INPUT|SELECT|TEXTAREA)$/.test(a.tagName)) return;
            window.location.reload();
        }, 60000);
    })();
</script>
<?php admin_page_footer(); ?>