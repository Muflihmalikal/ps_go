<?php
require_once __DIR__ . '/_common.php';
require_role(['owner', 'admin', 'operator']);

$user = current_user();
[$branches, $branchId, $branch, $branchError] = admin_branch_context($pdo, $user);

$isMobile = isset($_GET['per_page'])
    ? ((int) $_GET['per_page'] === 2)
    : (isset($_COOKIE['ps_per_page']) && (int) $_COOKIE['ps_per_page'] === 2);

$defaultPerPage = $isMobile ? 2 : 5;
$perPage = (int) ($_GET['per_page'] ?? $defaultPerPage);
if (!in_array($perPage, [2, 5], true)) {
    $perPage = $defaultPerPage;
}
$hal = max(1, (int) ($_GET['hal'] ?? 1));

$makeReturnUrl = function (int $targetPage = 1) use ($branchId, $perPage): string {
    $params = array_filter([
        'branch_id' => $branchId ?: null,
        'per_page'  => $perPage,
        'hal'       => $targetPage > 1 ? $targetPage : null,
    ]);
    $query = http_build_query($params);
    return 'tunggakan.php' . ($query !== '' ? '?' . $query : '');
};

$returnUrl = $makeReturnUrl($hal);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$branchId || !verify_csrf_token()) {
        admin_flash(!$branchId ? ($branchError ?: 'Cabang belum ditentukan.') : 'Form kedaluwarsa. Muat ulang halaman lalu coba lagi.');
    } else {
        $action = (string) ($_POST['action'] ?? '');
        $rentalId = trim((string) ($_POST['id_sewa'] ?? ''));
        try {
            if ($action !== 'pay_fine') {
                throw new InvalidArgumentException('Aksi tunggakan tidak dikenali.');
            }
            if (!preg_match('/^[A-Z0-9]{2,5}-\d{8}-\d{4,}$/', $rentalId)) {
                throw new InvalidArgumentException('Kode pesanan tidak valid.');
            }

            $pdo->beginTransaction();
            $statement = $pdo->prepare(
                'SELECT d.id_denda, d.status_denda, s.id_user, s.id_cabang
                   FROM denda d
                   JOIN penyewaan s ON s.id_sewa = d.id_sewa
                  WHERE d.id_sewa = :rental AND s.id_cabang = :branch
                  FOR UPDATE'
            );
            $statement->execute(['rental' => $rentalId, 'branch' => $branchId]);
            $fine = $statement->fetch();
            if (!$fine || $fine['status_denda'] !== 'belum_bayar') {
                throw new InvalidArgumentException('Tunggakan tidak ditemukan atau sudah dibayar.');
            }

            $update = $pdo->prepare(
                "UPDATE denda
                    SET status_denda = 'lunas', waktu_bayar = CURRENT_TIMESTAMP, id_operator_bayar = :operator
                  WHERE id_denda = :id AND status_denda = 'belum_bayar'"
            );
            $update->execute(['operator' => (int) $user['id_user'], 'id' => (int) $fine['id_denda']]);
            if ($update->rowCount() !== 1) {
                throw new InvalidArgumentException('Status tunggakan berubah. Muat ulang halaman.');
            }

            $pdo->prepare(
                "INSERT INTO audit_log (id_user, aksi, tabel, id_target, detail, ip)
                 VALUES (:user, 'bayar_denda', 'denda', :target, CAST(:detail AS jsonb), :ip)"
            )->execute([
                'user' => (int) $user['id_user'],
                'target' => $rentalId,
                'detail' => json_encode(['sumber' => 'halaman_tunggakan'], JSON_UNESCAPED_UNICODE),
                'ip' => client_ip(),
            ]);
            admin_kirim_notifikasi(
                $pdo,
                (int) $fine['id_user'],
                'Denda Lunas',
                'Pembayaran denda untuk pesanan #' . $rentalId . ' telah dikonfirmasi lunas.'
            );
            $pdo->commit();
            admin_flash('Pembayaran denda #' . $rentalId . ' berhasil dicatat lunas.');
        } catch (InvalidArgumentException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            admin_flash($e->getMessage());
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Pembayaran tunggakan gagal: ' . $e->getMessage());
            admin_flash('Tunggakan gagal diperbarui. Silakan coba kembali.');
        }
    }
    header('Location: ' . $returnUrl);
    exit;
}

