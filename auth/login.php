<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/akses.php';

// Ambil dan validasi redirect dari URL.
$redirectUser = redirectUserAman($_GET['redirect'] ?? null);

// Jika pengguna sudah login, arahkan sesuai role.
if (isset($_SESSION['pengguna'])) {
    $pengguna = wajibRole(
        $koneksi,
        ['admin', 'staff', 'user']
    );

    if (
        $pengguna['role'] === 'user' &&
        $redirectUser !== null
    ) {
        header('Location: ../' . $redirectUser);
    } else {
        header(
            'Location: ' .
            tujuanSetelahLogin($pengguna['role'])
        );
    }

    exit;
}

// Token keamanan form.
$_SESSION['auth_token'] ??= bin2hex(random_bytes(32));

$email = '';
$error = '';

$baruDaftar = !empty($_SESSION['baru_daftar']);
unset($_SESSION['baru_daftar']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['token'] ?? '';
    $emailInput = $_POST['email'] ?? '';
    $password = $_POST['password'] ?? '';

    // Ambil redirect dari form POST.
    $redirectUser = redirectUserAman(
        $_POST['redirect'] ?? null
    );

    $email = is_string($emailInput)
        ? trim($emailInput)
        : '';

    if (
        !is_string($token) ||
        !hash_equals($_SESSION['auth_token'], $token)
    ) {
        $error = 'Form sudah kedaluwarsa. Silakan coba masuk kembali.';
    } elseif (
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        !is_string($password) ||
        $password === ''
    ) {
        $error = 'Masukkan email yang valid dan isi password.';
    } else {
        $stmt = $koneksi->prepare(
            'SELECT id_pengguna, nama, email, role, password_hash
             FROM pengguna
             WHERE email = ? AND aktif = 1'
        );

        $stmt->bind_param('s', $email);
        $stmt->execute();

        $pengguna = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (
            $pengguna &&
            password_verify(
                $password,
                $pengguna['password_hash']
            )
        ) {
            // Perbarui session ID setelah login berhasil.
            session_regenerate_id(true);

            $_SESSION['pengguna'] = [
                'id_pengguna' => (int) $pengguna['id_pengguna'],
                'nama'        => $pengguna['nama'],
                'email'       => $pengguna['email'],
                'role'        => $pengguna['role'],
            ];

            // Buat token baru setelah login.
            $_SESSION['auth_token'] = bin2hex(
                random_bytes(32)
            );

            // User boleh kembali ke halaman reservasi.
            if (
                $pengguna['role'] === 'user' &&
                $redirectUser !== null
            ) {
                header(
                    'Location: ../' . $redirectUser,
                    true,
                    303
                );
            } else {
                // Admin dan Staff tetap ke dashboard masing-masing.
                header(
                    'Location: ' .
                    tujuanSetelahLogin($pengguna['role']),
                    true,
                    303
                );
            }

            exit;
        }

        $error = 'Email atau password salah, atau akun belum aktif.';
    }
}

