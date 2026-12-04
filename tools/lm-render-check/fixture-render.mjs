/**
 * Render-check with a database fixture.
 *
 * render-check.mjs deliberately runs with $pdo = null, which means the console
 * pages stop at the 503 "database is not answering" screen — fine for catching
 * PHP source in the chrome, useless for checking that a card actually renders
 * its controls. This gate builds an in-memory SQLite database with the tables
 * the picker reads, renders admin/github-updates.php against it, and asserts on
 * the parts of "What goes into the update" that have regressed before.
 *
 *   node fixture-render.mjs ../../LM
 */
import { loadNodeRuntime, useHostFilesystem } from '@php-wasm/node';
import { PHP } from '@php-wasm/universal';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

const SRC = path.resolve(process.argv[2] || '../../LM');
const ROOT = path.join(os.tmpdir(), 'lm-fixture-' + process.pid);

let failures = 0;
function check(name, ok, detail = '') {
  if (ok) console.log('ok    ' + name);
  else { failures++; console.log('FAIL  ' + name + (detail ? '\n      ' + detail : '')); }
}

fs.rmSync(ROOT, { recursive: true, force: true });
fs.cpSync(SRC, ROOT, { recursive: true });

const FIXTURE_DB = `<?php
// In-memory SQLite with the tables the console reads, so pages render.
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec('CREATE TABLE script_tiers (id INTEGER PRIMARY KEY, tier_name TEXT, tier_code TEXT, sort_order INT DEFAULT 0, is_active INT DEFAULT 1, github_repo TEXT, github_branch TEXT, github_subdir TEXT, github_includes TEXT, github_token TEXT, github_version_source TEXT, github_increment TEXT, github_changelog_format TEXT, github_changelog_mode TEXT, github_auto_pull INT DEFAULT 0, signal_endpoint TEXT, auto_signal INT DEFAULT 1)');
$pdo->exec("INSERT INTO script_tiers (id,tier_name,tier_code,github_repo,github_branch,github_subdir) VALUES (1,'Test SAAS','saas','owner/repo','main','VTU/DGV7.0-SAAS')");
$pdo->exec('CREATE TABLE script_updates (id INTEGER PRIMARY KEY AUTOINCREMENT, tier_id INT, version_number TEXT, zip_path TEXT, checksum TEXT, changelog TEXT, changelog_text TEXT, changelog_format TEXT, file_size INT, source TEXT, commit_sha TEXT, is_released INT DEFAULT 1, release_date TEXT)');
$pdo->exec('CREATE TABLE github_pulls (id INTEGER PRIMARY KEY AUTOINCREMENT, tier_id INT, status TEXT, message TEXT, version TEXT, created_at TEXT)');
`;
fs.writeFileSync(path.join(ROOT, 'db.php'), FIXTURE_DB);

const runtimeId = await loadNodeRuntime('8.3', { emscriptenOptions: { processId: 62 } });
const php = new PHP(runtimeId);
useHostFilesystem(php);

const res = await php.run({
  code: `<?php
error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED);
require ${JSON.stringify(path.join(ROOT, 'includes/app_ui.php'))};
lm_session_start();
$_SESSION['admin_logged_in'] = true;
$_SESSION['admin_id'] = 1;
$_SESSION['admin_username'] = 'harness';
$_SESSION['admin_role'] = 'admin';
unset($_SESSION['lm_password_change_required']);
chdir(${JSON.stringify(path.join(ROOT, 'admin'))});
ob_start();
require ${JSON.stringify(path.join(ROOT, 'admin/github-updates.php'))};
echo "<!--HARNESS-->" . ob_get_clean();
`,
  $_SERVER: { DOCUMENT_ROOT: ROOT, HTTP_HOST: 'localhost', REQUEST_METHOD: 'GET', SCRIPT_NAME: '/admin/github-updates.php' },
});

const text = res.text || '';
const at = text.indexOf('<!--HARNESS-->');
const html = at === -1 ? text : text.slice(at + 14);

check('the page renders a shell', html.length > 50000, `got ${html.length} bytes`);
check('no PHP diagnostics', (res.errors || '').trim() === '', (res.errors || '').slice(0, 300));
check('"What goes into the update" is present', html.includes('What goes into the update'));
check('the file picker is present', html.includes('id="treeBox"'));
check('folder counts are rendered by dirCountLabel()', html.includes('function dirCountLabel'));
check('an empty folder is labelled, not shown as "0 files"', !/\\+\\s*count\\s*\\+\\s*'\\s*files?'/.test(html));
check('a hidden folder is distinguishable', html.includes('is-elided'));
check('the picker tracks elided folders', html.includes('PICKER.cut'));
check('the endpoint response feeds it', html.includes('result.elided'));
check('the misleading "only the first N entries" note is gone', !html.includes('only the first'));

fs.rmSync(ROOT, { recursive: true, force: true });

console.log(`\n--- ${failures} of 10 check(s) failed`);
process.exit(failures ? 1 : 0);
