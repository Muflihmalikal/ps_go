<?php

require_once __DIR__ . '/../config/koneksi.php';
require_once __DIR__ . '/../config/sewa.php';
require_once __DIR__ . '/../includes/auth.php';

require_role(['pelanggan']);
$idUser = (int) (current_user()['id_user'] ?? 0);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    try {
        if (!verify_csrf_token()) {
            throw new SewaGagal('Form sudah kedaluwarsa. Muat ulang halaman lalu coba lagi.');
        }
        if (($_POST['action'] ?? '') !== 'batal') {
            throw new SewaGagal('Aksi tidak dikenal.');
        }
        $token = is_string($_POST['kode'] ?? null) && strlen($_POST['kode']) <= 200 ? $_POST['kode'] : '';
        $kode  = decrypt_id($token);
        if ($kode === false || !preg_match('/^[A-Z0-9]{2,5}-\d{8}-\d{4,}$/', (string) $kode)) {
            throw new SewaGagal('Pesanan tidak valid.');
        }

        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
            'SELECT s.status_sewa, b.status_bayar
               FROM penyewaan s
               LEFT JOIN pembayaran b ON b.id_sewa = s.id_sewa
              WHERE s.id_sewa = :k AND s.id_user = :u
                FOR UPDATE OF s'
        );
        $stmt->execute(['k' => $kode, 'u' => $idUser]);
        $baris = $stmt->fetch();
        if (!$baris) {
            throw new SewaGagal('Pesanan tidak ditemukan.');
        }
        if ($baris['status_sewa'] !== 'menunggu') {
            throw new SewaGagal('Pesanan ini sudah diproses dan tidak bisa dibatalkan dari sini. Hubungi toko.');
        }
        if (in_array($baris['status_bayar'], ['menunggu_verifikasi', 'lunas'], true)) {
            throw new SewaGagal('Pembayaran sudah dikirim. Hubungi toko bila ingin membatalkan.');
        }
        $pdo->prepare(
            "UPDATE penyewaan SET status_sewa = 'dibatalkan', alasan_penolakan = 'Dibatalkan oleh pelanggan', batas_bayar = NULL
              WHERE id_sewa = :k"
        )->execute(['k' => $kode]);
        $pdo->commit();

        try {
            $pdo->prepare(
                "INSERT INTO audit_log (id_user, aksi, tabel, id_target, ip) VALUES (:u, 'batal_pelanggan', 'penyewaan', :t, :ip)"
            )->execute(['u' => $idUser, 't' => (string) $kode, 'ip' => client_ip()]);
        } catch (Throwable $e) {
            error_log('Pesanan: gagal mencatat audit: ' . $e->getMessage());
        }
        $_SESSION['info_pesanan'] = 'Pesanan dibatalkan. Unit sudah dilepas kembali.';
    } catch (SewaGagal $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['error_pesanan'] = $e->getMessage();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Pesanan: pembatalan gagal: ' . $e->getMessage());
        $_SESSION['error_pesanan'] = 'Pembatalan gagal karena gangguan sistem. Silakan coba lagi.';
    }
    header('Location: Pesanan.php');
    exit;
}

$pdo->query('SELECT batalkan_pesanan_kedaluwarsa()')->fetchColumn();

$stmt = $pdo->prepare(
    "SELECT s.id_sewa, s.id_paket, s.tipe_layanan, s.tipe_sewa, s.durasi, s.jenis_tarif,
            s.waktu_mulai, s.waktu_kembali_rencana, s.waktu_kembali_aktual, s.batas_bayar, s.created_at,
            s.total_biaya, s.status_sewa, s.alasan_penolakan, s.jenis_jaminan, s.status_verifikasi_jaminan,
            s.updated_at, op.nama AS nama_operator, op.no_wa AS wa_operator,
            CASE WHEN s.batas_bayar IS NULL THEN NULL
                 ELSE GREATEST(0, EXTRACT(EPOCH FROM (s.batas_bayar - now())))::int END AS sisa_bayar,
            p.nama_paket, p.kategori, p.gambar,
            c.nama_cabang, c.alamat,
            c.no_wa AS wa_cabang,
            di.alamat_tujuan, di.kecamatan, di.patokan, di.status_delivery,
            b.status_bayar, b.metode_pembayaran, b.file_bukti, b.catatan_verifikasi, b.waktu_bayar, b.waktu_verifikasi,
            d.keterlambatan_jam, d.total_denda, d.status_denda,
            (SELECT l.kondisi_unit FROM log_serah_terima l
              WHERE l.id_sewa = s.id_sewa AND l.jenis_log = 'pengembalian'
              ORDER BY l.id_log DESC LIMIT 1) AS kondisi_kembali
       FROM penyewaan s
       JOIN paket_sewa p ON p.id_paket = s.id_paket
       JOIN cabang c     ON c.id_cabang = s.id_cabang
       LEFT JOIN pembayaran b ON b.id_sewa = s.id_sewa
       LEFT JOIN delivery_info di ON di.id_sewa = s.id_sewa
       LEFT JOIN users op ON op.id_user = s.id_operator
       LEFT JOIN denda d      ON d.id_sewa = s.id_sewa
      WHERE s.id_user = :u
      ORDER BY s.created_at DESC
      LIMIT 200"
);
$stmt->execute(['u' => $idUser]);
$pesanan = $stmt->fetchAll();

$unitPer = [];
if ($pesanan) {
    $daftar = '{' . implode(',', array_map(static fn($r) => '"' . $r['id_sewa'] . '"', $pesanan)) . '}';
    $stmt = $pdo->prepare(
        'SELECT pu.id_sewa, un.kode_barcode, un.nama_unit_ruang
           FROM penyewaan_unit pu
           JOIN unit_ps un ON un.id_unit = pu.id_unit
          WHERE pu.id_sewa = ANY(CAST(:ids AS varchar[]))
          ORDER BY pu.id_sewa, un.id_unit'
    );
    $stmt->execute(['ids' => $daftar]);
    foreach ($stmt->fetchAll() as $u) {
        $unitPer[$u['id_sewa']][] = $u['nama_unit_ruang'] . ' (' . $u['kode_barcode'] . ')';
    }
}

$info  = (string) ($_SESSION['info_pesanan'] ?? '');
$error = (string) ($_SESSION['error_pesanan'] ?? '');
$bukaCodKode = (string) ($_SESSION['buka_cod_pesanan'] ?? '');
$bukaStatusKode = (string) ($_SESSION['buka_status_bayar'] ?? '');
unset($_SESSION['info_pesanan'], $_SESSION['error_pesanan'], $_SESSION['buka_cod_pesanan'], $_SESSION['buka_status_bayar']);

if ($bukaCodKode === '' && !empty($_GET['popup_cod'])) {
    $decCod = decrypt_id((string) $_GET['popup_cod']);
    if ($decCod !== false) {
        $bukaCodKode = (string) $decCod;
    }
}

if ($bukaStatusKode === '' && !empty($_GET['popup_bayar'])) {
    $decBayar = decrypt_id((string) $_GET['popup_bayar']);
    if ($decBayar !== false) {
        $bukaStatusKode = (string) $decBayar;
    }
}

$bulan = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
$waktu = static function (?string $s): ?DateTimeImmutable {
    if ($s === null || $s === '') {
        return null;
    }
    try {
        return (new DateTimeImmutable($s))->setTimezone(new DateTimeZone(SEWA_TZ));
    } catch (Exception $e) {
        return null;
    }
};
$tgl = static function (?string $s) use ($waktu, $bulan): string {
    $d = $waktu($s);
    return $d ? $d->format('d') . ' ' . $bulan[(int) $d->format('n') - 1] . ' ' . $d->format('Y, H:i') . ' WIB' : '-';
};
$tglPendek = static function (?string $s) use ($waktu, $bulan): string {
    $d = $waktu($s);
    return $d ? $d->format('d') . ' ' . $bulan[(int) $d->format('n') - 1] . ' ' . $d->format('Y') : '-';
};
$rp = static fn($n): string => 'Rp ' . number_format((float) $n, 0, ',', '.');

$gambarBawaan = ['ps3' => 'ps3.png', 'ps4' => 'ps4.png', 'ps5' => 'ps5-banner.png', 'playbox' => 'playbox.png', 'combo' => 'paket-ps4.png', 'tv' => 'tv-43.png'];
$srcGambar = static function (array $r) use ($gambarBawaan): string {
    $berkas = basename(str_replace('\\', '/', trim((string) ($r['gambar'] ?? ''))));
    if (!preg_match('/^[A-Za-z0-9._-]+$/', $berkas)) {
        $berkas = $gambarBawaan[$r['kategori']] ?? 'ps4.png';
    }
    return '../assets/img/' . $berkas;
};

$layananLabel = ['pickup' => 'Ambil di Toko', 'ditempat' => 'Main di Tempat', 'delivery' => 'Diantar ke Rumah'];
$layananIkon  = ['pickup' => 'bi-shop', 'ditempat' => 'bi-controller', 'delivery' => 'bi-truck'];
$metodeLabel  = ['transfer' => 'Transfer', 'qris' => 'QRIS', 'cod' => 'Bayar di Toko', 'cash' => 'Tunai'];
$kondisiLabel = ['baik' => 'Unit kembali baik', 'maint' => 'Perlu maintenance', 'rusak' => 'Unit rusak'];

$lokasiTeks = static function (array $r): string {
    if ($r['tipe_layanan'] === 'delivery' && !empty($r['alamat_tujuan'])) {
        return $r['alamat_tujuan'] . ', ' . $r['kecamatan'] . (!empty($r['patokan']) ? ' (patokan: ' . $r['patokan'] . ')' : '');
    }
    return $r['nama_cabang'] . ', ' . $r['alamat'];
};
$jaminanDiterima = static fn(array $r): bool => ($r['status_verifikasi_jaminan'] ?? '') === 'terverifikasi';

$namaPelanggan = (string) (current_user()['nama'] ?? '');
$waLink = static function (?string $no, string $teks = ''): string {
    $d = preg_replace('/\D/', '', (string) $no) ?? '';
    if ($d === '') {
        return '';
    }
    if (str_starts_with($d, '0')) {
        $d = '62' . substr($d, 1);
    } elseif (str_starts_with($d, '8')) {
        $d = '62' . $d;
    }
    return 'https://wa.me/' . $d . ($teks !== '' ? '?text=' . rawurlencode($teks) : '');
};
$modalLacak = '';

$bayarBadge = static function (?string $status, ?string $metode): array {
    return match ($status) {
        'lunas'               => ['Lunas', 'bg-success-subtle text-success border border-success-subtle'],
        'menunggu_verifikasi' => ['Menunggu Verifikasi', 'bg-warning-subtle text-warning-emphasis border border-warning-subtle'],
        'ditolak'             => ['Bukti Ditolak', 'bg-danger-subtle text-danger border border-danger-subtle'],
        default               => $metode === 'cod'
            ? ['Bayar di Toko', 'bg-info-subtle text-info-emphasis border border-info-subtle']
            : ['Belum Dibayar', 'bg-secondary-subtle text-secondary border'],
    };
};

$aktif = $selesai = $batal = [];
foreach ($pesanan as $r) {
    if (in_array($r['status_sewa'], ['menunggu', 'siap', 'aktif', 'habis', 'terlambat', 'diantar', 'sampai'], true)) {
        $aktif[] = $r;
    } elseif ($r['status_sewa'] === 'selesai') {
        $selesai[] = $r;
    } else {
        $batal[] = $r;
    }
}
$riwayat = array_merge($selesai, $batal);
usort($riwayat, static fn($a, $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));