$arrears = [];
$summary = ['jumlah' => 0, 'total' => 0.0];
$pagination = [
    'page'        => 1,
    'per_page'    => $perPage,
    'total_items' => 0,
    'total_pages' => 1,
];
$error = null;

if ($branchId) {
    try {
        $summaryStmt = $pdo->prepare(
            "SELECT COUNT(*) AS jumlah,
                    COALESCE(SUM(d.total_denda), 0) AS total
               FROM denda d
               JOIN penyewaan s ON s.id_sewa = d.id_sewa
              WHERE d.status_denda = 'belum_bayar' AND s.id_cabang = :branch"
        );
        $summaryStmt->execute(['branch' => $branchId]);
        $summaryRow = $summaryStmt->fetch() ?: [];

        $totalItems = (int) ($summaryRow['jumlah'] ?? 0);
        $totalPages = max(1, (int) ceil($totalItems / $perPage));
        $halValid   = min($hal, $totalPages);
        $offset     = ($halValid - 1) * $perPage;
        $returnUrl  = $makeReturnUrl($halValid);

        $statement = $pdo->prepare(
            "SELECT d.id_denda, d.id_sewa, d.keterlambatan_jam, d.total_denda, d.created_at,
                    s.id_cabang, c.nama_cabang, u.nama AS nama_pelanggan,
                    p.nama_paket, u.no_wa
               FROM denda d
               JOIN penyewaan s ON s.id_sewa = d.id_sewa
               JOIN cabang c ON c.id_cabang = s.id_cabang
               JOIN users u ON u.id_user = s.id_user
               JOIN paket_sewa p ON p.id_paket = s.id_paket
              WHERE d.status_denda = 'belum_bayar' AND s.id_cabang = :branch
              ORDER BY d.created_at ASC, d.id_denda ASC
              LIMIT :limit OFFSET :offset"
        );
        $statement->bindValue('branch', $branchId, PDO::PARAM_INT);
        $statement->bindValue('limit', $perPage, PDO::PARAM_INT);
        $statement->bindValue('offset', $offset, PDO::PARAM_INT);
        $statement->execute();
        $arrears = $statement->fetchAll();

        $summary = [
            'jumlah' => $totalItems,
            'total'  => (float) ($summaryRow['total'] ?? 0),
        ];
        $pagination = [
            'page'        => $halValid,
            'per_page'    => $perPage,
            'total_items' => $totalItems,
            'total_pages' => $totalPages,
        ];
    } catch (PDOException $e) {
        error_log('Daftar tunggakan gagal dimuat: ' . $e->getMessage());
        $error = 'Daftar tunggakan belum bisa dimuat. Coba muat ulang halaman.';
    }
}

$makePageUrl = function (int $targetPage) use ($branchId, $perPage): string {
    $params = array_filter([
        'branch_id' => $branchId ?: null,
        'per_page'  => $perPage,
        'hal'       => $targetPage > 1 ? $targetPage : null,
    ]);
    return '?' . http_build_query($params);
};

$tunggakanKpi = [
    [
        'tone'  => 'amber',
        'icon'  => 'bi-hourglass-split',
        'label' => 'Jumlah Tunggakan',
        'value' => number_format((int) $summary['jumlah'], 0, ',', '.'),
        'ket'   => 'Denda belum lunas pada cabang ini',
        'cls'   => '',
    ],
    [
        'tone'  => 'koral',
        'icon'  => 'bi-exclamation-circle',
        'label' => 'Total Belum Dibayar',
        'value' => admin_money($summary['total']),
        'ket'   => 'Akumulasi tagihan denda aktif',
        'cls'   => 'text-danger',
    ],
];

