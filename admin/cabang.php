<?php
require_once __DIR__ . '/_common.php';
require_role(['owner']);

$user = current_user();
$returnUrl = 'cabang.php';

const QRIS_MAX_BYTES = 2097152;

function cabang_valid_time(?string $val): ?string
{
    $v = trim((string)$val);
    if ($v === '') {
        return null;
    }
    if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $v, $m)) {
        return null;
    }
    return $m[1] . ':' . $m[2] . ':00';
}

function cabang_hapus_file_qris(?string $filename): void
{
    $base = basename(str_replace('\\', '/', trim((string)$filename)));
    if ($base === '' || !preg_match('/^qris-cabang-\d+-[a-f0-9]+\.(jpg|png|webp)$/', $base)) {
        return;
    }
    $path = __DIR__ . '/../assets/img/' . $base;
    if (is_file($path)) {
        @unlink($path);
    }
}

function cabang_simpan_file_qris(array $file, int $branchId): string
{
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE) {
        throw new InvalidArgumentException('Pilih gambar QRIS terlebih dahulu.');
    }
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        throw new InvalidArgumentException('Ukuran file QRIS terlalu besar (maksimal 2 MB).');
    }
    if ($err !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('Gagal mengunggah gambar QRIS. Silakan coba lagi.');
    }
    if ((int)($file['size'] ?? 0) > QRIS_MAX_BYTES) {
        throw new InvalidArgumentException('Ukuran gambar QRIS maksimal 2 MB.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = (string)$finfo->file($file['tmp_name']);
    $extMap = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];
    if (!isset($extMap[$mime]) || @getimagesize($file['tmp_name']) === false) {
        throw new InvalidArgumentException('Format QRIS harus berupa gambar JPG, PNG, atau WebP yang valid.');
    }

    $dir = __DIR__ . '/../assets/img';
    if (!is_dir($dir) || !is_writable($dir)) {
        throw new RuntimeException('Direktori assets/img tidak tersedia atau tidak dapat ditulisi.');
    }

    $filename = 'qris-cabang-' . $branchId . '-' . bin2hex(random_bytes(6)) . '.' . $extMap[$mime];
    $dest     = $dir . '/' . $filename;

    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        throw new RuntimeException('Gagal menyimpan file QRIS ke server.');
    }
    @chmod($dest, 0644);

    return $filename;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token()) {
        admin_flash('Form kedaluwarsa. Muat ulang halaman lalu coba lagi.');
        header('Location: ' . $returnUrl);
        exit;
    }

    $action = (string)($_POST['action'] ?? '');

    try {
        if ($action === 'create' || $action === 'update') {
            $id      = $action === 'update' ? filter_var($_POST['id_cabang'] ?? 0, FILTER_VALIDATE_INT) : 0;
            $nama    = trim((string)($_POST['nama_cabang'] ?? ''));
            $alamat  = trim((string)($_POST['alamat'] ?? ''));
            $is24Jam = !empty($_POST['buka_24_jam']);
            $buka    = $is24Jam ? null : cabang_valid_time($_POST['jam_buka'] ?? '');
            $tutup   = $is24Jam ? null : cabang_valid_time($_POST['jam_tutup'] ?? '');

            if ($action === 'update' && (!$id || $id < 1)) {
                throw new InvalidArgumentException('Cabang tidak valid.');
            }
            if ($nama === '' || mb_strlen($nama) > 100) {
                throw new InvalidArgumentException('Nama cabang wajib diisi (maksimal 100 karakter).');
            }
            if ($alamat === '' || mb_strlen($alamat) > 500) {
                throw new InvalidArgumentException('Alamat cabang wajib diisi (maksimal 500 karakter).');
            }
            if (!$is24Jam) {
                if ($buka === null || $tutup === null) {
                    throw new InvalidArgumentException('Jam buka dan jam tutup wajib diisi jika tidak 24 jam.');
                }
                if ($buka === $tutup) {
                    throw new InvalidArgumentException('Jam buka dan jam tutup tidak boleh sama.');
                }
            }

            if ($action === 'create') {
                $stmt = $pdo->prepare(
                    'INSERT INTO cabang (nama_cabang, alamat, jam_buka, jam_tutup, is_active)
                     VALUES (:nama, :alamat, :buka, :tutup, TRUE)'
                );
                $stmt->execute([
                    'nama'   => $nama,
                    'alamat' => $alamat,
                    'buka'   => $buka,
                    'tutup'  => $tutup,
                ]);
                admin_flash('Cabang baru "' . $nama . '" berhasil ditambahkan.');
            } else {
                $stmt = $pdo->prepare(
                    'UPDATE cabang
                        SET nama_cabang = :nama, alamat = :alamat, jam_buka = :buka, jam_tutup = :tutup
                      WHERE id_cabang = :id'
                );
                $stmt->execute([
                    'nama'   => $nama,
                    'alamat' => $alamat,
                    'buka'   => $buka,
                    'tutup'  => $tutup,
                    'id'     => $id,
                ]);
                admin_flash('Data cabang "' . $nama . '" berhasil diperbarui.');
            }
        } elseif ($action === 'toggle_branch') {
            $id = filter_var($_POST['id_cabang'] ?? 0, FILTER_VALIDATE_INT);
            if (!$id || $id < 1) {
                throw new InvalidArgumentException('Cabang tidak valid.');
            }

            $pdo->beginTransaction();
            $curStmt = $pdo->prepare('SELECT nama_cabang, is_active FROM cabang WHERE id_cabang = :id FOR UPDATE');
            $curStmt->execute(['id' => $id]);
            $cur = $curStmt->fetch();
            if (!$cur) {
                throw new InvalidArgumentException('Cabang tidak ditemukan.');
            }

            if ($cur['is_active']) {
                $activeCount = (int)$pdo->query('SELECT COUNT(*) FROM cabang WHERE is_active = TRUE')->fetchColumn();
                if ($activeCount <= 1) {
                    throw new InvalidArgumentException('Minimal harus ada 1 cabang yang aktif.');
                }
            }

            $pdo->prepare('UPDATE cabang SET is_active = NOT is_active WHERE id_cabang = :id')->execute(['id' => $id]);
            $pdo->commit();
            admin_flash('Status cabang "' . $cur['nama_cabang'] . '" berhasil diperbarui.');
        } elseif ($action === 'save_transfer') {
            $branchId = filter_var($_POST['id_cabang'] ?? 0, FILTER_VALIDATE_INT);
            $rekId    = filter_var($_POST['id_rekening'] ?? 0, FILTER_VALIDATE_INT);
            $bank     = trim((string)($_POST['nama_bank'] ?? ''));
            $noRek    = trim((string)($_POST['no_rekening'] ?? ''));
            $atasNama = trim((string)($_POST['atas_nama'] ?? ''));

            if (!$branchId || $branchId < 1) {
                throw new InvalidArgumentException('Cabang tujuan tidak valid.');
            }
            if ($bank === '' || mb_strlen($bank) > 50) {
                throw new InvalidArgumentException('Nama bank wajib diisi (maksimal 50 karakter).');
            }
            if ($noRek === '' || mb_strlen($noRek) > 40 || !preg_match('/^[0-9A-Za-z\s-]+$/', $noRek)) {
                throw new InvalidArgumentException('Nomor rekening wajib diisi (maksimal 40 karakter angka/tanda hubung).');
            }
            if ($atasNama === '' || mb_strlen($atasNama) > 100) {
                throw new InvalidArgumentException('Nama pemilik rekening (a.n.) wajib diisi (maksimal 100 karakter).');
            }

            $cekCabang = $pdo->prepare('SELECT 1 FROM cabang WHERE id_cabang = :id');
            $cekCabang->execute(['id' => $branchId]);
            if (!$cekCabang->fetchColumn()) {
                throw new InvalidArgumentException('Cabang tidak ditemukan.');
            }

            if ($rekId && $rekId > 0) {
                $upd = $pdo->prepare(
                    "UPDATE rekening_pembayaran
                        SET nama_bank = :bank, no_rekening = :norek, atas_nama = :an
                      WHERE id_rekening = :id AND id_cabang = :branch AND jenis = 'transfer'"
                );
                $upd->execute([
                    'bank'   => $bank,
                    'norek'  => $noRek,
                    'an'     => $atasNama,
                    'id'     => $rekId,
                    'branch' => $branchId,
                ]);
                if ($upd->rowCount() !== 1) {
                    throw new InvalidArgumentException('Data rekening tidak ditemukan.');
                }
                admin_flash('Rekening transfer ' . $bank . ' berhasil diperbarui.');
            } else {
                $ins = $pdo->prepare(
                    "INSERT INTO rekening_pembayaran
                     (id_cabang, jenis, nama_bank, no_rekening, atas_nama, file_qris, is_active)
                     VALUES (:branch, 'transfer', :bank, :norek, :an, NULL, TRUE)"
                );
                $ins->execute([
                    'branch' => $branchId,
                    'bank'   => $bank,
                    'norek'  => $noRek,
                    'an'     => $atasNama,
                ]);
                admin_flash('Rekening transfer ' . $bank . ' berhasil ditambahkan.');
            }
        } elseif ($action === 'upload_qris') {
            $branchId = filter_var($_POST['id_cabang'] ?? 0, FILTER_VALIDATE_INT);
            if (!$branchId || $branchId < 1) {
                throw new InvalidArgumentException('Cabang tujuan tidak valid.');
            }

            $cekCabang = $pdo->prepare('SELECT nama_cabang FROM cabang WHERE id_cabang = :id');
            $cekCabang->execute(['id' => $branchId]);
            $namaCabang = $cekCabang->fetchColumn();
            if ($namaCabang === false) {
                throw new InvalidArgumentException('Cabang tidak ditemukan.');
            }

            $newFile = cabang_simpan_file_qris($_FILES['file_qris'] ?? [], (int)$branchId);
            $oldFile = null;

            try {
                $pdo->beginTransaction();
                $existing = $pdo->prepare(
                    "SELECT id_rekening, file_qris
                       FROM rekening_pembayaran
                      WHERE id_cabang = :branch AND jenis = 'qris'
                      ORDER BY id_rekening ASC
                      LIMIT 1
                      FOR UPDATE"
                );
                $existing->execute(['branch' => $branchId]);
                $qrisRow = $existing->fetch();

                if ($qrisRow) {
                    $oldFile = $qrisRow['file_qris'];
                    $pdo->prepare(
                        "UPDATE rekening_pembayaran
                            SET file_qris = :file, is_active = TRUE
                          WHERE id_rekening = :id"
                    )->execute([
                        'file' => $newFile,
                        'id'   => (int)$qrisRow['id_rekening'],
                    ]);
                } else {
                    $pdo->prepare(
                        "INSERT INTO rekening_pembayaran
                         (id_cabang, jenis, nama_bank, no_rekening, atas_nama, file_qris, is_active)
                         VALUES (:branch, 'qris', NULL, NULL, NULL, :file, TRUE)"
                    )->execute([
                        'branch' => $branchId,
                        'file'   => $newFile,
                    ]);
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                cabang_hapus_file_qris($newFile);
                throw $e;
            }

            if ($oldFile !== null && $oldFile !== $newFile) {
                cabang_hapus_file_qris($oldFile);
            }

            admin_flash('QRIS untuk cabang "' . $namaCabang . '" berhasil disimpan dan diaktifkan.');
        } elseif ($action === 'toggle_rekening') {
            $rekId = filter_var($_POST['id_rekening'] ?? 0, FILTER_VALIDATE_INT);
            if (!$rekId || $rekId < 1) {
                throw new InvalidArgumentException('Data pembayaran tidak valid.');
            }
            $upd = $pdo->prepare('UPDATE rekening_pembayaran SET is_active = NOT is_active WHERE id_rekening = :id');
            $upd->execute(['id' => $rekId]);
            if ($upd->rowCount() !== 1) {
                throw new InvalidArgumentException('Data pembayaran tidak ditemukan.');
            }
            admin_flash('Status metode pembayaran berhasil diperbarui.');
        } elseif ($action === 'delete_rekening') {
            $rekId = filter_var($_POST['id_rekening'] ?? 0, FILTER_VALIDATE_INT);
            if (!$rekId || $rekId < 1) {
                throw new InvalidArgumentException('Data pembayaran tidak valid.');
            }

            $pdo->beginTransaction();
            $get = $pdo->prepare('SELECT jenis, file_qris FROM rekening_pembayaran WHERE id_rekening = :id FOR UPDATE');
            $get->execute(['id' => $rekId]);
            $row = $get->fetch();
            if (!$row) {
                throw new InvalidArgumentException('Data pembayaran tidak ditemukan.');
            }

            $pdo->prepare('DELETE FROM rekening_pembayaran WHERE id_rekening = :id')->execute(['id' => $rekId]);
            $pdo->commit();

            if ($row['jenis'] === 'qris' && !empty($row['file_qris'])) {
                cabang_hapus_file_qris($row['file_qris']);
            }
            admin_flash('Metode pembayaran berhasil dihapus.');
        } else {
            throw new InvalidArgumentException('Aksi tidak dikenali.');
        }
    } catch (InvalidArgumentException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        admin_flash($e->getMessage());
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Admin cabang error: ' . $e->getMessage());
        admin_flash('Gagal menyimpan perubahan ke database. Periksa kelengkapan data.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Admin cabang unexpected error: ' . $e->getMessage());
        admin_flash($e->getMessage());
    }

    header('Location: ' . $returnUrl);
    exit;
}

