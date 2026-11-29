<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/akses.php';

if (isset($_SESSION['pengguna'])) {
    $pengguna = wajibRole($koneksi, ['admin', 'staff', 'user']);

    header('Location: ' . tujuanSetelahLogin($pengguna['role']));
    exit;
}

$_SESSION['auth_token'] ??= bin2hex(random_bytes(32));

function teksDaftar(string $nilai): string
{
    return htmlspecialchars($nilai, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function inputDaftar(string $nama): string
{
    $nilai = $_POST[$nama] ?? '';
    return is_string($nilai) ? $nilai : '';
}

$nama = '';
$email = '';
$telepon = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = inputDaftar('token');
    $nama = trim(inputDaftar('nama'));
    $email = trim(inputDaftar('email'));
    $telepon = trim(inputDaftar('no_telepon'));

    // Spasi yang diketik pengguna termasuk bagian dari password.
    $password = inputDaftar('password');
    $konfirmasi = inputDaftar('konfirmasi_password');

    // Contoh: +62 812-3456-7890 disimpan sebagai +6281234567890.
    $nomorBersih = str_replace([' ', '-', '(', ')'], '', $telepon);

    if (!hash_equals($_SESSION['auth_token'], $token)) {
        $error = 'Form sudah kedaluwarsa. Silakan kirim ulang formulir ini.';
    } elseif ($nama === '' || !preg_match('/^.{1,100}$/usD', $nama)) {
        $error = 'Isi nama lengkap, maksimal 100 karakter.';
    } elseif (strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Masukkan alamat email yang valid.';
    } elseif ($telepon !== '' && !preg_match('/^\+?[0-9]{8,15}$/D', $nomorBersih)) {
        $error = 'Periksa nomor telepon. Gunakan 8–15 digit, misalnya 081234567890.';
    } elseif (!preg_match('/^.{8,}$/usD', $password)) {
        $error = 'Gunakan password minimal 8 karakter.';
    } elseif (strlen($password) > 72 || strpos($password, "\0") !== false) {
        $error = 'Password terlalu panjang atau mengandung karakter yang tidak didukung.';
    } elseif ($password !== $konfirmasi) {
        $error = 'Konfirmasi password belum sama dengan password.';
    } else {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $nomorSimpan = $telepon === '' ? null : $nomorBersih;

        // Email memiliki UNIQUE index. Ini juga menangani dua pendaftaran bersamaan.
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

        try {
            $stmt = $koneksi->prepare(
                "INSERT INTO pengguna (nama, email, no_telepon, password_hash, role)
                 VALUES (?, ?, ?, ?, 'user')"
            );

            $stmt->bind_param('ssss', $nama, $email, $nomorSimpan, $hash);
            $stmt->execute();
            $stmt->close();

            $_SESSION['baru_daftar'] = true;

            header('Location: login.php', true, 303);
            exit;
        } catch (mysqli_sql_exception $exception) {
            if ((int) $exception->getCode() === 1062) {
                $error = 'Email ini sudah terdaftar. Silakan masuk atau gunakan email lain.';
            } else {
                error_log('CAMPORA register: kesalahan database ' . $exception->getCode());
                $error = 'Akun belum berhasil disimpan. Silakan coba kembali.';
            }
        }
    }
}
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#142030">
    <title>Daftar | CAMPORA</title>

    <style>
        :root {
            --ink: #142030;
            --sea: #1e3442;
            --plum: #732553;
            --pink: #ff5c8d;
            --tan: #e9d8c8;
            --muted: #635961;

            font-family: "Plus Jakarta Sans", "Segoe UI", Arial, sans-serif;
            color: var(--ink);
        }

        * { box-sizing: border-box; }

        body {
            min-height: 100vh;
            min-height: 100svh;
            margin: 0;
            padding: clamp(18px, 3vw, 48px);
            display: grid;
            place-items: center;
            background:
                radial-gradient(ellipse at 92% 95%, #73255388, transparent 48%),
                radial-gradient(ellipse at 10% 5%, #365267, transparent 52%),
                var(--ink);
        }

        h1, p { margin: 0; }

        input, button { font: inherit; }

        a { color: inherit; }

        :focus-visible {
            outline: 3px solid var(--plum);
            outline-offset: 4px;
        }

        .register-layout {
            display: grid;
            grid-template-columns: 1fr 1.05fr;
            width: min(1080px, 100%);
            overflow: hidden;
            border: 1px solid #ffffff38;
            border-radius: 34px;
            background: var(--tan);
            box-shadow: 0 28px 70px #080d1b66, 0 4px 12px #080d1b33;
        }

        /* Ilustrasi di sisi kiri */

        .camp-scene {
            display: flex;
            align-items: flex-start;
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

        .brand svg {
            width: 30px;
            height: 26px;
        }

        .brand:focus-visible { outline-color: #ffb9cf; }

        /* Panel pendaftaran */

        .account-panel {
            min-width: 0;
            padding: clamp(28px, 3.8vw, 52px);
            background:
                radial-gradient(ellipse at top right, #fffaf5 5%, transparent 60%),
                linear-gradient(145deg, #f7ebe0, var(--tan));
            box-shadow: inset 1px 2px 3px #ffffffaa;
        }

        .account-switch {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 4px;
            margin-bottom: 26px;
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
            font-size: clamp(34px, 3.8vw, 48px);
            line-height: 1.06;
            letter-spacing: -.06em;
        }

        .intro {
            margin-top: 10px;
            color: var(--muted);
            font-size: 15px;
            line-height: 1.55;
        }

        .register-form {
            display: grid;
            gap: 15px;
            margin-top: 24px;
        }

        .field {
            display: grid;
            gap: 6px;
            min-width: 0;
        }

        .field label {
            font-size: 14px;
            font-weight: 750;
        }

        .optional, .hint {
            color: var(--muted);
            font-size: 13px;
            font-weight: 400;
        }

        .field input {
            width: 100%;
            min-width: 0;
            min-height: 46px;
            padding: 11px 14px;
            border: 1px solid #bca99b;
            border-radius: 13px;
            background: #fffbf7;
            color: var(--ink);
            font-size: 16px;
            box-shadow: inset 0 2px 4px #704b3910;
        }

        .field input:focus {
            outline: 3px solid #7325532b;
            outline-offset: 1px;
            border-color: var(--plum);
            background: white;
        }

        .field input::placeholder { color: #766c70; }

        .show-password {
            display: inline-flex;
            align-items: center;
            gap: 9px;
            width: fit-content;
            min-height: 32px;
            font-size: 14px;
            cursor: pointer;
        }

        .show-password[hidden] { display: none; }

        .show-password input {
            width: 17px;
            height: 17px;
            margin: 0;
            accent-color: var(--plum);
        }

        .submit-button {
            min-height: 48px;
            padding: 12px 18px;
            border: 1px solid #e95787;
            border-radius: 999px;
            color: var(--ink);
            background: linear-gradient(145deg, #ff9fbc, var(--pink) 72%);
            font-weight: 800;
            cursor: pointer;
            box-shadow:
                inset 0 2px 2px #ffd0e0,
                inset 0 -2px 3px #a72e5940,
                0 5px 10px #73255322;
        }

        .submit-button span { margin-left: 8px; }

        .back-link {
            display: block;
            width: fit-content;
            margin: 18px auto 0;
            padding: 4px;
            color: var(--plum);
            font-size: 14px;
            font-weight: 700;
            text-underline-offset: 4px;
        }

        .message-error {
            margin-top: 16px;
            padding: 11px 14px;
            border: 1px solid #e4adbf;
            border-radius: 12px;
            background: #fff0f3;
            color: #762746;
            font-size: 14px;
            line-height: 1.5;
        }

        @media (prefers-reduced-motion: no-preference) {
            .register-layout { animation: enter .4s ease-out both; }

            .submit-button {
                transition: transform .18s ease, filter .18s ease;
            }

            .submit-button:hover {
                transform: translateY(-1px);
                filter: brightness(1.035);
            }

            .submit-button:active { transform: translateY(1px); }

            @keyframes enter {
                from { opacity: 0; transform: translateY(8px); }
                to { opacity: 1; transform: translateY(0); }
            }
        }

        @media (max-width: 720px) {
            body { padding: 16px 12px; }

            .register-layout {
                max-width: 480px;
                grid-template-columns: 1fr;
                border-radius: 25px;
            }

            .camp-scene {
                min-height: 105px;
                padding: 14px;
                background-position: center, 65% 68%, center;
            }

            .brand { padding: 8px 13px; font-size: 15px; }
            .brand svg { width: 25px; }
            .account-panel { padding: 22px clamp(18px, 5vw, 30px); }
            .account-switch { margin-bottom: 20px; }
            .register-form { gap: 13px; margin-top: 19px; }
        }

    /* Samakan bingkai halaman Daftar dengan halaman Masuk. */
body {
    padding: clamp(20px, 5vw, 72px);
}

.register-layout {
    width: min(1080px, 100%);
    grid-template-columns: 1.08fr 1fr;
    min-height: 610px;
    border-radius: 34px;
}

.account-panel {
    display: flex;
    flex-direction: column;
    justify-content: center;
    padding: 26px clamp(30px, 4.5vw, 64px);
}

.account-switch {
    flex-shrink: 0;
    margin-bottom: 18px;
}

.register-form {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
    margin-top: 18px;
}

/* Nama, email, dan telepon memakai satu baris penuh. */
.register-form > .field,
.register-form > .show-password,
.register-form > .submit-button {
    grid-column: 1 / -1;
}

/* Kedua kolom password berbagi satu baris di laptop. */
.register-form > .field:has(#password),
.register-form > .field:has(#konfirmasi_password) {
    grid-column: auto;
    align-content: start;
}

.register-form .field {
    gap: 4px;
}

.back-link {
    margin-top: 12px;
}

/* Di HP, samakan lebar card dan tinggi ilustrasi dengan login. */
@media (max-width: 720px) {
    body {
        padding: 18px 14px;
    }

    .register-layout {
        max-width: 480px;
        min-height: auto;
        grid-template-columns: 1fr;
        border-radius: 25px;
    }

    .camp-scene {
        min-height: 120px;
        padding: 16px;
    }

    .account-panel {
        padding: 24px clamp(18px, 5vw, 30px);
    }

    .register-form {
        grid-template-columns: 1fr;
        gap: 15px;
    }
}
    </style>
</head>

<body>
    <main class="register-layout">
        <div class="camp-scene">
            <a class="brand" href="../index.php" aria-label="Beranda CAMPORA">
                <svg viewBox="0 0 36 32" aria-hidden="true">
                    <path fill="#ff739d" d="M1 27 14 5l8 14-5 3-3-6-7 12z"/>
                    <path fill="#ffd1df" d="m18 23 7-14 11 19h-7l-4-8-4 7z"/>
                </svg>
                CAMPORA
            </a>
        </div>

        <section class="account-panel" aria-labelledby="register-title">
            <?php require dirname(__DIR__) . '/includes/auth/tab-akun.php'; ?>

            <h1 id="register-title">Buat akun CAMPORA</h1>
            <p class="intro">Daftar untuk memesan perlengkapan dan melihat riwayat sewamu.</p>

            <?php if ($error !== ''): ?>
                <p class="message-error" id="register-error" role="alert">
                    <?= teksDaftar($error) ?>
                </p>
            <?php endif; ?>

            <form class="register-form" method="post"
                  <?= $error !== '' ? 'aria-describedby="register-error"' : '' ?>>
                <input
                    type="hidden"
                    name="token"
                    value="<?= teksDaftar($_SESSION['auth_token']) ?>"
                >

                <div class="field">
                    <label for="nama">Nama lengkap</label>
                    <input
                        id="nama"
                        name="nama"
                        type="text"
                        autocomplete="name"
                        maxlength="100"
                        value="<?= teksDaftar($nama) ?>"
                        required
                    >
                </div>

                <div class="field">
                    <label for="email">Email</label>
                    <input
                        id="email"
                        name="email"
                        type="email"
                        autocomplete="email"
                        autocapitalize="none"
                        spellcheck="false"
                        maxlength="190"
                        placeholder="nama@email.com"
                        value="<?= teksDaftar($email) ?>"
                        required
                    >
                </div>

                <div class="field">
                    <label for="no_telepon">
                        Nomor telepon <span class="optional">(opsional)</span>
                    </label>
                    <input
                        id="no_telepon"
                        name="no_telepon"
                        type="tel"
                        autocomplete="tel"
                        maxlength="24"
                        placeholder="081234567890"
                        value="<?= teksDaftar($telepon) ?>"
                    >
                </div>

                <div class="field">
                    <label for="password">Password</label>
                    <input
                        id="password"
                        name="password"
                        type="password"
                        autocomplete="new-password"
                        minlength="8"
                        aria-describedby="password-hint"
                        required
                    >
                    <span class="hint" id="password-hint">Gunakan minimal 8 karakter.</span>
                </div>

                <div class="field">
                    <label for="konfirmasi_password">Konfirmasi password</label>
                    <input
                        id="konfirmasi_password"
                        name="konfirmasi_password"
                        type="password"
                        autocomplete="new-password"
                        minlength="8"
                        required
                    >
                </div>

                <label class="show-password" id="show-password-label" hidden>
                    <input
                        id="show-password"
                        type="checkbox"
                        aria-controls="password konfirmasi_password"
                    >
                    Tampilkan password
                </label>

                <button class="submit-button" type="submit">
                    Buat akun <span aria-hidden="true">→</span>
                </button>
            </form>

            <a class="back-link" href="../index.php">← Kembali ke beranda</a>
        </section>
    </main>

    <script>
        const password = document.getElementById('password');
        const konfirmasi = document.getElementById('konfirmasi_password');
        const showPassword = document.getElementById('show-password');

        document.getElementById('show-password-label').hidden = false;

        showPassword.addEventListener('change', () => {
            const tipe = showPassword.checked ? 'text' : 'password';
            password.type = tipe;
            konfirmasi.type = tipe;
        });

        function cekKonfirmasi() {
            const berbeda = konfirmasi.value !== '' && konfirmasi.value !== password.value;

            konfirmasi.setCustomValidity(
                berbeda ? 'Konfirmasi password belum sama dengan password.' : ''
            );
        }

        password.addEventListener('input', cekKonfirmasi);
        konfirmasi.addEventListener('input', cekKonfirmasi);
    </script>
</body>
</html>