admin_page_header('Daftar Tunggakan', 'arrears', $branch, $branches, $branchId);
?>
<style>
    .ps-tgk-kpi {
        text-align: left;
        display: flex;
        flex-direction: column;
        gap: 6px;
        border-left-width: 4px !important;
        border-left-style: solid !important;
    }
    .ps-tgk-kpi-amber {
        border-left-color: #d97706 !important;
        background: linear-gradient(180deg, rgba(245, 158, 11, 0.08) 0%, #ffffff 48%);
    }
    .ps-tgk-kpi-koral {
        border-left-color: #dc2626 !important;
        background: linear-gradient(180deg, rgba(220, 38, 38, 0.08) 0%, #ffffff 48%);
    }
    .ps-tgk-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        font-size: 0.78rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.03em;
        color: #4b5563;
    }
    .ps-tgk-ikon {
        width: 30px;
        height: 30px;
        border-radius: 999px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        font-size: 0.95rem;
    }
    .ps-tgk-kpi-amber .ps-tgk-ikon {
        background: rgba(245, 158, 11, 0.16);
        color: #b45309;
    }
    .ps-tgk-kpi-koral .ps-tgk-ikon {
        background: rgba(220, 38, 38, 0.14);
        color: #b91c1c;
    }
    .ps-tgk-nilai {
        font-size: 1.5rem;
        font-weight: 800;
        line-height: 1.2;
        color: #111827;
        text-align: left;
    }
    .ps-tgk-ket {
        font-size: 0.8rem;
        color: #6b7280;
        text-align: left;
    }
    .ps-pager-group {
        display: inline-flex;
        align-items: stretch;
        border-radius: 6px;
        overflow: hidden;
        border: 1px solid #d1d5db;
        background: #ffffff;
    }
    .ps-pager-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 34px;
        height: 34px;
        padding: 0 10px;
        font-size: 0.875rem;
        font-weight: 500;
        text-decoration: none;
        color: #0d6efd;
        background: #ffffff;
        border-right: 1px solid #d1d5db;
        line-height: 1;
    }
    .ps-pager-btn:last-child {
        border-right: none;
    }
    .ps-pager-btn:hover:not(.is-disabled):not(.is-active) {
        background: #f3f4f6;
        color: #0a58ca;
    }
    .ps-pager-btn.is-active {
        background: #0d6efd;
        color: #ffffff;
        font-weight: 600;
    }
    .ps-pager-btn.is-disabled {
        background: #f3f4f6;
        color: #6b7280;
        pointer-events: none;
    }
</style>

<div class="row g-3 mb-4">
    <?php foreach ($tunggakanKpi as $item): ?>
        <div class="col-6 col-lg-4">
            <div class="card border-0 shadow-sm rounded-4 h-100 ps-tgk-kpi ps-tgk-kpi-<?= $item['tone'] ?>">
                <div class="card-body p-4 d-flex flex-column justify-content-between text-start">
                    <div class="ps-tgk-head">
                        <span><?= admin_escape($item['label']) ?></span>
                        <span class="ps-tgk-ikon"><i class="bi <?= $item['icon'] ?>" aria-hidden="true"></i></span>
                    </div>
                    <div class="ps-tgk-nilai tnum my-2 <?= $item['cls'] ?>"><?= admin_escape($item['value']) ?></div>
                    <div class="ps-tgk-ket"><?= admin_escape($item['ket']) ?></div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<?php if ($branchError): ?>
    <div class="alert alert-warning rounded-4"><?= admin_escape($branchError) ?></div>
<?php elseif ($error): ?>
    <div class="alert alert-warning rounded-4"><?= admin_escape($error) ?></div>
<?php elseif (!$arrears): ?>
    <div class="card border-0 shadow-sm rounded-4">
        <div class="card-body p-4 text-center text-muted">
            <i class="bi bi-check-circle fs-2 text-success d-block mb-2"></i>
            Tidak ada denda yang belum dibayar pada cabang ini.
        </div>
    </div>
