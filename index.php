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

    // Stok untuk tanggal hari ini, mengikuti pemeriksaan checkout.
    // Reservasi aktif yang belum memiliki alokasi juga diperhitungkan.
    try {
        $tanggalStok = date('Y-m-d');
        $stmt = $koneksi->prepare("SELECT ua.id_alat, COUNT(*) AS stok
            FROM unit_alat ua
            WHERE ua.status_fisik = 'layak'
              AND ua.dinonaktifkan_pada IS NULL
              AND NOT EXISTS (
                  SELECT 1 FROM alokasi_unit au
                  JOIN reservasi r ON r.id_reservasi = au.id_reservasi
                  WHERE au.id_unit = ua.id_unit AND au.dilepas_pada IS NULL
                    AND r.status_reservasi IN ('menunggu_persetujuan','confirmed','diambil','pengembalian')
                    AND r.tanggal_mulai <= ? AND r.tanggal_akhir >= ?
              )
            GROUP BY ua.id_alat");
        $stmt->bind_param('ss', $tanggalStok, $tanggalStok);
        $stmt->execute();
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $stokAlat[(int) $row['id_alat']] = (int) $row['stok'];
        }
        $stmt->close();

        $stmt = $koneksi->prepare("SELECT kebutuhan.id_alat,
            SUM(GREATEST(kebutuhan.jumlah - COALESCE(x.jumlah, 0), 0)) AS kurang
            FROM (
                SELECT dr.id_detail, dr.id_reservasi, dr.id_alat, dr.jumlah
                FROM detail_reservasi dr WHERE dr.id_alat IS NOT NULL
                UNION ALL
                SELECT dr.id_detail, dr.id_reservasi, dp.id_alat,
                    dr.jumlah * dp.jumlah AS jumlah
                FROM detail_reservasi dr
                JOIN detail_paket dp ON dp.id_paket = dr.id_paket
            ) kebutuhan
            JOIN reservasi r ON r.id_reservasi = kebutuhan.id_reservasi
            LEFT JOIN (
                SELECT au.id_detail, ua.id_alat, COUNT(*) AS jumlah
                FROM alokasi_unit au JOIN unit_alat ua ON ua.id_unit = au.id_unit
                WHERE au.dilepas_pada IS NULL
                GROUP BY au.id_detail, ua.id_alat
            ) x ON x.id_detail = kebutuhan.id_detail AND x.id_alat = kebutuhan.id_alat
            WHERE r.status_reservasi IN ('menunggu_persetujuan','confirmed','diambil','pengembalian')
              AND r.tanggal_mulai <= ? AND r.tanggal_akhir >= ?
            GROUP BY kebutuhan.id_alat");
        $stmt->bind_param('ss', $tanggalStok, $tanggalStok);
        $stmt->execute();
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $id = (int) $row['id_alat'];
            $stokAlat[$id] = max(0, ($stokAlat[$id] ?? 0) - (int) $row['kurang']);
        }
        $stmt->close();

        // Stok paket adalah kapasitas terendah dari seluruh komponennya.
        $komposisi = $koneksi->query('SELECT id_paket, id_alat, jumlah FROM detail_paket');
        while ($row = $komposisi->fetch_assoc()) {
            $idPaket = (int) $row['id_paket'];
            $jumlah = (int) $row['jumlah'];
            $kapasitas = $jumlah > 0 ? intdiv($stokAlat[(int) $row['id_alat']] ?? 0, $jumlah) : 0;
            $stokPaket[$idPaket] = isset($stokPaket[$idPaket])
                ? min($stokPaket[$idPaket], $kapasitas) : $kapasitas;
        }
        $stokTersedia = true;
    } catch (mysqli_sql_exception $e) {
        error_log($e->getMessage());
    }

    $articleQuery = $koneksi->query("
        SELECT judul, isi
        FROM artikel
        WHERE status_publikasi = 'terbit'
        ORDER BY diterbitkan_pada DESC, id_artikel DESC
        LIMIT 3
    ");

    while ($row = $articleQuery->fetch_assoc()) {
        $articles[] = $row;
    }
} catch (mysqli_sql_exception $exception) {
    $error = 'Sebagian data CAMPORA belum bisa ditampilkan.';
}

