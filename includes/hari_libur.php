<?php
/**
 * Daftar libur nasional + cuti bersama (SKB 3 Menteri) 2026 dan 2027.
 * Dipakai bersama oleh kalender dashboard (index.php) dan simulasi (forecast.php).
 * Hari Minggu TIDAK perlu ditulis di sini, otomatis dianggap libur.
 * Tambah/ubah tanggal di bawah bila ada penetapan baru: 'YYYY-MM-DD' => 'Nama libur'.
 * Setiap akhir tahun (setelah SKB 3 Menteri tahun berikutnya terbit) tambahkan daftar tahun itu di sini.
 * Sumber 2026: SKB 3 Menteri (via Katadata); 2027: SKB 3 Menteri (Setneg, dicocokkan dengan kalenderlibur.id).
 */
// Pengaturan pengambilan libur otomatis dari internet (hanya untuk tahun yang belum ada di daftar manual).
// Matikan dengan: define('HARI_LIBUR_ONLINE', false); sebelum file ini dimuat.
if (!defined('HARI_LIBUR_ONLINE'))    { define('HARI_LIBUR_ONLINE', true); }
if (!defined('HARI_LIBUR_API_URL'))   { define('HARI_LIBUR_API_URL', 'https://api-hari-libur.com/api?year=%d'); }
if (!defined('HARI_LIBUR_CACHE_HARI')) { define('HARI_LIBUR_CACHE_HARI', 7); }      // data online disimpan sekian hari
if (!defined('HARI_LIBUR_TIMEOUT'))   { define('HARI_LIBUR_TIMEOUT', 4); }          // detik, maksimal menunggu internet

if (!function_exists('hariLiburFolderCache')) {
    function hariLiburFolderCache(): string {
        $dir = __DIR__ . '/cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return is_dir($dir) && is_writable($dir) ? $dir : sys_get_temp_dir();
    }
}

if (!function_exists('hariLiburAmbilUrl')) {
    function hariLiburAmbilUrl(string $url): ?string {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => HARI_LIBUR_TIMEOUT,
                CURLOPT_TIMEOUT        => HARI_LIBUR_TIMEOUT,
                CURLOPT_HTTPHEADER     => ['Accept: application/json'],
            ]);
            $hasil = curl_exec($ch);
            $kode  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            return ($hasil !== false && $kode >= 200 && $kode < 300) ? (string) $hasil : null;
        }
        $ctx = stream_context_create(['http' => ['timeout' => HARI_LIBUR_TIMEOUT, 'header' => "Accept: application/json\r\n"]]);
        $hasil = @file_get_contents($url, false, $ctx);
        return $hasil === false ? null : (string) $hasil;
    }
}

if (!function_exists('hariLiburBacaCache')) {
    function hariLiburBacaCache(string $file): array {
        $data = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        return is_array($data) ? $data : [];
    }
}

if (!function_exists('hariLiburOnline')) {
    /**
     * Libur nasional satu tahun dari internet (['YYYY-MM-DD' => nama]).
     * Aman: hasil disimpan di cache; bila internet/layanan gagal dipakai cache lama, dan bila tidak ada
     * cache hasilnya kosong (halaman tetap jalan). Setelah gagal, tidak dicoba lagi selama 6 jam.
     */
    function hariLiburOnline(int $tahun): array {
        if (!HARI_LIBUR_ONLINE) {
            return [];
        }
        $dir   = hariLiburFolderCache();
        $file  = $dir . '/hari_libur_' . $tahun . '.json';
        $gagal = $dir . '/hari_libur_' . $tahun . '.gagal';

        if (is_file($file) && filemtime($file) > time() - HARI_LIBUR_CACHE_HARI * 86400) {
            return hariLiburBacaCache($file);
        }
        if (is_file($gagal) && filemtime($gagal) > time() - 6 * 3600) {
            return hariLiburBacaCache($file);   // baru gagal: pakai cache lama (kalau ada), jangan menunggu internet lagi
        }

        $json = hariLiburAmbilUrl(sprintf(HARI_LIBUR_API_URL, $tahun));
        $baris = $json !== null ? json_decode($json, true) : null;
        $hasil = [];
        if (is_array($baris)) {
            foreach ($baris as $b) {
                $tgl = is_array($b) ? (string) ($b['date'] ?? '') : '';
                // hanya libur nasional (daftar online juga memuat hari peringatan biasa)
                if (preg_match('/^' . $tahun . '-\d{2}-\d{2}$/', $tgl) && !empty($b['is_national_holiday'])) {
                    $hasil[$tgl] = trim((string) ($b['name'] ?? 'Libur Nasional'));
                }
            }
        }
        if ($hasil) {
            ksort($hasil);
            @file_put_contents($file, json_encode($hasil, JSON_UNESCAPED_UNICODE), LOCK_EX);
            @unlink($gagal);
            return $hasil;
        }
        @touch($gagal);
        return hariLiburBacaCache($file);
    }
}

