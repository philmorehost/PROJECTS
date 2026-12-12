<?php
declare(strict_types=1);

use App\Services\AccountSecurity;
use App\Support\DynamicBrand;
use App\Support\Icons;
use App\Support\QrCode;
use App\Support\Security;
use App\Support\Settings;

$siteTitle = Settings::get('site_title');
$kycStatus = (string) ($kycSummary['status'] ?? 'not_submitted');
$showSecurity = !$securityConfigured || $changeSecurity;
$needsEmail = !$securityConfigured || ($user['role'] ?? '') === 'merchant';
$securityAction = bp_url($changeSecurity ? 'security/setup' : 'onboarding');
ob_start();
?>
<header class="bp-topbar"><div class="bp-container bp-topbar-inner">
  <a href="<?= bp_e(bp_url('')) ?>" class="bp-brand-row" aria-label="<?= bp_e($siteTitle) ?>"><?= DynamicBrand::renderLogoIcon($siteTitle) ?><span class="bp-nav-brand-title"><?= bp_e($siteTitle) ?></span></a>
  <form method="post" action="<?= bp_e(bp_url('logout')) ?>" style="margin:0;"><input type="hidden" name="_token" value="<?= bp_e(Security::csrfToken()) ?>"><button type="submit" class="bp-btn bp-btn-ghost bp-btn-sm">Sign Out</button></form>
