<?php
require_once __DIR__ . '/_common.php';
require_role(['owner', 'admin', 'operator']);

$user  = current_user();
$logId = filter_var($_GET['id'] ?? 0, FILTER_VALIDATE_INT);

if (!$logId || $logId < 1) {
    http_response_code(400);
    exit('ID log tidak valid.');
}

$stmt = $pdo->prepare(
    'SELECT l.foto_bukti, s.id_cabang
       FROM log_serah_terima l
       JOIN penyewaan s ON s.id_sewa = l.id_sewa
      WHERE l.id_log = :id'
);
$stmt->execute(['id' => $logId]);
$row = $stmt->fetch();

if (!$row || empty($row['foto_bukti']) || $row['foto_bukti'] === '-') {
    http_response_code(404);
    exit('Foto bukti tidak ditemukan.');
}

$isOwner = ($user['role'] ?? '') === 'owner';
if (!$isOwner && (int)$row['id_cabang'] !== (int)($user['id_cabang'] ?? 0)) {
    http_response_code(403);
    exit('Akses ditolak.');
}

$baseDir  = realpath(__DIR__ . '/../uploads/serah_terima');
$fullPath = realpath(__DIR__ . '/../' . ltrim((string)$row['foto_bukti'], '/\\'));

if (!$baseDir || !$fullPath || !str_starts_with($fullPath, $baseDir . DIRECTORY_SEPARATOR) || !is_file($fullPath)) {
    http_response_code(404);
    exit('Berkas foto tidak ditemukan di server.');
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime  = (string)$finfo->file($fullPath);
if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
    http_response_code(415);
    exit('Format berkas tidak didukung.');
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string)filesize($fullPath));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=3600');
readfile($fullPath);
exit;