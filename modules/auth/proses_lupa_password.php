<?php
require_once __DIR__ . '/../../config/koneksi.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/password_reset_mailer.php';

function lupa_password_kembali(string $key, string $message, ?string $email = null): void
{
    $_SESSION[$key] = $message;
    if ($email !== null) {
        $_SESSION['reset_email'] = mb_substr($email, 0, 100);
    }
    header('Location: ../../lupa_password.php');
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: ../../lupa_password.php');
    exit;
}

if (is_logged_in()) {
    header('Location: ' . user_home_path($_SESSION['user']['role'] ?? 'pelanggan'));
    exit;
}

$email = is_string($_POST['email'] ?? null) ? strtolower(trim($_POST['email'])) : '';

if (!verify_csrf_token()) {
    lupa_password_kembali('reset_error', 'Form sudah kedaluwarsa. Muat ulang halaman lalu coba lagi.', $email);
}

if (!password_reset_mailer_is_configured()) {
    lupa_password_kembali('reset_error', 'Layanan reset password belum dikonfigurasi. Silakan hubungi pengelola.', $email);
}

$ipKey = 'ip:' . client_ip();
$emailKey = 'email:' . $email;
$dibatasi = rate_limited($pdo, 'password_reset', $ipKey, 10, 3600, false)
    || rate_limited($pdo, 'password_reset', $emailKey, 3, 3600, false);

if (!$dibatasi) {
    rate_limit_hit($pdo, 'password_reset', $ipKey, false);
    rate_limit_hit($pdo, 'password_reset', $emailKey, false);

    if (strlen($email) <= 100 && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        try {
            $token = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $token);
            $pdo->beginTransaction();
            $userQuery = $pdo->prepare(
                "SELECT id_user, nama, email
                   FROM users
                  WHERE lower(email) = :email AND role = 'pelanggan' AND is_active = TRUE
                  FOR UPDATE"
            );
            $userQuery->execute(['email' => $email]);
            $user = $userQuery->fetch();

            if ($user) {
                $pdo->prepare('DELETE FROM password_reset_tokens WHERE expires_at <= now()')
                    ->execute();
                $pdo->prepare('DELETE FROM password_reset_tokens WHERE id_user = :id')
                    ->execute(['id' => (int) $user['id_user']]);
                $pdo->prepare(
                    'INSERT INTO password_reset_tokens (id_user, token_hash, expires_at)
                     VALUES (:user, :hash, now() + interval \'15 minutes\')'
                )->execute(['user' => (int) $user['id_user'], 'hash' => $tokenHash]);
            }
            $pdo->commit();

            if ($user) {
                try {
                    $resetUrl = password_reset_app_url() . '/reset_password.php?token=' . rawurlencode($token);
                    kirim_email_reset_password((string) $user['email'], (string) $user['nama'], $resetUrl);
                } catch (Throwable $e) {
                    try {
                        $pdo->prepare('DELETE FROM password_reset_tokens WHERE token_hash = :hash')
                            ->execute(['hash' => $tokenHash]);
                    } catch (Throwable $cleanupError) {
                        error_log('Gagal membatalkan token reset yang emailnya tidak terkirim: ' . $cleanupError->getMessage());
                    }
                    error_log('Pengiriman email reset password gagal: ' . $e->getMessage());
                }
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Permintaan reset password gagal: ' . $e->getMessage());
        }
    }
}

lupa_password_kembali(
    'reset_info',
    'Jika email tersebut terdaftar sebagai akun pelanggan dan layanan email tersedia, tautan reset akan dikirim.',
    $email
);
