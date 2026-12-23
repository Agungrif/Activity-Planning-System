<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/layout.php';

if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('tanggalTampil')) {
    function tanggalTampil($tanggal): string {
        if (!$tanggal || $tanggal === '0000-00-00') {
            return '-';
        }
        $ts = strtotime((string) $tanggal);
        return $ts !== false ? date('d-m-Y', $ts) : '-';
    }
}

if (!function_exists('angkaTampil')) {
    function angkaTampil($nilai, int $desimal = 2): string {
        if ($nilai === null || $nilai === '') {
            return '-';
        }
        return number_format((float) $nilai, $desimal, ',', '.');
    }
}

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$id || $id < 1) {
    http_response_code(400);
    exit('ID aktivitas tidak valid. Silakan kembali ke halaman Data Aktivitas.');
}

// Ambil informasi utama aktivitas.
$stmt = $pdo->prepare("
    SELECT
        id,
        wilayah,
        lokasi,
        status_tanaman,
        deskripsi,
        kode_aktivitas,
        tanggal_realisasi
    FROM activities
    WHERE id = :id
    LIMIT 1
");
$stmt->execute(['id' => $id]);
$aktivitas = $stmt->fetch();

if (!$aktivitas) {
    http_response_code(404);
    exit('Data aktivitas tidak ditemukan.');
}

// Ambil semua baris SAP yang terhubung dengan aktivitas ini.
$stmt = $pdo->prepare("
    SELECT
        id,
        nomor_baris_sumber,
        kode_bahan,
        tanggal_realisasi,
        luas_aktif,
        luas_hasil,
        grp_lvl_03,
        grp_lvl_04,
        deskripsi_bahan,
        hasil_efektif,
        index_biaya_hasil,
        index_resource_qty,
        luas,
        resource_bahan_alat,
        resource_uom
    FROM sap_records
    WHERE activity_id = :id
    ORDER BY tanggal_realisasi ASC, id ASC
");
$stmt->execute(['id' => $id]);
$records = $stmt->fetchAll();

renderGgfHeader(
    'Detail Aktivitas',
    'Estate Plantation Group 1 · GREAT GIANT FOODS — Informasi aktivitas dan riwayat realisasi SAP',
    'aktivitas'
);
?>

<style>
.det-topbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 16px;
}
.det-card-title {
    font-size: 17px;
    margin: 0 0 16px;
    color: var(--ggf-green-dark);
}
.det-kode {
    color: var(--ggf-green-dark);
    font-weight: 700;
}
.det-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 18px;
}
.det-field-label {
    color: var(--ggf-muted);
    font-size: 12px;
    margin-bottom: 6px;
}
.det-field-value {
    font-size: 14px;
    font-weight: 600;
    overflow-wrap: anywhere;
}
.det-table-wrap {
    max-height: 540px;
    overflow-y: auto;
    overflow-x: auto;
    border: 1px solid var(--ggf-line);
    border-radius: 8px;
    width: 100%;
}
table.det-table {
    width: 100%;
    border-collapse: separate;
    border-spacing: 0;
    font-size: 13px;
}
table.det-table th {
    position: sticky;
    top: 0;
    z-index: 20;
    background: var(--ggf-green-soft);
    color: var(--ggf-green-dark);
    text-align: left;
    padding: 11px 12px;
    white-space: nowrap;
    border-bottom: 2px solid #cdd9ce;
    box-shadow: 0 1px 0 #cdd9ce;
}
table.det-table td {
    padding: 11px 12px;
    border-bottom: 1px solid #edf0ed;
    vertical-align: top;
    background: #fff;
}
table.det-table tbody tr:hover td {
    background: #f8fbf8;
}
.det-muted {
    color: var(--ggf-muted);
    font-size: 13px;
}
.det-empty {
    padding: 30px;
    text-align: center;
    color: var(--ggf-muted);
}
@media (max-width: 700px) {
    .det-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 420px) {
    .det-grid { grid-template-columns: 1fr; }
}
</style>

