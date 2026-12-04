<?php
require_once __DIR__ . '/../config/koneksi.php';
require_once __DIR__ . '/auth.php';

// Awalan URL relatif menuju root proyek: "" di root, "../" di pelanggan/, dst.
// Kedua path dinormalkan ke "/" dulu (di Windows path memakai "\").
$__root = str_replace('\\', '/', (string) (realpath(dirname(__DIR__)) ?: dirname(__DIR__)));
$__dir  = str_replace('\\', '/', (string) (realpath(dirname($_SERVER['SCRIPT_FILENAME'])) ?: dirname($_SERVER['SCRIPT_FILENAME'])));
$__rel  = str_starts_with($__dir, $__root) ? trim(substr($__dir, strlen($__root)), '/') : '';
$base   = $__rel === '' ? '' : str_repeat('../', substr_count($__rel, '/') + 1);

$currentPage = basename($_SERVER['SCRIPT_FILENAME']);
$hiddenHeaderPages = ['form_sewa.php', 'pembayaran.php'];
$userLogin = current_user();

/** Jam operasional toko dari tabel cabang (kolom kosong = buka 24 jam). Null bila tidak ada data. */
if (!function_exists('header_status_buka')) {
    function header_status_buka(PDO $pdo): ?array
    {
        try {
            $baris = $pdo->query('SELECT jam_buka, jam_tutup FROM cabang WHERE is_active ORDER BY id_cabang LIMIT 1')->fetch();
        } catch (Throwable $e) {
            error_log('header_status_buka gagal: ' . $e->getMessage());
            return null;
        }
        if (!$baris) {
            return null;
        }
        if ($baris['jam_buka'] === null || $baris['jam_tutup'] === null) {
            return ['buka' => true, 'teks' => 'Buka 24 Jam'];
        }

        $ke_menit = static fn(string $hms): int => (int) substr($hms, 0, 2) * 60 + (int) substr($hms, 3, 2);
        $sekarang = new DateTimeImmutable('now');          // zona waktu bawaan sudah diatur koneksi.php
        $menitIni = (int) $sekarang->format('G') * 60 + (int) $sekarang->format('i');
        $b = $ke_menit($baris['jam_buka']);
        $t = $ke_menit($baris['jam_tutup']);
        $buka = $b === $t || ($b < $t ? ($menitIni >= $b && $menitIni < $t) : ($menitIni >= $b || $menitIni < $t));
        $rentang = substr($baris['jam_buka'], 0, 5) . ' - ' . substr($baris['jam_tutup'], 0, 5) . ' WIB';

        return ['buka' => $buka, 'teks' => ($buka ? 'Buka · ' : 'Tutup · buka ') . $rentang];
    }
}
$statusBuka = in_array($currentPage, $hiddenHeaderPages, true) ? null : header_status_buka($pdo);

// Lonceng notifikasi hanya untuk pelanggan yang sudah masuk (data dari pelanggan/notifikasi.php, logika di assets/js/app.js).
$tampilNotif = $userLogin && ($userLogin['role'] ?? '') === 'pelanggan' && !in_array($currentPage, $hiddenHeaderPages, true);

// Inisial untuk avatar: huruf pertama dari dua kata pertama nama (aman untuk huruf non-Latin).
$inisialHeader = '';
if ($userLogin) {
    foreach (array_slice(preg_split('/\s+/u', trim((string) $userLogin['nama'])) ?: [], 0, 2) as $kata) {
        $inisialHeader .= mb_strtoupper(mb_substr($kata, 0, 1));
    }
}
?>
<!doctype html>
<html lang="id">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title><?= e($pageTitle ?? 'PS Rental - Beranda Pelanggan') ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet" />
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" />
    <?php if (in_array('datatables', $footerLibs ?? [], true)): ?>
        <link rel="stylesheet" href="https://cdn.datatables.net/1.13.7/css/dataTables.bootstrap5.min.css">
        <link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.2/css/buttons.bootstrap5.min.css">
    <?php endif; ?>
    <link rel="stylesheet" href="<?= e($base) ?>assets/css/style.css" />
    <?php if ($tampilNotif): ?>
        <link rel="stylesheet" href="<?= e($base) ?>assets/css/notifikasi.css" />
    <?php endif; ?>
</head>

