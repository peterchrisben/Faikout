# Changelog

## Version 2.1

### Build 16 (25.12.2026)

#### Behoben
- **Betriebszustand bei Multisplit** (muckel): Alle Innengeräte zeigten „Heizt“, sobald der Kompressor für eines lief. Die Kompressor-Frequenz gehört zum Außengerät; ein Innengerät zählt jetzt nur als arbeitend, wenn auch sein eigener Lüfter dreht (`fanrpm`, sofern gemeldet). Sonst „Wartet“.

### Build 15 (23.12.2026)

#### Neu
- **Push-Nachrichten** im Panel „Meldungen“ (alle ab Werk aus): Ziele Kachel-Visualisierung, WebFront oder Pushover (bis zu zwei), „Test-Push senden“. Drei Meldungen, jede mit Schalter und eigenem Text („Text bearbeiten …“ mit Platzhaltern, Vorschau, Standardtext, Test senden): Nicht erreichbar, Fehler des Klimageräts, Abgelehnte Änderung. Gleiches Muster wie im Modul EMS-ESP.

### Build 14 (22.12.2026)

#### Neu
- **Betriebszustand** (`status_state`): Aus, Wartet, Heizt, Kühlt, Entfeuchtet, Lüftet – aus Ein/Aus, Betriebsart und Kompressor-Frequenz. Nur bei Geräten, die die Kompressor-Frequenz melden; abwählbar unter „Werte auswählen“.
- **Panel „Meldungen“** mit dem Haken „Meldung, wenn der Faikout nicht erreichbar ist“ (Standard aus): eine Warnung im Meldungsfenster, wenn der Faikout offline geht, verstummt oder das Klimagerät nicht antwortet, und eine Meldung, wenn alles wieder da ist.

#### Behoben
- **Umlaute** in Texten vom Faikout (z. B. Fehlertexte, Name des BLE-Sensors) kamen als „BÃ¼ro“ statt „Büro“ an. Der MQTT-Server liefert jedes Byte als eigenes Zeichen; das wird jetzt vor dem Auswerten zurückgewandelt, beim Senden umgekehrt.

### Build 13 (12.12.2026)

#### Neu
- **Fensterkontakte: „Kühlen: Lüften, Heizen: herunterregeln“** als vierte Auswahl bei „Bei offenem Fenster“ (Vorschlag muckel): Bei Multisplit kann kein Innengerät lüften, solange ein anderes heizt. Beim Kühlen/Trocknen wird auf Lüften umgeschaltet, beim Heizen nur heruntergeregelt. Die bisherigen Auswahlen bleiben unverändert.

### Build 12 (06.12.2026)

#### Neu
- **Fensterkontakte: „Auf Lüften umschalten“** als dritte Auswahl bei „Bei offenem Fenster“ (Wunsch muckel): Fenster offen → nach der Wartezeit Betriebsart Lüften, alle Fenster zu → wieder die vorherige Betriebsart. Die Klappen bleiben offen. Von Hand gewählte Betriebsart wird respektiert; mit eigenem Raumfühler pausiert die Regelung währenddessen.

### Build 11 (06.12.2026)

#### Behoben
- **Regelwerte ließen sich mit Build 10 nicht ändern** (Martin: Werte springen beim Senden zurück) – Einzelwerte über `setting/<host>/<name>` hat der Faikout offenbar nicht übernommen. Jetzt geht immer die **ganze Gruppe** in einer Nachricht (`{"t":{"min":…,"coolmin":…,"max":…,"heatmax":…,"predicts":…,"predictt":…,"sample":…,"control":…}}`): geänderte Werte plus die vom Faikout gelesenen, sonst die Standardwerte. So bleibt kein Wert auf der Strecke (Fehler aus Build 9) und die Änderung kommt an.
- „Meldungen für Home Assistant“ geht ebenso als ganze Gruppe `ha` (inkl. ha.domain usw.) und ist erst nach dem Lesen der Einstellungen bedienbar.

#### Dokumentation
- README: Fehlersuche Regelwerte/Gruppen, Home Assistant grau.

### Build 10 (06.12.2026)

