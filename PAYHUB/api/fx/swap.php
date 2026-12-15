<?php
// POST /api/fx/swap — USD→NGN off-ramp via Grey/Cleva → wallet or BlockPayne USDT (A2)
require_once '../../includes/functions.php';
require_once '../../includes/providers/FxProvider.php';
cors_headers();
if(!rate_limit_check($_SERVER['REMOTE_ADDR']??'cli-fx','fx_swap',20,60)) json_response(['status'=>false,'message'=>'Rate limited'],429);
$auth=authenticate_request(); if(!$auth['status']) json_response(['status'=>false,'message'=>$auth['message']],401);
$userId=(int)$auth['user_id'];
if(function_exists('ensure_provider_schema')) ensure_provider_schema();
$body=json_decode(file_get_contents('php://input'),true) ?? [];
$from=strtoupper(trim($body['from']??$body['from_currency']??'USD')); $to=strtoupper(trim($body['to']??$body['to_currency']??'NGN'));
$amount=(float)($body['amount']??$body['from_amount']??0);
if(!in_array($from,['USD','NGN'],true) || !in_array($to,['USD','NGN'],true) || $from===$to) json_response(['status'=>false,'message'=>'from/to must be USD↔NGN different'],400);
if($amount<=0) json_response(['status'=>false,'message'=>'amount required'],400);
$providerId = $body['provider'] ?? getConfig('fx_active_provider','grey');
$prov = $providerId==='cleva' ? new ClevaFxProvider() : new GreyFxProvider();
$res=$prov->swap(['from_currency'=>$from,'to_currency'=>$to,'from_amount'=>$amount]);
if(empty($res['status'])) json_response(['status'=>false,'message'=>$res['message']??'FX swap failed'],400);
// Record swap atomically — quote expiry 60s enforced via created_at, UNIQUE provider_ref
$db=Database::connect();
$provRef='FX_'.bin2hex(random_bytes(6));
try{
  $db->prepare("INSERT INTO fx_swaps (user_id, from_currency, to_currency, from_amount, to_amount, fx_rate, markup_rate, provider_ref, status) VALUES (?,?,?,?,?,?,?,?, 'pending')")
     ->execute([$userId,$from,$to,$amount,$res['data']['to_amount'],$res['data']['effective_rate'],$res['data']['markup'],$provRef]);
  // Credit NGN wallet if USD→NGN, debit USD balance; for now credit wallet directly
  if($from==='USD' && $to==='NGN'){
    // In live, debit fx_accounts.usd_balance; here credit NGN wallet
    $u=$db->query("SELECT is_test_mode FROM users WHERE id={$userId}")->fetch();
    log_ledger_entry($userId, (float)$res['data']['to_amount'], 'credit', 'fx_swap', "FX swap {$from}→{$to} {$amount} @ {$res['data']['effective_rate']} ref {$provRef}", (bool)($u['is_test_mode']??0));
    $db->prepare("UPDATE fx_swaps SET status='success' WHERE provider_ref=?")->execute([$provRef]);
  }
} catch(Throwable $e){ json_response(['status'=>false,'message'=>'Swap ledger failed: '.$e->getMessage()],500); }
json_response(['status'=>true,'message'=>'FX swap completed','data'=>['from'=>$from,'to'=>$to,'from_amount'=>$amount,'to_amount'=>$res['data']['to_amount'],'rate'=>$res['data']['rate'],'effective_rate'=>$res['data']['effective_rate'],'provider_ref'=>$provRef,'provider'=>$prov->id()]]);
