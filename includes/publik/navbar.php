<?php

// ==================================================
// KONFIGURASI NAVBAR PUBLIK
// ==================================================

$navRoot = dirname(__DIR__, 2);

$navBase = defined('CAMPORA_BASE_URL')
    ? rtrim(CAMPORA_BASE_URL, '/')
    : '/campora';

$navUser = $_SESSION['pengguna'] ?? null;

$navRole = $navUser['role'] ?? '';

$navEscape = static function ($value): string {
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
};

// Dashboard sesuai role.

$navDashboard = match ($navRole) {
    'admin' => $navBase . '/admin/dashboard.php',
    'staff' => $navBase . '/staff/dashboard.php',
    'user'  => $navBase . '/user/dashboard.php',
    default => $navBase . '/auth/login.php',
};

// ==================================================
// URL HALAMAN PUBLIK
// ==================================================

$navHome = $navBase . '/index.php';

$navCatalog = is_file($navRoot . '/katalog/index.php')
    ? $navBase . '/katalog/index.php'
    : $navHome . '#katalog';

$navArticle = is_file($navRoot . '/artikel/index.php')
    ? $navBase . '/artikel/index.php'
    : $navHome . '#artikel';

$navCurrentPage = $_SERVER['SCRIPT_NAME'] ?? '';

$navActive = match (true) {

    str_contains($navCurrentPage, '/katalog/') =>
        'katalog',

    str_contains($navCurrentPage, '/artikel/') =>
        'artikel',

    default => 'beranda',
};

// ==================================================
// JUMLAH BARANG KERANJANG
// ==================================================

$navCartCount = 0;

if ($navRole === 'user' && isset($koneksi)) {

    require_once $navRoot . '/includes/user/keranjang.php';

    try {

        $navCartCount = keranjangJumlah(
            $koneksi,
            (int) $navUser['id_pengguna']
        );

    } catch (Throwable $e) {

        error_log(
            'CAMPORA Navbar: ' . $e->getMessage()
        );
    }
}

?>

