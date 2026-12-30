<?php
/**
 * Mesin data Kalender Rencana Aktivitas (dipakai index.php lewat ?ajax_kalender=1
 * atau di-require oleh pemanggil internal).
 *
 * Aturan sama dengan forecast.php:
 *  - Hari kerja yang berjarak <= KAL_TOLERANSI_JEDA_HARI dianggap satu rangkaian pekerjaan.
 *  - Jadwal berikutnya = TANGGAL MULAI rangkaian terakhir + n x siklus standar (30/45/60 hari).
 *  - Durasi = median beberapa rangkaian terakhir.
 *  - Jadwal yang sudah lewat tanpa realisasi = "terlambat" (tidak dilanjutkan ke siklus berikutnya).
 *
 * Isi tiap tanggal: aktivitas + lokasi + "hari ke-N dari M" untuk pekerjaan yang berlangsung beberapa hari.
 * Hanya membaca database (SELECT), tidak mengubah data apa pun.
 */

if (!defined('KAL_TOLERANSI_JEDA_HARI'))  { define('KAL_TOLERANSI_JEDA_HARI', 3); }
if (!defined('KAL_BATAS_TERLAMBAT_HARI')) { define('KAL_BATAS_TERLAMBAT_HARI', 180); }
if (!defined('KAL_JUMLAH_SIKLUS_ACUAN'))  { define('KAL_JUMLAH_SIKLUS_ACUAN', 3); }
if (!defined('KAL_MAKS_SIKLUS_KE_DEPAN')) { define('KAL_MAKS_SIKLUS_KE_DEPAN', 20); }
// Rencana hanya dihitung sampai sekian hari dari hari ini. Lebih jauh dari itu hanya tebakan mekanis
// (mulai terakhir + siklus berulang) dan tidak ada data umur tanaman / akhir siklus tanam, jadi tidak ditampilkan.
if (!defined('KAL_BATAS_RENCANA_HARI'))  { define('KAL_BATAS_RENCANA_HARI', 90); }
// Satu mandor per kebun (wilayah) per aktivitas = satu lokasi dikerjakan dalam satu hari. Bisa diubah dari kalender (1-3).
if (!defined('KAL_MANDOR_DEFAULT'))      { define('KAL_MANDOR_DEFAULT', 1); }
if (!defined('KAL_MAKS_DURASI_HARI'))    { define('KAL_MAKS_DURASI_HARI', 40); }

/** Angka dari data SAP ("1.234,5" / "12,5" / "7") -> float, null bila bukan angka. */
function kalAngka($val): ?float {
    if ($val === null) { return null; }
    $str = trim((string) $val);
    if ($str === '' || $str === '-') { return null; }
    if (strpos($str, ',') !== false && strpos($str, '.') !== false) {
        $str = str_replace(['.', ','], ['', '.'], $str);
    } elseif (strpos($str, ',') !== false) {
        $str = str_replace(',', '.', $str);
    }
    return is_numeric($str) ? (float) $str : null;
}

/** Kebun = angka di depan kode lokasi (017A, 017F -> kebun 017). Bila tidak ada angka, pakai kode lokasi utuh. */
function kalKebun(string $lokasi): string {
    return preg_match('/^\s*(\d+)/', $lokasi, $m) ? $m[1] : trim($lokasi);
}

function kalMedian(array $angka): float {
    $angka = array_values($angka);
    sort($angka);
    $n = count($angka);
    if ($n === 0) {
        return 0.0;
    }
    $mid = intdiv($n, 2);
    return ($n % 2) ? (float) $angka[$mid] : ((float) $angka[$mid - 1] + (float) $angka[$mid]) / 2;
}

/** Tanggal 'Y-m-d' -> DateTimeImmutable jam 00:00 (tanpa jam saat ini, agar perbandingan hari akurat). */
function kalTanggal(?string $ymd): ?DateTimeImmutable {
    if ($ymd === null || !preg_match('/^(\d{4})-(\d{2})-(\d{2})/', trim($ymd), $m)) {
        return null;
    }
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $m[1] . '-' . $m[2] . '-' . $m[3]);
    return $dt ?: null;
}

/** Hari kerja = bukan Minggu dan bukan libur nasional / cuti bersama. */
function kalHariKerja(DateTimeImmutable $d, array $libur): bool {
    return $d->format('N') !== '7' && !isset($libur[$d->format('Y-m-d')]);
}

