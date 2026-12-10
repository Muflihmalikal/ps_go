<?php
require_once __DIR__ . '/config/koneksi.php';
require_once __DIR__ . '/includes/auth.php';

if (is_logged_in()) {
    header('Location: ' . user_home_path($_SESSION['user']['role'] ?? 'pelanggan'));
    exit;
}

$info = $_SESSION['reset_info'] ?? '';
$error = $_SESSION['reset_error'] ?? '';
$email = is_string($_SESSION['reset_email'] ?? null) ? $_SESSION['reset_email'] : '';
$email = mb_substr($email, 0, 100);
unset($_SESSION['reset_info'], $_SESSION['reset_error'], $_SESSION['reset_email']);
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Lupa Password - PS Rental</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light d-flex align-items-center min-vh-100">
    <main class="container" style="max-width: 440px">
        <section class="card border-0 shadow-sm rounded-4">
            <div class="card-body p-4">
                <h1 class="h4 fw-bold">Lupa password?</h1>
                <p class="text-muted">Masukkan email akun pelanggan. Jika terdaftar, kami akan mengirim tautan reset yang berlaku 15 menit.</p>
                <?php if ($info !== ''): ?>
                    <div class="alert alert-info" role="status"><?= e($info) ?></div>
                <?php endif; ?>
                <?php if ($error !== ''): ?>
                    <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
                <?php endif; ?>
                <form method="post" action="modules/auth/proses_lupa_password.php">
                    <?= csrf_field() ?>
                    <div class="mb-3">
                        <label class="form-label" for="email">Email</label>
                        <input class="form-control" id="email" name="email" type="email" maxlength="100" autocomplete="email" value="<?= e($email) ?>" <?= $email !== '' ? 'readonly' : '' ?> required>
                    </div>
                    <button class="btn btn-primary w-100" type="submit">Kirim tautan reset</button>
                </form>
                <p class="text-center mb-0 mt-3"><a href="login.php">Kembali ke login</a></p>
            </div>
        </section>
    </main>
</body>
</html>
