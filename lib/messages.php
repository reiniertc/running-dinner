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

/** WhatsApp-berichten in het format van de vorige editie. Geeft lijst [titel, verzendtijd, tekst]. */
function whatsapp_messages(array $plan, array $regsById): array
{
    $p = cfg('program');
    $msgs = [];

    $msgs[] = ['Welkom in de appgroep', 'ochtend van de dag zelf',
        "Vanavond is het zover: het running dinner!\n"
        . "Alle deelnemers zijn toegevoegd aan deze app-groep, dus klik op groepsinfo om te zien wie er meedoen.\n\n"
        . "We starten om {$p['aperitief']} gezamenlijk met een aperitief " . cfg('aperitief_location') . ".\n"
        . "De planning voor de avond ziet er als volgt uit:\n"
        . "{$p['aperitief']} Aperitief\n{$p['voor']} Voorgerecht\n{$p['hoofd']} Hoofdgerecht\n{$p['na']} Nagerecht\n{$p['borrel']} Afsluitende borrel\n\n"
        . "Hou vanavond deze appgroep in de gaten, want hierin geven we steeds tien minuten van tevoren aan waar je de gang erna verwacht wordt.\n\n"
        . "Veel plezier met de voorbereidingen!"];

    $msgs[] = ['Ronde 1 – voorgerecht', minus_minutes($p['voor'], 10),
        "Het is tijd voor de allereerste ronde: het voorgerecht!\nDeze gang start om {$p['voor']} uur.\n\n"
        . table_blocks($plan['rounds']['voor'], $regsById) . "\n\n"
        . "Om " . minus_minutes($p['hoofd'], 10) . " ontvangen jullie een nieuwe app waarin staat waar je je om {$p['hoofd']} kunt melden voor het hoofdgerecht.\n"
        . "Succes koks en eet smakelijk!"];

    $msgs[] = ['Ronde 2 – hoofdgerecht', minus_minutes($p['hoofd'], 10),
        "Hebben jullie lekker gegeten? Om {$p['hoofd']} worden jullie verwacht voor het hoofdgerecht.\n\n"
        . table_blocks($plan['rounds']['hoofd'], $regsById) . "\n\n"
        . "Om " . minus_minutes($p['na'], 10) . " ontvangen jullie een nieuwe app waarin staat waar je je om {$p['na']} kunt melden voor het dessert.\n\n"
        . "Succes koks en smakelijke voortzetting!"];

    $msgs[] = ['Ronde 3 – dessert', minus_minutes($p['na'], 10),
        "Na jullie (vast heerlijke) hoofdgerecht worden jullie om {$p['na']} verwacht voor het dessert.\n\n"
        . table_blocks($plan['rounds']['na'], $regsById) . "\n\n"
        . "Om " . minus_minutes($p['borrel'], 10) . " ontvangen jullie een nieuwe app waarin staat waar je je om {$p['borrel']} kunt melden voor de afsluitende borrel.\n\n"
        . "Succes koks en geniet van deze laatste ronde!"];

    $msgs[] = ['Ronde 4 – afsluitende borrel', minus_minutes($p['borrel'], 10),
        "Alle gangen zitten achter de kiezen!\n"
        . "We sluiten gezamenlijk af met een drankje tot een uurtje of {$p['einde']}.\n"
        . "Je wordt daarvoor om {$p['borrel']} verwacht " . cfg('borrel_location') . ".\nTot zo!"];

    return $msgs;
}

/** Briefje per kookduo: gang, aantal gasten, dieetwensen (vooraf te sturen). */
function cook_briefings(array $plan, array $regsById): array
{
    $p = cfg('program');
    $out = [];
    foreach ($plan['rounds'] as $course => $tables) {
        foreach ($tables as $tab) {
            $r = $regsById[$tab['host']];
            $diets = [];
            foreach ($tab['guests'] as $g) {
                $d = trim(person_diet($regsById, $g));
                if ($d !== '') $diets[] = '- ' . $d;
            }
            $total = count($tab['guests']) + 2;
            $txt = "Hoi {$r['name1']} en {$r['name2']},\n\n"
                . "Jullie verzorgen het " . strtolower(COURSES[$course]) . ", aanvang {$p[$course]} uur, bij jullie thuis (" . addr($r) . ").\n"
                . "Jullie krijgen " . count($tab['guests']) . " gasten; met jullie zelf erbij zitten jullie met $total personen aan tafel.\n\n"
                . ($diets ? "Houd rekening met de volgende dieetwensen:\n" . implode("\n", $diets) : "Er zijn geen dieetwensen doorgegeven voor jullie tafel.")
                . "\n\nWie er precies komt, blijft een verrassing tot de avond zelf.\nVeel kookplezier!";
            $out[] = [$r, $course, $tab, $txt];
        }
    }
    return $out;
}
