<?php
declare(strict_types=1);

require_once __DIR__ . '/_fungsi.php';

$token = $_SESSION['csrf_kerusakan'];
$berhasil = $_SESSION['kerusakan_berhasil'] ?? '';
$error = $_SESSION['kerusakan_error'] ?? '';

unset(
    $_SESSION['kerusakan_berhasil'],
    $_SESSION['kerusakan_error']
);

$sql = "
    SELECT
        g.*,
        r.kode_booking,
        r.nama_kontak,
        r.telepon_kontak,
        u.kode_unit,
        a.nama_alat,
        d.catatan AS catatan_unit,
        d.diperiksa_pada,
        d.hilang_dikonfirmasi_pada,
        verifikator.nama AS nama_verifikator
    FROM penggantian AS g
    INNER JOIN detail_pengembalian AS d
        ON d.id_detail_kembali = g.id_detail_kembali
    INNER JOIN reservasi AS r
        ON r.id_reservasi = d.id_reservasi
    INNER JOIN alokasi_unit AS au
        ON au.id_alokasi = d.id_alokasi
       AND au.id_reservasi = d.id_reservasi
    INNER JOIN unit_alat AS u
        ON u.id_unit = au.id_unit
    INNER JOIN alat AS a
        ON a.id_alat = u.id_alat
    LEFT JOIN pengguna AS verifikator
        ON verifikator.id_pengguna = g.diverifikasi_oleh
    ORDER BY g.id_penggantian DESC
";

$terbuka = [];
$selesai = [];

foreach ($koneksi->query($sql)->fetch_all(MYSQLI_ASSOC) as $kasus) {
    if ($kasus['status_penggantian'] === 'selesai') {
        $selesai[] = $kasus;
    } else {
        $terbuka[] = $kasus;
    }
}

$sqlBelumKembali = "
    SELECT
        d.id_detail_kembali,
        d.catatan,
        r.kode_booking,
        r.nama_kontak,
        r.telepon_kontak,
        r.batas_kembali,
        u.kode_unit,
        a.nama_alat
    FROM detail_pengembalian AS d
    INNER JOIN pengembalian AS p
        ON p.id_pengembalian = d.id_pengembalian
       AND p.id_reservasi = d.id_reservasi
    INNER JOIN reservasi AS r
        ON r.id_reservasi = d.id_reservasi
    INNER JOIN alokasi_unit AS au
        ON au.id_alokasi = d.id_alokasi
       AND au.id_reservasi = d.id_reservasi
    INNER JOIN unit_alat AS u
        ON u.id_unit = au.id_unit
    INNER JOIN alat AS a
        ON a.id_alat = u.id_alat
    WHERE d.status_penerimaan = 'belum_kembali'
      AND p.status_pengembalian = 'terbuka'
      AND r.status_reservasi = 'pengembalian'
      AND au.dilepas_pada IS NULL
    ORDER BY r.batas_kembali, r.id_reservasi, u.kode_unit
";

$belumKembali = $koneksi->query($sqlBelumKembali)->fetch_all(MYSQLI_ASSOC);

$labelBentuk = [
    'perbaikan' => 'Perbaikan',
    'uang' => 'Penggantian uang',
    'barang' => 'Penggantian barang',
];

