<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

wajibRole($koneksi, ['admin']);

date_default_timezone_set('Asia/Jakarta');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function lgEscape($nilai): string
{
    return htmlspecialchars(
        (string) $nilai,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function lgQuery(
    mysqli $db,
    string $sql,
    string $tipe = '',
    array $parameter = []
): mysqli_stmt {
    $stmt = $db->prepare($sql);

    if ($tipe !== '') {
        $stmt->bind_param($tipe, ...$parameter);
    }

    $stmt->execute();

    return $stmt;
}

function lgInput(string $nama): string
{
    $nilai = $_GET[$nama] ?? '';

    if (!is_string($nilai)) {
        throw new DomainException('Format filter tidak valid.');
    }

    return trim($nilai);
}

function lgTanggal(string $nilai): ?DateTimeImmutable
{
    if ($nilai === '') {
        return null;
    }

    if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $nilai)) {
        throw new DomainException('Gunakan tanggal yang valid.');
    }

    $tanggal = DateTimeImmutable::createFromFormat('!Y-m-d', $nilai);
    $error = DateTimeImmutable::getLastErrors();

    if (
        !$tanggal
        || (
            $error !== false
            && ($error['warning_count'] > 0 || $error['error_count'] > 0)
        )
        || $tanggal->format('Y-m-d') !== $nilai
        || (int) $tanggal->format('Y') < 1000
        || (int) $tanggal->format('Y') > 9998
    ) {
        throw new DomainException('Tanggal filter tidak valid.');
    }

    return $tanggal;
}

function lgLabel(string $nilai): string
{
    $label = [
        'tambah_akun' => 'Tambah akun',
        'edit_akun' => 'Edit akun',
        'aktifkan_akun' => 'Aktifkan akun',
        'nonaktifkan_akun' => 'Nonaktifkan akun',
        'ubah_password' => 'Ubah password',
        'reset_password' => 'Reset password',
        'tambah_artikel' => 'Tambah artikel',
        'edit_artikel' => 'Edit artikel',
        'hapus_artikel' => 'Hapus artikel',
        'terbitkan_artikel' => 'Terbitkan artikel',
        'drafkan_artikel' => 'Jadikan artikel draf',
        'setujui_pesanan' => 'Setujui pesanan',
        'tolak_pesanan' => 'Tolak pesanan',
        'serahkan_alat' => 'Serahkan alat',
        'terima_pengembalian' => 'Terima pengembalian',
        'periksa_alat' => 'Periksa alat',
        'konfirmasi_hilang' => 'Konfirmasi kehilangan',
        'pengguna' => 'Pengguna',
        'reservasi' => 'Reservasi',
        'artikel' => 'Artikel',
        'alat' => 'Alat',
        'unit_alat' => 'Unit alat',
        'paket' => 'Paket',
        'kategori' => 'Kategori',
        'pengajuan_pembatalan' => 'Pengajuan pembatalan',
        'pengembalian' => 'Pengembalian',
        'penggantian' => 'Penggantian',
    ];

    return $label[$nilai] ?? ucwords(str_replace('_', ' ', $nilai));
}

function lgUrl(array $filter, int $halaman): string
{
    $parameter = [];

    foreach ($filter as $kunci => $nilai) {
        if ($nilai !== '') {
            $parameter[$kunci] = $nilai;
        }
    }

    $parameter['halaman'] = $halaman;

    return 'index.php?' . http_build_query(
        $parameter,
        '',
        '&',
        PHP_QUERY_RFC3986
    );
}

$cari = '';
$awal = '';
$akhir = '';
$pelaku = '';
$objek = '';
$halaman = 1;
$perHalaman = 20;

$daftar = [];
$daftarPelaku = [];
$daftarObjek = [];

$total = 0;
$totalHalaman = 1;
$nomorAwal = 0;
$nomorAkhir = 0;

$error = '';
$transaksiAktif = false;

