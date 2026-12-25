<?php declare(strict_types=1);

namespace Soneso\StellarSDKTests\Integration;

use Soneso\StellarSDK\AbstractOperation;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\TransactionBuilder;
use Soneso\StellarSDKTests\TestUtils;

trait StreamTestAccounts
{
    private function fundedStreamAccount(): KeyPair
    {
        $key = KeyPair::random();
        TestUtils::fundTestAccountAndAwaitVisibility(
            $key->getAccountId(),
            horizon: $this->sdk,
            useFuturenet: $this->testOn !== 'testnet',
        );
        return $key;
    }

    private function submitStreamOperations(KeyPair $key, AbstractOperation ...$operations): string
    {
        $account = $this->sdk->requestAccount($key->getAccountId());
        $transaction = (new TransactionBuilder($account))->addOperations($operations)->build();
        $transaction->sign($key, $this->network);
        $response = $this->sdk->submitTransaction($transaction);
        $this->assertTrue($response->isSuccessful());
        return $response->getHash();
    }
}
