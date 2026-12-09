<?php

/**
 * pelanggan/notifikasi.php
 * Sumber data lonceng notifikasi di topbar pelanggan (dipanggil app.js).
 *
 *   GET   -> daftar notifikasi pelanggan yang sedang login (JSON)
 *   POST  -> aksi=baca&kunci[]=...  atau  aksi=semua  (tandai dibaca), lalu mengembalikan daftar terbaru.
 *            Wajib header X-CSRF-Token (atau field csrf_token).
 *
 * Notifikasi TIDAK disimpan: dibentuk dari data pesanan (status, pembayaran, denda, jadwal) selama
 * NOTIF_HARI hari terakhir. Yang disimpan hanya penanda "sudah dibaca" (tabel notifikasi_dibaca, migrasi 004).
 * Bila tabel itu belum ada, server menjawab penyimpanan = "lokal" dan browser menyimpan penanda sendiri.
 */

require_once __DIR__ . '/../config/koneksi.php';
require_once __DIR__ . '/../config/sewa.php';
require_once __DIR__ . '/../includes/auth.php';

const NOTIF_HARI = 14;   // hanya pesanan yang dibuat dalam N hari terakhir
const NOTIF_MAKS = 30;   // jumlah notifikasi maksimal yang dikirim

function notif_keluar(int $status, array $isi): void
{
    http_response_code($status);
    echo json_encode($isi, JSON_UNESCAPED_UNICODE);
    exit;
}

function notif_waktu(?string $nilai): ?DateTimeImmutable
{
    if ($nilai === null || $nilai === '') {
        return null;
    }
    try {
        return new DateTimeImmutable($nilai);
    } catch (Exception $e) {
        return null;
    }
}

/** "30 Nov 19:55" dalam zona waktu toko. */
function notif_tgl(?DateTimeImmutable $t): string
{
    static $bulan = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    if (!$t) {
        return '-';
    }
    $t = $t->setTimezone(new DateTimeZone(SEWA_TZ));
    return $t->format('j') . ' ' . $bulan[(int)$t->format('n') - 1] . ' ' . $t->format('H:i');
}

function notif_rp($angka): string
{
    return 'Rp ' . number_format((float)$angka, 0, ',', '.');
}

/**
 * Ubah satu baris pesanan menjadi daftar notifikasi. Tiap notifikasi punya kunci tetap "<id_sewa>:<jenis>",
 * jadi penanda dibaca tetap berlaku walau teksnya (mis. sisa menit) berubah.
 */
