<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/layout.php';

$scopePathLA = __DIR__ . '/includes/scope_wilayah.php';
if (is_file($scopePathLA)) {
    require_once $scopePathLA;
}

function h($value): string {
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function formatTanggalID(?string $tgl): string {
    if (!$tgl || $tgl === '0000-00-00' || $tgl === '-') {
        return '-';
    }
    $parts = explode('-', trim($tgl));
    if (count($parts) === 3 && strlen($parts[0]) === 4) {
        return $parts[2] . '-' . $parts[1] . '-' . $parts[0];
    }
    return $tgl;
}

function laTableExists(PDO $pdo, string $table): bool {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_name = ?
    ");
    $stmt->execute([$table]);
    return (int) $stmt->fetchColumn() > 0;
}

function laHasColumn(PDO $pdo, string $table, string $column): bool {
    static $cache = [];
    $key = $table . '.' . $column;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_COLUMN);
        $cache[$key] = in_array($column, $cols, true);
    } catch (Throwable $e) {
        $cache[$key] = false;
    }
    return $cache[$key];
}

function normLokasiLA(string $lok): string {
    return strtoupper(preg_replace('/\s+/', ' ', trim($lok)) ?? '');
}

function laScopeWhere(PDO $pdo, string $alias = 'a', string $prefix = 'la_w'): array {
    $userLogin = $_SESSION['user_login'] ?? [];
    $adaWilCol = laHasColumn($pdo, 'activities', 'wilayah_id');

    if (function_exists('buildScopeWilayahWhere')) {
        $res = buildScopeWilayahWhere($pdo, $alias, $prefix);
        if (!array_key_exists('wilayah_id', $res)) {
            $res['wilayah_id'] = is_array($userLogin) ? (int) ($userLogin['wilayah_id'] ?? 0) : 0;
        }
        return $res;
    }

    $uid   = is_array($userLogin) ? (int) ($userLogin['id'] ?? $userLogin['user_id'] ?? 0) : 0;
    $wilId = is_array($userLogin) ? (int) ($userLogin['wilayah_id'] ?? 0) : 0;
    if ($adaWilCol && $wilId > 0) {
        $ph = ':' . $prefix . '_wil';
        return ['sql' => "{$alias}.wilayah_id = {$ph}", 'params' => [$ph => $wilId], 'wilayah_id' => $wilId];
    }
    if ($uid > 0) {
        $ph = ':' . $prefix . '_uid';
        return ['sql' => "{$alias}.user_id = {$ph}", 'params' => [$ph => $uid], 'wilayah_id' => $wilId];
    }
    return ['sql' => '1 = 0', 'params' => [], 'wilayah_id' => 0];
}

