<?php
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$config = ['host' => '127.0.0.1', 'user' => 'root', 'password' => '', 'database' => 'campora', 'port' => 3306];
if (is_file(__DIR__ . '/config.local.php')) {
    $config = array_replace($config, require __DIR__ . '/config.local.php');
}
$koneksi = new mysqli($config['host'], $config['user'], $config['password'], $config['database'], $config['port']);
$koneksi->set_charset('utf8mb4');
$koneksi->query("SET time_zone = '+07:00'");
