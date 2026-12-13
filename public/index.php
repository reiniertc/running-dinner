<?php
declare(strict_types=1);

define('RD', true);
require __DIR__ . '/../lib/app.php';

$nonce = send_headers();
gate_public();

$open = registration_open();
$own = isset($_SESSION['reg']) ? registration((int)$_SESSION['reg']) : null;
if (isset($_SESSION['reg']) && !$own) unset($_SESSION['reg']);

$empty = ['name1' => '', 'name2' => '', 'street' => '', 'number' => '', 'diet1' => '', 'diet2' => '',
          'phone1' => '', 'phone2' => '', 'course_pref' => '', 'remarks' => ''];
$values = $own ?? $empty;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    if (!$open) {
        $errors[] = 'De inschrijving is gesloten.';
    } elseif ($action === 'cancel' && $own && !empty($_POST['confirm'])) {
        db()->prepare('DELETE FROM registrations WHERE id = ?')->execute([$own['id']]);
        unset($_SESSION['reg']);
        $_SESSION['flash'] = ['ok', 'Jullie zijn afgemeld en jullie gegevens zijn verwijderd.', null];
        redirect(self_path());
    } elseif ($action === 'save') {
        if (($_POST['website'] ?? '') !== '') {             // honeypot: bot, doe alsof het lukte
            $_SESSION['flash'] = ['ok', 'Bedankt voor jullie aanmelding!', null];
            redirect(self_path());
        }
        [$values, $errors] = validate_registration($_POST, $own ? (int)$own['id'] : null);
        if (!$errors) {
            $now = date('c');
            if ($own) {
                db()->prepare('UPDATE registrations SET name1=?, name2=?, street=?, number=?, diet1=?, diet2=?, phone1=?, phone2=?, course_pref=?, remarks=?, updated_at=? WHERE id=?')
                    ->execute([$values['name1'], $values['name2'], $values['street'], $values['number'], $values['diet1'], $values['diet2'],
                               $values['phone1'], $values['phone2'], $values['course_pref'], $values['remarks'], $now, $own['id']]);
                $_SESSION['flash'] = ['ok', 'Wijzigingen opgeslagen.', null];
            } else {
                $token = bin2hex(random_bytes(16));
                db()->prepare('INSERT INTO registrations (name1, name2, street, number, diet1, diet2, phone1, phone2, course_pref, remarks, edit_hash, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$values['name1'], $values['name2'], $values['street'], $values['number'], $values['diet1'], $values['diet2'],
                               $values['phone1'], $values['phone2'], $values['course_pref'], $values['remarks'], hash('sha256', $token), $now, $now]);
                $_SESSION['reg'] = (int)db()->lastInsertId();
                $_SESSION['flash'] = ['ok', 'Bedankt voor jullie aanmelding!', rtrim((string)cfg('base_url'), '/') . '/?r=' . $token];
            }
            redirect(self_path());
        }
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

