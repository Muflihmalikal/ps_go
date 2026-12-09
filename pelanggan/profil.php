<?php

require_once __DIR__ . '/../config/koneksi.php';
require_once __DIR__ . '/../includes/auth.php';

require_role(['pelanggan']);
$idUser = (int) (current_user()['id_user'] ?? 0);

const PROFIL_MIN_PASS       = 8;
const PROFIL_MAKS_PASS_BYTE = 72;
const PROFIL_PASS_UMUM = [
    '12345678', '123456789', '1234567890', '87654321', '11111111', '00000000',
    'password', 'password1', 'password123', 'qwertyui', 'qwerty123', 'abcd1234',
    'admin123', 'iloveyou', 'kucing123', 'rahasia123',
];

if (!function_exists('normalisasi_no_wa')) {
    function normalisasi_no_wa(string $input): ?string
    {
        $bersih = preg_replace('/[\s().-]+/', '', $input);
        if (!preg_match('/^\+?\d+$/', $bersih)) {
            return null;
        }
        $digit = ltrim($bersih, '+');
        if (str_starts_with($digit, '62')) {
            $digit = '0' . substr($digit, 2);
        } elseif (str_starts_with($digit, '8')) {
            $digit = '0' . $digit;
        }
        return preg_match('/^08[1-9]\d{7,10}$/', $digit) ? $digit : null;
    }
}

function validasi_password_baru(string $baru, string $konf, string $email): void
{
    if (strlen($baru) < PROFIL_MIN_PASS) {
        throw new InvalidArgumentException('Password baru minimal ' . PROFIL_MIN_PASS . ' karakter.');
    }
    if (strlen($baru) > PROFIL_MAKS_PASS_BYTE) {
        throw new InvalidArgumentException('Password baru terlalu panjang (maksimal ' . PROFIL_MAKS_PASS_BYTE . ' karakter).');
    }
    if ($baru !== $konf) {
        throw new InvalidArgumentException('Konfirmasi password baru tidak sama.');
    }
    $emailLower  = strtolower($email);
    $bagianEmail = (string) strstr($emailLower, '@', true);
    if (
        in_array(strtolower($baru), PROFIL_PASS_UMUM, true)
        || count(array_unique(str_split($baru))) === 1
        || strtolower($baru) === $emailLower
        || (strlen($bagianEmail) >= 5 && stripos($baru, $bagianEmail) !== false)
    ) {
        throw new InvalidArgumentException('Password terlalu mudah ditebak. Gunakan kombinasi yang lebih unik dan tidak memuat nama email Anda.');
    }
}