$branches = $pdo->query(
    'SELECT c.id_cabang, c.nama_cabang, c.alamat, c.jam_buka, c.jam_tutup, c.is_active,
            COUNT(u.id_unit) AS total_unit
       FROM cabang c
       LEFT JOIN unit_ps u ON u.id_cabang = c.id_cabang
      GROUP BY c.id_cabang, c.nama_cabang, c.alamat, c.jam_buka, c.jam_tutup, c.is_active
      ORDER BY c.is_active DESC, c.id_cabang ASC'
)->fetchAll();

$rekeningRows = $pdo->query(
    'SELECT id_rekening, id_cabang, jenis, nama_bank, no_rekening, atas_nama, file_qris, is_active, created_at
       FROM rekening_pembayaran
      ORDER BY id_cabang ASC, jenis ASC, id_rekening ASC'
)->fetchAll();

$rekeningByBranch = [];
foreach ($rekeningRows as $rk) {
    $cid = (int)$rk['id_cabang'];
    $rekeningByBranch[$cid] ??= ['transfer' => [], 'qris' => null];
    if ($rk['jenis'] === 'transfer') {
        $rekeningByBranch[$cid]['transfer'][] = $rk;
    } elseif ($rk['jenis'] === 'qris' && $rekeningByBranch[$cid]['qris'] === null) {
        $rekeningByBranch[$cid]['qris'] = $rk;
    }
}

