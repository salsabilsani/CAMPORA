<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function siEscape($nilai): string
{
    return htmlspecialchars(
        (string) $nilai,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function siTanggal(?string $nilai): string
{
    if (!$nilai) {
        return '—';
    }

    return (new DateTimeImmutable($nilai))
        ->format('d/m/Y H:i \W\I\B');
}

$idLogin = (int) ($_SESSION['pengguna']['id_pengguna'] ?? 0);

$stmt = $koneksi->prepare(
    'SELECT id_pengguna
     FROM pengguna
     WHERE id_pengguna = ? AND aktif = 1'
);
$stmt->bind_param('i', $idLogin);
$stmt->execute();

$akunAktif = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$akunAktif) {
    unset($_SESSION['pengguna'], $_SESSION['auth_token']);
    session_regenerate_id(true);

    header('Location: /campora/auth/login.php', true, 303);
    exit;
}

$petugas = wajibRole($koneksi, ['staff']);

if (
    !isset($_SESSION['csrf_pemeriksaan'])
    || !is_string($_SESSION['csrf_pemeriksaan'])
    || $_SESSION['csrf_pemeriksaan'] === ''
) {
    $_SESSION['csrf_pemeriksaan'] = bin2hex(random_bytes(32));
}

$pesanBerhasil = $_SESSION['pemeriksaan_berhasil'] ?? '';
$pesanError = $_SESSION['pemeriksaan_error'] ?? '';

unset(
    $_SESSION['pemeriksaan_berhasil'],
    $_SESSION['pemeriksaan_error']
);

$daftarPesanan = [];
$unitPerPesanan = [];
$jumlahUnitMenunggu = 0;
$gagalMemuat = false;
$transaksiAktif = false;

try {
    $koneksi->query(
        'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'
    );

    $koneksi->begin_transaction(
        MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT
    );
    $transaksiAktif = true;

    $sqlPesanan = "
        SELECT
            r.id_reservasi,
            r.kode_booking,
            r.nama_kontak,
            r.telepon_kontak,
            p.id_pengembalian,
            p.waktu_akhir_denda,
            (
                SELECT COUNT(*)
                FROM detail_pengembalian AS sisa
                WHERE sisa.id_reservasi = r.id_reservasi
                  AND sisa.id_pengembalian = p.id_pengembalian
                  AND sisa.status_penerimaan = 'belum_kembali'
            ) AS jumlah_belum_kembali
        FROM reservasi AS r
        INNER JOIN pengembalian AS p
            ON p.id_reservasi = r.id_reservasi
        WHERE r.status_reservasi = 'pengembalian'
          AND EXISTS (
              SELECT 1
              FROM detail_pengembalian AS d
              WHERE d.id_reservasi = r.id_reservasi
                AND d.id_pengembalian = p.id_pengembalian
                AND d.status_penerimaan = 'diterima'
                AND d.hasil_pemeriksaan IS NULL
          )
        ORDER BY p.dibuka_pada, r.id_reservasi
    ";

    $daftarPesanan = $koneksi
        ->query($sqlPesanan)
        ->fetch_all(MYSQLI_ASSOC);

    $sqlUnit = "
        SELECT
            d.id_detail_kembali,
            d.id_reservasi,
            d.diterima_pada,
            d.hasil_pemeriksaan,
            d.diperiksa_pada,
            d.catatan,
            au.dilepas_pada,
            u.kode_unit,
            u.status_fisik,
            u.dinonaktifkan_pada,
            a.nama_alat,
            penerima.nama AS nama_penerima,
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
        LEFT JOIN pengguna AS penerima
            ON penerima.id_pengguna = d.diterima_oleh
        LEFT JOIN pengguna AS pemeriksa
            ON pemeriksa.id_pengguna = d.diperiksa_oleh
        WHERE r.status_reservasi = 'pengembalian'
          AND d.status_penerimaan = 'diterima'
          AND EXISTS (
              SELECT 1
              FROM detail_pengembalian AS antrean
              WHERE antrean.id_reservasi = d.id_reservasi
                AND antrean.id_pengembalian = d.id_pengembalian
                AND antrean.status_penerimaan = 'diterima'
                AND antrean.hasil_pemeriksaan IS NULL
          )
        ORDER BY d.id_reservasi, d.diterima_pada, u.kode_unit
    ";

    $hasilUnit = $koneksi->query($sqlUnit);

    while ($unit = $hasilUnit->fetch_assoc()) {
        $unitPerPesanan[(int) $unit['id_reservasi']][] = $unit;

        if ($unit['hasil_pemeriksaan'] === null) {
            $jumlahUnitMenunggu++;
        }
    }

    $hasilUnit->free();

    $koneksi->commit();
    $transaksiAktif = false;
} catch (mysqli_sql_exception $e) {
    if ($transaksiAktif) {
        try {
            $koneksi->rollback();
        } catch (mysqli_sql_exception $rollbackError) {
            error_log(
                'CAMPORA rollback daftar pemeriksaan: '
                . $rollbackError->getMessage()
            );
        }
    }

    error_log(
        'CAMPORA daftar pemeriksaan staf: ' . $e->getMessage()
    );

    http_response_code(500);

    $gagalMemuat = true;
    $daftarPesanan = [];
    $unitPerPesanan = [];
    $jumlahUnitMenunggu = 0;
}

$labelHasil = [
    'layak' => 'Layak',
    'rusak' => 'Rusak',
    'hilang' => 'Hilang',
];

$jumlahPesanan = count($daftarPesanan);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Pemeriksaan Alat Staf | CAMPORA</title>

    <style>
        * { box-sizing: border-box; }

        body {
            margin: 0;
            background: #f5efe9;
            color: #172636;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .si-main {
            width: 100%;
            min-width: 0;
            max-width: 1600px;
            margin: 0 auto;
            padding: clamp(28px, 4.5vw, 64px)
                     clamp(16px, 4vw, 60px) 40px;
        }

        .si-main h1 {
            margin: 0;
            font-size: clamp(30px, 3.2vw, 48px);
            line-height: 1.2;
        }

        .si-summary {
            margin: 12px 0 26px;
            color: #66564c;
            line-height: 1.6;
        }

        .si-notice {
            margin: 18px 0;
            padding: 16px 20px;
            border-radius: 15px;
            background: #faead1;
            color: #73480b;
            line-height: 1.6;
        }

        .si-notice.success {
            background: #e1efe7;
            color: #205841;
        }

        .si-notice.error {
            background: #f9e0e5;
            color: #982340;
        }

        .si-panel {
            overflow: hidden;
            border: 1px solid #e8cdbb;
            border-radius: 22px;
            background: #fffaf5;
        }

        .si-search {
            padding: 24px;
        }

        .si-label {
            display: block;
            margin-bottom: 8px;
            font-weight: 700;
        }

        .si-input,
        .si-select,
        .si-textarea {
            width: 100%;
            padding: 11px 14px;
            border: 1px solid #ceab97;
            border-radius: 13px;
            background: #fffdf9;
            color: inherit;
            font: inherit;
        }

        .si-search .si-input {
            max-width: 650px;
            min-height: 46px;
        }

        .si-textarea {
            min-height: 90px;
            resize: vertical;
        }

        .si-main :focus-visible {
            outline: 3px solid #90315f;
            outline-offset: 3px;
        }

        .si-scroll {
            overflow-x: auto;
        }

        .si-table {
            width: 100%;
            min-width: 900px;
            border-collapse: collapse;
            text-align: left;
        }

        .si-table > thead > tr > th,
        .si-table > tbody > tr > td {
            padding: 18px 16px;
            vertical-align: middle;
        }

        .si-table > thead > tr > th {
            background: #f2e6da;
            font-size: .92rem;
            white-space: nowrap;
        }

        .si-table > tbody > tr > td {
            border-top: 1px solid #ead9cf;
        }

        .si-small {
            display: block;
            margin-top: 6px;
            color: #66564c;
            font-size: .85rem;
            line-height: 1.6;
        }

        .si-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 10px 15px;
            border: 1px solid #ddbdcc;
            border-radius: 999px;
            background: #f3e4da;
            color: #81264f;
            font: inherit;
            font-size: .9rem;
            font-weight: 700;
            cursor: pointer;
            white-space: nowrap;
        }

        .si-button:hover {
            background: #f8dce8;
        }

        .si-button.primary {
            background: #ff8db4;
            border-color: #ff8db4;
            color: #172636;
        }

        .si-button.primary:hover {
            background: #ff71a3;
        }

        .si-button:disabled {
            opacity: .55;
            cursor: not-allowed;
        }

        .si-detail {
            background: #fcf5ee;
        }

        .si-detail > td {
            padding: 24px !important;
        }

        .si-detail h2 {
            margin: 0 0 12px;
            font-size: 1.2rem;
        }

        .si-unit {
            margin-top: 16px;
            padding: 20px;
            border: 1px solid #e8cdbb;
            border-radius: 17px;
            background: #fffaf5;
        }

        .si-unit h3 {
            margin: 0;
            font-size: 1rem;
        }

        .si-unit-grid {
            display: grid;
            grid-template-columns: minmax(180px, 1fr) minmax(240px, 2fr);
            gap: 20px;
            margin-top: 18px;
        }

        .si-history {
            margin-top: 12px;
            color: #66564c;
            font-size: .88rem;
            line-height: 1.6;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
        }

        .si-badge {
            display: inline-block;
            margin-top: 12px;
            padding: 6px 11px;
            border-radius: 999px;
            background: #e1efe7;
            color: #205841;
            font-size: .85rem;
            font-weight: 700;
        }

        .si-badge.rusak {
            background: #f9e0e5;
            color: #982340;
        }

        .si-submit {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 16px;
            margin-top: 24px;
        }

        .si-submit p {
            margin: 0;
            color: #66564c;
            line-height: 1.6;
        }

        .si-empty {
            padding: 32px 20px !important;
            color: #66564c;
            text-align: center;
            line-height: 1.6;
        }

        .si-main [hidden] {
            display: none !important;
        }

        @media (max-width: 760px) {
            .si-main {
                padding: 26px 14px 30px;
            }

            .si-search {
                padding: 18px;
            }

            .si-unit-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>

<body class="campora-staff-layout">
<?php require $root . '/includes/staff/sidebar.php'; ?>

<main class="si-main">
    <h1>Pemeriksaan alat</h1>

    <?php if ($pesanBerhasil !== ''): ?>
        <div class="si-notice success" role="status">
            <?= siEscape($pesanBerhasil) ?>
        </div>
    <?php endif; ?>

    <?php if ($pesanError !== ''): ?>
        <div class="si-notice error" role="alert">
            <?= siEscape($pesanError) ?>
        </div>
    <?php endif; ?>

    <?php if ($gagalMemuat): ?>
        <div class="si-notice error" role="alert">
            Data pemeriksaan belum dapat dimuat.
            Silakan muat ulang halaman.
        </div>
    <?php else: ?>
        <p class="si-summary">
            <?= $jumlahPesanan ?> pesanan
            ·
            <?= $jumlahUnitMenunggu ?> unit menunggu pemeriksaan
        </p>

        <section class="si-panel" aria-label="Antrean pemeriksaan alat">
            <div class="si-search">
                <label class="si-label" for="si-search">
                    Cari pemeriksaan
                </label>

                <input
                    class="si-input"
                    type="search"
                    id="si-search"
                    placeholder="Kode pesanan, nama penyewa, atau kode unit"
                    aria-controls="si-table"
                >
            </div>

            <div class="si-scroll">
                <table class="si-table" id="si-table">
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
                        $id = (int) $pesanan['id_reservasi'];
                        $daftarUnit = $unitPerPesanan[$id] ?? [];

                        $jumlahMenunggu = 0;
                        $jumlahDiperiksa = 0;
                        $jumlahDapatDiisi = 0;
                        $kodeUnitPencarian = [];

                        foreach ($daftarUnit as $unit) {
                            $kodeUnitPencarian[] = $unit['kode_unit'];

                            if ($unit['hasil_pemeriksaan'] === null) {
                                $jumlahMenunggu++;

                                if (
                                    $unit['status_fisik'] === 'menunggu_pemeriksaan'
                                    && $unit['dilepas_pada'] === null
                                ) {
                                    $jumlahDapatDiisi++;
                                }
                            } else {
                                $jumlahDiperiksa++;
                            }
                        }
                        ?>

                        <tr
                            data-pesanan
                            data-pencarian="<?= siEscape(
                                $pesanan['kode_booking']
                                . ' ' . $pesanan['nama_kontak']
                                . ' ' . implode(' ', $kodeUnitPencarian)
                            ) ?>"
                        >
                            <td>
                                <strong><?= siEscape(
                                    $pesanan['kode_booking']
                                ) ?></strong>
                            </td>

                            <td><?= siEscape(
                                $pesanan['nama_kontak']
                            ) ?></td>

                            <td><?= $jumlahMenunggu ?> unit</td>

                            <td>
                                <?= $jumlahDiperiksa ?>
                                / <?= count($daftarUnit) ?>
                                unit diterima sudah diperiksa

                                <?php if (
                                    (int) $pesanan['jumlah_belum_kembali'] > 0
                                ): ?>
                                    <span class="si-small">
                                        <?= (int) $pesanan['jumlah_belum_kembali'] ?>
                                        unit lainnya belum kembali
                                    </span>
                                <?php endif; ?>
                            </td>

                            <td>
                                <button
                                    type="button"
                                    class="si-button primary"
                                    data-detail
                                    aria-expanded="false"
                                    aria-controls="si-detail-<?= $id ?>"
                                >Periksa alat</button>
                            </td>
                        </tr>

                        <tr
                            class="si-detail"
                            id="si-detail-<?= $id ?>"
                            hidden
                        >
                            <td colspan="5">
                                <h2>
                                    Pemeriksaan
                                    <?= siEscape($pesanan['kode_booking']) ?>
                                </h2>

                                <span class="si-small">
                                    <?= siEscape($pesanan['nama_kontak']) ?>
                                    ·
                                    <?= siEscape($pesanan['telepon_kontak']) ?>
                                </span>

                                <div class="si-notice">
                                    Pilih hasil hanya untuk unit yang sudah diperiksa.
                                    Biarkan pilihan kosong jika pemeriksaan belum dilakukan.
                                    Hasil rusak wajib disertai catatan kerusakan.
                                </div>

                                <form
                                    action="proses_periksa.php"
                                    method="post"
                                    data-inspection-form
                                    data-kode="<?= siEscape(
                                        $pesanan['kode_booking']
                                    ) ?>"
                                >
                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= siEscape(
                                            $_SESSION['csrf_pemeriksaan']
                                        ) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="kode_booking"
                                        value="<?= siEscape(
                                            $pesanan['kode_booking']
                                        ) ?>"
                                    >

                                    <?php foreach ($daftarUnit as $unit): ?>
                                        <?php
                                        $idDetail = (int) $unit['id_detail_kembali'];

                                        $sudahDiperiksa =
                                            $unit['hasil_pemeriksaan'] !== null;

                                        $bolehIsi =
                                            !$sudahDiperiksa
                                            && $unit['status_fisik'] === 'menunggu_pemeriksaan'
                                            && $unit['dilepas_pada'] === null;
                                        ?>

                                        <section
                                            class="si-unit"
                                            <?= $bolehIsi ? 'data-unit-form' : '' ?>
                                        >
                                            <h3>
                                                <?= siEscape($unit['kode_unit']) ?>
                                                ·
                                                <?= siEscape($unit['nama_alat']) ?>
                                            </h3>

                                            <span class="si-small">
                                                Diterima:
                                                <?= siEscape(siTanggal(
                                                    $unit['diterima_pada']
                                                )) ?>
                                                ·
                                                <?= siEscape(
                                                    $unit['nama_penerima']
                                                    ?? 'Nama petugas tidak tersedia'
                                                ) ?>
                                            </span>

                                            <?php if ($sudahDiperiksa): ?>
                                                <span class="si-badge <?= $unit['hasil_pemeriksaan'] === 'rusak'
                                                    ? 'rusak'
                                                    : '' ?>">
                                                    <?= siEscape(
                                                        $labelHasil[
                                                            $unit['hasil_pemeriksaan']
                                                        ] ?? $unit['hasil_pemeriksaan']
                                                    ) ?>
                                                </span>

                                                <span class="si-small">
                                                    Diperiksa:
                                                    <?= siEscape(siTanggal(
                                                        $unit['diperiksa_pada']
                                                    )) ?>
                                                    ·
                                                    <?= siEscape(
                                                        $unit['nama_pemeriksa']
                                                        ?? 'Nama petugas tidak tersedia'
                                                    ) ?>
                                                </span>

                                            <?php elseif ($bolehIsi): ?>
                                                <?php if (
                                                    $unit['dinonaktifkan_pada'] !== null
                                                ): ?>
                                                    <span class="si-small">
                                                        Unit sudah dinonaktifkan.
                                                        Hasil layak tidak otomatis
                                                        mengaktifkan unit.
                                                    </span>
                                                <?php endif; ?>

                                                <div class="si-unit-grid">
                                                    <div>
                                                        <label
                                                            class="si-label"
                                                            for="si-result-<?= $idDetail ?>"
                                                        >Hasil pemeriksaan</label>

                                                        <select
                                                            class="si-select"
                                                            id="si-result-<?= $idDetail ?>"
                                                            name="unit[<?= $idDetail ?>][hasil]"
                                                            data-result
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
                                                            class="si-label"
                                                            for="si-note-<?= $idDetail ?>"
                                                        >Catatan pemeriksaan</label>

                                                        <textarea
                                                            class="si-textarea"
                                                            id="si-note-<?= $idDetail ?>"
                                                            name="unit[<?= $idDetail ?>][catatan]"
                                                            maxlength="1000"
                                                            placeholder="Wajib menjelaskan kerusakan jika memilih Rusak"
                                                            data-note
                                                        ></textarea>
                                                    </div>
                                                </div>

                                            <?php else: ?>
                                                <div class="si-notice error">
                                                    Kondisi atau alokasi unit
                                                    tidak sesuai untuk pemeriksaan.
                                                    Minta admin memeriksa data unit.
                                                </div>
                                            <?php endif; ?>

                                            <?php if (
                                                trim((string) $unit['catatan']) !== ''
                                            ): ?>
                                                <details class="si-history">
                                                    <summary>Catatan sebelumnya</summary>
                                                    <div><?= siEscape(
                                                        $unit['catatan']
                                                    ) ?></div>
                                                </details>
                                            <?php endif; ?>
                                        </section>
                                    <?php endforeach; ?>

                                    <?php if ($jumlahDapatDiisi > 0): ?>
                                        <div class="si-submit">
                                            <p data-progress aria-live="polite">
                                                Belum ada hasil pemeriksaan dipilih.
                                            </p>

                                            <button
                                                type="submit"
                                                class="si-button primary"
                                                data-submit
                                                disabled
                                            >Simpan pemeriksaan</button>
                                        </div>
                                    <?php endif; ?>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if ($jumlahPesanan === 0): ?>
                        <tr>
                            <td colspan="5" class="si-empty">
                                Belum ada unit yang menunggu pemeriksaan.
                                Unit akan muncul setelah diterima melalui
                                menu Pengembalian alat.
                            </td>
                        </tr>
                    <?php else: ?>
                        <tr id="si-empty-search" hidden>
                            <td colspan="5" class="si-empty">
                                Tidak ada pesanan atau unit yang sesuai
                                dengan pencarian.
                            </td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>
