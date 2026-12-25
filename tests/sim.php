<?php

declare(strict_types=1);

/*
 * Simulation of the Faikout module without Symcon: php tests/sim.php
 * Messages are modelled on the Faikout firmware (Faikout.c, March 2026) and on Kris' module.
 */

require __DIR__ . '/SymconStubs.php';

$dir = dirname(__DIR__) . '/FaikoutDaikin';
Stub::$echoDebug = in_array('-v', $argv, true);
Stub::LoadLocale($dir);
$class = Stub::LoadModule($dir);

$failed = 0;
$passed = 0;
function check(string $what, bool $ok, string $detail = ''): void
{
    global $failed, $passed;
    if ($ok) {
        $passed++;
        return;
    }
    $failed++;
    echo "FEHLER: $what" . ($detail !== '' ? " ($detail)" : '') . PHP_EOL;
}
function vid(int $inst, string $ident): int
{
    foreach (Stub::$objects as $id => $o) {
        if ($o['type'] === 'variable' && $o['parent'] === $inst && ($o['ident'] ?? '') === $ident) {
            return $id;
        }
    }
    return 0;
}
function val(int $inst, string $ident)
{
    $id = vid($inst, $ident);
    return $id ? Stub::$objects[$id]['value'] : '(fehlt)';
}
function receive(int $inst, string $topic, $payload): void
{
    $json = json_encode([
        'DataID' => '{7F7632D9-FA40-4F38-8DEA-C83CD4325A32}', 'PacketType' => 3, 'QualityOfService' => 0,
        'Retain' => false, 'Topic' => $topic, 'Payload' => is_string($payload) ? $payload : json_encode($payload)
    ]);
    Stub::$instances[$inst]->ReceiveData($json);
}
function findItem(array $items, string $name): ?array
{
    foreach ($items as $item) {
        if (($item['name'] ?? '') === $name) {
            return $item;
        }
        if (isset($item['items']) && ($found = findItem($item['items'], $name)) !== null) {
            return $found;
        }
    }
    return null;
}
function sentFull(int $inst): array
{
    $ref = new ReflectionProperty(IPSModule::class, 'sentToParent');
    $list = $ref->getValue(Stub::$instances[$inst]);
    $ref->setValue(Stub::$instances[$inst], []);
    return array_map(fn($j) => [json_decode($j, true)['Topic'], json_decode($j, true)['Payload']], $list);
}
/** Sent commands as [topic, decoded payload] – independent of how json_encode writes 22.0 */
function commands(int $inst): array
{
    return array_map(fn($c) => [$c[0], json_decode($c[1], true)], sentFull($inst));
}
function sent(int $inst): array
{
    $ref = new ReflectionProperty(IPSModule::class, 'sentToParent');
    $list = $ref->getValue(Stub::$instances[$inst]);
    $ref->setValue(Stub::$instances[$inst], []);
    return array_map(fn($j) => json_decode($j, true)['Topic'], $list);
}
function attr(int $inst, string $name)
{
    $ref = new ReflectionProperty(IPSModule::class, 'attrs');
    return $ref->getValue(Stub::$instances[$inst])[$name] ?? null;
}
function setAttr(int $inst, string $name, $value): void
{
    $ref = new ReflectionProperty(IPSModule::class, 'attrs');
    $a = $ref->getValue(Stub::$instances[$inst]);
    $a[$name] = $value;
    $ref->setValue(Stub::$instances[$inst], $a);
}
// Stub has no sentToParent property visible by default – make sure it exists
if (!property_exists(IPSModule::class, 'sentToParent')) {
    echo "Stub ohne sentToParent\n";
    exit(1);
}

$realStatus = [
    'online' => true, 'model' => 'FTXM25R', 'home' => 21.5, 'heat' => true, 'fanrpm' => 840, 'comp' => 32,
    'outside' => 4.5, 'liquid' => 35.0, 'hum' => 48.0, 'Whoutside' => 123456, 'Whheating' => 100000, 'Whcooling' => 23456,
    'power' => true, 'mode' => 'H', 'temp' => 22.0, 'demand' => 100, 'fan' => 'Q',
    'swingh' => false, 'swingv' => true, 'econo' => false, 'powerful' => false, 'comfort' => false,
    'streamer' => true, 'sensor' => false, 'quiet' => false,
    'ble' => ['temp' => 21.12, 'hum' => 50.5, 'bat' => 87, 'volt' => 2.981], 'autob' => 'ATC_123456',
    'autor' => 1.0, 'autot' => 21.0, 'auto0' => '00:00', 'auto1' => '07:30', 'autop' => false, 'autoe' => true
];

// ---------------------------------------------------------------- 1 without hostname
$id = Stub::CreateInstance($class);
check('ohne Hostname Status 104', Stub::$objects[$id]['status'] === 104);
check('ohne Hostname keine Variablen', count(array_filter(Stub::$objects, fn($o) => ($o['parent'] ?? 0) === $id)) === 0);
check('ohne Hostname nichts gesendet', sent($id) === []);
receive($id, 'state/GuestAC/status', $realStatus);
check('ohne Hostname wird nichts ausgewertet', vid($id, 'status_power') === 0);

// ---------------------------------------------------------------- 2 hostname set
IPS_SetProperty($id, 'Hostname', 'GuestAC');
IPS_ApplyChanges($id);
check('mit Hostname Status 102', Stub::$objects[$id]['status'] === 102);
check('Status und Einstellungen angefordert', sent($id) === ['command/GuestAC/status', 'setting/GuestAC']);

// ---------------------------------------------------------------- 3 state/<host> with HA extras
receive($id, 'state/GuestAC', ['up' => true, 'id' => '30AEA4CAFE01', 'ipv4' => '192.168.2.77', 'rssi' => -61, 'ssid' => 'Heim',
    'version' => '2026-03-09', 'online' => true, 'power' => true, 'target' => 22.0, 'temp' => 21.6, 'mode' => 'heat', 'fan' => 'auto']);
check('Geräte-ID übernommen', attr($id, 'state_id') === '30AEA4CAFE01');
check('Faikout verbunden', val($id, 'state_up') === true);
check('IP-Adresse', val($id, 'state_ipv4') === '192.168.2.77');
check('Klimagerät erreichbar aus state', val($id, 'status_online') === true);
check('HA-"temp" (Raumtemperatur) landet NICHT in der Solltemperatur', vid($id, 'status_temp') === 0);
check('HA-"mode" (Text) landet NICHT in der Betriebsart', vid($id, 'status_mode') === 0);
check('WLAN-Signal standardmäßig nicht angelegt', vid($id, 'state_rssi') === 0);
check('Firmware-Version', val($id, 'state_version') === '2026-03-09');

// ---------------------------------------------------------------- 4 full status
receive($id, 'state/GuestAC/status', $realStatus);
check('Eingeschaltet', val($id, 'status_power') === true);
check('Betriebsart H → 1', val($id, 'status_mode') === 1);
check('Solltemperatur', val($id, 'status_temp') === 22.0);
check('Lüfter Q → -1', val($id, 'status_fan') === -1);
check('Raumtemperatur', val($id, 'status_home') === 21.5);
check('Energie in kWh', val($id, 'status_Wh') === 123.456);
check('Kompressor', val($id, 'status_comp') === 32);
check('Ausschaltzeit 00:00 → –', val($id, 'status_autooff') === '–');
check('Einschaltzeit', val($id, 'status_autoon') === '07:30');
check('BLE Temperatur', val($id, 'status_ble_temp') === 21.12);
check('BLE Batterie', val($id, 'status_ble_bat') === 87);
check('BLE Spannung standardmäßig nicht angelegt', vid($id, 'status_ble_volt') === 0);
check('Leistungsbegrenzung standardmäßig angelegt', val($id, 'status_demand') === 100);
check('nicht gemeldetes Feld nicht angelegt (Ansaugtemperatur)', vid($id, 'status_inlet') === 0);
check('Variablen ohne Aktion', Stub::$objects[vid($id, 'status_power')]['action'] === 0);
check('Name deutsch', Stub::$objects[vid($id, 'status_temp')]['name'] === 'Solltemperatur');
$p = Stub::$objects[vid($id, 'status_mode')]['profile'];
check('Betriebsart als Text-Intervalle', is_array($p) && ($p['INTERVALS_ACTIVE'] ?? false) === true
    && json_decode($p['INTERVALS'], true)[0]['ConstantValue'] === 'Heizen');

// ---------------------------------------------------------------- 5 periodic report
receive($id, 'Faikout/GuestAC', ['ts' => '2026-11-22T10:00:00Z', 'home' => [21.0, 21.4, 21.9], 'power' => 0.5,
    'mode' => 'H', 'temp' => 22.0, 'fanrpm' => [700, 812, 900], 'heat' => 1, 'Whoutside' => 123500, 'swingv' => false]);
check('Bericht: Mittelwert', val($id, 'status_home') === 21.4);
check('Bericht: Anteil 0.5 überschreibt den Schaltzustand nicht', val($id, 'status_power') === true);
check('Bericht: ganzzahliger Mittelwert', val($id, 'status_fanrpm') === 812);
check('Bericht: false bleibt false', val($id, 'status_swingv') === false);
check('Bericht: Energie', val($id, 'status_Wh') === 123.5);

receive($id, 'Faikin/GuestAC', ['home' => 20.5]);
check('alte Firmware Faikin/<host>', val($id, 'status_home') === 20.5);

// ---------------------------------------------------------------- 6 device ID in topic, foreign devices
receive($id, 'state/30aea4cafe01/status', ['home' => 19.5]);
check('Topic mit Geräte-ID (klein)', val($id, 'status_home') === 19.5);
receive($id, 'state/OtherAC/status', ['home' => 30.0]);
check('fremdes Gerät ignoriert', val($id, 'status_home') === 19.5);
receive($id, 'state/GuestACX/status', ['home' => 30.0]);
check('ähnlicher Name ignoriert', val($id, 'status_home') === 19.5);
receive($id, 'homeassistant/climate/30AEA4CAFE01/config', ['name' => 'x']);
check('HA-Konfiguration ignoriert', val($id, 'status_home') === 19.5);
receive($id, 'command/GuestAC/status', '');
check('eigenes Kommando ignoriert', true);

// Receive filter (Symcon matches it against the JSON string)
$f = Stub::$instances[$id];
$m = new ReflectionMethod($f, 'ReceiveFilter');
$regex = '/' . $m->invoke($f, 'GuestAC', '30AEA4CAFE01') . '/';
check('Filter passt auf Hostname', preg_match($regex, json_encode(['Topic' => 'state/GuestAC/status'])) === 1);
check('Filter passt auf Geräte-ID klein', preg_match($regex, json_encode(['Topic' => 'setting/30aea4cafe01'])) === 1);
check('Filter lässt anderes nicht durch', preg_match($regex, json_encode(['Topic' => 'state/Kitchen/status'])) === 0);

// ---------------------------------------------------------------- 7 unusable values
receive($id, 'state/GuestAC/status', ['temp' => null, 'mode' => 'X', 'fan' => '', 'home' => 'abc', 'power' => 'maybe', 'comp' => [1, 2]]);
check('null ändert nichts', val($id, 'status_temp') === 22.0);
check('unbekannte Betriebsart ändert nichts', val($id, 'status_mode') === 1);
check('Text statt Zahl ändert nichts', val($id, 'status_home') === 19.5);
check('unklarer Schaltzustand ändert nichts', val($id, 'status_power') === true);
receive($id, 'state/GuestAC/status', 'kein json');
receive($id, 'state/GuestAC/status', '');
receive($id, 'state/GuestAC/status', '42');
check('kaputte Nachrichten ohne Absturz', true);

