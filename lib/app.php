<?php
declare(strict_types=1);

if (!defined('RD')) { http_response_code(403); exit; }


/* ---------- configuratie ---------- */
// Alle instellingen staan in de database (tabel kv, sleutel "settings") en worden via de
// installatiewizard / het beheerscherm gezet. Alleen infrastructuur komt uit omgevingsvariabelen.

date_default_timezone_set(getenv('TZ') ?: 'Europe/Amsterdam');

/**
 * Programma: lijst onderdelen in tijdvolgorde. mode = 'tafels' (deelnemers verdeeld over kookduo's)
 * of 'samen' (iedereen op één adres: verzorgd door een kookduo, of op de opgegeven locatie).
 */
function default_program(): array
{
    return [
        ['id' => 'aperitief', 'name' => 'Aperitief',          'time' => '19:00', 'mode' => 'samen',  'location' => '', 'size' => 0],
        ['id' => 'voor',      'name' => 'Voorgerecht',        'time' => '19:30', 'mode' => 'tafels', 'location' => '', 'size' => 6],
        ['id' => 'hoofd',     'name' => 'Hoofdgerecht',       'time' => '20:30', 'mode' => 'tafels', 'location' => '', 'size' => 6],
        ['id' => 'na',        'name' => 'Nagerecht',          'time' => '21:45', 'mode' => 'tafels', 'location' => '', 'size' => 6],
        ['id' => 'borrel',    'name' => 'Afsluitende borrel', 'time' => '22:30', 'mode' => 'samen',  'location' => '', 'size' => 0],
    ];
}

const FEATURE_ICONS = ['wat' => 'Vraagteken', 'wie' => 'Mensen', 'hoe' => 'Bestek', 'tijd' => 'Klok', 'glas' => 'Glas', 'huis' => 'Huis', 'hart' => 'Hart', 'info' => 'Info'];

/** Uitlegblokken op de landingspagina. Placeholders: {straten}, {max}, {rondes}. */
function default_features(): array
{
    return [
        ['icon' => 'wat', 'title' => 'Wat?', 'text' => 'Een avond lang eten bij de buren: {rondes} aan tafel, elke keer in een ander huis met ander gezelschap. Het gaat om de gezelligheid, niet om culinaire hoogstandjes.'],
        ['icon' => 'wie', 'title' => 'Voor wie?', 'text' => "Voor iedereen in {straten}. Je schrijft je in met z'n tweeën als kookduo: samen koken, apart dineren."],
        ['icon' => 'hoe', 'title' => 'Hoe?', 'text' => 'Jullie koken voor maximaal {max} personen, jezelf meegeteld. Bij de andere gangen zitten jullie aan verschillende tafels. Wie bij wie eet, hoor je pas op de avond zelf via de appgroep.'],
    ];
}

function fill_placeholders(string $text): string
{
    $tables = array_values(array_filter(program(), fn($i) => $i['mode'] === 'tafels'));
    $n = count($tables);
    return strtr($text, [
        '{straten}' => join_streets(cfg('streets') ?: []),
        '{max}'     => (string)($tables ? (int)$tables[0]['size'] : 6),
        '{rondes}'  => $n . ' ' . ($n === 1 ? 'ronde' : 'rondes'),
    ]);
}

/** Zet een programma uit een oudere versie (vaste sleutels) om naar de lijstvorm. */
function normalize_settings(array $c): array
{
    $p = $c['program'] ?? null;
    if (is_array($p) && isset($p['voor']) && !isset($p[0])) {
        $list = default_program();
        foreach ($list as &$it) {
            $it['time'] = $p[$it['id']] ?? $it['time'];
            if ($it['id'] === 'aperitief') $it['location'] = (string)($c['aperitief_location'] ?? '');
            if ($it['id'] === 'borrel') $it['location'] = (string)($c['borrel_location'] ?? '');
        }
        unset($it);
        $c['program'] = $list;
        $c['end_time'] = $p['einde'] ?? $c['end_time'];
    }
    unset($c['aperitief_location'], $c['borrel_location']);
    foreach ($c['program'] as &$it) $it['size'] = $it['mode'] === 'samen' ? 0 : max(3, min(20, (int)($it['size'] ?? 6)));
    unset($it);
    return $c;
}

function program(): array
{
    return cfg('program') ?: default_program();
}

/** id => naam van alle programmaonderdelen */
function courses(): array
{
    return array_column(program(), 'name', 'id');
}

function program_item(string $id): ?array
{
    foreach (program() as $it) if ($it['id'] === $id) return $it;
    return null;
}

