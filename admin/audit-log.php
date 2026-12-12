<?php
require_once __DIR__ . '/_common.php';
require_role(['owner']);

$aksi = trim((string) ($_GET['aksi'] ?? ''));
$q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 80);
$tanggal = trim((string) ($_GET['tanggal'] ?? ''));
if ($tanggal !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
    $tanggal = '';
}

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
try {
    $actions = $pdo->query('SELECT aksi FROM audit_log GROUP BY aksi ORDER BY aksi')->fetchAll(PDO::FETCH_COLUMN);
    $sql = "SELECT a.id_audit, a.aksi, a.tabel, a.id_target, a.detail, a.ip, a.created_at,
                   u.nama AS nama_user, u.role
              FROM audit_log a
              LEFT JOIN users u ON u.id_user = a.id_user";
    if ($filters) {
        $sql .= ' WHERE ' . implode(' AND ', $filters);
    }
    $sql .= ' ORDER BY a.created_at DESC, a.id_audit DESC LIMIT 301';
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    $rows = $statement->fetchAll();
} catch (PDOException $e) {
    error_log('Audit log gagal dimuat: ' . $e->getMessage());
    $error = 'Audit log belum bisa dimuat. Coba muat ulang halaman.';
}

$truncated = count($rows) > 300;
$rows = array_slice($rows, 0, 300);
admin_page_header('Audit Log Aktivitas', 'audit', null, [], 0);
?>
<form method="get" class="card border-0 shadow-sm rounded-4 mb-4">
    <div class="card-body p-3 p-md-4">
        <div class="row g-3 align-items-end">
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
                <button class="btn btn-primary" type="submit"><i class="bi bi-search me-1"></i> Saring</button>
            </div>
        </div>
    </div>
</form>

<?php if ($error): ?>
    <div class="alert alert-warning rounded-4"><?= admin_escape($error) ?></div>
<?php elseif (!$rows): ?>
    <div class="card border-0 shadow-sm rounded-4"><div class="card-body p-4 text-muted">Tidak ada aktivitas yang cocok.</div></div>
<?php else: ?>
    <?php if ($truncated): ?>
        <div class="alert alert-info rounded-4">Hanya 300 aktivitas terbaru yang ditampilkan. Gunakan filter untuk mempersempit hasil.</div>
    <?php endif; ?>
    <section class="card border-0 shadow-sm rounded-4">
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr><th>Waktu</th><th>Pengguna</th><th>Aksi</th><th>Target</th><th>Detail</th><th>IP</th></tr></thead>
                <tbody>
                    <?php foreach ($rows as $row):
                        $detail = [];
                        if (!empty($row['detail'])) {
                            $decoded = json_decode((string) $row['detail'], true);
                            $detail = is_array($decoded) ? $decoded : [];
                        }
                    ?>
                        <tr>
                            <td class="text-nowrap"><?= admin_escape(admin_format_datetime($row['created_at'])) ?></td>
                            <td><?= admin_escape($row['nama_user'] ?: 'Sistem') ?><br><small class="text-muted"><?= admin_escape(ucfirst((string) $row['role'])) ?></small></td>
                            <td><span class="badge bg-primary-subtle text-primary-emphasis rounded-pill"><?= admin_escape($row['aksi']) ?></span></td>
                            <td><code><?= admin_escape($row['tabel'] ?: '-') ?><?= $row['id_target'] ? ' / ' . admin_escape($row['id_target']) : '' ?></code></td>
                            <td>
                                <?php if ($detail): ?>
                                    <details>
                                        <summary class="text-primary cursor-pointer"><?= count($detail) ?> data</summary>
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
                            <td><code><?= admin_escape($row['ip'] ?: '-') ?></code></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>
<?php admin_page_footer(); ?>
