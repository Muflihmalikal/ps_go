<?php
require_once __DIR__ . '/_common.php';
require_role(['owner', 'admin']);

$user = current_user();
[$branches, $branchId, $branch, $branchError] = admin_branch_context($pdo, $user);
$returnUrl = 'pelanggan.php' . ($branchId ? admin_branch_query($branchId) : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $customerId = filter_var($_POST['id_user'] ?? 0, FILTER_VALIDATE_INT);
    if (!$customerId || !verify_csrf_token()) {
        admin_flash('Permintaan tidak valid atau form kedaluwarsa. Muat ulang halaman, lalu coba lagi.');
    } else {
        try {
            $update = $pdo->prepare(
                "UPDATE users
                    SET status_verifikasi = 'verified'
                  WHERE id_user = :id
                    AND role = 'pelanggan'
                    AND is_active = TRUE
                    AND status_verifikasi = 'unverified'
                RETURNING id_user"
            );
            $update->execute(['id' => $customerId]);
            if ($update->fetchColumn()) {
                admin_flash('Akun pelanggan berhasil diverifikasi.');
            } else {
                admin_flash('Akun tidak ditemukan, sudah diverifikasi, atau tidak aktif.');
            }
        } catch (PDOException $e) {
            error_log('Verifikasi akun pelanggan gagal: ' . $e->getMessage());
            admin_flash('Verifikasi akun gagal. Silakan coba kembali.');
        }
    }
    header('Location: ' . $returnUrl);
    exit;
}

$pending = $pdo->query(
    "SELECT id_user, nama, email, no_wa, created_at
       FROM users
      WHERE role = 'pelanggan' AND is_active = TRUE AND status_verifikasi = 'unverified'
      ORDER BY created_at ASC"
)->fetchAll();

$customers = [];
$transactions = [];
if ($branchId) {
    $customerQuery = $pdo->prepare(
        "SELECT u.id_user, u.nama, u.email, u.no_wa,
                COUNT(DISTINCT s.id_sewa) AS jumlah_transaksi,
                COUNT(DISTINCT s.id_sewa) FILTER (WHERE p.status_bayar = 'lunas') AS transaksi_lunas,
                COALESCE(SUM(p.total_tagihan) FILTER (WHERE p.status_bayar = 'lunas'), 0) AS total_pengeluaran,
                MAX(s.created_at) AS transaksi_terakhir
           FROM users u
           LEFT JOIN penyewaan s ON s.id_user = u.id_user AND s.id_cabang = :branch
           LEFT JOIN pembayaran p ON p.id_sewa = s.id_sewa
          WHERE u.role = 'pelanggan' AND u.is_active = TRUE AND u.is_walkin = FALSE
          GROUP BY u.id_user, u.nama, u.email, u.no_wa
          ORDER BY total_pengeluaran DESC, u.nama ASC"
    );
    $customerQuery->execute(['branch' => $branchId]);
    $customers = $customerQuery->fetchAll();

    $transactionQuery = $pdo->prepare(
        "SELECT s.id_sewa, s.created_at, s.status_sewa, s.total_biaya,
                p.total_tagihan, p.status_bayar, u.nama AS nama_pelanggan, u.email
           FROM penyewaan s
           JOIN users u ON u.id_user = s.id_user
           LEFT JOIN pembayaran p ON p.id_sewa = s.id_sewa
          WHERE s.id_cabang = :branch AND u.role = 'pelanggan' AND u.is_walkin = FALSE
          ORDER BY s.created_at DESC
          LIMIT 50"
    );
    $transactionQuery->execute(['branch' => $branchId]);
    $transactions = $transactionQuery->fetchAll();
}

$totalPending = count($pending);

admin_page_header('Pelanggan', 'customers', $branch, $branches, $branchId);
?>
<?php if ($branchError): ?>
    <div class="alert alert-warning rounded-4"><?= admin_escape($branchError) ?></div>
<?php endif; ?>