<style>

    /* ==========================================
       NAVBAR PUBLIK CAMPORA
    ========================================== */

    #navbar {
        box-sizing: border-box;
        position: relative;
        z-index: 50;

        display: flex;
        align-items: center;
        gap: 16px;

        width: 100%;
        min-height: 66px;

        padding: 10px 14px 10px 24px;

        border: 1px solid #ffffff33;
        border-radius: 36px;

        color: #fff8f3;

        background: linear-gradient(
            110deg,
            #142030f5,
            #1e3442f5 65%,
            #47223eef
        );

        box-shadow:
            inset 0 1px 1px #ffffff2b,
            0 8px 25px #090f223b;

        font-family:
            "Plus Jakarta Sans",
            "Segoe UI",
            Arial,
            sans-serif;
    }

    #navbar * {
        box-sizing: border-box;
    }

    #navbar a {
        text-decoration: none;
    }

    #navbar button {
        font: inherit;
        cursor: pointer;
    }

    #navbar form {
        margin: 0;
    }

    #navbar :focus-visible {
        outline: 3px solid #ffb4cc;
        outline-offset: 3px;
    }

    /* LOGO */

    #navbar .brand {
        display: inline-flex;
        align-items: center;
        gap: 9px;

        flex-shrink: 0;

        color: #fff8f3;

        font-size: 21px;
        font-weight: 900;
        letter-spacing: .035em;
    }

    #navbar .brand svg {
        width: 32px;
        height: 30px;
    }

    /* MENU UTAMA */

    #navbar .nav-content {
        display: flex;
        align-items: center;
        justify-content: space-between;

        flex: 1;
        gap: 14px;
    }

    #navbar .nav-links,
    #navbar .nav-account {
        display: flex;
        align-items: center;
        gap: 8px;
    }

    #navbar .nav-links {
        margin-inline: auto;
    }

    #navbar .nav-links a {
        display: inline-flex;
        align-items: center;

        padding: 10px 13px;

        border-radius: 999px;

        color: #fff8f3;

        font-size: 14px;
        font-weight: 700;

        white-space: nowrap;

        transition: background .2s ease;
    }

    #navbar .nav-links a:hover,
    #navbar .nav-links a.active {
        background: #ffffff19;
    }

    /* TOMBOL MASUK DAN DAFTAR */

    #navbar .pill,
    #navbar .nav-toggle {
        display: inline-flex;
        align-items: center;
        justify-content: center;

        gap: 8px;

        min-height: 42px;
        padding: 10px 19px;

        border: 1px solid transparent;
        border-radius: 999px;

        font-size: 14px;
        font-weight: 750;
        line-height: 1.2;

        white-space: nowrap;

        transition:
            filter .2s ease,
            transform .2s ease;
    }

    #navbar .pill:hover {
        filter: brightness(1.08);
    }

    #navbar .pink {
        color: #142030;

        background: linear-gradient(
            155deg,
            #ff9bb8,
            #ff5c8d 70%
        );

        box-shadow:
            inset 0 2px 2px #ffc4d6,
            inset 0 -2px 3px #9b31594d,
            0 4px 12px #32102333;
    }

    #navbar .ghost,
    #navbar .nav-toggle {
        color: #fff8f3;
        background: #14203066;
        border-color: #ffffff70;
    }

    /* ==========================================
       KERANJANG
    ========================================== */

    #navbar .nav-cart {
        display: inline-flex;
        align-items: center;
        justify-content: center;

        position: relative;

        flex-shrink: 0;

        width: 44px;
        height: 44px;

        border: 1px solid #ffffff40;
        border-radius: 50%;

        color: #fff8f3;
        background: #ffffff08;

        transition: background .2s ease;
    }

    #navbar .nav-cart:hover {
        background: #ffffff20;
    }

    #navbar .nav-cart svg {
        width: 23px;
        height: 23px;
    }

    #navbar .nav-cart-count {
        position: absolute;

        top: -5px;
        right: -3px;

        display: grid;
        place-items: center;

        min-width: 18px;
        height: 18px;

        padding: 0 4px;

        border-radius: 999px;

        color: #142030;
        background: #ff9bb8;

        font-size: 10px;
        font-weight: 900;
    }

    /* ==========================================
       DROPDOWN PROFIL
    ========================================== */

    #navbar .nav-profile {
        position: relative;
    }

    #navbar .nav-profile summary {
        display: flex;
        align-items: center;
        gap: 8px;

        min-height: 42px;
        padding: 8px 11px;

        border-radius: 999px;

        color: #fff8f3;

        cursor: pointer;
        list-style: none;
    }

    #navbar .nav-profile summary::-webkit-details-marker {
        display: none;
    }

    #navbar .nav-profile summary:hover,
    #navbar .nav-profile[open] summary {
        background: #ffffff19;
    }

    #navbar .nav-profile svg {
        width: 20px;
        height: 20px;

        flex-shrink: 0;

        color: #ffd0df;
    }

    #navbar .username {
        max-width: 15ch;

        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;

        font-size: 14px;
    }

    #navbar .nav-profile .profile-arrow {
        width: 14px;
        height: 14px;

        transition: transform .2s ease;
    }

    #navbar .nav-profile[open] .profile-arrow {
        transform: rotate(180deg);
    }

    #navbar .nav-profile-menu {
        position: absolute;

        top: calc(100% + 12px);
        right: 0;

        z-index: 60;

        width: 215px;
        padding: 7px;

        background: linear-gradient(
            145deg,
            #1e3442,
            #28243b
        );

        border: 1px solid #ffffff30;
        border-radius: 17px;

        box-shadow: 0 12px 28px #090f2255;
    }

    #navbar .nav-profile-menu a {
        display: flex;
        align-items: center;
        gap: 10px;

        padding: 12px;

        border-radius: 10px;

        color: #fff8f3;

        font-size: 14px;
        font-weight: 600;

        white-space: nowrap;
    }

    #navbar .nav-profile-menu a:hover {
        background: #ffffff19;
    }

    /* ==========================================
       MOBILE NAVIGATION
    ========================================== */

    #navbar .nav-toggle {
        display: none;
    }

    @media (max-width: 1050px) {

        #navbar {
            flex-wrap: wrap;
            justify-content: space-between;

            border-radius: 25px;
            padding: 12px 16px;
        }

        #navbar[data-ready] .nav-toggle {
            display: inline-flex;
        }

        #navbar .nav-content {
            flex-basis: 100%;
            flex-direction: column;
            align-items: stretch;

            padding: 5px 0 8px;
        }

        #navbar[data-ready][data-open="false"] .nav-content {
            display: none;
        }

        #navbar .nav-links {
            margin: 0;

            flex-direction: column;
            align-items: stretch;

            gap: 3px;
        }

        #navbar .nav-links a {
            padding: 12px 14px;
            border-radius: 12px;
        }

        #navbar .nav-account {
            flex-wrap: wrap;
            justify-content: flex-start;

            padding: 12px 6px 0;

            border-top: 1px solid #ffffff26;
        }

        #navbar .nav-profile-menu {
            position: static;

            margin-top: 8px;

            width: min(215px, 100%);
        }
    }

    @media (max-width: 420px) {

        #navbar .brand {
            font-size: 18px;
        }

        #navbar .brand svg {
            width: 28px;
        }

        #navbar .username {
            max-width: 11ch;
        }

        #navbar .pill {
            padding: 10px 14px;
        }
    }

    @media (prefers-reduced-motion: reduce) {

        #navbar * {
            transition: none !important;
        }
    }

