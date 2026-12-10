<?php
require_once __DIR__ . '/../config/koneksi.php';
require_once __DIR__ . '/../includes/auth.php';

require_role(['pelanggan']);
$idUser = (int) (current_user()['id_user'] ?? 0);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    $stmt = $pdo->prepare(
        'SELECT id_sewa, status_sewa, tipe_layanan FROM penyewaan WHERE id_user = :u ORDER BY created_at DESC LIMIT 200'
    );
    $stmt->execute(['u' => $idUser]);
    // Antar yang sudah diverifikasi tetapi kurir belum berangkat (status 'siap' + delivery) dilaporkan sebagai 'persiapan',
    // supaya halaman pelanggan bisa membedakannya dari "siap diambil" milik pesanan pickup.
    $status = [];
    foreach ($stmt->fetchAll() as $baris) {
        $status[$baris['id_sewa']] = $baris['status_sewa'] === 'siap' && $baris['tipe_layanan'] === 'delivery' ? 'persiapan' : $baris['status_sewa'];
    }
    echo json_encode(['status' => $status], JSON_FORCE_OBJECT);
} catch (PDOException $e) {
    error_log('pesanan_status gagal: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => new stdClass()]);
}
