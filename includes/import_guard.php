<?php
// includes/import_guard.php
require_once __DIR__ . '/scope_wilayah.php';

function resolveTargetWilayahImport(PDO $pdo): int {
    $wilayahId = resolveWilayahAktifId($pdo);
    $info = ambilInfoWilayah($pdo, $wilayahId);
    if (!$info) {
        throw new RuntimeException('Wilayah target tidak valid.');
    }
    return (int) $info['id'];
}

function catatBatchImport(
    PDO $pdo,
    int $wilayahId,
    string $jenisFile,
    string $namaFile,
    int $jumlahBaris,
    ?string $diimportOleh = null
): int {
    $stmt = $pdo->prepare("
        INSERT INTO import_batches (wilayah_id, jenis_file, nama_file, jumlah_baris, diimport_oleh)
        VALUES (:wid, :jenis, :nama, :jml, :oleh)
    ");
    $stmt->execute([
        ':wid'   => $wilayahId,
        ':jenis' => $jenisFile,
        ':nama'  => $namaFile,
        ':jml'   => max(0, $jumlahBaris),
        ':oleh'  => $diimportOleh,
    ]);

    $pdo->prepare("UPDATE wilayah SET status_import = 'aktif' WHERE id = ?")
        ->execute([$wilayahId]);

    return (int) $pdo->lastInsertId();
}