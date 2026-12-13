<?php
require_once __DIR__ . '/../config/koneksi.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/cabang.php';


$__root = str_replace('\\', '/', (string) (realpath(dirname(__DIR__)) ?: dirname(__DIR__)));
$__dir  = str_replace('\\', '/', (string) (realpath(dirname($_SERVER['SCRIPT_FILENAME'])) ?: dirname($_SERVER['SCRIPT_FILENAME'])));
$__rel  = str_starts_with($__dir, $__root) ? trim(substr($__dir, strlen($__root)), '/') : '';
$base   = $__rel === '' ? '' : str_repeat('../', substr_count($__rel, '/') + 1);

$currentPage = basename($_SERVER['SCRIPT_FILENAME']);
$hiddenHeaderPages = ['form_sewa.php', 'pembayaran.php'];
$userLogin = current_user();


$daftarCabang  = cabang_daftar($pdo);
$cabangDipilih = cabang_pilihan($daftarCabang);
$tampilCabang  = !in_array($currentPage, $hiddenHeaderPages, true);

$modalWajib    = $currentPage === 'index.php' && $cabangDipilih === null && count($daftarCabang) > 1;
$kembaliCabang = ltrim(($__rel === '' ? '' : $__rel . '/') . $currentPage, '/');   // halaman tujuan setelah memilih (divalidasi lagi di pilih_cabang.php)

$statusBuka = ($tampilCabang && $cabangDipilih) ? cabang_status($cabangDipilih) : null;


