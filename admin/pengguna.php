<?php
require_once __DIR__ . '/_common.php';
require_role(['owner', 'admin']);

$user = current_user();
$role = (string) ($user['role'] ?? '');
$branches = $pdo->query(
    'SELECT id_cabang, nama_cabang FROM cabang WHERE is_active = TRUE ORDER BY nama_cabang'
)->fetchAll();

if ($role === 'admin') {
    $branchId = (int) ($user['id_cabang'] ?? 0);
    $branch = null;
    foreach ($branches as $option) {
        if ((int) $option['id_cabang'] === $branchId) {
            $branch = $option;
            break;
        }
    }
    $branchError = $branch ? null : 'Admin belum memiliki cabang aktif yang valid.';
} else {
    $selected = filter_var($_REQUEST['branch_id'] ?? 0, FILTER_VALIDATE_INT);
    $branchId = $selected ?: (int) ($branches[0]['id_cabang'] ?? 0);
    $branch = null;
    foreach ($branches as $option) {
        if ((int) $option['id_cabang'] === $branchId) {
            $branch = $option;
            break;
        }
    }
    $branchError = $branch ? null : 'Cabang belum ditentukan.';
}

$returnUrl = 'pengguna.php' . ($branchId ? admin_branch_query($branchId) : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token()) {
        admin_flash('Form sudah kedaluwarsa. Muat ulang halaman lalu coba lagi.');
    } else {
        $action = (string) ($_POST['action'] ?? '');
        try {
            if ($action === 'create') {
                $nama = trim(preg_replace('/\s+/u', ' ', (string) ($_POST['nama'] ?? '')) ?? '');
                $email = strtolower(trim((string) ($_POST['email'] ?? '')));
                $noWa = preg_replace('/\D/', '', (string) ($_POST['no_wa'] ?? ''));
                $password = (string) ($_POST['password'] ?? '');
                $targetRole = (string) ($_POST['role'] ?? '');
                $targetBranch = (int) ($_POST['id_cabang'] ?? 0);

                if ($role !== 'owner') {
                    $targetRole = 'operator';
                    $targetBranch = $branchId;
                }
                if (!preg_match('/^[\p{L}\p{M}][\p{L}\p{M} .\'-]*$/u', $nama) || mb_strlen($nama) < 2 || mb_strlen($nama) > 100) {
                    throw new InvalidArgumentException('Nama pengguna tidak valid.');
                }
                if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
                    throw new InvalidArgumentException('Format email tidak valid.');
                }
                if (!preg_match('/^08[1-9][0-9]{7,10}$/', $noWa)) {
                    throw new InvalidArgumentException('Nomor WhatsApp tidak valid.');
                }
                if (strlen($password) < 8 || strlen($password) > 72) {
                    throw new InvalidArgumentException('Password harus terdiri dari 8-72 karakter.');
                }
                if (!in_array($targetRole, $role === 'owner' ? ['owner', 'admin', 'operator'] : ['operator'], true)) {
                    throw new InvalidArgumentException('Role pengguna tidak diperbolehkan.');
                }
                if (!in_array($targetRole, ['admin', 'operator'], true) && $targetBranch !== 0) {
                    $targetBranch = 0;
                }
                if (in_array($targetRole, ['admin', 'operator'], true)) {
                    $validBranch = $pdo->prepare('SELECT 1 FROM cabang WHERE id_cabang = :id AND is_active = TRUE');
                    $validBranch->execute(['id' => $targetBranch]);
                    if (!$validBranch->fetchColumn()) {
                        throw new InvalidArgumentException('Cabang tidak valid.');
                    }
                }

                $insert = $pdo->prepare(
                    "INSERT INTO users (nama, email, password, no_wa, role, id_cabang, status_verifikasi)
                     VALUES (:nama, :email, :password, :no_wa, :role, :branch, 'verified')"
                );
                $insert->execute([
                    'nama' => $nama,
                    'email' => $email,
                    'password' => password_hash($password, PASSWORD_DEFAULT),
                    'no_wa' => $noWa,
                    'role' => $targetRole,
                    'branch' => $targetBranch ?: null,
                ]);
                admin_flash('Pengguna berhasil ditambahkan.');
            } elseif ($action === 'update') {
                $targetId = filter_var($_POST['id_user'] ?? 0, FILTER_VALIDATE_INT);
                $targetBranch = (int) ($_POST['id_cabang'] ?? 0);
                $targetRole = (string) ($_POST['role'] ?? '');
                if (!$targetId) {
                    throw new InvalidArgumentException('Pengguna tidak valid.');
                }

                $get = $pdo->prepare('SELECT id_cabang, role FROM users WHERE id_user = :id');
                $get->execute(['id' => $targetId]);
                $target = $get->fetch();
                if (!$target) {
                    throw new InvalidArgumentException('Pengguna tidak ditemukan.');
                }

                if ($role === 'admin') {
                    if ($target['role'] !== 'operator' || (int) $target['id_cabang'] !== $branchId) {
                        throw new InvalidArgumentException('Admin hanya dapat mengelola akun Operator di cabangnya sendiri.');
                    }
                    $targetRole = 'operator';
                    $targetBranch = $branchId;
                } elseif (!in_array($targetRole, ['owner', 'admin', 'operator'], true)) {
                    throw new InvalidArgumentException('Role pengguna tidak valid.');
                }

                if (in_array($targetRole, ['admin', 'operator'], true)) {
                    $validBranch = $pdo->prepare('SELECT 1 FROM cabang WHERE id_cabang = :id AND is_active = TRUE');
                    $validBranch->execute(['id' => $targetBranch]);
                    if (!$validBranch->fetchColumn()) {
                        throw new InvalidArgumentException('Cabang tidak valid atau sedang nonaktif.');
                    }
                } else {
                    $targetBranch = 0;
                }

                $update = $pdo->prepare(
                    'UPDATE users SET role = :role, id_cabang = :branch, updated_at = now() WHERE id_user = :id'
                );
                $update->execute([
                    'role' => $targetRole,
                    'branch' => $targetBranch ?: null,
                    'id' => $targetId,
                ]);
                admin_flash('Role dan cabang pengguna berhasil diperbarui.');
            } elseif ($action === 'toggle_active') {
                $targetId = filter_var($_POST['id_user'] ?? 0, FILTER_VALIDATE_INT);
                if (!$targetId || $targetId === (int) $user['id_user']) {
                    throw new InvalidArgumentException('Akun tersebut tidak dapat dinonaktifkan.');
                }
                $get = $pdo->prepare('SELECT role, id_cabang FROM users WHERE id_user = :id');
                $get->execute(['id' => $targetId]);
                $target = $get->fetch();
                if (!$target) {
                    throw new InvalidArgumentException('Pengguna tidak ditemukan.');
                }
                if ($role === 'admin' && ((int) $target['id_cabang'] !== $branchId || $target['role'] !== 'operator')) {
                    throw new InvalidArgumentException('Admin hanya dapat menonaktifkan akun Operator di cabangnya sendiri.');
                }
                $pdo->prepare('UPDATE users SET is_active = NOT is_active, updated_at = now() WHERE id_user = :id')
                    ->execute(['id' => $targetId]);
                admin_flash('Status akun pengguna berhasil diperbarui.');
            } else {
                throw new InvalidArgumentException('Aksi tidak dikenali.');
            }
        } catch (InvalidArgumentException $e) {
            admin_flash($e->getMessage());
        } catch (PDOException $e) {
            error_log('Pengelolaan pengguna gagal: ' . $e->getMessage());
            $code = (string) ($e->errorInfo[0] ?? $e->getCode());
            admin_flash($code === '23505' ? 'Email sudah digunakan pengguna lain.' : 'Pengguna gagal disimpan.');
        }
    }
    header('Location: ' . $returnUrl);
    exit;
}

