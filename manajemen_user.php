<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/config/database.php';
if (file_exists(__DIR__ . '/includes/scope_wilayah.php')) {
    require_once __DIR__ . '/includes/scope_wilayah.php';
}

if (empty($_SESSION['csrf_mu'])) {
    $_SESSION['csrf_mu'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_mu'];

if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('isAdminRole')) {
    function isAdminRole(string $role): bool {
        return in_array(strtolower(trim($role)), ['admin', 'administrator', 'superuser', 'super_user'], true);
    }
}

if (!function_exists('isKawil')) {
    function isKawil(): bool {
        $user = $_SESSION['user_login'] ?? null;
        if (!is_array($user)) {
            return false;
        }
        $role = strtolower(trim((string) ($user['role'] ?? '')));
        if (in_array($role, ['kawil', 'admin', 'administrator', 'superuser', 'super_user'], true)) {
            return true;
        }
        $jabatan = strtolower(trim((string) ($user['jabatan'] ?? '')));
        return strpos($jabatan, 'kawil') !== false;
    }
}

if (!isKawil()) {
    header('Location: index.php');
    exit;
}

require_once __DIR__ . '/includes/layout.php';

$pesanSukses    = '';
$pesanError     = '';
$pesanInfo      = '';
$editedUserId   = 0;
$bukaFormTambah = false;

const EXCLUDED_LOKASI_PREFIXES = [
    'BLOK ', 'LB02', 'LW02', 'M01', 'M02', 'M03',
    'POL', 'PSA', 'S01', 'S02', 'S03', 'SW02',
];

function isExcludedLokasi(string $kode): bool {
    $norm = strtoupper(trim($kode));
    if ($norm === '') {
        return true;
    }
    foreach (EXCLUDED_LOKASI_PREFIXES as $prefix) {
        if (strpos($norm, $prefix) === 0) {
            return true;
        }
    }
    return false;
}

function normalizeWilayah(string $wilayah): string {
    $clean = strtoupper(trim($wilayah));
    $clean = preg_replace('/[^A-Z0-9_-]/', '', $clean) ?? '';
    return $clean !== '' ? $clean : 'AW02';
}

function tableExists(PDO $pdo, string $table): bool {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_name = ?
    ");
    $stmt->execute([$table]);
    return (int) $stmt->fetchColumn() > 0;
}

function columnExists(PDO $pdo, string $table, string $column): bool {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?
    ");
    $stmt->execute([$table, $column]);
    return (int) $stmt->fetchColumn() > 0;
}

$hasKasbunTable          = tableExists($pdo, 'kasbun');
$hasKasbunLokasiTable    = tableExists($pdo, 'kasbun_lokasi');
$hasWilayahTable         = tableExists($pdo, 'wilayah');
$hasUserLokasiWilayahCol = columnExists($pdo, 'user_lokasi', 'wilayah');

$wilayahCol = null;
if ($hasWilayahTable) {
    foreach (['kode_wilayah', 'wilayah', 'kode', 'nama_wilayah'] as $col) {
        if (columnExists($pdo, 'wilayah', $col)) {
            $wilayahCol = $col;
            break;
        }
    }
}
$hasWilayahIdCol       = $hasWilayahTable && columnExists($pdo, 'wilayah', 'id');
$hasUsersWilayahIdCol  = columnExists($pdo, 'users', 'wilayah_id');
$hasUsersWilayahCol    = columnExists($pdo, 'users', 'wilayah');
$hasActivitiesTable    = tableExists($pdo, 'activities');
$hasActivitiesWilCol   = $hasActivitiesTable && columnExists($pdo, 'activities', 'wilayah');
$hasActivitiesWilIdCol = $hasActivitiesTable && columnExists($pdo, 'activities', 'wilayah_id');

$userSession   = $_SESSION['user_login'] ?? [];
$currentRole   = strtolower(trim((string) ($userSession['role'] ?? '')));
$isSuperScope  = isAdminRole($currentRole);
$scopeWilId    = function_exists('getActiveWilayahId') ? (int) getActiveWilayahId() : (int) ($userSession['wilayah_id'] ?? 0);
$scopeWilKode  = strtoupper(trim((string) ($userSession['wilayah'] ?? $userSession['kode_wilayah'] ?? '')));
if ($scopeWilId > 0 && $scopeWilKode === '' && $hasWilayahIdCol && $wilayahCol !== null) {
    $stW = $pdo->prepare("SELECT `{$wilayahCol}` FROM wilayah WHERE id = ? LIMIT 1");
    $stW->execute([$scopeWilId]);
    $scopeWilKode = normalizeWilayah((string) $stW->fetchColumn());
}

$stmtIdx = $pdo->prepare("
    SELECT COUNT(*) FROM information_schema.statistics
    WHERE table_schema = DATABASE()
      AND table_name = 'user_lokasi'
      AND index_name = 'uq_lokasi'
");
$stmtIdx->execute();
$hasSingleLokasiUnique = (int) $stmtIdx->fetchColumn() > 0;

function resolveKasbunId(PDO $pdo, int $userId, bool $hasKasbun): int {
    if (!$hasKasbun || $userId <= 0) {
        return 0;
    }

    $stmt = $pdo->prepare("SELECT id FROM kasbun WHERE user_id = ? LIMIT 1");
    $stmt->execute([$userId]);
    $kid = (int) $stmt->fetchColumn();
    if ($kid > 0) {
        return $kid;
    }

    $uStmt = $pdo->prepare("SELECT username, nama_lengkap FROM users WHERE id = ? LIMIT 1");
    $uStmt->execute([$userId]);
    $userRow = $uStmt->fetch(PDO::FETCH_ASSOC);
    if (!$userRow) {
        return 0;
    }

    $username = strtolower(trim((string) $userRow['username']));
    if (preg_match('/^kasbun(\d+)$/', $username, $m)) {
        $kode = 'KASBUN_' . $m[1];
        $kStmt = $pdo->prepare("SELECT id FROM kasbun WHERE kode_kasbun = ? LIMIT 1");
        $kStmt->execute([$kode]);
        $kid = (int) $kStmt->fetchColumn();
    }

    if ($kid <= 0 && trim((string) $userRow['nama_lengkap']) !== '') {
        $kStmt = $pdo->prepare("SELECT id FROM kasbun WHERE nama_kasbun = ? LIMIT 1");
        $kStmt->execute([trim((string) $userRow['nama_lengkap'])]);
        $kid = (int) $kStmt->fetchColumn();
    }

    if ($kid > 0) {
        $link = $pdo->prepare("UPDATE kasbun SET user_id = ? WHERE id = ? AND (user_id IS NULL OR user_id = 0)");
        $link->execute([$userId, $kid]);
    }

    return $kid;
}

function sinkronKasbunLokasi(PDO $pdo, int $userId, array $lokasiBersih, bool $hasKasbun, bool $hasKasbunLok): void {
    if (!$hasKasbun || !$hasKasbunLok || $userId <= 0) {
        return;
    }
    $kasbunId = resolveKasbunId($pdo, $userId, $hasKasbun);
    if ($kasbunId <= 0) {
        return;
    }

    $del = $pdo->prepare("DELETE FROM kasbun_lokasi WHERE kasbun_id = ?");
    $del->execute([$kasbunId]);

    if (!empty($lokasiBersih)) {
        $ins = $pdo->prepare("INSERT IGNORE INTO kasbun_lokasi (kasbun_id, lokasi) VALUES (?, ?)");
        foreach ($lokasiBersih as $lokClean) {
            $ins->execute([$kasbunId, $lokClean]);
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $aksi = $_POST['aksi'] ?? '';
    $postedCsrf = (string) ($_POST['csrf_token'] ?? '');

    try {
        if (!hash_equals($csrfToken, $postedCsrf)) {
            throw new RuntimeException('Token keamanan tidak valid. Silakan muat ulang halaman.');
        }

        if ($aksi === 'tambah_user') {
            $bukaFormTambah = true;
            $username       = trim($_POST['username'] ?? '');
            $namaLengkap    = trim($_POST['nama_lengkap'] ?? '');
            $wilayahPilih   = normalizeWilayah((string) ($_POST['wilayah'] ?? ($scopeWilKode !== '' ? $scopeWilKode : 'AW02')));
            $wilayahBaruRaw = trim((string) ($_POST['wilayah_baru'] ?? ''));
            $wilayahFinal   = $wilayahBaruRaw !== '' ? normalizeWilayah($wilayahBaruRaw) : $wilayahPilih;

            $jabatanInput = trim($_POST['jabatan'] ?? '');
            if ($jabatanInput === '__custom__') {
                $jabatanInput = trim((string) ($_POST['jabatan_custom'] ?? ''));
            }
            $password     = (string) ($_POST['password'] ?? '');
            $roleInput    = strtolower(trim((string) ($_POST['role'] ?? 'kasbun')));

            if (!$isSuperScope && $roleInput !== 'kasbun') {
                throw new RuntimeException('Hanya Super Admin yang dapat membuat akun Kawil atau Admin.');
            }

            if ($roleInput === 'superuser' && $isSuperScope) {
                $role = 'superuser';
            } elseif ($roleInput === 'admin' && $isSuperScope) {
                $role = 'admin';
            } elseif ($roleInput === 'kawil') {
                $role = 'kawil';
            } else {
                $role = 'kasbun';
            }

            $jabatan = $jabatanInput !== ''
                ? $jabatanInput
                : (in_array($role, ['admin', 'superuser'], true) ? 'Super Admin' : ($role === 'kawil' ? "Kawil — {$wilayahFinal}" : "Kasbun — {$wilayahFinal}"));

            if ($username === '' || $namaLengkap === '' || $jabatanInput === '' || strlen($password) < 4) {
                throw new RuntimeException('Username, nama lengkap, jabatan, dan password minimal 4 karakter wajib diisi.');
            }

            $cek = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = ?");
            $cek->execute([$username]);
            if ((int) $cek->fetchColumn() > 0) {
                throw new RuntimeException("Username '{$username}' sudah digunakan.");
            }

            $pdo->beginTransaction();

            $targetWilId = $scopeWilId;
            if ($hasWilayahTable && $wilayahCol !== null) {
                $insW = $pdo->prepare("INSERT IGNORE INTO wilayah (`{$wilayahCol}`) VALUES (?)");
                $insW->execute([$wilayahFinal]);
                if ($hasWilayahIdCol) {
                    $stWid = $pdo->prepare("SELECT id FROM wilayah WHERE UPPER(TRIM(`{$wilayahCol}`)) = ? LIMIT 1");
                    $stWid->execute([$wilayahFinal]);
                    $foundWid = (int) $stWid->fetchColumn();
                    if ($foundWid > 0) {
                        $targetWilId = $foundWid;
                    }
                }
            }

            $hash = password_hash($password, PASSWORD_DEFAULT);
            if ($hasUsersWilayahIdCol && $hasUsersWilayahCol) {
                $stmt = $pdo->prepare("
                    INSERT INTO users (username, password, nama_lengkap, jabatan, role, wilayah_id, wilayah, is_active)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 1)
                ");
                $stmt->execute([$username, $hash, $namaLengkap, $jabatan, $role, $targetWilId ?: null, $wilayahFinal]);
            } elseif ($hasUsersWilayahIdCol) {
                $stmt = $pdo->prepare("
                    INSERT INTO users (username, password, nama_lengkap, jabatan, role, wilayah_id, is_active)
                    VALUES (?, ?, ?, ?, ?, ?, 1)
                ");
                $stmt->execute([$username, $hash, $namaLengkap, $jabatan, $role, $targetWilId ?: null]);
            } elseif ($hasUsersWilayahCol) {
                $stmt = $pdo->prepare("
                    INSERT INTO users (username, password, nama_lengkap, jabatan, role, wilayah, is_active)
                    VALUES (?, ?, ?, ?, ?, ?, 1)
                ");
                $stmt->execute([$username, $hash, $namaLengkap, $jabatan, $role, $wilayahFinal]);
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO users (username, password, nama_lengkap, jabatan, role, is_active)
                    VALUES (?, ?, ?, ?, ?, 1)
                ");
                $stmt->execute([$username, $hash, $namaLengkap, $jabatan, $role]);
            }
            $newUserId = (int) $pdo->lastInsertId();

            if ($hasKasbunTable && $role === 'kasbun') {
                $kodeBaru = 'USR_' . $newUserId;
                $insK = $pdo->prepare("INSERT IGNORE INTO kasbun (kode_kasbun, nama_kasbun, user_id) VALUES (?, ?, ?)");
                $insK->execute([$kodeBaru, $namaLengkap, $newUserId]);
            }

            $pdo->commit();
            $bukaFormTambah = false;
            $pesanSukses = "Akun '{$namaLengkap}' ({$username}) dengan role " . strtoupper($role) . " untuk wilayah {$wilayahFinal} berhasil dibuat.";

        } elseif ($aksi === 'edit_user') {
            $userId       = (int) ($_POST['user_id'] ?? 0);
            $usernameBaru = trim($_POST['username'] ?? '');
            $namaLengkap  = trim($_POST['nama_lengkap'] ?? '');
            $jabatan      = trim($_POST['jabatan'] ?? '');
            $passwordBaru = (string) ($_POST['password_baru'] ?? '');
            $isActive     = isset($_POST['is_active']) ? 1 : 0;
            $roleBaruRaw  = strtolower(trim((string) ($_POST['role'] ?? '')));

            if ($userId <= 0 || $usernameBaru === '' || $namaLengkap === '') {
                throw new RuntimeException('Username dan Nama Lengkap wajib diisi.');
            }

            $cekU = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = ? AND id <> ?");
            $cekU->execute([$usernameBaru, $userId]);
            if ((int) $cekU->fetchColumn() > 0) {
                throw new RuntimeException("Username '{$usernameBaru}' sudah digunakan akun lain.");
            }

            $oldStmt = $pdo->prepare("
                SELECT username, nama_lengkap, jabatan, role, is_active
                FROM users
                WHERE id = ?
                LIMIT 1
            ");
            $oldStmt->execute([$userId]);
            $oldUser = $oldStmt->fetch(PDO::FETCH_ASSOC);
            if (!$oldUser) {
                throw new RuntimeException('Akun user tidak ditemukan.');
            }

            $roleFinal = (string) ($oldUser['role'] ?? 'kasbun');
            if ($isSuperScope && in_array($roleBaruRaw, ['superuser', 'admin', 'kawil', 'kasbun'], true)) {
                $roleFinal = $roleBaruRaw;
            }

            $perubahan = [];
            if ((string) $oldUser['username'] !== $usernameBaru) {
                $perubahan[] = "username ({$oldUser['username']} → {$usernameBaru})";
            }
            if ((string) $oldUser['nama_lengkap'] !== $namaLengkap) {
                $perubahan[] = "nama ({$oldUser['nama_lengkap']} → {$namaLengkap})";
            }
            if ((string) $oldUser['jabatan'] !== $jabatan) {
                $perubahan[] = 'jabatan';
            }
            if ((string) ($oldUser['role'] ?? '') !== $roleFinal) {
                $perubahan[] = "role ({$oldUser['role']} → {$roleFinal})";
            }
            if ((int) $oldUser['is_active'] !== $isActive) {
                $perubahan[] = 'status (' . ($isActive === 1 ? 'Aktif' : 'Nonaktif') . ')';
            }
            if ($passwordBaru !== '') {
                if (strlen($passwordBaru) < 4) {
                    throw new RuntimeException('Password baru minimal 4 karakter.');
                }
                $perubahan[] = 'password baru';
            }

            $currentUserId = (int) ($_SESSION['user_login']['id'] ?? 0);
            if ($userId === $currentUserId) {
                $isActive = 1;
            }

            $pdo->beginTransaction();

            if ($passwordBaru !== '') {
                $hash = password_hash($passwordBaru, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("
                    UPDATE users
                    SET username = ?, nama_lengkap = ?, jabatan = ?, role = ?, password = ?, is_active = ?
                    WHERE id = ?
                ");
                $stmt->execute([$usernameBaru, $namaLengkap, $jabatan, $roleFinal, $hash, $isActive, $userId]);
            } else {
                $stmt = $pdo->prepare("
                    UPDATE users
                    SET username = ?, nama_lengkap = ?, jabatan = ?, role = ?, is_active = ?
                    WHERE id = ?
                ");
                $stmt->execute([$usernameBaru, $namaLengkap, $jabatan, $roleFinal, $isActive, $userId]);
            }

            if ($hasKasbunTable) {
                $kid = resolveKasbunId($pdo, $userId, true);
                if ($kid > 0) {
                    $updK = $pdo->prepare("UPDATE kasbun SET nama_kasbun = ? WHERE id = ?");
                    $updK->execute([$namaLengkap, $kid]);
                }
            }

            if ($userId === $currentUserId && isset($_SESSION['user_login'])) {
                $_SESSION['user_login']['username'] = $usernameBaru;
                $_SESSION['user_login']['nama']     = $namaLengkap;
                $_SESSION['user_login']['jabatan']  = $jabatan;
                $_SESSION['user_login']['role']     = $roleFinal;
            }

            $pdo->commit();
            $editedUserId = $userId;

            if (!empty($perubahan)) {
                $pesanSukses = "Data akun '{$namaLengkap}' (@{$usernameBaru}) berhasil diedit: " . implode(', ', $perubahan) . '.';
            } else {
                $pesanInfo = "Tidak ada perubahan pada akun '{$namaLengkap}' (@{$usernameBaru}) — data sudah sama dengan sebelumnya.";
            }

        } elseif ($aksi === 'simpan_lokasi') {
            $userId        = (int) ($_POST['user_id'] ?? 0);
            $wilayahLokasi = normalizeWilayah((string) ($_POST['wilayah_lokasi'] ?? ($scopeWilKode !== '' ? $scopeWilKode : 'AW02')));
            $lokasiDipilih = $_POST['lokasi'] ?? [];

            if ($userId <= 0) {
                throw new RuntimeException('Pilih user Kasbun terlebih dahulu.');
            }

            $pdo->beginTransaction();

            $delOld = $pdo->prepare("DELETE FROM user_lokasi WHERE user_id = ?");
            $delOld->execute([$userId]);

            $bersihList = [];
            $insertedUserLok = 0;

            if (!empty($lokasiDipilih) && is_array($lokasiDipilih)) {
                $bersihMap = [];
                foreach ($lokasiDipilih as $lok) {
                    $lokClean = strtoupper(trim((string) $lok));
                    if (!isExcludedLokasi($lokClean)) {
                        $bersihMap[$lokClean] = true;
                    }
                }
                $bersihList = array_keys($bersihMap);

                if ($hasUserLokasiWilayahCol) {
                    $insLok = $pdo->prepare("INSERT IGNORE INTO user_lokasi (user_id, wilayah, lokasi) VALUES (?, ?, ?)");
                    foreach ($bersihList as $lokClean) {
                        $insLok->execute([$userId, $wilayahLokasi, $lokClean]);
                        $insertedUserLok += $insLok->rowCount();
                    }
                } else {
                    $insLok = $pdo->prepare("INSERT IGNORE INTO user_lokasi (user_id, lokasi) VALUES (?, ?)");
                    foreach ($bersihList as $lokClean) {
                        $insLok->execute([$userId, $lokClean]);
                        $insertedUserLok += $insLok->rowCount();
                    }
                }
            }

            sinkronKasbunLokasi($pdo, $userId, $bersihList, $hasKasbunTable, $hasKasbunLokasiTable);

            $pdo->commit();
            $jumlah = count($bersihList);
            $pesanSukses = "Pembagian lokasi disimpan ({$insertedUserLok}/{$jumlah} masuk ke user_lokasi & tersinkron ke kasbun_lokasi).";

        } elseif ($aksi === 'hapus_user') {
            $userId = (int) ($_POST['user_id'] ?? 0);
            $currentUserId = (int) ($_SESSION['user_login']['id'] ?? 0);

            if ($userId <= 0 || $userId === $currentUserId) {
                throw new RuntimeException('Akun ini tidak dapat dihapus.');
            }

            $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
            $stmt->execute([$userId]);
            $pesanSukses = "Akun user berhasil dihapus.";
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $pesanError = $e->getMessage();
    }
}

$usersWhere  = [];
$usersParams = [];

if (!$isSuperScope) {
    $conds = [];
    if ($hasUsersWilayahIdCol && $scopeWilId > 0) {
        $conds[] = "u.wilayah_id = ?";
        $usersParams[] = $scopeWilId;
    }
    if ($hasUsersWilayahCol && $scopeWilKode !== '') {
        $conds[] = "UPPER(TRIM(COALESCE(u.wilayah, ''))) = ?";
        $usersParams[] = $scopeWilKode;
    }
    if ($scopeWilKode !== '') {
        $conds[] = "(
            " . ($hasUsersWilayahCol ? "(u.wilayah IS NULL OR TRIM(u.wilayah) = '')" : "1=1") . "
            AND UPPER(u.jabatan) LIKE ?
        )";
        $usersParams[] = '%' . strtoupper($scopeWilKode) . '%';
    }
    $currentUserId = (int) ($_SESSION['user_login']['id'] ?? 0);
    if (!empty($conds)) {
        $scopeSql = '(' . implode(' OR ', $conds) . ')';
        if ($currentUserId > 0) {
            $scopeSql = "({$scopeSql} OR u.id = ?)";
            $usersParams[] = $currentUserId;
        }
        $usersWhere[] = $scopeSql;
    }
}

$sqlUsers = "
    SELECT u.id, u.username, u.nama_lengkap, u.jabatan, u.role, u.is_active, u.created_at,
           COUNT(DISTINCT kl.lokasi) AS total_lokasi
    FROM users u
    LEFT JOIN kasbun k
           ON k.user_id = u.id
           OR (
               k.user_id IS NULL
               AND LOWER(u.username) COLLATE utf8mb4_unicode_ci REGEXP '^kasbun[0-9]+$'
               AND k.kode_kasbun COLLATE utf8mb4_unicode_ci
                   = CONCAT('KASBUN_', SUBSTRING(LOWER(u.username), 7)) COLLATE utf8mb4_unicode_ci
           )
    LEFT JOIN kasbun_lokasi kl ON kl.kasbun_id = k.id
";
if (!empty($usersWhere)) {
    $sqlUsers .= " WHERE " . implode(' AND ', $usersWhere);
}
$sqlUsers .= "
    GROUP BY u.id
    ORDER BY FIELD(LOWER(TRIM(u.role)), 'admin', 'administrator', 'superuser', 'kawil', 'kasbun'), u.id ASC
";

$stmtUsers = $pdo->prepare($sqlUsers);
$stmtUsers->execute($usersParams);
$users = $stmtUsers->fetchAll(PDO::FETCH_ASSOC);

$daftarWilayah = ['AW02'];
if ($hasWilayahTable && $wilayahCol !== null) {
    $sqlW = "SELECT DISTINCT `{$wilayahCol}` FROM wilayah WHERE `{$wilayahCol}` IS NOT NULL AND TRIM(`{$wilayahCol}`) <> ''";
    $paramW = [];
    if (!$isSuperScope && $scopeWilId > 0 && $hasWilayahIdCol) {
        $sqlW .= " AND id = ?";
        $paramW[] = $scopeWilId;
    }
    $sqlW .= " ORDER BY `{$wilayahCol}` ASC";
    $stW = $pdo->prepare($sqlW);
    $stW->execute($paramW);
    $rowsW = $stW->fetchAll(PDO::FETCH_COLUMN);
    if (!empty($rowsW)) {
        $daftarWilayah = array_values(array_unique(array_map('normalizeWilayah', $rowsW)));
    }
} else {
    $rowsW = [];
    if ($hasUserLokasiWilayahCol) {
        $rowsW = array_merge($rowsW, $pdo->query("SELECT DISTINCT wilayah FROM user_lokasi WHERE wilayah IS NOT NULL AND wilayah <> ''")->fetchAll(PDO::FETCH_COLUMN));
    }
    if ($hasActivitiesWilCol) {
        $rowsW = array_merge($rowsW, $pdo->query("SELECT DISTINCT wilayah FROM activities WHERE wilayah IS NOT NULL AND wilayah <> ''")->fetchAll(PDO::FETCH_COLUMN));
    }
    if (!empty($rowsW)) {
        $daftarWilayah = array_values(array_unique(array_map('normalizeWilayah', $rowsW)));
    }
}
if (!$isSuperScope && $scopeWilKode !== '' && !in_array($scopeWilKode, $daftarWilayah, true)) {
    array_unshift($daftarWilayah, $scopeWilKode);
}

$rawLokasi = [];
if ($hasActivitiesWilCol) {
    $sqlL = "SELECT DISTINCT lokasi FROM activities WHERE lokasi IS NOT NULL AND TRIM(lokasi) <> ''";
    $paramL = [];
    if (!$isSuperScope && $scopeWilId > 0 && $hasActivitiesWilIdCol) {
        $sqlL .= " AND wilayah_id = ?";
        $paramL[] = $scopeWilId;
    } elseif (!$isSuperScope && $scopeWilKode !== '') {
        $sqlL .= " AND UPPER(TRIM(wilayah)) = ?";
        $paramL[] = $scopeWilKode;
    }
    $stL = $pdo->prepare($sqlL);
    $stL->execute($paramL);
    $rawLokasi = array_merge($rawLokasi, $stL->fetchAll(PDO::FETCH_COLUMN));
}
if (empty($rawLokasi)) {
    if ($hasKasbunLokasiTable) {
        $rawLokasi = array_merge($rawLokasi, $pdo->query("SELECT DISTINCT lokasi FROM kasbun_lokasi WHERE lokasi IS NOT NULL AND lokasi <> ''")->fetchAll(PDO::FETCH_COLUMN));
    }
    $rawLokasi = array_merge($rawLokasi, $pdo->query("SELECT DISTINCT lokasi FROM user_lokasi WHERE lokasi IS NOT NULL AND lokasi <> ''")->fetchAll(PDO::FETCH_COLUMN));
}

$lokasiSet = [];
foreach ($rawLokasi as $lok) {
    $clean = strtoupper(trim((string) $lok));
    if (!isExcludedLokasi($clean)) {
        $lokasiSet[$clean] = true;
    }
}
$semuaLokasi = array_keys($lokasiSet);
sort($semuaLokasi, SORT_NATURAL);

$petaPemilik = [];
if ($hasKasbunLokasiTable && $hasKasbunTable) {
    $stmtMap = $pdo->query("
        SELECT kl.lokasi, u.id AS user_id, u.nama_lengkap, u.username
        FROM kasbun_lokasi kl
        JOIN kasbun k ON k.id = kl.kasbun_id
        JOIN users u ON u.id = k.user_id
        WHERE k.user_id IS NOT NULL
        ORDER BY u.nama_lengkap ASC
    ");
    while ($row = $stmtMap->fetch(PDO::FETCH_ASSOC)) {
        $lokClean = strtoupper(trim((string) $row['lokasi']));
        if (!isExcludedLokasi($lokClean)) {
            $petaPemilik[$lokClean][(int) $row['user_id']] = $row;
        }
    }
}
if (empty($petaPemilik)) {
    $stmtMap = $pdo->query("
        SELECT ul.lokasi, ul.user_id, u.nama_lengkap, u.username
        FROM user_lokasi ul
        JOIN users u ON u.id = ul.user_id
        ORDER BY u.nama_lengkap ASC
    ");
    while ($row = $stmtMap->fetch(PDO::FETCH_ASSOC)) {
        $lokClean = strtoupper(trim((string) $row['lokasi']));
        if (!isExcludedLokasi($lokClean)) {
            $petaPemilik[$lokClean][(int) $row['user_id']] = $row;
        }
    }
}

$aturUserId = (int) ($_GET['atur_lokasi'] ?? 0);
$userAturLokasi = null;
if ($aturUserId > 0) {
    foreach ($users as $u) {
        if ((int) $u['id'] === $aturUserId && strtolower(trim((string) $u['role'])) === 'kasbun') {
            $userAturLokasi = $u;
            break;
        }
    }
}

$lokasiPerBlok = [];
foreach ($semuaLokasi as $lok) {
    $blok = strtoupper(substr($lok, 0, 3));
    $lokasiPerBlok[$blok][] = $lok;
}

renderGgfHeader(
    'Manajemen User & Pembagian Lokasi',
    $isSuperScope
        ? 'Mode Admin — Kelola akun Admin, Kawil, Kasbun, wilayah kerja, dan hak akses lokasi'
        : 'Kelola akun Kasbun, wilayah kerja, dan hak akses lokasi secara responsif',
    'manajemen_user'
);
?>

<style>
    .mu-wrap, .mu-wrap * { box-sizing: border-box; }
    .mu-alert { padding: 12px 16px; border-radius: 16px; margin-bottom: 14px; font-size: 13px; line-height: 1.45; }
    .mu-alert-ok { background: #edf6ef; border: 1px solid #b7dfc1; color: #145b25; }
    .mu-alert-err { background: #fef3f2; border: 1px solid #fecdca; color: #b42318; }
    .mu-alert-warn { background: #fffbeb; border: 1px solid #fcd34d; color: #92400e; }
    .mu-alert-info { background: #eff6ff; border: 1px solid #bfdbfe; color: #1d4ed8; }
    .mu-row-edited td { background: #edf6ef !important; transition: background-color 1.2s ease; }

    .mu-toast {
        position: fixed; top: 18px; right: 18px; z-index: 200;
        max-width: 390px; padding: 13px 16px; border-radius: 18px;
        display: flex; align-items: flex-start; gap: 10px;
        font-size: 13px; line-height: 1.45; box-shadow: 0 16px 36px rgba(0,0,0,0.18);
    }
    .mu-toast-ok { background: #145b25; color: #ecfdf3; border: 1px solid #2f7d43; }
    .mu-toast-info { background: #1e3a8a; color: #eff6ff; border: 1px solid #3b82f6; }
    .mu-toast-err { background: #991b1b; color: #fef2f2; border: 1px solid #ef4444; }
    .mu-toast button { background: transparent; border: 0; color: inherit; cursor: pointer; font-size: 15px; line-height: 1; padding: 0 2px; margin-left: auto; }

    .mu-toolbar { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 12px; margin-bottom: 14px; }
    .mu-stats { display: flex; flex-wrap: wrap; gap: 8px; }
    .mu-pill { background: #f4f7f5; border: 1px solid var(--ggf-line); border-radius: 999px; padding: 6px 14px; font-size: 12px; color: var(--ggf-text); }

    .mu-collapse { border: 1px solid var(--ggf-line); border-radius: 20px; background: #fbfdfb; margin-bottom: 16px; overflow: hidden; }
    .mu-collapse-trigger {
        width: 100%; display: flex; justify-content: space-between; align-items: center;
        padding: 14px 18px; background: #fff; border: 0; cursor: pointer; text-align: left;
        font-size: 14.5px; font-weight: 700; color: var(--ggf-text);
    }
    .mu-collapse-trigger:hover { background: #f5f9f6; }
    .mu-collapse-body { display: none; padding: 16px 18px; border-top: 1px solid var(--ggf-line); }
    .mu-collapse.open .mu-collapse-body { display: block; }
    .mu-collapse.open .mu-chevron { transform: rotate(180deg); }
    .mu-chevron { transition: transform .2s ease; font-size: 13px; }

    .mu-form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px; }
    .mu-form-group label { display: block; font-size: 12px; font-weight: 600; color: var(--ggf-muted); margin-bottom: 5px; }
    .mu-form-group input, .mu-form-group select { width: 100%; border-radius: 999px; padding: 9px 14px; border: 1px solid var(--ggf-line); background: #fff; }

    .mu-badge { display: inline-flex; align-items: center; padding: 4px 11px; border-radius: 999px; font-size: 11.5px; font-weight: 600; white-space: nowrap; }
    .mu-badge-admin { background: #fef3c7; color: #78350f; border: 1px solid #f59e0b; }
    .mu-badge-kawil { background: var(--ggf-gold-soft); color: #5c4300; border: 1px solid #f2dc86; }
    .mu-badge-kasbun { background: var(--ggf-green-soft); color: var(--ggf-green-dark); border: 1px solid #cbe4d0; }
    .mu-badge-off { background: #f2f4f7; color: #667085; }

    .mu-actions { display: flex; gap: 6px; flex-wrap: wrap; align-items: center; }
    .mu-btn-sm { display: inline-flex; align-items: center; justify-content: center; min-height: 32px !important; padding: 5px 13px !important; font-size: 12px !important; border-radius: 999px !important; text-decoration: none; white-space: nowrap; }

    .mu-table-wrap {
        max-height: 520px;
        overflow: auto;
        border: 1px solid var(--ggf-line);
        border-radius: 20px;
        background: #fff;
        position: relative;
    }
    .mu-table { width: 100%; border-collapse: separate; border-spacing: 0; }
    .mu-table thead th {
        position: sticky;
        top: 0;
        z-index: 6;
        background: #1b6b2b;
        color: #fff;
        box-shadow: inset 0 -3px 0 #d4a017;
    }
    .mu-table th, .mu-table td { padding: 12px 10px; border-bottom: 1px solid var(--ggf-line); vertical-align: middle; text-align: left; }
    .mu-table tbody tr:last-child td { border-bottom: 0; }
    @media (max-width: 768px) {
        .mu-table-wrap { max-height: none; overflow: visible; border: 0; border-radius: 0; background: transparent; }
        .mu-table thead { display: none; }
        .mu-table tr { display: block; border: 1px solid var(--ggf-line); border-radius: 18px; padding: 12px 14px; margin-bottom: 10px; background: #fff; }
        .mu-table td { display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; border-bottom: 1px dashed #e6ece8; padding: 8px 0; }
        .mu-table td:last-child { border-bottom: 0; padding-top: 10px; }
        .mu-table td::before { content: attr(data-label); font-size: 11.5px; font-weight: 700; color: var(--ggf-muted); flex-shrink: 0; }
        .mu-actions { justify-content: flex-end; }
    }

    .mu-filter-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 14px; }
    .mu-chip { border: 1px solid var(--ggf-line); background: #fff; color: var(--ggf-text); border-radius: 999px; padding: 7px 14px; font-size: 12px; font-weight: 600; cursor: pointer; }
    .mu-chip.active { background: var(--ggf-green); color: #fff; border-color: var(--ggf-green); }

    .mu-blok-card { border: 1px solid var(--ggf-line); border-radius: 18px; padding: 12px 14px; margin-bottom: 12px; background: #fafcfb; }
    .mu-blok-head { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 8px; margin-bottom: 10px; padding-bottom: 8px; border-bottom: 1px solid var(--ggf-line); }
    .mu-lok-list { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 8px; }
    .mu-lok-item { display: flex; align-items: flex-start; gap: 8px; padding: 8px 11px; background: #fff; border: 1px solid var(--ggf-line); border-radius: 14px; cursor: pointer; font-size: 12.5px; }
    .mu-lok-item.is-mine { background: #edf6ef; border-color: #1e7e34; font-weight: 600; }
    .mu-lok-item.is-shared { background: #fffbeb; border-color: #f59e0b; }
    .mu-lok-owner { display: block; font-size: 10px; font-weight: 500; color: #92400e; margin-top: 2px; }

    .mu-sticky-bar {
        position: sticky; bottom: 12px; z-index: 20;
        display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 10px;
        background: rgba(255,255,255,0.96); backdrop-filter: blur(8px);
        padding: 12px 18px; border: 1px solid var(--ggf-line); border-radius: 24px;
        box-shadow: 0 12px 30px rgba(15,23,20,0.12);
    }
    .mu-diff { font-size: 12px; color: var(--ggf-muted); }
    .mu-diff .add { color: #145b25; font-weight: 700; }
    .mu-diff .rem { color: #b42318; font-weight: 700; }

    .mu-modal-bg { display: none; position: fixed; inset: 0; background: rgba(15,23,20,0.45); z-index: 100; align-items: center; justify-content: center; padding: 16px; }
    .mu-modal-bg.open { display: flex; }
    .mu-modal-box { background: #fff; border-radius: 24px; max-width: 440px; width: 100%; padding: 22px; box-shadow: 0 24px 60px rgba(0,0,0,0.22); }

    .mu-confirm-backdrop {
        position: fixed;
        inset: 0;
        z-index: 9999;
        display: none;
        align-items: center;
        justify-content: center;
        padding: 18px;
        background: rgba(10, 22, 15, 0.58);
        backdrop-filter: blur(4px);
    }
    .mu-confirm-backdrop.is-open { display: flex; }
    .mu-confirm-card {
        width: 100%;
        max-width: 430px;
        background: var(--ggf-surface, #ffffff);
        color: var(--ggf-text, #16261c);
        border: 1px solid var(--ggf-line, #cfd9d1);
        border-top: 4px solid #b42318;
        border-radius: 22px;
        padding: 22px;
        box-shadow: 0 24px 56px rgba(0, 0, 0, 0.32);
        animation: muPopIn .15s ease-out;
    }
    @keyframes muPopIn {
        from { opacity: 0; transform: translateY(8px) scale(0.97); }
        to   { opacity: 1; transform: translateY(0) scale(1); }
    }
    .mu-confirm-head { display: flex; align-items: center; gap: 12px; margin-bottom: 10px; }
    .mu-confirm-icon {
        width: 38px; height: 38px; border-radius: 999px; display: grid; place-items: center; flex-shrink: 0;
        background: #fbe8e5; color: #9e3025; border: 1px solid #f3c4bd; font-weight: 800; font-size: 16px;
    }
    .mu-confirm-title { margin: 0; font-size: 16px; font-weight: 700; }
    .mu-confirm-msg { margin: 0 0 18px; font-size: 13.5px; line-height: 1.55; color: var(--ggf-muted, #55665c); word-break: break-word; }
    .mu-confirm-msg strong { color: var(--ggf-text, #16261c); }
    .mu-confirm-actions { display: flex; justify-content: flex-end; gap: 10px; }
    .mu-confirm-btn {
        border-radius: 999px; padding: 8px 18px; font-size: 13px; font-weight: 600; cursor: pointer;
        border: 1px solid var(--ggf-line, #cfd9d1); background: transparent; color: var(--ggf-text, #16261c);
    }
    .mu-confirm-btn:hover { background: rgba(30, 126, 52, 0.08); }
    .mu-confirm-danger { border: 0; background: #9e3025; color: #ffffff; }
    .mu-confirm-danger:hover { background: #7f2219; }

    :root[data-theme="dark"] .mu-wrap,
    body[data-theme="dark"] .mu-wrap,
    html.dark .mu-wrap,
    body.dark .mu-wrap,
    body.dark-mode .mu-wrap {
        --mu-surface: #122117;
        --mu-surface-2: #182c1f;
        --mu-surface-3: #1f3727;
        --mu-border: #2c4b36;
        --mu-text: #e8f1eb;
        --mu-muted: #9eb3a5;
        color: var(--mu-text);
    }
    :root[data-theme="dark"] .mu-collapse,
    body[data-theme="dark"] .mu-collapse,
    html.dark .mu-collapse,
    body.dark .mu-collapse,
    body.dark-mode .mu-collapse { background: var(--mu-surface); border-color: var(--mu-border); }
    :root[data-theme="dark"] .mu-collapse-trigger,
    body[data-theme="dark"] .mu-collapse-trigger,
    html.dark .mu-collapse-trigger,
    body.dark .mu-collapse-trigger,
    body.dark-mode .mu-collapse-trigger { background: var(--mu-surface-2); color: var(--mu-text); }
    :root[data-theme="dark"] .mu-collapse-trigger:hover,
    body[data-theme="dark"] .mu-collapse-trigger:hover,
    html.dark .mu-collapse-trigger:hover,
    body.dark .mu-collapse-trigger:hover,
    body.dark-mode .mu-collapse-trigger:hover { background: var(--mu-surface-3); }
    :root[data-theme="dark"] .mu-collapse-body,
    body[data-theme="dark"] .mu-collapse-body,
    html.dark .mu-collapse-body,
    body.dark .mu-collapse-body,
    body.dark-mode .mu-collapse-body { background: var(--mu-surface); border-top-color: var(--mu-border); }
    :root[data-theme="dark"] .mu-pill,
    body[data-theme="dark"] .mu-pill,
    html.dark .mu-pill,
    body.dark .mu-pill,
    body.dark-mode .mu-pill,
    :root[data-theme="dark"] .mu-chip,
    body[data-theme="dark"] .mu-chip,
    html.dark .mu-chip,
    body.dark .mu-chip,
    body.dark-mode .mu-chip { background: var(--mu-surface-2); border-color: var(--mu-border); color: var(--mu-text); }
    :root[data-theme="dark"] .mu-chip.active,
    body[data-theme="dark"] .mu-chip.active,
    html.dark .mu-chip.active,
    body.dark .mu-chip.active,
    body.dark-mode .mu-chip.active { background: var(--ggf-green, #1f7a38); border-color: var(--ggf-green, #1f7a38); color: #ffffff; }
    :root[data-theme="dark"] .mu-form-group input,
    :root[data-theme="dark"] .mu-form-group select,
    :root[data-theme="dark"] #cariLokasiInput,
    body[data-theme="dark"] .mu-form-group input,
    body[data-theme="dark"] .mu-form-group select,
    body[data-theme="dark"] #cariLokasiInput,
    html.dark .mu-form-group input,
    html.dark .mu-form-group select,
    html.dark #cariLokasiInput,
    body.dark .mu-form-group input,
    body.dark .mu-form-group select,
    body.dark #cariLokasiInput,
    body.dark-mode .mu-form-group input,
    body.dark-mode .mu-form-group select,
    body.dark-mode #cariLokasiInput { background: #0d1811; color: var(--mu-text); border-color: var(--mu-border); }
    :root[data-theme="dark"] .mu-blok-card,
    :root[data-theme="dark"] .mu-lok-item,
    :root[data-theme="dark"] .mu-modal-box,
    :root[data-theme="dark"] .mu-table-wrap,
    :root[data-theme="dark"] .mu-confirm-card,
    body[data-theme="dark"] .mu-blok-card,
    body[data-theme="dark"] .mu-lok-item,
    body[data-theme="dark"] .mu-modal-box,
    body[data-theme="dark"] .mu-table-wrap,
    body[data-theme="dark"] .mu-confirm-card,
    html.dark .mu-blok-card,
    html.dark .mu-lok-item,
    html.dark .mu-modal-box,
    html.dark .mu-table-wrap,
    html.dark .mu-confirm-card,
    body.dark .mu-blok-card,
    body.dark .mu-lok-item,
    body.dark .mu-modal-box,
    body.dark .mu-table-wrap,
    body.dark .mu-confirm-card,
    body.dark-mode .mu-blok-card,
    body.dark-mode .mu-lok-item,
    body.dark-mode .mu-modal-box,
    body.dark-mode .mu-table-wrap,
    body.dark-mode .mu-confirm-card { background: var(--mu-surface-2); border-color: var(--mu-border); color: var(--mu-text); }
    :root[data-theme="dark"] .mu-confirm-msg,
    body[data-theme="dark"] .mu-confirm-msg,
    html.dark .mu-confirm-msg,
    body.dark .mu-confirm-msg,
    body.dark-mode .mu-confirm-msg { color: var(--mu-muted); }
    :root[data-theme="dark"] .mu-confirm-msg strong,
    body[data-theme="dark"] .mu-confirm-msg strong,
    html.dark .mu-confirm-msg strong,
    body.dark .mu-confirm-msg strong,
    body.dark-mode .mu-confirm-msg strong,
    :root[data-theme="dark"] .mu-confirm-btn,
    body[data-theme="dark"] .mu-confirm-btn,
    html.dark .mu-confirm-btn,
    body.dark .mu-confirm-btn,
    body.dark-mode .mu-confirm-btn { color: var(--mu-text); border-color: var(--mu-border); }
    :root[data-theme="dark"] .mu-confirm-icon,
    body[data-theme="dark"] .mu-confirm-icon,
    html.dark .mu-confirm-icon,
    body.dark .mu-confirm-icon,
    body.dark-mode .mu-confirm-icon { background: rgba(158, 48, 37, 0.25); border-color: rgba(243, 196, 189, 0.3); color: #fca5a5; }
    :root[data-theme="dark"] .mu-sticky-bar,
    body[data-theme="dark"] .mu-sticky-bar,
    html.dark .mu-sticky-bar,
    body.dark .mu-sticky-bar,
    body.dark-mode .mu-sticky-bar { background: rgba(18, 33, 23, 0.96); border-color: var(--mu-border); color: var(--mu-text); }
    :root[data-theme="dark"] .mu-table th,
    :root[data-theme="dark"] .mu-table td,
    body[data-theme="dark"] .mu-table th,
    body[data-theme="dark"] .mu-table td,
    html.dark .mu-table th,
    html.dark .mu-table td,
    body.dark .mu-table th,
    body.dark .mu-table td,
    body.dark-mode .mu-table th,
    body.dark-mode .mu-table td { border-bottom-color: var(--mu-border); }
    :root[data-theme="dark"] .mu-badge-admin,
    body[data-theme="dark"] .mu-badge-admin,
    html.dark .mu-badge-admin,
    body.dark .mu-badge-admin,
    body.dark-mode .mu-badge-admin { background: rgba(245, 158, 11, 0.2); color: #fcd34d; border-color: rgba(245, 158, 11, 0.45); }
    :root[data-theme="dark"] .mu-badge-kawil,
    body[data-theme="dark"] .mu-badge-kawil,
    html.dark .mu-badge-kawil,
    body.dark .mu-badge-kawil,
    body.dark-mode .mu-badge-kawil { background: rgba(212, 160, 23, 0.18); color: #f7d560; border-color: rgba(212, 160, 23, 0.45); }
    :root[data-theme="dark"] .mu-badge-kasbun,
    body[data-theme="dark"] .mu-badge-kasbun,
    html.dark .mu-badge-kasbun,
    body.dark .mu-badge-kasbun,
    body.dark-mode .mu-badge-kasbun { background: rgba(46, 160, 67, 0.2); color: #8ee09c; border-color: rgba(46, 160, 67, 0.45); }
    :root[data-theme="dark"] .mu-badge-off,
    body[data-theme="dark"] .mu-badge-off,
    html.dark .mu-badge-off,
    body.dark .mu-badge-off,
    body.dark-mode .mu-badge-off { background: rgba(148, 163, 184, 0.16); color: #cbd5e1; }
    :root[data-theme="dark"] .mu-alert-ok,
    body[data-theme="dark"] .mu-alert-ok,
    html.dark .mu-alert-ok,
    body.dark .mu-alert-ok,
    body.dark-mode .mu-alert-ok { background: rgba(20, 91, 37, 0.35); border-color: #2f7d43; color: #a7f3b8; }
    :root[data-theme="dark"] .mu-alert-err,
    body[data-theme="dark"] .mu-alert-err,
    html.dark .mu-alert-err,
    body.dark .mu-alert-err,
    body.dark-mode .mu-alert-err { background: rgba(127, 29, 29, 0.35); border-color: #b91c1c; color: #fecaca; }
    :root[data-theme="dark"] .mu-alert-warn,
    body[data-theme="dark"] .mu-alert-warn,
    html.dark .mu-alert-warn,
    body.dark .mu-alert-warn,
    body.dark-mode .mu-alert-warn { background: rgba(120, 53, 15, 0.35); border-color: #b45309; color: #fde68a; }
    :root[data-theme="dark"] .mu-alert-info,
    body[data-theme="dark"] .mu-alert-info,
    html.dark .mu-alert-info,
    body.dark .mu-alert-info,
    body.dark-mode .mu-alert-info { background: rgba(30, 58, 138, 0.35); border-color: #3b82f6; color: #bfdbfe; }
    :root[data-theme="dark"] .mu-row-edited td,
    body[data-theme="dark"] .mu-row-edited td,
    html.dark .mu-row-edited td,
    body.dark .mu-row-edited td,
    body.dark-mode .mu-row-edited td { background: rgba(46, 160, 67, 0.22) !important; }
    @media (max-width: 768px) {
        :root[data-theme="dark"] .mu-table tr,
        body[data-theme="dark"] .mu-table tr,
        html.dark .mu-table tr,
        body.dark .mu-table tr,
        body.dark-mode .mu-table tr { background: var(--mu-surface-2); border-color: var(--mu-border); }
    }
</style>

<div class="mu-wrap">
    <?php if ($hasSingleLokasiUnique): ?>
        <div class="mu-alert mu-alert-warn">
            <strong>Catatan Skema:</strong> Jika ingin 1 lokasi bisa dipegang lebih dari 1 user di <code>user_lokasi</code>, jalankan <code>ALTER TABLE user_lokasi DROP INDEX uq_lokasi, ADD UNIQUE KEY uq_user_lokasi (user_id, lokasi);</code>.
        </div>
    <?php endif; ?>
    <?php if ($pesanSukses !== ''): ?>
        <div class="mu-alert mu-alert-ok"><?= h($pesanSukses) ?></div>
    <?php endif; ?>
    <?php if ($pesanError !== ''): ?>
        <div class="mu-alert mu-alert-err"><?= h($pesanError) ?></div>
    <?php endif; ?>
    <?php if ($pesanInfo !== ''): ?>
        <div class="mu-alert mu-alert-info"><?= h($pesanInfo) ?></div>
    <?php endif; ?>

    <div class="mu-collapse <?= $bukaFormTambah ? 'open' : '' ?>" id="boxTambahAkun">
        <button type="button" class="mu-collapse-trigger" onclick="toggleTambahAkun()">
            <span>+ Tambah Akun Baru</span>
            <span class="mu-chevron">▾</span>
        </button>
        <div class="mu-collapse-body">
            <p style="margin:0 0 12px;font-size:12.5px;color:var(--ggf-muted);">
                <?php if ($isSuperScope): ?>Buat akun Super Admin, Admin, Kawil, atau Kasbun dan tentukan wilayahnya.<?php else: ?>Buat akun Kasbun untuk wilayah Anda. Hanya Super Admin yang dapat membuat akun Kawil.<?php endif; ?>
            </p>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                <input type="hidden" name="aksi" value="tambah_user">
                <div class="mu-form-grid">
                    <div class="mu-form-group">
                        <label>Username Login</label>
                        <input type="text" name="username" placeholder="mis. kawil1@gg-foods.com" autocomplete="off" required>
                    </div>
                    <div class="mu-form-group">
                        <label>Nama Lengkap</label>
                        <input type="text" name="nama_lengkap" placeholder="nama lengkap" required>
                    </div>
                    <div class="mu-form-group">
                        <label>Wilayah Kerja</label>
                        <select name="wilayah">
                            <?php foreach ($daftarWilayah as $w): ?>
                                <option value="<?= h($w) ?>"><?= h($w) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mu-form-group">
                        <label>Tambah Wilayah Baru (Opsional)</label>
                        <input type="text" name="wilayah_baru" placeholder="mis. AW01">
                    </div>
                    <div class="mu-form-group">
                        <label>Jabatan / Keterangan</label>
                        <select name="jabatan" id="jabatanBaru" required></select>
                        <input type="text" name="jabatan_custom" id="jabatanCustom" placeholder="Tulis jabatan atau keterangan" style="display:none;margin-top:8px;">
                    </div>
                    <div class="mu-form-group">
                        <label>Role Akses</label>
                        <select name="role">
                            <option value="kasbun" selected>Kasbun (Akses Terbatas Sesuai Lokasi)</option>
                            <?php if ($isSuperScope): ?>
                                <option value="kawil">Kawil (Akses Wilayah yang Dipilih)</option>
                                <option value="admin">Admin (Kelola User &amp; Akses Sistem)</option>
                                <option value="superuser">Super Admin (Kelola Semua Wilayah &amp; Akun)</option>
                            <?php endif; ?>
                        </select>
                    </div>
                    <div class="mu-form-group">
                        <label>Password Awal</label>
                        <input type="password" name="password" placeholder="Minimal 4 karakter" required>
                    </div>
                </div>
                <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px;">
                    <button type="button" class="ggf-btn ggf-btn-outline mu-btn-sm" onclick="toggleTambahAkun(false)">Batal</button>
                    <button type="submit" class="ggf-btn ggf-btn-primary mu-btn-sm">+ Simpan Akun Baru</button>
                </div>
            </form>
        </div>
    </div>

    <div class="ggf-card">
        <div class="mu-toolbar">
            <div>
                <h3 style="margin:0 0 3px;font-size:17px;">Daftar Pengguna &amp; Hak Akses Lokasi</h3>
                <p style="margin:0;font-size:12.5px;color:var(--ggf-muted);">Klik <strong>Atur Lokasi</strong> pada baris Kasbun untuk mengubah pembagian wilayah kerja.</p>
            </div>
            <div class="mu-stats">
                <span class="mu-pill">Master Lokasi: <strong><?= count($semuaLokasi) ?></strong></span>
                <span class="mu-pill">Terpetakan: <strong><?= count($petaPemilik) ?></strong></span>
            </div>
        </div>

        <div class="mu-table-wrap">
            <table class="mu-table">
                <thead>
                    <tr>
                        <th>Nama &amp; Username</th>
                        <th>Role</th>
                        <th>Jumlah Lokasi</th>
                        <th>Status</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $u):
                        $roleRow = strtolower(trim((string) ($u['role'] ?? 'kasbun')));
                        $isRowAdmin = isAdminRole($roleRow);
                        $isRowKawil = ($roleRow === 'kawil');
                    ?>
                        <tr class="<?= ((int) $u['id'] === $editedUserId) ? 'mu-row-edited' : '' ?>">
                            <td data-label="Pengguna">
                                <div>
                                    <strong><?= h($u['nama_lengkap']) ?></strong><br>
                                    <span style="font-size:12px;color:var(--ggf-muted);">@<?= h($u['username']) ?> · <?= h($u['jabatan']) ?></span>
                                </div>
                            </td>
                            <td data-label="Role">
                                <?php if ($isRowAdmin): ?>
                                    <span class="mu-badge mu-badge-admin">ADMIN</span>
                                <?php elseif ($isRowKawil): ?>
                                    <span class="mu-badge mu-badge-kawil">KAWIL (Semua)</span>
                                <?php else: ?>
                                    <span class="mu-badge mu-badge-kasbun">KASBUN</span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Lokasi">
                                <?php if ($isRowAdmin): ?>
                                    <span style="color:var(--ggf-muted);font-size:12.5px;">Manajemen Sistem</span>
                                <?php elseif ($isRowKawil): ?>
                                    <span style="color:var(--ggf-muted);font-size:12.5px;">Semua (<?= count($semuaLokasi) ?>)</span>
                                <?php else: ?>
                                    <strong><?= (int) $u['total_lokasi'] ?></strong> lokasi
                                <?php endif; ?>
                            </td>
                            <td data-label="Status">
                                <?php if ((int) $u['is_active'] === 1): ?>
                                    <span class="mu-badge mu-badge-kasbun">Aktif</span>
                                <?php else: ?>
                                    <span class="mu-badge mu-badge-off">Nonaktif</span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Aksi">
                                <div class="mu-actions">
                                    <?php if ($roleRow === 'kasbun'): ?>
                                        <a href="?atur_lokasi=<?= (int) $u['id'] ?>#panel-lokasi" class="ggf-btn ggf-btn-primary mu-btn-sm">
                                            Atur Lokasi
                                        </a>
                                    <?php endif; ?>

                                    <button type="button" class="ggf-btn ggf-btn-outline mu-btn-sm"
                                            onclick='bukaModalEdit(<?= json_encode([
                                                "id" => (int) $u["id"],
                                                "username" => $u["username"],
                                                "nama_lengkap" => $u["nama_lengkap"],
                                                "jabatan" => $u["jabatan"],
                                                "role" => $roleRow,
                                                "is_active" => (int) $u["is_active"],
                                            ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                                        Edit
                                    </button>

                                    <?php if ((int) $u['id'] !== (int) ($_SESSION['user_login']['id'] ?? 0)): ?>
                                        <form method="post" style="display:inline;" class="form-hapus-user" data-nama="<?= h($u['nama_lengkap']) ?>">
                                            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                            <input type="hidden" name="aksi" value="hapus_user">
                                            <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
                                            <button type="submit" class="ggf-btn ggf-btn-outline mu-btn-sm" style="color:#b42318 !important;">
                                                Hapus
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php if ($userAturLokasi !== null): ?>
    <div class="ggf-card" id="panel-lokasi" style="margin-top:16px;">
        <div class="mu-toolbar">
            <div>
                <h3 style="margin:0 0 3px;font-size:17px;">
                    Atur Lokasi: <span style="color:var(--ggf-green);"><?= h($userAturLokasi['nama_lengkap']) ?></span> (@<?= h($userAturLokasi['username']) ?>)
                </h3>
                <p style="margin:0;font-size:12.5px;color:var(--ggf-muted);">
                    Hijau = milik user ini · Kuning = juga dipakai Kasbun lain · Abu = kosong.
                </p>
            </div>
            <a href="manajemen_user.php" class="ggf-btn ggf-btn-outline mu-btn-sm">Tutup Panel</a>
        </div>

        <form method="post" id="formLokasi">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
            <input type="hidden" name="aksi" value="simpan_lokasi">
            <input type="hidden" name="user_id" value="<?= (int) $userAturLokasi['id'] ?>">

            <div class="mu-filter-bar">
                <input type="search" id="cariLokasiInput" placeholder="Cari kode (017, 024)..." style="width:200px;border-radius:999px;padding:8px 14px;border:1px solid var(--ggf-line);">
                <button type="button" class="mu-chip active" data-filter="all" onclick="setFilterLokasi('all', this)">Semua</button>
                <button type="button" class="mu-chip" data-filter="mine" onclick="setFilterLokasi('mine', this)">Milik User Ini</button>
                <button type="button" class="mu-chip" data-filter="unassigned" onclick="setFilterLokasi('unassigned', this)">Belum Terpetakan</button>
                <button type="button" class="mu-chip" data-filter="shared" onclick="setFilterLokasi('shared', this)">Shared / Bentrok</button>

                <select name="wilayah_lokasi" style="border-radius:999px;padding:8px 14px;border:1px solid var(--ggf-line);margin-left:auto;">
                    <?php foreach ($daftarWilayah as $w): ?>
                        <option value="<?= h($w) ?>"><?= h($w) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <?php foreach ($lokasiPerBlok as $blok => $daftarLok): ?>
                <div class="mu-blok-card" data-blok="<?= h($blok) ?>">
                    <div class="mu-blok-head">
                        <strong>Blok <?= h($blok) ?> <span style="font-weight:400;color:var(--ggf-muted);">(<?= count($daftarLok) ?> lokasi)</span></strong>
                        <div style="display:flex;gap:6px;">
                            <button type="button" class="ggf-btn ggf-btn-outline mu-btn-sm" onclick="setBlokChecked(this, true)">Pilih Semua</button>
                            <button type="button" class="ggf-btn ggf-btn-outline mu-btn-sm" onclick="setBlokChecked(this, false)">Kosongkan</button>
                        </div>
                    </div>
                    <div class="mu-lok-list">
                        <?php foreach ($daftarLok as $lok):
                            $pemilikMap = $petaPemilik[$lok] ?? [];
                            $targetId   = (int) $userAturLokasi['id'];
                            $isMine     = isset($pemilikMap[$targetId]);
                            $lainNama   = [];
                            foreach ($pemilikMap as $uid => $info) {
                                if ($uid !== $targetId) {
                                    $lainNama[] = $info['nama_lengkap'];
                                }
                            }
                            $hasOther = !empty($lainNama);
                            $state = $isMine ? 'mine' : ($hasOther ? 'shared' : 'unassigned');
                            $cls   = $isMine ? 'is-mine' : ($hasOther ? 'is-shared' : '');
                        ?>
                            <label class="mu-lok-item <?= $cls ?>"
                                   data-kode="<?= h(strtolower($lok)) ?>"
                                   data-state="<?= $state ?>"
                                   data-shared="<?= $hasOther ? '1' : '0' ?>">
                                <input type="checkbox"
                                       name="lokasi[]"
                                       value="<?= h($lok) ?>"
                                       data-initial="<?= $isMine ? '1' : '0' ?>"
                                       <?= $isMine ? 'checked' : '' ?>>
                                <span>
                                    <?= h($lok) ?>
                                    <?php if ($hasOther): ?>
                                        <span class="mu-lok-owner">Juga di: <?= h(implode(', ', $lainNama)) ?></span>
                                    <?php endif; ?>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>

            <div class="mu-sticky-bar">
                <div>
                    <span style="font-size:13.5px;">Terpilih: <strong id="hitungTerpilih">0</strong> lokasi</span>
                    <span class="mu-diff" id="ringkasanDiff"> · Tidak ada perubahan</span>
                </div>
                <button type="submit" class="ggf-btn ggf-btn-primary" style="border-radius:999px;">Simpan Pembagian Lokasi</button>
            </div>
        </form>
    </div>
    <?php endif; ?>
</div>

<div class="mu-modal-bg" id="modalEditUser">
    <div class="mu-modal-box">
        <h3 style="margin:0 0 14px;font-size:17px;">Edit Username, Nama &amp; Password</h3>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
            <input type="hidden" name="aksi" value="edit_user">
            <input type="hidden" name="user_id" id="edit_user_id">

            <div class="mu-form-group">
                <label>Username Login</label>
                <input type="text" name="username" id="edit_username" required>
            </div>
            <div class="mu-form-group">
                <label>Nama Lengkap</label>
                <input type="text" name="nama_lengkap" id="edit_nama_lengkap" required>
            </div>
            <div class="mu-form-group">
                <label>Jabatan / Keterangan</label>
                <input type="text" name="jabatan" id="edit_jabatan" required>
            </div>
            <?php if ($isSuperScope): ?>
            <div class="mu-form-group">
                <label>Role Akses</label>
                <select name="role" id="edit_role">
                    <option value="kasbun">Kasbun</option>
                    <option value="kawil">Kawil</option>
                    <option value="admin">Admin</option>
                </select>
            </div>
            <?php endif; ?>
            <div class="mu-form-group">
                <label>Password Baru (Kosongkan jika tidak diganti)</label>
                <input type="password" name="password_baru" placeholder="Isi password baru...">
            </div>
            <div class="mu-form-group">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;color:var(--ggf-text);">
                    <input type="checkbox" name="is_active" id="edit_is_active" value="1" style="width:auto;min-height:auto;">
                    <span>Akun Aktif (Bisa Login)</span>
                </label>
            </div>

            <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:16px;">
                <button type="button" class="ggf-btn ggf-btn-outline" style="border-radius:999px;" onclick="tutupModalEdit()">Batal</button>
                <button type="submit" class="ggf-btn ggf-btn-primary" style="border-radius:999px;">Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>

<div id="muConfirmModal" class="mu-confirm-backdrop" role="dialog" aria-modal="true" aria-labelledby="muConfirmTitle">
    <div class="mu-confirm-card">
        <div class="mu-confirm-head">
            <div class="mu-confirm-icon">!</div>
            <h4 id="muConfirmTitle" class="mu-confirm-title">Konfirmasi Hapus Akun</h4>
        </div>
        <p id="muConfirmMsg" class="mu-confirm-msg"></p>
        <div class="mu-confirm-actions">
            <button type="button" id="muConfirmBatal" class="mu-confirm-btn">Batal</button>
            <button type="button" id="muConfirmYa" class="mu-confirm-btn mu-confirm-danger">Ya, Hapus</button>
        </div>
    </div>
</div>

<?php
$toastMsg  = $pesanError !== '' ? $pesanError : ($pesanSukses !== '' ? $pesanSukses : $pesanInfo);
$toastType = $pesanError !== '' ? 'err' : ($pesanSukses !== '' ? 'ok' : ($pesanInfo !== '' ? 'info' : ''));
?>
<?php if ($toastMsg !== ''): ?>
    <div class="mu-toast mu-toast-<?= h($toastType) ?>" id="muToast" role="status">
        <span><?= h($toastMsg) ?></span>
        <button type="button" aria-label="Tutup" onclick="this.parentElement.remove()">×</button>
    </div>
    <script>
        setTimeout(function () {
            var t = document.getElementById('muToast');
            if (t) t.remove();
        }, 4500);
    </script>
<?php endif; ?>

<script>
let activeFilter = 'all';

function toggleTambahAkun(forceState) {
    const box = document.getElementById('boxTambahAkun');
    if (!box) return;
    if (typeof forceState === 'boolean') {
        box.classList.toggle('open', forceState);
    } else {
        box.classList.toggle('open');
    }
}
function initJabatanBaru() {
    const roleSelect = document.querySelector('#boxTambahAkun select[name="role"]');
    const wilayahSelect = document.querySelector('#boxTambahAkun select[name="wilayah"]');
    const jabatanSelect = document.getElementById('jabatanBaru');
    const customInput = document.getElementById('jabatanCustom');
    if (!roleSelect || !wilayahSelect || !jabatanSelect || !customInput) return;

    function refresh() {
        const role = roleSelect.value;
        const wilayah = wilayahSelect.value || 'AW02';
        let labels;
        if (role === 'superuser') {
            labels = ['Super Admin'];
        } else if (role === 'admin') {
            labels = ['Administrator Sistem'];
        } else if (role === 'kawil') {
            labels = [`Kawil — ${wilayah}`, `Kepala Wilayah — ${wilayah}`];
        } else {
            labels = [`Kasbun Area — ${wilayah}`, `Mandor Lapangan — ${wilayah}`, `Asisten Lapangan — ${wilayah}`, `Staf Estate — ${wilayah}`];
        }
        jabatanSelect.replaceChildren(...labels.map(label => new Option(label, label)));
        jabatanSelect.add(new Option('Jabatan / keterangan lainnya…', '__custom__'));
        syncCustomInput();
    }

    function syncCustomInput() {
        const customSelected = jabatanSelect.value === '__custom__';
        customInput.style.display = customSelected ? '' : 'none';
        customInput.required = customSelected;
        if (!customSelected) customInput.value = '';
    }

    roleSelect.addEventListener('change', refresh);
    wilayahSelect.addEventListener('change', refresh);
    jabatanSelect.addEventListener('change', syncCustomInput);
    refresh();
}
initJabatanBaru();
function bukaModalEdit(data) {
    document.getElementById('edit_user_id').value = data.id;
    document.getElementById('edit_username').value = data.username || '';
    document.getElementById('edit_nama_lengkap').value = data.nama_lengkap || '';
    document.getElementById('edit_jabatan').value = data.jabatan || '';
    const roleEl = document.getElementById('edit_role');
    if (roleEl) {
        const r = (data.role || 'kasbun').toLowerCase();
        roleEl.value = ['superuser', 'admin', 'kawil', 'kasbun'].includes(r) ? r : 'kasbun';
    }
    document.getElementById('edit_is_active').checked = (data.is_active === 1);
    document.getElementById('modalEditUser').classList.add('open');
}
function tutupModalEdit() {
    document.getElementById('modalEditUser').classList.remove('open');
}
function updateRingkasan() {
    const boxes = Array.from(document.querySelectorAll('#panel-lokasi input[type="checkbox"][name="lokasi[]"]'));
    if (!boxes.length) return;
    let terpilih = 0, tambah = 0, lepas = 0;
    boxes.forEach(cb => {
        const init = cb.getAttribute('data-initial') === '1';
        if (cb.checked) terpilih++;
        if (cb.checked && !init) tambah++;
        if (!cb.checked && init) lepas++;
    });
    const elTotal = document.getElementById('hitungTerpilih');
    const elDiff  = document.getElementById('ringkasanDiff');
    if (elTotal) elTotal.textContent = terpilih;
    if (elDiff) {
        if (tambah === 0 && lepas === 0) {
            elDiff.innerHTML = ' · Tidak ada perubahan';
        } else {
            elDiff.innerHTML = ` · <span class="add">+${tambah} tambah</span> / <span class="rem">-${lepas} lepas</span>`;
        }
    }
}
function setBlokChecked(btn, checked) {
    const card = btn.closest('.mu-blok-card');
    card.querySelectorAll('.mu-lok-item').forEach(item => {
        if (item.style.display === 'none') return;
        const cb = item.querySelector('input[type="checkbox"]');
        if (cb) cb.checked = checked;
    });
    updateRingkasan();
}
function applyLokasiFilter() {
    const q = (document.getElementById('cariLokasiInput')?.value || '').trim().toLowerCase();
    document.querySelectorAll('.mu-blok-card').forEach(card => {
        let ada = false;
        card.querySelectorAll('.mu-lok-item').forEach(item => {
            const kode = item.getAttribute('data-kode') || '';
            const state = item.getAttribute('data-state') || '';
            const isShared = item.getAttribute('data-shared') === '1';
            let matchFilter = true;
            if (activeFilter === 'mine') matchFilter = (state === 'mine');
            else if (activeFilter === 'unassigned') matchFilter = (state === 'unassigned');
            else if (activeFilter === 'shared') matchFilter = isShared;

            const matchSearch = (q === '' || kode.includes(q));
            const show = matchFilter && matchSearch;
            item.style.display = show ? 'flex' : 'none';
            if (show) ada = true;
        });
        card.style.display = ada ? 'block' : 'none';
    });
}
function setFilterLokasi(filter, btn) {
    activeFilter = filter;
    document.querySelectorAll('.mu-chip').forEach(c => c.classList.remove('active'));
    if (btn) btn.classList.add('active');
    applyLokasiFilter();
}
document.getElementById('cariLokasiInput')?.addEventListener('input', applyLokasiFilter);
document.addEventListener('change', function (e) {
    if (e.target.matches('#panel-lokasi input[type="checkbox"][name="lokasi[]"]')) {
        updateRingkasan();
    }
});
updateRingkasan();

(function () {
    const modal = document.getElementById('muConfirmModal');
    const msgEl = document.getElementById('muConfirmMsg');
    const btnBatal = document.getElementById('muConfirmBatal');
    const btnYa = document.getElementById('muConfirmYa');
    if (!modal || !msgEl || !btnBatal || !btnYa) return;

    let targetForm = null;
    let lastFocus = null;

    function tutupModal() {
        modal.classList.remove('is-open');
        targetForm = null;
        if (lastFocus && typeof lastFocus.focus === 'function') {
            lastFocus.focus();
        }
        lastFocus = null;
    }

    document.querySelectorAll('.form-hapus-user').forEach(function (form) {
        form.addEventListener('submit', function (e) {
            if (form.dataset.confirmed === '1') {
                form.dataset.confirmed = '';
                return;
            }
            e.preventDefault();
            targetForm = form;
            lastFocus = document.activeElement;

            const namaUser = form.getAttribute('data-nama') || 'ini';
            msgEl.textContent = '';
            msgEl.append('Hapus akun ');
            const strong = document.createElement('strong');
            strong.textContent = namaUser;
            msgEl.append(strong);
            msgEl.append(' beserta aksesnya?');

            modal.classList.add('is-open');
            btnBatal.focus();
        });
    });

    btnBatal.addEventListener('click', tutupModal);

    btnYa.addEventListener('click', function () {
        if (!targetForm) return;
        const form = targetForm;
        form.dataset.confirmed = '1';
        tutupModal();
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit();
        } else {
            form.submit();
        }
    });

    modal.addEventListener('click', function (e) {
        if (e.target === modal) tutupModal();
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && modal.classList.contains('is-open')) {
            tutupModal();
        }
    });
})();
</script>

<?php renderGgfFooter(); ?>
