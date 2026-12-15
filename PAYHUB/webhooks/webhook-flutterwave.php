<?php
require_once __DIR__ . '/WebhookNormalizer.php';
require_once __DIR__ . '/../includes/providers/ProviderFactory.php';
$rawBody = file_get_contents('php://input');
$headers = getallheaders() ?: [];
try {
    $provider = ProviderFactory::make('flutterwave');
    if (!$provider->verifyWebhookSignature($rawBody, $headers)) { http_response_code(401); echo json_encode(['status'=>false,'message'=>'invalid flutterwave signature']); exit; }
    $evt = $provider->parseWebhookEvent($rawBody);
    if (!$evt) { http_response_code(200); echo json_encode(['status'=>true,'message'=>'event ignored']); exit; }
    $res = payhub_process_normalized_event($evt);
    http_response_code(200); echo json_encode(['status'=>true,'processed'=>$res]);
} catch(Throwable $e) { error_log('[PayHub Flutterwave webhook] '.$e->getMessage()); http_response_code(200); echo json_encode(['status'=>true,'message'=>'logged']); }
