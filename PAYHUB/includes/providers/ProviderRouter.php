<?php
require_once __DIR__ . '/ProviderFactory.php';

if (!function_exists('gateway_initialize')) {
    function gateway_initialize(array $params, ?bool $isTest = null): array {
        $provider = ProviderFactory::makeActive();
        if ($isTest === null) { $user = getAuthUser(); $isTest = ($user && ($user['role'] ?? '') === 'merchant') ? ($user['is_test_mode'] == 1) : false; }
        return $provider->initializeTransaction($params, (bool)$isTest);
    }
}
if (!function_exists('gateway_verify')) {
    function gateway_verify(string $reference, ?bool $isTest = null): array {
        $provider = ProviderFactory::makeActive();
        if ($isTest === null) { $user = getAuthUser(); $isTest = ($user && ($user['role'] ?? '') === 'merchant') ? ($user['is_test_mode'] == 1) : false; }
        return $provider->verifyTransaction($reference, (bool)$isTest);
    }
}
if (!function_exists('gateway_verify_for_tx')) {
    function gateway_verify_for_tx(array $tx): array {
        $provider = ProviderFactory::makeForTransaction($tx);
        $isTest = (bool)($tx['is_test'] ?? 0);
        return $provider->verifyTransaction($tx['reference'], $isTest);
    }
}
if (!function_exists('gateway_get_banks')) {
    function gateway_get_banks(?bool $isTest = null): array {
        $provider = ProviderFactory::makeActive();
        if ($isTest === null) { $user = getAuthUser(); $isTest = ($user && ($user['role'] ?? '') === 'merchant') ? ($user['is_test_mode'] == 1) : false; }
        return $provider->getBanks((bool)$isTest);
    }
}
if (!function_exists('gateway_resolve_account')) {
    function gateway_resolve_account(string $accountNumber, string $bankCode, ?bool $isTest = null): array {
        $provider = ProviderFactory::makeActive();
        if ($isTest === null) { $user = getAuthUser(); $isTest = ($user && ($user['role'] ?? '') === 'merchant') ? ($user['is_test_mode'] == 1) : false; }
        return $provider->resolveAccountNumber($accountNumber, $bankCode, (bool)$isTest);
    }
}
if (!function_exists('gateway_create_recipient')) {
    function gateway_create_recipient(array $bankDetails, ?bool $isTest = null): array {
        $provider = ProviderFactory::makeActive();
        if ($isTest === null) { $user = getAuthUser(); $isTest = ($user && ($user['role'] ?? '') === 'merchant') ? ($user['is_test_mode'] == 1) : false; }
        return $provider->createTransferRecipient($bankDetails, (bool)$isTest);
    }
}
if (!function_exists('gateway_initiate_payout')) {
    function gateway_initiate_payout(array $params, ?bool $isTest = null): array {
        $provider = ProviderFactory::makeActive();
        if ($isTest === null) { $user = getAuthUser(); $isTest = ($user && ($user['role'] ?? '') === 'merchant') ? ($user['is_test_mode'] == 1) : false; }
        return $provider->initiatePayout($params, (bool)$isTest);
    }
}
if (!function_exists('gateway_get_balance')) {
    function gateway_get_balance(?bool $isTest = null): array {
        $provider = ProviderFactory::makeActive();
        if ($isTest === null) { $user = getAuthUser(); $isTest = ($user && ($user['role'] ?? '') === 'merchant') ? ($user['is_test_mode'] == 1) : false; }
        return $provider->getBalance((bool)$isTest);
    }
}