function lc_first(string $s): string
{
    return function_exists('mb_strtolower') ? mb_strtolower(mb_substr($s, 0, 1)) . mb_substr($s, 1) : lcfirst($s);
}

function settings_defaults(): array
{
    return [
        'title'              => 'Running Dinner',
        'event_date'         => '',
        'deadline'           => '',
        'intro'              => "Samen met de buren eten in drie gangen, elke gang aan een andere tafel en met ander gezelschap. Elk kookduo verzorgt één gang bij zich thuis voor een aantal gasten; de andere twee gangen schuif je zelf ergens aan. Wie bij wie eet, hoor je pas op de avond zelf via de appgroep.",
        'streets'            => [],
        'program'            => default_program(),
        'end_time'           => '23:15',
        'show_program'       => true,
        'program_title'      => 'Het programma',
        'program_lead'       => 'Op de avond zelf lees je in de appgroep steeds tien minuten van tevoren waar je verwacht wordt.',
        'features_title'     => 'Eten doe je het beste samen',
        'features_lead'      => 'Elk kookduo verzorgt één onderdeel van de avond bij zich thuis. De rest van de avond schuif je zelf ergens anders aan, steeds bij andere buren.',
        'features'           => default_features(),
        'course_pref'        => true,
        'contact'            => '',
        'base_url'           => '',
        'split_partners'     => true,
        'background'         => '',      // '', 'jpg' of 'png'
        'admins'             => [],      // naam => password_hash
        'code_e'             => '',
        'code_t'             => '',
        'secret'             => '',
    ];
}

function settings(?array $replace = null): array
{
    static $c = null;
    if ($replace !== null) {
        kv_set('settings', json_encode($replace, JSON_UNESCAPED_UNICODE));
        $c = null;
    }
    if ($c === null) {
        $j = kv_get('settings');
        $c = normalize_settings(array_replace(settings_defaults(), $j ? (json_decode($j, true) ?: []) : []));
    }
    return $c;
}

function cfg(string $key)
{
    return settings()[$key] ?? null;
}

function is_installed(): bool
{
    return kv_get('settings') !== null && cfg('admins') && cfg('code_e') !== '' && cfg('code_t') !== '';
}

function data_dir(): string
{
    $dir = getenv('RD_DATA_DIR') ?: dirname(__DIR__) . '/data';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) { http_response_code(500); exit('Datamap niet schrijfbaar.'); }
    if (!is_writable($dir)) { http_response_code(500); exit('Datamap niet schrijfbaar.'); }
    return rtrim($dir, '/');
}

function trusted_proxies(): array
{
    $env = getenv('RD_TRUSTED_PROXIES');
    return $env !== false && $env !== '' ? array_map('trim', explode(',', $env)) : ['127.0.0.1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'];
}

function random_code(int $len = 10): string
{
    $abc = 'abcdefghjkmnpqrstuvwxyz23456789';   // zonder verwarrende tekens
    $s = '';
    for ($i = 0; $i < $len; $i++) $s .= $abc[random_int(0, strlen($abc) - 1)];
    return $s;
}

/** Eenmalige installatiecode: staat in data/install-token en in de containerlog. */
function install_token(): string
{
    $f = data_dir() . '/install-token';
    if (!is_file($f)) {
        $code = random_code(12);
        file_put_contents($f, $code, LOCK_EX);
        chmod($f, 0600);
        error_log('Running dinner installatiecode: ' . $code);
    }
    return trim((string)file_get_contents($f));
}

function share_url(): string
{
    return rtrim((string)cfg('base_url'), '/') . '/?e=' . rawurlencode((string)cfg('code_e')) . '&t=' . rawurlencode((string)cfg('code_t'));
}

/* ---------- database ---------- */

function db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    $pdo = new PDO('sqlite:' . data_dir() . '/runningdinner.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS registrations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name1 TEXT NOT NULL, name2 TEXT NOT NULL,
            street TEXT NOT NULL, number TEXT NOT NULL,
            diet1 TEXT NOT NULL DEFAULT '', diet2 TEXT NOT NULL DEFAULT '',
            phone1 TEXT NOT NULL DEFAULT '', phone2 TEXT NOT NULL DEFAULT '',
            course_pref TEXT NOT NULL DEFAULT '',
            remarks TEXT NOT NULL DEFAULT '',
            role TEXT NOT NULL DEFAULT 'kook',
            course TEXT NOT NULL DEFAULT '',
            edit_hash TEXT NOT NULL UNIQUE,
            created_at TEXT NOT NULL, updated_at TEXT NOT NULL)
        SQL);
    $pdo->exec('CREATE TABLE IF NOT EXISTS kv (k TEXT PRIMARY KEY, v TEXT NOT NULL)');
    return $pdo;
}