</main>

<?php require $root . '/includes/staff/footer.php'; ?>

<script>
(() => {
    const pencarian = document.getElementById('si-search');
    const kosong = document.getElementById('si-empty-search');
    const barisPesanan = [
        ...document.querySelectorAll('[data-pesanan]')
    ];

    const normalisasi = (teks) => teks
        .normalize('NFKC')
        .toLocaleLowerCase('id-ID')
        .trim();

    const tutupDetail = (baris) => {
        const tombol = baris.querySelector('[data-detail]');

        if (!tombol) return;

        const detail = document.getElementById(
            tombol.getAttribute('aria-controls')
        );

        if (!detail) return;

        detail.hidden = true;
        tombol.setAttribute('aria-expanded', 'false');
        tombol.textContent = 'Periksa alat';
    };

    const cariPesanan = () => {
        if (!pencarian) return;

        const kataKunci = normalisasi(pencarian.value);
        let jumlahCocok = 0;

        for (const baris of barisPesanan) {
            const cocok = normalisasi(
                baris.dataset.pencarian || ''
            ).includes(kataKunci);

            baris.hidden = !cocok;

            if (cocok) {
                jumlahCocok++;
            } else {
                tutupDetail(baris);
            }
        }

        if (kosong) {
            kosong.hidden = jumlahCocok > 0;
        }
    };

    pencarian?.addEventListener('input', cariPesanan);

    for (const baris of barisPesanan) {
        const tombol = baris.querySelector('[data-detail]');

        tombol?.addEventListener('click', () => {
            const detail = document.getElementById(
                tombol.getAttribute('aria-controls')
            );

            if (!detail) return;

            const buka =
                tombol.getAttribute('aria-expanded') !== 'true';

            detail.hidden = !buka;
            tombol.setAttribute('aria-expanded', String(buka));
            tombol.textContent = buka
                ? 'Tutup pemeriksaan'
                : 'Periksa alat';
        });
    }

    for (const form of document.querySelectorAll('[data-inspection-form]')) {
        const tombolSimpan = form.querySelector('[data-submit]');
        const progres = form.querySelector('[data-progress]');
        const unitForm = [
            ...form.querySelectorAll('[data-unit-form]')
        ];

        if (!tombolSimpan) continue;

        const perbaruiForm = () => {
            let layak = 0;
            let rusak = 0;

            for (const unit of unitForm) {
                const hasil = unit.querySelector('[data-result]');
                const catatan = unit.querySelector('[data-note]');

                catatan.required = hasil.value === 'rusak';

                let pesanValidasi = '';

                if (hasil.value === '' && catatan.value.trim() !== '') {
                    pesanValidasi =
                        'Pilih hasil pemeriksaan untuk unit yang diberi catatan.';
                } else if (
                    hasil.value === 'rusak'
                    && catatan.value.trim() === ''
                ) {
                    pesanValidasi =
                        'Jelaskan kerusakan unit pada catatan.';
                }

                catatan.setCustomValidity(pesanValidasi);

                if (hasil.value === 'layak') layak++;
                if (hasil.value === 'rusak') rusak++;
            }

            if (form.dataset.sending !== 'true') {
                tombolSimpan.disabled = layak + rusak === 0;
            }

            if (progres) {
                progres.textContent = layak + rusak === 0
                    ? 'Belum ada hasil pemeriksaan dipilih.'
                    : `${layak} unit layak dan ${rusak} unit rusak akan disimpan.`;
            }

            return { layak, rusak };
        };

        form.addEventListener('change', perbaruiForm);
        form.addEventListener('input', perbaruiForm);

        form.addEventListener('submit', (event) => {
            if (form.dataset.sending === 'true') {
                event.preventDefault();
                return;
            }

            const { layak, rusak } = perbaruiForm();

            if (layak + rusak === 0 || !form.reportValidity()) {
                event.preventDefault();
                return;
            }

            const pesan =
                `Simpan pemeriksaan pesanan ${form.dataset.kode}?\n\n`
                + `${layak} unit layak dan ${rusak} unit rusak.\n`
                + 'Pastikan hasil sesuai kondisi fisik alat.';

            if (!window.confirm(pesan)) {
                event.preventDefault();
                return;
            }

            form.dataset.sending = 'true';
            tombolSimpan.disabled = true;
            tombolSimpan.textContent = 'Menyimpan…';
        });

        perbaruiForm();
    }

    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            window.location.reload();
        }
    });

    cariPesanan();
})();
</script>
</body>
</html>