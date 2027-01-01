<?php
/**
 * The 6-digit codes FinTrack emails (AUTH-05 forgot password, AUTH-06 verify email).
 * The rules (10 minutes, one use, 5 wrong tries, how often) are in database/14_email_codes.sql.
 */
declare(strict_types=1);

const RESET_PASSWORD = 'reset_password';
const VERIFY_EMAIL = 'verify_email';

/**
 * What the database stores instead of the code. There are only a million 6-digit codes, so a plain
 * hash could be undone by trying them all; this one also needs JWT_SECRET, which is not in the database.
 */
function email_code_hash(string $email, string $purpose, string $code): string
{
    return hash_hmac('sha256', "email-code|$purpose|$email|$code", jwt_secret());
}

/** Makes and saves a new code for this email, or refuses (429) when codes are asked for too often. */
function new_email_code(string $email, string $purpose): string
{
    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $wait = (int) query_one('SELECT create_email_code(?, ?, ?, CAST(? AS inet)) AS seconds',
        [$email, $purpose, email_code_hash($email, $purpose, $code), client_ip()])['seconds'];
    if ($wait > 0) {
        $minutes = (int) ceil($wait / 60);
        throw new ApiError(429, 'You can ask for another code in '
            . ($wait <= 60 ? "$wait second" . ($wait === 1 ? '.' : 's.') : "$minutes minutes."));
    }
    return $code;
}

/** Emails the code. Returns false when the email could not be sent. */
function send_email_code(string $email, string $purpose, string $code): bool
{
    // the user's name is left out on purpose: anyone can type any name and email at sign-up,
    // and FinTrack must not deliver their text to a stranger
    [$subject, $why] = $purpose === RESET_PASSWORD
        ? ['Your FinTrack password reset code', 'Use this code to choose a new FinTrack password:']
        : ['Your FinTrack email code', 'Use this code to confirm your email address for FinTrack:'];
    return send_mail($email, $subject, "$why\n\n$code\n\nIt works for 10 minutes, once. Never share it with anyone.\n"
        . "If you didn't ask for it, you can ignore this email.");
}

/** Is there a code for this email that still works? */
function has_live_code(string $email, string $purpose): bool
{
    $row = query_one('SELECT used_at IS NULL AND wrong_attempts < 5 AND expires_at > NOW() AS live
        FROM email_codes WHERE email = ? AND purpose = ? ORDER BY code_id DESC LIMIT 1', [$email, $purpose]);
    return (bool) ($row['live'] ?? false);
}

/**
 * Checks the code and, when it is right, runs $work in the same database transaction:
 * the code is used up and the change is made together, or neither happens.
 * A wrong try is saved too, which is why the error is thrown only after the transaction.
 */
function with_email_code(string $email, string $purpose, string $code, callable $work): mixed
{
    $code = preg_replace('/\s/', '', $code);
    if (!preg_match('/^\d{6}$/', $code)) {
        throw new ApiError(400, 'Enter the 6-digit code from the email.');
    }
    [$status, $result] = in_transaction(null, function () use ($email, $purpose, $code, $work) {
        $status = query_one('SELECT check_email_code(?, ?, ?) AS status',
            [$email, $purpose, email_code_hash($email, $purpose, $code)])['status'];
        return [$status, $status === 'ok' ? $work() : null];
    });
    if ($status !== 'ok') {
        throw new ApiError(400, [
            'wrong' => 'That code isn’t right. Use the code from the newest email.',
            'blocked' => 'Too many wrong tries. Ask for a new code.',
            'expired' => 'That code has expired. Ask for a new one.',
            'used' => 'That code has already been used. Ask for a new one.',
            'none' => 'There is no code for this email. Ask for a new one.',
        ][$status]);
    }
    return $result;
}
