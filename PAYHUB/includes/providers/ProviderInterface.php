<?php
interface ProviderInterface {
    public function id(): string;
    public function displayName(): string;
    public function healthCheck(bool $isTest): array;
    public function getBanks(bool $isTest): array;
    public function initializeTransaction(array $params, bool $isTest): array;
    public function verifyTransaction(string $payHubReference, bool $isTest): array;
    public function ensureVirtualAccount(int $userId, string $email, array $customerData, bool $isTest, string $metadataJson): array;
    public function resolveAccountNumber(string $accountNumber, string $bankCode, bool $isTest): array;
    public function createTransferRecipient(array $bankDetails, bool $isTest): array;
    public function initiatePayout(array $params, bool $isTest): array;
    public function getPayoutStatus(string $providerRef, bool $isTest): array;
    public function getBalance(bool $isTest): array;
    public function verifyWebhookSignature(string $rawBody, array $headers): bool;
    public function parseWebhookEvent(string $rawBody): ?array;
    public function estimateFee(float $amount, bool $isInternational, string $channel): float;
}
