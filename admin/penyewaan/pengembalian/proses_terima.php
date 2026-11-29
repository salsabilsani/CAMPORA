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
    $_SESSION[
        $jenis === 'berhasil'
            ? 'pengembalian_berhasil'
            : 'pengembalian_error'
    ] = $pesan;

    header('Location: index.php', true, 303);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php', true, 303);
    exit;
}

/*
 * Validasi data permintaan.
 */
$token = $_POST['csrf_token'] ?? null;
$tokenSesi = $_SESSION['csrf_pengembalian'] ?? null;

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
$catatan = $_POST['catatan'] ?? '';
$pilihan = $_POST['alokasi'] ?? [];

if (
    !is_string($kodeBooking)
    || !is_string($catatan)
    || !is_array($pilihan)
) {
    $kembali('error', 'Format data pengembalian tidak valid.');
}

$kodeBooking = trim($kodeBooking);
$catatan = trim($catatan);

if ($kodeBooking === '' || strlen($kodeBooking) > 40) {
    $kembali('error', 'Kode pesanan tidak valid.');
}

/*
 * Batas server memakai byte agar tidak bergantung pada ekstensi mbstring.
 * Form membatasi catatan sampai 1.000 karakter.
 */
if (strlen($catatan) > 4000) {
    $kembali('error', 'Catatan penerimaan terlalu panjang.');
}

if ($pilihan === []) {
    $kembali('error', 'Pilih minimal satu unit yang sudah diterima.');
}

$idAlokasiDipilih = [];

foreach ($pilihan as $nilai) {
    if (
        !is_string($nilai)
        || !ctype_digit($nilai)
        || (int) $nilai < 1
    ) {
        $kembali('error', 'Daftar unit yang dipilih tidak valid.');
    }

    $id = (int) $nilai;

    if (isset($idAlokasiDipilih[$id])) {
        $kembali('error', 'Ada unit yang dikirim lebih dari satu kali.');
    }

    $idAlokasiDipilih[$id] = true;
}

$transaksiAktif = false;

