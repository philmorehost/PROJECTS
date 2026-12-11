<?php
/**
 * tests/github_changelog_filter_test.php — monorepo commit + file scoping for
 * GitHub previews and pulls.
 *
 * In a monorepo (`VTU/DGV7.0-SAAS`, `VTU/DGV7.0-NON-SAAS`, `LM`, `Payhub`),
 * `lm_github_compare()` and `lm_github_recent_commits()` return commits across
 * the whole repository unless scoped by the project's `$selectors`. Both
 * `lm_github_preview()` and `lm_github_pull()` must filter `$files` AND
 * `$commits` to `$selectors` without blowing GitHub API rate limits, fall back
 * cleanly when `$selectors` is empty or when a selector commit query yields
 * none while `$files` matched, and preserve `lm_github_edition_violation()`
 * and ZIP packaging behaviour.
 *
 * Usage: php tests/github_changelog_filter_test.php   (exit 0 = all pass)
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

$GLOBALS['lm_test_base'] = sys_get_temp_dir() . '/lm_gh_changelog_' . getmypid();
$GLOBALS['lm_test_storage'] = $GLOBALS['lm_test_base'] . '/storage';
$GLOBALS['lm_test_updates'] = $GLOBALS['lm_test_base'] . '/updates';
@mkdir($GLOBALS['lm_test_storage'] . '/tmp', 0777, true);
@mkdir($GLOBALS['lm_test_updates'], 0777, true);

$GLOBALS['lm_api_calls'] = array();
$GLOBALS['lm_api_routes'] = array();
$GLOBALS['lm_published'] = array();
$GLOBALS['lm_tiers_db'] = array();
$GLOBALS['lm_pulls_db'] = array();

if (!function_exists('lm_log')) {
    function lm_log($channel, $message) { /* silent under test */ }
}
// Stripped WASM builds may omit zlib; returning false makes lm_zip.php store
// entries uncompressed (method 0) while native PHP uses real DEFLATE.
if (!function_exists('gzdeflate')) {
    function gzdeflate($data, $level = -1) { return false; }
}
if (!function_exists('gzinflate')) {
    function gzinflate($data) { return false; }
}
if (!function_exists('lm_storage_dir')) {
    function lm_storage_dir()
    {
        return $GLOBALS['lm_test_storage'];
    }
}
if (!function_exists('lm_updates_root')) {
    function lm_updates_root()
    {
        return $GLOBALS['lm_test_updates'];
    }
}
if (!function_exists('lm_github_request')) {
    function lm_github_request($path, $token = '', array $options = array())
    {
        $GLOBALS['lm_api_calls'][] = array(
            'path' => $path,
            'token' => $token,
            'options' => $options,
        );

        foreach ($GLOBALS['lm_api_routes'] as $pattern => $handler) {
            if ($pattern === $path || (strlen($pattern) > 2 && $pattern[0] === '#' && preg_match($pattern, $path))) {
                return is_callable($handler) ? call_user_func($handler, $path, $token, $options) : $handler;
            }
        }

        return array('ok' => false, 'status' => 404, 'error' => 'Unmocked path: ' . $path, 'data' => null);
    }
}
if (!function_exists('lm_github_download_zipball')) {
    function lm_github_download_zipball($owner, $repo, $ref, $token, $destination, $onProgress = null)
    {
        if (!empty($GLOBALS['lm_mock_zipball_bytes'])) {
            file_put_contents($destination, $GLOBALS['lm_mock_zipball_bytes']);
            return array('ok' => true, 'error' => '', 'bytes' => strlen($GLOBALS['lm_mock_zipball_bytes']));
        }
        return array('ok' => false, 'error' => 'No mock zipball configured.', 'bytes' => 0);
    }
}
if (!function_exists('lm_latest_update_for_tier')) {
    function lm_latest_update_for_tier(PDO $pdo, $tierId, $releasedOnly = true)
    {
        return array('id' => 10, 'version_number' => '7.0.1');
    }
}
if (!function_exists('lm_next_version')) {
    function lm_next_version(PDO $pdo, $tierId, $mode = 'patch', $base = '')
    {
        return '7.0.2';
    }
}
if (!function_exists('lm_publish_update')) {
    function lm_publish_update(PDO $pdo, array $tier, $version, $zipPath, $changelog, array $options = array())
    {
        $id = count($GLOBALS['lm_published']) + 100;
        $GLOBALS['lm_published'][] = array(
            'id' => $id,
            'tier_id' => (int) $tier['id'],
            'version' => $version,
            'zip_path' => $zipPath,
            'changelog_html' => $changelog,
            'options' => $options,
        );
        return array(
            'ok' => true,
            'id' => $id,
            'error' => '',
            'notification_queue' => array(),
            'retention' => array(),
        );
    }
}