// ---------------------------------------------------------------- 8 offline, errors, settings
receive($id, 'state/GuestAC', 'false');
check('Faikout offline (false)', val($id, 'state_up') === false);
receive($id, 'state/GuestAC', '');
check('leere Nachricht ist kein offline/online', val($id, 'state_up') === false);
receive($id, 'error/GuestAC/failed-set', ['temp' => 21.5]);
check('abgelehnte Änderung', val($id, 'error_failed_set') === 'temp = 21.5');
receive($id, 'error/GuestAC/control', ['field' => 'mode', 'error' => 'Expecting string']);
check('Fehler mit Feld', val($id, 'error_description') === 'control: mode: Expecting string');
receive($id, 'error/GuestAC/not-responding', '');
check('Fehler ohne Inhalt', val($id, 'error_description') === 'not-responding: ');
receive($id, 'setting/GuestAC', ['reporting' => 60, 'livestatus' => false, 'ha' => true]);
$info = json_decode(attr($id, 'DeviceSettings'), true);
check('Einstellungen gelesen', $info === ['reporting' => 60, 'livestatus' => false, 'haenable' => true]);
check('Geräte-Info im Formular', (Stub::$instances[$id]->__formFields()['DeviceInfo']['caption'] ?? '') === 'Geräte-ID 30AEA4CAFE01 · Meldung alle 60 s · Live-Status aus');

// ---------------------------------------------------------------- 9 selection and archive
$outside = vid($id, 'status_outside');
Stub::$archived[$outside] = true;
IPS_SetProperty($id, 'ValueSelection', json_encode([
    ['Show' => false, 'Ident' => 'status_home'],
    ['Show' => false, 'Ident' => 'status_outside'],
    ['Show' => true, 'Ident' => 'status_ble_volt'],
    ['Show' => true, 'Ident' => 'gibtsnicht']
]));
IPS_ApplyChanges($id);
sent($id);
check('abgewählt → gelöscht', vid($id, 'status_home') === 0);
check('abgewählt, aber archiviert → bleibt', vid($id, 'status_outside') === $outside);
check('angehakt und schon gemeldet → angelegt', vid($id, 'status_ble_volt') > 0);
receive($id, 'state/GuestAC/status', ['home' => 23.0, 'outside' => 3.0, 'demand' => 80]);
check('abgewählt → kommt nicht wieder', vid($id, 'status_home') === 0);
check('archiviert → wird weiter aktualisiert', val($id, 'status_outside') === 3.0);
check('Leistungsbegrenzung', val($id, 'status_demand') === 80);

// SelectAllValues
Stub::Call($id, 'SelectAllValues', true);
$rows = json_decode(Stub::$instances[$id]->__formFields()['ValueSelection']['values'], true);
check('Alle anhaken', count(array_filter($rows, fn($r) => !$r['Show'])) === 0 && count($rows) === count(FaikoutCatalog::VALUES));

// ---------------------------------------------------------------- 10 form
$form = json_decode(Stub::$instances[$id]->GetConfigurationForm(), true);
check('Formular ist JSON', is_array($form));
$last = end($form['actions']);
check('Versionszeile zuletzt', ($last['type'] ?? '') === 'Label' && str_starts_with($last['caption'], 'Faikout 4 Daikin 2.1 (Build '));
$list = findItem($form['elements'], 'ValueSelection');
check('Werteliste vollständig', count($list['values']) === count(FaikoutCatalog::VALUES));
$row = array_values(array_filter($list['values'], fn($r) => $r['Ident'] === 'status_outside'))[0];
check('Archiv-Hinweis in der Liste', $row['Archive'] === 'archiviert – bleibt erhalten' && $row['Show'] === false);
$row = array_values(array_filter($list['values'], fn($r) => $r['Ident'] === 'status_inlet'))[0];
check('nie gemeldet → Hinweis', $row['Value'] === 'noch nicht gemeldet');
check('Überblick mit letzter Nachricht', str_starts_with($form['elements'][0]['caption'], 'Letzte Nachricht: '));
check('Freigabe-Hinweis ohne Übernahme unsichtbar', findItem($form['elements'], 'LegacyInfo')['visible'] === false);

// ---------------------------------------------------------------- 11 refresh and watchdog
setAttr($id, 'LastStatus', time() - 120);
Stub::FireTimer($id, 'Refresh');
check('Refresh fragt Status an, wenn alt', sent($id) === ['command/GuestAC/status']);
setAttr($id, 'LastStatus', time());
Stub::FireTimer($id, 'Refresh');
check('Refresh fragt nicht, wenn frisch', sent($id) === []);
setAttr($id, 'LastMessage', time() - 400);
Stub::FireTimer($id, 'Refresh');
check('Watchdog Status 201', Stub::$objects[$id]['status'] === 201);
receive($id, 'state/GuestAC/status', ['home' => 22.0]);
check('Nachricht → wieder 102', Stub::$objects[$id]['status'] === 102);
Stub::$parentActive = false;
Stub::FireTimer($id, 'Refresh');
check('MQTT-Server aus → 202', Stub::$objects[$id]['status'] === 202);
check('ohne Server nichts gesendet', sent($id) === []);
Stub::$parentActive = true;
Stub::FireTimer($id, 'Refresh');
check('MQTT-Server wieder da → 102', Stub::$objects[$id]['status'] === 102);
sent($id);

// ---------------------------------------------------------------- 12 control
check('ohne Freigabe keine Aktion', Stub::$objects[vid($id, 'status_power')]['action'] === 0);
try {
    IPS_RequestAction($id, 'status_power', false);
    check('ohne Freigabe: Fehler', false);
} catch (Exception $e) {
    check('ohne Freigabe: verständlicher Fehler', str_contains($e->getMessage(), 'nicht freigegeben'), $e->getMessage());
}
check('ohne Freigabe nichts gesendet', sent($id) === []);

IPS_SetProperty($id, 'Hostname', 'GuestAC');
IPS_SetProperty($id, 'AllowControl', true);
IPS_ApplyChanges($id);
sent($id);
check('mit Freigabe: Aktion', Stub::$objects[vid($id, 'status_power')]['action'] === $id);
check('mit Freigabe: Schalter', Stub::$objects[vid($id, 'status_power')]['profile']['PRESENTATION'] === VARIABLE_PRESENTATION_SWITCH);
$p = Stub::$objects[vid($id, 'status_temp')]['profile'];
check('Solltemperatur als Schieberegler 16–32', $p['PRESENTATION'] === VARIABLE_PRESENTATION_SLIDER && $p['MIN'] === 16 && $p['MAX'] === 32 && $p['STEP_SIZE'] === 0.5);
$p = Stub::$objects[vid($id, 'status_mode')]['profile'];
check('Betriebsart als Aufzählung', $p['PRESENTATION'] === VARIABLE_PRESENTATION_ENUMERATION && json_decode($p['OPTIONS'], true)[1]['Caption'] === 'Kühlen');
check('Messwerte ohne Aktion', Stub::$objects[vid($id, 'status_outside')]['action'] === 0);

// switch off: sent typed, variable not set in advance
RequestAction(vid($id, 'status_power'), false);
check('Ausschalten gesendet', sentFull($id) === [['command/GuestAC', '{"power":false}']]);
check('Variable nicht vorab gesetzt', val($id, 'status_power') === true);
$timers = (new ReflectionProperty(IPSModule::class, 'timers'))->getValue(Stub::$instances[$id]);
check('Prüf-Timer läuft', $timers['Verify']['interval'] === 5000);
receive($id, 'state/GuestAC/status', ['power' => false]);
check('Rückmeldung übernommen', val($id, 'status_power') === false);
check('Ergebnis angezeigt', str_contains(attr($id, 'LastControl'), 'Übernommen: Eingeschaltet → Aus'), attr($id, 'LastControl'));
check('nichts mehr offen', json_decode(attr($id, 'Pending'), true) === []);

// mode and fan as letters, temperature rounded to 0.5
receive($id, 'state/GuestAC/status', ['autoe' => false]);
RequestAction(vid($id, 'status_mode'), 2);
RequestAction(vid($id, 'status_fan'), -1);
RequestAction(vid($id, 'status_temp'), 22.3);
RequestAction(vid($id, 'status_demand'), 72);
check('Befehle typgenau', commands($id) === [
    ['command/GuestAC', ['mode' => 'C']],
    ['command/GuestAC', ['fan' => 'Q']],
    ['command/GuestAC', ['temp' => 22.5]],
    ['command/GuestAC', ['demand' => 70]]
]);
foreach ([[15, 'status_temp'], [33, 'status_temp'], [9, 'status_mode'], ['x', 'status_demand']] as [$bad, $ident]) {
    try {
        RequestAction(vid($id, $ident), $bad);
        check("ungültiger Wert $bad abgelehnt", false);
    } catch (Exception $e) {
        check("ungültiger Wert $bad abgelehnt", sent($id) === [], $e->getMessage());
    }
}
receive($id, 'state/GuestAC/status', ['mode' => 'C', 'fan' => 'Q', 'temp' => 22.5, 'demand' => 70]);
check('alles übernommen', json_decode(attr($id, 'Pending'), true) === [] && val($id, 'status_temp') === 22.5);

// refused by the firmware
RequestAction(vid($id, 'status_econo'), true);
sent($id);
receive($id, 'error/GuestAC/control', ['field' => 'econo', 'error' => 'Setting cannot be controlled']);
check('Ablehnung gemeldet', str_contains(attr($id, 'LastControl'), 'Eco-Modus: nicht übernommen – Setting cannot be controlled'), attr($id, 'LastControl'));
check('Ablehnung im Log', count(array_filter(Stub::$log, fn($l) => str_starts_with($l, '[LOG') && str_contains($l, 'Eco-Modus: nicht übernommen'))) === 1);

// no answer: ask once, then report
RequestAction(vid($id, 'status_quiet'), true);
sent($id);
$pending = json_decode(attr($id, 'Pending'), true);
$pending['status_quiet']['at'] = time() - 6;
setAttr($id, 'Pending', json_encode($pending));
setAttr($id, 'LastStatus', time() - 100);
Stub::FireTimer($id, 'Verify');
check('keine Antwort → Status angefragt', sent($id) === ['command/GuestAC/status']);
Stub::FireTimer($id, 'Verify');
check('nur einmal angefragt', sent($id) === []);
$pending = json_decode(attr($id, 'Pending'), true);
$pending['status_quiet']['at'] = time() - 25;
setAttr($id, 'Pending', json_encode($pending));
Stub::FireTimer($id, 'Verify');
check('nach 20 s: nicht übernommen', str_contains(attr($id, 'LastControl'), 'Leises Außengerät: Das Klimagerät hat An nicht übernommen, es meldet Aus.'), attr($id, 'LastControl'));
check('danach nichts offen', json_decode(attr($id, 'Pending'), true) === []);

// Faikout auto active: target moves autot along
receive($id, 'state/GuestAC/status', ['autoe' => true, 'autor' => 1.0]);
RequestAction(vid($id, 'status_temp'), 21);
$c = commands($id);
check('Automatik aktiv: autot mit', count($c) === 1 && $c[0][0] === 'command/GuestAC' && $c[0][1] == ['temp' => 21, 'autot' => 21], json_encode($c));

// version with build date
receive($id, 'state/GuestAC', ['id' => '30AEA4CAFE01', 'version' => '5298aa2d', 'build' => '2026-11-19T12:23:17', 'consumption' => 760]);
check('Firmware mit Datum', val($id, 'state_version') === '5298aa2d (19.11.2026)');
check('HA-consumption in state/<host> nicht ausgewertet', vid($id, 'status_consumption') === 0);
receive($id, 'state/GuestAC/status', ['consumption' => 760]);
check('aktuelle Leistung', val($id, 'status_consumption') === 760);

