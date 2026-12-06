<?php

date_default_timezone_set('Asia/Jakarta');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once dirname(__DIR__) . '/koneksi.php';

require_once __DIR__ . '/pembayaran.php';

// Periksa pembayaran yang telah kedaluwarsa
// sebelum halaman mengambil data.

camporaBersihkanPembayaran($koneksi);