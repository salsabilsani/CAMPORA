<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function ipQuery(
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

function ipRows(
    mysqli $db,
    string $sql,
    string $tipe = '',
    array $parameter = []
): array {
    $stmt = ipQuery($db, $sql, $tipe, $parameter);
    $hasil = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $hasil;
}

function ipKembali(string $jenis, string $pesan): void
{
    $_SESSION[
        $jenis === 'berhasil'
            ? 'pemeriksaan_berhasil'
            : 'pemeriksaan_error'
    ] = $pesan;

    header('Location: index.php', true, 303);
    exit;
}

function ipHarusSatu(mysqli_stmt $stmt): void
{
    $jumlah = $stmt->affected_rows;
    $stmt->close();

    if ($jumlah !== 1) {
        throw new DomainException(
            'Data unit berubah saat diproses. Muat ulang halaman.'
        );
    }
}

/*
 * Gunakan alamat login absolut untuk folder bertingkat.
 */
$idLogin = (int) ($_SESSION['pengguna']['id_pengguna'] ?? 0);

$akunAktif = ipRows(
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
$tokenSesi = $_SESSION['csrf_pemeriksaan'] ?? null;

if (
    !is_string($tokenForm)
    || !is_string($tokenSesi)
    || $tokenSesi === ''
    || !hash_equals($tokenSesi, $tokenForm)
) {
    ipKembali(
        'error',
        'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.'
    );
}

$kodeBooking = $_POST['kode_booking'] ?? null;
$inputUnit = $_POST['unit'] ?? null;

if (!is_string($kodeBooking) || !is_array($inputUnit)) {
    ipKembali('error', 'Format data pemeriksaan tidak valid.');
}

$kodeBooking = trim($kodeBooking);

if ($kodeBooking === '' || strlen($kodeBooking) > 40) {
    ipKembali('error', 'Kode pesanan tidak valid.');
}

$pilihan = [];

foreach ($inputUnit as $idDetail => $input) {
    $idTeks = (string) $idDetail;

    if (!ctype_digit($idTeks) || !is_array($input)) {
        ipKembali('error', 'Daftar unit pemeriksaan tidak valid.');
    }

    $id = filter_var(
        $idTeks,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($id === false) {
        ipKembali('error', 'Identitas unit pemeriksaan tidak valid.');
    }

    $hasil = $input['hasil'] ?? null;
    $catatan = $input['catatan'] ?? '';

    if (!is_string($hasil) || !is_string($catatan)) {
        ipKembali('error', 'Format hasil atau catatan tidak valid.');
    }

    $hasil = trim($hasil);
    $catatan = trim($catatan);

    if (strlen($catatan) > 4000) {
        ipKembali('error', 'Catatan pemeriksaan terlalu panjang.');
    }

    /*
     * Hasil kosong berarti unit belum diperiksa pada penyimpanan ini.
     */
    if ($hasil === '') {
        if ($catatan !== '') {
            ipKembali(
                'error',
                'Pilih hasil pemeriksaan untuk unit yang diberi catatan.'
            );
        }

        continue;
    }

    if (!in_array($hasil, ['layak', 'rusak'], true)) {
        ipKembali('error', 'Hasil pemeriksaan tidak dikenali.');
    }

    if ($hasil === 'rusak' && $catatan === '') {
        ipKembali(
            'error',
            'Catatan kerusakan wajib diisi untuk hasil Rusak.'
        );
    }

    if (isset($pilihan[$id])) {
        ipKembali('error', 'Ada unit pemeriksaan yang dikirim berulang.');
    }

    $pilihan[(int) $id] = [
        'hasil' => $hasil,
        'catatan' => $catatan,
    ];
}

if ($pilihan === []) {
    ipKembali(
        'error',
        'Pilih hasil pemeriksaan untuk minimal satu unit.'
    );
}

$transaksiAktif = false;
$jumlahLayak = 0;
$jumlahRusak = 0;
$jumlahLayakNonaktif = 0;
$jumlahBelumKembali = 0;
$jumlahBelumDiperiksa = 0;
$pesananSelesai = false;

try {
    $koneksi->begin_transaction();
    $transaksiAktif = true;

    /*
     * Kunci reservasi lebih dahulu, sama seperti proses penerimaan.
     */
    $hasil = ipRows(
        $koneksi,
        "SELECT id_reservasi, status_reservasi, batas_kembali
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

    if ($pesanan['status_reservasi'] !== 'pengembalian') {
        throw new DomainException(
            'Pesanan tidak sedang dalam proses pengembalian.'
        );
    }

    $idReservasi = (int) $pesanan['id_reservasi'];

    $hasil = ipRows(
        $koneksi,
        "SELECT
            id_pengembalian,
            status_pengembalian,
            waktu_akhir_denda,
            total_denda
         FROM pengembalian
         WHERE id_reservasi = ?
         FOR UPDATE",
        'i',
        [$idReservasi]
    );

    $pengembalian = $hasil[0] ?? null;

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
            'Pemeriksaan pesanan ini sudah ditutup.'
        );
    }

    $idPengembalian = (int) $pengembalian['id_pengembalian'];

    $daftarAlokasi = ipRows(
        $koneksi,
        "SELECT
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
         FOR UPDATE",
        'i',
        [$idReservasi]
    );

    $alokasiPerId = [];

    foreach ($daftarAlokasi as $alokasi) {
        $alokasiPerId[(int) $alokasi['id_alokasi']] = $alokasi;
    }

    $daftarDetail = ipRows(
        $koneksi,
        "SELECT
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
         FOR UPDATE",
        'ii',
        [$idPengembalian, $idReservasi]
    );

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
        if (!isset($alokasiPerId[(int) $detail['id_alokasi']])) {
            throw new DomainException(
                'Ada detail pengembalian di luar alokasi pesanan.'
            );
        }

        $detailPerId[(int) $detail['id_detail_kembali']] = $detail;
    }

    $sekarang = new DateTimeImmutable('now');
    $waktu = $sekarang->format('Y-m-d H:i:s');

    /*
     * Pemeriksaan adalah pekerjaan internal.
     * Tidak dibatasi jam layanan penyerahan/penerimaan.
     */
    foreach ($pilihan as $idDetail => $input) {
        if (!isset($detailPerId[$idDetail])) {
            throw new DomainException(
                'Ada unit yang bukan bagian dari pesanan ini.'
            );
        }

        $detail = $detailPerId[$idDetail];
        $alokasi = $alokasiPerId[(int) $detail['id_alokasi']];

        if (
            $detail['status_penerimaan'] !== 'diterima'
            || $detail['hasil_pemeriksaan'] !== null
        ) {
            throw new DomainException(
                'Unit ' . $alokasi['kode_unit']
                . ' belum diterima atau sudah diperiksa. Muat ulang halaman.'
            );
        }

        if (
            $alokasi['status_fisik'] !== 'menunggu_pemeriksaan'
            || $alokasi['dilepas_pada'] !== null
        ) {
            throw new DomainException(
                'Status unit ' . $alokasi['kode_unit']
                . ' tidak sesuai untuk pemeriksaan.'
            );
        }

        if (
            $detail['diterima_pada'] === null
            || new DateTimeImmutable($detail['diterima_pada']) > $sekarang
        ) {
            throw new DomainException(
                'Waktu penerimaan unit tidak valid.'
            );
        }
    }

    foreach ($pilihan as $idDetail => $input) {
        $detail = $detailPerId[$idDetail];
        $idAlokasi = (int) $detail['id_alokasi'];
        $alokasi = $alokasiPerId[$idAlokasi];
        $idUnit = (int) $alokasi['id_unit'];

        $hasilPemeriksaan = $input['hasil'];
        $catatan = $input['catatan'];

        $catatanPemeriksaan =
            '[Pemeriksaan '
            . $sekarang->format('d/m/Y H:i')
            . ' WIB] '
            . ucfirst($hasilPemeriksaan)
            . ($catatan !== '' ? ': ' . $catatan : '');

        $stmt = ipQuery(
            $koneksi,
            "UPDATE detail_pengembalian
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
               AND hasil_pemeriksaan IS NULL",
            'ssisiii',
            [
                $hasilPemeriksaan,
                $waktu,
                $idPetugas,
                $catatanPemeriksaan,
                $idDetail,
                $idPengembalian,
                $idReservasi,
            ]
        );
        ipHarusSatu($stmt);

        /*
         * Hasil layak tidak menghapus penonaktifan yang sudah ada.
         * Hasil rusak menonaktifkan unit.
         */
        $stmt = ipQuery(
            $koneksi,
            "UPDATE unit_alat
             SET
                status_fisik = ?,
                catatan_kondisi = ?,
                dinonaktifkan_pada = CASE
                    WHEN ? = 'rusak'
                        THEN COALESCE(dinonaktifkan_pada, ?)
                    ELSE dinonaktifkan_pada
                END
             WHERE id_unit = ?
               AND status_fisik = 'menunggu_pemeriksaan'",
            'ssssi',
            [
                $hasilPemeriksaan,
                $catatanPemeriksaan,
                $hasilPemeriksaan,
                $waktu,
                $idUnit,
            ]
        );
        ipHarusSatu($stmt);

        $stmt = ipQuery(
            $koneksi,
            "UPDATE alokasi_unit
             SET dilepas_pada = ?
             WHERE id_alokasi = ?
               AND id_reservasi = ?
               AND dilepas_pada IS NULL",
            'sii',
            [$waktu, $idAlokasi, $idReservasi]
        );
        ipHarusSatu($stmt);

        if ($hasilPemeriksaan === 'rusak') {
            $stmt = ipQuery(
                $koneksi,
                "INSERT INTO penggantian (
                    id_detail_kembali,
                    jenis_masalah,
                    status_penggantian,
                    catatan_admin
                 ) VALUES (?, 'rusak', 'belum_selesai', ?)",
                'is',
                [$idDetail, $catatanPemeriksaan]
            );
            $stmt->close();

            $jumlahRusak++;
        } else {
            $jumlahLayak++;

            if ($alokasi['dinonaktifkan_pada'] !== null) {
                $jumlahLayakNonaktif++;
            }
        }

        $detailPerId[$idDetail]['hasil_pemeriksaan'] =
            $hasilPemeriksaan;
    }

    /*
     * Hitung progres seluruh unit, termasuk unit yang belum kembali.
     */
    $waktuTerminalTerakhir = null;

    foreach ($detailPerId as $detail) {
        $status = $detail['status_penerimaan'];

        if ($status === 'belum_kembali') {
            $jumlahBelumKembali++;
            continue;
        }

        if ($status === 'diterima') {
            if ($detail['diterima_pada'] === null) {
                throw new DomainException(
                    'Ada unit diterima tanpa waktu penerimaan.'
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
        } elseif ($status === 'hilang') {
            if ($detail['hilang_dikonfirmasi_pada'] === null) {
                throw new DomainException(
                    'Ada unit hilang tanpa waktu konfirmasi.'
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

        if ($waktuTerminal > $sekarang) {
            throw new DomainException(
                'Waktu penerimaan atau konfirmasi kehilangan tidak valid.'
            );
        }

        if (
            $waktuTerminalTerakhir === null
            || $waktuTerminal > $waktuTerminalTerakhir
        ) {
            $waktuTerminalTerakhir = $waktuTerminal;
        }
    }

    $waktuAkhirDenda = $pengembalian['waktu_akhir_denda'];
    $totalDenda = (int) $pengembalian['total_denda'];

    if ($jumlahBelumKembali > 0) {
        if ($waktuAkhirDenda !== null) {
            throw new DomainException(
                'Denda sudah ditutup padahal masih ada unit belum kembali.'
            );
        }

        $statusPengembalian = 'terbuka';
    } else {
        if ($waktuTerminalTerakhir === null) {
            throw new DomainException(
                'Waktu penyelesaian penerimaan tidak ditemukan.'
            );
        }

        /*
         * Gunakan waktu penerimaan/konfirmasi hilang terakhir,
         * bukan waktu pemeriksaan.
         */
        $waktuAkhirDenda = $waktuTerminalTerakhir
            ->format('Y-m-d H:i:s');

        $batas = new DateTimeImmutable($pesanan['batas_kembali']);

        $detikTerlambat = max(
            0,
            $waktuTerminalTerakhir->getTimestamp()
                - $batas->getTimestamp()
        );

        $hariDenda = $detikTerlambat === 0
            ? 0
            : intdiv($detikTerlambat + 86399, 86400);

        $totalDenda = $hariDenda * 20000;

        $statusPengembalian = $jumlahBelumDiperiksa > 0
            ? 'menunggu_pemeriksaan'
            : 'selesai';
    }

    $daftarKasus = ipRows(
        $koneksi,
        "SELECT
            g.id_detail_kembali,
            g.status_penggantian
         FROM penggantian AS g
         INNER JOIN detail_pengembalian AS d
            ON d.id_detail_kembali = g.id_detail_kembali
         WHERE d.id_reservasi = ?
           AND d.id_pengembalian = ?
         ORDER BY g.id_penggantian
         FOR UPDATE",
        'ii',
        [$idReservasi, $idPengembalian]
    );

    $kasusPerDetail = [];
    $jumlahKasusTerbuka = 0;

    foreach ($daftarKasus as $kasus) {
        $kasusPerDetail[(int) $kasus['id_detail_kembali']] = $kasus;

        if ($kasus['status_penggantian'] !== 'selesai') {
            $jumlahKasusTerbuka++;
        }
    }

    /*
     * Jangan menutup pesanan jika unit bermasalah belum punya kasus.
     */
    foreach ($detailPerId as $idDetail => $detail) {
        if (
            (
                $detail['hasil_pemeriksaan'] === 'rusak'
                || $detail['status_penerimaan'] === 'hilang'
            )
            && !isset($kasusPerDetail[$idDetail])
        ) {
            throw new DomainException(
                'Ada unit rusak atau hilang tanpa catatan penanganan. '
                . 'Minta admin memeriksa data pesanan.'
            );
        }
    }

    $pesananSelesai =
        $jumlahBelumKembali === 0
        && $jumlahBelumDiperiksa === 0
        && $jumlahKasusTerbuka === 0;

    $statusReservasi = $pesananSelesai
        ? 'selesai'
        : 'pengembalian';

    $stmt = ipQuery(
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

    $stmt = ipQuery(
        $koneksi,
        "UPDATE reservasi
         SET status_reservasi = ?
         WHERE id_reservasi = ?
           AND status_reservasi = 'pengembalian'",
        'si',
        [$statusReservasi, $idReservasi]
    );
    $stmt->close();

    $ringkasan = sprintf(
        'Pemeriksaan pesanan %s: %d layak, %d rusak. Status pesanan: %s.',
        $kodeBooking,
        $jumlahLayak,
        $jumlahRusak,
        $statusReservasi
    );

    $stmt = ipQuery(
        $koneksi,
        "INSERT INTO log_aktivitas (
            id_pelaku,
            aksi,
            jenis_objek,
            id_objek,
            ringkasan,
            dibuat_pada
         ) VALUES (?, 'periksa_alat', 'reservasi', ?, ?, ?)",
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
                'CAMPORA rollback pemeriksaan: '
                . $rollbackError->getMessage()
            );
        }
    }

    if ($e instanceof DomainException) {
        ipKembali('error', $e->getMessage());
    }

    error_log(
        'CAMPORA pemeriksaan ' . $kodeBooking
        . ': ' . $e->getMessage()
    );

    ipKembali(
        'error',
        'Pemeriksaan belum dapat disimpan. '
        . 'Muat ulang halaman dan periksa hasil sebelum mencoba kembali.'
    );
}

$pesan = sprintf(
    'Pemeriksaan %s tersimpan: %d unit layak dan %d unit rusak.',
    $kodeBooking,
    $jumlahLayak,
    $jumlahRusak
);

if ($jumlahRusak > 0) {
    $pesan .=
        ' Unit rusak dinonaktifkan dan kasusnya diteruskan kepada admin.';
}

if ($jumlahLayakNonaktif > 0) {
    $pesan .=
        ' ' . $jumlahLayakNonaktif
        . ' unit layak tetap nonaktif sesuai penonaktifan sebelumnya.';
}

if ($pesananSelesai) {
    $pesan .= ' Seluruh proses pesanan selesai.';
} elseif ($jumlahBelumKembali > 0) {
    $pesan .=
        ' Masih ada ' . $jumlahBelumKembali . ' unit belum kembali.';
} elseif ($jumlahBelumDiperiksa > 0) {
    $pesan .=
        ' Masih ada ' . $jumlahBelumDiperiksa
        . ' unit menunggu pemeriksaan.';
} else {
    $pesan .=
        ' Pesanan masih menunggu penyelesaian kerusakan atau kehilangan.';
}

ipKembali('berhasil', $pesan);