// switching the approval off removes the actions
IPS_SetProperty($id, 'AllowControl', false);
IPS_ApplyChanges($id);
sent($id);
check('Freigabe weg → keine Aktion', Stub::$objects[vid($id, 'status_power')]['action'] === 0
    && Stub::$objects[vid($id, 'status_mode')]['profile']['INTERVALS_ACTIVE'] === true);

// ---------------------------------------------------------------- 13 migration from Kris' module
$old = Stub::CreateInstance($class);
// variables as Kris' module left them
$mk = function (int $inst, string $ident, int $type, $value, string $profile, bool $action) {
    $vid = Stub::NewID();
    Stub::$objects[$vid] = ['type' => 'variable', 'parent' => $inst, 'ident' => $ident, 'name' => $ident, 'vtype' => $type,
        'value' => $value, 'profile' => $profile, 'action' => $action ? $inst : 0, 'changed' => 1, 'updated' => 1, 'pos' => 0];
    return $vid;
};
$modeId = $mk($old, 'status_mode', 1, 2, 'FAIKIN_Mode', true);
$autoId = $mk($old, 'status_auto0', 1, 1700000000, '~UnixTimestampTime', true);
$ipId = $mk($old, 'status_ipv4', 3, '1.2.3.4', '', false);
$mk($old, 'info_version', 3, '5298aa2d', '', false);
$mk($old, 'info_up_to_date', 0, true, '~Switch', false);
$arcId = $mk($old, 'status_auto1', 1, 1700000000, '~UnixTimestampTime', true);
Stub::$archived[$arcId] = true;
setAttr($old, 'state_id', '30aea4beef02'); // Kris stored it as received
setAttr($old, 'LegacyChecked', false);     // new attribute after the module update
IPS_SetProperty($old, 'Hostname', 'LivingAC');
IPS_ApplyChanges($old);
sent($old);
check('alte Variable bleibt (gleiche ID)', vid($old, 'status_mode') === $modeId && Stub::$objects[$modeId]['value'] === 2);
check('übernommen: Freigabe erkannt', attr($old, 'LegacyControl') === true);
check('übernommen: Aktion bleibt', Stub::$objects[$modeId]['action'] === $old);
$form = json_decode(Stub::$instances[$old]->GetConfigurationForm(), true);
check('übernommen: Hinweis + Knopf sichtbar', findItem($form['elements'], 'LegacyInfo')['visible'] === true && findItem($form['elements'], 'RevokeLegacy')['visible'] === true);
RequestAction($modeId, 1);
check('übernommen: Steuern geht ohne Haken', sent($old) === ['command/LivingAC']);
IPS_RequestAction($old, 'RevokeLegacy', '');
check('Freigabe zurückgenommen → Aktion weg', Stub::$objects[$modeId]['action'] === 0 && attr($old, 'LegacyControl') === false);
IPS_ApplyChanges($old);
check('bleibt zurückgenommen (nur einmal erkannt)', attr($old, 'LegacyControl') === false);
check('alte Variable: Darstellung statt Profil', is_array(Stub::$objects[$modeId]['profile']));
check('ersetzte Variable gelöscht', vid($old, 'status_auto0') === 0 && vid($old, 'status_ipv4') === 0);
check('alte info_-Variablen gelöscht', vid($old, 'info_version') === 0 && vid($old, 'info_up_to_date') === 0);
check('ersetzte, aber archivierte Variable bleibt', vid($old, 'status_auto1') === $arcId);
receive($old, 'state/30AEA4BEEF02/status', ['mode' => 'C', 'auto1' => '06:15']);
check('alte Geräte-ID (klein gespeichert) erkannt', val($old, 'status_mode') === 2 && val($old, 'status_autoon') === '06:15');

// ---------------------------------------------------------------- 15 functions of Kris' module
$k = Stub::CreateInstance($class, ['Hostname' => 'KrisAC']);
sent($k);
check('ohne Freigabe kein Nachtmodus-Schalter', vid($k, 'silentModeOnStart') === 0);
try {
    Stub::Call($k, 'RestartDevice');
    check('Neustart ohne Freigabe abgelehnt', false);
} catch (Exception $e) {
    check('Neustart ohne Freigabe abgelehnt', sent($k) === []);
}
IPS_SetProperty($k, 'AllowControl', true);
IPS_ApplyChanges($k);
sent($k);
check('mit Freigabe: Nachtmodus-Schalter da', vid($k, 'silentModeOnStart') > 0 && val($k, 'silentModeOnStart') === false
    && Stub::$objects[vid($k, 'silentModeOnStart')]['action'] === $k);
receive($k, 'state/KrisAC/status', $realStatus);
RequestAction(vid($k, 'status_power'), true);
check('Einschalten ohne Nachtmodus', commands($k) === [['command/KrisAC', ['power' => true]]]);
RequestAction(vid($k, 'silentModeOnStart'), true);
check('Nachtmodus-Option gesetzt', val($k, 'silentModeOnStart') === true && attr($k, 'silentModeOnStart') === true && sent($k) === []);
RequestAction(vid($k, 'status_power'), true);
check('Einschalten mit Nachtmodus', commands($k) === [['command/KrisAC', ['power' => true, 'fan' => 'Q']]]);
Stub::Call($k, 'SetSilentModeOnStart', false);
check('SetSilentModeOnStart', val($k, 'silentModeOnStart') === false);

receive($k, 'setting/KrisAC', ['reporting' => 60, 'livestatus' => false, 'haenable' => true, 'dark' => false]);
check('LED-Einstellung gelesen', val($k, 'setting_dark') === false);
Stub::Call($k, 'SetFaikinLed', true);
check('SetFaikinLed schickt dark', commands($k) === [['setting/KrisAC', ['dark' => true]], ['setting/KrisAC', null]]);
receive($k, 'setting/KrisAC', ['dark' => true]);
check('LED bestätigt', val($k, 'setting_dark') === true && str_contains(attr($k, 'LastControl'), 'Übernommen: LED am Faikout aus → An'));
Stub::Call($k, 'RestartDevice');
check('Neustart', sent($k) === ['command/KrisAC/restart']);
IPS_RequestAction($k, 'manual_restart', '');
check('Kris-Ident manual_restart', sent($k) === ['command/KrisAC/restart']);
Stub::Call($k, 'ReloadSettings');
check('Einstellungen anfordern', sent($k) === ['setting/KrisAC']);
IPS_RequestAction($k, 'SendSettings', json_encode(['reporting' => 30, 'livestatus' => true, 'haenable' => false]));
$c = commands($k);
check('Einstellungen senden: ha erst nach dem Lesen (Gruppe nur vollständig)', $c === [['setting/KrisAC', ['reporting' => 30, 'livestatus' => true]], ['setting/KrisAC', null]], json_encode($c));
$form = json_decode(Stub::$instances[$k]->GetConfigurationForm(), true);
check('Formular zeigt Geräte-Einstellungen', findItem($form['actions'], 'DevReporting')['value'] === 60 && findItem($form['actions'], 'DevHA')['value'] === true);

// Kris 1.8.2 instance: option attribute and variables are taken over
$kr = Stub::CreateInstance($class);
$silentId = $mk($kr, 'silentModeOnStart', 0, true, '~Switch', true);
$darkId = $mk($kr, 'setting_dark', 0, false, '~Switch', true);
setAttr($kr, 'silentModeOnStart', true);
setAttr($kr, 'LegacyChecked', false);
IPS_SetProperty($kr, 'Hostname', 'OldAC');
IPS_ApplyChanges($kr);
sent($kr);
check('Kris 1.8.2: Freigabe über Nachtmodus-Schalter erkannt', attr($kr, 'LegacyControl') === true);
check('Kris 1.8.2: Variablen bleiben mit Aktion', vid($kr, 'silentModeOnStart') === $silentId && Stub::$objects[$silentId]['action'] === $kr
    && Stub::$objects[$darkId]['action'] === $kr && val($kr, 'silentModeOnStart') === true);

// ---------------------------------------------------------------- 16 own room sensor (Build 6)
function prop(int $inst, string $name, $value): void
{
    IPS_SetProperty($inst, $name, $value);
    IPS_ApplyChanges($inst);
}
function setBuffer(int $inst, string $name, string $value): void
{
    $ref = new ReflectionProperty(IPSModule::class, 'buffers');
    $b = $ref->getValue(Stub::$instances[$inst]);
    $b[$name] = $value;
    $ref->setValue(Stub::$instances[$inst], $b);
}
function refs(int $inst): array
{
    return array_keys((new ReflectionProperty(IPSModule::class, 'references'))->getValue(Stub::$instances[$inst]));
}
function timer(int $inst, string $name): int
{
    return Stub::$instances[$inst]->__timers()[$name]['interval'];
}
$plain = array_merge($realStatus, ['autoe' => false, 'autor' => 0.0]);
$r = Stub::CreateInstance($class, ['Hostname' => 'RoomAC']);
receive($r, 'state/RoomAC/status', $plain);
sent($r);
$sensor = Stub_CreateVariable(VARIABLETYPE_FLOAT, 0.0, 'Raumtemperatur KNX');
SetValueFloat($sensor, 20.4);
prop($r, 'RoomSensor', $sensor);
check('Raumfühler ohne Freigabe: nichts an control', !in_array('command/RoomAC/control', sent($r), true));
$form = json_decode(Stub::$instances[$r]->GetConfigurationForm(), true);
check('Raumfühler ohne Freigabe: Hinweis', findItem($form['elements'], 'RoomSensorInfo')['caption'] === 'Nicht aktiv: oben „Steuerung freigeben“ anhaken.');
check('Raumfühler als Referenz angemeldet', in_array($sensor, refs($r), true));
check('Raumfühler-Updates abonniert', in_array(VM_UPDATE, Stub::$instances[$r]->GetMessageList()[$sensor] ?? [], true));

check('Standard: Fühler meldet spätestens alle 150 min', IPS_GetProperty($r, 'RoomSensorTimeout') === 150);
prop($r, 'AllowControl', true);
$c = commands($r);
check('Raumfühler eingeschaltet → lockmode gesetzt', in_array(['setting/RoomAC', ['lockmode' => true]], $c, true), json_encode($c));
check('lockmode: Meldung im Meldungsfenster', count(array_filter(Stub::$log, fn($l) => str_contains($l, '[LOG') && str_contains($l, 'lockmode'))) === 1);
check('Raumfühler: sendet Raum + Wunsch (Start = Sollwert des Geräts)', in_array(['command/RoomAC/control', ['env' => 20.4, 'target' => 22]], $c, true), json_encode($c));
IPS_ApplyChanges($r);
check('lockmode nur einmal', !in_array(['setting/RoomAC', ['lockmode' => true]], commands($r), true));
receive($r, 'state/RoomAC/status', ['temp' => 24.5, 'home' => 21.0, 'env' => 20.4]);
check('Raumfühler: Solltemperatur bleibt der Wunsch', val($r, 'status_temp') === 22.0);
check('Raumfühler: Sollwert am Gerät', val($r, 'status_unit_temp') === 24.5);
check('Raumfühler: Referenztemperatur vom Faikout', val($r, 'status_env') === 20.4);
$form = json_decode(Stub::$instances[$r]->GetConfigurationForm(), true);
check('Raumfühler: Formular zeigt letzte Übertragung', str_contains(findItem($form['elements'], 'RoomSensorInfo')['caption'], 'Raum 20,4 °C, Soll 22,0 °C'));

