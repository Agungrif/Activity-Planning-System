<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/layout.php';

$scopePath = __DIR__ . '/includes/scope_wilayah.php';
if (is_file($scopePath)) {
    require_once $scopePath;
}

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

function adaKolomWilayahActivities(PDO $pdo): bool {
    static $ada = null;
    if ($ada !== null) return $ada;
    try {
        $kol = $pdo->query("SHOW COLUMNS FROM activities")->fetchAll(PDO::FETCH_COLUMN);
        $ada = in_array('wilayah_id', $kol, true);
    } catch (Throwable $e) {
        $ada = false;
    }
    return $ada;
}

function scopeWilayahDashboard(PDO $pdo, string $alias = 'a', string $prefix = 'scope_w'): array {
    if (function_exists('buildScopeWilayahWhere')) {
        $res = buildScopeWilayahWhere($pdo, $alias, $prefix);
        if (!array_key_exists('wilayah_id', $res)) {
            $u = $_SESSION['user_login'] ?? [];
            $res['wilayah_id'] = is_array($u) ? (int) ($u['wilayah_id'] ?? 0) : 0;
        }
        return $res;
    }

    $u = $_SESSION['user_login'] ?? [];
    $uid = is_array($u) ? (int) ($u['id'] ?? $u['user_id'] ?? 0) : 0;
    $wilId = is_array($u) ? (int) ($u['wilayah_id'] ?? 0) : 0;

    if (adaKolomWilayahActivities($pdo) && $wilId > 0) {
        $col = ($alias !== '' ? $alias . '.' : '') . 'wilayah_id';
        $ph = ':' . $prefix . '_wil';
        return ['sql' => "{$col} = {$ph}", 'params' => [$ph => $wilId], 'wilayah_id' => $wilId];
    }
    if ($uid > 0) {
        $col = ($alias !== '' ? $alias . '.' : '') . 'user_id';
        $ph = ':' . $prefix . '_uid';
        return ['sql' => "{$col} = {$ph}", 'params' => [$ph => $uid], 'wilayah_id' => $wilId];
    }
    return ['sql' => '1 = 0', 'params' => [], 'wilayah_id' => 0];
}

$colTgl = deteksiKolomTanggal($pdo);

