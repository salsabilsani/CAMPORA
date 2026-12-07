<?php
$items = [];
$articles = [];
$error = '';
$stokAlat = [];
$stokPaket = [];
$stokTersedia = false;

try {
    require_once __DIR__ . '/includes/init.php';
    require_once __DIR__ . '/includes/user/keranjang.php';

    // ==============================================
    // DATA KATALOG
    // ==============================================

    $catalogQuery = $koneksi->query("
        SELECT
            a.id_alat AS id_item,
            a.nama_alat AS nama,
            a.deskripsi,
            a.tarif_harian AS tarif,
            k.nama_kategori AS kategori,
            'Alat satuan' AS jenis,
            'alat' AS jenis_reservasi
        FROM alat a
        JOIN kategori k ON k.id_kategori = a.id_kategori
        WHERE a.aktif = 1

        UNION ALL

        SELECT
            p.id_paket AS id_item,
            p.nama_paket AS nama,
            p.deskripsi,
            p.tarif_harian AS tarif,
            'Paket' AS kategori,
            'Paket' AS jenis,
            'paket' AS jenis_reservasi
        FROM paket p
        WHERE p.aktif = 1

        ORDER BY jenis, nama
    ");

    while ($row = $catalogQuery->fetch_assoc()) {
        $items[] = $row;
    }

    // ==============================================
    // STOK ALAT HARI INI
    // ==============================================

    try {
        $tanggalStok = date('Y-m-d');

        $stmt = $koneksi->prepare("
            SELECT ua.id_alat, COUNT(*) AS stok
            FROM unit_alat ua
            WHERE ua.status_fisik = 'layak'
              AND ua.dinonaktifkan_pada IS NULL
              AND NOT EXISTS (
                  SELECT 1
                  FROM alokasi_unit au
                  JOIN reservasi r
                    ON r.id_reservasi = au.id_reservasi
                  WHERE au.id_unit = ua.id_unit
                    AND au.dilepas_pada IS NULL
                    AND r.status_reservasi IN (
                        'menunggu_persetujuan',
                        'confirmed',
                        'diambil',
                        'pengembalian'
                    )
                    AND r.tanggal_mulai <= ?
                    AND r.tanggal_akhir >= ?
              )
            GROUP BY ua.id_alat
        ");

        $stmt->bind_param('ss', $tanggalStok, $tanggalStok);
        $stmt->execute();

        foreach (
            $stmt->get_result()->fetch_all(MYSQLI_ASSOC)
            as $row
        ) {
            $stokAlat[(int) $row['id_alat']] = (int) $row['stok'];
        }

        $stmt->close();

        // Reservasi aktif yang belum memiliki alokasi lengkap.

        $stmt = $koneksi->prepare("
            SELECT
                kebutuhan.id_alat,
                SUM(
                    GREATEST(
                        kebutuhan.jumlah - COALESCE(x.jumlah, 0),
                        0
                    )
                ) AS kurang

            FROM (
                SELECT
                    dr.id_detail,
                    dr.id_reservasi,
                    dr.id_alat,
                    dr.jumlah
                FROM detail_reservasi dr
                WHERE dr.id_alat IS NOT NULL

                UNION ALL

                SELECT
                    dr.id_detail,
                    dr.id_reservasi,
                    dp.id_alat,
                    dr.jumlah * dp.jumlah AS jumlah
                FROM detail_reservasi dr
                JOIN detail_paket dp
                    ON dp.id_paket = dr.id_paket
            ) kebutuhan

            JOIN reservasi r
                ON r.id_reservasi = kebutuhan.id_reservasi

            LEFT JOIN (
                SELECT
                    au.id_detail,
                    ua.id_alat,
                    COUNT(*) AS jumlah
                FROM alokasi_unit au
                JOIN unit_alat ua
                    ON ua.id_unit = au.id_unit
                WHERE au.dilepas_pada IS NULL
                GROUP BY au.id_detail, ua.id_alat
            ) x
                ON x.id_detail = kebutuhan.id_detail
                AND x.id_alat = kebutuhan.id_alat

            WHERE r.status_reservasi IN (
                'menunggu_persetujuan',
                'confirmed',
                'diambil',
                'pengembalian'
            )

              AND r.tanggal_mulai <= ?
              AND r.tanggal_akhir >= ?

            GROUP BY kebutuhan.id_alat
        ");

        $stmt->bind_param('ss', $tanggalStok, $tanggalStok);
        $stmt->execute();

        foreach (
            $stmt->get_result()->fetch_all(MYSQLI_ASSOC)
            as $row
        ) {
            $id = (int) $row['id_alat'];

            $stokAlat[$id] = max(
                0,
                ($stokAlat[$id] ?? 0) - (int) $row['kurang']
            );
        }

        $stmt->close();

        // ==========================================
        // STOK PAKET
        // ==========================================

        $komposisi = $koneksi->query("
            SELECT id_paket, id_alat, jumlah
            FROM detail_paket
        ");

        while ($row = $komposisi->fetch_assoc()) {
            $idPaket = (int) $row['id_paket'];
            $jumlah = (int) $row['jumlah'];

            $kapasitas = $jumlah > 0
                ? intdiv(
                    $stokAlat[(int) $row['id_alat']] ?? 0,
                    $jumlah
                )
                : 0;

            $stokPaket[$idPaket] = isset($stokPaket[$idPaket])
                ? min($stokPaket[$idPaket], $kapasitas)
                : $kapasitas;
        }

        $stokTersedia = true;

    } catch (mysqli_sql_exception $e) {
        error_log($e->getMessage());
    }

    // ==============================================
    // TIGA ARTIKEL TERBARU
    // ==============================================

    $articleQuery = $koneksi->query("
        SELECT
            judul,
            slug,
            isi,
            gambar_sampul,
            diterbitkan_pada
        FROM artikel
        WHERE status_publikasi = 'terbit'
        ORDER BY diterbitkan_pada DESC, id_artikel DESC
        LIMIT 3
    ");

    while ($row = $articleQuery->fetch_assoc()) {
        $articles[] = $row;
    }

} catch (mysqli_sql_exception $exception) {
    error_log($exception->getMessage());
    $error = 'Sebagian data CAMPORA belum bisa ditampilkan.';
}

// ==================================================
// HELPER
// ==================================================

function camporaText($value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function camporaGearIcon(array $item): string
{
    if ($item['jenis'] === 'Paket') {
        return '🎒';
    }

    $name = strtolower($item['kategori'] . ' ' . $item['nama']);

    foreach ([
        'tenda'      => '⛺',
        'matras'     => '🛏️',
        'tidur'      => '🛏️',
        'lamp'       => '🏮',
        'penerangan' => '🏮',
        'masak'      => '🍳',
        'kompor'     => '🍳',
    ] as $keyword => $icon) {
        if (strpos($name, $keyword) !== false) {
            return $icon;
        }
    }

    return '🎒';
}

function camporaCover($value): string
{
    $file = basename(
        str_replace('\\', '/', (string) $value)
    );

    if (!preg_match('/^[a-zA-Z0-9_-]+\.(jpg|jpeg|png|webp)$/i', $file)) {
        return '';
    }

    $path = 'assets/imag/artikel/' . $file;

    return is_file(__DIR__ . '/' . $path) ? $path : '';
}

function camporaExcerpt($value): string
{
    $text = trim(
        preg_replace('/\s+/u', ' ', strip_tags((string) $value)) ?? ''
    );

    preg_match('/^.{0,140}/us', $text, $m);

    $short = $m[0] ?? '';

    return $short . ($short !== $text ? '…' : '');
}

// ==================================================
// SESSION DAN BASE URL
// ==================================================

$user = $_SESSION['pengguna'] ?? null;

$flashKeranjang = $_SESSION['flash_keranjang'] ?? null;

unset($_SESSION['flash_keranjang']);

$today = date('Y-m-d');

$base = defined('CAMPORA_BASE_URL')
    ? rtrim(CAMPORA_BASE_URL, '/')
    : '/campora';

$navBase = $base;
$footerBase = $base;

// ==================================================
// PREVIEW KATALOG
// Maksimal dua alat satuan dan satu paket.
// Prioritaskan produk yang memiliki stok.
// ==================================================

$alat = array_values(
    array_filter(
        $items,
        fn($i) => $i['jenis_reservasi'] === 'alat'
    )
);

$paket = array_values(
    array_filter(
        $items,
        fn($i) => $i['jenis_reservasi'] === 'paket'
    )
);

if ($stokTersedia) {

    usort($alat, function ($a, $b) use ($stokAlat) {
        $stokA = $stokAlat[(int) $a['id_item']] ?? 0;
        $stokB = $stokAlat[(int) $b['id_item']] ?? 0;

        return ($stokB > 0) <=> ($stokA > 0);
    });

    usort($paket, function ($a, $b) use ($stokPaket) {
        $stokA = $stokPaket[(int) $a['id_item']] ?? 0;
        $stokB = $stokPaket[(int) $b['id_item']] ?? 0;

        return ($stokB > 0) <=> ($stokA > 0);
    });
}

$previewItems = array_merge(
    array_slice($alat, 0, 2),
    array_slice($paket, 0, 1)
);

// Lengkapi preview jika salah satu jenis produk kurang.

foreach (
    array_merge(
        array_slice($alat, 2),
        array_slice($paket, 1)
    ) as $item
) {
    if (count($previewItems) >= 3) {
        break;
    }

    $previewItems[] = $item;
}
?>

<!doctype html>
<html lang="id">

<head>
    <meta charset="utf-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1">

    <title>CAMPORA · Sewa alat camping</title>

    <meta name="theme-color" content="#142030">

    <style>

        /* ==========================================
           GLOBAL
        ========================================== */

        :root {
            --ink: #142030;
            --sea: #1e3442;
            --plum: #732553;
            --pink: #ff5c8d;
            --paper: #f7eee6;
            --card: #fff8f1;
            --muted: #655b60;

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
            scroll-padding-top: 105px;
        }

        body {
            margin: 0;
            color: var(--ink);
            background: var(--paper);
            font-family: "Plus Jakarta Sans",
                         "Segoe UI",
                         Arial,
                         sans-serif;
            line-height: 1.55;
        }

        h1, h2, h3, p, form {
            margin: 0;
        }

        a {
            color: inherit;
            text-decoration: none;
        }

        button, input, select {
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
            width: min(1160px, calc(100% - 48px));
            margin-inline: auto;
        }

        section[id],
        footer[id] {
            scroll-margin-top: 12px;
        }

        /* ==========================================
           HERO
        ========================================== */

        .hero {
            position: relative;
            isolation: isolate;
            z-index: 2;
            overflow: visible;
            color: #fff8f3;

            background: linear-gradient(
                135deg,
                var(--ink),
                var(--sea) 48%,
                var(--plum)
            );
        }

        .hero-art,
        .hero-shade {
            position: absolute;
            inset: 0;
            pointer-events: none;
        }

        .hero-art {
            z-index: -2;
            background:
                url("assets/img/hero-campora.png")
                center 65% / cover no-repeat;
        }

        .hero-shade {
            z-index: -1;

            background: linear-gradient(
                90deg,
                #101a30e8 0%,
                #142030af 32%,
                #14203024 63%,
                transparent 85%
            );
        }

        .nav-shell {
            padding-top: 24px;
        }

        .hero-body {
            display: flex;
            align-items: center;
            min-height: clamp(465px, 64vh, 650px);
            padding-block: 60px 84px;
        }

        .hero-copy {
            max-width: 570px;
            animation: heroAppear .65s ease both;
        }

        @keyframes heroAppear {
            from {
                opacity: 0;
                transform: translateY(18px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .hero-copy h1 {
            font-size: clamp(64px, 7.2vw, 108px);
            font-weight: 800;
            line-height: .95;
            letter-spacing: -.075em;
        }

        .hero-copy h1 span {
            color: #ffd0df;
        }

        .hero-copy p {
            max-width: 385px;
            margin-block: 22px 27px;
            font-size: clamp(16px, 1.4vw, 19px);
            color: #fff3ee;
        }

        .hero-actions {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        /* ==========================================
           BUTTON
        ========================================== */

        .pill {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            min-height: 42px;
            padding: 10px 19px;
            border: 1px solid transparent;
            border-radius: 999px;
            font-weight: 750;
            line-height: 1.2;

            transition:
                transform .18s ease,
                filter .18s ease;
        }

        .pink {
            color: var(--ink);

            background: linear-gradient(
                155deg,
                #ff9bb8,
                var(--pink) 70%
            );

            box-shadow:
                inset 0 2px 2px #ffc4d6,
                inset 0 -2px 3px #9b31594d,
                0 4px 12px #32102333;
        }

        .ghost {
            color: #fff8f3;
            background: #14203066;
            border-color: #ffffff70;
        }

        .outline {
            color: var(--plum);
            background: var(--card);
            border-color: #d8c6b8;
            font-size: 14px;
            white-space: nowrap;
        }

        .pill:hover {
            filter: brightness(1.05);
        }

        .pill:active {
            transform: translateY(2px);
        }

        .hero-actions .pill {
            min-height: 48px;
        }

        /* ==========================================
           SECTION
        ========================================== */

        .section {
            padding-top: clamp(42px, 5.5vw, 72px);
        }

        main.wrap {
            padding-bottom: 65px;
        }

        .section-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-bottom: 22px;
        }

        .section-head p {
            margin-top: 6px;
            color: var(--muted);
            font-size: 14px;
        }

        main h2 {
            font-size: clamp(29px, 4vw, 46px);
            line-height: 1.12;
            letter-spacing: -.05em;
        }

        main h3 {
            line-height: 1.25;
            letter-spacing: -.025em;
        }

        .catalog-grid,
        .steps,
        .article-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 18px;
        }

        .card,
        .panel,
        .step,
        .article-card {
            border: 1px solid #eadcd0;
            border-radius: 24px;
            background: var(--card);
            box-shadow: var(--clay);
        }

        /* ==========================================
           KATALOG
        ========================================== */

        .card,
        .article-card {
            display: flex;
            flex-direction: column;
            gap: 9px;
            padding: 14px;
            min-width: 0;
            transition: transform .2s ease;
        }

        .gear-art {
            display: grid;
            place-items: center;

            height: clamp(130px, 14vw, 185px);

            border-radius: 16px;

            background: radial-gradient(
                ellipse at 35% 16%,
                #fff8ef,
                #e9d8c8 73%,
                #d7bca9
            );
        }

        .card:nth-child(3n + 2) .gear-art {
            background: radial-gradient(
                ellipse at 35% 16%,
                #ebf2ed,
                #c2d2d2 73%,
                #a6babf
            );
        }

        .card:nth-child(3n) .gear-art {
            background: radial-gradient(
                ellipse at 35% 16%,
                #fff0eb,
                #eacdd1 73%,
                #d8b6bd
            );
        }

        .gear-art span {
            font-size: clamp(58px, 6vw, 86px);
            line-height: 1;
            filter: drop-shadow(0 9px 5px #4a35412b);
        }

        .card-info {
            padding: 4px 5px;
        }

        .card-info small {
            color: var(--plum);
            font-weight: 750;
        }

        .card-info h3 {
            margin-block: 4px 6px;
            font-size: 21px;
            overflow-wrap: anywhere;
        }

        .card-info p {
            color: var(--muted);
            font-size: 14px;

            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }

        .card-bottom {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: auto;
            padding: 7px 5px 4px;
        }

        .card-bottom small {
            font-weight: 400;
        }

        .choose {
            padding: 9px 15px;
            font-size: 13px;
        }

        .cart-form {
            max-width: 100%;
        }

        .cart-form svg {
            flex-shrink: 0;
        }

        .mobile-label {
            display: none;
        }

        /* ==========================================
           INFORMASI STOK
        ========================================== */

        .stock-label {
            display: inline-flex;
            padding: 5px 10px;
            margin-top: 9px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
            background: #e2f2e6;
            color: #23633b;
        }

        .stock-label.empty {
            background: #ffe1e5;
            color: #9c2848;
        }

        .stock-label.unknown {
            background: #eee4dc;
            color: #655b60;
        }

        .stock-caption {
            font-size: 13px;
            color: var(--muted);
            margin: -5px 0 18px;
        }

        /* ==========================================
           FLASH MESSAGE
        ========================================== */

        .flash-keranjang {
            padding: 14px 20px;
            margin-bottom: 20px;
            border-radius: 16px;
            font-weight: 600;
        }

        .flash-success {
            background: #e2f2e6;
            color: #23633b;
        }

        .flash-error {
            background: #ffe1e5;
            color: #9c2848;
        }

        .notice {
            margin-block: 12px;
            color: var(--plum);
        }

        /* ==========================================
           KALKULATOR
        ========================================== */

        .calculator {
            display: grid;
            grid-template-columns: 1.2fr .8fr;
            overflow: hidden;
        }

        .calc-form,
        .receipt {
            padding: clamp(22px, 4vw, 42px);
        }

        .fields {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 15px;
            margin-top: 22px;
        }

        .fields label {
            display: grid;
            gap: 6px;
            font-size: 14px;
            font-weight: 700;
        }

        .fields input,
        .fields select {
            width: 100%;
            min-width: 0;
            padding: 11px;
            border: 1px solid #cbbcaf;
            border-radius: 12px;
            color: var(--ink);
            background: #fffdf9;
        }

        .calc-note {
            margin-top: 14px;
            font-size: 12px;
            color: var(--muted);
        }

        .receipt {
            display: flex;
            flex-direction: column;
            justify-content: center;
            gap: 12px;
            color: #fff7f1;

            background:
                radial-gradient(
                    ellipse at 100% 100%,
                    #732553,
                    transparent 72%
                ),
                linear-gradient(
                    120deg,
                    var(--ink),
                    var(--sea)
                );
        }

        .receipt h3 {
            font-size: 20px;
        }

        .receipt strong {
            font-size: clamp(30px, 4vw, 48px);
            line-height: 1.1;
            color: #ffd0df;
        }

        .receipt p {
            color: #f2e4df;
            font-size: 14px;
        }

        /* ==========================================
           CARA RESERVASI
        ========================================== */

        .step {
            padding: 22px;
        }

        .step-number {
            display: inline-grid;
            place-items: center;

            width: 36px;
            height: 36px;

            margin-bottom: 15px;
            border-radius: 50%;

            color: #fff;
            background: var(--plum);
            font-weight: 750;
        }

        .step p {
            margin-top: 8px;
            color: var(--muted);
            font-size: 14px;
        }

        /* ==========================================
           CARD ARTIKEL
        ========================================== */

        .article-cover {
            position: relative;
            aspect-ratio: 16 / 10;
            border-radius: 16px;
            overflow: hidden;

            background: linear-gradient(
                135deg,
                #f2e9df,
                #c6d4cf
            );

            display: grid;
            place-items: center;
        }

        .article-cover img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            position: absolute;
            inset: 0;
        }

        .article-cover svg {
            width: 54px;
            height: 54px;
            color: #547269;
        }

        .article-tag {
            position: absolute;
            top: 10px;
            left: 10px;

            border-radius: 999px;
            padding: 5px 10px;

            background: #fff8f1ed;
            color: var(--plum);

            font-size: 11px;
            font-weight: 750;
        }

        .article-body {
            padding: 9px 5px 5px;
            display: flex;
            flex-direction: column;
            flex: 1;
            gap: 9px;
        }

        .article-body small {
            color: var(--muted);
            font-size: 12px;
        }

        .article-body h3 {
            font-size: 21px;
            overflow-wrap: anywhere;
        }

        .article-body p {
            color: var(--muted);
            font-size: 14px;

            display: -webkit-box;
            -webkit-line-clamp: 3;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }

        .article-more {
            margin-top: auto;
            padding-top: 12px;
            border-top: 1px solid #eadcd0;
            color: var(--plum);
            font-size: 13px;
            font-weight: 750;
        }

        @media (hover: hover) {
            .card:hover,
            .article-card:hover {
                transform: translateY(-4px);
            }
        }

        /* ==========================================
           RESPONSIVE TABLET
        ========================================== */

        @media (max-width: 900px) {

            .catalog-grid,
            .article-grid {
                gap: 12px;
            }

            .card-bottom {
                align-items: stretch;
                flex-direction: column;
            }

            .cart-form,
            .choose {
                width: 100%;
            }
        }

        /* ==========================================
           RESPONSIVE HP
        ========================================== */

        @media (max-width: 650px) {

            .wrap {
                width: calc(100% - 32px);
            }

            .nav-shell {
                padding-top: 14px;
            }

            /* Hero */

            .hero-body {
                align-items: flex-start;
                min-height: 565px;
                padding-block: 40px 230px;
            }

            .hero-art {
                background-size: auto 83%;
                background-position: 74% bottom;
            }

            .hero-shade {
                background: linear-gradient(
                    180deg,
                    #142030 4%,
                    #142030ea 22%,
                    #14203097 42%,
                    transparent 66%
                );
            }

            .hero-copy h1 {
                font-size: clamp(52px, 12vw, 72px);
            }

            .hero-copy p {
                max-width: 320px;
                margin-block: 14px 18px;
                font-size: 15px;
            }

            .hero-actions .pill {
                min-height: 42px;
                padding: 10px 15px;
                font-size: 12px;
            }

            /* Section */

            .section {
                padding-top: 35px;
            }

            main.wrap {
                padding-bottom: 40px;
            }

            .section-head {
                gap: 8px;
                margin-bottom: 15px;
            }

            main h2 {
                font-size: 23px;
            }

            .section-head p {
                font-size: 11px;
            }

            .section-head .pill {
                min-height: 34px;
                padding: 8px 10px;
                font-size: 10px;
            }

            /* Katalog: tiga card per baris */

            .catalog-grid {
                grid-template-columns:
                    repeat(3, minmax(0, 1fr));

                gap: 8px;
            }

            .card {
                padding: 5px;
                border-radius: 13px;
                gap: 5px;
            }

            .gear-art {
                height: auto;
                aspect-ratio: 1 / 1;
                border-radius: 10px;
            }

            .gear-art span {
                font-size: clamp(30px, 10vw, 48px);
            }

            .card-info {
                padding: 5px 3px;
            }

            .card-info small {
                font-size: 9px;
                display: block;
                overflow-wrap: anywhere;
            }

            .card-info h3 {
                font-size: 12px;
            }

            .card-info p {
                display: none;
            }

            .stock-label {
                font-size: 9px;
                padding: 4px 5px;
                border-radius: 8px;
                line-height: 1.4;
            }

            .stock-caption {
                font-size: 11px;
            }

            .card-bottom {
                padding: 3px;
                gap: 6px;
            }

            .card-bottom b {
                font-size: 12px;
                overflow-wrap: anywhere;
            }

            .card-bottom small {
                display: block;
                font-size: 9px;
            }

            .choose {
                font-size: 10px;
                padding: 7px 3px;
                min-height: 36px;
                gap: 3px;
                text-align: center;
            }

            .choose svg {
                width: 12px;
                height: 12px;
            }

            .desktop-label {
                display: none;
            }

            .mobile-label {
                display: inline;
            }

            /* Kalkulator */

            .calculator,
            .steps {
                grid-template-columns: 1fr;
            }

            .fields {
                gap: 10px;
            }

            .fields label {
                font-size: 12px;
            }

            .fields input,
            .fields select {
                font-size: 12px;
                padding: 8px;
            }

            /* Cara reservasi */

            .steps {
                gap: 12px;
            }

            .step {
                padding: 18px;
            }

            .step h3 {
                font-size: 16px;
            }

            /* Artikel: dua card per baris */

            .article-grid {
                grid-template-columns:
                    repeat(2, minmax(0, 1fr));

                gap: 10px;
            }

            .article-card {
                padding: 6px;
                border-radius: 15px;
            }

            .article-cover {
                aspect-ratio: 4 / 3;
                border-radius: 10px;
            }

            .article-tag {
                font-size: 8px;
                padding: 4px 6px;
                top: 5px;
                left: 5px;
            }

            .article-body {
                padding: 5px 3px;
                gap: 6px;
            }

            .article-body h3 {
                font-size: 15px;
            }

            .article-body small {
                font-size: 10px;
            }

            .article-body p,
            .article-more {
                font-size: 11px;
            }
        }

        @media (max-width: 380px) {

            .fields {
                grid-template-columns: 1fr;
            }

            main h2 {
                font-size: 21px;
            }
        }

        @media (prefers-reduced-motion: reduce) {

            html {
                scroll-behavior: auto;
            }

            .hero-copy {
                animation: none;
            }

            .card,
            .article-card,
            .pill {
                transition: none;
            }
        }

    </style>

</head>

<body id="atas">

<!-- ==============================================
     HERO DAN NAVBAR
=============================================== -->

<header class="hero">

    <div class="hero-art" aria-hidden="true"></div>
    <div class="hero-shade" aria-hidden="true"></div>

    <div class="wrap nav-shell">

        <?php
        require __DIR__ . '/includes/publik/navbar.php';
        ?>

    </div>

    <div class="wrap hero-body">

        <div class="hero-copy">

            <h1>
                Sewa alat<br>
                <span>camping.</span>
            </h1>

            <p>
                Pilih tenda, matras, dan perlengkapan
                untuk perjalananmu.
                Tersedia satuan atau satu paket kemah.
            </p>

            <div class="hero-actions">

                <a class="pill pink"
                   href="katalog/index.php">

                    Lihat katalog

                    <span aria-hidden="true">→</span>

                </a>

                <a class="pill ghost" href="#simulasi">
                    Hitung biaya
                </a>

            </div>

        </div>

    </div>

</header>

<main class="wrap">

    <!-- ==========================================
         PREVIEW KATALOG
    =========================================== -->

    <section class="section" id="katalog">

        <div class="section-head">

            <div>
                <h2>Katalog alat camping</h2>

                <p>
                    Temukan perlengkapan untuk petualanganmu.
                </p>
            </div>

            <a class="pill outline"
               href="katalog/index.php">

                Lihat Semua →

            </a>

        </div>

        <?php if ($error !== ''): ?>

            <p class="notice" role="status">
                <?= camporaText($error) ?>
            </p>

        <?php endif; ?>

        <?php if (is_array($flashKeranjang)): ?>

            <div class="flash-keranjang <?= ($flashKeranjang['tipe'] ?? '') === 'success' ? 'flash-success' : 'flash-error' ?>"
                 role="status">

                <?= camporaText($flashKeranjang['pesan'] ?? '') ?>

            </div>

        <?php endif; ?>

        <p class="stock-caption">
            Stok untuk hari ini.
            Stok alat satuan dan paket berbagi inventaris;
            ketersediaan untuk tanggal sewa pilihanmu
            diperiksa saat checkout.
        </p>

        <div class="catalog-grid">

            <?php foreach ($previewItems as $item): ?>

                <article class="card">

                    <div class="gear-art" aria-hidden="true">

                        <span>
                            <?= camporaGearIcon($item) ?>
                        </span>

                    </div>

                    <div class="card-info">

                        <small>
                            <?= camporaText($item['kategori']) ?>
                        </small>

                        <h3>
                            <?= camporaText($item['nama']) ?>
                        </h3>

                        <p>
                            <?= camporaText($item['deskripsi']) ?>
                        </p>

                        <?php
                        $idStok = (int) $item['id_item'];

                        $stok = $item['jenis_reservasi'] === 'paket'
                            ? ($stokPaket[$idStok] ?? 0)
                            : ($stokAlat[$idStok] ?? 0);
                        ?>

                        <?php if (!$stokTersedia): ?>

                            <span class="stock-label unknown">
                                Stok belum dapat ditampilkan
                            </span>

                        <?php elseif ($stok > 0): ?>

                            <span class="stock-label">

                                Stok hari ini:

                                <?= $stok ?>

                                <?= $item['jenis_reservasi'] === 'paket'
                                    ? 'paket'
                                    : 'unit' ?>

                            </span>

                        <?php else: ?>

                            <span class="stock-label empty">
                                Stok hari ini habis
                            </span>

                        <?php endif; ?>

                    </div>

                    <div class="card-bottom">

                        <b>

                            Rp<?= number_format(
                                (float) $item['tarif'],
                                0,
                                ',',
                                '.'
                            ) ?>

                            <small>/ hari</small>

                        </b>

                        <?php if (($user['role'] ?? '') === 'user'): ?>

                            <form class="cart-form"
                                  action="user/keranjang/tambah.php"
                                  method="POST">

                                <input type="hidden"
                                       name="token"
                                       value="<?= camporaText(keranjangToken()) ?>">

                                <input type="hidden"
                                       name="jenis"
                                       value="<?= camporaText($item['jenis_reservasi']) ?>">

                                <input type="hidden"
                                       name="id_item"
                                       value="<?= (int) $item['id_item'] ?>">

                                <input type="hidden"
                                       name="jumlah"
                                       value="1">

                                <input type="hidden"
                                       name="asal"
                                       value="beranda">

                                <button type="submit"
                                        class="pill pink choose"
                                        aria-label="Tambahkan <?= camporaText($item['nama']) ?> ke keranjang">

                                    <svg width="17"
                                         height="17"
                                         viewBox="0 0 24 24"
                                         fill="none"
                                         stroke="currentColor"
                                         stroke-width="2"
                                         stroke-linecap="round"
                                         stroke-linejoin="round"
                                         aria-hidden="true">

                                        <circle cx="9" cy="21" r="1"/>

                                        <circle cx="20" cy="21" r="1"/>

                                        <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/>

                                    </svg>

                                    <span class="desktop-label">
                                        Tambah ke Keranjang
                                    </span>

                                    <span class="mobile-label">
                                        Tambah
                                    </span>

                                </button>

                            </form>

                        <?php elseif ($user === null): ?>

                            <a class="pill pink choose"
                               href="auth/login.php">

                                <span class="desktop-label">
                                    Masuk untuk Menyewa
                                </span>

                                <span class="mobile-label">
                                    Masuk
                                </span>

                            </a>

                        <?php else: ?>

                            <small style="color:var(--muted)">
                                Khusus akun penyewa
                            </small>

                        <?php endif; ?>

                    </div>

                </article>

            <?php endforeach; ?>

        </div>

        <p class="notice" <?= $previewItems ? 'hidden' : '' ?>>

            Belum ada perlengkapan di katalog.

        </p>

    </section>

    <!-- ==========================================
         KALKULATOR BIAYA
    =========================================== -->

    <section class="section" id="simulasi">

        <div class="panel calculator">

            <div class="calc-form">

                <h2>Hitung biaya sewa</h2>

                <div class="fields" id="fields">

                    <label>

                        Perlengkapan

                        <select id="product">

                            <?php foreach ($items as $item): ?>

                                <option value="<?= (int) $item['tarif'] ?>">

                                    <?= camporaText($item['nama']) ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                    </label>

                    <label>

                        Jumlah unit

                        <input type="number"
                               id="qty"
                               min="1"
                               step="1"
                               value="1"
                               required>

                    </label>

                    <label>

                        Mulai sewa

                        <input type="date"
                               id="start"
                               min="<?= camporaText($today) ?>"
                               value="<?= camporaText($today) ?>"
                               required>

                    </label>

                    <label>

                        Hari terakhir sewa

                        <input type="date"
                               id="end"
                               min="<?= camporaText($today) ?>"
                               value="<?= camporaText($today) ?>"
                               required>

                    </label>

                </div>

                <p class="calc-note">
                    Maksimal 3 hari.
                    Pengambilan mulai pukul 07.00 WIB.
                </p>

            </div>

            <div class="receipt"
                 aria-live="polite"
                 aria-atomic="true">

                <h3>Estimasi biaya</h3>

                <strong id="total">—</strong>

                <p id="breakdown"></p>

                <p id="due"></p>

                <p style="margin-top:10px;font-size:12px;">
                    Biaya ini merupakan estimasi.
                    Ketersediaan perlengkapan dan total pembayaran
                    diperiksa kembali saat checkout.
                </p>

            </div>

        </div>

    </section>

    <!-- ==========================================
         CARA RESERVASI
    =========================================== -->

    <section class="section" id="panduan">

        <div class="section-head">

            <div>

                <h2>Cara reservasi</h2>

                <p>
                    Tiga langkah mudah untuk memulai petualanganmu.
                </p>

            </div>

        </div>

        <div class="steps">

            <article class="step">

                <span class="step-number">1</span>

                <h3>Pilih perlengkapan</h3>

                <p>
                    Masukkan alat atau paket ke keranjang,
                    lalu tentukan jumlah unit dan tanggal sewa
                    saat checkout.
                </p>

            </article>

            <article class="step">

                <span class="step-number">2</span>

                <h3>Bayar dan tunggu konfirmasi</h3>

                <p>
                    Selesaikan pembayaran QRIS simulasi
                    dalam 15 menit.
                    Setelah pembayaran berhasil,
                    tunggu persetujuan admin.
                </p>

            </article>

            <article class="step">

                <span class="step-number">3</span>

                <h3>Ambil alat di loket</h3>

                <p>
                    Tunjukkan kode booking yang sudah dikonfirmasi.
                    Pengambilan dimulai pukul 07.00 WIB
                    pada tanggal sewa.
                </p>

            </article>

        </div>

    </section>

    <!-- ==========================================
         PREVIEW ARTIKEL
    =========================================== -->

    <section class="section" id="artikel">

        <div class="section-head">

            <div>

                <h2>Artikel &amp; Tips Camping</h2>

                <p>
                    Inspirasi sebelum memulai petualanganmu.
                </p>

            </div>

            <a class="pill outline"
               href="artikel/index.php">

                Lihat Semua →

            </a>

        </div>

        <div class="article-grid">

            <?php foreach ($articles as $article): ?>

                <?php
                $cover = camporaCover($article['gambar_sampul']);
                ?>

                <a class="article-card"
                   href="artikel/detail.php?slug=<?= camporaText(rawurlencode($article['slug'])) ?>">

                    <div class="article-cover">

                        <?php if ($cover !== ''): ?>

                            <img src="<?= camporaText($cover) ?>"
                                 alt="<?= camporaText($article['judul']) ?>"
                                 loading="lazy">

                        <?php else: ?>

                            <svg viewBox="0 0 24 24"
                                 fill="none"
                                 stroke="currentColor"
                                 stroke-width="1.5"
                                 aria-hidden="true">

                                <path d="m3 20 7-13 4 7 3-5 5 11z"/>

                                <circle cx="17" cy="5" r="2"/>

                            </svg>

                        <?php endif; ?>

                        <span class="article-tag">
                            Camping Tips
                        </span>

                    </div>

                    <div class="article-body">

                        <?php if (!empty($article['diterbitkan_pada'])): ?>

                            <small>

                                <?= camporaText(
                                    date(
                                        'd/m/Y',
                                        strtotime($article['diterbitkan_pada'])
                                    )
                                ) ?>

                            </small>

                        <?php endif; ?>

                        <h3>
                            <?= camporaText($article['judul']) ?>
                        </h3>

                        <p>
                            <?= camporaText(
                                camporaExcerpt($article['isi'])
                            ) ?>
                        </p>

                        <span class="article-more">
                            Baca Artikel →
                        </span>

                    </div>

                </a>

            <?php endforeach; ?>

        </div>

        <?php if (!$articles): ?>

            <p class="notice">
                Belum ada artikel terbit.
            </p>

        <?php endif; ?>

    </section>

</main>

<!-- ==============================================
     FOOTER PUBLIK
=============================================== -->

<?php
require __DIR__ . '/includes/publik/footer.php';
?>

<!-- ==============================================
     JAVASCRIPT KALKULATOR
=============================================== -->

<script>

(() => {

    const product = document.getElementById('product');
    const qty = document.getElementById('qty');
    const start = document.getElementById('start');
    const end = document.getElementById('end');

    const total = document.getElementById('total');
    const breakdown = document.getElementById('breakdown');
    const due = document.getElementById('due');

    const day = 86400000;

    const rupiah = new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0
    });

    function updateEstimate() {

        // Tanggal akhir tidak boleh sebelum tanggal mulai.

        end.min = start.value || start.min;

        // Maksimal penyewaan tiga hari.

        if (Number.isFinite(start.valueAsNumber)) {

            end.max = new Date(
                start.valueAsNumber + 2 * day
            ).toISOString().slice(0, 10);

            if (end.value < end.min) {
                end.value = end.min;
            }

            if (end.value > end.max) {
                end.value = end.max;
            }

        } else {

            end.removeAttribute('max');
        }

        const hasProduct = product.selectedIndex >= 0;

        if (
            !hasProduct ||
            !qty.validity.valid ||
            !start.validity.valid ||
            !end.validity.valid
        ) {

            total.textContent = '—';

            breakdown.textContent = hasProduct
                ? 'Periksa jumlah unit dan rentang tanggal sewa.'
                : 'Belum ada perlengkapan untuk dihitung.';

            due.textContent = '';

            return;
        }

        const days = (
            end.valueAsNumber - start.valueAsNumber
        ) / day + 1;

        const units = qty.valueAsNumber;
        const rate = Number(product.value);

        if (
            !Number.isInteger(days) ||
            days < 1 ||
            days > 3 ||
            !Number.isSafeInteger(units) ||
            units < 1 ||
            !Number.isSafeInteger(rate * units * days)
        ) {

            total.textContent = '—';

            breakdown.textContent =
                'Jumlah atau durasi sewa tidak valid.';

            due.textContent = '';

            return;
        }

        const returnDate = new Date(
            end.valueAsNumber + day
        );

        total.textContent = rupiah.format(
            rate * units * days
        );

        breakdown.textContent =
            `${rupiah.format(rate)} × ${units} unit × ${days} hari`;

        due.textContent =
            'Batas kembali: ' +

            returnDate.toLocaleDateString('id-ID', {
                day: 'numeric',
                month: 'long',
                year: 'numeric',
                timeZone: 'UTC'
            }) +

            ', pukul 07.00 WIB.';
    }

    document.getElementById('fields')
        .addEventListener('input', updateEstimate);

    document.getElementById('fields')
        .addEventListener('change', updateEstimate);

    updateEstimate();

})();

</script>
<?php
require_once __DIR__
    . '/includes/publik/detail-produk.php';
?>

</body>
</html>
</body>
</html>