RequestAction(vid($r, 'status_temp'), 21.3);
check('Wunsch ändern: nur control, kein temp-Befehl', commands($r) === [['command/RoomAC/control', ['env' => 20.4, 'target' => 21.5]]]);
check('Wunsch sofort in der Solltemperatur', val($r, 'status_temp') === 21.5 && json_decode(attr($r, 'Pending'), true) === []);
check('Wunsch: Meldung', str_contains(attr($r, 'LastControl'), 'Solltemperatur 21,5 °C – der Faikout regelt mit dem Raumfühler'), attr($r, 'LastControl'));
foreach ([15, 'x'] as $bad) {
    try {
        RequestAction(vid($r, 'status_temp'), $bad);
        check("Wunsch $bad abgelehnt", false);
    } catch (Exception $e) {
        check("Wunsch $bad abgelehnt", sent($r) === []);
    }
}

SetValueFloat($sensor, 20.6);
check('Fühler ändert sich gleich wieder: höchstens alle 10 s', sent($r) === []);
setBuffer($r, 'RoomSent', (string) (time() - 30));
SetValueFloat($sensor, 20.8);
check('Fühler geändert → sofort gesendet', commands($r) === [['command/RoomAC/control', ['env' => 20.8, 'target' => 21.5]]]);
setBuffer($r, 'RoomSent', (string) (time() - 30));
SetValueFloat($sensor, 20.8);
check('Fühler unverändert → nicht extra gesendet', sent($r) === []);
setAttr($r, 'LastStatus', time());
Stub::FireTimer($r, 'Refresh');
check('jede Minute gesendet (auch unverändert)', commands($r) === [['command/RoomAC/control', ['env' => 20.8, 'target' => 21.5]]]);

prop($r, 'RoomSensorTimeout', 30);
sent($r);
Stub::$objects[$sensor]['updated'] = time() - 31 * 60;
Stub::FireTimer($r, 'Refresh');
check('Fühler über 30 min still → einmal Ziel ohne env (eigener Fühler sofort)', commands($r) === [['command/RoomAC/control', ['target' => 21.5]]]);
check('Fühler still → Hinweis', str_contains(attr($r, 'RoomInfo'), 'Eigener Fühler des Geräts: der Raumfühler hat seit über 30 Minuten'), attr($r, 'RoomInfo'));
check('Fühler still → Warnung im Meldungsfenster', count(array_filter(Stub::$log, fn($l) => str_contains($l, 'das Klimagerät regelt mit dem eigenen Fühler'))) === 1);
Stub::FireTimer($r, 'Refresh');
check('Fühler weiter still → nichts mehr gesendet (Faikout übernimmt nach 10 min selbst)', sent($r) === []);
RequestAction(vid($r, 'status_temp'), 22);
check('Wunsch ändern bei ausgefallenem Fühler → Ziel ohne env', commands($r) === [['command/RoomAC/control', ['target' => 22]]]);
RequestAction(vid($r, 'status_temp'), 21.5);
sent($r);
prop($r, 'RoomSensorTimeout', 120);
check('längerer Zyklus eingestellt → Fühler gilt wieder, sendet env', in_array(['command/RoomAC/control', ['env' => 20.8, 'target' => 21.5]], commands($r), true));
check('Fühler wieder da → Meldung', count(array_filter(Stub::$log, fn($l) => str_contains($l, 'Raumfühler meldet wieder'))) === 1 && attr($r, 'RoomFallback') === false);
prop($r, 'RoomSensorTimeout', 30);
sent($r);
setBuffer($r, 'RoomSent', '0');
SetValueFloat($sensor, 85.0);
check('unplausibler Wert → nichts gesendet', sent($r) === [] && str_contains(attr($r, 'RoomInfo'), 'keine plausible'), attr($r, 'RoomInfo'));
$text = Stub_CreateVariable(VARIABLETYPE_STRING, '');
SetValueString($text, 'warm');
prop($r, 'RoomSensor', $text);
check('Text statt Zahl → nichts gesendet', !in_array('command/RoomAC/control', sent($r), true) && str_contains(attr($r, 'RoomInfo'), 'keine Zahl'));
prop($r, 'RoomSensor', $sensor);
check('Fühler gewechselt: alte Referenz weg', !in_array($text, refs($r), true) && !isset(Stub::$instances[$r]->GetMessageList()[$text]));
SetValueFloat($sensor, 20.5);
sent($r);

// Faikout auto active: it regulates to autot → the desired temperature follows autot, a change moves autot along
receive($r, 'state/RoomAC/status', ['autoe' => true, 'autor' => 1.0, 'autot' => 21.0, 'temp' => 23.0]);
check('Faikout-Automatik: Wunsch folgt autot', val($r, 'status_temp') === 21.0 && val($r, 'status_unit_temp') === 23.0);
setBuffer($r, 'RoomSent', '0');
RequestAction(vid($r, 'status_temp'), 22);
check('Faikout-Automatik: autot mit + control', commands($r) === [['command/RoomAC', ['autot' => 22]], ['command/RoomAC/control', ['env' => 20.5, 'target' => 22]]]);

// switch the sensor off again
prop($r, 'RoomSensor', 0);
sent($r);
check('Fühler aus: Sollwert am Gerät entfernt', vid($r, 'status_unit_temp') === 0);
check('Fühler aus: Referenz weg', refs($r) === []);
receive($r, 'state/RoomAC/status', ['autoe' => false, 'temp' => 23.0]);
check('Fühler aus: Solltemperatur wieder vom Gerät', val($r, 'status_temp') === 23.0);
RequestAction(vid($r, 'status_temp'), 22.5);
check('Fühler aus: wieder normaler temp-Befehl', commands($r) === [['command/RoomAC', ['temp' => 22.5]]]);
prop($r, 'RoomSensor', $sensor);
check('Fühler wieder an: Start beim Sollwert des Geräts', in_array(['command/RoomAC/control', ['env' => 20.5, 'target' => 23]], commands($r), true));
$deleted = Stub_CreateVariable(VARIABLETYPE_FLOAT, 20.0);
prop($r, 'RoomSensor', $deleted);
unset(Stub::$objects[$deleted]);
IPS_ApplyChanges($r);
$form = json_decode(Stub::$instances[$r]->GetConfigurationForm(), true);
check('gelöschte Fühler-Variable: Hinweis, kein Absturz', findItem($form['elements'], 'RoomSensorInfo')['caption'] === 'Die gewählte Raumfühler-Variable gibt es nicht.');

// lockmode again after switching the sensor off and on; not when the Faikout already reports it
$l = Stub::CreateInstance($class, ['Hostname' => 'LockAC', 'AllowControl' => true]);
receive($l, 'setting/LockAC', ['reporting' => 60, 'lockmode' => true]);
prop($l, 'RoomSensor', $sensor);
check('lockmode schon an → nicht erneut gesendet', !in_array(['setting/LockAC', ['lockmode' => true]], commands($l), true));
prop($l, 'RoomSensor', 0);
receive($l, 'setting/LockAC', ['lockmode' => false]);
prop($l, 'RoomSensor', $sensor);
check('Fühler aus und wieder an → lockmode wieder gesetzt', in_array(['setting/LockAC', ['lockmode' => true]], commands($l), true));
receive($l, 'setting/LockAC', ['lockmode' => true]);
$form = json_decode(Stub::$instances[$l]->GetConfigurationForm(), true);
check('Formular zeigt lockmode', findItem($form['actions'], 'DevLockmode')['value'] === true);
sent($l);
IPS_RequestAction($l, 'SendSettings', json_encode(['reporting' => 60, 'livestatus' => true, 'haenable' => true, 'lockmode' => false]));
check('bekanntes lockmode lässt sich abschalten', in_array(['setting/LockAC', ['reporting' => 60, 'livestatus' => true, 'lockmode' => false]], commands($l), true));
$u = Stub::CreateInstance($class, ['Hostname' => 'NewAC']);
sent($u);
IPS_RequestAction($u, 'SendSettings', json_encode(['reporting' => 30, 'livestatus' => true, 'haenable' => true, 'lockmode' => false]));
check('unbekanntes lockmode wird nicht versehentlich abgeschaltet', in_array(['setting/NewAC', ['reporting' => 30, 'livestatus' => true]], commands($u), true));

// ---------------------------------------------------------------- 17 window contacts (Build 6)
$w = Stub::CreateInstance($class, ['Hostname' => 'WinAC', 'AllowControl' => true]);
receive($w, 'state/WinAC/status', $plain);
sent($w);
$c1 = Stub_CreateVariable(VARIABLETYPE_BOOLEAN, false, 'Fenster links');
$c2 = Stub_CreateVariable(VARIABLETYPE_INTEGER, 0, 'Fenster rechts (Drehgriff)');
IPS_SetProperty($w, 'WindowValueContacts', json_encode([['VariableID' => $c2, 'OpenValues' => '']]));
prop($w, 'WindowContacts', json_encode([['VariableID' => $c1, 'Inverted' => false]]));
check('Fensterkontakte als Referenz', in_array($c1, refs($w), true) && in_array($c2, refs($w), true));
check('Fenster-Variable angelegt: zu', val($w, 'window_open') === false);
check('Fenster zu: nichts gesendet', !in_array('command/WinAC', sent($w), true));
SetValueBoolean($c1, true);
check('Fenster auf: Wartezeit läuft', val($w, 'window_open') === true && timer($w, 'Window') === 60000 && sent($w) === []);
SetValueBoolean($c1, false);
check('vor Ablauf wieder zu: nichts geschaltet', timer($w, 'Window') === 0 && sent($w) === [] && val($w, 'window_open') === false);
SetValueBoolean($c1, true);
Stub::FireTimer($w, 'Window');
check('Wartezeit um: ausgeschaltet', commands($w) === [['command/WinAC', ['power' => false]]] && attr($w, 'WindowPaused') === true);
check('Meldung Fenster offen', str_contains(attr($w, 'LastControl'), 'Fenster offen – Klimagerät ausgeschaltet.'));
receive($w, 'state/WinAC/status', ['power' => false]);
SetValueInteger($c2, 2);
check('zweites Fenster auf: nichts', sent($w) === []);
SetValueBoolean($c1, false);
check('eins noch offen: bleibt aus', sent($w) === [] && val($w, 'window_open') === true);
SetValueInteger($c2, 0);
check('alle zu: wieder eingeschaltet', commands($w) === [['command/WinAC', ['power' => true]]] && attr($w, 'WindowPaused') === false);
check('Meldung alle zu', str_contains(attr($w, 'LastControl'), 'Alle Fenster zu – Klimagerät wieder eingeschaltet.'));
receive($w, 'state/WinAC/status', ['power' => true]);

// was already off: the window contact switches nothing on
receive($w, 'state/WinAC/status', ['power' => false]);
SetValueBoolean($c1, true);
Stub::FireTimer($w, 'Window');
SetValueBoolean($c1, false);
check('war schon aus: bleibt aus', !in_array('command/WinAC', sent($w), true) && attr($w, 'WindowPaused') === false);

