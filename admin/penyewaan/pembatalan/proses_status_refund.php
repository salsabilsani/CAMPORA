<?php
declare(strict_types=1);

require_once __DIR__ . '/_fungsi.php';
require_once $root . '/includes/refund.php';

// Hanya admin, termasuk ketika endpoint dipanggil langsung.
$admin = wajibRole($koneksi, ['admin']);
$_SESSION['tab_refund_admin'] = 'refund_pending';
pbWajibPost();

$namaFoto = null;
$transaksi = false;
$commitDimulai = false;
try {
    $id = filter_var($_POST['id_refund'] ?? null, FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]);
    $catatan = $_POST['catatan'] ?? '';
    if ($id === false || $id === null || !is_string($catatan)) {
        throw new DomainException('Data refund tidak valid.');
    }
    $catatan = trim($catatan);
    if (strlen($catatan) > 4000) {
        throw new DomainException('Catatan konfirmasi terlalu panjang.');
    }
    if (($_POST['konfirmasi'] ?? null) !== '1') {
        throw new DomainException('Centang konfirmasi refund terlebih dahulu.');
    }
    $file = $_FILES['bukti_refund'] ?? null;
    if (!is_array($file)) {
        throw new DomainException('Foto bukti refund wajib diunggah.');
    }

    $koneksi->begin_transaction();
    $transaksi = true;
    $data = pbRows($koneksi, "SELECT f.id_refund, f.id_pembayaran,
            f.status_refund, f.nominal, p.nominal AS nominal_bayar,
            p.status_pembayaran, r.id_reservasi, r.kode_booking, r.status_reservasi
        FROM refund f JOIN pembayaran p ON p.id_pembayaran = f.id_pembayaran
        JOIN reservasi r ON r.id_reservasi = p.id_reservasi
        WHERE f.id_refund = ? FOR UPDATE", 'i', [$id]);
    $refund = $data[0] ?? null;
    if (!$refund || $refund['status_refund'] !== 'diproses') {
        throw new DomainException('Refund tidak ditemukan atau telah diproses.');
    }
    if ($refund['status_pembayaran'] !== 'berhasil'
        || !in_array($refund['status_reservasi'], ['ditolak_admin', 'cancelled'], true)
        || (int)$refund['nominal'] !== (int)$refund['nominal_bayar']) {
        throw new DomainException('Data reservasi atau nominal refund tidak sesuai.');
    }
    $namaFoto = refundSimpanFoto($file);
    $waktu = date('Y-m-d H:i:s');
    $idAdmin = (int)$admin['id_pengguna'];
    $stmt = pbQuery($koneksi, "UPDATE refund SET status_refund = 'berhasil',
        bukti_refund = ?, diselesaikan_pada = ?, dikonfirmasi_oleh = ?,
        catatan_konfirmasi = ? WHERE id_refund = ? AND status_refund = 'diproses'",
        'ssisi', [$namaFoto, $waktu, $idAdmin, $catatan, $id]);
    if ($stmt->affected_rows !== 1) {
        $stmt->close();
        throw new DomainException('Status refund berubah. Muat ulang halaman.');
    }
    $stmt->close();
    $stmt = pbQuery($koneksi, "UPDATE pembayaran SET status_refund = 'berhasil',
        keterangan_refund = ? WHERE id_pembayaran = ?",
        'si', ['Refund simulasi dikonfirmasi admin.', (int)$refund['id_pembayaran']]);
    $stmt->close();
    pbLog($koneksi, $idAdmin, (int)$refund['id_reservasi'], 'konfirmasi_refund',
        'Refund simulasi #' . $id . ' untuk ' . $refund['kode_booking'] . ' dikonfirmasi berhasil.', $waktu);
    $commitDimulai = true;
    $koneksi->commit();
    $transaksi = false;
} catch (Throwable $e) {
    $rollbackOK = true;
    if ($transaksi) {
        try { $koneksi->rollback(); } catch (Throwable $err) {
            $rollbackOK = false;
            error_log($err->getMessage());
        }
    }
    // Bila commit gagal dengan hasil tak pasti, jangan hapus file yang mungkin sudah direferensikan DB.
    if ($namaFoto !== null && !$commitDimulai && $rollbackOK) {
        try { @unlink(refundPath($namaFoto)); } catch (Throwable $err) { error_log($err->getMessage()); }
    }
    if (!$e instanceof DomainException) { error_log($e->getMessage()); }
    pbKembali('error', $e instanceof DomainException ? $e->getMessage() : 'Refund belum dapat dikonfirmasi. Periksa status lalu coba lagi.');
}
$_SESSION['tab_refund_admin'] = 'refund';
pbKembali('berhasil', 'Refund ' . $refund['kode_booking'] . ' berhasil dikonfirmasi.');
