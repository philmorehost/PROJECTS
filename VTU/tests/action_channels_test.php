<?php
require __DIR__.'/../DGV7.0-SAAS/func/bc-action-channels.php';
$n=0;function channel_check($v,$m){global $n;if(!$v)throw new RuntimeException($m);$n++;}
foreach([true,false] as $g)foreach([true,false] as $e)foreach([true,false] as $enrolled){
 $p=['google'=>$g,'email'=>$e];$expected=!$g&&!$e?'none':($g&&$enrolled?'google':($e?'email':'invalid'));
 channel_check(bc_action_channel_choice($p,$enrolled)===$expected,'effective default');
 channel_check(bc_action_channel_choice($p,$enrolled,'email')===(!$g&&!$e?'none':($e?'email':'invalid')),'explicit email policy');
 channel_check(bc_action_channel_choice($p,$enrolled,'google')===(!$g&&!$e?'none':($g&&$enrolled?'google':'invalid')),'explicit Google policy');
}
foreach(['bad','{"google":0,"email":true}','{"google":false}','{"google":true,"email":true,"extra":true}'] as $v){$failed=false;try{bc_action_channel_decode($v);}catch(Throwable $e){$failed=true;}channel_check($failed,'invalid policy fails closed');}
foreach(['SAAS','NON-SAAS'] as $ed){$root=__DIR__.'/../DGV7.0-'.$ed;
 foreach(['func/bc-admin-wallet-adjustment.php','func/bc-action-channels.php','func/bc-action-policy-settings.php','asset/bc-admin-wallet.js','bc-admin/ShareFund.php','jsfile/bc-custom-vendor.js','select-user.php','func/bc-plate-admin.php'] as $file)channel_check(file_get_contents($root.'/'.$file)===file_get_contents(__DIR__.'/../DGV7.0-SAAS/'.$file),'edition parity');
 $wallet=file_get_contents($root.'/bc-admin/ShareFund.php');channel_check(strpos($wallet,'bc_admin_wallet_handle(')!==false && strpos($wallet,'chargeOtherUser(')===false,'explicit wallet controller');
 channel_check(strpos($wallet,'bc_admin_wallet_prepare()')!==false && strpos($wallet,'keep_session')!==false && strpos($wallet,'pointer-events: none')===false,"$ed ShareFund keeps session open for wallet nonce and keeps submit button clickable");
 channel_check(strpos($wallet,'data-security-status')!==false && strpos($wallet,'</section>')!==false && strpos($wallet,'bc-admin-wallet.js?v=')!==false && strpos($wallet,'.input-group>.btn')!==false,"$ed ShareFund renders inline OTP status, closed section, flex-safe OTP button, and cache-busted handler");
 $adj=file_get_contents($root.'/func/bc-admin-wallet-adjustment.php');
 channel_check(strpos($adj,'HTTP_X_REQUESTED_WITH')!==false && strpos($adj,'product_purchase_response')!==false && strpos($adj,'303')!==false,"$ed bc-admin-wallet-adjustment uses PRG flash fallback for non-AJAX submits");
 $sel=file_get_contents($root.'/select-user.php');channel_check(strpos($sel,'isset($_SESSION["user_session"])')!==false && strpos($sel,'header("Content-Type: application/json')!==false,"$ed select-user emits clean JSON without undefined session warning");
 $plate=file_get_contents($root.'/func/bc-plate-admin.php');channel_check(strpos($plate,"empty(\$opts['keep_session'])")!==false && strpos($plate,"'ShareFund.php': 1")!==false,"$ed bc-plate-admin honors keep_session and excludes ShareFund.php from stale SPA cache");
 $js=file_get_contents($root.'/asset/bc-admin-wallet.js');channel_check(strpos($js,"?'SENT':label")!==false && strpos($js,'location.reload')===false && strpos($js,'alert(')===false,'inline SENT no reload/alert');
}
$sp_wallet=file_get_contents(__DIR__.'/../DGV7.0-SAAS/bc-spadmin/ShareFund.php');
channel_check(strpos($sp_wallet,'bc_admin_wallet_prepare()')!==false && strpos($sp_wallet,'keep_session')!==false && strpos($sp_wallet,'data-security-status')!==false && strpos($sp_wallet,'bc-admin-wallet.js?v=')!==false,'SAAS spadmin ShareFund keeps session open, inline OTP status, and cache-busted handler');
echo "$n action channel/source checks passed\n";