</style>

<nav
    class="navbar"
    id="navbar"
    aria-label="Navigasi utama"
>

    <!-- ======================================
         LOGO CAMPORA
    ======================================= -->

    <a
        class="brand"
        href="<?= $navEscape($navHome) ?>"
        aria-label="CAMPORA, beranda"
    >

        <svg viewBox="0 0 36 32" aria-hidden="true">

            <path
                fill="#ff739d"
                d="M1 27 14 5l8 14-5 3-3-6-7 12z"
            />

            <path
                fill="#ffd1df"
                d="m18 23 7-14 11 19h-7l-4-8-4 7z"
            />

        </svg>

        CAMPORA

    </a>

    <!-- TOMBOL MENU MOBILE -->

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

        <!-- ==================================
             MENU NAVIGASI
        =================================== -->

        <div class="nav-links">

            <a
                class="<?= $navActive === 'beranda'
                    ? 'active'
                    : '' ?>"

                href="<?= $navEscape($navHome) ?>"
            >

                Beranda

            </a>

            <a
                class="<?= $navActive === 'katalog'
                    ? 'active'
                    : '' ?>"

                href="<?= $navEscape($navCatalog) ?>"
            >

                Katalog

            </a>

            <a
                href="<?= $navEscape(
                    $navHome . '#panduan'
                ) ?>"
            >

                Cara sewa

            </a>

            <a
                class="<?= $navActive === 'artikel'
                    ? 'active'
                    : '' ?>"

                href="<?= $navEscape($navArticle) ?>"
            >

                Artikel

            </a>

            <a href="#kontak">

                Kontak

            </a>

        </div>

        <!-- ==================================
             AKUN PENGGUNA
        =================================== -->

        <div class="nav-account">

            <?php if ($navUser !== null): ?>

                <!-- KERANJANG KHUSUS USER -->

                <?php if ($navRole === 'user'): ?>

                    <a
                        class="nav-cart"

                        href="<?= $navEscape(
                            $navBase . '/user/keranjang/index.php'
                        ) ?>"

                        aria-label="Keranjang Saya, <?= $navCartCount ?> barang"
                    >

                        <svg
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.8"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            aria-hidden="true"
                        >

                            <circle cx="9" cy="21" r="1"/>

                            <circle cx="19" cy="21" r="1"/>

                            <path d="M2 3h3l3 13h11l3-10H6"/>

                        </svg>

                        <?php if ($navCartCount > 0): ?>

                            <span class="nav-cart-count">

                                <?= $navCartCount > 99
                                    ? '99+'
                                    : $navCartCount ?>

                            </span>

                        <?php endif; ?>

                    </a>

                <?php endif; ?>

                <!-- DROPDOWN PROFIL -->

                <details
                    class="nav-profile"
                    id="nav-profile"
                >

                    <summary>

                        <svg
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.8"
                            stroke-linecap="round"
                            aria-hidden="true"
                        >

                            <circle cx="12" cy="12" r="10"/>

                            <circle cx="12" cy="9" r="3"/>

                            <path d="M5 19a7 7 0 0 1 14 0"/>

                        </svg>

                        <span class="username">

                            <?= $navEscape(
                                $navUser['nama'] ?? 'Pengguna'
                            ) ?>

                        </span>

                        <svg
                            class="profile-arrow"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            aria-hidden="true"
                        >

                            <path d="m6 9 6 6 6-6"/>

                        </svg>

                    </summary>

                    <div class="nav-profile-menu">

                        <!-- DASHBOARD -->

                        <a
                            href="<?= $navEscape(
                                $navDashboard
                            ) ?>"
                        >

                            <svg
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="1.7"
                                aria-hidden="true"
                            >

                                <rect x="3" y="3"
                                      width="7" height="7" rx="1"/>

                                <rect x="14" y="3"
                                      width="7" height="7" rx="1"/>

                                <rect x="3" y="14"
                                      width="7" height="7" rx="1"/>

                                <rect x="14" y="14"
                                      width="7" height="7" rx="1"/>

                            </svg>

                            Dashboard

                        </a>

                        <!-- PROFIL SAYA -->

                        <a
                            href="<?= $navEscape(
                                $navBase . '/akun/profil.php'
                            ) ?>"
                        >

                            <svg
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="1.7"
                                stroke-linecap="round"
                                aria-hidden="true"
                            >

                                <circle cx="12" cy="8" r="4"/>

                                <path d="M4 21v-2a8 8 0 0 1 16 0v2"/>

                            </svg>

                            Lihat Profil Saya

                        </a>

                    </div>

                </details>

                <!-- LOGOUT -->

                <form
                    action="<?= $navEscape(
                        $navBase . '/auth/logout.php'
                    ) ?>"
                    method="POST"
                >

                    <input
                        type="hidden"
                        name="token"

                        value="<?= $navEscape(
                            $_SESSION['auth_token'] ?? ''
                        ) ?>"
                    >

                    <button
                        class="pill ghost"
                        type="submit"
                    >

                        Keluar

                    </button>

                </form>

            <?php else: ?>

                <!-- BELUM LOGIN -->

                <a
                    class="pill ghost"

                    href="<?= $navEscape(
                        $navBase . '/auth/login.php'
                    ) ?>"
                >

                    Masuk

                </a>

                <a
                    class="pill pink"

                    href="<?= $navEscape(
                        $navBase . '/auth/register.php'
                    ) ?>"
                >

                    Daftar

                </a>

            <?php endif; ?>

        </div>

    </div>