<section class="card border-0 shadow-sm rounded-4 mb-4">
    <div class="card-body p-3 p-md-4">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
            <div>
                <h5 class="fw-bold text-dark m-0">Menunggu Verifikasi</h5>
                <small class="text-muted">Akun pelanggan baru yang perlu diverifikasi sebelum menyewa</small>
            </div>
            <span class="badge <?= $totalPending > 0 ? 'bg-warning-subtle text-warning-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' ?> rounded-pill px-3 py-2">
                <?= $totalPending ?> Akun Menunggu
            </span>
        </div>
        <?php if (!$pending): ?>
            <p class="text-muted mb-0">Tidak ada akun yang menunggu verifikasi.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light text-muted">
                        <tr>
                            <th>Nama</th>
                            <th>Email</th>
                            <th>No. WhatsApp</th>
                            <th>Tanggal Daftar</th>
                            <th class="text-end">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($pending as $customer): ?>
                            <tr>
                                <td class="fw-bold text-dark"><?= admin_escape($customer['nama']) ?></td>
                                <td><?= admin_escape($customer['email']) ?></td>
                                <td class="text-nowrap"><?= admin_escape($customer['no_wa']) ?></td>
                                <td class="text-nowrap"><?= admin_escape(admin_format_datetime($customer['created_at'])) ?></td>
                                <td class="text-end text-nowrap">
                                    <form method="post" class="d-inline">
                                        <?= csrf_field() ?>
                                        <?php if ($branchId): ?><input type="hidden" name="branch_id" value="<?= $branchId ?>"><?php endif; ?>
                                        <input type="hidden" name="id_user" value="<?= (int)$customer['id_user'] ?>">
                                        <button class="btn btn-sm btn-success rounded-pill px-3 shadow-sm fw-semibold" type="submit">
                                            <i class="bi bi-check2-circle me-1"></i> Verifikasi
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="card border-0 shadow-sm rounded-4 mb-4">
    <div class="card-body p-3 p-md-4">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
            <div>
                <h5 class="fw-bold text-dark m-0">Statistik Pelanggan</h5>
                <small class="text-muted">Jumlah transaksi dan total pembayaran lunas di cabang yang dipilih</small>
            </div>
            <?php if ($branchId && $customers): ?>
                <div class="input-group input-group-sm w-auto" style="min-width: 240px;">
                    <span class="input-group-text bg-white border-end-0"><i class="bi bi-search"></i></span>
                    <input type="search" class="form-control border-start-0" id="cariPelanggan" placeholder="Cari nama, email, WA...">
                </div>
            <?php endif; ?>
        </div>
        <?php if (!$branchId): ?>
            <div class="alert alert-warning rounded-4 mb-0"><?= admin_escape($branchError ?: 'Pilih cabang untuk melihat statistik.') ?></div>
        <?php elseif (!$customers): ?>
            <p class="text-muted mb-0">Belum ada data pelanggan.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0" id="tabelPelanggan">
                    <thead class="table-light text-muted">
                        <tr>
                            <th>Pelanggan</th>
                            <th class="text-center">Total Transaksi</th>
                            <th class="text-center">Transaksi Lunas</th>
                            <th class="text-end">Total Dibelanjakan</th>
                            <th class="text-end">Transaksi Terakhir</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($customers as $customer): ?>
                            <tr class="cust-row" data-search="<?= admin_escape(strtolower($customer['nama'] . ' ' . $customer['email'] . ' ' . ($customer['no_wa'] ?? ''))) ?>">
                                <td>
                                    <div class="fw-bold text-dark"><?= admin_escape($customer['nama']) ?></div>
                                    <small class="text-muted d-block"><?= admin_escape($customer['email']) ?></small>
                                    <?php if (!empty($customer['no_wa'])): ?>
                                        <small class="text-muted"><i class="bi bi-whatsapp text-success me-1"></i><?= admin_escape($customer['no_wa']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center fw-semibold"><?= (int)$customer['jumlah_transaksi'] ?></td>
                                <td class="text-center">
                                    <span class="badge bg-success-subtle text-success-emphasis rounded-pill px-3 py-1">
                                        <?= (int)$customer['transaksi_lunas'] ?> Lunas
                                    </span>
                                </td>
                                <td class="text-end text-nowrap fw-bold text-primary"><?= admin_money($customer['total_pengeluaran']) ?></td>
                                <td class="text-end text-nowrap text-muted"><?= admin_escape(admin_format_datetime($customer['transaksi_terakhir'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <tr id="emptyCustRow" class="d-none">
                            <td colspan="5" class="text-center text-muted py-4">Tidak ada pelanggan yang cocok dengan pencarian.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="card border-0 shadow-sm rounded-4">
    <div class="card-body p-3 p-md-4">
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
            <div>
                <h5 class="fw-bold text-dark m-0">Transaksi Terbaru</h5>
                <small class="text-muted">Menampilkan maksimal 50 transaksi pelanggan terbaru di cabang ini</small>
            </div>
        </div>
        <?php if (!$transactions): ?>
            <p class="text-muted mb-0">Belum ada transaksi pelanggan di cabang ini.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light text-muted">
                        <tr>
                            <th>Tanggal</th>
                            <th>Pelanggan</th>
                            <th>ID Transaksi</th>
                            <th class="text-end">Nilai Transaksi</th>
                            <th class="text-center">Status Pembayaran</th>
                            <th class="text-center">Status Sewa</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($transactions as $transaction):
                            $payRaw = $transaction['status_bayar'] ?? 'belum_bayar';
                            $payBadge = match ($payRaw) {
                                'lunas'               => 'bg-success-subtle text-success-emphasis',
                                'ditolak'             => 'bg-danger-subtle text-danger-emphasis',
                                'menunggu_verifikasi' => 'bg-warning-subtle text-warning-emphasis',
                                default               => 'bg-secondary-subtle text-secondary-emphasis',
                            };

                            $sewaRaw = $transaction['status_sewa'] ?? '';
                            $sewaBadge = match ($sewaRaw) {
                                'aktif'                  => 'bg-success',
                                'selesai'                => 'bg-secondary',
                                'ditolak', 'dibatalkan'  => 'bg-danger',
                                'siap'                   => 'bg-info text-dark',
                                default                  => 'bg-warning text-dark',
                            };
                        ?>
                            <tr>
                                <td class="text-nowrap"><?= admin_escape(admin_format_datetime($transaction['created_at'])) ?></td>
                                <td>
                                    <div class="fw-semibold text-dark"><?= admin_escape($transaction['nama_pelanggan']) ?></div>
                                    <small class="text-muted"><?= admin_escape($transaction['email']) ?></small>
                                </td>
                                <td class="text-nowrap fw-bold text-primary"><?= admin_escape($transaction['id_sewa']) ?></td>
                                <td class="text-end text-nowrap fw-bold text-dark"><?= admin_money($transaction['total_tagihan'] ?? $transaction['total_biaya']) ?></td>
                                <td class="text-center text-nowrap">
                                    <span class="badge <?= $payBadge ?> rounded-pill px-3 py-1">
                                        <?= admin_escape(ucwords(str_replace('_', ' ', $payRaw))) ?>
                                    </span>
                                </td>
                                <td class="text-center text-nowrap">
                                    <span class="badge <?= $sewaBadge ?> rounded-pill px-3 py-2">
                                        <?= admin_escape(ucfirst($sewaRaw)) ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>

<script>
    document.addEventListener('DOMContentLoaded', () => {
        const inputCari = document.getElementById('cariPelanggan');
        const rows = Array.from(document.querySelectorAll('#tabelPelanggan tr.cust-row'));
        const emptyRow = document.getElementById('emptyCustRow');

        inputCari?.addEventListener('input', () => {
            const q = inputCari.value.trim().toLowerCase();
            let visible = 0;
            rows.forEach(tr => {
                const match = !q || (tr.dataset.search || '').includes(q);
                tr.classList.toggle('d-none', !match);
                if (match) visible++;
            });
            emptyRow?.classList.toggle('d-none', visible > 0);
        });
    });
</script>

<?php admin_page_footer(); ?>