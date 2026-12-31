<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require dirname(__DIR__) . '/config/database.php';
require dirname(__DIR__) . '/vendor/autoload.php';

$scopePath = dirname(__DIR__) . '/includes/scope_wilayah.php';
if (is_file($scopePath)) {
    require_once $scopePath;
}

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

function kembali(string $status, string $pesan): never
{
    header(
        'Location: ../import.php?status=' . urlencode($status) .
        '&pesan=' . urlencode($pesan)
    );
    exit;
}

function teks(mixed $nilai): string
{
    if ($nilai === null) {
        return '';
    }

    return trim((string) $nilai);
}

function normalHeader(string $nilai): string
{
    return strtolower(
        (string) preg_replace('/[^a-zA-Z0-9]/', '', $nilai)
    );
}

function tanggalSAP(mixed $nilai): ?string
{
    if ($nilai === null) {
        return null;
    }

    if (is_numeric($nilai)) {
        $num = (float) $nilai;
        if ($num > 20000 && $num < 80000) {
            return ExcelDate::excelToDateTimeObject($num)->format('Y-m-d');
        }
    }

    $str = trim((string) $nilai);
    if ($str === '' || $str === '-' || $str === '0000-00-00') {
        return null;
    }

    foreach (['d/m/Y', 'd-m-Y', 'Y-m-d', 'm/d/Y', 'd.m.Y', 'Y/m/d'] as $format) {
        $tanggal = DateTime::createFromFormat('!' . $format, $str);
        $errors = DateTime::getLastErrors();

        if (
            $tanggal !== false &&
            ($errors === false ||
                ($errors['warning_count'] === 0 &&
                 $errors['error_count'] === 0)) &&
            $tanggal->format($format) === $str
        ) {
            return $tanggal->format('Y-m-d');
        }
    }

    $ts = strtotime($str);
    if ($ts !== false) {
        return date('Y-m-d', $ts);
    }

    throw new RuntimeException(
        "Format tanggal tidak dikenali: {$str}"
    );
}

function angkaSAP(mixed $nilai): ?string
{
    if ($nilai === null) {
        return null;
    }

    if (is_int($nilai) || is_float($nilai)) {
        return (string) $nilai;
    }

    $str = trim((string) $nilai);
    if ($str === '' || $str === '-') {
        return null;
    }

    $str = str_replace(["\xc2\xa0", ' '], '', $str);

    if (str_contains($str, ',') && str_contains($str, '.')) {
        if (strrpos($str, ',') > strrpos($str, '.')) {
            $str = str_replace('.', '', $str);
            $str = str_replace(',', '.', $str);
        } else {
            $str = str_replace(',', '', $str);
        }
    } elseif (str_contains($str, ',')) {
        $str = str_replace(',', '.', $str);
    }

    if (!is_numeric($str)) {
        throw new RuntimeException(
            "Nilai angka tidak valid: {$str}"
        );
    }

    return $str;
}

function desimalKanonik(?string $nilai): string
{
    if ($nilai === null || $nilai === '') {
        return '';
    }

    $angka = number_format((float) $nilai, 10, '.', '');
    return rtrim(rtrim($angka, '0'), '.') ?: '0';
}