function camporaText($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function camporaGearIcon(array $item): string
{
    if ($item['jenis'] === 'Paket') {
        return '🎒';
    }

    $name = strtolower($item['kategori'] . ' ' . $item['nama']);

    foreach ([
        'tenda' => '⛺',
        'matras' => '🛏️',
        'tidur' => '🛏️',
        'lamp' => '🏮',
        'penerangan' => '🏮',
        'masak' => '🍳',
        'kompor' => '🍳',
    ] as $keyword => $icon) {
        if (strpos($name, $keyword) !== false) {
            return $icon;
        }
    }

    return '🎒';
}

$user = $_SESSION['pengguna'] ?? null;
$flashKeranjang = $_SESSION['flash_keranjang'] ?? null;
unset($_SESSION['flash_keranjang']);
$today = date('Y-m-d');
$contact = defined('CAMPORA_KONTAK') ? CAMPORA_KONTAK : '';
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>CAMPORA · Sewa alat camping</title>
    <meta name="theme-color" content="#142030">

    <style>
:root{
--ink:#142030;--sea:#1e3442;--plum:#732553;--pink:#ff5c8d;--tan:#e9d8c8;--blue:#85a3b2;--paper:#f7eee6;--card:#fff8f1;--muted:#655b60;--clay:inset 1px 2px 2px #ffffffde,inset -2px -3px 5px #b99b8433,0 7px 18px #43293d12;}
*{
box-sizing:border-box;}
[hidden]{
display:none !important;}
body{
margin:0;color:var(--ink);background:var(--paper);font-family:"Plus Jakarta Sans","Segoe UI",Arial,sans-serif;line-height:1.55;}
h1,h2,h3,p,form{
margin:0;}
a{
color:inherit;text-decoration:none;}
button,input,select{
font:inherit;}
button{
cursor:pointer;}
button,a{
-webkit-tap-highlight-color:transparent;}
:focus-visible{
outline:3px solid #a93168;outline-offset:4px;}
.wrap{
width:min(1160px,calc(100% - 48px));margin-inline:auto;}
section[id],footer[id]{
scroll-margin-top:22px;}
.hero{
position:relative;isolation:isolate;overflow:hidden;color:#fff8f3;background:linear-gradient(135deg,var(--ink),var(--sea) 48%,var(--plum));}
.hero-art,.hero-shade{
position:absolute;inset:0;pointer-events:none;}
.hero-art{
z-index:-2;background:url("assets/img/hero-campora.png") center 65% / cover no-repeat;}
.hero-shade{
z-index:-1;background:linear-gradient( 90deg,#101a30e8 0%,#142030af 32%,#14203024 63%,transparent 85% );}
.nav-shell{
padding-top:24px;}
.navbar{
position:relative;z-index:5;display:flex;align-items:center;gap:16px;min-height:66px;padding:10px 14px 10px 24px;border:1px solid #ffffff33;border-radius:36px;background:linear-gradient(110deg,#142030f5,#1e3442f5 65%,#47223eef);box-shadow:inset 0 1px 1px #ffffff2b,0 8px 25px #090f223b;}
.brand{
display:inline-flex;align-items:center;gap:9px;color:#fff8f3;font-weight:850;font-size:21px;letter-spacing:.035em;}
.brand svg{
width:32px;height:30px;}
.nav-content{
flex:1;display:flex;align-items:center;justify-content:space-between;gap:14px;}
.nav-links,.nav-account,.hero-actions,.filters{
display:flex;align-items:center;gap:8px;flex-wrap:wrap;}
.nav-links{
margin-inline:auto;}
.nav-links a,.nav-toggle{
padding:9px 13px;border-radius:24px;font-size:14px;font-weight:650;}
.nav-links a:hover,.nav-links a:focus-visible{
background:#ffffff19;}
.nav-account .username{
max-width:15ch;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
.pill,.nav-toggle{
display:inline-flex;align-items:center;justify-content:center;gap:12px;min-height:42px;padding:10px 19px;border:1px solid transparent;border-radius:999px;font-weight:750;line-height:1.2;}
.pink{
color:var(--ink);background:linear-gradient(155deg,#ff9bb8,var(--pink) 70%);box-shadow:inset 0 2px 2px #ffc4d6,inset 0 -2px 3px #9b31594d,0 4px 12px #32102333;}
.ghost,.nav-toggle{
color:#fff8f3;background:#14203066;border-color:#ffffff70;}
.nav-toggle{
display:none;}
.hero:focus-visible{
outline-color:#ffb4cc;}
.hero-body{
display:flex;align-items:center;min-height:clamp(465px,64vh,650px);padding-block:60px 84px;}
.hero-copy{
max-width:570px;}
h1{
font-size:clamp(64px,7.2vw,108px);font-weight:800;line-height:.95;letter-spacing:-.075em;}
h1 span{
color:#ffd0df;}
.hero-copy p{
max-width:385px;margin-block:22px 27px;font-size:clamp(16px,1.4vw,19px);color:#fff3ee;}
.hero-actions .pill{
min-height:48px;}
.section{
padding-top:clamp(46px,6vw,80px);}
.section-head{
display:flex;justify-content:space-between;align-items:end;flex-wrap:wrap;gap:16px;margin-bottom:22px;}
h2{
font-size:clamp(29px,4vw,48px);line-height:1.08;letter-spacing:-.055em;}
h3{
line-height:1.25;letter-spacing:-.025em;}
.filters button{
min-height:40px;padding:8px 16px;border:1px solid #d8c6b8;border-radius:999px;background:var(--card);color:var(--ink);font-weight:650;}
.filters [aria-pressed="true"]{
color:white;background:var(--plum);border-color:var(--plum);}
.catalog-grid,.steps{
display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:18px;}
.card,.panel,.step,.article{
border:1px solid #eadcd0;border-radius:24px;background:var(--card);box-shadow:var(--clay);}
.card{
display:flex;flex-direction:column;gap:9px;padding:14px;min-width:0;}
.gear-art{
display:grid;place-items:center;height:clamp(130px,14vw,185px);border-radius:16px;background:radial-gradient(ellipse at 35% 16%,#fff8ef,#e9d8c8 73%,#d7bca9);}
.card:nth-child(3n + 2) .gear-art{
background:radial-gradient(ellipse at 35% 16%,#ebf2ed,#c2d2d2 73%,#a6babf);}
.card:nth-child(3n) .gear-art{
background:radial-gradient(ellipse at 35% 16%,#fff0eb,#eacdd1 73%,#d8b6bd);}
.gear-art span{
font-size:clamp(58px,6vw,86px);line-height:1;filter:drop-shadow(0 9px 5px #4a35412b);}
.card-info{
padding:4px 5px;}
.card-info small{
color:var(--plum);font-weight:750;}
.card-info h3{
margin-block:4px 6px;font-size:21px;}
.card-info p,.article p{
color:var(--muted);}
.card-bottom{
display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-top:auto;padding:7px 5px 4px;}
.card-bottom small{
font-weight:400;}
.choose{
padding:9px 15px;font-size:14px;}
.calculator{
display:grid;grid-template-columns:1.2fr .8fr;overflow:hidden;}
.calc-form,.receipt{
padding:clamp(22px,4vw,42px);}
.fields{
display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:15px;margin-top:22px;}
label{
display:grid;gap:6px;font-size:14px;font-weight:700;}
input,select{
width:100%;min-width:0;padding:11px;border:1px solid #cbbcaf;border-radius:12px;color:var(--ink);background:#fffdf9;}
.receipt{
display:flex;flex-direction:column;justify-content:center;gap:12px;color:#fff7f1;background:radial-gradient(ellipse at 100% 100%,#732553,transparent 72%),linear-gradient(120deg,var(--ink),var(--sea));}
.receipt h3{
font-size:20px;}
.receipt strong{
font-size:clamp(30px,4vw,48px);line-height:1.1;}
.receipt p{
color:#f2e4df;}
.step{
padding:22px;}
.step-number{
display:inline-grid;place-items:center;width:36px;height:36px;margin-bottom:15px;border-radius:50%;color:#fff;background:var(--plum);font-weight:750;}
.step p{
margin-top:8px;color:var(--muted);}
.article{
padding:16px 20px;margin-top:12px;}
.article summary{
cursor:pointer;font-weight:750;}
.article p{
margin-top:12px;white-space:pre-line;}
.notice{
margin-block:12px;color:var(--plum);}
footer{
margin-top:62px;padding-block:32px;color:#fff8f3;background:var(--ink);}
.footer-inner{
display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:18px;}
footer a{
text-decoration:underline;text-underline-offset:4px;}
@media (max-width:900px){
.navbar{
flex-wrap:wrap;justify-content:space-between;}
.navbar[data-ready] .nav-toggle{
display:inline-flex;}
.nav-content{
flex-basis:100%;flex-direction:column;align-items:stretch;padding:4px 0 8px;}
.navbar[data-ready][data-open="false"] .nav-content{
display:none;}
.nav-links{
margin:0;}
.nav-account{
padding:10px 7px 0;border-top:1px solid #ffffff26;}
.catalog-grid{
grid-template-columns:repeat(2,minmax(0,1fr));}
}
@media (max-width:650px){
.wrap{
width:calc(100% - 32px);}
.nav-shell{
padding-top:14px;}
.navbar{
min-height:56px;padding:7px 10px 7px 16px;border-radius:25px;}
.brand{
font-size:18px;}
.nav-links{
gap:2px;}
.nav-links a{
padding:8px 10px;}
.hero-body{
align-items:flex-start;min-height:565px;padding-block:40px 230px;}
.hero-art{
background-size:auto 83%;background-position:74% bottom;}
.hero-shade{
background:linear-gradient(180deg,#142030 4%,#142030ea 22%,#14203097 42%,transparent 66%);}
h1{
font-size:clamp(52px,12vw,72px);}
.hero-copy p{
max-width:320px;margin-block:14px 18px;}
.hero-actions .pill{
min-height:42px;padding:10px 15px;}
.catalog-grid{
gap:10px;}
.card{
padding:8px;border-radius:18px;}
.gear-art{
height:100px;}
.gear-art span{
font-size:48px;}
.card-info h3{
font-size:17px;}
.card-info p{
font-size:14px;}
.card-bottom{
align-items:flex-start;}
.choose{
width:100%;}
.calculator,.steps{
grid-template-columns:1fr;}
.section-head{
align-items:flex-start;}
}
@media (max-width:380px){
.fields{
grid-template-columns:1fr;}
.filters{
gap:4px;}
.filters button{
padding-inline:11px;}
}
@media (prefers-reduced-motion:no-preference){
.pill,.filters button{
transition:transform .18s ease,filter .18s ease;}
.pill:hover,.filters button:hover{
filter:brightness(1.05);}
.pill:active,.filters button:active{
transform:translateY(2px);}
}

.flash-keranjang{padding:14px 20px;margin-bottom:20px;border-radius:16px;font-weight:600;}
.flash-success{background:#e2f2e6;color:#23633b;}
.flash-error{background:#ffe1e5;color:#9c2848;}
.stock-label{display:inline-flex;align-items:center;gap:6px;padding:5px 10px;margin-top:9px;border-radius:999px;font-size:12px;font-weight:700;background:#e2f2e6;color:#23633b;}
.stock-label.empty{background:#ffe1e5;color:#9c2848;}
.stock-label.unknown{background:#eee4dc;color:#655b60;}
.stock-caption{font-size:13px;color:var(--muted);margin:-8px 0 18px;}
.cart-form{max-width:100%;}
.cart-form .choose{gap:7px;}
.cart-form svg{flex-shrink:0;}
@media(max-width:650px){.cart-form{width:100%;}}
    </style>
</head>

<body id="atas">
<header class="hero">
    <div class="hero-art" aria-hidden="true"></div>
    <div class="hero-shade" aria-hidden="true"></div>

    <div class="wrap nav-shell">
    <?php require __DIR__ . '/includes/publik/navbar.php'; ?>
    </div>

    <div class="wrap hero-body">
        <div class="hero-copy">
            <h1>Sewa alat<br><span>camping.</span></h1>
            <p>Pilih tenda, matras, dan perlengkapan untuk perjalananmu.
               Tersedia satuan atau satu paket kemah.</p>
            <div class="hero-actions">
                <a class="pill pink" href="#katalog">Lihat katalog <span aria-hidden="true">→</span></a>
                <a class="pill ghost" href="#simulasi">Hitung biaya</a>
            </div>
        </div>
    </div>
</header>

<main class="wrap">
    <section class="section" id="katalog">
        <div class="section-head">
            <h2>Katalog alat camping</h2>

            <div class="filters" role="group" aria-label="Filter katalog">
                <?php foreach (['Semua', 'Alat satuan', 'Paket'] as $filter): ?>
                    <button type="button"
                            data-filter="<?= camporaText($filter) ?>"
                            aria-pressed="<?= $filter === 'Semua' ? 'true' : 'false' ?>">
                        <?= camporaText($filter) ?>
                    </button>
                <?php endforeach; ?>
            </div>
        </div>

        <?php if ($error !== ''): ?>
            <p class="notice" role="status"><?= camporaText($error) ?></p>
        <?php endif; ?>

        <?php if (is_array($flashKeranjang)): ?>
            <div class="flash-keranjang <?= ($flashKeranjang['tipe'] ?? '') === 'success' ? 'flash-success' : 'flash-error' ?>" role="status">
                <?= camporaText($flashKeranjang['pesan'] ?? '') ?>
            </div>
        <?php endif; ?>

        <p class="stock-caption">Stok untuk hari ini. Stok alat satuan dan paket berbagi inventaris; ketersediaan untuk tanggal sewa pilihanmu diperiksa saat checkout.</p>
        <div class="catalog-grid">
            <?php foreach ($items as $item): ?>
                <article class="card" data-kind="<?= camporaText($item['jenis']) ?>">
                    <div class="gear-art" aria-hidden="true">
                        <span><?= camporaGearIcon($item) ?></span>
                    </div>

                    <div class="card-info">
                        <small><?= camporaText($item['kategori']) ?></small>
                        <h3><?= camporaText($item['nama']) ?></h3>
                        <p><?= camporaText($item['deskripsi']) ?></p>
                        <?php
                        $idStok = (int) $item['id_item'];
                        $stok = $item['jenis_reservasi'] === 'paket'
                            ? ($stokPaket[$idStok] ?? 0) : ($stokAlat[$idStok] ?? 0);
                        ?>
                        <?php if (!$stokTersedia): ?>
                            <span class="stock-label unknown">Stok belum dapat ditampilkan</span>
                        <?php elseif ($stok > 0): ?>
                            <span class="stock-label">Stok hari ini: <?= $stok ?> <?= $item['jenis_reservasi'] === 'paket' ? 'paket' : 'unit' ?></span>
                        <?php else: ?>
                            <span class="stock-label empty">Stok hari ini habis</span>
                        <?php endif; ?>
                    </div>

                    <div class="card-bottom">
                        <b>
                            Rp<?= number_format((float) $item['tarif'], 0, ',', '.') ?>
                            <small>/ hari</small>
                        </b>
                        <?php if (($user['role'] ?? '') === 'user'): ?>
                            <form class="cart-form" action="user/keranjang/tambah.php" method="POST">
                                <input type="hidden" name="token" value="<?= camporaText(keranjangToken()) ?>">
                                <input type="hidden" name="jenis" value="<?= camporaText($item['jenis_reservasi']) ?>">
                                <input type="hidden" name="id_item" value="<?= (int) $item['id_item'] ?>">
                                <input type="hidden" name="jumlah" value="1">
                                <button type="submit" class="pill pink choose"
                                        aria-label="Tambahkan <?= camporaText($item['nama']) ?> ke keranjang">
                                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <circle cx="9" cy="21" r="1"/>
                                        <circle cx="20" cy="21" r="1"/>
                                        <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/>
                                    </svg>
                                    Tambah ke Keranjang
                                </button>
                            </form>
                        <?php elseif ($user === null): ?>
                            <a class="pill pink choose" href="auth/login.php">Masuk untuk Menyewa</a>
                        <?php else: ?>
                            <small style="color:var(--muted)">Khusus akun penyewa</small>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>

        <p class="notice" id="catalog-empty" <?= $items ? 'hidden' : '' ?>>
            Belum ada perlengkapan untuk pilihan ini.
        </p>
    </section>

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
                        <input type="number" id="qty" min="1" step="1" value="1" required>
                    </label>

                    <label>
                        Mulai sewa
                        <input type="date" id="start" min="<?= $today ?>"
                               value="<?= $today ?>" required>
                    </label>

                    <label>
                        Hari terakhir sewa
                        <input type="date" id="end" min="<?= $today ?>"
                               value="<?= $today ?>" required>
                    </label>
                </div>
            </div>

            <div class="receipt" aria-live="polite" aria-atomic="true">
                <h3>Estimasi biaya</h3>
                <strong id="total">—</strong>
                <p id="breakdown"></p>
                <p id="due"></p>
            </div>
        </div>
    </section>

    <section class="section" id="panduan">
        <div class="section-head"><h2>Cara reservasi</h2></div>

        <div class="steps">
            <article class="step">
                <span class="step-number">1</span>
                <h3>Pilih perlengkapan</h3>
                <p>Masukkan alat atau paket ke keranjang, lalu tentukan jumlah unit dan tanggal sewa saat checkout.</p>
            </article>

            <article class="step">
                <span class="step-number">2</span>
                <h3>Bayar dan tunggu konfirmasi</h3>
                <p>Pembayaran QRIS simulasi menahan stok untuk pesananmu.
                   Admin kemudian memeriksa dan mengonfirmasi pesanan.</p>
            </article>

            <article class="step">
                <span class="step-number">3</span>
                <h3>Ambil alat di loket</h3>
                <p>Tunjukkan kode booking yang sudah dikonfirmasi.
                   Pengambilan dimulai pukul 07.00 WIB pada tanggal sewa.</p>
            </article>
        </div>
    </section>

    <section class="section" id="artikel">
        <div class="section-head"><h2>Catatan berkemah</h2></div>

        <?php foreach ($articles as $article): ?>
            <details class="article">
                <summary><?= camporaText($article['judul']) ?></summary>
                <p><?= camporaText($article['isi']) ?></p>
            </details>
        <?php endforeach; ?>

        <?php if (!$articles): ?>
            <p>Belum ada artikel terbit.</p>
        <?php endif; ?>
    </section>
</main>

<footer id="kontak">
    <div class="wrap footer-inner">
        <div>
            <strong>CAMPORA</strong>
            <p>Reservasi online 24 jam</p>
        </div>
        <div>
            <strong>Kontak & layanan loket</strong>
            <p>06.00–23.00 WIB</p>
            <?php if ($contact !== ''): ?>
                <p><?= camporaText($contact) ?></p>
            <?php endif; ?>
        </div>
        <a href="#atas">Kembali ke atas ↑</a>
    </div>
</footer>

<script>
    const navbar = document.getElementById('navbar');
    const navToggle = document.getElementById('nav-toggle');
    const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)');

    function setMenu(open) {
        navbar.dataset.open = String(open);
        navToggle.setAttribute('aria-expanded', String(open));
        navToggle.textContent = open ? 'Tutup' : 'Menu';
    }

    navbar.dataset.ready = 'true';
    setMenu(false);

    navToggle.addEventListener('click', () => {
        setMenu(navbar.dataset.open !== 'true');
    });

    navbar.querySelectorAll('a').forEach(link => {
        link.addEventListener('click', () => setMenu(false));
    });

    navbar.addEventListener('keydown', event => {
        if (event.key === 'Escape' && navbar.dataset.open === 'true') {
            setMenu(false);
            navToggle.focus();
        }
    });

    const filters = document.querySelectorAll('[data-filter]');
    const cards = document.querySelectorAll('.card[data-kind]');
    const emptyMessage = document.getElementById('catalog-empty');

    filters.forEach(button => {
        button.addEventListener('click', () => {
            const filter = button.dataset.filter;
            let count = 0;

            filters.forEach(item => {
                item.setAttribute('aria-pressed', String(item === button));
            });

            cards.forEach(card => {
                const visible = filter === 'Semua' || card.dataset.kind === filter;
                card.hidden = !visible;
                if (visible) count++;
            });

            emptyMessage.hidden = count > 0;
        });
    });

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
        end.min = start.value || start.min;
        const hasProduct = product.selectedIndex >= 0;

        if (!hasProduct || !qty.validity.valid || !start.validity.valid || !end.validity.valid) {
            total.textContent = '—';
            breakdown.textContent = hasProduct
                ? 'Periksa jumlah unit dan rentang tanggal sewa.'
                : 'Belum ada perlengkapan untuk dihitung.';
            due.textContent = '';
            return;
        }

        const days = (end.valueAsNumber - start.valueAsNumber) / day + 1;
        const units = qty.valueAsNumber;
        const rate = Number(product.value);
        const returnDate = new Date(end.valueAsNumber + day);

        total.textContent = rupiah.format(rate * units * days);
        breakdown.textContent = `${rupiah.format(rate)} × ${units} unit × ${days} hari`;
        due.textContent = 'Batas kembali: ' + returnDate.toLocaleDateString('id-ID', {
            day: 'numeric',
            month: 'long',
            year: 'numeric',
            timeZone: 'UTC'
        }) + ', pukul 07.00 WIB.';
    }

    document.getElementById('fields').addEventListener('input', updateEstimate);

    updateEstimate();
</script>

<!-- Animasi memakai CDN. Konten dan kalkulator bisa berjalan secara lokal. -->
<script defer src="https://cdn.jsdelivr.net/npm/gsap@3.12.5/dist/gsap.min.js"></script>
<script defer src="https://cdn.jsdelivr.net/npm/lenis@1.1.20/dist/lenis.min.js"></script>

<script type="module">
    if (!reduceMotion.matches) {
        if (window.gsap) {
            window.gsap.from('.hero-copy > *', {
                y: 18,
                opacity: 0,
                duration: 0.65,
                stagger: 0.08,
                ease: 'power2.out',
                clearProps: 'transform,opacity'
            });
        }

        if (window.Lenis) {
            const lenis = new window.Lenis({ autoRaf: true });

            document.querySelectorAll('a[href^="#"]').forEach(link => {
                link.addEventListener('click', event => {
                    if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;

                    const target = document.getElementById(link.hash.slice(1));
                    if (!target) return;

                    event.preventDefault();
                    lenis.scrollTo(target, {
                        offset: -16,
                        duration: 0.85,
                        onComplete: () => {
                            history.replaceState(null, '', link.hash);
                            if (!target.hasAttribute('tabindex')) target.tabIndex = -1;
                            target.focus({ preventScroll: true });
                        }
                    });
                });
            });
        }

        try {
            const { animate } = await import(
                'https://cdn.jsdelivr.net/npm/motion@12.6.2/+esm'
            );

            if (window.matchMedia('(hover: hover)').matches) {
                document.querySelectorAll('.card').forEach(card => {
                    card.addEventListener('pointerenter', () => {
                        animate(card, { y: -4 }, { duration: 0.18 });
                    });

                    card.addEventListener('pointerleave', () => {
                        animate(card, { y: 0 }, { duration: 0.18 });
                    });
                });
            }
        } catch {
            // Kartu tetap dapat dipilih saat CDN animasi tidak tersedia.
        }
    }
</script>
</body>
</html>