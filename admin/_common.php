<?php
require_once __DIR__ . '/../config/koneksi.php';
require_once __DIR__ . '/../includes/auth.php';
require_role(['owner', 'admin', 'operator']);

function admin_escape($value)
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function admin_flash($message = null)
{
    if ($message !== null) {
        $_SESSION['admin_flash'] = $message;
        return;
    }

    $current = $_SESSION['admin_flash'] ?? null;
    unset($_SESSION['admin_flash']);
    return $current;
}

function admin_branch_context(PDO $pdo, array $user)
{
    $isOwner = ($user['role'] ?? '') === 'owner';
    $branches = $isOwner
        ? $pdo->query('SELECT id_cabang, nama_cabang, is_active FROM cabang ORDER BY is_active DESC, nama_cabang')->fetchAll()
        : $pdo->query('SELECT id_cabang, nama_cabang, is_active FROM cabang WHERE is_active = TRUE ORDER BY nama_cabang')->fetchAll();

    $branchId = $isOwner
        ? filter_var($_REQUEST['branch_id'] ?? ($branches[0]['id_cabang'] ?? 0), FILTER_VALIDATE_INT)
        : filter_var($user['id_cabang'] ?? 0, FILTER_VALIDATE_INT);

    if (!$branchId || $branchId < 1) {
        return [$branches, 0, null, 'Cabang belum ditentukan. Pastikan akun staf memiliki cabang yang terdaftar.'];
    }

    $statement = $pdo->prepare('SELECT id_cabang, nama_cabang, is_active FROM cabang WHERE id_cabang = :id');
    $statement->execute(['id' => $branchId]);
    $branch = $statement->fetch();

    if (!$branch || (!$isOwner && (int)$branch['id_cabang'] !== (int)($user['id_cabang'] ?? 0))) {
        return [$branches, 0, null, 'Cabang yang dipilih tidak tersedia untuk akun ini.'];
    }
    if (!$isOwner && empty($branch['is_active'])) {
        return [$branches, 0, null, 'Cabang Anda sedang dinonaktifkan. Hubungi Owner untuk informasi lebih lanjut.'];
    }

    return [$branches, (int)$branch['id_cabang'], $branch, null];
}

function admin_kirim_notifikasi(PDO $pdo, int $idUser, string $judul, string $pesan, string $tautan = 'Pesanan.php'): void
{
    if ($idUser < 1) {
        return;
    }
    try {
        $pdo->exec('SAVEPOINT notif_pelanggan');
        $stmt = $pdo->prepare(
            'INSERT INTO notifikasi (id_user, judul, pesan, tautan)
             VALUES (:uid, :judul, :pesan, :tautan)'
        );
        $stmt->execute([
            'uid'    => $idUser,
            'judul'  => $judul,
            'pesan'  => $pesan,
            'tautan' => $tautan,
        ]);
        $pdo->exec('RELEASE SAVEPOINT notif_pelanggan');
    } catch (PDOException $e) {
        error_log('Kirim notifikasi pelanggan gagal: ' . $e->getMessage());
        try {
            $pdo->exec('ROLLBACK TO SAVEPOINT notif_pelanggan');
        } catch (PDOException $e2) {
        }
    }
}

function admin_branch_query($branchId)
{
    return '?branch_id=' . rawurlencode((string)$branchId);
}

function admin_money($amount)
{
    return 'Rp ' . number_format((float)$amount, 0, ',', '.');
}

function admin_format_datetime($value)
{
    if (!$value) {
        return '-';
    }

    $date = new DateTimeImmutable((string)$value, new DateTimeZone('UTC'));
    return $date->setTimezone(new DateTimeZone('Asia/Jakarta'))->format('d M Y H:i') . ' WIB';
}

function admin_unit_has_open_rental(PDO $pdo, $unitId, $exceptRentalId)
{
    $statement = $pdo->prepare(
        "SELECT 1
         FROM penyewaan_unit pu
         JOIN penyewaan s ON s.id_sewa = pu.id_sewa
         WHERE pu.id_unit = :unit
           AND pu.id_sewa <> :rental
           AND (pu.aktif = TRUE OR s.status_sewa IN ('menunggu', 'siap', 'diantar', 'sampai', 'aktif', 'habis', 'terlambat'))
         LIMIT 1"
    );
    $statement->execute(['unit' => $unitId, 'rental' => $exceptRentalId]);
    return (bool)$statement->fetchColumn();
}

