<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

wajibRole($koneksi, ['admin']);

$escape = static function ($nilai): string {
    return htmlspecialchars((string) $nilai, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);

$pesanHalaman = '';
$nama = '';
$error = '';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

if (!$id) {
    http_response_code(400);
    $pesanHalaman = 'Pilih kategori melalui halaman Kategori alat.';
} else {
    try {
        $stmt = $koneksi->prepare('SELECT nama_kategori FROM kategori WHERE id_kategori = ?');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $kategori = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$kategori) {
            http_response_code(404);
            $pesanHalaman = 'Kategori ini sudah tidak tersedia.';
        } else {
            $koreksi = $_SESSION['koreksi_edit_kategori'][$id] ?? [];
            unset($_SESSION['koreksi_edit_kategori'][$id]);

            $nama = $koreksi['nama'] ?? $kategori['nama_kategori'];
            $error = $koreksi['pesan'] ?? '';

            if (empty($_SESSION['token_edit_kategori'][$id])) {
                $_SESSION['token_edit_kategori'][$id] = bin2hex(random_bytes(32));
            }
            $token = $_SESSION['token_edit_kategori'][$id];
        }
    } catch (mysqli_sql_exception $exception) {
        error_log('CAMPORA form edit kategori: ' . $exception->getMessage());
        http_response_code(500);
        $pesanHalaman = 'Kategori gagal dimuat. Silakan muat ulang halaman.';
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Edit Kategori | CAMPORA</title>

    <style>
        body.campora-admin-layout {
            background: #f6efe8;
            color: #152232;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .edit-kategori, .edit-kategori * { box-sizing: border-box; }

        .edit-kategori {
            width: 100%;
            max-width: 960px;
            margin: 0 auto;
            padding: clamp(22px, 4vw, 60px);
        }

        .edit-kategori h1 {
            margin: 0 0 22px;
            font-size: clamp(32px, 4vw, 46px);
            line-height: 1.15;
            letter-spacing: -.04em;
        }

        .ek-form {
            display: grid;
            gap: 22px;
            padding: clamp(20px, 3vw, 34px);
            border: 1px solid #e1cdbf;
            border-radius: 20px;
            background: #fffaf5;
        }

        .ek-field { display: grid; gap: 8px; }
        .ek-field label { font-weight: 700; }
        .ek-field input {
            width: 100%;
            min-height: 46px;
            padding: 12px 14px;
            border: 1px solid #cbb5a6;
            border-radius: 12px;
            background: #fffdf9;
            color: inherit;
            font: inherit;
        }

        .ek-aksi { display: flex; align-items: center; flex-wrap: wrap; gap: 18px; }
        .ek-aksi button {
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

        .edit-kategori a { color: #783456; font-weight: 650; }
        .ek-error {
            margin: 0 0 16px;
            padding: 14px 16px;
            border-radius: 12px;
            background: #ffe4e8;
            color: #79223c;
        }

        @media (max-width: 600px) {
            .edit-kategori { padding: 22px 16px; }
        }
    </style>
</head>
<body class="campora-admin-layout">
    <?php require $root . '/includes/admin/sidebar.php'; ?>

    <main class="edit-kategori">
        <h1>Edit kategori</h1>

        <?php if ($pesanHalaman !== ''): ?>
            <p class="ek-error" role="alert"><?= $escape($pesanHalaman) ?></p>
            <a href="index.php">Kembali ke Kategori alat</a>
        <?php else: ?>
            <?php if ($error !== ''): ?>
                <p class="ek-error" role="alert"><?= $escape($error) ?></p>
            <?php endif; ?>

            <form class="ek-form" action="proses_edit.php" method="post">
                <input type="hidden" name="id" value="<?= (int) $id ?>">
                <input type="hidden" name="token" value="<?= $escape($token) ?>">

                <div class="ek-field">
                    <label for="nama-kategori">Nama kategori</label>
                    <input id="nama-kategori" name="nama_kategori" type="text"
                           maxlength="100" value="<?= $escape($nama) ?>" required>
                </div>

                <div class="ek-aksi">
                    <button type="submit">Simpan perubahan</button>
                    <a href="index.php">Batal</a>
                </div>
            </form>
        <?php endif; ?>

        <?php require $root . '/includes/admin/footer.php'; ?>
    </main>
</body>
</html>