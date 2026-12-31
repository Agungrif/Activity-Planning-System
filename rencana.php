<?php
if (session_status() === PHP_SESSION_NONE) {
    @session_start();
}
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/layout.php';
if (file_exists(__DIR__ . '/includes/scope_wilayah.php')) {
    require_once __DIR__ . '/includes/scope_wilayah.php';
}

function h($value): string {
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function parseTanggalAman(?string $tanggal): ?DateTimeImmutable {
    if (!$tanggal) {
        return null;
    }
    $tanggal = trim($tanggal);
    if ($tanggal === '' || $tanggal === '0000-00-00' || $tanggal === '-') {
        return null;
    }

    if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})/', $tanggal, $m)) {
        $hari  = str_pad($m[1], 2, '0', STR_PAD_LEFT);
        $bulan = str_pad($m[2], 2, '0', STR_PAD_LEFT);
        $tahun = $m[3];
        $dt = DateTimeImmutable::createFromFormat('Y-m-d', "$tahun-$bulan-$hari");
        return $dt ?: null;
    }

    if (preg_match('/^(\d{4})[\/\-](\d{1,2})[\/\-](\d{1,2})/', $tanggal, $m)) {
        $tahun = $m[1];
        $bulan = str_pad($m[2], 2, '0', STR_PAD_LEFT);
        $hari  = str_pad($m[3], 2, '0', STR_PAD_LEFT);
        $dt = DateTimeImmutable::createFromFormat('Y-m-d', "$tahun-$bulan-$hari");
        return $dt ?: null;
    }

    $ts = strtotime($tanggal);
    if ($ts !== false) {
        return new DateTimeImmutable(date('Y-m-d', $ts));
    }

    return null;
}

function formatTanggalID(?DateTimeImmutable $dt): string {
    return $dt ? $dt->format('d/m/Y') : '-';
}

function formatAngkaID($val): string {
    if ($val === null || $val === '' || $val === '-') {
        return '-';
    }
    $str = str_replace(',', '.', trim((string) $val));
    if (!is_numeric($str)) {
        return (string) $val;
    }
    $num = (float) $str;
    if (floor($num) == $num) {
        return number_format($num, 0, ',', '.');
    }
    $formatted = number_format($num, 2, ',', '.');
    return rtrim(rtrim($formatted, '0'), ',');
}

function rnTableExists(PDO $pdo, string $table): bool {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_name = ?
    ");
    $stmt->execute([$table]);
    return (int) $stmt->fetchColumn() > 0;
}

