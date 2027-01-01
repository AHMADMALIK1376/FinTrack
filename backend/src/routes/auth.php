<?php
/** Sign-up, log-in, email verification and forgotten passwords (AUTH-01 – AUTH-06, SEC-05). Passwords are stored only as bcrypt hashes. */
declare(strict_types=1);

/**
 * POST /api/auth/register  { full_name, email, password }
 * Creates the account and emails a code. The user is logged in only after auth_verify_email().
 */
function auth_register(): void
{
    $body = request_body();
    $name = trim((string) field($body, 'full_name'));
    $email = strtolower(trim((string) field($body, 'email')));
    $password = (string) field($body, 'password');
    if ($name === '' || $email === '' || strlen($password) < 6) {
        throw new ApiError(400, 'Name, email and a password of at least 6 characters are required.');
    }
    if (strlen($email) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new ApiError(400, 'Please enter a valid email address.');
    }
    mail_require_settings();
    if (query_one('SELECT 1 FROM users WHERE email = ?', [$email]) !== null) {
        throw new ApiError(409, 'An account with this email already exists.');
    }
    $code = new_email_code($email, VERIFY_EMAIL);   // before the account, so the limits also slow down mass sign-ups
    try {
        in_transaction(null, function () use ($name, $email, $password) {
            $user = query_one(
                'INSERT INTO users (full_name, email, password_hash) VALUES (?, ?, ?) RETURNING user_id',
                [$name, $email, password_hash($password, PASSWORD_BCRYPT, ['cost' => 10])]);
            // DB-09: the starter account below is logged as created by the new user
            query("SELECT set_config('app.user_id', ?, true)", [(string) $user['user_id']]);
            $id = $user['user_id'];
            query("INSERT INTO categories (user_id, name, type) VALUES
                (?, 'Salary', 'income'), (?, 'Other Income', 'income'), (?, 'Opening Balance', 'income'),
                (?, 'Food', 'expense'), (?, 'Rent', 'expense'), (?, 'Transport', 'expense'),
                (?, 'Bills', 'expense'), (?, 'Shopping', 'expense'), (?, 'Health', 'expense')", array_fill(0, 9, $id));
            query("INSERT INTO accounts (user_id, account_name, account_type) VALUES (?, 'Cash', 'cash')", [$id]);
        });
    }
    catch (PDOException $error) {
        if (($error->errorInfo[0] ?? '') === '23505') {
            throw new ApiError(409, 'An account with this email already exists.');
        }
        throw $error;
    }
    json_response(['needs_verification' => true, 'email' => $email, 'code_sent' => send_email_code($email, VERIFY_EMAIL, $code)], 201);
}

/** Starts the log-in (website session and app token) and answers with the user. */
function start_login(array $user, bool $remember): void
{
    session_set_user($user, $remember);
    json_response(['token' => jwt_sign($user), 'user' => [
        'user_id' => $user['user_id'], 'full_name' => $user['full_name'], 'email' => $user['email'],
    ]]);
}

/** POST /api/auth/login  { email, password } */
function auth_login(): void
{
    $body = request_body();
    $email = strtolower(trim((string) field($body, 'email')));
    $ip = client_ip();

    // SEC-05: after 5 wrong passwords in 10 minutes, this computer must wait (database/08_login_attempts.sql)
    $wait = (int) (query_one('SELECT login_wait_seconds(CAST(? AS inet)) AS seconds', [$ip])['seconds'] ?? 0);
    if ($wait > 0) {
        $minutes = (int) ceil($wait / 60);
        throw new ApiError(429, 'Too many wrong passwords from this computer. Please try again in '
            . $minutes . ($minutes === 1 ? ' minute.' : ' minutes.'));
    }

    $user = query_one('SELECT * FROM users WHERE email = ?', [$email]);
    // the same message whether the email or the password is wrong, so emails can't be guessed
    if ($user === null || !password_verify((string) field($body, 'password'), $user['password_hash'])) {
        execute('CALL record_failed_login(CAST(? AS inet), ?)', [$ip, $email]);
        throw new ApiError(401, 'Wrong email or password.');
    }
    // AUTH-06: the password is right, but the email isn't verified yet: the page asks for the code
    if ($user['email_verified_at'] === null) {
        send_code_if_needed($email);
        json_response(['error' => 'Please verify your email first. Enter the code we emailed you.',
            'needs_verification' => true, 'email' => $email], 403);
        return;
    }
    // TXN-07: post this user's recurring transactions that came due since the last visit
    post_due_for((int) $user['user_id']);
    start_login($user, (bool) ($body['remember'] ?? false));
}

/** Logging in while unverified: emails a new code only when the last one no longer works. */
function send_code_if_needed(string $email): void
{
    if (has_live_code($email, VERIFY_EMAIL)) {
        return;
    }
    try {
        mail_require_settings();
        send_email_code($email, VERIFY_EMAIL, new_email_code($email, VERIFY_EMAIL));
    }
    catch (ApiError) {
        // too soon for another code: the page has a "Send a new code" button
    }
}

/** POST /api/auth/verify-email  { email, code, remember }: marks the email as verified and logs in. */
function auth_verify_email(): void
{
    $body = request_body();
    $email = strtolower(trim((string) field($body, 'email')));
    $user = with_email_code($email, VERIFY_EMAIL, (string) field($body, 'code'), fn () => query_one(
        'UPDATE users SET email_verified_at = COALESCE(email_verified_at, NOW()) WHERE email = ? RETURNING *', [$email]));
    if ($user === null) {
        throw new ApiError(400, 'That code isn’t right. Use the code from the newest email.');
    }
    start_login($user, (bool) ($body['remember'] ?? true));
}

/** POST /api/auth/resend-code  { email }: a new sign-up code. */
function auth_resend_code(): void
{
    email_code_request(VERIFY_EMAIL);
}

/** POST /api/auth/forgot-password  { email }: emails a code for choosing a new password. */
function auth_forgot_password(): void
{
    email_code_request(RESET_PASSWORD);
}

/** Both "send me a code" routes. The answer is the same whether or not the email has an account. */
function email_code_request(string $purpose): void
{
    $email = strtolower(trim((string) field(request_body(), 'email')));
    if (strlen($email) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new ApiError(400, 'Please enter a valid email address.');
    }
    mail_require_settings();
    $code = new_email_code($email, $purpose);
    $user = query_one('SELECT email_verified_at FROM users WHERE email = ?', [$email]);
    if ($user !== null && ($purpose === RESET_PASSWORD || $user['email_verified_at'] === null)) {
        send_email_code($email, $purpose, $code);   // a failure is logged, not shown: it would reveal the account
    }
    json_response(['message' => 'If this email needs a code, it is on its way.']);
}

/** POST /api/auth/reset-password  { email, code, password } */
function auth_reset_password(): void
{
    $body = request_body();
    $email = strtolower(trim((string) field($body, 'email')));
    $password = (string) field($body, 'password');
    if (strlen($password) < 6) {
        throw new ApiError(400, 'Your new password needs at least 6 characters.');
    }
    with_email_code($email, RESET_PASSWORD, (string) field($body, 'code'), function () use ($email, $password) {
        // the code came from their inbox, so the email is verified too; session_version ends all older log-ins
        query('UPDATE users SET password_hash = ?, session_version = session_version + 1,
                   email_verified_at = COALESCE(email_verified_at, NOW()) WHERE email = ?',
            [password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]), $email]);
        // the wrong passwords typed before the reset no longer count (SEC-05), so they can log in straight away
        query('DELETE FROM login_attempts WHERE email = ?', [$email]);
    });
    json_response(['message' => 'Your password has been changed. Log in with the new one.']);
}

/** POST /api/auth/logout: destroys the PHP session and clears its cookie. */
function auth_logout(): void
{
    session_destroy_user();
    no_content();
}