$pageTitle = 'PS Rental - Pesanan';
$footerLibs = ['jsbarcode'];
include __DIR__ . '/../includes/header.php';
?>
<div class="app-card">
  <div class="d-flex flex-column flex-sm-row justify-content-between align-items-start gap-3 mb-4">
    <div>
      <h3 class="fw-bold text-dark mb-1">Pesanan Saya</h3>
      <p class="text-muted small mb-0">Pantau status pembayaran, waktu sewa yang berjalan, dan riwayat peminjaman.</p>
    </div>
    <a href="<?= e($base) ?>index.php" class="btn btn-primary btn-sm px-4 py-2 rounded-pill fw-semibold shadow-sm">
      <i class="bi bi-plus-lg me-1"></i> Sewa Unit Lagi
    </a>
  </div>

  <?php if ($info !== ''): ?>
    <div class="alert alert-success d-flex gap-2" role="alert"><i class="bi bi-check-circle-fill"></i><div><?= e($info) ?></div></div>
  <?php endif; ?>
  <?php if ($error !== ''): ?>
    <div class="alert alert-danger d-flex gap-2" role="alert"><i class="bi bi-exclamation-triangle-fill"></i><div><?= e($error) ?></div></div>
  <?php endif; ?>

  <div class="d-flex flex-wrap gap-2" id="tabPesanan">
    <button type="button" class="btn btn-primary btn-sm px-3 rounded-pill fw-semibold" data-tab="all">Semua Pesanan (<?= count($pesanan) ?>)</button>
    <button type="button" class="btn bg-light border text-secondary btn-sm px-3 rounded-pill" data-tab="active">Sedang Berlangsung (<?= count($aktif) ?>)</button>
    <button type="button" class="btn bg-light border text-secondary btn-sm px-3 rounded-pill" data-tab="done">Selesai (<?= count($selesai) ?>)</button>
    <button type="button" class="btn bg-light border text-secondary btn-sm px-3 rounded-pill" data-tab="cancel">Dibatalkan (<?= count($batal) ?>)</button>
  </div>
</div>

<?php if (!$pesanan): ?>
  <div class="card-custom p-4 text-center text-muted mb-4">
    <i class="bi bi-bag fs-1 d-block mb-2"></i>
    Belum ada pesanan. <a href="<?= e($base) ?>index.php" class="fw-semibold">Pilih unit dan mulai sewa</a>.
  </div>
<?php endif; ?>

