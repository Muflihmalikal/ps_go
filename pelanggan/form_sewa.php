<?php

require_once __DIR__ . '/../config/koneksi.php';
require_once __DIR__ . '/../config/sewa.php';
require_once __DIR__ . '/../includes/auth.php';

require_role(['pelanggan']);
$idUser = (int)(current_user()['id_user'] ?? 0);

$tokenPaket = (string)($_GET['id_paket'] ?? '');
$idPaket    = strlen($tokenPaket) <= 200 ? decrypt_id($tokenPaket) : false;
if ($idPaket === false || !ctype_digit((string)$idPaket) || strlen((string)$idPaket) > 9) {
    header('Location: ../index.php?error=invalid_link');
    exit;
}

$stmt = $pdo->prepare(
    "SELECT p.id_paket, p.nama_paket, p.kategori, p.deskripsi, p.gambar,
            ROUND(p.harga_wk_12h)::int AS wk12, ROUND(p.harga_wk_24h)::int AS wk24,
            ROUND(p.harga_wn_12h)::int AS wn12, ROUND(p.harga_wn_24h)::int AS wn24,
            c.nama_cabang, c.alamat, c.jam_buka, c.jam_tutup
       FROM paket_sewa p
       JOIN cabang c ON c.id_cabang = p.id_cabang
      WHERE p.id_paket = :id AND p.override_status = 'auto' AND p.is_active AND c.is_active"
);
$stmt->execute(['id' => (int)$idPaket]);
$paket = $stmt->fetch();
if (!$paket) {
    header('Location: ../index.php?error=not_found');
    exit;
}
$tarifSiap = $paket['wk12'] > 0 && $paket['wk24'] > 0 && $paket['wn12'] > 0 && $paket['wn24'] > 0;

$stmt = $pdo->prepare('SELECT COUNT(*) FROM v_kebutuhan_unit WHERE id_paket = :id');
$stmt->execute(['id' => (int)$idPaket]);
$paketSiap = (int)$stmt->fetchColumn() > 0;

$stmt = $pdo->prepare('SELECT nama, no_wa FROM users WHERE id_user = :id');
$stmt->execute(['id' => $idUser]);
$akun = $stmt->fetch() ?: ['nama' => '', 'no_wa' => ''];

if (trim((string) ($akun['no_wa'] ?? '')) === '') {
    $_SESSION['lengkapi_no_wa'] = true;
    $_SESSION['error_profil']   = 'Lengkapi nomor WhatsApp Anda terlebih dahulu sebelum melakukan penyewaan.';
    $tarifParam = in_array($_GET['tarif'] ?? '', ['weekday', 'weekend'], true) ? '&tarif=' . $_GET['tarif'] : '';
    $_SESSION['kembali_sewa']   = 'form_sewa.php?id_paket=' . rawurlencode($tokenPaket) . $tarifParam;
    header('Location: profil.php?lengkapi=wa');
    exit;
}

$error = (string)($_SESSION['error_sewa'] ?? '');
$old   = is_array($_SESSION['old_sewa'] ?? null) ? $_SESSION['old_sewa'] : [];
unset($_SESSION['error_sewa'], $_SESSION['old_sewa']);

$tipeAwal   = in_array($old['tipe_sewa'] ?? '', ['harian', 'jam'], true) ? $old['tipe_sewa'] : 'harian';
$durasiAwal = preg_replace('/\D/', '', (string)($old['durasi'] ?? '')) ?: '';
$mulaiAwal  = preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', (string)($old['mulai'] ?? '')) ? $old['mulai'] : '';

$antarAwal    = ($old['metode_terima'] ?? '') === 'antar';
$alamatAwal   = (string)($old['alamat_antar'] ?? '');
$kecamatanAwal = (string)($old['kecamatan'] ?? '');
$patokanAwal  = (string)($old['patokan'] ?? '');
$jaminanAwal  = in_array($old['jenis_jaminan'] ?? '', SEWA_JENIS_JAMINAN, true) ? $old['jenis_jaminan'] : SEWA_JENIS_JAMINAN[0];
$ikonJaminan  = ['KTP' => 'bi-person-vcard', 'SIM' => 'bi-card-heading'];
$disAntar     = $antarAwal ? '' : 'disabled';

