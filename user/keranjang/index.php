<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);

require_once $root . '/includes/akses.php';
require_once $root . '/includes/user/keranjang.php';

$user = wajibRole($koneksi, ['user']);

$idPengguna = (int) $user['id_pengguna'];

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// ==================================================
// FUNGSI PENDUKUNG
// ==================================================

function cartEscape($value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function cartRupiah($value): string
{
    return 'Rp' . number_format(
        (float) $value,
        0,
        ',',
        '.'
    );
}

function cartIcon(array $item): string
{
    if ($item['jenis'] === 'paket') {
        return '🎒';
    }

    $nama = strtolower($item['nama']);

    foreach ([
        'tenda' => '⛺',
        'matras' => '🛏️',
        'tidur' => '🛏️',
        'lamp' => '🏮',
        'kompor' => '🍳',
        'masak' => '🍳',
        'tas' => '🎒',
    ] as $kata => $ikon) {
        if (strpos($nama, $kata) !== false) {
            return $ikon;
        }
    }

    return '🎒';
}

// ==================================================
// MENGAMBIL DATA KERANJANG
// ==================================================

$items = keranjangDaftar($koneksi, $idPengguna);

$itemMap = [];

foreach ($items as $item) {
    $itemMap[(int) $item['id_detail_keranjang']] = $item;
}

// ==================================================
// PROSES TAMBAH, KURANG, DAN HAPUS
// ==================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!keranjangTokenValid($_POST['token'] ?? null)) {
        http_response_code(403);
        exit('Token keamanan tidak valid. Muat ulang halaman.');
    }

    $aksi = $_POST['aksi'] ?? '';

    // Menyimpan pilihan checkbox ketika jumlah diubah.
    $pilihanPost = $_POST['pilihan'] ?? [];

    if (!is_array($pilihanPost)) {
        $pilihanPost = [];
    }

    $pilihanValid = [];

    foreach ($pilihanPost as $nilai) {

        $idPilihan = filter_var(
            $nilai,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if (
            $idPilihan !== false
            && isset($itemMap[$idPilihan])
            && (int) $itemMap[$idPilihan]['aktif'] === 1
        ) {
            $pilihanValid[$idPilihan] = true;
        }
    }

    $_SESSION['pilihan_keranjang'][$idPengguna] = [];

    foreach ($itemMap as $id => $item) {

        $_SESSION['pilihan_keranjang'][$idPengguna][$id] =
            isset($pilihanValid[$id]);
    }

    try {

        if (
            !is_string($aksi)
            || !preg_match(
                '/^(tambah|kurang|hapus):([1-9][0-9]*)$/D',
                $aksi,
                $matches
            )
        ) {
            throw new DomainException(
                'Permintaan tidak valid.'
            );
        }

        $jenisAksi = $matches[1];
        $idDetail = (int) $matches[2];

        // Memastikan barang milik pengguna yang login.
        if (!isset($itemMap[$idDetail])) {
            throw new DomainException(
                'Barang tidak ditemukan dalam keranjang.'
            );
        }

        $item = $itemMap[$idDetail];

        $jumlahLama = (int) $item['jumlah'];

        switch ($jenisAksi) {

            case 'tambah':

                if ((int) $item['aktif'] !== 1) {
                    throw new DomainException(
                        'Perlengkapan sudah tidak tersedia.'
                    );
                }

                keranjangUbahJumlah(
                    $koneksi,
                    $idPengguna,
                    $idDetail,
                    $jumlahLama + 1
                );

                break;

            case 'kurang':

                if ($jumlahLama > 1) {

                    keranjangUbahJumlah(
                        $koneksi,
                        $idPengguna,
                        $idDetail,
                        $jumlahLama - 1
                    );
                }

                break;

            case 'hapus':

                keranjangHapus(
                    $koneksi,
                    $idPengguna,
                    $idDetail
                );

                unset(
                    $_SESSION['pilihan_keranjang']
                    [$idPengguna][$idDetail]
                );

                $_SESSION['flash_cart'] = [
                    'tipe' => 'success',
                    'pesan' => 'Barang berhasil dihapus dari keranjang.'
                ];

                break;
        }

    } catch (InvalidArgumentException | DomainException $e) {

        $_SESSION['flash_cart'] = [
            'tipe' => 'error',
            'pesan' => $e->getMessage()
        ];

    } catch (Throwable $e) {

        error_log($e->getMessage());

        $_SESSION['flash_cart'] = [
            'tipe' => 'error',
            'pesan' => 'Terjadi kesalahan. Silakan coba kembali.'
        ];
    }

    header('Location: index.php', true, 303);
    exit;
}

