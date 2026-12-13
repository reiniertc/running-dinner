<?php
declare(strict_types=1);

// Achtergrondafbeelding; alleen voor bezoekers met toegang (zelfde sessie als de inschrijfpagina)
define('RD', true);
require __DIR__ . '/../lib/app.php';

start_session('rd_s');
$ext = (string)cfg('background');
$file = data_dir() . '/background.' . $ext;
if (!is_installed() || !in_array($ext, ['jpg', 'png'], true) || !is_file($file)
    || ($_SESSION['access'] ?? '') !== code_fingerprint()) {
    not_found();
}
session_write_close();
header('Content-Type: ' . ($ext === 'jpg' ? 'image/jpeg' : 'image/png'));
header('Content-Length: ' . filesize($file));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=3600');
header("Content-Security-Policy: default-src 'none'");
readfile($file);
