<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Wajib login untuk semua halaman yang memuat layout.php (kecuali login.php)
$currentScript = basename($_SERVER['SCRIPT_NAME'] ?? '');
if ($currentScript !== 'login.php' && empty($_SESSION['user_login'])) {
    if (isset($_GET['ajax_chart'])) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }
    header('Location: login.php');
    exit;
}

function ggfResolveLogoPath(): ?string {
    $rootDir = dirname(__DIR__);
    $candidates = [
        'assets/js/logo-ggf.png',
        'assets/logo-ggf.png',
        'assets/img/logo-ggf.png',
        'assets/images/logo-ggf.png',
        'assets/logo/logo-ggf.png',
        'assets/logo-ggf.jpg',
        'assets/logo-ggf.jpeg',
        'assets/logo-ggf.webp',
        'asset/logo-ggf.png',
        'asset/logo-ggf.jpg',
    ];

    foreach ($candidates as $rel) {
        $full = $rootDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        if (is_file($full)) {
            $ver = @filemtime($full);
            return $rel . ($ver ? '?v=' . $ver : '');
        }
    }

    // Fallback scan jika file logo-ggf.* diletakkan di subfolder dalam assets/ atau asset/
    foreach (['assets', 'asset'] as $folder) {
        $scanBase = $rootDir . DIRECTORY_SEPARATOR . $folder;
        if (!is_dir($scanBase)) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($scanBase, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $fname = strtolower($file->getFilename());
            if (preg_match('/^logo-ggf\.(png|jpe?g|webp)$/i', $fname)) {
                $relPath = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($rootDir) + 1));
                $ver = @filemtime($file->getPathname());
                return $relPath . ($ver ? '?v=' . $ver : '');
            }
        }
    }

    return null;
}

function ggfFaviconMeta(?string $logoSrc): array {
    $href = ($logoSrc !== null && $logoSrc !== '')
        ? $logoSrc
        : 'assets/js/logo-ggf.png';

    $pathOnly = parse_url($href, PHP_URL_PATH) ?: $href;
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
        'href' => $href,
        'type' => $mimeMap[$ext] ?? 'image/png',
    ];
}

function ggfCssHref(): string {
    $rootDir = dirname(__DIR__);
    $candidates = [
        'assets/css/ggf-theme.css',
        'assets/ggf-theme.css',
    ];

    foreach ($candidates as $rel) {
        $full = $rootDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        if (is_file($full)) {
            $ver = @filemtime($full);
            return $rel . ($ver ? '?v=' . $ver : '');
        }
    }

    return 'assets/css/ggf-theme.css';
}

