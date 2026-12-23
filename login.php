<?php
// Gambar latar cadangan disajikan sebagai berkas SVG terpisah yang di-cache browser,
// sehingga hanya digambar sekali (tidak berat / tidak berkedip saat halaman bergulir).
if (isset($_GET['bg-art'])) {
    header('Content-Type: image/svg+xml; charset=utf-8');
    header('Cache-Control: public, max-age=604800, immutable');
    echo loginLeafArt(true);
    exit;
}

session_start();
require_once __DIR__ . '/config/database.php';

if (isset($_SESSION['user_login'])) {
    header('Location: index.php');
    exit;
}

// Pastikan tabel users tersedia di database (jika belum ada, dibuatkan otomatis)
$pdo->exec("
    CREATE TABLE IF NOT EXISTS users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(50) NOT NULL UNIQUE,
        password VARCHAR(255) NOT NULL,
        nama_lengkap VARCHAR(100) NOT NULL,
        jabatan VARCHAR(100) DEFAULT 'Staff Estate PG 1',
        role VARCHAR(50) DEFAULT '',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

// Jika tabel users masih 0 baris, buat 1 akun admin awal di database (tidak ditampilkan di layar)
$jumlahUser = (int) $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
if ($jumlahUser === 0) {
    $stmtInit = $pdo->prepare("INSERT INTO users (username, password, nama_lengkap, jabatan, role) VALUES (?, ?, ?, ?, ?)");
    $stmtInit->execute([
        'agung',
        password_hash('ggf2026', PASSWORD_DEFAULT),
        'Agung Arif',
        'Estate PG 1 — Wilayah 2',
        'kawil'
    ]);
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = (string) ($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        $error = 'Username dan password wajib diisi.';
    } else {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE username = :u LIMIT 1");
        $stmt->execute(['u' => $username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        // Mendukung password_hash() maupun plain text jika input manual lewat phpMyAdmin
        $passwordCocok = false;
        if ($user) {
            if (password_verify($password, $user['password']) || hash_equals((string)$user['password'], $password)) {
                $passwordCocok = true;
            }
        }

        if ($passwordCocok) {
            $stmtLok = $pdo->prepare("
                SELECT lokasi
                FROM user_lokasi
                WHERE user_id = :uid
                ORDER BY lokasi ASC
            ");
            $stmtLok->execute(['uid' => (int) $user['id']]);
            $daftarLokasiUser = $stmtLok->fetchAll(PDO::FETCH_COLUMN);

            $_SESSION['user_login'] = [
                'id'               => (int) $user['id'],
                'username'         => $user['username'],
                'nama'             => $user['nama_lengkap'],
                'jabatan'          => $user['jabatan'] ?: 'Estate PG 1 — Wilayah 2',
                'role'             => $user['role'] ?? '',
                'lokasi_diizinkan' => $daftarLokasiUser,
            ];
            header('Location: index.php');
            exit;
        } else {
            $error = 'Username atau password salah. Silakan periksa kembali.';
        }
    }
}

function resolveLoginLogoSrc(): ?string {
    $baseDir = __DIR__;
    $candidates = [
        'assets/js/logo-ggf.png',
        'assets/logo-ggf.png',
        'assets/img/logo-ggf.png',
        'assets/images/logo-ggf.png',
        'assets/logo-ggf.jpg',
        'assets/logo-ggf.jpeg',
        'assets/logo-ggf.webp',
    ];

    foreach ($candidates as $rel) {
        $full = $baseDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        if (is_file($full)) {
            $ver = @filemtime($full);
            return $rel . ($ver ? '?v=' . $ver : '');
        }
    }

    if (is_dir($baseDir . DIRECTORY_SEPARATOR . 'assets')) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($baseDir . DIRECTORY_SEPARATOR . 'assets', RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            if (preg_match('/^logo-ggf\.(png|jpe?g|webp)$/i', $file->getFilename())) {
                $relPath = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($baseDir) + 1));
                $ver = @filemtime($file->getPathname());
                return $relPath . ($ver ? '?v=' . $ver : '');
            }
        }
    }

    return null;
}

function resolveLoginFaviconMeta(?string $logoSrc): array {
    if ($logoSrc !== null && $logoSrc !== '') {
        $pathOnly = parse_url($logoSrc, PHP_URL_PATH) ?: $logoSrc;
        $ext = strtolower(pathinfo($pathOnly, PATHINFO_EXTENSION));
        $mimeMap = [
            'png'  => 'image/png',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'svg'  => 'image/svg+xml',
            'ico'  => 'image/x-icon',
        ];

        return [
            'href' => $logoSrc,
            'type' => $mimeMap[$ext] ?? 'image/png',
        ];
    }

    $svgFallback = 'data:image/svg+xml,' . rawurlencode(
        "<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'>"
        . "<rect width='64' height='64' rx='14' fill='#145b25'/>"
        . "<text x='32' y='40' text-anchor='middle' font-family='Arial,sans-serif' font-size='20' font-weight='700' fill='#f5b800'>GGF</text>"
        . "</svg>"
    );

    return ['href' => $svgFallback, 'type' => 'image/svg+xml'];
}

$logoSrc = resolveLoginLogoSrc();
$faviconMeta = resolveLoginFaviconMeta($logoSrc);

/**
 * Latar foto: letakkan foto kebun nanas di salah satu lokasi berikut
 * (nama file: bg-login.jpg / .jpeg / .png / .webp), otomatis terdeteksi.
 *   assets/bg-login.jpg   |   assets/img/bg-login.jpg   |   assets/images/bg-login.jpg
 * Jika tidak ada, dipakai gambar daun nanas cadangan (digambar lewat SVG).
 */
function resolveLoginBgSrc(): ?string {
    $baseDir = __DIR__;
    foreach (['assets', 'assets/img', 'assets/images', 'assets/js', 'assets/css'] as $dir) {
        foreach (['bg-login', 'login-bg', 'bg-nanas'] as $nama) {
            foreach (['jpg', 'jpeg', 'png', 'webp'] as $ext) {
                $rel  = "$dir/$nama.$ext";
                $full = $baseDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                if (is_file($full)) {
                    $ver = @filemtime($full);
                    return $rel . ($ver ? '?v=' . $ver : '');
                }
            }
        }
    }

    // Cadangan: cari di seluruh subfolder assets/ (folder mana pun)
    $scanBase = $baseDir . DIRECTORY_SEPARATOR . 'assets';
    if (is_dir($scanBase)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($scanBase, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            if (preg_match('/^(bg-login|login-bg|bg-nanas)\.(jpe?g|png|webp)$/i', $file->getFilename())) {
                $relPath = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($baseDir) + 1));
                $ver = @filemtime($file->getPathname());
                return $relPath . ($ver ? '?v=' . $ver : '');
            }
        }
    }
    return null;
}

