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
    } elseif ($action === 'save') {
        if (($_POST['website'] ?? '') !== '') {             // honeypot: bot, doe alsof het lukte
            $_SESSION['flash'] = ['ok', 'Bedankt voor jullie aanmelding!', null];
            redirect(self_path() . '#inschrijven');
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
                $_SESSION['flash'] = ['ok', 'Bedankt voor jullie aanmelding! Wijzigingen of afmelden? Neem contact op met de organisatie.', null];
            }
            redirect(self_path() . '#inschrijven');
        }
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

/* ---------- weergave ---------- */
$title = (string)cfg('title');
$program = program();
$tableItems = array_values(array_filter($program, fn($i) => $i['mode'] === 'tafels'));
$samenItems = array_values(array_filter($program, fn($i) => $i['mode'] === 'samen'));
$size = $tableItems ? (int)$tableItems[0]['size'] : 6;
$deadline = (string)cfg('deadline');
$deadlineTs = $deadline !== '' ? (new DateTimeImmutable($deadline))->getTimestamp() : 0;
$left = max(0, $deadlineTs - time());
$cd = [intdiv($left, 86400), intdiv($left % 86400, 3600), intdiv($left % 3600, 60), $left % 60];
$hasBg = (string)cfg('background') !== '';
$streets = cfg('streets');

$icon = [
    'wat'     => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20Zm0 15.5a1.3 1.3 0 1 1 0-2.6 1.3 1.3 0 0 1 0 2.6Zm1.4-5.1c-.6.4-.8.6-.8 1.2v.4h-2v-.5c0-1.3.6-2 1.6-2.6.8-.5 1.1-.8 1.1-1.4 0-.7-.6-1.2-1.4-1.2-.9 0-1.5.5-1.6 1.4H8.3c.1-2 1.6-3.3 3.7-3.3 2.1 0 3.5 1.2 3.5 2.9 0 1.2-.6 2-1.6 2.6Z"/></svg>',
    'wie'     => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 11a3.5 3.5 0 1 1 0-7 3.5 3.5 0 0 1 0 7Zm8 0a3 3 0 1 1 0-6 3 3 0 0 1 0 6ZM1.5 19c0-3.3 2.9-5.5 6.5-5.5s6.5 2.2 6.5 5.5v1h-13v-1Zm14.2 1v-1c0-1.7-.6-3.1-1.6-4.2.6-.2 1.2-.3 1.9-.3 3 0 5.5 1.8 5.5 4.5v1h-5.8Z"/></svg>',
    'hoe'     => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 2v8a2 2 0 0 1-1.5 1.9V22h-2V11.9A2 2 0 0 1 2 10V2h1.3v6h1.2V2h1.2v6h1.2V2H7Zm5 3.5a4.5 4.5 0 1 0 0 9 4.5 4.5 0 0 0 0-9Zm5.5-3.5c1.9 0 3.5 2.5 3.5 6 0 1.7-.9 3-2 3.6V22h-2V2.1l.5-.1Z"/></svg>',
    'tijd'    => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20Zm1 10.4 3.6 2.1-1 1.7L11 13.5V6h2v6.4Z"/></svg>',
    'glas'    => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 2h12l-.6 6.4A5.4 5.4 0 0 1 13 13.2V20h4v2H7v-2h4v-6.8a5.4 5.4 0 0 1-4.4-4.8L6 2Zm2.2 2 .3 3h7l.3-3H8.2Z"/></svg>',
    'huis'    => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 2 11h3v10h5v-6h4v6h5V11h3L12 3Z"/></svg>',
    'hart'    => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21s-7.5-4.6-9.6-9.3C.9 8.3 3 4.5 6.7 4.5c2.1 0 3.6 1.2 4.3 2.5.7-1.3 2.2-2.5 4.3-2.5 3.7 0 5.8 3.8 4.3 7.2C19.5 16.4 12 21 12 21Z"/></svg>',
    'info'    => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20Zm1 15h-2v-6h2v6Zm0-8h-2V7h2v2Z"/></svg>',
    'pijl'    => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M11 4h2v12.2l5.3-5.3 1.4 1.4L12 20l-7.7-7.7 1.4-1.4 5.3 5.3V4Z"/></svg>',
];