#### Behoben
- **Regelwerte setzten andere Werte zurück** (Martin): Build 9 schickte geänderte Werte als Gruppe (`{"t":{"max":25}}`), der Faikout setzt dabei die übrigen Werte der Gruppe auf Standard (t.max geändert → t.heatmax wieder 32; heat.back geändert → heat.over wieder 6). Jetzt geht jeder Wert einzeln über `setting/<host>/<name>` (z. B. `setting/<host>/t.max`). Ebenso „Meldungen für Home Assistant“ (`ha.enable`), damit die übrigen ha-Einstellungen bleiben.

#### Dokumentation
- README: Hinweis zum Takten (over/back kleiner stellen), Werte nach Build 9 prüfen.

### Build 9 (05.12.2026)

#### Neu
- **Regelwerte und Grenzen im Formular** unter „Einstellungen des Faikout“: Heizen/Kühlen „over“ und „back“ (`heat.over`, `heat.back`, `cool.over`, `cool.back`), Solltemperatur min./max. (`t.min`, `t.max`), Heizen: Gerät höchstens (`t.heatmax`), Kühlen: Gerät mindestens (`t.coolmin`) (Wunsch Detlev). Bedienbar erst, wenn die Einstellungen gelesen sind; „Regelwerte senden“ schickt nur geänderte Werte, in derselben Form, wie der Faikout sie meldet.
- Knopf „Einstellungen neu laden“.

#### Behoben
- **Grenzen t.min/t.max griffen nicht:** Der Faikout meldet nur Werte, die vom Standard abweichen, und verschachtelt (`{"t":{"max":25}}`). Fehlte `t.min` (Standard 16), ignorierte das Modul auch `t.max`. Jetzt gelten fehlende Werte eines vollständigen Berichts als Standard (auch lockmode).
- Meldungen für Home Assistant werden als `{"ha":{"enable":…}}` gesendet – so, wie der Faikout die Einstellung selbst meldet.

#### Dokumentation
- README: Tabelle der Regelwerte, Feinabstimmung mit „back“, Fehlersuche Einstellungen (Antwort unter der Geräte-ID).

### Build 8 (05.12.2026)

#### Neu
- **Fensterkontakte: „Bei offenem Fenster“ → „Ausschalten“ (wie bisher, Standard) oder „Nur herunterregeln“** (Wunsch Detlev): Das Gerät bleibt an, die Solltemperatur geht beim Heizen auf das Minimum, beim Kühlen auf das Maximum (t.min/t.max), bis alle Fenster zu sind. Die Solltemperatur bleibt stehen.

#### Behoben
- Einstellungen des Faikout wurden bei manchen Geräten nie empfangen (Detlev: keine „setting“-Zeile im Debug) – das Modul wertet jetzt auch `info/<host>/setting` aus. Damit greifen t.min/t.max und der lockmode-Schalter zeigt den echten Stand.

#### Geändert
- Der Fühler im Innengerät heißt bei neuen Instanzen „Temperatur am Gerät“ statt „Raumtemperatur“ (bestehende Variablen behalten ihren Namen).

### Build 7 (05.12.2026)

#### Geändert
- **Raumfühler: Heizen/Kühlen wird nicht mehr automatisch gewechselt.** Mit externem Fühler wechselte der Faikout selbst zwischen Heizen und Kühlen – gegen einen Kachelofen und bei Multisplit schädlich (Innengerät mit anderer Betriebsart schaltet ab; Rückmeldungen Martin und Detlev). Das Modul schaltet beim Einrichten des Raumfühlers die Faikout-Einstellung `lockmode` ein (Meldung im Meldungsfenster), einmal je Einrichtung.
- „Fühler meldet spätestens alle (Min.)“: Standard 150 statt 30 Minuten – Shelly H&T Gen3 melden bei gleichbleibender Temperatur nur alle 2 Stunden. Bestehende Instanzen behalten ihren Wert.

#### Neu
- **Absenkung:** Schalter „Absenkung“ (`setback`) senkt die Solltemperatur um einen einstellbaren Wert (beim Kühlen/Trocknen hebt er sie an), z. B. per Wochenplan (Wunsch Detlev). „Solltemperatur“ bleibt die normale Temperatur, der Wert am Gerät steht in „Sollwert am Gerät“; Änderungen per Fernbedienung werden als neue Solltemperatur übernommen. Mit Raumfühler wirkt die Absenkung auf die Raumtemperatur.
- **Grenzen der Solltemperatur aus dem Faikout:** Meldet der Faikout `t.min`/`t.max`, gelten diese für Solltemperatur und Schieberegler (Wunsch Detlev; sonst 16–32 °C).
- „Einstellungen des Faikout“: Schalter „Heizen/Kühlen nicht autom. wechseln“ (`lockmode`). Wird nur gesendet, wenn er angehakt oder der Wert des Faikout bekannt ist.

