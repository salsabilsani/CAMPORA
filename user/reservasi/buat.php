<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

require_once dirname(__DIR__, 2) . '/includes/akses.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$user = wajibRole($koneksi, ['user']);
$idPengguna = (int) $user['id_pengguna'];

function buatEscape($value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function buatRupiah($value): string
{
    return 'Rp' . number_format((float) $value, 0, ',', '.');
}

// Ambil jenis item dan ID dari URL.
$jenis = $_GET['jenis'] ?? '';

$idItem = filter_var(
    $_GET['id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if (!in_array($jenis, ['alat', 'paket'], true) || $idItem === false) {
    header('Location: ../../index.php#katalog', true, 303);
    exit;
}

// Ambil item aktif dari database.
if ($jenis === 'alat') {
    $stmtItem = $koneksi->prepare(
        'SELECT
            id_alat AS id_item,
            nama_alat AS nama,
            tarif_harian AS tarif,
            deskripsi
         FROM alat
         WHERE id_alat = ? AND aktif = 1'
    );
} else {
    $stmtItem = $koneksi->prepare(
        'SELECT
            id_paket AS id_item,
            nama_paket AS nama,
            tarif_harian AS tarif,
            deskripsi
         FROM paket
         WHERE id_paket = ? AND aktif = 1'
    );
}

$stmtItem->bind_param('i', $idItem);
$stmtItem->execute();

$item = $stmtItem->get_result()->fetch_assoc();

$stmtItem->close();

if (!$item) {
    http_response_code(404);
    exit('Perlengkapan tidak ditemukan atau sudah tidak aktif.');
}

// Ambil nomor telepon akun jika tersedia.
$stmtUser = $koneksi->prepare(
    'SELECT no_telepon
     FROM pengguna
     WHERE id_pengguna = ?'
);

$stmtUser->bind_param('i', $idPengguna);
$stmtUser->execute();

$dataUser = $stmtUser->get_result()->fetch_assoc();

$stmtUser->close();

// Data awal formulir.
$namaKontak = (string) $user['nama'];
$emailKontak = (string) $user['email'];
$teleponKontak = (string) ($dataUser['no_telepon'] ?? '');

$tanggalMulai = date('Y-m-d');
$tanggalAkhir = date('Y-m-d');

$jumlah = 1;
$error = '';
$total = 0;
$hari = 1;

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// CSRF token.
if (
    empty($_SESSION['csrf_user_reservasi'])
    || !is_string($_SESSION['csrf_user_reservasi'])
) {
    $_SESSION['csrf_user_reservasi'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_user_reservasi'];


/**
 * Alokasikan unit fisik untuk item reservasi berdasarkan tanggal.
 * $komponen berisi id_alat dan jumlah alat yang dibutuhkan per item.
 */
function buatAlokasikanUnit(
    mysqli $koneksi,
    int $idReservasi,
    int $idDetail,
    array $komponen,
    int $jumlahPesan,
    string $tanggalMulai,
    string $tanggalAkhir
): void {
    // Urutkan agar transaksi paket mengunci stok dalam urutan konsisten.
    usort(
        $komponen,
        static fn(array $a, array $b): int =>
            (int) $a['id_alat'] <=> (int) $b['id_alat']
    );

    foreach ($komponen as $komponenAlat) {
        $idAlatKomponen = (int) $komponenAlat['id_alat'];
        $jumlahPerItem = (int) $komponenAlat['jumlah'];
        $dibutuhkan = $jumlahPerItem * $jumlahPesan;

        if ($idAlatKomponen < 1 || $jumlahPerItem < 1 || $dibutuhkan < 1) {
            throw new RuntimeException('Komposisi alat pada item tidak valid.');
        }

        // Kunci seluruh unit layak dari jenis alat ini agar dua booking
        // bersamaan tidak memilih unit yang sama.
        $stmtKunci = $koneksi->prepare(
            "SELECT id_unit
             FROM unit_alat
             WHERE id_alat = ?
               AND status_fisik = 'layak'
               AND dinonaktifkan_pada IS NULL
             ORDER BY id_unit
             FOR UPDATE"
        );
        $stmtKunci->bind_param('i', $idAlatKomponen);
        $stmtKunci->execute();
        $stmtKunci->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmtKunci->close();

        // Hitung kebutuhan reservasi lama yang belum punya alokasi unit.
        // Ini penting karena dump database masih memiliki booking lama
        // yang detailnya tercatat tetapi belum masuk alokasi_unit.
        $stmtLegacy = $koneksi->prepare(
            "SELECT COALESCE(
                 SUM(
                     GREATEST(
                         CASE
                             WHEN dr.id_alat = ? AND dr.id_paket IS NULL
                                 THEN dr.jumlah
                             WHEN dr.id_paket IS NOT NULL
                                 THEN dr.jumlah * dp.jumlah
                             ELSE 0
                         END
                         - COALESCE(alloc.jumlah_teralokasi, 0),
                         0
                     )
                 ),
                 0
             ) AS kebutuhan_lama
             FROM detail_reservasi dr
             INNER JOIN reservasi r
                 ON r.id_reservasi = dr.id_reservasi
             LEFT JOIN detail_paket dp
                 ON dp.id_paket = dr.id_paket
                AND dp.id_alat = ?
             LEFT JOIN (
                 SELECT
                     au.id_detail,
                     ua.id_alat,
                     COUNT(*) AS jumlah_teralokasi
                 FROM alokasi_unit au
                 INNER JOIN unit_alat ua
                     ON ua.id_unit = au.id_unit
                 WHERE au.dilepas_pada IS NULL
                 GROUP BY au.id_detail, ua.id_alat
             ) alloc
                 ON alloc.id_detail = dr.id_detail
                AND alloc.id_alat = ?
             WHERE r.id_reservasi <> ?
               AND r.status_reservasi IN (
                   'menunggu_persetujuan',
                   'confirmed',
                   'diambil',
                   'pengembalian'
               )
               AND r.tanggal_mulai <= ?
               AND r.tanggal_akhir >= ?
               AND (
                   (dr.id_alat = ? AND dr.id_paket IS NULL)
                   OR (dr.id_paket IS NOT NULL AND dp.id_alat = ?)
               )"
        );
        $stmtLegacy->bind_param(
            'iiiissii',
            $idAlatKomponen,
            $idAlatKomponen,
            $idAlatKomponen,
            $idReservasi,
            $tanggalAkhir,
            $tanggalMulai,
            $idAlatKomponen,
            $idAlatKomponen
        );
        $stmtLegacy->execute();
        $legacyRow = $stmtLegacy->get_result()->fetch_assoc();
        $stmtLegacy->close();

        $kebutuhanLama = (int) ($legacyRow['kebutuhan_lama'] ?? 0);
        $totalDicari = $dibutuhkan + $kebutuhanLama;

        // Unit yang sudah dialokasikan tidak bisa dipakai lagi pada
        // rentang tanggal yang bertumpang tindih.
        $stmtTersedia = $koneksi->prepare(
            "SELECT ua.id_unit
             FROM unit_alat ua
             WHERE ua.id_alat = ?
               AND ua.status_fisik = 'layak'
               AND ua.dinonaktifkan_pada IS NULL
               AND NOT EXISTS (
                   SELECT 1
                   FROM alokasi_unit au
                   INNER JOIN reservasi r
                       ON r.id_reservasi = au.id_reservasi
                   WHERE au.id_unit = ua.id_unit
                     AND au.dilepas_pada IS NULL
                     AND r.status_reservasi IN (
                         'menunggu_persetujuan',
                         'confirmed',
                         'diambil',
                         'pengembalian'
                     )
                     AND r.tanggal_mulai <= ?
                     AND r.tanggal_akhir >= ?
               )
             ORDER BY ua.id_unit
             LIMIT ?"
        );
        $stmtTersedia->bind_param(
            'issi',
            $idAlatKomponen,
            $tanggalAkhir,
            $tanggalMulai,
            $totalDicari
        );
        $stmtTersedia->execute();
        $unitTersedia = $stmtTersedia
            ->get_result()
            ->fetch_all(MYSQLI_ASSOC);
        $stmtTersedia->close();

        if (count($unitTersedia) < $totalDicari) {
            throw new RuntimeException(
                'Stok tidak mencukupi untuk tanggal sewa yang dipilih. ' .
                'Silakan kurangi jumlah unit atau pilih tanggal lain.'
            );
        }

        // Sisihkan unit secara konsisten untuk booking lama yang belum
        // tercatat di alokasi_unit; alokasikan sisanya ke booking baru.
        $unitUntukBookingBaru = array_slice(
            $unitTersedia,
            $kebutuhanLama,
            $dibutuhkan
        );

        $stmtAlokasi = $koneksi->prepare(
            'INSERT INTO alokasi_unit (
                id_reservasi,
                id_detail,
                id_unit
            ) VALUES (?, ?, ?)'
        );

        foreach ($unitUntukBookingBaru as $unit) {
            $idUnit = (int) $unit['id_unit'];
            $stmtAlokasi->bind_param(
                'iii',
                $idReservasi,
                $idDetail,
                $idUnit
            );
            $stmtAlokasi->execute();
        }

        $stmtAlokasi->close();
    }
}

// Proses pengajuan reservasi.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $tokenForm = $_POST['csrf_token'] ?? '';

    if (
        !is_string($tokenForm)
        || !hash_equals($csrfToken, $tokenForm)
    ) {
        $error = 'Sesi formulir tidak valid. Muat ulang halaman.';
    } else {
        $namaKontak = trim(
            (string) ($_POST['nama_kontak'] ?? '')
        );

        $emailKontak = trim(
            (string) ($_POST['email_kontak'] ?? '')
        );

        $teleponKontak = trim(
            (string) ($_POST['telepon_kontak'] ?? '')
        );

        $tanggalMulai = trim(
            (string) ($_POST['tanggal_mulai'] ?? '')
        );

        $tanggalAkhir = trim(
            (string) ($_POST['tanggal_akhir'] ?? '')
        );

        $jumlahInput = filter_var(
            $_POST['jumlah'] ?? null,
            FILTER_VALIDATE_INT,
            [
                'options' => [
                    'min_range' => 1,
                    'max_range' => 50
                ]
            ]
        );

        $validMulai = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $tanggalMulai
        );

        $validAkhir = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $tanggalAkhir
        );

        // Validasi data kontak.
        if (
            $namaKontak === ''
            || strlen($namaKontak) > 100
            || !filter_var($emailKontak, FILTER_VALIDATE_EMAIL)
            || strlen($emailKontak) > 190
            || $teleponKontak === ''
            || strlen($teleponKontak) > 24
        ) {
            $error = 'Periksa kembali nama, email, dan nomor telepon.';
        } elseif (
            !$validMulai
            || !$validAkhir
            || $validMulai->format('Y-m-d') !== $tanggalMulai
            || $validAkhir->format('Y-m-d') !== $tanggalAkhir
        ) {
            $error = 'Tanggal sewa tidak valid.';
        } elseif (
            $tanggalMulai < date('Y-m-d')
            || $tanggalAkhir < $tanggalMulai
        ) {
            $error = 'Tanggal sewa harus hari ini atau setelahnya, dan tanggal akhir tidak boleh sebelum tanggal mulai.';
        } elseif ($jumlahInput === false) {
            $error = 'Jumlah unit harus antara 1 sampai 50.';
        } else {
            $jumlah = (int) $jumlahInput;

            // Hitung durasi sewa.
            $hari = (int) $validMulai
                ->diff($validAkhir)
                ->days + 1;

            $tarif = (float) $item['tarif'];

            $total = $tarif * $jumlah * $hari;

            // Batas pengembalian pukul 07.00 WIB
            // pada hari setelah tanggal akhir sewa.
            $batasKembali = $validAkhir
                ->modify('+1 day')
                ->setTime(7, 0)
                ->format('Y-m-d H:i:s');

            // Buat kode booking dan referensi QRIS simulasi.
            $kodeBooking = 'CMP-' . date('ymd')
                . '-' . strtoupper(bin2hex(random_bytes(4)));

            $referensiQris = 'QRIS-CMP-'
                . strtoupper(bin2hex(random_bytes(6)));

            $idAlat = $jenis === 'alat'
                ? (int) $idItem
                : null;

            $idPaket = $jenis === 'paket'
                ? (int) $idItem
                : null;

            try {
                $koneksi->begin_transaction();

                // 1. Simpan data reservasi.
                $stmtReservasi = $koneksi->prepare(
                    "INSERT INTO reservasi (
                        kode_booking,
                        id_pengguna,
                        nama_kontak,
                        email_kontak,
                        telepon_kontak,
                        tanggal_mulai,
                        tanggal_akhir,
                        batas_kembali,
                        total_sewa,
                        status_reservasi
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'menunggu_persetujuan')"
                );

                $stmtReservasi->bind_param(
                    'sissssssd',
                    $kodeBooking,
                    $idPengguna,
                    $namaKontak,
                    $emailKontak,
                    $teleponKontak,
                    $tanggalMulai,
                    $tanggalAkhir,
                    $batasKembali,
                    $total
                );

                $stmtReservasi->execute();

                $idReservasi = (int) $koneksi->insert_id;

                $stmtReservasi->close();

                // 2. Simpan detail item reservasi.
                $namaItem = (string) $item['nama'];
                $subtotal = $total;

                $stmtDetail = $koneksi->prepare(
                    'INSERT INTO detail_reservasi (
                        id_reservasi,
                        id_alat,
                        id_paket,
                        nama_item_saat_pesan,
                        jumlah,
                        tarif_harian_saat_pesan,
                        subtotal
                    ) VALUES (?, ?, ?, ?, ?, ?, ?)'
                );

                $stmtDetail->bind_param(
                    'iiisidd',
                    $idReservasi,
                    $idAlat,
                    $idPaket,
                    $namaItem,
                    $jumlah,
                    $tarif,
                    $subtotal
                );

                $stmtDetail->execute();
                $idDetail = (int) $koneksi->insert_id;
                $stmtDetail->close();

                // 3. Cek dan alokasikan unit fisik untuk tanggal reservasi.
                if ($jenis === 'alat') {
                    $komponenAlat = [
                        [
                            'id_alat' => (int) $idItem,
                            'jumlah' => 1
                        ]
                    ];
                } else {
                    $stmtKomponen = $koneksi->prepare(
                        'SELECT id_alat, jumlah
                         FROM detail_paket
                         WHERE id_paket = ?
                         ORDER BY id_alat'
                    );
                    $stmtKomponen->bind_param('i', $idItem);
                    $stmtKomponen->execute();
                    $komponenAlat = $stmtKomponen
                        ->get_result()
                        ->fetch_all(MYSQLI_ASSOC);
                    $stmtKomponen->close();

                    if (!$komponenAlat) {
                        throw new RuntimeException(
                            'Paket ini belum memiliki komposisi alat.'
                        );
                    }
                }

                buatAlokasikanUnit(
                    $koneksi,
                    $idReservasi,
                    $idDetail,
                    $komponenAlat,
                    $jumlah,
                    $tanggalMulai,
                    $tanggalAkhir
                );

                // 4. Simpan pembayaran QRIS simulasi.
                // Status masih menunggu karena pengguna
                // belum melakukan konfirmasi pembayaran.
                $nominalBayar = $total;

                $stmtBayar = $koneksi->prepare(
                    "INSERT INTO pembayaran (
                        id_reservasi,
                        referensi_qris,
                        nominal,
                        status_pembayaran,
                        dibayar_pada,
                        deposit
                    ) VALUES (?, ?, ?, 'menunggu', NULL, 0)"
                );

                $stmtBayar->bind_param(
                    'isd',
                    $idReservasi,
                    $referensiQris,
                    $nominalBayar
                );

                $stmtBayar->execute();
                $stmtBayar->close();

                // Simpan semua data jika berhasil.
                $koneksi->commit();

                // Arahkan pengguna ke halaman QRIS simulasi.
                header(
                    'Location: qris.php?id=' . $idReservasi,
                    true,
                    303
                );

                exit;
            } catch (Throwable $exception) {
                $koneksi->rollback();

                if ($exception instanceof RuntimeException) {
                    $error = $exception->getMessage();
                } else {
                    $error = 'Reservasi gagal disimpan. Silakan coba lagi.';
                }
            }
        }
    }
}

