<?php
require_once __DIR__ . '/_common.php';
require_role(['owner', 'admin', 'operator']);

$user = current_user();
[$branches, $branchId, $branch, $branchError] = admin_branch_context($pdo, $user);
$q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 80);
$rows = [];
$error = null;

if ($branchId) {
    try {
        $filters = ['s.id_cabang = :branch'];
        $params = ['branch' => $branchId];
        if ($q !== '') {
            $filters[] = '(l.id_sewa ILIKE :q1 OR u.nama ILIKE :q2 OR op.nama ILIKE :q3 OR p.nama_paket ILIKE :q4)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $params['q1'] = $params['q2'] = $params['q3'] = $params['q4'] = $like;
        }

        $statement = $pdo->prepare(
            "SELECT l.id_log, l.id_sewa, l.jenis_log, l.kondisi_unit, l.catatan, l.waktu_log,
                    u.nama AS nama_pelanggan, op.nama AS nama_operator,
                    p.nama_paket, c.nama_cabang
               FROM log_serah_terima l
               JOIN penyewaan s ON s.id_sewa = l.id_sewa
               JOIN cabang c ON c.id_cabang = s.id_cabang
               JOIN users u ON u.id_user = s.id_user
               JOIN users op ON op.id_user = l.id_operator
               JOIN paket_sewa p ON p.id_paket = s.id_paket
              WHERE " . implode(' AND ', $filters) . "
              ORDER BY l.waktu_log DESC, l.id_log DESC
              LIMIT 301"
        );
        $statement->execute($params);
        $rows = $statement->fetchAll();
    } catch (PDOException $e) {
        error_log('Log serah terima gagal dimuat: ' . $e->getMessage());
        $error = 'Log serah terima belum bisa dimuat. Coba muat ulang halaman.';
    }
}

$truncated = count($rows) > 300;
$rows = array_slice($rows, 0, 300);
admin_page_header('Log Serah Terima', 'handover', $branch, $branches, $branchId);
?>
<form method="get" class="card border-0 shadow-sm rounded-4 mb-4">
    <div class="card-body p-3 p-md-4">
        <div class="row g-2 align-items-end">
            <?php if ($branchId): ?>
                <input type="hidden" name="branch_id" value="<?= $branchId ?>">
            <?php endif; ?>
            <div class="col-md-9">
                <label class="form-label small fw-semibold" for="q">Cari riwayat</label>
                <input class="form-control" id="q" type="search" name="q" maxlength="80" value="<?= admin_escape($q) ?>" placeholder="Kode sewa, pelanggan, operator, atau paket">
            </div>
            <div class="col-md-3 d-grid">
                <button class="btn btn-primary" type="submit"><i class="bi bi-search me-1"></i> Cari</button>
            </div>
        </div>
    </div>
</form>

<?php if ($branchError): ?>
    <div class="alert alert-warning rounded-4"><?= admin_escape($branchError) ?></div>
<?php elseif ($error): ?>
    <div class="alert alert-warning rounded-4"><?= admin_escape($error) ?></div>
<?php elseif (!$rows): ?>
    <div class="card border-0 shadow-sm rounded-4"><div class="card-body p-4 text-muted">Belum ada riwayat serah terima yang cocok.</div></div>
<?php else: ?>
    <?php if ($truncated): ?>
        <div class="alert alert-info rounded-4">Hanya 300 log terbaru yang ditampilkan. Gunakan pencarian untuk mempersempit hasil.</div>
    <?php endif; ?>
    <div class="d-md-none d-flex flex-column gap-3">
        <?php foreach ($rows as $row):
            $isReturn = $row['jenis_log'] === 'pengembalian';
            $condition = match ($row['kondisi_unit']) {
                'maint' => 'Maintenance',
                'rusak' => 'Rusak',
                default => 'Baik',
            };
        ?>
            <article class="card border-0 shadow-sm rounded-4">
                <div class="card-body p-3">
                    <div class="d-flex justify-content-between gap-2">
                        <code class="text-primary fw-bold"><?= admin_escape($row['id_sewa']) ?></code>
                        <span class="badge <?= $isReturn ? 'bg-warning-subtle text-warning-emphasis' : 'bg-success-subtle text-success-emphasis' ?> rounded-pill">
                            <?= $isReturn ? 'Pengembalian' : 'Penyerahan' ?>
                        </span>
                    </div>
                    <h3 class="h6 fw-bold mt-3 mb-1"><?= admin_escape($row['nama_pelanggan']) ?></h3>
                    <p class="text-muted small mb-2"><?= admin_escape($row['nama_paket']) ?> · <?= admin_escape($row['nama_cabang']) ?></p>
                    <div class="small">
                        <div><strong>Operator:</strong> <?= admin_escape($row['nama_operator']) ?></div>
                        <div><strong>Kondisi:</strong> <?= admin_escape($condition) ?></div>
                        <div><strong>Waktu:</strong> <?= admin_escape(admin_format_datetime($row['waktu_log'])) ?></div>
                        <?php if ($row['catatan']): ?><div class="mt-2 text-muted"><?= admin_escape($row['catatan']) ?></div><?php endif; ?>
                    </div>
                </div>
            </article>
        <?php endforeach; ?>
    </div>

    <section class="card border-0 shadow-sm rounded-4 d-none d-md-block">
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr><th>Waktu</th><th>Kode sewa</th><th>Pelanggan</th><th>Paket</th><th>Jenis</th><th>Operator</th><th>Kondisi</th><th>Catatan</th></tr></thead>
                <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <td class="text-nowrap"><?= admin_escape(admin_format_datetime($row['waktu_log'])) ?></td>
                            <td><code class="text-primary"><?= admin_escape($row['id_sewa']) ?></code></td>
                            <td><?= admin_escape($row['nama_pelanggan']) ?></td>
                            <td><?= admin_escape($row['nama_paket']) ?></td>
                            <td><?= $row['jenis_log'] === 'pengembalian' ? 'Pengembalian' : 'Penyerahan' ?></td>
                            <td><?= admin_escape($row['nama_operator']) ?></td>
                            <td><?= admin_escape(match ($row['kondisi_unit']) { 'maint' => 'Maintenance', 'rusak' => 'Rusak', default => 'Baik' }) ?></td>
                            <td><?= admin_escape($row['catatan'] ?: '-') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>
<?php admin_page_footer(); ?>
