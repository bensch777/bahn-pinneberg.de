<?php
/**
 * Abfahrten zwischen zwei Bahnhoefen der Strecke (api/abfahrten?bhf=AP&nach=AEL,
 * abf_strecke_build): Filter nach Richtung und Ziel, Laufweg mit Ziel-Marke,
 * Teilausfall vor dem Ziel, keine direkte Fahrt zwischen den Aesten.
 */

function t_strecke(array $quellen, $ab, $nach)
{
    return abf_strecke_build(t_fetch($quellen), $ab, $nach, t_now());
}

function t_lauf_nord($nr, array $opt = [])
{
    return t_zug($nr, 'RB 61', '', [
        ['AH', 'Hamburg Hbf', '', '10:05'],
        ['AP', 'Pinneberg', '10:20', '10:21', ['gleis' => '3']],
        ['APD', 'Prisdorf', '10:24', '10:24'],
        ['ATM', 'Tornesch', '10:28', '10:28'],
        ['AEL', 'Elmshorn', '10:33', '10:35', $opt['AEL'] ?? []],
        ['AGST', 'Glückstadt', '10:45', '10:45'],
        ['AIZ', 'Itzehoe', '11:00', ''],
    ], $opt['zuglauf'] ?? '');
}

function test_strecke_pinneberg_elmshorn_beide_richtungen()
{
    $r = t_strecke([
        'AP' => t_tafel('Pinneberg', [
            ['zeit' => '10:21', 'zug' => '81001', 'linie' => 'RB 61', 'ziel' => ['AIZ', 'Itzehoe'], 'gleis' => '3'],
            ['zeit' => '10:25', 'zug' => '81002', 'linie' => 'RB 61', 'ziel' => ['AH', 'Hamburg Hbf'], 'gleis' => '4'],
            ['zeit' => '10:30', 'zug' => '81003', 'linie' => 'RB 71', 'ziel' => ['AWST', 'Wrist'], 'gleis' => '3'],
            ['zeit' => '10:40', 'zug' => '81004', 'linie' => 'RB 71', 'ziel' => ['ATM', 'Tornesch'], 'gleis' => '3'],
        ]),
        'AEL' => t_tafel('Elmshorn', [
            ['zeit' => '10:12', 'zug' => '81010', 'linie' => 'RB 61', 'ziel' => ['AH', 'Hamburg Hbf'], 'gleis' => '1'],
            ['zeit' => '10:15', 'zug' => '81011', 'linie' => 'RB 61', 'ziel' => ['AIZ', 'Itzehoe'], 'gleis' => '2'],
        ]),
        'zug:81001' => t_lauf_nord('81001'),
    ], 'AP', 'AEL');
    t_eq(true, $r['direkt'], 'direkt');
    t_eq(['81001', '81003'], t_zuege($r, 'hin'), 'nach Norden bis hinter Elmshorn; Hamburg-Zug und Tornesch-Zug nicht');
    t_eq(['81010'], t_zuege($r, 'rueck'), 'zurueck nur Richtung Hamburg');
    $z = t_zeile($r, 'hin', '81001');
    t_eq('Pinneberg', $z['lauf'][0]['name'], 'Laufweg beginnt am Einstieg');
    $ziel = array_values(array_filter($z['lauf'], function ($h) { return $h['heimat']; }));
    t_eq('Elmshorn', $ziel[0]['name'] ?? null, 'Ziel traegt die Marke');
    t_eq(1, count($ziel), 'nur das Ziel');
    t_eq(null, $z['pk'], 'nach Norden keine Puenktlichkeit');
    t_eq(['station' => 'AEL', 'dir' => 'hin'], t_zeile($r, 'rueck', '81010')['pk'], 'Richtung Hamburg aus dem Zuglog am Einstieg');
}

function test_strecke_halt_am_ziel_entfaellt()
{
    $r = t_strecke([
        'AP' => t_tafel('Pinneberg', [
            ['zeit' => '10:21', 'zug' => '81001', 'linie' => 'RB 61', 'ziel' => ['AIZ', 'Itzehoe'], 'gleis' => '3'],
        ]),
        'AEL' => t_tafel('Elmshorn', []),
        'zug:81001' => t_lauf_nord('81001', ['AEL' => ['ausfall' => true]]),
    ], 'AP', 'AEL');
    $z = t_zeile($r, 'hin', '81001');
    t_eq('endet', $z['teil']['art'] ?? null, 'endet vor dem Ziel');
    t_eq('Tornesch', $z['teil']['name'] ?? null, 'am letzten bedienten Halt');
}

function test_strecke_zwischen_den_aesten_ohne_direkte_fahrt()
{
    $r = t_strecke([], 'AIZ', 'AWST');
    t_eq(false, $r['direkt'], 'Umstieg in Elmshorn');
    t_eq([], $r['richtungen']['hin'], 'keine Zeilen');
}
