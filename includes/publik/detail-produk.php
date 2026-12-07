<?php

// ==================================================
// CAMPORA - KOMPONEN DETAIL PRODUK
// Digunakan pada landing page dan halaman katalog.
// ==================================================

$dpRoot = dirname(__DIR__, 2);

require_once $dpRoot . '/includes/user/keranjang.php';

$dpBase = defined('CAMPORA_BASE_URL')
    ? rtrim(CAMPORA_BASE_URL, '/')
    : '/campora';

$dpUser = $_SESSION['pengguna'] ?? null;
$dpRole = $dpUser['role'] ?? '';

$dpAsal = basename(
    dirname($_SERVER['SCRIPT_NAME'] ?? '')
) === 'katalog'
    ? 'katalog'
    : 'beranda';

$dpProducts = [];
$dpPackages = [];

// ==================================================
// HELPER
// ==================================================

function dpText($value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function dpFoto(
    string $root,
    string $base,
    string $jenis,
    $foto
): string {

    $file = basename(
        str_replace('\\', '/', (string) $foto)
    );

    if (!preg_match(
        '/^[a-zA-Z0-9_.-]+\.(jpg|jpeg|png|webp)$/i',
        $file
    )) {
        return '';
    }

    $folder = $jenis === 'paket'
        ? 'paket'
        : 'alat';

    $path = '/assets/imag/' . $folder . '/' . $file;

    if (!is_file($root . $path)) {
        return '';
    }

    return $base . '/assets/imag/'
        . $folder . '/'
        . rawurlencode($file);
}

function dpIcon(array $item): string
{
    if ($item['jenis'] === 'paket') {
        return '🎒';
    }

    $name = strtolower(
        $item['nama'] . ' ' . $item['kategori']
    );

    foreach ([
        'tenda'     => '⛺',
        'sleeping'  => '🛏️',
        'matras'    => '🛏️',
        'hammock'   => '🛏️',
        'lamp'      => '🏮',
        'kompor'    => '🍳',
        'nesting'   => '🍳',
        'kursi'     => '🪑',
        'meja'      => '🪑',
        'carrier'   => '🎒',
        'flysheet'  => '⛺',
        'trekking'  => '🥾',
        'tidur'     => '🛏️',
        'masak'     => '🍳'
    ] as $keyword => $icon) {

        if (strpos($name, $keyword) !== false) {
            return $icon;
        }
    }

    return '🎒';
}

// ==================================================
// AMBIL DATA ISI PAKET
// ==================================================

try {

    $dpQuery = $koneksi->query("
        SELECT
            dp.id_paket,
            a.id_alat,
            a.nama_alat,
            a.tarif_harian,
            dp.jumlah
        FROM detail_paket dp

        JOIN alat a
            ON a.id_alat = dp.id_alat

        ORDER BY
            dp.id_paket,
            a.nama_alat
    ");

    while ($row = $dpQuery->fetch_assoc()) {

        $dpId = (int) $row['id_paket'];

        $dpPackages[$dpId][] = [
            'id_alat' => (int) $row['id_alat'],
            'nama' => $row['nama_alat'],
            'jumlah' => (int) $row['jumlah'],
            'tarif' => (int) $row['tarif_harian']
        ];
    }

    // ==============================================
    // AMBIL DATA SELURUH PRODUK AKTIF
    // ==============================================

    $dpQuery = $koneksi->query("
        SELECT
            a.id_alat AS id_item,
            a.nama_alat AS nama,
            a.deskripsi,
            a.tarif_harian AS tarif,
            a.foto,
            k.nama_kategori AS kategori,
            'alat' AS jenis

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
            p.foto,
            'Paket camping' AS kategori,
            'paket' AS jenis

        FROM paket p

        WHERE p.aktif = 1

        ORDER BY nama
    ");

    while ($row = $dpQuery->fetch_assoc()) {

        $id = (int) $row['id_item'];

        $jenis = $row['jenis'];

        $isiPaket = $jenis === 'paket'
            ? ($dpPackages[$id] ?? [])
            : [];

        $hargaSatuan = 0;

        foreach ($isiPaket as $komponen) {

            $hargaSatuan +=
                $komponen['tarif']
                * $komponen['jumlah'];
        }

        // Gunakan hasil perhitungan stok halaman utama
        // jika tersedia.

        $stok = null;

        if (!empty($stokTersedia)) {

            $stok = $jenis === 'paket'
                ? (int) ($stokPaket[$id] ?? 0)
                : (int) ($stokAlat[$id] ?? 0);
        }

        $dpProducts[] = [

            'id' => $id,

            'key' => $jenis . '-' . $id,

            'jenis' => $jenis,

            'nama' => $row['nama'],

            'kategori' => $row['kategori'],

            'deskripsi' => $row['deskripsi'],

            'tarif' => (int) $row['tarif'],

            'stok' => $stok,

            'foto' => dpFoto(
                $dpRoot,
                $dpBase,
                $jenis,
                $row['foto']
            ),

            'ikon' => dpIcon($row),

            'isi_paket' => $isiPaket,

            'harga_satuan' => $hargaSatuan,

            'hemat' => max(
                0,
                $hargaSatuan - (int) $row['tarif']
            )
        ];
    }

} catch (Throwable $e) {

    error_log(
        'CAMPORA detail produk: '
        . $e->getMessage()
    );

    $dpProducts = [];
}

$dpJson = json_encode(
    $dpProducts,
    JSON_HEX_TAG
    | JSON_HEX_AMP
    | JSON_HEX_APOS
    | JSON_HEX_QUOT
    | JSON_INVALID_UTF8_SUBSTITUTE
);

?>

<style>

/* ==================================================
   CARD PRODUK YANG DAPAT DIKLIK
================================================== */

.dp-clickable {
    cursor: pointer;
}

.dp-detail-link {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 4px 0;
    margin-block: 3px;
    border: 0;
    background: transparent;
    color: #732553;
    font-size: 12px;
    font-weight: 750;
    cursor: pointer;
    text-align: left;
}

.dp-detail-link:hover {
    text-decoration: underline;
}

.dp-detail-link svg {
    width: 15px;
    height: 15px;
    flex-shrink: 0;
}

/* ==================================================
   MODAL
================================================== */

#dp-modal {
    width: min(780px, calc(100% - 32px));
    max-width: none;
    max-height: 90dvh;
    padding: 0;
    margin: auto;
    border: 1px solid #e6d6c9;
    border-radius: 28px;
    background: #fff8f1;
    color: #142030;
    overflow: auto;
    overscroll-behavior: contain;
    box-shadow: 0 25px 100px #00000040;
    font-family: inherit;
}

#dp-modal::backdrop {
    background: #101a2bbb;
    backdrop-filter: blur(5px);
}

#dp-modal[open] {
    animation: dpAppear .22s ease both;
}