admin_page_header('Cabang & Pembayaran', 'branches', null, [], 0);
?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <h4 class="fw-bold mb-1">Manajemen Cabang & Rekening Pembayaran</h4>
        <p class="text-muted small mb-0">Kelola lokasi cabang, jam operasional, rekening transfer bank, dan kode QRIS per cabang.</p>
    </div>
    <button type="button" class="btn btn-primary rounded-pill px-4 fw-semibold" data-bs-toggle="modal" data-bs-target="#modalTambahCabang">
        <i class="bi bi-plus-lg me-1"></i> Tambah Cabang
    </button>
</div>

<?php if (!$branches): ?>
    <div class="alert alert-info rounded-4">Belum ada cabang terdaftar. Klik <strong>Tambah Cabang</strong> untuk memulai.</div>
<?php else: ?>
    <div class="row g-4">
        <?php foreach ($branches as $b):
            $bid       = (int)$b['id_cabang'];
            $is24      = $b['jam_buka'] === null || $b['jam_tutup'] === null;
            $jamTeks   = $is24
                ? 'Buka 24 Jam'
                : substr((string)$b['jam_buka'], 0, 5) . ' - ' . substr((string)$b['jam_tutup'], 0, 5) . ' WIB';
            $transfers = $rekeningByBranch[$bid]['transfer'] ?? [];
            $qris      = $rekeningByBranch[$bid]['qris'] ?? null;
            $qrisFile  = $qris ? basename((string)$qris['file_qris']) : '';
            $qrisUrl   = ($qrisFile !== '' && preg_match('/^[A-Za-z0-9._-]+$/', $qrisFile))
                ? '../assets/img/' . rawurlencode($qrisFile)
                : '';
        ?>
            <div class="col-12">
                <div class="card border-0 shadow-sm rounded-4 overflow-hidden">
                    <div class="card-header bg-white border-bottom p-3 p-md-4 d-flex justify-content-between align-items-start flex-wrap gap-3">
                        <div>
                            <div class="d-flex align-items-center flex-wrap gap-2 mb-1">
                                <h5 class="fw-bold mb-0"><?= admin_escape($b['nama_cabang']) ?></h5>
                                <?php if ($b['is_active']): ?>
                                    <span class="badge bg-success-subtle text-success rounded-pill px-3">Aktif</span>
                                <?php else: ?>
                                    <span class="badge bg-secondary-subtle text-secondary rounded-pill px-3">Nonaktif</span>
                                <?php endif; ?>
                                <span class="badge bg-primary-subtle text-primary rounded-pill px-3">
                                    <i class="bi bi-controller me-1"></i><?= (int)$b['total_unit'] ?> Unit PS
                                </span>
                            </div>
                            <div class="text-muted small mb-1">
                                <i class="bi bi-geo-alt-fill text-danger me-1"></i><?= admin_escape($b['alamat']) ?>
                            </div>
                            <div class="text-muted small">
                                <i class="bi bi-clock me-1"></i><?= admin_escape($jamTeks) ?>
                            </div>
                        </div>

                        <div class="d-flex flex-wrap gap-2">
                            <button type="button"
                                class="btn btn-sm btn-outline-primary rounded-pill px-3 fw-semibold btn-edit-cabang"
                                data-id="<?= $bid ?>"
                                data-nama="<?= admin_escape($b['nama_cabang']) ?>"
                                data-alamat="<?= admin_escape($b['alamat']) ?>"
                                data-is24="<?= $is24 ? '1' : '0' ?>"
                                data-buka="<?= $b['jam_buka'] ? substr((string)$b['jam_buka'], 0, 5) : '09:00' ?>"
                                data-tutup="<?= $b['jam_tutup'] ? substr((string)$b['jam_tutup'], 0, 5) : '23:00' ?>"
                                data-bs-toggle="modal"
                                data-bs-target="#modalEditCabang">
                                <i class="bi bi-pencil-square me-1"></i> Edit Cabang
                            </button>

                            <form method="post" action="<?= admin_escape($returnUrl) ?>" class="d-inline"
                                onsubmit="return confirm('Ubah status aktif cabang <?= admin_escape($b['nama_cabang']) ?>?')">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="toggle_branch">
                                <input type="hidden" name="id_cabang" value="<?= $bid ?>">
                                <button type="submit" class="btn btn-sm <?= $b['is_active'] ? 'btn-outline-danger' : 'btn-outline-success' ?> rounded-pill px-3 fw-semibold">
                                    <?= $b['is_active'] ? '<i class="bi bi-power me-1"></i> Nonaktifkan' : '<i class="bi bi-check-circle me-1"></i> Aktifkan' ?>
                                </button>
                            </form>
                        </div>
                    </div>

                    <div class="card-body p-3 p-md-4 bg-light bg-opacity-50">
                        <div class="row g-4">
                            <!-- KOLOM REKENING TRANSFER BANK -->
                            <div class="col-lg-7">
                                <div class="bg-white border rounded-4 p-3 h-100">
                                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                                        <div>
                                            <h6 class="fw-bold mb-0"><i class="bi bi-bank text-primary me-2"></i>Rekening Transfer Bank</h6>
                                            <small class="text-muted">Ditampilkan ke pelanggan saat memilih Transfer Bank.</small>
                                        </div>
                                        <button type="button"
                                            class="btn btn-sm btn-primary rounded-pill px-3 fw-semibold btn-add-rekening"
                                            data-branch-id="<?= $bid ?>"
                                            data-branch-name="<?= admin_escape($b['nama_cabang']) ?>"
                                            data-bs-toggle="modal"
                                            data-bs-target="#modalRekening">
                                            <i class="bi bi-plus-lg me-1"></i> Tambah Rekening
                                        </button>
                                    </div>

                                    <?php if (!$transfers): ?>
                                        <div class="text-center text-muted small py-4 border rounded-3 bg-light">
                                            Belum ada rekening transfer di cabang ini.
                                        </div>
                                    <?php else: ?>
                                        <div class="d-flex flex-column gap-2">
                                            <?php foreach ($transfers as $tr): ?>
                                                <div class="border rounded-3 p-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                                                    <div>
                                                        <div class="d-flex align-items-center gap-2">
                                                            <span class="fw-bold text-dark"><?= admin_escape($tr['nama_bank']) ?></span>
                                                            <?php if ($tr['is_active']): ?>
                                                                <span class="badge bg-success-subtle text-success rounded-pill">Aktif</span>
                                                            <?php else: ?>
                                                                <span class="badge bg-secondary-subtle text-secondary rounded-pill">Nonaktif</span>
                                                            <?php endif; ?>
                                                        </div>
                                                        <div class="fw-semibold text-primary fs-6"><?= admin_escape($tr['no_rekening']) ?></div>
                                                        <small class="text-muted">a.n. <?= admin_escape($tr['atas_nama']) ?></small>
                                                    </div>

                                                    <div class="d-flex align-items-center gap-1">
                                                        <button type="button"
                                                            class="btn btn-sm btn-outline-primary rounded-pill btn-edit-rekening"
                                                            data-rek-id="<?= (int)$tr['id_rekening'] ?>"
                                                            data-branch-id="<?= $bid ?>"
                                                            data-branch-name="<?= admin_escape($b['nama_cabang']) ?>"
                                                            data-bank="<?= admin_escape($tr['nama_bank']) ?>"
                                                            data-norek="<?= admin_escape($tr['no_rekening']) ?>"
                                                            data-an="<?= admin_escape($tr['atas_nama']) ?>"
                                                            data-bs-toggle="modal"
                                                            data-bs-target="#modalRekening"
                                                            title="Edit rekening">
                                                            <i class="bi bi-pencil"></i>
                                                        </button>

                                                        <form method="post" action="<?= admin_escape($returnUrl) ?>" class="d-inline">
                                                            <?= csrf_field() ?>
                                                            <input type="hidden" name="action" value="toggle_rekening">
                                                            <input type="hidden" name="id_rekening" value="<?= (int)$tr['id_rekening'] ?>">
                                                            <button type="submit" class="btn btn-sm <?= $tr['is_active'] ? 'btn-outline-warning' : 'btn-outline-success' ?> rounded-pill"
                                                                title="<?= $tr['is_active'] ? 'Nonaktifkan sementara' : 'Aktifkan' ?>">
                                                                <i class="bi <?= $tr['is_active'] ? 'bi-pause-circle' : 'bi-play-circle' ?>"></i>
                                                            </button>
                                                        </form>

                                                        <form method="post" action="<?= admin_escape($returnUrl) ?>" class="d-inline"
                                                            onsubmit="return confirm('Hapus rekening <?= admin_escape($tr['nama_bank']) ?> ini?')">
                                                            <?= csrf_field() ?>
                                                            <input type="hidden" name="action" value="delete_rekening">
                                                            <input type="hidden" name="id_rekening" value="<?= (int)$tr['id_rekening'] ?>">
                                                            <button type="submit" class="btn btn-sm btn-outline-danger rounded-pill" title="Hapus rekening">
                                                                <i class="bi bi-trash"></i>
                                                            </button>
                                                        </form>
                                                    </div>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <!-- KOLOM QRIS CABANG -->
                            <div class="col-lg-5">
                                <div class="bg-white border rounded-4 p-3 h-100 d-flex flex-column justify-content-between">
                                    <div>
                                        <div class="d-flex justify-content-between align-items-center gap-2 mb-3">
                                            <div>
                                                <h6 class="fw-bold mb-0"><i class="bi bi-qr-code text-primary me-2"></i>QRIS Cabang</h6>
                                                <small class="text-muted">Gambar QRIS untuk pembayaran instan.</small>
                                            </div>
                                            <?php if ($qris): ?>
                                                <?php if ($qris['is_active']): ?>
                                                    <span class="badge bg-success-subtle text-success rounded-pill px-3">Aktif</span>
                                                <?php else: ?>
                                                    <span class="badge bg-secondary-subtle text-secondary rounded-pill px-3">Nonaktif</span>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </div>

                                        <?php if ($qris && $qrisUrl !== ''): ?>
                                            <div class="text-center p-3 border rounded-3 bg-light mb-3">
                                                <a href="<?= admin_escape($qrisUrl) ?>" target="_blank" rel="noopener" title="Klik untuk memperbesar">
                                                    <img src="<?= admin_escape($qrisUrl) ?>" alt="QRIS <?= admin_escape($b['nama_cabang']) ?>"
                                                        class="img-fluid rounded-2 border bg-white p-1" style="max-height: 170px; object-fit: contain;">
                                                </a>
                                                <small class="text-muted d-block mt-2"><?= admin_escape($qrisFile) ?></small>
                                            </div>
                                        <?php else: ?>
                                            <div class="text-center text-muted small py-4 border rounded-3 bg-light mb-3">
                                                <i class="bi bi-qr-code-scan fs-3 d-block mb-1 text-secondary"></i>
                                                QRIS cabang belum diunggah.
                                            </div>
                                        <?php endif; ?>
                                    </div>

                                    <div class="d-flex flex-wrap gap-2">
                                        <button type="button"
                                            class="btn btn-sm btn-primary rounded-pill px-3 fw-semibold flex-grow-1 btn-open-qris"
                                            data-branch-id="<?= $bid ?>"
                                            data-branch-name="<?= admin_escape($b['nama_cabang']) ?>"
                                            data-has-qris="<?= $qris ? '1' : '0' ?>"
                                            data-bs-toggle="modal"
                                            data-bs-target="#modalUploadQris">
                                            <i class="bi bi-upload me-1"></i> <?= $qris ? 'Ganti Gambar QRIS' : 'Unggah QRIS' ?>
                                        </button>

                                        <?php if ($qris): ?>
                                            <form method="post" action="<?= admin_escape($returnUrl) ?>" class="d-inline">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="toggle_rekening">
                                                <input type="hidden" name="id_rekening" value="<?= (int)$qris['id_rekening'] ?>">
                                                <button type="submit" class="btn btn-sm <?= $qris['is_active'] ? 'btn-outline-warning' : 'btn-outline-success' ?> rounded-pill px-3"
                                                    title="<?= $qris['is_active'] ? 'Nonaktifkan QRIS' : 'Aktifkan QRIS' ?>">
                                                    <?= $qris['is_active'] ? 'Nonaktifkan' : 'Aktifkan' ?>
                                                </button>
                                            </form>

                                            <form method="post" action="<?= admin_escape($returnUrl) ?>" class="d-inline"
                                                onsubmit="return confirm('Hapus QRIS cabang <?= admin_escape($b['nama_cabang']) ?>?')">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="delete_rekening">
                                                <input type="hidden" name="id_rekening" value="<?= (int)$qris['id_rekening'] ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger rounded-pill" title="Hapus QRIS">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<!-- MODAL TAMBAH CABANG -->
