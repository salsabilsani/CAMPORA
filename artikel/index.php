<?php
declare(strict_types=1);

$root = dirname(__DIR__);

require_once $root . '/includes/init.php';

$base = defined('CAMPORA_BASE_URL')
    ? rtrim(CAMPORA_BASE_URL, '/')
    : '/campora';

$articles = [];
$error = '';

// ==================================================
// HELPER
// ==================================================

function artikelEscape($value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function artikelTanggal($value): string
{
    if (empty($value)) {
        return '';
    }

    $time = strtotime((string) $value);

    if ($time === false) {
        return '';
    }

    $bulan = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember'
    ];

    return date('j', $time)
        . ' '
        . $bulan[(int) date('n', $time)]
        . ' '
        . date('Y', $time);
}

function artikelRingkasan(string $isi): string
{
    $text = trim(
        preg_replace('/\s+/u', ' ', strip_tags($isi))
        ?? ''
    );

    preg_match('/^.{0,150}/us', $text, $matches);

    $excerpt = $matches[0] ?? '';

    return $excerpt !== $text
        ? rtrim($excerpt) . '...'
        : $excerpt;
}

function artikelGambar(
    $gambar,
    string $root,
    string $base
): string {

    if (empty($gambar)) {
        return '';
    }

    $filename = basename(
        str_replace('\\', '/', (string) $gambar)
    );

    if (!preg_match(
        '/^[a-zA-Z0-9_-]+\.(jpg|jpeg|png|webp)$/i',
        $filename
    )) {
        return '';
    }

    $relativePath = 'assets/imag/artikel/' . $filename;

    if (!is_file($root . '/' . $relativePath)) {
        return '';
    }

    return $base . '/' . $relativePath;
}

// ==================================================
// AMBIL ARTIKEL TERBIT
// ==================================================

