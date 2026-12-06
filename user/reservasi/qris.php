<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);

require_once $root . '/includes/akses.php';

date_default_timezone_set('Asia/Jakarta');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$user = wajibRole($koneksi, ['user']);

$idPengguna = (int) $user['id_pengguna'];

header('Cache-Control: no-store');

// ==================================================
// HELPER
// ==================================================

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
    return 'Rp' . number_format(
        (float) $value,
        0,
        ',',
        '.'
    );
}

// ==================================================
// ID RESERVASI
// ==================================================

$idReservasi = filter_var(
    $_GET['id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if (!$idReservasi) {

    header('Location: index.php', true, 303);

    exit;
}

// ==================================================
// CSRF TOKEN
// ==================================================

if (
    empty($_SESSION['csrf_qris'])
    || !is_string($_SESSION['csrf_qris'])
) {

    $_SESSION['csrf_qris'] =
        bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_qris'];

$error = '';

// ==================================================
// KONFIRMASI PEMBAYARAN
// ==================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $tokenForm = $_POST['csrf_token'] ?? '';

    if (
        !is_string($tokenForm)
        || !hash_equals($csrfToken, $tokenForm)
    ) {

        $error =
            'Sesi pembayaran tidak valid. '
            . 'Silakan muat ulang halaman.';

    } else {

        try {

            $berhasil = camporaKonfirmasiQris(
                $koneksi,
                $idReservasi,
                $idPengguna
            );

            if ($berhasil) {

                header(
                    'Location: qris.php?id='
                    . $idReservasi
                    . '&lunas=1',
                    true,
                    303
                );

                exit;
            }

            $error =
                'Pembayaran tidak dapat dikonfirmasi. '
                . 'Periksa status dan batas waktu pembayaran.';

        } catch (Throwable $e) {

            error_log(
                'CAMPORA QRIS: '
                . $e->getMessage()
            );

            $error =
                'Konfirmasi pembayaran gagal. '
                . 'Silakan coba kembali.';
        }
    }
}

// ==================================================
// DATA RESERVASI MILIK USER
// ==================================================

$menit = CAMPORA_BATAS_BAYAR;

$stmt = $koneksi->prepare("
    SELECT
        r.id_reservasi,
        r.kode_booking,
        r.total_sewa,
        r.status_reservasi,
        r.dibuat_pada,

        p.referensi_qris,
        p.nominal,
        p.status_pembayaran,
        p.dibayar_pada,

        DATE_ADD(
            r.dibuat_pada,
            INTERVAL $menit MINUTE
        ) AS batas_pembayaran,

        GREATEST(
            TIMESTAMPDIFF(
                SECOND,
                NOW(),
                DATE_ADD(
                    r.dibuat_pada,
                    INTERVAL $menit MINUTE
                )
            ),
            0
        ) AS sisa_detik

    FROM reservasi r

    INNER JOIN pembayaran p
        ON p.id_reservasi = r.id_reservasi

    WHERE r.id_reservasi = ?

    AND r.id_pengguna = ?

    LIMIT 1
");

$stmt->bind_param(
    'ii',
    $idReservasi,
    $idPengguna
);

$stmt->execute();

$reservasi = $stmt->get_result()->fetch_assoc();

$stmt->close();

if (!$reservasi) {

    http_response_code(404);

    exit('Data reservasi tidak ditemukan.');
}

// ==================================================
// STATUS PEMBAYARAN
// ==================================================

$statusPembayaran =
    $reservasi['status_pembayaran'];

$statusReservasi =
    $reservasi['status_reservasi'];

$sisaDetik =
    (int) $reservasi['sisa_detik'];

$berhasil =
    $statusPembayaran === 'berhasil';

$kedaluwarsa =
    $statusPembayaran === 'kedaluwarsa';

$menunggu =
    $statusPembayaran === 'menunggu'

    && $statusReservasi === 'menunggu_persetujuan';

$bolehBayar =
    $menunggu && $sisaDetik > 0;

$sudahDikonfirmasi =

    ($_GET['lunas'] ?? '') === '1'

    && $berhasil;

$labelPembayaran = match ($statusPembayaran) {

    'berhasil' => 'Pembayaran berhasil',

    'kedaluwarsa' => 'Pembayaran kedaluwarsa',

    'menunggu' => 'Menunggu pembayaran',

    default => 'Status tidak diketahui',
};

$labelReservasi = match ($statusReservasi) {

    'menunggu_persetujuan' => $berhasil
        ? 'Menunggu persetujuan'
        : 'Menunggu pembayaran',

    'confirmed' => 'Menunggu pengambilan',

    'diambil' => 'Sedang disewa',

    'pengembalian' => 'Proses pengembalian',

    'selesai' => 'Selesai',

    'ditolak_admin' => 'Ditolak admin',

    'cancelled' => 'Dibatalkan',

    default => 'Status tidak diketahui',
};

// ==================================================
// POLA QRIS ILUSTRASI
// Bukan QR pembayaran sungguhan.
// ==================================================

function qrisCell(int $x, int $y): bool
{
    $finderPositions = [
        [0, 0],
        [22, 0],
        [0, 22]
    ];

    foreach ($finderPositions as [$fx, $fy]) {

        if (
            $x >= $fx
            && $x < $fx + 7
            && $y >= $fy
            && $y < $fy + 7
        ) {

            $dx = $x - $fx;
            $dy = $y - $fy;

            if (
                $dx === 0
                || $dx === 6
                || $dy === 0
                || $dy === 6
            ) {
                return true;
            }

            return
                $dx >= 2
                && $dx <= 4
                && $dy >= 2
                && $dy <= 4;
        }
    }

    return (
        ($x * 17 + $y * 31 + $x * $y * 7) % 11
    ) < 5;
}
?>

<!DOCTYPE html>
<html lang="id">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1">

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

        }

        * {
            box-sizing: border-box;
        }

        body {

            margin: 0;
            min-height: 100vh;

            display: flex;
            flex-direction: column;

            background: var(--paper);
            color: var(--ink);

            font-family:
                "Plus Jakarta Sans",
                "Segoe UI",
                Arial,
                sans-serif;
        }

        a {

            color: inherit;
            text-decoration: none;
        }

        /* NAVBAR */

        .topbar {

            display: flex;
            align-items: center;
            justify-content: space-between;

            gap: 15px;

            padding: 20px clamp(20px, 5vw, 65px);

            color: #fff8f3;

            background: linear-gradient(
                110deg,
                #142030,
                #1e3442,
                #47223e
            );
        }

        .brand {

            font-size: 21px;
            font-weight: 900;
            letter-spacing: 1px;
        }

        .back {

            font-size: 14px;
            font-weight: 700;
        }

        /* HALAMAN */

        main {

            flex: 1;

            width: min(
                800px,
                calc(100% - 32px)
            );

            margin: 35px auto 50px;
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

        /* COUNTDOWN */

        .countdown {

            padding: 18px;

            margin-bottom: 25px;

            border: 1px solid #ead5a8;

            border-radius: 15px;

            background: #f7ead0;

            color: #80501b;

            text-align: center;
        }

        .countdown-label {

            font-size: 14px;
            font-weight: 650;
        }

        .countdown-time {

            margin: 8px 0;

            font-size: 38px;

            font-weight: 850;

            letter-spacing: 2px;

            color: var(--plum);

            font-variant-numeric: tabular-nums;
        }

        .countdown small {

            font-size: 12px;

            line-height: 1.6;
        }

        .countdown.urgent {

            background: #ffe3e7;

            border-color: #e8a8b6;

            color: #a1324d;
        }

        .countdown.urgent .countdown-time {

            color: #b62343;
        }

        /* RINGKASAN PEMBAYARAN */

        .payment-layout {

            display: grid;

            grid-template-columns: 1fr 1fr;

            align-items: center;

            gap: 25px;
        }

        .payment-info h2 {

            margin: 0 0 14px;

            font-size: 21px;
        }

        .amount-label {

            color: var(--muted);

            font-size: 13px;
        }

        .amount {

            margin: 7px 0 22px;

            color: var(--plum);

            font-size: clamp(29px, 4vw, 38px);

            font-weight: 900;

            overflow-wrap: anywhere;
        }

        .detail {

            margin: 13px 0;

            font-size: 14px;

            line-height: 1.6;

            overflow-wrap: anywhere;
        }

        .detail span {

            color: var(--muted);
        }

        /* QRIS */

        .qris-area {

            display: grid;

            justify-items: center;

            gap: 12px;
        }

        .qris-card {

            width: min(100%, 280px);

            padding: 18px;

            border: 1px solid var(--border);

            border-radius: 18px;

            background: white;

            text-align: center;
        }

        .qris-title {

            margin-bottom: 15px;

            color: var(--plum);

            font-size: 21px;

            font-weight: 900;

            letter-spacing: 1px;
        }

        .qris-grid {

            display: grid;

            grid-template-columns:
                repeat(29, 1fr);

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

            background: var(--ink);
        }

        .qris-caption {

            margin-top: 14px;

            color: var(--muted);

            font-size: 11px;

            line-height: 1.6;
        }

        .sim-badge {

            padding: 8px 13px;

            border-radius: 999px;

            background: #f7ead0;

            color: #80501b;

            font-size: 12px;

            font-weight: 800;
        }

        .qris-inactive {

            opacity: .2;

            pointer-events: none;
        }

        /* STATUS PEMBAYARAN SELESAI */

        .payment-state {

            width: 100%;

            padding: 30px 15px;

            text-align: center;

            border-radius: 16px;

            background: #f7eee6;
        }

        .state-icon {

            display: grid;

            place-items: center;

            width: 75px;

            height: 75px;

            margin: 0 auto 16px;

            border-radius: 50%;

            font-size: 39px;

            font-weight: 750;
        }

        .payment-state.success .state-icon {

            color: #215a47;

            background: #e0efe7;
        }

        .payment-state.expired .state-icon {

            color: #a1324d;

            background: #ffe3e7;
        }

        .payment-state h3 {

            margin: 0 0 10px;

            font-size: 19px;
        }

        .payment-state p {

            margin: 0;

            color: var(--muted);

            font-size: 13px;

            line-height: 1.7;
        }

        /* NOTIFIKASI */

        .notice {

            padding: 15px 18px;

            margin-bottom: 20px;

            border-radius: 13px;

            font-size: 14px;

            line-height: 1.7;

            background: #f7ead0;

            color: #80501b;
        }

        .notice.success {

            background: #e0efe7;

            color: #215a47;
        }

        .notice.error {

            background: #ffe3e7;

            color: #a1324d;
        }

        /* TOMBOL */

        .actions {

            display: grid;

            gap: 12px;

            margin-top: 25px;
        }

        .button {

            display: flex;

            align-items: center;

            justify-content: center;

            width: 100%;

            min-height: 48px;

            padding: 12px 18px;

            border: 0;

            border-radius: 999px;

            color: var(--ink);

            background: linear-gradient(
                145deg,
                #ff9bb8,
                #ff5c8d
            );

            font: inherit;

            font-size: 14px;

            font-weight: 800;

            cursor: pointer;
        }

        .button.secondary {

            border: 1px solid var(--border);

            background: white;
        }

        .button:hover {

            filter: brightness(.97);
        }

        .button:disabled {

            background: #e3d5ce;

            color: #9b8f8f;

            cursor: not-allowed;
        }

        .small-note {

            margin-top: 16px;

            font-size: 12px;

            line-height: 1.7;

            color: var(--muted);
        }

        /* RESPONSIVE */

        @media (max-width: 650px) {

            .payment-layout {

                grid-template-columns: 1fr;
            }

            .qris-area {

                order: -1;
            }

            .panel {

                padding: 18px;
            }

            .countdown-time {

                font-size: 32px;
            }
        }

    </style>

</head>

<body>

<header class="topbar">

    <a class="brand" href="../../index.php">

        CAMPORA

    </a>

    <a class="back" href="index.php">

        ← Reservasi Saya

    </a>

</header>

<main>

    <h1>Pembayaran reservasi</h1>

    <p class="intro">

        Selesaikan pembayaran untuk melanjutkan
        pengajuan reservasi.

    </p>

    <!-- NOTIFIKASI -->

    <?php if ($error !== ''): ?>

        <div class="notice error" role="alert">

            <?= qrisEscape($error) ?>

        </div>

    <?php endif; ?>

    <?php if ($sudahDikonfirmasi): ?>

        <div class="notice success">

            Pembayaran berhasil dikonfirmasi.
            Silakan pantau status reservasi pada
            halaman Reservasi Saya.

        </div>

    <?php elseif ($berhasil): ?>

        <div class="notice success">

            Pembayaran untuk reservasi ini
            sudah berhasil dikonfirmasi.

        </div>

    <?php elseif ($kedaluwarsa): ?>

        <div class="notice error">

            Batas waktu pembayaran telah habis.
            Reservasi dibatalkan otomatis
            dan alokasi perlengkapan telah dilepas.

        </div>

    <?php elseif ($bolehBayar): ?>

        <div class="notice">

            Silakan konfirmasi pembayaran QRIS simulasi
            sebelum batas waktu berakhir.

        </div>

    <?php else: ?>

        <div class="notice error">

            Reservasi ini tidak dapat dibayar lagi.

        </div>

    <?php endif; ?>

    <section class="panel">

        <!-- COUNTDOWN PEMBAYARAN -->

        <?php if ($menunggu): ?>

            <div class="countdown" id="countdownBox">

                <div class="countdown-label" id="countdownLabel">

                    Selesaikan pembayaran dalam

                </div>

                <div
                    class="countdown-time"
                    id="countdown"
                    role="timer"
                >

                    <?= sprintf(
                        '%02d:%02d',
                        intdiv($sisaDetik, 60),
                        $sisaDetik % 60
                    ) ?>

                </div>

                <small>

                    Batas pembayaran:

                    <?= qrisEscape(date(
                        'd/m/Y H:i:s',
                        strtotime(
                            $reservasi['batas_pembayaran']
                        )
                    )) ?>

                    WIB

                </small>

            </div>

        <?php endif; ?>

        <!-- RINGKASAN PEMBAYARAN -->

        <div class="payment-layout">

            <div class="payment-info">

                <h2>Ringkasan pembayaran</h2>

                <div class="amount-label">

                    Total pembayaran

                </div>

                <div class="amount">

                    <?= qrisRupiah(
                        $reservasi['nominal']
                    ) ?>

                </div>

                <p class="detail">

                    <span>Kode booking</span>

                    <br>

                    <strong>

                        <?= qrisEscape(
                            $reservasi['kode_booking']
                        ) ?>

                    </strong>

                </p>

                <p class="detail">

                    <span>Referensi pembayaran</span>

                    <br>

                    <strong>

                        <?= qrisEscape(
                            $reservasi['referensi_qris']
                        ) ?>

                    </strong>

                </p>

                <p class="detail">

                    <span>Status pembayaran</span>

                    <br>

                    <strong>

                        <?= qrisEscape(
                            $labelPembayaran
                        ) ?>

                    </strong>

                </p>

                <p class="detail">

                    <span>Status reservasi</span>

                    <br>

                    <strong>

                        <?= qrisEscape(
                            $labelReservasi
                        ) ?>

                    </strong>

                </p>

            </div>

            <!-- QRIS AKTIF -->

            <?php if ($bolehBayar): ?>

                <div class="qris-area" id="qrisArea">

                    <div class="sim-badge">

                        PEMBAYARAN QRIS

                    </div>

                    <div class="qris-card">

                        <div class="qris-title">

                            CAMPORA

                        </div>

                        <div
                            class="qris-grid"
                            aria-label="Ilustrasi QRIS"
                        >

                            <?php for (
                                $y = 0;
                                $y < 29;
                                $y++
                            ): ?>

                                <?php for (
                                    $x = 0;
                                    $x < 29;
                                    $x++
                                ): ?>

                                    <span class="qris-cell <?= qrisCell(
                                        $x,
                                        $y
                                    ) ? 'dark' : '' ?>"></span>

                                <?php endfor; ?>

                            <?php endfor; ?>

                        </div>

                        <div class="qris-caption">

                            QR ilustrasi untuk pembayaran.
                            Tidak dapat dipindai untuk
                            transaksi sungguhan.

                        </div>

                    </div>

                </div>

            <?php elseif ($berhasil): ?>

                <!-- PEMBAYARAN BERHASIL -->

                <div class="payment-state success">

                    <div class="state-icon">

                        ✓

                    </div>

                    <h3>Pembayaran berhasil</h3>

                    <p>

                        Pembayaran simulasi telah
                        berhasil dikonfirmasi.

                    </p>

                </div>

            <?php else: ?>

                <!-- PEMBAYARAN KEDALUWARSA -->

                <div class="payment-state expired">

                    <div class="state-icon">

                        ×

                    </div>

                    <h3>

                        <?= $kedaluwarsa
                            ? 'Pembayaran kedaluwarsa'
                            : 'QRIS tidak aktif' ?>

                    </h3>

                    <p>

                        Pembayaran untuk reservasi ini
                        tidak dapat dilanjutkan.

                    </p>

                </div>

            <?php endif; ?>

        </div>

        <!-- TOMBOL PEMBAYARAN -->

        <?php if ($bolehBayar): ?>

            <form
                method="POST"
                class="actions"
                id="paymentForm"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= qrisEscape($csrfToken) ?>"
                >

                <button
                    class="button"
                    type="submit"
                    id="confirmButton"
                >

                    Konfirmasi Pembayaran

                </button>

                <a class="button secondary" href="index.php">

                    Kembali ke Reservasi Saya

                </a>

            </form>

        <?php else: ?>

            <div class="actions">

                <a class="button" href="index.php">

                    Kembali ke Reservasi Saya

                </a>

                <?php if ($kedaluwarsa): ?>

                    <a
                        class="button secondary"
                        href="../../index.php#katalog"
                    >

                        Buat Reservasi Baru

                    </a>

                <?php endif; ?>

            </div>

        <?php endif; ?>

        <p class="small-note">

            Pembayaran ini merupakan simulasi untuk
            demonstrasi sistem CAMPORA.

            Tidak ada transaksi uang sungguhan.

        </p>

    </section>

</main>

<!-- COUNTDOWN JAVASCRIPT -->

<?php if ($menunggu): ?>

<script>

(() => {

    const countdown = document.getElementById(
        'countdown'
    );

    const countdownBox = document.getElementById(
        'countdownBox'
    );

    const countdownLabel = document.getElementById(
        'countdownLabel'
    );

    const confirmButton = document.getElementById(
        'confirmButton'
    );

    const qrisArea = document.getElementById(
        'qrisArea'
    );

    const paymentForm = document.getElementById(
        'paymentForm'
    );

    // Sisa waktu berasal dari server.

    const sisaAwal = <?= $sisaDetik ?>;

    const batas = performance.now()
        + (sisaAwal * 1000);

    let interval = null;

    let expired = false;

    function updateCountdown() {

        const sisa = Math.max(

            0,

            Math.ceil(
                (batas - performance.now()) / 1000
            )
        );

        const menit = String(
            Math.floor(sisa / 60)
        ).padStart(2, '0');

        const detik = String(
            sisa % 60
        ).padStart(2, '0');

        countdown.textContent =
            `${menit}:${detik}`;

        // Warna merah jika tersisa satu menit.

        if (sisa <= 60) {

            countdownBox.classList.add('urgent');
        }

        if (sisa <= 0 && !expired) {

            expired = true;

            clearInterval(interval);

            countdownLabel.textContent =
                'Waktu pembayaran habis';

            if (confirmButton) {

                confirmButton.disabled = true;

                confirmButton.textContent =
                    'Pembayaran Kedaluwarsa';
            }

            if (qrisArea) {

                qrisArea.classList.add(
                    'qris-inactive'
                );
            }

            // Muat ulang agar server memproses
            // status kedaluwarsa.

            window.location.replace(
                'qris.php?id=<?= $idReservasi ?>'
            );
        }
    }

    interval = setInterval(
        updateCountdown,
        250
    );

    updateCountdown();

    if (paymentForm) {

        paymentForm.addEventListener(
            'submit',
            event => {

                if (
                    expired
                    || performance.now() >= batas
                ) {

                    event.preventDefault();

                    updateCountdown();

                    return;
                }

                if (confirmButton) {

                    confirmButton.disabled = true;

                    confirmButton.textContent =
                        'Memproses pembayaran...';
                }
            }
        );
    }

    document.addEventListener(
        'visibilitychange',
        () => {

            if (!document.hidden) {

                updateCountdown();
            }
        }
    );

    // Periksa ulang jika halaman dibuka
    // melalui tombol kembali browser.

    window.addEventListener(
        'pageshow',
        event => {

            if (event.persisted) {

                window.location.reload();
            }
        }
    );

})();

</script>

<?php endif; ?>

<?php require $root . '/includes/user/footer.php'; ?>