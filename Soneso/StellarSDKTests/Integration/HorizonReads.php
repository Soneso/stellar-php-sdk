<?php declare(strict_types=1);

namespace Soneso\StellarSDKTests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Soneso\StellarSDK\Asset;
use Soneso\StellarSDK\Constants\NetworkConstants;
use Soneso\StellarSDK\Responses\Account\AccountBalanceResponse;
use Soneso\StellarSDK\StellarSDK;
use Soneso\StellarSDK\Util\StellarAmount;

trait HorizonReads
{
    /** Ledger of the latest transaction that Horizon returned to this test. */
    private int $transactionLedger = 0;

    /**
     * Creates an SDK that repeats a read when Horizon answers it from before the latest transaction.
     *
     * Horizon answers from several replicas, and one can lag behind the replica that returned the
     * transaction. The state endpoints name the ledger of their answer in the Latest-Ledger header,
     * also in a 404. The history endpoints do not: a transaction they do not have yet is a 404, but a
     * list without the latest transaction carries no sign of it and is not repeated.
     *
     * @param string $url Horizon URL
     * @return StellarSDK Instance of its own, because the network singletons are shared by all tests of a process
     */
    private function sdkRepeatingStaleReads(string $url): StellarSDK
    {
        $maxRepeats = 5;
        $handler = HandlerStack::create();
        $handler->push(Middleware::retry(
            fn(int $repeats, RequestInterface $request, ?ResponseInterface $response): bool =>
                $repeats < $maxRepeats && $request->getMethod() === 'GET'
                && $response !== null && $this->isStale($response),
        ));
        $handler->push(Middleware::mapResponse(function (ResponseInterface $response): ResponseInterface {
            $body = json_decode((string) $response->getBody(), true);
            // Of all Horizon resources, only a transaction has this field.
            $this->transactionLedger = max($this->transactionLedger, $body['ledger'] ?? 0);
            return $response;
        }));
        $sdk = new StellarSDK($url);
        $sdk->setHttpClient(new Client(['base_uri' => $url, 'handler' => $handler]));
        return $sdk;
    }

    private function isStale(ResponseInterface $response): bool
    {
        return $response->hasHeader('Latest-Ledger')
            ? (int) $response->getHeaderLine('Latest-Ledger') < $this->transactionLedger
            : $response->getStatusCode() === NetworkConstants::HTTP_NOT_FOUND;
    }

    private function findBalance(string $accountId, Asset $asset): ?AccountBalanceResponse
    {
        foreach ($this->sdk->requestAccount($accountId)->getBalances() as $balance) {
            $held = $balance->getAssetType() === Asset::TYPE_NATIVE
                ? Asset::TYPE_NATIVE
                : $balance->getAssetCode() . ':' . $balance->getAssetIssuer();
            if ($held === Asset::canonicalForm($asset)) {
                return $balance;
            }
        }
        return null;
    }

    private function balance(string $accountId, Asset $asset): AccountBalanceResponse
    {
        $balance = $this->findBalance($accountId, $asset);
        $this->assertNotNull($balance, "$accountId holds no " . Asset::canonicalForm($asset));
        return $balance;
    }

    private function nativeStroops(string $accountId): int
    {
        return self::stroops($this->balance($accountId, Asset::native())->getBalance());
    }

    private static function stroops(string $amount): int
    {
        return (int) StellarAmount::fromString($amount)->getStroopsAsString();
    }
}
