
CREATE DATABASE IF NOT EXISTS aktivitas_wilayah2
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE aktivitas_wilayah2;

-- 1. Riwayat proses impor Excel SAP
CREATE TABLE import_batches (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nama_file VARCHAR(255) NOT NULL,
    tanggal_impor TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    tanggal_awal DATE NULL,
    tanggal_akhir DATE NULL,
    jumlah_baris INT UNSIGNED NOT NULL DEFAULT 0,
    status ENUM(
        'diproses',
        'berhasil',
        'gagal'
    ) NOT NULL DEFAULT 'diproses',
    catatan TEXT NULL
) ENGINE=InnoDB;

-- 2. Data aktivitas sebagai dasar perencanaan
CREATE TABLE activities (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    activity_key VARCHAR(191) NOT NULL UNIQUE,
    wilayah VARCHAR(100) NOT NULL,
    lokasi VARCHAR(150) NOT NULL,
    status_tanaman VARCHAR(100) NULL,
    deskripsi VARCHAR(255) NULL,
    kode_aktivitas VARCHAR(100) NOT NULL,
    tanggal_realisasi DATE NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    INDEX idx_activity_lokasi (lokasi),
    INDEX idx_activity_kode (kode_aktivitas),
    INDEX idx_activity_realisasi (tanggal_realisasi),
    INDEX idx_activity_wilayah_lokasi (wilayah, lokasi)
) ENGINE=InnoDB;

-- 3. Baris data sumber SAP
CREATE TABLE sap_records (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    activity_id BIGINT UNSIGNED NULL,
    import_batch_id BIGINT UNSIGNED NOT NULL,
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

    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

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
    INDEX idx_sap_kode_bahan (kode_bahan)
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