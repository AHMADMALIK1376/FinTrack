<?php
/**
 * PHP session helper (AUTH-04): keeps website users logged in with an HttpOnly
 * session cookie while the Android app continues to use Bearer tokens.
 */
declare(strict_types=1);

const SESSION_LIFETIME = 7 * 24 * 3600;   // 7 days, matching the JWT lifetime and "Keep me logged in"

function session_is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function session_cookie_params(bool $remember): array
{
    return [
        'lifetime' => $remember ? SESSION_LIFETIME : 0,
        'path' => '/',
        'domain' => '',
        'secure' => session_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ];
}

/** Configures cookie options and starts the PHP session if it isn't already active. */
function session_begin(bool $remember = false): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    ini_set('session.gc_maxlifetime', (string) SESSION_LIFETIME);
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params(session_cookie_params($remember));
    session_start();
}

/** Stores the logged-in user in a freshly regenerated session, then releases the session lock. */
function session_set_user(array $user, bool $remember): void
{
    session_begin($remember);
    session_regenerate_id(true);
    $_SESSION['user'] = [
        'id' => (int) $user['user_id'],
        'name' => $user['full_name'],
        'email' => $user['email'],
        'version' => (int) $user['session_version'],
    ];
    session_write_close();
}

/** Reads the user from the current session cookie (if any) without holding the session file lock. */
function session_user(): ?array
{
    if (!isset($_COOKIE[session_name()])) {
        return null;
    }
    ini_set('session.gc_maxlifetime', (string) SESSION_LIFETIME);
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params(session_cookie_params(false));
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start(['read_and_close' => true]);
    }
    $user = $_SESSION['user'] ?? null;
    return is_array($user) && isset($user['id']) ? $user : null;
}

/** Empties $_SESSION, expires the cookie in the browser, and destroys the session on the server. */
function session_destroy_user(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        if (!isset($_COOKIE[session_name()])) {
            return;
        }
        session_begin(false);
    }
    $_SESSION = [];
    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 3600,
        'path' => $params['path'] ?: '/',
        'domain' => $params['domain'] ?? '',
        'secure' => (bool) $params['secure'],
        'httponly' => (bool) $params['httponly'],
        'samesite' => $params['samesite'] ?: 'Lax',
    ]);
    session_destroy();
}
