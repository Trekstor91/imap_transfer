# Mail-Transfer

Webbasiertes Tool zum Übertragen von E-Mails samt Ordnerstruktur von einem IMAP-Postfach in ein anderes,
live mit Fortschrittsanzeige im Browser oder im Hintergrund per Cronjob mit E-Mail-Benachrichtigung.
Läuft auf normalem Shared Hosting (PHP + MySQL), ohne Composer und ohne die PHP-Erweiterung `imap`.

![Transfer anlegen](docs/screenshot-transfer.png)

## Funktionen

- **Von → Nach:** Anbieter auswählen (Gmail, Outlook.com/Hotmail, Yahoo, GMX, WEB.DE, T-Online, iCloud, AOL,
  freenet, IONOS, Strato) oder eigenen IMAP-Server angeben. Der Anbieter wird anhand der E-Mail-Domain vorgeschlagen.
- **Prüfen-Button** je Seite: testet Verbindung und Anmeldung.
- **Ordnerauswahl** als Baum mit Mailanzahl. Spezialordner (Gesendet, Entwürfe, Papierkorb, Spam, Archiv) werden
  per IMAP SPECIAL-USE bzw. bekannten Namen erkannt und automatisch zugeordnet (z. B. „Gesendete Objekte“ → „Sent“).
  Jeder Zielname ist anpassbar. Virtuelle Gmail-Ordner („Alle Nachrichten“, „Markiert“, „Wichtig“) sind vorab abgewählt.
- **Live-Ausführung** mit %-Anzeige, Restzeit, Ordnerstatus und Protokoll. Jederzeit „In den Hintergrund verschieben“.
  Wird das Fenster geschlossen, übernimmt nach 15 Minuten automatisch der Hintergrund.
- **Hintergrund-Ausführung** über einen Cronjob (alle 5 Minuten) mit Benachrichtigung per E-Mail (Empfänger pro Job frei wählbar).
- **Duplikate werden übersprungen** (Message-ID, ersatzweise Datum + Größe + Kopfzeilen-Fingerabdruck).
  Abbrüche sind unkritisch: der Job setzt an der letzten Nachricht fort.
- Flags (gelesen, beantwortet, markiert, Entwurf) und das Empfangsdatum bleiben erhalten.
- **OAuth2** für Google und Microsoft (XOAUTH2), alternativ Passwort / App-Passwort.
- **Benutzerverwaltung** ohne öffentliche Registrierung, alle Benutzer sind Administratoren.
- **Konfiguration in der Datenbank** über die Oberfläche: SMTP, OAuth, Anbieterliste, Limits.
- **Sicherheit:** Zugangsdaten werden AES-256-GCM-verschlüsselt gespeichert (Schlüssel in `config/config.php`,
  nicht in der DB) und nach Abschluss, Fehler oder Abbruch eines Jobs gelöscht. Dazu CSRF-Schutz, Login-Sperre nach
  10 Fehlversuchen in 15 Minuten und TLS-Zertifikatsprüfung.

## Voraussetzungen

- PHP 8.1 oder neuer mit `pdo_mysql`, `openssl`, `mbstring` (bei den meisten Hostern Standard)
- MySQL 5.7+ oder MariaDB 10.3+
- Möglichkeit für einen Cronjob (CLI oder URL-Aufruf) für Hintergrund-Jobs
- Ausgehende Verbindungen zu IMAP-Servern (Port 993/143) dürfen vom Hoster nicht blockiert sein

## Installation

1. Alle Dateien per FTP in ein Verzeichnis des Webspace hochladen (z. B. `/mailtransfer/`).
2. Leere MySQL-Datenbank beim Hoster anlegen.
3. Die URL im Browser aufrufen. Der Installer prüft die Voraussetzungen, legt die Tabellen und den ersten
   Administrator an und schreibt `config/config.php`. Danach ist der Installer gesperrt.
   (Kann `config/` nicht beschrieben werden, zeigt der Installer den Inhalt zum manuellen Hochladen an.)
4. Unter **Einstellungen**:
   - SMTP-Konto für Benachrichtigungen eintragen und „Testmail“ senden
   - optional OAuth für Google/Microsoft einrichten (siehe unten)
   - den angezeigten **Cronjob** beim Hoster einrichten (alle 5 Minuten):
     - CLI: `php /pfad/zu/cron.php`
     - oder URL: `https://ihre-domain/mailtransfer/cron.php?token=…`

