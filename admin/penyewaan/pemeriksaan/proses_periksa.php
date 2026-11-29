<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

$admin = wajibRole($koneksi, ['admin']);
$idAdmin = (int) $admin['id_pengguna'];

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$kembali = static function (
    string $jenis,
    string $pesan
): void {
    $kunci = $jenis === 'berhasil'
        ? 'pemeriksaan_berhasil'
        : 'pemeriksaan_error';

    $_SESSION[$kunci] = $pesan;

    header('Location: index.php', true, 303);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php', true, 303);
    exit;
}

/*
 * Validasi token dan format permintaan.
 */
$token = $_POST['csrf_token'] ?? null;
$tokenSesi = $_SESSION['csrf_pemeriksaan'] ?? null;

if (
    !is_string($token)
    || !is_string($tokenSesi)
    || $token === ''
    || $tokenSesi === ''
    || !hash_equals($tokenSesi, $token)
) {
    $kembali(
        'error',
        'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.'
    );
}

$kodeBooking = $_POST['kode_booking'] ?? null;
$inputUnit = $_POST['unit'] ?? null;

if (
    !is_string($kodeBooking)
    || !is_array($inputUnit)
) {
    $kembali('error', 'Format data pemeriksaan tidak valid.');
}

$kodeBooking = trim($kodeBooking);

if ($kodeBooking === '' || strlen($kodeBooking) > 40) {
    $kembali('error', 'Kode pesanan tidak valid.');
}

$pilihan = [];

foreach ($inputUnit as $idDetail => $input) {
    $idTeks = (string) $idDetail;

    if (
        !ctype_digit($idTeks)
        || (int) $idDetail < 1
        || !is_array($input)
    ) {
        $kembali('error', 'Daftar unit pemeriksaan tidak valid.');
    }

    $hasil = $input['hasil'] ?? null;
    $catatan = $input['catatan'] ?? '';

    if (!is_string($hasil) || !is_string($catatan)) {
        $kembali('error', 'Format hasil atau catatan tidak valid.');
    }

    $hasil = trim($hasil);
    $catatan = trim($catatan);

    if ($hasil === '') {
        if ($catatan !== '') {
            $kembali(
                'error',
                'Pilih hasil pemeriksaan untuk setiap unit yang diberi catatan.'
            );
        }

        continue;
    }

    if (!in_array($hasil, ['layak', 'rusak'], true)) {
        $kembali('error', 'Hasil pemeriksaan tidak dikenali.');
    }

    if ($hasil === 'rusak' && $catatan === '') {
        $kembali(
            'error',
            'Catatan kerusakan wajib diisi untuk hasil Rusak.'
        );
    }

    if (strlen($catatan) > 4000) {
        $kembali('error', 'Catatan pemeriksaan terlalu panjang.');
    }

    $id = (int) $idDetail;

    if (isset($pilihan[$id])) {
        $kembali('error', 'Ada unit pemeriksaan yang dikirim berulang.');
    }

    $pilihan[$id] = [
        'hasil' => $hasil,
        'catatan' => $catatan,
    ];
}

if ($pilihan === []) {
    $kembali(
        'error',
        'Pilih hasil pemeriksaan untuk minimal satu unit.'
    );
}

$transaksiAktif = false;