function kv_get(string $k): ?string
{
    $s = db()->prepare('SELECT v FROM kv WHERE k = ?');
    $s->execute([$k]);
    $v = $s->fetchColumn();
    return $v === false ? null : $v;
}

function kv_set(string $k, ?string $v): void
{
    if ($v === null) { db()->prepare('DELETE FROM kv WHERE k = ?')->execute([$k]); return; }
    db()->prepare('INSERT INTO kv (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v')->execute([$k, $v]);
}

function all_registrations(): array
{
    return db()->query('SELECT * FROM registrations ORDER BY id')->fetchAll();
}

function registration(int $id): ?array
{
    $s = db()->prepare('SELECT * FROM registrations WHERE id = ?');
    $s->execute([$id]);
    return $s->fetch() ?: null;
}

/* ---------- HTTP / sessie ---------- */

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

function send_headers(): string
{
    $nonce = base64_encode(random_bytes(16));
    header("Content-Security-Policy: default-src 'none'; style-src 'nonce-$nonce'; script-src 'nonce-$nonce'; img-src 'self' data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Cache-Control: no-store, private');
    if (is_https()) header('Strict-Transport-Security: max-age=31536000');
    return $nonce;
}

function start_session(string $name): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    $path = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
    session_name($name);
    session_set_cookie_params(['lifetime' => 0, 'path' => $path, 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
}

function self_path(): string
{
    return strtok($_SERVER['REQUEST_URI'] ?? '/', '?') ?: '/';
}

function redirect(string $url): void
{
    header('Location: ' . $url, true, 303);
    exit;
}

function not_found(): void
{
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><meta name="robots" content="noindex"><title>Niet gevonden</title><p>Niet gevonden.</p>';
    exit;
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/* ---------- rate limiting (per IP, bestandsgebaseerd) ---------- */

function ip_in(string $ip, string $cidr): bool
{
    if (strpos($cidr, '/') === false) return $ip === $cidr;
    [$net, $bits] = explode('/', $cidr);
    $a = @inet_pton($ip); $b = @inet_pton($net);
    if ($a === false || $b === false || strlen($a) !== strlen($b)) return false;
    $bits = (int)$bits; $bytes = intdiv($bits, 8); $rest = $bits % 8;
    if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) return false;
    if ($rest === 0) return true;
    $mask = chr((0xFF << (8 - $rest)) & 0xFF);
    return (($a[$bytes] & $mask) === ($b[$bytes] & $mask));
}

/** Echte client-IP: X-Forwarded-For alleen volgen als de directe verbinding van een vertrouwde proxy komt. */
function client_ip(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0';
    $trusted = trusted_proxies();
    $isTrusted = fn(string $x) => (bool)array_filter($trusted, fn($c) => ip_in($x, $c));
    if ($isTrusted($ip) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $hops = array_reverse(array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])));
        foreach ($hops as $h) {
            if (!filter_var($h, FILTER_VALIDATE_IP)) break;
            $ip = $h;
            if (!$isTrusted($h)) break;
        }
    }
    return $ip;
}

function rl_file(string $bucket): string
{
    $ip = client_ip();
    return data_dir() . '/rl_' . $bucket . '_' . substr(hash('sha256', $ip . cfg('secret')), 0, 24) . '.json';
}

function rl_hits(string $bucket, int $window): array
{
    $f = rl_file($bucket);
    $hits = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    $now = time();
    return array_values(array_filter($hits, fn($t) => is_int($t) && $t > $now - $window));
}

function rl_blocked(string $bucket, int $max, int $window): bool
{
    return count(rl_hits($bucket, $window)) >= $max;
}

function rl_fail(string $bucket, int $window): void
{
    $hits = rl_hits($bucket, $window);
    $hits[] = time();
    file_put_contents(rl_file($bucket), json_encode($hits), LOCK_EX);
    usleep(400000); // vertraagt brute force
}

/* ---------- toegang deelnemers: dubbele code in URL ---------- */

function code_fingerprint(): string
{
    return substr(hash('sha256', cfg('code_e') . '|' . cfg('code_t') . '|' . cfg('secret')), 0, 16);
}

/**
 * Toegang via ?e=..&t=.. (gedeelde codes uit de straatapp).
 * Geldige toegang -> sessie + redirect naar schone URL zonder codes. Ongeldig -> 404.
 */