if (!isset($_SESSION['user_login']) || !is_array($_SESSION['user_login'])) {
    header('Location: ../login.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    kembali('gagal', 'Metode permintaan tidak valid.');
}

if (
    !isset($_FILES['file_excel']) ||
    $_FILES['file_excel']['error'] !== UPLOAD_ERR_OK
) {
    kembali('gagal', 'File gagal diunggah. Periksa ukuran dan pilih file kembali.');
}

$file = $_FILES['file_excel'];

if ($file['size'] <= 0 || $file['size'] > 20 * 1024 * 1024) {
    kembali('gagal', 'Ukuran file harus lebih dari 0 dan maksimal 20 MB.');
}

$namaAsli = basename($file['name']);
$ekstensi = strtolower(pathinfo($namaAsli, PATHINFO_EXTENSION));

if (!in_array($ekstensi, ['xlsx', 'xls', 'csv'], true)) {
    kembali('gagal', 'Format file harus XLSX, XLS, atau CSV.');
}

$sessionWilayah = $_SESSION['user_login']['wilayah_id'] ?? null;
if (is_numeric($sessionWilayah) && (int) $sessionWilayah >= 1 && (int) $sessionWilayah <= 7) {
    $wilayahId = (int) $sessionWilayah;
} elseif (function_exists('resolveWilayahAktifId')) {
    $wilayahId = (int) resolveWilayahAktifId($pdo);
} else {
    $wilayahId = 2;
}
if ($wilayahId < 1 || $wilayahId > 7) {
    $wilayahId = 2;
}

$infoWilayah = function_exists('ambilInfoWilayah') ? ambilInfoWilayah($pdo, $wilayahId) : null;
$kodeWilayahTarget = $infoWilayah['kode'] ?? ('AW' . str_pad((string) $wilayahId, 2, '0', STR_PAD_LEFT));

$fileHash = hash_file('sha256', $file['tmp_name']);
if ($fileHash === false) {
    kembali('gagal', 'Gagal menghitung hash file.');
}

$cekBatchSama = $pdo->prepare("
    SELECT id, tanggal_impor
    FROM import_batches
    WHERE file_hash = ?
      AND wilayah_id = ?
      AND status IN ('berhasil', 'diproses')
    ORDER BY id DESC
    LIMIT 1
");
$cekBatchSama->execute([$fileHash, $wilayahId]);
$batchSama = $cekBatchSama->fetch();

if ($batchSama) {
    kembali(
        'gagal',
        "File yang sama persis sudah pernah diimpor untuk {$kodeWilayahTarget} (Batch #{$batchSama['id']} pada {$batchSama['tanggal_impor']}). Impor dibatalkan agar tidak duplikat."
    );
}

$batchId = null;

try {
    @set_time_limit(300);

    $stmt = $pdo->prepare("
        INSERT INTO import_batches
            (wilayah_id, nama_file, file_hash, jumlah_baris, status, catatan)
        VALUES (?, ?, ?, 0, 'diproses', ?)
    ");
    $stmt->execute([
        $wilayahId,
        $namaAsli,
        $fileHash,
        "Impor {$kodeWilayahTarget} sedang diproses."
    ]);
    $batchId = (int) $pdo->lastInsertId();

    $reader = IOFactory::createReaderForFile($file['tmp_name']);
    $reader->setReadDataOnly(true);
    $spreadsheet = $reader->load($file['tmp_name']);
    $sheet = $spreadsheet->getActiveSheet();

    $semuaBarisSheet = $sheet->toArray(null, false, false, false);
    if (empty($semuaBarisSheet)) {
        throw new RuntimeException('File Excel kosong.');
    }

    $headerRow = $semuaBarisSheet[0] ?? [];
    $headerIndex = [];

    foreach ($headerRow as $i => $header) {
        $key = normalHeader(teks($header));
        if ($key !== '') {
            $headerIndex[$key] = $i;
        }
    }

    $kolom = [
        'wilayah' => ['wilayah'],
        'lokasi' => ['lokasi'],
        'status_tanaman' => ['statustanaman'],
        'deskripsi' => ['deskripsi'],
        'kode_bahan' => ['kodebahanalatlainlain', 'kodebahanalat'],
        'tanggal_realisasi' => ['tanggalrealisasi'],
        'luas_aktif' => ['luasaktif'],
        'luas_hasil' => ['luashasil'],
        'kode_aktivitas' => ['kodeaktifitas', 'kodeaktivitas'],
        'grp_lvl_03' => ['grplvl03', 'desclvl03'],
        'grp_lvl_04' => ['grplvl04'],
        'deskripsi_bahan' => ['deskripsibahanalatlainlain', 'deskripsibahanalat'],
        'hasil_efektif' => ['hasilefektif'],
        'index_biaya_hasil' => [
            'indexbiayahasileffectif',
            'indexbiayahasilefektif'
        ],
        'index_resource_qty' => [
            'indexresourceqtyhasileffektif',
            'indexresourceqtyhasilefektif'
        ],
        'luas' => ['luas'],
        'resource_bahan_alat' => ['resourcebahanalat'],
        'resource_uom' => ['resourcebahanalatuom']
    ];

    $kolomOpsional = [
        'grp_lvl_03',
        'grp_lvl_04',
        'index_biaya_hasil',
        'index_resource_qty',
    ];

    $posisi = [];

    foreach ($kolom as $namaKolom => $alias) {
        foreach ($alias as $calon) {
            if (isset($headerIndex[$calon])) {
                $posisi[$namaKolom] = $headerIndex[$calon];
                break;
            }
        }

        if (!isset($posisi[$namaKolom]) && !in_array($namaKolom, $kolomOpsional, true)) {
            throw new RuntimeException(
                "Kolom wajib tidak ditemukan: {$namaKolom}. " .
                'Periksa nama header pada baris pertama Excel.'
            );
        }
    }

    $data = [];
    $jumlahSumber = 0;
    $tanggalValid = [];
    $fileHashTotals = [];

    foreach ($semuaBarisSheet as $idxRow => $barisArr) {
        if ($idxRow === 0) {
            continue;
        }
        $nomorBarisExcel = $idxRow + 1;

        $record = [];
        $semuaKosong = true;

        foreach ($kolom as $namaKolom => $_) {
            $colIdx = $posisi[$namaKolom] ?? null;
            $nilai = ($colIdx !== null) ? ($barisArr[$colIdx] ?? null) : null;
            if ($nilai !== null && trim((string) $nilai) !== '') {
                $semuaKosong = false;
            }
            $record[$namaKolom] = $nilai;
        }

        if ($semuaKosong) {
            continue;
        }

        if (
            trim((string) ($record['wilayah'] ?? '')) === '' &&
            trim((string) ($record['lokasi'] ?? '')) === '' &&
            trim((string) ($record['kode_aktivitas'] ?? '')) === ''
        ) {
            continue;
        }

        $jumlahSumber++;

        $record['wilayah'] = teks($record['wilayah']);
        $record['lokasi'] = teks($record['lokasi']);
        $record['status_tanaman'] = teks($record['status_tanaman']);
        $record['deskripsi'] = mb_substr(teks($record['deskripsi']), 0, 255);
        $record['kode_bahan'] = teks($record['kode_bahan']);
        $record['kode_aktivitas'] = teks($record['kode_aktivitas']);
        $record['grp_lvl_03'] = teks($record['grp_lvl_03']);
        $record['grp_lvl_04'] = teks($record['grp_lvl_04']);
        $record['deskripsi_bahan'] = mb_substr(teks($record['deskripsi_bahan']), 0, 255);
        $record['resource_bahan_alat'] = mb_substr(teks($record['resource_bahan_alat']), 0, 255);
        $record['resource_uom'] = mb_substr(teks($record['resource_uom']), 0, 50);

        if (
            $record['wilayah'] === '' ||
            $record['lokasi'] === '' ||
            $record['kode_aktivitas'] === ''
        ) {
            throw new RuntimeException(
                "Wilayah, Lokasi, atau Kode Aktivitas kosong pada baris Excel {$nomorBarisExcel}."
            );
        }

        $record['tanggal_realisasi'] = tanggalSAP($record['tanggal_realisasi']);

        foreach (
            ['luas_aktif', 'luas_hasil', 'hasil_efektif',
             'index_biaya_hasil', 'index_resource_qty', 'luas']
            as $namaAngka
        ) {
            $record[$namaAngka] = angkaSAP($record[$namaAngka]);
        }

        if ($record['tanggal_realisasi'] !== null) {
            $tanggalValid[] = $record['tanggal_realisasi'];
        }

        $identitas = [];
        foreach ($kolom as $namaKolom => $_) {
            $nilai = $record[$namaKolom];
            if ($namaKolom === 'tanggal_realisasi') {
                $identitas[] = $nilai ?? '';
            } elseif (in_array(
                $namaKolom,
                ['luas_aktif', 'luas_hasil', 'hasil_efektif',
                 'index_biaya_hasil', 'index_resource_qty', 'luas'],
                true
            )) {
                $identitas[] = desimalKanonik($nilai);
            } else {
                $identitas[] = trim((string) ($nilai ?? ''));
            }
        }

        $hash = hash(
            'sha256',
            json_encode($identitas, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
        $record['_hash'] = $hash;
        $record['_nomor_baris'] = $nomorBarisExcel;

        $fileHashTotals[$hash] = ($fileHashTotals[$hash] ?? 0) + 1;

        $data[] = $record;
    }

    if ($jumlahSumber === 0) {
        throw new RuntimeException('File tidak berisi baris data.');
    }

    $tanggalAwal = $tanggalValid ? min($tanggalValid) : null;
    $tanggalAkhir = $tanggalValid ? max($tanggalValid) : null;

    // Ambil rekap hash dari batch/file sebelumnya secara berchunk
    $dbHashStats = [];
    $uniqueHashes = array_keys($fileHashTotals);
    foreach (array_chunk($uniqueHashes, 500) as $hashChunk) {
        $placeholders = implode(',', array_fill(0, count($hashChunk), '?'));
        $stmtStats = $pdo->prepare("
            SELECT
                source_hash,
                COUNT(*) AS total_db,
                COALESCE(MAX(hash_occurrence), 0) AS max_occ
            FROM sap_records
            WHERE import_batch_id <> ?
              AND source_hash IN ({$placeholders})
            GROUP BY source_hash
        ");
        $params = array_merge([$batchId], $hashChunk);
        $stmtStats->execute($params);

        while ($rowStat = $stmtStats->fetch(PDO::FETCH_ASSOC)) {
            $dbHashStats[$rowStat['source_hash']] = [
                'total_db' => (int) $rowStat['total_db'],
                'max_occ'  => (int) $rowStat['max_occ'],
            ];
        }
    }

    $pdo->beginTransaction();

    $updateBatch = $pdo->prepare("
        UPDATE import_batches
        SET tanggal_awal = ?, tanggal_akhir = ?
        WHERE id = ? AND wilayah_id = ?
    ");
    $updateBatch->execute([$tanggalAwal, $tanggalAkhir, $batchId, $wilayahId]);

    $simpanAktivitas = $pdo->prepare("
        INSERT INTO activities
            (activity_key, wilayah_id, wilayah, lokasi, status_tanaman,
             deskripsi, kode_aktivitas, tanggal_realisasi)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            id = LAST_INSERT_ID(id),
            wilayah_id = VALUES(wilayah_id),
            status_tanaman = VALUES(status_tanaman),
            deskripsi = VALUES(deskripsi),
            tanggal_realisasi = CASE
                WHEN VALUES(tanggal_realisasi) IS NULL
                    THEN tanggal_realisasi
                WHEN tanggal_realisasi IS NULL
                    OR VALUES(tanggal_realisasi) > tanggal_realisasi
                    THEN VALUES(tanggal_realisasi)
                ELSE tanggal_realisasi
            END
    ");

    $simpanSAP = $pdo->prepare("
        INSERT IGNORE INTO sap_records (
            activity_id, import_batch_id, wilayah_id, nomor_baris,
            kode_bahan, tanggal_realisasi, luas_aktif, luas_hasil,
            grp_lvl_03, grp_lvl_04, deskripsi_bahan, hasil_efektif,
            index_biaya_hasil, index_resource_qty, luas,
            resource_bahan_alat, resource_uom,
            wilayah, lokasi, status_tanaman, deskripsi,
            kode_aktivitas, nomor_baris_sumber,
            source_hash, hash_occurrence
        ) VALUES (
            ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
            ?, ?, ?, ?, ?, ?, ?, ?, ?
        )
    ");

    $jumlahBaru = 0;
    $jumlahDuplikat = 0;
    $occCounter = [];

    foreach ($data as $record) {
        $hash = $record['_hash'];
        $stat = $dbHashStats[$hash] ?? ['total_db' => 0, 'max_occ' => 0];

        if (!isset($occCounter[$hash])) {
            $occCounter[$hash] = $stat['max_occ'];
        }
        $occCounter[$hash]++;
        $occurrence = $occCounter[$hash];

        $activityKey = hash(
            'sha256',
            'W' . $wilayahId . '|' .
            $record['wilayah'] . '|' .
            $record['lokasi'] . '|' .
            $record['kode_aktivitas']
        );

        $simpanAktivitas->execute([
            $activityKey,
            $wilayahId,
            $record['wilayah'],
            $record['lokasi'],
            $record['status_tanaman'] ?: null,
            $record['deskripsi'] ?: null,
            $record['kode_aktivitas'],
            $record['tanggal_realisasi']
        ]);

        $activityId = (int) $pdo->lastInsertId();

        $paramsSAP = [
            $activityId,
            $batchId,
            $wilayahId,
            $record['_nomor_baris'],
            $record['kode_bahan'] ?: null,
            $record['tanggal_realisasi'],
            $record['luas_aktif'],
            $record['luas_hasil'],
            $record['grp_lvl_03'] ?: null,
            $record['grp_lvl_04'] ?: null,
            $record['deskripsi_bahan'] ?: null,
            $record['hasil_efektif'],
            $record['index_biaya_hasil'],
            $record['index_resource_qty'],
            $record['luas'],
            $record['resource_bahan_alat'] ?: null,
            $record['resource_uom'] ?: null,
            $record['wilayah'],
            $record['lokasi'],
            $record['status_tanaman'] ?: null,
            $record['deskripsi'] ?: null,
            $record['kode_aktivitas'],
            $record['_nomor_baris'],
            $hash,
            $occurrence
        ];

        $simpanSAP->execute($paramsSAP);

        if ($simpanSAP->rowCount() > 0) {
            $jumlahBaru++;
        } else {
            // Jika masih bentrok uq_sap_source_occurrence, naikkan occurrence sampai masuk
            $inserted = false;
            for ($try = 0; $try < 50; $try++) {
                $occCounter[$hash]++;
                $paramsSAP[count($paramsSAP) - 1] = $occCounter[$hash];
                $simpanSAP->execute($paramsSAP);
                if ($simpanSAP->rowCount() > 0) {
                    $jumlahBaru++;
                    $inserted = true;
                    break;
                }
            }
            if (!$inserted) {
                $jumlahDuplikat++;
            }
        }
    }

    if ($jumlahBaru > 0) {
        $pdo->prepare("UPDATE wilayah SET status_import = 'aktif' WHERE id = ?")
            ->execute([$wilayahId]);
    }

    $pdo->commit();

    $catatan = "Wilayah: {$kodeWilayahTarget}; " .
        "Baris sumber: {$jumlahSumber}; " .
        "tersimpan baru: {$jumlahBaru}; " .
        "duplikat dilewati: {$jumlahDuplikat}.";

    $selesai = $pdo->prepare("
        UPDATE import_batches
        SET jumlah_baris = ?, status = 'berhasil', catatan = ?
        WHERE id = ? AND wilayah_id = ?
    ");
    $selesai->execute([$jumlahBaru, $catatan, $batchId, $wilayahId]);

    $spreadsheet->disconnectWorksheets();
    unset($spreadsheet);

    kembali(
        'berhasil',
        "Impor selesai. {$catatan}"
    );

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Impor SAP gagal: ' . $e->getMessage());

    if ($batchId !== null) {
        try {
            $gagal = $pdo->prepare("
                UPDATE import_batches
                SET status = 'gagal', catatan = ?
                WHERE id = ? AND wilayah_id = ?
            ");
            $gagal->execute([
                mb_substr($e->getMessage(), 0, 5000),
                $batchId,
                $wilayahId
            ]);
        } catch (Throwable $abaikan) {
            error_log('Gagal memperbarui status batch: ' . $abaikan->getMessage());
        }
    }

    kembali(
        'gagal',
        'Impor gagal: ' . $e->getMessage()
    );
}