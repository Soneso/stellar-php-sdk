<?php declare(strict_types=1);

// Copyright 2025 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Integration;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\SEP\WebAuthForContracts\WebAuthForContracts;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\SorobanAuthorizationEntry;
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\Xdr\XdrSCVal;
use Soneso\StellarSDKTests\TestUtils;

/**
 * Integration tests for SEP-45 Web Authentication for Contract Accounts
 *
 * The tests authenticate one account contract on testnet with testanchor.stellar.org. The contract
 * (sep_45_account.wasm) comes from
 * https://github.com/stellar/anchor-platform/tree/main/soroban/contracts/account and accepts the
 * signature of the signer named in its constructor.
 *
 * @package Soneso\StellarSDKTests\Integration
 * @see https://github.com/stellar/stellar-protocol/blob/master/ecosystem/sep-0045.md SEP-45 Specification
 */
class SEP045Test extends TestCase
{
    use SorobanTestHelpers;

    private static KeyPair $signer;
    private static string $contractId;

    public static function setUpBeforeClass(): void
    {
        $admin = KeyPair::random();
        $rpc = new SorobanServer("https://soroban-testnet.stellar.org");
        TestUtils::fundTestAccountAndAwaitVisibility($admin->getAccountId(), rpc: $rpc);

        self::$signer = KeyPair::random();
        self::$contractId = self::deployContract('sep_45_account.wasm', $admin, [
            Address::fromAccountId($admin->getAccountId())->toXdrSCVal(),
            XdrSCVal::forBytes(self::$signer->getPublicKey()),
        ])->getContractId();
    }

    /**
     * Receives a JWT token for the contract with the signature of its signer.
     */
    public function testWithStellarTestAnchor(): void
    {
        $this->assertStringStartsWith('C', self::$contractId);
        $this->assertEquals(56, strlen(self::$contractId));

        $webAuth = WebAuthForContracts::fromDomain("testanchor.stellar.org", Network::testnet());

        // signatureExpirationLedger will be auto-filled
        $jwt = $webAuth->jwtToken(
            self::$contractId,
            [self::$signer]
        );

        // Success - we received a real JWT token
        $this->assertNotEmpty($jwt);
    }

    /**
     * Receives a JWT token for the contract with a client domain, whose signing service signs the
     * entry of the domain.
     *
     * @see https://github.com/Soneso/php-server-signer
     */
    public function testWithStellarTestAnchorAndClientDomain(): void
    {
        $this->assertStringStartsWith('C', self::$contractId);
        $this->assertEquals(56, strlen(self::$contractId));

        $webAuth = WebAuthForContracts::fromDomain("testanchor.stellar.org", Network::testnet());

        // Client domain configuration
        $clientDomain = "phpsepsigner.stellargate.com";
        $remoteSigningUrl = "https://phpsepsigner.stellargate.com/sign-sep-45";
        $bearerToken = "103e1e6234ac2cc1a30d983dba367db2b194ea5b269433c316ad36d21e1e8235";

        // Track callback invocation
        $callbackInvoked = false;

        // Create callback that calls the remote signing server (single entry API)
        $callback = function (SorobanAuthorizationEntry $entry) use (
            $remoteSigningUrl,
            $bearerToken,
            &$callbackInvoked
        ): SorobanAuthorizationEntry {
            $callbackInvoked = true;

            // Encode single entry to base64 XDR
            $base64Xdr = $entry->toBase64Xdr();

            // POST to remote signing server with bearer token authentication
            $httpClient = new Client();
            $response = $httpClient->request('POST', $remoteSigningUrl, [
                'json' => [
                    'authorization_entry' => $base64Xdr,
                    'network_passphrase' => 'Test SDF Network ; September 2015'
                ],
                'headers' => ['Authorization' => 'Bearer ' . $bearerToken]
            ]);

            $content = $response->getBody()->__toString();
            $jsonData = json_decode($content, true);

            if (!isset($jsonData['authorization_entry'])) {
                throw new \Exception("Invalid server response: " . $content);
            }

            // Decode response back to SorobanAuthorizationEntry
            return SorobanAuthorizationEntry::fromBase64Xdr($jsonData['authorization_entry']);
        };

        $jwt = $webAuth->jwtToken(
            self::$contractId,
            [self::$signer],
            clientDomain: $clientDomain,
            clientDomainSigningCallback: $callback
        );

        // Success - we received a real JWT token
        $this->assertNotEmpty($jwt);
        $this->assertTrue($callbackInvoked, 'Client domain signing callback should have been invoked');
    }
}
