<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

$root = dirname(__DIR__, 3);
require_once $root . '/includes/akses.php';

$admin = wajibRole($koneksi, ['admin']);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

if (empty($_SESSION['csrf_kerusakan'])) {
    $_SESSION['csrf_kerusakan'] = bin2hex(random_bytes(32));
}

function kmEscape($nilai): string
{
    return htmlspecialchars(
        (string) $nilai,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function kmTanggal(?string $nilai): string
{
    if (!$nilai) {
        return '—';
    }

    return (new DateTimeImmutable($nilai))->format('d/m/Y H:i') . ' WIB';
}

function kmRupiah($nominal): string
{
    if ($nominal === null) {
        return '—';
    }

    return 'Rp' . number_format((float) $nominal, 0, ',', '.');
}

function kmKembali(string $jenis, string $pesan): void
{
    $_SESSION[
        $jenis === 'berhasil'
            ? 'kerusakan_berhasil'
            : 'kerusakan_error'
    ] = $pesan;

    header('Location: index.php', true, 303);
    exit;
}

function kmWajibPost(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Location: index.php', true, 303);
        exit;
    }

    $token = $_POST['csrf_token'] ?? null;
    $tokenSesi = $_SESSION['csrf_kerusakan'] ?? null;

    if (
        !is_string($token)
        || !is_string($tokenSesi)
        || $token === ''
        || !hash_equals($tokenSesi, $token)
    ) {
        kmKembali(
            'error',
            'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.'
        );
    }
}

function kmPostTeks(string $nama, int $maksimalByte = 4000): string
{
    $nilai = $_POST[$nama] ?? '';

    if (!is_string($nilai)) {
        throw new DomainException('Format data formulir tidak valid.');
    }

    $nilai = trim($nilai);

    if (strlen($nilai) > $maksimalByte) {
        throw new DomainException('Isian formulir terlalu panjang.');
    }

    return $nilai;
}

function kmPostId(string $nama): int
{
    $nilai = kmPostTeks($nama, 20);

    $id = filter_var(
        $nilai,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($id === false) {
        throw new DomainException('ID data tidak valid.');
    }

    return $id;
}

function kmJalankan(mysqli $koneksi, callable $proses): void
{
    $aktif = false;

    try {
        $koneksi->begin_transaction();
        $aktif = true;

        $pesan = $proses();

        $koneksi->commit();
        $aktif = false;
    } catch (Throwable $e) {
        if ($aktif) {
            try {
                $koneksi->rollback();
            } catch (Throwable $rollbackError) {
                error_log(
                    'CAMPORA rollback kerusakan: ' .
                    $rollbackError->getMessage()
                );
            }
        }

        if ($e instanceof DomainException) {
            kmKembali('error', $e->getMessage());
        }

        error_log('CAMPORA kerusakan: ' . $e->getMessage());

        kmKembali(
            'error',
            'Terjadi kendala saat menyimpan data. Muat ulang halaman lalu coba lagi.'
        );
    }

    kmKembali('berhasil', $pesan);
}

/*
 * Urutan penguncian mengikuti proses penerimaan dan pemeriksaan:
 * reservasi -> pengembalian -> alokasi/unit -> detail -> penggantian.
 */
function kmKunciPesanan(mysqli $koneksi, int $idReservasi): array
{
    $stmt = $koneksi->prepare("
        SELECT id_reservasi, kode_booking, status_reservasi, batas_kembali
        FROM reservasi
        WHERE id_reservasi = ?
        FOR UPDATE
    ");
    $stmt->bind_param('i', $idReservasi);
    $stmt->execute();
    $reservasi = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$reservasi || $reservasi['status_reservasi'] !== 'pengembalian') {
        throw new DomainException(
            'Pesanan tidak sedang dalam proses pengembalian.'
        );
    }

    $stmt = $koneksi->prepare("
        SELECT *
        FROM pengembalian
        WHERE id_reservasi = ?
        FOR UPDATE
    ");
    $stmt->bind_param('i', $idReservasi);
    $stmt->execute();
    $pengembalian = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$pengembalian) {
        throw new DomainException('Data pengembalian belum tersedia.');
    }

    $stmt = $koneksi->prepare("
        SELECT
            au.id_alokasi,
            au.id_unit,
            au.dilepas_pada,
            u.kode_unit,
            u.status_fisik,
            u.dinonaktifkan_pada
        FROM alokasi_unit AS au
        INNER JOIN unit_alat AS u ON u.id_unit = au.id_unit
        WHERE au.id_reservasi = ?
        ORDER BY au.id_unit
        FOR UPDATE
    ");
    $stmt->bind_param('i', $idReservasi);
    $stmt->execute();
    $alokasi = [];

    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $baris) {
        $alokasi[(int) $baris['id_alokasi']] = $baris;
    }
    $stmt->close();

    $idPengembalian = (int) $pengembalian['id_pengembalian'];

    $stmt = $koneksi->prepare("
        SELECT *
        FROM detail_pengembalian
        WHERE id_reservasi = ? AND id_pengembalian = ?
        ORDER BY id_detail_kembali
        FOR UPDATE
    ");
    $stmt->bind_param('ii', $idReservasi, $idPengembalian);
    $stmt->execute();
    $detail = [];

    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $baris) {
        if (!isset($alokasi[(int) $baris['id_alokasi']])) {
            throw new DomainException('Alokasi pengembalian tidak sesuai.');
        }

        $detail[(int) $baris['id_detail_kembali']] = $baris;
    }
    $stmt->close();

    if ($detail === [] || count($detail) !== count($alokasi)) {
        throw new DomainException('Rincian pengembalian tidak lengkap.');
    }

    $stmt = $koneksi->prepare("
        SELECT g.*
        FROM penggantian AS g
        INNER JOIN detail_pengembalian AS d
            ON d.id_detail_kembali = g.id_detail_kembali
        WHERE d.id_reservasi = ? AND d.id_pengembalian = ?
        ORDER BY g.id_penggantian
        FOR UPDATE
    ");
    $stmt->bind_param('ii', $idReservasi, $idPengembalian);
    $stmt->execute();
    $kasus = [];

    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $baris) {
        $kasus[(int) $baris['id_penggantian']] = $baris;
    }
    $stmt->close();

    return [
        'reservasi' => $reservasi,
        'pengembalian' => $pengembalian,
        'alokasi' => $alokasi,
        'detail' => $detail,
        'kasus' => $kasus,
    ];
}

/*
 * Dipanggil setelah perubahan kehilangan atau penyelesaian kasus.
 * Denda berhenti pada penerimaan/konfirmasi kehilangan terakhir.
 */
function kmSinkronkan(
    mysqli $koneksi,
    int $idReservasi,
    int $idPengembalian,
    string $batasKembali
): bool {
    $stmt = $koneksi->prepare("
        SELECT
            d.id_detail_kembali,
            d.status_penerimaan,
            d.diterima_pada,
            d.hasil_pemeriksaan,
            d.hilang_dikonfirmasi_pada,
            g.id_penggantian,
            g.jenis_masalah,
            g.status_penggantian
        FROM detail_pengembalian AS d
        LEFT JOIN penggantian AS g
            ON g.id_detail_kembali = d.id_detail_kembali
        WHERE d.id_reservasi = ? AND d.id_pengembalian = ?
    ");
    $stmt->bind_param('ii', $idReservasi, $idPengembalian);
    $stmt->execute();
    $daftar = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    if ($daftar === []) {
        throw new DomainException('Rincian pengembalian tidak ditemukan.');
    }

    $belumKembali = 0;
    $belumDiperiksa = 0;
    $kasusTerbuka = 0;
    $terakhir = null;
    $sekarang = new DateTimeImmutable();

    foreach ($daftar as $baris) {
        $status = $baris['status_penerimaan'];
        $hasil = $baris['hasil_pemeriksaan'];
        $waktuTerminal = null;
        $masalah = null;

        if ($status === 'belum_kembali') {
            $belumKembali++;
        } elseif ($status === 'diterima') {
            if (!$baris['diterima_pada']) {
                throw new DomainException('Waktu penerimaan unit belum tercatat.');
            }

            $waktuTerminal = new DateTimeImmutable($baris['diterima_pada']);

            if ($hasil === null) {
                $belumDiperiksa++;
            } elseif ($hasil === 'rusak') {
                $masalah = 'rusak';
            } elseif ($hasil !== 'layak') {
                throw new DomainException('Hasil pemeriksaan unit tidak valid.');
            }
        } elseif ($status === 'hilang') {
            if (!$baris['hilang_dikonfirmasi_pada']) {
                throw new DomainException('Waktu konfirmasi kehilangan belum tercatat.');
            }

            $waktuTerminal = new DateTimeImmutable(
                $baris['hilang_dikonfirmasi_pada']
            );
            $masalah = 'hilang';
        } else {
            throw new DomainException('Status penerimaan tidak dikenali.');
        }

        if (
            $masalah !== null
            && (
                $baris['id_penggantian'] === null
                || $baris['jenis_masalah'] !== $masalah
            )
        ) {
            throw new DomainException(
                'Catatan penanganan kerusakan atau kehilangan belum sesuai.'
            );
        }

        if (
            $baris['id_penggantian'] !== null
            && $baris['status_penggantian'] !== 'selesai'
        ) {
            $kasusTerbuka++;
        }

        if ($waktuTerminal !== null) {
            if ($waktuTerminal > $sekarang) {
                throw new DomainException('Waktu pencatatan unit tidak valid.');
            }

            if ($terakhir === null || $waktuTerminal > $terakhir) {
                $terakhir = $waktuTerminal;
            }
        }
    }

    if ($belumKembali > 0) {
        $statusPengembalian = 'terbuka';
        $waktuAkhirDenda = null;
        $akhirHitungan = $sekarang;
    } else {
        if ($terakhir === null) {
            throw new DomainException('Waktu penuntasan unit tidak tersedia.');
        }

        $statusPengembalian = $belumDiperiksa > 0
            ? 'menunggu_pemeriksaan'
            : 'selesai';

        $waktuAkhirDenda = $terakhir->format('Y-m-d H:i:s');
        $akhirHitungan = $terakhir;
    }

    $batas = new DateTimeImmutable($batasKembali);
    $detik = max(0, $akhirHitungan->getTimestamp() - $batas->getTimestamp());
    $hari = $detik === 0 ? 0 : intdiv($detik + 86399, 86400);
    $denda = $hari * 20000;

    $selesai =
        $belumKembali === 0
        && $belumDiperiksa === 0
        && $kasusTerbuka === 0;

    $statusReservasi = $selesai ? 'selesai' : 'pengembalian';

    $stmt = $koneksi->prepare("
        UPDATE pengembalian
        SET
            status_pengembalian = ?,
            waktu_akhir_denda = ?,
            total_denda = ?
        WHERE id_pengembalian = ? AND id_reservasi = ?
    ");
    $stmt->bind_param(
        'ssiii',
        $statusPengembalian,
        $waktuAkhirDenda,
        $denda,
        $idPengembalian,
        $idReservasi
    );
    $stmt->execute();
    $stmt->close();

    $stmt = $koneksi->prepare("
        UPDATE reservasi
        SET status_reservasi = ?
        WHERE id_reservasi = ?
    ");
    $stmt->bind_param('si', $statusReservasi, $idReservasi);
    $stmt->execute();
    $stmt->close();

    return $selesai;
}

function kmLog(
    mysqli $koneksi,
    int $idAdmin,
    string $aksi,
    int $idReservasi,
    string $ringkasan
): void {
    $waktu = (new DateTimeImmutable())->format('Y-m-d H:i:s');

    $stmt = $koneksi->prepare("
        INSERT INTO log_aktivitas (
            id_pelaku, aksi, jenis_objek, id_objek, ringkasan, dibuat_pada
        ) VALUES (?, ?, 'reservasi', ?, ?, ?)
    ");
    $stmt->bind_param(
        'isiss',
        $idAdmin,
        $aksi,
        $idReservasi,
        $ringkasan,
        $waktu
    );
    $stmt->execute();
    $stmt->close();
}