// switched on by hand while open: respected until all windows are closed
receive($w, 'state/WinAC/status', ['power' => true]);
SetValueBoolean($c1, true);
Stub::FireTimer($w, 'Window');
sent($w);
receive($w, 'state/WinAC/status', ['power' => true]); // late report right after switching off
check('Bericht direkt nach dem Ausschalten ist kein Eingriff', attr($w, 'WindowPaused') === true);
setAttr($w, 'WindowPausedAt', time() - 60);
receive($w, 'state/WinAC/status', ['power' => true]);
check('von Hand eingeschaltet: respektiert', attr($w, 'WindowPaused') === false && attr($w, 'WindowOverride') === true);
check('von Hand: Meldung', str_contains(attr($w, 'LastControl'), 'von Hand eingeschaltet'));
SetValueInteger($c2, 1);
check('von Hand: weiteres Fenster schaltet nicht wieder aus', timer($w, 'Window') === 0 && sent($w) === []);
SetValueBoolean($c1, false);
SetValueInteger($c2, 0);
check('von Hand: alle zu → nichts geschaltet, wieder scharf', sent($w) === [] && attr($w, 'WindowOverride') === false);

// reversed contact, no waiting time
$c3 = Stub_CreateVariable(VARIABLETYPE_BOOLEAN, true, 'Kontakt true = zu');
IPS_SetProperty($w, 'WindowValueContacts', '[]');
prop($w, 'WindowContacts', json_encode([['VariableID' => $c3, 'Inverted' => true]]));
prop($w, 'WindowDelay', 0);
sent($w);
check('umgekehrter Kontakt: true = zu', val($w, 'window_open') === false);
SetValueBoolean($c3, false);
check('Wartezeit 0: sofort aus', commands($w) === [['command/WinAC', ['power' => false]]]);
SetValueBoolean($c3, true);
check('umgekehrt zu: wieder an', commands($w) === [['command/WinAC', ['power' => true]]]);

// rotary handle with three states: 0 closed, 1 tilted, 2 open
receive($w, 'state/WinAC/status', ['power' => true]);
$h = Stub_CreateVariable(VARIABLETYPE_INTEGER, 0, 'Drehgriff');
IPS_SetProperty($w, 'WindowContacts', '[]');
prop($w, 'WindowValueContacts', json_encode([['VariableID' => $h, 'OpenValues' => '2']]));
sent($w);
SetValueInteger($h, 1);
check('Drehgriff "Offen bei 2": gekippt schaltet nicht', sent($w) === [] && val($w, 'window_open') === false);
SetValueInteger($h, 2);
check('Drehgriff "Offen bei 2": offen schaltet ab', commands($w) === [['command/WinAC', ['power' => false]]] && val($w, 'window_open') === true);
SetValueInteger($h, 1);
check('Drehgriff: von offen auf gekippt → gilt als zu, wieder an', commands($w) === [['command/WinAC', ['power' => true]]]);
receive($w, 'state/WinAC/status', ['power' => true]);
SetValueInteger($h, 0);
IPS_SetProperty($w, 'WindowContacts', '[]');
prop($w, 'WindowValueContacts', json_encode([['VariableID' => $h, 'OpenValues' => '']]));
sent($w);
SetValueInteger($h, 1);
check('Drehgriff automatisch: gekippt schaltet ab', commands($w) === [['command/WinAC', ['power' => false]]]);
SetValueInteger($h, 0);
check('Drehgriff zu → wieder an', commands($w) === [['command/WinAC', ['power' => true]]]);
receive($w, 'state/WinAC/status', ['power' => true]);
$t = Stub_CreateVariable(VARIABLETYPE_STRING, 'zu', 'Text-Kontakt');
IPS_SetProperty($w, 'WindowContacts', '[]');
prop($w, 'WindowValueContacts', json_encode([['VariableID' => $t, 'OpenValues' => 'Offen']]));
sent($w);
SetValueString($t, 'gekippt');
check('Text "gekippt" mit "Offen bei offen": nichts', sent($w) === []);
SetValueString($t, 'offen');
check('Text "offen": schaltet ab', commands($w) === [['command/WinAC', ['power' => false]]]);
SetValueString($t, 'zu');
sent($w);
// device with 1 closed / 2 tilted / 3 open, only fully open counts
$g = Stub_CreateVariable(VARIABLETYPE_INTEGER, 1, 'Griff 1-2-3');
IPS_SetProperty($w, 'WindowContacts', '[]');
prop($w, 'WindowValueContacts', json_encode([['VariableID' => $g, 'OpenValues' => ' 3 ']]));
sent($w);
check('Werte 1/2/3: 1 = zu', val($w, 'window_open') === false);
SetValueInteger($g, 2);
check('Werte 1/2/3, offen bei 3: gekippt (2) nichts', val($w, 'window_open') === false && sent($w) === []);
SetValueInteger($g, 3);
check('Werte 1/2/3: 3 = offen', val($w, 'window_open') === true);
IPS_SetProperty($w, 'WindowContacts', '[]');
prop($w, 'WindowValueContacts', json_encode([['VariableID' => $g, 'OpenValues' => '2;3']]));
SetValueInteger($g, 2);
check('mehrere Werte (2;3): gekippt zählt', val($w, 'window_open') === true);
SetValueInteger($g, 1);
check('mehrere Werte: 1 = zu', val($w, 'window_open') === false);
sent($w);
IPS_SetProperty($w, 'WindowValueContacts', '[]');
$legacy = Stub_CreateVariable(VARIABLETYPE_BOOLEAN, true);
prop($w, 'WindowContacts', json_encode([['VariableID' => $legacy, 'OpenValues' => 'false']]));
check('Zeile aus früher Build-6-Fassung ("OpenValues" false) = umgekehrt', val($w, 'window_open') === false);
$b1 = Stub_CreateVariable(VARIABLETYPE_BOOLEAN, false);
$i1 = Stub_CreateVariable(VARIABLETYPE_INTEGER, 1);
IPS_SetProperty($w, 'WindowValueContacts', json_encode([['VariableID' => $i1, 'OpenValues' => '2']]));
prop($w, 'WindowContacts', json_encode([['VariableID' => $b1, 'Inverted' => false]]));
check('beide Listen zusammen: Ja/Nein zu + Drehgriff gekippt = zu', val($w, 'window_open') === false);
SetValueInteger($i1, 2);
check('beide Listen: Drehgriff offen = offen', val($w, 'window_open') === true && in_array($i1, refs($w), true) && in_array($b1, refs($w), true));
SetValueInteger($i1, 0);
IPS_SetProperty($w, 'WindowValueContacts', '[]');
prop($w, 'WindowContacts', json_encode([['VariableID' => $c3, 'Inverted' => true]]));
sent($w);

$form = json_decode(file_get_contents(__DIR__ . '/../FaikoutDaikin/form.json'), true);
check('Raumfühler: nur Integer/Float wählbar', findItem($form['elements'], 'RoomSensor')['validVariableTypes'] === [1, 2]);

// without approval: shows the window, switches nothing, no error
prop($w, 'AllowControl', false);
receive($w, 'state/WinAC/status', ['power' => true]);
sent($w);
SetValueBoolean($c3, false);
check('ohne Freigabe: nichts geschaltet', sent($w) === [] && val($w, 'window_open') === true);
$form = json_decode(Stub::$instances[$w]->GetConfigurationForm(), true);
check('ohne Freigabe: Hinweis', findItem($form['elements'], 'WindowInfo')['caption'] === 'Nicht aktiv: oben „Steuerung freigeben“ anhaken.');
check('ohne Freigabe: keine Warnung im Log', count(array_filter(Stub::$log, fn($l) => str_contains($l, 'konnte nicht schalten'))) === 0);
IPS_SetProperty($w, 'WindowValueContacts', '[]');
prop($w, 'WindowContacts', '[]');
check('keine Kontakte: Fenster-Variable entfernt', vid($w, 'window_open') === 0 && refs($w) === []);

// ---------------------------------------------------------------- 18 setback and target range (Build 7)
$b = Stub::CreateInstance($class, ['Hostname' => 'SetAC', 'AllowControl' => true]);
receive($b, 'state/SetAC/status', $plain);
sent($b);
check('ohne Absenkung: keine Schalter-Variable', vid($b, 'setback') === 0);
prop($b, 'SetbackDelta', 2.0);
check('Absenkung eingerichtet: Schalter da (aus)', val($b, 'setback') === false);
receive($b, 'state/SetAC/status', ['temp' => 22.0, 'mode' => 'H']);
sent($b);
check('Absenkung eingerichtet: Soll bleibt, Sollwert am Gerät da', val($b, 'status_temp') === 22.0 && val($b, 'status_unit_temp') === 22.0);
RequestAction(vid($b, 'setback'), true);
check('Absenkung an (Heizen): Gerät auf 20', commands($b) === [['command/SetAC', ['temp' => 20]]], json_encode(commands($b)));
check('Absenkung an: Meldung', str_contains(attr($b, 'LastControl'), 'Absenkung an – das Klimagerät regelt jetzt auf 20,0 °C'), attr($b, 'LastControl'));
receive($b, 'state/SetAC/status', ['temp' => 20.0]);
check('Absenkung an: Solltemperatur bleibt 22', val($b, 'status_temp') === 22.0 && val($b, 'status_unit_temp') === 20.0);
RequestAction(vid($b, 'status_temp'), 23);
check('Soll ändern bei Absenkung: Gerät auf Soll − 2', commands($b) === [['command/SetAC', ['temp' => 21]]] && val($b, 'status_temp') === 23.0);
receive($b, 'state/SetAC/status', ['temp' => 21.0]);
check('Bestätigung ändert das Soll nicht', val($b, 'status_temp') === 23.0);
receive($b, 'state/SetAC/status', ['temp' => 19.0]);
check('Fernbedienung bei Absenkung: neues Soll = Gerät + 2', val($b, 'status_temp') === 21.0);
RequestAction(vid($b, 'setback'), false);
check('Absenkung aus: Gerät wieder auf Soll', commands($b) === [['command/SetAC', ['temp' => 21]]] && val($b, 'setback') === false);
receive($b, 'state/SetAC/status', ['temp' => 21.0]);
RequestAction(vid($b, 'setback'), true);
receive($b, 'state/SetAC/status', ['temp' => 19.0]);
sent($b);
receive($b, 'state/SetAC/status', ['mode' => 'C']);
check('Kühlen bei Absenkung: Soll + 2', commands($b) === [['command/SetAC', ['temp' => 23]]]);
receive($b, 'state/SetAC/status', ['temp' => 23.0]);
check('Kühlen: Solltemperatur bleibt', val($b, 'status_temp') === 21.0);
prop($b, 'SetbackDelta', 0.0);
check('Absenkung abgeschaltet während an: Gerät zurück aufs Soll', in_array(['command/SetAC', ['temp' => 21]], commands($b), true));
check('Absenkung abgeschaltet: Schalter und Sollwert am Gerät weg', vid($b, 'setback') === 0 && vid($b, 'status_unit_temp') === 0);
receive($b, 'state/SetAC/status', ['temp' => 24.0]);
check('ohne Absenkung: Solltemperatur wieder vom Gerät', val($b, 'status_temp') === 24.0);
$o = Stub::CreateInstance($class, ['Hostname' => 'OffAC', 'SetbackDelta' => 2.0]);
receive($o, 'state/OffAC/status', $plain);
try {
    IPS_RequestAction($o, 'setback', true);
    check('Absenkung ohne Freigabe abgelehnt', false);
} catch (Exception $e) {
    check('Absenkung ohne Freigabe abgelehnt', vid($o, 'setback') === 0);
}

