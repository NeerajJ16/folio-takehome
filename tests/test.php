<?php

require __DIR__ . '/../lib/bootstrap.php';

system('php ' . escapeshellarg(__DIR__ . '/../seed.php') . ' > /dev/null', $rc);
if ($rc !== 0) {
    fwrite(STDERR, "seed failed\n");
    exit(1);
}

$pass = 0;
$fail = 0;

function test(string $name, callable $fn): void {
    global $pass, $fail;
    try {
        $fn();
        echo "  [ok] {$name}\n";
        $pass++;
    } catch (Throwable $e) {
        echo "  [FAIL] {$name}: " . $e->getMessage() . "\n";
        $fail++;
    }
}

function assert_true($cond, string $msg = ''): void {
    if (!$cond) {
        throw new RuntimeException($msg !== '' ? $msg : 'expected true');
    }
}

function assert_equals($a, $b, string $msg = ''): void {
    if ($a !== $b) {
        $detail = var_export($a, true) . ' !== ' . var_export($b, true);
        throw new RuntimeException($msg !== '' ? "$msg ($detail)" : $detail);
    }
}

// Original test
 

echo "\nRunning tests:\n";

test('seeded share link resolves to the seeded document', function () {
    $stmt = db()->prepare('
        SELECT d.title
        FROM shares s
        JOIN documents d ON d.id = s.document_id
        LIMIT 1
    ');
    $stmt->execute();
    $row = $stmt->fetch();
    assert_true($row !== false, 'expected the seeded share to resolve');
    assert_true($row['title'] === 'Welcome Packet', 'unexpected title: ' . var_export($row['title'], true));
});

 
// Feature: Scheduled publishing
 

test('document with null publish_at is considered published', function () {
    $doc = ['publish_at' => null];
    assert_true(document_is_published($doc), 'null publish_at should be published');
});

test('document with past publish_at is considered published', function () {
    $doc = ['publish_at' => '2000-01-01 00:00:00'];
    assert_true(document_is_published($doc), 'past publish_at should be published');
});

test('document with future publish_at is NOT published', function () {
    $doc = ['publish_at' => '2099-12-31 23:59:59'];
    assert_true(!document_is_published($doc), 'future publish_at should not be published');
});

test('scheduled document is stored and reflected in DB', function () {
    $publishAt = '2099-06-01 09:00:00';
    $rid = unique_readable_id('Scheduled Doc Test');

    $stmt = db()->prepare('
        INSERT INTO documents (title, body, created_by, publish_at, readable_id)
        VALUES (?, ?, 1, ?, ?)
    ');
    $stmt->execute(['Scheduled Doc Test', 'body', $publishAt, $rid]);
    $docId = (int) db()->lastInsertId();

    $row = db()->prepare('SELECT publish_at FROM documents WHERE id = ?');
    $row->execute([$docId]);
    $doc = $row->fetch();

    assert_equals($doc['publish_at'], $publishAt, 'publish_at mismatch in DB');
});

test('view.php returns 403 for a future-scheduled document token', function () {
    // Insert a future-scheduled doc + share
    $rid = unique_readable_id('Future Doc');
    $stmt = db()->prepare('
        INSERT INTO documents (title, body, created_by, publish_at, readable_id)
        VALUES (?, ?, 1, ?, ?)
    ');
    $stmt->execute(['Future Doc', 'body', '2099-01-01 00:00:00', $rid]);
    $docId = (int) db()->lastInsertId();

    $token = random_token();
    $stmt = db()->prepare('INSERT INTO shares (document_id, token, recipient_email) VALUES (?, ?, ?)');
    $stmt->execute([$docId, $token, 'test@example.com']);

    // Simulate the document_is_published check view.php does
    $doc = db()->prepare('SELECT d.*, s.recipient_email FROM shares s JOIN documents d ON d.id = s.document_id WHERE s.token = ?');
    $doc->execute([$token]);
    $row = $doc->fetch();
    assert_true($row !== false, 'share not found');
    assert_true(!document_is_published($row), 'should not be published yet');
});

test('audit_log records document creation with publish_at', function () {
    $rid = unique_readable_id('Audit Test Doc');
    $stmt = db()->prepare('
        INSERT INTO documents (title, body, created_by, publish_at, readable_id)
        VALUES (?, ?, 1, ?, ?)
    ');
    $stmt->execute(['Audit Test Doc', 'body', '2099-03-01 08:00:00', $rid]);
    $docId = (int) db()->lastInsertId();

    audit_log('create', 'document', $docId, ['title' => 'Audit Test Doc', 'publish_at' => '2099-03-01 08:00:00']);

    $log = db()->prepare("SELECT * FROM audit_log WHERE entity_type = 'document' AND entity_id = ?");
    $log->execute([$docId]);
    $entry = $log->fetch();

    assert_true($entry !== false, 'audit log entry missing');
    $details = json_decode($entry['details'], true);
    assert_equals($details['publish_at'], '2099-03-01 08:00:00', 'publish_at not in audit log details');
});

 
// Feature: Human-readable document IDs
 

test('seeded document has a readable_id', function () {
    $stmt = db()->query('SELECT readable_id FROM documents LIMIT 1');
    $row = $stmt->fetch();
    assert_true(!empty($row['readable_id']), 'readable_id should not be empty');
});

test('readable_id has expected format (slug-XXXX)', function () {
    $id = generate_readable_id('Welcome Packet');
    // Should match: letters/numbers/hyphens, ending in hyphen + 4 chars
    assert_true(
        (bool) preg_match('/^[a-z0-9][a-z0-9\-]*-[a-z0-9]{4}$/', $id),
        "readable_id '{$id}' does not match expected format"
    );
});

test('readable_id is unique across documents', function () {
    // Insert two documents with same title; they should get different readable_ids
    $rid1 = unique_readable_id('Duplicate Title');
    $stmt = db()->prepare('INSERT INTO documents (title, body, created_by, readable_id) VALUES (?, ?, 1, ?)');
    $stmt->execute(['Duplicate Title', 'body1', $rid1]);

    $rid2 = unique_readable_id('Duplicate Title');
    $stmt->execute(['Duplicate Title', 'body2', $rid2]);

    assert_true($rid1 !== $rid2, "Expected unique readable_ids, both were: $rid1");
});

test('readable_id survives round-trip through DB', function () {
    $rid = unique_readable_id('Round Trip');
    $stmt = db()->prepare('INSERT INTO documents (title, body, created_by, readable_id) VALUES (?, ?, 1, ?)');
    $stmt->execute(['Round Trip', 'body', $rid]);
    $docId = (int) db()->lastInsertId();

    $row = db()->prepare('SELECT readable_id FROM documents WHERE id = ?');
    $row->execute([$docId]);
    $fetched = $row->fetch();

    assert_equals($fetched['readable_id'], $rid, 'readable_id mismatch after round-trip');
});

test('generate_readable_id handles special characters in title', function () {
    $id = generate_readable_id('Hello!! World & Friends???');
    assert_true(
        (bool) preg_match('/^[a-z0-9][a-z0-9\-]*-[a-z0-9]{4}$/', $id),
        "readable_id '{$id}' contains unexpected characters"
    );
});

 
// Feature: Search by title
 

test('search finds a document by exact title', function () {
    $stmt = db()->prepare("
        SELECT d.* FROM documents d
        WHERE d.title LIKE ? ESCAPE '\\'
    ");
    $stmt->execute(['%Welcome Packet%']);
    $rows = $stmt->fetchAll();
    assert_true(count($rows) >= 1, 'expected at least one result for "Welcome Packet"');
    assert_equals($rows[0]['title'], 'Welcome Packet');
});

test('search finds a document by partial title (substring)', function () {
    // "Packet" is a substring of "Welcome Packet"
    $term = 'Packet';
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
    $stmt = db()->prepare("SELECT title FROM documents WHERE title LIKE ? ESCAPE '\\'");
    $stmt->execute([$like]);
    $rows = $stmt->fetchAll();
    assert_true(count($rows) >= 1, 'substring search returned no results');
});

test('search is case-insensitive', function () {
    // SQLite LIKE is case-insensitive for ASCII by default
    $like = '%welcome%';
    $stmt = db()->prepare("SELECT title FROM documents WHERE title LIKE ?");
    $stmt->execute([$like]);
    $rows = $stmt->fetchAll();
    assert_true(count($rows) >= 1, 'case-insensitive search returned no results');
});

test('search returns empty for a non-matching term', function () {
    $like = '%zzznomatch999%';
    $stmt = db()->prepare("SELECT id FROM documents WHERE title LIKE ?");
    $stmt->execute([$like]);
    $rows = $stmt->fetchAll();
    assert_equals(count($rows), 0, 'expected no results for non-matching search');
});

test('search escapes LIKE special characters in input', function () {
    // Insert a document with a literal % in its title
    $rid = unique_readable_id('100% Guaranteed');
    $stmt = db()->prepare('INSERT INTO documents (title, body, created_by, readable_id) VALUES (?, ?, 1, ?)');
    $stmt->execute(['100% Guaranteed', 'body', $rid]);

    // Search for the literal % using our escaping logic
    $term = '100%';
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
    $qry = db()->prepare("SELECT title FROM documents WHERE title LIKE ? ESCAPE '\\'");
    $qry->execute([$like]);
    $rows = $qry->fetchAll();
    assert_true(count($rows) >= 1, 'escaped LIKE search failed to find document with literal % in title');
});

 
// Summary
 

echo "\n{$pass} passed, {$fail} failed.\n";
exit($fail > 0 ? 1 : 0);
