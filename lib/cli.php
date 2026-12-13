<?php
declare(strict_types=1);
// Commandline-hulp:  docker exec running-dinner php /var/www/lib/cli.php <commando>
//   token                 installatiecode tonen (alleen zolang niet geïnstalleerd)
//   reset-password <naam> nieuw willekeurig wachtwoord voor een organisator
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
define('RD', true);
require __DIR__ . '/app.php';

$cmd = $argv[1] ?? '';
if ($cmd === 'token') {
    if (is_installed()) { echo "Al geïnstalleerd.\n"; exit(0); }
    echo 'Running dinner installatiecode: ' . install_token() . "\n";
    exit(0);
}
if ($cmd === 'reset-password' && isset($argv[2])) {
    $s = settings();
    if (!isset($s['admins'][$argv[2]])) { fwrite(STDERR, "Onbekende organisator. Bekend: " . implode(', ', array_keys($s['admins'])) . "\n"); exit(1); }
    $pw = random_code(6) . '-' . random_code(6) . '-' . random_code(6);
    $s['admins'][$argv[2]] = password_hash($pw, PASSWORD_DEFAULT);
    settings($s);
    echo "Nieuw wachtwoord voor {$argv[2]}: $pw\n";
    exit(0);
}
fwrite(STDERR, "Gebruik: php cli.php token | reset-password <naam>\n");
exit(1);