/**
 * Lightweight PDO stand-in so the suite runs even under `php -n` without
 * sqlite/mysql extensions loaded.
 */
class LmChangelogTestStmt
{
    private $sql;
    private $params = array();

    public function __construct($sql)
    {
        $this->sql = (string) $sql;
    }

    public function execute($params = array())
    {
        $this->params = is_array($params) ? array_values($params) : array();
        if (stripos($this->sql, 'INSERT INTO github_pulls') !== false) {
            $GLOBALS['lm_pulls_db'][] = $this->params;
        } elseif (stripos($this->sql, 'UPDATE script_tiers') !== false) {
            $id = (int) end($this->params);
            if (isset($GLOBALS['lm_tiers_db'][$id])) {
                $GLOBALS['lm_tiers_db'][$id]['github_last_sha'] = $this->params[0];
                if (count($this->params) >= 4) {
                    $GLOBALS['lm_tiers_db'][$id]['github_includes'] = $this->params[1];
                    $GLOBALS['lm_tiers_db'][$id]['github_pulled_includes'] = $this->params[2];
                }
            }
        }
        return true;
    }

    public function fetch($mode = null)
    {
        if (stripos($this->sql, 'FROM script_tiers') !== false && !empty($this->params)) {
            $id = (int) $this->params[0];
            return isset($GLOBALS['lm_tiers_db'][$id]) ? $GLOBALS['lm_tiers_db'][$id] : false;
        }
        return false;
    }

    public function fetchAll($mode = null)
    {
        if (stripos($this->sql, 'FROM script_tiers') !== false && stripos($this->sql, 'WHERE id <>') !== false) {
            $excludeId = !empty($this->params) ? (int) $this->params[0] : 0;
            $out = array();
            foreach ($GLOBALS['lm_tiers_db'] as $rowId => $row) {
                if ((int) $rowId !== $excludeId) {
                    $out[] = $row;
                }
            }
            return $out;
        }
        return array();
    }
}

class LmChangelogTestPdo extends PDO
{
    public function __construct()
    {
        // Intentionally skip parent::__construct() — no DB driver needed.
    }

    #[\ReturnTypeWillChange]
    public function prepare($query, $options = array())
    {
        return new LmChangelogTestStmt($query);
    }

    #[\ReturnTypeWillChange]
    public function lastInsertId($name = null)
    {
        return (string) count($GLOBALS['lm_pulls_db']);
    }
}

require_once __DIR__ . '/../includes/lm_config.php';
require_once __DIR__ . '/../includes/zip.php';
require_once __DIR__ . '/../includes/updates.php';
require_once __DIR__ . '/../includes/github.php';

function gh_commit_payload($sha, $message, $date = '2026-12-04T12:00:00Z', $author = 'dev')
{
    return array(
        'sha' => $sha,
        'html_url' => 'https://github.com/org/mono/commit/' . $sha,
        'author' => array('login' => $author),
        'commit' => array(
            'message' => $message,
            'author' => array('name' => $author, 'date' => $date),
        ),
    );
}

$shaLm     = '1111111111111111111111111111111111111111';
$shaPayhub = '2222222222222222222222222222222222222222';
$shaNon    = '3333333333333333333333333333333333333333';
$shaSaas1  = '4444444444444444444444444444444444444444';
$shaSaas2  = '5555555555555555555555555555555555555555';
$shaOldVtu = '6666666666666666666666666666666666666666';
$shaBase   = '0000000000000000000000000000000000000000';
$shaHead   = $shaSaas2;

/* ------------------------ 1. pure commit + file + path selector helpers */

$compareCommits = array(
    lm_github_commit_summary(gh_commit_payload($shaSaas2, 'feat(vtu): add instant virtual card webhook')),
    lm_github_commit_summary(gh_commit_payload($shaPayhub, 'Payhub merchant settlement lock')),
    lm_github_commit_summary(gh_commit_payload($shaLm, 'Stop the picker spending the GitHub allowance')),
    lm_github_commit_summary(gh_commit_payload($shaNon, 'fix(non-saas): standalone license check')),
    lm_github_commit_summary(gh_commit_payload($shaSaas1, 'fix(vtu): guard wallet requery timeout')),
);

$compareFiles = array(
    array('filename' => 'LM/includes/github.php', 'status' => 'modified', 'additions' => 20, 'deletions' => 5, 'changes' => 25),
    array('filename' => 'Payhub/app/Settlement.php', 'status' => 'modified', 'additions' => 14, 'deletions' => 2, 'changes' => 16),
    array('filename' => 'VTU/DGV7.0-NON-SAAS/web/Login.php', 'status' => 'modified', 'additions' => 3, 'deletions' => 1, 'changes' => 4),
    array('filename' => 'VTU/DGV7.0-SAAS/web/Login.php', 'status' => 'modified', 'additions' => 8, 'deletions' => 2, 'changes' => 10),
    array('filename' => 'VTU/DGV7.0-SAAS/func/bc-vtu-runtime.php', 'status' => 'modified', 'additions' => 11, 'deletions' => 4, 'changes' => 15),
);

