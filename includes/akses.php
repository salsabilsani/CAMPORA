<?php
declare(strict_types=1);

require_once __DIR__ . '/init.php';

// URL dasar proyek CAMPORA
const CAMPORA_BASE_URL = '/campora';

function tujuanSetelahLogin(string $role): string
{
    switch ($role) {
        case 'admin':
            return '../admin/dashboard.php';

        case 'staff':
            return '../staff/dashboard.php';

        case 'user':
            return '../index.php';

        default:
            return '../index.php';
    }
}

function redirectUserAman($redirect): ?string
{
    if (!is_string($redirect) || $redirect === '') {
        return null;
    }

    // Mencegah manipulasi header dan path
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

    // Redirect hanya diperbolehkan ke folder user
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

    // Jika belum login
    if ($idPengguna === 0) {
        header('Location: ' . CAMPORA_BASE_URL . '/auth/login.php');
        exit;
    }

    // Memeriksa akun pengguna pada database
    $stmt = $koneksi->prepare(
        'SELECT id_pengguna, nama, email, role
         FROM pengguna
         WHERE id_pengguna = ? AND aktif = 1'
    );

    $stmt->bind_param('i', $idPengguna);
    $stmt->execute();

    $pengguna = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // Jika akun tidak ditemukan atau sudah nonaktif
    if (!$pengguna) {
        unset(
            $_SESSION['pengguna'],
            $_SESSION['auth_token']
        );

        session_regenerate_id(true);

        header('Location: ' . CAMPORA_BASE_URL . '/auth/login.php');
        exit;
    }

    // Memperbarui informasi session pengguna
    $_SESSION['pengguna'] = $pengguna;

    // Jika role pengguna tidak memiliki izin
    if (!in_array($pengguna['role'], $roleDiizinkan, true)) {

        http_response_code(403);
        header('Cache-Control: no-store');

        // Menentukan dashboard berdasarkan role aktif
        $dashboard = match ($pengguna['role']) {
            'admin' => CAMPORA_BASE_URL . '/admin/dashboard.php',
            'staff' => CAMPORA_BASE_URL . '/staff/dashboard.php',
            'user' => CAMPORA_BASE_URL . '/user/dashboard.php',
            default => CAMPORA_BASE_URL . '/index.php',
        };

        // URL beranda menggunakan path absolut
        $beranda = CAMPORA_BASE_URL . '/index.php';

        ?>
        <!DOCTYPE html>
        <html lang="id">

        <head>
            <meta charset="UTF-8">

            <meta
                name="viewport"
                content="width=device-width, initial-scale=1"
            >

            <meta name="theme-color" content="#142030">

            <title>Akses dibatasi | CAMPORA</title>

            <style>
                * {
                    box-sizing: border-box;
                }

                body {
                    margin: 0;
                    min-height: 100vh;
                    min-height: 100svh;

                    display: grid;
                    place-items: center;

                    padding: 24px;

                    font-family:
                        "Plus Jakarta Sans",
                        "Segoe UI",
                        Arial,
                        sans-serif;

                    color: #142030;

                    background:
                        radial-gradient(
                            ellipse at 85% 90%,
                            #73255399,
                            transparent 55%
                        ),
                        linear-gradient(
                            145deg,
                            #142030,
                            #1e3442
                        );
                }

                .error-card {
                    width: min(100%, 540px);

                    padding: clamp(26px, 6vw, 48px);

                    text-align: center;

                    border-radius: 30px;

                    background: linear-gradient(
                        145deg,
                        #fff8f1,
                        #e9d8c8
                    );

                    box-shadow:
                        inset 1px 2px 4px #ffffffaa,
                        0 24px 64px #080d1b66;
                }

                .brand {
                    font-weight: 850;
                    letter-spacing: 0.1em;
                    font-size: 20px;
                }

                .brand svg {
                    width: 30px;
                    vertical-align: middle;
                    margin-right: 6px;
                }

                .error-icon {
                    display: grid;
                    place-items: center;

                    width: 82px;
                    height: 82px;

                    margin: 30px auto 16px;

                    border-radius: 25px;

                    color: #732553;

                    background: linear-gradient(
                        145deg,
                        #ffd5e2,
                        #ffacc7
                    );

                    box-shadow:
                        inset 2px 2px 4px #ffffff88,
                        0 8px 16px #73255322;
                }

                .error-icon svg {
                    width: 40px;
                    height: 40px;
                }

                .error-code {
                    color: #732553;
                    font-size: 13px;
                    font-weight: 800;
                    letter-spacing: 0.15em;
                }

                h1 {
                    font-size: clamp(30px, 6vw, 40px);
                    margin: 8px 0 12px;
                    letter-spacing: -0.04em;
                }

                p {
                    color: #635961;
                    line-height: 1.65;
                    margin: 0 auto 26px;
                    max-width: 380px;
                }

                .actions {
                    display: flex;
                    flex-wrap: wrap;
                    justify-content: center;
                    gap: 12px;
                }

                .btn {
                    display: inline-flex;

                    align-items: center;
                    justify-content: center;

                    padding: 14px 20px;

                    border-radius: 999px;

                    font-weight: 750;
                    font-size: 14px;

                    text-decoration: none;
                    color: #142030;

                    border: 1px solid #14203044;

                    transition:
                        background 0.2s,
                        transform 0.2s;
                }

                .btn-primary {
                    background: linear-gradient(
                        145deg,
                        #ff9bbb,
                        #ff5c8d
                    );

                    border-color: #ff9bbb;

                    box-shadow:
                        inset 0 2px 2px #ffffff66,
                        0 5px 12px #73255325;
                }

                .btn:hover {
                    transform: translateY(-2px);
                }

                .btn:focus-visible {
                    outline: 3px solid #732553;
                    outline-offset: 3px;
                }

                @media (max-width: 420px) {
                    .actions {
                        flex-direction: column;
                    }
                }
            </style>
        </head>

        <body>

            <main class="error-card">

                <!-- Logo CAMPORA -->
                <div class="brand">

                    <svg
                        viewBox="0 0 36 28"
                        aria-hidden="true"
                    >
                        <path
                            fill="#ff5c8d"
                            d="M0 25 13 3l7 12-5 10H9l4-8-3-5-7 13z"
                        />

                        <path
                            fill="#732553"
                            d="m17 25 9-17 10 17h-7l-4-7-4 7z"
                        />
                    </svg>

                    CAMPORA

                </div>

                <!-- Ikon akses dibatasi -->
                <div class="error-icon" aria-hidden="true">

                    <svg
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="1.8"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                    >
                        <rect
                            x="5"
                            y="10"
                            width="14"
                            height="11"
                            rx="3"
                        />

                        <path
                            d="M8 10V7a4 4 0 0 1 8 0v3M12 14v3"
                        />
                    </svg>

                </div>

                <!-- Informasi error -->
                <div class="error-code">
                    ERROR 403
                </div>

                <h1>Akses dibatasi</h1>

                <p>
                    Akunmu tidak memiliki izin untuk membuka
                    halaman ini. Silakan kembali ke dashboard
                    sesuai role akunmu atau ke beranda CAMPORA.
                </p>

                <!-- Tombol navigasi -->
                <div class="actions">

                    <a
                        class="btn btn-primary"
                        href="<?= htmlspecialchars(
                            $dashboard,
                            ENT_QUOTES,
                            'UTF-8'
                        ) ?>"
                    >
                        Kembali ke Dashboard
                    </a>

                    <a
                        class="btn"
                        href="<?= htmlspecialchars(
                            $beranda,
                            ENT_QUOTES,
                            'UTF-8'
                        ) ?>"
                    >
                        Kembali ke Beranda
                    </a>

                </div>

            </main>

        </body>

        </html>

        <?php
        exit;
    }

    return $pengguna;
}