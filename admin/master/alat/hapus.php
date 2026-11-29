<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

$petugas = wajibRole($koneksi, ['admin', 'staff']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Buka Kelola alat dan gunakan tombol Hapus pada kartu alat.');
}

$tokenSesi = $_SESSION['token_hapus_alat'] ?? null;
$tokenForm = $_POST['token'] ?? null;

if (
    !is_string($tokenSesi) ||
    !is_string($tokenForm) ||
    !hash_equals($tokenSesi, $tokenForm)
) {
    http_response_code(403);
    exit('Form sudah kedaluwarsa. Muat ulang halaman Kelola alat.');
}

$idAlat = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);

if (!$idAlat) {
    http_response_code(400);
    exit('ID alat tidak valid.');
}

function kembaliKeDaftar(): void
{
    header('Location: index.php', true, 303);
    exit;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$dalamTransaksi = false;
$alat = null;

try {
    $koneksi->begin_transaction();
    $dalamTransaksi = true;

    $stmt = $koneksi->prepare(
        'SELECT id_alat, nama_alat, aktif, foto
         FROM alat
         WHERE id_alat = ?
         FOR UPDATE'
    );
    $stmt->bind_param('i', $idAlat);
    $stmt->execute();
    $alat = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$alat) {
        $koneksi->rollback();
        $_SESSION['error_status_alat'] = 'Alat sudah dihapus atau tidak ditemukan.';
        kembaliKeDaftar();
    }

    // Kunci unit sebelum memeriksa riwayat alokasinya.
    $stmt = $koneksi->prepare(
        'SELECT id_unit FROM unit_alat
         WHERE id_alat = ?
         ORDER BY id_unit
         FOR UPDATE'
    );
    $stmt->bind_param('i', $idAlat);
    $stmt->execute();
    $stmt->store_result();
    $stmt->close();

    // Kunci paket terkait agar pesanan paket dan penghapusan tidak saling mendahului.
    $stmt = $koneksi->prepare(
        'SELECT p.id_paket
         FROM detail_paket dp
         JOIN paket p ON p.id_paket = dp.id_paket
         WHERE dp.id_alat = ?
         ORDER BY p.id_paket
         FOR UPDATE'
    );
    $stmt->bind_param('i', $idAlat);
    $stmt->execute();
    $stmt->store_result();
    $stmt->close();

    // Cek pesanan langsung, riwayat unit fisik, dan pesanan paket terkait.
    $stmt = $koneksi->prepare(
        'SELECT
            EXISTS (
                SELECT 1 FROM detail_reservasi
                WHERE id_alat = ?
            )
            OR EXISTS (
                SELECT 1
                FROM alokasi_unit au
                JOIN unit_alat u ON u.id_unit = au.id_unit
                WHERE u.id_alat = ?
            )
            OR EXISTS (
                SELECT 1
                FROM detail_paket dp
                JOIN detail_reservasi dr ON dr.id_paket = dp.id_paket
                WHERE dp.id_alat = ?
            ) AS memiliki_transaksi'
    );
    $stmt->bind_param('iii', $idAlat, $idAlat, $idAlat);
    $stmt->execute();
    $riwayat = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ((int) $riwayat['memiliki_transaksi'] === 1) {
        $koneksi->rollback();

        $_SESSION['hapus_ditolak'] = [
            'id'    => $idAlat,
            'nama'  => $alat['nama_alat'],
            'aktif' => (int) $alat['aktif'] === 1,
        ];

        kembaliKeDaftar();
    }

    $stmt = $koneksi->prepare('DELETE FROM detail_paket WHERE id_alat = ?');
    $stmt->bind_param('i', $idAlat);
    $stmt->execute();
    $stmt->close();

    $stmt = $koneksi->prepare('DELETE FROM unit_alat WHERE id_alat = ?');
    $stmt->bind_param('i', $idAlat);
    $stmt->execute();
    $jumlahUnit = $stmt->affected_rows;
    $stmt->close();

    $stmt = $koneksi->prepare('DELETE FROM alat WHERE id_alat = ?');
    $stmt->bind_param('i', $idAlat);
    $stmt->execute();
    $stmt->close();

    $idPelaku = (int) $petugas['id_pengguna'];
    $ringkasan = sprintf(
        'Menghapus %s beserta %d unit fisik.',
        $alat['nama_alat'],
        $jumlahUnit
    );

    $stmt = $koneksi->prepare(
        "INSERT INTO log_aktivitas
            (id_pelaku, aksi, jenis_objek, id_objek, ringkasan)
         VALUES (?, 'hapus_alat', 'alat', ?, ?)"
    );
    $stmt->bind_param('iis', $idPelaku, $idAlat, $ringkasan);
    $stmt->execute();
    $stmt->close();

    $koneksi->commit();
    $dalamTransaksi = false;
} catch (Throwable $error) {
    if ($dalamTransaksi) {
        $koneksi->rollback();
    }

    error_log('CAMPORA hapus alat: ' . $error->getMessage());
    $_SESSION['error_status_alat'] =
        'Penghapusan gagal diproses. Muat ulang daftar alat dan coba kembali.';
    kembaliKeDaftar();
}

// Bersihkan foto buatan CAMPORA setelah database berhasil menyimpan penghapusan.
$namaFoto = (string) $alat['foto'];

if (preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/D', $namaFoto)) {
    try {
        $stmt = $koneksi->prepare('SELECT id_alat FROM alat WHERE foto = ? LIMIT 1');
        $stmt->bind_param('s', $namaFoto);
        $stmt->execute();
        $masihDipakai = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $lokasi = $root . '/assets/imag/alat/' . $namaFoto;
        if (!$masihDipakai && is_file($lokasi) && !@unlink($lokasi)) {
            error_log('CAMPORA gagal membersihkan foto: ' . $namaFoto);
        }
    } catch (mysqli_sql_exception $error) {
        error_log('CAMPORA cek foto: ' . $error->getMessage());
    }
}

$_SESSION['pesan_alat'] = $alat['nama_alat'] . ' berhasil dihapus.';
kembaliKeDaftar();