$selectorCommitsVtu = array(
    lm_github_commit_summary(gh_commit_payload($shaSaas2, 'feat(vtu): add instant virtual card webhook')),
    lm_github_commit_summary(gh_commit_payload($shaSaas1, 'fix(vtu): guard wallet requery timeout')),
    // Pre-last_sha commit returned by /commits?path=VTU/DGV7.0-SAAS — must NOT survive intersection!
    lm_github_commit_summary(gh_commit_payload($shaOldVtu, 'Old already-shipped VTU commit from previous release')),
);

$filteredFiles = lm_github_filter_changelog_files($compareFiles, array('VTU/DGV7.0-SAAS'));
check('file filter keeps only VTU/DGV7.0-SAAS files', count($filteredFiles) === 2);

$filteredCommits = lm_github_filter_changelog_commits(
    $compareCommits,
    array('VTU/DGV7.0-SAAS'),
    $selectorCommitsVtu,
    $filteredFiles
);
check('commit filter keeps only VTU/DGV7.0-SAAS commits in compare range', count($filteredCommits) === 2, 'got ' . count($filteredCommits));
check(
    'commit filter preserves newest-first compare order and drops pre-last_sha commits',
    $filteredCommits[0]['sha'] === $shaSaas2 && $filteredCommits[1]['sha'] === $shaSaas1
);

$builtText = lm_github_build_changelog($filteredCommits, $filteredFiles, 'text', 'both');
check('changelog includes SAAS commit titles', strpos($builtText, 'Add instant virtual card webhook') !== false && strpos($builtText, 'Guard wallet requery timeout') !== false);
check('changelog excludes LM commit titles', strpos($builtText, 'GitHub allowance') === false);
check('changelog excludes Payhub commit titles', strpos($builtText, 'Payhub') === false);
check('changelog excludes NON-SAAS commit titles and files', strpos($builtText, 'standalone license') === false && strpos($builtText, 'DGV7.0-NON-SAAS') === false);

// Fallback 1: empty $selectors returns all commits and files unchanged.
$allCommits = lm_github_filter_changelog_commits($compareCommits, array(), array(), $compareFiles);
check('empty selectors fallback keeps all commits', count($allCommits) === 5);

// Fallback 2: selector commit query yields none while $files matched -> falls back cleanly.
$fallbackOnMatchedFiles = lm_github_filter_changelog_commits(
    $compareCommits,
    array('VTU/DGV7.0-SAAS'),
    array(),
    $filteredFiles
);
check('empty selector commit query falls back cleanly when $files matched', count($fallbackOnMatchedFiles) === 5);

// Guard: selector commit query yields no intersection AND $files did NOT match -> empty array (no cross-project leak).
$noMatchOtherProjectsOnly = lm_github_filter_changelog_commits(
    array($compareCommits[1], $compareCommits[2]), // Payhub + LM only
    array('VTU/DGV7.0-SAAS'),
    $selectorCommitsVtu, // only pre-last_sha VTU commit, no overlap with compare
    array()              // 0 matched files in VTU/DGV7.0-SAAS
);
check('no unrelated commits leak when only sibling monorepo projects changed', $noMatchOtherProjectsOnly === array());

/* ------------------------------------ 2. rate-limit-safe path collapsing */

$deduped = lm_github_selector_commit_paths(array(
    'VTU/DGV7.0-SAAS/web/Login.php',
    'VTU/DGV7.0-SAAS',
    'VTU/DGV7.0-SAAS/func',
));
check('nested selectors collapse to ancestor folder', $deduped === array('VTU/DGV7.0-SAAS'), json_encode($deduped));

$narrowed = lm_github_selector_commit_paths(
    array('VTU/DGV7.0-SAAS/web', 'VTU/DGV7.0-SAAS/func', 'VTU/DGV7.0-SAAS/cron', 'VTU/DGV7.0-SAAS/bc-admin'),
    array(array('filename' => 'VTU/DGV7.0-SAAS/func/bc-vtu-runtime.php')),
    5
);
check('matched compare files narrow commit queries to touched selectors only', $narrowed === array('VTU/DGV7.0-SAAS/func'), json_encode($narrowed));

