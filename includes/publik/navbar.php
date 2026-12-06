<?php

require_once dirname(__DIR__) . '/user/keranjang.php';

// Menentukan dashboard berdasarkan role.
$dashboardPublik = match ($user['role'] ?? '') {
    'admin' => 'admin/dashboard.php',
    'staff' => 'staff/dashboard.php',
    'user'  => 'user/dashboard.php',
    default => 'auth/login.php',
};

// Menghitung jumlah barang dalam keranjang.
$jumlahKeranjang = 0;

$isUser = ($user['role'] ?? '') === 'user';

if ($isUser && isset($koneksi)) {
    try {
        $jumlahKeranjang = keranjangJumlah(
            $koneksi,
            (int) $user['id_pengguna']
        );
    } catch (mysqli_sql_exception $e) {
        error_log($e->getMessage());
    }
}
?>

<style>

    /* ========================================
       IKON KERANJANG
    ======================================== */

    .nav-cart {
        position: relative;

        display: inline-flex;
        align-items: center;
        justify-content: center;

        width: 44px;
        height: 44px;

        flex-shrink: 0;

        color: #fff8f3;

        border: 1px solid #ffffff45;
        border-radius: 50%;

        background: #14203066;

        transition:
            background .2s ease,
            transform .2s ease;
    }

    .nav-cart:hover {
        background: #ffffff19;
        transform: translateY(-2px);
    }

    .nav-cart svg {
        width: 21px;
        height: 21px;

        flex-shrink: 0;
    }

    .cart-count {
        position: absolute;

        top: -5px;
        right: -5px;

        display: inline-flex;
        align-items: center;
        justify-content: center;

        min-width: 20px;
        height: 20px;

        padding: 0 5px;

        border: 2px solid #1e3442;
        border-radius: 999px;

        color: #142030;

        background: linear-gradient(
            145deg,
            #ffb4cc,
            #ff5c8d
        );

        font-size: 10px;
        font-weight: 850;
        line-height: 1;

        box-shadow:
            0 3px 8px #090f2233;
    }

    /* ========================================
       DROPDOWN PROFIL
    ======================================== */

    .nav-profile {
        position: relative;
    }

    .nav-profile summary {
        display: flex;
        align-items: center;
        gap: 8px;

        min-height: 42px;
        padding: 8px 11px;

        border-radius: 999px;

        cursor: pointer;
        list-style: none;

        color: #fff8f3;
    }

    .nav-profile summary::-webkit-details-marker {
        display: none;
    }

    .nav-profile summary:hover,
    .nav-profile[open] summary {
        background: #ffffff19;
    }

    .nav-profile svg {
        width: 20px;
        height: 20px;

        flex-shrink: 0;

        color: #ffd0df;
    }

    .nav-profile .profile-arrow {
        width: 14px;
        height: 14px;

        transition: transform .2s ease;
    }

    .nav-profile[open] .profile-arrow {
        transform: rotate(180deg);
    }

    /* ========================================
       MENU DROPDOWN
    ======================================== */

    .nav-profile-menu {
        position: absolute;

        top: calc(100% + 12px);
        right: 0;

        z-index: 20;

        width: 205px;
        padding: 7px;

        background: linear-gradient(
            145deg,
            #1e3442,
            #28243b
        );

        border: 1px solid #ffffff30;
        border-radius: 17px;

        box-shadow:
            0 12px 28px #090f2255;
    }

    .nav-profile-menu a {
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

    .nav-profile-menu a:hover,
    .nav-profile-menu a:focus-visible {
        background: #ffffff19;
    }

    /* ========================================
       RESPONSIVE NAVBAR
    ======================================== */

    @media (max-width: 1100px) {

        .navbar {
            flex-wrap: wrap;
            justify-content: space-between;
        }

        .navbar[data-ready] .nav-toggle {
            display: inline-flex;
        }

        .nav-content {
            flex-basis: 100%;
            flex-direction: column;
            align-items: stretch;

            padding: 4px 0 8px;
        }

        .navbar[data-ready][data-open="false"]
        .nav-content {
            display: none;
        }

        .nav-links {
            margin: 0;
        }

        .nav-account {
            align-items: flex-start;

            padding: 10px 7px 0;

            border-top: 1px solid #ffffff26;
        }

        .nav-profile-menu {
            position: static;

            margin-top: 8px;

            width: min(205px, 100%);
        }

        .nav-cart {
            margin-right: 4px;
        }
    }

</style>

<nav
    class="navbar"
    id="navbar"
    aria-label="Navigasi utama"
>

    <!-- ========================================
         LOGO CAMPORA
    ======================================== -->

    <a
        class="brand"
        href="#atas"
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

    <!-- ========================================
         TOMBOL MENU RESPONSIVE
    ======================================== -->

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

        <!-- ========================================
             MENU UTAMA
        ======================================== -->

        <div class="nav-links">

            <a href="#atas">Beranda</a>

            <a href="#katalog">Katalog</a>

            <a href="#panduan">Cara sewa</a>

            <a href="#artikel">Artikel</a>

            <a href="#kontak">Kontak</a>

        </div>

        <!-- ========================================
             NAVIGASI AKUN
        ======================================== -->

        <div class="nav-account">

            <?php if ($user !== null): ?>

                <!-- ========================================
                     KERANJANG KHUSUS USER
                ======================================== -->

                <?php if ($isUser): ?>

                    <a
                        class="nav-cart"
                        href="user/keranjang/index.php"
                        title="Keranjang Saya"
                        aria-label="Keranjang Saya, <?= $jumlahKeranjang ?> barang"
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

                            <circle cx="20" cy="21" r="1"/>

                            <path d="M1 1h4l2.68 13.39a2 2
                                0 0 0 2 1.61h9.72a2 2
                                0 0 0 2-1.61L23 6H6"/>

                        </svg>

                        <span class="cart-count" aria-hidden="true">

                            <?= $jumlahKeranjang > 99
                                ? '99+'
                                : $jumlahKeranjang ?>

                        </span>

                    </a>

                <?php endif; ?>

                <!-- ========================================
                     DROPDOWN PROFIL
                ======================================== -->

                <details
                    class="nav-profile"
                    id="nav-profile"
                >

                    <summary>

                        <!-- Ikon profil -->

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

                        <!-- Nama akun -->

                        <span class="username">

                            <?= camporaText($user['nama']) ?>

                        </span>

                        <!-- Ikon dropdown -->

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

                    <!-- ========================================
                         ISI DROPDOWN
                    ======================================== -->

                    <div class="nav-profile-menu">

                        <!-- Dashboard -->

                        <a href="<?= camporaText($dashboardPublik) ?>">

                            <svg
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="1.7"
                                aria-hidden="true"
                            >

                                <rect
                                    x="3"
                                    y="3"
                                    width="7"
                                    height="7"
                                    rx="1"
                                />

                                <rect
                                    x="14"
                                    y="3"
                                    width="7"
                                    height="7"
                                    rx="1"
                                />

                                <rect
                                    x="3"
                                    y="14"
                                    width="7"
                                    height="7"
                                    rx="1"
                                />

                                <rect
                                    x="14"
                                    y="14"
                                    width="7"
                                    height="7"
                                    rx="1"
                                />

                            </svg>

                            Dashboard

                        </a>

                        <!-- Lihat profil -->

                        <a href="akun/profil.php">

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

                <!-- ========================================
                     TOMBOL LOGOUT
                ======================================== -->

                <form
                    action="auth/logout.php"
                    method="POST"
                >

                    <input
                        type="hidden"
                        name="token"
                        value="<?= camporaText(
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

                <!-- ========================================
                     PENGUNJUNG BELUM LOGIN
                ======================================== -->

                <a
                    class="pill ghost"
                    href="auth/login.php"
                >
                    Masuk
                </a>

                <a
                    class="pill pink"
                    href="auth/register.php"
                >
                    Daftar
                </a>

            <?php endif; ?>

        </div>

    </div>

</nav>

<script>

(() => {

    const profile = document.getElementById(
        'nav-profile'
    );

    if (!profile) return;

    // Menutup dropdown ketika klik di luar profil.
    document.addEventListener('click', event => {

        if (!profile.contains(event.target)) {

            profile.open = false;

        }

    });

    // Menutup dropdown menggunakan tombol Escape.
    profile.addEventListener('keydown', event => {

        if (
            event.key === 'Escape'
            && profile.open
        ) {

            event.stopPropagation();

            profile.open = false;

            profile.querySelector('summary').focus();

        }

    });

})();

</script>