**Schutz interner Verzeichnisse:** Die mitgelieferten `.htaccess`-Dateien sperren `src/`, `config/` und `storage/`
für Apache. Bei **nginx** bitte entsprechend konfigurieren, z. B.:
```nginx
location ~ ^/mailtransfer/(src|config|storage)/ { deny all; }
```

**Wichtig:** `config/config.php` enthält den Schlüssel `app_key`. Ohne ihn sind gespeicherte Secrets
(SMTP-Passwort, OAuth-Secrets, Zugangsdaten laufender Jobs) nicht mehr lesbar. Datei sichern, nicht ändern.

## Release und automatischer FTP-Upload (GitHub Actions)

**Release erstellen:** Auf GitHub unter **Actions → Release → Run workflow** die Version (z. B. `1.0.1`)
eingeben. Der Workflow
1. prüft die PHP-Syntax,
2. baut das Paket (Versionsnummer wird in `src/bootstrap.php` eingetragen),
3. legt Tag `v<version>` und das Release mit `mail-transfer-<version>.zip` an,
4. lädt die Dateien per FTP hoch, sofern die Secrets eingerichtet sind (abschaltbar über die Option „deploy“).

Alternativ startet der Workflow auch beim Pushen eines Tags `v*`.
Ein erneuter Upload ohne neues Release geht über **Actions → Deploy (FTP) → Run workflow**.

**FTP-Secrets** unter **Settings → Secrets and variables → Actions → New repository secret** anlegen:

| Secret | Pflicht | Beispiel |
|---|---|---|
| `FTP_HOST` | ja | `ftp.example.com` |
| `FTP_USER` | ja | `web123` |
| `FTP_PASSWORD` | ja | – |
| `FTP_DIR` | ja | `/htdocs/mailtransfer/` |
| `FTP_PROTOCOL` | nein | `ftps` (Standard), `ftp` oder `sftp` |
| `FTP_PORT` | nein | Standard 21 bzw. 22 bei SFTP |
| `FTP_VERIFY_CERT` | nein | `no` schaltet bei FTPS die Prüfung des TLS-Zertifikats ab (Standard `yes`). Hilft, wenn das Zertifikat des Hosters nicht auf `FTP_HOST` ausgestellt ist; die Verbindung bleibt verschlüsselt, ist aber nicht gegen Man-in-the-Middle geschützt. Als Secret oder Variable möglich. |

Fehlen die Pflicht-Secrets, wird der Upload mit einer Warnung übersprungen. Beim Upload wird nichts auf dem
Server gelöscht: `config/config.php` und `storage/` bleiben unangetastet. Nach dem ersten Upload einmal die URL
aufrufen und den Installer durchlaufen.

## OAuth einrichten (optional)

Die Weiterleitungs-URI wird unter **Einstellungen** angezeigt (`…/index.php?r=oauth/callback`).

**Google (Gmail)**
1. In der Google Cloud Console ein Projekt anlegen, OAuth-Zustimmungsbildschirm konfigurieren.
2. Den Scope `https://mail.google.com/` hinzufügen. Google führt ihn als „eingeschränkten“ Scope; für die
   öffentliche Nutzung durch beliebige Konten verlangt Google eine Verifizierung. Im Testmodus funktionieren
   nur eingetragene Testnutzer.
3. OAuth-Client vom Typ „Webanwendung“ mit der Weiterleitungs-URI anlegen und Client-ID/-Secret eintragen.
4. Alternative ohne OAuth: App-Passwort (erfordert 2-Faktor-Anmeldung im Google-Konto).

**Microsoft (Outlook.com / Hotmail / Microsoft 365)**
1. In Microsoft Entra eine App-Registrierung (Plattform „Web“) mit der Umleitungs-URI anlegen.
2. Unterstützte Kontotypen: „Konten in allen Organisationsverzeichnissen und persönliche Microsoft-Konten“.
3. Delegierte Berechtigung `IMAP.AccessAsUser.All` (Office 365 Exchange Online) hinzufügen, Client-Secret erzeugen.
4. Client-ID/-Secret eintragen, Tenant `common` belassen.
5. Bei privaten Konten muss IMAP in Outlook.com unter Einstellungen > E-Mail > Weiterleitung und IMAP aktiviert sein.

Hinweis: In der Microsoft-Community gibt es widersprüchliche Berichte, welcher Scope bei **privaten** Konten
funktioniert (`https://outlook.office.com/IMAP.AccessAsUser.All` laut Dokumentation, teils wird
`https://graph.microsoft.com/IMAP.AccessAsUser.All` berichtet). Der Scope ist deshalb in den Einstellungen änderbar.
Die OAuth-Anmeldung konnte ohne echte App-Registrierung nicht end-to-end getestet werden.