// room sensor + setback
$k = Stub::CreateInstance($class, ['Hostname' => 'SBAC', 'AllowControl' => true, 'SetbackDelta' => 1.5]);
receive($k, 'state/SBAC/status', $plain);
$ks = Stub_CreateVariable(VARIABLETYPE_FLOAT, 0.0);
SetValueFloat($ks, 21.2);
prop($k, 'RoomSensor', $ks);
sent($k);
RequestAction(vid($k, 'setback'), true);
check('Raumfühler + Absenkung: control mit Soll − 1,5', in_array(['command/SBAC/control', ['env' => 21.2, 'target' => 20.5]], commands($k), true));
check('Raumfühler + Absenkung: Solltemperatur bleibt 22', val($k, 'status_temp') === 22.0);
Stub::FireTimer($k, 'Refresh');
check('Raumfühler + Absenkung: jede Minute abgesenkt', in_array(['command/SBAC/control', ['env' => 21.2, 'target' => 20.5]], commands($k), true));
check('Raumfühler + Absenkung: Formular nennt Absenkung', str_contains(attr($k, 'RoomInfo'), 'Absenkung aktiv: 20,5 °C'), attr($k, 'RoomInfo'));

// target range from the Faikout settings (t.min / t.max)
$g2 = Stub::CreateInstance($class, ['Hostname' => 'RangeAC', 'AllowControl' => true]);
receive($g2, 'state/RangeAC/status', $plain);
receive($g2, 'setting/RangeAC', ['t' => ['min' => 18, 'max' => 28]]);
sent($g2);
try {
    RequestAction(vid($g2, 'status_temp'), 30);
    check('t.max 28: 30 °C abgelehnt', false);
} catch (Exception $e) {
    check('t.max 28: 30 °C abgelehnt', str_contains($e->getMessage(), '28') && sent($g2) === []);
}
RequestAction(vid($g2, 'status_temp'), 27.5);
check('t.max 28: 27,5 °C geht', commands($g2) === [['command/RangeAC', ['temp' => 27.5]]]);
receive($g2, 'setting/RangeAC', ['tmin' => 17, 'tmax' => 30]);
RequestAction(vid($g2, 'status_temp'), 30);
check('flache Schreibweise tmin/tmax', commands($g2) === [['command/RangeAC', ['temp' => 30]]]);
receive($g2, 'setting/RangeAC', ['tmin' => 40, 'tmax' => 50]);
RequestAction(vid($g2, 'status_temp'), 32);
check('unplausible Grenzen → 16–32', commands($g2) === [['command/RangeAC', ['temp' => 32]]]);

// ---------------------------------------------------------------- 19 window "only turn down", settings via info/<host>/setting (Build 8)
$wl = Stub::CreateInstance($class, ['Hostname' => 'LowAC', 'AllowControl' => true]);
receive($wl, 'state/LowAC/status', $plain);
$wc = Stub_CreateVariable(VARIABLETYPE_BOOLEAN, false, 'Fenster');
IPS_SetProperty($wl, 'WindowDelay', 0);
IPS_SetProperty($wl, 'WindowAction', 1);
prop($wl, 'WindowContacts', json_encode([['VariableID' => $wc, 'Inverted' => false]]));
receive($wl, 'state/LowAC/status', ['temp' => 22.0, 'mode' => 'H']);
sent($wl);
SetValueBoolean($wc, true);
check('Fenster auf, herunterregeln: Gerät aufs Minimum, nicht aus', commands($wl) === [['command/LowAC', ['temp' => 16]]], json_encode(commands($wl)));
check('herunterregeln: Meldung', str_contains(attr($wl, 'LastControl'), 'heruntergeregelt auf 16,0 °C'), attr($wl, 'LastControl'));
receive($wl, 'state/LowAC/status', ['temp' => 16.0]);
check('herunterregeln: Solltemperatur bleibt 22', val($wl, 'status_temp') === 22.0 && val($wl, 'status_unit_temp') === 16.0);
SetValueBoolean($wc, false);
check('Fenster zu: zurück auf Soll', commands($wl) === [['command/LowAC', ['temp' => 22]]]);
receive($wl, 'state/LowAC/status', ['temp' => 22.0, 'mode' => 'C']);
sent($wl);
SetValueBoolean($wc, true);
check('Kühlen: aufs Maximum', commands($wl) === [['command/LowAC', ['temp' => 32]]]);
SetValueBoolean($wc, false);
sent($wl);
receive($wl, 'state/LowAC/status', ['temp' => 22.0, 'mode' => 'H']);
receive($wl, 'info/LowAC/setting', ['tmin' => 18, 'tmax' => 30, 'lockmode' => true]);
sent($wl);
SetValueBoolean($wc, true);
check('Einstellungen über info/<host>/setting: Minimum 18', commands($wl) === [['command/LowAC', ['temp' => 18]]]);
$form = json_decode(Stub::$instances[$wl]->GetConfigurationForm(), true);
check('info/<host>/setting: lockmode im Formular', findItem($form['actions'], 'DevLockmode')['value'] === true);
prop($wl, 'WindowAction', 0);
check('Auswahl auf Ausschalten während heruntergeregelt: Gerät zurück aufs Soll', in_array(['command/LowAC', ['temp' => 22]], commands($wl), true) && attr($wl, 'WindowLowered') === false);
SetValueBoolean($wc, false);
sent($wl);
// room sensor + turn down
$wr = Stub::CreateInstance($class, ['Hostname' => 'LowRS', 'AllowControl' => true, 'WindowDelay' => 0, 'WindowAction' => 1]);
receive($wr, 'state/LowRS/status', $plain);
$wrs = Stub_CreateVariable(VARIABLETYPE_FLOAT, 0.0);
SetValueFloat($wrs, 21.0);
$wrc = Stub_CreateVariable(VARIABLETYPE_BOOLEAN, false);
IPS_SetProperty($wr, 'RoomSensor', $wrs);
prop($wr, 'WindowContacts', json_encode([['VariableID' => $wrc, 'Inverted' => false]]));
sent($wr);
SetValueBoolean($wrc, true);
check('Raumfühler + herunterregeln: control mit Minimum', in_array(['command/LowRS/control', ['env' => 21, 'target' => 16]], commands($wr), true));
SetValueBoolean($wrc, false);
check('Raumfühler: Fenster zu → wieder Soll', in_array(['command/LowRS/control', ['env' => 21, 'target' => 22]], commands($wr), true));
check('neue Instanz: Gerätefühler heißt „Temperatur am Gerät“', IPS_GetName(vid($wl, 'status_home')) === 'Temperatur am Gerät');

// ---------------------------------------------------------------- 20 complete settings report, control values in the form (Build 9)
// Report as from Detlev's Faikout (05.12.2026): under the device ID, nested, only values that differ from the defaults
$dump = ['livestatus' => true, 'lockmode' => true, 'uart' => 1, 'hostname' => 'Faikout_Buero',
    'no' => ['cnwired' => true, 'as' => true], 'ha' => ['enable' => true], 'auto' => ['e' => false, 'r' => '0.0'],
    'heat' => ['over' => 1, 'back' => 1], 't' => ['max' => 25, 'heatmax' => 30],
    'mqtt' => ['host' => ['192.168.20.145:1024']], 'wifi' => ['ssid' => 'Heim'], 'blink' => [47, 47, 47]];
$sd = Stub::CreateInstance($class, ['Hostname' => 'Faikout_Buero', 'AllowControl' => true]);
receive($sd, 'state/Faikout_Buero', ['up' => true, 'id' => 'B43A45AEBCF4']);
receive($sd, 'state/Faikout_Buero/status', $plain);
$form = json_decode(Stub::$instances[$sd]->GetConfigurationForm(), true);
check('vor dem Lesen: Regelwerte gesperrt', findItem($form['actions'], 'DevHeatOver')['enabled'] === false && findItem($form['actions'], 'SendControl')['enabled'] === false);
check('vor dem Lesen: Hinweis', str_contains(findItem($form['actions'], 'ControlInfo')['caption'], 'Einstellungen neu laden'));
sent($sd);
IPS_RequestAction($sd, 'SendControlSettings', json_encode(['heatover' => 2]));
check('vor dem Lesen: nichts gesendet', sent($sd) === [] && str_contains(attr($sd, 'LastControl'), 'erst die Einstellungen'));
receive($sd, 'setting/B43A45AEBCF4', $dump);
$known = json_decode(attr($sd, 'DeviceSettings'), true);
check('Bericht unter Geräte-ID gelesen: verschachtelte Werte', $known['heatover'] === 1 && $known['heatback'] === 1 && $known['tmax'] === 25 && $known['theatmax'] === 30 && $known['haenable'] === true, json_encode($known));
check('fehlende Werte = Standard (t.min 16, cool 6)', $known['tmin'] === 16 && $known['coolover'] === 6 && $known['tcoolmin'] === 16);
try {
    RequestAction(vid($sd, 'status_temp'), 26);
    check('t.max 25 greift ohne t.min im Bericht', false);
} catch (Exception $e) {
    check('t.max 25 greift ohne t.min im Bericht', str_contains($e->getMessage(), '25'));
}
$fields = Stub::$instances[$sd]->__formFields();
check('Formular aktualisiert: Werte und freigegeben', ($fields['DevHeatOver']['value'] ?? null) === 1 && ($fields['DevTMax']['value'] ?? null) === 25 && ($fields['DevHeatOver']['enabled'] ?? null) === true && ($fields['SendControl']['enabled'] ?? null) === true);
$form = json_decode(Stub::$instances[$sd]->GetConfigurationForm(), true);
check('Formular: Regelwerte', findItem($form['actions'], 'DevHeatBack')['value'] === 1 && findItem($form['actions'], 'DevTMin')['value'] === 16 && findItem($form['actions'], 'DevTHeatMax')['value'] === 30 && findItem($form['actions'], 'DevCoolBack')['value'] === 6);
check('Formular: gelesen am', str_contains(findItem($form['actions'], 'ControlInfo')['caption'], 'Vom Faikout gelesen'));
check('Formular: lockmode', findItem($form['actions'], 'DevLockmode')['value'] === true);
sent($sd);
$all = ['heatover' => 1, 'heatback' => 3, 'coolover' => 6, 'coolback' => 6, 'tmin' => 16, 'tmax' => 25, 'theatmax' => 30, 'tcoolmin' => 16];
IPS_RequestAction($sd, 'SendControlSettings', json_encode($all));
$c = commands($sd);
check('geänderter Wert: Gruppe vollständig (heat.over bleibt 1)', $c === [['setting/Faikout_Buero', ['heat' => ['over' => 1, 'back' => 3]]], ['setting/Faikout_Buero', null]], json_encode($c));
check('Meldung nennt heat.back 3', str_contains(attr($sd, 'LastControl'), 'heat.back 3'), attr($sd, 'LastControl'));
receive($sd, 'setting/Faikout_Buero/heat.back', '3'); // our own message mirrored by the broker
check('eigene Einzel-Einstellung (Echo) wird ignoriert', json_decode(attr($sd, 'DeviceSettings'), true)['heatback'] === 1);
receive($sd, 'setting/Faikout_Buero', ['heat' => ['back' => 3]]); // a single value, not a complete report
$known = json_decode(attr($sd, 'DeviceSettings'), true);
check('einzelner Wert ändert nur diesen', $known['heatback'] === 3 && $known['tmax'] === 25 && $known['heatover'] === 1);
IPS_RequestAction($sd, 'SendControlSettings', json_encode($all));
check('nichts geändert: nichts gesendet', sent($sd) === [] && str_contains(attr($sd, 'LastControl'), 'Kein Wert geändert'));
IPS_RequestAction($sd, 'SendControlSettings', json_encode(['tmin' => 26, 'tmax' => 25] + $all));
check('t.min über t.max: nicht gesendet', sent($sd) === [] && str_contains(attr($sd, 'LastControl'), 'Nicht gesendet'));
IPS_RequestAction($sd, 'SendControlSettings', json_encode(['tmin' => 18, 'tmax' => 26, 'coolover' => 99] + $all));
$c = commands($sd);
check('mehrere Werte, Gruppen vollständig, außerhalb begrenzt', $c === [['setting/Faikout_Buero', ['cool' => ['over' => 20, 'back' => 6],
    't' => ['min' => 18, 'coolmin' => 16, 'max' => 26, 'heatmax' => 30, 'predicts' => 30, 'predictt' => 120, 'sample' => 900, 'control' => 600]]], ['setting/Faikout_Buero', null]], json_encode($c));
