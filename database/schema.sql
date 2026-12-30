
CREATE DATABASE IF NOT EXISTS aktivitas_wilayah2
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE aktivitas_wilayah2;

-- 0. Master wilayah. ID 1-7 sengaja mengikuti kode AW01-AW07.
CREATE TABLE wilayah (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    kode VARCHAR(100) NOT NULL UNIQUE,
    nama VARCHAR(100) NOT NULL,
    status_import VARCHAR(20) NOT NULL DEFAULT 'kosong',
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO wilayah (id, kode, nama, status_import) VALUES
    (1, 'AW01', 'Wilayah 1', 'kosong'),
    (2, 'AW02', 'Wilayah 2', 'aktif'),
    (3, 'AW03', 'Wilayah 3', 'kosong'),
    (4, 'AW04', 'Wilayah 4', 'kosong'),
    (5, 'AW05', 'Wilayah 5', 'kosong'),
    (6, 'AW06', 'Wilayah 6', 'kosong'),
    (7, 'AW07', 'Wilayah 7', 'kosong');

-- 0a. Akun pengguna
CREATE TABLE users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    nama_lengkap VARCHAR(100) NOT NULL,
    jabatan VARCHAR(100) NULL DEFAULT 'Staff Estate PG 1',
    role VARCHAR(50) NULL DEFAULT '',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    wilayah_id TINYINT UNSIGNED NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_users_wilayah FOREIGN KEY (wilayah_id)
        REFERENCES wilayah(id) ON DELETE SET NULL,
    INDEX idx_users_wilayah (wilayah_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 1. Riwayat proses impor Excel SAP
CREATE TABLE import_batches (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    wilayah_id TINYINT UNSIGNED NULL,
    nama_file VARCHAR(255) NOT NULL,
    file_hash CHAR(64) NULL,
    tanggal_impor TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    tanggal_awal DATE NULL,
    tanggal_akhir DATE NULL,
    jumlah_baris INT UNSIGNED NOT NULL DEFAULT 0,
    status ENUM(
        'diproses',
        'berhasil',
        'gagal'
    ) NOT NULL DEFAULT 'diproses',
    catatan TEXT NULL,
    CONSTRAINT fk_import_wilayah FOREIGN KEY (wilayah_id)
        REFERENCES wilayah(id) ON DELETE SET NULL,
    INDEX idx_import_batches_file_hash (file_hash),
    INDEX idx_import_batches_wilayah (wilayah_id)
) ENGINE=InnoDB;

-- 2. Data aktivitas sebagai dasar perencanaan
CREATE TABLE activities (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    activity_key VARCHAR(191) NOT NULL UNIQUE,
    wilayah_id TINYINT UNSIGNED NULL,
    wilayah VARCHAR(100) NOT NULL,
    lokasi VARCHAR(150) NOT NULL,
    status_tanaman VARCHAR(100) NULL,
    deskripsi VARCHAR(255) NULL,
    kode_aktivitas VARCHAR(100) NOT NULL,
    tanggal_realisasi DATE NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    CONSTRAINT fk_activity_wilayah FOREIGN KEY (wilayah_id)
        REFERENCES wilayah(id) ON DELETE SET NULL,

    INDEX idx_activity_lokasi (lokasi),
    INDEX idx_activity_kode (kode_aktivitas),
    INDEX idx_activity_realisasi (tanggal_realisasi),
    INDEX idx_activity_wilayah_lokasi (wilayah, lokasi),
    INDEX idx_activity_wilayah_id (wilayah_id)
) ENGINE=InnoDB;

-- 3. Baris data sumber SAP
CREATE TABLE sap_records (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    activity_id BIGINT UNSIGNED NULL,
    import_batch_id BIGINT UNSIGNED NOT NULL,
    wilayah_id TINYINT UNSIGNED NULL,
    nomor_baris INT UNSIGNED NULL,

    kode_bahan VARCHAR(150) NULL,
    tanggal_realisasi DATE NULL,
    luas_aktif DECIMAL(18,4) NULL,
    luas_hasil DECIMAL(18,4) NULL,
    grp_lvl_03 VARCHAR(150) NULL,
    grp_lvl_04 VARCHAR(150) NULL,
    deskripsi_bahan VARCHAR(255) NULL,
    hasil_efektif DECIMAL(20,6) NULL,
    index_biaya_hasil DECIMAL(20,6) NULL,
    index_resource_qty DECIMAL(20,6) NULL,
    luas DECIMAL(18,4) NULL,
    resource_bahan_alat VARCHAR(255) NULL,
    resource_uom VARCHAR(50) NULL,
    wilayah VARCHAR(100) NULL,
    lokasi VARCHAR(150) NULL,
    status_tanaman VARCHAR(100) NULL,
    deskripsi VARCHAR(255) NULL,
    kode_aktivitas VARCHAR(100) NULL,
    nomor_baris_sumber INT UNSIGNED NULL,
    source_hash CHAR(64) NULL,
    hash_occurrence INT UNSIGNED NOT NULL DEFAULT 1,

    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_sap_wilayah FOREIGN KEY (wilayah_id)
        REFERENCES wilayah(id) ON DELETE SET NULL,

    CONSTRAINT fk_sap_activity
        FOREIGN KEY (activity_id)
        REFERENCES activities(id)
        ON DELETE SET NULL,

    CONSTRAINT fk_sap_import
        FOREIGN KEY (import_batch_id)
        REFERENCES import_batches(id)
        ON DELETE RESTRICT,

    INDEX idx_sap_activity (activity_id),
    INDEX idx_sap_batch (import_batch_id),
    INDEX idx_sap_tanggal (tanggal_realisasi),
    INDEX idx_sap_kode_bahan (kode_bahan),
    INDEX idx_sap_wilayah_id (wilayah_id),
    INDEX idx_sap_source_hash (source_hash)
) ENGINE=InnoDB;

-- 4. Rencana dan jadwal aktivitas
CREATE TABLE activity_plans (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    activity_id BIGINT UNSIGNED NOT NULL,
    interval_hari SMALLINT UNSIGNED NOT NULL,
    tanggal_target DATE NULL,
    tanggal_rencana DATE NULL,
    status ENUM(
        'belum_dijadwalkan',
        'terjadwal',
        'selesai',
        'ditunda',
        'dibatalkan'
    ) NOT NULL DEFAULT 'belum_dijadwalkan',
    prioritas ENUM(
        'rendah',
        'sedang',
        'tinggi'
    ) NOT NULL DEFAULT 'sedang',
    catatan TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    CONSTRAINT fk_plan_activity
        FOREIGN KEY (activity_id)
        REFERENCES activities(id)
        ON DELETE RESTRICT,

    INDEX idx_plan_target (tanggal_target),
    INDEX idx_plan_rencana (tanggal_rencana),
    INDEX idx_plan_status (status),
    INDEX idx_plan_activity (activity_id)
) ENGINE=InnoDB;

-- 5. Riwayat perubahan rencana aktivitas
CREATE TABLE activity_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    plan_id BIGINT UNSIGNED NOT NULL,
    aksi VARCHAR(100) NOT NULL,
    status_sebelum VARCHAR(50) NULL,
    status_sesudah VARCHAR(50) NULL,
    tanggal_rencana_sebelum DATE NULL,
    tanggal_rencana_sesudah DATE NULL,
    catatan TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_history_plan
        FOREIGN KEY (plan_id)
        REFERENCES activity_plans(id)
        ON DELETE RESTRICT,

    INDEX idx_history_plan (plan_id),
    INDEX idx_history_waktu (created_at)
) ENGINE=InnoDB;