$css = <<<'CSS'
:root{--sky:#62b6dd;--sky-l:#e8f5fb;--green:#5cc77a;--ink:#24376f;--ink-2:#1b2a57;--text:#3d4550;--mut:#6b7480;--bg:#f6f9fc;--line:#dfe6ee;--err:#c0392b}
*{box-sizing:border-box}html{scroll-behavior:smooth}
body{margin:0;background:var(--bg);color:var(--text);font:17px/1.6 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;overflow-x:hidden}
h1,h2,h3{font-family:ui-rounded,"SF Pro Rounded","Varela Round","Nunito",system-ui,sans-serif;margin:0}
.wrap{max-width:1140px;margin:0 auto;padding:0 28px;position:relative;z-index:1}
/* hero */
.hero{position:relative;background:linear-gradient(120deg,#69b9e3 0%,#63c4b4 45%,#5cc77a 100%);color:#fff;padding:110px 0 170px;overflow:hidden;min-height:72vh;display:flex;align-items:center}
.hero.photo{background:linear-gradient(100deg,rgba(18,34,72,.78) 0%,rgba(18,34,72,.52) 45%,rgba(18,34,72,.12) 100%),url('bg.php') center/cover no-repeat}
.hero .wrap{width:100%}.hero .wrap>div{max-width:640px}
.hero h1,.hero p.lead{text-shadow:0 2px 12px rgba(0,0,0,.25)}
.hero h1{font-size:clamp(2.4rem,5vw,3.8rem);font-weight:400;letter-spacing:.02em;text-transform:uppercase;line-height:1.12}
.hero .date{display:inline-block;margin:18px 0 6px;padding:4px 14px;border-radius:999px;background:rgba(255,255,255,.22);font-weight:700}
.hero p.lead{font-weight:700;font-size:1.12rem;line-height:1.75;margin:16px 0 30px;max-width:34em}
.btn{display:inline-flex;align-items:center;gap:10px;background:var(--ink);color:#fff;text-decoration:none;border:0;border-radius:999px;padding:14px 30px;font:inherit;font-weight:700;cursor:pointer;box-shadow:0 10px 24px rgba(36,55,111,.35);transition:transform .15s,box-shadow .15s}
.btn:hover{transform:translateY(-2px);box-shadow:0 14px 28px rgba(36,55,111,.4)}.btn svg{width:18px;height:18px;fill:currentColor}
.btn.sky{background:var(--sky);box-shadow:0 10px 24px rgba(98,182,221,.4)}
.blob{position:absolute;border-radius:58% 42% 63% 37%/45% 55% 45% 55%;pointer-events:none}
.hero .b1{width:360px;height:300px;left:-140px;top:-60px;background:rgba(255,255,255,.12)}
.hero .b2{width:220px;height:260px;right:8%;top:16%;background:rgba(255,255,255,.10);transform:rotate(20deg)}
.wave{position:absolute;left:0;right:0;bottom:-1px;width:100%;height:110px;display:block}
/* secties */
section{position:relative;padding:70px 0}
.title{color:var(--sky);font-size:clamp(1.9rem,3.6vw,2.8rem);text-transform:uppercase;font-weight:700;line-height:1.15;margin-bottom:22px}
.center{text-align:center}.center .lead2{max-width:720px;margin:0 auto}
.lead2{color:var(--mut);font-size:1.08rem}
.features{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:28px;margin-top:44px}
.feature{background:#fff;border-radius:22px;padding:30px 26px;box-shadow:0 12px 30px rgba(30,50,90,.07)}
.feature .ic{width:54px;height:54px;border-radius:50%;background:var(--ink);display:grid;place-items:center;margin-bottom:14px}
.feature .ic svg{width:30px;height:30px;fill:#fff}
.center .feature .ic{margin:0 auto 14px}.feature h3{color:var(--ink);font-size:1.35rem;margin-bottom:8px}.feature p{margin:0;color:var(--mut)}
.bg-blob{width:420px;height:380px;left:-160px;top:40px;background:#e6f3fa}.bg-blob2{width:300px;height:220px;right:-80px;bottom:10px;background:#eceffb}
.when{display:grid;grid-template-columns:.9fr 1.1fr;gap:48px;align-items:start}
.when .facts{font-weight:700;color:var(--ink-2);font-size:1.15rem}
.when ul{list-style:none;padding:0;margin:10px 0 0;display:flex;flex-wrap:wrap;gap:8px}
.when li{background:var(--sky-l);color:var(--ink);border-radius:999px;padding:6px 14px;font-weight:600;font-size:.95rem}
.countdown{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-top:26px}
.countdown div{background:var(--sky);color:#fff;text-align:center;padding:16px 6px 12px;border-radius:14px}
.countdown b{display:block;font:300 clamp(2rem,4vw,3.2rem)/1 ui-rounded,"SF Pro Rounded",system-ui,sans-serif}
.countdown span{font-size:.9rem}.cd-label{margin-top:22px;color:var(--mut);font-size:.95rem}
.timeline{display:grid;gap:14px;max-width:760px;margin:30px auto 0}
.step{display:grid;grid-template-columns:86px 1fr;gap:18px;align-items:center;background:#fff;border-radius:18px;padding:16px 22px;box-shadow:0 8px 22px rgba(30,50,90,.06)}
.step .t{font:700 1.25rem ui-rounded,"SF Pro Rounded",system-ui,sans-serif;color:var(--sky)}
.step .left{text-align:left}.step h3{color:var(--ink);font-size:1.15rem}.step p{margin:2px 0 0;color:var(--mut);font-size:.95rem}
/* formulier */
.form-sec{background:linear-gradient(180deg,var(--bg) 0%,#eaf5fb 100%)}
.formcard{background:#fff;border-radius:26px;padding:38px 40px;box-shadow:0 20px 50px rgba(30,50,90,.10);max-width:820px;margin:30px auto 0}
.formcard h3{color:var(--ink);font-size:1.2rem;margin:26px 0 4px}.formcard h3:first-of-type{margin-top:0}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:16px}.grid3{display:grid;grid-template-columns:2fr 1fr;gap:16px}
label{display:block;font-weight:600;color:var(--ink-2);margin:14px 0 6px;font-size:.95rem}
.hint{font-weight:400;color:var(--mut);font-size:.88rem}
input[type=text],input[type=tel],select,textarea{width:100%;padding:13px 16px;border:1.5px solid var(--line);border-radius:14px;font:inherit;font-size:1rem;background:#fbfdff;color:var(--text);transition:border-color .15s,box-shadow .15s}
input:focus,select:focus,textarea:focus{outline:0;border-color:var(--sky);box-shadow:0 0 0 4px rgba(98,182,221,.18);background:#fff}
textarea{min-height:110px;resize:vertical}
.check{display:flex;gap:12px;align-items:flex-start;font-weight:400;color:var(--mut);margin-top:22px}.check input{margin-top:5px;width:18px;height:18px;accent-color:var(--ink)}
.submit{margin-top:26px;display:flex;justify-content:flex-end}
.note{border-radius:16px;padding:16px 20px;margin:0 auto 10px;max-width:820px;font-weight:600}
.note.ok{background:#e4f6e9;color:#1f6b35}.note.err{background:#fdecea;color:var(--err)}.note.warn{background:#fff5df;color:#7a5a12}
.note ul{margin:0;padding-left:20px}
.hp{position:absolute;left:-9999px}
footer{text-align:center;color:var(--mut);padding:36px 20px 50px;font-size:.95rem}
@media(max-width:860px){.when{grid-template-columns:1fr}.hero{padding:70px 0 130px;min-height:0}.hero.photo{background:linear-gradient(180deg,rgba(18,34,72,.72),rgba(18,34,72,.5)),url('bg.php') center/cover no-repeat}.features{grid-template-columns:1fr}.formcard{padding:26px 20px}}
@media(max-width:560px){.grid2,.grid3{grid-template-columns:1fr}.wrap{padding:0 18px}section{padding:48px 0}.when{gap:8px}.title{margin-bottom:14px}.countdown{gap:6px}.countdown div{padding:12px 2px 10px;border-radius:12px}.countdown b{font-size:1.7rem}.countdown span{font-size:.72rem}.step{grid-template-columns:58px 1fr;gap:12px;padding:14px 16px}.formcard{padding:22px 16px;border-radius:20px}.submit .btn{width:100%;justify-content:center}.features{gap:16px;margin-top:28px}.feature{padding:24px 20px}}
CSS;

ob_start();
?>
<header class="hero<?= $hasBg ? ' photo' : '' ?>">
  <?php if (!$hasBg): ?><div class="blob b1"></div><div class="blob b2"></div><?php endif; ?>
  <div class="wrap">
    <div>
      <h1><?= h($title) ?></h1>
      <?php if ((string)cfg('event_date') !== ''): ?><div class="date"><?= h((string)cfg('event_date')) ?></div><?php endif; ?>
      <?php if (trim((string)cfg('intro')) !== ''): ?><p class="lead"><?= nl2br(h((string)cfg('intro'))) ?></p><?php endif; ?>
      <a class="btn" href="#inschrijven"><?= $open ? 'Inschrijven' : 'Bekijk je inschrijving' ?> <?= $icon['pijl'] ?></a>
    </div>
  </div>
  <svg class="wave" viewBox="0 0 1440 110" preserveAspectRatio="none" aria-hidden="true"><path fill="#f6f9fc" d="M0,70 C240,120 420,10 720,40 C1000,68 1180,110 1440,50 L1440,110 L0,110 Z"/></svg>
</header>

<?php $feats = cfg('features') ?: []; if (trim((string)cfg('features_title')) !== '' || $feats): ?>
<section class="center">
  <div class="blob bg-blob"></div>
  <div class="wrap">
    <?php if (trim((string)cfg('features_title')) !== ''): ?><h2 class="title"><?= h(fill_placeholders((string)cfg('features_title'))) ?></h2><?php endif; ?>
    <?php if (trim((string)cfg('features_lead')) !== ''): ?><p class="lead2"><?= nl2br(h(fill_placeholders((string)cfg('features_lead')))) ?></p><?php endif; ?>
    <?php if ($feats): ?>
    <div class="features">
      <?php foreach ($feats as $f): ?>
      <div class="feature"><div class="ic"><?= $icon[$f['icon']] ?? $icon['info'] ?></div>
        <?php if ($f['title'] !== ''): ?><h3><?= h(fill_placeholders($f['title'])) ?></h3><?php endif; ?>
        <p><?= nl2br(h(fill_placeholders($f['text']))) ?></p></div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>
</section>
<?php endif; ?>

<section>
  <div class="blob bg-blob2"></div>
  <div class="wrap when">
    <h2 class="title">Wanneer is het en welke straten doen mee?</h2>
    <div>
      <?php if ((string)cfg('event_date') !== ''): ?><p class="facts">Het running dinner is op <?= h((string)cfg('event_date')) ?>.</p><?php endif; ?>
      <p class="facts">Deze straten doen mee:</p>
      <ul><?php foreach ($streets as $st): ?><li><?= h($st) ?></li><?php endforeach; ?></ul>
      <?php if ($deadlineTs): ?>
        <p class="cd-label"><?= $open ? 'Inschrijven kan nog tot ' . h(deadline_label()) . ':' : 'De inschrijving is gesloten.' ?></p>
        <?php if ($open): ?>
        <div class="countdown" id="cd" data-end="<?= $deadlineTs ?>">
          <div><b><?= $cd[0] ?></b><span>Dagen</span></div><div><b><?= sprintf('%02d', $cd[1]) ?></b><span>Uren</span></div>
          <div><b><?= sprintf('%02d', $cd[2]) ?></b><span>Minuten</span></div><div><b><?= sprintf('%02d', $cd[3]) ?></b><span>Seconden</span></div>
        </div>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>
</section>

<?php if (cfg('show_program')): ?>
<section class="center">
  <div class="wrap">
    <?php if (trim((string)cfg('program_title')) !== ''): ?><h2 class="title"><?= h(fill_placeholders((string)cfg('program_title'))) ?></h2><?php endif; ?>
    <?php if (trim((string)cfg('program_lead')) !== ''): ?><p class="lead2"><?= nl2br(h(fill_placeholders((string)cfg('program_lead')))) ?></p><?php endif; ?>
    <div class="timeline">
      <?php foreach (program_rows() as [$t, $what, $where]): ?>
        <div class="step"><div class="t"><?= h($t) ?></div><div class="left"><h3><?= h($what) ?></h3><p><?= h($where) ?></p></div></div>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<?php endif; ?>

<section class="form-sec" id="inschrijven">
  <div class="wrap">
    <h2 class="title center"><?= $own ? 'Jullie inschrijving' : 'Inschrijven' ?></h2>

    <?php if ($flash): ?><div class="note ok"><?= h($flash[1]) ?></div><?php endif; ?>
    <?php if (!$open): ?><div class="note warn">De inschrijving is gesloten<?= deadline_label() !== '' ? ' sinds ' . h(deadline_label()) : '' ?>.</div><?php endif; ?>
    <?php if ($errors): ?><div class="note err"><ul><?php foreach ($errors as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul></div><?php endif; ?>

    <?php if ($open || $own): $dis = $open ? '' : ' disabled'; ?>
    <form method="post" action="#inschrijven" class="formcard" autocomplete="on">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save">
      <div class="hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

      <h3>Waar koken jullie?</h3>
      <div class="grid3">
        <div><label for="street">Straat</label>
          <select id="street" name="street" required<?= $dis ?>>
            <option value="">Kies je straat…</option>
            <?php foreach ($streets as $st): ?><option value="<?= h($st) ?>"<?= $values['street'] === $st ? ' selected' : '' ?>><?= h($st) ?></option><?php endforeach; ?>
          </select></div>
        <div><label for="number">Huisnummer</label><input type="text" id="number" name="number" maxlength="12" required autocomplete="off" enterkeyhint="next" value="<?= h($values['number']) ?>"<?= $dis ?>></div>
      </div>

      <h3>Wie zijn jullie?</h3>
      <p class="hint">Gebruik de namen waarmee de buren jullie kennen; die staan op de avond in de appgroep.</p>
      <div class="grid2">
        <div><label for="name1">Naam deelnemer 1</label><input type="text" id="name1" name="name1" maxlength="60" required autocomplete="name" autocapitalize="words" enterkeyhint="next" value="<?= h($values['name1']) ?>"<?= $dis ?>></div>
        <div><label for="name2">Naam deelnemer 2</label><input type="text" id="name2" name="name2" maxlength="60" required autocomplete="off" autocapitalize="words" enterkeyhint="next" value="<?= h($values['name2']) ?>"<?= $dis ?>></div>
        <div><label for="phone1">Mobiel <span class="who" data-who="1"><?= h(trim((string)$values['name1']) !== '' ? (string)$values['name1'] : 'deelnemer 1') ?></span> <span class="hint">(voor de appgroep)</span></label><input type="tel" id="phone1" name="phone1" maxlength="20" inputmode="tel" autocomplete="tel" enterkeyhint="next" value="<?= h($values['phone1']) ?>"<?= $dis ?>></div>
        <div><label for="phone2">Mobiel <span class="who" data-who="2"><?= h(trim((string)$values['name2']) !== '' ? (string)$values['name2'] : 'deelnemer 2') ?></span> <span class="hint">(voor de appgroep)</span></label><input type="tel" id="phone2" name="phone2" maxlength="20" inputmode="tel" autocomplete="off" enterkeyhint="next" value="<?= h($values['phone2']) ?>"<?= $dis ?>></div>
      </div>

      <h3>Eten en wensen</h3>
      <p class="hint">Dieetwensen per persoon: jullie zitten als gast aan verschillende tafels. De koks zien alleen de wensen, niet van wie ze zijn.</p>
      <div class="grid2">
        <div><label for="diet1">Dieetwensen <span class="who" data-who="1"><?= h(trim((string)$values['name1']) !== '' ? (string)$values['name1'] : 'deelnemer 1') ?></span></label><input type="text" id="diet1" name="diet1" maxlength="300" enterkeyhint="next" placeholder="bijv. vegetarisch, geen noten" value="<?= h($values['diet1']) ?>"<?= $dis ?>></div>
        <div><label for="diet2">Dieetwensen <span class="who" data-who="2"><?= h(trim((string)$values['name2']) !== '' ? (string)$values['name2'] : 'deelnemer 2') ?></span></label><input type="text" id="diet2" name="diet2" maxlength="300" enterkeyhint="next" value="<?= h($values['diet2']) ?>"<?= $dis ?>></div>
      </div>
      <?php if (cfg('course_pref')): ?>
        <label for="course_pref">Voorkeur voor wat jullie verzorgen <span class="hint">(we houden er rekening mee waar het kan)</span></label>
        <select id="course_pref" name="course_pref"<?= $dis ?>>
          <option value="">Geen voorkeur</option>
          <?php foreach (courses() as $k => $lbl): ?><option value="<?= h($k) ?>"<?= $values['course_pref'] === $k ? ' selected' : '' ?>><?= h($lbl) ?></option><?php endforeach; ?>
        </select>
      <?php endif; ?>
      <label for="remarks">Overige opmerkingen</label>
      <textarea id="remarks" name="remarks" maxlength="1000"<?= $dis ?>><?= h($values['remarks']) ?></textarea>

      <?php if ($open): ?>
        <label class="check"><input type="checkbox" name="consent" value="1" required<?= $own ? ' checked' : '' ?>>
          <span>Wij geven toestemming om deze gegevens te gebruiken voor de organisatie van dit running dinner. Alleen de organisatoren zien ze; na afloop worden ze verwijderd.</span></label>
        <div class="submit"><button class="btn" type="submit"><?= $own ? 'Wijzigingen opslaan' : 'Inschrijven' ?></button></div>
      <?php endif; ?>
    </form>
    <?php endif; ?>
  </div>
</section>

<footer><?= h((string)(cfg('contact') ?? '')) ?></footer>

<script nonce="<?= h($nonce) ?>">
(function () {
  ['1', '2'].forEach(function (n) {
    var input = document.getElementById('name' + n); if (!input) return;
    var spans = document.querySelectorAll('.who[data-who="' + n + '"]');
    function upd() { var v = input.value.trim(); spans.forEach(function (s) { s.textContent = v || ('deelnemer ' + n); }); }
    input.addEventListener('input', upd); upd();
  });
})();
(function () {
  var el = document.getElementById('cd'); if (!el) return;
  var end = +el.dataset.end * 1000, b = el.querySelectorAll('b');
  function pad(n) { return (n < 10 ? '0' : '') + n; }
  function tick() {
    var s = Math.max(0, Math.floor((end - Date.now()) / 1000));
    b[0].textContent = Math.floor(s / 86400); b[1].textContent = pad(Math.floor(s % 86400 / 3600));
    b[2].textContent = pad(Math.floor(s % 3600 / 60)); b[3].textContent = pad(s % 60);
  }
  tick(); setInterval(tick, 1000);
})();
</script>
<?php
$body = (string)ob_get_clean();
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
   . '<meta name="robots" content="noindex,nofollow"><title>' . h($title) . '</title>'
   . '<style nonce="' . h($nonce) . '">' . $css . '</style></head><body>' . $body . '</body></html>';
