<?php
require_once __DIR__ . '/PaystackProvider.php';
require_once __DIR__ . '/MonnifyProvider.php';
require_once __DIR__ . '/FlutterwaveProvider.php';
require_once __DIR__ . '/SquadProvider.php';
class ProviderFactory {
    public static function make(string $id): ProviderInterface {
        switch(strtolower($id)) {
            case 'monnify': return new MonnifyProvider();
            case 'flutterwave': case 'flw': return new FlutterwaveProvider();
            case 'squad': return new SquadProvider();
            case 'paystack': default: return new PaystackProvider();
        }
    }
    public static function makeActive(): ProviderInterface {
        $id = trim((string)getConfig('active_provider','paystack'));
        if ($id==='') $id='paystack';
        $allowed=['paystack','monnify','flutterwave','squad'];
        if (!in_array(strtolower($id),$allowed,true)) $id='paystack';
        return self::make($id);
    }
    public static function makeForTransaction(array $tx): ProviderInterface {
        $id = $tx['gateway_provider'] ?? (string)getConfig('active_provider','paystack');
        if ($id===''||$id===null) $id='paystack';
        return self::make($id);
    }
    public static function all(): array { return [new PaystackProvider(), new MonnifyProvider(), new FlutterwaveProvider(), new SquadProvider()]; }
}
