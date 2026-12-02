<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

global $pdo;
if (!isset($pdo) || !($pdo instanceof PDO)) {
    require_once __DIR__ . '/config.php';
}

$auth = new Auth($pdo);
$auth->logout();

header("Location: login.php");
exit();