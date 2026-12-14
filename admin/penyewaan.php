<?php
require_once __DIR__ . '/_common.php';
require_once __DIR__ . '/../config/sewa.php';

$user = current_user();
[$branches, $branchId, $branch, $branchError] = admin_branch_context($pdo, $user);
$returnUrl = 'penyewaan.php' . ($branchId ? admin_branch_query($branchId) : '');
$canViewRevenue = in_array(($user['role'] ?? ''), ['owner', 'admin'], true);

function sync_unit_status(PDO $pdo, array $unitIds, string $preferState = 'tersedia'): void
{
    $unitIds = array_unique(array_filter(array_map('intval', $unitIds)));
    if (!$unitIds) return;

    $check = $pdo->prepare("SELECT 1 FROM penyewaan_unit WHERE id_unit = :uid AND aktif = TRUE LIMIT 1");
    $upd   = $pdo->prepare("UPDATE unit_ps SET status_unit = :st, catatan_kondisi = :note WHERE id_unit = :uid");

    foreach ($unitIds as $uid) {
        $check->execute(['uid' => $uid]);
        $hasActive = (bool)$check->fetchColumn();
        if ($hasActive) {
            $upd->execute(['st' => 'disewa', 'note' => null, 'uid' => $uid]);
        } else {
            $state = in_array($preferState, ['tersedia', 'maintenance', 'rusak'], true) ? $preferState : 'tersedia';
            $note  = $state === 'tersedia' ? null : 'Kondisi saat pengembalian';
            $upd->execute(['st' => $state, 'note' => $note, 'uid' => $uid]);
        }
    }
}

function admin_wa_link(?string $no): string
{
    $d = preg_replace('/\D/', '', (string)$no) ?? '';
    if ($d === '') {
        return '';
    }
    if (str_starts_with($d, '0')) {
        $d = '62' . substr($d, 1);
    } elseif (str_starts_with($d, '8')) {
        $d = '62' . $d;
    }
    return 'https://wa.me/' . $d;
}

function kode_pesanan_valid(string $kode): bool
{
    return (bool)preg_match('/^[A-Z0-9]{2,5}-\d{8}-\d{4,}$/', $kode);
}

function kode_cocok(string $input, string $idSewa): bool
{
    return hash_equals(strtoupper($idSewa), strtoupper(trim($input)));
}

function simpan_foto_serah_terima(array $files, string $idSewa, string $jenis): string
{
    if (!isset($files['foto_bukti']) || !is_array($files['foto_bukti'])) {
        throw new InvalidArgumentException('Foto bukti kamera wajib diambil terlebih dahulu.');
    }

    $file = $files['foto_bukti'];
    $err  = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);

    if ($err === UPLOAD_ERR_NO_FILE) {
        throw new InvalidArgumentException('Foto bukti kamera wajib diambil terlebih dahulu.');
    }
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        throw new InvalidArgumentException('Ukuran foto bukti maksimal 5 MB.');
    }
    if ($err !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('Gagal memproses foto dari kamera. Silakan ambil foto ulang.');
    }

    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > 5 * 1024 * 1024) {
        throw new InvalidArgumentException('Ukuran foto bukti harus antara 1 KB hingga 5 MB.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = (string)$finfo->file($file['tmp_name']);
    $allowedMimes = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];
    if (!isset($allowedMimes[$mime]) || @getimagesize($file['tmp_name']) === false) {
        throw new InvalidArgumentException('Format foto kamera tidak valid.');
    }

    $targetDir = __DIR__ . '/../uploads/serah_terima';
    if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
        throw new RuntimeException('Direktori penyimpanan foto bukti gagal dibuat.');
    }

    $htaccess = $targetDir . '/.htaccess';
    if (!is_file($htaccess)) {
        @file_put_contents($htaccess, "Require all denied\n");
    }

    $safeJenis = $jenis === 'pengembalian' ? 'pengembalian' : 'penyerahan';
    $safeKode  = preg_replace('/[^A-Za-z0-9\-]/', '', $idSewa) ?: 'SEWA';
    $filename  = sprintf(
        'st_%s_%s_%s_%s.%s',
        $safeJenis,
        $safeKode,
        date('YmdHis'),
        bin2hex(random_bytes(4)),
        $allowedMimes[$mime]
    );
    $destPath = $targetDir . '/' . $filename;

    if (!move_uploaded_file($file['tmp_name'], $destPath)) {
        throw new RuntimeException('Gagal menyimpan file foto bukti ke server.');
    }

    return 'uploads/serah_terima/' . $filename;
}

function catat_serah_terima(
    PDO $pdo,
    string $idSewa,
    int $idOperator,
    string $jenis,
    string $fotoBukti,
    string $kondisi = 'baik',
    ?string $catatan = null
): void {
    if (trim($fotoBukti) === '') {
        throw new InvalidArgumentException('Foto bukti serah terima wajib disertakan.');
    }

    $stmt = $pdo->prepare(
        'INSERT INTO log_serah_terima (id_sewa, id_operator, jenis_log, foto_bukti, kondisi_unit, catatan)
         VALUES (:sewa, :op, :jenis, :foto, :kondisi, :catatan)'
    );
    $stmt->execute([
        'sewa'    => $idSewa,
        'op'      => $idOperator,
        'jenis'   => $jenis,
        'foto'    => $fotoBukti,
        'kondisi' => $kondisi,
        'catatan' => $catatan,
    ]);
}

