<?php
require_once __DIR__ . '/ProviderInterface.php';
abstract class AbstractProvider implements ProviderInterface {
    protected function getConfig(string $key, $default='') { return function_exists('getConfig') ? getConfig($key,$default) : $default; }
    protected function curlJson(string $url, string $method, array $headers, ?array $payload=null, string $providerId=''): array {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_USERAGENT, 'PayHub-Gateway/1.4');
        if (defined('CURL_IPRESOLVE_V4')) curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
        if ($method==='POST') { curl_setopt($ch, CURLOPT_POST, true); if($payload!==null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload)); }
        elseif ($method!=='GET') { curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method); if($payload!==null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload)); }
        $response = curl_exec($ch);
        $http_code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_err = curl_error($ch);
        curl_close($ch);
        if ($response===false) {
            error_log("[PayHub][{$providerId}] transport failure: ".$curl_err);
            return ['status'=>false, 'message'=>'Gateway connection error: '.($curl_err?:'CURL error'), '_http_code'=>$http_code];
        }
        try {
            $db = Database::connect();
            $scrubReq = $payload ?? [];
            if (is_array($scrubReq)) foreach (['otp','pin','secret_key','authorization','account_number'] as $s) if(isset($scrubReq[$s]) && is_string($scrubReq[$s])) $scrubReq[$s]='[REDACTED]';
            $safeResp = preg_replace('/("authorization_code"\s*:\s*")[^"]+(")/i','$1[REDACTED]$2',(string)$response);
            $safeResp = preg_replace('/(sk_(?:live|test)_[A-Za-z0-9]+|FLWSECK_[A-Za-z0-9\-_]+)/','[REDACTED_KEY]',$safeResp);
            $db->prepare("INSERT INTO api_logs (endpoint, method, payload, response, status_code, provider) VALUES (?,?,?,?,?,?)")
               ->execute([$url,$method,json_encode($scrubReq),$safeResp,$http_code,$providerId]);
        } catch(Throwable $t) {}
        $result = json_decode($response, true);
        if (is_array($result)) $result['_http_code']=$http_code;
        return is_array($result)? $result : ['status'=>false,'message'=>'Invalid gateway response','_http_code'=>$http_code,'raw'=>$response];
    }
    public function estimateFee(float $amount, bool $isInternational, string $channel): float {
        $amount = max(0,$amount);
        $ch = strtolower($channel);
        $id = $this->id();
        $get = function(string $k, $def) use ($id) {
            $perProvider = getConfig("aggregator_{$id}_{$k}", null);
            if ($perProvider !== null && $perProvider !== '') return (float)$perProvider;
            return (float)getConfig("aggregator_{$k}", $def);
        };
        if (!$isInternational && (strpos($ch,'dedicated')!==false || strpos($ch,'virtual')!==false)) {
            $p = max(0,$get('dva_fee_percent','1')); $cap = max(0,$get('dva_fee_cap','300'));
            $fee = $amount*$p/100;
            return $cap>0 ? min($fee,$cap) : $fee;
        }
        if ($isInternational) {
            $p = max(0,$get('international_fee_percent','3.9')); $f = max(0,$get('international_fee_flat','100'));
            return $amount*$p/100 + $f;
        }
        $p = max(0,$get('local_fee_percent','1.5')); $f = $amount < max(0,$get('local_flat_waiver_below','2500')) ? 0 : max(0,$get('local_fee_flat','100')); $cap = max(0,$get('local_fee_cap','2000'));
        $fee = $amount*$p/100 + $f; return $cap>0 ? min($fee,$cap) : $fee;
    }
    public function parseWebhookEvent(string $rawBody): ?array { return null; }
}
