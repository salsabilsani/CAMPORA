<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/akses.php';
require_once dirname(__DIR__, 2) . '/includes/user/keranjang.php';

// Hanya akun User yang boleh menambah keranjang.
$user = wajibRole($koneksi, ['user']);

$idPengguna = (int) $user['id_pengguna'];

// Hanya menerima metode POST.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Metode permintaan tidak diizinkan.');
}

// Validasi token keamanan.
if (!keranjangTokenValid($_POST['token'] ?? null)) {
    http_response_code(403);
    exit('Token keamanan tidak valid. Silakan muat ulang halaman.');
}

// Mengambil data dari form katalog.
$jenis = $_POST['jenis'] ?? '';

$idItem = filter_var(
    $_POST['id_item'] ?? '',
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

$jumlah = filter_var(
    $_POST['jumlah'] ?? 1,
    FILTER_VALIDATE_INT,
    ['options' => [
        'min_range' => 1,
        'max_range' => 999
    ]]
);

// Validasi jenis, ID, dan jumlah barang.
if (
    !in_array($jenis, ['alat', 'paket'], true)
    || $idItem === false
    || $jumlah === false
) {
    $_SESSION['flash_keranjang'] = [
        'tipe' => 'error',
        'pesan' => 'Data perlengkapan tidak valid.'
    ];

    header('Location: ../../index.php#katalog', true, 303);
    exit;
}

try {
    keranjangTambah(
        $koneksi,
        $idPengguna,
        $jenis,
        $idItem,
        $jumlah
    );

    $_SESSION['flash_keranjang'] = [
        'tipe' => 'success',
        'pesan' => 'Perlengkapan berhasil ditambahkan ke keranjang.'
    ];

} catch (InvalidArgumentException | DomainException $e) {

    $_SESSION['flash_keranjang'] = [
        'tipe' => 'error',
        'pesan' => $e->getMessage()
    ];

} catch (Throwable $e) {

    error_log($e->getMessage());

    $_SESSION['flash_keranjang'] = [
        'tipe' => 'error',
        'pesan' => 'Gagal menambahkan barang. Silakan coba kembali.'
    ];
}

// Kembali ke katalog setelah proses selesai.
header('Location: ../../index.php#katalog', true, 303);
exit;