// ==================================================
// NOTIFIKASI
// ==================================================

$flash = $_SESSION['flash_cart'] ?? null;

unset($_SESSION['flash_cart']);

// ==================================================
// RINGKASAN KERANJANG
// ==================================================

$totalBarang = 0;
$totalDipilih = 0;
$totalHarian = 0;

$pilihanTersimpan =
    $_SESSION['pilihan_keranjang'][$idPengguna] ?? [];

foreach ($items as &$item) {

    $id = (int) $item['id_detail_keranjang'];

    $aktif = (int) $item['aktif'] === 1;

    $item['dipilih'] = $aktif
        && ($pilihanTersimpan[$id] ?? true);

    $totalBarang += (int) $item['jumlah'];

    if ($item['dipilih']) {

        $totalDipilih += (int) $item['jumlah'];

        $totalHarian +=
            (int) $item['tarif_harian']
            * (int) $item['jumlah'];
    }
}

unset($item);
?>

<!doctype html>
<html lang="id">

<head>

    <meta charset="utf-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1">

    <meta name="theme-color" content="#142030">

    <title>Keranjang Saya | CAMPORA</title>

    <style>

        :root {
            --ink: #142030;
            --sea: #1e3442;
            --plum: #732553;
            --pink: #ff5c8d;
            --paper: #f7eee6;
            --card: #fff8f1;
            --muted: #655b60;
            --border: #e7d8cc;

            --clay:
                inset 1px 2px 2px #ffffffde,
                inset -2px -3px 5px #b99b8433,
                0 7px 18px #43293d12;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;

            display: flex;
            flex-direction: column;

            color: var(--ink);
            background: var(--paper);

            font-family:
                "Plus Jakarta Sans",
                "Segoe UI",
                Arial,
                sans-serif;

            line-height: 1.5;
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

        button:disabled {
            cursor: not-allowed;
            opacity: .45;
        }

        :focus-visible {
            outline: 3px solid var(--pink);
            outline-offset: 3px;
        }

        /* ========================================
           HALAMAN
        ======================================== */

        .cart-page {
            flex: 1;

            width: min(1180px, calc(100% - 40px));

            margin: 36px auto 55px;
        }

        .breadcrumb {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;

            margin-bottom: 18px;

            color: var(--muted);
            font-size: 14px;
        }

        .breadcrumb a:hover {
            color: var(--plum);
        }

        .page-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 15px;

            margin-bottom: 28px;
        }

        .page-heading h1 {
            font-size: clamp(30px, 4vw, 44px);
            letter-spacing: -.05em;
            line-height: 1.2;
        }

        .page-heading p {
            margin-top: 8px;
            color: var(--muted);
        }

        .heading-icon {
            display: inline-flex;
            align-items: center;
            gap: 12px;
        }

        .heading-icon svg {
            width: 35px;
            height: 35px;
            color: var(--plum);
        }

        /* ========================================
           TOMBOL
        ======================================== */

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;

            min-height: 43px;
            padding: 11px 19px;

            border: 1px solid transparent;
            border-radius: 999px;

            font-size: 14px;
            font-weight: 750;

            transition:
                transform .18s ease,
                filter .18s ease;
        }

        .btn:not(:disabled):hover {
            transform: translateY(-2px);
            filter: brightness(1.04);
        }

        .btn-pink {
            color: var(--ink);

            background: linear-gradient(
                155deg,
                #ff9bb8,
                var(--pink) 75%
            );

            box-shadow:
                inset 0 2px 2px #ffc4d6,
                inset 0 -2px 3px #9b31594d,
                0 4px 12px #32102322;
        }

        .btn-outline {
            color: var(--ink);
            background: var(--card);
            border-color: #d8c6b8;
        }

        /* ========================================
           NOTIFIKASI
        ======================================== */

        .flash {
            margin-bottom: 20px;
            padding: 14px 18px;
            border-radius: 14px;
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

        /* ========================================
           LAYOUT KERANJANG
        ======================================== */

        .cart-layout {
            display: grid;

            grid-template-columns:
                minmax(0, 1fr) 340px;

            align-items: start;
            gap: 24px;
        }

        .cart-list {
            min-width: 0;

            border: 1px solid var(--border);
            border-radius: 25px;

            background: var(--card);
            box-shadow: var(--clay);
        }

        .cart-list-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;

            padding: 20px;

            border-bottom: 1px solid var(--border);
        }

        .select-all {
            display: inline-flex;
            align-items: center;
            gap: 10px;

            font-weight: 700;
            cursor: pointer;
        }

        .cart-list-header small {
            color: var(--muted);
        }

        input[type="checkbox"] {
            width: 19px;
            height: 19px;

            margin: 0;

            accent-color: var(--plum);
            cursor: pointer;

            flex-shrink: 0;
        }

        /* ========================================
           ITEM KERANJANG
        ======================================== */

        .cart-item {
            display: grid;

            grid-template-columns:
                22px 88px minmax(0, 1fr) auto;

            align-items: center;
            gap: 17px;

            padding: 22px 20px;

            border-bottom: 1px solid var(--border);
        }

        .cart-item:last-child {
            border-bottom: 0;
        }

        .cart-item.unavailable {
            background: #eee4dc;
        }

        .item-image {
            display: grid;
            place-items: center;

            width: 88px;
            height: 88px;

            border-radius: 19px;

            background: radial-gradient(
                ellipse at 35% 16%,
                #fff8ef,
                #e9d8c8 75%,
                #d7bca9
            );

            font-size: 42px;
        }

        .item-info {
            min-width: 0;
        }

        .item-type {
            color: var(--plum);

            font-size: 12px;
            font-weight: 750;
        }

        .item-info h3 {
            margin-top: 3px;

            font-size: 17px;
            line-height: 1.3;

            overflow-wrap: anywhere;
        }

        .item-price {
            margin-top: 5px;

            color: var(--muted);
            font-size: 13px;
        }

        .item-warning {
            margin-top: 5px;

            color: #a1324d;

            font-size: 12px;
            font-weight: 700;
        }

        /* ========================================
           JUMLAH DAN HAPUS
        ======================================== */

        .quantity-actions {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;

            margin-top: 12px;
        }

        .quantity-control {
            display: inline-flex;
            align-items: center;

            border: 1px solid #dfcfc2;
            border-radius: 11px;

            overflow: hidden;
            background: #fffdf9;
        }

        .quantity-btn {
            display: grid;
            place-items: center;

            width: 32px;
            height: 32px;

            padding: 0;
            border: 0;

            color: var(--ink);
            background: transparent;

            font-size: 19px;
            font-weight: 650;
        }

        .quantity-btn:not(:disabled):hover {
            background: #f0e2d7;
        }

        .quantity-value {
            display: grid;
            place-items: center;

            min-width: 36px;
            height: 32px;

            padding: 0 6px;

            border-inline: 1px solid #dfcfc2;

            font-size: 14px;
            font-weight: 700;
        }

        .delete-btn {
            display: inline-flex;
            align-items: center;
            gap: 5px;

            padding: 7px 5px;

            border: 0;

            color: #a1324d;
            background: transparent;

            font-size: 12px;
            font-weight: 650;
        }

        .delete-btn:hover {
            color: #73172f;
        }

        .delete-btn svg {
            width: 17px;
            height: 17px;
        }

        .item-subtotal {
            text-align: right;
            white-space: nowrap;
        }

        .item-subtotal strong {
            display: block;
            font-size: 16px;
        }

        .item-subtotal small {
            color: var(--muted);
            font-size: 12px;
        }

        /* ========================================
           RINGKASAN PESANAN
        ======================================== */

        .cart-summary {
            position: sticky;
            top: 24px;

            padding: 25px;

            border-radius: 25px;

            color: #fff8f3;

            background:
                radial-gradient(
                    ellipse at 100% 100%,
                    #73255399,
                    transparent 72%
                ),
                linear-gradient(
                    135deg,
                    var(--ink),
                    var(--sea)
                );

            box-shadow:
                0 12px 30px #14203022;
        }

        .cart-summary h2 {
            font-size: 22px;
            letter-spacing: -.035em;
        }

        .summary-lines {
            display: grid;
            gap: 15px;

            margin-top: 25px;
        }

        .summary-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;

            font-size: 14px;
        }

        .summary-row span {
            color: #e1dce1;
        }

        .summary-divider {
            height: 1px;
            margin-block: 22px;
            background: #ffffff26;
        }

        .summary-total small {
            color: #e1dce1;
            font-size: 13px;
        }

        .summary-total strong {
            display: block;

            margin-top: 4px;

            color: #ffd0df;

            font-size: clamp(25px, 3vw, 34px);

            letter-spacing: -.04em;
        }

        .summary-note {
            margin-block: 15px 20px;

            color: #e1dce1;

            font-size: 12px;
            line-height: 1.7;
        }

        .checkout-btn {
            width: 100%;
            min-height: 47px;
        }

        .checkout-info {
            margin-top: 10px;

            color: #d9ced6;

            text-align: center;
            font-size: 11px;
        }

        /* ========================================
           INFORMASI STOK
        ======================================== */

        .stock-notice {
            display: flex;
            align-items: flex-start;
            gap: 10px;

            margin-top: 20px;
            padding: 16px 18px;

            border: 1px solid #e1d0c2;
            border-radius: 16px;

            background: #fff8f1;

            color: var(--muted);

            font-size: 13px;
        }

        .stock-notice svg {
            width: 20px;
            height: 20px;

            flex-shrink: 0;

            color: var(--plum);
        }

        /* ========================================
           KERANJANG KOSONG
        ======================================== */

        .empty-cart {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 15px;

            min-height: 380px;

            padding: 35px;

            border: 1px solid var(--border);
            border-radius: 26px;

            background: var(--card);
            box-shadow: var(--clay);

            text-align: center;
        }

        .empty-icon {
            display: grid;
            place-items: center;

            width: 100px;
            height: 100px;

            margin-bottom: 5px;

            border-radius: 30px;

            color: var(--plum);

            background: linear-gradient(
                145deg,
                #ffd8e5,
                #ffacc7
            );

            box-shadow: var(--clay);
        }

        .empty-icon svg {
            width: 46px;
            height: 46px;
        }

        .empty-cart h2 {
            font-size: 25px;
            letter-spacing: -.035em;
        }

        .empty-cart p {
            max-width: 360px;
            margin-bottom: 8px;
            color: var(--muted);
        }

        /* ========================================
           RESPONSIVE
        ======================================== */

        @media (max-width: 1000px) {

            .cart-layout {
                grid-template-columns: 1fr;
            }

            .cart-summary {
                position: static;
            }
        }

        @media (max-width: 600px) {

            .cart-page {
                width: calc(100% - 24px);
                margin-top: 24px;
            }

            .page-heading {
                align-items: flex-start;
            }

            .cart-item {
                grid-template-columns:
                    20px 65px minmax(0, 1fr);

                gap: 11px;

                padding: 18px 12px;
            }

            .item-image {
                width: 65px;
                height: 65px;

                font-size: 32px;

                border-radius: 14px;
            }

            .item-info h3 {
                font-size: 15px;
            }

            .item-subtotal {
                grid-column: 3;
                text-align: left;
            }

            .cart-list-header {
                padding: 16px 12px;
            }

            .cart-summary {
                padding: 22px;
            }
        }

    </style>

