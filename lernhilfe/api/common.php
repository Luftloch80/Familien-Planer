<?php
// Gemeinsame Teile der Lernhilfe-Schnittstellen: Konfiguration, Datenbank, Anmeldung

declare(strict_types=1);

const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
const SESSION_DAYS = 180;

function fail(int $status, string $message, array $extra = []): never
{
    http_response_code($status);
    echo json_encode(['error' => $message] + $extra, JSON_FLAGS);
    exit;
}

function config(): array
{
    static $config = null;
    if ($config === null) {
        $file = __DIR__ . '/config.php';
        if (!is_file($file)) fail(503, 'config.php fehlt auf dem Server');
        $config = require $file;
    }
    return $config;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    $c = config()['db'] ?? [];
    $dsn = "mysql:host={$c['host']};dbname={$c['name']};charset=utf8mb4";
    if (!empty($c['port'])) $dsn .= ";port={$c['port']}";
    $pdo = new PDO($dsn, $c['user'], $c['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS lernhilfe_kinder (
            id VARCHAR(40) NOT NULL PRIMARY KEY,
            name VARCHAR(60) NOT NULL,
            color VARCHAR(16) NOT NULL,
            ts BIGINT UNSIGNED NOT NULL DEFAULT 0,
            data MEDIUMTEXT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
    // Spalten für die Anmeldung (ältere Tabellen werden ergänzt)
    $cols = array_column($pdo->query('SHOW COLUMNS FROM lernhilfe_kinder')->fetchAll(), 'Field');
    if (!in_array('pass_hash', $cols, true)) $pdo->exec('ALTER TABLE lernhilfe_kinder ADD pass_hash VARCHAR(255) NULL');
    if (!in_array('rolle', $cols, true)) $pdo->exec("ALTER TABLE lernhilfe_kinder ADD rolle VARCHAR(10) NOT NULL DEFAULT 'kind'");
    if (!in_array('bild', $cols, true)) $pdo->exec('ALTER TABLE lernhilfe_kinder ADD bild MEDIUMTEXT NULL');
    if (!in_array('teilt', $cols, true)) {
        // Uploads gelten für alle (Admins immer); anfangs nur für Emma
        $pdo->exec('ALTER TABLE lernhilfe_kinder ADD teilt TINYINT(1) NOT NULL DEFAULT 0');
        $pdo->exec("UPDATE lernhilfe_kinder SET teilt = 1 WHERE LOWER(name) = 'emma'");
    }
    if (!in_array('material', $cols, true)) {
        // Recht, neues Material (Fotos) hinzuzufügen; Admins dürfen es immer
        $pdo->exec('ALTER TABLE lernhilfe_kinder ADD material TINYINT(1) NOT NULL DEFAULT 0');
        $pdo->exec("UPDATE lernhilfe_kinder SET material = 1 WHERE LOWER(name) = 'emma'");
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS lernhilfe_sessions (
            token_hash CHAR(64) NOT NULL PRIMARY KEY,
            kind_id VARCHAR(40) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_used TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX (kind_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS lernhilfe_themen (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            fach VARCHAR(32) NOT NULL,
            basis VARCHAR(80) NULL,
            titel VARCHAR(255) NOT NULL,
            data LONGTEXT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
    // besitzer = NULL: gemeinsames Thema für alle; sonst nur für diesen Benutzer
    $tcols = array_column($pdo->query('SHOW COLUMNS FROM lernhilfe_themen')->fetchAll(), 'Field');
    if (!in_array('besitzer', $tcols, true)) $pdo->exec('ALTER TABLE lernhilfe_themen ADD besitzer VARCHAR(40) NULL, ADD INDEX (besitzer)');
    foreach ($pdo->query('SHOW COLUMNS FROM lernhilfe_themen')->fetchAll() as $col) {
        if ($col['Field'] === 'basis' && $col['Type'] !== 'varchar(80)') $pdo->exec('ALTER TABLE lernhilfe_themen MODIFY basis VARCHAR(80) NULL');
    }
    // Einmalige Einrichtungsschritte (jeder Schritt läuft nur ein einziges Mal)
    $pdo->exec('CREATE TABLE IF NOT EXISTS lernhilfe_meta (schluessel VARCHAR(60) NOT NULL PRIMARY KEY, wert TEXT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    einmalig($pdo, 'benutzer_2026_11_24', function (PDO $pdo) {
        $farben = ['#e8590c', '#1c7ed6', '#2b8a3e', '#d6336c', '#7048e8', '#0c8599', '#f08c00', '#c2255c'];
        $n = (int)$pdo->query('SELECT COUNT(*) FROM lernhilfe_kinder')->fetchColumn();
        foreach (['Vincent', 'Hanna', 'Lea', 'Salome', 'Grete'] as $name) {
            $s = $pdo->prepare('SELECT COUNT(*) FROM lernhilfe_kinder WHERE LOWER(name) = LOWER(?)');
            $s->execute([$name]);
            if ((int)$s->fetchColumn() > 0) continue;
            $pdo->prepare("INSERT INTO lernhilfe_kinder (id, name, color, ts, data, rolle) VALUES (?, ?, ?, 0, '{}', 'kind')")
                ->execute(['k' . bin2hex(random_bytes(6)), $name, $farben[$n++ % count($farben)]]);
        }
    });
    // Geometrie: Winkel-Thema und Dreieck-Thema zu einem Thema zusammenführen
    einmalig($pdo, 'merge_geometrie_2026_12_06', function (PDO $pdo) {
        $s = $pdo->prepare("SELECT id FROM lernhilfe_themen WHERE fach = 'mathe' AND besitzer IS NULL AND titel LIKE ? ORDER BY id LIMIT 1");
        $s->execute(['Winkelbeziehungen%']);
        $winkel = (int)$s->fetchColumn();
        $s->execute(['Das Dreieck%']);
        $dreieck = (int)$s->fetchColumn();
        if ($winkel && $dreieck) mergeThemen($pdo, $winkel, $dreieck, 'Geometrie: Winkel und Dreiecke');
    });
    // Geometrie-Thema aufräumen: doppelte Erklärungen, Übungen und Stolperfallen
    einmalig($pdo, 'aufraeumen_geometrie_2026_12_06', function (PDO $pdo) {
        $s = $pdo->prepare("SELECT id, data FROM lernhilfe_themen WHERE fach = 'mathe' AND besitzer IS NULL AND titel = 'Geometrie: Winkel und Dreiecke' LIMIT 1");
        $s->execute();
        $row = $s->fetch();
        if (!$row) return;
        $d = json_decode($row['data'], true) ?: [];
        $ordne = function (array $liste, array $reihenfolge): array {
            $pos = array_flip($reihenfolge);
            $i = 0;
            $mit = array_map(function ($x) use (&$i, $pos) { return [$pos[$x['titel']] ?? 1000 + $i++, $x]; }, $liste);
            usort($mit, fn ($a, $b) => $a[0] <=> $b[0]);
            return array_map(fn ($m) => $m[1], $mit);
        };

        // Erklärungen
        $g = array_values(array_filter($d['grammatik'] ?? [], fn ($x) => !in_array($x['titel'], ['Auf einen Blick', 'Nebenwinkel ausrechnen'], true)));
        $d['grammatik'] = $ordne($g, ['Scheitelwinkel', 'Nebenwinkel', 'Wechselwinkel', 'Stufenwinkel', 'Griechische Buchstaben für Winkel',
            'Scheitelpunkt und die Schreibweise mit Strich', 'Die vier Nebenwinkel-Gleichungen', 'Die vier Winkelarten auf einen Blick',
            'An jedem Schnittpunkt gibt es nur zwei Winkelgrößen', 'Merksatz: Welche Winkelpaare gibt es wo?', 'So löst du Winkelaufgaben in Schritten',
            'So beschriftet man ein Dreieck', 'Die 6 gängigen Dreiecksarten', '1. Gleichseitiges Dreieck', '2. Gleichschenkliges Dreieck']);

        // Übungen
        $u = [];
        $regelExtra = [];
        $ersteWinkel = true;
        foreach ($d['uebungen'] ?? [] as $x) {
            if ($x['titel'] === 'Winkel an einer einfachen Geradenkreuzung berechnen') continue;
            if ($x['titel'] === 'Welche Regel gilt?') {
                foreach ($x['aufgaben'] ?? [] as $a) {
                    if (preg_match('/^(Stufenwinkel|Wechselwinkel) an Parallelen/u', $a['frage'])) $regelExtra[] = $a;
                }
                continue;
            }
            if ($x['titel'] === 'Winkel berechnen') {
                if (!$ersteWinkel) $x['titel'] = 'Winkel berechnen mit griechischen Buchstaben';
                $ersteWinkel = false;
            }
            if ($x['titel'] === 'Merksatz ergänzen') {
                $x['aufgaben'] = array_values(array_filter($x['aufgaben'] ?? [], fn ($a) => !str_contains($a['frage'], 'zusätzlich Wechselwinkel und')));
            }
            $u[] = $x;
        }
        foreach ($u as &$x) if ($x['titel'] === 'Regeln merken') $x['aufgaben'] = array_merge($x['aufgaben'] ?? [], $regelExtra);
        unset($x);
        $d['uebungen'] = $ordne($u, ['Begriffe zuordnen', 'Regeln merken', 'Griechische Buchstaben', 'Merksatz ergänzen', 'Zählen',
            'Winkel berechnen', 'Nebenwinkel berechnen', 'Alle vier Winkel am Scheitelpunkt', 'Winkel berechnen mit griechischen Buchstaben',
            'Stufen- und Wechselwinkel mit griechischen Buchstaben', 'Kombinierte Aufgaben', 'Geschnittene Parallelen',
            'Dreieck richtig beschriften', 'Dreiecksarten', 'Rechnen mit gleichseitigen Dreiecken', 'Rechnen mit gleichschenkligen Dreiecken']);

        // Stolperfallen ohne Wiederholungen
        $d['stolperfallen'] = [
            'Nebenwinkel sind nicht gleich groß, sondern ergeben zusammen 180°. Bei 110° ist der Nebenwinkel 70°, nicht 110°.',
            'Beim Nebenwinkel rechnest du 180° minus den Winkel, nicht 90° minus den Winkel.',
            'Scheitelwinkel und Nebenwinkel nicht verwechseln: Der Scheitelwinkel liegt gegenüber, der Nebenwinkel direkt daneben.',
            'Stufenwinkel liegen auf derselben Seite der schneidenden Geraden, Wechselwinkel auf verschiedenen Seiten. Das wird leicht verwechselt.',
            'Stufen- und Wechselwinkel sind nur gleich groß, wenn die beiden geschnittenen Geraden wirklich parallel sind. Erst prüfen, welche Geraden parallel sind!',
            'Stufen- und Wechselwinkel gibt es nur bei einer doppelten Geradenkreuzung (drei Geraden, nicht vier). An einer einzelnen Kreuzung gibt es nur Scheitel- und Nebenwinkel.',
            "α' (alpha Strich) ist ein eigener Winkel: der Scheitelwinkel von α. Er ist gleich groß wie α, aber nicht derselbe Winkel.",
            'δ (delta) nicht wie eine 6 schreiben, γ (gamma) nicht mit einem y verwechseln, und „beta“ schreibt man mit einem t.',
            'Am Schnittpunkt gibt es immer nur zwei verschiedene Größen, eine spitze und eine stumpfe, z. B. 30° und 150°.',
            'Bei Figuren mit mehreren Geraden in Schritten vorgehen: erst den Winkel am gleichen Schnittpunkt bestimmen, dann zur anderen Parallele „springen“.',
            'Schätze am Ende: Sieht der Winkel spitz aus, muss er kleiner als 90° sein.',
            'Seite a liegt dem Punkt A gegenüber und nicht an ihm dran. Seite a verbindet B und C.',
            'Winkel α gehört zum Punkt A, β zu B und γ zu C. Diese Zuordnung nicht vertauschen.',
            'Die Eckpunkte werden gegen den Uhrzeigersinn beschriftet.',
            'Gleichseitig (alle drei Seiten gleich) und gleichschenklig (zwei Seiten gleich) nicht verwechseln.',
            'Ein gleichseitiges Dreieck ist auch gleichschenklig, aber nicht umgekehrt.',
            'Im gleichseitigen Dreieck ist jeder Winkel 60°, egal wie lang die Seiten sind.',
        ];
        $pdo->prepare('UPDATE lernhilfe_themen SET data = ? WHERE id = ?')->execute([json_encode($d, JSON_FLAGS), $row['id']]);
    });
    einmalig($pdo, 'kurz_geometrie_2026_12_06', function (PDO $pdo) {
        $s = $pdo->prepare("SELECT id, data FROM lernhilfe_themen WHERE fach = 'mathe' AND titel = 'Geometrie: Winkel und Dreiecke'");
        $s->execute();
        foreach ($s->fetchAll() as $row) {
            $d = json_decode($row['data'], true) ?: [];
            $d['kurz'] = 'Scheitel-, Neben-, Stufen- und Wechselwinkel · Dreieck beschriften · Dreiecksarten';
            $pdo->prepare('UPDATE lernhilfe_themen SET data = ? WHERE id = ?')->execute([json_encode($d, JSON_FLAGS), $row['id']]);
        }
    });
    // Gibt es noch keinen Admin, wird "Admin" angelegt. Sein erstes Passwort
    // kann nur mit dem Zugangscode (Secret LERNHILFE_CODE) festgelegt werden.
    $admins = (int)$pdo->query("SELECT COUNT(*) FROM lernhilfe_kinder WHERE rolle = 'admin'")->fetchColumn();
    if ($admins === 0) {
        $s = $pdo->prepare("SELECT id FROM lernhilfe_kinder WHERE LOWER(name) = 'admin'");
        $s->execute();
        $id = $s->fetchColumn();
        if ($id) {
            $pdo->prepare("UPDATE lernhilfe_kinder SET rolle = 'admin' WHERE id = ?")->execute([$id]);
        } else {
            $pdo->prepare("INSERT INTO lernhilfe_kinder (id, name, color, ts, data, rolle) VALUES ('admin', 'Admin', '#495057', 0, '{}', 'admin')")->execute();
        }
    }
    return $pdo;
}

// Zwei Themen zusammenführen: Inhalt von $quelleId wird an $zielId angehängt
// (doppelte Vokabeln und Stolperfallen fallen weg), danach wird die Quelle gelöscht.
function mergeThemen(PDO $pdo, int $zielId, int $quelleId, string $titel = ''): bool
{
    if ($zielId === $quelleId) return false;
    $s = $pdo->prepare('SELECT * FROM lernhilfe_themen WHERE id = ?');
    $s->execute([$zielId]);
    $ziel = $s->fetch();
    $s->execute([$quelleId]);
    $quelle = $s->fetch();
    if (!$ziel || !$quelle) return false;
    $z = json_decode($ziel['data'], true) ?: [];
    $q = json_decode($quelle['data'], true) ?: [];
    $seen = [];
    foreach ($z['vokabeln'] ?? [] as $v) $seen[mb_strtolower(trim((string)($v['begriff'] ?? '')))] = true;
    foreach ($q['vokabeln'] ?? [] as $v) {
        $k = mb_strtolower(trim((string)($v['begriff'] ?? '')));
        if ($k !== '' && !isset($seen[$k])) { $z['vokabeln'][] = $v; $seen[$k] = true; }
    }
    $z['grammatik'] = array_merge($z['grammatik'] ?? [], $q['grammatik'] ?? []);
    $z['stolperfallen'] = array_values(array_unique(array_merge($z['stolperfallen'] ?? [], $q['stolperfallen'] ?? [])));
    $z['uebungen'] = array_merge($z['uebungen'] ?? [], $q['uebungen'] ?? []);
    $z['videos'] = array_merge($z['videos'] ?? [], $q['videos'] ?? []);
    $z['verlauf'] = array_merge($z['verlauf'] ?? [], $q['verlauf'] ?? []);
    if (trim((string)($q['zusammenfassung'] ?? '')) !== '') {
        $z['zusammenfassung'] = trim(($z['zusammenfassung'] ?? '') . ' ' . $q['zusammenfassung']);
    }
    if (trim((string)($z['epoche'] ?? '')) === '') $z['epoche'] = $q['epoche'] ?? '';
    if (trim((string)($q['kurz'] ?? '')) !== '') $z['kurz'] = trim(($z['kurz'] ?? '') !== '' ? $z['kurz'] . ' · ' . $q['kurz'] : $q['kurz']);
    $neuerTitel = trim($titel) !== '' ? mb_substr(trim($titel), 0, 255) : $ziel['titel'];
    $pdo->prepare('UPDATE lernhilfe_themen SET data = ?, titel = ? WHERE id = ?')
        ->execute([json_encode($z, JSON_FLAGS), $neuerTitel, $zielId]);
    // Ergänzungen, die auf die Quelle zeigten, gehören jetzt zum Ziel
    $pdo->prepare('UPDATE lernhilfe_themen SET basis = ? WHERE basis = ?')->execute(['thema-' . $zielId, 'thema-' . $quelleId]);
    $pdo->prepare('DELETE FROM lernhilfe_themen WHERE id = ?')->execute([$quelleId]);
    return true;
}

// Führt $schritt genau einmal aus (Merker in lernhilfe_meta)
function einmalig(PDO $pdo, string $schluessel, callable $schritt): void
{
    $s = $pdo->prepare('INSERT IGNORE INTO lernhilfe_meta (schluessel, wert) VALUES (?, NOW())');
    $s->execute([$schluessel]);
    if ($s->rowCount() === 1) $schritt($pdo);
}

function readBody(int $max = 2097152): array
{
    $raw = file_get_contents('php://input', false, null, 0, $max + 1);
    if ($raw === false || strlen($raw) > $max) fail(413, 'Anfrage zu groß');
    $b = json_decode($raw, true);
    if (!is_array($b)) fail(400, 'Ungültige Anfrage');
    return $b;
}

// ---------- Anmeldung ----------

function newSession(string $kindId): string
{
    $token = bin2hex(random_bytes(32));
    db()->prepare('INSERT INTO lernhilfe_sessions (token_hash, kind_id) VALUES (?, ?)')
        ->execute([hash('sha256', $token), $kindId]);
    // alte Sitzungen aufräumen
    db()->prepare('DELETE FROM lernhilfe_sessions WHERE last_used < (NOW() - INTERVAL ' . SESSION_DAYS . ' DAY)')->execute();
    return $token;
}

function bearerToken(): string
{
    return (string)($_SERVER['HTTP_X_LERNHILFE_TOKEN'] ?? '');
}

// Angemeldeter Nutzer oder null
function currentUser(): ?array
{
    static $user = false;
    if ($user !== false) return $user;
    $user = null;
    $token = bearerToken();
    if ($token === '' || !preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $hash = hash('sha256', $token);
    $s = db()->prepare('SELECT k.* FROM lernhilfe_sessions s JOIN lernhilfe_kinder k ON k.id = s.kind_id WHERE s.token_hash = ?');
    $s->execute([$hash]);
    $row = $s->fetch();
    if ($row) {
        $user = $row;
        db()->prepare('UPDATE lernhilfe_sessions SET last_used = NOW() WHERE token_hash = ?')->execute([$hash]);
    }
    return $user;
}

function requireUser(): array
{
    $u = currentUser();
    if (!$u) fail(401, 'Bitte neu anmelden', ['abgemeldet' => true]);
    return $u;
}

// Neues Material darf jeder angemeldete Benutzer hinzufügen. Uploads von Admins
// und von Kindern mit dem Recht "teilt" gelten für alle, sonst bleiben sie privat.
function canAddMaterial(array $u): bool
{
    return true;
}

function sharesUploads(array $u): bool
{
    return $u['rolle'] === 'admin' || (int)($u['teilt'] ?? 0) === 1;
}

function requireMaterial(): array
{
    return requireUser();
}

function requireAdmin(): array
{
    $u = requireUser();
    if ($u['rolle'] !== 'admin') fail(403, 'Nur für Admins');
    return $u;
}
