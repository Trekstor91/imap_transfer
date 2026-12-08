<?php
declare(strict_types=1);

/**
 * Vorkonfigurierte Anbieter (IMAP). Quellen: offizielle Hilfeseiten der Anbieter,
 * Stand Dezember 2026 – siehe README. Admins können die Liste in der Oberfläche ändern.
 */
final class Providers
{
    public static function defaults(): array
    {
        return [
            ['name' => 'Gmail', 'host' => 'imap.gmail.com', 'port' => 993, 'security' => 'ssl', 'oauth' => 'google',
                'domains' => 'gmail.com,googlemail.com',
                'hint' => 'IMAP in den Gmail-Einstellungen aktivieren. Anmeldung per Google-Login (OAuth) oder App-Passwort (erfordert 2-Faktor-Anmeldung).'],
            ['name' => 'Outlook.com / Hotmail', 'host' => 'outlook.office365.com', 'port' => 993, 'security' => 'ssl', 'oauth' => 'microsoft',
                'domains' => 'outlook.com,outlook.de,hotmail.com,hotmail.de,live.com,live.de,msn.com',
                'hint' => 'Microsoft erlaubt nur noch Anmeldung per Microsoft-Login (OAuth). IMAP muss unter Einstellungen > E-Mail > Weiterleitung und IMAP aktiviert sein.'],
            ['name' => 'Yahoo', 'host' => 'imap.mail.yahoo.com', 'port' => 993, 'security' => 'ssl', 'oauth' => '',
                'domains' => 'yahoo.com,yahoo.de,ymail.com',
                'hint' => 'App-Passwort in den Yahoo-Kontoeinstellungen erzeugen und hier verwenden.'],
            ['name' => 'GMX', 'host' => 'imap.gmx.net', 'port' => 993, 'security' => 'ssl', 'oauth' => '',
                'domains' => 'gmx.de,gmx.net,gmx.at,gmx.ch',
                'hint' => 'IMAP-Zugriff in den GMX-Einstellungen unter "POP3/IMAP Abruf" aktivieren.'],
            ['name' => 'WEB.DE', 'host' => 'imap.web.de', 'port' => 993, 'security' => 'ssl', 'oauth' => '',
                'domains' => 'web.de',
                'hint' => 'IMAP-Zugriff in den WEB.DE-Einstellungen unter "POP3/IMAP Abruf" aktivieren.'],
            ['name' => 'T-Online', 'host' => 'secureimap.t-online.de', 'port' => 993, 'security' => 'ssl', 'oauth' => '',
                'domains' => 't-online.de,magenta.de',
                'hint' => 'Anmeldung mit E-Mail-Adresse und E-Mail-Passwort (nicht dem Telekom-Login-Passwort).'],
            ['name' => 'iCloud', 'host' => 'imap.mail.me.com', 'port' => 993, 'security' => 'ssl', 'oauth' => '',
                'domains' => 'icloud.com,me.com,mac.com',
                'hint' => 'App-spezifisches Passwort unter account.apple.com erzeugen. Benutzername ist meist der Teil vor dem @.'],
            ['name' => 'AOL', 'host' => 'imap.aol.com', 'port' => 993, 'security' => 'ssl', 'oauth' => '',
                'domains' => 'aol.com,aol.de',
                'hint' => 'App-Passwort in den AOL-Kontoeinstellungen erzeugen.'],
            ['name' => 'freenet', 'host' => 'mx.freenet.de', 'port' => 993, 'security' => 'ssl', 'oauth' => '',
                'domains' => 'freenet.de',
                'hint' => 'Zugriff über E-Mail-Programme ggf. vorher im freenet-Mail-Konto freischalten.'],
            ['name' => 'IONOS', 'host' => 'imap.ionos.de', 'port' => 993, 'security' => 'ssl', 'oauth' => '',
                'domains' => '',
                'hint' => 'Benutzername ist die vollständige E-Mail-Adresse.'],
            ['name' => 'Strato', 'host' => 'imap.strato.de', 'port' => 993, 'security' => 'ssl', 'oauth' => '',
                'domains' => '',
                'hint' => 'Benutzername ist die vollständige E-Mail-Adresse.'],
        ];
    }

    public static function all(): array
    {
        return Db::all('SELECT * FROM {providers} ORDER BY sort, name');
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM {providers} WHERE id = ?', [$id]);
    }
}
