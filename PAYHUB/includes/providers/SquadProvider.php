<?php
require_once __DIR__ . '/AbstractProvider.php';
class SquadProvider extends AbstractProvider {
    public function id(): string { return 'squad'; }
    public function displayName(): string { return 'Squad (GTCO)'; }
    private function secret(bool $isTest): string {
        $v = trim((string)getConfig($isTest ? 'provider_squad_test_secret' : 'provider_squad_live_secret',''));
        if ($v==='') $v = trim((string)getConfig($isTest ? 'squad_test_secret_key' : 'squad_secret_key',''));
        if ($v==='') $v = trim((string)getConfig($isTest ? 'provider_squad_live_secret' : 'provider_squad_live_secret',''));
        return $v;
    }
    private function base(): string { return 'https://api-d.squadco.com'; }
    private function call(string $endpoint, string $method, ?array $payload, bool $isTest): array {
        $secret = $this->secret($isTest);
        if ($secret==='') return ['status'=>false,'message'=>'Squad secret not configured (Admin → Platform Config → Gateway Credentials → Squad)','_http_code'=>0];
        $url = $this->base().'/'.ltrim($endpoint,'/');
        $headers = ["Authorization: Bearer ".$secret, "Content-Type: application/json"];
        return $this->curlJson($url,$method,$headers,$method!=='GET'?$payload:null,'squad');
    }
    public function healthCheck(bool $isTest): array {
        $res = $this->call('banks/list','GET',null,$isTest);
        if (!empty($res['status']) || ($res['_http_code']??0)==200) return ['ok'=>true,'message'=>'ok','raw'=>$res];
        // Fallback: try balance check
        $res2 = $this->call('balance','GET',null,$isTest);
        return ['ok'=>!empty($res2['status'])||($res2['_http_code']??0)==200,'message'=>$res2['message']??$res['message']??'Squad health check','raw'=>$res2];
    }
    public function getBanks(bool $isTest): array {
        $res=$this->call('banks/list','GET',null,$isTest);
        if (!empty($res['data']) || !empty($res['status'])) {
            $banks = $res['data']['banks'] ?? $res['data'] ?? [];
            if (is_array($banks)) return ['status'=>true,'data'=>$banks];
        }
        return ['status'=>false,'message'=>$res['message']??'Squad bank list failed','_http_code'=>$res['_http_code']??0,'raw'=>$res];
    }
    public function initializeTransaction(array $params, bool $isTest): array {
        // Squad uses standard Paystack-compatible flow via Squad checkout — wire as direct pass-through
        // For now mark as provider-handled: PayHub will fallback to active provider's checkout URL
        if (!empty($params['need_api_init'])) {
            $payload=['email'=>$params['email'],'amount'=>(int)round($params['amount']*100),'currency'=>($params['currency']??'NGN'),'reference'=>$params['reference'],'callback_url'=>$params['callback_url']??null];
            $res=$this->call('transaction/initiate','POST',$payload,$isTest);
            if (empty($res['status'])) return ['status'=>false,'message'=>$res['message']??'Squad init failed','_http_code'=>$res['_http_code']??0,'raw'=>$res];
            return ['status'=>true,'reference'=>$params['reference'],'provider_ref'=>$res['data']['transaction_ref']??$params['reference'],'checkout_url'=>$res['data']['checkout_url']??null,'raw'=>$res];
        }
        return ['status'=>true,'reference'=>$params['reference'],'provider_ref'=>$params['reference']];
    }
    public function verifyTransaction(string $ref, bool $isTest): array {
        $res=$this->call('transaction/verify/'.urlencode($ref),'GET',null,$isTest);
        if (empty($res['status']) && ($res['_http_code']??0)!==200) return ['status'=>false,'message'=>$res['message']??'Squad verify failed','_http_code'=>$res['_http_code']??0,'raw'=>$res];
        $d=$res['data']??[];
        $amount = isset($d['amount']) ? ((float)$d['amount']/100) : 0;
        return ['status'=>true,'_http_code'=>200,'data'=>[
            'provider_status'=> ($d['transaction_status']??$d['status']??'')==='success' ? 'success' : 'pending',
            'amount'=>$amount,'paid_at'=>$d['created_at']??null,'channel'=>$d['channel']??'','gateway_fee'=>null,'gateway_amount'=>$amount,'authorization'=>$d['authorization']??[],'currency'=>$d['currency']??'NGN','provider_ref'=>(string)($d['transaction_ref']??$ref)
        ],'raw'=>$res];
    }
    public function ensureVirtualAccount(int $userId, string $email, array $customerData, bool $isTest, string $metadataJson): array {
        $res=$this->call('virtual-account','POST',['customer_identifier'=>$email,'customer_name'=>$customerData['full_name']??'Customer','email'=>$email,'phone'=>$customerData['phone']??'','metadata'=>json_decode($metadataJson,true)??[]],$isTest);
        if (empty($res['status'])) return ['status'=>false,'message'=>$res['message']??'Squad VA failed','_http_code'=>$res['_http_code']??0];
        $d=$res['data']??[];
        return ['status'=>true,'data'=>['account_number'=>$d['account_number']??$d['virtual_account_number']??'','bank_name'=>$d['bank_name']??'','account_name'=>$d['account_name']??''],'raw'=>$res];
    }
    public function resolveAccountNumber(string $acct, string $bankCode, bool $isTest): array {
        $res=$this->call('payout/bank/lookup','POST',['account_number'=>$acct,'bank_code'=>$bankCode],$isTest);
        if (!empty($res['status'])) return ['status'=>true,'data'=>['account_name'=>$res['data']['account_name']??'','account_number'=>$acct,'bank_code'=>$bankCode]];
        return ['status'=>false,'message'=>$res['message']??'Squad resolve failed','_http_code'=>$res['_http_code']??0];
    }
    public function createTransferRecipient(array $bankDetails, bool $isTest): array {
        // Squad creates recipient implicitly on transfer — return synthetic code
        return ['status'=>true,'recipient_code'=>'SQUAD_'.$bankDetails['account_number'].'_'.$bankDetails['bank_code'],'raw'=>['squad_synthetic'=>true]];
    }
    public function initiatePayout(array $params, bool $isTest): array {
        $payload=['amount'=>(int)round($params['amount']*100),'bank_code'=>$params['bank_code']??'','account_number'=>$params['account_number']??'','account_name'=>$params['account_name']??'','currency'=>'NGN','reference'=>$params['reference']??('PHO_'.bin2hex(random_bytes(4))),'narration'=>$params['reason']??'PayHub payout'];
        $res=$this->call('payout','POST',$payload,$isTest);
        if (empty($res['status'])) return ['status'=>false,'message'=>$res['message']??'Squad payout failed','_http_code'=>$res['_http_code']??0,'raw'=>$res];
        return ['status'=>true,'provider_ref'=>$res['data']['transfer_code']??$payload['reference'],'data'=>['transfer_code'=>$res['data']['transfer_code']??$payload['reference'],'status'=>'pending'],'raw'=>$res];
    }
    public function getPayoutStatus(string $ref, bool $isTest): array {
        $res=$this->call('payout/verify/'.urlencode($ref),'GET',null,$isTest);
        if (empty($res['status'])) return ['status'=>false,'message'=>$res['message']??'Squad payout status failed','raw'=>$res];
        return ['status'=>true,'data'=>['status'=>$res['data']['status']??'pending','raw'=>$res]];
    }
    public function getBalance(bool $isTest): array {
        $res=$this->call('balance','GET',null,$isTest);
        if (empty($res['status'])) return ['status'=>false,'message'=>$res['message']??'Squad balance failed'];
        return ['status'=>true,'data'=>['balance'=> (float)($res['data']['balance'] ?? 0),'currency'=>'NGN'],'raw'=>$res];
    }
    public function verifyWebhookSignature(string $rawBody, array $headers): bool {
        // Squad HMAC: X-Squad-Signature header using live secret
        $sig=$headers['x-squad-signature']??$headers['X-Squad-Signature']??$headers['HTTP_X_SQUAD_SIGNATURE']??'';
        if($sig==='') return false;
        $secret=$this->secret(false); if($secret==='') $secret=$this->secret(true); if($secret==='') return false;
        $expected=hash_hmac('sha512',$rawBody,$secret);
        return hash_equals(strtolower($expected),strtolower($sig));
    }
    public function parseWebhookEvent(string $rawBody): ?array { $d=json_decode($rawBody,true); if(!is_array($d)) return null; return ['event'=>$d['event']??$d['type']??'','reference'=>$d['data']['reference']??$d['reference']??'','amount'=>$d['data']['amount']??null]; }
}
