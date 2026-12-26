<?php
declare(strict_types=1);

/** Database updates, shared by the installer, the admin dashboard and tools/migrate.php. */

function migration_files(string $migrationDir): array
{
    $files = array_merge(
        glob($migrationDir . DIRECTORY_SEPARATOR . '*.sql') ?: [],
        glob($migrationDir . DIRECTORY_SEPARATOR . '*.php') ?: []
    );
    sort($files, SORT_NATURAL);
    return $files;
}

/** @return string[] names of updates this database has not had yet */
function pending_migrations(mysqli $mysqli, string $migrationDir): array
{
    $names = array_map('basename', migration_files($migrationDir));
    return array_values(array_filter($names, function (string $name) use ($mysqli): bool {
        return !isMigrationApplied($mysqli, $name);
    }));
}

function runMigrations(mysqli $mysqli, string $migrationDir, array &$messages): void
{
    $files = migration_files($migrationDir);
    if (!$files) {
        throw new RuntimeException('No migration files found in migrations directory.');
    }

    foreach ($files as $filePath) {
        $migrationName = basename($filePath);
        if (isMigrationApplied($mysqli, $migrationName)) {
            $messages[] = 'Skipped already applied migration: ' . $migrationName;
            continue;
        }

        if (substr($migrationName, -4) === '.php') {
            $apply = require $filePath;
            $apply($mysqli);
        } else {
            runSqlMigration($mysqli, $filePath, $migrationName);
        }

        if (tableExists($mysqli, 'migrations')) {
            $stmt = $mysqli->prepare('INSERT INTO migrations (migration_name) VALUES (?)');
            if ($stmt) {
                $stmt->bind_param('s', $migrationName);
                $stmt->execute();
                $stmt->close();
            }
        }

        $messages[] = 'Applied migration: ' . $migrationName;
    }
}

function runSqlMigration(mysqli $mysqli, string $filePath, string $migrationName): void
{
    $sql = file_get_contents($filePath);
    if ($sql === false || trim($sql) === '') {
        throw new RuntimeException('Migration file is empty or unreadable: ' . $migrationName);
    }

    if (!$mysqli->multi_query($sql)) {
        throw new RuntimeException('Migration failed (' . $migrationName . '): ' . $mysqli->error);
    }

    do {
        if ($result = $mysqli->store_result()) {
            $result->free();
        }
    } while ($mysqli->more_results() && $mysqli->next_result());

    if ($mysqli->errno) {
        throw new RuntimeException('Migration execution error (' . $migrationName . '): ' . $mysqli->error);
    }
}

function tableExists(mysqli $mysqli, string $tableName): bool
{
    $safeTable = $mysqli->real_escape_string($tableName);
    $result = $mysqli->query("SHOW TABLES LIKE '{$safeTable}'");
    if (!$result) {
        return false;
    }
    $exists = $result->num_rows > 0;
    $result->free();
    return $exists;
}

function isMigrationApplied(mysqli $mysqli, string $migrationName): bool
{
    if (!tableExists($mysqli, 'migrations')) {
        return false;
    }
    $stmt = $mysqli->prepare('SELECT id FROM migrations WHERE migration_name = ? LIMIT 1');
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('s', $migrationName);
    $stmt->execute();
    $stmt->store_result();
    $applied = $stmt->num_rows > 0;
    $stmt->close();
    return $applied;
}
