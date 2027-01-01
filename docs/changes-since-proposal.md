# What changed since the proposal

The proposal ([FinTrack_ADBMS_Lab_Proposal.pdf](FinTrack_ADBMS_Lab_Proposal.pdf), 16 November 2026) is kept exactly as it was submitted.
FinTrack has grown since then. This note lists what is different now, and why.

## Tools (proposal, section 6)

| Part | Proposal | Now | Why |
|------|----------|-----|-----|
| Back end | Node.js with Express, `pg` library | PHP 8 without a framework, PDO (`pdo_pgsql`) | So the same project can also be used in our Web Engineering course. The website and the database scripts did not have to change. Node.js is now used only to run the tests and build the Android app. |
| Charts | Chart.js | Drawn with plain HTML and CSS | The website was rebuilt to a new design whose charts don't need a library. |

PostgreSQL, pgAdmin 4, HTML, CSS, JavaScript and Bootstrap 5 are the same as in the proposal.
The proposal's note about "one language (JavaScript)" no longer applies: the pages use JavaScript and the server uses PHP.

## Database (proposal, section 5)

The six proposed tables are all still there. Fourteen were added, so there are now **20 tables**:

| Added for | New tables | Why |
|-----------|------------|-----|
| Audit log | `audit_log` | To see who changed what and when, even after a row is deleted |
| Log-in limit | `login_attempts` | To stop password guessing: 5 wrong passwords in 10 minutes means waiting |
| Emailed codes | `email_codes` | To check that a new user's email is theirs, and to let users reset a forgotten password |
| Recurring transactions | `recurring_transactions` | So rent and other repeating items don't have to be typed in every time |
| Report averages | `report_refreshes` | To know when the stored averages were last rebuilt, so this happens at most once a day |
| Committees (BC) | `committees`, `committee_members`, `committee_rounds`, `committee_payments`, `committee_events` | To run a committee with family and friends, with fairness rules kept by the database |
| SMS import | `sms_keys`, `imported_messages`, `import_provider_accounts`, `import_counterparty_categories` | To turn payment SMS into transactions without typing them in |

The proposed trigger, views, `check_budget()`, indexes and all-or-nothing transfers were built. Beyond the proposal, the database also has
its own data types, roles with limited rights, row locks for transfers made at the same moment, a materialized view, and a
[performance study](performance.md). That study also led to one changed index: `transactions(category_id)` became
`transactions(category_id, txn_date)` with the amount included.

## Features (proposal, section 3)

Added beyond the six proposed modules:

- Recurring transactions, committees (BC) and SMS import, as above
- Email verification at sign-up and a forgot password page, both with a 6-digit code sent by email
- A Reports page for the whole year, and an Activity list of past changes
- An Android app, so payment SMS can be sent to FinTrack automatically
- Hosting settings, so FinTrack can run online and not only on our laptops
- A PHP session keeps website users logged in, as the Web Technologies Lab asks. The Android app uses a login token.

**Not built yet:** the proposal says users can update their profile. That is still to do
([#47](https://github.com/AHMADMALIK1376/FinTrack/issues/47)).

## Diagrams

The pictures inside the PDF show the original plan. The current ones are
[er-diagram.png](diagrams/er-diagram.png) (all 20 tables) and [flow-diagram.png](diagrams/flow-diagram.png).
Each picture is made from the `.dot` file next to it with [Graphviz](https://graphviz.org/); the command is at the top of the file.