$manyLeaves = array();
for ($i = 1; $i <= 30; $i++) {
    $manyLeaves[] = 'VTU/DGV7.0-SAAS/web/page' . $i . '.php';
    $manyLeaves[] = 'VTU/DGV7.0-SAAS/func/helper' . $i . '.php';
}
$rolledUp = lm_github_selector_commit_paths($manyLeaves, array(), 5);
check(
    '60 leaf selectors roll up within query budget without escaping project root',
    count($rolledUp) <= 5 && $rolledUp === array('VTU/DGV7.0-SAAS/func', 'VTU/DGV7.0-SAAS/web'),
    json_encode($rolledUp)
);

$deepSubfolders = array();
for ($i = 1; $i <= 12; $i++) {
    $deepSubfolders[] = 'VTU/DGV7.0-SAAS/mod' . $i;
}
$rolledEdition = lm_github_selector_commit_paths($deepSubfolders, array(), 5);
check(
    '12 subfolders under VTU/DGV7.0-SAAS roll up to VTU/DGV7.0-SAAS and never to VTU',
    $rolledEdition === array('VTU/DGV7.0-SAAS'),
    json_encode($rolledEdition)
);

/* ----------------------- 3. end-to-end lm_github_preview() in monorepo */

function install_monorepo_routes(array $overrides = array())
{
    global $shaBase, $shaHead, $shaLm, $shaPayhub, $shaNon, $shaSaas1, $shaSaas2, $shaOldVtu;

    $compareRawCommits = array(
        // GitHub compare returns oldest-first; lm_github_compare reverses to newest-first.
        gh_commit_payload($shaSaas1, 'fix(vtu): guard wallet requery timeout', '2026-12-04T09:00:00Z'),
        gh_commit_payload($shaNon, 'fix(non-saas): standalone license check', '2026-12-04T09:30:00Z'),
        gh_commit_payload($shaLm, 'Stop the picker spending the GitHub allowance', '2026-12-04T10:00:00Z'),
        gh_commit_payload($shaPayhub, 'Payhub merchant settlement lock', '2026-12-04T11:00:00Z'),
        gh_commit_payload($shaSaas2, 'feat(vtu): add instant virtual card webhook', '2026-12-04T12:00:00Z'),
    );

    $compareRawFiles = array(
        array('filename' => 'LM/includes/github.php', 'status' => 'modified', 'additions' => 20, 'deletions' => 5, 'changes' => 25),
        array('filename' => 'Payhub/app/Settlement.php', 'status' => 'modified', 'additions' => 14, 'deletions' => 2, 'changes' => 16),
        array('filename' => 'VTU/DGV7.0-NON-SAAS/web/Login.php', 'status' => 'modified', 'additions' => 3, 'deletions' => 1, 'changes' => 4),
        array('filename' => 'VTU/DGV7.0-SAAS/web/Login.php', 'status' => 'modified', 'additions' => 8, 'deletions' => 2, 'changes' => 10),
        array('filename' => 'VTU/DGV7.0-SAAS/func/bc-levelup.php', 'status' => 'modified', 'additions' => 11, 'deletions' => 4, 'changes' => 15),
    );

    $routes = array(
        '/repos/org/mono' => array(
            'ok' => true,
            'status' => 200,
            'error' => '',
            'data' => array('full_name' => 'org/mono', 'private' => true, 'default_branch' => 'main'),
        ),
        '/repos/org/mono/commits/main' => array(
            'ok' => true,
            'status' => 200,
            'error' => '',
            'data' => gh_commit_payload($shaHead, 'feat(vtu): add instant virtual card webhook'),
        ),
        '/repos/org/mono/commits/' . $shaHead => array(
            'ok' => true,
            'status' => 200,
            'error' => '',
            'data' => gh_commit_payload($shaHead, 'feat(vtu): add instant virtual card webhook'),
        ),
        '#^/repos/org/mono/compare/#' => array(
            'ok' => true,
            'status' => 200,
            'error' => '',
            'data' => array(
                'ahead_by' => 5,
                'commits' => $compareRawCommits,
                'files' => $compareRawFiles,
            ),
        ),
        '#^/repos/org/mono/commits\?sha=[^&]+&per_page=\d+&path=VTU%2FDGV7\.0-SAAS$#' => array(
            'ok' => true,
            'status' => 200,
            'error' => '',
            'data' => array(
                gh_commit_payload($shaSaas2, 'feat(vtu): add instant virtual card webhook', '2026-12-04T12:00:00Z'),
                gh_commit_payload($shaSaas1, 'fix(vtu): guard wallet requery timeout', '2026-12-04T09:00:00Z'),
                gh_commit_payload($shaOldVtu, 'Old pre-base VTU commit', '2026-11-01T00:00:00Z'),
            ),
        ),
        '#^/repos/org/mono/commits\?sha=[^&]+&per_page=\d+$#' => array(
            'ok' => true,
            'status' => 200,
            'error' => '',
            'data' => array_reverse($compareRawCommits),
        ),
        '#^/repos/org/mono/git/trees/#' => array(
            'ok' => true,
            'status' => 200,
            'error' => '',
            'data' => array(
                'sha' => $shaHead,
                'truncated' => false,
                'tree' => array(
                    array('path' => 'LM/includes/github.php', 'type' => 'blob', 'size' => 120),
                    array('path' => 'Payhub/app/Settlement.php', 'type' => 'blob', 'size' => 110),
                    array('path' => 'VTU/DGV7.0-NON-SAAS/web/Login.php', 'type' => 'blob', 'size' => 95),
                    array('path' => 'VTU/DGV7.0-NON-SAAS/func/bc-integrity.php', 'type' => 'blob', 'size' => 80),
                    array('path' => 'VTU/DGV7.0-SAAS/web/Login.php', 'type' => 'blob', 'size' => 100),
                    array('path' => 'VTU/DGV7.0-SAAS/func/bc-levelup.php', 'type' => 'blob', 'size' => 90),
                ),
            ),
        ),
    );

    foreach ($overrides as $k => $v) {
        $routes[$k] = $v;
    }

    $GLOBALS['lm_api_routes'] = $routes;
    $GLOBALS['lm_api_calls'] = array();
}

