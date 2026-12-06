<?php

// ==================================================
// KONFIGURASI FOOTER PUBLIK
// ==================================================

$footerRoot = dirname(__DIR__, 2);

$footerBase = defined('CAMPORA_BASE_URL')
    ? rtrim(CAMPORA_BASE_URL, '/')
    : '/campora';

$footerEscape = static function ($value): string {
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
};

// ==================================================
// INFORMASI KONTAK CAMPORA
// Isi dengan data kontak resmi CAMPORA.
// ==================================================

$footerContact = [

    'whatsapp' => '',

    'alamat' => '',

    'maps' => '',

    'instagram' => '',

    'tiktok' => '',

    'facebook' => '',

    'email' => '',

    'jam_operasional' => '06.00–23.00 WIB',

];

// Gunakan kontak lama apabila tersedia.

$footerKontakLama = defined('CAMPORA_KONTAK')
    ? trim((string) CAMPORA_KONTAK)
    : '';

// ==================================================
// URL WHATSAPP
// ==================================================

$footerWa = preg_replace(
    '/[^0-9]/',
    '',
    $footerContact['whatsapp']
);

if (str_starts_with($footerWa, '0')) {

    $footerWa = '62' . substr($footerWa, 1);
}

$footerWaUrl = '';

if (preg_match('/^[1-9][0-9]{7,14}$/', $footerWa)) {

    $footerWaUrl = 'https://wa.me/' . $footerWa

        . '?text=' . rawurlencode(
            'Halo CAMPORA, saya ingin bertanya mengenai penyewaan alat camping.'
        );
}

// ==================================================
// URL NAVIGASI
// ==================================================

$footerHome = $footerBase . '/index.php';

$footerCatalog = is_file(
    $footerRoot . '/katalog/index.php'
)
    ? $footerBase . '/katalog/index.php'
    : $footerHome . '#katalog';

$footerArticle = is_file(
    $footerRoot . '/artikel/index.php'
)
    ? $footerBase . '/artikel/index.php'
    : $footerHome . '#artikel';

// ==================================================
// VALIDASI LINK EKSTERNAL
// ==================================================

$footerValidUrl = static function ($url): bool {

    return is_string($url)

        && filter_var($url, FILTER_VALIDATE_URL) !== false

        && strtolower(
            (string) parse_url($url, PHP_URL_SCHEME)
        ) === 'https';
};

?>