try {

    $result = $koneksi->query("

        SELECT
            id_artikel,
            judul,
            slug,
            isi,
            gambar_sampul,
            diterbitkan_pada

        FROM artikel

        WHERE status_publikasi = 'terbit'

        ORDER BY
            diterbitkan_pada DESC,
            id_artikel DESC

    ");

    while ($row = $result->fetch_assoc()) {
        $articles[] = $row;
    }

} catch (mysqli_sql_exception $e) {

    error_log(
        'CAMPORA Artikel: ' . $e->getMessage()
    );

    $error = 'Artikel belum dapat ditampilkan.';
}

?>

<!doctype html>

<html lang="id">

<head>

    <meta charset="utf-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1"
    >

    <meta name="theme-color" content="#142030">

    <title>Artikel & Tips Camping | CAMPORA</title>

    <style>

        :root {

            --ink: #142030;
            --sea: #1e3442;
            --plum: #732553;
            --pink: #ff5c8d;
            --paper: #f7eee6;
            --card: #fff8f1;
            --muted: #655b60;
            --border: #e6dbd0;

            --clay:
                inset 1px 2px 2px #ffffffde,
                inset -2px -3px 5px #b99b8433,
                0 7px 18px #43293d12;
        }

        * {
            box-sizing: border-box;
        }

        [hidden] {
            display: none !important;
        }

        html {
            scroll-behavior: smooth;
        }

        body {

            margin: 0;

            color: var(--ink);
            background: var(--paper);

            font-family:
                "Plus Jakarta Sans",
                "Segoe UI",
                Arial,
                sans-serif;

            line-height: 1.6;
        }

        h1, h2, h3, p {
            margin: 0;
        }

        a {
            color: inherit;
            text-decoration: none;
        }

        button, input {
            font: inherit;
        }

        button {
            cursor: pointer;
        }

        :focus-visible {
            outline: 3px solid #a93168;
            outline-offset: 4px;
        }

        .wrap {

            width: min(
                1160px,
                calc(100% - 48px)
            );

            margin-inline: auto;
        }

        /* ==========================================
           HEADER ARTIKEL
        ========================================== */

        .article-header {

            position: relative;
            isolation: isolate;

            color: #fff8f3;

            background: linear-gradient(
                125deg,
                #142030,
                #1e3442 60%,
                #47223e
            );

            padding: 24px 0 58px;
        }

        .article-header::before {

            content: '';

            position: absolute;
            inset: 0;
            z-index: -1;

            background:
                linear-gradient(
                    90deg,
                    #142030f5,
                    #142030c9 50%,
                    #14203066
                ),
                url("../assets/img/hero-campora.png")
                center 55% / cover no-repeat;
        }

        .article-heading {
            padding-top: 46px;
            max-width: 750px;
        }

        .breadcrumb {

            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;

            color: #d4d9df;

            margin-bottom: 18px;
            font-size: 13px;
        }

        .breadcrumb a:hover {
            color: #ffd0df;
        }

        .article-heading h1 {

            font-size: clamp(36px, 5vw, 65px);

            font-weight: 850;
            line-height: 1.1;
            letter-spacing: -.045em;
        }

        .article-heading h1 span {
            color: #ffd0df;
        }

        .article-heading p {

            margin-top: 16px;

            max-width: 580px;

            color: #e0e5eb;
            font-size: 16px;
        }

        /* ==========================================
           KONTEN UTAMA
        ========================================== */

        .article-main {

            min-height: 450px;

            padding-top: 40px;
            padding-bottom: 65px;
        }

        .section-heading {

            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;

            gap: 20px;

            margin-bottom: 26px;
        }

        .section-heading h2 {

            font-size: 32px;
            font-weight: 850;
            letter-spacing: -.035em;
        }

        .section-heading p {

            margin-top: 3px;

            color: var(--muted);
            font-size: 14px;
        }

        /* ==========================================
           PENCARIAN ARTIKEL
        ========================================== */

        .search-box {

            position: relative;

            width: min(100%, 350px);
        }

        .search-box svg {

            position: absolute;
            top: 50%;
            left: 16px;

            transform: translateY(-50%);

            width: 20px;
            height: 20px;

            color: var(--plum);

            pointer-events: none;
        }

        .search-box input {

            width: 100%;
            min-height: 48px;

            padding: 12px 16px 12px 45px;

            border: 1px solid var(--border);
            border-radius: 15px;

            color: var(--ink);
            background: var(--card);

            font-size: 14px;

            box-shadow: var(--clay);
        }

        .search-box input:focus {

            outline: none;

            border-color: var(--plum);

            box-shadow: 0 0 0 3px #73255312;
        }

        .result-count {

            color: var(--muted);

            font-size: 13px;

            margin-bottom: 18px;
        }

        /* ==========================================
           GRID ARTIKEL
        ========================================== */

        .article-grid {

            display: grid;

            grid-template-columns:
                repeat(3, minmax(0, 1fr));

            gap: 24px;
        }

        .article-card {

            display: flex;
            flex-direction: column;

            min-width: 0;

            border: 1px solid var(--border);
            border-radius: 24px;

            padding: 12px;

            color: var(--ink);
            background: var(--card);

            box-shadow: var(--clay);

            transition:
                transform .25s ease,
                box-shadow .25s ease;
        }

        .article-card:hover {

            transform: translateY(-5px);

            box-shadow:
                inset 1px 2px 2px #ffffffde,
                0 13px 26px #43293d20;
        }

        /* ==========================================
           FOTO ARTIKEL
        ========================================== */

        .article-cover {

            position: relative;

            width: 100%;
            aspect-ratio: 16 / 10;

            overflow: hidden;

            border-radius: 17px;

            background: radial-gradient(
                circle at 20% 10%,
                #f2e9df,
                #c6d4cf
            );
        }

        .article-cover img {

            display: block;

            width: 100%;
            height: 100%;

            object-fit: cover;

            transition: transform .4s ease;
        }

        .article-card:hover .article-cover img {
            transform: scale(1.045);
        }

        .article-placeholder {

            display: grid;
            place-items: center;

            width: 100%;
            height: 100%;

            color: #547269;
        }

        .article-placeholder svg {

            width: 65px;
            height: 65px;

            opacity: .8;
        }

        .article-tag {

            position: absolute;

            top: 12px;
            left: 12px;

            padding: 6px 11px;

            border-radius: 999px;

            color: var(--plum);
            background: #fff8f1ed;

            font-size: 11px;
            font-weight: 750;
        }

        /* ==========================================
           INFORMASI ARTIKEL
        ========================================== */

        .article-body {

            display: flex;
            flex-direction: column;

            flex: 1;

            padding: 18px 7px 8px;
        }

        .article-date {

            display: flex;
            align-items: center;

            gap: 6px;

            color: var(--muted);

            font-size: 12px;
        }

        .article-date svg {

            width: 15px;
            height: 15px;

            color: var(--plum);

            flex-shrink: 0;
        }

        .article-body h3 {

            margin-top: 11px;

            color: var(--ink);

            font-size: 22px;
            font-weight: 800;

            line-height: 1.35;

            letter-spacing: -.025em;
            overflow-wrap: anywhere;
        }

        .article-summary {

            margin-top: 10px;
            margin-bottom: 22px;

            color: var(--muted);

            font-size: 14px;
            line-height: 1.7;

            display: -webkit-box;

            -webkit-line-clamp: 3;
            -webkit-box-orient: vertical;

            overflow: hidden;
            overflow-wrap: anywhere;
        }

        .article-link {

            display: flex;
            align-items: center;
            justify-content: space-between;

            gap: 8px;

            margin-top: auto;

            padding-top: 15px;

            border-top: 1px solid var(--border);

            color: var(--plum);

            font-size: 13px;
            font-weight: 800;
        }

        .article-link svg {

            width: 18px;
            height: 18px;

            flex-shrink: 0;

            transition: transform .2s ease;
        }

        .article-card:hover .article-link svg {
            transform: translateX(4px);
        }

        /* ==========================================
           EMPTY STATE DAN ERROR
        ========================================== */

        .empty-state {

            padding: 60px 20px;

            border: 1px dashed #d7c5b7;
            border-radius: 24px;

            background: #fff8f180;

            text-align: center;
        }

        .empty-icon {

            display: grid;
            place-items: center;

            width: 65px;
            height: 65px;

            margin: 0 auto 18px;

            border-radius: 18px;

            color: var(--plum);
            background: #f7d6e2;
        }

        .empty-icon svg {
            width: 30px;
            height: 30px;
        }

        .empty-state h2 {
            font-size: 22px;
        }

        .empty-state p {

            color: var(--muted);

            margin-top: 9px;
            font-size: 14px;
        }

        .empty-state button {

            margin-top: 20px;

            padding: 10px 20px;

            border: 0;
            border-radius: 999px;

            color: #ffffff;
            background: var(--plum);

            font-size: 13px;
            font-weight: 750;
        }

        .alert {

            margin-bottom: 20px;

            padding: 14px 18px;

            border-radius: 14px;

            color: #9c2848;
            background: #ffe1e5;

            font-size: 14px;
        }

        /* ==========================================
           RESPONSIVE TABLET
        ========================================== */

        @media (max-width: 900px) {

            .article-grid {

                grid-template-columns:
                    repeat(2, minmax(0, 1fr));

                gap: 18px;
            }

            .article-heading {
                padding-top: 35px;
            }
        }

        /* ==========================================
           RESPONSIVE HP
        ========================================== */

        @media (max-width: 600px) {

            .wrap {
                width: calc(100% - 32px);
            }

            .article-header {
                padding: 16px 0 38px;
            }

            .article-heading {
                padding-top: 30px;
            }

            .article-heading p {
                font-size: 14px;
            }

            .article-main {

                padding-top: 28px;
                padding-bottom: 40px;
            }

            .section-heading {

                align-items: stretch;

                gap: 15px;

                margin-bottom: 18px;
            }

            .section-heading h2 {
                font-size: 26px;
            }

            .search-box {
                width: 100%;
            }

            .article-grid {

                grid-template-columns:
                    repeat(2, minmax(0, 1fr));

                gap: 10px;
            }

            .article-card {

                padding: 6px;

                border-radius: 15px;
            }

            .article-card:hover {
                transform: none;
            }

            .article-cover {

                aspect-ratio: 4 / 3;

                border-radius: 10px;
            }

            .article-placeholder svg {
                width: 40px;
                height: 40px;
            }

            .article-tag {

                top: 5px;
                left: 5px;

                padding: 4px 7px;

                font-size: 8px;
            }

            .article-body {
                padding: 10px 4px 5px;
            }

            .article-date {
                font-size: 10px;
                gap: 4px;
            }

            .article-date svg {
                width: 12px;
                height: 12px;
            }

            .article-body h3 {

                margin-top: 7px;

                font-size: 15px;
                line-height: 1.4;
            }

            .article-summary {

                margin-top: 6px;
                margin-bottom: 12px;

                font-size: 11px;

                -webkit-line-clamp: 2;
            }

            .article-link {

                padding-top: 10px;

                font-size: 11px;
            }

            .article-link svg {
                width: 13px;
                height: 13px;
            }
        }

        @media (prefers-reduced-motion: reduce) {

            html {
                scroll-behavior: auto;
            }

            * {
                transition: none !important;
            }
        }

    </style>

</head>

<body id="atas">

<!-- ==============================================
     HEADER PUBLIK
=============================================== -->

<header class="article-header">

    <div class="wrap">

        <?php
        require $root . '/includes/publik/navbar.php';
        ?>

        <div class="article-heading">

            <div class="breadcrumb">

                <a href="<?= artikelEscape(
                    $base . '/index.php'
                ) ?>">

                    Beranda

                </a>

                <span>›</span>

                <span>Artikel</span>

            </div>

            <h1>

                Cerita dari<br>

                <span>alam terbuka.</span>

            </h1>

            <p>

                Temukan inspirasi perjalanan, tips camping,
                dan panduan memilih perlengkapan untuk
                petualangan yang lebih menyenangkan
                bersama CAMPORA.

            </p>

        </div>

    </div>