// Home Assistant after reading: group "ha" complete, other ha settings kept
receive($sd, 'setting/B43A45AEBCF4', ['ha' => ['enable' => true, 'domain' => 'home', 'fanrpm' => true], 't' => ['max' => 25, 'sample' => 600], 'mqtt' => ['host' => ['x']], 'wifi' => ['ssid' => 'Heim']]);
sent($sd);
IPS_RequestAction($sd, 'SendSettings', json_encode(['reporting' => 60, 'livestatus' => true, 'haenable' => false, 'lockmode' => false]));
$c = commands($sd);
check('ha.enable: Gruppe vollständig, domain/fanrpm bleiben', $c === [['setting/Faikout_Buero', ['reporting' => 60, 'livestatus' => true, 'lockmode' => false,
    'ha' => ['enable' => false, 'switches' => false, 'fanrpm' => true, 'comprpm' => false, '1c' => false, 'ram' => false, 'domain' => 'home']]], ['setting/Faikout_Buero', null]], json_encode($c));
IPS_RequestAction($sd, 'SendControlSettings', json_encode(['heatover' => 1, 'heatback' => 1, 'coolover' => 6, 'coolback' => 6, 'tmin' => 16, 'tmax' => 24, 'theatmax' => 32, 'tcoolmin' => 16]));
$c = commands($sd);
check('t.sample 600 aus dem Bericht bleibt erhalten', ($c[0][1]['t']['sample'] ?? null) === 600 && $c[0][1]['t']['max'] === 24, json_encode($c));
$form = json_decode(Stub::$instances[$sd]->GetConfigurationForm(), true);
check('Home Assistant nach dem Lesen bedienbar', findItem($form['actions'], 'DevHA')['enabled'] === true);
unset($dump['t'], $dump['lockmode']);
receive($sd, 'setting/B43A45AEBCF4', $dump);
$known = json_decode(attr($sd, 'DeviceSettings'), true);
check('vollständiger Bericht ohne t/lockmode: wieder Standard', $known['tmax'] === 32 && $known['theatmax'] === 32 && $known['lockmode'] === false);
RequestAction(vid($sd, 'status_temp'), 30);
check('danach 30 °C erlaubt', in_array(['command/Faikout_Buero', ['temp' => 30]], commands($sd), true));
$form = json_decode(Stub::$instances[$sd]->GetConfigurationForm(), true);
check('Knopf „Einstellungen neu laden“ im Formular', str_contains(json_encode($form['actions']), 'FAIKIN_ReloadSettings'));

// ---------------------------------------------------------------- 21 window "fan only" (Build 12, wish of muckel)
$wf = Stub::CreateInstance($class, ['Hostname' => 'FanAC', 'AllowControl' => true, 'WindowDelay' => 0, 'WindowAction' => 2]);
receive($wf, 'state/FanAC/status', $plain);
receive($wf, 'state/FanAC/status', ['power' => true, 'mode' => 'C', 'temp' => 24.0]);
$wfc = Stub_CreateVariable(VARIABLETYPE_BOOLEAN, false, 'Fenster');
prop($wf, 'WindowContacts', json_encode([['VariableID' => $wfc, 'Inverted' => false]]));
sent($wf);
SetValueBoolean($wfc, true);
$c = commands($wf);
check('Fenster auf, Lüften: Betriebsart F, nicht aus', $c === [['command/FanAC', ['mode' => 'F']]], json_encode($c));
check('Lüften: Meldung', str_contains(attr($wf, 'LastControl'), 'auf Lüften umgeschaltet'), attr($wf, 'LastControl'));
check('Lüften: vorherige Betriebsart gemerkt (Kühlen)', attr($wf, 'WindowFanMode') === 2);
receive($wf, 'state/FanAC/status', ['mode' => 'F']);
$form = json_decode(Stub::$instances[$wf]->GetConfigurationForm(), true);
check('Lüften: Hinweis im Formular', str_contains(findItem($form['elements'], 'WindowInfo')['caption'], 'auf Lüften umgeschaltet'));
sent($wf);
SetValueBoolean($wfc, false);
$c = commands($wf);
check('Fenster zu: zurück auf Kühlen', $c === [['command/FanAC', ['mode' => 'C']]], json_encode($c));
check('Fenster zu: Meldung nennt Kühlen', str_contains(attr($wf, 'LastControl'), 'wieder Kühlen'), attr($wf, 'LastControl'));
check('Fenster zu: Merker gelöscht', attr($wf, 'WindowFanMode') === 0);
receive($wf, 'state/FanAC/status', ['mode' => 'C']);
// changed by hand while the window is open
sent($wf);
SetValueBoolean($wfc, true);
receive($wf, 'state/FanAC/status', ['mode' => 'F']);
sent($wf);
receive($wf, 'state/FanAC/status', ['mode' => 'H']);
check('von Hand auf Heizen während Lüften: wird respektiert', attr($wf, 'WindowFanMode') === 0 && attr($wf, 'WindowOverride') === true);
SetValueBoolean($wfc, false);
check('danach Fenster zu: nichts zurückgestellt', sent($wf) === [] && attr($wf, 'WindowOverride') === false);
// already fan mode / switched off: nothing to do
receive($wf, 'state/FanAC/status', ['mode' => 'F']);
SetValueBoolean($wfc, true);
check('schon Lüften: nichts gesendet', sent($wf) === [] && attr($wf, 'WindowFanMode') === 0);
SetValueBoolean($wfc, false);
receive($wf, 'state/FanAC/status', ['mode' => 'C', 'power' => false]);
SetValueBoolean($wfc, true);
check('Gerät aus: nichts gesendet', sent($wf) === [] && attr($wf, 'WindowFanMode') === 0);
SetValueBoolean($wfc, false);
// option removed while fan only
receive($wf, 'state/FanAC/status', ['mode' => 'C', 'power' => true]);
SetValueBoolean($wfc, true);
receive($wf, 'state/FanAC/status', ['mode' => 'F']);
sent($wf);
prop($wf, 'WindowAction', 0);
check('Auswahl geändert während Lüften: zurück auf Kühlen', in_array(['command/FanAC', ['mode' => 'C']], commands($wf), true) && attr($wf, 'WindowFanMode') === 0);
// room sensor: no control messages while fan only
$wg = Stub::CreateInstance($class, ['Hostname' => 'FanRS', 'AllowControl' => true, 'WindowDelay' => 0, 'WindowAction' => 2]);
receive($wg, 'state/FanRS/status', $plain);
receive($wg, 'state/FanRS/status', ['power' => true, 'mode' => 'H']);
$wgs = Stub_CreateVariable(VARIABLETYPE_FLOAT, 0.0);
SetValueFloat($wgs, 21.0);
$wgc = Stub_CreateVariable(VARIABLETYPE_BOOLEAN, false);
IPS_SetProperty($wg, 'RoomSensor', $wgs);
prop($wg, 'WindowContacts', json_encode([['VariableID' => $wgc, 'Inverted' => false]]));
sent($wg);
SetValueBoolean($wgc, true);
receive($wg, 'state/FanRS/status', ['mode' => 'F']);
sent($wg);
Stub::$instances[$wg]->RequestAction('Refresh', 0);
$c = commands($wg);
check('Raumfühler: während Lüften kein control', array_filter($c, static fn ($m) => $m[0] === 'command/FanRS/control') === [], json_encode($c));
SetValueBoolean($wgc, false);
$c = commands($wg);
check('Raumfühler: Fenster zu → Heizen und wieder control', in_array(['command/FanRS', ['mode' => 'H']], $c, true) && in_array(['command/FanRS/control', ['env' => 21, 'target' => 22]], $c, true), json_encode($c));

// ---------------------------------------------------------------- 22 window "cooling: fan, heating: turn down" (Build 13, muckel)
$wm = Stub::CreateInstance($class, ['Hostname' => 'MixAC', 'AllowControl' => true, 'WindowDelay' => 0, 'WindowAction' => 3]);
receive($wm, 'state/MixAC/status', $plain);
receive($wm, 'state/MixAC/status', ['power' => true, 'mode' => 'H', 'temp' => 22.0]);
$wmc = Stub_CreateVariable(VARIABLETYPE_BOOLEAN, false, 'Fenster');
prop($wm, 'WindowContacts', json_encode([['VariableID' => $wmc, 'Inverted' => false]]));
receive($wm, 'state/MixAC/status', ['temp' => 22.0]);
sent($wm);
SetValueBoolean($wmc, true);
$c = commands($wm);
check('Auswahl 3, Heizen: herunterregeln, kein Lüften', $c === [['command/MixAC', ['temp' => 16]]] && attr($wm, 'WindowLowered') === true && attr($wm, 'WindowFanMode') === 0, json_encode($c));
SetValueBoolean($wmc, false);
$c = commands($wm);
check('Auswahl 3, Heizen: Fenster zu → wieder Soll', $c === [['command/MixAC', ['temp' => 22]]], json_encode($c));
receive($wm, 'state/MixAC/status', ['mode' => 'C', 'temp' => 22.0]);
sent($wm);
SetValueBoolean($wmc, true);
$c = commands($wm);
check('Auswahl 3, Kühlen: Lüften, nicht herunterregeln', $c === [['command/MixAC', ['mode' => 'F']]] && attr($wm, 'WindowFanMode') === 2 && attr($wm, 'WindowLowered') === false, json_encode($c));
receive($wm, 'state/MixAC/status', ['mode' => 'F']);
Stub::$instances[$wm]->ApplyChanges();
check('Auswahl 3: Lüften bleibt bei „Übernehmen“ bestehen', attr($wm, 'WindowFanMode') === 2);
sent($wm);
SetValueBoolean($wmc, false);
$c = commands($wm);
check('Auswahl 3, Kühlen: Fenster zu → wieder Kühlen', in_array(['command/MixAC', ['mode' => 'C']], $c, true), json_encode($c));

// ---------------------------------------------------------------- 23 umlauts, message when not reachable, operating state (Build 14)
// The MQTT server hands over one character per byte: "Büro" arrives as "BÃ¼ro"
$bytes = static fn (string $utf8): string => mb_convert_encoding($utf8, 'UTF-8', 'ISO-8859-1');
$um = Stub::CreateInstance($class, ['Hostname' => 'UmAC', 'AllowControl' => true]);
receive($um, 'state/UmAC/status', $plain);
Stub::$instances[$um]->ReceiveData(json_encode(['Topic' => 'error/UmAC/failed-set', 'Payload' => $bytes('{"description":"Gerät im Büro lehnt ab"}')]));
check('Umlaute: Fehlertext richtig gelesen', str_contains((string) val($um, 'error_failed_set'), 'Gerät im Büro'), (string) val($um, 'error_failed_set'));
Stub::$instances[$um]->ReceiveData(json_encode(['Topic' => 'state/UmAC/status', 'Payload' => '{"temp":23.5}']));
check('ohne Umlaute unverändert', val($um, 'status_temp') === 23.5);
Stub::$instances[$um]->ReceiveData(json_encode(['Topic' => 'error/UmAC/failed-set', 'Payload' => '{"description":"Büro € direkt"}']));
check('schon richtiges UTF-8 bleibt', str_contains((string) val($um, 'error_failed_set'), 'Büro € direkt'), (string) val($um, 'error_failed_set'));