@keyframes dpAppear {

    from {
        opacity: 0;
        transform: translateY(15px) scale(.97);
    }

    to {
        opacity: 1;
        transform: translateY(0) scale(1);
    }
}

html:has(#dp-modal[open]) {
    overflow: hidden;
}

#dp-modal * {
    box-sizing: border-box;
}

#dp-modal [hidden] {
    display: none !important;
}

.dp-panel {
    padding: 28px;
}

.dp-modal-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
    margin-bottom: 20px;
}

.dp-eyebrow {
    color: #732553;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 2px;
}

.dp-close {
    display: grid;
    place-items: center;
    width: 38px;
    height: 38px;
    border: 1px solid #dfd0c3;
    background: #f3e8df;
    border-radius: 50%;
    color: #142030;
    cursor: pointer;
    flex-shrink: 0;
}

.dp-close:hover {
    color: #732553;
    background: #f4d8e3;
}

.dp-close svg {
    width: 19px;
    height: 19px;
}

/* ==================================================
   INFORMASI UTAMA PRODUK
================================================== */

.dp-product-top {
    display: grid;
    grid-template-columns: .9fr 1.1fr;
    gap: 25px;
    align-items: center;
}

.dp-image-box {
    position: relative;
    display: grid;
    place-items: center;
    aspect-ratio: 1 / 1;
    overflow: hidden;
    border-radius: 21px;
    background: radial-gradient(
        ellipse at 30% 15%,
        #fffaf4,
        #e9dacc 75%,
        #cfb8a7
    );
}

.dp-image-box img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    position: absolute;
    inset: 0;
}