</head>

<body>

<?php require $root . '/includes/user/header.php'; ?>

<main class="cart-page">

    <!-- ========================================
         BREADCRUMB
    ======================================== -->

    <div class="breadcrumb">

        <a href="../../index.php">
            Beranda
        </a>

        <span>›</span>

        <a href="../../index.php#katalog">
            Katalog
        </a>

        <span>›</span>

        <strong>Keranjang Saya</strong>

    </div>

    <!-- ========================================
         JUDUL HALAMAN
    ======================================== -->

    <div class="page-heading">

        <div>

            <div class="heading-icon">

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
                    <path d="M1 1h4l2.68 13.39a2 2 0 0 0
                        2 1.61h9.72a2 2 0 0 0
                        2-1.61L23 6H6"/>
                </svg>

                <h1>Keranjang Saya</h1>

            </div>

            <p>
                Siapkan perlengkapan untuk petualanganmu
                bersama CAMPORA.
            </p>

        </div>

        <a
            href="../../index.php#katalog"
            class="btn btn-outline"
        >
            ← Kembali ke Katalog
        </a>

    </div>

    <!-- ========================================
         NOTIFIKASI
    ======================================== -->

    <?php if (is_array($flash)): ?>

        <div
            class="flash <?= (
                $flash['tipe'] ?? ''
            ) === 'success'
                ? 'flash-success'
                : 'flash-error' ?>"
            role="status"
        >

            <?= cartEscape($flash['pesan'] ?? '') ?>

        </div>

    <?php endif; ?>

    <!-- ========================================
         KERANJANG KOSONG
    ======================================== -->

    <?php if (!$items): ?>

        <div class="empty-cart">

            <div class="empty-icon">

                <svg
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="1.5"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    aria-hidden="true"
                >

                    <circle cx="9" cy="21" r="1"/>
                    <circle cx="20" cy="21" r="1"/>

                    <path d="M1 1h4l2.68 13.39a2 2 0 0 0
                        2 1.61h9.72a2 2 0 0 0
                        2-1.61L23 6H6"/>

                </svg>

            </div>

            <h2>Keranjang masih kosong</h2>

            <p>
                Belum ada perlengkapan yang ditambahkan.
                Yuk, temukan alat camping yang kamu butuhkan!
            </p>

            <a
                href="../../index.php#katalog"
                class="btn btn-pink"
            >
                Jelajahi Katalog →
            </a>

        </div>

    <?php else: ?>

        <!-- ========================================
             FORM KERANJANG
        ======================================== -->

        <form method="POST" id="cart-form">

            <input
                type="hidden"
                name="token"
                value="<?= cartEscape(keranjangToken()) ?>"
            >

            <div class="cart-layout">

                <div>

                    <section
                        class="cart-list"
                        aria-label="Daftar perlengkapan"
                    >

                        <!-- PILIH SEMUA -->

                        <div class="cart-list-header">

                            <label class="select-all">

                                <input
                                    type="checkbox"
                                    id="select-all"
                                >

                                Pilih Semua

                            </label>

                            <small>
                                <?= count($items) ?> jenis
                                · <?= $totalBarang ?> unit
                            </small>

                        </div>

                        <!-- DAFTAR BARANG -->

                        <?php foreach ($items as $item): ?>

                            <?php

                            $idDetail = (int)
                                $item['id_detail_keranjang'];

                            $jumlah = (int) $item['jumlah'];

                            $tarif = (int)
                                $item['tarif_harian'];

                            $aktif = (int) $item['aktif'] === 1;

                            $subtotal = $jumlah * $tarif;

                            ?>

                            <article
                                class="cart-item <?= !$aktif
                                    ? 'unavailable'
                                    : '' ?>"
                            >

                                <!-- CHECKBOX BARANG -->

                                <input
                                    type="checkbox"
                                    class="item-check"
                                    name="pilihan[]"
                                    value="<?= $idDetail ?>"
                                    data-price="<?= $tarif ?>"
                                    data-qty="<?= $jumlah ?>"
                                    aria-label="Pilih <?= cartEscape(
                                        $item['nama']
                                    ) ?>"
                                    <?= $item['dipilih']
                                        ? 'checked'
                                        : '' ?>
                                    <?= !$aktif
                                        ? 'disabled'
                                        : '' ?>
                                >

                                <!-- IKON BARANG -->

                                <div
                                    class="item-image"
                                    aria-hidden="true"
                                >
                                    <?= cartEscape(cartIcon($item)) ?>
                                </div>

                                <!-- INFORMASI BARANG -->

                                <div class="item-info">

                                    <div class="item-type">

                                        <?= $item['jenis'] === 'paket'
                                            ? 'Paket camping'
                                            : 'Alat satuan' ?>

                                    </div>

                                    <h3>
                                        <?= cartEscape($item['nama']) ?>
                                    </h3>

                                    <div class="item-price">

                                        <?= cartRupiah($tarif) ?>
                                        / hari

                                    </div>

                                    <?php if (!$aktif): ?>

                                        <div class="item-warning">
                                            Perlengkapan tidak tersedia
                                        </div>

                                    <?php endif; ?>

                                    <!-- KONTROL JUMLAH -->

                                    <div class="quantity-actions">

                                        <div class="quantity-control">

                                            <button
                                                type="submit"
                                                class="quantity-btn"
                                                name="aksi"
                                                value="kurang:<?= $idDetail ?>"
                                                aria-label="Kurangi jumlah <?= cartEscape($item['nama']) ?>"
                                                <?= $jumlah <= 1
                                                    ? 'disabled'
                                                    : '' ?>
                                            >
                                                −
                                            </button>

                                            <span class="quantity-value">

                                                <?= $jumlah ?>

                                            </span>

                                            <button
                                                type="submit"
                                                class="quantity-btn"
                                                name="aksi"
                                                value="tambah:<?= $idDetail ?>"
                                                aria-label="Tambah jumlah <?= cartEscape($item['nama']) ?>"
                                                <?= !$aktif || $jumlah >= 999
                                                    ? 'disabled'
                                                    : '' ?>
                                            >
                                                +
                                            </button>

                                        </div>

                                        <!-- HAPUS BARANG -->

                                        <button
                                            type="submit"
                                            name="aksi"
                                            value="hapus:<?= $idDetail ?>"
                                            class="delete-btn"
                                            aria-label="Hapus <?= cartEscape($item['nama']) ?>"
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

                                                <path d="M3 6h18"/>

                                                <path d="M19 6
                                                    v14a1 1 0 0 1-1 1H6
                                                    a1 1 0 0 1-1-1V6"/>

                                                <path d="M8 6V3h8v3"/>

                                                <path d="M10 11v6M14 11v6"/>

                                            </svg>

                                            Hapus

                                        </button>

                                    </div>

                                </div>

                                <!-- SUBTOTAL BARANG -->

                                <div class="item-subtotal">

                                    <strong>
                                        <?= cartRupiah($subtotal) ?>
                                    </strong>

                                    <small>/ hari</small>

                                </div>

                            </article>

                        <?php endforeach; ?>

                    </section>

                    <!-- INFORMASI STOK -->

                    <div class="stock-notice">

                        <svg
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="1.8"
                            stroke-linecap="round"
                            aria-hidden="true"
                        >

                            <circle cx="12" cy="12" r="10"/>

                            <path d="M12 11v5M12 7h.01"/>

                        </svg>

                        <p>
                            Barang yang dimasukkan ke keranjang
                            belum mengurangi stok. Ketersediaan
                            perlengkapan akan diperiksa kembali
                            berdasarkan tanggal penyewaan
                            saat checkout.
                        </p>

                    </div>

                </div>

                <!-- ========================================
                     RINGKASAN PESANAN
                ======================================== -->

                <aside class="cart-summary">

                    <h2>Ringkasan Pesanan</h2>

                    <div
                        class="summary-lines"
                        aria-live="polite"
                    >

                        <div class="summary-row">

                            <span>Jumlah barang dipilih</span>

                            <strong id="selected-qty">

                                <?= $totalDipilih ?> unit

                            </strong>

                        </div>

                        <div class="summary-row">

                            <span>Subtotal per hari</span>

                            <strong id="subtotal-price">

                                <?= cartRupiah($totalHarian) ?>

                            </strong>

                        </div>

                    </div>

                    <div class="summary-divider"></div>

                    <div
                        class="summary-total"
                        aria-live="polite"
                    >

                        <small>Estimasi biaya per hari</small>

                        <strong id="total-price">

                            <?= cartRupiah($totalHarian) ?>

                        </strong>

                    </div>

                    <p class="summary-note">

                        Total pembayaran akan dihitung berdasarkan
                        jumlah barang dan durasi penyewaan yang
                        ditentukan pada halaman checkout.

                    </p>

                    <!--
                        Tombol akan diaktifkan pada tahap
                        pembuatan checkout multi-item.
                    -->

                    <button
                        type="submit"
                        class="btn btn-pink checkout-btn"
                        id="checkout-btn"
                        name="langkah"
                        value="pilih"
                        formaction="checkout.php"
                        formmethod="POST"
                        <?= $totalDipilih === 0 ? 'disabled' : '' ?>
                    >
                        Lanjut Checkout →
                    </button>

                    <p class="checkout-info">
                        Pastikan perlengkapan yang dipilih sudah sesuai.
                    </p>

                </aside>

            </div>

        </form>

    <?php endif; ?>

