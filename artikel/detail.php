<?php
declare(strict_types=1);

$root = dirname(__DIR__);

require_once $root . '/includes/init.php';

$base = defined('CAMPORA_BASE_URL')
    ? rtrim(CAMPORA_BASE_URL, '/')
    : '/campora';

$slug = isset($_GET['slug'])
    && is_string($_GET['slug'])

    ? trim($_GET['slug'])

    : '';

$article = null;
$relatedArticles = [];
$error = '';

// ==================================================
// HELPER
// ==================================================

function detailEscape($value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function detailTanggal($value): string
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

function detailGambar(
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
// AMBIL DETAIL ARTIKEL
// ==================================================

if ($slug !== '' && strlen($slug) <= 720) {

    try {

        $stmt = $koneksi->prepare("

            SELECT
                a.id_artikel,
                a.judul,
                a.slug,
                a.isi,
                a.gambar_sampul,
                a.diterbitkan_pada,
                p.nama AS nama_penulis

            FROM artikel a

            LEFT JOIN pengguna p
                ON p.id_pengguna = a.id_penulis

            WHERE a.slug = ?

              AND a.status_publikasi = 'terbit'

            LIMIT 1

        ");

        $stmt->bind_param('s', $slug);

        $stmt->execute();

        $article = $stmt
            ->get_result()
            ->fetch_assoc();

        $stmt->close();

    } catch (mysqli_sql_exception $e) {

        error_log(
            'CAMPORA Detail Artikel: '
            . $e->getMessage()
        );

        $error = 'Artikel belum dapat ditampilkan.';
    }
}

// ==================================================
// HTTP STATUS
// ==================================================

if ($error !== '') {

    http_response_code(500);

} elseif (!$article) {

    http_response_code(404);
}

// ==================================================
// AMBIL ARTIKEL LAINNYA
// ==================================================

if ($article) {

    try {

        $idArtikel = (int) $article['id_artikel'];

        $stmt = $koneksi->prepare("

            SELECT
                id_artikel,
                judul,
                slug,
                gambar_sampul,
                diterbitkan_pada

            FROM artikel

            WHERE status_publikasi = 'terbit'

              AND id_artikel != ?

            ORDER BY
                diterbitkan_pada DESC,
                id_artikel DESC

            LIMIT 3

        ");

        $stmt->bind_param('i', $idArtikel);

        $stmt->execute();

        $relatedArticles = $stmt
            ->get_result()
            ->fetch_all(MYSQLI_ASSOC);

        $stmt->close();

    } catch (mysqli_sql_exception $e) {

        error_log($e->getMessage());
    }
}

// ==================================================
// INFORMASI HALAMAN
// ==================================================

$pageTitle = $article
    ? $article['judul'] . ' | CAMPORA'
    : 'Artikel | CAMPORA';

$coverImage = $article

    ? detailGambar(
        $article['gambar_sampul'],
        $root,
        $base
    )

    : '';

$tanggal = $article

    ? detailTanggal(
        $article['diterbitkan_pada']
    )

    : '';

$namaPenulis = $article
    ? ($article['nama_penulis'] ?: 'Tim CAMPORA')
    : '';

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

    <title><?= detailEscape($pageTitle) ?></title>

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

            line-height: 1.7;
        }

        h1, h2, h3, p {
            margin: 0;
        }

        a {
            color: inherit;
            text-decoration: none;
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
           HEADER
        ========================================== */

        .detail-header {

            padding: 24px 0;

            background: linear-gradient(
                125deg,
                #142030,
                #1e3442 60%,
                #47223e
            );
        }

        /* ==========================================
           KONTEN UTAMA
        ========================================== */

        .detail-main {

            min-height: 500px;

            padding: 36px 0 65px;
        }

        .reading-wrap {

            width: min(860px, 100%);

            margin-inline: auto;
        }

        .breadcrumb {

            display: flex;
            align-items: center;
            flex-wrap: wrap;

            gap: 9px;

            color: var(--muted);

            font-size: 13px;

            margin-bottom: 25px;

            overflow-wrap: anywhere;
        }

        .breadcrumb a:hover {
            color: var(--plum);
        }

        .back-link {

            display: inline-flex;
            align-items: center;

            gap: 7px;

            margin-bottom: 24px;

            padding: 9px 15px;

            border: 1px solid var(--border);
            border-radius: 999px;

            color: var(--plum);
            background: var(--card);

            font-size: 13px;
            font-weight: 750;

            transition: background .2s ease;
        }

        .back-link:hover {
            background: #f2dce4;
        }

        /* ==========================================
           JUDUL ARTIKEL
        ========================================== */

        .detail-heading {
            margin-bottom: 26px;
        }

        .detail-tag {

            display: inline-flex;

            margin-bottom: 15px;

            padding: 6px 13px;

            border-radius: 999px;

            color: var(--plum);
            background: #f5dce6;

            font-size: 12px;
            font-weight: 750;
        }

        .detail-heading h1 {

            font-size: clamp(32px, 5vw, 55px);

            font-weight: 850;

            line-height: 1.2;
            letter-spacing: -.045em;

            overflow-wrap: anywhere;
        }

        .article-meta {

            display: flex;
            align-items: center;
            flex-wrap: wrap;

            gap: 18px;

            margin-top: 18px;

            color: var(--muted);

            font-size: 13px;
        }

        .meta-item {

            display: inline-flex;
            align-items: center;

            gap: 7px;
        }

        .meta-item svg {

            width: 18px;
            height: 18px;

            flex-shrink: 0;

            color: var(--plum);
        }

        /* ==========================================
           FOTO SAMPUL
        ========================================== */

        .detail-cover {

            width: 100%;

            max-height: 520px;

            aspect-ratio: 16 / 9;

            overflow: hidden;

            border: 1px solid var(--border);
            border-radius: 24px;

            box-shadow: var(--clay);

            background: #d7dfd7;

            margin-bottom: 28px;
        }

        .detail-cover img {

            display: block;

            width: 100%;
            height: 100%;

            object-fit: cover;
        }

        /* ==========================================
           ISI ARTIKEL
        ========================================== */

        .article-content {

            padding: 35px 40px;

            border: 1px solid var(--border);
            border-radius: 24px;

            background: var(--card);

            box-shadow: var(--clay);
        }

        .article-text {

            color: #3a414b;

            font-size: 17px;
            line-height: 1.95;

            overflow-wrap: anywhere;
            white-space: pre-wrap;
        }

        .article-ending {

            display: flex;
            align-items: center;
            justify-content: center;

            gap: 8px;

            margin-top: 35px;
            padding-top: 24px;

            border-top: 1px solid var(--border);

            color: var(--plum);

            font-size: 13px;
            font-weight: 750;
        }

        /* ==========================================
           AJAKAN LIHAT KATALOG
        ========================================== */

        .article-cta {

            display: flex;
            align-items: center;
            justify-content: space-between;

            flex-wrap: wrap;

            gap: 22px;

            margin-top: 25px;

            padding: 28px;

            border-radius: 24px;

            color: #fff8f3;

            background: linear-gradient(
                135deg,
                #142030,
                #1e3442 60%,
                #47223e
            );
        }

        .article-cta h2 {

            font-size: 24px;
            font-weight: 800;

            letter-spacing: -.025em;
        }

        .article-cta p {

            margin-top: 5px;

            color: #d4d9df;

            font-size: 13px;
        }

        .cta-button {

            display: inline-flex;
            align-items: center;
            justify-content: center;

            gap: 8px;

            padding: 11px 20px;

            border: 1px solid #ff9bb8;
            border-radius: 999px;

            color: #142030;

            background: linear-gradient(
                155deg,
                #ff9bb8,
                #ff5c8d 75%
            );

            box-shadow:
                inset 0 2px 2px #ffc4d6,
                0 4px 10px #73255322;

            font-size: 13px;
            font-weight: 800;
        }

        .cta-button:hover {
            filter: brightness(1.07);
        }

        /* ==========================================
           ARTIKEL LAINNYA
        ========================================== */

        .related-section {
            margin-top: 55px;
        }

        .related-heading {

            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;

            gap: 12px;

            margin-bottom: 20px;
        }

        .related-heading h2 {

            font-size: 27px;
            font-weight: 850;
            letter-spacing: -.035em;
        }

        .related-heading a {

            color: var(--plum);

            font-size: 13px;
            font-weight: 750;
        }

        .related-heading a:hover {
            text-decoration: underline;
        }

        .related-grid {

            display: grid;

            grid-template-columns:
                repeat(3, minmax(0, 1fr));

            gap: 18px;
        }

        .related-card {

            display: flex;
            flex-direction: column;

            min-width: 0;

            padding: 10px;

            border: 1px solid var(--border);
            border-radius: 20px;

            background: var(--card);

            box-shadow: var(--clay);

            transition: transform .2s ease;
        }

        .related-card:hover {
            transform: translateY(-4px);
        }

        .related-cover {

            width: 100%;
            aspect-ratio: 16 / 10;

            overflow: hidden;

            border-radius: 13px;

            background: radial-gradient(
                circle at 20% 10%,
                #f2e9df,
                #c6d4cf
            );
        }

        .related-cover img {

            display: block;

            width: 100%;
            height: 100%;

            object-fit: cover;
        }

        .related-placeholder {

            display: grid;
            place-items: center;

            width: 100%;
            height: 100%;

            color: #547269;
        }

        .related-placeholder svg {
            width: 45px;
            height: 45px;
        }

        .related-body {

            display: flex;
            flex-direction: column;

            flex: 1;

            padding: 13px 5px 6px;
        }

        .related-date {

            color: var(--muted);

            font-size: 11px;
        }

        .related-body h3 {

            margin-top: 6px;
            margin-bottom: 15px;

            font-size: 17px;
            line-height: 1.4;
            font-weight: 800;

            overflow-wrap: anywhere;
        }

        .related-link {

            margin-top: auto;

            color: var(--plum);

            font-size: 12px;
            font-weight: 750;
        }

        /* ==========================================
           ARTIKEL TIDAK DITEMUKAN
        ========================================== */

        .not-found {

            max-width: 650px;

            margin: 35px auto;

            padding: 55px 30px;

            border: 1px solid var(--border);
            border-radius: 25px;

            background: var(--card);

            box-shadow: var(--clay);

            text-align: center;
        }

        .not-found-icon {

            display: grid;
            place-items: center;

            width: 75px;
            height: 75px;

            margin: 0 auto 22px;

            border-radius: 22px;

            color: var(--plum);
            background: #f5dce6;
        }

        .not-found-icon svg {
            width: 35px;
            height: 35px;
        }

        .not-found h1 {

            font-size: 30px;
            line-height: 1.3;
        }

        .not-found p {

            margin-top: 12px;
            margin-bottom: 25px;

            color: var(--muted);

            font-size: 14px;
        }

        /* ==========================================
           RESPONSIVE
        ========================================== */

        @media (max-width: 900px) {

            .related-grid {

                grid-template-columns:
                    repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 600px) {

            .wrap {
                width: calc(100% - 32px);
            }

            .detail-header {
                padding: 16px 0;
            }

            .detail-main {
                padding: 25px 0 40px;
            }

            .breadcrumb {

                font-size: 11px;

                margin-bottom: 18px;
            }

            .back-link {

                font-size: 12px;

                margin-bottom: 20px;
            }

            .detail-heading h1 {
                font-size: 32px;
            }

            .article-meta {

                gap: 12px;

                font-size: 11px;
            }

            .detail-cover {

                aspect-ratio: 4 / 3;

                border-radius: 17px;

                margin-bottom: 20px;
            }

            .article-content {

                padding: 22px 18px;

                border-radius: 18px;
            }

            .article-text {

                font-size: 15px;
                line-height: 1.9;
            }

            .article-cta {

                padding: 22px;

                border-radius: 19px;
            }

            .article-cta h2 {
                font-size: 22px;
            }

            .related-section {
                margin-top: 35px;
            }

            .related-heading h2 {
                font-size: 22px;
            }

            .related-heading a {
                font-size: 11px;
            }

            .related-grid {

                grid-template-columns:
                    repeat(2, minmax(0, 1fr));

                gap: 10px;
            }

            .related-card {

                padding: 6px;

                border-radius: 13px;
            }

            .related-cover {

                aspect-ratio: 4 / 3;

                border-radius: 9px;
            }

            .related-body {
                padding: 10px 4px 5px;
            }

            .related-date {
                font-size: 10px;
            }

            .related-body h3 {

                margin-bottom: 10px;

                font-size: 14px;
            }

            .related-link {
                font-size: 11px;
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
     NAVBAR PUBLIK
=============================================== -->

<header class="detail-header">

    <div class="wrap">

        <?php
        require $root . '/includes/publik/navbar.php';
        ?>

    </div>

</header>

<!-- ==============================================
     KONTEN
=============================================== -->

<main class="wrap detail-main">

    <?php if ($article): ?>

        <div class="reading-wrap">

            <!-- BREADCRUMB -->

            <div class="breadcrumb">

                <a href="<?= detailEscape(
                    $base . '/index.php'
                ) ?>">

                    Beranda

                </a>

                <span>›</span>

                <a href="<?= detailEscape(
                    $base . '/artikel/index.php'
                ) ?>">

                    Artikel

                </a>

                <span>›</span>

                <span>

                    <?= detailEscape(
                        $article['judul']
                    ) ?>

                </span>

            </div>

            <a
                class="back-link"

                href="<?= detailEscape(
                    $base . '/artikel/index.php'
                ) ?>"
            >

                ← Kembali ke Artikel

            </a>

            <!-- ==================================
                 JUDUL DAN INFORMASI ARTIKEL
            =================================== -->

            <div class="detail-heading">

                <span class="detail-tag">

                    Camping Tips

                </span>

                <h1>

                    <?= detailEscape(
                        $article['judul']
                    ) ?>

                </h1>

                <div class="article-meta">

                    <!-- PENULIS -->

                    <span class="meta-item">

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

                        <?= detailEscape($namaPenulis) ?>

                    </span>

                    <!-- TANGGAL TERBIT -->

                    <?php if ($tanggal !== ''): ?>

                        <span class="meta-item">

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

                            <?= detailEscape($tanggal) ?>

                        </span>

                    <?php endif; ?>

                </div>

            </div>

            <!-- ==================================
                 FOTO SAMPUL
            =================================== -->

            <?php if ($coverImage !== ''): ?>

                <div class="detail-cover">

                    <img
                        src="<?= detailEscape($coverImage) ?>"

                        alt="<?= detailEscape(
                            $article['judul']
                        ) ?>"
                    >

                </div>

            <?php endif; ?>

            <!-- ==================================
                 ISI ARTIKEL
            =================================== -->

            <article class="article-content">

                <div class="article-text"><?= detailEscape(trim($article['isi'])) ?></div>

                <div class="article-ending">

                    — CAMPORA —

                </div>

            </article>

            <!-- ==================================
                 AJAKAN SEWA ALAT
            =================================== -->

            <section class="article-cta">

                <div>

                    <h2>Siap memulai petualangan?</h2>

                    <p>

                        Temukan perlengkapan camping
                        sesuai kebutuhan perjalananmu.

                    </p>

                </div>

                <a
                    class="cta-button"

                    href="<?= detailEscape(
                        is_file($root . '/katalog/index.php')
                            ? $base . '/katalog/index.php'
                            : $base . '/index.php#katalog'
                    ) ?>"
                >

                    Jelajahi Katalog →

                </a>

            </section>

            <!-- ==================================
                 REKOMENDASI ARTIKEL
            =================================== -->

            <?php if (!empty($relatedArticles)): ?>

                <section class="related-section">

                    <div class="related-heading">

                        <h2>Artikel Lainnya</h2>

                        <a href="<?= detailEscape(
                            $base . '/artikel/index.php'
                        ) ?>">

                            Lihat Semua →

                        </a>

                    </div>

                    <div class="related-grid">

                        <?php foreach (
                            $relatedArticles as $related
                        ): ?>

                            <?php

                            $relatedImage = detailGambar(
                                $related['gambar_sampul'],
                                $root,
                                $base
                            );

                            $relatedDate = detailTanggal(
                                $related['diterbitkan_pada']
                            );

                            $relatedUrl = $base

                                . '/artikel/detail.php?slug='

                                . rawurlencode(
                                    $related['slug']
                                );

                            ?>

                            <a
                                class="related-card"

                                href="<?= detailEscape(
                                    $relatedUrl
                                ) ?>"
                            >

                                <div class="related-cover">

                                    <?php if (
                                        $relatedImage !== ''
                                    ): ?>

                                        <img
                                            src="<?= detailEscape(
                                                $relatedImage
                                            ) ?>"

                                            alt="<?= detailEscape(
                                                $related['judul']
                                            ) ?>"

                                            loading="lazy"
                                        >

                                    <?php else: ?>

                                        <div class="related-placeholder">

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

                                </div>

                                <div class="related-body">

                                    <span class="related-date">

                                        <?= detailEscape(
                                            $relatedDate
                                        ) ?>

                                    </span>

                                    <h3>

                                        <?= detailEscape(
                                            $related['judul']
                                        ) ?>

                                    </h3>

                                    <span class="related-link">

                                        Baca Artikel →

                                    </span>

                                </div>

                            </a>

                        <?php endforeach; ?>

                    </div>

                </section>

            <?php endif; ?>

        </div>

    <?php else: ?>

        <!-- ======================================
             ARTIKEL TIDAK DITEMUKAN
        ======================================= -->

        <div class="not-found">

            <div class="not-found-icon">

                <svg
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="1.7"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    aria-hidden="true"
                >

                    <path d="M4 4h16v16H4z"/>

                    <path d="M8 8h8m-8 4h8m-8 4h5"/>

                </svg>

            </div>

            <h1>

                <?= $error !== ''

                    ? 'Artikel belum tersedia'

                    : 'Artikel tidak ditemukan' ?>

            </h1>

            <p>

                <?= $error !== ''

                    ? detailEscape($error)

                    : 'Artikel yang kamu cari mungkin sudah dihapus atau belum dipublikasikan.' ?>

            </p>

            <a

                class="cta-button"

                href="<?= detailEscape(
                    $base . '/artikel/index.php'
                ) ?>"

            >

                ← Kembali ke Daftar Artikel

            </a>

        </div>

    <?php endif; ?>

</main>

<!-- ==============================================
     FOOTER PUBLIK
=============================================== -->

<?php
require $root . '/includes/publik/footer.php';
?>

</body>

</html>