<?php
declare(strict_types=1);

require_once __DIR__ . '/_fungsi.php';

$halaman = $_GET['halaman'] ?? 'daftar';

if (
    !is_string($halaman)
    || !in_array($halaman, ['daftar', 'tambah', 'edit', 'password'], true)
) {
    $halaman = 'daftar';
}

$idAdmin = (int) $adminAkun['id_pengguna'];

$id = filter_var(
    $_GET['id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

$akun = null;
$daftar = [];
$error = '';
$totalAktif = 0;
$totalNonaktif = 0;
$jumlahAdminAktif = 0;

try {
    if (in_array($halaman, ['edit', 'password'], true)) {
        if (!$id) {
            $error = 'Akun tidak ditemukan.';
            http_response_code(404);
        } else {
            $stmt = akQuery(
                $koneksi,
                "
                    SELECT
                        id_pengguna, nama, email, no_telepon,
                        role, aktif, dibuat_pada
                    FROM pengguna
                    WHERE id_pengguna = ?
                ",
                'i',
                [(int) $id]
            );

            $akun = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$akun) {
                $error = 'Akun tidak ditemukan.';
                http_response_code(404);
            }
        }
    } elseif ($halaman === 'daftar') {
        $hasil = $koneksi->query("
            SELECT
                id_pengguna, nama, email, no_telepon,
                role, aktif, dibuat_pada
            FROM pengguna
            ORDER BY id_pengguna DESC
        ");

        $daftar = $hasil->fetch_all(MYSQLI_ASSOC);
        $hasil->free();

        foreach ($daftar as $baris) {
            if ((int) $baris['aktif'] === 1) {
                $totalAktif++;

                if ($baris['role'] === 'admin') {
                    $jumlahAdminAktif++;
                }
            } else {
                $totalNonaktif++;
            }
        }
    }
} catch (Throwable $e) {
    error_log('CAMPORA daftar akun: ' . $e->getMessage());
    http_response_code(500);
    $error = 'Data akun belum dapat dimuat. Silakan muat ulang halaman.';
}

$flash = $_SESSION['flash_akun'] ?? null;
unset($_SESSION['flash_akun']);

$akunSendiri = $akun
    && (int) $akun['id_pengguna'] === $idAdmin;

$form = [
    'nama' => $akun['nama'] ?? '',
    'email' => $akun['email'] ?? '',
    'no_telepon' => $akun['no_telepon'] ?? '',
    'role' => $akun['role'] ?? 'staff',
];

$inputLama = $_SESSION['input_akun'] ?? null;

if (
    in_array($halaman, ['tambah', 'edit'], true)
    && is_array($inputLama)
    && (int) ($inputLama['id'] ?? -1) === (int) ($akun['id_pengguna'] ?? 0)
) {
    foreach (array_keys($form) as $kolom) {
        if (isset($inputLama[$kolom]) && is_string($inputLama[$kolom])) {
            $form[$kolom] = $inputLama[$kolom];
        }
    }
}

unset($_SESSION['input_akun']);

if ($akunSendiri) {
    $form['role'] = 'admin';
}

$judulHalaman = match ($halaman) {
    'tambah' => 'Tambah akun',
    'edit' => 'Edit akun',
    'password' => $akunSendiri ? 'Ubah password' : 'Reset password',
    default => 'Manajemen akun',
};
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= akEscape($judulHalaman) ?> | CAMPORA</title>

    <style>
        body.campora-admin-layout {
            background: #f5efe9;
            color: #172636;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .ak-main,
        .ak-main * {
            box-sizing: border-box;
        }

        .ak-main [hidden] {
            display: none !important;
        }

        .ak-main {
            width: 100%;
            max-width: 1600px;
            margin: 0 auto;
            padding: clamp(24px, 4vw, 64px);
        }

        .ak-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 18px;
            margin-bottom: 26px;
        }

        .ak-header h1 {
            margin: 0;
            font-size: clamp(32px, 4vw, 48px);
            line-height: 1.15;
        }

        .ak-subtitle {
            margin: 12px 0 0;
            color: #66564c;
            line-height: 1.6;
        }

        .ak-back {
            display: inline-block;
            margin-bottom: 22px;
            color: #81264f;
            font-weight: 700;
        }

        .ak-panel {
            border: 1px solid #e8cdbb;
            border-radius: 20px;
            background: #fffaf5;
            overflow: hidden;
        }

        .ak-filter {
            display: grid;
            grid-template-columns: minmax(0, 2fr) 1fr 1fr;
            gap: 18px;
            padding: 24px;
        }

        .ak-label {
            display: block;
            margin-bottom: 8px;
            font-weight: 700;
        }

        .ak-input {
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

        .ak-input:disabled {
            background: #eee7df;
            color: #66564c;
        }

        .ak-main :focus-visible {
            outline: 2px solid #90315f;
            outline-offset: 3px;
        }

        .ak-btn {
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
            font-size: .88rem;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            white-space: nowrap;
        }

        .ak-btn.utama {
            background: #ff84aa;
            border-color: #ff84aa;
            color: #172636;
        }

        .ak-btn.hijau {
            background: #e2efe7;
            border-color: #aacdbb;
            color: #245744;
        }

        .ak-btn.merah {
            background: #fff0f2;
            border-color: #e3a9b7;
            color: #a42449;
        }

        .ak-btn:hover {
            filter: brightness(.97);
        }

        .ak-btn:disabled {
            opacity: .5;
            cursor: not-allowed;
        }

        .ak-actions {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
        }

        .ak-actions form {
            margin: 0;
        }

        .ak-scroll {
            overflow-x: auto;
        }

        .ak-table {
            width: 100%;
            min-width: 1000px;
            border-collapse: collapse;
            text-align: left;
        }

        .ak-table th,
        .ak-table td {
            padding: 16px;
            vertical-align: middle;
        }

        .ak-table th {
            background: #f2e6da;
            font-size: .92rem;
        }

        .ak-table td {
            border-top: 1px solid #ead9cf;
        }

        .ak-muted {
            display: block;
            margin-top: 5px;
            color: #756458;
            font-size: .83rem;
            line-height: 1.5;
        }

        .ak-badge {
            display: inline-block;
            padding: 5px 11px;
            border-radius: 999px;
            background: #eee4dc;
            color: #675449;
            font-size: .83rem;
            font-weight: 700;
        }

        .ak-badge.aktif {
            background: #e2efe7;
            color: #245744;
        }

        .ak-badge.admin {
            background: #f4deea;
            color: #81264f;
        }

        .ak-badge.staff {
            background: #e0edf4;
            color: #315d76;
        }

        .ak-empty {
            padding: 30px !important;
            text-align: center;
            color: #66564c;
        }

        .ak-alert {
            padding: 15px 18px;
            margin-bottom: 20px;
            border-radius: 14px;
            line-height: 1.6;
        }

        .ak-alert.sukses {
            background: #e2efe7;
            color: #245744;
        }

        .ak-alert.error {
            background: #fbe2e6;
            color: #8c243a;
        }

        .ak-alert.info {
            background: #faecd8;
            color: #795626;
        }

        .ak-form {
            padding: 28px;
        }

        .ak-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 24px;
            margin-bottom: 24px;
        }

        .ak-field {
            margin-bottom: 24px;
        }

        .ak-help {
            margin: 8px 0 0;
            color: #756458;
            font-size: .86rem;
            line-height: 1.6;
        }

        .ak-check {
            display: flex;
            align-items: center;
            gap: 8px;
            margin: 0 0 24px;
            color: #66564c;
        }

        .ak-check input {
            accent-color: #81264f;
        }

        .ak-account-info {
            margin: 0 0 24px;
            padding: 18px;
            border-radius: 14px;
            background: #f6ece3;
            line-height: 1.7;
        }

        @media (max-width: 900px) {
            .ak-filter {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 760px) {
            .ak-main {
                padding: 24px 16px;
            }

            .ak-form,
            .ak-filter {
                padding: 18px;
            }

            .ak-grid {
                grid-template-columns: 1fr;
                gap: 20px;
            }
        }
    </style>
</head>

<body class="campora-admin-layout">
<?php require $root . '/includes/admin/sidebar.php'; ?>

<main class="ak-main">
    <?php if ($halaman !== 'daftar'): ?>
        <a class="ak-back" href="index.php">← Kembali ke daftar akun</a>
    <?php endif; ?>

    <header class="ak-header">
        <div>
            <h1><?= akEscape($judulHalaman) ?></h1>

            <?php if ($halaman === 'daftar' && $error === ''): ?>
                <p class="ak-subtitle">
                    <?= count($daftar) ?> akun ·
                    <?= $totalAktif ?> aktif ·
                    <?= $totalNonaktif ?> nonaktif
                </p>
            <?php endif; ?>
        </div>

        <?php if ($halaman === 'daftar'): ?>
            <a class="ak-btn utama" href="index.php?halaman=tambah">
                + Tambah akun
            </a>
        <?php endif; ?>
    </header>

    <?php if (is_array($flash)): ?>
        <div
            class="ak-alert <?= ($flash['jenis'] ?? '') === 'sukses'
                ? 'sukses'
                : 'error' ?>"
            role="status"
        >
            <?= akEscape($flash['pesan'] ?? '') ?>
        </div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="ak-alert error" role="alert">
            <?= akEscape($error) ?>
        </div>

    <?php elseif ($halaman === 'daftar'): ?>
        <section class="ak-panel" aria-label="Daftar akun">
            <div class="ak-filter">
                <div>
                    <label class="ak-label" for="cari-akun">Cari akun</label>
                    <input
                        class="ak-input"
                        type="search"
                        id="cari-akun"
                        placeholder="Nama atau email pengguna"
                    >
                </div>

                <div>
                    <label class="ak-label" for="filter-peran">Peran</label>
                    <select class="ak-input" id="filter-peran">
                        <option value="">Semua peran</option>
                        <option value="admin">Admin</option>
                        <option value="staff">Staf</option>
                        <option value="user">Penyewa</option>
                    </select>
                </div>

                <div>
                    <label class="ak-label" for="filter-status">Status</label>
                    <select class="ak-input" id="filter-status">
                        <option value="">Semua status</option>
                        <option value="1">Aktif</option>
                        <option value="0">Nonaktif</option>
                    </select>
                </div>
            </div>

            <div class="ak-scroll">
                <table class="ak-table">
                    <thead>
                        <tr>
                            <th scope="col">Nama</th>
                            <th scope="col">Email</th>
                            <th scope="col">Nomor telepon</th>
                            <th scope="col">Peran</th>
                            <th scope="col">Status</th>
                            <th scope="col">Aksi</th>
                        </tr>
                    </thead>

                    <tbody>
                    <?php foreach ($daftar as $baris): ?>
                        <?php
                        $idAkun = (int) $baris['id_pengguna'];
                        $aktif = (int) $baris['aktif'] === 1;
                        $sendiri = $idAkun === $idAdmin;

                        $adminTerakhir = $aktif
                            && $baris['role'] === 'admin'
                            && $jumlahAdminAktif <= 1;

                        $blokStatus = $sendiri || $adminTerakhir;
                        ?>
                        <tr
                            data-akun
                            data-cari="<?= akEscape($baris['nama'] . ' ' . $baris['email']) ?>"
                            data-role="<?= akEscape($baris['role']) ?>"
                            data-aktif="<?= (int) $baris['aktif'] ?>"
                        >
                            <td>
                                <strong><?= akEscape($baris['nama']) ?></strong>

                                <?php if ($sendiri): ?>
                                    <span class="ak-muted">Akunmu</span>
                                <?php endif; ?>

                                <span class="ak-muted">
                                    Dibuat
                                    <?= akEscape(
                                        (new DateTimeImmutable($baris['dibuat_pada']))
                                            ->format('d/m/Y')
                                    ) ?>
                                </span>
                            </td>

                            <td><?= akEscape($baris['email']) ?></td>
                            <td><?= akEscape($baris['no_telepon'] ?: '—') ?></td>

                            <td>
                                <span class="ak-badge <?= akEscape($baris['role']) ?>">
                                    <?= akEscape(akPeran($baris['role'])) ?>
                                </span>
                            </td>

                            <td>
                                <span class="ak-badge <?= $aktif ? 'aktif' : '' ?>">
                                    <?= $aktif ? 'Aktif' : 'Nonaktif' ?>
                                </span>
                            </td>

                            <td>
                                <div class="ak-actions">
                                    <a
                                        class="ak-btn"
                                        href="index.php?halaman=edit&amp;id=<?= $idAkun ?>"
                                    >Edit</a>

                                    <a
                                        class="ak-btn"
                                        href="index.php?halaman=password&amp;id=<?= $idAkun ?>"
                                    >
                                        <?= $sendiri ? 'Ubah password' : 'Reset password' ?>
                                    </a>

                                    <form
                                        action="proses.php"
                                        method="post"
                                        data-konfirmasi="<?= $aktif
                                            ? 'Nonaktifkan akun ini?'
                                            : 'Aktifkan kembali akun ini?' ?>"
                                    >
                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= akEscape($_SESSION['csrf_akun']) ?>"
                                        >
                                        <input type="hidden" name="aksi" value="status">
                                        <input type="hidden" name="id" value="<?= $idAkun ?>">
                                        <input
                                            type="hidden"
                                            name="versi"
                                            value="<?= akEscape(akVersi($baris)) ?>"
                                        >
                                        <input
                                            type="hidden"
                                            name="aktif"
                                            value="<?= $aktif ? '0' : '1' ?>"
                                        >

                                        <button
                                            class="ak-btn <?= $aktif ? 'merah' : 'hijau' ?>"
                                            type="submit"
                                            <?= $blokStatus ? 'disabled' : '' ?>
                                        >
                                            <?= $aktif ? 'Nonaktifkan' : 'Aktifkan' ?>
                                        </button>
                                    </form>
                                </div>

                                <?php if ($sendiri): ?>
                                    <span class="ak-muted">
                                        Akun sendiri tidak dapat dinonaktifkan.
                                    </span>
                                <?php elseif ($adminTerakhir): ?>
                                    <span class="ak-muted">
                                        Admin aktif terakhir.
                                    </span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                        <tr id="akun-kosong" <?= $daftar ? 'hidden' : '' ?>>
                            <td colspan="6" class="ak-empty">
                                Tidak ada akun yang sesuai dengan pencarian.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <p class="ak-help" id="hasil-filter" aria-live="polite"></p>

    <?php elseif ($halaman === 'tambah' || $halaman === 'edit'): ?>
        <?php if ($akunSendiri): ?>
            <div class="ak-alert info">
                Kamu sedang mengedit akun sendiri. Peran akun tetap Admin.
            </div>
        <?php endif; ?>

        <section class="ak-panel">
            <form class="ak-form" action="proses.php" method="post">
                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= akEscape($_SESSION['csrf_akun']) ?>"
                >
                <input type="hidden" name="aksi" value="simpan">
                <input
                    type="hidden"
                    name="id"
                    value="<?= (int) ($akun['id_pengguna'] ?? 0) ?>"
                >
                <input
                    type="hidden"
                    name="versi"
                    value="<?= $akun ? akEscape(akVersi($akun)) : '' ?>"
                >

                <div class="ak-grid">
                    <div>
                        <label class="ak-label" for="nama">Nama</label>
                        <input
                            class="ak-input"
                            type="text"
                            id="nama"
                            name="nama"
                            value="<?= akEscape($form['nama']) ?>"
                            maxlength="100"
                            required
                        >
                    </div>

                    <div>
                        <label class="ak-label" for="email">Email</label>
                        <input
                            class="ak-input"
                            type="email"
                            id="email"
                            name="email"
                            value="<?= akEscape($form['email']) ?>"
                            maxlength="190"
                            autocomplete="off"
                            required
                        >
                        <p class="ak-help">
                            Email harus berbeda dari akun lain.
                        </p>
                    </div>

                    <div>
                        <label class="ak-label" for="telepon">Nomor telepon</label>
                        <input
                            class="ak-input"
                            type="tel"
                            id="telepon"
                            name="no_telepon"
                            value="<?= akEscape($form['no_telepon']) ?>"
                            maxlength="24"
                            placeholder="Contoh: 081234567890"
                        >
                        <p class="ak-help">Opsional. Maksimal 24 karakter.</p>
                    </div>

                    <div>
                        <label class="ak-label" for="role">Peran</label>

                        <?php if ($akunSendiri): ?>
                            <input type="hidden" name="role" value="admin">
                        <?php endif; ?>

                        <select
                            class="ak-input"
                            id="role"
                            <?= $akunSendiri ? 'disabled' : 'name="role"' ?>
                        >
                            <?php foreach (['admin', 'staff', 'user'] as $role): ?>
                                <option
                                    value="<?= akEscape($role) ?>"
                                    <?= $form['role'] === $role ? 'selected' : '' ?>
                                >
                                    <?= akEscape(akPeran($role)) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <?php if ($halaman === 'tambah'): ?>
                    <div class="ak-grid">
                        <div>
                            <label class="ak-label" for="password">Password</label>
                            <input
                                class="ak-input"
                                type="password"
                                id="password"
                                name="password"
                                minlength="8"
                                maxlength="72"
                                autocomplete="new-password"
                                data-password
                                required
                            >
                            <p class="ak-help">
                                Minimal 8 karakter. Akun baru langsung aktif.
                            </p>
                        </div>

                        <div>
                            <label class="ak-label" for="konfirmasi">
                                Konfirmasi password
                            </label>
                            <input
                                class="ak-input"
                                type="password"
                                id="konfirmasi"
                                name="konfirmasi_password"
                                minlength="8"
                                maxlength="72"
                                autocomplete="new-password"
                                data-password
                                required
                            >
                        </div>
                    </div>

                    <label class="ak-check">
                        <input type="checkbox" id="lihat-password">
                        Tampilkan password
                    </label>
                <?php else: ?>
                    <p class="ak-help" style="margin-bottom: 22px">
                        Status akun diubah melalui daftar akun.
                        Password diubah melalui tombol
                        <?= $akunSendiri ? 'Ubah password' : 'Reset password' ?>.
                    </p>
                <?php endif; ?>

                <div class="ak-actions">
                    <button class="ak-btn utama" type="submit">Simpan akun</button>
                    <a class="ak-btn" href="index.php">Batal</a>
                </div>
            </form>
        </section>

    <?php elseif ($halaman === 'password' && $akun): ?>
        <section class="ak-panel">
            <form
                class="ak-form"
                action="proses.php"
                method="post"
                data-konfirmasi="<?= $akunSendiri
                    ? 'Simpan password baru untuk akunmu?'
                    : 'Reset password akun yang dipilih?' ?>"
            >
                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= akEscape($_SESSION['csrf_akun']) ?>"
                >
                <input type="hidden" name="aksi" value="password">
                <input
                    type="hidden"
                    name="id"
                    value="<?= (int) $akun['id_pengguna'] ?>"
                >
                <input
                    type="hidden"
                    name="versi"
                    value="<?= akEscape(akVersi($akun)) ?>"
                >

                <div class="ak-account-info">
                    <strong><?= akEscape($akun['nama']) ?></strong><br>
                    <?= akEscape($akun['email']) ?><br>
                    <?= akEscape(akPeran($akun['role'])) ?>
                    <?= $akunSendiri ? ' · Akunmu' : '' ?>
                </div>

                <div class="ak-field">
                    <label class="ak-label" for="password-admin">
                        <?= $akunSendiri
                            ? 'Password saat ini'
                            : 'Password admin yang sedang login' ?>
                    </label>

                    <input
                        class="ak-input"
                        type="password"
                        id="password-admin"
                        name="password_admin"
                        autocomplete="current-password"
                        data-password
                        required
                    >

                    <p class="ak-help">
                        <?php if ($akunSendiri): ?>
                            Masukkan password yang sekarang kamu gunakan.
                        <?php else: ?>
                            Masukkan password akun
                            <strong><?= akEscape($adminAkun['email']) ?></strong>
                            untuk mengonfirmasi tindakan ini,
                            bukan password lama milik
                            <?= akEscape($akun['nama']) ?>.
                        <?php endif; ?>
                    </p>
                </div>

                <div class="ak-grid">
                    <div>
                        <label class="ak-label" for="password">
                            Password baru
                        </label>
                        <input
                            class="ak-input"
                            type="password"
                            id="password"
                            name="password"
                            minlength="8"
                            maxlength="72"
                            autocomplete="new-password"
                            data-password
                            required
                        >
                        <p class="ak-help">Minimal 8 karakter.</p>
                    </div>

                    <div>
                        <label class="ak-label" for="konfirmasi">
                            Konfirmasi password baru
                        </label>
                        <input
                            class="ak-input"
                            type="password"
                            id="konfirmasi"
                            name="konfirmasi_password"
                            minlength="8"
                            maxlength="72"
                            autocomplete="new-password"
                            data-password
                            required
                        >
                    </div>
                </div>

                <label class="ak-check">
                    <input type="checkbox" id="lihat-password">
                    Tampilkan password
                </label>

                <div class="ak-actions">
                    <button class="ak-btn utama" type="submit">
                        Simpan password baru
                    </button>
                    <a class="ak-btn" href="index.php">Batal</a>
                </div>
            </form>
        </section>
    <?php endif; ?>
</main>

<?php require $root . '/includes/admin/footer.php'; ?>

<script>
(() => {
    const cari = document.getElementById('cari-akun');
    const peran = document.getElementById('filter-peran');
    const status = document.getElementById('filter-status');

    if (cari && peran && status) {
        const baris = [...document.querySelectorAll('[data-akun]')];
        const kosong = document.getElementById('akun-kosong');
        const hasil = document.getElementById('hasil-filter');

        function filterAkun() {
            const kata = cari.value.trim().toLocaleLowerCase('id');
            let jumlah = 0;

            for (const item of baris) {
                const cocokKata = item.dataset.cari
                    .toLocaleLowerCase('id')
                    .includes(kata);

                const cocokPeran = !peran.value
                    || item.dataset.role === peran.value;

                const cocokStatus = !status.value
                    || item.dataset.aktif === status.value;

                item.hidden = !(cocokKata && cocokPeran && cocokStatus);

                if (!item.hidden) jumlah++;
            }

            kosong.hidden = jumlah > 0;
            hasil.textContent =
                `Menampilkan ${jumlah} dari ${baris.length} akun.`;
        }

        cari.addEventListener('input', filterAkun);
        peran.addEventListener('change', filterAkun);
        status.addEventListener('change', filterAkun);

        filterAkun();
    }

    const lihat = document.getElementById('lihat-password');

    if (lihat) {
        lihat.addEventListener('change', () => {
            document.querySelectorAll('[data-password]').forEach((input) => {
                input.type = lihat.checked ? 'text' : 'password';
            });
        });
    }

    const password = document.getElementById('password');
    const konfirmasi = document.getElementById('konfirmasi');

    if (password && konfirmasi) {
        function validasiPassword() {
            konfirmasi.setCustomValidity(
                konfirmasi.value && password.value !== konfirmasi.value
                    ? 'Konfirmasi password tidak sama.'
                    : ''
            );
        }

        password.addEventListener('input', validasiPassword);
        konfirmasi.addEventListener('input', validasiPassword);
    }

    document.querySelectorAll('form[data-konfirmasi]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (!window.confirm(form.dataset.konfirmasi)) {
                event.preventDefault();
            }
        });
    });
})();
</script>
</body>
</html>