.dp-image-box span {
    font-size: clamp(65px, 9vw, 115px);
    line-height: 1;
    filter: drop-shadow(0 10px 7px #00000020);
}

.dp-info {
    min-width: 0;
}

.dp-type {
    display: inline-flex;
    padding: 6px 11px;
    border-radius: 999px;
    background: #f1dce4;
    color: #732553;
    font-size: 11px;
    font-weight: 800;
}

.dp-category {
    display: block;
    margin-top: 13px;
    color: #732553;
    font-size: 13px;
    font-weight: 700;
}

.dp-name {
    margin: 5px 0 14px;
    font-size: clamp(25px, 3vw, 36px);
    font-weight: 800;
    letter-spacing: -.045em;
    line-height: 1.15;
    overflow-wrap: anywhere;
}

.dp-price {
    margin-top: 10px;
    color: #732553;
    font-size: clamp(25px, 3vw, 35px);
    font-weight: 800;
    letter-spacing: -.04em;
}

.dp-price-unit {
    display: block;
    color: #706567;
    font-size: 12px;
}

.dp-stock {
    display: inline-flex;
    align-items: center;
    margin-top: 15px;
    padding: 7px 12px;
    border-radius: 999px;
    color: #23633b;
    background: #e2f2e6;
    font-size: 12px;
    font-weight: 750;
}

.dp-stock.empty {
    color: #9c2848;
    background: #ffe1e5;
}

.dp-stock.unknown {
    color: #706567;
    background: #eee4dc;
}

/* ==================================================
   DESKRIPSI
================================================== */

.dp-section {
    padding-top: 22px;
    margin-top: 24px;
    border-top: 1px solid #e8dbce;
}

.dp-section h3 {
    margin: 0 0 12px;
    font-size: 19px;
    font-weight: 800;
    color: #142030;
    letter-spacing: -.025em;
}

.dp-description {
    margin: 0;
    color: #655b60;
    line-height: 1.8;
    font-size: 14px;
    white-space: pre-line;
    overflow-wrap: anywhere;
}

/* ==================================================
   ISI PAKET
================================================== */

.dp-package-list {
    display: grid;
    gap: 8px;
}

.dp-package-item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
    padding: 12px 15px;
    border: 1px solid #eaddd0;
    border-radius: 12px;
    background: #f7eee6;
}

.dp-package-item-name {
    display: flex;
    align-items: center;
    gap: 9px;
    min-width: 0;
    color: #142030;
    font-size: 13px;
    font-weight: 650;
    overflow-wrap: anywhere;
}

.dp-package-check {
    display: grid;
    place-items: center;
    width: 22px;
    height: 22px;
    flex-shrink: 0;
    border-radius: 50%;
    background: #dceddf;
    color: #23633b;
    font-weight: 800;
    font-size: 12px;
}

.dp-package-qty {
    color: #732553;
    font-size: 12px;
    font-weight: 800;
    white-space: nowrap;
}

/* ==================================================
   PERBANDINGAN HARGA
================================================== */

.dp-saving {
    margin-top: 15px;
    padding: 17px;
    border: 1px solid #d7e8d9;
    border-radius: 15px;
    background: #edf5ed;
}

.dp-saving-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 9px;
    font-size: 13px;
    color: #655b60;
}

.dp-saving-row strong {
    color: #142030;
}

.dp-saving-amount {
    padding-top: 10px;
    border-top: 1px solid #d5e5d7;
    color: #23633b;
    font-size: 13px;
    font-weight: 800;
}

/* ==================================================
   JUMLAH PRODUK
================================================== */

.dp-quantity-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
}

.dp-quantity-label {
    font-size: 14px;
    font-weight: 750;
}

.dp-quantity-control {
    display: flex;
    align-items: center;
    overflow: hidden;
    border: 1px solid #dacbbf;
    border-radius: 12px;
    background: #fffdf9;
}

.dp-quantity-control button {
    width: 40px;
    height: 39px;
    padding: 0;
    border: 0;
    color: #142030;
    background: transparent;
    font-size: 21px;
    cursor: pointer;
}

.dp-quantity-control button:hover {
    background: #f4e2e6;
}

.dp-quantity-control button:disabled {
    opacity: .35;
    cursor: not-allowed;
}

.dp-quantity-control input {
    width: 55px;
    height: 39px;
    padding: 0 3px;
    border: 0;
    border-inline: 1px solid #dacbbf;
    color: #142030;
    background: transparent;
    font: inherit;
    font-weight: 750;
    text-align: center;
    appearance: textfield;
}

