# Faikout 4 Daikin

Symcon-Modul für Daikin-Klimageräte mit einem **Faikout**-Modul (früher **Faikin**). Der Faikout ist eine kleine ESP32-Platine, die an die Service-Schnittstelle des Innengeräts (S21 bzw. X50) gesteckt wird und das Klimagerät lokal über MQTT bereitstellt – ohne Daikin-Cloud.

**Aktuelle Version:** 2.1 (Build 16)

Nachfolger von [„Faikin 4 Daikin“](https://github.com/lorbetzki/net.lorbetzki.faikin4daikin) von Kris, der die Weiterentwicklung seiner Module 2025 beendet und zur Übernahme freigegeben hat ([Forum](https://community.symcon.de/t/supportende-meiner-module/141740)). Danke, Kris, für die Vorarbeit! Der Code ist neu geschrieben. Modul-ID, Befehle (`FAIKIN_…`) und Variablen sind dieselben – es ist ein Update von „Faikin 4 Daikin“, bestehende Instanzen, Variablen und Archive bleiben erhalten.

## Inhalt

1. [Funktionsumfang](#1-funktionsumfang)
2. [Voraussetzungen](#2-voraussetzungen)
3. [Einrichtung](#3-einrichtung)
4. [Werte](#4-werte)
5. [Eigener Raumtemperatur-Fühler](#5-eigener-raumtemperatur-fühler)
6. [Fensterkontakte](#6-fensterkontakte)
7. [Absenkung](#7-absenkung)
8. [Energie-Manager von Symcon](#8-energie-manager-von-symcon)
9. [PHP-Befehle](#9-php-befehle)
10. [Fehlersuche](#10-fehlersuche)
11. [Lizenz und Markenhinweis](#11-lizenz-und-markenhinweis)

## 1. Funktionsumfang

- Liest alle Werte, die der Faikout meldet: Ein/Aus, Betriebsart, Solltemperatur, Lüfterstufe, Lamellen, Sonderfunktionen (Eco, Powerful, Komfort, Leise, Streamer …), Raum-/Außen-/Kältemitteltemperatur, Luftfeuchtigkeit, Lüfterdrehzahl, Kompressor, Energieverbrauch, Faikout-Automatik, BLE-Sensor, Geräte- und Fehlermeldungen.
- Steuern aus Symcon (nach Freigabe): Ein/Aus, Betriebsart, Solltemperatur, Lüfter, Lamellen, Sonderfunktionen, Leistungsbegrenzung und Faikout-Automatik. Angezeigt wird immer, was das Gerät zurückmeldet; was es nicht übernimmt, meldet das Modul im Klartext.
- Eine Variable entsteht erst, wenn der Faikout den Wert meldet – nicht jedes Klimagerät hat jede Funktion.
- Jeder Wert lässt sich einzeln an- oder abwählen. Archivierte Werte bleiben beim Abwählen erhalten.
- Wertet die Nachrichten-Arten des Faikout getrennt aus (Gerätestatus, Klimagerät-Status, regelmäßiger Bericht, Einstellungen, Fehler). Werte für Home Assistant, die unter gleichem Namen etwas anderes bedeuten (z. B. „temp“ = Raumtemperatur), werden nicht verwechselt.
- Erkennt den Faikout am Hostnamen und an seiner Geräte-ID.
- Fragt den Status jede Minute an, falls der Faikout ihn nicht von selbst schickt.
- Meldet, wenn 5 Minuten lang nichts mehr kommt.
- Einstellungen des Faikout (Meldeintervall, Live-Status, Home Assistant, LED, Regelwerte und Grenzen der Solltemperatur) und Neustart aus dem Formular.
- **Eigener Raumtemperatur-Fühler:** eine beliebige Temperatur-Variable aus Symcon (KNX, Homematic …) statt des Fühlers im Innengerät – der Faikout regelt dann mit diesem Wert.
- **Fensterkontakte:** Fenster offen → nach einer Wartezeit aus, alle Fenster zu → wieder an.
- **Absenkung:** ein Schalter senkt die Solltemperatur um einen einstellbaren Wert (beim Kühlen hebt er sie an) – z. B. nachts per Wochenplan.
- Lässt sich als Verbraucher im **Energie-Manager** von Symcon eintragen.

## 2. Voraussetzungen

- Symcon ab 8.0
- Ein Faikout/Faikin-Modul mit aktueller Firmware ([Projekt auf Codeberg](https://codeberg.org/RevK/ESP32-Faikout))
- Eine MQTT-Server-Instanz in Symcon (Splitter „MQTT Server“)

## 3. Einrichtung

1. **Faikout:** In der Weboberfläche des Faikout einen Hostnamen vergeben (z. B. `Wohnzimmer`). Als MQTT-Server die IP-Adresse von Symcon eintragen, Port 1883 (falls nicht geändert), dazu Benutzer und Passwort der MQTT-Server-Instanz in Symcon.
2. **Symcon:** Im Module Store **„Faikout 4 Daikin“** (früher „Faikin 4 Daikin“) installieren – oder in der Modulverwaltung die URL `https://github.com/peterchrisben/Faikout` hinzufügen.
3. Instanz **„Faikout Daikin“** anlegen. Als Gateway den MQTT-Server wählen.
4. Im Formular den **Hostnamen** des Faikout eintragen, „Änderungen übernehmen“.
5. Nach wenigen Sekunden erscheinen die Werte. Im Formular steht „Letzte Nachricht …“.

Pro Klimagerät eine Instanz.

**Wer „Faikin 4 Daikin“ schon hat**, aktualisiert einfach im Store – eine zweite Installation über GitHub daneben geht nicht (gleiche Modul-ID). Wer die Testversion (Build 1/2) über GitHub installiert hatte: Testinstanzen und die GitHub-Bibliothek löschen, dann über den Store aktualisieren.

### Einstellungen

| Einstellung | Bedeutung |
|---|---|
| Hostname des Faikout | Wie in der Weboberfläche des Faikout eingestellt. Die Geräte-ID lernt das Modul selbst. |
| Steuerung freigeben | Erst mit Haken lässt sich das Klimagerät aus Symcon schalten (Visualisierung, Ablaufpläne, Skripte). Ohne Haken sind alle Werte nur Anzeige. |
| Eigener Raumtemperatur-Fühler | Variable mit der Raumtemperatur und wie oft sie spätestens meldet, siehe [Abschnitt 5](#5-eigener-raumtemperatur-fühler). Leer = aus. |
| Fensterkontakte | Liste der Kontakte und Wartezeit, siehe [Abschnitt 6](#6-fensterkontakte). |
| Werte auswählen | Haken = Wert anzeigen. Gespeichert wird erst mit „Änderungen übernehmen“. Haken weg löscht die Variable samt Verknüpfungen – außer sie wird archiviert, dann bleibt sie. Wieder anhaken legt sie neu an (mit neuer ID und Position). |

### Meldungen

Im Panel „Meldungen“ lässt sich „Meldung, wenn der Faikout nicht erreichbar ist“ anhaken (Standard: aus). Dann schreibt das Modul **eine** Warnung ins Meldungsfenster von Symcon, wenn der Faikout offline geht, länger als 5 Minuten nichts sendet oder das Klimagerät ihm nicht antwortet – und eine weitere Meldung, sobald alles wieder erreichbar ist. Instanzstatus und die Variablen „Faikout verbunden“ / „Klimagerät erreichbar“ zeigen das unabhängig davon immer.

**Push-Nachrichten** (alle ab Werk aus):

1. Unter „Ziel“ eine Kachel-Visualisierung, ein WebFront oder eine Pushover-Instanz wählen, optional ein zweites Ziel. Bei einer Visualisierung geht die Nachricht an alle Geräte, die dort „Empfange Nachrichten“ angehakt haben. „Test-Push senden“ prüft das sofort, das Ergebnis steht daneben.
2. Die gewünschten Meldungen einschalten:

| Schalter | Wann |
|---|---|
| Nicht erreichbar | Faikout offline, länger als 5 Minuten keine Nachricht oder das Klimagerät antwortet nicht – einmal je Störung, keine Nachricht für „wieder da“ |
| Fehler des Klimageräts | Der Faikout meldet einen Fehler |
| Abgelehnte Änderung | Das Gerät übernimmt einen aus Symcon gesendeten Wert nicht |

3. Über „Text bearbeiten …“ lassen sich Titel und Text je Meldung anpassen. Platzhalter wie `{Name}` (Name der Instanz), `{Grund}`, `{Seit}`, `{Fehler}` und `{Meldung}` werden beim Senden ersetzt; die Vorschau zeigt das Ergebnis, „Test senden“ schickt genau diesen Text, „Standardtext“ setzt zurück. Titel höchstens 32, Text höchstens 256 Zeichen.

Die Ziele stehen in jeder Instanz – bei mehreren Klimageräten also je Gerät einstellen. Push und die Meldung im Meldungsfenster sind unabhängig voneinander.

### Einstellungen des Faikout

Unter „Einstellungen des Faikout“ im Formular (unten) lassen sich Meldeintervall, **Live-Status** und Meldungen für Home Assistant direkt im Faikout ändern; dazu der Knopf „Faikout neu starten“ (das Klimagerät läuft weiter). Tipp: Mit Live-Status kommen Änderungen sofort, ohne fragt das Modul jede Minute nach. Unter „Status jetzt anfordern“ zeigt das Formular, wie der Faikout eingestellt ist.

**Regelwerte und Grenzen** (ganze °C) – dieselben Werte wie in der Weboberfläche des Faikout:

| Feld | Einstellung im Faikout | Bedeutung |
|---|---|---|
| Heizen: over / Kühlen: over | `heat.over` / `cool.over` (Standard 6) | Um so viel stellt der Faikout das Gerät beim Aufheizen/Abkühlen über das Soll hinaus, damit es sicher läuft. |
| Heizen: back / Kühlen: back | `heat.back` / `cool.back` (Standard 6) | Um so viel nimmt er zurück, wenn der Raum das Soll erreicht hat. Größer = das Gerät fährt deutlicher herunter. |
| Solltemperatur min./max. | `t.min` / `t.max` (16/32) | Bereich der Solltemperatur – gilt auch für den Schieberegler in Symcon. |
| Heizen: Gerät höchstens / Kühlen: Gerät mindestens | `t.heatmax` / `t.coolmin` (32/16) | So hoch bzw. tief stellt der Faikout das Gerät beim Regeln höchstens. |

Die Felder sind erst bedienbar, wenn das Modul die Einstellungen gelesen hat: „Einstellungen neu laden“ drücken, darunter steht dann „Vom Faikout gelesen: …“. „Regelwerte senden“ schickt nur Werte, die sich geändert haben. Die Regelwerte nutzt der Faikout nur, wenn er selbst regelt – mit eigenem Raumfühler (Abschnitt 5) oder mit der Faikout-Automatik.

## 4. Werte

| Gruppe | Werte (Ident) |
|---|---|
| Betrieb | Eingeschaltet (`status_power`), Betriebsart (`status_mode`: 1 Heizen, 2 Kühlen, 3 Automatik, 4 Lüften, 5 Entfeuchten), Solltemperatur (`status_temp`), Lüfterstufe (`status_fan`: -1 Nacht, 0 Automatik, 1–5), Lamellen vertikal/horizontal (`status_swingv`, `status_swingh`), Eco (`status_econo`), Powerful (`status_powerful`), Komfort-Luftstrom (`status_comfort`), Leises Außengerät (`status_quiet`), Präsenzsensor (`status_sensor`), Streamer (`status_streamer`), LED (`status_led`), Leistungsbegrenzung (`status_demand`), Beim Einschalten Nachtmodus (`silentModeOnStart`, Option des Moduls, nur mit Freigabe), Heizbetrieb (`status_heat`), Klimagerät erreichbar (`status_online`), Externe Regelung (`status_control`, aus), Heizen/Kühlen gesperrt (`status_slave`, aus), Frostschutz (`status_antifreeze`) |
| Messwerte | Temperatur am Gerät (`status_home`, bei älteren Instanzen „Raumtemperatur“ – das ist der Fühler im Innengerät), Außen- (`status_outside`), Ansaug- (`status_inlet`), Kältemitteltemperatur (`status_liquid`), Luftfeuchtigkeit (`status_hum`), Lüfterdrehzahl (`status_fanrpm`), Kompressor-Frequenz (`status_comp`), Sollwert am Gerät (`status_unit_temp`, nur mit eigenem Raumfühler oder Absenkung) |
| Energie | aktuelle Leistung in W (`status_consumption`), Energiezähler Außengerät (`status_Wh` – bei Multisplit für alle Innengeräte gemeinsam, jedes Innengerät meldet ihn mit), Heizen (`status_Whheating`), Kühlen (`status_Whcooling`) – in kWh |
| Faikout-Automatik | freigegeben (`status_autoe`), automatisch ein/aus (`status_autop`), Solltemperatur (`status_autot`), Bereich ± (`status_autor`), Ein-/Ausschaltzeit (`status_autoon`, `status_autooff`, „–“ = keine), Referenztemperatur (`status_env`) |
| BLE-Sensor | Name (`status_autob`), Temperatur, Luftfeuchtigkeit, Batterie, Spannung (aus) |
| Gerät | Faikout verbunden (`state_up`), Modell, IP-Adresse, Firmware-Version, WLAN-Netz und -Signal (aus), LED am Faikout aus (`setting_dark`) |
| Fehler | Letzte Fehlermeldung (`error_description`), zuletzt abgelehnte Änderung (`error_failed_set`) |
| Raumfühler, Fenster und Absenkung | Fenster offen (`window_open`, nur mit Fensterkontakten), Absenkung (`setback`, nur wenn eingerichtet) |

„(aus)“ = standardmäßig nicht angehakt.

Im regelmäßigen Bericht des Faikout stehen Werte, die sich im Berichtszeitraum geändert haben, als Minimum/Mittel/Maximum – das Modul nimmt den Mittelwert. Schaltzustände, die sich im Zeitraum geändert haben, übernimmt es aus dem Bericht nicht, sondern aus der nächsten Statusmeldung.

### Betriebszustand

Meldet das Gerät die Kompressor-Frequenz, legt das Modul die Variable **Betriebszustand** (`status_state`) an. Sie sagt im Klartext, was das Gerät gerade tut:

| Anzeige | Bedeutung |
|---|---|
| Aus | Gerät ist ausgeschaltet |
| Wartet | eingeschaltet, aber der Kompressor oder der Lüfter dieses Innengeräts steht (Soll erreicht, Abtauen, Pause) |
| Heizt / Kühlt / Entfeuchtet | Kompressor läuft in dieser Betriebsart (bei „Automatik“ nach der Meldung des Geräts) |
| Lüftet | Betriebsart Lüften |

**Multisplit:** Die Kompressor-Frequenz gehört zum Außengerät und läuft auch für die anderen Innengeräte. Deshalb zählt ein Innengerät nur dann als „Heizt“/„Kühlt“, wenn auch sein eigener Lüfter dreht (sofern das Gerät die Lüfterdrehzahl meldet). Beim Kühlen lassen manche Geräte den Lüfter weiterlaufen, obwohl sie gerade nicht kühlen – dann steht dort trotzdem „Kühlt“.

Der Wert ist eine Zahl (0–5) und lässt sich archivieren – so sieht man im Verlauf z. B., wie oft das Gerät taktet. Wer ihn nicht braucht, wählt ihn unter „Werte auswählen“ ab.

### Steuern

Mit „Steuerung freigeben“ werden die Werte der Gruppe Betrieb und der Faikout-Automatik schaltbar: Schalter, Auswahl für Betriebsart und Lüfter, Schieberegler für Solltemperatur (16–32 °C, 0,5er-Schritte), Leistungsbegrenzung (30–100 %, 5er-Schritte) und Automatik-Bereich (0–5 K).

- Die Variable wird **nicht vorab** umgestellt. Sie zeigt den neuen Wert, sobald das Klimagerät ihn bestätigt (meist nach 1–2 Sekunden).
- Lehnt das Gerät ab oder kommt nach 20 Sekunden keine Bestätigung, steht das im Formular unter „Status jetzt anfordern“ und im Meldungsfenster, z. B. „Eco-Modus: nicht übernommen – Setting cannot be controlled“.
- Eine neue Betriebsart schaltet das Gerät nicht ein (anders als bei „Faikin 4 Daikin“). Zum Einschalten „Eingeschaltet“ setzen.
- Ist die Faikout-Automatik aktiv (freigegeben und Bereich > 0), wird mit der Solltemperatur auch die Automatik-Solltemperatur geändert – sonst würde die Automatik sie gleich wieder zurückstellen.
- Ein-/Ausschaltzeiten sind vorerst nur Anzeige.

Aus Skripten: `RequestAction($VariablenID, $Wert);` – z. B. `RequestAction(12345, 22.5);` für die Solltemperatur.

### Umstieg von „Faikin 4 Daikin“

Das Update kommt über den Store-Eintrag von „Faikin 4 Daikin“ (von Kris übergeben). Die Variablen bleiben mit ihren IDs erhalten, ebenso die Befehle `FAIKIN_…` und die Option „Beim Einschalten Nachtmodus“. Ersetzt werden nur:

- `status_auto0`/`status_auto1` (Zeitstempel) → `status_autooff`/`status_autoon` (Text „hh:mm“)
- `status_ipv4` (doppelt) → `state_ipv4`
- `info_version` → `state_version` (Firmware-Version), `info_up_to_date` entfällt

Die alten werden gelöscht – außer sie werden archiviert.

Übernommene Instanzen **bleiben schaltbar**, auch ohne Haken bei „Steuerung freigeben“, damit Ablaufpläne und Skripte weiterlaufen. Im Formular steht dann ein Hinweis mit dem Knopf „Freigabe zurücknehmen“.

## 5. Eigener Raumtemperatur-Fühler

Der Fühler im Innengerät sitzt meist oben unter der Decke und misst oft ein paar Grad mehr, als es im Raum ist. Mit einem eigenen Fühler regelt der Faikout mit der Temperatur, die man selbst für richtig hält.

**Einrichten:** Im Formular unter „Eigener Raumtemperatur-Fühler“ die Variable mit der Raumtemperatur wählen (Float oder Integer in °C – andere Typen lassen sich nicht auswählen, z. B. von KNX, Homematic oder einem Zigbee-Thermometer), „Änderungen übernehmen“. „Steuerung freigeben“ muss angehakt sein.

**Was passiert:**

- Das Modul schickt jede Minute (und sofort, wenn sich der Wert ändert) die Raum- und die Solltemperatur an den Faikout (`command/<host>/control`).
- Der Faikout stellt daraufhin den Sollwert des Klimageräts selbst nach – z. B. 24 °C am Gerät, damit es im Raum 22 °C werden. Das ist die eingebaute Regelung der Faikout-Firmware.
- **„Solltemperatur“ gilt jetzt für den Raum**, gemessen mit deinem Fühler. Sie springt nicht mit, wenn der Faikout am Gerät nachstellt. Den Wert am Gerät zeigt die zusätzliche Variable **„Sollwert am Gerät“**. Beim ersten Einschalten startet die Solltemperatur beim bisherigen Sollwert des Geräts (ohne Meldung vom Gerät bei 21 °C).
- „Referenztemperatur“ (`status_env`) zeigt, welche Temperatur der Faikout gerade verwendet – daran sieht man, dass der eigene Fühler ankommt.
- **Heizen/Kühlen wird nicht automatisch gewechselt:** Mit einem externen Fühler würde der Faikout sonst selbst zwischen Heizen und Kühlen wechseln – liegt der Raum über dem Soll, schaltet er aufs Kühlen. Das arbeitet z. B. gegen einen Kachelofen, und bei Multisplit schaltet ein Innengerät ab, wenn es eine andere Betriebsart als die übrigen hat. Das Modul schaltet deshalb beim Einrichten des Raumfühlers die Faikout-Einstellung `lockmode` ein (Meldung im Meldungsfenster). Zurückstellen lässt sich das unter „Einstellungen des Faikout“ → „Heizen/Kühlen nicht autom. wechseln“.
- Ist die **Faikout-Automatik** aktiv (freigegeben und Bereich > 0), regelt der Faikout auf deren Solltemperatur. Dann folgt „Solltemperatur“ der Automatik-Solltemperatur, und eine Änderung stellt beide um.

**Wenn der Fühler ausfällt:** Unter „Fühler meldet spätestens alle (Min.)“ (Standard 150) steht, wie oft der Fühler spätestens einen Wert liefert. Kommt in dieser Zeit kein neuer Wert – oder ein unplausibler außerhalb −20…50 °C –, regelt das Klimagerät **sofort wieder mit seinem eigenen Fühler**, und zwar auf die Solltemperatur. Im Meldungsfenster steht dann eine Warnung, im Formular der Grund. Meldet der Fühler wieder, regelt der Faikout wieder mit ihm. Batteriefühler wie der Shelly H&T Gen3 melden bei gleichbleibender Temperatur nur alle 2 Stunden – daher der Standard von 150 Minuten. Fühler, die nur bei Änderung senden (z. B. manche KNX-Geräte), sollten zusätzlich zyklisch senden, sonst die Zeit entsprechend lang einstellen. Wird der Fühler im Formular entfernt, übernimmt das Klimagerät nach spätestens 10 Minuten wieder selbst.

**Feinabstimmung:**

- **Der Fühler muss die Raumtemperatur treffen.** Der Faikout regelt mit genau dem Wert, den der Fühler liefert. Ein Fühler an einer kalten Außenwand misst weniger als die Luft im Raum – dann heizt das Gerät, bis der Fühler das Soll meldet. Lieber einen Fühler an einer Innenwand oder frei im Raum nehmen.
- **Das Gerät läuft kräftig an:** Liegt der Raum unter dem Soll, stellt der Faikout den Sollwert am Gerät absichtlich höher (Soll + Unterschied Gerätefühler ↔ eigener Fühler + `heat.over`, Standard 6 °C), damit sicher geheizt wird; ist das Soll erreicht, nimmt er ihn um `heat.back` zurück. Beim Kühlen entsprechend `cool.over`/`cool.back`. Ist das zu kräftig, „Heizen: over“ unter „Einstellungen des Faikout“ kleiner stellen, z. B. 2. Fährt das Gerät nach Erreichen des Solls zu zögerlich herunter, „Heizen: back“ größer stellen, z. B. 3. **Taktet das Gerät** (Lüfter hoch, kurz darauf aus, wieder an), springt der Sollwert am Gerät zwischen „Soll + over“ und „Soll − back“ hin und her – mit den Standardwerten 6/6 sind das 12 Grad. Dann „over“ und „back“ beide kleiner stellen, z. B. 2 und 2: Das Gerät bekommt kleinere Sprünge und kann mit wenig Leistung durchlaufen. Am besten einen Wert nach dem anderen ändern und jeweils eine Weile beobachten. Wie schnell das Gerät dann tatsächlich die Leistung zurücknimmt, entscheidet es selbst – ein Inverter fährt schrittweise herunter.
- **„Letzte abgelehnte Änderung“ zeigt z. B. `temp=32.0`:** Der Faikout wollte einen Sollwert schicken, den das Gerät nicht annimmt (viele Geräte heizen höchstens bis 30 °C). „Heizen: Gerät höchstens“ (`t.heatmax`) auf den Höchstwert der Fernbedienung beim Heizen stellen (beim Kühlen „Kühlen: Gerät mindestens“, `t.coolmin`).
- **Fernbedienung:** Solange der Raumfühler aktiv ist, stellt der Faikout den Sollwert am Gerät laufend selbst – eine Temperatur von der Fernbedienung wird nach kurzer Zeit überschrieben. Temperatur also über „Solltemperatur“ in Symcon einstellen. Ausschalten per Fernbedienung geht normal; bei ausgeschaltetem Gerät regelt der Faikout nicht.
- **Nachtabsenkung:** mit dem Schalter „Absenkung“ (siehe [Abschnitt 7](#7-absenkung)), z. B. per Wochenplan geschaltet.
- **Grenzen der Solltemperatur:** Die Solltemperatur lässt sich nur im Bereich `t.min`–`t.max` des Faikout einstellen (Standard 16–32 °C). Den hochgesetzten Wert beim Regeln begrenzt der Faikout beim Heizen aber mit `t.heatmax` – nicht mit `t.max`.

## 6. Fensterkontakte

Im Formular unter „Fensterkontakte“ einen oder mehrere Kontakte eintragen (zwei Listen, siehe unten) und die Wartezeit einstellen (Standard 60 Sekunden). „Steuerung freigeben“ muss angehakt sein.

- **Ein Fenster geht auf:** Nach der Wartezeit schaltet das Modul das Klimagerät aus – wenn es läuft. Wird das Fenster vorher geschlossen, passiert nichts.
- **„Bei offenem Fenster“ → „Nur herunterregeln“:** Statt auszuschalten bleibt das Gerät an (die Klappen bleiben offen), seine Solltemperatur geht beim Heizen auf das Minimum, beim Kühlen auf das Maximum (`t.min`/`t.max` des Faikout, sonst 16/32 °C). Sind alle Fenster zu, gilt wieder die Solltemperatur. Die Solltemperatur selbst bleibt dabei stehen; den Wert am Gerät zeigt „Sollwert am Gerät“.
- **„Bei offenem Fenster“ → „Auf Lüften umschalten“:** Das Gerät läuft als Lüfter weiter, ohne zu heizen oder zu kühlen – die Klappen bleiben offen und fahren nicht bei jedem Lüften zu und wieder auf. Sind alle Fenster zu, stellt das Modul die vorherige Betriebsart wieder ein. Wer in der Zwischenzeit von Hand eine andere Betriebsart wählt, behält sie. War das Gerät aus oder schon auf Lüften, passiert nichts. Mit eigenem Raumfühler pausiert die Regelung so lange.
- **„Bei offenem Fenster“ → „Kühlen: Lüften, Heizen: herunterregeln“:** Für Multisplit-Anlagen. Dort kann kein Innengerät lüften, solange ein anderes am selben Außengerät heizt. Beim Kühlen (und Trocknen) schaltet das Modul deshalb auf Lüften, beim Heizen regelt es nur herunter – die Klappen bleiben in beiden Fällen offen.
- **Alle Fenster wieder zu:** Das Klimagerät geht wieder an, aber nur, wenn das Modul es ausgeschaltet hat. Betriebsart und Temperatur behält das Gerät selbst.
- **Bei offenem Fenster von Hand eingeschaltet:** Das Modul lässt es an, bis alle Fenster einmal zu waren.
- **Ja/Nein-Kontakte** (Boolean, z. B. KNX): in die erste Liste. `true` = offen; meldet ein Kontakt `true` = zu, „Umgekehrt“ anhaken. Hat ein Fenster bei KNX zwei Kontakte („offen“ und „gekippt“): Soll gekippt mit abschalten, beide eintragen, sonst nur „offen“.
- **Kontakte mit mehreren Zuständen** (Zahl oder Text, z. B. Homematic-Drehgriff): in die zweite Liste. Unter „Offen bei Wert“ die Werte eintragen, die „offen“ bedeuten, mit Komma getrennt:

  | Kontakt | Offen bei Wert |
  |---|---|
  | 0 zu / 1 gekippt / 2 offen, gekippt soll mit abschalten | *(leer)* oder `1,2` |
  | 0 zu / 1 gekippt / 2 offen, nur ganz offen schaltet ab | `2` |
  | 1 zu / 2 gekippt / 3 offen | `3` bzw. `2,3` |
  | Text „Offen“/„Gekippt“/„Geschlossen“ | `offen` bzw. `offen,gekippt` |

  Leer = jede Zahl über 0 (bzw. ein Text wie „offen“/„gekippt“) gilt als offen.
- Die Variable „Fenster offen“ zeigt den Zustand aller Kontakte zusammen.

## 7. Absenkung

Im Formular unter „Absenkung“ eintragen, um wie viel Grad abgesenkt werden soll (z. B. 2). Dann gibt es unter der Instanz den Schalter **„Absenkung“**. „Steuerung freigeben“ muss angehakt sein.

- **Absenkung an:** Das Klimagerät regelt auf Solltemperatur minus Absenkung – beim Kühlen (und Trocknen) plus Absenkung. Wechselt die Betriebsart, geht die Absenkung mit.
- **Absenkung aus:** Es gilt wieder die normale Solltemperatur.
- Die **„Solltemperatur“ selbst bleibt stehen** – sie ist die normale Temperatur, auf die nach der Absenkung zurückgekehrt wird. Den Wert, der gerade am Gerät eingestellt ist, zeigt „Sollwert am Gerät“. Ändert jemand die Temperatur per Fernbedienung, übernimmt das Modul das als neue Solltemperatur (bei aktiver Absenkung entsprechend zurückgerechnet).
- Mit eigenem Raumfühler wirkt die Absenkung auf die Raumtemperatur, die der Faikout hält.
- Schalten lässt sich der Schalter z. B. mit einem **Wochenplan** in Symcon (abends an, morgens aus) oder über die Anwesenheit. 0 = keine Absenkung, der Schalter verschwindet dann.

## 8. Energie-Manager von Symcon

Das Klimagerät lässt sich im Energie-Manager von Symcon als Verbraucher eintragen – ohne Zusatz im Modul:

1. Im Modul „Steuerung freigeben“ anhaken.
2. Im Energie-Manager einen Verbraucher anlegen: **Schaltvariable** = „Eingeschaltet“ (`status_power`) der Klima-Instanz, **maximaler Verbrauch** = Nennleistung des Geräts in W (Datenblatt bzw. Typenschild), **aktueller Verbrauch** = „Aktuelle Leistung“ (`status_consumption`).
3. Der Energie-Manager schaltet das Klimagerät dann bei Überschuss ein und aus.

Bei Multisplit gilt die Leistung pro Innengerät, das Außengerät ist für alle gemeinsam.

## 9. PHP-Befehle

```php
FAIKIN_RequestStatus(int $InstanzID): bool;               // Status und Einstellungen beim Faikout anfordern
FAIKIN_ReloadSettings(int $InstanzID);                    // nur die Einstellungen anfordern
FAIKIN_SetFaikinLed(int $InstanzID, bool $Dunkel);        // true = LED am Faikout aus (wie bei Kris)
FAIKIN_SetSilentModeOnStart(int $InstanzID, bool $An);    // Option: beim Einschalten Lüfter auf Nacht
FAIKIN_RestartDevice(int $InstanzID);                     // Faikout neu starten
FAIKIN_SelectAllValues(int $InstanzID, bool $Show);       // im offenen Formular alle Werte an-/abhaken
```

## 10. Fehlersuche

- **Ganz unten im Formular** steht die installierte Version, z. B. „Faikout 4 Daikin 2.1 (Build 16)“ – so sieht man, ob ein Update angekommen ist. Nach einem Update offene Formulare schließen und neu öffnen.
- **„Noch keine Nachricht“:** MQTT-Einstellungen im Faikout prüfen (Server = IP von Symcon, Benutzer/Passwort der MQTT-Server-Instanz). In der Weboberfläche des Faikout muss MQTT verbunden sein.
- **Debug:** Im Debug-Fenster der Instanz steht jede Nachricht mit Topic und Inhalt. Bei Problemen bitte einen Ausschnitt davon schicken.
- **Präsenzsensor („Intelligent Eye“) schaltet die LED des Innengeräts aus:** Das liegt an der Daikin-Schnittstelle, nicht am Modul. Präsenzsensor und LED stehen im Befehl an das Gerät an derselben Stelle; Geräte ohne Präsenzsensor lesen sie als LED-Helligkeit. Hat das Gerät keinen Präsenzsensor: in der Weboberfläche des Faikout den Sensor abschalten (Einstellung `nosensor`) und im Modul den Wert „Präsenzsensor“ abwählen.
- **Eigener Raumfühler:** Unter „Eigener Raumtemperatur-Fühler“ steht im Formular, wann zuletzt gesendet wurde oder warum nicht. Welcher Wert ist was: „Temperatur am Gerät“ (bei älteren Instanzen „Raumtemperatur“) = Fühler im Innengerät, „Referenztemperatur“ = dein Raumfühler, wie ihn der Faikout verwendet, „Sollwert am Gerät“ = was der Faikout dem Gerät gerade vorgibt.
- **Einstellungen des Faikout kommen nicht an** (Regelwerte gesperrt, Grenzen t.min/t.max greifen nicht): „Einstellungen neu laden“ drücken und im Debug nach Zeilen mit „setting“ schauen. Der Faikout antwortet meist unter seiner Geräte-ID (`setting/<Geräte-ID>`) und schickt nur Werte, die vom Standard abweichen – fehlende Werte stehen auf Standard. Ausgewertet werden auch `setting/<host>` und `info/<host>/setting`.
- **Regelwerte nach einem Update auf Build 11 prüfen:** Der Faikout nimmt eine Gruppe von Einstellungen (alle `t.…`, alle `heat.…`, alle `cool.…`, alle `ha.…`) nur als Ganzes an – was in der Gruppe fehlt, setzt er auf Standard. Build 9 schickte nur den geänderten Wert (t.max geändert → t.heatmax wieder 32), Build 10 einzeln, was der Faikout offenbar nicht übernommen hat. Ab Build 11 schickt das Modul immer die ganze Gruppe: geänderte Werte plus die gelesenen bzw. Standardwerte. Wer mit Build 9 oder 10 Regelwerte gesendet hat: „Einstellungen neu laden“ und alle Werte kontrollieren.
- **„Meldungen für Home Assistant“ grau:** Der Schalter gehört zur Gruppe `ha.…` und lässt sich erst ändern, wenn die Einstellungen gelesen sind („Einstellungen neu laden“).

## 11. Lizenz und Markenhinweis

Lizenz: [CC BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/) – Peter Chrisben.

Daikin, Faikout und Faikin sind Marken ihres jeweiligen Inhabers. Faikout 4 Daikin ist ein privates Projekt und steht in keiner Verbindung zu den Herstellern.
