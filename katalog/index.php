<?php
declare(strict_types=1);

$root = dirname(__DIR__);

require_once $root . '/includes/init.php';
require_once $root . '/includes/user/keranjang.php';

$base = defined('CAMPORA_BASE_URL')
    ? rtrim(CAMPORA_BASE_URL, '/')
    : '/campora';

$user = $_SESSION['pengguna'] ?? null;
$role = $user['role'] ?? '';

$items = [];
$categories = [];
$stokAlat = [];
$stokPaket = [];

$stokTersedia = false;
$error = '';

$flashKeranjang = $_SESSION['flash_keranjang'] ?? null;
unset($_SESSION['flash_keranjang']);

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

function camporaRupiah($value): string
{
    return 'Rp' . number_format(
        (float) $value,
        0,
        ',',
        '.'
    );
}

function camporaGearIcon(array $item): string
{
    if ($item['jenis_reservasi'] === 'paket') {
        return '🎒';
    }

    $name = strtolower(
        $item['kategori'] . ' ' . $item['nama']
    );

    foreach ([
        'tenda'      => '⛺',
        'matras'     => '🛏️',
        'tidur'      => '🛏️',
        'lamp'       => '🏮',
        'penerangan' => '🏮',
        'masak'      => '🍳',
        'kompor'     => '🍳',
        'tas'        => '🎒',
        'carrier'    => '🎒',
        'kursi'      => '🪑',
    ] as $keyword => $icon) {

        if (str_contains($name, $keyword)) {
            return $icon;
        }
    }

    return '🎒';
}

// ==================================================
// AMBIL DATA KATALOG
// ==================================================

try {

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

        JOIN kategori k
            ON k.id_kategori = a.id_kategori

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

        if ($row['jenis_reservasi'] === 'alat') {

            $categories[] = $row['kategori'];
        }
    }

    $categories = array_values(
        array_unique($categories)
    );

    sort($categories);

} catch (mysqli_sql_exception $e) {

    error_log($e->getMessage());

    $error = 'Katalog belum dapat ditampilkan.';
}

// ==================================================
// HITUNG STOK ALAT HARI INI
// ==================================================

