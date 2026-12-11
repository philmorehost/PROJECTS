<?php
/**
 * admin/github-updates.php — publish an update straight from a GitHub branch.
 *
 * Works with public repositories and private ones (fine-grained or classic
 * personal access token). The version number and changelog are generated
 * automatically, then the ZIP is normalised, given a manifest and published
 * through exactly the same pipeline as a manual upload.
 */

require_once __DIR__ . '/../includes/app_ui.php';
lm_session_start();
lm_security_headers();

$pdo = lm_app_boot();

require_once __DIR__ . '/../includes/updates.php';
require_once __DIR__ . '/../includes/github.php';
require_once __DIR__ . '/../includes/guide.php';

$tiers = $pdo->query("SELECT * FROM script_tiers ORDER BY sort_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);

$projects = array();
foreach ($tiers as $tier) {
    $config = lm_github_tier_config($tier);
    $projects[] = array(
        'id' => (int) $tier['id'],
        'name' => $tier['tier_name'],
        'code' => $tier['tier_code'],
        'is_active' => !isset($tier['is_active']) || (int) $tier['is_active'] === 1,
        'repo' => $config['repo_input'],
        'repo_full' => ($config['owner'] !== '' ? $config['owner'] . '/' . $config['repo'] : ''),
        'branch' => $config['branch'],
        'subdir' => rtrim($config['subdir'], '/'),
        'has_token' => $config['has_token'],
        'token_source' => $config['token_source'],
        'version_source' => $config['version_source'],
        'increment' => $config['increment'],
        'changelog_format' => $config['changelog_format'],
        'changelog_mode' => $config['changelog_mode'],
        'auto_pull' => $config['auto_pull'],
        'last_sha' => $config['last_sha'],
        'last_pull_at' => $config['last_pull_at'],
        'next_version' => lm_next_version($pdo, (int) $tier['id'], $config['increment']),
    );
}

$cronUrl = lm_site_url('cron.php?key=' . rawurlencode(lm_get_cron_secret()));
$ghTokenState = lm_github_default_token_state();
$ghOAuthCfg = lm_github_oauth_config();
$ghFlash = null;
if (isset($_SESSION['lm_github_oauth_flash']) && is_array($_SESSION['lm_github_oauth_flash'])) {
    $ghFlash = $_SESSION['lm_github_oauth_flash'];
    unset($_SESSION['lm_github_oauth_flash']);
}

// What GitHub last told us about the quota, so the page can warn before a pull
// is refused rather than after. Free to read: it is a setting, not a request.
$quota = function_exists('lm_github_quota_report') ? lm_github_quota_report() : array();

$actionsHtml = lm_guide_help_button('github')
    . '<a class="lm-btn lm-btn--ghost" href="settings.php#github">' . lm_icon('github') . ($ghTokenState['state'] === 'ok' ? ' GitHub connected' : ' Connect GitHub') . '</a>'
    . '<a class="lm-btn lm-btn--ghost" href="updates.php">' . lm_icon('rocket') . ' Manual upload</a>'
    . '<a class="lm-btn lm-btn--glow" href="projects.php">' . lm_icon('layers') . ' Projects</a>';

lm_app_start('GitHub pull', array(
    'subtitle' => 'Publish straight from a branch. The package is normalised, the version is bumped and the changelog is written from the commits.',
    'active'   => 'github',
    'actions'  => $actionsHtml,
));
?>

<?php if ($ghFlash !== null && !empty($ghFlash['message'])): ?>
    <?php if (($ghFlash['type'] ?? '') === 'ok'): ?>
        <?php lm_alert('ok', (string) $ghFlash['message']); ?>
    <?php elseif (($ghFlash['type'] ?? '') === 'warn'): ?>
        <div class="lm-note lm-note--warn" role="status" style="margin-bottom:16px">
            <?= lm_icon('alert') ?>
            <span><?= lm_e((string) $ghFlash['message']) ?></span>
        </div>
    <?php else: ?>
        <?php lm_alert('error', (string) $ghFlash['message']); ?>
    <?php endif; ?>
<?php endif; ?>

<div class="card" id="ghSharedConnCard" style="margin-bottom:16px">
    <div class="card-body" style="display:flex;justify-content:space-between;align-items:center;gap:14px;flex-wrap:wrap;padding:14px 18px">
        <?php if ($ghTokenState['state'] === 'ok'): ?>
            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
                <span class="badge badge-green" id="ghSharedConnBadge">
                    Connected<?= $ghOAuthCfg['connected_login'] !== '' ? ' · @' . lm_e($ghOAuthCfg['connected_login']) : '' ?>
                </span>
                <span class="tiny" style="color:#334155">
                    Shared connection active (<code><?= lm_e($ghTokenState['masked']) ?></code>) — covers <strong>private &amp; public</strong> repositories and <code>cron.php</code> automated pulls.
                </span>
            </div>
            <a class="btn btn-ghost btn-sm" href="settings.php#github">Manage connection</a>
        <?php else: ?>
            <div>
                <strong style="font-size:13.5px;display:block;color:#0f172a">Connect GitHub once for private &amp; public repositories</strong>
                <span class="tiny muted">One encrypted connection powers the repository picker, manual pulls, and <code>cron.php</code> automated pulls.</span>
            </div>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                <?php if ($ghOAuthCfg['mode'] === 'redirect'): ?>
                    <form method="POST" action="github-oauth.php" style="margin:0">
                        <?= lm_csrf_field() ?>
                        <input type="hidden" name="return_to" value="github-updates.php">
                        <button type="submit" class="btn btn-primary btn-sm">
                            <?= lm_icon('github') ?> Connect with GitHub
                        </button>
                    </form>
                    <a class="btn btn-ghost btn-sm" href="settings.php#github">Settings</a>
                <?php elseif ($ghOAuthCfg['mode'] === 'device' && !empty($projects)): ?>
                    <button type="button" class="btn btn-primary btn-sm" id="ghQuickDeviceBtn">
                        <?= lm_icon('github') ?> Connect with GitHub
                    </button>
                    <a class="btn btn-ghost btn-sm" href="settings.php#github">Settings</a>
                <?php else: ?>
                    <a class="btn btn-primary btn-sm" href="settings.php#github">
                        <?= lm_icon('github') ?> Connect with GitHub
                    </a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
    <div id="ghQuickDeviceBox" hidden style="border-top:1px solid #e2e8f0;padding:12px 18px;background:#f8fafc">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap">
            <span class="tiny">Enter code <strong class="mono" id="ghQuickDeviceCode" style="font-size:15px;letter-spacing:1.5px">—</strong> on GitHub to authorize private &amp; public repo access:</span>
            <div style="display:flex;gap:8px;align-items:center">
                <a class="btn btn-primary btn-sm" id="ghQuickDeviceLink" href="https://github.com/login/device" target="_blank" rel="noopener">Open GitHub</a>
                <span class="badge badge-indigo" id="ghQuickDeviceStatus">Waiting…</span>
            </div>
        </div>
    </div>
</div>

<?php if (empty($projects)): ?>
    <section class="lm-panel">
        <?php lm_app_empty(
            'layers',
            'No project to pull into',
            'A GitHub pull publishes into a script project, so create one first — it holds the repository, the version history and the licence pool.',
            '<a class="lm-btn lm-btn--glow" href="projects.php">' . lm_icon('plus') . ' Create a project</a>'
        ); ?>
    </section>
<?php else: ?>

<div class="card">
    <div class="card-body" style="display:flex;gap:14px;align-items:center;flex-wrap:wrap;padding-bottom:14px;">
        <div style="flex:1;min-width:240px;">
            <label style="font-size:12.5px;font-weight:700;color:#334155;display:block;margin-bottom:7px;">Script project</label>
            <select class="select" id="tierSelect">
                <?php foreach ($projects as $project): ?>
                    <option value="<?= $project['id'] ?>"<?= $project['is_active'] ? '' : ' disabled' ?>>
                        <?= htmlspecialchars($project['name']) ?> (<?= htmlspecialchars($project['code']) ?>)<?= $project['is_active'] ? '' : ' — archived' ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div style="min-width:160px;">
            <div class="tiny muted">Linked repository</div>
            <div class="mono" style="font-weight:700;margin-top:6px;font-size:13px;" id="repoLabel">—</div>
        </div>
        <div style="min-width:130px;">
            <div class="tiny muted">Last pull</div>
            <div style="font-weight:700;margin-top:6px;font-size:13px;" id="lastPullLabel">never</div>
        </div>
    </div>
</div>

<div id="quotaBanner" hidden></div>

<div style="display:grid;grid-template-columns:minmax(320px,430px) minmax(320px,1fr);gap:20px;align-items:start;">
    <!-- CONFIG -->
    <div class="card" style="margin:0;">
        <div class="card-head">
            <div>
                <h2>Repository settings</h2>
                <p>Tokens are encrypted at rest. Projects without their own token use the shared one from Settings.</p>
            </div>
            <span class="badge badge-cyan" id="tokenBadge">No token</span>
        </div>
        <div class="card-body">
            <form id="configForm">
                <div class="field">
                    <label for="githubRepo">Repository</label>
                    <div class="repo-picker" id="repoPicker">
                        <div class="repo-input-row">
                            <input class="input mono" type="text" id="githubRepo" name="github_repo"
                                   placeholder="Start typing — or pick from the list" autocomplete="off" spellcheck="false">
                            <button class="btn btn-ghost btn-sm" type="button" id="repoRefreshBtn" title="Reload the list from GitHub">↻</button>
                        </div>
                        <div class="repo-menu" id="repoMenu" hidden>
                            <div class="repo-menu-head">
                                <input type="search" id="repoFilter" placeholder="Search repositories…" autocomplete="off">
                                <span class="repo-menu-count" id="repoCount">—</span>
                            </div>
                            <div class="repo-menu-list" id="repoList"></div>
                            <div class="repo-menu-foot" id="repoFoot"></div>
                        </div>
                    </div>
                    <div class="hint" id="repoHint">Loading the repositories your token can see…</div>
                </div>
                <div class="grid-2">
                    <div class="field">
                        <label for="githubBranch">Branch</label>
                        <input class="input mono" type="text" id="githubBranch" name="github_branch" list="branchList" placeholder="main" autocomplete="off">
                        <datalist id="branchList"></datalist>
                        <div class="hint">Picked automatically from the repository — empty = its default branch.</div>
                    </div>
                    <div class="field">
                        <label for="githubSubdir">Default folder <span class="muted tiny">(optional)</span></label>
                        <input class="input mono" type="text" id="githubSubdir" name="github_subdir" placeholder="LM">
                        <div class="hint">Applied to auto-pull. Pick it visually in the file tree on the right.</div>
                    </div>
                </div>
                <div class="field">
                    <label>GitHub authentication</label>
                    <?php if ($ghTokenState['state'] === 'ok'): ?>
                        <div style="border:1px solid #bbf7d0;background:#f0fdf4;border-radius:10px;padding:10px 12px;display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap">
                            <span class="tiny" style="color:#166534;font-weight:600">
                                ✓ Connected<?= $ghOAuthCfg['connected_login'] !== '' ? ' as @' . lm_e($ghOAuthCfg['connected_login']) : '' ?> (private &amp; public + cron)
                            </span>
                            <a href="settings.php#github" class="tiny" style="color:#4f46e5;font-weight:700">Manage</a>
                        </div>
                    <?php else: ?>
                        <div style="border:1px solid #e2e8f0;background:#f8fafc;border-radius:10px;padding:10px 12px;display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap">
                            <span class="tiny muted">No manual token needed — connect once for all repos.</span>
                            <?php if ($ghOAuthCfg['mode'] === 'redirect'): ?>
                                <button class="btn btn-primary btn-sm" type="button" data-gh-redirect-connect>
                                    <?= lm_icon('github') ?> Connect with GitHub
                                </button>
                            <?php else: ?>
                                <button class="btn btn-primary btn-sm" type="button" data-gh-quick-connect>
                                    <?= lm_icon('github') ?> Connect with GitHub
                                </button>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <details style="margin-top:8px">
                        <summary class="tiny muted" style="cursor:pointer;user-select:none;font-weight:600">
                            Override token for this project only (optional)
                        </summary>
                        <div style="padding-top:8px">
                            <input class="input mono" type="password" id="githubToken" name="github_token" autocomplete="new-password" placeholder="Leave blank to use shared GitHub connection">
                            <div class="hint" style="display:flex;justify-content:space-between;gap:10px;align-items:center;flex-wrap:wrap;">
                                <span>Leave blank to use your <a href="settings.php#github" style="color:#4f46e5;font-weight:700;">connected GitHub account</a>.</span>
                                <button class="btn btn-ghost btn-sm" type="button" id="clearTokenBtn">Remove project token</button>
                            </div>
                        </div>
                    </details>
                </div>
                <div class="grid-2">
                    <div class="field">
                        <label for="githubIncrement">Version bump</label>
                        <select class="select" id="githubIncrement" name="github_increment">
                            <option value="patch">Patch — 7.02 → 7.03</option>
                            <option value="minor">Minor — 1.2.9 → 1.3.0</option>
                            <option value="major">Major — 1.2.9 → 2.0.0</option>
                        </select>
                    </div>
                    <div class="field">
                        <label for="githubVersionSource">Version source</label>
                        <select class="select" id="githubVersionSource" name="github_version_source">
                            <option value="auto_increment">Auto-increment from last release</option>
                            <option value="git_tag">Use latest git tag when newer</option>
                        </select>
                    </div>
                </div>
                <div class="grid-2">
                    <div class="field">
                        <label for="githubChangelogFormat">Changelog format</label>
                        <select class="select" id="githubChangelogFormat" name="github_changelog_format">
                            <option value="html">HTML</option>
                            <option value="text">Plain text</option>
                        </select>
                    </div>
                    <div class="field">
                        <label for="githubChangelogMode">Changelog source</label>
                        <select class="select" id="githubChangelogMode" name="github_changelog_mode">
                            <option value="commits">Commit messages</option>
                            <option value="files">Changed files</option>
                            <option value="both">Both</option>
                        </select>
                    </div>
                </div>
                <label class="switch" style="margin-bottom:16px;">
                    <input type="checkbox" id="githubAutoPull" name="github_auto_pull" value="1">
                    <span class="txt">
                        <strong>Auto-pull every 30 minutes</strong>
                        <small>Only when <code>cron.php</code> runs. Leave off until you trust the branch — pulled commits are published immediately.</small>
                    </span>
                </label>
                <div style="display:flex;gap:9px;flex-wrap:wrap;">
                    <button class="btn btn-primary" type="submit">Save settings</button>
                    <button class="btn btn-ghost" type="button" id="testBtn">Test connection</button>
                </div>
            </form>
        </div>
    </div>

    <!-- PICKER / PREVIEW / PULL -->
    <div>
        <div class="card" style="margin:0 0 20px;">
            <div class="card-head">
                <div>
                    <h2>What goes into the update</h2>
                    <p>Tick the folders and files to package. One repository can hold every project.</p>
                </div>
                <button class="btn btn-ghost btn-sm" type="button" id="reloadTreeBtn">↻ Load files</button>
            </div>
            <div class="card-body" style="padding-bottom:16px;">
                <div class="tree-bar">
                    <input class="input" type="text" id="treeSearch" placeholder="Filter files… (e.g. updates.php, .php)" style="flex:1;min-width:170px;padding:9px 12px;">
                    <button class="btn btn-ghost btn-sm" type="button" id="selectAllBtn">Select all</button>
                    <button class="btn btn-ghost btn-sm" type="button" id="clearSelBtn">Clear</button>
                </div>

                <div class="tree" id="treeBox">
                    <div class="empty" style="padding:26px 18px;font-size:12.5px;">
                        Press <strong>Load files</strong> to browse the repository.
                    </div>
                </div>

                <div class="tree-status" id="treeStatus">
                    No file list loaded yet.
                </div>

                <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px;">
                    <button class="btn btn-ghost btn-sm" type="button" id="saveSelectionBtn">💾 Save selection</button>
                    <button class="btn btn-ghost btn-sm" type="button" id="selectSubdirBtn">Select the “sub-folder” above</button>
                </div>
            </div>
        </div>

        <div class="card" style="margin:0 0 20px;">
            <div class="card-head">
                <div>
                    <h2>Next release</h2>
                    <p id="previewSubtitle">Load the changes waiting on the branch.</p>
                </div>
                <button class="btn btn-ghost btn-sm" type="button" id="previewBtn">↻ Refresh preview</button>
            </div>
            <div class="card-body" id="previewBody">
                <div class="empty" style="padding:30px 0;">Choose a project and press “Refresh preview”.</div>
            </div>
        </div>

        <div id="pullJobCard"></div>

        <div class="card" style="margin:0;">
            <div class="card-head">
                <div>
                    <h2>Pull history</h2>
                    <p>Audit trail of every GitHub publish.</p>
                </div>
            </div>
            <div style="overflow-x:auto;" id="pullsBody">
                <div class="empty">No pulls yet.</div>
            </div>
        </div>
    </div>
</div>

<div class="lm-note" style="margin-top:22px">
    <?= lm_icon('clock') ?>
    <span><strong>Auto-pull runs from cron:</strong> <code style="word-break:break-all"><?= lm_e($cronUrl) ?></code>
        — call it every few minutes and any project with auto-pull on is published the moment its branch moves.</span>
</div>

<script>
    const PROJECTS = <?= json_encode($projects, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) ?>;
    const QUOTA = <?= json_encode($quota, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) ?>;
    let currentProject = null;
    let previewData = null;

    const el = id => document.getElementById(id);

    /*
     * Route this page's AJAX through a wrapper that adopts the quota figure the
     * server attaches to every reply. Doing it here rather than at each of the
     * fifteen call sites means no future call can forget to update the banner.
     */
    const post = async function (url, data) {
        const result = await window.lmPost(url, data);
        adoptQuota(result);
        return result;
    };

    function projectById(id) {
        return PROJECTS.find(p => String(p.id) === String(id)) || null;
    }

    /* =====================================================================
     * Repository file picker
     * =====================================================================
     * Selection state is a set of file paths. Folder checkboxes tick/untick
     * every descendant, and render as indeterminate when only part of the
     * folder is picked. When the selection is sent to PHP it is compressed
     * back into folder selectors, so a 5,000-file folder costs one entry.
     */
    const PICKER = {
        loaded: false,
        loading: false,
        files: [],          // [{path, size}]
        dirs: [],           // ['LM', 'LM/admin', ...]
        children: {},       // dirPath -> { dirs: [], files: [] }
        dirFiles: {},       // dirPath -> [file paths]
        dirBytes: {},       // dirPath -> total bytes
        expanded: new Set(),
        selected: new Set(),
        query: '',
        cut: {}             // top-level folder -> files the server could not list
    };

    function fmtBytes(bytes) {
        bytes = Number(bytes) || 0;
        if (bytes < 1024) return bytes + ' B';
        if (bytes < 1048576) return (bytes / 1024).toFixed(1) + ' KB';
        if (bytes < 1073741824) return (bytes / 1048576).toFixed(1) + ' MB';
        return (bytes / 1073741824).toFixed(2) + ' GB';
    }

    function dirOf(path) {
        const i = path.lastIndexOf('/');
        return i === -1 ? '' : path.slice(0, i);
    }

    function baseOf(path) {
        const i = path.lastIndexOf('/');
        return i === -1 ? path : path.slice(i + 1);
    }

    function buildIndex() {
        PICKER.children = { '': { dirs: [], files: [] } };
        PICKER.dirFiles = {};
        PICKER.dirBytes = {};

        PICKER.dirs.forEach(dir => {
            if (!PICKER.children[dir]) PICKER.children[dir] = { dirs: [], files: [] };
            PICKER.dirFiles[dir] = [];
            PICKER.dirBytes[dir] = 0;
            const parent = dirOf(dir);
            if (!PICKER.children[parent]) PICKER.children[parent] = { dirs: [], files: [] };
            PICKER.children[parent].dirs.push(dir);
        });

        PICKER.files.forEach(file => {
            const parent = dirOf(file.path);
            if (!PICKER.children[parent]) PICKER.children[parent] = { dirs: [], files: [] };
            PICKER.children[parent].files.push(file);
        });

        // Descendant file list per folder (used by checkboxes and totals).
        const dirsByDepth = PICKER.dirs.slice().sort((a, b) => b.split('/').length - a.split('/').length);
        dirsByDepth.forEach(dir => {
            PICKER.dirFiles[dir] = [];
            PICKER.dirBytes[dir] = 0;
            PICKER.children[dir].files.forEach(file => {
                PICKER.dirFiles[dir].push(file.path);
                PICKER.dirBytes[dir] += Number(file.size) || 0;
            });
            PICKER.children[dir].dirs.forEach(child => {
                PICKER.dirFiles[dir] = PICKER.dirFiles[dir].concat(PICKER.dirFiles[child] || []);
                PICKER.dirBytes[dir] += PICKER.dirBytes[child] || 0;
            });
        });

        Object.keys(PICKER.children).forEach(dir => {
            PICKER.children[dir].dirs.sort();
            PICKER.children[dir].files.sort((a, b) => a.path.localeCompare(b.path));
        });
    }

    function dirState(dir) {
        const files = PICKER.dirFiles[dir] || [];
        if (!files.length) return 'none';
        let checked = 0;
        files.forEach(path => { if (PICKER.selected.has(path)) checked++; });
        if (checked === 0) return 'none';
        return checked === files.length ? 'all' : 'some';
    }

    function toggleDir(dir, on) {
        (PICKER.dirFiles[dir] || []).forEach(path => {
            if (on) PICKER.selected.add(path); else PICKER.selected.delete(path);
        });
    }

    function renderTree() {
        const box = el('treeBox');
        if (!PICKER.loaded) return;

        if (!PICKER.files.length) {
            box.innerHTML = '<div class="empty" style="padding:24px;font-size:12.5px;">The repository is empty on this branch.</div>';
            return;
        }

        // Filter mode: flat list of matching files.
        if (PICKER.query !== '') {
            const term = PICKER.query.toLowerCase();
            const matches = PICKER.files.filter(file => file.path.toLowerCase().indexOf(term) !== -1).slice(0, 400);
            if (!matches.length) {
                box.innerHTML = '<div class="empty" style="padding:24px;font-size:12.5px;">No file matches “' + escapeHtml(PICKER.query) + '”.</div>';
                return;
            }
            let html = '';
            matches.forEach(file => {
                const on = PICKER.selected.has(file.path);
                html += '<div class="tree-row">'
                    + '<button class="twisty empty" type="button"></button>'
                    + '<input type="checkbox" class="tree-check" data-type="file" data-path="' + escapeHtml(file.path) + '"' + (on ? ' checked' : '') + '>'
                    + '<span class="fname" title="' + escapeHtml(file.path) + '">' + escapeHtml(file.path) + '</span>'
                    + '<span class="fmeta">' + fmtBytes(file.size) + '</span>'
                    + '</div>';
            });
            if (matches.length === 400) {
                html += '<div class="tree-row" style="justify-content:center;color:#94a3b8;font-size:11px;">Showing the first 400 matches — refine the filter.</div>';
            }
            box.innerHTML = html;
            return;
        }

        let html = '';
        const root = PICKER.children[''] || { dirs: [], files: [] };

        root.files.forEach(file => {
            html += fileRow(file, 0);
        });
        root.dirs.forEach(dir => {
            html += dirRows(dir, 0);
        });

        box.innerHTML = html;
        syncIndeterminate();
    }

    function fileRow(file, depth) {
        const on = PICKER.selected.has(file.path);
        return '<div class="tree-row" style="padding-left:' + (10 + depth * 16) + 'px;">'
            + '<button class="twisty empty" type="button"></button>'
            + '<input type="checkbox" class="tree-check" data-type="file" data-path="' + escapeHtml(file.path) + '"' + (on ? ' checked' : '') + '>'
            + '<span class="fname" title="' + escapeHtml(file.path) + '">' + escapeHtml(baseOf(file.path)) + '</span>'
            + '<span class="fmeta">' + fmtBytes(file.size) + '</span>'
            + '</div>';
    }

    function dirRows(dir, depth) {
        const expanded = PICKER.expanded.has(dir);
        const count = (PICKER.dirFiles[dir] || []).length;
        const state = dirState(dir);

        let html = '<div class="tree-row is-dir" style="padding-left:' + (10 + depth * 16) + 'px;">'
            + '<button class="twisty" type="button" data-toggle="' + escapeHtml(dir) + '">' + (expanded ? '▼' : '▶') + '</button>'
            + '<input type="checkbox" class="tree-check" data-type="dir" data-path="' + escapeHtml(dir) + '"'
            + (state === 'all' ? ' checked' : '') + ' data-state="' + state + '">'
            + '<span class="fname" title="' + escapeHtml(dir) + '">' + escapeHtml(baseOf(dir)) + '</span>'
            + dirCountLabel(count, dir)
            + '</div>';

        if (expanded) {
            const node = PICKER.children[dir] || { dirs: [], files: [] };
            node.dirs.forEach(child => { html += dirRows(child, depth + 1); });
            node.files.forEach(file => { html += fileRow(file, depth + 1); });
        }

        return html;
    }

    /*
     * The count next to a folder.
     *
     * "0 files" used to mean two different things — a folder that is genuinely
     * empty, and one whose files the server never sent because the repo
     * outgrew the listing cap. Both showed "0 files" and looked identical, so
     * a partial list was indistinguishable from a complete one. PICKER.cut
     * names the folders that were cut off, and they say so.
     */
    function dirCountLabel(count, dir) {
        // Only a top-level folder can be cut: the cap is applied per project.
        const top = String(dir).split('/')[0];
        const cut = PICKER.cut && PICKER.cut[top] && String(dir) === top ? PICKER.cut[top] : 0;
        if (cut) {
            return '<span class="fcount is-elided" title="This folder is larger than the listing limit, '
                + 'so some of its files are not shown and cannot be ticked.">'
                + count + ' of ' + (count + cut) + ' files · some hidden</span>';
        }
        if (count === 0) {
            return '<span class="fcount is-empty" title="This folder has no files on this branch.">empty</span>';
        }
        return '<span class="fcount">' + count + ' file' + (count === 1 ? '' : 's') + '</span>';
    }

    function syncIndeterminate() {
        document.querySelectorAll('#treeBox .tree-check[data-type="dir"]').forEach(input => {
            const state = dirState(input.getAttribute('data-path'));
            input.checked = state === 'all';
            input.indeterminate = state === 'some';
        });
    }

    function projectRootField() {
        return (el('githubSubdir').value || '').trim().replace(/^\/+|\/+$/g, '');
    }

    function selectionSummary() {
        if (!PICKER.loaded) return { count: 0, bytes: 0, root: '', selectors: [], all: false };

        let count = 0;
        let bytes = 0;
        const sizes = {};

        PICKER.files.forEach(file => { sizes[file.path] = Number(file.size) || 0; });
        PICKER.selected.forEach(path => {
            if (sizes[path] !== undefined) {
                count++;
                bytes += sizes[path];
            }
        });

        // Compress full folders into single selectors.
        const selectors = [];
        const covered = new Set();
        const dirsByDepth = PICKER.dirs.slice().sort((a, b) => a.split('/').length - b.split('/').length);

        dirsByDepth.forEach(dir => {
            const files = PICKER.dirFiles[dir] || [];
            if (!files.length) return;
            let allSelected = true;
            let alreadyCovered = true;
            files.forEach(path => {
                if (!PICKER.selected.has(path)) allSelected = false;
                if (!covered.has(path)) alreadyCovered = false;
            });
            if (allSelected && !alreadyCovered) {
                selectors.push(dir);
                files.forEach(path => covered.add(path));
            }
        });

        PICKER.selected.forEach(path => {
            if (sizes[path] !== undefined && !covered.has(path)) selectors.push(path);
        });

        // Prefer the project's own folder when everything selected lives inside
        // it, so ticking one file keeps its path (admin/updates.php) instead of
        // collapsing it to the archive root.
        const selectedFiles = Array.from(PICKER.selected);
        let root = commonRoot(selectedFiles);
        const projectRoot = projectRootField();

        if (projectRoot && selectedFiles.length) {
            const inside = selectedFiles.every(path => path.indexOf(projectRoot + '/') === 0);
            if (inside) root = projectRoot;
        }

        return {
            count: count,
            bytes: bytes,
            root: root,
            selectors: selectors,
            all: count === 0
        };
    }

    function commonRoot(paths) {
        if (!paths.length) return '';
        let common = null;
        paths.forEach(path => {
            const dir = dirOf(path);
            if (common === null) { common = dir; return; }
            if (common === '') return;
            const a = common.split('/');
            const b = dir === '' ? [] : dir.split('/');
            const shared = [];
            const limit = Math.min(a.length, b.length);
            for (let i = 0; i < limit; i++) {
                if (a[i] !== b[i]) break;
                shared.push(a[i]);
            }
            common = shared.join('/');
        });
        return common || '';
    }

    function updateStatus() {
        const status = el('treeStatus');
        if (!PICKER.loaded) {
            status.innerHTML = 'No file list loaded yet.';
            return;
        }

        const summary = selectionSummary();
        const strip = summary.root ? summary.root + '/' : 'repository root';

        if (summary.all) {
            status.innerHTML = '⚠ Nothing ticked — the <strong>entire repository</strong> will be packaged '
                + '(' + PICKER.files.length + ' files). Tick a folder to narrow it down.';
        } else {
            status.innerHTML = '📦 <strong>' + summary.count + '</strong> file' + (summary.count === 1 ? '' : 's')
                + ' · ' + fmtBytes(summary.bytes)
                + ' · root <strong>' + escapeHtml(strip) + '</strong>'
                + (summary.root ? ' <span style="color:#64748b;">(files land at the ZIP root)</span>' : '')
                + '<br><span style="color:#94a3b8;">Saved as ' + summary.selectors.length + ' selector'
                + (summary.selectors.length === 1 ? '' : 's') + '</span>';
        }
    }

    /* -----------------------------------------------------------------
     * Repository list — every repo the shared token can see, fetched once
     * per page load (server caches for 5 minutes) and searchable.
     * ----------------------------------------------------------------- */
    const REPOS = {
        loaded: false,
        loading: false,
        items: [],
        query: '',
        truncated: false,
        fetchedAt: 0,
        error: ''
    };

    function repoMenuOpen() {
        el('repoMenu').hidden = false;
    }

    function repoMenuClose() {
        el('repoMenu').hidden = true;
    }

    function repoMatches(item, query) {
        if (!query) return true;
        const haystack = (item.full_name + ' ' + (item.description || '') + ' ' + (item.owner || '')).toLowerCase();
        return query.toLowerCase().split(/\s+/).filter(Boolean).every(part => haystack.indexOf(part) !== -1);
    }

    function timeAgo(unix) {
        if (!unix) return 'just now';
        const seconds = Math.max(0, Math.round(Date.now() / 1000 - unix));
        if (seconds < 60) return 'just now';
        if (seconds < 3600) return Math.round(seconds / 60) + ' min ago';
        if (seconds < 86400) return Math.round(seconds / 3600) + ' h ago';
        return Math.round(seconds / 86400) + ' d ago';
    }

    function renderRepoMenu() {
        const box = el('repoList');

        if (REPOS.loading) {
            box.innerHTML = '<div class="repo-empty">Loading repositories from GitHub…</div>';
            el('repoCount').textContent = '…';
            return;
        }

        if (REPOS.error) {
            box.innerHTML = '<div class="repo-empty">' + escapeHtml(REPOS.error) + '</div>';
            el('repoCount').textContent = '—';
            return;
        }

        const items = REPOS.items.filter(item => repoMatches(item, REPOS.query));
        el('repoCount').textContent = items.length + ' / ' + REPOS.items.length;

        if (!items.length) {
            box.innerHTML = REPOS.items.length
                ? '<div class="repo-empty">No repository matches “' + escapeHtml(REPOS.query) + '”.</div>'
                : '<div class="repo-empty">This token cannot see any repository.</div>';
            return;
        }

        const current = (el('githubRepo').value || '').trim().toLowerCase();
        let html = '';

        items.slice(0, 200).forEach(item => {
            const active = item.full_name.toLowerCase() === current;
            html += '<div class="repo-item' + (active ? ' active' : '') + '" data-repo="' + escapeHtml(item.full_name) + '"'
                + ' data-branch="' + escapeHtml(item.default_branch || '') + '" tabindex="0">'
                + '<span aria-hidden="true">' + (item.private ? '🔒' : '🌐') + '</span>'
                + '<div style="flex:1;min-width:0;">'
                + '<div class="name">' + escapeHtml(item.full_name) + '</div>'
                + (item.description ? '<div class="meta">' + escapeHtml(item.description) + '</div>' : '')
                + '</div>'
                + (item.fork ? '<span class="badge badge-slate">fork</span>' : '')
                + (item.archived ? '<span class="badge badge-amber">archived</span>' : '')
                + '</div>';
        });

        if (items.length > 200) {
            html += '<div class="repo-empty">' + (items.length - 200) + ' more matches — keep typing to narrow it down.</div>';
        }

        box.innerHTML = html;
        el('repoFoot').textContent = REPOS.truncated
            ? 'Showing the 500 most recently updated repositories.'
            : '';
    }

    async function loadRepos(force) {
        if (REPOS.loading) return;
        if (REPOS.loaded && !force) {
            renderRepoMenu();
            return;
        }

        REPOS.loading = true;
        REPOS.error = '';
        renderRepoMenu();

        const result = await post('ajax_github.php', {
            action: 'repos',
            tier_id: currentProject ? currentProject.id : 0,
            refresh: force ? 1 : 0
        });

        REPOS.loading = false;

        if (result.status === 'error') {
            REPOS.loaded = false;
            REPOS.error = result.message;
            el('repoHint').innerHTML = 'Could not list repositories — you can still type <code>owner/repo</code>.';
            renderRepoMenu();
            return;
        }

        REPOS.items = result.repos || [];
        REPOS.loaded = true;
        REPOS.truncated = !!result.truncated;
        REPOS.fetchedAt = result.fetched_at || 0;

        el('repoHint').innerHTML = '📚 <strong>' + REPOS.items.length + '</strong> repositor'
            + (REPOS.items.length === 1 ? 'y' : 'ies')
            + ' visible to your ' + (result.token_source === 'project' ? 'project' : 'shared') + ' token'
            + (REPOS.truncated ? ' (newest 500)' : '')
            + ' · updated ' + timeAgo(REPOS.fetchedAt) + '. Click the field to browse.';

        renderRepoMenu();
    }

    async function loadBranches() {
        if (!currentProject) return;

        const repo = el('githubRepo').value.trim();
        if (!repo) return;

        const result = await post('ajax_github.php', {
            action: 'branches',
            tier_id: currentProject.id,
            repo: repo,
            branch: el('githubBranch').value.trim()
        });

        if (result.status !== 'success') return;

        el('branchList').innerHTML = (result.branches || [])
            .map(branch => '<option value="' + escapeHtml(branch) + '"></option>')
            .join('');

        if (!el('githubBranch').value && result.branch) {
            el('githubBranch').placeholder = result.branch;
        }
    }

    async function chooseRepo(fullName, defaultBranch) {
        el('githubRepo').value = fullName;
        el('githubBranch').value = '';
        el('githubBranch').placeholder = defaultBranch || 'default branch';
        repoMenuClose();
        REPOS.query = '';
        el('repoFilter').value = '';

        await loadBranches();
        await loadTree();
        loadPreview(true);
    }

    el('githubRepo').addEventListener('focus', function () {
        repoMenuOpen();
        loadRepos(false);
    });

    el('githubRepo').addEventListener('input', function () {
        REPOS.query = this.value.trim();
        repoMenuOpen();
        renderRepoMenu();
    });

    el('githubRepo').addEventListener('keydown', function (event) {
        if (event.key !== 'Enter') return;
        event.preventDefault();

        const first = el('repoList').querySelector('.repo-item');
        if (!el('repoMenu').hidden && first) {
            chooseRepo(first.dataset.repo, first.dataset.branch);
        } else {
            repoMenuClose();
            loadBranches();
            loadTree();
        }
    });

    el('repoFilter').addEventListener('input', function () {
        REPOS.query = this.value.trim();
        renderRepoMenu();
    });

    el('repoFilter').addEventListener('keydown', function (event) {
        if (event.key !== 'Enter') return;
        event.preventDefault();
        const first = el('repoList').querySelector('.repo-item');
        if (first) chooseRepo(first.dataset.repo, first.dataset.branch);
    });

    el('repoList').addEventListener('click', function (event) {
        const item = event.target.closest('.repo-item');
        if (item) chooseRepo(item.dataset.repo, item.dataset.branch);
    });

    el('repoList').addEventListener('keydown', function (event) {
        if (event.key !== 'Enter') return;
        const item = event.target.closest('.repo-item');
        if (item) chooseRepo(item.dataset.repo, item.dataset.branch);
    });

    el('repoRefreshBtn').addEventListener('click', async function () {
        repoMenuOpen();
        await loadRepos(true);
    });

    document.addEventListener('click', function (event) {
        if (!event.target.closest('#repoPicker')) repoMenuClose();
    });

    async function loadTree() {
        if (!currentProject) return;
        const button = el('reloadTreeBtn');
        button.disabled = true;
        button.textContent = 'Loading…';
        PICKER.loading = true;

        const result = await post('ajax_github.php', {
            action: 'tree',
            tier_id: currentProject.id,
            repo: el('githubRepo').value.trim(),
            branch: el('githubBranch').value.trim()
        });

        PICKER.loading = false;
        button.disabled = false;
        button.textContent = '↻ Load files';

        if (result.status === 'error') {
            el('treeBox').innerHTML = '<div class="banner banner-err" style="margin:12px;">' + escapeHtml(result.message) + '</div>';
            el('treeStatus').textContent = 'Could not load the file list.';
            return;
        }

        PICKER.files = result.files || [];
        PICKER.dirs = result.dirs || [];
        PICKER.cut = result.elided || {};
        PICKER.selected = new Set();
        PICKER.expanded = new Set();
        PICKER.query = '';
        el('treeSearch').value = '';
        PICKER.loaded = true;

        // Remember the project root so cron auto-pull and later pulls agree.
        if (!projectRootField() && result.selection && result.selection.root) {
            el('githubSubdir').value = result.selection.root;
        }

        buildIndex();

        // Restore the saved selection, then fall back to the default folder.
        const stored = (result.includes && result.includes.length) ? result.includes : [];
        if (stored.length) {
            stored.forEach(selector => selectPath(selector, true));
        } else if (result.selection && result.selection.root) {
            selectPath(result.selection.root, true);
        }

        // Open the first two levels so the structure is obvious.
        PICKER.dirs.forEach(dir => {
            if (dir.split('/').length <= 2) PICKER.expanded.add(dir);
        });

        renderTree();
        updateStatus();

        if (result.truncated) {
            const cutList = Object.keys(PICKER.cut).sort();
            const names = cutList.slice(0, 4).map(n => '<strong>' + escapeHtml(n) + '</strong>').join(', ');
            el('treeStatus').innerHTML += '<br><span style="color:#b45309;">'
                + '&#9888; Part of this repository was too large to list in full'
                + (cutList.length ? ' — ' + names + (cutList.length > 4 ? ' and ' + (cutList.length - 4) + ' more' : '') : '')
                + ' could not be read completely. Ticking one of those folders would publish an incomplete package, '
                + 'so narrow the repository instead: set <strong>Default folder</strong> to the project this release is for, '
                + 'then press <strong>Load files</strong> again.</span>';
        }
    }

    function selectPath(path, expand) {
        path = String(path || '').replace(/^\/+|\/+$/g, '');
        if (!path) return false;

        let matched = false;

        if (PICKER.dirFiles[path]) {
            toggleDir(path, true);
            matched = true;
        }

        PICKER.files.forEach(file => {
            if (file.path === path || file.path.indexOf(path + '/') === 0) {
                PICKER.selected.add(file.path);
                matched = true;
            }
        });

        if (expand && matched) {
            let dir = PICKER.dirFiles[path] ? path : dirOf(path);
            while (dir) {
                PICKER.expanded.add(dir);
                dir = dirOf(dir);
            }
        }

        return matched;
    }

    /*
     * How much of the GitHub quota is left.
     *
     * The anonymous budget is 60 requests an hour for the whole server IP, and a
     * single pull costs about five. Without this the first sign of trouble is a
     * pull that will not start, which is exactly what happened: the picker spent
     * the hour in a minute of folder ticking, and the failure looked like
     * "Git Pull has stopped working".
     *
     * Shown from 25 requests left, urgent from 8, and at zero it says when the
     * window reopens rather than leaving the operator to guess.
     */
    function renderQuotaBanner(quota) {
        const box = el('quotaBanner');
        if (!box) return;

        if (!quota || typeof quota.remaining !== 'number') {
            box.hidden = true;
            return;
        }

        const left = quota.remaining;
        const limit = typeof quota.limit === 'number' ? quota.limit : null;
        const minutes = quota.reset ? Math.max(0, Math.round((quota.reset * 1000 - Date.now()) / 60000)) : 0;
        const resetAt = quota.reset
            ? new Date(quota.reset * 1000).toISOString().slice(11, 16) + ' UTC'
            : '';
        const soon = minutes <= 1 ? 'in under a minute' : 'in about ' + minutes + ' minutes';

        let tone = '';
        let text = '';

        if (left <= 0) {
            tone = 'banner-err';
            text = 'GitHub\'s request quota for this server is used up, so a pull cannot start yet. '
                + 'It reopens ' + soon + (resetAt ? ' (at ' + resetAt + ')' : '') + '. '
                + 'Saving a token in Settings → GitHub gives 5,000 requests an hour instead of 60.';
        } else if (left <= 8) {
            tone = 'banner-err';
            text = 'Only ' + left + ' of ' + (limit || 60) + ' GitHub requests left this hour. '
                + 'It reopens ' + soon + '. A pull needs about 5, '
                + 'so save a token in Settings → GitHub before starting one.';
        } else if (left <= 25) {
            tone = 'banner-warn';
            text = left + ' of ' + (limit || 60) + ' GitHub requests left this hour. '
                + 'A pull needs about 5. Save a token in Settings → GitHub for 5,000 an hour.';
        } else {
            box.hidden = true;
            box.innerHTML = '';
            return;
        }

        box.hidden = false;
        box.innerHTML = '<div class="banner ' + tone + '" style="margin:0 0 16px;">' + escapeHtml(text) + '</div>';
    }

    /**
     * Every ajax_github reply may carry the quota GitHub just reported.
     * Adopt it so the banner tracks the real budget during a session.
     */
    function adoptQuota(result) {
        if (!result || !result.quota) return;
        const q = result.quota;
        if (typeof q.remaining !== 'number') return;
        QUOTA.remaining = q.remaining;
        QUOTA.limit = q.limit;
        QUOTA.reset = q.reset;
        renderQuotaBanner(QUOTA);
    }

    const GH_CONNECTED_LOGIN = <?= json_encode((string) $ghOAuthCfg['connected_login']) ?>;

    function tokenBadge(project) {
        const badge = el('tokenBadge');
        if (project.token_source === 'project') {
            badge.textContent = 'Project token';
            badge.className = 'badge badge-green';
        } else if (project.token_source === 'default' || project.token_source === 'default_after_save') {
            badge.textContent = GH_CONNECTED_LOGIN ? ('Connected · @' + GH_CONNECTED_LOGIN) : 'GitHub connected';
            badge.className = 'badge badge-green';
        } else if (project.has_token) {
            badge.textContent = 'Token saved';
            badge.className = 'badge badge-green';
        } else {
            badge.textContent = 'No token';
            badge.className = 'badge badge-slate';
        }
    }

    function fillForm(project) {
        el('githubRepo').value = project.repo || '';
        el('githubBranch').value = project.branch || '';
        el('githubSubdir').value = project.subdir || '';
        el('githubToken').value = '';
        el('githubIncrement').value = project.increment || 'patch';
        el('githubVersionSource').value = project.version_source || 'auto_increment';
        el('githubChangelogFormat').value = project.changelog_format || 'html';
        el('githubChangelogMode').value = project.changelog_mode || 'commits';
        el('githubAutoPull').checked = !!project.auto_pull;
        el('repoLabel').textContent = project.repo_full || '—';
        el('lastPullLabel').textContent = project.last_pull_at ? formatDate(project.last_pull_at) : 'never';
        tokenBadge(project);
    }

    function formatDate(value) {
        if (!value) return '—';
        const date = new Date(String(value).replace(' ', 'T') + 'Z');
        if (isNaN(date.getTime())) return value;
        return date.toLocaleString();
    }

    function selectProject(id) {
        currentProject = projectById(id);
        if (!currentProject) return;
        fillForm(currentProject);

        PICKER.loaded = false;
        PICKER.files = [];
        PICKER.dirs = [];
        PICKER.selected = new Set();
        PICKER.expanded = new Set();
        el('treeBox').innerHTML = '<div class="empty" style="padding:26px 18px;font-size:12.5px;">Press <strong>Load files</strong> to browse the repository.</div>';
        el('treeStatus').textContent = 'No file list loaded yet.';

        el('previewBody').innerHTML = '<div class="empty" style="padding:30px 0;">Loading preview…</div>';
        loadPreview();
        loadPulls();

        // A pull may have finished while the admin was away — surface it.
        stopPolling();
        checkLatestJob(true);

        if (currentProject.repo_full) {
            loadBranches();
            loadTree();
        }
    }

    el('tierSelect').addEventListener('change', function () { selectProject(this.value); });

    el('configForm').addEventListener('submit', async function (event) {
        event.preventDefault();
        const data = Object.fromEntries(new FormData(this).entries());
        data.action = 'save_config';
        data.tier_id = currentProject.id;
        data.github_auto_pull = el('githubAutoPull').checked ? '1' : '0';

        // Persist the ticked folders/files (cron auto-pull repeats them).
        data.picker_loaded = PICKER.loaded ? '1' : '0';
        const summary = selectionSummary();
        summary.selectors.forEach(selector => {
            if (!Array.isArray(data['github_includes[]'])) data['github_includes[]'] = [];
            data['github_includes[]'].push(selector);
        });

        const result = await post('ajax_github.php', data);
        toast(result.message, result.status === 'error' ? 'err' : 'ok');

        if (result.status === 'error') {
            if (result.branch_missing) {
                el('previewBody').innerHTML = branchMissingCard(result);
                el('githubBranch').placeholder = result.suggested_branch || 'default branch';
                el('githubBranch').focus();
            }
        } else {
            currentProject.repo = result.repo || data.github_repo;
            currentProject.branch = data.github_branch || '';
            currentProject.increment = data.github_increment || currentProject.increment;
            currentProject.version_source = data.github_version_source || currentProject.version_source;
            currentProject.changelog_format = data.github_changelog_format || currentProject.changelog_format;
            currentProject.changelog_mode = data.github_changelog_mode || currentProject.changelog_mode;
            currentProject.has_token = !!result.has_token;
            currentProject.token_source = result.token_source || (result.has_token ? 'project' : 'none');
            el('githubToken').value = '';
            tokenBadge(currentProject);
            loadPreview(true, true);
        }
    });

    el('clearTokenBtn').addEventListener('click', async function () {
        if (!confirm('Remove the stored GitHub token?')) return;
        const result = await post('ajax_github.php', { action: 'clear_token', tier_id: currentProject.id });
        toast(result.message, result.status === 'error' ? 'err' : 'ok');
        if (result.status !== 'error') {
            currentProject.has_token = false;
            currentProject.token_source = result.token_source || 'none';
            tokenBadge(currentProject);
        }
    });

    /* ---------- tree interactions ---------- */
    el('previewBody').addEventListener('click', function (event) {
        const button = event.target.closest('[data-use-branch]');
        if (!button) return;
        el('githubBranch').value = button.getAttribute('data-use-branch');
        loadBranches();
        loadPreview(false);
    });

    el('reloadTreeBtn').addEventListener('click', loadTree);

    el('treeBox').addEventListener('click', function (event) {
        const twisty = event.target.closest('.twisty');
        if (twisty && twisty.dataset.toggle) {
            const dir = twisty.dataset.toggle;
            if (PICKER.expanded.has(dir)) PICKER.expanded.delete(dir); else PICKER.expanded.add(dir);
            renderTree();
            updateStatus();
        }
    });

    el('treeBox').addEventListener('change', function (event) {
        const input = event.target.closest('.tree-check');
        if (!input) return;

        const path = input.dataset.path;
        if (input.dataset.type === 'dir') {
            toggleDir(path, input.checked);

            // First tick on a folder seeds the project root.
            if (input.checked && !projectRootField()) {
                el('githubSubdir').value = path;
            }
        } else if (input.checked) {
            PICKER.selected.add(path);
        } else {
            PICKER.selected.delete(path);
        }

        renderTree();
        updateStatus();
        schedulePreviewRefresh();
    });

    el('treeSearch').addEventListener('input', function () {
        PICKER.query = this.value.trim();
        renderTree();
    });

    el('selectAllBtn').addEventListener('click', function () {
        if (!PICKER.loaded) return;
        if (PICKER.query !== '') {
            const term = PICKER.query.toLowerCase();
            PICKER.files.forEach(file => {
                if (file.path.toLowerCase().indexOf(term) !== -1) PICKER.selected.add(file.path);
            });
        } else {
            PICKER.files.forEach(file => PICKER.selected.add(file.path));
        }
        renderTree();
        updateStatus();
        schedulePreviewRefresh();
    });

    el('clearSelBtn').addEventListener('click', function () {
        PICKER.selected = new Set();
        renderTree();
        updateStatus();
        schedulePreviewRefresh();
    });

    el('selectSubdirBtn').addEventListener('click', function () {
        if (!PICKER.loaded) {
            toast('Load the file list first.', 'err');
            return;
        }
        const value = el('githubSubdir').value.trim();
        if (!value) {
            toast('Type a folder in “Default folder” first, e.g. LM', 'err');
            return;
        }
        PICKER.selected = new Set();
        if (!selectPath(value, true)) {
            toast('“' + value + '” is not in this repository.', 'err');
        }
        renderTree();
        updateStatus();
        schedulePreviewRefresh();
    });

    el('saveSelectionBtn').addEventListener('click', async function () {
        if (!currentProject) return;
        if (!PICKER.loaded) {
            toast('Load the file list first.', 'err');
            return;
        }

        const summary = selectionSummary();
        const data = {
            action: 'save_config',
            tier_id: currentProject.id,
            github_repo: currentProject.repo || '',
            github_branch: el('githubBranch').value.trim(),
            github_subdir: summary.root,
            github_version_source: el('githubVersionSource').value,
            github_increment: el('githubIncrement').value,
            github_changelog_format: el('githubChangelogFormat').value,
            github_changelog_mode: el('githubChangelogMode').value,
            github_auto_pull: el('githubAutoPull').checked ? '1' : '0'
        };
        data['github_includes[]'] = summary.selectors;

        const result = await post('ajax_github.php', data);
        toast(result.message, result.status === 'error' ? 'err' : 'ok');
        if (result.status !== 'error') {
            currentProject.includes = summary.selectors;
            currentProject.subdir = summary.root;
            el('githubSubdir').value = summary.root;
            loadPreview(true, true);
        }
    });

    el('testBtn').addEventListener('click', async function () {
        const button = this;
        button.disabled = true;
        button.textContent = 'Testing…';
        const result = await post('ajax_github.php', {
            action: 'test',
            tier_id: currentProject.id,
            repo: el('githubRepo').value.trim(),
            branch: el('githubBranch').value.trim()
        });
        button.disabled = false;
        button.textContent = 'Test connection';

        if (result.status === 'error') {
            toast(result.message, 'err');
            if (result.branch_missing) {
                // Put the branch list in front of them, not just in the toast.
                el('previewBody').innerHTML = branchMissingCard(result);
                el('githubBranch').placeholder = result.suggested_branch || 'default branch';
            }
            return;
        }

        const repo = result.repo || {};
        const head = result.head || {};
        const box = document.createElement('div');
        box.className = 'banner banner-ok';
        box.style.marginTop = '14px';
        box.innerHTML = '✓ Connected to <strong>' + escapeHtml(repo.full_name || '') + '</strong>'
            + (repo.private ? ' <span class="badge badge-amber">private</span>' : ' <span class="badge badge-green">public</span>')
            + '<br><span class="tiny">Branch <code>' + escapeHtml(result.branch || '') + '</code> · HEAD '
            + '<code>' + escapeHtml(String(head.sha || '').slice(0, 7)) + '</code> · '
            + escapeHtml(head.title || '') + '</span>';
        const existing = document.getElementById('testResult');
        if (existing) existing.remove();
        box.id = 'testResult';
        el('configForm').appendChild(box);

        toast('Repository reachable.', 'ok');
    });

    let previewTimer = null;

    function schedulePreviewRefresh() {
        if (!currentProject || !PICKER.loaded) return;
        clearTimeout(previewTimer);
        previewTimer = setTimeout(() => { loadPreview(true); }, 600);
    }

    /*
     * A saved branch can be deleted out from under a project — most often a
     * temporary arena/… branch that went away when its pull request merged.
     * GitHub then answers "No commit found for SHA: <branch>", which tells the
     * operator nothing. Show the real branch list and a one-click fix instead of
     * a dead end.
     */
    function branchMissingCard(result) {
        if (!result || !result.branch_missing) return '';

        const branches = Array.isArray(result.branches) ? result.branches : [];
        const suggested = result.suggested_branch || branches[0] || 'main';

        let html = '<div class="banner banner-err" style="margin:0 0 14px;">'
            + '<div style="font-weight:800;margin-bottom:6px;">That branch no longer exists</div>'
            + escapeHtml(result.message) + '</div>';

        if (branches.length) {
            html += '<div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:6px;">';
            branches.slice(0, 8).forEach(function (branch) {
                const isSuggested = branch === suggested;
                html += '<button type="button" class="btn btn-sm' + (isSuggested ? ' btn-primary' : ' btn-ghost')
                    + '" data-use-branch="' + escapeHtml(branch) + '">'
                    + (isSuggested ? '✓ ' : '') + 'Use ' + escapeHtml(branch) + '</button>';
            });
            html += '</div><p class="tiny" style="margin:0;">Choosing a branch fills the Branch field — press Save afterwards to keep it.</p>';
        }

        return html;
    }

    el('previewBtn').addEventListener('click', function () {
        loadPreview(false, true);
        loadPulls();
    });

    async function loadPreview(silent, forceRefresh) {
        if (!currentProject) return;
        const btn = el('previewBtn');
        if (!silent && btn) {
            btn.disabled = true;
            btn.textContent = '↻ Refreshing…';
        }

        const summary = selectionSummary();
        const payload = {
            action: 'preview',
            tier_id: currentProject.id,
            repo: el('githubRepo').value.trim(),
            branch: el('githubBranch').value.trim(),
            increment: el('githubIncrement') ? el('githubIncrement').value : '',
            version_source: el('githubVersionSource') ? el('githubVersionSource').value : '',
            changelog_format: el('githubChangelogFormat') ? el('githubChangelogFormat').value : '',
            changelog_mode: el('githubChangelogMode') ? el('githubChangelogMode').value : ''
        };
        if (forceRefresh) {
            payload.refresh = '1';
        }
        if (PICKER.loaded && summary.count > 0) {
            payload['paths[]'] = summary.selectors;
        } else if (PICKER.loaded) {
            payload.selection_cleared = '1';
        }

        let result = null;
        try {
            result = await post('ajax_github.php', payload);
        } catch (err) {
            if (!silent) {
                toast('Could not refresh preview: network error.', 'err');
            }
            return;
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.textContent = '↻ Refresh preview';
            }
        }

        if (!result || result.status === 'error') {
            const msg = (result && result.message) ? result.message : 'Could not load preview.';
            el('previewBody').innerHTML = (result && branchMissingCard(result))
                || ('<div class="banner banner-err" style="margin:0;">' + escapeHtml(msg) + '</div>');
            if (forceRefresh && !silent) {
                toast(msg, 'err');
            }
            return;
        }

        previewData = result;
        renderPreview(result);

        if (forceRefresh && !silent) {
            const cLen = Array.isArray(result.commits) ? result.commits.length : 0;
            const fLen = result.files_count || (Array.isArray(result.files) ? result.files.length : 0);
            const scopeTag = (Array.isArray(result.selection) && result.selection.length)
                ? result.selection.slice(0, 2).join(', ')
                : (result.branch || 'branch');
            if (result.scope_warning) {
                toast(result.scope_warning, 'err');
            } else if (cLen > 0 || fLen > 0) {
                toast('Preview refreshed — ' + cLen + ' commit(s), ' + fLen + ' file(s) ready for v' + result.next_version + '.', 'ok');
            } else if (result.unchanged_in_scope) {
                toast('Preview refreshed — no new changes in ' + scopeTag + '.', 'ok');
            } else {
                const shaShort = String((result.head && result.head.sha) || '').slice(0, 7);
                toast('Preview refreshed — up to date' + (shaShort ? ' at ' + shaShort : '') + '.', 'ok');
            }
        }
    }

    function renderPreview(data) {
        const head = data.head || {};
        const scopedHead = data.scoped_head || null;
        const commits = Array.isArray(data.commits) ? data.commits : [];
        const files = Array.isArray(data.files) ? data.files : [];
        const scopes = Array.isArray(data.selection) ? data.selection : [];
        el('previewSubtitle').textContent = data.repo.full_name + ' · ' + data.branch;

        let html = '';

        if (data.scope_warning) {
            html += '<div class="banner banner-err" style="margin-bottom:16px;">⚠ '
                + escapeHtml(data.scope_warning) + '</div>';
        } else if (data.unchanged_in_scope) {
            html += '<div class="banner banner-ok" style="margin-bottom:16px;">✓ No new changes in <strong>'
                + escapeHtml(scopes.slice(0, 3).join(', ') + (scopes.length > 3 ? '…' : 'this project\'s folder'))
                + '</strong>. <span class="tiny">Newer commits on ' + escapeHtml(data.branch || 'main')
                + ' only touched other projects in this repository — nothing will be pulled or displayed to customers.</span></div>';
        } else if (data.up_to_date) {
            html += '<div class="banner banner-ok" style="margin-bottom:16px;">✓ Branch is already published at this commit. '
                + '<span class="tiny">Nothing to pull.</span></div>';
        } else if (data.selection_changed) {
            html += '<div class="banner banner-info" style="margin-bottom:16px;">ℹ This commit was already published, but the selected files changed — '
                + 'pulling publishes a new package with the current selection.</div>';
        }

        const scopePill = scopes.length
            ? '<span class="badge badge-green mono" title="Isolated folder scope">📁 ' + escapeHtml(scopes.slice(0, 2).join(', ') + (scopes.length > 2 ? ' +' + (scopes.length - 2) : '')) + '</span>'
            : '<span class="badge badge-slate">Whole repository</span>';

        html += '<div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:18px;">'
            + '<span class="badge badge-indigo">' + escapeHtml((data.previous_version ? 'v' + data.previous_version + ' → ' : '') + 'v' + data.next_version) + '</span>'
            + scopePill
            + '<span class="badge badge-slate">' + commits.length + ' commit(s)</span>'
            + '<span class="badge badge-slate">' + (data.files_count || files.length) + ' file(s)</span>'
            + '<span class="badge badge-cyan mono">' + escapeHtml(String(head.sha || '').slice(0, 7)) + '</span>'
            + '</div>';

        const displayCommit = scopedHead || head;
        const commitLabel = scopedHead ? 'Latest commit in this project\'s folder' : 'Repository HEAD commit';
        html += '<div class="field"><label>' + commitLabel + '</label><div class="tiny" style="line-height:1.6;">'
            + '<strong>' + escapeHtml(displayCommit.title || '') + '</strong><br>'
            + '<span class="muted">' + escapeHtml(displayCommit.author || '') + ' · ' + escapeHtml(formatDate(displayCommit.date || '')) + '</span>'
            + '</div></div>';

        if (commits.length) {
            html += '<div class="field"><label>Commits since the last release</label><div style="max-height:230px;overflow:auto;border:1px solid var(--line);border-radius:12px;">';
            commits.forEach(commit => {
                html += '<div style="padding:10px 13px;border-bottom:1px solid #f1f5f9;display:flex;gap:10px;align-items:flex-start;">'
                    + '<code style="flex:0 0 auto;">' + escapeHtml(String(commit.sha || '').slice(0, 7)) + '</code>'
                    + '<div style="flex:1;min-width:0;"><div style="font-size:12.5px;font-weight:600;line-height:1.45;">' + escapeHtml(commit.title || '') + '</div>'
                    + '<div class="tiny muted" style="margin-top:2px;">' + escapeHtml(commit.author || '') + '</div></div></div>';
            });
            html += '</div></div>';
        }

        if (files.length) {
            html += '<div class="field"><label>Changed files</label><div class="tiny mono muted" style="max-height:130px;overflow:auto;line-height:1.8;">';
            files.forEach(file => { html += escapeHtml(file.filename || file) + '<br>'; });
            html += '</div></div>';
        }

        html += '<div class="field">'
            + '<label for="pullVersion">Version to publish</label>'
            + '<input class="input mono" type="text" id="pullVersion" value="' + escapeHtml(data.next_version) + '">'
            + '<div class="hint">Pre-filled from the previous release. Edit it if you tag releases manually.</div>'
            + '</div>';

        const prefFmt = (data.changelog_format === 'text' || (el('githubChangelogFormat') && el('githubChangelogFormat').value === 'text'))
            ? 'text'
            : 'html';
        const initialChangelog = prefFmt === 'text'
            ? (data.changelog_text || '')
            : (data.changelog_html || data.changelog_text || '');

        html += '<div class="field">'
            + '<label for="pullChangelog">Changelog <span class="chips">'
            + '<label><input type="radio" name="pullFormat" value="html"' + (prefFmt === 'html' ? ' checked' : '') + '> HTML</label>'
            + '<label><input type="radio" name="pullFormat" value="text"' + (prefFmt === 'text' ? ' checked' : '') + '> Plain text</label>'
            + '</span></label>'
            + '<textarea class="input mono" id="pullChangelog" style="min-height:170px;">' + escapeHtml(initialChangelog) + '</textarea>'
            + '<div class="hint">Edit before publishing — this is what customers see in the email.</div>'
            + '</div>';

        html += '<label class="switch" style="margin-bottom:16px;">'
            + '<input type="checkbox" id="pullNotify" value="1" checked>'
            + '<span class="txt"><strong>Email customers after publishing</strong>'
            + '<small>One email per licence, plus a reminder the next day if the site has not reported the new version.</small></span>'
            + '</label>';

        const summary = selectionSummary();
        let packageLine = '';

        if (!PICKER.loaded) {
            packageLine = '<div class="tree-status" style="margin:0 0 16px;">Press <strong>Load files</strong> above to choose what goes into the package. '
                + 'Until then the project\'s saved selection is used.</div>';
        } else if (summary.all) {
            packageLine = '<div class="tree-status" style="margin:0 0 16px;">⚠ Nothing ticked: the whole repository will be packaged ('
                + PICKER.files.length + ' files). Tick folders above to narrow it down.</div>';
        } else {
            packageLine = '<div class="tree-status" style="margin:0 0 16px;">📦 Packaging <strong>' + summary.count + '</strong> file'
                + (summary.count === 1 ? '' : 's') + ' · ' + fmtBytes(summary.bytes)
                + (summary.root ? ' · root <strong>' + escapeHtml(summary.root + '/') + '</strong>' : '') + '</div>';
        }

        html += packageLine;

        const blockPull = !!data.scope_warning;
        const disableStandardPull = blockPull || !!data.up_to_date;

        html += '<div style="display:flex;gap:10px;flex-wrap:wrap;">'
            + '<button class="btn btn-primary" type="button" id="pullBtn"' + (disableStandardPull ? ' disabled' : '') + '>🚀 Pull &amp; publish v' + escapeHtml(data.next_version) + '</button>'
            + '<button class="btn btn-ghost" type="button" id="forcePullBtn"' + (blockPull ? ' disabled' : '') + '>Force re-publish</button>'
            + '</div>'
            + '<div class="hint" style="margin-top:9px;">Runs in the background — you can close this page. '
            + 'You get an e-mail when it finishes, and customers get the update e-mail automatically.</div>';

        el('previewBody').innerHTML = html;

        let changelogEdited = false;
        const changelogArea = el('pullChangelog');
        if (changelogArea) {
            changelogArea.addEventListener('input', () => { changelogEdited = true; });
        }
        document.querySelectorAll('input[name="pullFormat"]').forEach(radio => {
            radio.addEventListener('change', () => {
                if (!changelogEdited && changelogArea) {
                    changelogArea.value = radio.value === 'text'
                        ? (data.changelog_text || '')
                        : (data.changelog_html || data.changelog_text || '');
                }
            });
        });

        el('pullBtn').addEventListener('click', () => doPull(false));
        el('forcePullBtn').addEventListener('click', () => doPull(true));
    }

    /* =====================================================================
     * Background pulls
     * =====================================================================
     * The server queues the pull and answers at once. From here we poll the
     * job, draw the real stage, and keep the outcome on screen after a reload.
     */

    let POLL = { timer: null, ticker: null };
    let LAST_JOB = null;
    let STOPPING = false;
    // Job ids this page has already tried to run itself. A browser-started
    // worker must not be retried on every 2-second poll.
    const WORKER_TRIED = new Set();

    function stopPolling() {
        if (POLL.timer) { clearTimeout(POLL.timer); POLL.timer = null; }
        if (POLL.ticker) { clearInterval(POLL.ticker); POLL.ticker = null; }
    }

    /**
     * Run the pull from this page when the server could not start a worker.
     *
     * That is the case behind a job that sits at "Queued" for twenty minutes:
     * exec() is disabled on the account, a WAF answers the loopback request
     * with 403, and cron was never set up — so nothing ever picks the job up.
     *
     * pull-worker.php answers immediately (it calls fastcgi_finish_request and
     * ignore_user_abort), so this costs the page one request; the work carries
     * on server-side and the normal 2-second poll starts showing the stages.
     * The URL carries a signed, 20-minute ticket, never the run token.
     */
    function startWorkerHere(job) {
        if (!job || !job.worker_url || WORKER_TRIED.has(job.id)) return;

        WORKER_TRIED.add(job.id);

        toast('Starting the pull from this page — this server cannot start a background worker.', 'ok');

        // The worker URL is normally on this origin. If the panel is reached
        // through a different host than Site URL records, asking for CORS
        // headers would fail a request that worked, so stay opaque instead.
        let sameOrigin = true;
        try { sameOrigin = new URL(job.worker_url, window.location.href).origin === window.location.origin; } catch (e) {}

        // keepalive: the request must survive if the admin navigates away.
        fetch(job.worker_url, {
            method: 'GET',
            mode: sameOrigin ? 'cors' : 'no-cors',
            credentials: 'same-origin',
            cache: 'no-store',
            keepalive: true
        }).catch(() => {
            // Only reachable when the request never left the browser. The pull
            // is not running, and the poll will show it still queued — say so
            // once rather than leaving a bar that never moves.
            toast('This page could not reach the pull worker. Open System Check → Background pulls, or let cron run the job.', 'err');
        });
    }

    function jobElapsed(job) {
        const secs = Math.max(0, Number(job && job.elapsed) || 0);
        if (secs < 60) return secs + ' s';
        const mins = Math.floor(secs / 60);
        if (mins < 60) return mins + ' min ' + (secs % 60) + ' s';
        return Math.floor(mins / 60) + ' h ' + (mins % 60) + ' min';
    }

    function renderJobCard(job) {
        const box = el('pullJobCard');
        if (!box) return;

        LAST_JOB = job || null;

        if (!job) { box.innerHTML = ''; return; }

        const running = !job.finished;
        const ok = job.status === 'success';
        const skipped = job.status === 'skipped';
        const pct = Math.max(0, Math.min(100, Number(job.progress) || 0));
        const summary = job.message_text || job.message || '';

        if (running) {
            // A queued job with a worker URL means the server could not start
            // one: hand it to the browser before drawing the card.
            if (job.status === 'queued' && job.worker_url && (job.queued_seconds || 0) >= 15) {
                startWorkerHere(job);
            }

            const elapsed = jobElapsed(job);
            box.innerHTML = '<div class="card" style="margin:0 0 20px;">'
                + '<div class="card-head"><div><h2>Pulling ' + escapeHtml(currentProject ? currentProject.name : 'project') + '</h2>'
                + '<p id="jobStageLabel">' + escapeHtml(job.status === 'queued' ? 'Queued' : (job.stage_label || 'Working…'))
                + '<span id="jobElapsed" class="tiny muted"> · ' + escapeHtml(elapsed) + '</span></p></div>'
                + '<span class="badge badge-info">Running in the background</span></div>'
                + '<div class="card-body">'
                + '<div class="progress-track"><div class="progress-fill" id="jobFill" style="width:' + pct + '%;"></div></div>'
                + '<div class="tiny muted" style="margin-top:10px;" id="jobHint">'
                + escapeHtml(job.queue_note || 'This keeps running if you close the page — you will get an e-mail when it finishes.')
                + '</div>'
                + '<div style="margin-top:14px;display:flex;gap:10px;align-items:center;flex-wrap:wrap;">'
                + '<button class="btn btn-danger btn-sm" type="button" id="jobStopBtn"' + (STOPPING ? ' disabled' : '') + '>'
                + (STOPPING ? 'Stopping…' : 'Stop this pull') + '</button>'
                + '<span class="tiny muted">The release is only published at the end, so stopping now publishes nothing.</span>'
                + '</div>'
                + '</div></div>';

            const stop = el('jobStopBtn');
            if (stop) {
                stop.addEventListener('click', () => stopPull(job.id));
            }
            return;
        }

        const cancelled = job.status === 'cancelled' || job.cancelled === true;
        const failed = job.status === 'error';
        const tone = failed ? 'banner-err' : ((skipped || cancelled) ? 'banner-info' : 'banner-ok');
        const title = cancelled
            ? 'Pull stopped'
            : (failed ? 'Pull failed' : (skipped ? 'Already up to date' : 'Background pull finished'));
        const icon = cancelled ? '⏹' : (failed ? '⚠️' : (skipped ? '✓' : '✅'));
        const time = job.finished_at ? ' · ' + formatDate(job.finished_at) : '';
        const dismissKey = 'lmPullSeen' + (currentProject ? currentProject.id : '');

        box.innerHTML = '<div class="card" style="margin:0 0 20px;">'
            + '<div class="card-head"><div><h2>' + icon + ' ' + title + '</h2>'
            + '<p>' + escapeHtml(currentProject ? currentProject.name : '') + time + '</p></div>'
            + (ok ? '<a class="btn btn-ghost btn-sm" href="updates.php">View in Push Updates</a>' : '')
            + '</div>'
            + '<div class="card-body">'
            + '<div class="banner ' + tone + '" style="margin:0;">' + escapeHtml(summary) + '</div>'
            + (ok && job.version ? '<div class="tiny muted" style="margin-top:10px;">Published <strong>v'
                + escapeHtml(job.version) + '</strong>'
                + (job.commit ? ' from <code>' + escapeHtml(String(job.commit).slice(0, 7)) + '</code>' : '')
                + (job.update_id ? ' · update #' + escapeHtml(String(job.update_id)) : '') + '</div>' : '')
            + '<div style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap;">'
            + ((cancelled || failed)
                ? '<button class="btn btn-primary btn-sm" type="button" id="jobRestartBtn">Start again</button>'
                : '')
            + '<button class="btn btn-ghost btn-sm" type="button" id="jobDismissBtn">Dismiss</button>'
            + '</div></div></div>';

        const restart = el('jobRestartBtn');
        if (restart) {
            restart.addEventListener('click', () => doPull(false));
        }

        const dismiss = el('jobDismissBtn');
        if (dismiss) {
            dismiss.addEventListener('click', () => {
                try { localStorage.setItem(dismissKey, String(job.id)); } catch (e) {}
                box.innerHTML = '';
            });
        }
    }

    async function checkLatestJob(announce) {
        if (!currentProject) return;

        const result = await post('ajax_github.php', { action: 'pull_last', tier_id: currentProject.id });
        if (!result || !result.job) { renderJobCard(null); return; }

        const job = result.job;
        let seen = '0';
        try { seen = localStorage.getItem('lmPullSeen' + currentProject.id) || '0'; } catch (e) {}

        if (!job.finished) {
            // A pull is still running from an earlier visit: resume polling.
            renderJobCard(job);
            pollJob(job.id);
            return;
        }

        // Already seen (or dismissed) on this browser: stay quiet.
        if (String(job.id) === seen) { renderJobCard(null); return; }

        renderJobCard(job);

        // Tell the admin it finished while they were away (once per job).
        if (announce) {
            const ok = job.status === 'success';
            const prefix = job.status === 'error'
                ? 'Background pull failed: '
                : (job.status === 'cancelled' ? 'Pull stopped: ' : 'Background pull finished: ');
            toast(prefix + (job.message_text || job.message || ''), ok ? 'ok' : (job.status === 'error' ? 'err' : 'ok'));
            try { localStorage.setItem('lmPullSeen' + currentProject.id, String(job.id)); } catch (e) {}
        }
    }

    /**
     * Stop a running background pull.
     *
     * The server marks the job cancelled at once, which frees the project for a
     * new pull and makes the worker exit at its next checkpoint. Nothing is
     * published by a stopped pull, so this is safe to press at any time.
     */
    async function stopPull(jobId) {
        if (!jobId || STOPPING) return;

        const agreed = confirm(
            'Stop this pull?\n\n' +
            'Nothing has been published yet — a release only appears at the very end.\n' +
            'The worker stops at its next checkpoint (a few seconds, or up to a minute while it is re-packing the archive).\n' +
            'The archive already downloaded is kept, so starting again skips the slow part.'
        );
        if (!agreed) return;

        STOPPING = true;
        if (LAST_JOB) renderJobCard(LAST_JOB);

        const result = await post('ajax_github.php', {
            action: 'pull_cancel',
            job_id: jobId,
            tier_id: currentProject ? currentProject.id : 0
        });

        STOPPING = false;

        if (!result || result.status === 'error') {
            toast((result && result.message) || 'Could not stop the pull.', 'err');
            if (LAST_JOB) renderJobCard(LAST_JOB);
            return;
        }

        toast(result.message || 'Pull stopped.', 'ok');
        stopPolling();

        if (result.job) {
            renderJobCard(result.job);
            try { localStorage.setItem('lmPullSeen' + (currentProject ? currentProject.id : ''), String(result.job.id)); } catch (e) {}
        }

        // If the stop landed while the worker was already publishing, a release
        // can still appear a moment later. Say so by refreshing quietly.
        setTimeout(() => { loadPulls(); loadPreview(); }, 8000);
    }

    function pollJob(jobId) {
        stopPolling();

        const started = Date.now();
        let attempts = 0;

        const ticker = setInterval(() => {
            // Count from the job's own start time, not from when this page was
            // opened: the whole point is to see "this has been going for 20
            // minutes", which a page opened a minute ago cannot tell you.
            const serverElapsed = Math.max(0, Number(LAST_JOB && LAST_JOB.elapsed) || 0);
            const since = LAST_JOB && (LAST_JOB.started_at || LAST_JOB.created_at);
            const startedAt = since ? Date.parse(String(since).replace(' ', 'T') + 'Z') : NaN;
            const secs = isNaN(startedAt) ? serverElapsed : Math.max(0, Math.round((Date.now() - startedAt) / 1000));

            const elapsed = el('jobElapsed');
            if (elapsed) elapsed.textContent = ' · ' + jobElapsed({ elapsed: secs });

            const hint = el('jobHint');
            if (hint) {
                hint.textContent = 'Running for ' + jobElapsed({ elapsed: secs })
                    + '. You can close this page — or press Stop this pull to end it now.';
            }
        }, 1000);

        const step = async () => {
            attempts++;
            const result = await post('ajax_github.php', { action: 'pull_status', job_id: jobId, tier_id: currentProject ? currentProject.id : 0 });

            if (!result || !result.job) {
                // Transient failure (network, server busy): keep trying.
                POLL.timer = setTimeout(step, Math.min(15000, 2000 + attempts * 500));
                return;
            }

            const job = result.job;

            if (!job.finished) {
                renderJobCard(job);
                // Slow down once the download is clearly long: 2 s → 5 s.
                const delay = attempts < 30 ? 2000 : 5000;
                POLL.timer = setTimeout(step, delay);
                return;
            }

            stopPolling();

            // A stop pressed in another tab (or a cron reap) also ends here.
            if (job.status === 'cancelled') {
                STOPPING = false;
            }
            renderJobCard(job);

            const ok = job.status === 'success';
            const text = job.message_text || job.message || '';
            toast(job.status === 'error' ? ('Pull failed: ' + text) : text, job.status === 'error' ? 'err' : 'ok');

            try { localStorage.setItem('lmPullSeen' + (job.tier_id || (currentProject ? currentProject.id : '')), String(job.id)); } catch (e) {}

            if (ok) {
                loadPulls();
                // The branch head moved: refresh the preview so "next release"
                // reflects the release that was just published.
                loadPreview();
            }
        };

        POLL.timer = setTimeout(step, 1200);
        POLL.ticker = ticker;
    }

    async function doPull(force) {
        if (!currentProject) return;
        const button = force ? el('forcePullBtn') : el('pullBtn');
        if (!confirm((force ? 'Force publish ' : 'Publish ') + el('pullVersion').value + ' for ' + currentProject.name + '?')) return;

        button.disabled = true;
        const forceBtn = el('forcePullBtn');
        if (forceBtn) forceBtn.disabled = true;
        const original = button.textContent;
        button.textContent = 'Queuing…';

        const format = document.querySelector('input[name="pullFormat"]:checked');
        const summary = selectionSummary();

        const payload = {
            action: 'pull',
            tier_id: currentProject.id,
            version: el('pullVersion').value,
            changelog: el('pullChangelog').value,
            changelog_format: format ? format.value : 'html',
            increment: el('githubIncrement').value,
            notify: el('pullNotify').checked ? '1' : '0',
            force: force ? '1' : '0',
            root: summary.root
        };

        if (PICKER.loaded) {
            if (summary.count > 0) {
                payload['paths[]'] = summary.selectors;
            } else {
                // Explicit: the admin cleared every tick on purpose.
                payload.selection_cleared = '1';
            }
        }

        const result = await post('ajax_github.php', payload);

        button.disabled = false;
        button.textContent = original;
        if (forceBtn) forceBtn.disabled = false;

        if (!result || result.status === 'error') {
            toast((result && result.message) || 'Could not start the pull.', 'err');
            return;
        }

        toast(result.message || 'Pull started.', 'ok');

        if (result.job) {
            renderJobCard(result.job);
        }
        pollJob(result.job_id);
    }

    async function loadPulls() {
        if (!currentProject) return;
        const result = await post('ajax_github.php', { action: 'pulls', tier_id: currentProject.id });

        if (result.status === 'error' || !result.pulls || !result.pulls.length) {
            el('pullsBody').innerHTML = '<div class="empty">No pulls yet.</div>';
            return;
        }

        let html = '<table><thead><tr><th>When</th><th>Version</th><th>Commit</th><th>Result</th></tr></thead><tbody>';
        result.pulls.forEach(pull => {
            const ok = pull.status === 'success';
            html += '<tr>'
                + '<td class="tiny">' + escapeHtml(formatDate(pull.created_at)) + '</td>'
                + '<td class="mono tiny">' + (pull.version_number ? 'v' + escapeHtml(pull.version_number) : '—') + '</td>'
                + '<td><code>' + escapeHtml(String(pull.commit_sha || '').slice(0, 7)) + '</code>'
                + '<div class="tiny muted" style="margin-top:3px;">' + escapeHtml(String(pull.commit_title || '').slice(0, 70)) + '</div></td>'
                + '<td><span class="badge ' + (ok ? 'badge-green' : 'badge-red') + '">' + (ok ? 'Published' : 'Failed') + '</span>'
                + '<div class="tiny muted" style="margin-top:4px;">' + escapeHtml(String(pull.message || '').slice(0, 90)) + '</div></td>'
                + '</tr>';
        });
        html += '</tbody></table>';
        el('pullsBody').innerHTML = html;
    }

    // Show the quota before anything is clicked. The figure is the one GitHub
    // reported on the last real response, so this costs no request.
    renderQuotaBanner(QUOTA);

    selectProject(el('tierSelect').value);
    loadRepos(false);

    let quickDeviceTimer = null;
    let quickAuthPopup = null;

    function pollQuickDevice(sec) {
        clearTimeout(quickDeviceTimer);
        quickDeviceTimer = setTimeout(async function () {
            const poll = await post('ajax_github_token.php', { action: 'device_poll' });
            if (poll && poll.status === 'success' && poll.state === 'connected') {
                if (quickAuthPopup && !quickAuthPopup.closed) {
                    try { quickAuthPopup.close(); } catch (e) {}
                }
                quickAuthPopup = null;
                toast(poll.message || 'GitHub connected!', 'ok');
                window.location.reload();
                return;
            }
            if (poll && poll.status === 'success' && poll.state === 'pending') {
                pollQuickDevice(poll.interval || sec);
                return;
            }
            el('ghQuickDeviceBox').hidden = true;
            toast((poll && poll.message) ? poll.message : 'GitHub authorization ended.', 'err');
        }, Math.max(5, Number(sec || 5)) * 1000);
    }

    async function startQuickDeviceFlow(triggerBtn) {
        try {
            quickAuthPopup = window.open('about:blank', 'lm_github_auth', 'width=620,height=720,menubar=no,toolbar=no');
        } catch (e) {
            quickAuthPopup = null;
        }
        if (triggerBtn) triggerBtn.disabled = true;
        const start = await post('ajax_github_token.php', { action: 'device_start' });
        if (triggerBtn) triggerBtn.disabled = false;
        if (!start || start.status !== 'success') {
            if (quickAuthPopup && !quickAuthPopup.closed) {
                try { quickAuthPopup.close(); } catch (e) {}
            }
            quickAuthPopup = null;
            toast((start && start.message) ? start.message : 'Could not start GitHub authorization.', 'err');
            return;
        }
        const verifyUrl = start.verification_uri || 'https://github.com/login/device';
        el('ghQuickDeviceCode').textContent = start.user_code;
        el('ghQuickDeviceLink').href = verifyUrl;
        el('ghQuickDeviceBox').hidden = false;
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(start.user_code).catch(function () {});
        }
        if (quickAuthPopup && !quickAuthPopup.closed) {
            try { quickAuthPopup.location.href = verifyUrl; quickAuthPopup.focus(); } catch (e) {}
        }
        pollQuickDevice(start.interval || 5);
    }

    const quickDeviceBtn = el('ghQuickDeviceBtn');
    if (quickDeviceBtn) {
        quickDeviceBtn.addEventListener('click', function () {
            startQuickDeviceFlow(quickDeviceBtn);
        });
    }
    document.querySelectorAll('[data-gh-quick-connect]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            startQuickDeviceFlow(btn);
        });
    });
    document.querySelectorAll('[data-gh-redirect-connect]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const topForm = document.querySelector('#ghSharedConnCard form[action="github-oauth.php"]');
            if (topForm) topForm.submit();
        });
    });
</script>

<?php endif; ?>

<?php lm_app_end(); ?>
