<?php
require_once __DIR__ . '/_common.php';
require_role(['owner']);

$aksi = trim((string) ($_GET['aksi'] ?? ''));
$q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 80);
$tanggal = trim((string) ($_GET['tanggal'] ?? ''));
if ($tanggal !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
    $tanggal = '';
}

$isMobileView = isset($_GET['per_page'])
    ? ((int) $_GET['per_page'] === 5)
    : (isset($_COOKIE['ps_audit_per_page']) && (int) $_COOKIE['ps_audit_per_page'] === 5);

$defaultPerPage = $isMobileView ? 5 : 7;
$perPage = (int) ($_GET['per_page'] ?? $defaultPerPage);
if (!in_array($perPage, [5, 7], true)) {
    $perPage = $defaultPerPage;
}
$hal = max(1, (int) ($_GET['hal'] ?? 1));

$filters = [];
$params = [];
if ($aksi !== '') {
    $filters[] = 'a.aksi = :aksi';
    $params['aksi'] = $aksi;
}
if ($tanggal !== '') {
    $filters[] = "a.created_at >= CAST(:tanggal AS date) AND a.created_at < CAST(:tanggal AS date) + interval '1 day'";
    $params['tanggal'] = $tanggal;
}
if ($q !== '') {
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $filters[] = '(a.aksi ILIKE :q1 OR a.tabel ILIKE :q2 OR a.id_target ILIKE :q3 OR a.ip ILIKE :q4 OR u.nama ILIKE :q5 OR CAST(a.detail AS text) ILIKE :q6)';
    $params['q1'] = $params['q2'] = $params['q3'] = $params['q4'] = $params['q5'] = $params['q6'] = $like;
}

$rows = [];
$actions = [];
$error = null;
$totalItems = 0;
$totalPages = 1;

try {
    $actions = $pdo->query('SELECT aksi FROM audit_log GROUP BY aksi ORDER BY aksi')->fetchAll(PDO::FETCH_COLUMN);

    $fromSql = 'FROM audit_log a LEFT JOIN users u ON u.id_user = a.id_user';
    $whereSql = $filters ? ' WHERE ' . implode(' AND ', $filters) : '';

    $stCount = $pdo->prepare("SELECT COUNT(*) {$fromSql}{$whereSql}");
    $stCount->execute($params);
    $totalItems = (int) $stCount->fetchColumn();
    $totalPages = max(1, (int) ceil($totalItems / $perPage));
    if ($hal > $totalPages) {
        $hal = $totalPages;
    }
    $offset = ($hal - 1) * $perPage;

    $sql = "SELECT a.id_audit, a.aksi, a.tabel, a.id_target, a.detail, a.ip, a.created_at,
                   u.nama AS nama_user, u.role
              {$fromSql}
              {$whereSql}
              ORDER BY a.created_at DESC, a.id_audit DESC
              LIMIT :limit OFFSET :offset";
    $statement = $pdo->prepare($sql);
    foreach ($params as $key => $value) {
        $statement->bindValue($key, $value);
    }
    $statement->bindValue('limit', $perPage, PDO::PARAM_INT);
    $statement->bindValue('offset', $offset, PDO::PARAM_INT);
    $statement->execute();
    $rows = $statement->fetchAll();
} catch (PDOException $e) {
    error_log('Audit log gagal dimuat: ' . $e->getMessage());
    $error = 'Audit log belum bisa dimuat. Coba muat ulang halaman.';
}

$makePageUrl = function (int $targetPage) use ($aksi, $tanggal, $q, $perPage): string {
    $params = array_filter([
        'aksi'     => $aksi !== '' ? $aksi : null,
        'tanggal'  => $tanggal !== '' ? $tanggal : null,
        'q'        => $q !== '' ? $q : null,
        'per_page' => $perPage,
        'hal'      => $targetPage > 1 ? $targetPage : null,
    ]);
    return 'audit-log.php' . ($params ? '?' . http_build_query($params) : '');
};

$sekarang = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('d M Y H:i') . ' WIB';