if ($role === 'owner') {
    $staff = $pdo->query(
        "SELECT u.id_user, u.nama, u.email, u.no_wa, u.role, u.id_cabang, u.is_active, u.last_login_at,
                c.nama_cabang
           FROM users u
           LEFT JOIN cabang c ON c.id_cabang = u.id_cabang
          WHERE u.role IN ('owner', 'admin', 'operator')
          ORDER BY CASE u.role WHEN 'owner' THEN 1 WHEN 'admin' THEN 2 ELSE 3 END, u.nama"
    )->fetchAll();
} else {
    $staffQuery = $pdo->prepare(
        "SELECT u.id_user, u.nama, u.email, u.no_wa, u.role, u.id_cabang, u.is_active, u.last_login_at,
                c.nama_cabang
           FROM users u
           LEFT JOIN cabang c ON c.id_cabang = u.id_cabang
          WHERE u.role IN ('admin', 'operator') AND u.id_cabang = :branch
          ORDER BY CASE u.role WHEN 'admin' THEN 1 ELSE 2 END, u.nama"
    );
    $staffQuery->execute(['branch' => $branchId]);
    $staff = $staffQuery->fetchAll();
}

admin_page_header('Pengguna', 'users', $branch, $branches, $branchId);
?>
<?php admin_tabs_akses('users', $branchId); ?>
<?php if ($branchError): ?>
    <div class="alert alert-warning rounded-4"><?= admin_escape($branchError) ?></div>
