<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

$petugas = wajibRole($koneksi, ['admin', 'staff']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Gunakan tombol status pada halaman Kelola alat atau Edit alat.');
}

$tokenForm = $_POST['token'] ?? null;
$tokenSesi = $_SESSION['token_status_alat'] ?? null;

if (
    !is_string($tokenForm) ||
    !is_string($tokenSesi) ||
    !hash_equals($tokenSesi, $tokenForm)
) {
    http_response_code(403);
    exit('Form sudah kedaluwarsa. Muat ulang halaman Kelola alat.');
}

$idAlat = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);

$statusInput = $_POST['aktif'] ?? null;

if (!$idAlat || !in_array($statusInput, ['0', '1'], true)) {
    http_response_code(400);
    exit('Alat atau status yang dipilih tidak valid.');
}

$statusBaru = (int) $statusInput;
$dalamTransaksi = false;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $koneksi->begin_transaction();
    $dalamTransaksi = true;

    $cek = $koneksi->prepare(
        'SELECT nama_alat, aktif
         FROM alat
         WHERE id_alat = ?
         FOR UPDATE'
    );
    $cek->bind_param('i', $idAlat);
    $cek->execute();
    $alat = $cek->get_result()->fetch_assoc();
    $cek->close();

    if (!$alat) {
        throw new DomainException('Alat tidak ditemukan.');
    }

    if ((int) $alat['aktif'] !== $statusBaru) {
        $ubah = $koneksi->prepare('UPDATE alat SET aktif = ? WHERE id_alat = ?');
        $ubah->bind_param('ii', $statusBaru, $idAlat);
        $ubah->execute();
        $ubah->close();

        $idPelaku = (int) $petugas['id_pengguna'];
        $aksi = $statusBaru === 1 ? 'aktifkan_alat' : 'nonaktifkan_alat';
        $ringkasan = ($statusBaru === 1 ? 'Mengaktifkan ' : 'Menonaktifkan ')
            . $alat['nama_alat'] . ' pada katalog publik.';

        $log = $koneksi->prepare(
            "INSERT INTO log_aktivitas
                (id_pelaku, aksi, jenis_objek, id_objek, ringkasan)
             VALUES (?, ?, 'alat', ?, ?)"
        );
        $log->bind_param('isis', $idPelaku, $aksi, $idAlat, $ringkasan);
        $log->execute();
        $log->close();
    }

    $koneksi->commit();
    $dalamTransaksi = false;

    $_SESSION['pesan_alat'] = $alat['nama_alat'] . ($statusBaru === 1
        ? ' aktif dan dapat ditampilkan di beranda.'
        : ' dinonaktifkan dan disembunyikan dari beranda.');
} catch (Throwable $error) {
    if ($dalamTransaksi) {
        $koneksi->rollback();
    }

    if ($error instanceof DomainException) {
        $_SESSION['error_status_alat'] = $error->getMessage();
    } else {
        error_log('CAMPORA status alat: ' . $error->getMessage());
        $_SESSION['error_status_alat'] = 'Status alat gagal disimpan. Silakan coba kembali.';
    }
}

header('Location: index.php', true, 303);
exit;