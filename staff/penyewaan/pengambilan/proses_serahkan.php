<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);

require_once $root . '/includes/akses.php';

date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/*
 * Pastikan pengalihan login benar dari folder bertingkat.
 */
$idLogin = (int) ($_SESSION['pengguna']['id_pengguna'] ?? 0);

$stmt = $koneksi->prepare(
    'SELECT id_pengguna
     FROM pengguna
     WHERE id_pengguna = ? AND aktif = 1'
);
$stmt->bind_param('i', $idLogin);
$stmt->execute();

$akunAktif = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$akunAktif) {
    unset($_SESSION['pengguna'], $_SESSION['auth_token']);
    session_regenerate_id(true);

    header('Location: /campora/auth/login.php', true, 303);
    exit;
}

/*
 * Pintu masuk ini khusus staf.
 * Proses bersama di bawah juga memeriksa hak akses petugas.
 */
wajibRole($koneksi, ['staff']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php', true, 303);
    exit;
}

/*
 * Gunakan proses penyerahan yang sama dengan admin.
 *
 * File tersebut sudah menerima peran admin dan staff,
 * memakai csrf_pengambilan, kode_booking, serta unit[].
 *
 * Tautan hasil "index.php" tetap kembali ke halaman pengambilan
 * staf karena URL permintaan berada di folder staf.
 */
require $root
    . '/admin/penyewaan/pengambilan/proses_serahkan.php';