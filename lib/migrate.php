<?php
declare(strict_types=1);
// Applies migrations/NNN_name.sql in order, once each, and records them in schema_migrations.
require_once __DIR__ . '/../config/db.php';

/** @return list<string> names of the migrations applied by this run */
function run_migrations(): array {
    db()->exec('CREATE TABLE IF NOT EXISTS schema_migrations (name VARCHAR(100) PRIMARY KEY, applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)');
    $done = array_column(q_all('SELECT name FROM schema_migrations'), 'name');
    $files = glob(__DIR__ . '/../migrations/*.sql') ?: [];
    sort($files);
    $applied = [];
    foreach ($files as $file) {
        $name = basename($file, '.sql');
        if (in_array($name, $done, true)) continue;
        $sql = preg_replace('/^\s*--.*$/m', '', (string) file_get_contents($file));
        foreach (preg_split('/;\s*$/m', (string) $sql) ?: [] as $statement)
            if (trim($statement) !== '') db()->exec($statement);
        q('INSERT INTO schema_migrations (name) VALUES (?)', [$name]);
        $applied[] = $name;
    }
    return $applied;
}

/** Drops every table. Pilot data only: used by "seed.php --fresh" and the tests. */
function drop_all_tables(): void {
    db()->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach (db()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) db()->exec("DROP TABLE `$table`");
    db()->exec('SET FOREIGN_KEY_CHECKS=1');
}