/**
 * Susunan menu sidebar panel staf, satu daftar per role.
 *
 * $m(teks, ikon, file, aktif, cabang, query)
 *   teks   : nama menu
 *   ikon   : kelas Bootstrap Icons
 *   file   : halaman tujuan (satu folder dengan _common.php). Kalau file-nya belum ada,
 *            menu tampil redup dan tidak bisa diklik, lalu otomatis jadi tautan
 *            begitu file-nya dibuat.
 *   aktif  : nilai $active (argumen admin_page_header) yang menandai menu ini sedang dibuka;
 *            boleh satu nilai atau array
 *   cabang : true (bawaan) bila tautannya membawa ?branch_id=
 *   query  : parameter tambahan pada tautan
 * $g(label, ...menu) : satu grup; label null = grup tanpa judul
 *
 * Beberapa role boleh menunjuk file yang sama dengan nama menu berbeda. Pembatasan
 * isi per role tetap harus dicek di dalam halamannya (require_role / filter query).
 */
function admin_menu($role)
{
    $m = fn($teks, $ikon, $file, $aktif, $cabang = true, $query = []) => [
        'teks' => $teks, 'ikon' => $ikon, 'file' => $file, 'aktif' => (array) $aktif, 'cabang' => $cabang,
        'query' => $query,
    ];
    $g = fn($label, ...$items) => ['label' => $label, 'items' => $items];

    $menu = [
        'owner' => [
            $g(null, $m('Dashboard', 'bi-speedometer2', 'index.php', 'dashboard')),
            $g(
                'Operasional',
                $m('Monitor Penyewaan', 'bi-binoculars', 'monitor-penyewaan.php', 'monitor', false),
                $m('Stok & Status Unit', 'bi-hdd-stack', 'stok-unit.php', 'stock', false)
            ),
            $g(
                'Manajemen Cabang',
                $m('Cabang & Rekening', 'bi-geo-alt', 'cabang.php', 'branches', false),
                $m('Katalog Paket & Tarif', 'bi-tags', 'unit-ps.php', ['units', 'packages'])
            ),
            $g(
                'Keuangan',
                $m('Laporan Keuangan', 'bi-graph-up', 'laporan.php', 'reports'),
                $m('Daftar Tunggakan', 'bi-exclamation-circle', 'tunggakan.php', 'arrears')
            ),
            $g(
                'Kontrol & Akses',
                $m('Staf & Pelanggan', 'bi-people', 'pengguna.php', ['users', 'customers']),
                $m('Audit Log Aktivitas', 'bi-journal-text', 'audit-log.php', 'audit'),
                $m('Log Serah Terima', 'bi-arrow-left-right', 'serah-terima.php', 'handover')
            ),
        ],
        'admin' => [
            $g(null, $m('Dashboard Cabang', 'bi-speedometer2', 'index.php', 'dashboard')),
            $g(
                'Transaksi',
                $m('Penyewaan & Transaksi', 'bi-card-list', 'penyewaan.php', 'rentals'),
                $m('Tunggakan Denda', 'bi-exclamation-circle', 'tunggakan.php', 'arrears')
            ),
            $g(
                'Aset Cabang',
                $m('Inventaris Unit PS', 'bi-box-seam', 'unit-ps.php', 'units'),
                $m('Status Paket Cabang', 'bi-toggles', 'status-paket.php', 'packages')
            ),
            $g(
                'Laporan & Staf',
                $m('Laporan Cabang', 'bi-graph-up', 'laporan.php', 'reports'),
                $m('Riwayat Serah Terima', 'bi-arrow-left-right', 'serah-terima.php', 'handover'),
                $m('Operator & Pelanggan', 'bi-people', 'pengguna.php', ['users', 'customers'])
            ),
        ],
        'operator' => [
            $g(null, $m('Tugas Hari Ini', 'bi-list-check', 'index.php', 'dashboard')),
            $g(
                'Layanan Sewa',
                $m('Penyewaan & Kasir', 'bi-cash-coin', 'penyewaan.php', 'rentals'),
                $m('Scan Barcode / QR', 'bi-upc-scan', 'penyewaan.php', 'scanner', true, ['open_scanner' => '1']),
                $m('Denda Belum Lunas', 'bi-exclamation-circle', 'tunggakan.php', 'arrears')
            ),
            $g(
                'Informasi',
                $m('Ketersediaan Unit', 'bi-controller', 'ketersediaan.php', 'availability'),
                $m('Riwayat Selesai', 'bi-check2-circle', 'riwayat-selesai.php', 'history')
            ),
        ],
    ];

    return $menu[$role] ?? [];
}

