<?php
declare(strict_types=1);

if (!defined('RD')) { http_response_code(403); exit; }

/* ---------- achtergrondafbeelding: valideren en metadata (GPS e.d.) verwijderen ---------- */

const BG_MAX_BYTES = 5 * 1024 * 1024;

/** Leest de EXIF-oriëntatie (1-8) uit een APP1-payload, of 0. */
function exif_orientation(string $p): int
{
    if (substr($p, 0, 6) !== "Exif\0\0") return 0;
    $t = substr($p, 6);
    if (strlen($t) < 8) return 0;
    $le = substr($t, 0, 2) === 'II';
    $u16 = fn(int $o) => $o + 2 <= strlen($t) ? unpack($le ? 'v' : 'n', substr($t, $o, 2))[1] : 0;
    $u32 = fn(int $o) => $o + 4 <= strlen($t) ? unpack($le ? 'V' : 'N', substr($t, $o, 4))[1] : 0;
    $ifd = $u32(4);
    $cnt = $u16($ifd);
    for ($k = 0; $k < $cnt && $k < 200; $k++) {
        $e = $ifd + 2 + 12 * $k;
        if ($u16($e) === 0x0112) { $v = $u16($e + 8); return $v >= 1 && $v <= 8 ? $v : 0; }
    }
    return 0;
}

/** Minimale EXIF met alleen de oriëntatie, zodat telefoonfoto's niet gedraaid getoond worden. */
function exif_minimal(int $orientation): string
{
    $tiff = "II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVvv', 0x0112, 3, 1, $orientation, 0) . pack('V', 0);
    $payload = "Exif\0\0" . $tiff;
    return "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;
}

function strip_jpeg(string $d): ?string
{
    if (substr($d, 0, 2) !== "\xFF\xD8") return null;
    $out = "\xFF\xD8";
    $orientation = 0;
    $i = 2; $n = strlen($d); $exifWritten = false;
    while ($i + 4 <= $n) {
        if ($d[$i] !== "\xFF") return null;
        $m = ord($d[$i + 1]);
        if ($m === 0xFF) { $i++; continue; }
        if ($m === 0x01 || ($m >= 0xD0 && $m <= 0xD7)) { $out .= substr($d, $i, 2); $i += 2; continue; }
        $len = unpack('n', substr($d, $i + 2, 2))[1];
        if ($len < 2 || $i + 2 + $len > $n) return null;
        if ($m === 0xDA) {                                    // start of scan: rest is beelddata
            if ($orientation > 1 && !$exifWritten) $out .= exif_minimal($orientation);
            return $out . substr($d, $i);
        }
        if ($m === 0xE1) $orientation = $orientation ?: exif_orientation(substr($d, $i + 4, $len - 2));
        $drop = ($m >= 0xE1 && $m <= 0xEF && $m !== 0xE2) || $m === 0xFE;   // APP1-15 (behalve ICC-profiel) en commentaar
        if (!$drop) $out .= substr($d, $i, 2 + $len);
        if ($m === 0xE0 && $orientation > 1 && !$exifWritten) { $out .= exif_minimal($orientation); $exifWritten = true; }
        $i += 2 + $len;
    }
    return null;
}

function strip_png(string $d): ?string
{
    $sig = "\x89PNG\r\n\x1a\n";
    if (substr($d, 0, 8) !== $sig) return null;
    $out = $sig; $i = 8; $n = strlen($d);
    while ($i + 12 <= $n) {
        $len = unpack('N', substr($d, $i, 4))[1];
        $type = substr($d, $i + 4, 4);
        if ($i + 12 + $len > $n) return null;
        if (!in_array($type, ['tEXt', 'iTXt', 'zTXt', 'eXIf', 'tIME'], true)) $out .= substr($d, $i, 12 + $len);
        $i += 12 + $len;
        if ($type === 'IEND') return $out;
    }
    return null;
}

