<?php
declare(strict_types=1);

require_once __DIR__ . '/_fungsi.php';

$halaman = $_GET['halaman'] ?? 'daftar';

if (
    !is_string($halaman)
    || !in_array($halaman, ['daftar', 'tambah', 'edit', 'detail'], true)
) {
    $halaman = 'daftar';
}

$id = filter_var(
    $_GET['id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

$artikel = null;
$daftar = [];
$jumlahTerbit = 0;
$jumlahDraf = 0;
$errorHalaman = '';
$gagalMemuat = false;

try {
    if ($halaman === 'edit' || $halaman === 'detail') {
        if ($id === false || $id === null) {
            http_response_code(404);
            $errorHalaman = 'Artikel tidak ditemukan.';
        } else {
            $stmt = arQuery(
                $koneksi,
                "
                    SELECT a.*, p.nama AS nama_penulis
                    FROM artikel AS a
                    INNER JOIN pengguna AS p
                        ON p.id_pengguna = a.id_penulis
                    WHERE a.id_artikel = ?
                ",
                'i',
                [(int) $id]
            );

            $artikel = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$artikel) {
                http_response_code(404);
                $errorHalaman = 'Artikel tidak ditemukan atau sudah dihapus.';
            }
        }
    } elseif ($halaman === 'daftar') {
        $hasil = $koneksi->query("
            SELECT
                a.id_artikel,
                a.id_penulis,
                a.judul,
                a.slug,
                a.isi,
                a.gambar_sampul,
                a.status_publikasi,
                a.diterbitkan_pada,
                p.nama AS nama_penulis
            FROM artikel AS a
            INNER JOIN pengguna AS p
                ON p.id_pengguna = a.id_penulis
            ORDER BY a.id_artikel DESC
        ");

        $daftar = $hasil->fetch_all(MYSQLI_ASSOC);
        $hasil->free();

        foreach ($daftar as $baris) {
            if ($baris['status_publikasi'] === 'terbit') {
                $jumlahTerbit++;
            } else {
                $jumlahDraf++;
            }
        }
    }
} catch (Throwable $e) {
    error_log('CAMPORA halaman artikel: ' . $e->getMessage());
    http_response_code(500);
    $gagalMemuat = true;
    $errorHalaman = 'Data artikel belum dapat dimuat. Coba muat ulang halaman.';
}

$flash = $_SESSION['flash_artikel'] ?? null;
unset($_SESSION['flash_artikel']);

$judulHalaman = match ($halaman) {
    'tambah' => 'Tambah artikel',
    'edit' => 'Edit artikel',
    'detail' => 'Pratinjau artikel',
    default => 'Kelola artikel',
};

$isForm = in_array($halaman, ['tambah', 'edit'], true);

$form = [
    'judul' => $artikel['judul'] ?? '',
    'isi' => $artikel['isi'] ?? '',
    'status_publikasi' => $artikel['status_publikasi'] ?? 'draf',
];

$inputLama = $_SESSION['input_artikel'] ?? null;

if (
    $isForm
    && is_array($inputLama)
    && (int) ($inputLama['id'] ?? 0) === (int) ($artikel['id_artikel'] ?? 0)
) {
    $form['judul'] = $inputLama['judul'];
    $form['isi'] = $inputLama['isi'];
    $form['status_publikasi'] = $inputLama['status_publikasi'];
}

unset($_SESSION['input_artikel']);

$sampul = arGambarUrl($artikel['gambar_sampul'] ?? null);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= arEscape($judulHalaman) ?> | CAMPORA</title>

    <style>
        body.campora-admin-layout {
            background: #f5efe9;
            color: #172636;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .ar-main,
        .ar-main * {
            box-sizing: border-box;
        }

        .ar-main [hidden] {
            display: none !important;
        }

        .ar-main {
            width: 100%;
            max-width: 1580px;
            margin: 0 auto;
            padding: clamp(24px, 4vw, 64px);
        }

        .ar-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 18px;
            margin-bottom: 26px;
        }

        .ar-header h1 {
            margin: 0;
            font-size: clamp(32px, 4vw, 48px);
            line-height: 1.15;
        }

        .ar-subtitle {
            margin: 12px 0 0;
            color: #66564c;
            line-height: 1.6;
        }

        .ar-back {
            display: inline-block;
            margin-bottom: 22px;
            color: #81264f;
            font-weight: 700;
        }

        .ar-panel {
            overflow: hidden;
            border: 1px solid #e8cdbb;
            border-radius: 20px;
            background: #fffaf5;
        }

        .ar-filter {
            display: grid;
            grid-template-columns: minmax(0, 2fr) minmax(180px, 1fr);
            gap: 18px;
            padding: 24px;
        }

        .ar-label {
            display: block;
            margin-bottom: 8px;
            font-weight: 700;
        }

        .ar-input {
            display: block;
            width: 100%;
            min-height: 44px;
            padding: 11px 14px;
            border: 1px solid #ceab97;
            border-radius: 12px;
            background: #fffdf9;
            color: #172636;
            font: inherit;
        }

        textarea.ar-input {
            min-height: 340px;
            resize: vertical;
            line-height: 1.7;
        }

        .ar-main :focus-visible {
            outline: 2px solid #90315f;
            outline-offset: 3px;
        }

        .ar-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 40px;
            padding: 9px 15px;
            border: 1px solid #ddbdcc;
            border-radius: 999px;
            background: #f3e4da;
            color: #81264f;
            font: inherit;
            font-size: .9rem;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
        }

        .ar-btn:hover {
            filter: brightness(.97);
        }

        .ar-btn.utama {
            border-color: #ff84aa;
            background: #ff84aa;
            color: #172636;
        }

        .ar-btn.hijau {
            background: #e2efe7;
            border-color: #aacdbb;
            color: #245744;
        }

        .ar-btn.merah {
            background: #b62038;
            border-color: #b62038;
            color: white;
        }

        .ar-btn:disabled {
            opacity: .6;
            cursor: wait;
        }

        .ar-actions {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
        }

        .ar-actions form {
            margin: 0;
        }

        .ar-scroll {
            overflow-x: auto;
        }

        .ar-table {
            width: 100%;
            min-width: 900px;
            border-collapse: collapse;
            text-align: left;
        }

        .ar-table th,
        .ar-table td {
            padding: 16px;
            vertical-align: middle;
        }

        .ar-table th {
            background: #f2e6da;
            font-size: .92rem;
        }

        .ar-table td {
            border-top: 1px solid #ead9cf;
        }

        .ar-identitas {
            display: flex;
            align-items: center;
            gap: 14px;
            min-width: 250px;
        }

        .ar-thumb {
            flex: 0 0 90px;
            width: 90px;
            height: 66px;
            object-fit: cover;
            border-radius: 10px;
            background: #f0e2d7;
        }

        .ar-placeholder {
            display: grid;
            place-items: center;
            color: #81695d;
            font-size: .76rem;
            text-align: center;
            padding: 8px;
        }

        .ar-muted {
            display: block;
            margin-top: 5px;
            color: #756458;
            font-size: .85rem;
            line-height: 1.5;
            overflow-wrap: anywhere;
        }

        .ar-badge {
            display: inline-block;
            padding: 5px 11px;
            border-radius: 999px;
            font-size: .85rem;
            font-weight: 700;
            background: #eee4dc;
            color: #675449;
        }

        .ar-badge.terbit {
            background: #e2efe7;
            color: #245744;
        }

        .ar-empty {
            padding: 30px !important;
            text-align: center;
            color: #66564c;
        }

        .ar-alert {
            margin-bottom: 20px;
            padding: 15px 18px;
            border-radius: 14px;
            line-height: 1.6;
        }

        .ar-alert.sukses {
            background: #e2efe7;
            color: #245744;
        }

        .ar-alert.error {
            background: #fbe2e6;
            color: #8c243a;
        }

        .ar-alert.info {
            background: #faecd8;
            color: #795626;
        }

        .ar-form {
            padding: 26px;
        }

        .ar-field {
            margin-bottom: 24px;
        }

        .ar-help {
            margin: 7px 0 0;
            color: #756458;
            font-size: .88rem;
            line-height: 1.6;
        }

        .ar-grid {
            display: grid;
            grid-template-columns: minmax(0, 2fr) minmax(220px, 1fr);
            gap: 24px;
        }

        .ar-preview {
            display: block;
            width: min(100%, 440px);
            max-height: 260px;
            object-fit: cover;
            margin-top: 14px;
            border-radius: 14px;
        }

        .ar-check {
            display: flex;
            align-items: center;
            gap: 8px;
            margin-top: 12px;
        }

        .ar-check input {
            accent-color: #81264f;
        }

        .ar-reading {
            max-width: 900px;
            margin: 0 auto;
            padding: clamp(20px, 4vw, 44px);
        }

        .ar-reading h2 {
            margin: 18px 0;
            font-size: clamp(28px, 3vw, 40px);
            line-height: 1.3;
            overflow-wrap: anywhere;
        }

        .ar-cover {
            display: block;
            width: 100%;
            max-height: 450px;
            object-fit: cover;
            border-radius: 16px;
            margin: 26px 0;
        }

        .ar-cover-placeholder {
            min-height: 160px;
            border-radius: 16px;
            margin: 26px 0;
            background: #f2e6da;
        }

        .ar-body {
            white-space: pre-wrap;
            overflow-wrap: anywhere;
            line-height: 1.9;
        }

        @media (max-width: 760px) {
            .ar-main {
                padding: 24px 16px;
            }

            .ar-filter,
            .ar-grid {
                grid-template-columns: 1fr;
            }

            .ar-form,
            .ar-filter {
                padding: 18px;
            }
        }
    </style>
</head>
<body class="campora-admin-layout">
<?php require $root . '/includes/admin/sidebar.php'; ?>

<main class="ar-main">
    <?php if ($halaman !== 'daftar'): ?>
        <a class="ar-back" href="index.php">← Kembali ke daftar artikel</a>
    <?php endif; ?>

    <header class="ar-header">
        <div>
            <h1><?= arEscape($judulHalaman) ?></h1>

            <?php if ($halaman === 'daftar' && !$gagalMemuat): ?>
                <p class="ar-subtitle">
                    <?= count($daftar) ?> artikel ·
                    <?= $jumlahTerbit ?> terbit ·
                    <?= $jumlahDraf ?> draf
                </p>
            <?php elseif ($isForm): ?>
                <p class="ar-subtitle">
                    Tulis informasi dan panduan camping untuk pengunjung CAMPORA.
                </p>
            <?php endif; ?>
        </div>

        <?php if ($halaman === 'daftar'): ?>
            <a class="ar-btn utama" href="index.php?halaman=tambah">
                + Tambah artikel
            </a>
        <?php elseif ($halaman === 'detail' && $artikel): ?>
            <a
                class="ar-btn utama"
                href="index.php?halaman=edit&amp;id=<?= (int) $artikel['id_artikel'] ?>"
            >
                Edit artikel
            </a>
        <?php endif; ?>
    </header>

    <?php if (is_array($flash)): ?>
        <div
            class="ar-alert <?= ($flash['jenis'] ?? '') === 'sukses'
                ? 'sukses'
                : 'error' ?>"
            role="status"
        >
            <?= arEscape($flash['pesan'] ?? '') ?>
        </div>
    <?php endif; ?>

    <?php if ($errorHalaman !== ''): ?>
        <div class="ar-alert error" role="alert">
            <?= arEscape($errorHalaman) ?>
        </div>

    <?php elseif ($halaman === 'daftar'): ?>
        <section class="ar-panel" aria-label="Daftar artikel">
            <div class="ar-filter">
                <div>
                    <label class="ar-label" for="cari-artikel">Cari artikel</label>
                    <input
                        class="ar-input"
                        type="search"
                        id="cari-artikel"
                        placeholder="Cari berdasarkan judul"
                    >
                </div>

                <div>
                    <label class="ar-label" for="status-artikel">
                        Status artikel
                    </label>
                    <select class="ar-input" id="status-artikel">
                        <option value="">Semua status</option>
                        <option value="draf">Draf</option>
                        <option value="terbit">Terbit</option>
                    </select>
                </div>
            </div>

            <div class="ar-scroll">
                <table class="ar-table">
                    <thead>
                        <tr>
                            <th scope="col">Artikel</th>
                            <th scope="col">Penulis</th>
                            <th scope="col">Status</th>
                            <th scope="col">Terbit pertama</th>
                            <th scope="col">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($daftar as $baris): ?>
                        <?php
                        $idArtikel = (int) $baris['id_artikel'];
                        $url = arGambarUrl($baris['gambar_sampul']);
                        $terbit = $baris['status_publikasi'] === 'terbit';
                        ?>
                        <tr
                            data-artikel
                            data-judul="<?= arEscape($baris['judul']) ?>"
                            data-status="<?= arEscape($baris['status_publikasi']) ?>"
                        >
                            <td>
                                <div class="ar-identitas">
                                    <?php if ($url): ?>
                                        <img
                                            class="ar-thumb"
                                            src="<?= arEscape($url) ?>"
                                            alt=""
                                            loading="lazy"
                                        >
                                    <?php else: ?>
                                        <div class="ar-thumb ar-placeholder">
                                            Tanpa sampul
                                        </div>
                                    <?php endif; ?>

                                    <div>
                                        <strong><?= arEscape($baris['judul']) ?></strong>
                                        <span class="ar-muted">
                                            <?= arEscape($baris['slug']) ?>
                                        </span>
                                    </div>
                                </div>
                            </td>

                            <td><?= arEscape($baris['nama_penulis']) ?></td>

                            <td>
                                <span class="ar-badge <?= $terbit ? 'terbit' : '' ?>">
                                    <?= $terbit ? 'Terbit' : 'Draf' ?>
                                </span>
                            </td>

                            <td><?= arEscape(arTanggal($baris['diterbitkan_pada'])) ?></td>

                            <td>
                                <div class="ar-actions">
                                    <a
                                        class="ar-btn"
                                        href="index.php?halaman=detail&amp;id=<?= $idArtikel ?>"
                                    >Pratinjau</a>

                                    <a
                                        class="ar-btn"
                                        href="index.php?halaman=edit&amp;id=<?= $idArtikel ?>"
                                    >Edit</a>

                                    <form
                                        action="proses.php"
                                        method="post"
                                        data-konfirmasi="<?= $terbit
                                            ? 'Jadikan artikel ini draf? Artikel tidak akan tampil di halaman publik.'
                                            : 'Terbitkan artikel ini?' ?>"
                                    >
                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= arEscape($_SESSION['csrf_artikel']) ?>"
                                        >
                                        <input type="hidden" name="aksi" value="status">
                                        <input type="hidden" name="id" value="<?= $idArtikel ?>">
                                        <input
                                            type="hidden"
                                            name="versi"
                                            value="<?= arEscape(arVersi($baris)) ?>"
                                        >
                                        <input
                                            type="hidden"
                                            name="status_publikasi"
                                            value="<?= $terbit ? 'draf' : 'terbit' ?>"
                                        >
                                        <button
                                            class="ar-btn <?= $terbit ? '' : 'hijau' ?>"
                                            type="submit"
                                        >
                                            <?= $terbit ? 'Jadikan draf' : 'Terbitkan' ?>
                                        </button>
                                    </form>

                                    <form
                                        action="proses.php"
                                        method="post"
                                        data-konfirmasi="Hapus artikel ini secara permanen? Tindakan ini tidak dapat dibatalkan."
                                    >
                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= arEscape($_SESSION['csrf_artikel']) ?>"
                                        >
                                        <input type="hidden" name="aksi" value="hapus">
                                        <input type="hidden" name="id" value="<?= $idArtikel ?>">
                                        <input
                                            type="hidden"
                                            name="versi"
                                            value="<?= arEscape(arVersi($baris)) ?>"
                                        >
                                        <button class="ar-btn merah" type="submit">
                                            Hapus
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                        <tr id="artikel-kosong" <?= $daftar ? 'hidden' : '' ?>>
                            <td colspan="5" class="ar-empty">
                                <?= $daftar
                                    ? 'Tidak ada artikel yang sesuai dengan pencarian.'
                                    : 'Belum ada artikel. Mulai dengan menambahkan artikel pertama.' ?>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <p class="ar-help" id="hasil-filter" aria-live="polite"></p>

    <?php elseif ($isForm): ?>
        <section class="ar-panel">
            <form
                class="ar-form"
                action="proses.php"
                method="post"
                enctype="multipart/form-data"
            >
                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= arEscape($_SESSION['csrf_artikel']) ?>"
                >
                <input type="hidden" name="aksi" value="simpan">
                <input
                    type="hidden"
                    name="id"
                    value="<?= (int) ($artikel['id_artikel'] ?? 0) ?>"
                >
                <input
                    type="hidden"
                    name="versi"
                    value="<?= $artikel ? arEscape(arVersi($artikel)) : '' ?>"
                >

                <div class="ar-field">
                    <label class="ar-label" for="judul">Judul artikel</label>
                    <input
                        class="ar-input"
                        type="text"
                        id="judul"
                        name="judul"
                        maxlength="180"
                        value="<?= arEscape($form['judul']) ?>"
                        required
                    >
                    <p class="ar-help">
                        Maksimal 180 karakter. Alamat artikel dibuat otomatis.
                    </p>
                </div>

                <div class="ar-field">
                    <label class="ar-label" for="isi">Isi artikel</label>
                    <textarea
                        class="ar-input"
                        id="isi"
                        name="isi"
                        required
                        placeholder="Tulis isi artikel. Gunakan Enter untuk memisahkan paragraf."
                    ><?= arEscape($form['isi']) ?></textarea>
                    <p class="ar-help">
                        Isi disimpan sebagai teks. Kode HTML akan ditampilkan sebagai teks biasa.
                    </p>
                </div>

                <div class="ar-grid">
                    <div class="ar-field">
                        <label class="ar-label" for="gambar-sampul">
                            Gambar sampul
                        </label>
                        <input
                            class="ar-input"
                            type="file"
                            id="gambar-sampul"
                            name="gambar_sampul"
                            accept="image/jpeg,image/png,image/webp"
                        >
                        <p class="ar-help">
                            Opsional. JPG, PNG, atau WebP maksimal 2 MB.
                            <?= $artikel ? 'Kosongkan untuk mempertahankan gambar lama.' : '' ?>
                        </p>

                        <img
                            class="ar-preview"
                            id="preview-sampul"
                            alt="Pratinjau gambar sampul"
                            <?= $sampul
                                ? 'src="' . arEscape($sampul) . '"'
                                : 'hidden' ?>
                        >

                        <?php if ($artikel && $artikel['gambar_sampul']): ?>
                            <label class="ar-check">
                                <input type="checkbox" name="hapus_sampul" value="1">
                                Hapus gambar sampul lama
                            </label>
                        <?php endif; ?>

                        <p class="ar-help" id="pesan-gambar" aria-live="polite"></p>
                    </div>

                    <div class="ar-field">
                        <label class="ar-label" for="status-publikasi">
                            Status publikasi
                        </label>
                        <select
                            class="ar-input"
                            id="status-publikasi"
                            name="status_publikasi"
                            required
                        >
                            <option
                                value="draf"
                                <?= $form['status_publikasi'] === 'draf' ? 'selected' : '' ?>
                            >Draf</option>
                            <option
                                value="terbit"
                                <?= $form['status_publikasi'] === 'terbit' ? 'selected' : '' ?>
                            >Terbit</option>
                        </select>

                        <p class="ar-help">
                            Draf hanya dapat dilihat admin.
                            Terbit digunakan untuk artikel yang siap ditampilkan kepada pengunjung.
                        </p>

                        <p class="ar-help">
                            Penulis:
                            <strong>
                                <?= arEscape(
                                    $artikel['nama_penulis'] ?? $adminArtikel['nama']
                                ) ?>
                            </strong>
                        </p>

                        <?php if ($artikel): ?>
                            <p class="ar-help">
                                Slug tetap:
                                <?= arEscape($artikel['slug']) ?>
                            </p>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="ar-actions">
                    <button class="ar-btn utama" type="submit">
                        Simpan artikel
                    </button>
                    <a class="ar-btn" href="index.php">Batal</a>
                </div>
            </form>
        </section>

    <?php elseif ($halaman === 'detail' && $artikel): ?>
        <?php if ($artikel['status_publikasi'] === 'draf'): ?>
            <div class="ar-alert info">
                Artikel ini masih draf. Pratinjau ini hanya untuk admin.
            </div>
        <?php endif; ?>

        <article class="ar-panel ar-reading">
            <span
                class="ar-badge <?= $artikel['status_publikasi'] === 'terbit'
                    ? 'terbit'
                    : '' ?>"
            >
                <?= $artikel['status_publikasi'] === 'terbit' ? 'Terbit' : 'Draf' ?>
            </span>

            <h2><?= arEscape($artikel['judul']) ?></h2>

            <p class="ar-help">
                Oleh <?= arEscape($artikel['nama_penulis']) ?>
                · <?= arEscape(arTanggal($artikel['diterbitkan_pada'])) ?>
            </p>

            <?php if ($sampul): ?>
                <img
                    class="ar-cover"
                    src="<?= arEscape($sampul) ?>"
                    alt="Sampul <?= arEscape($artikel['judul']) ?>"
                >
            <?php else: ?>
                <div class="ar-cover-placeholder ar-placeholder">
                    Artikel tanpa gambar sampul
                </div>
            <?php endif; ?>

            <div class="ar-body"><?= arEscape($artikel['isi']) ?></div>
        </article>
    <?php endif; ?>
</main>

<?php require $root . '/includes/admin/footer.php'; ?>

<script>
(() => {
    const cari = document.getElementById('cari-artikel');
    const status = document.getElementById('status-artikel');

    if (cari && status) {
        const baris = [...document.querySelectorAll('[data-artikel]')];
        const kosong = document.getElementById('artikel-kosong');
        const ringkasan = document.getElementById('hasil-filter');

        function filterArtikel() {
            const kata = cari.value.trim().toLocaleLowerCase('id');
            let jumlah = 0;

            for (const item of baris) {
                const cocokJudul = item.dataset.judul
                    .toLocaleLowerCase('id')
                    .includes(kata);

                const cocokStatus = !status.value
                    || item.dataset.status === status.value;

                item.hidden = !(cocokJudul && cocokStatus);

                if (!item.hidden) jumlah++;
            }

            kosong.hidden = jumlah > 0;
            ringkasan.textContent =
                `Menampilkan ${jumlah} dari ${baris.length} artikel.`;
        }

        cari.addEventListener('input', filterArtikel);
        status.addEventListener('change', filterArtikel);
        filterArtikel();
    }

    document.querySelectorAll('form[data-konfirmasi]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (!window.confirm(form.dataset.konfirmasi)) {
                event.preventDefault();
            }
        });
    });

    const inputGambar = document.getElementById('gambar-sampul');
    const preview = document.getElementById('preview-sampul');
    const pesanGambar = document.getElementById('pesan-gambar');

    if (inputGambar && preview) {
        const sumberLama = preview.getAttribute('src');
        let objectUrl = null;

        function tampilkanGambarLama() {
            if (sumberLama) {
                preview.src = sumberLama;
                preview.hidden = false;
            } else {
                preview.removeAttribute('src');
                preview.hidden = true;
            }
        }

        inputGambar.addEventListener('change', () => {
            if (objectUrl) {
                URL.revokeObjectURL(objectUrl);
                objectUrl = null;
            }

            pesanGambar.textContent = '';
            const file = inputGambar.files[0];

            if (!file) {
                tampilkanGambarLama();
                return;
            }

            const jenisDiizinkan = [
                'image/jpeg',
                'image/png',
                'image/webp'
            ];

            if (
                !jenisDiizinkan.includes(file.type)
                || file.size > 2 * 1024 * 1024
            ) {
                pesanGambar.textContent =
                    'Pilih JPG, PNG, atau WebP berukuran maksimal 2 MB.';
                inputGambar.value = '';
                tampilkanGambarLama();
                return;
            }

            objectUrl = URL.createObjectURL(file);
            preview.src = objectUrl;
            preview.hidden = false;

            const hapusLama = document.querySelector('[name="hapus_sampul"]');

            if (hapusLama) {
                hapusLama.checked = false;
            }
        });
    }
})();
</script>
</body>
</html>