try {
    $koneksi->begin_transaction();
    $transaksiAktif = true;

    /*
     * Kunci pesanan agar dua petugas tidak memprosesnya bersamaan.
     */
    $stmt = $koneksi->prepare("
        SELECT
            id_reservasi,
            kode_booking,
            status_reservasi,
            diambil_pada,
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

    if (
        !in_array(
            $pesanan['status_reservasi'],
            ['diambil', 'pengembalian'],
            true
        )
    ) {
        throw new DomainException(
            'Pengembalian hanya dapat diproses untuk pesanan yang sudah diambil.'
        );
    }

    if ($pesanan['diambil_pada'] === null) {
        throw new DomainException(
            'Waktu pengambilan pesanan belum tercatat.'
        );
    }

    $idReservasi = (int) $pesanan['id_reservasi'];

    $stmt = $koneksi->prepare("
        SELECT
            id_pengembalian,
            status_pengembalian,
            waktu_akhir_denda
        FROM pengembalian
        WHERE id_reservasi = ?
        LIMIT 1
        FOR UPDATE
    ");

    $stmt->bind_param('i', $idReservasi);
    $stmt->execute();
    $pengembalian = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (
        $pengembalian
        && (
            $pengembalian['status_pengembalian'] !== 'terbuka'
            || $pengembalian['waktu_akhir_denda'] !== null
        )
    ) {
        throw new DomainException(
            'Penerimaan unit untuk pesanan ini sudah ditutup. Muat ulang halaman.'
        );
    }

    /*
     * Kunci alokasi dan unit fisik.
     */
    $stmt = $koneksi->prepare("
        SELECT
            au.id_alokasi,
            au.id_unit,
            au.dilepas_pada,
            u.kode_unit,
            u.status_fisik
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

    if ($daftarAlokasi === []) {
        throw new DomainException(
            'Pesanan ini tidak memiliki alokasi unit.'
        );
    }

    $alokasiPerId = [];

    foreach ($daftarAlokasi as $alokasi) {
        $alokasiPerId[(int) $alokasi['id_alokasi']] = $alokasi;
    }

    foreach ($idAlokasiDipilih as $idAlokasi => $_) {
        if (!isset($alokasiPerId[$idAlokasi])) {
            throw new DomainException(
                'Ada unit yang bukan bagian dari pesanan ini.'
            );
        }
    }

    /*
     * Ambil waktu setelah penguncian selesai.
     * Seluruh catatan pada penyimpanan ini memakai waktu WIB yang sama.
     */
    $sekarang = new DateTimeImmutable();
    $waktu = $sekarang->format('Y-m-d H:i:s');
    $jam = $sekarang->format('H:i:s');

    if ($jam < '06:00:00' || $jam > '23:00:00') {
        throw new DomainException(
            'Penerimaan alat dilayani pukul 06.00–23.00 WIB.'
        );
    }

    if (
        $sekarang->getTimestamp()
        < (new DateTimeImmutable($pesanan['diambil_pada']))->getTimestamp()
    ) {
        throw new DomainException(
            'Waktu penerimaan tidak boleh mendahului waktu pengambilan.'
        );
    }

    /*
     * Pengembalian pertama membuat satu induk pengembalian
     * dan satu detail untuk setiap unit.
     */
    if (!$pengembalian) {
        foreach ($daftarAlokasi as $alokasi) {
            if (
                $alokasi['dilepas_pada'] !== null
                || $alokasi['status_fisik'] !== 'disewa'
            ) {
                throw new DomainException(
                    'Data unit ' . $alokasi['kode_unit'] .
                    ' tidak sesuai dengan pesanan yang sedang disewa.'
                );
            }
        }

        $stmt = $koneksi->prepare("
            INSERT INTO pengembalian (
                id_reservasi,
                dibuka_oleh,
                dibuka_pada,
                status_pengembalian
            ) VALUES (?, ?, ?, 'terbuka')
        ");

        $stmt->bind_param('iis', $idReservasi, $idAdmin, $waktu);
        $stmt->execute();
        $idPengembalian = (int) $koneksi->insert_id;
        $stmt->close();

        $stmt = $koneksi->prepare("
            INSERT INTO detail_pengembalian (
                id_reservasi,
                id_pengembalian,
                id_alokasi,
                status_penerimaan
            ) VALUES (?, ?, ?, 'belum_kembali')
        ");

        foreach ($daftarAlokasi as $alokasi) {
            $idAlokasi = (int) $alokasi['id_alokasi'];

            $stmt->bind_param(
                'iii',
                $idReservasi,
                $idPengembalian,
                $idAlokasi
            );

            $stmt->execute();
        }

        $stmt->close();
    } else {
        $idPengembalian = (int) $pengembalian['id_pengembalian'];
    }

    /*
     * Periksa status setiap detail penerimaan.
     */
    $stmt = $koneksi->prepare("
        SELECT
            id_alokasi,
            status_penerimaan
        FROM detail_pengembalian
        WHERE id_pengembalian = ?
          AND id_reservasi = ?
        FOR UPDATE
    ");

    $stmt->bind_param('ii', $idPengembalian, $idReservasi);
    $stmt->execute();
    $daftarDetail = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $statusPerAlokasi = [];

    foreach ($daftarDetail as $detail) {
        $idAlokasi = (int) $detail['id_alokasi'];

        if (!isset($alokasiPerId[$idAlokasi])) {
            throw new DomainException(
                'Detail pengembalian tidak sesuai dengan alokasi pesanan.'
            );
        }

        $statusPerAlokasi[$idAlokasi] = $detail['status_penerimaan'];
    }

    if (count($statusPerAlokasi) !== count($alokasiPerId)) {
        throw new DomainException(
            'Rincian pengembalian belum lengkap. Periksa data pesanan.'
        );
    }

    foreach ($idAlokasiDipilih as $idAlokasi => $_) {
        $alokasi = $alokasiPerId[$idAlokasi];

        if (
            ($statusPerAlokasi[$idAlokasi] ?? '')
            !== 'belum_kembali'
        ) {
            throw new DomainException(
                'Unit ' . $alokasi['kode_unit'] .
                ' sudah diproses. Muat ulang halaman.'
            );
        }

        if (
            $alokasi['status_fisik'] !== 'disewa'
            || $alokasi['dilepas_pada'] !== null
        ) {
            throw new DomainException(
                'Unit ' . $alokasi['kode_unit'] .
                ' tidak lagi tercatat sebagai unit yang sedang disewa.'
            );
        }
    }

    /*
     * Catatan sebelumnya dipertahankan.
     * Catatan baru ditambahkan hanya pada unit yang dipilih.
     */
    $tambahanCatatan = $catatan === ''
        ? ''
        : '[' . $sekarang->format('d/m/Y H:i') . ' WIB] ' . $catatan;

    $stmtDetail = $koneksi->prepare("
        UPDATE detail_pengembalian
        SET
            status_penerimaan = 'diterima',
            diterima_pada = ?,
            diterima_oleh = ?,
            catatan = CASE
                WHEN ? = '' THEN catatan
                ELSE CONCAT_WS(
                    CHAR(10),
                    NULLIF(catatan, ''),
                    ?
                )
            END
        WHERE id_pengembalian = ?
          AND id_reservasi = ?
          AND id_alokasi = ?
          AND status_penerimaan = 'belum_kembali'
    ");

    $stmtUnit = $koneksi->prepare("
        UPDATE unit_alat
        SET status_fisik = 'menunggu_pemeriksaan'
        WHERE id_unit = ?
          AND status_fisik = 'disewa'
    ");

    foreach ($idAlokasiDipilih as $idAlokasi => $_) {
        $stmtDetail->bind_param(
            'sissiii',
            $waktu,
            $idAdmin,
            $tambahanCatatan,
            $tambahanCatatan,
            $idPengembalian,
            $idReservasi,
            $idAlokasi
        );

        $stmtDetail->execute();

        if ($stmtDetail->affected_rows !== 1) {
            throw new DomainException(
                'Status penerimaan unit berubah. Muat ulang halaman.'
            );
        }

        $idUnit = (int) $alokasiPerId[$idAlokasi]['id_unit'];

        $stmtUnit->bind_param('i', $idUnit);
        $stmtUnit->execute();

        if ($stmtUnit->affected_rows !== 1) {
            throw new DomainException(
                'Kondisi unit berubah saat penerimaan diproses.'
            );
        }
    }

    $stmtDetail->close();
    $stmtUnit->close();

    /*
     * Hitung jumlah unit yang masih belum kembali.
     */
    $stmt = $koneksi->prepare("
        SELECT COUNT(*) AS jumlah_belum
        FROM detail_pengembalian
        WHERE id_pengembalian = ?
          AND id_reservasi = ?
          AND status_penerimaan = 'belum_kembali'
    ");

    $stmt->bind_param('ii', $idPengembalian, $idReservasi);
    $stmt->execute();

    $jumlahBelum = (int) $stmt->get_result()
        ->fetch_assoc()['jumlah_belum'];

    $stmt->close();

    /*
     * Denda dihitung ulang dari batas pengembalian.
     * Tidak ditambahkan ke nilai denda sebelumnya.
     */
    $batasKembali = new DateTimeImmutable($pesanan['batas_kembali']);

    $detikTerlambat = max(
        0,
        $sekarang->getTimestamp() - $batasKembali->getTimestamp()
    );

    $hariDenda = $detikTerlambat === 0
        ? 0
        : intdiv($detikTerlambat + 86399, 86400);

    $totalDenda = $hariDenda * 20000;

    if ($jumlahBelum === 0) {
        $statusPengembalian = 'menunggu_pemeriksaan';
        $waktuAkhirDenda = $waktu;
    } else {
        $statusPengembalian = 'terbuka';
        $waktuAkhirDenda = null;
    }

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

    /*
     * Status reservasi tetap pengembalian sampai tahap berikutnya selesai.
     * Status menunggu_pemeriksaan berada pada tabel pengembalian.
     */
    $stmt = $koneksi->prepare("
        UPDATE reservasi
        SET status_reservasi = 'pengembalian'
        WHERE id_reservasi = ?
          AND status_reservasi IN ('diambil', 'pengembalian')
    ");

    $stmt->bind_param('i', $idReservasi);
    $stmt->execute();
    $stmt->close();

    /*
     * Simpan jejak tindakan petugas.
     */
    $jumlahDiterima = count($idAlokasiDipilih);

    $ringkasan = sprintf(
        'Menerima %d unit pesanan %s. Sisa belum kembali: %d unit.',
        $jumlahDiterima,
        $kodeBooking,
        $jumlahBelum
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
            'terima_pengembalian',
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
                'CAMPORA rollback pengembalian: ' .
                $rollbackError->getMessage()
            );
        }
    }

    if ($e instanceof DomainException) {
        $kembali('error', $e->getMessage());
    }

    error_log(
        'CAMPORA proses pengembalian ' .
        $kodeBooking . ': ' . $e->getMessage()
    );

    $kembali(
        'error',
        'Terjadi kendala saat menyimpan pengembalian. Muat ulang halaman lalu coba lagi.'
    );
}

if ($jumlahBelum === 0) {
    $kembali(
        'berhasil',
        $jumlahDiterima . ' unit berhasil diterima untuk pesanan ' .
        $kodeBooking .
        '. Seluruh unit sudah diterima atau kehilangan sudah dikonfirmasi. ' .
        'Penghitungan keterlambatan berhenti dan unit yang diterima menunggu pemeriksaan.'
    );
}

$kembali(
    'berhasil',
    $jumlahDiterima . ' unit berhasil diterima untuk pesanan ' .
    $kodeBooking . '. Masih ada ' . $jumlahBelum .
    ' unit belum kembali. Unit yang diterima menunggu pemeriksaan.'
);