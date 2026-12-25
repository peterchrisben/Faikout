# Tests am echten Gerät

| Was | Wie prüfen | Wann | Status |
|---|---|---|---|
| Nachrichten kommen an | Instanz anlegen, Hostname eintragen → „Letzte Nachricht …“, Debug zeigt `state/<host>`, `Faikout/<host>` | Build 1 | ok (Detlev 22.11., Rainer 24.11.) |
| Geräte-ID erkannt | Formular unter „Status jetzt anfordern“: „Geräte-ID …“ | Build 1 | offen |
| Werte plausibel | Solltemperatur ≠ Raumtemperatur, Betriebsart/Lüfter als Text, Energie in kWh | Build 1 | ok (Rainer 24.11., 3 Innengeräte) |
| Status ohne Live-Status | Live-Status im Faikout aus → Werte trotzdem spätestens nach 1 min aktuell | Build 1 | offen |
| Faikout offline | Faikout vom Strom → „Faikout verbunden“ = Nein; nach 5 min Status 201 | Build 1 | offen |
| Kompressor-Einheit | Wert von `status_comp` mit Weboberfläche vergleichen (Hz oder %?) | Build 1 | offen |
| BLE-Batterie | `status_ble_bat` = Prozent? (Kris hatte mV) | Build 1, nur mit BLE-Sensor | offen |
| Darstellung in der App | Variablen in der Symcon-App (iOS/Android) ansehen, nicht nur im Browser | Build 1 | offen |
| Darstellung ersetzt altes Profil | Nach Übernahme einer Kris-Instanz: Variable zeigt Darstellung, nicht mehr FAIKIN_-Profil | bei Store-Übergabe | offen |
| Befehls-Topics | Kris' Modul: Ein/Aus, Eco, Swing kommen an (Detlev 22.11.); Firmware-Quelltext bestätigt Format | vor Build 2 | ok |
| Steuern mit Freigabe | Haken setzen → Ein/Aus, Betriebsart, Soll, Lüfter, Lamellen in der Visu schalten; Variable folgt nach 1–2 s | Build 2 | teilweise: Solltemperatur im Heizbetrieb ok (Detlev 24.11.), Rest am Wochenende |
| Ablehnung | Funktion schalten, die das Gerät nicht hat → Meldung im Formular/Meldungsfenster | Build 2 | offen |
| Aktuelle Leistung | `status_consumption` = W aus der Weboberfläche | Build 2 | ok (Detlev 24.11.) |
| Schieberegler/Aufzählung in der App | Solltemperatur, Betriebsart, Lüfter in der Symcon-App ansehen | Build 2 | offen |
| Übernahme Kris-Instanz | Store-Update auf Beta: Variablen bleiben, Steuern geht weiter, Hinweis + Knopf „Freigabe zurücknehmen“, `FAIKIN_…`-Skripte laufen | Build 3 (Beta) | teilweise: Variablen bleiben, archivierte alte bleiben stehen (Rainer 24.11.); Steuern offen |
| Übernahme von Stable 1.5.2 | ein Nutzer mit 1.5.2 aktualisiert (später über Stable) | nach Beta | offen |
| Nachtmodus beim Einschalten | Option an → Einschalten → Lüfter steht auf Nacht | Build 3 | offen |
| LED am Faikout | „LED am Faikout aus“ schalten → LED geht aus, Variable folgt | Build 3 | offen |
| Faikout-Einstellungen | Live-Status im Formular einschalten und senden → Weboberfläche zeigt es | Build 3 | offen |
| Raumfühler: Übertragung | Fühler-Variable wählen → Debug zeigt alle 60 s `command/<host>/control` mit `env`/`target`; „Referenztemperatur“ = Fühlerwert | Build 6 | offen |
| Raumfühler: Regelung | Solltemperatur setzen → Faikout stellt „Sollwert am Gerät“ nach, Raum erreicht die Solltemperatur; „Solltemperatur“ bleibt stehen | Build 6, Heizbetrieb und im Sommer Kühlen | offen |
| Raumfühler: mit Faikout-Automatik | Automatik aktiv → „Solltemperatur“ = Automatik-Soll, Änderung stellt beide um | Build 6 | offen |
| Raumfühler: Ausfall | Zyklus auf 5 min, Fühler 6 min nichts senden lassen → Warnung, „Referenztemperatur“ leer, Gerät regelt mit eigenem Fühler auf die Solltemperatur; Fühler sendet wieder → zurück | Build 6 | offen |
| Fensterkontakt | Fenster auf → nach Wartezeit aus; zu → wieder an; von Hand an bei offenem Fenster bleibt an | Build 6 | offen |
| Energie-Manager | Klimagerät als Verbraucher eintragen (Eingeschaltet / Aktuelle Leistung) → schaltet bei Überschuss | Build 6 | offen |
| lockmode | Raumfühler einrichten → Meldung „lockmode eingeschaltet“, Faikout wechselt nicht mehr aufs Kühlen; Schalter unter „Einstellungen des Faikout“ zeigt an | Build 7 | offen |
| Multisplit mit Raumfühler | Alle Innengeräte heizen, keins schaltet ab (Detlev, Martin) | Build 7 | offen |
| Absenkung | Absenken um 2 eintragen, Schalter an → Sollwert am Gerät −2 (Kühlen +2), Solltemperatur bleibt; aus → zurück | Build 7 | offen |
| Grenzen t.min/t.max | Debug `setting/<host>` ansehen: kommen t.min/t.max an? Solltemperatur lässt sich nicht darüber hinaus stellen | Build 7 | offen |
| Fenster: nur herunterregeln | „Bei offenem Fenster“ = „Nur herunterregeln“, Fenster auf → Sollwert am Gerät aufs Minimum, Gerät bleibt an; zu → zurück | Build 8 | offen |
| Einstellungen empfangen | „Einstellungen neu laden“ → Debug zeigt setting/… oder info/…/setting, Formular zeigt echte Werte (Detlev) | Build 8 | offen |
| Regelwerte lesen | „Einstellungen neu laden“ → „Vom Faikout gelesen“, Felder zeigen die Werte der Weboberfläche (Detlev: heat.over 1, heat.back 1, t.max 25, t.heatmax 30), Solltemperatur nicht über t.max | Build 9 | offen |
| Regelwerte senden | „Heizen: back“ ändern, senden → Weboberfläche zeigt den neuen Wert, Meldung nennt nur den geänderten Wert | Build 9 | offen |
| Home Assistant | Haken „Meldungen für Home Assistant“ senden → Weboberfläche zeigt ha.enable | Build 9 | offen |
| Regelwerte einzeln | t.max ändern, senden → nach „Einstellungen neu laden“ bleibt t.heatmax unverändert (Martin) | Build 10 | offen |
| Regelwerte als ganze Gruppe | heat.over/back auf 2/2 senden → nach „Einstellungen neu laden“ stehen 2/2, t.heatmax unverändert (Martin, Detlev) | Build 11 | offen |
| Fenster: Auf Lüften umschalten | Kühlen an, Fenster auf → nach Wartezeit Lüften, Klappen bleiben offen; Fenster zu → wieder Kühlen (muckel) | Build 12 | offen |
| Fenster: Kühlen Lüften / Heizen herunterregeln | Heizen an, Fenster auf → Sollwert am Gerät aufs Minimum, Gerät bleibt an; im Sommer beim Kühlen → Lüften (muckel, Multisplit) | Build 13 | offen |
| Umlaute | Text mit Umlaut vom Faikout (z. B. BLE-Sensor „Büro“ oder Fehlertext) kommt richtig an | Build 14 | offen |
| Meldung nicht erreichbar | Haken unter „Meldungen“ setzen, Faikout stromlos → genau eine Warnung im Meldungsfenster, nach dem Einschalten eine Erledigt-Meldung | Build 14 | offen |
| Betriebszustand | Beim Heizen „Heizt“, bei erreichtem Soll (Kompressor 0 Hz) „Wartet“, aus = „Aus“ | Build 14 | offen |
| Push: Test | Ziel wählen (Kachel-Visu), „Test-Push senden“ → Nachricht kommt auf dem Handy an, Ergebniszeile zeigt „Test gesendet an …“ | Build 15 | offen |
| Push: nicht erreichbar | Schalter an, Faikout stromlos → genau ein Push mit Name und Grund | Build 15 | offen |
| Push: Text bearbeiten | Dialog öffnen, Text ändern → Vorschau folgt, „Test senden“ schickt den geänderten Text, nach „Änderungen übernehmen“ bleibt er | Build 15 | offen |
| Betriebszustand Multisplit | Ein Innengerät heizt, die anderen haben Soll erreicht (Lüfter aus) → nur das eine zeigt „Heizt“, die anderen „Wartet“ (muckel) | Build 16 | offen |
