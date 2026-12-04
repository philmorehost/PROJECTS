<?php
/**
 * tests/github_tree_test.php — the repository file listing behind the picker.
 *
 * A GitHub pull packages whatever this listing contains, so a listing that is
 * silently incomplete publishes an incomplete release. That is exactly what
 * happened: lm_github_tree() capped the whole response at 8,000 entries, this
 * repository grew to 8,966 files, and every file after the 8,000th vanished.
 *
 * On the admin picker the effect looked harmless and was not: the folders that
 * held the dropped files showed "0 files", because those folders had no files
 * in the list at all. VTU/DGV7.0-SAAS then packaged 2,404 of its 2,780 files —
 * 376 missing, including select-user.php and users-paystack.php.
 *
 * These checks pin the behaviour that matters: the cap is per top-level folder
 * (so one project can never crowd out another), the newest files are not
 * silently dropped, and anything elided is reported by folder so the UI can
 * say so rather than show a wrong "0 files".
 *
 * Usage: php tests/github_tree_test.php   (exit 0 = all pass)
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

if (!function_exists('lm_log')) {
    function lm_log($channel, $message) { /* silent under test */ }
}

/* ------------------------------------------------------------------ stubs */

/**
 * The git tree the tests run against.
 *
 * It reproduces the real shape of this monorepo: one big project folder that
 * comes first in API order and would exhaust a global cap on its own, then a
 * second project folder after it — the folder that used to show 0 files.
 */
$GLOBALS['lm_test_tree'] = array('tree' => array());

if (!function_exists('lm_github_request')) {
    function lm_github_request($path, $token = '', array $options = array())
    {
        return array('ok' => true, 'status' => 200, 'data' => $GLOBALS['lm_test_tree']);
    }
}

require_once __DIR__ . '/../includes/lm_config.php';
require_once __DIR__ . '/../includes/zip.php';
require_once __DIR__ . '/../includes/github.php';

/**
 * Build a tree: $count files under $folder, one per index.
 */
function make_tree(array $spec, $dirsOnly = array())
{
    $tree = array();
    foreach ($spec as $folder => $count) {
        for ($i = 1; $i <= $count; $i++) {
            $tree[] = array(
                'path' => $folder . '/file' . $i . '.php',
                'type' => 'blob',
                'size' => 100,
            );
        }
    }
    foreach ($dirsOnly as $dir) {
        $tree[] = array('path' => $dir, 'type' => 'tree');
    }
    return array('tree' => $tree, 'truncated' => false);
}

/* ------------------------------------------------------------------- cases */

// The reported layout: the big folder comes first and is larger than the cap.
$GLOBALS['lm_test_tree'] = make_tree(array(
    'VTU/DGV7.0-SAAS' => 120,
    'LM' => 40,
));

$out = lm_github_tree('o', 'r', 'main', '', 50);

check('tree is readable', !empty($out['ok']), (string) $out['error']);
check('every file is counted', $out['total'] === 160, 'total=' . $out['total']);

$byFolder = array();
foreach ($out['files'] as $file) {
    $top = strtok($file['path'], '/');
    $byFolder[$top] = isset($byFolder[$top]) ? $byFolder[$top] + 1 : 1;
}

// The heart of the bug: a folder after the big one must still be complete.
check(
    'a folder later in the listing is not starved by an earlier one',
    isset($byFolder['LM']) && $byFolder['LM'] === 40,
    'LM kept ' . (isset($byFolder['LM']) ? $byFolder['LM'] : 0) . ' of 40 — a global cap would keep 0'
);
check(
    'the large folder is capped, not dropped',
    isset($byFolder['VTU']) && $byFolder['VTU'] === 50,
    'VTU kept ' . (isset($byFolder['VTU']) ? $byFolder['VTU'] : 0) . ' of a 50 cap'
);

// 10 of the 120 VTU files were over the cap; LM lost nothing.
$elided = isset($out['elided']) ? $out['elided'] : null;
check('elided count is exact', $elided === 70, 'elided=' . var_export($elided, true));
check('truncation is reported', $out['truncated'] === true);
$blamed = isset($out['elided_by_folder']) && is_array($out['elided_by_folder'])
    ? array_keys($out['elided_by_folder'])
    : array();
check('no other folder is blamed', $blamed === array('VTU'), 'blamed: ' . implode(', ', $blamed));
check('the elided count is attributed by folder',
    isset($out['elided_by_folder']['VTU']) && $out['elided_by_folder']['VTU'] === 70,
    'VTU hidden=' . (isset($out['elided_by_folder']['VTU']) ? $out['elided_by_folder']['VTU'] : 'unset'));

/* --------------------------------------------------- a tree within the cap */

// The real repository after the fix: 8,966 files, default cap, nothing elided.
$GLOBALS['lm_test_tree'] = make_tree(array(
    'VTU/DGV7.0-SAAS' => 3000,
    'LM' => 500,
    'SMSP' => 400,
));

$full = lm_github_tree('o', 'r', 'main', '', 8000);
check('a tree inside the cap returns every file', count($full['files']) === 3900, count($full['files']) . ' of 3900');
check('nothing is elided', (isset($full['elided']) ? $full['elided'] : null) === 0);
check('nothing is reported as truncated', $full['truncated'] === false);
check('the elided map is empty',
    (isset($full['elided_by_folder']) ? $full['elided_by_folder'] : null) === array());

/* -------------------------------------------------- folders and directories */

$GLOBALS['lm_test_tree'] = make_tree(array('LM/admin' => 3), array('LM/lib', 'docs'));
$dirs = lm_github_tree('o', 'r', 'main', '', 8000);
check('explicit tree nodes are listed as folders', in_array('LM/lib', $dirs['dirs'], true),
    implode(', ', (array) $dirs['dirs']));
check('folders implied by file paths are listed', in_array('LM/admin', $dirs['dirs'], true));
check('top-level folders are reported',
    isset($dirs['folders']) && is_array($dirs['folders'])
        && in_array('LM', $dirs['folders'], true) && in_array('docs', $dirs['folders'], true),
    implode(', ', (array) ($dirs['folders'] ?? array())));

/* --------------------------------------------------- a folder that is empty */

// "0 files" must mean empty, and only empty. A folder with no blobs at all
// reports zero and no elided count, which is what lets the UI label it empty.
$GLOBALS['lm_test_tree'] = make_tree(array('LM' => 2), array('scratch'));
$empty = lm_github_tree('o', 'r', 'main', '', 50);
check('a folder with no files is present', in_array('scratch', $empty['dirs'], true));
check('it has no elided count', !isset($empty['elided_by_folder']['scratch']));
check('nothing is truncated when only empty folders exist', (isset($empty['truncated']) ? $empty['truncated'] : null) === false);

/* ------------------------------------------- packaging uses the full listing */

// The consequence the bug actually had: this is what a pull packages.
$GLOBALS['lm_test_tree'] = make_tree(array('VTU/DGV7.0-SAAS' => 120));
$listing = lm_github_tree('o', 'r', 'main', '', 8000);
$selection = lm_github_expand_selection($listing['files'], array('VTU/DGV7.0-SAAS'), 'VTU/DGV7.0-SAAS');
check('the whole project folder is packaged', count($selection['files']) === 120, count($selection['files']) . ' of 120');

/* ------------------------------------------------------------------ ledger */

echo "\n--- {$failures} of {$checks} check(s) failed\n";
exit($failures === 0 ? 0 : 1);
