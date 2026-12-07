<?php
declare(strict_types=1);

// Jangan mengirim HTML atau pesan kesalahan ke stream dokumen.
$stExportMode = true;
require __DIR__ . '/_data.php';

header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

function exFail(string $message, int $status = 500): never
{
    http_response_code($status);
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!doctype html><html lang="id"><meta charset="utf-8"><title>Unduh laporan CAMPORA</title>'
        . '<body style="font:16px Arial;padding:32px;background:#f7eee6;color:#172636">'
        . '<h1>Unduh laporan belum berhasil</h1><p>' . stEscape($message) . '</p>'
        . '<p><a href="index.php">Kembali ke Statistik</a></p></body></html>';
    exit;
}

if ($errorFilter !== '') {
    exFail('Periode tidak valid. Terapkan filter yang benar terlebih dahulu.', 400);
}
if ($gagalMemuat) {
    exFail('Data laporan belum lengkap. Silakan coba kembali.');
}
if (!is_file($root . '/vendor/autoload.php')) {
    exFail('Library export belum terpasang. Jalankan composer require dompdf/dompdf phpoffice/phpspreadsheet di folder utama CAMPORA.');
}
require_once $root . '/vendor/autoload.php';

function exLabel(?string $value): string
{
    if ($value === null || $value === '') return '-';
    return match ($value) {
        'confirmed' => 'Disetujui', 'cancelled' => 'Dibatalkan',
        'ditolak_admin' => 'Ditolak admin',
        default => ucfirst(str_replace('_', ' ', $value)),
    };
}

function exDate(?string $value, bool $withTime = true): string
{
    if (!$value) return '-';
    return (new DateTimeImmutable($value))->format($withTime ? 'd/m/Y H:i:s' : 'd/m/Y');
}

// Struktur yang sama digunakan oleh PDF dan Excel. Kolom uang selalu integer.
function exSection(string $name, string $title, string $note, array $headers, array $rows, array $money = []): array
{
    return compact('name', 'title', 'note', 'headers', 'rows', 'money');
}

$exPrinted = (new DateTimeImmutable())->format('d/m/Y H:i:s') . ' WIB';
$exAdmin = (string) ($adminStatistik['nama'] ?? 'Admin CAMPORA');
$exBaseName = 'CAMPORA_Rekap_' . $awalForm . '_sampai_' . $akhirForm;
$exSections = [];

$exSections[] = exSection('Ringkasan', 'Ringkasan keuangan',
    'Penerimaan bersih = pembayaran berhasil + ganti rugi uang selesai - refund berhasil. Bukan laba; denda yang dikenakan dan biaya operasional tidak dimasukkan. Semua nominal dalam rupiah.',
    ['Indikator', 'Nilai (Rp)'], [
        ['Pembayaran masuk', $totalPembayaran],
        ['Ganti rugi uang diterima', $totalGantiRugi],
        ['Refund berhasil', $totalRefund],
        ['Penerimaan kas bersih', $penerimaanBersih],
        ['Kewajiban refund saat ini (semua tanggal)', $refundPending],
    ], [1]);

$statusRows = [['Total pesanan dalam periode', $totalPesanan]];
foreach ($daftarStatus as $status) {
    $statusRows[] = [$status['label'], (int) $status['jumlah']];
}
$statusRows[] = ['Jumlah refund diproses saat ini (semua tanggal)', $jumlahRefundPending];
$statusRows[] = ['Refund berhasil tanpa tanggal (semua tanggal; dikecualikan)', $refundTanpaTanggal];
$statusRows[] = ['Ganti rugi selesai tanpa tanggal (semua tanggal; dikecualikan)', $gantiRugiTanpaTanggal];
$exSections[] = exSection('Status pesanan', 'Ringkasan penyewaan',
    'Pesanan berdasarkan waktu dibuat; status merupakan kondisi terkini, bukan status historis pada akhir periode.',
    ['Indikator', 'Jumlah'], $statusRows);

$rows = [];
foreach ($rekap as $r) {
    $rows[] = [$r['label'], (int)$r['pesanan'], (int)$r['pembayaran'], (int)$r['ganti_rugi'], (int)$r['refund'], (int)($r['pembayaran'] + $r['ganti_rugi'] - $r['refund'])];
}
$rows[] = ['TOTAL PERIODE', $totalPesanan, $totalPembayaran, $totalGantiRugi, $totalRefund, $penerimaanBersih];
$exSections[] = exSection('Rekap keuangan', 'Rekap keuangan per ' . $namaKelompok,
    'Tanggal penerimaan mengikuti pembayaran berhasil dan penyelesaian ganti rugi; pengeluaran mengikuti penyelesaian refund. Seluruh nominal dalam rupiah.',
    ['Periode','Pesanan','Pembayaran','Ganti rugi','Refund','Kas bersih'], $rows, [2,3,4,5]);