</nav>

<script>

(() => {

    const navbar = document.getElementById('navbar');

    const navToggle = document.getElementById('nav-toggle');

    const profile = document.getElementById('nav-profile');

    // ==========================================
    // DROPDOWN PROFIL
    // ==========================================

    if (profile) {

        document.addEventListener('click', event => {

            if (!profile.contains(event.target)) {

                profile.open = false;
            }

        });

        profile.addEventListener('keydown', event => {

            if (event.key === 'Escape' && profile.open) {

                event.stopPropagation();

                profile.open = false;

                profile.querySelector('summary').focus();
            }

        });
    }

    // ==========================================
    // MENU MOBILE
    // ==========================================

    function initPublicNavbar() {

        if (!navbar || !navToggle) return;

        // Menghindari event ganda dari script index lama.

        if (navbar.dataset.ready === 'true') return;

        function setPublicMenu(open) {

            navbar.dataset.open = String(open);

            navToggle.setAttribute(
                'aria-expanded',
                String(open)
            );

            navToggle.textContent = open
                ? 'Tutup'
                : 'Menu';
        }

        navbar.dataset.ready = 'true';

        setPublicMenu(false);

        navToggle.addEventListener('click', () => {

            setPublicMenu(
                navbar.dataset.open !== 'true'
            );

        });

        navbar.querySelectorAll('a').forEach(link => {

            link.addEventListener('click', () => {

                setPublicMenu(false);

            });

        });

        navbar.addEventListener('keydown', event => {

            if (
                event.key === 'Escape'

                && navbar.dataset.open === 'true'
            ) {

                setPublicMenu(false);

                navToggle.focus();
            }

        });

    }

    if (document.readyState === 'loading') {

        document.addEventListener(
            'DOMContentLoaded',
            initPublicNavbar
        );

    } else {

        initPublicNavbar();
    }

})();

