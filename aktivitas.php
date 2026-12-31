<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/layout.php';

$scopePath = __DIR__ . '/includes/scope_wilayah.php';
if (is_file($scopePath)) {
    require_once $scopePath;
}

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

function formatRentangTanggal(?string $tglAwal, ?string $tglAkhir, ?string $tglFallback): string {
    $awalStr  = tanggalTampil($tglAwal);
    $akhirStr = tanggalTampil($tglAkhir);
    $fbStr    = tanggalTampil($tglFallback);

    if ($awalStr !== '-' && $akhirStr !== '-') {
        return $awalStr === $akhirStr ? $awalStr : ($awalStr . ' – ' . $akhirStr);
    }
    if ($akhirStr !== '-') {
        return $akhirStr;
    }
    if ($awalStr !== '-') {
        return $awalStr;
    }
    return $fbStr;
}

function muTableExists(PDO $pdo, string $table): bool {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_name = ?
    ");
    $stmt->execute([$table]);
    return (int) $stmt->fetchColumn() > 0;
}

function muHasColumn(PDO $pdo, string $table, string $column): bool {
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

function normLokasiKode(string $lok): string {
    return strtoupper(preg_replace('/\s+/', ' ', trim($lok)) ?? '');
}

function aktNormalizeScopeToPositional(array $scope): array {
    $sql = (string) ($scope['sql'] ?? '1 = 0');
    $params = $scope['params'] ?? [];
    if (!is_array($params) || $params === []) {
        return ['sql' => $sql, 'params' => []];
    }

    if (array_is_list($params)) {
        return ['sql' => $sql, 'params' => $params];
    }

    $orderedParams = [];
    $convertedSql = preg_replace_callback('/:[a-zA-Z0-9_]+/', static function (array $m) use ($params, &$orderedParams): string {
        $key = $m[0];
        $keyNoColon = ltrim($key, ':');
        if (array_key_exists($key, $params)) {
            $orderedParams[] = $params[$key];
            return '?';
        }
        if (array_key_exists($keyNoColon, $params)) {
            $orderedParams[] = $params[$keyNoColon];
            return '?';
        }
        return $key;
    }, $sql);

    return ['sql' => $convertedSql ?? $sql, 'params' => $orderedParams];
}

$cari           = trim($_GET['cari'] ?? '');
$wilayahDipilih = trim($_GET['wilayah'] ?? '');
if (strtoupper($wilayahDipilih) === 'AP1') {
    $wilayahDipilih = '';
}
$tanggalMulai   = trim($_GET['mulai'] ?? '');
$tanggalAkhir   = trim($_GET['akhir'] ?? '');

if ($tanggalMulai !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggalMulai)) {
    $tanggalMulai = '';
}
if ($tanggalAkhir !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggalAkhir)) {
    $tanggalAkhir = '';
}
if ($tanggalMulai !== '' && $tanggalAkhir !== '' && $tanggalMulai > $tanggalAkhir) {
    [$tanggalMulai, $tanggalAkhir] = [$tanggalAkhir, $tanggalMulai];
}

$pakaiFilterTanggal = ($tanggalMulai !== '' || $tanggalAkhir !== '');

$defaultUrut = $pakaiFilterTanggal ? 'asc' : 'desc';
$urutInput   = strtolower(trim($_GET['urut'] ?? $defaultUrut));
$arahUrut    = ($urutInput === 'asc') ? 'ASC' : 'DESC';

$halaman = max(1, (int) ($_GET['halaman'] ?? 1));
$batas   = 20;
$offset  = ($halaman - 1) * $batas;

// Deteksi role & jabatan user login secara aman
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

