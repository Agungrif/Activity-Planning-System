<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/layout.php';

function h($value): string {
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function parseAngkaAman($val): float {
    if ($val === null || $val === '') {
        return 0.0;
    }
    if (is_int($val) || is_float($val)) {
        return max(0.0, (float) $val);
    }
    $str = trim((string) $val);
    if ($str === '' || $str === '-') {
        return 0.0;
    }
    $str = str_replace(["\xc2\xa0", ' '], '', $str);
    if (strpos($str, ',') !== false && strpos($str, '.') !== false) {
        if (strrpos($str, ',') > strrpos($str, '.')) {
            $str = str_replace('.', '', $str);
            $str = str_replace(',', '.', $str);
        } else {
            $str = str_replace(',', '', $str);
        }
    } elseif (strpos($str, ',') !== false) {
        $str = str_replace(',', '.', $str);
    }
    return is_numeric($str) ? max(0.0, (float) $str) : 0.0;
}

function deteksiKolomTanggal(PDO $pdo): string {
    $kolomSap = $pdo->query("SHOW COLUMNS FROM sap_records")->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('tanggal_realisasi', $kolomSap, true)) {
        return "COALESCE(NULLIF(TRIM(CAST(sr.tanggal_realisasi AS CHAR)), ''), NULLIF(TRIM(CAST(sr.tanggal_realisasi AS CHAR)), '0000-00-00'), a.tanggal_realisasi)";
    }
    return "a.tanggal_realisasi";
}

function deteksiKolomLuas(PDO $pdo): ?string {
    $kolomAct = $pdo->query("SHOW COLUMNS FROM activities")->fetchAll(PDO::FETCH_COLUMN);
    $kolomSap = $pdo->query("SHOW COLUMNS FROM sap_records")->fetchAll(PDO::FETCH_COLUMN);

    if (in_array('luas', $kolomAct, true)) {
        return 'a.luas';
    }
    if (in_array('luas_aktif', $kolomSap, true)) {
        return 'sr.luas_aktif';
    }
    if (in_array('luas', $kolomSap, true)) {
        return 'sr.luas';
    }
    return null;
}

function formatBulanID(string $ym): string {
    $map = [
        '01' => 'Januari', '02' => 'Februari', '03' => 'Maret',
        '04' => 'April',   '05' => 'Mei',      '06' => 'Juni',
        '07' => 'Juli',    '08' => 'Agustus',  '09' => 'September',
        '10' => 'Oktober', '11' => 'November', '12' => 'Desember'
    ];
    $parts = explode('-', $ym);
    if (count($parts) !== 2) return $ym;
    return ($map[$parts[1]] ?? $parts[1]) . ' ' . $parts[0];
}

$colTgl = deteksiKolomTanggal($pdo);

