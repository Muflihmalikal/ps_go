<?php

use PHPMailer\PHPMailer\PHPMailer;

function password_reset_mailer_is_configured(): bool
{
    foreach (['MAIL_USERNAME', 'MAIL_PASSWORD', 'MAIL_FROM_ADDRESS', 'APP_URL'] as $name) {
        if (trim((string) getenv($name)) === '') {
            return false;
        }
    }

    if (!is_file(__DIR__ . '/../vendor/autoload.php')) {
        return false;
    }

    try {
        password_reset_app_url();
    } catch (RuntimeException $e) {
        return false;
    }

    return filter_var(trim((string) getenv('MAIL_FROM_ADDRESS')), FILTER_VALIDATE_EMAIL) !== false;
}

function password_reset_app_url(): string
{
    $url = trim((string) getenv('APP_URL'));
    $parts = parse_url($url);
    $environment = getenv('APP_ENV') ?: 'production';

    if (
        $parts === false
        || empty($parts['host'])
        || !in_array($parts['scheme'] ?? '', ['https', 'http'], true)
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['query'])
        || isset($parts['fragment'])
        || (($parts['scheme'] ?? '') !== 'https' && $environment !== 'local')
    ) {
        throw new RuntimeException('APP_URL harus berupa URL aplikasi yang valid dan menggunakan HTTPS di production.');
    }

    return rtrim($url, '/');
}

function kirim_email_reset_password(string $email, string $nama, string $urlReset): void
{
    if (!password_reset_mailer_is_configured()) {
        throw new RuntimeException('Konfigurasi email reset password belum lengkap.');
    }

    require_once __DIR__ . '/../vendor/autoload.php';

    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = trim((string) (getenv('MAIL_HOST') ?: 'smtp.gmail.com'));
    $mail->SMTPAuth = true;
    $mail->Username = trim((string) getenv('MAIL_USERNAME'));
    $mail->Password = trim((string) getenv('MAIL_PASSWORD'));
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port = (int) (getenv('MAIL_PORT') ?: 587);
    $mail->Timeout = 10;
    $mail->CharSet = 'UTF-8';
    $mail->setFrom(
        trim((string) getenv('MAIL_FROM_ADDRESS')),
        trim((string) (getenv('MAIL_FROM_NAME') ?: 'PS Rental'))
    );
    $mail->addAddress($email, $nama);
    $mail->isHTML(true);
    $mail->Subject = 'Reset password PS Rental';

    $namaAman = htmlspecialchars($nama !== '' ? $nama : 'Pelanggan', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $urlAman = htmlspecialchars($urlReset, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $mail->Body = '<p>Halo ' . $namaAman . ',</p>'
        . '<p>Gunakan tautan berikut untuk membuat password baru. Tautan berlaku selama 15 menit dan hanya dapat digunakan sekali.</p>'
        . '<p><a href="' . $urlAman . '">Reset password</a></p>'
        . '<p>Jika Anda tidak meminta reset password, abaikan email ini.</p>';
    $mail->AltBody = "Halo " . ($nama !== '' ? $nama : 'Pelanggan') . ",\n\n"
        . "Buka tautan berikut untuk membuat password baru. Tautan berlaku selama 15 menit dan hanya dapat digunakan sekali:\n"
        . $urlReset . "\n\nJika Anda tidak meminta reset password, abaikan email ini.";
    $mail->send();
}
