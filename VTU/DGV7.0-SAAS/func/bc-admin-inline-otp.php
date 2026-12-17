<?php
/** Authenticated admin-only, purpose-bound email dispatch; never processes action fields. */
function bc_admin_inline_otp_dispatch($actor,$super,$context) {
    if(!isset($_POST['sec33_send_code']))return;
    bc_validate_csrf();
    $error='Verification unavailable.';
    try {
        $channels=bc_action_channels($super?'sas_super_admin':'sas_vendors',$actor);
        if(!is_array($actor)||empty($actor['id'])||(int)($actor['status']??0)!==1||!empty($actor['is_blocked'])||!empty($actor['force_password_change']))$error='Account restricted.';
        elseif($super && function_exists('bc_gauth_enrolled') && bc_gauth_enrolled($actor))$error='Google Authenticator is active on your account; enter your Google Authenticator code instead of Email OTP.';
        elseif(!$channels['email'])$error='Email action verification is disabled.';
        else $error=bc_stepup_send_email_otp($super?0:(int)$actor['id'],(string)$actor['email'],(string)$actor['email'],$context,'Administrative action confirmation');
    }catch(Throwable $e){$error='Verification unavailable.';}
    $xhr=strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH']??''))==='xmlhttprequest';
    $accept=strtolower((string)($_SERVER['HTTP_ACCEPT']??''));
    $wants_json=$xhr||strpos($accept,'application/json')!==false||strpos($accept,'text/html')===false;
    if($wants_json){
        header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store');
        echo json_encode(['status'=>$error===''?'success':'error','message'=>$error===''?'OTP SENT':$error]);exit;
    }
    $msg=$error===''?'Verification code sent to your email.':'Error: '.$error;
    $_SESSION['page_alert']=$msg;
    $_SESSION['product_purchase_response']=$msg;
    $_SESSION['product_purchase_status']=$error===''?'success':'error';
    $target=(string)($_SERVER['REQUEST_URI']??'');
    if($target===''||preg_match('/[\r\n]/',$target))$target=$_SERVER['PHP_SELF']??'/';
    header('Location: '.$target,true,303);exit;
}
