<?php
// includes/scope_wilayah.php
// Helper terpusat untuk isolasi data per wilayah (PG 1: AW01 - AW07; AP1 ikut scope wilayah aktif/batch)

function ambilInfoWilayah(PDO $pdo, int $wilayahId): ?array {
    static $cache = [];
    if (isset($cache[$wilayahId])) {
        return $cache[$wilayahId];
    }
    try {
        $stmt = $pdo->prepare("SELECT id, kode, nama, status_import FROM wilayah WHERE id = ? LIMIT 1");
        $stmt->execute([$wilayahId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $cache[$wilayahId] = $row ?: null;
        return $cache[$wilayahId];
    } catch (Throwable $e) {
        return null;
    }
}

function daftarSemuaWilayah(PDO $pdo): array {
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    try {
        $cache = $pdo->query("SELECT id, kode, nama, status_import FROM wilayah ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        return $cache;
    } catch (Throwable $e) {
        return [];
    }
}

function userBisaLintasWilayah(): bool {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        @session_start();
    }
    $user = $_SESSION['user_login'] ?? [];
    $role = strtolower(trim((string) ($user['role'] ?? '')));
    return in_array($role, ['admin', 'superadmin', 'superuser', 'pg_head', 'gm', 'direksi'], true);
}

function resolveWilayahAktifId(PDO $pdo): int {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        @session_start();
    }
    $user = $_SESSION['user_login'] ?? [];
    $userWilId = (isset($user['wilayah_id']) && is_numeric($user['wilayah_id']))
        ? (int) $user['wilayah_id']
        : 0;

    if ($userWilId >= 1 && $userWilId <= 7) {
        if (userBisaLintasWilayah()) {
            $req = $_GET['wilayah_id'] ?? $_POST['wilayah_id'] ?? ($_SESSION['aktif_wilayah_id'] ?? null);
            if (is_numeric($req)) {
                $id = (int) $req;
                if ($id >= 1 && $id <= 7) {
                    $_SESSION['aktif_wilayah_id'] = $id;
                    return $id;
                }
            }
        }
        return $userWilId;
    }

    // Fallback hanya jika akun di sesi benar-benar belum punya wilayah_id valid
    return 0;
}

function normalisasiFilterWilayah(?string $wilayahInput, int $wilayahAktifId): ?int {
    $v = strtoupper(trim((string) $wilayahInput));
    if ($v === '' || $v === 'AP1' || $v === 'SEMUA WILAYAH') {
        return null;
    }
    if (preg_match('/^A?W0?([1-7])$/', $v, $m)) {
        return (int) $m[1];
    }
    return $wilayahAktifId > 0 ? $wilayahAktifId : null;
}

function roleUserAktif(): string {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        @session_start();
    }
    $user = $_SESSION['user_login'] ?? [];
    return strtolower(trim((string) ($user['role'] ?? 'kawil')));
}

function isKasbunAktif(): bool {
    return roleUserAktif() === 'kasbun';
}

function ambilLokasiKasbunAktif(PDO $pdo): array {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        @session_start();
    }
    $user = $_SESSION['user_login'] ?? [];
    $lokasi = [];

    foreach (['lokasi', 'lokasi_diizinkan'] as $key) {
        if (!empty($user[$key]) && is_array($user[$key])) {
            foreach ($user[$key] as $lk) {
                $v = strtoupper(trim((string) $lk));
                if ($v !== '') {
                    $lokasi[$v] = true;
                }
            }
        }
    }

    $kasbunId = (int) ($user['kasbun_id'] ?? 0);
    $userId   = (int) ($user['id'] ?? $user['user_id'] ?? 0);

    try {
        if ($kasbunId > 0) {
            $st = $pdo->prepare("SELECT UPPER(TRIM(lokasi)) FROM kasbun_lokasi WHERE kasbun_id = ? AND lokasi <> ''");
            $st->execute([$kasbunId]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $v) {
                $v = strtoupper(trim((string) $v));
                if ($v !== '') {
                    $lokasi[$v] = true;
                }
            }
        }
        if (empty($lokasi) && $userId > 0) {
            $st = $pdo->prepare("SELECT UPPER(TRIM(lokasi)) FROM user_lokasi WHERE user_id = ? AND lokasi <> ''");
            $st->execute([$userId]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $v) {
                $v = strtoupper(trim((string) $v));
                if ($v !== '') {
                    $lokasi[$v] = true;
                }
            }
        }
    } catch (Throwable $e) {
        // biarkan kosong jika tabel belum terisi
    }

    return array_keys($lokasi);
}

/**
 * Menghasilkan kondisi WHERE & parameter PDO untuk scope wilayah (+ lokasi jika Kasbun).
 * @return array{sql: string, params: array<string, mixed>, wilayah_id: int}
 */
function buildScopeWilayahWhere(PDO $pdo, string $aliasActivities = 'a', string $prefixParam = 'scope_w'): array {
    $wilayahId = resolveWilayahAktifId($pdo);
    if ($wilayahId < 1 || $wilayahId > 7) {
        return [
            'sql' => '1 = 0',
            'params' => [],
            'wilayah_id' => 0,
        ];
    }

    $params = [":{$prefixParam}" => $wilayahId];
    $parts = ["{$aliasActivities}.wilayah_id = :{$prefixParam}"];

    if (isKasbunAktif()) {
        $lokList = ambilLokasiKasbunAktif($pdo);
        if (empty($lokList)) {
            $parts[] = '1 = 0';
        } else {
            $ph = [];
            foreach ($lokList as $i => $lk) {
                $key = ":{$prefixParam}_lok_{$i}";
                $ph[] = $key;
                $params[$key] = $lk;
            }
            $parts[] = "UPPER(TRIM({$aliasActivities}.lokasi)) IN (" . implode(',', $ph) . ')';
        }
    }

    return [
        'sql' => implode(' AND ', $parts),
        'params' => $params,
        'wilayah_id' => $wilayahId,
    ];
}