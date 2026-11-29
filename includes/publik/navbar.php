<nav class="navbar" id="navbar" aria-label="Navigasi utama">
    <a class="brand" href="#atas" aria-label="CAMPORA, beranda">
        <svg viewBox="0 0 36 32" aria-hidden="true">
            <path fill="#ff739d" d="M1 27 14 5l8 14-5 3-3-6-7 12z"/>
            <path fill="#ffd1df" d="m18 23 7-14 11 19h-7l-4-8-4 7z"/>
        </svg>
        CAMPORA
    </a>

    <button
        class="nav-toggle"
        id="nav-toggle"
        type="button"
        aria-expanded="false"
        aria-controls="nav-content"
    >
        Menu
    </button>

    <div class="nav-content" id="nav-content">
        <div class="nav-links">
            <a href="#atas">Beranda</a>
            <a href="#katalog">Katalog</a>
            <a href="#panduan">Cara sewa</a>
            <a href="#artikel">Artikel</a>
            <a href="#kontak">Kontak</a>
        </div>

        <div class="nav-account">
            <?php if ($user !== null): ?>
                <span class="username"><?= camporaText($user['nama']) ?></span>

                <form action="auth/logout.php" method="post">
                    <input
                        type="hidden"
                        name="token"
                        value="<?= camporaText($_SESSION['auth_token'] ?? '') ?>"
                    >
                    <button class="pill ghost" type="submit">Keluar</button>
                </form>
            <?php else: ?>
                <a class="pill ghost" href="auth/login.php">Masuk</a>
                <a class="pill pink" href="auth/register.php">Daftar</a>
            <?php endif; ?>
        </div>
    </div>
</nav>