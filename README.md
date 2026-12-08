# IServ Elternstatus

Zeigt Lehrkräften, welche Eltern ihrer Klasse ihr IServ-Elternkonto schon registriert haben.
Im IServ sehen das sonst nur Admins; bisher gingen solche Listen auf Nachfrage per Mail raus.

![Ansicht mit Beispieldaten](docs/screenshot.png)

- Klassenauswahl per Dropdown, die eigene Klasse (Gruppenbesitzer:in) ist vorausgewählt
- pro Kind ein Badge `registriert / Eltern` (z. B. `1 / 2`), darunter jedes Elternteil mit Status:
  registriert, Code offen, Code abgelaufen, kein Code
- Sortierung „wer muss nachfassen“ zuerst, Fortschrittsbalken für die Klasse
- im Stil des IServ (Farben, Schrift, Dark Mode), funktioniert eingebettet und in der IServ-App

Der Registrierungscode selbst wird **nie** angezeigt: ein offener Code ist ein gültiger Zugang.

## Wie es funktioniert

- Läuft direkt auf dem IServ: `php -S 127.0.0.1:8710` als systemd-Dienst, davor ein eigener
  nginx-vhost (wie andere Zusatzdienste). Es wird nichts installiert, kein IServ-Paket verändert.
- Anmeldung per IServ-OAuth (vertrauenswürdiger Client, im IServ eingeloggt = keine Abfrage).
- Liest die IServ-Datenbank nur lesend (`default_transaction_read_only`).
- „Registriert“ heißt: ein Code wurde eingelöst **oder** das Konto hat sich schon angemeldet
  (Admins können Passwörter auch ohne Code setzen).

Getestet mit IServ (Debian 12, PHP 8.5, PostgreSQL 15), Stand Dezember 2026.

## Installation als Paket (Verwaltung > Pakete)

Einmalig als root die Paketquelle eintragen:

    curl -fsSL https://apt.campus-rissen.de/key.asc | gpg --dearmor -o /usr/share/keyrings/campus-rissen.gpg
    echo "deb [signed-by=/usr/share/keyrings/campus-rissen.gpg] https://apt.campus-rissen.de stable main" \
      > /etc/apt/sources.list.d/campus-rissen.list
    apt-get update

Danach erscheint **Elternstatus** in der IServ-Paketverwaltung und lässt sich dort installieren.
Das anschließende iservchk legt alles an: DB-Rolle `elternstatus` (nur die benötigten Spalten,
Anmeldung per Peer ohne Passwort), OAuth-Client, nginx-Location `https://<iserv>/elternstatus/` und
den Dienst `iserv-elternstatus` sowie einmalig den Navigationseintrag „Elternaccounts“ (eingebettet,
zunächst nur für Admins sichtbar). Freigeben entweder unter Verwaltung > Navigation oder über die
Einstellung „Navigationseintrag sichtbar für“ (Gruppenkonto oder Name, z. B. `st-kollegium`): ist sie
gesetzt, überträgt iservchk die Liste bei jedem Lauf und überschreibt Änderungen in der Navigation.
Passt kein Name auf eine Gruppe, bleibt die Sichtbarkeit unverändert. Einstellungen: Verwaltung > Einstellungen > Modul: Elternstatus,
danach `iservchk`.