function kalAdaTabel(PDO $pdo, string $tabel): bool {
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?");
        $st->execute([$tabel]);
        return (int) $st->fetchColumn() > 0;
    } catch (Throwable $e) {
        return false;
    }
}

function kalKolomTabel(PDO $pdo, string $tabel): array {
    try {
        return $pdo->query("SHOW COLUMNS FROM `{$tabel}`")->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        return [];
    }
}

function kalLabelBulan(DateTimeImmutable $awalBulan): string {
    $nama = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];
    $bln = (int) $awalBulan->format('n');
    return ($nama[$bln] ?? $awalBulan->format('M')) . ' ' . $awalBulan->format('Y');
}

/**
 * Bangun array sel kalender lengkap (termasuk offset kosong awal bulan Min=0..Sab=6)
 * agar frontend selalu bisa menggambar tanggal meski $hari kosong.
 */
function kalBangunGridBulan(DateTimeImmutable $awalBulan, string $hariIniStr, array $hari, array $libur): array {
    $daysInMonth = (int) $awalBulan->format('t');
    $firstDow = (int) $awalBulan->format('w'); // 0 = Min, 6 = Sab
    $grid = [];

    for ($i = 0; $i < $firstDow; $i++) {
        $grid[] = [
            'empty'      => true,
            'tanggal'    => null,
            'hari_angka' => null,
            'status'     => 'kosong',
            'items'      => [],
        ];
    }

    for ($d = 1; $d <= $daysInMonth; $d++) {
        $dt = $awalBulan->setDate((int) $awalBulan->format('Y'), (int) $awalBulan->format('n'), $d);
        $ymd = $dt->format('Y-m-d');
        $dow = (int) $dt->format('w');
        $items = $hari[$ymd] ?? [];
        $isLibur = ($dow === 0) || isset($libur[$ymd]);

        $adaRealisasi = false;
        $adaRencana = false;
        foreach ($items as $it) {
            if (($it['j'] ?? '') === 'realisasi') { $adaRealisasi = true; }
            if (($it['j'] ?? '') === 'rencana')   { $adaRencana = true; }
        }

        $status = 'kosong';
        if ($isLibur) {
            $status = 'merah';
        } elseif ($adaRealisasi) {
            $status = 'hijau';
        } elseif ($adaRencana) {
            $status = 'kuning';
        } elseif ($ymd < $hariIniStr) {
            $status = 'terlambat';
        }

        $grid[] = [
            'empty'        => false,
            'tanggal'      => $ymd,
            'hari_angka'   => $d,
            'dow'          => $dow,
            'is_holiday'   => isset($libur[$ymd]),
            'holiday_name' => $libur[$ymd] ?? null,
            'is_today'     => ($ymd === $hariIniStr),
            'status'       => $status,
            'items'        => $items,
        ];
    }

    return $grid;
}

/**
 * Peta lokasi (UPPER(TRIM)) => daftar nama kasbun unik, tanpa merusak jika tabel/kolom berbeda.
 * @return array<string, string[]>
 */