function notif_dari_pesanan(array $r, DateTimeImmutable $sekarang): array
{
    $kode    = (string)$r['id_sewa'];
    $paket   = (string)$r['nama_paket'];
    $st      = (string)$r['status_sewa'];
    $bayar   = $r['status_bayar'] ?? null;
    $metode  = strtolower((string)($r['metode_pembayaran'] ?? ''));
    $jaminan = $r['jenis_jaminan'] ?: 'KTP/SIM';
    $dibuat  = notif_waktu($r['created_at']) ?? $sekarang;
    $mulai   = notif_waktu($r['waktu_mulai']);
    $rencana = notif_waktu($r['waktu_kembali_rencana']);
    $batas   = notif_waktu($r['batas_bayar']);
    $update  = notif_waktu($r['updated_at']) ?? $dibuat;
    $berjalan = in_array($st, ['aktif', 'habis', 'terlambat'], true);
    $antar   = ($r['tipe_layanan'] ?? '') === 'delivery';
    $urlPesanan = 'Pesanan.php#pesanan-' . $kode;
    $urlBayar   = 'pembayaran.php?kode=' . rawurlencode(encrypt_id($kode));
    $n = [];
    $tambah = static function (string $jenisEvent, string $tipe, string $ikon, string $judul, string $pesan, ?DateTimeImmutable $waktu, string $url) use (&$n, $kode, $dibuat): void {
        $n[] = [
            'kunci' => $kode . ':' . $jenisEvent, 'jenis' => $tipe, 'ikon' => $ikon,
            'judul' => $judul, 'pesan' => $pesan, 'waktu' => $waktu ?? $dibuat, 'url' => $url,
        ];
    };

    // --- pembayaran ---
    if ($st === 'menunggu' && $bayar === 'ditolak') {
        $tambah('bukti_ditolak', 'bahaya', 'bi-x-octagon-fill', 'Bukti pembayaran ditolak',
            ($r['catatan_verifikasi'] ?: 'Unggah ulang bukti yang jelas dan sesuai nominal') . ' (' . $kode . ').',
            notif_waktu($r['bayar_updated']), $urlBayar);
    } elseif ($st === 'menunggu' && $bayar === 'menunggu_verifikasi') {
        $tambah('menunggu_verifikasi', 'info', 'bi-hourglass-split', 'Bukti pembayaran diterima',
            'Petugas sedang memeriksa bukti pesanan ' . $kode . '. Unit tetap ditahan untuk Anda.',
            notif_waktu($r['waktu_bayar']) ?? notif_waktu($r['bayar_updated']), $urlPesanan);
    } elseif ($st === 'menunggu' && $metode === 'cod') {
        $tambah('cod', 'peringatan', 'bi-cash-coin', 'Bayar di toko',
            'Datang pada ' . notif_tgl($mulai) . ' dan bayar ' . notif_rp($r['total_biaya']) . ' untuk pesanan ' . $kode .
            '. Dibatalkan otomatis bila belum datang sampai ' . notif_tgl($batas) . '.', $dibuat, $urlPesanan);
    } elseif ($st === 'menunggu' && $batas && $batas > $sekarang) {
        $tambah('bayar', 'peringatan', 'bi-credit-card-fill', 'Selesaikan pembayaran',
            'Pesanan ' . $kode . ' (' . $paket . ') ditahan sampai ' . $batas->setTimezone(new DateTimeZone(SEWA_TZ))->format('H:i') .
            '. Bayar sebelum waktu habis atau pesanan dibatalkan otomatis.', $dibuat, $urlBayar);
    }

    if ($bayar === 'lunas' && !in_array($st, ['dibatalkan', 'ditolak'], true) && notif_waktu($r['waktu_verifikasi'])) {
        $pesan = 'Pembayaran pesanan ' . $kode . ' (' . $paket . ') sudah diverifikasi petugas.';
        if ($st === 'siap' && !$antar) {
            $pesan .= ' Ambil di toko pada ' . notif_tgl($mulai) . ' dan bawa ' . $jaminan . ' asli.';
        }
        $tambah('terverifikasi', 'sukses', 'bi-patch-check-fill', 'Pembayaran terverifikasi', $pesan,
            notif_waktu($r['waktu_verifikasi']), $urlPesanan);
    }

    // --- pengantaran: persiapan toko -> kurir berangkat (OTW) -> tiba ---
    if ($st === 'siap' && $antar) {
        $tambah('persiapan', 'info', 'bi-box-seam', 'Pesanan sedang disiapkan',
            'Toko memeriksa unit dan menyiapkan pengantaran pesanan ' . $kode . '. Anda akan dikabari saat kurir berangkat.',
            notif_waktu($r['waktu_verifikasi']) ?? $update, $urlPesanan);
    }
    if ($st === 'diantar') {
        $tambah('diantar', 'info', 'bi-truck', 'Kurir berangkat',
            'Unit pesanan ' . $kode . ' sedang diantar ke alamat Anda. Siapkan ' . $jaminan . ' asli untuk diserahkan.',
            $update, $urlPesanan);
    }
    if ($st === 'sampai') {
        $tambah('sampai', 'sukses', 'bi-box-seam', 'Unit sudah tiba',
            'Serahkan ' . $jaminan . ' asli ke petugas dan periksa unit bersama. Sewa dimulai setelah serah terima.',
            $update, $urlPesanan);
    }

    // --- masa sewa ---
    if (($berjalan || $st === 'selesai') && $mulai && $mulai <= $sekarang) {
        $tambah('aktif', 'sukses', 'bi-controller', 'Sewa dimulai',
            'Masa sewa ' . $paket . ' dimulai dan berakhir ' . notif_tgl($rencana) . '. Selamat bermain!',
            $mulai, $urlPesanan);
    }
    if ($st === 'aktif' && $rencana && $sekarang < $rencana && $sekarang >= $rencana->modify('-60 minutes')) {
        $sisa = max(1, (int)ceil(($rencana->getTimestamp() - $sekarang->getTimestamp()) / 60));
        $tambah('hampir_habis', 'peringatan', 'bi-alarm-fill', 'Waktu sewa hampir habis',
            'Sisa sekitar ' . $sisa . ' menit untuk pesanan ' . $kode . '. Siapkan pengembalian atau hubungi toko untuk perpanjang.',
            $rencana->modify('-60 minutes'), $urlPesanan);
    }
    if ($berjalan && $rencana && $sekarang >= $rencana) {
        $tambah('terlambat', 'bahaya', 'bi-exclamation-triangle-fill', 'Waktu sewa sudah habis',
            'Segera kembalikan ' . $paket . '. Toleransi ' . (int)(DENDA_TOLERANSI_PENGEMBALIAN_MENIT / 60) .
            ' jam, lalu denda ' . notif_rp(DENDA_TARIF_PER_JAM) . ' per jam atau bagiannya.', $rencana, $urlPesanan);
    }

    // --- selesai, denda, batal ---
    if ($st === 'selesai') {
        $tambah('selesai', 'sukses', 'bi-check-circle-fill', 'Pengembalian berhasil',
            'Unit ' . $paket . ' dan jaminan Anda sudah diverifikasi petugas. Terima kasih!',
            notif_waktu($r['waktu_kembali_aktual']) ?? $update, $urlPesanan);
    }
    if ($r['total_denda'] !== null && (float)$r['total_denda'] > 0) {
        $lunas = ($r['status_denda'] ?? '') === 'lunas';
        $tambah('denda', $lunas ? 'info' : 'bahaya', 'bi-cash-stack', 'Denda keterlambatan',
            'Pesanan ' . $kode . ' terlambat ' . (int)$r['keterlambatan_jam'] . ' jam: ' . notif_rp($r['total_denda']) .
            ($lunas ? ' (sudah dibayar).' : ' (belum dibayar). Bayar saat pengembalian di toko.'),
            notif_waktu($r['denda_at']), $urlPesanan);
    }
    if (in_array($st, ['dibatalkan', 'ditolak'], true)) {
        $tambah('dibatalkan', 'bahaya', 'bi-x-circle-fill', $st === 'ditolak' ? 'Pesanan ditolak' : 'Pesanan dibatalkan',
            ($r['alasan_penolakan'] ?: 'Pesanan ' . $kode . ' tidak dilanjutkan dan unit dilepas kembali.'),
            $update, $urlPesanan);
    }

    return $n;
}