Neue Version: in `debian/changelog` eintragen, Tag `v<Version>` pushen. `.github/workflows/release.yml`
baut die `.deb` und hängt sie an das Release; [Stadtteilschule-Rissen/apt](https://github.com/Stadtteilschule-Rissen/apt)
veröffentlicht sie innerhalb einer Stunde in der Paketquelle.

## Manuelle Installation

### 1. Lesende Datenbankrolle

Die Seite braucht eine PostgreSQL-Rolle mit Leserechten auf die Datenbank `iserv`, z. B.
`iserv_readonly` (`pg_read_all_data`) und eine pg_hba-Regel für `127.0.0.1`. pg_hba wird von
iservchk erzeugt: eigene Zeilen in `/etc/iserv/iconf/etc_postgresql_all_pg_hba.conf` eintragen,
dann `iconf repair /etc/postgresql/15/main/pg_hba.conf` und `systemctl reload postgresql`.

**Achtung:** keine weiteren Rollenattribute setzen (`CONNECTION LIMIT`, `ALTER ROLE … SET`).
Das nächtliche `chkdb` kann sie nicht lesen und überspringt dann Schema-Updates.

### 2. OAuth-Client (IServ-Verwaltung)

- Name z. B. `Elternstatus`, Typ **vertraulich**, **vertrauenswürdig**
- Weiterleitungs-URI: `https://eltern.<eure-domain>/callback`
- Scopes: `openid`, `profile`; Grant-Type: `authorization_code`
- erlaubte Rollen: die Rollen der Lehrkräfte

Client-ID und Secret notieren.

### 3. Dateien auf den IServ (als root)

In `eltern.conf` und `eltern.service` die Domain anpassen, dann:

    scp index.php lib.php eltern.service eltern.conf config.example.php iserv:/tmp/

Auf dem IServ:

    install -d -m 0755 /opt/eltern && install -m 0644 /tmp/index.php /tmp/lib.php /opt/eltern/
    ln -sfn /usr/share/iserv/css/assets/fonts /opt/eltern/fonts      # IServ-Schrift
    install -d -m 0700 /etc/eltern && install -m 0600 /tmp/config.example.php /etc/eltern/config.php
    nano /etc/eltern/config.php
    install -m 0644 /tmp/eltern.service /etc/systemd/system/
    install -m 0644 /tmp/eltern.conf /etc/nginx/sites-available/
    ln -s /etc/nginx/sites-available/eltern.conf /etc/nginx/sites-enabled/eltern.conf
    systemctl daemon-reload && systemctl enable --now eltern
    nginx -t && systemctl reload nginx

Der vhost nutzt das IServ-Zertifikat. Es muss die Subdomain abdecken (z. B. Wildcard), und die
Subdomain muss im DNS auf den IServ zeigen.

Test: `curl -sI https://eltern.<eure-domain>` antwortet mit `302` auf `/iserv/auth/auth`.
Logs: `journalctl -u eltern` und `/var/log/nginx/eltern.error.log`.

### 4. Navigationseintrag (IServ-Verwaltung)

Eigener Menüeintrag mit der URL `https://eltern.<eure-domain>`, Ziel **Eingebettet**,
sichtbar für die Lehrkräfte. Der Eintrag erscheint dann auch in der IServ-App.

## Konfiguration

Alles Schulspezifische steht in `/etc/eltern/config.php` (siehe `config.example.php`):

| Schlüssel | Bedeutung |
|---|---|
| `class_regex` | welche Gruppen Klassen sind, z. B. `^[0-9]+[a-z]$` oder `^(st\|gy)-[0-9]+[a-z]$` |
| `class_groups` | optional: Dropdown nach Präfix gruppieren, z. B. `['st-' => 'Stadtteilschule']` |
| `student_roles` | Rollen der Schüler:innen (je nach Mandant z. B. auch `gy-Schüler`) |
| `allowed_roles` | wer die Seite sehen darf |

Klassen ohne ein einziges verknüpftes Elternkonto werden ausgeblendet.

Nach einer Änderung an der Konfiguration: `systemctl restart eltern`.
Code-Updates (`index.php`, `lib.php` nach `/opt/eltern/`) brauchen keinen Neustart.

## Tests

    cat lib.php test.php | sed '0,/^require/{/^require/d}' | sed '1!{/^<?php/d;/^declare/d}' \
      | ssh iserv php -d zend.assertions=1 -d assert.exception=1      # gibt "ok" aus

## Datenschutz

Lehrkräfte sehen pro Kind die Namen der verknüpften Eltern und deren Registrierungsstatus.
Klärt den Umfang vorher mit eurer bzw. eurem Datenschutzbeauftragten.

## Lizenz

MIT
