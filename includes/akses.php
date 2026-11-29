<?php
declare(strict_types=1);

require_once __DIR__ . '/init.php';

function tujuanSetelahLogin(string $role): string
{
    // Path dihitung dari auth/login.php.
    switch ($role) {
        case 'admin':
            return '../admin/dashboard.php';

        case 'staff':
            return '../staff/dashboard.php';

        default:
            return '../index.php';
    }
}

function wajibRole(mysqli $koneksi, array $roleDiizinkan): array
{
    $idPengguna = (int) ($_SESSION['pengguna']['id_pengguna'] ?? 0);

    if ($idPengguna === 0) {
        header('Location: ../auth/login.php');
        exit;
    }

    $stmt = $koneksi->prepare(
        'SELECT id_pengguna, nama, email, role
         FROM pengguna
         WHERE id_pengguna = ? AND aktif = 1'
    );

    $stmt->bind_param('i', $idPengguna);
    $stmt->execute();

    $pengguna = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$pengguna) {
        unset($_SESSION['pengguna'], $_SESSION['auth_token']);
        session_regenerate_id(true);

        header('Location: ../auth/login.php');
        exit;
    }

    $_SESSION['pengguna'] = $pengguna;

    if (!in_array($pengguna['role'], $roleDiizinkan, true)) {
        http_response_code(403);
        ?>
        <!doctype html>
        <html lang="id">
        <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>Akses dibatasi | CAMPORA</title>
        </head>
        <body>
            <main>
                <h1>Akses dibatasi</h1>
                <p>Akunmu tidak memiliki akses ke halaman ini.</p>
                <a href="../index.php">Kembali ke beranda CAMPORA</a>
            </main>
        </body>
        </html>
        <?php
        exit;
    }

    return $pengguna;
}