/** Verwerkt een upload. Geeft [extensie, null] of [null, foutmelding]. */
function store_background(array $file): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return [null, ($file['error'] ?? 0) === UPLOAD_ERR_INI_SIZE || ($file['error'] ?? 0) === UPLOAD_ERR_FORM_SIZE
            ? 'Afbeelding is te groot (max. 5 MB).' : 'Upload mislukt.'];
    }
    if (!is_uploaded_file($file['tmp_name']) || filesize($file['tmp_name']) > BG_MAX_BYTES) return [null, 'Afbeelding is te groot (max. 5 MB).'];
    $data = (string)file_get_contents($file['tmp_name']);
    $info = @getimagesizefromstring($data);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) return [null, 'Alleen JPEG of PNG.'];
    if ($info[0] > 10000 || $info[1] > 10000 || $info[0] < 200 || $info[1] < 200) return [null, 'Afmetingen moeten tussen 200 en 10.000 pixels liggen.'];
    $ext = $info[2] === IMAGETYPE_JPEG ? 'jpg' : 'png';
    $clean = $ext === 'jpg' ? strip_jpeg($data) : strip_png($data);
    if ($clean === null || !@getimagesizefromstring($clean)) return [null, 'Afbeelding kon niet verwerkt worden.'];
    foreach (['jpg', 'png'] as $x) @unlink(data_dir() . "/background.$x");
    file_put_contents(data_dir() . "/background.$ext", $clean, LOCK_EX);
    return [$ext, null];
}

/* ---------- formulier instellingen (installatie en beheer) ---------- */