function catat_audit(PDO $pdo, ?int $idUser, string $aksi, string $idSewa, array $detail): void
{
    try {
        $pdo->exec('SAVEPOINT audit_sewa');
        $stmt = $pdo->prepare(
            'INSERT INTO audit_log (id_user, aksi, tabel, id_target, detail, ip)
             VALUES (:u, :a, :t, :i, CAST(:d AS jsonb), :ip)'
        );
        $stmt->execute([
            'u' => $idUser,
            'a' => $aksi,
            't' => 'penyewaan',
            'i' => $idSewa,
            'd' => json_encode($detail, JSON_UNESCAPED_UNICODE),
            'ip' => client_ip(),
        ]);
        $pdo->exec('RELEASE SAVEPOINT audit_sewa');
    } catch (PDOException $e) {
        error_log('audit_log gagal: ' . $e->getMessage());
        try {
            $pdo->exec('ROLLBACK TO SAVEPOINT audit_sewa');
        } catch (PDOException $e2) {
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$branchId || !verify_csrf_token()) {
        admin_flash(!$branchId ? $branchError : 'Form kedaluwarsa. Muat ulang halaman, lalu coba lagi.');
        header('Location: ' . $returnUrl);
        exit;
    }

    $action              = (string)($_POST['action'] ?? '');
    $rentalId            = trim((string)($_POST['id_sewa'] ?? ''));
    $via                 = ($_POST['via'] ?? '') === 'scan' ? 'scan' : 'manual';
    $uploadedFotoAbsPath = null;

    try {
        if ($action === 'create_onsite') {
            $customerId = filter_var($_POST['id_user'] ?? 0, FILTER_VALIDATE_INT);
            $paketId    = filter_var($_POST['id_paket'] ?? 0, FILTER_VALIDATE_INT);
            $duration   = filter_var($_POST['durasi'] ?? 0, FILTER_VALIDATE_INT);
            $payStatus  = ($_POST['status_bayar'] ?? 'lunas') === 'belum_bayar' ? 'belum_bayar' : 'lunas';

            if (!$customerId || !$paketId || !$duration || $duration < 1 || $duration > 24) {
                throw new InvalidArgumentException('Pelanggan, paket combo, dan durasi 1-24 jam wajib dipilih.');
            }

            $pdo->beginTransaction();

            $pkgStmt = $pdo->prepare(
                "SELECT id_paket, nama_paket, kategori, harga_wk_12h, harga_wk_24h, harga_wn_12h, harga_wn_24h
                 FROM paket_sewa
                 WHERE id_paket = :paket AND id_cabang = :branch AND kategori = 'combo'
                   AND override_status = 'auto' AND is_active = TRUE"
            );
            $pkgStmt->execute(['paket' => $paketId, 'branch' => $branchId]);
            $pkg = $pkgStmt->fetch();
            if (!$pkg) {
                throw new InvalidArgumentException('Sewa di tempat hanya tersedia untuk Paket Combo yang aktif.');
            }

            $tarifStmt = $pdo->prepare(
                'SELECT durasi_jam, harga FROM tarif_ditempat WHERE id_paket = :paket AND durasi_jam IN (1, 3)'
            );
            $tarifStmt->execute(['paket' => $paketId]);
            $tarifMap = [];
            foreach ($tarifStmt->fetchAll() as $trf) {
                $tarifMap[(int)$trf['durasi_jam']] = (float)$trf['harga'];
            }

            $rate1h = $tarifMap[1] ?? 0;
            $rate3h = $tarifMap[3] ?? 0;
            if ($rate1h <= 0) {
                throw new InvalidArgumentException('Tarif sewa di tempat untuk paket "' . $pkg['nama_paket'] . '" belum diatur di menu Katalog Konsol & Paket.');
            }

            $custStmt = $pdo->prepare("SELECT 1 FROM users WHERE id_user = :id AND role = 'pelanggan' AND is_active = TRUE");
            $custStmt->execute(['id' => $customerId]);
            if (!$custStmt->fetchColumn()) {
                throw new InvalidArgumentException('Pelanggan tidak ditemukan.');
            }

            $nowJkt  = new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta'));
            $weekend = (int)$nowJkt->format('N') >= 5;

            $total = ($duration === 3 && $rate3h > 0)
                ? round($rate3h)
                : round($rate1h * $duration);

            $startUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $endUtc   = $startUtc->modify("+{$duration} hours");
            $startIso = $startUtc->format('Y-m-d H:i:sP');
            $endIso   = $endUtc->format('Y-m-d H:i:sP');

            $reqStmt = $pdo->prepare("SELECT id_paket_unit, jumlah FROM v_kebutuhan_unit WHERE id_paket = :p ORDER BY id_paket_unit");
            $reqStmt->execute(['p' => $paketId]);
            $requirements = $reqStmt->fetchAll();
            if (!$requirements) {
                throw new InvalidArgumentException('Komponen unit untuk paket ini belum diatur.');
            }

            $allocatedUnits = [];
            $findEmpty = $pdo->prepare(
                "SELECT id_unit FROM unit_kosong(:paket_unit, CAST(:m AS timestamptz), CAST(:s AS timestamptz))
                 WHERE id_cabang = :branch
                 LIMIT :lim"
            );

            foreach ($requirements as $req) {
                $findEmpty->bindValue(':paket_unit', (int)$req['id_paket_unit'], PDO::PARAM_INT);
                $findEmpty->bindValue(':m', $startIso);
                $findEmpty->bindValue(':s', $endIso);
                $findEmpty->bindValue(':branch', $branchId, PDO::PARAM_INT);
                $findEmpty->bindValue(':lim', (int)$req['jumlah'], PDO::PARAM_INT);
                $findEmpty->execute();
                $found = $findEmpty->fetchAll(PDO::FETCH_COLUMN);

                if (count($found) < (int)$req['jumlah']) {
                    throw new InvalidArgumentException('Stok unit untuk paket "' . $pkg['nama_paket'] . '" tidak mencukupi saat ini.');
                }
                foreach ($found as $uid) {
                    $allocatedUnits[] = (int)$uid;
                }
            }

            $rentalId = (string)$pdo->query("SELECT generate_kode_sewa()")->fetchColumn();

            $create = $pdo->prepare(
                "INSERT INTO penyewaan
                 (id_sewa, id_user, id_operator, id_cabang, id_paket, tipe_layanan, tipe_sewa, durasi,
                  jenis_tarif, status_verifikasi_jaminan, waktu_mulai, waktu_kembali_rencana,
                  harga_12h_snapshot, harga_24h_snapshot, biaya_sewa, total_biaya, status_sewa)
                 VALUES (:id, :customer, :operator, :branch, :paket, 'ditempat', 'jam', :duration,
                  :tariff, 'terverifikasi', CAST(:mulai AS timestamptz), CAST(:kembali AS timestamptz),
                  :h12, :h24, :total, :total, 'aktif')"
            );
            $create->execute([
                'id'       => $rentalId,
                'customer' => $customerId,
                'operator' => $user['id_user'],
                'branch'   => $branchId,
                'paket'    => $paketId,
                'duration' => $duration,
                'tariff'   => $weekend ? 'weekend' : 'weekday',
                'mulai'    => $startIso,
                'kembali'  => $endIso,
                'h12'      => $weekend ? $pkg['harga_wn_12h'] : $pkg['harga_wk_12h'],
                'h24'      => $weekend ? $pkg['harga_wn_24h'] : $pkg['harga_wk_24h'],
                'total'    => $total,
            ]);

            $insAlloc = $pdo->prepare("INSERT INTO penyewaan_unit (id_sewa, id_unit) VALUES (:sewa, :unit)");
            foreach ($allocatedUnits as $uid) {
                $insAlloc->execute(['sewa' => $rentalId, 'unit' => $uid]);
            }

            $isPaidNow = $payStatus === 'lunas';
            $payment = $pdo->prepare(
                "INSERT INTO pembayaran
                 (id_sewa, id_operator_verifikasi, metode_pembayaran, total_tagihan, status_bayar, waktu_bayar, waktu_verifikasi)
                 VALUES (:id, :operator, 'cash', :total, :st, " .
                    ($isPaidNow ? 'CURRENT_TIMESTAMP, CURRENT_TIMESTAMP' : 'NULL, NULL') . ")"
            );
            $payment->execute([
                'id'       => $rentalId,
                'operator' => $user['id_user'],
                'total'    => $total,
                'st'       => $payStatus,
            ]);

            sync_unit_status($pdo, $allocatedUnits, 'disewa');
            catat_audit($pdo, (int)$user['id_user'], 'buat_sewa_ditempat', $rentalId, [
                'paket'        => $pkg['nama_paket'],
                'durasi'       => $duration,
                'total'        => $total,
                'status_bayar' => $payStatus,
            ]);
            $pdo->commit();
            admin_flash('Sewa di tempat berhasil dibuat. ID Sewa: ' . $rentalId);
        } elseif ($action === 'verify') {
            if (empty($_POST['confirm_payment'])) {
                throw new InvalidArgumentException('Konfirmasi pembayaran wajib dicentang.');
            }

            $pdo->beginTransaction();
            $rental = $pdo->prepare('SELECT * FROM penyewaan WHERE id_sewa = :id AND id_cabang = :branch FOR UPDATE');
            $rental->execute(['id' => $rentalId, 'branch' => $branchId]);
            $booking = $rental->fetch();

            if (!$booking || $booking['status_sewa'] !== 'menunggu') {
                throw new InvalidArgumentException('Pesanan tidak ditemukan atau sudah diproses.');
            }

            $payStmt = $pdo->prepare('SELECT * FROM pembayaran WHERE id_sewa = :id FOR UPDATE');
            $payStmt->execute(['id' => $rentalId]);
            $payment = $payStmt->fetch();
            if (!$payment || $payment['status_bayar'] === 'ditolak') {
                throw new InvalidArgumentException('Data pembayaran pesanan tidak valid atau sudah ditolak.');
            }

            $metodeBayar = strtolower((string)($payment['metode_pembayaran'] ?? ''));
            if (in_array($metodeBayar, ['transfer', 'qris'], true)) {
                if (empty($payment['file_bukti'])) {
                    throw new InvalidArgumentException('Bukti pembayaran belum diunggah pelanggan, jadi pesanan belum bisa diverifikasi.');
                }
                if (empty($_POST['confirm_bukti'])) {
                    throw new InvalidArgumentException('Periksa bukti pembayaran lalu centang konfirmasinya.');
                }
            }

            $allocStmt = $pdo->prepare('SELECT id_unit FROM penyewaan_unit WHERE id_sewa = :id');
            $allocStmt->execute(['id' => $rentalId]);
            $allocatedUnits = array_map('intval', $allocStmt->fetchAll(PDO::FETCH_COLUMN));

            if (!$allocatedUnits) {
                $reqStmt = $pdo->prepare("SELECT id_paket_unit, jumlah FROM v_kebutuhan_unit WHERE id_paket = :p ORDER BY id_paket_unit");
                $reqStmt->execute(['p' => (int)$booking['id_paket']]);
                $requirements = $reqStmt->fetchAll();

                $findEmpty = $pdo->prepare(
                    "SELECT id_unit FROM unit_kosong(:paket_unit, CAST(:m AS timestamptz), CAST(:s AS timestamptz))
                     WHERE id_cabang = :branch
                     LIMIT :lim"
                );
                $insAlloc = $pdo->prepare("INSERT INTO penyewaan_unit (id_sewa, id_unit) VALUES (:sewa, :unit)");

                foreach ($requirements as $req) {
                    $findEmpty->bindValue(':paket_unit', (int)$req['id_paket_unit'], PDO::PARAM_INT);
                    $findEmpty->bindValue(':m', $booking['waktu_mulai']);
                    $findEmpty->bindValue(':s', $booking['waktu_kembali_rencana']);
                    $findEmpty->bindValue(':branch', $branchId, PDO::PARAM_INT);
                    $findEmpty->bindValue(':lim', (int)$req['jumlah'], PDO::PARAM_INT);
                    $findEmpty->execute();
                    $found = $findEmpty->fetchAll(PDO::FETCH_COLUMN);

                    if (count($found) < (int)$req['jumlah']) {
                        throw new InvalidArgumentException('Unit kosong tidak mencukupi untuk jadwal pesanan ini.');
                    }
                    foreach ($found as $uid) {
                        $insAlloc->execute(['sewa' => $rentalId, 'unit' => (int)$uid]);
                        $allocatedUnits[] = (int)$uid;
                    }
                }
            }

            $nextStatus = 'siap';
            $update = $pdo->prepare(
                "UPDATE penyewaan
                 SET status_sewa = :status, id_operator = :operator
                 WHERE id_sewa = :id AND id_cabang = :branch"
            );
            $update->execute([
                'status'   => $nextStatus,
                'operator' => $user['id_user'],
                'id'       => $rentalId,
                'branch'   => $branchId,
            ]);

            $paid = $pdo->prepare(
                "UPDATE pembayaran
                 SET status_bayar = 'lunas', id_operator_verifikasi = :operator,
                     waktu_bayar = COALESCE(waktu_bayar, CURRENT_TIMESTAMP),
                     waktu_verifikasi = CURRENT_TIMESTAMP
                 WHERE id_sewa = :id"
            );
            $paid->execute(['operator' => $user['id_user'], 'id' => $rentalId]);

            sync_unit_status($pdo, $allocatedUnits, 'disewa');
            catat_audit($pdo, (int)$user['id_user'], 'verifikasi_bayar', $rentalId, [
                'via'             => $via,
                'metode'          => $metodeBayar,
                'bukti_diperiksa' => !empty($_POST['confirm_bukti']),
                'total'           => $payment['total_tagihan'] ?? null,
            ]);
            admin_kirim_notifikasi(
                $pdo,
                (int)$booking['id_user'],
                'Pembayaran Diverifikasi',
                'Pembayaran pesanan #' . $rentalId . ' telah dikonfirmasi. ' .
                    ($booking['tipe_layanan'] === 'delivery' ? 'Unit sedang disiapkan untuk diantar.' : 'Unit siap diambil di cabang.')
            );

            $pdo->commit();
            admin_flash('Pesanan diverifikasi. Status: ' . ($booking['tipe_layanan'] === 'delivery' ? 'Persiapan pengantaran (tekan OTW Antar saat kurir berangkat)' : 'Siap diambil') . '.');
        } elseif ($action === 'advance') {
            $pdo->beginTransaction();
            $rental = $pdo->prepare('SELECT * FROM penyewaan WHERE id_sewa = :id AND id_cabang = :branch FOR UPDATE');
            $rental->execute(['id' => $rentalId, 'branch' => $branchId]);
            $booking = $rental->fetch();
            if (!$booking) {
                throw new InvalidArgumentException('Pesanan tidak ditemukan.');
            }

            $serahkan   = !empty($_POST['serahkan']);
            $isDelivery = $booking['tipe_layanan'] === 'delivery';

            if ($booking['status_sewa'] === 'siap' && $isDelivery) {
                if ($serahkan) {
                    throw new InvalidArgumentException('Pesanan antar harus berangkat (OTW) dulu sebelum diserahkan.');
                }
                $pdo->prepare("UPDATE penyewaan SET status_sewa = 'diantar', id_operator = :operator WHERE id_sewa = :id AND id_cabang = :branch")
                    ->execute(['operator' => $user['id_user'], 'id' => $rentalId, 'branch' => $branchId]);
                $pdo->prepare("UPDATE delivery_info SET status_delivery = 'masih_diantar' WHERE id_sewa = :id")
                    ->execute(['id' => $rentalId]);
                catat_audit($pdo, (int)$user['id_user'], 'berangkat_antar', $rentalId, ['via' => $via]);
                admin_kirim_notifikasi(
                    $pdo,
                    (int)$booking['id_user'],
                    'Kurir Dalam Perjalanan',
                    'Unit untuk pesanan #' . $rentalId . ' sedang diantar menuju lokasi Anda.'
                );
                $message = 'Pesanan berangkat. Status pelanggan sekarang: Otw Kurir.';
            } elseif ($booking['status_sewa'] === 'diantar' && $isDelivery && !$serahkan) {
                $pdo->prepare("UPDATE penyewaan SET status_sewa = 'sampai' WHERE id_sewa = :id AND id_cabang = :branch")
                    ->execute(['id' => $rentalId, 'branch' => $branchId]);
                $pdo->prepare("UPDATE delivery_info SET status_delivery = 'sudah_sampai' WHERE id_sewa = :id")
                    ->execute(['id' => $rentalId]);
                catat_audit($pdo, (int)$user['id_user'], 'unit_sampai', $rentalId, ['via' => $via]);
                admin_kirim_notifikasi(
                    $pdo,
                    (int)$booking['id_user'],
                    'Unit Sudah Sampai',
                    'Kurir telah tiba di lokasi untuk pesanan #' . $rentalId . '. Silakan lakukan serah terima unit.'
                );
                $message = 'Kedatangan unit dicatat. Aktifkan sewa setelah diterima pelanggan.';
            } elseif (in_array($booking['status_sewa'], ['siap', 'sampai'], true) || ($booking['status_sewa'] === 'diantar' && $isDelivery && $serahkan)) {
                if ($booking['tipe_layanan'] !== 'ditempat' && !kode_cocok((string)($_POST['kode_pesanan'] ?? ''), $booking['id_sewa'])) {
                    throw new InvalidArgumentException('Kode pesanan tidak cocok. Minta pelanggan menunjukkan kode pesanannya (QR/barcode), lalu scan atau ketik ulang.');
                }
                if (empty($_POST['confirm_identitas'])) {
                    throw new InvalidArgumentException('Centang dulu bahwa nama pada identitas asli sesuai dengan nama pemesan.');
                }
                if ($booking['status_verifikasi_jaminan'] !== 'terverifikasi' && empty($_POST['confirm_guarantee'])) {
                    throw new InvalidArgumentException('Konfirmasi dulu bahwa jaminan asli sudah diterima dari pelanggan.');
                }
                if (empty($_POST['confirm_unit'])) {
                    throw new InvalidArgumentException('Centang dulu bahwa unit dan kelengkapannya sudah dicek bersama pelanggan.');
                }
                $paySt = $pdo->prepare('SELECT status_bayar FROM pembayaran WHERE id_sewa = :id');
                $paySt->execute(['id' => $rentalId]);
                if ($paySt->fetchColumn() !== 'lunas') {
                    throw new InvalidArgumentException('Pembayaran belum lunas.');
                }

                $bentrok = $pdo->prepare(
                    "SELECT pu.id_sewa, up.kode_barcode, pu.waktu_kembali_rencana
                       FROM penyewaan_unit pu
                       JOIN unit_ps up ON up.id_unit = pu.id_unit
                       JOIN penyewaan me ON me.id_sewa = :me
                      WHERE pu.id_unit IN (SELECT id_unit FROM penyewaan_unit WHERE id_sewa = :own)
                        AND pu.id_sewa <> :other
                        AND pu.aktif
                        AND pu.waktu_mulai < CURRENT_TIMESTAMP + (me.waktu_kembali_rencana - me.waktu_mulai)
                        AND pu.waktu_kembali_rencana > CURRENT_TIMESTAMP
                      ORDER BY pu.waktu_kembali_rencana DESC
                      LIMIT 1"
                );
                $bentrok->execute(['me' => $rentalId, 'own' => $rentalId, 'other' => $rentalId]);
                if ($tabrakan = $bentrok->fetch()) {
                    throw new InvalidArgumentException(
                        'Unit ' . $tabrakan['kode_barcode'] . ' masih dipakai pesanan ' . $tabrakan['id_sewa'] .
                            ' sampai ' . admin_format_datetime($tabrakan['waktu_kembali_rencana']) .
                            '. Serahkan setelah unit dikembalikan, atau alokasikan unit lain.'
                    );
                }

                // Wajib ambil foto bukti penyerahan langsung dari kamera operator
                $fotoBuktiRel        = simpan_foto_serah_terima($_FILES, $rentalId, 'penyerahan');
                $uploadedFotoAbsPath = __DIR__ . '/../' . $fotoBuktiRel;

                $update = $pdo->prepare(
                    "UPDATE penyewaan
                     SET status_sewa = 'aktif', status_verifikasi_jaminan = 'terverifikasi',
                         waktu_mulai = CURRENT_TIMESTAMP,
                         waktu_kembali_rencana = CURRENT_TIMESTAMP + (waktu_kembali_rencana - waktu_mulai)
                     WHERE id_sewa = :id AND id_cabang = :branch"
                );
                $update->execute(['id' => $rentalId, 'branch' => $branchId]);

                $pdo->prepare(
                    "UPDATE penyewaan_unit
                        SET waktu_mulai = CURRENT_TIMESTAMP,
                            waktu_kembali_rencana = (SELECT waktu_kembali_rencana FROM penyewaan WHERE id_sewa = :id)
                      WHERE id_sewa = :id"
                )->execute(['id' => $rentalId]);

                if ($isDelivery) {
                    $pdo->prepare("UPDATE delivery_info SET status_delivery = 'sudah_sampai' WHERE id_sewa = :id")
                        ->execute(['id' => $rentalId]);
                }

                $allocStmt = $pdo->prepare('SELECT id_unit FROM penyewaan_unit WHERE id_sewa = :id');
                $allocStmt->execute(['id' => $rentalId]);
                sync_unit_status($pdo, $allocStmt->fetchAll(PDO::FETCH_COLUMN), 'disewa');
                catat_serah_terima($pdo, $rentalId, (int)$user['id_user'], 'penyerahan', $fotoBuktiRel, 'baik', 'Serah terima unit (' . $via . ')');
                catat_audit($pdo, (int)$user['id_user'], 'serah_terima', $rentalId, [
                    'via'             => $via,
                    'kode_dicocokkan' => $booking['tipe_layanan'] !== 'ditempat',
                    'foto_bukti'      => $fotoBuktiRel,
                    'cek'             => ['identitas', 'jaminan', 'unit'],
                ]);
                admin_kirim_notifikasi(
                    $pdo,
                    (int)$booking['id_user'],
                    'Masa Sewa Dimulai',
                    'Unit pesanan #' . $rentalId . ' telah diserahkan dan masa sewa aktif.'
                );
                $message = 'Unit diserahkan, foto bukti tersimpan, dan masa sewa telah diaktifkan.';
            } else {
                throw new InvalidArgumentException('Tahap pesanan ini tidak dapat dilanjutkan.');
            }

            $pdo->commit();
            admin_flash($message);
        } elseif ($action === 'finish') {
            $condition = (string)($_POST['kondisi_unit'] ?? 'baik');
            if (!in_array($condition, ['baik', 'maintenance', 'rusak'], true)) {
                throw new InvalidArgumentException('Kondisi unit tidak valid.');
            }

            $pdo->beginTransaction();
            $rental = $pdo->prepare(
                "SELECT s.*, p.status_bayar, COALESCE(pk.denda_per_jam, :default_denda) AS tarif_denda_paket
                 FROM penyewaan s
                 JOIN paket_sewa pk ON pk.id_paket = s.id_paket
                 LEFT JOIN pembayaran p ON p.id_sewa = s.id_sewa
                 WHERE s.id_sewa = :id AND s.id_cabang = :branch FOR UPDATE OF s"
            );
            $rental->execute([
                'default_denda' => DENDA_TARIF_PER_JAM,
                'id'            => $rentalId,
                'branch'        => $branchId,
            ]);
            $booking = $rental->fetch();

            if (!$booking || !in_array($booking['status_sewa'], ['aktif', 'habis', 'terlambat'], true)) {
                throw new InvalidArgumentException('Pesanan tidak aktif atau sudah ditutup.');
            }

            $isOnsite = $booking['tipe_layanan'] === 'ditempat';
            $isPaid   = ($booking['status_bayar'] ?? 'belum_bayar') === 'lunas';

            if ($isOnsite) {
                if (!$isPaid && empty($_POST['konfirmasi_bayar_ditempat'])) {
                    throw new InvalidArgumentException('Konfirmasi pembayaran pelanggan terlebih dahulu sebelum menyelesaikan sewa di tempat.');
                }
            } else {
                if (!kode_cocok((string)($_POST['kode_pesanan'] ?? ''), $booking['id_sewa'])) {
                    throw new InvalidArgumentException('Kode pesanan tidak cocok. Scan atau ketik ulang kode dari pelanggan sebelum menerima unit.');
                }
                if (empty($_POST['confirm_unit'])) {
                    throw new InvalidArgumentException('Centang dulu bahwa unit yang dikembalikan sesuai pesanan dan kelengkapannya sudah dicek.');
                }
                if ($booking['status_verifikasi_jaminan'] === 'terverifikasi' && empty($_POST['confirm_jaminan_kembali'])) {
                    throw new InvalidArgumentException('Konfirmasi dulu bahwa jaminan asli sudah dikembalikan ke pelanggan.');
                }
            }

            // Wajib ambil foto bukti pengembalian langsung dari kamera operator
            $fotoBuktiRel        = simpan_foto_serah_terima($_FILES, $rentalId, 'pengembalian');
            $uploadedFotoAbsPath = __DIR__ . '/../' . $fotoBuktiRel;

            if ($isOnsite && !$isPaid) {
                $payDone = $pdo->prepare(
                    "UPDATE pembayaran
                     SET status_bayar = 'lunas',
                         id_operator_verifikasi = :operator,
                         waktu_bayar = COALESCE(waktu_bayar, CURRENT_TIMESTAMP),
                         waktu_verifikasi = CURRENT_TIMESTAMP
                     WHERE id_sewa = :id"
                );
                $payDone->execute([
                    'operator' => (int)$user['id_user'],
                    'id'       => $rentalId,
                ]);
            }

            $allocStmt = $pdo->prepare('SELECT id_unit FROM penyewaan_unit WHERE id_sewa = :id');
            $allocStmt->execute(['id' => $rentalId]);
            $allocatedUnits = array_map('intval', $allocStmt->fetchAll(PDO::FETCH_COLUMN));

            $minutesLate = 0;
            if (!$isOnsite) {
                $plannedReturn = new DateTimeImmutable($booking['waktu_kembali_rencana']);
                $now = new DateTimeImmutable('now');
                $minutesLate = max(0, (int)floor(($now->getTimestamp() - $plannedReturn->getTimestamp()) / 60));
            }
            $lateHours = $minutesLate <= DENDA_TOLERANSI_PENGEMBALIAN_MENIT
                ? 0
                : (int)ceil(($minutesLate - DENDA_TOLERANSI_PENGEMBALIAN_MENIT) / 60);
            $rateDenda = (float)$booking['tarif_denda_paket'];

            $finish = $pdo->prepare(
                "UPDATE penyewaan
                 SET status_sewa = 'selesai', waktu_kembali_aktual = CURRENT_TIMESTAMP
                 WHERE id_sewa = :id AND id_cabang = :branch"
            );
            $finish->execute(['id' => $rentalId, 'branch' => $branchId]);

            $pdo->prepare('UPDATE penyewaan_unit SET aktif = FALSE WHERE id_sewa = :id')->execute(['id' => $rentalId]);

            $preferState = $condition === 'baik' ? 'tersedia' : $condition;
            sync_unit_status($pdo, $allocatedUnits, $preferState);
            $logCondition = $condition === 'maintenance' ? 'maint' : $condition;
            catat_serah_terima($pdo, $rentalId, (int)$user['id_user'], 'pengembalian', $fotoBuktiRel, $logCondition, 'Pengembalian unit (' . $via . ')');

            if ($lateHours > 0) {
                $totalDenda = $lateHours * $rateDenda;
                $finePaid = !empty($_POST['denda_dibayar']);
                $fineStatus = $finePaid ? 'lunas' : 'belum_bayar';
                $paidAtSql = $finePaid ? 'CURRENT_TIMESTAMP' : 'NULL';
                $paidOperatorSql = $finePaid ? ':operator' : 'NULL';
                $fine = $pdo->prepare(
                    "INSERT INTO denda
                         (id_sewa, keterlambatan_jam, total_denda, status_denda, waktu_bayar, id_operator_bayar)
                     VALUES (:id, :hours, :total, :status, $paidAtSql, $paidOperatorSql)
                     ON CONFLICT (id_sewa) DO UPDATE
                     SET keterlambatan_jam = EXCLUDED.keterlambatan_jam,
                         total_denda = EXCLUDED.total_denda,
                         status_denda = EXCLUDED.status_denda,
                         waktu_bayar = EXCLUDED.waktu_bayar,
                         id_operator_bayar = EXCLUDED.id_operator_bayar"
                );
                $fineParams = [
                    'id'     => $rentalId,
                    'hours'  => $lateHours,
                    'total'  => $totalDenda,
                    'status' => $fineStatus,
                ];
                if ($finePaid) {
                    $fineParams['operator'] = (int)$user['id_user'];
                }
                $fine->execute($fineParams);
            }

            catat_audit($pdo, (int)$user['id_user'], 'terima_unit', $rentalId, [
                'via'                     => $via,
                'kondisi'                 => $condition,
                'kode_dicocokkan'         => !$isOnsite,
                'foto_bukti'              => $fotoBuktiRel,
                'bayar_ditempat_dilunasi' => $isOnsite && !$isPaid,
                'terlambat_jam'           => $lateHours,
                'denda_dibayar'           => $lateHours > 0 && !empty($_POST['denda_dibayar']),
            ]);
            admin_kirim_notifikasi(
                $pdo,
                (int)$booking['id_user'],
                'Sewa Selesai',
                'Pengembalian unit pesanan #' . $rentalId . ' telah dicatat.' .
                    ($lateHours > 0 ? ' Terdapat denda keterlambatan ' . $lateHours . ' jam.' : '')
            );
            $pdo->commit();

            if ($isOnsite) {
                admin_flash(
                    !$isPaid
                        ? 'Pembayaran sewa di tempat dicatat lunas. Check-Out selesai, foto bukti tersimpan, dan unit kembali tersedia.'
                        : 'Check-Out sewa di tempat selesai, foto bukti tersimpan, dan unit kembali tersedia.'
                );
            } else {
                $fineMessage = '';
                if ($lateHours > 0) {
                    $fineMessage = ' Denda keterlambatan: ' . $lateHours . ' jam (Rp ' . number_format($lateHours * $rateDenda, 0, ',', '.') . ').';
                    $fineMessage .= !empty($_POST['denda_dibayar'])
                        ? ' Pembayaran denda sudah diterima dan dicatat lunas.'
                        : ' Denda belum dibayar dan masuk daftar tunggakan.';
                }
                admin_flash('Check-Out berhasil dan foto bukti tersimpan.' . $fineMessage);
            }
        } elseif ($action === 'pay_fine') {
            if ($rentalId === '' || strlen($rentalId) > 30) {
                throw new InvalidArgumentException('Data denda tidak valid.');
            }

            $pdo->beginTransaction();
            $fineQuery = $pdo->prepare(
                "SELECT d.status_denda, s.id_user
                   FROM denda d
                   JOIN penyewaan s ON s.id_sewa = d.id_sewa
                  WHERE d.id_sewa = :rental AND s.id_cabang = :branch
                  FOR UPDATE OF d"
            );
            $fineQuery->execute(['rental' => $rentalId, 'branch' => $branchId]);
            $fine = $fineQuery->fetch();
            if (!$fine || $fine['status_denda'] !== 'belum_bayar') {
                throw new InvalidArgumentException('Denda tidak ditemukan atau sudah lunas.');
            }

            $paid = $pdo->prepare(
                "UPDATE denda
                    SET status_denda = 'lunas', waktu_bayar = CURRENT_TIMESTAMP, id_operator_bayar = :operator
                  WHERE id_sewa = :rental AND status_denda = 'belum_bayar'"
            );
            $paid->execute(['operator' => (int)$user['id_user'], 'rental' => $rentalId]);
            if ($paid->rowCount() !== 1) {
                throw new InvalidArgumentException('Status pembayaran denda sudah berubah. Muat ulang halaman.');
            }
            catat_audit($pdo, (int)$user['id_user'], 'bayar_denda', $rentalId, ['sumber' => 'halaman_penyewaan']);
            admin_kirim_notifikasi(
                $pdo,
                (int)$fine['id_user'],
                'Denda Lunas',
                'Pembayaran denda keterlambatan untuk pesanan #' . $rentalId . ' telah dikonfirmasi lunas.'
            );
            $pdo->commit();
            admin_flash('Pembayaran denda berhasil dicatat lunas.');
        } elseif ($action === 'reject') {
            $reason = trim((string)($_POST['alasan'] ?? 'Pesanan ditolak oleh admin.'));
            if ($reason === '' || mb_strlen($reason) > 500) {
                throw new InvalidArgumentException('Alasan penolakan wajib diisi (maksimal 500 karakter).');
            }

            $pdo->beginTransaction();
            $rental = $pdo->prepare('SELECT id_user, status_sewa FROM penyewaan WHERE id_sewa = :id AND id_cabang = :branch FOR UPDATE');
            $rental->execute(['id' => $rentalId, 'branch' => $branchId]);
            $booking = $rental->fetch();

            if (!$booking || $booking['status_sewa'] !== 'menunggu') {
                throw new InvalidArgumentException('Hanya pesanan yang menunggu verifikasi yang dapat ditolak.');
            }

            $allocStmt = $pdo->prepare('SELECT id_unit FROM penyewaan_unit WHERE id_sewa = :id');
            $allocStmt->execute(['id' => $rentalId]);
            $allocatedUnits = array_map('intval', $allocStmt->fetchAll(PDO::FETCH_COLUMN));

            $reject = $pdo->prepare(
                "UPDATE penyewaan
                 SET status_sewa = 'ditolak', status_verifikasi_jaminan = 'ditolak', alasan_penolakan = :reason
                 WHERE id_sewa = :id AND id_cabang = :branch"
            );
            $reject->execute(['reason' => $reason, 'id' => $rentalId, 'branch' => $branchId]);

            $payment = $pdo->prepare("UPDATE pembayaran SET status_bayar = 'ditolak' WHERE id_sewa = :id AND status_bayar <> 'lunas'");
            $payment->execute(['id' => $rentalId]);

            $pdo->prepare('UPDATE penyewaan_unit SET aktif = FALSE WHERE id_sewa = :id')->execute(['id' => $rentalId]);
            sync_unit_status($pdo, $allocatedUnits, 'tersedia');
            catat_audit($pdo, (int)$user['id_user'], 'tolak_pesanan', $rentalId, ['alasan' => $reason]);
            admin_kirim_notifikasi(
                $pdo,
                (int)$booking['id_user'],
                'Pesanan Ditolak',
                'Pesanan #' . $rentalId . ' ditolak: ' . $reason
            );
            $pdo->commit();
            admin_flash('Pesanan ditolak dan stok unit telah dikembalikan.');
        } else {
            throw new InvalidArgumentException('Aksi tidak dikenali.');
        }
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($uploadedFotoAbsPath && is_file($uploadedFotoAbsPath)) @unlink($uploadedFotoAbsPath);
        admin_flash($exception->getMessage());
    } catch (RuntimeException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($uploadedFotoAbsPath && is_file($uploadedFotoAbsPath)) @unlink($uploadedFotoAbsPath);
        error_log('Simpan foto serah terima gagal: ' . $exception->getMessage());
        admin_flash($exception->getMessage());
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($uploadedFotoAbsPath && is_file($uploadedFotoAbsPath)) @unlink($uploadedFotoAbsPath);
        error_log('Proses penyewaan admin gagal: ' . $exception->getMessage());
        admin_flash(
            ($exception->errorInfo[0] ?? '') === '23P01'
                ? 'Jadwal unit bentrok dengan pesanan lain. Periksa kolom Jadwal / Sisa pesanan yang masih memakai unit yang sama.'
                : 'Proses gagal disimpan. Periksa ketersediaan unit atau integritas jadwal, lalu coba lagi.'
        );
    }

    header('Location: ' . $returnUrl);
    exit;
}

$statusFilter  = (string)($_GET['status'] ?? 'all');
$serviceFilter = (string)($_GET['layanan'] ?? 'all');
$jenisFilter   = (string)($_GET['jenis'] ?? 'all');
$search        = trim((string)($_GET['q'] ?? ''));

$validStatus   = ['all', 'menunggu', 'proses', 'aktif', 'lewat', 'selesai', 'ditolak'];
$validServices = ['all', 'ditempat', 'pickup', 'delivery'];
$validJenis    = ['all', 'ps3', 'ps4', 'ps5', 'playbox', 'tv', 'combo'];

if (!in_array($statusFilter, $validStatus, true)) $statusFilter = 'all';
if (!in_array($serviceFilter, $validServices, true)) $serviceFilter = 'all';
if (!in_array($jenisFilter, $validJenis, true)) $jenisFilter = 'all';

$rentals           = [];
$customers         = [];
$availablePackages = [];
$unpaidFines       = [];
$stats             = ['menunggu' => 0, 'aktif' => 0, 'telat' => 0, 'pendapatan' => 0, 'tunda' => 0];

if ($branchId) {
    $summary = $pdo->prepare(
        "SELECT
         COUNT(*) FILTER (WHERE s.status_sewa = 'menunggu') AS menunggu,
         COUNT(*) FILTER (WHERE s.status_sewa IN ('aktif', 'diantar', 'sampai')) AS aktif,
         COUNT(*) FILTER (WHERE s.status_sewa IN ('aktif', 'habis', 'terlambat') AND s.waktu_kembali_rencana < now()) AS telat,
         COALESCE(SUM(p.total_tagihan) FILTER (WHERE p.status_bayar = 'lunas'), 0) AS pendapatan,
         COALESCE(SUM(p.total_tagihan) FILTER (WHERE p.status_bayar IN ('belum_bayar', 'menunggu_verifikasi')), 0) AS tunda
         FROM penyewaan s
         LEFT JOIN pembayaran p ON p.id_sewa = s.id_sewa
         WHERE s.id_cabang = :branch"
    );
    $summary->execute(['branch' => $branchId]);
    $stats = $summary->fetch();

    $unpaidFineQuery = $pdo->prepare(
        "SELECT d.total_denda, d.keterlambatan_jam, d.id_sewa, d.created_at,
                customer.nama AS nama_pelanggan
           FROM denda d
           JOIN penyewaan s ON s.id_sewa = d.id_sewa
           JOIN users customer ON customer.id_user = s.id_user
          WHERE s.id_cabang = :branch AND d.status_denda = 'belum_bayar'
          ORDER BY d.created_at DESC, d.id_sewa DESC"
    );
    $unpaidFineQuery->execute(['branch' => $branchId]);
    $unpaidFines = $unpaidFineQuery->fetchAll();

    $filters = ['s.id_cabang = :branch'];
    $params  = [
        'branch'        => $branchId,
        'default_denda' => DENDA_TARIF_PER_JAM,
    ];

    if ($statusFilter === 'menunggu') {
        $filters[] = "s.status_sewa = 'menunggu'";
    } elseif ($statusFilter === 'proses') {
        $filters[] = "s.status_sewa IN ('siap', 'diantar', 'sampai')";
    } elseif ($statusFilter === 'aktif') {
        $filters[] = "s.status_sewa IN ('aktif', 'habis', 'terlambat') AND s.waktu_kembali_rencana >= now()";
    } elseif ($statusFilter === 'lewat') {
        $filters[] = "(s.status_sewa IN ('habis', 'terlambat') OR (s.status_sewa = 'aktif' AND s.waktu_kembali_rencana < now()))";
    } elseif ($statusFilter !== 'all') {
        $filters[] = 's.status_sewa = :status';
        $params['status'] = $statusFilter;
    }

    if ($serviceFilter !== 'all') {
        $filters[] = 's.tipe_layanan = :service';
        $params['service'] = $serviceFilter;
    }
    if ($jenisFilter !== 'all') {
        $filters[] = 'paket.kategori = :jenis';
        $params['jenis'] = $jenisFilter;
    }
    if ($search !== '') {
        $filters[] = '(s.id_sewa ILIKE :search OR u.nama ILIKE :search OR u.no_wa ILIKE :search)';
        $params['search'] = '%' . $search . '%';
    }

    $list = $pdo->prepare(
        "SELECT s.*,
                u.nama AS nama_pelanggan, u.no_wa, u.is_walkin,
                paket.nama_paket, paket.kategori,
                COALESCE(paket.denda_per_jam, :default_denda) AS tarif_denda_paket,
                pembayaran.status_bayar, pembayaran.metode_pembayaran, pembayaran.total_tagihan,
                pembayaran.file_bukti, pembayaran.nama_pengirim, pembayaran.bank_asal, pembayaran.waktu_bayar,
                delivery_info.alamat_tujuan, delivery_info.kecamatan, delivery_info.patokan, delivery_info.ongkir,
                alloc.daftar_serial, alloc.daftar_ruang
         FROM penyewaan s
         JOIN users u ON u.id_user = s.id_user
         JOIN paket_sewa paket ON paket.id_paket = s.id_paket
         LEFT JOIN pembayaran ON pembayaran.id_sewa = s.id_sewa
         LEFT JOIN delivery_info ON delivery_info.id_sewa = s.id_sewa
         LEFT JOIN LATERAL (
             SELECT string_agg(up.kode_barcode, ', ' ORDER BY up.id_unit) AS daftar_serial,
                    string_agg(up.nama_unit_ruang, ', ' ORDER BY up.id_unit) AS daftar_ruang
             FROM penyewaan_unit pu
             JOIN unit_ps up ON up.id_unit = pu.id_unit
             WHERE pu.id_sewa = s.id_sewa
         ) alloc ON TRUE
         WHERE " . implode(' AND ', $filters) . "
         ORDER BY s.created_at DESC LIMIT 200"
    );
    $list->execute($params);
    $rentals = $list->fetchAll();

    $customers = $pdo->query(
        "SELECT id_user, nama, no_wa, is_walkin
         FROM users
         WHERE role = 'pelanggan' AND is_active = TRUE
         ORDER BY is_walkin DESC, nama ASC"
    )->fetchAll();

    $pkgStmt = $pdo->prepare(
        "SELECT p.id_paket, p.nama_paket, p.kategori,
                COALESCE(v.stok_tersedia, 0) AS stok_tersedia,
                COALESCE(dt.tarif_1j, 0) AS tarif_1j,
                COALESCE(dt.tarif_3j, 0) AS tarif_3j
         FROM paket_sewa p
         LEFT JOIN v_stok_paket v ON v.id_paket = p.id_paket
         LEFT JOIN LATERAL (
             SELECT MAX(harga) FILTER (WHERE durasi_jam = 1) AS tarif_1j,
                    MAX(harga) FILTER (WHERE durasi_jam = 3) AS tarif_3j
             FROM tarif_ditempat td
             WHERE td.id_paket = p.id_paket
         ) dt ON TRUE
         WHERE p.id_cabang = :branch AND p.kategori = 'combo'
           AND p.override_status = 'auto' AND p.is_active = TRUE
         ORDER BY p.nama_paket"
    );
    $pkgStmt->execute(['branch' => $branchId]);
    $availablePackages = $pkgStmt->fetchAll();
}

$scanKode = strtoupper(trim((string)($_GET['scan'] ?? '')));
if ($scanKode !== '' && !kode_pesanan_valid($scanKode)) {
    $scanKode = '';
}
if ($scanKode !== '' && !$rentals) {
    admin_flash('Kode pesanan ' . $scanKode . ' tidak ditemukan di cabang ini.');
}

$toleransiTeks = DENDA_TOLERANSI_PENGEMBALIAN_MENIT >= 60
    ? (int)(DENDA_TOLERANSI_PENGEMBALIAN_MENIT / 60) . ' jam'
    : DENDA_TOLERANSI_PENGEMBALIAN_MENIT . ' menit';

$scanShortcut = (string) ($_GET['open_scanner'] ?? '') === '1';
admin_page_header('Penyewaan', $scanShortcut ? 'scanner' : 'rentals', $branch, $branches, $branchId);
?>

<style>
    .ps-peny-kpi {
        text-align: left;
        display: flex;
        flex-direction: column;
        gap: 6px;
        border-left-width: 4px !important;
        border-left-style: solid !important;
    }
    .ps-peny-kpi-amber {
        border-left-color: #d97706 !important;
        background: linear-gradient(180deg, rgba(245, 158, 11, 0.08) 0%, #ffffff 48%);
    }
    .ps-peny-kpi-biru {
        border-left-color: #0d6efd !important;
        background: linear-gradient(180deg, rgba(13, 110, 253, 0.08) 0%, #ffffff 48%);
    }
    .ps-peny-kpi-koral {
        border-left-color: #dc2626 !important;
        background: linear-gradient(180deg, rgba(220, 38, 38, 0.08) 0%, #ffffff 48%);
    }
    .ps-peny-kpi-hijau {
        border-left-color: #16a34a !important;
        background: linear-gradient(180deg, rgba(22, 163, 74, 0.08) 0%, #ffffff 48%);
    }
    .ps-peny-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        font-size: 0.78rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.03em;
        color: #4b5563;
    }
    .ps-peny-ikon {
        width: 30px;
        height: 30px;
        border-radius: 999px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        font-size: 0.95rem;
    }
    .ps-peny-kpi-amber .ps-peny-ikon {
        background: rgba(245, 158, 11, 0.16);
        color: #b45309;
    }
    .ps-peny-kpi-biru .ps-peny-ikon {
        background: rgba(13, 110, 253, 0.14);
        color: #0d6efd;
    }
    .ps-peny-kpi-koral .ps-peny-ikon {
        background: rgba(220, 38, 38, 0.14);
        color: #b91c1c;
    }
    .ps-peny-kpi-hijau .ps-peny-ikon {
        background: rgba(22, 163, 74, 0.14);
        color: #15803d;
    }
    .ps-peny-nilai {
        font-size: 1.4rem;
        font-weight: 800;
        line-height: 1.2;
        color: #111827;
        text-align: left;
    }
    .ps-peny-ket {
        font-size: 0.8rem;
        color: #6b7280;
        text-align: left;
    }
    .cam-stage {
        position: relative;
        width: 100%;
        aspect-ratio: 4 / 3;
        max-height: 250px;
        background: #111827;
        border-radius: 0.75rem;
        overflow: hidden;
        display: flex;
        align-items: center;
        justify-content: center;
    }
    .cam-stage video,
    .cam-stage img {
        width: 100%;
        height: 100%;
        object-fit: cover;
        display: block;
    }
    .cam-placeholder {
        color: #9ca3af;
        text-align: center;
        padding: 1rem;
        font-size: 0.85rem;
    }
</style>

<?php if ($branchError): ?>
    <div class="alert alert-warning rounded-4"><?= admin_escape($branchError) ?></div>
<?php else: ?>

    <div class="row g-3 g-md-4 mb-4">
        <div class="col-6 col-lg-3">
            <a href="?branch_id=<?= $branchId ?>&status=menunggu" class="text-decoration-none d-block h-100">
                <div class="card stat border-0 rounded-4 shadow-sm h-100 ps-peny-kpi ps-peny-kpi-amber">
                    <div class="card-body p-3 p-md-4 d-flex flex-column justify-content-between text-start">
                        <div class="ps-peny-head">
                            <span>Menunggu Verifikasi</span>
                            <span class="ps-peny-ikon"><i class="bi bi-hourglass-split" aria-hidden="true"></i></span>
                        </div>
                        <div class="ps-peny-nilai text-warning tnum my-2"><?= (int)$stats['menunggu'] ?></div>
                        <div class="ps-peny-ket">Pesanan perlu diperiksa</div>
                    </div>
                </div>
            </a>
        </div>
        <div class="col-6 col-lg-3">
            <a href="?branch_id=<?= $branchId ?>&status=aktif" class="text-decoration-none d-block h-100">
                <div class="card stat border-0 rounded-4 shadow-sm h-100 ps-peny-kpi ps-peny-kpi-biru">
                    <div class="card-body p-3 p-md-4 d-flex flex-column justify-content-between text-start">
                        <div class="ps-peny-head">
                            <span>Unit Keluar</span>
                            <span class="ps-peny-ikon"><i class="bi bi-controller" aria-hidden="true"></i></span>
                        </div>
                        <div class="ps-peny-nilai text-primary tnum my-2"><?= (int)$stats['aktif'] ?></div>
                        <div class="ps-peny-ket">Sedang diantar atau aktif</div>
                    </div>
                </div>
            </a>
        </div>
        <div class="col-6 col-lg-3">
            <a href="?branch_id=<?= $branchId ?>&status=lewat" class="text-decoration-none d-block h-100">
                <div class="card stat border-0 rounded-4 shadow-sm h-100 ps-peny-kpi ps-peny-kpi-koral">
                    <div class="card-body p-3 p-md-4 d-flex flex-column justify-content-between text-start">
                        <div class="ps-peny-head">
                            <span>Waktu Habis / Terlambat</span>
                            <span class="ps-peny-ikon"><i class="bi bi-alarm" aria-hidden="true"></i></span>
                        </div>
                        <div class="ps-peny-nilai text-danger tnum my-2"><?= (int)$stats['telat'] ?></div>
                        <div class="ps-peny-ket">Lewat jadwal kembali</div>
                    </div>
                </div>
            </a>
        </div>
        <?php if ($canViewRevenue): ?>
            <div class="col-6 col-lg-3">
                <div class="card border-0 rounded-4 shadow-sm h-100 ps-peny-kpi ps-peny-kpi-hijau">
                    <div class="card-body p-3 p-md-4 d-flex flex-column justify-content-between text-start">
                        <div class="ps-peny-head">
                            <span>Total Pembayaran Sewa</span>
                            <span class="ps-peny-ikon"><i class="bi bi-graph-up-arrow" aria-hidden="true"></i></span>
                        </div>
                        <div class="ps-peny-nilai text-success tnum my-2"><?= admin_money($stats['pendapatan']) ?></div>
                        <div class="ps-peny-ket tnum">
                            <?php if ((float)$stats['tunda'] > 0): ?>
                                Tertunda: <?= admin_money($stats['tunda']) ?>
                            <?php else: ?>
                                Pembayaran terkonfirmasi lunas
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        <?php else: ?>
            <div class="col-6 col-lg-3">
                <a href="?branch_id=<?= $branchId ?>&status=selesai" class="text-decoration-none d-block h-100">
                    <div class="card stat border-0 rounded-4 shadow-sm h-100 ps-peny-kpi ps-peny-kpi-hijau">
                        <div class="card-body p-3 p-md-4 d-flex flex-column justify-content-between text-start">
                            <div class="ps-peny-head">
                                <span>Riwayat Selesai</span>
                                <span class="ps-peny-ikon"><i class="bi bi-clipboard-check" aria-hidden="true"></i></span>
                            </div>
                            <div class="ps-peny-nilai text-success my-2"><i class="bi bi-check2-all" aria-hidden="true"></i></div>
                            <div class="ps-peny-ket">Lihat pesanan selesai</div>
                        </div>
                    </div>
                </a>
            </div>
        <?php endif; ?>
    </div>

    <div class="card border-0 shadow-sm rounded-4 mb-4">
        <div class="card-header bg-white border-bottom-0 pt-3 pt-md-4 pb-0 px-3 px-md-4 rounded-top-4 d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h5 class="fw-bold text-dark m-0">Daftar Penyewaan</h5>
                <small class="text-muted">Menampilkan maksimal 200 transaksi terbaru cabang ini.</small>
            </div>
            <div class="row g-2 penyewaan-aksi-header m-0">
                <div class="col-6 col-md-auto ps-0 pe-1">
                    <button type="button" class="btn bg-white border text-primary rounded-3 rounded-md-pill px-3 fw-bold w-100 text-nowrap" data-bs-toggle="modal" data-bs-target="#modalScan">
                        <i class="bi bi-upc-scan me-1"></i> Scan Barcode
                    </button>
                </div>
                <div class="col-6 col-md-auto ps-1 pe-0">
                    <button type="button" class="btn btn-primary rounded-3 rounded-md-pill px-3 shadow-sm fw-bold w-100 text-nowrap" data-bs-toggle="modal" data-bs-target="#modalTambahSewa">
                        <i class="bi bi-plus-lg me-1"></i> <span class="d-md-none">Tambah Sewa</span><span class="d-none d-md-inline">Tambah Sewa (Di Tempat)</span>
                    </button>
                </div>
            </div>
        </div>

        <div class="card-body p-3 p-md-4">
            <form method="get" class="mb-3 penyewaan-filter-form">
                <input type="hidden" name="branch_id" value="<?= $branchId ?>">
                <div class="row g-2 align-items-center">
                    <div class="col-12 col-lg-6 order-1 order-lg-4">
                        <div class="d-flex gap-2 penyewaan-search-row">
                            <div class="penyewaan-search-box d-flex align-items-center bg-white border rounded-3 px-3 flex-grow-1">
                                <i class="bi bi-search text-muted me-2"></i>
                                <input type="search" class="form-control border-0 shadow-none px-0 bg-transparent" name="q"
                                    placeholder="Cari nama, WA, atau ID..." value="<?= admin_escape($search) ?>">
                            </div>
                            <button class="btn btn-outline-primary bg-white rounded-3 px-3 fw-semibold flex-shrink-0" type="submit">Cari</button>
                        </div>
                    </div>
                    <div class="col-12 col-lg-6 order-2 order-lg-1">
                        <div class="d-flex gap-2 penyewaan-filter-pills">
                            <select class="form-select rounded-pill" name="status" aria-label="Filter status" onchange="this.form.submit()">
                                <?php foreach (
                                    [
                                        'all'      => 'Semua status',
                                        'menunggu' => 'Menunggu verifikasi',
                                        'proses'   => 'Persiapan / siap / diantar',
                                        'aktif'    => 'Aktif (di pelanggan)',
                                        'lewat'    => 'Waktu habis / terlambat',
                                        'selesai'  => 'Selesai',
                                        'ditolak'  => 'Ditolak'
                                    ] as $val => $lbl
                                ): ?>
                                    <option value="<?= $val ?>" <?= $statusFilter === $val ? 'selected' : '' ?>><?= $lbl ?></option>
                                <?php endforeach; ?>
                            </select>
                            <select class="form-select rounded-pill" name="layanan" aria-label="Filter layanan" onchange="this.form.submit()">
                                <?php foreach (
                                    [
                                        'all'      => 'Semua layanan',
                                        'ditempat' => 'Di tempat',
                                        'pickup'   => 'Pickup',
                                        'delivery' => 'Delivery'
                                    ] as $val => $lbl
                                ): ?>
                                    <option value="<?= $val ?>" <?= $serviceFilter === $val ? 'selected' : '' ?>><?= $lbl ?></option>
                                <?php endforeach; ?>
                            </select>
                            <select class="form-select rounded-pill" name="jenis" aria-label="Filter unit" onchange="this.form.submit()">
                                <?php foreach (
                                    [
                                        'all'     => 'Semua kategori',
                                        'ps3'     => 'PS 3',
                                        'ps4'     => 'PS 4',
                                        'ps5'     => 'PS 5',
                                        'playbox' => 'PlayBox',
                                        'tv'      => 'TV LED',
                                        'combo'   => 'Paket Combo'
                                    ] as $val => $lbl
                                ): ?>
                                    <option value="<?= $val ?>" <?= $jenisFilter === $val ? 'selected' : '' ?>><?= $lbl ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>
            </form>

            <?php
            $preparedRentals = [];
            foreach ($rentals as $r) {
                $endTs         = strtotime($r['waktu_kembali_rencana']);
                $isActiveState = in_array($r['status_sewa'], ['aktif', 'habis', 'terlambat'], true);
                $isLate        = $isActiveState && $endTs < time();

                $statusLabel = $isLate ? 'Terlambat' : match ($r['status_sewa']) {
                    'menunggu'   => 'Menunggu Konfirmasi',
                    'siap'       => $r['tipe_layanan'] === 'delivery' ? 'Persiapan Pengantaran' : 'Siap Diambil',
                    'diantar'    => 'Sedang Diantar',
                    'sampai'     => 'Sudah Sampai',
                    'aktif'      => 'Aktif',
                    'selesai'    => 'Selesai',
                    'ditolak'    => 'Ditolak',
                    'dibatalkan' => 'Dibatalkan',
                    default      => ucfirst($r['status_sewa']),
                };

                $statusBadge = match (true) {
                    $isLate || in_array($r['status_sewa'], ['ditolak', 'dibatalkan'], true) => 'bg-danger',
                    $r['status_sewa'] === 'selesai' => 'bg-secondary',
                    $r['status_sewa'] === 'aktif'   => 'bg-success',
                    $r['status_sewa'] === 'siap' && $r['tipe_layanan'] === 'delivery' => 'bg-info text-dark',
                    default                         => 'bg-warning text-dark',
                };

                $layananBadge = match ($r['tipe_layanan']) {
                    'ditempat' => 'bg-success-subtle text-success-emphasis',
                    'delivery' => 'bg-primary-subtle text-primary-emphasis',
                    default    => 'bg-info-subtle text-info-emphasis',
                };

                $layananLabel = match ($r['tipe_layanan']) {
                    'ditempat' => 'Di tempat',
                    'delivery' => 'Delivery',
                    default    => 'Pickup',
                };

                $unitDisplay = $r['daftar_ruang']
                    ? $r['nama_paket'] . ' (' . $r['daftar_ruang'] . ')'
                    : $r['nama_paket'];

                $payStatusRaw = (string)($r['status_bayar'] ?? 'belum_bayar');
                $payLabel     = ucwords(str_replace('_', ' ', $payStatusRaw));
                $totalVal     = (float)($r['total_tagihan'] ?? $r['total_biaya']);
                $ongkirVal    = (float)($r['ongkir'] ?? 0);
                $alamatTampil = $r['alamat_tujuan']
                    ? $r['alamat_tujuan'] . ($r['kecamatan'] ? ', ' . $r['kecamatan'] : '') . ($r['patokan'] ? ' (patokan: ' . $r['patokan'] . ')' : '')
                    : ($r['tipe_layanan'] === 'ditempat' ? 'Main di tempat' : 'Ambil sendiri di toko');
                $metodeRaw   = strtolower((string)($r['metode_pembayaran'] ?? ''));
                $kodePendek  = substr($r['id_sewa'], (int)strrpos('-' . $r['id_sewa'], '-'));
                $waPelanggan = admin_wa_link($r['no_wa']);

                $dataAttrs = [
                    'data-id'                    => $r['id_sewa'],
                    'data-serial'                => $r['daftar_serial'] ?? 'Belum dialokasikan',
                    'data-nama'                  => $r['nama_pelanggan'],
                    'data-hp'                    => $r['no_wa'],
                    'data-unit'                  => $unitDisplay,
                    'data-layanan'               => $r['tipe_layanan'],
                    'data-layanan-label'         => $layananLabel,
                    'data-state'                 => $r['status_sewa'],
                    'data-state-label'           => $statusLabel,
                    'data-state-badge'           => $statusBadge,
                    'data-jaminan'               => $r['jenis_jaminan'] ?? '-',
                    'data-alamat'                => $alamatTampil,
                    'data-jam-awal'              => admin_format_datetime($r['waktu_mulai']),
                    'data-jam-habis'             => admin_format_datetime($r['waktu_kembali_rencana']),
                    'data-kembali-timestamp'     => (string)(new DateTimeImmutable($r['waktu_kembali_rencana']))->getTimestamp(),
                    'data-denda-per-jam'         => (string)$r['tarif_denda_paket'],
                    'data-toleransi-denda-menit' => (string)DENDA_TOLERANSI_PENGEMBALIAN_MENIT,
                    'data-durasi'                => (int)$r['durasi'] . ($r['tipe_sewa'] === 'harian' ? ' Hari' : ' Jam'),
                    'data-sewa'                  => admin_money($r['biaya_sewa']),
                    'data-ongkir'                => admin_money($ongkirVal),
                    'data-total'                 => admin_money($totalVal),
                    'data-status-bayar'          => $payLabel,
                    'data-status-bayar-raw'      => $payStatusRaw,
                    'data-metode-bayar'          => strtoupper($r['metode_pembayaran'] ?? '-'),
                    'data-alasan'                => $r['alasan_penolakan'] ?? '',
                    'data-bukti'                 => $r['file_bukti'] ? 'bukti.php?id=' . rawurlencode($r['id_sewa']) : '',
                    'data-pengirim'              => $r['nama_pengirim'] ?? '',
                    'data-bank'                  => $r['bank_asal'] ?? '',
                    'data-waktu-bayar'           => $r['waktu_bayar'] ? admin_format_datetime($r['waktu_bayar']) : '',
                    'data-metode-raw'            => $metodeRaw,
                    'data-jaminan-jenis'         => $r['jenis_jaminan'] ?? '',
                    'data-jaminan-ok'            => $r['status_verifikasi_jaminan'] === 'terverifikasi' ? '1' : '0',
                    'data-butuh-kode'            => $r['tipe_layanan'] !== 'ditempat' ? '1' : '0',
                ];
                $attrString = '';
                foreach ($dataAttrs as $k => $v) {
                    $attrString .= ' ' . $k . '="' . admin_escape($v) . '"';
                }

                $preparedRentals[] = [
                    'raw'           => $r,
                    'endTs'         => $endTs,
                    'isActiveState' => $isActiveState,
                    'isLate'        => $isLate,
                    'statusLabel'   => $statusLabel,
                    'statusBadge'   => $statusBadge,
                    'layananBadge'  => $layananBadge,
                    'layananLabel'  => $layananLabel,
                    'payStatusRaw'  => $payStatusRaw,
                    'payLabel'      => $payLabel,
                    'totalVal'      => $totalVal,
                    'alamatTampil'  => $alamatTampil,
                    'kodePendek'    => $kodePendek,
                    'waPelanggan'   => $waPelanggan,
                    'attrString'    => $attrString,
                ];
            }
            ?>

            <div class="d-md-none d-flex flex-column gap-3" id="listPenyewaanMobile">
                <?php if (!$preparedRentals): ?>
                    <div class="text-center text-muted py-4 border rounded-4 bg-light">
                        Tidak ada penyewaan yang cocok dengan filter.
                    </div>
                <?php else: ?>
                    <?php foreach ($preparedRentals as $item):
                        $r = $item['raw'];
                    ?>
                        <article class="penyewaan-mobile-card border rounded-4 p-3 bg-white shadow-sm" <?= $item['attrString'] ?>>
                            <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                                <div class="d-flex align-items-center gap-2 min-w-0">
                                    <button type="button" class="btn btn-link p-0 fw-bold text-decoration-none btn-expand d-inline-flex align-items-center"
                                        aria-expanded="false"
                                        aria-controls="mob-pel-<?= admin_escape($r['id_sewa']) ?>"
                                        title="<?= admin_escape($r['id_sewa']) ?>">
                                        <i class="bi bi-chevron-right me-1 ikon-expand" aria-hidden="true"></i>#<?= admin_escape($item['kodePendek']) ?>
                                    </button>
                                    <span class="badge <?= $item['layananBadge'] ?> rounded-pill px-2 py-1 fz-72"><?= $item['layananLabel'] ?></span>
                                </div>
                                <span class="badge <?= $item['statusBadge'] ?> px-3 py-1 rounded-pill fz-72 flex-shrink-0"><?= admin_escape($item['statusLabel']) ?></span>
                            </div>

                            <div class="mb-2">
                                <div class="fw-bold text-dark fs-6 lh-sm"><?= admin_escape($r['nama_paket']) ?></div>
                                <small class="text-muted d-block mt-1">
                                    <?= admin_escape($r['daftar_ruang'] ?? 'Unit otomatis saat verifikasi') ?>
                                    <?= $r['daftar_serial'] ? ' · ' . admin_escape($r['daftar_serial']) : '' ?>
                                </small>
                            </div>

                            <div class="row g-2 pt-2 mt-2 border-top align-items-start">
                                <div class="col-6">
                                    <small class="text-muted d-block fz-72">Tagihan</small>
                                    <div class="fw-bold text-primary fs-6 lh-sm my-1"><?= admin_money($item['totalVal']) ?></div>
                                    <small class="<?= $item['payStatusRaw'] === 'lunas' ? 'text-success fw-semibold' : 'text-danger fw-semibold' ?> fz-75 d-block">
                                        <?= admin_escape($item['payLabel']) ?> (<?= admin_escape(strtoupper($r['metode_pembayaran'] ?? '-')) ?>)
                                    </small>
                                </div>
                                <div class="col-6 text-end">
                                    <?php if ($item['isActiveState']): ?>
                                        <small class="<?= $item['isLate'] ? 'text-danger fw-semibold' : 'text-muted' ?> d-block fz-72">
                                            <?= $item['isLate'] ? 'Lewat Waktu' : 'Sisa Waktu' ?>
                                        </small>
                                        <div class="live-countdown fw-bold fs-6 lh-sm my-1 <?= $item['isLate'] ? 'text-danger' : 'text-dark' ?>" data-end="<?= $item['endTs'] ?>">
                                            --:--:--
                                        </div>
                                        <small class="text-muted fz-72 d-block"><?= admin_escape(admin_format_datetime($r['waktu_kembali_rencana'])) ?></small>
                                    <?php else: ?>
                                        <small class="text-muted d-block fz-72">Durasi</small>
                                        <div class="fw-bold text-dark fs-6 lh-sm my-1"><?= (int)$r['durasi'] . ($r['tipe_sewa'] === 'harian' ? ' Hari' : ' Jam') ?></div>
                                        <small class="text-muted fz-72 d-block"><?= admin_escape(admin_format_datetime($r['waktu_mulai'])) ?></small>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div class="mobile-pelanggan-box bg-light rounded-3 p-2 px-3 mt-3 small" id="mob-pel-<?= admin_escape($r['id_sewa']) ?>" hidden>
                                <div class="d-flex justify-content-between align-items-center flex-wrap gap-1 mb-1">
                                    <span class="fw-bold text-dark"><i class="bi bi-person-fill text-primary me-1"></i><?= admin_escape($r['nama_pelanggan']) ?></span>
                                    <?php if ($r['no_wa'] !== null && $r['no_wa'] !== ''): ?>
                                        <span>
                                            <i class="bi bi-whatsapp text-success me-1"></i>
                                            <?php if ($item['waPelanggan'] !== ''): ?>
                                                <a href="<?= admin_escape($item['waPelanggan']) ?>" target="_blank" rel="noopener" class="text-decoration-none fw-semibold"><?= admin_escape($r['no_wa']) ?></a>
                                            <?php else: ?>
                                                <?= admin_escape($r['no_wa']) ?>
                                            <?php endif; ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <div class="text-muted fz-75">Kode: <code><?= admin_escape($r['id_sewa']) ?></code></div>
                                <?php if ($r['tipe_layanan'] === 'delivery' && $r['alamat_tujuan']): ?>
                                    <div class="text-muted fz-75 mt-1"><i class="bi bi-geo-alt me-1"></i><?= admin_escape($item['alamatTampil']) ?></div>
                                <?php endif; ?>
                            </div>

                            <div class="d-flex flex-wrap gap-2 mt-3">
                                <button type="button" class="btn btn-sm btn-outline-primary rounded-pill flex-fill fw-semibold btn-open-detail" data-bs-toggle="modal" data-bs-target="#modalDetail">
                                    <i class="bi bi-eye me-1"></i> Detail
                                </button>

                                <?php if ($r['status_sewa'] === 'menunggu'): ?>
                                    <button type="button" class="btn btn-sm btn-success rounded-pill flex-fill fw-semibold btn-open-verify" data-bs-toggle="modal" data-bs-target="#modalVerifikasi">
                                        <i class="bi bi-patch-check me-1"></i> Verifikasi
                                    </button>
                                <?php elseif ($r['status_sewa'] === 'siap' && $r['tipe_layanan'] === 'delivery'): ?>
                                    <button type="button" class="btn btn-sm btn-primary rounded-pill flex-fill fw-semibold btn-otw btn-open-advance"
                                        data-mode="otw"
                                        data-kode="#<?= admin_escape($item['kodePendek']) ?>"
                                        data-bs-toggle="modal" data-bs-target="#modalAdvance">
                                        <i class="bi bi-truck me-1"></i> OTW Antar
                                    </button>
                                <?php elseif (in_array($r['status_sewa'], ['diantar', 'siap', 'sampai'], true)): ?>
                                    <?php if ($r['status_sewa'] === 'diantar'): ?>
                                        <button type="button" class="btn btn-sm btn-outline-primary rounded-pill flex-fill fw-semibold btn-open-advance"
                                            data-mode="sampai"
                                            data-kode="#<?= admin_escape($item['kodePendek']) ?>"
                                            data-bs-toggle="modal" data-bs-target="#modalAdvance">
                                            Sampai
                                        </button>
                                    <?php endif; ?>
                                    <button type="button" class="btn btn-sm btn-primary rounded-pill flex-fill fw-semibold btn-open-handover" data-bs-toggle="modal" data-bs-target="#modalSerahkan">
                                        Serahkan & Mulai
                                    </button>
                                <?php elseif ($item['isActiveState']): ?>
                                    <button type="button" class="btn btn-sm btn-primary rounded-pill flex-fill fw-semibold btn-open-checkout">
                                        <i class="bi bi-box-arrow-in-down-left me-1"></i> Check-Out
                                    </button>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <div class="table-responsive d-none d-md-block">
                <table class="table table-hover align-middle mb-0" id="tabelPenyewaan">
                    <thead class="table-light text-muted">
                        <tr>
                            <th>No. Pesanan</th>
                            <th>Paket & Unit</th>
                            <th>Layanan</th>
                            <th>Tagihan</th>
                            <th>Jadwal / Sisa</th>
                            <th>Status</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$preparedRentals): ?>
                            <tr>
                                <td colspan="7" class="text-center text-muted py-4">Tidak ada penyewaan yang cocok dengan filter.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($preparedRentals as $item):
                                $r = $item['raw'];
                            ?>
                                <tr<?= $item['attrString'] ?>>
                                    <td class="text-nowrap">
                                        <button type="button" class="btn btn-link p-0 fw-bold text-decoration-none btn-expand" aria-expanded="false"
                                            aria-controls="pel-<?= admin_escape($r['id_sewa']) ?>"
                                            title="<?= admin_escape($r['id_sewa']) ?> - klik untuk melihat pelanggan">
                                            <i class="bi bi-chevron-right me-1 ikon-expand" aria-hidden="true"></i>#<?= admin_escape($item['kodePendek']) ?>
                                        </button>
                                    </td>
                                    <td>
                                        <span class="fw-semibold"><?= admin_escape($r['nama_paket']) ?></span>
                                        <small class="d-block text-muted">
                                            <?= admin_escape($r['daftar_ruang'] ?? 'Unit otomatis saat verifikasi') ?>
                                            <?= $r['daftar_serial'] ? ' · ' . admin_escape($r['daftar_serial']) : '' ?>
                                        </small>
                                    </td>
                                    <td class="text-nowrap">
                                        <span class="badge <?= $item['layananBadge'] ?> rounded-pill px-3 py-2"><?= $item['layananLabel'] ?></span>
                                    </td>
                                    <td class="text-nowrap">
                                        <div class="fw-bold text-primary"><?= admin_money($item['totalVal']) ?></div>
                                        <small class="<?= $item['payStatusRaw'] === 'lunas' ? 'text-success fw-semibold' : 'text-danger fw-semibold' ?>">
                                            <?= admin_escape($item['payLabel']) ?> (<?= admin_escape(strtoupper($r['metode_pembayaran'] ?? '-')) ?>)
                                        </small>
                                    </td>
                                    <td class="text-nowrap">
                                        <?php if ($item['isActiveState']): ?>
                                            <span class="live-countdown fw-bold <?= $item['isLate'] ? 'text-danger' : 'text-dark' ?>" data-end="<?= $item['endTs'] ?>">
                                                --:--:--
                                            </span>
                                            <small class="d-block text-muted">Kembali: <?= admin_escape(admin_format_datetime($r['waktu_kembali_rencana'])) ?></small>
                                        <?php else: ?>
                                            <span><?= (int)$r['durasi'] . ($r['tipe_sewa'] === 'harian' ? ' Hari' : ' Jam') ?></span>
                                            <small class="d-block text-muted"><?= admin_escape(admin_format_datetime($r['waktu_mulai'])) ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-nowrap">
                                        <span class="badge <?= $item['statusBadge'] ?> px-3 py-2 rounded-pill"><?= admin_escape($item['statusLabel']) ?></span>
                                    </td>
                                    <td>
                                        <div class="d-flex flex-wrap gap-2">
                                            <button type="button" class="btn btn-sm btn-outline-primary rounded-pill btn-open-detail" data-bs-toggle="modal" data-bs-target="#modalDetail">
                                                <i class="bi bi-eye me-1"></i> Detail
                                            </button>

                                            <?php if ($r['status_sewa'] === 'menunggu'): ?>
                                                <button type="button" class="btn btn-sm btn-success rounded-pill btn-open-verify" data-bs-toggle="modal" data-bs-target="#modalVerifikasi">
                                                    <i class="bi bi-patch-check me-1"></i> Verifikasi Pembayaran
                                                </button>
                                            <?php elseif ($r['status_sewa'] === 'siap' && $r['tipe_layanan'] === 'delivery'): ?>
                                                <button type="button" class="btn btn-sm btn-primary rounded-pill btn-otw btn-open-advance"
                                                    data-mode="otw"
                                                    data-kode="#<?= admin_escape($item['kodePendek']) ?>"
                                                    data-bs-toggle="modal" data-bs-target="#modalAdvance">
                                                    <i class="bi bi-truck me-1"></i> OTW Antar
                                                </button>
                                            <?php elseif (in_array($r['status_sewa'], ['diantar', 'siap', 'sampai'], true)): ?>
                                                <?php if ($r['status_sewa'] === 'diantar'): ?>
                                                    <button type="button" class="btn btn-sm btn-outline-primary rounded-pill btn-open-advance"
                                                        data-mode="sampai"
                                                        data-kode="#<?= admin_escape($item['kodePendek']) ?>"
                                                        data-bs-toggle="modal" data-bs-target="#modalAdvance">
                                                        Konfirmasi Sampai
                                                    </button>
                                                <?php endif; ?>
                                                <button type="button" class="btn btn-sm btn-primary rounded-pill btn-open-handover" data-bs-toggle="modal" data-bs-target="#modalSerahkan">
                                                    Serahkan & Mulai
                                                </button>
                                            <?php elseif ($item['isActiveState']): ?>
                                                <button type="button" class="btn btn-sm btn-primary rounded-pill btn-open-checkout">
                                                    <i class="bi bi-box-arrow-in-down-left me-1"></i> Check-Out
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    </tr>
                                    <tr class="baris-pelanggan" id="pel-<?= admin_escape($r['id_sewa']) ?>" data-child="<?= admin_escape($r['id_sewa']) ?>" hidden>
                                        <td colspan="7" class="py-2 bg-light">
                                            <div class="d-flex flex-wrap align-items-center gap-x-3 gap-3 small">
                                                <span><i class="bi bi-person-fill text-primary me-1"></i><strong><?= admin_escape($r['nama_pelanggan']) ?></strong></span>
                                                <?php if ($r['no_wa'] !== null && $r['no_wa'] !== ''): ?>
                                                    <span><i class="bi bi-whatsapp text-success me-1"></i>
                                                        <?php if ($item['waPelanggan'] !== ''): ?>
                                                            <a href="<?= admin_escape($item['waPelanggan']) ?>" target="_blank" rel="noopener" class="text-decoration-none"><?= admin_escape($r['no_wa']) ?></a>
                                                        <?php else: ?>
                                                            <?= admin_escape($r['no_wa']) ?>
                                                        <?php endif; ?>
                                                    </span>
                                                <?php endif; ?>
                                                <span class="text-muted">Kode lengkap: <code><?= admin_escape($r['id_sewa']) ?></code></span>
                                                <?php if ($r['tipe_layanan'] === 'delivery' && $r['alamat_tujuan']): ?>
                                                    <span class="text-muted"><i class="bi bi-geo-alt me-1"></i><?= admin_escape($item['alamatTampil']) ?></span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($preparedRentals): ?>
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3 pt-2">
                    <small class="text-muted" id="infoPenyewaan"></small>
                    <ul class="pagination pagination-sm mb-0" id="pagingPenyewaan"></ul>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <section class="card border-0 shadow-sm rounded-4">
        <div class="card-body p-3 p-md-4">
            <h2 class="h5 fw-bold mb-1">Denda belum dibayar <span class="badge text-bg-warning"><?= count($unpaidFines) ?></span></h2>
            <p class="text-muted small mb-3">Denda masuk ke pendapatan setelah pembayaran diterima dan dicatat lunas.</p>
            <?php if (!$unpaidFines): ?>
                <p class="text-muted mb-0">Tidak ada denda yang menunggu pembayaran.</p>
            <?php else: ?>
                <div class="d-md-none d-flex flex-column gap-3" id="listDendaBelumMobile">
                    <?php foreach ($unpaidFines as $fine):
                        $kodePendekDenda = substr($fine['id_sewa'], (int)strrpos('-' . $fine['id_sewa'], '-'));
                        $tglDenda = (new DateTimeImmutable($fine['created_at']))->format('d M Y');
                    ?>
                        <article class="denda-belum-card border rounded-4 p-3 bg-white shadow-sm">
                            <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                                <div class="d-flex align-items-center gap-2 min-w-0">
                                    <span class="fw-bold text-primary">#<?= admin_escape($kodePendekDenda) ?></span>
                                    <span class="badge bg-warning-subtle text-warning-emphasis rounded-pill px-2 py-1 fz-72">
                                        <?= (int)$fine['keterlambatan_jam'] ?> jam
                                    </span>
                                </div>
                                <span class="badge bg-warning text-dark px-3 py-1 rounded-pill fz-72 flex-shrink-0">Belum Lunas</span>
                            </div>

                            <div class="mb-2">
                                <div class="fw-bold text-dark fs-6 lh-sm">
                                    <i class="bi bi-person-fill text-primary me-1"></i><?= admin_escape($fine['nama_pelanggan']) ?>
                                </div>
                                <small class="text-muted d-block mt-1">
                                    Kode: <code><?= admin_escape($fine['id_sewa']) ?></code> · <?= admin_escape($tglDenda) ?>
                                </small>
                            </div>

                            <div class="row g-2 pt-2 mt-2 border-top align-items-start">
                                <div class="col-6">
                                    <small class="text-muted d-block fz-72">Jumlah Denda</small>
                                    <div class="fw-bold text-danger fs-6 lh-sm my-1"><?= admin_money($fine['total_denda']) ?></div>
                                </div>
                                <div class="col-6 text-end">
                                    <small class="text-muted d-block fz-72">Keterlambatan</small>
                                    <div class="fw-bold text-dark fs-6 lh-sm my-1"><?= (int)$fine['keterlambatan_jam'] ?> jam</div>
                                </div>
                            </div>

                            <div class="mt-3">
                                <form method="post" onsubmit="return confirm('Pastikan pembayaran denda sudah diterima. Tandai sebagai lunas?')">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="pay_fine">
                                    <input type="hidden" name="id_sewa" value="<?= admin_escape($fine['id_sewa']) ?>">
                                    <button class="btn btn-sm btn-outline-success rounded-pill w-100 fw-semibold" type="submit">
                                        <i class="bi bi-check-circle me-1"></i> Konfirmasi lunas
                                    </button>
                                </form>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>

                <div class="table-responsive d-none d-md-block">
                    <table class="table align-middle mb-0" id="tabelDendaBelumBayar">
                        <thead>
                            <tr>
                                <th>Tanggal dicatat</th>
                                <th>Kode sewa</th>
                                <th>Pelanggan</th>
                                <th>Keterlambatan</th>
                                <th class="text-end">Jumlah</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($unpaidFines as $fine): ?>
                                <tr class="denda-belum-row">
                                    <td><?= admin_escape((new DateTimeImmutable($fine['created_at']))->format('d M Y')) ?></td>
                                    <td><?= admin_escape($fine['id_sewa']) ?></td>
                                    <td><?= admin_escape($fine['nama_pelanggan']) ?></td>
                                    <td><?= (int)$fine['keterlambatan_jam'] ?> jam</td>
                                    <td class="text-end"><?= admin_money($fine['total_denda']) ?></td>
                                    <td class="text-end">
                                        <form method="post" class="d-inline" onsubmit="return confirm('Pastikan pembayaran denda sudah diterima. Tandai sebagai lunas?')">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="pay_fine">
                                            <input type="hidden" name="id_sewa" value="<?= admin_escape($fine['id_sewa']) ?>">
                                            <button class="btn btn-sm btn-outline-success" type="submit">Konfirmasi lunas</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3 pt-2">
                    <small class="text-muted" id="infoDendaBelum"></small>
                    <ul class="pagination pagination-sm mb-0" id="pagingDendaBelum"></ul>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <div class="modal fade" id="modalTambahSewa" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form method="post" action="<?= admin_escape($returnUrl) ?>" class="modal-content rounded-4 border-0">
                <div class="modal-header border-bottom-0 pb-0">
                    <div>
                        <h5 class="modal-title fw-bold"><i class="bi bi-plus-circle text-primary me-2"></i>Tambah Sewa (Di Tempat)</h5>
                        <small class="text-muted">Khusus Paket Combo (PS + TV). Alokasi unit dipilih otomatis dari stok tersedia.</small>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create_onsite">
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label fw-bold small text-muted" for="addCustomer">Pelanggan</label>
                            <select class="form-select" id="addCustomer" name="id_user" required>
                                <?php foreach ($customers as $c): ?>
                                    <option value="<?= (int)$c['id_user'] ?>">
                                        <?= admin_escape($c['nama']) ?><?= $c['is_walkin'] ? ' (Default Sewa Di Tempat)' : ' · ' . admin_escape($c['no_wa']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-bold small text-muted" for="addPaket">Pilih Paket Combo (PS + TV)</label>
                            <select class="form-select" id="addPaket" name="id_paket" required>
                                <option value="" selected disabled>-- Pilih Paket Combo --</option>
                                <?php foreach ($availablePackages as $pkg):
                                    $stok = (int)$pkg['stok_tersedia'];
                                    $dt1  = (float)$pkg['tarif_1j'];
                                    $dt3  = (float)$pkg['tarif_3j'];
                                    $bisaSewa = $stok > 0 && $dt1 > 0;
                                ?>
                                    <option value="<?= (int)$pkg['id_paket'] ?>"
                                        data-dt1="<?= $dt1 ?>"
                                        data-dt3="<?= $dt3 ?>"
                                        <?= !$bisaSewa ? 'disabled' : '' ?>>
                                        <?= admin_escape($pkg['nama_paket']) ?>
                                        <?php if ($dt1 <= 0): ?>
                                            (Tarif di tempat belum diatur)
                                        <?php else: ?>
                                            (Stok: <?= $stok ?> · <?= admin_money($dt1) ?>/jam<?= $dt3 > 0 ? ' · Paket 3j: ' . admin_money($dt3) : '' ?>)
                                        <?php endif; ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold small text-muted" for="addDurasiJam">Durasi Sewa (Jam)</label>
                            <input type="number" class="form-control" id="addDurasiJam" name="durasi" min="1" max="24" value="1" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold small text-muted" for="addStatusBayar">Status Pembayaran</label>
                            <select class="form-select" id="addStatusBayar" name="status_bayar">
                                <option value="lunas" selected>Lunas (Cash)</option>
                                <option value="belum_bayar">Belum Bayar</option>
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-bold small text-muted">Estimasi Total Tagihan</label>
                            <input type="text" class="form-control bg-light fw-bold text-primary fs-5" id="addTotalOtomatis" value="Rp 0" readonly>
                            <small class="text-success fw-semibold d-block mt-1" id="addInfoTarifDt"></small>
                        </div>
                    </div>
                </div>
                <div class="modal-footer border-top-0">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary px-4 rounded-pill">Mulai Sewa</button>
                </div>
            </form>
        </div>
    </div>

    <div class="modal fade" id="modalDetail" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
            <div class="modal-content rounded-4 border-0">
                <div class="modal-header border-0 pb-0">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <h5 class="modal-title fw-bold">Detail Pesanan <span id="dtlId" class="text-primary"></span></h5>
                        <span id="dtlBadgeState" class="badge px-3 py-2 rounded-pill"></span>
                        <span id="dtlBadgeLayanan" class="badge bg-secondary-subtle text-dark px-3 py-2 rounded-pill"></span>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-12">
                            <div class="p-3 bg-light rounded-4">
                                <small class="text-muted text-uppercase fw-bold d-block mb-2 fz-75"><i class="bi bi-person-vcard me-1"></i> Identitas & Pengiriman</small>
                                <div class="row g-2">
                                    <div class="col-md-6"><small class="text-muted d-block">No. WhatsApp:</small> <span class="fw-bold" id="dtlHp">-</span></div>
                                    <div class="col-md-6"><small class="text-muted d-block">Jaminan Identitas:</small> <span class="fw-bold text-dark" id="dtlJaminan">-</span></div>
                                    <div class="col-12"><small class="text-muted d-block">Alamat / Lokasi:</small> <span class="fw-semibold" id="dtlAlamat">-</span></div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="p-3 bg-light rounded-4 h-100">
                                <small class="text-muted text-uppercase fw-bold d-block mb-2 fz-75"><i class="bi bi-info-circle me-1"></i> Pelanggan & Unit</small>
                                <table class="table table-borderless table-sm mb-0">
                                    <tr>
                                        <td class="text-muted ps-0">Pelanggan:</td>
                                        <td class="fw-bold text-end" id="dtlNama">-</td>
                                    </tr>
                                    <tr>
                                        <td class="text-muted ps-0">Paket & Unit:</td>
                                        <td class="fw-bold text-end text-primary" id="dtlUnit">-</td>
                                    </tr>
                                    <tr>
                                        <td class="text-muted ps-0">Serial Unit:</td>
                                        <td class="fw-semibold text-end" id="dtlSerial">-</td>
                                    </tr>
                                    <tr>
                                        <td class="text-muted ps-0">Pembayaran:</td>
                                        <td class="fw-semibold text-end" id="dtlStatusBayar">-</td>
                                    </tr>
                                </table>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="p-3 bg-light rounded-4 h-100">
                                <small class="text-muted text-uppercase fw-bold d-block mb-2 fz-75"><i class="bi bi-clock me-1"></i> Waktu Sewa</small>
                                <table class="table table-borderless table-sm mb-0">
                                    <tr>
                                        <td class="text-muted ps-0">Waktu Mulai:</td>
                                        <td class="fw-bold text-end" id="dtlJamAwal">-</td>
                                    </tr>
                                    <tr>
                                        <td class="text-muted ps-0">Batas Kembali:</td>
                                        <td class="fw-bold text-end text-danger" id="dtlJamHabis">-</td>
                                    </tr>
                                    <tr>
                                        <td class="text-muted ps-0">Durasi:</td>
                                        <td class="text-end fw-semibold" id="dtlDurasi">-</td>
                                    </tr>
                                </table>
                            </div>
                        </div>
                        <div class="col-12">
                            <div class="p-3 border rounded-4">
                                <small class="text-muted text-uppercase fw-bold d-block mb-2 fz-75"><i class="bi bi-receipt me-1"></i> Rincian Tagihan</small>
                                <div class="d-flex justify-content-between mb-1"><span class="text-muted">Biaya Sewa</span><span class="fw-semibold" id="dtlBiayaSewa">Rp 0</span></div>
                                <div class="d-flex justify-content-between mb-1"><span class="text-muted">Biaya Ongkir</span><span class="fw-semibold" id="dtlOngkir">Rp 0</span></div>
                                <hr class="my-2">
                                <div class="d-flex justify-content-between align-items-center"><span class="fw-bold text-dark">Total Tagihan</span><span class="fs-5 fw-bold text-primary" id="dtlTotalTagihan">Rp 0</span></div>
                            </div>
                        </div>
                        <div class="col-12 d-none" id="secAlasanTolak">
                            <div class="p-3 border border-danger bg-danger bg-opacity-10 rounded-4 small text-danger">
                                <strong>Alasan Penolakan:</strong> <span id="dtlAlasan"></span>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">Tutup</button>
                </div>
            </div>
        </div>
    </div>

    <style>
        #scanReader {
            min-height: 220px;
        }

        #scanReader video {
            width: 100% !important;
            border-radius: .75rem;
        }

        .cek-wajib .form-check-input:disabled+.form-check-label {
            opacity: .55;
        }

        #tabelPenyewaan tr[data-id],
        .penyewaan-mobile-card[data-id] {
            cursor: pointer;
        }

        #tabelPenyewaan .ikon-expand,
        .penyewaan-mobile-card .ikon-expand {
            display: inline-block;
            transition: transform .15s;
        }

        #tabelPenyewaan tr.baris-terbuka .ikon-expand,
        .penyewaan-mobile-card.baris-terbuka .ikon-expand {
            transform: rotate(90deg);
        }

        #tabelPenyewaan tr.baris-terbuka>td {
            border-bottom-color: transparent;
        }

        #tabelPenyewaan .baris-pelanggan>td {
            border-top: 0;
        }
    </style>

    <div class="modal fade" id="modalCheckout" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form method="post" id="formCheckout" enctype="multipart/form-data" action="<?= admin_escape($returnUrl) ?>" class="modal-content rounded-4 border-0">
                <div class="modal-header border-0 pb-0">
                    <div>
                        <h5 class="modal-title fw-bold">
                            <span id="coTitleText">Terima Unit Kembali</span> <span id="coId" class="text-primary"></span>
                            <span id="coViaScan" class="badge bg-success-subtle text-success d-none"><i class="bi bi-upc-scan me-1"></i>Dari scan</span>
                        </h5>
                        <small class="text-muted" id="coSubtitleText">Cocokkan pelanggan dengan pesanan, ambil foto bukti unit dengan kamera, lalu centang.</small>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="finish">
                <input type="hidden" name="id_sewa" id="coInputId" value="">
                <input type="hidden" name="via" id="coVia" value="manual">
                <div class="modal-body">
                    <table class="table table-borderless table-sm mb-3">
                        <tr>
                            <td class="text-muted ps-0">Pelanggan</td>
                            <td class="text-end fw-semibold" id="coNama"></td>
                        </tr>
                        <tr>
                            <td class="text-muted ps-0">No. WhatsApp</td>
                            <td class="text-end" id="coHp"></td>
                        </tr>
                        <tr>
                            <td class="text-muted ps-0">Unit</td>
                            <td class="text-end fw-semibold" id="coUnit"></td>
                        </tr>
                        <tr>
                            <td class="text-muted ps-0">Serial</td>
                            <td class="text-end" id="coSerial"></td>
                        </tr>
                        <tr>
                            <td class="text-muted ps-0">Batas Kembali</td>
                            <td class="text-end" id="coRencana"></td>
                        </tr>
                        <tr id="coBayarRow" class="d-none">
                            <td class="text-muted ps-0">Status Pembayaran</td>
                            <td class="text-end fw-bold text-success" id="coStatusBayarText">Lunas</td>
                        </tr>
                        <tr id="coFineRow" class="d-none">
                            <td class="text-muted ps-0">Perkiraan denda</td>
                            <td class="text-end fw-semibold text-danger" id="coTotalDenda"></td>
                        </tr>
                    </table>

                    <div id="coOnsiteLunasInfo" class="alert alert-success rounded-3 small mb-3 d-none">
                        <i class="bi bi-check-circle-fill me-1"></i>
                        Pembayaran sewa di tempat <strong>sudah lunas</strong>. Ambil foto bukti kondisi unit dengan kamera, lalu klik <strong>Konfirmasi Check-Out</strong>.
                    </div>

                    <div id="coKodeWrap" class="mb-3">
                        <label class="form-label fw-bold small text-muted" for="coKode">Kode pesanan dari pelanggan</label>
                        <input type="text" class="form-control form-control-lg text-uppercase" id="coKode" name="kode_pesanan"
                            autocomplete="off" spellcheck="false" placeholder="Scan barcode atau ketik kode">
                        <div class="small mt-1" id="coKodeStatus"></div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small text-muted" for="coKondisi">Kondisi Unit Saat Kembali</label>
                        <select class="form-select" id="coKondisi" name="kondisi_unit" required>
                            <option value="baik" selected>Baik (Unit kembali tersedia)</option>
                            <option value="maintenance">Perlu Maintenance</option>
                            <option value="rusak">Rusak</option>
                        </select>
                    </div>

                    <div class="mb-3 p-3 rounded-3 border bg-light">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="fw-bold small text-dark">
                                <i class="bi bi-camera-video-fill text-primary me-1"></i>Foto Kamera Bukti Pengembalian <span class="text-danger">*</span>
                            </span>
                            <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill py-0 px-2" id="coCamSwitchBtn">
                                <i class="bi bi-arrow-repeat me-1"></i>Ganti Kamera
                            </button>
                        </div>
                        <input type="file" id="coFotoBukti" name="foto_bukti" accept="image/jpeg" class="d-none">
                        <div class="cam-stage mb-2">
                            <div class="cam-placeholder" id="coCamPlaceholder">
                                <i class="bi bi-camera fs-3 d-block mb-1"></i>Menyiapkan kamera...
                            </div>
                            <video id="coCamVideo" autoplay playsinline muted class="d-none"></video>
                            <img id="coCamPreview" alt="Hasil foto bukti pengembalian" class="d-none">
                        </div>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-primary btn-sm rounded-pill flex-fill fw-semibold" id="coCamCaptureBtn" disabled>
                                <i class="bi bi-camera-fill me-1"></i> Ambil Foto
                            </button>
                            <button type="button" class="btn btn-outline-warning btn-sm rounded-pill flex-fill fw-semibold d-none" id="coCamRetakeBtn">
                                <i class="bi bi-arrow-counterclockwise me-1"></i> Foto Ulang
                            </button>
                            <button type="button" class="btn btn-outline-primary btn-sm rounded-pill flex-fill fw-semibold d-none" id="coCamRetryBtn">
                                <i class="bi bi-camera-video me-1"></i> Buka Kamera
                            </button>
                        </div>
                        <div class="small mt-2" id="coCamStatus"></div>
                    </div>

                    <div class="cek-wajib" id="coCekWajibWrap">
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="confirm_unit" value="1" id="coCekUnit">
                            <label class="form-check-label" for="coCekUnit">Unit yang dikembalikan sesuai pesanan dan kelengkapannya (stik, kabel, aksesori) sudah dicek</label>
                        </div>
                        <div class="form-check" id="coCekJaminanWrap">
                            <input class="form-check-input" type="checkbox" name="confirm_jaminan_kembali" value="1" id="coCekJaminan">
                            <label class="form-check-label" for="coCekJaminan"><strong id="coJenisJaminan">KTP/SIM</strong> asli sudah dikembalikan ke pelanggan</label>
                        </div>
                    </div>

                    <div id="coDendaExtraWrap">
                        <div class="form-check mt-3">
                            <input class="form-check-input" type="checkbox" name="denda_dibayar" value="1" id="coCekDenda">
                            <label class="form-check-label" for="coCekDenda">Denda keterlambatan sudah dibayar pelanggan (jika ada)</label>
                        </div>
                        <small class="text-muted d-block mt-1">Centang hanya setelah pembayaran denda benar-benar diterima. Jika belum dibayar, biarkan kosong.</small>
                        <small class="text-muted d-block mt-3">Denda berlaku setelah toleransi <?= admin_escape($toleransiTeks) ?>, sebesar tarif paket per jam atau bagiannya (kecuali sewa di tempat).</small>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" id="coSubmit" class="btn btn-primary rounded-pill px-4" disabled>Konfirmasi Check-Out</button>
                </div>
            </form>
        </div>
    </div>

    <div class="modal fade" id="modalBayarDitempat" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form method="post" id="formBayarDitempat" enctype="multipart/form-data" action="<?= admin_escape($returnUrl) ?>" class="modal-content rounded-4 border-0">
                <div class="modal-header border-0 pb-0">
                    <div>
                        <h5 class="modal-title fw-bold text-warning-emphasis">
                            <i class="bi bi-cash-coin text-warning me-2"></i>Konfirmasi Pembayaran <span id="bdtId" class="text-primary"></span>
                        </h5>
                        <small class="text-muted">Sewa Di Tempat · Status pembayaran saat ini belum lunas</small>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="finish">
                <input type="hidden" name="id_sewa" id="bdtInputId" value="">
                <input type="hidden" name="via" id="bdtVia" value="manual">
                <input type="hidden" name="konfirmasi_bayar_ditempat" value="1">
                <div class="modal-body">
                    <div class="p-3 bg-light rounded-4 mb-3">
                        <table class="table table-borderless table-sm mb-0">
                            <tr>
                                <td class="text-muted ps-0">Pelanggan</td>
                                <td class="text-end fw-bold" id="bdtNama">-</td>
                            </tr>
                            <tr>
                                <td class="text-muted ps-0">Paket & Unit</td>
                                <td class="text-end fw-semibold text-primary" id="bdtUnit">-</td>
                            </tr>
                            <tr>
                                <td class="text-muted ps-0">Durasi</td>
                                <td class="text-end" id="bdtDurasi">-</td>
                            </tr>
                            <tr>
                                <td class="text-muted ps-0">Total Tagihan</td>
                                <td class="text-end fw-bold fs-5 text-danger" id="bdtTotal">Rp 0</td>
                            </tr>
                        </table>
                    </div>

                    <div class="alert alert-warning border-warning-subtle rounded-4 mb-3">
                        <div class="fw-bold mb-1"><i class="bi bi-question-circle-fill me-1"></i>Apakah pelanggan sudah membayar?</div>
                        <p class="small mb-0">
                            Pilih <strong>Sudah Bayar (Lunas)</strong> jika pelanggan sudah melunasi tagihan di atas untuk menyelesaikan sewa dan mengembalikan status unit menjadi <strong>Tersedia</strong>.
                        </p>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold small text-muted" for="bdtKondisi">Kondisi Unit Saat Selesai</label>
                        <select class="form-select" id="bdtKondisi" name="kondisi_unit" required>
                            <option value="baik" selected>Baik (Unit kembali tersedia)</option>
                            <option value="maintenance">Perlu Maintenance</option>
                            <option value="rusak">Rusak</option>
                        </select>
                    </div>

                    <div class="p-3 rounded-3 border bg-light">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="fw-bold small text-dark">
                                <i class="bi bi-camera-video-fill text-primary me-1"></i>Foto Kamera Bukti Pengembalian <span class="text-danger">*</span>
                            </span>
                            <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill py-0 px-2" id="bdtCamSwitchBtn">
                                <i class="bi bi-arrow-repeat me-1"></i>Ganti Kamera
                            </button>
                        </div>
                        <input type="file" id="bdtFotoBukti" name="foto_bukti" accept="image/jpeg" class="d-none">
                        <div class="cam-stage mb-2">
                            <div class="cam-placeholder" id="bdtCamPlaceholder">
                                <i class="bi bi-camera fs-3 d-block mb-1"></i>Menyiapkan kamera...
                            </div>
                            <video id="bdtCamVideo" autoplay playsinline muted class="d-none"></video>
                            <img id="bdtCamPreview" alt="Hasil foto bukti pengembalian" class="d-none">
                        </div>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-primary btn-sm rounded-pill flex-fill fw-semibold" id="bdtCamCaptureBtn" disabled>
                                <i class="bi bi-camera-fill me-1"></i> Ambil Foto
                            </button>
                            <button type="button" class="btn btn-outline-warning btn-sm rounded-pill flex-fill fw-semibold d-none" id="bdtCamRetakeBtn">
                                <i class="bi bi-arrow-counterclockwise me-1"></i> Foto Ulang
                            </button>
                            <button type="button" class="btn btn-outline-primary btn-sm rounded-pill flex-fill fw-semibold d-none" id="bdtCamRetryBtn">
                                <i class="bi bi-camera-video me-1"></i> Buka Kamera
                            </button>
                        </div>
                        <div class="small mt-2" id="bdtCamStatus"></div>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0 justify-content-between">
                    <button type="button" class="btn btn-outline-danger rounded-pill px-3" data-bs-dismiss="modal">
                        <i class="bi bi-x-circle me-1"></i> Belum Bayar
                    </button>
                    <button type="submit" id="bdtSubmit" class="btn btn-success rounded-pill px-4 fw-bold" disabled>
                        <i class="bi bi-check-circle-fill me-1"></i> Sudah Bayar (Lunas) & Selesai
                    </button>
                </div>
            </form>
        </div>
    </div>

    <div class="modal fade" id="modalVerifikasi" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
            <form method="post" id="formVerifikasi" action="<?= admin_escape($returnUrl) ?>" class="modal-content rounded-4 border-0">
                <div class="modal-header border-0 pb-0">
                    <div>
                        <h5 class="modal-title fw-bold">Verifikasi Pembayaran <span id="vId" class="text-primary"></span>
                            <span id="vViaScan" class="badge bg-success-subtle text-success d-none"><i class="bi bi-upc-scan me-1"></i>Dari scan</span>
                        </h5>
                        <small class="text-muted">Periksa bukti pembayaran dulu. Unit dialokasikan otomatis setelah disetujui.</small>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="verify">
                <input type="hidden" name="id_sewa" id="vInputId" value="">
                <input type="hidden" name="via" id="vVia" value="manual">
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <table class="table table-borderless table-sm mb-0">
                                <tr>
                                    <td class="text-muted ps-0">Pelanggan</td>
                                    <td class="text-end fw-semibold" id="vNama"></td>
                                </tr>
                                <tr>
                                    <td class="text-muted ps-0">No. WhatsApp</td>
                                    <td class="text-end" id="vHp"></td>
                                </tr>
                                <tr>
                                    <td class="text-muted ps-0">Layanan</td>
                                    <td class="text-end" id="vLayanan"></td>
                                </tr>
                                <tr>
                                    <td class="text-muted ps-0">Metode</td>
                                    <td class="text-end fw-semibold" id="vMetode"></td>
                                </tr>
                                <tr>
                                    <td class="text-muted ps-0">Nama Pengirim</td>
                                    <td class="text-end" id="vPengirim"></td>
                                </tr>
                                <tr>
                                    <td class="text-muted ps-0">Bank / Asal</td>
                                    <td class="text-end" id="vBank"></td>
                                </tr>
                                <tr>
                                    <td class="text-muted ps-0">Waktu Bayar</td>
                                    <td class="text-end" id="vWaktuBayar"></td>
                                </tr>
                                <tr>
                                    <td class="text-muted ps-0">Total Tagihan</td>
                                    <td class="text-end fw-bold text-primary fs-5" id="vTotal"></td>
                                </tr>
                                <tr>
                                    <td class="text-muted ps-0">Jaminan</td>
                                    <td class="text-end fw-semibold" id="vJaminan"></td>
                                </tr>
                            </table>
                        </div>
                        <div class="col-md-6">
                            <div id="vBuktiWrap">
                                <div class="small fw-bold text-muted mb-1">Bukti Pembayaran</div>
                                <a id="vBuktiLink" target="_blank" rel="noopener" title="Buka ukuran penuh">
                                    <img id="vBuktiImg" alt="Bukti pembayaran" class="w-100 rounded-3 border bg-light" style="max-height:340px;object-fit:contain">
                                </a>
                                <div id="vBuktiStatus" class="small mt-1"></div>
                            </div>
                            <div id="vTunaiWrap" class="alert alert-info d-none mb-0">
                                <i class="bi bi-cash-coin me-1"></i> Pembayaran tunai: tidak ada bukti transfer.
                                Terima uang <strong id="vTunaiTotal"></strong> dari pelanggan lebih dulu.
                            </div>
                        </div>
                    </div>
                    <hr>
                    <div class="cek-wajib">
                        <div class="form-check mb-2" id="vCekBuktiWrap">
                            <input class="form-check-input" type="checkbox" name="confirm_bukti" value="1" id="vCekBukti" disabled>
                            <label class="form-check-label" for="vCekBukti">Bukti pembayaran sudah saya periksa: nominal, nama pengirim, dan tanggalnya sesuai</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="confirm_payment" value="1" id="vBayar" disabled>
                            <label class="form-check-label" for="vBayar" id="vBayarLabel">Pembayaran sudah masuk dan nominalnya sesuai</label>
                        </div>
                    </div>
                    <small class="text-muted d-block mt-3">
                        <i class="bi bi-info-circle me-1"></i>Jaminan asli diterima dan dicatat saat serah terima unit (tombol <strong>Serahkan & Mulai</strong>).
                    </small>
                </div>
                <div class="modal-footer border-0 pt-0 justify-content-between">
                    <button type="button" id="vBtnTolak" class="btn btn-danger rounded-pill px-4" data-bs-toggle="modal" data-bs-target="#modalTolak">
                        <i class="bi bi-x-lg me-1"></i> Tolak
                    </button>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-light rounded-pill" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" id="vSubmit" class="btn btn-success rounded-pill px-4" disabled><i class="bi bi-patch-check me-1"></i> Setujui & Verifikasi</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <div class="modal fade" id="modalSerahkan" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
            <form method="post" id="formSerahkan" enctype="multipart/form-data" action="<?= admin_escape($returnUrl) ?>" class="modal-content rounded-4 border-0">
                <div class="modal-header border-0 pb-0">
                    <div>
                        <h5 class="modal-title fw-bold">Serah Terima Unit <span id="shId" class="text-primary"></span>
                            <span id="shViaScan" class="badge bg-success-subtle text-success d-none"><i class="bi bi-upc-scan me-1"></i>Dari scan</span>
                        </h5>
                        <small class="text-muted">Cocokkan pelanggan dengan pesanan, ambil foto bukti langsung dengan kamera, lalu centang pemeriksaan.</small>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="advance">
                <input type="hidden" name="serahkan" value="1">
                <input type="hidden" name="id_sewa" id="shInputId" value="">
                <input type="hidden" name="via" id="shVia" value="manual">
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <table class="table table-borderless table-sm mb-0">
                                <tr>
                                    <td class="text-muted ps-0">Pelanggan</td>
                                    <td class="text-end fw-bold" id="shNama"></td>
                                </tr>
                                <tr>
                                    <td class="text-muted ps-0">No. WhatsApp</td>
                                    <td class="text-end" id="shHp"></td>
                                </tr>
                                <tr>
                                    <td class="text-muted ps-0">Paket / Unit</td>
                                    <td class="text-end fw-semibold" id="shUnit"></td>
                                </tr>
                                <tr>
                                    <td class="text-muted ps-0">Serial</td>
                                    <td class="text-end" id="shSerial"></td>
                                </tr>
                                <tr>
                                    <td class="text-muted ps-0">Layanan</td>
                                    <td class="text-end" id="shLayanan"></td>
                                </tr>
                                <tr>
                                    <td class="text-muted ps-0">Alamat / Lokasi</td>
                                    <td class="text-end" id="shAlamat"></td>
                                </tr>
                                <tr>
                                    <td class="text-muted ps-0">Durasi</td>
                                    <td class="text-end" id="shDurasi"></td>
                                </tr>
                                <tr>
                                    <td class="text-muted ps-0">Pembayaran</td>
                                    <td class="text-end fw-semibold" id="shBayar"></td>
                                </tr>
                                <tr>
                                    <td class="text-muted ps-0">Jaminan dipilih</td>
                                    <td class="text-end fw-semibold" id="shJaminan"></td>
                                </tr>
                            </table>
                        </div>
                        <div class="col-md-6">
                            <div id="shKodeWrap" class="p-3 rounded-3 border bg-light">
                                <label class="form-label fw-bold small text-muted mb-1" for="shKode">Kode pesanan dari pelanggan</label>
                                <input type="text" class="form-control form-control-lg text-uppercase" id="shKode" name="kode_pesanan"
                                    autocomplete="off" spellcheck="false" placeholder="Scan barcode atau ketik kode">
                                <div class="small mt-1" id="shKodeStatus"></div>
                                <div class="small text-muted mt-2">Minta pelanggan menunjukkan QR/barcode pesanannya. Scan memakai tombol <strong>Scan Barcode</strong> atau scanner USB.</div>
                            </div>

                            <div class="p-3 rounded-3 border bg-light mt-3">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span class="fw-bold small text-dark">
                                        <i class="bi bi-camera-video-fill text-primary me-1"></i>Foto Kamera Serah Terima <span class="text-danger">*</span>
                                    </span>
                                    <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill py-0 px-2" id="shCamSwitchBtn">
                                        <i class="bi bi-arrow-repeat me-1"></i>Ganti Kamera
                                    </button>
                                </div>
                                <input type="file" id="shFotoBukti" name="foto_bukti" accept="image/jpeg" class="d-none">
                                <div class="cam-stage mb-2">
                                    <div class="cam-placeholder" id="shCamPlaceholder">
                                        <i class="bi bi-camera fs-3 d-block mb-1"></i>Menyiapkan kamera...
                                    </div>
                                    <video id="shCamVideo" autoplay playsinline muted class="d-none"></video>
                                    <img id="shCamPreview" alt="Hasil foto bukti serah terima" class="d-none">
                                </div>
                                <div class="d-flex gap-2">
                                    <button type="button" class="btn btn-primary btn-sm rounded-pill flex-fill fw-semibold" id="shCamCaptureBtn" disabled>
                                        <i class="bi bi-camera-fill me-1"></i> Ambil Foto
                                    </button>
                                    <button type="button" class="btn btn-outline-warning btn-sm rounded-pill flex-fill fw-semibold d-none" id="shCamRetakeBtn">
                                        <i class="bi bi-arrow-counterclockwise me-1"></i> Foto Ulang
                                    </button>
                                    <button type="button" class="btn btn-outline-primary btn-sm rounded-pill flex-fill fw-semibold d-none" id="shCamRetryBtn">
                                        <i class="bi bi-camera-video me-1"></i> Buka Kamera
                                    </button>
                                </div>
                                <div class="small mt-2" id="shCamStatus"></div>
                            </div>

                            <div id="shNoticeDiantar" class="alert alert-warning small mt-3 mb-0 d-none">
                                <i class="bi bi-truck me-1"></i> Status masih <strong>Sedang Diantar</strong>. Menyerahkan unit sekarang otomatis mencatat bahwa unit sudah tiba.
                            </div>
                        </div>
                    </div>
                    <hr>
                    <div class="cek-wajib">
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="confirm_identitas" value="1" id="shCekIdentitas">
                            <label class="form-check-label" for="shCekIdentitas">Nama pada <strong class="sh-jenis">KTP/SIM</strong> asli sesuai dengan nama pemesan (<strong id="shNama2"></strong>)</label>
                        </div>
                        <div class="form-check mb-2" id="shCekJaminanWrap">
                            <input class="form-check-input" type="checkbox" name="confirm_guarantee" value="1" id="shCekJaminan">
                            <label class="form-check-label" for="shCekJaminan"><strong class="sh-jenis">KTP/SIM</strong> asli sudah saya terima dan disimpan</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="confirm_unit" value="1" id="shCekUnit">
                            <label class="form-check-label" for="shCekUnit">Unit <strong id="shSerial2"></strong> beserta kelengkapannya (stik, kabel, aksesori) sudah dicek bersama pelanggan</label>
                        </div>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" id="shSubmit" class="btn btn-primary rounded-pill px-4" disabled><i class="bi bi-box-arrow-up-right me-1"></i> Serahkan & Mulai Sewa</button>
                </div>
            </form>
        </div>
    </div>

    <div class="modal fade" id="modalScan" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content rounded-4 border-0">
                <div class="modal-header border-0 pb-0">
                    <div>
                        <h5 class="modal-title fw-bold"><i class="bi bi-upc-scan text-primary me-2"></i>Scan Barcode Pesanan</h5>
                        <small class="text-muted">Arahkan kamera ke QR/barcode di HP pelanggan. Scanner USB: ketik di kolom bawah.</small>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <div class="modal-body">
                    <div id="scanReader" class="rounded-3 overflow-hidden bg-dark"></div>
                    <div id="scanKamera" class="small text-muted mt-2"></div>
                    <div class="input-group mt-3">
                        <span class="input-group-text bg-white"><i class="bi bi-keyboard"></i></span>
                        <input type="text" id="scanInput" class="form-control text-uppercase" autocomplete="off" spellcheck="false"
                            placeholder="Kode pesanan, mis. P2B-20261128-0007">
                        <button type="button" class="btn btn-primary" id="scanCari">Buka</button>
                    </div>
                    <div id="scanPesan" class="small mt-2" role="alert"></div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="modalTolak" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form method="post" action="<?= admin_escape($returnUrl) ?>" class="modal-content rounded-4 border-0">
                <div class="modal-header border-0 pb-0">
                    <h5 class="modal-title fw-bold text-danger">Tolak Pesanan <span id="rjId"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="reject">
                <input type="hidden" name="id_sewa" id="rjInputId" value="">
                <div class="modal-body">
                    <p class="small text-muted">Pelanggan: <strong id="rjNama"></strong>. Alokasi unit akan otomatis dibatalkan dan dikembalikan ke stok.</p>
                    <label class="form-label fw-bold small text-muted" for="rjAlasan">Alasan Penolakan</label>
                    <textarea class="form-control" id="rjAlasan" name="alasan" rows="3" maxlength="500" placeholder="Contoh: Bukti transfer buram / nominal tidak sesuai" required></textarea>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-danger rounded-pill px-4">Tolak Pesanan</button>
                </div>
            </form>
        </div>
    </div>

    <div class="modal fade" id="modalAdvance" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form method="post" action="<?= admin_escape($returnUrl) ?>" class="modal-content rounded-4 border-0">
                <div class="modal-header border-0 pb-0">
                    <div>
                        <h5 class="modal-title fw-bold" id="advTitle">
                            <i class="bi bi-truck text-primary me-2"></i>Berangkat Mengantar <span id="advKode" class="text-primary"></span>
                        </h5>
                        <small class="text-muted" id="advSubtitle">Konfirmasi keberangkatan kurir untuk pesanan delivery.</small>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="advance">
                <input type="hidden" name="id_sewa" id="advInputId" value="">
                <div class="modal-body">
                    <div class="p-3 bg-light rounded-4 mb-3">
                        <table class="table table-borderless table-sm mb-0">
                            <tr>
                                <td class="text-muted ps-0">Pelanggan</td>
                                <td class="text-end fw-semibold" id="advNama">-</td>
                            </tr>
                            <tr>
                                <td class="text-muted ps-0">Paket & Unit</td>
                                <td class="text-end fw-semibold text-primary" id="advUnit">-</td>
                            </tr>
                            <tr>
                                <td class="text-muted ps-0">Alamat Tujuan</td>
                                <td class="text-end" id="advAlamat">-</td>
                            </tr>
                        </table>
                    </div>
                    <p class="small text-muted mb-0" id="advPesan">
                        Berangkat mengantar pesanan ini sekarang? Pelanggan akan melihat status <strong>Otw Kurir</strong>.
                    </p>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-light rounded-pill" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" id="advSubmit" class="btn btn-primary rounded-pill px-4">
                        <i class="bi bi-truck me-1"></i> Ya, OTW Antar
                    </button>
                </div>
            </form>
        </div>
    </div>

<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/html5-qrcode@2.3.8/html5-qrcode.min.js"
    integrity="sha384-c9d8RFSL+u3exBOJ4Yp3HUJXS4znl9f+z66d1y54ig+ea249SpqR+w1wyvXz/lk+" crossorigin="anonymous"></script>
<script>
    document.addEventListener('DOMContentLoaded', () => {
        const $ = (id) => document.getElementById(id);
        const POLA_KODE = /^[A-Z0-9]{2,5}-\d{8}-\d{4,}$/;
        const bersih = (v) => String(v || '').trim().toUpperCase();
        const BRANCH_ID = <?= (int)$branchId ?>;
        const rupiah = (n) => 'Rp ' + Math.round(n).toLocaleString('id-ID');

        function setupRealtimeCamera({
            prefix,
            formId,
            onChange
        }) {
            const fileInput = $(prefix + 'FotoBukti');
            const placeholder = $(prefix + 'CamPlaceholder');
            const video = $(prefix + 'CamVideo');
            const preview = $(prefix + 'CamPreview');
            const captureBtn = $(prefix + 'CamCaptureBtn');
            const retakeBtn = $(prefix + 'CamRetakeBtn');
            const retryBtn = $(prefix + 'CamRetryBtn');
            const switchBtn = $(prefix + 'CamSwitchBtn');
            const status = $(prefix + 'CamStatus');
            const formEl = $(formId);

            const state = {
                valid: false,
                stream: null,
                objectUrl: null,
                facingMode: 'environment',
                starting: false,
            };

            function setStatus(text, cls = 'text-muted') {
                if (!status) return;
                status.className = 'small mt-2 ' + cls;
                status.textContent = text;
            }

            function clearCapturedFile() {
                state.valid = false;
                if (fileInput) fileInput.value = '';
                if (state.objectUrl) {
                    URL.revokeObjectURL(state.objectUrl);
                    state.objectUrl = null;
                }
                if (preview) {
                    preview.removeAttribute('src');
                    preview.classList.add('d-none');
                }
                if (typeof onChange === 'function') onChange(false);
            }

            function stopStream() {
                if (state.stream) {
                    state.stream.getTracks().forEach((track) => {
                        try {
                            track.stop();
                        } catch (e) {}
                    });
                    state.stream = null;
                }
                if (video) {
                    video.pause();
                    video.srcObject = null;
                    video.classList.add('d-none');
                }
            }

            async function startCamera() {
                if (state.starting || state.valid) return;
                stopStream();

                if (!window.isSecureContext || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                    if (placeholder) {
                        placeholder.classList.remove('d-none');
                        placeholder.innerHTML = '<i class="bi bi-shield-lock fs-3 d-block mb-1 text-warning"></i>Kamera hanya bisa diakses melalui HTTPS atau localhost.';
                    }
                    if (captureBtn) captureBtn.disabled = true;
                    if (retryBtn) retryBtn.classList.remove('d-none');
                    setStatus('Browser memblokir akses kamera pada koneksi non-HTTPS.', 'text-danger fw-semibold');
                    return;
                }

                state.starting = true;
                if (placeholder) {
                    placeholder.classList.remove('d-none');
                    placeholder.innerHTML = '<i class="bi bi-camera fs-3 d-block mb-1"></i>Membuka kamera...';
                }
                if (captureBtn) {
                    captureBtn.classList.remove('d-none');
                    captureBtn.disabled = true;
                }
                if (retakeBtn) retakeBtn.classList.add('d-none');
                if (retryBtn) retryBtn.classList.add('d-none');
                setStatus('Menghubungkan ke kamera perangkat...', 'text-muted');

                try {
                    const stream = await navigator.mediaDevices.getUserMedia({
                        video: {
                            facingMode: {
                                ideal: state.facingMode
                            },
                            width: {
                                ideal: 1280
                            },
                            height: {
                                ideal: 960
                            }
                        },
                        audio: false
                    });
                    state.stream = stream;
                    if (video) {
                        video.srcObject = stream;
                        await video.play();
                        video.classList.remove('d-none');
                    }
                    if (placeholder) placeholder.classList.add('d-none');
                    if (captureBtn) captureBtn.disabled = false;
                    setStatus('Kamera aktif. Arahkan ke unit/serah terima lalu tekan Ambil Foto.', 'text-muted');
                } catch (err) {
                    stopStream();
                    if (placeholder) {
                        placeholder.classList.remove('d-none');
                        placeholder.innerHTML = '<i class="bi bi-camera-video-off fs-3 d-block mb-1 text-danger"></i>Kamera tidak dapat diakses';
                    }
                    if (captureBtn) captureBtn.disabled = true;
                    if (retryBtn) retryBtn.classList.remove('d-none');
                    setStatus('Izin kamera ditolak atau kamera sedang dipakai aplikasi lain. Izinkan kamera lalu klik Buka Kamera.', 'text-danger fw-semibold');
                } finally {
                    state.starting = false;
                }
            }

            function capturePhoto() {
                if (!video || !state.stream || video.videoWidth <= 0 || video.videoHeight <= 0) {
                    setStatus('Kamera belum siap. Tunggu sebentar lalu coba lagi.', 'text-danger fw-semibold');
                    return;
                }

                const maxDim = 1280;
                let w = video.videoWidth;
                let h = video.videoHeight;
                if (w > maxDim || h > maxDim) {
                    if (w >= h) {
                        h = Math.round((h * maxDim) / w);
                        w = maxDim;
                    } else {
                        w = Math.round((w * maxDim) / h);
                        h = maxDim;
                    }
                }

                const canvas = document.createElement('canvas');
                canvas.width = w;
                canvas.height = h;
                const ctx = canvas.getContext('2d');
                ctx.drawImage(video, 0, 0, w, h);

                canvas.toBlob((blob) => {
                    if (!blob || !fileInput) {
                        setStatus('Gagal menangkap gambar dari kamera. Silakan coba lagi.', 'text-danger fw-semibold');
                        return;
                    }

                    const fileName = `bukti_${prefix}_${Date.now()}.jpg`;
                    const file = new File([blob], fileName, {
                        type: 'image/jpeg',
                        lastModified: Date.now()
                    });

                    const dt = new DataTransfer();
                    dt.items.add(file);
                    fileInput.files = dt.files;

                    stopStream();
                    if (placeholder) placeholder.classList.add('d-none');

                    state.objectUrl = URL.createObjectURL(blob);
                    if (preview) {
                        preview.src = state.objectUrl;
                        preview.classList.remove('d-none');
                    }

                    if (captureBtn) captureBtn.classList.add('d-none');
                    if (retakeBtn) retakeBtn.classList.remove('d-none');
                    if (retryBtn) retryBtn.classList.add('d-none');

                    state.valid = true;
                    const kb = Math.max(1, Math.round(blob.size / 1024));
                    setStatus(`\u2714 Foto kamera berhasil diambil (${kb} KB).`, 'text-success fw-semibold');
                    if (typeof onChange === 'function') onChange(true);
                }, 'image/jpeg', 0.88);
            }

            function reset() {
                stopStream();
                clearCapturedFile();
                if (placeholder) {
                    placeholder.classList.remove('d-none');
                    placeholder.innerHTML = '<i class="bi bi-camera fs-3 d-block mb-1"></i>Menyiapkan kamera...';
                }
                if (captureBtn) {
                    captureBtn.classList.remove('d-none');
                    captureBtn.disabled = true;
                }
                if (retakeBtn) retakeBtn.classList.add('d-none');
                if (retryBtn) retryBtn.classList.add('d-none');
                setStatus('');
            }

            captureBtn?.addEventListener('click', capturePhoto);
            retakeBtn?.addEventListener('click', () => {
                clearCapturedFile();
                startCamera();
            });
            retryBtn?.addEventListener('click', () => {
                clearCapturedFile();
                startCamera();
            });
            switchBtn?.addEventListener('click', () => {
                state.facingMode = state.facingMode === 'environment' ? 'user' : 'environment';
                clearCapturedFile();
                startCamera();
            });

            formEl?.addEventListener('submit', (e) => {
                if (!state.valid || !fileInput || !fileInput.files || fileInput.files.length === 0) {
                    e.preventDefault();
                    setStatus('Ambil foto bukti langsung menggunakan kamera terlebih dahulu.', 'text-danger fw-semibold');
                }
            });

            return {
                start: startCamera,
                stop: stopStream,
                reset,
                isValid: () => state.valid && Boolean(fileInput && fileInput.files && fileInput.files.length > 0),
            };
        }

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

        function setupDualPagination({
            rowSelector,
            cardSelector,
            infoId,
            pagingId,
            itemLabel = 'data',
            perPage = 5
        }) {
            const allRows = Array.from(document.querySelectorAll(rowSelector));
            const allCards = Array.from(document.querySelectorAll(cardSelector));
            const infoEl = $(infoId);
            const pagingEl = $(pagingId);
            const totalItems = Math.max(allRows.length, allCards.length);
            if (!totalItems || !infoEl || !pagingEl) return;

            let currentPage = 1;

            function render() {
                const totalPages = Math.max(1, Math.ceil(totalItems / perPage));
                if (currentPage > totalPages) currentPage = totalPages;

                const startIdx = (currentPage - 1) * perPage;
                const endIdx = startIdx + perPage;

                allRows.forEach((tr, idx) => tr.classList.toggle('d-none', idx < startIdx || idx >= endIdx));
                allCards.forEach((card, idx) => card.classList.toggle('d-none', idx < startIdx || idx >= endIdx));

                infoEl.textContent = `Menampilkan ${startIdx + 1}–${Math.min(endIdx, totalItems)} dari ${totalItems} ${itemLabel}`;
                renderPaginationControls(pagingEl, currentPage, totalPages, (page) => {
                    currentPage = page;
                    render();
                });
            }
            render();
        }

        setupDualPagination({
            rowSelector: '#tabelDendaBelumBayar tbody tr.denda-belum-row',
            cardSelector: '#listDendaBelumMobile .denda-belum-card',
            infoId: 'infoDendaBelum',
            pagingId: 'pagingDendaBelum',
            itemLabel: 'denda',
            perPage: 5
        });

        const selPaket = document.getElementById('addPaket');
        const inpDurasi = document.getElementById('addDurasiJam');
        const outTotal = document.getElementById('addTotalOtomatis');
        const infoTarifDt = document.getElementById('addInfoTarifDt');

        function hitungTotalOnsite() {
            if (!selPaket || !inpDurasi || !outTotal) return;
            const opt = selPaket.options[selPaket.selectedIndex];
            const dt1 = parseFloat(opt?.dataset.dt1 || 0);
            const dt3 = parseFloat(opt?.dataset.dt3 || 0);
            const dur = Math.max(1, Math.min(24, parseInt(inpDurasi.value || 1, 10)));

            if (!dt1) {
                outTotal.value = 'Rp 0';
                if (infoTarifDt) infoTarifDt.textContent = '';
                return;
            }

            if (dur === 3 && dt3 > 0) {
                const hemat = Math.max(0, (dt1 * 3) - dt3);
                outTotal.value = rupiah(dt3);
                if (infoTarifDt) {
                    infoTarifDt.textContent = hemat > 0 ?
                        `Paket 3 Jam aktif (Hemat ${rupiah(hemat)} dari harga per jam)` :
                        'Paket 3 Jam aktif';
                }
            } else {
                outTotal.value = rupiah(dt1 * dur);
                if (infoTarifDt) {
                    infoTarifDt.textContent = `${dur} jam × ${rupiah(dt1)}/jam`;
                }
            }
        }
        selPaket?.addEventListener('change', hitungTotalOnsite);
        inpDurasi?.addEventListener('input', hitungTotalOnsite);

        document.querySelectorAll('.btn-open-detail').forEach(btn => {
            btn.addEventListener('click', () => {
                const item = btn.closest('[data-id]');
                document.getElementById('dtlId').textContent = item.dataset.id;
                const stBadge = document.getElementById('dtlBadgeState');
                stBadge.textContent = item.dataset.stateLabel;
                stBadge.className = 'badge px-3 py-2 rounded-pill ' + item.dataset.stateBadge;

                document.getElementById('dtlBadgeLayanan').textContent = item.dataset.layananLabel;
                document.getElementById('dtlHp').textContent = item.dataset.hp;
                document.getElementById('dtlJaminan').textContent = item.dataset.jaminan;
                document.getElementById('dtlAlamat').textContent = item.dataset.alamat;
                document.getElementById('dtlNama').textContent = item.dataset.nama;
                document.getElementById('dtlUnit').textContent = item.dataset.unit;
                document.getElementById('dtlSerial').textContent = item.dataset.serial;
                document.getElementById('dtlStatusBayar').textContent = item.dataset.statusBayar + ' (' + item.dataset.metodeBayar + ')';
                document.getElementById('dtlJamAwal').textContent = item.dataset.jamAwal;
                document.getElementById('dtlJamHabis').textContent = item.dataset.jamHabis;
                document.getElementById('dtlDurasi').textContent = item.dataset.durasi;
                document.getElementById('dtlBiayaSewa').textContent = item.dataset.sewa;
                document.getElementById('dtlOngkir').textContent = item.dataset.ongkir;
                document.getElementById('dtlTotalTagihan').textContent = item.dataset.total;

                const secAlasan = document.getElementById('secAlasanTolak');
                if (item.dataset.alasan) {
                    secAlasan.classList.remove('d-none');
                    document.getElementById('dtlAlasan').textContent = item.dataset.alasan;
                } else {
                    secAlasan.classList.add('d-none');
                }
            });
        });

        const vSt = {
            butuhBukti: false,
            buktiMuat: false
        };

        function cekVerifikasi() {
            const cekBukti = $('vCekBukti');
            const bayar = $('vBayar');
            const bolehCentang = !vSt.butuhBukti || vSt.buktiMuat;
            cekBukti.disabled = !vSt.butuhBukti || !vSt.buktiMuat;
            bayar.disabled = !bolehCentang;
            if (cekBukti.disabled) cekBukti.checked = false;
            if (bayar.disabled) bayar.checked = false;
            $('vSubmit').disabled = !(bayar.checked && (!vSt.butuhBukti || cekBukti.checked));
        }

        function isiVerifikasi(item) {
            const d = item.dataset;
            $('vId').textContent = d.id;
            $('vInputId').value = d.id;
            $('vVia').value = 'manual';
            $('vViaScan').classList.add('d-none');
            $('vNama').textContent = d.nama;
            $('vHp').textContent = d.hp;
            $('vLayanan').textContent = d.layananLabel;
            $('vMetode').textContent = d.metodeBayar;
            $('vPengirim').textContent = d.pengirim || '-';
            $('vBank').textContent = d.bank || '-';
            $('vWaktuBayar').textContent = d.waktuBayar || '-';
            $('vTotal').textContent = d.total;
            $('vJaminan').textContent = d.jaminan;
            $('vTunaiTotal').textContent = d.total;

            vSt.butuhBukti = ['transfer', 'qris'].includes(d.metodeRaw);
            vSt.buktiMuat = false;
            $('vCekBukti').checked = false;
            $('vBayar').checked = false;
            $('vBuktiWrap').classList.toggle('d-none', !vSt.butuhBukti);
            $('vCekBuktiWrap').classList.toggle('d-none', !vSt.butuhBukti);
            $('vTunaiWrap').classList.toggle('d-none', vSt.butuhBukti);
            $('vBayarLabel').textContent = vSt.butuhBukti ?
                'Dana sudah masuk ke rekening / QRIS toko dan nominalnya sesuai tagihan' :
                'Uang tunai sudah diterima sesuai tagihan';

            const img = $('vBuktiImg');
            const status = $('vBuktiStatus');
            img.removeAttribute('src');
            $('vBuktiLink').removeAttribute('href');
            if (vSt.butuhBukti) {
                if (!d.bukti) {
                    status.className = 'small mt-1 text-danger fw-semibold';
                    status.textContent = 'Pelanggan belum mengunggah bukti pembayaran. Pesanan belum bisa diverifikasi.';
                } else {
                    status.className = 'small mt-1 text-muted';
                    status.textContent = 'Memuat bukti pembayaran...';
                    img.onload = () => {
                        vSt.buktiMuat = true;
                        status.className = 'small mt-1 text-success fw-semibold';
                        status.textContent = 'Bukti tampil. Periksa nominal, nama pengirim, dan tanggal. Klik gambar untuk ukuran penuh.';
                        cekVerifikasi();
                    };
                    img.onerror = () => {
                        status.className = 'small mt-1 text-danger fw-semibold';
                        status.textContent = 'Bukti tidak dapat ditampilkan. Tolak pesanan atau minta pelanggan mengunggah ulang.';
                    };
                    $('vBuktiLink').href = d.bukti;
                    img.src = d.bukti;
                }
            }
            cekVerifikasi();
        }
        document.querySelectorAll('.btn-open-verify').forEach(btn => btn.addEventListener('click', () => isiVerifikasi(btn.closest('[data-id]'))));
        ['vBayar', 'vCekBukti'].forEach(id => $(id).addEventListener('change', cekVerifikasi));
        $('modalVerifikasi').addEventListener('hidden.bs.modal', () => $('vBuktiImg').removeAttribute('src'));

        function tampilStatusKode(elStatus, nilai, idTarget) {
            const kode = bersih(nilai);
            if (kode === '') {
                elStatus.className = 'small mt-1 text-muted';
                elStatus.textContent = 'Scan barcode atau ketik kode pesanan dari pelanggan.';
                return false;
            }
            const cocok = kode === idTarget.toUpperCase();
            elStatus.className = 'small mt-1 fw-semibold ' + (cocok ? 'text-success' : 'text-danger');
            elStatus.textContent = cocok ? '\u2714 Kode cocok dengan pesanan ' + idTarget : '\u2716 Kode tidak cocok dengan pesanan ini';
            return cocok;
        }

        const shCamCtrl = setupRealtimeCamera({
            prefix: 'sh',
            formId: 'formSerahkan',
            onChange: () => cekSerahkan()
        });

        function cekSerahkan() {
            const m = $('modalSerahkan');
            const butuhKode = m.dataset.butuhKode === '1';
            const kodeOk = !butuhKode || tampilStatusKode($('shKodeStatus'), $('shKode').value, m.dataset.id);
            const jaminanWrapSembunyi = $('shCekJaminanWrap').classList.contains('d-none');
            const cekOk = $('shCekIdentitas').checked && $('shCekUnit').checked && (jaminanWrapSembunyi || $('shCekJaminan').checked);
            const fotoOk = shCamCtrl.isValid();
            $('shSubmit').disabled = !(kodeOk && cekOk && fotoOk);
        }

        function isiSerahkan(item) {
            const d = item.dataset;
            const m = $('modalSerahkan');
            m.dataset.id = d.id;
            m.dataset.butuhKode = d.butuhKode;
            $('shId').textContent = d.id;
            $('shInputId').value = d.id;
            $('shVia').value = 'manual';
            $('shViaScan').classList.add('d-none');
            $('shNama').textContent = d.nama;
            $('shNama2').textContent = d.nama;
            $('shHp').textContent = d.hp;
            $('shUnit').textContent = d.unit;
            $('shSerial').textContent = d.serial;
            $('shSerial2').textContent = d.serial;
            $('shLayanan').textContent = d.layananLabel;
            $('shAlamat').textContent = d.alamat;
            $('shDurasi').textContent = d.durasi + ' (' + d.jamAwal + ' - ' + d.jamHabis + ')';
            $('shBayar').textContent = d.statusBayar + ' (' + d.metodeBayar + ') ' + d.total;
            $('shJaminan').textContent = d.jaminanJenis || '-';
            m.querySelectorAll('.sh-jenis').forEach(el => {
                el.textContent = d.jaminanJenis ? d.jaminanJenis : 'KTP/SIM';
            });

            $('shKodeWrap').classList.toggle('d-none', d.butuhKode !== '1');
            $('shKode').value = '';
            $('shKode').readOnly = false;
            shCamCtrl.reset();
            ['shCekIdentitas', 'shCekJaminan', 'shCekUnit'].forEach(id => {
                $(id).checked = false;
            });
            const sudahTerima = d.jaminanOk === '1';
            $('shCekJaminanWrap').classList.toggle('d-none', sudahTerima);
            $('shCekJaminan').disabled = sudahTerima;
            $('shNoticeDiantar').classList.toggle('d-none', d.state !== 'diantar');
            cekSerahkan();
        }
        document.querySelectorAll('.btn-open-handover').forEach(btn => btn.addEventListener('click', () => isiSerahkan(btn.closest('[data-id]'))));
        ['shKode', 'shCekIdentitas', 'shCekJaminan', 'shCekUnit'].forEach(id => {
            $(id).addEventListener('input', cekSerahkan);
            $(id).addEventListener('change', cekSerahkan);
        });
        $('shKode').addEventListener('keydown', (e) => {
            if (e.key === 'Enter') e.preventDefault();
        });
        $('modalSerahkan').addEventListener('shown.bs.modal', () => {
            if (!$('shKode').readOnly && $('modalSerahkan').dataset.butuhKode === '1') $('shKode').focus();
            shCamCtrl.start();
        });
        $('modalSerahkan').addEventListener('hidden.bs.modal', () => shCamCtrl.reset());

        const coCamCtrl = setupRealtimeCamera({
            prefix: 'co',
            formId: 'formCheckout',
            onChange: () => cekCheckout()
        });

        function cekCheckout() {
            const m = $('modalCheckout');
            const fotoOk = coCamCtrl.isValid();
            if (m.dataset.isOnsite === '1') {
                $('coSubmit').disabled = !fotoOk;
                return;
            }
            const butuhKode = m.dataset.butuhKode === '1';
            const kodeOk = !butuhKode || tampilStatusKode($('coKodeStatus'), $('coKode').value, m.dataset.id);
            const jaminanWrapSembunyi = $('coCekJaminanWrap').classList.contains('d-none');
            const cekOk = $('coCekUnit').checked && (jaminanWrapSembunyi || $('coCekJaminan').checked);
            $('coSubmit').disabled = !(kodeOk && cekOk && fotoOk);
        }

        function tampilkanEstimasiDenda(d) {
            const lateMinutes = Math.max(0, Math.floor((Date.now() / 1000 - Number(d.kembaliTimestamp)) / 60));
            const graceMinutes = Number(d.toleransiDendaMenit);
            const lateHours = d.layanan === 'ditempat' || lateMinutes <= graceMinutes ?
                0 :
                Math.ceil((lateMinutes - graceMinutes) / 60);
            const rate = Number(d.dendaPerJam);

            if (lateHours === 0 || !Number.isFinite(rate)) {
                $('coFineRow').classList.add('d-none');
                $('coTotalDenda').textContent = '';
                return;
            }

            const total = Math.round(lateHours * rate).toLocaleString('id-ID');
            $('coTotalDenda').textContent = `Rp ${total} (${lateHours} jam)`;
            $('coFineRow').classList.remove('d-none');
        }

        const bdtCamCtrl = setupRealtimeCamera({
            prefix: 'bdt',
            formId: 'formBayarDitempat',
            onChange: (valid) => {
                if ($('bdtSubmit')) $('bdtSubmit').disabled = !valid;
            }
        });

        function isiBayarDitempatModal(item) {
            const d = item.dataset;
            $('bdtId').textContent = d.id;
            $('bdtInputId').value = d.id;
            $('bdtVia').value = 'manual';
            $('bdtNama').textContent = d.nama;
            $('bdtUnit').textContent = d.unit;
            $('bdtDurasi').textContent = d.durasi;
            $('bdtTotal').textContent = d.total;
            $('bdtKondisi').value = 'baik';
            bdtCamCtrl.reset();
        }
        $('modalBayarDitempat').addEventListener('shown.bs.modal', () => bdtCamCtrl.start());
        $('modalBayarDitempat').addEventListener('hidden.bs.modal', () => bdtCamCtrl.reset());

        function isiCheckout(item) {
            const d = item.dataset;
            const m = $('modalCheckout');
            const isOnsite = d.layanan === 'ditempat';
            m.dataset.id = d.id;
            m.dataset.butuhKode = d.butuhKode;
            m.dataset.isOnsite = isOnsite ? '1' : '0';

            $('coTitleText').textContent = isOnsite ? 'Check-Out Sewa Di Tempat' : 'Terima Unit Kembali';
            $('coSubtitleText').textContent = isOnsite ?
                'Ambil foto bukti kondisi unit dengan kamera, lalu selesaikan sesi bermain di tempat.' :
                'Cocokkan pelanggan dengan pesanan, ambil foto bukti unit dengan kamera, lalu centang.';

            $('coId').textContent = d.id;
            $('coInputId').value = d.id;
            $('coVia').value = 'manual';
            $('coViaScan').classList.add('d-none');
            $('coNama').textContent = d.nama;
            $('coHp').textContent = d.hp || '-';
            $('coUnit').textContent = d.unit;
            $('coSerial').textContent = d.serial;
            $('coRencana').textContent = d.jamHabis;
            $('coKondisi').value = 'baik';
            coCamCtrl.reset();

            $('coBayarRow').classList.toggle('d-none', !isOnsite);
            $('coStatusBayarText').textContent = d.statusBayar + ' (' + d.total + ')';
            $('coOnsiteLunasInfo').classList.toggle('d-none', !isOnsite);
            $('coCekWajibWrap').classList.toggle('d-none', isOnsite);
            $('coDendaExtraWrap').classList.toggle('d-none', isOnsite);

            $('coJenisJaminan').textContent = d.jaminanJenis || 'KTP/SIM';
            $('coKodeWrap').classList.toggle('d-none', isOnsite || d.butuhKode !== '1');
            $('coKode').value = '';
            $('coKode').readOnly = false;
            $('coCekUnit').checked = isOnsite;
            $('coCekJaminan').checked = false;
            $('coCekDenda').checked = false;
            tampilkanEstimasiDenda(d);
            const adaJaminan = !isOnsite && d.jaminanOk === '1';
            $('coCekJaminanWrap').classList.toggle('d-none', !adaJaminan);
            $('coCekJaminan').disabled = !adaJaminan;
            cekCheckout();
        }
        $('modalCheckout').addEventListener('hidden.bs.modal', () => coCamCtrl.reset());

        document.querySelectorAll('.btn-open-checkout').forEach(btn => {
            btn.addEventListener('click', () => {
                const item = btn.closest('[data-id]');
                const d = item.dataset;
                if (d.layanan === 'ditempat' && d.statusBayarRaw !== 'lunas') {
                    isiBayarDitempatModal(item);
                    bootstrap.Modal.getOrCreateInstance($('modalBayarDitempat')).show();
                } else {
                    isiCheckout(item);
                    bootstrap.Modal.getOrCreateInstance($('modalCheckout')).show();
                }
            });
        });

        ['coKode', 'coCekUnit', 'coCekJaminan'].forEach(id => {
            $(id).addEventListener('input', cekCheckout);
            $(id).addEventListener('change', cekCheckout);
        });
        $('coKode').addEventListener('keydown', (e) => {
            if (e.key === 'Enter') e.preventDefault();
        });
        $('modalCheckout').addEventListener('shown.bs.modal', () => {
            if ($('modalCheckout').dataset.isOnsite !== '1' && !$('coKode').readOnly && $('modalCheckout').dataset.butuhKode === '1') {
                $('coKode').focus();
            }
            coCamCtrl.start();
        });

        $('vBtnTolak')?.addEventListener('click', () => {
            $('rjId').textContent = $('vInputId').value;
            $('rjInputId').value = $('vInputId').value;
            $('rjNama').textContent = $('vNama').textContent;
            $('rjAlasan').value = '';
        });

        document.querySelectorAll('.btn-open-advance').forEach(btn => {
            btn.addEventListener('click', () => {
                const item = btn.closest('[data-id]');
                const d = item.dataset;
                const mode = btn.dataset.mode || 'otw';
                const kodePendek = btn.dataset.kode || d.id;

                $('advInputId').value = d.id;
                $('advNama').textContent = d.nama;
                $('advUnit').textContent = d.unit;
                $('advAlamat').textContent = d.alamat;

                if (mode === 'sampai') {
                    $('advTitle').innerHTML = '<i class="bi bi-geo-alt text-primary me-2"></i>Konfirmasi Sampai <span class="text-primary">' + kodePendek + '</span>';
                    $('advSubtitle').textContent = 'Catat kedatangan unit di alamat pelanggan.';
                    $('advPesan').innerHTML = 'Catat bahwa unit untuk pesanan <strong>' + kodePendek + '</strong> sudah tiba di alamat pelanggan?';
                    $('advSubmit').innerHTML = '<i class="bi bi-check2-circle me-1"></i> Ya, Sudah Sampai';
                } else {
                    $('advTitle').innerHTML = '<i class="bi bi-truck text-primary me-2"></i>Berangkat Mengantar <span class="text-primary">' + kodePendek + '</span>';
                    $('advSubtitle').textContent = 'Konfirmasi keberangkatan kurir untuk pesanan delivery.';
                    $('advPesan').innerHTML = 'Berangkat mengantar pesanan <strong>' + kodePendek + '</strong> sekarang? Pelanggan akan melihat status <strong>Otw Kurir</strong>.';
                    $('advSubmit').innerHTML = '<i class="bi bi-truck me-1"></i> Ya, OTW Antar';
                }
            });
        });

        function toggleChild(tr, paksaBuka) {
            if (!tr) return;
            const anak = $('pel-' + tr.dataset.id);
            if (!anak) return;
            const buka = typeof paksaBuka === 'boolean' ? paksaBuka : anak.hidden;
            anak.hidden = !buka;
            tr.classList.toggle('baris-terbuka', buka);
            const tombolExpand = tr.querySelector('.btn-expand');
            if (tombolExpand) tombolExpand.setAttribute('aria-expanded', String(buka));
        }

        function toggleMobileCard(card, paksaBuka) {
            if (!card) return;
            const anak = $('mob-pel-' + card.dataset.id);
            if (!anak) return;
            const buka = typeof paksaBuka === 'boolean' ? paksaBuka : anak.hidden;
            anak.hidden = !buka;
            card.classList.toggle('baris-terbuka', buka);
            const tombolExpand = card.querySelector('.btn-expand');
            if (tombolExpand) tombolExpand.setAttribute('aria-expanded', String(buka));
        }

        const tabelPenyewaan = $('tabelPenyewaan');
        if (tabelPenyewaan) {
            tabelPenyewaan.addEventListener('click', (e) => {
                if (e.target.closest('a, form, input, select, textarea, label, button:not(.btn-expand)')) return;
                const tr = e.target.closest('tr[data-id]');
                if (tr) toggleChild(tr);
            });
        }

        const listPenyewaanMobile = $('listPenyewaanMobile');
        if (listPenyewaanMobile) {
            listPenyewaanMobile.addEventListener('click', (e) => {
                if (e.target.closest('a, form, input, select, textarea, label, button:not(.btn-expand)')) return;
                const card = e.target.closest('.penyewaan-mobile-card[data-id]');
                if (card) toggleMobileCard(card);
            });
        }

        const penyewaanRows = Array.from(document.querySelectorAll('#tabelPenyewaan tbody tr[data-id]'));
        const penyewaanCards = Array.from(document.querySelectorAll('#listPenyewaanMobile .penyewaan-mobile-card[data-id]'));
        const infoPenyewaan = $('infoPenyewaan');
        const pagingPenyewaan = $('pagingPenyewaan');
        const PENYEWAAN_PER_PAGE = 5;
        let penyewaanPage = 1;

        function renderPenyewaanPagination() {
            const totalItems = Math.max(penyewaanRows.length, penyewaanCards.length);
            if (!totalItems || !infoPenyewaan || !pagingPenyewaan) return;
            const totalPages = Math.max(1, Math.ceil(totalItems / PENYEWAAN_PER_PAGE));
            if (penyewaanPage > totalPages) penyewaanPage = totalPages;

            const startIdx = (penyewaanPage - 1) * PENYEWAAN_PER_PAGE;
            const endIdx = startIdx + PENYEWAAN_PER_PAGE;

            penyewaanRows.forEach((tr, idx) => {
                const visible = idx >= startIdx && idx < endIdx;
                tr.classList.toggle('d-none', !visible);
                if (!visible) toggleChild(tr, false);
            });

            penyewaanCards.forEach((card, idx) => {
                const visible = idx >= startIdx && idx < endIdx;
                card.classList.toggle('d-none', !visible);
                if (!visible) toggleMobileCard(card, false);
            });

            infoPenyewaan.textContent = `Menampilkan ${startIdx + 1}–${Math.min(endIdx, totalItems)} dari ${totalItems} transaksi`;
            renderPaginationControls(pagingPenyewaan, penyewaanPage, totalPages, (page) => {
                penyewaanPage = page;
                renderPenyewaanPagination();
            });
        }

        function pindahKeHalamanPesanan(idx) {
            if (idx === -1) return;
            penyewaanPage = Math.floor(idx / PENYEWAAN_PER_PAGE) + 1;
            renderPenyewaanPagination();
        }

        renderPenyewaanPagination();

        function tandaiScan(item) {
            const st = item.dataset.state;
            const id = item.dataset.id;
            if (['siap', 'sampai', 'diantar'].includes(st) && !item.querySelector('.btn-open-handover')) return;
            if (st === 'menunggu') {
                $('vVia').value = 'scan';
                $('vViaScan').classList.remove('d-none');
            } else if (['siap', 'sampai', 'diantar'].includes(st)) {
                $('shVia').value = 'scan';
                $('shViaScan').classList.remove('d-none');
                $('shKode').value = id;
                $('shKode').readOnly = true;
                cekSerahkan();
            } else if (['aktif', 'habis', 'terlambat'].includes(st)) {
                if (item.dataset.layanan === 'ditempat' && item.dataset.statusBayarRaw !== 'lunas') {
                    $('bdtVia').value = 'scan';
                } else {
                    $('coVia').value = 'scan';
                    $('coViaScan').classList.remove('d-none');
                    $('coKode').value = id;
                    $('coKode').readOnly = true;
                    cekCheckout();
                }
            }
        }

        function bukaPesanan(kodeMentah) {
            const kode = bersih(kodeMentah);
            if (!POLA_KODE.test(kode)) {
                $('scanPesan').className = 'small mt-2 text-danger fw-semibold';
                $('scanPesan').textContent = 'Kode tidak dikenali: ' + String(kodeMentah).slice(0, 40);
                return false;
            }
            const isMobile = window.innerWidth < 768;
            const daftarItem = isMobile && penyewaanCards.length ? penyewaanCards : penyewaanRows;
            const idx = daftarItem.findIndex(t => t.dataset.id.toUpperCase() === kode);
            if (idx === -1) {
                if (new URLSearchParams(location.search).get('scan') !== kode) {
                    const u = new URL(location.href);
                    u.search = '';
                    u.searchParams.set('branch_id', String(BRANCH_ID));
                    u.searchParams.set('q', kode);
                    u.searchParams.set('scan', kode);
                    location.href = u.toString();
                }
                return false;
            }

            const targetItem = daftarItem[idx];
            const buka = () => {
                pindahKeHalamanPesanan(idx);
                targetItem.scrollIntoView({
                    block: 'center',
                    behavior: 'smooth'
                });
                if (isMobile) {
                    targetItem.classList.add('border-warning', 'bg-warning-subtle');
                    setTimeout(() => targetItem.classList.remove('border-warning', 'bg-warning-subtle'), 4000);
                    toggleMobileCard(targetItem, true);
                } else {
                    targetItem.classList.add('table-warning');
                    setTimeout(() => targetItem.classList.remove('table-warning'), 4000);
                    toggleChild(targetItem, true);
                }
                const st = targetItem.dataset.state;
                const tombol =
                    st === 'menunggu' ? targetItem.querySelector('.btn-open-verify') : ['siap', 'sampai', 'diantar'].includes(st) ? targetItem.querySelector('.btn-open-handover') : ['aktif', 'habis', 'terlambat'].includes(st) ? targetItem.querySelector('.btn-open-checkout') :
                    targetItem.querySelector('.btn-open-detail');
                const tujuan = tombol || targetItem.querySelector('.btn-open-detail');
                if (!tujuan) return;
                tujuan.click();
                tandaiScan(targetItem);
            };
            const scanEl = $('modalScan');
            if (scanEl.classList.contains('show')) {
                scanEl.addEventListener('hidden.bs.modal', buka, {
                    once: true
                });
                bootstrap.Modal.getInstance(scanEl).hide();
            } else {
                document.querySelectorAll('.modal.show').forEach(m => bootstrap.Modal.getInstance(m)?.hide());
                setTimeout(buka, 250);
            }
            return true;
        }

        let pemindai = null;
        let sedangMemproses = false;

        function pesanScan(teks, kelas) {
            $('scanPesan').className = 'small mt-2 ' + (kelas || 'text-muted');
            $('scanPesan').textContent = teks;
        }
        async function mulaiKamera() {
            const info = $('scanKamera');
            if (!window.Html5Qrcode) {
                info.textContent = 'Pemindai kamera gagal dimuat. Pakai kolom kode di bawah.';
                return;
            }
            if (!window.isSecureContext || !navigator.mediaDevices) {
                info.textContent = 'Kamera hanya bisa dipakai lewat HTTPS atau localhost. Pakai kolom kode di bawah.';
                return;
            }
            try {
                pemindai = new Html5Qrcode('scanReader', {
                    formatsToSupport: [Html5QrcodeSupportedFormats.QR_CODE, Html5QrcodeSupportedFormats.CODE_128],
                    useBarCodeDetectorIfSupported: true,
                    verbose: false,
                });
                await pemindai.start({
                        facingMode: 'environment'
                    }, {
                        fps: 10,
                        qrbox: (w, h) => ({
                            width: Math.floor(w * 0.85),
                            height: Math.floor(Math.min(h, w) * 0.6)
                        })
                    },
                    (teks) => {
                        if (sedangMemproses) return;
                        sedangMemproses = true;
                        hentikanKamera().finally(() => {
                            bukaPesanan(teks);
                            sedangMemproses = false;
                        });
                    },
                    () => {}
                );
                info.textContent = 'Kamera aktif. Arahkan ke QR/barcode pesanan.';
            } catch (err) {
                info.textContent = 'Kamera tidak bisa dibuka (' + (err && err.message ? err.message : err) + '). Pakai kolom kode di bawah.';
                pemindai = null;
            }
        }
        async function hentikanKamera() {
            if (!pemindai) return;
            const p = pemindai;
            pemindai = null;
            try {
                await p.stop();
            } catch (e) {}
            try {
                p.clear();
            } catch (e) {}
        }
        $('modalScan').addEventListener('shown.bs.modal', () => {
            pesanScan('');
            $('scanInput').value = '';
            if (window.matchMedia('(pointer: fine)').matches) $('scanInput').focus();
            mulaiKamera();
        });
        $('modalScan').addEventListener('hidden.bs.modal', hentikanKamera);
        $('scanCari').addEventListener('click', () => bukaPesanan($('scanInput').value));
        $('scanInput').addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                bukaPesanan($('scanInput').value);
            }
        });

        let bufferScan = '';
        let waktuTerakhir = 0;
        document.addEventListener('keydown', (e) => {
            const t = e.target;
            if (t && (['INPUT', 'TEXTAREA', 'SELECT'].includes(t.tagName) || t.isContentEditable)) return;
            if (e.ctrlKey || e.altKey || e.metaKey) return;
            if (document.querySelector('.modal.show')) return;
            const now = Date.now();
            if (now - waktuTerakhir > 80) bufferScan = '';
            waktuTerakhir = now;
            if (e.key === 'Enter') {
                const kode = bersih(bufferScan);
                bufferScan = '';
                if (POLA_KODE.test(kode)) {
                    e.preventDefault();
                    bukaPesanan(kode);
                }
                return;
            }
            if (e.key.length === 1) bufferScan += e.key;
        }, true);

        const kodeDariUrl = bersih(new URLSearchParams(location.search).get('scan'));
        if (POLA_KODE.test(kodeDariUrl)) setTimeout(() => bukaPesanan(kodeDariUrl), 300);
        if (new URLSearchParams(location.search).get('open_scanner') === '1') {
            setTimeout(() => bootstrap.Modal.getOrCreateInstance($('modalScan')).show(), 150);
        }

        function updateCountdowns() {
            const nowSec = Math.floor(Date.now() / 1000);
            document.querySelectorAll('.live-countdown').forEach(el => {
                const endSec = parseInt(el.dataset.end || 0, 10);
                let diff = endSec - nowSec;
                const late = diff < 0;
                diff = Math.abs(diff);

                const h = String(Math.floor(diff / 3600)).padStart(2, '0');
                const m = String(Math.floor((diff % 3600) / 60)).padStart(2, '0');
                const s = String(diff % 60).padStart(2, '0');

                el.textContent = (late ? '- ' : '') + `${h}:${m}:${s}`;
                if (late) el.classList.replace('text-dark', 'text-danger');
            });
        }
        updateCountdowns();
        setInterval(updateCountdowns, 1000);
    });
</script>

<?php admin_page_footer(); ?>