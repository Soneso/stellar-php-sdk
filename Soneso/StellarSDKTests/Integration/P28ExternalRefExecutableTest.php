<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Integration;

use PHPUnit\Framework\TestCase;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Crypto\StrKey;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Contract\DeployFromExternalRefRequest;
use Soneso\StellarSDK\Soroban\Contract\InstallRequest;
use Soneso\StellarSDK\Soroban\Contract\SorobanClient;
use Soneso\StellarSDK\Soroban\Responses\GetTransactionResponse;
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\Xdr\XdrContractDataDurability;
use Soneso\StellarSDK\Xdr\XdrContractExecutableExternalRef;
use Soneso\StellarSDK\Xdr\XdrContractExecutableType;
use Soneso\StellarSDK\Xdr\XdrLedgerKey;
use Soneso\StellarSDK\Xdr\XdrSCVal;
use Soneso\StellarSDKTests\TestUtils;

/**
 * Protocol 28 (CAP-85) external reference executable end-to-end integration test.
 *
 * Self-contained lifecycle: installs the owner fixture contract, deploys it, installs
 * the hello world contract's wasm, writes an executable tag entry naming it, resolves
 * the reference, and deploys a new instance from it with an explicit salt. It verifies
 * the created contract id against Address::deriveContractId, and checks the instance's
 * executable arm, the loading paths behind the reference, and a live invocation.
 *
 * The owner fixture wasm exposes set_executable(tag, wasm_hash) and
 * get_executable(tag) over the CAP-85 host functions; its source lives in this
 * repo under tools/p28-owner-fixture.
 */
class P28ExternalRefExecutableTest extends TestCase
{
    use SorobanTestHelpers;

    const TARGET_CONTRACT_PATH = __DIR__ . '/../wasm/soroban_hello_world_contract.wasm';
    const EXECUTABLE_TAG = 'sdk-e2e-v1';

    const TESTNET_SERVER_URL = "https://soroban-testnet.stellar.org";

    private Network $network;
    private KeyPair $keyPair;
    private string $accountId;
    private SorobanServer $server;

    public function setUp(): void
    {
        error_reporting(E_ALL);
        $this->keyPair = KeyPair::random();
        $this->accountId = $this->keyPair->getAccountId();
        $this->network = Network::testnet();
        $this->server = new SorobanServer(self::TESTNET_SERVER_URL);

        TestUtils::requireProtocol($this->server, 28, 'External reference executables');

        TestUtils::fundTestAccountAndAwaitVisibility($this->accountId, rpc: $this->server);
    }

    public function testExternalRefLifecycle(): void
    {
        // Install and deploy the owner fixture holding the executable tag entries.
        $owner = self::deployContract('p28_owner_fixture.wasm', $this->keyPair);
        $this->assertContains('set_executable', $owner->getMethodNames());

        // Install the target code and write the tag entry naming it.
        $targetWasmId = SorobanClient::install(new InstallRequest(
            wasmBytes: file_get_contents(self::TARGET_CONTRACT_PATH, false),
            rpcUrl: self::TESTNET_SERVER_URL,
            network: $this->network,
            sourceAccountKeyPair: $this->keyPair,
        ));
        self::awaitLedgerEntry($this->server, XdrLedgerKey::forContractCode(hex2bin($targetWasmId)));
        $setResponse = $owner->buildInvokeMethodTx('set_executable', [
            XdrSCVal::forString(self::EXECUTABLE_TAG),
            XdrSCVal::forBytes(hex2bin($targetWasmId)),
        ])->signAndSend();
        $this->assertSame(GetTransactionResponse::STATUS_SUCCESS, $setResponse->getStatus());
        self::awaitRpcLedger($this->server, $this->ledgerOf($setResponse));

        // The reference resolves to the stored wasm id; an unknown tag stays null.
        $ownerAddress = Address::fromContractId(StrKey::decodeContractIdHex($owner->getContractId()));
        $ref = new XdrContractExecutableExternalRef($ownerAddress->toXdr(), self::EXECUTABLE_TAG);
        $this->assertSame($targetWasmId, $this->server->loadWasmIdForExternalRef($ref));
        $this->assertNull($this->server->loadWasmIdForExternalRef(
            new XdrContractExecutableExternalRef($ownerAddress->toXdr(), 'no-such-tag')));

        // Deploy from the reference with an explicit salt; the created contract id must
        // match the derivation, and the instance must run the target's code.
        $salt = random_bytes(32);
        $predictedContractId = Address::deriveContractId(
            Address::fromAccountId($this->accountId), $salt, $this->network);
        $client = SorobanClient::deployFromExternalRef(new DeployFromExternalRefRequest(
            rpcUrl: self::TESTNET_SERVER_URL,
            network: $this->network,
            sourceAccountKeyPair: $this->keyPair,
            executableOwner: $ownerAddress,
            tag: self::EXECUTABLE_TAG,
            salt: $salt,
        ));
        $this->assertSame($predictedContractId, $client->getContractId());
        $this->assertContains('hello', $client->getMethodNames());
        self::awaitLedgerEntry($this->server, XdrLedgerKey::forContractData(
            Address::fromContractId($client->getContractId())->toXdr(),
            XdrSCVal::forLedgerKeyContractInstance(),
            XdrContractDataDurability::PERSISTENT(),
        ));

        // The instance entry carries the external reference arm naming owner and tag.
        $instanceEntry = $this->server->getContractData(
            StrKey::decodeContractIdHex($client->getContractId()),
            XdrSCVal::forLedgerKeyContractInstance(),
            XdrContractDataDurability::PERSISTENT(),
        );
        $this->assertNotNull($instanceEntry);
        $executable = $instanceEntry->getLedgerEntryDataXdr()->contractData?->val->instance?->executable;
        $this->assertNotNull($executable);
        $this->assertSame(XdrContractExecutableType::CONTRACT_EXECUTABLE_EXTERNAL_REF, $executable->type->value);
        $this->assertSame(
            StrKey::decodeContractIdHex($owner->getContractId()),
            $executable->externalRef?->executableOwner->getCanonicalContractIdHex(),
        );
        $this->assertSame(self::EXECUTABLE_TAG, $executable->externalRef?->tag);

        // The loading paths recover the target's code and spec through the reference.
        $codeEntry = $this->server->loadContractCodeForContractId($client->getContractId());
        $this->assertNotNull($codeEntry);
        $this->assertSame(
            hash('sha256', file_get_contents(self::TARGET_CONTRACT_PATH, false)),
            hash('sha256', $codeEntry->code->value),
        );
        $info = $this->server->loadContractInfoForContractId($client->getContractId());
        $this->assertNotNull($info);
        $functionNames = array_map(static function ($func) {
            return $func->name;
        }, $info->funcs);
        $this->assertContains('hello', $functionNames);

        // The deployed instance is live: it answers as the target contract.
        $result = $client->invokeMethod('hello', [XdrSCVal::forSymbol('friend')]);
        $this->assertSame('Hello', $result->vec[0]->sym);
        $this->assertSame('friend', $result->vec[1]->sym);
    }
}
