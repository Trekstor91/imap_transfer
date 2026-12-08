<?php
declare(strict_types=1);

/**
 * Ordnerpfade und Zuordnung Quelle -> Ziel.
 * In der Oberfläche werden Pfade immer in UTF-8 mit "/" als Trenner dargestellt.
 */
final class FolderMap
{
    /** Bekannte Namen von Spezialordnern (Kleinschreibung), falls der Server kein SPECIAL-USE meldet. */
    private const NAMES = [
        'Sent' => ['sent', 'sent items', 'sent messages', 'sent mail', 'gesendet', 'gesendete objekte', 'gesendete elemente', 'gesendete nachrichten', 'postausgang'],
        'Drafts' => ['drafts', 'draft', 'entwürfe', 'entwurf'],
        'Trash' => ['trash', 'deleted', 'deleted items', 'deleted messages', 'papierkorb', 'gelöschte elemente', 'gelöschte objekte', 'bin'],
        'Junk' => ['junk', 'spam', 'junk e-mail', 'junk-e-mail', 'spamverdacht', 'bulk mail', 'unerwünscht'],
        'Archive' => ['archive', 'archiv'],
    ];

    /** Rohname -> Anzeige-Pfad (UTF-8, "/" als Trenner, ohne Namespace-Präfix). */
    public static function displayPath(string $raw, string $delim, string $nsPrefix = ''): string
    {
        if (strtoupper($raw) === 'INBOX') return 'INBOX';
        $name = $raw;
        if ($nsPrefix !== '' && str_starts_with($name, $nsPrefix) && strlen($name) > strlen($nsPrefix)) {
            $name = substr($name, strlen($nsPrefix));
        }
        $parts = $delim !== '' ? explode($delim, $name) : [$name];
        return implode('/', array_map([ImapClient::class, 'decodeName'], $parts));
    }

    /** Anzeige-Pfad -> Rohname im Zielpostfach. */
    public static function rawName(string $path, string $delim, string $nsPrefix = ''): string
    {
        $path = trim($path, '/ ');
        if (strtoupper($path) === 'INBOX') return 'INBOX';
        if ($delim === '') $delim = '/';
        $parts = array_values(array_filter(array_map('trim', explode('/', $path)), fn($p) => $p !== ''));
        $name = implode($delim, array_map([ImapClient::class, 'encodeName'], $parts));
        if ($nsPrefix !== '' && !str_starts_with($name, $nsPrefix)) {
            $name = $nsPrefix . $name;
        }
        return $name;
    }

    /** Spezialordner-Typ aus Flag oder Name ermitteln. */
    public static function special(array $f): string
    {
        if (!empty($f['special'])) return $f['special'];
        $leaf = mb_strtolower(trim((string)preg_replace('#^.*/#', '', $f['path'])));
        foreach (self::NAMES as $type => $names) {
            if (in_array($leaf, $names, true)) return $type;
        }
        return '';
    }

    /**
     * Baut die Ordnerliste für die Oberfläche inkl. Zielvorschlag.
     * @param array $src  listFolders() der Quelle
     * @param array $dst  listFolders() des Ziels
     */
    public static function build(array $src, string $srcPrefix, array $dst, string $dstPrefix): array
    {
        $dstBySpecial = [];
        $dstPaths = [];
        foreach ($dst as $d) {
            $d['path'] = self::displayPath($d['name'], $d['delim'], $dstPrefix);
            $dstPaths[] = $d['path'];
            $sp = self::special($d);
            if ($sp !== '' && $d['selectable'] && !isset($dstBySpecial[$sp])) {
                $dstBySpecial[$sp] = $d['path'];
            }
        }

        $out = [];
        foreach ($src as $f) {
            $f['path'] = self::displayPath($f['name'], $f['delim'], $srcPrefix);
            $sp = self::special($f);
            $target = $f['path'];
            if (strtoupper($f['name']) === 'INBOX') {
                $target = 'INBOX';
            } elseif ($sp !== '' && isset($dstBySpecial[$sp])) {
                $target = $dstBySpecial[$sp];
            } elseif (preg_match('#^\[(Gmail|Google Mail)\]/(.+)$#i', $target, $m)) {
                $target = $m[2];
            }
            // Virtuelle Gmail-Ordner standardmäßig abwählen (enthalten Kopien aus anderen Ordnern)
            $virtual = in_array($sp, ['All', 'Flagged', 'Important'], true);
            $out[] = [
                'name' => $f['name'],
                'path' => $f['path'],
                'depth' => substr_count($f['path'], '/'),
                'special' => $sp,
                'selectable' => $f['selectable'],
                'target' => $target,
                'checked' => $f['selectable'] && !$virtual,
                'note' => $virtual ? 'Virtueller Ordner – enthält Kopien aus anderen Ordnern' : '',
            ];
        }
        return ['folders' => $out, 'dst_paths' => $dstPaths];
    }
}
