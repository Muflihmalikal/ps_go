<?php
require_once __DIR__ . '/_common.php';
require_role(['owner']);

$returnUrl = 'cabang.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token()) {
        admin_flash('Form kedaluwarsa. Muat ulang halaman, lalu coba lagi.');
    } else {
        $action = (string) ($_POST['action'] ?? '');
        try {
            if ($action === 'save') {
                $branchId = filter_var($_POST['id_cabang'] ?? 0, FILTER_VALIDATE_INT);
                $name = trim(preg_replace('/\s+/u', ' ', (string) ($_POST['nama_cabang'] ?? '')) ?? '');
                $address = trim((string) ($_POST['alamat'] ?? ''));
                $coordinate = trim((string) ($_POST['koordinat'] ?? ''));
                $phone = trim((string) ($_POST['no_wa'] ?? ''));
                $openTime = trim((string) ($_POST['jam_buka'] ?? ''));
                $closeTime = trim((string) ($_POST['jam_tutup'] ?? ''));

                if ($branchId === false || $branchId < 0) {
                    throw new InvalidArgumentException('Cabang tidak valid.');
                }
                if ($name === '' || mb_strlen($name) > 100) {
                    throw new InvalidArgumentException('Nama cabang wajib diisi dan maksimal 100 karakter.');
                }
                if ($address === '' || mb_strlen($address) > 2000) {
                    throw new InvalidArgumentException('Alamat cabang wajib diisi dan maksimal 2.000 karakter.');
                }
                if (mb_strlen($coordinate) > 100) {
                    throw new InvalidArgumentException('Koordinat maksimal 100 karakter.');
                }
                if (mb_strlen($phone) > 20 || ($phone !== '' && (!preg_match('/^[0-9+\s().-]+$/', $phone) || strlen(preg_replace('/\D/', '', $phone) ?? '') < 8))) {
                    throw new InvalidArgumentException('Nomor WhatsApp cabang tidak valid.');
                }
                if (($openTime === '') !== ($closeTime === '')) {
                    throw new InvalidArgumentException('Jam buka dan jam tutup harus diisi bersama atau dikosongkan bersama.');
                }
                if ($openTime !== '' && (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $openTime) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $closeTime))) {
                    throw new InvalidArgumentException('Format jam operasional tidak valid.');
                }

                $values = [
                    'name' => $name,
                    'address' => $address,
                    'coordinate' => $coordinate !== '' ? $coordinate : null,
                    'phone' => $phone !== '' ? $phone : null,
                    'open_time' => $openTime !== '' ? $openTime : null,
                    'close_time' => $closeTime !== '' ? $closeTime : null,
                ];

                if ($branchId === 0) {
                    $statement = $pdo->prepare(
                        'INSERT INTO cabang (nama_cabang, alamat, koordinat, no_wa, jam_buka, jam_tutup)
                         VALUES (:name, :address, :coordinate, :phone, :open_time, :close_time)'
                    );
                    $statement->execute($values);
                    admin_flash('Cabang berhasil ditambahkan.');
                } else {
                    $values['id'] = $branchId;
                    $statement = $pdo->prepare(
                        'UPDATE cabang
                            SET nama_cabang = :name, alamat = :address, koordinat = :coordinate, no_wa = :phone,
                                jam_buka = :open_time, jam_tutup = :close_time, updated_at = now()
                          WHERE id_cabang = :id'
                    );
                    $statement->execute($values);
                    if ($statement->rowCount() === 0) {
                        $exists = $pdo->prepare('SELECT 1 FROM cabang WHERE id_cabang = :id');
                        $exists->execute(['id' => $branchId]);
                        if (!$exists->fetchColumn()) {
                            throw new InvalidArgumentException('Cabang tidak ditemukan.');
                        }
                    }
                    admin_flash('Perubahan cabang berhasil disimpan.');
                }
            } elseif ($action === 'toggle_active') {
                $branchId = filter_var($_POST['id_cabang'] ?? 0, FILTER_VALIDATE_INT);
                if (!$branchId || $branchId < 1) {
                    throw new InvalidArgumentException('Cabang tidak valid.');
                }

                $get = $pdo->prepare('SELECT CASE WHEN is_active THEN 1 ELSE 0 END FROM cabang WHERE id_cabang = :id');
                $get->execute(['id' => $branchId]);
                $isActive = $get->fetchColumn();
                if ($isActive === false) {
                    throw new InvalidArgumentException('Cabang tidak ditemukan.');
                }
                if ($isActive && (int) $pdo->query('SELECT COUNT(*) FROM cabang WHERE is_active = TRUE')->fetchColumn() <= 1) {
                    throw new InvalidArgumentException('Cabang aktif terakhir tidak dapat dinonaktifkan.');
                }

                $pdo->prepare('UPDATE cabang SET is_active = NOT is_active, updated_at = now() WHERE id_cabang = :id')
                    ->execute(['id' => $branchId]);
                admin_flash($isActive ? 'Cabang berhasil dinonaktifkan.' : 'Cabang berhasil diaktifkan.');
            } else {
                throw new InvalidArgumentException('Aksi tidak dikenali.');
            }
        } catch (InvalidArgumentException $e) {
            admin_flash($e->getMessage());
        } catch (PDOException $e) {
            error_log('Pengelolaan cabang gagal: ' . $e->getMessage());
            admin_flash('Cabang gagal disimpan. Silakan coba kembali.');
        }
    }

    header('Location: ' . $returnUrl);
    exit;
}

