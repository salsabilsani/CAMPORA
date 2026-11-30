<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function pbQuery(
    mysqli $db,
    string $sql,
    string $tipe = '',
    array $parameter = []
): mysqli_stmt {
    $stmt = $db->prepare($sql);

    if ($tipe !== '') {
        $stmt->bind_param($tipe, ...$parameter);
    }

    $stmt->execute();

    return $stmt;
}

function pbRows(
    mysqli $db,
    string $sql,
    string $tipe = '',
    array $parameter = []
): array {
    $stmt = pbQuery($db, $sql, $tipe, $parameter);
    $hasil = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $hasil;
}

/*
 * Konteks staf hanya ditetapkan oleh file PHP staf.
 * Tidak dibaca dari parameter GET atau POST.
 */
$konteksStaf =
    defined('CAMPORA_PEMBATALAN_STAF')
    && CAMPORA_PEMBATALAN_STAF === true;

$idLogin = (int) ($_SESSION['pengguna']['id_pengguna'] ?? 0);

$akunAktif = pbRows(
    $koneksi,
    'SELECT id_pengguna
     FROM pengguna
     WHERE id_pengguna = ? AND aktif = 1',
    'i',
    [$idLogin]
);

if (!$akunAktif) {
    unset($_SESSION['pengguna'], $_SESSION['auth_token']);
    session_regenerate_id(true);

    header('Location: /campora/auth/login.php', true, 303);
    exit;
}

/*
 * Nama variabel $admin dipertahankan agar sesuai dengan
 * proses_terima.php dan proses_tolak.php yang sudah ada.
 * Nilainya selalu akun petugas yang sedang login.
 */
$admin = wajibRole(
    $koneksi,
    $konteksStaf ? ['staff'] : ['admin']
);

if (
    !isset($_SESSION['csrf_pembatalan'])
    || !is_string($_SESSION['csrf_pembatalan'])
    || $_SESSION['csrf_pembatalan'] === ''
) {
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

    return (new DateTimeImmutable($nilai))
        ->format('d/m/Y H:i \W\I\B');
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
        'diambil' => 'Sedang disewa',
        'pengembalian' => 'Proses pengembalian',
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

    $tokenForm = $_POST['csrf_token'] ?? null;
    $tokenSesi = $_SESSION['csrf_pembatalan'] ?? null;

    if (
        !is_string($tokenForm)
        || !is_string($tokenSesi)
        || $tokenSesi === ''
        || !hash_equals($tokenSesi, $tokenForm)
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
        throw new DomainException(
            'Format data pengajuan tidak valid.'
        );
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
        throw new DomainException(
            'Catatan keputusan terlalu panjang.'
        );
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
                    'CAMPORA rollback pembatalan: '
                    . $rollbackError->getMessage()
                );
            }
        }

        if ($e instanceof DomainException) {
            pbKembali('error', $e->getMessage());
        }

        error_log(
            'CAMPORA pembatalan: ' . $e->getMessage()
        );

        pbKembali(
            'error',
            'Keputusan belum dapat disimpan. '
            . 'Muat ulang halaman dan periksa status sebelum mencoba kembali.'
        );
    }

    pbKembali('berhasil', $pesan);
}

function pbKunci(mysqli $koneksi, int $idPengajuan): array
{
    /*
     * Pembacaan awal hanya untuk menemukan reservasi.
     * Pengajuan dibaca ulang dengan kunci setelah reservasi dikunci.
     */
    $hasil = pbRows(
        $koneksi,
        'SELECT id_reservasi
         FROM pengajuan_pembatalan
         WHERE id_pengajuan = ?',
        'i',
        [$idPengajuan]
    );

    $asal = $hasil[0] ?? null;

    if (!$asal) {
        throw new DomainException(
            'Pengajuan pembatalan tidak ditemukan.'
        );
    }

    $idReservasi = (int) $asal['id_reservasi'];

    $hasil = pbRows(
        $koneksi,
        "SELECT
            id_reservasi,
            kode_booking,
            nama_kontak,
            status_reservasi,
            dibuat_pada,
            diambil_pada
         FROM reservasi
         WHERE id_reservasi = ?
         FOR UPDATE",
        'i',
        [$idReservasi]
    );

    $reservasi = $hasil[0] ?? null;

    if (!$reservasi) {
        throw new DomainException('Pesanan tidak ditemukan.');
    }

    $daftarPengajuan = pbRows(
        $koneksi,
        "SELECT
            id_pengajuan,
            id_reservasi,
            alasan_user,
            diajukan_pada,
            status_pengajuan
         FROM pengajuan_pembatalan
         WHERE id_reservasi = ?
         ORDER BY id_pengajuan
         FOR UPDATE",
        'i',
        [$idReservasi]
    );

    $pengajuan = null;

    foreach ($daftarPengajuan as $baris) {
        if ((int) $baris['id_pengajuan'] === $idPengajuan) {
            $pengajuan = $baris;
        }
    }

    if (
        !$pengajuan
        || $pengajuan['status_pengajuan'] !== 'pending'
    ) {
        throw new DomainException(
            'Pengajuan sudah diproses atau tidak tersedia. '
            . 'Muat ulang halaman.'
        );
    }

    $hasil = pbRows(
        $koneksi,
        "SELECT id_pembayaran, nominal, status_pembayaran
         FROM pembayaran
         WHERE id_reservasi = ?
         FOR UPDATE",
        'i',
        [$idReservasi]
    );

    $pembayaran = $hasil[0] ?? null;
    $refund = null;

    if ($pembayaran) {
        $hasil = pbRows(
            $koneksi,
            "SELECT id_refund
             FROM refund
             WHERE id_pembayaran = ?
             FOR UPDATE",
            'i',
            [(int) $pembayaran['id_pembayaran']]
        );

        $refund = $hasil[0] ?? null;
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
    $stmt = pbQuery(
        $koneksi,
        "INSERT INTO log_aktivitas (
            id_pelaku,
            aksi,
            jenis_objek,
            id_objek,
            ringkasan,
            dibuat_pada
         ) VALUES (?, ?, 'reservasi', ?, ?, ?)",
        'isiss',
        [$idAdmin, $aksi, $idReservasi, $ringkasan, $waktu]
    );

    $stmt->close();
}