// operating state
$os = Stub::CreateInstance($class, ['Hostname' => 'StateAC']);
receive($os, 'state/StateAC/status', ['online' => true, 'power' => true, 'mode' => 'H', 'temp' => 22.0]);
check('Betriebszustand: ohne Kompressor-Frequenz keine Variable', vid($os, 'status_state') === 0);
receive($os, 'state/StateAC/status', ['comp' => 45]);
check('Betriebszustand: Heizt', val($os, 'status_state') === 2);
receive($os, 'state/StateAC/status', ['comp' => 0]);
check('Betriebszustand: Wartet (an, Kompressor steht)', val($os, 'status_state') === 1);
receive($os, 'state/StateAC/status', ['mode' => 'C', 'comp' => 30]);
check('Betriebszustand: Kühlt', val($os, 'status_state') === 3);
receive($os, 'state/StateAC/status', ['mode' => 'D']);
check('Betriebszustand: Entfeuchtet', val($os, 'status_state') === 4);
receive($os, 'state/StateAC/status', ['mode' => 'F', 'comp' => 0]);
check('Betriebszustand: Lüftet', val($os, 'status_state') === 5);
receive($os, 'state/StateAC/status', ['mode' => 'A', 'comp' => 20, 'heat' => false]);
check('Betriebszustand: Automatik + heat false → Kühlt', val($os, 'status_state') === 3);
receive($os, 'state/StateAC/status', ['heat' => true]);
check('Betriebszustand: Automatik + heat true → Heizt', val($os, 'status_state') === 2);
receive($os, 'state/StateAC/status', ['power' => false]);
check('Betriebszustand: Aus', val($os, 'status_state') === 0);
// multi-split: the compressor runs for another indoor unit, the own fan stands still
receive($os, 'state/StateAC/status', ['power' => true, 'mode' => 'H', 'comp' => 60, 'fanrpm' => 0]);
check('Multisplit: Kompressor läuft, eigener Lüfter steht → Wartet', val($os, 'status_state') === 1);
receive($os, 'state/StateAC/status', ['fanrpm' => 850]);
check('Multisplit: eigener Lüfter läuft → Heizt', val($os, 'status_state') === 2);
receive($os, 'Faikout/StateAC', ['fanrpm' => [0, 0, 0]]);
check('Lüfter-Mittelwert 0 aus dem Bericht → Wartet', val($os, 'status_state') === 1);
receive($os, 'state/StateAC/status', ['fanrpm' => 700, 'power' => false]);
receive($os, 'Faikout/StateAC', ['power' => 1, 'comp' => [10, 35, 60]]);
receive($os, 'state/StateAC/status', ['power' => true, 'mode' => 'H']);
check('Betriebszustand: Mittelwert aus dem Bericht zählt', val($os, 'status_state') === 2);

// message when not reachable
$logs = static fn (): array => array_values(array_filter(Stub::$log, static fn ($l) => str_contains($l, '[LOG')));
$nf = Stub::CreateInstance($class, ['Hostname' => 'NoteAC']);
receive($nf, 'state/NoteAC', ['up' => true, 'id' => 'AABBCCDDEEFF']);
Stub::$log = [];
receive($nf, 'state/NoteAC', false);
check('Meldung aus (Standard): nichts im Meldungsfenster', $logs() === [], json_encode($logs()));
receive($nf, 'state/NoteAC', ['up' => true]);
prop($nf, 'NotifyOffline', true);
Stub::$log = [];
receive($nf, 'state/NoteAC', false);
check('Meldung an: Faikout offline → eine Warnung', count($logs()) === 1 && str_contains($logs()[0], 'offline'), json_encode($logs()));
receive($nf, 'state/NoteAC', false);
Stub::$instances[$nf]->RequestAction('Refresh', 0);
check('kein zweites Mal', count($logs()) === 1, json_encode($logs()));
receive($nf, 'state/NoteAC', ['up' => true]);
check('wieder da → Erledigt-Meldung', count($logs()) === 2 && str_contains($logs()[1], 'wieder erreichbar'), json_encode($logs()));
receive($nf, 'state/NoteAC/status', ['online' => false]);
check('Klimagerät antwortet nicht → Warnung', count($logs()) === 3 && str_contains($logs()[2], 'antwortet dem Faikout nicht'), json_encode($logs()));
receive($nf, 'state/NoteAC/status', ['online' => true]);
check('Klimagerät wieder da → Erledigt-Meldung', count($logs()) === 4);
$form = json_decode(Stub::$instances[$nf]->GetConfigurationForm(), true);
check('Formular: Panel Meldungen mit Haken', findItem($form['elements'], 'NotifyOffline') !== null);

// ---------------------------------------------------------------- 24 push messages (Build 15)
class FakeTileVisu extends IPSModule
{
}
$GLOBALS['pushes'] = [];
function VISU_PostNotification(int $id, string $title, string $text, string $type, int $target): bool
{
    $GLOBALS['pushes'][] = [$id, $title, $text];
    return true;
}
$visu = Stub::CreateInstance('FakeTileVisu');
Stub::$objects[$visu]['name'] = 'Kachel-Visu';
$pu = Stub::CreateInstance($class, ['Hostname' => 'PushAC', 'AllowControl' => true]);
Stub::$objects[$pu]['name'] = 'Büro';
receive($pu, 'state/PushAC', ['up' => true, 'id' => '112233445566']);
receive($pu, 'state/PushAC/status', $plain);
$form = json_decode(Stub::$instances[$pu]->GetConfigurationForm(), true);
$row = findItem($form['elements'], 'UnreachablePush');
check('Formular: Schalter und Knopf je Meldung', $row !== null && findItem($form['elements'], 'ErrorPush') !== null && findItem($form['elements'], 'RefusedPush') !== null
    && str_contains(json_encode($form['elements'], JSON_UNESCAPED_UNICODE), 'Text bearbeiten'));
check('Formular: Standardtexte deutsch', IPS_GetProperty($pu, 'UnreachablePushTitle') === 'Klima {Name} nicht erreichbar' && IPS_GetProperty($pu, 'UnreachablePush') === false);
receive($pu, 'state/PushAC', false);
check('Push ab Werk aus: nichts gesendet', $GLOBALS['pushes'] === []);
receive($pu, 'state/PushAC', ['up' => true]);
IPS_RequestAction($pu, 'TargetTest', json_encode([0, 0]));
check('Test ohne Ziel: Hinweis', str_contains(Stub::$instances[$pu]->__formFields()['PushResult']['caption'] ?? '', 'kein Ziel'));
IPS_RequestAction($pu, 'TargetTest', json_encode([$visu, 0]));
check('Test-Push an die Kachel-Visu', count($GLOBALS['pushes']) === 1 && $GLOBALS['pushes'][0][0] === $visu
    && str_contains(Stub::$instances[$pu]->__formFields()['PushResult']['caption'], 'Test gesendet an Kachel-Visu'));
IPS_RequestAction($pu, 'TargetKind', json_encode(['PushTarget1Kind', $visu]));
check('Ziel erkannt: Kachel-Visualisierung', Stub::$instances[$pu]->__formFields()['PushTarget1Kind']['caption'] === 'Kachel-Visualisierung');
IPS_RequestAction($pu, 'TargetKind', json_encode(['PushTarget1Kind', $pu]));
check('falsches Ziel: wird nicht unterstützt', Stub::$instances[$pu]->__formFields()['PushTarget1Kind']['caption'] === 'wird nicht unterstützt');
IPS_SetProperty($pu, 'PushTarget1', $visu);
IPS_SetProperty($pu, 'UnreachablePush', true);
IPS_SetProperty($pu, 'RefusedPush', true);
prop($pu, 'ErrorPush', true);
$GLOBALS['pushes'] = [];
receive($pu, 'state/PushAC', false);
check('offline → ein Push mit Name und Grund', count($GLOBALS['pushes']) === 1 && $GLOBALS['pushes'][0][1] === 'Klima Büro nicht erreichbar'
    && str_contains($GLOBALS['pushes'][0][2], 'Der Faikout ist offline – seit '), json_encode($GLOBALS['pushes'], JSON_UNESCAPED_UNICODE));
receive($pu, 'state/PushAC', false);
receive($pu, 'state/PushAC', ['up' => true]);
check('kein zweiter Push, keiner für „wieder da“', count($GLOBALS['pushes']) === 1);
receive($pu, 'error/PushAC/fault', ['description' => 'U4 Übertragungsfehler']);
check('Fehler → Push', count($GLOBALS['pushes']) === 2 && $GLOBALS['pushes'][1][1] === 'Klima Büro: Fehler' && str_contains($GLOBALS['pushes'][1][2], 'U4 Übertragungsfehler'), json_encode($GLOBALS['pushes'], JSON_UNESCAPED_UNICODE));
RequestAction(vid($pu, 'status_econo'), true);
receive($pu, 'error/PushAC/control', ['field' => 'econo', 'error' => 'Setting cannot be controlled']);
check('abgelehnte Änderung → Push', count($GLOBALS['pushes']) === 3 && $GLOBALS['pushes'][2][1] === 'Klima Büro: Änderung abgelehnt' && str_contains($GLOBALS['pushes'][2][2], 'Setting cannot be controlled'), json_encode($GLOBALS['pushes'], JSON_UNESCAPED_UNICODE));
IPS_RequestAction($pu, 'PushPreview', json_encode(['Unreachable', 'Achtung {Name}', '{Grund}!']));
check('Vorschau folgt dem Text', str_contains(Stub::$instances[$pu]->__formFields()['UnreachablePushPreview']['caption'], 'Vorschau: Achtung Büro – Der Faikout ist offline!'), Stub::$instances[$pu]->__formFields()['UnreachablePushPreview']['caption'] ?? '');
IPS_RequestAction($pu, 'PushTest', json_encode(['Unreachable', 'Achtung {Name}', '{Grund}!']));
check('„Test senden“ schickt genau diesen Text', end($GLOBALS['pushes'])[1] === 'Achtung Büro' && str_contains(Stub::$instances[$pu]->__formFields()['UnreachablePushTestResult']['caption'], 'Test gesendet'));
IPS_RequestAction($pu, 'PushDefault', 'Unreachable');
check('„Standardtext“ setzt zurück', Stub::$instances[$pu]->__formFields()['UnreachablePushTitle']['value'] === 'Klima {Name} nicht erreichbar');
IPS_SetProperty($pu, 'UnreachablePushTitle', str_repeat('x', 50));
prop($pu, 'UnreachablePushText', '');
receive($pu, 'state/PushAC', false);
check('Titel auf 32 Zeichen gekürzt, leerer Text → Standardtext', mb_strlen(end($GLOBALS['pushes'])[1]) === 32 && str_contains(end($GLOBALS['pushes'])[2], 'Der Faikout ist offline'));
check('Ziel als Referenz angemeldet', in_array($visu, Stub::$instances[$pu]->__references(), true));

// ---------------------------------------------------------------- 14 English console
Stub::LoadLocale($dir, false);
$en = Stub::CreateInstance($class, ['Hostname' => 'GuestAC']);
receive($en, 'state/GuestAC/status', $realStatus);
check('englisch: Name', Stub::$objects[vid($en, 'status_temp')]['name'] === 'Target temperature');
$form = json_decode(Stub::$instances[$en]->GetConfigurationForm(), true);
check('englisch: Formular', is_array($form));

// ---------------------------------------------------------------- result
check('keine fehlenden Übersetzungen', Stub::$missingTranslations === [], implode(' | ', array_keys(Stub::$missingTranslations)));
echo "$passed Prüfungen ok, $failed Fehler" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