try {

    $tanggalStok = date('Y-m-d');

    $stmt = $koneksi->prepare("

        SELECT
            ua.id_alat,
            COUNT(*) AS stok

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

    $stmt->bind_param(
        'ss',
        $tanggalStok,
        $tanggalStok
    );

    $stmt->execute();

    foreach (
        $stmt->get_result()->fetch_all(MYSQLI_ASSOC)
        as $row
    ) {

        $stokAlat[(int) $row['id_alat']] =
            (int) $row['stok'];
    }

    $stmt->close();

    // ==============================================
    // RESERVASI AKTIF YANG BELUM MEMILIKI ALOKASI
    // ==============================================

    $stmt = $koneksi->prepare("

        SELECT

            kebutuhan.id_alat,

            SUM(
                GREATEST(
                    kebutuhan.jumlah
                    - COALESCE(x.jumlah, 0),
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

            ON r.id_reservasi =
                kebutuhan.id_reservasi

        LEFT JOIN (

            SELECT
                au.id_detail,
                ua.id_alat,
                COUNT(*) AS jumlah

            FROM alokasi_unit au

            JOIN unit_alat ua
                ON ua.id_unit = au.id_unit

            WHERE au.dilepas_pada IS NULL

            GROUP BY
                au.id_detail,
                ua.id_alat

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

    $stmt->bind_param(
        'ss',
        $tanggalStok,
        $tanggalStok
    );

    $stmt->execute();

    foreach (
        $stmt->get_result()->fetch_all(MYSQLI_ASSOC)
        as $row
    ) {

        $id = (int) $row['id_alat'];

        $stokAlat[$id] = max(
            0,
            ($stokAlat[$id] ?? 0)
            - (int) $row['kurang']
        );
    }

    $stmt->close();

    // ==============================================
    // HITUNG STOK PAKET
    // ==============================================

    $komposisi = $koneksi->query("

        SELECT
            id_paket,
            id_alat,
            jumlah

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

        $stokPaket[$idPaket] =
            isset($stokPaket[$idPaket])

            ? min(
                $stokPaket[$idPaket],
                $kapasitas
            )

            : $kapasitas;
    }

    $stokTersedia = true;

} catch (mysqli_sql_exception $e) {

    error_log($e->getMessage());
}

// ==================================================
// JUMLAH KATALOG
// ==================================================

$totalAlat = 0;
$totalPaket = 0;

foreach ($items as $item) {

    if ($item['jenis_reservasi'] === 'alat') {

        $totalAlat++;

    } else {

        $totalPaket++;
    }
}

$cartToken = $role === 'user'
    ? keranjangToken()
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

    <meta
        name="theme-color"
        content="#142030"
    >

    <title>Katalog Alat Camping | CAMPORA</title>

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

            line-height: 1.55;
        }

        h1,
        h2,
        h3,
        p,
        form {
            margin: 0;
        }

        a {
            color: inherit;
            text-decoration: none;
        }

        button,
        input,
        select {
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
           HEADER
        ========================================== */

        .catalog-header {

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

        .catalog-header::before {

            content: '';

            position: absolute;
            inset: 0;
            z-index: -1;

            background:
                linear-gradient(
                    90deg,
                    #142030f5,
                    #142030d9 50%,
                    #14203066
                ),
                url("../assets/img/hero-campora.png")
                center 55% / cover no-repeat;
        }

        .catalog-heading {

            padding-top: 46px;

            max-width: 740px;
        }

        .breadcrumb {

            display: flex;
            align-items: center;
            flex-wrap: wrap;

            gap: 10px;

            margin-bottom: 18px;

            color: #d4d9df;

            font-size: 13px;
        }

        .breadcrumb a:hover {
            color: #ffd0df;
        }

        .catalog-heading h1 {

            font-size: clamp(
                36px,
                5vw,
                65px
            );

            line-height: 1.1;

            font-weight: 850;
            letter-spacing: -.045em;
        }

        .catalog-heading h1 span {
            color: #ffd0df;
        }

        .catalog-heading p {

            margin-top: 14px;

            color: #e0e5eb;

            font-size: 16px;

            max-width: 570px;
        }

        /* ==========================================
           KONTEN UTAMA
        ========================================== */

        .catalog-main {

            min-height: 500px;

            padding: 36px 0 65px;
        }

        /* ==========================================
           FILTER DAN PENCARIAN
        ========================================== */

        .filter-panel {

            padding: 23px;

            margin-bottom: 25px;

            border: 1px solid var(--border);
            border-radius: 24px;

            background: var(--card);

            box-shadow: var(--clay);
        }

        .search-row {

            display: grid;

            grid-template-columns:
                minmax(0, 1fr) 220px 220px;

            gap: 14px;
        }

        .search-box {
            position: relative;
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

        .search-box input,
        .filter-select {

            width: 100%;
            height: 47px;

            border: 1px solid #d9cdc2;
            border-radius: 13px;

            color: var(--ink);
            background: #fffdf9;

            font-size: 14px;
        }

        .search-box input {
            padding: 10px 14px 10px 46px;
        }

        .filter-select {
            padding: 10px 14px;
        }

        .search-box input:focus,
        .filter-select:focus {

            outline: none;

            border-color: var(--plum);

            box-shadow: 0 0 0 3px #73255312;
        }

        .filter-bottom {

            display: flex;
            align-items: center;
            justify-content: space-between;

            gap: 15px;

            margin-top: 20px;

            flex-wrap: wrap;
        }

        .filters {

            display: flex;
            align-items: center;
            flex-wrap: wrap;

            gap: 8px;
        }

        .filters button {

            display: inline-flex;
            align-items: center;

            gap: 8px;

            padding: 9px 16px;

            border: 1px solid var(--border);
            border-radius: 999px;

            color: var(--ink);
            background: var(--paper);

            font-size: 13px;
            font-weight: 700;

            transition:
                background .2s ease,
                color .2s ease;
        }

        .filters button[aria-pressed="true"] {

            color: #ffffff;
            background: var(--plum);
            border-color: var(--plum);
        }

        .filter-count {

            display: grid;
            place-items: center;

            min-width: 21px;
            height: 21px;

            padding-inline: 5px;

            border-radius: 999px;

            background: #73255312;

            font-size: 11px;
        }

        .filters button[aria-pressed="true"]
        .filter-count {
            background: #ffffff25;
        }

        .reset-filter {

            border: 0;

            color: var(--plum);
            background: transparent;

            font-size: 13px;
            font-weight: 750;
        }

        .reset-filter:hover {
            text-decoration: underline;
        }

        /* ==========================================
           INFORMASI HASIL
        ========================================== */

        .catalog-info {

            display: flex;
            align-items: center;
            justify-content: space-between;

            flex-wrap: wrap;

            gap: 10px;

            margin-bottom: 17px;
        }

        .result-count {

            color: var(--muted);

            font-size: 14px;
        }

        .result-count strong {
            color: var(--ink);
        }

        .stock-note {

            display: flex;
            align-items: flex-start;

            gap: 9px;

            padding: 13px 16px;

            margin-bottom: 23px;

            border: 1px solid var(--border);
            border-radius: 13px;

            color: var(--muted);
            background: #fff8f170;

            font-size: 12px;
        }

        .stock-note svg {

            flex-shrink: 0;

            width: 17px;
            height: 17px;

            color: var(--plum);
        }

        /* ==========================================
           CARD KATALOG
        ========================================== */

        .catalog-grid {

            display: grid;

            grid-template-columns:
                repeat(3, minmax(0, 1fr));

            gap: 22px;
        }

        .gear-card {

            display: flex;
            flex-direction: column;

            min-width: 0;

            padding: 13px;

            border: 1px solid var(--border);
            border-radius: 24px;

            background: var(--card);

            box-shadow: var(--clay);

            transition:
                transform .2s ease,
                box-shadow .2s ease;
        }

        .gear-card:hover {

            transform: translateY(-4px);

            box-shadow:
                inset 1px 2px 2px #ffffffde,
                0 13px 24px #43293d1c;
        }

        .gear-art {

            position: relative;

            display: grid;
            place-items: center;

            min-height: 185px;

            overflow: hidden;

            border-radius: 17px;

            background: radial-gradient(
                circle at 30% 20%,
                #fff6e9,
                #dfcfbf
            );
        }

        .gear-card:nth-child(3n + 2) .gear-art {

            background: radial-gradient(
                circle at 30% 20%,
                #eff7f2,
                #b7c9ca
            );
        }

        .gear-card:nth-child(3n) .gear-art {

            background: radial-gradient(
                circle at 30% 20%,
                #fff1eb,
                #e1bdc6
            );
        }

        .gear-icon {

            font-size: 77px;

            filter:
                drop-shadow(
                    0 9px 5px #43293d25
                );
        }

        .gear-type {

            position: absolute;

            top: 12px;
            left: 12px;

            padding: 5px 10px;

            border-radius: 999px;

            color: var(--plum);
            background: #fff8f1e8;

            font-size: 10px;
            font-weight: 800;
        }

        .gear-info {

            padding: 17px 6px 12px;

            flex: 1;
        }

        .gear-category {

            color: var(--plum);

            font-size: 12px;
            font-weight: 750;
        }

        .gear-info h2 {

            margin-top: 5px;

            font-size: 21px;
            font-weight: 800;

            letter-spacing: -.025em;

            line-height: 1.35;
        }

        .gear-description {

            margin-top: 7px;

            color: var(--muted);

            font-size: 13px;

            min-height: 42px;

            display: -webkit-box;

            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;

            overflow: hidden;
        }

        /* ==========================================
           INFORMASI STOK
        ========================================== */

        .stock-label {

            display: inline-flex;
            align-items: center;

            gap: 6px;

            margin-top: 13px;

            padding: 5px 10px;

            border-radius: 999px;

            color: #23633b;
            background: #e2f2e6;

            font-size: 11px;
            font-weight: 750;
        }

        .stock-label::before {

            content: '';

            width: 6px;
            height: 6px;

            border-radius: 50%;

            background: currentColor;
        }

        .stock-label.empty {

            color: #9c2848;
            background: #ffe1e5;
        }

        .stock-label.unknown {

            color: #655b60;
            background: #eee4dc;
        }

        /* ==========================================
           HARGA DAN TOMBOL KERANJANG
        ========================================== */

        .gear-bottom {

            display: flex;
            align-items: center;
            justify-content: space-between;

            flex-wrap: wrap;

            gap: 12px;

            padding: 9px 6px 6px;
        }

        .gear-price {

            display: flex;
            align-items: baseline;

            gap: 4px;
        }

        .gear-price strong {

            font-size: 18px;
            font-weight: 850;
        }

        .gear-price small {

            color: var(--muted);

            font-size: 11px;
        }

        .cart-button {

            display: inline-flex;
            align-items: center;
            justify-content: center;

            gap: 7px;

            min-height: 42px;

            padding: 10px 14px;

            border: 1px solid #ff9bb8;
            border-radius: 999px;

            color: var(--ink);

            background: linear-gradient(
                155deg,
                #ff9bb8,
                #ff5c8d 75%
            );

            box-shadow:
                inset 0 2px 2px #ffc4d6,
                inset 0 -2px 3px #9b31594d,
                0 4px 10px #73255322;

            font-size: 12px;
            font-weight: 800;

            transition:
                filter .2s ease,
                transform .2s ease;
        }

        .cart-button:hover {
            filter: brightness(1.06);
        }

        .cart-button:active {
            transform: scale(.97);
        }

        .cart-button svg {

            width: 17px;
            height: 17px;

            flex-shrink: 0;
        }

        .role-note {

            color: var(--muted);

            font-size: 12px;
        }

        /* ==========================================
           NOTIFIKASI
        ========================================== */

        .flash {

            padding: 14px 18px;

            margin-bottom: 20px;

            border-radius: 14px;

            font-size: 14px;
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

        /* ==========================================
           EMPTY STATE
        ========================================== */

        .empty-state {

            padding: 65px 20px;

            border: 1px dashed #d7c5b7;
            border-radius: 25px;

            background: #fff8f180;

            text-align: center;
        }

        .empty-icon {

            display: grid;
            place-items: center;

            width: 70px;
            height: 70px;

            margin: 0 auto 18px;

            border-radius: 20px;

            color: var(--plum);
            background: #f7d6e2;
        }

        .empty-icon svg {

            width: 32px;
            height: 32px;
        }

        .empty-state h2 {

            font-size: 21px;

            font-weight: 800;
        }

        .empty-state p {

            margin-top: 8px;

            color: var(--muted);

            font-size: 14px;
        }

        .empty-state button {

            margin-top: 20px;

            padding: 10px 20px;

            border: 0;
            border-radius: 999px;

            color: #fff8f1;
            background: var(--plum);

            font-size: 13px;
            font-weight: 750;
        }

        /* ==========================================
           RESPONSIVE
        ========================================== */

        @media (max-width: 900px) {

            .catalog-grid {

                grid-template-columns:
                    repeat(2, minmax(0, 1fr));
            }

            .search-row {

                grid-template-columns:
                    repeat(2, minmax(0, 1fr));
            }

            .search-box {
                grid-column: 1 / -1;
            }

            .catalog-heading {
                padding-top: 35px;
            }
        }

        @media (max-width: 600px) {

            .wrap {
                width: calc(100% - 32px);
            }

            .catalog-header {
                padding: 16px 0 38px;
            }

            .catalog-heading {
                padding-top: 30px;
            }

            .catalog-heading p {
                font-size: 14px;
            }

            .catalog-main {
                padding-top: 24px;
            }

            .filter-panel {

                padding: 15px;

                border-radius: 19px;
            }

            .search-row {
                grid-template-columns: 1fr;
            }

            .filters button {

                padding: 8px 11px;

                font-size: 12px;
            }

            .catalog-grid {

                grid-template-columns: 1fr;

                gap: 17px;
            }

            .gear-art {
                min-height: 180px;
            }

            .gear-bottom form {
                margin-left: auto;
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
    /* ==========================================
   RESPONSIVE KATALOG - 3 CARD PER BARIS
========================================== */

@media (max-width: 900px) {

    .catalog-grid {
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 14px;
    }

    .gear-card {
        padding: 10px;
        border-radius: 18px;
    }

    .gear-art {
        min-height: 135px;
    }

    .gear-icon {
        font-size: 55px;
    }

    .gear-info h2 {
        font-size: 17px;
    }

    .gear-bottom {
        flex-direction: column;
        align-items: stretch;
        gap: 10px;
    }

    .gear-bottom form {
        width: 100%;
        margin: 0;
    }

    .cart-button {
        width: 100%;
    }
}

/* ==========================================
   TAMPILAN HP
========================================== */

@media (max-width: 600px) {

    .catalog-main.wrap {
        width: calc(100% - 20px);
    }

    .catalog-grid {
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 8px;
    }

    .gear-card {
        padding: 5px;
        border-radius: 13px;
    }

    .gear-card:hover {
        transform: none;
    }

    .gear-art {
        min-height: 0;
        aspect-ratio: 1 / 1;
        border-radius: 10px;
    }

    .gear-icon {
        font-size: clamp(30px, 10vw, 48px);
    }

    .gear-type {
        top: 5px;
        left: 5px;
        padding: 3px 5px;
        font-size: 8px;
    }

    .gear-info {
        padding: 9px 3px 5px;
    }

    .gear-category {
        display: block;
        font-size: 9px;
        line-height: 1.4;
        overflow-wrap: anywhere;
    }

    .gear-info h2 {
        font-size: 12px;
        line-height: 1.4;
        letter-spacing: -.02em;
        overflow-wrap: anywhere;
    }

    /* Deskripsi disembunyikan khusus HP */

    .gear-description {
        display: none;
    }

    /* Informasi stok */

    .stock-label {
        margin-top: 8px;
        padding: 4px 5px;
        font-size: 9px;
        line-height: 1.4;
        border-radius: 8px;
    }

    .stock-label::before {
        display: none;
    }

    /* Harga */

    .gear-bottom {
        flex-direction: column;
        align-items: stretch;
        gap: 7px;
        padding: 5px 3px 3px;
    }

    .gear-price {
        display: flex;
        flex-direction: column;
        align-items: flex-start;
        gap: 0;
    }

    .gear-price strong {
        font-size: clamp(10px, 3.2vw, 14px);
        overflow-wrap: anywhere;
    }

    .gear-price small {
        font-size: 9px;
    }

    .gear-bottom form {
        width: 100%;
        margin: 0;
    }

    /* Tombol keranjang */

    .cart-button {
        width: 100%;
        min-height: 36px;
        padding: 7px 3px;
        gap: 3px;
        font-size: 10px;
        line-height: 1.3;
        text-align: center;
        white-space: normal;
    }

    .cart-button svg {
        width: 12px;
        height: 12px;
    }

    /* Khusus tombol tambah keranjang user */

    button.cart-button {
        font-size: 0;
    }

    button.cart-button::after {
        content: 'Tambah';
        font-size: 10px;
        font-weight: 800;
    }

    .role-note {
        font-size: 9px;
    }
}
    </style>

</head>

<body id="atas">

<!-- ==============================================
     HEADER PUBLIK
=============================================== -->

<header class="catalog-header">

    <div class="wrap">

        <?php

        require $root . '/includes/publik/navbar.php';

        ?>

        <div class="catalog-heading">

            <div class="breadcrumb">

                <a href="<?= camporaText(
                    $base . '/index.php'
                ) ?>">

                    Beranda

                </a>

                <span>›</span>

                <span>Katalog</span>

            </div>

            <h1>

                Perlengkapan untuk<br>

                <span>petualanganmu.</span>

            </h1>

            <p>

                Temukan berbagai alat dan paket camping
                sesuai kebutuhan perjalananmu.

                Pilih perlengkapan, masukkan ke keranjang,
                dan tentukan jadwal penyewaan.

            </p>

        </div>

    </div>

</header>

<!-- ==============================================
     KONTEN KATALOG
=============================================== -->

<main class="wrap catalog-main">

    <?php if ($error !== ''): ?>

        <div class="flash flash-error" role="alert">

            <?= camporaText($error) ?>

        </div>

    <?php endif; ?>

    <?php if (is_array($flashKeranjang)): ?>

        <div
            class="flash <?= (
                $flashKeranjang['tipe'] ?? ''
            ) === 'success'
                ? 'flash-success'
                : 'flash-error' ?>"

            role="status"
        >

            <?= camporaText(
                $flashKeranjang['pesan'] ?? ''
            ) ?>

        </div>

    <?php endif; ?>

    <!-- ==========================================
         FILTER KATALOG
    =========================================== -->

    <section
        class="filter-panel"
        aria-label="Filter katalog"
    >

        <div class="search-row">

            <!-- PENCARIAN -->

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
                    id="searchInput"
                    placeholder="Cari tenda, matras, lampu..."
                    aria-label="Cari perlengkapan"
                    autocomplete="off"
                >

            </div>

            <!-- KATEGORI -->

            <select
                id="categoryFilter"
                class="filter-select"
                aria-label="Filter kategori"
            >

                <option value="">

                    Semua kategori

                </option>

                <?php foreach (
                    $categories as $category
                ): ?>

                    <option value="<?= camporaText(
                        $category
                    ) ?>">

                        <?= camporaText($category) ?>

                    </option>

                <?php endforeach; ?>

                <?php if ($totalPaket > 0): ?>

                    <option value="Paket">

                        Paket camping

                    </option>

                <?php endif; ?>

            </select>

            <!-- URUTKAN HARGA -->

            <select
                id="sortFilter"
                class="filter-select"
                aria-label="Urutkan katalog"
            >

                <option value="default">

                    Urutkan produk

                </option>

                <option value="lowest">

                    Harga terendah

                </option>

                <option value="highest">

                    Harga tertinggi

                </option>

                <option value="name">

                    Nama A–Z

                </option>

                <option value="stock">

                    Stok terbanyak

                </option>

            </select>

        </div>

        <div class="filter-bottom">

            <div
                class="filters"
                role="group"
                aria-label="Jenis perlengkapan"
            >

                <button
                    type="button"
                    data-filter="all"
                    aria-pressed="true"
                >

                    Semua

                    <span class="filter-count">

                        <?= count($items) ?>

                    </span>

                </button>

                <button
                    type="button"
                    data-filter="alat"
                    aria-pressed="false"
                >

                    Alat Satuan

                    <span class="filter-count">

                        <?= $totalAlat ?>

                    </span>

                </button>

                <button
                    type="button"
                    data-filter="paket"
                    aria-pressed="false"
                >

                    Paket

                    <span class="filter-count">

                        <?= $totalPaket ?>

                    </span>

                </button>

            </div>

            <button
                type="button"
                class="reset-filter"
                id="resetFilter"
            >

                Reset Filter

            </button>

        </div>

    </section>

    <!-- ==========================================
         JUMLAH HASIL
    =========================================== -->

    <div class="catalog-info">

        <p class="result-count" aria-live="polite">

            Menampilkan

            <strong id="visibleCount">

                <?= count($items) ?>

            </strong>

            dari <?= count($items) ?> perlengkapan

        </p>

        <p class="result-count">

            Harga sewa per hari

        </p>

    </div>

    <!-- INFORMASI STOK -->

    <div class="stock-note">

        <svg
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="1.8"
            aria-hidden="true"
        >

            <circle cx="12" cy="12" r="9"/>

            <path d="M12 11v5M12 8h.01"/>

        </svg>

        <span>

            Stok yang ditampilkan merupakan estimasi
            ketersediaan hari ini.

            Alat satuan dan paket menggunakan inventaris
            yang sama.

            Ketersediaan sesuai tanggal penyewaan
            diperiksa kembali saat checkout.

        </span>

    </div>

    <!-- ==========================================
         DAFTAR CARD KATALOG
    =========================================== -->

    <section
        class="catalog-grid"
        id="catalogGrid"
        aria-label="Daftar perlengkapan"
    >

        <?php foreach ($items as $index => $item): ?>

            <?php

            $idItem = (int) $item['id_item'];

            $jenis = $item['jenis_reservasi'];

            $stok = $jenis === 'paket'

                ? ($stokPaket[$idItem] ?? 0)

                : ($stokAlat[$idItem] ?? 0);

            $searchText = implode(' ', [

                $item['nama'],

                $item['kategori'],

                $item['deskripsi'] ?? '',

                $item['jenis'],

            ]);

            ?>

            <article

                class="gear-card"

                data-kind="<?= camporaText($jenis) ?>"

                data-category="<?= camporaText(
                    $item['kategori']
                ) ?>"

                data-name="<?= camporaText(
                    $item['nama']
                ) ?>"

                data-search="<?= camporaText(
                    $searchText
                ) ?>"

                data-price="<?= (float) $item['tarif'] ?>"

                data-stock="<?= $stokTersedia
                    ? $stok
                    : -1 ?>"

                data-order="<?= $index ?>"

            >

                <!-- GAMBAR PERLENGKAPAN -->

                <div class="gear-art">

                    <span class="gear-type">

                        <?= $jenis === 'paket'
                            ? 'Paket Camping'
                            : 'Alat Satuan' ?>

                    </span>

                    <span
                        class="gear-icon"
                        aria-hidden="true"
                    >

                        <?= camporaGearIcon($item) ?>

                    </span>

                </div>

                <!-- INFORMASI PERLENGKAPAN -->

                <div class="gear-info">

                    <span class="gear-category">

                        <?= camporaText(
                            $item['kategori']
                        ) ?>

                    </span>

                    <h2>

                        <?= camporaText(
                            $item['nama']
                        ) ?>

                    </h2>

                    <p class="gear-description">

                        <?= camporaText(
                            $item['deskripsi']
                            ?: 'Perlengkapan camping CAMPORA.'
                        ) ?>

                    </p>

                    <!-- STOK -->

                    <?php if (!$stokTersedia): ?>

                        <span class="stock-label unknown">

                            Stok belum tersedia informasinya

                        </span>

                    <?php elseif ($stok > 0): ?>

                        <span class="stock-label">

                            Stok hari ini:

                            <?= $stok ?>

                            <?= $jenis === 'paket'
                                ? 'paket'
                                : 'unit' ?>

                        </span>

                    <?php else: ?>

                        <span class="stock-label empty">

                            Stok hari ini habis

                        </span>

                    <?php endif; ?>

                </div>

                <!-- HARGA DAN KERANJANG -->

                <div class="gear-bottom">

                    <div class="gear-price">

                        <strong>

                            <?= camporaRupiah(
                                $item['tarif']
                            ) ?>

                        </strong>

                        <small>/ hari</small>

                    </div>

                    <?php if ($role === 'user'): ?>

                        <form

                            action="<?= camporaText(
                                $base
                                . '/user/keranjang/tambah.php'
                            ) ?>"

                            method="POST"

                        >

                            <input
                                type="hidden"
                                name="token"
                                value="<?= camporaText(
                                    $cartToken
                                ) ?>"
                            >

                            <input
                                type="hidden"
                                name="jenis"
                                value="<?= camporaText(
                                    $jenis
                                ) ?>"
                            >

                            <input
                                type="hidden"
                                name="id_item"
                                value="<?= $idItem ?>"
                            >

                            <input
                                type="hidden"
                                name="jumlah"
                                value="1"
                            >

                            <input
                                type="hidden"
                                name="asal"
                                value="katalog"
                            >

                            <button
                                type="submit"
                                class="cart-button"

                                aria-label="Tambahkan <?= camporaText(
                                    $item['nama']
                                ) ?> ke keranjang"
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

                                    <circle
                                        cx="9"
                                        cy="21"
                                        r="1"
                                    />

                                    <circle
                                        cx="19"
                                        cy="21"
                                        r="1"
                                    />

                                    <path
                                        d="M2 3h3l3 13h11l3-10H6"
                                    />

                                </svg>

                                Tambah ke Keranjang

                            </button>

                        </form>

                    <?php elseif ($user === null): ?>

                        <a

                            class="cart-button"

                            href="<?= camporaText(
                                $base . '/auth/login.php'
                            ) ?>"

                        >

                            Masuk untuk Menyewa

                        </a>

                    <?php else: ?>

                        <span class="role-note">

                            Khusus akun penyewa

                        </span>

                    <?php endif; ?>

                </div>

            </article>

        <?php endforeach; ?>

    </section>

    <!-- ==========================================
         JIKA HASIL PENCARIAN KOSONG
    =========================================== -->

    <div
        class="empty-state"
        id="emptyState"

        <?= count($items) > 0 ? 'hidden' : '' ?>
    >

        <div class="empty-icon">

            <svg
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="1.7"
                stroke-linecap="round"
                aria-hidden="true"
            >

                <circle cx="10" cy="10" r="6"/>

                <path d="m15 15 5 5"/>

                <path d="m8 8 4 4m0-4-4 4"/>

            </svg>

        </div>

        <h2>

            Perlengkapan tidak ditemukan

        </h2>

        <p>

            Coba kata kunci lain atau ubah filter
            pencarianmu.

        </p>

        <button
            type="button"
            id="emptyReset"
        >

            Tampilkan Semua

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
        document.getElementById('searchInput');

    const categoryFilter =
        document.getElementById('categoryFilter');

    const sortFilter =
        document.getElementById('sortFilter');

    const catalogGrid =
        document.getElementById('catalogGrid');

    const visibleCount =
        document.getElementById('visibleCount');

    const emptyState =
        document.getElementById('emptyState');

    const resetFilter =
        document.getElementById('resetFilter');

    const emptyReset =
        document.getElementById('emptyReset');

    const filterButtons = Array.from(
        document.querySelectorAll('[data-filter]')
    );

    const cards = Array.from(
        catalogGrid.querySelectorAll('.gear-card')
    );

    let activeFilter = 'all';

    // ==============================================
    // FILTER DAN PENCARIAN
    // ==============================================

    function updateCatalog() {

        const keyword = searchInput.value
            .trim()
            .toLocaleLowerCase('id-ID');

        const category = categoryFilter.value;

        let count = 0;

        cards.forEach(card => {

            const searchable = card.dataset.search
                .toLocaleLowerCase('id-ID');

            const matchSearch =
                searchable.includes(keyword);

            const matchType =
                activeFilter === 'all'

                || card.dataset.kind === activeFilter;

            const matchCategory =
                category === ''

                || card.dataset.category === category;

            const visible =

                matchSearch

                && matchType

                && matchCategory;

            card.hidden = !visible;

            if (visible) {
                count++;
            }

        });

        visibleCount.textContent = count;

        emptyState.hidden = count !== 0;

        catalogGrid.hidden = count === 0;

        sortCatalog();
    }

    // ==============================================
    // PENGURUTAN
    // ==============================================

    function sortCatalog() {

        const selectedSort = sortFilter.value;

        const sorted = [...cards];

        sorted.sort((a, b) => {

            const priceA = Number(a.dataset.price);

            const priceB = Number(b.dataset.price);

            const stockA = Number(a.dataset.stock);

            const stockB = Number(b.dataset.stock);

            switch (selectedSort) {

                case 'lowest':

                    return priceA - priceB;

                case 'highest':

                    return priceB - priceA;

                case 'name':

                    return a.dataset.name.localeCompare(
                        b.dataset.name,
                        'id'
                    );

                case 'stock':

                    return stockB - stockA;

                default:

                    return Number(a.dataset.order)

                        - Number(b.dataset.order);
            }

        });

        sorted.forEach(card => {

            catalogGrid.appendChild(card);

        });
    }

    // ==============================================
    // TOMBOL FILTER
    // ==============================================

    filterButtons.forEach(button => {

        button.addEventListener('click', () => {

            activeFilter = button.dataset.filter;

            categoryFilter.value = '';

            filterButtons.forEach(item => {

                item.setAttribute(

                    'aria-pressed',

                    String(item === button)

                );

            });

            updateCatalog();

        });

    });

    searchInput.addEventListener(

        'input',

        updateCatalog

    );

    categoryFilter.addEventListener(

        'change',

        () => {

            const category = categoryFilter.value;

            if (category === '') {

                activeFilter = 'all';

            } else {

                activeFilter = category === 'Paket'
                    ? 'paket'
                    : 'alat';
            }

            filterButtons.forEach(button => {

                button.setAttribute(

                    'aria-pressed',

                    String(
                        button.dataset.filter
                        === activeFilter
                    )

                );

            });

            updateCatalog();

        }

    );

    sortFilter.addEventListener(

        'change',

        updateCatalog

    );

    // ==============================================
    // RESET FILTER
    // ==============================================

    function resetCatalog() {

        searchInput.value = '';

        categoryFilter.value = '';

        sortFilter.value = 'default';

        activeFilter = 'all';

        filterButtons.forEach(button => {

            button.setAttribute(

                'aria-pressed',

                String(
                    button.dataset.filter === 'all'
                )

            );

        });

        updateCatalog();

    }

    resetFilter.addEventListener(

        'click',

        resetCatalog

    );

    emptyReset.addEventListener(

        'click',

        resetCatalog

    );

    updateCatalog();

})();

</script>

</body>

</html>