// Endpoint AJAX JSON untuk kalender realisasi + rencana (hanya membaca data)
if (isset($_GET['ajax_kalender'])) {
    header('Content-Type: application/json; charset=utf-8');
    require_once __DIR__ . '/includes/kalender_rencana.php';
    require_once __DIR__ . '/includes/hari_libur.php';

    $bulanKal   = trim($_GET['bulan'] ?? '');
    $wilayahKal = trim($_GET['wilayah'] ?? '');
    $aktKal     = trim($_GET['aktivitas'] ?? '');
    $kasbunKal  = (int) ($_GET['kasbun'] ?? 0);
    $siklusKal  = (int) ($_GET['siklus'] ?? 30);
    if (!in_array($siklusKal, [30, 45, 60], true)) {
        $siklusKal = 30;
    }
    if (!preg_match('/^\d{4}-\d{2}$/', $bulanKal)) {
        $bulanKal = date('Y-m');
    }

    $opsiKal = [
        'mandor'    => (int) ($_GET['mandor'] ?? 1),
        'tk_global' => (float) str_replace(',', '.', (string) ($_GET['tk_global'] ?? '0')),
        'tk_lokasi' => [],
    ];
    $tkLokJson = json_decode((string) ($_GET['tk_lokasi'] ?? ''), true);
    if (is_array($tkLokJson)) {
        foreach ($tkLokJson as $kk => $vv) {
            if (is_string($kk) && is_numeric($vv) && $vv > 0 && $vv <= 500) {
                $opsiKal['tk_lokasi'][$kk] = (float) $vv;
            }
        }
    }

    $filterLokasiKasbun = null;
    if ($kasbunKal > 0) {
        $filterLokasiKasbun = [];
        try {
            $stmtLok = $pdo->prepare("SELECT UPPER(TRIM(lokasi)) FROM kasbun_lokasi WHERE kasbun_id = ? AND lokasi <> ''");
            $stmtLok->execute([$kasbunKal]);
            $filterLokasiKasbun = $stmtLok->fetchAll(PDO::FETCH_COLUMN);

            if (empty($filterLokasiKasbun)) {
                $stmtUid = $pdo->prepare("SELECT user_id FROM kasbun WHERE id = ? LIMIT 1");
                $stmtUid->execute([$kasbunKal]);
                $uid = (int) $stmtUid->fetchColumn();
                if ($uid > 0) {
                    $stmtUL = $pdo->prepare("SELECT UPPER(TRIM(lokasi)) FROM user_lokasi WHERE user_id = ? AND lokasi <> ''");
                    $stmtUL->execute([$uid]);
                    $filterLokasiKasbun = $stmtUL->fetchAll(PDO::FETCH_COLUMN);
                }
            }
        } catch (Throwable $e) {
            $filterLokasiKasbun = [];
        }
    }

    if (is_array($filterLokasiKasbun)) {
        $opsiKal['lokasi_kasbun'] = $filterLokasiKasbun;
    }

    try {
        echo json_encode(
            ambilKalenderRencana($pdo, $colTgl, $bulanKal, $wilayahKal, $aktKal, $siklusKal, null, daftarHariLibur(), $opsiKal),
            JSON_UNESCAPED_UNICODE
        );
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Gagal memuat kalender'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// Endpoint AJAX: rata-rata TK per hari kerja dari HISTORI bulan yang dibuka di kalender (data aktivitas + SAP)
if (isset($_GET['ajax_rata_tk'])) {
    header('Content-Type: application/json; charset=utf-8');
    require_once __DIR__ . '/includes/hari_libur.php';

    $wilayahRt = trim($_GET['wilayah'] ?? '');
    $aktRt     = trim($_GET['aktivitas'] ?? '');
    $kasbunRt  = (int) ($_GET['kasbun'] ?? 0);
    $bulanRt   = trim($_GET['bulan'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}$/', $bulanRt)) { $bulanRt = date('Y-m'); }
    $hariIniRt = new DateTimeImmutable('today');
    $awalRt    = DateTimeImmutable::createFromFormat('!Y-m-d', $bulanRt . '-01');
    $akhirRt   = $awalRt->modify('last day of this month');
    if ($akhirRt > $hariIniRt) { $akhirRt = $hariIniRt; }   // bulan berjalan: hanya sampai hari ini
    if ($awalRt > $akhirRt) {
        echo json_encode(['awal' => $awalRt->format('Y-m-d'), 'akhir' => $awalRt->format('Y-m-d'), 'total_tk' => 0, 'hari_kerja' => 0, 'rata' => 0, 'masa_depan' => true], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        $kolomSapRt = $pdo->query("SHOW COLUMNS FROM sap_records")->fetchAll(PDO::FETCH_COLUMN);
        $pilihKolom = function (array $kandidat) use ($kolomSapRt): string {
            foreach ($kandidat as $k) { if (in_array($k, $kolomSapRt, true)) { return 'sr.' . $k; } }
            return 'NULL';
        };
        $cKode = $pilihKolom(['kode_bahan']);
        $cDesc = $pilihKolom(['deskripsi_bahan']);
        $cQty  = $pilihKolom(['resource_qty', 'resource_bahan_alat', 'qty_resource']);
        $cUom  = $pilihKolom(['resource_uom', 'resource_bahan_alat_uom', 'uom']);

        $whereRt  = ["DATE($colTgl) BETWEEN :awal AND :akhir"];
        $paramRt  = ['awal' => $awalRt->format('Y-m-d'), 'akhir' => $akhirRt->format('Y-m-d')];
        if ($wilayahRt !== '') { $whereRt[] = 'TRIM(a.wilayah) = :wilayah'; $paramRt['wilayah'] = $wilayahRt; }
        if ($aktRt !== '')     { $whereRt[] = 'TRIM(a.deskripsi) = :aktivitas'; $paramRt['aktivitas'] = $aktRt; }

        if ($kasbunRt > 0) {
            $lokKb = [];
            $stLok = $pdo->prepare("SELECT UPPER(TRIM(lokasi)) FROM kasbun_lokasi WHERE kasbun_id = ? AND lokasi <> ''");
            $stLok->execute([$kasbunRt]);
            $lokKb = $stLok->fetchAll(PDO::FETCH_COLUMN);
            if (empty($lokKb)) {
                $stUid = $pdo->prepare("SELECT user_id FROM kasbun WHERE id = ? LIMIT 1");
                $stUid->execute([$kasbunRt]);
                $uidRt = (int) $stUid->fetchColumn();
                if ($uidRt > 0) {
                    $stUL = $pdo->prepare("SELECT UPPER(TRIM(lokasi)) FROM user_lokasi WHERE user_id = ? AND lokasi <> ''");
                    $stUL->execute([$uidRt]);
                    $lokKb = $stUL->fetchAll(PDO::FETCH_COLUMN);
                }
            }
            if (empty($lokKb)) {
                $whereRt[] = '1 = 0';
            } else {
                $ph = [];
                foreach (array_values($lokKb) as $i => $lk) { $ph[] = ':kb' . $i; $paramRt['kb' . $i] = $lk; }
                $whereRt[] = 'UPPER(TRIM(a.lokasi)) IN (' . implode(',', $ph) . ')';
            }
        }

        $stRt = $pdo->prepare("
            SELECT DATE($colTgl) AS tgl, $cKode AS kode_bahan, $cDesc AS deskripsi_bahan, $cQty AS qty_val, $cUom AS uom_val
            FROM activities a
            LEFT JOIN sap_records sr ON sr.activity_id = a.id
            WHERE " . implode(' AND ', $whereRt));
        $stRt->execute($paramRt);

        $tkPerHari = [];
        foreach ($stRt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $isTK = strtoupper(trim((string) ($r['kode_bahan'] ?? ''))) === 'TK'
                || strtoupper(trim((string) ($r['uom_val'] ?? ''))) === 'PRS'
                || strpos(strtolower((string) ($r['deskripsi_bahan'] ?? '')), 'tenaga kerja') !== false;
            if (!$isTK) { continue; }
            $q = trim((string) ($r['qty_val'] ?? ''));
            if (strpos($q, ',') !== false && strpos($q, '.') !== false) { $q = str_replace(['.', ','], ['', '.'], $q); }
            elseif (strpos($q, ',') !== false) { $q = str_replace(',', '.', $q); }
            if (!is_numeric($q) || (float) $q <= 0) { continue; }
            $tkPerHari[$r['tgl']] = ($tkPerHari[$r['tgl']] ?? 0) + (float) $q;
        }

        // Hari kerja = Senin-Sabtu, bukan libur nasional
        $libur = daftarHariLibur();
        $hariKerja = 0;
        $hariAdaKerja = 0;
        $totalTk = 0.0;
        for ($d = $awalRt; $d <= $akhirRt; $d = $d->modify('+1 day')) {
            $k = $d->format('Y-m-d');
            if ($d->format('N') === '7' || isset($libur[$k])) { continue; }
            $hariKerja++;
            if (!empty($tkPerHari[$k])) { $hariAdaKerja++; }
        }
        foreach ($tkPerHari as $v) { $totalTk += $v; }

        echo json_encode([
            'awal' => $awalRt->format('Y-m-d'), 'akhir' => $akhirRt->format('Y-m-d'),
            'total_tk' => (int) round($totalTk), 'hari_kerja' => $hariKerja, 'hari_ada_data' => $hariAdaKerja,
            'rata' => $hariKerja > 0 ? round($totalTk / $hariKerja, 1) : 0,
        ], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Gagal menghitung rata-rata TK'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// Endpoint AJAX JSON untuk grafik dashboard
if (isset($_GET['ajax_chart'])) {
    header('Content-Type: application/json; charset=utf-8');

    $bulan     = trim($_GET['bulan'] ?? '');
    $wilayah   = trim($_GET['wilayah'] ?? '');
    $aktivitas = trim($_GET['aktivitas'] ?? '');

    $where  = [
        "$colTgl IS NOT NULL",
        "TRIM(CAST($colTgl AS CHAR)) <> ''",
        "TRIM(CAST($colTgl AS CHAR)) NOT LIKE '0000-00-00%'"
    ];
    $params = [];

    if ($bulan !== '') {
        $where[] = "DATE_FORMAT($colTgl, '%Y-%m') = :bulan";
        $params['bulan'] = $bulan;
    }
    if ($wilayah !== '') {
        $where[] = "TRIM(a.wilayah) = :wilayah";
        $params['wilayah'] = $wilayah;
    }
    if ($aktivitas !== '') {
        $where[] = "TRIM(a.deskripsi) = :aktExact";
        $params['aktExact'] = $aktivitas;
    }

    $sqlWhere = ' WHERE ' . implode(' AND ', $where);

    // 1. Tren pelaksanaan aktivitas
    $dataTren = [];
    if ($bulan !== '' && preg_match('/^\d{4}-\d{2}$/', $bulan)) {
        $stmtTren = $pdo->prepare("
            SELECT DATE($colTgl) AS tgl, COUNT(DISTINCT a.id) AS total
            FROM activities a
            LEFT JOIN sap_records sr ON sr.activity_id = a.id
            $sqlWhere
            GROUP BY DATE($colTgl)
            ORDER BY tgl ASC
        ");
        $stmtTren->execute($params);
        $mapHarian = [];
        foreach ($stmtTren->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $tglKey = (string) ($row['tgl'] ?? '');
            if ($tglKey !== '') {
                $mapHarian[$tglKey] = (int) ($row['total'] ?? 0);
            }
        }

        $awalBulan = DateTimeImmutable::createFromFormat('!Y-m-d', $bulan . '-01');
        if ($awalBulan !== false) {
            $akhirBulan = $awalBulan->modify('last day of this month');
            $curr = $awalBulan;
            while ($curr <= $akhirBulan) {
                $ymd = $curr->format('Y-m-d');
                $dataTren[] = [
                    'tanggal' => $ymd,
                    'label'   => $curr->format('d/m'),
                    'total'   => $mapHarian[$ymd] ?? 0,
                ];
                $curr = $curr->modify('+1 day');
            }
        }
    } else {
        $stmtTren = $pdo->prepare("
            SELECT DATE_FORMAT($colTgl, '%Y-%m') AS ym, COUNT(DISTINCT a.id) AS total
            FROM activities a
            LEFT JOIN sap_records sr ON sr.activity_id = a.id
            $sqlWhere
            GROUP BY DATE_FORMAT($colTgl, '%Y-%m')
            ORDER BY ym ASC
        ");
        $stmtTren->execute($params);
        foreach ($stmtTren->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ym = (string) ($row['ym'] ?? '');
            $dataTren[] = [
                'tanggal' => $ym,
                'label'   => preg_match('/^\d{4}-\d{2}$/', $ym) ? formatBulanID($ym) : $ym,
                'total'   => (int) ($row['total'] ?? 0),
            ];
        }
    }

    // 2. Luas per Wilayah (Ha) unik per wilayah + lokasi (tidak dijumlahkan ganda)
    $colLuas = deteksiKolomLuas($pdo);
    $luasPerLokasi = [];
    if ($colLuas !== null) {
        $stmtLuas = $pdo->prepare("
            SELECT
                a.wilayah,
                a.lokasi,
                MAX($colLuas) AS luas_maks
            FROM activities a
            LEFT JOIN sap_records sr ON sr.activity_id = a.id
            $sqlWhere
            GROUP BY a.wilayah, a.lokasi
        ");
        $stmtLuas->execute($params);
        foreach ($stmtLuas->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $val = parseAngkaAman($r['luas_maks'] ?? 0);
            if ($val <= 0) continue;

            $wil = trim((string) ($r['wilayah'] ?? '')) ?: 'Tanpa Wilayah';
            $lok = trim((string) ($r['lokasi'] ?? ''));
            $key = $wil . '||' . ($lok !== '' ? $lok : ('__row_' . count($luasPerLokasi)));

            if (!isset($luasPerLokasi[$key])) {
                $luasPerLokasi[$key] = ['wilayah' => $wil, 'luas' => $val];
            }
        }
    }

    $luasPerWilayah = [];
    $totalLuasHa = 0.0;
    foreach ($luasPerLokasi as $item) {
        $totalLuasHa += $item['luas'];
        $luasPerWilayah[$item['wilayah']] = ($luasPerWilayah[$item['wilayah']] ?? 0.0) + $item['luas'];
    }
    arsort($luasPerWilayah);

    $dataLuasWilayah = [];
    foreach ($luasPerWilayah as $lbl => $val) {
        $persen = $totalLuasHa > 0 ? round(($val / $totalLuasHa) * 100, 1) : 0.0;
        $dataLuasWilayah[] = [
            'label'  => $lbl,
            'total'  => round($val, 2),
            'persen' => $persen,
        ];
    }

    // 3. Semua aktivitas
    $stmtRank = $pdo->prepare("
        SELECT a.deskripsi AS label, COUNT(DISTINCT a.id) AS total
        FROM activities a
        LEFT JOIN sap_records sr ON sr.activity_id = a.id
        $sqlWhere
          AND a.deskripsi IS NOT NULL AND TRIM(a.deskripsi) <> ''
        GROUP BY a.deskripsi
        ORDER BY total DESC, a.deskripsi ASC
    ");
    $stmtRank->execute($params);
    $dataRankingAktivitas = $stmtRank->fetchAll(PDO::FETCH_ASSOC);

    // 4. Distribusi Status Tanaman
    $stmtStatus = $pdo->prepare("
        SELECT
            COALESCE(NULLIF(TRIM(a.status_tanaman), ''), 'Tidak Tercatat') AS label,
            COUNT(DISTINCT a.id) AS total
        FROM activities a
        LEFT JOIN sap_records sr ON sr.activity_id = a.id
        $sqlWhere
        GROUP BY label
        ORDER BY total DESC, label ASC
    ");
    $stmtStatus->execute($params);
    $dataStatusTanaman = $stmtStatus->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'total_ha'          => round($totalLuasHa, 2),
        'luas_wilayah'      => $dataLuasWilayah,
        'tren'              => $dataTren,
        'ranking_aktivitas' => $dataRankingAktivitas,
        'status_tanaman'    => $dataStatusTanaman,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$jumlahAktivitas = (int) $pdo->query("SELECT COUNT(*) FROM activities")->fetchColumn();
$jumlahLokasi    = (int) $pdo->query("SELECT COUNT(DISTINCT lokasi) FROM activities WHERE lokasi IS NOT NULL AND lokasi <> ''")->fetchColumn();

$daftarBulan = $pdo->query("
    SELECT DISTINCT DATE_FORMAT($colTgl, '%Y-%m') AS ym
    FROM activities a
    LEFT JOIN sap_records sr ON sr.activity_id = a.id
    WHERE $colTgl IS NOT NULL AND TRIM(CAST($colTgl AS CHAR)) <> '' AND TRIM(CAST($colTgl AS CHAR)) NOT LIKE '0000-00-00%'
    ORDER BY ym DESC
")->fetchAll(PDO::FETCH_COLUMN);

$daftarWilayah = $pdo->query("
    SELECT DISTINCT wilayah
    FROM activities
    WHERE wilayah IS NOT NULL AND wilayah <> ''
    ORDER BY wilayah ASC
")->fetchAll(PDO::FETCH_COLUMN);

$daftarAktivitas = $pdo->query("
    SELECT deskripsi, COUNT(*) AS jml
    FROM activities
    WHERE deskripsi IS NOT NULL AND deskripsi <> ''
    GROUP BY deskripsi
    ORDER BY jml DESC, deskripsi ASC
")->fetchAll(PDO::FETCH_ASSOC);

$daftarKasbun = [];
$petaLokasiKasbun = [];
try {
    $hasKasbun = (int) $pdo->query("
        SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_name = 'kasbun'
    ")->fetchColumn() > 0;

    if ($hasKasbun) {
        $daftarKasbun = $pdo->query("
            SELECT k.id,
                   COALESCE(NULLIF(TRIM(u.nama_lengkap), ''), NULLIF(TRIM(k.nama_kasbun), ''), k.kode_kasbun) AS nama_tampil,
                   u.username
            FROM kasbun k
            LEFT JOIN users u
                   ON u.id = k.user_id
                   OR (
                       k.user_id IS NULL
                       AND k.kode_kasbun COLLATE utf8mb4_unicode_ci REGEXP '^KASBUN_[0-9]+$'
                       AND LOWER(u.username) COLLATE utf8mb4_unicode_ci
                           = CONCAT('kasbun', SUBSTRING(k.kode_kasbun, 8)) COLLATE utf8mb4_unicode_ci
                   )
            ORDER BY nama_tampil ASC, k.id ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $hasKasbunLok = (int) $pdo->query("
            SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name = 'kasbun_lokasi'
        ")->fetchColumn() > 0;

        if ($hasKasbunLok) {
            $stmtKL = $pdo->query("SELECT kasbun_id, UPPER(TRIM(lokasi)) AS lokasi FROM kasbun_lokasi WHERE lokasi <> ''");
            foreach ($stmtKL->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $petaLokasiKasbun[(int) $r['kasbun_id']][] = (string) $r['lokasi'];
            }
        }
    }
} catch (Throwable $e) {
    $daftarKasbun = [];
    $petaLokasiKasbun = [];
}

renderGgfHeader(
    'Dashboard Activity Planning System',
    'Estate Plantation Group 1 · ' . number_format($jumlahAktivitas, 0, ',', '.') . ' data aktivitas · ' . number_format($jumlahLokasi, 0, ',', '.') . ' lokasi',
    'dashboard'
);
?>

<style>
.ggf-dash-wrap {
    display: flex;
    flex-direction: column;
    gap: 18px;
    max-width: 100%;
    overflow-x: clip;
}

/* Hero Banner + Jam & Kalender */
.ggf-hero {
    background: linear-gradient(135deg, #145b25 0%, #1e7e34 60%, #279641 100%);
    color: #ffffff;
    border-radius: 24px;
    padding: 22px 24px;
    display: grid;
    grid-template-columns: 1.35fr 1fr;
    gap: 20px;
    align-items: stretch;
    box-shadow: 0 2px 4px rgba(20, 91, 37, 0.10), 0 14px 32px rgba(20, 91, 37, 0.18);
    border: 0.5px solid rgba(255, 255, 255, 0.22);
    min-width: 0;
}
.ggf-hero-left {
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    min-width: 0;
}
.ggf-hero-badge {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    width: fit-content;
    max-width: 100%;
    background: rgba(245, 184, 0, 0.2);
    color: #ffe27a;
    border: 0.5px solid rgba(245, 184, 0, 0.5);
    padding: 5px 13px;
    border-radius: 999px;
    font-size: 11.5px;
    font-weight: 700;
    letter-spacing: 0.2px;
    margin-bottom: 10px;
    -webkit-backdrop-filter: blur(10px);
    backdrop-filter: blur(10px);
}
.ggf-hero-title {
    margin: 0;
    font-size: 22px;
    font-weight: 700;
    line-height: 1.22;
    letter-spacing: -0.025em;
}
.ggf-hero-desc {
    margin: 6px 0 16px;
    font-size: 13px;
    color: #e4f4e7;
    line-height: 1.5;
    letter-spacing: -0.005em;
}
.ggf-kpi-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 10px;
}
.ggf-kpi-card {
    background: rgba(255, 255, 255, 0.14);
    border: 0.5px solid rgba(255, 255, 255, 0.26);
    border-radius: 16px;
    padding: 12px 14px;
    min-width: 0;
    -webkit-backdrop-filter: saturate(180%) blur(16px);
    backdrop-filter: saturate(180%) blur(16px);
    transition: transform 0.2s cubic-bezier(0.32, 0.72, 0, 1), background-color 0.25s cubic-bezier(0.32, 0.72, 0, 1);
}
.ggf-kpi-card:active {
    transform: scale(0.97);
    background: rgba(255, 255, 255, 0.2);
}
.ggf-kpi-card small {
    display: block;
    font-size: 11px;
    color: #cde9d2;
    margin-bottom: 3px;
}
.ggf-kpi-card strong {
    font-size: 18px;
    font-weight: 800;
    letter-spacing: -0.02em;
    color: #ffffff;
    font-variant-numeric: tabular-nums;
}

/* Widget Jam & Kalender */
.ggf-time-cal-grid {
    display: grid;
    grid-template-columns: 0.95fr 1.15fr;
    gap: 12px;
    min-width: 0;
}
.ggf-clock-box {
    background: var(--ggf-surface);
    color: var(--ggf-text);
    border-radius: 20px;
    padding: 16px 18px;
    box-shadow: inset 5px 0 0 var(--ggf-gold), 0 2px 4px rgba(0, 0, 0, 0.05), 0 8px 22px rgba(0, 0, 0, 0.10);
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    min-width: 0;
}
.ggf-clock-label {
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    color: var(--ggf-green);
    letter-spacing: 0.6px;
}
.ggf-clock-time {
    font-size: 26px;
    font-weight: 800;
    letter-spacing: -0.03em;
    color: var(--ggf-green-dark);
    margin: 6px 0 4px;
    font-variant-numeric: tabular-nums;
}
.ggf-clock-date {
    font-size: 12px;
    color: var(--ggf-muted);
    line-height: 1.35;
}
.ggf-cal-box {
    background: var(--ggf-surface);
    color: var(--ggf-text);
    border-radius: 20px;
    padding: 13px 15px;
    box-shadow: 0 2px 4px rgba(0, 0, 0, 0.05), 0 8px 22px rgba(0, 0, 0, 0.10);
    min-width: 0;
}
.ggf-cal-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    font-size: 12.5px;
    font-weight: 700;
    letter-spacing: -0.01em;
    color: var(--ggf-green-dark);
    margin-bottom: 8px;
}
.ggf-cal-tag {
    background: var(--ggf-gold-soft);
    color: #7c5b00;
    border: 0.5px solid #f2dc86;
    padding: 2px 8px;
    border-radius: 999px;
    font-size: 10px;
}
.ggf-cal-days,
.ggf-cal-dates {
    display: grid;
    grid-template-columns: repeat(7, 1fr);
    gap: 3px;
    text-align: center;
    font-size: 10.5px;
}
.ggf-cal-days span {
    color: var(--ggf-muted);
    font-weight: 700;
    padding-bottom: 2px;
}
.ggf-cal-date {
    padding: 4px 0;
    border-radius: 999px;
    font-weight: 600;
    color: var(--ggf-text);
    font-variant-numeric: tabular-nums;
    position: relative;
}
.ggf-cal-date.is-today {
    background: var(--ggf-green);
    color: #ffffff;
    box-shadow: 0 0 0 2px var(--ggf-gold);
}
.ggf-cal-date.ada-real::after,
.ggf-cal-date.ada-rencana::after {
    content: '';
    position: absolute;
    left: 50%;
    bottom: 1px;
    width: 5px;
    height: 5px;
    border-radius: 50%;
    transform: translateX(-50%);
}
.ggf-cal-date.ada-real::after { background: #9be3ab; }
.ggf-cal-date.ada-rencana::after { background: var(--ggf-gold); }
.ggf-cal-date.is-libur { color: #d63031; }

/* Filter & Grafik */
.ggf-analytics-card {
    background: var(--ggf-surface);
    border: 0.5px solid var(--ggf-line);
    border-radius: 24px;
    padding: 22px;
    box-shadow: inset 0 4px 0 var(--ggf-green), 0 1px 2px rgba(20, 91, 37, 0.05), 0 8px 28px rgba(20, 91, 37, 0.07);
    overflow: hidden;
    max-width: 100%;
}
.dash-filter-grid {
    display: grid;
    grid-template-columns: 1fr 1fr 1.8fr auto;
    gap: 12px;
    align-items: end;
    padding-bottom: 16px;
    margin-bottom: 18px;
    border-bottom: 0.5px solid var(--ggf-line);
}
.dash-filter-grid > div {
    min-width: 0;
}
.dash-filter-grid label {
    display: block;
    font-size: 12px;
    font-weight: 600;
    margin-bottom: 6px;
    letter-spacing: -0.005em;
    color: var(--ggf-text);
}
.dash-filter-grid select {
    width: 100%;
    min-height: 44px;
    padding: 9px 34px 9px 14px;
    border: 0.5px solid var(--ggf-line);
    border-radius: 999px;
    background-color: var(--ggf-surface);
    color: var(--ggf-text);
    font-size: 13px;
    font-family: inherit;
    letter-spacing: -0.01em;
}
.dash-charts-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 16px;
}
.dash-chart-box {
    border: 0.5px solid var(--ggf-line);
    border-radius: 20px;
    padding: 16px 18px;
    background: var(--ggf-surface);
    min-width: 0;
    box-shadow: 0 1px 2px rgba(20, 91, 37, 0.04);
    transition: transform 0.3s cubic-bezier(0.32, 0.72, 0, 1), box-shadow 0.3s cubic-bezier(0.32, 0.72, 0, 1);
}
@media (hover: hover) {
    .dash-chart-box:hover {
        transform: translateY(-2px);
        box-shadow: 0 2px 4px rgba(20, 91, 37, 0.05), 0 12px 28px rgba(20, 91, 37, 0.09);
    }
}
.dash-chart-box.is-wide { grid-column: 1 / -1; }
.dash-chart-head {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 10px;
    margin-bottom: 12px;
    flex-wrap: wrap;
}
.dash-chart-head > div {
    min-width: 0;
}
.dash-chart-box h4 {
    margin: 0 0 3px;
    font-size: 15px;
    font-weight: 700;
    letter-spacing: -0.015em;
    color: var(--ggf-green-dark);
}
.dash-chart-box p {
    margin: 0;
    font-size: 12px;
    color: var(--ggf-muted);
}
.dash-pill {
    background: var(--ggf-green-soft);
    color: var(--ggf-green-dark);
    border: 0.5px solid var(--ggf-line);
    padding: 5px 11px;
    border-radius: 999px;
    font-size: 11.5px;
    font-weight: 700;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
}
.dash-pill.gold {
    background: var(--ggf-gold-soft);
    color: #7c5b00;
    border-color: #f0d77d;
}
.dash-canvas-wrap {
    position: relative;
    height: 340px;
    width: 100%;
}
.dash-canvas-wrap.is-scroll {
    overflow-y: auto;
    overflow-x: hidden;
    padding-right: 6px;
    -webkit-overflow-scrolling: touch;
    overscroll-behavior: contain;
}
.dash-canvas-inner {
    position: relative;
    width: 100%;
    min-height: 320px;
}

/* Kalender Kerja */
.kal-card {
    background: var(--ggf-surface);
    border: 0.5px solid var(--ggf-line);
    border-radius: 24px;
    padding: 22px;
    box-shadow: inset 0 4px 0 var(--ggf-gold), 0 1px 2px rgba(20, 91, 37, 0.05), 0 8px 28px rgba(20, 91, 37, 0.07);
    color: var(--ggf-text);
    max-width: 100%;
    overflow-x: clip;
}
.kal-top { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; }
.kal-top > div { min-width: 0; }
.kal-top h3 { margin: 0; font-size: 16px; color: var(--ggf-green-dark); }
.kal-sub { font-size: 12.5px; color: var(--ggf-muted); margin-top: 2px; }
.kal-nav { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.kal-nav button {
    border: 0.5px solid var(--ggf-line);
    background: var(--ggf-surface);
    color: var(--ggf-text);
    border-radius: 999px;
    padding: 6px 13px;
    min-height: 38px;
    font-weight: 700;
    font-size: 13px;
    cursor: pointer;
}
.kal-nav .kal-bulan { min-width: 150px; text-align: center; font-weight: 800; font-size: 15px; }

.kal-alur { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; margin-bottom: 14px; }
.kal-langkah { display: flex; gap: 10px; align-items: flex-start; padding: 10px 12px; border-radius: 16px; border: 0.5px solid var(--ggf-line); font-size: 12.5px; line-height: 1.5; min-width: 0; }
.kal-langkah .kal-warna { flex: 0 0 14px; height: 14px; border-radius: 999px; margin-top: 3px; }
.kal-langkah .realisasi { background: var(--ggf-green); }
.kal-langkah .rencana { background: var(--ggf-gold); }
.kal-langkah .terlambat { background: #d63031; }
.kal-contoh { grid-column: 1 / -1; font-size: 12.5px; line-height: 1.6; padding: 10px 12px; border-radius: 16px; background: var(--ggf-gold-soft); }
.kal-contoh:empty { display: none; }

.kal-filter { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; margin-bottom: 10px; }
.kal-filter > div { min-width: 0; }
.kal-filter label { display: block; font-size: 12px; font-weight: 700; color: var(--ggf-muted); margin-bottom: 4px; }
.kal-filter select { width: 100%; box-sizing: border-box; height: 44px !important; min-height: 44px !important; border-radius: 999px !important; padding: 0 36px 0 16px !important; line-height: 42px !important; font-size: 14px; }
.kal-ringkas { font-size: 12.5px; font-weight: 700; margin-bottom: 10px; }
.kal-ringkas small { font-weight: 600; color: var(--ggf-muted); }

.kal-body { display: grid; grid-template-columns: minmax(0, 1fr) 340px; gap: 16px; align-items: start; }
.kal-body > div { min-width: 0; overflow-x: auto; -webkit-overflow-scrolling: touch; }
.kal-head, .kal-grid { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 5px; min-width: 520px; }
.kal-head span { text-align: center; font-size: 12px; font-weight: 800; color: var(--ggf-muted); padding: 4px 0; }
.kal-head span:first-child { color: #d63031; }
.kal-cell {
    min-height: 98px;
    border: 0.5px solid var(--ggf-line);
    border-radius: 14px;
    padding: 5px;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 4px;
    cursor: pointer;
    background: var(--glass-row);
}
.kal-cell.kosong { background: transparent; border-color: transparent; cursor: default; }
.kal-cell.hari-ini { border: 1.5px solid var(--ggf-green); }
.kal-cell.dipilih { outline: 2px solid var(--ggf-gold); outline-offset: -1px; }
.kal-cell.libur { background: rgba(214, 48, 49, 0.07); }
.kal-num { font-size: 12.5px; font-weight: 800; display: flex; justify-content: space-between; gap: 4px; }
.kal-cell.libur .kal-num > span:first-child,
.kal-libur-nama { color: #d63031; font-size: 9.5px; font-weight: 700; text-align: right; line-height: 1.2; }
.kal-line {
    display: block; width: 100%; text-align: left; border: 0; border-left: 3px solid; border-radius: 10px;
    padding: 4px 6px; font: inherit; font-size: 11px; line-height: 1.3; cursor: pointer; color: var(--ggf-text);
}
.kal-line b { display: block; font-weight: 800; }
.kal-line span { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; color: var(--ggf-muted); font-size: 10.5px; overflow: hidden; }
.kal-tk { display: inline-block; margin-left: 4px; font-weight: 800; color: var(--ggf-text); }
.kal-badge { display: inline-block; padding: 1px 7px; margin-left: 4px; border-radius: 999px; font-size: 10.5px; font-weight: 800; line-height: 1.5; }
.kal-badge.mundur { background: #fde2e2; color: #b42323; }
.kal-badge.maju { background: #dff3e4; color: #1e7e34; }
.kal-badge.custom { background: #e4ecff; color: #2b4fb3; }
:root[data-theme="dark"] .kal-badge.mundur { background: #4a1f1f; color: #ff9d9d; }
:root[data-theme="dark"] .kal-badge.maju { background: #1d3d27; color: #8fe0a5; }
:root[data-theme="dark"] .kal-badge.custom { background: #202c52; color: #a9bdff; }
.kal-riwayat { margin-top: 6px; padding: 8px 10px; border-radius: 12px; background: var(--ggf-surface-2, rgba(127,127,127,.08)); font-size: 12px; line-height: 1.5; }
.kal-riwayat b { font-weight: 800; }
.kal-hari-total { margin: 4px 0 8px; font-size: 12.5px; font-weight: 700; }
.kal-line.realisasi { background: var(--ggf-green-soft); border-left-color: var(--ggf-green); }
.kal-line.rencana { background: var(--ggf-gold-soft); border-left-color: var(--ggf-gold); }

.kal-agenda { border: 0.5px solid var(--ggf-line); border-radius: 18px; padding: 14px; max-height: 640px; overflow: auto; background: var(--ggf-surface); min-width: 0; }
.kal-agenda h4 { margin: 0 0 2px; font-size: 14.5px; }
.kal-agenda .kal-tglnote { font-size: 12px; color: #d63031; font-weight: 700; margin-bottom: 6px; }
.kal-agenda h5 { margin: 14px 0 6px; font-size: 12.5px; display: flex; align-items: center; gap: 7px; }
.kal-agenda h5 i { width: 10px; height: 10px; border-radius: 999px; display: inline-block; }
.kal-agenda h5 i.realisasi { background: var(--ggf-green); }
.kal-agenda h5 i.rencana { background: var(--ggf-gold); }
.kal-item { padding: 8px 10px; border-radius: 14px; border: 0.5px solid var(--ggf-line); margin-bottom: 6px; font-size: 12.5px; line-height: 1.45; }
.kal-item strong { font-size: 13.5px; }
.kal-item small { display: block; color: var(--ggf-muted); margin-top: 2px; }
.kal-item .kal-sel { font-size: 12.5px; }
.kal-warna.libur { background: #d63031; }
#kalTelatJudul::before { content: ""; display: inline-block; width: 11px; height: 11px; border-radius: 999px; background: #d63031; margin-right: 8px; vertical-align: -1px; }
#kalAgenda .kal-judul { font-size: 13.5px; overflow-wrap: anywhere; }
#kalAgenda .kal-sub { display: block; margin-top: 2px; font-size: 12px; color: var(--ggf-muted); overflow-wrap: anywhere; }
#kalAgenda .kal-sub b { color: var(--ggf-text); }
#kalAgenda .kal-tkinput { display: flex; align-items: center; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
#kalAgenda .kal-tkinput label { flex: 1 1 auto; margin: 0; font-size: 12px; font-weight: 700; min-width: 120px; }
#kalAgenda .kal-tkinput input[type="text"][data-u] { flex: 0 0 70px !important; width: 70px !important; min-width: 0 !important; height: 34px !important; min-height: 0 !important; padding: 0 8px !important; font-size: 13px !important; border-radius: 999px !important; text-align: center; box-sizing: border-box; }
#kalAgenda .kal-tkinput button { flex: 0 0 auto; width: auto !important; height: 34px; padding: 0 14px; font-size: 12px; border-radius: 999px; margin: 0; }
.kal-kosong { font-size: 12.5px; color: var(--ggf-muted); padding: 10px 2px; }

details.kal-telat { margin-top: 16px; border-top: 0.5px solid var(--ggf-line); padding-top: 12px; }
details.kal-telat > summary { cursor: pointer; font-weight: 800; font-size: 13.5px; color: #d63031; }
.kal-telat-wrap { max-height: 320px; overflow: auto; -webkit-overflow-scrolling: touch; margin-top: 10px; }
.kal-telat table { width: 100%; min-width: 640px; border-collapse: collapse; font-size: 12.5px; }
.kal-telat th, .kal-telat td { text-align: left; padding: 6px 8px; border-bottom: 0.5px solid var(--ggf-line); }
.kal-telat th { color: var(--ggf-muted); font-size: 12px; }

@media (max-width: 1200px) {
    .ggf-hero { grid-template-columns: 1fr; }
    .kal-body { grid-template-columns: minmax(0, 1fr) 310px; }
}
@media (max-width: 1100px) {
    .ggf-hero { grid-template-columns: 1fr; }
    .ggf-kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .kal-body { grid-template-columns: 1fr; }
    .kal-agenda { max-height: 480px; }
}
@media (max-width: 1024px) {
    .dash-filter-grid { grid-template-columns: 1fr 1fr; }
    .dash-charts-grid { grid-template-columns: 1fr; }
    .dash-chart-box.is-wide { grid-column: auto; }
    .dash-canvas-wrap { height: 295px; }
}
@media (max-width: 760px) {
    .kal-card { border-radius: 20px; padding: 14px; }
    .kal-alur, .kal-filter { grid-template-columns: 1fr; }
    .kal-head, .kal-grid { min-width: 500px; }
    .kal-cell { min-height: 76px; padding: 4px; }
    .kal-line { font-size: 10px; padding: 3px 5px; }
    .kal-line span { display: none; }
    .dash-filter-grid > div:last-child { grid-column: 1 / -1; flex-wrap: wrap; }
    .dash-filter-grid > div:last-child button { flex: 1 1 120px; border-radius: 999px; }
}
@media (max-width: 640px) {
    .ggf-weather-strip { border-radius: 18px; }
    .ggf-hero { border-radius: 20px; padding: 16px; gap: 14px; }
    .ggf-hero-title { font-size: 18px; }
    .ggf-analytics-card { border-radius: 20px; padding: 14px; }
    .dash-chart-box { border-radius: 16px; padding: 14px; }
    .dash-canvas-wrap { height: 260px; }
    .dash-filter-grid select { font-size: 16px; }
    .ggf-time-cal-grid, .dash-filter-grid, .ggf-kpi-grid { grid-template-columns: 1fr; }
    .ggf-kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .kal-top { flex-direction: column; align-items: flex-start; }
    .kal-nav { width: 100%; justify-content: space-between; }
    .kal-nav .kal-bulan { flex: 1 1 auto; min-width: 0; font-size: 13.5px; }
    .kal-clock-time { font-size: 22px; }
}
</style>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>

<div class="ggf-dash-wrap">
    <div class="ggf-weather-strip" id="ggfWeatherStrip">
        <div class="ggf-weather-top">
            <div class="ggf-weather-main">
                <span id="ggfWeatherIcon">🌤️</span>
                <span id="ggfWeatherCond">Memuat cuaca real-time...</span>
                <span class="ggf-weather-time" id="ggfWeatherTime"></span>
            </div>
            <div class="ggf-weather-items" id="ggfWeatherItems"></div>
        </div>
        <div class="ggf-weather-week" id="ggfWeatherWeek"></div>
    </div>

    <section class="ggf-hero">
        <div class="ggf-hero-left">
            <div>
                <span class="ggf-hero-badge">Activity Planning System · Great Giant Foods</span>
                <h2 class="ggf-hero-title">Dashboard Monitoring &amp; Perencanaan Aktivitas</h2>
                <p class="ggf-hero-desc">
                    Ringkasan luas area kerja per wilayah, ritme aktivitas, status tanaman, dan pekerjaan utama di Estate Plantation Group 1.
                </p>
            </div>
            <div class="ggf-kpi-grid">
                <div class="ggf-kpi-card">
                    <small>Total Data Aktivitas</small>
                    <strong><?= number_format($jumlahAktivitas, 0, ',', '.') ?></strong>
                </div>
                <div class="ggf-kpi-card">
                    <small>Total Lokasi</small>
                    <strong><?= number_format($jumlahLokasi, 0, ',', '.') ?></strong>
                </div>
                <div class="ggf-kpi-card">
                    <small>Jumlah Wilayah</small>
                    <strong><?= number_format(count($daftarWilayah), 0, ',', '.') ?></strong>
                </div>
                <div class="ggf-kpi-card">
                    <small>Jenis Aktivitas</small>
                    <strong><?= number_format(count($daftarAktivitas), 0, ',', '.') ?></strong>
                </div>
            </div>
        </div>

        <div class="ggf-time-cal-grid">
            <div class="ggf-clock-box">
                <span class="ggf-clock-label">Waktu Operasional</span>
                <div class="ggf-clock-time" id="ggfLiveClock">--:--:--</div>
                <div class="ggf-clock-date" id="ggfLiveDate">Memuat tanggal...</div>
            </div>

            <div class="ggf-cal-box">
                <div class="ggf-cal-header">
                    <span id="ggfCalMonthLabel">Kalender</span>
                    <span class="ggf-cal-tag">GGF PG 1</span>
                </div>
                <div class="ggf-cal-days">
                    <span>Min</span><span>Sen</span><span>Sel</span><span>Rab</span><span>Kam</span><span>Jum</span><span>Sab</span>
                </div>
                <div class="ggf-cal-dates" id="ggfCalDates"></div>
            </div>
        </div>
    </section>

    <section class="kal-card" id="kalCard">
        <div class="kal-top">
            <div>
                <h3>Kalender Kerja</h3>
                <div class="kal-sub">Apa yang sudah dikerjakan dan apa yang direncanakan, per tanggal. Klik tanggal untuk melihat rinciannya.</div>
            </div>
            <div class="kal-nav">
                <button type="button" id="kalPrev" aria-label="Bulan sebelumnya">&lsaquo;</button>
                <span class="kal-bulan" id="kalBulanLabel">-</span>
                <button type="button" id="kalNext" aria-label="Bulan berikutnya">&rsaquo;</button>
                <button type="button" id="kalHariIni">Hari ini</button>
            </div>
        </div>

        <div class="kal-alur">
            <div class="kal-langkah"><i class="kal-warna realisasi"></i><span><strong>Hijau = sudah dikerjakan.</strong> Diambil dari data SAP: tiap tanggal ada pekerjaan di blok tersebut.</span></div>
            <div class="kal-langkah"><i class="kal-warna rencana"></i><span><strong>Kuning = rencana.</strong> Tanggal mulai terakhir + siklus (<span id="kalSiklusTeks">30</span> hari), lalu ditulis tiap hari kerja selama durasi. <strong>(2/3)</strong> = hari ke-2 dari 3 hari. <strong>80 TK</strong> = total TK hari itu (rincian per lokasi ada di samping). <strong>+1</strong> = selesai mundur 1 hari, <strong>-1</strong> = maju 1 hari.</span></div>
            <div class="kal-langkah"><i class="kal-warna terlambat"></i><span><strong>Terlambat</strong> = seharusnya sudah mulai tetapi belum ada data. Tidak digambar di tanggal, lihat daftarnya di bawah kalender.</span></div>
            <div class="kal-langkah"><i class="kal-warna libur"></i><span><strong>Merah = Minggu / libur nasional.</strong> Tidak ada rencana di hari itu, jadwal otomatis lompat ke hari kerja berikutnya.</span></div>
            <div class="kal-contoh" id="kalContoh"></div>
        </div>

        <div class="kal-filter">
            <div>
                <label for="kalWilayah">Wilayah</label>
                <select id="kalWilayah">
                    <option value="">Semua Wilayah</option>
                    <?php foreach ($daftarWilayah as $wil): ?>
                        <option value="<?= h($wil) ?>"><?= h($wil) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="kalKasbun">Kasbun</label>
                <select id="kalKasbun">
                    <option value="">Semua Kasbun</option>
                    <?php foreach ($daftarKasbun as $kb): ?>
                        <?php $jmlLokKb = count($petaLokasiKasbun[(int) $kb['id']] ?? []); ?>
                        <option value="<?= (int) $kb['id'] ?>">
                            <?= h($kb['nama_tampil']) ?><?= $jmlLokKb > 0 ? ' (' . $jmlLokKb . ' lok)' : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="kalAktivitas">Jenis Aktivitas</label>
                <select id="kalAktivitas">
                    <option value="">Semua Aktivitas</option>
                    <?php foreach ($daftarAktivitas as $akt): ?>
                        <option value="<?= h($akt['deskripsi']) ?>"><?= h($akt['deskripsi']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="kalSiklus">Siklus Standar</label>
                <select id="kalSiklus">
                    <option value="30">30 hari</option>
                    <option value="45">45 hari</option>
                    <option value="60">60 hari</option>
                </select>
            </div>
        </div>
        <div class="kal-ringkas" id="kalRingkas"></div>

        <div class="kal-body">
            <div>
                <div class="kal-head"><span>Min</span><span>Sen</span><span>Sel</span><span>Rab</span><span>Kam</span><span>Jum</span><span>Sab</span></div>
                <div class="kal-grid" id="kalGrid"></div>
            </div>
            <aside class="kal-agenda" id="kalAgenda"></aside>
        </div>

        <details class="kal-telat" id="kalTelat" hidden>
            <summary id="kalTelatJudul">Terlambat</summary>
            <div class="kal-telat-wrap" id="kalTelatIsi"></div>
        </details>
    </section>

    <section class="ggf-analytics-card">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:14px;">
            <strong style="font-size:15.5px;color:var(--ggf-green-dark);">Filter &amp; Grafik Operasional Utama</strong>
            <span id="statusGrafik" style="background:var(--ggf-green-soft);color:var(--ggf-green-dark);border:1px solid var(--ggf-line);padding:4px 11px;border-radius:999px;font-size:12px;font-weight:700;">● Siap</span>
        </div>

        <div class="dash-filter-grid">
            <div>
                <label for="fBulan">1. Bulan</label>
                <select id="fBulan">
                    <option value="">Semua Bulan</option>
                    <?php foreach ($daftarBulan as $ym): ?>
                        <option value="<?= h($ym) ?>"><?= h(formatBulanID($ym)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label for="fWilayah">2. Wilayah</label>
                <select id="fWilayah">
                    <option value="">Semua Wilayah</option>
                    <?php foreach ($daftarWilayah as $wil): ?>
                        <option value="<?= h($wil) ?>"><?= h($wil) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label for="fAktivitas">3. Jenis Aktivitas</label>
                <select id="fAktivitas">
                    <option value="">-- Semua Jenis Aktivitas --</option>
                    <?php foreach ($daftarAktivitas as $akt): ?>
                        <option value="<?= h($akt['deskripsi']) ?>"><?= h($akt['deskripsi']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div style="display:flex;gap:8px;">
                <button type="button" id="btnFilter" class="ggf-btn ggf-btn-primary">Tampilkan</button>
                <button type="button" id="btnReset" class="ggf-btn ggf-btn-outline">Reset</button>
            </div>
        </div>

        <div class="dash-charts-grid">
            <div class="dash-chart-box">
                <div class="dash-chart-head">
                    <div>
                        <h4>1. Luas per Wilayah (Ha)</h4>
                        <p>Perbandingan luas area dan porsi tiap wilayah</p>
                    </div>
                    <span class="dash-pill gold" id="badgeTotalLuas">0 Ha</span>
                </div>
                <div class="dash-canvas-wrap"><canvas id="chartLuasWilayah"></canvas></div>
            </div>

            <div class="dash-chart-box">
                <div class="dash-chart-head">
                    <div>
                        <h4>2. Tren Pelaksanaan Aktivitas</h4>
                        <p id="subTren">Pergerakan jumlah aktivitas dari waktu ke waktu</p>
                    </div>
                    <span class="dash-pill" id="badgePeriode">Bulanan</span>
                </div>
                <div class="dash-canvas-wrap"><canvas id="chartTren"></canvas></div>
            </div>

            <div class="dash-chart-box">
                <div class="dash-chart-head">
                    <div>
                        <h4>3. Aktivitas Utama (Semua Jenis)</h4>
                        <p>Seluruh jenis pekerjaan diurutkan dari frekuensi realisasi terbanyak (bisa di-scroll)</p>
                    </div>
                    <span class="dash-pill" id="badgeTotalAktivitas">Semua Aktivitas</span>
                </div>
                <div class="dash-canvas-wrap is-scroll" id="wrapAktivitasUtama">
                    <div class="dash-canvas-inner" id="innerAktivitasUtama">
                        <canvas id="chartAktivitasUtama"></canvas>
                    </div>
                </div>
            </div>

            <div class="dash-chart-box">
                <div class="dash-chart-head">
                    <div>
                        <h4>4. Komposisi Status Tanaman</h4>
                        <p>Sebaran jumlah realisasi berdasarkan status tanaman</p>
                    </div>
                    <span class="dash-pill gold" id="badgeTotalStatus">0 Data</span>
                </div>
                <div class="dash-canvas-wrap"><canvas id="chartStatusTanaman"></canvas></div>
            </div>
        </div>
    </section>
</div>

<script>
// Cuaca Real-Time + Perkiraan 7 Hari (refresh tiap reload, aman saat offline)
(function () {
    const LAT = -4.82, LON = 105.22;
    const TTL = 2 * 60 * 1000;
    const elCond = document.getElementById('ggfWeatherCond');
    const elIcon = document.getElementById('ggfWeatherIcon');
    const elTime = document.getElementById('ggfWeatherTime');
    const elItems = document.getElementById('ggfWeatherItems');
    const elWeek = document.getElementById('ggfWeatherWeek');
    if (!elCond || !elItems) return;

    const kodeLabel = c => {
        if (c === 0) return ['☀️', 'Cerah'];
        if (c <= 2) return ['⛅', 'Cerah Berawan'];
        if (c === 3) return ['☁️', 'Berawan'];
        if (c <= 48) return ['🌫️', 'Berkabut'];
        if (c <= 67) return ['🌧️', 'Hujan'];
        if (c <= 82) return ['🌦️', 'Hujan Lokal'];
        return ['⛈️', 'Badai Petir'];
    };

    function renderWeather(cur) {
        const [ico, txt] = kodeLabel(Number(cur.weather_code || 0));
        elIcon.textContent = ico;
        elCond.textContent = 'Cuaca ' + txt;
        elTime.textContent = cur.time ? 'Data ' + cur.time.replace('T', ' ') + ' WIB' : '';
        elItems.innerHTML =
            '<span><strong>' + Number(cur.temperature_2m || 0).toFixed(1).replace('.', ',') + '°C</strong></span>' +
            '<span>Hujan <strong>' + Number(cur.precipitation || 0).toFixed(1).replace('.', ',') + ' mm</strong></span>' +
            '<span>Lembap <strong>' + Number(cur.relative_humidity_2m || 0) + '%</strong></span>' +
            '<span>Angin <strong>' + Number(cur.wind_speed_10m || 0).toFixed(1).replace('.', ',') + ' km/h</strong></span>';
    }

    function renderWeek(daily) {
        if (!elWeek || !daily || !Array.isArray(daily.time)) return;
        const hariID = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];
        elWeek.innerHTML = daily.time.slice(0, 7).map((tgl, i) => {
            const d = new Date(tgl + 'T00:00:00');
            const [ico] = kodeLabel(Number((daily.weather_code || [])[i] || 0));
            const tmax = Number((daily.temperature_2m_max || [])[i] || 0).toFixed(0);
            const tmin = Number((daily.temperature_2m_min || [])[i] || 0).toFixed(0);
            const hujan = Number((daily.precipitation_sum || [])[i] || 0).toFixed(1).replace('.', ',');
            return '<div class="ggf-weather-day">'
                + '<strong>' + hariID[d.getDay()] + ' ' + d.getDate() + '/' + (d.getMonth() + 1) + '</strong>'
                + '<div>' + ico + ' ' + tmin + '°–' + tmax + '°</div>'
                + '<small>' + hujan + ' mm</small>'
                + '</div>';
        }).join('');
    }

    async function loadWeather() {
        const ctrl = new AbortController();
        const timer = setTimeout(() => ctrl.abort(), 6000);
        const url = 'https://api.open-meteo.com/v1/forecast?latitude=' + LAT + '&longitude=' + LON +
            '&current=temperature_2m,relative_humidity_2m,precipitation,weather_code,wind_speed_10m' +
            '&daily=weather_code,temperature_2m_max,temperature_2m_min,precipitation_sum&forecast_days=7&timezone=Asia%2FJakarta&_=' + Date.now();
        try {
            const res = await fetch(url, { cache: 'no-store', signal: ctrl.signal });
            if (!res.ok) throw new Error('HTTP ' + res.status);
            const data = await res.json();
            if (data && data.current) {
                renderWeather(data.current);
                renderWeek(data.daily);
            } else {
                elCond.textContent = 'Cuaca tidak tersedia';
            }
        } catch (e) {
            elCond.textContent = 'Cuaca gagal dimuat (cek koneksi)';
        } finally {
            clearTimeout(timer);
        }
    }

    loadWeather();
    setInterval(loadWeather, TTL);
})();

// Jam Real-Time & Kalender
(function () {
    const clockEl = document.getElementById('ggfLiveClock');
    const dateEl  = document.getElementById('ggfLiveDate');
    const monthEl = document.getElementById('ggfCalMonthLabel');
    const datesEl = document.getElementById('ggfCalDates');

    function updateClock() {
        const now = new Date();
        if (clockEl) {
            clockEl.textContent = now.toLocaleTimeString('id-ID', {
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit',
                hour12: false
            }) + ' WIB';
        }
        if (dateEl) {
            dateEl.textContent = now.toLocaleDateString('id-ID', {
                weekday: 'long',
                day: 'numeric',
                month: 'long',
                year: 'numeric'
            });
        }
    }

    function renderCalendar() {
        if (!monthEl || !datesEl) return;
        const now = new Date();
        const year = now.getFullYear();
        const month = now.getMonth();
        const today = now.getDate();

        monthEl.textContent = now.toLocaleDateString('id-ID', { month: 'long', year: 'numeric' });

        const firstDay = new Date(year, month, 1).getDay();
        const daysInMonth = new Date(year, month + 1, 0).getDate();

        let html = '';
        for (let i = 0; i < firstDay; i++) {
            html += '<span></span>';
        }
        for (let d = 1; d <= daysInMonth; d++) {
            const cls = d === today ? 'ggf-cal-date is-today' : 'ggf-cal-date';
            html += '<span class="' + cls + '">' + d + '</span>';
        }
        datesEl.innerHTML = html;
    }

    updateClock();
    renderCalendar();
    setInterval(updateClock, 1000);
})();

// Kalender Kerja (realisasi + rencana)
(function () {
    const grid = document.getElementById('kalGrid');
    if (!grid) return;
    const lbl = document.getElementById('kalBulanLabel');
    const ring = document.getElementById('kalRingkas');
    const agenda = document.getElementById('kalAgenda');
    const contoh = document.getElementById('kalContoh');
    const telat = document.getElementById('kalTelat');
    const selW = document.getElementById('kalWilayah');
    const selK = document.getElementById('kalKasbun');
    const selA = document.getElementById('kalAktivitas');
    const selS = document.getElementById('kalSiklus');
    const PREVIEW = 2;
    const BLN = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    const pad = n => String(n).padStart(2, '0');
    let ym = (function () { const n = new Date(); return n.getFullYear() + '-' + pad(n.getMonth() + 1); })();
    let data = null;
    let dipilih = null;
    let tkLok = {};
    try { tkLok = JSON.parse(localStorage.getItem('ggf_kal_tk') || '{}') || {}; } catch (e) { tkLok = {}; }
    const simpanTk = () => { try { localStorage.setItem('ggf_kal_tk', JSON.stringify(tkLok)); } catch (e) {} };
    const angka = v => { const n = parseFloat(String(v).replace(',', '.')); return isNaN(n) || n <= 0 ? 0 : n; };
    const fmt = n => Number(n).toLocaleString('id-ID', { maximumFractionDigits: 1 });
    const badgeSelesai = e => e.j === 'rencana' && e.gs ? '<span class="kal-badge ' + (e.gs > 0 ? 'mundur' : 'maju') + '">' + (e.gs > 0 ? '+' : '') + e.gs + ' hari</span>' : '';

    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const toD = ymd => { const p = ymd.split('-'); return new Date(+p[0], +p[1] - 1, +p[2]); };
    const pendek = ymd => { const d = toD(ymd); return d.getDate() + ' ' + BLN[d.getMonth()]; };
    const panjang = ymd => toD(ymd).toLocaleDateString('id-ID', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
    const hariKe = e => e.d > 1 ? ' (' + e.k + '/' + e.d + ')' : '';

    function renderGrid() {
        const [Y, M] = ym.split('-').map(Number);
        lbl.textContent = new Date(Y, M - 1, 1).toLocaleDateString('id-ID', { month: 'long', year: 'numeric' });
        const first = new Date(Y, M - 1, 1).getDay();
        const dim = new Date(Y, M, 0).getDate();
        const hari = (data && data.hari) || {};
        const libur = (data && data.libur) || {};
        let html = '';
        for (let i = 0; i < first; i++) html += '<div class="kal-cell kosong"></div>';
        for (let d = 1; d <= dim; d++) {
            const key = ym + '-' + pad(d);
            const items = hari[key] || [];
            const dow = (first + d - 1) % 7;
            const namaLibur = libur[key] || (dow === 0 ? 'Minggu' : '');
            let baris = '';
            ['realisasi', 'rencana'].forEach(j => {
                const g = items.filter(e => e.j === j);
                if (!g.length) return;
                const pv = g.slice(0, PREVIEW).map(e => esc(e.l) + esc(hariKe(e)) + (e.j === 'rencana' && e.gs ? ' ' + (e.gs > 0 ? '+' : '') + e.gs : '')).join(', ') + (g.length > PREVIEW ? ' +' + (g.length - PREVIEW) : '');
                const tkSum = g.reduce((t, e) => t + (e.tk || 0), 0);
                baris += '<button type="button" class="kal-line ' + j + '"><b>' + (j === 'realisasi' ? 'Sudah' : 'Rencana') + ' (' + g.length + ')' + (tkSum ? ' · ' + tkSum + ' TK' : '') + '</b><span>' + pv + '</span></button>';
            });
            html += '<div class="kal-cell' + (key === (data && data.hari_ini) ? ' hari-ini' : '') + (namaLibur ? ' libur' : '') + (key === dipilih ? ' dipilih' : '') + '" data-tgl="' + key + '">'
                + '<div class="kal-num"><span>' + d + '</span>' + (namaLibur ? '<span class="kal-libur-nama">' + esc(namaLibur) + '</span>' : '') + '</div>' + baris + '</div>';
        }
        grid.innerHTML = html;
    }

    function renderAgenda() {
        if (!dipilih) { agenda.innerHTML = '<div class="kal-kosong">Klik sebuah tanggal untuk melihat pekerjaannya.</div>'; return; }
        const items = (data && data.hari && data.hari[dipilih]) || [];
        const libur = (data && data.libur) || {};
        const dow = toD(dipilih).getDay();
        let h = '<h4>' + esc(panjang(dipilih)) + '</h4>';
        if (libur[dipilih]) h += '<div class="kal-tglnote">Libur: ' + esc(libur[dipilih]) + ' (rencana dilompati)</div>';
        else if (dow === 0) h += '<div class="kal-tglnote">Hari Minggu (rencana dilompati)</div>';
        const blok = (j, judul) => {
            const g = items.filter(e => e.j === j);
            if (!g.length) return '';
            let out = '<h5><i class="' + j + '"></i>' + judul + ' · ' + g.length + ' blok</h5>';
            g.forEach(e => {
                out += '<div class="kal-item"><div class="kal-judul"><strong>' + esc(e.l) + '</strong> &middot; ' + esc(e.a) + ' ' + badgeSelesai(e) + '</div>'
                    + '<div class="kal-sub">Kasbun: <b>' + esc(e.kb_nama || 'Belum terpetakan') + '</b></div>'
                    + '<div class="kal-sub">' + (e.d > 1 ? 'Hari ke-' + e.k + ' dari ' + e.d : '1 hari') + (e.tk ? ' &middot; <b>' + e.tk + ' TK</b>' : '') + '</div>';
                if (j === 'realisasi') {
                    if (e.tkt && e.k === e.d) out += '<div class="kal-sub">Selesai dengan total <b>' + e.tkt + ' TK</b></div>';
                } else if (e.tkt) {
                    if (e.gs) out += '<div class="kal-sub" style="color:' + (e.gs > 0 ? '#d63031' : '#1e7e34') + ';">' + (e.gm > 0 ? 'Antri: mandor kebun ' + esc(e.kb) + ' masih di lokasi lain, mulai mundur ' + e.gm + ' hari' : '') + (e.c ? (e.gm > 0 ? ' &middot; ' : '') + 'TK diubah, selesai ' + (e.gs > 0 ? 'mundur ' + e.gs : 'maju ' + (-e.gs)) + ' hari' : '') + '</div>';
                    out += '<div class="kal-sub">Terakhir: <b>' + e.tkp + ' TK</b>' + (e.durp ? ' dalam ' + e.durp + ' hari (' + fmt(e.tkp / e.durp) + ' TK/hari)' : '') + '</div>'
                        + '<div class="kal-tkinput" style="display:flex;align-items:center;gap:6px;margin-top:8px;"><label style="flex:1;margin:0;font-size:12px;font-weight:700;">TK berangkat/hari</label><input type="text" inputmode="decimal" style="flex:0 0 70px !important;width:70px !important;min-width:0 !important;height:34px !important;min-height:0 !important;padding:0 8px !important;font-size:13px !important;border-radius:999px !important;text-align:center;box-sizing:border-box;" data-u="' + esc(e.u) + '" value="' + (tkLok[e.u] || '') + '" placeholder="' + fmt(e.tkh) + '">'
                        + '<button type="button" style="width:auto !important;height:34px;padding:0 14px;font-size:12px;border-radius:999px;margin:0;" data-tk-simpan data-u="' + esc(e.u) + '">OK</button>' + (tkLok[e.u] ? '<button type="button" style="width:auto !important;height:34px;padding:0 14px;font-size:12px;border-radius:999px;margin:0;" data-tk-hapus data-u="' + esc(e.u) + '">Reset</button>' : '') + '</div>';
                }
                out += '</div>';
            });
            return out;
        };
        const isi = blok('realisasi', 'Sudah dikerjakan') + blok('rencana', 'Rencana');
        agenda.innerHTML = h + (isi || '<div class="kal-kosong">Tidak ada pekerjaan tercatat atau direncanakan pada tanggal ini.</div>');
    }

    function renderContoh() {
        contoh.innerHTML = '';
    }

    function renderTelat() {
        const list = (data && data.terlambat) || [];
        if (!list.length) { telat.hidden = true; return; }
        telat.hidden = false;
        document.getElementById('kalTelatJudul').textContent = 'Terlambat: ' + list.length + ' blok seharusnya sudah mulai tapi belum ada data (klik untuk membuka)';
        let rows = '';
        list.forEach(e => {
            rows += '<tr><td><strong>' + esc(e.l) + '</strong></td><td>' + esc(e.a) + '</td><td>' + esc(e.w) + '</td><td>' + esc(pendek(e.sejak)) + ' ' + toD(e.sejak).getFullYear() + '</td><td>' + e.hari + ' hari</td><td>' + e.d + ' hari</td><td>' + (e.tkt ? e.tkt + ' TK<small style="display:block;color:var(--ggf-muted);">' + fmt(e.tkt / Math.max(1, e.dtk || e.d)) + ' TK/hari</small>' : '-') + '</td></tr>';
        });
        document.getElementById('kalTelatIsi').innerHTML = '<table><thead><tr><th>Lokasi</th><th>Aktivitas</th><th>Wilayah</th><th>Seharusnya mulai</th><th>Terlambat</th><th>Lama kerja</th><th>TK terakhir</th></tr></thead><tbody>' + rows + '</tbody></table>';
    }

    // Rata-rata TK per hari kerja dari histori 30 hari terakhir (data aktivitas), mengikuti filter kalender
    let rataEl = null, rataKunci = '';
    async function muatRataTk() {
        if (!rataEl) {
            rataEl = document.createElement('div');
            rataEl.id = 'kalRataTk';
            rataEl.style.cssText = 'margin:10px 0 0;padding:12px 16px;border-radius:16px;background:var(--ggf-green-soft);border:0.5px solid var(--ggf-line);border-left:4px solid var(--ggf-green);display:flex;align-items:center;gap:16px;flex-wrap:wrap;';
            ring.parentNode.insertBefore(rataEl, ring.nextSibling);
        }
        const qs = new URLSearchParams({ ajax_rata_tk: '1', bulan: ym, wilayah: selW.value, kasbun: selK ? selK.value : '', aktivitas: selA.value });
        const kunci = qs.toString();
        if (kunci === rataKunci) return;
        rataKunci = kunci;
        try {
            const res = await fetch('index.php?' + kunci, { credentials: 'same-origin' });
            const j = await res.json();
            if (kunci !== rataKunci) return;
            if (j.masa_depan) { rataEl.innerHTML = '<b>Rata-rata TK per hari:</b> bulan ini belum berjalan, belum ada data.'; return; }
            if (j.error || !j.total_tk) { rataEl.innerHTML = '<b>Rata-rata TK per hari:</b> belum ada data TK bulan ini.'; return; }
            rataEl.innerHTML = '<div style="font-weight:800;font-size:14px;">Rata-rata TK per hari<div style="font-weight:600;font-size:11.5px;color:var(--ggf-muted);">Histori ' + esc(pendek(j.awal)) + ' - ' + esc(pendek(j.akhir)) + '</div></div>'
                + '<div style="font-size:26px;font-weight:800;line-height:1;color:var(--ggf-green-text, var(--ggf-text));">' + fmt(j.rata) + ' <span style="font-size:13px;font-weight:700;">TK/hari</span></div>'
                + '<div style="font-size:12px;color:var(--ggf-muted);">' + fmt(j.total_tk) + ' TK &divide; ' + j.hari_kerja + ' hari kerja</div>';
        } catch (e) { rataEl.textContent = ''; }
    }

    function render() {
        document.getElementById('kalSiklusTeks').textContent = selS.value;
        if (data && data.ringkas) {
            const r = data.ringkas;
            let t = r.realisasi + ' blok sudah dikerjakan · ' + r.rencana + ' blok direncanakan di bulan ini' + (r.mundur ? ' · ' + r.mundur + ' mundur' : '') + (r.maju ? ' · ' + r.maju + ' maju' : '');
            const [Y, M] = ym.split('-').map(Number);
            const akhir = ym + '-' + pad(new Date(Y, M, 0).getDate());
            let kecil = '';
            if (data.batas_rencana && akhir > data.batas_rencana) kecil = ' · rencana hanya dihitung sampai ' + pendek(data.batas_rencana) + ' ' + toD(data.batas_rencana).getFullYear();
            ring.innerHTML = esc(t) + (kecil ? '<small>' + esc(kecil) + '</small>' : '');
            muatRataTk();
        } else {
            ring.textContent = '';
        }
        renderGrid();
        renderAgenda();
        renderContoh();
        renderTelat();
        tandaiKalenderHero();
    }

    function tandaiKalenderHero() {
        const heroDates = document.querySelectorAll('#ggfCalDates .ggf-cal-date');
        const n = new Date();
        const nowYm = n.getFullYear() + '-' + pad(n.getMonth() + 1);
        heroDates.forEach(el => el.classList.remove('ada-real', 'ada-rencana', 'is-libur'));
        if (!data || ym !== nowYm) return;
        heroDates.forEach(el => {
            const key = ym + '-' + pad(parseInt(el.textContent, 10));
            const items = data.hari[key] || [];
            const dow = new Date(+ym.slice(0, 4), +ym.slice(5, 7) - 1, parseInt(el.textContent, 10)).getDay();
            if (dow === 0 || (data.libur && data.libur[key])) el.classList.add('is-libur');
            if (items.some(e => e.j === 'realisasi')) el.classList.add('ada-real');
            if (items.some(e => e.j === 'rencana')) el.classList.add('ada-rencana');
        });
    }

    function pilihAwal() {
        const hariIni = data && data.hari_ini;
        if (dipilih && dipilih.slice(0, 7) === ym) return;
        if (hariIni && hariIni.slice(0, 7) === ym) { dipilih = hariIni; return; }
        const k = data && data.hari ? Object.keys(data.hari)[0] : null;
        dipilih = k || ym + '-01';
    }

    async function muat() {
        ring.textContent = 'Memuat...';
        const qs = new URLSearchParams({ ajax_kalender: '1', bulan: ym, wilayah: selW.value, kasbun: selK ? selK.value : '', aktivitas: selA.value, siklus: selS.value, mandor: 1, tk_lokasi: JSON.stringify(tkLok) });
        try {
            const res = await fetch('index.php?' + qs.toString());
            data = await res.json();
            if (data.error) { data = null; }
        } catch (e) {
            data = null;
        }
        if (!data) ring.textContent = 'Kalender gagal dimuat';
        pilihAwal();
        render();
    }

    function geser(n) {
        const [Y, M] = ym.split('-').map(Number);
        const d = new Date(Y, M - 1 + n, 1);
        ym = d.getFullYear() + '-' + pad(d.getMonth() + 1);
        muat();
    }

    document.getElementById('kalPrev').addEventListener('click', () => geser(-1));
    document.getElementById('kalNext').addEventListener('click', () => geser(1));
    document.getElementById('kalHariIni').addEventListener('click', () => {
        const n = new Date();
        ym = n.getFullYear() + '-' + pad(n.getMonth() + 1);
        muat();
    });
    [selW, selK, selA, selS].filter(Boolean).forEach(el => el.addEventListener('change', muat));
    agenda.addEventListener('click', ev => {
        const b = ev.target.closest('[data-tk-simpan],[data-tk-hapus]');
        if (!b) return;
        const u = b.getAttribute('data-u');
        if (b.hasAttribute('data-tk-hapus')) delete tkLok[u];
        else {
            const v = angka(agenda.querySelector('input[data-u="' + CSS.escape(u) + '"]').value);
            if (v) tkLok[u] = v; else delete tkLok[u];
        }
        simpanTk();
        muat();
    });
    grid.addEventListener('click', ev => {
        const c = ev.target.closest('.kal-cell[data-tgl]');
        if (!c) return;
        dipilih = c.getAttribute('data-tgl');
        renderGrid();
        renderAgenda();
    });

    muat();
})();

let cLuasWil, cTren, cAktUtama, cStatus;

const elBulan     = document.getElementById('fBulan');
const elWilayah   = document.getElementById('fWilayah');
const elAktivitas = document.getElementById('fAktivitas');
const elStatus    = document.getElementById('statusGrafik');

function formatAngka(val, maxDec = 2) {
    return Number(val || 0).toLocaleString('id-ID', {
        minimumFractionDigits: 0,
        maximumFractionDigits: maxDec
    });
}

function buatGradasiVertikal(ctx, warnaAtas, warnaBawah) {
    const g = ctx.createLinearGradient(0, 0, 0, 260);
    g.addColorStop(0, warnaAtas);
    g.addColorStop(1, warnaBawah);
    return g;
}

async function loadCharts() {
    elStatus.textContent = '⏳ Memuat...';
    const qs = new URLSearchParams({
        ajax_chart: '1',
        bulan: elBulan.value,
        wilayah: elWilayah.value,
        aktivitas: elAktivitas.value
    });

    try {
        const res = await fetch('index.php?' + qs.toString());
        const d = await res.json();

        document.getElementById('badgeTotalLuas').textContent = formatAngka(d.total_ha || 0, 2) + ' Ha';

        const isBulanDipilih = Boolean(elBulan.value);
        document.getElementById('badgePeriode').textContent = isBulanDipilih ? 'Harian' : 'Bulanan';
        document.getElementById('subTren').textContent = isBulanDipilih
            ? 'Pergerakan aktivitas per tanggal pada bulan terpilih'
            : 'Pergerakan aktivitas dari bulan ke bulan';

        const isMobile = window.innerWidth < 640;

        const wilRows = d.luas_wilayah || [];
        const elWil = document.getElementById('chartLuasWilayah');
        if (cLuasWil) cLuasWil.destroy();
        cLuasWil = new Chart(elWil, {
            type: 'bar',
            data: {
                labels: wilRows.map(r => r.label),
                datasets: [{
                    label: 'Luas (Ha)',
                    data: wilRows.map(r => Number(r.total)),
                    backgroundColor: buatGradasiVertikal(elWil.getContext('2d'), '#259640', '#145b25'),
                    borderRadius: 8,
                    maxBarThickness: 64
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: '#14331c',
                        padding: 10,
                        cornerRadius: 8,
                        callbacks: {
                            label: (ctx) => {
                                const item = wilRows[ctx.dataIndex] || {};
                                const p = item.persen !== undefined ? ` (${formatAngka(item.persen, 1)}%)` : '';
                                return ' Luas: ' + formatAngka(ctx.parsed.y, 2) + ' Ha' + p;
                            }
                        }
                    }
                },
                scales: {
                    x: { grid: { display: false }, ticks: { maxRotation: isMobile ? 45 : 0, font: { size: isMobile ? 10 : 11.5 } } },
                    y: { beginAtZero: true, grid: { color: '#eef4ef' }, ticks: { callback: (v) => v + ' Ha' } }
                }
            }
        });

        const trenRows = d.tren || [];
        const elTren = document.getElementById('chartTren');
        if (cTren) cTren.destroy();
        cTren = new Chart(elTren, {
            type: 'line',
            data: {
                labels: trenRows.map(r => r.label),
                datasets: [{
                    label: 'Aktivitas',
                    data: trenRows.map(r => Number(r.total)),
                    borderColor: '#e09f00',
                    backgroundColor: buatGradasiVertikal(elTren.getContext('2d'), 'rgba(245, 184, 0, 0.32)', 'rgba(245, 184, 0, 0.02)'),
                    fill: true,
                    tension: 0.35,
                    pointRadius: 4,
                    pointHoverRadius: 6,
                    pointBackgroundColor: '#ffffff',
                    pointBorderColor: '#d49400',
                    pointBorderWidth: 2.5
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: '#14331c',
                        padding: 10,
                        cornerRadius: 8,
                        callbacks: { label: (ctx) => ' Jumlah: ' + formatAngka(ctx.parsed.y, 0) + ' aktivitas' }
                    }
                },
                scales: {
                    x: { grid: { display: false }, ticks: { maxRotation: isMobile ? 45 : 0, font: { size: isMobile ? 10 : 11.5 } } },
                    y: { beginAtZero: true, grid: { color: '#eef4ef' }, ticks: { precision: 0 } }
                }
            }
        });

        const aktRows = d.ranking_aktivitas || [];
        const innerAkt = document.getElementById('innerAktivitasUtama');
        const elAkt = document.getElementById('chartAktivitasUtama');
        document.getElementById('badgeTotalAktivitas').textContent = formatAngka(aktRows.length, 0) + ' Aktivitas';
        if (innerAkt) innerAkt.style.height = Math.max(320, aktRows.length * 30) + 'px';

        if (cAktUtama) cAktUtama.destroy();
        cAktUtama = new Chart(elAkt, {
            type: 'bar',
            data: {
                labels: aktRows.map(r => r.label),
                datasets: [{
                    label: 'Jumlah',
                    data: aktRows.map(r => Number(r.total)),
                    backgroundColor: '#1e7e34',
                    hoverBackgroundColor: '#145b25',
                    borderRadius: 7,
                    barPercentage: 0.72
                }]
            },
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: '#14331c',
                        padding: 10,
                        cornerRadius: 8,
                        callbacks: { label: (ctx) => ' Realisasi: ' + formatAngka(ctx.parsed.x, 0) + ' kali tercatat' }
                    }
                },
                scales: {
                    x: { beginAtZero: true, grid: { color: '#eef4ef' }, ticks: { precision: 0 } },
                    y: { grid: { display: false }, ticks: { font: { size: isMobile ? 10 : 11.5, weight: '600' } } }
                }
            }
        });

        const stRows = d.status_tanaman || [];
        const totalSt = stRows.reduce((acc, r) => acc + Number(r.total || 0), 0);
        document.getElementById('badgeTotalStatus').textContent = formatAngka(totalSt, 0) + ' Data';

        const paletteStatus = ['#1e7e34', '#e09f00', '#2b9348', '#55a630', '#80b918', '#aacc00', '#6c757d'];
        const elSt = document.getElementById('chartStatusTanaman');
        if (cStatus) cStatus.destroy();
        cStatus = new Chart(elSt, {
            type: 'doughnut',
            data: {
                labels: stRows.map(r => r.label),
                datasets: [{
                    data: stRows.map(r => Number(r.total)),
                    backgroundColor: stRows.map((_, idx) => paletteStatus[idx % paletteStatus.length]),
                    borderColor: '#ffffff',
                    borderWidth: 2
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '58%',
                plugins: {
                    legend: {
                        position: isMobile ? 'bottom' : 'right',
                        labels: { boxWidth: 12, padding: isMobile ? 8 : 12, font: { size: isMobile ? 10.5 : 11.5, weight: '600' } }
                    },
                    tooltip: {
                        backgroundColor: '#14331c',
                        padding: 10,
                        cornerRadius: 8,
                        callbacks: {
                            label: (ctx) => {
                                const val = Number(ctx.parsed || 0);
                                const pct = totalSt > 0 ? ((val / totalSt) * 100).toFixed(1) : '0.0';
                                return ` ${ctx.label}: ${formatAngka(val, 0)} (${pct}%)`;
                            }
                        }
                    }
                }
            }
        });

        elStatus.textContent = '● Data Valid';
    } catch (e) {
        elStatus.textContent = '⚠ Gagal memuat';
    }
}

elBulan.addEventListener('change', loadCharts);
elWilayah.addEventListener('change', loadCharts);
elAktivitas.addEventListener('change', loadCharts);
document.getElementById('btnFilter').addEventListener('click', loadCharts);
document.getElementById('btnReset').addEventListener('click', () => {
    elBulan.value = '';
    elWilayah.value = '';
    elAktivitas.value = '';
    loadCharts();
});

loadCharts();
</script>
a
<?php renderGgfFooter(); ?>