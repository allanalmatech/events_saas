<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';

/** Shorthands for prepared statements, so every value goes in as a parameter. */

function db_statement(string $sql, array $params = []): mysqli_stmt
{
    $stmt = db()->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Query could not be prepared: ' . db()->error);
    }
    if ($params) {
        $types = '';
        foreach ($params as $value) {
            $types .= is_int($value) ? 'i' : 's';
        }
        $stmt->bind_param($types, ...$params);
    }
    if (!$stmt->execute()) {
        throw new RuntimeException('Query failed: ' . $stmt->error);
    }

    return $stmt;
}

function db_rows(string $sql, array $params = []): array
{
    $stmt = db_statement($sql, $params);
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $rows;
}

function db_row(string $sql, array $params = []): ?array
{
    return db_rows($sql, $params)[0] ?? null;
}

/** First column of the first row, or null. */
function db_value(string $sql, array $params = [])
{
    $row = db_row($sql, $params);
    return $row ? reset($row) : null;
}

/** Runs a write and returns the number of rows it changed. */
function db_run(string $sql, array $params = []): int
{
    $stmt = db_statement($sql, $params);
    $count = (int) $stmt->affected_rows;
    $stmt->close();

    return $count;
}

function db_insert(string $table, array $row): int
{
    $columns = implode(', ', array_keys($row));
    $marks = implode(', ', array_fill(0, count($row), '?'));
    $stmt = db_statement("INSERT INTO $table ($columns) VALUES ($marks)", array_values($row));
    $id = (int) $stmt->insert_id;
    $stmt->close();

    return $id;
}

/** Everything inside $work is saved together, or not at all. */
function db_transaction(callable $work)
{
    $mysqli = db();
    $mysqli->begin_transaction();
    try {
        $result = $work();
        $mysqli->commit();
        return $result;
    } catch (Throwable $exception) {
        $mysqli->rollback();
        throw $exception;
    }
}