<style>

    /* ==========================================
       FOOTER PUBLIK CAMPORA
    ========================================== */

    #kontak.campora-footer {
        box-sizing: border-box;

        margin-top: 0;

        padding: 55px 0 0;

        background: linear-gradient(
            125deg,
            #142030,
            #1e3442 60%,
            #34243b
        );

        color: #fff8f3;

        font-family:
            "Plus Jakarta Sans",
            "Segoe UI",
            Arial,
            sans-serif;

        line-height: 1.7;
    }

    #kontak.campora-footer * {
        box-sizing: border-box;
    }

    #kontak.campora-footer a {
        color: inherit;

        text-decoration: none;
    }

    #kontak.campora-footer p {
        margin: 0;
    }

    #kontak.campora-footer :focus-visible {
        outline: 3px solid #ffb4cc;

        outline-offset: 4px;
    }

    #kontak .footer-wrap {
        width: min(
            1160px,
            calc(100% - 48px)
        );

        margin-inline: auto;
    }

    /* ==========================================
       GRID EMPAT KOLOM
    ========================================== */

    #kontak .footer-grid {
        display: grid;

        grid-template-columns:
            1.4fr 1fr 1.2fr 1.1fr;

        gap: 35px;

        padding-bottom: 38px;
    }

    #kontak .footer-column {
        min-width: 0;
    }

    #kontak .footer-column h3 {
        margin: 0 0 17px;

        color: #fff8f3;

        font-size: 15px;
        font-weight: 800;
    }

    #kontak .footer-column p {
        color: #c9d0d8;

        font-size: 13px;

        line-height: 1.8;
    }

    /* ==========================================
       IDENTITAS CAMPORA
    ========================================== */

    #kontak .footer-brand {
        display: inline-flex;
        align-items: center;

        gap: 10px;

        margin-bottom: 17px;

        color: #fff8f3;

        font-size: 24px;
        font-weight: 900;

        letter-spacing: .045em;
    }

    #kontak .footer-brand svg {
        width: 35px;
        height: 32px;
    }

    #kontak .footer-description {
        max-width: 275px;
    }

    #kontak .footer-tagline {
        display: inline-flex;
        align-items: center;

        gap: 8px;

        margin-top: 18px;

        padding: 7px 12px;

        border: 1px solid #ffffff25;

        border-radius: 999px;

        background: #ffffff0b;

        color: #ffd0df;

        font-size: 11px;
        font-weight: 700;
    }

    #kontak .footer-tagline::before {
        content: '';

        width: 7px;
        height: 7px;

        border-radius: 50%;

        background: #ff9bb8;
    }

    /* ==========================================
       NAVIGASI FOOTER
    ========================================== */

    #kontak .footer-links {
        display: grid;

        gap: 11px;

        margin: 0;
        padding: 0;

        list-style: none;
    }

    #kontak .footer-links a {
        display: inline-block;

        color: #c9d0d8;

        font-size: 13px;

        transition:
            color .2s ease,
            transform .2s ease;
    }

    #kontak .footer-links a:hover {
        color: #ffb4cc;

        transform: translateX(3px);
    }

    /* ==========================================
       INFORMASI KONTAK
    ========================================== */

    #kontak .footer-contacts {
        display: grid;

        gap: 15px;
    }

    #kontak .footer-contact-item {
        display: flex;
        align-items: flex-start;

        gap: 11px;

        color: #c9d0d8;

        font-size: 13px;

        line-height: 1.7;
    }

    #kontak .footer-contact-item > svg {
        width: 18px;
        height: 18px;

        flex-shrink: 0;

        margin-top: 2px;

        color: #ffb4cc;
    }

    #kontak .footer-contact-item strong {
        display: block;

        color: #fff8f3;

        font-size: 12px;
        font-weight: 700;

        margin-bottom: 4px;
    }

    #kontak .footer-contact-item span,
    #kontak .footer-contact-item a {
        overflow-wrap: anywhere;
    }

    #kontak .footer-contact-item a:hover {
        color: #ffb4cc;
    }

    #kontak .footer-contact-item .footer-unavailable {
        color: #aeb7c1;

        font-size: 12px;
    }

    /* ==========================================
       JAM OPERASIONAL
    ========================================== */

    #kontak .footer-hours {
        display: flex;
        align-items: flex-start;

        gap: 10px;

        margin-bottom: 23px;
    }

    #kontak .footer-hours svg {
        width: 20px;
        height: 20px;

        flex-shrink: 0;

        margin-top: 3px;

        color: #ffb4cc;
    }

    #kontak .footer-hours strong {
        display: block;

        font-size: 14px;
        font-weight: 750;
    }

    #kontak .footer-hours small {
        display: block;

        margin-top: 5px;

        color: #c9d0d8;

        font-size: 12px;

        line-height: 1.7;
    }

    /* ==========================================
       MEDIA SOSIAL
    ========================================== */

    #kontak .footer-social-heading {
        margin-top: 10px;
        margin-bottom: 12px;

        font-size: 13px;
        font-weight: 750;
    }

    #kontak .footer-socials {
        display: flex;
        align-items: center;
        flex-wrap: wrap;

        gap: 10px;
    }

    #kontak .footer-social {
        display: inline-flex;
        align-items: center;
        justify-content: center;

        width: 39px;
        height: 39px;

        border: 1px solid #ffffff28;
        border-radius: 12px;

        color: #ffd0df;

        background: #ffffff0b;

        transition:
            transform .2s ease,
            background .2s ease,
            color .2s ease;
    }

    #kontak a.footer-social:hover {
        transform: translateY(-3px);

        background: #ff739d;

        border-color: #ff739d;

        color: #142030;
    }

    #kontak .footer-social svg {
        width: 19px;
        height: 19px;
    }

    #kontak .footer-social.disabled {
        opacity: .35;

        cursor: default;
    }

    /* ==========================================
       FOOTER BAWAH
    ========================================== */

    #kontak .footer-bottom {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;

        gap: 15px;

        padding: 20px 0;

        border-top: 1px solid #ffffff20;
    }

    #kontak .footer-copyright {
        color: #bcc5ce;

        font-size: 12px;
    }

    #kontak .footer-backtop {
        display: inline-flex;
        align-items: center;

        gap: 8px;

        color: #ffd0df;

        font-size: 12px;
        font-weight: 650;
    }

    #kontak .footer-backtop svg {
        width: 17px;
        height: 17px;
    }

    #kontak .footer-backtop:hover {
        color: white;
    }

    /* ==========================================
       RESPONSIVE
    ========================================== */

    @media (max-width: 900px) {

        #kontak .footer-grid {
            grid-template-columns:
                repeat(2, minmax(0, 1fr));

            gap: 30px;
        }
    }

    @media (max-width: 520px) {

        #kontak.campora-footer {
            padding-top: 35px;
        }

        #kontak .footer-wrap {
            width: calc(100% - 32px);
        }

        #kontak .footer-grid {
            grid-template-columns: 1fr;

            gap: 28px;
        }

        #kontak .footer-description {
            max-width: 100%;
        }

        #kontak .footer-bottom {
            flex-direction: column;

            align-items: flex-start;
        }
    }

    @media (prefers-reduced-motion: reduce) {

        #kontak * {
            transition: none !important;
        }
    }

