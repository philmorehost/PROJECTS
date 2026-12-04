<?php
/**
 * tests/github_quota_test.php — the anonymous GitHub budget, and the cache that
 * protects it.
 *
 * The console was spending the whole hourly allowance without doing anything
 * useful: a preview costs 2-4 API requests and the picker asks for one on every
 * folder tick, so a minute of clicking used up the 60 anonymous requests an hour
 * that the *pull* needs. The pull then failed with a 403 and it looked as though
 * "Git Pull has stopped working".
 *
 * Two defences, both pinned here:
 *
 *   1. reads can be cached for a few seconds, so re-reading the same endpoint
 *      costs nothing;
 *   2. the quota GitHub reports is remembered, so the console can warn before
 *      the wall instead of after it.
 *
 * Usage: php tests/github_quota_test.php   (exit 0 = all pass)
 */

$failures = 0;
$checks = 0;

function check($name, $condition, $detail = '')
{
    global $failures, $checks;
    $checks++;
    if ($condition) {
        echo "ok    {$name}\n";
        return;
    }
    $failures++;
    echo "FAIL  {$name}" . ($detail !== '' ? "\n      " . $detail : '') . "\n";
}

/* ------------------------------------------------------------------ stubs */

$GLOBALS['lm_quota_settings'] = array();
$GLOBALS['lm_quota_writes'] = 0;

if (!function_exists('lm_storage_dir')) {
    function lm_storage_dir()
    {
        return $GLOBALS['lm_quota_storage'];
    }
}
if (!function_exists('lm_ensure_dir')) {
    function lm_ensure_dir($dir, $mode = 0755)
    {
        return is_dir($dir) || @mkdir($dir, $mode, true);
    }
}
if (!function_exists('lm_setting')) {
    function lm_setting($key, $default = null)
    {
        return array_key_exists($key, $GLOBALS['lm_quota_settings'])
            ? $GLOBALS['lm_quota_settings'][$key]
            : $default;
    }
}
if (!function_exists('lm_update_setting')) {
    function lm_update_setting(array $values)
    {
        $GLOBALS['lm_quota_writes']++;
        foreach ($values as $key => $value) {
            $GLOBALS['lm_quota_settings'][$key] = $value;
        }
        return true;
    }
}
if (!function_exists('lm_log')) {
    function lm_log($channel, $message) { /* silent under test */ }
}

$GLOBALS['lm_quota_storage'] = sys_get_temp_dir() . '/lm_quota_' . getmypid();
@mkdir($GLOBALS['lm_quota_storage'], 0777, true);

require_once __DIR__ . '/../includes/github.php';

/* ------------------------------------------------------------- the cache */

check('the cache directory lives under storage', lm_github_cache_dir() === $GLOBALS['lm_quota_storage'] . DIRECTORY_SEPARATOR . 'cache');

lm_github_cache_forget();
check('an empty cache misses', lm_github_cache_get('repo|json|anon', 60) === null);

lm_github_cache_put('repo|json|anon', array('status' => 200, 'data' => array('full_name' => 'o/r')));
$hit = lm_github_cache_get('repo|json|anon', 60);
check('a stored response comes back', is_array($hit) && $hit['data']['full_name'] === 'o/r');

check('a zero TTL never serves a cached copy', lm_github_cache_get('repo|json|anon', 0) === null);
check('another key does not collide', lm_github_cache_get('different|json|anon', 60) === null);
check('a different token does not collide', lm_github_cache_get('repo|json|ghp_other', 60) === null);

// A cached entry must not survive a quota reset: it was fetched in the window
// that just ended, so serving it afterwards would hide a pushed commit.
lm_github_cache_put('second|json|anon', array('status' => 200, 'data' => array()));
$removed = lm_github_cache_forget();
check('forget removes every entry', $removed === 2, 'removed ' . $removed . ' of 2');
check('and they are gone', lm_github_cache_get('repo|json|anon', 60) === null);

/* ------------------------------------------------ the folder cannot grow */

// Entries written before the longest TTL are swept on the next write, so an
// install that never exhausts its quota and never pulls does not accumulate
// files forever.
lm_github_cache_forget();
lm_github_cache_put('fresh', array('status' => 200, 'data' => array()));
$staleFile = lm_github_cache_dir() . DIRECTORY_SEPARATOR . 'gh-' . sha1('stale') . '.json';
@file_put_contents($staleFile, json_encode(array('status' => 200, 'data' => array())));
@touch($staleFile, time() - 90000);   // 25 hours old

lm_github_cache_put('another', array('status' => 200, 'data' => array()));

