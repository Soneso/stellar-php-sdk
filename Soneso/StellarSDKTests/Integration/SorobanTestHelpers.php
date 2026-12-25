<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Integration;

use Exception;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Contract\DeployRequest;
use Soneso\StellarSDK\Soroban\Contract\InstallRequest;
use Soneso\StellarSDK\Soroban\Contract\SorobanClient;
use Soneso\StellarSDK\Soroban\Responses\GetTransactionResponse;
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\Xdr\XdrContractDataDurability;
use Soneso\StellarSDK\Xdr\XdrLedgerKey;
use Soneso\StellarSDK\Xdr\XdrSCVal;

trait SorobanTestHelpers
{
    /**
     * Installs a test contract on testnet, deploys an instance of it and waits until the RPC serves it.
     *
     * @param string $wasmFile File name in StellarSDKTests/wasm
     * @param KeyPair $source Funded account that signs and pays for both transactions
     * @param array<XdrSCVal> $constructorArgs Arguments of the contract's `__constructor`
     * @return SorobanClient Client of the new instance with $source as source account
     * @throws Exception When the installation or the deployment fails
     * @throws GuzzleException On transport failure
     */
    private static function deployContract(string $wasmFile, KeyPair $source, array $constructorArgs = []): SorobanClient
    {
        $wasmPath = __DIR__ . '/../wasm/' . $wasmFile;
        self::assertFileExists($wasmPath);
        $rpcUrl = 'https://soroban-testnet.stellar.org';
        $network = Network::testnet();
        $server = new SorobanServer($rpcUrl);

        $wasmHash = SorobanClient::install(new InstallRequest(
            wasmBytes: file_get_contents($wasmPath),
            rpcUrl: $rpcUrl,
            network: $network,
            sourceAccountKeyPair: $source,
        ));
        self::awaitLedgerEntry($server, XdrLedgerKey::forContractCode(hex2bin($wasmHash)));

        $client = SorobanClient::deploy(new DeployRequest(
            rpcUrl: $rpcUrl,
            network: $network,
            sourceAccountKeyPair: $source,
            wasmHash: $wasmHash,
            constructorArgs: $constructorArgs,
        ));
        self::awaitLedgerEntry($server, XdrLedgerKey::forContractData(
            Address::fromContractId($client->getContractId())->toXdr(),
            XdrSCVal::forLedgerKeyContractInstance(),
            XdrContractDataDurability::PERSISTENT(),
        ));
        return $client;
    }

    private function ledgerOf(GetTransactionResponse $response): int
    {
        $ledger = $response->getLedger();
        $this->assertNotNull($ledger);
        return $ledger;
    }

    /**
     * Waits until the RPC serves the ledger that last wrote the given entry. This is for SDK calls
     * that send a transaction without returning its ledger.
     */
    private static function awaitLedgerEntry(SorobanServer $server, XdrLedgerKey $key, int $timeoutSeconds = 60): void
    {
        $base64Key = $key->toBase64Xdr();
        $start = microtime(true);
        while (true) {
            $entry = $server->getLedgerEntries([$base64Key])->entries[0] ?? null;
            if ($entry !== null) {
                self::awaitRpcLedger($server, $entry->lastModifiedLedgerSeq);
                return;
            }
            if (microtime(true) - $start >= $timeoutSeconds) {
                throw new RuntimeException("The RPC did not serve ledger entry {$base64Key} within {$timeoutSeconds} s");
            }
            sleep(1);
        }
    }

    /**
     * Waits until the RPC serves the given ledger in consecutive rounds, so that the next read
     * or account lookup sees the state a transaction of that ledger wrote.
     */
    private static function awaitRpcLedger(SorobanServer $server, int $ledger, int $timeoutSeconds = 60): void
    {
        $streak = 0;
        $start = microtime(true);
        while (true) {
            $latest = $server->getLatestLedger()->sequence;
            $streak = ($latest !== null && $latest >= $ledger) ? $streak + 1 : 0;
            if ($streak >= 3) {
                return;
            }
            if (microtime(true) - $start >= $timeoutSeconds) {
                throw new RuntimeException("The RPC did not serve ledger {$ledger} within {$timeoutSeconds} s");
            }
            sleep(1);
        }
    }
}
