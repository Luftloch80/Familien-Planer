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
    $z['verlauf'] = array_merge($z['verlauf'] ?? [], $q['verlauf'] ?? []);
    if (trim((string)($q['zusammenfassung'] ?? '')) !== '') {
        $z['zusammenfassung'] = trim(($z['zusammenfassung'] ?? '') . ' ' . $q['zusammenfassung']);
    }
    if (trim((string)($z['epoche'] ?? '')) === '') $z['epoche'] = $q['epoche'] ?? '';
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
