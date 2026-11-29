<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

$admin = wajibRole($koneksi, ['admin']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: tambah.php', true, 303);
    exit;
}

function kembaliKeFormKategori(string $pesan, string $nama): void
{
    $_SESSION['error_tambah_kategori'] = $pesan;
    $_SESSION['nama_tambah_kategori'] = $nama;

    header('Location: tambah.php', true, 303);
    exit;
}

$tokenForm = $_POST['token'] ?? null;
$tokenSesi = $_SESSION['token_tambah_kategori'] ?? null;

if (!is_string($tokenForm) || !is_string($tokenSesi) || !hash_equals($tokenSesi, $tokenForm)) {
    kembaliKeFormKategori(
        'Form sudah kedaluwarsa atau sudah dikirim. Periksa daftar kategori sebelum mencoba lagi.',
        ''
    );
}

$input = $_POST['nama_kategori'] ?? '';
$nama = is_string($input) ? trim($input) : '';

// Rapikan spasi supaya "Alat   Masak" tersimpan sebagai "Alat Masak".
$nama = trim(preg_replace('/\s+/u', ' ', $nama) ?? '');

if ($nama === '') {
    kembaliKeFormKategori('Nama kategori wajib diisi.', '');
}

if (!preg_match('/^.{1,100}$/uD', $nama)) {
    kembaliKeFormKategori('Nama kategori maksimal 100 karakter.', $nama);
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$dalamTransaksi = false;

try {
    $koneksi->begin_transaction();
    $dalamTransaksi = true;

    $stmt = $koneksi->prepare("
        INSERT INTO kategori (nama_kategori)
        VALUES (?)
    ");
    $stmt->bind_param('s', $nama);
    $stmt->execute();

    $idKategori = (int) $koneksi->insert_id;
    $stmt->close();

    $idAdmin = (int) $admin['id_pengguna'];
    $ringkasan = sprintf('Menambahkan kategori %s.', $nama);

    $log = $koneksi->prepare("
        INSERT INTO log_aktivitas
            (id_pelaku, aksi, jenis_objek, id_objek, ringkasan)
        VALUES (?, 'tambah_kategori', 'kategori', ?, ?)
    ");
    $log->bind_param('iis', $idAdmin, $idKategori, $ringkasan);
    $log->execute();
    $log->close();

    $koneksi->commit();
    $dalamTransaksi = false;
} catch (mysqli_sql_exception $exception) {
    if ($dalamTransaksi) {
        $koneksi->rollback();
    }

    if ((int) $exception->getCode() === 1062) {
        kembaliKeFormKategori(
            sprintf('Kategori "%s" sudah tersedia. Gunakan nama lain.', $nama),
            $nama
        );
    }

    error_log('CAMPORA tambah kategori: ' . $exception->getMessage());
    kembaliKeFormKategori('Kategori gagal disimpan. Silakan coba lagi.', $nama);
}

unset($_SESSION['token_tambah_kategori']);
$_SESSION['pesan_kategori'] = sprintf('Kategori %s berhasil ditambahkan.', $nama);

header('Location: index.php', true, 303);
exit;