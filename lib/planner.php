<?php
declare(strict_types=1);

if (!defined('RD')) { http_response_code(403); exit; }

/**
 * Verdeling running dinner.
 *
 * - Elk kookduo (role = kook) verzorgt precies één programmaonderdeel.
 * - Onderdeel 'samen' (bijv. aperitief, borrel): verzorgd door de vast ingedeelde duo's, anders door
 *   één duo met die voorkeur, anders door niemand (dan geldt de locatie uit de instellingen).
 * - Onderdelen 'tafels': de overige kookduo's worden er gelijk over verdeeld (vast > voorkeur > willekeurig);
 *   alle andere personen zijn los gast, partners bij voorkeur aan verschillende tafels.
 * - Doel: zo min mogelijk herhaalde ontmoetingen aan tafel, tafels zo gelijk mogelijk.
 *
 * Methode: per herstart een indeling van de onderdelen, gebalanceerde startindeling per tafelronde en
 * simulated annealing met wissels van twee gasten binnen dezelfde ronde. De beste herstart wint.
 */
function plan_run(array $regs, array $program, array $opt = []): array
{
    $restarts   = max(1, (int)($opt['restarts'] ?? 8));
    $iterations = max(1000, (int)($opt['iterations'] ?? 40000));
    $seed       = (int)($opt['seed'] ?? random_int(1, 999999));
    $split      = (bool)($opt['split_partners'] ?? true);
    mt_srand($seed);

    $items = array_column($program, null, 'id');
    $tableIds = array_values(array_map(fn($i) => $i['id'], array_filter($program, fn($i) => $i['mode'] === 'tafels')));
    $samenIds = array_values(array_map(fn($i) => $i['id'], array_filter($program, fn($i) => $i['mode'] === 'samen')));
    if (!$tableIds) return ['error' => 'Het programma heeft geen onderdeel "aan tafels".'];

    $regs = array_values($regs);
    $n = count($regs);
    $P = 2 * $n;
    $cooks = [];
    foreach ($regs as $i => $r) if ($r['role'] === 'kook') $cooks[] = $i;

    $shuffle = function (array $a): array {
        for ($i = count($a) - 1; $i > 0; $i--) { $j = mt_rand(0, $i); [$a[$i], $a[$j]] = [$a[$j], $a[$i]]; }
        return $a;
    };

    // vaste indelingen
    $fixed = [];
    foreach ($cooks as $i) if (isset($items[$regs[$i]['course']])) $fixed[$i] = $regs[$i]['course'];
    $fixedSamen = array_filter($fixed, fn($c) => $items[$c]['mode'] === 'samen');
    $tableHostsPossible = count($cooks) - count($fixedSamen);
    // minimaal aantal kookduo's per tafelronde: iedereen moet aan tafel passen (max. aan tafel incl. kokers)
    $min = [];
    foreach ($tableIds as $tid) $min[$tid] = max(1, (int)ceil($P / max(3, (int)($items[$tid]['size'] ?? 6))));
    $fixedTable = array_count_values(array_filter($fixed, fn($c) => $items[$c]['mode'] === 'tafels'));
    $need = 0;
    foreach ($min as $tid => $mn) $need += max($mn, $fixedTable[$tid] ?? 0);
    if ($tableHostsPossible < $need) {
        $detail = implode(', ', array_map(fn($tid) => $items[$tid]['name'] . ' ' . $min[$tid], $tableIds));
        return ['error' => "Te weinig kookduo's: met $P deelnemers zijn minimaal $need kookduo's voor de tafelrondes nodig ($detail), er zijn er $tableHostsPossible beschikbaar. "
            . 'Verhoog "max. aan tafel", verwijder een tafelronde, of zet duo\'s van "alleen gast" op "kookt".'];
    }

    $WP = 1000;
    $best = null;

    for ($run = 0; $run < $restarts; $run++) {
        /* 1. onderdelen toewijzen */
        $courseOf = $fixed;
        foreach ($samenIds as $sid) {
            if (in_array($sid, $courseOf, true)) continue;
            $cand = array_values(array_filter($cooks, fn($i) => !isset($courseOf[$i]) && $regs[$i]['course_pref'] === $sid));
            $tableCapable = count(array_filter($cooks, fn($i) => !isset($courseOf[$i]) || $items[$courseOf[$i]]['mode'] === 'tafels'));
            if ($cand && $tableCapable - 1 >= $need) $courseOf[$cand[mt_rand(0, count($cand) - 1)]] = $sid;
        }
        $free = array_values(array_filter($cooks, fn($i) => !isset($courseOf[$i])));
        $K = count($free) + count(array_filter($courseOf, fn($c) => $items[$c]['mode'] === 'tafels'));
        // capaciteit: eerst het minimum (en vaste indelingen), rest bij de ronde met de minste tafels
        $cap = [];
        foreach ($tableIds as $tid) $cap[$tid] = max($min[$tid], $fixedTable[$tid] ?? 0);
        for ($x = array_sum($cap); $x < $K; $x++) { asort($cap); $cap[array_key_first($cap)]++; }
        $cap = array_merge(array_flip($tableIds), $cap);
        $left = $cap;
        foreach ($courseOf as $c) if (isset($left[$c])) $left[$c]--;
        foreach ($left as $c => $l) if ($l < 0) return ['error' => 'Te veel duo\'s vast ingedeeld op ' . $items[$c]['name'] . '.'];
        $rest = [];
        foreach ($shuffle($free) as $i) {
            $p = $regs[$i]['course_pref'];
            if (isset($left[$p]) && $left[$p] > 0) { $courseOf[$i] = $p; $left[$p]--; } else $rest[] = $i;
        }
        foreach ($rest as $i) {
            arsort($left);
            $c = array_key_first($left);
            $courseOf[$i] = $c; $left[$c]--;
        }

        $tableHost = array_fill(0, $P, false);   // partners koken samen aan tafel -> 1 'gratis' ontmoeting
        foreach ($courseOf as $i => $c) if ($items[$c]['mode'] === 'tafels') { $tableHost[2 * $i] = true; $tableHost[2 * $i + 1] = true; }
        $f = function (int $a, int $b, int $m) use ($tableHost, $split, $WP): int {
            if (($a ^ 1) === $b) {
                if (!$split) return 0;
                $base = $tableHost[$a] ? 1 : 0;
                return $m > $base ? $WP * ($m - $base) : 0;
            }
            return $m > 1 ? 10 * ($m - 1) * ($m - 1) : 0;
        };

        /* 2. startindeling per tafelronde */
        $members = []; $tableOf = []; $hostReg = []; $guests = [];
        foreach ($tableIds as $r) {
            $hosts = $shuffle(array_keys(array_filter($courseOf, fn($c) => $c === $r)));
            $Tn = count($hosts);
            foreach ($hosts as $t => $i) {
                $hostReg[$r][$t] = $i;
                $members[$r][$t] = [2 * $i => true, 2 * $i + 1 => true];
                $tableOf[$r][2 * $i] = $t; $tableOf[$r][2 * $i + 1] = $t;
            }
            $units = [];
            for ($i = 0; $i < $n; $i++) if (($courseOf[$i] ?? null) !== $r) $units[] = [2 * $i, 2 * $i + 1];
            $flat = $units ? array_merge(...$shuffle($units)) : [];
            $off = mt_rand(0, $Tn - 1);
            $guests[$r] = $flat;
            foreach ($flat as $k => $p) {
                $t = ($off + $k) % $Tn;
                $members[$r][$t][$p] = true;
                $tableOf[$r][$p] = $t;
            }
        }

        /* 3. ontmoetingsmatrix + kosten */
        $m = array_fill(0, $P, array_fill(0, $P, 0));
        foreach ($tableIds as $r) foreach ($members[$r] as $tab) {
            $ps = array_keys($tab);
            foreach ($ps as $x) foreach ($ps as $y) if ($x < $y) { $m[$x][$y]++; $m[$y][$x]++; }
        }
        $cost = 0;
        for ($a = 0; $a < $P; $a++) for ($b = $a + 1; $b < $P; $b++) $cost += $f($a, $b, $m[$a][$b]);

        /* 4. simulated annealing */
        $T0 = 6.0; $T1 = 0.02;
        $swapRounds = array_values(array_filter($tableIds, fn($r) => count($members[$r]) > 1 && count($guests[$r]) > 1));
        if ($swapRounds) {
            for ($it = 0; $it < $iterations; $it++) {
                $temp = $T0 * (($T1 / $T0) ** ($it / $iterations));
                $r = $swapRounds[mt_rand(0, count($swapRounds) - 1)];
                $g = $guests[$r];
                $a = $g[mt_rand(0, count($g) - 1)];
                $b = $g[mt_rand(0, count($g) - 1)];
                $ta = $tableOf[$r][$a]; $tb = $tableOf[$r][$b];
                if ($ta === $tb) continue;
                $d = 0;
                foreach ($members[$r][$ta] as $x => $_) {
                    if ($x === $a) continue;
                    $d += $f($a, $x, $m[$a][$x] - 1) - $f($a, $x, $m[$a][$x]) + $f($b, $x, $m[$b][$x] + 1) - $f($b, $x, $m[$b][$x]);
                }
                foreach ($members[$r][$tb] as $y => $_) {
                    if ($y === $b) continue;
                    $d += $f($a, $y, $m[$a][$y] + 1) - $f($a, $y, $m[$a][$y]) + $f($b, $y, $m[$b][$y] - 1) - $f($b, $y, $m[$b][$y]);
                }
                if ($d > 0 && mt_rand() / mt_getrandmax() >= exp(-$d / $temp)) continue;
                foreach ($members[$r][$ta] as $x => $_) { if ($x === $a) continue; $m[$a][$x]--; $m[$x][$a]--; $m[$b][$x]++; $m[$x][$b]++; }
                foreach ($members[$r][$tb] as $y => $_) { if ($y === $b) continue; $m[$a][$y]++; $m[$y][$a]++; $m[$b][$y]--; $m[$y][$b]--; }
                unset($members[$r][$ta][$a], $members[$r][$tb][$b]);
                $members[$r][$ta][$b] = true; $members[$r][$tb][$a] = true;
                $tableOf[$r][$a] = $tb; $tableOf[$r][$b] = $ta;
                $cost += $d;
            }
        }

        if ($best === null || $cost < $best['cost']) $best = compact('cost', 'courseOf', 'members', 'hostReg', 'm', 'cap', 'tableHost');
    }

    /* 5. resultaat */
    $pid = fn(int $p) => [(int)$regs[intdiv($p, 2)]['id'], $p % 2];
    $out = ['seed' => $seed, 'cost' => $best['cost'], 'created' => date('Y-m-d H:i'), 'rounds' => [], 'samen' => [], 'courses' => []];
    foreach ($best['courseOf'] as $i => $c) $out['courses'][(int)$regs[$i]['id']] = $c;
    foreach ($samenIds as $sid) {
        $out['samen'][$sid] = [];
        foreach ($best['courseOf'] as $i => $c) if ($c === $sid) $out['samen'][$sid][] = (int)$regs[$i]['id'];
    }
    foreach ($tableIds as $r) {
        $out['rounds'][$r] = [];
        foreach ($best['members'][$r] as $t => $tab) {
            $hi = $best['hostReg'][$r][$t];
            $gs = [];
            foreach (array_keys($tab) as $p) if (intdiv($p, 2) !== $hi) $gs[] = $pid($p);
            usort($gs, fn($x, $y) => $x <=> $y);
            $out['rounds'][$r][] = ['host' => (int)$regs[$hi]['id'], 'guests' => $gs];
        }
    }

    $m = $best['m'];
    $repeat = 0; $maxM = 0; $partnerTogether = 0; $met = [];
    for ($a = 0; $a < $P; $a++) {
        $met[$a] = 0;
        for ($b = 0; $b < $P; $b++) {
            if ($a === $b) continue;
            if ($m[$a][$b] > 0 && ($a ^ 1) !== $b) $met[$a]++;
            if ($b > $a) {
                if (($a ^ 1) === $b) { if ($m[$a][$b] > ($best['tableHost'][$a] ? 1 : 0)) $partnerTogether++; }
                else { if ($m[$a][$b] > 1) $repeat++; $maxM = max($maxM, $m[$a][$b]); }
            }
        }
    }
    // ondergrens herhalingen: per paar tafelrondes personen zo gelijk mogelijk over (tafel x tafel)
    $lb = 0;
    $Ts = array_values($best['cap']);
    for ($x = 0; $x < count($Ts); $x++) for ($y = $x + 1; $y < count($Ts); $y++) {
        $cells = max(1, $Ts[$x] * $Ts[$y]); $q = intdiv($P, $cells); $rem = $P % $cells;
        $lb += $rem * intdiv(($q + 1) * $q, 2) + ($cells - $rem) * intdiv($q * ($q - 1), 2);
    }
    $out['stats'] = [
        'duos' => $n, 'personen' => $P, 'kookduos' => count($cooks), 'per_gang' => $best['cap'],
        'herhaalde_ontmoetingen' => $repeat, 'max_keer_zelfde_persoon' => $maxM,
        'partners_samen_als_gast' => $partnerTogether,
        'gem_unieke_ontmoetingen' => $P ? round(array_sum($met) / $P, 1) : 0,
        'min_unieke_ontmoetingen' => $met ? min($met) : 0,
        'ondergrens_herhalingen' => $lb,
    ];
    $out['reg_fingerprint'] = reg_fingerprint($regs);
    $out['program_fingerprint'] = program_fingerprint($program);
    return $out;
}

function reg_fingerprint(array $regs): string
{
    $s = '';
    foreach ($regs as $r) $s .= $r['id'] . ':' . $r['role'] . ':' . $r['course'] . ':' . $r['updated_at'] . '|';
    return substr(hash('sha256', $s), 0, 16);
}

function program_fingerprint(array $program): string
{
    return substr(hash('sha256', json_encode(array_map(fn($i) => [$i['id'], $i['mode']], $program))), 0, 16);
}
