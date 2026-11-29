<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

wajibRole($koneksi, ['admin']);

$escape = static function (string $teks): string {
    return htmlspecialchars($teks, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

$nama = $_SESSION['nama_tambah_kategori'] ?? '';
$error = $_SESSION['error_tambah_kategori'] ?? '';

unset($_SESSION['nama_tambah_kategori'], $_SESSION['error_tambah_kategori']);

if (empty($_SESSION['token_tambah_kategori'])) {
    $_SESSION['token_tambah_kategori'] = bin2hex(random_bytes(32));
}

$token = $_SESSION['token_tambah_kategori'];
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Tambah Kategori | CAMPORA</title>

    <style>
        body.campora-admin-layout {
            background: #f6efe8;
            color: #152232;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .tambah-kategori,
        .tambah-kategori * {
            box-sizing: border-box;
        }

        .tambah-kategori {
            width: 100%;
            max-width: 960px;
            margin: 0 auto;
            padding: clamp(22px, 4vw, 60px);
        }

        .tambah-kategori h1 {
            margin: 0 0 22px;
            font-size: clamp(32px, 4vw, 46px);
            line-height: 1.15;
            letter-spacing: -.04em;
        }

        .kategori-form {
            display: grid;
            gap: 24px;
            padding: clamp(20px, 3vw, 34px);
            border: 1px solid #e1cdbf;
            border-radius: 20px;
            background: #fffaf5;
        }

        .kategori-field {
            display: grid;
            gap: 8px;
        }

        .kategori-field label {
            font-weight: 700;
        }

        .kategori-field input {
            width: 100%;
            min-height: 46px;
            padding: 12px 14px;
            border: 1px solid #cbb5a6;
            border-radius: 12px;
            background: #fffdf9;
            color: #152232;
            font: inherit;
        }

        .kategori-field input:focus-visible,
        .kategori-aksi :focus-visible {
            outline: 2px solid #842e59;
            outline-offset: 2px;
        }

        .kategori-aksi {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 18px;
        }

        .kategori-aksi button {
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

        .kategori-aksi a {
            color: #783456;
            font-weight: 650;
        }

        .kategori-error {
            margin: 0 0 16px;
            padding: 14px 16px;
            border-radius: 12px;
            background: #ffe4e8;
            color: #79223c;
        }

        @media (max-width: 600px) {
            .tambah-kategori {
                padding: 22px 16px;
            }
        }
    </style>
</head>

<body class="campora-admin-layout">
    <?php require $root . '/includes/admin/sidebar.php'; ?>

    <main class="tambah-kategori">
        <h1>Tambah kategori</h1>

        <?php if ($error !== ''): ?>
            <p class="kategori-error" role="alert"><?= $escape($error) ?></p>
        <?php endif; ?>

        <form class="kategori-form" action="proses_tambah.php" method="post">
            <input type="hidden" name="token" value="<?= $escape($token) ?>">

            <div class="kategori-field">
                <label for="nama-kategori">Nama kategori</label>
                <input
                    id="nama-kategori"
                    name="nama_kategori"
                    type="text"
                    maxlength="100"
                    placeholder="Contoh: Perlengkapan hujan"
                    value="<?= $escape($nama) ?>"
                    required
                >
            </div>

            <div class="kategori-aksi">
                <button type="submit">Simpan kategori</button>
                <a href="index.php">Batal</a>
            </div>
        </form>

        <?php require $root . '/includes/admin/footer.php'; ?>
    </main>
</body>
</html>