$branches = $pdo->query(
    'SELECT id_cabang, nama_cabang, alamat, koordinat, no_wa, jam_buka, jam_tutup,
            CASE WHEN is_active THEN 1 ELSE 0 END AS is_active
       FROM cabang
      ORDER BY is_active DESC, nama_cabang'
)->fetchAll();

admin_page_header('Manajemen Cabang', 'branches', null, [], 0);
?>
<section class="card border-0 shadow-sm rounded-4">
    <div class="card-body p-4">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
            <div>
                <h2 class="h5 fw-bold mb-1">Daftar cabang</h2>
                <p class="text-muted mb-0">Tambah, ubah, dan atur status cabang. Cabang nonaktif tetap tersimpan untuk menjaga riwayat transaksi.</p>
            </div>
            <button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#modalCabang" data-mode="create">
                <i class="bi bi-plus-circle me-1"></i> Tambah cabang
            </button>
        </div>
        <?php if (!$branches): ?>
            <p class="text-muted mb-0">Belum ada cabang. Tambahkan cabang pertama untuk mulai mengelola operasional.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr><th>Cabang</th><th>Kontak</th><th>Jam operasional</th><th>Status</th><th></th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($branches as $branch): ?>
                            <?php
                            $openTime = $branch['jam_buka'] ? substr((string) $branch['jam_buka'], 0, 5) : '';
                            $closeTime = $branch['jam_tutup'] ? substr((string) $branch['jam_tutup'], 0, 5) : '';
                            ?>
                            <tr>
                                <td>
                                    <strong><?= admin_escape($branch['nama_cabang']) ?></strong><br>
                                    <small class="text-muted"><?= nl2br(admin_escape($branch['alamat'])) ?></small>
                                </td>
                                <td>
                                    <?= admin_escape($branch['no_wa'] ?: '-') ?><br>
                                    <small class="text-muted"><?= admin_escape($branch['koordinat'] ?: 'Koordinat belum diisi') ?></small>
                                </td>
                                <td><?= $openTime === '' ? '24 jam' : admin_escape($openTime . ' – ' . $closeTime) ?></td>
                                <td><?= $branch['is_active'] ? '<span class="badge text-bg-success">Aktif</span>' : '<span class="badge text-bg-secondary">Nonaktif</span>' ?></td>
                                <td class="text-end text-nowrap">
                                    <button
                                        class="btn btn-sm btn-outline-primary"
                                        type="button"
                                        data-bs-toggle="modal"
                                        data-bs-target="#modalCabang"
                                        data-mode="edit"
                                        data-id="<?= (int) $branch['id_cabang'] ?>"
                                        data-name="<?= admin_escape($branch['nama_cabang']) ?>"
                                        data-address="<?= admin_escape($branch['alamat']) ?>"
                                        data-coordinate="<?= admin_escape($branch['koordinat']) ?>"
                                        data-phone="<?= admin_escape($branch['no_wa']) ?>"
                                        data-open="<?= admin_escape($openTime) ?>"
                                        data-close="<?= admin_escape($closeTime) ?>">
                                        <i class="bi bi-pencil me-1"></i> Ubah
                                    </button>
                                    <form method="post" class="d-inline" onsubmit="return confirm('Yakin ingin mengubah status cabang ini?')">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="toggle_active">
                                        <input type="hidden" name="id_cabang" value="<?= (int) $branch['id_cabang'] ?>">
                                        <button class="btn btn-sm <?= $branch['is_active'] ? 'btn-outline-danger' : 'btn-outline-success' ?>" type="submit">
                                            <?= $branch['is_active'] ? 'Nonaktifkan' : 'Aktifkan' ?>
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

