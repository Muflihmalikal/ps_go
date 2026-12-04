<?php
require_once __DIR__ . '/_common.php';   // koneksi + auth, dan require_role(owner/admin/operator)

const BUKTI_DIR = __DIR__ . '/../storage/uploads/bukti_bayar';

function bukti_tolak(int $status): void
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    exit($status === 403 ? 'Anda tidak berhak melihat bukti ini.' : 'Bukti pembayaran tidak ditemukan.');
}

$id = strtoupper(trim((string)($_GET['id'] ?? '')));
if (!preg_match('/^[A-Z0-9]{2,5}-\d{8}-\d{4,}$/', $id)) {
    bukti_tolak(404);
}

$stmt = $pdo->prepare(
    'SELECT b.file_bukti, s.id_cabang
       FROM pembayaran b
       JOIN penyewaan s ON s.id_sewa = b.id_sewa
      WHERE b.id_sewa = :id'
);
$stmt->execute(['id' => $id]);
$baris = $stmt->fetch();

$nama = basename((string)($baris['file_bukti'] ?? ''));
if (!$baris || $nama === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{5,120}$/', $nama)) {
    bukti_tolak(404);
}

$user = current_user();
if (($user['role'] ?? '') !== 'owner' && (int)$baris['id_cabang'] !== (int)($user['id_cabang'] ?? 0)) {
    bukti_tolak(403);
}

$path = BUKTI_DIR . '/' . $nama;
if (!is_file($path)) {
    bukti_tolak(404);
}

$mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
    bukti_tolak(404);   // bukan gambar: jangan pernah disajikan sebagai halaman
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: inline; filename="bukti-pembayaran"');
header('Cache-Control: private, no-store');
readfile($path);