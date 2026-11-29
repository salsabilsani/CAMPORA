<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

$admin = wajibRole($koneksi, ['admin']);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

if (empty($_SESSION['csrf_pembatalan'])) {
    $_SESSION['csrf_pembatalan'] = bin2hex(random_bytes(32));
}

function pbEscape($nilai): string
{
    return htmlspecialchars(
        (string) $nilai,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function pbTanggal(?string $nilai): string
{
    if (!$nilai) {
        return '—';
    }

    return (new DateTimeImmutable($nilai))->format('d/m/Y H:i') . ' WIB';
}

function pbRupiah($nilai): string
{
    return 'Rp' . number_format((float) $nilai, 0, ',', '.');
}

function pbLabelStatus(string $status): string
{
    $label = [
        'menunggu_persetujuan' => 'Menunggu persetujuan',
        'confirmed' => 'Disetujui',
        'ditolak_admin' => 'Ditolak admin',
        'cancelled' => 'Dibatalkan',
        'diambil' => 'Diambil',
        'pengembalian' => 'Pengembalian',
        'selesai' => 'Selesai',
        'pending' => 'Menunggu keputusan',
        'approved' => 'Diterima',
        'rejected' => 'Ditolak',
    ];

    return $label[$status] ?? $status;
}

function pbKembali(string $jenis, string $pesan): void
{
    $_SESSION[
        $jenis === 'berhasil'
            ? 'pembatalan_berhasil'
            : 'pembatalan_error'
    ] = $pesan;

    header('Location: index.php', true, 303);
    exit;
}

function pbWajibPost(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Location: index.php', true, 303);
        exit;
    }

    $token = $_POST['csrf_token'] ?? null;
    $tokenSesi = $_SESSION['csrf_pembatalan'] ?? null;

    if (
        !is_string($token)
        || !is_string($tokenSesi)
        || $token === ''
        || $tokenSesi === ''
        || !hash_equals($tokenSesi, $token)
    ) {
        pbKembali(
            'error',
            'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.'
        );
    }
}

function pbInput(): array
{
    $id = $_POST['id_pengajuan'] ?? null;
    $catatan = $_POST['catatan'] ?? '';

    if (!is_string($id) || !is_string($catatan)) {
        throw new DomainException('Format data pengajuan tidak valid.');
    }

    $idPengajuan = filter_var(
        $id,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($idPengajuan === false) {
        throw new DomainException('ID pengajuan tidak valid.');
    }

    $catatan = trim($catatan);

    if (strlen($catatan) > 4000) {
        throw new DomainException('Catatan keputusan terlalu panjang.');
    }

    return [
        'id_pengajuan' => $idPengajuan,
        'catatan' => $catatan,
    ];
}

function pbTransaksi(mysqli $koneksi, callable $proses): void
{
    $aktif = false;

    try {
        $koneksi->begin_transaction();
        $aktif = true;

        $pesan = $proses();

        $koneksi->commit();
        $aktif = false;
    } catch (Throwable $e) {
        if ($aktif) {
            try {
                $koneksi->rollback();
            } catch (Throwable $rollbackError) {
                error_log(
                    'CAMPORA rollback pembatalan: ' .
                    $rollbackError->getMessage()
                );
            }
        }

        if ($e instanceof DomainException) {
            pbKembali('error', $e->getMessage());
        }

        error_log('CAMPORA pembatalan: ' . $e->getMessage());

        pbKembali(
            'error',
            'Terjadi kendala saat menyimpan keputusan. Muat ulang halaman lalu coba lagi.'
        );
    }

    pbKembali('berhasil', $pesan);
}

/*
 * Kunci reservasi terlebih dahulu agar keputusan pembatalan
 * tersinkron dengan proses pengambilan dan persetujuan.
 */
function pbKunci(mysqli $koneksi, int $idPengajuan): array
{
    $stmt = $koneksi->prepare("
        SELECT id_reservasi
        FROM pengajuan_pembatalan
        WHERE id_pengajuan = ?
    ");
    $stmt->bind_param('i', $idPengajuan);
    $stmt->execute();
    $asal = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$asal) {
        throw new DomainException('Pengajuan pembatalan tidak ditemukan.');
    }

    $idReservasi = (int) $asal['id_reservasi'];

    $stmt = $koneksi->prepare("
        SELECT
            id_reservasi,
            kode_booking,
            nama_kontak,
            status_reservasi,
            dibuat_pada,
            diambil_pada
        FROM reservasi
        WHERE id_reservasi = ?
        FOR UPDATE
    ");
    $stmt->bind_param('i', $idReservasi);
    $stmt->execute();
    $reservasi = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$reservasi) {
        throw new DomainException('Pesanan tidak ditemukan.');
    }

    $stmt = $koneksi->prepare("
        SELECT *
        FROM pengajuan_pembatalan
        WHERE id_reservasi = ?
        ORDER BY id_pengajuan
        FOR UPDATE
    ");
    $stmt->bind_param('i', $idReservasi);
    $stmt->execute();
    $pengajuan = null;

    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $baris) {
        if ((int) $baris['id_pengajuan'] === $idPengajuan) {
            $pengajuan = $baris;
        }
    }
    $stmt->close();

    if (!$pengajuan || $pengajuan['status_pengajuan'] !== 'pending') {
        throw new DomainException(
            'Pengajuan sudah diproses atau tidak tersedia. Muat ulang halaman.'
        );
    }

    $stmt = $koneksi->prepare("
        SELECT id_pembayaran, nominal, status_pembayaran
        FROM pembayaran
        WHERE id_reservasi = ?
        FOR UPDATE
    ");
    $stmt->bind_param('i', $idReservasi);
    $stmt->execute();
    $pembayaran = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $refund = null;

    if ($pembayaran) {
        $idPembayaran = (int) $pembayaran['id_pembayaran'];

        $stmt = $koneksi->prepare("
            SELECT id_refund
            FROM refund
            WHERE id_pembayaran = ?
            FOR UPDATE
        ");
        $stmt->bind_param('i', $idPembayaran);
        $stmt->execute();
        $refund = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }

    return [
        'reservasi' => $reservasi,
        'pengajuan' => $pengajuan,
        'pembayaran' => $pembayaran,
        'refund' => $refund,
    ];
}

function pbLog(
    mysqli $koneksi,
    int $idAdmin,
    int $idReservasi,
    string $aksi,
    string $ringkasan,
    string $waktu
): void {
    $stmt = $koneksi->prepare("
        INSERT INTO log_aktivitas (
            id_pelaku,
            aksi,
            jenis_objek,
            id_objek,
            ringkasan,
            dibuat_pada
        ) VALUES (?, ?, 'reservasi', ?, ?, ?)
    ");
    $stmt->bind_param(
        'isiss',
        $idAdmin,
        $aksi,
        $idReservasi,
        $ringkasan,
        $waktu
    );
    $stmt->execute();
    $stmt->close();
}