/** Gambar cadangan: helai daun nanas bersilangan (hasil tetap sama setiap dimuat). */
function loginLeafArt(bool $mandiri = false): string {
    $seed = 20261216;
    $rnd = function () use (&$seed): float {
        $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
        return $seed / 0x7fffffff;
    };
    $rentang = function (float $a, float $b) use ($rnd): float {
        return $a + ($b - $a) * $rnd();
    };

    $warnaBelakang = ['#1f2d0c', '#283a10', '#324613', '#3d5316', '#486019'];
    $warnaDepan    = ['#4d6a1c', '#5f7a1f', '#738a22', '#8a9a26', '#a2a62b', '#b7ad30', '#c8ba3c', '#9a9a25', '#6b7f1f', '#d3c24a'];

    $helai = function (float $cx, float $cy, float $panjang, float $lebar, float $sudut, float $lengkung): string {
        $r  = deg2rad($sudut);
        $dx = cos($r);
        $dy = sin($r);
        $nx = -$dy;
        $ny = $dx;
        $bx = $cx - $dx * $panjang / 2;
        $by = $cy - $dy * $panjang / 2;
        $tx = $cx + $dx * $panjang / 2;
        $ty = $cy + $dy * $panjang / 2;
        $blx = $bx + $nx * $lebar / 2;
        $bly = $by + $ny * $lebar / 2;
        $brx = $bx - $nx * $lebar / 2;
        $bry = $by - $ny * $lebar / 2;
        $clx = $cx + $nx * ($lebar * 0.62 + $lengkung);
        $cly = $cy + $ny * ($lebar * 0.62 + $lengkung);
        $crx = $cx - $nx * ($lebar * 0.62 - $lengkung);
        $cry = $cy - $ny * ($lebar * 0.62 - $lengkung);
        return sprintf(
            'M%.0f %.0fQ%.0f %.0f %.0f %.0fQ%.0f %.0f %.0f %.0fZ',
            $blx, $bly, $clx, $cly, $tx, $ty, $crx, $cry, $brx, $bry
        );
    };

    $out  = $mandiri
        ? '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1600 1600" preserveAspectRatio="xMidYMid slice">'
        : '<svg class="bg-art" viewBox="0 0 1600 1600" preserveAspectRatio="xMidYMid slice" aria-hidden="true" focusable="false">';
    $out .= '<defs><filter id="kabur" x="-5%" y="-5%" width="110%" height="110%"><feGaussianBlur stdDeviation="3"/></filter></defs>';
    $out .= '<rect width="1600" height="1600" fill="#1d2a0d"/>';

    // Lapisan belakang: gelap & sedikit kabur (memberi kedalaman)
    $out .= '<g filter="url(#kabur)">';
    for ($i = 0; $i < 190; $i++) {
        $arah  = $rnd() < 0.55 ? -1 : 1;
        $sudut = $arah * $rentang(16, 64) + $rentang(-6, 6);
        $d = $helai($rentang(-100, 1700), $rentang(-120, 1720), $rentang(560, 1100), $rentang(16, 40), $sudut, $rentang(-14, 14));
        $out .= '<path d="' . $d . '" fill="' . $warnaBelakang[(int) ($rnd() * count($warnaBelakang))] . '" opacity="' . round($rentang(0.7, 1), 2) . '"/>';
    }
    $out .= '</g>';

    // Lapisan depan: lebih terang & tajam
    $out .= '<g>';
    for ($i = 0; $i < 520; $i++) {
        $arah  = $rnd() < 0.5 ? -1 : 1;
        $sudut = $arah * $rentang(12, 68) + $rentang(-8, 8);
        $d = $helai($rentang(-120, 1720), $rentang(-140, 1740), $rentang(420, 980), $rentang(8, 24), $sudut, $rentang(-16, 16));
        $out .= '<path d="' . $d . '" fill="' . $warnaDepan[(int) ($rnd() * count($warnaDepan))] . '" opacity="' . round($rentang(0.8, 0.98), 2) . '" stroke="rgba(255,250,190,0.16)" stroke-width="0.8"/>';
    }
    $out .= '</g></svg>';

    return $out;
}