#### Dokumentation
- README: Abschnitt „Feinabstimmung“ (Fühlerplatz, `heat.over`/`heat.back`, `t.heatmax`, Fernbedienung), Abschnitt „Absenkung“.

### Build 6 (03.12.2026)

#### Neu
- **Eigener Raumtemperatur-Fühler:** Eine Temperatur-Variable aus Symcon kann den Fühler im Innengerät ersetzen. Das Modul schickt Raum- und Solltemperatur jede Minute und bei Änderung an den Faikout (`command/<host>/control`), der Faikout stellt den Sollwert des Geräts selbst nach. „Solltemperatur“ gilt dann für den Raum, neu ist „Sollwert am Gerät“ (`status_unit_temp`). Bei aktiver Faikout-Automatik folgt die Solltemperatur der Automatik-Solltemperatur. Einstellbar, wie oft der Fühler spätestens meldet (Standard 30 Minuten): Kommt in der Zeit kein Wert oder ein unplausibler, regelt das Klimagerät sofort wieder mit dem eigenen Fühler auf die Solltemperatur (Warnung im Meldungsfenster), bis der Fühler wieder meldet. Setzt „Steuerung freigeben“ voraus.
- **Fensterkontakte:** Fenster offen → nach der Wartezeit (Standard 60 s) aus; alle Fenster zu → wieder an, wenn das Modul ausgeschaltet hat. Von Hand bei offenem Fenster eingeschaltet bleibt an, bis alle Fenster zu waren. Zwei Listen: Ja/Nein-Kontakte (Boolean, „Umgekehrt“ je Kontakt) und Kontakte mit mehreren Zuständen (Integer/String, z. B. Drehgriff 0/1/2) mit „Offen bei Wert“ (z. B. `2`, `1,2`, `3`, `offen,gekippt`; leer = Zahl über 0). Neue Variable „Fenster offen“ (`window_open`). Setzt „Steuerung freigeben“ voraus.
- Fühler und Kontakte werden als Referenz angemeldet. Als Raumfühler lassen sich nur Integer-/Float-Variablen wählen, als Ja/Nein-Kontakt nur Boolean, als Kontakt mit mehreren Zuständen Integer und String.

#### Dokumentation
- README: Abschnitte Raumtemperatur-Fühler, Fensterkontakte, Energie-Manager von Symcon (Schaltvariable „Eingeschaltet“, Verbrauch „Aktuelle Leistung“), Hinweis Präsenzsensor/LED in der Fehlersuche.

## Version 2.0

### Build 5 (25.11.2026)

#### Behoben
- Formular unter Symcon 9.1: Lange Beschriftungen von Eingabefeldern wurden umgebrochen und über das Feld darüber gelegt. „Hostname des Faikout“ und „Meldeintervall (Sekunden)“ sind jetzt kurz, die Hinweise stehen im Text darunter bzw. darüber. Einstellungen bleiben erhalten.

#### Dokumentation
- README: Hinweis, dass Abwählen eines Werts die Variable löscht (außer sie wird archiviert).
- Neue Prüfung `tests/check_captions.py`: Beschriftungen von Eingabefeldern höchstens 38 Zeichen.

### Build 4 (24.11.2026)

#### Geändert
- „Energieverbrauch gesamt“ heißt jetzt „Energiezähler Außengerät“: Bei Multisplit melden alle Innengeräte (fast) denselben Zählerstand des gemeinsamen Außengeräts. Bestehende Variablen behalten ihren Namen (der gehört dem Benutzer).

#### Behoben
- Die alten Variablen `info_version` und `info_up_to_date` aus „Faikin 4 Daikin“ werden jetzt mit aufgeräumt (gelöscht, außer sie werden archiviert).

### Build 3 (23.11.2026)