<div class="modal fade" id="modalTambahCabang" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" action="<?= admin_escape($returnUrl) ?>" class="modal-content rounded-4 border-0">
            <div class="modal-header border-bottom-0 pb-0">
                <h5 class="modal-title fw-bold">Tambah Cabang Baru</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create">
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label small fw-bold text-muted" for="addNamaCabang">Nama Cabang</label>
                    <input type="text" class="form-control" id="addNamaCabang" name="nama_cabang" maxlength="100" required placeholder="Contoh: Cabang Soekarno Hatta">
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold text-muted" for="addAlamatCabang">Alamat Lengkap</label>
                    <textarea class="form-control" id="addAlamatCabang" name="alamat" rows="2" maxlength="500" required placeholder="Jl. ..."></textarea>
                </div>
                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" id="add24Jam" name="buka_24_jam" value="1">
                    <label class="form-check-label fw-semibold" for="add24Jam">Buka 24 Jam</label>
                </div>
                <div class="row g-2" id="addJamWrap">
                    <div class="col-6">
                        <label class="form-label small fw-bold text-muted" for="addJamBuka">Jam Buka</label>
                        <input type="time" class="form-control" id="addJamBuka" name="jam_buka" value="09:00" required>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-bold text-muted" for="addJamTutup">Jam Tutup</label>
                        <input type="time" class="form-control" id="addJamTutup" name="jam_tutup" value="23:00" required>
                    </div>
                </div>
            </div>
            <div class="modal-footer border-top-0">
                <button type="button" class="btn btn-light rounded-pill" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary rounded-pill px-4">Simpan Cabang</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL EDIT CABANG -->