<?php if ($aktif): ?>
<div class="mb-5" id="sectionBerlangsung">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-1 mb-3">
    <h6 class="fw-bold mb-0 d-flex align-items-center gap-2">
      <i class="bi bi-circle-fill text-primary fz-px-10"></i> Pesanan Sedang Berlangsung
      <span class="badge bg-primary-subtle text-primary rounded-pill"><?= count($aktif) ?> Pesanan</span>
    </h6>
  </div>

  <div class="row row-cols-1 row-cols-xl-2 g-4">
    <?php foreach ($aktif as $idx => $r):
        $kode  = $r['id_sewa'];
        $tokenKode = encrypt_id($kode);
        $st    = $r['status_sewa'];
        $units = $unitPer[$kode] ?? [];
        $selesaiTs = ($waktu($r['waktu_kembali_rencana']) ?? new DateTimeImmutable())->getTimestamp();
        $mulaiTs   = ($waktu($r['waktu_mulai']) ?? new DateTimeImmutable())->getTimestamp();
        $sedangBerjalan = in_array($st, ['aktif', 'habis', 'terlambat'], true);
        $telat = $sedangBerjalan && (time() > $selesaiTs || in_array($st, ['habis', 'terlambat'], true));
        [$bayarLabel, $bayarKelas] = $bayarBadge($r['status_bayar'], $r['metode_pembayaran']);
        $durasiLabel = (int) $r['durasi'] . ($r['tipe_sewa'] === 'harian' ? ' Hari' : ' Jam');
        $menungguVerif = $st === 'menunggu' && $r['status_bayar'] === 'menunggu_verifikasi';
        $isCodMenunggu = $st === 'menunggu' && $r['metode_pembayaran'] === 'cod' && !in_array($r['status_bayar'], ['menunggu_verifikasi', 'lunas'], true);
        $bisaBatal = $st === 'menunggu' && !in_array($r['status_bayar'], ['menunggu_verifikasi', 'lunas'], true);
        $persiapan = $st === 'siap' && $r['tipe_layanan'] === 'delivery';
        $statusBadge = match (true) {
            $telat                => ['Waktu Habis · Segera Kembalikan', 'bg-danger-subtle text-danger border border-danger-subtle', 'bi-alarm'],
            $st === 'aktif'       => ['Sedang Aktif Dimainkan', 'bg-primary-subtle text-primary border border-primary-subtle', 'bi-controller'],
            $persiapan            => ['Persiapan Pengantaran', 'bg-info-subtle text-info-emphasis border border-info-subtle', 'bi-box-seam'],
            $st === 'siap'        => ['Siap Diambil', 'bg-success-subtle text-success border border-success-subtle', 'bi-bag-check'],
            $st === 'diantar'     => ['Sedang Dikirim Kurir', 'bg-warning-subtle text-warning-emphasis border border-warning-subtle', 'bi-truck'],
            $st === 'sampai'      => ['Pesanan Tiba & Pasang', 'bg-success-subtle text-success border border-success-subtle', 'bi-check-circle-fill'],
            $menungguVerif        => ['Menunggu Verifikasi', 'bg-warning-subtle text-warning-emphasis border border-warning-subtle', 'bi-hourglass-split'],
            $r['metode_pembayaran'] === 'cod' => ['Bayar di Toko', 'bg-info-subtle text-info-emphasis border border-info-subtle', 'bi-cash-coin'],
            default               => ['Menunggu Pembayaran', 'bg-warning-subtle text-warning-emphasis border border-warning-subtle', 'bi-credit-card'],
        };
        $cari = strtolower($r['nama_paket'] . ' ' . $kode);

        $antar       = $r['tipe_layanan'] === 'delivery';
        $dalamKirim  = $persiapan || in_array($st, ['diantar', 'sampai'], true);
        $sudahTiba   = $st === 'sampai';
        $jenisJam    = $r['jenis_jaminan'] ?: 'KTP / SIM';
        $diterima    = $jaminanDiterima($r);
        $lokasi      = $lokasiTeks($r);
        $namaPetugas = $r['nama_operator'] ?: 'Petugas ' . $r['nama_cabang'];
        $waPetugas   = $waLink(($persiapan ? null : $r['wa_operator']) ?: $r['wa_cabang'], 'Halo, saya ' . $namaPelanggan . ' (pesanan ' . $kode . '). ');
        $waPerpanjang = $waLink($r['wa_cabang'], 'Halo ' . $r['nama_cabang'] . ', saya ' . $namaPelanggan . ' ingin memperpanjang sewa pesanan '
            . $kode . ' (' . $r['nama_paket'] . '). Mohon info ketersediaan dan biayanya.');
        $layananRingkas = $antar ? 'Antar ke ' . ($r['kecamatan'] ?: 'Alamat Tujuan') : 'Ambil di ' . $r['nama_cabang'];
    ?>
    <div class="col order-card" id="pesanan-<?= e($kode) ?>" data-group="active" data-cari="<?= e($cari) ?>">
      <div class="card-custom p-3 p-md-4 h-100 d-flex flex-column justify-content-between">
        <div>
          <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 border-bottom pb-2 mb-3">
            <span class="text-muted small"><strong><?= e($kode) ?></strong> • Sewa <?= e($durasiLabel) ?></span>
            <span class="badge <?= $statusBadge[1] ?> rounded-pill"><i class="bi <?= $statusBadge[2] ?> me-1"></i> <?= e($statusBadge[0]) ?></span>
          </div>

          <div class="d-flex gap-3 align-items-center mb-3">
            <img src="<?= e($srcGambar($r)) ?>" alt="" class="rounded-3 border flex-shrink-0 shadow-sm obj-cover" width="90" height="70">
            <div>
              <h6 class="fw-bold mb-1 text-dark"><?= e($r['nama_paket']) ?></h6>
              <div class="d-flex flex-wrap gap-2 mt-2">
                <span class="badge bg-light text-dark border"><i class="bi <?= $layananIkon[$r['tipe_layanan']] ?? 'bi-shop' ?> text-primary me-1"></i> <?= e($layananLabel[$r['tipe_layanan']] ?? 'Ambil di Toko') ?></span>
                <span class="badge <?= $bayarKelas ?>"><?= $r['status_bayar'] === 'lunas' ? '<i class="bi bi-check-lg me-1"></i>' : '' ?><?= e($bayarLabel) ?><?= $r['metode_pembayaran'] ? ' (' . e($metodeLabel[$r['metode_pembayaran']] ?? $r['metode_pembayaran']) . ')' : '' ?></span>
              </div>
              <div class="fw-bold text-dark small mt-2">Total: <?= e($rp($r['total_biaya'])) ?></div>
            </div>
          </div>

          <?php if ($dalamKirim): ?>
            <div class="trk-box p-3 rounded-4 border mb-3 <?= $sudahTiba ? 'trk-ok' : '' ?>">
              <div class="d-flex flex-wrap justify-content-between align-items-center gap-1 mb-2">
                <span class="fw-bold small trk-judul"><i class="bi bi-truck me-1"></i> Status Pengantaran:</span>
                <span class="fw-bold trk-judul"><?= $sudahTiba ? 'Unit Telah Tiba' : ($persiapan ? 'Toko Menyiapkan Unit' : 'Sedang Menuju Lokasi') ?></span>
              </div>
              <div class="trk trk-4">
                <div class="trk-line"><span class="trk-fill" style="width: <?= $sudahTiba ? 100 : ($persiapan ? 33 : 67) ?>%"></span></div>
                <div class="trk-step done"><span class="trk-dot"><i class="bi bi-check-lg"></i></span><small>Dicek Toko</small></div>
                <div class="trk-step <?= $persiapan ? 'now' : 'done' ?>"><span class="trk-dot"><i class="bi <?= $persiapan ? 'bi-box-seam' : 'bi-check-lg' ?>"></i></span><small>Persiapan</small></div>
                <div class="trk-step <?= $sudahTiba ? 'done' : ($persiapan ? '' : 'now') ?>"><span class="trk-dot"><i class="bi bi-truck"></i></span><small>Otw Kurir</small></div>
                <div class="trk-step <?= $sudahTiba ? 'done' : '' ?>"><span class="trk-dot"><i class="bi <?= $sudahTiba ? 'bi-check-lg' : 'bi-house-door' ?>"></i></span><small>Tiba & Pasang</small></div>
              </div>
              <div class="small text-muted mt-3"><i class="bi bi-geo-alt-fill text-danger me-1"></i> <?= e($lokasi) ?></div>
            </div>
          <?php elseif ($sedangBerjalan): ?>
            <div class="bg-primary-subtle bg-opacity-25 p-3 rounded-4 border border-primary-subtle mb-3">
              <div class="d-flex flex-wrap justify-content-between align-items-center gap-1 mb-2">
                <span class="fw-bold text-dark small"><i class="bi bi-clock text-primary me-1"></i> <?= $telat ? 'Terlambat:' : 'Sisa Waktu Bermain:' ?></span>
                <span class="fw-bold fs-6 <?= $telat ? 'text-danger' : 'text-primary' ?> live-countdown" data-start="<?= $mulaiTs ?>" data-end="<?= $selesaiTs ?>">--:--:--</span>
              </div>
              <div class="progress mb-2 bg-light border border-light progress-waktu">
                <div class="progress-bar progress-animated-striped progress-bar-waktu <?= $telat ? 'bg-danger' : 'bg-primary' ?> live-progress" role="progressbar" style="width: 0%;"></div>
              </div>
              <div class="d-flex flex-wrap justify-content-between gap-1 text-muted mt-1 fz-65">
                <span>Mulai: <?= e($tgl($r['waktu_mulai'])) ?></span>
                <span>Berakhir: <?= e($tgl($r['waktu_kembali_rencana'])) ?></span>
              </div>
              <?php if ($telat): ?>
                <div class="small text-danger fw-semibold mt-2">Segera kembalikan unit. Toleransi <?= (int)(DENDA_TOLERANSI_PENGEMBALIAN_MENIT / 60) ?> jam, lalu denda <?= e($rp(DENDA_TARIF_PER_JAM)) ?> per jam atau bagiannya.</div>
              <?php endif; ?>
            </div>
          <?php elseif ($st === 'siap'): ?>
            <div class="bg-success-subtle bg-opacity-25 p-3 rounded-4 border border-success-subtle mb-3 small">
              <div class="fw-bold text-dark mb-1"><i class="bi bi-check-circle text-success me-1"></i> Pembayaran terverifikasi</div>
              Datang ke <strong><?= e($r['nama_cabang']) ?></strong> pada <strong><?= e($tgl($r['waktu_mulai'])) ?></strong>.
              Bawa jaminan asli (KTP / SIM) dan tunjukkan kode pengambilan ke operator.
            </div>
          <?php else: ?>
            <div class="bg-warning-subtle bg-opacity-25 p-3 rounded-4 border border-warning-subtle mb-3 small">
              <?php if ($menungguVerif): ?>
                <div class="fw-bold text-dark mb-1"><i class="bi bi-hourglass-split text-warning me-1"></i> Bukti sedang diperiksa operator</div>
                Setelah disetujui, status berubah menjadi "<?= $antar ? 'Persiapan Pengantaran' : 'Siap Diambil' ?>". Unit tetap ditahan untuk Anda.
              <?php elseif ($r['metode_pembayaran'] === 'cod'): ?>
                <div class="fw-bold text-dark mb-1"><i class="bi bi-cash-coin text-info me-1"></i> Bayar tunai di toko</div>
                Datang pada jadwal mulai dan bayar <strong><?= e($rp($r['total_biaya'])) ?></strong>. Pesanan dibatalkan otomatis bila Anda belum datang sampai <?= e($tgl($r['batas_bayar'])) ?>.
              <?php else: ?>
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-1 mb-1">
                  <span class="fw-bold text-dark"><i class="bi bi-credit-card text-warning me-1"></i> Selesaikan pembayaran</span>
                  <?php if ($r['sisa_bayar'] !== null): ?>
                    <span class="fw-bold text-danger bayar-countdown" data-sisa="<?= (int) $r['sisa_bayar'] ?>">--:--</span>
                  <?php endif; ?>
                </div>
                <?php if ($r['status_bayar'] === 'ditolak'): ?>
                  <span class="text-danger fw-semibold">Bukti ditolak: <?= e($r['catatan_verifikasi'] ?: 'kirim ulang bukti yang jelas dan sesuai nominal.') ?></span>
                <?php else: ?>
                  Bayar sebelum waktu habis, atau unit dilepas kembali dan pesanan dibatalkan otomatis.
                <?php endif; ?>
              <?php endif; ?>
            </div>
          <?php endif; ?>

          <div class="row g-2 mb-3 text-muted fz-75">
            <?php if ($dalamKirim): ?>
              <div class="col-12 col-sm-6">
                <div class="bg-light p-2 rounded-3 border h-100 d-flex align-items-center gap-2">
                  <span class="trk-ava"><i class="bi bi-person-fill"></i></span>
                  <div style="min-width:0">
                    <strong class="text-dark d-block text-truncate"><?= e($persiapan ? $r['nama_cabang'] : $namaPetugas) ?></strong>
                    <span class="fz-70"><?= $persiapan ? 'Menyiapkan pengantaran, kurir belum berangkat' : 'Petugas Pengantar ' . e($r['nama_cabang']) ?></span>
                  </div>
                </div>
              </div>
              <div class="col-12 col-sm-6">
                <div class="bg-light p-2 rounded-3 border h-100">
                  <strong class="text-dark d-block mb-1">Persiapan Jaminan</strong>
                  <?php if ($diterima): ?>
                    <span class="text-success fw-medium"><?= e($jenisJam) ?> sudah diterima kurir</span>
                  <?php else: ?>
                    <span class="text-danger fw-medium"><?= $sudahTiba ? 'Serahkan ' : 'Siapkan ' ?><?= e($jenisJam) ?> asli</span>
                  <?php endif; ?>
                </div>
              </div>
            <?php else: ?>
              <div class="col-12 col-sm-6">
                <div class="bg-light p-2 rounded-3 border h-100">
                  <strong class="text-dark d-block mb-1"><i class="bi bi-geo-alt text-danger me-1"></i> <?= $antar ? 'Alamat Pengiriman' : 'Lokasi Pengambilan' ?></strong>
                  <?= e($lokasi) ?>
                </div>
              </div>
              <div class="col-12 col-sm-6">
                <div class="bg-light p-2 rounded-3 border h-100">
                  <strong class="text-dark d-block mb-1"><i class="bi bi-card-heading text-primary me-1"></i> Jaminan Identitas</strong>
                  <?php if ($diterima): ?>
                    <?= e($jenisJam) ?> Fisli Asli <span class="text-success fw-medium">(<?= $antar ? 'Diverifikasi Kurir' : 'Diterima Petugas' ?>)</span>
                  <?php elseif ($r['jenis_jaminan']): ?>
                    <?= e($r['jenis_jaminan']) ?> <span class="text-danger fw-medium"><?= $antar ? '· serahkan asli ke kurir' : '· bawa asli saat mengambil' ?></span>
                  <?php else: ?>
                    <span class="text-danger fw-medium">Siapkan KTP / SIM asli</span>
                  <?php endif; ?>
                </div>
              </div>
            <?php endif; ?>
          </div>
        </div>

        <div class="d-flex flex-wrap align-items-center gap-2 pt-2">
          <?php if ($st === 'menunggu' && !$r['status_bayar'] || $st === 'menunggu' && in_array($r['status_bayar'], ['belum_bayar', 'ditolak', 'menunggu_verifikasi'], true)): ?>
            <?php if ($menungguVerif): ?>
              <button type="button" class="btn btn-primary btn-sm fw-semibold rounded-pill py-2 px-3 flex-grow-1 btn-status-bayar"
                data-bs-toggle="modal" data-bs-target="#modalStatusBayar"
                data-kode="<?= e($kode) ?>"
                data-paket="<?= e($r['nama_paket']) ?>"
                data-durasi="<?= e($durasiLabel) ?>"
                data-mulai="<?= e($tgl($r['waktu_mulai'])) ?>"
                data-kembali="<?= e($tgl($r['waktu_kembali_rencana'])) ?>"
                data-total="<?= e($rp($r['total_biaya'])) ?>"
                data-metode="<?= e($metodeLabel[$r['metode_pembayaran']] ?? ($r['metode_pembayaran'] ?: '-')) ?>"
                data-waktu-bayar="<?= e($tgl($r['waktu_bayar'])) ?>"
                data-layanan="<?= e($layananRingkas) ?>"
                data-url-bayar="pembayaran.php?kode=<?= e($tokenKode) ?>">
                Lihat Status Pembayaran
              </button>
            <?php elseif ($isCodMenunggu): ?>
              <button type="button" class="btn btn-primary btn-sm fw-semibold rounded-pill py-2 px-3 flex-grow-1 btn-cod-info"
                data-bs-toggle="modal" data-bs-target="#modalCodPesanan"
                data-kode="<?= e($kode) ?>"
                data-paket="<?= e($r['nama_paket']) ?>"
                data-durasi="<?= e($durasiLabel) ?>"
                data-mulai="<?= e($tgl($r['waktu_mulai'])) ?>"
                data-kembali="<?= e($tgl($r['waktu_kembali_rencana'])) ?>"
                data-cabang="<?= e($r['nama_cabang']) ?>"
                data-alamat="<?= e($r['alamat']) ?>"
                data-batas="<?= e($tgl($r['batas_bayar'])) ?>"
                data-total="<?= e($rp($r['total_biaya'])) ?>"
                data-url-ubah="pembayaran.php?kode=<?= e($tokenKode) ?>&ubah=1">
                Status Bayar di Toko
              </button>
            <?php else: ?>
              <a href="pembayaran.php?kode=<?= e($tokenKode) ?>" class="btn btn-primary btn-sm fw-semibold rounded-pill py-2 px-3 flex-grow-1">
                <?= $r['status_bayar'] === 'ditolak' ? 'Kirim Ulang Bukti' : 'Bayar Sekarang' ?>
              </a>
            <?php endif; ?>
          <?php endif; ?>
          <?php if ($st === 'siap' && !$persiapan): ?>
            <button type="button" class="btn btn-primary btn-sm fw-semibold rounded-pill py-2 px-3 flex-grow-1 btn-kode"
              data-kode="<?= e($kode) ?>" data-paket="<?= e($r['nama_paket']) ?>" data-bs-toggle="modal" data-bs-target="#modalKode">
              <i class="bi bi-qr-code me-1"></i> Kode Pengambilan
            </button>
          <?php endif; ?>

          <?php if ($dalamKirim): ?>
            <?php if (!$persiapan): ?>
            <button type="button" class="btn btn-outline-custom btn-sm fw-semibold rounded-pill py-2 px-3 flex-grow-1 btn-terima"
              data-bs-toggle="modal" data-bs-target="#modalTerima"
              data-kode="<?= e($kode) ?>" data-paket="<?= e($r['nama_paket']) ?>" data-unit="<?= e(implode(', ', $units) ?: $r['nama_paket']) ?>"
              data-pelanggan="<?= e($namaPelanggan) ?>" data-alamat="<?= e($lokasi) ?>" data-petugas="<?= e($namaPetugas) ?>"
              data-wa="<?= e($waPetugas) ?>" data-jenis="<?= e($jenisJam) ?>">
              <i class="bi bi-qr-code me-1"></i> QR Terima
            </button>
            <?php endif; ?>
            <button type="button" class="btn btn-primary btn-sm fw-semibold rounded-pill py-2 px-3 flex-grow-1" data-bs-toggle="modal" data-bs-target="#lacak-<?= (int) $idx ?>">
              <i class="bi bi-geo-alt-fill me-1"></i> Lacak Pengantaran
            </button>
          <?php elseif ($st === 'aktif'): ?>
            <button type="button" class="btn btn-danger btn-sm fw-semibold rounded-pill py-2 px-3 flex-grow-1 btn-kembali"
              data-bs-toggle="modal" data-bs-target="#modalKembali"
              data-kode="<?= e($kode) ?>" data-unit="<?= e(implode(', ', $units) ?: $r['nama_paket']) ?>"
              data-penjemput="<?= e($antar ? $namaPetugas : $r['nama_cabang']) ?>" data-penjemput-peran="<?= e($antar ? 'Petugas penjemput' : 'Kasir cabang') ?>"
              data-pelanggan="<?= e($namaPelanggan) ?>" data-jenis="<?= e($jenisJam) ?>" data-diterima="<?= $diterima ? '1' : '0' ?>">
              Stop & Kembalikan
            </button>
            <?php if ($waPerpanjang !== ''): ?>
              <a href="<?= e($waPerpanjang) ?>" target="_blank" rel="noopener" class="btn btn-primary btn-sm fw-semibold rounded-pill py-2 px-3 flex-grow-1">Perpanjang Sewa</a>
            <?php else: ?>
              <button type="button" class="btn btn-primary btn-sm fw-semibold rounded-pill py-2 px-3 flex-grow-1" disabled title="Nomor WhatsApp cabang belum diatur">Perpanjang Sewa</button>
            <?php endif; ?>
          <?php endif; ?>

          <button type="button" class="btn btn-outline-custom btn-sm rounded-pill py-2 px-3 btn-detail" data-bs-toggle="modal" data-bs-target="#modalDetailPesanan"
            data-kode="<?= e($kode) ?>" data-paket="<?= e($r['nama_paket']) ?>" data-layanan="<?= e($layananLabel[$r['tipe_layanan']] ?? '') ?>"
            data-cabang="<?= e($lokasi) ?>" data-durasi="<?= e($durasiLabel) ?>"
            data-mulai="<?= e($tgl($r['waktu_mulai'])) ?>" data-kembali="<?= e($tgl($r['waktu_kembali_rencana'])) ?>"
            data-total="<?= e($rp($r['total_biaya'])) ?>" data-bayar="<?= e($bayarLabel . ($r['metode_pembayaran'] ? ' (' . ($metodeLabel[$r['metode_pembayaran']] ?? $r['metode_pembayaran']) . ')' : '')) ?>"
            data-jaminan="<?= e(($r['jenis_jaminan'] ?: '-') . ($diterima ? ' (sudah diterima operator)' : '')) ?>" data-unit="<?= e(implode(', ', $units) ?: '-') ?>"
            data-bukti="<?= $r['file_bukti'] ? e('../modules/sewa/lihat_bukti.php?kode=' . rawurlencode($tokenKode)) : '' ?>"
            data-alasan="" data-denda="">
            <i class="bi bi-eye me-1"></i> Detail
          </button>
          <?php if ($bisaBatal): ?>
            <form method="post" action="Pesanan.php" class="d-inline" onsubmit="return confirm('Batalkan pesanan ini? Unit akan dilepas kembali.')">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="batal">
              <input type="hidden" name="kode" value="<?= e($tokenKode) ?>">
              <button type="submit" class="btn btn-outline-danger btn-sm rounded-pill py-2 px-3">Batalkan</button>
            </form>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <?php if ($dalamKirim):
        $tl = [];
        if ($sudahTiba) {
            $tl[] = ['Unit Tiba di Lokasi', $tgl($r['updated_at']), 'Kurir sudah di alamat tujuan. Serahkan jaminan asli dan periksa unit bersama kurir.', true];
            $tl[] = ['Kurir Berangkat', '', 'Kurir berangkat dari toko menuju alamat tujuan.', false];
        } elseif (!$persiapan) {
            $tl[] = ['Kurir Berangkat, Unit Dalam Perjalanan', $tgl($r['updated_at']), 'Kurir sedang menuju alamat tujuan (' . $lokasi . ').', true];
        }
        $tl[] = ['Toko Menyiapkan Pengantaran', $persiapan && $r['waktu_verifikasi'] ? $tgl($r['waktu_verifikasi']) : '', 'Petugas memeriksa dan mengemas ' . $r['nama_paket'] . '. Kurir berangkat setelah semuanya siap.', $persiapan];
        $tl[] = ['Pembayaran Terverifikasi', $r['waktu_verifikasi'] ? $tgl($r['waktu_verifikasi']) : '', 'Petugas memeriksa pembayaran Anda dan unit dialokasikan.', false];
        if ($r['waktu_bayar']) {
            $tl[] = ['Pembayaran Dikirim', $tgl($r['waktu_bayar']), 'Menunggu pemeriksaan petugas.', false];
        }
        $tl[] = ['Pesanan Dibuat', $tgl($r['created_at']), 'Unit ditahan untuk Anda.', false];
        ob_start(); ?>
