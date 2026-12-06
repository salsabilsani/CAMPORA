<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

$admin = wajibRole($koneksi, ['admin']);

$escape = static function ($nilai): string {
    return htmlspecialchars(
        (string) $nilai,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
};

$formatTanggal = static function (?string $nilai): string {
    if (!$nilai) {
        return '—';
    }

    return (new DateTimeImmutable($nilai))->format('d/m/Y H:i') . ' WIB';
};

if (empty($_SESSION['csrf_pemeriksaan'])) {
    $_SESSION['csrf_pemeriksaan'] = bin2hex(random_bytes(32));
}

$token = $_SESSION['csrf_pemeriksaan'];

$pesanBerhasil = $_SESSION['pemeriksaan_berhasil'] ?? '';
$pesanError = $_SESSION['pemeriksaan_error'] ?? '';

unset(
    $_SESSION['pemeriksaan_berhasil'],
    $_SESSION['pemeriksaan_error']
);

/*
 * Ambil pesanan yang masih mempunyai unit diterima
 * dengan hasil pemeriksaan belum terisi.
 */
$sqlPesanan = "
    SELECT
        r.id_reservasi,
        r.kode_booking,
        r.nama_kontak,
        r.telepon_kontak,
        p.id_pengembalian
    FROM reservasi AS r
    INNER JOIN pengembalian AS p
        ON p.id_reservasi = r.id_reservasi
    WHERE r.status_reservasi = 'pengembalian'
      AND EXISTS (
          SELECT 1
          FROM detail_pengembalian AS d
          WHERE d.id_pengembalian = p.id_pengembalian
            AND d.id_reservasi = r.id_reservasi
            AND d.status_penerimaan = 'diterima'
            AND d.hasil_pemeriksaan IS NULL
      )
    ORDER BY
        p.dibuka_pada ASC,
        r.id_reservasi ASC
";

$daftarPesanan = $koneksi->query($sqlPesanan)->fetch_all(MYSQLI_ASSOC);

/*
 * Rincian seluruh unit yang sudah diterima pada pesanan dalam antrean.
 * Unit yang sudah diperiksa tetap ditampilkan sebagai informasi.
 */
$sqlUnit = "
    SELECT
        d.id_detail_kembali,
        d.id_reservasi,
        d.diterima_pada,
        d.hasil_pemeriksaan,
        d.diperiksa_pada,
        d.catatan,
        u.kode_unit,
        u.status_fisik,
        u.dinonaktifkan_pada,
        a.nama_alat,
        pemeriksa.nama AS nama_pemeriksa
    FROM detail_pengembalian AS d
    INNER JOIN reservasi AS r
        ON r.id_reservasi = d.id_reservasi
    INNER JOIN alokasi_unit AS au
        ON au.id_alokasi = d.id_alokasi
       AND au.id_reservasi = d.id_reservasi
    INNER JOIN unit_alat AS u
        ON u.id_unit = au.id_unit
    INNER JOIN alat AS a
        ON a.id_alat = u.id_alat
    LEFT JOIN pengguna AS pemeriksa
        ON pemeriksa.id_pengguna = d.diperiksa_oleh
    WHERE r.status_reservasi = 'pengembalian'
      AND d.status_penerimaan = 'diterima'
      AND EXISTS (
          SELECT 1
          FROM detail_pengembalian AS antrean
          WHERE antrean.id_pengembalian = d.id_pengembalian
            AND antrean.id_reservasi = d.id_reservasi
            AND antrean.status_penerimaan = 'diterima'
            AND antrean.hasil_pemeriksaan IS NULL
      )
    ORDER BY
        d.id_reservasi,
        d.diterima_pada,
        u.kode_unit
";

$unitPerPesanan = [];
$jumlahUnitMenunggu = 0;

foreach ($koneksi->query($sqlUnit)->fetch_all(MYSQLI_ASSOC) as $unit) {
    $idReservasi = (int) $unit['id_reservasi'];

    $unitPerPesanan[$idReservasi][] = $unit;

    if ($unit['hasil_pemeriksaan'] === null) {
        $jumlahUnitMenunggu++;
    }
}

$jumlahPesanan = count($daftarPesanan);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Pemeriksaan Alat | CAMPORA</title>

    <style>
        * {
            box-sizing: border-box;
        }

        [hidden] {
            display: none !important;
        }

        body {
            margin: 0;
            background: #f5efe9;
            color: #172636;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .inspection-layout {
            display: flex;
            min-height: 100vh;
        }

        .inspection-content {
            flex: 1;
            min-width: 0;
            display: flex;
            flex-direction: column;
        }

        .inspection-main {
            flex: 1;
            width: 100%;
            max-width: 1600px;
            margin: 0 auto;
            padding: clamp(32px, 5vw, 76px)
                     clamp(20px, 4vw, 64px) 88px;
        }

        .inspection-main h1 {
            margin: 0;
            font-size: clamp(32px, 3.2vw, 48px);
            line-height: 1.15;
        }

        .inspection-summary {
            margin: 12px 0 26px;
            color: #66564c;
            line-height: 1.6;
        }

        .inspection-notice {
            margin-bottom: 18px;
            padding: 16px 20px;
            border-radius: 14px;
            line-height: 1.6;
        }

        .inspection-notice.success {
            background: #e0efe7;
            color: #215a47;
        }

        .inspection-notice.error {
            background: #f9e0e5;
            color: #a82240;
        }

        .inspection-panel {
            overflow: hidden;
            background: #fffaf5;
            border: 1px solid #e8cdbb;
            border-radius: 20px;
        }

        .inspection-search {
            padding: 24px;
        }

        .inspection-search label,
        .inspection-label {
            display: block;
            margin-bottom: 8px;
            font-weight: 700;
        }

        .inspection-search input {
            width: min(100%, 650px);
        }

        .inspection-input,
        .inspection-select,
        .inspection-textarea {
            padding: 11px 14px;
            border: 1px solid #ceab97;
            border-radius: 12px;
            background: #fffdf9;
            color: #172636;
            font: inherit;
        }

        .inspection-select,
        .inspection-textarea {
            width: 100%;
        }

        .inspection-textarea {
            min-height: 95px;
            resize: vertical;
        }

        .inspection-input:focus-visible,
        .inspection-select:focus-visible,
        .inspection-textarea:focus-visible,
        .inspection-button:focus-visible {
            outline: 2px solid #90315f;
            outline-offset: 3px;
        }

        .inspection-table-wrap {
            overflow-x: auto;
        }

        .inspection-table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
        }

        .inspection-table th,
        .inspection-table td {
            padding: 16px;
            vertical-align: middle;
        }

        .inspection-table th {
            background: #f2e6da;
            font-size: .92rem;
            white-space: nowrap;
        }

        .inspection-table td {
            border-top: 1px solid #ead9cf;
        }

        .inspection-muted {
            display: block;
            margin-top: 6px;
            color: #756156;
            font-size: .88rem;
            line-height: 1.6;
        }

        .inspection-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 10px 16px;
            border: 1px solid #ddbdcc;
            border-radius: 999px;
            background: #f2e4db;
            color: #90315f;
            font: inherit;
            font-size: .9rem;
            font-weight: 700;
            cursor: pointer;
            white-space: nowrap;
        }

        .inspection-button.primary {
            border-color: #ff7ba5;
            background: #ff7ba5;
            color: #172636;
        }

        .inspection-button:disabled {
            opacity: .55;
            cursor: not-allowed;
        }

        .inspection-detail-cell {
            background: #fcf5ee;
        }

        .inspection-detail h2 {
            margin: 4px 0 12px;
            font-size: 1.2rem;
        }

        .inspection-detail p {
            line-height: 1.6;
        }

        .inspection-unit {
            margin-top: 16px;
            padding: 20px;
            border: 1px solid #e8cdbb;
            border-radius: 16px;
            background: #fffaf5;
        }

        .inspection-unit-head {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 16px;
            margin-bottom: 16px;
        }

        .inspection-unit h3 {
            margin: 0;
            font-size: 1.05rem;
        }

        .inspection-unit-fields {
            display: grid;
            grid-template-columns: minmax(180px, 1fr) minmax(250px, 2fr);
            gap: 18px;
        }

        .inspection-badge {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 999px;
            background: #f7ead7;
            color: #80501b;
            font-size: .85rem;
            font-weight: 700;
            white-space: nowrap;
        }

        .inspection-badge.good {
            background: #e0efe7;
            color: #215a47;
        }

        .inspection-badge.bad {
            background: #f9e0e5;
            color: #a82240;
        }

        .inspection-history {
            margin-top: 12px;
            padding: 12px 14px;
            border-radius: 10px;
            background: #f5eee7;
            color: #66564c;
            font-size: .9rem;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
        }

        .inspection-actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            margin-top: 20px;
        }

        .inspection-actions p {
            flex: 1;
            min-width: 220px;
            margin: 0;
            color: #66564c;
            font-size: .9rem;
        }

        .inspection-empty {
            padding: 30px 20px !important;
            text-align: center;
            color: #66564c;
        }

        @media (max-width: 760px) {
            .inspection-layout {
                flex-direction: column;
            }

            .inspection-main {
                padding: 24px 14px 80px;
            }

            .inspection-search {
                padding: 18px;
            }

            .inspection-unit-fields {
                grid-template-columns: 1fr;
            }

            .inspection-unit-head {
                flex-direction: column;
            }

            .inspection-table th,
            .inspection-table td {
                padding: 12px;
            }
        }
    </style>