if (!function_exists('daftarHariLibur')) {
    function daftarHariLibur(): array {
        static $memo = null;
        if ($memo !== null) {
            return $memo;
        }
        $daftar = [
            // 2026
            '2026-01-01' => 'Tahun Baru 2026',
            '2026-01-16' => 'Isra Mikraj',
            '2026-02-16' => 'Cuti Bersama Imlek',
            '2026-02-17' => 'Tahun Baru Imlek',
            '2026-03-18' => 'Cuti Bersama Nyepi',
            '2026-03-19' => 'Hari Raya Nyepi',
            '2026-03-20' => 'Cuti Bersama Idulfitri',
            '2026-03-21' => 'Idulfitri 1447 H',
            '2026-03-22' => 'Idulfitri 1447 H',
            '2026-03-23' => 'Cuti Bersama Idulfitri',
            '2026-03-24' => 'Cuti Bersama Idulfitri',
            '2026-04-03' => 'Wafat Yesus Kristus',
            '2026-04-05' => 'Paskah',
            '2026-05-01' => 'Hari Buruh',
            '2026-05-14' => 'Kenaikan Yesus Kristus',
            '2026-05-15' => 'Cuti Bersama Kenaikan Yesus',
            '2026-05-27' => 'Iduladha 1447 H',
            '2026-05-28' => 'Cuti Bersama Iduladha',
            '2026-05-31' => 'Waisak 2570',
            '2026-06-01' => 'Hari Lahir Pancasila',
            '2026-06-16' => 'Tahun Baru Islam 1448 H',
            '2026-08-17' => 'Hari Kemerdekaan RI',
            '2026-08-25' => 'Maulid Nabi',
            '2026-12-24' => 'Cuti Bersama Natal',
            '2026-12-25' => 'Hari Raya Natal',
            // 2027
            '2027-01-01' => 'Tahun Baru 2027',
            '2027-01-05' => 'Isra Mikraj',
            '2027-02-05' => 'Cuti Bersama Imlek',
            '2027-02-06' => 'Tahun Baru Imlek',
            '2027-03-08' => 'Hari Raya Nyepi',
            '2027-03-09' => 'Cuti Bersama Idulfitri',
            '2027-03-10' => 'Idulfitri 1448 H',
            '2027-03-11' => 'Idulfitri 1448 H',
            '2027-03-12' => 'Cuti Bersama Idulfitri',
            '2027-03-15' => 'Cuti Bersama Idulfitri',
            '2027-03-25' => 'Cuti Bersama Wafat Yesus',
            '2027-03-26' => 'Wafat Yesus Kristus',
            '2027-03-28' => 'Paskah',
            '2027-05-01' => 'Hari Buruh',
            '2027-05-06' => 'Kenaikan Yesus Kristus',
            '2027-05-17' => 'Iduladha 1448 H',
            '2027-05-18' => 'Cuti Bersama Iduladha',
            '2027-05-19' => 'Cuti Bersama Waisak',
            '2027-05-20' => 'Waisak 2571',
            '2027-06-01' => 'Hari Lahir Pancasila',
            '2027-06-06' => 'Tahun Baru Islam 1449 H',
            '2027-08-15' => 'Maulid Nabi',
            '2027-08-17' => 'Hari Kemerdekaan RI',
            '2027-12-24' => 'Cuti Bersama Natal',
            '2027-12-25' => 'Hari Raya Natal',
            '2027-12-26' => 'Isra Mikraj',
        ];

        // Urutan prioritas: (1) daftar manual di atas (SKB resmi, paling dipercaya),
        // (2) data internet untuk tahun ini & tahun depan yang belum ada di daftar manual,
        // (3) libur bertanggal TETAP (Tahun Baru, 1 Mei, 1 Jun, 17 Agu, Natal) sampai 2035.
        // Libur yang tanggalnya berubah tiap tahun dan cuti bersama hanya ikut bila ada di (1) atau (2).
        $tahunTerisi = [];
        foreach ($daftar as $tgl => $nama) {
            $tahunTerisi[(int) substr($tgl, 0, 4)] = true;
        }
        $tahunIni = (int) date('Y');
        foreach ([$tahunIni, $tahunIni + 1] as $th) {
            if (isset($tahunTerisi[$th])) {
                continue;
            }
            $online = hariLiburOnline($th);
            foreach ($online as $tgl => $nama) {
                $daftar[$tgl] = $nama;
            }
            if ($online) {
                $tahunTerisi[$th] = true;
            }
        }
        for ($th = 2026; $th <= 2035; $th++) {
            if (isset($tahunTerisi[$th])) {
                continue;
            }
            $daftar["$th-01-01"] = 'Tahun Baru ' . $th;
            $daftar["$th-05-01"] = 'Hari Buruh';
            $daftar["$th-06-01"] = 'Hari Lahir Pancasila';
            $daftar["$th-08-17"] = 'Hari Kemerdekaan RI';
            $daftar["$th-12-25"] = 'Hari Raya Natal';
        }
        ksort($daftar);
        return $memo = $daftar;
    }
}