<div class="modal fade" id="modalCabang" tabindex="-1" aria-labelledby="judulModalCabang" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 rounded-4 shadow">
            <form method="post">
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="id_cabang" id="idCabang" value="0">
                <div class="modal-header">
                    <h2 class="modal-title h5 fw-bold" id="judulModalCabang">Tambah cabang</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <div class="modal-body">
                    <?= csrf_field() ?>
                    <div class="mb-3">
                        <label class="form-label" for="namaCabang">Nama cabang</label>
                        <input class="form-control" id="namaCabang" name="nama_cabang" maxlength="100" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="alamatCabang">Alamat</label>
                        <textarea class="form-control" id="alamatCabang" name="alamat" rows="3" maxlength="2000" required></textarea>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="koordinatCabang">Koordinat / tautan lokasi (opsional)</label>
                        <input class="form-control" id="koordinatCabang" name="koordinat" maxlength="100" placeholder="Contoh: -8.133, 113.224">
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="teleponCabang">WhatsApp (opsional)</label>
                        <input class="form-control" id="teleponCabang" name="no_wa" maxlength="20" placeholder="Contoh: 081234567890">
                    </div>
                    <div class="row g-3">
                        <div class="col-sm-6">
                            <label class="form-label" for="jamBuka">Jam buka</label>
                            <input class="form-control" id="jamBuka" name="jam_buka" type="time">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label" for="jamTutup">Jam tutup</label>
                            <input class="form-control" id="jamTutup" name="jam_tutup" type="time">
                        </div>
                    </div>
                    <small class="text-muted d-block mt-2">Kosongkan kedua jam untuk menandai buka 24 jam.</small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
                    <button class="btn btn-primary" type="submit">Simpan cabang</button>
                </div>
            </form>
        </div>
    </div>
</div>
<script>
    document.getElementById('modalCabang').addEventListener('show.bs.modal', event => {
        const button = event.relatedTarget;
        const editing = button.dataset.mode === 'edit';
        document.getElementById('judulModalCabang').textContent = editing ? 'Ubah cabang' : 'Tambah cabang';
        document.getElementById('idCabang').value = editing ? button.dataset.id : '0';
        document.getElementById('namaCabang').value = editing ? button.dataset.name : '';
        document.getElementById('alamatCabang').value = editing ? button.dataset.address : '';
        document.getElementById('koordinatCabang').value = editing ? button.dataset.coordinate : '';
        document.getElementById('teleponCabang').value = editing ? button.dataset.phone : '';
        document.getElementById('jamBuka').value = editing ? button.dataset.open : '';
        document.getElementById('jamTutup').value = editing ? button.dataset.close : '';
    });
</script>
<?php admin_page_footer(); ?>