function renderGgfHeader(string $pageTitle, string $pageSub, string $activeMenu): void {
    $user = $_SESSION['user_login'] ?? null;
    $logoSrc = ggfResolveLogoPath();
    $favicon = ggfFaviconMeta($logoSrc);
    $cssHref = ggfCssHref();

    $rawRole = '';
    if (is_array($user)) {
        $rawRole = strtolower(trim((string) ($user['role'] ?? $user['jabatan'] ?? '')));
    }

    if (
        in_array($rawRole, ['admin', 'administrator', 'superuser', 'super_user', 'super admin'], true)
        || str_contains($rawRole, 'superuser')
        || str_contains($rawRole, 'administrator')
    ) {
        $userRoleKey = 'admin';
    } elseif (
        in_array($rawRole, ['kawil', 'kepala_wilayah', 'kepala wilayah'], true)
        || str_contains($rawRole, 'kawil')
        || str_contains($rawRole, 'kepala wilayah')
    ) {
        $userRoleKey = 'kawil';
    } elseif (
        in_array($rawRole, ['kasbun', 'kepala_kebun', 'kepala kebun'], true)
        || str_contains($rawRole, 'kasbun')
        || str_contains($rawRole, 'kepala kebun')
    ) {
        $userRoleKey = 'kasbun';
    } else {
        $userRoleKey = 'kasbun';
    }

    $isAdmin = ($userRoleKey === 'admin');
    $isKawil = ($userRoleKey === 'kawil' || $isAdmin);
    $homeHref = $isAdmin ? 'manajemen_user.php' : 'index.php';
    $homeLabel = $isAdmin ? 'Manajemen User' : 'Dashboard';

    $allMenus = [
        ['href' => 'index.php',            'key' => 'dashboard',        'label' => 'Dashboard',           'roles' => ['kawil', 'kasbun'],          'icon' => 'M4 4h6.5v6.5H4V4zm9.5 0H20v6.5h-6.5V4zM4 13.5h6.5V20H4v-6.5zm9.5 0H20V20h-6.5v-6.5z'],
        ['href' => 'aktivitas.php',        'key' => 'aktivitas',        'label' => 'Data Aktivitas',      'roles' => ['kawil', 'kasbun'],          'icon' => 'M4 6h2v2H4V6zm4 0h12v2H8V6zm-4 5h2v2H4v-2zm4 0h12v2H8v-2zm-4 5h2v2H4v-2zm4 0h12v2H8v-2z'],
        ['href' => 'lokasi_aktivitas.php', 'key' => 'lokasi_aktivitas', 'label' => 'Lokasi Aktivitas',   'roles' => ['kawil', 'kasbun'],          'icon' => 'M12 2a7 7 0 0 0-7 7c0 5.25 7 13 7 13s7-7.75 7-13a7 7 0 0 0-7-7zm0 9.5A2.5 2.5 0 1 1 12 6.5a2.5 2.5 0 0 1 0 5z'],
        ['href' => 'rencana.php',          'key' => 'rencana',          'label' => 'Monitoring Interval', 'roles' => ['kawil', 'kasbun'],          'icon' => 'M12 3a9 9 0 1 0 9 9 9 9 0 0 0-9-9zm4.2 10.2H11.5a.75.75 0 0 1-.75-.75V7.5a.75.75 0 0 1 1.5 0v4.2h3.95a.75.75 0 0 1 0 1.5z'],
        ['href' => 'forecast.php',         'key' => 'forecast',         'label' => 'Forecast Aktivitas',  'roles' => ['kawil', 'kasbun'],          'icon' => 'M4 19V5h2v12h14v2H4zm4-4V9h2v6H8zm4 0V6h2v9h-2zm4 0v-4h2v4h-2z'],
        ['href' => 'import.php',           'key' => 'import',           'label' => 'Impor Excel SAP',     'roles' => ['kawil'],                    'icon' => 'M12 3l5 5h-3.5v6h-3V8H7l5-5zM5 17h14v3H5v-3z'],
        ['href' => 'manajemen_user.php',   'key' => 'manajemen_user',   'label' => 'Manajemen User',      'roles' => ['kawil', 'admin'],           'icon' => 'M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5s-3 1.34-3 3 1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z'],
    ];

    $menus = array_values(array_filter($allMenus, static function (array $item) use ($userRoleKey): bool {
        return in_array($userRoleKey, $item['roles'], true);
    }));

    if ($menus === []) {
        $menus = array_values(array_filter($allMenus, static function (array $item): bool {
            return in_array('kasbun', $item['roles'], true);
        }));
    }

    $userLabel = 'Pengguna';
    $userRole  = 'Estate Plantation Group 1';
    if (is_array($user)) {
        $userLabel = (string) ($user['nama'] ?? $user['nama_lengkap'] ?? $user['username'] ?? 'Pengguna');
        $userRole  = (string) ($user['role'] ?? $user['jabatan'] ?? $user['wilayah'] ?? 'Estate Plantation Group 1');
    } elseif (is_string($user) && $user !== '') {
        $userLabel = $user;
    }
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
        <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?> | Estate Plantation Group 1</title>
        <link rel="icon" type="<?= htmlspecialchars($favicon['type'], ENT_QUOTES, 'UTF-8') ?>" href="<?= htmlspecialchars($favicon['href'], ENT_QUOTES, 'UTF-8') ?>">
        <link rel="shortcut icon" type="<?= htmlspecialchars($favicon['type'], ENT_QUOTES, 'UTF-8') ?>" href="<?= htmlspecialchars($favicon['href'], ENT_QUOTES, 'UTF-8') ?>">
        <link rel="apple-touch-icon" href="<?= htmlspecialchars($favicon['href'], ENT_QUOTES, 'UTF-8') ?>">
        <link rel="stylesheet" href="<?= htmlspecialchars($cssHref, ENT_QUOTES, 'UTF-8') ?>">
        <script>
        (function () {
            try {
                var saved = localStorage.getItem('ggf_theme');
                if (saved === 'dark' || saved === 'light') {
                    document.documentElement.setAttribute('data-theme', saved);
                }
            } catch (e) {}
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
                --ggf-glass: rgba(255, 255, 255, 0.88);
            }

            :root[data-theme="dark"] {
                --ggf-green-soft: #1a3324;
                --ggf-gold-soft: #3a3114;
                --ggf-bg: #0e1712;
                --ggf-surface: #15231b;
                --ggf-text: #e8f1ea;
                --ggf-muted: #9db3a4;
                --ggf-line: #274033;
                --ggf-glass: rgba(21, 35, 27, 0.88);
            }

            :root {
                /* Token gaya iOS (hanya bentuk, bayangan & animasi) */
                --ios-ease: cubic-bezier(0.32, 0.72, 0, 1);
                --ios-spring: cubic-bezier(0.34, 1.56, 0.64, 1);
                --ios-radius-s: 12px;
                --ios-radius-m: 16px;
                --ios-radius-l: 22px;
                --ios-hairline: 0.5px;
                --ios-shadow-1: 0 1px 2px rgba(20, 91, 37, 0.05), 0 4px 14px rgba(20, 91, 37, 0.05);
                --ios-shadow-2: 0 2px 4px rgba(20, 91, 37, 0.06), 0 12px 32px rgba(20, 91, 37, 0.10);
                --ios-safe-top: env(safe-area-inset-top, 0px);
                --ios-safe-bottom: env(safe-area-inset-bottom, 0px);
                --ios-safe-left: env(safe-area-inset-left, 0px);
                --ios-safe-right: env(safe-area-inset-right, 0px);
            }

            *, *::before, *::after {
                box-sizing: border-box;
                -webkit-tap-highlight-color: transparent;
            }

            html, body {
                max-width: 100%;
                overflow-x: clip;
            }

            html {
                -webkit-text-size-adjust: 100%;
                text-size-adjust: 100%;
                scroll-behavior: smooth;
            }

            body {
                margin: 0;
                font-family: -apple-system, BlinkMacSystemFont, "SF Pro Display", "SF Pro Text", "Helvetica Neue", "Segoe UI", Roboto, Arial, sans-serif;
                background: radial-gradient(circle at top left, #eef6f0 0%, var(--ggf-bg) 42%, #f2f6f3 100%) !important;
                color: var(--ggf-text) !important;
                font-size: 14px;
                line-height: 1.5;
                -webkit-font-smoothing: antialiased;
                -moz-osx-font-smoothing: grayscale;
                text-rendering: optimizeLegibility;
                -webkit-touch-callout: none;
            }

            ::selection {
                background: var(--ggf-green-soft);
                color: var(--ggf-green-dark);
            }

            /* Scrollbar tipis ala iOS */
            * {
                scrollbar-width: thin;
                scrollbar-color: rgba(100, 116, 107, 0.35) transparent;
            }
            *::-webkit-scrollbar { width: 8px; height: 8px; }
            *::-webkit-scrollbar-track { background: transparent; }
            *::-webkit-scrollbar-thumb {
                background: rgba(100, 116, 107, 0.32);
                border-radius: 999px;
                border: 2px solid transparent;
                background-clip: content-box;
            }

            .ggf-shell {
                min-height: 100vh;
                display: flex;
                width: 100%;
                max-width: 100%;
                overflow-x: clip;
            }

            /* Sidebar iOS Grouped Panel */
            .ggf-sidebar {
                width: 260px;
                background: rgba(255, 255, 255, 0.94) !important;
                backdrop-filter: saturate(180%) blur(24px);
                -webkit-backdrop-filter: saturate(180%) blur(24px);
                color: var(--ggf-text) !important;
                border-right: var(--ios-hairline) solid var(--ggf-line) !important;
                padding: 0 0 22px;
                padding-left: var(--ios-safe-left);
                flex-shrink: 0;
                display: flex;
                flex-direction: column;
                box-shadow: none;
            }

            a.ggf-brand {
                display: flex;
                align-items: center;
                gap: 11px;
                width: 100%;
                height: 74px;
                padding: 0 16px;
                border-bottom: var(--ios-hairline) solid var(--ggf-line);
                margin-bottom: 12px;
                text-decoration: none;
                color: inherit;
                cursor: pointer;
                border-radius: 0;
                overflow: visible;
                transition: opacity 0.25s var(--ios-ease), transform 0.2s var(--ios-ease);
            }

            a.ggf-brand:hover {
                opacity: 0.92;
            }

            a.ggf-brand:active {
                opacity: 0.8;
            }

            .ggf-brand-logo {
                background: transparent;
                border: none;
                box-shadow: none;
                padding: 0;
                border-radius: 0;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                flex-shrink: 0;
                overflow: visible;
            }

            .ggf-brand-logo img {
                background: transparent;
                width: 64px;
                height: auto;
                max-height: none;
                display: block;
                object-fit: contain;
                overflow: visible;
                filter: none;
            }

            .ggf-brand-text {
                min-width: 0;
                flex: 1;
            }

            .ggf-brand-text strong {
                display: block;
                font-size: 12px;
                font-weight: 700;
                letter-spacing: -0.015em;
                color: var(--ggf-green-dark);
                line-height: 1.25;
                white-space: nowrap;
            }

            .ggf-brand-text span {
                display: block;
                font-size: 9px;
                font-weight: 700;
                color: var(--ggf-muted);
                margin-top: 2px;
                letter-spacing: 0.7px;
                white-space: nowrap;
            }

            .ggf-nav-label {
                font-size: 12px;
                font-weight: 700;
                text-transform: uppercase;
                letter-spacing: 0.6px;
                color: var(--ggf-muted);
                padding: 12px 24px 6px;
            }

            .ggf-nav {
                padding: 0 12px;
            }

            .ggf-nav a {
                display: flex;
                align-items: center;
                gap: 11px;
                min-height: 44px;
                padding: 11px 14px;
                margin-bottom: 4px;
                border-radius: var(--ios-radius-s) !important;
                color: var(--ggf-text);
                text-decoration: none;
                font-size: 13.5px;
                font-weight: 500;
                letter-spacing: -0.01em;
                transition:
                    background-color 0.25s var(--ios-ease),
                    color 0.25s var(--ios-ease),
                    transform 0.2s var(--ios-ease),
                    opacity 0.2s var(--ios-ease),
                    box-shadow 0.25s var(--ios-ease);
            }

            .ggf-nav a .ggf-nav-icon {
                width: 20px;
                height: 20px;
                flex-shrink: 0;
                fill: currentColor;
                opacity: 0.85;
            }

            .ggf-nav a:hover {
                background: var(--ggf-green-soft);
                color: var(--ggf-green-dark);
            }

            .ggf-nav a:active {
                transform: scale(0.97);
                opacity: 0.88;
            }

            .ggf-nav a.is-active {
                background: linear-gradient(135deg, var(--ggf-green) 0%, var(--ggf-green-dark) 100%) !important;
                color: #ffffff !important;
                font-weight: 600;
                border-left: 0 !important;
                box-shadow:
                    inset 4px 0 0 var(--ggf-gold),
                    0 6px 16px rgba(30, 126, 52, 0.24);
            }

            .ggf-nav a.is-active .ggf-nav-icon {
                opacity: 1;
            }

            #ggfSidebar[data-desktop-hidden="1"] {
                display: none !important;
            }

            /* Main & Frosted Topbar iOS */
            .ggf-main {
                flex: 1;
                min-width: 0;
                max-width: 100%;
                overflow-x: clip;
                display: flex;
                flex-direction: column;
            }

            .ggf-topbar {
                background: rgba(255, 255, 255, 0.82) !important;
                backdrop-filter: saturate(180%) blur(24px);
                -webkit-backdrop-filter: saturate(180%) blur(24px);
                border-bottom: var(--ios-hairline) solid var(--ggf-line) !important;
                min-height: 64px;
                padding: calc(10px + var(--ios-safe-top)) max(26px, var(--ios-safe-right)) 10px max(26px, var(--ios-safe-left));
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 14px;
                position: sticky;
                top: 0;
                z-index: 40;
                overflow: visible;
                box-shadow: none;
            }

            .ggf-topbar-left {
                display: flex;
                align-items: center;
                gap: 12px;
                min-width: 0;
                flex: 1 1 auto;
            }

            .ggf-toggle-btn {
                width: 42px;
                height: 42px;
                border: var(--ios-hairline) solid var(--ggf-line) !important;
                background: var(--ggf-green-soft) !important;
                color: var(--ggf-green-dark) !important;
                border-radius: 14px !important;
                font-size: 17px;
                flex-shrink: 0;
                cursor: pointer;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                box-shadow: none;
                transition: background-color 0.25s var(--ios-ease), transform 0.2s var(--ios-ease);
            }

            .ggf-toggle-btn:hover {
                background: #dff0e3 !important;
            }

            .ggf-toggle-btn:active {
                transform: scale(0.92);
            }

            .ggf-page-title {
                margin: 0;
                font-size: 20px;
                font-weight: 700;
                letter-spacing: -0.022em;
                color: var(--ggf-text);
                line-height: 1.25;
            }

            .ggf-page-sub {
                margin: 2px 0 0;
                font-size: 12.5px;
                color: var(--ggf-muted);
                line-height: 1.35;
                letter-spacing: -0.005em;
            }

            .ggf-topbar-right {
                display: flex;
                align-items: center;
                gap: 10px;
                flex-wrap: wrap;
                flex-shrink: 0;
            }

            .ggf-user-pill {
                background: var(--ggf-gold-soft);
                color: #5c4300;
                border: var(--ios-hairline) solid #f2dc86;
                padding: 6px 14px;
                border-radius: 999px;
                font-size: 12px;
                font-weight: 600;
            }

            /* Tombol iOS */
            .ggf-btn {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                gap: 6px;
                min-height: 44px;
                padding: 10px 20px;
                border-radius: 14px !important;
                font-family: inherit;
                font-size: 13px;
                font-weight: 600;
                letter-spacing: -0.01em;
                text-decoration: none;
                border: var(--ios-hairline) solid transparent;
                cursor: pointer;
                -webkit-user-select: none;
                user-select: none;
                transition:
                    transform 0.2s var(--ios-ease),
                    opacity 0.2s var(--ios-ease),
                    background-color 0.25s var(--ios-ease),
                    box-shadow 0.25s var(--ios-ease);
            }

            .ggf-btn:active {
                transform: scale(0.96);
                opacity: 0.86;
            }

            .ggf-btn-primary {
                background: linear-gradient(180deg, #228c3a 0%, var(--ggf-green) 100%) !important;
                color: #ffffff !important;
                box-shadow: 0 2px 4px rgba(30, 126, 52, 0.18), 0 8px 18px rgba(30, 126, 52, 0.18);
            }

            .ggf-btn-primary:hover {
                background: linear-gradient(180deg, var(--ggf-green) 0%, var(--ggf-green-dark) 100%) !important;
            }

            .ggf-btn-outline {
                background: var(--ggf-surface) !important;
                color: var(--ggf-green-dark) !important;
                border-color: var(--ggf-line) !important;
                box-shadow: none;
            }

            .ggf-btn-outline:hover {
                background: var(--ggf-green-soft) !important;
            }

            .ggf-btn:focus-visible,
            .ggf-nav a:focus-visible,
            .ggf-toggle-btn:focus-visible,
            .ggf-profile-btn:focus-visible {
                outline: none;
                box-shadow: 0 0 0 4px rgba(30, 126, 52, 0.22) !important;
            }

            /* Konten & Kartu iOS */
            .ggf-content {
                flex: 1;
                padding: 24px max(26px, var(--ios-safe-right)) 24px max(26px, var(--ios-safe-left));
                max-width: 1480px;
                width: 100%;
                min-width: 0;
                overflow-x: clip;
                margin: 0 auto;
            }

            .ggf-card {
                background: var(--ggf-surface) !important;
                border: var(--ios-hairline) solid var(--ggf-line) !important;
                border-radius: var(--ios-radius-l) !important;
                padding: 20px 22px !important;
                margin-bottom: 18px;
                box-shadow: var(--ios-shadow-1) !important;
                min-width: 0;
                max-width: 100%;
                transition: box-shadow 0.3s var(--ios-ease);
            }

            @media (hover: hover) {
                .ggf-card:hover {
                    box-shadow: var(--ios-shadow-2) !important;
                }
            }

            /* Input & Select iOS di dalam konten */
            .ggf-content input[type="text"],
            .ggf-content input[type="number"],
            .ggf-content input[type="date"],
            .ggf-content input[type="search"],
            .ggf-content input[type="password"],
            .ggf-content input[type="email"],
            .ggf-content textarea,
            .ggf-content select {
                min-height: 44px;
                border-radius: var(--ios-radius-s) !important;
                border: var(--ios-hairline) solid var(--ggf-line) !important;
                background-color: #fafcfb !important;
                color: var(--ggf-text) !important;
                padding: 9px 12px;
                font-family: inherit;
                letter-spacing: -0.01em;
                -webkit-appearance: none;
                appearance: none;
                transition:
                    border-color 0.25s var(--ios-ease),
                    box-shadow 0.25s var(--ios-ease),
                    background-color 0.25s var(--ios-ease);
            }

            /* Panah select ala iOS (warna = --ggf-muted #64746b) */
            .ggf-content select {
                padding-right: 34px;
                background-image: url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='12' height='8' viewBox='0 0 12 8'><path d='M1 1.5l5 5 5-5' fill='none' stroke='%2364746b' stroke-width='1.8' stroke-linecap='round' stroke-linejoin='round'/></svg>");
                background-repeat: no-repeat;
                background-position: right 12px center;
                background-size: 12px 8px;
            }

            .ggf-content input:focus,
            .ggf-content select:focus,
            .ggf-content textarea:focus {
                outline: none;
                background-color: #ffffff !important;
                border: 1px solid var(--ggf-green) !important;
                box-shadow: 0 0 0 3.5px rgba(30, 126, 52, 0.14) !important;
            }

            .ggf-footer {
                padding: 15px 26px calc(15px + var(--ios-safe-bottom));
                border-top: var(--ios-hairline) solid var(--ggf-line);
                background: rgba(255, 255, 255, 0.85);
                backdrop-filter: blur(14px);
                -webkit-backdrop-filter: blur(14px);
                font-size: 12px;
                color: var(--ggf-muted);
                display: flex;
                justify-content: space-between;
                flex-wrap: wrap;
                gap: 8px;
            }

            /* Tabel iOS */
            .table-wrap,
            body .rn-table-wrap,
            body .akt-table-wrap,
            body .imp-table-wrap,
            body .fc-modal-table-wrap {
                max-height: 480px;
                overflow-y: auto;
                overflow-x: auto;
                width: 100%;
                max-width: 100%;
                border: var(--ios-hairline) solid var(--ggf-line) !important;
                border-radius: var(--ios-radius-m) !important;
                background: var(--ggf-surface) !important;
                box-shadow: var(--ios-shadow-1) !important;
                -webkit-overflow-scrolling: touch;
                overscroll-behavior: auto !important;
                overflow-anchor: none;
            }

            .table-wrap table,
            .ggf-content table {
                width: 100%;
                border-collapse: separate;
                border-spacing: 0;
                font-size: 13px;
                color: var(--ggf-text);
                background: var(--ggf-surface);
            }

            .table-wrap thead th,
            .ggf-content table thead th {
                position: sticky;
                top: 0;
                z-index: 3;
                background: linear-gradient(180deg, #1b722f 0%, var(--ggf-green-dark) 100%) !important;
                color: #ffffff !important;
                font-weight: 700 !important;
                font-size: 12px;
                letter-spacing: 0.2px;
                text-align: left;
                padding: 14px 16px;
                border-bottom: 3px solid var(--ggf-gold) !important;
                border-right: 1px solid rgba(255, 255, 255, 0.14);
                box-shadow: none;
                white-space: nowrap;
            }

            .table-wrap thead th:first-child,
            .ggf-content table thead th:first-child {
                border-top-left-radius: var(--ios-radius-m);
            }

            .table-wrap thead th:last-child,
            .ggf-content table thead th:last-child {
                border-right: none;
                border-top-right-radius: var(--ios-radius-m);
            }

            .table-wrap thead th a,
            .table-wrap thead th button,
            .table-wrap thead th span,
            .ggf-content table thead th a,
            .ggf-content table thead th button,
            .ggf-content table thead th span {
                color: #ffffff !important;
                text-decoration: none;
                font-weight: 700;
            }

            .table-wrap thead th a:hover,
            .table-wrap thead th button:hover,
            .ggf-content table thead th a:hover,
            .ggf-content table thead th button:hover {
                color: var(--ggf-gold) !important;
            }

            .table-wrap tbody td,
            .ggf-content table tbody td {
                padding: 13px 16px;
                border-bottom: var(--ios-hairline) solid #cfdcd3;
                border-right: 0;
                vertical-align: middle;
            }

            .table-wrap tbody tr:last-child td,
            .ggf-content table tbody tr:last-child td {
                border-bottom: 0;
            }

            .table-wrap tbody tr:nth-child(even),
            .ggf-content table tbody tr:nth-child(even) {
                background-color: #f8fbf9;
            }

            .table-wrap tbody tr,
            .ggf-content table tbody tr {
                transition: background-color 0.2s var(--ios-ease);
            }

            .table-wrap tbody tr:hover,
            .ggf-content table tbody tr:hover {
                background-color: var(--ggf-green-soft) !important;
            }

            .table-wrap tbody tr:active,
            .ggf-content table tbody tr:active {
                background-color: var(--ggf-green-soft) !important;
            }

            /* Pin 5 kolom pertama (No., Wilayah, Lokasi, Status Tanaman, Deskripsi Aktivitas) saat scroll horizontal */
            .table-wrap th[data-ggf-pin],
            .table-wrap td[data-ggf-pin],
            .ggf-content table th[data-ggf-pin],
            .ggf-content table td[data-ggf-pin] {
                position: sticky;
                background-clip: padding-box;
                white-space: nowrap;
            }
            .table-wrap tbody td[data-ggf-pin],
            .ggf-content table tbody td[data-ggf-pin] {
                z-index: 2;
                background-color: var(--ggf-surface);
            }
            .table-wrap tbody tr:nth-child(even) td[data-ggf-pin],
            .ggf-content table tbody tr:nth-child(even) td[data-ggf-pin] {
                background-color: #f8fbf9;
            }
            :root[data-theme="dark"] .table-wrap tbody tr:nth-child(even) td[data-ggf-pin],
            :root[data-theme="dark"] .ggf-content table tbody tr:nth-child(even) td[data-ggf-pin] {
                background-color: var(--glass-row);
            }
            .table-wrap tbody tr:hover td[data-ggf-pin],
            .ggf-content table tbody tr:hover td[data-ggf-pin] {
                background-color: var(--ggf-green-soft) !important;
            }
            .table-wrap thead th[data-ggf-pin],
            .ggf-content table thead th[data-ggf-pin] {
                z-index: 5;
                background: linear-gradient(180deg, #1b722f 0%, var(--ggf-green-dark) 100%) !important;
            }
            .table-wrap th[data-ggf-pin-last],
            .table-wrap td[data-ggf-pin-last],
            .ggf-content table th[data-ggf-pin-last],
            .ggf-content table td[data-ggf-pin-last] {
                box-shadow: 3px 0 8px -3px rgba(20, 91, 37, 0.16);
                border-right: 1px solid var(--ggf-line);
            }
            :root[data-theme="dark"] .table-wrap th[data-ggf-pin-last],
            :root[data-theme="dark"] .table-wrap td[data-ggf-pin-last],
            :root[data-theme="dark"] .ggf-content table th[data-ggf-pin-last],
            :root[data-theme="dark"] .ggf-content table td[data-ggf-pin-last] {
                box-shadow: 3px 0 10px -3px rgba(0, 0, 0, 0.45);
            }

            /* Profil Dropdown di Topbar gaya iOS (popover) */
            .ggf-profile-menu {
                position: relative;
                display: inline-flex;
                align-items: center;
            }
            .ggf-profile-btn {
                display: inline-flex;
                align-items: center;
                gap: 9px;
                min-height: 40px;
                background: var(--ggf-surface, #ffffff);
                border: var(--ios-hairline) solid var(--ggf-line, #dce5de);
                border-radius: 999px;
                padding: 5px 12px 5px 14px;
                cursor: pointer;
                font-family: inherit;
                font-size: 13.5px;
                font-weight: 600;
                color: var(--ggf-green-dark, #145b25);
                box-shadow: none;
                transition: background-color 0.25s var(--ios-ease), border-color 0.25s var(--ios-ease), transform 0.2s var(--ios-ease);
            }
            .ggf-profile-btn:hover,
            .ggf-profile-btn[aria-expanded="true"] {
                background: var(--ggf-green-soft, #edf6ef);
                border-color: rgba(30, 126, 52, 0.28);
            }
            .ggf-profile-btn:active {
                transform: scale(0.96);
            }
            .ggf-profile-name {
                white-space: nowrap;
                line-height: 1.2;
            }
            .ggf-profile-avatar {
                width: 30px;
                height: 30px;
                border-radius: 50%;
                background: var(--ggf-gold-soft, #fff8dc);
                border: 1px solid var(--ggf-gold, #f5b800);
                color: var(--ggf-green-dark, #145b25);
                display: inline-flex;
                align-items: center;
                justify-content: center;
                flex-shrink: 0;
            }
            .ggf-profile-avatar svg {
                width: 17px;
                height: 17px;
                fill: currentColor;
            }
            .ggf-profile-caret {
                font-size: 11px;
                color: var(--ggf-green-dark, #145b25);
                line-height: 1;
                transition: transform 0.3s var(--ios-ease);
            }
            .ggf-profile-btn[aria-expanded="true"] .ggf-profile-caret {
                transform: rotate(180deg);
            }
            .ggf-profile-dropdown {
                display: block;
                visibility: hidden;
                opacity: 0;
                pointer-events: none;
                transform-origin: top right;
                transform: scale(0.92) translateY(-6px);
                position: absolute;
                right: 0;
                top: calc(100% + 8px);
                min-width: 224px;
                background: rgba(255, 255, 255, 0.96);
                -webkit-backdrop-filter: saturate(180%) blur(24px);
                backdrop-filter: saturate(180%) blur(24px);
                border: var(--ios-hairline) solid var(--ggf-line, #dce5de);
                border-radius: var(--ios-radius-m);
                box-shadow: var(--ios-shadow-2);
                overflow: hidden;
                z-index: 999;
                transition:
                    opacity 0.22s var(--ios-ease),
                    transform 0.32s var(--ios-spring),
                    visibility 0s linear 0.22s;
            }
            .ggf-profile-dropdown.is-open {
                visibility: visible;
                opacity: 1;
                pointer-events: auto;
                transform: scale(1) translateY(0);
                transition:
                    opacity 0.22s var(--ios-ease),
                    transform 0.32s var(--ios-spring),
                    visibility 0s;
            }
            .ggf-profile-meta {
                padding: 12px 15px;
                background: var(--ggf-green-soft, #edf6ef);
                border-bottom: var(--ios-hairline) solid var(--ggf-line, #dce5de);
            }
            .ggf-profile-meta strong {
                display: block;
                font-size: 13px;
                color: var(--ggf-green-dark, #145b25);
            }
            .ggf-profile-meta span {
                display: block;
                font-size: 11px;
                color: var(--ggf-muted, #64746b);
                margin-top: 2px;
            }
            .ggf-profile-dropdown a {
                display: flex;
                align-items: center;
                gap: 11px;
                min-height: 44px;
                padding: 11px 15px;
                font-size: 13.5px;
                font-weight: 500;
                color: var(--ggf-text, #1c2b22);
                text-decoration: none;
                transition: background-color 0.18s var(--ios-ease), color 0.18s var(--ios-ease);
            }
            .ggf-profile-dropdown a:hover,
            .ggf-profile-dropdown a:active {
                background: var(--ggf-green-soft, #edf6ef);
                color: var(--ggf-green-dark, #145b25);
            }
            .ggf-profile-dropdown a svg {
                width: 16px;
                height: 16px;
                fill: currentColor;
                flex-shrink: 0;
            }
            .ggf-profile-divider {
                height: var(--ios-hairline);
                background: var(--ggf-line, #dce5de);
                margin: 0;
            }
            .ggf-profile-dropdown a.is-danger:hover {
                background: #fef3f2;
                color: #b42318;
            }
            .ggf-profile-dropdown a.is-danger:hover svg {
                fill: #b42318;
            }

            /* Animasi masuk halaman */
            @keyframes ggf-ios-rise {
                from { opacity: 0; transform: translateY(10px); }
                to   { opacity: 1; transform: translateY(0); }
            }
            .ggf-content > * {
                animation: ggf-ios-rise 0.5s var(--ios-ease) both;
            }
            .ggf-content > *:nth-child(2) { animation-delay: 0.04s; }
            .ggf-content > *:nth-child(3) { animation-delay: 0.08s; }
            .ggf-content > *:nth-child(4) { animation-delay: 0.12s; }
            .ggf-content > *:nth-child(5) { animation-delay: 0.16s; }
            .ggf-content > *:nth-child(n+6) { animation-delay: 0.2s; }

            @media (max-width: 820px) {
                .ggf-shell {
                    flex-direction: column;
                }

                .ggf-sidebar {
                    display: none;
                    position: static;
                    width: 100%;
                    flex-shrink: 0;
                    padding: 14px 14px 18px;
                    margin-left: 0;
                }

                .ggf-topbar {
                    height: auto;
                    min-height: 64px;
                    padding: calc(10px + var(--ios-safe-top)) max(16px, var(--ios-safe-right)) 10px max(16px, var(--ios-safe-left));
                }

                .ggf-page-title {
                    font-size: 18px;
                }

                .ggf-content {
                    padding: 16px max(16px, var(--ios-safe-right)) 16px max(16px, var(--ios-safe-left));
                }

                .ggf-card {
                    border-radius: var(--ios-radius-m) !important;
                    padding: 16px !important;
                }

                .ggf-footer {
                    padding: 12px 16px calc(12px + var(--ios-safe-bottom));
                }

                .ggf-profile-name {
                    max-width: 96px;
                    overflow: hidden;
                    text-overflow: ellipsis;
                }

                /* 16px mencegah Safari iOS zoom otomatis saat input fokus */
                .ggf-content input[type="text"],
                .ggf-content input[type="number"],
                .ggf-content input[type="date"],
                .ggf-content input[type="search"],
                .ggf-content input[type="password"],
                .ggf-content input[type="email"],
                .ggf-content textarea,
                .ggf-content select {
                    font-size: 16px;
                }

                #ggfSidebar {
                    display: none !important;
                    position: static !important;
                    width: 100% !important;
                    margin-left: 0 !important;
                    transform: none !important;
                    transition: none !important;
                }
                #ggfSidebar[data-mobile-open="1"] {
                    display: flex !important;
                    flex-direction: column !important;
                    position: static !important;
                    width: auto !important;
                    margin: 10px 12px 0 !important;
                    border: var(--ios-hairline) solid var(--ggf-line) !important;
                    border-radius: var(--ios-radius-l) !important;
                    box-shadow: var(--ios-shadow-2) !important;
                    overflow: hidden;
                    transform: none !important;
                    animation: ggf-ios-sheet 0.38s var(--ios-ease) both;
                }

                @keyframes ggf-ios-sheet {
                    from { opacity: 0; transform: translateY(-10px) scale(0.98); }
                    to   { opacity: 1; transform: translateY(0) scale(1); }
                }
            }

            @keyframes ggf-ios-fade {
                from { opacity: 0; }
                to   { opacity: 1; }
            }
            @keyframes ggf-ios-pop {
                from { opacity: 0; transform: translateY(14px) scale(0.94); }
                to   { opacity: 1; transform: translateY(0) scale(1); }
            }
            @keyframes ggf-ios-drop {
                from { opacity: 0; transform: translateY(-6px) scale(0.97); }
                to   { opacity: 1; transform: translateY(0) scale(1); }
            }

            body .la-filter-grid label,
            body .rn-field label,
            body .fc-field label,
            body .akt-filters label {
                letter-spacing: -0.005em;
            }

            body .la-filter-grid select,
            body .rn-field input,
            body .rn-field select,
            body .fc-field input,
            body .fc-field select,
            body .akt-filters input,
            body .akt-filters select {
                min-height: 44px;
                border-radius: var(--ios-radius-s);
                font-family: inherit;
                letter-spacing: -0.01em;
                transition:
                    border-color 0.25s var(--ios-ease),
                    box-shadow 0.25s var(--ios-ease),
                    background-color 0.25s var(--ios-ease);
            }

            body .la-filter-grid select,
            body .rn-field select,
            body .fc-field select,
            body .akt-filters select {
                padding-right: 34px;
                background-image: url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='12' height='8' viewBox='0 0 12 8'><path d='M1 1.5l5 5 5-5' fill='none' stroke='%2364746b' stroke-width='1.8' stroke-linecap='round' stroke-linejoin='round'/></svg>");
                background-repeat: no-repeat;
                background-position: right 12px center;
                background-size: 12px 8px;
            }

            body .la-filter-grid select:focus,
            body .rn-field input:focus,
            body .rn-field select:focus,
            body .fc-field input:focus,
            body .fc-field select:focus,
            body .akt-filters input:focus,
            body .akt-filters select:focus {
                box-shadow: 0 0 0 3.5px rgba(30, 126, 52, 0.14);
            }

            body .ac-list {
                margin-top: 6px;
                border: var(--ios-hairline) solid var(--ggf-line);
                border-radius: var(--ios-radius-m);
                background: rgba(255, 255, 255, 0.97);
                -webkit-backdrop-filter: saturate(180%) blur(24px);
                backdrop-filter: saturate(180%) blur(24px);
                box-shadow: var(--ios-shadow-2);
                overflow-x: hidden;
                overscroll-behavior: contain;
                transform-origin: top center;
            }
            body .ac-list.show {
                animation: ggf-ios-drop 0.28s var(--ios-ease) both;
            }
            body .ac-item {
                min-height: 44px;
                display: flex;
                align-items: center;
                padding: 10px 14px;
                border-bottom: var(--ios-hairline) solid var(--ggf-line);
                transition: background-color 0.18s var(--ios-ease);
            }
            body .ac-item:last-child {
                border-bottom: 0;
            }
            body .ac-empty {
                padding: 12px 14px;
            }

            body .rn-actions,
            body .fc-actions {
                border-top-width: var(--ios-hairline);
            }

            body .rn-metric,
            body .fc-metric {
                border-width: var(--ios-hairline);
                border-radius: var(--ios-radius-l);
                padding: 16px 18px;
                box-shadow: var(--ios-shadow-1);
            }
            body .rn-metric-number,
            body .fc-metric-val {
                letter-spacing: -0.02em;
                font-variant-numeric: tabular-nums;
            }

            body .rn-table-wrap,
            body .akt-table-wrap,
            body .imp-table-wrap {
                border-width: var(--ios-hairline);
                border-radius: var(--ios-radius-m);
                box-shadow: var(--ios-shadow-1);
                -webkit-overflow-scrolling: touch;
                overscroll-behavior: auto !important;
            }
            body table.rn-table th,
            body table.akt-table th,
            body table.imp-table th {
                padding: 14px 16px;
            }
            body table.rn-table td,
            body table.akt-table td,
            body table.imp-table td {
                padding: 13px 16px;
                border-bottom-width: var(--ios-hairline);
            }
            body table.rn-table tbody tr:last-child td,
            body table.akt-table tbody tr:last-child td,
            body table.imp-table tbody tr:last-child td {
                border-bottom: 0;
            }

            body .rn-status,
            body .badge-waktu,
            body .badge-tk,
            body .badge-durasi,
            body .imp-badge,
            body .akt-count,
            body .la-loc-wil {
                border-radius: 999px;
                border-width: var(--ios-hairline);
                letter-spacing: -0.005em;
                font-variant-numeric: tabular-nums;
            }
            body .badge-waktu,
            body .badge-tk {
                padding: 4px 10px;
            }

            body .rn-btn-detail,
            body .imp-btn-del {
                min-height: 34px;
                padding: 6px 14px;
                border-radius: 999px;
                border-width: var(--ios-hairline);
                font-family: inherit;
                letter-spacing: -0.01em;
                transition:
                    transform 0.2s var(--ios-ease),
                    opacity 0.2s var(--ios-ease),
                    background-color 0.25s var(--ios-ease),
                    color 0.25s var(--ios-ease);
            }
            body .rn-btn-detail:active,
            body .imp-btn-del:active {
                transform: scale(0.95);
                opacity: 0.85;
            }

            body .fc-detail-link {
                text-decoration-thickness: 1px;
                text-underline-offset: 3px;
            }

            body .la-loc-btn {
                min-height: 44px;
                border-width: var(--ios-hairline);
                border-top-width: var(--ios-hairline);
                border-radius: var(--ios-radius-l);
                font-family: inherit;
                -webkit-user-select: none;
                user-select: none;
                box-shadow: inset 0 4px 0 var(--ggf-green), var(--ios-shadow-1);
                transition:
                    transform 0.25s var(--ios-ease),
                    box-shadow 0.3s var(--ios-ease),
                    background-color 0.25s var(--ios-ease),
                    border-color 0.25s var(--ios-ease);
            }
            body .la-loc-btn:hover {
                transform: none;
                border-top-color: var(--ggf-green);
                box-shadow: inset 0 4px 0 var(--ggf-gold), var(--ios-shadow-2);
            }
            body .la-loc-btn:active {
                transform: scale(0.97);
            }
            body .la-loc-btn:focus-visible {
                outline: none;
                box-shadow: inset 0 4px 0 var(--ggf-gold), 0 0 0 4px rgba(30, 126, 52, 0.22);
            }
            body .la-loc-code {
                letter-spacing: -0.02em;
            }
            body .la-grid {
                gap: 14px;
            }

            body .la-empty-state,
            body .rn-empty {
                border-radius: var(--ios-radius-l);
            }

            body .imp-notice {
                border-width: var(--ios-hairline);
                border-radius: var(--ios-radius-m);
                animation: ggf-ios-drop 0.4s var(--ios-ease) both;
            }

            body .imp-file-input {
                border-width: var(--ios-hairline);
                border-radius: var(--ios-radius-m);
                font-family: inherit;
                transition: border-color 0.25s var(--ios-ease), box-shadow 0.25s var(--ios-ease);
            }
            body .imp-file-input::file-selector-button {
                margin-right: 12px;
                padding: 8px 16px;
                border: var(--ios-hairline) solid var(--ggf-line);
                border-radius: 999px;
                background: var(--ggf-green-soft);
                color: var(--ggf-green-dark);
                font-family: inherit;
                font-size: 12.5px;
                font-weight: 600;
                cursor: pointer;
                transition: background-color 0.25s var(--ios-ease);
            }
            body .imp-file-input::file-selector-button:hover {
                background: #dff0e3;
            }

            body .akt-pages a,
            body .akt-pages span {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                min-height: 36px;
                min-width: 36px;
                padding: 7px 14px;
                border-radius: 12px;
                font-variant-numeric: tabular-nums;
                transition: background-color 0.25s var(--ios-ease), transform 0.2s var(--ios-ease);
            }
            body .akt-pages a:active {
                transform: scale(0.95);
            }
            body .akt-toolbar h2 {
                letter-spacing: -0.015em;
            }

            body .la-modal-backdrop,
            body .rn-modal-backdrop,
            body .fc-modal-backdrop {
                -webkit-backdrop-filter: blur(10px);
                backdrop-filter: blur(10px);
                animation: ggf-ios-fade 0.25s var(--ios-ease) both;
            }

            body .la-modal,
            body .rn-modal,
            body .fc-modal-card {
                border-radius: 26px;
                box-shadow: 0 4px 8px rgba(0, 0, 0, 0.06), 0 28px 64px rgba(0, 0, 0, 0.26);
                animation: ggf-ios-pop 0.42s var(--ios-spring) both;
            }

            body .la-modal,
            body .rn-modal {
                border-top: 0;
            }
            body .la-modal-head,
            body .rn-modal-head {
                box-shadow: inset 0 5px 0 var(--ggf-gold);
                padding: 18px 22px 16px;
            }
            body .fc-modal-card {
                border-top: 0;
            }
            body .fc-modal-head {
                box-shadow: inset 0 4px 0 var(--ggf-green);
                padding: 18px 22px 16px;
                border-bottom-width: var(--ios-hairline);
            }

            body .la-modal-head h3,
            body .rn-modal-head h3,
            body .fc-modal-head h4 {
                letter-spacing: -0.02em;
            }

            body .la-modal-close,
            body .rn-modal-close,
            body .fc-modal-close {
                width: 34px;
                height: 34px;
                border-radius: 50%;
                border-width: var(--ios-hairline);
                display: inline-flex;
                align-items: center;
                justify-content: center;
                flex-shrink: 0;
                transition: transform 0.2s var(--ios-ease), background-color 0.25s var(--ios-ease);
            }
            body .la-modal-close:active,
            body .rn-modal-close:active,
            body .fc-modal-close:active {
                transform: scale(0.9);
            }

            body .la-modal-body,
            body .rn-modal-body,
            body .fc-modal-body {
                -webkit-overflow-scrolling: touch;
                overscroll-behavior: contain;
            }
            body .la-modal-foot,
            body .rn-modal-foot,
            body .fc-modal-foot {
                border-top-width: var(--ios-hairline);
                padding-bottom: calc(12px + var(--ios-safe-bottom));
            }

            body .fc-modal-banner {
                border-width: var(--ios-hairline);
                border-radius: var(--ios-radius-m);
            }
            body .fc-modal-table-wrap {
                border-width: var(--ios-hairline);
                border-radius: var(--ios-radius-m);
                overscroll-behavior: auto !important;
            }
            body .fc-modal-table td {
                border-bottom-width: var(--ios-hairline);
            }

            @media (max-width: 820px) {
                body .la-filter-grid select,
                body .rn-field input,
                body .rn-field select,
                body .fc-field input,
                body .fc-field select,
                body .akt-filters input,
                body .akt-filters select {
                    font-size: 16px;
                }

                body .la-modal,
                body .rn-modal,
                body .fc-modal-card {
                    border-radius: 22px;
                }
                body .la-modal-backdrop,
                body .rn-modal-backdrop,
                body .fc-modal-backdrop {
                    padding: 12px;
                }
            }

            :root {
                --glass-hi: inset 0 1px 0 rgba(255, 255, 255, 0.75);
                --glass-bg: rgba(255, 255, 255, 0.70);
                --glass-bg-strong: rgba(255, 255, 255, 0.86);
                --glass-field: #fafcfb;
                --glass-row: #f8fbf9;
                --glass-rule: #cfdcd3;
                --page-glow: radial-gradient(circle at top left, #eef6f0 0%, #f6f8f6 42%, #f2f6f3 100%);
            }
            :root[data-theme="dark"] {
                --glass-hi: inset 0 1px 0 rgba(255, 255, 255, 0.08);
                --glass-bg: rgba(21, 35, 27, 0.66);
                --glass-bg-strong: rgba(21, 35, 27, 0.88);
                --glass-field: #101c15;
                --glass-row: #122019;
                --glass-rule: #274033;
                --page-glow: radial-gradient(circle at top left, #14261b 0%, #0e1712 46%, #0b130f 100%);
            }

            body {
                background: var(--page-glow) !important;
                background-attachment: fixed !important;
            }

            .ggf-sidebar {
                background: var(--glass-bg-strong) !important;
                box-shadow: var(--glass-hi), var(--ios-shadow-1) !important;
            }
            .ggf-topbar {
                background: var(--glass-bg) !important;
                box-shadow: var(--glass-hi) !important;
            }
            .ggf-footer {
                background: var(--glass-bg);
            }
            .ggf-content input[type="text"],
            .ggf-content input[type="number"],
            .ggf-content input[type="date"],
            .ggf-content input[type="search"],
            .ggf-content input[type="password"],
            .ggf-content input[type="email"],
            .ggf-content textarea,
            .ggf-content select {
                background-color: var(--glass-field) !important;
            }
            .ggf-content input:focus,
            .ggf-content select:focus,
            .ggf-content textarea:focus {
                background-color: var(--ggf-surface) !important;
            }
            .table-wrap tbody tr:nth-child(even),
            .ggf-content table tbody tr:nth-child(even) {
                background-color: var(--glass-row);
            }
            .table-wrap tbody td,
            .ggf-content table tbody td {
                border-bottom-color: var(--glass-rule);
            }
            .ggf-profile-dropdown,
            body .ac-list {
                background: var(--glass-bg-strong);
            }
            .ggf-toggle-btn:hover {
                background: var(--ggf-green-soft) !important;
                filter: brightness(0.97);
            }
            .ggf-user-pill {
                background: var(--ggf-gold-soft);
                color: var(--ggf-text);
            }

            .ggf-card {
                border-radius: 26px !important;
                box-shadow: var(--glass-hi), var(--ios-shadow-1) !important;
            }
            .ggf-btn {
                border-radius: 999px !important;
                padding: 10px 22px;
            }
            .ggf-toggle-btn {
                border-radius: 50% !important;
            }
            .ggf-nav a {
                border-radius: 14px !important;
            }
            .ggf-content input[type="text"],
            .ggf-content input[type="number"],
            .ggf-content input[type="date"],
            .ggf-content input[type="search"],
            .ggf-content input[type="password"],
            .ggf-content input[type="email"],
            .ggf-content textarea,
            .ggf-content select {
                border-radius: 14px !important;
            }
            .table-wrap {
                border-radius: 20px !important;
            }
            body .rn-metric,
            body .fc-metric {
                border-radius: 22px;
                box-shadow: var(--glass-hi), var(--ios-shadow-1);
            }

            :root[data-theme="dark"] .ggf-brand-text strong,
            :root[data-theme="dark"] .ggf-profile-btn,
            :root[data-theme="dark"] .ggf-profile-caret,
            :root[data-theme="dark"] .ggf-profile-avatar,
            :root[data-theme="dark"] .ggf-profile-meta strong,
            :root[data-theme="dark"] .ggf-toggle-btn,
            :root[data-theme="dark"] .ggf-btn-outline,
            :root[data-theme="dark"] .ggf-nav a:hover,
            :root[data-theme="dark"] .ggf-profile-dropdown a:hover {
                color: #6fd28a !important;
            }
            :root[data-theme="dark"] .ggf-profile-dropdown {
                box-shadow: var(--glass-hi), 0 12px 32px rgba(0, 0, 0, 0.45);
            }

            @media (min-width: 821px) {
                .ggf-sidebar {
                    position: sticky;
                    top: 12px;
                    align-self: flex-start;
                    height: calc(100vh - 24px);
                    margin: 12px 0 12px 12px;
                    border: var(--ios-hairline) solid var(--ggf-line) !important;
                    border-radius: 28px;
                    overflow-y: auto;
                    overflow-x: hidden;
                }
                a.ggf-brand {
                    border-radius: 28px 28px 0 0;
                }
                .ggf-topbar {
                    top: 12px;
                    margin: 12px 16px 0;
                    border: var(--ios-hairline) solid var(--ggf-line) !important;
                    border-radius: 24px;
                    padding-left: 22px;
                    padding-right: 22px;
                }
            }

            .ggf-content select,
            body .la-filter-grid select,
            body .rn-field select,
            body .fc-field select,
            body .akt-filters select {
                text-overflow: ellipsis;
                white-space: nowrap;
                overflow: hidden;
            }

            select option {
                font-family: inherit;
                font-size: 14px;
                color: var(--ggf-text);
                background-color: var(--ggf-surface);
                padding: 8px 12px;
            }
            select option:checked {
                background-color: var(--ggf-green-soft);
                color: var(--ggf-green-dark);
                font-weight: 600;
            }
            :root[data-theme="dark"] select option:checked {
                color: #6fd28a;
            }

            @supports (appearance: base-select) {
                .ggf-content select,
                body .la-filter-grid select,
                body .rn-field select,
                body .fc-field select,
                body .akt-filters select {
                    appearance: base-select;
                    -webkit-appearance: base-select;
                }
                select::picker-icon {
                    display: none;
                }
                select::picker(select) {
                    appearance: base-select;
                    box-sizing: border-box;
                    min-width: anchor-size(width);
                    margin-top: 6px;
                    padding: 0;
                    overflow-x: hidden;
                    border: var(--ios-hairline) solid var(--ggf-line);
                    border-radius: var(--ios-radius-m);
                    background: var(--glass-bg-strong);
                    -webkit-backdrop-filter: saturate(180%) blur(24px);
                    backdrop-filter: saturate(180%) blur(24px);
                    box-shadow: var(--glass-hi), var(--ios-shadow-2);
                    max-height: min(260px, 45vh);
                    overscroll-behavior: contain;
                }
                select option {
                    display: flex;
                    align-items: center;
                    gap: 8px;
                    min-height: 40px;
                    padding: 6px 14px;
                    line-height: 1.3;
                    border-radius: 0;
                    border-bottom: var(--ios-hairline) solid var(--ggf-line);
                    white-space: nowrap;
                    cursor: pointer;
                    background: transparent;
                    transition: background-color 0.18s var(--ios-ease);
                }
                select option:last-child {
                    border-bottom: 0;
                }
                select option::checkmark {
                    order: 1;
                    margin-left: auto;
                    color: var(--ggf-green);
                }
                select option:hover,
                select option:focus-visible {
                    background-color: var(--ggf-green-soft);
                    outline: none;
                }
                select option:checked {
                    background-color: var(--ggf-green-soft);
                    color: var(--ggf-green-dark);
                    font-weight: 600;
                }
                :root[data-theme="dark"] select option:checked {
                    color: #6fd28a;
                }
                @media (prefers-reduced-motion: no-preference) {
                    select::picker(select) {
                        opacity: 0;
                        transform: translateY(-6px) scale(0.98);
                        transition: opacity 0.22s var(--ios-ease), transform 0.3s var(--ios-spring),
                                    overlay 0.3s allow-discrete, display 0.3s allow-discrete;
                    }
                    select::picker(select):popover-open {
                        opacity: 1;
                        transform: translateY(0) scale(1);
                    }
                    @starting-style {
                        select::picker(select):popover-open {
                            opacity: 0;
                            transform: translateY(-6px) scale(0.98);
                        }
                    }
                }
            }

            :root[data-theme="dark"] { color-scheme: dark; }

            .ggf-theme-btn {
                width: 42px;
                height: 42px;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                padding: 0;
                background: var(--ggf-surface);
                color: var(--ggf-green-dark);
                border: var(--ios-hairline) solid var(--ggf-line);
                border-radius: 50%;
                cursor: pointer;
                transition: transform 0.25s var(--ios-spring), background-color 0.25s var(--ios-ease);
            }
            .ggf-theme-btn:hover { background: var(--ggf-green-soft); }
            .ggf-theme-btn:active { transform: scale(0.9); }
            .ggf-theme-btn svg { width: 20px; height: 20px; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
            .ggf-theme-btn .i-sun { display: none; }
            :root[data-theme="dark"] .ggf-theme-btn { color: #6fd28a; }
            :root[data-theme="dark"] .ggf-theme-btn .i-sun { display: block; }
            :root[data-theme="dark"] .ggf-theme-btn .i-moon { display: none; }

            :root[data-theme="dark"] body .ggf-clock-box,
            :root[data-theme="dark"] body .ggf-cal-box,
            :root[data-theme="dark"] body .ggf-analytics-card,
            :root[data-theme="dark"] body .dash-chart-box,
            :root[data-theme="dark"] body .la-loc-btn,
            :root[data-theme="dark"] body .la-modal,
            :root[data-theme="dark"] body .rn-modal,
            :root[data-theme="dark"] body .rn-metric,
            :root[data-theme="dark"] body .fc-metric,
            :root[data-theme="dark"] body .fc-modal-card,
            :root[data-theme="dark"] body table.akt-table td,
            :root[data-theme="dark"] body table.rn-table td,
            :root[data-theme="dark"] body table.imp-table td,
            :root[data-theme="dark"] body .fc-modal-table td {
                background: var(--ggf-surface);
                color: var(--ggf-text);
            }
            :root[data-theme="dark"] body table.akt-table tbody tr:nth-child(even) td,
            :root[data-theme="dark"] body table.rn-table tbody tr:nth-child(even) td,
            :root[data-theme="dark"] body table.imp-table tbody tr:nth-child(even) td {
                background: var(--glass-row);
            }
            :root[data-theme="dark"] body table.akt-table tbody tr:hover td,
            :root[data-theme="dark"] body table.rn-table tbody tr:hover td,
            :root[data-theme="dark"] body table.imp-table tbody tr:hover td {
                background: var(--ggf-green-soft);
            }
            :root[data-theme="dark"] body .la-loc-btn,
            :root[data-theme="dark"] body .rn-metric,
            :root[data-theme="dark"] body .fc-metric {
                color: var(--ggf-text);
            }

            :root[data-theme="dark"] body .akt-filters input,
            :root[data-theme="dark"] body .akt-filters select,
            :root[data-theme="dark"] body .la-filter-grid select,
            :root[data-theme="dark"] body .rn-field input,
            :root[data-theme="dark"] body .rn-field select,
            :root[data-theme="dark"] body .fc-field input,
            :root[data-theme="dark"] body .fc-field select,
            :root[data-theme="dark"] body .dash-filter-grid select,
            :root[data-theme="dark"] body .imp-file-input,
            :root[data-theme="dark"] body .rn-empty,
            :root[data-theme="dark"] body .la-empty-state {
                background-color: var(--glass-field);
                color: var(--ggf-text);
            }
            :root[data-theme="dark"] body .la-modal-foot,
            :root[data-theme="dark"] body .rn-modal-foot,
            :root[data-theme="dark"] body .fc-modal-foot,
            :root[data-theme="dark"] body .fc-modal-close {
                background: var(--glass-row);
                color: var(--ggf-text);
            }

            :root[data-theme="dark"] body .akt-toolbar h2,
            :root[data-theme="dark"] body .akt-kode,
            :root[data-theme="dark"] body .akt-pages a,
            :root[data-theme="dark"] body .akt-pages span,
            :root[data-theme="dark"] body .la-loc-code,
            :root[data-theme="dark"] body .rn-metric-number,
            :root[data-theme="dark"] body .rn-kode,
            :root[data-theme="dark"] body .rn-btn-detail,
            :root[data-theme="dark"] body .imp-card-title,
            :root[data-theme="dark"] body .imp-notice,
            :root[data-theme="dark"] body .imp-badge,
            :root[data-theme="dark"] body .ac-item:hover,
            :root[data-theme="dark"] body .ac-item.active,
            :root[data-theme="dark"] body .fc-metric-val,
            :root[data-theme="dark"] body .badge-waktu,
            :root[data-theme="dark"] body .fc-detail-link,
            :root[data-theme="dark"] body .fc-detail-link:hover,
            :root[data-theme="dark"] body .ggf-clock-label,
            :root[data-theme="dark"] body .ggf-clock-time,
            :root[data-theme="dark"] body .ggf-cal-header,
            :root[data-theme="dark"] body .dash-chart-box h4,
            :root[data-theme="dark"] body .dash-pill,
            :root[data-theme="dark"] body .badge-durasi,
            :root[data-theme="dark"] body .fc-note,
            :root[data-theme="dark"] body .fc-modal-banner,
            :root[data-theme="dark"] body .rn-status.normal {
                color: #6fd28a;
            }
            :root[data-theme="dark"] body .ggf-clock-date,
            :root[data-theme="dark"] body .ggf-cal-days span,
            :root[data-theme="dark"] body .ggf-cal-date,
            :root[data-theme="dark"] body .dash-filter-grid label {
                color: var(--ggf-muted);
            }
            :root[data-theme="dark"] body .ggf-cal-date { color: var(--ggf-text); }

            :root[data-theme="dark"] body .fc-note,
            :root[data-theme="dark"] body .fc-modal-banner,
            :root[data-theme="dark"] body .badge-durasi,
            :root[data-theme="dark"] body .dash-pill,
            :root[data-theme="dark"] body .imp-notice,
            :root[data-theme="dark"] body .imp-badge,
            :root[data-theme="dark"] body .rn-status.normal,
            :root[data-theme="dark"] body .badge-waktu {
                background: var(--ggf-green-soft);
                border-color: var(--ggf-line);
            }
            :root[data-theme="dark"] body .akt-count,
            :root[data-theme="dark"] body .la-loc-wil,
            :root[data-theme="dark"] body .rn-status.future,
            :root[data-theme="dark"] body .dash-pill.gold,
            :root[data-theme="dark"] body .ggf-cal-tag,
            :root[data-theme="dark"] body .badge-dekat,
            :root[data-theme="dark"] body .badge-tk,
            :root[data-theme="dark"] body .fc-metric.highlight {
                background: var(--ggf-gold-soft);
                color: #ffd966;
                border-color: #5b4a14;
            }
            :root[data-theme="dark"] body .fc-metric.highlight .fc-metric-val { color: #ffd966; }
            :root[data-theme="dark"] body .badge-telat,
            :root[data-theme="dark"] body .rn-status.due,
            :root[data-theme="dark"] body .imp-badge.is-failed,
            :root[data-theme="dark"] body .imp-btn-del,
            :root[data-theme="dark"] body .imp-notice.is-error,
            :root[data-theme="dark"] body .fc-metric.late {
                background: #3a1a18;
                color: #ffb4ad;
                border-color: #6b2f2b;
            }
            :root[data-theme="dark"] body .fc-metric.late .fc-metric-val { color: #ffb4ad; }
            :root[data-theme="dark"] body .rn-status.unknown {
                background: var(--glass-row);
                color: var(--ggf-muted);
                border-color: var(--ggf-line);
            }

            :root[data-theme="dark"] body table.akt-table td a,
            :root[data-theme="dark"] body table.rn-table td a,
            :root[data-theme="dark"] body table.imp-table td a { color: #6fd28a; }

            :root[data-theme="dark"] .ggf-content [style*="color:#145b25"] { color: #6fd28a !important; }
            :root[data-theme="dark"] .ggf-content [style*="background:#edf6ef"] { background: var(--ggf-green-soft) !important; border-color: var(--ggf-line) !important; }

            @media (prefers-reduced-motion: reduce) {
                *, *::before, *::after {
                    animation-duration: 0.01ms !important;
                    animation-delay: 0s !important;
                    transition-duration: 0.01ms !important;
                    scroll-behavior: auto !important;
                }
            }
        </style>
    </head>
    <body>
    <div class="ggf-shell">
        <aside class="ggf-sidebar" id="ggfSidebar" aria-label="Navigasi Utama" data-mobile-open="0" data-desktop-hidden="0">
            <a href="<?= htmlspecialchars($homeHref, ENT_QUOTES, 'UTF-8') ?>" class="ggf-brand" title="Kembali ke <?= htmlspecialchars($homeLabel, ENT_QUOTES, 'UTF-8') ?>">
                <div class="ggf-brand-logo">
                    <?php if ($logoSrc !== null): ?>
                        <img src="<?= htmlspecialchars($logoSrc, ENT_QUOTES, 'UTF-8') ?>" alt="Logo GGF">
                    <?php else: ?>
                        <strong style="color:#1e7e34;font-size:16px;">GGF</strong>
                    <?php endif; ?>
                </div>
                <div class="ggf-brand-text">
                    <strong>Estate Plantation Group 1</strong>
                    <span>GREAT GIANT FOODS</span>
                </div>
            </a>

            <div class="ggf-nav-label">Menu Navigasi</div>
            <nav class="ggf-nav">
                <?php foreach ($menus as $m): ?>
                    <?php $isActive = ($activeMenu === $m['key']); ?>
                    <a href="<?= htmlspecialchars($m['href'], ENT_QUOTES, 'UTF-8') ?>"
                       class="<?= $isActive ? 'is-active' : '' ?>"
                       <?= $isActive ? 'aria-current="page"' : '' ?>>
                        <svg class="ggf-nav-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="<?= htmlspecialchars($m['icon'], ENT_QUOTES, 'UTF-8') ?>"/></svg>
                        <span><?= htmlspecialchars($m['label'], ENT_QUOTES, 'UTF-8') ?></span>
                    </a>
                <?php endforeach; ?>
            </nav>

            <nav class="ggf-nav">
                <a href="logout.php">
                    <svg class="ggf-nav-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 3h7a2 2 0 0 1 2 2v3h-2V5H5v14h7v-3h2v3a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2zm11.59 5.59L20 12l-3.41 3.41L15.17 14l1-1H9v-2h7.17l-1-1 1.42-1.41z"/></svg>
                    <span>Keluar (Logout)</span>
                </a>
            </nav>
        </aside>
        <script>
        (function () {
            var sb = document.getElementById('ggfSidebar');
            if (!sb) return;
            try {
                if (window.innerWidth > 820 && sessionStorage.getItem('ggf_desktop_hidden_v1') === '1') {
                    sb.setAttribute('data-desktop-hidden', '1');
                    sb.setAttribute('data-mobile-open', '0');
                } else {
                    sb.setAttribute('data-desktop-hidden', '0');
                    sb.setAttribute('data-mobile-open', '0');
                }
            } catch (e) {}
        })();
        </script>

        <div class="ggf-main">
            <header class="ggf-topbar">
                <div class="ggf-topbar-left">
                    <button type="button"
                            class="ggf-toggle-btn"
                            id="ggfToggleBtn"
                            title="Buka/Tutup Menu"
                            aria-label="Buka atau tutup menu navigasi"
                            aria-controls="ggfSidebar"
                            aria-expanded="false">☰</button>
                    <div>
                        <h1 class="ggf-page-title"><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></h1>
                        <p class="ggf-page-sub"><?= htmlspecialchars($pageSub, ENT_QUOTES, 'UTF-8') ?></p>
                    </div>
                </div>

                <div class="ggf-topbar-right">
                    <button type="button" class="ggf-theme-btn" id="ggfThemeBtn" title="Ganti tema terang/gelap" aria-label="Ganti tema terang atau gelap">
                        <svg class="i-moon" viewBox="0 0 24 24" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>
                        <svg class="i-sun" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.41-1.41M17.66 6.34l1.41-1.41"/></svg>
                    </button>
                    <div class="ggf-profile-menu" id="ggfProfileMenu">
                        <button type="button"
                                class="ggf-profile-btn"
                                id="ggfProfileBtn"
                                aria-expanded="false"
                                aria-haspopup="true">
                            <span class="ggf-profile-name"><?= htmlspecialchars($userLabel, ENT_QUOTES, 'UTF-8') ?></span>
                            <span class="ggf-profile-avatar" aria-hidden="true">
                                <svg viewBox="0 0 24 24">
                                    <path d="M12 12a4.5 4.5 0 1 0-4.5-4.5A4.5 4.5 0 0 0 12 12zm0 2.25c-3.6 0-7.5 1.8-7.5 4.5V21h15v-2.25c0-2.7-3.9-4.5-7.5-4.5z"/>
                                </svg>
                            </span>
                            <span class="ggf-profile-caret" aria-hidden="true">▾</span>
                        </button>

                        <div class="ggf-profile-dropdown" id="ggfProfileDropdown" role="menu">
                            <div class="ggf-profile-meta">
                                <strong><?= htmlspecialchars($userLabel, ENT_QUOTES, 'UTF-8') ?></strong>
                                <span><?= htmlspecialchars($userRole, ENT_QUOTES, 'UTF-8') ?></span>
                            </div>
                            <a href="<?= htmlspecialchars($homeHref, ENT_QUOTES, 'UTF-8') ?>" role="menuitem">
                                <svg viewBox="0 0 24 24" aria-hidden="true">
                                    <path d="M12 4a9 9 0 0 0-9 9c0 2.22.81 4.25 2.15 5.82.34.4.85.62 1.38.62h10.94c.53 0 1.04-.22 1.38-.62A8.96 8.96 0 0 0 21 13a9 9 0 0 0-9-9zm0 11a1.5 1.5 0 1 1 0-3 1.5 1.5 0 0 1 0 3zm3.66-5.74-2.2 3.1a2.4 2.4 0 0 0-1.46-.36l2.44-3.44a.75.75 0 0 1 1.22.7z"/>
                                </svg>
                                <span><?= htmlspecialchars($homeLabel, ENT_QUOTES, 'UTF-8') ?></span>
                            </a>
                            <div class="ggf-profile-divider"></div>
                            <a href="logout.php" class="is-danger" role="menuitem">
                                <svg viewBox="0 0 24 24" aria-hidden="true">
                                    <path d="M5 3h7a2 2 0 0 1 2 2v3h-2V5H5v14h7v-3h2v3a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2zm11.59 5.59L20 12l-3.41 3.41L15.17 14l1-1H9v-2h7.17l-1-1 1.42-1.41z"/>
                                </svg>
                                <span>Keluar (Logout)</span>
                            </a>
                        </div>
                    </div>
                </div>
            </header>

            <main class="ggf-content" id="ggfMainContent">
    <?php
}

function renderGgfFooter(): void {
    ?>
            </main>
            <footer class="ggf-footer">
                <span>Activity Planning System · Estate Plantation Group 1</span>
                <span>Great Giant Foods</span>
            </footer>
        </div>
    </div>
    <script>
    (function () {
        const btn = document.getElementById('ggfToggleBtn');
        const sb  = document.getElementById('ggfSidebar');
        if (btn && sb) {
            const DESKTOP_KEY = 'ggf_desktop_hidden_v1';

            function applyState() {
                if (window.innerWidth > 820) {
                    let isHidden = false;
                    try {
                        isHidden = sessionStorage.getItem(DESKTOP_KEY) === '1';
                    } catch (e) {}
                    sb.setAttribute('data-desktop-hidden', isHidden ? '1' : '0');
                    sb.setAttribute('data-mobile-open', '0');
                    btn.setAttribute('aria-expanded', isHidden ? 'false' : 'true');
                } else {
                    sb.setAttribute('data-desktop-hidden', '0');
                    sb.setAttribute('data-mobile-open', '0');
                    btn.setAttribute('aria-expanded', 'false');
                }
            }

            applyState();

            btn.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();

                if (window.innerWidth > 820) {
                    const nextHidden = sb.getAttribute('data-desktop-hidden') === '1' ? '0' : '1';
                    sb.setAttribute('data-desktop-hidden', nextHidden);
                    try {
                        sessionStorage.setItem(DESKTOP_KEY, nextHidden);
                    } catch (e) {}
                    btn.setAttribute('aria-expanded', nextHidden === '1' ? 'false' : 'true');
                } else {
                    const nextOpen = sb.getAttribute('data-mobile-open') === '1' ? '0' : '1';
                    sb.setAttribute('data-mobile-open', nextOpen);
                    btn.setAttribute('aria-expanded', nextOpen === '1' ? 'true' : 'false');
                }
            });

            window.addEventListener('resize', applyState);
        }

        // Tema terang/gelap (disimpan di browser, dipakai bersama halaman login)
        function ggfApplyChartTheme() {
            if (!window.Chart || !Chart.instances) return;
            const dark = document.documentElement.getAttribute('data-theme') === 'dark';
            Chart.defaults.color = dark ? '#9db3a4' : '#666666';
            Object.values(Chart.instances).forEach(function (ch) {
                try {
                    const sc = (ch.options && ch.options.scales) || {};
                    Object.keys(sc).forEach(function (k) {
                        if (sc[k].grid && sc[k].grid.display !== false) {
                            sc[k].grid.color = dark ? 'rgba(255,255,255,0.08)' : '#eef4ef';
                        }
                        sc[k].ticks = sc[k].ticks || {};
                        sc[k].ticks.color = dark ? '#9db3a4' : '#666666';
                    });
                    const lg = ch.options && ch.options.plugins && ch.options.plugins.legend;
                    if (lg && lg.labels) lg.labels.color = dark ? '#c9d8ce' : '#666666';
                    ch.update('none');
                } catch (e) {}
            });
        }
        const themeBtn = document.getElementById('ggfThemeBtn');
        if (themeBtn) {
            themeBtn.addEventListener('click', function () {
                const root = document.documentElement;
                const next = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
                root.setAttribute('data-theme', next);
                try { localStorage.setItem('ggf_theme', next); } catch (e) {}
                ggfApplyChartTheme();
            });
        }
        window.addEventListener('load', function () { setTimeout(ggfApplyChartTheme, 400); });

        const profileBtn = document.getElementById('ggfProfileBtn');
        const profileDd  = document.getElementById('ggfProfileDropdown');
        if (profileBtn && profileDd) {
            profileBtn.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                const isOpen = profileDd.classList.toggle('is-open');
                profileBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            });

            document.addEventListener('click', function (e) {
                if (!profileDd.contains(e.target) && !profileBtn.contains(e.target)) {
                    profileDd.classList.remove('is-open');
                    profileBtn.setAttribute('aria-expanded', 'false');
                }
            });

            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape') {
                    profileDd.classList.remove('is-open');
                    profileBtn.setAttribute('aria-expanded', 'false');
                }
            });
        }

        // Pin 5 kolom pertama (No., Wilayah, Lokasi, Status Tanaman, Deskripsi Aktivitas) di tabel panjang ke samping
        function ggfPinTableColumns() {
            const PIN_COUNT = 5;
            const tables = document.querySelectorAll('.ggf-content table');
            tables.forEach(function (tbl) {
                const wrap = tbl.parentElement;
                const isWide = wrap && (tbl.scrollWidth > wrap.clientWidth + 8);
                const theadRow = tbl.querySelector('thead tr');
                const ths = theadRow ? Array.from(theadRow.children) : [];

                tbl.querySelectorAll('[data-ggf-pin]').forEach(function (el) {
                    el.removeAttribute('data-ggf-pin');
                    el.removeAttribute('data-ggf-pin-last');
                    el.style.left = '';
                });

                if (!isWide || ths.length <= PIN_COUNT) return;

                const offsets = [];
                let acc = 0;
                for (let i = 0; i < PIN_COUNT; i++) {
                    offsets.push(acc);
                    acc += Math.round(ths[i].getBoundingClientRect().width);
                }

                const rows = Array.from(tbl.querySelectorAll('tr'));
                rows.forEach(function (tr) {
                    const cells = Array.from(tr.children);
                    for (let i = 0; i < PIN_COUNT && i < cells.length; i++) {
                        const cell = cells[i];
                        cell.setAttribute('data-ggf-pin', String(i));
                        cell.style.left = offsets[i] + 'px';
                        if (i === PIN_COUNT - 1) {
                            cell.setAttribute('data-ggf-pin-last', '1');
                        }
                    }
                });
            });
        }

        window.ggfPinTableColumns = ggfPinTableColumns;

        if (typeof ResizeObserver !== 'undefined') {
            const ro = new ResizeObserver(function () {
                requestAnimationFrame(ggfPinTableColumns);
            });
            document.querySelectorAll('.ggf-content table').forEach(function (tbl) {
                if (tbl.parentElement) ro.observe(tbl.parentElement);
            });
        }

        window.addEventListener('load', function () {
            ggfPinTableColumns();
            setTimeout(ggfPinTableColumns, 250);
        });
        window.addEventListener('resize', ggfPinTableColumns);
    })();
    </script>
    </body>
    </html>
    <?php
}