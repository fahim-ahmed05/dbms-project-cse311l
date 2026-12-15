<?php
/**
 * Sign out: records a logout event in user_login_logs, clears the session and
 * returns to the login page. POST + CSRF only, so a GET link cannot log users out.
 */

require_once __DIR__ . '/includes/bootstrap.php';

if (!is_post()) {
    redirect(is_logged_in() ? 'index.php' : 'login.php');
}

if (!verify_csrf()) {
    flash('error', 'Security token expired. Please try again.');
    redirect(is_logged_in() ? 'index.php' : 'login.php');
}

$user = current_user();

if ($user !== null) {
    try {
        db_logs()->prepare(
            'INSERT INTO user_login_logs (user_id, username, event_type, ip_address, user_agent)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([
            $user['id'],
            $user['username'],
            'logout',
            client_ip(),
            client_user_agent(),
        ]);
    } catch (Throwable $ignored) {
        // Do not block sign-out if audit logging fails.
    }
}

auth_logout();
flash('success', 'You have been signed out.');
redirect('login.php');
