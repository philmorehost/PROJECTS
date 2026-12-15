<?php
/** Closed route catalogue shared by native service entry points. Never accept URLs. */
function bc_mobile_catalogue() {
    return array(
        'airtime'=>array('VTU','Airtime','Airtime.php','airtime'),
        'intl_airtime'=>array('VTU','Global Airtime','GlobalAirtime.php','intl_airtime'),
        'data'=>array('VTU','Data bundles','Data.php','data'),
        'cable'=>array('VTU','Cable TV','Cable.php','cable'),
        'electric'=>array('VTU','Electricity','Electric.php','electric'),
        'exam'=>array('VTU','Exam PINs','Exam.php','exam'),
        'betting'=>array('VTU','Betting','Betting.php','betting'),
        'sms'=>array('VTU','Bulk SMS','BulkSMS.php','bulk_sms'),
        'print'=>array('VTU','Print cards','PrintHub.php','data_card'),
        'nin'=>array('Identity','NIN card','NINCard.php','nin_card'),
        'bvn'=>array('Identity','BVN verification','BVNVerification.php','bvn_verify'),
        'crypto'=>array('Cards & Crypto','Crypto','CryptoHub.php','crypto_hub'),
        'cards'=>array('Cards','Virtual card','VirtualCard.php','virtual_card'),
        'giftcards'=>array('Cards','Gift cards','GiftCard.php','gift_card'),
        'local'=>array('Send','Send locally','SendFund.php','withdraw'),
        'finpay'=>array('Send','FinPay Multi-Currency','FinPay.php','finpay'),
        'international'=>array('Send','Send Money Abroad','IntlTransfer.php','intl_transfer'),
        'share'=>array('Send','Send to a user','ShareFund.php','share_fund'),
        'invoice'=>array('Wallet','Receive by invoice','Receive.php','receive_payment'),
        'fx'=>array('Wallet','Live currency converter','LiveRates.php','live_rates'),
        'fund'=>array('Wallet','Add funds','Fund.php',array('wallet_funding_card','virtual_bank_display','manual_funding')),
        'accounts'=>array('Wallet','Virtual accounts','VirtualBanks.php','virtual_bank_display'),
        'esim'=>array('Global','eSIM','ESIM.php','esim'),
        'tuition'=>array('Global','Pay Tuition Worldwide','Tuition.php','tuition'),
        'pos'=>array('Global','Request POS Device','POSRequest.php','pos_request'),
        'kyc'=>array('Account','Identity verification','KYCVerification.php','kyc_verification'),
        'referral'=>array('Rewards','Referral growth','Referral.php','referral'),
        'coins'=>array('Rewards','Convert coins','CoinConversion.php','vtu_coins'),
        'points'=>array('Rewards','Points history','PointsHistory.php','vtu_coins'),
        'pin'=>array('Account','Security PIN','SecurityPIN.php',''),
        'settings'=>array('Account','Account settings','AccountSettings.php',''),
        'history'=>array('Account','Transaction history','Transactions.php',''),
        'assistant'=>array('Support','Support','Hub.php?g=settings-help','support_chat')
    );
}
function bc_mobile_destination($slug, $vid) {
    $row = bc_mobile_catalogue()[$slug] ?? null;
    if (!$row) return null;
    $target_file = explode('?', (string)$row[2], 2)[0];
    if ($target_file === '' || !is_file(__DIR__ . '/../web/' . $target_file)) return null;
    $vid_i = (int)$vid;
    if ($slug === 'finpay') {
        if (!isServiceEnabled('finpay', $vid_i) || (!isServiceEnabled('intl_transfer', $vid_i) && !isServiceEnabled('virtual_bank_display', $vid_i))) {
            return null;
        }
    } elseif (is_array($row[3])) {
        $any = false;
        foreach ($row[3] as $k) {
            if (isServiceEnabled($k, $vid_i)) { $any = true; break; }
        }
        if (!$any) return null;
    } elseif ($row[3] !== '' && !isServiceEnabled($row[3], $vid_i)) {
        return null;
    }
    return '/web/' . $row[2];
}