$sekarang  = new DateTimeImmutable('now', new DateTimeZone(SEWA_TZ));
$minMulai  = $sekarang->format('Y-m-d\TH:i');
$maxMulai  = $sekarang->modify('+' . SEWA_MAKS_HARI_DEPAN . ' days')->format('Y-m-d\TH:i');
$tarifAwal = in_array($_GET['tarif'] ?? '', ['weekday', 'weekend'], true)
    ? $_GET['tarif']
    : ((int)$sekarang->format('N') >= 5 ? 'weekend' : 'weekday');

$rp = static fn(int $n): string => 'Rp ' . number_format($n, 0, ',', '.');
$toleransiJam = (int)(DENDA_TOLERANSI_PENGEMBALIAN_MENIT / 60);
$dendaRingkas = 'Rp' . number_format((int)DENDA_TARIF_PER_JAM, 0, ',', '.');

$infoJam = ($paket['jam_buka'] !== null && $paket['jam_tutup'] !== null)
    ? 'Buka ' . substr($paket['jam_buka'], 0, 5) . ' - ' . substr($paket['jam_tutup'], 0, 5) . ' WIB. Jam mulai sewa harus dalam jam operasional.'
    : 'Buka 24 jam.';

$pageTitle = 'PS Rental - Form Penyewaan';
include __DIR__ . '/../includes/header.php';

$gambarBawaan = [
    'ps3'   => 'ps3.png',
    'ps4'   => 'ps4.png',
    'ps5'   => 'ps5-banner.png',
    'playbox' => 'playbox.png',
    'combo' => 'paket-ps4.png',
    'tv'    => 'tv-43.png',
];
$berkasGambar = basename(str_replace('\\', '/', trim((string)($paket['gambar'] ?? ''))));
if (!preg_match('/^[A-Za-z0-9._-]+$/', $berkasGambar)) {
    $berkasGambar = $gambarBawaan[$paket['kategori']] ?? 'ps4.png';
}
$srcGambar = $base . 'assets/img/' . $berkasGambar;

$h12Awal   = $tarifAwal === 'weekend' ? $paket['wn12'] : $paket['wk12'];
$h24Awal   = $tarifAwal === 'weekend' ? $paket['wn24'] : $paket['wk24'];
$bisaPesan = $tarifSiap && $paketSiap;
?>
<div class="mobile-bar d-lg-none mb-3 d-flex align-items-center gap-2">
    <button type="button" class="btn btn-light" id="menuBtn" aria-label="Buka menu"><i class="bi bi-list fs-4"></i></button>
    <span class="fw-bold text-dark">PS Rental</span>
</div>

<div class="mb-4">
    <a href="<?= e($base) ?>index.php" class="text-decoration-none fw-semibold">
        <i class="bi bi-arrow-left me-2"></i> Kembali ke Beranda
    </a>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-danger d-flex gap-2" role="alert">
        <i class="bi bi-exclamation-triangle-fill"></i>
        <div><?= e($error) ?></div>
    </div>
<?php endif; ?>

