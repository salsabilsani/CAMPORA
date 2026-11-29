<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

wajibRole($koneksi, ['admin']);

$escape = static function ($nilai): string {
    return htmlspecialchars((string) $nilai, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

$idAlat = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);

$pesanHalaman = '';
$alat = null;
$kategori = [];

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

if (!$idAlat) {
    http_response_code(400);
    $pesanHalaman = 'Pilih alat melalui halaman Kelola alat.';
} else {
    try {
        $stmt = $koneksi->prepare("
            SELECT a.id_alat, a.id_kategori, a.nama_alat, a.deskripsi,
                   a.tarif_harian, a.foto, a.aktif,
                   (
                       SELECT COUNT(*)
                       FROM unit_alat AS u
                       WHERE u.id_alat = a.id_alat
                         AND u.dinonaktifkan_pada IS NULL
                   ) AS jumlah_unit
            FROM alat AS a
            WHERE a.id_alat = ?
        ");
        $stmt->bind_param('i', $idAlat);
        $stmt->execute();
        $alat = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$alat) {
            http_response_code(404);
            $pesanHalaman = 'Alat ini sudah tidak tersedia dalam inventaris.';
        } else {
            $kategori = $koneksi->query("
                SELECT id_kategori, nama_kategori
                FROM kategori
                ORDER BY nama_kategori
            ")->fetch_all(MYSQLI_ASSOC);
        }
    } catch (mysqli_sql_exception $exception) {
        error_log('CAMPORA form edit alat: ' . $exception->getMessage());
        http_response_code(500);
        $pesanHalaman = 'Data alat gagal dimuat. Silakan muat ulang halaman.';
    }
}

if ($pesanHalaman === '') {
    $form = [
        'nama'      => (string) $alat['nama_alat'],
        'kategori'  => (string) $alat['id_kategori'],
        'deskripsi' => (string) $alat['deskripsi'],
        'tarif'     => (string) $alat['tarif_harian'],
        'aktif'     => (string) $alat['aktif'],
        'tambahan'  => '0',
    ];

    $koreksi = $_SESSION['koreksi_edit_alat'][$idAlat] ?? [];
    unset($_SESSION['koreksi_edit_alat'][$idAlat]);

    $form = array_replace($form, $koreksi['form'] ?? []);
    $errorForm = $koreksi['pesan'] ?? '';

    if (empty($_SESSION['token_edit_alat'][$idAlat])) {
        $_SESSION['token_edit_alat'][$idAlat] = bin2hex(random_bytes(32));
    }

    $token = $_SESSION['token_edit_alat'][$idAlat];
    $jumlahSekarang = (int) $alat['jumlah_unit'];
    $namaFoto = basename((string) $alat['foto']);
    $adaFoto = $namaFoto !== ''
        && is_file($root . '/assets/imag/alat/' . $namaFoto);
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Edit Alat | CAMPORA</title>

    <style>
        body.campora-admin-layout {
            background: #f6efe8;
            color: #152232;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .edit-alat,
        .edit-alat * {
            box-sizing: border-box;
        }

        .edit-alat {
            width: 100%;
            max-width: 1120px;
            margin: 0 auto;
            padding: clamp(22px, 4vw, 60px);
        }

        .edit-alat h1 {
            margin: 0 0 22px;
            font-size: clamp(32px, 4vw, 46px);
            line-height: 1.15;
            letter-spacing: -.04em;
        }

        .ea-form {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 20px;
            padding: clamp(18px, 3vw, 34px);
            border: 1px solid #e1cdbf;
            border-radius: 20px;
            background: #fffaf5;
        }

        .ea-field {
            display: grid;
            align-content: start;
            gap: 7px;
            min-width: 0;
        }

        .ea-penuh {
            grid-column: 1 / -1;
        }

        .ea-field label,
        .ea-kotak legend {
            font-weight: 700;
        }

        .ea-field input,
        .ea-field select,
        .ea-field textarea {
            width: 100%;
            min-width: 0;
            padding: 12px 14px;
            border: 1px solid #cbb5a6;
            border-radius: 12px;
            background: #fffdf9;
            color: #152232;
            font: inherit;
        }

        .ea-field textarea {
            min-height: 100px;
            resize: vertical;
        }

        .ea-field small,
        .ea-petunjuk {
            margin: 0;
            color: #635650;
            font-size: 14px;
        }

        .ea-foto {
            width: 88px;
            height: 88px;
            border-radius: 12px;
            object-fit: cover;
        }

        .ea-kotak {
            min-width: 0;
            margin: 0;
            padding: 12px 16px 16px;
            border: 1px solid #e1cdbf;
            border-radius: 12px;
        }

        .ea-kotak legend {
            padding: 0 5px;
        }

        .ea-centang {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            min-height: 44px;
            font-weight: 650;
            cursor: pointer;
        }

        .ea-centang input {
            width: 19px;
            height: 19px;
            margin: 0;
            accent-color: #842e59;
        }

        .ea-stok {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 16px;
            align-items: start;
        }

        .ea-stok p {
            margin: 0;
        }

        .ea-angka {
            display: block;
            margin-top: 5px;
            font-size: 23px;
            font-weight: 700;
        }

        .ea-total {
            grid-column: 1 / -1;
            padding-top: 12px;
            border-top: 1px solid #e1cdbf;
        }

        .ea-aksi {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 16px;
        }

        .ea-simpan {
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

        .edit-alat a {
            color: #783456;
            font-weight: 650;
        }

        .ea-error {
            margin: 0 0 16px;
            padding: 14px 16px;
            border-radius: 12px;
            background: #ffe4e8;
            color: #79223c;
        }

        @media (max-width: 650px) {
            .ea-form,
            .ea-stok {
                grid-template-columns: minmax(0, 1fr);
                gap: 16px;
            }

            .edit-alat {
                padding: 22px 16px;
            }
        }
    </style>
</head>

<body class="campora-admin-layout">
    <?php require $root . '/includes/admin/sidebar.php'; ?>

    <main class="edit-alat">
        <h1>Edit alat</h1>

        <?php if ($pesanHalaman !== ''): ?>
            <p class="ea-error" role="alert"><?= $escape($pesanHalaman) ?></p>
            <a href="index.php">Kembali ke Kelola alat</a>
        <?php else: ?>

            <?php if ($errorForm !== ''): ?>
                <p class="ea-error" role="alert"><?= $escape($errorForm) ?></p>
            <?php endif; ?>

            <form class="ea-form"
                  method="post"
                  action="proses_edit.php"
                  enctype="multipart/form-data">

                <input type="hidden" name="id" value="<?= (int) $idAlat ?>">
                <input type="hidden" name="token" value="<?= $escape($token) ?>">

                <div class="ea-field">
                    <label for="nama">Nama alat</label>
                    <input id="nama" name="nama" type="text" maxlength="150"
                           value="<?= $escape($form['nama']) ?>" required>
                </div>

                <div class="ea-field">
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

                <div class="ea-field ea-penuh">
                    <label for="deskripsi">Deskripsi</label>
                    <textarea id="deskripsi" name="deskripsi" rows="4"
                              required><?= $escape($form['deskripsi']) ?></textarea>
                </div>

                <div class="ea-field">
                    <label for="tarif">Tarif per hari (Rp)</label>
                    <input id="tarif" name="tarif" type="number" inputmode="numeric"
                           min="0" max="999999999999" step="1"
                           value="<?= $escape($form['tarif']) ?>" required>
                </div>

                <fieldset class="ea-kotak">
                    <legend>Status alat</legend>
                    <label class="ea-centang">
                        <input type="checkbox" name="aktif" value="1"
                               aria-describedby="petunjuk-status"
                               <?= $form['aktif'] === '1' ? 'checked' : '' ?>>
                        Aktif di katalog
                    </label>
                    <p class="ea-petunjuk" id="petunjuk-status">
                        Centang untuk Aktif. Lepas centang untuk Nonaktif.
                    </p>
                </fieldset>

                <fieldset class="ea-kotak ea-penuh">
                    <legend>Tambah unit fisik</legend>

                    <div class="ea-stok">
                        <p>
                            Unit fisik aktif saat ini
                            <strong class="ea-angka"><?= $jumlahSekarang ?> unit</strong>
                        </p>

                        <div class="ea-field">
                            <label for="tambahan">Jumlah unit tambahan</label>
                            <input id="tambahan" name="tambahan" type="number"
                                   min="0" max="500" step="1" inputmode="numeric"
                                   value="<?= $escape($form['tambahan']) ?>"
                                   aria-describedby="petunjuk-tambahan" required>
                            <small id="petunjuk-tambahan">
                                Isi 0 jika stok tetap. Unit baru mendapat kondisi Layak.
                            </small>
                        </div>

                        <p class="ea-total">
                            Perkiraan total setelah disimpan:
                            <strong>
                                <output id="total-unit" for="tambahan"
                                        data-sekarang="<?= $jumlahSekarang ?>"
                                        aria-live="polite">—</output>
                            </strong>
                        </p>
                    </div>
                </fieldset>

                <div class="ea-field ea-penuh">
                    <label for="foto">Ganti foto alat (opsional)</label>

                    <?php if ($adaFoto): ?>
                        <img class="ea-foto"
                             src="<?= $escape('/campora/assets/imag/alat/' . rawurlencode($namaFoto)) ?>"
                             alt="Foto <?= $escape($alat['nama_alat']) ?> saat ini">
                    <?php endif; ?>

                    <input id="foto" name="foto" type="file"
                           accept="image/jpeg,image/png,image/webp"
                           aria-describedby="petunjuk-foto">
                    <small id="petunjuk-foto">
                        JPG, PNG, atau WebP, maksimal 2 MB. Kosongkan untuk memakai foto saat ini.
                    </small>
                </div>

                <div class="ea-aksi ea-penuh">
                    <button class="ea-simpan" type="submit">Simpan perubahan</button>
                    <a href="index.php">Batal</a>
                </div>
            </form>

            <script>
                (() => {
                    const tambahan = document.getElementById('tambahan');
                    const total = document.getElementById('total-unit');
                    const sekarang = Number(total.dataset.sekarang);

                    function tampilkanTotal() {
                        const nilai = tambahan.valueAsNumber;

                        total.value = tambahan.validity.valid && Number.isInteger(nilai)
                            ? `${sekarang + nilai} unit`
                            : '—';
                    }

                    tambahan.addEventListener('input', tampilkanTotal);
                    tampilkanTotal();
                })();
            </script>
        <?php endif; ?>

        <?php require $root . '/includes/admin/footer.php'; ?>
    </main>
</body>
</html>