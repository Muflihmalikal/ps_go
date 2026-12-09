<?php
require_once __DIR__ . '/config/koneksi.php';
require_once __DIR__ . '/includes/auth.php';

if (is_logged_in()) {
    header('Location: ' . user_home_path($_SESSION['user']['role'] ?? 'pelanggan'));
    exit;
}

$error = $_SESSION['error'] ?? '';
$oldInput = $_SESSION['old_input'] ?? ['nama' => '', 'email' => '', 'no_wa' => ''];
unset($_SESSION['error'], $_SESSION['old_input']);

$nama = $oldInput['nama'] ?? '';
$email = $oldInput['email'] ?? '';
$noWa = $oldInput['no_wa'] ?? '';
?>
<!doctype html>
<html lang="id">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Daftar - PS Rental</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet" />
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" />
    <style>
        body {
            min-height: 100vh;
            display: grid;
            place-items: center;
            background: linear-gradient(135deg, #eef5ff 0%, #f8f9ff 45%, #f2f4f8 100%);
            font-family: Arial, sans-serif;
            padding: 1rem;
        }

        .register-card {
            width: min(100%, 480px);
            border-radius: 24px;
            background: #fff;
            box-shadow: 0 24px 50px rgba(15, 23, 42, 0.12);
            padding: 2rem;
        }

        .brand-badge {
            width: 72px;
            height: 72px;
            border-radius: 20px;
            background: linear-gradient(135deg, #0d6efd, #3b82f6);
            color: #fff;
            display: grid;
            place-items: center;
            font-size: 2rem;
            margin: 0 auto 1rem;
        }

        .btn-google {
            background: #fff;
            border: 1px solid #dadce0;
            color: #3c4043;
            transition: background-color 0.2s, box-shadow 0.2s;
        }

        .btn-google:hover {
            background: #f8f9fa;
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.08);
            color: #202124;
        }

        .divider {
            display: flex;
            align-items: center;
            text-align: center;
            color: #6c757d;
            font-size: 0.875rem;
        }

        .divider::before,
        .divider::after {
            content: '';
            flex: 1;
            border-bottom: 1px solid #dee2e6;
        }

        .divider:not(:empty)::before {
            margin-right: 0.75rem;
        }

        .divider:not(:empty)::after {
            margin-left: 0.75rem;
        }
    </style>
</head>

<body>
    <main class="register-card">
        <div class="brand-badge"><i class="bi bi-controller"></i></div>
        <div class="text-center mb-4">
            <h3 class="fw-bold text-dark mb-1">Buat Akun PS Rental</h3>
            <p class="text-muted mb-0">Daftar sebagai pelanggan untuk mulai menyewa.</p>
        </div>

        <?php if ($error !== ''): ?>
            <div class="alert alert-danger" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>

        <a href="modules/auth/google_login.php" class="btn btn-google w-100 py-2 fw-semibold rounded-3 d-flex align-items-center justify-content-center gap-2 mb-3">
            <svg width="18" height="18" viewBox="0 0 48 48" aria-hidden="true">
                <path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/>
                <path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/>
                <path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/>
                <path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/>
            </svg>
            <span>Daftar Cepat dengan Google</span>
        </a>

        <div class="divider my-3">atau daftar manual</div>

        <form method="POST" action="modules/auth/proses_register.php" autocomplete="on">
            <?= csrf_field() ?>
            <div class="mb-3">
                <label for="nama" class="form-label fw-semibold">Nama lengkap</label>
                <input type="text" class="form-control" id="nama" name="nama" maxlength="100" value="<?= htmlspecialchars($nama, ENT_QUOTES, 'UTF-8') ?>" autocomplete="name" required />
            </div>
            <div class="mb-3">
                <label for="email" class="form-label fw-semibold">Email</label>
                <input type="email" class="form-control" id="email" name="email" maxlength="100" value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>" autocomplete="email" required />
            </div>
            <div class="mb-3">
                <label for="no_wa" class="form-label fw-semibold">Nomor WhatsApp</label>
                <input type="tel" class="form-control" id="no_wa" name="no_wa" maxlength="20" inputmode="tel" placeholder="081234567890" value="<?= htmlspecialchars($noWa, ENT_QUOTES, 'UTF-8') ?>" autocomplete="tel" required />
            </div>
            <div class="mb-3">
                <label for="password" class="form-label fw-semibold">Password</label>
                <div class="input-group">
                    <input type="password" class="form-control" id="password" name="password" minlength="8" maxlength="72" autocomplete="new-password" required />
                    <button class="btn btn-outline-secondary toggle-password" type="button" data-target="password" aria-label="Tampilkan password">
                        <i class="bi bi-eye"></i>
                    </button>
                </div>
                <div class="form-text">8-72 karakter. Hindari password umum seperti 12345678.</div>
            </div>
            <div class="mb-4">
                <label for="konfirmasi_password" class="form-label fw-semibold">Konfirmasi password</label>
                <div class="input-group">
                    <input type="password" class="form-control" id="konfirmasi_password" name="konfirmasi_password" minlength="8" autocomplete="new-password" required />
                    <button class="btn btn-outline-secondary toggle-password" type="button" data-target="konfirmasi_password" aria-label="Tampilkan konfirmasi password">
                        <i class="bi bi-eye"></i>
                    </button>
                </div>
            </div>
            <button type="submit" class="btn btn-primary w-100 py-2 fw-semibold rounded-3">
                <i class="bi bi-person-plus me-2"></i> Daftar
            </button>
        </form>
        <p class="text-center text-muted mt-4 mb-0">
            Sudah punya akun? <a href="login.php" class="fw-semibold text-decoration-none">Masuk</a>
        </p>
    </main>

    <script>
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
    </script>
</body>

</html>