function settings_form(array $s, bool $install, string $action): string
{
    $v = fn(string $k) => h((string)($s[$k] ?? ''));
    $p = $s['program'];
    $o = '<form method="post" enctype="multipart/form-data" class="card">' . csrf_field()
        . '<input type="hidden" name="action" value="' . h($action) . '">'
        . '<input type="hidden" name="MAX_FILE_SIZE" value="' . BG_MAX_BYTES . '">';

    if ($install) {
        $o .= '<fieldset><legend>Installatiecode</legend><p class="hint">Staat in de containerlog: <code>docker logs running-dinner</code></p>'
            . '<input type="text" name="token" autocomplete="off" required></fieldset>';
    }

    $o .= '<fieldset><legend>Algemeen</legend>'
        . '<label>Titel</label><input type="text" name="title" maxlength="80" required value="' . $v('title') . '">'
        . '<div class="row"><div><label>Datum van de avond <span class="hint">(zoals getoond, bijv. "zaterdag 13 maart 2027")</span></label><input type="text" name="event_date" maxlength="60" value="' . $v('event_date') . '"></div>'
        . '<div><label>Inschrijven kan tot</label><input type="datetime-local" name="deadline" value="' . h(str_replace(' ', 'T', (string)$s['deadline'])) . '"></div></div>'
        . '<label>Introductietekst</label><textarea name="intro" maxlength="2000">' . $v('intro') . '</textarea>'
        . '<label>Contactregel <span class="hint">(onderaan de pagina, bijv. "Vragen? Bel Anna of Bram")</span></label><input type="text" name="contact" maxlength="200" value="' . $v('contact') . '">'
        . '<label>Publieke adres van de site <span class="hint">(voor de deellink en de persoonlijke wijzigingslinks)</span></label><input type="text" name="base_url" maxlength="200" required value="' . $v('base_url') . '">'
        . '</fieldset>';

    $o .= '<fieldset><legend>Straten</legend><p class="hint">Eén straat per regel; deelnemers kiezen hieruit.</p>'
        . '<textarea name="streets" rows="4" required>' . h(implode("\n", $s['streets'])) . '</textarea></fieldset>';

    $labels = ['aperitief' => 'Aperitief', 'voor' => 'Voorgerecht', 'hoofd' => 'Hoofdgerecht', 'na' => 'Nagerecht', 'borrel' => 'Afsluitende borrel', 'einde' => 'Einde'];
    $o .= '<fieldset><legend>Programma</legend><div class="times">';
    foreach ($labels as $k => $l) $o .= '<div><label>' . h($l) . '</label><input type="time" name="program[' . $k . ']" required value="' . h((string)($p[$k] ?? '')) . '"></div>';
    $o .= '</div><label>Locatie aperitief <span class="hint">(bijv. "bij Anna en Bram op Eikenlaan 1")</span></label><input type="text" name="aperitief_location" maxlength="150" value="' . $v('aperitief_location') . '">'
        . '<label>Locatie afsluitende borrel</label><input type="text" name="borrel_location" maxlength="150" value="' . $v('borrel_location') . '">'
        . '<label><input type="checkbox" name="split_partners" value="1"' . ($s['split_partners'] ? ' checked' : '') . '> <span class="hint">Partners als gast steeds aan verschillende tafels</span></label>'
        . '</fieldset>';

    $o .= '<fieldset><legend>Achtergrondafbeelding</legend><p class="hint">JPEG of PNG, max. 5 MB. Locatie- en cameragegevens worden verwijderd.</p>'
        . '<input type="file" name="background" accept="image/jpeg,image/png">'
        . ($s['background'] ? '<label><input type="checkbox" name="background_remove" value="1"> <span class="hint">Huidige achtergrond verwijderen</span></label>' : '')
        . '</fieldset>';

    $o .= '<fieldset><legend>Organisatoren (beheerders)</legend><p class="hint">Inlognaam is de naam; wachtwoord minimaal 12 tekens.</p>';
    foreach (array_keys($s['admins']) as $i => $name) {
        $o .= '<div class="row"><div><label>' . h($name) . '</label><input type="hidden" name="admin_existing[' . $i . ']" value="' . h($name) . '">'
            . '<label class="hint"><input type="checkbox" name="admin_remove[' . $i . ']" value="1"> verwijderen</label></div>'
            . '<div><label>Nieuw wachtwoord <span class="hint">(leeg = ongewijzigd)</span></label><input type="password" name="admin_existing_pw[' . $i . ']" autocomplete="new-password"></div></div>';
    }
    $new = $install ? 3 : 2;
    for ($i = 0; $i < $new; $i++) {
        $o .= '<div class="row"><div><label>Naam' . ($install && $i === 0 ? '' : ' <span class="hint">(optioneel)</span>') . '</label><input type="text" name="admin_new[' . $i . ']" maxlength="30"' . ($install && $i === 0 ? ' required' : '') . '></div>'
            . '<div><label>Wachtwoord</label><input type="password" name="admin_new_pw[' . $i . ']" autocomplete="new-password"' . ($install && $i === 0 ? ' required' : '') . '></div></div>';
    }
    $o .= '</fieldset><p><button>' . ($install ? 'Installeren' : 'Instellingen opslaan') . '</button></p></form>';
    return $o;
}

