<?php
declare(strict_types=1);

define('RD', true);
require __DIR__ . '/../lib/app.php';
require __DIR__ . '/../lib/planner.php';
require __DIR__ . '/../lib/messages.php';
require __DIR__ . '/../lib/settings.php';

$nonce = send_headers();
start_session('rd_admin');

const ADMIN_TTL = 7200;

/* ---------- eerste installatie ---------- */
if (!is_installed()) {
    $errs = [];
    $token = install_token();
    $cur = settings();
    if ($cur['base_url'] === '') {
        $cur['base_url'] = (is_https() ? 'https' : 'http') . '://' . preg_replace('/[^A-Za-z0-9.:\[\]-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'))
            . rtrim(str_replace('\\', '/', dirname(self_path())), '/') . '/';
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'install') {
        csrf_check();
        if (rl_blocked('install', 10, 3600)) {
            $errs[] = 'Te veel pogingen. Probeer het over een uur opnieuw.';
        } elseif (!hash_equals($token, trim((string)($_POST['token'] ?? '')))) {
            rl_fail('install', 3600);
            $errs[] = 'Onjuiste installatiecode.';
        } else {
            [$new, $errs] = settings_apply($_POST, $_FILES, $cur, true);
            if (!$errs) {
                settings($new);
                @unlink(data_dir() . '/install-token');
                session_regenerate_id(true);
                $_SESSION['admin'] = array_key_first($new['admins']);
                $_SESSION['admin_t'] = time();
                $_SESSION['installed'] = true;
                redirect(self_path() . '?p=settings');
            }
            $new['admins'] = [];
            $cur = $new;
        }
    }
    page('Installatie', '<main><h1>Running dinner installeren</h1>'
        . '<p>Vul de gegevens in. Alles is later aan te passen onder Instellingen.</p>'
        . ($errs ? '<div class="err"><ul><li>' . implode('</li><li>', array_map('h', $errs)) . '</li></ul></div>' : '')
        . settings_form($cur, true, 'install', $nonce) . '</main>', $nonce);
    exit;
}

/* ---------- login ---------- */
$logged = isset($_SESSION['admin'], $_SESSION['admin_t']) && time() - $_SESSION['admin_t'] < ADMIN_TTL;
if (!$logged && isset($_SESSION['admin'])) { $_SESSION = []; }

if (!$logged) {
    $msg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'login') {
        csrf_check();
        if (rl_blocked('admin', 5, 900)) {
            $msg = 'Te veel pogingen. Wacht 15 minuten.';
        } else {
            $user = (string)($_POST['user'] ?? '');
            $pass = (string)($_POST['pass'] ?? '');
            $admins = cfg('admins') ?: [];
            // onbekende gebruiker: toch een bcrypt-verificatie, zodat rekentijd niets verraadt
            $hash = $admins[$user] ?? password_hash(random_bytes(8), PASSWORD_DEFAULT);
            if (password_verify($pass, $hash) && isset($admins[$user])) {
                session_regenerate_id(true);
                $_SESSION['admin'] = $user;
                $_SESSION['admin_t'] = time();
                redirect(self_path());
            }
            rl_fail('admin', 900);
            $msg = 'Onjuiste inlog.';
        }
    }
    page('Beheer', '<main><h1>Beheer</h1>' . ($msg ? '<div class="err">' . h($msg) . '</div>' : '')
        . '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="login">'
        . '<label for="u">Naam</label><input type="text" id="u" name="user" autocomplete="username" required>'
        . '<label for="p">Wachtwoord</label><input type="password" id="p" name="pass" autocomplete="current-password" required>'
        . '<p><button type="submit">Inloggen</button></p></form></main>', $nonce);
    exit;
}
$_SESSION['admin_t'] = time();