<?php endif; ?>
<div class="row g-4">
    <div class="col-12">
        <section class="card border-0 shadow-sm rounded-4">
            <div class="card-body p-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                    <div>
                        <h2 class="h5 fw-bold mb-1">Daftar pengguna staf</h2>
                        <p class="text-muted mb-0">Kelola akun Admin dan Operator cabang.</p>
                    </div>
                    <button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#modalPengguna">
                        <i class="bi bi-person-plus me-1"></i> Tambah pengguna
                    </button>
                </div>
            </div>
        </section>
    </div>
    <div class="col-12">
        <section class="card border-0 shadow-sm rounded-4">
            <div class="card-body p-3 p-md-4">
                <?php if (!$staff): ?>
                    <p class="text-muted mb-0">Belum ada pengguna staf.</p>
                <?php else: ?>
                    <div class="d-md-none d-flex flex-column gap-3" id="listStaffMobile">
                        <?php foreach ($staff as $staffMember): ?>
                            <article class="staff-card border rounded-4 p-3 bg-white shadow-sm">
                                <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                    <div class="min-w-0">
                                        <div class="fw-bold text-dark lh-sm"><?= admin_escape($staffMember['nama']) ?></div>
                                        <small class="text-muted d-block text-break"><?= admin_escape($staffMember['email']) ?></small>
                                    </div>
                                    <span class="badge bg-secondary flex-shrink-0"><?= admin_escape(ucfirst($staffMember['role'])) ?></span>
                                </div>

                                <div class="d-flex justify-content-between align-items-center small border-top pt-2 mt-2 gap-2">
                                    <span class="text-muted">Cabang: <strong class="text-dark"><?= admin_escape($staffMember['nama_cabang'] ?: 'Semua cabang') ?></strong></span>
                                    <span><?= $staffMember['is_active'] ? '<span class="text-success fw-semibold">Aktif</span>' : '<span class="text-danger fw-semibold">Nonaktif</span>' ?></span>
                                </div>

                                <?php if ((int) $staffMember['id_user'] !== (int) $user['id_user']): ?>
                                    <div class="border-top pt-2 mt-2 d-flex flex-column gap-2">
                                        <form method="post" class="m-0">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="toggle_active">
                                            <input type="hidden" name="id_user" value="<?= (int) $staffMember['id_user'] ?>">
                                            <?php if ($branchId): ?><input type="hidden" name="branch_id" value="<?= $branchId ?>"><?php endif; ?>
                                            <button class="btn btn-sm w-100 <?= $staffMember['is_active'] ? 'btn-outline-danger' : 'btn-outline-success' ?>" type="submit">
                                                <?= $staffMember['is_active'] ? 'Nonaktifkan' : 'Aktifkan' ?>
                                            </button>
                                        </form>
                                        <?php if ($role === 'owner' && in_array($staffMember['role'], ['admin', 'operator'], true)): ?>
                                            <form method="post" class="d-flex flex-wrap gap-1 align-items-center">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="update">
                                                <input type="hidden" name="id_user" value="<?= (int) $staffMember['id_user'] ?>">
                                                <?php if ($branchId): ?><input type="hidden" name="branch_id" value="<?= $branchId ?>"><?php endif; ?>
                                                <select class="form-select form-select-sm flex-fill" name="role" style="width:auto">
                                                    <option value="admin" <?= $staffMember['role'] === 'admin' ? 'selected' : '' ?>>Admin</option>
                                                    <option value="operator" <?= $staffMember['role'] === 'operator' ? 'selected' : '' ?>>Operator</option>
                                                </select>
                                                <select class="form-select form-select-sm flex-fill" name="id_cabang" style="width:auto">
                                                    <?php foreach ($branches as $option): ?>
                                                        <option value="<?= (int) $option['id_cabang'] ?>" <?= (int) $staffMember['id_cabang'] === (int) $option['id_cabang'] ? 'selected' : '' ?>><?= admin_escape($option['nama_cabang']) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <button class="btn btn-sm btn-outline-primary" type="submit">Simpan</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </article>
                        <?php endforeach; ?>
                    </div>

                    <div class="d-flex d-md-none justify-content-between align-items-center flex-wrap gap-2 mt-3 pt-2">
                        <small class="text-muted" id="infoStaffMobile"></small>
                        <ul class="pagination pagination-sm mb-0" id="pagingStaffMobile"></ul>
                    </div>

                    <div class="table-responsive d-none d-md-block">
                        <table class="table align-middle mb-0">
                            <thead><tr><th>Nama</th><th>Role</th><th>Cabang</th><th>Status</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach ($staff as $staffMember): ?>
                                    <tr>
                                        <td><strong><?= admin_escape($staffMember['nama']) ?></strong><br><small class="text-muted"><?= admin_escape($staffMember['email']) ?></small></td>
                                        <td><span class="badge bg-secondary"><?= admin_escape(ucfirst($staffMember['role'])) ?></span></td>
                                        <td><?= admin_escape($staffMember['nama_cabang'] ?: 'Semua cabang') ?></td>
                                        <td><?= $staffMember['is_active'] ? '<span class="text-success">Aktif</span>' : '<span class="text-danger">Nonaktif</span>' ?></td>
                                        <td class="text-end">
                                            <?php if ((int) $staffMember['id_user'] !== (int) $user['id_user']): ?>
                                                <form method="post" class="d-inline">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="action" value="toggle_active">
                                                    <input type="hidden" name="id_user" value="<?= (int) $staffMember['id_user'] ?>">
                                                    <?php if ($branchId): ?><input type="hidden" name="branch_id" value="<?= $branchId ?>"><?php endif; ?>
                                                    <button class="btn btn-sm <?= $staffMember['is_active'] ? 'btn-outline-danger' : 'btn-outline-success' ?>" type="submit">
                                                        <?= $staffMember['is_active'] ? 'Nonaktifkan' : 'Aktifkan' ?>
                                                    </button>
                                                </form>
                                                <?php if ($role === 'owner' && in_array($staffMember['role'], ['admin', 'operator'], true)): ?>
                                                    <form method="post" class="d-flex flex-wrap gap-1 align-items-center justify-content-end mt-2">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="update">
                                                        <input type="hidden" name="id_user" value="<?= (int) $staffMember['id_user'] ?>">
                                                        <?php if ($branchId): ?><input type="hidden" name="branch_id" value="<?= $branchId ?>"><?php endif; ?>
                                                        <select class="form-select form-select-sm" name="role" style="width:auto">
                                                            <option value="admin" <?= $staffMember['role'] === 'admin' ? 'selected' : '' ?>>Admin</option>
                                                            <option value="operator" <?= $staffMember['role'] === 'operator' ? 'selected' : '' ?>>Operator</option>
                                                        </select>
                                                        <select class="form-select form-select-sm" name="id_cabang" style="width:auto">
                                                            <?php foreach ($branches as $option): ?>
                                                                <option value="<?= (int) $option['id_cabang'] ?>" <?= (int) $staffMember['id_cabang'] === (int) $option['id_cabang'] ? 'selected' : '' ?>><?= admin_escape($option['nama_cabang']) ?></option>
                                                            <?php endforeach; ?>
                                                        </select>
                                                        <button class="btn btn-sm btn-outline-primary" type="submit">Simpan</button>
                                                    </form>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </td>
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
<div class="modal fade" id="modalPengguna" tabindex="-1" aria-labelledby="judulModalPengguna" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 rounded-4 shadow">
            <form method="post">
                <div class="modal-header">
                    <div>
                        <h2 class="modal-title h5 fw-bold" id="judulModalPengguna">Tambah pengguna staf</h2>
                        <p class="text-muted small mb-0">Buat akun Admin atau Operator beserta cabangnya.</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <div class="modal-body">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="create">
                    <?php if ($branchId): ?><input type="hidden" name="branch_id" value="<?= $branchId ?>"><?php endif; ?>
                    <div class="mb-3">
                        <label class="form-label" for="nama">Nama</label>
                        <input class="form-control" id="nama" name="nama" maxlength="100" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="email">Email</label>
                        <input class="form-control" id="email" name="email" type="email" maxlength="100" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="no_wa">WhatsApp</label>
                        <input class="form-control" id="no_wa" name="no_wa" maxlength="20" placeholder="08xxxxxxxxxx" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="password">Password</label>
                        <input class="form-control" id="password" name="password" type="password" minlength="8" maxlength="72" required>
                    </div>
                    <?php if ($role === 'owner'): ?>
                        <div class="mb-3">
                            <label class="form-label" for="role">Role</label>
                            <select class="form-select" id="role" name="role">
                                <option value="admin">Admin</option>
                                <option value="operator">Operator</option>
                                <option value="owner">Owner</option>
                            </select>
                        </div>
                        <div>
                            <label class="form-label" for="id_cabang">Cabang</label>
                            <select class="form-select" id="id_cabang" name="id_cabang">
                                <option value="0">Semua cabang (khusus Owner)</option>
                                <?php foreach ($branches as $option): ?>
                                    <option value="<?= (int) $option['id_cabang'] ?>" <?= (int) $option['id_cabang'] === $branchId ? 'selected' : '' ?>><?= admin_escape($option['nama_cabang']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php else: ?>
                        <input type="hidden" name="role" value="operator">
                        <div class="alert alert-light border mb-0">Role Operator · <?= admin_escape($branch['nama_cabang'] ?? '-') ?></div>
                    <?php endif; ?>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
                    <button class="btn btn-primary" type="submit"><i class="bi bi-person-plus me-1"></i> Tambah pengguna</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
    document.addEventListener('DOMContentLoaded', () => {
        const cards = Array.from(document.querySelectorAll('#listStaffMobile article.staff-card'));
        const infoEl = document.getElementById('infoStaffMobile');
        const pagingEl = document.getElementById('pagingStaffMobile');
        if (!cards.length || !infoEl || !pagingEl) return;

        const PER_PAGE = 2;
        let currentPage = 1;

        function createPageItem(label, targetPage, disabled = false, active = false) {
            const li = document.createElement('li');
            li.className = 'page-item' + (disabled ? ' disabled' : '') + (active ? ' active' : '');
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'page-link';
            btn.textContent = label;
            if (!disabled && !active && targetPage !== null) {
                btn.addEventListener('click', () => {
                    currentPage = targetPage;
                    render();
                });
            }
            li.appendChild(btn);
            return li;
        }

        function render() {
            const totalItems = cards.length;
            const totalPages = Math.max(1, Math.ceil(totalItems / PER_PAGE));
            if (currentPage > totalPages) currentPage = totalPages;

            const startIdx = (currentPage - 1) * PER_PAGE;
            const endIdx = startIdx + PER_PAGE;

            cards.forEach((card, idx) => {
                card.classList.toggle('d-none', idx < startIdx || idx >= endIdx);
            });

            infoEl.textContent = `Menampilkan ${startIdx + 1}–${Math.min(endIdx, totalItems)} dari ${totalItems} staf`;

            pagingEl.innerHTML = '';
            if (totalPages <= 1) return;

            pagingEl.appendChild(createPageItem('«', currentPage - 1, currentPage === 1));
            for (let p = 1; p <= totalPages; p++) {
                pagingEl.appendChild(createPageItem(String(p), p, false, p === currentPage));
            }
            pagingEl.appendChild(createPageItem('»', currentPage + 1, currentPage === totalPages));
        }

        render();
    });
</script>
<?php admin_page_footer(); ?>