/* ---------- weergave ---------- */
$title = (string)cfg('title');
ob_start();
?>
<main>
  <h1><?= h($title) ?></h1>
  <?php if ((string)cfg('event_date') !== ''): ?><p class="mut"><?= h((string)cfg('event_date')) ?></p><?php endif; ?>

  <?php if ($flash): ?>
    <div class="ok"><strong><?= h($flash[1]) ?></strong>
    <?php if ($flash[2]): ?>
      <p>Bewaar deze persoonlijke link. Hiermee kunnen jullie tot de sluitingsdatum je aanmelding bekijken, wijzigen of intrekken. Deel hem niet met anderen; hij wordt maar één keer getoond.</p>
      <p class="mono"><?= h($flash[2]) ?></p>
    <?php endif; ?>
    </div>
  <?php endif; ?>

  <div class="card">
    <p><?= nl2br(h((string)cfg('intro'))) ?></p>
  </div>

  <h2>Programma</h2>
  <div class="card"><table class="prog">
    <?php foreach (program_rows() as [$t, $what, $where]): ?>
      <tr><td><?= h($t) ?></td><td><strong><?= h($what) ?></strong><br><span class="mut"><?= h($where) ?></span></td></tr>
    <?php endforeach; ?>
  </table>
  <p class="mut">Op de avond zelf sturen we in de appgroep steeds tien minuten van tevoren waar je de volgende gang verwacht wordt.</p></div>

  <h2><?= $own ? 'Jullie aanmelding' : 'Aanmelden' ?></h2>
  <?php if ($open && deadline_label() !== ''): ?>
    <p>Aanmelden kan tot en met <strong><?= h(deadline_label()) ?></strong>.</p>
  <?php elseif (!$open): ?>
    <div class="warn">De inschrijving is gesloten sinds <?= h(deadline_label()) ?>.</div>
  <?php endif; ?>

  <?php if ($errors): ?>
    <div class="err"><ul><?php foreach ($errors as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul></div>
  <?php endif; ?>

  <?php if ($open || $own): $dis = $open ? '' : ' disabled'; ?>
  <form method="post" class="card" autocomplete="on">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <div class="hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

    <p class="mut">Jullie schrijven je in als kookduo: twee personen die samen één gang verzorgen.</p>
    <div class="row">
      <div><label for="name1">Naam deelnemer 1</label><input type="text" id="name1" name="name1" maxlength="60" required value="<?= h($values['name1']) ?>"<?= $dis ?>></div>
      <div><label for="name2">Naam deelnemer 2</label><input type="text" id="name2" name="name2" maxlength="60" required value="<?= h($values['name2']) ?>"<?= $dis ?>></div>
    </div>
    <p class="hint">Gebruik de naam waarmee de buren je kennen; deze naam staat op de avond in de appgroep.</p>

    <div class="row3">
      <div><label for="street">Straat <span class="hint">(adres waar jullie koken)</span></label>
        <select id="street" name="street" required<?= $dis ?>>
          <option value="">Kies…</option>
          <?php foreach (cfg('streets') as $s): ?>
            <option value="<?= h($s) ?>"<?= $values['street'] === $s ? ' selected' : '' ?>><?= h($s) ?></option>
          <?php endforeach; ?>
        </select></div>
      <div><label for="number">Huisnummer</label><input type="text" id="number" name="number" maxlength="12" required value="<?= h($values['number']) ?>"<?= $dis ?>></div>
    </div>

    <div class="row">
      <div><label for="diet1">Dieetwensen deelnemer 1 <span class="hint">(optioneel)</span></label><input type="text" id="diet1" name="diet1" maxlength="300" placeholder="bijv. vegetarisch, geen noten" value="<?= h($values['diet1']) ?>"<?= $dis ?>></div>
      <div><label for="diet2">Dieetwensen deelnemer 2 <span class="hint">(optioneel)</span></label><input type="text" id="diet2" name="diet2" maxlength="300" value="<?= h($values['diet2']) ?>"<?= $dis ?>></div>
    </div>
    <p class="hint">Per persoon, omdat jullie als gast aan verschillende tafels zitten. De koks zien alleen de wensen, niet van wie ze zijn.</p>

    <div class="row">
      <div><label for="phone1">Mobiel deelnemer 1 <span class="hint">(voor de appgroep)</span></label><input type="tel" id="phone1" name="phone1" maxlength="20" value="<?= h($values['phone1']) ?>"<?= $dis ?>></div>
      <div><label for="phone2">Mobiel deelnemer 2 <span class="hint">(voor de appgroep)</span></label><input type="tel" id="phone2" name="phone2" maxlength="20" value="<?= h($values['phone2']) ?>"<?= $dis ?>></div>
    </div>

    <label for="course_pref">Voorkeur gang om te koken <span class="hint">(we houden er rekening mee waar het kan)</span></label>
    <select id="course_pref" name="course_pref"<?= $dis ?>>
      <option value="">Geen voorkeur</option>
      <?php foreach (COURSES as $k => $lbl): ?>
        <option value="<?= h($k) ?>"<?= $values['course_pref'] === $k ? ' selected' : '' ?>><?= h($lbl) ?></option>
      <?php endforeach; ?>
    </select>

    <label for="remarks">Overige opmerkingen <span class="hint">(optioneel)</span></label>
    <textarea id="remarks" name="remarks" maxlength="1000"<?= $dis ?>><?= h($values['remarks']) ?></textarea>

    <?php if ($open): ?>
      <label><input type="checkbox" name="consent" value="1" required<?= $own ? ' checked' : '' ?>>
        <span class="hint">Wij geven toestemming om deze gegevens te gebruiken voor de organisatie van dit running dinner. Alleen de organisatoren zien ze; na afloop worden ze verwijderd.</span></label>
      <p><button type="submit"><?= $own ? 'Wijzigingen opslaan' : 'Aanmelden' ?></button></p>
    <?php endif; ?>
  </form>

  <?php if ($own && $open): ?>
  <form method="post" class="card">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="cancel">
    <label><input type="checkbox" name="confirm" value="1" required> <span class="hint">Ja, wij willen ons afmelden.</span></label>
    <p><button type="submit" class="sec">Afmelden</button></p>
  </form>
  <?php endif; ?>
  <?php endif; ?>

  <p class="mut"><?= h((string)(cfg('contact') ?? '')) ?></p>
</main>
<?php
page($title, (string)ob_get_clean(), $nonce, (string)cfg('background') !== '');
