<?php
require_once __DIR__ . '/_common.php';
require_role(['admin']);

$user = current_user();
[$branches, $branchId, $branch, $branchError] = admin_branch_context($pdo, $user);
$returnUrl = 'status-paket.php' . ($branchId ? admin_branch_query($branchId) : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$branchId || !verify_csrf_token()) {
        admin_flash(!$branchId ? ($branchError ?: 'Cabang belum ditentukan.') : 'Form kedaluwarsa. Muat ulang halaman, lalu coba lagi.');
    } else {
        $packageId = filter_var($_POST['id_paket'] ?? 0, FILTER_VALIDATE_INT);
        $override = (string) ($_POST['override_status'] ?? '');
        try {
            if (!$packageId || $packageId < 1 || !in_array($override, ['auto', 'Maintenance'], true)) {
                throw new InvalidArgumentException('Paket atau status tidak valid.');
            }

            $update = $pdo->prepare(
                'UPDATE paket_sewa
                    SET override_status = :status
                  WHERE id_paket = :id AND id_cabang = :branch AND is_active = TRUE'
            );
            $update->execute([
                'status' => $override,
                'id' => $packageId,
                'branch' => $branchId,
            ]);
            if ($update->rowCount() !== 1) {
                throw new InvalidArgumentException('Paket tidak ditemukan atau sudah tidak aktif.');
            }
            admin_flash($override === 'Maintenance'
                ? 'Paket berhasil ditutup sementara.'
                : 'Paket kembali mengikuti ketersediaan stok.');
        } catch (InvalidArgumentException $e) {
            admin_flash($e->getMessage());
        } catch (PDOException $e) {
            error_log('Perubahan status paket gagal: ' . $e->getMessage());
            admin_flash('Status paket gagal diperbarui. Silakan coba kembali.');
        }
    }

    header('Location: ' . $returnUrl);
    exit;
}

$packages = [];
$error = null;
if ($branchId) {
    try {
        $statement = $pdo->prepare(
            "SELECT p.id_paket, p.kode_paket, p.nama_paket, p.kategori,
                    p.override_status,
                    COALESCE(v.stok_tersedia, 0) AS stok_tersedia,
                    COUNT(u.id_unit) AS total_unit
               FROM paket_sewa p
               LEFT JOIN v_stok_paket v ON v.id_paket = p.id_paket
               LEFT JOIN unit_ps u ON u.id_paket = p.id_paket
              WHERE p.id_cabang = :branch AND p.is_active = TRUE
              GROUP BY p.id_paket, v.stok_tersedia
              ORDER BY p.kategori, p.nama_paket"
        );
        $statement->execute(['branch' => $branchId]);
        $packages = $statement->fetchAll();
    } catch (PDOException $e) {
        error_log('Daftar status paket gagal dimuat: ' . $e->getMessage());
        $error = 'Status paket belum bisa dimuat. Coba muat ulang halaman.';
    }
}

admin_page_header('Status Paket Cabang', 'packages', $branch, $branches, $branchId);
?>
<section class="card border-0 shadow-sm rounded-4 mb-4">
    <div class="card-body p-3 p-md-4">
        <h2 class="h5 fw-bold mb-1">Status ketersediaan paket</h2>
        <p class="text-muted mb-0">
            Tutup sementara paket saat unit komponennya sedang maintenance. Status otomatis mengikuti stok jika tidak ditutup.
        </p>
    </div>
</section>

<?php if ($branchError): ?>
    <div class="alert alert-warning rounded-4"><?= admin_escape($branchError) ?></div>
<?php elseif ($error): ?>
    <div class="alert alert-warning rounded-4"><?= admin_escape($error) ?></div>
<?php elseif (!$packages): ?>
    <div class="card border-0 shadow-sm rounded-4">
        <div class="card-body p-4 text-muted">Belum ada paket aktif di cabang ini.</div>
    </div>
<?php else: ?>
    <div class="d-md-none d-flex flex-column gap-3">
        <?php foreach ($packages as $package):
            $maintenance = $package['override_status'] === 'Maintenance';
            $available = !$maintenance && (int) $package['stok_tersedia'] > 0;
            $nextStatus = $maintenance ? 'auto' : 'Maintenance';
        ?>
            <article class="card border-0 shadow-sm rounded-4">
                <div class="card-body p-3">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                            <span class="badge bg-primary-subtle text-primary-emphasis rounded-pill"><?= admin_escape(strtoupper($package['kategori'])) ?></span>
                            <h3 class="h6 fw-bold mt-2 mb-1"><?= admin_escape($package['nama_paket']) ?></h3>
                            <code><?= admin_escape($package['kode_paket']) ?></code>
                        </div>
                        <span class="badge <?= $maintenance ? 'bg-danger-subtle text-danger-emphasis' : ($available ? 'bg-success-subtle text-success-emphasis' : 'bg-warning-subtle text-warning-emphasis') ?> rounded-pill">
                            <?= $maintenance ? 'Maintenance' : ($available ? 'Tersedia' : 'Habis / Disewa') ?>
                        </span>
                    </div>
                    <div class="d-flex justify-content-between align-items-center border-top mt-3 pt-3">
                        <small class="text-muted">Stok tersedia: <strong><?= (int) $package['stok_tersedia'] ?></strong></small>
                        <form method="post">
                            <?= csrf_field() ?>
                            <input type="hidden" name="branch_id" value="<?= $branchId ?>">
                            <input type="hidden" name="id_paket" value="<?= (int) $package['id_paket'] ?>">
                            <input type="hidden" name="override_status" value="<?= admin_escape($nextStatus) ?>">
                            <button class="btn btn-sm <?= $maintenance ? 'btn-outline-success' : 'btn-outline-warning' ?> rounded-pill" type="submit">
                                <?= $maintenance ? 'Aktifkan kembali' : 'Tutup sementara' ?>
                            </button>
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
                    <tr><th>Paket</th><th>Kategori</th><th>Stok tersedia</th><th>Status</th><th class="text-end">Tindakan</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($packages as $package):
                        $maintenance = $package['override_status'] === 'Maintenance';
                        $available = !$maintenance && (int) $package['stok_tersedia'] > 0;
                        $nextStatus = $maintenance ? 'auto' : 'Maintenance';
                    ?>
                        <tr>
                            <td>
                                <strong><?= admin_escape($package['nama_paket']) ?></strong><br>
                                <code><?= admin_escape($package['kode_paket']) ?></code>
                            </td>
                            <td><?= admin_escape(strtoupper($package['kategori'])) ?></td>
                            <td><?= (int) $package['stok_tersedia'] ?> set/unit</td>
                            <td>
                                <span class="badge <?= $maintenance ? 'bg-danger-subtle text-danger-emphasis' : ($available ? 'bg-success-subtle text-success-emphasis' : 'bg-warning-subtle text-warning-emphasis') ?> rounded-pill">
                                    <?= $maintenance ? 'Maintenance' : ($available ? 'Tersedia' : 'Habis / Disewa') ?>
                                </span>
                            </td>
                            <td class="text-end">
                                <form method="post" class="d-inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="branch_id" value="<?= $branchId ?>">
                                    <input type="hidden" name="id_paket" value="<?= (int) $package['id_paket'] ?>">
                                    <input type="hidden" name="override_status" value="<?= admin_escape($nextStatus) ?>">
                                    <button class="btn btn-sm <?= $maintenance ? 'btn-outline-success' : 'btn-outline-warning' ?> rounded-pill" type="submit">
                                        <?= $maintenance ? 'Aktifkan kembali' : 'Tutup sementara' ?>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>
<?php admin_page_footer(); ?>
