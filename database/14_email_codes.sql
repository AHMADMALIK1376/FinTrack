-- =====================================================================
-- 14_email_codes.sql  -  emailed 6-digit codes (AUTH-05, AUTH-06)
--
-- Used for two things: resetting a forgotten password, and checking that a
-- new user's email address is really theirs.
--
--   users.email_verified_at   when the user proved the email is theirs (NULL = not yet)
--   users.session_version     goes up by 1 after a password reset; every log-in remembers
--                             the number it started with, so older log-ins stop working
--   email_codes               one row per code asked for. The code itself is never stored,
--                             only a keyed hash made by the website.
--
-- A code works for 10 minutes, once, and stops after 5 wrong tries. Only the newest
-- code for an email counts. Codes can be asked for once a minute and 5 times an hour
-- per email, and 20 times an hour per IP address.
--
-- A row is saved even when the email has no FinTrack account (nothing is sent then), so
-- the website answers the same way for every email and does not reveal who has an account.
--
-- Run as the postgres (admin) user, after 01 - 13, BEFORE starting the new website code.
-- Safe to run again: users stay as they are, waiting codes are cleared.
-- =====================================================================

-- Everyone who already has an account counts as verified. This happens only the first
-- time, when the column is added, so a second run can't verify new users by accident.
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                   WHERE table_schema = 'public' AND table_name = 'users' AND column_name = 'email_verified_at') THEN
        ALTER TABLE users ADD COLUMN email_verified_at TIMESTAMPTZ;
        UPDATE users SET email_verified_at = NOW();
    END IF;
END
$$;
ALTER TABLE users ADD COLUMN IF NOT EXISTS session_version INT NOT NULL DEFAULT 1;

DROP TABLE IF EXISTS email_codes;

CREATE TABLE email_codes (
    code_id         BIGSERIAL    PRIMARY KEY,
    email           VARCHAR(150) NOT NULL,      -- not a foreign key: it may have no account (see above)
    purpose         VARCHAR(20)  NOT NULL CHECK (purpose IN ('reset_password', 'verify_email')),
    code_hash       CHAR(64)     NOT NULL,
    ip_address      INET         NOT NULL,      -- who asked, for the limit per IP
    created_at      TIMESTAMPTZ  NOT NULL DEFAULT NOW(),
    expires_at      TIMESTAMPTZ  NOT NULL DEFAULT NOW() + INTERVAL '10 minutes',
    wrong_attempts  INT          NOT NULL DEFAULT 0 CHECK (wrong_attempts BETWEEN 0 AND 5),
    used_at         TIMESTAMPTZ
);
CREATE INDEX idx_email_codes_email ON email_codes (email, created_at);
CREATE INDEX idx_email_codes_ip    ON email_codes (ip_address, created_at);

COMMENT ON TABLE email_codes IS 'Emailed 6-digit codes, as hashes: 10 minutes, one use, 5 wrong tries (AUTH-05, AUTH-06).';

-- ---------------------------------------------------------------------
-- Saves a new code. Returns 0 when saved, or how many seconds to wait when a limit is reached.
-- ---------------------------------------------------------------------
CREATE OR REPLACE FUNCTION create_email_code(p_email VARCHAR, p_purpose VARCHAR, p_code_hash CHAR, p_ip INET)
RETURNS INT
LANGUAGE plpgsql AS $$
DECLARE
    v_until TIMESTAMPTZ;      -- the moment the last of the three limits is over
BEGIN
    -- one at a time, so two requests at the same moment can't both slip under a limit
    PERFORM pg_advisory_xact_lock(hashtext('create_email_code'));
    DELETE FROM email_codes WHERE created_at < NOW() - INTERVAL '1 day';

    SELECT GREATEST(
        (SELECT MAX(created_at) + INTERVAL '1 minute' FROM email_codes WHERE email = p_email),
        -- the 5th newest code in the last hour: when it is an hour old, there is room again
        (SELECT created_at + INTERVAL '1 hour' FROM email_codes
         WHERE email = p_email AND created_at > NOW() - INTERVAL '1 hour'
         ORDER BY created_at DESC OFFSET 4 LIMIT 1),
        (SELECT created_at + INTERVAL '1 hour' FROM email_codes
         WHERE ip_address = p_ip AND created_at > NOW() - INTERVAL '1 hour'
         ORDER BY created_at DESC OFFSET 19 LIMIT 1)
    ) INTO v_until;
    IF v_until > NOW() THEN
        RETURN CEIL(EXTRACT(EPOCH FROM v_until - NOW()))::INT;
    END IF;

    INSERT INTO email_codes (email, purpose, code_hash, ip_address) VALUES (p_email, p_purpose, p_code_hash, p_ip);
    RETURN 0;
END;
$$;

-- ---------------------------------------------------------------------
-- Checks a typed code against the newest one for this email and purpose, and uses it up.
-- Returns 'ok', 'wrong', 'blocked' (5 wrong tries), 'expired', 'used' or 'none' (never asked).
-- It returns a word instead of raising an error, because an error would also undo the
-- count of wrong tries.
-- ---------------------------------------------------------------------
CREATE OR REPLACE FUNCTION check_email_code(p_email VARCHAR, p_purpose VARCHAR, p_code_hash CHAR)
RETURNS TEXT
LANGUAGE plpgsql AS $$
DECLARE
    c email_codes%ROWTYPE;
BEGIN
    -- the row lock makes guesses at the same moment wait for each other, so each one is counted
    SELECT * INTO c FROM email_codes
    WHERE email = p_email AND purpose = p_purpose
    ORDER BY code_id DESC LIMIT 1
    FOR UPDATE;

    IF c.code_id IS NULL       THEN RETURN 'none';    END IF;
    IF c.used_at IS NOT NULL   THEN RETURN 'used';    END IF;
    IF c.wrong_attempts >= 5   THEN RETURN 'blocked'; END IF;
    IF c.expires_at <= NOW()   THEN RETURN 'expired'; END IF;

    IF c.code_hash <> p_code_hash THEN
        UPDATE email_codes SET wrong_attempts = wrong_attempts + 1 WHERE code_id = c.code_id;
        RETURN CASE WHEN c.wrong_attempts + 1 >= 5 THEN 'blocked' ELSE 'wrong' END;
    END IF;

    UPDATE email_codes SET used_at = NOW() WHERE code_id = c.code_id;
    RETURN 'ok';
END;
$$;

-- ---------------------------------------------------------------------
-- Permissions for the website's account: only these three columns of users can be changed
-- ---------------------------------------------------------------------
GRANT UPDATE (password_hash, email_verified_at, session_version) ON users TO fintrack_app;
GRANT SELECT, INSERT, UPDATE, DELETE ON email_codes TO fintrack_app;
GRANT USAGE ON SEQUENCE email_codes_code_id_seq TO fintrack_app;
GRANT EXECUTE ON FUNCTION create_email_code(VARCHAR, VARCHAR, CHAR, INET) TO fintrack_app;
GRANT EXECUTE ON FUNCTION check_email_code(VARCHAR, VARCHAR, CHAR) TO fintrack_app;