$adaKolWilayahAct = muHasColumn($pdo, 'activities', 'wilayah_id');
$adaKolWilayahSap = muHasColumn($pdo, 'sap_records', 'wilayah_id');
if (function_exists('buildScopeWilayahWhere')) {
    $scopeAct = buildScopeWilayahWhere($pdo, 'a', 'akt_w');
    if (!array_key_exists('wilayah_id', $scopeAct)) {
        $scopeAct['wilayah_id'] = is_array($userLogin) ? (int) ($userLogin['wilayah_id'] ?? 0) : 0;
    }
} else {
    $uidScope = is_array($userLogin) ? (int) ($userLogin['id'] ?? $userLogin['user_id'] ?? 0) : 0;
    $wilScope = is_array($userLogin) ? (int) ($userLogin['wilayah_id'] ?? 0) : 0;
    if ($adaKolWilayahAct && $wilScope > 0) {
        $scopeAct = ['sql' => 'a.wilayah_id = :akt_w_wil', 'params' => [':akt_w_wil' => $wilScope], 'wilayah_id' => $wilScope];
    } elseif ($uidScope > 0) {
        $scopeAct = ['sql' => 'a.user_id = :akt_w_uid', 'params' => [':akt_w_uid' => $uidScope], 'wilayah_id' => $wilScope];
    } else {
        $scopeAct = ['sql' => '1 = 0', 'params' => [], 'wilayah_id' => 0];
    }
}
$wilayahAktifId = (int) ($scopeAct['wilayah_id'] ?? 0);

// Ambil daftar lokasi khusus kasbun jika user adalah kasbun
$lokasiKasbun = [];
$kasbunTanpaLokasi = false;

if ($isKasbun) {
    $rawLokasi = [];
    if (is_array($userLogin)) {
        foreach (['lokasi_diizinkan', 'lokasi', 'daftar_lokasi', 'wilayah_lokasi'] as $k) {
            if (!empty($userLogin[$k])) {
                $rawLokasi = $userLogin[$k];
                break;
            }
        }
    }

    if (is_string($rawLokasi)) {
        $rawLokasi = array_filter(
            array_map('trim', explode(',', $rawLokasi)),
            static fn($v) => $v !== ''
        );
    }

    if (is_array($rawLokasi)) {
        foreach ($rawLokasi as $lok) {
            $kode = normLokasiKode((string) $lok);
            if ($kode !== '') {
                $lokasiKasbun[$kode] = $kode;
            }
        }
    }
    $lokasiKasbun = array_values($lokasiKasbun);

    if (empty($lokasiKasbun)) {
        $kasbunTanpaLokasi = true;
    }
}

