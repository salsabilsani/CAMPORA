<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

wajibRole($koneksi, ['admin']);

$escape = static function ($nilai): string {
    return htmlspecialchars((string) $nilai, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

$kondisi = [
    'layak'                => 'Layak',
    'disewa'               => 'Disewa',
    'menunggu_pemeriksaan' => 'Menunggu pemeriksaan',
    'rusak'                => 'Rusak',
    'hilang'               => 'Hilang',
];

$daftarAlat = [];
$totalUnit = 0;
$gagalMemuat = false;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    // Jumlah unit aktif mengikuti status inventaris.
    // Rincian kondisi mencakup semua unit, termasuk unit yang dinonaktifkan.
    $hasil = $koneksi->query("
        SELECT
            a.id_alat,
            a.nama_alat,
            a.tarif_harian,
            a.foto,
            a.aktif,
            k.nama_kategori,
            COALESCE(u.jumlah_unit, 0) AS jumlah_unit,
            COALESCE(u.layak, 0) AS layak,
            COALESCE(u.disewa, 0) AS disewa,
            COALESCE(u.menunggu_pemeriksaan, 0) AS menunggu_pemeriksaan,
            COALESCE(u.rusak, 0) AS rusak,
            COALESCE(u.hilang, 0) AS hilang
        FROM alat AS a
        JOIN kategori AS k ON k.id_kategori = a.id_kategori
        LEFT JOIN (
            SELECT
                id_alat,
                COUNT(CASE WHEN dinonaktifkan_pada IS NULL THEN 1 END) AS jumlah_unit,
                COUNT(CASE WHEN status_fisik = 'layak' THEN 1 END) AS layak,
                COUNT(CASE WHEN status_fisik = 'disewa' THEN 1 END) AS disewa,
                COUNT(CASE WHEN status_fisik = 'menunggu_pemeriksaan'
                           THEN 1 END) AS menunggu_pemeriksaan,
                COUNT(CASE WHEN status_fisik = 'rusak' THEN 1 END) AS rusak,
                COUNT(CASE WHEN status_fisik = 'hilang' THEN 1 END) AS hilang
            FROM unit_alat
            GROUP BY id_alat
        ) AS u ON u.id_alat = a.id_alat
        ORDER BY a.nama_alat, a.id_alat
    ");

    $daftarAlat = $hasil->fetch_all(MYSQLI_ASSOC);
    $totalUnit = array_sum(array_column($daftarAlat, 'jumlah_unit'));
    $hasil->free();
} catch (mysqli_sql_exception $exception) {
    error_log('CAMPORA daftar alat: ' . $exception->getMessage());
    $gagalMemuat = true;
}

if (empty($_SESSION['token_aksi_alat'])) {
    $_SESSION['token_aksi_alat'] = bin2hex(random_bytes(32));
}

$token = $_SESSION['token_aksi_alat'];
$pesan = $_SESSION['pesan_alat'] ?? '';
$error = $_SESSION['error_aksi_alat'] ?? '';
$terhalang = $_SESSION['hapus_alat_terhalang'] ?? null;

unset(
    $_SESSION['pesan_alat'],
    $_SESSION['error_aksi_alat'],
    $_SESSION['hapus_alat_terhalang']
);

$folderFoto = '/assets/imag/alat/';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Kelola Alat | CAMPORA</title>

    <style>
        body.campora-admin-layout {
            background: #f6efe8;
            color: #152232;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .halaman-alat,
        .halaman-alat * {
            box-sizing: border-box;
        }

        .halaman-alat {
            width: 100%;
            max-width: 1580px;
            margin: 0 auto;
            padding: clamp(22px, 4vw, 64px);
        }

        .alat-header,
        .alat-identitas,
        .alat-jumlah,
        .alat-kondisi li,
        .alat-aksi {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .alat-header,
        .alat-jumlah,
        .alat-kondisi li {
            justify-content: space-between;
        }

        .alat-header {
            flex-wrap: wrap;
            margin-bottom: 24px;
        }

        .alat-header h1 {
            margin: 0;
            font-size: clamp(32px, 4vw, 48px);
            line-height: 1.15;
            letter-spacing: -.04em;
        }

        .alat-header p {
            margin: 8px 0 0;
            color: #655852;
        }

        .alat-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(min(100%, 300px), 1fr));
            grid-auto-rows: 1fr;
            align-items: stretch;
            gap: 16px;
        }

        .alat-card {
            display: flex;
            flex-direction: column;
            min-width: 0;
            padding: 22px;
            background: #fffaf5;
            border: 1px solid #e1cdbf;
            border-radius: 20px;
            box-shadow: 0 4px 14px rgba(52, 29, 20, .04);
        }

        .alat-identitas {
            align-items: flex-start;
            min-height: 76px;
        }

        .alat-identitas > div:last-child {
            min-width: 0;
            overflow-wrap: anywhere;
        }

        .alat-identitas h2 {
            margin: 0;
            font-size: 21px;
            line-height: 1.3;
        }

        .alat-kategori {
            margin: 0 0 3px;
            color: #783456;
            font-size: 13px;
            font-weight: 650;
        }

        .alat-foto {
            display: grid;
            place-items: center;
            flex: 0 0 54px;
            width: 54px;
            height: 54px;
            overflow: hidden;
            border-radius: 15px;
            background: #f2e4d5;
            font-size: 24px;
        }

        .alat-foto img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        .alat-status {
            align-self: flex-start;
            margin-top: 12px;
            padding: 4px 10px;
            border-radius: 16px;
            font-size: 13px;
            font-weight: 700;
        }

        .alat-status.aktif {
            background: #e2efe7;
            color: #245744;
        }

        .alat-status.nonaktif {
            background: #eee5df;
            color: #664e45;
        }

        .alat-tarif {
            margin: 14px 0;
        }

        .alat-jumlah {
            padding-top: 14px;
            border-top: 1px solid #e5d4c7;
        }

        .alat-jumlah strong {
            font-size: 22px;
        }

        .alat-kondisi {
            margin-top: 14px;
        }

        .alat-kondisi summary {
            color: #783456;
            font-weight: 650;
            cursor: pointer;
        }

        .alat-kondisi ul {
            display: grid;
            gap: 8px;
            margin: 14px 0 0;
            padding: 0;
            list-style: none;
        }

        .alat-aksi {
            flex-wrap: wrap;
            gap: 8px;
            margin-top: auto;
            padding-top: 18px;
        }

        .alat-aksi form {
            margin: 0;
        }

        .alat-aksi .form-hapus {
            margin-left: auto;
        }

        .alat-tombol {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            min-height: 44px;
            padding: 8px 13px;
            border: 1px solid transparent;
            border-radius: 22px;
            background: #f1e4db;
            color: #752c51;
            font: inherit;
            font-size: 14px;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
        }

        .alat-tombol.utama {
            background: #ff84aa;
            color: #172333;
        }

        .alat-tombol.status {
            background: transparent;
            border-color: #cc9aaf;
        }

        .alat-tombol.hapus {
            width: 44px;
            padding: 0;
            background: #fff0f2;
            color: #a42449;
            border-color: #edb3c1;
        }

        .alat-tombol.hapus svg {
            width: 19px;
            height: 19px;
        }

        .alat-pesan {
            margin: 0 0 18px;
            padding: 16px 18px;
            border-radius: 14px;
        }

        .alat-pesan.sukses {
            background: #e4f1e9;
            color: #204f43;
        }

        .alat-pesan.error {
            background: #ffe6e8;
            color: #812b40;
        }

        .alat-pesan.kosong {
            background: #fffaf5;
            border: 1px dashed #d7c1b2;
        }

        @media (max-width: 480px) {
            .halaman-alat {
                padding: 22px 16px;
            }

            .alat-card {
                padding: 18px;
            }
        }
    </style>
</head>

<body class="campora-admin-layout">
    <?php require $root . '/includes/admin/sidebar.php'; ?>

    <main class="halaman-alat">
        <header class="alat-header">
            <div>
                <h1>Kelola alat</h1>

                <?php if (!$gagalMemuat): ?>
                    <p>
                        <?= count($daftarAlat) ?> jenis alat ·
                        <?= (int) $totalUnit ?> unit fisik aktif
                    </p>
                <?php endif; ?>
            </div>

            <a class="alat-tombol utama" href="tambah.php">+ Tambah alat</a>
        </header>

        <?php if ($pesan !== ''): ?>
            <p class="alat-pesan sukses" role="status"><?= $escape($pesan) ?></p>
        <?php endif; ?>

        <?php if ($error !== ''): ?>
            <p class="alat-pesan error" role="alert"><?= $escape($error) ?></p>
        <?php endif; ?>

        <?php if ($terhalang): ?>
            <p id="pesan-terhalang" class="alat-pesan error" role="alert"
               data-id="<?= (int) $terhalang['id'] ?>"
               data-aktif="<?= (int) $terhalang['aktif'] ?>">
                <?= $escape($terhalang['pesan']) ?>
            </p>
        <?php endif; ?>

        <?php if ($gagalMemuat): ?>
            <p class="alat-pesan error" role="alert">
                Data alat gagal dimuat. Silakan muat ulang halaman.
            </p>

        <?php elseif (!$daftarAlat): ?>
            <p class="alat-pesan kosong">Belum ada alat dalam inventaris CAMPORA.</p>

        <?php else: ?>
            <section class="alat-grid" aria-label="Daftar alat">
                <?php foreach ($daftarAlat as $alat): ?>
                    <?php
                    $id = (int) $alat['id_alat'];
                    $aktif = (int) $alat['aktif'] === 1;
                    $nama = $alat['nama_alat'];
                    $foto = basename((string) $alat['foto']);
                    $adaFoto = $foto !== '' && is_file($root . $folderFoto . $foto);
                    ?>

                    <article class="alat-card">
                        <div class="alat-identitas">
                            <div class="alat-foto" aria-hidden="true">
                                <?php if ($adaFoto): ?>
                                    <img src="<?= $escape('/campora' . $folderFoto . rawurlencode($foto)) ?>"
                                         alt="" loading="lazy">
                                <?php else: ?>
                                    <span>🏕️</span>
                                <?php endif; ?>
                            </div>

                            <div>
                                <p class="alat-kategori"><?= $escape($alat['nama_kategori']) ?></p>
                                <h2><?= $escape($nama) ?></h2>
                            </div>
                        </div>

                        <span class="alat-status <?= $aktif ? 'aktif' : 'nonaktif' ?>">
                            <?= $aktif ? 'Aktif' : 'Nonaktif' ?>
                        </span>

                        <p class="alat-tarif">
                            <strong>Rp<?= number_format((int) $alat['tarif_harian'], 0, ',', '.') ?></strong>
                            / hari
                        </p>

                        <div class="alat-jumlah">
                            <span>Unit fisik aktif</span>
                            <strong><?= (int) $alat['jumlah_unit'] ?></strong>
                        </div>

                        <details class="alat-kondisi">
                            <summary>Lihat kondisi semua unit</summary>

                            <ul>
                                <?php foreach ($kondisi as $kolom => $label): ?>
                                    <li>
                                        <span><?= $escape($label) ?></span>
                                        <strong><?= (int) $alat[$kolom] ?></strong>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </details>

                        <div class="alat-aksi">
                            <a class="alat-tombol" href="edit.php?id=<?= $id ?>">Edit alat</a>

                            <form id="status-alat-<?= $id ?>" method="post" action="proses_aksi.php">
                                <input type="hidden" name="id" value="<?= $id ?>">
                                <input type="hidden" name="token" value="<?= $escape($token) ?>">
                                <input type="hidden" name="aksi" value="<?= $aktif ? 'nonaktifkan' : 'aktifkan' ?>">

                                <button type="submit" class="alat-tombol status">
                                    <?= $aktif ? 'Nonaktifkan' : 'Aktifkan kembali' ?>
                                </button>
                            </form>

                            <form class="form-hapus" method="post" action="proses_aksi.php"
                                  data-nama="<?= $escape($nama) ?>">
                                <input type="hidden" name="id" value="<?= $id ?>">
                                <input type="hidden" name="token" value="<?= $escape($token) ?>">
                                <input type="hidden" name="aksi" value="hapus">

                                <button type="submit" class="alat-tombol hapus"
                                        aria-label="Hapus <?= $escape($nama) ?>"
                                        title="Hapus <?= $escape($nama) ?>" disabled>
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                         stroke-width="1.8" stroke-linecap="round"
                                         stroke-linejoin="round" aria-hidden="true">
                                        <path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7M14 10v7"/>
                                    </svg>
                                </button>
                            </form>
                        </div>
                    </article>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>

        <?php require $root . '/includes/admin/footer.php'; ?>
    </main>

    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script>
        (() => {
            for (const form of document.querySelectorAll('.form-hapus')) {
                form.addEventListener('submit', async (event) => {
                    event.preventDefault();

                    const nama = form.dataset.nama;
                    const pesan = `Data ${nama} beserta unit fisiknya akan dihapus permanen.`;
                    let setuju;

                    if (window.Swal) {
                        const hasil = await Swal.fire({
                            icon: 'warning',
                            titleText: `Hapus ${nama}?`,
                            text: pesan,
                            showCancelButton: true,
                            confirmButtonText: 'Ya, hapus alat',
                            cancelButtonText: 'Batal',
                            confirmButtonColor: '#a42449',
                            focusCancel: true
                        });

                        setuju = hasil.isConfirmed;
                    } else {
                        setuju = window.confirm(`Hapus ${nama}?\n\n${pesan}`);
                    }

                    if (setuju) {
                        form.submit();
                    }
                });

                form.querySelector('button').disabled = false;
            }

            const pesan = document.getElementById('pesan-terhalang');
            if (!pesan || !window.Swal) return;

            const formStatus = document.getElementById(`status-alat-${pesan.dataset.id}`);
            const bisaNonaktif = pesan.dataset.aktif === '1'
                && formStatus?.elements.aksi.value === 'nonaktifkan';

            Swal.fire({
                icon: 'info',
                titleText: 'Alat tidak bisa dihapus',
                text: pesan.textContent.trim(),
                showCancelButton: bisaNonaktif,
                confirmButtonText: bisaNonaktif ? 'Nonaktifkan saja' : 'Mengerti',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#783456',
                focusCancel: bisaNonaktif
            }).then((hasil) => {
                if (hasil.isConfirmed && bisaNonaktif) {
                    formStatus.requestSubmit();
                }
            });
        })();
    </script>
</body>
</html>