function gate_public(): void
{
    start_session('rd_s');
    if (!is_installed()) not_found();
    $hasParams = isset($_GET['e']) || isset($_GET['t']);

    if ($hasParams) {
        if (rl_blocked('gate', 10, 3600)) { http_response_code(429); exit('Te veel pogingen. Probeer het later opnieuw.'); }
        $e = $_GET['e'] ?? null; $t = $_GET['t'] ?? null;
        $ok = false;

        if (is_string($e) && is_string($t) && is_installed()) {
            $okE = hash_equals((string)cfg('code_e'), $e);
            $okT = hash_equals((string)cfg('code_t'), $t);
            $ok = $okE && $okT;
        }
        if (!$ok) { rl_fail('gate', 3600); not_found(); }

        session_regenerate_id(true);
        $_SESSION['access'] = code_fingerprint();
        redirect(self_path());
    }

    if (($_SESSION['access'] ?? '') !== code_fingerprint()) not_found();
}

/* ---------- CSRF ---------- */

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function csrf_check(): void
{
    $t = $_POST['csrf'] ?? null;
    if (!is_string($t) || !hash_equals($_SESSION['csrf'] ?? '', $t)) {
        http_response_code(400);
        exit('Sessie verlopen. Ga terug en herlaad de pagina.');
    }
}

/* ---------- domein ---------- */

function registration_open(): bool
{
    if ((string)cfg('deadline') === '') return true;
    return new DateTimeImmutable() <= new DateTimeImmutable((string)cfg('deadline'));
}

function deadline_label(): string
{
    if ((string)cfg('deadline') === '') return '';
    $d = new DateTimeImmutable((string)cfg('deadline'));
    $days = ['zondag', 'maandag', 'dinsdag', 'woensdag', 'donderdag', 'vrijdag', 'zaterdag'];
    $months = ['', 'januari', 'februari', 'maart', 'april', 'mei', 'juni', 'juli', 'augustus', 'september', 'oktober', 'november', 'december'];
    return $days[(int)$d->format('w')] . ' ' . $d->format('j') . ' ' . $months[(int)$d->format('n')] . ' ' . $d->format('Y') . ' om ' . $d->format('H:i') . ' uur';
}

function join_streets(array $streets): string
{
    $streets = array_values($streets);
    if (count($streets) <= 1) return $streets[0] ?? 'de buurt';
    $last = array_pop($streets);
    return implode(', ', $streets) . ' en ' . $last;
}

function addr(array $r): string
{
    return $r['street'] . ' ' . $r['number'];
}

function str_len(string $s): int
{
    return function_exists('mb_strlen') ? mb_strlen($s) : strlen($s);
}

/** Valideert POST-data. Geeft [schone waarden, fouten]. */
function validate_registration(array $in, ?int $ownId): array
{
    $v = [];
    $err = [];
    $txt = fn(string $k) => trim(preg_replace('/\s+/u', ' ', (string)($in[$k] ?? '')) ?? '');

    foreach (['name1' => 'Naam deelnemer 1', 'name2' => 'Naam deelnemer 2'] as $k => $label) {
        $v[$k] = $txt($k);
        if ($v[$k] === '' || str_len($v[$k]) > 60) $err[] = "$label is verplicht (max. 60 tekens).";
    }
    $v['street'] = (string)($in['street'] ?? '');
    if (!in_array($v['street'], cfg('streets'), true)) $err[] = 'Kies een straat.';
    $v['number'] = strtoupper($txt('number'));
    if (!preg_match('/^\d{1,4}(\s?[A-Z]{1,2}|[-\s]\d{1,4})?$/', $v['number'])) $err[] = 'Vul een geldig huisnummer in.';
    foreach (['diet1', 'diet2'] as $k) {
        $v[$k] = $txt($k);
        if (str_len($v[$k]) > 300) $err[] = 'Dieetwensen: max. 300 tekens per persoon.';
    }
    foreach (['phone1', 'phone2'] as $k) {
        $v[$k] = $txt($k);
        if ($v[$k] !== '' && !preg_match('/^[0-9 +\-()]{8,20}$/', $v[$k])) $err[] = 'Vul een geldig telefoonnummer in (of laat leeg).';
    }
    $v['course_pref'] = (string)($in['course_pref'] ?? '');
    if (!cfg('course_pref') || !array_key_exists($v['course_pref'], courses())) $v['course_pref'] = '';
    $v['remarks'] = trim((string)($in['remarks'] ?? ''));
    if (str_len($v['remarks']) > 1000) $err[] = 'Opmerkingen: max. 1000 tekens.';
    if (empty($in['consent'])) $err[] = 'Geef toestemming voor het gebruik van jullie gegevens.';

    if (!$err) {
        $s = db()->prepare('SELECT id FROM registrations WHERE street = ? AND number = ? AND id != ?');
        $s->execute([$v['street'], $v['number'], $ownId ?? 0]);
        if ($s->fetchColumn()) $err[] = 'Dit adres is al aangemeld. Gebruik jullie persoonlijke wijzigingslink of neem contact op met de organisatie.';
    }
    return [$v, $err];
}