try {
    $cari = lgInput('cari');
    $awal = lgInput('awal');
    $akhir = lgInput('akhir');
    $pelaku = lgInput('pelaku');
    $objek = lgInput('objek');

    if (
        !preg_match('//u', $cari)
        || strlen($cari) > 600
    ) {
        throw new DomainException('Kata pencarian tidak valid atau terlalu panjang.');
    }

    if (strlen($objek) > 50) {
        throw new DomainException('Filter jenis objek tidak valid.');
    }

    $tanggalAwal = lgTanggal($awal);
    $tanggalAkhir = lgTanggal($akhir);

    if ($tanggalAwal && $tanggalAkhir && $tanggalAwal > $tanggalAkhir) {
        throw new DomainException(
            'Tanggal awal tidak boleh melewati tanggal akhir.'
        );
    }

    $idPelaku = null;

    if ($pelaku !== '') {
        $idPelaku = filter_var(
            $pelaku,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($idPelaku === false) {
            throw new DomainException('Filter pelaku tidak valid.');
        }
    }

    $halamanInput = filter_var(
        $_GET['halaman'] ?? 1,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    $halaman = $halamanInput !== false ? (int) $halamanInput : 1;

    $syarat = [];
    $tipe = '';
    $parameter = [];

    if ($cari !== '') {
        // Karakter % dan _ dari pengguna dianggap sebagai teks biasa.
        $kata = '%' . strtr($cari, [
            '=' => '==',
            '%' => '=%',
            '_' => '=_',
        ]) . '%';

        $syarat[] = "(
            p.nama LIKE ? ESCAPE '='
            OR l.aksi LIKE ? ESCAPE '='
            OR REPLACE(l.aksi, '_', ' ') LIKE ? ESCAPE '='
            OR l.ringkasan LIKE ? ESCAPE '='
        )";

        $tipe .= 'ssss';

        array_push(
            $parameter,
            $kata,
            $kata,
            $kata,
            $kata
        );
    }

    if ($tanggalAwal) {
        $syarat[] = 'l.dibuat_pada >= ?';
        $tipe .= 's';
        $parameter[] = $tanggalAwal->format('Y-m-d 00:00:00');
    }

    if ($tanggalAkhir) {
        $syarat[] = 'l.dibuat_pada < ?';
        $tipe .= 's';
        $parameter[] = $tanggalAkhir
            ->modify('+1 day')
            ->format('Y-m-d 00:00:00');
    }

    if ($idPelaku !== null) {
        $syarat[] = 'l.id_pelaku = ?';
        $tipe .= 'i';
        $parameter[] = $idPelaku;
    }

    if ($objek !== '') {
        $syarat[] = 'l.jenis_objek = ?';
        $tipe .= 's';
        $parameter[] = $objek;
    }

    $where = $syarat ? ' WHERE ' . implode(' AND ', $syarat) : '';

    // Jumlah dan daftar dibaca dari snapshot yang sama.
    $koneksi->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $koneksi->begin_transaction(MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    $transaksiAktif = true;

    $hasil = $koneksi->query("
        SELECT p.id_pengguna, p.nama, p.email
        FROM pengguna AS p
        WHERE EXISTS (
            SELECT 1
            FROM log_aktivitas AS l
            WHERE l.id_pelaku = p.id_pengguna
        )
        ORDER BY p.nama, p.id_pengguna
    ");

    $daftarPelaku = $hasil->fetch_all(MYSQLI_ASSOC);
    $hasil->free();

    $hasil = $koneksi->query("
        SELECT DISTINCT jenis_objek
        FROM log_aktivitas
        ORDER BY jenis_objek
    ");

    $daftarObjek = $hasil->fetch_all(MYSQLI_ASSOC);
    $hasil->free();

    $stmt = lgQuery(
        $koneksi,
        "
            SELECT COUNT(*) AS jumlah
            FROM log_aktivitas AS l
            LEFT JOIN pengguna AS p
                ON p.id_pengguna = l.id_pelaku
        " . $where,
        $tipe,
        $parameter
    );

    $total = (int) $stmt->get_result()->fetch_assoc()['jumlah'];
    $stmt->close();

    $totalHalaman = max(1, (int) ceil($total / $perHalaman));
    $halaman = min($halaman, $totalHalaman);
    $offset = ($halaman - 1) * $perHalaman;

    $parameterDaftar = $parameter;
    $parameterDaftar[] = $perHalaman;
    $parameterDaftar[] = $offset;

    $stmt = lgQuery(
        $koneksi,
        "
            SELECT
                l.id_log,
                l.id_pelaku,
                l.aksi,
                l.jenis_objek,
                l.id_objek,
                l.ringkasan,
                l.dibuat_pada,
                p.nama AS nama_pelaku,
                p.email AS email_pelaku
            FROM log_aktivitas AS l
            LEFT JOIN pengguna AS p
                ON p.id_pengguna = l.id_pelaku
        " . $where . "
            ORDER BY l.dibuat_pada DESC, l.id_log DESC
            LIMIT ? OFFSET ?
        ",
        $tipe . 'ii',
        $parameterDaftar
    );

    $daftar = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $koneksi->commit();
    $transaksiAktif = false;

    if ($total > 0) {
        $nomorAwal = $offset + 1;
        $nomorAkhir = min($offset + $perHalaman, $total);
    }
} catch (Throwable $e) {
    if ($transaksiAktif) {
        try {
            $koneksi->rollback();
        } catch (Throwable $rollbackError) {
            error_log(
                'CAMPORA rollback log aktivitas: '
                . $rollbackError->getMessage()
            );
        }
    }

    if ($e instanceof DomainException) {
        http_response_code(400);
        $error = $e->getMessage();
    } else {
        http_response_code(500);
        error_log('CAMPORA log aktivitas: ' . $e->getMessage());
        $error = 'Log aktivitas belum dapat dimuat. Silakan coba kembali.';
    }
}

$filterAktif = [
    'cari' => $cari,
    'awal' => $awal,
    'akhir' => $akhir,
    'pelaku' => $pelaku,
    'objek' => $objek,
];

$adaFilter = count(array_filter(
    $filterAktif,
    static fn (string $nilai): bool => $nilai !== ''
)) > 0;

$awalNomorHalaman = max(1, $halaman - 2);
$akhirNomorHalaman = min($totalHalaman, $awalNomorHalaman + 4);
$awalNomorHalaman = max(1, $akhirNomorHalaman - 4);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Log Aktivitas | CAMPORA</title>

    <style>
        body.campora-admin-layout {
            background: #f5efe9;
            color: #172636;
            font-family: "Segoe UI", Arial, sans-serif;
        }

        .lg-main,
        .lg-main * {
            box-sizing: border-box;
        }

        .lg-main {
            width: 100%;
            max-width: 1600px;
            margin: 0 auto;
            padding: clamp(24px, 4vw, 64px);
        }

        .lg-header {
            margin-bottom: 26px;
        }

        .lg-header h1 {
            margin: 0;
            font-size: clamp(32px, 4vw, 48px);
            line-height: 1.15;
        }

        .lg-subtitle {
            margin: 12px 0 0;
            color: #66564c;
            line-height: 1.6;
        }

        .lg-panel {
            border: 1px solid #e8cdbb;
            border-radius: 20px;
            background: #fffaf5;
            overflow: hidden;
        }

        .lg-filter {
            padding: 24px;
        }

        .lg-filter-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px;
        }

        .lg-search {
            grid-column: 1 / -1;
        }

        .lg-label {
            display: block;
            margin-bottom: 8px;
            font-weight: 700;
        }

        .lg-input {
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

        .lg-main :focus-visible {
            outline: 2px solid #90315f;
            outline-offset: 3px;
        }

        .lg-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-top: 20px;
        }

        .lg-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 42px;
            padding: 9px 16px;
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

        .lg-btn.utama {
            border-color: #ff84aa;
            background: #ff84aa;
            color: #172636;
        }

        .lg-btn:hover {
            filter: brightness(.97);
        }

        .lg-alert {
            margin-bottom: 20px;
            padding: 15px 18px;
            border-radius: 14px;
            background: #fbe2e6;
            color: #8c243a;
            line-height: 1.6;
        }

        .lg-scroll {
            overflow-x: auto;
        }

        .lg-table {
            width: 100%;
            min-width: 1000px;
            border-collapse: collapse;
            text-align: left;
        }

        .lg-table th,
        .lg-table td {
            padding: 16px;
            vertical-align: top;
        }

        .lg-table th {
            background: #f2e6da;
            font-size: .92rem;
            white-space: nowrap;
        }

        .lg-table td {
            border-top: 1px solid #ead9cf;
            line-height: 1.6;
        }

        .lg-waktu {
            white-space: nowrap;
        }

        .lg-pelaku {
            min-width: 180px;
        }

        .lg-muted {
            display: block;
            margin-top: 4px;
            color: #756458;
            font-size: .82rem;
            line-height: 1.5;
            overflow-wrap: anywhere;
        }

        .lg-badge {
            display: inline-block;
            padding: 5px 10px;
            border-radius: 10px;
            background: #f3e0e9;
            color: #81264f;
            font-size: .82rem;
            font-weight: 700;
        }

        .lg-ringkasan {
            min-width: 260px;
            max-width: 440px;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
        }

        .lg-empty {
            padding: 32px 20px !important;
            text-align: center;
            color: #66564c;
        }

        .lg-bottom {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 16px;
            padding: 20px 24px;
            border-top: 1px solid #ead9cf;
        }

        .lg-summary {
            margin: 0;
            color: #66564c;
            font-size: .9rem;
            line-height: 1.6;
        }

        .lg-pagination {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 6px;
        }

        .lg-page {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 38px;
            min-height: 38px;
            padding: 7px 12px;
            border: 1px solid #ddbdcc;
            border-radius: 10px;
            background: #fffaf5;
            color: #81264f;
            text-decoration: none;
            font-size: .88rem;
            font-weight: 700;
        }

        .lg-page[aria-current="page"] {
            background: #ff84aa;
            border-color: #ff84aa;
            color: #172636;
        }

        .lg-note {
            margin: 16px 0 0;
            color: #756458;
            font-size: .86rem;
            line-height: 1.7;
        }

        @media (max-width: 760px) {
            .lg-main {
                padding: 24px 16px;
            }

            .lg-filter,
            .lg-bottom {
                padding: 18px;
            }

            .lg-filter-grid {
                grid-template-columns: 1fr;
            }

            .lg-table th,
            .lg-table td {
                padding: 12px;
            }
        }
    </style>
</head>

<body class="campora-admin-layout">
<?php require $root . '/includes/admin/sidebar.php'; ?>

<main class="lg-main">
    <header class="lg-header">
        <h1>Log aktivitas</h1>
        <p class="lg-subtitle">
            Riwayat tindakan yang tercatat di CAMPORA.
            Urutan aktivitas terbaru ditampilkan lebih dahulu.
        </p>
    </header>

    <?php if ($error !== ''): ?>
        <div class="lg-alert" role="alert">
            <?= lgEscape($error) ?>
        </div>
    <?php endif; ?>

    <section class="lg-panel" aria-label="Riwayat aktivitas">
        <form class="lg-filter" action="index.php" method="get">
            <div class="lg-filter-grid">
                <div class="lg-search">
                    <label class="lg-label" for="cari-log">Cari aktivitas</label>
                    <input
                        class="lg-input"
                        type="search"
                        id="cari-log"
                        name="cari"
                        value="<?= lgEscape($cari) ?>"
                        maxlength="150"
                        placeholder="Nama pelaku, aktivitas, atau ringkasan"
                    >
                </div>

                <div>
                    <label class="lg-label" for="tanggal-awal">
                        Tanggal awal
                    </label>
                    <input
                        class="lg-input"
                        type="date"
                        id="tanggal-awal"
                        name="awal"
                        value="<?= lgEscape($awal) ?>"
                        min="1000-01-01"
                        max="9998-12-31"
                    >
                </div>

                <div>
                    <label class="lg-label" for="tanggal-akhir">
                        Tanggal akhir
                    </label>
                    <input
                        class="lg-input"
                        type="date"
                        id="tanggal-akhir"
                        name="akhir"
                        value="<?= lgEscape($akhir) ?>"
                        min="1000-01-01"
                        max="9998-12-31"
                    >
                </div>

                <div>
                    <label class="lg-label" for="pelaku">Pelaku</label>
                    <select class="lg-input" id="pelaku" name="pelaku">
                        <option value="">Semua pelaku</option>

                        <?php foreach ($daftarPelaku as $pengguna): ?>
                            <option
                                value="<?= (int) $pengguna['id_pengguna'] ?>"
                                <?= $pelaku === (string) $pengguna['id_pengguna']
                                    ? 'selected'
                                    : '' ?>
                            >
                                <?= lgEscape($pengguna['nama']) ?>
                                — <?= lgEscape($pengguna['email']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="lg-label" for="objek">Jenis objek</label>
                    <select class="lg-input" id="objek" name="objek">
                        <option value="">Semua objek</option>

                        <?php foreach ($daftarObjek as $item): ?>
                            <option
                                value="<?= lgEscape($item['jenis_objek']) ?>"
                                <?= $objek === $item['jenis_objek'] ? 'selected' : '' ?>
                            >
                                <?= lgEscape(lgLabel($item['jenis_objek'])) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="lg-actions">
                <button class="lg-btn utama" type="submit">Terapkan</button>
                <a class="lg-btn" href="index.php">Reset</a>
            </div>
        </form>

        <?php if ($error === ''): ?>
            <div class="lg-scroll">
                <table class="lg-table">
                    <thead>
                        <tr>
                            <th scope="col">Waktu</th>
                            <th scope="col">Pelaku</th>
                            <th scope="col">Aktivitas</th>
                            <th scope="col">Objek</th>
                            <th scope="col">ID objek</th>
                            <th scope="col">Ringkasan</th>
                        </tr>
                    </thead>

                    <tbody>
                    <?php foreach ($daftar as $log): ?>
                        <?php
                        $waktu = new DateTimeImmutable($log['dibuat_pada']);
                        ?>
                        <tr>
                            <td class="lg-waktu">
                                <strong><?= lgEscape($waktu->format('d/m/Y')) ?></strong>
                                <span class="lg-muted">
                                    <?= lgEscape($waktu->format('H:i:s')) ?> WIB
                                </span>
                                <span class="lg-muted">
                                    Log #<?= (int) $log['id_log'] ?>
                                </span>
                            </td>

                            <td class="lg-pelaku">
                                <strong>
                                    <?= lgEscape(
                                        $log['nama_pelaku']
                                        ?? 'Pengguna #' . $log['id_pelaku']
                                    ) ?>
                                </strong>

                                <?php if ($log['email_pelaku']): ?>
                                    <span class="lg-muted">
                                        <?= lgEscape($log['email_pelaku']) ?>
                                    </span>
                                <?php endif; ?>
                            </td>

                            <td>
                                <span class="lg-badge">
                                    <?= lgEscape(lgLabel($log['aksi'])) ?>
                                </span>
                            </td>

                            <td>
                                <?= lgEscape(lgLabel($log['jenis_objek'])) ?>
                            </td>

                            <td>
                                <?= $log['id_objek'] !== null
                                    ? '#' . (int) $log['id_objek']
                                    : '—' ?>
                            </td>

                            <td class="lg-ringkasan"><?= lgEscape($log['ringkasan']) ?></td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if (!$daftar): ?>
                        <tr>
                            <td colspan="6" class="lg-empty">
                                <?= $adaFilter
                                    ? 'Tidak ada aktivitas yang sesuai dengan filter.'
                                    : 'Belum ada aktivitas yang tercatat.' ?>
                            </td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <div class="lg-bottom">
                <p class="lg-summary">
                    <?php if ($total > 0): ?>
                        Menampilkan
                        <?= number_format($nomorAwal, 0, ',', '.') ?>–<?= number_format($nomorAkhir, 0, ',', '.') ?>
                        dari <?= number_format($total, 0, ',', '.') ?> aktivitas.
                        <br>
                        Halaman <?= $halaman ?> dari <?= $totalHalaman ?>.
                    <?php else: ?>
                        0 aktivitas ditemukan.
                    <?php endif; ?>
                </p>

                <?php if ($totalHalaman > 1): ?>
                    <nav class="lg-pagination" aria-label="Halaman log aktivitas">
                        <?php if ($halaman > 1): ?>
                            <a
                                class="lg-page"
                                href="<?= lgEscape(lgUrl($filterAktif, $halaman - 1)) ?>"
                                rel="prev"
                            >← Sebelumnya</a>
                        <?php endif; ?>

                        <?php if ($awalNomorHalaman > 1): ?>
                            <a
                                class="lg-page"
                                href="<?= lgEscape(lgUrl($filterAktif, 1)) ?>"
                                aria-label="Halaman pertama"
                            >1</a>

                            <?php if ($awalNomorHalaman > 2): ?>
                                <span aria-hidden="true">…</span>
                            <?php endif; ?>
                        <?php endif; ?>

                        <?php for ($i = $awalNomorHalaman; $i <= $akhirNomorHalaman; $i++): ?>
                            <?php if ($i === $halaman): ?>
                                <span class="lg-page" aria-current="page">
                                    <?= $i ?>
                                </span>
                            <?php else: ?>
                                <a
                                    class="lg-page"
                                    href="<?= lgEscape(lgUrl($filterAktif, $i)) ?>"
                                    aria-label="Halaman <?= $i ?>"
                                ><?= $i ?></a>
                            <?php endif; ?>
                        <?php endfor; ?>

                        <?php if ($akhirNomorHalaman < $totalHalaman): ?>
                            <?php if ($akhirNomorHalaman < $totalHalaman - 1): ?>
                                <span aria-hidden="true">…</span>
                            <?php endif; ?>

                            <a
                                class="lg-page"
                                href="<?= lgEscape(lgUrl($filterAktif, $totalHalaman)) ?>"
                                aria-label="Halaman terakhir"
                            ><?= $totalHalaman ?></a>
                        <?php endif; ?>

                        <?php if ($halaman < $totalHalaman): ?>
                            <a
                                class="lg-page"
                                href="<?= lgEscape(lgUrl($filterAktif, $halaman + 1)) ?>"
                                rel="next"
                            >Berikutnya →</a>
                        <?php endif; ?>
                    </nav>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </section>

    <p class="lg-note">
        Log hanya dapat dibaca melalui halaman ini.
        Nama dan email pelaku mengikuti profil akun saat ini.
        ID pelaku tetap menghubungkan aktivitas dengan akun yang sama.
    </p>
</main>

<?php require $root . '/includes/admin/footer.php'; ?>

<script>
(() => {
    const awal = document.getElementById('tanggal-awal');
    const akhir = document.getElementById('tanggal-akhir');

    function periksaTanggal() {
        akhir.setCustomValidity('');

        if (awal.value && akhir.value && awal.value > akhir.value) {
            akhir.setCustomValidity(
                'Tanggal akhir tidak boleh lebih awal daripada tanggal awal.'
            );
        }
    }

    awal.addEventListener('change', periksaTanggal);
    akhir.addEventListener('change', periksaTanggal);
    periksaTanggal();
})();
</script>
</body>
</html>