<?php
declare(strict_types=1);

define('CAMPORA_PEMBATALAN_STAF', true);

$root = dirname(__DIR__, 3);

require_once $root
    . '/admin/penyewaan/pembatalan/_fungsi.php';

pbWajibPost();

$aksi = $_POST['aksi'] ?? null;

if (!is_string($aksi)) {
    pbKembali('error', 'Tindakan pembatalan tidak valid.');
}

switch ($aksi) {
    case 'terima':
        require $root
            . '/admin/penyewaan/pembatalan/proses_terima.php';
        break;

    case 'tolak':
        require $root
            . '/admin/penyewaan/pembatalan/proses_tolak.php';
        break;

    default:
        pbKembali('error', 'Tindakan pembatalan tidak dikenali.');
}

exit;