$pdo = new LmChangelogTestPdo();
$saasTier = array(
    'id' => 1,
    'tier_name' => 'DGV7.0 SAAS Edition',
    'tier_code' => 'SAAS',
    'github_repo' => 'org/mono',
    'github_branch' => 'main',
    'github_subdir' => 'VTU/DGV7.0-SAAS',
    'github_includes' => json_encode(array('VTU/DGV7.0-SAAS')),
    'github_pulled_includes' => json_encode(array('VTU/DGV7.0-SAAS')),
    'github_token' => '',
    'github_increment' => 'patch',
    'github_version_source' => 'auto_increment',
    'github_changelog_format' => 'html',
    'github_changelog_mode' => 'both',
    'github_last_sha' => $shaBase,
    'github_last_pull_at' => '2026-12-01 00:00:00',
    'github_auto_pull' => 0,
);

// 3a. Incremental preview filters BOTH $files and $commits and caches reads.
install_monorepo_routes();
$preview = lm_github_preview($pdo, $saasTier);

check('preview succeeds', $preview['ok'] === true, $preview['error']);
check('preview filters files to VTU/DGV7.0-SAAS (2 of 5)', count($preview['files']) === 2, 'files=' . count($preview['files']));
check('preview filters commits to VTU/DGV7.0-SAAS (2 of 5)', count($preview['commits']) === 2, 'commits=' . count($preview['commits']));
check(
    'preview changelog omits LM, Payhub and NON-SAAS commit titles',
    strpos($preview['changelog_text'], 'Payhub') === false
        && strpos($preview['changelog_text'], 'GitHub allowance') === false
        && strpos($preview['changelog_text'], 'standalone license') === false
        && strpos($preview['changelog_html'], 'Payhub') === false
        && strpos($preview['changelog_html'], 'GitHub allowance') === false,
    $preview['changelog_text']
);
check(
    'preview changelog includes SAAS commits and SAAS changed files',
    strpos($preview['changelog_text'], 'Add instant virtual card webhook') !== false
        && strpos($preview['changelog_text'], 'VTU/DGV7.0-SAAS/web/Login.php') !== false
        && strpos($preview['changelog_text'], 'Payhub/app/Settlement.php') === false,
    $preview['changelog_text']
);
check('preview uses at most 4 API calls (repo, head, compare, 1 path query)', count($GLOBALS['lm_api_calls']) === 4, 'calls=' . count($GLOBALS['lm_api_calls']));

$allCachedInPreview = true;
foreach ($GLOBALS['lm_api_calls'] as $call) {
    if ((int) ($call['options']['cache'] ?? 0) <= 0) {
        $allCachedInPreview = false;
    }
}
check('every preview API read carries a cache TTL', $allCachedInPreview);

// 3b. Initial preview (no last_sha yet) still scopes recent commits to $selectors.
install_monorepo_routes();
$firstPreviewTier = $saasTier;
$firstPreviewTier['github_last_sha'] = '';
$firstPreview = lm_github_preview($pdo, $firstPreviewTier);
check('initial preview without last_sha scopes commits to selector', count($firstPreview['commits']) === 3);
check('initial preview excludes LM and Payhub commits', strpos($firstPreview['changelog_text'], 'Payhub') === false && strpos($firstPreview['changelog_text'], 'GitHub allowance') === false);

