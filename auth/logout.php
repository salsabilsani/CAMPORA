<?php
require dirname(__DIR__) . '/includes/init.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_SESSION['auth_token']) ||
    !is_string($_POST['token'] ?? null) || !hash_equals($_SESSION['auth_token'], $_POST['token'])) {
    http_response_code(403);
    exit('Permintaan keluar tidak valid.');
}
$_SESSION = [];
session_destroy();
header('Location: ../index.php', true, 303);
exit;