</header>

<!-- ==============================================
     DAFTAR ARTIKEL
=============================================== -->

<main class="wrap article-main">

    <div class="section-heading">

        <div>

            <h2>Artikel &amp; Tips Camping</h2>

            <p>

                Bekal pengetahuan sebelum memulai petualangan.

            </p>

        </div>

        <div class="search-box">

            <svg
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="1.8"
                stroke-linecap="round"
                aria-hidden="true"
            >

                <circle cx="11" cy="11" r="7"/>

                <path d="m16 16 5 5"/>

            </svg>

            <input
                type="search"
                id="searchArticle"
                placeholder="Cari artikel camping..."
                aria-label="Cari artikel"
                autocomplete="off"
            >

        </div>

    </div>

    <?php if ($error !== ''): ?>

        <div class="alert" role="alert">

            <?= artikelEscape($error) ?>

        </div>

    <?php endif; ?>

    <p class="result-count" aria-live="polite">

        Menampilkan

        <strong id="articleCount">

            <?= count($articles) ?>

        </strong>

        dari <?= count($articles) ?> artikel.

    </p>

    <section
        class="article-grid"
        id="articleGrid"
        aria-label="Daftar artikel"
    >

        <?php foreach ($articles as $article): ?>

            <?php

            $gambar = artikelGambar(
                $article['gambar_sampul'],
                $root,
                $base
            );

            $tanggal = artikelTanggal(
                $article['diterbitkan_pada']
            );

            $detailUrl = $base
                . '/artikel/detail.php?slug='
                . rawurlencode($article['slug']);

            ?>

            <a
                class="article-card"

                href="<?= artikelEscape($detailUrl) ?>"

                data-search="<?= artikelEscape(
                    $article['judul']
                    . ' '
                    . $article['isi']
                ) ?>"
            >

                <!-- FOTO SAMPUL -->

                <div class="article-cover">

                    <?php if ($gambar !== ''): ?>

                        <img
                            src="<?= artikelEscape($gambar) ?>"

                            alt="<?= artikelEscape(
                                $article['judul']
                            ) ?>"

                            loading="lazy"
                        >

                    <?php else: ?>

                        <div class="article-placeholder">

                            <svg
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="1.4"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                aria-hidden="true"
                            >

                                <path d="m3 20 7-13 4 7 3-5 5 11z"/>

                                <circle cx="17" cy="5" r="2"/>

                            </svg>

                        </div>

                    <?php endif; ?>

                    <span class="article-tag">

                        Camping Tips

                    </span>

                </div>

                <!-- ISI CARD -->

                <div class="article-body">

                    <?php if ($tanggal !== ''): ?>

                        <div class="article-date">

                            <svg
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="1.7"
                                stroke-linecap="round"
                                aria-hidden="true"
                            >

                                <rect
                                    x="3" y="5"
                                    width="18" height="16"
                                    rx="2"
                                />

                                <path d="M7 3v4M17 3v4M3 10h18"/>

                            </svg>

                            <?= artikelEscape($tanggal) ?>

                        </div>

                    <?php endif; ?>

                    <h3>

                        <?= artikelEscape(
                            $article['judul']
                        ) ?>

                    </h3>

                    <p class="article-summary">

                        <?= artikelEscape(
                            artikelRingkasan($article['isi'])
                        ) ?>

                    </p>

                    <div class="article-link">

                        Baca Artikel

                        <svg
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                            aria-hidden="true"
                        >

                            <path d="M4 12h15m-6-6 6 6-6 6"/>

                        </svg>

                    </div>

                </div>

            </a>

        <?php endforeach; ?>

    </section>

    <!-- ==========================================
         JIKA ARTIKEL KOSONG
    =========================================== -->

    <div
        class="empty-state"
        id="emptyArticle"

        <?= count($articles) > 0 ? 'hidden' : '' ?>
    >

        <div class="empty-icon">

            <svg
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="1.7"
                stroke-linecap="round"
                stroke-linejoin="round"
                aria-hidden="true"
            >

                <path d="M4 5h7v16H4z"/>

                <path d="M11 5h9v16h-9"/>

                <path d="M7 9h1m-1 4h1m6-4h3m-3 4h3"/>

            </svg>

        </div>

        <h2 id="emptyTitle">

            Belum ada artikel

        </h2>

        <p id="emptyDescription">

            Artikel terbaru akan ditampilkan di sini.

        </p>

        <button
            type="button"
            id="resetArticle"

            <?= count($articles) === 0 ? 'hidden' : '' ?>
        >

            Tampilkan Semua Artikel

        </button>

    </div>