<div class="det-topbar">
    <a class="ggf-btn ggf-btn-outline" href="aktivitas.php">
        &larr; Kembali ke Data Aktivitas
    </a>
    <span class="det-muted">
        ID aktivitas: <?= (int) $aktivitas['id'] ?>
    </span>
</div>

<section class="ggf-card">
    <h2 class="det-card-title">Informasi Utama</h2>

    <div class="det-grid">
        <div>
            <div class="det-field-label">Kode Aktivitas</div>
            <div class="det-field-value det-kode">
                <?= h($aktivitas['kode_aktivitas']) ?>
            </div>
        </div>

        <div>
            <div class="det-field-label">Wilayah</div>
            <div class="det-field-value">
                <?= h($aktivitas['wilayah']) ?>
            </div>
        </div>

        <div>
            <div class="det-field-label">Lokasi</div>
            <div class="det-field-value">
                <?= h($aktivitas['lokasi']) ?>
            </div>
        </div>

        <div>
            <div class="det-field-label">Deskripsi Aktivitas</div>
            <div class="det-field-value">
                <?= h($aktivitas['deskripsi'] ?: '-') ?>
            </div>
        </div>

        <div>
            <div class="det-field-label">Status Tanaman</div>
            <div class="det-field-value">
                <?= h($aktivitas['status_tanaman'] ?: '-') ?>
            </div>
        </div>

        <div>
            <div class="det-field-label">Tanggal Realisasi</div>
            <div class="det-field-value">
                <?= h(tanggalTampil($aktivitas['tanggal_realisasi'])) ?>
            </div>
        </div>
    </div>
</section>

<section class="ggf-card">
    <div class="det-topbar">
        <div>
            <h2 class="det-card-title" style="margin-bottom:4px;">Rincian Bahan, Alat, dan Hasil</h2>
            <div class="det-muted">
                <?= count($records) ?> baris SAP terhubung dengan aktivitas ini.
            </div>
        </div>
    </div>

    <div class="det-table-wrap">
        <table class="det-table">
            <thead>
                <tr>
                    <th>No.</th>
                    <th>Tanggal Realisasi</th>
                    <th>Kode Bahan</th>
                    <th>Deskripsi Bahan/Alat</th>
                    <th>Grup 03</th>
                    <th>Grup 04</th>
                    <th>Luas Aktif</th>
                    <th>Luas Hasil</th>
                    <th>Luas</th>
                    <th>Hasil Efektif</th>
                    <th>Resource Bahan/Alat</th>
                    <th>Satuan</th>
                    <th>Index Biaya/Hasil</th>
                    <th>Index Resource Qty</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$records): ?>
                    <tr>
                        <td colspan="14" class="det-empty">
                            Belum ada baris SAP yang terhubung dengan aktivitas ini.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($records as $i => $record): ?>
                        <tr>
                            <td>
                                <?= h($record['nomor_baris_sumber'] ?? ($i + 1)) ?>
                            </td>
                            <td>
                                <?= h(tanggalTampil($record['tanggal_realisasi'])) ?>
                            </td>
                            <td><?= h($record['kode_bahan'] ?: '-') ?></td>
                            <td><?= h($record['deskripsi_bahan'] ?: '-') ?></td>
                            <td><?= h($record['grp_lvl_03'] ?: '-') ?></td>
                            <td><?= h($record['grp_lvl_04'] ?: '-') ?></td>
                            <td><?= h(angkaTampil($record['luas_aktif'])) ?></td>
                            <td><?= h(angkaTampil($record['luas_hasil'])) ?></td>
                            <td><?= h(angkaTampil($record['luas'])) ?></td>
                            <td><?= h(angkaTampil($record['hasil_efektif'], 4)) ?></td>
                            <td><?= h($record['resource_bahan_alat'] ?: '-') ?></td>
                            <td><?= h($record['resource_uom'] ?: '-') ?></td>
                            <td><?= h(angkaTampil($record['index_biaya_hasil'], 4)) ?></td>
                            <td><?= h(angkaTampil($record['index_resource_qty'], 4)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<?php renderGgfFooter(); ?>