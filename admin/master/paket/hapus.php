<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

$admin = wajibRole($koneksi, ['admin']);

function kembaliDariHapusPaket(): void
{
    header('Location: index.php', true, 303);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    kembaliDariHapusPaket();
}

$tokenSesi = $_SESSION['token_aksi_paket'] ?? null;
$tokenForm = $_POST['token'] ?? null;

if (
    !is_string($tokenSesi)
    || $tokenSesi === ''
    || !is_string($tokenForm)
    || !hash_equals($tokenSesi, $tokenForm)
) {
    $_SESSION['error_paket'] = 'Sesi form sudah berubah. Pilih kembali paket dari daftar.';
    kembaliDariHapusPaket();
}

$idPaket = filter_input(INPUT_POST, 'id_paket', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);

if (!$idPaket) {
    $_SESSION['error_paket'] = 'Pilih paket yang ingin dihapus.';
    kembaliDariHapusPaket();
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$dalamTransaksi = false;

try {
    $koneksi->begin_transaction();
    $dalamTransaksi = true;

    // Kunci paket sampai pemeriksaan, penghapusan, dan pencatatan selesai.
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
        $koneksi->rollback();
        $_SESSION['error_paket'] = 'Paket sudah tidak tersedia. Daftar paket telah dimuat ulang.';
        kembaliDariHapusPaket();
    }

    $namaPaket = $paket['nama_paket'];

    // Semua riwayat diperhitungkan, termasuk reservasi selesai atau dibatalkan.
    $stmt = $koneksi->prepare("
        SELECT 1
        FROM detail_reservasi
        WHERE id_paket = ?
        LIMIT 1
    ");
    $stmt->bind_param('i', $idPaket);
    $stmt->execute();
    $pernahDipesan = $stmt->get_result()->num_rows > 0;
    $stmt->close();

    if ($pernahDipesan) {
        $koneksi->rollback();

        $_SESSION['hapus_paket_terhalang'] = [
            'id'    => $idPaket,
            'pesan' => "{$namaPaket} sudah memiliki riwayat reservasi. "
                . 'Data paket perlu disimpan agar riwayat pemesanan tetap lengkap.',
        ];

        kembaliDariHapusPaket();
    }

    $stmt = $koneksi->prepare('DELETE FROM detail_paket WHERE id_paket = ?');
    $stmt->bind_param('i', $idPaket);
    $stmt->execute();
    $stmt->close();

    $stmt = $koneksi->prepare('DELETE FROM paket WHERE id_paket = ?');
    $stmt->bind_param('i', $idPaket);
    $stmt->execute();
    $stmt->close();

    $idAdmin = (int) $admin['id_pengguna'];
    $ringkasan = "Menghapus paket {$namaPaket} beserta komposisinya.";

    $log = $koneksi->prepare("
        INSERT INTO log_aktivitas
            (id_pelaku, aksi, jenis_objek, id_objek, ringkasan)
        VALUES (?, 'hapus_paket', 'paket', ?, ?)
    ");
    $log->bind_param('iis', $idAdmin, $idPaket, $ringkasan);
    $log->execute();
    $log->close();

    $koneksi->commit();
    $dalamTransaksi = false;

    $_SESSION['pesan_paket'] = "{$namaPaket} berhasil dihapus.";
} catch (Throwable $exception) {
    if ($dalamTransaksi) {
        $koneksi->rollback();
    }

    error_log('CAMPORA hapus paket: ' . $exception->getMessage());
    $_SESSION['error_paket'] = 'Paket gagal dihapus. Silakan periksa daftar paket dan coba lagi.';
}

kembaliDariHapusPaket();