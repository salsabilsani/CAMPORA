<?php
declare(strict_types=1);

require_once __DIR__ . '/_fungsi.php';

pbWajibPost();

pbTransaksi($koneksi, function () use ($koneksi, $admin): string {
    $idRefundInput = $_POST['id_refund'] ?? null;
    $statusBaru = $_POST['status_refund'] ?? null;
    $catatan = $_POST['catatan'] ?? '';

    if (!is_string($idRefundInput)) {
        throw new DomainException('ID refund tidak valid.');
    }

    $idRefund = filter_var(
        $idRefundInput,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($idRefund === false) {
        throw new DomainException('ID refund tidak valid.');
    }

    if (
        !is_string($statusBaru)
        || !in_array($statusBaru, ['berhasil', 'ditolak'], true)
    ) {
        throw new DomainException('Status refund tidak valid.');
    }

    if (!is_string($catatan)) {
        throw new DomainException('Catatan refund tidak valid.');
    }

    $catatan = trim($catatan);

    if (strlen($catatan) > 1000) {
        throw new DomainException('Catatan refund terlalu panjang.');
    }

    $idAdmin = (int) $admin['id_pengguna'];

    /*
     * Kunci refund agar tidak diproses bersamaan
     * oleh dua permintaan admin.
     */
    $data = pbRows(
        $koneksi,
        "SELECT
            f.id_refund,
            f.status_refund,
            f.catatan_administrasi,
            p.id_reservasi,
            r.kode_booking
         FROM refund AS f
         INNER JOIN pembayaran AS p
            ON p.id_pembayaran = f.id_pembayaran
         INNER JOIN reservasi AS r
            ON r.id_reservasi = p.id_reservasi
         WHERE f.id_refund = ?
         FOR UPDATE",
        'i',
        [$idRefund]
    );

    $refund = $data[0] ?? null;

    if (!$refund) {
        throw new DomainException('Data refund tidak ditemukan.');
    }

    if ($refund['status_refund'] !== 'diproses') {
        throw new DomainException(
            'Refund ini sudah memiliki status final dan tidak dapat diubah.'
        );
    }

    $waktu = (new DateTimeImmutable())
        ->format('Y-m-d H:i:s');

    $catatanLama = trim(
        (string) ($refund['catatan_administrasi'] ?? '')
    );

    if ($catatan !== '') {
        $catatanBaru = $catatanLama === ''
            ? 'Catatan perubahan status: ' . $catatan
            : $catatanLama . "\n\nCatatan perubahan status: " . $catatan;
    } else {
        $catatanBaru = $catatanLama;
    }

    $stmt = $koneksi->prepare("
        UPDATE refund
        SET
            status_refund = ?,
            catatan_administrasi = ?
        WHERE id_refund = ?
          AND status_refund = 'diproses'
    ");

    $stmt->bind_param(
        'ssi',
        $statusBaru,
        $catatanBaru,
        $idRefund
    );

    $stmt->execute();

    if ($stmt->affected_rows !== 1) {
        throw new DomainException(
            'Status refund berubah sebelum data disimpan.'
        );
    }

    $stmt->close();

    pbLog(
        $koneksi,
        $idAdmin,
        (int) $refund['id_reservasi'],
        'ubah_status_refund',
        'Mengubah status refund #' . $idRefund .
        ' untuk pesanan ' . $refund['kode_booking'] .
        ' menjadi ' . $statusBaru . '.',
        $waktu
    );

    return
        'Status refund pesanan ' . $refund['kode_booking'] .
        ' berhasil diubah menjadi ' .
        pbLabelRefund($statusBaru) . '.';
});