admin_page_header('Audit Log Aktivitas', 'audit', null, [], 0);
?>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Instrument+Sans:wght@400;500;600&family=Mulish:wght@600;700;800&family=Source+Code+Pro:wght@500;600&display=swap">
<style>
    .ps-kpi-selaras {
        text-align: left;
        display: flex;
        flex-direction: column;
        gap: 6px;
        border-left-width: 4px !important;
        border-left-style: solid !important;
        border-radius: 12px;
        box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
    }
    .ps-kpi-selaras.ps-kpi-amber {
        border-left-color: #d97706 !important;
        background: linear-gradient(180deg, rgba(245, 158, 11, 0.08) 0%, #ffffff 48%) !important;
    }
    .ps-kpi-selaras.ps-kpi-biru {
        border-left-color: #0d6efd !important;
        background: linear-gradient(180deg, rgba(13, 110, 253, 0.08) 0%, #ffffff 48%) !important;
    }
    .ps-kpi-selaras.ps-kpi-hijau {
        border-left-color: #16a34a !important;
        background: linear-gradient(180deg, rgba(22, 163, 74, 0.08) 0%, #ffffff 48%) !important;
    }
    .ps-kpi-selaras .ps-kpi-ikon {
        width: 30px;
        height: 30px;
        border-radius: 999px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        font-size: 0.95rem;
    }
    .ps-kpi-selaras.ps-kpi-amber .ps-kpi-ikon {
        background: rgba(245, 158, 11, 0.16);
        color: #b45309;
    }
    .ps-kpi-selaras.ps-kpi-biru .ps-kpi-ikon {
        background: rgba(13, 110, 253, 0.14);
        color: #0d6efd;
    }
    .ps-kpi-selaras.ps-kpi-hijau .ps-kpi-ikon {
        background: rgba(22, 163, 74, 0.14);
        color: #15803d;
    }
    .ps-tabel-bersih {
        background-color: #ffffff;
    }
    .ps-tabel-bersih thead th {
        background-color: #f8f9fa !important;
        color: #111827 !important;
        font-size: 0.78rem;
        font-weight: 600;
        letter-spacing: 0.03em;
        border-bottom: 1px solid #e9ecef !important;
        background-image: none !important;
        box-shadow: none !important;
    }
    .ps-tabel-bersih tbody tr,
    .ps-tabel-bersih tbody th,
    .ps-tabel-bersih tbody td {
        background-color: #ffffff !important;
        background-image: none !important;
        box-shadow: none !important;
    }
    .ps-tabel-bersih tbody tr:hover th,
    .ps-tabel-bersih tbody tr:hover td {
        background-color: #f8f9fa !important;
    }
    .ps-tabel-bersih .ps-mono {
        background: transparent !important;
        padding: 0 !important;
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

<div class="dash">
    <section class="ps-hero" aria-label="Audit log aktivitas">
        <div>
            <h2>Audit Log Aktivitas</h2>
            <p class="ps-hero-ket">Riwayat tindakan pengguna dan sistem di seluruh cabang · hanya baca</p>
            <div class="ps-hero-meta">
                <span class="ps-pil"><i class="bi bi-shield-check" aria-hidden="true"></i> Owner</span>
                <span class="ps-pil tnum"><i class="bi bi-clock" aria-hidden="true"></i> <?= admin_escape($sekarang) ?></span>
            </div>
        </div>
        <?php if ($aksi !== '' || $tanggal !== '' || $q !== ''): ?>
            <nav class="ps-chip-group" aria-label="Reset filter">
                <a href="audit-log.php<?= $perPage !== $defaultPerPage ? '?per_page=' . (int) $perPage : '' ?>" class="ps-chip">
                    <i class="bi bi-x-circle" aria-hidden="true"></i> Reset filter
                </a>
            </nav>
        <?php endif; ?>
    </section>

    <?php if ($error): ?>
        <div class="alert alert-warning" role="alert"><?= admin_escape($error) ?></div>
    <?php else: ?>
        <section class="ps-card" aria-labelledby="judulFilterAudit">
            <div class="ps-card-head">
                <div>
                    <h3 class="ps-card-judul" id="judulFilterAudit">Saring Audit Log</h3>
                    <p class="ps-card-ket">Saring berdasarkan jenis aksi, tanggal, atau kata kunci</p>
                </div>
            </div>
            <form method="get" class="row g-3 align-items-end">
                <input type="hidden" name="per_page" value="<?= (int) $perPage ?>">
                <div class="col-md-3">
                    <label class="form-label small fw-semibold" for="aksi">Jenis aksi</label>
                    <select class="form-select" id="aksi" name="aksi">
                        <option value="">Semua aksi</option>
                        <?php foreach ($actions as $option): ?>
                            <option value="<?= admin_escape($option) ?>" <?= $aksi === $option ? 'selected' : '' ?>><?= admin_escape($option) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-semibold" for="tanggal">Tanggal</label>
                    <input class="form-control" id="tanggal" type="date" name="tanggal" value="<?= admin_escape($tanggal) ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-semibold" for="q">Pencarian</label>
                    <input class="form-control" id="q" type="search" name="q" maxlength="80" value="<?= admin_escape($q) ?>" placeholder="Aksi, tabel, target, pengguna, atau IP">
                </div>
                <div class="col-md-2 d-grid">
                    <button class="btn btn-primary" type="submit"><i class="bi bi-search me-1" aria-hidden="true"></i> Saring</button>
                </div>
            </form>
        </section>

        <section class="ps-card" aria-labelledby="judulDaftarAudit">
            <div class="ps-card-head">
                <div>
                    <h3 class="ps-card-judul" id="judulDaftarAudit">Daftar Aktivitas</h3>
                    <p class="ps-card-ket">Diurutkan dari aktivitas terbaru · <?= (int) $perPage ?> data per halaman</p>
                </div>
                <span class="ps-card-angka"><?= (int) $totalItems ?> data</span>
            </div>

            <?php if (!$rows): ?>
                <p class="ps-kosong">Tidak ada aktivitas yang cocok.</p>
            <?php else: ?>
                <!-- Mobile (< md): Card -->
                <div class="d-md-none ps-daftar-mobile">
                    <?php foreach ($rows as $row):
                        $detail = [];
                        if (!empty($row['detail'])) {
                            $decoded = json_decode((string) $row['detail'], true);
                            $detail = is_array($decoded) ? $decoded : [];
                        }
                    ?>
                        <article class="ps-item">
                            <div class="ps-item-atas">
                                <span class="ps-badge ps-badge-biru"><?= admin_escape($row['aksi']) ?></span>
                                <span class="ps-sub tnum" style="margin-top: 0;"><?= admin_escape(admin_format_datetime($row['created_at'])) ?></span>
                            </div>
                            <div class="ps-baris">
                                <span>Pengguna</span>
                                <span><?= admin_escape($row['nama_user'] ?: 'Sistem') ?><?= $row['role'] ? ' (' . admin_escape(ucfirst((string) $row['role'])) . ')' : '' ?></span>
                            </div>
                            <div class="ps-baris">
                                <span>Target</span>
                                <span class="ps-mono" style="text-align: right;"><?= admin_escape($row['tabel'] ?: '-') ?><?= $row['id_target'] ? ' / ' . admin_escape($row['id_target']) : '' ?></span>
                            </div>
                            <div class="ps-baris">
                                <span>IP</span>
                                <span class="ps-mono" style="text-align: right;"><?= admin_escape($row['ip'] ?: '-') ?></span>
                            </div>
                            <?php if ($detail): ?>
                                <div class="mt-2 pt-2" style="border-top: 1px solid var(--ps-surface-high);">
                                    <details>
                                        <summary class="text-primary small fw-semibold"><?= count($detail) ?> detail data</summary>
                                        <div class="small mt-2">
                                            <?php foreach ($detail as $key => $value): ?>
                                                <div><strong><?= admin_escape($key) ?>:</strong> <?= admin_escape(is_bool($value) ? ($value ? 'Ya' : 'Tidak') : (is_scalar($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE))) ?></div>
                                            <?php endforeach; ?>
                                        </div>
                                    </details>
                                </div>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>

                <div class="d-none d-md-block ps-tabel-bungkus" style="margin-top: 0;">
                    <table class="ps-tabel ps-tabel-lega ps-tabel-bersih">
                        <thead>
                            <tr>
                                <th scope="col">Waktu</th>
                                <th scope="col">Pengguna</th>
                                <th scope="col">Aksi</th>
                                <th scope="col">Target</th>
                                <th scope="col">Detail</th>
                                <th scope="col">IP</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rows as $row):
                                $detail = [];
                                if (!empty($row['detail'])) {
                                    $decoded = json_decode((string) $row['detail'], true);
                                    $detail = is_array($decoded) ? $decoded : [];
                                }
                            ?>
                                <tr>
                                    <td class="text-nowrap tnum"><?= admin_escape(admin_format_datetime($row['created_at'])) ?></td>
                                    <td>
                                        <?= admin_escape($row['nama_user'] ?: 'Sistem') ?>
                                        <?php if ($row['role']): ?><span class="ps-sub"><?= admin_escape(ucfirst((string) $row['role'])) ?></span><?php endif; ?>
                                    </td>
                                    <td><span class="ps-badge ps-badge-biru"><?= admin_escape($row['aksi']) ?></span></td>
                                    <td><span class="ps-mono"><?= admin_escape($row['tabel'] ?: '-') ?><?= $row['id_target'] ? ' / ' . admin_escape($row['id_target']) : '' ?></span></td>
                                    <td>
                                        <?php if ($detail): ?>
                                            <details>
                                                <summary class="text-primary small fw-semibold"><?= count($detail) ?> data</summary>
                                                <div class="small mt-2">
                                                    <?php foreach ($detail as $key => $value): ?>
                                                        <div><strong><?= admin_escape($key) ?>:</strong> <?= admin_escape(is_bool($value) ? ($value ? 'Ya' : 'Tidak') : (is_scalar($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE))) ?></div>
                                                    <?php endforeach; ?>
                                                </div>
                                            </details>
                                        <?php else: ?>
                                            <span class="text-muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="ps-mono"><?= admin_escape($row['ip'] ?: '-') ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($totalPages > 1): ?>
                    <nav class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3 pt-3" style="border-top: 1px solid var(--ps-surface-high);" aria-label="Navigasi halaman audit log">
                        <span class="ps-card-ket tnum">
                            Halaman <?= (int) $hal ?> dari <?= (int) $totalPages ?> · <?= (int) $totalItems ?> aktivitas
                        </span>
                        <div class="ps-pager-group tnum" role="group" aria-label="Halaman">
                            <a href="<?= admin_escape($makePageUrl(max(1, $hal - 1))) ?>"
                               class="ps-pager-btn <?= $hal <= 1 ? 'is-disabled' : '' ?>"
                               <?= $hal <= 1 ? 'aria-disabled="true" tabindex="-1"' : '' ?>
                               aria-label="Halaman sebelumnya">«</a>
                            <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                                <a href="<?= admin_escape($makePageUrl($i)) ?>"
                                   class="ps-pager-btn <?= $i === (int) $hal ? 'is-active' : '' ?>"
                                   <?= $i === (int) $hal ? 'aria-current="page"' : '' ?>>
                                    <?= $i ?>
                                </a>
                            <?php endfor; ?>
                            <a href="<?= admin_escape($makePageUrl(min($totalPages, $hal + 1))) ?>"
                               class="ps-pager-btn <?= $hal >= $totalPages ? 'is-disabled' : '' ?>"
                               <?= $hal >= $totalPages ? 'aria-disabled="true" tabindex="-1"' : '' ?>
                               aria-label="Halaman berikutnya">»</a>
                        </div>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</div>

<script>
    (function() {
        'use strict';
        var mq = window.matchMedia('(max-width: 767.98px)');
        var desired = mq.matches ? 5 : 7;
        document.cookie = 'ps_audit_per_page=' + desired + '; path=/; SameSite=Lax';

        var url = new URL(window.location.href);
        var currentPerPage = parseInt(url.searchParams.get('per_page') || '0', 10);
        if (currentPerPage !== desired) {
            url.searchParams.set('per_page', String(desired));
            url.searchParams.delete('hal');
            window.location.replace(url.toString());
        }
    })();
</script>
<?php admin_page_footer(); ?>