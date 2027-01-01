# Database scripts

Run these in order in **pgAdmin 4 → Query Tool**, connected to a database named `fintrack`:

| File | What it does |
|------|--------------|
| `01_schema.sql` | Creates the 6 tables (3NF) with primary keys, foreign keys, `UNIQUE`, `CHECK` constraints and indexes |
| `02_triggers.sql` | PL/pgSQL triggers: keep `accounts.balance` up to date, and stop a transaction from mixing two users' data |
| `03_views_functions.sql` | Views `monthly_summary` and `category_spending`, function `check_budget()`, procedure `transfer_money()` |
| `04_seed.sql` | Sample users, accounts, categories, transactions, budgets and goals (optional) |
| `05_audit.sql` | Append-only `audit_log` and the generic audit trigger on transactions, accounts and budgets |
| `06_roles.sql` | Roles `fintrack_app` (the website's login, least privilege) and `fintrack_report` (report views only) |
| `07_types.sql` | Object-relational types: DOMAIN `money_pkr` for every money column, ENUMs `account_kind` and `category_kind`. Changes the columns of an existing database, keeping its data, views and grants |
| `08_login_attempts.sql` | `login_attempts` table, `login_wait_seconds()` and `record_failed_login()`: 5 wrong passwords in 10 minutes from one computer means waiting 10 minutes |
| `09_recurring.sql` | Recurring transactions: ENUM `recurrence_kind`, table `recurring_transactions`, `transactions.recurring_id`, and `post_due_recurring()`, which posts every due date (month-end safe, catches up missed dates, `FOR UPDATE SKIP LOCKED`) |
| `10_reports.sql` | Materialized view `report_monthly_averages` (average per user, per month and category, over all users) and `refresh_reports(max_age)`, which rebuilds it with `REFRESH … CONCURRENTLY` |
| `11_indexes.sql` | Replaces `idx_txn_category` with `idx_txn_category_date (category_id, txn_date) INCLUDE (amount)`, chosen from the performance study |
| `12_committees.sql` | Committees (BC): members, rounds, payments and the one-time draw |
| `13_imports.sql` | SMS import: review inbox, forwarding keys, duplicates, add once |
| `14_email_codes.sql` | Emailed 6-digit codes for sign-up and forgotten passwords: `email_codes` (hashes only), `create_email_code()` (limits how often) and `check_email_code()` (10 minutes, one use, 5 wrong tries), plus `users.email_verified_at` and `users.session_version`. Existing users count as verified |
| `perf/generate.sql`, `perf/explain.sql` | The performance study: 285,000 fake transactions in a separate `fintrack_perf` database, and `EXPLAIN ANALYZE` of the website's queries with and without the indexes. Results: `docs/performance.md` |
| `demo/two_sessions_transfer.sql` | Class demo in two pgAdmin windows: two transfers at the same moment, first without a row lock (the account goes below zero), then with `transfer_money()` (the second one waits and is refused) |

`01_schema.sql` drops and recreates the tables, so running it again resets the database.

## Try these queries

```sql
-- balances are filled in by the trigger
SELECT account_name, balance FROM accounts WHERE user_id = 1;

-- income vs. expense this month
SELECT * FROM monthly_summary WHERE user_id = 1;

-- which budgets are over the limit?
SELECT * FROM check_budget(1, CURRENT_DATE);

-- move Rs 5,000 from HBL Bank to Cash as one atomic unit
CALL transfer_money(1, 2, 5000);

-- the audit log: who changed what (NULL = changed here in pgAdmin, not through the website)
SELECT action, table_name, old_data ->> 'amount' AS old_amount, new_data ->> 'amount' AS new_amount, changed_by_user_id
FROM audit_log ORDER BY audit_id DESC LIMIT 10;

-- see the roles at work
SET ROLE fintrack_report;
SELECT * FROM monthly_summary;     -- allowed
SELECT * FROM users;               -- permission denied
RESET ROLE;

-- the CHECK constraint rejects this
INSERT INTO transactions (account_id, category_id, amount) VALUES (1, 3, -50);

-- FinTrack's own types (07_types.sql)
SELECT enum_range(NULL::account_kind);          -- {bank,cash,wallet,card}
INSERT INTO accounts (user_id, account_name, account_type) VALUES (1, 'Gold', 'crypto');   -- invalid input value for enum
INSERT INTO transactions (account_id, category_id, amount) VALUES (1, 3, 1000000000);     -- refused by the money_pkr domain

-- is this computer waiting after too many wrong passwords? (0 = no)
SELECT COALESCE(login_wait_seconds('127.0.0.1'), 0);

-- recurring transactions: when is each rule next due, and post everything due now
SELECT description, frequency, next_run_date, is_active FROM recurring_transactions;
SELECT post_due_recurring();          -- returns how many transactions were added
SELECT recurring_date('2026-01-31', 'monthly', 1);   -- 2026-02-28: month ends never drift

-- FinTrack-wide averages (a materialized view: a stored snapshot), and rebuilding it
SELECT * FROM report_monthly_averages WHERE month = DATE_TRUNC('month', CURRENT_DATE) ORDER BY total DESC;
SELECT refresh_reports();             -- rebuild now; refresh_reports('1 day') only if older than a day
SELECT * FROM report_refreshes ORDER BY refresh_id DESC LIMIT 3;
```
