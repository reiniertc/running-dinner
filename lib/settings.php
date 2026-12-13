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

function settings_form(array $s, bool $install, string $action, string $nonce): string
{
    $v = fn(string $k) => h((string)($s[$k] ?? ''));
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


    $row = function ($i, array $it): string {
        $sel = fn($m) => ($it['mode'] ?? 'tafels') === $m ? ' selected' : '';
        $samen = ($it['mode'] ?? 'tafels') === 'samen';
        $size = (int)($it['size'] ?? 0) >= 3 ? (int)$it['size'] : 6;   // gezamenlijk heeft intern 0: toon een geldige standaard
        return '<div class="prog-row card">'
            . '<input type="hidden" name="program[' . $i . '][id]" value="' . h((string)($it['id'] ?? '')) . '">'
            . '<div class="prog-grid">'
            . '<div><label>Naam</label><input type="text" name="program[' . $i . '][name]" maxlength="40" value="' . h((string)($it['name'] ?? '')) . '"></div>'
            . '<div><label>Tijd</label><input type="time" name="program[' . $i . '][time]" value="' . h((string)($it['time'] ?? '')) . '"></div>'
            . '<div><label>Soort</label><select name="program[' . $i . '][mode]" class="mode-select"><option value="tafels"' . $sel('tafels') . '>Aan tafels (verdeeld)</option><option value="samen"' . $sel('samen') . '>Gezamenlijk (één adres)</option></select></div>'
            . '<div class="size-field"' . ($samen ? ' hidden' : '') . '><label>Max. aan tafel <span class="hint">(incl. kokers)</span></label><input type="number" min="3" max="20" name="program[' . $i . '][size]" value="' . $size . '"' . ($samen ? ' disabled' : '') . '></div>'
            . '</div>'
            . '<label>Locatie <span class="hint">(alleen bij gezamenlijk, als geen kookduo dit verzorgt; bijv. "bij Anna en Bram op Eikenlaan 1")</span></label>'
            . '<input type="text" name="program[' . $i . '][location]" maxlength="150" value="' . h((string)($it['location'] ?? '')) . '">'
            . '<label class="hint"><input type="checkbox" name="program[' . $i . '][remove]" value="1"> verwijderen</label>'
            . '</div>';
    };
    $o .= '<fieldset><legend>Programma</legend><p class="hint">Onderdelen worden bij opslaan op tijd gesorteerd. "Max. aan tafel" geldt alleen voor tafelrondes en telt het kokende duo mee: bij 6 ontvangt een duo 4 gasten. Bij een gezamenlijk onderdeel is iedereen tegelijk op één adres, zonder maximum. "Aan tafels": deelnemers worden verdeeld over kookduo\'s. "Gezamenlijk": iedereen op één adres, verzorgd door een kookduo of op de opgegeven locatie.</p>'
        . '<div id="prog-rows">';
    $prog = array_values($s['program']);
    foreach ($prog as $i => $it) $o .= $row($i, $it);
    $o .= '</div><template id="prog-tpl">' . $row('__i__', ['mode' => 'tafels']) . '</template>'
        . '<p><button type="button" class="small sec add-row" data-tpl="prog-tpl" data-target="prog-rows" data-next="' . count($prog) . '">+ Onderdeel toevoegen</button></p>'
        . '<div class="row"><div><label>Einde van de avond</label><input type="time" name="end_time" required value="' . $v('end_time') . '"></div></div>'
        . '<label><input type="checkbox" name="show_program" value="1"' . ($s['show_program'] ? ' checked' : '') . '> <span class="hint">Programma tonen op de inschrijfpagina</span></label>'
        . '<label>Kop boven het programma</label><input type="text" name="program_title" maxlength="80" value="' . $v('program_title') . '">'
        . '<label>Tekst boven het programma <span class="hint">(leeg = geen tekst)</span></label><textarea name="program_lead" maxlength="600" rows="2">' . $v('program_lead') . '</textarea>'
        . '<label><input type="checkbox" name="course_pref" value="1"' . ($s['course_pref'] ? ' checked' : '') . '> <span class="hint">Deelnemers kunnen een voorkeur opgeven voor het onderdeel dat ze verzorgen</span></label>'
        . '<label><input type="checkbox" name="split_partners" value="1"' . ($s['split_partners'] ? ' checked' : '') . '> <span class="hint">Partners als gast steeds aan verschillende tafels</span></label>'
        . '</fieldset>';

    // uitlegblokken
    $frow = function ($i, array $f): string {
        $opts = '';
        foreach (FEATURE_ICONS as $k => $l) $opts .= '<option value="' . $k . '"' . (($f['icon'] ?? 'wat') === $k ? ' selected' : '') . '>' . h($l) . '</option>';
        return '<div class="prog-row card"><div class="row">'
            . '<div><label>Titel</label><input type="text" name="features[' . $i . '][title]" maxlength="40" value="' . h((string)($f['title'] ?? '')) . '"></div>'
            . '<div><label>Icoon</label><select name="features[' . $i . '][icon]">' . $opts . '</select></div>'
            . '</div><label>Tekst</label><textarea name="features[' . $i . '][text]" maxlength="600" rows="3">' . h((string)($f['text'] ?? '')) . '</textarea>'
            . '<label class="hint"><input type="checkbox" name="features[' . $i . '][remove]" value="1"> verwijderen</label></div>';
    };
    $o .= '<fieldset><legend>Uitlegblokken op de inschrijfpagina</legend>'
        . '<p class="hint">In kop, teksten en titels kun je {straten}, {max} (max. aan tafel) en {rondes} (aantal tafelrondes) gebruiken. Zonder kop en blokken is de sectie verborgen.</p>'
        . '<label>Kop van de sectie</label><input type="text" name="features_title" maxlength="80" value="' . $v('features_title') . '">'
        . '<label>Inleidende tekst</label><textarea name="features_lead" maxlength="600" rows="2">' . $v('features_lead') . '</textarea>'
        . '<div id="feat-rows">';
    $feats = array_values($s['features']);
    foreach ($feats as $i => $f) $o .= $frow($i, $f);
    $o .= '</div><template id="feat-tpl">' . $frow('__i__', ['icon' => 'info']) . '</template>'
        . '<p><button type="button" class="small sec add-row" data-tpl="feat-tpl" data-target="feat-rows" data-next="' . count($feats) . '">+ Blok toevoegen</button></p>'
        . '</fieldset>'
        . '<script nonce="' . h($nonce) . '">document.querySelectorAll(".add-row").forEach(function(b){b.addEventListener("click",function(){var n=+b.dataset.next;'
        . 'var t=document.getElementById(b.dataset.tpl).innerHTML.split("__i__").join(String(n));'
        . 'document.getElementById(b.dataset.target).insertAdjacentHTML("beforeend",t);b.dataset.next=n+1;});});'
        . 'document.addEventListener("change",function(e){if(!e.target.classList.contains("mode-select"))return;'
        . 'var f=e.target.closest(".prog-row").querySelector(".size-field");if(!f)return;var on=e.target.value==="samen";'
        . 'f.hidden=on;f.querySelector("input").disabled=on;});</script>';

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
    $s['show_program'] = !empty($in['show_program']);
    $s['program_title'] = $txt('program_title', 80);
    $s['program_lead'] = mb_substr(trim((string)($in['program_lead'] ?? '')), 0, 600);
    $s['features_title'] = $txt('features_title', 80);
    $s['features_lead'] = mb_substr(trim((string)($in['features_lead'] ?? '')), 0, 600);
    $feats = [];
    foreach ((array)($in['features'] ?? []) as $row) {
        if (!is_array($row) || !empty($row['remove'])) continue;
        $ft = mb_substr(trim((string)($row['title'] ?? '')), 0, 40);
        $fx = mb_substr(trim((string)($row['text'] ?? '')), 0, 600);
        if ($ft === '' && $fx === '') continue;
        $feats[] = ['icon' => array_key_exists((string)($row['icon'] ?? ''), FEATURE_ICONS) ? (string)$row['icon'] : 'info', 'title' => $ft, 'text' => $fx];
    }
    if (count($feats) > 9) $err[] = 'Maximaal 9 uitlegblokken.';
    $s['features'] = $feats;
    $s['course_pref'] = !empty($in['course_pref']);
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

    $timeOk = fn($t) => (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)$t);
    $known = array_column($cur['program'] ?? [], 'id');
    $prog = [];
    foreach ((array)($in['program'] ?? []) as $row) {
        if (!is_array($row) || !empty($row['remove'])) continue;
        $name = mb_substr(trim((string)($row['name'] ?? '')), 0, 40);
        $time = (string)($row['time'] ?? '');
        if ($name === '' && $time === '') continue;
        if ($name === '' || !$timeOk($time)) { $err[] = 'Elk programmaonderdeel heeft een naam en een geldige tijd nodig.'; continue; }
        $id = (string)($row['id'] ?? '');
        if (!in_array($id, $known, true)) $id = 'p' . bin2hex(random_bytes(3));
        $prog[] = ['id' => $id, 'name' => $name, 'time' => $time,
                   'mode' => ($row['mode'] ?? '') === 'samen' ? 'samen' : 'tafels',
                   'location' => mb_substr(trim((string)($row['location'] ?? '')), 0, 150),
                   'size' => (int)($row['size'] ?? 6)];
        $last = &$prog[count($prog) - 1];
        if ($last['mode'] === 'samen') $last['size'] = 0;           // gezamenlijk: iedereen op één adres, geen maximum
        elseif ($last['size'] < 3 || $last['size'] > 20) $err[] = "Max. aan tafel bij $name: tussen 3 en 20.";
        unset($last);
    }
    usort($prog, fn($a, $b) => strcmp($a['time'], $b['time']));
    $times = array_column($prog, 'time');
    if (count($times) !== count(array_unique($times))) $err[] = 'Twee programmaonderdelen hebben dezelfde tijd.';
    if (!array_filter($prog, fn($i) => $i['mode'] === 'tafels')) $err[] = 'Het programma heeft minimaal één onderdeel "aan tafels" nodig.';
    if (count($prog) > 12) $err[] = 'Maximaal 12 programmaonderdelen.';
    $end = (string)($in['end_time'] ?? '');
    if (!$timeOk($end)) $err[] = 'Ongeldige eindtijd.';
    elseif ($prog && strcmp($end, end($times)) <= 0) $err[] = 'De eindtijd moet na het laatste programmaonderdeel liggen.';
    $s['program'] = $prog ?: $cur['program'];
    $s['end_time'] = $end;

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