<div class="modal fade" id="modalEditCabang" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" action="<?= admin_escape($returnUrl) ?>" class="modal-content rounded-4 border-0">
            <div class="modal-header border-bottom-0 pb-0">
                <h5 class="modal-title fw-bold">Edit Cabang</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="id_cabang" id="editIdCabang" value="">
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label small fw-bold text-muted" for="editNamaCabang">Nama Cabang</label>
                    <input type="text" class="form-control" id="editNamaCabang" name="nama_cabang" maxlength="100" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold text-muted" for="editAlamatCabang">Alamat Lengkap</label>
                    <textarea class="form-control" id="editAlamatCabang" name="alamat" rows="2" maxlength="500" required></textarea>
                </div>
                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" id="edit24Jam" name="buka_24_jam" value="1">
                    <label class="form-check-label fw-semibold" for="edit24Jam">Buka 24 Jam</label>
                </div>
                <div class="row g-2" id="editJamWrap">
                    <div class="col-6">
                        <label class="form-label small fw-bold text-muted" for="editJamBuka">Jam Buka</label>
                        <input type="time" class="form-control" id="editJamBuka" name="jam_buka" required>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-bold text-muted" for="editJamTutup">Jam Tutup</label>
                        <input type="time" class="form-control" id="editJamTutup" name="jam_tutup" required>
                    </div>
                </div>
            </div>
            <div class="modal-footer border-top-0">
                <button type="button" class="btn btn-light rounded-pill" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary rounded-pill px-4">Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL TAMBAH / EDIT REKENING TRANSFER -->
