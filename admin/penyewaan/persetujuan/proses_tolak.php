<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

$admin = wajibRole($koneksi, ['admin']);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function tolakPesan(int $statusHttp, string $pesan): void
{
    http_response_code($statusHttp);

    $teks = htmlspecialchars(
        $pesan,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Penolakan Pesanan | CAMPORA</title>
        <style>
            * { box-sizing: border-box; }

            body {
                display: grid;
                min-height: 100vh;
                margin: 0;
                padding: 24px;
                place-items: center;
                background: #f5efe9;
                color: #172636;
                font-family: "Segoe UI", Arial, sans-serif;
            }

            main {
                width: min(100%, 520px);
                padding: 30px;
                border: 1px solid #e8cdbb;
                border-radius: 20px;
                background: #fffaf5;
            }

            h1 {
                margin: 0 0 14px;
                font-size: 1.6rem;
            }

            p {
                margin: 0 0 24px;
                line-height: 1.65;
            }

            a {
                color: #81264f;
                font-weight: 700;
            }
        </style>
    </head>
    <body>
        <main>
            <h1>Penolakan pesanan</h1>
            <p><?= $teks ?></p>
            <a href="index.php">← Kembali ke antrean</a>
        </main>
    </body>
    </html>
    <?php
    exit;
}

function tolakQuery(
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

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    tolakPesan(405, 'Buka antrean lalu pilih Tolak pada pesanan.');
}

$tokenForm = $_POST['csrf_token'] ?? null;
$tokenSesi = $_SESSION['csrf_persetujuan'] ?? null;

if (
    !is_string($tokenForm)
    || !is_string($tokenSesi)
    || $tokenSesi === ''
    || !hash_equals($tokenSesi, $tokenForm)
) {
    tolakPesan(
        403,
        'Sesi formulir tidak valid. Buka kembali antrean lalu ulangi penolakan.'
    );
}

$kodeBooking = $_POST['kode_booking'] ?? null;
$alasan = $_POST['alasan_penolakan'] ?? null;

if (
    !is_string($kodeBooking)
    || trim($kodeBooking) === ''
    || strlen($kodeBooking) > 40
) {
    tolakPesan(422, 'Kode pesanan tidak valid.');
}

if (!is_string($alasan) || trim($alasan) === '') {
    tolakPesan(422, 'Isi alasan penolakan sebelum mengonfirmasi.');
}

$kodeBooking = trim($kodeBooking);
$alasan = trim($alasan);

if (strlen($alasan) > 65535) {
    tolakPesan(422, 'Alasan penolakan terlalu panjang.');
}

$idAdmin = (int) ($admin['id_pengguna'] ?? 0);

if ($idAdmin < 1) {
    tolakPesan(403, 'Identitas admin tidak ditemukan. Silakan masuk kembali.');
}

$transaksiAktif = false;

try {
    $koneksi->begin_transaction();
    $transaksiAktif = true;

    // Reservasi selalu dikunci lebih dahulu.
    $stmt = tolakQuery(
        $koneksi,
        "
            SELECT
                id_reservasi,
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

    if (
        !$reservasi
        || $reservasi['status_reservasi'] !== 'menunggu_persetujuan'
        || $reservasi['diambil_pada'] !== null
    ) {
        throw new DomainException(
            'Pesanan tidak tersedia di antrean persetujuan. '
            . 'Pesanan mungkin sudah diproses.'
        );
    }

    $idReservasi = (int) $reservasi['id_reservasi'];

    // Kunci pengajuan setelah reservasi agar urutannya konsisten.
    $stmt = tolakQuery(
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

    $jumlahPending = 0;

    foreach ($daftarPengajuan as $pengajuan) {
        if ($pengajuan['status_pengajuan'] === 'pending') {
            $jumlahPending++;
        }
    }

    $stmt = tolakQuery(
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

    $stmt = tolakQuery(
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

    $refundLama = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($refundLama) {
        throw new DomainException(
            'Refund pesanan ini sudah tercatat. '
            . 'Periksa riwayat sebelum memprosesnya kembali.'
        );
    }

    $waktu = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');

    $stmt = tolakQuery(
        $koneksi,
        "
            UPDATE reservasi
            SET
                status_reservasi = 'ditolak_admin',
                alasan_penolakan = ?,
                diputuskan_oleh = ?,
                diputuskan_pada = ?
            WHERE id_reservasi = ?
              AND status_reservasi = 'menunggu_persetujuan'
              AND diambil_pada IS NULL
        ",
        'sisi',
        [$alasan, $idAdmin, $waktu, $idReservasi]
    );

    $jumlahDiubah = $stmt->affected_rows;
    $stmt->close();

    if ($jumlahDiubah !== 1) {
        throw new DomainException(
            'Status pesanan berubah. Muat ulang antrean sebelum mencoba kembali.'
        );
    }

    // Lepaskan alokasi tanpa mengubah kondisi fisik unit.
    $stmt = tolakQuery(
        $koneksi,
        "
            UPDATE alokasi_unit
            SET dilepas_pada = ?
            WHERE id_reservasi = ?
              AND dilepas_pada IS NULL
        ",
        'si',
        [$waktu, $idReservasi]
    );
    $stmt->close();

    // Nominal refund diambil langsung dari pembayaran.
    $stmt = tolakQuery(
        $koneksi,
        "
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
                'penolakan_admin',
                nominal,
                ?,
                ?,
                ?
            FROM pembayaran
            WHERE id_pembayaran = ?
              AND status_pembayaran = 'berhasil'
        ",
        'sisi',
        [$waktu, $idAdmin, $alasan, $idPembayaran]
    );

    $jumlahRefund = $stmt->affected_rows;
    $stmt->close();

    if ($jumlahRefund !== 1) {
        throw new DomainException('Refund belum dapat dicatat.');
    }

    if ($jumlahPending > 0) {
        $catatanPenutupan =
            'Pengajuan ditutup otomatis karena pesanan ditolak admin. '
            . 'Refund penuh telah dicatat dengan sumber Penolakan admin.';

        $stmt = tolakQuery(
            $koneksi,
            "
                UPDATE pengajuan_pembatalan
                SET
                    status_pengajuan = 'rejected',
                    diproses_oleh = ?,
                    diproses_pada = ?,
                    catatan_staff = ?
                WHERE id_reservasi = ?
                  AND status_pengajuan = 'pending'
            ",
            'issi',
            [$idAdmin, $waktu, $catatanPenutupan, $idReservasi]
        );

        $jumlahDitutup = $stmt->affected_rows;
        $stmt->close();

        if ($jumlahDitutup !== $jumlahPending) {
            throw new DomainException(
                'Pengajuan pembatalan belum dapat ditutup. '
                . 'Seluruh perubahan dibatalkan.'
            );
        }
    }

    $ringkasan =
        'Pesanan ' . $kodeBooking . ' ditolak; refund penuh dicatat; '
        . $jumlahPending . ' pengajuan pembatalan menunggu ditutup.';

    $stmt = tolakQuery(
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
            VALUES (?, 'tolak_pesanan', 'reservasi', ?, ?, ?)
        ",
        'iiss',
        [$idAdmin, $idReservasi, $ringkasan, $waktu]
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
                'CAMPORA rollback penolakan: ' . $rollbackError->getMessage()
            );
        }
    }

    if ($e instanceof DomainException) {
        tolakPesan(409, $e->getMessage());
    }

    error_log(
        'CAMPORA penolakan ' . $kodeBooking . ': ' . $e->getMessage()
    );

    tolakPesan(
        500,
        'Terjadi kendala saat menyimpan penolakan. '
        . 'Periksa status pesanan sebelum mencoba kembali.'
    );
}

header('Location: index.php', true, 303);
exit;