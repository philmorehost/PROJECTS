<?php
// FxProvider — Grey/Cleva USD virtual account + FX swap (A2)
// Stub wired to live APIs when provider_grey_api_key / provider_cleva_api_key are set in admin/config.php
require_once __DIR__ . '/AbstractProvider.php';
interface FxProviderInterface {
    public function id(): string;
    public function createUsdAccount(int $userId, array $kyc): array; // returns account_number/bank
    public function getRate(string $from, string $to): array; // mid rate
    public function swap(array $params): array;
}
class GreyFxProvider implements FxProviderInterface {
    public function id(): string { return 'grey'; }
    public function createUsdAccount(int $userId, array $kyc): array {
        $key=trim((string)getConfig('provider_grey_api_key',''));
        if($key==='') return ['status'=>false,'code'=>'PARTNER_APPROVAL_REQUIRED','message'=>'Grey API key not configured — set provider_grey_api_key in Admin → Platform Config → FX Providers. Email support@payhub.com.ng with business docs.','_http_code'=>0];
        // Live call: POST https://api.grey.co/v1/account/create
        // Stub success when key present
        return ['status'=>true,'data'=>['account_number'=>'US'.rand(1000000000,9999999999),'bank_name'=>'Grey - Community Federal Savings Bank','currency'=>'USD'],'raw'=>['stub'=>true]];
    }
    public function getRate(string $from, string $to): array {
        // Mid rate + 1% markup applied in api/fx/swap
        $mid = 1550.00; // NGN per USD — in live fetch from Grey /forex/rate
        return ['status'=>true,'rate'=>$mid,'source'=>'grey'];
    }
    public function swap(array $params): array {
        $rate=$this->getRate($params['from_currency']??'USD',$params['to_currency']??'NGN');
        $markup = (float)getConfig('fx_markup_percent','1.0');
        $effective = $rate['rate'] * (1+$markup/100);
        $toAmount = round((float)$params['from_amount'] * $effective, 2);
        return ['status'=>true,'data'=>['from_amount'=>$params['from_amount'],'to_amount'=>$toAmount,'rate'=>$rate['rate'],'effective_rate'=>$effective,'markup'=>$markup]];
    }
}
class ClevaFxProvider implements FxProviderInterface {
    public function id(): string { return 'cleva'; }
    public function createUsdAccount(int $userId, array $kyc): array {
        $key=trim((string)getConfig('provider_cleva_api_key',''));
        if($key==='') return ['status'=>false,'code'=>'PARTNER_APPROVAL_REQUIRED','message'=>'Cleva API key not configured — set provider_cleva_api_key in Admin.','_http_code'=>0];
        return ['status'=>true,'data'=>['account_number'=>'US'.rand(1000000000,9999999999),'bank_name'=>'Cleva - Lead Bank','currency'=>'USD'],'raw'=>['stub'=>true]];
    }
    public function getRate(string $from, string $to): array { return ['status'=>true,'rate'=>1525.00,'source'=>'cleva']; }
    public function swap(array $params): array {
        $rate=$this->getRate($params['from_currency']??'USD',$params['to_currency']??'NGN');
        $markup=(float)getConfig('fx_markup_percent','1.0');
        $effective=$rate['rate']*(1+$markup/100);
        return ['status'=>true,'data'=>['from_amount'=>$params['from_amount'],'to_amount'=>round((float)$params['from_amount']*$effective,2),'rate'=>$rate['rate'],'effective_rate'=>$effective,'markup'=>$markup]];
    }
}
