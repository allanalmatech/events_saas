<?php
declare(strict_types=1);

/**
 * Create a Director account from the command line, when the installer is not used:
 *   php tools/create_director.php <email> "<full name>"
 * The password is read from standard input so that it stays out of the shell history.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/db.php';

$email = trim((string) ($argv[1] ?? ''));
$name = trim((string) ($argv[2] ?? 'System Director'));
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, 'Usage: php tools/create_director.php <email> "<full name>"' . PHP_EOL);
    exit(1);
}

fwrite(STDERR, 'Password (at least 8 characters): ');
$password = rtrim((string) fgets(STDIN), "\r\n");
if (strlen($password) < 8) {
    fwrite(STDERR, PHP_EOL . 'The password must be at least 8 characters.' . PHP_EOL);
    exit(1);
}

$stmt = db()->prepare('SELECT id FROM director_users WHERE email = ? LIMIT 1');
$stmt->bind_param('s', $email);
$stmt->execute();
$stmt->store_result();
if ($stmt->num_rows > 0) {
    fwrite(STDERR, PHP_EOL . 'A Director with this email already exists.' . PHP_EOL);
    exit(1);
}
$stmt->close();

$hash = password_hash($password, PASSWORD_BCRYPT);
$stmt = db()->prepare('INSERT INTO director_users (full_name, email, password_hash, status) VALUES (?, ?, ?, "active")');
$stmt->bind_param('sss', $name, $email, $hash);
$stmt->execute();
echo PHP_EOL . 'Director account created.' . PHP_EOL;
