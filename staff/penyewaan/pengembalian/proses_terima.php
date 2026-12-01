<?php
declare(strict_types=1);

/*
 * Gunakan proses penerimaan yang sama dengan admin.
 * Pemeriksaan login, peran, CSRF, unit, dan jam layanan
 * dilakukan oleh file proses tersebut.
 *
 * Pengalihan ke index.php tetap kembali ke halaman staf
 * karena URL permintaan berada di folder staf.
 */
$root = dirname(__DIR__, 3);

require $root
    . '/admin/penyewaan/pengembalian/proses_terima.php';