<?php
require_once __DIR__ . '/_common.php';
require_once __DIR__ . '/../config/sewa.php';
require_role(['owner', 'admin']);

$user = current_user();
[$branches, $branchId, $branch, $branchError] = admin_branch_context($pdo, $user);
$returnUrl = 'unit-ps.php' . ($branchId ? admin_branch_query($branchId) : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$branchId || !verify_csrf_token()) {
        admin_flash(!$branchId ? $branchError : 'Form kedaluwarsa. Muat ulang halaman, lalu coba lagi.');
        header('Location: ' . $returnUrl);
        exit;
    }

    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'save_package') {
            $packageId   = filter_var($_POST['id_paket'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
            $isUpdate    = $packageId > 0;
            $code        = strtoupper(trim((string)($_POST['kode_paket'] ?? '')));
            $name        = trim((string)($_POST['nama_paket'] ?? ''));
            $category    = (string)($_POST['kategori'] ?? '');
            $badge       = trim((string)($_POST['label_badge'] ?? 'KONSOL ONLY'));
            $highlight   = trim((string)($_POST['tag_highlight'] ?? ''));
            $description = trim((string)($_POST['deskripsi'] ?? ''));
            $override    = ($_POST['override_status'] ?? 'auto') === 'Maintenance' ? 'Maintenance' : 'auto';

            $prices = [];
            foreach (['harga_wk_12h', 'harga_wk_24h', 'harga_wn_12h', 'harga_wn_24h'] as $field) {
                $val = filter_var($_POST[$field] ?? 0, FILTER_VALIDATE_FLOAT);
                if ($val === false || $val < 0 || $val > 99999999) {
                    throw new InvalidArgumentException('Tarif harus berupa angka yang tidak negatif.');
                }
                $prices[$field] = $val;
            }

            if ($code === '' || strlen($code) > 50 || !preg_match('/^[A-Z0-9._-]+$/', $code)) {
                throw new InvalidArgumentException('Kode paket wajib diisi (maksimal 50 karakter; gunakan huruf kapital, angka, titik, atau tanda hubung).');
            }
            if ($name === '' || strlen($name) > 100 || !in_array($category, ['ps3', 'ps4', 'ps5', 'playbox', 'combo', 'tv'], true)) {
                throw new InvalidArgumentException('Nama dan kategori paket wajib diisi dengan benar.');
            }
            if ($badge === '' || strlen($badge) > 50 || strlen($highlight) > 100 || $description === '') {
                throw new InvalidArgumentException('Badge, deskripsi, atau tag highlight paket tidak valid.');
            }

            $tarifDitempat = [];
            if ($category === 'combo') {
                $rawDt  = is_array($_POST['tarif_ditempat'] ?? null) ? $_POST['tarif_ditempat'] : [];
                $dt1Raw = trim((string)($rawDt[1] ?? ''));
                $dt3Raw = trim((string)($rawDt[3] ?? ''));

                $dt1 = $dt1Raw === '' ? null : filter_var($dt1Raw, FILTER_VALIDATE_INT);
                $dt3 = $dt3Raw === '' ? null : filter_var($dt3Raw, FILTER_VALIDATE_INT);

                if ($dt1 === false || ($dt1 !== null && ($dt1 < 1 || $dt1 > 10000000))) {
                    throw new InvalidArgumentException('Tarif sewa di tempat per jam (1 jam) tidak valid.');
                }
                if ($dt3 === false || ($dt3 !== null && ($dt3 < 1 || $dt3 > 10000000))) {
                    throw new InvalidArgumentException('Tarif paket 3 jam sewa di tempat tidak valid.');
                }
                if ($dt1 === null && $dt3 !== null) {
                    throw new InvalidArgumentException('Tarif per jam (1 jam) wajib diisi jika ingin mengatur tarif paket 3 jam.');
                }
                if ($dt1 !== null) {
                    $tarifDitempat[1] = $dt1;
                    if ($dt3 !== null) {
                        if ($dt3 < $dt1) {
                            throw new InvalidArgumentException('Harga paket 3 jam tidak boleh lebih murah dari tarif 1 jam.');
                        }
                        if ($dt3 > $dt1 * 3) {
                            throw new InvalidArgumentException('Harga paket 3 jam tidak boleh lebih mahal dari 3x tarif per jam.');
                        }
                        $tarifDitempat[3] = $dt3;
                    }
                }
            }

            $duplicate = $pdo->prepare(
                'SELECT 1 FROM paket_sewa WHERE id_cabang = :branch AND kode_paket = :code AND id_paket <> :id LIMIT 1'
            );
            $duplicate->execute(['branch' => $branchId, 'code' => $code, 'id' => $packageId]);
            if ($duplicate->fetchColumn()) {
                throw new InvalidArgumentException('Kode paket "' . $code . '" sudah digunakan di cabang ini.');
            }

            if ($isUpdate) {
                $exists = $pdo->prepare('SELECT kategori FROM paket_sewa WHERE id_paket = :id AND id_cabang = :branch');
                $exists->execute(['id' => $packageId, 'branch' => $branchId]);
                $oldCategory = $exists->fetchColumn();
                if (!$oldCategory) {
                    throw new InvalidArgumentException('Paket tidak ditemukan pada cabang ini.');
                }
            }

            $comboComponents = [];
            $stockToAdd = 0;
            $roomPrefix = 'Unit';

            if ($category === 'combo') {
                if ($isUpdate) {
                    $hasPhysical = $pdo->prepare('SELECT COUNT(*) FROM unit_ps WHERE id_paket = :id');
                    $hasPhysical->execute(['id' => $packageId]);
                    if ((int)$hasPhysical->fetchColumn() > 0) {
                        throw new InvalidArgumentException('Paket ini masih memiliki unit fisik terdaftar. Hapus unit fisiknya terlebih dahulu sebelum mengubah menjadi Combo.');
                    }
                }

                $rawChildIds = $_POST['komponen_id'] ?? [];
                $rawChildQty = $_POST['komponen_jumlah'] ?? [];
                if (is_array($rawChildIds) && is_array($rawChildQty)) {
                    foreach ($rawChildIds as $idx => $cidRaw) {
                        $cid = filter_var($cidRaw, FILTER_VALIDATE_INT);
                        $qty = filter_var($rawChildQty[$idx] ?? 0, FILTER_VALIDATE_INT);
                        if ($cid && $qty && $qty > 0) {
                            $comboComponents[$cid] = ($comboComponents[$cid] ?? 0) + $qty;
                        }
                    }
                }
                if (!$comboComponents) {
                    throw new InvalidArgumentException('Paket Combo wajib memiliki minimal 1 komponen unit (misalnya PS4 + TV LED).');
                }
            } else {
                $roomPrefix = trim((string)($_POST['nama_ruang'] ?? 'Unit'));
                $stockToAdd = filter_var($_POST['stok_tambah'] ?? 0, FILTER_VALIDATE_INT);
                if ($stockToAdd === false || $stockToAdd < 0 || $stockToAdd > 50 || (!$isUpdate && $stockToAdd < 1)) {
                    throw new InvalidArgumentException('Jumlah unit baru harus antara 1-50 untuk paket baru, dan 0-50 untuk paket yang sudah ada.');
                }
                if ($roomPrefix === '' || strlen($roomPrefix) > 80) {
                    throw new InvalidArgumentException('Nama ruang / lokasi wajib diisi (maksimal 80 karakter).');
                }
            }

            $pdo->beginTransaction();

            if ($isUpdate) {
                $save = $pdo->prepare(
                    'UPDATE paket_sewa
                     SET kode_paket = :code, nama_paket = :name, kategori = :category,
                         label_badge = :badge, tag_highlight = :highlight, deskripsi = :description,
                         harga_wk_12h = :wk12, harga_wk_24h = :wk24, harga_wn_12h = :wn12,
                         harga_wn_24h = :wn24, denda_per_jam = :denda, override_status = :override,
                         is_active = TRUE
                     WHERE id_paket = :id AND id_cabang = :branch'
                );
                $save->execute([
                    'code'        => $code,
                    'name'        => $name,
                    'category'    => $category,
                    'badge'       => $badge,
                    'highlight'   => $highlight !== '' ? $highlight : null,
                    'description' => $description,
                    'wk12'        => $prices['harga_wk_12h'],
                    'wk24'        => $prices['harga_wk_24h'],
                    'wn12'        => $prices['harga_wn_12h'],
                    'wn24'        => $prices['harga_wn_24h'],
                    'denda'       => DENDA_TARIF_PER_JAM,
                    'override'    => $override,
                    'id'          => $packageId,
                    'branch'      => $branchId,
                ]);
            } else {
                $save = $pdo->prepare(
                    'INSERT INTO paket_sewa
                     (id_cabang, kode_paket, nama_paket, kategori, label_badge, tag_highlight, deskripsi,
                      harga_wk_12h, harga_wk_24h, harga_wn_12h, harga_wn_24h, denda_per_jam, override_status)
                     VALUES (:branch, :code, :name, :category, :badge, :highlight, :description,
                      :wk12, :wk24, :wn12, :wn24, :denda, :override)
                     RETURNING id_paket'
                );
                $save->execute([
                    'branch'      => $branchId,
                    'code'        => $code,
                    'name'        => $name,
                    'category'    => $category,
                    'badge'       => $badge,
                    'highlight'   => $highlight !== '' ? $highlight : null,
                    'description' => $description,
                    'wk12'        => $prices['harga_wk_12h'],
                    'wk24'        => $prices['harga_wk_24h'],
                    'wn12'        => $prices['harga_wn_12h'],
                    'wn24'        => $prices['harga_wn_24h'],
                    'denda'       => DENDA_TARIF_PER_JAM,
                    'override'    => $override,
                ]);
                $packageId = (int)$save->fetchColumn();
            }

            if ($category === 'combo') {
                $pdo->prepare('DELETE FROM paket_komponen WHERE id_paket_parent = :id')
                    ->execute(['id' => $packageId]);

                $insComp = $pdo->prepare(
                    'INSERT INTO paket_komponen (id_paket_parent, id_paket_child, jumlah)
                     VALUES (:parent, :child, :qty)'
                );
                foreach ($comboComponents as $childId => $qty) {
                    if ($childId === $packageId) {
                        throw new InvalidArgumentException('Paket tidak dapat menjadi komponen bagi dirinya sendiri.');
                    }
                    $insComp->execute([
                        'parent' => $packageId,
                        'child'  => $childId,
                        'qty'    => $qty,
                    ]);
                }

                $pdo->prepare('DELETE FROM tarif_ditempat WHERE id_paket = :id')
                    ->execute(['id' => $packageId]);

                if ($tarifDitempat) {
                    $insTarifDt = $pdo->prepare(
                        'INSERT INTO tarif_ditempat (id_paket, durasi_jam, harga) VALUES (:id, :jam, :harga)'
                    );
                    foreach ($tarifDitempat as $jam => $harga) {
                        $insTarifDt->execute([
                            'id'    => $packageId,
                            'jam'   => $jam,
                            'harga' => $harga,
                        ]);
                    }
                }
            } else {
                $pdo->prepare('DELETE FROM paket_komponen WHERE id_paket_parent = :id')
                    ->execute(['id' => $packageId]);
                $pdo->prepare('DELETE FROM tarif_ditempat WHERE id_paket = :id')
                    ->execute(['id' => $packageId]);

                if ($stockToAdd > 0) {
                    $count = $pdo->prepare('SELECT COUNT(*) FROM unit_ps WHERE id_paket = :id');
                    $count->execute(['id' => $packageId]);
                    $firstNumber = (int)$count->fetchColumn() + 1;

                    $addUnit = $pdo->prepare(
                        "INSERT INTO unit_ps (id_cabang, id_paket, kode_barcode, nama_unit_ruang, status_unit)
                         VALUES (:branch, :package, :barcode, :room, 'tersedia')"
                    );
                    for ($i = 0; $i < $stockToAdd; $i++) {
                        $suffix = strtoupper(bin2hex(random_bytes(3)));
                        $addUnit->execute([
                            'branch'  => $branchId,
                            'package' => $packageId,
                            'barcode' => $code . '-' . $suffix,
                            'room'    => $roomPrefix . ' #' . ($firstNumber + $i),
                        ]);
                    }
                }
            }

            $pdo->commit();
            admin_flash($isUpdate ? 'Data paket & unit berhasil diperbarui.' : 'Paket / unit baru berhasil ditambahkan.');
        } elseif ($action === 'add_units') {
            $packageId  = filter_var($_POST['id_paket'] ?? 0, FILTER_VALIDATE_INT);
            $stockToAdd = filter_var($_POST['stok_tambah'] ?? 0, FILTER_VALIDATE_INT);
            $roomPrefix = trim((string)($_POST['nama_ruang'] ?? 'Unit'));

            if (!$packageId || !$stockToAdd || $stockToAdd < 1 || $stockToAdd > 50) {
                throw new InvalidArgumentException('Jumlah unit tambahan harus antara 1 sampai 50.');
            }
            if ($roomPrefix === '' || strlen($roomPrefix) > 80) {
                throw new InvalidArgumentException('Nama ruang wajib diisi.');
            }

            $pkgStmt = $pdo->prepare('SELECT kode_paket, kategori FROM paket_sewa WHERE id_paket = :id AND id_cabang = :branch');
            $pkgStmt->execute(['id' => $packageId, 'branch' => $branchId]);
            $pkg = $pkgStmt->fetch();
            if (!$pkg) {
                throw new InvalidArgumentException('Paket tidak ditemukan.');
            }
            if ($pkg['kategori'] === 'combo') {
                throw new InvalidArgumentException('Paket combo tidak memiliki unit fisik sendiri. Tambahkan stok pada paket komponennya.');
            }

            $pdo->beginTransaction();
            $count = $pdo->prepare('SELECT COUNT(*) FROM unit_ps WHERE id_paket = :id');
            $count->execute(['id' => $packageId]);
            $firstNumber = (int)$count->fetchColumn() + 1;

            $addUnit = $pdo->prepare(
                "INSERT INTO unit_ps (id_cabang, id_paket, kode_barcode, nama_unit_ruang, status_unit)
                 VALUES (:branch, :package, :barcode, :room, 'tersedia')"
            );
            for ($i = 0; $i < $stockToAdd; $i++) {
                $suffix = strtoupper(bin2hex(random_bytes(3)));
                $addUnit->execute([
                    'branch'  => $branchId,
                    'package' => $packageId,
                    'barcode' => $pkg['kode_paket'] . '-' . $suffix,
                    'room'    => $roomPrefix . ' #' . ($firstNumber + $i),
                ]);
            }
            $pdo->commit();
            admin_flash($stockToAdd . ' unit baru berhasil ditambahkan.');
        } elseif ($action === 'unit_status') {
            $unitId = filter_var($_POST['id_unit'] ?? 0, FILTER_VALIDATE_INT);
            $status = (string)($_POST['status_unit'] ?? '');
            $note   = trim((string)($_POST['catatan_kondisi'] ?? ''));

            if (!$unitId || !in_array($status, ['tersedia', 'maintenance', 'rusak'], true)) {
                throw new InvalidArgumentException('Status unit tidak valid.');
            }
            if ($status !== 'tersedia' && admin_unit_has_open_rental($pdo, $unitId, 0)) {
                throw new InvalidArgumentException('Unit masih terikat pada pesanan aktif atau terjadwal.');
            }

            $save = $pdo->prepare(
                "UPDATE unit_ps
         SET status_unit = :status, catatan_kondisi = :note
         WHERE id_unit = :id AND id_cabang = :branch AND status_unit <> 'disewa'"
            );
            $save->execute([
                'status' => $status,
                'note'   => $status === 'tersedia' ? null : ($note !== '' ? $note : 'Ditandai oleh admin'),
                'id'     => $unitId,
                'branch' => $branchId,
            ]);
            if ($save->rowCount() !== 1) {
                throw new InvalidArgumentException('Unit tidak ditemukan atau sedang disewa pelanggan.');
            }
            admin_flash('Status fisik unit berhasil diperbarui.');
        } elseif ($action === 'package_status') {
            $packageId = filter_var($_POST['id_paket'] ?? 0, FILTER_VALIDATE_INT);
            $override  = (string)($_POST['override_status'] ?? '');
            if (!$packageId || !in_array($override, ['auto', 'Maintenance'], true)) {
                throw new InvalidArgumentException('Status paket tidak valid.');
            }
            $save = $pdo->prepare('UPDATE paket_sewa SET override_status = :status WHERE id_paket = :id AND id_cabang = :branch');
            $save->execute(['status' => $override, 'id' => $packageId, 'branch' => $branchId]);
            admin_flash('Status ketersediaan paket diperbarui.');
        } elseif ($action === 'delete_package') {
            $packageId = filter_var($_POST['id_paket'] ?? 0, FILTER_VALIDATE_INT);
            if (!$packageId) {
                throw new InvalidArgumentException('ID paket tidak valid.');
            }

            $activeRent = $pdo->prepare(
                "SELECT 1 FROM penyewaan
                 WHERE id_paket = :id AND id_cabang = :branch
                   AND status_sewa NOT IN ('selesai', 'ditolak', 'dibatalkan')
                 LIMIT 1"
            );
            $activeRent->execute(['id' => $packageId, 'branch' => $branchId]);
            if ($activeRent->fetchColumn()) {
                throw new InvalidArgumentException('Paket tidak dapat dihapus karena masih memiliki transaksi penyewaan yang sedang berjalan.');
            }

            $rentedUnit = $pdo->prepare(
                "SELECT 1 FROM unit_ps WHERE id_paket = :id AND id_cabang = :branch AND status_unit = 'disewa' LIMIT 1"
            );
            $rentedUnit->execute(['id' => $packageId, 'branch' => $branchId]);
            if ($rentedUnit->fetchColumn()) {
                throw new InvalidArgumentException('Masih ada unit fisik pada paket ini yang berstatus disewa.');
            }

            $hasHistory = $pdo->prepare('SELECT 1 FROM penyewaan WHERE id_paket = :id LIMIT 1');
            $hasHistory->execute(['id' => $packageId]);

            $usedInCombo = $pdo->prepare('SELECT 1 FROM paket_komponen WHERE id_paket_child = :id LIMIT 1');
            $usedInCombo->execute(['id' => $packageId]);

            if ($hasHistory->fetchColumn() || $usedInCombo->fetchColumn()) {
                $pdo->prepare('UPDATE paket_sewa SET is_active = FALSE WHERE id_paket = :id AND id_cabang = :branch')
                    ->execute(['id' => $packageId, 'branch' => $branchId]);
                admin_flash('Paket dinonaktifkan dari katalog (riwayat transaksi tetap tersimpan).');
            } else {
                $pdo->beginTransaction();
                $pdo->prepare('DELETE FROM unit_ps WHERE id_paket = :id AND id_cabang = :branch')
                    ->execute(['id' => $packageId, 'branch' => $branchId]);
                $pdo->prepare('DELETE FROM paket_sewa WHERE id_paket = :id AND id_cabang = :branch')
                    ->execute(['id' => $packageId, 'branch' => $branchId]);
                $pdo->commit();
                admin_flash('Paket dan unit terkait berhasil dihapus permanen.');
            }
        } else {
            throw new InvalidArgumentException('Aksi tidak dikenali.');
        }
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        admin_flash($exception->getMessage());
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Perubahan katalog unit-ps gagal: ' . $exception->getMessage());
        admin_flash('Gagal menyimpan perubahan: ' . $exception->getMessage());
    }

    header('Location: ' . $returnUrl);
    exit;
}