</head>

<body>
<div class="campora-admin-layout inspection-layout">
    <?php require $root . '/includes/admin/sidebar.php'; ?>

    <div class="inspection-content">
        <main class="inspection-main">
            <h1>Pemeriksaan alat</h1>

            <p class="inspection-summary">
                <?= $jumlahPesanan ?> pesanan
                ·
                <?= $jumlahUnitMenunggu ?> unit menunggu pemeriksaan
            </p>

            <?php if ($pesanBerhasil !== ''): ?>
                <div class="inspection-notice success" role="status">
                    <?= $escape($pesanBerhasil) ?>
                </div>
            <?php endif; ?>

            <?php if ($pesanError !== ''): ?>
                <div class="inspection-notice error" role="alert">
                    <?= $escape($pesanError) ?>
                </div>
            <?php endif; ?>

            <section
                class="inspection-panel"
                aria-label="Antrean pemeriksaan alat"
            >
                <div class="inspection-search">
                    <label for="cari-pemeriksaan">Cari pemeriksaan</label>

                    <input
                        class="inspection-input"
                        type="search"
                        id="cari-pemeriksaan"
                        placeholder="Kode pesanan, nama penyewa, atau kode unit"
                    >
                </div>

                <div class="inspection-table-wrap">
                    <table class="inspection-table">
                        <thead>
                            <tr>
                                <th scope="col">Kode pesanan</th>
                                <th scope="col">Nama penyewa</th>
                                <th scope="col">Menunggu pemeriksaan</th>
                                <th scope="col">Progres pemeriksaan</th>
                                <th scope="col">Aksi</th>
                            </tr>
                        </thead>

                        <tbody>
                        <?php foreach ($daftarPesanan as $pesanan): ?>
                            <?php
                            $idReservasi = (int) $pesanan['id_reservasi'];
                            $daftarUnit = $unitPerPesanan[$idReservasi] ?? [];

                            $jumlahDiperiksa = 0;
                            $kodeUnitPencarian = [];

                            foreach ($daftarUnit as $unit) {
                                $kodeUnitPencarian[] = $unit['kode_unit'];

                                if ($unit['hasil_pemeriksaan'] !== null) {
                                    $jumlahDiperiksa++;
                                }
                            }

                            $jumlahDiterima = count($daftarUnit);
                            $jumlahMenunggu = $jumlahDiterima - $jumlahDiperiksa;
                            $detailId = 'pemeriksaan-' . $idReservasi;

                            $teksPencarian =
                                $pesanan['kode_booking'] . ' ' .
                                $pesanan['nama_kontak'] . ' ' .
                                implode(' ', $kodeUnitPencarian);
                            ?>

                            <tr
                                data-pesanan
                                data-cari="<?= $escape($teksPencarian) ?>"
                                data-detail="<?= $escape($detailId) ?>"
                            >
                                <td>
                                    <strong>
                                        <?= $escape($pesanan['kode_booking']) ?>
                                    </strong>
                                </td>

                                <td>
                                    <?= $escape($pesanan['nama_kontak']) ?>
                                </td>

                                <td>
                                    <span class="inspection-badge">
                                        <?= $jumlahMenunggu ?> unit
                                    </span>
                                </td>

                                <td>
                                    <?= $jumlahDiperiksa ?>
                                    dari
                                    <?= $jumlahDiterima ?> unit

                                    <span class="inspection-muted">
                                        Dihitung dari unit yang sudah diterima
                                    </span>
                                </td>

                                <td>
                                    <button
                                        type="button"
                                        class="inspection-button"
                                        data-buka-detail="<?= $escape($detailId) ?>"
                                        aria-expanded="false"
                                        aria-controls="<?= $escape($detailId) ?>"
                                    >
                                        Periksa alat
                                    </button>
                                </td>
                            </tr>

                            <tr id="<?= $escape($detailId) ?>" hidden>
                                <td colspan="5" class="inspection-detail-cell">
                                    <div class="inspection-detail">
                                        <h2>
                                            Pemeriksaan
                                            <?= $escape($pesanan['kode_booking']) ?>
                                        </h2>

                                        <p>
                                            Penyewa:
                                            <strong>
                                                <?= $escape($pesanan['nama_kontak']) ?>
                                            </strong>
                                            ·
                                            <?= $escape($pesanan['telepon_kontak']) ?>
                                        </p>

                                        <p>
                                            Pilih hasil untuk unit yang sudah diperiksa.
                                            Biarkan pilihan Belum diperiksa untuk
                                            unit yang akan diperiksa menyusul.
                                        </p>

                                        <form
                                            action="proses_periksa.php"
                                            method="post"
                                            class="inspection-form"
                                        >
                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= $escape($token) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="kode_booking"
                                                value="<?= $escape($pesanan['kode_booking']) ?>"
                                            >

                                            <?php foreach ($daftarUnit as $unit): ?>
                                                <?php
                                                $idDetail = (int) $unit['id_detail_kembali'];
                                                $sudahDiperiksa =
                                                    $unit['hasil_pemeriksaan'] !== null;
                                                ?>

                                                <section class="inspection-unit">
                                                    <div class="inspection-unit-head">
                                                        <div>
                                                            <h3>
                                                                <?= $escape($unit['kode_unit']) ?>
                                                                ·
                                                                <?= $escape($unit['nama_alat']) ?>
                                                            </h3>

                                                            <span class="inspection-muted">
                                                                Diterima:
                                                                <?= $escape($formatTanggal(
                                                                    $unit['diterima_pada']
                                                                )) ?>
                                                            </span>
                                                        </div>

                                                        <?php if (!$sudahDiperiksa): ?>
                                                            <span class="inspection-badge">
                                                                Belum diperiksa
                                                            </span>
                                                        <?php else: ?>
                                                            <span class="inspection-badge <?= $unit['hasil_pemeriksaan'] === 'layak' ? 'good' : 'bad' ?>">
                                                                <?= $escape(ucfirst(
                                                                    $unit['hasil_pemeriksaan']
                                                                )) ?>
                                                            </span>
                                                        <?php endif; ?>
                                                    </div>

                                                    <?php if ($sudahDiperiksa): ?>
                                                        <p>
                                                            Diperiksa oleh
                                                            <strong>
                                                                <?= $escape(
                                                                    $unit['nama_pemeriksa'] ?? '—'
                                                                ) ?>
                                                            </strong>
                                                            pada
                                                            <?= $escape($formatTanggal(
                                                                $unit['diperiksa_pada']
                                                            )) ?>.
                                                        </p>
                                                    <?php else: ?>
                                                        <div class="inspection-unit-fields">
                                                            <div>
                                                                <label
                                                                    class="inspection-label"
                                                                    for="hasil-<?= $idDetail ?>"
                                                                >
                                                                    Hasil pemeriksaan
                                                                </label>

                                                                <select
                                                                    class="inspection-select"
                                                                    id="hasil-<?= $idDetail ?>"
                                                                    name="unit[<?= $idDetail ?>][hasil]"
                                                                    data-hasil
                                                                >
                                                                    <option value="">
                                                                        Belum diperiksa
                                                                    </option>
                                                                    <option value="layak">
                                                                        Layak
                                                                    </option>
                                                                    <option value="rusak">
                                                                        Rusak
                                                                    </option>
                                                                </select>
                                                            </div>

                                                            <div>
                                                                <label
                                                                    class="inspection-label"
                                                                    for="catatan-<?= $idDetail ?>"
                                                                >
                                                                    Catatan pemeriksaan
                                                                </label>

                                                                <textarea
                                                                    class="inspection-textarea"
                                                                    id="catatan-<?= $idDetail ?>"
                                                                    name="unit[<?= $idDetail ?>][catatan]"
                                                                    maxlength="1000"
                                                                    data-catatan
                                                                    placeholder="Wajib diisi jika hasil pemeriksaan Rusak."
                                                                ></textarea>
                                                            </div>
                                                        </div>

                                                        <?php if ($unit['dinonaktifkan_pada'] !== null): ?>
                                                            <p class="inspection-muted">
                                                                Unit ini sedang dinonaktifkan.
                                                                Hasil Layak tidak otomatis
                                                                mengaktifkannya kembali.
                                                            </p>
                                                        <?php endif; ?>
                                                    <?php endif; ?>

                                                    <?php if (!empty($unit['catatan'])): ?>
                                                        <div class="inspection-history"><?= $escape($unit['catatan']) ?></div>
                                                    <?php endif; ?>
                                                </section>
                                            <?php endforeach; ?>

                                            <div class="inspection-actions">
                                                <p>
                                                    Hasil Rusak akan dicatat untuk
                                                    penanganan melalui menu
                                                    Kerusakan &amp; penggantian.
                                                </p>

                                                <button
                                                    type="submit"
                                                    class="inspection-button primary"
                                                >
                                                    Simpan pemeriksaan
                                                </button>
                                            </div>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>

                        <?php if ($jumlahPesanan === 0): ?>
                            <tr>
                                <td colspan="5" class="inspection-empty">
                                    Belum ada unit yang menunggu pemeriksaan.
                                    Unit akan muncul setelah diterima
                                    melalui menu Pengembalian alat.
                                </td>
                            </tr>
                        <?php else: ?>
                            <tr id="pemeriksaan-kosong" hidden>
                                <td colspan="5" class="inspection-empty">
                                    Tidak ada pemeriksaan yang cocok
                                    dengan pencarian.
                                </td>
                            </tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </main>

        <?php require $root . '/includes/admin/footer.php'; ?>
    </div>