.dp-quantity-control input::-webkit-inner-spin-button,
.dp-quantity-control input::-webkit-outer-spin-button {
    -webkit-appearance: none;
    margin: 0;
}

/* ==================================================
   SUBTOTAL DAN TOMBOL
================================================== */

.dp-subtotal {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
    margin-top: 18px;
    padding: 17px;
    border-radius: 15px;
    background: #f4e8de;
}

.dp-subtotal span {
    color: #655b60;
    font-size: 13px;
}

.dp-subtotal strong {
    color: #732553;
    font-size: 23px;
    font-weight: 800;
    overflow-wrap: anywhere;
}

.dp-notice {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    margin-top: 15px;
    padding: 13px;
    border: 1px solid #e3d3c6;
    border-radius: 12px;
    color: #706567;
    font-size: 12px;
    line-height: 1.6;
}

.dp-notice svg {
    width: 18px;
    height: 18px;
    flex-shrink: 0;
    color: #732553;
}

.dp-add-button {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 9px;
    width: 100%;
    margin-top: 18px;
    padding: 14px 18px;
    border: 0;
    border-radius: 999px;
    background: linear-gradient(
        145deg,
        #ff9dbb,
        #ff5c8d 75%
    );
    color: #142030;
    font-size: 14px;
    font-weight: 800;
    text-align: center;
    text-decoration: none;
    cursor: pointer;
    box-shadow:
        inset 0 2px 2px #ffffff80,
        0 5px 15px #73255325;
}

.dp-add-button:hover {
    filter: brightness(1.04);
}

.dp-add-button:disabled {
    opacity: .5;
    cursor: not-allowed;
}

.dp-add-button svg {
    width: 19px;
    height: 19px;
}

.dp-account-note {
    margin-top: 15px;
    padding: 13px;
    border-radius: 12px;
    background: #f2e8df;
    color: #655b60;
    font-size: 13px;
    text-align: center;
}

#dp-modal :focus-visible,
.dp-detail-link:focus-visible {
    outline: 2px solid #a93168;
    outline-offset: 3px;
}

/* ==================================================
   RESPONSIVE HP
================================================== */

@media (max-width: 650px) {

    #dp-modal {
        width: calc(100% - 20px);
        max-height: 90dvh;
        border-radius: 21px;
    }

    .dp-panel {
        padding: 17px;
    }

    .dp-modal-header {
        margin-bottom: 15px;
    }

    .dp-product-top {
        grid-template-columns: 1fr;
        gap: 17px;
    }

    .dp-image-box {
        aspect-ratio: 16 / 10;
        border-radius: 15px;
    }

    .dp-image-box span {
        font-size: 80px;
    }

    .dp-name {
        font-size: 26px;
        margin-bottom: 8px;
    }

    .dp-category {
        margin-top: 9px;
        font-size: 12px;
    }

    .dp-price {
        font-size: 27px;
    }

    .dp-section {
        margin-top: 18px;
        padding-top: 18px;
    }

    .dp-section h3 {
        font-size: 17px;
    }

    .dp-description {
        font-size: 13px;
    }

    .dp-package-item {
        padding: 10px;
    }

    .dp-package-item-name {
        font-size: 12px;
    }

    .dp-package-qty {
        font-size: 11px;
    }

    .dp-subtotal {
        padding: 13px;
    }

    .dp-subtotal strong {
        font-size: 20px;
    }

    .dp-detail-link {
        font-size: 10px;
    }

    .dp-detail-link svg {
        width: 12px;
        height: 12px;
    }
}

@media (prefers-reduced-motion: reduce) {

    #dp-modal[open] {
        animation: none;
    }
}

</style>

<!-- ==================================================
     MODAL DETAIL PRODUK
================================================== -->

