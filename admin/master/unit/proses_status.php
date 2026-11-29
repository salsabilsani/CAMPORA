<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

$admin = wajibRole($koneksi, ['admin']);

function kembaliKeDaftar(string $jenis, string $pesan): void
{
    $_SESSION[$jenis] = $pesan;
    header('Location: index.php', true, 303);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php', true, 303);
    exit;
}

$tokenSesi = $_SESSION['token_status_unit'] ?? null;
$tokenForm = $_POST['token'] ?? null;

if (
    !is_string($tokenSesi)
    || $tokenSesi === ''
    || !is_string($tokenForm)
    || !hash_equals($tokenSesi, $tokenForm)
) {
    kembaliKeDaftar(
        'error_unit',
        'Sesi form telah berubah. Silakan pilih kembali unit dari daftar.'
    );
}

$idUnit = filter_input(INPUT_POST, 'id_unit', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);

$statusTujuan = $_POST['status_tujuan'] ?? null;

if (!$idUnit || !in_array($statusTujuan, ['aktif', 'nonaktif'], true)) {
    kembaliKeDaftar('error_unit', 'Unit atau status yang dipilih tidak valid.');
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$dalamTransaksi = false;

try {
    $koneksi->begin_transaction();
    $dalamTransaksi = true;

    // Baca kondisi terbaru dan kunci unit selama perubahan diproses.
    $stmt = $koneksi->prepare("
        SELECT kode_unit, status_fisik, dinonaktifkan_pada
        FROM unit_alat
        WHERE id_unit = ?
        FOR UPDATE
    ");
    $stmt->bind_param('i', $idUnit);
    $stmt->execute();
    $unit = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$unit) {
        throw new DomainException('Unit yang dipilih sudah tidak tersedia.');
    }

    $kodeUnit = $unit['kode_unit'];
    $kondisi = $unit['status_fisik'];
    $statusSekarang = $unit['dinonaktifkan_pada'] === null ? 'aktif' : 'nonaktif';

    if ($statusTujuan === $statusSekarang) {
        // Klik ganda cukup menghasilkan satu perubahan dan satu log.
        $koneksi->commit();
        $dalamTransaksi = false;
        kembaliKeDaftar('pesan_unit', "Unit {$kodeUnit} sudah berstatus {$statusSekarang}.");
    }

    if ($statusTujuan === 'aktif' && $kondisi !== 'layak') {
        $namaKondisi = str_replace('_', ' ', $kondisi);

        throw new DomainException(
            "Unit {$kodeUnit} masih dalam kondisi {$namaKondisi}. "
            . 'Unit dapat diaktifkan kembali setelah kondisinya Layak.'
        );
    }

    if ($statusTujuan === 'nonaktif') {
        if ($kondisi === 'disewa') {
            throw new DomainException(
                "Unit {$kodeUnit} sedang disewa. Selesaikan pengembalian dan pemeriksaan terlebih dahulu."
            );
        }

        if ($kondisi === 'menunggu_pemeriksaan') {
            throw new DomainException(
                "Unit {$kodeUnit} sedang menunggu pemeriksaan. Selesaikan pemeriksaan terlebih dahulu."
            );
        }
    }

    $stmt = $koneksi->prepare("
        UPDATE unit_alat
        SET dinonaktifkan_pada = CASE
            WHEN ? = 'nonaktif' THEN CURRENT_TIMESTAMP
            ELSE NULL
        END
        WHERE id_unit = ?
    ");
    $stmt->bind_param('si', $statusTujuan, $idUnit);
    $stmt->execute();
    $stmt->close();

    $idAdmin = (int) $admin['id_pengguna'];
    $ringkasan = "Mengubah status inventaris unit {$kodeUnit} menjadi {$statusTujuan}.";

    $log = $koneksi->prepare("
        INSERT INTO log_aktivitas
            (id_pelaku, aksi, jenis_objek, id_objek, ringkasan)
        VALUES (?, 'ubah_status_unit', 'unit_alat', ?, ?)
    ");
    $log->bind_param('iis', $idAdmin, $idUnit, $ringkasan);
    $log->execute();
    $log->close();

    $koneksi->commit();
    $dalamTransaksi = false;

    $pesan = $statusTujuan === 'aktif'
        ? "Unit {$kodeUnit} berhasil diaktifkan kembali."
        : "Unit {$kodeUnit} berhasil dinonaktifkan.";

    kembaliKeDaftar('pesan_unit', $pesan);
} catch (Throwable $exception) {
    if ($dalamTransaksi) {
        $koneksi->rollback();
    }

    if ($exception instanceof DomainException) {
        kembaliKeDaftar('error_unit', $exception->getMessage());
    }

    error_log('CAMPORA ubah status unit: ' . $exception->getMessage());
    kembaliKeDaftar('error_unit', 'Status unit gagal disimpan. Silakan coba lagi.');
}