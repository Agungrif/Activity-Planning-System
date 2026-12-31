<?php
if (session_status() === PHP_SESSION_NONE) {
    @session_start();
}
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/hari_libur.php';
if (file_exists(__DIR__ . '/includes/scope_wilayah.php')) {
    require_once __DIR__ . '/includes/scope_wilayah.php';
}

// =========================================================================
// PENYIMPANAN STATE FORECAST: filter terakhir per pengguna + hasil edit simulasi/kalender (tabel forecast_state)
// =========================================================================
function fcStateSiap(PDO $pdo): bool {
    static $siap = null;
    if ($siap !== null) { return $siap; }
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS forecast_state (
            kunci VARCHAR(64) NOT NULL PRIMARY KEY,
            data MEDIUMTEXT NOT NULL,
            diubah_oleh VARCHAR(100) NULL,
            diubah_pada DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        return $siap = true;
    } catch (Throwable $e) {
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS forecast_state (kunci TEXT PRIMARY KEY, data TEXT NOT NULL, diubah_oleh TEXT, diubah_pada TEXT NOT NULL)");
            return $siap = true;
        } catch (Throwable $e2) {
            return $siap = false;
        }
    }
}
function fcStateBaca(PDO $pdo, string $kunci): array {
    if (!fcStateSiap($pdo)) { return []; }
    try {
        $st = $pdo->prepare("SELECT data FROM forecast_state WHERE kunci = ?");
        $st->execute([$kunci]);
        $json = $st->fetchColumn();
        $arr = is_string($json) ? json_decode($json, true) : null;
        return is_array($arr) ? $arr : [];
    } catch (Throwable $e) {
        return [];
    }
}
function fcStateTulis(PDO $pdo, string $kunci, array $data, string $oleh = ''): bool {
    if (!fcStateSiap($pdo)) { return false; }
    try {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) { return false; }
        $ada = $pdo->prepare("SELECT COUNT(*) FROM forecast_state WHERE kunci = ?");
        $ada->execute([$kunci]);
        if ((int) $ada->fetchColumn() > 0) {
            $q = $pdo->prepare("UPDATE forecast_state SET data = ?, diubah_oleh = ?, diubah_pada = ? WHERE kunci = ?");
            return $q->execute([$json, $oleh, date('Y-m-d H:i:s'), $kunci]);
        }
        $q = $pdo->prepare("INSERT INTO forecast_state (kunci, data, diubah_oleh, diubah_pada) VALUES (?, ?, ?, ?)");
        return $q->execute([$kunci, $json, $oleh, date('Y-m-d H:i:s')]);
    } catch (Throwable $e) {
        return false;
    }
}
function fcStateHapus(PDO $pdo, string $kunci): void {
    if (!fcStateSiap($pdo)) { return; }
    try { $pdo->prepare("DELETE FROM forecast_state WHERE kunci = ?")->execute([$kunci]); } catch (Throwable $e) {}
}
function fcPengguna(): string {
    $u = $_SESSION['user_login'] ?? [];
    if (is_array($u)) {
        foreach (['id', 'username', 'user', 'nama', 'name', 'email'] as $k) {
            if (!empty($u[$k]) && is_scalar($u[$k])) { return (string) $u[$k]; }
        }
        return md5(json_encode($u));
    }
    return (string) $u;
}

// Simpan hasil edit simulasi/kalender (dipakai bersama)
if (isset($_GET['ajax_state'])) {
    header('Content-Type: application/json; charset=utf-8');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
        exit;
    }
    $mentah = (string) file_get_contents('php://input');
    if (strlen($mentah) > 600000) {
        http_response_code(413);
        echo json_encode(['ok' => false, 'error' => 'Payload too large']);
        exit;
    }
    $in = json_decode($mentah, true);
    if (!is_array($in)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Invalid JSON']);
        exit;
    }
    $bersih = [
        'ov'     => is_array($in['ov'] ?? null) ? $in['ov'] : [],
        'tkl'    => is_array($in['tkl'] ?? null) ? $in['tkl'] : [],
        'manual' => is_array($in['manual'] ?? null) ? $in['manual'] : [],
        'telat'  => is_string($in['telat'] ?? null) ? substr($in['telat'], 0, 20) : '',
        'libur'  => is_string($in['libur'] ?? null) ? substr($in['libur'], 0, 4000) : '',
        'susun'  => (($in['susun'] ?? '1') === '0') ? '0' : '1',
        'tkmode' => (($in['tkmode'] ?? '') === 'luas') ? 'luas' : 'histori',
    ];
    $kunciSimAjax = 'sim:' . substr(md5(fcScopeKey($pdo)), 0, 20);
    $ok = fcStateTulis($pdo, $kunciSimAjax, $bersih, fcPengguna());
    if (!$ok) { http_response_code(500); }
    echo json_encode(['ok' => $ok, 'waktu' => date('H:i:s')]);
    exit;
}

// Filter terakhir: dipulihkan bila halaman dibuka tanpa filter, disimpan saat "Tampilkan Pedoman" ditekan
function fcScopeKey(PDO $pdo): string {
    $u = $_SESSION['user_login'] ?? [];
    $role = is_array($u) ? strtolower(trim((string) ($u['role'] ?? ''))) : '';
    $wil = is_array($u) ? (int) ($u['wilayah_id'] ?? 0) : 0;
    if ($wil <= 0 && function_exists('buildScopeWilayahWhere')) {
        $sc = buildScopeWilayahWhere($pdo, 'a', 'fc_sc');
        $wil = (int) ($sc['wilayah_id'] ?? 0);
    }
    $lok = '';
    if ($role === 'kasbun' && is_array($u)) {
        $rawLok = $u['lokasi'] ?? [];
        $arrLok = is_array($rawLok) ? $rawLok : [$rawLok];
        $arrLok = array_values(array_filter(array_map(
            fn($x) => strtoupper(preg_replace('/\s+/', ' ', trim((string) $x)) ?? ''),
            $arrLok
        )));
        sort($arrLok);
        $lok = implode(',', $arrLok);
    }
    return $role . ':' . $wil . ':' . $lok;
}

$fcScopeKey = fcScopeKey($pdo);
$fcKunciFilter = 'filter:' . substr(md5(fcPengguna() . '|' . $fcScopeKey), 0, 20);
$fcKunciSim = 'sim:' . substr(md5($fcScopeKey), 0, 20);
$fcKunciFilterIsi = ['wilayah', 'kasbun', 'lokasi', 'jenis_aktivitas', 'status_tanaman', 'rentang', 'siklus', 'target_tk_hari'];

if (isset($_GET['reset'])) {
    fcStateHapus($pdo, $fcKunciFilter);
    header('Location: forecast.php');
    exit;
}
if (!isset($_GET['export'])) {
    if (empty(array_intersect(array_keys($_GET), $fcKunciFilterIsi))) {
        $tersimpan = fcStateBaca($pdo, $fcKunciFilter);
        if (
            !empty($tersimpan['q']) && is_array($tersimpan['q'])
            && (($tersimpan['scope'] ?? '') === $fcScopeKey)
        ) {
            foreach ($tersimpan['q'] as $k => $v) {
                if (in_array($k, $fcKunciFilterIsi, true) && is_scalar($v)) { $_GET[$k] = (string) $v; }
            }
            $_GET['hitung'] = '1';
        }
    } elseif (isset($_GET['hitung'])) {
        $q = [];
        foreach ($fcKunciFilterIsi as $k) {
            if (array_key_exists($k, $_GET) && is_scalar($_GET[$k])) { $q[$k] = (string) $_GET[$k]; }
        }
        fcStateTulis($pdo, $fcKunciFilter, ['q' => $q, 'scope' => $fcScopeKey], fcPengguna());
    }
}
$stateSim = fcStateBaca($pdo, $fcKunciSim);

const TOLERANSI_JEDA_HARI   = 3;
const BATAS_TERLAMBAT_HARI  = 180;
const JUMLAH_SIKLUS_PEDOMAN = 3;

const PEDOMAN_KASBUN_PER_WILAYAH = 3;
const PEDOMAN_TK_WEEDING_WILAYAH = 58;
const PEDOMAN_HA_PER_TK_HARI     = 0.25;
const PEDOMAN_HARI_KERJA_BULAN   = 25;

const IPTK_TK_PER_HA_HARI      = 0.12;
const LUAS_TANAM_AWAL          = 450;
const TK_KORET_AWAL            = 9;
const HARI_KERJA_AWAL          = 25;
const STATUS_STANDAR           = ['FC', 'SC', 'ST'];
const AKTIVITAS_STANDAR        = ['weeding' => 'weeding', 'koret' => 'koret'];
const TOLERANSI_STANDAR_PERSEN = 5;

function h($value): string {
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function parseTanggalAman(?string $tanggal): ?DateTimeImmutable {
    if (!$tanggal) return null;
    $tanggal = trim($tanggal);
    if ($tanggal === '' || $tanggal === '0000-00-00' || $tanggal === '-') return null;
    if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})/', $tanggal, $m)) {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $m[3] . '-' . str_pad($m[2], 2, '0', STR_PAD_LEFT) . '-' . str_pad($m[1], 2, '0', STR_PAD_LEFT));
        return $dt ?: null;
    }
    if (preg_match('/^(\d{4})[\/\-](\d{1,2})[\/\-](\d{1,2})/', $tanggal, $m)) {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $m[1] . '-' . str_pad($m[2], 2, '0', STR_PAD_LEFT) . '-' . str_pad($m[3], 2, '0', STR_PAD_LEFT));
        return $dt ?: null;
    }
    $ts = strtotime($tanggal);
    return $ts !== false ? new DateTimeImmutable(date('Y-m-d', $ts)) : null;
}

function parseAngkaAman($val): ?float {
    if ($val === null || $val === '') return null;
    if (is_int($val) || is_float($val)) return (float) $val;
    $str = trim((string) $val);
    if ($str === '' || $str === '-') return null;
    $str = str_replace(["\xc2\xa0", ' '], '', $str);
    if (strpos($str, ',') !== false && strpos($str, '.') !== false) {
        if (strrpos($str, ',') > strrpos($str, '.')) {
            $str = str_replace(['.', ','], ['', '.'], $str);
        } else {
            $str = str_replace(',', '', $str);
        }
    } elseif (strpos($str, ',') !== false) {
        $str = str_replace(',', '.', $str);
    }
    return is_numeric($str) ? (float) $str : null;
}

function angkaID(float $angka, int $desimal = 2): string {
    $hasil = number_format($angka, $desimal, ',', '.');
    if ($desimal > 0) $hasil = rtrim(rtrim($hasil, '0'), ',');
    return $hasil;
}

function fcTableExists(PDO $pdo, string $table): bool {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?");
    $stmt->execute([$table]);
    return (int) $stmt->fetchColumn() > 0;
}