/** Valideert POST en geeft [nieuwe instellingen, fouten]. Schrijft niets weg behalve een geldige afbeelding. */
function settings_apply(array $in, array $files, array $cur, bool $install): array
{
    $err = [];
    $s = $cur;
    $txt = fn(string $k, int $max) => mb_substr(trim(preg_replace('/\s+/u', ' ', (string)($in[$k] ?? '')) ?? ''), 0, $max);

    $s['title'] = $txt('title', 80);
    if ($s['title'] === '') $err[] = 'Titel is verplicht.';
    $s['event_date'] = $txt('event_date', 60);
    $s['contact'] = $txt('contact', 200);
    $s['intro'] = mb_substr(trim((string)($in['intro'] ?? '')), 0, 2000);
    $s['aperitief_location'] = $txt('aperitief_location', 150);
    $s['borrel_location'] = $txt('borrel_location', 150);
    $s['split_partners'] = !empty($in['split_partners']);

    $dl = trim((string)($in['deadline'] ?? ''));
    if ($dl === '') $s['deadline'] = '';
    elseif (($d = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $dl)) !== false) $s['deadline'] = $d->format('Y-m-d H:i');
    else $err[] = 'Ongeldige deadline.';

    $url = trim((string)($in['base_url'] ?? ''));
    if (!preg_match('#^https?://[^\s/?\#]+(/[^\s?\#]*)?$#i', $url)) $err[] = 'Publieke adres moet beginnen met https:// (zonder ? of #).';
    $s['base_url'] = rtrim($url, '/') . '/';

    $streets = array_values(array_unique(array_filter(array_map(fn($x) => mb_substr(trim($x), 0, 80), preg_split('/\R/u', (string)($in['streets'] ?? '')) ?: []), 'strlen')));
    if (!$streets || count($streets) > 30) $err[] = 'Vul 1 tot 30 straten in.';
    $s['streets'] = $streets;

    $prog = [];
    foreach (PROGRAM_KEYS as $k) {
        $t = (string)($in['program'][$k] ?? '');
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) { $err[] = 'Ongeldige tijd in het programma.'; break; }
        $prog[$k] = $t;
    }
    if (count($prog) === count(PROGRAM_KEYS)) {
        $seq = array_values(array_map(fn($t) => (int)substr($t, 0, 2) * 60 + (int)substr($t, 3), $prog));
        for ($i = 1; $i < count($seq); $i++) if ($seq[$i] <= $seq[$i - 1]) { $err[] = 'De tijden in het programma moeten oplopen.'; break; }
        $s['program'] = $prog;
    }

    // organisatoren
    $admins = [];
    foreach ((array)($in['admin_existing'] ?? []) as $i => $name) {
        $name = (string)$name;
        if (!isset($cur['admins'][$name]) || !empty($in['admin_remove'][$i])) continue;
        $pw = (string)($in['admin_existing_pw'][$i] ?? '');
        if ($pw !== '' && strlen($pw) < 12) { $err[] = "Wachtwoord voor $name: minimaal 12 tekens."; continue; }
        $admins[$name] = $pw !== '' ? password_hash($pw, PASSWORD_DEFAULT) : $cur['admins'][$name];
    }
    foreach ((array)($in['admin_new'] ?? []) as $i => $name) {
        $name = trim((string)$name);
        $pw = (string)($in['admin_new_pw'][$i] ?? '');
        if ($name === '' && $pw === '') continue;
        if (!preg_match('/^[\p{L}0-9 ._-]{2,30}$/u', $name)) { $err[] = 'Naam organisator: 2-30 letters, cijfers, spatie, punt, streepje.'; continue; }
        if (isset($admins[$name])) { $err[] = "Organisator $name bestaat al."; continue; }
        if (strlen($pw) < 12) { $err[] = "Wachtwoord voor $name: minimaal 12 tekens."; continue; }
        $admins[$name] = password_hash($pw, PASSWORD_DEFAULT);
    }
    if (!$admins) $err[] = 'Er moet minimaal één organisator zijn.';
    $s['admins'] = $admins;

    // achtergrond (pas na overige validatie, zodat er geen wees-bestand ontstaat bij fouten)
    if (!$err) {
        if (!empty($in['background_remove'])) {
            foreach (['jpg', 'png'] as $x) @unlink(data_dir() . "/background.$x");
            $s['background'] = '';
        }
        if (($files['background']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            [$ext, $e] = store_background($files['background']);
            if ($e) $err[] = $e; else $s['background'] = $ext;
        }
    }

    if ($install || $s['secret'] === '') $s['secret'] = bin2hex(random_bytes(16));
    if ($install || $s['code_e'] === '') $s['code_e'] = random_code();
    if ($install || $s['code_t'] === '') $s['code_t'] = random_code();
    return [$s, $err];
}