function ambilKonteksAksesLokasi(PDO $pdo): array {
    $userLogin  = $_SESSION['user_login'] ?? [];
    $roleRaw    = strtolower(trim((string) (is_array($userLogin) ? ($userLogin['role'] ?? '') : '')));
    $jabatanRaw = strtolower(trim((string) (is_array($userLogin) ? ($userLogin['jabatan'] ?? '') : '')));

    $isKasbun = ($roleRaw === 'kasbun') || ($roleRaw === '' && strpos($jabatanRaw, 'kasbun') !== false);
    $isKawil  = !$isKasbun && (
        in_array($roleRaw, ['kawil', 'admin', 'superuser'], true) ||
        $roleRaw === '' ||
        strpos($jabatanRaw, 'kawil') !== false ||
        strpos($jabatanRaw, 'admin') !== false
    );

    if (!$isKasbun || $isKawil) {
        return [
            'is_kasbun'    => false,
            'lokasi_list'  => [],
            'tanpa_lokasi' => false,
        ];
    }

    $rawLokasi = [];
    if (is_array($userLogin)) {
        foreach (['lokasi_diizinkan', 'lokasi', 'daftar_lokasi', 'wilayah_lokasi'] as $k) {
            if (!empty($userLogin[$k])) {
                $rawLokasi = $userLogin[$k];
                break;
            }
        }
    }

    if (empty($rawLokasi) && is_array($userLogin) && !empty($userLogin['id']) && laTableExists($pdo, 'user_lokasi')) {
        $stmtLok = $pdo->prepare("
            SELECT lokasi
            FROM user_lokasi
            WHERE user_id = :uid
            ORDER BY lokasi ASC
        ");
        $stmtLok->execute(['uid' => (int) $userLogin['id']]);
        $rawLokasi = $stmtLok->fetchAll(PDO::FETCH_COLUMN);
    }

    if (is_string($rawLokasi)) {
        $rawLokasi = array_filter(
            array_map('trim', explode(',', $rawLokasi)),
            static fn($v) => $v !== ''
        );
    }

    $lokasiBersih = [];
    if (is_array($rawLokasi)) {
        foreach ($rawLokasi as $lok) {
            $kode = normLokasiLA((string) $lok);
            if ($kode !== '') {
                $lokasiBersih[$kode] = $kode;
            }
        }
    }

    $lokasiList = array_values($lokasiBersih);

    return [
        'is_kasbun'    => true,
        'lokasi_list'  => $lokasiList,
        'tanpa_lokasi' => empty($lokasiList),
    ];
}

function ambilDaftarKasbunLA(PDO $pdo, int $wilayahAktifId = 0): array {
    $hasKasbun = laTableExists($pdo, 'kasbun');
    $hasUsers  = laTableExists($pdo, 'users');
    $hasWilUsers   = $hasUsers && laHasColumn($pdo, 'users', 'wilayah_id');
    $hasWilKasbun  = $hasKasbun && laHasColumn($pdo, 'kasbun', 'wilayah_id');
    $map = [];

    if ($hasKasbun) {
        $usersById = [];
        $usersByUsername = [];
        if ($hasUsers) {
            $sqlU = "SELECT id, username, nama_lengkap, role FROM users";
            $paramU = [];
            if ($wilayahAktifId > 0 && $hasWilUsers) {
                $sqlU .= " WHERE wilayah_id = ?";
                $paramU[] = $wilayahAktifId;
            }
            $stmtUAll = $pdo->prepare($sqlU);
            $stmtUAll->execute($paramU);
            foreach ($stmtUAll->fetchAll(PDO::FETCH_ASSOC) as $ur) {
                $usersById[(int) $ur['id']] = $ur;
                $usersByUsername[strtolower(trim((string) $ur['username']))] = $ur;
            }
        }

        $sqlK = "SELECT id, kode_kasbun, nama_kasbun, user_id FROM kasbun";
        $paramK = [];
        if ($wilayahAktifId > 0 && $hasWilKasbun) {
            $sqlK .= " WHERE wilayah_id = ?";
            $paramK[] = $wilayahAktifId;
        }
        $sqlK .= " ORDER BY id ASC";
        $stmtK = $pdo->prepare($sqlK);
        $stmtK->execute($paramK);

        foreach ($stmtK->fetchAll(PDO::FETCH_ASSOC) as $rk) {
            $kid  = (int) $rk['id'];
            $uid  = (int) ($rk['user_id'] ?? 0);
            $kode = strtoupper(trim((string) ($rk['kode_kasbun'] ?? '')));
            $uRow = $uid > 0 ? ($usersById[$uid] ?? null) : null;

            if (!$uRow && preg_match('/^KASBUN_(\d+)$/', $kode, $m)) {
                $uRow = $usersByUsername['kasbun' . $m[1]] ?? null;
            }

            $nama = trim((string) ($uRow['nama_lengkap'] ?? ''));
            if ($nama === '') $nama = trim((string) ($rk['nama_kasbun'] ?? ''));
            if ($nama === '') $nama = $kode !== '' ? $kode : ('Kasbun #' . $kid);

            $key = 'k_' . $kid;
            $map[$key] = [
                'key'         => $key,
                'kasbun_id'   => $kid,
                'user_id'     => $uid > 0 ? $uid : (int) ($uRow['id'] ?? 0),
                'kode_kasbun' => $kode,
                'username'    => (string) ($uRow['username'] ?? ''),
                'nama_tampil' => $nama,
            ];
        }
    }

    if ($hasUsers) {
        $sqlUK = "SELECT id, username, nama_lengkap FROM users WHERE LOWER(TRIM(role)) = 'kasbun'";
        $paramUK = [];
        if ($wilayahAktifId > 0 && $hasWilUsers) {
            $sqlUK .= " AND wilayah_id = ?";
            $paramUK[] = $wilayahAktifId;
        }
        $sqlUK .= " ORDER BY id ASC";
        $stmtUK = $pdo->prepare($sqlUK);
        $stmtUK->execute($paramUK);

        foreach ($stmtUK->fetchAll(PDO::FETCH_ASSOC) as $ur) {
            $uid = (int) $ur['id'];
            $ada = false;
            foreach ($map as $item) {
                if ((int) $item['user_id'] === $uid) {
                    $ada = true;
                    break;
                }
            }
            if (!$ada) {
                $key = 'u_' . $uid;
                $map[$key] = [
                    'key'         => $key,
                    'kasbun_id'   => 0,
                    'user_id'     => $uid,
                    'kode_kasbun' => '',
                    'username'    => (string) $ur['username'],
                    'nama_tampil' => trim((string) $ur['nama_lengkap']) ?: (string) $ur['username'],
                ];
            }
        }
    }

    $list = array_values($map);
    usort($list, static fn($a, $b) => strnatcasecmp($a['nama_tampil'], $b['nama_tampil']));
    return $list;
}

function ambilLokasiFilterKasbunLA(PDO $pdo, string $kasbunKey, array $daftarKasbun, ?string &$namaTerpilih = null): array {
    $namaTerpilih = '';
    if ($kasbunKey === '') {
        return [];
    }

    $dipilihRow = null;
    foreach ($daftarKasbun as $item) {
        if ($item['key'] === $kasbunKey
            || (ctype_digit($kasbunKey) && (int) $item['kasbun_id'] === (int) $kasbunKey)
            || (ctype_digit($kasbunKey) && (int) $item['kasbun_id'] === 0 && (int) $item['user_id'] === (int) $kasbunKey)
        ) {
            $dipilihRow = $item;
            break;
        }
    }
    if ($dipilihRow === null) {
        return [];
    }

    $namaTerpilih = (string) $dipilihRow['nama_tampil'];
    $kid = (int) $dipilihRow['kasbun_id'];
    $uid = (int) $dipilihRow['user_id'];
    $lokasiMap = [];

    if ($kid > 0 && laTableExists($pdo, 'kasbun_lokasi')) {
        $stmtLok = $pdo->prepare("SELECT lokasi FROM kasbun_lokasi WHERE kasbun_id = ? AND lokasi <> ''");
        $stmtLok->execute([$kid]);
        foreach ($stmtLok->fetchAll(PDO::FETCH_COLUMN) as $lok) {
            $nk = normLokasiLA((string) $lok);
            if ($nk !== '') $lokasiMap[$nk] = $nk;
        }
    }

    if ($uid > 0 && laTableExists($pdo, 'user_lokasi')) {
        $stmtUL = $pdo->prepare("SELECT lokasi FROM user_lokasi WHERE user_id = ? AND lokasi <> ''");
        $stmtUL->execute([$uid]);
        foreach ($stmtUL->fetchAll(PDO::FETCH_COLUMN) as $lok) {
            $nk = normLokasiLA((string) $lok);
            if ($nk !== '') $lokasiMap[$nk] = $nk;
        }
    }

    if (empty($lokasiMap) && laTableExists($pdo, 'user_lokasi') && laTableExists($pdo, 'users')
        && preg_match('/^KASBUN_(\d+)$/', (string) $dipilihRow['kode_kasbun'], $m)) {
        $stmtU = $pdo->prepare("SELECT id FROM users WHERE LOWER(TRIM(username)) = ? LIMIT 1");
        $stmtU->execute(['kasbun' . $m[1]]);
        $uidFallback = (int) $stmtU->fetchColumn();
        if ($uidFallback > 0) {
            $stmtUL2 = $pdo->prepare("SELECT lokasi FROM user_lokasi WHERE user_id = ? AND lokasi <> ''");
            $stmtUL2->execute([$uidFallback]);
            foreach ($stmtUL2->fetchAll(PDO::FETCH_COLUMN) as $lok) {
                $nk = normLokasiLA((string) $lok);
                if ($nk !== '') $lokasiMap[$nk] = $nk;
            }
        }
    }

    return array_values($lokasiMap);
}

function terapkanFilterLokasiKasbun(array $aksesLokasi, array &$where, array &$params, string $prefix = 'lok'): void {
    if (empty($aksesLokasi['is_kasbun'])) {
        return;
    }

    $lokasiList = $aksesLokasi['lokasi_list'] ?? [];
    if (!empty($lokasiList)) {
        $placeholders = [];
        foreach ($lokasiList as $idx => $kodeLok) {
            $key = ':' . $prefix . '_' . $idx;
            $placeholders[] = $key;
            $params[$prefix . '_' . $idx] = $kodeLok;
        }
        $where[] = 'UPPER(TRIM(a.lokasi)) IN (' . implode(', ', $placeholders) . ')';
    } else {
        $where[] = '1 = 0';
    }
}

function terapkanFilterLokasiDaftar(array $lokasiList, array &$where, array &$params, string $prefix): void {
    if (!empty($lokasiList)) {
        $placeholders = [];
        foreach ($lokasiList as $idx => $kodeLok) {
            $key = ':' . $prefix . '_' . $idx;
            $placeholders[] = $key;
            $params[$prefix . '_' . $idx] = $kodeLok;
        }
        $where[] = 'UPPER(TRIM(a.lokasi)) IN (' . implode(', ', $placeholders) . ')';
    } else {
        $where[] = '1 = 0';
    }
}

// Deteksi kolom opsional di sap_records agar sesuai dengan struktur database
$kolomSap     = $pdo->query("SHOW COLUMNS FROM sap_records")->fetchAll(PDO::FETCH_COLUMN);
$colTglSap    = in_array('tanggal_realisasi', $kolomSap, true)
    ? "COALESCE(NULLIF(TRIM(CAST(sr.tanggal_realisasi AS CHAR)), ''), NULLIF(TRIM(CAST(sr.tanggal_realisasi AS CHAR)), '0000-00-00'), a.tanggal_realisasi)"
    : "a.tanggal_realisasi";
$colKodeBahan = in_array('kode_bahan', $kolomSap, true) ? 'sr.kode_bahan' : 'NULL';
$colDescBahan = in_array('deskripsi_bahan', $kolomSap, true) ? 'sr.deskripsi_bahan' : 'NULL';
$colLuas      = in_array('luas', $kolomSap, true) ? 'sr.luas' : (in_array('luas_aktif', $kolomSap, true) ? 'sr.luas_aktif' : 'NULL');
$colQty       = in_array('resource_qty', $kolomSap, true)
    ? 'sr.resource_qty'
    : (in_array('resource_bahan_alat', $kolomSap, true)
        ? 'sr.resource_bahan_alat'
        : (in_array('qty_resource', $kolomSap, true) ? 'sr.qty_resource' : 'NULL'));
$colUom       = in_array('resource_uom', $kolomSap, true)
    ? 'sr.resource_uom'
    : (in_array('resource_bahan_alat_uom', $kolomSap, true)
        ? 'sr.resource_bahan_alat_uom'
        : (in_array('uom', $kolomSap, true) ? 'sr.uom' : 'NULL'));

$scopeLA = laScopeWhere($pdo, 'a', 'la_main');
$wilayahAktifIdLA = (int) ($scopeLA['wilayah_id'] ?? 0);

$aksesLokasi = ambilKonteksAksesLokasi($pdo);
$daftarKasbun = !$aksesLokasi['is_kasbun'] ? ambilDaftarKasbunLA($pdo, $wilayahAktifIdLA) : [];
$selectedKasbun = trim((string) ($_GET['kasbun'] ?? ''));
$namaKasbunTerpilih = '';
$lokasiKasbunFilter = (!$aksesLokasi['is_kasbun'] && $selectedKasbun !== '')
    ? ambilLokasiFilterKasbunLA($pdo, $selectedKasbun, $daftarKasbun, $namaKasbunTerpilih)
    : [];

// Endpoint AJAX untuk mengambil seluruh catatan & baris SAP pada lokasi yang diklik
if (isset($_GET['ajax_detail_lokasi'])) {
    header('Content-Type: application/json; charset=utf-8');

    $aktivitas = trim($_GET['aktivitas'] ?? '');
    $lokasi    = trim($_GET['lokasi'] ?? '');
    $wilayah   = trim($_GET['wilayah'] ?? '');
    $bulan     = trim($_GET['bulan'] ?? '');

    if ($aktivitas === '' || $lokasi === '') {
        echo json_encode(['status' => 'error', 'message' => 'Parameter aktivitas dan lokasi wajib diisi.']);
        exit;
    }

    $scopeAjax = laScopeWhere($pdo, 'a', 'la_ajax');
    $where  = [$scopeAjax['sql'], "TRIM(a.deskripsi) = :aktivitas", "TRIM(a.lokasi) = :lokasi"];
    $params = array_merge($scopeAjax['params'], [
        'aktivitas' => $aktivitas,
        'lokasi'    => $lokasi,
    ]);

    if ($wilayah !== '') {
        $where[] = "TRIM(a.wilayah) = :wilayah";
        $params['wilayah'] = $wilayah;
    }
    if ($bulan !== '') {
        $where[] = "DATE_FORMAT($colTglSap, '%Y-%m') = :bulan";
        $params['bulan'] = $bulan;
    }

    if ($aksesLokasi['is_kasbun']) {
        terapkanFilterLokasiKasbun($aksesLokasi, $where, $params, 'ajax_kasbun_lok');
    } elseif ($selectedKasbun !== '') {
        terapkanFilterLokasiDaftar($lokasiKasbunFilter, $where, $params, 'ajax_filter_kb_lok');
    }

    $sql = "
        SELECT
            a.id AS activity_id,
            $colTglSap AS tanggal_realisasi,
            TRIM(a.wilayah) AS wilayah,
            TRIM(a.lokasi) AS lokasi,
            a.kode_aktivitas,
            a.deskripsi,
            a.status_tanaman,
            $colKodeBahan AS kode_bahan,
            $colDescBahan AS deskripsi_bahan,
            $colLuas AS luas_val,
            $colQty AS qty_val,
            $colUom AS uom_val
        FROM activities a
        LEFT JOIN sap_records sr ON sr.activity_id = a.id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY $colTglSap ASC, a.id ASC, sr.id ASC
    ";

    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
    } catch (Throwable $e) {
        $sqlFallback = str_replace(', sr.id ASC', '', $sql);
        $stmt = $pdo->prepare($sqlFallback);
        $stmt->execute($params);
    }
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'status'        => 'ok',
        'lokasi'        => $lokasi,
        'aktivitas'     => $aktivitas,
        'total_catatan' => count($rows),
        'data'          => $rows,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Ambil daftar pilihan dropdown sesuai scope wilayah aktif
$stAkt = $pdo->prepare("
    SELECT DISTINCT TRIM(a.deskripsi) AS deskripsi
    FROM activities a
    WHERE " . $scopeLA['sql'] . "
      AND a.deskripsi IS NOT NULL AND TRIM(a.deskripsi) <> ''
    ORDER BY deskripsi ASC
");
$stAkt->execute($scopeLA['params']);
$daftarAktivitas = $stAkt->fetchAll(PDO::FETCH_COLUMN);

$stWil = $pdo->prepare("
    SELECT DISTINCT TRIM(a.wilayah) AS wilayah
    FROM activities a
    WHERE " . $scopeLA['sql'] . "
      AND a.wilayah IS NOT NULL AND TRIM(a.wilayah) <> ''
    ORDER BY wilayah ASC
");
$stWil->execute($scopeLA['params']);
$daftarWilayah = $stWil->fetchAll(PDO::FETCH_COLUMN);

$stBln = $pdo->prepare("
    SELECT DISTINCT DATE_FORMAT($colTglSap, '%Y-%m') AS ym
    FROM activities a
    LEFT JOIN sap_records sr ON sr.activity_id = a.id
    WHERE " . $scopeLA['sql'] . "
      AND $colTglSap IS NOT NULL AND TRIM(CAST($colTglSap AS CHAR)) <> '' AND TRIM(CAST($colTglSap AS CHAR)) NOT LIKE '0000-00-00%'
    ORDER BY ym DESC
");
$stBln->execute($scopeLA['params']);
$daftarBulan = $stBln->fetchAll(PDO::FETCH_COLUMN);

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

$selectedAktivitas = trim($_GET['aktivitas'] ?? '');
$selectedWilayah   = trim($_GET['wilayah'] ?? '');
$selectedBulan     = trim($_GET['bulan'] ?? '');
$selectedUrut      = trim($_GET['urut'] ?? 'lokasi');

$orderBySql = match ($selectedUrut) {
    'catatan_desc' => "jml_catatan DESC, lokasi_bersih ASC",
    'tanggal_desc' => "tgl_terbaru DESC, lokasi_bersih ASC",
    default        => "lokasi_bersih ASC",
};

$hasilLokasi = [];
if ($selectedAktivitas !== '') {
    $where  = [$scopeLA['sql'], "TRIM(a.deskripsi) = :aktivitas", "a.lokasi IS NOT NULL", "TRIM(a.lokasi) <> ''"];
    $params = array_merge($scopeLA['params'], ['aktivitas' => $selectedAktivitas]);

    if ($selectedWilayah !== '') {
        $where[] = "TRIM(a.wilayah) = :wilayah";
        $params['wilayah'] = $selectedWilayah;
    }
    if ($selectedBulan !== '') {
        $where[] = "DATE_FORMAT($colTglSap, '%Y-%m') = :bulan";
        $params['bulan'] = $selectedBulan;
    }

    if ($aksesLokasi['is_kasbun']) {
        terapkanFilterLokasiKasbun($aksesLokasi, $where, $params, 'list_kasbun_lok');
    } elseif ($selectedKasbun !== '') {
        terapkanFilterLokasiDaftar($lokasiKasbunFilter, $where, $params, 'list_filter_kb_lok');
    }

    $stmtHasil = $pdo->prepare("
        SELECT
            TRIM(a.lokasi) AS lokasi_bersih,
            MAX(TRIM(a.wilayah)) AS wilayah,
            COUNT(*) AS jml_catatan,
            MAX($colTglSap) AS tgl_terbaru
        FROM activities a
        LEFT JOIN sap_records sr ON sr.activity_id = a.id
        WHERE " . implode(' AND ', $where) . "
        GROUP BY TRIM(a.lokasi)
        ORDER BY $orderBySql
    ");
    $stmtHasil->execute($params);
    $hasilLokasi = $stmtHasil->fetchAll(PDO::FETCH_ASSOC);
}

renderGgfHeader(
    'Lokasi per Aktivitas',
    'Pilih jenis aktivitas untuk melihat daftar lokasi pelaksanaannya dan klik untuk detail lengkap',
    'lokasi_aktivitas'
);
?>

<style>
.la-filter-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(175px, 1fr));
    gap: 12px;
    align-items: end;
}
.la-filter-grid label {
    display: block;
    font-size: 12px;
    font-weight: 600;
    margin-bottom: 5px;
    color: var(--ggf-text);
}
.la-filter-grid select {
    width: 100%;
    padding: 9px 12px;
    border: 1px solid var(--ggf-line);
    border-radius: 8px;
    background: #fff;
    font-size: 13.5px;
    color: var(--ggf-text);
    box-sizing: border-box;
}
.la-filter-grid select:focus {
    outline: none;
    border-color: var(--ggf-green);
}
.la-filter-actions {
    display: flex;
    gap: 8px;
    flex-wrap: nowrap;
    align-items: center;
    align-self: end;
}
.la-filter-actions .ggf-btn {
    white-space: nowrap;
}
.la-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(175px, 1fr));
    gap: 12px;
    margin-top: 14px;
}
.la-loc-btn {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 5px;
    padding: 15px 12px;
    background: #ffffff;
    border: 1.5px solid var(--ggf-line);
    border-top: 4px solid var(--ggf-green);
    border-radius: 12px;
    cursor: pointer;
    text-align: center;
    transition: all 0.16s ease;
    box-shadow: 0 2px 6px rgba(20, 91, 37, 0.04);
}
.la-loc-btn:hover {
    background: var(--ggf-green-soft);
    border-color: var(--ggf-green);
    border-top-color: var(--ggf-gold);
    transform: translateY(-2px);
    box-shadow: 0 6px 14px rgba(20, 91, 37, 0.12);
}
.la-loc-code {
    font-size: 18px;
    font-weight: 800;
    color: var(--ggf-green-dark);
}
.la-loc-wil {
    font-size: 11px;
    font-weight: 700;
    color: #5c4300;
    background: var(--ggf-gold-soft);
    border: 1px solid #f2dc86;
    padding: 2px 9px;
    border-radius: 999px;
}
.la-loc-hint {
    font-size: 11px;
    color: var(--ggf-muted);
    margin-top: 2px;
}
.la-empty-state {
    text-align: center;
    padding: 36px 16px;
    color: var(--ggf-muted);
    background: #fbfdfb;
    border: 1px dashed var(--ggf-line);
    border-radius: 10px;
}
.la-modal-backdrop {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(16, 36, 22, 0.55);
    z-index: 999;
    align-items: center;
    justify-content: center;
    padding: 16px;
}
.la-modal-backdrop.is-open { display: flex; }
.la-modal {
    background: #ffffff;
    width: 100%;
    max-width: 960px;
    border-radius: 14px;
    border-top: 5px solid var(--ggf-gold);
    box-shadow: 0 18px 40px rgba(0, 0, 0, 0.22);
    overflow: hidden;
}
.la-modal-head {
    background: linear-gradient(135deg, var(--ggf-green-dark) 0%, var(--ggf-green) 100%);
    color: #ffffff;
    padding: 16px 20px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}
.la-modal-head h3 { margin: 0; font-size: 17px; }
.la-modal-head p { margin: 3px 0 0; font-size: 12.5px; color: #dcf2e0; }
.la-modal-close {
    background: rgba(255, 255, 255, 0.16);
    border: 1px solid rgba(255, 255, 255, 0.3);
    color: #ffffff;
    width: 32px;
    height: 32px;
    border-radius: 8px;
    font-size: 18px;
    cursor: pointer;
}
.la-modal-body {
    padding: 18px 20px;
    max-height: 72vh;
    overflow-y: auto;
}
.la-modal-foot {
    padding: 12px 20px;
    border-top: 1px solid var(--ggf-line);
    background: #f8fbf9;
    display: flex;
    justify-content: flex-end;
}
@media (max-width: 560px) {
    .la-filter-grid { grid-template-columns: 1fr; }
    .la-filter-actions { flex-wrap: wrap; align-self: stretch; }
    .la-filter-actions .ggf-btn { flex: 1 1 auto; text-align: center; }
    .la-grid { grid-template-columns: repeat(auto-fill, minmax(140px, 1fr)); }
}
</style>

<section class="ggf-card">
    <form method="GET" action="lokasi_aktivitas.php" class="la-filter-grid">
        <div>
            <label for="fAktivitas">Pilih Aktivitas <span style="color:#c92a2a;">*</span></label>
            <select id="fAktivitas" name="aktivitas" required>
                <option value="">-- Pilih Jenis Aktivitas --</option>
                <?php foreach ($daftarAktivitas as $akt): ?>
                    <option value="<?= h($akt) ?>" <?= $selectedAktivitas === $akt ? 'selected' : '' ?>>
                        <?= h($akt) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <?php if (!$aksesLokasi['is_kasbun'] && !empty($daftarKasbun)): ?>
        <div>
            <label for="fKasbun">Kasbun</label>
            <select id="fKasbun" name="kasbun">
                <option value="">Semua Kasbun</option>
                <?php foreach ($daftarKasbun as $kb): ?>
                    <option value="<?= h($kb['key']) ?>" <?= $selectedKasbun === $kb['key'] ? 'selected' : '' ?>>
                        <?= h($kb['nama_tampil']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>

        <div>
            <label for="fWilayah">Wilayah (Opsional)</label>
            <select id="fWilayah" name="wilayah">
                <option value="">Semua Wilayah</option>
                <?php foreach ($daftarWilayah as $wil): ?>
                    <option value="<?= h($wil) ?>" <?= $selectedWilayah === $wil ? 'selected' : '' ?>>
                        <?= h($wil) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div>
            <label for="fBulan">Bulan (Opsional)</label>
            <select id="fBulan" name="bulan">
                <option value="">Semua Bulan</option>
                <?php foreach ($daftarBulan as $ym): ?>
                    <option value="<?= h($ym) ?>" <?= $selectedBulan === $ym ? 'selected' : '' ?>>
                        <?= h(formatBulanID($ym)) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div>
            <label for="fUrut">Urutkan</label>
            <select id="fUrut" name="urut">
                <option value="lokasi" <?= $selectedUrut === 'lokasi' ? 'selected' : '' ?>>Kode Lokasi (A–Z)</option>
                <option value="catatan_desc" <?= $selectedUrut === 'catatan_desc' ? 'selected' : '' ?>>Catatan Terbanyak</option>
                <option value="tanggal_desc" <?= $selectedUrut === 'tanggal_desc' ? 'selected' : '' ?>>Tanggal Realisasi Terbaru</option>
            </select>
        </div>

        <div class="la-filter-actions">
            <button type="submit" class="ggf-btn ggf-btn-primary">Tampilkan Lokasi</button>
            <a href="lokasi_aktivitas.php" class="ggf-btn ggf-btn-outline">Reset</a>
        </div>
    </form>
</section>

<section class="ggf-card">
    <?php if ($selectedAktivitas === ''): ?>
        <div class="la-empty-state">
            <strong style="display:block;font-size:15px;color:var(--ggf-green-dark);margin-bottom:6px;">
                Belum Ada Aktivitas yang Dipilih
            </strong>
            Silakan pilih jenis aktivitas pada filter di atas lalu klik <b>Tampilkan Lokasi</b>.
        </div>
    <?php elseif (!empty($aksesLokasi['is_kasbun']) && !empty($aksesLokasi['tanpa_lokasi'])): ?>
        <div class="la-empty-state">
            <strong style="display:block;font-size:15px;color:#9e2a22;margin-bottom:6px;">
                Lokasi Belum Diatur
            </strong>
            Akun Kasbun Anda belum memiliki daftar lokasi yang ditetapkan. Hubungi Kawil/Admin untuk mengatur lokasi kerja Anda.
        </div>
    <?php elseif (!$aksesLokasi['is_kasbun'] && $selectedKasbun !== '' && empty($lokasiKasbunFilter)): ?>
        <div class="la-empty-state">
            <strong style="display:block;font-size:15px;color:#9e2a22;margin-bottom:6px;">
                Lokasi Kasbun Belum Terpetakan
            </strong>
            <b><?= h($namaKasbunTerpilih ?: $selectedKasbun) ?></b> belum memiliki daftar lokasi di <code>kasbun_lokasi</code> maupun <code>user_lokasi</code>.
        </div>
    <?php elseif (empty($hasilLokasi)): ?>
        <div class="la-empty-state">
            <strong style="display:block;font-size:15px;color:#9e2a22;margin-bottom:6px;">
                Tidak Ditemukan Lokasi
            </strong>
            Tidak ada data lokasi untuk aktivitas <b><?= h($selectedAktivitas) ?></b> dengan filter yang dipilih.
        </div>
    <?php else: ?>
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:6px;">
            <div>
                <strong style="font-size:15.5px;color:var(--ggf-green-dark);">
                    Daftar Lokasi Aktivitas: <?= h($selectedAktivitas) ?>
                </strong>
                <div style="font-size:12px;color:var(--ggf-muted);margin-top:2px;">
                    Ditemukan <b><?= count($hasilLokasi) ?></b> lokasi<?php if (!$aksesLokasi['is_kasbun'] && $selectedKasbun !== ''): ?> untuk <b><?= h($namaKasbunTerpilih ?: $selectedKasbun) ?></b><?php endif; ?>. Klik kartu lokasi untuk melihat rincian catatan realisasi.
                </div>
            </div>
            <span class="ggf-user-pill"><?= count($hasilLokasi) ?> Lokasi Ditemukan</span>
        </div>

        <div class="la-grid">
            <?php foreach ($hasilLokasi as $row): ?>
                <?php $jmlCatatan = (int) $row['jml_catatan']; ?>
                <button type="button"
                        class="la-loc-btn"
                        data-lokasi="<?= h($row['lokasi_bersih']) ?>">
                    <span class="la-loc-code"><?= h($row['lokasi_bersih']) ?></span>
                    <span class="la-loc-wil"><?= h($row['wilayah'] ?: '-') ?> · <?= $jmlCatatan ?> catatan realisasi</span>
                    <span class="la-loc-hint">Klik untuk detail →</span>
                </button>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<div class="la-modal-backdrop" id="modalDetailLokasi" role="dialog" aria-modal="true">
    <div class="la-modal">
        <div class="la-modal-head">
            <div>
                <h3 id="modalTitle">Detail Lokasi</h3>
                <p id="modalSubtitle">Memuat rincian aktivitas...</p>
            </div>
            <button type="button" class="la-modal-close" id="btnCloseModal">&times;</button>
        </div>
        <div class="la-modal-body" id="modalBodyContent">Memuat data...</div>
        <div class="la-modal-foot">
            <button type="button" class="ggf-btn ggf-btn-primary" id="btnCloseModalFoot">Tutup</button>
        </div>
    </div>
</div>

<script>
(function () {
    const modal     = document.getElementById('modalDetailLokasi');
    const titleEl   = document.getElementById('modalTitle');
    const subEl     = document.getElementById('modalSubtitle');
    const bodyEl    = document.getElementById('modalBodyContent');
    const aktivitas = <?= json_encode($selectedAktivitas, JSON_UNESCAPED_UNICODE) ?>;
    const kasbun    = <?= json_encode($selectedKasbun, JSON_UNESCAPED_UNICODE) ?>;
    const wilayah   = <?= json_encode($selectedWilayah, JSON_UNESCAPED_UNICODE) ?>;
    const bulan     = <?= json_encode($selectedBulan, JSON_UNESCAPED_UNICODE) ?>;

    function escHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function formatTanggalID(tgl) {
        if (!tgl || tgl === '0000-00-00') return '-';
        const parts = String(tgl).split('-');
        return parts.length === 3 ? `${parts[2]}-${parts[1]}-${parts[0]}` : tgl;
    }

    function formatAngkaID(val) {
        if (val === null || val === undefined || val === '' || val === '-') return '-';
        const num = Number(val);
        if (Number.isNaN(num)) return escHtml(val);
        return num.toLocaleString('id-ID', {
            minimumFractionDigits: 0,
            maximumFractionDigits: 2
        });
    }

    function closeModal() { modal.classList.remove('is-open'); }
    document.getElementById('btnCloseModal').addEventListener('click', closeModal);
    document.getElementById('btnCloseModalFoot').addEventListener('click', closeModal);
    modal.addEventListener('click', e => { if (e.target === modal) closeModal(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && modal.classList.contains('is-open')) closeModal(); });

    document.querySelectorAll('.la-loc-btn').forEach(btn => {
        btn.addEventListener('click', async function () {
            const lokasi = this.getAttribute('data-lokasi');
            titleEl.textContent = 'Detail Lokasi: ' + lokasi;
            subEl.textContent   = 'Aktivitas: ' + aktivitas;
            bodyEl.innerHTML    = '<p style="text-align:center;padding:24px;color:var(--ggf-muted);">Memuat catatan realisasi...</p>';
            modal.classList.add('is-open');

            const qs = new URLSearchParams({
                ajax_detail_lokasi: '1',
                aktivitas: aktivitas,
                kasbun: kasbun,
                lokasi: lokasi,
                wilayah: wilayah,
                bulan: bulan
            });

            try {
                const res = await fetch('lokasi_aktivitas.php?' + qs.toString());
                const json = await res.json();

                if (json.status !== 'ok' || !json.data || !json.data.length) {
                    bodyEl.innerHTML = '<p style="text-align:center;color:#9e2a22;">Detail data tidak ditemukan.</p>';
                    return;
                }

                const totalCatatan = json.total_catatan ?? json.data.length;
                subEl.textContent = `Aktivitas: ${aktivitas} · ${totalCatatan} catatan realisasi`;

                const rowsHtml = json.data.map((r, idx) => `
                    <tr>
                        <td>${idx + 1}</td>
                        <td><strong>${escHtml(formatTanggalID(r.tanggal_realisasi))}</strong></td>
                        <td>${escHtml(r.wilayah || '-')}</td>
                        <td>${escHtml(r.kode_aktivitas || '-')}</td>
                        <td>${escHtml(r.status_tanaman || '-')}</td>
                        <td>${escHtml(r.deskripsi_bahan || r.kode_bahan || '-')}</td>
                        <td>${formatAngkaID(r.luas_val)}</td>
                        <td>${formatAngkaID(r.qty_val)} ${escHtml(r.uom_val ?? '')}</td>
                    </tr>
                `).join('');

                bodyEl.innerHTML = `
                    <div class="table-wrap" style="max-height:400px;">
                        <table>
                            <thead>
                                <tr>
                                    <th>No.</th>
                                    <th>Tanggal Realisasi</th>
                                    <th>Wilayah</th>
                                    <th>Kode Aktivitas</th>
                                    <th>Status</th>
                                    <th>Resource / Bahan / TK</th>
                                    <th>Luas (Ha)</th>
                                    <th>Qty</th>
                                </tr>
                            </thead>
                            <tbody>${rowsHtml}</tbody>
                        </table>
                    </div>
                `;
            } catch (err) {
                bodyEl.innerHTML = '<p style="text-align:center;color:#9e2a22;">Terjadi kesalahan saat memuat detail lokasi.</p>';
            }
        });
    });
})();
</script>

<?php renderGgfFooter(); ?>