/** Semua notifikasi pelanggan (terbaru dulu). */
function notif_muat(PDO $pdo, int $idUser, DateTimeImmutable $sekarang): array
{
    $stmt = $pdo->prepare(
        "SELECT s.id_sewa, s.status_sewa, s.tipe_layanan, s.total_biaya, s.jenis_jaminan, s.waktu_mulai,
                s.waktu_kembali_rencana, s.waktu_kembali_aktual, s.batas_bayar, s.created_at, s.updated_at, s.alasan_penolakan,
                p.nama_paket,
                b.status_bayar, b.metode_pembayaran, b.waktu_bayar, b.waktu_verifikasi, b.catatan_verifikasi, b.updated_at AS bayar_updated,
                d.total_denda, d.status_denda, d.keterlambatan_jam, d.created_at AS denda_at
           FROM penyewaan s
           JOIN paket_sewa p ON p.id_paket = s.id_paket
           LEFT JOIN pembayaran b ON b.id_sewa = s.id_sewa
           LEFT JOIN denda d ON d.id_sewa = s.id_sewa
          WHERE s.id_user = :u AND s.created_at > now() - (CAST(:hari AS int) * interval '1 day')
          ORDER BY s.created_at DESC
          LIMIT 40"
    );
    $stmt->execute(['u' => $idUser, 'hari' => NOTIF_HARI]);

    $semua = [];
    foreach ($stmt->fetchAll() as $baris) {
        array_push($semua, ...notif_dari_pesanan($baris, $sekarang));
    }
    usort($semua, static fn(array $a, array $b): int => [$b['waktu'], $a['kunci']] <=> [$a['waktu'], $b['kunci']]);
    return array_slice($semua, 0, NOTIF_MAKS);
}

