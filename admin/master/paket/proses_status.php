<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

$admin = wajibRole($koneksi, ['admin']);

function kembaliKeDaftarPaket(string $jenis, string $pesan): void
{
    $_SESSION[$jenis] = $pesan;
    header('Location: index.php', true, 303);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php', true, 303);
    exit;
}

$tokenSesi = $_SESSION['token_aksi_paket'] ?? null;
$tokenForm = $_POST['token'] ?? null;

if (
    !is_string($tokenSesi)
    || $tokenSesi === ''
    || !is_string($tokenForm)
    || !hash_equals($tokenSesi, $tokenForm)
) {
    kembaliKeDaftarPaket(
        'error_paket',
        'Sesi form sudah berubah. Silakan pilih kembali paket dari daftar.'
    );
}

$idPaket = filter_input(INPUT_POST, 'id_paket', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);

$statusTujuan = $_POST['status_tujuan'] ?? null;

if (!$idPaket || !in_array($statusTujuan, ['aktif', 'nonaktif'], true)) {
    kembaliKeDaftarPaket('error_paket', 'Paket atau status yang dipilih tidak valid.');
}

$aktifTujuan = $statusTujuan === 'aktif' ? 1 : 0;
$dalamTransaksi = false;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $koneksi->begin_transaction();
    $dalamTransaksi = true;

    // Baca status terbaru sebelum memproses klik dari halaman daftar.
    $stmt = $koneksi->prepare("
        SELECT nama_paket, aktif
        FROM paket
        WHERE id_paket = ?
        FOR UPDATE
    ");
    $stmt->bind_param('i', $idPaket);
    $stmt->execute();
    $paket = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$paket) {
        throw new DomainException('Paket yang dipilih sudah tidak tersedia.');
    }

    $namaPaket = $paket['nama_paket'];

    if ((int) $paket['aktif'] === $aktifTujuan) {
        // Jika tombol terkirim dua kali, cukup catat perubahan pertama.
        $pesan = "{$namaPaket} sudah berstatus {$statusTujuan}.";
    } else {
        $stmt = $koneksi->prepare("
            UPDATE paket
            SET aktif = ?
            WHERE id_paket = ?
        ");
        $stmt->bind_param('ii', $aktifTujuan, $idPaket);
        $stmt->execute();
        $stmt->close();

        $idAdmin = (int) $admin['id_pengguna'];
        $ringkasan = "Mengubah status paket {$namaPaket} menjadi {$statusTujuan}.";

        $log = $koneksi->prepare("
            INSERT INTO log_aktivitas
                (id_pelaku, aksi, jenis_objek, id_objek, ringkasan)
            VALUES (?, 'ubah_status_paket', 'paket', ?, ?)
        ");
        $log->bind_param('iis', $idAdmin, $idPaket, $ringkasan);
        $log->execute();
        $log->close();

        $pesan = $aktifTujuan === 1
            ? "{$namaPaket} berhasil diaktifkan kembali."
            : "{$namaPaket} berhasil dinonaktifkan.";
    }

    $koneksi->commit();
    $dalamTransaksi = false;

    kembaliKeDaftarPaket('pesan_paket', $pesan);
} catch (Throwable $exception) {
    if ($dalamTransaksi) {
        $koneksi->rollback();
    }

    if ($exception instanceof DomainException) {
        kembaliKeDaftarPaket('error_paket', $exception->getMessage());
    }

    error_log('CAMPORA ubah status paket: ' . $exception->getMessage());
    kembaliKeDaftarPaket('error_paket', 'Status paket gagal disimpan. Silakan coba lagi.');
}