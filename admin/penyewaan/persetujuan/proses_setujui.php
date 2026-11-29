<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

$admin = wajibRole($koneksi, ['admin']);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

/**
 * Tampilkan alasan jika permintaan tidak dapat diproses
 * dan sediakan jalan kembali ke antrean.
 */
function tampilkanPesan(int $statusHttp, string $pesan): void
{
    http_response_code($statusHttp);

    $pesanAman = htmlspecialchars(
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
        <title>Persetujuan Pesanan | CAMPORA</title>
        <style>
            * {
                box-sizing: border-box;
            }

            body {
                min-height: 100vh;
                margin: 0;
                display: grid;
                place-items: center;
                padding: 20px;
                background: #f5efe9;
                color: #172636;
                font-family: "Segoe UI", Arial, sans-serif;
            }

            main {
                width: min(100%, 480px);
                padding: 28px;
                border: 1px solid #e8cdbb;
                border-radius: 20px;
                background: #fffaf5;
            }

            h1 {
                margin: 0 0 12px;
                font-size: 1.5rem;
            }

            p {
                margin: 0 0 20px;
                line-height: 1.5;
            }

            a {
                color: #81264f;
                font-weight: 700;
            }
        </style>
    </head>
    <body>
        <main>
            <h1>Persetujuan pesanan</h1>
            <p><?= $pesanAman ?></p>
            <a href="index.php">← Kembali ke antrean</a>
        </main>
    </body>
    </html>
    <?php
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    tampilkanPesan(405, 'Buka antrean dan pilih tombol Setujui pada pesanan.');
}

$tokenForm = $_POST['csrf_token'] ?? null;
$tokenSesi = $_SESSION['csrf_persetujuan'] ?? null;

if (
    !is_string($tokenForm)
    || !is_string($tokenSesi)
    || $tokenSesi === ''
    || !hash_equals($tokenSesi, $tokenForm)
) {
    tampilkanPesan(
        403,
        'Sesi formulir sudah tidak valid. Buka kembali antrean lalu ulangi persetujuan.'
    );
}

$kodeBooking = $_POST['kode_booking'] ?? null;

if (!is_string($kodeBooking)) {
    tampilkanPesan(400, 'Kode pesanan tidak valid.');
}

$kodeBooking = trim($kodeBooking);

if ($kodeBooking === '' || strlen($kodeBooking) > 40) {
    tampilkanPesan(400, 'Kode pesanan tidak valid.');
}

$idAdmin = filter_var(
    $admin['id_pengguna'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($idAdmin === false) {
    tampilkanPesan(
        500,
        'ID admin tidak ditemukan pada data pengguna yang dikembalikan oleh wajibRole().'
    );
}

try {
    // Status diperiksa saat UPDATE agar dua konfirmasi untuk pesanan
    // yang sama tidak menimpa admin dan waktu keputusan pertama.
    $sql = "
        UPDATE reservasi AS r
        INNER JOIN pembayaran AS p
            ON p.id_reservasi = r.id_reservasi
        SET
            r.status_reservasi = 'confirmed',
            r.diputuskan_oleh = ?,
            r.diputuskan_pada = NOW()
        WHERE r.kode_booking = ?
          AND r.status_reservasi = 'menunggu_persetujuan'
          AND p.status_pembayaran = 'berhasil'
    ";

    $stmt = $koneksi->prepare($sql);
    $stmt->bind_param('is', $idAdmin, $kodeBooking);
    $stmt->execute();

    $jumlahDiubah = $stmt->affected_rows;
    $stmt->close();
} catch (mysqli_sql_exception $e) {
    error_log('CAMPORA - proses persetujuan pesanan: ' . $e->getMessage());

    tampilkanPesan(
        500,
        'Terjadi kendala saat menyimpan persetujuan. Periksa antrean sebelum mencoba kembali.'
    );
}

if ($jumlahDiubah !== 1) {
    tampilkanPesan(
        409,
        'Pesanan tidak ditemukan dalam antrean pembayaran berhasil. '
        . 'Pesanan mungkin sudah diproses. Buka kembali antrean untuk melihat status terbaru.'
    );
}

header('Location: index.php', true, 303);
exit;