// 3c. Cleared selection (options['paths'] = array()) falls back cleanly to whole repo.
install_monorepo_routes();
$wholeRepoPreview = lm_github_preview($pdo, $saasTier, array('paths' => array()));
check('cleared selection preview keeps all 5 repo commits', count($wholeRepoPreview['commits']) === 5);
check('cleared selection preview keeps all 5 repo files', count($wholeRepoPreview['files']) === 5);
$pathQueryUsed = false;
foreach ($GLOBALS['lm_api_calls'] as $call) {
    if (strpos($call['path'], 'path=') !== false) {
        $pathQueryUsed = true;
    }
}
check('empty selectors make zero ?path= commit queries', !$pathQueryUsed);

// 3d. Fallback in preview when selector commit query returns none while $files matched.
install_monorepo_routes(array(
    '#^/repos/org/mono/commits\?sha=[^&]+&per_page=\d+&path=VTU%2FDGV7\.0-SAAS$#' => array(
        'ok' => true,
        'status' => 200,
        'error' => '',
        'data' => array(),
    ),
));
$fallbackPreview = lm_github_preview($pdo, $saasTier);
check('preview falls back cleanly when selector commit query yields none but $files matched', count($fallbackPreview['commits']) === 5 && count($fallbackPreview['files']) === 2);

// 3e. Sibling-only changes in monorepo yield 0 commits and 0 files for VTU/DGV7.0-SAAS.
install_monorepo_routes(array(
    '#^/repos/org/mono/compare/#' => array(
        'ok' => true,
        'status' => 200,
        'error' => '',
        'data' => array(
            'ahead_by' => 2,
            'commits' => array(
                gh_commit_payload($shaLm, 'Stop the picker spending the GitHub allowance'),
                gh_commit_payload($shaPayhub, 'Payhub merchant settlement lock'),
            ),
            'files' => array(
                array('filename' => 'LM/includes/github.php', 'status' => 'modified', 'additions' => 5, 'deletions' => 1, 'changes' => 6),
                array('filename' => 'Payhub/app/Settlement.php', 'status' => 'modified', 'additions' => 4, 'deletions' => 0, 'changes' => 4),
            ),
        ),
    ),
));
$siblingOnlyPreview = lm_github_preview($pdo, $saasTier);
check('preview reports 0 commits and 0 files when only LM/Payhub changed', count($siblingOnlyPreview['commits']) === 0 && count($siblingOnlyPreview['files']) === 0);
check('preview changelog does not list LM/Payhub when nothing in SAAS changed', strpos($siblingOnlyPreview['changelog_html'], 'Payhub') === false && strpos($siblingOnlyPreview['changelog_html'], 'GitHub allowance') === false);
check('preview marks project up_to_date and unchanged_in_scope when only sibling folders changed', !empty($siblingOnlyPreview['up_to_date']) && !empty($siblingOnlyPreview['unchanged_in_scope']));

/* --------- 4. end-to-end lm_github_pull() + ZIP packaging + edition guard */

$zipTmp = $GLOBALS['lm_test_base'] . '/mock_zipball.zip';
lm_zip_write_files($zipTmp, array(
    'org-mono-5555555/LM/includes/github.php' => "<?php // LM\n",
    'org-mono-5555555/Payhub/app/Settlement.php' => "<?php // Payhub\n",
    'org-mono-5555555/VTU/DGV7.0-NON-SAAS/web/Login.php' => "<?php // NON-SAAS\n",
    'org-mono-5555555/VTU/DGV7.0-NON-SAAS/func/bc-integrity.php' => "<?php // NON-SAAS integrity\n",
    'org-mono-5555555/VTU/DGV7.0-SAAS/web/Login.php' => "<?php // SAAS login\n",
    'org-mono-5555555/VTU/DGV7.0-SAAS/func/bc-levelup.php' => "<?php // SAAS levelup\n",
));
$GLOBALS['lm_mock_zipball_bytes'] = file_get_contents($zipTmp);
@unlink($zipTmp);

install_monorepo_routes();
$GLOBALS['lm_tiers_db'] = array(1 => $saasTier);
$GLOBALS['lm_published'] = array();
$GLOBALS['lm_pulls_db'] = array();

$pull = lm_github_pull($pdo, 1);
check('pull publishes successfully', $pull['ok'] === true && $pull['status'] === 'published', $pull['message']);
check('pull records filtered commit count (2, not 5)', $pull['commits'] === 2, 'commits=' . $pull['commits']);
check('pull records filtered files_changed count (2, not 5)', $pull['files_changed'] === 2, 'files_changed=' . $pull['files_changed']);
check(
    'pull published HTML changelog excludes LM and Payhub commits',
    strpos($pull['changelog'], 'Payhub') === false
        && strpos($pull['changelog'], 'GitHub allowance') === false
        && strpos($pull['changelog'], 'Add instant virtual card webhook') !== false,
    $pull['changelog']
);