function profil_kembali(string $tab): void
{
    header('Location: profil.php' . ($tab !== 'data' ? '?tab=' . rawurlencode($tab) : ''));
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $ambil = static fn(string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    $aksi  = $ambil('action');
    $tab   = in_array($aksi, ['ubah_password', 'buat_password'], true) ? 'keamanan' : 'data';

    try {
        if (!verify_csrf_token()) {
            throw new InvalidArgumentException('Form sudah kedaluwarsa. Muat ulang halaman lalu coba lagi.');
        }

        if ($aksi === 'ubah_profil') {
            $nama      = trim((string) preg_replace('/\s+/u', ' ', $ambil('nama')));
            $noWaInput = trim($ambil('no_wa'));
            $_SESSION['old_profil'] = ['nama' => mb_substr($nama, 0, 100), 'no_wa' => mb_substr($noWaInput, 0, 20)];

            $panjang = mb_strlen($nama);
            if ($panjang < 2 || $panjang > 100 || !preg_match('/^[\p{L}\p{M}][\p{L}\p{M} .\'-]*$/u', $nama)) {
                throw new InvalidArgumentException('Nama hanya boleh berisi huruf, spasi, titik, apostrof, atau tanda hubung (2-100 karakter).');
            }
            $noWa = normalisasi_no_wa($noWaInput);
            if ($noWa === null) {
                throw new InvalidArgumentException('Nomor WhatsApp tidak valid. Gunakan nomor seluler Indonesia, contoh 081234567890.');
            }

            $pdo->prepare('UPDATE users SET nama = :n, no_wa = :w WHERE id_user = :id')
                ->execute(['n' => $nama, 'w' => $noWa, 'id' => $idUser]);
            $_SESSION['user']['nama']   = $nama;
            $_SESSION['user_name']      = $nama;
            $_SESSION['lengkapi_no_wa'] = false;
            unset($_SESSION['old_profil']);

            $kembaliSewa = (string) ($_SESSION['kembali_sewa'] ?? '');
            unset($_SESSION['kembali_sewa']);
            if ($kembaliSewa !== '' && str_starts_with($kembaliSewa, 'form_sewa.php?')) {
                header('Location: ' . $kembaliSewa);
                exit;
            }

            $_SESSION['info_profil'] = 'Data diri berhasil diperbarui.';

        } elseif ($aksi === 'buat_password') {
            $baru = $ambil('password_baru');
            $konf = $ambil('konfirmasi_password');

            $stmt = $pdo->prepare('SELECT password, email FROM users WHERE id_user = :id AND is_active');
            $stmt->execute(['id' => $idUser]);
            $akun = $stmt->fetch();
            if (!$akun) {
                throw new InvalidArgumentException('Akun tidak ditemukan atau tidak aktif.');
            }
            if (!empty($akun['password'])) {
                throw new InvalidArgumentException('Akun Anda sudah memiliki password. Gunakan form Ganti Password.');
            }

            validasi_password_baru($baru, $konf, (string) $akun['email']);

            $pdo->prepare('UPDATE users SET password = :p WHERE id_user = :id')
                ->execute(['p' => password_hash($baru, PASSWORD_DEFAULT), 'id' => $idUser]);

            try {
                $pdo->prepare("INSERT INTO audit_log (id_user, aksi, tabel, id_target, ip) VALUES (:u, 'buat_password', 'users', :t, :ip)")
                    ->execute(['u' => $idUser, 't' => (string) $idUser, 'ip' => client_ip()]);
            } catch (Throwable $e) {
                error_log('profil: gagal mencatat audit: ' . $e->getMessage());
            }

            session_regenerate_id(true);
            unset($_SESSION['csrf_token']);
            $_SESSION['info_profil'] = 'Password berhasil dibuat. Kini Anda dapat masuk menggunakan email & password maupun Google.';

        } elseif ($aksi === 'ubah_password') {
            $lama = $ambil('password_lama');
            $baru = $ambil('password_baru');
            $konf = $ambil('konfirmasi_password');

            $kAkun = 'profil:' . $idUser;
            $kIp   = 'profil-ip:' . client_ip();
            if (rate_limited($pdo, 'login', $kAkun, 5, 900) || rate_limited($pdo, 'login', $kIp, 20, 900)) {
                throw new InvalidArgumentException('Terlalu banyak percobaan. Coba lagi beberapa menit lagi.');
            }

            $stmt = $pdo->prepare('SELECT password, email FROM users WHERE id_user = :id AND is_active');
            $stmt->execute(['id' => $idUser]);
            $akun = $stmt->fetch();
            if (!$akun || empty($akun['password'])) {
                throw new InvalidArgumentException('Akun Anda belum memiliki password. Silakan buat password terlebih dahulu.');
            }
            if (!password_verify($lama, (string) $akun['password'])) {
                rate_limit_hit($pdo, 'login', $kAkun);
                rate_limit_hit($pdo, 'login', $kIp);
                throw new InvalidArgumentException('Password lama salah.');
            }

            validasi_password_baru($baru, $konf, (string) $akun['email']);

            if (password_verify($baru, (string) $akun['password'])) {
                throw new InvalidArgumentException('Password baru tidak boleh sama dengan password lama.');
            }

            $pdo->prepare('UPDATE users SET password = :p WHERE id_user = :id')
                ->execute(['p' => password_hash($baru, PASSWORD_DEFAULT), 'id' => $idUser]);
            rate_limit_reset($pdo, 'login', $kAkun);

            try {
                $pdo->prepare("INSERT INTO audit_log (id_user, aksi, tabel, id_target, ip) VALUES (:u, 'ganti_password', 'users', :t, :ip)")
                    ->execute(['u' => $idUser, 't' => (string) $idUser, 'ip' => client_ip()]);
            } catch (Throwable $e) {
                error_log('profil: gagal mencatat audit: ' . $e->getMessage());
            }

            session_regenerate_id(true);          // ID sesi baru setelah kredensial berubah
            unset($_SESSION['csrf_token']);
            $_SESSION['info_profil'] = 'Password berhasil diganti.';
        } else {
            throw new InvalidArgumentException('Aksi tidak dikenal.');
        }
    } catch (InvalidArgumentException $e) {
        $_SESSION['error_profil'] = $e->getMessage();
    } catch (Throwable $e) {
        error_log('profil gagal: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        $_SESSION['error_profil'] = 'Terjadi gangguan sistem. Silakan coba lagi.';
    }
    profil_kembali($tab);
}

$stmt = $pdo->prepare(
    "SELECT nama, email, no_wa, status_verifikasi, created_at, last_login_at,
            CASE WHEN password IS NOT NULL AND password <> '' THEN 1 ELSE 0 END AS punya_password,
            CASE WHEN google_id IS NOT NULL AND google_id <> '' THEN 1 ELSE 0 END AS terhubung_google
       FROM users
      WHERE id_user = :id"
);
$stmt->execute(['id' => $idUser]);
$akun = $stmt->fetch();
if (!$akun) {
    header('Location: ../logout.php');
    exit;
}

$punyaPassword   = (int) $akun['punya_password'] === 1;
$terhubungGoogle = (int) $akun['terhubung_google'] === 1;
$waKosong        = trim((string) ($akun['no_wa'] ?? '')) === '';

$stmt = $pdo->prepare(
    "SELECT COUNT(*) AS total,
            COUNT(*) FILTER (WHERE status_sewa IN ('menunggu', 'siap', 'aktif', 'diantar', 'sampai')) AS berjalan,
            COUNT(*) FILTER (WHERE status_sewa = 'selesai') AS selesai
       FROM penyewaan WHERE id_user = :id"
);
$stmt->execute(['id' => $idUser]);
$statistik = $stmt->fetch();

$info  = (string) ($_SESSION['info_profil'] ?? '');
$error = (string) ($_SESSION['error_profil'] ?? '');
$old   = is_array($_SESSION['old_profil'] ?? null) ? $_SESSION['old_profil'] : [];
unset($_SESSION['info_profil'], $_SESSION['error_profil'], $_SESSION['old_profil']);

$tabAktif   = ($_GET['tab'] ?? '') === 'keamanan' ? 'keamanan' : 'data';
$namaTampil = (string) ($old['nama'] ?? $akun['nama']);
$waTampil   = (string) ($old['no_wa'] ?? ($akun['no_wa'] ?? ''));
$lengkapiWa = (($_GET['lengkapi'] ?? '') === 'wa') && $waKosong;
$modeEdit   = $old !== [] || $lengkapiWa;

$inisial = '';
foreach (array_slice(preg_split('/\s+/u', trim((string) $akun['nama'])) ?: [], 0, 2) as $kata) {
    $inisial .= mb_strtoupper(mb_substr($kata, 0, 1));
}

$bulan = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
$tgl = static function (?string $s) use ($bulan): string {
    if ($s === null || $s === '') {
        return '-';
    }
    try {
        $d = (new DateTimeImmutable($s))->setTimezone(new DateTimeZone('Asia/Jakarta'));
    } catch (Exception $e) {
        return '-';
    }
    return $d->format('d') . ' ' . $bulan[(int) $d->format('n') - 1] . ' ' . $d->format('Y, H:i') . ' WIB';
};
$terverifikasi = $akun['status_verifikasi'] === 'verified';

$pageTitle = 'PS Rental - Profil';
include __DIR__ . '/../includes/header.php';
?>

<div class="app-card">
  <div class="mb-4">
    <small class="text-muted fw-bold d-block mb-1"><i class="bi bi-person-vcard-fill me-1"></i> MANAJEMEN AKUN</small>
    <h3 class="fw-bold text-dark mb-1">Profil Saya</h3>
    <p class="text-muted small mb-0">Kelola informasi data diri dan keamanan akun Anda.</p>
  </div>

  <?php if ($info !== ''): ?>
    <div class="alert alert-success d-flex gap-2" role="alert"><i class="bi bi-check-circle-fill"></i><div><?= e($info) ?></div></div>
  <?php endif; ?>
  <?php if ($error !== ''): ?>
    <div class="alert alert-danger d-flex gap-2" role="alert"><i class="bi bi-exclamation-triangle-fill"></i><div><?= e($error) ?></div></div>
  <?php endif; ?>

  <?php if ($waKosong): ?>
    <div class="alert alert-warning d-flex flex-column flex-sm-row align-items-sm-center justify-content-between gap-2" role="alert">
      <div class="d-flex gap-2 align-items-start">
        <i class="bi bi-whatsapp fs-5"></i>
        <div>
          <strong>Nomor WhatsApp belum diisi.</strong> Lengkapi nomor WhatsApp Anda untuk konfirmasi penyewaan dan pengantaran.
        </div>
      </div>
      <button type="button" id="btnLengkapiWa" class="btn btn-warning btn-sm fw-semibold rounded-pill px-3 text-nowrap">
        Lengkapi Sekarang
      </button>
    </div>
  <?php endif; ?>

  <div class="row g-4">
    <!-- KOLOM KIRI: ringkasan akun -->
    <div class="col-12 col-lg-4">
      <div class="card border shadow-sm rounded-4 h-100">
        <div class="card-body p-4 text-center">
          <div class="rounded-circle fw-bold d-flex align-items-center justify-content-center mx-auto mb-3 shadow-sm"
            style="width: 110px; height: 110px; flex-shrink: 0; background-color: #fff3cd; border: 4px solid #ffc107; color: #111827; font-size: 2.5rem;">
            <?= e($inisial !== '' ? $inisial : '?') ?>
          </div>
          <h5 class="fw-bold text-dark mb-1"><?= e($akun['nama']) ?></h5>
          <p class="text-muted small mb-3 text-break"><?= e($akun['email']) ?></p>

          <button type="button" id="btnUbahProfil" class="btn btn-primary px-4 py-2 rounded-pill fw-semibold mb-4 w-100">
            <i class="bi bi-pencil-square me-1"></i> Edit Profil
          </button>

          <div class="d-flex flex-column gap-2 mb-4">
            <?php if ($terverifikasi): ?>
              <span class="badge bg-success-subtle text-success border border-success-subtle rounded-pill px-3 py-2 w-100 text-start d-block">
                <i class="bi bi-patch-check-fill me-1"></i> Akun Terverifikasi
              </span>
            <?php else: ?>
              <span class="badge bg-secondary-subtle text-secondary border rounded-pill px-3 py-2 w-100 text-start d-block">
                <i class="bi bi-patch-question me-1"></i> Akun Belum Terverifikasi
              </span>
            <?php endif; ?>

            <?php if ($terhubungGoogle): ?>
              <span class="badge bg-primary-subtle text-primary border border-primary-subtle rounded-pill px-3 py-2 w-100 text-start d-block">
                <i class="bi bi-google me-1"></i> Terhubung dengan Google
              </span>
            <?php endif; ?>
          </div>

          <hr class="text-muted opacity-25">

          <div class="d-flex justify-content-between align-items-center text-start small mb-3">
            <span class="text-muted fw-semibold">Nomor WhatsApp</span>
            <?php if ($waKosong): ?>
              <span class="fw-semibold text-warning-emphasis">Belum diisi</span>
            <?php else: ?>
              <span class="fw-bold text-dark"><?= e($akun['no_wa']) ?></span>
            <?php endif; ?>
          </div>
          <div class="d-flex justify-content-between align-items-center text-start small mb-3">
            <span class="text-muted fw-semibold">Total Pesanan</span>
            <span class="fw-bold text-dark"><?= (int) $statistik['total'] ?> Transaksi</span>
          </div>
          <div class="d-flex justify-content-between align-items-center text-start small mb-3">
            <span class="text-muted fw-semibold">Sedang Berlangsung</span>
            <span class="fw-bold text-dark"><?= (int) $statistik['berjalan'] ?></span>
          </div>
          <div class="d-flex justify-content-between align-items-center text-start small mb-3">
            <span class="text-muted fw-semibold">Selesai</span>
            <span class="fw-bold text-dark"><?= (int) $statistik['selesai'] ?></span>
          </div>
          <div class="d-flex justify-content-between align-items-center text-start small mb-3">
            <span class="text-muted fw-semibold">Anggota sejak</span>
            <span class="fw-bold text-dark"><?= e($tgl($akun['created_at'])) ?></span>
          </div>
          <div class="d-flex justify-content-between align-items-center text-start small">
            <span class="text-muted fw-semibold">Login terakhir</span>
            <span class="fw-bold text-dark"><?= e($tgl($akun['last_login_at'])) ?></span>
          </div>
        </div>
      </div>
    </div>

    <!-- KOLOM KANAN: tab -->
    <div class="col-12 col-lg-8">
      <div class="card border shadow-sm rounded-4 h-100">
        <div class="card-body p-3 p-md-4">
          <ul class="nav nav-tabs mb-4" id="profilTabs" role="tablist">
            <li class="nav-item" role="presentation">
              <button class="nav-link fw-semibold <?= $tabAktif === 'data' ? 'active' : 'text-muted' ?>" id="data-diri-tab" data-bs-toggle="tab"
                data-bs-target="#data-diri" type="button" role="tab">Data Diri</button>
            </li>
            <li class="nav-item" role="presentation">
              <button class="nav-link fw-semibold <?= $tabAktif === 'keamanan' ? 'active' : 'text-muted' ?>" id="keamanan-tab" data-bs-toggle="tab"
                data-bs-target="#keamanan" type="button" role="tab">Keamanan</button>
            </li>
          </ul>

          <div class="tab-content" id="profilTabsContent">
            <!-- Data diri -->
            <div class="tab-pane fade <?= $tabAktif === 'data' ? 'show active' : '' ?>" id="data-diri" role="tabpanel">
              <form method="post" action="profil.php" id="formProfil" data-edit="<?= $modeEdit ? '1' : '0' ?>" data-fokus="<?= $lengkapiWa ? 'pWa' : '' ?>" autocomplete="off">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="ubah_profil">
                <div class="row g-3 mb-3">
                  <div class="col-12 col-sm-6">
                    <label class="form-label small fw-bold text-muted" for="pNama"><i class="bi bi-person-fill text-primary me-1"></i> Nama Lengkap</label>
                    <input type="text" id="pNama" name="nama" class="form-control form-readonly input-profil" maxlength="100"
                      value="<?= e($namaTampil) ?>" data-awal="<?= e($akun['nama']) ?>" readonly required>
                  </div>
                  <div class="col-12 col-sm-6">
                    <label class="form-label small fw-bold text-muted" for="pEmail"><i class="bi bi-envelope-fill text-primary me-1"></i> Alamat Email</label>
                    <input type="email" id="pEmail" class="form-control form-readonly" value="<?= e($akun['email']) ?>" readonly tabindex="-1">
                    <small class="text-muted">Email dipakai untuk login dan tidak dapat diubah dari sini.</small>
                  </div>
                </div>
                <div class="row g-3 mb-4">
                  <div class="col-12 col-sm-6">
                    <label class="form-label small fw-bold text-muted" for="pWa"><i class="bi bi-telephone-fill text-primary me-1"></i> Nomor WhatsApp</label>
                    <input type="tel" id="pWa" name="no_wa" class="form-control form-readonly input-profil" maxlength="20" inputmode="tel"
                      placeholder="081234567890" value="<?= e($waTampil) ?>" data-awal="<?= e((string) ($akun['no_wa'] ?? '')) ?>" readonly required>
                  </div>
                </div>

                <div class="action-buttons d-none justify-content-end gap-2 mt-4" id="aksiProfil">
                  <button type="button" id="btnBatalProfil" class="btn btn-light border px-4 rounded-pill fw-semibold text-muted w-100 w-sm-auto">Batal</button>
                  <button type="submit" class="btn btn-primary px-4 rounded-pill fw-semibold shadow-sm w-100 w-sm-auto">Simpan Perubahan</button>
                </div>
              </form>
            </div>

            <!-- Keamanan -->
            <div class="tab-pane fade <?= $tabAktif === 'keamanan' ? 'show active' : '' ?>" id="keamanan" role="tabpanel">
              <?php if (!$punyaPassword): ?>
                <!-- Akun Google yang belum memiliki password lokal -->
                <div class="alert alert-info d-flex gap-2 small mb-4" role="status">
                  <i class="bi bi-info-circle-fill fs-6"></i>
                  <div>
                    Akun Anda saat ini masuk menggunakan <strong>Google</strong> dan belum memiliki password lokal.
                    Buat password di bawah ini jika Anda ingin bisa masuk secara manual menggunakan email dan password.
                  </div>
                </div>

                <form method="post" action="profil.php" autocomplete="off">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="buat_password">
                  <h6 class="fw-bold text-dark mb-3"><i class="bi bi-key-fill text-primary me-2"></i> Buat Password</h6>
                  <div class="row g-3 mb-4">
                    <div class="col-12 col-sm-6">
                      <label class="form-label small fw-bold text-muted" for="pBaru">Password baru</label>
                      <div class="input-group">
                        <input type="password" id="pBaru" name="password_baru" class="form-control" minlength="8" maxlength="72" autocomplete="new-password" required>
                        <button class="btn btn-outline-secondary toggle-password" type="button" data-target="pBaru" aria-label="Tampilkan password">
                          <i class="bi bi-eye"></i>
                        </button>
                      </div>
                      <small class="text-muted">8-72 karakter. Hindari password umum dan nama email Anda.</small>
                    </div>
                    <div class="col-12 col-sm-6">
                      <label class="form-label small fw-bold text-muted" for="pKonf">Ulangi password baru</label>
                      <div class="input-group">
                        <input type="password" id="pKonf" name="konfirmasi_password" class="form-control" minlength="8" maxlength="72" autocomplete="new-password" required>
                        <button class="btn btn-outline-secondary toggle-password" type="button" data-target="pKonf" aria-label="Tampilkan konfirmasi password">
                          <i class="bi bi-eye"></i>
                        </button>
                      </div>
                    </div>
                  </div>
                  <div class="d-flex justify-content-end">
                    <button type="submit" class="btn btn-primary px-4 rounded-pill fw-semibold shadow-sm w-100 w-sm-auto">Buat Password</button>
                  </div>
                </form>
              <?php else: ?>
                <!-- Akun yang sudah memiliki password -->
                <form method="post" action="profil.php" autocomplete="off">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="ubah_password">
                  <h6 class="fw-bold text-dark mb-3"><i class="bi bi-shield-lock-fill text-primary me-2"></i> Ganti Password</h6>
                  <div class="mb-3">
                    <label class="form-label small fw-bold text-muted" for="pLama">Password lama</label>
                    <div class="input-group">
                      <input type="password" id="pLama" name="password_lama" class="form-control" autocomplete="current-password" required>
                      <button class="btn btn-outline-secondary toggle-password" type="button" data-target="pLama" aria-label="Tampilkan password lama">
                        <i class="bi bi-eye"></i>
                      </button>
                    </div>
                  </div>
                  <div class="row g-3 mb-4">
                    <div class="col-12 col-sm-6">
                      <label class="form-label small fw-bold text-muted" for="pBaru">Password baru</label>
                      <div class="input-group">
                        <input type="password" id="pBaru" name="password_baru" class="form-control" minlength="8" maxlength="72" autocomplete="new-password" required>
                        <button class="btn btn-outline-secondary toggle-password" type="button" data-target="pBaru" aria-label="Tampilkan password baru">
                          <i class="bi bi-eye"></i>
                        </button>
                      </div>
                      <small class="text-muted">8-72 karakter. Hindari password umum dan nama email Anda.</small>
                    </div>
                    <div class="col-12 col-sm-6">
                      <label class="form-label small fw-bold text-muted" for="pKonf">Ulangi password baru</label>
                      <div class="input-group">
                        <input type="password" id="pKonf" name="konfirmasi_password" class="form-control" minlength="8" maxlength="72" autocomplete="new-password" required>
                        <button class="btn btn-outline-secondary toggle-password" type="button" data-target="pKonf" aria-label="Tampilkan konfirmasi password">
                          <i class="bi bi-eye"></i>
                        </button>
                      </div>
                    </div>
                  </div>
                  <div class="d-flex justify-content-end">
                    <button type="submit" class="btn btn-primary px-4 rounded-pill fw-semibold shadow-sm w-100 w-sm-auto">Simpan Password</button>
                  </div>
                </form>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

<script>
  document.addEventListener('DOMContentLoaded', () => {
    const $ = (id) => document.getElementById(id);
    const form = $('formProfil');
    const kolom = form.querySelectorAll('.input-profil');

    function mode(edit, fokusEl = null) {
      kolom.forEach((el) => {
        el.readOnly = !edit;
        el.classList.toggle('form-readonly', !edit);
      });
      $('aksiProfil').classList.toggle('d-none', !edit);
      $('aksiProfil').classList.toggle('d-flex', edit);
      $('btnUbahProfil').classList.toggle('d-none', edit);
      if (edit) (fokusEl || kolom[0]).focus();
    }

    function bukaTabDataDanEdit(fokusEl = null) {
      const tabData = document.getElementById('data-diri-tab');
      if (tabData && window.bootstrap) bootstrap.Tab.getOrCreateInstance(tabData).show();
      mode(true, fokusEl);
    }

    $('btnUbahProfil').addEventListener('click', () => bukaTabDataDanEdit());

    const btnLengkapiWa = $('btnLengkapiWa');
    if (btnLengkapiWa) {
      btnLengkapiWa.addEventListener('click', () => bukaTabDataDanEdit($('pWa')));
    }

    $('btnBatalProfil').addEventListener('click', () => {
      kolom.forEach((el) => { el.value = el.dataset.awal; });
      mode(false);
    });
    if (form.dataset.edit === '1') {
      const targetFokus = form.dataset.fokus ? $(form.dataset.fokus) : null;
      mode(true, targetFokus);
    }

    document.querySelectorAll('.toggle-password').forEach((btn) => {
      btn.addEventListener('click', () => {
        const input = document.getElementById(btn.dataset.target);
        const icon = btn.querySelector('i');
        const isHidden = input.type === 'password';
        input.type = isHidden ? 'text' : 'password';
        icon.classList.toggle('bi-eye', !isHidden);
        icon.classList.toggle('bi-eye-slash', isHidden);
        btn.setAttribute('aria-label', isHidden ? 'Sembunyikan password' : 'Tampilkan password');
      });
    });
  });
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>