try {
    $koneksi->begin_transaction();
    $transaksiAktif = true;

    /*
     * Kunci pesanan terlebih dahulu.
     */
    $stmt = $koneksi->prepare("
        SELECT
            id_reservasi,
            status_reservasi,
            batas_kembali
        FROM reservasi
        WHERE kode_booking = ?
        LIMIT 1
        FOR UPDATE
    ");

    $stmt->bind_param('s', $kodeBooking);
    $stmt->execute();
    $pesanan = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$pesanan) {
        throw new DomainException('Pesanan tidak ditemukan.');
    }

    if ($pesanan['status_reservasi'] !== 'pengembalian') {
        throw new DomainException(
            'Pesanan ini tidak sedang dalam proses pengembalian.'
        );
    }

    $idReservasi = (int) $pesanan['id_reservasi'];

    $stmt = $koneksi->prepare("
        SELECT
            id_pengembalian,
            status_pengembalian,
            waktu_akhir_denda,
            total_denda
        FROM pengembalian
        WHERE id_reservasi = ?
        LIMIT 1
        FOR UPDATE
    ");

    $stmt->bind_param('i', $idReservasi);
    $stmt->execute();
    $pengembalian = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$pengembalian) {
        throw new DomainException(
            'Data penerimaan alat belum tersedia.'
        );
    }

    if (
        !in_array(
            $pengembalian['status_pengembalian'],
            ['terbuka', 'menunggu_pemeriksaan'],
            true
        )
    ) {
        throw new DomainException(
            'Pemeriksaan pesanan ini sudah selesai.'
        );
    }

    $idPengembalian = (int) $pengembalian['id_pengembalian'];

    /*
     * Kunci alokasi serta unit dalam urutan yang sama
     * dengan proses penerimaan.
     */
    $stmt = $koneksi->prepare("
        SELECT
            au.id_alokasi,
            au.id_unit,
            au.dilepas_pada,
            u.kode_unit,
            u.status_fisik,
            u.dinonaktifkan_pada
        FROM alokasi_unit AS au
        INNER JOIN unit_alat AS u
            ON u.id_unit = au.id_unit
        WHERE au.id_reservasi = ?
        ORDER BY au.id_unit
        FOR UPDATE
    ");

    $stmt->bind_param('i', $idReservasi);
    $stmt->execute();
    $daftarAlokasi = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $alokasiPerId = [];

    foreach ($daftarAlokasi as $alokasi) {
        $alokasiPerId[(int) $alokasi['id_alokasi']] = $alokasi;
    }

    $stmt = $koneksi->prepare("
        SELECT
            id_detail_kembali,
            id_alokasi,
            status_penerimaan,
            diterima_pada,
            hasil_pemeriksaan,
            hilang_dikonfirmasi_pada
        FROM detail_pengembalian
        WHERE id_pengembalian = ?
          AND id_reservasi = ?
        ORDER BY id_detail_kembali
        FOR UPDATE
    ");

    $stmt->bind_param('ii', $idPengembalian, $idReservasi);
    $stmt->execute();
    $daftarDetail = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    if (
        $daftarDetail === []
        || count($daftarDetail) !== count($daftarAlokasi)
    ) {
        throw new DomainException(
            'Rincian pengembalian tidak sesuai dengan alokasi unit.'
        );
    }

    $detailPerId = [];

    foreach ($daftarDetail as $detail) {
        $idAlokasi = (int) $detail['id_alokasi'];

        if (!isset($alokasiPerId[$idAlokasi])) {
            throw new DomainException(
                'Ditemukan detail pengembalian di luar alokasi pesanan.'
            );
        }

        $detailPerId[(int) $detail['id_detail_kembali']] = $detail;
    }

    $sekarang = new DateTimeImmutable();
    $waktu = $sekarang->format('Y-m-d H:i:s');

    /*
     * Pemeriksaan merupakan pekerjaan internal.
     * Tidak dibatasi jam layanan serah terima.
     */
    foreach ($pilihan as $idDetail => $input) {
        if (!isset($detailPerId[$idDetail])) {
            throw new DomainException(
                'Ada unit pemeriksaan yang bukan bagian dari pesanan ini.'
            );
        }

        $detail = $detailPerId[$idDetail];
        $alokasi = $alokasiPerId[(int) $detail['id_alokasi']];

        if ($detail['status_penerimaan'] !== 'diterima') {
            throw new DomainException(
                'Unit ' . $alokasi['kode_unit'] .
                ' belum tercatat diterima.'
            );
        }

        if ($detail['hasil_pemeriksaan'] !== null) {
            throw new DomainException(
                'Unit ' . $alokasi['kode_unit'] .
                ' sudah diperiksa. Muat ulang halaman.'
            );
        }

        if (
            $alokasi['status_fisik'] !== 'menunggu_pemeriksaan'
            || $alokasi['dilepas_pada'] !== null
        ) {
            throw new DomainException(
                'Status unit ' . $alokasi['kode_unit'] .
                ' tidak sesuai untuk pemeriksaan.'
            );
        }

        if (
            $detail['diterima_pada'] === null
            || (new DateTimeImmutable($detail['diterima_pada']))
                ->getTimestamp() > $sekarang->getTimestamp()
        ) {
            throw new DomainException(
                'Waktu penerimaan unit tidak valid.'
            );
        }
    }

    /*
     * Siapkan seluruh perubahan pemeriksaan.
     */
    $stmtDetail = $koneksi->prepare("
        UPDATE detail_pengembalian
        SET
            hasil_pemeriksaan = ?,
            diperiksa_pada = ?,
            diperiksa_oleh = ?,
            catatan = CONCAT_WS(
                CHAR(10),
                NULLIF(catatan, ''),
                ?
            )
        WHERE id_detail_kembali = ?
          AND id_pengembalian = ?
          AND id_reservasi = ?
          AND status_penerimaan = 'diterima'
          AND hasil_pemeriksaan IS NULL
    ");

    $stmtUnit = $koneksi->prepare("
        UPDATE unit_alat
        SET
            status_fisik = ?,
            catatan_kondisi = ?,
            dinonaktifkan_pada = CASE
                WHEN ? = 'rusak'
                    THEN COALESCE(dinonaktifkan_pada, ?)
                ELSE dinonaktifkan_pada
            END
        WHERE id_unit = ?
          AND status_fisik = 'menunggu_pemeriksaan'
    ");

    $stmtAlokasi = $koneksi->prepare("
        UPDATE alokasi_unit
        SET dilepas_pada = ?
        WHERE id_alokasi = ?
          AND id_reservasi = ?
          AND dilepas_pada IS NULL
    ");

    $stmtKerusakan = $koneksi->prepare("
        INSERT INTO penggantian (
            id_detail_kembali,
            jenis_masalah,
            status_penggantian,
            catatan_admin
        ) VALUES (
            ?,
            'rusak',
            'belum_selesai',
            ?
        )
    ");

    $jumlahLayak = 0;
    $jumlahRusak = 0;
    $jumlahLayakNonaktif = 0;

    foreach ($pilihan as $idDetail => $input) {
        $detail = $detailPerId[$idDetail];

        $idAlokasi = (int) $detail['id_alokasi'];
        $alokasi = $alokasiPerId[$idAlokasi];
        $idUnit = (int) $alokasi['id_unit'];

        $hasil = $input['hasil'];
        $catatan = $input['catatan'];

        $catatanPemeriksaan =
            '[Pemeriksaan ' .
            $sekarang->format('d/m/Y H:i') .
            ' WIB] ' .
            ucfirst($hasil) .
            ($catatan !== '' ? ': ' . $catatan : '');

        $stmtDetail->bind_param(
            'ssisiii',
            $hasil,
            $waktu,
            $idAdmin,
            $catatanPemeriksaan,
            $idDetail,
            $idPengembalian,
            $idReservasi
        );

        $stmtDetail->execute();

        if ($stmtDetail->affected_rows !== 1) {
            throw new DomainException(
                'Hasil pemeriksaan unit berubah saat penyimpanan.'
            );
        }

        $stmtUnit->bind_param(
            'ssssi',
            $hasil,
            $catatanPemeriksaan,
            $hasil,
            $waktu,
            $idUnit
        );

        $stmtUnit->execute();

        if ($stmtUnit->affected_rows !== 1) {
            throw new DomainException(
                'Kondisi unit berubah saat penyimpanan pemeriksaan.'
            );
        }

        $stmtAlokasi->bind_param(
            'sii',
            $waktu,
            $idAlokasi,
            $idReservasi
        );

        $stmtAlokasi->execute();

        if ($stmtAlokasi->affected_rows !== 1) {
            throw new DomainException(
                'Alokasi unit sudah berubah. Muat ulang halaman.'
            );
        }

        if ($hasil === 'rusak') {
            $stmtKerusakan->bind_param(
                'is',
                $idDetail,
                $catatanPemeriksaan
            );

            $stmtKerusakan->execute();
            $jumlahRusak++;
        } else {
            $jumlahLayak++;

            if ($alokasi['dinonaktifkan_pada'] !== null) {
                $jumlahLayakNonaktif++;
            }
        }

        $detailPerId[$idDetail]['hasil_pemeriksaan'] = $hasil;
    }

    $stmtDetail->close();
    $stmtUnit->close();
    $stmtAlokasi->close();
    $stmtKerusakan->close();

    /*
     * Periksa progres seluruh pesanan.
     * Unit hilang harus sudah memiliki waktu konfirmasi.
     */
    $jumlahBelumKembali = 0;
    $jumlahBelumDiperiksa = 0;
    $waktuPenuntasanTerakhir = null;

    foreach ($detailPerId as $detail) {
        $statusPenerimaan = $detail['status_penerimaan'];

        if ($statusPenerimaan === 'belum_kembali') {
            $jumlahBelumKembali++;
            continue;
        }

        if ($statusPenerimaan === 'diterima') {
            if ($detail['diterima_pada'] === null) {
                throw new DomainException(
                    'Ada unit diterima yang belum memiliki waktu penerimaan.'
                );
            }

            if ($detail['hasil_pemeriksaan'] === null) {
                $jumlahBelumDiperiksa++;
            } elseif (
                !in_array(
                    $detail['hasil_pemeriksaan'],
                    ['layak', 'rusak'],
                    true
                )
            ) {
                throw new DomainException(
                    'Hasil pemeriksaan unit diterima tidak valid.'
                );
            }

            $waktuTerminal = new DateTimeImmutable(
                $detail['diterima_pada']
            );
        } elseif ($statusPenerimaan === 'hilang') {
            if ($detail['hilang_dikonfirmasi_pada'] === null) {
                throw new DomainException(
                    'Ada unit hilang yang belum memiliki waktu konfirmasi.'
                );
            }

            $waktuTerminal = new DateTimeImmutable(
                $detail['hilang_dikonfirmasi_pada']
            );
        } else {
            throw new DomainException(
                'Status penerimaan unit tidak dikenali.'
            );
        }

        if ($waktuTerminal->getTimestamp() > $sekarang->getTimestamp()) {
            throw new DomainException(
                'Waktu penerimaan atau konfirmasi kehilangan tidak valid.'
            );
        }

        if (
            $waktuPenuntasanTerakhir === null
            || $waktuTerminal > $waktuPenuntasanTerakhir
        ) {
            $waktuPenuntasanTerakhir = $waktuTerminal;
        }
    }

    $waktuAkhirDenda = $pengembalian['waktu_akhir_denda'];
    $totalDenda = (int) $pengembalian['total_denda'];

    if ($jumlahBelumKembali > 0) {
        if ($waktuAkhirDenda !== null) {
            throw new DomainException(
                'Penghitungan denda sudah ditutup padahal masih ada unit belum kembali.'
            );
        }

        $statusPengembalian = 'terbuka';
    } else {
        if ($waktuPenuntasanTerakhir === null) {
            throw new DomainException(
                'Waktu penyelesaian penerimaan unit tidak ditemukan.'
            );
        }

        /*
         * Denda berhenti pada penerimaan terakhir atau konfirmasi hilang
         * terakhir, bukan pada waktu pemeriksaan.
         */
        $waktuAkhirDenda = $waktuPenuntasanTerakhir
            ->format('Y-m-d H:i:s');

        $batasKembali = new DateTimeImmutable(
            $pesanan['batas_kembali']
        );

        $detikTerlambat = max(
            0,
            $waktuPenuntasanTerakhir->getTimestamp()
                - $batasKembali->getTimestamp()
        );

        $hariDenda = $detikTerlambat === 0
            ? 0
            : intdiv($detikTerlambat + 86399, 86400);

        $totalDenda = $hariDenda * 20000;

        $statusPengembalian = $jumlahBelumDiperiksa > 0
            ? 'menunggu_pemeriksaan'
            : 'selesai';
    }

    /*
     * Periksa apakah masih ada penanganan kerusakan/kehilangan terbuka.
     */
    $stmt = $koneksi->prepare("
        SELECT
            g.id_penggantian,
            g.status_penggantian
        FROM penggantian AS g
        INNER JOIN detail_pengembalian AS d
            ON d.id_detail_kembali = g.id_detail_kembali
        WHERE d.id_reservasi = ?
          AND d.id_pengembalian = ?
        ORDER BY g.id_penggantian
        FOR UPDATE
    ");

    $stmt->bind_param('ii', $idReservasi, $idPengembalian);
    $stmt->execute();
    $daftarPenggantian = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $jumlahKasusTerbuka = 0;

    foreach ($daftarPenggantian as $penggantian) {
        if ($penggantian['status_penggantian'] !== 'selesai') {
            $jumlahKasusTerbuka++;
        }
    }

    $pesananSelesai =
        $jumlahBelumKembali === 0
        && $jumlahBelumDiperiksa === 0
        && $jumlahKasusTerbuka === 0;

    $statusReservasi = $pesananSelesai
        ? 'selesai'
        : 'pengembalian';

    $stmt = $koneksi->prepare("
        UPDATE pengembalian
        SET
            status_pengembalian = ?,
            waktu_akhir_denda = ?,
            total_denda = ?
        WHERE id_pengembalian = ?
          AND id_reservasi = ?
    ");

    $stmt->bind_param(
        'ssiii',
        $statusPengembalian,
        $waktuAkhirDenda,
        $totalDenda,
        $idPengembalian,
        $idReservasi
    );

    $stmt->execute();
    $stmt->close();

    $stmt = $koneksi->prepare("
        UPDATE reservasi
        SET status_reservasi = ?
        WHERE id_reservasi = ?
          AND status_reservasi = 'pengembalian'
    ");

    $stmt->bind_param('si', $statusReservasi, $idReservasi);
    $stmt->execute();
    $stmt->close();

    /*
     * Catat tindakan admin.
     */
    $ringkasan = sprintf(
        'Pemeriksaan pesanan %s: %d layak, %d rusak. Status pesanan: %s.',
        $kodeBooking,
        $jumlahLayak,
        $jumlahRusak,
        $statusReservasi
    );

    $stmt = $koneksi->prepare("
        INSERT INTO log_aktivitas (
            id_pelaku,
            aksi,
            jenis_objek,
            id_objek,
            ringkasan,
            dibuat_pada
        ) VALUES (
            ?,
            'periksa_alat',
            'reservasi',
            ?,
            ?,
            ?
        )
    ");

    $stmt->bind_param(
        'iiss',
        $idAdmin,
        $idReservasi,
        $ringkasan,
        $waktu
    );

    $stmt->execute();
    $stmt->close();

    $koneksi->commit();
    $transaksiAktif = false;
} catch (Throwable $e) {
    if ($transaksiAktif) {
        try {
            $koneksi->rollback();
        } catch (Throwable $rollbackError) {
            error_log(
                'CAMPORA rollback pemeriksaan: ' .
                $rollbackError->getMessage()
            );
        }
    }

    if ($e instanceof DomainException) {
        $kembali('error', $e->getMessage());
    }

    error_log(
        'CAMPORA pemeriksaan ' .
        $kodeBooking . ': ' .
        $e->getMessage()
    );

    $kembali(
        'error',
        'Terjadi kendala saat menyimpan pemeriksaan. Muat ulang halaman lalu coba lagi.'
    );
}

$pesan = sprintf(
    'Pemeriksaan %s berhasil disimpan: %d unit layak dan %d unit rusak.',
    $kodeBooking,
    $jumlahLayak,
    $jumlahRusak
);

if ($jumlahRusak > 0) {
    $pesan .=
        ' Unit rusak dinonaktifkan dan dicatat untuk penanganan kerusakan.';
}

if ($jumlahLayakNonaktif > 0) {
    $pesan .= sprintf(
        ' Ada %d unit layak yang tetap nonaktif karena sebelumnya sudah dinonaktifkan.',
        $jumlahLayakNonaktif
    );
}

if ($pesananSelesai) {
    $pesan .= ' Seluruh proses pesanan selesai.';
} elseif ($jumlahBelumKembali > 0) {
    $pesan .= sprintf(
        ' Masih ada %d unit belum kembali.',
        $jumlahBelumKembali
    );
} elseif ($jumlahBelumDiperiksa > 0) {
    $pesan .= sprintf(
        ' Masih ada %d unit menunggu pemeriksaan.',
        $jumlahBelumDiperiksa
    );
} else {
    $pesan .=
        ' Pemeriksaan selesai. Pesanan masih menunggu penyelesaian kerusakan atau kehilangan.';
}

$kembali('berhasil', $pesan);