<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

wajibRole($koneksi, ['admin']);

$escape = static function ($nilai): string {
    return htmlspecialchars((string) $nilai, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

$labelKondisi = [
    'layak'                => 'Layak',
    'disewa'               => 'Disewa',
    'menunggu_pemeriksaan' => 'Menunggu pemeriksaan',
    'rusak'                => 'Rusak',
    'hilang'               => 'Hilang',
];

$editTersedia = is_file(__DIR__ . '/edit.php');
$statusTersedia = is_file(__DIR__ . '/proses_status.php');

if ($statusTersedia && empty($_SESSION['token_status_unit'])) {
    $_SESSION['token_status_unit'] = bin2hex(random_bytes(32));
}

$pesanUnit = $_SESSION['pesan_unit'] ?? '';
$errorUnit = $_SESSION['error_unit'] ?? '';
unset($_SESSION['pesan_unit'], $_SESSION['error_unit']);

$daftarUnit = [];
$totalAktif = 0;
$gagalMemuat = false;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $hasil = $koneksi->query("
        SELECT
            u.id_unit,
            u.kode_unit,
            u.status_fisik,
            u.catatan_kondisi,
            u.dinonaktifkan_pada,
            a.nama_alat,
            k.nama_kategori
        FROM unit_alat AS u
        JOIN alat AS a ON a.id_alat = u.id_alat
        JOIN kategori AS k ON k.id_kategori = a.id_kategori
        ORDER BY a.nama_alat, u.kode_unit, u.id_unit
    ");

    while ($unit = $hasil->fetch_assoc()) {
        if ($unit['dinonaktifkan_pada'] === null) {
            $totalAktif++;
        }

        $daftarUnit[] = $unit;
    }

    $hasil->free();
} catch (mysqli_sql_exception $exception) {
    error_log('CAMPORA daftar unit: ' . $exception->getMessage());
    $gagalMemuat = true;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Unit &amp; Kondisi | CAMPORA</title>

    <style>
        body.campora-admin-layout {
            background: #f6efe8;
            color: #152232;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .halaman-unit,
        .halaman-unit * {
            box-sizing: border-box;
        }

        .halaman-unit {
            width: 100%;
            min-width: 0;
            max-width: 1580px;
            margin: 0 auto;
            padding: clamp(22px, 4vw, 64px);
            padding-bottom: calc(80px + env(safe-area-inset-bottom));
        }

        .unit-header {
            margin-bottom: 24px;
        }

        .unit-header h1 {
            margin: 0;
            font-size: clamp(32px, 4vw, 48px);
            line-height: 1.15;
            letter-spacing: -.04em;
        }

        .unit-header p {
            margin: 8px 0 0;
            color: #655852;
        }

        .unit-panel {
            overflow: hidden;
            border: 1px solid #e1cdbf;
            border-radius: 20px;
            background: #fffaf5;
        }

        .unit-filter {
            display: grid;
            grid-template-columns: minmax(180px, 2fr) repeat(2, minmax(150px, 1fr));
            gap: 16px;
            padding: 20px 24px;
        }

        .unit-field {
            display: grid;
            gap: 7px;
            min-width: 0;
        }

        .unit-field label {
            font-weight: 700;
        }

        .unit-field input,
        .unit-field select {
            width: 100%;
            min-height: 44px;
            padding: 10px 12px;
            border: 1px solid #cbb5a6;
            border-radius: 12px;
            background: #fffdf9;
            color: inherit;
            font: inherit;
        }

        .unit-panel :focus-visible {
            outline: 2px solid #842e59;
            outline-offset: 2px;
        }

        .unit-wrap {
            max-width: 100%;
            overflow-x: auto;
        }

        .unit-wrap:focus-visible {
            outline-offset: -2px;
        }

        .unit-tabel {
            width: 100%;
            min-width: 950px;
            border-collapse: collapse;
        }

        .unit-tabel th,
        .unit-tabel td {
            padding: 14px 16px;
            text-align: left;
            vertical-align: middle;
        }

        .unit-tabel thead th {
            background: #f2e6da;
            color: #4e4141;
            font-size: 14px;
        }

        .unit-tabel tbody tr + tr {
            border-top: 1px solid #eadbd0;
        }

        .unit-kode {
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
        }

        .unit-kategori {
            display: block;
            margin-top: 3px;
            color: #695953;
            font-size: 13px;
        }

        .unit-label {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 16px;
            background: #eee5df;
            color: #604d44;
            font-size: 13px;
            font-weight: 700;
            white-space: nowrap;
        }

        .unit-label.layak,
        .unit-label.aktif {
            background: #e2efe7;
            color: #245744;
        }

        .unit-label.disewa {
            background: #e5edf8;
            color: #284d77;
        }

        .unit-label.menunggu_pemeriksaan {
            background: #faedcc;
            color: #765419;
        }

        .unit-label.rusak,
        .unit-label.hilang {
            background: #f9e2e5;
            color: #872f46;
        }

        .unit-catatan {
            max-width: 320px;
            overflow-wrap: anywhere;
            white-space: pre-line;
        }

        .unit-aksi {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px;
        }

        .unit-aksi form {
            margin: 0;
        }

        .unit-tombol {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 40px;
            padding: 8px 14px;
            border: 1px solid transparent;
            border-radius: 999px;
            background: #f2e5dc;
            color: #812c54;
            font: inherit;
            font-size: 14px;
            font-weight: 700;
            text-decoration: none;
            white-space: nowrap;
            cursor: pointer;
        }

        .unit-tombol-status {
            border-color: #d7a9ba;
            background: #fffaf5;
        }

        .unit-tombol:hover:not(:disabled) {
            background: #f9e1ea;
        }

        .unit-tombol:disabled {
            opacity: .65;
            cursor: default;
        }

        .unit-kosong,
        .unit-error,
        .unit-pesan {
            margin: 0;
            padding: 18px 22px;
        }

        .unit-kosong {
            color: #655852;
            text-align: center;
        }

        .unit-error {
            background: #ffe6e8;
            color: #812b40;
        }

        .unit-pesan {
            background: #e2efe7;
            color: #245744;
        }

        .unit-notifikasi {
            margin-bottom: 16px;
            border-radius: 14px;
        }

        @media (max-width: 760px) {
            .halaman-unit {
                padding: 22px 16px calc(80px + env(safe-area-inset-bottom));
            }

            .unit-filter {
                grid-template-columns: minmax(0, 1fr);
                gap: 12px;
                padding: 16px;
            }

            .unit-tabel th,
            .unit-tabel td {
                padding: 12px 14px;
            }
        }
    </style>
</head>

<body class="campora-admin-layout">
    <?php require $root . '/includes/admin/sidebar.php'; ?>

    <main class="halaman-unit">
        <header class="unit-header">
            <h1>Unit &amp; kondisi</h1>

            <?php if (!$gagalMemuat): ?>
                <p>
                    <?= $totalAktif ?> unit aktif ·
                    <?= count($daftarUnit) - $totalAktif ?> unit nonaktif
                </p>
            <?php endif; ?>
        </header>

        <?php if ($pesanUnit !== ''): ?>
            <p class="unit-pesan unit-notifikasi" role="status">
                <?= $escape($pesanUnit) ?>
            </p>
        <?php endif; ?>

        <?php if ($errorUnit !== ''): ?>
            <p class="unit-error unit-notifikasi" role="alert">
                <?= $escape($errorUnit) ?>
            </p>
        <?php endif; ?>

        <section class="unit-panel" aria-label="Daftar unit fisik">
            <?php if ($gagalMemuat): ?>
                <p class="unit-error" role="alert">
                    Data unit gagal dimuat. Silakan muat ulang halaman.
                </p>

            <?php elseif (!$daftarUnit): ?>
                <p class="unit-kosong">
                    Belum ada unit fisik. Tambahkan unit melalui menu Kelola alat.
                </p>

            <?php else: ?>
                <div class="unit-filter">
                    <div class="unit-field">
                        <label for="cari-unit">Cari unit</label>
                        <input id="cari-unit" type="search"
                               placeholder="Kode unit atau nama alat"
                               autocomplete="off" aria-controls="tabel-unit">
                    </div>

                    <div class="unit-field">
                        <label for="filter-kondisi">Kondisi unit</label>
                        <select id="filter-kondisi" aria-controls="tabel-unit">
                            <option value="">Semua kondisi</option>
                            <?php foreach ($labelKondisi as $nilai => $label): ?>
                                <option value="<?= $escape($nilai) ?>">
                                    <?= $escape($label) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="unit-field">
                        <label for="filter-status">Status inventaris</label>
                        <select id="filter-status" aria-controls="tabel-unit">
                            <option value="">Semua status</option>
                            <option value="aktif">Aktif</option>
                            <option value="nonaktif">Nonaktif</option>
                        </select>
                    </div>
                </div>

                <div class="unit-wrap" tabindex="0" role="region"
                     aria-label="Tabel unit fisik">
                    <table class="unit-tabel" id="tabel-unit">
                        <thead>
                            <tr>
                                <th scope="col">Kode unit</th>
                                <th scope="col">Nama alat</th>
                                <th scope="col">Kondisi unit</th>
                                <th scope="col">Status inventaris</th>
                                <th scope="col">Catatan kondisi</th>
                                <th scope="col">Aksi</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php foreach ($daftarUnit as $unit): ?>
                                <?php
                                $idUnit = (int) $unit['id_unit'];
                                $kode = $unit['kode_unit'];
                                $kondisi = $unit['status_fisik'];
                                $aktif = $unit['dinonaktifkan_pada'] === null;
                                $status = $aktif ? 'aktif' : 'nonaktif';
                                $statusTujuan = $aktif ? 'nonaktif' : 'aktif';
                                $teksTombol = $aktif ? 'Nonaktifkan' : 'Aktifkan kembali';
                                $catatan = trim((string) $unit['catatan_kondisi']);
                                ?>
                                <tr data-kode="<?= $escape($kode) ?>"
                                    data-nama="<?= $escape($unit['nama_alat']) ?>"
                                    data-kondisi="<?= $escape($kondisi) ?>"
                                    data-status="<?= $status ?>">
                                    <th scope="row" class="unit-kode">
                                        <?= $escape($kode) ?>
                                    </th>

                                    <td>
                                        <?= $escape($unit['nama_alat']) ?>
                                        <small class="unit-kategori">
                                            <?= $escape($unit['nama_kategori']) ?>
                                        </small>
                                    </td>

                                    <td>
                                        <span class="unit-label <?= $escape($kondisi) ?>">
                                            <?= $escape($labelKondisi[$kondisi] ?? $kondisi) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <span class="unit-label <?= $status ?>">
                                            <?= $aktif ? 'Aktif' : 'Nonaktif' ?>
                                        </span>
                                    </td>

                                    <td class="unit-catatan"><?= $catatan === '' ? '—' : $escape($catatan) ?></td>

                                    <td>
                                        <div class="unit-aksi">
                                            <?php if ($editTersedia): ?>
                                                <a class="unit-tombol"
                                                   href="edit.php?id=<?= $idUnit ?>"
                                                   aria-label="Edit kondisi <?= $escape($kode) ?>">
                                                    Edit kondisi
                                                </a>
                                            <?php else: ?>
                                                <button class="unit-tombol" type="button"
                                                        title="Form edit kondisi belum tersedia" disabled>
                                                    Edit kondisi
                                                </button>
                                            <?php endif; ?>

                                            <form method="post" action="proses_status.php">
                                                <input type="hidden" name="id_unit" value="<?= $idUnit ?>">
                                                <input type="hidden" name="status_tujuan" value="<?= $statusTujuan ?>">
                                                <?php if ($statusTersedia): ?>
                                                    <input type="hidden" name="token"
                                                           value="<?= $escape($_SESSION['token_status_unit']) ?>">
                                                <?php endif; ?>

                                                <button class="unit-tombol unit-tombol-status"
                                                        type="submit"
                                                        aria-label="<?= $teksTombol ?> unit <?= $escape($kode) ?>"
                                                        <?= $statusTersedia ? '' : 'disabled title="Perubahan status belum tersedia"' ?>>
                                                    <?= $teksTombol ?>
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <p class="unit-kosong" id="unit-tidak-ditemukan" role="status" hidden>
                    Tidak ada unit yang cocok dengan pencarian dan filter ini.
                </p>
            <?php endif; ?>
        </section>

        <?php require $root . '/includes/admin/footer.php'; ?>
    </main>

    <script>
        (() => {
            const pencarian = document.getElementById('cari-unit');
            if (!pencarian) return;

            const kondisi = document.getElementById('filter-kondisi');
            const status = document.getElementById('filter-status');
            const pesanKosong = document.getElementById('unit-tidak-ditemukan');
            const barisUnit = document.querySelectorAll('#tabel-unit tbody tr');

            function saringUnit() {
                const kata = pencarian.value.trim().toLocaleLowerCase('id');
                let jumlahTampil = 0;

                for (const baris of barisUnit) {
                    const kode = baris.dataset.kode.toLocaleLowerCase('id');
                    const nama = baris.dataset.nama.toLocaleLowerCase('id');

                    const cocok =
                        (kode.includes(kata) || nama.includes(kata)) &&
                        (!kondisi.value || baris.dataset.kondisi === kondisi.value) &&
                        (!status.value || baris.dataset.status === status.value);

                    baris.hidden = !cocok;
                    if (cocok) jumlahTampil++;
                }

                pesanKosong.hidden = jumlahTampil > 0;
            }

            pencarian.addEventListener('input', saringUnit);
            kondisi.addEventListener('change', saringUnit);
            status.addEventListener('change', saringUnit);
            saringUnit();
        })();
    </script>
</body>
</html>