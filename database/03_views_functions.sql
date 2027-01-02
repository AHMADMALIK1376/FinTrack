-- =====================================================================
-- 03_views_functions.sql  -  reports used by the dashboard
-- =====================================================================

-- Income vs. expense per user per month
CREATE OR REPLACE VIEW monthly_summary AS
SELECT a.user_id,
       DATE_TRUNC('month', t.txn_date)::DATE                              AS month,
       COALESCE(SUM(t.amount) FILTER (WHERE c.type = 'income'),  0)       AS total_income,
       COALESCE(SUM(t.amount) FILTER (WHERE c.type = 'expense'), 0)       AS total_expense,
       COALESCE(SUM(t.amount) FILTER (WHERE c.type = 'income'),  0)
     - COALESCE(SUM(t.amount) FILTER (WHERE c.type = 'expense'), 0)       AS net_saving
FROM transactions t
JOIN accounts   a ON a.account_id  = t.account_id
JOIN categories c ON c.category_id = t.category_id
GROUP BY a.user_id, DATE_TRUNC('month', t.txn_date);

-- Total spent per expense category per month
CREATE OR REPLACE VIEW category_spending AS
SELECT c.user_id,
       c.category_id,
       c.name                                   AS category,
       DATE_TRUNC('month', t.txn_date)::DATE    AS month,
       SUM(t.amount)                            AS total_spent
FROM transactions t
JOIN categories c ON c.category_id = t.category_id
WHERE c.type = 'expense'
GROUP BY c.user_id, c.category_id, c.name, DATE_TRUNC('month', t.txn_date);

-- Budgets that are over the limit for a user in a given month (BUD-03).
-- Adds up only this user's budget categories for that one month (a date range, so the
-- index idx_txn_category_date is used). An earlier version joined category_spending, which
-- PostgreSQL computed for every user first: 146 ms instead of 1 ms on 285,000 transactions
-- (docs/performance.md).
CREATE OR REPLACE FUNCTION check_budget(p_user_id INT, p_month DATE)
RETURNS TABLE (category TEXT, limit_amount NUMERIC, spent NUMERIC, over_by NUMERIC) AS $$
    SELECT c.name::TEXT,
           b.limit_amount,
           s.spent,
           s.spent - b.limit_amount
    FROM budgets b
    JOIN categories c ON c.category_id = b.category_id
    CROSS JOIN LATERAL (
        SELECT COALESCE(SUM(t.amount), 0)::NUMERIC AS spent
        FROM transactions t
        WHERE t.category_id = b.category_id
          AND t.txn_date >= b.month
          AND t.txn_date <  b.month + INTERVAL '1 month'
    ) s
    WHERE b.user_id = p_user_id
      AND b.month   = DATE_TRUNC('month', p_month)::DATE
      AND s.spent > b.limit_amount;
$$ LANGUAGE sql STABLE;

-- Move money between two accounts of the same user as ONE unit of work.
-- Either both rows are written or neither is (atomic, ACC-04).
--
-- Two transfers at the same moment (DB-13): both account rows are locked with
-- SELECT ... FOR UPDATE before the balance is checked. A second transfer from
-- the same account waits until the first one commits, then sees the new
-- balance, so the account can never be overdrawn. The rows are always locked
-- in account_id order, so two opposite transfers (A to B and B to A) cannot
-- deadlock. See database/demo/two_sessions_transfer.sql.
-- Both rows of a transfer share the same transfer_id, so editing or deleting
-- one half can never throw off the total balance (ACC-04).
ALTER TABLE transactions ADD COLUMN IF NOT EXISTS transfer_id UUID;
CREATE INDEX IF NOT EXISTS idx_txn_transfer_id ON transactions (transfer_id) WHERE transfer_id IS NOT NULL;

CREATE OR REPLACE PROCEDURE transfer_money(
    p_from_account INT, p_to_account INT, p_amount NUMERIC, p_note VARCHAR DEFAULT 'Transfer')
LANGUAGE plpgsql AS $$
DECLARE
    v_user        INT;
    v_balance     NUMERIC;
    v_out         INT;
    v_in          INT;
    v_transfer_id UUID := gen_random_uuid();
BEGIN
    IF p_amount IS NULL OR p_amount <= 0 THEN
        RAISE EXCEPTION 'The transfer amount must be greater than zero';
    END IF;
    IF p_from_account = p_to_account THEN
        RAISE EXCEPTION 'Choose two different accounts';
    END IF;

    -- lock both rows, lowest id first; waits here if another transfer holds them
    PERFORM 1 FROM accounts
     WHERE account_id IN (p_from_account, p_to_account)
     ORDER BY account_id
       FOR UPDATE;

    SELECT user_id, balance INTO v_user, v_balance FROM accounts WHERE account_id = p_from_account;
    IF v_user IS NULL OR v_user IS DISTINCT FROM (SELECT user_id FROM accounts WHERE account_id = p_to_account) THEN
        RAISE EXCEPTION 'Both accounts must exist and belong to the same user';
    END IF;
    IF v_balance < p_amount THEN
        RAISE EXCEPTION 'Not enough balance for this transfer';
    END IF;

    -- get or create the two "Transfer" categories for this user
    INSERT INTO categories (user_id, name, type) VALUES (v_user, 'Transfer', 'expense')
        ON CONFLICT (user_id, name, type) DO NOTHING;
    INSERT INTO categories (user_id, name, type) VALUES (v_user, 'Transfer', 'income')
        ON CONFLICT (user_id, name, type) DO NOTHING;
    SELECT category_id INTO v_out FROM categories WHERE user_id = v_user AND name = 'Transfer' AND type = 'expense';
    SELECT category_id INTO v_in  FROM categories WHERE user_id = v_user AND name = 'Transfer' AND type = 'income';

    INSERT INTO transactions (account_id, category_id, amount, description, transfer_id)
    VALUES (p_from_account, v_out, p_amount, p_note, v_transfer_id),
           (p_to_account,   v_in,  p_amount, p_note, v_transfer_id);
END;
$$;
