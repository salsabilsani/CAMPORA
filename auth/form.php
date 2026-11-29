<?php
if (!isset($register)) { http_response_code(404); exit; }
require dirname(__DIR__) . '/includes/init.php';
if (isset($_SESSION['pengguna'])) {
    header('Location: ../index.php');
    exit;
}
$_SESSION['auth_token'] ??= bin2hex(random_bytes(32));
function field($name) {
    return isset($_POST[$name]) && is_string($_POST[$name]) ? $_POST[$name] : '';
}
function e($text) { return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
$email = trim(field('email'));
$nama = trim(field('nama'));
$error = '';
$title = $register ? 'Sign up' : 'Sign in';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $password = field('password');
    if (!hash_equals($_SESSION['auth_token'], field('token'))) {
        $error = 'Form kedaluwarsa. Coba lagi.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
        $error = 'Masukkan alamat email yang valid.';
    } elseif ($register && ($nama === '' || mb_strlen($nama) > 100 || strlen($password) < 8 || strlen($password) > 72 || strpos($password, chr(0)) !== false)) {
        $error = 'Periksa nama dan gunakan password 8–72 byte.';
    } elseif ($register && $password !== field('konfirmasi')) {
        $error = 'Konfirmasi password belum cocok.';
    } elseif ($register) {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $koneksi->prepare("INSERT INTO pengguna (nama,email,password_hash,role) VALUES (?,?,?,'user')");
        $stmt->bind_param('sss', $nama, $email, $hash);
        try {
            $stmt->execute();
            $_SESSION['baru_daftar'] = true;
            header('Location: login.php', true, 303);
            exit;
        } catch (mysqli_sql_exception $ex) {
            $error = $ex->getCode() == 1062 ? 'Email sudah terdaftar. Silakan sign in.' : 'Pendaftaran gagal. Silakan coba kembali.';
        }
    } else {
        $stmt = $koneksi->prepare('SELECT id_pengguna,nama,role,password_hash FROM pengguna WHERE email=? AND aktif=1');
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $account = $stmt->get_result()->fetch_assoc();
        if ($account && password_verify($password, $account['password_hash'])) {
            session_regenerate_id(true);
            unset($account['password_hash']);
            $_SESSION['pengguna'] = $account;
            $_SESSION['auth_token'] = bin2hex(random_bytes(32));
            header('Location: ../index.php', true, 303);
            exit;
        }
        $error = 'Email atau password salah, atau akun belum aktif.';
    }
}
?>
<!doctype html>
<html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $title ?> · CAMPORA</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f6eee7;color:#142030;font:16px/1.5 system-ui,sans-serif}main{max-width:440px;margin:6vh auto;padding:20px}a{color:#732553;font-weight:700}.brand{text-decoration:none;letter-spacing:.08em}section{background:#e9d8c8;border-radius:26px;margin-top:22px;padding:26px;box-shadow:inset 2px 3px 7px #fff9,0 9px 20px #14203020}h1{margin:0 0 14px}label{display:block;margin:12px 0;font-weight:bold}input,button{font:inherit;width:100%;border-radius:12px;padding:12px}input{display:block;margin-top:5px;background:#fffbf7;border:1px solid #958478}button{margin-top:12px;background:#ff5c8d;color:#142030;font-weight:bold;border:0;box-shadow:inset 2px 3px 5px #fff6,0 3px 8px #73255322;cursor:pointer}a:focus-visible,input:focus-visible,button:focus-visible{outline:3px solid #732553;outline-offset:3px}
</style></head>
<body><main><a class="brand" href="../index.php">▲ CAMPORA</a><section><h1><?= $title ?></h1>
<?php if (!$register && !empty($_SESSION['baru_daftar'])): unset($_SESSION['baru_daftar']); ?><p role="status">Akunmu sudah dibuat. Silakan masuk.</p><?php endif ?>
<?php if ($error): ?><p role="alert"><?= e($error) ?></p><?php endif ?>
<form method="post">
<input type="hidden" name="token" value="<?= e($_SESSION['auth_token']) ?>">
<?php if ($register): ?><label>Nama lengkap<input name="nama" autocomplete="name" maxlength="100" value="<?= e($nama) ?>" required></label><?php endif ?>
<label>Email<input type="email" name="email" autocomplete="username" maxlength="190" value="<?= e($email) ?>" required></label>
<label>Password<input type="password" name="password" autocomplete="<?= $register ? 'new-password' : 'current-password' ?>" required></label>
<?php if ($register): ?><small>Gunakan minimal 8 karakter.</small><label>Konfirmasi password<input type="password" name="konfirmasi" autocomplete="new-password" required></label><?php endif ?>
<button><?= $register ? 'Buat akun pelanggan' : 'Masuk' ?></button></form>
<p><?= $register ? 'Sudah punya akun?' : 'Belum punya akun?' ?> <a href="<?= $register ? 'login.php' : 'register.php' ?>"><?= $register ? 'Sign in' : 'Sign up' ?></a></p>
</section></main></body></html>
