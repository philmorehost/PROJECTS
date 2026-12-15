<?php
// Squad webhook — verifies X-Squad-Signature HMAC SHA512 via SquadProvider, normalizes via WebhookNormalizer
require_once __DIR__.'/../includes/functions.php';
require_once __DIR__.'/../includes/providers/SquadProvider.php';
require_once __DIR__.'/../includes/webhooks/WebhookNormalizer.php';
$raw=file_get_contents('php://input'); $headers=getallheaders()?:[];
$prov=new SquadProvider();
if(!$prov->verifyWebhookSignature($raw,$headers)){ http_response_code(401); echo json_encode(['status'=>false,'message'=>'Invalid Squad signature']); exit; }
$event=$prov->parseWebhookEvent($raw); $norm=WebhookNormalizer::normalize('squad',$raw,$headers);
if(!$norm){ http_response_code(200); echo json_encode(['status'=>true,'message'=>'Ignored — not charge.success']); exit; }
require_once __DIR__.'/webhook-paystack.php'; // reuse same fulfil path (normalizer already uniform)
// delegate to normalizer fulfilment
if(function_exists('payhub_handle_normalized_webhook')) payhub_handle_normalized_webhook($norm);
echo json_encode(['status'=>true,'message'=>'Squad webhook processed']);
