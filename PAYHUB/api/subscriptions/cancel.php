<?php
require_once '../../includes/functions.php';
cors_headers();
$auth=authenticate_request();
if(!$auth['status']) json_response(['status'=>false,'message'=>$auth['message']],401);
if(function_exists('ensure_provider_schema')) ensure_provider_schema();
$db=Database::connect();
$body=json_decode(file_get_contents('php://input'), true) ?? [];
$subId=(int)($body['id'] ?? $body['subscription_id'] ?? 0);
$action=sanitize($body['action'] ?? 'cancel');
if($subId<=0) json_response(['status'=>false,'message'=>'subscription id required'],400);
$map=['cancel'=>'cancelled','pause'=>'paused','resume'=>'active'];
$status=$map[$action] ?? 'cancelled';
$db->prepare("UPDATE subscriptions SET status=? WHERE id=? AND user_id=?")->execute([$status,$subId,(int)$auth['user_id']]);
if($db->query("SELECT ROW_COUNT()")->fetchColumn()==0) json_response(['status'=>false,'message'=>'Not found or not yours'],404);
json_response(['status'=>true,'message'=>"Subscription {$action}",'data'=>['id'=>$subId,'status'=>$status]]);