function fcHasColumn(PDO $pdo, string $table, string $column): bool {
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

function fcScopeWhere(PDO $pdo, string $alias = 'a', string $prefix = 'fc_w'): array {
    $userLogin = $_SESSION['user_login'] ?? [];
    $adaWilCol = fcHasColumn($pdo, 'activities', 'wilayah_id');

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

function normLokasiFC(string $lok): string {
    return strtoupper(preg_replace('/\s+/', ' ', trim($lok)) ?? '');
}

function ambilDaftarKasbunFC(PDO $pdo, int $wilayahAktifId = 0): array {
    $hasKasbun = fcTableExists($pdo, 'kasbun');
    $hasUsers  = fcTableExists($pdo, 'users');
    $hasWilUsers  = $hasUsers && fcHasColumn($pdo, 'users', 'wilayah_id');
    $hasWilKasbun = $hasKasbun && fcHasColumn($pdo, 'kasbun', 'wilayah_id');
    $map = [];
    if ($hasKasbun) {
        $usersById = []; $usersByUsername = [];
        if ($hasUsers) {
            $sqlU = "SELECT id, username, nama_lengkap, role FROM users";
            $paramU = [];
            if ($wilayahAktifId > 0 && $hasWilUsers) {
                $sqlU .= " WHERE wilayah_id = ?";
                $paramU[] = $wilayahAktifId;
            }
            $stU = $pdo->prepare($sqlU);
            $stU->execute($paramU);
            foreach ($stU->fetchAll(PDO::FETCH_ASSOC) as $ur) {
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
        $stK = $pdo->prepare($sqlK);
        $stK->execute($paramK);
        foreach ($stK->fetchAll(PDO::FETCH_ASSOC) as $rk) {
            $kid = (int) $rk['id']; $uid = (int) ($rk['user_id'] ?? 0);
            $kode = strtoupper(trim((string) ($rk['kode_kasbun'] ?? '')));
            $uRow = $uid > 0 ? ($usersById[$uid] ?? null) : null;
            if (!$uRow && preg_match('/^KASBUN_(\d+)$/', $kode, $m)) $uRow = $usersByUsername['kasbun' . $m[1]] ?? null;
            $nama = trim((string) ($uRow['nama_lengkap'] ?? '')) ?: (trim((string) ($rk['nama_kasbun'] ?? '')) ?: ($kode !== '' ? $kode : ('Kasbun #' . $kid)));
            $key = 'k_' . $kid;
            $map[$key] = ['key' => $key, 'kasbun_id' => $kid, 'user_id' => $uid > 0 ? $uid : (int) ($uRow['id'] ?? 0), 'kode_kasbun' => $kode, 'username' => (string) ($uRow['username'] ?? ''), 'nama_tampil' => $nama];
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
        $stUK = $pdo->prepare($sqlUK);
        $stUK->execute($paramUK);
        foreach ($stUK->fetchAll(PDO::FETCH_ASSOC) as $ur) {
            $uid = (int) $ur['id']; $ada = false;
            foreach ($map as $item) { if ((int) $item['user_id'] === $uid) { $ada = true; break; } }
            if (!$ada) {
                $key = 'u_' . $uid;
                $map[$key] = ['key' => $key, 'kasbun_id' => 0, 'user_id' => $uid, 'kode_kasbun' => '', 'username' => (string) $ur['username'], 'nama_tampil' => trim((string) $ur['nama_lengkap']) ?: (string) $ur['username']];
            }
        }
    }
    $list = array_values($map);
    usort($list, static fn($a, $b) => strnatcasecmp($a['nama_tampil'], $b['nama_tampil']));
    return $list;
}

function ambilLokasiFilterKasbunFC(PDO $pdo, string $kasbunKey, array $daftarKasbun, ?string &$namaTerpilih = null): array {
    $namaTerpilih = '';
    if ($kasbunKey === '') return [];
    $dipilihRow = null;
    foreach ($daftarKasbun as $item) {
        if ($item['key'] === $kasbunKey || (ctype_digit($kasbunKey) && (int) $item['kasbun_id'] === (int) $kasbunKey) || (ctype_digit($kasbunKey) && (int) $item['kasbun_id'] === 0 && (int) $item['user_id'] === (int) $kasbunKey)) {
            $dipilihRow = $item; break;
        }
    }
    if ($dipilihRow === null) return [];
    $namaTerpilih = (string) $dipilihRow['nama_tampil'];
    $kid = (int) $dipilihRow['kasbun_id']; $uid = (int) $dipilihRow['user_id'];
    $lokasiMap = [];
    if ($kid > 0 && fcTableExists($pdo, 'kasbun_lokasi')) {
        $stmt = $pdo->prepare("SELECT lokasi FROM kasbun_lokasi WHERE kasbun_id = ? AND lokasi <> ''");
        $stmt->execute([$kid]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $lok) { $nk = normLokasiFC((string) $lok); if ($nk !== '') $lokasiMap[$nk] = $nk; }
    }
    if ($uid > 0 && fcTableExists($pdo, 'user_lokasi')) {
        $stmt = $pdo->prepare("SELECT lokasi FROM user_lokasi WHERE user_id = ? AND lokasi <> ''");
        $stmt->execute([$uid]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $lok) { $nk = normLokasiFC((string) $lok); if ($nk !== '') $lokasiMap[$nk] = $nk; }
    }
    return array_values($lokasiMap);
}

function medianAngka(array $angka): float {
    $angka = array_values($angka); sort($angka); $n = count($angka);
    if ($n === 0) return 0.0;
    $mid = intdiv($n, 2);
    return ($n % 2) ? (float) $angka[$mid] : ((float) $angka[$mid - 1] + (float) $angka[$mid]) / 2;
}
function jenisAktivitasStandar(string $deskripsi): string {
    foreach (AKTIVITAS_STANDAR as $kunci => $jenis) { if (stripos($deskripsi, (string) $kunci) !== false) return $jenis; }
    return '';
}
function statusMasukStandar(string $status): bool {
    foreach (STATUS_STANDAR as $kode) { if (stripos($status, $kode) !== false) return true; }
    return false;
}
function agregatStandar(array $baris): array {
    $out = ['weeding' => ['tk' => 0, 'luas' => 0.0, 'jadwal' => 0], 'koret' => ['tk' => 0, 'luas' => 0.0, 'jadwal' => 0]];
    foreach ($baris as $b) {
        if (empty($b['masuk_std']) || !isset($out[$b['jenis_std']])) continue;
        $out[$b['jenis_std']]['tk'] += (int) $b['est_tk_total'];
        $out[$b['jenis_std']]['luas'] += (float) $b['est_luas'];
        $out[$b['jenis_std']]['jadwal'] += 1;
    }
    return $out;
}
function barisBanding(string $nama, int $tk, float $luas, int $jadwal, float $stdHari, int $hariKerja): array {
    $rata = $hariKerja > 0 ? (int) ceil($tk / $hariKerja) : 0;
    $persen = ($stdHari > 0 && $jadwal > 0) ? ($rata / $stdHari * 100) : null;
    if ($jadwal === 0 || $stdHari <= 0 || $persen === null) { $kelas = 'baru'; $label = 'Belum ada acuan'; $persen = null; }
    elseif ($persen < 100 - TOLERANSI_STANDAR_PERSEN) { $kelas = 'kurang'; $label = 'Di bawah acuan'; }
    elseif ($persen > 100 + TOLERANSI_STANDAR_PERSEN) { $kelas = 'lebih'; $label = 'Di atas acuan'; }
    else { $kelas = 'sesuai'; $label = 'Sesuai acuan'; }
    return ['nama' => $nama, 'jadwal' => $jadwal, 'luas' => $luas, 'tk' => $tk, 'std_hari' => $stdHari, 'std_periode' => $stdHari * $hariKerja, 'rata' => $rata, 'selisih' => $rata - $stdHari, 'persen' => $persen, 'kelas' => $kelas, 'label' => $label];
}
function pecahEpisode(array $daftarTglObj, int $toleransi): array {
    if (empty($daftarTglObj)) return [];
    $episodes = [[$daftarTglObj[0]]];
    for ($i = 1, $n = count($daftarTglObj); $i < $n; $i++) {
        $prev = $daftarTglObj[$i - 1]; $curr = $daftarTglObj[$i];
        if ((int) $prev->diff($curr)->days <= $toleransi) $episodes[count($episodes) - 1][] = $curr;
        else $episodes[] = [$curr];
    }
    return $episodes;
}
function geserKeHariKerja(DateTimeImmutable $tgl, array $liburSet): DateTimeImmutable {
    $g = 0;
    while (((int) $tgl->format('N') === 7 || isset($liburSet[$tgl->format('Y-m-d')])) && $g++ < 365) $tgl = $tgl->modify('+1 day');
    return $tgl;
}
function hitungSelesaiHariKerja(DateTimeImmutable $mulai, int $durasiHariKerja, array $liburSet): DateTimeImmutable {
    $d = $mulai; $sisa = max(1, $durasiHariKerja) - 1; $g = 0;
    while ($sisa > 0 && $g++ < 730) { $d = $d->modify('+1 day'); if ((int) $d->format('N') !== 7 && !isset($liburSet[$d->format('Y-m-d')])) $sisa--; }
    return $d;
}
function proyeksikanKelompok(string $key, array $item, int $siklusPakai, DateTimeImmutable $tglAcuanObj, DateTimeImmutable $tglBatasAkhirObj, array $liburMap): ?array {
    ksort($item['tanggal_list']);
    $episodes = pecahEpisode(array_values($item['tanggal_list']), TOLERANSI_JEDA_HARI);
    $jmlEp = count($episodes);
    if ($jmlEp === 0) return null;
    $epTerakhir = $episodes[$jmlEp - 1];
    $tglMulaiHist = $epTerakhir[0]; $tglSelesaiHist = $epTerakhir[count($epTerakhir) - 1]; $jumlahHariKerja = count($epTerakhir);
    $durasiList = $tkList = $luasList = $luasAktifList = [];
    foreach ($episodes as $ep) {
        $tkEp = $luasEp = $luasAktifEp = 0.0;
        foreach ($ep as $dtEp) foreach (($item['baris_per_tgl'][$dtEp->format('Y-m-d')] ?? []) as $b) {
            $tkEp += (float) $b['tk_angka']; $luasEp += (float) $b['luas_angka']; $luasAktifEp += (float) $b['luas_aktif_angka'];
        }
        $durasiList[] = count($ep); $tkList[] = $tkEp; $luasList[] = $luasEp; $luasAktifList[] = $luasAktifEp;
    }
    $durasiForecast = max(1, (int) round(medianAngka(array_slice($durasiList, -JUMLAH_SIKLUS_PEDOMAN))));
    $tkPedoman = array_values(array_filter(array_slice($tkList, -JUMLAH_SIKLUS_PEDOMAN), fn($v) => $v > 0));
    $perkiraanTotalTK = !empty($tkPedoman) ? (int) ceil(array_sum($tkPedoman) / count($tkPedoman)) : 0;
    $tkPerHari = $perkiraanTotalTK > 0 ? (int) ceil($perkiraanTotalTK / $durasiForecast) : 0;
    $rataPos = function (array $d): float { $s = array_values(array_filter(array_slice($d, -JUMLAH_SIKLUS_PEDOMAN), fn($v) => $v > 0)); return !empty($s) ? array_sum($s) / count($s) : 0.0; };
    $jenisStd = jenisAktivitasStandar((string) $item['deskripsi']);
    $masukStd = $jenisStd !== '' && statusMasukStandar((string) $item['status_tanaman']);
    $rincianTanggalEpisode = [];
    foreach ($epTerakhir as $dtEp) {
        foreach (($item['baris_per_tgl'][$dtEp->format('Y-m-d')] ?? []) as $b) {
            $rincianTanggalEpisode[] = ['tanggal' => $dtEp->format('d/m/Y'), 'hari' => $dtEp->format('l'), 'luas' => $b['luas'], 'tk' => $b['tk'], 'catatan' => $b['catatan']];
        }
    }
    $barisDasar = [
        'key' => $key, 'id' => $item['id'], 'durasi_hari' => $durasiForecast, 'wilayah' => $item['wilayah'], 'lokasi' => $item['lokasi'],
        'status_tanaman' => $item['status_tanaman'], 'deskripsi' => $item['deskripsi'], 'kode_aktivitas' => $item['kode_aktivitas'],
        'hist_periode' => $jumlahHariKerja > 1 ? $tglMulaiHist->format('d/m/Y') . ' – ' . $tglSelesaiHist->format('d/m/Y') : $tglMulaiHist->format('d/m/Y'),
        'hist_durasi' => $jumlahHariKerja, 'tgl_dasar_hist' => $tglMulaiHist->format('d/m/Y'), 'siklus_hari' => $siklusPakai,
        'dasar_siklus' => 'Siklus ' . $siklusPakai . ' hari dari tanggal mulai', 'jumlah_siklus_histori' => $jmlEp,
        'est_luas' => $rataPos($luasList), 'est_luas_aktif' => $rataPos($luasAktifList), 'jenis_std' => $jenisStd, 'masuk_std' => $masukStd,
        'est_tk_total' => $perkiraanTotalTK, 'est_tk_harian' => $tkPerHari, 'rincian_tanggal' => $rincianTanggalEpisode,
    ];
    $tglMulaiForecast = geserKeHariKerja($tglMulaiHist->modify('+' . $siklusPakai . ' days'), $liburMap);
    $tglSelesaiForecast = hitungSelesaiHariKerja($tglMulaiForecast, $durasiForecast, $liburMap);
    if ($tglMulaiForecast < $tglAcuanObj) {
        $hariTerlambat = (int) $tglMulaiForecast->diff($tglAcuanObj)->days;
        if ($hariTerlambat > BATAS_TERLAMBAT_HARI) return ['bucket' => 'tidak_aktif', 'terlambat' => null, 'mendatang' => []];
        return ['bucket' => 'terlambat', 'terlambat' => $barisDasar + ['tgl_mulai' => $tglMulaiForecast->format('d/m/Y'), 'tgl_selesai' => $tglSelesaiForecast->format('d/m/Y'), 'tgl_sort' => $tglMulaiForecast->format('Y-m-d'), 'selisih_hari' => -$hariTerlambat, 'status_jadwal' => 'terlambat', 'terlambat_hari' => $hariTerlambat, 'putaran_ke' => 1, 'akumulasi_hari' => (int) $tglMulaiHist->diff($tglMulaiForecast)->days], 'mendatang' => []];
    }
    $mendatang = []; $putaran = 1;
    while ($tglMulaiForecast <= $tglBatasAkhirObj && $putaran <= 20) {
        $selisihHari = (int) $tglAcuanObj->diff($tglMulaiForecast)->days;
        $mendatang[] = $barisDasar + ['tgl_mulai' => $tglMulaiForecast->format('d/m/Y'), 'tgl_selesai' => $tglSelesaiForecast->format('d/m/Y'), 'tgl_sort' => $tglMulaiForecast->format('Y-m-d'), 'selisih_hari' => $selisihHari, 'status_jadwal' => $selisihHari === 0 ? 'hari_ini' : 'akan_datang', 'terlambat_hari' => 0, 'putaran_ke' => $putaran, 'akumulasi_hari' => (int) $tglMulaiHist->diff($tglMulaiForecast)->days];
        $putaran++;
        $tglMulaiForecast = geserKeHariKerja($tglMulaiHist->modify('+' . ($putaran * $siklusPakai) . ' days'), $liburMap);
        $tglSelesaiForecast = hitungSelesaiHariKerja($tglMulaiForecast, $durasiForecast, $liburMap);
    }
    return ['bucket' => 'mendatang', 'terlambat' => null, 'mendatang' => $mendatang];
}

function downloadXlsxForecast(string $filename, array $rows): void {
    $tempFile = tempnam(sys_get_temp_dir(), 'xlsx_fc_');
    $zip = new ZipArchive();
    if ($zip->open($tempFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) die('Gagal membuat file Excel (.xlsx).');
    $colName = function (int $i): string { $n = ''; while ($i >= 0) { $n = chr($i % 26 + 65) . $n; $i = intdiv($i, 26) - 1; } return $n; };
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Pedoman Forecast" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="3"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font><font><b/><sz val="12"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF145B25"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="2"><border/><border><left style="thin"/><right style="thin"/><top style="thin"/><bottom style="thin"/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="4"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/><xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/><xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1"/></cellXfs></styleSheet>');
    $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
    foreach ($rows as $rIdx => $rowInfo) {
        $rowNum = $rIdx + 1; $styleId = $rowInfo['style'] ?? 0; $sheetXml .= '<row r="' . $rowNum . '">';
        foreach (($rowInfo['cells'] ?? []) as $cIdx => $val) {
            $ref = $colName($cIdx) . $rowNum;
            if (is_int($val) || is_float($val)) $sheetXml .= '<c r="' . $ref . '" s="' . $styleId . '"><v>' . $val . '</v></c>';
            else $sheetXml .= '<c r="' . $ref . '" s="' . $styleId . '" t="inlineStr"><is><t>' . htmlspecialchars((string)$val, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</t></is></c>';
        }
        $sheetXml .= '</row>';
    }
    $sheetXml .= '</sheetData></worksheet>';
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
    $zip->close();
    if (ob_get_level()) ob_end_clean();
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($tempFile));
    readfile($tempFile); unlink($tempFile); exit;
}

$filterWilayah   = trim($_GET['wilayah'] ?? '');
$filterKasbun    = trim($_GET['kasbun'] ?? '');
$filterLokasi    = trim($_GET['lokasi'] ?? '');
$filterAktivitas = trim($_GET['jenis_aktivitas'] ?? '');
$filterStatus    = trim($_GET['status_tanaman'] ?? '');
$tglAcuanInput   = trim($_GET['tgl_acuan'] ?? date('Y-m-d'));
$rentangKeDepan  = (int) ($_GET['rentang'] ?? 30);
$siklusHari      = (int) ($_GET['siklus'] ?? 30);
$targetTkHariIn  = trim((string) ($_GET['target_tk_hari'] ?? ''));
$targetTkHariVal = $targetTkHariIn !== '' ? max(0.0, (float) (parseAngkaAman($targetTkHariIn) ?? 0.0)) : 0.0;
$kalBulanAwal    = trim($_GET['kal_bulan'] ?? '');
$kalTglAwal      = trim($_GET['kal_tgl'] ?? '');

$aktLower = strtolower($filterAktivitas);
$aktivitasPunyaIptk = false;
$ambilIptk = fn(string $k, float $def): ?float => array_key_exists($k, $_GET) ? (trim((string)$_GET[$k]) === '' ? null : parseAngkaAman($_GET[$k])) : $def;
$iptkIn = $aktivitasPunyaIptk ? $ambilIptk('iptk', IPTK_TK_PER_HA_HARI) : null;
$luasIn = $aktivitasPunyaIptk ? $ambilIptk('luas_tanam', LUAS_TANAM_AWAL) : null;
$koretIn = $aktivitasPunyaIptk ? $ambilIptk('tk_koret', TK_KORET_AWAL) : null;
$hkIn = $aktivitasPunyaIptk ? $ambilIptk('hari_kerja', (float) HARI_KERJA_AWAL) : null;
$iptkAktif = $aktivitasPunyaIptk && $iptkIn !== null && $iptkIn > 0 && $iptkIn <= 5 && $luasIn !== null && $luasIn > 0;
$tampilIptk  = $aktivitasPunyaIptk ? (array_key_exists('iptk', $_GET) ? trim((string)$_GET['iptk']) : angkaID(IPTK_TK_PER_HA_HARI, 3)) : '';
$tampilLuas  = $aktivitasPunyaIptk ? (array_key_exists('luas_tanam', $_GET) ? trim((string)$_GET['luas_tanam']) : angkaID(LUAS_TANAM_AWAL, 2)) : '';
$tampilKoret = $aktivitasPunyaIptk ? (array_key_exists('tk_koret', $_GET) ? trim((string)$_GET['tk_koret']) : angkaID(TK_KORET_AWAL, 1)) : '';
$tampilHK    = $aktivitasPunyaIptk ? (array_key_exists('hari_kerja', $_GET) ? trim((string)$_GET['hari_kerja']) : (string) HARI_KERJA_AWAL) : '';
$iptkInput = $iptkAktif ? (float) $iptkIn : 0.0;
$luasTanam = $iptkAktif ? (float) $luasIn : 0.0;
$tkKoretHari = $iptkAktif ? max(0.0, (float) ($koretIn ?? 0.0)) : 0.0;
$hariKerjaBulan = (int) ($hkIn ?? HARI_KERJA_AWAL);
if ($hariKerjaBulan < 1 || $hariKerjaBulan > 31) $hariKerjaBulan = HARI_KERJA_AWAL;
$isExportExcel = (isset($_GET['export']) && $_GET['export'] === 'xlsx');
if (!in_array($rentangKeDepan, [14, 30, 60, 90], true)) $rentangKeDepan = 30;
if (!in_array($siklusHari, [30, 45, 60], true)) $siklusHari = 30;

$tglAcuanObj = parseTanggalAman($tglAcuanInput) ?? new DateTimeImmutable('today');
$tglAcuanInput = $tglAcuanObj->format('Y-m-d');
$tglBatasAkhirObj = $tglAcuanObj->modify('+' . $rentangKeDepan . ' days');
$stdHariTotal = round($iptkInput * $luasTanam, 2);
$stdHariKoret = round($tkKoretHari, 2);
$stdHariWeeding = max(0.0, round($stdHariTotal - $stdHariKoret, 2));
$hariKerjaRentang = max(1, (int) round($hariKerjaBulan * $rentangKeDepan / 30));

$kolomAct = $pdo->query("SHOW COLUMNS FROM activities")->fetchAll(PDO::FETCH_COLUMN);
$kolomSap = $pdo->query("SHOW COLUMNS FROM sap_records")->fetchAll(PDO::FETCH_COLUMN);
$punyaTglSap = in_array('tanggal_realisasi', $kolomSap, true);
$colKodeBahan = in_array('kode_bahan', $kolomSap, true) ? 'sr.kode_bahan' : 'NULL';
$colDescBahan = in_array('deskripsi_bahan', $kolomSap, true) ? 'sr.deskripsi_bahan' : 'NULL';
$colLuasHasil = 'NULL';
foreach (['luas_hasil', 'hasil_luas', 'luas_hsl'] as $k) { if (in_array($k, $kolomSap, true)) { $colLuasHasil = 'sr.' . $k; break; } }
$colLuasAktif = in_array('luas_aktif', $kolomSap, true) ? 'sr.luas_aktif' : 'NULL';
if ($colLuasHasil === 'NULL' && $colLuasAktif !== 'NULL') $colLuasHasil = $colLuasAktif;
$colQtyResource = in_array('resource_qty', $kolomSap, true) ? 'sr.resource_qty' : (in_array('resource_bahan_alat', $kolomSap, true) ? 'sr.resource_bahan_alat' : (in_array('qty_resource', $kolomSap, true) ? 'sr.qty_resource' : 'NULL'));
$colUomResource = in_array('resource_uom', $kolomSap, true) ? 'sr.resource_uom' : (in_array('resource_bahan_alat_uom', $kolomSap, true) ? 'sr.resource_bahan_alat_uom' : (in_array('uom', $kolomSap, true) ? 'sr.uom' : 'NULL'));
$colSapId = in_array('id', $kolomSap, true) ? 'sr.id' : 'NULL';
$colGrp03Act = in_array('grp_lvl_03', $kolomAct, true) ? 'a.grp_lvl_03' : 'NULL';
$colGrp04Act = in_array('grp_lvl_04', $kolomAct, true) ? 'a.grp_lvl_04' : 'NULL';

$scopeFC = fcScopeWhere($pdo, 'a', 'fc_main');
$wilayahAktifIdFC = (int) ($scopeFC['wilayah_id'] ?? 0);

$userLogin = $_SESSION['user_login'] ?? [];
$roleUser = strtolower(trim((string) (is_array($userLogin) ? ($userLogin['role'] ?? '') : '')));
$isKawilLogin = function_exists('isKawil') ? (bool) isKawil($userLogin) : in_array($roleUser, ['kawil', 'admin', 'superadmin'], true);
$isKasbunLogin = ($roleUser === 'kasbun' && !$isKawilLogin);
$daftarKasbun = !$isKasbunLogin ? ambilDaftarKasbunFC($pdo, $wilayahAktifIdFC) : [];
$namaKasbunDipilih = '';
$lokasiKasbunFilter = (!$isKasbunLogin && $filterKasbun !== '') ? ambilLokasiFilterKasbunFC($pdo, $filterKasbun, $daftarKasbun, $namaKasbunDipilih) : [];

$kasbunLokasiMap = [];
foreach ($daftarKasbun as $kb) {
    $kbLokasi = ambilLokasiFilterKasbunFC($pdo, (string) $kb['key'], $daftarKasbun);
    if (!empty($kbLokasi)) {
        $kasbunLokasiMap[(string) $kb['key']] = $kbLokasi;
    }
}

$stWil = $pdo->prepare("SELECT DISTINCT wilayah FROM activities a WHERE " . $scopeFC['sql'] . " AND wilayah IS NOT NULL AND wilayah <> '' ORDER BY wilayah");
$stWil->execute($scopeFC['params']);
$daftarWilayah = $stWil->fetchAll(PDO::FETCH_COLUMN);

$stLok = $pdo->prepare("SELECT DISTINCT lokasi FROM activities a WHERE " . $scopeFC['sql'] . " AND lokasi IS NOT NULL AND lokasi <> '' ORDER BY lokasi");
$stLok->execute($scopeFC['params']);
$daftarLokasi = $stLok->fetchAll(PDO::FETCH_COLUMN);

$stAkt = $pdo->prepare("SELECT DISTINCT deskripsi FROM activities a WHERE " . $scopeFC['sql'] . " AND deskripsi IS NOT NULL AND deskripsi <> '' ORDER BY deskripsi");
$stAkt->execute($scopeFC['params']);
$daftarAktivitas = $stAkt->fetchAll(PDO::FETCH_COLUMN);

$stSts = $pdo->prepare("SELECT DISTINCT status_tanaman FROM activities a WHERE " . $scopeFC['sql'] . " AND status_tanaman IS NOT NULL AND status_tanaman <> '' ORDER BY status_tanaman");
$stSts->execute($scopeFC['params']);
$daftarStatusTanaman = $stSts->fetchAll(PDO::FETCH_COLUMN);

$tampilkanHasil = ($filterWilayah !== '' || $filterKasbun !== '' || $filterLokasi !== '' || $filterAktivitas !== '' || $filterStatus !== '' || isset($_GET['hitung']) || $isExportExcel || $kalBulanAwal !== '' || $kalTglAwal !== '');
$daftarForecast = $daftarTerlambat = $dataSimulasiAwal = [];
$jumlahTidakAktif = 0;

if ($tampilkanHasil) {
    $liburMap = array_fill_keys(array_keys(daftarHariLibur()), true);
    $orderSap = in_array('id', $kolomSap, true) ? ', sr.id ASC' : '';
    $tglExpr = $punyaTglSap ? "COALESCE(NULLIF(TRIM(CAST(sr.tanggal_realisasi AS CHAR)), ''), NULLIF(TRIM(CAST(sr.tanggal_realisasi AS CHAR)), '0000-00-00'), a.tanggal_realisasi)" : "a.tanggal_realisasi";
    $sql = "SELECT a.id, {$colSapId} AS sap_id, TRIM(a.wilayah) AS wilayah, TRIM(a.lokasi) AS lokasi, TRIM(a.status_tanaman) AS status_tanaman, TRIM(a.deskripsi) AS deskripsi, a.kode_aktivitas, {$tglExpr} AS tanggal_realisasi, {$colKodeBahan} AS kode_bahan, {$colDescBahan} AS deskripsi_bahan, {$colLuasHasil} AS luas_hasil_val, {$colLuasAktif} AS luas_aktif_val, {$colQtyResource} AS qty_val, {$colUomResource} AS uom_val, {$colGrp03Act} AS grp_lvl_03, {$colGrp04Act} AS grp_lvl_04 FROM activities a LEFT JOIN sap_records sr ON sr.activity_id = a.id WHERE " . $scopeFC['sql'] . " ORDER BY a.wilayah, a.lokasi, a.deskripsi, tanggal_realisasi ASC, a.id ASC{$orderSap}";
    $stmtMain = $pdo->prepare($sql);
    $stmtMain->execute($scopeFC['params']);
    $semuaBaris = $stmtMain->fetchAll(PDO::FETCH_ASSOC);
    $kelompok = [];
    $lokasiUserRaw = is_array($userLogin) ? ($userLogin['lokasi'] ?? []) : [];
    $lokasiUserList = is_string($lokasiUserRaw) && trim($lokasiUserRaw) !== '' ? [normLokasiFC($lokasiUserRaw)] : array_values(array_filter(array_map(fn($x) => normLokasiFC((string)$x), is_array($lokasiUserRaw) ? $lokasiUserRaw : [])));
    if (empty($lokasiUserList) && is_array($userLogin) && !empty($userLogin['id']) && fcTableExists($pdo, 'user_lokasi')) {
        $stUL = $pdo->prepare("SELECT lokasi FROM user_lokasi WHERE user_id = ? AND lokasi <> ''");
        $stUL->execute([(int) $userLogin['id']]);
        foreach ($stUL->fetchAll(PDO::FETCH_COLUMN) as $lk) {
            $nk = normLokasiFC((string) $lk);
            if ($nk !== '') $lokasiUserList[] = $nk;
        }
    }
    foreach ($semuaBaris as $row) {
        $lokNorm = normLokasiFC((string) ($row['lokasi'] ?? ''));
        if ($isKasbunLogin && (empty($lokasiUserList) || !in_array($lokNorm, $lokasiUserList, true))) continue;
        if (!$isKasbunLogin && $filterKasbun !== '' && (empty($lokasiKasbunFilter) || !in_array($lokNorm, $lokasiKasbunFilter, true))) continue;
        if ($filterWilayah !== '' && stripos((string)$row['wilayah'], $filterWilayah) === false && stripos((string)($row['grp_lvl_03'] ?? ''), $filterWilayah) === false && stripos((string)($row['grp_lvl_04'] ?? ''), $filterWilayah) === false) continue;
        if ($filterLokasi !== '' && stripos((string)$row['lokasi'], $filterLokasi) === false) continue;
        if ($filterAktivitas !== '' && stripos((string)$row['deskripsi'], $filterAktivitas) === false) continue;
        if ($filterStatus !== '' && stripos((string)$row['status_tanaman'], $filterStatus) === false) continue;
        $tglObj = parseTanggalAman($row['tanggal_realisasi']);
        if (!$tglObj || $tglObj > $tglAcuanObj) continue;
        $key = implode('|', [trim((string)$row['wilayah']), trim((string)$row['lokasi']), trim((string)$row['kode_aktivitas']), trim((string)$row['deskripsi'])]);
        if (!isset($kelompok[$key])) $kelompok[$key] = ['id' => (int)$row['id'], 'wilayah' => $row['wilayah'], 'lokasi' => $row['lokasi'], 'status_tanaman' => $row['status_tanaman'], 'status_tgl' => $tglObj, 'deskripsi' => $row['deskripsi'], 'kode_aktivitas' => $row['kode_aktivitas'], 'tanggal_list' => [], 'baris_per_tgl' => []];
        if ($tglObj >= $kelompok[$key]['status_tgl'] && trim((string)$row['status_tanaman']) !== '') { $kelompok[$key]['status_tanaman'] = $row['status_tanaman']; $kelompok[$key]['status_tgl'] = $tglObj; }
        $tglYmd = $tglObj->format('Y-m-d');
        $kelompok[$key]['tanggal_list'][$tglYmd] = $tglObj;
        $luasVal = parseAngkaAman($row['luas_hasil_val']); $luasAktifVal = parseAngkaAman($row['luas_aktif_val']);
        $kodeBahan = strtoupper(trim((string)($row['kode_bahan'] ?? ''))); $uomVal = strtoupper(trim((string)($row['uom_val'] ?? ''))); $descBahan = strtolower(trim((string)($row['deskripsi_bahan'] ?? ''))); $qtyVal = parseAngkaAman($row['qty_val']);
        $isBarisTK = ($kodeBahan === 'TK' || $uomVal === 'PRS' || strpos($descBahan, 'tenaga kerja') !== false);
        $kelompok[$key]['baris_per_tgl'][$tglYmd][] = ['luas' => ($luasVal !== null && $luasVal > 0) ? angkaID($luasVal) . ' Ha' : '-', 'luas_angka' => ($isBarisTK && $luasVal !== null && $luasVal > 0) ? $luasVal : 0.0, 'luas_aktif_angka' => ($isBarisTK && $luasAktifVal !== null && $luasAktifVal > 0) ? $luasAktifVal : 0.0, 'tk' => ($isBarisTK && $qtyVal !== null && $qtyVal > 0) ? angkaID($qtyVal, 1) . ' ' . ($uomVal !== '' ? $uomVal : 'PRS') : '-', 'tk_angka' => ($isBarisTK && $qtyVal !== null && $qtyVal > 0) ? $qtyVal : 0.0, 'catatan' => trim(((string)($row['kode_bahan'] ?? '')) . ' ' . ((string)($row['deskripsi_bahan'] ?? ''))) ?: 'Baris Realisasi'];
    }
    foreach ($kelompok as $key => $item) {
        $hasil = proyeksikanKelompok($key, $item, $siklusHari, $tglAcuanObj, $tglBatasAkhirObj, $liburMap);
        if ($hasil === null) continue;
        if ($hasil['bucket'] === 'tidak_aktif') { $jumlahTidakAktif++; continue; }
        if ($hasil['bucket'] === 'terlambat' && $hasil['terlambat'] !== null) {
            $t = $hasil['terlambat']; $daftarTerlambat[] = $t;
            $dataSimulasiAwal[] = ['on' => false, 'bucket' => 'terlambat', 'lokasi' => (string)$t['lokasi'], 'wilayah' => (string)$t['wilayah'], 'aktivitas' => (string)$t['deskripsi'], 'status' => (string)$t['status_tanaman'], 'jenis' => (string)$t['jenis_std'], 'std' => (bool)$t['masuk_std'], 'mulai' => (string)$t['tgl_sort'], 'durasi' => (int)$t['durasi_hari'], 'luas' => round((float)$t['est_luas'], 2), 'tk' => (int)$t['est_tk_total'], 'telat' => (int)$t['terlambat_hari']];
            continue;
        }
        foreach ($hasil['mendatang'] as $m) {
            $daftarForecast[] = $m;
            $dataSimulasiAwal[] = ['on' => true, 'bucket' => 'mendatang', 'lokasi' => (string)$m['lokasi'], 'wilayah' => (string)$m['wilayah'], 'aktivitas' => (string)$m['deskripsi'], 'status' => (string)$m['status_tanaman'], 'jenis' => (string)$m['jenis_std'], 'std' => (bool)$m['masuk_std'], 'mulai' => (string)$m['tgl_sort'], 'durasi' => (int)$m['durasi_hari'], 'luas' => round((float)$m['est_luas'], 2), 'tk' => (int)$m['est_tk_total'], 'telat' => 0];
        }
    }
    $urutJadwal = fn($a, $b) => strcmp($a['tgl_sort'], $b['tgl_sort']) ?: (strnatcasecmp((string)$a['lokasi'], (string)$b['lokasi']) ?: strcmp((string)$a['wilayah'], (string)$b['wilayah']));
    usort($daftarForecast, $urutJadwal); usort($daftarTerlambat, $urutJadwal);
}

$totalJadwalMendatang = count($daftarForecast);
$totalHariKerjaSemua = array_sum(array_column($daftarForecast, 'durasi_hari'));
$totalKebutuhanTK = array_sum(array_column($daftarForecast, 'est_tk_total'));
$jumlahTerlambat = count($daftarTerlambat);
$kunciUnik = []; $totalLuasMendatang = $totalLuasAktifMendatang = 0.0;
foreach ($daftarForecast as $fr) { $kunciUnik[$fr['key']] = true; $totalLuasMendatang += (float)$fr['est_luas']; $totalLuasAktifMendatang += (float)$fr['est_luas_aktif']; }
$totalLokasiUnik = count($kunciUnik);
$agMendatang = agregatStandar($daftarForecast); $agTerlambat = agregatStandar($daftarTerlambat);
$tabelBanding = [
    barisBanding('Weeding manual', $agMendatang['weeding']['tk'], $agMendatang['weeding']['luas'], $agMendatang['weeding']['jadwal'], $stdHariWeeding, $hariKerjaRentang),
    barisBanding('Koret', $agMendatang['koret']['tk'], $agMendatang['koret']['luas'], $agMendatang['koret']['jadwal'], $stdHariKoret, $hariKerjaRentang),
    barisBanding('Weeding + Koret', $agMendatang['weeding']['tk'] + $agMendatang['koret']['tk'], $agMendatang['weeding']['luas'] + $agMendatang['koret']['luas'], $agMendatang['weeding']['jadwal'] + $agMendatang['koret']['jadwal'], $stdHariTotal, $hariKerjaRentang),
];
$bandingTermasukTerlambat = $agTerlambat['weeding']['jadwal'] > 0 ? barisBanding('Weeding manual + terlambat', $agMendatang['weeding']['tk'] + $agTerlambat['weeding']['tk'], $agMendatang['weeding']['luas'] + $agTerlambat['weeding']['luas'], $agMendatang['weeding']['jadwal'] + $agTerlambat['weeding']['jadwal'], $stdHariWeeding, $hariKerjaRentang) : null;
$bandingWeeding = $tabelBanding[0];
$adaStandarAktivitas = ($agMendatang['weeding']['jadwal'] + $agMendatang['koret']['jadwal']) > 0;
$rataHistLain = $hariKerjaRentang > 0 ? (int) ceil($totalKebutuhanTK / $hariKerjaRentang) : 0;
$sumberAcuanLain = $targetTkHariVal > 0 ? 'Target' : 'Histori';
$acuanHariLain = $targetTkHariVal > 0 ? $targetTkHariVal : (float) $rataHistLain;
$barisLain = (!$adaStandarAktivitas && $totalJadwalMendatang > 0) ? barisBanding($filterAktivitas !== '' ? $filterAktivitas : 'Aktivitas terpilih', (int)$totalKebutuhanTK, (float)$totalLuasMendatang, (int)$totalJadwalMendatang, $acuanHariLain, $hariKerjaRentang) : null;

function labelMulaiDalam(array $item): string {
    if ($item['status_jadwal'] === 'terlambat') return 'Terlambat ' . $item['terlambat_hari'] . ' hari';
    return $item['selisih_hari'] === 0 ? 'Hari Ini' : $item['selisih_hari'] . ' hari lagi';
}
function formatSelisihHari(float $selisih): string { return ($selisih > 0 ? '+' : '') . angkaID($selisih, 1) . ' TK/hr'; }

if ($isExportExcel) {
    $wilSlug = $filterWilayah !== '' ? preg_replace('/[^A-Za-z0-9_-]/', '', $filterWilayah) : 'Semua';
    $namaFile = 'Pedoman_Forecast_' . $wilSlug . '_' . $rentangKeDepan . 'Hari_' . $tglAcuanObj->format('Ymd') . '.xlsx';
    $excelRows = [
        ['style' => 2, 'cells' => ['PEDOMAN JADWAL AKTIVITAS DARI HISTORI (' . $rentangKeDepan . ' HARI KE DEPAN)']],
        ['style' => 0, 'cells' => ['Periode: ' . $tglAcuanObj->format('d/m/Y') . ' s/d ' . $tglBatasAkhirObj->format('d/m/Y'), 'Siklus standar: ' . $siklusHari . ' hari', 'Total Baris: ' . $totalJadwalMendatang, 'Terlambat: ' . $jumlahTerlambat, 'Est. Total TK: ' . $totalKebutuhanTK . ' PRS']],
        ['style' => 0, 'cells' => []],
        ['style' => 1, 'cells' => ['No.', 'Wilayah', 'Lokasi', 'Status', 'Aktivitas', 'Histori Terakhir', 'Durasi', 'Perkiraan Berikutnya', 'Status Jadwal', 'Luas Aktif (Ha)', 'Luas Hasil (Ha)', 'Est. TK (PRS)', 'Dasar Siklus']]
    ];
    foreach ($daftarForecast as $idx => $item) {
        $excelRows[] = ['style' => 3, 'cells' => [$idx + 1, (string)($item['wilayah'] ?: '-'), (string)($item['lokasi'] ?: '-'), (string)($item['status_tanaman'] ?: '-'), (string)($item['deskripsi'] ?: '-'), $item['hist_periode'], $item['durasi_hari'] . ' hari', ($item['durasi_hari'] > 1 ? $item['tgl_mulai'] . ' – ' . $item['tgl_selesai'] : $item['tgl_mulai']) . ' (Siklus #' . $item['putaran_ke'] . ')', labelMulaiDalam($item), round($item['est_luas_aktif'], 2), round($item['est_luas'], 2), $item['est_tk_total'], $item['dasar_siklus']]];
    }
    downloadXlsxForecast($namaFile, $excelRows);
}

$queryExcel = $_GET; $queryExcel['hitung'] = '1'; $queryExcel['export'] = 'xlsx';
$urlExportExcel = 'forecast.php?' . http_build_query($queryExcel);

renderGgfHeader('Pedoman Jadwal (Forecast)', 'Perkiraan jadwal pengerjaan berikutnya berdasarkan pola histori tiap lokasi', 'forecast');
?>

<style>
[hidden] { display: none !important; }
.fc-iptk-group { margin-top: 16px; padding: 14px 16px; border: 0.5px solid var(--ggf-line); border-radius: 16px; background: var(--ggf-green-soft); }
.fc-iptk-head { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 10px; }
.fc-iptk-opsi { font-size: 12px; color: var(--ggf-muted); font-weight: 600; }
.fc-iptk-head .ggf-btn { padding: 6px 14px; min-height: 0; font-size: 12.5px; }
details.fc-lipat > summary { cursor: pointer; font-weight: 800; font-size: 15px; list-style: none; display: flex; align-items: center; gap: 8px; }
details.fc-lipat > summary::-webkit-details-marker { display: none; }
details.fc-lipat > summary::before { content: '\25B8'; display: inline-block; transition: transform .2s; color: var(--ggf-muted); }
details.fc-lipat[open] > summary::before { transform: rotate(90deg); }
details.fc-lipat > summary .fc-sum-sub { font-size: 12.5px; font-weight: 600; color: var(--ggf-muted); }
.fc-filter-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(215px, 1fr)); gap: 14px; }
.fc-field { position: relative; }
.fc-field label { display: block; font-size: 12px; font-weight: 700; margin-bottom: 6px; }
.fc-hint { font-size: 11px; color: var(--ggf-muted); margin-top: 4px; }
.fc-field input, .fc-field select { width: 100%; min-width: 0; padding: 9px 11px; border: 1px solid var(--ggf-line); border-radius: 8px; background: #fff; font-size: 13px; color: var(--ggf-text); box-sizing: border-box; }
.fc-field input:focus, .fc-field select:focus { outline: none; border-color: var(--ggf-green); }
.ac-list { position: absolute; top: 100%; left: 0; right: 0; z-index: 99; background: #fff; border: 1px solid var(--ggf-line); border-top: none; border-radius: 0 0 8px 8px; max-height: 210px; overflow-y: auto; box-shadow: 0 8px 18px rgba(0, 0, 0, 0.08); display: none; }
.ac-list.show { display: block; }
.ac-item { padding: 8px 11px; font-size: 13px; cursor: pointer; border-bottom: 1px solid #f0f4f1; }
.ac-item:hover, .ac-item.active { background: var(--ggf-green-soft); color: var(--ggf-green-dark); font-weight: 700; }
.fc-actions { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-top: 16px; padding-top: 14px; border-top: 1px solid var(--ggf-line); }
.fc-metrics { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 14px; margin-bottom: 18px; }
.fc-metric { background: #fff; border: 1px solid var(--ggf-line); border-radius: 10px; padding: 15px; }
.fc-metric.highlight { border-color: #f0c999; background: #fffcf7; }
.fc-metric.late { border-color: #f3c4bd; background: #fdf6f5; }
.fc-metric.late .fc-metric-val { color: #9e3025; }
.fc-metric-label { font-size: 12px; color: var(--ggf-muted); margin-bottom: 6px; }
.fc-metric-val { font-size: 20px; font-weight: 700; color: var(--ggf-green-dark); }
.fc-metric-sub { font-size: 11.5px; color: var(--ggf-muted); margin-top: 3px; }
.fc-metric.highlight .fc-metric-val { color: #b85d00; }
.badge-durasi { display: inline-block; padding: 3px 9px; border-radius: 999px; font-size: 11.5px; font-weight: 700; background: #edf6ef; color: #145b25; border: 1px solid #b9dec1; white-space: nowrap; }
.badge-waktu { display: inline-block; padding: 4px 9px; border-radius: 6px; font-size: 11.5px; font-weight: 700; background: var(--ggf-green-soft); color: var(--ggf-green-dark); white-space: nowrap; }
.badge-dekat { background: var(--ggf-gold-soft); color: #6e5200; }
.badge-telat { display: inline-block; padding: 4px 10px; border-radius: 999px; font-size: 11.5px; font-weight: 700; background: #fbe8e5; color: #9e3025; border: 0.5px solid #f3c4bd; white-space: nowrap; }
.badge-netral { display: inline-block; padding: 4px 10px; border-radius: 999px; font-size: 11.5px; font-weight: 700; background: #f2f5f3; color: #55665c; border: 0.5px solid var(--ggf-line); white-space: nowrap; }
.badge-tk { display: inline-block; padding: 3px 8px; border-radius: 6px; background: #fff2e2; color: #b85d00; font-weight: 700; font-size: 12px; white-space: nowrap; }
.tgl-sub-list { display: block; font-size: 11px; color: var(--ggf-muted); margin-top: 2px; }
.fc-detail-link { color: #145b25; font-weight: 700; text-decoration: underline; cursor: pointer; margin-left: 4px; }
.sim-tambah { margin: 0 0 16px; padding: 14px 16px; border: 0.5px dashed var(--ggf-line); border-radius: 14px; }
.sim-tag { display: inline-block; margin-left: 6px; padding: 1px 7px; border-radius: 999px; background: var(--ggf-gold-soft); font-size: 11px; font-weight: 700; color: var(--ggf-text); }
.sim-hapus { border: 0; background: none; cursor: pointer; color: #d63031; font-size: 16px; line-height: 1; padding: 2px 4px; }
.fc-modal-backdrop { display: none; position: fixed; inset: 0; background: rgba(15, 28, 19, 0.5); z-index: 9999; align-items: center; justify-content: center; padding: 16px; }
.fc-modal-card { background: #ffffff; width: 100%; max-width: 720px; border-radius: 14px; overflow: hidden; box-shadow: 0 18px 42px rgba(0, 0, 0, 0.22); border-top: 4px solid #1e7e34; }
.fc-modal-head { padding: 16px 20px; border-bottom: 1px solid var(--ggf-line); display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; }
.fc-modal-close { border: 1px solid var(--ggf-line); background: #f5f8f6; width: 30px; height: 30px; border-radius: 50%; font-weight: 700; cursor: pointer; }
.fc-modal-body { padding: 16px 20px; }
.fc-modal-banner { background: #f3faf5; border: 1px solid #c3e2ca; border-radius: 10px; padding: 11px 14px; font-size: 13px; color: #145b25; margin-bottom: 14px; line-height: 1.55; }
.fc-modal-table-wrap { max-height: 320px; overflow-y: auto; border: 1px solid var(--ggf-line); border-radius: 10px; }
.fc-modal-table { width: 100%; border-collapse: collapse; font-size: 13px; }
.fc-modal-table th { background: #145b25; color: #ffffff; text-align: left; padding: 9px 12px; position: sticky; top: 0; }
.fc-modal-table td { padding: 8px 12px; border-bottom: 1px solid #eef3ef; }
.fc-modal-foot { padding: 12px 20px; border-top: 1px solid var(--ggf-line); text-align: right; background: #fafcfa; }

/* Kalender Kerja */
.kal-card { background: var(--ggf-surface); border: 0.5px solid var(--ggf-line); border-radius: 24px; padding: 22px; box-shadow: inset 0 4px 0 var(--ggf-gold), 0 1px 2px rgba(20, 91, 37, 0.05), 0 8px 28px rgba(20, 91, 37, 0.07); color: var(--ggf-text); max-width: 100%; overflow-x: clip; margin-top: 18px; }
.kal-top { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; }
.kal-top > div { min-width: 0; }
.kal-top h3 { margin: 0; font-size: 16px; color: var(--ggf-green-dark); }
.kal-sub { font-size: 12.5px; color: var(--ggf-muted); margin-top: 2px; }
.kal-nav { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.kal-nav button { border: 0.5px solid var(--ggf-line); background: var(--ggf-surface); color: var(--ggf-text); border-radius: 999px; padding: 6px 13px; min-height: 38px; font-weight: 700; font-size: 13px; cursor: pointer; }
.kal-nav .kal-bulan { min-width: 150px; text-align: center; font-weight: 800; font-size: 15px; }
.kal-alur { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; margin-bottom: 14px; }
.kal-langkah { display: flex; gap: 10px; align-items: flex-start; padding: 10px 12px; border-radius: 16px; border: 0.5px solid var(--ggf-line); font-size: 12.5px; line-height: 1.5; min-width: 0; }
.kal-langkah .kal-warna { flex: 0 0 14px; height: 14px; border-radius: 999px; margin-top: 3px; }
.kal-langkah .realisasi { background: var(--ggf-green); }
.kal-langkah .rencana { background: var(--ggf-gold); }
.kal-langkah .terlambat { background: #d63031; }
.kal-langkah .kal-warna.libur { background: #d63031; }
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
.kal-cell { min-height: 98px; border: 0.5px solid var(--ggf-line); border-radius: 14px; padding: 5px; min-width: 0; display: flex; flex-direction: column; gap: 4px; cursor: pointer; background: var(--glass-row); }
.kal-cell.kosong { background: transparent; border-color: transparent; cursor: default; }
.kal-cell.hari-ini { border: 1.5px solid var(--ggf-green); }
.kal-cell.dipilih { outline: 2px solid var(--ggf-gold); outline-offset: -1px; }
.kal-cell.libur { background: rgba(214, 48, 49, 0.07); }
.kal-num { font-size: 12.5px; font-weight: 800; display: flex; justify-content: space-between; gap: 4px; }
.kal-cell.libur .kal-num > span:first-child, .kal-libur-nama { color: #d63031; font-size: 9.5px; font-weight: 700; text-align: right; line-height: 1.2; }
.kal-line { display: block; width: 100%; text-align: left; border: 0; border-left: 3px solid; border-radius: 10px; padding: 4px 6px; font: inherit; font-size: 11px; line-height: 1.3; cursor: pointer; color: var(--ggf-text); }
.kal-line b { display: block; font-weight: 800; }
.kal-line span { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; color: var(--ggf-muted); font-size: 10.5px; overflow: hidden; }
.kal-badge { display: inline-block; padding: 1px 7px; margin-left: 4px; border-radius: 999px; font-size: 10.5px; font-weight: 800; line-height: 1.5; }
.kal-badge.mundur { background: #fde2e2; color: #b42323; }
.kal-badge.maju { background: #dff3e4; color: #1e7e34; }
.kal-line.realisasi { background: var(--ggf-green-soft); border-left-color: var(--ggf-green); }
.kal-line.rencana { background: var(--ggf-gold-soft); border-left-color: var(--ggf-gold); }
.kal-line.rencana.lebih { border-left-color: #d63031; }
.kal-line.rencana.kurang { border-left-color: #8a8f98; }
.kal-stat { margin: 4px 0 10px; font-size: 12.5px; color: var(--ggf-muted); }
.kal-stat b.sesuai { color: var(--ggf-green); } .kal-stat b.lebih { color: #d63031; } .kal-stat b.kurang { color: #b26a00; }
.kal-agenda { border: 0.5px solid var(--ggf-line); border-radius: 18px; padding: 14px; max-height: 640px; overflow: auto; background: var(--ggf-surface); min-width: 0; }
.kal-agenda h4 { margin: 0 0 2px; font-size: 14.5px; }
.kal-agenda .kal-tglnote { font-size: 12px; color: #d63031; font-weight: 700; margin-bottom: 6px; }
.kal-agenda h5 { margin: 14px 0 6px; font-size: 12.5px; display: flex; align-items: center; gap: 7px; }
.kal-agenda h5 i { width: 10px; height: 10px; border-radius: 999px; display: inline-block; }
.kal-agenda h5 i.realisasi { background: var(--ggf-green); }
.kal-agenda h5 i.rencana { background: var(--ggf-gold); }
.kal-item { padding: 8px 10px; border-radius: 14px; border: 0.5px solid var(--ggf-line); margin-bottom: 6px; font-size: 12.5px; line-height: 1.45; }
.kal-item strong { font-size: 13.5px; }
.kal-kosong { font-size: 12.5px; color: var(--ggf-muted); padding: 10px 2px; }
#kalTelatJudul::before { content: ""; display: inline-block; width: 11px; height: 11px; border-radius: 999px; background: #d63031; margin-right: 8px; vertical-align: -1px; }
#kalAgenda .kal-judul { font-size: 13.5px; overflow-wrap: anywhere; }
#kalAgenda .kal-sub { display: block; margin-top: 2px; font-size: 12px; color: var(--ggf-muted); overflow-wrap: anywhere; }
#kalAgenda .kal-sub b { color: var(--ggf-text); }
#kalAgenda .kal-tkinput { display: flex; align-items: center; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
#kalAgenda .kal-tkinput label { flex: 1 1 auto; margin: 0; font-size: 12px; font-weight: 700; min-width: 120px; }
#kalAgenda .kal-tkinput input[type="text"][data-u] { flex: 0 0 70px !important; width: 70px !important; min-width: 0 !important; height: 34px !important; min-height: 0 !important; padding: 0 8px !important; font-size: 13px !important; border-radius: 999px !important; text-align: center; box-sizing: border-box; }
#kalAgenda .kal-tkinput button { flex: 0 0 auto; width: auto !important; height: 34px; padding: 0 14px; font-size: 12px; border-radius: 999px; margin: 0; }
details.kal-telat { margin-top: 16px; border-top: 0.5px solid var(--ggf-line); padding-top: 12px; }
details.kal-telat > summary { cursor: pointer; font-weight: 800; font-size: 13.5px; color: #d63031; }
.kal-telat-wrap { max-height: 320px; overflow: auto; -webkit-overflow-scrolling: touch; margin-top: 10px; }
.kal-telat table { width: 100%; min-width: 640px; border-collapse: collapse; font-size: 12.5px; }
.kal-telat th, .kal-telat td { text-align: left; padding: 6px 8px; border-bottom: 0.5px solid var(--ggf-line); }
.kal-telat th { color: var(--ggf-muted); font-size: 12px; }
@media (max-width: 1100px) { .kal-body { grid-template-columns: 1fr; } .kal-agenda { max-height: 480px; } }
@media (max-width: 760px) { .kal-card { border-radius: 20px; padding: 14px; } .kal-alur, .kal-filter { grid-template-columns: 1fr; } .kal-head, .kal-grid { min-width: 500px; } .kal-cell { min-height: 76px; padding: 4px; } .kal-line { font-size: 10px; padding: 3px 5px; } .kal-line span { display: none; } }
@media (max-width: 560px) { .fc-filter-grid, .fc-metrics { grid-template-columns: 1fr; } .fc-actions .ggf-btn { flex: 1 1 auto; text-align: center; } }
</style>

<script>try { history.scrollRestoration = 'manual'; } catch (e) {} window.addEventListener('load', function () { if (!location.hash) window.scrollTo(0, 0); });</script>
<?php
$pedKasbun = PEDOMAN_KASBUN_PER_WILAYAH;
$pedTk = PEDOMAN_TK_WEEDING_WILAYAH;
$pedPerMandor = $pedKasbun > 0 ? $pedTk / $pedKasbun : 0;
$pedHaHari = $pedTk * PEDOMAN_HA_PER_TK_HARI;
$pedHaBulan = $pedHaHari * PEDOMAN_HARI_KERJA_BULAN;
?>
<section class="ggf-card" id="fcPedoman" style="margin-bottom:14px;">
    <strong style="font-size:15px;">Pedoman Weeding per Wilayah</strong>
    <div class="fc-hint" style="margin-top:6px;line-height:1.7;">
        1 wilayah = <b><?= (int) $pedKasbun ?> kasbun</b>, tiap kasbun <b>1 mandor</b> weeding.
        Total <b><?= h(angkaID($pedTk, 0)) ?> TK</b> &divide; <?= (int) $pedKasbun ?> mandor = <b><?= h(angkaID($pedPerMandor, 0)) ?> TK/mandor</b>.<br>
        1 TK = <b><?= h(angkaID(PEDOMAN_HA_PER_TK_HARI, 2)) ?> Ha/hari</b> &rarr; <?= h(angkaID($pedTk, 0)) ?> TK &times; <?= h(angkaID(PEDOMAN_HA_PER_TK_HARI, 2)) ?> = <b><?= h(angkaID($pedHaHari, 1)) ?> Ha/hari</b> &times; <?= (int) PEDOMAN_HARI_KERJA_BULAN ?> hari kerja = <b><?= h(angkaID($pedHaBulan, 1)) ?> Ha/bulan</b>.<br>
        Simulasi: lama kerja = total TK &divide; TK per hari (dibulatkan ke atas), hari terakhir memakai sisanya. Contoh 47 TK dengan 10 TK/hari = 10 + 10 + 10 + 10 + 7.<br>
        Sisa TK di hari terakhir bisa dipakai weeding di lokasi lain pada kasbun yang sama (maksimal <?= h(angkaID($pedPerMandor, 0)) ?> TK per kasbun per hari).
    </div>
</section>
<section class="ggf-card">
    <form method="get" id="formForecast" autocomplete="off">
        <input type="hidden" name="hitung" value="1">
        <input type="hidden" name="kal_bulan" id="hiddenKalBulan" value="">
        <input type="hidden" name="kal_tgl" id="hiddenKalTgl" value="">
        <div class="fc-filter-grid">
            <div class="fc-field"><label for="wilayah">1. Wilayah</label><input type="text" id="wilayah" name="wilayah" value="<?= h($filterWilayah) ?>" placeholder="Semua wilayah..." data-ac="wilayah"><div class="ac-list" id="ac-wilayah"></div></div>
            <?php if (!$isKasbunLogin && !empty($daftarKasbun)): ?>
            <div class="fc-field"><label for="kasbun">Kasbun</label><select id="kasbun" name="kasbun"><option value="">Semua Kasbun</option><?php foreach ($daftarKasbun as $kb): ?><option value="<?= h($kb['key']) ?>" <?= $filterKasbun === $kb['key'] ? 'selected' : '' ?>><?= h($kb['nama_tampil']) ?></option><?php endforeach; ?></select><div class="fc-hint">Filter lokasi sesuai Kasbun terpilih.</div></div>
            <?php endif; ?>
            <div class="fc-field"><label for="lokasi">2. Lokasi / Blok</label><input type="text" id="lokasi" name="lokasi" value="<?= h($filterLokasi) ?>" placeholder="Semua lokasi..." data-ac="lokasi"><div class="ac-list" id="ac-lokasi"></div></div>
            <div class="fc-field"><label for="jenis_aktivitas">3. Aktivitas</label><input type="text" id="jenis_aktivitas" name="jenis_aktivitas" value="<?= h($filterAktivitas) ?>" placeholder="Semua aktivitas..." data-ac="aktivitas"><div class="ac-list" id="ac-aktivitas"></div></div>
            <div class="fc-field"><label for="status_tanaman">4. Status Tanaman</label><input type="text" id="status_tanaman" name="status_tanaman" value="<?= h($filterStatus) ?>" placeholder="Semua status..." data-ac="status"><div class="ac-list" id="ac-status"></div></div>
            <div class="fc-field"><label for="tgl_acuan">5. Tanggal Acuan</label><input type="date" id="tgl_acuan" name="tgl_acuan" value="<?= h($tglAcuanInput) ?>" onchange="this.form.submit()"></div>
            <div class="fc-field"><label for="rentang">6. Rentang Hari Ke Depan</label><select id="rentang" name="rentang" onchange="this.form.submit()"><option value="14" <?= $rentangKeDepan === 14 ? 'selected' : '' ?>>14 Hari Ke Depan (2 Minggu)</option><option value="30" <?= $rentangKeDepan === 30 ? 'selected' : '' ?>>30 Hari Ke Depan (1 Bulan)</option><option value="60" <?= $rentangKeDepan === 60 ? 'selected' : '' ?>>60 Hari Ke Depan</option><option value="90" <?= $rentangKeDepan === 90 ? 'selected' : '' ?>>90 Hari Ke Depan</option></select></div>
            <div class="fc-field"><label for="siklus">7. Siklus Standar</label><select id="siklus" name="siklus" onchange="this.form.submit()"><option value="30" <?= $siklusHari === 30 ? 'selected' : '' ?>>Tiap 30 Hari</option><option value="45" <?= $siklusHari === 45 ? 'selected' : '' ?>>Tiap 45 Hari</option><option value="60" <?= $siklusHari === 60 ? 'selected' : '' ?>>Tiap 60 Hari</option></select></div>
        </div>
        <div class="fc-iptk-group" id="grupTargetLain" <?= $aktivitasPunyaIptk ? 'hidden' : '' ?>>
            <div class="fc-iptk-head"><div><strong>Acuan Aktivitas (Mode Target / Baseline Histori)</strong> <span class="fc-iptk-opsi">(kosongkan untuk memakai rata-rata histori)</span></div></div>
            <div class="fc-filter-grid"><div class="fc-field"><label for="target_tk_hari">Target TK / Hari Kerja</label><input type="text" inputmode="decimal" id="target_tk_hari" name="target_tk_hari" value="<?= h($targetTkHariIn) ?>" placeholder="otomatis dari histori" onchange="this.form.submit()"></div></div>
        </div>
        <div class="fc-actions">
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                <button type="submit" class="ggf-btn ggf-btn-primary">Tampilkan Pedoman</button>
                <a href="forecast.php?reset=1" class="ggf-btn ggf-btn-outline">Reset</a>
                <?php if (!$isKasbunLogin && $filterKasbun !== ''): ?><span class="fc-hint" style="margin:0;">Kasbun: <strong><?= h($namaKasbunDipilih ?: $filterKasbun) ?></strong> (<?= count($lokasiKasbunFilter) ?> lokasi)</span><?php endif; ?>
            </div>
            <?php if ($tampilkanHasil && $totalJadwalMendatang > 0): ?><a href="<?= h($urlExportExcel) ?>" class="ggf-btn ggf-btn-primary" style="background:#1b6b3a;">Unduh Excel (.xlsx)</a><?php endif; ?>
        </div>
    </form>
</section>

<?php if ($tampilkanHasil): ?>
    <section class="fc-metrics">
        <div class="fc-metric"><div class="fc-metric-label">Lokasi / Blok Unik</div><div class="fc-metric-val"><?= number_format($totalLokasiUnik, 0, ',', '.') ?> <small style="font-size:12.5px;font-weight:600;color:var(--ggf-muted);">lokasi</small></div><div class="fc-metric-sub"><?= number_format($totalJadwalMendatang, 0, ',', '.') ?> jadwal · <?= number_format($totalHariKerjaSemua, 0, ',', '.') ?> hari kerja</div></div>
        <div class="fc-metric <?= $jumlahTerlambat > 0 ? 'late' : '' ?>"><div class="fc-metric-label">Jadwal Terlambat</div><div class="fc-metric-val"><?= number_format($jumlahTerlambat, 0, ',', '.') ?> <small style="font-size:12.5px;font-weight:600;color:var(--ggf-muted);">jadwal</small></div><div class="fc-metric-sub"><?php if ($jumlahTerlambat > 0): ?>Dipisah di tabel tersendiri · <a href="#fcTerlambat" style="color:inherit;text-decoration:underline;">lihat</a><?php else: ?>Belum ada realisasi sejak jadwal seharusnya<?php endif; ?></div></div>
        <div class="fc-metric"><div class="fc-metric-label">Luas Hasil (<?= (int) $rentangKeDepan ?> hari)</div><div class="fc-metric-val"><?= angkaID($totalLuasMendatang) ?> Ha</div><div class="fc-metric-sub">Luas aktif <?= angkaID($totalLuasAktifMendatang) ?> Ha</div></div>
        <div class="fc-metric highlight"><div class="fc-metric-label">Est. Kebutuhan TK (<?= (int) $rentangKeDepan ?> hari)</div><div class="fc-metric-val"><?= number_format($totalKebutuhanTK, 0, ',', '.') ?> PRS</div><div class="fc-metric-sub"><?php if ($iptkAktif && $bandingWeeding['jadwal'] > 0): ?>Weeding <?= (int) $bandingWeeding['rata'] ?> / <?= h(angkaID($bandingWeeding['std_hari'], 1)) ?> TK/hari kerja (<?= (int) $hariKerjaRentang ?> HK)<?php elseif ($barisLain !== null): ?><?= (int) $barisLain['rata'] ?> / <?= h(angkaID((float) $barisLain['std_hari'], 1)) ?> TK/hari kerja (<?= h($sumberAcuanLain) ?>)<?php else: ?>Dari rata-rata <?= (int) JUMLAH_SIKLUS_PEDOMAN ?> siklus histori<?php endif; ?></div></div>
    </section>

    <?php if ($iptkAktif || $barisLain !== null): ?>
    <section class="ggf-card" id="fcStandar">
        <h3 style="margin:0 0 6px;font-size:15px;"><?= $iptkAktif ? 'Perbandingan dengan Pedoman IPTK (' . (int)$rentangKeDepan . ' hari ke depan · ' . (int)$hariKerjaRentang . ' hari kerja)' : 'Perbandingan dengan Acuan ' . h($sumberAcuanLain) . ' (' . (int)$rentangKeDepan . ' hari ke depan · ' . (int)$hariKerjaRentang . ' hari kerja)' ?></h3>
        <div class="table-wrap" style="max-height:none;"><table><thead><tr><th>Aktivitas</th><th>Jadwal</th><th>Luas Hasil</th><th>Kebutuhan TK</th><th>TK / Hari Kerja</th><th>Acuan / Hari</th><th>Selisih</th><th>Status</th></tr></thead><tbody>
        <?php if ($iptkAktif):
            $barisBandingTampil = $tabelBanding;
            if ($bandingTermasukTerlambat !== null) array_splice($barisBandingTampil, 1, 0, [$bandingTermasukTerlambat]);
            foreach ($barisBandingTampil as $bb): if ((int)$bb['jadwal'] === 0) continue;
            $kelasBadge = $bb['kelas'] === 'kurang' ? 'badge-telat' : ($bb['kelas'] === 'lebih' ? 'badge-waktu badge-dekat' : ($bb['kelas'] === 'sesuai' ? 'badge-waktu' : 'badge-netral'));
        ?><tr><td><strong><?= h($bb['nama']) ?></strong></td><td><?= number_format($bb['jadwal'], 0, ',', '.') ?></td><td style="white-space:nowrap;"><?= angkaID((float)$bb['luas']) ?> Ha</td><td><?= number_format($bb['tk'], 0, ',', '.') ?> TK</td><td><strong><?= number_format($bb['rata'], 0, ',', '.') ?> TK</strong><span class="tgl-sub-list"><?= number_format($bb['tk'], 0, ',', '.') ?> / <?= (int)$hariKerjaRentang ?> HK</span></td><td><?= $bb['std_hari'] > 0 ? h(angkaID((float)$bb['std_hari'], 1)) . ' TK' : '-' ?></td><td style="white-space:nowrap;"><?= $bb['std_hari'] > 0 ? h(formatSelisihHari((float)$bb['selisih'])) : '-' ?></td><td><span class="<?= $kelasBadge ?>"><?= h($bb['label']) ?></span></td></tr>
        <?php endforeach; elseif ($barisLain !== null):
            $kelasBadge = $barisLain['kelas'] === 'kurang' ? 'badge-telat' : ($barisLain['kelas'] === 'lebih' ? 'badge-waktu badge-dekat' : ($barisLain['kelas'] === 'sesuai' ? 'badge-waktu' : 'badge-netral'));
        ?><tr><td><strong><?= h($barisLain['nama']) ?></strong></td><td><?= number_format($barisLain['jadwal'], 0, ',', '.') ?></td><td style="white-space:nowrap;"><?= angkaID((float)$barisLain['luas']) ?> Ha</td><td><?= number_format($barisLain['tk'], 0, ',', '.') ?> TK</td><td><strong><?= number_format($barisLain['rata'], 0, ',', '.') ?> TK</strong><span class="tgl-sub-list"><?= number_format($barisLain['tk'], 0, ',', '.') ?> / <?= (int)$hariKerjaRentang ?> HK</span></td><td><?= $barisLain['std_hari'] > 0 ? h(angkaID((float)$barisLain['std_hari'], 1)) . ' TK' : '-' ?><span class="tgl-sub-list"><?= h($sumberAcuanLain) ?></span></td><td style="white-space:nowrap;"><?= $barisLain['std_hari'] > 0 ? h(formatSelisihHari((float)$barisLain['selisih'])) : '-' ?></td><td><span class="<?= $kelasBadge ?>"><?= h($barisLain['label']) ?></span></td></tr>
        <?php endif; ?></tbody></table></div>
    </section>
    <?php endif; ?>

    <?php
    $blokTabel = [
        ['id' => 'fcMendatang', 'judul' => 'Daftar Pedoman Jadwal ' . $rentangKeDepan . ' Hari ke Depan (' . $tglAcuanObj->format('d/m/Y') . ' – ' . $tglBatasAkhirObj->format('d/m/Y') . ')', 'rows' => $daftarForecast, 'kosong' => (!$isKasbunLogin && $filterKasbun !== '' && empty($lokasiKasbunFilter)) ? 'Kasbun terpilih belum memiliki lokasi terpetakan.' : 'Tidak ada jadwal ' . $rentangKeDepan . ' hari ke depan yang cocok dengan filter yang dipilih.', 'tampil' => true, 'sub' => ''],
        ['id' => 'fcTerlambat', 'judul' => 'Jadwal Terlambat (belum ada realisasi)', 'rows' => $daftarTerlambat, 'kosong' => '', 'tampil' => !empty($daftarTerlambat), 'sub' => 'Jadwal di bawah ini seharusnya sudah mulai sebelum ' . $tglAcuanObj->format('d/m/Y') . ' tetapi belum ada realisasi. Tidak ikut diunduh ke Excel.'],
    ];
    foreach ($blokTabel as $blokKe): if (!$blokKe['tampil']) continue; $lipat = ($blokKe['id'] === 'fcTerlambat'); ?>
    <section class="ggf-card" id="<?= h($blokKe['id']) ?>">
        <?php if ($lipat): ?><details class="fc-lipat"><summary><?= h($blokKe['judul']) ?> <span class="fc-sum-sub">&middot; <?= count($blokKe['rows']) ?> jadwal (klik untuk membuka)</span></summary><div style="height:10px;"></div><?php else: ?><h3 style="margin:0 0 12px;font-size:15px;"><?= h($blokKe['judul']) ?></h3><?php endif; ?>
        <?php if ($blokKe['sub'] !== ''): ?><div class="fc-hint" style="margin:0 0 12px;font-size:12px;"><?= h($blokKe['sub']) ?></div><?php endif; ?>
        <div class="table-wrap"><table><thead><tr><th>No.</th><th>Lokasi</th><th>Aktivitas</th><th>Histori Terakhir</th><th>Durasi</th><th>Perkiraan Berikutnya</th><th>Status Jadwal</th><th>Luas Hasil / Aktif</th><th>Est. TK</th></tr></thead><tbody>
        <?php if (empty($blokKe['rows'])): ?><tr><td colspan="9" style="text-align:center;color:var(--ggf-muted);padding:20px;"><?= h($blokKe['kosong']) ?></td></tr>
        <?php else: foreach ($blokKe['rows'] as $i => $row):
            $isDekat = $row['status_jadwal'] !== 'terlambat' && $row['selisih_hari'] <= 14;
            $jadwalBerikutnyaText = $row['durasi_hari'] > 1 ? $row['tgl_mulai'] . ' – ' . $row['tgl_selesai'] : $row['tgl_mulai'];
            $payloadDetail = json_encode(['wilayah' => $row['wilayah'] ?: '-', 'lokasi' => $row['lokasi'] ?: '-', 'kode' => $row['kode_aktivitas'] ?: '-', 'aktivitas' => $row['deskripsi'] ?: '-', 'histori' => $row['hist_periode'], 'tgl_dasar' => $row['tgl_dasar_hist'], 'durasi' => $row['hist_durasi'], 'siklus' => $row['siklus_hari'], 'putaran' => $row['putaran_ke'], 'akumulasi' => $row['akumulasi_hari'], 'berikutnya' => $jadwalBerikutnyaText, 'status' => labelMulaiDalam($row), 'items' => $row['rincian_tanggal']], JSON_UNESCAPED_UNICODE);
        ?><tr>
            <td><?= $i + 1 ?></td>
            <td><strong><?= h($row['lokasi'] ?: '-') ?></strong><span class="tgl-sub-list"><?= h($row['wilayah'] ?: '-') ?> &middot; <?= h($row['status_tanaman'] ?: '-') ?></span></td>
            <td><?= h($row['deskripsi'] ?: '-') ?></td>
            <td style="white-space:nowrap;"><?= h($row['hist_periode']) ?><span class="tgl-sub-list">Dari <?= (int)$row['jumlah_siklus_histori'] ?> siklus histori · <a href="javascript:void(0)" class="fc-detail-link" data-detail="<?= h($payloadDetail) ?>" onclick="bukaModalDetailForecast(this)">Detail</a></span></td>
            <td><span class="badge-durasi"><?= (int)$row['durasi_hari'] ?> hari</span></td>
            <td style="white-space:nowrap;"><strong><?= h($jadwalBerikutnyaText) ?></strong><span class="tgl-sub-list">Tiap <?= (int)$row['siklus_hari'] ?> hr dari tgl mulai</span></td>
            <td><?php if ($row['status_jadwal'] === 'terlambat'): ?><span class="badge-telat"><?= h(labelMulaiDalam($row)) ?></span><?php else: ?><span class="badge-waktu <?= $isDekat ? 'badge-dekat' : '' ?>"><?= h(labelMulaiDalam($row)) ?></span><?php endif; ?></td>
            <td style="white-space:nowrap;"><strong><?= $row['est_luas'] > 0 ? angkaID((float)$row['est_luas']) . ' Ha' : '-' ?></strong><span class="tgl-sub-list">Aktif <?= $row['est_luas_aktif'] > 0 ? angkaID((float)$row['est_luas_aktif']) . ' Ha' : '-' ?></span></td>
            <td><span class="badge-tk"><?= number_format((int)$row['est_tk_total'], 0, ',', '.') ?> PRS</span><?php if ($row['durasi_hari'] > 1 && $row['est_tk_harian'] > 0): ?><span class="tgl-sub-list">~<?= number_format((int)$row['est_tk_harian'], 0, ',', '.') ?> PRS/hr</span><?php endif; ?></td>
        </tr><?php endforeach; endif; ?></tbody></table></div>
        <?php if ($lipat): ?></details><?php endif; ?>
    </section>
    <?php endforeach; ?>

    <?php if (!empty($dataSimulasiAwal)): ?>
    <section class="ggf-card" id="fcSimulasi">
        <details class="fc-lipat" open>
        <summary>Simulasi Kebutuhan Aktivitas <span class="fc-sum-sub">&middot; sumber tunggal dari hasil proyeksi (sinkron dengan kalender di bawah)</span></summary>
        <div class="fc-filter-grid sim-controls" style="margin-top:12px;">
            <div class="fc-field"><label for="simTelat">Mode jadwal terlambat</label><select id="simTelat"><option value="pisah" selected>Tetap dipisah (identik dengan tabel utama)</option><option value="serentak">Tarik ke tanggal acuan (serentak)</option><option value="sebar">Sebar sesuai pedoman TK/hari</option></select></div>
            <div class="fc-field"><label for="simHariKerja">Hari kerja dalam simulasi</label><input type="number" id="simHariKerja" min="1" max="180" value="<?= (int)$hariKerjaRentang ?>"></div>
            <div class="fc-field sim-non-iptk" <?= $iptkAktif ? 'hidden' : '' ?>><label for="simAcuanLain">Acuan TK / Hari (<?= h($sumberAcuanLain) ?>)</label><input type="text" inputmode="decimal" id="simAcuanLain" value="<?= h(angkaID($acuanHariLain, 1)) ?>"></div>
            <div class="fc-field"><label for="simTkMode">Kebutuhan TK weeding</label><select id="simTkMode"><option value="histori" selected>Dari histori</option><option value="luas">Dari luas (<?= h(angkaID(PEDOMAN_HA_PER_TK_HARI, 2)) ?> Ha/TK/hari)</option></select></div>
            <div class="fc-field"><label for="simSusun">Atur jadwal per kasbun</label><select id="simSusun"><option value="1" selected>Ya, maks. <?= h(angkaID($pedPerMandor, 0)) ?> TK/hari per kasbun</option><option value="0">Tidak</option></select></div>
            <div class="fc-field"><label for="simLibur">Hari libur (dilompati)</label><input type="text" id="simLibur" value="<?= h(implode(', ', array_keys(array_filter(daftarHariLibur(), fn($t) => $t >= $tglAcuanInput, ARRAY_FILTER_USE_KEY)))) ?>"></div>
            <div class="fc-field" style="align-self:end;"><button type="button" class="ggf-btn ggf-btn-outline" id="simReset">Reset ke proyeksi awal</button></div>
        </div>
        <div class="fc-metrics" id="simRingkas" style="margin-top:16px;"></div>
        <div class="table-wrap" style="max-height:none;margin-bottom:14px;"><table><thead><tr><th>Aktivitas</th><th>Jadwal</th><th>Luas Hasil</th><th>Kebutuhan TK</th><th>TK / Hari Kerja</th><th>Acuan / Hari</th><th>Selisih</th><th>Status</th></tr></thead><tbody id="simStd"></tbody></table></div>
        <div class="sim-tambah">
            <strong>Tambah lokasi ke simulasi</strong>
            <div class="fc-filter-grid" style="margin-top:8px;">
                <div class="fc-field"><label for="tbLokasi">Lokasi / Blok</label><input type="text" id="tbLokasi" list="simDlLokasi" placeholder="mis. 013A" autocomplete="off"><datalist id="simDlLokasi"><?php foreach ($daftarLokasi as $lk): ?><option value="<?= h($lk) ?>"><?php endforeach; ?></datalist></div>
                <div class="fc-field"><label for="tbAkt">Aktivitas</label><select id="tbAkt"><?php foreach ($daftarAktivitas as $ak): ?><option value="<?= h($ak) ?>" <?= (strcasecmp($ak, $filterAktivitas) === 0 || ($filterAktivitas === '' && stripos($ak, 'weeding') !== false)) ? 'selected' : '' ?>><?= h($ak) ?></option><?php endforeach; ?></select></div>
                <div class="fc-field"><label for="tbMulai">Mulai</label><input type="date" id="tbMulai" value="<?= h($tglAcuanInput) ?>"></div>
                <div class="fc-field"><label for="tbDurasi">Durasi (hr)</label><input type="number" id="tbDurasi" min="1" step="1" value="1"></div>
                <div class="fc-field"><label for="tbLuas">Luas Hasil (Ha)</label><input type="number" id="tbLuas" min="0" step="0.01" value="0"></div>
                <div class="fc-field"><label for="tbTk">TK (PRS)</label><input type="number" id="tbTk" min="0" step="1" value="0"></div>
                <div class="fc-field" style="align-self:end;"><button type="button" class="ggf-btn ggf-btn-primary" id="tbTambah">Tambah ke simulasi</button></div>
            </div>
            <div class="fc-hint" id="tbInfo">Lokasi + aktivitas yang sudah punya histori: durasi, luas, dan TK terisi otomatis. Lokasi baru: isi sendiri.</div>
        </div>
        <div class="fc-field" style="max-width:360px;margin-bottom:8px;"><label for="simCari">Cari baris (lokasi / aktivitas)</label><input type="text" id="simCari" placeholder="mis. 013 atau weeding"></div>
        <div class="table-wrap"><table><thead><tr><th>Ikut</th><th>Lokasi</th><th>Aktivitas</th><th>Mulai</th><th>Durasi (hr)</th><th>Luas Hasil (Ha)</th><th>TK (PRS)</th></tr></thead><tbody id="simBaris"></tbody></table></div>
        </details>
    </section>

    <section class="kal-card" id="kalCard">
        <div class="kal-top">
            <div><h3>Kalender Kerja</h3><div class="kal-sub">Sinkron 2 arah dengan simulasi di atas. Klik tanggal untuk melihat rincian. Siklus aktif: <strong id="kalSiklusTeks"><?= (int) $siklusHari ?></strong> hari.</div></div>
            <div class="kal-nav">
                <button type="button" id="kalPrev" aria-label="Bulan sebelumnya">&lsaquo;</button>
                <span class="kal-bulan" id="kalBulanLabel">-</span>
                <button type="button" id="kalNext" aria-label="Bulan berikutnya">&rsaquo;</button>
                <button type="button" id="kalHariIni">Hari ini</button>
            </div>
        </div>
        <div class="kal-alur">
            <div class="kal-langkah"><i class="kal-warna realisasi"></i><span><strong>Hijau = sudah dikerjakan.</strong> Diambil dari data SAP pada bulan terpilih.</span></div>
            <div class="kal-langkah"><i class="kal-warna rencana"></i><span><strong>Kuning = simulasi / rencana.</strong> Mengikuti perubahan di simulasi di atas.</span></div>
            <div class="kal-langkah"><i class="kal-warna terlambat"></i><span><strong>Terlambat</strong> = seharusnya sudah mulai tetapi belum ada data.</span></div>
            <div class="kal-langkah"><i class="kal-warna libur"></i><span><strong>Merah = Minggu / libur nasional.</strong> Tidak ada rencana di hari itu, jadwal otomatis lompat ke hari kerja.</span></div>
            <div class="kal-contoh" id="kalContoh"></div>
        </div>
        <div class="kal-filter">
            <div><label for="kalWilayah">Wilayah</label><select id="kalWilayah"><option value="">Semua Wilayah</option><?php foreach ($daftarWilayah as $wil): ?><option value="<?= h($wil) ?>" <?= $filterWilayah === $wil ? 'selected' : '' ?>><?= h($wil) ?></option><?php endforeach; ?></select></div>
            <div><label for="kalKasbun">Kasbun</label><select id="kalKasbun"><option value="">Semua Kasbun</option><?php foreach ($daftarKasbun as $kb): ?><option value="<?= h($kb['key']) ?>" <?= $filterKasbun === $kb['key'] ? 'selected' : '' ?>><?= h($kb['nama_tampil']) ?></option><?php endforeach; ?></select></div>
            <div><label for="kalAktivitas">Jenis Aktivitas</label><select id="kalAktivitas"><option value="">Semua Aktivitas</option><?php foreach ($daftarAktivitas as $ak): ?><option value="<?= h($ak) ?>" <?= $filterAktivitas === $ak ? 'selected' : '' ?>><?= h($ak) ?></option><?php endforeach; ?></select></div>
            <div><label for="kalSiklus">Siklus Standar</label><select id="kalSiklus"><option value="30" <?= $siklusHari === 30 ? 'selected' : '' ?>>30 hari</option><option value="45" <?= $siklusHari === 45 ? 'selected' : '' ?>>45 hari</option><option value="60" <?= $siklusHari === 60 ? 'selected' : '' ?>>60 hari</option></select></div>
        </div>
        <div class="kal-ringkas" id="kalRingkas"></div>
        <div class="kal-body">
            <div><div class="kal-head"><span>Min</span><span>Sen</span><span>Sel</span><span>Rab</span><span>Kam</span><span>Jum</span><span>Sab</span></div><div class="kal-grid" id="kalGrid"></div></div>
            <aside class="kal-agenda" id="kalAgenda"></aside>
        </div>
        <details class="kal-telat" id="kalTelat" hidden><summary id="kalTelatJudul">Terlambat</summary><div class="kal-telat-wrap" id="kalTelatIsi"></div></details>
    </section>

    <script>
    (function () {
        const AWAL = <?= json_encode($dataSimulasiAwal, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
        const KASBUN_LOKASI = <?= json_encode($kasbunLokasiMap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
        const TOL = <?= (int) TOLERANSI_STANDAR_PERSEN ?>;
        const PED = {mandor: <?= json_encode(PEDOMAN_KASBUN_PER_WILAYAH > 0 ? (int) floor(PEDOMAN_TK_WEEDING_WILAYAH / PEDOMAN_KASBUN_PER_WILAYAH + 1e-9) : 0) ?>, tk: <?= json_encode((float) PEDOMAN_TK_WEEDING_WILAYAH) ?>, ha: <?= json_encode((float) PEDOMAN_HA_PER_TK_HARI) ?>};
        const IPTK_AKTIF = <?= $iptkAktif ? 'true' : 'false' ?>;
        const START = <?= json_encode($tglAcuanInput) ?>;
        const HORIZON = <?= (int) $rentangKeDepan ?>;
        const LABEL_LAIN = <?= json_encode($filterAktivitas !== '' ? $filterAktivitas : 'Aktivitas terpilih') ?>;
        const KAL_BULAN_AWAL = <?= json_encode($kalBulanAwal) ?>;
        const KAL_TGL_AWAL = <?= json_encode($kalTglAwal) ?>;
        const SAVED = <?= json_encode($stateSim ?: new stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
        const SIG = <?= json_encode(md5($filterWilayah . '|' . $filterKasbun . '|' . $filterLokasi . '|' . $filterAktivitas . '|' . $filterStatus)) ?>;
        const HARI_NYATA = (() => { const n = new Date(); return n.getFullYear() + '-' + String(n.getMonth() + 1).padStart(2, '0') + '-' + String(n.getDate()).padStart(2, '0'); })();
        const $ = id => document.getElementById(id);

        const elTelat = $('simTelat'), elHK = $('simHariKerja'), elIptk = $('simIptk'), elLuas = $('simLuas'), elKoret = $('simKoret'), elAcuanLain = $('simAcuanLain'), elLibur = $('simLibur'), elSusun = $('simSusun'), elTkMode = $('simTkMode'), elCari = $('simCari'), elBaris = $('simBaris');
        let rows = [], manual = [], manualId = 0, LIBUR = new Set();
        let realisasiKal = {}, liburKal = {}, hariIniKal = HARI_NYATA, telatKal = [];
        let ymKal = (/^\d{4}-\d{2}$/.test(KAL_BULAN_AWAL)) ? KAL_BULAN_AWAL : HARI_NYATA.slice(0, 7);
        let dipilihKal = (/^\d{4}-\d{2}-\d{2}$/.test(KAL_TGL_AWAL)) ? KAL_TGL_AWAL : HARI_NYATA;
        let tkLokKal = Object.assign({}, SAVED.tkl || {});
        let EDITS = Object.assign({}, SAVED.ov || {});
        const manualMap = Object.assign({}, SAVED.manual || {});
        manual = Array.isArray(manualMap[SIG]) ? manualMap[SIG] : [];
        manualId = manual.reduce((a, m) => Math.max(a, m.mid || 0), 0);
        if (typeof SAVED.telat === 'string' && Array.from(elTelat.options).some(o => o.value === SAVED.telat)) elTelat.value = SAVED.telat;
        if (typeof SAVED.libur === 'string' && SAVED.libur !== '') elLibur.value = SAVED.libur;
        if (SAVED.susun === '0' && elSusun) elSusun.value = '0';
        if (SAVED.tkmode === 'luas' && elTkMode) elTkMode.value = 'luas';
        let simpanTimer = null;
        function simpan() {
            clearTimeout(simpanTimer);
            simpanTimer = setTimeout(() => {
                manualMap[SIG] = manual;
                fetch('forecast.php?ajax_state=1', { method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({ov: EDITS, tkl: tkLokKal, manual: manualMap, telat: elTelat.value, libur: elLibur.value, susun: elSusun ? elSusun.value : '1', tkmode: elTkMode ? elTkMode.value : 'histori'}) }).catch(() => {});
            }, 600);
        }

        const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
        const num = (v, d) => (Number(v) || 0).toLocaleString('id-ID', {minimumFractionDigits: 0, maximumFractionDigits: d == null ? 2 : d});
        const baca = el => { if (!el) return 0; const v = parseFloat(String(el.value).replace(/\./g, '').replace(',', '.')); return isFinite(v) ? v : 0; };
        const toDate = s => { const [y, m, d] = s.split('-').map(Number); return new Date(Date.UTC(y, m - 1, d)); };
        const toStr = d => d.toISOString().slice(0, 10);
        const addDays = (s, n) => { const d = toDate(s); d.setUTCDate(d.getUTCDate() + n); return toStr(d); };
        const isLibur = s => toDate(s).getUTCDay() === 0 || LIBUR.has(s) || Boolean(liburKal[s]);
        const geserHariKerja = s => { let d = s, g = 0; while (isLibur(d) && g++ < 365) d = addDays(d, 1); return d; };
        const hariKerjaList = (mulai, n) => { const out = []; let d = geserHariKerja(mulai), g = 0; while (out.length < n && g++ < 800) { if (!isLibur(d)) out.push(d); d = addDays(d, 1); } return out; };
        const selisihKerja = (a, b) => { a = geserHariKerja(a); b = geserHariKerja(b); if (a === b) return 0; const st = a < b ? 1 : -1; let n = 0, d = a, g = 0; while (d !== b && g++ < 800) { d = addDays(d, st); if (!isLibur(d)) n += st; } return n; };
        const geserKerja = (s, n) => { let d = geserHariKerja(s), st = n < 0 ? -1 : 1, sisa = Math.abs(n), g = 0; while (sisa > 0 && g++ < 800) { d = addDays(d, st); if (!isLibur(d)) sisa--; } return d; };
        const kenaStandar = r => r.std && (r.jenis === 'weeding' || r.jenis === 'koret');
        const rowUid = r => (r.manual ? 'm_' + r.mid : [r.bucket, r.wilayah, r.lokasi, r.aktivitas, r.mulai0 || r.mulai].join('|'));

        function sinkronHiddenKal() {
            const hb = $('hiddenKalBulan'), ht = $('hiddenKalTgl');
            if (hb) hb.value = '';
            if (ht) ht.value = '';
        }

        function nilaiStandar() {
            const total = Math.round(baca(elIptk) * baca(elLuas) * 100) / 100;
            const koret = Math.max(0, baca(elKoret));
            return {weeding: Math.max(0, Math.round((total - koret) * 100) / 100), koret, total};
        }

        function kebutuhanDariLuas(r, uid) {
            if (!elTkMode || elTkMode.value !== 'luas' || !/weeding/i.test(r.aktivitas || '')) return;
            const luas = Number(r.luas) || 0; if (!(luas > 0) || !(PED.ha > 0)) return;
            const o = uid ? EDITS[uid] : null;
            if (!(o && o.tkm)) r.tk = Math.max(1, Math.round(luas / PED.ha));
            if (!(o && o.durasi !== undefined)) r.durasi = Math.max(1, Math.ceil(r.tk / Math.max(1, (r.tkAsli || r.tk) / Math.max(1, r.dur0 || 1))));
        }
        function terapkanTkHari(r, uid) {
            const v = Number(tkLokKal[uid]);
            if (!(v > 0) || !(r.tk > 0)) return;
            const dasar = Math.max(1, Math.round(r.durasi)), baru = Math.max(1, Math.ceil(r.tk / v - 1e-9));
            r.durasi = baru;
            const o = EDITS[uid];
            if (baru < dasar && !(o && o.mulai) && !r.manual) {
                const batas = geserHariKerja(START), tgt = geserKerja(r.mulai, -(dasar - baru));
                r.mulai = tgt < batas ? batas : tgt;
            }
            r.gs = baru - dasar;
        }

        function build() {
            LIBUR = new Set((elLibur.value || '').split(/[\s,;]+/).filter(v => /^\d{4}-\d{2}-\d{2}$/.test(v)));
            const modeTelat = elTelat.value;
            rows = AWAL.map(it => {
                const isTelat = it.bucket === 'terlambat';
                let on = it.on;
                let mulai = geserHariKerja(it.mulai);
                if (isTelat) {
                    if (modeTelat === 'pisah') on = false;
                    if (modeTelat === 'serentak') { on = true; mulai = geserHariKerja(START); }
                    if (modeTelat === 'sebar') on = true;
                }
                const r = Object.assign({}, it, {on, mulai0: it.mulai, mulai, tk0: it.tk, luas0: it.luas, gs: 0, dur0: it.durasi, tkAsli: it.tk, luasAsli: it.luas});
                const uid = rowUid(r);
                const o = EDITS[uid];
                if (o) {
                    ['on', 'durasi', 'luas', 'tk', 'tk0', 'luas0'].forEach(f => { if (o[f] !== undefined) r[f] = o[f]; });
                    if (o.mulai) { r.mulai = geserHariKerja(o.mulai); r.gs = selisihKerja(r.mulai0, r.mulai); }
                }
                kebutuhanDariLuas(r, uid);
                terapkanTkHari(r, uid);
                return r;
            });
            manual.forEach(m => {
                const r = Object.assign({}, m, {mulai0: m.mulai0 || m.mulai, gs: selisihKerja(m.mulai0 || m.mulai, m.mulai)});
                const uid = rowUid(r);
                kebutuhanDariLuas(r, null);
                terapkanTkHari(r, uid);
                rows.push(r);
            });
            if (IPTK_AKTIF && modeTelat === 'sebar') {
                const cap = nilaiStandar(), load = {weeding: {}, koret: {}};
                rows.filter(r => r.on && r.bucket !== 'terlambat' && kenaStandar(r)).forEach(r => {
                    const hari = hariKerjaList(r.mulai, Math.max(1, Math.round(r.durasi)));
                    const per = r.tk / hari.length;
                    hari.forEach(d => { load[r.jenis][d] = (load[r.jenis][d] || 0) + per; });
                });
                rows.filter(r => r.on && r.bucket === 'terlambat' && kenaStandar(r)).sort((a, b) => (b.telat || 0) - (a.telat || 0)).forEach(r => {
                    const batas = cap[r.jenis], dur = Math.max(1, Math.round(r.durasi)), per = r.tk / dur;
                    let d = geserHariKerja(START), ketemu = null;
                    for (let g = 0; g < HORIZON + 120; g++, d = addDays(d, 1)) {
                        if (isLibur(d)) continue;
                        if (hariKerjaList(d, dur).every(x => { const l = load[r.jenis][x] || 0; return l === 0 || l + per <= batas + 1e-9; })) { ketemu = d; break; }
                    }
                    r.mulai = ketemu || geserHariKerja(START);
                    hariKerjaList(r.mulai, dur).forEach(x => { load[r.jenis][x] = (load[r.jenis][x] || 0) + per; });
                });
            }
            rows.sort((a, b) => a.mulai < b.mulai ? -1 : a.mulai > b.mulai ? 1 : a.lokasi.localeCompare(b.lokasi, 'id', {numeric: true}));
        }

        function banding(nama, tk, luas, jadwal, stdHari, hk) {
            const rata = hk > 0 ? Math.ceil(tk / hk) : 0;
            const persen = (stdHari > 0 && jadwal > 0) ? rata / stdHari * 100 : null;
            let kelas = 'baru', label = 'Belum ada acuan';
            if (persen !== null) { if (persen < 100 - TOL) { kelas = 'kurang'; label = 'Di bawah acuan'; } else if (persen > 100 + TOL) { kelas = 'lebih'; label = 'Di atas acuan'; } else { kelas = 'sesuai'; label = 'Sesuai acuan'; } }
            return {nama, tk, luas, jadwal, stdHari, rata, selisih: rata - stdHari, persen, kelas, label};
        }

        function hitung() {
            const cap = nilaiStandar(), hk = Math.max(1, parseInt(elHK.value, 10) || 1), akhir = addDays(START, HORIZON);
            let jadwal = 0, luas = 0, tk = 0;
            const ag = {weeding: {tk: 0, luas: 0, n: 0}, koret: {tk: 0, luas: 0, n: 0}};
            const kata = (elCari.value || '').trim().toLowerCase();
            rows.forEach((r, i) => {
                const tr = elBaris.querySelector(`tr[data-i="${i}"]`), luar = r.mulai > akhir;
                if (tr) { tr.style.opacity = r.on ? (luar ? '0.6' : '') : '0.45'; tr.style.display = !kata || (r.lokasi + ' ' + r.aktivitas).toLowerCase().includes(kata) ? '' : 'none'; }
                if (!r.on || luar) return;
                jadwal++; luas += r.luas; tk += r.tk;
                if (kenaStandar(r)) { ag[r.jenis].tk += r.tk; ag[r.jenis].luas += r.luas; ag[r.jenis].n++; }
            });
            const w = banding('Weeding manual', ag.weeding.tk, ag.weeding.luas, ag.weeding.n, cap.weeding, hk);
            const k = banding('Koret', ag.koret.tk, ag.koret.luas, ag.koret.n, cap.koret, hk);
            const t = banding('Weeding + Koret', ag.weeding.tk + ag.koret.tk, ag.weeding.luas + ag.koret.luas, ag.weeding.n + ag.koret.n, cap.total, hk);
            const acuanLain = Math.max(0, elAcuanLain ? baca(elAcuanLain) : 0);
            const lain = (!IPTK_AKTIF && w.jadwal === 0 && k.jadwal === 0 && jadwal > 0) ? banding(LABEL_LAIN, tk, luas, jadwal, acuanLain, hk) : null;
            const kartuKeempat = lain ? `<div class="fc-metric ${lain.kelas === 'kurang' ? 'late' : ''}"><div class="fc-metric-label">TK per Hari Kerja</div><div class="fc-metric-val">${num(lain.rata, 0)} TK</div><div class="fc-metric-sub">${num(lain.tk, 0)} / ${num(hk, 0)} HK · acuan ${num(acuanLain, 1)}</div></div>` : `<div class="fc-metric ${w.kelas === 'kurang' ? 'late' : ''}"><div class="fc-metric-label">Weeding per Hari Kerja</div><div class="fc-metric-val">${num(w.rata, 0)} TK</div><div class="fc-metric-sub">${num(w.tk, 0)} / ${num(hk, 0)} HK · pedoman ${num(cap.weeding, 1)}</div></div>`;
            $('simRingkas').innerHTML = `<div class="fc-metric"><div class="fc-metric-label">Jadwal Diikutkan</div><div class="fc-metric-val">${num(jadwal, 0)}</div><div class="fc-metric-sub">dari ${num(rows.length, 0)} baris proyeksi</div></div><div class="fc-metric"><div class="fc-metric-label">Total Luas Hasil</div><div class="fc-metric-val">${num(luas)} Ha</div><div class="fc-metric-sub">selama simulasi</div></div><div class="fc-metric highlight"><div class="fc-metric-label">Total TK</div><div class="fc-metric-val">${num(tk, 0)} PRS</div><div class="fc-metric-sub">semua aktivitas</div></div>${kartuKeempat}`;
            const baris = x => {
                const badge = x.persen === null ? `<span class="badge-netral">${esc(x.label)}</span>` : `<span class="${x.kelas === 'kurang' ? 'badge-telat' : x.kelas === 'lebih' ? 'badge-waktu badge-dekat' : 'badge-waktu'}">${esc(x.label)}</span>`;
                const sel = x.stdHari > 0 ? `${(x.selisih > 0 ? '+' : '') + num(x.selisih, 1)} TK/hr` : '-';
                return `<tr><td><strong>${esc(x.nama)}</strong></td><td>${num(x.jadwal, 0)}</td><td>${num(x.luas)} Ha</td><td>${num(x.tk, 0)} TK</td><td><strong>${num(x.rata, 0)} TK</strong><span class="tgl-sub-list">${num(x.tk, 0)} / ${num(hk, 0)} HK</span></td><td>${x.stdHari > 0 ? num(x.stdHari, 1) + ' TK' : '-'}</td><td>${sel}</td><td>${badge}</td></tr>`;
            };
            $('simStd').innerHTML = lain ? baris(lain) : (baris(w) + baris(k) + baris(t));
            renderKalender();
        }

        function render() {
            elBaris.innerHTML = rows.map((r, i) => `
                <tr data-i="${i}">
                    <td><input type="checkbox" data-f="on" ${r.on ? 'checked' : ''}>${r.manual ? '<button type="button" class="sim-hapus" data-f="hapus" title="Hapus baris ini">&times;</button>' : ''}</td>
                    <td><strong>${esc(r.lokasi)}</strong>${r.manual ? '<span class="sim-tag">manual</span>' : ''}<span class="tgl-sub-list">${esc(r.wilayah)}${r.bucket === 'terlambat' ? ' · terlambat' : ''}</span></td>
                    <td>${esc(r.aktivitas)}<span class="tgl-sub-list">Status ${esc(r.status || '-')}</span></td>
                    <td><input type="date" data-f="mulai" value="${esc(r.mulai)}"></td>
                    <td><input type="number" data-f="durasi" min="1" step="1" value="${esc(r.durasi)}"></td>
                    <td><input type="number" data-f="luas" min="0" step="0.01" value="${esc(r.luas)}"></td>
                    <td><input type="number" data-f="tk" min="0" step="1" value="${esc(r.tk)}"></td>
                </tr>`).join('');
            hitung();
        }

        const kalGrid = $('kalGrid'), kalBulanLabel = $('kalBulanLabel'), kalRingkas = $('kalRingkas'), kalAgenda = $('kalAgenda'), kalTelat = $('kalTelat'), kalSiklusTeks = $('kalSiklusTeks');
        const selW = $('kalWilayah'), selK = $('kalKasbun'), selA = $('kalAktivitas'), selS = $('kalSiklus');
        const BLN = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        const pad = n => String(n).padStart(2, '0');
        const toD = ymd => { const p = ymd.split('-'); return new Date(+p[0], +p[1] - 1, +p[2]); };
        const pendek = ymd => { const d = toD(ymd); return d.getDate() + ' ' + BLN[d.getMonth()]; };
        const panjang = ymd => toD(ymd).toLocaleDateString('id-ID', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
        const normLok = s => String(s || '').trim().toUpperCase().replace(/\s+/g, ' ');

        function cocokKasbun(lokasi) {
            const kbKey = selK ? selK.value : '';
            if (!kbKey) return true;
            const daftar = KASBUN_LOKASI[kbKey];
            if (!Array.isArray(daftar) || !daftar.length) return false;
            return daftar.includes(normLok(lokasi));
        }

        function kasbunLok(lok) {
            const n = String(lok || '').replace(/\s+/g, ' ').trim().toUpperCase();
            for (const k in KASBUN_LOKASI) { if ((KASBUN_LOKASI[k] || []).some(x => String(x || '').replace(/\s+/g, ' ').trim().toUpperCase() === n)) return k; }
            return '';
        }
        function susunJadwal() {
            rows.forEach(r => { r.jdw = null; r.tunda = 0; });
            if (!elSusun || elSusun.value !== '1' || !(PED.mandor > 0)) return;
            const grup = {};
            rows.forEach(r => { if (r.on && /weeding/i.test(r.aktivitas || '') && Math.round(r.tk || 0) > 0) { const k = kasbunLok(r.lokasi); if (k) (grup[k] = grup[k] || []).push(r); } });
            Object.keys(grup).forEach(k => {
                const beban = {};
                grup[k].sort((a, b) => (a.mulai < b.mulai ? -1 : a.mulai > b.mulai ? 1 : String(a.lokasi).localeCompare(String(b.lokasi)))).forEach(r => {
                    const uid = rowUid(r), eksplisit = Number(tkLokKal[uid]) > 0, total = Math.round(r.tk);
                    const v = eksplisit ? Number(tkLokKal[uid]) : Math.max(1, Math.ceil(total / Math.max(1, Math.round(r.durasi || 1))));
                    const dikunci = r.manual || (EDITS[uid] && EDITS[uid].mulai);
                    let sisa = total, d = geserHariKerja(dikunci ? r.mulai : (r.mulai < START ? r.mulai : START)), g = 0; const jdw = [];
                    while (sisa > 0 && g++ < 500) {
                        if (!isLibur(d)) {
                            const bebas = (eksplisit && !(beban[d] > 0)) ? Infinity : Math.max(0, PED.mandor - (beban[d] || 0));
                            const ambil = Math.min(v, sisa, bebas);
                            if (ambil > 0) { jdw.push({d, tk: ambil}); beban[d] = (beban[d] || 0) + ambil; sisa -= ambil; }
                        }
                        d = addDays(d, 1);
                    }
                    if (sisa > 0 || !jdw.length) return;
                    r.jdw = jdw;
                    r.tunda = selisihKerja(geserHariKerja(r.mulai), jdw[0].d);
                });
            });
        }

        function statusHari(items) {
            const w = items.filter(e => e.j === 'rencana' && /weeding/i.test(e.a || ''));
            if (!w.length || !(PED.tk > 0)) return null;
            const tk = w.reduce((t, e) => t + (e.tk || 0), 0);
            const wil = new Set(w.map(e => e.w || '-')).size || 1;
            const cap = (selK && selK.value) ? PED.mandor : (selW.value ? PED.tk : PED.tk * wil);
            const sel = tk - cap;
            return {tk, cap, sel, kls: Math.abs(sel) <= 1 ? 'sesuai' : (sel > 0 ? 'lebih' : 'kurang')};
        }
        function susunHariKalender() {
            susunJadwal();
            const hariMap = {};
            Object.entries(realisasiKal || {}).forEach(([tgl, list]) => {
                if (!tgl.startsWith(ymKal + '-')) return;
                (list || []).forEach(e => {
                    if (selW.value && String(e.w || '').toLowerCase() !== selW.value.toLowerCase()) return;
                    if (selA.value && String(e.a || '').toLowerCase() !== selA.value.toLowerCase()) return;
                    if (!cocokKasbun(e.l)) return;
                    (hariMap[tgl] = hariMap[tgl] || []).push(Object.assign({}, e, {j: 'realisasi'}));
                });
            });
            let nRencana = 0, nMundur = 0, nMaju = 0;
            rows.forEach((r, idx) => {
                if (!r.on) return;
                if (selW.value && String(r.wilayah || '').toLowerCase() !== selW.value.toLowerCase()) return;
                if (selA.value && String(r.aktivitas || '').toLowerCase() !== selA.value.toLowerCase()) return;
                if (!cocokKasbun(r.lokasi)) return;
                const dur = r.jdw ? r.jdw.length : Math.max(1, Math.round(r.durasi || 1));
                const listHari = r.jdw ? r.jdw.map(x => x.d) : hariKerjaList(r.mulai, dur);
                const uid = rowUid(r);
                const totalTk = Math.round(r.tk || 0), vTk = Number(tkLokKal[uid]);
                const tkHariKe = k => vTk > 0 ? Math.max(0, Math.min(vTk, totalTk - vTk * (k - 1))) : (Math.floor(totalTk / dur) + (k <= totalTk - Math.floor(totalTk / dur) * dur ? 1 : 0));
                const tkHarian = vTk > 0 ? vTk : Math.ceil(totalTk / dur);
                let adaDiBulan = false;
                listHari.forEach((tgl, kIdx) => {
                    if (!tgl.startsWith(ymKal + '-')) return;
                    adaDiBulan = true;
                    (hariMap[tgl] = hariMap[tgl] || []).push({
                        j: 'rencana', rowIndex: idx, uid, l: r.lokasi, w: r.wilayah, a: r.aktivitas,
                        kb: r.wilayah || '-', kb_nama: r.wilayah || 'Belum terpetakan',
                        mu: r.mulai, luas: Number(r.luas) || 0, tkA: r.tkAsli, dA: r.dur0, k: kIdx + 1, d: dur, tk: r.jdw ? r.jdw[kIdx].tk : tkHariKe(kIdx + 1), mulaiJ: listHari[0], tkt: r.tk || 0, tkp: r.tk || 0, durp: dur, tkh: tkHarian, gs: (r.gs || 0) + (r.tunda || 0)
                    });
                });
                if (adaDiBulan) { nRencana++; const gsT = (r.gs || 0) + (r.tunda || 0); if (gsT > 0) nMundur++; if (gsT < 0) nMaju++; }
            });
            return {hariMap, nRencana, nMundur, nMaju};
        }

        function renderKalender() {
            if (!kalGrid) return;
            sinkronHiddenKal();
            if (kalSiklusTeks) kalSiklusTeks.textContent = selS.value;
            const {hariMap, nRencana, nMundur, nMaju} = susunHariKalender();
            const nReal = Object.values(hariMap).flat().filter(e => e.j === 'realisasi').length;
            kalRingkas.textContent = `${nReal} entri sudah dikerjakan · ${nRencana} blok simulasi/rencana di bulan ini` + (nMundur ? ` · ${nMundur} mundur` : '') + (nMaju ? ` · ${nMaju} maju` : '');
            const [Y, M] = ymKal.split('-').map(Number);
            kalBulanLabel.textContent = new Date(Y, M - 1, 1).toLocaleDateString('id-ID', { month: 'long', year: 'numeric' });
            const first = new Date(Y, M - 1, 1).getDay(), dim = new Date(Y, M, 0).getDate();
            let html = '';
            for (let i = 0; i < first; i++) html += '<div class="kal-cell kosong"></div>';
            for (let d = 1; d <= dim; d++) {
                const key = ymKal + '-' + pad(d), items = hariMap[key] || [], dow = (first + d - 1) % 7;
                const namaLibur = liburKal[key] || (LIBUR.has(key) ? 'Libur' : (dow === 0 ? 'Minggu' : ''));
                let baris = '';
                const stH = statusHari(items);
                ['realisasi', 'rencana'].forEach(j => {
                    const g = items.filter(e => e.j === j);
                    if (!g.length) return;
                    const pv = g.slice(0, 2).map(e => esc(e.l) + (e.d > 1 ? ` (${e.k}/${e.d})` : '') + (e.gs ? ` ${(e.gs > 0 ? '+' : '') + e.gs}` : '')).join(', ') + (g.length > 2 ? ' +' + (g.length - 2) : '');
                    const tkSum = g.reduce((t, e) => t + (e.tk || 0), 0);
                    baris += '<button type="button" class="kal-line ' + j + (j === 'rencana' && stH && stH.kls !== 'sesuai' ? ' ' + stH.kls : '') + '"><b>' + (j === 'realisasi' ? 'Sudah' : 'Rencana') + ' (' + g.length + ')' + (tkSum ? ' · ' + tkSum + ' TK' : '') + '</b><span>' + pv + '</span></button>';
                });
                html += '<div class="kal-cell' + (key === hariIniKal ? ' hari-ini' : '') + (namaLibur ? ' libur' : '') + (key === dipilihKal ? ' dipilih' : '') + '" data-tgl="' + key + '"><div class="kal-num"><span>' + d + '</span>' + (namaLibur ? '<span class="kal-libur-nama">' + esc(namaLibur) + '</span>' : '') + '</div>' + baris + '</div>';
            }
            kalGrid.innerHTML = html;

            if (!dipilihKal || !dipilihKal.startsWith(ymKal + '-')) dipilihKal = HARI_NYATA.startsWith(ymKal + '-') ? HARI_NYATA : ymKal + '-01';
            sinkronHiddenKal();
            const itemsD = hariMap[dipilihKal] || [];
            let h = '<h4>' + esc(panjang(dipilihKal)) + '</h4>';
            const stD = statusHari(itemsD), tkRencanaD = itemsD.filter(e => e.j === 'rencana').reduce((t, e) => t + (e.tk || 0), 0);
            if (tkRencanaD) h += '<div class="kal-stat">TK rencana hari ini: <b>' + num(tkRencanaD, 0) + ' TK</b>' + (stD ? ' &middot; weeding ' + num(stD.tk, 0) + ' dari pedoman ' + num(stD.cap, 0) + ' TK: <b class="' + stD.kls + '">' + (stD.kls === 'sesuai' ? 'sesuai' : (stD.sel > 0 ? 'lebih ' + num(stD.sel, 0) + ' TK' : 'kurang ' + num(-stD.sel, 0) + ' TK')) + '</b>' : '') + '</div>';
            const blok = (j, judul) => {
                const g = itemsD.filter(e => e.j === j);
                if (!g.length) return '';
                let out = '<h5><i class="' + j + '"></i>' + judul + ' · ' + g.length + ' blok</h5>';
                g.forEach(e => {
                    const badge = e.j === 'rencana' && e.gs ? `<span class="kal-badge ${e.gs > 0 ? 'mundur' : 'maju'}">${e.gs > 0 ? '+' : ''}${e.gs} hari</span>` : '';
                    out += '<div class="kal-item"><div class="kal-judul"><strong>' + esc(e.l) + '</strong> &middot; ' + esc(e.a) + ' ' + badge + '</div>';
                    out += '<div class="kal-sub">' + (e.d > 1 ? 'Hari ke-' + e.k + ' dari ' + e.d : '1 hari') + (e.tk ? ' &middot; <b>' + e.tk + ' TK</b>' + (e.d > 1 ? ' (total ' + e.tkt + ')' : '') : '') + (j === 'rencana' && e.mu ? ' &middot; mulai ' + esc(pendek(e.mulaiJ || e.mu)) : '') + '</div>' + (j === 'rencana' && e.luas > 0 && /weeding/i.test(e.a || '') && PED.ha > 0 ? '<div class="kal-sub">Luas <b>' + num(e.luas, 1) + ' Ha</b> &rarr; pedoman <b>' + num(Math.round(e.luas / PED.ha), 0) + ' TK</b> (' + num(PED.ha, 2) + ' Ha/TK/hari)</div>' : '') + (j === 'rencana' && e.tkA && e.dA ? '<div class="kal-sub">Terakhir: <b>' + num(e.tkA, 0) + ' TK</b> dalam ' + e.dA + ' hari (' + num(e.tkA / e.dA, 1) + ' TK/hari)</div>' : '');
                    if (j === 'rencana') {
                        out += '<div class="kal-tkinput"><label>TK berangkat/hari</label><input type="text" inputmode="decimal" data-k="tkhari" data-u="' + esc(e.uid) + '" value="' + (tkLokKal[e.uid] || '') + '" placeholder="' + num(e.tkh, 1) + '"><button type="button" data-tk-simpan data-u="' + esc(e.uid) + '">OK</button>' + (tkLokKal[e.uid] ? '<button type="button" data-tk-hapus data-u="' + esc(e.uid) + '">Reset</button>' : '') + '</div>';
                    }
                    out += '</div>';
                });
                return out;
            };
            kalAgenda.innerHTML = h + (blok('realisasi', 'Sudah dikerjakan') + blok('rencana', 'Rencana / Simulasi') || '<div class="kal-kosong">Tidak ada pekerjaan tercatat atau direncanakan pada tanggal ini.</div>');

            const telatTampil = (telatKal || []).filter(e => cocokKasbun(e.l));
            if (telatTampil.length) {
                kalTelat.hidden = false;
                $('kalTelatJudul').textContent = 'Terlambat: ' + telatTampil.length + ' blok seharusnya sudah mulai tapi belum ada data (klik untuk membuka)';
                $('kalTelatIsi').innerHTML = '<table><thead><tr><th>Lokasi</th><th>Aktivitas</th><th>Wilayah</th><th>Seharusnya mulai</th><th>Terlambat</th></tr></thead><tbody>' + telatTampil.map(e => `<tr><td><strong>${esc(e.l)}</strong></td><td>${esc(e.a)}</td><td>${esc(e.w)}</td><td>${esc(pendek(e.sejak))}</td><td>${e.hari} hari</td></tr>`).join('') + '</tbody></table>';
            } else kalTelat.hidden = true;
        }

        let rataEl = null, rataKunci = '';
        async function muatRataTk() {
            if (!rataEl) {
                rataEl = document.createElement('div');
                rataEl.id = 'kalRataTk';
                rataEl.style.cssText = 'margin:10px 0 0;padding:12px 16px;border-radius:16px;background:var(--ggf-green-soft);border:0.5px solid var(--ggf-line);border-left:4px solid var(--ggf-green);display:flex;align-items:center;gap:16px;flex-wrap:wrap;';
                kalRingkas.parentNode.insertBefore(rataEl, kalRingkas.nextSibling);
            }
            const kunci = new URLSearchParams({ ajax_rata_tk: '1', bulan: ymKal, wilayah: selW.value, kasbun: selK ? selK.value : '', aktivitas: selA.value }).toString();
            if (kunci === rataKunci) return;
            rataKunci = kunci;
            try {
                const res = await fetch('index.php?' + kunci, { credentials: 'same-origin' });
                const j = await res.json();
                if (kunci !== rataKunci) return;
                if (j.masa_depan) { rataEl.innerHTML = '<b>Rata-rata TK per hari:</b> bulan ini belum berjalan, belum ada data.'; return; }
                if (j.error || !j.total_tk) { rataEl.innerHTML = '<b>Rata-rata TK per hari:</b> belum ada data TK bulan ini.'; return; }
                rataEl.innerHTML = '<div style="font-weight:800;font-size:14px;">Rata-rata TK per hari<div style="font-weight:600;font-size:11.5px;color:var(--ggf-muted);">Histori ' + esc(pendek(j.awal)) + ' - ' + esc(pendek(j.akhir)) + '</div></div>'
                    + '<div style="font-size:26px;font-weight:800;line-height:1;">' + num(j.rata, 1) + ' <span style="font-size:13px;font-weight:700;">TK/hari</span></div>'
                    + '<div style="font-size:12px;color:var(--ggf-muted);">' + num(j.total_tk, 0) + ' TK &divide; ' + j.hari_kerja + ' hari kerja</div>';
            } catch (err) { rataEl.textContent = ''; }
        }
        async function muatRealisasiBulan() {
            muatRataTk();
            const qs = new URLSearchParams({ ajax_kalender: '1', bulan: ymKal, wilayah: selW.value, kasbun: selK ? selK.value : '', aktivitas: selA.value, siklus: selS.value, mandor: 1 });
            try {
                const res = await fetch('index.php?' + qs.toString(), { credentials: 'same-origin' });
                const j = await res.json();
                realisasiKal = {};
                Object.entries((j && j.hari) || {}).forEach(([tgl, list]) => {
                    realisasiKal[tgl] = (list || []).filter(x => x.j === 'realisasi');
                });
                liburKal = (j && j.libur) || {};
                hariIniKal = (j && j.hari_ini) || START;
                telatKal = (j && j.terlambat) || [];
            } catch (e) {}
            renderKalender();
        }

        elBaris.addEventListener('input', e => {
            const t = e.target, tr = t.closest('tr');
            if (!tr || !t.dataset.f || t.dataset.f === 'hapus') return;
            const r = rows[parseInt(tr.dataset.i, 10)];
            if (t.dataset.f === 'on') r.on = t.checked;
            else if (t.dataset.f === 'mulai') {
                r.mulai = geserHariKerja(t.value);
                r.gs = selisihKerja(r.mulai0, r.mulai);
                if (r.manual) {
                    const m = manual.find(x => x.mid === r.mid);
                    if (m) { m.mulai = r.mulai; m.gs = r.gs; }
                }
            }
            else if (t.dataset.f === 'luas') {
                r.luas = Math.max(0, parseFloat(t.value) || 0);
                if (r.luas0 > 0) { r.tk = Math.round(r.tk0 * r.luas / r.luas0); const inTk = tr.querySelector('[data-f="tk"]'); if (inTk) inTk.value = r.tk; }
                if (r.manual) { const m = manual.find(x => x.mid === r.mid); if (m) { m.luas = r.luas; m.tk = r.tk; } }
            }
            else if (t.dataset.f === 'tk') {
                r.tk = Math.max(0, parseFloat(t.value) || 0); r.tk0 = r.tk; r.luas0 = r.luas;
                if (r.manual) { const m = manual.find(x => x.mid === r.mid); if (m) { m.tk = r.tk; m.tk0 = r.tk0; m.luas0 = r.luas0; } }
            }
            else {
                r[t.dataset.f] = Math.max(0, parseFloat(t.value) || 0);
                if (r.manual) { const m = manual.find(x => x.mid === r.mid); if (m) m[t.dataset.f] = r[t.dataset.f]; }
            }
            catat(r, t.dataset.f);
            hitung();
        });
        function catat(r, f) {
            if (!r.manual) {
                const uid = rowUid(r), o = EDITS[uid] = EDITS[uid] || {};
                if (f === 'on') o.on = r.on;
                else if (f === 'mulai') o.mulai = r.mulai;
                else if (f === 'luas') { o.luas = r.luas; o.tk = r.tk; o.tk0 = r.tk0; o.luas0 = r.luas0; delete tkLokKal[uid]; }
                else if (f === 'tk') { o.tkm = true; o.tk = r.tk; o.tk0 = r.tk0; o.luas0 = r.luas0; delete tkLokKal[uid]; }
                else if (f === 'durasi') { o.durasi = r.durasi; delete tkLokKal[uid]; }
            }
            simpan();
        }
        elBaris.addEventListener('click', e => {
            const b = e.target.closest('[data-f="hapus"]'); if (!b) return;
            const r = rows[parseInt(b.closest('tr').dataset.i, 10)];
            manual = manual.filter(m => m.mid !== r.mid);
            rows.splice(rows.indexOf(r), 1); render(); simpan();
        });

        const tb = {lok: $('tbLokasi'), akt: $('tbAkt'), mulai: $('tbMulai'), dur: $('tbDurasi'), luas: $('tbLuas'), tk: $('tbTk'), info: $('tbInfo')};
        const norm = s => String(s || '').trim().toLowerCase().replace(/\s+/g, ' ');
        function cariHistori() {
            const lok = norm(tb.lok.value), akt = norm(tb.akt.value);
            if (!lok) return null;
            return {item: AWAL.find(it => norm(it.lokasi) === lok && norm(it.aktivitas) === akt) || AWAL.find(it => norm(it.lokasi) === lok && (norm(it.aktivitas).includes(akt) || akt.includes(norm(it.aktivitas)))) || AWAL.find(it => norm(it.lokasi) === lok)};
        }
        function isiDariHistori() {
            const res = cariHistori();
            if (!res || !res.item) { tb.info.textContent = 'Belum ada histori untuk lokasi + aktivitas ini: isi sendiri.'; return; }
            tb.dur.value = res.item.durasi; tb.luas.value = res.item.luas; tb.tk.value = res.item.tk;
            tb.info.textContent = 'Terisi dari proyeksi ' + res.item.lokasi + ' (' + res.item.aktivitas + ').';
        }
        ['input', 'change'].forEach(ev => { tb.lok.addEventListener(ev, isiDariHistori); tb.akt.addEventListener(ev, isiDariHistori); });
        $('tbTambah').addEventListener('click', () => {
            const lokasi = tb.lok.value.trim(); if (!lokasi) { tb.info.textContent = 'Isi lokasi / blok dulu.'; tb.lok.focus(); return; }
            const hit = cariHistori(), it = hit && hit.item, aktivitas = tb.akt.value, nm = aktivitas.toLowerCase();
            const jenis = nm.includes('weeding') ? 'weeding' : nm.includes('koret') ? 'koret' : '';
            const tk = Math.max(0, parseFloat(tb.tk.value) || 0), luas = Math.max(0, parseFloat(tb.luas.value) || 0);
            const mulaiFix = geserHariKerja(tb.mulai.value || START);
            const baru = {on: true, manual: true, mid: ++manualId, bucket: 'mendatang', lokasi, wilayah: it ? it.wilayah : (AWAL[0] ? AWAL[0].wilayah : ''), aktivitas, status: it ? it.status : '', jenis, std: it ? !!it.std : jenis !== '', mulai0: mulaiFix, mulai: mulaiFix, durasi: Math.max(1, parseInt(tb.dur.value, 10) || 1), luas, tk, tk0: tk, luas0: luas, telat: 0, gs: 0};
            manual.push(baru); rows.push(Object.assign({}, baru));
            rows.sort((a, b) => a.mulai < b.mulai ? -1 : a.mulai > b.mulai ? 1 : a.lokasi.localeCompare(b.lokasi, 'id', {numeric: true}));
            render(); simpan(); tb.info.textContent = 'Ditambahkan: ' + lokasi + ' (' + aktivitas + ').';
        });

        [elTelat, elLibur].forEach(el => el.addEventListener('change', () => { build(); render(); simpan(); }));
        if (elSusun) elSusun.addEventListener('change', () => { renderKalender(); simpan(); });
        if (elTkMode) elTkMode.addEventListener('change', () => { build(); render(); simpan(); });
        [elHK, elIptk, elLuas, elKoret, elAcuanLain, elCari].forEach(el => { if (el) el.addEventListener('input', hitung); });
        $('simReset').addEventListener('click', () => { rows.forEach(r => { const u = rowUid(r); delete EDITS[u]; delete tkLokKal[u]; }); manual = []; simpan(); build(); render(); });

        $('kalPrev').addEventListener('click', () => { const [Y, M] = ymKal.split('-').map(Number); const d = new Date(Y, M - 2, 1); ymKal = d.getFullYear() + '-' + pad(d.getMonth() + 1); sinkronHiddenKal(); muatRealisasiBulan(); });
        $('kalNext').addEventListener('click', () => { const [Y, M] = ymKal.split('-').map(Number); const d = new Date(Y, M, 1); ymKal = d.getFullYear() + '-' + pad(d.getMonth() + 1); sinkronHiddenKal(); muatRealisasiBulan(); });
        $('kalHariIni').addEventListener('click', () => { const n = new Date(); ymKal = n.getFullYear() + '-' + pad(n.getMonth() + 1); dipilihKal = hariIniKal; sinkronHiddenKal(); muatRealisasiBulan(); });
        [selW, selK, selA, selS].filter(Boolean).forEach(el => el.addEventListener('change', muatRealisasiBulan));
        kalGrid.addEventListener('click', e => { const c = e.target.closest('.kal-cell[data-tgl]'); if (!c) return; dipilihKal = c.getAttribute('data-tgl'); sinkronHiddenKal(); renderKalender(); });
        kalAgenda.addEventListener('click', e => {
            const tkBtn = e.target.closest('[data-tk-simpan],[data-tk-hapus]');
            if (!tkBtn) return;
            const u = tkBtn.getAttribute('data-u');
            if (tkBtn.hasAttribute('data-tk-hapus')) delete tkLokKal[u];
            else { const inp = kalAgenda.querySelector('input[data-k="tkhari"][data-u="' + CSS.escape(u) + '"]'); const v = inp ? parseFloat(String(inp.value).replace(',', '.')) : 0; if (v > 0) tkLokKal[u] = v; else delete tkLokKal[u]; }
            simpan(); build(); render();
        });

        if (!IPTK_AKTIF) document.querySelectorAll('#fcSimulasi .sim-iptk').forEach(el => { el.hidden = true; });
        build(); render(); muatRealisasiBulan();
    })();
    </script>
    <?php endif; ?>
<?php else: ?>
    <section class="ggf-card" style="text-align:center;color:var(--ggf-muted);padding:28px;">Pilih filter di atas lalu klik <strong>Tampilkan Pedoman</strong> untuk melihat jadwal berikutnya berdasarkan histori.</section>
<?php endif; ?>

<div id="fcModalDetail" class="fc-modal-backdrop" onclick="if(event.target===this) tutupModalDetailForecast()">
    <div class="fc-modal-card">
        <div class="fc-modal-head"><div><h4 id="fcModalTitle" style="margin:0 0 3px; font-size:16px; color:#145b25;">Rincian Tanggal Histori</h4><small id="fcModalSubtitle" style="color:var(--ggf-muted);"></small></div><button type="button" class="fc-modal-close" onclick="tutupModalDetailForecast()">✕</button></div>
        <div class="fc-modal-body"><div id="fcModalBanner" class="fc-modal-banner"></div><div class="fc-modal-table-wrap"><table class="fc-modal-table"><thead><tr><th>Baris / Hari</th><th>Tanggal Realisasi</th><th>Luas Hasil</th><th>TK Tercatat</th></tr></thead><tbody id="fcModalTbody"></tbody></table></div></div>
        <div class="fc-modal-foot"><button type="button" class="ggf-btn ggf-btn-primary" onclick="tutupModalDetailForecast()">Tutup</button></div>
    </div>
</div>

<script>
const acSources = {
    wilayah: <?= json_encode(array_values($daftarWilayah), JSON_UNESCAPED_UNICODE) ?>,
    lokasi: <?= json_encode(array_values($daftarLokasi), JSON_UNESCAPED_UNICODE) ?>,
    aktivitas: <?= json_encode(array_values($daftarAktivitas), JSON_UNESCAPED_UNICODE) ?>,
    status: <?= json_encode(array_values($daftarStatusTanaman), JSON_UNESCAPED_UNICODE) ?>
};
document.querySelectorAll('input[data-ac]').forEach(input => {
    const key = input.getAttribute('data-ac'), listEl = document.getElementById('ac-' + key), items = acSources[key] || [];
    function renderList(filterText) {
        const q = (filterText || '').trim().toLowerCase(), matches = q ? items.filter(v => String(v).toLowerCase().includes(q)) : items.slice(0, 40);
        if (!matches.length) { listEl.classList.remove('show'); return; }
        listEl.innerHTML = matches.slice(0, 40).map(v => `<div class="ac-item" data-val="${String(v).replace(/"/g, '&quot;')}">${String(v)}</div>`).join('');
        listEl.classList.add('show');
        listEl.querySelectorAll('.ac-item').forEach(el => el.addEventListener('mousedown', e => { e.preventDefault(); input.value = el.getAttribute('data-val'); listEl.classList.remove('show'); }));
    }
    input.addEventListener('focus', () => renderList(input.value));
    input.addEventListener('input', () => renderList(input.value));
    input.addEventListener('blur', () => setTimeout(() => listEl.classList.remove('show'), 150));
});
const namaHariID = { Sunday: 'Minggu', Monday: 'Senin', Tuesday: 'Selasa', Wednesday: 'Rabu', Thursday: 'Kamis', Friday: 'Jumat', Saturday: 'Sabtu' };
function bukaModalDetailForecast(el) {
    const raw = el.getAttribute('data-detail'); if (!raw) return;
    let d; try { d = JSON.parse(raw); } catch (err) { return; }
    document.getElementById('fcModalTitle').textContent = `${d.aktivitas} — Lokasi ${d.lokasi}`;
    document.getElementById('fcModalSubtitle').textContent = `Wilayah ${d.wilayah} · Kode Aktivitas: ${d.kode}`;
    const items = d.items || [];
    document.getElementById('fcModalBanner').innerHTML = `Histori Terakhir: <strong>${d.histori}</strong> · Durasi: <strong>${d.durasi} hari kerja</strong> (${items.length} baris tercatat)<br>Siklus standar: <strong>${d.siklus} hari</strong> dari tanggal mulai terakhir (${d.tgl_dasar})<br>Perkiraan Berikutnya (Siklus ke-${d.putaran}, +${d.akumulasi} hari): <strong>${d.berikutnya}</strong> · <strong>${d.status}</strong>`;
    const tbody = document.getElementById('fcModalTbody');
    tbody.innerHTML = !items.length ? '<tr><td colspan="4" style="text-align:center;padding:14px;color:var(--ggf-muted);">Tidak ada rincian tanggal.</td></tr>' : items.map((it, idx) => `<tr><td><strong>Baris ${idx + 1}</strong> <small style="color:var(--ggf-muted);">(${it.catatan || '-'})</small></td><td>${it.tanggal} <small style="color:var(--ggf-muted);">(${namaHariID[it.hari] || it.hari || ''})</small></td><td>${it.luas}</td><td><strong>${it.tk}</strong></td></tr>`).join('');
    document.getElementById('fcModalDetail').style.display = 'flex';
}
function tutupModalDetailForecast() { document.getElementById('fcModalDetail').style.display = 'none'; }
</script>

<script>
(function () {
    function pinForecastTables() {
        var tables = document.querySelectorAll('.ggf-content table');
        tables.forEach(function (tbl) {
            var wrap = tbl.parentElement;
            var theadRow = tbl.querySelector('thead tr');
            var ths = theadRow ? Array.from(theadRow.children) : [];

            tbl.querySelectorAll('[data-fc-pin]').forEach(function (el) {
                el.removeAttribute('data-fc-pin');
                el.removeAttribute('data-fc-pin-last');
                el.style.position = '';
                el.style.left = '';
                el.style.zIndex = '';
                el.style.backgroundColor = '';
                el.style.boxShadow = '';
            });

            if (!wrap || ths.length <= 1) return;
            if (tbl.scrollWidth <= wrap.clientWidth + 8) return;

            var pinCount = ths.findIndex(function (th) {
                return /perkiraan\s+berikut/i.test((th.textContent || '').replace(/\s+/g, ' ').trim());
            });

            if (pinCount <= 0) {
                var durasiIdx = ths.findIndex(function (th) {
                    return /\bdurasi\b/i.test((th.textContent || '').trim());
                });
                pinCount = durasiIdx >= 0 ? durasiIdx + 1 : 0;
            }

            if (pinCount <= 0 || pinCount >= ths.length) return;

            var isDark = document.documentElement.getAttribute('data-theme') === 'dark';
            var thBg = '#145b25';
            var rowBgOdd = isDark ? '#15231b' : '#ffffff';
            var rowBgEven = isDark ? '#122019' : '#f8fbf9';

            var tblRect = tbl.getBoundingClientRect();
            var offsets = ths.slice(0, pinCount).map(function (th) {
                return th.getBoundingClientRect().left - tblRect.left;
            });

            var rows = Array.from(tbl.querySelectorAll('tr'));
            rows.forEach(function (tr, rIdx) {
                var isHead = !!tr.closest('thead');
                var cells = Array.from(tr.children);
                var rowBg = (rIdx % 2 === 1) ? rowBgEven : rowBgOdd;

                for (var i = 0; i < pinCount && i < cells.length; i++) {
                    var cell = cells[i];
                    cell.setAttribute('data-fc-pin', String(i));
                    cell.style.position = 'sticky';
                    cell.style.left = offsets[i] + 'px';
                    cell.style.backgroundClip = 'padding-box';

                    if (isHead) {
                        cell.style.zIndex = '6';
                        cell.style.backgroundColor = thBg;
                    } else {
                        cell.style.zIndex = '3';
                        cell.style.backgroundColor = rowBg;
                    }

                    if (i === pinCount - 1) {
                        cell.setAttribute('data-fc-pin-last', '1');
                        cell.style.boxShadow = isDark
                            ? '3px 0 10px -3px rgba(0,0,0,0.5)'
                            : '3px 0 8px -3px rgba(20,91,37,0.18)';
                    }
                }
            });
        });
    }

    if (typeof window.ggfPinTableColumns === 'function') {
        window.ggfPinTableColumns = function () {
            pinForecastTables();
        };
    }

    window.addEventListener('load', function () {
        pinForecastTables();
        setTimeout(pinForecastTables, 200);
        setTimeout(pinForecastTables, 600);
    });
    window.addEventListener('resize', function () {
        requestAnimationFrame(pinForecastTables);
    });

    var mainEl = document.getElementById('ggfMainContent');
    if (mainEl && typeof MutationObserver !== 'undefined') {
        var mo = new MutationObserver(function () {
            clearTimeout(window.__fcPinTimer);
            window.__fcPinTimer = setTimeout(pinForecastTables, 80);
        });
        mo.observe(mainEl, { childList: true, subtree: true });
    }
})();
</script>

<?php renderGgfFooter(); ?>