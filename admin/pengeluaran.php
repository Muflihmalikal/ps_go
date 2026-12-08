<?php
require_once __DIR__ . '/_common.php';
require_role(['owner', 'admin']);

$user = current_user();
[$branches, $branchId, $branch, $branchError] = admin_branch_context($pdo, $user);
$returnUrl = 'pengeluaran.php' . ($branchId ? admin_branch_query($branchId) : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$branchId || !verify_csrf_token()) {
        admin_flash(!$branchId ? ($branchError ?: 'Cabang belum ditentukan.') : 'Form kedaluwarsa. Muat ulang halaman, lalu coba lagi.');
        header('Location: ' . $returnUrl);
        exit;
    }

    $category = trim((string)($_POST['kategori'] ?? ''));
    $amount = filter_var($_POST['jumlah_biaya'] ?? null, FILTER_VALIDATE_FLOAT);
    $description = trim((string)($_POST['keterangan'] ?? ''));
    $date = trim((string)($_POST['tanggal'] ?? ''));
    $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    $dateErrors = DateTimeImmutable::getLastErrors();

    if ($category === '' || strlen($category) > 100) {
        admin_flash('Kategori wajib diisi dan maksimal 100 karakter.');
    } elseif ($amount === false || $amount <= 0 || $amount > 9999999999.99) {
        admin_flash('Jumlah pengeluaran harus lebih dari Rp 0 dan tidak melebihi batas.');
    } elseif (strlen($description) > 2000) {
        admin_flash('Keterangan maksimal 2.000 karakter.');
    } elseif (!$parsedDate || ($dateErrors !== false && ($dateErrors['warning_count'] || $dateErrors['error_count'])) || $parsedDate->format('Y-m-d') !== $date) {
        admin_flash('Tanggal pengeluaran tidak valid.');
    } else {
        try {
            $insert = $pdo->prepare(
                'INSERT INTO pengeluaran (id_cabang, id_operator, kategori, jumlah_biaya, keterangan, tanggal)
                 VALUES (:branch, :user, :category, :amount, :description, :date)'
            );
            $insert->execute([
                'branch' => $branchId,
                'user' => (int)$user['id_user'],
                'category' => $category,
                'amount' => $amount,
                'description' => $description !== '' ? $description : null,
                'date' => $date,
            ]);
            admin_flash('Pengeluaran berhasil dicatat.');
        } catch (PDOException $e) {
            error_log('Pencatatan pengeluaran gagal: ' . $e->getMessage());
            admin_flash('Pengeluaran gagal disimpan. Silakan coba kembali.');
        }
    }
    header('Location: ' . $returnUrl);
    exit;
}

$expenses = [];
$monthTotal = 0;
if ($branchId) {
    $expenseQuery = $pdo->prepare(
        "SELECT e.kategori, e.jumlah_biaya, e.keterangan, e.tanggal, u.nama AS pencatat
           FROM pengeluaran e
           JOIN users u ON u.id_user = e.id_operator
          WHERE e.id_cabang = :branch
            AND e.tanggal >= date_trunc('month', CURRENT_DATE)::date
            AND e.tanggal < (date_trunc('month', CURRENT_DATE) + INTERVAL '1 month')::date
          ORDER BY e.tanggal DESC, e.id_pengeluaran DESC
          LIMIT 100"
    );
    $expenseQuery->execute(['branch' => $branchId]);
    $expenses = $expenseQuery->fetchAll();
    $totalQuery = $pdo->prepare(
        "SELECT COALESCE(SUM(jumlah_biaya), 0)
           FROM pengeluaran
          WHERE id_cabang = :branch
            AND tanggal >= date_trunc('month', CURRENT_DATE)::date
            AND tanggal < (date_trunc('month', CURRENT_DATE) + INTERVAL '1 month')::date"
    );
    $totalQuery->execute(['branch' => $branchId]);
    $monthTotal = $totalQuery->fetchColumn();
}

admin_page_header('Pengeluaran', 'expenses', $branch, $branches, $branchId);
?>
<?php if ($branchError): ?>
    <div class="alert alert-warning rounded-4"><?= admin_escape($branchError) ?></div>
<?php endif; ?>
<div class="row g-4">
    <div class="col-12">
        <section class="card border-0 shadow-sm rounded-4">
            <div class="card-body p-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                    <div>
                        <h2 class="h5 fw-bold mb-1">Pengeluaran bulan ini</h2>
                        <p class="text-muted mb-0">Total: <strong><?= admin_money($monthTotal) ?></strong></p>
                    </div>
                    <button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#modalPengeluaran">
                        <i class="bi bi-plus-circle me-1"></i> Catat pengeluaran
                    </button>
                </div>
            </div>
        </section>
    </div>
    <div class="col-12">
        <section class="card border-0 shadow-sm rounded-4">
            <div class="card-body p-4">
                <?php if (!$expenses): ?>
                    <p class="text-muted mb-0">Belum ada pengeluaran yang dicatat bulan ini.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table align-middle mb-0">
                            <thead><tr><th>Tanggal</th><th>Kategori / keterangan</th><th>Pencatat</th><th>Jumlah</th></tr></thead>
                            <tbody>
                                <?php foreach ($expenses as $expense): ?>
                                    <tr>
                                        <td><?= admin_escape($expense['tanggal']) ?></td>
                                        <td><strong><?= admin_escape($expense['kategori']) ?></strong><br><small class="text-muted"><?= admin_escape($expense['keterangan'] ?: '-') ?></small></td>
                                        <td><?= admin_escape($expense['pencatat']) ?></td>
                                        <td><?= admin_money($expense['jumlah_biaya']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    </div>
</div>
<div class="modal fade" id="modalPengeluaran" tabindex="-1" aria-labelledby="judulModalPengeluaran" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 shadow">
            <form method="post">
                <div class="modal-header">
                    <h2 class="modal-title h5 fw-bold" id="judulModalPengeluaran">Catat pengeluaran</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <div class="modal-body">
                    <?php if (!$branchId): ?>
                        <div class="alert alert-warning mb-0">Tidak dapat mencatat pengeluaran tanpa cabang yang valid.</div>
                    <?php else: ?>
                        <?= csrf_field() ?>
                        <input type="hidden" name="branch_id" value="<?= $branchId ?>">
                        <div class="mb-3">
                            <label for="kategori" class="form-label">Kategori</label>
                            <input class="form-control" id="kategori" name="kategori" maxlength="100" required placeholder="Contoh: Listrik">
                        </div>
                        <div class="mb-3">
                            <label for="jumlah_biaya" class="form-label">Jumlah (Rp)</label>
                            <input class="form-control" id="jumlah_biaya" name="jumlah_biaya" type="number" min="0.01" max="9999999999.99" step="0.01" required>
                        </div>
                        <div class="mb-3">
                            <label for="tanggal" class="form-label">Tanggal</label>
                            <input class="form-control" id="tanggal" name="tanggal" type="date" value="<?= admin_escape(date('Y-m-d')) ?>" required>
                        </div>
                        <div>
                            <label for="keterangan" class="form-label">Keterangan (opsional)</label>
                            <textarea class="form-control" id="keterangan" name="keterangan" rows="3" maxlength="2000"></textarea>
                        </div>
                    <?php endif; ?>
                </div>
                <?php if ($branchId): ?>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
                        <button class="btn btn-primary" type="submit"><i class="bi bi-plus-circle me-1"></i> Simpan pengeluaran</button>
                    </div>
                <?php endif; ?>
            </form>
        </div>
    </div>
</div>
<?php admin_page_footer(); ?>