function teksLogin(string $nilai): string
{
    return htmlspecialchars(
        $nilai,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#142030">
    <title>Masuk | CAMPORA</title>

    <style>
        :root {
            --ink: #142030;
            --sea: #1e3442;
            --plum: #732553;
            --pink: #ff5c8d;
            --tan: #e9d8c8;
            --blue: #85a3b2;
            --cream: #fff8f1;
            --muted: #635961;

            font-family: "Plus Jakarta Sans", "Segoe UI", Arial, sans-serif;
            color: var(--ink);
        }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            min-height: 100vh;
            min-height: 100svh;
            display: grid;
            place-items: center;
            padding: clamp(20px, 5vw, 72px);
            background:
                radial-gradient(ellipse at 92% 95%, #73255388, transparent 48%),
                radial-gradient(ellipse at 10% 5%, #365267, transparent 52%),
                var(--ink);
        }

        h1, p { margin: 0; }
        a { color: inherit; }
        input, button { font: inherit; }
        button { cursor: pointer; }
        [hidden] { display: none !important; }

        :focus-visible {
            outline: 3px solid var(--plum);
            outline-offset: 4px;
        }

        /* Bingkai utama */

        .login-layout {
            width: min(1080px, 100%);
            display: grid;
            grid-template-columns: 1.08fr 1fr;
            overflow: hidden;
            border: 1px solid #ffffff38;
            border-radius: 34px;
            background: var(--tan);
            box-shadow:
                0 28px 70px #080d1b66,
                0 4px 12px #080d1b33;
        }

        /* Panel ilustrasi */

        .camp-scene {
            position: relative;
            isolation: isolate;
            display: flex;
            align-items: flex-start;
            min-height: 610px;
            padding: 32px;
            background-color: var(--sea);
            background-image:
                linear-gradient(180deg, #14203077, transparent 35%),
                url("../assets/img/hero-campora.png"),
                linear-gradient(145deg, var(--ink), var(--plum));
            background-size: cover;
            background-position: center, 72% center, center;
        }

        .brand {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            padding: 10px 17px;
            border: 1px solid #ffffff38;
            border-radius: 999px;
            background: #142030df;
            color: #fff8f1;
            text-decoration: none;
            font-size: 18px;
            font-weight: 800;
            letter-spacing: .06em;
            box-shadow: inset 0 1px 1px #ffffff21;
        }

        .brand svg { width: 30px; height: 26px; }
        .brand:focus-visible { outline-color: #ffb9cf; }

        /* Panel akun */

        .account-panel {
            display: flex;
            flex-direction: column;
            justify-content: center;
            padding: clamp(30px, 4.5vw, 64px);
            background:
                radial-gradient(ellipse at top right, #fffaf5 5%, transparent 60%),
                linear-gradient(145deg, #f7ebe0, var(--tan));
            box-shadow: inset 1px 2px 3px #ffffffaa;
        }

        .account-switch {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 4px;
            margin-bottom: 34px;
            padding: 5px;
            border-radius: 999px;
            background: #e6d6ca;
            box-shadow: inset 1px 2px 4px #70554624, 0 1px 1px #fff9;
        }

        .account-switch a {
            display: grid;
            place-items: center;
            min-height: 40px;
            border-radius: 999px;
            color: #51414a;
            text-decoration: none;
            font-size: 14px;
            font-weight: 750;
        }

        .account-switch [aria-current="page"] {
            color: white;
            background: linear-gradient(135deg, #883460, var(--plum));
            box-shadow: inset 0 1px 2px #ffffff40, 0 2px 5px #63264c40;
        }

        h1 {
            max-width: 12ch;
            font-size: clamp(36px, 4vw, 52px);
            line-height: 1.02;
            letter-spacing: -.065em;
        }

        .intro {
            margin-top: 12px;
            color: var(--muted);
            font-size: 15px;
            line-height: 1.6;
        }

        .login-form {
            display: grid;
            gap: 18px;
            margin-top: 26px;
        }

        .field label {
            display: inline-block;
            margin-bottom: 7px;
            font-size: 14px;
            font-weight: 750;
        }

        .field input {
            width: 100%;
            min-width: 0;
            min-height: 48px;
            padding: 12px 15px;
            border: 1px solid #bca99b;
            border-radius: 14px;
            color: var(--ink);
            background: #fffbf7;
            font-size: 16px;
            box-shadow: inset 0 2px 4px #704b3910;
        }

        .field input::placeholder { color: #766c70; }

        .field input:focus {
            outline: 3px solid #7325532b;
            outline-offset: 1px;
            border-color: var(--plum);
            background: white;
        }

        .password-box { position: relative; }
        .password-box.has-toggle input { padding-right: 54px; }

        .password-toggle {
            position: absolute;
            top: 50%;
            right: 4px;
            display: grid;
            place-items: center;
            width: 42px;
            height: 40px;
            transform: translateY(-50%);
            border: 0;
            border-radius: 10px;
            background: transparent;
            color: var(--plum);
        }

        .password-toggle:hover { background: #7325530d; }
        .password-toggle svg { width: 21px; height: 21px; }
        .eye-slash { display: none; }
        .password-toggle[aria-pressed="true"] .eye-slash { display: block; }

        .submit-button {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 12px;
            min-height: 48px;
            margin-top: 4px;
            border: 1px solid #e95787;
            border-radius: 999px;
            color: var(--ink);
            background: linear-gradient(145deg, #ff9fbc, var(--pink) 72%);
            font-weight: 800;
            box-shadow:
                inset 0 2px 2px #ffd0e0,
                inset 0 -2px 3px #a72e5940,
                0 5px 10px #73255322;
        }

        .back-link {
            align-self: center;
            margin-top: 22px;
            padding: 5px;
            color: var(--plum);
            font-size: 14px;
            font-weight: 700;
            text-underline-offset: 4px;
        }

        .message {
            margin-top: 18px;
            padding: 11px 14px;
            border: 1px solid;
            border-radius: 12px;
            font-size: 14px;
            line-height: 1.5;
        }

        .message-success {
            color: #254b42;
            border-color: #a7c6bc;
            background: #edf6ee;
        }

        .message-error {
            color: #762746;
            border-color: #e4adbf;
            background: #fff0f3;
        }

        @media (prefers-reduced-motion: no-preference) {
            .login-layout { animation: enter .45s ease-out both; }

            .submit-button {
                transition: transform .18s ease, filter .18s ease;
            }

            .submit-button:hover {
                transform: translateY(-1px);
                filter: brightness(1.035);
            }

            .submit-button:active { transform: translateY(1px); }

            @keyframes enter {
                from { opacity: 0; transform: translateY(10px); }
                to { opacity: 1; transform: translateY(0); }
            }
        }

        @media (max-width: 720px) {
            body { padding: 18px 14px; }

            .login-layout {
                max-width: 480px;
                grid-template-columns: 1fr;
                border-radius: 25px;
            }

            .camp-scene {
                min-height: 120px;
                padding: 16px;
                background-position: center, 65% 68%, center;
            }

            .brand { font-size: 15px; padding: 8px 13px; }
            .brand svg { width: 25px; }

            .account-panel { padding: 24px clamp(18px, 5vw, 30px); }
            .account-switch { margin-bottom: 22px; }
            h1 { max-width: none; font-size: clamp(31px, 8vw, 38px); }
            .login-form { margin-top: 20px; gap: 15px; }
            .back-link { margin-top: 16px; }
        }
    </style>
</head>

<body>
    <main class="login-layout">
        <div class="camp-scene">
            <a class="brand" href="../index.php" aria-label="Beranda CAMPORA">
                <svg viewBox="0 0 36 32" aria-hidden="true">
                    <path fill="#ff739d" d="M1 27 14 5l8 14-5 3-3-6-7 12z"/>
                    <path fill="#ffd1df" d="m18 23 7-14 11 19h-7l-4-8-4 7z"/>
                </svg>
                CAMPORA
            </a>
        </div>

        <section class="account-panel" aria-labelledby="login-title">
            <?php require dirname(__DIR__) . '/includes/auth/tab-akun.php'; ?>

            <h1 id="login-title">Masuk ke CAMPORA</h1>
            <p class="intro">Gunakan email dan password yang terdaftar.</p>

            <?php if ($baruDaftar): ?>
                <p class="message message-success" role="status">
                    Akunmu sudah dibuat. Silakan masuk.
                </p>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
                <p class="message message-error" id="login-error" role="alert">
                    <?= teksLogin($error) ?>
                </p>
            <?php endif; ?>

            <form class="login-form" method="post"
                  <?= $error !== '' ? 'aria-describedby="login-error"' : '' ?>>
                <input
                    type="hidden"
                    name="token"
                    value="<?= teksLogin($_SESSION['auth_token']) ?>"
                >

                <?php if ($redirectUser !== null): ?>
                <input
                    type="hidden"
                    name="redirect"
                    value="<?= teksLogin($redirectUser) ?>"
                >
            <?php endif; ?>

                <div class="field">
                    <label for="email">Email</label>
                    <input
                        id="email"
                        type="email"
                        name="email"
                        autocomplete="username"
                        autocapitalize="none"
                        spellcheck="false"
                        maxlength="190"
                        placeholder="nama@email.com"
                        value="<?= teksLogin($email) ?>"
                        required
                    >
                </div>

                <div class="field">
                    <label for="password">Password</label>
                    <div class="password-box" id="password-box">
                        <input
                            id="password"
                            type="password"
                            name="password"
                            autocomplete="current-password"
                            required
                        >

                        <button
                            class="password-toggle"
                            id="password-toggle"
                            type="button"
                            aria-label="Tampilkan password"
                            aria-controls="password"
                            aria-pressed="false"
                            hidden
                        >
                            <svg viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="1.7"
                                 stroke-linecap="round" stroke-linejoin="round"
                                 aria-hidden="true">
                                <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/>
                                <circle cx="12" cy="12" r="3"/>
                                <path class="eye-slash" d="M3 3l18 18"/>
                            </svg>
                        </button>
                    </div>
                </div>

                <button class="submit-button" type="submit">
                    Masuk <span aria-hidden="true">→</span>
                </button>
            </form>

            <a class="back-link" href="../index.php">← Kembali ke beranda</a>
        </section>
    </main>

    <script>
        const passwordInput = document.getElementById('password');
        const passwordToggle = document.getElementById('password-toggle');
        const passwordBox = document.getElementById('password-box');

        passwordToggle.hidden = false;
        passwordBox.classList.add('has-toggle');

        passwordToggle.addEventListener('click', () => {
            const showPassword = passwordInput.type === 'password';

            passwordInput.type = showPassword ? 'text' : 'password';
            passwordToggle.setAttribute('aria-pressed', String(showPassword));
        });
    </script>
</body>
</html>