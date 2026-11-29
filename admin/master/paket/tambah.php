<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

$admin = wajibRole($koneksi, ['admin']);

function teksFormPaket($nilai): string
{
    return htmlspecialchars((string) $nilai, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function inputPaket(string $nama): string
{
    $nilai = $_POST[$nama] ?? '';
    return is_string($nilai) ? trim($nilai) : '';
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$daftarAlat = [];
$gagalMemuat = false;
$error = '';

try {
    $hasil = $koneksi->query("
        SELECT id_alat, nama_alat
        FROM alat
        WHERE aktif = 1
        ORDER BY nama_alat, id_alat
    ");

    while ($baris = $hasil->fetch_assoc()) {
        $daftarAlat[(int) $baris['id_alat']] = $baris['nama_alat'];
    }

    $hasil->free();
} catch (mysqli_sql_exception $exception) {
    error_log('CAMPORA pilihan alat paket: ' . $exception->getMessage());
    $gagalMemuat = true;
    $error = 'Daftar alat gagal dimuat. Silakan muat ulang halaman.';
}

$_SESSION['token_tambah_paket'] ??= bin2hex(random_bytes(32));

$nama = '';
$deskripsi = '';
$tarif = '';
$aktif = true;
$jumlahForm = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$gagalMemuat) {
    $nama = inputPaket('nama');
    $deskripsi = inputPaket('deskripsi');
    $tarif = inputPaket('tarif');
    $aktif = isset($_POST['aktif']);
    $jumlahKirim = $_POST['jumlah'] ?? [];
    $isiPaket = [];
    $dalamTransaksi = false;

    try {
        if (!hash_equals($_SESSION['token_tambah_paket'], inputPaket('token'))) {
            throw new InvalidArgumentException(
                'Form sudah kedaluwarsa atau sudah dikirim. Periksa daftar paket sebelum menyimpan kembali.'
            );
        }

        if (!is_array($jumlahKirim)) {
            throw new InvalidArgumentException('Isi paket gagal dibaca. Silakan pilih alat kembali.');
        }

        // Simpan isian agar jumlah yang diketik tetap muncul saat ada kesalahan.
        foreach ($jumlahKirim as $id => $nilai) {
            if (isset($daftarAlat[$id]) && is_string($nilai)) {
                $jumlahForm[$id] = trim($nilai);
            }
        }

        if (!preg_match('/^.{1,150}$/uD', $nama)) {
            throw new InvalidArgumentException('Nama paket wajib diisi, maksimal 150 karakter.');
        }

        if ($deskripsi === '' || strlen($deskripsi) > 65535) {
            throw new InvalidArgumentException('Isi deskripsi paket dan pastikan panjangnya sesuai.');
        }

        if (!preg_match('/^[0-9]{1,12}$/D', $tarif)) {
            throw new InvalidArgumentException('Tarif harus berupa angka rupiah, maksimal 12 digit.');
        }

        foreach ($jumlahKirim as $id => $nilai) {
            if (!is_string($nilai)) {
                throw new InvalidArgumentException('Jumlah alat tidak valid.');
            }

            $nilai = trim($nilai);

            if ($nilai === '' || $nilai === '0') {
                continue;
            }

            if (!isset($daftarAlat[$id])) {
                throw new InvalidArgumentException(
                    'Salah satu alat yang dipilih sudah tidak tersedia. Periksa isi paket.'
                );
            }

            $jumlah = filter_var($nilai, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => 4294967295],
            ]);

            if ($jumlah === false) {
                throw new InvalidArgumentException(
                    'Jumlah untuk ' . $daftarAlat[$id] . ' harus berupa bilangan bulat positif.'
                );
            }

            $isiPaket[(int) $id] = $jumlah;
        }

        if (!$isiPaket) {
            throw new InvalidArgumentException('Isi jumlah minimal satu alat untuk paket ini.');
        }

        $koneksi->begin_transaction();
        $dalamTransaksi = true;

        // Periksa kembali alat saat menyimpan. Kunci sesuai urutan ID
        // agar dua admin yang menyusun paket membaca alat secara konsisten.
        ksort($isiPaket, SORT_NUMERIC);

        $cekAlat = $koneksi->prepare("
            SELECT aktif
            FROM alat
            WHERE id_alat = ?
            FOR UPDATE
        ");

        $idAlat = 0;
        $cekAlat->bind_param('i', $idAlat);

        foreach (array_keys($isiPaket) as $idAlat) {
            $cekAlat->execute();
            $alat = $cekAlat->get_result()->fetch_assoc();

            if (!$alat || (int) $alat['aktif'] !== 1) {
                throw new InvalidArgumentException(
                    $daftarAlat[$idAlat] . ' sudah tidak aktif. Periksa kembali isi paket.'
                );
            }
        }

        $cekAlat->close();

        $status = $aktif ? 1 : 0;

        $simpanPaket = $koneksi->prepare("
            INSERT INTO paket (nama_paket, deskripsi, tarif_harian, aktif)
            VALUES (?, ?, ?, ?)
        ");
        $simpanPaket->bind_param('sssi', $nama, $deskripsi, $tarif, $status);
        $simpanPaket->execute();
        $idPaket = (int) $koneksi->insert_id;
        $simpanPaket->close();

        $simpanIsi = $koneksi->prepare("
            INSERT INTO detail_paket (id_paket, id_alat, jumlah)
            VALUES (?, ?, ?)
        ");

        $jumlah = 0;
        $simpanIsi->bind_param('iii', $idPaket, $idAlat, $jumlah);

        foreach ($isiPaket as $idAlat => $jumlah) {
            $simpanIsi->execute();
        }

        $simpanIsi->close();

        $idAdmin = (int) $admin['id_pengguna'];
        $ringkasan = sprintf(
            'Menambahkan paket %s dengan %d jenis alat.',
            $nama,
            count($isiPaket)
        );

        $log = $koneksi->prepare("
            INSERT INTO log_aktivitas
                (id_pelaku, aksi, jenis_objek, id_objek, ringkasan)
            VALUES (?, 'tambah_paket', 'paket', ?, ?)
        ");
        $log->bind_param('iis', $idAdmin, $idPaket, $ringkasan);
        $log->execute();
        $log->close();

        $koneksi->commit();
        $dalamTransaksi = false;

        unset($_SESSION['token_tambah_paket']);
        $_SESSION['pesan_paket'] = sprintf(
            '%s berhasil ditambahkan. Status: %s.',
            $nama,
            $aktif ? 'Aktif' : 'Nonaktif'
        );

        header('Location: index.php', true, 303);
        exit;
    } catch (Throwable $exception) {
        if ($dalamTransaksi) {
            $koneksi->rollback();
        }

        if ($exception instanceof InvalidArgumentException) {
            $error = $exception->getMessage();
        } else {
            error_log('CAMPORA tambah paket: ' . $exception->getMessage());
            $error = 'Paket gagal disimpan. Silakan coba lagi.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Tambah Paket | CAMPORA</title>

    <style>
        body.campora-admin-layout {
            background: #f6efe8;
            color: #152232;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .halaman-tambah-paket,
        .halaman-tambah-paket * {
            box-sizing: border-box;
        }

        .halaman-tambah-paket {
            width: 100%;
            min-width: 0;
            padding: clamp(22px, 4vw, 64px);
            padding-bottom: calc(90px + env(safe-area-inset-bottom));
        }

        .paket-inner {
            max-width: 900px;
            margin: 0 auto;
        }

        .paket-inner h1 {
            margin: 0 0 22px;
            font-size: clamp(32px, 4vw, 48px);
            line-height: 1.15;
            letter-spacing: -.04em;
        }

        .paket-form {
            display: grid;
            gap: 22px;
            padding: clamp(20px, 4vw, 36px);
            background: #fffaf5;
            border: 1px solid #e1cdbf;
            border-radius: 20px;
        }

        .paket-dua-kolom {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 18px;
        }

        .paket-field {
            display: grid;
            align-content: start;
            gap: 7px;
            min-width: 0;
        }

        .paket-form label,
        .paket-form legend {
            font-weight: 700;
        }

        .paket-form input:not([type="checkbox"]):not([type="hidden"]),
        .paket-form textarea {
            width: 100%;
            min-height: 44px;
            padding: 10px 13px;
            border: 1px solid #cbb5a6;
            border-radius: 12px;
            background: #fffdf9;
            color: inherit;
            font: inherit;
        }

        .paket-form textarea {
            min-height: 95px;
            resize: vertical;
        }

        .paket-form fieldset {
            min-width: 0;
            margin: 0;
            padding: 12px 16px 16px;
            border: 1px solid #e1cdbf;
            border-radius: 14px;
        }

        .paket-form legend {
            padding: 0 5px;
        }

        .paket-centang {
            display: inline-flex;
            align-items: center;
            gap: 9px;
            cursor: pointer;
        }

        .paket-centang input {
            width: 18px;
            height: 18px;
            accent-color: #842e59;
        }

        .paket-petunjuk {
            margin: 4px 0 10px;
            color: #655852;
            font-size: 14px;
        }

        .paket-item {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 95px;
            align-items: center;
            gap: 12px;
            padding: 9px 0;
        }

        .paket-item + .paket-item {
            border-top: 1px solid #eadbd0;
        }

        .paket-item label {
            font-weight: 500;
            overflow-wrap: anywhere;
        }

        .paket-aksi {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 18px;
        }

        .paket-aksi button {
            min-height: 44px;
            padding: 10px 20px;
            border: 0;
            border-radius: 999px;
            background: #ff84ac;
            color: #152232;
            font: inherit;
            font-weight: 700;
            cursor: pointer;
        }

        .paket-aksi button:disabled {
            opacity: .55;
            cursor: default;
        }

        .paket-aksi a {
            color: #812c54;
            font-weight: 700;
        }

        .paket-error {
            margin: 0 0 16px;
            padding: 15px 18px;
            border-radius: 12px;
            background: #ffe6e8;
            color: #812b40;
        }

        @media (max-width: 700px) {
            .halaman-tambah-paket {
                padding: 22px 16px calc(80px + env(safe-area-inset-bottom));
            }

            .paket-dua-kolom {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>

<body class="campora-admin-layout">
    <?php require $root . '/includes/admin/sidebar.php'; ?>

    <main class="halaman-tambah-paket">
        <div class="paket-inner">
            <h1>Tambah paket</h1>

            <?php if ($error !== ''): ?>
                <p class="paket-error" role="alert"><?= teksFormPaket($error) ?></p>
            <?php endif; ?>

            <form method="post" action="tambah.php" class="paket-form">
                <input type="hidden" name="token"
                       value="<?= teksFormPaket($_SESSION['token_tambah_paket']) ?>">

                <div class="paket-field">
                    <label for="nama">Nama paket</label>
                    <input id="nama" name="nama" type="text" maxlength="150"
                           value="<?= teksFormPaket($nama) ?>" required>
                </div>

                <div class="paket-field">
                    <label for="deskripsi">Deskripsi</label>
                    <textarea id="deskripsi" name="deskripsi" rows="3"
                              required><?= teksFormPaket($deskripsi) ?></textarea>
                </div>

                <div class="paket-dua-kolom">
                    <div class="paket-field">
                        <label for="tarif">Tarif paket per hari (Rp)</label>
                        <input id="tarif" name="tarif" type="text" inputmode="numeric"
                               pattern="[0-9]{1,12}" maxlength="12"
                               placeholder="Contoh: 45000"
                               value="<?= teksFormPaket($tarif) ?>" required>
                    </div>

                    <fieldset>
                        <legend>Status paket</legend>
                        <label class="paket-centang">
                            <input type="checkbox" name="aktif" value="1"
                                   <?= $aktif ? 'checked' : '' ?>>
                            Aktif di katalog
                        </label>
                        <p class="paket-petunjuk">Lepas centang untuk menyimpan sebagai Nonaktif.</p>
                    </fieldset>
                </div>

                <fieldset>
                    <legend>Isi paket</legend>

                    <?php if ($daftarAlat): ?>
                        <p class="paket-petunjuk">
                            Isi jumlah tiap alat untuk satu paket. Kosongkan atau isi 0 untuk melewati alat.
                        </p>

                        <?php foreach ($daftarAlat as $id => $namaAlat): ?>
                            <div class="paket-item">
                                <label for="jumlah-<?= $id ?>"><?= teksFormPaket($namaAlat) ?></label>
                                <input id="jumlah-<?= $id ?>" name="jumlah[<?= $id ?>]"
                                       type="number" min="0" max="4294967295" step="1"
                                       placeholder="0"
                                       value="<?= teksFormPaket($jumlahForm[$id] ?? '') ?>">
                            </div>
                        <?php endforeach; ?>
                    <?php elseif (!$gagalMemuat): ?>
                        <p class="paket-petunjuk">
                            Belum ada alat aktif. Aktifkan alat melalui menu Kelola alat terlebih dahulu.
                        </p>
                    <?php endif; ?>
                </fieldset>

                <div class="paket-aksi">
                    <button type="submit" <?= !$daftarAlat || $gagalMemuat ? 'disabled' : '' ?>>
                        Simpan paket
                    </button>
                    <a href="index.php">Batal</a>
                </div>
            </form>
        </div>

        <?php require $root . '/includes/admin/footer.php'; ?>
    </main>
</body>
</html>