$rows = [];
foreach ($stDetailExport['reservasi'] as $r) {
    $rows[] = [$r['kode_booking'], exDate($r['dibuat_pada']), exDate($r['tanggal_mulai'], false), exDate($r['tanggal_akhir'], false), exLabel($r['status_reservasi']), (int)$r['total_sewa']];
}
$exSections[] = exSection('Reservasi', 'Rincian reservasi',
    'Berdasarkan tanggal dibuat. Total sewa adalah nilai pesanan, bukan jumlah kas yang diterima.',
    ['Kode booking','Dibuat','Mulai sewa','Akhir sewa','Status','Total sewa (Rp)'], $rows, [5]);

$rows = [];
foreach ($stDetailExport['pembayaran'] as $r) {
    $rows[] = [$r['kode_booking'], $r['referensi_qris'], exLabel($r['status_pembayaran']), exDate($r['dibuat_pada']), exDate($r['dibayar_pada']), (int)$r['nominal'], $r['status_pembayaran'] === 'berhasil' ? (int)$r['nominal'] : 0];
}
$exSections[] = exSection('Pembayaran', 'Rincian pembayaran',
    'Pembayaran berhasil mengikuti tanggal bayar; pembayaran lainnya mengikuti tanggal pembuatan reservasi. Hanya pembayaran berhasil masuk kas.',
    ['Kode booking','Referensi QRIS','Status','Dibuat','Dibayar','Nominal (Rp)','Kas masuk (Rp)'], $rows, [5,6]);

$rows = [];
foreach ($stDetailExport['refund'] as $r) {
    $rows[] = [$r['kode_booking'], exLabel($r['sumber_refund']), exLabel($r['status_refund']), exDate($r['diproses_pada']), exDate($r['diselesaikan_pada']), (int)$r['nominal'], $r['status_refund'] === 'berhasil' ? (int)$r['nominal'] : 0];
}
$exSections[] = exSection('Refund', 'Rincian refund',
    'Refund berhasil mengikuti tanggal penyelesaian; status lain mengikuti tanggal diproses. Saldo kewajiban semua tanggal terdapat di ringkasan.',
    ['Kode booking','Sumber','Status','Diproses','Selesai','Nominal (Rp)','Kas keluar (Rp)'], $rows, [5,6]);

$rows = [];
foreach ($stDetailExport['denda'] as $r) {
    $rows[] = [$r['kode_booking'], exDate($r['batas_kembali']), exDate($r['waktu_akhir_denda']), exLabel($r['status_pengembalian']), (int)$r['total_denda']];
}
$exSections[] = exSection('Denda', 'Denda keterlambatan tercatat',
    'Berdasarkan waktu akhir penghitungan denda. Nominal adalah denda yang dikenakan, bukan penerimaan kas terverifikasi.',
    ['Kode booking','Batas kembali','Waktu akhir denda','Status pengembalian','Denda (Rp)'], $rows, [4]);

$rows = [];
foreach ($rincianGantiRugi as $r) {
    $rows[] = [$r['kode_booking'], $r['nama_alat'], $r['kode_unit'], exLabel($r['jenis_masalah']), exDate($r['diselesaikan_pada']), (int)$r['nominal']];
}
$exSections[] = exSection('Ganti rugi', 'Ganti rugi kerusakan / kehilangan',
    'Hanya penggantian uang berstatus selesai pada tanggal penyelesaian dalam periode. Penggantian barang, perbaikan dan uang belum selesai tidak masuk penerimaan.',
    ['Kode booking','Nama alat','Kode unit','Masalah','Selesai','Nominal (Rp)'], $rows, [5]);

$rows = [];
foreach ($stDetailExport['inventaris'] as $r) {
    $rows[] = [$r['nama_alat'], $r['nama_kategori'], (int)$r['aktif'] === 1 ? 'Aktif' : 'Nonaktif', (int)$r['total'], (int)$r['layak'], (int)$r['disewa'], (int)$r['diperiksa'], (int)$r['rusak'], (int)$r['hilang'], (int)$r['nonaktif']];
}
$exSections[] = exSection('Inventaris', 'Kondisi inventaris saat laporan dibuat',
    'Snapshot terkini, tidak mengikuti periode historis. Unit layak belum tentu tersedia karena alokasi reservasi. Unit nonaktif dihitung terpisah dari kondisi aktif.',
    ['Alat','Kategori','Katalog','Total unit','Layak','Disewa','Periksa','Rusak','Hilang','Nonaktif'], $rows);

$rows = [];
foreach ($alatTeratas as $i => $r) {
    $rows[] = [$i + 1, $r['nama_alat'], (int)$r['jumlah_unit'], (int)$r['jumlah_pesanan']];
}
$exSections[] = exSection('Produk terpopuler', 'Lima alat terpopuler',
    'Berdasarkan unit fisik yang diambil pada periode, termasuk unit penyusun paket; sama dengan statistik website.',
    ['Peringkat','Nama alat','Unit disewa','Jumlah pesanan'], $rows);