$packages         = [];
$unitsByPackage   = [];
$componentOptions = [];
$stats            = ['total' => 0, 'tersedia' => 0, 'disewa' => 0, 'perbaikan' => 0, 'total_paket' => 0];

if ($branchId) {
    $summary = $pdo->prepare(
        "SELECT
         COUNT(*) AS total,
         COUNT(*) FILTER (WHERE status_unit = 'tersedia') AS tersedia,
         COUNT(*) FILTER (WHERE status_unit = 'disewa') AS disewa,
         COUNT(*) FILTER (WHERE status_unit IN ('maintenance', 'rusak')) AS perbaikan
         FROM unit_ps WHERE id_cabang = :branch"
    );
    $summary->execute(['branch' => $branchId]);
    $stats = $summary->fetch();

    $pkgCount = $pdo->prepare('SELECT COUNT(*) FROM paket_sewa WHERE id_cabang = :branch AND is_active = TRUE');
    $pkgCount->execute(['branch' => $branchId]);
    $stats['total_paket'] = (int)$pkgCount->fetchColumn();

    $list = $pdo->prepare(
        "SELECT p.*,
                COALESCE(v.stok_tersedia, 0) AS stok_tersedia_realtime,
                COUNT(u.id_unit) AS total_unit,
                COUNT(u.id_unit) FILTER (WHERE u.status_unit = 'tersedia') AS unit_tersedia,
                COUNT(u.id_unit) FILTER (WHERE u.status_unit = 'disewa') AS unit_disewa,
                COUNT(u.id_unit) FILTER (WHERE u.status_unit IN ('maintenance', 'rusak')) AS unit_perbaikan,
                comp.komponen_teks,
                COALESCE(comp.komponen_json, '[]') AS komponen_json,
                COALESCE(dt.tarif_dt_1j, 0) AS tarif_dt_1j,
                COALESCE(dt.tarif_dt_3j, 0) AS tarif_dt_3j
         FROM paket_sewa p
         LEFT JOIN v_stok_paket v ON v.id_paket = p.id_paket
         LEFT JOIN unit_ps u ON u.id_paket = p.id_paket
         LEFT JOIN LATERAL (
             SELECT string_agg(pk.jumlah || 'x ' || cp.nama_paket, ' + ' ORDER BY cp.nama_paket) AS komponen_teks,
                    json_agg(json_build_object('id', pk.id_paket_child, 'nama', cp.nama_paket, 'jumlah', pk.jumlah))::text AS komponen_json
             FROM paket_komponen pk
             JOIN paket_sewa cp ON cp.id_paket = pk.id_paket_child
             WHERE pk.id_paket_parent = p.id_paket
         ) comp ON TRUE
         LEFT JOIN LATERAL (
             SELECT MAX(harga) FILTER (WHERE durasi_jam = 1) AS tarif_dt_1j,
                    MAX(harga) FILTER (WHERE durasi_jam = 3) AS tarif_dt_3j
             FROM tarif_ditempat td
             WHERE td.id_paket = p.id_paket
         ) dt ON TRUE
         WHERE p.id_cabang = :branch AND p.is_active = TRUE
         GROUP BY p.id_paket, v.stok_tersedia, comp.komponen_teks, comp.komponen_json, dt.tarif_dt_1j, dt.tarif_dt_3j
         ORDER BY p.kategori, p.nama_paket"
    );
    $list->execute(['branch' => $branchId]);
    $packages = $list->fetchAll();

    $unitList = $pdo->prepare(
        'SELECT id_unit, id_paket, kode_barcode, nama_unit_ruang, status_unit, catatan_kondisi
         FROM unit_ps
         WHERE id_cabang = :branch
         ORDER BY nama_unit_ruang, kode_barcode'
    );
    $unitList->execute(['branch' => $branchId]);
    foreach ($unitList->fetchAll() as $u) {
        $unitsByPackage[(int)$u['id_paket']][] = $u;
    }

    $compStmt = $pdo->prepare(
        "SELECT id_paket, kode_paket, nama_paket, kategori
         FROM paket_sewa
         WHERE id_cabang = :branch AND is_active = TRUE AND kategori <> 'combo'
         ORDER BY kategori, nama_paket"
    );
    $compStmt->execute(['branch' => $branchId]);
    $componentOptions = $compStmt->fetchAll();
}

