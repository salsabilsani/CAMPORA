<?php
declare(strict_types=1);

/*
 * Pemeriksaan login, peran, token, dan seluruh perubahan data
 * dilakukan oleh proses bersama.
 *
 * Redirect index.php tetap menuju halaman pemeriksaan staf,
 * mengikuti URL permintaan.
 */
$root = dirname(__DIR__, 3);

require $root
    . '/admin/penyewaan/pemeriksaan/proses_periksa.php';