<div class="modal fade" id="modalRekening" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" action="<?= admin_escape($returnUrl) ?>" class="modal-content rounded-4 border-0">
            <div class="modal-header border-bottom-0 pb-0">
                <div>
                    <h5 class="modal-title fw-bold" id="rekModalTitle">Tambah Rekening Transfer</h5>
                    <small class="text-muted" id="rekBranchLabel"></small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_transfer">
            <input type="hidden" name="id_cabang" id="rekBranchId" value="">
            <input type="hidden" name="id_rekening" id="rekId" value="">
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label small fw-bold text-muted" for="rekBank">Nama Bank</label>
                    <input type="text" class="form-control" id="rekBank" name="nama_bank" maxlength="50" required placeholder="Contoh: BCA, BRI, Mandiri, BNI">
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold text-muted" for="rekNomor">Nomor Rekening</label>
                    <input type="text" class="form-control" id="rekNomor" name="no_rekening" maxlength="40" required placeholder="Contoh: 1234567890">
                </div>
                <div class="mb-0">
                    <label class="form-label small fw-bold text-muted" for="rekAtasNama">Atas Nama (Pemilik Rekening)</label>
                    <input type="text" class="form-control" id="rekAtasNama" name="atas_nama" maxlength="100" required placeholder="Contoh: PT PS Rental Nusantara">
                </div>
            </div>
            <div class="modal-footer border-top-0">
                <button type="button" class="btn btn-light rounded-pill" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary rounded-pill px-4">Simpan Rekening</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL UPLOAD / GANTI QRIS -->
