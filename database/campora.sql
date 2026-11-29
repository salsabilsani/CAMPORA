-- CAMPORA | PHP native + XAMPP | skema awal untuk database kosong
-- Target: MariaDB 10.4+ atau MySQL 8.0.16+. Impor satu kali.
-- Tidak menghapus data. Jika tabel sudah ada, hentikan impor dan gunakan migrasi.
CREATE DATABASE IF NOT EXISTS campora CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE campora;
SET NAMES utf8mb4;
SET time_zone = '+07:00';
-- Set juga zona waktu sesi koneksi aplikasi; semua DATETIME bisnis di bawah adalah WIB.


CREATE TABLE pengguna (
    id_pengguna INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nama VARCHAR(100) NOT NULL,
    email VARCHAR(190) NOT NULL UNIQUE,
    no_telepon VARCHAR(24),
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('user','staff','admin') NOT NULL DEFAULT 'user',
    aktif BOOLEAN NOT NULL DEFAULT TRUE,
    dibuat_pada DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE kategori (
    id_kategori INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nama_kategori VARCHAR(100) NOT NULL UNIQUE
) ENGINE=InnoDB;

CREATE TABLE alat (
    id_alat INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    id_kategori INT UNSIGNED NOT NULL,
    nama_alat VARCHAR(150) NOT NULL,
    deskripsi TEXT NOT NULL,
    tarif_harian DECIMAL(12,0) NOT NULL CHECK (tarif_harian >= 0),
    foto VARCHAR(255),
    aktif BOOLEAN NOT NULL DEFAULT TRUE,
    FOREIGN KEY (id_kategori) REFERENCES kategori (id_kategori)
) ENGINE=InnoDB;

CREATE TABLE unit_alat (
    id_unit INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    id_alat INT UNSIGNED NOT NULL,
    kode_unit VARCHAR(40) NOT NULL UNIQUE,
    status_fisik ENUM('layak','disewa','menunggu_pemeriksaan','rusak','hilang') NOT NULL DEFAULT 'layak',
    catatan_kondisi TEXT,
    ditambahkan_pada DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    dinonaktifkan_pada DATETIME,
    FOREIGN KEY (id_alat) REFERENCES alat (id_alat)
) ENGINE=InnoDB;

CREATE TABLE paket (
    id_paket INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nama_paket VARCHAR(150) NOT NULL,
    deskripsi TEXT NOT NULL,
    tarif_harian DECIMAL(12,0) NOT NULL CHECK (tarif_harian >= 0),
    foto VARCHAR(255),
    aktif BOOLEAN NOT NULL DEFAULT TRUE
) ENGINE=InnoDB;

CREATE TABLE detail_paket (
    id_paket INT UNSIGNED NOT NULL,
    id_alat INT UNSIGNED NOT NULL,
    jumlah INT UNSIGNED NOT NULL CHECK (jumlah > 0),
    PRIMARY KEY (id_paket, id_alat),
    FOREIGN KEY (id_paket) REFERENCES paket (id_paket),
    FOREIGN KEY (id_alat) REFERENCES alat (id_alat)
) ENGINE=InnoDB;

CREATE TABLE reservasi (
    id_reservasi INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    kode_booking VARCHAR(40) NOT NULL UNIQUE,
    id_pengguna INT UNSIGNED NOT NULL,
    nama_kontak VARCHAR(100) NOT NULL,
    email_kontak VARCHAR(190) NOT NULL,
    telepon_kontak VARCHAR(24) NOT NULL,
    tanggal_mulai DATE NOT NULL,
    tanggal_akhir DATE NOT NULL,
    batas_kembali DATETIME NOT NULL,
    total_sewa DECIMAL(14,0) NOT NULL CHECK (total_sewa >= 0),
    status_reservasi ENUM('menunggu_persetujuan','confirmed','ditolak_admin','cancelled','diambil','pengembalian','selesai') NOT NULL DEFAULT 'menunggu_persetujuan',
    dibuat_pada DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    diputuskan_oleh INT UNSIGNED NULL,
    diputuskan_pada DATETIME,
    alasan_penolakan TEXT,
    diambil_pada DATETIME,
    diserahkan_oleh INT UNSIGNED NULL,
    CHECK (tanggal_akhir >= tanggal_mulai),
    FOREIGN KEY (id_pengguna) REFERENCES pengguna (id_pengguna),
    FOREIGN KEY (diputuskan_oleh) REFERENCES pengguna (id_pengguna),
    FOREIGN KEY (diserahkan_oleh) REFERENCES pengguna (id_pengguna)
) ENGINE=InnoDB;

CREATE TABLE detail_reservasi (
    id_detail INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    id_reservasi INT UNSIGNED NOT NULL,
    id_alat INT UNSIGNED NULL,
    id_paket INT UNSIGNED NULL,
    nama_item_saat_pesan VARCHAR(150) NOT NULL,
    jumlah INT UNSIGNED NOT NULL CHECK (jumlah > 0),
    tarif_harian_saat_pesan DECIMAL(12,0) NOT NULL CHECK (tarif_harian_saat_pesan >= 0),
    subtotal DECIMAL(14,0) NOT NULL CHECK (subtotal >= 0),
    CHECK ((id_alat IS NULL) <> (id_paket IS NULL)),
    UNIQUE (id_reservasi, id_detail),
    FOREIGN KEY (id_reservasi) REFERENCES reservasi (id_reservasi),
    FOREIGN KEY (id_alat) REFERENCES alat (id_alat),
    FOREIGN KEY (id_paket) REFERENCES paket (id_paket)
) ENGINE=InnoDB;

CREATE TABLE alokasi_unit (
    id_alokasi INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    id_reservasi INT UNSIGNED NOT NULL,
    id_detail INT UNSIGNED NOT NULL,
    id_unit INT UNSIGNED NOT NULL,
    dialokasikan_pada DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    dilepas_pada DATETIME,
    FOREIGN KEY (id_reservasi, id_detail) REFERENCES detail_reservasi (id_reservasi, id_detail),
    UNIQUE (id_reservasi, id_unit),
    UNIQUE (id_reservasi, id_alokasi),
    FOREIGN KEY (id_reservasi) REFERENCES reservasi (id_reservasi),
    FOREIGN KEY (id_unit) REFERENCES unit_alat (id_unit)
) ENGINE=InnoDB;

CREATE TABLE pembayaran (
    id_pembayaran INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    id_reservasi INT UNSIGNED NOT NULL UNIQUE,
    referensi_qris VARCHAR(80) NOT NULL UNIQUE,
    nominal DECIMAL(14,0) NOT NULL CHECK (nominal >= 0),
    status_pembayaran ENUM('berhasil') NOT NULL DEFAULT 'berhasil',
    dibayar_pada DATETIME NOT NULL,
    deposit DECIMAL(14,0) NOT NULL DEFAULT 0 CHECK (deposit >= 0),
    FOREIGN KEY (id_reservasi) REFERENCES reservasi (id_reservasi)
) ENGINE=InnoDB;

CREATE TABLE pengajuan_pembatalan (
    id_pengajuan INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    id_reservasi INT UNSIGNED NOT NULL,
    alasan_user TEXT NOT NULL,
    diajukan_pada DATETIME NOT NULL,
    status_pengajuan ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    diproses_oleh INT UNSIGNED NULL,
    diproses_pada DATETIME,
    catatan_staff TEXT,
    FOREIGN KEY (id_reservasi) REFERENCES reservasi (id_reservasi),
    FOREIGN KEY (diproses_oleh) REFERENCES pengguna (id_pengguna)
) ENGINE=InnoDB;

CREATE TABLE refund (
    id_refund INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    id_pembayaran INT UNSIGNED NOT NULL UNIQUE,
    sumber_refund ENUM('penolakan_admin','pembatalan_user') NOT NULL,
    nominal DECIMAL(14,0) NOT NULL CHECK (nominal >= 0),
    diproses_pada DATETIME NOT NULL,
    diproses_oleh INT UNSIGNED NOT NULL,
    catatan_administrasi TEXT,
    FOREIGN KEY (id_pembayaran) REFERENCES pembayaran (id_pembayaran),
    FOREIGN KEY (diproses_oleh) REFERENCES pengguna (id_pengguna)
) ENGINE=InnoDB;

CREATE TABLE pengembalian (
    id_pengembalian INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    id_reservasi INT UNSIGNED NOT NULL UNIQUE,
    dibuka_oleh INT UNSIGNED NOT NULL,
    dibuka_pada DATETIME NOT NULL,
    waktu_akhir_denda DATETIME,
    total_denda DECIMAL(14,0) NOT NULL DEFAULT 0 CHECK (total_denda >= 0),
    status_pengembalian ENUM('terbuka','menunggu_pemeriksaan','selesai') NOT NULL DEFAULT 'terbuka',
    UNIQUE (id_reservasi, id_pengembalian),
    FOREIGN KEY (id_reservasi) REFERENCES reservasi (id_reservasi),
    FOREIGN KEY (dibuka_oleh) REFERENCES pengguna (id_pengguna)
) ENGINE=InnoDB;

CREATE TABLE detail_pengembalian (
    id_detail_kembali INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    id_reservasi INT UNSIGNED NOT NULL,
    id_pengembalian INT UNSIGNED NOT NULL,
    id_alokasi INT UNSIGNED NOT NULL UNIQUE,
    status_penerimaan ENUM('belum_kembali','diterima','hilang') NOT NULL DEFAULT 'belum_kembali',
    diterima_pada DATETIME,
    diterima_oleh INT UNSIGNED NULL,
    hasil_pemeriksaan ENUM('layak','rusak','hilang'),
    diperiksa_pada DATETIME,
    diperiksa_oleh INT UNSIGNED NULL,
    hilang_dikonfirmasi_pada DATETIME,
    catatan TEXT,
    FOREIGN KEY (id_reservasi, id_pengembalian) REFERENCES pengembalian (id_reservasi, id_pengembalian),
    FOREIGN KEY (id_reservasi, id_alokasi) REFERENCES alokasi_unit (id_reservasi, id_alokasi),
    FOREIGN KEY (diterima_oleh) REFERENCES pengguna (id_pengguna),
    FOREIGN KEY (diperiksa_oleh) REFERENCES pengguna (id_pengguna)
) ENGINE=InnoDB;

CREATE TABLE penggantian (
    id_penggantian INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    id_detail_kembali INT UNSIGNED NOT NULL UNIQUE,
    jenis_masalah ENUM('rusak','hilang') NOT NULL,
    bentuk_penggantian ENUM('barang','uang','perbaikan'),
    nominal DECIMAL(14,0) CHECK (nominal >= 0),
    status_penggantian ENUM('belum_selesai','selesai') NOT NULL DEFAULT 'belum_selesai',
    catatan_admin TEXT,
    diselesaikan_pada DATETIME,
    diverifikasi_oleh INT UNSIGNED NULL,
    FOREIGN KEY (id_detail_kembali) REFERENCES detail_pengembalian (id_detail_kembali),
    FOREIGN KEY (diverifikasi_oleh) REFERENCES pengguna (id_pengguna)
) ENGINE=InnoDB;

CREATE TABLE artikel (
    id_artikel INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    id_penulis INT UNSIGNED NOT NULL,
    judul VARCHAR(180) NOT NULL,
    slug VARCHAR(180) NOT NULL UNIQUE,
    isi TEXT NOT NULL,
    gambar_sampul VARCHAR(255),
    status_publikasi ENUM('draf','terbit') NOT NULL DEFAULT 'draf',
    diterbitkan_pada DATETIME,
    FOREIGN KEY (id_penulis) REFERENCES pengguna (id_pengguna)
) ENGINE=InnoDB;

CREATE TABLE log_aktivitas (
    id_log INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    id_pelaku INT UNSIGNED NOT NULL,
    aksi VARCHAR(80) NOT NULL,
    jenis_objek VARCHAR(50) NOT NULL,
    id_objek INT UNSIGNED,
    ringkasan VARCHAR(500) NOT NULL,
    dibuat_pada DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (id_pelaku) REFERENCES pengguna (id_pengguna)
) ENGINE=InnoDB;

CREATE INDEX idx_periode ON reservasi (tanggal_mulai, tanggal_akhir, status_reservasi);

CREATE INDEX idx_alokasi ON alokasi_unit (id_unit, dilepas_pada);

CREATE INDEX idx_antrean ON pengajuan_pembatalan (status_pengajuan, diajukan_pada);

CREATE INDEX idx_riwayat ON log_aktivitas (id_pelaku, dibuat_pada);

START TRANSACTION;

INSERT INTO pengguna (id_pengguna, nama, email, password_hash, role) VALUES
    (1, 'Admin Demo', 'admin@demo.test', '$2y$12$SfnzaW0cgoHjGTGfJWqS.u3x4ocfS4RFyHsAycmThqJMcWfTLswe2', 'admin'),
    (2, 'Staff Demo', 'staff@demo.test', '$2y$12$XYFounR8dEJ3BjM.WI80POVHSzbCbORXhlwh31vgQIakyAsoW5uNu', 'staff'),
    (3, 'User Demo', 'user@demo.test', '$2y$12$rA8Oz48lMqRsve7I5062J.hnqQGDETX0LzFOl9ifND8aUgoJKUO4i', 'user');

INSERT INTO kategori (id_kategori, nama_kategori) VALUES
    (1, 'Tenda'),
    (2, 'Perlengkapan tidur'),
    (3, 'Penerangan');

INSERT INTO alat (id_alat, id_kategori, nama_alat, deskripsi, tarif_harian) VALUES
    (1, 1, 'Tenda Dome Duo', 'Tenda untuk dua orang.', 50000),
    (2, 2, 'Matras Gulung', 'Alas tidur untuk satu orang.', 12000),
    (3, 3, 'Lampu Kemah', 'Lampu LED portabel.', 15000);

INSERT INTO unit_alat (id_alat, kode_unit) VALUES
    (1, 'TND-001'),
    (1, 'TND-002'),
    (1, 'TND-003'),
    (1, 'TND-004'),
    (2, 'MTR-001'),
    (2, 'MTR-002'),
    (2, 'MTR-003'),
    (2, 'MTR-004'),
    (2, 'MTR-005'),
    (2, 'MTR-006'),
    (2, 'MTR-007'),
    (2, 'MTR-008'),
    (3, 'LMP-001'),
    (3, 'LMP-002'),
    (3, 'LMP-003'),
    (3, 'LMP-004'),
    (3, 'LMP-005');

INSERT INTO paket (id_paket, nama_paket, deskripsi, tarif_harian) VALUES
    (1, 'Paket Camp Berdua', 'Satu tenda, dua matras dan satu lampu.', 80000);

INSERT INTO detail_paket (id_paket, id_alat, jumlah) VALUES
    (1, 1, 1),
    (1, 2, 2),
    (1, 3, 1);

INSERT INTO artikel (id_penulis, judul, slug, isi, status_publikasi, diterbitkan_pada) VALUES
    (2, 'Tips memilih tenda untuk pemula', 'tips-memilih-tenda', 'Mulailah dari jumlah orang dan ruang untuk perlengkapan. Bandingkan ukuran alas dan tinggi bagian dalam. Saat mengambil tenda, cocokkan rangka, pasak, tali, dan lapisan luar dengan checklist. Coba pasang bersama petugas jika modelnya belum pernah digunakan.', 'terbit', '2026-11-21 07:00:00'),
    (2, 'Checklist alat camping', 'checklist-alat-camping', 'Kelompokkan daftar menjadi tempat berteduh, perlengkapan tidur, dan penerangan. Hitung kebutuhan tiap orang lalu periksa isi paket supaya matras atau lampu tidak terpesan dua kali. Saat pulang, cocokkan kembali setiap unit dengan kartu pengambilan.', 'terbit', '2026-11-21 07:00:00'),
    (2, 'Glamping minimalis', 'glamping-minimalis', 'Pilih satu tenda yang cukup luas, matras untuk setiap orang, dan lampu untuk area bersama. Prioritaskan kenyamanan tidur sebelum menambah dekorasi. Simpan barang kecil dalam satu tas agar proses berkemas dan pemeriksaan saat kembali lebih mudah.', 'terbit', '2026-11-21 07:00:00');

COMMIT;

-- KONTRAK INTEGRASI PHP (aturan lintas transaksi)
-- Gunakan prepared statements, password_verify, cek role dan pemilik reservasi di server.
-- SQL hanya mencatat pembayaran sukses. Simulasi gagal tidak membuat booking/alokasi.
-- Konfirmasi bayar: START TRANSACTION; kunci jenis/unit terkait dalam urutan ID tetap
-- dengan SELECT ... FOR UPDATE; periksa ulang ketersediaan memakai pembacaan terkini.
-- Jumlahkan kebutuhan komponen dari paket DAN item satuan. Periksa bentrok rentang
-- inklusif, jangan janjikan tanggal pengembalian sebelum unit disetujui kembali.
-- Untuk tanggal mendatang setelah tenggat, periksa alokasi masa depan dan unit bermasalah.
-- Simpan reservasi + detail + unit + pembayaran sukses sekaligus, lalu COMMIT.
-- Jika gagal, ROLLBACK. Kode booking dan referensi QRIS unik untuk mencegah duplikasi.
-- Durasi = DATEDIFF(tanggal_akhir,tanggal_mulai)+1; subtotal = durasi x jumlah x tarif.
-- batas_kembali = TIMESTAMP(DATE_ADD(tanggal_akhir, INTERVAL 1 DAY),'07:00:00').
-- Kartu pengambilan: status confirmed dan verifikasi kode + email/telepon.
-- Reservasi online 24 jam; lokasi 06.00 sampai sebelum 23.00; ambil mulai 07.00 WIB.
-- Saat permohonan/keputusan/serah terima, kunci baris reservasi dan periksa transisi.
-- Pembatalan sebelum pengambilan, diajukan_pada antara dibayar_pada dan +30 menit
-- (inklusif); satu pengajuan pending. Waktu keputusan staff boleh lebih lambat.
-- Pending tetap menahan stok. Rejected mempertahankan booking. Approved atau
-- penolakan admin: catat alasan, refund sebesar nominal pembayaran, lepas alokasi,
-- selesaikan pending terkait dan tulis log dalam satu transaksi; refund hanya sekali.
-- Pengembalian: buat satu detail per unit; unit tertinggal tetap belum_kembali.
-- Untuk denda final, pastikan semua alokasi telah diterima/dikonfirmasi hilang.
-- akhir = MAX(waktu diterima atau konfirmasi hilang per unit).
-- total_denda = 20000 * CEIL(GREATEST(0,TIMESTAMPDIFF(SECOND,batas_kembali,akhir))/86400).
-- Denda per reservasi. Pemeriksaan sesudah penerimaan tidak menambah denda.
-- Hanya admin meluluskan unit kembali; simpan inspeksi, kondisi, pelepasan alokasi
-- dan log secara atomik. Unit rusak/hilang tetap diblokir. Pelunasan penggantian
-- tidak otomatis mengubah kondisi. Simpan histori; nonaktifkan master yang digunakan.