function kalPetaKasbunLokasi(PDO $pdo): array {
    $peta = [];
    try {
        if (!kalAdaTabel($pdo, 'kasbun') || !kalAdaTabel($pdo, 'kasbun_lokasi')) {
            return $peta;
        }
        $colsKb = kalKolomTabel($pdo, 'kasbun');
        $colsKl = kalKolomTabel($pdo, 'kasbun_lokasi');
        if (!in_array('id', $colsKb, true) || !in_array('kasbun_id', $colsKl, true) || !in_array('lokasi', $colsKl, true)) {
            return $peta;
        }

        $hasNamaKb = in_array('nama_kasbun', $colsKb, true);
        $hasKodeKb = in_array('kode_kasbun', $colsKb, true);
        $hasUserId = in_array('user_id', $colsKb, true);

        $joinUsers = '';
        $exprUser = "''";
        if ($hasUserId && kalAdaTabel($pdo, 'users')) {
            $colsU = kalKolomTabel($pdo, 'users');
            $hasNamaLengkap = in_array('nama_lengkap', $colsU, true);
            $hasUsername = in_array('username', $colsU, true);
            if ($hasNamaLengkap || $hasUsername) {
                $joinUsers = 'LEFT JOIN users u ON u.id = k.user_id';
                if ($hasNamaLengkap && $hasUsername) {
                    $exprUser = "COALESCE(NULLIF(TRIM(u.nama_lengkap), ''), NULLIF(TRIM(u.username), ''), '')";
                } elseif ($hasNamaLengkap) {
                    $exprUser = "COALESCE(NULLIF(TRIM(u.nama_lengkap), ''), '')";
                } else {
                    $exprUser = "COALESCE(NULLIF(TRIM(u.username), ''), '')";
                }
            }
        }

        $exprKb = $hasNamaKb ? "NULLIF(TRIM(k.nama_kasbun), '')" : 'NULL';
        $exprKode = $hasKodeKb ? "NULLIF(TRIM(k.kode_kasbun), '')" : 'NULL';
        $namaExpr = "COALESCE({$exprKb}, NULLIF({$exprUser}, ''), {$exprKode}, CONCAT('Kasbun #', k.id))";

        $sql = "
            SELECT UPPER(TRIM(kl.lokasi)) AS lok, {$namaExpr} AS nama_kasbun
            FROM kasbun_lokasi kl
            INNER JOIN kasbun k ON k.id = kl.kasbun_id
            {$joinUsers}
            WHERE TRIM(kl.lokasi) <> ''
        ";
        foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $lok = strtoupper(trim((string) ($row['lok'] ?? '')));
            $nama = trim((string) ($row['nama_kasbun'] ?? ''));
            if ($lok === '' || $nama === '') {
                continue;
            }
            if (!isset($peta[$lok])) {
                $peta[$lok] = [];
            }
            if (!in_array($nama, $peta[$lok], true)) {
                $peta[$lok][] = $nama;
            }
        }
    } catch (Throwable $e) {
        return [];
    }
    return $peta;
}

/**
 * @param string $colTgl   ekspresi SQL tanggal realisasi (dari deteksiKolomTanggal di index.php)
 * @param string $bulan    'YYYY-MM' bulan yang ditampilkan
 * @param int    $siklus   siklus standar (hari)
 * @return array{bulan:string,label_bulan:string,hari_ini:string,siklus:int,ringkas:array,hari:array,grid:array}
 */