<dialog id="dp-modal"
        aria-labelledby="dp-name">

    <div class="dp-panel">

        <div class="dp-modal-header">

            <span class="dp-eyebrow">
                DETAIL PRODUK
            </span>

            <button type="button"
                    class="dp-close"
                    id="dp-close"
                    aria-label="Tutup detail produk">

                <svg viewBox="0 0 24 24"
                     fill="none"
                     stroke="currentColor"
                     stroke-width="2"
                     stroke-linecap="round">

                    <path d="m18 6-12 12M6 6l12 12"/>

                </svg>

            </button>

        </div>

        <!-- INFORMASI PRODUK -->

        <div class="dp-product-top">

            <div class="dp-image-box">

                <img id="dp-image"
                     alt=""
                     hidden>

                <span id="dp-icon"
                      aria-hidden="true">

                    🎒

                </span>

            </div>

            <div class="dp-info">

                <span class="dp-type" id="dp-type">
                    Alat satuan
                </span>

                <span class="dp-category"
                      id="dp-category">
                </span>

                <h2 class="dp-name"
                    id="dp-name">
                </h2>

                <div class="dp-price"
                     id="dp-price">

                    Rp0

                </div>

                <span class="dp-price-unit">
                    Harga sewa per hari
                </span>

                <span class="dp-stock"
                      id="dp-stock">
                </span>

            </div>

        </div>

        <!-- DESKRIPSI -->

        <section class="dp-section">

            <h3>Deskripsi Produk</h3>

            <p class="dp-description"
               id="dp-description">
            </p>

        </section>

        <!-- ISI PAKET -->

        <section class="dp-section"
                 id="dp-package"
                 hidden>

            <h3>Isi Paket</h3>

            <div class="dp-package-list"
                 id="dp-package-list">
            </div>

            <div class="dp-saving"
                 id="dp-saving"
                 hidden>

                <div class="dp-saving-row">

                    <span>Harga jika disewa satuan</span>

                    <del id="dp-normal-price"></del>

                </div>

                <div class="dp-saving-row">

                    <span>Harga paket</span>

                    <strong id="dp-package-price"></strong>

                </div>

                <div class="dp-saving-amount"
                     id="dp-saving-amount">
                </div>

            </div>

        </section>

        <!-- INFORMASI PENYEWAAN -->

        <section class="dp-section">

            <h3>Informasi Penyewaan</h3>

            <p class="dp-description">

                Durasi penyewaan maksimal 3 hari.
                Pengambilan alat dimulai pukul 07.00 WIB
                pada tanggal sewa yang dipilih.

            </p>

            <div class="dp-notice">

                <svg viewBox="0 0 24 24"
                     fill="none"
                     stroke="currentColor"
                     stroke-width="1.8">

                    <circle cx="12" cy="12" r="9"/>

                    <path d="M12 11v5M12 8h.01"/>

                </svg>

                <span>

                    Stok yang ditampilkan merupakan estimasi
                    ketersediaan hari ini. Stok berdasarkan
                    tanggal penyewaan akan diperiksa kembali
                    saat checkout.

                </span>

            </div>

        </section>

        <?php if ($dpRole === 'user'): ?>

            <!-- FORM TAMBAH KERANJANG -->

            <form id="dp-form"
                  class="dp-section"
                  action="<?= dpText($dpBase) ?>/user/keranjang/tambah.php"
                  method="POST">

                <input type="hidden"
                       name="token"
                       value="<?= dpText(keranjangToken()) ?>">

                <input type="hidden"
                       name="jenis"
                       id="dp-input-type">

                <input type="hidden"
                       name="id_item"
                       id="dp-input-id">

                <input type="hidden"
                       name="asal"
                       value="<?= dpText($dpAsal) ?>">

                <div class="dp-quantity-row">

                    <label class="dp-quantity-label"
                           for="dp-quantity">

                        Jumlah disewa

                    </label>

                    <div class="dp-quantity-control">

                        <button type="button"
                                id="dp-minus"
                                aria-label="Kurangi jumlah">

                            −

                        </button>

                        <input type="number"
                               id="dp-quantity"
                               name="jumlah"
                               min="1"
                               max="999"
                               step="1"
                               value="1"
                               required>

                        <button type="button"
                                id="dp-plus"
                                aria-label="Tambah jumlah">

                            +

                        </button>

                    </div>

                </div>

                <div class="dp-subtotal">

                    <span>Subtotal per hari</span>

                    <strong id="dp-subtotal"
                            aria-live="polite">

                        Rp0

                    </strong>

                </div>

                <button type="submit"
                        id="dp-submit"
                        class="dp-add-button">

                    <svg viewBox="0 0 24 24"
                         fill="none"
                         stroke="currentColor"
                         stroke-width="2"
                         stroke-linecap="round"
                         stroke-linejoin="round">

                        <circle cx="9" cy="21" r="1"/>

                        <circle cx="20" cy="21" r="1"/>

                        <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/>

                    </svg>

                    Tambah ke Keranjang

                </button>

            </form>

        <?php elseif ($dpUser === null): ?>

            <a class="dp-add-button"
               href="<?= dpText($dpBase) ?>/auth/login.php">

                Masuk untuk Menyewa →

            </a>

        <?php else: ?>

            <p class="dp-account-note">

                Penyewaan hanya tersedia untuk akun penyewa.

            </p>

        <?php endif; ?>

    </div>