<div class="modal fade" id="lacak-<?= (int) $idx ?>" tabindex="-1" aria-labelledby="lacakJudul-<?= (int) $idx ?>" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content border-0 rounded-4 shadow-lg">
      <div class="modal-header border-bottom-0 pb-0">
        <h5 class="modal-title fw-bold fs-6" id="lacakJudul-<?= (int) $idx ?>"><i class="bi bi-truck text-primary me-2"></i> Lacak Status Pengantaran</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
      </div>
      <div class="modal-body">
        <div class="d-flex align-items-center gap-3 p-3 rounded-3 border bg-light mb-3">
          <span class="trk-ava trk-ava-lg"><i class="bi bi-person-fill"></i></span>
          <div class="flex-grow-1" style="min-width:0">
            <div class="fw-bold text-dark text-truncate"><?= e($persiapan ? $r['nama_cabang'] : $namaPetugas) ?></div>
            <div class="text-muted small"><?= $persiapan ? 'Toko menyiapkan pengantaran' : 'Petugas Pengantar ' . e($r['nama_cabang']) ?></div>
            <span class="badge bg-primary-subtle text-primary mt-1"><?= e($kode) ?></span>
          </div>
          <?php if ($waPetugas !== ''): ?>
            <a href="<?= e($waPetugas) ?>" target="_blank" rel="noopener" class="btn btn-success rounded-circle d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width:42px;height:42px" aria-label="Hubungi petugas via WhatsApp"><i class="bi bi-whatsapp fs-5"></i></a>
          <?php endif; ?>
        </div>
        <h6 class="fw-bold small mb-3">Rincian Perjalanan Pengiriman</h6>
        <ul class="trk-tl list-unstyled small mb-0">
          <?php foreach ($tl as [$judul, $waktuTl, $ket, $sekarangTl]): ?>
            <li class="<?= $sekarangTl ? 'now' : '' ?>">
              <div class="fw-bold <?= $sekarangTl ? 'text-success' : 'text-dark' ?>"><?= $judul ?></div>
              <div class="text-muted fz-75"><?= $waktuTl !== '' ? e($waktuTl) . ' • ' : '' ?><?= e($ket) ?></div>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>
      <div class="modal-footer border-top-0 pt-0">
        <button type="button" class="btn btn-secondary rounded-pill w-100" data-bs-dismiss="modal">Tutup Lacak</button>
      </div>
    </div>
  </div>
</div>
    <?php $modalLacak .= ob_get_clean(); endif; ?>
    <?php endforeach; ?>
  </div>
</div>
<?= $modalLacak ?>
<?php endif; ?>

