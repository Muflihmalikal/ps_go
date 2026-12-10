<?php
require_once __DIR__ . '/includes/auth.php';

$pageTitle = "PS Rental - Beranda Pelanggan";
include __DIR__ . '/includes/header.php';

$cari = is_string($_GET['q'] ?? null) ? trim(mb_substr($_GET['q'], 0, 60)) : '';
$kondisiCari = '';
$parameter = [];
if ($cari !== '') {
    $pola = '%' . strtr($cari, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
    $kondisiCari = ' AND (p.nama_paket ILIKE :q1 OR p.deskripsi ILIKE :q2)';
    $parameter = ['q1' => $pola, 'q2' => $pola];
}

$katalog = [];
if ($cabangDipilih) {
    $parameter['cabang'] = (int) $cabangDipilih['id_cabang'];
    $stmt = $pdo->prepare("
    SELECT p.id_paket, p.nama_paket, p.kategori, p.deskripsi, p.gambar,
           p.harga_wk_12h, p.harga_wk_24h, p.harga_wn_12h, p.harga_wn_24h,
           p.label_badge, p.tag_highlight,
           s.stok_tersedia
      FROM paket_sewa p
      JOIN cabang c       ON c.id_cabang = p.id_cabang
      JOIN v_stok_paket s ON s.id_paket  = p.id_paket
     WHERE p.override_status = 'auto' AND p.is_active AND c.is_active AND p.id_cabang = :cabang" . $kondisiCari . "
     ORDER BY p.id_paket
");
    $stmt->execute($parameter);
    $katalog = $stmt->fetchAll();
}

$namaKategori = [
  'ps3'   => 'PlayStation 3',
  'ps4'   => 'PlayStation 4',
  'ps5'   => 'PlayStation 5',
  'playbox' => 'Playbox',
  'combo' => 'Paket Combo',
  'tv'    => 'TV LED',
];
$gambarBawaan = [
  'ps3'     => 'ps3.png',
  'ps4'     => 'ps4.png',
  'ps5'     => 'ps5-banner.png',
  'playbox' => 'playbox.png',
  'combo'   => 'paket-ps4.png',
  'tv'      => 'tv-43.png',
];
$jumlahKategori = array_count_values(array_column($katalog, 'kategori'));
?>

<div class="app-card">
  <?php if (is_logged_in() && (current_user()['role'] ?? '') === 'pelanggan' && !empty($_SESSION['lengkapi_no_wa'])): ?>
  <div class="alert alert-warning d-flex flex-column flex-sm-row align-items-sm-center justify-content-between gap-2 mb-4 rounded-3" role="alert">
    <div class="small">
      <i class="bi bi-whatsapp me-1"></i>
      <strong>Lengkapi profil Anda:</strong> Tambahkan nomor WhatsApp agar Anda bisa langsung menyewa unit.
    </div>
    <a href="pelanggan/profil.php?lengkapi=wa" class="btn btn-warning btn-sm fw-semibold rounded-pill px-3 text-nowrap">
      Isi Nomor WA
    </a>
  </div>
<?php endif; ?>
<?php if (!$cabangDipilih): ?>
  <div class="cabang-kosong">
    <i class="bi bi-geo-alt-fill" aria-hidden="true"></i>
    <h5 class="fw-bold text-dark">Pilih cabang untuk melihat unit</h5>
    <p class="mb-3"><?= $daftarCabang ? 'Ketersediaan unit dan paket berbeda di setiap cabang.' : 'Belum ada cabang yang aktif saat ini.' ?></p>
    <?php if ($daftarCabang): ?>
      <button type="button" class="btn btn-primary rounded-pill px-4 fw-semibold" data-bs-toggle="modal" data-bs-target="#modalCabang">
        <i class="bi bi-geo-alt me-1"></i> Pilih Cabang
      </button>
    <?php endif; ?>
  </div>
<?php else: ?>
  <?php
  $statusCabang = cabang_status($cabangDipilih);
  $urlPeta = cabang_maps_url($cabangDipilih);
  ?>
  <div class="cabang-ringkas" id="ringkasCabang">
    <span class="cabang-nama"><i class="bi bi-shop text-primary me-1"></i> <?= e($cabangDipilih['nama_cabang']) ?></span>
    <span class="badge rounded-pill <?= $statusCabang['buka'] ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-danger-subtle text-danger border border-danger-subtle' ?>">
      <?= $statusCabang['buka'] ? 'Buka sekarang' : 'Tutup sekarang' ?>
    </span>
    <span class="cabang-butir"><i class="bi bi-clock text-primary"></i> <?= e($statusCabang['jam']) ?></span>
    <?php if (!empty($cabangDipilih['alamat'])): ?>
      <span class="cabang-butir"><i class="bi bi-geo-alt text-danger"></i> <?= e($cabangDipilih['alamat']) ?></span>
    <?php endif; ?>
    <?php if ($urlPeta !== ''): ?>
      <a class="cabang-butir text-decoration-none" href="<?= e($urlPeta) ?>" target="_blank" rel="noopener"><i class="bi bi-map text-primary"></i> Lihat peta</a>
    <?php endif; ?>
    <?php if (count($daftarCabang) > 1): ?>
      <button type="button" class="btn btn-outline-primary btn-sm rounded-pill ms-auto-lg" data-bs-toggle="modal" data-bs-target="#modalCabang">
        <i class="bi bi-arrow-left-right me-1"></i> Ganti cabang
      </button>
    <?php endif; ?>
  </div>

  <div class="katalog-header mb-4">
    <div>
      <small class="text-muted fw-bold d-block mb-1"><i class="bi bi-grid-fill me-1"></i> KATALOG KONSOL & PAKET</small>
      <h3 class="fw-bold text-dark mb-1">Pilih Unit & Paket Rental</h3>
      <p class="text-muted small mb-4">
        Cek status ketersediaan unit secara real-time dan booking sebelum kehabisan.
      </p>
      <div class="d-flex flex-wrap gap-2">
        <button class="btn btn-primary btn-sm px-3 rounded-pill fw-semibold tombol-kategori"
          onclick="ubahKategori(this, 'semua')">
          Semua Unit (<?= count($katalog) ?>)
        </button>
        <?php foreach ($namaKategori as $kode => $label): ?>
          <?php if (empty($jumlahKategori[$kode])) continue; ?>
          <button class="btn bg-light border text-secondary btn-sm px-3 rounded-pill tombol-kategori"
            onclick="ubahKategori(this, '<?= e($kode) ?>')">
            <?= e($label) ?>
          </button>
        <?php endforeach; ?>
      </div>
    </div>

    <div class="katalog-aksi">
      <div class="wadah-toggle">
        <div id="sliderTarif" class="slider-biru"></div>
        <button id="teksWeekday" class="btn tombol-toggle fw-bold text-white" onclick="geserTarif(false)">
          Tarif Weekday (Sen-Kam)
        </button>
        <button id="teksWeekend" class="btn tombol-toggle fw-semibold text-muted" onclick="geserTarif(true)">
          Tarif Weekend (Jum-Min)
        </button>
      </div>

      <label class="kotak-sedia bg-light border rounded-3 px-3 py-2 d-flex align-items-center cursor-pointer">
        <input class="form-check-input me-2 mt-0 border-secondary" type="checkbox" id="cekSedia" />
        <span class="fw-semibold text-dark">Hanya yang Tersedia</span>
      </label>
    </div>
  </div>

  <?php if (!$katalog): ?>
    <div class="alert alert-light border text-center text-muted mb-0">
     <i class="bi bi-box-seam me-1"></i>
<?= e($cari !== '' ? 'Tidak ada paket yang cocok dengan pencarian "' . $cari . '" di ' . $cabangDipilih['nama_cabang'] . '.' : 'Belum ada paket yang tersedia di ' . $cabangDipilih['nama_cabang'] . ' saat ini.') ?>
    </div>
  <?php endif; ?>

  <div class="row row-cols-1 row-cols-sm-2 row-cols-xl-3 g-3 g-md-4">
    <?php foreach ($katalog as $item): ?>
      <?php
      $kat    = (string)$item['kategori'];
      $stok   = (int)$item['stok_tersedia'];
      $satuan = $kat === 'combo' ? 'Set' : 'Unit';
      
      $gambar = (string)($item['gambar'] ?? '');
      if (
        $gambar === '' || !preg_match('#^[A-Za-z0-9_./-]+$#', $gambar)
        || str_contains($gambar, '..') || str_starts_with($gambar, '/')
      ) {
        $gambar = $gambarBawaan[$kat] ?? $gambarBawaan['ps4'];
      }
      ?>
      <div data-unit="<?= e($kat) ?>"
        class="col item-produk <?= e($kat) ?>"
        data-wk12="<?= e($item['harga_wk_12h']) ?>"
        data-wk24="<?= e($item['harga_wk_24h']) ?>"
        data-wn12="<?= e($item['harga_wn_12h']) ?>"
        data-wn24="<?= e($item['harga_wn_24h']) ?>"
        data-stok="<?= $stok ?>">

        <div class="card kartu-gerak h-100 border-0 shadow-sm rounded-4 p-2 bg-light">

          <div class="d-flex justify-content-between px-2 pt-2">
            <?php if ($stok > 0): ?>
              <span class="text-success small fw-bold"><i class="bi bi-circle-fill me-1 fz-px-8"></i> Tersedia (<?= $stok ?> <?= $satuan ?>)</span>
            <?php else: ?>
              <span class="text-danger small fw-bold"><i class="bi bi-x-circle-fill me-1 fz-px-8"></i> Habis saat ini</span>
            <?php endif; ?>
            <span class="text-secondary small fw-bold fz-px-10"><?= e($item['label_badge']) ?></span>
          </div>

          <div class="bg-white border rounded-3 d-flex justify-content-center align-items-center my-2 position-relative produk-thumb">
            <span class="badge bg-dark position-absolute bottom-0 start-0 m-2 opacity-75">
              <?= e($item['tag_highlight'] ?? 'Included') ?>
            </span>
            <img class="produk-img" src="assets/img/<?= e($gambar) ?>" alt="<?= e($item['nama_paket']) ?>" />
          </div>

          <div class="card-body p-2 d-flex flex-column">
            <h6 class="fw-bold text-dark mb-1"><?= e($item['nama_paket']) ?></h6>
            <p class="text-muted mb-4 fz-75"><?= e($item['deskripsi']) ?></p>

            <div class="mt-auto">
              <div class="d-flex justify-content-between align-items-center mb-1">
                <span class="text-muted small">Sewa 12 Jam:</span>
                <span class="fw-semibold small" data-harga="j12">Rp <?= number_format((float)$item['harga_wk_12h'], 0, ',', '.') ?></span>
              </div>
              <div class="d-flex justify-content-between align-items-center mb-3">
                <span class="text-muted small">Sewa 24 Jam:</span>
                <span class="fw-bold text-primary fs-6" data-harga="j24">Rp <?= number_format((float)$item['harga_wk_24h'], 0, ',', '.') ?></span>
              </div>

              <a href="pelanggan/form_sewa.php?id_paket=<?= e(encrypt_id($item['id_paket'])) ?>&tarif=weekday"
                class="btn btn-sewa <?= $stok > 0 ? 'btn-primary' : 'btn-outline-primary' ?> w-100 rounded-3 py-2 fw-semibold fz-90">
                <i class="bi bi-bag-plus me-1"></i> <?= $stok > 0 ? 'Sewa Sekarang' : 'Booking Jadwal Lain' ?>
              </a>
            </div>
          </div>

        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