$tampilNotif = $userLogin && ($userLogin['role'] ?? '') === 'pelanggan' && !in_array($currentPage, $hiddenHeaderPages, true);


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
        <link rel="stylesheet" href="<?= e($base) ?>assets/css/notifikasi.css?v=3" />
    <?php endif; ?>
    <?php if ($tampilCabang): ?>
        <link rel="stylesheet" href="<?= e($base) ?>assets/css/cabang.css" />
    <?php endif; ?>
    <style>
        aside#sidebar .sidebar-btn-keluar {
            display: flex !important;
            align-items: center !important;
            width: 100% !important;
            padding: 12px 16px !important;
            border-radius: 10px !important;
            border: 1px solid rgba(239, 68, 68, 0.72) !important;
            background: rgba(127, 29, 29, 0.24) !important;
            color: #ef4444 !important;
            font-weight: 700 !important;
            font-size: 0.95rem !important;
            text-align: left !important;
            box-shadow: none !important;
            transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
        }
        aside#sidebar .sidebar-btn-keluar i {
            color: #ef4444 !important;
            font-size: 1rem !important;
        }
        aside#sidebar .sidebar-btn-keluar:hover {
            background: rgba(185, 28, 28, 0.36) !important;
            border-color: #f87171 !important;
            color: #f87171 !important;
        }
        aside#sidebar .sidebar-btn-keluar:hover i {
            color: #f87171 !important;
        }
        .ps-logout-modal .modal-content {
            border: 1px solid #e5e7eb;
            border-radius: 16px;
            box-shadow: 0 12px 30px rgba(15, 23, 42, 0.12);
        }
        .ps-logout-ikon {
            color: #0d6efd;
            font-size: 1.5rem;
            line-height: 1;
        }
        .ps-logout-btn-ya {
            background-color: #0d6efd;
            border-color: #0d6efd;
            color: #ffffff;
            font-weight: 600;
            border-radius: 8px;
            padding: 9px 14px;
        }
        .ps-logout-btn-ya:hover {
            background-color: #0b5ed7;
            border-color: #0a58ca;
            color: #ffffff;
        }
        .ps-logout-btn-batal {
            background-color: #ffffff;
            border: 1px solid #e5e7eb;
            color: #111827;
            font-weight: 500;
            border-radius: 8px;
            padding: 9px 14px;
        }
        .ps-logout-btn-batal:hover {
            background-color: #f9fafb;
            color: #111827;
        }
    </style>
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
                <div class="d-flex align-items-center gap-2 gap-md-3 app-topbar-actions">
                    <?php if ($daftarCabang): ?>
                        <button type="button" class="btn btn-outline-primary btn-sm rounded-pill cabang-btn" id="btnCabang"
                            data-bs-toggle="modal" data-bs-target="#modalCabang" aria-haspopup="dialog"
                            aria-label="<?= e(count($daftarCabang) === 1 ? 'Info cabang: ' . $daftarCabang[0]['nama_cabang'] : ($cabangDipilih ? 'Cabang saat ini: ' . $cabangDipilih['nama_cabang'] . '. Ganti cabang' : 'Pilih cabang')) ?>">
                            <i class="bi bi-geo-alt-fill" aria-hidden="true"></i>
                            <span class="cabang-btn-nama"><?= e($cabangDipilih['nama_cabang'] ?? 'Pilih cabang') ?></span>
                            <i class="bi bi-chevron-down small" aria-hidden="true"></i>
                        </button>
                    <?php endif; ?>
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
                        </div>
                    <?php else: ?>
                        <a href="<?= e($base) ?>login.php" class="btn btn-primary btn-sm rounded-pill px-3">
                            <i class="bi bi-box-arrow-in-right me-1"></i> Masuk
                        </a>
                    <?php endif; ?>
                </div>
            </header>

            <?php if ($daftarCabang): ?>
                <div class="modal fade" id="modalCabang" tabindex="-1" aria-labelledby="judulCabang" aria-hidden="true"
                    data-wajib="<?= $modalWajib ? '1' : '0' ?>"
                    <?= $modalWajib ? 'data-bs-backdrop="static" data-bs-keyboard="false"' : '' ?>>
                    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
                        <div class="modal-content rounded-4 border-0 shadow-lg">
                            <div class="modal-header border-0 pb-0 align-items-start">
                                <div>
                                    <h5 class="modal-title fw-bold" id="judulCabang"><i class="bi bi-geo-alt-fill text-primary me-2"></i><?= count($daftarCabang) > 1 ? 'Pilih Cabang' : 'Info Cabang' ?></h5>
                                    <p class="text-muted small mb-0 mt-1">
                                        <?= count($daftarCabang) === 1 ? 'Alamat, jam operasional, dan kontak cabang kami.' : ($modalWajib ? 'Pilih cabang dulu untuk melihat unit dan paket yang tersedia di sana.' : 'Unit, paket, dan ketersediaan mengikuti cabang yang Anda pilih.') ?>
                                    </p>
                                </div>
                                <?php if (!$modalWajib): ?>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                                <?php endif; ?>
                            </div>
                            <div class="modal-body">
                                <div class="row g-3">
                                    <?php foreach ($daftarCabang as $c):
                                        $stCabang = cabang_status($c);
                                        $dipilih  = $cabangDipilih !== null && (int) $cabangDipilih['id_cabang'] === (int) $c['id_cabang'];
                                        $urlPeta  = cabang_maps_url($c);
                                        $urlWa    = cabang_wa_url($c['no_wa']);
                                    ?>
                                        <div class="col-12 <?= count($daftarCabang) > 1 ? 'col-md-6' : '' ?>">
                                            <form method="post" action="<?= e($base) ?>pilih_cabang.php" class="h-100">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="id_cabang" value="<?= (int) $c['id_cabang'] ?>">
                                                <input type="hidden" name="kembali" value="<?= e($kembaliCabang) ?>">
                                                <div class="cabang-kartu h-100 <?= $dipilih ? 'terpilih' : '' ?>">
                                                    <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                                        <h6 class="fw-bold mb-0"><?= e($c['nama_cabang']) ?></h6>
                                                        <span class="badge rounded-pill flex-shrink-0 <?= $stCabang['buka'] ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-danger-subtle text-danger border border-danger-subtle' ?>">
                                                            <?= $stCabang['buka'] ? 'Buka sekarang' : 'Tutup sekarang' ?>
                                                        </span>
                                                    </div>
                                                    <ul class="cabang-info list-unstyled small mb-3">
                                                        <li><i class="bi bi-geo-alt-fill text-danger" aria-hidden="true"></i><span><?= e($c['alamat'] ?: 'Alamat belum diisi') ?></span></li>
                                                        <li><i class="bi bi-clock-fill text-primary" aria-hidden="true"></i><span>Jam operasional: <strong><?= e($stCabang['jam']) ?></strong></span></li>
                                                        <?php if ($urlWa !== ''): ?>
                                                            <li><i class="bi bi-whatsapp text-success" aria-hidden="true"></i><span><a href="<?= e($urlWa) ?>" target="_blank" rel="noopener"><?= e($c['no_wa']) ?></a></span></li>
                                                        <?php endif; ?>
                                                        <?php if ($c['jumlah_paket'] !== null): ?>
                                                            <li><i class="bi bi-controller text-primary" aria-hidden="true"></i><span><strong><?= (int) $c['paket_tersedia'] ?></strong> dari <?= (int) $c['jumlah_paket'] ?> paket tersedia saat ini</span></li>
                                                        <?php endif; ?>
                                                    </ul>
                                                    <div class="d-flex gap-2 mt-auto">
                                                        <button type="submit" class="btn btn-primary btn-sm rounded-pill flex-grow-1 fw-semibold">
                                                            <?= $dipilih ? 'Lihat unit cabang ini' : 'Pilih cabang ini' ?>
                                                        </button>
                                                        <?php if ($urlPeta !== ''): ?>
                                                            <a href="<?= e($urlPeta) ?>" target="_blank" rel="noopener" class="btn btn-outline-secondary btn-sm rounded-pill" aria-label="Lihat peta <?= e($c['nama_cabang']) ?>">
                                                                <i class="bi bi-map"></i> Peta
                                                            </a>
                                                        <?php endif; ?>
                                                    </div>
                                                    <?php if ($dipilih): ?><span class="cabang-tanda"><i class="bi bi-check-circle-fill"></i> Dipilih</span><?php endif; ?>
                                                </div>
                                            </form>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($userLogin): ?>
            <div class="modal fade ps-logout-modal" id="modalKeluarPelanggan" tabindex="-1" aria-labelledby="judulModalKeluarPelanggan" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered" style="max-width: 340px;">
                    <div class="modal-content bg-white text-center px-4 py-4">
                        <div class="modal-body p-0">
                            <div class="ps-logout-ikon mb-2">
                                <i class="bi bi-box-arrow-left" aria-hidden="true"></i>
                            </div>
                            <h6 class="fw-bold text-dark mb-1" id="judulModalKeluarPelanggan">Keluar dari akun?</h6>
                            <p class="text-muted small mb-4">Anda akan keluar dari PS Rental di perangkat ini.</p>
                            <form method="POST" action="<?= e($base) ?>logout.php" class="d-grid gap-2">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn ps-logout-btn-ya">Ya, keluar</button>
                                <button type="button" class="btn ps-logout-btn-batal" data-bs-dismiss="modal">Batal</button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        <?php endif; ?>