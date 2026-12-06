<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . '/includes/akses.php';
require_once $root . '/includes/user/keranjang.php';

$user = wajibRole($koneksi, ['user']);
$idPengguna = (int) $user['id_pengguna'];

function esc($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function rp($value): string {
    return 'Rp' . number_format((float) $value, 0, ',', '.');
}
function postText(string $key, string $default = ''): string {
    $value = $_POST[$key] ?? $default;
    return is_string($value) ? trim($value) : '';
}
function kembali(string $pesan): void {
    $_SESSION['flash_cart'] = ['tipe' => 'error', 'pesan' => $pesan];
    header('Location: index.php', true, 303);
    exit;
}
function pilihItem(mysqli $db, int $idPengguna, array $ids): array {
    $map = array_column(keranjangDaftar($db, $idPengguna), null, 'id_detail_keranjang');
    $hasil = [];
    foreach ($ids as $id) {
        if (!isset($map[$id]) || (int) $map[$id]['aktif'] !== 1) {
            throw new DomainException('Pilihan barang berubah atau tidak tersedia. Periksa keranjang kembali.');
        }
        $hasil[] = $map[$id];
    }
    return $hasil;
}
function tandaRingkasan(array $items): string {
    $data = [];
    foreach ($items as $item) {
        $data[] = [(int) $item['id_detail_keranjang'], (int) $item['jumlah'], (string) $item['tarif_harian']];
    }
    return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
}

// Checkout hanya menerima POST dari keranjang atau formulir checkout.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php', true, 303);
    exit;
}
if (!keranjangTokenValid($_POST['token'] ?? null)) {
    http_response_code(403);
    exit('Token keamanan tidak valid. Muat ulang halaman keranjang.');
}
$aksi = postText('langkah');
if (!in_array($aksi, ['pilih', 'pesan'], true)) {
    kembali('Permintaan checkout tidak valid.');
}
$pilihan = $_POST['pilihan'] ?? [];
if (!is_array($pilihan) || !$pilihan) {
    kembali('Pilih minimal satu barang terlebih dahulu.');
}
$ids = [];
foreach ($pilihan as $nilai) {
    $id = filter_var($nilai, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) kembali('Pilihan barang tidak valid.');
    $ids[$id] = $id;
}
$ids = array_values($ids);
sort($ids, SORT_NUMERIC);
try {
    $items = pilihItem($koneksi, $idPengguna, $ids);
} catch (DomainException $e) {
    kembali($e->getMessage());
}

$stmt = $koneksi->prepare('SELECT no_telepon FROM pengguna WHERE id_pengguna = ?');
$stmt->bind_param('i', $idPengguna);
$stmt->execute();
$akun = $stmt->get_result()->fetch_assoc();
$stmt->close();

$hariIni = date('Y-m-d');
$nama = postText('nama_kontak', (string) $user['nama']);
$email = postText('email_kontak', (string) $user['email']);
$telepon = postText('telepon_kontak', (string) ($akun['no_telepon'] ?? ''));
$mulai = postText('tanggal_mulai', $hariIni);
$akhir = postText('tanggal_akhir', $hariIni);
$error = '';