admin_page_header('Katalog Konsol & Paket', 'units', $branch, $branches, $branchId);
?>

<style>
    .stat-selaras {
        text-align: left;
        border-left-width: 4px !important;
        border-left-style: solid !important;
    }
    .stat-selaras.st-kuning {
        border-left-color: #d97706 !important;
        background: linear-gradient(180deg, rgba(245, 158, 11, 0.08) 0%, #ffffff 52%) !important;
    }
    .stat-selaras.st-hijau {
        border-left-color: #16a34a !important;
        background: linear-gradient(180deg, rgba(22, 163, 74, 0.08) 0%, #ffffff 52%) !important;
    }
    .stat-selaras.st-biru {
        border-left-color: #0d6efd !important;
        background: linear-gradient(180deg, rgba(13, 110, 253, 0.08) 0%, #ffffff 52%) !important;
    }
    .stat-selaras.st-merah {
        border-left-color: #dc2626 !important;
        background: linear-gradient(180deg, rgba(220, 38, 38, 0.08) 0%, #ffffff 52%) !important;
    }
    .pkg-card-selaras {
        transition: border-color .15s ease, box-shadow .15s ease;
    }
    #listUnitMobile {
        overflow-x: hidden;
    }
    #listUnitMobile .pkg-card {
        max-width: 100%;
        overflow: hidden;
    }
    #modalUnitForm .modal-body {
        max-height: 75vh;
        overflow-y: auto;
        overflow-x: hidden;
        -webkit-overflow-scrolling: touch;
    }
    @media (min-width: 768px) {
        .w-md-auto {
            width: auto !important;
        }

        .rounded-md-pill {
            border-radius: 50rem !important;
        }
    }

    @media (max-width: 767.98px) {
        .unit-filter-scroll {
            flex-wrap: wrap !important;
            overflow-x: visible;
            padding-bottom: 4px;
        }

        .unit-filter-scroll .chip,
        .unit-filter-scroll .nav-item {
            flex: 0 0 auto;
        }
    }
</style>

<?php if ($branchError): ?>
    <div class="alert alert-warning rounded-4"><?= admin_escape($branchError) ?></div>
<?php else: ?>

    <div class="row g-3 mb-4">
        <div class="col-6 col-lg-3">
            <div class="stat stat-selaras st-kuning">
                <div>
                    <small>TOTAL UNIT & PAKET</small>
                    <h3 id="statTotalUnit"><?= (int)$stats['total'] ?> <span class="fs-6 fw-normal text-muted">/ <?= (int)$stats['total_paket'] ?> Paket</span></h3>
                </div>
                <span class="ico"><i class="bi bi-boxes"></i></span>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="stat stat-selaras st-hijau">
                <div>
                    <small>STOK TERSEDIA</small>
                    <h3 id="statTersedia"><?= (int)$stats['tersedia'] ?></h3>
                </div>
                <span class="ico"><i class="bi bi-check-circle-fill"></i></span>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="stat stat-selaras st-biru">
                <div>
                    <small>SEDANG DISEWA</small>
                    <h3 id="statDisewa"><?= (int)$stats['disewa'] ?></h3>
                </div>
                <span class="ico"><i class="bi bi-controller"></i></span>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="stat stat-selaras st-merah">
                <div>
                    <small>MAINTENANCE / RUSAK</small>
                    <h3 id="statPerbaikan"><?= (int)$stats['perbaikan'] ?></h3>
                </div>
                <span class="ico"><i class="bi bi-tools"></i></span>
            </div>
        </div>
    </div>

    <div class="card border-0 shadow-sm rounded-4">
        <div class="card-body p-3 p-md-4">
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-3">
                <div>
                    <h5 class="fw-bold text-dark m-0">Daftar Unit Konsol & Combo Paket</h5>
                    <small class="text-muted">Kelola tipe konsol, kelengkapan, stok unit, serta tarif sewa</small>
                </div>
                <button type="button" class="btn btn-primary rounded-3 rounded-md-pill px-3 py-2 shadow-sm fw-bold w-100 w-md-auto" id="btnTambahUnit" data-bs-toggle="modal" data-bs-target="#modalUnitForm">
                    <i class="bi bi-plus-lg me-1"></i> Tambah Unit / Paket Baru
                </button>
            </div>

            <div class="d-flex flex-wrap gap-2 mb-3 unit-filter-scroll" id="filterKategori">
                <button type="button" class="chip btn-filter active" data-kat="all">Semua Unit</button>
                <button type="button" class="chip btn-filter" data-kat="ps4">PlayStation 4</button>
                <button type="button" class="chip btn-filter" data-kat="ps3">PlayStation 3</button>
                <button type="button" class="chip btn-filter" data-kat="playbox">PlayBox</button>
                <button type="button" class="chip btn-filter" data-kat="combo">Paket Playbox + TV LED</button>
                <button type="button" class="chip btn-filter" data-kat="ps5">PlayStation 5</button>
                <button type="button" class="chip btn-filter" data-kat="tv">TV LED Only</button>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                <ul class="nav nav-pills gap-1 flex-wrap unit-filter-scroll w-100 w-md-auto" id="tabStatusUnit">
                    <li class="nav-item"><button type="button" class="nav-link active py-1 px-3 small" data-st="all">Semua</button></li>
                    <li class="nav-item"><button type="button" class="nav-link py-1 px-3 small" data-st="tersedia">Tersedia</button></li>
                    <li class="nav-item"><button type="button" class="nav-link py-1 px-3 small" data-st="habis">Habis / Disewa</button></li>
                    <li class="nav-item"><button type="button" class="nav-link py-1 px-3 small" data-st="maintenance">Maintenance</button></li>
                </ul>

                <div class="input-group input-group-sm w-100 w-md-auto flex-grow-1 cari-unit">
                    <span class="input-group-text bg-white border-end-0"><i class="bi bi-search"></i></span>
                    <input type="search" class="form-control border-start-0" id="cariUnit" placeholder="Cari unit, kode, kelengkapan...">
                </div>

                <div class="form-check form-switch ms-auto mb-0" title="Weekend = tarif Jumat-Minggu, selain itu tarif Weekday (Senin-Kamis)">
                    <input class="form-check-input" type="checkbox" id="checkWeekend">
                    <label class="form-check-label small fw-bold text-muted" for="checkWeekend">Weekend Aja</label>
                </div>
            </div>

            <?php
            $preparedPackages = [];
            foreach ($packages as $pkg) {
                $isCombo   = $pkg['kategori'] === 'combo';
                $stokReady = (int)$pkg['stok_tersedia_realtime'];
                $totalUnit = (int)$pkg['total_unit'];
                $isMaint   = $pkg['override_status'] === 'Maintenance';

                $rowStatus = $isMaint ? 'maintenance' : ($stokReady > 0 ? 'tersedia' : 'habis');
                $statusBadgeClass = $isMaint
                    ? 'bg-danger-subtle text-danger-emphasis'
                    : ($stokReady > 0 ? 'bg-success-subtle text-success-emphasis' : 'bg-primary-subtle text-primary-emphasis');
                $statusText = $isMaint
                    ? 'Maintenance'
                    : ($stokReady > 0 ? 'Tersedia' : 'Habis / Disewa');

                $dataAttrs = [
                    'data-id'            => (int)$pkg['id_paket'],
                    'data-kode'          => $pkg['kode_paket'],
                    'data-nama'          => $pkg['nama_paket'],
                    'data-kat'           => $pkg['kategori'],
                    'data-badge'         => $pkg['label_badge'],
                    'data-tag'           => $pkg['tag_highlight'] ?? '',
                    'data-deskripsi'     => $pkg['deskripsi'] ?? '',
                    'data-wk12'          => (float)$pkg['harga_wk_12h'],
                    'data-wk24'          => (float)$pkg['harga_wk_24h'],
                    'data-wn12'          => (float)$pkg['harga_wn_12h'],
                    'data-wn24'          => (float)$pkg['harga_wn_24h'],
                    'data-dt1'           => (float)$pkg['tarif_dt_1j'],
                    'data-dt3'           => (float)$pkg['tarif_dt_3j'],
                    'data-override'      => $pkg['override_status'],
                    'data-status-filter' => $rowStatus,
                    'data-komponen'      => $pkg['komponen_json'],
                    'data-search'        => strtolower($pkg['kode_paket'] . ' ' . $pkg['nama_paket'] . ' ' . ($pkg['deskripsi'] ?? '') . ' ' . ($pkg['tag_highlight'] ?? '') . ' ' . ($pkg['komponen_teks'] ?? '')),
                ];

                $attrString = '';
                foreach ($dataAttrs as $k => $v) {
                    $attrString .= ' ' . $k . '="' . admin_escape((string)$v) . '"';
                }

                $preparedPackages[] = [
                    'raw'              => $pkg,
                    'isCombo'          => $isCombo,
                    'stokReady'        => $stokReady,
                    'totalUnit'        => $totalUnit,
                    'statusBadgeClass' => $statusBadgeClass,
                    'statusText'       => $statusText,
                    'attrString'       => $attrString,
                ];
            }
            ?>

            <div class="d-md-none d-flex flex-column gap-3" id="listUnitMobile">
                <?php if (!$preparedPackages): ?>
                    <div class="text-center text-muted py-4 border rounded-4 bg-light">
                        Belum ada paket atau unit pada cabang ini. Klik <strong>Tambah Unit / Paket Baru</strong> untuk memulai.
                    </div>
                <?php else: ?>
                    <?php foreach ($preparedPackages as $item):
                        $pkg = $item['raw'];
                    ?>
                        <article class="pkg-card pkg-card-selaras border rounded-4 p-3 bg-white shadow-sm" <?= $item['attrString'] ?>>
                            <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                                <div class="d-flex align-items-center gap-2 min-w-0">
                                    <span class="badge bg-primary-subtle text-primary-emphasis text-truncate"><?= admin_escape($pkg['label_badge']) ?></span>
                                    <small class="text-muted fw-semibold text-truncate"><?= admin_escape($pkg['kode_paket']) ?></small>
                                </div>
                                <span class="badge <?= $item['statusBadgeClass'] ?> rounded-pill px-3 py-1 flex-shrink-0 text-nowrap"><?= $item['statusText'] ?></span>
                            </div>

                            <div class="mb-2">
                                <div class="fw-bold text-dark fs-6 lh-sm"><?= admin_escape($pkg['nama_paket']) ?></div>
                                <small class="text-muted d-block mt-1"><?= admin_escape($pkg['deskripsi'] ?? '-') ?></small>
                                <?php if (!empty($pkg['tag_highlight'])): ?>
                                    <span class="badge bg-light text-secondary border mt-1"><?= admin_escape($pkg['tag_highlight']) ?></span>
                                <?php endif; ?>
                                <?php if ($item['isCombo']): ?>
                                    <?php if ($pkg['komponen_teks']): ?>
                                        <small class="text-primary d-block mt-1"><i class="bi bi-diagram-3 me-1"></i>Komponen: <?= admin_escape($pkg['komponen_teks']) ?></small>
                                    <?php endif; ?>
                                    <?php if ((float)$pkg['tarif_dt_1j'] > 0): ?>
                                        <small class="text-success d-block mt-1">
                                            <i class="bi bi-shop me-1"></i>Di Tempat: <strong><?= admin_money($pkg['tarif_dt_1j']) ?>/jam</strong>
                                            <?= (float)$pkg['tarif_dt_3j'] > 0 ? ' · Paket 3j: <strong>' . admin_money($pkg['tarif_dt_3j']) . '</strong>' : '' ?>
                                        </small>
                                    <?php else: ?>
                                        <small class="text-muted d-block mt-1"><i class="bi bi-shop me-1"></i>Di Tempat: Belum diatur</small>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>

                            <div class="row g-2 pt-2 mt-2 border-top align-items-start">
                                <div class="col-6">
                                    <small class="text-muted d-block">
                                        Tarif <span class="badge bg-primary-subtle text-primary label-tarif-mode">Weekday</span>
                                    </small>
                                    <div class="small text-dark mt-1">
                                        12 Jam: <strong class="col-tarif-12"
                                            data-wk="<?= admin_escape(admin_money($pkg['harga_wk_12h'])) ?>"
                                            data-wn="<?= admin_escape(admin_money($pkg['harga_wn_12h'])) ?>"><?= admin_money($pkg['harga_wk_12h']) ?></strong>
                                    </div>
                                    <div class="small text-primary fw-bold">
                                        24 Jam: <span class="col-tarif-24"
                                            data-wk="<?= admin_escape(admin_money($pkg['harga_wk_24h'])) ?>"
                                            data-wn="<?= admin_escape(admin_money($pkg['harga_wn_24h'])) ?>"><?= admin_money($pkg['harga_wk_24h']) ?></span>
                                    </div>
                                </div>
                                <div class="col-6 text-end">
                                    <small class="text-muted d-block">Stok</small>
                                    <div class="fw-bold text-dark mt-1">
                                        <?php if ($item['isCombo']): ?>
                                            Set: <?= $item['stokReady'] ?> tersedia
                                        <?php else: ?>
                                            <?= $item['stokReady'] ?> / <?= $item['totalUnit'] ?> unit
                                        <?php endif; ?>
                                    </div>
                                    <?php if (!$item['isCombo'] && (int)$pkg['unit_perbaikan'] > 0): ?>
                                        <small class="text-danger d-block">(<?= (int)$pkg['unit_perbaikan'] ?> perbaikan)</small>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div class="d-flex flex-wrap gap-2 mt-3">
                                <?php if (!$item['isCombo']): ?>
                                    <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill flex-fill fw-semibold btn-kelola-unit"
                                        title="Kelola Unit & Barcode"
                                        data-bs-toggle="modal" data-bs-target="#modalKelolaUnit">
                                        <i class="bi bi-hdd-stack me-1"></i>Unit (<?= $item['totalUnit'] ?>)
                                    </button>
                                <?php endif; ?>
                                <button type="button" class="btn btn-sm btn-outline-primary rounded-pill flex-fill fw-semibold btn-edit-paket"
                                    title="Edit Paket"
                                    data-bs-toggle="modal" data-bs-target="#modalUnitForm">
                                    <i class="bi bi-pencil-square me-1"></i>Edit
                                </button>
                                <button type="button" class="btn btn-sm btn-outline-danger rounded-pill flex-fill fw-semibold btn-hapus-paket"
                                    title="Hapus Paket"
                                    data-bs-toggle="modal" data-bs-target="#modalHapusUnit">
                                    <i class="bi bi-trash me-1"></i>Hapus
                                </button>
                            </div>
                        </article>
                    <?php endforeach; ?>
                    <div id="emptyFilterCard" class="text-center text-muted py-4 border rounded-4 bg-light d-none">
                        Tidak ada unit atau paket yang cocok dengan filter pencarian.
                    </div>
                <?php endif; ?>
            </div>

            <div class="table-responsive d-none d-md-block">
                <table class="table table-hover align-middle mb-0" id="tabelUnit">
                    <thead class="table-light text-muted">
                        <tr>
                            <th>Unit & Model</th>
                            <th>Kelengkapan</th>
                            <th class="text-end">Tarif 12 Jam <span class="badge bg-primary-subtle text-primary label-tarif-mode">Weekday</span></th>
                            <th class="text-end">Tarif 24 Jam <span class="badge bg-primary-subtle text-primary label-tarif-mode">Weekday</span></th>
                            <th class="text-center">Status / Stok</th>
                            <th class="text-end">Aksi</th>
                        </tr>
                    </thead>
                    <tbody id="tbodyUnit">
                        <?php if (!$preparedPackages): ?>
                            <tr class="empty-server-row">
                                <td colspan="6" class="text-center text-muted py-4">Belum ada paket atau unit pada cabang ini. Klik <strong>Tambah Unit / Paket Baru</strong> untuk memulai.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($preparedPackages as $item):
                                $pkg = $item['raw'];
                            ?>
                                <tr class="pkg-row" <?= $item['attrString'] ?>>
                                    <td>
                                        <div class="d-flex align-items-center gap-2 mb-1">
                                            <span class="badge bg-primary-subtle text-primary-emphasis"><?= admin_escape($pkg['label_badge']) ?></span>
                                            <small class="text-muted fw-semibold"><?= admin_escape($pkg['kode_paket']) ?></small>
                                        </div>
                                        <div class="fw-bold text-dark"><?= admin_escape($pkg['nama_paket']) ?></div>
                                        <?php if ($item['isCombo']): ?>
                                            <?php if ($pkg['komponen_teks']): ?>
                                                <small class="text-primary d-block mt-1"><i class="bi bi-diagram-3 me-1"></i>Komponen: <?= admin_escape($pkg['komponen_teks']) ?></small>
                                            <?php endif; ?>
                                            <?php if ((float)$pkg['tarif_dt_1j'] > 0): ?>
                                                <small class="text-success d-block mt-1">
                                                    <i class="bi bi-shop me-1"></i>Di Tempat: <strong><?= admin_money($pkg['tarif_dt_1j']) ?>/jam</strong>
                                                    <?= (float)$pkg['tarif_dt_3j'] > 0 ? ' · Paket 3j: <strong>' . admin_money($pkg['tarif_dt_3j']) . '</strong>' : '' ?>
                                                </small>
                                            <?php else: ?>
                                                <small class="text-muted d-block mt-1"><i class="bi bi-shop me-1"></i>Di Tempat: Belum diatur</small>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-wrap" style="max-width: 280px;">
                                        <div class="small text-dark"><?= admin_escape($pkg['deskripsi'] ?? '-') ?></div>
                                        <?php if (!empty($pkg['tag_highlight'])): ?>
                                            <span class="badge bg-light text-secondary border mt-1"><?= admin_escape($pkg['tag_highlight']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end text-nowrap fw-semibold col-tarif-12"
                                        data-wk="<?= admin_escape(admin_money($pkg['harga_wk_12h'])) ?>"
                                        data-wn="<?= admin_escape(admin_money($pkg['harga_wn_12h'])) ?>">
                                        <?= admin_money($pkg['harga_wk_12h']) ?>
                                    </td>
                                    <td class="text-end text-nowrap fw-bold text-primary col-tarif-24"
                                        data-wk="<?= admin_escape(admin_money($pkg['harga_wk_24h'])) ?>"
                                        data-wn="<?= admin_escape(admin_money($pkg['harga_wn_24h'])) ?>">
                                        <?= admin_money($pkg['harga_wk_24h']) ?>
                                    </td>
                                    <td class="text-center text-nowrap">
                                        <span class="badge <?= $item['statusBadgeClass'] ?> rounded-pill px-3 py-1 d-inline-block mb-1"><?= $item['statusText'] ?></span>
                                        <div class="small text-muted">
                                            <?php if ($item['isCombo']): ?>
                                                Stok Set: <strong><?= $item['stokReady'] ?></strong> tersedia
                                            <?php else: ?>
                                                Stok: <strong><?= $item['stokReady'] ?></strong> / <?= $item['totalUnit'] ?> unit
                                                <?php if ((int)$pkg['unit_perbaikan'] > 0): ?>
                                                    <span class="text-danger d-block">(<?= (int)$pkg['unit_perbaikan'] ?> perbaikan)</span>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <div class="d-inline-flex gap-1">
                                            <?php if (!$item['isCombo']): ?>
                                                <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill btn-kelola-unit"
                                                    title="Kelola Unit & Barcode"
                                                    data-bs-toggle="modal" data-bs-target="#modalKelolaUnit">
                                                    <i class="bi bi-hdd-stack me-1"></i>Unit (<?= $item['totalUnit'] ?>)
                                                </button>
                                            <?php endif; ?>
                                            <button type="button" class="btn btn-sm btn-outline-primary rounded-pill btn-edit-paket"
                                                title="Edit Paket"
                                                data-bs-toggle="modal" data-bs-target="#modalUnitForm">
                                                <i class="bi bi-pencil-square"></i>
                                            </button>
                                            <button type="button" class="btn btn-sm btn-outline-danger rounded-pill btn-hapus-paket"
                                                title="Hapus Paket"
                                                data-bs-toggle="modal" data-bs-target="#modalHapusUnit">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <tr id="emptyFilterRow" class="d-none">
                                <td colspan="6" class="text-center text-muted py-4">Tidak ada unit atau paket yang cocok dengan filter pencarian.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3 pt-2">
                <small class="text-muted" id="infoHal"></small>
                <ul class="pagination pagination-sm mb-0" id="paging"></ul>
            </div>
        </div>
    </div>

    <div class="modal fade" id="modalUnitForm" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
            <div class="modal-content rounded-4 border-0">
                <div class="modal-header border-bottom-0 pb-0">
                    <h5 class="modal-title fw-bold" id="modalUnitTitle">
                        <i class="bi bi-box-seam text-primary me-2"></i>Tambah Unit / Paket Baru
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <form method="post" action="<?= admin_escape($returnUrl) ?>" id="formUnit">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="save_package">
                    <input type="hidden" name="id_paket" id="unitIdInput" value="0">

                    <div class="modal-body">
                        <div class="row g-3">
                            <div class="col-md-4">
                                <label class="form-label fw-bold small text-muted" for="uKode">Kode Paket / Unit</label>
                                <input type="text" class="form-control" id="uKode" name="kode_paket" maxlength="50" placeholder="Contoh: PKT-PS4" required>
                            </div>
                            <div class="col-md-8">
                                <label class="form-label fw-bold small text-muted" for="uNama">Nama Unit / Paket</label>
                                <input type="text" class="form-control" id="uNama" name="nama_paket" maxlength="100" placeholder="Contoh: PlayStation 4 Slim / Pro" required>
                            </div>

                            <div class="col-md-4">
                                <label class="form-label fw-bold small text-muted" for="uKategori">Kategori Paket</label>
                                <select class="form-select" id="uKategori" name="kategori" required>
                                    <option value="ps4">PlayStation 4</option>
                                    <option value="ps3">PlayStation 3</option>
                                    <option value="ps5">PlayStation 5</option>
                                    <option value="playbox">PlayBox</option>
                                    <option value="combo">Paket Playbox + TV LED (Combo)</option>
                                    <option value="tv">TV LED Only</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-bold small text-muted" for="uBadge">Label Badge Katalog</label>
                                <input type="text" class="form-control" id="uBadge" name="label_badge" maxlength="50" list="badgeSuggestions" value="KONSOL ONLY" required>
                                <datalist id="badgeSuggestions">
                                    <option value="KONSOL ONLY">
                                    <option value="BEST VALUE">
                                    <option value="PAKET LENGKAP">
                                    <option value="TV LED ONLY">
                                </datalist>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-bold small text-muted" for="uTag">Tag Highlight (Opsional)</label>
                                <input type="text" class="form-control" id="uTag" name="tag_highlight" maxlength="100" placeholder="Contoh: 4 Stik Included">
                            </div>

                            <div class="col-md-12">
                                <label class="form-label fw-bold small text-muted" for="uDeskripsi">Kelengkapan / Deskripsi</label>
                                <input type="text" class="form-control" id="uDeskripsi" name="deskripsi" placeholder="Contoh: Include 4 Stik, Full Game, Kabel HDMI & Power" required>
                            </div>

                            <div class="col-md-6">
                                <div class="p-3 bg-light rounded-3 border">
                                    <span class="badge bg-primary mb-2">Tarif Weekday (Senin - Kamis)</span>
                                    <div class="mb-2">
                                        <label class="form-label small text-muted mb-1" for="uWk12">Sewa 12 Jam (Rp)</label>
                                        <input type="number" class="form-control" id="uWk12" name="harga_wk_12h" min="0" step="1000" placeholder="40000" required>
                                    </div>
                                    <div>
                                        <label class="form-label small text-muted mb-1" for="uWk24">Sewa 24 Jam (Rp)</label>
                                        <input type="number" class="form-control" id="uWk24" name="harga_wk_24h" min="0" step="1000" placeholder="70000" required>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-6">
                                <div class="p-3 bg-light rounded-3 border">
                                    <span class="badge bg-warning text-dark mb-2">Tarif Weekend (Jumat - Minggu)</span>
                                    <div class="mb-2">
                                        <label class="form-label small text-muted mb-1" for="uWn12">Sewa 12 Jam (Rp)</label>
                                        <input type="number" class="form-control" id="uWn12" name="harga_wn_12h" min="0" step="1000" placeholder="50000" required>
                                    </div>
                                    <div>
                                        <label class="form-label small text-muted mb-1" for="uWn24">Sewa 24 Jam (Rp)</label>
                                        <input type="number" class="form-control" id="uWn24" name="harga_wn_24h" min="0" step="1000" placeholder="85000" required>
                                    </div>
                                </div>
                            </div>

                            <div class="col-12" id="secNonCombo">
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label class="form-label fw-bold small text-muted" for="uStokTambah" id="lblStokTambah">Jumlah Unit Awal</label>
                                        <input type="number" class="form-control" id="uStokTambah" name="stok_tambah" min="1" max="50" value="1">
                                        <small class="text-muted">Otomatis dibuatkan barcode unik.</small>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label fw-bold small text-muted" for="uRuang">Nama Ruang / Prefix Unit</label>
                                        <input type="text" class="form-control" id="uRuang" name="nama_ruang" maxlength="80" value="Ruang">
                                    </div>
                                </div>
                            </div>

                            <div class="col-12 d-none" id="secCombo">
                                <div class="p-3 bg-primary bg-opacity-10 border border-primary-subtle rounded-3">
                                    <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
                                        <div>
                                            <span class="fw-bold text-primary small d-block"><i class="bi bi-diagram-3 me-1"></i>Komponen Paket Combo</span>
                                            <small class="text-muted">Stok paket combo dihitung otomatis dari ketersediaan unit komponennya.</small>
                                        </div>
                                        <button type="button" class="btn btn-sm btn-primary rounded-pill" id="btnTambahKomponen">
                                            <i class="bi bi-plus-lg me-1"></i>Tambah Komponen
                                        </button>
                                    </div>
                                    <div id="daftarKomponenCombo" class="d-flex flex-column gap-2"></div>

                                    <hr class="my-3 border-primary-subtle">
                                    <div>
                                        <span class="fw-bold text-dark small d-block mb-1">
                                            <i class="bi bi-shop text-primary me-1"></i>Tarif Sewa Di Tempat (Khusus Paket Combo)
                                        </span>
                                        <small class="text-muted d-block mb-2">
                                            Kosongkan jika paket ini hanya untuk Take Away / Delivery (12 & 24 jam).
                                        </small>
                                        <div class="row g-2">
                                            <div class="col-md-6">
                                                <label class="form-label small fw-semibold text-muted mb-1" for="uDt1">Tarif Per Jam / 1 Jam (Rp)</label>
                                                <input type="number" class="form-control form-control-sm" id="uDt1" name="tarif_ditempat[1]" min="1000" step="500" placeholder="Contoh: 7000">
                                                <small class="text-muted">Dasar hitungan per jam (1, 2, 4 jam, dst).</small>
                                            </div>
                                            <div class="col-md-6">
                                                <label class="form-label small fw-semibold text-muted mb-1" for="uDt3">Tarif Paket 3 Jam (Rp) - Opsional</label>
                                                <input type="number" class="form-control form-control-sm" id="uDt3" name="tarif_ditempat[3]" min="1000" step="500" placeholder="Contoh: 18000">
                                                <small class="d-block" id="hintTarifDt3"></small>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="col-12">
                                <div class="alert alert-light border mb-0">
                                    Denda keterlambatan berlaku untuk semua paket: toleransi <?= (int)(DENDA_TOLERANSI_PENGEMBALIAN_MENIT / 60) ?> jam, lalu <?= admin_money(DENDA_TARIF_PER_JAM) ?> per jam atau bagiannya.
                                </div>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label fw-bold small text-muted" for="uStatus">Status Ketersediaan Paket</label>
                                <select class="form-select" id="uStatus" name="override_status">
                                    <option value="auto">Aktif (Sesuai Stok Tersedia)</option>
                                    <option value="Maintenance">Maintenance (Tutup Sementara)</option>
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="modal-footer border-top-0">
                        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-primary px-4 rounded-pill fw-bold" id="btnSimpanUnit">Simpan Paket</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="modal fade" id="modalKelolaUnit" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
            <div class="modal-content rounded-4 border-0">
                <div class="modal-header border-bottom-0 pb-0">
                    <div>
                        <h5 class="modal-title fw-bold">Kelola Unit Fisik: <span id="kuNamaPaket" class="text-primary"></span></h5>
                        <small class="text-muted">Ubah status kondisi unit atau tambahkan unit baru dengan barcode otomatis.</small>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <div class="modal-body">
                    <!-- Form Tambah Unit Cepat -->
                    <form method="post" action="<?= admin_escape($returnUrl) ?>" class="row g-2 align-items-end bg-light p-3 rounded-3 mb-3">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="add_units">
                        <input type="hidden" name="id_paket" id="kuAddPaketId" value="">
                        <div class="col-sm-4">
                            <label class="form-label small fw-bold text-muted mb-1">Tambah Jumlah Unit</label>
                            <input type="number" class="form-control form-control-sm" name="stok_tambah" min="1" max="50" value="1" required>
                        </div>
                        <div class="col-sm-5">
                            <label class="form-label small fw-bold text-muted mb-1">Label Ruang / Unit</label>
                            <input type="text" class="form-control form-control-sm" name="nama_ruang" value="Ruang" maxlength="80" required>
                        </div>
                        <div class="col-sm-3">
                            <button type="submit" class="btn btn-sm btn-primary w-100 rounded-pill fw-semibold">
                                <i class="bi bi-plus-lg me-1"></i>Tambah Unit
                            </button>
                        </div>
                    </form>

                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Barcode</th>
                                    <th>Ruang / Label</th>
                                    <th>Status Saat Ini</th>
                                    <th>Ubah Kondisi</th>
                                </tr>
                            </thead>
                            <tbody id="kuTbody"></tbody>
                        </table>
                    </div>
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3 pt-2 d-none" id="kuFooterPaging">
                        <small class="text-muted" id="kuInfoHal"></small>
                        <ul class="pagination pagination-sm mb-0" id="kuPaging"></ul>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">Tutup</button>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="modalHapusUnit" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-sm">
            <div class="modal-content rounded-4 border-0">
                <form method="post" action="<?= admin_escape($returnUrl) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="delete_package">
                    <input type="hidden" name="id_paket" id="delPaketId" value="">
                    <div class="modal-body text-center p-4">
                        <i class="bi bi-exclamation-triangle-fill text-danger display-4 d-block mb-3"></i>
                        <h5 class="fw-bold mb-2">Hapus Paket Ini?</h5>
                        <p class="text-muted small mb-4">Paket <strong id="delPaketNama"></strong> akan dihapus atau dinonaktifkan jika sudah memiliki riwayat transaksi.</p>
                        <div class="d-flex justify-content-center gap-2">
                            <button type="button" class="btn btn-light rounded-pill px-3" data-bs-dismiss="modal">Batal</button>
                            <button type="submit" class="btn btn-danger rounded-pill px-4">Hapus</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

<?php endif; ?>

<script>
    document.addEventListener('DOMContentLoaded', () => {
        const unitsByPackage = <?= json_encode($unitsByPackage, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const componentOptions = <?= json_encode($componentOptions, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const returnUrl = <?= json_encode($returnUrl) ?>;
        const csrfHtml = <?= json_encode(csrf_field()) ?>;

        function createPageItem(label, targetPage, onSelect, disabled = false, active = false) {
            const li = document.createElement('li');
            li.className = 'page-item' + (disabled ? ' disabled' : '') + (active ? ' active' : '');
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'page-link';
            btn.textContent = label;
            if (!disabled && !active && targetPage !== null) {
                btn.addEventListener('click', () => onSelect(targetPage));
            }
            li.appendChild(btn);
            return li;
        }

        function renderPaginationControls(pagingEl, currentPage, totalPages, onSelect) {
            pagingEl.innerHTML = '';
            if (totalPages <= 1) return;

            pagingEl.appendChild(createPageItem('«', currentPage - 1, onSelect, currentPage === 1));

            const startPage = Math.max(1, currentPage - 2);
            const endPage = Math.min(totalPages, currentPage + 2);

            if (startPage > 1) {
                pagingEl.appendChild(createPageItem('1', 1, onSelect, false, currentPage === 1));
                if (startPage > 2) {
                    pagingEl.appendChild(createPageItem('...', null, onSelect, true));
                }
            }

            for (let p = startPage; p <= endPage; p++) {
                pagingEl.appendChild(createPageItem(String(p), p, onSelect, false, p === currentPage));
            }

            if (endPage < totalPages) {
                if (endPage < totalPages - 1) {
                    pagingEl.appendChild(createPageItem('...', null, onSelect, true));
                }
                pagingEl.appendChild(createPageItem(String(totalPages), totalPages, onSelect, false, currentPage === totalPages));
            }

            pagingEl.appendChild(createPageItem('»', currentPage + 1, onSelect, currentPage === totalPages));
        }

        const allRows = Array.from(document.querySelectorAll('#tbodyUnit tr.pkg-row'));
        const allCards = Array.from(document.querySelectorAll('#listUnitMobile article.pkg-card'));
        const emptyRow = document.getElementById('emptyFilterRow');
        const emptyCard = document.getElementById('emptyFilterCard');
        const infoHal = document.getElementById('infoHal');
        const pagingEl = document.getElementById('paging');
        const searchInput = document.getElementById('cariUnit');
        let activeKat = 'all';
        let activeStatus = 'all';
        let currentPage = 1;
        const perPage = 5;

        function matchesFilter(el, q) {
            const matchKat = activeKat === 'all' || el.dataset.kat === activeKat;
            const matchSt = activeStatus === 'all' || el.dataset.statusFilter === activeStatus;
            const matchQ = !q || (el.dataset.search || '').includes(q);
            return matchKat && matchSt && matchQ;
        }

        function renderTable() {
            const q = (searchInput?.value || '').trim().toLowerCase();
            const filteredRows = allRows.filter(el => matchesFilter(el, q));
            const filteredCards = allCards.filter(el => matchesFilter(el, q));

            const totalItems = Math.max(filteredRows.length, filteredCards.length);
            const totalPages = Math.max(1, Math.ceil(totalItems / perPage));
            if (currentPage > totalPages) currentPage = totalPages;

            const startIdx = (currentPage - 1) * perPage;
            const endIdx = startIdx + perPage;

            allRows.forEach(tr => tr.classList.add('d-none'));
            filteredRows.slice(startIdx, endIdx).forEach(tr => tr.classList.remove('d-none'));

            allCards.forEach(card => card.classList.add('d-none'));
            filteredCards.slice(startIdx, endIdx).forEach(card => card.classList.remove('d-none'));

            if (emptyRow) {
                emptyRow.classList.toggle('d-none', totalItems > 0);
            }
            if (emptyCard) {
                emptyCard.classList.toggle('d-none', totalItems > 0);
            }
            if (infoHal) {
                infoHal.textContent = totalItems === 0 ?
                    'Menampilkan 0 data' :
                    `Menampilkan ${startIdx + 1}–${Math.min(endIdx, totalItems)} dari ${totalItems} paket`;
            }
            if (pagingEl) {
                renderPaginationControls(pagingEl, currentPage, totalPages, (page) => {
                    currentPage = page;
                    renderTable();
                });
            }
        }

        document.querySelectorAll('#filterKategori .btn-filter').forEach(btn => {
            btn.addEventListener('click', () => {
                document.querySelectorAll('#filterKategori .btn-filter').forEach(b => b.classList.remove('active'));
                btn.classList.add('active');
                activeKat = btn.dataset.kat || 'all';
                currentPage = 1;
                renderTable();
            });
        });

        document.querySelectorAll('#tabStatusUnit .nav-link').forEach(btn => {
            btn.addEventListener('click', () => {
                document.querySelectorAll('#tabStatusUnit .nav-link').forEach(b => b.classList.remove('active'));
                btn.classList.add('active');
                activeStatus = btn.dataset.st || 'all';
                currentPage = 1;
                renderTable();
            });
        });

        searchInput?.addEventListener('input', () => {
            currentPage = 1;
            renderTable();
        });

        renderTable();

        const checkWeekend = document.getElementById('checkWeekend');
        checkWeekend?.addEventListener('change', () => {
            const isWn = checkWeekend.checked;
            document.querySelectorAll('.label-tarif-mode').forEach(badge => {
                badge.textContent = isWn ? 'Weekend' : 'Weekday';
                badge.className = 'badge label-tarif-mode ' + (isWn ? 'bg-warning-subtle text-warning-emphasis' : 'bg-primary-subtle text-primary');
            });
            document.querySelectorAll('.col-tarif-12, .col-tarif-24').forEach(el => {
                el.textContent = isWn ? el.dataset.wn : el.dataset.wk;
            });
        });

        const selKategori = document.getElementById('uKategori');
        const secNonCombo = document.getElementById('secNonCombo');
        const secCombo = document.getElementById('secCombo');
        const inpStokTambah = document.getElementById('uStokTambah');
        const daftarKompEl = document.getElementById('daftarKomponenCombo');
        const inpDt1 = document.getElementById('uDt1');
        const inpDt3 = document.getElementById('uDt3');
        const hintDt3 = document.getElementById('hintTarifDt3');

        function updateHintTarifDt() {
            if (!inpDt1 || !inpDt3 || !hintDt3) return;
            const h1 = parseFloat(inpDt1.value || 0);
            const h3 = parseFloat(inpDt3.value || 0);
            hintDt3.className = 'd-block text-muted';
            if (!h1) {
                hintDt3.textContent = 'Isi tarif 1 jam terlebih dahulu.';
                return;
            }
            if (!h3) {
                hintDt3.textContent = 'Jika kosong, 3 jam = Rp ' + (h1 * 3).toLocaleString('id-ID');
                return;
            }
            const normal = h1 * 3;
            if (h3 < normal) {
                hintDt3.className = 'd-block text-success fw-semibold';
                hintDt3.textContent = 'Hemat Rp ' + (normal - h3).toLocaleString('id-ID') + ' dari harga normal';
            } else if (h3 > normal) {
                hintDt3.className = 'd-block text-danger fw-semibold';
                hintDt3.textContent = 'Lebih mahal dari 3x tarif per jam (Rp ' + normal.toLocaleString('id-ID') + ')';
            } else {
                hintDt3.textContent = 'Sama dengan 3x tarif per jam.';
            }
        }
        inpDt1?.addEventListener('input', updateHintTarifDt);
        inpDt3?.addEventListener('input', updateHintTarifDt);

        function addKomponenRow(selectedId = '', qty = 1) {
            const row = document.createElement('div');
            row.className = 'd-flex gap-2 align-items-center';

            const select = document.createElement('select');
            select.name = 'komponen_id[]';
            select.className = 'form-select form-select-sm';
            select.required = true;

            const defaultOpt = document.createElement('option');
            defaultOpt.value = '';
            defaultOpt.textContent = '-- Pilih Paket Komponen --';
            select.appendChild(defaultOpt);

            componentOptions.forEach(opt => {
                const o = document.createElement('option');
                o.value = opt.id_paket;
                o.textContent = `${opt.nama_paket} (${opt.kode_paket})`;
                if (String(opt.id_paket) === String(selectedId)) o.selected = true;
                select.appendChild(o);
            });

            const inputQty = document.createElement('input');
            inputQty.type = 'number';
            inputQty.name = 'komponen_jumlah[]';
            inputQty.className = 'form-control form-control-sm';
            inputQty.style.maxWidth = '90px';
            inputQty.min = '1';
            inputQty.max = '10';
            inputQty.value = qty;
            inputQty.required = true;

            const btnDel = document.createElement('button');
            btnDel.type = 'button';
            btnDel.className = 'btn btn-sm btn-outline-danger';
            btnDel.innerHTML = '<i class="bi bi-x-lg"></i>';
            btnDel.addEventListener('click', () => row.remove());

            row.append(select, inputQty, btnDel);
            daftarKompEl.appendChild(row);
        }

        document.getElementById('btnTambahKomponen')?.addEventListener('click', () => addKomponenRow());

        function toggleCategorySection() {
            const isCombo = selKategori.value === 'combo';
            secCombo.classList.toggle('d-none', !isCombo);
            secNonCombo.classList.toggle('d-none', isCombo);
            inpStokTambah.required = !isCombo && document.getElementById('unitIdInput').value === '0';

            if (isCombo && daftarKompEl.children.length === 0) addKomponenRow();
        }
        selKategori?.addEventListener('change', toggleCategorySection);

        document.getElementById('btnTambahUnit')?.addEventListener('click', () => {
            document.getElementById('modalUnitTitle').innerHTML = '<i class="bi bi-box-seam text-primary me-2"></i>Tambah Unit / Paket Baru';
            document.getElementById('unitIdInput').value = '0';
            document.getElementById('formUnit').reset();
            document.getElementById('lblStokTambah').textContent = 'Jumlah Unit Awal';
            inpStokTambah.min = '1';
            inpStokTambah.value = '1';
            daftarKompEl.innerHTML = '';
            updateHintTarifDt();
            toggleCategorySection();
        });

        document.querySelectorAll('.btn-edit-paket').forEach(btn => {
            btn.addEventListener('click', () => {
                const item = btn.closest('[data-id]');
                document.getElementById('modalUnitTitle').innerHTML = '<i class="bi bi-pencil-square text-primary me-2"></i>Edit Unit / Paket';
                document.getElementById('unitIdInput').value = item.dataset.id;
                document.getElementById('uKode').value = item.dataset.kode;
                document.getElementById('uNama').value = item.dataset.nama;
                selKategori.value = item.dataset.kat;
                document.getElementById('uBadge').value = item.dataset.badge;
                document.getElementById('uTag').value = item.dataset.tag;
                document.getElementById('uDeskripsi').value = item.dataset.deskripsi;
                document.getElementById('uWk12').value = item.dataset.wk12;
                document.getElementById('uWk24').value = item.dataset.wk24;
                document.getElementById('uWn12').value = item.dataset.wn12;
                document.getElementById('uWn24').value = item.dataset.wn24;
                document.getElementById('uStatus').value = item.dataset.override;

                if (inpDt1) inpDt1.value = parseFloat(item.dataset.dt1 || 0) > 0 ? item.dataset.dt1 : '';
                if (inpDt3) inpDt3.value = parseFloat(item.dataset.dt3 || 0) > 0 ? item.dataset.dt3 : '';
                updateHintTarifDt();

                document.getElementById('lblStokTambah').textContent = 'Tambah Unit Baru (Opsional)';
                inpStokTambah.min = '0';
                inpStokTambah.value = '0';

                daftarKompEl.innerHTML = '';
                if (item.dataset.kat === 'combo') {
                    try {
                        const comps = JSON.parse(item.dataset.komponen || '[]');
                        comps.forEach(c => addKomponenRow(c.id, c.jumlah));
                    } catch (e) {}
                }
                toggleCategorySection();
            });
        });

        let kuCurrentUnits = [];
        let kuCurrentPage = 1;
        const KU_PER_PAGE = 5;

        function renderKelolaUnitTable() {
            const tbody = document.getElementById('kuTbody');
            const footerEl = document.getElementById('kuFooterPaging');
            const infoEl = document.getElementById('kuInfoHal');
            const pagingModalEl = document.getElementById('kuPaging');

            tbody.innerHTML = '';
            const totalItems = kuCurrentUnits.length;

            if (totalItems === 0) {
                tbody.innerHTML = '<tr><td colspan="4" class="text-center text-muted py-3">Belum ada unit fisik terdaftar pada paket ini.</td></tr>';
                footerEl?.classList.add('d-none');
                return;
            }

            footerEl?.classList.remove('d-none');
            const totalPages = Math.max(1, Math.ceil(totalItems / KU_PER_PAGE));
            if (kuCurrentPage > totalPages) kuCurrentPage = totalPages;

            const startIdx = (kuCurrentPage - 1) * KU_PER_PAGE;
            const endIdx = startIdx + KU_PER_PAGE;

            kuCurrentUnits.slice(startIdx, endIdx).forEach(u => {
                const row = document.createElement('tr');
                const badgeClass = u.status_unit === 'tersedia' ?
                    'bg-success' :
                    (u.status_unit === 'disewa' ? 'bg-primary' : 'bg-danger');

                const tdBarcode = document.createElement('td');
                tdBarcode.className = 'fw-semibold text-nowrap';
                tdBarcode.textContent = u.kode_barcode;

                const tdRuang = document.createElement('td');
                tdRuang.className = 'text-nowrap';
                tdRuang.textContent = u.nama_unit_ruang;

                const tdStatus = document.createElement('td');
                tdStatus.className = 'text-nowrap';
                const badge = document.createElement('span');
                badge.className = `badge ${badgeClass} rounded-pill`;
                badge.textContent = String(u.status_unit || '').toUpperCase();
                tdStatus.appendChild(badge);

                const tdAction = document.createElement('td');
                if (u.status_unit === 'disewa') {
                    const span = document.createElement('span');
                    span.className = 'text-muted small';
                    span.textContent = 'Sedang disewa pelanggan';
                    tdAction.appendChild(span);
                } else {
                    tdAction.innerHTML = `
            <form method="post" action="${returnUrl}" class="d-flex gap-1 align-items-center flex-nowrap">
                ${csrfHtml}
                <input type="hidden" name="action" value="unit_status">
                <input type="hidden" name="id_unit" value="${Number(u.id_unit)}">
                <select name="status_unit" class="form-select form-select-sm" style="width:auto;">
                    <option value="tersedia" ${u.status_unit === 'tersedia' ? 'selected' : ''}>Tersedia</option>
                    <option value="maintenance" ${u.status_unit === 'maintenance' ? 'selected' : ''}>Maintenance</option>
                    <option value="rusak" ${u.status_unit === 'rusak' ? 'selected' : ''}>Rusak</option>
                </select>
                <button type="submit" class="btn btn-sm btn-outline-primary">Simpan</button>
            </form>
        `;
                }

                row.append(tdBarcode, tdRuang, tdStatus, tdAction);
                tbody.appendChild(row);
            });

            if (infoEl) {
                infoEl.textContent = `Menampilkan ${startIdx + 1}–${Math.min(endIdx, totalItems)} dari ${totalItems} unit`;
            }
            if (pagingModalEl) {
                renderPaginationControls(pagingModalEl, kuCurrentPage, totalPages, (page) => {
                    kuCurrentPage = page;
                    renderKelolaUnitTable();
                });
            }
        }

        document.querySelectorAll('.btn-kelola-unit').forEach(btn => {
            btn.addEventListener('click', () => {
                const item = btn.closest('[data-id]');
                const pkgId = item.dataset.id;
                document.getElementById('kuNamaPaket').textContent = item.dataset.nama;
                document.getElementById('kuAddPaketId').value = pkgId;

                kuCurrentUnits = unitsByPackage[pkgId] || [];
                kuCurrentPage = 1;
                renderKelolaUnitTable();
            });
        });

        document.querySelectorAll('.btn-hapus-paket').forEach(btn => {
            btn.addEventListener('click', () => {
                const item = btn.closest('[data-id]');
                document.getElementById('delPaketId').value = item.dataset.id;
                document.getElementById('delPaketNama').textContent = item.dataset.nama;
            });
        });
    });
</script>

<?php admin_page_footer(); ?>