$anyCachedInPull = false;
foreach ($GLOBALS['lm_api_calls'] as $call) {
    if (!empty($call['options']['cache'])) {
        $anyCachedInPull = true;
    }
}
check('pull never uses cached GitHub API reads', !$anyCachedInPull);

// Inspect the packaged release ZIP produced by lm_github_pull().
$pkgEntries = lm_zip_entries($pull['zip_path']);
$entryMap = array();
foreach ((array) $pkgEntries as $entry) {
    $entryMap[$entry['name']] = $entry;
}
check(
    'packaged ZIP re-roots VTU/DGV7.0-SAAS files and excludes LM/Payhub/NON-SAAS',
    isset($entryMap['web/Login.php'])
        && isset($entryMap['func/bc-levelup.php'])
        && isset($entryMap['manifest.json'])
        && !isset($entryMap['LM/includes/github.php'])
        && !isset($entryMap['Payhub/app/Settlement.php'])
        && !isset($entryMap['func/bc-integrity.php']),
    implode(', ', array_keys($entryMap))
);

$manifestRaw = isset($entryMap['manifest.json']) ? lm_zip_read_entry($pull['zip_path'], $entryMap['manifest.json']) : '';
$manifest = json_decode((string) $manifestRaw, true);
check('packaged manifest stamps SAAS edition', is_array($manifest) && ($manifest['edition'] ?? '') === 'SAAS');
check(
    'packaged manifest changelog contains SAAS commits and omits LM/Payhub',
    is_array($manifest)
        && strpos((string) $manifest['changelog'], 'Add instant virtual card webhook') !== false
        && strpos((string) $manifest['changelog'], 'Payhub') === false
        && strpos((string) $manifest['changelog'], 'GitHub allowance') === false,
    (string) ($manifest['changelog'] ?? '')
);

// Edition violation guard must still refuse cross-edition packaging in pull.
install_monorepo_routes();
$GLOBALS['lm_tiers_db'][1] = $saasTier;
$publishedBefore = count($GLOBALS['lm_published']);
$badPull = lm_github_pull($pdo, 1, array(
    'force' => true,
    'paths' => array('VTU/DGV7.0-NON-SAAS'),
));
check(
    'edition guard still blocks SAAS project from packaging NON-SAAS selection',
    $badPull['ok'] === false && strpos($badPull['message'], 'Refused to publish a cross-edition package') !== false,
    $badPull['message']
);
check('refused cross-edition pull publishes nothing', count($GLOBALS['lm_published']) === $publishedBefore);

// Caller wiring check: ajax_github.php preview honours selection_cleared just like pull.
$ajaxSrc = (string) file_get_contents(__DIR__ . '/../admin/ajax_github.php');
check(
    'ajax_github preview honours selection_cleared for empty-selector fallback',
    preg_match('/\$action === \'preview\'.*?selection_cleared/s', $ajaxSrc) === 1
);
check(
    'ajax_github save_config preserves stored github_includes when picker_loaded is 0',
    strpos($ajaxSrc, 'picker_loaded') !== false && strpos($ajaxSrc, 'lm_github_monorepo_scope_violation') !== false
);

/* --------- 5. strict monorepo sibling-project isolation & cron skip */

// 5a. When only LM / Payhub changed on main, lm_github_pull (cron auto-pull) MUST NOT
// publish a phantom update for SAAS — it advances github_last_sha and returns up_to_date.
install_monorepo_routes(array(
    '#^/repos/org/mono/compare/#' => array(
        'ok' => true,
        'status' => 200,
        'error' => '',
        'data' => array(
            'ahead_by' => 2,
            'commits' => array(
                gh_commit_payload($shaLm, 'LM 9.6.2: zero-setup automated Connect with GitHub'),
                gh_commit_payload($shaPayhub, 'Payhub merchant settlement lock'),
            ),
            'files' => array(
                array('filename' => 'LM/includes/github.php', 'status' => 'modified', 'additions' => 5, 'deletions' => 1, 'changes' => 6),
                array('filename' => 'Payhub/app/Settlement.php', 'status' => 'modified', 'additions' => 4, 'deletions' => 0, 'changes' => 4),
            ),
        ),
    ),
));
$GLOBALS['lm_tiers_db'] = array(
    1 => $saasTier,
    2 => array(
        'id' => 2,
        'tier_name' => 'License Manager',
        'tier_code' => 'LM',
        'is_active' => 1,
        'github_repo' => 'org/mono',
        'github_branch' => 'main',
        'github_subdir' => 'LM/',
        'github_includes' => json_encode(array('LM')),
    ),
    3 => array(
        'id' => 3,
        'tier_name' => 'DGV7.0 NON-SAAS',
        'tier_code' => 'NON-SAAS',
        'is_active' => 1,
        'github_repo' => 'org/mono',
        'github_branch' => 'main',
        'github_subdir' => 'VTU/DGV7.0-NON-SAAS/',
        'github_includes' => json_encode(array('VTU/DGV7.0-NON-SAAS')),
    ),
);
$publishedBeforeCron = count($GLOBALS['lm_published']);
$cronSkip = lm_github_pull($pdo, 1, array('actor' => 'cron'));
check(
    'cron auto-pull skips publishing SAAS when commits only touched LM and Payhub',
    $cronSkip['ok'] === true && $cronSkip['status'] === 'up_to_date',
    $cronSkip['message']
);
check(
    'cron skip does not publish any new script_updates row',
    count($GLOBALS['lm_published']) === $publishedBeforeCron
);
check(
    'cron skip advances SAAS github_last_sha past sibling-only commits',
    $GLOBALS['lm_tiers_db'][1]['github_last_sha'] === $shaSaas2
        && $GLOBALS['lm_tiers_db'][1]['github_includes'] === $saasTier['github_includes']
);

