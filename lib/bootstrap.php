<?php

date_default_timezone_set('America/Chicago');

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $path = __DIR__ . '/../db.sqlite';
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA foreign_keys = ON');
    }
    return $pdo;
}

function current_staff(): array {
    $stmt = db()->prepare('SELECT * FROM staff WHERE id = 1');
    $stmt->execute();
    $row = $stmt->fetch();
    if (!$row) {
        throw new RuntimeException('No staff row #1 found. Did you run `php seed.php`?');
    }
    return $row;
}

function audit_log(string $action, string $entity_type, int $entity_id, array $details = []): void {
    $staff = current_staff();
    $stmt = db()->prepare('
        INSERT INTO audit_log (staff_id, action, entity_type, entity_id, details)
        VALUES (?, ?, ?, ?, ?)
    ');
    $stmt->execute([
        $staff['id'],
        $action,
        $entity_type,
        $entity_id,
        json_encode($details),
    ]);
}

function random_token(int $bytes = 16): string {
    return bin2hex(random_bytes($bytes));
}

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

/**
 * Creating a short, human-friendly ID for a document.
 *
 * generating IDs from the document title so they're easier to read, share, and recognize than raw numeric IDs. 
 * Example: "Welcome Packet" -> "welcome-packet-7qx4"
 * 
 * The random suffix helps avoid collisions between documents with similar titles while still keeping the ID compact and readable.
 *
 * Intentionally keeping readable IDs separate from share tokens.
 * Share tokens remain the secure mechanism for recipient access, while readable IDs are mainly for internal reference and simple URLs.
 */
function generate_readable_id(string $title): string {
    $slug = strtolower($title);
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
    $slug = trim($slug, '-');
    $slug = substr($slug, 0, 40);

    if ($slug === '') {
        $slug = 'doc';
    }

    // Readable alphabet: no 0, 1, I, L, O to avoid visual confusion
    $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
    $suffix = '';
    for ($i = 0; $i < 4; $i++) {
        $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }

    return $slug . '-' . $suffix;
}

/**
 * Generating a unique readable_id for a new document, retrying on collision.
 */
function unique_readable_id(string $title): string {
    for ($i = 0; $i < 10; $i++) {
        $candidate = generate_readable_id($title);
        $stmt = db()->prepare('SELECT id FROM documents WHERE readable_id = ?');
        $stmt->execute([$candidate]);
        if (!$stmt->fetch()) {
            return $candidate;
        }
    }
    // Extremely unlikely fallback: pure hex
    return 'doc-' . substr(random_token(4), 0, 8);
}

/**
 * Checking whether a document is currently published (past its publish_at time).
 * If publish_at is empty it means it will immediadely publish the document.
 */
function document_is_published(array $doc): bool {
    if ($doc['publish_at'] === null) {
        return true;
    }
    return strtotime($doc['publish_at']) <= time();
}

require __DIR__ . '/migrations.php';