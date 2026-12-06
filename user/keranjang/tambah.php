<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);

require_once $root . '/includes/akses.php';
require_once $root . '/includes/user/keranjang.php';

// ==================================================
// VALIDASI ROLE
// ==================================================

$user = wajibRole($koneksi, ['user']);

$idPengguna = (int) $user['id_pengguna'];

$base = defined('CAMPORA_BASE_URL')
    ? rtrim(CAMPORA_BASE_URL, '/')
    : '/campora';

// ==================================================
// TENTUKAN HALAMAN ASAL
// ==================================================

$asal = $_POST['asal'] ?? 'beranda';

$redirect = match ($asal) {

    'katalog' => $base . '/katalog/index.php',

    'beranda' => $base . '/index.php#katalog',

    default => $base . '/index.php#katalog'

};

// ==================================================
// FUNGSI REDIRECT DAN NOTIFIKASI
// ==================================================

function kembaliKeranjang(
    string $redirect,
    string $tipe,
    string $pesan
): void {

    $_SESSION['flash_keranjang'] = [
        'tipe' => $tipe,
        'pesan' => $pesan
    ];

    header('Location: ' . $redirect, true, 303);
    exit;
}

// ==================================================
// VALIDASI METHOD
// ==================================================

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

    header(
        'Location: ' . $base . '/katalog/index.php',
        true,
        303
    );

    exit;
}

// ==================================================
// VALIDASI TOKEN KEAMANAN
// ==================================================

if (!keranjangTokenValid($_POST['token'] ?? null)) {

    kembaliKeranjang(
        $redirect,
        'error',
        'Token keamanan tidak valid. Silakan muat ulang halaman.'
    );
}

// ==================================================
// AMBIL DATA PRODUK
// ==================================================

$jenis = $_POST['jenis'] ?? '';

$idItem = filter_var(
    $_POST['id_item'] ?? null,
    FILTER_VALIDATE_INT,
    [
        'options' => [
            'min_range' => 1
        ]
    ]
);

$jumlah = filter_var(
    $_POST['jumlah'] ?? 1,
    FILTER_VALIDATE_INT,
    [
        'options' => [
            'min_range' => 1,
            'max_range' => 999
        ]
    ]
);

// ==================================================
// VALIDASI DATA PRODUK
// ==================================================

if (!in_array($jenis, ['alat', 'paket'], true)) {

    kembaliKeranjang(
        $redirect,
        'error',
        'Jenis perlengkapan tidak valid.'
    );
}

if ($idItem === false || $jumlah === false) {

    kembaliKeranjang(
        $redirect,
        'error',
        'Data perlengkapan atau jumlah tidak valid.'
    );
}

// ==================================================
// PROSES TAMBAH KE KERANJANG
// ==================================================

try {

    keranjangTambah(
        $koneksi,
        $idPengguna,
        $jenis,
        $idItem,
        $jumlah
    );

    kembaliKeranjang(
        $redirect,
        'success',
        'Perlengkapan berhasil ditambahkan ke keranjang.'
    );

} catch (DomainException $e) {

    kembaliKeranjang(
        $redirect,
        'error',
        $e->getMessage()
    );

} catch (Throwable $e) {

    error_log(
        'CAMPORA tambah keranjang: ' . $e->getMessage()
    );

    kembaliKeranjang(
        $redirect,
        'error',
        'Perlengkapan gagal ditambahkan. Silakan coba kembali.'
    );
}