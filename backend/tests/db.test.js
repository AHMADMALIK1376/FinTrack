// Runs every database test in database/tests/ (rules DB-01 – DB-07, AUTH-02, ACC-01, ACC-04, BUD-01, BUD-03, GOAL-02, RPT-01).
// Also checks DB-08: the scripts can be run twice in a row without errors.
const { test, before } = require('node:test');
const assert = require('node:assert');
const fs = require('fs');
const path = require('path');
const { resetDatabase, runSqlFile, adminQuery, appClient, DATABASE_DIR } = require('./setup');

before(async () => {
  await resetDatabase();
});

test('DB-08 database scripts can be run again on an existing database', async () => {
  await resetDatabase();
});

test('DB-10 re-running 06_roles.sql on a full database keeps later tables accessible', async () => {
  await adminQuery(fs.readFileSync(path.join(DATABASE_DIR, '06_roles.sql'), 'utf8'));
  const client = await appClient();
  try {
    for (const table of [
      'login_attempts',
      'recurring_transactions',
      'report_refreshes',
      'report_monthly_averages',
      'committees',
      'committee_members',
      'committee_rounds',
      'committee_payments',
      'committee_events',
      'committee_round_status',
      'sms_keys',
      'imported_messages',
      'import_provider_accounts',
      'import_counterparty_categories',
    ]) {
      await client.query(`SELECT 1 FROM ${table} LIMIT 0`);
    }
    await assert.rejects(() => client.query('DELETE FROM audit_log'), /permission denied/);
    await assert.rejects(() => client.query("UPDATE users SET full_name = 'x'"), /permission denied/);
  } finally {
    await client.end();
  }
  const { rows } = await adminQuery(
    `SELECT has_table_privilege('fintrack_report', 'report_monthly_averages', 'SELECT') AS averages,
            has_table_privilege('fintrack_report', 'monthly_summary', 'SELECT') AS summary,
            has_table_privilege('fintrack_report', 'users', 'SELECT') AS users,
            has_table_privilege('fintrack_report', 'login_attempts', 'SELECT') AS logins`
  );
  assert.deepStrictEqual(rows[0], { averages: true, summary: true, users: false, logins: false });
});

const testDir = path.join(DATABASE_DIR, 'tests');
for (const file of fs.readdirSync(testDir).filter((f) => f.endsWith('.sql')).sort()) {
  test(`database/tests/${file}`, async (t) => {
    const passes = await runSqlFile(path.join(testDir, file));
    assert.ok(passes.length > 0, 'the file printed no PASS lines');
    for (const line of passes) t.diagnostic(line);
  });
}
