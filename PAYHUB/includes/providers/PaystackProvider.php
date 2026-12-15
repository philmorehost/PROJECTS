<?php
require_once __DIR__ . '/AbstractProvider.php';
class PaystackProvider extends AbstractProvider {
    public function id(): string { return 'paystack'; }
    public function displayName(): string { return 'Paystack'; }
    private function secret(bool $isTest): string {
        $key = $isTest ? 'paystack_test_secret_key' : 'paystack_secret_key';
        $v = trim((string)getConfig("provider_{$this->id()}_".($isTest?'test_':'')."secret", ''));
        if ($v==='') $v = trim((string)getConfig($key,''));
        return $v;
    }
    private function baseUrl(): string { return 'https://api.paystack.co'; }
    public function healthCheck(bool $isTest): array {
        $res = $this->paystackCall('balance','GET',[],$isTest);
        return ['ok'=>!empty($res['status']), 'message'=> $res['message']??'ok', 'latency_ms'=>0, 'raw'=>$res];
    }
    public function getBanks(bool $isTest): array {
        $res = $this->paystackCall('bank?currency=NGN','GET',[],$isTest);
        if (!empty($res['status'])) return ['status'=>true, 'data'=>$res['data']];
        return ['status'=>false, 'message'=>$res['message']??'bank list failed','_http_code'=>$res['_http_code']??0];
    }
    public function initializeTransaction(array $params, bool $isTest): array {
        if (!empty($params['need_api_init'])) {
            $payload = ['email'=>$params['email'],'amount'=>(int)round($params['amount']*100),'reference'=>$params['reference'],'callback_url'=>$params['callback_url']??null];
            $res = $this->paystackCall('transaction/initialize','POST',$payload,$isTest);
            if (empty($res['status'])) return ['status'=>false,'message'=>$res['message']??'init failed','_http_code'=>$res['_http_code']??0,'raw'=>$res];
            return ['status'=>true,'reference'=>$params['reference'],'provider_ref'=>$res['data']['reference']??$params['reference'],'checkout_url'=>$res['data']['authorization_url']??null,'raw'=>$res];
        }
        return ['status'=>true,'reference'=>$params['reference'],'provider_ref'=>$params['reference']];
    }
    public function verifyTransaction(string $payHubReference, bool $isTest): array {
        $res = $this->paystackCall('transaction/verify/'.urlencode($payHubReference),'GET',[],$isTest);
        if (empty($res['status'])) return $res;
        $d = $res['data'] ?? [];
        $gateway_fee = null; $gateway_amount = ($d['amount']??0)/100;
        if (isset($d['fees']) && is_array($d['fees'])) { $gateway_fee = array_sum(array_map(fn($f)=>(float)($f['amount']??0)/100,$d['fees'])); }
        return ['status'=>true,'_http_code'=>$res['_http_code']??200,'data'=>[
            'provider_status'=> isset($d['status']) && $d['status']==='success' ? 'success' : ($d['gateway_response']??'pending'),
            'amount'=>$gateway_amount,
            'paid_at'=>$d['paid_at']??$d['paidAt']??null,
            'channel'=>$d['channel']??'',
            'channel_detail'=>$d['channel_detail']??'',
            'gateway_fee'=>$gateway_fee,
            'gateway_amount'=>$gateway_amount,
            'authorization'=>$d['authorization']??[],
            'currency'=>$d['currency']??'NGN',
            'provider_ref'=> (string)($d['reference']??$payHubReference),
        ],'raw'=>$res,'_http_code'=>$res['_http_code']??200];
    }
    public function ensureVirtualAccount(int $userId, string $email, array $customerData, bool $isTest, string $metadataJson): array {
        if (function_exists('paystack_ensure_virtual_account_legacy')) { return paystack_ensure_virtual_account_legacy($userId,$email,$customerData,$isTest,$metadataJson); }
        return ['status'=>false,'message'=>'Paystack VA via legacy shim — use paystack_call directly','_http_code'=>0];
    }
    public function resolveAccountNumber(string $accountNumber, string $bankCode, bool $isTest): array {
        $res = $this->paystackCall('bank/resolve?account_number='.urlencode($accountNumber).'&bank_code='.urlencode($bankCode),'GET',[],$isTest);
        if (!empty($res['status'])) return ['status'=>true,'data'=>['account_name'=>$res['data']['account_name']??'','account_number'=>$accountNumber,'bank_code'=>$bankCode]];
        return ['status'=>false,'message'=>$res['message']??'resolve failed','_http_code'=>$res['_http_code']??0];
    }
    public function createTransferRecipient(array $bankDetails, bool $isTest): array {
        $res = $this->paystackCall('transferrecipient','POST',['type'=>'nuban','name'=>$bankDetails['name'],'account_number'=>$bankDetails['account_number'],'bank_code'=>$bankDetails['bank_code'],'currency'=>'NGN'],$isTest);
        if (empty($res['status']) || empty($res['data']['recipient_code'])) return ['status'=>false,'message'=>'Failed to create recipient: '.($res['message']??'Unknown'),'_stage'=>'recipient','_http_code'=>(int)($res['_http_code']??0)];
        return ['status'=>true,'recipient_code'=>$res['data']['recipient_code'],'raw'=>$res];
    }
    public function initiatePayout(array $params, bool $isTest): array {
        $payload = ['source'=>'balance','amount'=>(int)round($params['amount']*100),'recipient'=>$params['recipient_code'],'reference'=>$params['reference']??('PHO_'.bin2hex(random_bytes(4))),'reason'=>$params['reason']??$params['narration']??'PayHub payout'];
        $res = $this->paystackCall('transfer','POST',$payload,$isTest);
        if (empty($res['status'])) return ['status'=>false,'message'=>$res['message']??'transfer failed','_http_code'=>$res['_http_code']??0];
        return ['status'=>true,'provider_ref'=>$res['data']['transfer_code']??$payload['reference'],'data'=>['transfer_code'=>$res['data']['transfer_code']??'','status'=>'pending'],'raw'=>$res];
    }
    public function getPayoutStatus(string $providerRef, bool $isTest): array {
        $res = $this->paystackCall('transfer/'.urlencode($providerRef),'GET',[],$isTest);
        if (empty($res['status'])) return ['status'=>false,'message'=>$res['message']??'payout status failed'];
        return ['status'=>true,'data'=>['status'=>$res['data']['status']??'pending','raw'=>$res]];
    }
    public function getBalance(bool $isTest): array {
        $res = $this->paystackCall('balance','GET',[],$isTest);
        if (empty($res['status'])) return ['status'=>false,'message'=>$res['message']??'balance failed'];
        $bal=0; $cur='NGN';
        if (isset($res['data']['currency'])) { $cur=strtoupper($res['data']['currency']); $bal=((float)($res['data']['balance']??0))/100; }
        else foreach(($res['data']??[]) as $b) if(is_array($b) && isset($b['currency']) && strtoupper($b['currency'])==='NGN') { $bal=((float)($b['balance']??0))/100; break; }
        return ['status'=>true,'balance'=>$bal,'currency'=>$cur,'raw'=>$res];
    }
    public function verifyWebhookSignature(string $rawBody, array $headers): bool {
        $sig = $headers['X-Paystack-Signature'] ?? $headers['x-paystack-signature'] ?? $headers['HTTP_X_PAYSTACK_SIGNATURE'] ?? '';
        if ($sig==='') return false;
        $secret = $this->secret(false); if ($secret==='') $secret = $this->secret(true);
        if ($secret==='') return false;
        $expected = hash_hmac('sha512', $rawBody, $secret);
        return hash_equals($expected, $sig);
    }
    public function parseWebhookEvent(string $rawBody): ?array {
        $evt = json_decode($rawBody, true);
        if (!is_array($evt) || !isset($evt['event'])) return null;
        $typeMap = ['charge.success'=>'charge.success','transfer.success'=>'transfer.success','transfer.failed'=>'transfer.failed','refund.processed'=>'refund.processed','dedicatedaccount.assign.success'=>'dedicatedaccount.assign'];
        $type = $evt['event']; $normalizedType = $typeMap[$type] ?? $type;
        $data = $evt['data'] ?? [];
        $ref = $data['reference'] ?? $data['transfer_code'] ?? null;
        return ['provider'=>$this->id(),'type'=>$normalizedType,'provider_ref'=>$data['id']??$data['reference']??'','payHubReference'=>$ref,'amount'=>isset($data['amount'])?(float)$data['amount']/100:null,'data'=>$data,'raw'=>$evt];
    }
    public function paystackCall(string $endpoint, string $method, array $payload, bool $isTest): array {
        $secret = $this->secret($isTest);
        if ($secret==='') {
            $health = function_exists('payhub_secret_health_status') ? payhub_secret_health_status($isTest?'paystack_test_secret_key':'paystack_secret_key') : 'empty';
            $msg = 'Paystack '.($isTest?'test':'live').' secret key is not configured';
            if ($health==='unreadable_ciphertext') $msg='Paystack '.($isTest?'test':'live').' secret key needs to be re-saved in API Manager';
            return ['status'=>false,'message'=>$msg,'_key_status'=>$health,'_http_code'=>0];
        }
        $url = $this->baseUrl().'/'.ltrim($endpoint,'/');
        $headers=["Authorization: Bearer ".$secret,"Accept: application/json"];
        if ($method!=='GET') $headers[]="Content-Type: application/json";
        return $this->curlJson($url,$method,$headers,$method!=='GET'?$payload:null,'paystack');
    }
}
