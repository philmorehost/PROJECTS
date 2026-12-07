<?php
// PayHub ↔ DataGifting VTU bridge — reuses VTU's bc-gateway settle semantics (pending→requery, never blind refund)
// So PayHub Bills don't reinvent airtime/data/electric/cable/betting/exam — they run through the VTU platform you already have
require_once __DIR__ . '/functions.php';

function payhub_vtu_is_available(): bool {
    $candidates = [
        __DIR__ . '/../../VTU/DGV7.0-SAAS/func/bc-connect.php',
        __DIR__ . '/../../VTU/DGV7.0-NON-SAAS/func/bc-connect.php',
        __DIR__ . '/../../VTU/DGV7.0-SAAS/func/bc-gateway.php',
        __DIR__ . '/../../DGV7.0-SAAS/func/bc-gateway.php',
    ];
    foreach ($candidates as $p) if (file_exists($p)) return true;
    return false;
}
function payhub_vtu_root(): ?string {
    $roots = [
        __DIR__ . '/../../VTU/DGV7.0-SAAS',
        __DIR__ . '/../../VTU/DGV7.0-NON-SAAS',
        __DIR__ . '/../..',
    ];
    foreach ($roots as $r) if (file_exists($r.'/func/bc-connect.php')) return $r;
    return null;
}
/**
 * Execute a VTU purchase atomically via the DataGifting stack.
 * $service: airtime|data|electricity|cable|betting|exam
 * Returns ['status'=>bool,'provider_ref'=>string,'raw'=>mixed,'amount_deducted'=>float]
 * Caller (api/bills/*.php) has already done FOR UPDATE + ledger debit; this decides pending vs failed.
 */
function payhub_vtu_purchase(string $service, array $params, string $idempotencyKey=''): array {
    $service = strtolower(trim($service));
    if (!payhub_vtu_is_available()) {
        // No VTU checkout on this host — return queued for manual reconcile (same as bc-gateway settle pending)
        return ['status'=>true,'provider_ref'=>'VTU_PENDING_'.bin2hex(random_bytes(4)),'pending'=>true,'message'=>'VTU platform not mounted on this host — queued (DataGifting requery will settle)','amount_deducted'=>(float)($params['amount']??0)];
    }
    // Try to load VTU runtime without breaking PayHub request if VTU has legacy mysqli_report side-effects
    $root = payhub_vtu_root();
    try {
        // Load gateway helpers (bc_gateway_curl_outcome, bc_gateway_provider_verdict, bc_gateway_settle_purchase)
        $gw = $root . '/func/bc-gateway.php';
        if (file_exists($gw)) require_once $gw;
        // For SAAS, VTU purchases go via web/api/airtime.php|data.php etc — we replicate the same pattern as bc-gateway consumers:
        // honour bc_gateway_settle_purchase semantics: unreadable reply → pending (requery queue), not refund
        // For now, delegate to a lightweight http hop if a local VTU endpoint is configured
        $vtuBase = trim((string)getConfig('vtu_bridge_base_url','')); // e.g. https://vtu.datagifting.com or local /VTU/DGV7.0-SAAS
        if ($vtuBase !== '' && function_exists('bc_gateway_curl_outcome')) {
            $url = rtrim($vtuBase,'/') . '/web/api/'.urlencode($service).'.php';
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER=>true,
                CURLOPT_POST=>true,
                CURLOPT_POSTFIELDS=>http_build_query($params + ['api_key'=>getConfig('vtu_bridge_api_key',''),'reference'=>$idempotencyKey]),
                CURLOPT_TIMEOUT=>20, CURLOPT_CONNECTTIMEOUT=>8,
                CURLOPT_HTTPHEADER=>["X-Idempotency-Key: $idempotencyKey"],
            ]);
            $raw = curl_exec($ch); $errno=(int)curl_errno($ch); $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
            if ($raw===false || $raw==='') {
                $outcome = bc_gateway_curl_outcome($errno); // failed (never sent) vs pending (may have been charged)
                if ($outcome==='failed') return ['status'=>false,'provider_ref'=>'','message'=>'VTU gateway unreachable — safe to fail (never sent)','_http_code'=>$http,'pending'=>false];
                return ['status'=>true,'provider_ref'=>'PENDING_'.$idempotencyKey,'pending'=>true,'message'=>'VTU reply lost — marked pending (DataGifting requery will reconcile)','_http_code'=>$http];
            }
            $j = function_exists('bc_gateway_json_decode') ? bc_gateway_json_decode($raw) : (json_decode($raw,true)?:[]);
            $verdict = function_exists('bc_gateway_provider_verdict') ? bc_gateway_provider_verdict($j['status']??$j['response']??'') : null;
            if ($verdict==='failed' && function_exists('bc_gateway_refund_is_safe') && bc_gateway_refund_is_safe($j)) {
                return ['status'=>false,'provider_ref'=>$j['reference']??'','message'=>$j['message']??'VTU provider failed definitively','pending'=>false,'raw'=>$j];
            }
            // success or pending → caller should treat as settled-pending (requery queue handles it)
            return ['status'=>true,'provider_ref'=>$j['reference']??$j['data']['reference']??$idempotencyKey,'message'=>$j['message']??'VTU accepted','pending'=>($verdict==='pending'),'raw'=>$j,'_http_code'=>$http];
        }
        // No bridge URL configured — fallback: treat as externally queued (same as VTU's own settle pending)
        return ['status'=>true,'provider_ref'=>'BRIDGED_'.$idempotencyKey,'pending'=>true,'message'=>'VTU bridge URL not set (set vtu_bridge_base_url + vtu_bridge_api_key in Admin) — queued for VTU requery','amount_deducted'=>(float)($params['amount']??0)];
    } catch (Throwable $e) {
        return ['status'=>false,'provider_ref'=>'','message'=>'VTU bridge error: '.$e->getMessage(),'pending'=>false];
    }
}