/* ============================== Pintu masuk ============================== */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$user = current_user();
if (!$user || ($user['role'] ?? '') !== 'pelanggan') {
    notif_keluar(401, ['ok' => false, 'pesan' => 'Silakan masuk kembali.']);
}
$idUser = (int)($user['id_user'] ?? 0);
$sekarang = new DateTimeImmutable('now');

try {
    $items = notif_muat($pdo, $idUser, $sekarang);
} catch (PDOException $e) {
    error_log('notifikasi gagal dimuat: ' . $e->getMessage());
    notif_keluar(500, ['ok' => false, 'pesan' => 'Notifikasi belum bisa dimuat.']);
}
$kunciValid = array_column($items, 'kunci');
$penyimpanan = 'db';

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!verify_csrf_token()) {
            notif_keluar(403, ['ok' => false, 'pesan' => 'Sesi kedaluwarsa. Muat ulang halaman.']);
        }
        $aksi = (string)($_POST['aksi'] ?? '');
        $diminta = $aksi === 'semua'
            ? $kunciValid
            : array_values(array_intersect($kunciValid, array_filter((array)($_POST['kunci'] ?? []), 'is_string')));

        if ($diminta) {
            $pdo->beginTransaction();
            $simpan = $pdo->prepare('INSERT INTO notifikasi_dibaca (id_user, kunci) VALUES (:u, :k) ON CONFLICT DO NOTHING');
            foreach ($diminta as $kunci) {
                $simpan->execute(['u' => $idUser, 'k' => $kunci]);
            }
            $pdo->prepare("DELETE FROM notifikasi_dibaca WHERE id_user = :u AND dibaca_at < now() - interval '60 days'")
                ->execute(['u' => $idUser]);
            $pdo->commit();
        }
    }

    $stmt = $pdo->prepare('SELECT kunci FROM notifikasi_dibaca WHERE id_user = :u');
    $stmt->execute(['u' => $idUser]);
    $dibaca = array_flip($stmt->fetchAll(PDO::FETCH_COLUMN));
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if (($e->errorInfo[0] ?? '') !== '42P01') {          // 42P01 = tabel belum ada (migrasi 004 belum dijalankan)
        error_log('notifikasi_dibaca gagal: ' . $e->getMessage());
        notif_keluar(500, ['ok' => false, 'pesan' => 'Notifikasi belum bisa diperbarui.']);
    }
    $penyimpanan = 'lokal';
    $dibaca = [];
}

$keluar = [];
foreach ($items as $it) {
    $keluar[] = [
        'kunci'  => $it['kunci'],
        'jenis'  => $it['jenis'],
        'ikon'   => $it['ikon'],
        'judul'  => $it['judul'],
        'pesan'  => $it['pesan'],
        'waktu'  => $it['waktu']->format(DATE_ATOM),
        'url'    => $it['url'],
        'dibaca' => isset($dibaca[$it['kunci']]),
    ];
}

echo json_encode([
    'ok'           => true,
    'penyimpanan'  => $penyimpanan,
    'sekarang'     => $sekarang->format(DATE_ATOM),
    'belum_dibaca' => count(array_filter($keluar, static fn(array $i): bool => !$i['dibaca'])),
    'item'         => $keluar,
], JSON_UNESCAPED_UNICODE);
