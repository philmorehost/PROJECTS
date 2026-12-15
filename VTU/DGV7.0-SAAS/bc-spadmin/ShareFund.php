<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
    include("../func/bc-spadmin-config.php");
         
    require_once __DIR__.'/../func/bc-admin-wallet-adjustment.php';
    bc_admin_wallet_handle('spadmin',$get_logged_spadmin_details);
    bc_admin_wallet_prepare();
    if (!headers_sent()) {
        header('Cache-Control: no-store');
    }
?>
<?php include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head("Super Fund Management | Super Admin", array("area" => "spadmin", "keep_session" => true));
?>
<style data-pkx="page-redesign">
/* Modern fintech redesign layer (2026-11) */
.pk-app__wrap .card{border-radius:20px}
.pk-app__wrap .card-header{background:linear-gradient(135deg,color-mix(in srgb,var(--brand) 10%,var(--surface)),var(--surface));font-weight:800}
.pk-app__wrap .table thead th{letter-spacing:.04em;text-transform:uppercase;font-size:.72rem}
.pk-app__wrap .form-control,.pk-app__wrap .form-select{border-radius:12px}
.pk-app__wrap .form-label{letter-spacing:.05em}
.pk-app__wrap .btn{border-radius:12px;font-weight:700}
.pk-app__wrap .badge{border-radius:999px}
.pk-app__wrap .nav-pills .nav-link{border-radius:999px;font-weight:700}
.pk-app__wrap .modal-content{border-radius:20px;overflow:hidden}
.pk-app__wrap .input-group{display:flex;flex-wrap:nowrap;align-items:stretch;width:100%}
.pk-app__wrap .input-group>.form-control{flex:1 1 auto;width:1%;min-width:0;border-top-right-radius:0;border-bottom-right-radius:0}
.pk-app__wrap .input-group>.btn{flex:0 0 auto;white-space:nowrap;position:relative;z-index:2;border-top-left-radius:0;border-bottom-left-radius:0;cursor:pointer;pointer-events:auto}
</style>
<?php bc_adm_sidebar(array("area" => "spadmin")); ?>
<?php bc_adm_topbar(array("area" => "spadmin", "title" => "SHARE FUND", "crumb" => "Home / Wallet Funding")); ?>

    <section class="section dashboard">
      <div class="row justify-content-center">
        <div class="col-lg-7">
            <div class="card shadow-sm border-0 rounded-4 overflow-hidden">
                <div class="card-header bg-white py-4 border-0 text-center">
                    <div class="bg-primary bg-opacity-10 rounded-circle d-inline-flex align-items-center justify-content-center mb-3" style="width: 70px; height: 70px;">
                        <i class="bi bi-cash-coin text-primary fs-2"></i>
                    </div>
                    <h4 class="fw-bold mb-0">Platform Funding Tool</h4>
                    <p class="text-muted small">Inject or withdraw funds from any account across the platform</p>
                </div>
                <div class="card-body p-4 p-md-5 pt-0">
                    <form method="post" data-admin-wallet>
                        <?php if (function_exists('bc_csrf_field')) echo bc_csrf_field(); ?>
                        <?php bc_admin_wallet_fields(); ?>
                        <div class="row g-3 mb-4 bg-light p-3 rounded-4 border">
                            <div class="col-md-12">
                                <label class="form-label small fw-bold text-muted text-uppercase">Target Account Type</label>
                                <div class="d-flex gap-3">
                                    <div class="form-check">
                                        <input class="form-check-input" type="radio" name="target" id="targetVendor" value="vendor" <?php echo (!isset($_GET['target']) || $_GET['target'] != 'user') ? 'checked' : ''; ?> onchange="toggleTarget()">
                                        <label class="form-check-label" for="targetVendor">Vendor Account</label>
                                    </div>
                                    <div class="form-check">
                                        <input class="form-check-input" type="radio" name="target" id="targetUser" value="user" <?php echo (isset($_GET['target']) && $_GET['target'] == 'user') ? 'checked' : ''; ?> onchange="toggleTarget()">
                                        <label class="form-check-label" for="targetUser">Vendor's User</label>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div id="vendorSelection" class="<?php echo (isset($_GET['target']) && $_GET['target'] == 'user') ? '' : 'd-none'; ?> mb-4">
                            <label class="form-label small fw-bold text-muted text-uppercase">Select Vendor</label>
                            <select name="vid" id="vid-select" class="form-select form-select-lg rounded-3" onchange="fetchSuggestions()">
                                <option value="0">Choose Vendor...</option>
                                <?php
                                    $vs = mysqli_query($connection_server, "SELECT id, website_url FROM sas_vendors WHERE status=1 ORDER BY website_url ASC");
                                    while($vrow = mysqli_fetch_assoc($vs)){
                                        $selected = (isset($_GET["vid"]) && $_GET["vid"] == $vrow['id']) ? 'selected' : '';
                                        echo '<option value="'.(int)$vrow['id'].'" '.$selected.'>'.htmlspecialchars($vrow['website_url'],ENT_QUOTES,'UTF-8').'</option>';
                                    }
                                ?>
                            </select>
                        </div>

                        <div class="mb-4 position-relative">
                            <label id="identifierLabel" class="form-label small fw-bold text-muted text-uppercase">
                                <?php echo (isset($_GET['target']) && $_GET['target'] == 'user') ? 'Recipient Username' : 'Vendor Email Address'; ?>
                            </label>
                            <input name="identifier" id="identifierInput" type="text" class="form-control form-control-lg rounded-3" value="<?php echo htmlspecialchars($_GET['username'] ?? $_GET['searchq'] ?? ''); ?>" placeholder="..." required autocomplete="off" oninput="fetchSuggestions()" />
                            <div id="suggestionList" class="list-group position-absolute w-100 shadow-sm z-3 d-none" style="top: 100%;"></div>
                        </div>

                        <div class="row g-3 mb-4">
                            <div class="col-md-6">
                                <label class="form-label small fw-bold text-muted text-uppercase">Action</label>
                                <?php $sp_prefill_type = strtolower(trim((string)($_GET['type'] ?? 'credit'))); ?>
                                <select name="type" class="form-select form-select-lg rounded-3" required>
                                    <option value="credit" <?php echo $sp_prefill_type === 'credit' ? 'selected' : ''; ?>>Credit (+)</option>
                                    <option value="debit" <?php echo $sp_prefill_type === 'debit' ? 'selected' : ''; ?>>Debit (-)</option>
                                    <option value="refund" <?php echo $sp_prefill_type === 'refund' ? 'selected' : ''; ?>>Refund</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold text-muted text-uppercase">Amount (₦)</label>
                                <input name="amount" type="number" step="0.01" class="form-control form-control-lg rounded-3" placeholder="0.00" required />
                            </div>
                        </div>

                        <div class="row g-3 mb-2">
                            <div class="col-md-6">
                                <label class="form-label small fw-bold text-muted text-uppercase"><i class="bi bi-shield-lock me-1"></i>Security PIN</label>
                                <input name="pin" type="password" maxlength="4" pattern="[0-9]{4}" inputmode="numeric" placeholder="****" class="form-control form-control-lg rounded-3 text-center fw-bold" required />
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold text-muted text-uppercase"><i class="bi bi-phone-lock me-1"></i>Authenticator / Email Code</label>
                                <input type="hidden" name="totp_code" value="" />
                                <div class="input-group input-group-lg">
                                    <input name="otp_code" type="text" maxlength="6" pattern="[0-9]{6}" inputmode="numeric" placeholder="6-digit code" class="form-control rounded-start-3 text-center fw-bold" />
                                    <button type="button" data-security-send="send_stepup_code" class="btn btn-outline-primary fw-bold">Email code</button>
                                </div>
                                <div data-security-status role="status" aria-live="polite" class="small fw-bold text-center mt-2"></div>
                            </div>
                            <p class="small text-muted mb-0">Every execution needs your PIN plus an authenticator code (or an emailed code). Set both up in Account Settings.</p>
                        </div>

                        <button name="share-fund" type="submit" class="btn btn-primary btn-lg w-100 rounded-pill fw-bold shadow-sm py-3 mt-2">
                            EXECUTE TRANSACTION
                        </button>
                    </form>
                </div>
            </div>
        </div>
      </div>
    </section>

    <script>
    let suggestionTimeout = null;

    function toggleTarget() {
        const isUser = document.getElementById('targetUser').checked;
        document.getElementById('vendorSelection').classList.toggle('d-none', !isUser);
        document.getElementById('identifierLabel').textContent = isUser ? 'Recipient Username' : 'Vendor Email Address';
        document.getElementById('suggestionList').classList.add('d-none');
    }
    
    function fetchSuggestions() {
        const query = document.getElementById('identifierInput').value;
        const target = document.querySelector('input[name="target"]:checked').value;
        const vid = document.getElementById('vid-select').value;
        const list = document.getElementById('suggestionList');

        if (query.length < 2) {
            list.classList.add('d-none');
            return;
        }

        clearTimeout(suggestionTimeout);
        suggestionTimeout = setTimeout(() => {
            fetch(`ajax-suggestions.php?q=${encodeURIComponent(query)}&target=${target}&vid=${vid}`)
                .then(res => res.json())
                .then(data => {
                    list.textContent = '';
                    if (Array.isArray(data) && data.length > 0) {
                        data.forEach(s => {
                            if(typeof s.value !== 'string' || typeof s.label !== 'string')return;
                            const button=document.createElement('button');button.type='button';
                            button.className='list-group-item list-group-item-action py-2';
                            button.textContent=s.label;button.addEventListener('click',()=>selectSuggestion(s.value));
                            list.appendChild(button);
                        });
                        list.classList.remove('d-none');
                    } else {
                        list.classList.add('d-none');
                    }
                });
        }, 300);
    }

    function selectSuggestion(val) {
        document.getElementById('identifierInput').value = val;
        document.getElementById('suggestionList').classList.add('d-none');
    }

    // Close suggestions on click outside
    document.addEventListener('click', function(e) {
        if (!document.getElementById('identifierInput').contains(e.target)) {
            document.getElementById('suggestionList').classList.add('d-none');
        }
    });
    </script>

<?php $bc_wallet_js_file = __DIR__ . '/../asset/bc-admin-wallet.js'; $bc_wallet_js_ver = is_file($bc_wallet_js_file) ? substr(hash_file('sha256', $bc_wallet_js_file), 0, 12) : '1'; ?>
<script src="../asset/bc-admin-wallet.js?v=<?php echo $bc_wallet_js_ver; ?>"></script>
<?php bc_adm_foot(array("area" => "spadmin")); ?>
