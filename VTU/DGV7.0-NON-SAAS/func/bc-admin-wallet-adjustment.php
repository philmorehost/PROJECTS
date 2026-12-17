<?php
/** Explicit tenant/recipient resolution. Never use the request host to choose a funding recipient. */
require_once __DIR__.'/bc-incident-wallet.php';
function bc_admin_wallet_request($role,$actor,$input) {
    $text=function($key,$default='')use($input){$v=$input[$key]??$default;if(!is_string($v))throw new RuntimeException('Invalid request field.');return trim($v);};
    if(!in_array($role,['admin','spadmin'],true) || empty($actor['id']))throw new RuntimeException('Invalid authority.');
    $type=$text('type');if(!in_array($type,['credit','debit','refund'],true))throw new RuntimeException('Choose credit, debit or refund.');
    $amount=bc_incident_decimal($text('amount'));if($amount===null)throw new RuntimeException('Enter a positive amount, without commas or signs.');
    $target=$role==='admin'?'user':$text('target','vendor');
    if(!in_array($target,['user','vendor'],true))throw new RuntimeException('Invalid target.');
    $identifier=strtolower($text($role==='admin'?'user':'identifier'));
    if($identifier==='' || strlen($identifier)>225)throw new RuntimeException('Enter the recipient.');
    $vid=$role==='admin'?(int)$actor['id']:($target==='user'?(int)$text('vid','0'):0);
    if($target==='user' && $vid<=0)throw new RuntimeException('Choose the recipient vendor.');
    $original=$text('original_reference');
    if($type==='refund' && ($original==='' || !preg_match('/\A[A-Za-z0-9_.:-]{1,225}\z/D',$original)))throw new RuntimeException('Refund requires the original debit reference.');
    return ['type'=>$type,'amount'=>$amount,'target'=>$target,'identifier'=>$identifier,'vendor_id'=>$vid,'original'=>$type==='refund'?$original:''];
}
function bc_admin_wallet_apply($db,$request,$reference) {
    $esc=function($s)use($db){return mysqli_real_escape_string($db,$s);};
    $identifier=$esc($request['identifier']);$vid=(int)$request['vendor_id'];
    if($request['target']==='vendor'){
        // The form accepts an EMAIL, whereas chargeOtherVendor expects a numeric ID.
        $q=mysqli_query($db,"SELECT * FROM sas_vendors WHERE email='$identifier' LIMIT 2");
    }else $q=mysqli_query($db,"SELECT * FROM sas_users WHERE vendor_id=$vid AND username='$identifier' LIMIT 2");
    if(!$q || mysqli_num_rows($q)!==1)return ['ok'=>false,'message'=>'Recipient not uniquely found in the selected scope.'];
    $row=mysqli_fetch_assoc($q);
    if(isset($request['recipient_id']) && (int)$request['recipient_id']!==(int)$row['id'])return ['ok'=>false,'message'=>'Recipient identity changed. Refresh before creating a new request.'];
    if((int)$row['status']!==1 || !empty($row['is_blocked']))return ['ok'=>false,'message'=>'Recipient account is restricted.'];
    $is_vendor=$request['target']==='vendor';if($is_vendor)$vid=(int)$row['id'];
    if(!$is_vendor){
        $q=mysqli_query($db,"SELECT status,is_blocked FROM sas_vendors WHERE id=$vid LIMIT 1");$tenant=$q?mysqli_fetch_assoc($q):null;
        if(!$tenant || (int)$tenant['status']!==1 || !empty($tenant['is_blocked']))return ['ok'=>false,'message'=>'Recipient vendor is restricted.'];
    }
    $type=$request['type'];$amount=$request['amount'];$direction=$type==='debit'?'debit':'credit';
    $label=$type==='refund'?'Refund':'Wallet '.ucfirst($type);
    $description=$type==='refund'?"Refund for Ref:'".$request['original']."'":'Verified administrative wallet '.$type;
    $username=$is_vendor?'':$row['username'];
    $actor=$is_vendor?'vendor':'user:'.strtolower($username);
    $canonical=$type==='refund'?'refund:'.$request['original']:'reference:'.$reference;
    $key=hash('sha256',json_encode([$vid,$actor,$direction,$canonical]));
    $fingerprint=hash('sha256',json_encode([$vid,$actor,$direction,$amount,$type==='refund'?$request['original']:$canonical]));
    $recorded=function()use($db,$key,$fingerprint){
        $q=mysqli_query($db,"SELECT payload_hash,reference FROM sas_wallet_mutation_events WHERE event_key='$key' LIMIT 1");
        $event=$q?mysqli_fetch_assoc($q):null;
        return $event && hash_equals($fingerprint,(string)$event['payload_hash'])?(string)$event['reference']:null;
    };
    $old=$recorded();
    if($old!==null){
        if($type==='refund' && $old!==$reference){
            return ['ok'=>false,'message'=>'This transaction has already been refunded (Reference: '.$old.'). Duplicate refunds are blocked.'];
        }
        return ['ok'=>true,'message'=>'Wallet '.$type.' recorded. Reference: '.$old,'reference'=>$old,'vendor_id'=>$vid];
    }
    $result=bc_incident_wallet_post($vid,$username,$direction,'admin_wallet',$label,$reference,'',$amount,$amount,$description,'WEB','ADMIN',1,$is_vendor);
    $actual=$recorded();
    if($result!=='success'){
        if($actual===$reference)return ['ok'=>true,'message'=>'Wallet '.$type.' recorded. Reference: '.$actual,'reference'=>$actual,'vendor_id'=>$vid];
        return ['ok'=>false,'message'=>(string)($GLOBALS['bc_charge_failure_reason']??'Wallet update refused. Check the source debit for refunds; historical debits without a durable event require reconciliation, not a new credit.')];
    }
    $actual=$actual??$reference;
    $ok_msg=$type==='refund'
        ? 'Wallet refund recorded and original transaction marked Failed. Reference: '.$actual
        : 'Wallet '.$type.' recorded. Reference: '.$actual;
    return ['ok'=>true,'message'=>$ok_msg,'reference'=>$actual,'vendor_id'=>$vid];
}
function bc_admin_wallet_lookup_refund($db,$role,$actor,$input) {
    if(!in_array($role,['admin','spadmin'],true) || empty($actor['id']))return ['ok'=>false,'eligible'=>false,'message'=>'Invalid authority.'];
    $original=trim((string)($input['original_reference']??''));
    if($original==='' || !preg_match('/\A[A-Za-z0-9_.:-]{1,225}\z/D',$original)){
        return ['ok'=>false,'eligible'=>false,'message'=>'Enter a valid transaction reference.'];
    }
    $target=$role==='admin'?'user':(($input['target']??'vendor')==='user'?'user':'vendor');
    $is_vendor=$target==='vendor';
    $vid=$role==='admin'?(int)$actor['id']:($is_vendor?0:(int)($input['vid']??0));
    $esc=function($s)use($db){return mysqli_real_escape_string($db,(string)$s);};
    $orig_sql=$esc($original);
    $orig_like=$esc(addcslashes($original,'%_\\'));
    if($is_vendor){
        $sql="SELECT t.id,t.vendor_id,v.email AS identifier,t.product_unique_id,t.type_alternative,t.reference,t.amount,t.discounted_amount,t.description,t.status,t.date FROM sas_vendor_transactions t LEFT JOIN sas_vendors v ON v.id=t.vendor_id WHERE t.reference='$orig_sql'".($vid>0?" AND t.vendor_id=$vid":"")." LIMIT 2";
    }else{
        $sql="SELECT id,vendor_id,username AS identifier,product_unique_id,type_alternative,reference,amount,discounted_amount,description,status,date FROM sas_transactions WHERE reference='$orig_sql'".($vid>0?" AND vendor_id=$vid":"")." LIMIT 2";
    }
    $q=mysqli_query($db,$sql);
    if(!$q || mysqli_num_rows($q)===0){
        return ['ok'=>false,'eligible'=>false,'message'=>'No transaction found for reference '.$original.'.'];
    }
    if(mysqli_num_rows($q)>1){
        return ['ok'=>false,'eligible'=>false,'message'=>'Select the recipient vendor first to look up this reference.'];
    }
    $tx=mysqli_fetch_assoc($q);
    $tx_vid=(int)($tx['vendor_id']??0);
    $identifier=strtolower(trim((string)($tx['identifier']??'')));
    if($tx_vid<=0 || $identifier===''){
        return ['ok'=>false,'eligible'=>false,'message'=>'Transaction account details are incomplete.'];
    }
    $type_alt_l=strtolower(trim((string)($tx['type_alternative']??'')));
    $prod_uid_l=strtolower(trim((string)($tx['product_unique_id']??'')));
    if(strpos($type_alt_l,'refund')!==false || strpos($type_alt_l,'credit')!==false || strpos($type_alt_l,'wallet funding')!==false || in_array($prod_uid_l,['wallet_funding','manual_funding'],true)){
        return ['ok'=>false,'eligible'=>false,'message'=>'This reference is a credit/funding/refund entry and cannot be refunded.'];
    }
    $actor_key=$is_vendor?'vendor':'user:'.$identifier;
    $refund_key=hash('sha256',json_encode([$tx_vid,$actor_key,'credit','refund:'.$original]));
    $q_ev_rf=mysqli_query($db,"SELECT reference FROM sas_wallet_mutation_events WHERE event_key='$refund_key' LIMIT 1");
    if($q_ev_rf && ($ev_rf=mysqli_fetch_assoc($q_ev_rf))){
        return ['ok'=>false,'eligible'=>false,'already_refunded'=>true,'message'=>'Already refunded (Refund Ref: '.(string)$ev_rf['reference'].'). Duplicate refunds are blocked.'];
    }
    $history=$is_vendor?'sas_vendor_transactions':'sas_transactions';
    $scope=$is_vendor?'':" AND username='".$esc($identifier)."'";
    $q_dup=mysqli_query($db,"SELECT reference,description".(!$is_vendor?',api_reference':'')." FROM $history WHERE vendor_id=$tx_vid$scope AND type_alternative='Refund' AND (".(!$is_vendor?"api_reference IN ('cancel_pending:$orig_sql','cancel_old_pending:$orig_sql') OR ":"")."description LIKE '%$orig_like%') LIMIT 10");
    if($q_dup){
        while($dup_row=mysqli_fetch_assoc($q_dup)){
            $dup_api=(string)($dup_row['api_reference']??'');
            if($dup_api==='cancel_pending:'.$original || $dup_api==='cancel_old_pending:'.$original || bc_incident_refund_source($dup_row['description']??'')===$original){
                return ['ok'=>false,'eligible'=>false,'already_refunded'=>true,'message'=>'Already refunded (Refund Ref: '.(string)$dup_row['reference'].'). Duplicate refunds are blocked.'];
            }
        }
    }
    if((int)$tx['status']===3){
        return ['ok'=>false,'eligible'=>false,'already_refunded'=>true,'message'=>'Transaction '.$original.' is already marked Failed/Refunded. Duplicate refunds are blocked.'];
    }
    $debit_key=hash('sha256',json_encode([$tx_vid,$actor_key,'debit','reference:'.$original]));
    $q_db=mysqli_query($db,"SELECT amount FROM sas_wallet_mutation_events WHERE event_key='$debit_key' LIMIT 1");
    $debit_ev=$q_db?mysqli_fetch_assoc($q_db):null;
    if(!$debit_ev){
        return ['ok'=>false,'eligible'=>false,'message'=>'No durable debit event found for '.$original.'. Legacy transactions require manual reconciliation.'];
    }
    $refund_amount=bc_incident_decimal($debit_ev['amount']);
    if($refund_amount===null){
        return ['ok'=>false,'eligible'=>false,'message'=>'Recorded debit amount is invalid for refund.'];
    }
    $status_label=(int)$tx['status']===2?'Pending':'Success';
    $amount_formatted='₦'.number_format((float)$refund_amount,2);
    $product_label=trim((string)($tx['type_alternative']??'Transaction'));
    $target_label=trim((string)($tx['product_unique_id']??''));
    $who=$is_vendor?$identifier:'@'.$identifier;
    $summary='Verified debit: '.$product_label.($target_label!==''?' ('.$target_label.')':'').' for '.$who.' — '.$amount_formatted.' ('.$status_label.' → will be marked Failed & Refunded)';
    return [
        'ok'=>true,
        'eligible'=>true,
        'reference'=>$original,
        'target'=>$target,
        'vendor_id'=>$tx_vid,
        'username'=>$identifier,
        'amount'=>$refund_amount,
        'amount_formatted'=>$amount_formatted,
        'product'=>$product_label,
        'product_target'=>$target_label,
        'tx_status'=>(int)$tx['status'],
        'tx_status_label'=>$status_label,
        'date'=>(string)($tx['date']??''),
        'message'=>$summary,
    ];
}
function bc_admin_wallet_handle($role,$actor) {
    if(!isset($_POST['share-fund']) && !isset($_POST['send_stepup_code']) && !isset($_POST['lookup_refund_reference']))return;
    $is_ajax=strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH']??''))==='xmlhttprequest'
        || stripos((string)($_SERVER['HTTP_ACCEPT']??''),'application/json')!==false;
    bc_validate_csrf($is_ajax);$table=$role==='spadmin'?'sas_super_admin':'sas_vendors';
    $reply=function($ok,$message,$extra=[])use($is_ajax){
        if($is_ajax){
            if(!headers_sent()){header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store');}
            echo json_encode(array_merge(['status'=>$ok?'success':'error','message'=>$message],$extra));exit;
        }
        $_SESSION['product_purchase_response']=$message;
        $_SESSION['product_purchase_status']=$ok?'success':'error';
        if($ok && !empty($extra['reference']))$_SESSION['last_transaction_ref']=(string)$extra['reference'];
        $redirect_target=trim((string)($_SERVER['REQUEST_URI']??''));
        if($redirect_target==='' || $redirect_target[0]!=='/')$redirect_target='ShareFund.php';
        if(!headers_sent()){header('Location: '.$redirect_target,true,303);}
        exit;
    };
    if((int)($actor['status']??0)!==1 || !empty($actor['is_blocked']) || !empty($actor['force_password_change']))$reply(false,'Account restricted.');
    if(isset($_POST['lookup_refund_reference'])){
        global $connection_server;
        $lookup_res=bc_admin_wallet_lookup_refund($connection_server,$role,$actor,$_POST);
        if(!headers_sent()){header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store');}
        echo json_encode(array_merge(['status'=>$lookup_res['ok']?'success':'error'],$lookup_res));
        exit;
    }
    if(isset($_POST['send_stepup_code'])){
        if($role==='spadmin' && function_exists('bc_gauth_enrolled') && bc_gauth_enrolled($actor))$reply(false,'Google Authenticator is active on your account; enter your Google Authenticator code instead of Email OTP.');
        try{$p=bc_action_channels($table,$actor);if(!$p['email'])$reply(false,'Email OTP is disabled by your action verification policy.');}catch(Throwable $e){$reply(false,'Security policy unavailable.');}
        $error=bc_stepup_send_email_otp($role==='spadmin'?0:(int)$actor['id'],(string)$actor['email'],(string)$actor['email'],'share_fund','Administrative wallet adjustment');
        $ok_msg=$is_ajax?'SENT':'Verification code sent to your email.';
        $reply($error==='',$error===''?$ok_msg:$error);
    }
    try{
        $request=bc_admin_wallet_request($role,$actor,$_POST);
        global $connection_server;
        $lookup=mysqli_real_escape_string($connection_server,$request['identifier']);$scope=(int)$request['vendor_id'];
        $sql=$request['target']==='vendor'?"SELECT id FROM sas_vendors WHERE email='$lookup' LIMIT 2":"SELECT id FROM sas_users WHERE vendor_id=$scope AND username='$lookup' LIMIT 2";
        $q=mysqli_query($connection_server,$sql);
        if(!$q || mysqli_num_rows($q)!==1)throw new RuntimeException('Recipient not uniquely found in the selected scope.');
        $request['recipient_id']=(int)mysqli_fetch_assoc($q)['id'];

        $nonce=$_POST['wallet_request']??'';
        if(!is_string($nonce) || !isset($_SESSION['admin_wallet_requests'][$nonce]) || !preg_match('/\A[a-f0-9]{32}\z/D',$nonce))throw new RuntimeException('Refresh the form to start a new wallet request.');
        $hash=hash('sha256',json_encode([$role,(int)$actor['id'],$request]));$old=$_SESSION['admin_wallet_requests'][$nonce];
        if($old!=='' && !hash_equals($old,$hash))throw new RuntimeException('This request was already bound to different details. Refresh for a new adjustment.');
        $input=['pin'=>(string)($_POST['pin']??$_POST['security_pin']??''),'otp_code'=>(string)($_POST['otp_code']??''),'totp_code'=>(string)($_POST['otp_code']??''),'factor_method'=>(string)($_POST['factor_method']??'auto')];
        $error=$role==='spadmin'?bc_stepup_spadmin_verify($actor,$input,'share_fund'):bc_stepup_admin_verify($actor,$input,'share_fund');
        if($error!=='')$reply(false,$error);
        $_SESSION['admin_wallet_requests'][$nonce]=$hash;
        global $connection_server;
        $result=bc_admin_wallet_apply($connection_server,$request,'ADM_'.$nonce);
        if($result['ok'] && function_exists('bc_sec_audit'))bc_sec_audit($role==='spadmin'?0:(int)$actor['id'],$role,(string)$actor['email'],'wallet_'.$request['type'],$request['identifier'],$result['message']);
        if($result['ok']){
            $next_nonce=bc_admin_wallet_prepare(true);
            $reply(true,$result['message'],['next_nonce'=>$next_nonce,'reference'=>(string)($result['reference']??'')]);
        }
        $reply(false,$result['message']);
    }catch(Throwable $e){$reply(false,'Unable to complete adjustment: '.(preg_match('/\A[A-Za-z ,.\-]+\z/D',$e->getMessage())?$e->getMessage():'Check the request and database migration.'));}
}
function bc_admin_wallet_prepare($fresh=false) {
    if(!$fresh && !empty($GLOBALS['bc_admin_wallet_prepared_nonce']) && isset($_SESSION['admin_wallet_requests'][$GLOBALS['bc_admin_wallet_prepared_nonce']])){
        return $GLOBALS['bc_admin_wallet_prepared_nonce'];
    }
    $nonce=bin2hex(random_bytes(16));
    if(!isset($_SESSION['admin_wallet_requests']) || !is_array($_SESSION['admin_wallet_requests']))$_SESSION['admin_wallet_requests']=[];
    if(count($_SESSION['admin_wallet_requests'])>=64)array_shift($_SESSION['admin_wallet_requests']);
    $_SESSION['admin_wallet_requests'][$nonce]='';
    $GLOBALS['bc_admin_wallet_prepared_nonce']=$nonce;
    return $nonce;
}
function bc_admin_wallet_fields() {
    $nonce=$GLOBALS['bc_admin_wallet_prepared_nonce']??null;
    unset($GLOBALS['bc_admin_wallet_prepared_nonce']);
    if(!is_string($nonce) || !isset($_SESSION['admin_wallet_requests'][$nonce])){
        $nonce=bc_admin_wallet_prepare(true);
        unset($GLOBALS['bc_admin_wallet_prepared_nonce']);
    }
    $prefill_ref=trim((string)($_GET['ref']??$_GET['original_reference']??''));
    if($prefill_ref!=='' && !preg_match('/\A[A-Za-z0-9_.:-]{1,225}\z/D',$prefill_ref))$prefill_ref='';
    echo '<input type="hidden" name="wallet_request" value="'.$nonce.'"><label class="d-block my-2" data-refund-ref-wrap>Original debit reference (required only for Refund)<input name="original_reference" value="'.htmlspecialchars($prefill_ref,ENT_QUOTES,'UTF-8').'" placeholder="Paste transaction reference to auto-fill amount" class="form-control" maxlength="225" autocomplete="off"><div data-refund-lookup-status role="status" aria-live="polite" class="small fw-semibold mt-1"></div></label><label class="d-block my-2">Verification method<select name="factor_method" class="form-select"><option value="auto">Use my policy default</option><option value="google">Google Authenticator</option><option value="email">Email OTP</option></select></label><p data-wallet-status role="status" aria-live="polite"></p>';
}
