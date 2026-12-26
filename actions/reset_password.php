<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();

$token = post_str('token');
$password = (string) ($_POST['password'] ?? '');

if (strlen($password) < 8) {
    flash('error', 'Use at least 8 characters for the new password.');
    redirect('reset_password.php?token=' . rawurlencode($token));
}

$tokenHash = hash('sha256', $token);
$mysqli = db();
$mysqli->begin_transaction();
try {
    // Claiming the link and checking it happen in one statement, so it can only be used once.
    $claim = $mysqli->prepare('UPDATE password_resets SET used_at = NOW() WHERE reset_token = ? AND used_at IS NULL AND expires_at > NOW()');
    $claim->bind_param('s', $tokenHash);
    $claim->execute();
    $claimed = $claim->affected_rows === 1;
    $claim->close();

    if (!$claimed) {
        $mysqli->rollback();
        flash('error', 'This reset link has expired or was already used. Ask for a new one.');
        redirect('forgot_password.php');
    }

    $stmt = $mysqli->prepare('SELECT id, user_type, user_id, email FROM password_resets WHERE reset_token = ? LIMIT 1');
    $stmt->bind_param('s', $tokenHash);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $userId = (int) $row['user_id'];
    $hash = password_hash($password, PASSWORD_BCRYPT);
    $table = $row['user_type'] === 'director' ? 'director_users' : 'tenant_users';
    $update = $mysqli->prepare('UPDATE ' . $table . ' SET password_hash = ?, updated_at = NOW() WHERE id = ?');
    $update->bind_param('si', $hash, $userId);
    $update->execute();
    $update->close();
    $mysqli->commit();
} catch (Throwable $exception) {
    $mysqli->rollback();
    throw $exception;
}

auth_clear_attempts('login', (string) $row['email']);
audit_log('auth', 'password_reset_complete', 'password_resets', (int) $row['id'], null, ['user_type' => $row['user_type'], 'user_id' => $userId]);
flash('success', 'Your password is changed. Sign in with the new one.');
redirect('login.php');
