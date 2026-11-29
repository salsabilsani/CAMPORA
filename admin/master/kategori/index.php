<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

wajibRole($koneksi, ['admin']);

$escape = static function ($nilai): string {
    return htmlspecialchars((string) $nilai, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

$daftarKategori = [];
$totalJenisAlat = 0;
$gagalMemuat = false;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $hasil = $koneksi->query("
        SELECT k.id_kategori, k.nama_kategori, a.id_alat, a.nama_alat, a.aktif
        FROM kategori AS k
        LEFT JOIN alat AS a ON a.id_kategori = k.id_kategori
        ORDER BY k.nama_kategori, k.id_kategori, a.nama_alat, a.id_alat
    ");

    while ($baris = $hasil->fetch_assoc()) {
        $id = (int) $baris['id_kategori'];

        if (!isset($daftarKategori[$id])) {
            $daftarKategori[$id] = [
                'nama' => $baris['nama_kategori'],
                'alat' => [],
            ];
        }

        if ($baris['id_alat'] !== null) {
            $daftarKategori[$id]['alat'][] = [
                'nama'  => $baris['nama_alat'],
                'aktif' => (int) $baris['aktif'] === 1,
            ];
            $totalJenisAlat++;
        }
    }

    $hasil->free();
} catch (mysqli_sql_exception $exception) {
    error_log('CAMPORA daftar kategori: ' . $exception->getMessage());
    $gagalMemuat = true;
}

if (empty($_SESSION['token_hapus_kategori'])) {
    $_SESSION['token_hapus_kategori'] = bin2hex(random_bytes(32));
}

$tokenHapus = $_SESSION['token_hapus_kategori'];
$pesan = $_SESSION['pesan_kategori'] ?? '';
$error = $_SESSION['error_kategori'] ?? '';
unset($_SESSION['pesan_kategori'], $_SESSION['error_kategori']);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Kategori Alat | CAMPORA</title>

    <style>
        body.campora-admin-layout {
            background: #f6efe8;
            color: #152232;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .halaman-kategori, .halaman-kategori * { box-sizing: border-box; }

        .halaman-kategori {
            width: 100%;
            max-width: 1580px;
            margin: 0 auto;
            padding: clamp(22px, 4vw, 64px);
        }

        .kategori-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 16px;
            margin-bottom: 24px;
        }

        .kategori-header h1 {
            margin: 0;
            font-size: clamp(32px, 4vw, 48px);
            line-height: 1.15;
            letter-spacing: -.04em;
        }

        .kategori-header p { margin: 8px 0 0; color: #655852; }

        .kategori-tombol {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            min-height: 44px;
            padding: 8px 16px;
            border: 1px solid transparent;
            border-radius: 24px;
            background: #f1e4db;
            color: #752c51;
            font: inherit;
            font-weight: 650;
            text-decoration: none;
            cursor: pointer;
        }

        .kategori-tombol.utama { background: #ff84aa; color: #172333; }
        .kategori-tombol.hapus {
            width: 44px;
            padding: 0;
            border-color: #edb3c1;
            background: #fff0f2;
            color: #a42449;
        }

        .kategori-panel {
            overflow: hidden;
            border: 1px solid #e1cdbf;
            border-radius: 20px;
            background: #fffaf5;
        }

        .kategori-pencarian {
            display: grid;
            gap: 7px;
            padding: 20px 24px;
        }

        .kategori-pencarian label { font-weight: 700; }
        .kategori-pencarian input {
            width: 100%;
            max-width: 400px;
            min-height: 44px;
            padding: 10px 14px;
            border: 1px solid #cbb5a6;
            border-radius: 12px;
            background: #fffdf9;
            color: inherit;
            font: inherit;
        }

        .kategori-wrap { overflow-x: auto; }
        .kategori-tabel {
            width: 100%;
            min-width: 740px;
            border-collapse: collapse;
        }

        .kategori-tabel th, .kategori-tabel td {
            padding: 14px 18px;
            text-align: left;
            vertical-align: middle;
        }

        .kategori-tabel thead th {
            background: #f2e6da;
            color: #4e4141;
            font-size: 14px;
        }

        .kategori-tabel tbody + tbody { border-top: 1px solid #ddcbbd; }
        .kategori-tabel tbody tr + tr { border-top: 1px solid #efe2d8; }
        .kategori-tabel .tengah { text-align: center; }

        .kategori-status {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 16px;
            font-size: 13px;
            font-weight: 700;
        }

        .kategori-status.aktif { background: #e2efe7; color: #245744; }
        .kategori-status.nonaktif { background: #eee5df; color: #664e45; }
        .kategori-redup { color: #6c5e56; }

        .kategori-aksi {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
        }

        .kategori-aksi form { margin: 0; }
        .kategori-pesan { margin: 0 0 18px; padding: 14px 18px; border-radius: 14px; }
        .kategori-pesan.sukses { background: #e4f1e9; color: #204f43; }
        .kategori-pesan.error { background: #ffe6e8; color: #812b40; }
        .kategori-kosong { margin: 0; padding: 24px; text-align: center; color: #655852; }

        @media (max-width: 600px) {
            .halaman-kategori { padding: 22px 16px; }
            .kategori-pencarian { padding: 16px; }
            .kategori-tabel th, .kategori-tabel td { padding: 12px 14px; }
        }
    </style>
</head>
<body class="campora-admin-layout">
    <?php require $root . '/includes/admin/sidebar.php'; ?>

    <main class="halaman-kategori">
        <header class="kategori-header">
            <div>
                <h1>Kategori alat</h1>
                <?php if (!$gagalMemuat): ?>
                    <p><?= count($daftarKategori) ?> kategori · <?= $totalJenisAlat ?> jenis alat</p>
                <?php endif; ?>
            </div>
            <a class="kategori-tombol utama" href="tambah.php">+ Tambah kategori</a>
        </header>

        <?php if ($pesan !== ''): ?>
            <p class="kategori-pesan sukses" role="status"><?= $escape($pesan) ?></p>
        <?php endif; ?>

        <?php if ($error !== ''): ?>
            <p id="kategori-error" class="kategori-pesan error" role="alert"><?= $escape($error) ?></p>
        <?php endif; ?>

        <?php if ($gagalMemuat): ?>
            <p class="kategori-pesan error" role="alert">Daftar kategori gagal dimuat.</p>
        <?php elseif (!$daftarKategori): ?>
            <section class="kategori-panel">
                <p class="kategori-kosong">Belum ada kategori alat.</p>
            </section>
        <?php else: ?>
            <section class="kategori-panel" aria-label="Daftar kategori">
                <div class="kategori-pencarian">
                    <label for="cari-kategori">Cari kategori</label>
                    <input id="cari-kategori" type="search" autocomplete="off"
                           placeholder="Contoh: Perlengkapan tidur"
                           aria-controls="tabel-kategori">
                </div>

                <div class="kategori-wrap" tabindex="0" role="region" aria-label="Tabel kategori alat">
                    <table id="tabel-kategori" class="kategori-tabel">
                        <thead>
                            <tr>
                                <th scope="col">Nama kategori</th>
                                <th scope="col" class="tengah">Jumlah jenis alat</th>
                                <th scope="col">Nama alat</th>
                                <th scope="col" class="tengah">Status</th>
                                <th scope="col" class="tengah">Aksi</th>
                            </tr>
                        </thead>

                        <?php foreach ($daftarKategori as $id => $kategori): ?>
                            <?php
                            $jumlah = count($kategori['alat']);
                            // Kategori kosong tetap mendapat satu baris dan tombol aksi.
                            $barisAlat = $jumlah > 0 ? $kategori['alat'] : [null];
                            $tinggiGrup = count($barisAlat);
                            ?>
                            <tbody data-kategori="<?= $escape($kategori['nama']) ?>">
                                <?php foreach ($barisAlat as $urutan => $alat): ?>
                                    <tr>
                                        <?php if ($urutan === 0): ?>
                                            <th scope="rowgroup" rowspan="<?= $tinggiGrup ?>">
                                                <?= $escape($kategori['nama']) ?>
                                            </th>
                                            <td class="tengah" rowspan="<?= $tinggiGrup ?>">
                                                <?= $jumlah ?>
                                            </td>
                                        <?php endif; ?>

                                        <?php if ($alat === null): ?>
                                            <td class="kategori-redup">Belum ada alat</td>
                                            <td class="tengah kategori-redup">—</td>
                                        <?php else: ?>
                                            <td><?= $escape($alat['nama']) ?></td>
                                            <td class="tengah">
                                                <span class="kategori-status <?= $alat['aktif'] ? 'aktif' : 'nonaktif' ?>">
                                                    <?= $alat['aktif'] ? 'Aktif' : 'Nonaktif' ?>
                                                </span>
                                            </td>
                                        <?php endif; ?>

                                        <?php if ($urutan === 0): ?>
                                            <td rowspan="<?= $tinggiGrup ?>">
                                                <div class="kategori-aksi">
                                                    <a class="kategori-tombol"
                                                       aria-label="Edit kategori <?= $escape($kategori['nama']) ?>"
                                                       href="edit.php?id=<?= (int) $id ?>">Edit</a>

                                                    <form action="hapus.php" method="post"
                                                          class="form-hapus-kategori"
                                                          data-nama="<?= $escape($kategori['nama']) ?>"
                                                          data-jumlah="<?= $jumlah ?>">
                                                        <input type="hidden" name="id" value="<?= (int) $id ?>">
                                                        <input type="hidden" name="token" value="<?= $escape($tokenHapus) ?>">
                                                        <button type="submit" class="kategori-tombol hapus"
                                                                aria-label="Hapus kategori <?= $escape($kategori['nama']) ?>"
                                                                title="Hapus kategori" disabled>
                                                            <svg width="19" height="19" viewBox="0 0 24 24"
                                                                 fill="none" stroke="currentColor" stroke-width="1.8"
                                                                 stroke-linecap="round" stroke-linejoin="round"
                                                                 aria-hidden="true">
                                                                <path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7M14 10v7"/>
                                                            </svg>
                                                        </button>
                                                    </form>
                                                </div>
                                            </td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        <?php endforeach; ?>
                    </table>
                </div>

                <p id="hasil-kosong" class="kategori-kosong" role="status" hidden>
                    Tidak ada kategori yang cocok dengan pencarianmu.
                </p>
            </section>
        <?php endif; ?>

        <?php require $root . '/includes/admin/footer.php'; ?>
    </main>

    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script>
        (() => {
            const pencarian = document.getElementById('cari-kategori');

            if (pencarian) {
                const grup = document.querySelectorAll('tbody[data-kategori]');
                const kosong = document.getElementById('hasil-kosong');

                pencarian.addEventListener('input', () => {
                    const kata = pencarian.value.trim().toLocaleLowerCase('id');
                    let tampil = 0;

                    for (const baris of grup) {
                        const cocok = baris.dataset.kategori.toLocaleLowerCase('id').includes(kata);
                        baris.hidden = !cocok;
                        if (cocok) tampil++;
                    }

                    kosong.hidden = tampil > 0;
                });
            }

            function beriInformasi(pesan) {
                if (window.Swal) {
                    return Swal.fire({
                        icon: 'info',
                        titleText: 'Penghapusan kategori',
                        text: pesan,
                        confirmButtonText: 'Mengerti',
                        confirmButtonColor: '#783456'
                    });
                }
                window.alert(pesan);
            }

            for (const form of document.querySelectorAll('.form-hapus-kategori')) {
                form.addEventListener('submit', async (event) => {
                    event.preventDefault();

                    const nama = form.dataset.nama;
                    const jumlah = Number(form.dataset.jumlah);

                    if (jumlah > 0) {
                        beriInformasi(
                            `Kategori "${nama}" masih digunakan oleh ${jumlah} jenis alat. ` +
                            'Pindahkan alat ke kategori lain terlebih dahulu.'
                        );
                        return;
                    }

                    const pertanyaan = `Hapus kategori "${nama}"?`;
                    let setuju;

                    if (window.Swal) {
                        const hasil = await Swal.fire({
                            icon: 'warning',
                            titleText: pertanyaan,
                            text: 'Kategori kosong ini akan dihapus permanen.',
                            showCancelButton: true,
                            confirmButtonText: 'Ya, hapus kategori',
                            cancelButtonText: 'Batal',
                            confirmButtonColor: '#a42449',
                            focusCancel: true
                        });
                        setuju = hasil.isConfirmed;
                    } else {
                        setuju = window.confirm(pertanyaan);
                    }

                    if (setuju) form.submit();
                });

                form.querySelector('button').disabled = false;
            }

            const error = document.getElementById('kategori-error');
            if (error && window.Swal) {
                Swal.fire({
                    icon: 'info',
                    titleText: 'Periksa kembali kategori',
                    text: error.textContent.trim(),
                    confirmButtonText: 'Mengerti',
                    confirmButtonColor: '#783456'
                });
            }
        })();
    </script>
</body>
</html>