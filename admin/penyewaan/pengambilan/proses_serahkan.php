<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

$pelaku = wajibRole($koneksi, ['admin', 'staff']);
$idPelaku = (int) ($pelaku['id_pengguna'] ?? 0);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function serahkanPesan(
    int $statusHttp,
    string $judul,
    string $pesan
): void {
    http_response_code($statusHttp);

    $escape = static function (string $nilai): string {
        return htmlspecialchars(
            $nilai,
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
    };
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?= $escape($judul) ?> | CAMPORA</title>

        <style>
            * { box-sizing: border-box; }

            body {
                margin: 0;
                min-height: 100vh;
                display: grid;
                place-items: center;
                padding: 24px;
                background: #f5efe9;
                color: #172636;
                font-family: "Segoe UI", Arial, sans-serif;
            }

            main {
                width: min(100%, 560px);
                padding: 32px;
                border: 1px solid #e8cdbb;
                border-radius: 20px;
                background: #fffaf5;
                box-shadow: 0 16px 40px rgb(23 38 54 / 8%);
            }

            h1 {
                margin: 0 0 14px;
                font-size: clamp(26px, 5vw, 34px);
            }

            p {
                margin: 0;
                color: #66564c;
                line-height: 1.65;
            }

            a {
                display: inline-block;
                margin-top: 24px;
                padding: 11px 18px;
                border-radius: 999px;
                background: #ff8db4;
                color: #172636;
                font-weight: 700;
                text-decoration: none;
            }

            a:focus-visible {
                outline: 3px solid #90315f;
                outline-offset: 3px;
            }
        </style>
    </head>
    <body>
        <main>
            <h1><?= $escape($judul) ?></h1>
            <p><?= $escape($pesan) ?></p>
            <a href="index.php">Kembali ke pengambilan alat</a>
        </main>
    </body>
    </html>
    <?php
    exit;
}

function serahkanQuery(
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

function serahkanPeriksaWaktu(array $reservasi): DateTimeImmutable
{
    $sekarang = new DateTimeImmutable('now');
    $hariIni = $sekarang->format('Y-m-d');
    $jam = $sekarang->format('H:i:s');

    if (
        $hariIni < $reservasi['tanggal_mulai']
        || $hariIni > $reservasi['tanggal_akhir']
    ) {
        throw new DomainException(
            'Pengambilan hanya dapat dilakukan selama masa sewa '
            . 'yang tercatat pada pesanan.'
        );
    }

    if ($jam < '06:00:00' || $jam > '23:00:00') {
        throw new DomainException(
            'Penyerahan alat dilayani pukul 06.00–23.00 WIB.'
        );
    }

    if ($sekarang >= new DateTimeImmutable($reservasi['batas_kembali'])) {
        throw new DomainException(
            'Batas pengembalian pesanan ini sudah terlewati.'
        );
    }

    return $sekarang;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php', true, 303);
    exit;
}

$tokenForm = $_POST['csrf_token'] ?? null;
$tokenSesi = $_SESSION['csrf_pengambilan'] ?? null;

if (
    !is_string($tokenForm)
    || !is_string($tokenSesi)
    || $tokenSesi === ''
    || !hash_equals($tokenSesi, $tokenForm)
) {
    serahkanPesan(
        403,
        'Permintaan tidak valid',
        'Token keamanan tidak cocok. Muat ulang halaman pengambilan.'
    );
}

if ($idPelaku < 1) {
    serahkanPesan(
        403,
        'Akses tidak valid',
        'Akun petugas tidak ditemukan. Silakan masuk kembali.'
    );
}

$kodeBooking = $_POST['kode_booking'] ?? null;
$unitInput = $_POST['unit'] ?? null;

if (
    !is_string($kodeBooking)
    || trim($kodeBooking) === ''
    || strlen($kodeBooking) > 40
    || !is_array($unitInput)
    || $unitInput === []
) {
    serahkanPesan(
        422,
        'Data belum lengkap',
        'Kode pesanan harus valid dan seluruh unit harus dicentang.'
    );
}

$kodeBooking = trim($kodeBooking);
$unitDipilih = [];

foreach ($unitInput as $nilai) {
    if (!is_string($nilai) && !is_int($nilai)) {
        serahkanPesan(
            422,
            'Unit tidak valid',
            'Muat ulang halaman lalu cocokkan kembali seluruh unit.'
        );
    }

    $idUnit = filter_var(
        $nilai,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($idUnit === false) {
        serahkanPesan(
            422,
            'Unit tidak valid',
            'Daftar unit yang dikirim tidak valid.'
        );
    }

    $unitDipilih[] = (int) $idUnit;
}

if (count($unitDipilih) !== count(array_unique($unitDipilih))) {
    serahkanPesan(
        422,
        'Unit tidak valid',
        'Ada unit yang dikirim lebih dari satu kali.'
    );
}

sort($unitDipilih, SORT_NUMERIC);

$transaksiAktif = false;
$batasKembaliTeks = '';

try {
    $koneksi->begin_transaction();
    $transaksiAktif = true;

    // Reservasi dikunci sebelum pengajuan dan data lainnya.
    $stmt = serahkanQuery(
        $koneksi,
        "
            SELECT
                id_reservasi,
                kode_booking,
                tanggal_mulai,
                tanggal_akhir,
                batas_kembali,
                status_reservasi,
                diambil_pada
            FROM reservasi
            WHERE kode_booking = ?
            FOR UPDATE
        ",
        's',
        [$kodeBooking]
    );

    $reservasi = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$reservasi) {
        throw new DomainException('Pesanan tidak ditemukan.');
    }

    if (
        $reservasi['status_reservasi'] !== 'confirmed'
        || $reservasi['diambil_pada'] !== null
    ) {
        throw new DomainException(
            'Pesanan tidak lagi berada dalam antrean pengambilan.'
        );
    }

    $idReservasi = (int) $reservasi['id_reservasi'];

    // Pemeriksaan ini tetap berjalan meskipun halaman sebelumnya
    // masih menampilkan tombol penyerahan yang aktif.
    $stmt = serahkanQuery(
        $koneksi,
        "
            SELECT id_pengajuan, status_pengajuan
            FROM pengajuan_pembatalan
            WHERE id_reservasi = ?
            ORDER BY id_pengajuan
            FOR UPDATE
        ",
        'i',
        [$idReservasi]
    );

    $daftarPengajuan = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    foreach ($daftarPengajuan as $pengajuan) {
        if ($pengajuan['status_pengajuan'] === 'pending') {
            throw new DomainException(
                'Penyerahan ditahan karena pengajuan pembatalan '
                . 'masih menunggu keputusan. Proses pengajuannya '
                . 'melalui menu Pembatalan & refund terlebih dahulu.'
            );
        }

        if ($pengajuan['status_pengajuan'] === 'approved') {
            throw new DomainException(
                'Pesanan memiliki pembatalan yang sudah diterima. '
                . 'Periksa status pesanan sebelum menyerahkan alat.'
            );
        }
    }

    $stmt = serahkanQuery(
        $koneksi,
        "
            SELECT id_pembayaran, status_pembayaran
            FROM pembayaran
            WHERE id_reservasi = ?
            FOR UPDATE
        ",
        'i',
        [$idReservasi]
    );

    $pembayaran = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$pembayaran || $pembayaran['status_pembayaran'] !== 'berhasil') {
        throw new DomainException(
            'Pembayaran berhasil untuk pesanan ini tidak ditemukan.'
        );
    }

    $idPembayaran = (int) $pembayaran['id_pembayaran'];

    $stmt = serahkanQuery(
        $koneksi,
        "
            SELECT id_refund
            FROM refund
            WHERE id_pembayaran = ?
            FOR UPDATE
        ",
        'i',
        [$idPembayaran]
    );

    $refund = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($refund) {
        throw new DomainException(
            'Pembayaran pesanan ini sudah memiliki catatan refund. '
            . 'Alat tidak dapat diserahkan.'
        );
    }

    serahkanPeriksaWaktu($reservasi);

    // Pertahankan validasi kebutuhan alat dan komposisi paket.
    $stmt = serahkanQuery(
        $koneksi,
        "
            SELECT
                dr.id_detail,
                dr.id_alat,
                dr.jumlah AS jumlah_dipesan
            FROM detail_reservasi AS dr
            WHERE dr.id_reservasi = ?
              AND dr.id_alat IS NOT NULL

            UNION ALL

            SELECT
                dr.id_detail,
                dp.id_alat,
                dr.jumlah * dp.jumlah AS jumlah_dipesan
            FROM detail_reservasi AS dr
            INNER JOIN detail_paket AS dp
                ON dp.id_paket = dr.id_paket
            WHERE dr.id_reservasi = ?
              AND dr.id_paket IS NOT NULL
        ",
        'ii',
        [$idReservasi, $idReservasi]
    );

    $daftarKebutuhan = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $kebutuhan = [];

    foreach ($daftarKebutuhan as $baris) {
        $kunci = (int) $baris['id_detail']
            . ':' . (int) $baris['id_alat'];

        $kebutuhan[$kunci] =
            ($kebutuhan[$kunci] ?? 0)
            + (int) $baris['jumlah_dipesan'];
    }

    if ($kebutuhan === []) {
        throw new DomainException(
            'Rincian alat pada pesanan ini tidak ditemukan.'
        );
    }

    // Pastikan setiap detail mempunyai kebutuhan unit.
    $stmt = serahkanQuery(
        $koneksi,
        "
            SELECT id_detail
            FROM detail_reservasi
            WHERE id_reservasi = ?
        ",
        'i',
        [$idReservasi]
    );

    $semuaDetail = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $detailDenganKebutuhan = [];

    foreach ($daftarKebutuhan as $baris) {
        $detailDenganKebutuhan[(int) $baris['id_detail']] = true;
    }

    foreach ($semuaDetail as $detail) {
        if (!isset($detailDenganKebutuhan[(int) $detail['id_detail']])) {
            throw new DomainException(
                'Ada item pesanan yang belum memiliki rincian unit. '
                . 'Periksa komposisi paket dan alokasinya.'
            );
        }
    }

    $stmt = serahkanQuery(
        $koneksi,
        "
            SELECT
                au.id_alokasi,
                au.id_detail,
                au.id_unit,
                u.id_alat,
                u.kode_unit,
                u.status_fisik,
                u.dinonaktifkan_pada
            FROM alokasi_unit AS au
            INNER JOIN unit_alat AS u
                ON u.id_unit = au.id_unit
            WHERE au.id_reservasi = ?
              AND au.dilepas_pada IS NULL
            ORDER BY u.id_unit
            FOR UPDATE
        ",
        'i',
        [$idReservasi]
    );

    $alokasi = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $jumlahAlokasi = [];
    $idUnitDialokasikan = [];

    foreach ($alokasi as $baris) {
        $kunci = (int) $baris['id_detail']
            . ':' . (int) $baris['id_alat'];

        if (!isset($kebutuhan[$kunci])) {
            throw new DomainException(
                'Ada alokasi unit yang tidak sesuai dengan rincian pesanan.'
            );
        }

        if (
            $baris['status_fisik'] !== 'layak'
            || $baris['dinonaktifkan_pada'] !== null
        ) {
            throw new DomainException(
                'Unit ' . $baris['kode_unit']
                . ' tidak layak atau sudah dinonaktifkan.'
            );
        }

        $jumlahAlokasi[$kunci] =
            ($jumlahAlokasi[$kunci] ?? 0) + 1;

        $idUnitDialokasikan[] = (int) $baris['id_unit'];
    }

    foreach ($kebutuhan as $kunci => $jumlahHarusAda) {
        if (
            $jumlahHarusAda < 1
            || ($jumlahAlokasi[$kunci] ?? 0) !== $jumlahHarusAda
        ) {
            throw new DomainException(
                'Jumlah unit yang dialokasikan tidak sesuai '
                . 'dengan isi pesanan. Periksa alokasi terlebih dahulu.'
            );
        }
    }

    sort($idUnitDialokasikan, SORT_NUMERIC);

    if (
        $idUnitDialokasikan === []
        || $idUnitDialokasikan !== $unitDipilih
    ) {
        throw new DomainException(
            'Unit yang dicentang harus sama persis dengan '
            . 'seluruh unit yang dialokasikan untuk pesanan ini.'
        );
    }

    // Periksa kembali waktu setelah menunggu penguncian data.
    $sekarang = serahkanPeriksaWaktu($reservasi);
    $waktu = $sekarang->format('Y-m-d H:i:s');

    $batasKembaliTeks = (
        new DateTimeImmutable($reservasi['batas_kembali'])
    )->format('d/m/Y H:i') . ' WIB';

    $stmtUnit = $koneksi->prepare("
        UPDATE unit_alat
        SET status_fisik = 'disewa'
        WHERE id_unit = ?
          AND status_fisik = 'layak'
          AND dinonaktifkan_pada IS NULL
    ");

    foreach ($idUnitDialokasikan as $idUnit) {
        $stmtUnit->bind_param('i', $idUnit);
        $stmtUnit->execute();

        if ($stmtUnit->affected_rows !== 1) {
            throw new DomainException(
                'Status salah satu unit berubah. '
                . 'Muat ulang halaman dan periksa kembali.'
            );
        }
    }

    $stmtUnit->close();

    $stmt = serahkanQuery(
        $koneksi,
        "
            UPDATE reservasi
            SET
                status_reservasi = 'diambil',
                diambil_pada = ?,
                diserahkan_oleh = ?
            WHERE id_reservasi = ?
              AND status_reservasi = 'confirmed'
              AND diambil_pada IS NULL
        ",
        'sii',
        [$waktu, $idPelaku, $idReservasi]
    );

    $jumlahDiubah = $stmt->affected_rows;
    $stmt->close();

    if ($jumlahDiubah !== 1) {
        throw new DomainException(
            'Status pesanan berubah sebelum penyerahan selesai.'
        );
    }

    $ringkasan =
        count($idUnitDialokasikan)
        . ' unit diserahkan untuk pesanan '
        . $kodeBooking
        . '. Batas pengembalian tetap '
        . $batasKembaliTeks . '.';

    $stmt = serahkanQuery(
        $koneksi,
        "
            INSERT INTO log_aktivitas (
                id_pelaku,
                aksi,
                jenis_objek,
                id_objek,
                ringkasan,
                dibuat_pada
            )
            VALUES (?, 'serahkan_alat', 'reservasi', ?, ?, ?)
        ",
        'iiss',
        [$idPelaku, $idReservasi, $ringkasan, $waktu]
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
                'CAMPORA rollback penyerahan: '
                . $rollbackError->getMessage()
            );
        }
    }

    if ($e instanceof DomainException) {
        serahkanPesan(
            409,
            'Alat belum diserahkan',
            $e->getMessage()
        );
    }

    error_log(
        'CAMPORA penyerahan ' . $kodeBooking . ': ' . $e->getMessage()
    );

    serahkanPesan(
        500,
        'Penyerahan belum dapat diproses',
        'Terjadi kendala saat menyimpan penyerahan. '
        . 'Periksa status pesanan sebelum mencoba kembali.'
    );
}

serahkanPesan(
    200,
    'Alat berhasil diserahkan',
    'Pesanan ' . $kodeBooking
    . ' telah dicatat sebagai diambil. Batas pengembalian tetap '
    . $batasKembaliTeks . '.'
);