/* ---------- layout ---------- */

function page(string $title, string $body, string $nonce, bool $bg = false): void
{
    header('Content-Type: text/html; charset=utf-8');
    $css = <<<CSS
:root{--fg:#1d1d1f;--mut:#6e6e73;--bg:#fafaf7;--card:#fff;--acc:#8a2b2b;--line:#e3e1da}
*{box-sizing:border-box}body{margin:0;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif;color:var(--fg);background:var(--bg)}
main{max-width:760px;margin:0 auto;padding:24px 16px 64px}main.wide{max-width:1200px}
h1{font-size:1.8rem;margin:.2em 0}h2{font-size:1.2rem;margin:1.6em 0 .5em}
.card{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:18px;margin:14px 0}
label{display:block;font-weight:600;margin:12px 0 4px}.hint{font-weight:400;color:var(--mut);font-size:.9em}
input[type=text],input[type=tel],input[type=password],select,textarea{width:100%;padding:9px 10px;border:1px solid #cfccc3;border-radius:6px;font:inherit;background:#fff}
textarea{min-height:80px}.row{display:grid;grid-template-columns:1fr 1fr;gap:12px}.row3{display:grid;grid-template-columns:2fr 1fr;gap:12px}
@media(max-width:560px){.row,.row3{grid-template-columns:1fr}}
button,.btn{display:inline-block;background:var(--acc);color:#fff;border:0;border-radius:6px;padding:10px 16px;font:inherit;font-weight:600;cursor:pointer;text-decoration:none}
button.sec{background:#fff;color:var(--acc);border:1px solid var(--acc)}button.small{padding:4px 10px;font-size:.85em}
.err{background:#fdecec;border:1px solid #f1b5b5;padding:10px 14px;border-radius:6px}.ok{background:#eaf6ec;border:1px solid #a9d8b1;padding:10px 14px;border-radius:6px}
.warn{background:#fff6e0;border:1px solid #f0d08a;padding:10px 14px;border-radius:6px}
table{border-collapse:collapse;width:100%}td,th{border-bottom:1px solid var(--line);padding:6px 8px;text-align:left;vertical-align:top;font-size:.92em}
.prog td:first-child{width:80px;font-variant-numeric:tabular-nums;font-weight:600}
.hp{position:absolute;left:-9999px}.mut{color:var(--mut)}code,.mono{font-family:ui-monospace,Menlo,monospace;font-size:.9em;word-break:break-all}
nav a{margin-right:14px;color:var(--acc);font-weight:600}pre{white-space:pre-wrap;background:#f4f3ee;padding:12px;border-radius:6px}
[hidden]{display:none!important}.inline{display:inline}.scroll{overflow-x:auto}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:12px}
fieldset{border:1px solid var(--line);border-radius:8px;padding:6px 14px 14px;margin:14px 0}legend{font-weight:700;padding:0 6px}
.prog-grid{display:grid;grid-template-columns:2fr 1fr 2fr 1fr;gap:10px}input[type=number]{width:100%;padding:9px 10px;border:1px solid #cfccc3;border-radius:6px;font:inherit}@media(max-width:560px){.prog-grid{grid-template-columns:1fr}}.prog-row{margin:10px 0;padding:6px 14px 10px}
CSS;
    if ($bg) $css .= "\nbody{background:#2b2b2b url('bg.php') center/cover fixed}main{background:rgba(250,250,247,.55);-webkit-backdrop-filter:blur(10px);backdrop-filter:blur(10px);border-radius:14px;margin:24px auto 40px;box-shadow:0 8px 30px rgba(0,0,0,.25)}.card{background:rgba(255,255,255,.62)}input[type=text],input[type=tel],select,textarea{background:rgba(255,255,255,.85)}";
    echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow"><title>' . h($title) . '</title>'
        . '<style nonce="' . h($nonce) . '">' . $css . '</style></head><body>' . $body . '</body></html>';
}

function program_rows(): array
{
    $rows = [];
    foreach (program() as $it) {
        $where = $it['mode'] === 'tafels' ? 'aan tafel bij een van de kookduo\'s' : ($it['location'] !== '' ? $it['location'] : 'gezamenlijk; de locatie hoor je via de appgroep');
        $rows[] = [$it['time'], $it['name'], $where];
    }
    $rows[] = [(string)cfg('end_time'), 'Einde', 'rond deze tijd sluiten we af'];
    return $rows;
}
