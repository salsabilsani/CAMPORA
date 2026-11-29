<?php
declare(strict_types=1);

if ($petugas['role'] === 'admin') {
    require dirname(__DIR__) . '/admin/sidebar.php';
} else {
    $judulSidebar = 'Operasional staff';
    $kelompokMenu = require dirname(__DIR__) . '/menu-operasional.php';

    require dirname(__DIR__) . '/tampilan-sidebar.php';
}