<form id="formSewa" method="POST" action="<?= e($base) ?>modules/sewa/proses_sewa.php" autocomplete="off"
    data-wk12="<?= (int)$paket['wk12'] ?>" data-wk24="<?= (int)$paket['wk24'] ?>"
    data-wn12="<?= (int)$paket['wn12'] ?>" data-wn24="<?= (int)$paket['wn24'] ?>"
    data-maks-jam="<?= (int)SEWA_MAKS_JAM ?>" data-tarif-awal="<?= e($tarifAwal) ?>"
    data-ongkir="<?= (int)SEWA_ONGKIR_ANTAR ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="id_paket" value="<?= e($tokenPaket) ?>">
    <input type="hidden" name="setuju_snk" id="inputSetujuSnk" value="0">

    <div class="row g-4">
        <div class="col-lg-8">
            <div class="card border-0 shadow-sm rounded-4 p-3 p-md-4">
                <div class="row g-3 mb-4">
                    <div class="col-md-6">
                        <label class="form-label text-muted small fw-semibold" for="namaAkun">Nama Pemesan</label>
                        <div class="input-group">
                            <span class="input-group-text bg-white"><i class="bi bi-person"></i></span>
                            <input type="text" class="form-control bg-light" id="namaAkun" value="<?= e($akun['nama']) ?>" readonly>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label text-muted small fw-semibold" for="waAkun">Nomor WhatsApp</label>
                        <div class="input-group">
                            <span class="input-group-text bg-white"><i class="bi bi-telephone"></i></span>
                            <input type="text" class="form-control bg-light" id="waAkun" value="<?= e($akun['no_wa']) ?>" readonly>
                        </div>
                    </div>
                    <div class="col-12">
                        <small class="text-muted">Data diambil dari akun Anda.</small>
                    </div>
                </div>

                <div class="mb-4">
                    <label class="form-label text-muted small fw-semibold">Unit yang Disewa</label>
                    <div class="d-flex align-items-center p-3 border rounded-3 bg-light">
                        <img src="<?= e($srcGambar) ?>" alt="<?= e($paket['nama_paket']) ?>" width="48" class="me-3">
                        <div>
                            <h6 class="mb-0 fw-bold"><?= e($paket['nama_paket']) ?></h6>
                            <small class="text-muted" id="unitHarga"><?= e($rp($h12Awal)) ?> / 12 jam • <?= e($rp($h24Awal)) ?> / 24 jam</small>
                        </div>
                    </div>
                    <?php if (!$tarifSiap): ?>
                        <div class="alert alert-warning small mt-3 mb-0">Tarif paket ini belum lengkap diatur. Silakan hubungi pengelola.</div>
                    <?php elseif (!$paketSiap): ?>
                        <div class="alert alert-warning small mt-3 mb-0">Paket ini belum memiliki unit yang bisa disewa. Silakan hubungi pengelola.</div>
                    <?php endif; ?>
                </div>

                <div class="row g-3 mb-4">
                    <div class="col-md-6">
                        <label class="form-label text-muted small fw-semibold">Tipe Sewa</label>
                        <div class="btn-group w-100" role="group">
                            <input type="radio" class="btn-check" name="tipe_sewa" id="tipeHarian" value="harian" <?= $tipeAwal === 'harian' ? 'checked' : '' ?>>
                            <label class="btn btn-outline-primary" for="tipeHarian">Sewa Harian</label>
                            <input type="radio" class="btn-check" name="tipe_sewa" id="tipeJam" value="jam" <?= $tipeAwal === 'jam' ? 'checked' : '' ?>>
                            <label class="btn btn-outline-primary" for="tipeJam">Sewa Per Jam</label>
                        </div>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label text-muted small fw-semibold" for="mulai">Tanggal & Waktu Mulai Sewa <span class="text-danger">*</span></label>
                        <input type="datetime-local" class="form-control" id="mulai" name="mulai" required
                            min="<?= e($minMulai) ?>" max="<?= e($maxMulai) ?>" value="<?= e($mulaiAwal) ?>">
                    </div>

                    <div class="col-md-6">
                        <label class="form-label text-muted small fw-semibold" for="durasi">Durasi</label>
                        <div class="input-group">
                            <button class="btn btn-outline-secondary px-3" type="button" id="btnKurang" aria-label="Kurangi durasi">-</button>
                            <input type="text" inputmode="numeric" maxlength="3" class="form-control text-center"
                                id="durasi" name="durasi" value="<?= e($durasiAwal !== '' ? $durasiAwal : ($tipeAwal === 'jam' ? '12' : '1')) ?>" required>
                            <span class="input-group-text bg-white" id="satuanDurasi"><?= $tipeAwal === 'jam' ? 'Jam' : 'Hari' ?></span>
                            <button class="btn btn-primary px-3" type="button" id="btnTambah" aria-label="Tambah durasi">+</button>
                        </div>
                        <small class="text-muted d-block mt-1" id="infoDurasi"></small>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label text-muted small fw-semibold" for="metodeTerima">Metode Penerimaan Unit</label>
                        <select class="form-select" id="metodeTerima" name="metode_terima">
                            <option value="ambil" <?= $antarAwal ? '' : 'selected' ?>>Ambil di Toko</option>
                            <option value="antar" <?= $antarAwal ? 'selected' : '' ?>>Antar ke Rumah (+ <?= e($rp((int)SEWA_ONGKIR_ANTAR)) ?>)</option>
                        </select>
                    </div>
                </div>

                <div id="boxAmbil" class="d-flex gap-3 p-3 border rounded-3 bg-light <?= $antarAwal ? 'd-none' : '' ?>">
                    <i class="bi bi-geo-alt-fill text-danger fs-4"></i>
                    <div>
                        <h6 class="mb-1 fw-bold">Ambil di Toko - <?= e($paket['nama_cabang']) ?></h6>
                        <p class="mb-1 small"><?= e($paket['alamat']) ?></p>
                        <small class="text-muted"><i class="bi bi-clock me-1"></i> <?= e($infoJam) ?> Bawa jaminan asli (KTP / SIM) saat mengambil unit.</small>
                    </div>
                </div>

                <div id="boxAntar" class="<?= $antarAwal ? '' : 'd-none' ?>">
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label text-muted small fw-semibold" for="alamatAntar">Alamat Pengantaran <span class="text-danger">*</span></label>
                            <textarea class="form-control" id="alamatAntar" name="alamat_antar" rows="2" minlength="10" maxlength="255" required
                                placeholder="Nama jalan, nomor rumah, RT/RW" <?= $disAntar ?>><?= e($alamatAwal) ?></textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label text-muted small fw-semibold" for="kecamatan">Kecamatan / Kelurahan <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="kecamatan" name="kecamatan" minlength="3" maxlength="100" required
                                placeholder="Contoh: Klojen" value="<?= e($kecamatanAwal) ?>" <?= $disAntar ?>>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label text-muted small fw-semibold" for="patokan">Patokan (opsional)</label>
                            <input type="text" class="form-control" id="patokan" name="patokan" maxlength="150"
                                placeholder="Contoh: depan masjid" value="<?= e($patokanAwal) ?>" <?= $disAntar ?>>
                        </div>

                        <div class="col-12">
                            <label class="form-label text-muted small fw-semibold">Pilih Jenis Jaminan <span class="text-danger">*</span></label>
                            <div class="row g-2">
                                <?php foreach (SEWA_JENIS_JAMINAN as $jenis): ?>
                                    <div class="col-6">
                                        <input type="radio" class="btn-check" name="jenis_jaminan" id="jaminan<?= e($jenis) ?>"
                                            value="<?= e($jenis) ?>" <?= $jenis === $jaminanAwal ? 'checked' : '' ?> <?= $disAntar ?>>
                                        <label class="btn btn-outline-primary w-100 py-3" for="jaminan<?= e($jenis) ?>">
                                            <i class="bi <?= e($ikonJaminan[$jenis] ?? 'bi-card-text') ?> d-block fs-5 mb-1"></i><?= e($jenis) ?>
                                        </label>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <div class="col-12">
                            <div class="d-flex gap-2 p-3 border rounded-3 bg-light">
                                <i class="bi bi-shield-check text-primary fs-5"></i>
                                <small class="text-muted">
                                    Anda tidak perlu mengunggah foto atau salinan identitas. Siapkan <strong>KTP/SIM asli</strong>
                                    sesuai jenis yang dipilih dan serahkan langsung ke kurir saat unit tiba.
                                </small>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="card glass-card card-ringkasan rounded-4 p-3 p-md-4 shadow-sm border-0">
                <h5 class="fw-bold mb-4">Ringkasan Penyewaan</h5>

                <div class="d-flex align-items-center border-bottom pb-3 mb-3">
                    <img src="<?= e($srcGambar) ?>" alt="" width="40" class="me-3">
                    <div>
                        <h6 class="mb-0 fw-bold"><?= e($paket['nama_paket']) ?></h6>
                        <small class="text-muted" id="sumHarga"></small>
                    </div>
                </div>

                <div class="d-flex justify-content-between mb-2">
                    <span class="text-muted">Tarif</span>
                    <span class="fw-semibold text-end" id="sumTarif"></span>
                </div>
                <div class="d-flex justify-content-between mb-2">
                    <span class="text-muted">Durasi</span>
                    <span class="fw-semibold" id="sumDurasi"></span>
                </div>
                <div class="d-flex justify-content-between mb-2">
                    <span class="text-muted">Mulai</span>
                    <span class="fw-semibold text-end" id="sumMulai"></span>
                </div>
                <div class="d-flex justify-content-between mb-2">
                    <span class="text-muted">Kembali</span>
                    <span class="fw-semibold text-end" id="sumKembali"></span>
                </div>
                <div class="d-flex justify-content-between mb-2">
                    <span class="text-muted">Penerimaan</span>
                    <span class="fw-semibold text-end" id="sumTerima"><?= $antarAwal ? 'Antar ke Rumah' : 'Ambil di Toko' ?></span>
                </div>
                <div class="d-flex justify-content-between mb-2 <?= $antarAwal ? '' : 'd-none' ?>" id="rowOngkir">
                    <span class="text-muted">Ongkir</span>
                    <span class="fw-semibold text-end" id="sumOngkir"><?= e($rp((int)SEWA_ONGKIR_ANTAR)) ?></span>
                </div>
                <div class="d-flex justify-content-between mb-4 pb-3 border-bottom">
                    <span class="text-muted">Jaminan</span>
                    <span class="fw-semibold text-end" id="sumJaminan"><?= $antarAwal ? e($jaminanAwal) : 'Diserahkan di toko' ?></span>
                </div>

                <div class="d-flex justify-content-between align-items-center mb-4">
                    <span class="fw-bold fs-5">Total Estimasi</span>
                    <span class="fw-bold fs-5 text-primary" id="sumTotal"></span>
                </div>

                <div class="alert alert-primary bg-primary-subtle border-0 d-flex gap-2" role="alert">
                    <i class="bi bi-info-circle-fill text-primary"></i>
                    <small>Setelah menekan tombol, unit ditahan untuk Anda selama <?= (int)SEWA_BATAS_BAYAR_MENIT ?> menit.
                        Selesaikan pembayaran di langkah berikutnya sebelum waktu habis. Harga final dihitung sistem.</small>
                </div>

                <div class="alert alert-warning border-0 d-flex gap-2" role="note">
                    <i class="bi bi-clock-history"></i>
                    <small>Toleransi keterlambatan pengembalian <?= $toleransiJam ?> jam.
                        Setelah itu, denda <?= e($rp(DENDA_TARIF_PER_JAM)) ?> per jam atau bagiannya.</small>
                </div>

                <button type="submit" id="btnSubmit" class="btn btn-primary w-100 py-2 fw-semibold" <?= $bisaPesan ? '' : 'disabled' ?>>
                    Pesan & Lanjut ke Pembayaran
                </button>
            </div>
        </div>
    </div>
