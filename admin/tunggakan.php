<?php
require_once __DIR__ . '/_common.php';
require_role(['owner', 'admin', 'operator']);

$user = current_user();
[$branches, $branchId, $branch, $branchError] = admin_branch_context($pdo, $user);
$returnUrl = 'tunggakan.php' . ($branchId ? admin_branch_query($branchId) : '');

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
$error = null;
if ($branchId) {
    try {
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
              ORDER BY d.created_at ASC, d.id_denda ASC"
        );
        $statement->execute(['branch' => $branchId]);
        $arrears = $statement->fetchAll();
    } catch (PDOException $e) {
        error_log('Daftar tunggakan gagal dimuat: ' . $e->getMessage());
        $error = 'Daftar tunggakan belum bisa dimuat. Coba muat ulang halaman.';
    }
}

$total = array_sum(array_map(fn(array $row): float => (float) $row['total_denda'], $arrears));
admin_page_header('Daftar Tunggakan', 'arrears', $branch, $branches, $branchId);
?>
<div class="row g-3 mb-4">
    <div class="col-6 col-lg-4">
        <div class="card border-0 shadow-sm rounded-4 h-100">
            <div class="card-body p-4">
                <small class="text-muted fw-bold">JUMLAH TUNGGAKAN</small>
                <div class="h3 fw-bold mt-2 mb-0"><?= count($arrears) ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-4">
        <div class="card border-0 shadow-sm rounded-4 h-100">
            <div class="card-body p-4">
                <small class="text-muted fw-bold">TOTAL BELUM DIBAYAR</small>
                <div class="h4 fw-bold text-danger mt-2 mb-0"><?= admin_escape(admin_money($total)) ?></div>
            </div>
        </div>
    </div>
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
                    <p class="text-muted small mb-2"><?= admin_escape($fine['nama_paket']) ?> · <?= (int) $fine['keterlambatan_jam'] ?> jam terlambat</p>
                    <div class="d-flex justify-content-between align-items-center border-top pt-3">
                        <strong class="text-danger"><?= admin_escape(admin_money($fine['total_denda'])) ?></strong>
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
                <thead><tr><th>Kode sewa</th><th>Pelanggan</th><th>Paket</th><th>Keterlambatan</th><th>Nilai denda</th><th>Dicatat</th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($arrears as $fine): ?>
                        <tr>
                            <td><code class="text-primary"><?= admin_escape($fine['id_sewa']) ?></code></td>
                            <td><?= admin_escape($fine['nama_pelanggan']) ?></td>
                            <td><?= admin_escape($fine['nama_paket']) ?></td>
                            <td><?= (int) $fine['keterlambatan_jam'] ?> jam</td>
                            <td class="fw-bold text-danger"><?= admin_escape(admin_money($fine['total_denda'])) ?></td>
                            <td><?= admin_escape(admin_format_datetime($fine['created_at'])) ?></td>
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
<?php endif; ?>
<?php admin_page_footer(); ?>