## Ablauf eines Jobs (technisch)

1. Beim ersten Schritt werden die Nachrichten je Ordner gezählt (`STATUS`).
2. Pro Ordner: Zielordner anlegen (inkl. übergeordneter Ordner, Namespace-Präfix und Trennzeichen des Ziels
   werden berücksichtigt), vorhandene Nachrichten im Ziel für die Duplikatprüfung einlesen.
3. Nachrichten in UID-Reihenfolge kopieren (`UID FETCH BODY.PEEK[]` → `APPEND` mit Flags und Datum).
   Große Nachrichten werden über temporäre Streams verarbeitet, nicht komplett im RAM.
4. Fortschritt wird nach jeder Nachricht gespeichert. Ein Sperrmechanismus verhindert, dass Live-Browser
   und Cronjob gleichzeitig am selben Job arbeiten.
5. Bei Verbindungsfehlern wird mit wachsender Pause wiederholt; nach 5 Fehlversuchen gilt der Job als fehlgeschlagen.
6. Abschluss: Zugangsdaten löschen, Benachrichtigung senden.

## Quellen der Anbieter-Serverdaten (Stand Dezember 2026)

| Anbieter | IMAP-Server | Quelle |
|---|---|---|
| Gmail | imap.gmail.com:993 | [developers.google.com/gmail/imap](https://developers.google.com/workspace/gmail/imap/imap-smtp) |
| Outlook.com | outlook.office365.com:993 (OAuth2) | [support.microsoft.com](https://support.microsoft.com/en-us/office/pop-and-imap-settings-for-outlook-com-8361e398-8af4-4e97-b147-6c6c4ac95353) |
| Yahoo | imap.mail.yahoo.com:993 | [help.yahoo.com](https://help.yahoo.com/kb/SLN4075.html) |
| GMX | imap.gmx.net:993 | Drittquellen (u. a. [teltarif.de](https://www.teltarif.de/internet/email-adresse.html)); offizielle GMX-Seite nicht geprüft |
| WEB.DE | imap.web.de:993 | Drittquellen (u. a. [teltarif.de](https://www.teltarif.de/internet/email-adresse.html)); offizielle WEB.DE-Seite nicht geprüft |
| T-Online | secureimap.t-online.de:993 | [telekom.de](https://www.telekom.de/hilfe/festnetz-internet-tv/e-mail/e-mail-server-e-mail-protokolle-und-e-mail-einrichtung/wichtige-server-der-telekom) |
| iCloud | imap.mail.me.com:993 | [support.apple.com](https://support.apple.com/kb/HT202304) |
| AOL | imap.aol.com:993 | [help.aol.com](https://help.aol.com/articles/how-do-i-use-other-email-applications-to-send-and-receive-my-aol-mail) |
| freenet | mx.freenet.de:993 | Drittquellen (u. a. [netzwelt.de](https://www.netzwelt.de/news/148824_2-freemail-serverliste-pop-imap-adressen.html)); offizielle freenet-Seite nicht geprüft |
| IONOS | imap.ionos.de:993 | [ionos.de](https://www.ionos.de/hilfe/e-mail/allgemeine-themen/serverinformationen-fuer-imap-pop3-und-smtp/) |
| Strato | imap.strato.de:993 | [strato-hosting.co.uk](https://www.strato-hosting.co.uk/faq/product/the-strato-email-server/) |

## Gestaltung

Layout, Farben und Bedienverhalten sind aus dem Brand-ITC Cockpit (`Trekstor91/Brand-ITC-WebApp`) übernommen:
Seitenleiste links, auf dem Handy Schublade mit Menüknopf, Glas-Karten, Bordeaux-Farbwelt (`--brand:#6d0f17`).
Die Schriften Inter und Plus Jakarta Sans liegen lokal in `assets/fonts/` (SIL Open Font License, Lizenztexte daneben),
es werden keine externen Ressourcen geladen.

## Verzeichnisstruktur

```
index.php          Router (Seiten, API, OAuth)
cron.php           Hintergrundverarbeitung
assets/            CSS und JavaScript
src/               PHP-Klassen (ImapClient, Transfer, Mailer, OAuth, …) und Seiten
config/            config.php (vom Installer erzeugt, nicht im Git)
storage/           Lock-Datei für den Cronjob
```
