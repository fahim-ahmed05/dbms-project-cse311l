<?php
/**
 * Sign out: records a logout event in user_login_logs, clears the session and
 * returns to the login page. POST + CSRF only, so a GET link cannot log users
 * out (and a cross-site image cannot end somebody's shift).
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
    auth_record_event('logout', (string)$user['username'], (int)$user['id']);
}

auth_logout();
flash('success', 'You have been signed out.');
redirect('login.php');
