<?php
declare(strict_types=1);

require_once __DIR__ . '/_fungsi.php';

pbWajibPost();

pbTransaksi($koneksi, function () use ($koneksi, $admin): string {
    $input = pbInput();

    $idPengajuan = $input['id_pengajuan'];
    $catatan = $input['catatan'];

    if ($catatan === '') {
        throw new DomainException(
            'Alasan penolakan pengajuan wajib diisi.'
        );
    }

    $data = pbKunci($koneksi, $idPengajuan);

    $reservasi = $data['reservasi'];
    $idReservasi = (int) $reservasi['id_reservasi'];
    $idAdmin = (int) $admin['id_pengguna'];

    $waktu = (new DateTimeImmutable())->format('Y-m-d H:i:s');

    $stmt = $koneksi->prepare("
        UPDATE pengajuan_pembatalan
        SET
            status_pengajuan = 'rejected',
            diproses_oleh = ?,
            diproses_pada = ?,
            catatan_staff = ?
        WHERE id_pengajuan = ?
          AND id_reservasi = ?
          AND status_pengajuan = 'pending'
    ");
    $stmt->bind_param(
        'issii',
        $idAdmin,
        $waktu,
        $catatan,
        $idPengajuan,
        $idReservasi
    );
    $stmt->execute();

    if ($stmt->affected_rows !== 1) {
        throw new DomainException(
            'Pengajuan sudah diproses oleh permintaan lain.'
        );
    }
    $stmt->close();

    pbLog(
        $koneksi,
        $idAdmin,
        $idReservasi,
        'tolak_pembatalan',
        'Menolak pengajuan pembatalan #' . $idPengajuan .
        ' untuk pesanan ' . $reservasi['kode_booking'] . '.',
        $waktu
    );

    return
        'Pengajuan pembatalan ' . $reservasi['kode_booking'] .
        ' ditolak. Status pesanan tetap ' .
        pbLabelStatus($reservasi['status_reservasi']) . '.';
});