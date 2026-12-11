# Changelog

## 5.1 – Build 32
- Basis: Build 30 (unveränderte Push-Funktion).
- Quellcode, Lizenz und freiwillige Unterstützung in allen drei Instanzformularen und README ergänzt.

## 5.1 – Build 30
- Feuchtesensoren auf 48 Stunden ohne Aktualisierung überwachen; native Push-Nachricht pro Ausfall.
- Push-Test im Master.

## 5.1 – Build 29
- Ventil- und Kreisaktorstatus alle zwei Sekunden aus den gemeldeten Schaltvariablen aktualisieren, unabhängig von der Schaltüberwachung.
- Ablaufstatus und Aktorrückmeldung getrennt halten.

## 5.1 – Build 28
- Manuellen Einzelkreislauf separat überwachen und bei AUS mit Ventilnachlauf abschließen.
- Zeitsteuerung und Automatik unverändert.

## 5.1 – Build 27
- Kreisaufträge persistent speichern; AUS auch bei fehlender Laufzuordnung eines aktiven Kreises abarbeiten.
- Fehler beim Pumpenstopp dürfen den Kreisstopp nicht verhindern.

## 5.1 – Build 26
- Konfigurationsbuttons für manuelle Kreissteuerung verwenden dieselbe zeitversetzte Start-/Stopplogik wie das WebFront.
- Zonenaufrufe über generierte Schnittstellen übergeben sämtliche erforderlichen Parameter explizit.

## 5.1 – Build 25
- Einzelkreis-Ein/Aus zeitversetzt in der Zone abarbeiten, um synchrone Rückrufe zu vermeiden.
- AUS beendet manuelle Bewässerung vorzeitig und verwirft ausstehende Starts; laufende automatische Kreise können ebenfalls vorzeitig beendet werden.

## 5.1 – Build 24
- Manueller Einzelkreis endet automatisch nach der eingestellten Beregnungsdauer.
- Pumpe und Kreis werden abgeschaltet, Ventilnachlauf bleibt wirksam.
- Vorzeitiges manuelles Ausschalten bleibt möglich.

## 5.1 – Build 23
- Manueller Einzelkreisstart über die Zone mit ausgewähltem Zonenventil und Ventilvorlauf.
- Manueller Stopp beendet Pumpe und Kreis und berücksichtigt positiven Ventilnachlauf.
- Manuelle Laufzeit bleibt bis zum Ausschalten unbegrenzt.
