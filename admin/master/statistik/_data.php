<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);

require_once $root . '/includes/akses.php';

$adminStatistik = wajibRole($koneksi, ['admin']);

date_default_timezone_set('Asia/Jakarta');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// ==================================================
// FUNGSI PENDUKUNG
// ==================================================

function stEscape($nilai): string
{
    return htmlspecialchars(
        (string) $nilai,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function stRupiah(int $nilai): string
{
    return ($nilai < 0 ? '-Rp' : 'Rp')
        . number_format(abs($nilai), 0, ',', '.');
}

function stAngka(int $nilai): string
{
    return number_format($nilai, 0, ',', '.');
}

function stQuery(
    mysqli $db,
    string $sql,
    string $awal,
    string $akhir
): array {
    $stmt = $db->prepare($sql);

    $stmt->bind_param('ss', $awal, $akhir);

    $stmt->execute();

    $baris = $stmt->get_result()
        ->fetch_all(MYSQLI_ASSOC);

    $stmt->close();

    return $baris;
}

function stBacaTanggal($nilai): ?DateTimeImmutable
{
    if (
        !is_string($nilai)
        || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $nilai)
    ) {
        return null;
    }

    $tanggal = DateTimeImmutable::createFromFormat(
        '!Y-m-d',
        $nilai
    );

    $kesalahan = DateTimeImmutable::getLastErrors();

    if (
        !$tanggal
        || (
            $kesalahan !== false
            && (
                $kesalahan['warning_count'] > 0
                || $kesalahan['error_count'] > 0
            )
        )
        || $tanggal->format('Y-m-d') !== $nilai
    ) {
        return null;
    }

    $tahun = (int) $tanggal->format('Y');

    return $tahun >= 1000 && $tahun <= 9998
        ? $tanggal
        : null;
}

// ==================================================
// FILTER PERIODE
// ==================================================

$hariIni = new DateTimeImmutable('today');

$awalDefault = $hariIni->modify(
    'first day of this month'
);

$awalInput = $_GET['awal']
    ?? $awalDefault->format('Y-m-d');

$akhirInput = $_GET['akhir']
    ?? $hariIni->format('Y-m-d');

$tanggalAwal = stBacaTanggal($awalInput);
$tanggalAkhir = stBacaTanggal($akhirInput);

$errorFilter = '';

if (!$tanggalAwal || !$tanggalAkhir) {

    $errorFilter =
        'Tanggal tidak valid. Periode dikembalikan ke bulan berjalan.';

} elseif ($tanggalAwal > $tanggalAkhir) {

    $errorFilter =
        'Tanggal awal tidak boleh melewati tanggal akhir. '
        . 'Periode dikembalikan ke bulan berjalan.';
}

if ($errorFilter !== '') {
    $tanggalAwal = $awalDefault;
    $tanggalAkhir = $hariIni;
}

$awalForm = $tanggalAwal->format('Y-m-d');
$akhirForm = $tanggalAkhir->format('Y-m-d');

$awalSql = $tanggalAwal->format('Y-m-d 00:00:00');

$akhirSql = $tanggalAkhir
    ->modify('+1 day')
    ->format('Y-m-d 00:00:00');

$jumlahHari = (int) $tanggalAwal
    ->diff($tanggalAkhir)->days + 1;

$perBulan = $jumlahHari > 31;

$formatSql = $perBulan ? '%Y-%m' : '%Y-%m-%d';
$formatKunci = $perBulan ? 'Y-m' : 'Y-m-d';
$namaKelompok = $perBulan ? 'bulan' : 'hari';

$periodeTeks =
    $tanggalAwal->format('d/m/Y')
    . ' – '
    . $tanggalAkhir->format('d/m/Y');

// ==================================================
// STATUS RESERVASI
// ==================================================

$daftarStatus = [
    'menunggu_persetujuan' => [
        'label' => 'Menunggu persetujuan',
        'warna' => '#b77c20',
        'jumlah' => 0,
    ],

    'confirmed' => [
        'label' => 'Disetujui',
        'warna' => '#43876c',
        'jumlah' => 0,
    ],

    'diambil' => [
        'label' => 'Diambil',
        'warna' => '#427d9a',
        'jumlah' => 0,
    ],

    'pengembalian' => [
        'label' => 'Proses pengembalian',
        'warna' => '#8561a8',
        'jumlah' => 0,
    ],

    'selesai' => [
        'label' => 'Selesai',
        'warna' => '#315c4a',
        'jumlah' => 0,
    ],

    'ditolak_admin' => [
        'label' => 'Ditolak admin',
        'warna' => '#b62038',
        'jumlah' => 0,
    ],

    'cancelled' => [
        'label' => 'Dibatalkan',
        'warna' => '#8b6c70',
        'jumlah' => 0,
    ],
];

// ==================================================
// MENYIAPKAN DATA REKAP
// ==================================================

$rekap = [];

$kursor = $perBulan
    ? $tanggalAwal->modify('first day of this month')
    : $tanggalAwal;

$batasKelompok = $perBulan
    ? $tanggalAkhir->modify('first day of this month')
    : $tanggalAkhir;

while ($kursor <= $batasKelompok) {

    $kunci = $kursor->format($formatKunci);

    $rekap[$kunci] = [
        'label' => $kursor->format(
            $perBulan ? 'm/Y' : 'd/m/Y'
        ),
        'pesanan' => 0,
        'pembayaran' => 0,
        'ganti_rugi' => 0,
        'refund' => 0,
    ];

    $kursor = $kursor->modify(
        $perBulan ? '+1 month' : '+1 day'
    );
}

$totalPesanan = 0;
$totalPembayaran = 0;
$totalRefund = 0;
$totalGantiRugi = 0;
$rincianGantiRugi = [];
$gantiRugiTanpaTanggal = 0;

$refundPending = 0;
$jumlahRefundPending = 0;
$refundTanpaTanggal = 0;

$penerimaanBersih = 0;

$alatTeratas = [];

$gagalMemuat = false;
$transaksiAktif = false;
$stExportMode = $stExportMode ?? false;
$stDetailExport = [];

// ==================================================
// MENGAMBIL DATA STATISTIK
// ==================================================

try {

    // Seluruh statistik dibaca dari snapshot yang sama.

    $koneksi->query(
        'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'
    );

    $koneksi->begin_transaction(
        MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT
    );

    $transaksiAktif = true;

    // Jumlah pesanan per periode.

    $pesananPerPeriode = stQuery(
        $koneksi,
        "
            SELECT
                DATE_FORMAT(
                    dibuat_pada,
                    '$formatSql'
                ) AS periode,

                COUNT(*) AS jumlah

            FROM reservasi

            WHERE dibuat_pada >= ?
            AND dibuat_pada < ?

            GROUP BY periode

            ORDER BY periode
        ",
        $awalSql,
        $akhirSql
    );

    foreach ($pesananPerPeriode as $baris) {

        $kunci = $baris['periode'];
        $jumlah = (int) $baris['jumlah'];

        if (isset($rekap[$kunci])) {
            $rekap[$kunci]['pesanan'] = $jumlah;
        }

        $totalPesanan += $jumlah;
    }

    // Status pesanan.

    $statusPesanan = stQuery(
        $koneksi,
        "
            SELECT
                status_reservasi,
                COUNT(*) AS jumlah

            FROM reservasi

            WHERE dibuat_pada >= ?
            AND dibuat_pada < ?

            GROUP BY status_reservasi
        ",
        $awalSql,
        $akhirSql
    );

    foreach ($statusPesanan as $baris) {

        $status = $baris['status_reservasi'];

        if (!isset($daftarStatus[$status])) {

            $daftarStatus[$status] = [
                'label' => ucwords(
                    str_replace('_', ' ', $status)
                ),
                'warna' => '#777777',
                'jumlah' => 0,
            ];
        }

        $daftarStatus[$status]['jumlah'] =
            (int) $baris['jumlah'];
    }

    // Pembayaran masuk yang berhasil.

    $pembayaranPerPeriode = stQuery(
        $koneksi,
        "
            SELECT
                DATE_FORMAT(
                    dibayar_pada,
                    '$formatSql'
                ) AS periode,

                SUM(nominal) AS nominal

            FROM pembayaran

            WHERE status_pembayaran = 'berhasil'
            AND dibayar_pada >= ?
            AND dibayar_pada < ?

            GROUP BY periode

            ORDER BY periode
        ",
        $awalSql,
        $akhirSql
    );

    foreach ($pembayaranPerPeriode as $baris) {

        $kunci = $baris['periode'];
        $nominal = (int) $baris['nominal'];

        if (isset($rekap[$kunci])) {
            $rekap[$kunci]['pembayaran'] = $nominal;
        }

        $totalPembayaran += $nominal;
    }

    // Ganti rugi uang selesai, berdasarkan tanggal penyelesaian.
    $gantiRugiPerPeriode = stQuery(
        $koneksi,
        "SELECT DATE_FORMAT(diselesaikan_pada, '$formatSql') AS periode,
                SUM(nominal) AS nominal
         FROM penggantian
         WHERE bentuk_penggantian = 'uang'
           AND status_penggantian = 'selesai'
           AND diselesaikan_pada >= ? AND diselesaikan_pada < ?
         GROUP BY periode ORDER BY periode",
        $awalSql, $akhirSql
    );

    foreach ($gantiRugiPerPeriode as $baris) {
        $kunci = $baris['periode'];
        $nominal = (int) $baris['nominal'];
        if (isset($rekap[$kunci])) {
            $rekap[$kunci]['ganti_rugi'] = $nominal;
        }
        $totalGantiRugi += $nominal;
    }

    $rincianGantiRugi = stQuery(
        $koneksi,
        "SELECT p.id_penggantian, r.kode_booking, a.nama_alat,
                u.kode_unit, p.jenis_masalah, p.nominal, p.diselesaikan_pada
         FROM penggantian p
         JOIN detail_pengembalian dk ON dk.id_detail_kembali = p.id_detail_kembali
         JOIN reservasi r ON r.id_reservasi = dk.id_reservasi
         JOIN alokasi_unit au ON au.id_alokasi = dk.id_alokasi
         JOIN unit_alat u ON u.id_unit = au.id_unit
         JOIN alat a ON a.id_alat = u.id_alat
         WHERE p.bentuk_penggantian = 'uang'
           AND p.status_penggantian = 'selesai'
           AND p.diselesaikan_pada >= ? AND p.diselesaikan_pada < ?
         ORDER BY p.diselesaikan_pada DESC, p.id_penggantian DESC",
        $awalSql, $akhirSql
    );

    $gantiRugiTanpaTanggal = (int) $koneksi->query("
        SELECT COUNT(*) AS jumlah FROM penggantian
        WHERE bentuk_penggantian = 'uang'
          AND status_penggantian = 'selesai'
          AND diselesaikan_pada IS NULL
    ")->fetch_assoc()['jumlah'];

    // Hanya refund berhasil yang menjadi pengeluaran.
    // Tanggal menggunakan waktu penyelesaian refund.

    $refundPerPeriode = stQuery(
        $koneksi,
        "
            SELECT
                DATE_FORMAT(
                    diselesaikan_pada,
                    '$formatSql'
                ) AS periode,

                SUM(nominal) AS nominal

            FROM refund

            WHERE status_refund = 'berhasil'
            AND diselesaikan_pada >= ?
            AND diselesaikan_pada < ?

            GROUP BY periode

            ORDER BY periode
        ",
        $awalSql,
        $akhirSql
    );

    foreach ($refundPerPeriode as $baris) {

        $kunci = $baris['periode'];
        $nominal = (int) $baris['nominal'];

        if (isset($rekap[$kunci])) {
            $rekap[$kunci]['refund'] = $nominal;
        }

        $totalRefund += $nominal;
    }

    // Saldo kewajiban refund seluruh tanggal.

    $saldoRefund = $koneksi->query("
        SELECT

            COALESCE(
                SUM(
                    CASE
                        WHEN status_refund = 'diproses'
                        THEN nominal
                        ELSE 0
                    END
                ),
                0
            ) AS nominal_pending,

            COUNT(
                CASE
                    WHEN status_refund = 'diproses'
                    THEN 1
                END
            ) AS jumlah_pending,

            COUNT(
                CASE
                    WHEN status_refund = 'berhasil'
                    AND diselesaikan_pada IS NULL
                    THEN 1
                END
            ) AS tanpa_tanggal

        FROM refund

    ")->fetch_assoc();

    $refundPending =
        (int) $saldoRefund['nominal_pending'];

    $jumlahRefundPending =
        (int) $saldoRefund['jumlah_pending'];

    $refundTanpaTanggal =
        (int) $saldoRefund['tanpa_tanggal'];

    // Alat paling sering disewa.
    // Isi paket dihitung berdasarkan unit fisik.

    $alatTeratas = stQuery(
        $koneksi,
        "
            SELECT
                a.id_alat,
                a.nama_alat,
                COUNT(*) AS jumlah_unit,

                COUNT(
                    DISTINCT r.id_reservasi
                ) AS jumlah_pesanan

            FROM reservasi AS r

            INNER JOIN alokasi_unit AS au
                ON au.id_reservasi = r.id_reservasi

            INNER JOIN unit_alat AS u
                ON u.id_unit = au.id_unit

            INNER JOIN alat AS a
                ON a.id_alat = u.id_alat

            WHERE r.diambil_pada >= ?
            AND r.diambil_pada < ?

            AND (
                au.dilepas_pada IS NULL
                OR au.dilepas_pada > r.diambil_pada
            )

            GROUP BY
                a.id_alat,
                a.nama_alat

            ORDER BY
                jumlah_unit DESC,
                jumlah_pesanan DESC,
                a.nama_alat ASC

            LIMIT 5
        ",
        $awalSql,
        $akhirSql
    );

    // Data tambahan hanya untuk unduhan, dalam snapshot yang sama.
    if ($stExportMode) {
        $stDetailExport['reservasi'] = stQuery($koneksi, "
            SELECT kode_booking, dibuat_pada, tanggal_mulai, tanggal_akhir,
                   status_reservasi, total_sewa
            FROM reservasi WHERE dibuat_pada >= ? AND dibuat_pada < ?
            ORDER BY dibuat_pada, id_reservasi
        ", $awalSql, $akhirSql);

        $stDetailExport['pembayaran'] = stQuery($koneksi, "
            SELECT r.kode_booking, p.referensi_qris, p.status_pembayaran,
                   p.nominal, p.dibayar_pada, r.dibuat_pada
            FROM pembayaran p JOIN reservasi r ON r.id_reservasi = p.id_reservasi
            WHERE (CASE WHEN p.status_pembayaran = 'berhasil'
                        THEN p.dibayar_pada ELSE r.dibuat_pada END) >= ?
              AND (CASE WHEN p.status_pembayaran = 'berhasil'
                        THEN p.dibayar_pada ELSE r.dibuat_pada END) < ?
            ORDER BY COALESCE(p.dibayar_pada, r.dibuat_pada), p.id_pembayaran
        ", $awalSql, $akhirSql);

        $stDetailExport['refund'] = stQuery($koneksi, "
            SELECT r.kode_booking, f.sumber_refund, f.status_refund,
                   f.nominal, f.diproses_pada, f.diselesaikan_pada
            FROM refund f JOIN pembayaran p ON p.id_pembayaran = f.id_pembayaran
            JOIN reservasi r ON r.id_reservasi = p.id_reservasi
            WHERE (CASE WHEN f.status_refund = 'berhasil'
                        THEN f.diselesaikan_pada ELSE f.diproses_pada END) >= ?
              AND (CASE WHEN f.status_refund = 'berhasil'
                        THEN f.diselesaikan_pada ELSE f.diproses_pada END) < ?
            ORDER BY COALESCE(f.diselesaikan_pada, f.diproses_pada), f.id_refund
        ", $awalSql, $akhirSql);

        $stDetailExport['denda'] = stQuery($koneksi, "
            SELECT r.kode_booking, r.batas_kembali, g.waktu_akhir_denda,
                   g.total_denda, g.status_pengembalian
            FROM pengembalian g JOIN reservasi r ON r.id_reservasi = g.id_reservasi
            WHERE g.waktu_akhir_denda >= ? AND g.waktu_akhir_denda < ?
              AND g.total_denda > 0
            ORDER BY g.waktu_akhir_denda, g.id_pengembalian
        ", $awalSql, $akhirSql);

        $stDetailExport['inventaris'] = $koneksi->query("
            SELECT a.nama_alat, k.nama_kategori, a.aktif,
                   COUNT(u.id_unit) AS total,
                   COUNT(CASE WHEN u.status_fisik = 'layak' AND u.dinonaktifkan_pada IS NULL THEN 1 END) AS layak,
                   COUNT(CASE WHEN u.status_fisik = 'disewa' AND u.dinonaktifkan_pada IS NULL THEN 1 END) AS disewa,
                   COUNT(CASE WHEN u.status_fisik = 'menunggu_pemeriksaan' AND u.dinonaktifkan_pada IS NULL THEN 1 END) AS diperiksa,
                   COUNT(CASE WHEN u.status_fisik = 'rusak' AND u.dinonaktifkan_pada IS NULL THEN 1 END) AS rusak,
                   COUNT(CASE WHEN u.status_fisik = 'hilang' AND u.dinonaktifkan_pada IS NULL THEN 1 END) AS hilang,
                   COUNT(CASE WHEN u.dinonaktifkan_pada IS NOT NULL THEN 1 END) AS nonaktif
            FROM alat a JOIN kategori k ON k.id_kategori = a.id_kategori
            LEFT JOIN unit_alat u ON u.id_alat = a.id_alat
            GROUP BY a.id_alat, a.nama_alat, k.nama_kategori, a.aktif
            ORDER BY k.nama_kategori, a.nama_alat, a.id_alat
        ")->fetch_all(MYSQLI_ASSOC);
    }

    $koneksi->commit();

    $transaksiAktif = false;

    $penerimaanBersih =
        $totalPembayaran + $totalGantiRugi - $totalRefund;

} catch (Throwable $e) {

    if ($transaksiAktif) {

        try {
            $koneksi->rollback();

        } catch (Throwable $rollbackError) {

            error_log(
                'CAMPORA rollback statistik: '
                . $rollbackError->getMessage()
            );
        }
    }

    error_log(
        'CAMPORA statistik: ' . $e->getMessage()
    );

    $gagalMemuat = true;

    http_response_code(500);
}

// ==================================================
// SKALA GRAFIK
// ==================================================

$maksPesanan = 0;

foreach ($rekap as $baris) {
    $maksPesanan = max(
        $maksPesanan,
        $baris['pesanan']
    );
}

$maksAlat = $alatTeratas
    ? max(array_map(
        static fn(array $baris): int =>
            (int) $baris['jumlah_unit'],
        $alatTeratas
    ))
    : 0;

$skalaPesanan = max(1, $maksPesanan);
