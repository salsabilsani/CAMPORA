<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function rtQuery(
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

function rtRows(
    mysqli $db,
    string $sql,
    string $tipe = '',
    array $parameter = []
): array {
    $stmt = rtQuery($db, $sql, $tipe, $parameter);
    $hasil = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $hasil;
}

function rtKembali(string $jenis, string $pesan): void
{
    $kunci = $jenis === 'berhasil'
        ? 'pengembalian_berhasil'
        : 'pengembalian_error';

    $_SESSION[$kunci] = $pesan;

    header('Location: index.php', true, 303);
    exit;
}

/*
 * Pengalihan login tetap benar dari folder admin maupun staf.
 */
$idLogin = (int) ($_SESSION['pengguna']['id_pengguna'] ?? 0);

$akunAktif = rtRows(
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

$petugas = wajibRole($koneksi, ['admin', 'staff']);
$idPetugas = (int) $petugas['id_pengguna'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php', true, 303);
    exit;
}

$tokenForm = $_POST['csrf_token'] ?? null;
$tokenSesi = $_SESSION['csrf_pengembalian'] ?? null;

if (
    !is_string($tokenForm)
    || !is_string($tokenSesi)
    || $tokenSesi === ''
    || !hash_equals($tokenSesi, $tokenForm)
) {
    rtKembali(
        'error',
        'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.'
    );
}

$kodeBooking = $_POST['kode_booking'] ?? null;
$catatan = $_POST['catatan'] ?? '';
$pilihan = $_POST['alokasi'] ?? null;

if (
    !is_string($kodeBooking)
    || !is_string($catatan)
    || !is_array($pilihan)
) {
    rtKembali('error', 'Format data pengembalian tidak valid.');
}

$kodeBooking = trim($kodeBooking);
$catatan = trim($catatan);

if ($kodeBooking === '' || strlen($kodeBooking) > 40) {
    rtKembali('error', 'Kode pesanan tidak valid.');
}

/*
 * Maksimal 4.000 byte untuk mendukung catatan UTF-8.
 * Form membatasi masukan sampai 1.000 karakter.
 */
if (strlen($catatan) > 4000) {
    rtKembali('error', 'Catatan penerimaan terlalu panjang.');
}

if ($pilihan === []) {
    rtKembali(
        'error',
        'Pilih minimal satu unit yang benar-benar sudah diterima.'
    );
}

$idDipilih = [];

foreach ($pilihan as $nilai) {
    if (!is_string($nilai) || !ctype_digit($nilai)) {
        rtKembali('error', 'Daftar unit yang dikirim tidak valid.');
    }

    $id = filter_var(
        $nilai,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($id === false || isset($idDipilih[$id])) {
        rtKembali(
            'error',
            'Daftar unit tidak valid atau terdapat unit yang dikirim berulang.'
        );
    }

    $idDipilih[(int) $id] = true;
}

$transaksiAktif = false;
$jumlahDiterima = count($idDipilih);
$jumlahBelum = 0;

try {
    $koneksi->begin_transaction();
    $transaksiAktif = true;

    /*
     * Reservasi dikunci terlebih dahulu.
     * Proses lain pada pesanan yang sama harus menunggu.
     */
    $hasil = rtRows(
        $koneksi,
        "SELECT
            id_reservasi,
            status_reservasi,
            diambil_pada,
            batas_kembali
         FROM reservasi
         WHERE kode_booking = ?
         FOR UPDATE",
        's',
        [$kodeBooking]
    );

    $pesanan = $hasil[0] ?? null;

    if (!$pesanan) {
        throw new DomainException('Pesanan tidak ditemukan.');
    }

    if (
        !in_array(
            $pesanan['status_reservasi'],
            ['diambil', 'pengembalian'],
            true
        )
        || $pesanan['diambil_pada'] === null
    ) {
        throw new DomainException(
            'Pengembalian hanya dapat diproses untuk pesanan '
            . 'yang sudah tercatat diambil.'
        );
    }

    $idReservasi = (int) $pesanan['id_reservasi'];

    $hasil = rtRows(
        $koneksi,
        "SELECT
            id_pengembalian,
            status_pengembalian,
            waktu_akhir_denda
         FROM pengembalian
         WHERE id_reservasi = ?
         FOR UPDATE",
        'i',
        [$idReservasi]
    );

    $pengembalian = $hasil[0] ?? null;

    if (
        $pengembalian
        && (
            $pengembalian['status_pengembalian'] !== 'terbuka'
            || $pengembalian['waktu_akhir_denda'] !== null
        )
    ) {
        throw new DomainException(
            'Penerimaan unit untuk pesanan ini sudah ditutup. '
            . 'Muat ulang halaman.'
        );
    }

    $daftarAlokasi = rtRows(
        $koneksi,
        "SELECT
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
         FOR UPDATE",
        'i',
        [$idReservasi]
    );

    if ($daftarAlokasi === []) {
        throw new DomainException(
            'Pesanan tidak memiliki alokasi unit.'
        );
    }

    $alokasiPerId = [];

    foreach ($daftarAlokasi as $alokasi) {
        $alokasiPerId[(int) $alokasi['id_alokasi']] = $alokasi;
    }

    foreach ($idDipilih as $idAlokasi => $_) {
        if (!isset($alokasiPerId[$idAlokasi])) {
            throw new DomainException(
                'Ada unit yang bukan bagian dari pesanan ini.'
            );
        }
    }

    /*
     * Pada pengembalian lanjutan, periksa semua detail yang sudah ada.
     */
    $statusPerAlokasi = [];

    if ($pengembalian) {
        $idPengembalian = (int) $pengembalian['id_pengembalian'];

        $daftarDetail = rtRows(
            $koneksi,
            "SELECT id_alokasi, status_penerimaan
             FROM detail_pengembalian
             WHERE id_pengembalian = ?
               AND id_reservasi = ?
             FOR UPDATE",
            'ii',
            [$idPengembalian, $idReservasi]
        );

        foreach ($daftarDetail as $detail) {
            $idAlokasi = (int) $detail['id_alokasi'];

            if (!isset($alokasiPerId[$idAlokasi])) {
                throw new DomainException(
                    'Detail pengembalian tidak sesuai dengan alokasi pesanan.'
                );
            }

            $statusPerAlokasi[$idAlokasi] =
                $detail['status_penerimaan'];
        }

        if (count($statusPerAlokasi) !== count($alokasiPerId)) {
            throw new DomainException(
                'Rincian pengembalian belum lengkap. '
                . 'Minta admin memeriksa data pesanan.'
            );
        }
    } else {
        foreach ($alokasiPerId as $idAlokasi => $alokasi) {
            if (
                $alokasi['dilepas_pada'] !== null
                || $alokasi['status_fisik'] !== 'disewa'
            ) {
                throw new DomainException(
                    'Data unit ' . $alokasi['kode_unit']
                    . ' tidak sesuai dengan pesanan yang sedang disewa.'
                );
            }

            $statusPerAlokasi[$idAlokasi] = 'belum_kembali';
        }
    }

    foreach ($idDipilih as $idAlokasi => $_) {
        $alokasi = $alokasiPerId[$idAlokasi];

        if (
            ($statusPerAlokasi[$idAlokasi] ?? '')
            !== 'belum_kembali'
        ) {
            throw new DomainException(
                'Unit ' . $alokasi['kode_unit']
                . ' sudah diproses. Muat ulang halaman.'
            );
        }

        if (
            $alokasi['status_fisik'] !== 'disewa'
            || $alokasi['dilepas_pada'] !== null
        ) {
            throw new DomainException(
                'Unit ' . $alokasi['kode_unit']
                . ' tidak lagi tercatat sebagai unit yang sedang disewa.'
            );
        }
    }

    /*
     * Waktu diambil setelah data terkait selesai dikunci.
     */
    $sekarang = new DateTimeImmutable('now');
    $waktu = $sekarang->format('Y-m-d H:i:s');
    $jam = $sekarang->format('H:i:s');

    if ($jam < '06:00:00' || $jam > '23:00:00') {
        throw new DomainException(
            'Penerimaan alat dilayani pukul 06.00–23.00 WIB.'
        );
    }

    if (
        $sekarang
        < new DateTimeImmutable($pesanan['diambil_pada'])
    ) {
        throw new DomainException(
            'Waktu penerimaan tidak boleh mendahului waktu pengambilan.'
        );
    }

    /*
     * Satu induk pengembalian untuk satu reservasi.
     * Pengembalian sebagian berikutnya menggunakan induk yang sama.
     */
    if (!$pengembalian) {
        $stmt = rtQuery(
            $koneksi,
            "INSERT INTO pengembalian (
                id_reservasi,
                dibuka_oleh,
                dibuka_pada,
                status_pengembalian
             ) VALUES (?, ?, ?, 'terbuka')",
            'iis',
            [$idReservasi, $idPetugas, $waktu]
        );

        $idPengembalian = (int) $koneksi->insert_id;
        $stmt->close();

        foreach ($alokasiPerId as $idAlokasi => $_) {
            $stmt = rtQuery(
                $koneksi,
                "INSERT INTO detail_pengembalian (
                    id_reservasi,
                    id_pengembalian,
                    id_alokasi,
                    status_penerimaan
                 ) VALUES (?, ?, ?, 'belum_kembali')",
                'iii',
                [$idReservasi, $idPengembalian, $idAlokasi]
            );
            $stmt->close();
        }
    }

    $tambahanCatatan = $catatan === ''
        ? ''
        : '[' . $sekarang->format('d/m/Y H:i') . ' WIB] ' . $catatan;

    foreach ($idDipilih as $idAlokasi => $_) {
        $stmt = rtQuery(
            $koneksi,
            "UPDATE detail_pengembalian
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
               AND status_penerimaan = 'belum_kembali'",
            'sissiii',
            [
                $waktu,
                $idPetugas,
                $tambahanCatatan,
                $tambahanCatatan,
                $idPengembalian,
                $idReservasi,
                $idAlokasi,
            ]
        );

        $diubah = $stmt->affected_rows;
        $stmt->close();

        if ($diubah !== 1) {
            throw new DomainException(
                'Status penerimaan unit berubah. Muat ulang halaman.'
            );
        }

        $idUnit = (int) $alokasiPerId[$idAlokasi]['id_unit'];

        $stmt = rtQuery(
            $koneksi,
            "UPDATE unit_alat
             SET status_fisik = 'menunggu_pemeriksaan'
             WHERE id_unit = ?
               AND status_fisik = 'disewa'",
            'i',
            [$idUnit]
        );

        $diubah = $stmt->affected_rows;
        $stmt->close();

        if ($diubah !== 1) {
            throw new DomainException(
                'Kondisi unit berubah saat penerimaan diproses.'
            );
        }

        $statusPerAlokasi[$idAlokasi] = 'diterima';
    }

    $jumlahBelum = count(
        array_filter(
            $statusPerAlokasi,
            static function (string $status): bool {
                return $status === 'belum_kembali';
            }
        )
    );

    $batas = new DateTimeImmutable($pesanan['batas_kembali']);

    $detikTerlambat = max(
        0,
        $sekarang->getTimestamp() - $batas->getTimestamp()
    );

    $hariDenda = $detikTerlambat === 0
        ? 0
        : intdiv($detikTerlambat + 86399, 86400);

    $totalDenda = $hariDenda * 20000;

    $statusPengembalian = $jumlahBelum === 0
        ? 'menunggu_pemeriksaan'
        : 'terbuka';

    $waktuAkhirDenda = $jumlahBelum === 0
        ? $waktu
        : null;

    $stmt = rtQuery(
        $koneksi,
        "UPDATE pengembalian
         SET
            status_pengembalian = ?,
            waktu_akhir_denda = ?,
            total_denda = ?
         WHERE id_pengembalian = ?
           AND id_reservasi = ?",
        'ssiii',
        [
            $statusPengembalian,
            $waktuAkhirDenda,
            $totalDenda,
            $idPengembalian,
            $idReservasi,
        ]
    );
    $stmt->close();

    $stmt = rtQuery(
        $koneksi,
        "UPDATE reservasi
         SET status_reservasi = 'pengembalian'
         WHERE id_reservasi = ?
           AND status_reservasi IN ('diambil', 'pengembalian')",
        'i',
        [$idReservasi]
    );
    $stmt->close();

    $ringkasan = sprintf(
        'Menerima %d unit pesanan %s. Sisa belum kembali: %d unit.',
        $jumlahDiterima,
        $kodeBooking,
        $jumlahBelum
    );

    $stmt = rtQuery(
        $koneksi,
        "INSERT INTO log_aktivitas (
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
         )",
        'iiss',
        [$idPetugas, $idReservasi, $ringkasan, $waktu]
    );
    $stmt->close();

    $koneksi->commit();
    $transaksiAktif = false;
} catch (Throwable $e) {
    if ($transaksiAktif) {
        try {
            $koneksi->rollback();
        } catch (Throwable $rollbackError) {
            error_log(
                'CAMPORA rollback penerimaan: '
                . $rollbackError->getMessage()
            );
        }
    }

    if ($e instanceof DomainException) {
        rtKembali('error', $e->getMessage());
    }

    error_log(
        'CAMPORA penerimaan ' . $kodeBooking . ': '
        . $e->getMessage()
    );

    rtKembali(
        'error',
        'Penerimaan belum dapat disimpan. '
        . 'Muat ulang halaman dan periksa status pesanan sebelum mencoba kembali.'
    );
}

if ($jumlahBelum === 0) {
    rtKembali(
        'berhasil',
        $jumlahDiterima . ' unit pesanan ' . $kodeBooking
        . ' berhasil diterima. Tidak ada unit yang masih berstatus belum kembali. '
        . 'Penghitungan keterlambatan berhenti; unit yang diterima menunggu pemeriksaan.'
    );
}

rtKembali(
    'berhasil',
    $jumlahDiterima . ' unit pesanan ' . $kodeBooking
    . ' berhasil diterima. Masih ada ' . $jumlahBelum
    . ' unit belum kembali. Unit yang diterima sudah dapat diperiksa.'
);