</form>

<div class="modal fade" id="modalSyaratKetentuan" tabindex="-1" aria-labelledby="judulModalSnk" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content rounded-4 border-0 shadow">
            <div class="modal-header border-bottom-0 pb-1">
                <h5 class="modal-title fw-bold d-flex align-items-center gap-2" id="judulModalSnk">
                    <span>Syarat & Ketentuan Rental PS </span>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>

            <div class="modal-body pt-2">
                <p class="text-muted small mb-3">
                    Sebelum melanjutkan pesanan, pastikan kamu sudah membaca dan menyetujui aturan berikut :
                </p>

                <ul class="ps-3 mb-3 small text-dark">
                    <li class="mb-2">
                        Serahkan kartu identitas asli yang masih berlaku (KTP/SIM/Kartu Pelajar) ke petugas kami saat unit diantar/diambil.
                    </li>
                    <li class="mb-2">
                        Pastikan kondisi PS, stik, kabel, dan game lengkap serta berfungsi normal sebelum petugas kami meninggalkan lokasi. (Komplain setelah petugas pergi tidak bisa kami proses).
                    </li>
                    <li class="mb-2">
                        Toleransi keterlambatan maksimal <?= $toleransiJam ?> jam.
                    </li>
                    <li class="mb-2">
                        Jika telat mengembalikan lebih dari <?= $toleransiJam ?> jam, kamu akan dikenakan denda <?= e($dendaRingkas) ?>/jam.
                    </li>
                    <li class="mb-0">
                        Kerusakan atau kehilangan unit selama masa sewa menjadi tanggung jawab penuh penyewa, dan unit tidak boleh dipindahtangankan ke pihak lain.
                    </li>
                </ul>

                <div class="p-3 bg-light border rounded-3">
                    <div class="form-check mb-0">
                        <input class="form-check-input" type="checkbox" id="chkSetujuSnk">
                        <label class="form-check-label small fw-semibold text-dark" for="chkSetujuSnk">
                            Saya sudah membaca, memahami, dan setuju dengan Syarat & Ketentuan di atas.
                        </label>
                    </div>
                </div>
            </div>

            <div class="modal-footer border-top-0 pt-0">
                <button type="button" class="btn btn-light rounded-pill px-3" data-bs-dismiss="modal">Batal</button>
                <button type="button" class="btn btn-primary rounded-pill px-4 fw-semibold" id="btnSetujuLanjut" disabled>
                    Setuju & Lanjut Sewa
                </button>
            </div>
        </div>
    </div>
