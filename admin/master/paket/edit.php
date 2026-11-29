<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

$admin = wajibRole($koneksi, ['admin']);

function teksEditPaket($nilai): string
{
    return htmlspecialchars((string) $nilai, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function kembaliKePaket(string $jenis, string $pesan): void
{
    $_SESSION[$jenis] = $pesan;
    header('Location: index.php', true, 303);
    exit;
}

function inputEditPaket(string $nama): string
{
    $nilai = $_POST[$nama] ?? '';
    return is_string($nilai) ? trim($nilai) : '';
}

$idPaket = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);

if (!$idPaket) {
    kembaliKePaket('error_paket', 'Pilih paket yang ingin diedit.');
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$_SESSION['token_edit_paket'] ??= bin2hex(random_bytes(32));
$token = $_SESSION['token_edit_paket'];

$sedangMenyimpan = $_SERVER['REQUEST_METHOD'] === 'POST';

if ($sedangMenyimpan && !hash_equals($token, inputEditPaket('token'))) {
    kembaliKePaket('error_paket', 'Sesi form sudah berubah. Buka kembali Edit paket.');
}

$error = '';
$dalamTransaksi = false;

try {
    // Baca paket dan komposisinya dalam transaksi yang sama.
    $koneksi->begin_transaction();
    $dalamTransaksi = true;

    $sqlPaket = "
        SELECT nama_paket, deskripsi, tarif_harian, aktif
        FROM paket
        WHERE id_paket = ?
    ";

    if ($sedangMenyimpan) {
        $sqlPaket .= ' FOR UPDATE';
    }

    $stmt = $koneksi->prepare($sqlPaket);
    $stmt->bind_param('i', $idPaket);
    $stmt->execute();
    $paket = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$paket) {
        $koneksi->rollback();
        kembaliKePaket('error_paket', 'Paket yang dipilih sudah tidak tersedia.');
    }

    // Alat lama tetap tampil jika kemudian dinonaktifkan di katalog.
    $stmt = $koneksi->prepare("
        SELECT a.id_alat, a.nama_alat, a.aktif, d.jumlah
        FROM alat AS a
        LEFT JOIN detail_paket AS d
            ON d.id_alat = a.id_alat AND d.id_paket = ?
        WHERE a.aktif = 1 OR d.id_alat IS NOT NULL
        ORDER BY a.nama_alat, a.id_alat
    ");
    $stmt->bind_param('i', $idPaket);
    $stmt->execute();
    $hasil = $stmt->get_result();

    $daftarAlat = [];
    $isiAwal = [];

    while ($alat = $hasil->fetch_assoc()) {
        $idAlat = (int) $alat['id_alat'];
        $daftarAlat[$idAlat] = $alat;

        if ($alat['jumlah'] !== null) {
            $isiAwal[$idAlat] = (int) $alat['jumlah'];
        }
    }

    $stmt->close();
    ksort($isiAwal, SORT_NUMERIC);

    $nama = $paket['nama_paket'];
    $deskripsi = $paket['deskripsi'];
    $tarif = (string) $paket['tarif_harian'];
    $aktif = (int) $paket['aktif'] === 1;
    $jumlahForm = $isiAwal;

    // Mendeteksi perubahan dari tab atau admin lain sejak form dibuka.
    $versi = hash('sha256', serialize([
        $idPaket, $nama, $deskripsi, $tarif, $aktif, $isiAwal,
    ]));

    if ($sedangMenyimpan) {
        if (!hash_equals($versi, inputEditPaket('versi'))) {
            throw new InvalidArgumentException(
                'Paket telah diperbarui. Periksa data terbaru di bawah sebelum menyimpan.'
            );
        }

        if (inputEditPaket('form_lengkap') !== '1') {
            throw new InvalidArgumentException(
                'Data form belum diterima lengkap. Muat ulang halaman lalu coba lagi.'
            );
        }

        $nama = inputEditPaket('nama');
        $deskripsi = inputEditPaket('deskripsi');
        $tarif = inputEditPaket('tarif');
        $aktif = inputEditPaket('aktif') === '1';
        $jumlahKirim = $_POST['jumlah'] ?? [];

        if (!is_array($jumlahKirim)) {
            throw new InvalidArgumentException('Jumlah alat gagal dibaca.');
        }

        $jumlahForm = [];

        foreach ($jumlahKirim as $id => $nilai) {
            if (!is_string($nilai)) {
                throw new InvalidArgumentException('Jumlah alat tidak valid.');
            }
            $jumlahForm[$id] = trim($nilai);
        }

        if (!preg_match('/^.{1,150}$/uD', $nama)) {
            throw new InvalidArgumentException('Nama paket wajib diisi, maksimal 150 karakter.');
        }

        if ($deskripsi === '' || strlen($deskripsi) > 65535) {
            throw new InvalidArgumentException('Isi deskripsi paket sesuai kapasitas kolom.');
        }

        if (!preg_match('/^[0-9]{1,12}$/D', $tarif)) {
            throw new InvalidArgumentException('Tarif harus berupa angka rupiah, maksimal 12 digit.');
        }

        $isiBaru = [];

        foreach ($jumlahForm as $id => $nilai) {
            if ($nilai === '' || $nilai === '0') {
                continue;
            }

            if (!isset($daftarAlat[$id])) {
                throw new InvalidArgumentException(
                    'Salah satu alat sudah tidak tersedia. Periksa isi paket kembali.'
                );
            }

            $jumlah = filter_var($nilai, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => 4294967295],
            ]);

            if ($jumlah === false) {
                throw new InvalidArgumentException(
                    'Jumlah ' . $daftarAlat[$id]['nama_alat'] . ' harus berupa bilangan bulat positif.'
                );
            }

            $isiBaru[(int) $id] = $jumlah;
        }

        if (!$isiBaru) {
            throw new InvalidArgumentException('Paket harus berisi minimal satu alat.');
        }

        ksort($isiBaru, SORT_NUMERIC);

        // Periksa status alat terbaru sebelum menambahkan atau menaikkan jumlahnya.
        $cek = $koneksi->prepare('SELECT aktif FROM alat WHERE id_alat = ? FOR UPDATE');
        $idAlat = 0;
        $cek->bind_param('i', $idAlat);

        foreach ($isiBaru as $idAlat => $jumlah) {
            $cek->execute();
            $alatTerkini = $cek->get_result()->fetch_assoc();

            if (!$alatTerkini) {
                throw new InvalidArgumentException('Salah satu alat sudah dihapus.');
            }

            if ((int) $alatTerkini['aktif'] !== 1 && $jumlah > ($isiAwal[$idAlat] ?? 0)) {
                throw new InvalidArgumentException(
                    $daftarAlat[$idAlat]['nama_alat']
                    . ' sedang nonaktif. Jumlahnya dapat dipertahankan atau dikurangi.'
                );
            }
        }

        $cek->close();

        $status = $aktif ? 1 : 0;

        $stmt = $koneksi->prepare("
            UPDATE paket
            SET nama_paket = ?, deskripsi = ?, tarif_harian = ?, aktif = ?
            WHERE id_paket = ?
        ");
        $stmt->bind_param('sssii', $nama, $deskripsi, $tarif, $status, $idPaket);
        $stmt->execute();
        $dataPaketBerubah = $stmt->affected_rows > 0;
        $stmt->close();

        $isiBerubah = $isiBaru !== $isiAwal;

        if ($isiBerubah) {
            $stmt = $koneksi->prepare('DELETE FROM detail_paket WHERE id_paket = ?');
            $stmt->bind_param('i', $idPaket);
            $stmt->execute();
            $stmt->close();

            $stmt = $koneksi->prepare("
                INSERT INTO detail_paket (id_paket, id_alat, jumlah)
                VALUES (?, ?, ?)
            ");
            $stmt->bind_param('iii', $idPaket, $idAlat, $jumlah);

            foreach ($isiBaru as $idAlat => $jumlah) {
                $stmt->execute();
            }

            $stmt->close();
        }

        if ($dataPaketBerubah || $isiBerubah) {
            $idAdmin = (int) $admin['id_pengguna'];
            $ringkasan = sprintf('Memperbarui paket %s dengan %d jenis alat.', $nama, count($isiBaru));

            $log = $koneksi->prepare("
                INSERT INTO log_aktivitas
                    (id_pelaku, aksi, jenis_objek, id_objek, ringkasan)
                VALUES (?, 'edit_paket', 'paket', ?, ?)
            ");
            $log->bind_param('iis', $idAdmin, $idPaket, $ringkasan);
            $log->execute();
            $log->close();
        }
    }

    $koneksi->commit();
    $dalamTransaksi = false;

    if ($sedangMenyimpan) {
        $pesan = $dataPaketBerubah || $isiBerubah
            ? "{$nama} berhasil diperbarui."
            : "Data {$nama} sudah sesuai.";

        kembaliKePaket('pesan_paket', $pesan);
    }
} catch (Throwable $exception) {
    if ($dalamTransaksi) {
        $koneksi->rollback();
    }

    if ($exception instanceof InvalidArgumentException) {
        $error = $exception->getMessage();
    } else {
        error_log('CAMPORA edit paket: ' . $exception->getMessage());
        kembaliKePaket('error_paket', 'Data paket gagal diproses. Buka kembali halaman Edit paket.');
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Edit Paket | CAMPORA</title>
    <style>
        body.campora-admin-layout {
            background: #f6efe8;
            color: #152232;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .edit-paket, .edit-paket * {
            box-sizing: border-box;
        }

        .edit-paket {
            width: 100%;
            min-width: 0;
            padding: clamp(22px, 4vw, 64px);
            padding-bottom: calc(90px + env(safe-area-inset-bottom));
        }

        .edit-paket-inner {
            max-width: 900px;
            margin: 0 auto;
        }

        .edit-paket h1 {
            margin: 0 0 22px;
            font-size: clamp(32px, 4vw, 48px);
            line-height: 1.15;
            letter-spacing: -.04em;
        }

        .edit-paket-form {
            display: grid;
            gap: 22px;
            padding: clamp(20px, 4vw, 36px);
            background: #fffaf5;
            border: 1px solid #e1cdbf;
            border-radius: 20px;
        }

        .paket-kolom {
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

        .edit-paket-form label, .edit-paket-form legend {
            font-weight: 700;
        }

        .edit-paket-form input:not([type="checkbox"]):not([type="hidden"]),
        .edit-paket-form textarea {
            width: 100%;
            min-height: 44px;
            padding: 10px 13px;
            border: 1px solid #cbb5a6;
            border-radius: 12px;
            background: #fffdf9;
            color: inherit;
            font: inherit;
        }

        .edit-paket-form textarea {
            min-height: 95px;
            resize: vertical;
        }

        .edit-paket-form fieldset {
            min-width: 0;
            margin: 0;
            padding: 12px 16px 16px;
            border: 1px solid #e1cdbf;
            border-radius: 14px;
        }

        .edit-paket-form legend {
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
            .edit-paket {
                padding: 22px 16px calc(80px + env(safe-area-inset-bottom));
            }

            .paket-kolom {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body class="campora-admin-layout">
    <?php require $root . '/includes/admin/sidebar.php'; ?>

    <main class="edit-paket">
        <div class="edit-paket-inner">
            <h1>Edit paket</h1>

            <?php if ($error !== ''): ?>
                <p class="paket-error" role="alert"><?= teksEditPaket($error) ?></p>
            <?php endif; ?>

            <form method="post" action="edit.php?id=<?= $idPaket ?>" class="edit-paket-form">
                <input type="hidden" name="token" value="<?= teksEditPaket($token) ?>">
                <input type="hidden" name="versi" value="<?= teksEditPaket($versi) ?>">

                <div class="paket-field">
                    <label for="nama">Nama paket</label>
                    <input id="nama" name="nama" type="text" maxlength="150"
                           value="<?= teksEditPaket($nama) ?>" required>
                </div>

                <div class="paket-field">
                    <label for="deskripsi">Deskripsi</label>
                    <textarea id="deskripsi" name="deskripsi" rows="3"
                              required><?= teksEditPaket($deskripsi) ?></textarea>
                </div>

                <div class="paket-kolom">
                    <div class="paket-field">
                        <label for="tarif">Tarif paket per hari (Rp)</label>
                        <input id="tarif" name="tarif" type="text" inputmode="numeric"
                               pattern="[0-9]{1,12}" maxlength="12"
                               value="<?= teksEditPaket($tarif) ?>" required>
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
                    <p class="paket-petunjuk">
                        Isi jumlah tiap alat untuk satu paket. Kosongkan atau isi 0 untuk mengeluarkan alat dari paket.
                    </p>

                    <?php foreach ($daftarAlat as $id => $alat): ?>
                        <div class="paket-item">
                            <label for="jumlah-<?= $id ?>">
                                <?= teksEditPaket($alat['nama_alat']) ?>
                                <?php if ((int) $alat['aktif'] !== 1): ?>
                                    <small>(Nonaktif di katalog)</small>
                                <?php endif; ?>
                            </label>

                            <input id="jumlah-<?= $id ?>" name="jumlah[<?= $id ?>]"
                                   type="number" min="0" step="1" placeholder="0"
                                   max="<?= (int) $alat['aktif'] === 1 ? '4294967295' : ($isiAwal[$id] ?? 0) ?>"
                                   value="<?= teksEditPaket($jumlahForm[$id] ?? '') ?>">
                        </div>
                    <?php endforeach; ?>
                </fieldset>

                <input type="hidden" name="form_lengkap" value="1">

                <div class="paket-aksi">
                    <button type="submit">Simpan perubahan</button>
                    <a href="index.php">Batal</a>
                </div>
            </form>
        </div>

        <?php require $root . '/includes/admin/footer.php'; ?>
    </main>
</body>
</html>