<?php
/**
 * Sign out: records a logout event in user_login_logs, clears the session and
 * returns to the login page.
 */

require_once __DIR__ . '/includes/bootstrap.php';

$user = current_user();

if ($user !== null) {
    auth_record_event('logout', (string)$user['username'], (int)$user['id']);
}

auth_logout();
flash('success', 'You have been signed out.');
redirect('login.php');