/* ---------- acties ---------- */
$p = $_GET['p'] ?? 'regs';
$notice = null; $error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $a = $_POST['action'] ?? '';
    if ($a === 'logout') { $_SESSION = []; session_destroy(); redirect(self_path()); }
    if ($a === 'update_reg') {
        $role = in_array($_POST['role'] ?? '', ['kook', 'gast'], true) ? $_POST['role'] : 'kook';
        $course = (string)($_POST['course'] ?? '');
        if (!array_key_exists($course, courses())) $course = '';
        if ($role === 'gast') $course = '';
        db()->prepare('UPDATE registrations SET role=?, course=?, updated_at=? WHERE id=?')
            ->execute([$role, $course, date('c'), (int)($_POST['id'] ?? 0)]);
        $notice = 'Opgeslagen.';
    }
    if ($a === 'delete_reg' && !empty($_POST['confirm'])) {
        db()->prepare('DELETE FROM registrations WHERE id=?')->execute([(int)($_POST['id'] ?? 0)]);
        $notice = 'Inschrijving verwijderd.';
    }
    if ($a === 'plan') {
        $seed = trim((string)($_POST['seed'] ?? ''));
        $res = plan_run(all_registrations(), program(), [
            'restarts' => min(30, (int)($_POST['restarts'] ?? 8)),
            'iterations' => min(200000, (int)($_POST['iterations'] ?? 40000)),
            'seed' => $seed === '' ? random_int(1, 999999) : (int)$seed,
            'split_partners' => (bool)cfg('split_partners'),
        ]);
        if (isset($res['error'])) $error = $res['error'];
        else { kv_set('plan', json_encode($res)); $notice = 'Nieuwe verdeling gemaakt (seed ' . $res['seed'] . ').'; }
        $p = 'plan';
    }
    if ($a === 'settings') {
        [$new, $errs] = settings_apply($_POST, $_FILES, settings(), false);
        if ($errs) $error = implode(' ', $errs);
        else {
            settings($new);
            if (!isset($new['admins'][$_SESSION['admin']])) { $_SESSION = []; session_destroy(); redirect(self_path()); }
            $notice = 'Instellingen opgeslagen.';
        }
        $p = 'settings';
    }
    if ($a === 'rotate_t' || $a === 'rotate_all') {
        $s = settings();
        $s['code_t'] = random_code();
        if ($a === 'rotate_all') $s['code_e'] = random_code();
        settings($s);
        $notice = 'Nieuwe code aangemaakt. De oude link werkt niet meer; deel de nieuwe link.';
        $p = 'settings';
    }
    if ($a === 'wipe' && ($_POST['confirm'] ?? '') === 'WISSEN') {
        db()->exec('DELETE FROM registrations');
        db()->exec("DELETE FROM kv WHERE k = 'plan'");
        foreach (glob(data_dir() . '/rl_*.json') ?: [] as $f) @unlink($f);
        if (!empty($_POST['reset'])) {
            db()->exec('DELETE FROM kv');
            foreach (['jpg', 'png'] as $x) @unlink(data_dir() . "/background.$x");
            db()->exec('VACUUM');
            $_SESSION = []; session_destroy();
            redirect(self_path());
        }
        db()->exec('VACUUM');
        $notice = 'Alle inschrijvingen en de verdeling zijn gewist.';
    }
}

/* ---------- export (CSV, puntkomma, met CSV-injectiebescherming) ---------- */
if ($p === 'export') {
    $cols = ['id', 'name1', 'name2', 'street', 'number', 'diet1', 'diet2', 'phone1', 'phone2', 'course_pref', 'remarks', 'role', 'course', 'created_at', 'updated_at'];
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="running-dinner-inschrijvingen.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $cols, ';', '"', '');
    foreach (all_registrations() as $r) {
        $row = [];
        foreach ($cols as $c) {
            $v = (string)$r[$c];
            if ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false) $v = "'" . $v;
            $row[] = $v;
        }
        fputcsv($out, $row, ';', '"', '');
    }
    exit;
}

/* ---------- weergave ---------- */
$regs = all_registrations();
$byId = array_column($regs, null, 'id');
$plan = ($j = kv_get('plan')) ? json_decode($j, true) : null;
$planStale = $plan && (($plan['reg_fingerprint'] ?? '') !== reg_fingerprint($regs) || ($plan['program_fingerprint'] ?? '') !== program_fingerprint(program()));
$planBroken = false;
if ($plan && !isset($plan['samen'])) $planBroken = true;   // verdeling uit een oudere versie
if ($plan) foreach ($plan['samen'] ?? [] as $ids) foreach ($ids as $id) if (!isset($byId[$id])) $planBroken = true;
if ($plan) foreach ($plan['rounds'] as $tables) foreach ($tables as $t) {
    if (!isset($byId[$t['host']])) $planBroken = true;
    foreach ($t['guests'] as $g) if (!isset($byId[$g[0]])) $planBroken = true;
}

ob_start();
?>
<main class="wide">
  <h1>Beheer – <?= h((string)cfg('title')) ?></h1>
  <nav>
    <a href="?p=regs">Inschrijvingen (<?= count($regs) ?>)</a>
    <a href="?p=plan">Verdeling</a>
    <a href="?p=msg">App-berichten</a>
    <a href="?p=koks">Kokbriefjes</a>
    <a href="?p=export">CSV-export</a>
    <a href="?p=settings">Instellingen</a>
    <a href="?p=wipe">Gegevens wissen</a>
  </nav>
  <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="logout"><button class="small sec">Uitloggen (<?= h($_SESSION['admin']) ?>)</button></form>

  <?php if ($notice): ?><div class="ok"><?= h($notice) ?></div><?php endif; ?>
  <?php if ($error): ?><div class="err"><?= h($error) ?></div><?php endif; ?>
  <?php if ($plan && ($planStale || $planBroken) && $p !== 'regs'): ?>
    <div class="warn">Inschrijvingen of programma zijn gewijzigd na het maken van de verdeling<?= $planBroken ? ' (en er ontbreken deelnemers)' : '' ?>. Maak een nieuwe verdeling.</div>
  <?php endif; ?>