$daftarWilayah = [];
try {
    $stmtWil = $pdo->prepare(
        "SELECT DISTINCT a.wilayah
         FROM activities a
         WHERE " . $scopeAct['sql'] . "
           AND a.wilayah IS NOT NULL AND a.wilayah <> ''
         ORDER BY a.wilayah"
    );
    $stmtWil->execute($scopeAct['params']);
    $daftarWilayah = $stmtWil->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {
    error_log('aktivitas.php wilayah error: ' . $e->getMessage());
}

$kasbunDipilih = trim((string) ($_GET['kasbun'] ?? ''));
$daftarKasbun = [];
$lokasiKasbunFilter = [];
$namaKasbunTerpilih = '';

try {
    $hasKasbun    = muTableExists($pdo, 'kasbun');
    $hasKasbunLok = muTableExists($pdo, 'kasbun_lokasi');
    $hasUserLok   = muTableExists($pdo, 'user_lokasi');
    $hasUsers     = muTableExists($pdo, 'users');

    if (!$isKasbun) {
        $mapKasbun = [];

        if ($hasKasbun) {
            $sqlK = "SELECT id, kode_kasbun, nama_kasbun, user_id FROM kasbun";
            $paramK = [];
            if ($wilayahAktifId > 0 && muHasColumn($pdo, 'kasbun', 'wilayah_id')) {
                $sqlK .= " WHERE wilayah_id = ?";
                $paramK[] = $wilayahAktifId;
            }
            $sqlK .= " ORDER BY id ASC";
            $stmtK = $pdo->prepare($sqlK);
            $stmtK->execute($paramK);
            $rowsK = $stmtK->fetchAll(PDO::FETCH_ASSOC);

            $usersById = [];
            $usersByUsername = [];
            if ($hasUsers) {
                foreach ($pdo->query("SELECT id, username, nama_lengkap, role FROM users")->fetchAll(PDO::FETCH_ASSOC) as $ur) {
                    $usersById[(int) $ur['id']] = $ur;
                    $usersByUsername[strtolower(trim((string) $ur['username']))] = $ur;
                }
            }

            foreach ($rowsK as $rk) {
                $kid  = (int) $rk['id'];
                $uid  = (int) ($rk['user_id'] ?? 0);
                $kode = strtoupper(trim((string) ($rk['kode_kasbun'] ?? '')));
                $uRow = $uid > 0 ? ($usersById[$uid] ?? null) : null;

                if (!$uRow && preg_match('/^KASBUN_(\d+)$/', $kode, $m)) {
                    $uRow = $usersByUsername['kasbun' . $m[1]] ?? null;
                }

                $nama = trim((string) ($uRow['nama_lengkap'] ?? ''));
                if ($nama === '') {
                    $nama = trim((string) ($rk['nama_kasbun'] ?? ''));
                }
                if ($nama === '') {
                    $nama = $kode !== '' ? $kode : ('Kasbun #' . $kid);
                }

                $key = 'k_' . $kid;
                $mapKasbun[$key] = [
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
            if ($wilayahAktifId > 0 && muHasColumn($pdo, 'users', 'wilayah_id')) {
                $sqlUK .= " AND wilayah_id = ?";
                $paramUK[] = $wilayahAktifId;
            }
            $sqlUK .= " ORDER BY id ASC";
            $stmtUK = $pdo->prepare($sqlUK);
            $stmtUK->execute($paramUK);
            foreach ($stmtUK->fetchAll(PDO::FETCH_ASSOC) as $ur) {
                $uid = (int) $ur['id'];
                $sudahAda = false;
                foreach ($mapKasbun as $item) {
                    if ((int) $item['user_id'] === $uid) {
                        $sudahAda = true;
                        break;
                    }
                }
                if (!$sudahAda) {
                    $key = 'u_' . $uid;
                    $mapKasbun[$key] = [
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

        $daftarKasbun = array_values($mapKasbun);
        usort($daftarKasbun, static fn($a, $b) => strnatcasecmp($a['nama_tampil'], $b['nama_tampil']));

        if ($kasbunDipilih !== '') {
            $dipilihRow = null;
            foreach ($daftarKasbun as $item) {
                if ($item['key'] === $kasbunDipilih
                    || (ctype_digit($kasbunDipilih) && (int) $item['kasbun_id'] === (int) $kasbunDipilih)
                    || (ctype_digit($kasbunDipilih) && (int) $item['kasbun_id'] === 0 && (int) $item['user_id'] === (int) $kasbunDipilih)
                ) {
                    $dipilihRow = $item;
                    break;
                }
            }

            if ($dipilihRow !== null) {
                $namaKasbunTerpilih = $dipilihRow['nama_tampil'];
                $kid = (int) $dipilihRow['kasbun_id'];
                $uid = (int) $dipilihRow['user_id'];

                if ($hasKasbunLok && $kid > 0) {
                    $stmtLok = $pdo->prepare("SELECT lokasi FROM kasbun_lokasi WHERE kasbun_id = ? AND lokasi <> ''");
                    $stmtLok->execute([$kid]);
                    foreach ($stmtLok->fetchAll(PDO::FETCH_COLUMN) as $lok) {
                        $nk = normLokasiKode((string) $lok);
                        if ($nk !== '') $lokasiKasbunFilter[$nk] = $nk;
                    }
                }

                if ($hasUserLok && $uid > 0) {
                    $stmtUL = $pdo->prepare("SELECT lokasi FROM user_lokasi WHERE user_id = ? AND lokasi <> ''");
                    $stmtUL->execute([$uid]);
                    foreach ($stmtUL->fetchAll(PDO::FETCH_COLUMN) as $lok) {
                        $nk = normLokasiKode((string) $lok);
                        if ($nk !== '') $lokasiKasbunFilter[$nk] = $nk;
                    }
                }

                if (empty($lokasiKasbunFilter) && $hasUserLok && $hasUsers && preg_match('/^KASBUN_(\d+)$/', (string) $dipilihRow['kode_kasbun'], $m)) {
                    $stmtU = $pdo->prepare("SELECT id FROM users WHERE LOWER(TRIM(username)) = ? LIMIT 1");
                    $stmtU->execute(['kasbun' . $m[1]]);
                    $uidFallback = (int) $stmtU->fetchColumn();
                    if ($uidFallback > 0) {
                        $stmtUL2 = $pdo->prepare("SELECT lokasi FROM user_lokasi WHERE user_id = ? AND lokasi <> ''");
                        $stmtUL2->execute([$uidFallback]);
                        foreach ($stmtUL2->fetchAll(PDO::FETCH_COLUMN) as $lok) {
                            $nk = normLokasiKode((string) $lok);
                            if ($nk !== '') $lokasiKasbunFilter[$nk] = $nk;
                        }
                    }
                }

                $lokasiKasbunFilter = array_values($lokasiKasbunFilter);
            }
        }
    }
} catch (Throwable $e) {
    error_log('aktivitas.php kasbun error: ' . $e->getMessage());
    $daftarKasbun = [];
    $lokasiKasbunFilter = [];
}

$scopePos  = aktNormalizeScopeToPositional($scopeAct);
$wherePos  = [$scopePos['sql']];
$paramsPos = $scopePos['params'];

if ($cari !== '') {
    $wherePos[] = "(
        a.deskripsi LIKE ?
        OR a.kode_aktivitas LIKE ?
        OR a.lokasi LIKE ?
        OR a.status_tanaman LIKE ?
    )";
    $kata = '%' . $cari . '%';
    array_push($paramsPos, $kata, $kata, $kata, $kata);
}

if ($wilayahDipilih !== '') {
    $wherePos[] = 'a.wilayah = ?';
    $paramsPos[] = $wilayahDipilih;
}

if ($pakaiFilterTanggal) {
    $condSap   = ["sr_f.activity_id = a.id", "sr_f.tanggal_realisasi IS NOT NULL", "YEAR(sr_f.tanggal_realisasi) > 0"];
    $condAct   = ["a.tanggal_realisasi IS NOT NULL", "YEAR(a.tanggal_realisasi) > 0"];
    $sapParams = [];
    $actParams = [];

    if ($adaKolWilayahSap && $wilayahAktifId >= 1 && $wilayahAktifId <= 7) {
        $condSap[]   = "sr_f.wilayah_id = ?";
        $sapParams[] = $wilayahAktifId;
    }

    if ($tanggalMulai !== '') {
        $condSap[]   = "sr_f.tanggal_realisasi >= ?";
        $sapParams[] = $tanggalMulai;
        $condAct[]   = "a.tanggal_realisasi >= ?";
        $actParams[] = $tanggalMulai;
    }
    if ($tanggalAkhir !== '') {
        $condSap[]   = "sr_f.tanggal_realisasi <= ?";
        $sapParams[] = $tanggalAkhir;
        $condAct[]   = "a.tanggal_realisasi <= ?";
        $actParams[] = $tanggalAkhir;
    }

    $sapAnyCond = "sr_any.activity_id = a.id";
    $sapAnyParams = [];
    if ($adaKolWilayahSap && $wilayahAktifId >= 1 && $wilayahAktifId <= 7) {
        $sapAnyCond .= " AND sr_any.wilayah_id = ?";
        $sapAnyParams[] = $wilayahAktifId;
    }

    $wherePos[] = "(
        EXISTS (SELECT 1 FROM sap_records sr_f WHERE " . implode(' AND ', $condSap) . ")
        OR (
            NOT EXISTS (SELECT 1 FROM sap_records sr_any WHERE {$sapAnyCond})
            AND (" . implode(' AND ', $condAct) . ")
        )
    )";
    $paramsPos = array_merge($paramsPos, $sapParams, $sapAnyParams, $actParams);
}

// Terapkan pembatasan lokasi hanya untuk Kasbun; Kawil melihat semua
if ($isKasbun) {
    if (!empty($lokasiKasbun)) {
        $ph = implode(', ', array_fill(0, count($lokasiKasbun), '?'));
        $wherePos[] = "UPPER(TRIM(a.lokasi)) IN ({$ph})";
        $paramsPos = array_merge($paramsPos, $lokasiKasbun);
    } else {
        $wherePos[] = '1 = 0';
    }
} elseif ($kasbunDipilih !== '') {
    if (!empty($lokasiKasbunFilter)) {
        $ph = implode(', ', array_fill(0, count($lokasiKasbunFilter), '?'));
        $wherePos[] = "UPPER(TRIM(a.lokasi)) IN ({$ph})";
        $paramsPos = array_merge($paramsPos, $lokasiKasbunFilter);
    } else {
        $wherePos[] = '1 = 0';
    }
}

$sqlWherePos = $wherePos ? ' WHERE ' . implode(' AND ', $wherePos) : '';

$totalData    = 0;
$totalHalaman = 1;
$aktivitas    = [];
$queryError   = '';

try {
    $stmtHitung = $pdo->prepare("SELECT COUNT(*) FROM activities a" . $sqlWherePos);
    $stmtHitung->execute($paramsPos);
    $totalData = (int) $stmtHitung->fetchColumn();

    $totalHalaman = max(1, (int) ceil($totalData / $batas));
    if ($halaman > $totalHalaman) {
        $halaman = $totalHalaman;
        $offset  = ($halaman - 1) * $batas;
    }

    if ($totalData > 0) {
        $limitInt  = (int) $batas;
        $offsetInt = (int) $offset;

        $stmtIds = $pdo->prepare("
            SELECT a.id
            FROM activities a
            {$sqlWherePos}
            ORDER BY a.tanggal_realisasi {$arahUrut}, a.id {$arahUrut}
            LIMIT {$limitInt} OFFSET {$offsetInt}
        ");
        $stmtIds->execute($paramsPos);
        $ids = array_values(array_unique(array_filter(array_map('intval', $stmtIds->fetchAll(PDO::FETCH_COLUMN)))));

        if (!empty($ids)) {
            $inPh = implode(', ', array_fill(0, count($ids), '?'));

            $rowsAct = [];
            try {
                $stmtAct = $pdo->prepare("
                    SELECT
                        id, wilayah, lokasi, status_tanaman,
                        deskripsi, kode_aktivitas, tanggal_realisasi
                    FROM activities
                    WHERE id IN ({$inPh})
                ");
                $stmtAct->execute($ids);
                $rowsAct = $stmtAct->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $eAct) {
                error_log('aktivitas.php act error: ' . $eAct->getMessage());
                $queryError = 'Gagal memuat detail aktivitas.';
            }

            $aggMap = [];
            try {
                $aggCond   = [
                    "activity_id IN ({$inPh})",
                    "tanggal_realisasi IS NOT NULL",
                    "YEAR(tanggal_realisasi) > 0",
                ];
                $aggParams = $ids;

                if ($adaKolWilayahSap && $wilayahAktifId >= 1 && $wilayahAktifId <= 7) {
                    $aggCond[]   = "wilayah_id = ?";
                    $aggParams[] = $wilayahAktifId;
                }

                if ($pakaiFilterTanggal) {
                    if ($tanggalMulai !== '') {
                        $aggCond[]   = "tanggal_realisasi >= ?";
                        $aggParams[] = $tanggalMulai;
                    }
                    if ($tanggalAkhir !== '') {
                        $aggCond[]   = "tanggal_realisasi <= ?";
                        $aggParams[] = $tanggalAkhir;
                    }
                }

                $stmtAgg = $pdo->prepare("
                    SELECT
                        activity_id,
                        MIN(tanggal_realisasi) AS tgl_awal_sap,
                        MAX(tanggal_realisasi) AS tgl_akhir_sap,
                        COUNT(*) AS jumlah_baris_sap
                    FROM sap_records
                    WHERE " . implode(' AND ', $aggCond) . "
                    GROUP BY activity_id
                ");
                $stmtAgg->execute($aggParams);
                foreach ($stmtAgg->fetchAll(PDO::FETCH_ASSOC) as $ar) {
                    $aggMap[(int) $ar['activity_id']] = $ar;
                }
            } catch (Throwable $eAgg) {
                error_log('aktivitas.php agg error: ' . $eAgg->getMessage());
                if ($queryError === '') {
                    $queryError = 'Sebagian ringkasan SAP gagal dimuat untuk rentang tanggal tersebut.';
                }
            }

            $byId = [];
            foreach ($rowsAct as $r) {
                $aid = (int) $r['id'];
                $agg = $aggMap[$aid] ?? null;
                $r['tgl_awal_sap']     = $agg['tgl_awal_sap'] ?? null;
                $r['tgl_akhir_sap']    = $agg['tgl_akhir_sap'] ?? null;
                $r['jumlah_baris_sap'] = (int) ($agg['jumlah_baris_sap'] ?? 0);
                $byId[$aid] = $r;
            }

            foreach ($ids as $aid) {
                if (isset($byId[$aid])) {
                    $aktivitas[] = $byId[$aid];
                }
            }
        }
    }
} catch (Throwable $e) {
    error_log('aktivitas.php query error: ' . $e->getMessage());
    $queryError = 'Terjadi kendala saat memuat data aktivitas untuk rentang tanggal tersebut.';
}

if (!function_exists('urlHalaman')) {
    function urlHalaman(int $nomor): string {
        $query = $_GET;
        $query['halaman'] = $nomor;
        return '?' . http_build_query($query);
    }
}

if (!function_exists('urlBalikUrutan')) {
    function urlBalikUrutan(string $arahSaatIni): string {
        $query = $_GET;
        $query['urut'] = ($arahSaatIni === 'ASC') ? 'desc' : 'asc';
        $query['halaman'] = 1;
        return '?' . http_build_query($query);
    }
}

renderGgfHeader(
    'Data Aktivitas',
    'Estate Plantation Group 1 · GREAT GIANT FOODS — Riwayat aktivitas dan data realisasi SAP',
    'aktivitas'
);
?>

<style>
.akt-toolbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 16px;
}
.akt-toolbar h2 {
    margin: 0;
    font-size: 17px;
    color: var(--ggf-green-dark);
}
.akt-muted {
    color: var(--ggf-muted);
    font-size: 13px;
    margin: 4px 0 0;
}
.akt-filters {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(175px, 1fr));
    gap: 12px;
    align-items: end;
}
.akt-filter-actions {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
}
.akt-filters label {
    display: block;
    font-size: 12.5px;
    font-weight: 700;
    margin-bottom: 6px;
    color: var(--ggf-text);
}
.akt-filters input,
.akt-filters select {
    width: 100%;
    min-width: 0;
    padding: 9px 11px;
    border: 1px solid #cfd9d1;
    border-radius: 8px;
    background: #fff;
    font-size: 13px;
    color: var(--ggf-text);
    box-sizing: border-box;
}
.akt-filters input:focus,
.akt-filters select:focus {
    outline: none;
    border-color: var(--ggf-green);
    box-shadow: 0 0 0 2px rgba(30, 126, 52, 0.14);
}
.akt-table-wrap {
    max-height: 580px;
    overflow-y: auto;
    overflow-x: auto;
    border: 1px solid var(--ggf-line);
    border-radius: 8px;
    width: 100%;
}
table.akt-table {
    width: 100%;
    border-collapse: separate;
    border-spacing: 0;
    font-size: 13px;
}
table.akt-table th {
    position: sticky;
    top: 0;
    z-index: 20;
    text-align: left;
    background: var(--ggf-green-soft);
    color: var(--ggf-green-dark);
    padding: 11px 12px;
    white-space: nowrap;
    border-bottom: 2px solid #cdd9ce;
    box-shadow: 0 1px 0 #cdd9ce;
}
.akt-sort-link {
    color: var(--ggf-green-dark);
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    gap: 5px;
}
.akt-sort-link:hover {
    text-decoration: underline;
}
table.akt-table td {
    border-bottom: 1px solid #edf0ed;
    padding: 11px 12px;
    vertical-align: top;
    background: #fff;
}
table.akt-table tbody tr:hover td {
    background: #f8fbf8;
}
.akt-kode {
    font-weight: 700;
    color: var(--ggf-green-dark);
}
.akt-count {
    display: inline-block;
    background: var(--ggf-gold-soft);
    color: #5c4300;
    border: 1px solid #f2dc86;
    padding: 4px 9px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: 600;
    white-space: nowrap;
}
.akt-pagination {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    margin-top: 16px;
}
.akt-pages {
    display: flex;
    gap: 6px;
    align-items: center;
}
.akt-pages a,
.akt-pages span {
    padding: 7px 11px;
    border-radius: 6px;
    text-decoration: none;
    background: var(--ggf-green-soft);
    color: var(--ggf-green-dark);
    font-size: 13px;
}
.akt-pages .current {
    background: var(--ggf-green);
    color: #fff;
    font-weight: 600;
}
.akt-empty {
    text-align: center;
    padding: 35px 12px;
    color: var(--ggf-muted);
}
@media (max-width: 640px) {
    .akt-filters {
        grid-template-columns: 1fr;
    }
    .akt-filter-actions .ggf-btn {
        flex: 1 1 auto;
        text-align: center;
    }
}
</style>

<section class="ggf-card">
    <div class="akt-toolbar">
        <h2>Pencarian dan Filter</h2>
    </div>

    <form method="get" class="akt-filters">
        <div class="akt-filter-search">
            <label for="cari">Cari aktivitas</label>
            <input id="cari" type="search" name="cari"
                value="<?= h($cari) ?>"
                placeholder="Deskripsi, kode aktivitas, lokasi...">
        </div>

        <div>
            <label for="wilayah">Wilayah</label>
            <select id="wilayah" name="wilayah">
                <option value="">Semua wilayah</option>
                <?php foreach ($daftarWilayah as $wilayah): ?>
                    <option value="<?= h($wilayah) ?>"
                        <?= $wilayahDipilih === $wilayah ? 'selected' : '' ?>>
                        <?= h($wilayah) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <?php if (!$isKasbun && !empty($daftarKasbun)): ?>
        <div>
            <label for="kasbun">Kasbun</label>
            <select id="kasbun" name="kasbun">
                <option value="">Semua Kasbun</option>
                <?php foreach ($daftarKasbun as $kb): ?>
                    <option value="<?= h($kb['key']) ?>"
                        <?= $kasbunDipilih === $kb['key'] ? 'selected' : '' ?>>
                        <?= h($kb['nama_tampil']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>

        <div>
            <label for="mulai">Tanggal mulai</label>
            <input id="mulai" type="date" name="mulai"
                value="<?= h($tanggalMulai) ?>">
        </div>

        <div>
            <label for="akhir">Tanggal akhir</label>
            <input id="akhir" type="date" name="akhir"
                value="<?= h($tanggalAkhir) ?>">
        </div>

        <div>
            <label for="urut">Urutan Tanggal</label>
            <select id="urut" name="urut" onchange="this.form.submit()">
                <option value="asc" <?= $arahUrut === 'ASC' ? 'selected' : '' ?>>Terlama → Terbaru</option>
                <option value="desc" <?= $arahUrut === 'DESC' ? 'selected' : '' ?>>Terbaru → Terlama</option>
            </select>
        </div>

        <div class="akt-filter-actions">
            <button class="ggf-btn ggf-btn-primary" type="submit">Cari</button>
            <a class="ggf-btn ggf-btn-outline" href="aktivitas.php">Reset</a>
        </div>
    </form>
</section>

<section class="ggf-card">
    <div class="akt-toolbar">
        <div>
            <h2>Daftar Aktivitas</h2>
            <p class="akt-muted">
                Ditemukan <?= number_format($totalData, 0, ',', '.') ?>
                aktivitas sesuai filter (Urutan: <strong><?= $arahUrut === 'ASC' ? 'Terlama → Terbaru' : 'Terbaru → Terlama' ?></strong>).
                <?php if ($pakaiFilterTanggal): ?>
                    · Rentang: <strong><?= h($tanggalMulai !== '' ? tanggalTampil($tanggalMulai) : 'awal') ?></strong>
                    s.d. <strong><?= h($tanggalAkhir !== '' ? tanggalTampil($tanggalAkhir) : 'akhir') ?></strong>
                <?php endif; ?>
                <?php if ($isKasbun && !empty($lokasiKasbun)): ?>
                    · Lokasi Anda: <strong><?= h(implode(', ', $lokasiKasbun)) ?></strong>
                <?php elseif (!$isKasbun && $kasbunDipilih !== ''): ?>
                    · Kasbun: <strong><?= h($namaKasbunTerpilih ?: $kasbunDipilih) ?></strong> (<?= count($lokasiKasbunFilter) ?> lokasi)
                <?php endif; ?>
            </p>
        </div>
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
            <a class="ggf-btn ggf-btn-outline" href="<?= h(urlBalikUrutan($arahUrut)) ?>" title="Balik urutan tanggal">
                ⇅ Balik Urutan
            </a>
            <span class="akt-count">Halaman <?= $halaman ?> / <?= $totalHalaman ?></span>
        </div>
    </div>

    <?php if ($queryError !== ''): ?>
        <div class="akt-empty"><?= h($queryError) ?></div>
    <?php endif; ?>

    <div class="akt-table-wrap">
        <table class="akt-table">
            <thead>
                <tr>
                    <th>No.</th>
                    <th>
                        <a class="akt-sort-link" href="<?= h(urlBalikUrutan($arahUrut)) ?>" title="Klik untuk membalik urutan tanggal">
                            Rentang Tanggal <?= $arahUrut === 'ASC' ? '▲' : '▼' ?>
                        </a>
                    </th>
                    <th>Wilayah</th>
                    <th>Lokasi</th>
                    <th>Kode Aktivitas</th>
                    <th>Deskripsi</th>
                    <th>Status Tanaman</th>
                    <th>Baris SAP</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$aktivitas): ?>
                <tr>
                    <td colspan="8" class="akt-empty">
                        <?php if ($isKasbun && $kasbunTanpaLokasi): ?>
                            Akun Kasbun Anda belum memiliki daftar lokasi yang ditetapkan. Hubungi Kawil/Admin untuk mengatur lokasi kerja Anda.
                        <?php elseif (!$isKasbun && $kasbunDipilih !== '' && empty($lokasiKasbunFilter)): ?>
                            Kasbun <strong><?= h($namaKasbunTerpilih ?: $kasbunDipilih) ?></strong> belum memiliki lokasi terpetakan di <code>kasbun_lokasi</code> maupun <code>user_lokasi</code>.
                        <?php else: ?>
                            Tidak ada aktivitas yang cocok dengan pencarian.
                        <?php endif; ?>
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($aktivitas as $i => $item): ?>
                    <?php
                    $detailParams = ['id' => (int) $item['id']];
                    if ($tanggalMulai !== '') {
                        $detailParams['mulai'] = $tanggalMulai;
                    }
                    if ($tanggalAkhir !== '') {
                        $detailParams['akhir'] = $tanggalAkhir;
                    }
                    $detailUrl = 'detail_aktivitas.php?' . http_build_query($detailParams);
                    ?>
                    <tr>
                        <td><?= $offset + $i + 1 ?></td>
                        <td style="white-space:nowrap;"><?= h(formatRentangTanggal($item['tgl_awal_sap'] ?? null, $item['tgl_akhir_sap'] ?? null, $item['tanggal_realisasi'] ?? null)) ?></td>
                        <td><?= h($item['wilayah']) ?></td>
                        <td><?= h($item['lokasi']) ?></td>
                        <td>
                            <div class="akt-kode"><?= h($item['kode_aktivitas']) ?></div>
                            <a href="<?= h($detailUrl) ?>">
                                Detail
                            </a>
                        </td>
                        <td><?= h($item['deskripsi'] ?: '-') ?></td>
                        <td><?= h($item['status_tanaman'] ?: '-') ?></td>
                        <td><span class="akt-count">
                            <?= number_format((int) $item['jumlah_baris_sap'], 0, ',', '.') ?> baris
                        </span></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>

    <div class="akt-pagination">
        <span class="akt-muted">
            Menampilkan <?= $totalData ? $offset + 1 : 0 ?>
            –<?= min($offset + $batas, $totalData) ?>
            dari <?= number_format($totalData, 0, ',', '.') ?> aktivitas
        </span>

        <div class="akt-pages">
            <?php if ($halaman > 1): ?>
                <a href="<?= h(urlHalaman($halaman - 1)) ?>">‹ Sebelumnya</a>
            <?php endif; ?>

            <span class="current"><?= $halaman ?></span>

            <?php if ($halaman < $totalHalaman): ?>
                <a href="<?= h(urlHalaman($halaman + 1)) ?>">Berikutnya ›</a>
            <?php endif; ?>
        </div>
    </div>
</section>

<?php renderGgfFooter(); ?>