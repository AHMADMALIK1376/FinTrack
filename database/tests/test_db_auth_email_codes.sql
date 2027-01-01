-- AUTH-05, AUTH-06: email_codes, create_email_code(), check_email_code(), and what the website may change in users.
BEGIN;
SET LOCAL ROLE fintrack_app;
DO $$
DECLARE
    good CHAR(64) := REPEAT('a', 64);
    bad  CHAR(64) := REPEAT('b', 64);
BEGIN
    ASSERT create_email_code('codes@test.pk', 'reset_password', good, '10.9.9.9') = 0, 'AUTH-05 the first code is saved';
    ASSERT create_email_code('codes@test.pk', 'reset_password', good, '10.9.9.9') BETWEEN 1 AND 60, 'AUTH-05 a second code must wait a minute';
    RAISE NOTICE 'PASS AUTH-05 codes can be asked for once a minute';

    ASSERT check_email_code('codes@test.pk', 'verify_email', good) = 'none', 'AUTH-06 a reset code must not verify an email';
    ASSERT check_email_code('codes@test.pk', 'reset_password', bad) = 'wrong', 'AUTH-05 a wrong code is refused';
    ASSERT check_email_code('codes@test.pk', 'reset_password', good) = 'ok', 'AUTH-05 the right code is accepted';
    ASSERT check_email_code('codes@test.pk', 'reset_password', good) = 'used', 'AUTH-05 a code works once';
    RAISE NOTICE 'PASS AUTH-05 a code is checked by purpose and works once';

    UPDATE email_codes SET used_at = NULL, expires_at = NOW() WHERE email = 'codes@test.pk';
    ASSERT check_email_code('codes@test.pk', 'reset_password', good) = 'expired', 'AUTH-05 an old code is refused';
    UPDATE email_codes SET expires_at = NOW() + INTERVAL '1 minute', wrong_attempts = 5 WHERE email = 'codes@test.pk';
    ASSERT check_email_code('codes@test.pk', 'reset_password', good) = 'blocked', 'AUTH-05 5 wrong tries stop a code';
    RAISE NOTICE 'PASS AUTH-05 expired codes and codes with 5 wrong tries are refused';

    ASSERT has_column_privilege('fintrack_app', 'users', 'password_hash', 'UPDATE'), 'AUTH-05 the website can save a new password';
    ASSERT NOT has_column_privilege('fintrack_app', 'users', 'email', 'UPDATE'), 'DB-10 the website cannot change an email';
    RAISE NOTICE 'PASS DB-10 fintrack_app can change only the columns it needs in users';
END
$$;
ROLLBACK;
