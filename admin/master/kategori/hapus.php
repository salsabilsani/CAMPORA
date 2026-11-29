<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

$admin = wajibRole($koneksi, ['admin']);

function kembaliKeDaftarKategori(): void
{
    header('Location: index.php', true, 303);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    kembaliKeDaftarKategori();
}

$tokenForm = $_POST['token'] ?? null;
$tokenSesi = $_SESSION['token_hapus_kategori'] ?? null;

if (!is_string($tokenForm) || !is_string($tokenSesi) || !hash_equals($tokenSesi, $tokenForm)) {
    $_SESSION['error_kategori'] = 'Sesi formulir kedaluwarsa. Silakan coba lagi.';
    kembaliKeDaftarKategori();
}

$id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);

if (!$id) {
    $_SESSION['error_kategori'] = 'Pilihan kategori tidak valid.';
    kembaliKeDaftarKategori();
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$dalamTransaksi = false;

try {
    $koneksi->begin_transaction();
    $dalamTransaksi = true;

    $stmt = $koneksi->prepare('SELECT nama_kategori FROM kategori WHERE id_kategori = ? FOR UPDATE');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $kategori = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$kategori) {
        $koneksi->rollback();
        $_SESSION['error_kategori'] = 'Kategori ini sudah tidak tersedia.';
        kembaliKeDaftarKategori();
    }

    $nama = $kategori['nama_kategori'];

    $cek = $koneksi->prepare('SELECT COUNT(*) AS jumlah FROM alat WHERE id_kategori = ?');
    $cek->bind_param('i', $id);
    $cek->execute();
    $jumlah = (int) $cek->get_result()->fetch_assoc()['jumlah'];
    $cek->close();

    if ($jumlah > 0) {
        $koneksi->rollback();
        $_SESSION['error_kategori'] = sprintf(
            'Kategori "%s" masih digunakan oleh %d jenis alat. Pindahkan alat ke kategori lain terlebih dahulu.',
            $nama,
            $jumlah
        );
        kembaliKeDaftarKategori();
    }

    $stmt = $koneksi->prepare('DELETE FROM kategori WHERE id_kategori = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $stmt->close();

    $idAdmin = (int) $admin['id_pengguna'];
    $pesan = sprintf('Kategori "%s" berhasil dihapus.', $nama);

    $log = $koneksi->prepare("
        INSERT INTO log_aktivitas (id_pelaku, aksi, jenis_objek, id_objek, ringkasan)
        VALUES (?, 'hapus_kategori', 'kategori', ?, ?)
    ");
    $log->bind_param('iis', $idAdmin, $id, $pesan);
    $log->execute();
    $log->close();

    $koneksi->commit();
    $dalamTransaksi = false;

    unset($_SESSION['token_edit_kategori'][$id], $_SESSION['koreksi_edit_kategori'][$id]);
    $_SESSION['pesan_kategori'] = $pesan;
} catch (mysqli_sql_exception $exception) {
    if ($dalamTransaksi) {
        $koneksi->rollback();
    }

    error_log('CAMPORA hapus kategori: ' . $exception->getMessage());

    $_SESSION['error_kategori'] = (int) $exception->getCode() === 1451
        ? 'Kategori masih digunakan oleh data lain sehingga penghapusan dibatalkan.'
        : 'Kategori gagal dihapus. Silakan coba lagi.';
}

kembaliKeDaftarKategori();