<?php if ($p === 'regs'): ?>
  <?php
    $names = [];
    foreach ($regs as $r) { $names[] = $r['name1']; $names[] = $r['name2']; }
    $dups = array_keys(array_filter(array_count_values(array_map(fn($x) => function_exists('mb_strtolower') ? mb_strtolower($x) : strtolower($x), $names)), fn($c) => $c > 1));
    $cookN = count(array_filter($regs, fn($r) => $r['role'] === 'kook'));
  ?>
  <?php
    $needCooks = 0;
    foreach (program() as $it) if ($it['mode'] === 'tafels') $needCooks += (int)ceil(2 * count($regs) / max(3, (int)$it['size']));
  ?>
  <p><?= count($regs) ?> duo's, <?= 2 * count($regs) ?> personen, <?= $cookN ?> kookduo's (minimaal <?= $needCooks ?> nodig voor de tafelrondes bij de ingestelde tafelgrootte). Inschrijving <?= registration_open() ? 'open tot ' . h(deadline_label()) : 'gesloten' ?>.</p>
  <?php if ($dups): ?><div class="warn">Dubbele namen: <?= h(implode(', ', $dups)) ?>. In de app-berichten zijn deze niet te onderscheiden; pas de naam aan (bijv. "Mark B.").</div><?php endif; ?>
  <div class="card scroll"><table>
    <tr><th>#</th><th>Namen</th><th>Adres</th><th>Dieet</th><th>Mobiel</th><th>Voorkeur</th><th>Opmerkingen</th><th>Rol / vaste gang</th><th></th></tr>
    <?php foreach ($regs as $r): ?>
    <tr>
      <td><?= (int)$r['id'] ?></td>
      <td><?= h($r['name1']) ?><br><?= h($r['name2']) ?></td>
      <td><?= h(addr($r)) ?></td>
      <td><?= h($r['diet1'] ?: '–') ?><br><?= h($r['diet2'] ?: '–') ?></td>
      <td><?= h($r['phone1'] ?: '–') ?><br><?= h($r['phone2'] ?: '–') ?></td>
      <td><?= h(courses()[$r['course_pref']] ?? '–') ?></td>
      <td><?= nl2br(h($r['remarks'])) ?></td>
      <td><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="update_reg"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
        <select name="role"><option value="kook"<?= $r['role'] === 'kook' ? ' selected' : '' ?>>kookt</option><option value="gast"<?= $r['role'] === 'gast' ? ' selected' : '' ?>>alleen gast</option></select>
        <select name="course"><option value="">onderdeel: automatisch</option><?php foreach (courses() as $k => $l): ?><option value="<?= $k ?>"<?= $r['course'] === $k ? ' selected' : '' ?>>vast: <?= h($l) ?></option><?php endforeach; ?></select>
        <button class="small">Opslaan</button></form></td>
      <td><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="delete_reg"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
        <label class="hint"><input type="checkbox" name="confirm" value="1" required> zeker</label><button class="small sec">Verwijder</button></form></td>
    </tr>
    <?php endforeach; ?>
  </table></div>

