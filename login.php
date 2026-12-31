<?php
// Gambar latar cadangan disajikan sebagai berkas SVG terpisah yang di-cache browser,
// sehingga hanya digambar sekali (tidak berat / tidak berkedip saat halaman bergulir).
if (isset($_GET['bg-art'])) {
    header('Content-Type: image/svg+xml; charset=utf-8');
    header('Cache-Control: public, max-age=604800, immutable');
    echo loginLeafArt(true);
    exit;
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__ . '/config/database.php';

function ggfResolveLoginTarget(array $userSession): string {
    $role = strtolower(trim((string) ($userSession['role'] ?? $userSession['jabatan'] ?? '')));
    if (
        in_array($role, ['admin', 'administrator', 'superuser', 'super_user', 'super admin'], true)
        || str_contains($role, 'superuser')
        || str_contains($role, 'administrator')
    ) {
        return 'manajemen_user.php';
    }
    return 'index.php';
}

if (isset($_SESSION['user_login']) && is_array($_SESSION['user_login'])) {
    header('Location: ' . ggfResolveLoginTarget($_SESSION['user_login']));
    exit;
}

// Pastikan tabel users tersedia di database (jika belum ada, dibuatkan otomatis)
$pdo->exec("
    CREATE TABLE IF NOT EXISTS users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(100) NOT NULL UNIQUE,
        password VARCHAR(255) NOT NULL,
        nama_lengkap VARCHAR(100) NOT NULL,
        jabatan VARCHAR(100) DEFAULT 'Staff Estate PG 1',
        role VARCHAR(50) DEFAULT '',
        wilayah_id TINYINT UNSIGNED NULL DEFAULT NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

// Jika tabel users masih 0 baris, buat 1 akun admin awal di database (tidak ditampilkan di layar)
$jumlahUser = (int) $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
if ($jumlahUser === 0) {
    $stmtInit = $pdo->prepare("INSERT INTO users (username, password, nama_lengkap, jabatan, role, wilayah_id, is_active) VALUES (?, ?, ?, ?, ?, ?, 1)");
    $stmtInit->execute([
        'agung',
        password_hash('ggf2026', PASSWORD_DEFAULT),
        'Agung Arif',
        'Estate PG 1 — Wilayah 2',
        'kawil',
        2
    ]);
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        $error = 'Username dan password wajib diisi.';
    } else {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE LOWER(TRIM(username)) = LOWER(:u) LIMIT 1");
        $stmt->execute(['u' => $username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        $aktifOk = true;
        if ($user && array_key_exists('is_active', $user) && $user['is_active'] !== null) {
            $aktifOk = ((int) $user['is_active'] === 1);
        }

        // Mendukung password_hash() maupun plain text jika input manual lewat phpMyAdmin
        $passwordCocok = false;
        if ($user && $aktifOk) {
            $storedPass = (string) ($user['password'] ?? '');
            if (
                ($storedPass !== '' && password_verify($password, $storedPass))
                || ($storedPass !== '' && hash_equals($storedPass, $password))
            ) {
                $passwordCocok = true;
            }
        }

        if ($passwordCocok) {
            session_regenerate_id(true);

            $daftarLokasiUser = [];
            try {
                $stmtLok = $pdo->prepare("
                    SELECT lokasi
                    FROM user_lokasi
                    WHERE user_id = :uid
                    ORDER BY lokasi ASC
                ");
                $stmtLok->execute(['uid' => (int) $user['id']]);
                $daftarLokasiUser = $stmtLok->fetchAll(PDO::FETCH_COLUMN);
            } catch (Throwable $e) {
                $daftarLokasiUser = [];
            }

            $wilayahId = (isset($user['wilayah_id']) && is_numeric($user['wilayah_id']))
                ? (int) $user['wilayah_id']
                : 2;
            if ($wilayahId < 1 || $wilayahId > 7) {
                $wilayahId = 2;
            }

            $roleLogin = strtolower(trim((string) ($user['role'] ?? '')));

            unset($_SESSION['aktif_wilayah_id']);
            $_SESSION['user_login'] = [
                'id'               => (int) $user['id'],
                'username'         => $user['username'],
                'nama'             => $user['nama_lengkap'],
                'jabatan'          => $user['jabatan'] ?: ('Estate PG 1 — Wilayah ' . $wilayahId),
                'role'             => $roleLogin,
                'wilayah_id'       => $wilayahId,
                'lokasi_diizinkan' => $daftarLokasiUser,
            ];
            header('Location: ' . ggfResolveLoginTarget($_SESSION['user_login']));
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

    $out .= '<g filter="url(#kabur)">';
    for ($i = 0; $i < 190; $i++) {
        $arah  = $rnd() < 0.55 ? -1 : 1;
        $sudut = $arah * $rentang(16, 64) + $rentang(-6, 6);
        $d = $helai($rentang(-100, 1700), $rentang(-120, 1720), $rentang(560, 1100), $rentang(16, 40), $sudut, $rentang(-14, 14));
        $out .= '<path d="' . $d . '" fill="' . $warnaBelakang[(int) ($rnd() * count($warnaBelakang))] . '" opacity="' . round($rentang(0.7, 1), 2) . '"/>';
    }
    $out .= '</g>';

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
    <title>Masuk | Estate Plantation Group 1 · Activity Planning System</title>
    <link rel="icon" type="<?= htmlspecialchars($faviconMeta['type'], ENT_QUOTES, 'UTF-8') ?>" href="<?= htmlspecialchars($faviconMeta['href'], ENT_QUOTES, 'UTF-8') ?>">
    <link rel="shortcut icon" type="<?= htmlspecialchars($faviconMeta['type'], ENT_QUOTES, 'UTF-8') ?>" href="<?= htmlspecialchars($faviconMeta['href'], ENT_QUOTES, 'UTF-8') ?>">
    <link rel="apple-touch-icon" href="<?= htmlspecialchars($faviconMeta['href'], ENT_QUOTES, 'UTF-8') ?>">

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
            --ggf-text: #ffffff;
            --ggf-muted: rgba(255, 255, 255, 0.86);
            --glass-bg: rgba(14, 34, 19, 0.36);
            --glass-border: rgba(255, 255, 255, 0.24);
            --input-bg: rgba(255, 255, 255, 0.14);
            --input-focus: rgba(12, 30, 16, 0.56);
            --err-bg: rgba(153, 27, 27, 0.82);
            --err-text: #fff5f5;
            --err-line: rgba(254, 202, 202, 0.45);
            --ring: rgba(245, 184, 0, 0.42);
            --ios-ease: cubic-bezier(0.32, 0.72, 0, 1);
            --ios-spring: cubic-bezier(0.34, 1.56, 0.64, 1);
            --safe-top: env(safe-area-inset-top, 0px);
            --safe-bottom: env(safe-area-inset-bottom, 0px);
            --safe-left: env(safe-area-inset-left, 0px);
            --safe-right: env(safe-area-inset-right, 0px);
        }

        :root[data-theme="dark"] {
            --glass-bg: rgba(8, 18, 11, 0.52);
            --glass-border: rgba(255, 255, 255, 0.18);
            --input-bg: rgba(0, 0, 0, 0.28);
            --input-focus: rgba(0, 0, 0, 0.48);
        }

        *, *::before, *::after {
            box-sizing: border-box;
            -webkit-tap-highlight-color: transparent;
        }

        html, body {
            margin: 0;
            min-height: 100vh;
            font-family: -apple-system, BlinkMacSystemFont, "SF Pro Display", "SF Pro Text", "Helvetica Neue", "Segoe UI", Roboto, Arial, sans-serif;
            color: var(--ggf-text);
            overflow-x: clip;
            -webkit-font-smoothing: antialiased;
        }

        body {
            display: flex;
            flex-direction: column;
            background: #132214;
        }

        .bg-layer {
            position: fixed;
            inset: 0;
            z-index: 0;
            pointer-events: none;
            background-color: #1d2a0d;
            background-size: cover;
            background-position: center;
            background-repeat: no-repeat;
        }

        .bg-layer .bg-art {
            width: 100%;
            height: 100%;
            display: block;
        }

        .portal-header,
        .main-center,
        .login-footer {
            position: relative;
            z-index: 1;
        }

        .portal-header {
            padding: calc(18px + var(--safe-top)) max(28px, var(--safe-right)) 12px max(28px, var(--safe-left));
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 16px;
        }

        .header-brand {
            display: flex;
            align-items: center;
            gap: 14px;
            text-decoration: none;
            color: #ffffff;
            text-shadow: 0 2px 10px rgba(0, 0, 0, 0.55);
        }

        .header-logo img {
            width: 76px;
            height: auto;
            display: block;
            object-fit: contain;
            filter: drop-shadow(0 3px 10px rgba(0, 0, 0, 0.45));
        }

        .header-titles .row {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        .header-titles strong {
            font-size: 16.5px;
            font-weight: 800;
            letter-spacing: -0.02em;
            line-height: 1.25;
        }

        .header-titles span.sub {
            display: block;
            font-size: 12.5px;
            font-weight: 600;
            color: rgba(255, 255, 255, 0.92);
            margin-top: 2px;
        }

        .header-actions {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .header-badge {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            height: 40px;
            padding: 0 15px;
            border-radius: 999px;
            font-size: 12.5px;
            font-weight: 600;
            color: #ffffff;
            background: rgba(12, 28, 16, 0.34);
            border: 1px solid rgba(255, 255, 255, 0.24);
            -webkit-backdrop-filter: blur(10px);
            backdrop-filter: blur(10px);
        }

        .theme-btn {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            border: 1px solid rgba(255, 255, 255, 0.24);
            background: rgba(12, 28, 16, 0.34);
            color: #ffffff;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            -webkit-backdrop-filter: blur(10px);
            backdrop-filter: blur(10px);
            transition: transform 0.25s var(--ios-spring), background-color 0.2s ease;
        }

        .theme-btn:hover { background: rgba(30, 126, 52, 0.55); }
        .theme-btn:active { transform: scale(0.92); }
        .theme-btn .i-sun { display: none; }
        :root[data-theme="dark"] .theme-btn .i-sun { display: block; }
        :root[data-theme="dark"] .theme-btn .i-moon { display: none; }

        svg.ico {
            width: 19px;
            height: 19px;
            fill: none;
            stroke: currentColor;
            stroke-width: 1.85;
            stroke-linecap: round;
            stroke-linejoin: round;
            flex-shrink: 0;
        }

        .main-center {
            flex: 1;
            width: 100%;
            max-width: 1120px;
            margin: 0 auto;
            padding: 24px max(24px, var(--safe-right)) 32px max(24px, var(--safe-left));
            display: flex;
            flex-direction: column;
            justify-content: center;
            gap: 26px;
        }

        .hero {
            text-align: center;
            animation: iosRise 0.6s var(--ios-ease) both;
        }

        .hero-pill {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 6px 15px;
            border-radius: 999px;
            font-size: 12.5px;
            font-weight: 700;
            color: #fff8dc;
            background: rgba(14, 34, 19, 0.42);
            border: 1px solid rgba(245, 184, 0, 0.45);
            -webkit-backdrop-filter: blur(8px);
            backdrop-filter: blur(8px);
            margin-bottom: 12px;
        }

        .hero-pill .dot {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: var(--ggf-gold);
        }

        .hero h1 {
            margin: 0 0 8px;
            font-size: 38px;
            line-height: 1.12;
            font-weight: 850;
            letter-spacing: -0.03em;
            color: #ffffff;
            text-shadow: 0 3px 16px rgba(0, 0, 0, 0.62);
        }

        .hero h1 span { color: var(--ggf-gold); }

        .hero p {
            margin: 0 auto;
            max-width: 600px;
            font-size: 14.5px;
            color: rgba(255, 255, 255, 0.96);
            text-shadow: 0 2px 12px rgba(0, 0, 0, 0.65);
        }

        .login-card {
            width: 100%;
            max-width: 430px;
            margin: 0 auto;
            background: var(--glass-bg);
            -webkit-backdrop-filter: blur(18px) saturate(150%);
            backdrop-filter: blur(18px) saturate(150%);
            border: 1px solid var(--glass-border);
            border-radius: 26px;
            padding: 28px 28px 24px;
            box-shadow: 0 20px 50px rgba(0, 0, 0, 0.35);
            animation: iosRise 0.65s 0.08s var(--ios-ease) both;
        }

        .card-head {
            display: flex;
            align-items: center;
            gap: 13px;
            margin-bottom: 20px;
        }

        .card-icon {
            width: 48px;
            height: 48px;
            border-radius: 15px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: rgba(245, 184, 0, 0.18);
            border: 1px solid rgba(245, 184, 0, 0.45);
            color: var(--ggf-gold);
            flex-shrink: 0;
        }

        .card-head h2 {
            margin: 0;
            font-size: 20px;
            font-weight: 800;
            color: #ffffff;
        }

        .card-head p {
            margin: 2px 0 0;
            font-size: 12.5px;
            color: var(--ggf-muted);
        }

        .alert-error {
            background: var(--err-bg);
            color: var(--err-text);
            border: 1px solid var(--err-line);
            border-radius: 14px;
            padding: 11px 14px;
            font-size: 13px;
            margin-bottom: 16px;
        }

        .form-group { margin-bottom: 15px; }

        .form-group label {
            display: block;
            font-size: 12.5px;
            font-weight: 600;
            margin-bottom: 6px;
            color: rgba(255, 255, 255, 0.94);
        }

        .input-wrap {
            position: relative;
            display: flex;
            align-items: center;
        }

        .input-icon {
            position: absolute;
            left: 14px;
            color: rgba(255, 255, 255, 0.78);
            pointer-events: none;
            display: inline-flex;
        }

        .input-wrap input {
            width: 100%;
            min-height: 50px;
            padding: 11px 46px 11px 42px;
            border-radius: 15px;
            border: 1px solid rgba(255, 255, 255, 0.26);
            background: var(--input-bg);
            color: #ffffff;
            font-family: inherit;
            font-size: 14.5px;
            transition: border-color 0.2s ease, background-color 0.2s ease, box-shadow 0.2s ease;
        }

        .input-wrap input::placeholder { color: rgba(255, 255, 255, 0.66); }

        .input-wrap input:focus {
            outline: none;
            background: var(--input-focus);
            border-color: var(--ggf-gold);
            box-shadow: 0 0 0 3px var(--ring);
        }

        .toggle-pass {
            position: absolute;
            right: 8px;
            width: 36px;
            height: 36px;
            border: 0;
            border-radius: 50%;
            background: transparent;
            color: rgba(255, 255, 255, 0.85);
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }

        .toggle-pass .i-off { display: none; }
        .toggle-pass.is-visible .i-on { display: none; }
        .toggle-pass.is-visible .i-off { display: block; }

        .btn-submit {
            width: 100%;
            min-height: 50px;
            border: 0;
            border-radius: 15px;
            background: linear-gradient(180deg, #279c43 0%, var(--ggf-green-dark) 100%);
            color: #ffffff;
            font-family: inherit;
            font-size: 15px;
            font-weight: 700;
            cursor: pointer;
            margin-top: 6px;
            box-shadow: 0 10px 24px rgba(10, 40, 18, 0.42);
            transition: transform 0.2s var(--ios-ease), filter 0.2s ease;
        }

        .btn-submit:hover { filter: brightness(1.07); transform: translateY(-1px); }
        .btn-submit:active { transform: scale(0.98); }

        .login-note {
            margin-top: 16px;
            padding-top: 14px;
            border-top: 1px solid rgba(255, 255, 255, 0.16);
            text-align: center;
            font-size: 12px;
            color: var(--ggf-muted);
        }

        .features {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 12px;
        }

        .feat {
            background: var(--glass-bg);
            -webkit-backdrop-filter: blur(14px);
            backdrop-filter: blur(14px);
            border: 1px solid var(--glass-border);
            border-radius: 20px;
            padding: 16px;
            animation: iosRise 0.65s var(--ios-ease) both;
        }

        .feat-icon {
            width: 38px;
            height: 38px;
            border-radius: 12px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: rgba(245, 184, 0, 0.16);
            color: var(--ggf-gold);
            margin-bottom: 10px;
        }

        .feat h3 {
            margin: 0 0 3px;
            font-size: 14px;
            font-weight: 800;
            color: #ffffff;
        }

        .feat p {
            margin: 0;
            font-size: 12px;
            color: var(--ggf-muted);
        }

        .login-footer {
            padding: 12px max(28px, var(--safe-right)) calc(14px + var(--safe-bottom)) max(28px, var(--safe-left));
            display: flex;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
            font-size: 12px;
            color: rgba(255, 255, 255, 0.88);
            text-shadow: 0 2px 10px rgba(0, 0, 0, 0.6);
        }

        .ggf-login-splash {
            position: fixed;
            inset: 0;
            z-index: 9999;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 14px;
            opacity: 0;
            visibility: hidden;
            pointer-events: none;
            background: radial-gradient(circle at center, rgba(20, 91, 37, 0.72) 0%, rgba(8, 20, 11, 0.90) 100%);
            -webkit-backdrop-filter: blur(14px);
            backdrop-filter: blur(14px);
            transition: opacity 0.28s ease, visibility 0.28s ease;
        }

        .ggf-login-splash.is-active {
            opacity: 1;
            visibility: visible;
            pointer-events: auto;
        }

        .ggf-splash-ring {
            position: relative;
            width: 124px;
            height: 124px;
            border-radius: 999px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: rgba(255, 255, 255, 0.96);
            box-shadow: 0 0 0 10px rgba(245, 184, 0, 0.24), 0 20px 50px rgba(0, 0, 0, 0.45);
            animation: ggfSplashPop 0.55s var(--ios-spring) both;
        }

        .ggf-splash-ring::before {
            content: "";
            position: absolute;
            inset: -12px;
            border-radius: 999px;
            border: 2.5px solid transparent;
            border-top-color: var(--ggf-gold);
            border-right-color: rgba(255, 255, 255, 0.7);
            animation: ggfSpin 1s linear infinite;
        }

        .ggf-splash-ring img {
            width: 82px;
            height: auto;
            object-fit: contain;
        }

        .ggf-splash-title {
            color: #ffffff;
            font-size: 18px;
            font-weight: 800;
        }

        .ggf-splash-sub {
            color: #fff8dc;
            font-size: 12.5px;
        }

        @keyframes iosRise {
            from { opacity: 0; transform: translateY(14px); }
            to   { opacity: 1; transform: translateY(0); }
        }
        @keyframes ggfSplashPop {
            0%   { opacity: 0; transform: scale(0.72); }
            100% { opacity: 1; transform: scale(1); }
        }
        @keyframes ggfSpin {
            to { transform: rotate(360deg); }
        }

        @media (max-width: 960px) {
            .features { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 640px) {
            .header-badge { display: none; }
            .header-logo img { width: 56px; }
            .header-titles strong { font-size: 14px; }
            .header-titles span.sub { font-size: 11px; }
            .hero h1 { font-size: 28px; }
            .login-card { padding: 22px 18px 20px; border-radius: 22px; }
            .features { grid-template-columns: 1fr; }
            .input-wrap input { font-size: 16px; }
        }
    </style>
</head>
<body>

<?php $bgUrl = $bgSrc !== null ? $bgSrc : '?bg-art=1&v=3'; ?>
<div class="bg-layer" style="background-image:url('<?= htmlspecialchars($bgUrl, ENT_QUOTES, 'UTF-8') ?>');" aria-hidden="true"></div>

<div class="ggf-login-splash" id="ggfLoginSplash" aria-hidden="true">
    <div class="ggf-splash-ring">
        <?php if ($logoSrc !== null): ?>
            <img src="<?= htmlspecialchars($logoSrc, ENT_QUOTES, 'UTF-8') ?>" alt="Logo GGF">
        <?php else: ?>
            <strong style="color:#145b25;font-size:24px;">GGF</strong>
        <?php endif; ?>
    </div>
    <div class="ggf-splash-title">Estate Plantation Group 1 · Activity Planning System</div>
    <div class="ggf-splash-sub">Great Giant Foods · Memverifikasi akun &amp; membuka dashboard...</div>
</div>

<header class="portal-header">
    <div class="header-brand">
        <div class="header-logo">
            <?php if ($logoSrc !== null): ?>
                <img src="<?= htmlspecialchars($logoSrc, ENT_QUOTES, 'UTF-8') ?>" alt="Logo GGF">
            <?php else: ?>
                <strong style="color:#f5b800;font-size:20px;">GGF</strong>
            <?php endif; ?>
        </div>
        <div class="header-titles">
            <div class="row">
                <strong>Estate Plantation Group 1 &middot; Activity Planning System</strong>
            </div>
            <span class="sub">Great Giant Foods</span>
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

        <form method="post" autocomplete="off" id="loginForm">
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
    <span>Estate Plantation Group 1 · Activity Planning System</span>
    <span>Great Giant Foods</span>
</footer>

<script>
const passInput = document.getElementById('password');
const eyeBtn = document.getElementById('btnEye');
eyeBtn.addEventListener('click', () => {
    passInput.type = passInput.type === 'password' ? 'text' : 'password';
    eyeBtn.classList.toggle('is-visible', passInput.type === 'text');
});

document.getElementById('btnTheme').addEventListener('click', () => {
    const root = document.documentElement;
    const next = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
    root.setAttribute('data-theme', next);
    try { localStorage.setItem('ggf_theme', next); } catch (e) {}
});

const loginForm = document.getElementById('loginForm');
const splash = document.getElementById('ggfLoginSplash');
let submittingWithSplash = false;

loginForm.addEventListener('submit', (e) => {
    if (submittingWithSplash) return;
    if (!loginForm.checkValidity()) return;
    e.preventDefault();
    submittingWithSplash = true;
    splash.classList.add('is-active');
    setTimeout(() => {
        loginForm.submit();
    }, 520);
});
</script>
</body>
</html>