</div>

<script src="<?= e($base) ?>assets/js/form_sewa.js" defer></script>
<script>
    document.addEventListener('DOMContentLoaded', () => {
        const form = document.getElementById('formSewa');
        const modalEl = document.getElementById('modalSyaratKetentuan');
        const chkSetuju = document.getElementById('chkSetujuSnk');
        const btnSetujuLanjut = document.getElementById('btnSetujuLanjut');
        const inputSetujuSnk = document.getElementById('inputSetujuSnk');

        if (!form || !modalEl || !chkSetuju || !btnSetujuLanjut || typeof bootstrap === 'undefined') {
            return;
        }

        const modalSnk = bootstrap.Modal.getOrCreateInstance(modalEl);
        let sudahSetujuSnk = false;

        chkSetuju.addEventListener('change', () => {
            btnSetujuLanjut.disabled = !chkSetuju.checked;
        });

        form.addEventListener('submit', (e) => {
            if (sudahSetujuSnk) {
                return;
            }

            e.preventDefault();
            e.stopImmediatePropagation();

            if (!form.checkValidity()) {
                form.reportValidity();
                return;
            }

            chkSetuju.checked = false;
            btnSetujuLanjut.disabled = true;
            modalSnk.show();
        }, true);

        btnSetujuLanjut.addEventListener('click', () => {
            if (!chkSetuju.checked) {
                return;
            }

            sudahSetujuSnk = true;
            if (inputSetujuSnk) {
                inputSetujuSnk.value = '1';
            }
            modalSnk.hide();

            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit();
            } else {
                form.submit();
            }
        });
    });
</script>
<?php include __DIR__ . '/../includes/footer.php'; ?>