if ($aksi === 'pesan') {
    $d1 = DateTimeImmutable::createFromFormat('!Y-m-d', $mulai);
    $d2 = DateTimeImmutable::createFromFormat('!Y-m-d', $akhir);
    if ($nama === '' || strlen($nama) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL)
        || strlen($email) > 190 || $telepon === '' || strlen($telepon) > 24) {
        $error = 'Periksa kembali nama, email, dan nomor telepon.';
    } elseif (!$d1 || !$d2 || $d1->format('Y-m-d') !== $mulai || $d2->format('Y-m-d') !== $akhir
        || $mulai < $hariIni || $akhir < $mulai) {
        $error = 'Rentang tanggal penyewaan tidak valid.';
    } elseif (($hari = (int) $d1->diff($d2)->days + 1) > 3) {
        $error = 'Durasi penyewaan maksimal 3 hari.';
    } else {
        $transaksi = false;
        try {
            // Gunakan data terbaru setelah transaksi lain selesai mengunci stok.
            $koneksi->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $koneksi->begin_transaction();
            $transaksi = true;

            // Kunci keranjang dan semua detail milik akun ini.
            $stmt = $koneksi->prepare('SELECT id_keranjang FROM keranjang WHERE id_pengguna = ? FOR UPDATE');
            $stmt->bind_param('i', $idPengguna);
            $stmt->execute();
            $cart = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$cart) throw new DomainException('Keranjang sudah kosong.');
            $idCart = (int) $cart['id_keranjang'];
            $stmt = $koneksi->prepare('SELECT id_detail_keranjang FROM detail_keranjang WHERE id_keranjang = ? ORDER BY id_detail_keranjang FOR UPDATE');
            $stmt->bind_param('i', $idCart);
            $stmt->execute();
            $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            $items = pilihItem($koneksi, $idPengguna, $ids);

            // Kunci katalog dan komposisi paket; kumpulkan kebutuhan fisik.
            $kebutuhan = [];
            $total = 0;
            foreach ($items as &$item) {
                $jenis = $item['jenis'];
                $idItem = (int) ($jenis === 'alat' ? $item['id_alat'] : $item['id_paket']);
                $jumlah = (int) $item['jumlah'];
                keranjangValidasiJumlah($jumlah);
                $sql = $jenis === 'alat'
                    ? 'SELECT nama_alat AS nama, tarif_harian, aktif FROM alat WHERE id_alat = ? FOR UPDATE'
                    : 'SELECT nama_paket AS nama, tarif_harian, aktif FROM paket WHERE id_paket = ? FOR UPDATE';
                $stmt = $koneksi->prepare($sql);
                $stmt->bind_param('i', $idItem);
                $stmt->execute();
                $produk = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if (!$produk || (int) $produk['aktif'] !== 1) {
                    throw new DomainException('Ada perlengkapan yang tidak aktif lagi.');
                }
                $item['nama'] = $produk['nama'];
                $item['tarif_harian'] = $produk['tarif_harian'];
                $total += (float) $produk['tarif_harian'] * $jumlah * $hari;

                if ($jenis === 'alat') {
                    $komponen = [['id_alat' => $idItem, 'jumlah' => 1]];
                } else {
                    $stmt = $koneksi->prepare('SELECT id_alat, jumlah FROM detail_paket WHERE id_paket = ? ORDER BY id_alat FOR UPDATE');
                    $stmt->bind_param('i', $idItem);
                    $stmt->execute();
                    $komponen = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                    $stmt->close();
                    if (!$komponen) throw new DomainException('Paket ' . $item['nama'] . ' belum memiliki komposisi.');
                }
                foreach ($komponen as $k) {
                    $idAlat = (int) $k['id_alat'];
                    $kebutuhan[$idAlat][(int) $item['id_detail_keranjang']] = (int) $k['jumlah'] * $jumlah;
                }
            }
            unset($item);
            if (!hash_equals(tandaRingkasan($items), postText('ringkasan'))) {
                throw new DomainException('Harga atau jumlah barang berubah. Periksa ringkasan terbaru lalu konfirmasi kembali.');
            }

            // Kunci stok dengan urutan ID alat yang konsisten.
            ksort($kebutuhan, SORT_NUMERIC);
            $alokasi = [];
            foreach ($kebutuhan as $idAlat => $rincian) {
                $stmt = $koneksi->prepare("SELECT id_unit FROM unit_alat WHERE id_alat = ? AND status_fisik = 'layak' AND dinonaktifkan_pada IS NULL ORDER BY id_unit FOR UPDATE");
                $stmt->bind_param('i', $idAlat);
                $stmt->execute();
                $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $stmt->close();

                // Cadangkan kebutuhan booking lama yang belum memiliki alokasi.
                $stmt = $koneksi->prepare("SELECT COALESCE(SUM(GREATEST(
                    CASE WHEN dr.id_alat = ? THEN dr.jumlah
                         WHEN dr.id_paket IS NOT NULL THEN dr.jumlah * dp.jumlah
                         ELSE 0 END - COALESCE(x.jumlah,0), 0)),0) AS kurang
                    FROM detail_reservasi dr JOIN reservasi r ON r.id_reservasi = dr.id_reservasi
                    LEFT JOIN detail_paket dp ON dp.id_paket = dr.id_paket AND dp.id_alat = ?
                    LEFT JOIN (SELECT au.id_detail, ua.id_alat, COUNT(*) AS jumlah
                        FROM alokasi_unit au JOIN unit_alat ua ON ua.id_unit = au.id_unit
                        WHERE au.dilepas_pada IS NULL GROUP BY au.id_detail, ua.id_alat) x
                        ON x.id_detail = dr.id_detail AND x.id_alat = ?
                    WHERE r.status_reservasi IN ('menunggu_persetujuan','confirmed','diambil','pengembalian')
                      AND r.tanggal_mulai <= ? AND r.tanggal_akhir >= ?
                      AND (dr.id_alat = ? OR dp.id_alat = ?)");
                $stmt->bind_param('iiissii', $idAlat, $idAlat, $idAlat, $akhir, $mulai, $idAlat, $idAlat);
                $stmt->execute();
                $legacy = (int) $stmt->get_result()->fetch_assoc()['kurang'];
                $stmt->close();

                $stmt = $koneksi->prepare("SELECT ua.id_unit FROM unit_alat ua
                    WHERE ua.id_alat = ? AND ua.status_fisik = 'layak' AND ua.dinonaktifkan_pada IS NULL
                    AND NOT EXISTS (SELECT 1 FROM alokasi_unit au JOIN reservasi r ON r.id_reservasi = au.id_reservasi
                        WHERE au.id_unit = ua.id_unit AND au.dilepas_pada IS NULL
                        AND r.status_reservasi IN ('menunggu_persetujuan','confirmed','diambil','pengembalian')
                        AND r.tanggal_mulai <= ? AND r.tanggal_akhir >= ?)
                    ORDER BY ua.id_unit");
                $stmt->bind_param('iss', $idAlat, $akhir, $mulai);
                $stmt->execute();
                $unit = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'id_unit');
                $stmt->close();
                if (count($unit) < $legacy + array_sum($rincian)) {

                    // Mengambil nama alat berdasarkan ID.
                    $stmtNama = $koneksi->prepare("
                        SELECT nama_alat
                        FROM alat
                        WHERE id_alat = ?
                        LIMIT 1
                    ");

                    $stmtNama->bind_param('i', $idAlat);
                    $stmtNama->execute();

                    $dataAlat = $stmtNama->get_result()->fetch_assoc();

                    $stmtNama->close();

                    $namaAlat = $dataAlat['nama_alat']
                        ?? 'Perlengkapan camping';

                    // Menghitung stok yang masih tersedia.
                    $stokTersedia = max(0, count($unit) - $legacy);

                    $jumlahDipesan = array_sum($rincian);

                    throw new DomainException(
                        'Stok ' . $namaAlat
                        . ' tidak mencukupi pada tanggal penyewaan yang dipilih. '
                        . 'Tersedia ' . $stokTersedia . ' unit, '
                        . 'dibutuhkan ' . $jumlahDipesan . ' unit. '
                        . 'Kurangi jumlah atau pilih tanggal lain.'
                    );
                }
                $offset = $legacy;
                foreach ($rincian as $idDetailCart => $jumlahUnit) {
                    $alokasi[$idDetailCart] = array_merge($alokasi[$idDetailCart] ?? [], array_slice($unit, $offset, $jumlahUnit));
                    $offset += $jumlahUnit;
                }
            }

            // Satu reservasi untuk seluruh item terpilih.
            $kode = 'CMP-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
            $batas = $d2->modify('+1 day')->setTime(7, 0)->format('Y-m-d H:i:s');
            $stmt = $koneksi->prepare("INSERT INTO reservasi (kode_booking,id_pengguna,nama_kontak,email_kontak,telepon_kontak,tanggal_mulai,tanggal_akhir,batas_kembali,total_sewa,status_reservasi) VALUES (?,?,?,?,?,?,?,?,?,'menunggu_persetujuan')");
            $stmt->bind_param('sissssssd', $kode, $idPengguna, $nama, $email, $telepon, $mulai, $akhir, $batas, $total);
            $stmt->execute();
            $idReservasi = (int) $koneksi->insert_id;
            $stmt->close();

            foreach ($items as $item) {
                $idDetailCart = (int) $item['id_detail_keranjang'];
                $idAlat = $item['id_alat'] === null ? null : (int) $item['id_alat'];
                $idPaket = $item['id_paket'] === null ? null : (int) $item['id_paket'];
                $namaItem = (string) $item['nama'];
                $jumlah = (int) $item['jumlah'];
                $tarif = (float) $item['tarif_harian'];
                $subtotal = $tarif * $jumlah * $hari;
                $stmt = $koneksi->prepare('INSERT INTO detail_reservasi (id_reservasi,id_alat,id_paket,nama_item_saat_pesan,jumlah,tarif_harian_saat_pesan,subtotal) VALUES (?,?,?,?,?,?,?)');
                $stmt->bind_param('iiisidd', $idReservasi, $idAlat, $idPaket, $namaItem, $jumlah, $tarif, $subtotal);
                $stmt->execute();
                $idDetail = (int) $koneksi->insert_id;
                $stmt->close();
                $stmt = $koneksi->prepare('INSERT INTO alokasi_unit (id_reservasi,id_detail,id_unit) VALUES (?,?,?)');
                foreach ($alokasi[$idDetailCart] as $unitId) {
                    $idUnit = (int) $unitId;
                    $stmt->bind_param('iii', $idReservasi, $idDetail, $idUnit);
                    $stmt->execute();
                }
                $stmt->close();
            }
            // Pembayaran QRIS simulasi masih menunggu konfirmasi.
            $qris = 'QRIS-CMP-' . strtoupper(bin2hex(random_bytes(6)));
            $stmt = $koneksi->prepare("INSERT INTO pembayaran (id_reservasi,referensi_qris,nominal,status_pembayaran,deposit) VALUES (?,?,?,'menunggu',0)");
            $stmt->bind_param('isd', $idReservasi, $qris, $total);
            $stmt->execute();
            $stmt->close();
            // Hapus hanya barang terpilih, dalam transaksi yang sama.
            foreach ($ids as $id) keranjangHapus($koneksi, $idPengguna, $id);
            $koneksi->commit();
            $transaksi = false;
            foreach ($ids as $id) unset($_SESSION['pilihan_keranjang'][$idPengguna][$id]);
            header('Location: ../reservasi/qris.php?id=' . $idReservasi, true, 303);
            exit;
        } catch (Throwable $e) {
            if ($transaksi) $koneksi->rollback();
            unset($item);
            if ($e instanceof DomainException || $e instanceof InvalidArgumentException) {
                $error = $e->getMessage();
            } else {
                error_log('Checkout CAMPORA: ' . $e->getMessage());
                $error = 'Checkout gagal disimpan. Silakan coba kembali.';
            }
            try {
                $items = pilihItem($koneksi, $idPengguna, $ids);
            } catch (DomainException $e) {
                kembali($e->getMessage());
            }
        }
    }
}
$totalHarian = 0;
foreach ($items as $item) $totalHarian += (float) $item['tarif_harian'] * (int) $item['jumlah'];
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Checkout | CAMPORA</title>
<style>
:root{--ink:#142030;--plum:#732553;--pink:#ff5c8d;--paper:#f7eee6;--card:#fff8f1;--muted:#655b60;--border:#e7d8cc}
*{box-sizing:border-box}body{margin:0;background:var(--paper);color:var(--ink);font:16px/1.5 "Plus Jakarta Sans","Segoe UI",Arial,sans-serif}a{color:inherit;text-decoration:none}h1,h2,p{margin:0}main{width:min(1180px,calc(100% - 40px));margin:36px auto 55px}.heading{display:flex;align-items:center;justify-content:space-between;gap:15px;flex-wrap:wrap;margin-bottom:28px}h1{font-size:clamp(30px,4vw,44px);letter-spacing:-.05em}h2{font-size:22px;letter-spacing:-.035em}.muted{color:var(--muted)}.layout{display:grid;grid-template-columns:minmax(0,1fr) 365px;gap:24px;align-items:start}.panel{background:var(--card);border:1px solid var(--border);border-radius:24px;padding:24px;margin-bottom:20px;box-shadow:inset 1px 2px 2px #ffffffde,0 7px 18px #43293d12}.fields{display:grid;grid-template-columns:1fr 1fr;gap:15px;margin-top:18px}label{display:grid;gap:6px;font-size:14px;font-weight:700}.full{grid-column:1/-1}input{font:inherit;width:100%;min-width:0;padding:12px;border:1px solid #d8c6b8;border-radius:12px;background:#fffdf9;color:var(--ink)}.item{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:15px 0;border-bottom:1px solid var(--border)}.item:last-child{border-bottom:0}.item small{display:block;color:var(--muted)}.item strong:last-child{text-align:right;white-space:nowrap}.summary{position:sticky;top:24px;background:radial-gradient(ellipse at 100% 100%,#73255399,transparent 72%),linear-gradient(135deg,#142030,#1e3442);color:#fff8f3;padding:25px;border-radius:25px;box-shadow:0 12px 30px #14203022}.row{display:flex;justify-content:space-between;gap:10px;margin-top:15px;font-size:14px}.summary hr{border:0;border-top:1px solid #ffffff30;margin:22px 0}.total{font-size:32px;font-weight:850;color:#ffd0df}.btn{display:inline-flex;justify-content:center;align-items:center;border:1px solid #d8c6b8;border-radius:999px;padding:12px 19px;background:var(--card);font:inherit;font-size:14px;font-weight:750;cursor:pointer}.pay{width:100%;margin-top:20px;color:var(--ink);background:linear-gradient(155deg,#ff9bb8,var(--pink));border:0;box-shadow:inset 0 2px 2px #ffc4d6,0 4px 12px #32102333}.pay:disabled{opacity:.5;cursor:not-allowed}.note{font-size:13px;margin-top:12px}.error{padding:14px 18px;background:#ffe1e5;color:#9c2848;border-radius:14px;margin-bottom:20px} @media(max-width:900px){.layout{grid-template-columns:1fr}.summary{position:static}}@media(max-width:550px){main{width:calc(100% - 24px)}.fields{grid-template-columns:1fr}.panel{padding:18px}}
</style>
</head>
<body>
<?php require $root . '/includes/user/header.php'; ?>
<main>
    <div class="heading"><div><p class="muted">Beranda › Keranjang › Checkout</p><h1>Checkout</h1><p class="muted">Lengkapi informasi penyewaanmu.</p></div><a class="btn" href="index.php">← Kembali ke Keranjang</a></div>
    <?php if ($error !== ''): ?><div class="error" role="alert"><?= esc($error) ?></div><?php endif; ?>
    <form method="POST">
        <input type="hidden" name="token" value="<?= esc(keranjangToken()) ?>">
        <input type="hidden" name="langkah" value="pesan">
        <input type="hidden" name="ringkasan" value="<?= esc(tandaRingkasan($items)) ?>">
        <?php foreach ($ids as $id): ?><input type="hidden" name="pilihan[]" value="<?= $id ?>"><?php endforeach; ?>
        <div class="layout">
            <div>
                <section class="panel"><h2>Perlengkapan disewa</h2>
                    <?php foreach ($items as $item): ?>
                        <div class="item"><div><strong><?= esc($item['nama']) ?></strong><small><?= (int)$item['jumlah'] ?> × <?= rp($item['tarif_harian']) ?> / hari · <?= $item['jenis'] === 'paket' ? 'Paket' : 'Alat satuan' ?></small></div><strong><?= rp((float)$item['tarif_harian'] * (int)$item['jumlah']) ?></strong></div>
                    <?php endforeach; ?>
                </section>
                <section class="panel"><h2>Jadwal penyewaan</h2><div class="fields">
                    <label>Tanggal mulai<input required type="date" name="tanggal_mulai" id="mulai" min="<?= esc($hariIni) ?>" value="<?= esc($mulai) ?>"></label>
                    <label>Hari terakhir sewa<input required type="date" name="tanggal_akhir" id="akhir" min="<?= esc($hariIni) ?>" value="<?= esc($akhir) ?>"></label>
                </div><p class="muted note">Maksimal 3 hari. Pengambilan mulai pukul 07.00 WIB. Batas kembali pukul 07.00 WIB pada hari berikutnya.</p></section>
                <section class="panel"><h2>Data penyewa</h2><div class="fields">
                    <label class="full">Nama lengkap<input required name="nama_kontak" maxlength="100" value="<?= esc($nama) ?>"></label>
                    <label>Email<input required type="email" name="email_kontak" maxlength="190" value="<?= esc($email) ?>"></label>
                    <label>Nomor telepon<input required type="tel" name="telepon_kontak" maxlength="24" value="<?= esc($telepon) ?>"></label>
                </div></section>
            </div>
            <aside class="summary"><h2>Ringkasan pembayaran</h2>
                <div class="row"><span>Subtotal per hari</span><strong><?= rp($totalHarian) ?></strong></div>
                <div class="row"><span>Durasi sewa</span><strong id="durasi">—</strong></div>
                <div class="row"><span>Metode</span><strong>QRIS simulasi</strong></div><hr>
                <p>Total pembayaran</p><div id="total" class="total" aria-live="polite">—</div>
               <p class="note" id="kembali"></p>

                <p class="note">
                    Stok akan diperiksa saat tombol pembayaran ditekan.
                </p>

                <div style="
                    margin-top: 16px;
                    padding: 14px;
                    background: #ffffff12;
                    border: 1px solid #ffffff30;
                    border-radius: 13px;
                    font-size: 13px;
                    line-height: 1.7;
                ">

                    <strong style="color: #ffd0df;">
                        Batas Pembayaran <?= CAMPORA_BATAS_BAYAR ?> Menit
                    </strong>

                    <p style="margin-top: 7px;">
                        Selesaikan pembayaran sebelum batas waktu berakhir.
                        Jika tidak, reservasi akan dibatalkan otomatis
                        dan stok perlengkapan akan dilepas kembali.
                    </p>

                </div>

                <p class="note">
                    Pembayaran menggunakan QRIS simulasi.
                    Tidak ada pembayaran sungguhan.
                </p>
                <button id="bayar" class="btn pay" type="submit">Lanjut Pembayaran QRIS →</button>
            </aside>
        </div>
    </form>
</main>
<script>
const mulai = document.getElementById('mulai'), akhir = document.getElementById('akhir');
const tarif = <?= json_encode($totalHarian) ?>, day = 86400000;
const rupiah = n => 'Rp' + new Intl.NumberFormat('id-ID').format(n);
function update() {
    akhir.min = mulai.value || mulai.min;
    akhir.max = mulai.value ? new Date(mulai.valueAsNumber + 2*day).toISOString().slice(0,10) : '';
    const hari = (akhir.valueAsNumber - mulai.valueAsNumber)/day + 1;
    const valid = mulai.validity.valid && akhir.validity.valid && Number.isInteger(hari) && hari >= 1 && hari <= 3;
    document.getElementById('durasi').textContent = valid ? hari + ' hari' : '—';
    document.getElementById('total').textContent = valid ? rupiah(tarif*hari) : '—';
    document.getElementById('kembali').textContent = valid ? 'Batas kembali: ' + new Date(akhir.valueAsNumber + day).toLocaleDateString('id-ID',{timeZone:'UTC',dateStyle:'long'}) + ', 07.00 WIB.' : 'Pilih durasi 1–3 hari.';
    document.getElementById('bayar').disabled = !valid;
}
mulai.addEventListener('change',()=>{if(mulai.value && (akhir.value < mulai.value || akhir.valueAsNumber > mulai.valueAsNumber+2*day)) akhir.value=mulai.value;update();});
akhir.addEventListener('change',update);update();
</script>
<?php require $root . '/includes/user/footer.php'; ?>