</div>

<script>
(() => {
    const cari = document.getElementById('cari-pemeriksaan');
    const daftarBaris = document.querySelectorAll('[data-pesanan]');
    const kosong = document.getElementById('pemeriksaan-kosong');

    cari.addEventListener('input', () => {
        const kata = cari.value.trim().toLocaleLowerCase('id');
        let jumlahCocok = 0;

        daftarBaris.forEach(baris => {
            const cocok = baris.dataset.cari
                .toLocaleLowerCase('id')
                .includes(kata);

            baris.hidden = !cocok;

            const tombol = baris.querySelector('[data-buka-detail]');
            const detail = document.getElementById(baris.dataset.detail);

            detail.hidden = !cocok
                || tombol.getAttribute('aria-expanded') !== 'true';

            if (cocok) {
                jumlahCocok++;
            }
        });

        if (kosong) {
            kosong.hidden = jumlahCocok > 0;
        }
    });

    document.querySelectorAll('[data-buka-detail]').forEach(tombol => {
        tombol.addEventListener('click', () => {
            const detail = document.getElementById(
                tombol.dataset.bukaDetail
            );

            const terbuka =
                tombol.getAttribute('aria-expanded') === 'true';

            tombol.setAttribute('aria-expanded', terbuka ? 'false' : 'true');
            tombol.textContent = terbuka ? 'Periksa alat' : 'Tutup detail';
            detail.hidden = terbuka;
        });
    });

    document.querySelectorAll('[data-hasil]').forEach(select => {
        select.addEventListener('change', () => {
            const bagian = select.closest('.inspection-unit');
            const catatan = bagian.querySelector('[data-catatan]');

            catatan.required = select.value === 'rusak';
        });
    });

    document.querySelectorAll('.inspection-form').forEach(form => {
        form.addEventListener('submit', event => {
            const pilihan = [...form.querySelectorAll('[data-hasil]')];
            const diisi = pilihan.filter(select => select.value !== '');

            if (diisi.length === 0) {
                event.preventDefault();
                alert('Pilih hasil pemeriksaan untuk minimal satu unit.');
                return;
            }

            for (const select of pilihan) {
                const bagian = select.closest('.inspection-unit');
                const catatan = bagian.querySelector('[data-catatan]');

                if (select.value === '' && catatan.value.trim() !== '') {
                    event.preventDefault();
                    alert('Pilih hasil pemeriksaan untuk unit yang diberi catatan.');
                    select.focus();
                    return;
                }

                if (select.value === 'rusak' && catatan.value.trim() === '') {
                    event.preventDefault();
                    alert('Isi catatan kerusakan untuk unit yang dinyatakan Rusak.');
                    catatan.focus();
                    return;
                }
            }

            if (!confirm(
                `Simpan hasil pemeriksaan untuk ${diisi.length} unit? ` +
                'Pastikan kondisi setiap unit sudah diperiksa.'
            )) {
                event.preventDefault();
                return;
            }

            const tombol = form.querySelector('button[type="submit"]');
            tombol.disabled = true;
            tombol.textContent = 'Menyimpan...';
        });
    });
})();
</script>
</body>
</html>