function admin_sidebar_menu($role, $active, $branchQuery)
{
    foreach (admin_menu($role) as $grup) {
        $items = $grup['items'];
        if (!$items) {
            continue;
        }
?>
                <li>
                    <?php if ($grup['label'] !== null): ?>
                        <span class="sidebar-label"><?= admin_escape($grup['label']) ?></span>
                    <?php endif; ?>
                    <ul class="nav nav-pills flex-column gap-1">
                        <?php foreach ($items as $m):
                            $sedangAktif = in_array($active, $m['aktif'], true);
                            $adaHalaman  = is_file(__DIR__ . '/' . $m['file']);
                            $href = $m['file'] . (!empty($m['cabang']) ? $branchQuery : '');
                            if ($m['query']) {
                                $href .= (strpos($href, '?') === false ? '?' : '&') . http_build_query($m['query']);
                            }
                        ?>
                            <li>
                                <?php if ($adaHalaman): ?>
                                    <a href="<?= admin_escape($href) ?>"
                                        class="nav-link text-white d-flex align-items-center <?= $sedangAktif ? 'active shadow-sm nav-active-blue' : 'opacity-75' ?>"
                                        <?= $sedangAktif ? 'aria-current="page"' : '' ?>>
                                        <i class="bi <?= admin_escape($m['ikon']) ?> me-3" aria-hidden="true"></i> <?= admin_escape($m['teks']) ?>
                                    </a>
                                <?php else: ?>
                                    <span class="nav-link nav-link-belum text-white d-flex align-items-center" aria-disabled="true" title="Halaman belum dibuat">
                                        <i class="bi <?= admin_escape($m['ikon']) ?> me-3" aria-hidden="true"></i> <?= admin_escape($m['teks']) ?>
                                        <span class="visually-hidden">(belum tersedia)</span>
                                    </span>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </li>
        <?php
    }
}

/**
 * Tab "Staf | Pelanggan". Panggil tepat setelah admin_page_header() di
 * pengguna.php (admin_tabs_akses('users', $branchId)) dan pelanggan.php
 * (admin_tabs_akses('customers', $branchId)), karena sidebar hanya punya satu menu untuk keduanya.
 */
function admin_tabs_akses($active, $branchId)
{
    $q = $branchId ? admin_branch_query($branchId) : '';
    $labelStaf = (current_user()['role'] ?? '') === 'owner' ? 'Staf' : 'Operator';
        ?>
        <ul class="nav nav-tabs mb-3">
            <li class="nav-item"><a class="nav-link <?= $active === 'users' ? 'active' : '' ?>" href="pengguna.php<?= $q ?>"><i class="bi bi-person-badge me-1"></i> <?= $labelStaf ?></a></li>
            <li class="nav-item"><a class="nav-link <?= $active === 'customers' ? 'active' : '' ?>" href="pelanggan.php<?= $q ?>"><i class="bi bi-people me-1"></i> Pelanggan</a></li>
        </ul>
    <?php
}

