<?php
require_once __DIR__ . '/../../config/koneksi.php';
require_once __DIR__ . '/../../includes/auth.php';

function google_gagal(string $pesan): void
{
    unset(
        $_SESSION['google_oauth_state'],
        $_SESSION['google_oauth_verifier'],
        $_SESSION['google_oauth_time']
    );
    $_SESSION['error'] = $pesan;
    header('Location: ../../login.php');
    exit;
}

function curl_json(string $url, ?array $postData = null, array $headers = []): ?array
{
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER     => $headers,
    ];
    if ($postData !== null) {
        $opts[CURLOPT_POST]       = true;
        $opts[CURLOPT_POSTFIELDS] = http_build_query($postData);
    }
    curl_setopt_array($ch, $opts);
    $raw  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false || $code < 200 || $code >= 300) {
        return null;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

if (!empty($_GET['error'])) {
    google_gagal('Login dengan Google dibatalkan.');
}

$code          = is_string($_GET['code'] ?? null) ? $_GET['code'] : '';
$state         = is_string($_GET['state'] ?? null) ? $_GET['state'] : '';
$savedState    = $_SESSION['google_oauth_state'] ?? '';
$codeVerifier  = $_SESSION['google_oauth_verifier'] ?? '';
$oauthTime     = (int) ($_SESSION['google_oauth_time'] ?? 0);

if (
    $code === '' || $state === '' || $savedState === '' || $codeVerifier === ''
    || !hash_equals($savedState, $state)
    || (time() - $oauthTime) > 600
) {
    google_gagal('Sesi autentikasi Google tidak valid atau kedaluwarsa. Silakan ulangi.');
}

unset(
    $_SESSION['google_oauth_state'],
    $_SESSION['google_oauth_verifier'],
    $_SESSION['google_oauth_time']
);

$tokenResp = curl_json('https://oauth2.googleapis.com/token', [
    'code'          => $code,
    'client_id'     => trim((string) getenv('GOOGLE_CLIENT_ID')),
    'client_secret' => trim((string) getenv('GOOGLE_CLIENT_SECRET')),
    'redirect_uri'  => trim((string) getenv('GOOGLE_REDIRECT_URI')),
    'grant_type'    => 'authorization_code',
    'code_verifier' => $codeVerifier,
]);

if (empty($tokenResp['access_token'])) {
    error_log('Google OAuth gagal menukar token.');
    google_gagal('Gagal memverifikasi akun Google. Silakan coba lagi.');
}

$profile = curl_json(
    'https://openidconnect.googleapis.com/v1/userinfo',
    null,
    ['Authorization: Bearer ' . $tokenResp['access_token']]
);

$googleId      = (string) ($profile['sub'] ?? '');
$email         = strtolower(trim((string) ($profile['email'] ?? '')));
$emailVerified = (bool) ($profile['email_verified'] ?? false);
$nama          = trim((string) ($profile['name'] ?? ''));

if ($googleId === '' || $email === '' || !$emailVerified) {
    google_gagal('Akun Google Anda tidak memiliki email yang terverifikasi.');
}

if ($nama === '') {
    $nama = strstr($email, '@', true) ?: 'Pelanggan';
}
$nama = mb_substr($nama, 0, 100);

try {
    $stmt = $pdo->prepare(
        'SELECT id_user, nama, email, google_id, no_wa, role, id_cabang, status_verifikasi, auth_version,
                CASE WHEN is_active THEN 1 ELSE 0 END AS aktif
           FROM users
          WHERE google_id = :gid OR lower(email) = :email
          ORDER BY (google_id = :gid2) DESC
          LIMIT 1'
    );
    $stmt->execute([
        'gid'   => $googleId,
        'gid2'  => $googleId,
        'email' => $email,
    ]);
    $user = $stmt->fetch();

    if ($user) {
        if ((int) $user['aktif'] !== 1) {
            google_gagal('Akun Anda dinonaktifkan. Hubungi pengelola.');
        }

        $pdo->prepare(
            'UPDATE users
                SET google_id = COALESCE(google_id, :gid),
                    email_verified_at = COALESCE(email_verified_at, now()),
                    last_login_at = now()
              WHERE id_user = :id'
        )->execute([
            'gid' => $googleId,
            'id'  => (int) $user['id_user'],
        ]);
    } else {
        $insert = $pdo->prepare(
            "INSERT INTO users (nama, email, google_id, role, email_verified_at, last_login_at)
             VALUES (:nama, :email, :gid, 'pelanggan', now(), now())
             RETURNING id_user, nama, email, no_wa, role, id_cabang, status_verifikasi, auth_version"
        );
        $insert->execute([
            'nama'  => $nama,
            'email' => $email,
            'gid'   => $googleId,
        ]);
        $user = $insert->fetch();
    }

    session_regenerate_id(true);
    unset($_SESSION['csrf_token']);
    $_SESSION['_mulai'] = time();

    $_SESSION['user'] = [
        'id_user'           => (int) $user['id_user'],
        'nama'              => $user['nama'],
        'email'             => $user['email'],
        'role'              => $user['role'],
        'id_cabang'         => $user['id_cabang'],
        'status_verifikasi' => $user['status_verifikasi'],
        'auth_version'      => (int) $user['auth_version'],
    ];
    $_SESSION['id_user']   = (int) $user['id_user'];
    $_SESSION['user_role'] = $user['role'];
    $_SESSION['user_name'] = $user['nama'];

    $_SESSION['lengkapi_no_wa'] = empty($user['no_wa']);

    $returnPath = safe_return_path($_SESSION['login_redirect'] ?? null);
    unset($_SESSION['login_redirect'], $_SESSION['error'], $_SESSION['old_email']);

    header('Location: ' . ($returnPath ?? user_home_path($user['role'])));
    exit;
} catch (Throwable $e) {
    error_log('google_callback error: ' . $e->getMessage());
    google_gagal('Terjadi gangguan sistem saat masuk dengan Google. Silakan coba lagi.');
}