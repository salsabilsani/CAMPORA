<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

require_once dirname(__DIR__, 2) . '/includes/akses.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$user = wajibRole($koneksi, ['user']);
$idPengguna = (int) $user['id_pengguna'];

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

function qrisEscape($value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function qrisRupiah($value): string
{
    return 'Rp' . number_format((float) $value, 0, ',', '.');
}

// Ambil ID reservasi dari URL.
$idReservasi = filter_var(
    $_GET['id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($idReservasi === false || $idReservasi === null) {
    header('Location: index.php', true, 303);
    exit;
}

// Buat CSRF token.
if (
    empty($_SESSION['csrf_qris'])
    || !is_string($_SESSION['csrf_qris'])
) {
    $_SESSION['csrf_qris'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_qris'];

$error = '';
$berhasil = false;

// Proses konfirmasi pembayaran simulasi.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $tokenForm = $_POST['csrf_token'] ?? '';

    if (
        !is_string($tokenForm)
        || !hash_equals($csrfToken, $tokenForm)
    ) {
        $error = 'Sesi pembayaran tidak valid. Muat ulang halaman.';
    } else {
        try {
            $koneksi->begin_transaction();

            // Pastikan reservasi benar-benar milik pengguna.
            $stmtUpdate = $koneksi->prepare(
                "UPDATE pembayaran
                 SET
                    status_pembayaran = 'berhasil',
                    dibayar_pada = NOW()
                 WHERE id_reservasi = ?
                   AND status_pembayaran = 'menunggu'
                   AND EXISTS (
                       SELECT 1
                       FROM reservasi
                       WHERE reservasi.id_reservasi = pembayaran.id_reservasi
                         AND reservasi.id_pengguna = ?
                         AND reservasi.status_reservasi = 'menunggu_persetujuan'
                   )"
            );

            $stmtUpdate->bind_param(
                'ii',
                $idReservasi,
                $idPengguna
            );

            $stmtUpdate->execute();

            $jumlahDiubah = $stmtUpdate->affected_rows;

            $stmtUpdate->close();

            $koneksi->commit();

            // Redirect hanya jika pembayaran benar-benar berubah.
            if ($jumlahDiubah === 1) {
                header(
                    'Location: qris.php?id=' . $idReservasi . '&lunas=1',
                    true,
                    303
                );
                exit;
            }

            $error = 'Tidak ada pembayaran menunggu yang dapat dikonfirmasi.';
        } catch (Throwable $exception) {
            $koneksi->rollback();

            error_log(
                'CAMPORA - konfirmasi QRIS simulasi: '
                . $exception->getMessage()
            );

            $error = 'Konfirmasi pembayaran belum berhasil. '
                . 'Silakan coba lagi.';
        }
    }
}

// Ambil data reservasi dan pembayaran milik pengguna.
$stmtData = $koneksi->prepare(
    'SELECT
        r.id_reservasi,
        r.kode_booking,
        r.total_sewa,
        r.status_reservasi,
        p.referensi_qris,
        p.nominal,
        p.status_pembayaran,
        p.dibayar_pada
     FROM reservasi r
     INNER JOIN pembayaran p
        ON p.id_reservasi = r.id_reservasi
     WHERE r.id_reservasi = ?
       AND r.id_pengguna = ?
     LIMIT 1'
);

$stmtData->bind_param(
    'ii',
    $idReservasi,
    $idPengguna
);

$stmtData->execute();

$reservasi = $stmtData->get_result()->fetch_assoc();

$stmtData->close();

if (!$reservasi) {
    http_response_code(404);
    exit('Data reservasi atau pembayaran tidak ditemukan.');
}

$statusPembayaran = (string) $reservasi['status_pembayaran'];

$nominal = (float) $reservasi['nominal'];

$kodeBooking = (string) $reservasi['kode_booking'];

$referensiQris = (string) $reservasi['referensi_qris'];

$berhasil = $statusPembayaran === 'berhasil';
$bolehBayar = !$berhasil
    && $statusPembayaran === 'menunggu'
    && $reservasi['status_reservasi'] === 'menunggu_persetujuan';

$sudahDikonfirmasi = isset($_GET['lunas'])
    && $_GET['lunas'] === '1'
    && $berhasil;

// Pola QR dekoratif untuk simulasi.
// Ini bukan QR pembayaran sungguhan.
function qrisCell(int $x, int $y): bool
{
    $finderPositions = [
        [0, 0],
        [22, 0],
        [0, 22]
    ];

    foreach ($finderPositions as [$fx, $fy]) {
        if (
            $x >= $fx && $x < $fx + 7
            && $y >= $fy && $y < $fy + 7
        ) {
            $dx = $x - $fx;
            $dy = $y - $fy;

            if (
                $dx === 0 || $dx === 6
                || $dy === 0 || $dy === 6
            ) {
                return true;
            }

            if (
                $dx >= 2 && $dx <= 4
                && $dy >= 2 && $dy <= 4
            ) {
                return true;
            }

            return false;
        }
    }

    // Pola kotak dekoratif yang konsisten.
    $nilai = ($x * 17 + $y * 31 + $x * $y * 7) % 11;

    return $nilai < 5;
}
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Pembayaran QRIS | CAMPORA</title>

    <style>
        :root {
            --ink: #142030;
            --plum: #732553;
            --pink: #ff5c8d;
            --paper: #f7eee6;
            --card: #fff8f1;
            --muted: #756a70;
            --border: #e7d8cc;

            font-family: "Segoe UI", Arial, sans-serif;
            color: var(--ink);
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: var(--paper);
        }

        a {
            color: inherit;
            text-decoration: none;
        }

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 16px;
            padding: 18px clamp(20px, 5vw, 70px);
            background: var(--card);
            border-bottom: 1px solid var(--border);
        }

        .brand {
            color: var(--plum);
            font-size: 20px;
            font-weight: 900;
        }

        .back {
            color: var(--plum);
            font-size: 14px;
            font-weight: 700;
        }

        main {
            width: min(760px, calc(100% - 32px));
            margin: 38px auto 60px;
        }

        h1 {
            margin: 0;
            font-size: clamp(28px, 4vw, 40px);
            letter-spacing: -.04em;
        }

        .intro {
            margin: 10px 0 24px;
            color: var(--muted);
            line-height: 1.6;
        }

        .panel {
            padding: 26px;
            border: 1px solid var(--border);
            border-radius: 22px;
            background: var(--card);
            box-shadow: 0 12px 32px #1420300d;
        }

        .payment-layout {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 25px;
            align-items: center;
        }

        .payment-info h2 {
            margin: 0 0 12px;
            font-size: 20px;
        }

        .amount-label {
            color: var(--muted);
            font-size: 13px;
        }

        .amount {
            margin: 6px 0 20px;
            color: var(--plum);
            font-size: clamp(27px, 4vw, 36px);
            font-weight: 900;
            overflow-wrap: anywhere;
        }

        .detail {
            margin: 10px 0;
            font-size: 14px;
            line-height: 1.6;
            overflow-wrap: anywhere;
        }

        .detail span {
            color: var(--muted);
        }

        .qris-area {
            display: grid;
            justify-items: center;
            gap: 12px;
        }

        .qris-card {
            width: min(100%, 270px);
            padding: 18px;
            border: 1px solid var(--border);
            border-radius: 18px;
            background: white;
            text-align: center;
        }

        .qris-title {
            margin-bottom: 12px;
            color: var(--plum);
            font-size: 19px;
            font-weight: 900;
            letter-spacing: 1px;
        }

        .qris-grid {
            display: grid;
            grid-template-columns: repeat(29, 1fr);
            gap: 1px;
            width: 100%;
            aspect-ratio: 1;
            padding: 7px;
            background: white;
        }

        .qris-cell {
            background: white;
        }

        .qris-cell.dark {
            background: #142030;
        }

        .qris-caption {
            margin-top: 12px;
            color: var(--muted);
            font-size: 11px;
            line-height: 1.5;
        }

        .sim-badge {
            display: inline-block;
            padding: 7px 12px;
            border-radius: 999px;
            background: #f8e8c9;
            color: #80541c;
            font-size: 12px;
            font-weight: 800;
        }

        .notice {
            margin-bottom: 18px;
            padding: 14px 16px;
            border-radius: 12px;
            background: #f8e8c9;
            color: #80541c;
            font-size: 14px;
            line-height: 1.6;
        }

        .notice.success {
            background: #e0f2e7;
            color: #24633d;
        }

        .notice.error {
            background: #f8dfe5;
            color: #873c4e;
        }

        .actions {
            margin-top: 25px;
            display: grid;
            gap: 12px;
        }

        .button {
            display: flex;
            justify-content: center;
            align-items: center;
            width: 100%;
            min-height: 49px;
            padding: 12px 18px;
            border: 0;
            border-radius: 999px;
            background: var(--pink);
            color: var(--ink);
            font: inherit;
            font-size: 14px;
            font-weight: 850;
            cursor: pointer;
        }

        .button.secondary {
            border: 1px solid var(--border);
            background: white;
        }

        .button:hover {
            filter: brightness(.97);
        }

        .small-note {
            margin-top: 15px;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.6;
        }

        @media (max-width: 650px) {
            .payment-layout {
                grid-template-columns: 1fr;
            }

            .qris-area {
                order: -1;
            }

            .panel {
                padding: 20px;
            }
        }
    </style>
</head>

<body>
<header class="topbar">
    <a class="brand" href="../../index.php">CAMPORA</a>

    <a class="back" href="index.php">
        ← Reservasi Saya
    </a>
</header>

<main>
    <h1>Pembayaran reservasi</h1>

    <p class="intro">
        Selesaikan pembayaran untuk melanjutkan pengajuan reservasi.
    </p>

    <?php if ($error !== ''): ?>
        <div class="notice error" role="alert">
            <?= qrisEscape($error) ?>
        </div>
    <?php endif; ?>

    <?php if ($sudahDikonfirmasi): ?>
        <div class="notice success">
            Pembayaran berhasil dikonfirmasi.
            Reservasimu sedang menunggu persetujuan admin.
        </div>
    <?php elseif ($berhasil): ?>
        <div class="notice success">
            Pembayaran untuk reservasi ini sudah berhasil.
            Lihat status reservasi terkini pada ringkasan di bawah.
        </div>
    <?php elseif ($bolehBayar): ?>
        <div class="notice">
            Silakan konfirmasi pembayaran QRIS simulasi di bawah.
        </div>
    <?php else: ?>
        <div class="notice error">
            Reservasi ini tidak dapat dibayar lagi.
        </div>
    <?php endif; ?>

    <section class="panel">
        <div class="payment-layout">
            <div class="payment-info">
                <h2>Ringkasan pembayaran</h2>

                <div class="amount-label">
                    Total pembayaran
                </div>

                <div class="amount">
                    <?= qrisRupiah($nominal) ?>
                </div>

                <p class="detail">
                    <span>Kode booking</span><br>
                    <strong><?= qrisEscape($kodeBooking) ?></strong>
                </p>

                <p class="detail">
                    <span>Referensi pembayaran</span><br>
                    <strong><?= qrisEscape($referensiQris) ?></strong>
                </p>

                <p class="detail">
                    <span>Status pembayaran</span><br>
                    <strong>
                        <?= qrisEscape(
                            $statusPembayaran === 'berhasil'
                                ? 'Berhasil'
                                : 'Menunggu pembayaran'
                        ) ?>
                    </strong>
                </p>

                <p class="detail">
                    <span>Status reservasi</span><br>
                    <strong>
                        <?= qrisEscape(
                            str_replace(
                                '_',
                                ' ',
                                ucfirst((string) $reservasi['status_reservasi'])
                            )
                        ) ?>
                    </strong>
                </p>
            </div>

            <div class="qris-area">
                <div class="sim-badge">
                    PEMBAYARAN QRIS
                </div>

                <div class="qris-card">
                    <div class="qris-title">CAMPORA</div>

                    <div class="qris-grid" aria-label="Ilustrasi QRIS">
                        <?php for ($y = 0; $y < 29; $y++): ?>
                            <?php for ($x = 0; $x < 29; $x++): ?>
                                <span class="qris-cell <?= qrisCell($x, $y) ? 'dark' : '' ?>"></span>
                            <?php endfor; ?>
                        <?php endfor; ?>
                    </div>

                    <div class="qris-caption">
                        QR ilustrasi untuk pembayaran.
                        Tidak dapat dipindai untuk transaksi sungguhan.
                    </div>
                </div>
            </div>
        </div>

        <?php if ($bolehBayar): ?>
            <form method="post" class="actions">
                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= qrisEscape($csrfToken) ?>"
                >

                <button class="button" type="submit">
                    Konfirmasi Pembayaran
                </button>
            </form>
        <?php else: ?>
            <div class="actions">
                <a class="button" href="index.php">
                    Kembali ke Reservasi Saya
                </a>
            </div>
        <?php endif; ?>

        <p class="small-note">
            Halaman pembayaran ini digunakan 
            untuk demonstrasi alur reservasi CAMPORA.
        </p>
    </section>
</main>
<?php
require_once dirname(__DIR__, 2) . '/includes/user/footer.php';
?>