#### Geändert
- Übernahme des Store-Eintrags „Faikin 4 Daikin“ (net.lorbetzki.faikin4daikin) von Kris: Bibliotheks- und Modul-ID sowie Präfix `FAIKIN` wie bei Kris – bestehende Instanzen bekommen das neue Modul als Update, Variablen und Archive bleiben. Name im Store: „Faikout 4 Daikin“.
- Befehle jetzt `FAIKIN_…` statt `FAIKOUT_…`. Testinstanzen von Build 1/2 (eigene Test-IDs) neu anlegen.

#### Neu
- Funktionen aus Kris' Modul: `FAIKIN_SetFaikinLed`, `FAIKIN_SetSilentModeOnStart`, `FAIKIN_RestartDevice`, `FAIKIN_ReloadSettings`.
- Variable „LED am Faikout aus“ (`setting_dark`) und Option „Beim Einschalten Nachtmodus“ (`silentModeOnStart`, Einschalten setzt dann den Lüfter auf Nacht).
- Formular: Einstellungen des Faikout (Meldeintervall, Live-Status, Home Assistant) senden, Faikout neu starten.

## Version 1.0

### Build 2 (22.11.2026)

#### Neu
- Steuern: Ein/Aus, Betriebsart, Solltemperatur, Lüfterstufe, Lamellen, Eco, Powerful, Komfort, Leise, Präsenzsensor, Streamer, LED, Leistungsbegrenzung sowie Faikout-Automatik (freigeben, automatisch ein/aus, Soll, Bereich). Befehl über `command/<host>` mit JSON, so wie die Firmware ihn erwartet (true/false, Zahl, ein Buchstabe für Betriebsart und Lüfter).
- Häkchen „Steuerung freigeben“ (Standard aus). Ohne Freigabe sind alle Werte nur Anzeige.
- Instanzen, die von „Faikin 4 Daikin“ übernommen werden, bleiben schaltbar (einmalige Erkennung an vorhandenen Variablen mit Aktion), mit Knopf „Freigabe zurücknehmen“.
- Der Wert wird nicht vorab gesetzt, sondern aus der Rückmeldung des Geräts übernommen. Kommt keine Rückmeldung, fragt das Modul nach 5 s nach; nach 20 s oder bei einer Ablehnung (`error/<host>/control`, `failed-set`) steht eine Meldung im Formular und im Meldungsfenster.
- Bei aktiver Faikout-Automatik wird mit der Solltemperatur auch die Automatik-Solltemperatur gesetzt (wie bei Home Assistant).
- Aktuelle Leistung in W (`status_consumption`).
- Firmware-Version mit Build-Datum, z. B. „5298aa2d (19.11.2026)“.

#### Geändert
- Leistungsbegrenzung ist standardmäßig angehakt.

### Build 1 (22.11.2026)

#### Neu
- Erste Testversion, nur lesen: Daikin-Klimageräte über Faikout/Faikin per MQTT (Symcon-MQTT-Server).
- Topics getrennt ausgewertet: `state/<host>` (Faikout selbst, offline = `false`), `state/<host>/status` (Klimagerät), `Faikout/<host>` bzw. `Faikin/<host>` (regelmäßiger Bericht, Mittelwert aus Min/Mittel/Max), `setting/<host>`, `error/<host>/…`. Home-Assistant-Werte in `state/<host>` werden nicht in die Klimagerät-Variablen übernommen.
- Faikout wird am Hostnamen und an der Geräte-ID erkannt (Groß-/Kleinschreibung egal).
- Werte werden vor dem Schreiben auf den Variablentyp geprüft; unbrauchbare Werte werden übersprungen.
- Werte auswählen (Liste mit Haken), Variable erst, wenn der Wert gemeldet wird; archivierte Werte bleiben beim Abwählen.
- Darstellungen statt Variablenprofilen.
- Status jede Minute anfordern, wenn der Faikout ihn nicht von selbst schickt; Status 201 nach 5 Minuten ohne Nachricht, 202 wenn der MQTT-Server nicht aktiv ist.
- Idents wie in „Faikin 4 Daikin“ von Kris (Übernahme später möglich); ersetzte Variablen (`status_auto0`, `status_auto1`, `status_ipv4`) werden gelöscht, außer sie werden archiviert.
- Installierte Version ganz unten im Formular.
- Texte englisch im Code, Deutsch in `locale.json`.
