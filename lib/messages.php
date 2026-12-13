<?php
declare(strict_types=1);

if (!defined('RD')) { http_response_code(403); exit; }

function minus_minutes(string $hhmm, int $min): string
{
    [$h, $m] = array_map('intval', explode(':', $hhmm));
    $t = ($h * 60 + $m - $min + 1440) % 1440;
    return sprintf('%02d:%02d', intdiv($t, 60), $t % 60);
}

function join_nl(array $items): string
{
    $items = array_values($items);
    if (count($items) <= 1) return $items[0] ?? '';
    $last = array_pop($items);
    return implode(', ', $items) . ' en ' . $last;
}

function person_name(array $regsById, array $ref): string
{
    $r = $regsById[$ref[0]] ?? null;
    return $r ? ($ref[1] === 0 ? $r['name1'] : $r['name2']) : '?';
}

function person_diet(array $regsById, array $ref): string
{
    $r = $regsById[$ref[0]] ?? null;
    return $r ? ($ref[1] === 0 ? $r['diet1'] : $r['diet2']) : '';
}

function host_label(array $r): string
{
    return $r['name1'] . ' en ' . $r['name2'] . ' (' . addr($r) . ')';
}

/** Waar een gezamenlijk onderdeel plaatsvindt: bij het verzorgende duo, anders de ingestelde locatie. */
function samen_location(array $item, array $plan, array $regsById): string
{
    $hosts = array_values(array_filter(array_map(fn($id) => $regsById[$id] ?? null, $plan['samen'][$item['id']] ?? [])));
    if ($hosts) return 'bij ' . join_nl(array_map('host_label', $hosts));
    return $item['location'] !== '' ? $item['location'] : '[locatie nog invullen]';
}

function table_blocks(array $tables, array $regsById): string
{
    $out = [];
    $n = count($tables);
    foreach ($tables as $i => $tab) {
        $host = host_label($regsById[$tab['host']]);
        $names = join_nl(array_map(fn($g) => person_name($regsById, $g), $tab['guests']));
        if ($i === 0) $intro = "De volgende deelnemers mogen zich melden bij $host:";
        elseif ($i === $n - 1 && $n > 1) $intro = "En bij $host kunnen aanschuiven:";
        elseif ($i % 2 === 1) $intro = "De volgende deelnemers worden verwacht bij $host:";
        else $intro = "Bij $host schuiven aan:";
        $out[] = $intro . "\n" . $names;
    }
    return implode("\n\n", $out);
}

/** App-berichten voor de avond. Lijst [titel, verzendtijd, tekst]. */
function whatsapp_messages(array $plan, array $regsById): array
{
    $items = array_values(program());
    $end = (string)cfg('end_time');
    $first = $items[0];
    $msgs = [];

    $start = $first['mode'] === 'samen'
        ? "We starten om {$first['time']} gezamenlijk met: " . lc_first($first['name']) . ', ' . samen_location($first, $plan, $regsById) . ".\n"
        : "We starten om {$first['time']} met: " . lc_first($first['name']) . ". Tien minuten van tevoren lees je hier waar je verwacht wordt.\n";
    $lines = implode("\n", array_map(fn($it) => $it['time'] . ' ' . $it['name'], $items));
    $msgs[] = ['Welkom in de appgroep', 'ochtend van de dag zelf',
        "Vanavond is het zover: het running dinner!\n"
        . "Alle deelnemers zijn toegevoegd aan deze app-groep, dus klik op groepsinfo om te zien wie er meedoen.\n\n"
        . $start
        . "De planning voor de avond ziet er als volgt uit:\n$lines\n\n"
        . "Hou vanavond deze appgroep in de gaten, want hierin geven we steeds tien minuten van tevoren aan waar je het volgende onderdeel verwacht wordt.\n\n"
        . "Veel plezier met de voorbereidingen!"];

    $tableRound = 0;
    foreach ($items as $k => $it) {
        if ($k === 0 && $it['mode'] === 'samen') continue;    // staat al in het welkomstbericht
        $next = $items[$k + 1] ?? null;
        $outro = $next
            ? "Om " . minus_minutes($next['time'], 10) . " ontvangen jullie een nieuwe app waarin staat waar je je om {$next['time']} kunt melden voor: " . lc_first($next['name']) . '.'
            : "We sluiten af rond $end.";

        if ($it['mode'] === 'tafels') {
            $tableRound++;
            $head = $tableRound === 1
                ? "Het is tijd voor de eerste ronde: " . lc_first($it['name']) . "!\nDeze start om {$it['time']} uur."
                : "Hebben jullie lekker gegeten? Volgende ronde: " . lc_first($it['name']) . ", om {$it['time']} uur.";
            $body = $head . "\n\n" . table_blocks($plan['rounds'][$it['id']] ?? [], $regsById) . "\n\n" . $outro . "\n\nSucces koks en eet smakelijk!";
        } else {
            $body = ($next ? '' : "Alle gangen zitten achter de kiezen!\n")
                . "Om {$it['time']} worden jullie allemaal verwacht voor: " . lc_first($it['name']) . ', ' . samen_location($it, $plan, $regsById) . ".\n"
                . $outro . "\nTot zo!";
        }
        $msgs[] = [$it['name'], minus_minutes($it['time'], 10), $body];
    }
    return $msgs;
}

/** Briefje per verzorgend duo: onderdeel, tijd, aantal gasten, anonieme dieetwensen. */
function cook_briefings(array $plan, array $regsById): array
{
    $items = array_column(program(), null, 'id');
    $out = [];
    $everyone = [];
    foreach ($regsById as $r) { $everyone[] = [(int)$r['id'], 0]; $everyone[] = [(int)$r['id'], 1]; }

    $brief = function (array $r, array $it, array $guestRefs, bool $samen) use ($regsById): string {
        $diets = [];
        foreach ($guestRefs as $g) { $d = trim(person_diet($regsById, $g)); if ($d !== '') $diets[] = '- ' . $d; }
        $n = count($guestRefs);
        $count = $samen
            ? "Jullie ontvangen alle deelnemers: $n personen (jullie zelf niet meegeteld)."
            : "Jullie krijgen $n gasten; met jullie zelf erbij zitten jullie met " . ($n + 2) . " personen aan tafel.";
        return "Hoi {$r['name1']} en {$r['name2']},\n\n"
            . "Jullie verzorgen: " . lc_first($it['name']) . ", om {$it['time']} uur, bij jullie thuis (" . addr($r) . ").\n"
            . $count . "\n\n"
            . ($diets ? "Houd rekening met de volgende dieetwensen:\n" . implode("\n", $diets) : "Er zijn geen dieetwensen doorgegeven.")
            . ($samen ? '' : "\n\nWie er precies komt, blijft een verrassing tot de avond zelf.")
            . "\n\nVeel kookplezier!";
    };

    foreach ($items as $id => $it) {
        if ($it['mode'] === 'tafels') {
            foreach ($plan['rounds'][$id] ?? [] as $tab) {
                $r = $regsById[$tab['host']];
                $out[] = [$r, $id, $brief($r, $it, $tab['guests'], false)];
            }
        } else {
            foreach ($plan['samen'][$id] ?? [] as $hid) {
                $r = $regsById[$hid];
                $guests = array_values(array_filter($everyone, fn($g) => $g[0] !== (int)$hid));
                $out[] = [$r, $id, $brief($r, $it, $guests, true)];
            }
        }
    }
    return $out;
}