</script>

<style>
    /* ==========================================
       FLOATING NAVBAR CAMPORA
    ========================================== */

    html {
        scroll-padding-top: 105px;
    }

    .campora-navbar-space {
        height: 66px;
        width: 100%;
    }

    #navbar.campora-floating {
        position: fixed !important;

        top: 24px;
        left: 0;
        right: 0;

        width: min(1160px, calc(100% - 48px));

        margin-inline: auto;

        z-index: 999;

        transition:
            background .3s ease,
            box-shadow .3s ease,
            border-color .3s ease;
    }

    /* Tampilan navbar ketika halaman discroll */

    #navbar.campora-floating.is-scrolled {

        background: linear-gradient(
            110deg,
            #142030f5,
            #1e3442f5 65%,
            #47223ef5
        );

        backdrop-filter: blur(18px);

        -webkit-backdrop-filter: blur(18px);

        box-shadow:
            inset 0 1px 1px #ffffff25,
            0 8px 30px #14203035;

        border-color: #ffffff30;
    }

    /* RESPONSIVE MOBILE */

    @media (max-width: 600px) {

        html {
            scroll-padding-top: 95px;
        }

        #navbar.campora-floating {

            top: 12px;

            width: calc(100% - 32px);
        }
    }

    @media (max-width: 1050px) {

        #navbar.campora-floating[data-open="true"] {

            max-height: calc(100dvh - 48px);

            overflow-y: auto;
        }
    }

    @media (prefers-reduced-motion: reduce) {

        #navbar.campora-floating {
            transition: none;
        }
    }
</style>

<script>
(() => {

    function initFloatingNavbar() {

        const navbar = document.getElementById('navbar');

        if (!navbar) return;

        if (navbar.classList.contains('campora-floating')) {
            return;
        }

        // Menyediakan ruang agar konten tidak bergeser.

        const spacer = document.createElement('div');

        spacer.className = 'campora-navbar-space';

        spacer.setAttribute('aria-hidden', 'true');

        spacer.style.height = navbar.offsetHeight + 'px';

        navbar.before(spacer);

        // Memindahkan navbar agar tidak terpotong
        // oleh batas hero section.

        document.body.appendChild(navbar);

        navbar.classList.add('campora-floating');

        // Menyesuaikan tampilan ketika scroll.

        function updateNavbar() {

            navbar.classList.toggle(
                'is-scrolled',
                window.scrollY > 30
            );

        }

        window.addEventListener(
            'scroll',
            updateNavbar,
            { passive: true }
        );

        // Menyesuaikan ruang navbar saat ukuran layar berubah.

        function updateSpace() {

            if (
                window.innerWidth <= 1050
                && navbar.dataset.open === 'true'
            ) {
                return;
            }

            spacer.style.height = navbar.offsetHeight + 'px';

        }

        window.addEventListener('resize', updateSpace);

        if ('ResizeObserver' in window) {

            const observer = new ResizeObserver(updateSpace);

            observer.observe(navbar);

        }

        updateNavbar();

        updateSpace();

    }

    if (document.readyState === 'loading') {

        document.addEventListener(
            'DOMContentLoaded',
            initFloatingNavbar
        );

    } else {

        initFloatingNavbar();

    }

})();
</script>