$kelompok = [
    'terbuka' => [
        'judul' => 'Belum selesai',
        'data' => $terbuka,
    ],
    'riwayat' => [
        'judul' => 'Riwayat selesai',
        'data' => $selesai,
    ],
];
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Kerusakan &amp; Penggantian | CAMPORA</title>

    <style>
        * { box-sizing: border-box; }
        [hidden] { display: none !important; }

        body {
            margin: 0;
            background: #f5efe9;
            color: #172636;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .damage-layout { display: flex; min-height: 100vh; }

        .damage-content {
            flex: 1;
            min-width: 0;
            display: flex;
            flex-direction: column;
        }

        .damage-main {
            flex: 1;
            width: 100%;
            max-width: 1600px;
            margin: 0 auto;
            padding: clamp(32px, 5vw, 76px)
                     clamp(20px, 4vw, 64px) 88px;
        }

        .damage-main h1 {
            margin: 0;
            font-size: clamp(30px, 3.2vw, 48px);
            line-height: 1.15;
        }

        .damage-summary {
            margin: 12px 0 24px;
            color: #66564c;
            line-height: 1.6;
        }

        .damage-notice {
            padding: 16px 20px;
            margin-bottom: 18px;
            border-radius: 14px;
            line-height: 1.6;
        }

        .damage-notice.success { background: #e0efe7; color: #215a47; }
        .damage-notice.error { background: #f9e0e5; color: #a82240; }
        .damage-notice.info { background: #f7ead7; color: #785329; }

        .damage-tabs {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 20px;
        }

        .damage-button {
            padding: 10px 16px;
            border: 1px solid #ddbdcc;
            border-radius: 999px;
            background: #f2e4db;
            color: #90315f;
            font: inherit;
            font-size: .9rem;
            font-weight: 700;
            cursor: pointer;
        }

        .damage-button.primary,
        .damage-tabs [aria-selected="true"] {
            background: #ff7ba5;
            border-color: #ff7ba5;
            color: #172636;
        }

        .damage-button.danger {
            background: #b92035;
            border-color: #b92035;
            color: white;
        }

        .damage-button:disabled { opacity: .55; cursor: not-allowed; }

        .damage-panel {
            overflow: hidden;
            background: #fffaf5;
            border: 1px solid #e8cdbb;
            border-radius: 20px;
        }

        .damage-filters {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 18px;
            padding: 24px;
        }

        .damage-label {
            display: block;
            margin-bottom: 8px;
            font-weight: 700;
        }

        .damage-input,
        .damage-select,
        .damage-textarea {
            width: 100%;
            padding: 11px 14px;
            border: 1px solid #ceab97;
            border-radius: 12px;
            background: #fffdf9;
            color: #172636;
            font: inherit;
        }

        .damage-textarea { min-height: 100px; resize: vertical; }

        .damage-input:focus-visible,
        .damage-select:focus-visible,
        .damage-textarea:focus-visible,
        .damage-button:focus-visible {
            outline: 2px solid #90315f;
            outline-offset: 3px;
        }

        .damage-table-wrap { overflow-x: auto; }

        .damage-table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
        }

        .damage-table th,
        .damage-table td {
            padding: 16px;
            vertical-align: middle;
        }

        .damage-table th {
            background: #f2e6da;
            font-size: .92rem;
            white-space: nowrap;
        }

        .damage-table td { border-top: 1px solid #ead9cf; }

        .damage-muted {
            display: block;
            margin-top: 6px;
            color: #756156;
            font-size: .88rem;
            line-height: 1.6;
        }

        .damage-badge {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 999px;
            background: #f9e0e5;
            color: #a82240;
            font-size: .85rem;
            font-weight: 700;
        }

        .damage-badge.good { background: #e0efe7; color: #215a47; }
        .damage-detail { background: #fcf5ee; }
        .damage-detail h2 { margin: 4px 0 14px; font-size: 1.15rem; }

        .damage-note {
            padding: 14px 16px;
            margin: 14px 0;
            border: 1px solid #ead9cf;
            border-radius: 12px;
            background: #fffaf5;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
            line-height: 1.6;
        }

        .damage-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 18px;
            margin: 18px 0;
        }

        .damage-check {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            margin-top: 18px;
            line-height: 1.6;
        }

        .damage-check input {
            width: 18px;
            height: 18px;
            margin-top: 4px;
            flex: 0 0 auto;
            accent-color: #90315f;
        }

        .damage-actions {
            display: flex;
            flex-wrap: wrap;
            justify-content: flex-end;
            gap: 10px;
            margin-top: 20px;
        }

        .damage-empty {
            padding: 30px 20px !important;
            text-align: center;
            color: #66564c;
        }

        @media (max-width: 760px) {
            .damage-layout { flex-direction: column; }
            .damage-main { padding: 24px 14px 80px; }
            .damage-filters, .damage-grid { grid-template-columns: 1fr; }
            .damage-table th, .damage-table td { padding: 12px; }
        }
    </style>
</head>

<body>
<div class="campora-admin-layout damage-layout">
    <?php require $root . '/includes/admin/sidebar.php'; ?>

    <div class="damage-content">
        <main class="damage-main">
            <h1>Kerusakan &amp; penggantian</h1>

            <p class="damage-summary">
                <?= count($terbuka) ?> kasus belum selesai
                · <?= count($belumKembali) ?> unit belum kembali
                · <?= count($selesai) ?> kasus selesai
            </p>

            <?php if ($berhasil !== ''): ?>
                <div class="damage-notice success" role="status">
                    <?= kmEscape($berhasil) ?>
                </div>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
                <div class="damage-notice error" role="alert">
                    <?= kmEscape($error) ?>
                </div>
            <?php endif; ?>

            <div class="damage-tabs" role="tablist" aria-label="Penanganan alat">
                <button
                    class="damage-button"
                    type="button"
                    role="tab"
                    id="tab-terbuka"
                    data-tab="terbuka"
                    aria-controls="panel-terbuka"
                    aria-selected="true"
                >
                    Belum selesai (<?= count($terbuka) ?>)
                </button>

                <button
                    class="damage-button"
                    type="button"
                    role="tab"
                    id="tab-hilang"
                    data-tab="hilang"
                    aria-controls="panel-hilang"
                    aria-selected="false"
                    tabindex="-1"
                >
                    Konfirmasi kehilangan (<?= count($belumKembali) ?>)
                </button>

                <button
                    class="damage-button"
                    type="button"
                    role="tab"
                    id="tab-riwayat"
                    data-tab="riwayat"
                    aria-controls="panel-riwayat"
                    aria-selected="false"
                    tabindex="-1"
                >
                    Riwayat selesai (<?= count($selesai) ?>)
                </button>
            </div>

            <section class="damage-panel">
                <div class="damage-filters">
                    <div>
                        <label class="damage-label" for="cari-kasus">
                            Cari data
                        </label>
                        <input
                            class="damage-input"
                            id="cari-kasus"
                            type="search"
                            placeholder="Kode pesanan, nama penyewa, atau kode unit"
                        >
                    </div>

                    <div id="filter-jenis">
                        <label class="damage-label" for="jenis-kasus">
                            Jenis masalah
                        </label>
                        <select class="damage-select" id="jenis-kasus">
                            <option value="">Semua masalah</option>
                            <option value="rusak">Rusak</option>
                            <option value="hilang">Hilang</option>
                        </select>
                    </div>
                </div>

                <?php foreach ($kelompok as $namaPanel => $kel): ?>
                    <div
                        id="panel-<?= kmEscape($namaPanel) ?>"
                        role="tabpanel"
                        aria-labelledby="tab-<?= kmEscape($namaPanel) ?>"
                        data-panel="<?= kmEscape($namaPanel) ?>"
                        <?= $namaPanel !== 'terbuka' ? 'hidden' : '' ?>
                    >
                        <div class="damage-table-wrap">
                            <table class="damage-table">
                                <thead>
                                    <tr>
                                        <th>Kode pesanan</th>
                                        <th>Penyewa</th>
                                        <th>Unit</th>
                                        <th>Masalah</th>
                                        <th>Penyelesaian</th>
                                        <th>Aksi</th>
                                    </tr>
                                </thead>

                                <tbody>
                                <?php foreach ($kel['data'] as $kasus): ?>
                                    <?php
                                    $id = (int) $kasus['id_penggantian'];
                                    $detailId = 'kasus-' . $id;
                                    $sudahSelesai =
                                        $kasus['status_penggantian'] === 'selesai';

                                    $teksCari =
                                        $kasus['kode_booking'] . ' ' .
                                        $kasus['nama_kontak'] . ' ' .
                                        $kasus['kode_unit'];

                                    $bentuk = $kasus['bentuk_penggantian'] ?? '';
                                    ?>

                                    <tr
                                        data-baris
                                        data-cari="<?= kmEscape($teksCari) ?>"
                                        data-jenis="<?= kmEscape($kasus['jenis_masalah']) ?>"
                                        data-detail="<?= kmEscape($detailId) ?>"
                                    >
                                        <td>
                                            <strong><?= kmEscape($kasus['kode_booking']) ?></strong>
                                        </td>
                                        <td><?= kmEscape($kasus['nama_kontak']) ?></td>
                                        <td>
                                            <strong><?= kmEscape($kasus['kode_unit']) ?></strong>
                                            <span class="damage-muted">
                                                <?= kmEscape($kasus['nama_alat']) ?>
                                            </span>
                                        </td>
                                        <td>
                                            <span class="damage-badge">
                                                <?= kmEscape(ucfirst($kasus['jenis_masalah'])) ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?= kmEscape($labelBentuk[$bentuk] ?? 'Belum ditentukan') ?>
                                            <span class="damage-muted">
                                                <?= kmRupiah($kasus['nominal']) ?>
                                            </span>
                                        </td>
                                        <td>
                                            <button
                                                type="button"
                                                class="damage-button"
                                                data-toggle="<?= kmEscape($detailId) ?>"
                                                aria-expanded="false"
                                                aria-controls="<?= kmEscape($detailId) ?>"
                                            >
                                                <?= $sudahSelesai ? 'Detail' : 'Kelola' ?>
                                            </button>
                                        </td>
                                    </tr>

                                    <tr id="<?= kmEscape($detailId) ?>" hidden>
                                        <td colspan="6" class="damage-detail">
                                            <h2>
                                                <?= kmEscape($kasus['kode_unit']) ?>
                                                · <?= kmEscape($kasus['nama_alat']) ?>
                                            </h2>

                                            <p>
                                                Kontak penyewa:
                                                <?= kmEscape($kasus['telepon_kontak']) ?>
                                            </p>

                                            <strong>Catatan unit</strong>
                                            <div class="damage-note"><?= kmEscape($kasus['catatan_unit'] ?: 'Belum ada catatan.') ?></div>

                                            <?php if ($sudahSelesai): ?>
                                                <span class="damage-badge good">
                                                    Selesai
                                                </span>

                                                <p>
                                                    Diverifikasi oleh
                                                    <strong><?= kmEscape($kasus['nama_verifikator'] ?? '—') ?></strong>
                                                    pada
                                                    <?= kmEscape(kmTanggal($kasus['diselesaikan_pada'])) ?>.
                                                </p>

                                                <strong>Catatan penyelesaian</strong>
                                                <div class="damage-note"><?= kmEscape($kasus['catatan_admin'] ?: '—') ?></div>
                                            <?php else: ?>
                                                <form
                                                    action="proses_penggantian.php"
                                                    method="post"
                                                    data-form-kasus
                                                >
                                                    <input
                                                        type="hidden"
                                                        name="csrf_token"
                                                        value="<?= kmEscape($token) ?>"
                                                    >
                                                    <input
                                                        type="hidden"
                                                        name="id_penggantian"
                                                        value="<?= $id ?>"
                                                    >

                                                    <div class="damage-grid">
                                                        <div>
                                                            <label
                                                                class="damage-label"
                                                                for="bentuk-<?= $id ?>"
                                                            >
                                                                Bentuk penyelesaian
                                                            </label>

                                                            <select
                                                                class="damage-select"
                                                                id="bentuk-<?= $id ?>"
                                                                name="bentuk_penggantian"
                                                                data-bentuk
                                                                required
                                                            >
                                                                <option value="">Pilih penyelesaian</option>

                                                                <?php if ($kasus['jenis_masalah'] === 'rusak'): ?>
                                                                    <option
                                                                        value="perbaikan"
                                                                        <?= $bentuk === 'perbaikan' ? 'selected' : '' ?>
                                                                    >
                                                                        Perbaikan
                                                                    </option>
                                                                <?php endif; ?>

                                                                <option
                                                                    value="uang"
                                                                    <?= $bentuk === 'uang' ? 'selected' : '' ?>
                                                                >
                                                                    Penggantian uang
                                                                </option>

                                                                <option
                                                                    value="barang"
                                                                    <?= $bentuk === 'barang' ? 'selected' : '' ?>
                                                                >
                                                                    Penggantian barang
                                                                </option>
                                                            </select>
                                                        </div>

                                                        <div>
                                                            <label
                                                                class="damage-label"
                                                                for="nominal-<?= $id ?>"
                                                            >
                                                                Nominal / biaya (Rp)
                                                            </label>

                                                            <input
                                                                class="damage-input"
                                                                id="nominal-<?= $id ?>"
                                                                name="nominal"
                                                                type="number"
                                                                min="0"
                                                                max="99999999999999"
                                                                step="1"
                                                                value="<?= kmEscape($kasus['nominal'] ?? '') ?>"
                                                                data-nominal
                                                            >

                                                            <span class="damage-muted">
                                                                Untuk perbaikan boleh diisi 0.
                                                                Penggantian barang tidak memakai nominal.
                                                            </span>
                                                        </div>
                                                    </div>

                                                    <label
                                                        class="damage-label"
                                                        for="catatan-kasus-<?= $id ?>"
                                                    >
                                                        Catatan penanganan
                                                    </label>

                                                    <textarea
                                                        class="damage-textarea"
                                                        id="catatan-kasus-<?= $id ?>"
                                                        name="catatan"
                                                        maxlength="1000"
                                                        required
                                                        placeholder="Tuliskan kesepakatan atau hasil penanganan. Untuk barang pengganti, sertakan kode unit baru."
                                                    ><?= kmEscape($kasus['catatan_admin'] ?? '') ?></textarea>

                                                    <label class="damage-check">
                                                        <input
                                                            type="checkbox"
                                                            name="verifikasi"
                                                            value="1"
                                                            data-verifikasi
                                                        >
                                                        <span data-teks-verifikasi>
                                                            Saya sudah memverifikasi penyelesaian kasus ini.
                                                        </span>
                                                    </label>

                                                    <span class="damage-muted">
                                                        Centang verifikasi hanya jika akan menandai kasus selesai.
                                                    </span>

                                                    <div class="damage-actions">
                                                        <button
                                                            class="damage-button"
                                                            type="submit"
                                                            name="aksi"
                                                            value="simpan"
                                                        >
                                                            Simpan penanganan
                                                        </button>

                                                        <button
                                                            class="damage-button primary"
                                                            type="submit"
                                                            name="aksi"
                                                            value="selesai"
                                                        >
                                                            Tandai selesai
                                                        </button>
                                                    </div>
                                                </form>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>

                                    <tr data-kosong <?= $kel['data'] !== [] ? 'hidden' : '' ?>>
                                        <td colspan="6" class="damage-empty">
                                            Tidak ada kasus yang sesuai pada tab ini.
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                <?php endforeach; ?>

                <div
                    id="panel-hilang"
                    role="tabpanel"
                    aria-labelledby="tab-hilang"
                    data-panel="hilang"
                    hidden
                >
                    <div class="damage-notice info" style="margin: 0 24px 20px;">
                        Daftar ini berisi unit yang belum kembali pada
                        pengembalian yang sudah dibuka.
                        Konfirmasikan kehilangan setelah mendapat kejelasan
                        dari penyewa.
                    </div>

                    <div class="damage-table-wrap">
                        <table class="damage-table">
                            <thead>
                                <tr>
                                    <th>Kode pesanan</th>
                                    <th>Penyewa</th>
                                    <th>Unit</th>
                                    <th>Batas pengembalian</th>
                                    <th>Aksi</th>
                                </tr>
                            </thead>

                            <tbody>
                            <?php foreach ($belumKembali as $unit): ?>
                                <?php
                                $id = (int) $unit['id_detail_kembali'];
                                $detailId = 'hilang-' . $id;

                                $teksCari =
                                    $unit['kode_booking'] . ' ' .
                                    $unit['nama_kontak'] . ' ' .
                                    $unit['kode_unit'];
                                ?>

                                <tr
                                    data-baris
                                    data-cari="<?= kmEscape($teksCari) ?>"
                                    data-jenis=""
                                    data-detail="<?= kmEscape($detailId) ?>"
                                >
                                    <td>
                                        <strong><?= kmEscape($unit['kode_booking']) ?></strong>
                                    </td>
                                    <td><?= kmEscape($unit['nama_kontak']) ?></td>
                                    <td>
                                        <strong><?= kmEscape($unit['kode_unit']) ?></strong>
                                        <span class="damage-muted">
                                            <?= kmEscape($unit['nama_alat']) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?= kmEscape(kmTanggal($unit['batas_kembali'])) ?>
                                    </td>
                                    <td>
                                        <button
                                            type="button"
                                            class="damage-button"
                                            data-toggle="<?= kmEscape($detailId) ?>"
                                            aria-expanded="false"
                                            aria-controls="<?= kmEscape($detailId) ?>"
                                        >
                                            Tinjau unit
                                        </button>
                                    </td>
                                </tr>

                                <tr id="<?= kmEscape($detailId) ?>" hidden>
                                    <td colspan="5" class="damage-detail">
                                        <h2>
                                            Konfirmasi kehilangan
                                            <?= kmEscape($unit['kode_unit']) ?>
                                        </h2>

                                        <p>
                                            Pesanan <?= kmEscape($unit['kode_booking']) ?>
                                            · <?= kmEscape($unit['nama_kontak']) ?>
                                            · <?= kmEscape($unit['telepon_kontak']) ?>
                                        </p>

                                        <?php if (!empty($unit['catatan'])): ?>
                                            <div class="damage-note"><?= kmEscape($unit['catatan']) ?></div>
                                        <?php endif; ?>

                                        <form
                                            action="proses_hilang.php"
                                            method="post"
                                            data-form-hilang
                                            data-kode="<?= kmEscape($unit['kode_unit']) ?>"
                                        >
                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= kmEscape($token) ?>"
                                            >
                                            <input
                                                type="hidden"
                                                name="id_detail_kembali"
                                                value="<?= $id ?>"
                                            >

                                            <label
                                                class="damage-label"
                                                for="alasan-hilang-<?= $id ?>"
                                            >
                                                Keterangan kehilangan
                                            </label>

                                            <textarea
                                                class="damage-textarea"
                                                id="alasan-hilang-<?= $id ?>"
                                                name="alasan"
                                                maxlength="1000"
                                                required
                                                placeholder="Jelaskan hasil konfirmasi dengan penyewa."
                                            ></textarea>

                                            <label class="damage-check">
                                                <input
                                                    type="checkbox"
                                                    name="konfirmasi"
                                                    value="1"
                                                    required
                                                >
                                                <span>
                                                    Saya sudah mengonfirmasi kehilangan
                                                    unit ini dengan penyewa.
                                                </span>
                                            </label>

                                            <div class="damage-actions">
                                                <button
                                                    type="submit"
                                                    class="damage-button danger"
                                                >
                                                    Konfirmasi hilang
                                                </button>
                                            </div>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>

                                <tr data-kosong <?= $belumKembali !== [] ? 'hidden' : '' ?>>
                                    <td colspan="5" class="damage-empty">
                                        Tidak ada unit belum kembali yang sesuai.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>
        </main>

        <?php require $root . '/includes/admin/footer.php'; ?>
    </div>
</div>

<script>
(() => {
    const tabs = [...document.querySelectorAll('[data-tab]')];
    const panels = document.querySelectorAll('[data-panel]');
    const cari = document.getElementById('cari-kasus');
    const jenis = document.getElementById('jenis-kasus');
    const filterJenis = document.getElementById('filter-jenis');
    let tabAktif = 'terbuka';

    function saring() {
        const kata = cari.value.trim().toLocaleLowerCase('id');

        panels.forEach(panel => {
            let jumlah = 0;

            panel.querySelectorAll('[data-baris]').forEach(baris => {
                const cocokKata = baris.dataset.cari
                    .toLocaleLowerCase('id')
                    .includes(kata);

                const cocokJenis = panel.dataset.panel === 'hilang'
                    || jenis.value === ''
                    || baris.dataset.jenis === jenis.value;

                const tampil = cocokKata && cocokJenis;
                baris.hidden = !tampil;

                const tombol = baris.querySelector('[data-toggle]');
                const detail = document.getElementById(baris.dataset.detail);

                detail.hidden = !tampil
                    || tombol.getAttribute('aria-expanded') !== 'true';

                if (tampil) jumlah++;
            });

            panel.querySelector('[data-kosong]').hidden = jumlah > 0;
        });
    }

    function bukaTab(nama) {
        tabAktif = nama;

        tabs.forEach(tab => {
            const aktif = tab.dataset.tab === nama;
            tab.setAttribute('aria-selected', aktif ? 'true' : 'false');
            tab.tabIndex = aktif ? 0 : -1;
        });

        panels.forEach(panel => {
            panel.hidden = panel.dataset.panel !== nama;
        });

        filterJenis.hidden = tabAktif === 'hilang';
        saring();
    }

    tabs.forEach((tab, indeks) => {
        tab.addEventListener('click', () => bukaTab(tab.dataset.tab));

        tab.addEventListener('keydown', event => {
            let tujuan = indeks;

            if (event.key === 'ArrowRight') tujuan = (indeks + 1) % tabs.length;
            else if (event.key === 'ArrowLeft') {
                tujuan = (indeks - 1 + tabs.length) % tabs.length;
            } else if (event.key === 'Home') tujuan = 0;
            else if (event.key === 'End') tujuan = tabs.length - 1;
            else return;

            event.preventDefault();
            bukaTab(tabs[tujuan].dataset.tab);
            tabs[tujuan].focus();
        });
    });

    cari.addEventListener('input', saring);
    jenis.addEventListener('change', saring);

    document.querySelectorAll('[data-toggle]').forEach(tombol => {
        tombol.dataset.labelAwal = tombol.textContent.trim();

        tombol.addEventListener('click', () => {
            const terbuka = tombol.getAttribute('aria-expanded') === 'true';
            const detail = document.getElementById(tombol.dataset.toggle);

            tombol.setAttribute('aria-expanded', terbuka ? 'false' : 'true');
            tombol.textContent = terbuka ? tombol.dataset.labelAwal : 'Tutup';
            detail.hidden = terbuka;
        });
    });

    document.querySelectorAll('[data-form-kasus]').forEach(form => {
        const bentuk = form.querySelector('[data-bentuk]');
        const nominal = form.querySelector('[data-nominal]');
        const verifikasi = form.querySelector('[data-verifikasi]');
        const teks = form.querySelector('[data-teks-verifikasi]');

        function sesuaikan() {
            nominal.disabled = bentuk.value === 'barang';
            nominal.required = bentuk.value === 'uang';
            nominal.min = bentuk.value === 'uang' ? '1' : '0';

            const pesan = {
                perbaikan:
                    'Perbaikan sudah selesai dan unit telah diperiksa layak. ' +
                    'Unit akan diaktifkan kembali.',
                uang:
                    'Uang penggantian sesuai nominal sudah diterima dan diverifikasi.',
                barang:
                    'Barang pengganti sudah diterima dan dicatat sebagai unit baru. ' +
                    'Kode unit barunya sudah ditulis pada catatan.'
            };

            teks.textContent = pesan[bentuk.value]
                || 'Saya sudah memverifikasi penyelesaian kasus ini.';
        }

        bentuk.addEventListener('change', () => {
            verifikasi.checked = false;
            sesuaikan();
        });

        sesuaikan();

        form.addEventListener('submit', event => {
            const aksi = event.submitter?.value || 'simpan';

            if (aksi === 'selesai') {
                if (!verifikasi.checked) {
                    event.preventDefault();
                    alert('Centang verifikasi setelah penyelesaian benar-benar dipenuhi.');
                    verifikasi.focus();
                    return;
                }

                if (!confirm('Tandai kasus ini selesai berdasarkan hasil verifikasi?')) {
                    event.preventDefault();
                    return;
                }
            }
        });
    });

    document.querySelectorAll('[data-form-hilang]').forEach(form => {
        form.addEventListener('submit', event => {
            if (!confirm(
                `Konfirmasi unit ${form.dataset.kode} sebagai hilang? ` +
                'Unit akan dinonaktifkan dan kasus kehilangan akan dibuat.'
            )) {
                event.preventDefault();
            }
        });
    });

    saring();
})();
</script>
</body>
</html>