function rnHasColumn(PDO $pdo, string $table, string $column): bool {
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

function rnScopeWhere(PDO $pdo, string $alias = 'a', string $prefix = 'rn_w'): array {
    $userLogin = $_SESSION['user_login'] ?? [];
    $adaWilCol = rnHasColumn($pdo, 'activities', 'wilayah_id');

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

function normLokasiRN(string $lok): string {
    return strtoupper(preg_replace('/\s+/', ' ', trim($lok)) ?? '');
}

function ambilDaftarKasbunRN(PDO $pdo, int $wilayahAktifId = 0): array {
    $hasKasbun    = rnTableExists($pdo, 'kasbun');
    $hasUsers     = rnTableExists($pdo, 'users');
    $hasWilUsers  = $hasUsers && rnHasColumn($pdo, 'users', 'wilayah_id');
    $hasWilKasbun = $hasKasbun && rnHasColumn($pdo, 'kasbun', 'wilayah_id');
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
        $stUK = $pdo->prepare($sqlUK);
        $stUK->execute($paramUK);
        foreach ($stUK->fetchAll(PDO::FETCH_ASSOC) as $ur) {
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

function ambilLokasiFilterKasbunRN(PDO $pdo, string $kasbunKey, array $daftarKasbun, ?string &$namaTerpilih = null): array {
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

    if ($kid > 0 && rnTableExists($pdo, 'kasbun_lokasi')) {
        $stmtLok = $pdo->prepare("SELECT lokasi FROM kasbun_lokasi WHERE kasbun_id = ? AND lokasi <> ''");
        $stmtLok->execute([$kid]);
        foreach ($stmtLok->fetchAll(PDO::FETCH_COLUMN) as $lok) {
            $nk = normLokasiRN((string) $lok);
            if ($nk !== '') $lokasiMap[$nk] = $nk;
        }
    }

    if ($uid > 0 && rnTableExists($pdo, 'user_lokasi')) {
        $stmtUL = $pdo->prepare("SELECT lokasi FROM user_lokasi WHERE user_id = ? AND lokasi <> ''");
        $stmtUL->execute([$uid]);
        foreach ($stmtUL->fetchAll(PDO::FETCH_COLUMN) as $lok) {
            $nk = normLokasiRN((string) $lok);
            if ($nk !== '') $lokasiMap[$nk] = $nk;
        }
    }

    if (empty($lokasiMap) && rnTableExists($pdo, 'user_lokasi') && rnTableExists($pdo, 'users')
        && preg_match('/^KASBUN_(\d+)$/', (string) $dipilihRow['kode_kasbun'], $m)) {
        $stmtU = $pdo->prepare("SELECT id FROM users WHERE LOWER(TRIM(username)) = ? LIMIT 1");
        $stmtU->execute(['kasbun' . $m[1]]);
        $uidFallback = (int) $stmtU->fetchColumn();
        if ($uidFallback > 0) {
            $stmtUL2 = $pdo->prepare("SELECT lokasi FROM user_lokasi WHERE user_id = ? AND lokasi <> ''");
            $stmtUL2->execute([$uidFallback]);
            foreach ($stmtUL2->fetchAll(PDO::FETCH_COLUMN) as $lok) {
                $nk = normLokasiRN((string) $lok);
                if ($nk !== '') $lokasiMap[$nk] = $nk;
            }
        }
    }

    return array_values($lokasiMap);
}

function downloadXlsxAsli(string $filename, array $rows): void {
    $tempFile = tempnam(sys_get_temp_dir(), 'xlsx_');
    $zip = new ZipArchive();
    if ($zip->open($tempFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        die('Gagal membuat file Excel (.xlsx). Pastikan ekstensi PHP Zip aktif.');
    }

    $colName = function (int $index): string {
        $name = '';
        while ($index >= 0) {
            $name = chr($index % 26 + 65) . $name;
            $index = intdiv($index, 26) - 1;
        }
        return $name;
    };

    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
    <Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
        <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
        <Default Extension="xml" ContentType="application/xml"/>
        <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
        <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
        <Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>
    </Types>';

    $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
    <Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
        <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
    </Relationships>';

    $workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
    <Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
        <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
        <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
    </Relationships>';

    $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
    <workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
        <sheets>
            <sheet name="Monitoring Interval" sheetId="1" r:id="rId1"/>
        </sheets>
    </workbook>';

    $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
    <styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
        <fonts count="3">
            <font><sz val="11"/><name val="Calibri"/></font>
            <font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>
            <font><b/><sz val="12"/><name val="Calibri"/></font>
        </fonts>
        <fills count="3">
            <fill><patternFill patternType="none"/></fill>
            <fill><patternFill patternType="gray125"/></fill>
            <fill><patternFill patternType="solid"><fgColor rgb="FF145B25"/><bgColor indexed="64"/></patternFill></fill>
        </fills>
        <borders count="2">
            <border><left/><right/><top/><bottom/><diagonal/></border>
            <border>
                <left style="thin"><color auto="1"/></left>
                <right style="thin"><color auto="1"/></right>
                <top style="thin"><color auto="1"/></top>
                <bottom style="thin"><color auto="1"/></bottom>
            </border>
        </borders>
        <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
        <cellXfs count="4">
            <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
            <xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>
            <xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>
            <xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1"/>
        </cellXfs>
    </styleSheet>';

    $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
    <worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
        <cols>
            <col min="1" max="1" width="6" customWidth="1"/>
            <col min="2" max="4" width="16" customWidth="1"/>
            <col min="5" max="5" width="38" customWidth="1"/>
            <col min="6" max="8" width="22" customWidth="1"/>
            <col min="9" max="12" width="20" customWidth="1"/>
            <col min="13" max="13" width="34" customWidth="1"/>
        </cols>
        <sheetData>';

    foreach ($rows as $rIdx => $rowInfo) {
        $rowNum = $rIdx + 1;
        $styleId = $rowInfo['style'] ?? 0;
        $cells = $rowInfo['cells'] ?? [];
        $sheetXml .= '<row r="' . $rowNum . '">';

        foreach ($cells as $cIdx => $val) {
            $cellRef = $colName($cIdx) . $rowNum;
            if (is_int($val) || is_float($val)) {
                $sheetXml .= '<c r="' . $cellRef . '" s="' . $styleId . '"><v>' . $val . '</v></c>';
            } else {
                $escaped = htmlspecialchars((string)$val, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $sheetXml .= '<c r="' . $cellRef . '" s="' . $styleId . '" t="inlineStr"><is><t>' . $escaped . '</t></is></c>';
            }
        }
        $sheetXml .= '</row>';
    }

    $sheetXml .= '</sheetData></worksheet>';

    $zip->addFromString('[Content_Types].xml', $contentTypes);
    $zip->addFromString('_rels/.rels', $rels);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
    $zip->addFromString('xl/workbook.xml', $workbook);
    $zip->addFromString('xl/styles.xml', $styles);
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
    $zip->close();

    if (ob_get_level()) {
        ob_end_clean();
    }

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($tempFile));
    header('Cache-Control: max-age=0');
    readfile($tempFile);
    unlink($tempFile);
    exit;
}

$filterWilayah    = trim($_GET['wilayah'] ?? '');
$filterKasbun     = trim($_GET['kasbun'] ?? '');
$filterLokasi     = trim($_GET['lokasi'] ?? '');
$tanggalCekInput  = trim($_GET['tanggal_cek'] ?? date('Y-m-d'));
$filterAktivitas  = trim($_GET['jenis_aktivitas'] ?? '');
$filterStatus     = trim($_GET['status_tanaman'] ?? '');
$filterBahan      = trim($_GET['kode_bahan'] ?? '');

$intervalSelect   = trim($_GET['interval'] ?? '');
$intervalCustom   = trim($_GET['interval_custom'] ?? '');

$tglDariInput     = trim($_GET['tgl_dari'] ?? '');
$tglSampaiInput   = trim($_GET['tgl_sampai'] ?? '');

$isExportExcel    = (isset($_GET['export']) && $_GET['export'] === 'xlsx');

$intervalAktif = null;
if ($intervalCustom !== '' && is_numeric($intervalCustom) && (int)$intervalCustom > 0) {
    $intervalAktif = (int) $intervalCustom;
} elseif ($intervalSelect !== '' && is_numeric($intervalSelect) && (int)$intervalSelect > 0) {
    $intervalAktif = (int) $intervalSelect;
}

$tanggalCekObj   = parseTanggalAman($tanggalCekInput) ?? new DateTimeImmutable('today');
$tanggalCekInput = $tanggalCekObj->format('Y-m-d');

$tglDariObj   = parseTanggalAman($tglDariInput);
$tglSampaiObj = parseTanggalAman($tglSampaiInput);

$kolomAct = $pdo->query("SHOW COLUMNS FROM activities")->fetchAll(PDO::FETCH_COLUMN);
$kolomSap = $pdo->query("SHOW COLUMNS FROM sap_records")->fetchAll(PDO::FETCH_COLUMN);

$punyaKodeBahan  = in_array('kode_bahan', $kolomSap, true);
$punyaDescBahan  = in_array('deskripsi_bahan', $kolomSap, true);
$punyaLuasSap    = in_array('luas', $kolomSap, true)
    ? 'sr.luas'
    : (in_array('luas_aktif', $kolomSap, true) ? 'sr.luas_aktif' : 'NULL');
$punyaQtySap     = in_array('resource_qty', $kolomSap, true)
    ? 'sr.resource_qty'
    : (in_array('resource_bahan_alat', $kolomSap, true)
        ? 'sr.resource_bahan_alat'
        : (in_array('qty_resource', $kolomSap, true) ? 'sr.qty_resource' : 'NULL'));
$punyaUomSap     = in_array('resource_uom', $kolomSap, true)
    ? 'sr.resource_uom'
    : (in_array('resource_bahan_alat_uom', $kolomSap, true)
        ? 'sr.resource_bahan_alat_uom'
        : (in_array('uom', $kolomSap, true) ? 'sr.uom' : 'NULL'));
$punyaSapId      = in_array('id', $kolomSap, true);
$punyaTglSap     = in_array('tanggal_realisasi', $kolomSap, true);
$punyaGrp03Act   = in_array('grp_lvl_03', $kolomAct, true);
$punyaGrp04Act   = in_array('grp_lvl_04', $kolomAct, true);
$punyaGrp03Sap   = in_array('grp_lvl_03', $kolomSap, true);
$punyaGrp04Sap   = in_array('grp_lvl_04', $kolomSap, true);

$scopeRN          = rnScopeWhere($pdo, 'a', 'rn_main');
$wilayahAktifIdRN = (int) ($scopeRN['wilayah_id'] ?? 0);

$userLogin        = $_SESSION['user_login'] ?? [];
$roleUser         = strtolower(trim((string) (is_array($userLogin) ? ($userLogin['role'] ?? '') : '')));
$isKawilLogin     = function_exists('isKawil') ? (bool) isKawil($userLogin) : in_array($roleUser, ['kawil', 'admin', 'superadmin'], true);
$isKasbunLogin    = ($roleUser === 'kasbun' && !$isKawilLogin);

$daftarKasbun     = !$isKasbunLogin ? ambilDaftarKasbunRN($pdo, $wilayahAktifIdRN) : [];
$namaKasbunDipilih = '';
$lokasiKasbunFilter = (!$isKasbunLogin && $filterKasbun !== '')
    ? ambilLokasiFilterKasbunRN($pdo, $filterKasbun, $daftarKasbun, $namaKasbunDipilih)
    : [];

$stWil = $pdo->prepare("
    SELECT DISTINCT TRIM(a.wilayah) AS wilayah FROM activities a
    WHERE " . $scopeRN['sql'] . " AND a.wilayah IS NOT NULL AND TRIM(a.wilayah) <> ''
    ORDER BY wilayah
");
$stWil->execute($scopeRN['params']);
$daftarWilayah = $stWil->fetchAll(PDO::FETCH_COLUMN);

$stLok = $pdo->prepare("
    SELECT DISTINCT TRIM(a.lokasi) AS lokasi FROM activities a
    WHERE " . $scopeRN['sql'] . " AND a.lokasi IS NOT NULL AND TRIM(a.lokasi) <> ''
    ORDER BY lokasi
");
$stLok->execute($scopeRN['params']);
$daftarLokasi = $stLok->fetchAll(PDO::FETCH_COLUMN);

$stAkt = $pdo->prepare("
    SELECT DISTINCT TRIM(a.deskripsi) AS deskripsi FROM activities a
    WHERE " . $scopeRN['sql'] . " AND a.deskripsi IS NOT NULL AND TRIM(a.deskripsi) <> ''
    ORDER BY deskripsi
");
$stAkt->execute($scopeRN['params']);
$daftarAktivitas = $stAkt->fetchAll(PDO::FETCH_COLUMN);

$stSts = $pdo->prepare("
    SELECT DISTINCT TRIM(a.status_tanaman) AS status_tanaman FROM activities a
    WHERE " . $scopeRN['sql'] . " AND a.status_tanaman IS NOT NULL AND TRIM(a.status_tanaman) <> ''
    ORDER BY status_tanaman
");
$stSts->execute($scopeRN['params']);
$daftarStatusTanaman = $stSts->fetchAll(PDO::FETCH_COLUMN);

$daftarKodeBahan = [];
if ($punyaKodeBahan) {
    $stBhn = $pdo->prepare("
        SELECT DISTINCT TRIM(sr.kode_bahan) AS kode_bahan
        FROM sap_records sr
        INNER JOIN activities a ON a.id = sr.activity_id
        WHERE " . $scopeRN['sql'] . " AND sr.kode_bahan IS NOT NULL AND TRIM(sr.kode_bahan) <> ''
        ORDER BY kode_bahan
    ");
    $stBhn->execute($scopeRN['params']);
    $daftarKodeBahan = $stBhn->fetchAll(PDO::FETCH_COLUMN);
}

$adaFilterDiisi = (
    $filterWilayah !== '' ||
    $filterKasbun !== '' ||
    $filterLokasi !== '' ||
    $filterAktivitas !== '' ||
    $filterStatus !== '' ||
    $filterBahan !== '' ||
    $intervalAktif !== null ||
    $tglDariObj !== null ||
    $tglSampaiObj !== null ||
    isset($_GET['cari_data']) ||
    $isExportExcel
);

$hasilData = [];
$totalDataDatabase = 0;

if ($adaFilterDiisi) {
    $tglExpr = $punyaTglSap
        ? "COALESCE(NULLIF(TRIM(CAST(sr.tanggal_realisasi AS CHAR)), ''), NULLIF(TRIM(CAST(sr.tanggal_realisasi AS CHAR)), '0000-00-00'), a.tanggal_realisasi)"
        : "a.tanggal_realisasi";

    $kodeBahanExpr = $punyaKodeBahan ? "sr.kode_bahan" : "NULL";
    $descBahanExpr = $punyaDescBahan ? "sr.deskripsi_bahan" : "NULL";
    $sapIdExpr     = $punyaSapId ? "sr.id" : "NULL";
    $grp03Expr     = $punyaGrp03Act ? "a.grp_lvl_03" : ($punyaGrp03Sap ? "sr.grp_lvl_03" : "NULL");
    $grp04Expr     = $punyaGrp04Act ? "a.grp_lvl_04" : ($punyaGrp04Sap ? "sr.grp_lvl_04" : "NULL");
    $orderSapExpr  = $punyaSapId ? ", sr.id ASC" : "";

    // Pertahankan tiap baris rincian/TK apa adanya (tanpa menggabungkan/menjumlahkan TK antar baris/mandor)
    $sql = "
        SELECT
            a.id,
            {$sapIdExpr} AS sap_id,
            TRIM(a.wilayah) AS wilayah,
            TRIM(a.lokasi) AS lokasi,
            TRIM(a.status_tanaman) AS status_tanaman,
            TRIM(a.deskripsi) AS deskripsi,
            a.kode_aktivitas,
            {$tglExpr} AS tanggal_realisasi,
            {$kodeBahanExpr} AS kode_bahan,
            {$descBahanExpr} AS deskripsi_bahan,
            {$punyaLuasSap} AS luas_val,
            {$punyaQtySap} AS qty_val,
            {$punyaUomSap} AS uom_val,
            {$grp03Expr} AS act_grp03,
            {$grp04Expr} AS act_grp04
        FROM activities a
        LEFT JOIN sap_records sr ON sr.activity_id = a.id
        WHERE " . $scopeRN['sql'] . "
        ORDER BY tanggal_realisasi ASC, a.wilayah ASC, a.lokasi ASC, a.id ASC{$orderSapExpr}
    ";

    $stmtMain = $pdo->prepare($sql);
    $stmtMain->execute($scopeRN['params']);
    $semuaBaris = $stmtMain->fetchAll(PDO::FETCH_ASSOC);
    $totalDataDatabase = count($semuaBaris);

    $lokasiUserRaw   = is_array($userLogin) ? ($userLogin['lokasi'] ?? []) : [];
    $lokasiUserList  = [];

    if (is_string($lokasiUserRaw) && trim($lokasiUserRaw) !== '') {
        $lokasiUserList = [normLokasiRN($lokasiUserRaw)];
    } elseif (is_array($lokasiUserRaw)) {
        foreach ($lokasiUserRaw as $lok) {
            $lokBersih = normLokasiRN((string) $lok);
            if ($lokBersih !== '') {
                $lokasiUserList[] = $lokBersih;
            }
        }
    }
    if (empty($lokasiUserList) && is_array($userLogin) && !empty($userLogin['id']) && rnTableExists($pdo, 'user_lokasi')) {
        $stUL = $pdo->prepare("SELECT lokasi FROM user_lokasi WHERE user_id = ? AND lokasi <> ''");
        $stUL->execute([(int) $userLogin['id']]);
        foreach ($stUL->fetchAll(PDO::FETCH_COLUMN) as $lk) {
            $nk = normLokasiRN((string) $lk);
            if ($nk !== '') {
                $lokasiUserList[] = $nk;
            }
        }
    }

    foreach ($semuaBaris as $row) {
        $lokasiBarisNorm = normLokasiRN((string) ($row['lokasi'] ?? ''));

        if ($isKasbunLogin) {
            if (empty($lokasiUserList) || !in_array($lokasiBarisNorm, $lokasiUserList, true)) {
                continue;
            }
        } elseif ($filterKasbun !== '') {
            if (empty($lokasiKasbunFilter) || !in_array($lokasiBarisNorm, $lokasiKasbunFilter, true)) {
                continue;
            }
        }

        if ($filterWilayah !== '') {
            $cocokWilayah = (
                stripos((string)$row['wilayah'], $filterWilayah) !== false ||
                stripos((string)($row['act_grp03'] ?? ''), $filterWilayah) !== false ||
                stripos((string)($row['act_grp04'] ?? ''), $filterWilayah) !== false
            );
            if (!$cocokWilayah) {
                continue;
            }
        }

        if ($filterLokasi !== '' && stripos((string)$row['lokasi'], $filterLokasi) === false) {
            continue;
        }

        if ($filterAktivitas !== '' && stripos((string)$row['deskripsi'], $filterAktivitas) === false) {
            continue;
        }

        if ($filterStatus !== '' && stripos((string)$row['status_tanaman'], $filterStatus) === false) {
            continue;
        }

        $gabunganResource = trim(((string)($row['kode_bahan'] ?? '')) . ' ' . ((string)($row['deskripsi_bahan'] ?? '')));
        if ($filterBahan !== '' && stripos($gabunganResource, $filterBahan) === false) {
            continue;
        }

        $tglRealisasiObj = parseTanggalAman($row['tanggal_realisasi']);
        $selisihHari = null;
        $jadwalUlang = '-';
        $statusPerencanaan = 'TANPA TANGGAL REALISASI';
        $kelasBadge = 'unknown';

        if ($tglDariObj !== null) {
            if ($tglRealisasiObj === null || $tglRealisasiObj < $tglDariObj) {
                continue;
            }
        }
        if ($tglSampaiObj !== null) {
            if ($tglRealisasiObj === null || $tglRealisasiObj > $tglSampaiObj) {
                continue;
            }
        }

        if ($tglRealisasiObj !== null) {
            $selisihHari = (int) $tglRealisasiObj->diff($tanggalCekObj)->days;
            if ($tglRealisasiObj > $tanggalCekObj) {
                $selisihHari = -$selisihHari;
            }

            if ($intervalAktif !== null) {
                if ($selisihHari < 0 || $selisihHari > $intervalAktif) {
                    continue;
                }

                $hariKeJadwal = $intervalAktif + 1;
                $tglJadwalUlangObj = $tglRealisasiObj->modify('+' . $hariKeJadwal . ' days');
                $jadwalUlang = $tglJadwalUlangObj->format('d/m/Y');

                $hariKeAktual = $selisihHari + 1;
                $statusPerencanaan = 'LAKUKAN LAGI (HARI KE-' . $hariKeAktual . ')';
                $kelasBadge = 'due';
            } else {
                $jadwalUlang = '-';
                if ($selisihHari < 0) {
                    $statusPerencanaan = 'TANGGAL DI ATAS TGL CEK';
                    $kelasBadge = 'future';
                } else {
                    $statusPerencanaan = 'BERJALAN (' . $selisihHari . ' HARI LALU)';
                    $kelasBadge = 'normal';
                }
            }
        } else {
            if ($intervalAktif !== null) {
                continue;
            }
        }

        $namaResource = trim((string)($row['deskripsi_bahan'] ?? ''));
        $kodeResource = trim((string)($row['kode_bahan'] ?? ''));
        $labelBagian = $namaResource !== '' ? ($kodeResource !== '' ? "$kodeResource - $namaResource" : $namaResource) : ($kodeResource !== '' ? $kodeResource : 'TK / Baris');

        $qtyStr = ($row['qty_val'] !== null && $row['qty_val'] !== '') ? formatAngkaID($row['qty_val']) : '';
        $uomStr = trim((string)($row['uom_val'] ?? ''));
        $tkBarisIni = ($qtyStr !== '' ? $qtyStr : '-') . ($uomStr !== '' ? ' ' . $uomStr : '');

        $row['tgl_realisasi_fmt']  = formatTanggalID($tglRealisasiObj);
        $row['resource_tk_fmt']    = $labelBagian . ' (' . $tkBarisIni . ')';
        $row['luas_fmt']           = formatAngkaID($row['luas_val']);
        $row['tk_baris_fmt']       = $tkBarisIni;
        $row['sudah_berapa_hari']  = $selisihHari;
        $row['jadwal_ulang']       = $jadwalUlang;
        $row['status_perencanaan'] = $statusPerencanaan;
        $row['kelas_badge']        = $kelasBadge;

        $hasilData[] = $row;
    }
}

$totalDitemukan = count($hasilData);

if ($isExportExcel) {
    $wilayahSlug = $filterWilayah !== '' ? preg_replace('/[^A-Za-z0-9_-]/', '', $filterWilayah) : 'Semua';
    $namaFile = 'Monitoring_Interval_' . $wilayahSlug . '_' . $tanggalCekObj->format('Ymd') . '.xlsx';

    $labelInterval = $intervalAktif !== null ? 'Rentang ' . $intervalAktif . ' Hari' : 'Semua (Kosong)';

    $excelRows = [
        ['style' => 2, 'cells' => ['MONITORING INTERVAL AKTIVITAS (' . $labelInterval . ')']],
        ['style' => 0, 'cells' => [
            'Wilayah: ' . ($filterWilayah ?: 'Semua'),
            'Kasbun: ' . ($namaKasbunDipilih ?: ($filterKasbun ?: 'Semua')),
            'Lokasi: ' . ($filterLokasi ?: 'Semua'),
            'Tanggal Cek: ' . $tanggalCekObj->format('d/m/Y'),
            'Total Data: ' . $totalDitemukan . ' baris'
        ]],
        ['style' => 0, 'cells' => []],
        ['style' => 1, 'cells' => [
            'No.',
            'Wilayah',
            'Lokasi',
            'Status Tanaman',
            'Deskripsi Aktivitas',
            'TK / Bahan / Alat (Per Baris)',
            'Tanggal Realisasi',
            'Kode Aktivitas',
            'Target Interval',
            'Sudah Berapa Hari (s/d Tgl Cek)',
            'Jadwal Ulang',
            'Status Perencanaan'
        ]]
    ];

    foreach ($hasilData as $idx => $item) {
        $excelRows[] = [
            'style' => 3,
            'cells' => [
                $idx + 1,
                (string)($item['wilayah'] ?: '-'),
                (string)($item['lokasi'] ?: '-'),
                (string)($item['status_tanaman'] ?: '-'),
                (string)($item['deskripsi'] ?: '-'),
                (string)$item['resource_tk_fmt'],
                (string)$item['tgl_realisasi_fmt'],
                (string)($item['kode_aktivitas'] ?: '-'),
                $labelInterval,
                $item['sudah_berapa_hari'] === null ? '-' : $item['sudah_berapa_hari'] . ' hari',
                (string)$item['jadwal_ulang'],
                (string)$item['status_perencanaan']
            ]
        ];
    }

    downloadXlsxAsli($namaFile, $excelRows);
}

$queryExcel = $_GET;
$queryExcel['cari_data'] = '1';
$queryExcel['export'] = 'xlsx';
$urlExportExcel = 'rencana.php?' . http_build_query($queryExcel);

renderGgfHeader(
    'Pencarian Data & Monitoring Interval Aktivitas',
    'Estate Plantation Group 1 · GREAT GIANT FOODS — Wilayah, Lokasi, Aktivitas, Custom Interval Hari, dan Rentang Tanggal',
    'rencana'
);
?>

<style>
.rn-filter-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 14px;
}
.rn-field { position: relative; }
.rn-field label {
    display: block;
    font-size: 12px;
    font-weight: 700;
    margin-bottom: 6px;
    color: var(--ggf-text);
}
.rn-hint {
    font-size: 11px;
    color: var(--ggf-muted);
    margin-top: 4px;
}
.rn-field input,
.rn-field select {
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
.rn-field input:focus,
.rn-field select:focus {
    outline: none;
    border-color: var(--ggf-green);
    box-shadow: 0 0 0 2px rgba(30, 126, 52, 0.14);
}
.ac-list {
    position: absolute;
    top: 100%;
    left: 0;
    right: 0;
    z-index: 99;
    background: #fff;
    border: 1px solid #b8c9bc;
    border-top: none;
    border-radius: 0 0 8px 8px;
    max-height: 220px;
    overflow-y: auto;
    box-shadow: 0 8px 18px rgba(0, 0, 0, 0.1);
    display: none;
}
.ac-list.show { display: block; }
.ac-item {
    padding: 9px 12px;
    font-size: 13px;
    cursor: pointer;
    border-bottom: 1px solid #f0f4f1;
}
.ac-item:last-child { border-bottom: none; }
.ac-item:hover, .ac-item.active {
    background: var(--ggf-green-soft);
    color: var(--ggf-green-dark);
    font-weight: 700;
}
.ac-empty {
    padding: 9px 12px;
    font-size: 12px;
    color: var(--ggf-muted);
    font-style: italic;
}
.rn-actions {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
    margin-top: 16px;
    padding-top: 14px;
    border-top: 1px solid var(--ggf-line);
}
.rn-action-btns {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
}
.rn-cards {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 14px;
    margin-bottom: 18px;
}
.rn-metric {
    background: #fff;
    border: 1px solid var(--ggf-line);
    border-radius: 11px;
    padding: 15px 16px;
}
.rn-metric-label {
    color: var(--ggf-muted);
    font-size: 12px;
    margin-bottom: 6px;
}
.rn-metric-number {
    font-size: 21px;
    font-weight: 700;
    color: var(--ggf-green-dark);
}
.rn-table-headbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: 12px;
}
.rn-table-wrap {
    max-height: 560px;
    overflow-y: auto;
    overflow-x: auto;
    border: 1px solid var(--ggf-line);
    border-radius: 8px;
    width: 100%;
}
table.rn-table {
    width: 100%;
    border-collapse: separate;
    border-spacing: 0;
    font-size: 13px;
}
table.rn-table th {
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
table.rn-table td {
    padding: 10px 12px;
    border-bottom: 1px solid #edf0ed;
    vertical-align: middle;
    background: #fff;
}
table.rn-table tbody tr:hover td { background: #f8fbf8; }
.rn-kode { color: var(--ggf-green-dark); font-weight: 700; }
.rn-status {
    display: inline-block;
    padding: 5px 9px;
    border-radius: 6px;
    white-space: nowrap;
    font-size: 12px;
    font-weight: 700;
}
.rn-status.due { background: #fbe8e5; color: #9e3025; border: 1px solid #f3c4bd; }
.rn-status.normal { background: #e4f3e8; color: #145b25; border: 1px solid #bfe0c8; }
.rn-status.future { background: var(--ggf-gold-soft); color: #5c4300; border: 1px solid #f2dc86; }
.rn-status.unknown { background: #edf0ed; color: #59645d; }
.rn-empty {
    text-align: center;
    padding: 32px 16px;
    color: var(--ggf-muted);
    background: #fafcfa;
    border-radius: 8px;
}
.rn-btn-detail {
    background: var(--ggf-green-soft);
    color: var(--ggf-green-dark);
    border: 1px solid #b9dec1;
    padding: 5px 10px;
    border-radius: 6px;
    font-size: 12px;
    font-weight: 700;
    cursor: pointer;
}
.rn-btn-detail:hover {
    background: var(--ggf-green);
    color: #fff;
}
.rn-modal-backdrop {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(16, 36, 22, 0.55);
    z-index: 999;
    align-items: center;
    justify-content: center;
    padding: 16px;
}
.rn-modal-backdrop.is-open { display: flex; }
.rn-modal {
    background: #fff;
    width: 100%;
    max-width: 780px;
    border-radius: 14px;
    border-top: 5px solid var(--ggf-gold);
    box-shadow: 0 18px 40px rgba(0, 0, 0, 0.22);
    overflow: hidden;
}
.rn-modal-head {
    background: linear-gradient(135deg, var(--ggf-green-dark) 0%, var(--ggf-green) 100%);
    color: #fff;
    padding: 16px 20px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
}
.rn-modal-head h3 { margin: 0; font-size: 17px; }
.rn-modal-head p { margin: 3px 0 0; font-size: 12.5px; color: #dcf2e0; }
.rn-modal-close {
    background: rgba(255, 255, 255, 0.16);
    border: 1px solid rgba(255, 255, 255, 0.3);
    color: #fff;
    width: 32px;
    height: 32px;
    border-radius: 8px;
    font-size: 18px;
    cursor: pointer;
}
.rn-modal-body {
    padding: 18px 20px;
    max-height: 70vh;
    overflow-y: auto;
}
.rn-modal-foot {
    padding: 12px 20px;
    border-top: 1px solid var(--ggf-line);
    background: #f8fbf9;
    display: flex;
    justify-content: flex-end;
}
@media (max-width: 560px) {
    .rn-filter-grid { grid-template-columns: 1fr; }
    .rn-cards { grid-template-columns: 1fr; }
    .rn-action-btns .ggf-btn { flex: 1 1 auto; text-align: center; }
}
</style>

<section class="ggf-card">
    <form method="get" id="formMonitoring" autocomplete="off">
        <input type="hidden" name="cari_data" value="1">

        <div class="rn-filter-grid">
            <div class="rn-field">
                <label for="wilayah">1. Wilayah / Grup</label>
                <input type="text" id="wilayah" name="wilayah"
                       value="<?= h($filterWilayah) ?>"
                       placeholder="Semua wilayah..."
                       data-ac="wilayah">
                <div class="ac-list" id="ac-wilayah"></div>
            </div>

            <?php if (!$isKasbunLogin && !empty($daftarKasbun)): ?>
            <div class="rn-field">
                <label for="kasbun">Kasbun</label>
                <select id="kasbun" name="kasbun">
                    <option value="">Semua Kasbun</option>
                    <?php foreach ($daftarKasbun as $kb): ?>
                        <option value="<?= h($kb['key']) ?>" <?= $filterKasbun === $kb['key'] ? 'selected' : '' ?>>
                            <?= h($kb['nama_tampil']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <div class="rn-hint">Filter lokasi sesuai Kasbun terpilih.</div>
            </div>
            <?php endif; ?>

            <div class="rn-field">
                <label for="lokasi">2. Lokasi</label>
                <input type="text" id="lokasi" name="lokasi"
                       value="<?= h($filterLokasi) ?>"
                       placeholder="Semua lokasi..."
                       data-ac="lokasi">
                <div class="ac-list" id="ac-lokasi"></div>
            </div>

            <div class="rn-field">
                <label for="jenis_aktivitas">3. Jenis Aktivitas</label>
                <input type="text" id="jenis_aktivitas" name="jenis_aktivitas"
                       value="<?= h($filterAktivitas) ?>"
                       placeholder="Semua aktivitas..."
                       data-ac="aktivitas">
                <div class="ac-list" id="ac-aktivitas"></div>
            </div>

            <div class="rn-field">
                <label for="status_tanaman">4. Status Tanaman</label>
                <input type="text" id="status_tanaman" name="status_tanaman"
                       value="<?= h($filterStatus) ?>"
                       placeholder="Semua status..."
                       data-ac="status">
                <div class="ac-list" id="ac-status"></div>
            </div>

            <div class="rn-field">
                <label for="kode_bahan">5. Kode / Deskripsi TK / Bahan / Alat</label>
                <input type="text" id="kode_bahan" name="kode_bahan"
                       value="<?= h($filterBahan) ?>"
                       placeholder="Semua TK, bahan, atau alat..."
                       data-ac="bahan">
                <div class="ac-list" id="ac-bahan"></div>
            </div>

            <div class="rn-field">
                <label for="tanggal_cek">6. Tanggal Cek (Acuan Hitung)</label>
                <input type="date" id="tanggal_cek" name="tanggal_cek"
                       value="<?= h($tanggalCekInput) ?>"
                       onchange="this.form.submit()">
                <div class="rn-hint">Acuan hitung selisih hari.</div>
            </div>

            <div class="rn-field">
                <label for="interval">7. Target Interval (Pilih / Kosong)</label>
                <select id="interval" name="interval" onchange="document.getElementById('interval_custom').value=''; this.form.submit();">
                    <option value="" <?= ($intervalSelect === '' && $intervalCustom === '') ? 'selected' : '' ?>>-- Kosong (Semua Tanggal) --</option>
                    <option value="30" <?= ($intervalAktif === 30 && $intervalCustom === '') ? 'selected' : '' ?>>30 Hari (Tgl <?= h($tanggalCekObj->modify('-30 days')->format('d/m/Y')) ?> s/d <?= h($tanggalCekObj->format('d/m/Y')) ?>)</option>
                    <option value="45" <?= ($intervalAktif === 45 && $intervalCustom === '') ? 'selected' : '' ?>>45 Hari (Tgl <?= h($tanggalCekObj->modify('-45 days')->format('d/m/Y')) ?> s/d <?= h($tanggalCekObj->format('d/m/Y')) ?>)</option>
                    <option value="60" <?= ($intervalAktif === 60 && $intervalCustom === '') ? 'selected' : '' ?>>60 Hari (Tgl <?= h($tanggalCekObj->modify('-60 days')->format('d/m/Y')) ?> s/d <?= h($tanggalCekObj->format('d/m/Y')) ?>)</option>
                </select>
                <div class="rn-hint">Kosongkan jika memakai filter tanggal custom.</div>
            </div>

            <div class="rn-field">
                <label for="interval_custom">Custom Interval (Bebas Hari)</label>
                <input type="number" id="interval_custom" name="interval_custom" min="1" max="3650"
                       value="<?= h($intervalCustom) ?>"
                       placeholder="Contoh: 20, 31, 40...">
                <div class="rn-hint">
                    <?php if ($intervalAktif !== null): ?>
                        Menampilkan rentang <strong><?= $intervalAktif ?> hari</strong> (Tgl <strong><?= h($tanggalCekObj->modify('-' . $intervalAktif . ' days')->format('d/m/Y')) ?></strong> s/d <strong><?= h($tanggalCekObj->format('d/m/Y')) ?></strong>).
                    <?php else: ?>
                        Isi jumlah hari bebas lalu tekan Enter.
                    <?php endif; ?>
                </div>
            </div>

            <div class="rn-field">
                <label for="tgl_dari">Custom Dari Tanggal (Opsional)</label>
                <input type="date" id="tgl_dari" name="tgl_dari" value="<?= h($tglDariInput) ?>">
                <div class="rn-hint">Batas awal tanggal realisasi.</div>
            </div>

            <div class="rn-field">
                <label for="tgl_sampai">Custom Sampai Tanggal (Opsional)</label>
                <input type="date" id="tgl_sampai" name="tgl_sampai" value="<?= h($tglSampaiInput) ?>">
                <div class="rn-hint">Batas akhir tanggal realisasi.</div>
            </div>
        </div>

        <div class="rn-actions">
            <div style="font-size: 13px; color: var(--ggf-muted);">
                <?php if ($adaFilterDiisi): ?>
                    Ditemukan <strong><?= number_format($totalDitemukan, 0, ',', '.') ?> baris</strong>
                    (dari total <?= number_format($totalDataDatabase, 0, ',', '.') ?> baris di scope aktif).
                    <?php if (!$isKasbunLogin && $filterKasbun !== ''): ?>
                        · Kasbun: <strong><?= h($namaKasbunDipilih ?: $filterKasbun) ?></strong> (<?= count($lokasiKasbunFilter) ?> lokasi)
                    <?php endif; ?>
                <?php else: ?>
                    Pilih atau ketik kriteria mana saja (bebas), lalu tekan <strong>Enter</strong> atau klik <strong>Cari Data</strong>.
                <?php endif; ?>
            </div>
            <div class="rn-action-btns">
                <button type="submit" class="ggf-btn ggf-btn-primary">Cari Data</button>
                <?php if ($adaFilterDiisi && $totalDitemukan > 0): ?>
                    <a href="<?= h($urlExportExcel) ?>" class="ggf-btn ggf-btn-primary" style="background:#1b6b3a;">Download Excel (.xlsx)</a>
                <?php endif; ?>
                <a href="rencana.php" class="ggf-btn ggf-btn-outline">Reset</a>
            </div>
        </div>
    </form>
</section>

<?php if ($adaFilterDiisi): ?>
    <section class="rn-cards">
        <div class="rn-metric">
            <div class="rn-metric-label">Jumlah Baris Ditemukan</div>
            <div class="rn-metric-number"><?= number_format($totalDitemukan, 0, ',', '.') ?> baris</div>
        </div>
        <div class="rn-metric">
            <div class="rn-metric-label">Total Baris di Scope Aktif</div>
            <div class="rn-metric-number"><?= number_format($totalDataDatabase, 0, ',', '.') ?> baris</div>
        </div>
        <div class="rn-metric">
            <div class="rn-metric-label">Tanggal Cek &amp; Target Interval</div>
            <div class="rn-metric-number">
                <?= h($tanggalCekObj->format('d/m/Y')) ?>
                <?= $intervalAktif !== null ? '(' . $intervalAktif . ' Hari)' : '(Semua)' ?>
            </div>
        </div>
    </section>

    <section class="ggf-card">
        <div class="rn-table-headbar">
            <div style="font-size: 14px; font-weight: 700; color: var(--ggf-green-dark);">
                Hasil Pencarian Data Per Baris / TK (<?= number_format($totalDitemukan, 0, ',', '.') ?> baris)
            </div>
        </div>

        <div class="rn-table-wrap">
            <table class="rn-table">
                <thead>
                    <tr>
                        <th>No.</th>
                        <th>Wilayah</th>
                        <th>Lokasi</th>
                        <th>Status Tanaman</th>
                        <th>Deskripsi Aktivitas</th>
                        <th>TK / Bahan / Alat</th>
                        <th>Tanggal Realisasi</th>
                        <th>Kode Aktivitas</th>
                        <th>Target Interval</th>
                        <th>Sudah Berapa Hari<br><small>(s/d Tgl Cek)</small></th>
                        <th>Jadwal Ulang</th>
                        <th>Status Perencanaan</th>
                        <th>Detail</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($hasilData)): ?>
                    <tr>
                        <td colspan="13">
                            <div class="rn-empty">
                                <?php if (!$isKasbunLogin && $filterKasbun !== '' && empty($lokasiKasbunFilter)): ?>
                                    Kasbun <strong><?= h($namaKasbunDipilih ?: $filterKasbun) ?></strong> belum memiliki lokasi terpetakan di <code>kasbun_lokasi</code> maupun <code>user_lokasi</code>.
                                <?php else: ?>
                                    Tidak ditemukan data untuk kriteria tersebut. Coba ubah angka <strong>Target Interval</strong>, kosongkan interval, atau atur <strong>Custom Dari/Sampai Tanggal</strong>.
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($hasilData as $idx => $item): ?>
                        <tr>
                            <td><?= $idx + 1 ?></td>
                            <td><strong><?= h($item['wilayah'] ?: '-') ?></strong></td>
                            <td><strong><?= h($item['lokasi'] ?: '-') ?></strong></td>
                            <td><?= h($item['status_tanaman'] ?: '-') ?></td>
                            <td><?= h($item['deskripsi'] ?: '-') ?></td>
                            <td><?= h($item['resource_tk_fmt']) ?></td>
                            <td><strong><?= h($item['tgl_realisasi_fmt']) ?></strong></td>
                            <td class="rn-kode"><?= h($item['kode_aktivitas'] ?: '-') ?></td>
                            <td><strong><?= $intervalAktif !== null ? 'Rentang ' . $intervalAktif . ' Hari' : '-' ?></strong></td>
                            <td>
                                <?= $item['sudah_berapa_hari'] === null
                                    ? '-'
                                    : number_format($item['sudah_berapa_hari'], 0, ',', '.') . ' hari' ?>
                            </td>
                            <td><strong><?= h($item['jadwal_ulang']) ?></strong></td>
                            <td>
                                <span class="rn-status <?= h($item['kelas_badge']) ?>">
                                    <?= h($item['status_perencanaan']) ?>
                                </span>
                            </td>
                            <td>
                                <button type="button"
                                        class="rn-btn-detail"
                                        data-aktivitas="<?= h($item['deskripsi'] ?: '-') ?>"
                                        data-lokasi="<?= h($item['lokasi'] ?: '-') ?>"
                                        data-wilayah="<?= h($item['wilayah'] ?: '-') ?>"
                                        data-kode="<?= h($item['kode_aktivitas'] ?: '-') ?>"
                                        data-tanggal="<?= h($item['tgl_realisasi_fmt']) ?>"
                                        data-luas="<?= h($item['luas_fmt']) ?>"
                                        data-tk="<?= h($item['tk_baris_fmt']) ?>"
                                        data-resource="<?= h($item['resource_tk_fmt']) ?>"
                                        data-jadwal="<?= h($item['jadwal_ulang']) ?>">
                                    Detail
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>

<div class="rn-modal-backdrop" id="modalDetailBaris" role="dialog" aria-modal="true">
    <div class="rn-modal">
        <div class="rn-modal-head">
            <div>
                <h3 id="rnModalTitle">Rincian Baris Realisasi</h3>
                <p id="rnModalSub">Data tampil apa adanya per baris/kelompok tanpa digabung</p>
            </div>
            <button type="button" class="rn-modal-close" id="rnBtnClose">&times;</button>
        </div>
        <div class="rn-modal-body" id="rnModalBody"></div>
        <div class="rn-modal-foot">
            <button type="button" class="ggf-btn ggf-btn-primary" id="rnBtnCloseFoot">Tutup</button>
        </div>
    </div>
</div>

<script>
const masterLists = {
    wilayah:   <?= json_encode(array_values($daftarWilayah), JSON_UNESCAPED_UNICODE) ?>,
    lokasi:    <?= json_encode(array_values($daftarLokasi), JSON_UNESCAPED_UNICODE) ?>,
    aktivitas: <?= json_encode(array_values($daftarAktivitas), JSON_UNESCAPED_UNICODE) ?>,
    status:    <?= json_encode(array_values($daftarStatusTanaman), JSON_UNESCAPED_UNICODE) ?>,
    bahan:     <?= json_encode(array_values($daftarKodeBahan), JSON_UNESCAPED_UNICODE) ?>
};

const formEl = document.getElementById('formMonitoring');

document.querySelectorAll('input[data-ac]').forEach(input => {
    const key = input.getAttribute('data-ac');
    const listBox = document.getElementById('ac-' + key);
    const items = masterLists[key] || [];
    let activeIndex = -1;

    function renderDropdown(keyword) {
        const q = keyword.trim().toLowerCase();
        const filtered = q === ''
            ? items
            : items.filter(val => String(val).toLowerCase().includes(q));

        listBox.innerHTML = '';
        activeIndex = -1;

        if (filtered.length === 0) {
            const emptyDiv = document.createElement('div');
            emptyDiv.className = 'ac-empty';
            emptyDiv.textContent = 'Tidak ada di daftar (tekan Enter untuk cari kata ini)';
            listBox.appendChild(emptyDiv);
        } else {
            filtered.slice(0, 80).forEach(val => {
                const div = document.createElement('div');
                div.className = 'ac-item';
                div.textContent = val;
                div.addEventListener('mousedown', (e) => {
                    e.preventDefault();
                    input.value = val;
                    listBox.classList.remove('show');
                    formEl.submit();
                });
                listBox.appendChild(div);
            });
        }
        listBox.classList.add('show');
    }

    input.addEventListener('focus', () => renderDropdown(input.value));
    input.addEventListener('input', () => renderDropdown(input.value));

    input.addEventListener('keydown', (e) => {
        const options = listBox.querySelectorAll('.ac-item');
        if (e.key === 'ArrowDown' && options.length > 0) {
            e.preventDefault();
            activeIndex = (activeIndex + 1) % options.length;
            updateActive(options);
        } else if (e.key === 'ArrowUp' && options.length > 0) {
            e.preventDefault();
            activeIndex = (activeIndex - 1 + options.length) % options.length;
            updateActive(options);
        } else if (e.key === 'Enter') {
            if (activeIndex >= 0 && options[activeIndex]) {
                e.preventDefault();
                input.value = options[activeIndex].textContent;
            }
            listBox.classList.remove('show');
            formEl.submit();
        } else if (e.key === 'Escape') {
            listBox.classList.remove('show');
        }
    });

    function updateActive(options) {
        options.forEach((opt, i) => {
            opt.classList.toggle('active', i === activeIndex);
            if (i === activeIndex) {
                opt.scrollIntoView({ block: 'nearest' });
            }
        });
    }

    input.addEventListener('blur', () => {
        setTimeout(() => listBox.classList.remove('show'), 150);
    });
});

(function () {
    const modal = document.getElementById('modalDetailBaris');
    const titleEl = document.getElementById('rnModalTitle');
    const subEl = document.getElementById('rnModalSub');
    const bodyEl = document.getElementById('rnModalBody');

    function closeModal() { modal.classList.remove('is-open'); }
    document.getElementById('rnBtnClose').addEventListener('click', closeModal);
    document.getElementById('rnBtnCloseFoot').addEventListener('click', closeModal);
    modal.addEventListener('click', e => { if (e.target === modal) closeModal(); });

    document.querySelectorAll('.rn-btn-detail').forEach(btn => {
        btn.addEventListener('click', function () {
            const akt = this.dataset.aktivitas || '-';
            const lok = this.dataset.lokasi || '-';
            const wil = this.dataset.wilayah || '-';
            const kode = this.dataset.kode || '-';
            const tgl = this.dataset.tanggal || '-';
            const luas = this.dataset.luas || '-';
            const tk = this.dataset.tk || '-';
            const res = this.dataset.resource || '-';
            const jdw = this.dataset.jadwal || '-';

            titleEl.textContent = `${akt} — Lokasi ${lok}`;
            subEl.textContent = `Wilayah ${wil} · Kode Aktivitas: ${kode}`;
            bodyEl.innerHTML = `
                <table class="rn-table">
                    <thead>
                        <tr>
                            <th>Tanggal Realisasi</th>
                            <th>Luas Baris</th>
                            <th>TK Tercatat (Baris Ini)</th>
                            <th>Jadwal Ulang</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td><strong>${tgl}</strong></td>
                            <td>${luas === '-' ? '-' : luas + ' Ha'}</td>
                            <td><strong>${tk}</strong></td>
                            <td>${jdw}</td>
                        </tr>
                    </tbody>
                </table>
                <p style="margin:12px 0 0;font-size:12.5px;color:var(--ggf-muted);">
                    Rincian baris: <strong>${res}</strong> (ditampilkan terpisah per baris data, tidak dijumlahkan dengan baris/mandor lain).
                </p>
            `;
            modal.classList.add('is-open');
        });
    });
})();
</script>

<?php renderGgfFooter(); ?>