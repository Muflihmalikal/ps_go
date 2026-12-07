<?php

/**
 * pilih_cabang.php
 * Menyimpan cabang pilihan pelanggan (sesi + cookie), lalu kembali ke halaman asal.
 * Terbuka untuk pengunjung yang belum masuk. Perlu token CSRF; pilihan yang tidak valid diabaikan (pilihan lama tetap).
 *
 * POST: id_cabang (cabang aktif), kembali (opsional: halaman .php di proyek ini, mis. "index.php" atau "pelanggan/Pesanan.php").
 */

require_once __DIR__ . '/config/koneksi.php';
require_once __DIR__ . '/includes/cabang.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: index.php');
    exit;
}

// Tujuan balik dibatasi ke berkas .php yang benar-benar ada di proyek (bukan URL bebas), supaya tidak bisa dipakai untuk open redirect.
$kembali = 'index.php';
$usulan  = (string) ($_POST['kembali'] ?? '');
if (preg_match('#^(?:[A-Za-z0-9_-]+/)?[A-Za-z0-9_-]+\.php$#', $usulan) && is_file(__DIR__ . '/' . $usulan)) {
    $kembali = $usulan;
}

if (verify_csrf_token()) {
    $id = filter_var($_POST['id_cabang'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999999999]]);
    if ($id !== false && $id !== null) {
        foreach (cabang_daftar($pdo, false) as $cabang) {
            if ((int) $cabang['id_cabang'] === $id) {
                $_SESSION['id_cabang_pilihan'] = $id;
                setcookie(CABANG_COOKIE, (string) $id, [
                    'expires'  => time() + CABANG_COOKIE_HARI * 86400,
                    'path'     => '/',
                    'secure'   => request_is_https(),
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]);
                break;
            }
        }
    }
}

header('Location: ' . $kembali);
exit;
