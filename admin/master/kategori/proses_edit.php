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

function koreksiNamaKategori(int $id, string $pesan, ?string $nama = null): void
{
    $_SESSION['koreksi_edit_kategori'][$id] = ['pesan' => $pesan];

    if ($nama !== null) {
        $_SESSION['koreksi_edit_kategori'][$id]['nama'] = $nama;
    }

    header('Location: edit.php?id=' . $id, true, 303);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    kembaliKeDaftarKategori();
}

$id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);

if (!$id) {
    $_SESSION['error_kategori'] = 'Pilih kategori yang ingin diedit.';
    kembaliKeDaftarKategori();
}

$tokenForm = $_POST['token'] ?? null;
$tokenSesi = $_SESSION['token_edit_kategori'][$id] ?? null;

if (!is_string($tokenForm) || !is_string($tokenSesi) || !hash_equals($tokenSesi, $tokenForm)) {
    koreksiNamaKategori($id, 'Form sudah kedaluwarsa. Periksa nama kategori sebelum menyimpan lagi.');
}

$input = $_POST['nama_kategori'] ?? '';
$nama = is_string($input) ? trim(preg_replace('/\s+/u', ' ', $input) ?? '') : '';

if ($nama === '') {
    koreksiNamaKategori($id, 'Nama kategori wajib diisi.', '');
}

if (!preg_match('/^.{1,100}$/uD', $nama)) {
    koreksiNamaKategori($id, 'Nama kategori maksimal 100 karakter.', $nama);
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
        unset($_SESSION['token_edit_kategori'][$id]);
        $_SESSION['error_kategori'] = 'Kategori ini sudah tidak tersedia.';
        kembaliKeDaftarKategori();
    }

    $namaLama = $kategori['nama_kategori'];

    if ($namaLama === $nama) {
        $pesan = 'Nama kategori tetap sama.';
    } else {
        $stmt = $koneksi->prepare('UPDATE kategori SET nama_kategori = ? WHERE id_kategori = ?');
        $stmt->bind_param('si', $nama, $id);
        $stmt->execute();
        $stmt->close();

        $idAdmin = (int) $admin['id_pengguna'];
        $pesan = sprintf('Nama kategori diubah dari "%s" menjadi "%s".', $namaLama, $nama);

        $log = $koneksi->prepare("
            INSERT INTO log_aktivitas (id_pelaku, aksi, jenis_objek, id_objek, ringkasan)
            VALUES (?, 'edit_kategori', 'kategori', ?, ?)
        ");
        $log->bind_param('iis', $idAdmin, $id, $pesan);
        $log->execute();
        $log->close();
    }

    $koneksi->commit();
    $dalamTransaksi = false;
} catch (mysqli_sql_exception $exception) {
    if ($dalamTransaksi) {
        $koneksi->rollback();
    }

    if ((int) $exception->getCode() === 1062) {
        koreksiNamaKategori($id, sprintf('Kategori "%s" sudah tersedia. Gunakan nama lain.', $nama), $nama);
    }

    error_log('CAMPORA edit kategori: ' . $exception->getMessage());
    koreksiNamaKategori($id, 'Perubahan gagal disimpan. Silakan coba lagi.', $nama);
}

unset($_SESSION['token_edit_kategori'][$id], $_SESSION['koreksi_edit_kategori'][$id]);
$_SESSION['pesan_kategori'] = $pesan;
kembaliKeDaftarKategori();