check('an entry older than a day is swept', !is_file($staleFile));
check('a fresh entry survives the sweep', lm_github_cache_get('fresh', 600) !== null);
check('the entry being written survives', lm_github_cache_get('another', 600) !== null);

/* ------------------------------------------------------------- the budget */

$GLOBALS['lm_quota_settings'] = array();
$GLOBALS['lm_quota_writes'] = 0;

check('nothing is known before the first response', lm_github_quota_report()['remaining'] === null);

lm_github_quota_record(array(
    'x-ratelimit-remaining' => '41',
    'x-ratelimit-limit' => '60',
    'x-ratelimit-reset' => '1800000000',
), false);

$report = lm_github_quota_report();
check('the remaining count is remembered', $report['remaining'] === 41);
check('the limit is remembered', $report['limit'] === 60);
check('the reset time is remembered', $report['reset'] === 1800000000);
check('an anonymous request is marked anonymous', $report['authenticated'] === false);

// A long pull makes dozens of calls; rewriting settings.json on each would be
// needless disk traffic on a shared host.
$writesBefore = $GLOBALS['lm_quota_writes'];
for ($i = 0; $i < 10; $i++) {
    lm_github_quota_record(array(
        'x-ratelimit-remaining' => '41',
        'x-ratelimit-limit' => '60',
        'x-ratelimit-reset' => '1800000000',
    ), false);
}
check('repeating the same figure writes nothing', $GLOBALS['lm_quota_writes'] === $writesBefore,
    ($GLOBALS['lm_quota_writes'] - $writesBefore) . ' write(s)');

lm_github_quota_record(array(
    'x-ratelimit-remaining' => '40',
    'x-ratelimit-limit' => '60',
    'x-ratelimit-reset' => '1800000000',
), false);
check('a changed figure is written once', $GLOBALS['lm_quota_writes'] === $writesBefore + 1);

lm_github_quota_record(array(
    'x-ratelimit-remaining' => '4999',
    'x-ratelimit-limit' => '5000',
    'x-ratelimit-reset' => '1800000000',
), true);
$authed = lm_github_quota_report();
check('a token changes the limit to 5,000', $authed['limit'] === 5000);
check('and is marked authenticated', $authed['authenticated'] === true);

// A response with no quota headers (a proxy stripped them, an error page) must
// not wipe what we already know.
$before = lm_github_quota_report();
lm_github_quota_record(array('content-type' => 'application/json'), true);
check('a reply without quota headers changes nothing', lm_github_quota_report() === $before);

/* ------------------------------------------------------- the 403 message */

$now = time();
$verdict = lm_github_forbidden_error(array(
    'x-ratelimit-remaining' => '0',
    'x-ratelimit-limit' => '60',
    'x-ratelimit-reset' => (string) ($now + 420),
), 'API rate limit exceeded for 173.208.213.194.', false);

check('an exhausted quota is identified', $verdict['rate_limited'] === true);
check('the message says when it reopens', strpos($verdict['error'], 'resets at') !== false, $verdict['error']);
check('the message offers the fix for an anonymous install', strpos($verdict['error'], 'No token is saved') !== false);
check('the message does not double the full stop', strpos($verdict['error'], '194..') === false, $verdict['error']);
check('the message mentions the shared hour',
    strpos($verdict['error'], 'shared by everyone using this install') !== false, $verdict['error']);

$withToken = lm_github_forbidden_error(array(
    'x-ratelimit-remaining' => '0',
    'x-ratelimit-limit' => '5000',
    'x-ratelimit-reset' => (string) ($now + 60),
), 'API rate limit exceeded', true);
check('a token is still anonymous -> says so', strpos($withToken['error'], 'counting an anonymous request') !== false, $withToken['error']);

// Not every 403 is a rate limit. A permissions problem must not claim it is.
$denied = lm_github_forbidden_error(array(
    'x-ratelimit-remaining' => '4999',
    'x-oauth-scopes' => 'repo',
), 'Resource not accessible by integration', true);
check('a permissions 403 is not called a rate limit', $denied['rate_limited'] === false);
check('the permissions message still explains itself', strpos($denied['error'], 'Contents: Read') !== false, $denied['error']);

/* ---------------------------------------------------------------- cleanup */

foreach ((array) glob($GLOBALS['lm_quota_storage'] . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . '*.json') as $file) {
    @unlink($file);
}
@rmdir($GLOBALS['lm_quota_storage'] . DIRECTORY_SEPARATOR . 'cache');
@rmdir($GLOBALS['lm_quota_storage']);

echo "\n--- {$failures} of {$checks} check(s) failed\n";
exit($failures === 0 ? 0 : 1);
