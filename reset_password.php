<?php
require_once __DIR__ . '/config/koneksi.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/password_policy.php';

if (is_logged_in()) {
    header('Location: ' . user_home_path($_SESSION['user']['role'] ?? 'pelanggan'));
    exit;
}

header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');

$token = is_string($_POST['token'] ?? null)
    ? $_POST['token']
    : (is_string($_GET['token'] ?? null) ? $_GET['token'] : '');
$error = '';
$tokenValid = false;
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'POST') {
    if (!verify_csrf_token()) {
        $error = 'Form sudah kedaluwarsa. Muat ulang halaman lalu coba lagi.';
    } elseif (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        $error = 'Tautan reset tidak valid atau sudah kedaluwarsa. Minta tautan baru.';
    } else {
        try {
            $pdo->beginTransaction();
            $query = $pdo->prepare(
                "SELECT t.id_user, u.email, u.password
                   FROM password_reset_tokens t
                   JOIN users u ON u.id_user = t.id_user
                  WHERE t.token_hash = :hash
                    AND t.used_at IS NULL
                    AND t.expires_at > now()
                    AND u.role = 'pelanggan'
                    AND u.is_active = TRUE
                  FOR UPDATE OF t"
            );
            $query->execute(['hash' => hash('sha256', $token)]);
            $account = $query->fetch();

            if (!$account) {
                throw new InvalidArgumentException('Tautan reset tidak valid atau sudah kedaluwarsa. Minta tautan baru.');
            }
            $tokenValid = true;

            $newPassword = is_string($_POST['password_baru'] ?? null) ? $_POST['password_baru'] : '';
            $confirmation = is_string($_POST['konfirmasi_password'] ?? null) ? $_POST['konfirmasi_password'] : '';
            validasi_password_baru($newPassword, $confirmation, (string) $account['email']);
            if (!empty($account['password']) && password_verify($newPassword, (string) $account['password'])) {
                throw new InvalidArgumentException('Password baru tidak boleh sama dengan password sebelumnya.');
            }

            $pdo->prepare(
                'UPDATE users
                    SET password = :password, auth_version = auth_version + 1, updated_at = now()
                  WHERE id_user = :id'
            )
                ->execute([
                    'password' => password_hash($newPassword, PASSWORD_DEFAULT),
                    'id' => (int) $account['id_user'],
                ]);
            $pdo->prepare(
                'UPDATE password_reset_tokens SET used_at = now()
                  WHERE id_user = :id AND used_at IS NULL'
            )->execute(['id' => (int) $account['id_user']]);
            $pdo->commit();

            try {
                $pdo->prepare(
                    "INSERT INTO audit_log (id_user, aksi, tabel, id_target, ip)
                     VALUES (:user, 'reset_password', 'users', :target, :ip)"
                )->execute([
                    'user' => (int) $account['id_user'],
                    'target' => (string) $account['id_user'],
                    'ip' => client_ip(),
                ]);
            } catch (Throwable $e) {
                error_log('Gagal mencatat audit reset password: ' . $e->getMessage());
            }

            session_regenerate_id(true);
            unset($_SESSION['csrf_token']);
            header('Location: login.php?password_reset=1');
            exit;
        } catch (InvalidArgumentException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e->getMessage();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Reset password gagal: ' . $e->getMessage());
            $error = 'Terjadi gangguan sistem. Silakan coba lagi.';
        }
    }
}

if (!$tokenValid && preg_match('/^[a-f0-9]{64}$/', $token)) {
    $check = $pdo->prepare(
        "SELECT 1
           FROM password_reset_tokens t
           JOIN users u ON u.id_user = t.id_user
          WHERE t.token_hash = :hash
            AND t.used_at IS NULL
            AND t.expires_at > now()
            AND u.role = 'pelanggan'
            AND u.is_active = TRUE"
    );
    $check->execute(['hash' => hash('sha256', $token)]);
    $tokenValid = (bool) $check->fetchColumn();
}

if (!$tokenValid && $error === '') {
    $error = 'Tautan reset tidak valid atau sudah kedaluwarsa. Minta tautan baru.';
}
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Reset Password - PS Rental</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
</head>
<body class="bg-light d-flex align-items-center min-vh-100">
    <main class="container" style="max-width: 440px">
        <section class="card border-0 shadow-sm rounded-4">
            <div class="card-body p-4">
                <h1 class="h4 fw-bold">Buat password baru</h1>
                <?php if ($error !== ''): ?>
                    <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
                <?php endif; ?>
                <?php if ($tokenValid): ?>
                    <form method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="token" value="<?= e($token) ?>">
                        <div class="mb-3">
                            <label class="form-label" for="password_baru">Password baru</label>
                            <div class="input-group">
                                <input class="form-control" id="password_baru" name="password_baru" type="password" minlength="<?= PROFIL_MIN_PASS ?>" maxlength="<?= PROFIL_MAKS_PASS_BYTE ?>" autocomplete="new-password" required>
                                <button class="btn btn-outline-secondary toggle-password" type="button" data-target="password_baru" aria-label="Tampilkan password baru">
                                    <i class="bi bi-eye"></i>
                                </button>
                            </div>
                            <div class="form-text">Minimal 8 karakter. Hindari password umum atau nama email.</div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="konfirmasi_password">Konfirmasi password</label>
                            <div class="input-group">
                                <input class="form-control" id="konfirmasi_password" name="konfirmasi_password" type="password" minlength="<?= PROFIL_MIN_PASS ?>" maxlength="<?= PROFIL_MAKS_PASS_BYTE ?>" autocomplete="new-password" required>
                                <button class="btn btn-outline-secondary toggle-password" type="button" data-target="konfirmasi_password" aria-label="Tampilkan konfirmasi password">
                                    <i class="bi bi-eye"></i>
                                </button>
                            </div>
                        </div>
                        <button class="btn btn-primary w-100" type="submit">Simpan password baru</button>
                    </form>
                <?php else: ?>
                    <p class="mb-0"><a href="lupa_password.php">Minta tautan reset baru</a></p>
                <?php endif; ?>
                <p class="text-center mb-0 mt-3"><a href="login.php">Kembali ke login</a></p>
            </div>
        </section>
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