// Endpoint AJAX JSON untuk kalender realisasi + rencana (hanya membaca data)
if (isset($_GET['ajax_kalender'])) {
    header('Content-Type: application/json; charset=utf-8');
    require_once __DIR__ . '/includes/kalender_rencana.php';
    require_once __DIR__ . '/includes/hari_libur.php';

    $bulanKal   = trim($_GET['bulan'] ?? '');
    $wilayahKal = trim($_GET['wilayah'] ?? '');
    if (strtoupper($wilayahKal) === 'AP1') {
        $wilayahKal = '';
    }
    $aktKal     = trim($_GET['aktivitas'] ?? '');
    $kasbunKal  = (int) ($_GET['kasbun'] ?? 0);
    $siklusKal  = (int) ($_GET['siklus'] ?? 30);
    if (!in_array($siklusKal, [30, 45, 60], true)) {
        $siklusKal = 30;
    }
    if (!preg_match('/^\d{4}-\d{2}$/', $bulanKal)) {
        $bulanKal = date('Y-m');
    }

    $scopeKal = scopeWilayahDashboard($pdo, 'a', 'kal_w');
    $opsiKal = [
        'mandor'     => (int) ($_GET['mandor'] ?? 1),
        'tk_global'  => (float) str_replace(',', '.', (string) ($_GET['tk_global'] ?? '0')),
        'tk_lokasi'  => [],
        'wilayah_id' => $scopeKal['wilayah_id'],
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
    if (strtoupper($wilayahRt) === 'AP1') {
        $wilayahRt = '';
    }
    $aktRt     = trim($_GET['aktivitas'] ?? '');
    $kasbunRt  = (int) ($_GET['kasbun'] ?? 0);
    $bulanRt   = trim($_GET['bulan'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}$/', $bulanRt)) { $bulanRt = date('Y-m'); }
    $hariIniRt = new DateTimeImmutable('today');
    $awalRt    = DateTimeImmutable::createFromFormat('!Y-m-d', $bulanRt . '-01');
    $akhirRt   = $awalRt->modify('last day of this month');
    if ($akhirRt > $hariIniRt) { $akhirRt = $hariIniRt; }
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

        $scopeRt = scopeWilayahDashboard($pdo, 'a', 'rt_w');
        $whereRt = ["DATE($colTgl) BETWEEN :awal AND :akhir", $scopeRt['sql']];
        $paramRt = array_merge([
            'awal'  => $awalRt->format('Y-m-d'),
            'akhir' => $akhirRt->format('Y-m-d'),
        ], $scopeRt['params']);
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
    if (strtoupper($wilayah) === 'AP1') {
        $wilayah = '';
    }
    $aktivitas = trim($_GET['aktivitas'] ?? '');

    $scopeCh = scopeWilayahDashboard($pdo, 'a', 'ch_w');
    $where  = [
        $scopeCh['sql'],
        "$colTgl IS NOT NULL",
        "TRIM(CAST($colTgl AS CHAR)) <> ''",
        "TRIM(CAST($colTgl AS CHAR)) NOT LIKE '0000-00-00%'"
    ];
    $params = $scopeCh['params'];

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

$scopeMain = scopeWilayahDashboard($pdo, 'a', 'main_w');

$stAct = $pdo->prepare("SELECT COUNT(*) FROM activities a WHERE " . $scopeMain['sql']);
$stAct->execute($scopeMain['params']);
$jumlahAktivitas = (int) $stAct->fetchColumn();

$stLok = $pdo->prepare("SELECT COUNT(DISTINCT a.lokasi) FROM activities a WHERE " . $scopeMain['sql'] . " AND a.lokasi IS NOT NULL AND a.lokasi <> ''");
$stLok->execute($scopeMain['params']);
$jumlahLokasi = (int) $stLok->fetchColumn();

$stBln = $pdo->prepare("
    SELECT DISTINCT DATE_FORMAT($colTgl, '%Y-%m') AS ym
    FROM activities a
    LEFT JOIN sap_records sr ON sr.activity_id = a.id
    WHERE " . $scopeMain['sql'] . "
      AND $colTgl IS NOT NULL AND TRIM(CAST($colTgl AS CHAR)) <> '' AND TRIM(CAST($colTgl AS CHAR)) NOT LIKE '0000-00-00%'
    ORDER BY ym DESC
");
$stBln->execute($scopeMain['params']);
$daftarBulan = $stBln->fetchAll(PDO::FETCH_COLUMN);

$stWil = $pdo->prepare("
    SELECT DISTINCT a.wilayah
    FROM activities a
    WHERE " . $scopeMain['sql'] . "
      AND a.wilayah IS NOT NULL AND a.wilayah <> ''
    ORDER BY a.wilayah ASC
");
$stWil->execute($scopeMain['params']);
$daftarWilayah = $stWil->fetchAll(PDO::FETCH_COLUMN);

$stAkt = $pdo->prepare("
    SELECT a.deskripsi, COUNT(*) AS jml
    FROM activities a
    WHERE " . $scopeMain['sql'] . "
      AND a.deskripsi IS NOT NULL AND a.deskripsi <> ''
    GROUP BY a.deskripsi
    ORDER BY jml DESC, a.deskripsi ASC
");
$stAkt->execute($scopeMain['params']);
$daftarAktivitas = $stAkt->fetchAll(PDO::FETCH_ASSOC);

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
    cursor: pointer;
    text-decoration: none;
    display: block;
}
.ggf-cal-date:hover {
    background: var(--ggf-green-soft);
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
.dash-filter-grid > div { min-width: 0; }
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
.dash-chart-head > div { min-width: 0; }
.dash-chart-box h4 {
    margin: 0 0 3px;
    font-size: 15px;
    font-weight: 700;
    letter-spacing: -0.015em;
    color: var(--ggf-green-dark);
}
.dash-chart-box p { margin: 0; font-size: 12px; color: var(--ggf-muted); }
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
.dash-canvas-wrap { position: relative; height: 340px; width: 100%; }
.dash-canvas-wrap.is-scroll {
    overflow-y: auto;
    overflow-x: hidden;
    padding-right: 6px;
    -webkit-overflow-scrolling: touch;
    overscroll-behavior: contain;
}
.dash-canvas-inner { position: relative; width: 100%; min-height: 320px; }

@media (max-width: 1200px) { .ggf-hero { grid-template-columns: 1fr; } }
@media (max-width: 1100px) {
    .ggf-hero { grid-template-columns: 1fr; }
    .ggf-kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 1024px) {
    .dash-filter-grid { grid-template-columns: 1fr 1fr; }
    .dash-charts-grid { grid-template-columns: 1fr; }
    .dash-chart-box.is-wide { grid-column: auto; }
    .dash-canvas-wrap { height: 295px; }
}
@media (max-width: 760px) {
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

// Jam Real-Time & Kalender Hero (klik tanggal langsung ke kalender forecast.php)
(function () {
    const clockEl = document.getElementById('ggfLiveClock');
    const dateEl  = document.getElementById('ggfLiveDate');
    const monthEl = document.getElementById('ggfCalMonthLabel');
    const datesEl = document.getElementById('ggfCalDates');
    const pad = n => String(n).padStart(2, '0');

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
        const ym = year + '-' + pad(month + 1);

        monthEl.textContent = now.toLocaleDateString('id-ID', { month: 'long', year: 'numeric' });

        const firstDay = new Date(year, month, 1).getDay();
        const daysInMonth = new Date(year, month + 1, 0).getDate();

        let html = '';
        for (let i = 0; i < firstDay; i++) {
            html += '<span></span>';
        }
        for (let d = 1; d <= daysInMonth; d++) {
            const ymd = ym + '-' + pad(d);
            const cls = d === today ? 'ggf-cal-date is-today' : 'ggf-cal-date';
            const href = 'forecast.php?hitung=1&tgl_acuan=' + encodeURIComponent(ymd) + '&kal_bulan=' + encodeURIComponent(ym) + '&kal_tgl=' + encodeURIComponent(ymd) + '#kalCard';
            html += '<a class="' + cls + '" data-tgl="' + ymd + '" href="' + href + '">' + d + '</a>';
        }
        datesEl.innerHTML = html;
    }

    async function tandaiKalenderHero() {
        const heroDates = document.querySelectorAll('#ggfCalDates .ggf-cal-date');
        if (!heroDates.length) return;
        const n = new Date();
        const nowYm = n.getFullYear() + '-' + pad(n.getMonth() + 1);
        try {
            const res = await fetch('index.php?ajax_kalender=1&bulan=' + encodeURIComponent(nowYm), { credentials: 'same-origin' });
            const data = await res.json();
            if (!data || !data.hari) return;
            heroDates.forEach(el => {
                const key = el.getAttribute('data-tgl') || (nowYm + '-' + pad(parseInt(el.textContent, 10)));
                const items = data.hari[key] || [];
                const dow = new Date(+nowYm.slice(0, 4), +nowYm.slice(5, 7) - 1, parseInt(el.textContent, 10)).getDay();
                if (dow === 0 || (data.libur && data.libur[key])) el.classList.add('is-libur');
                if (items.some(e => e.j === 'realisasi')) el.classList.add('ada-real');
                if (items.some(e => e.j === 'rencana')) el.classList.add('ada-rencana');
            });
        } catch (e) {}
    }

    updateClock();
    renderCalendar();
    tandaiKalenderHero();
    setInterval(updateClock, 1000);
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
        const res = await fetch('index.php?' + qs.toString(), { credentials: 'same-origin' });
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
<?php renderGgfFooter(); ?>