</main>

<!-- ==============================================
     FOOTER PUBLIK
=============================================== -->

<?php
require $root . '/includes/publik/footer.php';
?>

<script>

(() => {

    const searchInput =
        document.getElementById('searchArticle');

    const articleGrid =
        document.getElementById('articleGrid');

    const articleCount =
        document.getElementById('articleCount');

    const emptyArticle =
        document.getElementById('emptyArticle');

    const emptyTitle =
        document.getElementById('emptyTitle');

    const emptyDescription =
        document.getElementById('emptyDescription');

    const resetArticle =
        document.getElementById('resetArticle');

    const cards = Array.from(
        document.querySelectorAll('.article-card')
    );

    function filterArticles() {

        const keyword = searchInput.value
            .trim()
            .toLocaleLowerCase('id-ID');

        let visible = 0;

        cards.forEach(card => {

            const searchText = card.dataset.search
                .toLocaleLowerCase('id-ID');

            const matches =
                searchText.includes(keyword);

            card.hidden = !matches;

            if (matches) {
                visible++;
            }

        });

        articleCount.textContent = visible;

        articleGrid.hidden = visible === 0;

        emptyArticle.hidden = visible !== 0;

        if (cards.length > 0 && visible === 0) {

            emptyTitle.textContent =
                'Artikel tidak ditemukan';

            emptyDescription.textContent =
                'Coba gunakan kata kunci lain.';

            resetArticle.hidden = false;
        }
    }

    searchInput.addEventListener(
        'input',
        filterArticles
    );

    resetArticle.addEventListener('click', () => {

        searchInput.value = '';

        filterArticles();

        searchInput.focus();

    });

    filterArticles();

})();

</script>

</body>

</html>