<?php

/**
 * includes/cabang.php
 * Cabang yang dipilih pelanggan: daftar cabang aktif (beserta ringkasan paket), cabang terpilih
 * (sesi, lalu cookie), status buka/tutup, serta tautan peta dan WhatsApp.
 * Dipakai oleh includes/header.php, index.php, dan pilih_cabang.php.
 */

const CABANG_COOKIE      = 'ps_cabang';   // ingatan pilihan antar kunjungan
const CABANG_COOKIE_HARI = 180;

if (!function_exists('cabang_daftar')) {
    /**
     * Cabang aktif. Dengan $denganStatistik, tiap cabang membawa jumlah_paket dan paket_tersedia
     * (null bila ringkasan gagal dihitung; daftar cabang tetap tampil).
     */
    function cabang_daftar(PDO $pdo, bool $denganStatistik = true): array
    {
        $dasar = 'SELECT c.id_cabang, c.nama_cabang, c.alamat, c.koordinat, c.no_wa, c.jam_buka, c.jam_tutup';
        try {
            if ($denganStatistik) {
                try {
                    return $pdo->query(
                        $dasar . ', COALESCE(st.jumlah_paket, 0) AS jumlah_paket, COALESCE(st.paket_tersedia, 0) AS paket_tersedia
                           FROM cabang c
                           LEFT JOIN (
                                SELECT p.id_cabang, COUNT(*) AS jumlah_paket,
                                       COUNT(*) FILTER (WHERE s.stok_tersedia > 0) AS paket_tersedia
                                  FROM paket_sewa p
                                  JOIN v_stok_paket s ON s.id_paket = p.id_paket
                                 WHERE p.is_active AND p.override_status = \'auto\'
                                 GROUP BY p.id_cabang
                           ) st ON st.id_cabang = c.id_cabang
                          WHERE c.is_active
                          ORDER BY c.nama_cabang'
                    )->fetchAll();
                } catch (PDOException $e) {
                    error_log('cabang_daftar: ringkasan paket gagal: ' . $e->getMessage());
                }
            }
            $baris = $pdo->query($dasar . ' FROM cabang c WHERE c.is_active ORDER BY c.nama_cabang')->fetchAll();
            return array_map(static fn(array $r): array => $r + ['jumlah_paket' => null, 'paket_tersedia' => null], $baris);
        } catch (PDOException $e) {
            error_log('cabang_daftar gagal: ' . $e->getMessage());
            return [];
        }
    }
}

if (!function_exists('cabang_pilihan')) {
    /**
     * Cabang yang sedang dipilih: dari sesi, bila tidak ada dari cookie. Selalu dicocokkan dengan daftar cabang aktif,
     * jadi cabang yang sudah dinonaktifkan atau cookie rekayasa tidak berlaku. Bila hanya ada satu cabang aktif,
     * cabang itu otomatis dipilih. Null = pelanggan belum memilih.
     */
    function cabang_pilihan(array $daftar): ?array
    {
        if (!$daftar) {
            return null;
        }
        $berdasarId = [];
        foreach ($daftar as $c) {
            $berdasarId[(int) $c['id_cabang']] = $c;
        }

        $kandidat = [(int) ($_SESSION['id_cabang_pilihan'] ?? 0)];
        $cookie = (string) ($_COOKIE[CABANG_COOKIE] ?? '');
        if ($cookie !== '' && ctype_digit($cookie) && strlen($cookie) <= 9) {
            $kandidat[] = (int) $cookie;
        }
        $sesiAktif = session_status() === PHP_SESSION_ACTIVE;
        foreach ($kandidat as $id) {
            if ($id > 0 && isset($berdasarId[$id])) {
                if ($sesiAktif) {
                    $_SESSION['id_cabang_pilihan'] = $id;
                }
                return $berdasarId[$id];
            }
        }
        if (count($daftar) === 1) {
            if ($sesiAktif) {
                $_SESSION['id_cabang_pilihan'] = (int) $daftar[0]['id_cabang'];
            }
            return $daftar[0];
        }
        if ($sesiAktif) {
            unset($_SESSION['id_cabang_pilihan']);
        }
        return null;
    }
}

if (!function_exists('cabang_status')) {
    /**
     * Status buka/tutup sekarang. Kembalian: buka (bool), sepanjang (24 jam), jam (teks rentang), teks (ringkas untuk badge).
     * Mendukung jam tutup lewat tengah malam (mis. 18:00 - 02:00). Jam buka = jam tutup atau kosong dianggap 24 jam.
     */
    function cabang_status(array $c, ?DateTimeImmutable $sekarang = null): array
    {
        $buka  = $c['jam_buka'] ?? null;
        $tutup = $c['jam_tutup'] ?? null;
        if ($buka === null || $tutup === null || substr((string) $buka, 0, 5) === substr((string) $tutup, 0, 5)) {
            return ['buka' => true, 'sepanjang' => true, 'jam' => '24 jam', 'teks' => 'Buka 24 Jam'];
        }
        $keMenit = static fn(string $hms): int => (int) substr($hms, 0, 2) * 60 + (int) substr($hms, 3, 2);
        $sekarang ??= new DateTimeImmutable('now');   // zona waktu bawaan sudah diatur koneksi.php
        $menitIni = (int) $sekarang->format('G') * 60 + (int) $sekarang->format('i');
        $b = $keMenit((string) $buka);
        $t = $keMenit((string) $tutup);
        $sedangBuka = $b < $t ? ($menitIni >= $b && $menitIni < $t) : ($menitIni >= $b || $menitIni < $t);
        $rentang = substr((string) $buka, 0, 5) . ' - ' . substr((string) $tutup, 0, 5) . ' WIB';

        return ['buka' => $sedangBuka, 'sepanjang' => false, 'jam' => $rentang,
            'teks' => ($sedangBuka ? 'Buka · ' : 'Tutup · buka ') . $rentang];
    }
}

if (!function_exists('cabang_maps_url')) {
    /** Tautan Google Maps dari koordinat (atau alamat bila koordinat kosong). Kosong bila keduanya tidak ada. */
    function cabang_maps_url(array $c): string
    {
        $tujuan = trim((string) ($c['koordinat'] ?? ''));
        if ($tujuan === '') {
            $tujuan = trim((string) ($c['alamat'] ?? ''));
        }
        return $tujuan === '' ? '' : 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($tujuan);
    }
}

if (!function_exists('cabang_wa_url')) {
    /** Tautan WhatsApp dari nomor lokal (08xx -> 62xx). Kosong bila nomor tidak ada. */
    function cabang_wa_url(?string $no): string
    {
        $d = preg_replace('/\D/', '', (string) $no) ?? '';
        if ($d === '') {
            return '';
        }
        if (str_starts_with($d, '0')) {
            $d = '62' . substr($d, 1);
        } elseif (str_starts_with($d, '8')) {
            $d = '62' . $d;
        }
        return 'https://wa.me/' . $d;
    }
}