function ambilKalenderRencana(PDO $pdo, string $colTgl, string $bulan, string $wilayah, string $aktivitas, int $siklus, ?DateTimeImmutable $hariIni = null, array $libur = [], array $opsi = []): array {
    $hariIni = $hariIni ?: new DateTimeImmutable('today');
    $siklus  = $siklus > 0 ? $siklus : 30;
    $colTgl  = trim($colTgl) !== '' ? $colTgl : 'a.tanggal';

    // Antrian mandor per kebun BELUM aktif: pembagian lokasi ke kebun belum diketahui.
    // Aktifkan dengan $opsi['antri'] = true setelah ada daftar lokasi tiap kebun (lihat kalKebun()).
    $mandor    = !empty($opsi['antri']) ? max(1, min(3, (int) ($opsi['mandor'] ?? KAL_MANDOR_DEFAULT))) : 99;
    $tkGlobal  = max(0.0, (float) ($opsi['tk_global'] ?? 0));          // TK berangkat per hari untuk semua lokasi (0 = pakai histori)
    $tkLokasi  = is_array($opsi['tk_lokasi'] ?? null) ? $opsi['tk_lokasi'] : [];   // "wilayah|lokasi|aktivitas" => TK per hari
    $wilayahId = (isset($opsi['wilayah_id']) && is_numeric($opsi['wilayah_id'])) ? (int) $opsi['wilayah_id'] : 0;

    $awalBulan = DateTimeImmutable::createFromFormat('!Y-m', $bulan);
    if ($awalBulan === false) {
        $awalBulan = $hariIni->modify('first day of this month');
        $bulan = $awalBulan->format('Y-m');
    }
    $akhirBulan = $awalBulan->modify('last day of this month');
    $awalStr  = $awalBulan->format('Y-m-d');
    $akhirStr = $akhirBulan->format('Y-m-d');
    $hariIniStr = $hariIni->format('Y-m-d');
    $batasRencana = $hariIni->modify('+' . KAL_BATAS_RENCANA_HARI . ' days');
    $labelBulan = kalLabelBulan($awalBulan);

    $petaKasbunLokasi = kalPetaKasbunLokasi($pdo);
    $labelKasbunLokasi = function (string $lokasi) use ($petaKasbunLokasi): string {
        $k = strtoupper(trim($lokasi));
        if ($k === '' || empty($petaKasbunLokasi[$k])) {
            return '';
        }
        return implode(', ', $petaKasbunLokasi[$k]);
    };

    $lokasiKasbunFilter = (!empty($opsi['lokasi_kasbun']) && is_array($opsi['lokasi_kasbun']))
        ? array_flip(array_filter(array_map(fn($x) => strtoupper(trim((string) $x)), $opsi['lokasi_kasbun'])))
        : null;

    $kolomAct = kalKolomTabel($pdo, 'activities');
    $adaKolWilayahAct = in_array('wilayah_id', $kolomAct, true);

    $kolomSap = kalKolomTabel($pdo, 'sap_records');
    $colKode = in_array('kode_bahan', $kolomSap, true) ? 'sr.kode_bahan' : 'NULL';
    $colDesc = in_array('deskripsi_bahan', $kolomSap, true) ? 'sr.deskripsi_bahan' : 'NULL';
    $colQty  = in_array('resource_qty', $kolomSap, true)
        ? 'sr.resource_qty'
        : (in_array('resource_bahan_alat', $kolomSap, true)
            ? 'sr.resource_bahan_alat'
            : (in_array('qty_resource', $kolomSap, true) ? 'sr.qty_resource' : 'NULL'));
    $colUom  = in_array('resource_uom', $kolomSap, true)
        ? 'sr.resource_uom'
        : (in_array('resource_bahan_alat_uom', $kolomSap, true)
            ? 'sr.resource_bahan_alat_uom'
            : (in_array('uom', $kolomSap, true) ? 'sr.uom' : 'NULL'));

    $joinSap = kalAdaTabel($pdo, 'sap_records') ? 'LEFT JOIN sap_records sr ON sr.activity_id = a.id' : '';
    if ($joinSap === '') {
        $colKode = 'NULL';
        $colDesc = 'NULL';
        $colQty  = 'NULL';
        $colUom  = 'NULL';
    }

    $where = [
        "{$colTgl} IS NOT NULL",
        "TRIM(CAST({$colTgl} AS CHAR)) <> ''",
        "TRIM(CAST({$colTgl} AS CHAR)) NOT LIKE '0000-00-00%'",
    ];
    $params = [];

    if ($adaKolWilayahAct && $wilayahId >= 1 && $wilayahId <= 7) {
        $where[] = 'a.wilayah_id = :wilayah_id';
        $params['wilayah_id'] = $wilayahId;
    }

    if ($wilayah !== '' && stripos($wilayah, 'semua') === false && strtoupper(trim($wilayah)) !== 'AP1') {
        $where[] = 'TRIM(a.wilayah) = :wilayah';
        $params['wilayah'] = trim($wilayah);
    }
    if ($aktivitas !== '' && stripos($aktivitas, 'semua') === false) {
        $where[] = 'TRIM(a.deskripsi) = :aktivitas';
        $params['aktivitas'] = trim($aktivitas);
    }

    $kelompok = [];
    try {
        $stmt = $pdo->prepare("
            SELECT TRIM(a.wilayah) AS wilayah, TRIM(a.lokasi) AS lokasi, TRIM(a.deskripsi) AS deskripsi,
                   TRIM(a.kode_aktivitas) AS kode, DATE({$colTgl}) AS tgl,
                   {$colKode} AS kode_bahan, {$colDesc} AS deskripsi_bahan, {$colQty} AS qty_val, {$colUom} AS uom_val
            FROM activities a
            {$joinSap}
            WHERE " . implode(' AND ', $where) . "
        ");
        $stmt->execute($params);

        $cacheKbNama = [];
        $kodeKasbunList = is_array($lokasiKasbunFilter) ? array_keys($lokasiKasbunFilter) : null;

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $tgl = kalTanggal($r['tgl'] ?? null);
            if ($tgl === null || $tgl > $hariIni) {
                continue;   // hanya histori sampai hari ini
            }

            $lokTrim  = trim((string) ($r['lokasi'] ?? ''));
            $lokUpper = strtoupper($lokTrim);

            if ($kodeKasbunList !== null) {
                $cocok = isset($lokasiKasbunFilter[$lokUpper]);
                if (!$cocok && $lokUpper !== '') {
                    foreach ($kodeKasbunList as $kodeKb) {
                        if ($kodeKb !== '' && (str_starts_with($lokUpper, $kodeKb) || str_starts_with($kodeKb, $lokUpper))) {
                            $cocok = true;
                            break;
                        }
                    }
                }
                if (!$cocok) {
                    continue;
                }
            }

            if (!array_key_exists($lokUpper, $cacheKbNama)) {
                $cacheKbNama[$lokUpper] = $labelKasbunLokasi($lokTrim);
            }

            $wilTrim = trim((string) ($r['wilayah'] ?? ''));
            $aktTrim = trim((string) ($r['deskripsi'] ?? ''));
            $kodTrim = trim((string) ($r['kode'] ?? ''));
            $key = $wilTrim . '|' . $lokTrim . '|' . $kodTrim . '|' . $aktTrim;

            if (!isset($kelompok[$key])) {
                $kelompok[$key] = [
                    'w'       => $wilTrim,
                    'l'       => $lokTrim,
                    'kb_nama' => $cacheKbNama[$lokUpper],
                    'a'       => $aktTrim,
                    'tgl'     => [],
                    'tk'      => [],
                ];
            }

            $ymd = $tgl->format('Y-m-d');
            $kelompok[$key]['tgl'][$ymd] = $tgl;
            $kelompok[$key]['tk'][$ymd] = $kelompok[$key]['tk'][$ymd] ?? 0.0;

            $kodeBahan = strtoupper(trim((string) ($r['kode_bahan'] ?? '')));
            $uomVal    = strtoupper(trim((string) ($r['uom_val'] ?? '')));
            $descBahan = strtolower((string) ($r['deskripsi_bahan'] ?? ''));
            $isTK = $kodeBahan === 'TK' || $uomVal === 'PRS' || strpos($descBahan, 'tenaga kerja') !== false;

            $qty = kalAngka($r['qty_val'] ?? null);
            if ($isTK && $qty !== null && $qty > 0) {
                $kelompok[$key]['tk'][$ymd] += $qty;
            }
        }
    } catch (Throwable $e) {
        $kelompok = [];
    }

    $hari = [];
    $terlambat = [];   // blok yang seharusnya sudah mulai tapi belum ada realisasi (TIDAK digambar per tanggal)
    $tambah = function (string $ymd, array $e) use (&$hari, $awalStr, $akhirStr) {
        if ($ymd < $awalStr || $ymd > $akhirStr) {
            return;
        }
        $hari[$ymd][] = $e;
    };
    $hariKerjaBerikut = function (DateTimeImmutable $d) use ($libur): DateTimeImmutable {
        for ($g = 0; $g < 60 && !kalHariKerja($d, $libur); $g++) {
            $d = $d->modify('+1 day');
        }
        return $d;
    };
    // n hari kerja berurutan mulai dari $mulai (yang sudah hari kerja)
    $daftarHariKerja = function (DateTimeImmutable $mulai, int $n) use ($libur): array {
        $out = [];
        $d = $mulai;
        for ($g = 0; count($out) < $n && $g < 400; $g++) {
            if (kalHariKerja($d, $libur)) { $out[] = $d; }
            $d = $d->modify('+1 day');
        }
        return $out;
    };

    $jobs = [];   // rencana yang akan dijadwalkan (dengan antrian mandor)

    foreach ($kelompok as $kg) {
        ksort($kg['tgl']);
        $daftar = array_values($kg['tgl']);
        if (empty($daftar)) {
            continue;
        }

        // Pecah menjadi rangkaian pekerjaan
        $episodes = [[$daftar[0]]];
        for ($i = 1, $n = count($daftar); $i < $n; $i++) {
            $gap = (int) $daftar[$i - 1]->diff($daftar[$i])->days;
            if ($gap <= KAL_TOLERANSI_JEDA_HARI) {
                $episodes[count($episodes) - 1][] = $daftar[$i];
            } else {
                $episodes[] = [$daftar[$i]];
            }
        }
        $totalEp = [];   // total TK tiap rangkaian
        foreach ($episodes as $ep) {
            $t = 0.0;
            foreach ($ep as $dt) { $t += $kg['tk'][$dt->format('Y-m-d')] ?? 0.0; }
            $totalEp[] = $t;
        }

        // Realisasi: tiap hari kerja ditulis lengkap dengan TK hari itu dan total TK rangkaian
        foreach ($episodes as $ie => $ep) {
            $jml = count($ep);
            foreach ($ep as $idx => $dt) {
                $ymd = $dt->format('Y-m-d');
                $tambah($ymd, [
                    'l'       => $kg['l'],
                    'kb_nama' => $kg['kb_nama'],
                    'w'       => $kg['w'],
                    'a'       => $kg['a'],
                    'j'       => 'realisasi',
                    'k'       => $idx + 1,
                    'd'       => $jml,
                    'm'       => $ep[0]->format('Y-m-d'),
                    'h'       => '',
                    'tk'      => (int) round($kg['tk'][$ymd] ?? 0),
                    'tkt'     => (int) round($totalEp[$ie]),
                ]);
            }
        }

        // Dasar rencana: rangkaian terakhir
        $epTerakhir = $episodes[count($episodes) - 1];
        $mulaiHist  = $epTerakhir[0];
        $durasiList = [];
        $spanList   = [];
        foreach ($episodes as $ep) {
            $durasiList[] = count($ep);
            $spanList[]   = (int) $ep[0]->diff($ep[count($ep) - 1])->days;
        }
        $durasiF = max(1, (int) round(kalMedian(array_slice($durasiList, -KAL_JUMLAH_SIKLUS_ACUAN))));
        $spanF   = max($durasiF - 1, (int) round(kalMedian(array_slice($spanList, -KAL_JUMLAH_SIKLUS_ACUAN))));
        $panjang = $spanF + 1;   // jumlah hari kerja berurutan yang ditulis di kalender

        $tkPositif = array_values(array_filter(array_slice($totalEp, -KAL_JUMLAH_SIKLUS_ACUAN), fn($v) => $v > 0));
        $tkAcuan   = !empty($tkPositif) ? (int) ceil(array_sum($tkPositif) / count($tkPositif)) : 0;
        $tkTerakhir = (int) round($totalEp[count($totalEp) - 1]);
        $durTerakhir = count($epTerakhir);

        $mulai1 = $mulaiHist->modify('+' . $siklus . ' days');
        if ($mulai1 < $hariIni) {
            // TERLAMBAT: seharusnya sudah mulai, belum ada realisasi (tidak dilanjutkan ke siklus berikutnya)
            $hariTelat = (int) $mulai1->diff($hariIni)->days;
            if ($hariTelat > KAL_BATAS_TERLAMBAT_HARI) {
                continue;
            }
            $terlambat[] = [
                'l'       => $kg['l'],
                'kb_nama' => $kg['kb_nama'],
                'w'       => $kg['w'],
                'a'       => $kg['a'],
                'sejak'   => $mulai1->format('Y-m-d'),
                'hari'    => $hariTelat,
                'd'       => $panjang,
                'h'       => $mulaiHist->format('Y-m-d'),
                'tkt'     => $tkTerakhir,
                'tka'     => $tkAcuan,
                'dtk'     => $durTerakhir,
            ];
            continue;
        }

        $kunciLok = $kg['w'] . '|' . $kg['l'] . '|' . $kg['a'];
        for ($putaran = 1; $putaran <= KAL_MAKS_SIKLUS_KE_DEPAN; $putaran++) {
            $mulai = $mulaiHist->modify('+' . ($putaran * $siklus) . ' days');
            if ($mulai > $batasRencana) {
                break;
            }
            $jobs[] = [
                'kg'           => $kg,
                'kunci'        => $kunciLok,
                'grup'         => $kg['w'] . '|' . kalKebun($kg['l']) . '|' . $kg['a'],
                'siklus_mulai' => $mulai,
                'hist'         => $mulaiHist->format('Y-m-d'),
                'panjang'      => $panjang,
                'tka'          => $tkAcuan,
                'tk_prev'      => $tkTerakhir,
                'dur_prev'     => $durTerakhir,
            ];
        }
    }

    // ---- Penjadwalan rencana: tiap kebun (angka depan kode lokasi) + aktivitas hanya $mandor lokasi per hari ----
    usort($jobs, function ($x, $y) {
        $c = $x['siklus_mulai'] <=> $y['siklus_mulai'];
        return $c !== 0 ? $c : strnatcasecmp($x['kg']['l'], $y['kg']['l']);
    });
    $terpakai = [];   // grup => tanggal => jumlah lokasi yang sedang dikerjakan
    foreach ($jobs as $jb) {
        $kg = $jb['kg'];
        $tkt = (int) $jb['tka'];
        $tkHariAcuan = $tkt > 0 ? $tkt / $jb['panjang'] : 0;
        $tkHariPakai = 0.0;
        if (isset($tkLokasi[$jb['kunci']]) && (float) $tkLokasi[$jb['kunci']] > 0) {
            $tkHariPakai = (float) $tkLokasi[$jb['kunci']];
        } elseif ($tkGlobal > 0) {
            $tkHariPakai = $tkGlobal;
        }
        $durasi = $jb['panjang'];
        $custom = false;
        if ($tkHariPakai > 0 && $tkt > 0) {
            $durasi = max(1, min(KAL_MAKS_DURASI_HARI, (int) ceil($tkt / $tkHariPakai)));
            $custom = true;
        }

        // Tanpa antrian & tanpa perubahan TK (dasar pembanding +/- hari)
        $mulaiDasar = $hariKerjaBerikut($jb['siklus_mulai']);
        $hkDasar = $daftarHariKerja($mulaiDasar, $jb['panjang']);
        $selesaiDasar = $hkDasar ? end($hkDasar) : $mulaiDasar;

        // Cari hari mulai paling awal yang semua hari kerjanya masih punya slot mandor
        $d = $mulaiDasar;
        $hk = [];
        for ($g = 0; $g < 400; $g++) {
            if (!kalHariKerja($d, $libur)) { $d = $d->modify('+1 day'); continue; }
            $hk = $daftarHariKerja($d, $durasi);
            $muat = true;
            foreach ($hk as $x) {
                if (($terpakai[$jb['grup']][$x->format('Y-m-d')] ?? 0) >= $mandor) { $muat = false; break; }
            }
            if ($muat) { break; }
            $d = $d->modify('+1 day');
        }
        if (!$hk) { continue; }
        foreach ($hk as $x) {
            $k = $x->format('Y-m-d');
            $terpakai[$jb['grup']][$k] = ($terpakai[$jb['grup']][$k] ?? 0) + 1;
        }
        $mulaiAktual = $hk[0];
        $selesaiAktual = end($hk);
        $geserMulai = (int) $mulaiDasar->diff($mulaiAktual)->format('%r%a');
        $deltaSelesai = (int) $selesaiDasar->diff($selesaiAktual)->format('%r%a');

        // Bagi TK ke hari-hari kerja (sisa dibagi ke hari awal)
        $dasarHari = $tkt > 0 ? intdiv($tkt, $durasi) : 0;
        $sisa = $tkt > 0 ? $tkt - $dasarHari * $durasi : 0;
        foreach ($hk as $idx => $x) {
            $tambah($x->format('Y-m-d'), [
                'l'       => $kg['l'],
                'kb_nama' => $kg['kb_nama'],
                'w'       => $kg['w'],
                'a'       => $kg['a'],
                'j'       => 'rencana',
                'k'       => $idx + 1,
                'd'       => $durasi,
                'm'       => $mulaiAktual->format('Y-m-d'),
                'h'       => $jb['hist'],
                's'       => $jb['siklus_mulai']->format('Y-m-d'),
                'tk'      => $dasarHari + ($idx < $sisa ? 1 : 0),
                'tkt'     => $tkt,
                'tkh'     => $tkHariAcuan > 0 ? round($tkHariAcuan, 1) : 0,
                'dur0'    => $jb['panjang'],
                'tkp'     => $jb['tk_prev'],
                'durp'    => $jb['dur_prev'],
                'gm'      => $geserMulai,
                'gs'      => $deltaSelesai,
                'c'       => $custom ? 1 : 0,
                'u'       => $jb['kunci'],
                'kb'      => kalKebun($kg['l']),
                'sel'     => $selesaiAktual->format('Y-m-d'),
            ]);
        }
    }

    // Urut dalam satu hari: kasbun (jika ada), aktivitas, lalu lokasi (urutan alami: 013A, 013B, 014C ...)
    foreach ($hari as &$daftarHari) {
        usort($daftarHari, function ($x, $y) {
            $kb = strnatcasecmp((string) ($x['kb_nama'] ?? ''), (string) ($y['kb_nama'] ?? ''));
            if ($kb !== 0) { return $kb; }
            $c = strnatcasecmp($x['a'], $y['a']);
            return $c !== 0 ? $c : strnatcasecmp($x['l'], $y['l']);
        });
    }
    unset($daftarHari);
    ksort($hari);

    // Ringkasan = jumlah BLOK (lokasi + aktivitas) berbeda pada bulan ini, bukan jumlah baris per tanggal
    $blok = ['realisasi' => [], 'rencana' => []];
    $mundur = 0; $maju = 0;
    foreach ($hari as $daftarHari) {
        foreach ($daftarHari as $e) {
            $mRef = $e['m'] ?? '';
            $kb = $e['w'] . '|' . $e['l'] . '|' . $e['a'] . '|' . $mRef;
            if (!isset($blok[$e['j']][$kb]) && $e['j'] === 'rencana') {
                $gs = (int) ($e['gs'] ?? 0);
                if ($gs > 0) { $mundur++; } elseif ($gs < 0) { $maju++; }
            }
            $blok[$e['j']][$kb] = true;
        }
    }
    $ringkas = [
        'realisasi' => count($blok['realisasi']),
        'rencana'   => count($blok['rencana']),
        'terlambat' => count($terlambat),
        'mundur'    => $mundur,
        'maju'      => $maju,
    ];
    usort($terlambat, fn($x, $y) => $y['hari'] <=> $x['hari']);

    $liburBulan = array_filter($libur, fn($tgl) => $tgl >= $awalStr && $tgl <= $akhirStr, ARRAY_FILTER_USE_KEY);
    $grid = kalBangunGridBulan($awalBulan, $hariIniStr, $hari, $liburBulan);

    return [
        'bulan'         => $bulan,
        'label_bulan'   => $labelBulan,
        'first_dow'     => (int) $awalBulan->format('w'),
        'days_in_month' => (int) $awalBulan->format('t'),
        'hari_ini'      => $hariIniStr,
        'siklus'        => $siklus,
        'mandor'        => $mandor,
        'ringkas'       => $ringkas,
        'hari'          => $hari,
        'grid'          => $grid,
        'terlambat'     => $terlambat,
        'batas_rencana' => $batasRencana->format('Y-m-d'),
        'libur'         => $liburBulan,
    ];
}