</main>

<!-- ========================================
     JAVASCRIPT
======================================== -->
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>

    const selectAll = document.getElementById('select-all');

    const checks = Array.from(
        document.querySelectorAll('.item-check')
    ).filter(item => !item.disabled);

    const selectedQty = document.getElementById(
        'selected-qty'
    );

    const subtotalPrice = document.getElementById(
        'subtotal-price'
    );

    const totalPrice = document.getElementById(
        'total-price'
    );

    function formatRupiah(value) {

        return 'Rp' + new Intl.NumberFormat(
            'id-ID'
        ).format(value);
    }

    function updateSummary() {

        if (!selectAll) return;

        let totalQty = 0;
        let total = 0;
        let jumlahDipilih = 0;

        checks.forEach(item => {

            if (item.checked) {

                const qty = Number(
                    item.dataset.qty
                );

                const price = Number(
                    item.dataset.price
                );

                totalQty += qty;

                total += qty * price;

                jumlahDipilih++;
            }

        });

        selectedQty.textContent =
            totalQty + ' unit';

        subtotalPrice.textContent =
            formatRupiah(total);

        totalPrice.textContent =
            formatRupiah(total);

        selectAll.disabled =
            checks.length === 0;

        selectAll.checked =
            checks.length > 0
            && jumlahDipilih === checks.length;

        selectAll.indeterminate =
            jumlahDipilih > 0
            && jumlahDipilih < checks.length;

        // Tombol checkout hanya aktif jika ada barang dipilih.
        const checkoutBtn = document.getElementById(
            'checkout-btn'
        );

        if (checkoutBtn) {
            checkoutBtn.disabled = jumlahDipilih === 0;
        }
    }

    // Pilih atau batalkan semua barang.

    if (selectAll) {

        selectAll.addEventListener('change', () => {

            checks.forEach(item => {

                item.checked = selectAll.checked;

            });

            updateSummary();

        });

    }

    // Menghitung ulang ketika checkbox berubah.

    checks.forEach(item => {

        item.addEventListener(
            'change',
            updateSummary
        );

    });

    // Menampilkan ringkasan saat halaman dibuka.

    updateSummary();

document.querySelectorAll('.delete-btn').forEach(button => {

    button.addEventListener('click', async event => {

        event.preventDefault();

        const form = button.form;

        if (!form) return;

        // Cadangan apabila CDN SweetAlert gagal dimuat.
        if (typeof Swal === 'undefined') {
            if (confirm('Hapus barang ini dari keranjang?')) {
                form.requestSubmit(button);
            }
            return;
        }

        const result = await Swal.fire({

            title: 'Hapus barang?',

            text: 'Barang ini akan dihapus dari keranjangmu.',

            icon: 'warning',

            showCancelButton: true,

            confirmButtonText: 'Ya, hapus',

            cancelButtonText: 'Batal',

            confirmButtonColor: '#ff5c8d',

            cancelButtonColor: '#655b60',

            background: '#fff8f1',

            color: '#142030',

            reverseButtons: true,

            focusCancel: true,

            allowOutsideClick: false

        });

        if (result.isConfirmed) {
            form.requestSubmit(button);
        }

    });

});

</script>

<?php require $root . '/includes/user/footer.php'; ?>