// Data ringkasan untuk ditampilkan.
$tarifItem = (float) $item['tarif'];

$estimasi = $tarifItem * $jumlah * $hari;

$hariIni = date('Y-m-d');
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Form Reservasi | CAMPORA</title>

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
            font-weight: 900;
            font-size: 20px;
        }

        .back {
            color: var(--plum);
            font-weight: 700;
            font-size: 14px;
        }

        main {
            width: min(900px, calc(100% - 32px));
            margin: 35px auto 60px;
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

        .layout {
            display: grid;
            grid-template-columns: 1fr 300px;
            gap: 20px;
            align-items: start;
        }

        .panel {
            padding: 25px;
            border: 1px solid var(--border);
            border-radius: 22px;
            background: var(--card);
            box-shadow: 0 12px 32px #1420300d;
        }

        .panel h2 {
            margin: 0 0 18px;
            font-size: 20px;
        }

        .fields {
            display: grid;
            gap: 15px;
        }

        .dates {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 14px;
        }

        label {
            display: grid;
            gap: 7px;
            font-size: 13px;
            font-weight: 750;
        }

        input {
            width: 100%;
            min-width: 0;
            padding: 12px;
            border: 1px solid #cbbcaf;
            border-radius: 11px;
            background: #fffdf9;
            color: var(--ink);
            font: inherit;
        }

        .summary {
            color: white;
            background: linear-gradient(145deg, var(--ink), #1e3442);
        }

        .summary h2 {
            color: white;
        }

        .summary-name {
            font-size: 17px;
            font-weight: 800;
        }

        .summary-rate {
            margin-top: 5px;
            color: #f2e4df;
            font-size: 13px;
        }

        .total-label {
            margin-top: 25px;
            color: #f2e4df;
            font-size: 13px;
        }

        .total {
            margin-top: 5px;
            font-size: clamp(28px, 4vw, 38px);
            font-weight: 900;
            overflow-wrap: anywhere;
        }

        .summary-detail {
            margin-top: 10px;
            color: #f2e4df;
            font-size: 13px;
            line-height: 1.6;
        }

        .notice {
            margin-bottom: 18px;
            padding: 13px 15px;
            border-radius: 12px;
            background: #f8e8c9;
            color: #80541c;
            font-size: 14px;
            line-height: 1.5;
        }

        .error {
            background: #f8dfe5;
            color: #873c4e;
        }

        .submit {
            width: 100%;
            min-height: 48px;
            margin-top: 20px;
            border: 0;
            border-radius: 999px;
            color: var(--ink);
            background: var(--pink);
            font-weight: 850;
            font-size: 14px;
            cursor: pointer;
        }

        .submit:hover {
            filter: brightness(.97);
        }

        .small-note {
            margin-top: 14px;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.6;
        }

        @media (max-width: 720px) {
            .layout {
                grid-template-columns: 1fr;
            }

            .summary {
                order: -1;
            }
        }

        @media (max-width: 480px) {
            .panel {
                padding: 18px;
            }

            .dates {
                grid-template-columns: 1fr;
            }

            .topbar {
                flex-wrap: wrap;
            }
        }
    </style>
</head>

<body>
<header class="topbar">
    <a class="brand" href="../../index.php">CAMPORA</a>

    <a class="back" href="../../index.php#katalog">
        ← Kembali ke katalog
    </a>
</header>

<main>
    <h1>Form pengajuan reservasi</h1>

    <p class="intro">
        Lengkapi detail penyewaan perlengkapan yang kamu pilih.
    </p>

    <?php if ($error !== ''): ?>
        <div class="notice error" role="alert">
            <?= buatEscape($error) ?>
        </div>
    <?php endif; ?>

    <div class="layout">
        <section class="panel">
            <h2>Data penyewa</h2>

            <form
                method="post"
                action="buat.php?jenis=<?= buatEscape($jenis) ?>&id=<?= (int) $idItem ?>"
            >
                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= buatEscape($csrfToken) ?>"
                >

                <div class="fields">
                    <label>
                        Nama kontak

                        <input
                            type="text"
                            name="nama_kontak"
                            maxlength="100"
                            required
                            value="<?= buatEscape($namaKontak) ?>"
                        >
                    </label>

                    <label>
                        Email

                        <input
                            type="email"
                            name="email_kontak"
                            maxlength="190"
                            required
                            value="<?= buatEscape($emailKontak) ?>"
                        >
                    </label>

                    <label>
                        Nomor telepon

                        <input
                            type="tel"
                            name="telepon_kontak"
                            maxlength="24"
                            required
                            value="<?= buatEscape($teleponKontak) ?>"
                        >
                    </label>

                    <div class="dates">
                        <label>
                            Mulai sewa

                            <input
                                type="date"
                                name="tanggal_mulai"
                                min="<?= buatEscape($hariIni) ?>"
                                required
                                value="<?= buatEscape($tanggalMulai) ?>"
                            >
                        </label>

                        <label>
                            Tanggal akhir sewa

                            <input
                                type="date"
                                name="tanggal_akhir"
                                min="<?= buatEscape($hariIni) ?>"
                                required
                                value="<?= buatEscape($tanggalAkhir) ?>"
                            >
                        </label>
                    </div>

                    <label>
                        Jumlah unit

                        <input
                            type="number"
                            name="jumlah"
                            min="1"
                            max="50"
                            step="1"
                            required
                            value="<?= (int) $jumlah ?>"
                        >
                    </label>
                </div>

                <button class="submit" type="submit">
                    Ajukan Reservasi
                </button>

                <p class="small-note">
                    Pengajuan reservasi akan diproses oleh admin.
                    Silakan pantau status pesanan melalui halaman
                    Reservasi Saya untuk mengetahui konfirmasi reservasi.
                </p>
            </form>
        </section>

        <aside class="panel summary">
            <h2>Ringkasan pesanan</h2>

            <div class="summary-name">
                <?= buatEscape($item['nama']) ?>
            </div>

            <div class="summary-rate">
                <?= buatRupiah($tarifItem) ?> / unit / hari
            </div>

            <div class="total-label">
                Estimasi biaya sewa
            </div>

            <div class="total" id="total">
                <?= buatRupiah($estimasi) ?>
            </div>

            <p class="summary-detail" id="detail">
                <?= (int) $jumlah ?> unit ×
                <?= (int) $hari ?> hari
            </p>

            <p class="summary-detail">
                Batas pengembalian: pukul 07.00 WIB pada hari
                setelah tanggal akhir sewa.
            </p>
        </aside>
    </div>
</main>

<script>
    const rate = <?= json_encode($tarifItem) ?>;

    const qty = document.querySelector('[name="jumlah"]');
    const start = document.querySelector('[name="tanggal_mulai"]');
    const end = document.querySelector('[name="tanggal_akhir"]');

    const total = document.getElementById('total');
    const detail = document.getElementById('detail');

    const rupiah = new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0
    });

    function updateTotal() {
        end.min = start.value || start.min;

        const jumlah = Number(qty.value);

        const mulai = new Date(start.value + 'T00:00:00');
        const akhir = new Date(end.value + 'T00:00:00');

        if (
            !Number.isFinite(jumlah) ||
            jumlah < 1 ||
            !start.value ||
            !end.value ||
            akhir < mulai
        ) {
            total.textContent = '—';
            detail.textContent = 'Periksa jumlah dan tanggal sewa.';
            return;
        }

        const hari = Math.round(
            (akhir - mulai) / 86400000
        ) + 1;

        total.textContent = rupiah.format(
            rate * jumlah * hari
        );

        detail.textContent = `${jumlah} unit × ${hari} hari`;
    }

    [qty, start, end].forEach(input => {
        input.addEventListener('input', updateTotal);
        input.addEventListener('change', updateTotal);
    });

    updateTotal();
</script>
<?php
require_once dirname(__DIR__, 2) . '/includes/user/footer.php';
?>