<div class="modal fade" id="modalUploadQris" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" action="<?= admin_escape($returnUrl) ?>" enctype="multipart/form-data" class="modal-content rounded-4 border-0">
            <div class="modal-header border-bottom-0 pb-0">
                <div>
                    <h5 class="modal-title fw-bold" id="qrisModalTitle">Unggah QRIS Cabang</h5>
                    <small class="text-muted" id="qrisBranchLabel"></small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="upload_qris">
            <input type="hidden" name="id_cabang" id="qrisBranchId" value="">
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label small fw-bold text-muted" for="inputFileQris">Pilih Gambar QRIS (JPG, PNG, WebP · Maks. 2 MB)</label>
                    <input type="file" class="form-control" id="inputFileQris" name="file_qris" accept="image/jpeg,image/png,image/webp" required>
                </div>
                <div class="text-center p-3 border rounded-3 bg-light d-none" id="qrisPreviewBox">
                    <small class="text-muted d-block mb-2">Pratinjau QRIS:</small>
                    <img id="qrisPreviewImg" alt="Pratinjau QRIS" class="img-fluid rounded-2 border bg-white p-1" style="max-height: 220px; object-fit: contain;">
                </div>
            </div>
            <div class="modal-footer border-top-0">
                <button type="button" class="btn btn-light rounded-pill" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary rounded-pill px-4">Simpan QRIS</button>
            </div>
        </form>
    </div>