<body class="bg-light page-beranda">
    <a href="#konten" class="visually-hidden-focusable position-absolute m-2 p-2 bg-white rounded">Lewati ke konten</a>
    <div id="backdrop"></div>

    <?php include __DIR__ . '/sidebar.php'; ?>

    <main class="p-3 p-md-4" id="konten">
        <?php if (!in_array($currentPage, $hiddenHeaderPages, true)): ?>
            <header class="app-topbar">
                <button type="button" class="btn btn-light d-lg-none flex-shrink-0" id="menuBtn" aria-label="Buka menu">
                    <i class="bi bi-list fs-4"></i>
                </button>
                <form class="input-group app-topbar-search" method="get" action="<?= e($base) ?>index.php" role="search">
                    <span class="input-group-text bg-light border-0"><i class="bi bi-search"></i></span>
                    <input type="search" name="q" maxlength="60" class="form-control bg-light border-0"
                        placeholder="Cari konsol PS, paket Playbox..." aria-label="Cari paket"
                        value="<?= e($currentPage === 'index.php' && is_string($_GET['q'] ?? null) ? $_GET['q'] : '') ?>">
                </form>
                <div class="d-flex align-items-center gap-3">
                    <?php if ($statusBuka): ?>
                        <span class="badge <?= $statusBuka['buka'] ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-danger-subtle text-danger border border-danger-subtle' ?> rounded-pill px-3 py-2 app-topbar-status d-none d-md-inline-block">
                            <i class="bi bi-circle-fill <?= $statusBuka['buka'] ? 'text-success' : 'text-danger' ?> me-1 app-topbar-dot"></i>
                            <?= e($statusBuka['teks']) ?>
                        </span>
                    <?php endif; ?>
                    <?php if ($tampilNotif): ?>
                        <div class="notif" id="notifWrap"
                            data-url="<?= e($base) ?>pelanggan/notifikasi.php"
                            data-csrf="<?= e(generate_csrf_token()) ?>"
                            data-user="<?= (int) $userLogin['id_user'] ?>">
                            <button type="button" class="btn btn-light rounded-circle notif-btn" id="notifBtn"
                                aria-label="Notifikasi" aria-haspopup="true" aria-expanded="false" aria-controls="notifPanel">
                                <i class="bi bi-bell fs-5"></i>
                                <span class="notif-badge d-none" id="notifBadge" aria-hidden="true">0</span>
                            </button>
                            <div class="notif-panel d-none" id="notifPanel" role="region" aria-label="Daftar notifikasi">
                                <div class="notif-head">
                                    <strong>Notifikasi</strong>
                                    <button type="button" class="btn btn-link btn-sm p-0" id="notifSemua" disabled>Tandai semua dibaca</button>
                                </div>
                                <div class="notif-list" id="notifList">
                                    <div class="notif-kosong"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Memuat...</div>
                                </div>
                                <a class="notif-foot" href="<?= e($base) ?>pelanggan/Pesanan.php">Lihat semua pesanan <i class="bi bi-arrow-right-short"></i></a>
                            </div>
                            <span class="visually-hidden" id="notifLive" role="status" aria-live="polite"></span>
                        </div>
                    <?php endif; ?>
                    <?php if ($userLogin): ?>
                        <div class="d-flex align-items-center gap-2 app-topbar-user">
                            <div class="app-topbar-avatar"><?= e($inisialHeader !== '' ? $inisialHeader : '?') ?></div>
                            <div class="lh-1 d-none d-md-block">
                                <span class="d-block fw-bold app-topbar-name"><?= e($userLogin['nama']) ?></span>
                                <small class="text-muted app-topbar-role"><?= e(ucfirst((string) $userLogin['role'])) ?></small>
                            </div>
                            <form method="POST" action="<?= e($base) ?>logout.php" class="m-0 ms-2">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-sm btn-outline-secondary rounded-pill" aria-label="Keluar">
                                    <i class="bi bi-box-arrow-right"></i>
                                </button>
                            </form>
                        </div>
                    <?php else: ?>
                        <a href="<?= e($base) ?>login.php" class="btn btn-primary btn-sm rounded-pill px-3">
                            <i class="bi bi-box-arrow-in-right me-1"></i> Masuk
                        </a>
                    <?php endif; ?>
                </div>
            </header>
        <?php endif; ?>