<?php if ($riwayat): ?>
<div class="mb-4" id="sectionRiwayat">
  <div class="card-custom p-3 p-md-4 mb-3 mb-md-0 rounded-md-bottom-0">
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3 border-bottom pb-3">
      <div>
        <h6 class="fw-bold mb-1 text-dark"><i class="bi bi-clock-history me-2 text-primary"></i> Riwayat Peminjaman</h6>
        <span class="text-muted fz-75">Transaksi yang sudah selesai atau dibatalkan</span>
      </div>
      <div class="riwayat-aksi d-flex flex-wrap align-items-center gap-2">
        <button type="button" id="btnUnduhRiwayat" class="btn btn-outline-primary btn-sm rounded-pill px-3 fz-75 order-2 order-md-1">
          <i class="bi bi-download me-1"></i> Unduh Semua
        </button>
        <div class="input-group input-group-sm riwayat-cari order-1 order-md-2">
          <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
          <input type="search" class="form-control" id="cariPesanan" placeholder="Cari unit atau no. pesanan" aria-label="Cari riwayat" autocomplete="off">
        </div>
      </div>
    </div>

    <div class="riwayat-filter mb-md-3">
      <span class="text-muted fz-75 fw-semibold"><i class="bi bi-calendar-range me-1"></i> Tanggal pesanan</span>
      <input type="date" class="form-control form-control-sm" id="tglDariPesanan" aria-label="Dari tanggal">
      <span class="text-muted fz-75">s/d</span>
      <input type="date" class="form-control form-control-sm" id="tglSampaiPesanan" aria-label="Sampai tanggal">
      <button type="button" id="btnResetPesanan" class="btn btn-light btn-sm border rounded-pill px-3 fz-75">Reset</button>
    </div>

    <div class="table-responsive d-none d-md-block">
      <table class="table table-hover align-middle mb-0 table-riwayat fz-82" id="tabelRiwayatPesanan">
        <thead class="table-light text-muted">
          <tr>
            <th class="ps-3 border-0 rounded-start">Unit & No. Pesanan</th>
            <th class="border-0">Durasi & Tanggal</th>
            <th class="border-0">Total Biaya</th>
            <th class="border-0">Jaminan & Denda</th>
            <th class="border-0">Status</th>
            <th class="text-center pe-3 border-0 rounded-end">Tindakan</th>
          </tr>
        </thead>
        <tbody class="border-top-0">
          <?php foreach ($riwayat as $r):
              $kode   = $r['id_sewa'];
              $tokenKode = encrypt_id($kode);
              $units  = $unitPer[$kode] ?? [];
              $selesaiOk = $r['status_sewa'] === 'selesai';
              $tanggalIso = ($waktu($r['created_at']) ?? new DateTimeImmutable())->format('Y-m-d');
              $durasiLabel = (int) $r['durasi'] . ($r['tipe_sewa'] === 'harian' ? ' Hari' : ' Jam');
              [$bayarLabel] = $bayarBadge($r['status_bayar'], $r['metode_pembayaran']);
              $dendaTeks = $r['total_denda'] !== null
                  ? 'Denda ' . $rp($r['total_denda']) . ' (' . ($r['status_denda'] === 'lunas' ? 'lunas' : 'belum dibayar') . ')'
                  : '';
              $alasan = !$selesaiOk ? (string) ($r['alasan_penolakan'] ?: 'Pesanan tidak dilanjutkan.') : '';
          ?>
          <tr id="pesanan-<?= e($r['id_sewa']) ?>" data-group="<?= $selesaiOk ? 'done' : 'cancel' ?>" data-tanggal="<?= e($tanggalIso) ?>"
              data-cari="<?= e(strtolower($r['nama_paket'] . ' ' . $kode)) ?>">
            <td class="ps-3 pt-3 pb-3">
              <div class="d-flex align-items-center gap-3">
                <img src="<?= e($srcGambar($r)) ?>" alt="" class="rounded border flex-shrink-0 obj-cover" width="45" height="35">
                <div>
                  <strong class="text-dark d-block"><?= e($r['nama_paket']) ?></strong>
                  <span class="text-muted fz-70"><?= e($kode) ?></span>
                </div>
              </div>
            </td>
            <td class="pt-3 pb-3">
              <strong class="text-dark d-block"><?= e($durasiLabel) ?><?= $r['jenis_tarif'] === 'weekend' ? ' (Weekend)' : '' ?></strong>
              <span class="text-muted fz-70"><?= e($tglPendek($r['waktu_mulai'])) ?></span>
            </td>
            <td class="pt-3 pb-3">
              <strong class="text-dark"><?= e($rp($r['total_biaya'])) ?></strong>
              <span class="text-muted d-block fz-70"><?= e($bayarLabel) ?><?= $r['metode_pembayaran'] ? ' · ' . e($metodeLabel[$r['metode_pembayaran']] ?? $r['metode_pembayaran']) : '' ?></span>
            </td>
            <td class="pt-3 pb-3">
              <?php if ($selesaiOk): ?>
                <span class="badge bg-primary-subtle text-primary border border-primary-subtle rounded-pill"><?= e($r['jenis_jaminan'] ?: 'Tanpa jaminan') ?><?= $r['kondisi_kembali'] ? ' · ' . e($kondisiLabel[$r['kondisi_kembali']] ?? $r['kondisi_kembali']) : '' ?></span>
                <?php if ($dendaTeks !== ''): ?><span class="text-danger d-block fz-70 mt-1"><?= e($dendaTeks) ?></span><?php endif; ?>
              <?php else: ?>
                <span class="text-muted fz-70"><?= e($alasan) ?></span>
              <?php endif; ?>
            </td>
            <td class="pt-3 pb-3">
              <?php if ($selesaiOk): ?>
                <span class="badge bg-secondary-subtle text-secondary border rounded-pill">Selesai</span>
              <?php else: ?>
                <span class="badge bg-danger-subtle text-danger border border-danger-subtle rounded-pill">Dibatalkan</span>
              <?php endif; ?>
            </td>
            <td class="text-center pe-3 pt-3 pb-3 text-nowrap">
              <button type="button" class="btn btn-outline-custom btn-sm px-3 py-1 rounded-pill fz-75 btn-detail" data-bs-toggle="modal" data-bs-target="#modalDetailPesanan"
                data-kode="<?= e($kode) ?>" data-paket="<?= e($r['nama_paket']) ?>" data-layanan="<?= e($layananLabel[$r['tipe_layanan']] ?? '') ?>"
                data-cabang="<?= e($lokasiTeks($r)) ?>" data-durasi="<?= e($durasiLabel) ?>"
                data-mulai="<?= e($tgl($r['waktu_mulai'])) ?>" data-kembali="<?= e($tgl($selesaiOk ? ($r['waktu_kembali_aktual'] ?? $r['waktu_kembali_rencana']) : $r['waktu_kembali_rencana'])) ?>"
                data-total="<?= e($rp($r['total_biaya'])) ?>" data-bayar="<?= e($bayarLabel . ($r['metode_pembayaran'] ? ' (' . ($metodeLabel[$r['metode_pembayaran']] ?? $r['metode_pembayaran']) . ')' : '')) ?>"
                data-jaminan="<?= e($r['jenis_jaminan'] ?: '-') ?>" data-unit="<?= e(implode(', ', $units) ?: '-') ?>"
                data-bukti="<?= $r['file_bukti'] ? e('../modules/sewa/lihat_bukti.php?kode=' . rawurlencode($tokenKode)) : '' ?>"
                data-alasan="<?= e($alasan) ?>" data-denda="<?= e($dendaTeks) ?>">
                <i class="bi bi-eye me-1"></i> Detail
              </button>
              <a href="form_sewa.php?id_paket=<?= e(encrypt_id($r['id_paket'])) ?>" class="btn btn-primary btn-sm px-3 py-1 rounded-pill fz-75">
                <i class="bi bi-arrow-repeat me-1"></i> Sewa Lagi
              </a>
            </td>
          </tr>
          <?php endforeach; ?>
          <tr id="barisKosongRiwayat" class="d-none">
            <td colspan="6" class="text-center text-muted py-4">Tidak ada riwayat yang cocok dengan pencarian atau filter tanggal.</td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>

  <div class="d-md-none">
    <div class="row row-cols-1 g-3" id="listRiwayatMobile">
      <?php foreach ($riwayat as $r):
          $kode   = $r['id_sewa'];
          $tokenKode = encrypt_id($kode);
          $units  = $unitPer[$kode] ?? [];
          $selesaiOk = $r['status_sewa'] === 'selesai';
          $tanggalIso = ($waktu($r['created_at']) ?? new DateTimeImmutable())->format('Y-m-d');
          $durasiLabel = (int) $r['durasi'] . ($r['tipe_sewa'] === 'harian' ? ' Hari' : ' Jam');
          [$bayarLabel] = $bayarBadge($r['status_bayar'], $r['metode_pembayaran']);
          $dendaTeks = $r['total_denda'] !== null
              ? 'Denda ' . $rp($r['total_denda']) . ' (' . ($r['status_denda'] === 'lunas' ? 'lunas' : 'belum dibayar') . ')'
              : '';
          $alasan = !$selesaiOk ? (string) ($r['alasan_penolakan'] ?: 'Pesanan tidak dilanjutkan.') : '';
      ?>
      <div class="col order-card riwayat-mobile-item" id="pesanan-mobile-<?= e($r['id_sewa']) ?>" data-group="<?= $selesaiOk ? 'done' : 'cancel' ?>" data-tanggal="<?= e($tanggalIso) ?>"
           data-cari="<?= e(strtolower($r['nama_paket'] . ' ' . $kode)) ?>">
        <div class="card-custom p-3 h-100 d-flex flex-column justify-content-between">
          <div>
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 border-bottom pb-2 mb-3">
              <span class="text-muted small"><strong><?= e($kode) ?></strong> • Sewa <?= e($durasiLabel) ?><?= $r['jenis_tarif'] === 'weekend' ? ' (Weekend)' : '' ?></span>
              <?php if ($selesaiOk): ?>
                <span class="badge bg-secondary-subtle text-secondary border rounded-pill"><i class="bi bi-check-circle me-1"></i> Selesai</span>
              <?php else: ?>
                <span class="badge bg-danger-subtle text-danger border border-danger-subtle rounded-pill"><i class="bi bi-x-circle me-1"></i> Dibatalkan</span>
              <?php endif; ?>
            </div>

            <div class="d-flex gap-3 align-items-center mb-3">
              <img src="<?= e($srcGambar($r)) ?>" alt="" class="rounded-3 border flex-shrink-0 shadow-sm obj-cover" width="80" height="62">
              <div class="min-w-0">
                <h6 class="fw-bold mb-1 text-dark"><?= e($r['nama_paket']) ?></h6>
                <div class="d-flex flex-wrap gap-2 mt-1">
                  <span class="badge bg-light text-dark border"><i class="bi <?= $layananIkon[$r['tipe_layanan']] ?? 'bi-shop' ?> text-primary me-1"></i> <?= e($layananLabel[$r['tipe_layanan']] ?? 'Ambil di Toko') ?></span>
                  <span class="badge bg-light text-secondary border"><?= e($bayarLabel) ?><?= $r['metode_pembayaran'] ? ' · ' . e($metodeLabel[$r['metode_pembayaran']] ?? $r['metode_pembayaran']) : '' ?></span>
                </div>
                <div class="fw-bold text-dark small mt-2">Total: <?= e($rp($r['total_biaya'])) ?></div>
              </div>
            </div>

            <div class="row g-2 mb-3 text-muted fz-75">
              <div class="col-6">
                <div class="bg-light p-2 rounded-3 border h-100">
                  <strong class="text-dark d-block mb-1"><i class="bi bi-calendar-event text-primary me-1"></i> Tanggal Sewa</strong>
                  <span><?= e($tglPendek($r['waktu_mulai'])) ?></span>
                </div>
              </div>
              <div class="col-6">
                <div class="bg-light p-2 rounded-3 border h-100">
                  <?php if ($selesaiOk): ?>
                    <strong class="text-dark d-block mb-1"><i class="bi bi-card-heading text-primary me-1"></i> Jaminan & Kondisi</strong>
                    <span><?= e($r['jenis_jaminan'] ?: 'Tanpa jaminan') ?><?= $r['kondisi_kembali'] ? ' · ' . e($kondisiLabel[$r['kondisi_kembali']] ?? $r['kondisi_kembali']) : '' ?></span>
                    <?php if ($dendaTeks !== ''): ?>
                      <span class="text-danger fw-medium d-block mt-1"><?= e($dendaTeks) ?></span>
                    <?php endif; ?>
                  <?php else: ?>
                    <strong class="text-dark d-block mb-1"><i class="bi bi-info-circle text-danger me-1"></i> Keterangan</strong>
                    <span><?= e($alasan) ?></span>
                  <?php endif; ?>
                </div>
              </div>
            </div>
          </div>

          <div class="d-flex align-items-center gap-2 pt-2">
            <button type="button" class="btn btn-outline-custom btn-sm rounded-pill py-2 px-3 flex-grow-1 btn-detail" data-bs-toggle="modal" data-bs-target="#modalDetailPesanan"
              data-kode="<?= e($kode) ?>" data-paket="<?= e($r['nama_paket']) ?>" data-layanan="<?= e($layananLabel[$r['tipe_layanan']] ?? '') ?>"
              data-cabang="<?= e($lokasiTeks($r)) ?>" data-durasi="<?= e($durasiLabel) ?>"
              data-mulai="<?= e($tgl($r['waktu_mulai'])) ?>" data-kembali="<?= e($tgl($selesaiOk ? ($r['waktu_kembali_aktual'] ?? $r['waktu_kembali_rencana']) : $r['waktu_kembali_rencana'])) ?>"
              data-total="<?= e($rp($r['total_biaya'])) ?>" data-bayar="<?= e($bayarLabel . ($r['metode_pembayaran'] ? ' (' . ($metodeLabel[$r['metode_pembayaran']] ?? $r['metode_pembayaran']) . ')' : '')) ?>"
              data-jaminan="<?= e($r['jenis_jaminan'] ?: '-') ?>" data-unit="<?= e(implode(', ', $units) ?: '-') ?>"
              data-bukti="<?= $r['file_bukti'] ? e('../modules/sewa/lihat_bukti.php?kode=' . rawurlencode($tokenKode)) : '' ?>"
              data-alasan="<?= e($alasan) ?>" data-denda="<?= e($dendaTeks) ?>">
              <i class="bi bi-eye me-1"></i> Detail
            </button>
            <a href="form_sewa.php?id_paket=<?= e(encrypt_id($r['id_paket'])) ?>" class="btn btn-primary btn-sm fw-semibold rounded-pill py-2 px-3 flex-grow-1">
              <i class="bi bi-arrow-repeat me-1"></i> Sewa Lagi
            </a>
          </div>
        </div>
      </div>
      <?php endforeach; ?>
    </div>

    <div id="kosongRiwayatMobile" class="card-custom p-4 text-center text-muted mt-3 d-none">
      Tidak ada riwayat yang cocok dengan pencarian atau filter tanggal.
    </div>
  </div>
</div>
<?php endif; ?>

<div class="modal fade" id="modalCodPesanan" tabindex="-1" aria-labelledby="codJudul" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
    <div class="modal-content border-0 rounded-4 shadow-lg">
      <div class="modal-header border-bottom-0 pb-0">
        <h5 class="modal-title fw-bold" id="codJudul"><i class="bi bi-cash-coin text-info me-2"></i>Bayar di Toko</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
      </div>
      <div class="modal-body p-4">
        <div class="text-center mb-4">
          <i class="bi bi-cash-coin text-info fs-1"></i>
          <h4 class="fw-bold mt-2 mb-1">Bayar di Toko</h4>
          <p class="text-muted mb-0">Pesanan Anda tercatat untuk pembayaran tunai di toko saat pengambilan unit.</p>
        </div>

        <div class="text-center p-3 rounded-4 bg-light mb-4">
          <small class="text-muted d-block">Kode Pesanan</small>
          <span class="fw-bold fs-4 text-dark" id="codKode"></span>
          <svg id="codBarcode" class="d-block mx-auto mt-2 mw-100"></svg>
          <small class="text-muted">Tunjukkan kode ini ke operator saat unit diserahkan.</small>
        </div>

        <div class="row g-2 small mb-3">
          <div class="col-6 text-muted">Paket</div>
          <div class="col-6 text-end fw-semibold" id="codPaket"></div>
          <div class="col-6 text-muted">Durasi</div>
          <div class="col-6 text-end fw-semibold" id="codDurasi"></div>
          <div class="col-6 text-muted">Mulai</div>
          <div class="col-6 text-end fw-semibold" id="codMulai"></div>
          <div class="col-6 text-muted">Kembali</div>
          <div class="col-6 text-end fw-semibold" id="codKembali"></div>
          <div class="col-6 text-muted">Lokasi Toko</div>
          <div class="col-6 text-end fw-semibold" id="codCabang"></div>
          <div class="col-6 text-muted">Batas Kedatangan</div>
          <div class="col-6 text-end fw-semibold text-danger" id="codBatas"></div>
          <div class="col-6 text-muted">Total</div>
          <div class="col-6 text-end fw-bold text-primary" id="codTotal"></div>
        </div>

        <p class="small text-muted mb-0" id="codPetunjuk"></p>
      </div>
      <div class="modal-footer border-top-0 pt-0 gap-2">
        <a href="#" id="codLinkUbah" class="btn btn-outline-primary rounded-pill px-4">Ubah Metode Bayar</a>
        <button type="button" class="btn btn-primary rounded-pill px-4" data-bs-dismiss="modal">Mengerti</button>
      </div>
    </div>
  </div>
