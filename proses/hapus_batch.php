<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require dirname(__DIR__) . '/config/database.php';

$scopePath = dirname(__DIR__) . '/includes/scope_wilayah.php';
if (is_file($scopePath)) {
    require_once $scopePath;
}

function kembali(string $status, string $pesan): never
{
    header(
        'Location: ../import.php?status=' . urlencode($status) .
        '&pesan=' . urlencode($pesan)
    );
    exit;
}

if (!isset($_SESSION['user_login']) || !is_array($_SESSION['user_login'])) {
    header('Location: ../login.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    kembali('gagal', 'Metode permintaan tidak valid.');
}

$batchId = isset($_POST['batch_id']) ? (int) $_POST['batch_id'] : 0;
if ($batchId <= 0) {
    kembali('gagal', 'ID riwayat impor tidak valid.');
}

$sessionWilayah = $_SESSION['user_login']['wilayah_id'] ?? null;
if (is_numeric($sessionWilayah) && (int) $sessionWilayah >= 1 && (int) $sessionWilayah <= 7) {
    $wilayahAktifId = (int) $sessionWilayah;
} elseif (function_exists('resolveWilayahAktifId')) {
    $wilayahAktifId = (int) resolveWilayahAktifId($pdo);
} else {
    $wilayahAktifId = 2;
}
$lintasWilayah = function_exists('userBisaLintasWilayah') ? userBisaLintasWilayah() : false;

try {
    $kolBatch = $pdo->query("SHOW COLUMNS FROM import_batches")->fetchAll(PDO::FETCH_COLUMN);
    $adaKolWilayah = in_array('wilayah_id', $kolBatch, true);

    if ($adaKolWilayah) {
        $cek = $pdo->prepare("SELECT nama_file, wilayah_id FROM import_batches WHERE id = ?");
    } else {
        $cek = $pdo->prepare("SELECT nama_file, NULL AS wilayah_id FROM import_batches WHERE id = ?");
    }
    $cek->execute([$batchId]);
    $batch = $cek->fetch(PDO::FETCH_ASSOC);

    if (!$batch) {
        kembali('gagal', 'Data riwayat impor tidak ditemukan atau sudah dihapus.');
    }

    $batchWilayahId = isset($batch['wilayah_id']) && is_numeric($batch['wilayah_id'])
        ? (int) $batch['wilayah_id']
        : $wilayahAktifId;

    if ($adaKolWilayah && !$lintasWilayah && $batchWilayahId !== $wilayahAktifId) {
        kembali('gagal', 'Batch impor ini bukan milik wilayah aktif Anda.');
    }

    $pdo->beginTransaction();

    $kolSap = $pdo->query("SHOW COLUMNS FROM sap_records")->fetchAll(PDO::FETCH_COLUMN);
    $adaSapWilayah = in_array('wilayah_id', $kolSap, true);

    if ($adaSapWilayah && !$lintasWilayah) {
        $delSap = $pdo->prepare("DELETE FROM sap_records WHERE import_batch_id = ? AND wilayah_id = ?");
        $delSap->execute([$batchId, $wilayahAktifId]);
    } else {
        $delSap = $pdo->prepare("DELETE FROM sap_records WHERE import_batch_id = ?");
        $delSap->execute([$batchId]);
    }
    $jumlahDihapus = $delSap->rowCount();

    $pdo->exec("
        DELETE a FROM activities a
        LEFT JOIN sap_records sr ON sr.activity_id = a.id
        WHERE sr.id IS NULL
    ");

    $pdo->exec("
        UPDATE activities a
        INNER JOIN (
            SELECT activity_id, MAX(tanggal_realisasi) AS max_tgl
            FROM sap_records
            WHERE tanggal_realisasi IS NOT NULL
            GROUP BY activity_id
        ) s ON s.activity_id = a.id
        SET a.tanggal_realisasi = s.max_tgl
    ");

    if ($adaKolWilayah && !$lintasWilayah) {
        $delBatch = $pdo->prepare("DELETE FROM import_batches WHERE id = ? AND wilayah_id = ?");
        $delBatch->execute([$batchId, $wilayahAktifId]);
    } else {
        $delBatch = $pdo->prepare("DELETE FROM import_batches WHERE id = ?");
        $delBatch->execute([$batchId]);
    }

    if ($batchWilayahId >= 1 && $batchWilayahId <= 7) {
        $cekSisa = $pdo->prepare("
            SELECT
                (SELECT COUNT(*) FROM activities WHERE wilayah_id = :w1) +
                (SELECT COUNT(*) FROM sap_records WHERE wilayah_id = :w2) +
                (SELECT COUNT(*) FROM import_batches WHERE wilayah_id = :w3)
        ");
        $cekSisa->execute([
            ':w1' => $batchWilayahId,
            ':w2' => $batchWilayahId,
            ':w3' => $batchWilayahId,
        ]);
        $totalSisa = (int) $cekSisa->fetchColumn();
        $statusBaru = $totalSisa > 0 ? 'aktif' : 'kosong';

        $pdo->prepare("UPDATE wilayah SET status_import = ? WHERE id = ?")
            ->execute([$statusBaru, $batchWilayahId]);
    }

    $pdo->commit();

    kembali(
        'berhasil',
        'Riwayat impor "' . $batch['nama_file'] . '" berhasil dihapus (' .
        number_format($jumlahDihapus, 0, ',', '.') . ' baris data SAP dibersihkan).'
    );
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Gagal menghapus batch impor: ' . $e->getMessage());
    kembali('gagal', 'Gagal menghapus data impor: ' . $e->getMessage());
}