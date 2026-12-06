<?php
declare(strict_types=1);

// Penyimpanan di luar DocumentRoot Apache, bukan di assets publik.
function refundFolder(bool $buat = false): string
{
    $doc = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    if ($doc === false || $doc === '' || dirname($doc) === $doc) {
        throw new RuntimeException('DocumentRoot tidak valid.');
    }
    $folder = dirname($doc) . DIRECTORY_SEPARATOR . 'campora-private'
        . DIRECTORY_SEPARATOR . 'refund';
    if ($buat && !is_dir($folder) && !mkdir($folder, 0700, true) && !is_dir($folder)) {
        throw new RuntimeException('Folder bukti tidak dapat dibuat.');
    }
    $real = realpath($folder);
    $norm = static fn(string $p): string => strtolower(rtrim(str_replace('\\', '/', $p), '/'));
    if ($real === false || !is_dir($real)
        || $norm($real) === $norm($doc)
        || str_starts_with($norm($real), $norm($doc) . '/')) {
        throw new RuntimeException('Penyimpanan bukti privat tidak tersedia.');
    }
    return $real;
}

function refundSimpanFoto(array $file): string
{
    if (($file['error'] ?? null) !== UPLOAD_ERR_OK
        || !is_string($file['tmp_name'] ?? null)
        || !is_uploaded_file($file['tmp_name'])) {
        throw new DomainException('Foto bukti wajib diunggah (maksimal 2 MB).');
    }
    $tmp = $file['tmp_name'];
    $size = filesize($tmp);
    if ($size === false || $size < 1 || $size > 2 * 1024 * 1024) {
        throw new DomainException('Ukuran foto maksimal 2 MB.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    $info = @getimagesize($tmp);
    $ext = match ($mime) {
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        default => null,
    };
    if ($ext === null || !$info || ($info['mime'] ?? '') !== $mime) {
        throw new DomainException('Bukti harus berupa foto JPG, JPEG atau PNG yang valid.');
    }
    if ($info[0] > 10000 || $info[1] > 10000) {
        throw new DomainException('Dimensi foto terlalu besar.');
    }
    $nama = bin2hex(random_bytes(24)) . '.' . $ext;
    $path = refundFolder(true) . DIRECTORY_SEPARATOR . $nama;
    if (!move_uploaded_file($tmp, $path)) {
        throw new RuntimeException('Foto bukti gagal disimpan.');
    }
    return $nama;
}

function refundPath(string $nama): string
{
    if (!preg_match('/\A[a-f0-9]{48}\.(jpg|png)\z/', $nama)) {
        throw new RuntimeException('Nama bukti tidak valid.');
    }
    $folder = refundFolder();
    $path = $folder . DIRECTORY_SEPARATOR . $nama;
    if (is_link($path) || !is_file($path)) {
        throw new RuntimeException('Bukti tidak ditemukan.');
    }
    return $path;
}
