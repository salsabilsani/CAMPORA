<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

wajibRole($koneksi, ['admin']);

$escape = static function (string $teks): string {
    return htmlspecialchars($teks, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

$form = array_merge([
    'nama'      => '',
    'kategori'  => '',
    'deskripsi' => '',
    'tarif'     => '',
    'jumlah'    => '1',
    'aktif'     => '1',
], $_SESSION['form_tambah_alat'] ?? []);

$error = $_SESSION['error_tambah_alat'] ?? '';
unset($_SESSION['form_tambah_alat'], $_SESSION['error_tambah_alat']);

if (empty($_SESSION['token_tambah_alat'])) {
    $_SESSION['token_tambah_alat'] = bin2hex(random_bytes(32));
}

$token = $_SESSION['token_tambah_alat'];
$kategori = [];
$gagalKategori = false;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $kategori = $koneksi->query("
        SELECT id_kategori, nama_kategori
        FROM kategori
        ORDER BY nama_kategori
    ")->fetch_all(MYSQLI_ASSOC);
} catch (mysqli_sql_exception $exception) {
    error_log('CAMPORA kategori pada form alat: ' . $exception->getMessage());
    $gagalKategori = true;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Tambah Alat | CAMPORA</title>

    <style>
        body.campora-admin-layout {
            background: #f6efe8;
            color: #152232;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .tambah-alat,
        .tambah-alat * {
            box-sizing: border-box;
        }

        .tambah-alat {
            width: 100%;
            max-width: 1120px;
            margin: 0 auto;
            padding: clamp(22px, 4vw, 60px);
        }

        .tambah-alat h1 {
            margin: 0 0 22px;
            font-size: clamp(32px, 4vw, 46px);
            line-height: 1.15;
            letter-spacing: -.04em;
        }

        .ta-form {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 20px;
            padding: clamp(18px, 3vw, 34px);
            border: 1px solid #e1cdbf;
            border-radius: 20px;
            background: #fffaf5;
        }

        .ta-field {
            display: grid;
            align-content: start;
            gap: 7px;
            min-width: 0;
        }

        .ta-penuh {
            grid-column: 1 / -1;
        }

        .ta-field > label,
        .ta-status legend {
            font-weight: 700;
        }

        .ta-field input,
        .ta-field select,
        .ta-field textarea {
            width: 100%;
            min-width: 0;
            padding: 12px 14px;
            border: 1px solid #cbb5a6;
            border-radius: 12px;
            background: #fffdf9;
            color: #152232;
            font: inherit;
        }

        .ta-field textarea {
            min-height: 100px;
            resize: vertical;
        }

        .ta-field small,
        .ta-status p {
            margin: 0;
            color: #635650;
            font-size: 14px;
        }

        .ta-status {
            min-width: 0;
            margin: 0;
            padding: 12px 16px 16px;
            border: 1px solid #e1cdbf;
            border-radius: 12px;
        }

        .ta-status legend {
            padding: 0 5px;
        }

        .ta-centang {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            min-height: 44px;
            font-weight: 650;
            cursor: pointer;
        }

        .ta-centang input {
            width: 19px;
            height: 19px;
            margin: 0;
            accent-color: #842e59;
        }

        .ta-aksi {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 16px;
        }

        .ta-simpan {
            min-height: 44px;
            padding: 10px 20px;
            border: 0;
            border-radius: 24px;
            background: #ff84aa;
            color: #172333;
            font: inherit;
            font-weight: 700;
            cursor: pointer;
        }

        .ta-simpan:disabled {
            opacity: .5;
            cursor: default;
        }

        .ta-aksi a,
        .ta-pesan a {
            color: #783456;
            font-weight: 650;
        }

        .ta-pesan {
            margin: 0 0 16px;
            padding: 14px 16px;
            border-radius: 12px;
            background: #f5e5dc;
        }

        .ta-error {
            background: #ffe4e8;
            color: #79223c;
        }

        @media (max-width: 650px) {
            .ta-form {
                grid-template-columns: minmax(0, 1fr);
                gap: 16px;
            }

            .tambah-alat {
                padding: 22px 16px;
            }
        }
    </style>
</head>
<body class="campora-admin-layout">
    <?php require $root . '/includes/admin/sidebar.php'; ?>

    <main class="tambah-alat">
        <h1>Tambah alat</h1>

        <?php if ($error !== ''): ?>
            <p class="ta-pesan ta-error" role="alert"><?= $escape($error) ?></p>
        <?php endif; ?>

        <?php if ($gagalKategori): ?>
            <p class="ta-pesan ta-error" role="alert">
                Daftar kategori gagal dimuat. Silakan muat ulang halaman.
            </p>
        <?php elseif (!$kategori): ?>
            <p class="ta-pesan">
                Tambahkan kategori terlebih dahulu melalui menu <strong>Kategori alat</strong>.
            </p>
        <?php endif; ?>

        <form class="ta-form"
              action="proses_tambah.php"
              method="post"
              enctype="multipart/form-data">

            <input type="hidden" name="token" value="<?= $escape($token) ?>">

            <div class="ta-field">
                <label for="nama">Nama alat</label>
                <input id="nama" name="nama" type="text" maxlength="150"
                       value="<?= $escape($form['nama']) ?>" required>
            </div>

            <div class="ta-field">
                <label for="kategori">Kategori</label>
                <select id="kategori" name="kategori" required>
                    <option value="">Pilih kategori</option>
                    <?php foreach ($kategori as $item): ?>
                        <option value="<?= (int) $item['id_kategori'] ?>"
                            <?= (string) $item['id_kategori'] === $form['kategori'] ? 'selected' : '' ?>>
                            <?= $escape($item['nama_kategori']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="ta-field ta-penuh">
                <label for="deskripsi">Deskripsi</label>
                <textarea id="deskripsi" name="deskripsi" rows="4"
                          required><?= $escape($form['deskripsi']) ?></textarea>
            </div>

            <div class="ta-field">
                <label for="tarif">Tarif per hari (Rp)</label>
                <input id="tarif" name="tarif" type="number" inputmode="numeric"
                       min="0" max="999999999999" step="1"
                       value="<?= $escape($form['tarif']) ?>" required>
            </div>

            <div class="ta-field">
                <label for="jumlah">Jumlah unit awal</label>
                <input id="jumlah" name="jumlah" type="number" inputmode="numeric"
                       min="0" max="500" step="1"
                       value="<?= $escape($form['jumlah']) ?>" required>
                <small>Setiap unit mendapat kode sendiri dan kondisi awal Layak.</small>
            </div>

            <div class="ta-field ta-penuh">
                <label for="foto">Foto alat (opsional)</label>
                <input id="foto" name="foto" type="file"
                       accept="image/jpeg,image/png,image/webp"
                       aria-describedby="petunjuk-foto">
                <small id="petunjuk-foto">JPG, PNG, atau WebP, maksimal 2 MB.</small>
            </div>

            <fieldset class="ta-status ta-penuh">
                <legend>Status alat</legend>
                <label class="ta-centang">
                    <input type="checkbox" name="aktif" value="1"
                           aria-describedby="petunjuk-status"
                           <?= $form['aktif'] === '1' ? 'checked' : '' ?>>
                    Aktif di katalog
                </label>
                <p id="petunjuk-status">
                    Lepas centang untuk menyimpan alat sebagai Nonaktif.
                </p>
            </fieldset>

            <div class="ta-aksi ta-penuh">
                <button class="ta-simpan" type="submit" <?= !$kategori ? 'disabled' : '' ?>>
                    Simpan alat
                </button>
                <a href="index.php">Batal</a>
            </div>
        </form>

        <?php require $root . '/includes/admin/footer.php'; ?>
    </main>
</body>
</html>