function admin_page_header($title, $active, $branch, $branches, $branchId)
{
    $user = current_user();
    $pageClass = match ($active) {
        'units'      => 'page-unit-ps',
        'rentals'    => 'page-penyewaan',
        'dashboard'  => 'page-dashboard',
        'customers'  => 'page-pelanggan',
        'reports'    => 'page-laporan',
        'users'      => 'page-pengguna',
        'branches'   => 'page-cabang',
        'packages'   => 'page-paket',
        'arrears'    => 'page-tunggakan',
        'audit'      => 'page-audit',
        'handover'   => 'page-serah-terima',
        'scanner'    => 'page-penyewaan',
        'availability' => 'page-ketersediaan',
        'history'    => 'page-riwayat-selesai',
        default      => '',
    };
    $branchQuery = $branchId ? admin_branch_query($branchId) : '';
?>
    <!doctype html>
    <html lang="id">

    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?= admin_escape($title) ?> - PS Rental</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
        <link rel="stylesheet" href="../assets/css/style.css">
    </head>

    <body class="bg-light page-admin <?= $pageClass ?>">
        <div id="backdrop"></div>
        <aside id="sidebar" class="sidebar-bg d-flex flex-column p-3 text-white">
            <a href="index.php<?= $branchQuery ?>" class="d-flex align-items-center mb-5 mt-2 text-white text-decoration-none">
                <i class="bi bi-controller fs-2 me-2"></i>
                <div class="lh-sm">
                    <span class="fs-5 fw-bold d-block">PS Rental</span>
                    <small class="opacity-75 fz-70">Admin Panel</small>
                </div>
            </a>
            <ul class="nav nav-pills flex-column mb-auto gap-2">
                <?php admin_sidebar_menu($user['role'] ?? '', $active, $branchQuery); ?>
                <li class="mt-4"><a href="../logout.php" class="nav-link text-danger bg-white bg-opacity-10 border border-danger"><i class="bi bi-box-arrow-left me-3"></i> Keluar</a></li>
            </ul>
        </aside>
        <main class="p-3 p-md-4">
            <header class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4 bg-white p-3 rounded-4 shadow-sm admin-topbar">
                <div class="d-flex align-items-center gap-3 admin-topbar-title">
                    <button type="button" class="btn btn-light d-lg-none flex-shrink-0" id="menuBtn" aria-label="Buka menu"><i class="bi bi-list fs-4"></i></button>
                    <div class="min-w-0">
                        <h1 class="h4 fw-bold m-0"><?= admin_escape($title) ?></h1>
                        <small class="text-muted d-block text-truncate"><?= admin_escape($user['nama'] ?? '') ?> · <?= admin_escape(ucfirst($user['role'] ?? '')) ?></small>
                    </div>
                </div>
                <div class="d-flex align-items-center gap-2 admin-topbar-branch">
                    <?php if (($user['role'] ?? '') === 'owner' && count($branches) > 1): ?>
                        <form method="get" class="d-flex align-items-center gap-2 w-100">
                            <label for="branch_id" class="small text-muted text-nowrap">Cabang</label>
                            <select class="form-select form-select-sm" id="branch_id" name="branch_id" onchange="this.form.submit()">
                                <?php foreach ($branches as $option): ?>
                                    <option value="<?= (int)$option['id_cabang'] ?>" <?= (int)$option['id_cabang'] === $branchId ? 'selected' : '' ?>><?= admin_escape($option['nama_cabang']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </form>
                    <?php elseif ($branch): ?>
                        <span class="badge bg-primary-subtle text-primary-emphasis rounded-pill px-3 py-2"><i class="bi bi-geo-alt me-1"></i><?= admin_escape($branch['nama_cabang']) ?></span>
                    <?php endif; ?>
                </div>
            </header>
            <?php if ($message = admin_flash()): ?>
                <div class="alert alert-info alert-dismissible fade show rounded-4" role="alert">
                    <?= admin_escape($message) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Tutup"></button>
                </div>
            <?php endif; ?>
        <?php
    }

    function admin_page_footer()
    {
        ?>
        </main>
        <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
        <script>
            const sidebar = document.getElementById('sidebar');
            const backdrop = document.getElementById('backdrop');
            const menuButton = document.getElementById('menuBtn');
            if (menuButton) menuButton.addEventListener('click', () => {
                sidebar.classList.add('show');
                backdrop.classList.add('show');
                document.body.classList.add('sidebar-open');
            });
            if (backdrop) backdrop.addEventListener('click', () => {
                sidebar.classList.remove('show');
                backdrop.classList.remove('show');
                document.body.classList.remove('sidebar-open');
            });
        </script>
    </body>

    </html>
<?php
    }