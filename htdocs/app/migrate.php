<?php
declare(strict_types=1);

// Schema upgrades. migrations/NNN_name.sql files are the only schema source and are applied in order.
// A stamp file in storage/ remembers the newest applied version, so normal requests skip the database check.
// Never edit a migration that has already run; add the next numbered file instead.

function migration_files(): array
{
    $files = glob(__DIR__ . '/migrations/*.sql') ?: [];
    sort($files);
    $byVersion = [];
    foreach ($files as $file) {
        if (preg_match('/^(\d+)_/', basename($file), $match)) {
            $byVersion[(int) $match[1]] = $file;
        }
    }
    return $byVersion;
}

function db_migrate(): void
{
    $files = migration_files();
    if (!$files) {
        return;
    }
    $newest = max(array_keys($files));
    $stampFile = __DIR__ . '/storage/schema_version';
    if (is_file($stampFile) && (int) trim((string) file_get_contents($stampFile)) === $newest) {
        return;
    }

    db_value("SELECT GET_LOCK('ca_migrate', 20)");
    try {
        db()->exec('CREATE TABLE IF NOT EXISTS ca_schema (version INT NOT NULL PRIMARY KEY, applied_at BIGINT NOT NULL) ENGINE=InnoDB');
        $applied = array_map('intval', array_column(db_all('SELECT version FROM ca_schema'), 'version'));
        foreach ($files as $version => $file) {
            if (in_array($version, $applied, true)) {
                continue;
            }
            foreach (sql_statements((string) file_get_contents($file)) as $statement) {
                db()->exec($statement);
            }
            db_exec('INSERT INTO ca_schema (version, applied_at) VALUES (?, ?)', [$version, now_ms()]);
        }
    } finally {
        db_value("SELECT RELEASE_LOCK('ca_migrate')");
    }
    @file_put_contents($stampFile, (string) $newest);
}

/** Splits a migration file into statements (no semicolons inside strings in these files). */
function sql_statements(string $sql): array
{
    $withoutComments = preg_replace('/^\s*--.*$/m', '', $sql);
    return array_values(array_filter(array_map('trim', explode(';', (string) $withoutComments)), 'strlen'));
}