</div></header>
<main class="bp-container" style="max-width:660px;padding-top:38px;padding-bottom:70px;">
  <?php if (!empty($user['parent_user_id'])): ?>
    <div class="bp-card-compact bp-mb-4" style="background:rgba(59,130,246,0.08);border:1px solid rgba(59,130,246,0.3);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
      <div>
        <div style="font-weight:600;font-size:14px;color:var(--bp-text);">🏢 Sub-Account Compliance (KYC/KYB) &bull; <?= bp_e($user['company_name'] ?? $user['name']) ?></div>
        <div class="bp-subtle" style="font-size:12px;margin-top:2px;">
          Security credentials and PIN are inherited from your Primary Master Account. Submit identity / business verification below to activate this sub-account.
        </div>
      </div>
      <a href="<?= bp_e(bp_url('dashboard?switch_company=0')) ?>" class="bp-btn bp-btn-secondary bp-btn-sm">
        <?= Icons::svg('chevron-up', 14) ?><span>Return to Master Account</span>
      </a>
    </div>
  <?php endif; ?>

  <div class="bp-mb-4">
    <span class="bp-badge bp-badge-info"><?= !empty($user['parent_user_id']) ? 'Sub-Account Compliance' : 'Secure Onboarding' ?></span>
    <h1 style="font-size:23px;margin:8px 0 4px;"><?= $changeSecurity ? 'Change account security' : (!empty($user['parent_user_id']) ? 'Verify ' . bp_e($user['company_name'] ?? $user['name']) : 'Get ready to accept payments') ?></h1>
    <p class="bp-muted" style="font-size:13.5px;margin:0;">
      <?= !empty($user['parent_user_id'])
        ? 'Submit company identity or business registration review. Sub-account gateway and dashboard access will unlock once approved by an administrator.'
        : 'Set up a PIN and email code or authenticator. When enabled, identity review is required before live payments.' ?>
    </p>
  </div>

  <?php if (isset($_GET['pending_alert'])): ?>
    <div class="bp-card-compact bp-mb-4" role="alert" style="border:1.5px solid #f59e0b;background:#fffbeb;color:#92400e;padding:18px;border-radius:12px;">
      <div style="display:flex;align-items:flex-start;gap:12px;">
        <span style="font-size:24px;line-height:1;">⚠️</span>
        <div>
          <strong style="display:block;font-size:14.5px;margin-bottom:4px;color:#78350f;">Notice: Account Pending Administrator Approval</strong>
          <p style="font-size:13px;line-height:1.5;margin:0 0 6px;color:#92400e;">
            Your merchant account is pending verification. Access to internal pages (dashboard, wallets, API keys, invoices) is restricted until an administrator approves your account.
          </p>
          <p style="font-size:12px;line-height:1.4;margin:0;color:#b45309;font-weight:600;">
            Security Policy: Repeated unauthorized attempts to access internal platform pages will automatically place your account, device, and network pool on the security watch list.
          </p>
        </div>
      </div>
    </div>
  <?php endif; ?>

  <?php if (!empty($error)): ?><div class="bp-card-compact bp-mb-4" role="alert" style="border-color:#ef4444;color:#fca5a5;"><?= bp_e($error) ?></div><?php endif; ?>
  <?php if (!empty($message)): ?><div class="bp-card-compact bp-mb-4" role="status" style="border-color:#10b981;color:#6ee7b7;"><?= bp_e($message) ?></div><?php endif; ?>

  <?php if ($showSecurity): ?>
  <div class="bp-card bp-mb-4">
    <h2 style="font-size:18px;margin:0 0 6px;">1. Secure your account</h2>
    <p class="bp-muted" style="font-size:13px;margin:0 0 16px;">Use a unique PIN. You will enter it alongside a fresh code to sign in and authorize account changes.</p>
    <form method="post" action="<?= bp_e($securityAction) ?>" id="bp-enroll-form" data-require-email="<?= $needsEmail ? '1' : '0' ?>" autocomplete="off">
      <input type="hidden" name="_token" value="<?= bp_e(Security::csrfToken()) ?>">
      <input type="hidden" name="onboarding_action" value="enroll">
      <div class="bp-grid-2">
        <div class="bp-field"><label class="bp-label">Security PIN (6–12 digits)</label><input type="password" name="security_pin" class="bp-input" inputmode="numeric" pattern="[0-9]{6,12}" minlength="6" maxlength="12" autocomplete="new-password" required></div>
        <div class="bp-field"><label class="bp-label">Confirm PIN</label><input type="password" name="security_pin_confirm" class="bp-input" inputmode="numeric" pattern="[0-9]{6,12}" minlength="6" maxlength="12" autocomplete="new-password" required></div>
      </div>
      <div class="bp-field"><label class="bp-label">Second Factor</label><select id="bp-enroll-method" name="mfa_method" class="bp-select">
        <option value="email" <?= ($user['role'] ?? '') === 'merchant' ? 'selected' : '' ?>>Email one-time code</option>
        <option value="totp" <?= ($user['role'] ?? '') === 'admin' ? 'selected' : '' ?>>Google Authenticator / compatible app</option>
      </select></div>
      <div id="bp-enroll-totp" class="bp-card-compact bp-mb-4 <?= ($user['role'] ?? '') === 'merchant' ? 'bp-hidden' : '' ?>" style="text-align:center;">
        <p class="bp-muted" style="font-size:13px;margin:0 0 9px;">Scan with an authenticator app and enter its code below.</p>
        <div style="display:inline-block;background:#fff;padding:8px;border-radius:10px;"><?= QrCode::svg(AccountSecurity::totpUri($enrollSecret, substr((string) $user['email'], 0, 24)), 170) ?></div>
        <div class="bp-mono" style="font-size:12px;letter-spacing:1px;word-break:break-all;margin-top:7px;"><?= bp_e($enrollSecret) ?></div>
        <div class="bp-field bp-mt-4" style="text-align:left;"><label class="bp-label">Authenticator code</label><input id="bp-enroll-totp-code" name="totp_code" class="bp-input bp-mono" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" placeholder="Six digits"></div>
      </div>
      <?php if ($needsEmail): ?><p class="bp-subtle" style="font-size:12px;">Verify <?= bp_e($user['email']) ?> once, even if you use an authenticator.</p><?php endif; ?>
      <?php if (($user['role'] ?? '') === 'admin' && !$securityConfigured): ?>
        <div class="bp-field"><label class="bp-label">cPanel sender email (for account verification)</label>
          <input type="email" name="mail_from_address" class="bp-input" value="<?= bp_e($senderOverride) ?>" required>
          <div class="bp-subtle" style="font-size:12px;">Updating an existing site? Enter a sender on your hosted domain; the code always goes to your existing admin email.</div>
        </div>
      <?php endif; ?>
      <div id="bp-enroll-email" class="bp-field <?= $needsEmail ? '' : 'bp-hidden' ?>">
        <label class="bp-label">Email verification code</label>
        <div class="bp-flex-gap"><input id="bp-enroll-email-code" type="text" name="email_code" class="bp-input bp-mono" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" placeholder="Six digits" style="flex:1;" <?= $needsEmail ? 'required' : '' ?>>
        <button id="bp-enroll-send-code" type="button" class="bp-btn bp-btn-secondary bp-btn-sm">Send Code</button></div>
      </div>
      <button type="submit" class="bp-btn bp-btn-primary bp-btn-block bp-mt-4"><span>Save Security &amp; Continue</span><?= Icons::svg('arrow-right', 16) ?></button>
    </form>
    <form id="bp-enroll-email-fallback" method="post" action="<?= bp_e($securityAction) ?>" style="margin-top:8px;font-size:11.5px;" class="bp-muted">
      <input type="hidden" name="_token" value="<?= bp_e(Security::csrfToken()) ?>">
      <input type="hidden" name="onboarding_action" value="send_email_code">
      <?php if (($user['role'] ?? '') === 'admin' && !$securityConfigured): ?>
        <label class="bp-label">cPanel sender email</label><input type="email" name="mail_from_address" class="bp-input" value="<?= bp_e($senderOverride) ?>" required>
      <?php endif; ?>
      No JavaScript? <button type="submit" class="bp-btn bp-btn-ghost bp-btn-sm">Send email code</button>
    </form>
  </div>
  <?php endif; ?>

  <?php if ($securityConfigured && !$changeSecurity && $kycRequired): ?>
  <?php if (!empty($user['parent_user_id']) && !empty($masterKyc['status']) && $masterKyc['status'] === 'approved' && $kycStatus !== 'approved'): ?>
    <div class="bp-card bp-mb-4" style="background:linear-gradient(135deg, rgba(16,185,129,0.08), rgba(59,130,246,0.08));border:1px solid rgba(16,185,129,0.35);">
      <div style="display:flex;align-items:flex-start;gap:14px;">
        <div style="width:38px;height:38px;border-radius:50%;background:rgba(16,185,129,0.18);display:flex;align-items:center;justify-content:center;color:#10b981;flex-shrink:0;">
          <?= Icons::svg('check', 20) ?>
        </div>
        <div style="flex:1;">
          <h2 style="font-size:16px;margin:0 0 6px;color:var(--bp-text);">Fast-Track Verification with Primary Master Account</h2>
          <p class="bp-muted" style="font-size:13px;margin:0 0 14px;line-height:1.5;">
            Your Primary Master Account has verified identity and business compliance credentials on file. You can inherit and instantly approve this sub-company without waiting for manual document review, or submit separate documents below.
          </p>
          <form method="post" action="<?= bp_e(bp_url('onboarding')) ?>" style="margin:0;">
            <input type="hidden" name="_token" value="<?= bp_e(Security::csrfToken()) ?>">
            <input type="hidden" name="onboarding_action" value="verify_with_primary">
            <button type="submit" class="bp-btn bp-btn-primary" style="display:inline-flex;align-items:center;gap:7px;">
              <?= Icons::svg('shield', 15) ?><span>Verify Instantly with Master Account KYC</span>
            </button>
          </form>
        </div>
      </div>
    </div>
  <?php endif; ?>
  <div class="bp-card">
    <h2 style="font-size:18px;margin:0 0 6px;"><?= !empty($user['parent_user_id']) ? 'Submit Separate Company Verification (KYC/KYB)' : ('2. ' . ($kycStatus === 'approved' ? 'Identity approved' : 'Identity verification') . ' (KYC/KYB)') ?></h2>
    <?php if ($kycStatus === 'pending'): ?>
      <div class="bp-card-compact bp-mb-4" role="status" style="border:1.5px solid #0284c7;background:#f0f9ff;padding:22px;border-radius:12px;box-shadow:0 4px 15px rgba(2,132,199,0.08);">
        <div style="display:flex;align-items:flex-start;gap:14px;">
          <div style="width:42px;height:42px;border-radius:50%;background:rgba(2,132,199,0.14);display:flex;align-items:center;justify-content:center;color:#0284c7;flex-shrink:0;">
            <?= Icons::svg('shield-check', 24) ?>
          </div>
          <div style="flex:1;">
            <strong style="color:#0369a1;font-size:16px;display:block;margin-bottom:6px;font-weight:800;">Identity Verification Submitted &amp; Pending Admin Review</strong>
            <p style="font-size:13.5px;line-height:1.6;color:#1e293b;margin:0 0 12px;">
              Your documents are safely stored in private encrypted storage outside public web access. For platform security and regulatory compliance, payment gateway operations and live API credentials remain locked until an administrator reviews and approves your application.
            </p>
            <div style="font-size:12.5px;color:#0369a1;font-weight:600;display:flex;align-items:center;gap:7px;">
              <span class="bp-pulse-dot" style="width:8px;height:8px;background:#0284c7;border-radius:50%;display:inline-block;"></span>
              <span>Our compliance administrators have been notified. You will receive an email as soon as your account is approved.</span>
            </div>
          </div>
        </div>
      </div>

      <div class="bp-card-compact bp-mb-4" style="background:#ffffff;border:1px solid #e2e8f0;border-radius:12px;padding:18px;">
        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-bottom:12px;border-bottom:1px solid #f1f5f9;padding-bottom:10px;">
          <h3 style="margin:0;font-size:14.5px;font-weight:700;color:#0f172a;">Current Submitted Credentials</h3>
          <span class="bp-badge bp-badge-info" style="font-size:11px;">Pending Review</span>
        </div>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;font-size:12.5px;margin-bottom:16px;">
          <div>
            <div style="color:#64748b;font-size:11px;text-transform:uppercase;font-weight:700;">Account Type</div>
            <div style="color:#0f172a;font-weight:600;margin-top:2px;"><?= ($kycSummary['entity_type'] ?? '') === 'business' ? 'Registered Business (KYB)' : 'Individual (KYC)' ?></div>
          </div>
          <div>
            <div style="color:#64748b;font-size:11px;text-transform:uppercase;font-weight:700;">Legal Name</div>
            <div style="color:#0f172a;font-weight:600;margin-top:2px;"><?= bp_e($kycSummary['legal_name'] ?? 'Submitted') ?></div>
          </div>
          <?php if (!empty($kycSummary['registration_number'])): ?>
          <div>
            <div style="color:#64748b;font-size:11px;text-transform:uppercase;font-weight:700;">Registration / CAC</div>
            <div style="color:#0f172a;font-weight:600;margin-top:2px;"><?= bp_e($kycSummary['registration_number']) ?></div>
          </div>
          <?php endif; ?>
          <div>
            <div style="color:#64748b;font-size:11px;text-transform:uppercase;font-weight:700;">Government ID Type</div>
            <div style="color:#0f172a;font-weight:600;margin-top:2px;"><?= bp_e(ucwords(str_replace('_', ' ', (string)($kycSummary['document_type'] ?? 'ID')))) ?></div>
          </div>
        </div>

        <div style="color:#64748b;font-size:11px;text-transform:uppercase;font-weight:700;margin-bottom:8px;">Encrypted Document Previews</div>
        <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;">
          <a href="<?= bp_e(bp_url('kyc/file/' . (int)$user['id'] . '/id?preview=1')) ?>" target="_blank" rel="noopener" class="bp-btn bp-btn-ghost bp-btn-sm" style="display:inline-flex;align-items:center;gap:6px;border:1px solid #cbd5e1;padding:6px 12px;font-size:12px;color:#0f172a;text-decoration:none;">
            <?= Icons::svg('external', 14) ?><span>Preview ID Document</span>
          </a>
          <a href="<?= bp_e(bp_url('kyc/file/' . (int)$user['id'] . '/selfie?preview=1')) ?>" target="_blank" rel="noopener" class="bp-btn bp-btn-ghost bp-btn-sm" style="display:inline-flex;align-items:center;gap:6px;border:1px solid #cbd5e1;padding:6px 12px;font-size:12px;color:#0f172a;text-decoration:none;">
            <?= Icons::svg('external', 14) ?><span>Preview Camera Selfie</span>
          </a>
          <?php if (($kycSummary['entity_type'] ?? '') === 'business'): ?>
          <a href="<?= bp_e(bp_url('kyc/file/' . (int)$user['id'] . '/business?preview=1')) ?>" target="_blank" rel="noopener" class="bp-btn bp-btn-ghost bp-btn-sm" style="display:inline-flex;align-items:center;gap:6px;border:1px solid #cbd5e1;padding:6px 12px;font-size:12px;color:#0f172a;text-decoration:none;">
            <?= Icons::svg('external', 14) ?><span>Preview Business Certificate</span>
          </a>
          <?php endif; ?>
        </div>

        <div style="margin-top:16px;padding-top:12px;border-top:1px solid #f1f5f9;display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
          <button type="button" id="bp-kyc-edit-toggle" class="bp-btn bp-btn-secondary bp-btn-sm" style="display:inline-flex;align-items:center;gap:6px;">
            <?= Icons::svg('edit', 14) ?><span>Edit / Re-upload Documents</span>
          </button>
          <a href="mailto:<?= bp_e(Settings::get('company_compliance_email', 'compliance@blockpayne.com')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm" style="font-size:12px;color:#64748b;">
            <?= Icons::svg('mail', 13) ?><span>Contact Compliance Support</span>
          </a>
        </div>
      </div>
    <?php endif; ?>

    <div id="bp-kyc-edit-container" class="<?= $kycStatus === 'pending' ? 'bp-hidden bp-mt-4' : '' ?>">
      <?php if ($kycStatus === 'pending'): ?>
        <div class="bp-card-compact bp-mb-3" style="background:rgba(2,132,199,0.07);border:1px solid rgba(2,132,199,0.25);color:#0369a1;font-size:12.5px;padding:12px 14px;border-radius:8px;line-height:1.5;">
          <strong>Update or Replace Documents:</strong> You can correct your legal name, change account type, or upload new files. Any document file left unselected will retain your previously submitted encrypted file.
        </div>
      <?php endif; ?>
      <?php if ($kycStatus === 'rejected'): ?><div class="bp-card-compact bp-mb-4" style="border-color:#ef4444;color:#fca5a5;">Submission needs correction: <?= bp_e((string) ($kycSummary['review_note'] ?? 'Contact an administrator.')) ?></div><?php endif; ?>
      <p class="bp-muted" style="font-size:12.5px;margin:0 0 12px;">Upload your government ID and capture a fresh selfie using this device's camera. Business accounts also need a registration certificate. An admin reviews the documents.</p>
      <form id="bp-kyc-form" method="post" action="<?= bp_e(bp_url('api/kyc/submit')) ?>" data-mfa-method="<?= bp_e(AccountSecurity::method($user)) ?>" data-has-id="<?= !empty($kycSummary['has_id']) ? '1' : '0' ?>" data-has-selfie="<?= !empty($kycSummary['has_selfie']) ? '1' : '0' ?>" data-has-business="<?= !empty($kycSummary['has_business']) ? '1' : '0' ?>" enctype="multipart/form-data">
        <input type="hidden" name="_token" value="<?= bp_e(Security::csrfToken()) ?>">
        <input type="hidden" name="camera_nonce" value="<?= bp_e($cameraNonce) ?>">
        <div class="bp-grid-2">
          <div class="bp-field"><label class="bp-label">Account Type</label><select id="bp-kyc-entity" name="entity_type" class="bp-select"><option value="individual" <?= ($kycSummary['entity_type'] ?? '') === 'individual' ? 'selected' : '' ?>>Individual (KYC)</option><option value="business" <?= ($kycSummary['entity_type'] ?? '') === 'business' ? 'selected' : '' ?>>Registered Business (KYB)</option></select></div>
          <div class="bp-field"><label class="bp-label">Full Legal Name (ID holder)</label><input name="legal_name" type="text" class="bp-input" maxlength="160" value="<?= bp_e($kycSummary['legal_name'] ?? '') ?>" required></div>
        </div>
        <div id="bp-kyc-business" class="<?= ($kycSummary['entity_type'] ?? '') === 'business' ? '' : 'bp-hidden' ?>">
          <div class="bp-field"><label class="bp-label">Business Registration Number</label><input name="registration_number" type="text" class="bp-input" maxlength="100" value="<?= bp_e($kycSummary['registration_number'] ?? '') ?>"></div>
          <div class="bp-field">
            <label class="bp-label">Registration Certificate (JPG, PNG or PDF; max 5 MB)<?= !empty($kycSummary['has_business']) ? ' <span class="bp-subtle">(File on record; choose new file to replace)</span>' : '' ?></label>
            <input type="file" id="bp-kyc-biz-input" name="business_document" class="bp-input" accept="image/jpeg,image/png,application/pdf">
            <div id="bp-biz-preview-wrap" class="bp-hidden bp-mt-2" style="background:var(--bp-card, #0f172a);border:1px solid var(--bp-border);border-radius:10px;padding:10px;display:flex;align-items:center;gap:12px;">
              <img id="bp-biz-thumb" src="" alt="Business Cert Thumbnail" style="width:72px;height:52px;object-fit:cover;border-radius:6px;border:1px solid var(--bp-border);background:#1e293b;">
              <div id="bp-biz-pdf-badge" class="bp-hidden" style="width:72px;height:52px;border-radius:6px;background:rgba(239,68,68,0.15);border:1px solid rgba(239,68,68,0.3);display:flex;align-items:center;justify-content:center;color:#ef4444;font-weight:700;font-size:12px;">PDF DOC</div>
              <div style="flex:1;min-width:0;">
                <div id="bp-biz-filename" style="font-size:12.5px;font-weight:600;color:var(--bp-text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">Certificate</div>
                <div id="bp-biz-filesize" class="bp-subtle" style="font-size:11px;">0 KB</div>
                <div id="bp-biz-scan-badge" class="bp-badge bp-badge-success" style="font-size:10px;margin-top:3px;">Antivirus: Clean</div>
              </div>
            </div>
          </div>
        </div>
        <div class="bp-grid-2">
          <div class="bp-field"><label class="bp-label">Government ID Type</label><select name="document_type" class="bp-select"><option value="drivers_license" <?= ($kycSummary['document_type'] ?? '') === 'drivers_license' ? 'selected' : '' ?>>Driver's License</option><option value="passport" <?= ($kycSummary['document_type'] ?? '') === 'passport' ? 'selected' : '' ?>>International Passport</option><option value="government_id" <?= ($kycSummary['document_type'] ?? '') === 'government_id' ? 'selected' : '' ?>>Other Government-Approved ID</option></select></div>
          <div class="bp-field">
            <label class="bp-label">Government ID (JPG, PNG or PDF; max 5 MB)<?= !empty($kycSummary['has_id']) ? ' <span class="bp-subtle">(File on record; choose new file to replace)</span>' : '' ?></label>
            <input type="file" id="bp-kyc-id-input" name="identity_document" class="bp-input" accept="image/jpeg,image/png,application/pdf" <?= empty($kycSummary['has_id']) ? 'required' : '' ?>>
            <div id="bp-id-preview-wrap" class="bp-hidden bp-mt-2" style="background:var(--bp-card, #0f172a);border:1px solid var(--bp-border);border-radius:10px;padding:10px;display:flex;align-items:center;gap:12px;">
              <img id="bp-id-thumb" src="" alt="ID Preview Thumbnail" style="width:72px;height:52px;object-fit:cover;border-radius:6px;border:1px solid var(--bp-border);background:#1e293b;">
              <div id="bp-id-pdf-badge" class="bp-hidden" style="width:72px;height:52px;border-radius:6px;background:rgba(239,68,68,0.15);border:1px solid rgba(239,68,68,0.3);display:flex;align-items:center;justify-content:center;color:#ef4444;font-weight:700;font-size:12px;">PDF DOC</div>
              <div style="flex:1;min-width:0;">
                <div id="bp-id-filename" style="font-size:12.5px;font-weight:600;color:var(--bp-text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">Document</div>
                <div id="bp-id-filesize" class="bp-subtle" style="font-size:11px;">0 KB</div>
                <div id="bp-id-scan-badge" class="bp-badge bp-badge-success" style="font-size:10px;margin-top:3px;">Antivirus: Clean</div>
              </div>
            </div>
          </div>
        </div>
        <div class="bp-card-compact bp-mb-4">
          <label class="bp-label">Live Camera Selfie (camera capture only)<?= !empty($kycSummary['has_selfie']) ? ' <span class="bp-subtle">(Snapshot on record; retake to replace)</span>' : '' ?></label>
          <div class="bp-flex-gap bp-mb-2"><button id="bp-kyc-camera" type="button" class="bp-btn bp-btn-secondary bp-btn-sm">Turn On Camera</button><button id="bp-kyc-snapshot" type="button" class="bp-btn bp-btn-primary bp-btn-sm" disabled>Take Selfie Snapshot</button></div>
          <video id="bp-kyc-video" autoplay muted playsinline class="bp-hidden" style="max-width:100%;width:300px;aspect-ratio:4/3;object-fit:cover;border-radius:10px;background:#020617;"></video>
          <div id="bp-selfie-preview-wrap" class="bp-hidden bp-mt-2" style="background:var(--bp-card, #0f172a);border:1px solid var(--bp-border);border-radius:10px;padding:10px;display:flex;align-items:center;gap:12px;width:fit-content;max-width:100%;">
            <img id="bp-kyc-preview" alt="Selfie snapshot preview" style="width:84px;height:84px;object-fit:cover;border-radius:50%;border:2px solid var(--bp-primary, #10b981);background:#020617;">
            <div>
              <div style="font-size:13px;font-weight:700;color:var(--bp-text);">Live Selfie Captured</div>
              <div class="bp-subtle" style="font-size:11.5px;">Ready for verification</div>
              <div class="bp-badge bp-badge-success" style="font-size:10px;margin-top:4px;">Antivirus: Verified Safe Snapshot</div>
            </div>
          </div>
          <div id="bp-kyc-camera-status" class="bp-subtle" style="font-size:12px;margin-top:7px;">Camera access requires HTTPS and your permission. You cannot upload a selfie from a file.</div>
        </div>
        <div id="bp-antimalware-alert" class="bp-card-compact bp-hidden bp-mb-4" style="background:rgba(239,68,68,0.1);border:1px solid rgba(239,68,68,0.3);color:#ef4444;font-size:13px;line-height:1.5;"></div>
        <div class="bp-field"><label style="display:flex;align-items:flex-start;gap:9px;font-size:12px;"><input type="checkbox" name="identity_consent" value="1" required> I consent to secure storage, automatic antivirus scanning, and manual review of my identity documents and selfie for merchant verification.</label></div>
        <button type="submit" class="bp-btn bp-btn-primary bp-btn-block"><?= $kycStatus === 'pending' ? 'Update &amp; Re-submit for Review' : 'Submit Identity for Review' ?></button>
        <p class="bp-subtle" style="font-size:11px;margin:10px 0 0;">Files are encrypted at rest and restricted to unlocked admins. A camera snapshot is not certified biometric liveness verification.</p>
      </form>
    </div>
  <?php elseif ($securityConfigured && !$changeSecurity && !$kycRequired): ?>
    <div class="bp-card"><p class="bp-muted" style="margin:0;">Security is ready. Continue to your dashboard.</p><a class="bp-btn bp-btn-primary bp-mt-4" href="<?= bp_e(bp_url('dashboard')) ?>">Go to Dashboard</a></div>
  <?php endif; ?>
  <?php if ($changeSecurity): ?><a class="bp-btn bp-btn-ghost bp-mt-4" href="<?= bp_e(bp_url('dashboard?tab=settings')) ?>">Cancel and return to settings</a><?php endif; ?>
</main>
<?php
$bodyContent = (string) ob_get_clean();
$pageTitle = $changeSecurity ? 'Change Security' : 'Secure Onboarding';
require __DIR__ . '/layout.php';
