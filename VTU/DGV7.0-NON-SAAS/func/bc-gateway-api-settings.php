<?php
require_once __DIR__.'/bc-paid-entitlements.php';
function bc_gateway_api_entitled($db,$vid,$slug) {
    $providers=bc_fintech_api_providers();if(!isset($providers[$slug]) || (int)$vid<=0)return false;
    if(!bc_is_saas_edition())return true;
    $price=bc_paid_money(bc_paid_option($db,'sas_super_admin_options','fintech_api_price_'.$slug,null,(string)$providers[$slug]['default_price']));
    return $price==='0.00' || bc_paid_option($db,'sas_settings','fintech_api_access_'.$slug,(int)$vid)!=='';
}
function bc_gateway_api_read($db,$vid,$slug) {
    if(!in_array($slug,['klasha'],true))throw new RuntimeException('invalid_gateway');
    if(!bc_gateway_api_entitled($db,$vid,$slug))throw new RuntimeException('purchase_required');
    $vid=(int)$vid;
    $q=bc_paid_query($db,"SELECT sealed_config FROM sas_gateway_api_credentials WHERE vendor_id=$vid AND gateway_slug='$slug' LIMIT 2");
    if(mysqli_num_rows($q)===0)return null;
    if(mysqli_num_rows($q)!==1 || !function_exists('bc_stepup_open_secret'))throw new RuntimeException('config_unavailable');
    $raw=bc_stepup_open_secret(mysqli_fetch_assoc($q)['sealed_config']);$doc=json_decode($raw,true);
    if(!is_array($doc) || ($doc['vendor_id']??0)!==$vid || ($doc['gateway']??'')!==$slug)throw new RuntimeException('config_unavailable');
    return $doc;
}
function bc_gateway_api_save($db,$actor,$slug,$input) {
    if(empty($GLOBALS['bc_paid_action_verified']))return 'verification_required';
    if(!in_array($slug,['klasha'],true))return 'invalid_gateway';
    $vid=(int)$actor['id'];$begun=false;
    try{
        if(empty($GLOBALS['mySqlPass']) || !function_exists('openssl_encrypt'))throw new RuntimeException('encryption_unavailable');
        $tx=mysqli_fetch_assoc(bc_paid_query($db,'SELECT @@session.autocommit AS auto_commit'));
        if((int)$tx['auto_commit']!==1 || mysqli_query($db,'SET TRANSACTION ISOLATION LEVEL READ COMMITTED')!==true)throw new RuntimeException('outer_transaction');
        foreach(['sas_vendors','sas_gateway_api_credentials','sas_super_admin_options','sas_settings'] as $t){
            $r=mysqli_fetch_assoc(bc_paid_query($db,"SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$t'"));
            if(!$r || strtoupper($r['ENGINE'])!=='INNODB')throw new RuntimeException('schema_unavailable');
        }
        if(!mysqli_begin_transaction($db))throw new RuntimeException('transaction_failed');$begun=true;
        $row=mysqli_fetch_assoc(bc_paid_query($db,"SELECT * FROM sas_vendors WHERE id=$vid LIMIT 1 FOR UPDATE"));
        if(!$row || (int)$row['status']!==1 || !empty($row['is_blocked']) || !empty($row['force_password_change']))throw new RuntimeException('restricted');
        if(function_exists('bc_enrollment_reason') && bc_enrollment_reason($row,'vendor',true)!=='')throw new RuntimeException('restricted');
        // Bind the action to the security identity that completed step-up.
        foreach(['security_pin','password','totp_secret','two_factor_type'] as $field)if(($row[$field]??'')!==($actor[$field]??''))throw new RuntimeException('identity_changed');
        $old=bc_gateway_api_read($db,$vid,$slug)??[];
        $doc=['vendor_id'=>$vid,'gateway'=>$slug];
        $fields=['public_key','secret_key','encrypt_key','login_email','business_id'];
        foreach($fields as $key){
            $value=$input['gateway_'.$key]??'';
            if(!is_string($value))throw new RuntimeException('invalid_fields');
            if(strlen($value)>2048 || preg_match('/[\x00-\x1f\x7f]/',$value))throw new RuntimeException('invalid_fields');
            $doc[$key]=$value!==''?$value:(string)($old[$key]??'');
        }
        if($doc['public_key']==='' || $doc['secret_key']==='' || $doc['encrypt_key']==='' || !filter_var($doc['login_email'],FILTER_VALIDATE_EMAIL))throw new RuntimeException('invalid_fields');
        $sealed=bc_stepup_seal_secret(json_encode($doc,JSON_THROW_ON_ERROR));
        if(strpos($sealed,'gcm:')!==0)throw new RuntimeException('encryption_unavailable');
        $value=mysqli_real_escape_string($db,$sealed);
        bc_paid_query($db,"INSERT INTO sas_gateway_api_credentials (vendor_id,gateway_slug,sealed_config) VALUES ($vid,'$slug','$value') ON DUPLICATE KEY UPDATE sealed_config='$value',updated_at=CURRENT_TIMESTAMP");
        if(bc_gateway_api_read($db,$vid,$slug)!==$doc)throw new RuntimeException('save_unconfirmed');
        if(!mysqli_commit($db))throw new RuntimeException('commit_failed');
        return 'success';
    }catch(Throwable $e){if($begun)mysqli_rollback($db);return $e->getMessage()==='purchase_required'?'purchase_required':'unavailable';}
}
function bc_gateway_api_cards($db,$actor) {
    foreach(['klasha'=>'Klasha'] as $slug=>$label){
        $saved=null;$ready=false;$access=false;try{$access=bc_gateway_api_entitled($db,(int)$actor['id'],$slug);if($access){$saved=bc_gateway_api_read($db,(int)$actor['id'],$slug);$ready=is_array($saved);}}catch(Throwable $ignored){}
        $saved=is_array($saved)?$saved:[];
        ?>
        <div class="card p-4 mb-4" id="gateway-<?php echo $slug; ?>">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <h5 class="mb-0"><?php echo $label; ?> API Settings</h5>
            <span class="badge <?php echo $ready?'bg-success bg-opacity-10 text-success':'bg-secondary bg-opacity-10 text-secondary'; ?> rounded-pill px-3 py-2"><?php echo $ready?'Saved':'Not Saved'; ?></span>
        </div>
        <?php if (function_exists('bc_adm_render_api_info_box')) bc_adm_render_api_info_box('klasha-gateway'); ?>
        <?php
            $klasha_host = (string)($GLOBALS['web_http_host'] ?? '');
            if ($klasha_host === '' && !empty($_SERVER['HTTP_HOST'])) {
                $klasha_scheme = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') ? 'https' : 'http';
                $klasha_host = $klasha_scheme . '://' . $_SERVER['HTTP_HOST'];
            }
            $klasha_webhook_url = $klasha_host !== '' ? rtrim($klasha_host, '/') . '/users-klasha.php' : '/users-klasha.php';
        ?>
        <div class="mb-3 p-3 rounded-3 border bg-light">
            <label class="form-label small fw-bold mb-1" for="klashaWebhookUrl">Klasha Webhook URL</label>
            <div class="input-group input-group-sm">
                <input id="klashaWebhookUrl" type="text" class="form-control bg-white font-monospace" value="<?php echo htmlspecialchars($klasha_webhook_url,ENT_QUOTES,'UTF-8'); ?>" readonly>
                <button type="button" class="btn btn-outline-primary fw-bold" onclick="var inp=document.getElementById('klashaWebhookUrl');if(inp){navigator.clipboard.writeText(inp.value).then(()=>{this.textContent='Copied';setTimeout(()=>{this.textContent='Copy';},1800);}).catch(()=>{inp.select();});}">Copy</button>
            </div>
            <div class="small text-muted mt-1">Webhook endpoint is live at <code>/users-klasha.php</code> (fails closed until a Klasha webhook signature header is configured; collections are verified via Transaction Status API).</div>
        </div>
        <p><?php echo $ready?'Encrypted configuration saved.':'No encrypted configuration saved.'; ?> Blank fields retain the previously saved values. Account Password / Token is never sent back to this form.</p>
        <p>Saving configuration does not enable withdrawals or bypass compliance, Service Control or financial holds. Crypto staging and live activation remain paused.</p>
        <?php if(!$access): ?><p>Purchase <?php echo $label; ?> access in <a href="#fintech-api-access">Fintech API Access</a> before saving keys.</p><?php else: ?>
        <form method="post" autocomplete="off" data-paid-save>
        <?php $fields=['public_key'=>'Merchant Public Key','secret_key'=>'Account Password / Token','encrypt_key'=>'Encryption Key','login_email'=>'Login Email','business_id'=>'Business ID (optional)']; ?>
        <?php foreach($fields as $key=>$title):
            $saved_val=(string)($saved[$key]??'');
            $is_saved=$saved_val!=='';
            $is_secret=($key==='secret_key');
            $input_type=$key==='login_email'?'email':'text';
            $placeholder=$is_secret?($is_saved?'••••••••••••':'Enter Account Password / Token'):($key==='business_id'?'Optional Business ID':'Enter '.$title);
        ?><label class="d-block my-2"><span><?php echo $title; ?></span><?php if($is_saved): ?><span class="badge bg-success bg-opacity-10 text-success ms-2"><?php echo $is_secret?'Saved ••••••••••••':'Saved'; ?></span><?php endif; ?><?php if($is_secret): ?><input class="form-control mt-1" name="gateway_<?php echo $key; ?>" type="password" value="" placeholder="<?php echo htmlspecialchars($placeholder,ENT_QUOTES,'UTF-8'); ?>" autocomplete="new-password" maxlength="2048"><?php else: ?><input class="form-control mt-1" name="gateway_<?php echo $key; ?>" type="<?php echo $input_type; ?>" value="<?php echo htmlspecialchars($saved_val,ENT_QUOTES,'UTF-8'); ?>" placeholder="<?php echo htmlspecialchars($placeholder,ENT_QUOTES,'UTF-8'); ?>" autocomplete="new-password" maxlength="2048"><?php endif; ?></label><?php endforeach; ?>
        <?php bc_paid_fields($actor,'paid_gateway_'.$slug); ?>
        <button class="btn btn-primary mt-2" name="save-paid-gateway" value="<?php echo $slug; ?>">Save <?php echo $label; ?> API Settings</button>
        </form><?php endif; ?></div>
        <?php
    }
}
function bc_gateway_prices_save($db,$actor,$input) {
    if(empty($GLOBALS['bc_paid_action_verified']))return false;
    $begun=false;
    try{
        $prices=[];foreach(bc_fintech_api_providers() as $slug=>$meta)$prices[$slug]=bc_paid_money($input['fintech_api_price_'.$slug]??'');
        $tx=mysqli_fetch_assoc(bc_paid_query($db,'SELECT @@session.autocommit AS auto_commit'));
        if((int)$tx['auto_commit']!==1 || mysqli_query($db,'SET TRANSACTION ISOLATION LEVEL READ COMMITTED')!==true)throw new RuntimeException('outer_transaction');
        foreach(['sas_super_admin','sas_super_admin_options'] as $t){$r=mysqli_fetch_assoc(bc_paid_query($db,"SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$t'"));if(!$r || strtoupper($r['ENGINE'])!=='INNODB')throw new RuntimeException('schema_unavailable');}
        if(!mysqli_begin_transaction($db))throw new RuntimeException('transaction_failed');$begun=true;$id=(int)$actor['id'];
        $row=mysqli_fetch_assoc(bc_paid_query($db,"SELECT * FROM sas_super_admin WHERE id=$id LIMIT 1 FOR UPDATE"));
        if(!$row || (int)$row['status']!==1 || !empty($row['is_blocked']) || !empty($row['force_password_change']))throw new RuntimeException('restricted');
        foreach(['security_pin','password','totp_secret','two_factor_type'] as $field)if(($row[$field]??'')!==($actor[$field]??''))throw new RuntimeException('identity_changed');
        foreach($prices as $slug=>$price){
            $name='fintech_api_price_'.$slug;
            bc_paid_option($db,'sas_super_admin_options',$name); // fail closed on legacy duplicates
            bc_paid_query($db,"INSERT INTO sas_super_admin_options (option_name,option_value) VALUES ('$name','$price') ON DUPLICATE KEY UPDATE option_value='$price'");
            if(bc_paid_option($db,'sas_super_admin_options',$name)!==$price)throw new RuntimeException('save_unconfirmed');
        }
        if(!mysqli_commit($db))throw new RuntimeException('commit_failed');
        unset($_SESSION['super_admin_options_cache']);return true;
    }catch(Throwable $e){if($begun)mysqli_rollback($db);return false;}
}