</style>

<footer class="campora-footer" id="kontak">

    <div class="footer-wrap">

        <div class="footer-grid">

            <!-- ==================================
                 KOLOM 1: IDENTITAS CAMPORA
            =================================== -->

            <section class="footer-column">

                <a
                    class="footer-brand"
                    href="<?= $footerEscape($footerHome) ?>"
                >

                    <svg
                        viewBox="0 0 36 32"
                        aria-hidden="true"
                    >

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

                <p class="footer-description">

                    Teman petualanganmu.

                    Sewa perlengkapan camping dengan mudah
                    dan siapkan perjalanan yang lebih
                    menyenangkan bersama CAMPORA.

                </p>

                <span class="footer-tagline">

                    Reservasi online 24 jam

                </span>

            </section>

            <!-- ==================================
                 KOLOM 2: NAVIGASI
            =================================== -->

            <section class="footer-column">

                <h3>Navigasi</h3>

                <ul class="footer-links">

                    <li>

                        <a href="<?= $footerEscape(
                            $footerHome
                        ) ?>">

                            Beranda

                        </a>

                    </li>

                    <li>

                        <a href="<?= $footerEscape(
                            $footerCatalog
                        ) ?>">

                            Katalog

                        </a>

                    </li>

                    <li>

                        <a href="<?= $footerEscape(
                            $footerHome . '#panduan'
                        ) ?>">

                            Cara Sewa

                        </a>

                    </li>

                    <li>

                        <a href="<?= $footerEscape(
                            $footerHome . '#simulasi'
                        ) ?>">

                            Hitung Biaya

                        </a>

                    </li>

                    <li>

                        <a href="<?= $footerEscape(
                            $footerArticle
                        ) ?>">

                            Artikel

                        </a>

                    </li>

                </ul>

            </section>

            <!-- ==================================
                 KOLOM 3: KONTAK
            =================================== -->

            <section class="footer-column">

                <h3>Hubungi Kami</h3>

                <div class="footer-contacts">

                    <!-- WHATSAPP -->

                    <div class="footer-contact-item">

                        <svg
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.8"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            aria-hidden="true"
                        >

                            <path d="M21 11.5a9 9 0 0 1-9.5 9
                                     9 9 0 0 1-4-.9L3 21l1.4-4.5
                                     a9 9 0 1 1 16.6-5z"/>

                            <path d="M8 8c0 4.5 3.5 8 8 8
                                     l1-2-3-1-1 1
                                     c-2-1-3-2-4-4
                                     l1-1-1-3z"/>

                        </svg>

                        <div>

                            <strong>WhatsApp</strong>

                            <?php if ($footerWaUrl !== ''): ?>

                                <a
                                    href="<?= $footerEscape(
                                        $footerWaUrl
                                    ) ?>"

                                    target="_blank"

                                    rel="noopener noreferrer"
                                >

                                    <?= $footerEscape(
                                        $footerContact['whatsapp']
                                    ) ?>

                                </a>

                            <?php else: ?>

                                <span class="footer-unavailable">

                                    Nomor WhatsApp belum tersedia

                                </span>

                            <?php endif; ?>

                        </div>

                    </div>

                    <!-- LOKASI -->

                    <div class="footer-contact-item">

                        <svg
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.8"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            aria-hidden="true"
                        >

                            <path d="M20 10c0 5-8 11-8 11
                                     S4 15 4 10a8 8 0 1 1 16 0z"/>

                            <circle cx="12" cy="10" r="3"/>

                        </svg>

                        <div>

                            <strong>Lokasi Toko</strong>

                            <?php if (
                                $footerContact['alamat'] !== ''
                            ): ?>

                                <span>

                                    <?= $footerEscape(
                                        $footerContact['alamat']
                                    ) ?>

                                </span>

                            <?php else: ?>

                                <span class="footer-unavailable">

                                    Alamat toko belum tersedia

                                </span>

                            <?php endif; ?>

                            <?php if (
                                $footerValidUrl(
                                    $footerContact['maps']
                                )
                            ): ?>

                                <div style="margin-top:5px;">

                                    <a
                                        href="<?= $footerEscape(
                                            $footerContact['maps']
                                        ) ?>"

                                        target="_blank"

                                        rel="noopener noreferrer"

                                        style="color:#ffb4cc;"
                                    >

                                        Lihat Google Maps ↗

                                    </a>

                                </div>

                            <?php endif; ?>

                        </div>

                    </div>

                    <!-- EMAIL -->

                    <?php if (
                        filter_var(
                            $footerContact['email'],
                            FILTER_VALIDATE_EMAIL
                        )
                    ): ?>

                        <div class="footer-contact-item">

                            <svg
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="1.8"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                aria-hidden="true"
                            >

                                <rect
                                    x="3" y="5"
                                    width="18" height="14"
                                    rx="2"
                                />

                                <path d="m3 7 9 6 9-6"/>

                            </svg>

                            <div>

                                <strong>Email</strong>

                                <a
                                    href="mailto:<?= $footerEscape(
                                        $footerContact['email']
                                    ) ?>"
                                >

                                    <?= $footerEscape(
                                        $footerContact['email']
                                    ) ?>

                                </a>

                            </div>

                        </div>

                    <?php endif; ?>

                    <!-- KONTAK LAMA -->

                    <?php if ($footerKontakLama !== ''): ?>

                        <p>

                            <?= $footerEscape(
                                $footerKontakLama
                            ) ?>

                        </p>

                    <?php endif; ?>

                </div>

            </section>

            <!-- ==================================
                 KOLOM 4: JAM DAN MEDIA SOSIAL
            =================================== -->

            <section class="footer-column">

                <h3>Jam Operasional</h3>

                <div class="footer-hours">

                    <svg
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="1.8"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        aria-hidden="true"
                    >

                        <circle cx="12" cy="12" r="9"/>

                        <path d="M12 7v5l3 2"/>

                    </svg>

                    <div>

                        <strong>

                            <?= $footerEscape(
                                $footerContact['jam_operasional']
                            ) ?>

                        </strong>

                        <small>

                            Layanan pengambilan dan
                            pengembalian perlengkapan.

                        </small>

                    </div>

                </div>

                <div class="footer-social-heading">

                    Ikuti Kami

                </div>

                <div class="footer-socials">

                    <?php

                    $footerSocials = [

                        'instagram' => [
                            'label' => 'Instagram',
                            'icon' => '
                                <rect x="3" y="3"
                                      width="18" height="18" rx="5"/>
                                <circle cx="12" cy="12" r="4"/>
                                <path d="M17.5 6.5h.01"/>
                            '
                        ],

                        'tiktok' => [
                            'label' => 'TikTok',
                            'icon' => '
                                <path d="M14 3v12a5 5 0 1 1-5-5"/>
                                <path d="M14 3c0 4 3 6 7 6"/>
                            '
                        ],

                        'facebook' => [
                            'label' => 'Facebook',
                            'icon' => '
                                <path d="M18 3h-3a5 5 0 0 0-5 5v3H6v4h4v7h4v-7h4l1-4h-5V8a1 1 0 0 1 1-1h3z"/>
                            '
                        ],

                    ];

                    ?>

                    <?php foreach (
                        $footerSocials as $key => $social
                    ): ?>

                        <?php

                        $socialUrl = $footerContact[$key];

                        $socialActive = $footerValidUrl(
                            $socialUrl
                        );

                        ?>

                        <?php if ($socialActive): ?>

                            <a
                                class="footer-social"

                                href="<?= $footerEscape(
                                    $socialUrl
                                ) ?>"

                                aria-label="<?= $footerEscape(
                                    $social['label']
                                ) ?> CAMPORA"

                                title="<?= $footerEscape(
                                    $social['label']
                                ) ?>"

                                target="_blank"

                                rel="noopener noreferrer"
                            >

                        <?php else: ?>

                            <span
                                class="footer-social disabled"

                                title="<?= $footerEscape(
                                    $social['label']
                                ) ?> belum tersedia"
                            >

                        <?php endif; ?>

                            <svg
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="1.8"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                aria-hidden="true"
                            >

                                <?= $social['icon'] ?>

                            </svg>

                        <?php if ($socialActive): ?>

                            </a>

                        <?php else: ?>

                            </span>

                        <?php endif; ?>

                    <?php endforeach; ?>

                </div>

            </section>

        </div>

        <!-- ======================================
             COPYRIGHT
        ======================================= -->

        <div class="footer-bottom">

            <span class="footer-copyright">

                © <?= date('Y') ?> CAMPORA.
                All rights reserved.

            </span>

            <a
                class="footer-backtop"
                href="#atas"
                id="footerBackTop"
            >

                Kembali ke atas

                <svg
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="1.8"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    aria-hidden="true"
                >

                    <path d="M12 19V5"/>

                    <path d="m5 12 7-7 7 7"/>

                </svg>

            </a>

        </div>

    </div>

</footer>

<script>

(() => {

    const backTop = document.getElementById(
        'footerBackTop'
    );

    if (!backTop) return;

    backTop.addEventListener('click', event => {

        event.preventDefault();

        const reduceMotion = window.matchMedia(
            '(prefers-reduced-motion: reduce)'
        ).matches;

        window.scrollTo({

            top: 0,

            behavior: reduceMotion
                ? 'auto'
                : 'smooth'

        });

    });

})();

</script>