<?php
require dirname(__DIR__) . '/config/database.php';

function kembali(string $status, string $pesan): never
{
    header(
        'Location: ../import.php?status=' . urlencode($status) .
        '&pesan=' . urlencode($pesan)
    );
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    kembali('gagal', 'Metode permintaan tidak valid.');
}

$batchId = isset($_POST['batch_id']) ? (int) $_POST['batch_id'] : 0;
if ($batchId <= 0) {
    kembali('gagal', 'ID riwayat impor tidak valid.');
}

try {
    $cek = $pdo->prepare("SELECT nama_file FROM import_batches WHERE id = ?");
    $cek->execute([$batchId]);
    $batch = $cek->fetch(PDO::FETCH_ASSOC);

    if (!$batch) {
        kembali('gagal', 'Data riwayat impor tidak ditemukan atau sudah dihapus.');
    }

    $pdo->beginTransaction();

    $delSap = $pdo->prepare("DELETE FROM sap_records WHERE import_batch_id = ?");
    $delSap->execute([$batchId]);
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

    $delBatch = $pdo->prepare("DELETE FROM import_batches WHERE id = ?");
    $delBatch->execute([$batchId]);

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