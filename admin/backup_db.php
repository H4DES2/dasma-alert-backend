<?php
session_start();
require_once '../php/config.php';
require_once '../php/auth.php';

if (!isset($auth) || !($auth instanceof Auth)) {
    $auth = new Auth($pdo);
}
if (!$auth->isSuperAdmin()) {
    die("Unauthorized Access.");
}

$tables = $pdo->query("SELECT tablename FROM pg_tables WHERE schemaname = 'public' ORDER BY tablename ASC")->fetchAll(PDO::FETCH_COLUMN);

$sqlScript  = "-- CDRRMO Command Center Database Backup (PostgreSQL)\n";
$sqlScript .= "-- Generated: " . date('Y-m-d H:i:s') . "\n\n";
$sqlScript .= "BEGIN;\n\n";

foreach ($tables as $table) {
    $quotedTable = '"' . str_replace('"', '""', $table) . '"';
    $sqlScript .= "\n-- Data for table {$quotedTable}\n";

    $stmt = $pdo->query("SELECT * FROM {$quotedTable}");
    if (!$stmt) continue;

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $cols = array_map(fn($c) => '"' . str_replace('"', '""', $c) . '"', array_keys($row));
        $values = [];
        foreach ($row as $val) {
            if ($val === null) {
                $values[] = 'NULL';
            } elseif (is_bool($val)) {
                $values[] = $val ? 'TRUE' : 'FALSE';
            } else {
                $values[] = $pdo->quote((string)$val);
            }
        }
        $sqlScript .= "INSERT INTO {$quotedTable} (" . implode(', ', $cols) . ") VALUES (" . implode(', ', $values) . ");\n";
    }
    $sqlScript .= "\n";
}

$sqlScript .= "\nCOMMIT;\n";

if (!empty($sqlScript)) {
    $backup_file_name = 'CDRRMO_Database_Backup_' . date('Y-m-d_H-i-s') . '.sql';
    header('Content-Type: application/octet-stream');
    header('Content-Transfer-Encoding: Binary');
    header('Content-Disposition: attachment; filename="' . $backup_file_name . '"');
    echo $sqlScript;
    exit;
} else {
    echo "Error generating backup.";
}
