<?php
if (session_status() === PHP_SESSION_NONE) {
    @session_start();
}
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/hari_libur.php';

/**
 * Pengaturan logika forecast (bisa disesuaikan)
 */
const TOLERANSI_JEDA_HARI   = 3;
const BATAS_TERLAMBAT_HARI  = 180;
const JUMLAH_SIKLUS_PEDOMAN = 3;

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
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', "$tahun-$bulan-$hari");
        return $dt ?: null;
    }

    if (preg_match('/^(\d{4})[\/\-](\d{1,2})[\/\-](\d{1,2})/', $tanggal, $m)) {
        $tahun = $m[1];
        $bulan = str_pad($m[2], 2, '0', STR_PAD_LEFT);
        $hari  = str_pad($m[3], 2, '0', STR_PAD_LEFT);
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', "$tahun-$bulan-$hari");
        return $dt ?: null;
    }

    $ts = strtotime($tanggal);
    return $ts !== false ? new DateTimeImmutable(date('Y-m-d', $ts)) : null;
}

function parseAngkaAman($val): ?float {
    if ($val === null || $val === '') {
        return null;
    }
    if (is_int($val) || is_float($val)) {
        return (float) $val;
    }
    $str = trim((string) $val);
    if ($str === '' || $str === '-') {
        return null;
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
    return is_numeric($str) ? (float) $str : null;
}

function angkaID(float $angka, int $desimal = 2): string {
    $hasil = number_format($angka, $desimal, ',', '.');
    if ($desimal > 0) {
        $hasil = rtrim(rtrim($hasil, '0'), ',');
    }
    return $hasil;
}

function fcTableExists(PDO $pdo, string $table): bool {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_name = ?
    ");
    $stmt->execute([$table]);
    return (int) $stmt->fetchColumn() > 0;
}

function normLokasiFC(string $lok): string {
    return strtoupper(preg_replace('/\s+/', ' ', trim($lok)) ?? '');
}

function ambilDaftarKasbunFC(PDO $pdo): array {
    $hasKasbun = fcTableExists($pdo, 'kasbun');
    $hasUsers  = fcTableExists($pdo, 'users');
    $map = [];

    if ($hasKasbun) {
        $usersById = [];
        $usersByUsername = [];
        if ($hasUsers) {
            foreach ($pdo->query("SELECT id, username, nama_lengkap, role FROM users")->fetchAll(PDO::FETCH_ASSOC) as $ur) {
                $usersById[(int) $ur['id']] = $ur;
                $usersByUsername[strtolower(trim((string) $ur['username']))] = $ur;
            }
        }

        foreach ($pdo->query("SELECT id, kode_kasbun, nama_kasbun, user_id FROM kasbun ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) as $rk) {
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
        $stmtUK = $pdo->query("SELECT id, username, nama_lengkap FROM users WHERE LOWER(TRIM(role)) = 'kasbun' ORDER BY id ASC");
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

function ambilLokasiFilterKasbunFC(PDO $pdo, string $kasbunKey, array $daftarKasbun, ?string &$namaTerpilih = null): array {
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

    if ($kid > 0 && fcTableExists($pdo, 'kasbun_lokasi')) {
        $stmtLok = $pdo->prepare("SELECT lokasi FROM kasbun_lokasi WHERE kasbun_id = ? AND lokasi <> ''");
        $stmtLok->execute([$kid]);
        foreach ($stmtLok->fetchAll(PDO::FETCH_COLUMN) as $lok) {
            $nk = normLokasiFC((string) $lok);
            if ($nk !== '') $lokasiMap[$nk] = $nk;
        }
    }

    if ($uid > 0 && fcTableExists($pdo, 'user_lokasi')) {
        $stmtUL = $pdo->prepare("SELECT lokasi FROM user_lokasi WHERE user_id = ? AND lokasi <> ''");
        $stmtUL->execute([$uid]);
        foreach ($stmtUL->fetchAll(PDO::FETCH_COLUMN) as $lok) {
            $nk = normLokasiFC((string) $lok);
            if ($nk !== '') $lokasiMap[$nk] = $nk;
        }
    }

    if (empty($lokasiMap) && fcTableExists($pdo, 'user_lokasi') && fcTableExists($pdo, 'users')
        && preg_match('/^KASBUN_(\d+)$/', (string) $dipilihRow['kode_kasbun'], $m)) {
        $stmtU = $pdo->prepare("SELECT id FROM users WHERE LOWER(TRIM(username)) = ? LIMIT 1");
        $stmtU->execute(['kasbun' . $m[1]]);
        $uidFallback = (int) $stmtU->fetchColumn();
        if ($uidFallback > 0) {
            $stmtUL2 = $pdo->prepare("SELECT lokasi FROM user_lokasi WHERE user_id = ? AND lokasi <> ''");
            $stmtUL2->execute([$uidFallback]);
            foreach ($stmtUL2->fetchAll(PDO::FETCH_COLUMN) as $lok) {
                $nk = normLokasiFC((string) $lok);
                if ($nk !== '') $lokasiMap[$nk] = $nk;
            }
        }
    }

    return array_values($lokasiMap);
}

function medianAngka(array $angka): float {
    $angka = array_values($angka);
    sort($angka);
    $n = count($angka);
    if ($n === 0) {
        return 0.0;
    }
    $mid = intdiv($n, 2);
    return ($n % 2) ? (float) $angka[$mid] : ((float) $angka[$mid - 1] + (float) $angka[$mid]) / 2;
}

function jenisAktivitasStandar(string $deskripsi): string {
    foreach (AKTIVITAS_STANDAR as $kunci => $jenis) {
        if (stripos($deskripsi, (string) $kunci) !== false) {
            return $jenis;
        }
    }
    return '';
}

function statusMasukStandar(string $status): bool {
    foreach (STATUS_STANDAR as $kode) {
        if (stripos($status, $kode) !== false) {
            return true;
        }
    }
    return false;
}

function agregatStandar(array $baris): array {
    $out = [
        'weeding' => ['tk' => 0, 'luas' => 0.0, 'jadwal' => 0],
        'koret'   => ['tk' => 0, 'luas' => 0.0, 'jadwal' => 0],
    ];
    foreach ($baris as $b) {
        if (empty($b['masuk_std']) || !isset($out[$b['jenis_std']])) {
            continue;
        }
        $out[$b['jenis_std']]['tk']     += (int) $b['est_tk_total'];
        $out[$b['jenis_std']]['luas']   += (float) $b['est_luas'];
        $out[$b['jenis_std']]['jadwal'] += 1;
    }
    return $out;
}

function barisBanding(string $nama, int $tk, float $luas, int $jadwal, float $stdHari, int $hariKerja): array {
    $rata       = $hariKerja > 0 ? (int) ceil($tk / $hariKerja) : 0;
    $stdPeriode = $stdHari * $hariKerja;
    $persen     = ($stdHari > 0 && $jadwal > 0) ? ($rata / $stdHari * 100) : null;
    $selisih    = $rata - $stdHari;

    if ($jadwal === 0 || $stdHari <= 0 || $persen === null) {
        $kelas  = 'baru';
        $label  = 'Belum ada acuan';
        $persen = null;
    } elseif ($persen < 100 - TOLERANSI_STANDAR_PERSEN) {
        $kelas = 'kurang';
        $label = 'Di bawah acuan';
    } elseif ($persen > 100 + TOLERANSI_STANDAR_PERSEN) {
        $kelas = 'lebih';
        $label = 'Di atas acuan';
    } else {
        $kelas = 'sesuai';
        $label = 'Sesuai acuan';
    }

    return [
        'nama'        => $nama,
        'jadwal'      => $jadwal,
        'luas'        => $luas,
        'tk'          => $tk,
        'std_hari'    => $stdHari,
        'std_periode' => $stdPeriode,
        'rata'        => $rata,
        'selisih'     => $selisih,
        'persen'      => $persen,
        'kelas'       => $kelas,
        'label'       => $label,
    ];
}

function pecahEpisode(array $daftarTglObj, int $toleransi): array {
    if (empty($daftarTglObj)) {
        return [];
    }
    $episodes = [[$daftarTglObj[0]]];
    for ($i = 1, $n = count($daftarTglObj); $i < $n; $i++) {
        $prev = $daftarTglObj[$i - 1];
        $curr = $daftarTglObj[$i];
        $gap  = (int) $prev->diff($curr)->days;
        if ($gap <= $toleransi) {
            $episodes[count($episodes) - 1][] = $curr;
        } else {
            $episodes[] = [$curr];
        }
    }
    return $episodes;
}

function geserKeHariKerja(DateTimeImmutable $tgl, array $liburSet): DateTimeImmutable {
    $guard = 0;
    while (((int) $tgl->format('N') === 7 || isset($liburSet[$tgl->format('Y-m-d')])) && $guard < 365) {
        $tgl = $tgl->modify('+1 day');
        $guard++;
    }
    return $tgl;
}

function hitungSelesaiHariKerja(DateTimeImmutable $mulai, int $durasiHariKerja, array $liburSet): DateTimeImmutable {
    $d = $mulai;
    $sisa = max(1, $durasiHariKerja) - 1;
    $guard = 0;
    while ($sisa > 0 && $guard < 730) {
        $d = $d->modify('+1 day');
        if ((int) $d->format('N') !== 7 && !isset($liburSet[$d->format('Y-m-d')])) {
            $sisa--;
        }
        $guard++;
    }
    return $d;
}

function proyeksikanKelompok(
    string $key,
    array $item,
    int $siklusPakai,
    DateTimeImmutable $tglAcuanObj,
    DateTimeImmutable $tglBatasAkhirObj,
    array $liburMap
): ?array {
    ksort($item['tanggal_list']);
    $daftarTgl = array_values($item['tanggal_list']);
    $episodes = pecahEpisode($daftarTgl, TOLERANSI_JEDA_HARI);
    $jmlEp = count($episodes);
    if ($jmlEp === 0) {
        return null;
    }

    $epTerakhir      = $episodes[$jmlEp - 1];
    $tglMulaiHist    = $epTerakhir[0];
    $tglSelesaiHist  = $epTerakhir[count($epTerakhir) - 1];
    $jumlahHariKerja = count($epTerakhir);

    $durasiList = [];
    $tkList = [];
    $luasList = [];
    $luasAktifList = [];
    foreach ($episodes as $ep) {
        $tkEp = 0.0;
        $luasEp = 0.0;
        $luasAktifEp = 0.0;
        foreach ($ep as $dtEp) {
            foreach (($item['baris_per_tgl'][$dtEp->format('Y-m-d')] ?? []) as $b) {
                $tkEp += (float) $b['tk_angka'];
                $luasEp += (float) $b['luas_angka'];
                $luasAktifEp += (float) $b['luas_aktif_angka'];
            }
        }
        $durasiList[] = count($ep);
        $tkList[] = $tkEp;
        $luasList[] = $luasEp;
        $luasAktifList[] = $luasAktifEp;
    }

    $durasiPedoman = array_slice($durasiList, -JUMLAH_SIKLUS_PEDOMAN);
    $tkPedoman = array_values(array_filter(
        array_slice($tkList, -JUMLAH_SIKLUS_PEDOMAN),
        fn($v) => $v > 0
    ));

    $durasiForecast   = max(1, (int) round(medianAngka($durasiPedoman)));
    $perkiraanTotalTK = !empty($tkPedoman) ? (int) ceil(array_sum($tkPedoman) / count($tkPedoman)) : 0;
    $tkPerHari        = ($perkiraanTotalTK > 0) ? (int) ceil($perkiraanTotalTK / $durasiForecast) : 0;

    $rataPositif = function (array $daftar): float {
        $slice = array_values(array_filter(array_slice($daftar, -JUMLAH_SIKLUS_PEDOMAN), fn($v) => $v > 0));
        return !empty($slice) ? array_sum($slice) / count($slice) : 0.0;
    };
    $estLuasHasil = $rataPositif($luasList);
    $estLuasAktif = $rataPositif($luasAktifList);

    $jenisStd = jenisAktivitasStandar((string) $item['deskripsi']);
    $masukStd = $jenisStd !== '' && statusMasukStandar((string) $item['status_tanaman']);

    $rincianTanggalEpisode = [];
    foreach ($epTerakhir as $dtEp) {
        $kYmd = $dtEp->format('Y-m-d');
        $barisHari = $item['baris_per_tgl'][$kYmd] ?? [];
        if (empty($barisHari)) {
            $rincianTanggalEpisode[] = [
                'tanggal' => $dtEp->format('d/m/Y'),
                'hari'    => $dtEp->format('l'),
                'luas'    => '-',
                'tk'      => '-',
                'catatan' => '-',
            ];
            continue;
        }
        foreach ($barisHari as $b) {
            $rincianTanggalEpisode[] = [
                'tanggal' => $dtEp->format('d/m/Y'),
                'hari'    => $dtEp->format('l'),
                'luas'    => $b['luas'],
                'tk'      => $b['tk'],
                'catatan' => $b['catatan'],
            ];
        }
    }

    $histLabel = $jumlahHariKerja > 1
        ? $tglMulaiHist->format('d/m/Y') . ' – ' . $tglSelesaiHist->format('d/m/Y')
        : $tglMulaiHist->format('d/m/Y');

    $barisDasar = [
        'key'                   => $key,
        'id'                    => $item['id'],
        'durasi_hari'           => $durasiForecast,
        'wilayah'               => $item['wilayah'],
        'lokasi'                => $item['lokasi'],
        'status_tanaman'        => $item['status_tanaman'],
        'deskripsi'             => $item['deskripsi'],
        'kode_aktivitas'        => $item['kode_aktivitas'],
        'hist_periode'          => $histLabel,
        'hist_durasi'           => $jumlahHariKerja,
        'tgl_dasar_hist'        => $tglMulaiHist->format('d/m/Y'),
        'siklus_hari'           => $siklusPakai,
        'dasar_siklus'          => 'Siklus ' . $siklusPakai . ' hari dari tanggal mulai',
        'jumlah_siklus_histori' => $jmlEp,
        'est_luas'              => $estLuasHasil,
        'est_luas_aktif'        => $estLuasAktif,
        'jenis_std'             => $jenisStd,
        'masuk_std'             => $masukStd,
        'est_tk_total'          => $perkiraanTotalTK,
        'est_tk_harian'         => $tkPerHari,
        'rincian_tanggal'       => $rincianTanggalEpisode,
    ];

    $tglMulaiForecast   = geserKeHariKerja($tglMulaiHist->modify('+' . $siklusPakai . ' days'), $liburMap);
    $tglSelesaiForecast = hitungSelesaiHariKerja($tglMulaiForecast, $durasiForecast, $liburMap);

    if ($tglMulaiForecast < $tglAcuanObj) {
        $hariTerlambat = (int) $tglMulaiForecast->diff($tglAcuanObj)->days;
        if ($hariTerlambat > BATAS_TERLAMBAT_HARI) {
            return ['bucket' => 'tidak_aktif', 'terlambat' => null, 'mendatang' => []];
        }
        return [
            'bucket' => 'terlambat',
            'terlambat' => $barisDasar + [
                'tgl_mulai'      => $tglMulaiForecast->format('d/m/Y'),
                'tgl_selesai'    => $tglSelesaiForecast->format('d/m/Y'),
                'tgl_sort'       => $tglMulaiForecast->format('Y-m-d'),
                'selisih_hari'   => -$hariTerlambat,
                'status_jadwal'  => 'terlambat',
                'terlambat_hari' => $hariTerlambat,
                'putaran_ke'     => 1,
                'akumulasi_hari' => (int) $tglMulaiHist->diff($tglMulaiForecast)->days,
            ],
            'mendatang' => [],
        ];
    }

    $mendatang = [];
    $putaran = 1;
    while ($tglMulaiForecast <= $tglBatasAkhirObj && $putaran <= 20) {
        $selisihHari = (int) $tglAcuanObj->diff($tglMulaiForecast)->days;
        $mendatang[] = $barisDasar + [
            'tgl_mulai'      => $tglMulaiForecast->format('d/m/Y'),
            'tgl_selesai'    => $tglSelesaiForecast->format('d/m/Y'),
            'tgl_sort'       => $tglMulaiForecast->format('Y-m-d'),
            'selisih_hari'   => $selisihHari,
            'status_jadwal'  => $selisihHari === 0 ? 'hari_ini' : 'akan_datang',
            'terlambat_hari' => 0,
            'putaran_ke'     => $putaran,
            'akumulasi_hari' => (int) $tglMulaiHist->diff($tglMulaiForecast)->days,
        ];

        $putaran++;
        $tglMulaiForecast   = geserKeHariKerja($tglMulaiHist->modify('+' . ($putaran * $siklusPakai) . ' days'), $liburMap);
        $tglSelesaiForecast = hitungSelesaiHariKerja($tglMulaiForecast, $durasiForecast, $liburMap);
    }

    return ['bucket' => 'mendatang', 'terlambat' => null, 'mendatang' => $mendatang];
}

function downloadXlsxForecast(string $filename, array $rows): void {
    $tempFile = tempnam(sys_get_temp_dir(), 'xlsx_fc_');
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
            <sheet name="Pedoman Forecast" sheetId="1" r:id="rId1"/>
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
            <col min="5" max="5" width="32" customWidth="1"/>
            <col min="6" max="8" width="24" customWidth="1"/>
            <col min="9" max="12" width="18" customWidth="1"/>
            <col min="13" max="13" width="44" customWidth="1"/>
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

// =========================================================================
// 1. FILTER & PENGATURAN PEDOMAN
// =========================================================================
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

$aktLower = strtolower($filterAktivitas);
$aktivitasPunyaIptk = ($filterAktivitas === '' || strpos($aktLower, 'weeding') !== false || strpos($aktLower, 'koret') !== false);
$ambilIptk = function (string $kunci, float $awal): ?float {
    if (!array_key_exists($kunci, $_GET)) {
        return $awal;
    }
    $v = trim((string) $_GET[$kunci]);
    return $v === '' ? null : parseAngkaAman($v);
};
$iptkIn   = $aktivitasPunyaIptk ? $ambilIptk('iptk', IPTK_TK_PER_HA_HARI) : null;
$luasIn   = $aktivitasPunyaIptk ? $ambilIptk('luas_tanam', LUAS_TANAM_AWAL) : null;
$koretIn  = $aktivitasPunyaIptk ? $ambilIptk('tk_koret', TK_KORET_AWAL) : null;
$hkIn     = $aktivitasPunyaIptk ? $ambilIptk('hari_kerja', (float) HARI_KERJA_AWAL) : null;
$iptkAktif = $aktivitasPunyaIptk && $iptkIn !== null && $iptkIn > 0 && $iptkIn <= 5 && $luasIn !== null && $luasIn > 0;

$tampilIptk  = $aktivitasPunyaIptk ? (array_key_exists('iptk', $_GET) ? trim((string) $_GET['iptk']) : angkaID(IPTK_TK_PER_HA_HARI, 3)) : '';
$tampilLuas  = $aktivitasPunyaIptk ? (array_key_exists('luas_tanam', $_GET) ? trim((string) $_GET['luas_tanam']) : angkaID(LUAS_TANAM_AWAL, 2)) : '';
$tampilKoret = $aktivitasPunyaIptk ? (array_key_exists('tk_koret', $_GET) ? trim((string) $_GET['tk_koret']) : angkaID(TK_KORET_AWAL, 1)) : '';
$tampilHK    = $aktivitasPunyaIptk ? (array_key_exists('hari_kerja', $_GET) ? trim((string) $_GET['hari_kerja']) : (string) HARI_KERJA_AWAL) : '';

$iptkInput      = $iptkAktif ? (float) $iptkIn : 0.0;
$luasTanam      = $iptkAktif ? (float) $luasIn : 0.0;
$tkKoretHari    = $iptkAktif ? max(0.0, (float) ($koretIn ?? 0.0)) : 0.0;
$hariKerjaBulan = (int) ($hkIn ?? HARI_KERJA_AWAL);
if ($hariKerjaBulan < 1 || $hariKerjaBulan > 31) {
    $hariKerjaBulan = HARI_KERJA_AWAL;
}
$isExportExcel = (isset($_GET['export']) && $_GET['export'] === 'xlsx');

if (!in_array($rentangKeDepan, [14, 30, 60, 90], true)) {
    $rentangKeDepan = 30;
}
if (!in_array($siklusHari, [30, 45, 60], true)) {
    $siklusHari = 30;
}

$tglAcuanObj = parseTanggalAman($tglAcuanInput) ?? new DateTimeImmutable('today');
$tglAcuanInput = $tglAcuanObj->format('Y-m-d');
$tglBatasAkhirObj = $tglAcuanObj->modify('+' . $rentangKeDepan . ' days');

$stdHariTotal     = round($iptkInput * $luasTanam, 2);
$stdHariKoret     = round($tkKoretHari, 2);
$stdHariWeeding   = max(0.0, round($stdHariTotal - $stdHariKoret, 2));
$hariKerjaRentang = max(1, (int) round($hariKerjaBulan * $rentangKeDepan / 30));

$kolomAct = $pdo->query("SHOW COLUMNS FROM activities")->fetchAll(PDO::FETCH_COLUMN);
$kolomSap = $pdo->query("SHOW COLUMNS FROM sap_records")->fetchAll(PDO::FETCH_COLUMN);

$punyaTglSap    = in_array('tanggal_realisasi', $kolomSap, true);
$colKodeBahan   = in_array('kode_bahan', $kolomSap, true) ? 'sr.kode_bahan' : 'NULL';
$colDescBahan   = in_array('deskripsi_bahan', $kolomSap, true) ? 'sr.deskripsi_bahan' : 'NULL';
$colLuasHasil   = 'NULL';
foreach (['luas_hasil', 'hasil_luas', 'luas_hsl'] as $kandidatLuas) {
    if (in_array($kandidatLuas, $kolomSap, true)) {
        $colLuasHasil = 'sr.' . $kandidatLuas;
        break;
    }
}
$colLuasAktif = in_array('luas_aktif', $kolomSap, true) ? 'sr.luas_aktif' : 'NULL';
if ($colLuasHasil === 'NULL' && $colLuasAktif !== 'NULL') {
    $colLuasHasil = $colLuasAktif;
}
$colQtyResource = in_array('resource_qty', $kolomSap, true) ? 'sr.resource_qty' : (in_array('resource_bahan_alat', $kolomSap, true) ? 'sr.resource_bahan_alat' : (in_array('qty_resource', $kolomSap, true) ? 'sr.qty_resource' : 'NULL'));
$colUomResource = in_array('resource_uom', $kolomSap, true) ? 'sr.resource_uom' : (in_array('resource_bahan_alat_uom', $kolomSap, true) ? 'sr.resource_bahan_alat_uom' : (in_array('uom', $kolomSap, true) ? 'sr.uom' : 'NULL'));
$colSapId       = in_array('id', $kolomSap, true) ? 'sr.id' : 'NULL';
$colGrp03Act    = in_array('grp_lvl_03', $kolomAct, true) ? 'a.grp_lvl_03' : 'NULL';
$colGrp04Act    = in_array('grp_lvl_04', $kolomAct, true) ? 'a.grp_lvl_04' : 'NULL';

$userLogin      = $_SESSION['user_login'] ?? [];
$roleUser       = strtolower(trim((string) (is_array($userLogin) ? ($userLogin['role'] ?? '') : '')));
$isKasbunLogin  = ($roleUser === 'kasbun');

$daftarKasbun = !$isKasbunLogin ? ambilDaftarKasbunFC($pdo) : [];
$namaKasbunDipilih = '';
$lokasiKasbunFilter = (!$isKasbunLogin && $filterKasbun !== '')
    ? ambilLokasiFilterKasbunFC($pdo, $filterKasbun, $daftarKasbun, $namaKasbunDipilih)
    : [];

$daftarWilayah       = $pdo->query("SELECT DISTINCT wilayah FROM activities WHERE wilayah IS NOT NULL AND wilayah <> '' ORDER BY wilayah")->fetchAll(PDO::FETCH_COLUMN);
$daftarLokasi        = $pdo->query("SELECT DISTINCT lokasi FROM activities WHERE lokasi IS NOT NULL AND lokasi <> '' ORDER BY lokasi")->fetchAll(PDO::FETCH_COLUMN);
$daftarAktivitas     = $pdo->query("SELECT DISTINCT deskripsi FROM activities WHERE deskripsi IS NOT NULL AND deskripsi <> '' ORDER BY deskripsi")->fetchAll(PDO::FETCH_COLUMN);
$daftarStatusTanaman = $pdo->query("SELECT DISTINCT status_tanaman FROM activities WHERE status_tanaman IS NOT NULL AND status_tanaman <> '' ORDER BY status_tanaman")->fetchAll(PDO::FETCH_COLUMN);

$tampilkanHasil = (
    $filterWilayah !== '' ||
    $filterKasbun !== '' ||
    $filterLokasi !== '' ||
    $filterAktivitas !== '' ||
    $filterStatus !== '' ||
    isset($_GET['hitung']) ||
    $isExportExcel
);

$daftarForecast   = [];
$daftarTerlambat  = [];
$dataSimulasiAwal = [];
$jumlahTidakAktif = 0;

if ($tampilkanHasil) {
    $liburMap = array_fill_keys(array_keys(daftarHariLibur()), true);
    $orderSap = in_array('id', $kolomSap, true) ? ', sr.id ASC' : '';
    $tglExpr  = $punyaTglSap
        ? "COALESCE(NULLIF(TRIM(CAST(sr.tanggal_realisasi AS CHAR)), ''), NULLIF(TRIM(CAST(sr.tanggal_realisasi AS CHAR)), '0000-00-00'), a.tanggal_realisasi)"
        : "a.tanggal_realisasi";

    $sql = "
        SELECT
            a.id,
            {$colSapId} AS sap_id,
            TRIM(a.wilayah) AS wilayah,
            TRIM(a.lokasi) AS lokasi,
            TRIM(a.status_tanaman) AS status_tanaman,
            TRIM(a.deskripsi) AS deskripsi,
            a.kode_aktivitas,
            {$tglExpr} AS tanggal_realisasi,
            {$colKodeBahan} AS kode_bahan,
            {$colDescBahan} AS deskripsi_bahan,
            {$colLuasHasil} AS luas_hasil_val,
            {$colLuasAktif} AS luas_aktif_val,
            {$colQtyResource} AS qty_val,
            {$colUomResource} AS uom_val,
            {$colGrp03Act} AS grp_lvl_03,
            {$colGrp04Act} AS grp_lvl_04
        FROM activities a
        LEFT JOIN sap_records sr ON sr.activity_id = a.id
        ORDER BY a.wilayah, a.lokasi, a.deskripsi, tanggal_realisasi ASC, a.id ASC{$orderSap}
    ";

    $semuaBaris = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $kelompok = [];

    $lokasiUserRaw  = is_array($userLogin) ? ($userLogin['lokasi'] ?? []) : [];
    $lokasiUserList = [];

    if (is_string($lokasiUserRaw) && trim($lokasiUserRaw) !== '') {
        $lokasiUserList = [normLokasiFC($lokasiUserRaw)];
    } elseif (is_array($lokasiUserRaw)) {
        foreach ($lokasiUserRaw as $lok) {
            $lokBersih = normLokasiFC((string) $lok);
            if ($lokBersih !== '') {
                $lokasiUserList[] = $lokBersih;
            }
        }
    }

    foreach ($semuaBaris as $row) {
        $lokasiBarisNorm = normLokasiFC((string) ($row['lokasi'] ?? ''));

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
            $cocokWil = (
                stripos((string)$row['wilayah'], $filterWilayah) !== false ||
                stripos((string)($row['grp_lvl_03'] ?? ''), $filterWilayah) !== false ||
                stripos((string)($row['grp_lvl_04'] ?? ''), $filterWilayah) !== false
            );
            if (!$cocokWil) continue;
        }
        if ($filterLokasi !== '' && stripos((string)$row['lokasi'], $filterLokasi) === false) continue;
        if ($filterAktivitas !== '' && stripos((string)$row['deskripsi'], $filterAktivitas) === false) continue;
        if ($filterStatus !== '' && stripos((string)$row['status_tanaman'], $filterStatus) === false) continue;

        $tglObj = parseTanggalAman($row['tanggal_realisasi']);
        if (!$tglObj || $tglObj > $tglAcuanObj) continue;

        $key = implode('|', [
            trim((string)$row['wilayah']),
            trim((string)$row['lokasi']),
            trim((string)$row['kode_aktivitas']),
            trim((string)$row['deskripsi'])
        ]);

        if (!isset($kelompok[$key])) {
            $kelompok[$key] = [
                'id'             => (int)$row['id'],
                'wilayah'        => $row['wilayah'],
                'lokasi'         => $row['lokasi'],
                'status_tanaman' => $row['status_tanaman'],
                'status_tgl'     => $tglObj,
                'deskripsi'      => $row['deskripsi'],
                'kode_aktivitas' => $row['kode_aktivitas'],
                'tanggal_list'   => [],
                'baris_per_tgl'  => [],
            ];
        }

        if ($tglObj >= $kelompok[$key]['status_tgl'] && trim((string)$row['status_tanaman']) !== '') {
            $kelompok[$key]['status_tanaman'] = $row['status_tanaman'];
            $kelompok[$key]['status_tgl']     = $tglObj;
        }

        $tglYmd = $tglObj->format('Y-m-d');
        $kelompok[$key]['tanggal_list'][$tglYmd] = $tglObj;

        $luasVal      = parseAngkaAman($row['luas_hasil_val']);
        $luasAktifVal = parseAngkaAman($row['luas_aktif_val']);
        $kodeBahan    = strtoupper(trim((string)($row['kode_bahan'] ?? '')));
        $uomVal       = strtoupper(trim((string)($row['uom_val'] ?? '')));
        $descBahan    = strtolower(trim((string)($row['deskripsi_bahan'] ?? '')));
        $qtyVal       = parseAngkaAman($row['qty_val']);

        $isBarisTK = ($kodeBahan === 'TK' || $uomVal === 'PRS' || strpos($descBahan, 'tenaga kerja') !== false);

        $kelompok[$key]['baris_per_tgl'][$tglYmd][] = [
            'luas'             => ($luasVal !== null && $luasVal > 0) ? angkaID($luasVal) . ' Ha' : '-',
            'luas_angka'       => ($isBarisTK && $luasVal !== null && $luasVal > 0) ? $luasVal : 0.0,
            'luas_aktif_angka' => ($isBarisTK && $luasAktifVal !== null && $luasAktifVal > 0) ? $luasAktifVal : 0.0,
            'tk'               => ($isBarisTK && $qtyVal !== null && $qtyVal > 0) ? angkaID($qtyVal, 1) . ' ' . ($uomVal !== '' ? $uomVal : 'PRS') : '-',
            'tk_angka'         => ($isBarisTK && $qtyVal !== null && $qtyVal > 0) ? $qtyVal : 0.0,
            'catatan'          => trim(((string)($row['kode_bahan'] ?? '')) . ' ' . ((string)($row['deskripsi_bahan'] ?? ''))) ?: 'Baris Realisasi',
        ];
    }

    foreach ($kelompok as $key => $item) {
        $hasil = proyeksikanKelompok($key, $item, $siklusHari, $tglAcuanObj, $tglBatasAkhirObj, $liburMap);
        if ($hasil === null) {
            continue;
        }
        if ($hasil['bucket'] === 'tidak_aktif') {
            $jumlahTidakAktif++;
            continue;
        }
        if ($hasil['bucket'] === 'terlambat' && $hasil['terlambat'] !== null) {
            $t = $hasil['terlambat'];
            $daftarTerlambat[] = $t;
            $dataSimulasiAwal[] = [
                'on'        => false,
                'bucket'    => 'terlambat',
                'lokasi'    => (string) $t['lokasi'],
                'wilayah'   => (string) $t['wilayah'],
                'aktivitas' => (string) $t['deskripsi'],
                'status'    => (string) $t['status_tanaman'],
                'jenis'     => (string) $t['jenis_std'],
                'std'       => (bool) $t['masuk_std'],
                'mulai'     => (string) $t['tgl_sort'],
                'durasi'    => (int) $t['durasi_hari'],
                'luas'      => round((float) $t['est_luas'], 2),
                'tk'        => (int) $t['est_tk_total'],
                'telat'     => (int) $t['terlambat_hari'],
            ];
            continue;
        }
        foreach ($hasil['mendatang'] as $m) {
            $daftarForecast[] = $m;
            $dataSimulasiAwal[] = [
                'on'        => true,
                'bucket'    => 'mendatang',
                'lokasi'    => (string) $m['lokasi'],
                'wilayah'   => (string) $m['wilayah'],
                'aktivitas' => (string) $m['deskripsi'],
                'status'    => (string) $m['status_tanaman'],
                'jenis'     => (string) $m['jenis_std'],
                'std'       => (bool) $m['masuk_std'],
                'mulai'     => (string) $m['tgl_sort'],
                'durasi'    => (int) $m['durasi_hari'],
                'luas'      => round((float) $m['est_luas'], 2),
                'tk'        => (int) $m['est_tk_total'],
                'telat'     => 0,
            ];
        }
    }

    $urutJadwal = function ($a, $b) {
        $cmpTgl = strcmp($a['tgl_sort'], $b['tgl_sort']);
        if ($cmpTgl !== 0) return $cmpTgl;
        $cmpLok = strnatcasecmp((string)$a['lokasi'], (string)$b['lokasi']);
        if ($cmpLok !== 0) return $cmpLok;
        return strcmp((string)$a['wilayah'], (string)$b['wilayah']);
    };
    usort($daftarForecast, $urutJadwal);
    usort($daftarTerlambat, $urutJadwal);
}

$totalJadwalMendatang = count($daftarForecast);
$totalHariKerjaSemua  = array_sum(array_column($daftarForecast, 'durasi_hari'));
$totalKebutuhanTK     = array_sum(array_column($daftarForecast, 'est_tk_total'));
$jumlahTerlambat      = count($daftarTerlambat);

$kunciUnik = [];
$totalLuasMendatang = 0.0;
$totalLuasAktifMendatang = 0.0;
foreach ($daftarForecast as $fr) {
    $kunciUnik[$fr['key']] = true;
    $totalLuasMendatang      += (float) $fr['est_luas'];
    $totalLuasAktifMendatang += (float) $fr['est_luas_aktif'];
}
$totalLokasiUnik = count($kunciUnik);

$agMendatang = agregatStandar($daftarForecast);
$agTerlambat = agregatStandar($daftarTerlambat);
$tabelBanding = [
    barisBanding('Weeding manual', $agMendatang['weeding']['tk'], $agMendatang['weeding']['luas'], $agMendatang['weeding']['jadwal'], $stdHariWeeding, $hariKerjaRentang),
    barisBanding('Koret', $agMendatang['koret']['tk'], $agMendatang['koret']['luas'], $agMendatang['koret']['jadwal'], $stdHariKoret, $hariKerjaRentang),
    barisBanding('Weeding + Koret',
        $agMendatang['weeding']['tk'] + $agMendatang['koret']['tk'],
        $agMendatang['weeding']['luas'] + $agMendatang['koret']['luas'],
        $agMendatang['weeding']['jadwal'] + $agMendatang['koret']['jadwal'],
        $stdHariTotal, $hariKerjaRentang),
];
$bandingTermasukTerlambat = $agTerlambat['weeding']['jadwal'] > 0
    ? barisBanding('Weeding manual + terlambat',
        $agMendatang['weeding']['tk'] + $agTerlambat['weeding']['tk'],
        $agMendatang['weeding']['luas'] + $agTerlambat['weeding']['luas'],
        $agMendatang['weeding']['jadwal'] + $agTerlambat['weeding']['jadwal'],
        $stdHariWeeding, $hariKerjaRentang)
    : null;
$bandingWeeding = $tabelBanding[0];

$adaStandarAktivitas = ($agMendatang['weeding']['jadwal'] + $agMendatang['koret']['jadwal']) > 0;
$rataHistLain        = $hariKerjaRentang > 0 ? (int) ceil($totalKebutuhanTK / $hariKerjaRentang) : 0;
$sumberAcuanLain     = $targetTkHariVal > 0 ? 'Target' : 'Histori';
$acuanHariLain       = $targetTkHariVal > 0 ? $targetTkHariVal : (float) $rataHistLain;
$barisLain           = (!$adaStandarAktivitas && $totalJadwalMendatang > 0)
    ? barisBanding(
        $filterAktivitas !== '' ? $filterAktivitas : 'Aktivitas terpilih',
        (int) $totalKebutuhanTK,
        (float) $totalLuasMendatang,
        (int) $totalJadwalMendatang,
        $acuanHariLain,
        $hariKerjaRentang
    )
    : null;

function labelMulaiDalam(array $item): string {
    if ($item['status_jadwal'] === 'terlambat') {
        return 'Terlambat ' . $item['terlambat_hari'] . ' hari';
    }
    return $item['selisih_hari'] === 0 ? 'Hari Ini' : $item['selisih_hari'] . ' hari lagi';
}

function formatSelisihHari(float $selisih): string {
    $sign = $selisih > 0 ? '+' : '';
    return $sign . angkaID($selisih, 1) . ' TK/hr';
}

if ($isExportExcel) {
    $wilSlug = $filterWilayah !== '' ? preg_replace('/[^A-Za-z0-9_-]/', '', $filterWilayah) : 'Semua';
    $namaFile = 'Pedoman_Forecast_' . $wilSlug . '_' . $rentangKeDepan . 'Hari_' . $tglAcuanObj->format('Ymd') . '.xlsx';

    $excelRows = [
        ['style' => 2, 'cells' => ['PEDOMAN JADWAL AKTIVITAS DARI HISTORI (' . $rentangKeDepan . ' HARI KE DEPAN)']],
        ['style' => 0, 'cells' => [
            'Periode: ' . $tglAcuanObj->format('d/m/Y') . ' s/d ' . $tglBatasAkhirObj->format('d/m/Y'),
            'Kasbun: ' . ($namaKasbunDipilih ?: ($filterKasbun ?: 'Semua')),
            'Siklus standar: ' . $siklusHari . ' hari',
            'Total Baris: ' . $totalJadwalMendatang,
            'Terlambat: ' . $jumlahTerlambat,
            'Est. Total TK: ' . $totalKebutuhanTK . ' PRS'
        ]],
        ['style' => 0, 'cells' => !$iptkAktif ? [] : [
            'Pedoman IPTK: ' . angkaID($iptkInput, 2) . ' TK/Ha/hari x ' . angkaID($luasTanam, 0) . ' Ha = ' . angkaID($stdHariTotal, 1) . ' TK/hari; Koret ' . angkaID($stdHariKoret, 1) . '; Weeding ' . angkaID($stdHariWeeding, 1) . ' TK/hari',
            'Weeding: ' . $bandingWeeding['tk'] . ' TK / ' . $hariKerjaRentang . ' hari kerja = ' . $bandingWeeding['rata'] . ' TK/hari (' . $bandingWeeding['label'] . ')',
        ]],
        ['style' => 0, 'cells' => []],
        ['style' => 1, 'cells' => [
            'No.', 'Wilayah', 'Lokasi', 'Status', 'Aktivitas', 'Histori Terakhir',
            'Durasi', 'Perkiraan Berikutnya', 'Status Jadwal', 'Luas Aktif (Ha)',
            'Luas Hasil (Ha)', 'Est. TK (PRS)', 'Dasar Siklus'
        ]]
    ];

    foreach ($daftarForecast as $idx => $item) {
        $jadwalBerikutnya = $item['durasi_hari'] > 1
            ? $item['tgl_mulai'] . ' – ' . $item['tgl_selesai']
            : $item['tgl_mulai'];

        $excelRows[] = [
            'style' => 3,
            'cells' => [
                $idx + 1,
                (string)($item['wilayah'] ?: '-'),
                (string)($item['lokasi'] ?: '-'),
                (string)($item['status_tanaman'] ?: '-'),
                (string)($item['deskripsi'] ?: '-'),
                $item['hist_periode'],
                $item['durasi_hari'] . ' hari',
                $jadwalBerikutnya . ' (Siklus #' . $item['putaran_ke'] . ')',
                labelMulaiDalam($item),
                round($item['est_luas_aktif'], 2),
                round($item['est_luas'], 2),
                $item['est_tk_total'],
                $item['dasar_siklus']
            ]
        ];
    }

    downloadXlsxForecast($namaFile, $excelRows);
}

$queryExcel = $_GET;
$queryExcel['hitung'] = '1';
$queryExcel['export'] = 'xlsx';
$urlExportExcel = 'forecast.php?' . http_build_query($queryExcel);

renderGgfHeader(
    'Pedoman Jadwal (Forecast)',
    'Perkiraan jadwal pengerjaan berikutnya berdasarkan pola histori tiap lokasi',
    'forecast'
);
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
@media (max-width: 560px) {
    .fc-filter-grid, .fc-metrics { grid-template-columns: 1fr; }
    .fc-actions .ggf-btn { flex: 1 1 auto; text-align: center; }
}
</style>

<section class="ggf-card">
    <form method="get" id="formForecast" autocomplete="off">
        <input type="hidden" name="hitung" value="1">
        <div class="fc-filter-grid">
            <div class="fc-field">
                <label for="wilayah">1. Wilayah</label>
                <input type="text" id="wilayah" name="wilayah" value="<?= h($filterWilayah) ?>" placeholder="Semua wilayah..." data-ac="wilayah">
                <div class="ac-list" id="ac-wilayah"></div>
            </div>
            <?php if (!$isKasbunLogin && !empty($daftarKasbun)): ?>
            <div class="fc-field">
                <label for="kasbun">Kasbun</label>
                <select id="kasbun" name="kasbun">
                    <option value="">Semua Kasbun</option>
                    <?php foreach ($daftarKasbun as $kb): ?>
                        <option value="<?= h($kb['key']) ?>" <?= $filterKasbun === $kb['key'] ? 'selected' : '' ?>>
                            <?= h($kb['nama_tampil']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <div class="fc-hint">Filter lokasi sesuai Kasbun terpilih.</div>
            </div>
            <?php endif; ?>
            <div class="fc-field">
                <label for="lokasi">2. Lokasi / Blok</label>
                <input type="text" id="lokasi" name="lokasi" value="<?= h($filterLokasi) ?>" placeholder="Semua lokasi..." data-ac="lokasi">
                <div class="ac-list" id="ac-lokasi"></div>
            </div>
            <div class="fc-field">
                <label for="jenis_aktivitas">3. Aktivitas</label>
                <input type="text" id="jenis_aktivitas" name="jenis_aktivitas" value="<?= h($filterAktivitas) ?>" placeholder="Semua aktivitas..." data-ac="aktivitas">
                <div class="ac-list" id="ac-aktivitas"></div>
            </div>
            <div class="fc-field">
                <label for="status_tanaman">4. Status Tanaman</label>
                <input type="text" id="status_tanaman" name="status_tanaman" value="<?= h($filterStatus) ?>" placeholder="Semua status..." data-ac="status">
                <div class="ac-list" id="ac-status"></div>
            </div>
            <div class="fc-field">
                <label for="tgl_acuan">5. Tanggal Acuan</label>
                <input type="date" id="tgl_acuan" name="tgl_acuan" value="<?= h($tglAcuanInput) ?>" onchange="this.form.submit()">
            </div>
            <div class="fc-field">
                <label for="rentang">6. Rentang Hari Ke Depan</label>
                <select id="rentang" name="rentang" onchange="this.form.submit()">
                    <option value="14" <?= $rentangKeDepan === 14 ? 'selected' : '' ?>>14 Hari Ke Depan (2 Minggu)</option>
                    <option value="30" <?= $rentangKeDepan === 30 ? 'selected' : '' ?>>30 Hari Ke Depan (1 Bulan)</option>
                    <option value="60" <?= $rentangKeDepan === 60 ? 'selected' : '' ?>>60 Hari Ke Depan</option>
                    <option value="90" <?= $rentangKeDepan === 90 ? 'selected' : '' ?>>90 Hari Ke Depan</option>
                </select>
            </div>
            <div class="fc-field">
                <label for="siklus">7. Siklus Standar</label>
                <select id="siklus" name="siklus" onchange="this.form.submit()">
                    <option value="30" <?= $siklusHari === 30 ? 'selected' : '' ?>>Tiap 30 Hari</option>
                    <option value="45" <?= $siklusHari === 45 ? 'selected' : '' ?>>Tiap 45 Hari</option>
                    <option value="60" <?= $siklusHari === 60 ? 'selected' : '' ?>>Tiap 60 Hari</option>
                </select>
            </div>
        </div>

        <div class="fc-iptk-group" id="grupIptk" <?= $aktivitasPunyaIptk ? '' : 'hidden' ?>>
            <div class="fc-iptk-head">
                <div><strong>Pedoman IPTK</strong> <span class="fc-iptk-opsi">(opsional, hanya untuk Weeding &amp; Koret)</span></div>
                <button type="button" class="ggf-btn ggf-btn-outline" id="btnKosongIptk">Kosongkan</button>
            </div>
            <div class="fc-filter-grid">
                <div class="fc-field">
                    <label for="luas_tanam">Luas Tanaman (Ha)</label>
                    <input type="text" inputmode="decimal" id="luas_tanam" name="luas_tanam" value="<?= h($tampilLuas) ?>" placeholder="kosong" onchange="this.form.submit()">
                </div>
                <div class="fc-field">
                    <label for="iptk">IPTK (TK/Ha/hari)</label>
                    <input type="text" inputmode="decimal" id="iptk" name="iptk" value="<?= h($tampilIptk) ?>" placeholder="kosong" onchange="this.form.submit()">
                </div>
                <div class="fc-field">
                    <label for="tk_koret">TK Koret per Hari</label>
                    <input type="text" inputmode="decimal" id="tk_koret" name="tk_koret" value="<?= h($tampilKoret) ?>" placeholder="kosong" onchange="this.form.submit()">
                </div>
                <div class="fc-field">
                    <label for="hari_kerja">Hari Kerja per Bulan</label>
                    <input type="text" inputmode="numeric" id="hari_kerja" name="hari_kerja" value="<?= h($tampilHK) ?>" placeholder="kosong" onchange="this.form.submit()">
                </div>
            </div>
            <div class="fc-hint" style="margin-top:8px;">
                <?php if ($iptkAktif): ?>
                    <?= h(angkaID($iptkInput, 3)) ?> &times; <?= h(angkaID($luasTanam, 0)) ?> Ha = <?= h(angkaID($stdHariTotal, 1)) ?> TK/hari, dikurangi Koret <?= h(angkaID($stdHariKoret, 1)) ?> = <strong><?= h(angkaID($stdHariWeeding, 1)) ?> TK/hari Weeding manual</strong>.
                <?php else: ?>
                    Dikosongkan: halaman hanya menampilkan jadwal, luas, dan kebutuhan TK tanpa perbandingan IPTK.
                <?php endif; ?>
            </div>
        </div>

        <div class="fc-iptk-group" id="grupTargetLain" <?= $aktivitasPunyaIptk ? 'hidden' : '' ?>>
            <div class="fc-iptk-head">
                <div><strong>Acuan Aktivitas (Mode Target / Baseline Histori)</strong> <span class="fc-iptk-opsi">(kosongkan untuk memakai rata-rata histori)</span></div>
            </div>
            <div class="fc-filter-grid">
                <div class="fc-field">
                    <label for="target_tk_hari">Target TK / Hari Kerja</label>
                    <input type="text" inputmode="decimal" id="target_tk_hari" name="target_tk_hari" value="<?= h($targetTkHariIn) ?>" placeholder="otomatis dari histori" onchange="this.form.submit()">
                </div>
            </div>
        </div>

        <div class="fc-actions">
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                <button type="submit" class="ggf-btn ggf-btn-primary">Tampilkan Pedoman</button>
                <a href="forecast.php" class="ggf-btn ggf-btn-outline">Reset</a>
                <?php if (!$isKasbunLogin && $filterKasbun !== ''): ?>
                    <span class="fc-hint" style="margin:0;">Kasbun: <strong><?= h($namaKasbunDipilih ?: $filterKasbun) ?></strong> (<?= count($lokasiKasbunFilter) ?> lokasi)</span>
                <?php endif; ?>
            </div>
            <?php if ($tampilkanHasil && $totalJadwalMendatang > 0): ?>
                <a href="<?= h($urlExportExcel) ?>" class="ggf-btn ggf-btn-primary" style="background:#1b6b3a;">Unduh Excel (.xlsx)</a>
            <?php endif; ?>
        </div>
    </form>
</section>

<?php if ($tampilkanHasil): ?>
    <section class="fc-metrics">
        <div class="fc-metric">
            <div class="fc-metric-label">Lokasi / Blok Unik</div>
            <div class="fc-metric-val"><?= number_format($totalLokasiUnik, 0, ',', '.') ?> <small style="font-size:12.5px;font-weight:600;color:var(--ggf-muted);">lokasi</small></div>
            <div class="fc-metric-sub"><?= number_format($totalJadwalMendatang, 0, ',', '.') ?> jadwal · <?= number_format($totalHariKerjaSemua, 0, ',', '.') ?> hari kerja</div>
        </div>
        <div class="fc-metric <?= $jumlahTerlambat > 0 ? 'late' : '' ?>">
            <div class="fc-metric-label">Jadwal Terlambat</div>
            <div class="fc-metric-val"><?= number_format($jumlahTerlambat, 0, ',', '.') ?> <small style="font-size:12.5px;font-weight:600;color:var(--ggf-muted);">jadwal</small></div>
            <div class="fc-metric-sub">
                <?php if ($jumlahTerlambat > 0): ?>
                    Dipisah di tabel tersendiri · <a href="#fcTerlambat" style="color:inherit;text-decoration:underline;">lihat</a>
                <?php else: ?>
                    Belum ada realisasi sejak jadwal seharusnya
                <?php endif; ?>
            </div>
        </div>
        <div class="fc-metric">
            <div class="fc-metric-label">Luas Hasil (<?= (int) $rentangKeDepan ?> hari)</div>
            <div class="fc-metric-val"><?= angkaID($totalLuasMendatang) ?> Ha</div>
            <div class="fc-metric-sub">Luas aktif <?= angkaID($totalLuasAktifMendatang) ?> Ha</div>
        </div>
        <div class="fc-metric highlight">
            <div class="fc-metric-label">Est. Kebutuhan TK (<?= (int) $rentangKeDepan ?> hari)</div>
            <div class="fc-metric-val"><?= number_format($totalKebutuhanTK, 0, ',', '.') ?> PRS</div>
            <div class="fc-metric-sub">
                <?php if ($iptkAktif && $bandingWeeding['jadwal'] > 0): ?>
                    Weeding <?= (int) $bandingWeeding['rata'] ?> / <?= h(angkaID($bandingWeeding['std_hari'], 1)) ?> TK/hari kerja (<?= (int) $hariKerjaRentang ?> HK)
                <?php elseif ($barisLain !== null): ?>
                    <?= (int) $barisLain['rata'] ?> / <?= h(angkaID((float) $barisLain['std_hari'], 1)) ?> TK/hari kerja (<?= h($sumberAcuanLain) ?>)
                <?php else: ?>
                    Dari rata-rata <?= (int) JUMLAH_SIKLUS_PEDOMAN ?> siklus histori
                <?php endif; ?>
            </div>
        </div>
    </section>

    <?php if ($iptkAktif || $barisLain !== null): ?>
    <section class="ggf-card" id="fcStandar">
        <h3 style="margin:0 0 6px;font-size:15px;">
            <?= $iptkAktif
                ? 'Perbandingan dengan Pedoman IPTK (' . (int) $rentangKeDepan . ' hari ke depan · ' . (int) $hariKerjaRentang . ' hari kerja)'
                : 'Perbandingan dengan Acuan ' . h($sumberAcuanLain) . ' (' . (int) $rentangKeDepan . ' hari ke depan · ' . (int) $hariKerjaRentang . ' hari kerja)' ?>
        </h3>
        <div class="table-wrap" style="max-height:none;">
            <table>
                <thead>
                    <tr>
                        <th>Aktivitas</th><th>Jadwal</th><th>Luas Hasil</th><th>Kebutuhan TK</th>
                        <th>TK / Hari Kerja</th><th>Acuan / Hari</th><th>Selisih</th><th>Status</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ($iptkAktif): ?>
                    <?php
                    $barisBandingTampil = $tabelBanding;
                    if ($bandingTermasukTerlambat !== null) {
                        array_splice($barisBandingTampil, 1, 0, [$bandingTermasukTerlambat]);
                    }
                    foreach ($barisBandingTampil as $bb):
                        if ((int) $bb['jadwal'] === 0) continue;
                        $kelasBadge = $bb['kelas'] === 'kurang'
                            ? 'badge-telat'
                            : ($bb['kelas'] === 'lebih' ? 'badge-waktu badge-dekat' : ($bb['kelas'] === 'sesuai' ? 'badge-waktu' : 'badge-netral'));
                    ?>
                        <tr>
                            <td><strong><?= h($bb['nama']) ?></strong></td>
                            <td><?= number_format($bb['jadwal'], 0, ',', '.') ?></td>
                            <td style="white-space:nowrap;"><?= angkaID((float) $bb['luas']) ?> Ha</td>
                            <td><?= number_format($bb['tk'], 0, ',', '.') ?> TK</td>
                            <td><strong><?= number_format($bb['rata'], 0, ',', '.') ?> TK</strong><span class="tgl-sub-list"><?= number_format($bb['tk'], 0, ',', '.') ?> / <?= (int) $hariKerjaRentang ?> HK</span></td>
                            <td><?= $bb['std_hari'] > 0 ? h(angkaID((float) $bb['std_hari'], 1)) . ' TK' : '-' ?></td>
                            <td style="white-space:nowrap;"><?= $bb['std_hari'] > 0 ? h(formatSelisihHari((float) $bb['selisih'])) : '-' ?></td>
                            <td><span class="<?= $kelasBadge ?>"><?= h($bb['label']) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                <?php elseif ($barisLain !== null): ?>
                    <?php
                    $kelasBadge = $barisLain['kelas'] === 'kurang'
                        ? 'badge-telat'
                        : ($barisLain['kelas'] === 'lebih' ? 'badge-waktu badge-dekat' : ($barisLain['kelas'] === 'sesuai' ? 'badge-waktu' : 'badge-netral'));
                    ?>
                    <tr>
                        <td><strong><?= h($barisLain['nama']) ?></strong></td>
                        <td><?= number_format($barisLain['jadwal'], 0, ',', '.') ?></td>
                        <td style="white-space:nowrap;"><?= angkaID((float) $barisLain['luas']) ?> Ha</td>
                        <td><?= number_format($barisLain['tk'], 0, ',', '.') ?> TK</td>
                        <td><strong><?= number_format($barisLain['rata'], 0, ',', '.') ?> TK</strong><span class="tgl-sub-list"><?= number_format($barisLain['tk'], 0, ',', '.') ?> / <?= (int) $hariKerjaRentang ?> HK</span></td>
                        <td><?= $barisLain['std_hari'] > 0 ? h(angkaID((float) $barisLain['std_hari'], 1)) . ' TK' : '-' ?><span class="tgl-sub-list"><?= h($sumberAcuanLain) ?></span></td>
                        <td style="white-space:nowrap;"><?= $barisLain['std_hari'] > 0 ? h(formatSelisihHari((float) $barisLain['selisih'])) : '-' ?></td>
                        <td><span class="<?= $kelasBadge ?>"><?= h($barisLain['label']) ?></span></td>
                    </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>

    <?php
    $blokTabel = [
        ['id' => 'fcMendatang', 'judul' => 'Daftar Pedoman Jadwal ' . $rentangKeDepan . ' Hari ke Depan (' . $tglAcuanObj->format('d/m/Y') . ' – ' . $tglBatasAkhirObj->format('d/m/Y') . ')',
         'rows' => $daftarForecast, 'kosong' => (!$isKasbunLogin && $filterKasbun !== '' && empty($lokasiKasbunFilter)) ? 'Kasbun terpilih belum memiliki lokasi terpetakan di kasbun_lokasi maupun user_lokasi.' : 'Tidak ada jadwal ' . $rentangKeDepan . ' hari ke depan yang cocok dengan filter yang dipilih.', 'tampil' => true, 'sub' => ''],
        ['id' => 'fcTerlambat', 'judul' => 'Jadwal Terlambat (belum ada realisasi)',
         'rows' => $daftarTerlambat, 'kosong' => '', 'tampil' => !empty($daftarTerlambat),
         'sub' => 'Jadwal di bawah ini seharusnya sudah mulai sebelum ' . $tglAcuanObj->format('d/m/Y') . ' tetapi belum ada realisasi. Tidak ikut diunduh ke Excel.'],
    ];
    ?>
    <?php foreach ($blokTabel as $blokKe): if (!$blokKe['tampil']) continue; ?>
    <section class="ggf-card" id="<?= h($blokKe['id']) ?>">
        <?php $lipat = ($blokKe['id'] === 'fcTerlambat'); ?>
        <?php if ($lipat): ?>
        <details class="fc-lipat">
        <summary><?= h($blokKe['judul']) ?> <span class="fc-sum-sub">&middot; <?= count($blokKe['rows']) ?> jadwal (klik untuk membuka)</span></summary>
        <div style="height:10px;"></div>
        <?php else: ?>
        <h3 style="margin:0 0 12px;font-size:15px;"><?= h($blokKe['judul']) ?></h3>
        <?php endif; ?>
        <?php if ($blokKe['sub'] !== ''): ?>
            <div class="fc-hint" style="margin:0 0 12px;font-size:12px;"><?= h($blokKe['sub']) ?></div>
        <?php endif; ?>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>No.</th><th>Lokasi</th><th>Aktivitas</th><th>Histori Terakhir</th>
                        <th>Durasi</th><th>Perkiraan Berikutnya</th><th>Status Jadwal</th>
                        <th>Luas Hasil / Aktif</th><th>Est. TK</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($blokKe['rows'])): ?>
                    <tr><td colspan="9" style="text-align:center;color:var(--ggf-muted);padding:20px;"><?= h($blokKe['kosong']) ?></td></tr>
                <?php else: ?>
                    <?php foreach ($blokKe['rows'] as $i => $row): ?>
                        <?php
                        $isDekat = $row['status_jadwal'] !== 'terlambat' && $row['selisih_hari'] <= 14;
                        $jadwalBerikutnyaText = $row['durasi_hari'] > 1 ? $row['tgl_mulai'] . ' – ' . $row['tgl_selesai'] : $row['tgl_mulai'];
                        $payloadDetail = json_encode([
                            'wilayah'    => $row['wilayah'] ?: '-',
                            'lokasi'     => $row['lokasi'] ?: '-',
                            'kode'       => $row['kode_aktivitas'] ?: '-',
                            'aktivitas'  => $row['deskripsi'] ?: '-',
                            'histori'    => $row['hist_periode'],
                            'tgl_dasar'  => $row['tgl_dasar_hist'],
                            'durasi'     => $row['hist_durasi'],
                            'siklus'     => $row['siklus_hari'],
                            'putaran'    => $row['putaran_ke'],
                            'akumulasi'  => $row['akumulasi_hari'],
                            'berikutnya' => $jadwalBerikutnyaText,
                            'status'     => labelMulaiDalam($row),
                            'items'      => $row['rincian_tanggal'],
                        ], JSON_UNESCAPED_UNICODE);
                        ?>
                        <tr>
                            <td><?= $i + 1 ?></td>
                            <td><strong><?= h($row['lokasi'] ?: '-') ?></strong><span class="tgl-sub-list"><?= h($row['wilayah'] ?: '-') ?> &middot; <?= h($row['status_tanaman'] ?: '-') ?></span></td>
                            <td><?= h($row['deskripsi'] ?: '-') ?></td>
                            <td style="white-space:nowrap;">
                                <?= h($row['hist_periode']) ?>
                                <span class="tgl-sub-list">
                                    Dari <?= (int) $row['jumlah_siklus_histori'] ?> siklus histori ·
                                    <a href="javascript:void(0)" class="fc-detail-link" data-detail="<?= h($payloadDetail) ?>" onclick="bukaModalDetailForecast(this)">Detail</a>
                                </span>
                            </td>
                            <td><span class="badge-durasi"><?= (int) $row['durasi_hari'] ?> hari</span></td>
                            <td style="white-space:nowrap;"><strong><?= h($jadwalBerikutnyaText) ?></strong><span class="tgl-sub-list">Tiap <?= (int) $row['siklus_hari'] ?> hr dari tgl mulai</span></td>
                            <td>
                                <?php if ($row['status_jadwal'] === 'terlambat'): ?>
                                    <span class="badge-telat"><?= h(labelMulaiDalam($row)) ?></span>
                                <?php else: ?>
                                    <span class="badge-waktu <?= $isDekat ? 'badge-dekat' : '' ?>"><?= h(labelMulaiDalam($row)) ?></span>
                                <?php endif; ?>
                            </td>
                            <td style="white-space:nowrap;"><strong><?= $row['est_luas'] > 0 ? angkaID((float)$row['est_luas']) . ' Ha' : '-' ?></strong><span class="tgl-sub-list">Aktif <?= $row['est_luas_aktif'] > 0 ? angkaID((float)$row['est_luas_aktif']) . ' Ha' : '-' ?></span></td>
                            <td>
                                <span class="badge-tk"><?= number_format((int)$row['est_tk_total'], 0, ',', '.') ?> PRS</span>
                                <?php if ($row['durasi_hari'] > 1 && $row['est_tk_harian'] > 0): ?>
                                    <span class="tgl-sub-list">~<?= number_format((int)$row['est_tk_harian'], 0, ',', '.') ?> PRS/hr</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($lipat): ?></details><?php endif; ?>
    </section>
    <?php endforeach; ?>

    <?php if (!empty($dataSimulasiAwal)): ?>
    <section class="ggf-card" id="fcSimulasi">
        <details class="fc-lipat">
        <summary>Simulasi Kebutuhan Aktivitas <span class="fc-sum-sub">&middot; sumber tunggal dari hasil proyeksi (klik untuk membuka)</span></summary>
        <div class="fc-filter-grid sim-controls" style="margin-top:12px;">
            <div class="fc-field">
                <label for="simTelat">Mode jadwal terlambat</label>
                <select id="simTelat">
                    <option value="pisah" selected>Tetap dipisah (identik dengan tabel utama)</option>
                    <option value="serentak">Tarik ke tanggal acuan (serentak)</option>
                    <option value="sebar">Sebar sesuai pedoman TK/hari</option>
                </select>
            </div>
            <div class="fc-field">
                <label for="simHariKerja">Hari kerja dalam simulasi</label>
                <input type="number" id="simHariKerja" min="1" max="180" value="<?= (int) $hariKerjaRentang ?>">
            </div>
            <div class="fc-field sim-iptk">
                <label for="simIptk">IPTK (TK/Ha/hari)</label>
                <input type="text" inputmode="decimal" id="simIptk" value="<?= h(angkaID($iptkInput, 3)) ?>">
            </div>
            <div class="fc-field sim-iptk">
                <label for="simLuas">Luas tanaman (Ha)</label>
                <input type="text" inputmode="decimal" id="simLuas" value="<?= h(angkaID($luasTanam, 2)) ?>">
            </div>
            <div class="fc-field sim-iptk">
                <label for="simKoret">TK Koret per hari</label>
                <input type="text" inputmode="decimal" id="simKoret" value="<?= h(angkaID($tkKoretHari, 1)) ?>">
            </div>
            <div class="fc-field sim-non-iptk" <?= $iptkAktif ? 'hidden' : '' ?>>
                <label for="simAcuanLain">Acuan TK / Hari (<?= h($sumberAcuanLain) ?>)</label>
                <input type="text" inputmode="decimal" id="simAcuanLain" value="<?= h(angkaID($acuanHariLain, 1)) ?>">
            </div>
            <div class="fc-field">
                <label for="simLibur">Hari libur (dilompati)</label>
                <input type="text" id="simLibur" value="<?= h(implode(', ', array_keys(array_filter(daftarHariLibur(), fn($t) => $t >= $tglAcuanInput, ARRAY_FILTER_USE_KEY)))) ?>">
            </div>
            <div class="fc-field" style="align-self:end;">
                <button type="button" class="ggf-btn ggf-btn-outline" id="simReset">Reset ke proyeksi awal</button>
            </div>
        </div>

        <div class="fc-metrics" id="simRingkas" style="margin-top:16px;"></div>
        <div class="table-wrap" style="max-height:none;margin-bottom:14px;">
            <table>
                <thead>
                    <tr>
                        <th>Aktivitas</th><th>Jadwal</th><th>Luas Hasil</th><th>Kebutuhan TK</th>
                        <th>TK / Hari Kerja</th><th>Acuan / Hari</th><th>Selisih</th><th>Status</th>
                    </tr>
                </thead>
                <tbody id="simStd"></tbody>
            </table>
        </div>

        <div class="sim-tambah">
            <strong>Tambah lokasi ke simulasi</strong>
            <div class="fc-filter-grid" style="margin-top:8px;">
                <div class="fc-field">
                    <label for="tbLokasi">Lokasi / Blok</label>
                    <input type="text" id="tbLokasi" list="simDlLokasi" placeholder="mis. 013A" autocomplete="off">
                    <datalist id="simDlLokasi">
                        <?php foreach ($daftarLokasi as $lk): ?><option value="<?= h($lk) ?>"><?php endforeach; ?>
                    </datalist>
                </div>
                <div class="fc-field">
                    <label for="tbAkt">Aktivitas</label>
                    <select id="tbAkt">
                        <?php foreach ($daftarAktivitas as $ak): ?>
                            <option value="<?= h($ak) ?>" <?= (strcasecmp($ak, $filterAktivitas) === 0 || ($filterAktivitas === '' && stripos($ak, 'weeding') !== false)) ? 'selected' : '' ?>><?= h($ak) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fc-field">
                    <label for="tbMulai">Mulai</label>
                    <input type="date" id="tbMulai" value="<?= h($tglAcuanInput) ?>">
                </div>
                <div class="fc-field">
                    <label for="tbDurasi">Durasi (hr)</label>
                    <input type="number" id="tbDurasi" min="1" step="1" value="1">
                </div>
                <div class="fc-field">
                    <label for="tbLuas">Luas Hasil (Ha)</label>
                    <input type="number" id="tbLuas" min="0" step="0.01" value="0">
                </div>
                <div class="fc-field">
                    <label for="tbTk">TK (PRS)</label>
                    <input type="number" id="tbTk" min="0" step="1" value="0">
                </div>
                <div class="fc-field" style="align-self:end;">
                    <button type="button" class="ggf-btn ggf-btn-primary" id="tbTambah">Tambah ke simulasi</button>
                </div>
            </div>
            <div class="fc-hint" id="tbInfo">Lokasi + aktivitas yang sudah punya histori: durasi, luas, dan TK terisi otomatis. Lokasi baru: isi sendiri.</div>
        </div>

        <div class="fc-field" style="max-width:360px;margin-bottom:8px;">
            <label for="simCari">Cari baris (lokasi / aktivitas)</label>
            <input type="text" id="simCari" placeholder="mis. 013 atau weeding">
        </div>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Ikut</th><th>Lokasi</th><th>Aktivitas</th><th>Mulai</th>
                        <th>Durasi (hr)</th><th>Luas Hasil (Ha)</th><th>TK (PRS)</th>
                    </tr>
                </thead>
                <tbody id="simBaris"></tbody>
            </table>
        </div>
        </details>
    </section>

    <script>
    (function () {
        const AWAL = <?= json_encode($dataSimulasiAwal, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
        const TOL = <?= (int) TOLERANSI_STANDAR_PERSEN ?>;
        const IPTK_AKTIF = <?= $iptkAktif ? 'true' : 'false' ?>;
        const START = <?= json_encode($tglAcuanInput) ?>;
        const HORIZON = <?= (int) $rentangKeDepan ?>;
        const LABEL_LAIN = <?= json_encode($filterAktivitas !== '' ? $filterAktivitas : 'Aktivitas terpilih') ?>;
        const $ = id => document.getElementById(id);

        const elTelat = $('simTelat'), elHK = $('simHariKerja'), elIptk = $('simIptk'), elLuas = $('simLuas'), elKoret = $('simKoret'), elAcuanLain = $('simAcuanLain'), elLibur = $('simLibur'), elCari = $('simCari'), elBaris = $('simBaris');
        let rows = [];
        let manual = [];
        let manualId = 0;
        let LIBUR = new Set();

        const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
        const num = (v, d) => (Number(v) || 0).toLocaleString('id-ID', {minimumFractionDigits: 0, maximumFractionDigits: d == null ? 2 : d});
        const baca = el => { const v = parseFloat(String(el.value).replace(/\./g, '').replace(',', '.')); return isFinite(v) ? v : 0; };
        const toDate = s => { const [y, m, d] = s.split('-').map(Number); return new Date(Date.UTC(y, m - 1, d)); };
        const toStr = d => d.toISOString().slice(0, 10);
        const addDays = (s, n) => { const d = toDate(s); d.setUTCDate(d.getUTCDate() + n); return toStr(d); };
        const isLibur = s => toDate(s).getUTCDay() === 0 || LIBUR.has(s);
        const geserHariKerja = s => { let d = s, g = 0; while (isLibur(d) && g++ < 365) d = addDays(d, 1); return d; };
        const hariKerjaList = (mulai, n) => { const out = []; let d = geserHariKerja(mulai), g = 0; while (out.length < n && g++ < 800) { if (!isLibur(d)) out.push(d); d = addDays(d, 1); } return out; };
        const kenaStandar = r => r.std && (r.jenis === 'weeding' || r.jenis === 'koret');

        function nilaiStandar() {
            const total = Math.round(baca(elIptk) * baca(elLuas) * 100) / 100;
            const koret = Math.max(0, baca(elKoret));
            return {weeding: Math.max(0, Math.round((total - koret) * 100) / 100), koret, total};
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
                return Object.assign({}, it, {on, mulai, tk0: it.tk, luas0: it.luas});
            });

            manual.forEach(m => rows.push(Object.assign({}, m)));

            if (IPTK_AKTIF && modeTelat === 'sebar') {
                const cap = nilaiStandar();
                const load = {weeding: {}, koret: {}};
                rows.filter(r => r.on && r.bucket !== 'terlambat' && kenaStandar(r)).forEach(r => {
                    const hari = hariKerjaList(r.mulai, Math.max(1, Math.round(r.durasi)));
                    const per = r.tk / hari.length;
                    hari.forEach(d => { load[r.jenis][d] = (load[r.jenis][d] || 0) + per; });
                });
                rows.filter(r => r.on && r.bucket === 'terlambat' && kenaStandar(r))
                    .sort((a, b) => (b.telat || 0) - (a.telat || 0))
                    .forEach(r => {
                        const batas = cap[r.jenis], dur = Math.max(1, Math.round(r.durasi)), per = r.tk / dur;
                        let d = geserHariKerja(START), ketemu = null;
                        for (let g = 0; g < HORIZON + 120; g++, d = addDays(d, 1)) {
                            if (isLibur(d)) continue;
                            if (hariKerjaList(d, dur).every(x => { const l = load[r.jenis][x] || 0; return l === 0 || l + per <= batas + 1e-9; })) {
                                ketemu = d; break;
                            }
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
            if (persen !== null) {
                if (persen < 100 - TOL) { kelas = 'kurang'; label = 'Di bawah acuan'; }
                else if (persen > 100 + TOL) { kelas = 'lebih'; label = 'Di atas acuan'; }
                else { kelas = 'sesuai'; label = 'Sesuai acuan'; }
            }
            return {nama, tk, luas, jadwal, stdHari, rata, selisih: rata - stdHari, persen, kelas, label};
        }

        function hitung() {
            const cap = nilaiStandar();
            const hk = Math.max(1, parseInt(elHK.value, 10) || 1);
            const akhir = addDays(START, HORIZON);
            let jadwal = 0, luas = 0, tk = 0;
            const ag = {weeding: {tk: 0, luas: 0, n: 0}, koret: {tk: 0, luas: 0, n: 0}};
            const kata = (elCari.value || '').trim().toLowerCase();

            rows.forEach((r, i) => {
                const tr = elBaris.querySelector(`tr[data-i="${i}"]`);
                const luar = r.mulai > akhir;
                if (tr) {
                    tr.style.opacity = r.on ? (luar ? '0.6' : '') : '0.45';
                    tr.style.display = !kata || (r.lokasi + ' ' + r.aktivitas).toLowerCase().includes(kata) ? '' : 'none';
                }
                if (!r.on || luar) return;
                jadwal++; luas += r.luas; tk += r.tk;
                if (kenaStandar(r)) { ag[r.jenis].tk += r.tk; ag[r.jenis].luas += r.luas; ag[r.jenis].n++; }
            });

            const w = banding('Weeding manual', ag.weeding.tk, ag.weeding.luas, ag.weeding.n, cap.weeding, hk);
            const k = banding('Koret', ag.koret.tk, ag.koret.luas, ag.koret.n, cap.koret, hk);
            const t = banding('Weeding + Koret', ag.weeding.tk + ag.koret.tk, ag.weeding.luas + ag.koret.luas, ag.weeding.n + ag.koret.n, cap.total, hk);

            const acuanLain = Math.max(0, elAcuanLain ? baca(elAcuanLain) : 0);
            const lain = (!IPTK_AKTIF && w.jadwal === 0 && k.jadwal === 0 && jadwal > 0)
                ? banding(LABEL_LAIN, tk, luas, jadwal, acuanLain, hk)
                : null;

            const kartuKeempat = lain
                ? `<div class="fc-metric ${lain.kelas === 'kurang' ? 'late' : ''}"><div class="fc-metric-label">TK per Hari Kerja</div><div class="fc-metric-val">${num(lain.rata, 0)} TK</div><div class="fc-metric-sub">${num(lain.tk, 0)} / ${num(hk, 0)} HK · acuan ${num(acuanLain, 1)}</div></div>`
                : `<div class="fc-metric ${w.kelas === 'kurang' ? 'late' : ''}"><div class="fc-metric-label">Weeding per Hari Kerja</div><div class="fc-metric-val">${num(w.rata, 0)} TK</div><div class="fc-metric-sub">${num(w.tk, 0)} / ${num(hk, 0)} HK · pedoman ${num(cap.weeding, 1)}</div></div>`;

            $('simRingkas').innerHTML = `
                <div class="fc-metric"><div class="fc-metric-label">Jadwal Diikutkan</div><div class="fc-metric-val">${num(jadwal, 0)}</div><div class="fc-metric-sub">dari ${num(rows.length, 0)} baris proyeksi</div></div>
                <div class="fc-metric"><div class="fc-metric-label">Total Luas Hasil</div><div class="fc-metric-val">${num(luas)} Ha</div><div class="fc-metric-sub">selama simulasi</div></div>
                <div class="fc-metric highlight"><div class="fc-metric-label">Total TK</div><div class="fc-metric-val">${num(tk, 0)} PRS</div><div class="fc-metric-sub">semua aktivitas</div></div>
                ${kartuKeempat}`;

            const baris = x => {
                const badge = x.persen === null
                    ? `<span class="badge-netral">${esc(x.label)}</span>`
                    : `<span class="${x.kelas === 'kurang' ? 'badge-telat' : x.kelas === 'lebih' ? 'badge-waktu badge-dekat' : 'badge-waktu'}">${esc(x.label)}</span>`;
                const sel = x.stdHari > 0 ? `${(x.selisih > 0 ? '+' : '') + num(x.selisih, 1)} TK/hr` : '-';
                return `<tr><td><strong>${esc(x.nama)}</strong></td><td>${num(x.jadwal, 0)}</td><td>${num(x.luas)} Ha</td><td>${num(x.tk, 0)} TK</td>
                    <td><strong>${num(x.rata, 0)} TK</strong><span class="tgl-sub-list">${num(x.tk, 0)} / ${num(hk, 0)} HK</span></td>
                    <td>${x.stdHari > 0 ? num(x.stdHari, 1) + ' TK' : '-'}</td><td>${sel}</td><td>${badge}</td></tr>`;
            };
            $('simStd').innerHTML = lain ? baris(lain) : (baris(w) + baris(k) + baris(t));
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

        elBaris.addEventListener('input', e => {
            const t = e.target, tr = t.closest('tr');
            if (!tr || !t.dataset.f || t.dataset.f === 'hapus') return;
            const r = rows[parseInt(tr.dataset.i, 10)];
            if (t.dataset.f === 'on') r.on = t.checked;
            else if (t.dataset.f === 'mulai') r.mulai = t.value;
            else if (t.dataset.f === 'luas') {
                r.luas = Math.max(0, parseFloat(t.value) || 0);
                if (r.luas0 > 0) { r.tk = Math.round(r.tk0 * r.luas / r.luas0); const inTk = tr.querySelector('[data-f="tk"]'); if (inTk) inTk.value = r.tk; }
            } else if (t.dataset.f === 'tk') { r.tk = Math.max(0, parseFloat(t.value) || 0); r.tk0 = r.tk; r.luas0 = r.luas; }
            else r[t.dataset.f] = Math.max(0, parseFloat(t.value) || 0);
            hitung();
        });

        elBaris.addEventListener('click', e => {
            const b = e.target.closest('[data-f="hapus"]');
            if (!b) return;
            const r = rows[parseInt(b.closest('tr').dataset.i, 10)];
            manual = manual.filter(m => m.mid !== r.mid);
            rows.splice(rows.indexOf(r), 1);
            render();
        });

        const tb = {lok: $('tbLokasi'), akt: $('tbAkt'), mulai: $('tbMulai'), dur: $('tbDurasi'), luas: $('tbLuas'), tk: $('tbTk'), info: $('tbInfo')};
        const norm = s => String(s || '').trim().toLowerCase().replace(/\s+/g, ' ');
        function cariHistori() {
            const lok = norm(tb.lok.value);
            const akt = norm(tb.akt.value);
            if (!lok) return null;
            const exact = AWAL.find(it => norm(it.lokasi) === lok && norm(it.aktivitas) === akt);
            if (exact) return { item: exact, mode: 'exact' };
            const partial = AWAL.find(it => norm(it.lokasi) === lok && (norm(it.aktivitas).includes(akt) || akt.includes(norm(it.aktivitas))));
            if (partial) return { item: partial, mode: 'partial' };
            const byLok = AWAL.find(it => norm(it.lokasi) === lok);
            return byLok ? { item: byLok, mode: 'lokasi' } : null;
        }
        function isiDariHistori() {
            const res = cariHistori();
            if (!res) {
                tb.info.textContent = 'Belum ada histori untuk lokasi + aktivitas ini: isi sendiri.';
                return;
            }
            const it = res.item;
            tb.dur.value = it.durasi;
            tb.luas.value = it.luas;
            tb.tk.value = it.tk;
            tb.info.textContent = res.mode === 'exact'
                ? 'Terisi dari proyeksi ' + it.lokasi + ' (' + it.aktivitas + ').'
                : 'Terisi dari histori terdekat lokasi ' + it.lokasi + ' (' + it.aktivitas + ').';
        }
        ['input', 'change'].forEach(ev => {
            tb.lok.addEventListener(ev, isiDariHistori);
            tb.akt.addEventListener(ev, isiDariHistori);
        });
        $('tbTambah').addEventListener('click', () => {
            const lokasi = tb.lok.value.trim();
            if (!lokasi) { tb.info.textContent = 'Isi lokasi / blok dulu.'; tb.lok.focus(); return; }
            const it = cariHistori();
            const aktivitas = tb.akt.value;
            const nm = aktivitas.toLowerCase();
            const jenis = nm.includes('weeding') ? 'weeding' : nm.includes('koret') ? 'koret' : '';
            const tk = Math.max(0, parseFloat(tb.tk.value) || 0), luas = Math.max(0, parseFloat(tb.luas.value) || 0);
            const baru = {
                on: true, manual: true, mid: ++manualId, bucket: 'mendatang',
                lokasi, wilayah: it ? it.wilayah : (AWAL[0] ? AWAL[0].wilayah : ''),
                aktivitas, status: it ? it.status : '', jenis, std: it ? !!it.std : jenis !== '',
                mulai: tb.mulai.value || START, durasi: Math.max(1, parseInt(tb.dur.value, 10) || 1),
                luas, tk, tk0: tk, luas0: luas, telat: 0
            };
            manual.push(baru);
            rows.push(Object.assign({}, baru));
            rows.sort((a, b) => a.mulai < b.mulai ? -1 : a.mulai > b.mulai ? 1 : a.lokasi.localeCompare(b.lokasi, 'id', {numeric: true}));
            render();
            tb.info.textContent = 'Ditambahkan: ' + lokasi + ' (' + aktivitas + ').';
        });

        [elTelat, elLibur].forEach(el => el.addEventListener('change', () => { build(); render(); }));
        [elHK, elIptk, elLuas, elKoret, elAcuanLain, elCari].forEach(el => { if (el) el.addEventListener('input', hitung); });
        $('simReset').addEventListener('click', () => { manual = []; build(); render(); });

        if (!IPTK_AKTIF) document.querySelectorAll('#fcSimulasi .sim-iptk').forEach(el => { el.hidden = true; });
        build();
        render();
    })();
    </script>
    <?php endif; ?>
<?php else: ?>
    <section class="ggf-card" style="text-align:center;color:var(--ggf-muted);padding:28px;">
        Pilih filter di atas lalu klik <strong>Tampilkan Pedoman</strong> untuk melihat jadwal berikutnya berdasarkan histori.
    </section>
<?php endif; ?>

<script>
(function () {
    const akt = document.getElementById('jenis_aktivitas'), grup = document.getElementById('grupIptk'), grupLain = document.getElementById('grupTargetLain'), form = document.getElementById('formForecast');
    if (!akt || !grup || !form) return;
    const kolom = ['luas_tanam', 'iptk', 'tk_koret', 'hari_kerja'].map(id => document.getElementById(id));
    const punyaIptk = () => { const v = akt.value.trim().toLowerCase(); return v === '' || v.includes('weeding') || v.includes('koret'); };
    function atur() {
        if (punyaIptk()) {
            grup.hidden = false;
            if (grupLain) grupLain.hidden = true;
            kolom.forEach(k => { if (k.value === '' && k.dataset.simpan) k.value = k.dataset.simpan; });
        } else {
            grup.hidden = true;
            if (grupLain) grupLain.hidden = false;
            kolom.forEach(k => { if (k.value !== '') k.dataset.simpan = k.value; k.value = ''; });
        }
    }
    akt.addEventListener('input', atur);
    akt.addEventListener('change', atur);
    atur();
    document.getElementById('btnKosongIptk').addEventListener('click', () => {
        kolom.forEach(k => { k.value = ''; k.dataset.simpan = ''; });
        form.submit();
    });
})();
</script>

<div id="fcModalDetail" class="fc-modal-backdrop" onclick="if(event.target===this) tutupModalDetailForecast()">
    <div class="fc-modal-card">
        <div class="fc-modal-head">
            <div>
                <h4 id="fcModalTitle" style="margin:0 0 3px; font-size:16px; color:#145b25;">Rincian Tanggal Histori</h4>
                <small id="fcModalSubtitle" style="color:var(--ggf-muted);"></small>
            </div>
            <button type="button" class="fc-modal-close" onclick="tutupModalDetailForecast()">✕</button>
        </div>
        <div class="fc-modal-body">
            <div id="fcModalBanner" class="fc-modal-banner"></div>
            <div class="fc-modal-table-wrap">
                <table class="fc-modal-table">
                    <thead>
                        <tr><th>Baris / Hari</th><th>Tanggal Realisasi</th><th>Luas Hasil</th><th>TK Tercatat</th></tr>
                    </thead>
                    <tbody id="fcModalTbody"></tbody>
                </table>
            </div>
        </div>
        <div class="fc-modal-foot">
            <button type="button" class="ggf-btn ggf-btn-primary" onclick="tutupModalDetailForecast()">Tutup</button>
        </div>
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
    const key = input.getAttribute('data-ac');
    const listEl = document.getElementById('ac-' + key);
    const items = acSources[key] || [];
    function renderList(filterText) {
        const q = (filterText || '').trim().toLowerCase();
        const matches = q ? items.filter(v => String(v).toLowerCase().includes(q)) : items.slice(0, 40);
        if (!matches.length) { listEl.classList.remove('show'); return; }
        listEl.innerHTML = matches.slice(0, 40).map(v => `<div class="ac-item" data-val="${String(v).replace(/"/g, '&quot;')}">${String(v)}</div>`).join('');
        listEl.classList.add('show');
        listEl.querySelectorAll('.ac-item').forEach(el => {
            el.addEventListener('mousedown', e => { e.preventDefault(); input.value = el.getAttribute('data-val'); listEl.classList.remove('show'); });
        });
    }
    input.addEventListener('focus', () => renderList(input.value));
    input.addEventListener('input', () => renderList(input.value));
    input.addEventListener('blur', () => setTimeout(() => listEl.classList.remove('show'), 150));
});

const namaHariID = { Sunday: 'Minggu', Monday: 'Senin', Tuesday: 'Selasa', Wednesday: 'Rabu', Thursday: 'Kamis', Friday: 'Jumat', Saturday: 'Sabtu' };

function bukaModalDetailForecast(el) {
    const raw = el.getAttribute('data-detail');
    if (!raw) return;
    let d;
    try { d = JSON.parse(raw); } catch (err) { return; }

    document.getElementById('fcModalTitle').textContent = `${d.aktivitas} — Lokasi ${d.lokasi}`;
    document.getElementById('fcModalSubtitle').textContent = `Wilayah ${d.wilayah} · Kode Aktivitas: ${d.kode}`;

    const items = d.items || [];
    document.getElementById('fcModalBanner').innerHTML =
        `Histori Terakhir: <strong>${d.histori}</strong> · Durasi: <strong>${d.durasi} hari kerja</strong> (${items.length} baris tercatat)<br>` +
        `Siklus standar: <strong>${d.siklus} hari</strong> dari tanggal mulai terakhir (${d.tgl_dasar})<br>` +
        `Perkiraan Berikutnya (Siklus ke-${d.putaran}, +${d.akumulasi} hari): <strong>${d.berikutnya}</strong> · <strong>${d.status}</strong>`;

    const tbody = document.getElementById('fcModalTbody');
    if (!items.length) {
        tbody.innerHTML = '<tr><td colspan="4" style="text-align:center;padding:14px;color:var(--ggf-muted);">Tidak ada rincian tanggal.</td></tr>';
    } else {
        tbody.innerHTML = items.map((it, idx) => `
            <tr>
                <td><strong>Baris ${idx + 1}</strong> <small style="color:var(--ggf-muted);">(${it.catatan || '-'})</small></td>
                <td>${it.tanggal} <small style="color:var(--ggf-muted);">(${namaHariID[it.hari] || it.hari || ''})</small></td>
                <td>${it.luas}</td>
                <td><strong>${it.tk}</strong></td>
            </tr>
        `).join('');
    }
    document.getElementById('fcModalDetail').style.display = 'flex';
}

function tutupModalDetailForecast() {
    document.getElementById('fcModalDetail').style.display = 'none';
}
</script>

<?php renderGgfFooter(); ?>