</div>

<div class="modal fade" id="modalStatusBayar" tabindex="-1" aria-labelledby="sbJudul" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
    <div class="modal-content border-0 rounded-4 shadow-lg">
      <div class="modal-header border-bottom-0 pb-0">
        <h5 class="modal-title fw-bold" id="sbJudul"><i class="bi bi-hourglass-split text-warning me-2"></i>Status Pembayaran</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
      </div>
      <div class="modal-body p-4">
        <div class="text-center mb-4">
          <i class="bi bi-hourglass-split text-warning fs-1"></i>
          <h4 class="fw-bold mt-2 mb-1">Menunggu Verifikasi</h4>
          <p class="text-muted mb-0">Bukti pembayaran Anda sudah terkirim dan sedang diperiksa operator.</p>
        </div>

        <div class="text-center p-3 rounded-4 bg-light mb-4">
          <small class="text-muted d-block">Kode Pesanan</small>
          <span class="fw-bold fs-4 text-dark" id="sbKode"></span>
          <svg id="sbBarcode" class="d-block mx-auto mt-2 mw-100"></svg>
          <small class="text-muted">Tunjukkan kode ini ke operator saat unit diserahkan.</small>
        </div>

        <div class="row g-2 small mb-3">
          <div class="col-6 text-muted">Paket</div>
          <div class="col-6 text-end fw-semibold" id="sbPaket"></div>
          <div class="col-6 text-muted">Durasi</div>
          <div class="col-6 text-end fw-semibold" id="sbDurasi"></div>
          <div class="col-6 text-muted">Mulai</div>
          <div class="col-6 text-end fw-semibold" id="sbMulai"></div>
          <div class="col-6 text-muted">Kembali</div>
          <div class="col-6 text-end fw-semibold" id="sbKembali"></div>
          <div class="col-6 text-muted">Metode / Waktu Kirim</div>
          <div class="col-6 text-end fw-semibold" id="sbMetodeWaktu"></div>
          <div class="col-6 text-muted">Penerimaan</div>
          <div class="col-6 text-end fw-semibold" id="sbLayanan"></div>
          <div class="col-6 text-muted">Total</div>
          <div class="col-6 text-end fw-bold text-primary" id="sbTotal"></div>
        </div>

        <p class="small text-muted mb-0">Unit tetap ditahan untuk Anda selama proses verifikasi. Bila bukti ditolak, Anda bisa mengirim ulang dari halaman pembayaran.</p>
      </div>
      <div class="modal-footer border-top-0 pt-0">
        
        <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">Tutup</button>
      </div>
    </div>
  </div>
</div>

<div class="modal fade" id="modalDetailPesanan" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
    <div class="modal-content border-0 rounded-4 shadow-lg">
      <div class="modal-header border-bottom-0">
        <h5 class="modal-title fw-bold">Detail Pesanan <span class="text-primary" id="dtKode"></span></h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
      </div>
      <div class="modal-body">
        <div class="row g-3 small">
          <div class="col-md-6"><span class="text-muted d-block">Paket</span><strong id="dtPaket"></strong></div>
          <div class="col-md-6"><span class="text-muted d-block">Layanan</span><strong id="dtLayanan"></strong></div>
          <div class="col-12"><span class="text-muted d-block">Unit</span><strong id="dtUnit"></strong></div>
          <div class="col-md-6"><span class="text-muted d-block">Mulai</span><strong id="dtMulai"></strong></div>
          <div class="col-md-6"><span class="text-muted d-block">Kembali</span><strong id="dtKembali"></strong></div>
          <div class="col-md-6"><span class="text-muted d-block">Durasi</span><strong id="dtDurasi"></strong></div>
          <div class="col-md-6"><span class="text-muted d-block">Jaminan</span><strong id="dtJaminan"></strong></div>
          <div class="col-12"><span class="text-muted d-block">Lokasi</span><strong id="dtCabang"></strong></div>
          <div class="col-md-6"><span class="text-muted d-block">Total</span><strong class="text-primary fs-6" id="dtTotal"></strong></div>
          <div class="col-md-6"><span class="text-muted d-block">Pembayaran</span><strong id="dtBayar"></strong></div>
          <div class="col-12 d-none" id="dtDendaWrap"><div class="alert alert-danger py-2 mb-0" id="dtDenda"></div></div>
          <div class="col-12 d-none" id="dtAlasanWrap"><div class="alert alert-secondary py-2 mb-0" id="dtAlasan"></div></div>
          <div class="col-12 d-none" id="dtBuktiWrap">
            <span class="text-muted d-block mb-1">Bukti pembayaran Anda</span>
            <a href="#" target="_blank" rel="noopener" id="dtBuktiLink"><img src="" alt="Bukti pembayaran" id="dtBuktiImg" class="img-fluid rounded-3 border" style="max-height: 280px;"></a>
          </div>
        </div>
      </div>
      <div class="modal-footer border-top-0">
        <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">Tutup</button>
      </div>
    </div>
  </div>
</div>

<div class="modal fade" id="modalKode" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content border-0 rounded-4 shadow-lg">
      <div class="modal-header border-bottom-0 pb-0">
        <div>
          <h5 class="modal-title fw-bold"><i class="bi bi-patch-check-fill text-primary me-2"></i>Kode Pengambilan</h5>
          <p class="text-muted small mb-0">Tunjukkan kode ini ke operator saat mengambil unit.</p>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
      </div>
      <div class="modal-body text-center p-4">
        <div class="text-muted small mb-1" id="kdPaket"></div>
        <div class="d-inline-flex align-items-center gap-2 bg-light border px-3 py-1 rounded-3 mb-3">
          <span class="fw-bold tracking-wider text-dark kode-lg" id="kdKode"></span>
          <button type="button" class="btn btn-sm btn-link text-muted p-0 border-0" id="kdSalin" title="Salin kode"><i class="bi bi-copy"></i></button>
        </div>
        <div class="bg-white border rounded-3 p-3"><svg id="kdBarcode" class="mw-100"></svg></div>
        <div class="bg-modal-info p-3 mt-3 text-start small">
          <div class="fw-bold text-dark mb-2">Yang perlu dibawa:</div>
          <div class="mb-1"><i class="bi bi-check-square-fill text-primary me-2"></i> Jaminan asli: KTP, SIM, atau STNK</div>
          <div><i class="bi bi-check-square-fill text-primary me-2"></i> Kode pesanan ini (tangkapan layar juga bisa)</div>
        </div>
      </div>
    </div>
  </div>
</div>

