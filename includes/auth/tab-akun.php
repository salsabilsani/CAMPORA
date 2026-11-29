<?php
declare(strict_types=1);

$halamanAkun = basename($_SERVER['SCRIPT_NAME']);
?>

<nav class="account-switch" aria-label="Akses akun">
    <a href="login.php"<?= $halamanAkun === 'login.php' ? ' aria-current="page"' : '' ?>>
        Masuk
    </a>

    <a href="register.php"<?= $halamanAkun === 'register.php' ? ' aria-current="page"' : '' ?>>
        Daftar
    </a>
</nav>