$bgSrc = resolveLoginBgSrc();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="color-scheme" content="light dark">
    <title>Masuk | Activity Planning System — Estate Plantation Group 1</title>
    <link rel="icon" type="<?= htmlspecialchars($faviconMeta['type'], ENT_QUOTES, 'UTF-8') ?>" href="<?= htmlspecialchars($faviconMeta['href'], ENT_QUOTES, 'UTF-8') ?>">
    <link rel="shortcut icon" type="<?= htmlspecialchars($faviconMeta['type'], ENT_QUOTES, 'UTF-8') ?>" href="<?= htmlspecialchars($faviconMeta['href'], ENT_QUOTES, 'UTF-8') ?>">
    <link rel="apple-touch-icon" href="<?= htmlspecialchars($faviconMeta['href'], ENT_QUOTES, 'UTF-8') ?>">

    <!-- Terapkan tema tersimpan sebelum halaman tampil (mencegah kedip putih) -->
    <script>
    (function () {
        var theme = 'light';
        try {
            var saved = localStorage.getItem('ggf_theme');
            if (saved === 'dark' || saved === 'light') {
                theme = saved;
            } else if (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) {
                theme = 'dark';
            }
        } catch (e) {}
        document.documentElement.setAttribute('data-theme', theme);
    })();
    </script>

    <style>
        :root {
            --ggf-green: #1e7e34;
            --ggf-green-dark: #145b25;
            --ggf-green-soft: #edf6ef;
            --ggf-gold: #f5b800;
            --ggf-gold-soft: #fff8dc;
            --ggf-bg: #f6f8f6;
            --ggf-surface: #ffffff;
            --ggf-text: #1c2b22;
            --ggf-muted: #64746b;
            --ggf-line: #dce5de;

            /* Turunan untuk tema */
            --page-bg: radial-gradient(circle at top left, #eef6f0 0%, #f6f8f6 42%, #f2f6f3 100%);
            --header-bg: rgba(255, 255, 255, 0.82);
            --bg-overlay: linear-gradient(180deg, rgba(12, 30, 14, 0.46) 0%, rgba(12, 30, 14, 0.30) 38%, rgba(12, 30, 14, 0.52) 100%);
            --heading: #145b25;
            --field-bg: #fafcfb;
            --field-bg-focus: #ffffff;
            --pill-bg: #ffffff;
            --pill-text: #145b25;
            --gold-text: #5c4300;
            --gold-line: #f2dc86;
            --err-bg: #fdecea;
            --err-text: #9e2a22;
            --err-line: #f5c2be;
            --card-shadow: 0 2px 4px rgba(20, 91, 37, 0.06), 0 18px 48px rgba(20, 91, 37, 0.12);
            --soft-shadow: 0 1px 2px rgba(20, 91, 37, 0.05), 0 6px 18px rgba(20, 91, 37, 0.06);
            --ring: rgba(30, 126, 52, 0.18);

            /* Warna kartu fitur */
            --c1-tint: #e3f4e8; --c1-icon: #d8f0df; --c1-text: #146c2b;
            --c2-tint: #e4ecfd; --c2-icon: #dbe6fc; --c2-text: #1d4fd8;
            --c3-tint: #dcf5ef; --c3-icon: #d0f0e8; --c3-text: #0b7a62;
            --c4-tint: #fff3cf; --c4-icon: #ffeab0; --c4-text: #8a6200;

            /* Token iOS */
            --ios-ease: cubic-bezier(0.32, 0.72, 0, 1);
            --ios-spring: cubic-bezier(0.34, 1.56, 0.64, 1);
            --ios-hairline: 0.5px;
            --safe-top: env(safe-area-inset-top, 0px);
            --safe-bottom: env(safe-area-inset-bottom, 0px);
            --safe-left: env(safe-area-inset-left, 0px);
            --safe-right: env(safe-area-inset-right, 0px);
        }

        /* Tema gelap */
        :root[data-theme="dark"] {
            --ggf-green-soft: #1a3324;
            --ggf-gold-soft: #3a3114;
            --ggf-bg: #0e1712;
            --ggf-surface: #15231b;
            --ggf-text: #e8f1ea;
            --ggf-muted: #9db3a4;
            --ggf-line: #274033;

            --page-bg: radial-gradient(circle at top left, #14261b 0%, #0e1712 46%, #0b130f 100%);
            --header-bg: rgba(17, 29, 22, 0.78);
            --bg-overlay: linear-gradient(180deg, rgba(5, 12, 7, 0.72) 0%, rgba(5, 12, 7, 0.62) 38%, rgba(5, 12, 7, 0.80) 100%);
            --heading: #6fd28a;
            --field-bg: #101c15;
            --field-bg-focus: #14241a;
            --pill-bg: #15231b;
            --pill-text: #8fe3a6;
            --gold-text: #ffd966;
            --gold-line: #5b4a14;
            --err-bg: #3a1a18;
            --err-text: #ffb4ad;
            --err-line: #6b2f2b;
            --card-shadow: 0 2px 4px rgba(0, 0, 0, 0.35), 0 18px 48px rgba(0, 0, 0, 0.45);
            --soft-shadow: 0 1px 2px rgba(0, 0, 0, 0.3), 0 6px 18px rgba(0, 0, 0, 0.3);
            --ring: rgba(111, 210, 138, 0.28);

            --c1-tint: #173a24; --c1-icon: #1d4a2d; --c1-text: #7ee09a;
            --c2-tint: #182b52; --c2-icon: #1f3a70; --c2-text: #9bb8ff;
            --c3-tint: #12392f; --c3-icon: #174a3d; --c3-text: #6fe0c4;
            --c4-tint: #3d3210; --c4-icon: #52430f; --c4-text: #ffd966;
        }

        *, *::before, *::after {
            box-sizing: border-box;
            -webkit-tap-highlight-color: transparent;
        }

        html {
            -webkit-text-size-adjust: 100%;
            text-size-adjust: 100%;
            max-width: 100%;
            overflow-x: clip;
        }

        body {
            margin: 0;
            font-family: -apple-system, BlinkMacSystemFont, "SF Pro Display", "SF Pro Text", "Helvetica Neue", "Segoe UI", Roboto, Arial, sans-serif;
            background: var(--page-bg);
            background-attachment: fixed;
            color: var(--ggf-text);
            font-size: 14px;
            line-height: 1.5;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            position: relative;
            max-width: 100%;
            overflow-x: clip;
            -webkit-font-smoothing: antialiased;
            -moz-osx-font-smoothing: grayscale;
            text-rendering: optimizeLegibility;
            transition: background-color 0.4s var(--ios-ease), color 0.4s var(--ios-ease);
        }

        /* ---------- Latar belakang (foto / gambar daun nanas) ---------- */
        .bg-layer {
            position: absolute;
            inset: 0;
            z-index: 0;
            pointer-events: none;
            overflow: hidden;
            background-color: #1d2a0d;
            transform: translateZ(0);
            backface-visibility: hidden;
            background-size: cover;
            background-position: center;
            background-repeat: no-repeat;
        }

        .bg-layer .bg-art {
            position: absolute;
            inset: 0;
            width: 100%;
            height: 100%;
            display: block;
        }

        /* Lapisan gelap tipis agar teks putih tetap terbaca, mengikuti tema terang/gelap */
        .bg-layer::after {
            content: "";
            position: absolute;
            inset: 0;
            background: var(--bg-overlay);
            transition: background 0.4s var(--ios-ease);
        }

        .portal-header,
        .main-center,
        .login-footer {
            position: relative;
            z-index: 1;
        }

        ::selection {
            background: var(--ggf-green-soft);
            color: var(--heading);
        }

        svg.ico {
            width: 20px;
            height: 20px;
            fill: none;
            stroke: currentColor;
            stroke-width: 1.8;
            stroke-linecap: round;
            stroke-linejoin: round;
            flex-shrink: 0;
        }

        /* ---------- Header ---------- */
        .portal-header {
            background: var(--header-bg);
            -webkit-backdrop-filter: saturate(180%) blur(24px);
            backdrop-filter: saturate(180%) blur(24px);
            border-bottom: var(--ios-hairline) solid var(--ggf-line);
            padding: calc(10px + var(--safe-top)) max(24px, var(--safe-right)) 10px max(24px, var(--safe-left));
            min-height: 74px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 16px;
            position: sticky;
            top: 0;
            z-index: 40;
        }

        .header-brand {
            display: flex;
            align-items: center;
            gap: 12px;
            text-decoration: none;
            color: inherit;
            min-width: 0;
        }

        .header-logo {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            overflow: visible;
        }

        .header-logo img {
            background: transparent;
            width: 64px;
            height: auto;
            max-height: none;
            display: block;
            object-fit: contain;
        }

        .header-titles { min-width: 0; }

        .header-titles .row {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .header-titles strong {
            display: block;
            font-size: 15px;
            font-weight: 800;
            letter-spacing: -0.02em;
            color: var(--ggf-text);
            line-height: 1.25;
            white-space: nowrap;
        }

        .tag-pg {
            background: var(--ggf-green-soft);
            color: var(--pill-text);
            border: var(--ios-hairline) solid var(--ggf-line);
            padding: 1px 9px;
            border-radius: 999px;
            font-size: 11px;
            font-weight: 700;
        }

        .header-titles span.sub {
            display: block;
            font-size: 12px;
            color: var(--ggf-muted);
            margin-top: 1px;
            letter-spacing: -0.005em;
        }

        .header-actions {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-shrink: 0;
        }

        .header-badge {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            min-height: 42px;
            padding: 0 16px;
            background: var(--pill-bg);
            color: var(--ggf-text);
            border: var(--ios-hairline) solid var(--ggf-line);
            border-radius: 999px;
            font-size: 13px;
            font-weight: 600;
            letter-spacing: -0.01em;
            box-shadow: var(--soft-shadow);
        }

        .header-badge svg { color: var(--heading); }

        .theme-btn {
            width: 42px;
            height: 42px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: var(--pill-bg);
            color: var(--ggf-text);
            border: var(--ios-hairline) solid var(--ggf-line);
            border-radius: 50%;
            cursor: pointer;
            padding: 0;
            box-shadow: var(--soft-shadow);
            transition: transform 0.25s var(--ios-spring), background-color 0.25s var(--ios-ease);
        }

        .theme-btn:hover { background: var(--ggf-green-soft); }
        .theme-btn:active { transform: scale(0.9); }
        .theme-btn:focus-visible {
            outline: none;
            box-shadow: 0 0 0 4px var(--ring);
        }

        .theme-btn .i-sun { display: none; }
        :root[data-theme="dark"] .theme-btn .i-sun { display: block; }
        :root[data-theme="dark"] .theme-btn .i-moon { display: none; }

        /* ---------- Konten ---------- */
        .main-center {
            flex: 1;
            width: 100%;
            max-width: 1080px;
            margin: 0 auto;
            padding: 40px max(20px, var(--safe-right)) 40px max(20px, var(--safe-left));
            display: flex;
            flex-direction: column;
            align-items: center;
        }

        @keyframes ios-rise {
            from { opacity: 0; transform: translateY(14px) scale(0.985); }
            to   { opacity: 1; transform: translateY(0) scale(1); }
        }
        @keyframes ios-drop {
            from { opacity: 0; transform: translateY(-6px); }
            to   { opacity: 1; transform: translateY(0); }
        }

        .hero {
            text-align: center;
            margin-bottom: 26px;
            animation: ios-rise 0.6s var(--ios-ease) both;
        }

        .hero-pill {
            display: inline-flex;
            align-items: center;
            gap: 9px;
            background: var(--pill-bg);
            color: var(--pill-text);
            border: var(--ios-hairline) solid var(--ggf-line);
            padding: 8px 18px;
            border-radius: 999px;
            font-size: 13px;
            font-weight: 600;
            letter-spacing: -0.01em;
            box-shadow: var(--soft-shadow);
            margin-bottom: 18px;
        }

        .hero-pill .dot {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: var(--ggf-green);
            box-shadow: 0 0 0 4px var(--ring);
        }

        .hero h1 {
            margin: 0 0 10px;
            font-size: 38px;
            line-height: 1.12;
            font-weight: 800;
            letter-spacing: -0.035em;
            color: #ffffff;
            text-shadow: 0 2px 4px rgba(0, 0, 0, 0.35), 0 8px 28px rgba(0, 0, 0, 0.35);
        }

        .hero h1 span { color: var(--ggf-gold); }

        .hero p {
            margin: 0 auto;
            max-width: 560px;
            font-size: 14.5px;
            font-weight: 500;
            line-height: 1.6;
            letter-spacing: -0.01em;
            color: rgba(255, 255, 255, 0.96);
            text-shadow: 0 1px 3px rgba(0, 0, 0, 0.45), 0 4px 16px rgba(0, 0, 0, 0.35);
        }

        /* ---------- Kartu login ---------- */
        .login-card {
            width: 100%;
            max-width: 440px;
            background: var(--ggf-surface);
            border: var(--ios-hairline) solid var(--ggf-line);
            border-radius: 28px;
            padding: 30px 30px 26px;
            box-shadow: var(--card-shadow);
            position: relative;
            overflow: hidden;
            animation: ios-rise 0.6s 0.08s var(--ios-ease) both;
            transition: background-color 0.4s var(--ios-ease), border-color 0.4s var(--ios-ease);
        }

        /* Sentuhan warna di pojok kartu, seperti kartu portal */
        .login-card::before {
            content: "";
            position: absolute;
            right: -70px;
            top: -70px;
            width: 220px;
            height: 220px;
            border-radius: 50%;
            background: var(--c1-tint);
            opacity: 0.85;
            pointer-events: none;
        }

        .login-card > * { position: relative; }

        .card-head {
            display: flex;
            align-items: center;
            gap: 14px;
            margin-bottom: 22px;
        }

        .card-icon {
            width: 52px;
            height: 52px;
            border-radius: 16px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: var(--c1-icon);
            color: var(--c1-text);
            border: var(--ios-hairline) solid var(--ggf-line);
            flex-shrink: 0;
        }

        .card-icon svg.ico { width: 26px; height: 26px; }

        .card-head h2 {
            margin: 0;
            font-size: 21px;
            font-weight: 800;
            letter-spacing: -0.03em;
            color: var(--ggf-text);
        }

        .card-head p {
            margin: 2px 0 0;
            font-size: 13px;
            color: var(--ggf-muted);
            letter-spacing: -0.005em;
        }

        .alert-error {
            display: flex;
            gap: 9px;
            align-items: flex-start;
            background: var(--err-bg);
            color: var(--err-text);
            border: var(--ios-hairline) solid var(--err-line);
            border-radius: 16px;
            padding: 12px 15px;
            font-size: 13px;
            margin-bottom: 18px;
            animation: ios-drop 0.4s var(--ios-ease) both;
        }

        .form-group { margin-bottom: 16px; }

        .form-group label {
            display: block;
            font-size: 13px;
            font-weight: 600;
            letter-spacing: -0.005em;
            margin-bottom: 7px;
            color: var(--ggf-text);
        }

        .input-wrap {
            position: relative;
            display: flex;
            align-items: center;
        }

        .input-icon {
            position: absolute;
            left: 15px;
            color: var(--ggf-muted);
            pointer-events: none;
            display: inline-flex;
            transition: color 0.25s var(--ios-ease);
        }

        .input-icon svg.ico { width: 18px; height: 18px; }

        .input-wrap:focus-within .input-icon { color: var(--heading); }

        .input-wrap input {
            width: 100%;
            min-height: 52px;
            padding: 12px 48px 12px 44px;
            border: var(--ios-hairline) solid var(--ggf-line);
            border-radius: 16px;
            font-family: inherit;
            font-size: 14.5px;
            letter-spacing: -0.01em;
            color: var(--ggf-text);
            background: var(--field-bg);
            -webkit-appearance: none;
            appearance: none;
            transition:
                border-color 0.25s var(--ios-ease),
                box-shadow 0.25s var(--ios-ease),
                background-color 0.25s var(--ios-ease);
        }

        .input-wrap input::placeholder {
            color: var(--ggf-muted);
            opacity: 0.8;
        }

        .input-wrap input:focus {
            outline: none;
            background: var(--field-bg-focus);
            border: 1px solid var(--ggf-green);
            box-shadow: 0 0 0 3.5px var(--ring);
        }

        /* Hilangkan warna kuning bawaan autofill agar tetap rapi di tema gelap */
        .input-wrap input:-webkit-autofill {
            -webkit-text-fill-color: var(--ggf-text);
            box-shadow: 0 0 0 100px var(--field-bg) inset;
        }

        .toggle-pass {
            position: absolute;
            right: 8px;
            width: 38px;
            height: 38px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: none;
            border: 0;
            border-radius: 50%;
            color: var(--ggf-muted);
            cursor: pointer;
            padding: 0;
            transition: background-color 0.25s var(--ios-ease), transform 0.2s var(--ios-ease);
        }

        .toggle-pass svg.ico { width: 18px; height: 18px; }
        .toggle-pass:hover { background: var(--ggf-green-soft); }
        .toggle-pass:active { transform: scale(0.9); }
        .toggle-pass .i-off { display: none; }
        .toggle-pass.is-visible .i-on { display: none; }
        .toggle-pass.is-visible .i-off { display: block; }

        .btn-submit {
            width: 100%;
            min-height: 52px;
            padding: 12px 18px;
            background: linear-gradient(180deg, #228c3a 0%, var(--ggf-green) 100%);
            color: #ffffff;
            border: 0;
            border-radius: 16px;
            font-family: inherit;
            font-size: 15px;
            font-weight: 700;
            letter-spacing: -0.01em;
            cursor: pointer;
            margin-top: 8px;
            box-shadow: 0 2px 4px rgba(30, 126, 52, 0.2), 0 10px 22px rgba(30, 126, 52, 0.22);
            -webkit-user-select: none;
            user-select: none;
            transition:
                transform 0.2s var(--ios-ease),
                opacity 0.2s var(--ios-ease),
                background 0.25s var(--ios-ease),
                box-shadow 0.25s var(--ios-ease);
        }

        .btn-submit:hover {
            background: linear-gradient(180deg, var(--ggf-green) 0%, var(--ggf-green-dark) 100%);
        }
        .btn-submit:active { transform: scale(0.97); opacity: 0.9; }
        .btn-submit:focus-visible {
            outline: none;
            box-shadow: 0 0 0 4px var(--ring);
        }

        .login-note {
            margin-top: 20px;
            padding-top: 16px;
            border-top: var(--ios-hairline) solid var(--ggf-line);
            text-align: center;
            font-size: 12.5px;
            letter-spacing: -0.005em;
            color: var(--ggf-muted);
        }

        /* ---------- Kartu fitur ---------- */
        .features {
            width: 100%;
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 14px;
            margin-top: 30px;
        }

        .feat {
            position: relative;
            overflow: hidden;
            background: var(--ggf-surface);
            border: var(--ios-hairline) solid var(--ggf-line);
            border-radius: 22px;
            padding: 18px;
            box-shadow: var(--soft-shadow);
            animation: ios-rise 0.6s var(--ios-ease) both;
            transition: transform 0.3s var(--ios-ease), box-shadow 0.3s var(--ios-ease), background-color 0.4s var(--ios-ease);
        }

        .feat:nth-child(1) { animation-delay: 0.16s; --tint: var(--c1-tint); --icon: var(--c1-icon); --txt: var(--c1-text); }
        .feat:nth-child(2) { animation-delay: 0.22s; --tint: var(--c2-tint); --icon: var(--c2-icon); --txt: var(--c2-text); }
        .feat:nth-child(3) { animation-delay: 0.28s; --tint: var(--c3-tint); --icon: var(--c3-icon); --txt: var(--c3-text); }
        .feat:nth-child(4) { animation-delay: 0.34s; --tint: var(--c4-tint); --icon: var(--c4-icon); --txt: var(--c4-text); }

        .feat::before {
            content: "";
            position: absolute;
            right: -46px;
            top: -46px;
            width: 130px;
            height: 130px;
            border-radius: 50%;
            background: var(--tint);
            pointer-events: none;
        }

        .feat > * { position: relative; }

        .feat-icon {
            width: 44px;
            height: 44px;
            border-radius: 14px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: var(--icon);
            color: var(--txt);
            border: var(--ios-hairline) solid var(--ggf-line);
            margin-bottom: 14px;
        }

        .feat h3 {
            margin: 0 0 4px;
            font-size: 14.5px;
            font-weight: 800;
            letter-spacing: -0.02em;
            color: var(--ggf-text);
        }

        .feat p {
            margin: 0;
            font-size: 12.5px;
            line-height: 1.5;
            color: var(--ggf-muted);
            letter-spacing: -0.005em;
        }

        @media (hover: hover) {
            .feat:hover {
                transform: translateY(-3px);
                box-shadow: 0 2px 4px rgba(20, 91, 37, 0.06), 0 14px 32px rgba(20, 91, 37, 0.12);
            }
        }

        /* ---------- Footer ---------- */
        .login-footer {
            padding: 15px max(24px, var(--safe-right)) calc(15px + var(--safe-bottom)) max(24px, var(--safe-left));
            border-top: var(--ios-hairline) solid var(--ggf-line);
            background: var(--header-bg);
            -webkit-backdrop-filter: blur(14px);
            backdrop-filter: blur(14px);
            font-size: 12px;
            color: var(--ggf-muted);
            display: flex;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
        }

        /* ---------- Responsif ---------- */
        @media (max-width: 960px) {
            .features { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }

        @media (max-width: 640px) {
            .portal-header {
                min-height: 64px;
                padding: calc(10px + var(--safe-top)) max(16px, var(--safe-right)) 10px max(16px, var(--safe-left));
            }
            .header-titles strong { font-size: 14px; }
            .header-titles span.sub { display: none; }
            .header-badge { display: none; }
            .main-center { padding-top: 28px; padding-bottom: 28px; }
            .hero h1 { font-size: 29px; }
            .hero p { font-size: 13.5px; }
            .login-card { border-radius: 24px; padding: 24px 20px 20px; }
            .features { grid-template-columns: 1fr; gap: 12px; }
            .login-footer {
                padding: 12px max(16px, var(--safe-right)) calc(12px + var(--safe-bottom)) max(16px, var(--safe-left));
            }
            /* 16px mencegah Safari iOS zoom otomatis saat input fokus */
            .input-wrap input { font-size: 16px; }
        }

        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after {
                animation-duration: 0.01ms !important;
                animation-delay: 0s !important;
                transition-duration: 0.01ms !important;
            }
        }
    </style>
</head>
<body>

<?php $bgUrl = $bgSrc !== null ? $bgSrc : '?bg-art=1&v=3'; ?>
<div class="bg-layer" style="background-image:url('<?= htmlspecialchars($bgUrl, ENT_QUOTES, 'UTF-8') ?>');" aria-hidden="true"></div>

<header class="portal-header">
    <div class="header-brand">
        <div class="header-logo">
            <?php if ($logoSrc !== null): ?>
                <img src="<?= htmlspecialchars($logoSrc, ENT_QUOTES, 'UTF-8') ?>" alt="Logo GGF">
            <?php else: ?>
                <strong style="color:#1e7e34;font-size:16px;">GGF</strong>
            <?php endif; ?>
        </div>
        <div class="header-titles">
            <div class="row">
                <strong>GREAT GIANT FOODS</strong>
                <span class="tag-pg">PG1</span>
            </div>
            <span class="sub">Estate Plantation Group 1 · Activity Planning System</span>
        </div>
    </div>

    <div class="header-actions">
        <div class="header-badge">
            <svg class="ico" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg>
            Activity Planning System
        </div>
        <button type="button" class="theme-btn" id="btnTheme" title="Ganti tema terang/gelap" aria-label="Ganti tema terang atau gelap">
            <svg class="ico i-moon" viewBox="0 0 24 24" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>
            <svg class="ico i-sun" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.41-1.41M17.66 6.34l1.41-1.41"/></svg>
        </button>
    </div>
</header>

<main class="main-center">
    <section class="hero">
        <span class="hero-pill"><span class="dot"></span> Estate Plantation Group 1</span>
        <h1>Selamat datang di <span>Activity Planning</span></h1>
        <p>
            Kelola data aktivitas SAP, pantau interval pekerjaan, perkirakan kebutuhan tenaga kerja, dan tinjau grafik realisasi blok secara terpusat.
        </p>
    </section>

    <div class="login-card">
        <div class="card-head">
            <span class="card-icon">
                <svg class="ico" viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="11" width="14" height="10" rx="2.5"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg>
            </span>
            <div>
                <h2>Masuk akun</h2>
                <p>Gunakan akun Anda untuk membuka dashboard.</p>
            </div>
        </div>

        <?php if ($error !== ''): ?>
            <div class="alert-error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>

        <form method="post" autocomplete="off">
            <div class="form-group">
                <label for="username">Username</label>
                <div class="input-wrap">
                    <span class="input-icon">
                        <svg class="ico" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>
                    </span>
                    <input type="text" id="username" name="username" placeholder="Masukkan username" required autofocus>
                </div>
            </div>

            <div class="form-group">
                <label for="password">Password</label>
                <div class="input-wrap">
                    <span class="input-icon">
                        <svg class="ico" viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="11" width="14" height="10" rx="2.5"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg>
                    </span>
                    <input type="password" id="password" name="password" placeholder="Masukkan password" required>
                    <button type="button" class="toggle-pass" id="btnEye" title="Tampilkan/Sembunyikan Password" aria-label="Tampilkan atau sembunyikan password">
                        <svg class="ico i-on" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                        <svg class="ico i-off" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/><path d="M3 3l18 18"/></svg>
                    </button>
                </div>
            </div>

            <button type="submit" class="btn-submit">Masuk &rarr;</button>
        </form>

        <div class="login-note">
            Lupa password atau butuh akses akun? Hubungi admin sistem.
        </div>
    </div>

    <section class="features" aria-label="Fitur utama">
        <article class="feat">
            <span class="feat-icon">
                <svg class="ico" viewBox="0 0 24 24" aria-hidden="true"><ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v6c0 1.66 3.58 3 8 3s8-1.34 8-3V5"/><path d="M4 11v6c0 1.66 3.58 3 8 3s8-1.34 8-3v-6"/></svg>
            </span>
            <h3>Data SAP</h3>
            <p>Impor dan kelola data aktivitas dari SAP dengan rapi.</p>
        </article>
        <article class="feat">
            <span class="feat-icon">
                <svg class="ico" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
            </span>
            <h3>Monitoring Interval</h3>
            <p>Pantau interval pekerjaan di setiap blok dan wilayah.</p>
        </article>
        <article class="feat">
            <span class="feat-icon">
                <svg class="ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M17 21v-2a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4v2"/><circle cx="10" cy="7" r="4"/><path d="M21 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
            </span>
            <h3>Forecast TK</h3>
            <p>Perkirakan kebutuhan tenaga kerja untuk jadwal berikutnya.</p>
        </article>
        <article class="feat">
            <span class="feat-icon">
                <svg class="ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 3v18h18"/><path d="M7 15v3M12 10v8M17 6v12"/></svg>
            </span>
            <h3>Dashboard &amp; Grafik</h3>
            <p>Tinjau grafik realisasi blok secara terpusat.</p>
        </article>
    </section>
</main>

<footer class="login-footer">
    <span>Activity Planning System · Estate Plantation Group 1</span>
    <span>Great Giant Foodssssss</span>
</footer>

<script>
// Tombol lihat/sembunyikan password
const passInput = document.getElementById('password');
const eyeBtn = document.getElementById('btnEye');
eyeBtn.addEventListener('click', () => {
    passInput.type = passInput.type === 'password' ? 'text' : 'password';
    eyeBtn.classList.toggle('is-visible', passInput.type === 'text');
});

// Tombol tema terang/gelap (tersimpan di browser)
document.getElementById('btnTheme').addEventListener('click', () => {
    const root = document.documentElement;
    const next = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
    root.setAttribute('data-theme', next);
    try { localStorage.setItem('ggf_theme', next); } catch (e) {}
});
</script>
</body>
</html>