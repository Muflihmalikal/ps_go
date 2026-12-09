<?php
require_once __DIR__ . '/../../config/koneksi.php';
require_once __DIR__ . '/../../includes/auth.php';

if (is_logged_in()) {
    header('Location: ' . user_home_path($_SESSION['user']['role'] ?? 'pelanggan'));
    exit;
}

$clientId    = trim((string) getenv('GOOGLE_CLIENT_ID'));
$redirectUri = trim((string) getenv('GOOGLE_REDIRECT_URI'));

if ($clientId === '' || $redirectUri === '') {
    error_log('Google OAuth belum dikonfigurasi di .env');
    $_SESSION['error'] = 'Login Google belum tersedia saat ini.';
    header('Location: ../../login.php');
    exit;
}

$kIp = 'ip:' . client_ip();
if (rate_limited($pdo, 'google_oauth', $kIp, 20, 900, false)) {
    $_SESSION['error'] = 'Terlalu banyak percobaan. Silakan coba beberapa menit lagi.';
    header('Location: ../../login.php');
    exit;
}
rate_limit_hit($pdo, 'google_oauth', $kIp, true);

$state        = bin2hex(random_bytes(32));
$codeVerifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
$codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

$_SESSION['google_oauth_state']    = $state;
$_SESSION['google_oauth_verifier'] = $codeVerifier;
$_SESSION['google_oauth_time']     = time();

$params = http_build_query([
    'client_id'             => $clientId,
    'redirect_uri'          => $redirectUri,
    'response_type'         => 'code',
    'scope'                 => 'openid email profile',
    'state'                 => $state,
    'code_challenge'        => $codeChallenge,
    'code_challenge_method' => 'S256',
    'prompt'                => 'select_account',
]);

header('Location: https://accounts.google.com/o/oauth2/v2/auth?' . $params);
exit;