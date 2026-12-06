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
            return '../user/dashboard.php';
    }
}

function redirectUserAman($redirect): ?string
{
    if (!is_string($redirect) || $redirect === '') {
        return null;
    }

    // Tolak karakter yang berpotensi memanipulasi header atau path.
    if (
        preg_match('/[\r\n\\\\]/', $redirect) ||
        str_starts_with($redirect, '/') ||
        str_contains($redirect, '//')
    ) {
        return null;
    }

    $bagian = parse_url($redirect);

    if (
        $bagian === false ||
        isset($bagian['scheme']) ||
        isset($bagian['host']) ||
        empty($bagian['path'])
    ) {
        return null;
    }

    $path = rawurldecode($bagian['path']);

    // Redirect hanya boleh ke halaman dalam folder user/.
    if (
        !str_starts_with($path, 'user/') ||
        preg_match('#(^|/)\.\.(/|$)#', $path)
    ) {
        return null;
    }

    return $redirect;
}

function wajibRole(mysqli $koneksi, array $roleDiizinkan): array
{
    $idPengguna = (int) (
        $_SESSION['pengguna']['id_pengguna'] ?? 0
    );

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
        unset(
            $_SESSION['pengguna'],
            $_SESSION['auth_token']
        );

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
                <a href="../index.php">
                    Kembali ke beranda CAMPORA
                </a>
            </main>
        </body>
        </html>
        <?php
        exit;
    }

    return $pengguna;
}