<?php else: ?>
    <div class="d-md-none d-flex flex-column gap-3">
        <?php foreach ($arrears as $fine): ?>
            <article class="card border-0 shadow-sm rounded-4">
                <div class="card-body p-3">
                    <div class="d-flex justify-content-between gap-2">
                        <code class="text-primary fw-bold"><?= admin_escape($fine['id_sewa']) ?></code>
                        <span class="badge bg-danger-subtle text-danger-emphasis rounded-pill">Belum lunas</span>
                    </div>
                    <h3 class="h6 fw-bold mt-3 mb-1"><?= admin_escape($fine['nama_pelanggan']) ?></h3>
                    <p class="text-muted small mb-2 tnum"><?= admin_escape($fine['nama_paket']) ?> · <?= (int) $fine['keterlambatan_jam'] ?> jam terlambat</p>
                    <div class="d-flex justify-content-between align-items-center border-top pt-3">
                        <strong class="text-danger tnum"><?= admin_escape(admin_money($fine['total_denda'])) ?></strong>
                        <form method="post" onsubmit="return confirm('Pastikan pembayaran denda sudah diterima. Tandai sebagai lunas?')">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="pay_fine">
                            <input type="hidden" name="id_sewa" value="<?= admin_escape($fine['id_sewa']) ?>">
                            <input type="hidden" name="branch_id" value="<?= $branchId ?>">
                            <button class="btn btn-sm btn-success rounded-pill" type="submit">Tandai lunas</button>
                        </form>
                    </div>
                </div>
            </article>
        <?php endforeach; ?>
    </div>

    <section class="card border-0 shadow-sm rounded-4 d-none d-md-block">
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead>
                    <tr>
                        <th>Kode sewa</th>
                        <th>Pelanggan</th>
                        <th>Paket</th>
                        <th>Keterlambatan</th>
                        <th>Nilai denda</th>
                        <th>Dicatat</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($arrears as $fine): ?>
                        <tr>
                            <td><code class="text-primary"><?= admin_escape($fine['id_sewa']) ?></code></td>
                            <td><?= admin_escape($fine['nama_pelanggan']) ?></td>
                            <td><?= admin_escape($fine['nama_paket']) ?></td>
                            <td class="tnum"><?= (int) $fine['keterlambatan_jam'] ?> jam</td>
                            <td class="fw-bold text-danger tnum"><?= admin_escape(admin_money($fine['total_denda'])) ?></td>
                            <td class="tnum"><?= admin_escape(admin_format_datetime($fine['created_at'])) ?></td>
                            <td class="text-end">
                                <form method="post" onsubmit="return confirm('Pastikan pembayaran denda sudah diterima. Tandai sebagai lunas?')">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="pay_fine">
                                    <input type="hidden" name="id_sewa" value="<?= admin_escape($fine['id_sewa']) ?>">
                                    <input type="hidden" name="branch_id" value="<?= $branchId ?>">
                                    <button class="btn btn-sm btn-outline-success rounded-pill" type="submit">Tandai lunas</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <?php if ($pagination['total_pages'] > 1): ?>
        <nav class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3 pt-3" style="border-top: 1px solid var(--ps-surface-high, #e5e7eb);" aria-label="Navigasi halaman daftar tunggakan">
            <span class="text-muted small tnum">
                Halaman <?= (int) $pagination['page'] ?> dari <?= (int) $pagination['total_pages'] ?> · <?= (int) $pagination['total_items'] ?> tunggakan
            </span>
            <div class="ps-pager-group tnum" role="group" aria-label="Halaman">
                <a href="<?= admin_escape($makePageUrl(max(1, $pagination['page'] - 1))) ?>"
                   class="ps-pager-btn <?= $pagination['page'] <= 1 ? 'is-disabled' : '' ?>"
                   <?= $pagination['page'] <= 1 ? 'aria-disabled="true" tabindex="-1"' : '' ?>
                   aria-label="Halaman sebelumnya">«</a>
                <?php for ($i = 1; $i <= $pagination['total_pages']; $i++): ?>
                    <a href="<?= admin_escape($makePageUrl($i)) ?>"
                       class="ps-pager-btn <?= $i === (int) $pagination['page'] ? 'is-active' : '' ?>"
                       <?= $i === (int) $pagination['page'] ? 'aria-current="page"' : '' ?>>
                        <?= $i ?>
                    </a>
                <?php endfor; ?>
                <a href="<?= admin_escape($makePageUrl(min($pagination['total_pages'], $pagination['page'] + 1))) ?>"
                   class="ps-pager-btn <?= $pagination['page'] >= $pagination['total_pages'] ? 'is-disabled' : '' ?>"
                   <?= $pagination['page'] >= $pagination['total_pages'] ? 'aria-disabled="true" tabindex="-1"' : '' ?>
                   aria-label="Halaman berikutnya">»</a>
            </div>
        </nav>
    <?php endif; ?>
<?php endif; ?>

<?php if ($branchId && !$error): ?>
    <script>
        (function() {
            'use strict';
            var mq = window.matchMedia('(max-width: 767.98px)');
            var desired = mq.matches ? 2 : 5;
            document.cookie = 'ps_per_page=' + desired + '; path=/; SameSite=Lax';

            var url = new URL(window.location.href);
            var currentPerPage = parseInt(url.searchParams.get('per_page') || '0', 10);
            if (currentPerPage !== desired) {
                url.searchParams.set('per_page', String(desired));
                url.searchParams.delete('hal');
                window.location.replace(url.toString());
            }
        })();
    </script>
<?php endif; ?>
<?php admin_page_footer(); ?>