<style>
  .trk { position: relative; display: flex; justify-content: space-between; }
  .trk-line { position: absolute; left: 16.67%; right: 16.67%; top: 17px; height: 4px; background: #dfe3ea; border-radius: 2px; }
  .trk-4 .trk-line { left: 12.5%; right: 12.5%; }
  .trk-fill { display: block; height: 100%; background: #0d6efd; border-radius: 2px; transition: width .4s; }
  .trk-step { position: relative; z-index: 1; flex: 1; text-align: center; }
  .trk-step small { display: block; margin-top: .35rem; font-size: .7rem; color: #6c757d; font-weight: 600; }
  .trk-dot { display: inline-flex; align-items: center; justify-content: center; width: 36px; height: 36px; border-radius: 50%; background: #e9ecef; color: #6c757d; }
  .trk-step.done .trk-dot { background: #0d6efd; color: #fff; }
  .trk-step.done small, .trk-step.now small { color: #0d6efd; }
  .trk-step.now .trk-dot { background: #fff; color: #0d6efd; border: 3px solid #0d6efd; box-shadow: 0 0 0 5px rgba(13, 110, 253, .15); }
  .trk-box { background: #fff; }
  .trk-judul { color: #0d6efd; }
  .trk-ok .trk-judul { color: #198754; }
  .trk-ok .trk-fill, .trk-ok .trk-step.done .trk-dot { background: #198754; }
  .trk-ok .trk-step.done small { color: #198754; }
  .trk-ava { display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; width: 36px; height: 36px; border-radius: 50%; background: #dbe7ff; color: #0d6efd; font-size: 1.1rem; }
  .trk-ava-lg { width: 48px; height: 48px; font-size: 1.4rem; }
  .trk-tl { position: relative; padding-left: 1.4rem; }
  .trk-tl::before { content: ""; position: absolute; left: .42rem; top: .4rem; bottom: .4rem; width: 2px; background: #dee2e6; }
  .trk-tl li { position: relative; padding-bottom: 1rem; }
  .trk-tl li:last-child { padding-bottom: 0; }
  .trk-tl li::before { content: ""; position: absolute; left: -1.4rem; top: .3rem; width: .9rem; height: .9rem; border-radius: 50%; background: #ced4da; border: 2px solid #fff; }
  .trk-tl li.now::before { background: #198754; box-shadow: 0 0 0 4px rgba(25, 135, 84, .18); }
  .qr-box { width: 170px; height: 170px; margin: 0 auto; padding: 6px; background: #fff; border-radius: .5rem; }
  .qr-box svg { width: 100%; height: 100%; display: block; }
  .hs-ikon { display: flex; align-items: center; justify-content: center; width: 72px; height: 72px; border-radius: 50%; background: #198754; color: #fff; font-size: 2.2rem; }
  .hs-ikon.gagal { background: #dc3545; }
  .hs-ikon.info { background: #0d6efd; }
</style>

<div class="modal fade" id="modalTerima" tabindex="-1" aria-labelledby="mtJudul" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-lg">
    <div class="modal-content border-0 rounded-4 shadow-lg">
      <div class="modal-header border-bottom-0 pb-0 align-items-start">
        <div>
          <h5 class="modal-title fw-bold d-flex flex-wrap align-items-center gap-2 fs-5" id="mtJudul">
            <i class="bi bi-patch-check-fill text-primary"></i> Validasi Serah Terima Unit
            <span class="badge bg-primary-subtle text-primary rounded-pill fw-medium fz-70"><i class="bi bi-circle-fill me-1" style="font-size:.45rem"></i> Siap Validasi / Scan</span>
          </h5>
          <p class="text-muted small mb-0 mt-1">Tunjukkan barcode / QR code ini kepada kurir atau petugas saat penyerahan unit di lokasi.</p>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
      </div>
      <div class="modal-body">
        <div class="row g-3 bg-modal-info p-3 rounded-3 mb-3 small mx-0">
          <div class="col-12 col-md-4"><div class="text-muted">No. Pesanan</div><div class="fw-bold text-primary" id="mtKode"></div><div class="text-muted fz-75" id="mtPaket"></div></div>
          <div class="col-12 col-md-4"><div class="text-muted">Nama Pelanggan</div><div class="fw-bold text-dark" id="mtPelanggan"></div><div class="text-muted fz-75" id="mtAlamat"></div></div>
          <div class="col-12 col-md-4"><div class="text-muted">Petugas Bertugas</div><div class="fw-bold text-primary" id="mtPetugas"></div></div>
        </div>
        <div class="border border-success-subtle rounded-3 p-3 mb-3">
          <div class="row g-3 align-items-center">
            <div class="col-12 col-md-5"><div class="qr-box border" id="mtQr" role="img" aria-label="QR code serah terima"></div></div>
            <div class="col-12 col-md-7 text-center">
              <svg id="mtBarcode" class="w-100" style="max-width:260px;height:70px"></svg>
              <div class="d-inline-flex align-items-center gap-2 border rounded-3 px-3 py-2 mt-2 bg-light">
                <code class="fw-bold text-dark fs-6" id="mtKode2"></code>
                <button type="button" class="btn btn-sm btn-link p-0 text-secondary" id="mtSalin" aria-label="Salin kode"><i class="bi bi-copy"></i></button>
              </div>
              <div class="text-muted small mt-2"><i class="bi bi-clock me-1"></i> Berlaku sampai petugas menyelesaikan serah terima unit</div>
            </div>
          </div>
        </div>
        <div class="bg-light rounded-3 p-3 small">
          <div class="fw-bold text-uppercase fz-70 text-secondary mb-2">Checklist serah terima bersama petugas:</div>
          <div class="mb-1"><i class="bi bi-check-square-fill text-primary me-2"></i><span id="mtCek1"></span></div>
          <div class="mb-1"><i class="bi bi-check-square-fill text-primary me-2"></i>Kelengkapan unit (stik, kabel, dan aksesori) dicek bersama petugas</div>
          <div><i class="bi bi-check-square-fill text-primary me-2"></i><span id="mtCek3"></span></div>
        </div>
      </div>
      <div class="modal-footer border-top-0 justify-content-center pt-0">
        <a id="mtWa" href="#" target="_blank" rel="noopener" class="btn btn-outline-secondary rounded-pill px-4"><i class="bi bi-whatsapp me-1"></i> Hubungi Petugas via WA</a>
      </div>
    </div>
  </div>
</div>

<div class="modal fade" id="modalKembali" tabindex="-1" aria-labelledby="kbJudul" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-lg">
    <div class="modal-content border-0 rounded-4 shadow-lg">
      <div class="modal-header border-bottom-0 pb-0 align-items-start">
        <div>
          <span class="badge bg-primary-subtle text-primary rounded-pill fw-medium fz-70 mb-2"><i class="bi bi-box-arrow-in-down me-1"></i> Tahap Selesai Sewa / Pengembalian</span>
          <h5 class="modal-title fw-bold fs-5" id="kbJudul">Validasi Pengembalian Unit & Jaminan</h5>
          <p class="text-muted small mb-0 mt-1">Tunjukkan QR code atau barcode ini kepada petugas penjemput atau kasir cabang untuk verifikasi serah terima pengembalian konsol dan pengambilan kembali jaminan Anda.</p>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
      </div>
      <div class="modal-body">
        <div class="row g-3 bg-modal-info p-3 rounded-3 mb-3 small mx-0">
          <div class="col-12 col-md-6"><div class="text-muted">No. Pesanan / Konsol:</div><div class="fw-bold text-primary fs-6" id="kbKode"></div><div class="text-dark fz-75 fw-semibold" id="kbUnit"></div></div>
          <div class="col-12 col-md-6"><div class="text-muted" id="kbPeran"></div><div class="fw-bold text-primary fs-6" id="kbPenjemput"></div></div>
        </div>
        <div class="border border-success-subtle rounded-3 p-3 mb-3 text-center" style="border-style:dashed!important">
          <div class="qr-box border mb-2" id="kbQr" role="img" aria-label="QR code pengembalian"></div>
          <div class="d-inline-flex align-items-center gap-2">
            <code class="fw-bold text-dark fs-5" id="kbKode2"></code>
            <button type="button" class="btn btn-sm btn-link p-0 text-secondary" id="kbSalin" aria-label="Salin kode"><i class="bi bi-copy"></i></button>
          </div>
          <div class="text-muted small mt-1"><i class="bi bi-circle-fill text-success me-1" style="font-size:.45rem"></i> Scan oleh petugas untuk menyelesaikan sewa</div>
        </div>
        <div class="border rounded-3 p-3 bg-modal-info d-flex gap-3 align-items-start">
          <span class="trk-ava trk-ava-lg" style="border-radius:.75rem;background:#0d6efd;color:#fff"><i class="bi bi-card-heading"></i></span>
          <div class="flex-grow-1">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
              <div>
                <div class="fw-bold text-primary">Pengembalian Dokumen Jaminan Fisik</div>
                <div class="fw-bold text-dark small" id="kbJaminan"></div>
              </div>
              <span class="badge bg-success-subtle text-success rounded-pill d-none" id="kbDiterima"><i class="bi bi-check-circle-fill me-1"></i> Tersimpan Petugas</span>
            </div>
            <div class="text-muted fz-75 mt-1">Wajib diserahkan kembali secara utuh dan diperiksa bersama saat pengembalian unit berhasil diverifikasi oleh petugas.</div>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

<div class="modal fade" id="modalHasil" tabindex="-1" aria-labelledby="hsJudul" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content rounded-4 shadow-lg text-center p-4 border border-2 border-success" id="hsBox">
      <div class="hs-ikon mx-auto mb-3" id="hsIkon"><i class="bi bi-check-lg" id="hsIkonI"></i></div>
      <h4 class="fw-bold mb-2" id="hsJudul"></h4>
      <p class="text-muted mb-4" id="hsTeks"></p>
      <div><button type="button" class="btn btn-success rounded-pill px-5 fw-semibold" id="hsTutup">Selesai</button></div>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.js"
  integrity="sha384-8FWZA6BGMXhsfO+BLtrJK0We6gg5o1JyO8xQm6peWDEUs17ACA5ziE/NIAkl9z2k" crossorigin="anonymous"></script>

<script>
  document.addEventListener('DOMContentLoaded', () => {
    const $ = (id) => document.getElementById(id);
    const p2 = (n) => String(n).padStart(2, '0');
    const tampil = (el, ya) => el.classList.toggle('d-none', !ya);

    const rows = Array.from(document.querySelectorAll('#tabelRiwayatPesanan tbody tr[data-group]'));
    const mobileCards = Array.from(document.querySelectorAll('#listRiwayatMobile .riwayat-mobile-item[data-group]'));
    const secAktif = $('sectionBerlangsung'), secRiwayat = $('sectionRiwayat');
    let tab = 'all';

    function terapkan() {
      const q = ($('cariPesanan')?.value || '').trim().toLowerCase();
      const dari = $('tglDariPesanan')?.value || '', sampai = $('tglSampaiPesanan')?.value || '';
      let terlihat = 0;
      const cekCocok = (el) => {
        const grup = el.dataset.group;
        const cocokTab = tab === 'all' || tab === grup;
        const tgl = el.dataset.tanggal || '';
        return cocokTab && (!q || (el.dataset.cari || '').includes(q))
          && (!dari || tgl >= dari) && (!sampai || tgl <= sampai);
      };
      rows.forEach((tr) => {
        const cocok = cekCocok(tr);
        tr.classList.toggle('d-none', !cocok);
        if (cocok) terlihat++;
      });
      mobileCards.forEach((card) => {
        card.classList.toggle('d-none', !cekCocok(card));
      });
      if ($('barisKosongRiwayat')) tampil($('barisKosongRiwayat'), terlihat === 0);
      if ($('kosongRiwayatMobile')) tampil($('kosongRiwayatMobile'), terlihat === 0);
      if (secAktif) tampil(secAktif, tab === 'all' || tab === 'active');
      if (secRiwayat) tampil(secRiwayat, tab === 'all' || tab === 'done' || tab === 'cancel');
    }
    document.querySelectorAll('#tabPesanan [data-tab]').forEach((btn) => btn.addEventListener('click', () => {
      tab = btn.dataset.tab;
      document.querySelectorAll('#tabPesanan [data-tab]').forEach((b) => {
        const aktif = b === btn;
        b.classList.toggle('btn-primary', aktif);
        b.classList.toggle('fw-semibold', aktif);
        b.classList.toggle('bg-light', !aktif);
        b.classList.toggle('border', !aktif);
        b.classList.toggle('text-secondary', !aktif);
      });
      terapkan();
    }));
    ['cariPesanan', 'tglDariPesanan', 'tglSampaiPesanan'].forEach((id) => $(id)?.addEventListener('input', terapkan));
    $('btnResetPesanan')?.addEventListener('click', () => {
      ['cariPesanan', 'tglDariPesanan', 'tglSampaiPesanan'].forEach((id) => { if ($(id)) $(id).value = ''; });
      terapkan();
    });
    terapkan();

    if (location.hash.startsWith('#pesanan-') && window.matchMedia('(max-width: 767.98px)').matches) {
      const targetMobile = document.getElementById('pesanan-mobile-' + location.hash.slice('#pesanan-'.length));
      if (targetMobile) targetMobile.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }

    const bayarAwal = performance.now();
    function tick() {
      const sekarang = Math.floor(Date.now() / 1000);
      document.querySelectorAll('.live-countdown').forEach((el) => {
        const mulai = parseInt(el.dataset.start, 10), akhir = parseInt(el.dataset.end, 10);
        let selisih = akhir - sekarang;
        const telat = selisih < 0;
        selisih = Math.abs(selisih);
        el.textContent = (telat ? '- ' : '') + `${p2(Math.floor(selisih / 3600))}:${p2(Math.floor((selisih % 3600) / 60))}:${p2(selisih % 60)}`;
        const bar = el.closest('.bg-primary-subtle')?.querySelector('.live-progress');
        if (bar) {
          const total = Math.max(1, akhir - mulai);
          bar.style.width = Math.min(100, Math.max(0, ((sekarang - mulai) / total) * 100)) + '%';
        }
      });
      document.querySelectorAll('.bayar-countdown').forEach((el) => {
        const sisa = Math.max(0, (parseInt(el.dataset.sisa, 10) || 0) - Math.floor((performance.now() - bayarAwal) / 1000));
        el.textContent = sisa >= 3600
          ? `${Math.floor(sisa / 3600)}:${p2(Math.floor((sisa % 3600) / 60))}:${p2(sisa % 60)}`
          : `${p2(Math.floor(sisa / 60))}:${p2(sisa % 60)}`;
      });
    }
    tick();
    setInterval(tick, 1000);

    function isiModalCod(d) {
      $('codKode').textContent = d.kode;
      $('codPaket').textContent = d.paket;
      $('codDurasi').textContent = d.durasi;
      $('codMulai').textContent = d.mulai;
      $('codKembali').textContent = d.kembali;
      $('codCabang').textContent = d.cabang;
      $('codBatas').textContent = d.batas;
      $('codTotal').textContent = d.total;
      $('codPetunjuk').innerHTML = `Datang ke <strong>${d.cabang}</strong> (${d.alamat}) pada jadwal mulai sewa, bawa jaminan asli (KTP / SIM), dan bayar tunai sebesar <strong>${d.total}</strong> ke operator.`;
      if ($('codLinkUbah')) $('codLinkUbah').href = d.urlUbah || '#';
      if (window.JsBarcode) {
        try {
          window.JsBarcode('#codBarcode', d.kode, { format: 'CODE128', displayValue: false, height: 50, margin: 0 });
        } catch (err) {
          console.error('[Pesanan] barcode COD gagal dibuat:', err);
        }
      }
    }

    document.querySelectorAll('.btn-cod-info').forEach((btn) => btn.addEventListener('click', () => {
      isiModalCod(btn.dataset);
    }));

    const autoCodKode = <?= json_encode($bukaCodKode, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    if (autoCodKode && $('modalCodPesanan') && window.bootstrap) {
      const pemicuCod = Array.from(document.querySelectorAll('.btn-cod-info')).find((el) => el.dataset.kode === autoCodKode);
      if (pemicuCod) {
        isiModalCod(pemicuCod.dataset);
        window.bootstrap.Modal.getOrCreateInstance($('modalCodPesanan')).show();
      }
    }

    function isiModalStatusBayar(d) {
      $('sbKode').textContent = d.kode;
      $('sbPaket').textContent = d.paket;
      $('sbDurasi').textContent = d.durasi;
      $('sbMulai').textContent = d.mulai;
      $('sbKembali').textContent = d.kembali;
      $('sbTotal').textContent = d.total;
      $('sbLayanan').textContent = d.layanan;
      $('sbMetodeWaktu').textContent = d.metode + (d.waktuBayar && d.waktuBayar !== '-' ? ' • ' + d.waktuBayar : '');
      if ($('sbLinkBayar')) $('sbLinkBayar').href = d.urlBayar || '#';
      if (window.JsBarcode) {
        try {
          window.JsBarcode('#sbBarcode', d.kode, { format: 'CODE128', displayValue: false, height: 50, margin: 0 });
        } catch (err) {
          console.error('[Pesanan] barcode status bayar gagal dibuat:', err);
        }
      }
    }

    document.querySelectorAll('.btn-status-bayar').forEach((btn) => btn.addEventListener('click', () => {
      isiModalStatusBayar(btn.dataset);
    }));

    const autoBayarKode = <?= json_encode($bukaStatusKode, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    if (autoBayarKode && $('modalStatusBayar') && window.bootstrap) {
      const pemicuBayar = Array.from(document.querySelectorAll('.btn-status-bayar')).find((el) => el.dataset.kode === autoBayarKode);
      if (pemicuBayar) {
        isiModalStatusBayar(pemicuBayar.dataset);
        window.bootstrap.Modal.getOrCreateInstance($('modalStatusBayar')).show();
      }
    }

    document.querySelectorAll('.btn-detail').forEach((btn) => btn.addEventListener('click', () => {
      const d = btn.dataset;
      $('dtKode').textContent = d.kode;
      $('dtPaket').textContent = d.paket;
      $('dtLayanan').textContent = d.layanan;
      $('dtUnit').textContent = d.unit;
      $('dtMulai').textContent = d.mulai;
      $('dtKembali').textContent = d.kembali;
      $('dtDurasi').textContent = d.durasi;
      $('dtJaminan').textContent = d.jaminan;
      $('dtCabang').textContent = d.cabang;
      $('dtTotal').textContent = d.total;
      $('dtBayar').textContent = d.bayar;
      $('dtDenda').textContent = d.denda || '';
      tampil($('dtDendaWrap'), !!d.denda);
      $('dtAlasan').textContent = d.alasan ? 'Alasan: ' + d.alasan : '';
      tampil($('dtAlasanWrap'), !!d.alasan);
      tampil($('dtBuktiWrap'), !!d.bukti);
      if (d.bukti) {
        $('dtBuktiImg').src = d.bukti;
        $('dtBuktiLink').href = d.bukti;
      } else {
        $('dtBuktiImg').removeAttribute('src');
      }
    }));

    document.querySelectorAll('.btn-kode').forEach((btn) => btn.addEventListener('click', () => {
      $('kdPaket').textContent = btn.dataset.paket;
      $('kdKode').textContent = btn.dataset.kode;
      if (window.JsBarcode) {
        try {
          window.JsBarcode('#kdBarcode', btn.dataset.kode, { format: 'CODE128', displayValue: false, height: 60, margin: 0 });
        } catch (err) {
          console.error('[Pesanan] barcode gagal dibuat:', err);
        }
      }
    }));
    $('kdSalin')?.addEventListener('click', async (e) => {
      const tombol = e.currentTarget, awal = tombol.innerHTML;
      try { await navigator.clipboard.writeText($('kdKode').textContent); tombol.textContent = 'Tersalin'; }
      catch (err) { tombol.textContent = 'Salin manual'; }
      setTimeout(() => (tombol.innerHTML = awal), 1500);
    });

    function buatQr(el, teks) {
      el.textContent = '';
      if (!window.qrcode) { el.textContent = teks; return; }
      try {
        const qr = window.qrcode(0, 'M');
        qr.addData(teks);
        qr.make();
        el.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 0, scalable: true });
      } catch (err) {
        console.error('[Pesanan] QR gagal dibuat:', err);
        el.textContent = teks;
      }
    }
    function salin(tombol, teks) {
      const awal = tombol.innerHTML;
      (navigator.clipboard ? navigator.clipboard.writeText(teks) : Promise.reject())
        .then(() => { tombol.textContent = 'Tersalin'; })
        .catch(() => { tombol.textContent = 'Salin manual'; })
        .finally(() => setTimeout(() => (tombol.innerHTML = awal), 1500));
    }

    document.querySelectorAll('.btn-terima').forEach((btn) => btn.addEventListener('click', () => {
      const d = btn.dataset;
      $('mtKode').textContent = d.kode;
      $('mtKode2').textContent = d.kode;
      $('mtPaket').textContent = d.paket;
      $('mtPelanggan').textContent = d.pelanggan;
      $('mtAlamat').textContent = d.alamat;
      $('mtPetugas').textContent = d.petugas;
      $('mtCek1').textContent = 'Unit sesuai pesanan: ' + d.unit;
      $('mtCek3').textContent = 'Jaminan fisik ' + d.jenis + ' asli diserahkan langsung ke petugas';
      const wa = $('mtWa');
      wa.href = d.wa || '#';
      wa.classList.toggle('disabled', !d.wa);
      buatQr($('mtQr'), d.kode);
      if (window.JsBarcode) {
        try { window.JsBarcode('#mtBarcode', d.kode, { format: 'CODE128', displayValue: false, height: 60, margin: 0 }); }
        catch (err) { console.error('[Pesanan] barcode gagal dibuat:', err); }
      }
    }));
    $('mtSalin')?.addEventListener('click', (e) => salin(e.currentTarget, $('mtKode2').textContent));

    document.querySelectorAll('.btn-kembali').forEach((btn) => btn.addEventListener('click', () => {
      const d = btn.dataset;
      $('kbKode').textContent = d.kode;
      $('kbKode2').textContent = d.kode;
      $('kbUnit').textContent = d.unit;
      $('kbPeran').textContent = d.penjemputPeran + ':';
      $('kbPenjemput').textContent = d.penjemput;
      $('kbJaminan').textContent = d.jenis + ' Asli an. ' + d.pelanggan;
      tampil($('kbDiterima'), d.diterima === '1');
      buatQr($('kbQr'), d.kode);
    }));
    $('kbSalin')?.addEventListener('click', (e) => salin(e.currentTarget, $('kbKode2').textContent));

    $('btnUnduhRiwayat')?.addEventListener('click', () => {
      const kolom = ['No. Pesanan', 'Paket', 'Layanan', 'Durasi', 'Mulai', 'Kembali', 'Total', 'Pembayaran', 'Jaminan', 'Status'];
      const sel = (v) => {
        let t = String(v ?? '').replace(/\s+/g, ' ').trim();
        if (/^[=+@]|^-./.test(t)) t = "'" + t;
        return '"' + t.replace(/"/g, '""') + '"';
      };
      const baris = rows.map((tr) => {
        const b = tr.querySelector('.btn-detail');
        if (!b) return null;
        const d = b.dataset;
        return [d.kode, d.paket, d.layanan, d.durasi, d.mulai, d.kembali, d.total, d.bayar, d.jaminan,
          tr.dataset.group === 'done' ? 'Selesai' : 'Dibatalkan'];
      }).filter(Boolean);
      if (!baris.length) { alert('Belum ada riwayat untuk diunduh.'); return; }
      const csv = '\ufeff' + [kolom, ...baris].map((r) => r.map(sel).join(',')).join('\r\n');
      const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }));
      const a = document.createElement('a');
      a.href = url;
      a.download = 'riwayat-pesanan-' + new Date().toISOString().slice(0, 10) + '.csv';
      document.body.appendChild(a);
      a.click();
      a.remove();
      setTimeout(() => URL.revokeObjectURL(url), 1000);
    });

    const statusAwal = <?= json_encode(array_combine(array_column($pesanan, 'id_sewa'), array_map(static fn(array $p): string => $p['status_sewa'] === 'siap' && $p['tipe_layanan'] === 'delivery' ? 'persiapan' : $p['status_sewa'], $pesanan)), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_FORCE_OBJECT) ?>;
    const PESAN_STATUS = {
      persiapan:  { judul: 'Pembayaran Terverifikasi', teks: 'Toko sedang memeriksa dan menyiapkan unit untuk diantar. Anda akan dikabari saat kurir berangkat.', jenis: 'info', ikon: 'bi-box-seam' },
      diantar:    { judul: 'Kurir Berangkat', teks: 'Unit Anda sedang dalam perjalanan ke alamat tujuan. Siapkan jaminan asli untuk diserahkan ke petugas.', jenis: 'info', ikon: 'bi-truck' },
      siap:       { judul: 'Pembayaran Terverifikasi', teks: 'Pesanan siap diambil. Bawa jaminan asli dan tunjukkan kode pengambilan ke operator.', jenis: 'ok', ikon: 'bi-bag-check' },
      sampai:     { judul: 'Unit Anda Telah Tiba', teks: 'Petugas sudah di lokasi. Serahkan jaminan asli dan periksa unit bersama petugas.', jenis: 'ok', ikon: 'bi-check-lg' },
      aktif:      { judul: 'Serah Terima Berhasil', teks: 'Waktu sewa sudah dimulai. Selamat bermain!', jenis: 'ok', ikon: 'bi-controller' },
      habis:      { judul: 'Waktu Sewa Habis', teks: 'Masa sewa telah berakhir. Segera kembalikan unit sebelum melewati batas toleransi.', jenis: 'gagal', ikon: 'bi-alarm' },
      terlambat:  { judul: 'Sewa Terlambat', teks: 'Pengembalian melewati masa toleransi dan dikenakan denda keterlambatan.', jenis: 'gagal', ikon: 'bi-exclamation-triangle' },
      selesai:    { judul: 'Pengembalian Unit Berhasil', teks: 'Unit konsol dan dokumen jaminan fisik Anda telah selesai diverifikasi oleh petugas.', jenis: 'ok', ikon: 'bi-check-lg' },
      dibatalkan: { judul: 'Pesanan Dibatalkan', teks: 'Pesanan ini telah dibatalkan. Rinciannya ada di riwayat peminjaman.', jenis: 'gagal', ikon: 'bi-x-lg' },
    };
    const modalHasilEl = $('modalHasil');
    let hasilTampil = false;
    function tampilHasil(baru) {
      const p = PESAN_STATUS[baru];
      if (!p || !modalHasilEl || !window.bootstrap) { location.reload(); return; }
      hasilTampil = true;
      document.querySelectorAll('.modal.show').forEach((m) => window.bootstrap.Modal.getInstance(m)?.hide());
      $('hsJudul').textContent = p.judul;
      $('hsTeks').textContent = p.teks;
      $('hsIkonI').className = 'bi ' + p.ikon;
      $('hsIkon').className = 'hs-ikon mx-auto mb-3' + (p.jenis === 'gagal' ? ' gagal' : p.jenis === 'info' ? ' info' : '');
      $('hsBox').className = 'modal-content rounded-4 shadow-lg text-center p-4 border border-2 ' + (p.jenis === 'gagal' ? 'border-danger' : p.jenis === 'info' ? 'border-primary' : 'border-success');
      window.bootstrap.Modal.getOrCreateInstance(modalHasilEl).show();
    }
    $('hsTutup')?.addEventListener('click', () => location.reload());

    const adaBerjalan = Object.values(statusAwal).some((v) => ['menunggu', 'persiapan', 'siap', 'diantar', 'sampai', 'aktif', 'habis', 'terlambat'].includes(v));
    let sedangCek = false;
    async function cekStatus() {
      if (!adaBerjalan || hasilTampil || sedangCek || document.hidden) return;
      sedangCek = true;
      try {
        const res = await fetch('pesanan_status.php', { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
        if (!res.ok) return;
        const data = await res.json();
        for (const [id, st] of Object.entries(data.status || {})) {
          if (statusAwal[id] && statusAwal[id] !== st) { statusAwal[id] = st; tampilHasil(st); break; }
        }
      } catch (err) {
      } finally {
        sedangCek = false;
      }
    }
    setInterval(cekStatus, 10000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) cekStatus(); });
  });
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>