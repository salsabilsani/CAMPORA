<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/akses.php';
require_once dirname(__DIR__) . '/includes/refund.php';
$user = wajibRole($koneksi, ['admin', 'user']);
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($id === false || $id === null) { http_response_code(404); exit('Bukti tidak ditemukan.'); }
$idUser = (int)$user['id_pengguna'];
$admin = $user['role'] === 'admin' ? 1 : 0;
$stmt = $koneksi->prepare("SELECT f.bukti_refund FROM refund f
    JOIN pembayaran p ON p.id_pembayaran = f.id_pembayaran
    JOIN reservasi r ON r.id_reservasi = p.id_reservasi
    WHERE f.id_refund = ? AND f.status_refund = 'berhasil'
      AND (r.id_pengguna = ? OR ? = 1)");
$stmt->bind_param('iii', $id, $idUser, $admin);
$stmt->execute();
$data = $stmt->get_result()->fetch_assoc();
$stmt->close();
try {
    if (empty($data['bukti_refund'])) { throw new RuntimeException('Bukti tidak ditemukan.'); }
    $path = refundPath($data['bukti_refund']);
} catch (Throwable $e) { http_response_code(404); exit('Bukti tidak ditemukan.'); }
header('Content-Type: ' . (str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg'));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
header('Content-Disposition: inline; filename="bukti-refund-' . $id . (str_ends_with($path, '.png') ? '.png' : '.jpg') . '"');
readfile($path);
exit;