</dialog>

<!-- ==================================================
     DATA PRODUK DARI DATABASE
================================================== -->

<script type="application/json" id="dp-data">
<?= $dpJson ?: '[]' ?>
</script>

<!-- ==================================================
     JAVASCRIPT DETAIL PRODUK
================================================== -->

<script>

(() => {

    'use strict';

    const modal = document.getElementById('dp-modal');
    const dataElement = document.getElementById('dp-data');

    if (!modal || !dataElement) {
        return;
    }

    let products = [];

    try {

        products = JSON.parse(
            dataElement.textContent
        );

    } catch (error) {

        console.error(
            'Gagal membaca detail produk CAMPORA.',
            error
        );

        return;
    }

    const productMap = new Map(
        products.map(product => [
            product.key,
            product
        ])
    );

    const get = id => document.getElementById(id);

    const quantity = get('dp-quantity');

    const minus = get('dp-minus');

    const plus = get('dp-plus');

    const submit = get('dp-submit');

    const image = get('dp-image');

    const icon = get('dp-icon');

    let selectedProduct = null;

    let lastTrigger = null;

    const rupiah = value => {

        return 'Rp' + Number(value)
            .toLocaleString('id-ID');
    };

    const normalize = value => {

        return String(value ?? '')
            .trim()
            .toLowerCase()
            .replace(/\s+/g, ' ');
    };

    // ==============================================
    // MENCARI PRODUK BERDASARKAN CARD
    // ==============================================

    function findProduct(card) {

        // Prioritaskan identitas produk yang eksplisit.

        const explicitKey = card.dataset.productKey;

        if (explicitKey && productMap.has(explicitKey)) {

            return productMap.get(explicitKey);
        }

        const typeInput = card.querySelector(
            'input[name="jenis"]'
        );

        const idInput = card.querySelector(
            'input[name="id_item"]'
        );

        if (typeInput && idInput) {

            const key =
                typeInput.value + '-' + idInput.value;

            if (productMap.has(key)) {

                return productMap.get(key);
            }
        }

        // Untuk pengunjung yang belum login,
        // gunakan nama produk pada card.

        const title = card.querySelector(
            '.gear-title, .card-info h3, h3'
        );

        const name = normalize(
            title?.textContent ||
            card.dataset.name ||
            ''
        );

        if (!name) {
            return null;
        }

        let matches = products.filter(
            product => normalize(product.nama) === name
        );

        if (matches.length === 1) {

            return matches[0];
        }

        // Bedakan alat dan paket jika namanya sama.

        const kind = normalize(
            card.dataset.kind ||
            card.dataset.type ||
            card.dataset.jenis ||
            ''
        );

        if (kind) {

            const productType = kind.includes('paket')
                ? 'paket'
                : kind.includes('alat')
                    ? 'alat'
                    : '';

            if (productType) {

                matches = matches.filter(
                    product => product.jenis === productType
                );
            }
        }

        return matches.length === 1
            ? matches[0]
            : null;
    }

    // ==============================================
    // INFORMASI STOK
    // ==============================================

    function renderStock(product, card) {

        const stock = get('dp-stock');

        stock.className = 'dp-stock';

        const existingStock = card?.querySelector(
            '.stock-label, .stock-badge, .gear-stock, [data-stock-label]'
        );

        // Ambil label stok yang telah dihitung
        // oleh halaman katalog.

        let stockText = existingStock
            ?.textContent
            ?.trim()
            ?.replace(/\s+/g, ' ');

        if (!stockText && card) {

            const stockElement = Array.from(
                card.querySelectorAll('span, small')
            ).find(element => {

                return /^stok hari ini|^stok belum/i.test(
                    element.textContent.trim()
                );
            });

            stockText = stockElement
                ?.textContent
                ?.trim()
                ?.replace(/\s+/g, ' ');
        }

        if (stockText) {

            stock.textContent = stockText;

            if (/habis|tidak tersedia/i.test(stockText)) {

                stock.classList.add('empty');

            } else if (
                /belum dapat|belum tersedia|tidak dapat/i
                    .test(stockText)
            ) {

                stock.classList.add('unknown');
            }

            return;
        }

        // Gunakan stok dari PHP jika tersedia.

        if (product.stok === null) {

            stock.textContent =
                'Ketersediaan diperiksa saat checkout';

            stock.classList.add('unknown');

            return;
        }

        if (product.stok <= 0) {

            stock.textContent = 'Stok hari ini habis';

            stock.classList.add('empty');

            return;
        }

        stock.textContent =
            'Stok hari ini: ' +
            product.stok +
            (product.jenis === 'paket'
                ? ' paket'
                : ' unit');
    }

    // ==============================================
    // RENDER ISI PAKET
    // ==============================================

    function renderPackage(product) {

        const section = get('dp-package');

        const list = get('dp-package-list');

        const saving = get('dp-saving');

        list.replaceChildren();

        saving.hidden = true;

        section.hidden =
            product.jenis !== 'paket';

        if (product.jenis !== 'paket') {

            return;
        }

        if (product.isi_paket.length === 0) {

            const message = document.createElement('p');

            message.className = 'dp-description';

            message.textContent =
                'Komposisi paket belum tersedia.';

            list.append(message);

            return;
        }

        product.isi_paket.forEach(component => {

            const row = document.createElement('div');

            row.className = 'dp-package-item';

            const name = document.createElement('div');

            name.className = 'dp-package-item-name';

            const check = document.createElement('span');

            check.className = 'dp-package-check';

            check.textContent = '✓';

            check.setAttribute('aria-hidden', 'true');

            const nameText = document.createElement('span');

            nameText.textContent = component.nama;

            name.append(check, nameText);

            const qty = document.createElement('span');

            qty.className = 'dp-package-qty';

            qty.textContent =
                component.jumlah + ' unit';

            row.append(name, qty);

            list.append(row);
        });

        // Tampilkan penghematan hanya jika harga
        // paket memang lebih murah dari alat satuan.

        if (product.hemat > 0) {

            get('dp-normal-price').textContent =
                rupiah(product.harga_satuan);

            get('dp-package-price').textContent =
                rupiah(product.tarif);

            get('dp-saving-amount').textContent =
                'Hemat ' +
                rupiah(product.hemat) +
                ' per hari';

            saving.hidden = false;
        }
    }

    // ==============================================
    // PERHITUNGAN SUBTOTAL
    // ==============================================

    function updateSubtotal() {

        if (!quantity || !selectedProduct) {

            return;
        }

        const qty = Number(quantity.value);

        const valid =
            Number.isInteger(qty) &&
            qty >= 1 &&
            qty <= 999;

        get('dp-subtotal').textContent = valid
            ? rupiah(selectedProduct.tarif * qty)
            : '—';

        minus.disabled = !valid || qty <= 1;

        plus.disabled = !valid || qty >= 999;

        submit.disabled =
            !valid ||
            (
                selectedProduct.jenis === 'paket' &&
                selectedProduct.isi_paket.length === 0
            );
    }

    function normalizeQuantity() {

        if (!quantity) {

            return;
        }

        let value = Number(quantity.value);

        if (!Number.isFinite(value)) {

            value = 1;
        }

        value = Math.min(
            999,
            Math.max(1, Math.floor(value))
        );

        quantity.value = value;

        updateSubtotal();
    }

    // ==============================================
    // MEMBUKA POP-UP
    // ==============================================

    function openProduct(product, card, trigger) {

        selectedProduct = product;

        lastTrigger = trigger;

        get('dp-type').textContent =
            product.jenis === 'paket'
                ? 'Paket Camping'
                : 'Alat Satuan';

        get('dp-category').textContent =
            product.kategori;

        get('dp-name').textContent =
            product.nama;

        get('dp-price').textContent =
            rupiah(product.tarif);

        get('dp-description').textContent =
            product.deskripsi ||
            'Deskripsi produk belum tersedia.';

        // ==========================================
        // FOTO PRODUK
        // ==========================================

        image.hidden = true;

        image.removeAttribute('src');

        icon.hidden = false;

        icon.textContent = product.ikon;

        if (product.foto) {

            image.alt = product.nama;

            image.src = product.foto;

            image.hidden = false;

            icon.hidden = true;
        }

        renderStock(product, card);

        renderPackage(product);

        // ==========================================
        // FORM KERANJANG
        // ==========================================

        if (quantity) {

            quantity.value = 1;

            get('dp-input-type').value =
                product.jenis;

            get('dp-input-id').value =
                product.id;

            updateSubtotal();
        }

        if (!modal.open) {

            modal.showModal();
        }

        modal.scrollTop = 0;

        get('dp-close').focus();
    }

    // Jika foto gagal dimuat,
    // kembali menggunakan ikon bawaan.

    image.addEventListener('error', () => {

        image.hidden = true;

        icon.hidden = false;
    });

    // ==============================================
    // AKTIFKAN SELURUH CARD KATALOG
    // ==============================================

    const cards = document.querySelectorAll(
        '.catalog-grid .card, ' +
        '.catalog-grid .gear-card, ' +
        '.gear-card'
    );

    cards.forEach(card => {

        const product = findProduct(card);

        if (!product) {

            console.warn(
                'Detail produk tidak dapat dicocokkan.',
                card
            );

            return;
        }

        card.classList.add('dp-clickable');

        // Buat tombol detail tanpa mengubah
        // form tambah keranjang yang sudah ada.

        const detailButton =
            document.createElement('button');

        detailButton.type = 'button';

        detailButton.className = 'dp-detail-link';

        detailButton.setAttribute(
            'aria-label',
            'Lihat detail ' + product.nama
        );

        detailButton.setAttribute(
            'aria-haspopup',
            'dialog'
        );

        detailButton.innerHTML = `
            Lihat Detail
            <svg viewBox="0 0 24 24"
                 fill="none"
                 stroke="currentColor"
                 stroke-width="2"
                 stroke-linecap="round"
                 stroke-linejoin="round">
                <path d="M7 17 17 7M7 7h10v10"/>
            </svg>
        `;

        const heading = card.querySelector(
            '.gear-title, .card-info h3, h3'
        );

        if (
            heading &&
            !heading.closest('a, button')
        ) {

            heading.insertAdjacentElement(
                'afterend',
                detailButton
            );

        } else {

            card.append(detailButton);
        }

        detailButton.addEventListener('click', event => {

            event.stopPropagation();

            openProduct(
                product,
                card,
                detailButton
            );
        });

        // Seluruh area card dapat diklik.
        // Tombol keranjang dan elemen interaktif
        // tetap menjalankan fungsi aslinya.

        card.addEventListener('click', event => {

            if (
                event.target.closest(
                    'button, a, input, select, textarea, label, form, summary, details'
                )
            ) {

                return;
            }

            openProduct(
                product,
                card,
                detailButton
            );
        });
    });

    // ==============================================
    // TOMBOL JUMLAH
    // ==============================================

    if (quantity) {

        minus.addEventListener('click', () => {

            quantity.value = Math.max(
                1,
                Number(quantity.value) - 1
            );

            updateSubtotal();
        });

        plus.addEventListener('click', () => {

            quantity.value = Math.min(
                999,
                Number(quantity.value) + 1
            );

            updateSubtotal();
        });

        quantity.addEventListener(
            'input',
            updateSubtotal
        );

        quantity.addEventListener(
            'change',
            normalizeQuantity
        );

        get('dp-form').addEventListener(
            'submit',
            event => {

                if (!selectedProduct) {

                    event.preventDefault();

                    return;
                }

                updateSubtotal();

                if (
                    !quantity.validity.valid ||
                    submit.disabled
                ) {

                    event.preventDefault();

                    return;
                }

                submit.disabled = true;

                submit.textContent =
                    'Menambahkan...';
            }
        );
    }

    // ==============================================
    // MENUTUP MODAL
    // ==============================================

    get('dp-close').addEventListener(
        'click',
        () => modal.close()
    );

    // Klik di luar pop-up.

    modal.addEventListener('click', event => {

        if (event.target === modal) {

            modal.close();
        }
    });

    // Kembalikan fokus ke tombol detail.
    // Tombol Escape juga didukung dialog bawaan.

    modal.addEventListener('close', () => {

        if (lastTrigger) {

            lastTrigger.focus({
                preventScroll: true
            });
        }

        selectedProduct = null;
    });

})();

</script>