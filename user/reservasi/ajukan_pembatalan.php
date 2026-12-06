<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/akses.php';

/* =========================
   CEK ROLE USER
========================= */

$user = wajibRole($koneksi, ['user']);
$idPengguna = (int) $user['id_pengguna'];

/* =========================
   HELPER REDIRECT
========================= */

function redirectReservasi(string $status): never
{
    header(
        'Location: index.php?pengajuan=' . urlencode($status)
    );
    exit;
}

/* =========================
   HANYA BOLEH POST
========================= */

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirectReservasi('metode_tidak_valid');
}

/* =========================
   AMBIL ID RESERVASI
========================= */

$idReservasi = filter_input(
    INPUT_POST,
    'id_reservasi',
    FILTER_VALIDATE_INT
);

if (!$idReservasi || $idReservasi <= 0) {
    redirectReservasi('reservasi_tidak_valid');
}

/* =========================
   MULAI TRANSAKSI
========================= */

try {
    $koneksi->begin_transaction();

    /* =========================
       CEK RESERVASI MILIK USER
    ========================= */

    $stmt = $koneksi->prepare(
        'SELECT
            id_reservasi,
            status_reservasi,
            dibuat_pada
         FROM reservasi
         WHERE id_reservasi = ?
           AND id_pengguna = ?
         LIMIT 1
         FOR UPDATE'
    );

    $stmt->bind_param(
        'ii',
        $idReservasi,
        $idPengguna
    );

    $stmt->execute();

    $dataReservasi = $stmt
        ->get_result()
        ->fetch_assoc();

    $stmt->close();

    if (!$dataReservasi) {
        $koneksi->rollback();
        redirectReservasi('reservasi_tidak_ditemukan');
    }

    /* =========================
       CEK STATUS RESERVASI
    ========================= */

    $statusReservasi = (string) (
        $dataReservasi['status_reservasi'] ?? ''
    );

    if ($statusReservasi !== 'menunggu_persetujuan') {
        $koneksi->rollback();
        redirectReservasi('status_tidak_bisa_dibatalkan');
    }

    /* =========================
       CEK BATAS 30 MENIT
    ========================= */

    $waktuDibuat = strtotime(
        (string) $dataReservasi['dibuat_pada']
    );

    if (!$waktuDibuat) {
        $koneksi->rollback();
        redirectReservasi('waktu_reservasi_tidak_valid');
    }

    $batasWaktu = $waktuDibuat + (30 * 60);

    if (time() > $batasWaktu) {
        $koneksi->rollback();
        redirectReservasi('batas_waktu_habis');
    }

    /* =========================
       CEK PENGAJUAN SEBELUMNYA
    ========================= */

    $stmtCek = $koneksi->prepare(
        'SELECT id_pengajuan
         FROM pengajuan_pembatalan
         WHERE id_reservasi = ?
           AND status_pengajuan IN ("pending", "approved")
         LIMIT 1'
    );

    $stmtCek->bind_param(
        'i',
        $idReservasi
    );

    $stmtCek->execute();

    $pengajuanAktif = $stmtCek
        ->get_result()
        ->fetch_assoc();

    $stmtCek->close();

    if ($pengajuanAktif) {
        $koneksi->rollback();
        redirectReservasi('pengajuan_sudah_ada');
    }

    /* =========================
       SIMPAN PENGAJUAN
    ========================= */

    $alasanUser = 'Pengguna mengajukan pembatalan reservasi.';

    $statusPengajuan = 'pending';

    $stmtInsert = $koneksi->prepare(
        'INSERT INTO pengajuan_pembatalan (
            id_reservasi,
            alasan_user,
            diajukan_pada,
            status_pengajuan
         )
         VALUES (?, ?, NOW(), ?)'
    );

    $stmtInsert->bind_param(
        'iss',
        $idReservasi,
        $alasanUser,
        $statusPengajuan
    );

    $stmtInsert->execute();
    $stmtInsert->close();

    /* =========================
       SELESAIKAN TRANSAKSI
    ========================= */

    $koneksi->commit();

    redirectReservasi('berhasil');

} catch (Throwable $e) {

    if ($koneksi->errno === 0) {
        // Tidak ada error koneksi yang perlu ditangani di sini.
    }

    try {
        $koneksi->rollback();
    } catch (Throwable $rollbackError) {
        // Abaikan jika transaksi sudah selesai.
    }

    error_log(
        'Gagal mengajukan pembatalan reservasi: '
        . $e->getMessage()
    );

    redirectReservasi('gagal');
}