<?php
declare(strict_types=1);

require_once __DIR__ . '/_fungsi.php';

pbWajibPost();

pbTransaksi($koneksi, function () use ($koneksi, $admin): string {
    $input = pbInput();

    $idPengajuan = $input['id_pengajuan'];
    $catatan = $input['catatan'];

    $data = pbKunci($koneksi, $idPengajuan);

    $reservasi = $data['reservasi'];
    $pengajuan = $data['pengajuan'];
    $pembayaran = $data['pembayaran'];

    $idReservasi = (int) $reservasi['id_reservasi'];
    $idAdmin = (int) $admin['id_pengguna'];

    if (
        !in_array(
            $reservasi['status_reservasi'],
            ['menunggu_persetujuan', 'confirmed'],
            true
        )
        || $reservasi['diambil_pada'] !== null
    ) {
        throw new DomainException(
            'Pesanan sudah diambil atau statusnya tidak lagi dapat dibatalkan.'
        );
    }

    $sekarang = new DateTimeImmutable();
    $dibuat = new DateTimeImmutable($reservasi['dibuat_pada']);
    $diajukan = new DateTimeImmutable($pengajuan['diajukan_pada']);

    $selisih = $diajukan->getTimestamp() - $dibuat->getTimestamp();

    if (
        $selisih < 0
        || $selisih > 1800
        || $diajukan > $sekarang
    ) {
        throw new DomainException(
            'Pengajuan tidak memenuhi batas maksimal 30 menit sejak pesanan dibuat.'
        );
    }

    if ($data['refund'] !== null) {
        throw new DomainException(
            'Pembayaran pesanan ini sudah memiliki refund. Refund tambahan tidak dibuat.'
        );
    }

    if (
        $pembayaran
        && $pembayaran['status_pembayaran'] !== 'berhasil'
    ) {
        throw new DomainException(
            'Status pembayaran perlu diperiksa sebelum pembatalan diterima.'
        );
    }

    $waktu = $sekarang->format('Y-m-d H:i:s');

    if ($catatan === '') {
        $catatan = 'Pengajuan pembatalan diterima.';
    }

    $stmt = $koneksi->prepare("
        UPDATE pengajuan_pembatalan
        SET
            status_pengajuan = 'approved',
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

    $stmt = $koneksi->prepare("
        UPDATE reservasi
        SET status_reservasi = 'cancelled'
        WHERE id_reservasi = ?
          AND status_reservasi IN ('menunggu_persetujuan', 'confirmed')
          AND diambil_pada IS NULL
    ");
    $stmt->bind_param('i', $idReservasi);
    $stmt->execute();

    if ($stmt->affected_rows !== 1) {
        throw new DomainException(
            'Status pesanan berubah sebelum pembatalan disimpan.'
        );
    }
    $stmt->close();

    /*
     * Lepaskan alokasi pesanan ini.
     * Kondisi fisik inventaris tidak diubah.
     */
    $stmt = $koneksi->prepare("
        UPDATE alokasi_unit
        SET dilepas_pada = ?
        WHERE id_reservasi = ?
          AND dilepas_pada IS NULL
    ");
    $stmt->bind_param('si', $waktu, $idReservasi);
    $stmt->execute();
    $stmt->close();

    $nominalRefund = null;

    if ($pembayaran) {
        $idPembayaran = (int) $pembayaran['id_pembayaran'];

        $catatanRefund =
            'Pembatalan penyewa. Pengajuan #' . $idPengajuan .
            '. Alasan penyewa: ' . $pengajuan['alasan_user'] .
            '. Keputusan: ' . $catatan;

        /*
         * Salin nominal langsung dari pembayaran agar nilainya tepat.
         */
        $stmt = $koneksi->prepare("
            INSERT INTO refund (
                id_pembayaran,
                sumber_refund,
                nominal,
                diproses_pada,
                diproses_oleh,
                catatan_administrasi
            )
            SELECT
                id_pembayaran,
                'pembatalan_user',
                nominal,
                ?,
                ?,
                ?
            FROM pembayaran
            WHERE id_pembayaran = ?
              AND status_pembayaran = 'berhasil'
        ");
        $stmt->bind_param(
            'sisi',
            $waktu,
            $idAdmin,
            $catatanRefund,
            $idPembayaran
        );
        $stmt->execute();

        if ($stmt->affected_rows !== 1) {
            throw new DomainException(
                'Refund tidak dapat dicatat karena data pembayaran berubah.'
            );
        }
        $stmt->close();

        $nominalRefund = $pembayaran['nominal'];
    }

    /*
     * Jika data lama memiliki pengajuan pending ganda,
     * tutup pengajuan lainnya setelah satu pembatalan diterima.
     */
    $catatanDuplikat =
        'Pengajuan ditutup karena pembatalan pesanan telah diterima ' .
        'melalui pengajuan #' . $idPengajuan . '.';

    $stmt = $koneksi->prepare("
        UPDATE pengajuan_pembatalan
        SET
            status_pengajuan = 'rejected',
            diproses_oleh = ?,
            diproses_pada = ?,
            catatan_staff = ?
        WHERE id_reservasi = ?
          AND id_pengajuan <> ?
          AND status_pengajuan = 'pending'
    ");
    $stmt->bind_param(
        'issii',
        $idAdmin,
        $waktu,
        $catatanDuplikat,
        $idReservasi,
        $idPengajuan
    );
    $stmt->execute();
    $jumlahDuplikat = $stmt->affected_rows;
    $stmt->close();

    pbLog(
        $koneksi,
        $idAdmin,
        $idReservasi,
        'terima_pembatalan',
        'Menerima pengajuan #' . $idPengajuan .
        ' untuk pesanan ' . $reservasi['kode_booking'] .
        '. Pengajuan duplikat ditutup: ' . $jumlahDuplikat . '.',
        $waktu
    );

    $pesan =
        'Pembatalan pesanan ' . $reservasi['kode_booking'] .
        ' diterima dan alokasi unit dilepas.';

    if ($nominalRefund !== null) {
        $pesan .= ' Refund penuh ' . pbRupiah($nominalRefund) .
            ' berhasil dicatat.';
    } else {
        $pesan .= ' Tidak ada refund karena belum ada pembayaran.';
    }

    return $pesan;
});