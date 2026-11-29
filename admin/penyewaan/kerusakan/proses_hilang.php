<?php
declare(strict_types=1);

require_once __DIR__ . '/_fungsi.php';

kmWajibPost();

kmJalankan($koneksi, function () use ($koneksi, $admin): string {
    $idDetail = kmPostId('id_detail_kembali');
    $alasan = kmPostTeks('alasan');
    $konfirmasi = kmPostTeks('konfirmasi', 10);

    if ($alasan === '') {
        throw new DomainException('Keterangan kehilangan wajib diisi.');
    }

    if ($konfirmasi !== '1') {
        throw new DomainException(
            'Konfirmasi kehilangan dengan penyewa harus dicentang.'
        );
    }

    /*
     * Temukan pesanan, kemudian kunci seluruh konteksnya.
     */
    $stmt = $koneksi->prepare("
        SELECT id_reservasi
        FROM detail_pengembalian
        WHERE id_detail_kembali = ?
    ");
    $stmt->bind_param('i', $idDetail);
    $stmt->execute();
    $asal = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$asal) {
        throw new DomainException('Data unit pengembalian tidak ditemukan.');
    }

    $idReservasi = (int) $asal['id_reservasi'];
    $data = kmKunciPesanan($koneksi, $idReservasi);

    $detail = $data['detail'][$idDetail] ?? null;

    if (!$detail) {
        throw new DomainException('Unit tidak sesuai dengan pesanan.');
    }

    if (
        $data['pengembalian']['status_pengembalian'] !== 'terbuka'
        || $data['pengembalian']['waktu_akhir_denda'] !== null
    ) {
        throw new DomainException(
            'Penerimaan pesanan ini sudah ditutup.'
        );
    }

    if (
        $detail['status_penerimaan'] !== 'belum_kembali'
        || $detail['diterima_pada'] !== null
        || $detail['hasil_pemeriksaan'] !== null
    ) {
        throw new DomainException(
            'Unit sudah diproses. Muat ulang halaman sebelum melanjutkan.'
        );
    }

    foreach ($data['kasus'] as $kasus) {
        if ((int) $kasus['id_detail_kembali'] === $idDetail) {
            throw new DomainException(
                'Unit ini sudah memiliki catatan kerusakan atau kehilangan.'
            );
        }
    }

    $idAlokasi = (int) $detail['id_alokasi'];
    $alokasi = $data['alokasi'][$idAlokasi];

    if (
        $alokasi['status_fisik'] !== 'disewa'
        || $alokasi['dilepas_pada'] !== null
    ) {
        throw new DomainException(
            'Unit tidak lagi tercatat sedang disewa pada pesanan ini.'
        );
    }

    $idUnit = (int) $alokasi['id_unit'];
    $idAdmin = (int) $admin['id_pengguna'];
    $idPengembalian = (int) $data['pengembalian']['id_pengembalian'];

    $sekarang = new DateTimeImmutable();
    $waktu = $sekarang->format('Y-m-d H:i:s');

    $catatan =
        '[Konfirmasi kehilangan ' .
        $sekarang->format('d/m/Y H:i') .
        ' WIB oleh ' . $admin['nama'] . '] ' .
        $alasan;

    /*
     * Kolom pemeriksa menyimpan admin yang memverifikasi kehilangan.
     * Unit hilang tidak diberi waktu penerimaan fisik.
     */
    $stmt = $koneksi->prepare("
        UPDATE detail_pengembalian
        SET
            status_penerimaan = 'hilang',
            hasil_pemeriksaan = 'hilang',
            hilang_dikonfirmasi_pada = ?,
            diperiksa_pada = ?,
            diperiksa_oleh = ?,
            catatan = CONCAT_WS(CHAR(10), NULLIF(catatan, ''), ?)
        WHERE id_detail_kembali = ?
          AND id_reservasi = ?
          AND status_penerimaan = 'belum_kembali'
          AND hasil_pemeriksaan IS NULL
    ");
    $stmt->bind_param(
        'ssisii',
        $waktu,
        $waktu,
        $idAdmin,
        $catatan,
        $idDetail,
        $idReservasi
    );
    $stmt->execute();

    if ($stmt->affected_rows !== 1) {
        throw new DomainException('Status penerimaan unit berubah.');
    }
    $stmt->close();

    $stmt = $koneksi->prepare("
        UPDATE unit_alat
        SET
            status_fisik = 'hilang',
            dinonaktifkan_pada = COALESCE(dinonaktifkan_pada, ?),
            catatan_kondisi = ?
        WHERE id_unit = ? AND status_fisik = 'disewa'
    ");
    $stmt->bind_param('ssi', $waktu, $catatan, $idUnit);
    $stmt->execute();

    if ($stmt->affected_rows !== 1) {
        throw new DomainException('Kondisi unit berubah saat penyimpanan.');
    }
    $stmt->close();

    $stmt = $koneksi->prepare("
        UPDATE alokasi_unit
        SET dilepas_pada = ?
        WHERE id_alokasi = ?
          AND id_reservasi = ?
          AND dilepas_pada IS NULL
    ");
    $stmt->bind_param('sii', $waktu, $idAlokasi, $idReservasi);
    $stmt->execute();

    if ($stmt->affected_rows !== 1) {
        throw new DomainException('Alokasi unit sudah berubah.');
    }
    $stmt->close();

    $stmt = $koneksi->prepare("
        INSERT INTO penggantian (
            id_detail_kembali,
            jenis_masalah,
            status_penggantian,
            catatan_admin
        ) VALUES (?, 'hilang', 'belum_selesai', ?)
    ");
    $stmt->bind_param('is', $idDetail, $catatan);
    $stmt->execute();
    $stmt->close();

    kmSinkronkan(
        $koneksi,
        $idReservasi,
        $idPengembalian,
        $data['reservasi']['batas_kembali']
    );

    kmLog(
        $koneksi,
        $idAdmin,
        'konfirmasi_hilang',
        $idReservasi,
        'Konfirmasi kehilangan unit ' . $alokasi['kode_unit'] .
        ' pada pesanan ' . $data['reservasi']['kode_booking'] . '.'
    );

    return 'Unit ' . $alokasi['kode_unit'] .
        ' telah dikonfirmasi hilang dan dinonaktifkan. ' .
        'Kasus kehilangan masuk ke tab Belum selesai.';
});