<?php elseif ($p === 'plan'): ?>
  <form method="post" class="card"><?= csrf_field() ?><input type="hidden" name="action" value="plan">
    <div class="row3"><div><label>Herstarts</label><input type="text" name="restarts" value="8"></div><div><label>Iteraties per herstart</label><input type="text" name="iterations" value="40000"></div></div>
    <label>Seed <span class="hint">(leeg = willekeurig; zelfde seed + zelfde inschrijvingen = zelfde verdeling)</span></label><input type="text" name="seed">
    <p><button>Maak verdeling</button> <span class="hint">Overschrijft de huidige verdeling.</span></p>
  </form>
  <?php if ($plan && !$planBroken): $s = $plan['stats']; ?>
    <div class="card">
      <strong>Verdeling van <?= h($plan['created']) ?></strong> (seed <?= (int)$plan['seed'] ?>)<br>
      Kookduo's per tafelronde: <?= h(implode(', ', array_map(fn($id, $n) => (courses()[$id] ?? $id) . ' ' . $n, array_keys($s['per_gang']), $s['per_gang']))) ?> ·
      Paren die elkaar &gt;1× treffen: <strong><?= $s['herhaalde_ontmoetingen'] ?></strong> <span class="mut">(theoretisch minimum bij deze tafelindeling ≈ <?= (int)($s['ondergrens_herhalingen'] ?? 0) ?>)</span> ·
      Partners samen als gast: <strong><?= $s['partners_samen_als_gast'] ?></strong> ·
      Unieke ontmoetingen p.p.: gem. <?= $s['gem_unieke_ontmoetingen'] ?>, min. <?= $s['min_unieke_ontmoetingen'] ?>
    </div>
    <div class="grid">
    <?php foreach (program() as $it): ?>
      <div class="card"><h2><?= h($it['name']) ?> – <?= h($it['time']) ?></h2>
      <?php if ($it['mode'] === 'samen'): ?>
        <p><?= h(samen_location($it, $plan, $byId)) ?></p>
      <?php else: foreach ($plan['rounds'][$it['id']] ?? [] as $t): $hr = $byId[$t['host']]; ?>
        <p><strong><?= h(host_label($hr)) ?></strong> <span class="mut">(<?= count($t['guests']) + 2 ?> aan tafel, max. <?= (int)($it['size'] ?? 6) ?>)</span><br>
        <?php foreach ($t['guests'] as $g): $d = person_diet($byId, $g); ?>
          <?= h(person_name($byId, $g)) ?><?= $d !== '' ? ' <span class="mut">– ' . h($d) . '</span>' : '' ?><br>
        <?php endforeach; ?></p>
      <?php endforeach; endif; ?></div>
    <?php endforeach; ?>
    </div>
  <?php endif; ?>

<?php elseif ($p === 'msg' || $p === 'koks'): ?>
  <?php if (!$plan || $planBroken): ?><p>Maak eerst een verdeling.</p><?php else:
    $items = $p === 'msg'
      ? array_map(fn($m) => [$m[0] . ' – versturen: ' . $m[1], $m[2]], whatsapp_messages($plan, $byId))
      : array_map(fn($b) => [host_label($b[0]) . ' – ' . (courses()[$b[1]] ?? $b[1]), $b[2]], cook_briefings($plan, $byId));
    foreach ($items as $i => [$head, $txt]): ?>
      <div class="card"><strong><?= h($head) ?></strong> <button class="small sec copy" data-target="m<?= $i ?>">Kopieer</button>
        <pre id="m<?= $i ?>"><?= h($txt) ?></pre></div>
  <?php endforeach; endif; ?>

<?php elseif ($p === 'settings'): ?>
  <?php if (!empty($_SESSION['installed'])): unset($_SESSION['installed']); ?>
    <div class="ok"><strong>Installatie voltooid.</strong> Deel onderstaande link in de straatapp.</div>
  <?php endif; ?>
  <div class="card"><strong>Link voor deelnemers</strong> <button class="small sec copy" data-target="share">Kopieer</button>
    <pre id="share"><?= h(share_url()) ?></pre>
    <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="rotate_t"><button class="small sec">Nieuwe link (t-code)</button></form>
    <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="rotate_all"><button class="small sec">Nieuwe link (beide codes)</button></form>
    <p class="hint">Gebruik een nieuwe link als de huidige buiten de straat is gedeeld. Bestaande inschrijvingen en persoonlijke wijzigingslinks blijven werken.</p>
  </div>
  <?= settings_form(settings(), false, 'settings', $nonce) ?>

<?php elseif ($p === 'wipe'): ?>
  <form method="post" class="card"><?= csrf_field() ?><input type="hidden" name="action" value="wipe">
    <p>Verwijdert alle inschrijvingen, de verdeling en de rate-limit-gegevens. Doe dit na afloop van het diner (AVG). Niet terug te draaien.</p>
    <label><input type="checkbox" name="reset" value="1"> <span class="hint">Ook alle instellingen, organisatoren en de achtergrond wissen (daarna opnieuw installeren met een nieuwe installatiecode uit de containerlog)</span></label>
    <label>Typ WISSEN</label><input type="text" name="confirm" autocomplete="off">
    <p><button>Alles wissen</button></p></form>
<?php endif; ?>
</main>
<script nonce="<?= h($nonce) ?>">
document.querySelectorAll('button.copy').forEach(function (b) {
  b.addEventListener('click', function () {
    navigator.clipboard.writeText(document.getElementById(b.dataset.target).textContent)
      .then(function () { b.textContent = 'Gekopieerd'; setTimeout(function () { b.textContent = 'Kopieer'; }, 1500); });
  });
});
</script>
<?php
page('Beheer', (string)ob_get_clean(), $nonce);
