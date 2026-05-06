<?php

/**
 * Adding a very small migration system for this take-home.
 *
 * The idea here is:
 * - keep track of applied migrations in a `migrations` table
 * - run any new `.sql` files from the /migrations folder
 * - run them in filename order (001_, 002_, etc.)
 *
 * Keeping  `schema.sql` as the base schema for fresh installs.
 * After that, seed.php calls run_migrations() to apply any newer changes.

 */

function run_migrations(): void {
    $db = db();

    // Creating the migrations tracking table if it doesn't exist.
    $db->exec("
        CREATE TABLE IF NOT EXISTS migrations (
            id       INTEGER PRIMARY KEY AUTOINCREMENT,
            filename TEXT NOT NULL UNIQUE,
            applied_at TEXT NOT NULL DEFAULT (datetime('now'))
        )
    ");

    $dir = __DIR__ . '/../migrations';
    $files = glob($dir . '/*.sql');
    sort($files); 

    foreach ($files as $path) {
        $filename = basename($path);

        $stmt = $db->prepare('SELECT id FROM migrations WHERE filename = ?');
        $stmt->execute([$filename]);
        if ($stmt->fetch()) {
            continue; 
        }

        $sql = file_get_contents($path);
        $db->exec($sql);

        $stmt = $db->prepare('INSERT INTO migrations (filename) VALUES (?)');
        $stmt->execute([$filename]);
    }
}