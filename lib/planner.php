<?php
declare(strict_types=1);

if (!defined('RD')) { http_response_code(403); exit; }

/**
 * Verdeling running dinner.
 *
 * Model (gelijk aan vorige editie):
 *  - Elk kookduo (role = kook) kookt precies één gang thuis; beide partners zijn dan gastheer/-vrouw.
 *  - In de andere gangen zijn beide personen los gast; partners zitten bij voorkeur aan verschillende tafels.
 *  - Duo's met role = gast koken niet (bijv. organisatoren die het aperitief verzorgen).
 *  - Doel: zo min mogelijk herhaalde ontmoetingen tussen personen, tafels zo gelijk mogelijk.
 *
 * Methode: kookgangen verdelen (vast > voorkeur > willekeurig), daarna per gang een gebalanceerde
 * startindeling en simulated annealing met wissels van twee gasten binnen dezelfde gang.
 * Meerdere herstarts; de beste oplossing wint.
 */
function plan_run(array $regs, array $opt = []): array
{
    $restarts   = max(1, (int)($opt['restarts'] ?? 8));
    $iterations = max(1000, (int)($opt['iterations'] ?? 40000));
    $seed       = (int)($opt['seed'] ?? random_int(1, 999999));
    $split      = (bool)($opt['split_partners'] ?? true);
    mt_srand($seed);

    $regs = array_values($regs);
    $n = count($regs);
    $P = 2 * $n;
    $cooks = [];
    foreach ($regs as $i => $r) if ($r['role'] === 'kook') $cooks[] = $i;
    $K = count($cooks);
    if ($K < 3) return ['error' => 'Minimaal 3 kookduo\'s nodig (nu ' . $K . ').'];

    // capaciteit per gang: zo gelijk mogelijk, rest eerst naar hoofd, dan voor
    $cap = ['voor' => intdiv($K, 3), 'hoofd' => intdiv($K, 3), 'na' => intdiv($K, 3)];
    $rest = $K % 3;
    foreach (['hoofd', 'voor'] as $c) if ($rest-- > 0) $cap[$c]++;

    $fixedCount = ['voor' => 0, 'hoofd' => 0, 'na' => 0];
    foreach ($cooks as $i) if (isset($fixedCount[$regs[$i]['course']])) $fixedCount[$regs[$i]['course']]++;
    foreach ($fixedCount as $c => $f) {
        if ($f > $cap[$c]) return ['error' => "Te veel duo's vast ingedeeld op " . COURSES[$c] . " ($f, max $cap[$c])."];
    }

    $isCook = array_fill(0, $P, false);
    foreach ($cooks as $i) { $isCook[2 * $i] = true; $isCook[2 * $i + 1] = true; }

    $WP = 1000; // straf: partners samen aan tafel als gast
    $f = function (int $a, int $b, int $m) use ($isCook, $split, $WP): int {
        if (($a ^ 1) === $b) {
            if (!$split) return 0;
            $base = $isCook[$a] ? 1 : 0;
            return $m > $base ? $WP * ($m - $base) : 0;
        }
        return $m > 1 ? 10 * ($m - 1) * ($m - 1) : 0;
    };

    $shuffle = function (array $a): array {
        for ($i = count($a) - 1; $i > 0; $i--) { $j = mt_rand(0, $i); [$a[$i], $a[$j]] = [$a[$j], $a[$i]]; }
        return $a;
    };

    $best = null;

    for ($run = 0; $run < $restarts; $run++) {
        /* 1. gangen toewijzen */
        $left = $cap;
        $courseOf = [];
        $todo = [];
        foreach ($cooks as $i) {
            $c = $regs[$i]['course'];
            if (isset($left[$c])) { $courseOf[$i] = $c; $left[$c]--; } else $todo[] = $i;
        }
        $todo = $shuffle($todo);
        $rest2 = [];
        foreach ($todo as $i) {
            $p = $regs[$i]['course_pref'];
            if (isset($left[$p]) && $left[$p] > 0) { $courseOf[$i] = $p; $left[$p]--; } else $rest2[] = $i;
        }
        foreach ($rest2 as $i) {
            arsort($left);
            $c = array_key_first($left);
            $courseOf[$i] = $c; $left[$c]--;
        }

        /* 2. startindeling per gang */
        $rounds = array_keys(COURSES);
        $members = [];   // [r][t] => [persoon => true]
        $tableOf = [];   // [r][persoon] => t
        $hostReg = [];   // [r][t] => reg-index
        $guests  = [];   // [r] => [personen]
        foreach ($rounds as $r) {
            $hosts = array_keys(array_filter($courseOf, fn($c) => $c === $r));
            $hosts = $shuffle($hosts);
            $T = count($hosts);
            foreach ($hosts as $t => $i) {
                $hostReg[$r][$t] = $i;
                $members[$r][$t] = [2 * $i => true, 2 * $i + 1 => true];
                $tableOf[$r][2 * $i] = $t; $tableOf[$r][2 * $i + 1] = $t;
            }
            $units = [];
            for ($i = 0; $i < $n; $i++) if (($courseOf[$i] ?? null) !== $r) $units[] = [2 * $i, 2 * $i + 1];
            $flat = array_merge(...($shuffle($units) ?: [[]]));
            $off = mt_rand(0, $T - 1);
            $guests[$r] = $flat;
            foreach ($flat as $k => $p) {
                $t = ($off + $k) % $T;
                $members[$r][$t][$p] = true;
                $tableOf[$r][$p] = $t;
            }
        }

        /* 3. ontmoetingsmatrix + kosten */
        $m = array_fill(0, $P, array_fill(0, $P, 0));
        foreach ($rounds as $r) foreach ($members[$r] as $tab) {
            $ps = array_keys($tab);
            foreach ($ps as $x) foreach ($ps as $y) if ($x < $y) { $m[$x][$y]++; $m[$y][$x]++; }
        }
        $cost = 0;
        for ($a = 0; $a < $P; $a++) for ($b = $a + 1; $b < $P; $b++) $cost += $f($a, $b, $m[$a][$b]);

        /* 4. simulated annealing */
        $T0 = 6.0; $T1 = 0.02;
        $roundsWithSwaps = array_values(array_filter($rounds, fn($r) => count($members[$r]) > 1 && count($guests[$r]) > 1));
        if ($roundsWithSwaps) {
            for ($it = 0; $it < $iterations; $it++) {
                $temp = $T0 * (($T1 / $T0) ** ($it / $iterations));
                $r = $roundsWithSwaps[mt_rand(0, count($roundsWithSwaps) - 1)];
                $g = $guests[$r];
                $a = $g[mt_rand(0, count($g) - 1)];
                $b = $g[mt_rand(0, count($g) - 1)];
                $ta = $tableOf[$r][$a]; $tb = $tableOf[$r][$b];
                if ($ta === $tb) continue;

                $d = 0;
                foreach ($members[$r][$ta] as $x => $_) {
                    if ($x === $a) continue;
                    $d += $f($a, $x, $m[$a][$x] - 1) - $f($a, $x, $m[$a][$x]);
                    $d += $f($b, $x, $m[$b][$x] + 1) - $f($b, $x, $m[$b][$x]);
                }
                foreach ($members[$r][$tb] as $y => $_) {
                    if ($y === $b) continue;
                    $d += $f($a, $y, $m[$a][$y] + 1) - $f($a, $y, $m[$a][$y]);
                    $d += $f($b, $y, $m[$b][$y] - 1) - $f($b, $y, $m[$b][$y]);
                }
                if ($d > 0 && mt_rand() / mt_getrandmax() >= exp(-$d / $temp)) continue;

                foreach ($members[$r][$ta] as $x => $_) {
                    if ($x === $a) continue;
                    $m[$a][$x]--; $m[$x][$a]--; $m[$b][$x]++; $m[$x][$b]++;
                }
                foreach ($members[$r][$tb] as $y => $_) {
                    if ($y === $b) continue;
                    $m[$a][$y]++; $m[$y][$a]++; $m[$b][$y]--; $m[$y][$b]--;
                }
                unset($members[$r][$ta][$a], $members[$r][$tb][$b]);
                $members[$r][$ta][$b] = true; $members[$r][$tb][$a] = true;
                $tableOf[$r][$a] = $tb; $tableOf[$r][$b] = $ta;
                $cost += $d;
            }
        }

        if ($best === null || $cost < $best['cost']) {
            $best = compact('cost', 'courseOf', 'members', 'hostReg', 'm');
        }
    }

    /* 5. resultaat */
    $pid = fn(int $p) => [(int)$regs[intdiv($p, 2)]['id'], $p % 2];
    $out = ['seed' => $seed, 'cost' => $best['cost'], 'created' => date('Y-m-d H:i'), 'rounds' => [], 'courses' => []];
    foreach ($best['courseOf'] as $i => $c) $out['courses'][(int)$regs[$i]['id']] = $c;
    foreach (array_keys(COURSES) as $r) {
        $out['rounds'][$r] = [];
        foreach ($best['members'][$r] as $t => $tab) {
            $hi = $best['hostReg'][$r][$t];
            $gs = [];
            foreach (array_keys($tab) as $p) if (intdiv($p, 2) !== $hi) $gs[] = $pid($p);
            usort($gs, fn($x, $y) => $x <=> $y);
            $out['rounds'][$r][] = ['host' => (int)$regs[$hi]['id'], 'guests' => $gs];
        }
    }

    // statistiek
    $m = $best['m'];
    $repeat = 0; $maxM = 0; $partnerTogether = 0; $met = [];
    for ($a = 0; $a < $P; $a++) {
        $met[$a] = 0;
        for ($b = 0; $b < $P; $b++) {
            if ($a === $b) continue;
            if ($m[$a][$b] > 0 && ($a ^ 1) !== $b) $met[$a]++;
            if ($b > $a) {
                if (($a ^ 1) === $b) { if ($m[$a][$b] > ($isCook[$a] ? 1 : 0)) $partnerTogether++; }
                else { if ($m[$a][$b] > 1) $repeat++; $maxM = max($maxM, $m[$a][$b]); }
            }
        }
    }
    $out['stats'] = [
        'duos' => $n, 'personen' => $P, 'kookduos' => $K, 'per_gang' => $cap,
        'herhaalde_ontmoetingen' => $repeat, 'max_keer_zelfde_persoon' => $maxM,
        'partners_samen_als_gast' => $partnerTogether,
        'gem_unieke_ontmoetingen' => $P ? round(array_sum($met) / $P, 1) : 0,
        'min_unieke_ontmoetingen' => $met ? min($met) : 0,
    ];
    // ondergrens voor herhaalde ontmoetingen: per paar gangen personen zo gelijk mogelijk over (tafel x tafel) verdeeld
    $lb = 0;
    $T = array_map(fn($c) => $cap[$c], array_keys(COURSES));
    for ($x = 0; $x < 3; $x++) for ($y = $x + 1; $y < 3; $y++) {
        $cells = $T[$x] * $T[$y]; $q = intdiv($P, $cells); $rem = $P % $cells;
        $lb += $rem * intdiv(($q + 1) * $q, 2) + ($cells - $rem) * intdiv($q * ($q - 1), 2);
    }
    $out['stats']['ondergrens_herhalingen'] = $lb;
    $out['reg_fingerprint'] = reg_fingerprint($regs);
    return $out;
}

/** Wijzigt als inschrijvingen of hun rol/gang wijzigen; gebruikt om een verouderde planning te signaleren. */
function reg_fingerprint(array $regs): string
{
    $s = '';
    foreach ($regs as $r) $s .= $r['id'] . ':' . $r['role'] . ':' . $r['course'] . ':' . $r['updated_at'] . '|';
    return substr(hash('sha256', $s), 0, 16);
}