</div>

<script>
    document.addEventListener('DOMContentLoaded', () => {
        const toggleJam = (chk, wrap, buka, tutup) => {
            const is24 = chk.checked;
            wrap.classList.toggle('d-none', is24);
            buka.required = !is24;
            tutup.required = !is24;
            buka.disabled = is24;
            tutup.disabled = is24;
        };

        const add24 = document.getElementById('add24Jam');
        const addWrap = document.getElementById('addJamWrap');
        const addBuka = document.getElementById('addJamBuka');
        const addTutup = document.getElementById('addJamTutup');
        add24?.addEventListener('change', () => toggleJam(add24, addWrap, addBuka, addTutup));

        const edit24 = document.getElementById('edit24Jam');
        const editWrap = document.getElementById('editJamWrap');
        const editBuka = document.getElementById('editJamBuka');
        const editTutup = document.getElementById('editJamTutup');
        edit24?.addEventListener('change', () => toggleJam(edit24, editWrap, editBuka, editTutup));

        document.querySelectorAll('.btn-edit-cabang').forEach(btn => {
            btn.addEventListener('click', () => {
                document.getElementById('editIdCabang').value = btn.dataset.id;
                document.getElementById('editNamaCabang').value = btn.dataset.nama;
                document.getElementById('editAlamatCabang').value = btn.dataset.alamat;
                editBuka.value = btn.dataset.buka;
                editTutup.value = btn.dataset.tutup;
                edit24.checked = btn.dataset.is24 === '1';
                toggleJam(edit24, editWrap, editBuka, editTutup);
            });
        });

        document.querySelectorAll('.btn-add-rekening').forEach(btn => {
            btn.addEventListener('click', () => {
                document.getElementById('rekModalTitle').textContent = 'Tambah Rekening Transfer';
                document.getElementById('rekBranchLabel').textContent = 'Cabang: ' + btn.dataset.branchName;
                document.getElementById('rekBranchId').value = btn.dataset.branchId;
                document.getElementById('rekId').value = '';
                document.getElementById('rekBank').value = '';
                document.getElementById('rekNomor').value = '';
                document.getElementById('rekAtasNama').value = '';
            });
        });

        document.querySelectorAll('.btn-edit-rekening').forEach(btn => {
            btn.addEventListener('click', () => {
                document.getElementById('rekModalTitle').textContent = 'Edit Rekening Transfer';
                document.getElementById('rekBranchLabel').textContent = 'Cabang: ' + btn.dataset.branchName;
                document.getElementById('rekBranchId').value = btn.dataset.branchId;
                document.getElementById('rekId').value = btn.dataset.rekId;
                document.getElementById('rekBank').value = btn.dataset.bank;
                document.getElementById('rekNomor').value = btn.dataset.norek;
                document.getElementById('rekAtasNama').value = btn.dataset.an;
            });
        });

        const inputFileQris = document.getElementById('inputFileQris');
        const qrisPreviewBox = document.getElementById('qrisPreviewBox');
        const qrisPreviewImg = document.getElementById('qrisPreviewImg');

        document.querySelectorAll('.btn-open-qris').forEach(btn => {
            btn.addEventListener('click', () => {
                document.getElementById('qrisModalTitle').textContent =
                    btn.dataset.hasQris === '1' ? 'Ganti Gambar QRIS' : 'Unggah QRIS Cabang';
                document.getElementById('qrisBranchLabel').textContent = 'Cabang: ' + btn.dataset.branchName;
                document.getElementById('qrisBranchId').value = btn.dataset.branchId;
                if (inputFileQris) inputFileQris.value = '';
                qrisPreviewBox?.classList.add('d-none');
                qrisPreviewImg?.removeAttribute('src');
            });
        });

        inputFileQris?.addEventListener('change', () => {
            const file = inputFileQris.files && inputFileQris.files[0];
            if (!file) {
                qrisPreviewBox?.classList.add('d-none');
                return;
            }
            const reader = new FileReader();
            reader.onload = (e) => {
                qrisPreviewImg.src = e.target.result;
                qrisPreviewBox.classList.remove('d-none');
            };
            reader.readAsDataURL(file);
        });
    });
</script>

<?php admin_page_footer(); ?>