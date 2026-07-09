<?php

declare(strict_types=1);

/**
 * Migration runner.
 *
 * Applies every pending SQL file in migrations/ (ordered by filename) inside a
 * transaction where possible, recording applied migrations in a `migrations`
 * tracking table so re-runs are idempotent.
 *
 * Usage:
 *   php bin/migrate.php            Apply all pending migrations
 *   php bin/migrate.php --status   Show applied vs pending migrations
 *   php bin/migrate.php --fresh    Drop all tables, then apply everything
 */

use App\Core\Container;

/** @var Container $container */
$container = require dirname(__DIR__) . '/bootstrap/app.php';

/** @var PDO $pdo */
$pdo = $container->get(PDO::class);

$migrationsDir = dirname(__DIR__) . '/migrations';
$args          = array_slice($argv, 1);

function ensureTrackingTable(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS migrations (
            id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            migration  VARCHAR(255) NOT NULL UNIQUE,
            applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

/** @return list<string> */
function appliedMigrations(PDO $pdo): array
{
    return $pdo->query('SELECT migration FROM migrations ORDER BY migration')
        ->fetchAll(PDO::FETCH_COLUMN) ?: [];
}

/** @return list<string> Sorted list of migration filenames (basename). */
function migrationFiles(string $dir): array
{
    $files = glob($dir . '/*.sql') ?: [];
    $names = array_map('basename', $files);
    sort($names, SORT_STRING);
    return $names;
}

function dropAllTables(PDO $pdo): void
{
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) ?: [];
    foreach ($tables as $table) {
        $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    fwrite(STDOUT, 'Dropped ' . count($tables) . " table(s).\n");
}

// -----------------------------------------------------------------------------
// --fresh
// -----------------------------------------------------------------------------
if (in_array('--fresh', $args, true)) {
    dropAllTables($pdo);
}

ensureTrackingTable($pdo);

$applied = appliedMigrations($pdo);
$files   = migrationFiles($migrationsDir);
$pending = array_values(array_diff($files, $applied));

// -----------------------------------------------------------------------------
// --status
// -----------------------------------------------------------------------------
if (in_array('--status', $args, true)) {
    fwrite(STDOUT, "Migration status:\n");
    foreach ($files as $file) {
        $mark = in_array($file, $applied, true) ? '[x]' : '[ ]';
        fwrite(STDOUT, "  {$mark} {$file}\n");
    }
    fwrite(STDOUT, sprintf("\n%d applied, %d pending.\n", count($applied), count($pending)));
    exit(0);
}

// -----------------------------------------------------------------------------
// Apply pending migrations
// -----------------------------------------------------------------------------
if ($pending === []) {
    fwrite(STDOUT, "Nothing to migrate. Database is up to date.\n");
    exit(0);
}

$record = $pdo->prepare('INSERT INTO migrations (migration) VALUES (:migration)');

foreach ($pending as $file) {
    $sql = file_get_contents($migrationsDir . '/' . $file);
    if ($sql === false) {
        fwrite(STDERR, "Could not read migration: {$file}\n");
        exit(1);
    }

    try {
        $pdo->exec($sql);
        $record->execute(['migration' => $file]);
        fwrite(STDOUT, "Migrated: {$file}\n");
    } catch (PDOException $e) {
        fwrite(STDERR, "Failed migrating {$file}: {$e->getMessage()}\n");
        exit(1);
    }
}

fwrite(STDOUT, sprintf("Done. Applied %d migration(s).\n", count($pending)));
exit(0);