// 5b. Unscoped whole-repo pull is refused when multiple projects share org/mono.
$unscopedSaas = $saasTier;
$unscopedSaas['github_subdir'] = '';
$unscopedSaas['github_includes'] = '';
$unscopedSaas['github_pulled_includes'] = '';
$GLOBALS['lm_tiers_db'][1] = $unscopedSaas;
install_monorepo_routes();
$unscopedPull = lm_github_pull($pdo, 1, array('force' => true));
check(
    'shared monorepo guard blocks unscoped whole-repo pull when sibling projects exist',
    $unscopedPull['ok'] === false && strpos($unscopedPull['message'], 'Multiple projects share org/mono') !== false,
    $unscopedPull['message']
);

// 5c. Selecting parent folder VTU (encompassing VTU/DGV7.0-NON-SAAS) is refused.
$GLOBALS['lm_tiers_db'][1] = $saasTier;
$parentPull = lm_github_pull($pdo, 1, array('force' => true, 'paths' => array('VTU')));
check(
    'shared monorepo guard blocks selecting parent folder VTU that encompasses sibling project',
    $parentPull['ok'] === false && strpos($parentPull['message'], 'encompasses sibling project') !== false,
    $parentPull['message']
);

// 5d. Selecting sibling folder LM inside SAAS is refused.
$crossFolderPull = lm_github_pull($pdo, 1, array('force' => true, 'paths' => array('VTU/DGV7.0-SAAS', 'LM')));
check(
    'shared monorepo guard blocks ticking LM folder inside SAAS project',
    $crossFolderPull['ok'] === false && strpos($crossFolderPull['message'], 'belongs to sibling project') !== false,
    $crossFolderPull['message']
);
check('all blocked monorepo pulls published zero updates', count($GLOBALS['lm_published']) === $publishedBeforeCron);

/* --------- 6. Refresh preview button & live cache-bypass wiring */

install_monorepo_routes();
$freshPreview = lm_github_preview($pdo, $saasTier, array('fresh' => true));
$allNoCache = !empty($GLOBALS['lm_api_calls']);
foreach ($GLOBALS['lm_api_calls'] as $call) {
    if (empty($call['options']['no_cache'])) {
        $allNoCache = false;
    }
}
check('fresh preview succeeds and sets no_cache on every GitHub API read', $freshPreview['ok'] === true && $allNoCache);

$uiSrc = (string) file_get_contents(__DIR__ . '/../admin/github-updates.php');
check(
    'github-updates.php wires previewBtn click handler to force-refresh preview',
    strpos($uiSrc, "el('previewBtn').addEventListener('click'") !== false
        && strpos($uiSrc, 'payload.refresh = \'1\'') !== false
);
$ajaxSrcFresh = (string) file_get_contents(__DIR__ . '/../admin/ajax_github.php');
check(
    'ajax_github.php preview passes fresh => !empty($_POST[\'refresh\']) and returns unchanged_in_scope + scope_warning',
    strpos($ajaxSrcFresh, "'fresh' => !empty(\$_POST['refresh'])") !== false
        && strpos($ajaxSrcFresh, "'unchanged_in_scope'") !== false
        && strpos($ajaxSrcFresh, "'scope_warning'") !== false
);

/* ---------------------------------------------------------------- cleanup */

$cleanup = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($GLOBALS['lm_test_base'], FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($cleanup as $item) {
    $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
}
@rmdir($GLOBALS['lm_test_base']);

echo "\n--- {$failures} of {$checks} check(s) failed\n";
exit($failures === 0 ? 0 : 1);