// Jika file ini dipanggil langsung via HTTP (bukan di-include oleh index.php), balas JSON bersih
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
    }
    $pdo = null;
    foreach ([__DIR__ . '/config/database.php', __DIR__ . '/koneksi.php', __DIR__ . '/db.php'] as $cand) {
        if (is_file($cand)) {
            require_once $cand;
            if (isset($pdo) && $pdo instanceof PDO) {
                break;
            }
        }
    }
    if (!($pdo instanceof PDO)) {
        try {
            $pdo = new PDO(
                'mysql:host=' . (getenv('DB_HOST') ?: '127.0.0.1') . ';dbname=' . (getenv('DB_NAME') ?: 'aktivitas_wilayah2') . ';charset=utf8mb4',
                getenv('DB_USER') ?: 'root',
                getenv('DB_PASS') ?: '',
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
            );
        } catch (Throwable $e) {
            $awal = DateTimeImmutable::createFromFormat('!Y-m', (string) ($_GET['bulan'] ?? $_GET['month'] ?? date('Y-m')))
                ?: (new DateTimeImmutable('today'))->modify('first day of this month');
            echo json_encode([
                'ok'            => false,
                'message'       => 'Koneksi DB gagal: ' . $e->getMessage(),
                'bulan'         => $awal->format('Y-m'),
                'label_bulan'   => kalLabelBulan($awal),
                'first_dow'     => (int) $awal->format('w'),
                'days_in_month' => (int) $awal->format('t'),
                'hari_ini'      => (new DateTimeImmutable('today'))->format('Y-m-d'),
                'grid'          => kalBangunGridBulan($awal, (new DateTimeImmutable('today'))->format('Y-m-d'), [], []),
                'hari'          => [],
                'ringkas'       => ['realisasi' => 0, 'rencana' => 0, 'terlambat' => 0, 'mundur' => 0, 'maju' => 0],
                'terlambat'     => [],
            ]);
            exit;
        }
    }

    $scopeFile = __DIR__ . '/includes/scope_wilayah.php';
    if (is_file($scopeFile)) {
        require_once $scopeFile;
    }

    $bulan     = (string) ($_GET['bulan'] ?? $_GET['month'] ?? date('Y-m'));
    $wilayah   = (string) ($_GET['wilayah'] ?? '');
    $aktivitas = (string) ($_GET['aktivitas'] ?? '');
    $siklus    = (int) ($_GET['siklus'] ?? 30);
    $colTgl    = (string) ($_GET['col_tgl'] ?? 'a.tanggal');
    $opsiHttp  = [];
    if (function_exists('resolveWilayahAktifId')) {
        $opsiHttp['wilayah_id'] = resolveWilayahAktifId($pdo);
    }

    $data = ambilKalenderRencana($pdo, $colTgl, $bulan, $wilayah, $aktivitas, $siklus, null, [], $opsiHttp);
    $data['ok'] = true;
    echo json_encode($data);
    exit;
}