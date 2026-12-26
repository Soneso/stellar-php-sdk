<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Unit\Soroban;

use Closure;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use phpseclib3\Math\BigInteger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Crypto\StrKey;
use Soneso\StellarSDK\InvokeHostFunctionOperation;
use Soneso\StellarSDK\MuxedAccount;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\AccountEd25519Signature;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Contract\AssembledTransaction;
use Soneso\StellarSDK\Soroban\Contract\AssembledTransactionOptions;
use Soneso\StellarSDK\Soroban\Contract\ClientOptions;
use Soneso\StellarSDK\Soroban\Contract\MethodOptions;
use Soneso\StellarSDK\Soroban\Exceptions\SorobanRestoreRequiredException;
use Soneso\StellarSDK\Soroban\Exceptions\SorobanSignaturesRequiredException;
use Soneso\StellarSDK\Soroban\Exceptions\SorobanSimulationException;
use Soneso\StellarSDK\Soroban\Responses\GetTransactionResponse;
use Soneso\StellarSDK\Soroban\SorobanAddressCredentials;
use Soneso\StellarSDK\Soroban\SorobanAddressCredentialsWithDelegates;
use Soneso\StellarSDK\Soroban\SorobanAuthorizationEntry;
use Soneso\StellarSDK\Soroban\SorobanAuthorizedFunction;
use Soneso\StellarSDK\Soroban\SorobanAuthorizedInvocation;
use Soneso\StellarSDK\Soroban\SorobanCredentials;
use Soneso\StellarSDK\Soroban\SorobanDelegateSignature;
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\Transaction;
use Soneso\StellarSDK\Util\Hash;
use Soneso\StellarSDK\Xdr\XdrAccountEntry;
use Soneso\StellarSDK\Xdr\XdrAccountEntryExt;
use Soneso\StellarSDK\Xdr\XdrAccountID;
use Soneso\StellarSDK\Xdr\XdrHashIDPreimage;
use Soneso\StellarSDK\Xdr\XdrLedgerEntryData;
use Soneso\StellarSDK\Xdr\XdrLedgerEntryType;
use Soneso\StellarSDK\Xdr\XdrLedgerFootprint;
use Soneso\StellarSDK\Xdr\XdrLedgerKey;
use Soneso\StellarSDK\Xdr\XdrSCMapEntry;
use Soneso\StellarSDK\Xdr\XdrSCVal;
use Soneso\StellarSDK\Xdr\XdrSCValType;
use Soneso\StellarSDK\Xdr\XdrSequenceNumber;
use Soneso\StellarSDK\Xdr\XdrSorobanCredentialsType;
use Soneso\StellarSDK\Xdr\XdrSorobanResources;
use Soneso\StellarSDK\Xdr\XdrSorobanTransactionData;
use Soneso\StellarSDK\Xdr\XdrSorobanTransactionDataExt;

/**
 * AssembledTransaction::signAuthEntriesFor() and the simulation it requires before sign().
 *
 * Every transaction is built through AssembledTransaction::build() against a mocked RPC server, which
 * returns the entries of a test from the first simulation and enforces the entries of a later one.
 */
class SignAuthEntriesForTest extends TestCase
{
    private const RPC_URL = 'http://localhost:1';
    private const TOKEN_ID = 'CA7QYNF7SOWQ3GLR2BGMZEHXAVIRZA4KVWLTJJFC7MGXUA74P7UJUWDA';
    private const WALLET_ID = 'CA3D5KRYM6CB7OWQ6TWYRR3Z4T7GNZLKERYNZGGA5SOAOPIFY6YQGAXE';
    private const ARMS = [
        'ADDRESS' => XdrSorobanCredentialsType::SOROBAN_CREDENTIALS_ADDRESS,
        'ADDRESS_V2' => XdrSorobanCredentialsType::SOROBAN_CREDENTIALS_ADDRESS_V2,
        'ADDRESS_WITH_DELEGATES' => XdrSorobanCredentialsType::SOROBAN_CREDENTIALS_ADDRESS_WITH_DELEGATES,
    ];
    private const INCLUSION_FEE = 250;
    private const RECORDED_FEE = 1000;
    private const ENFORCED_FEE = 7000;
    private const LATEST_LEDGER = 5000;
    private const DEFAULT_EXPIRATION = 5100;
    private const BUILD_REQUESTS = ['getLedgerEntries', 'simulateTransaction'];
    private const SIMULATE_FIRST = 'The auth entries were signed with `signAuthEntriesFor` after the last simulation. '
        . 'Call `simulate` before `sign`, so that the resources cover the signature check.';

    private Network $network;
    private KeyPair $source;
    private KeyPair $account;
    /** The two signers in the order of their raw public keys. */
    private KeyPair $low;
    private KeyPair $high;
    /** @var array<array{request: RequestInterface}> */
    private array $history = [];
    private bool $readOnly = false;

    public function setUp(): void
    {
        $this->network = Network::testnet();
        $this->source = KeyPair::fromPrivateKey(str_repeat("\x01", 32));
        $this->account = KeyPair::fromPrivateKey(str_repeat("\x02", 32));
        $signers = [KeyPair::fromPrivateKey(str_repeat("\x03", 32)), KeyPair::fromPrivateKey(str_repeat("\x04", 32))];
        usort($signers, fn (KeyPair $a, KeyPair $b) => strcmp($a->getPublicKey(), $b->getPublicKey()));
        [$this->low, $this->high] = $signers;
    }

    // Address and matching

    #[DataProvider('armsAndAddressKinds')]
    public function testKeyPairSignsTheTopLevelNodeOfEachArm(int $arm, bool $contract): void
    {
        $address = $contract ? self::WALLET_ID : $this->account->getAccountId();
        $tx = $this->build([$this->entry($arm, $address)], $this->latestLedger());

        $tx->signAuthEntriesFor($address, $this->low);

        $entry = $this->authOf($tx->tx)[0];
        $this->assertSame($arm, $entry->credentials->credentialType);
        $credentials = $entry->credentials->getAddressCredentials();
        $this->assertSame(self::DEFAULT_EXPIRATION, $credentials?->signatureExpirationLedger);
        $this->assertSignedBy([$this->low], $credentials->signature, $entry);
        $this->assertSame([...self::BUILD_REQUESTS, 'getLatestLedger'], $this->requestedMethods());
    }

    /** @return iterable<string, array{int, bool}> */
    public static function armsAndAddressKinds(): iterable
    {
        foreach (self::ARMS as $name => $arm) {
            yield "$name, contract" => [$arm, true];
            yield "$name, account" => [$arm, false];
        }
    }

    #[DataProvider('addressKinds')]
    public function testSignsEveryNodeWithTheAddressAtAnyDepthAndNoOtherNode(bool $contract): void
    {
        $address = $contract ? self::WALLET_ID : $this->account->getAccountId();
        $other = $this->source->getAccountId();
        $tx = $this->build([
            $this->entry(self::ARMS['ADDRESS_WITH_DELEGATES'], $address, delegates: [
                $this->delegate($other, nested: [$this->delegate($other, nested: [$this->delegate($address)])]),
                $this->delegate($address),
            ]),
            $this->entry(self::ARMS['ADDRESS_WITH_DELEGATES'], self::TOKEN_ID, delegates: [
                $this->delegate($other, nested: [$this->delegate($address)]),
            ]),
            $this->entry(self::ARMS['ADDRESS_V2'], self::TOKEN_ID),
            new SorobanAuthorizationEntry(SorobanCredentials::forSourceAccount(), $this->invocation()),
        ], $this->latestLedger());
        $unrelated = array_slice($this->encodedAuthOf($tx->tx), 2);

        $tx->signAuthEntriesFor($address, $this->low);

        [$first, $second] = $this->authOf($tx->tx);
        $delegates = $first->credentials->addressWithDelegates?->delegates ?? [];
        $this->assertSignedBy([$this->low], $first->credentials->getAddressCredentials()?->signature, $first);
        $this->assertSignedBy([], $delegates[0]->signature, $first);
        $this->assertSignedBy([], $delegates[0]->nestedDelegates[0]->signature, $first);
        $this->assertSignedBy([$this->low], $delegates[0]->nestedDelegates[0]->nestedDelegates[0]->signature, $first);
        $this->assertSignedBy([$this->low], $delegates[1]->signature, $first);

        $delegates = $second->credentials->addressWithDelegates?->delegates ?? [];
        $this->assertSignedBy([], $second->credentials->getAddressCredentials()?->signature, $second);
        $this->assertSignedBy([], $delegates[0]->signature, $second);
        $this->assertSignedBy([$this->low], $delegates[0]->nestedDelegates[0]->signature, $second);

        $this->assertSame($unrelated, array_slice($this->encodedAuthOf($tx->tx), 2));
    }

    /** @return array<string, array{bool}> */
    public static function addressKinds(): array
    {
        return ['contract' => [true], 'account' => [false]];
    }

    public function testAcceptsTheContractAsHexadecimalLikeTheListOfMissingSigners(): void
    {
        foreach ([strtolower(...), strtoupper(...)] as $spelling) {
            $tx = $this->build([$this->entry(self::ARMS['ADDRESS_V2'], self::WALLET_ID)], $this->latestLedger());
            $listed = $tx->needsNonInvokerSigningBy();
            $this->assertSame([StrKey::decodeContractIdHex(self::WALLET_ID)], $listed);

            $tx->signAuthEntriesFor($spelling($listed[0]), $this->low);

            $entry = $this->authOf($tx->tx)[0];
            $this->assertSignedBy([$this->low], $entry->credentials->getAddressCredentials()?->signature, $entry);
        }
    }

    public function testRefusesAnyOtherAddressBeforeARequestOrASignature(): void
    {
        $tx = $this->build([$this->entry(self::ARMS['ADDRESS_V2'], self::WALLET_ID)]);
        $before = $this->encodedAuthOf($tx->tx);
        $seed = (string)$this->low->getSecretSeed();
        $muxedAccount = (new MuxedAccount($this->account->getAccountId(), 7))->getAccountId();
        $muxedContract = Address::fromMuxedContract(self::WALLET_ID, 7)->toStrKey();
        $refused = [
            $muxedAccount => $muxedAccount,
            $muxedContract => $muxedContract,
            $seed => 'a secret seed (S...)',
            strtolower($seed) => 'a secret seed (S...)',
            substr($seed, 0, 30) => 'a value starting with S (not shown, it may be a secret seed)',
            "My wallet: $seed" => 'My wallet: a secret seed (S...)',
            str_repeat('a', 63) => str_repeat('a', 63),
            "line\nbreak" => 'line\x0Abreak',
            '' => '',
        ];
        foreach ($refused as $address => $shown) {
            try {
                $tx->signAuthEntriesFor((string)$address, function (): never {
                    $this->fail('The signer must not run');
                });
                $this->fail("Expected a refusal showing: $shown");
            } catch (InvalidArgumentException $e) {
                $this->assertSame('The address to sign for must be an account (G...) or a contract '
                    . '(C... or 64 hexadecimal characters), got: ' . $shown, $e->getMessage());
            }
        }
        $this->assertSame($before, $this->encodedAuthOf($tx->tx));
        $this->assertSame(self::BUILD_REQUESTS, $this->requestedMethods());
    }

    public function testNamesAnAddressWithoutANodeAndKeepsTheTransactionReadyToSign(): void
    {
        $tx = $this->build([$this->entry(self::ARMS['ADDRESS_V2'], self::WALLET_ID)]);

        $this->assertThrows(Exception::class, 'No auth entries for address ' . self::TOKEN_ID,
            fn () => $tx->signAuthEntriesFor(StrKey::decodeContractIdHex(self::TOKEN_ID), $this->low));

        $tx->sign();
        $this->assertNotNull($tx->signed);
        $this->assertSame(self::BUILD_REQUESTS, $this->requestedMethods());
    }

    public function testRefusesAKeyPairWithoutPrivateKeyBeforeARequest(): void
    {
        $tx = $this->build([$this->entry(self::ARMS['ADDRESS_V2'], self::WALLET_ID)]);

        $this->assertThrows(Exception::class, 'You must provide a signer keypair containing the private key.',
            fn () => $tx->signAuthEntriesFor(self::WALLET_ID, KeyPair::fromAccountId($this->low->getAccountId())));

        $this->assertSame(self::BUILD_REQUESTS, $this->requestedMethods());
    }

    // Key pair signatures

    #[DataProvider('addressKinds')]
    public function testSignaturesStayAscendingByPublicKeyInAnyCallOrderAndAKeySignsOnce(bool $contract): void
    {
        $address = $contract ? self::WALLET_ID : $this->account->getAccountId();
        $orders = [
            [[$this->low, $this->high], [$this->low, $this->high]],
            [[$this->high, $this->low], [$this->low, $this->high]],
            [[$this->low, $this->high, $this->low], [$this->low, $this->high]],
            [[$this->high, $this->high], [$this->high]],
        ];
        foreach ($orders as [$calls, $expected]) {
            $tx = $this->build([$this->entry(self::ARMS['ADDRESS'], $address)], $this->latestLedger());
            foreach ($calls as $signer) {
                $tx->signAuthEntriesFor($address, $signer);
            }
            $entry = $this->authOf($tx->tx)[0];
            $this->assertSignedBy($expected, $entry->credentials->getAddressCredentials()?->signature, $entry);
        }
    }

    public function testASecondSignerJoinsTheMasterKeyThatSignedWithSignAuthEntries(): void
    {
        foreach ([[$this->low, $this->high], [$this->high, $this->low]] as [$master, $second]) {
            $address = $master->getAccountId();
            $tx = $this->build([$this->entry(self::ARMS['ADDRESS_V2'], $address)], $this->latestLedger());

            $tx->signAuthEntries($master);
            $tx->signAuthEntriesFor($address, $second);

            $entry = $this->authOf($tx->tx)[0];
            $this->assertSignedBy([$this->low, $this->high], $entry->credentials->getAddressCredentials()?->signature, $entry);
        }
    }

    public function testKeyPairRefusesANodeWhoseSignatureHasAnotherForm(): void
    {
        $accountSignature = (new AccountEd25519Signature($this->high->getPublicKey(), str_repeat("\x05", 64)))->toXdrSCVal();
        $pair = fn (string $keyField, string $key, string $signatureField, string $signature) => XdrSCVal::forMap([
            new XdrSCMapEntry(XdrSCVal::forSymbol($keyField), XdrSCVal::forBytes($key)),
            new XdrSCMapEntry(XdrSCVal::forSymbol($signatureField), XdrSCVal::forBytes($signature)),
        ]);
        $forms = [
            'bytes' => XdrSCVal::forBytes(str_repeat("\x05", 64)),
            'a pair outside a vector' => $accountSignature,
            'a vector of bytes' => XdrSCVal::forVec([XdrSCVal::forBytes(str_repeat("\x05", 64))]),
            'a second element of another form' => XdrSCVal::forVec([$accountSignature, XdrSCVal::forVoid()]),
            'a public key of 65 bytes' => XdrSCVal::forVec([
                $pair('public_key', str_repeat("\x05", 65), 'signature', str_repeat("\x05", 64))]),
            'a signature of 65 bytes' => XdrSCVal::forVec([
                $pair('public_key', str_repeat("\x05", 32), 'signature', str_repeat("\x05", 65))]),
            'another key field' => XdrSCVal::forVec([
                $pair('key_id', str_repeat("\x05", 32), 'signature', str_repeat("\x05", 64))]),
            'another signature field' => XdrSCVal::forVec([
                $pair('public_key', str_repeat("\x05", 32), 'value', str_repeat("\x05", 64))]),
            'a third field' => XdrSCVal::forVec([XdrSCVal::forMap([...($accountSignature->map ?? []),
                new XdrSCMapEntry(XdrSCVal::forSymbol('weight'), XdrSCVal::forU32(1))])]),
        ];
        foreach ($forms as $form => $signature) {
            $tx = $this->build([$this->entry(self::ARMS['ADDRESS_V2'], self::WALLET_ID, $signature, 900)]);
            $before = $this->encodedAuthOf($tx->tx);

            $this->assertThrows(InvalidArgumentException::class, 'The existing signature of ' . self::WALLET_ID
                . ' is not in the form of an account signature, so a key pair cannot add to it. Pass a callback that '
                . 'returns the complete signature.', fn () => $tx->signAuthEntriesFor(self::WALLET_ID, $this->low), $form);

            $this->assertSame($before, $this->encodedAuthOf($tx->tx), $form);
        }
    }

    // Callback

    public function testCallbackGetsThePayloadOncePerEntryAndItsValueReplacesTheMatchingNodesOnly(): void
    {
        $earlier = XdrSCVal::forBytes('earlier');
        $foreign = XdrSCVal::forBytes('foreign');
        $tx = $this->build([
            $this->entry(self::ARMS['ADDRESS_WITH_DELEGATES'], self::WALLET_ID, $earlier, 900, [
                $this->delegate($this->account->getAccountId(), $foreign, [$this->delegate(self::WALLET_ID)]),
            ]),
            $this->entry(self::ARMS['ADDRESS'], self::WALLET_ID),
            $this->entry(self::ARMS['ADDRESS_V2'], self::TOKEN_ID),
        ], $this->latestLedger());
        $calls = [];

        $tx->signAuthEntriesFor(self::WALLET_ID, function (string $payload, XdrHashIDPreimage $preimage) use (&$calls): XdrSCVal {
            $calls[] = [$payload, $preimage->toBase64Xdr()];
            return XdrSCVal::forVec([XdrSCVal::forBytes('signature ' . count($calls))]);
        });

        [$first, $second, $third] = $this->authOf($tx->tx);
        $this->assertCount(2, $calls);
        foreach ([$first, $second] as $i => $entry) {
            $preimage = $entry->buildPreimage($this->network);
            $this->assertSame([Hash::generate($preimage->encode()), $preimage->toBase64Xdr()], $calls[$i]);
        }
        $firstValue = XdrSCVal::forVec([XdrSCVal::forBytes('signature 1')])->toBase64Xdr();
        $delegate = $first->credentials->addressWithDelegates?->delegates[0];
        $nested = $delegate?->nestedDelegates[0];
        $this->assertSame($firstValue, $first->credentials->getAddressCredentials()?->signature->toBase64Xdr());
        $this->assertSame($firstValue, $nested?->signature->toBase64Xdr());
        $this->assertSame($foreign->toBase64Xdr(), $delegate->signature->toBase64Xdr());
        $this->assertSame(XdrSCVal::forVec([XdrSCVal::forBytes('signature 2')])->toBase64Xdr(),
            $second->credentials->getAddressCredentials()?->signature->toBase64Xdr());
        $this->assertSame(XdrSCVal::forVoid()->toBase64Xdr(),
            $third->credentials->getAddressCredentials()?->signature->toBase64Xdr());

        // A signature that the caller appends to one node does not reach the others.
        $first->sign($this->low, $this->network);
        $this->assertSame($firstValue, $nested->signature->toBase64Xdr());
    }

    public function testRefusesACallbackResultOfAnotherType(): void
    {
        $tx = $this->build([$this->entry(self::ARMS['ADDRESS_V2'], self::WALLET_ID, XdrSCVal::forBytes('earlier'), 900)]);
        $before = $this->encodedAuthOf($tx->tx);
        foreach (['null' => null, 'string' => 'signature', SorobanAuthorizationEntry::class => $this->authOf($tx->tx)[0]] as $type => $result) {
            $this->assertThrows(InvalidArgumentException::class, 'The callback that signs for ' . self::WALLET_ID
                . " must return an XdrSCVal, got $type", fn () => $tx->signAuthEntriesFor(self::WALLET_ID, fn () => $result));
        }
        $this->assertSame($before, $this->encodedAuthOf($tx->tx));
    }

    public function testAFailingSecondEntryLeavesTheTransactionUnchanged(): void
    {
        $tx = $this->build([
            $this->entry(self::ARMS['ADDRESS_V2'], self::WALLET_ID),
            $this->entry(self::ARMS['ADDRESS_V2'], self::WALLET_ID),
        ], $this->latestLedger());
        $before = $this->encodedAuthOf($tx->tx);
        $tx->sign();
        $signed = $tx->signed;
        $calls = 0;
        $signer = function () use (&$calls): XdrSCVal {
            return ++$calls === 1 ? XdrSCVal::forBytes('first') : throw new RuntimeException('signer offline');
        };

        $this->assertThrows(RuntimeException::class, 'signer offline',
            fn () => $tx->signAuthEntriesFor(self::WALLET_ID, $signer));

        $this->assertSame(2, $calls);
        $this->assertSame($before, $this->encodedAuthOf($tx->tx));
        $this->assertSame($signed, $tx->signed);
        $tx->sign();
        $this->assertNotSame($signed, $tx->signed);
    }

    // Expiration

    public function testExpirationIsTheStoredOneOfASignedEntryOtherwiseTheGivenOrTheDefaultOne(): void
    {
        $entries = [
            $this->entry(self::ARMS['ADDRESS_V2'], self::WALLET_ID, $this->accountSignature($this->high), 900),
            $this->entry(self::ARMS['ADDRESS_V2'], self::WALLET_ID),
            $this->entry(self::ARMS['ADDRESS'], self::WALLET_ID),
            $this->entry(self::ARMS['ADDRESS_V2'], self::WALLET_ID, XdrSCVal::forVec([]), 900),
            $this->entry(self::ARMS['ADDRESS_V2'], self::WALLET_ID,
                XdrSCVal::fromBase64Xdr(base64_encode(pack('N2', XdrSCValType::SCV_VEC, 0))), 900),
        ];
        $expirations = fn (AssembledTransaction $tx) => array_map(
            fn (SorobanAuthorizationEntry $entry) => $entry->credentials->getAddressCredentials()?->signatureExpirationLedger,
            $this->authOf($tx->tx));

        $tx = $this->build($entries, $this->latestLedger());
        $tx->signAuthEntriesFor(self::WALLET_ID, $this->low);
        $this->assertSame([900, ...array_fill(0, 4, self::DEFAULT_EXPIRATION)], $expirations($tx));
        foreach (array_slice($this->authOf($tx->tx), 1) as $entry) {
            $this->assertSignedBy([$this->low], $entry->credentials->getAddressCredentials()?->signature, $entry);
        }
        $this->assertSame([...self::BUILD_REQUESTS, 'getLatestLedger'], $this->requestedMethods());

        $tx = $this->build(array_slice($entries, 1, 2));
        $tx->signAuthEntriesFor(self::WALLET_ID, $this->low, 6000);
        $this->assertSame([6000, 6000], $expirations($tx));
        $this->assertSame(self::BUILD_REQUESTS, $this->requestedMethods());

        $this->assertThrows(InvalidArgumentException::class,
            'Signature expiration ledger 6001 conflicts with stored ledger 6000',
            fn () => $tx->signAuthEntriesFor(self::WALLET_ID, $this->high, 6001));
        $this->assertSame([6000, 6000], $expirations($tx));
    }

    // Simulating again

    #[DataProvider('addressKinds')]
    public function testSignAndSendSimulatesOnceMoreAndSendsTheEnforcedFeeAndData(bool $contract): void
    {
        $address = $contract ? self::WALLET_ID : $this->account->getAccountId();
        $tx = $this->build([$this->entry(self::ARMS['ADDRESS_V2'], $address)],
            $this->latestLedger(), $this->enforcedSimulation(), ...$this->submission());
        $this->assertSame(self::INCLUSION_FEE + self::RECORDED_FEE, $tx->tx?->getFee());
        $tx->signAuthEntriesFor($address, $this->low);
        $signedAuth = $this->encodedAuthOf($tx->tx);

        $response = $tx->signAndSend();

        $this->assertSame(GetTransactionResponse::STATUS_SUCCESS, $response->status);
        $this->assertSame([...self::BUILD_REQUESTS, 'getLatestLedger', 'simulateTransaction', 'sendTransaction',
            'getTransaction'], $this->requestedMethods());
        $this->assertSame($signedAuth, $this->encodedAuthOf($this->requestedTransaction(3)));
        $sent = $this->requestedTransaction(4);
        $this->assertSame(self::INCLUSION_FEE + self::ENFORCED_FEE, $sent->getFee());
        $this->assertSame(self::ENFORCED_FEE, $sent->getSorobanTransactionData()?->resourceFee);
        $this->assertSame($signedAuth, $this->encodedAuthOf($sent));
    }

    public function testSignAndSendDoesNotSimulateAfterAnExplicitSimulate(): void
    {
        $tx = $this->build([$this->entry(self::ARMS['ADDRESS_V2'], self::WALLET_ID)],
            $this->latestLedger(), $this->enforcedSimulation(), ...$this->submission());
        $tx->signAuthEntriesFor(self::WALLET_ID, $this->low);
        $tx->simulate();
        $this->assertSame(self::INCLUSION_FEE + self::ENFORCED_FEE, $tx->tx?->getFee());

        $tx->signAndSend();

        $this->assertSame([...self::BUILD_REQUESTS, 'getLatestLedger', 'simulateTransaction', 'sendTransaction',
            'getTransaction'], $this->requestedMethods());
    }

    public function testSignAndSendReportsAMissingAccountSignatureWithoutARequest(): void
    {
        $tx = $this->build([
            $this->entry(self::ARMS['ADDRESS_V2'], self::WALLET_ID),
            $this->entry(self::ARMS['ADDRESS_V2'], $this->account->getAccountId()),
        ], $this->latestLedger(), $this->latestLedger(), $this->enforcedSimulation(), ...$this->submission());
        $tx->signAuthEntriesFor(self::WALLET_ID, $this->low);

        $this->assertThrows(SorobanSignaturesRequiredException::class, 'Transaction requires signatures from multiple '
            . 'signers. See `needsNonInvokerSigningBy` for details.', fn () => $tx->signAndSend());
        $this->assertSame([...self::BUILD_REQUESTS, 'getLatestLedger'], $this->requestedMethods());

        $tx->signAuthEntries($this->account);
        $tx->signAndSend();
        $this->assertSame([...self::BUILD_REQUESTS, 'getLatestLedger', 'getLatestLedger', 'simulateTransaction',
            'sendTransaction', 'getTransaction'], $this->requestedMethods());
    }

    public function testSignAndSendRefusesATransactionItCannotSignBeforeARequest(): void
    {
        $sourceId = $this->source->getAccountId();
        $publicOnly = KeyPair::fromAccountId($sourceId);
        $noPrivateKey = 'Source account keypair has no private key, but needed for signing.';
        $cases = [
            'read-only client' => [true, $publicOnly, $this->source, 'This transaction was built by a read-only client for '
                . "source account $sourceId, which has no keypair to sign with; build it from a client opened with the "
                . "submitting account's keypair"],
            'client without private key' => [false, $publicOnly, null, $noPrivateKey],
            'given key pair without private key' => [false, $this->source, $publicOnly, $noPrivateKey],
        ];
        foreach ($cases as $label => [$readOnly, $source, $given, $message]) {
            [$this->readOnly, $this->source] = [$readOnly, $source];
            $tx = $this->build([$this->entry(self::ARMS['ADDRESS_V2'], self::WALLET_ID)], $this->enforcedSimulation());
            $tx->signAuthEntriesFor(self::WALLET_ID, $this->low, 6000);
            $before = $this->requestedMethods();
            foreach ([false, true] as $force) {
                $this->assertThrows(Exception::class, $message, fn () => $tx->signAndSend($given, $force), $label);
            }
            $this->assertSame($before, $this->requestedMethods(), $label);
        }
    }

    #[DataProvider('forceValues')]
    public function testSignNeedsASimulationAfterTheNewSignatures(bool $force): void
    {
        $tx = $this->build([$this->entry(self::ARMS['ADDRESS_V2'], self::WALLET_ID)],
            $this->latestLedger(), $this->enforcedSimulation());
        $tx->signAuthEntriesFor(self::WALLET_ID, $this->low);

        $this->assertThrows(Exception::class, self::SIMULATE_FIRST, fn () => $tx->sign(force: $force));
        $this->assertNull($tx->signed);
        $this->assertSame([...self::BUILD_REQUESTS, 'getLatestLedger'], $this->requestedMethods());

        $tx->simulate();
        $tx->sign(force: $force);
        $this->assertSame(self::INCLUSION_FEE + self::ENFORCED_FEE, $tx->signed?->getFee());

        $tx->signAuthEntriesFor(self::WALLET_ID, $this->high);
        $this->assertThrows(Exception::class, self::SIMULATE_FIRST, fn () => $tx->sign(force: $force));
        $this->assertNull($tx->signed);
    }

    /** @return array<string, array{bool}> */
    public static function forceValues(): array
    {
        return ['without force' => [false], 'with force' => [true]];
    }

    /** @param array<string, mixed> $response */
    #[DataProvider('failedSimulations')]
    public function testAFailedSimulationSendsNothingAndALaterCorrectSignatureWorks(array $response, string $reason, bool $force): void
    {
        $tx = $this->build([$this->entry(self::ARMS['ADDRESS_V2'], self::WALLET_ID)], $this->latestLedger(),
            new Response(200, [], (string)json_encode(['jsonrpc' => '2.0', 'id' => 1] + $response)),
            $this->enforcedSimulation(), ...$this->submission());
        $tx->signAuthEntriesFor(self::WALLET_ID, fn () => XdrSCVal::forBytes('wrong'));
        $refusal = "Transaction simulation failed: $reason";

        $this->assertThrows(SorobanSimulationException::class, $refusal, fn () => $tx->signAndSend(force: $force));
        $this->assertThrows(SorobanSimulationException::class, $refusal, fn () => $tx->sign(force: $force));
        $this->assertNull($tx->signed);
        $refused = [...self::BUILD_REQUESTS, 'getLatestLedger', 'simulateTransaction'];
        $this->assertSame($refused, $this->requestedMethods());

        $tx->signAuthEntriesFor(self::WALLET_ID, fn () => XdrSCVal::forBytes('correct'));
        $tx->signAndSend(force: $force);

        $this->assertSame([...$refused, 'simulateTransaction', 'sendTransaction', 'getTransaction'], $this->requestedMethods());
        $this->assertSame(XdrSCVal::forBytes('correct')->toBase64Xdr(), $this->authOf($this->requestedTransaction(5))[0]
            ->credentials->getAddressCredentials()?->signature->toBase64Xdr());
    }

    /** @return iterable<string, array{array<string, mixed>, string, bool}> */
    public static function failedSimulations(): iterable
    {
        $host = 'HostError: Error(Auth, InvalidAction)';
        foreach (self::forceValues() as $name => [$force]) {
            yield "refused signature, $name" => [['result' => ['error' => $host, 'latestLedger' => self::LATEST_LEDGER]], $host, $force];
            yield "JSON-RPC error, $name" => [['error' => ['code' => -32603, 'message' => 'internal error']],
                'JSON-RPC error -32603: internal error', $force];
        }
    }

    #[DataProvider('forceValues')]
    public function testAFailedSimulationRequestSendsNothingAndTheNextCallSimulatesAgain(bool $force): void
    {
        $tx = $this->build([$this->entry(self::ARMS['ADDRESS_V2'], self::WALLET_ID)], $this->latestLedger(),
            new ConnectException('connection lost', new Request('POST', self::RPC_URL)),
            $this->enforcedSimulation(), ...$this->submission());
        $tx->signAuthEntriesFor(self::WALLET_ID, $this->low);

        $this->assertThrows(ConnectException::class, 'connection lost', fn () => $tx->signAndSend(force: $force));
        $this->assertThrows(Exception::class, self::SIMULATE_FIRST, fn () => $tx->sign(force: $force));
        $this->assertNull($tx->signed);

        $tx->signAndSend(force: $force);
        $this->assertSame([...self::BUILD_REQUESTS, 'getLatestLedger', 'simulateTransaction', 'simulateTransaction',
            'sendTransaction', 'getTransaction'], $this->requestedMethods());
        $this->assertSame(self::INCLUSION_FEE + self::ENFORCED_FEE, $this->requestedTransaction(5)->getFee());
    }

    public function testAnEnvelopeSignedBeforeTheNewSignaturesIsNotSent(): void
    {
        $tx = $this->build([$this->entry(self::ARMS['ADDRESS_V2'], self::WALLET_ID)],
            $this->latestLedger(), $this->enforcedSimulation(), ...$this->submission());
        $tx->sign();
        $this->assertNotNull($tx->signed);

        $tx->signAuthEntriesFor(self::WALLET_ID, $this->low);

        $this->assertNull($tx->signed);
        $this->assertThrows(Exception::class, 'The transaction has not yet been signed. Run `sign` first, or use '
            . '`signAndSend` instead.', fn () => $tx->send());
        $tx->signAndSend();
        $this->assertSame(self::INCLUSION_FEE + self::ENFORCED_FEE, $this->requestedTransaction(4)->getFee());
    }

    // Restore

    public function testARestoreKeepsTheSignedEntriesOnTheNewSequenceNumber(): void
    {
        $tx = $this->build([$this->entry(self::ARMS['ADDRESS_V2'], self::WALLET_ID)],
            $this->latestLedger(), $this->enforcedSimulation(restorePreamble: true),
            $this->accountResponse(10), $this->simulation(self::RECORDED_FEE, []), ...[...$this->submission(),
                $this->accountResponse(11), $this->enforcedSimulation(), ...$this->submission()]);
        $tx->signAuthEntriesFor(self::WALLET_ID, $this->low);
        $signedAuth = $this->encodedAuthOf($tx->tx);

        $tx->signAndSend();

        $this->assertSame([...self::BUILD_REQUESTS, 'getLatestLedger', 'simulateTransaction',
            'getLedgerEntries', 'simulateTransaction', 'sendTransaction', 'getTransaction',
            'getLedgerEntries', 'simulateTransaction', 'sendTransaction', 'getTransaction'], $this->requestedMethods());
        foreach ([9, 10] as $index) {
            $transaction = $this->requestedTransaction($index);
            $this->assertSame('12', $transaction->getSequenceNumber()->toString());
            $this->assertSame($signedAuth, $this->encodedAuthOf($transaction));
        }
    }

    #[DataProvider('forceValues')]
    public function testAnOpenRestoreIsNoSuccessfulSimulation(bool $force): void
    {
        $tx = $this->build([$this->entry(self::ARMS['ADDRESS_V2'], self::WALLET_ID)],
            $this->latestLedger(), $this->enforcedSimulation(restorePreamble: true), $this->enforcedSimulation());
        $tx->signAuthEntriesFor(self::WALLET_ID, $this->low);
        $tx->simulate(restore: false);

        try {
            $tx->sign(force: $force);
            $this->fail('Expected the open restore');
        } catch (SorobanRestoreRequiredException) {
            $this->assertNull($tx->signed);
        }

        $tx->simulate(restore: false);
        $tx->sign(force: $force);
        $this->assertNotNull($tx->signed);
    }

    // Helpers

    /**
     * Builds a token call whose first simulation returns the given entries. The later responses
     * serve the requests of the test in order.
     *
     * @param array<SorobanAuthorizationEntry> $entries
     */
    private function build(array $entries, Response|Closure|Exception ...$laterResponses): AssembledTransaction
    {
        $this->history = [];
        // A read-only client does not load its source account.
        $stack = HandlerStack::create(new MockHandler([...($this->readOnly ? [] : [$this->accountResponse(9)]),
            $this->simulation(self::RECORDED_FEE, $entries), ...$laterResponses]));
        $stack->push(Middleware::history($this->history));
        return AssembledTransaction::build(new AssembledTransactionOptions(
            clientOptions: new ClientOptions(sourceAccountKeyPair: $this->source, contractId: self::TOKEN_ID,
                network: $this->network, rpcUrl: self::RPC_URL,
                server: new SorobanServer(self::RPC_URL, new Client(['handler' => $stack]))),
            methodOptions: new MethodOptions(fee: self::INCLUSION_FEE), method: 'transfer', arguments: [],
            readOnly: $this->readOnly));
    }

    /**
     * @param array<SorobanDelegateSignature> $delegates
     */
    private function entry(int $arm, string $address, ?XdrSCVal $signature = null, int $expiration = 0,
                           array $delegates = []): SorobanAuthorizationEntry
    {
        $credentials = new SorobanAddressCredentials(Address::fromStrKey($address), 7, $expiration,
            $signature ?? XdrSCVal::forVoid());
        return new SorobanAuthorizationEntry(
            match ($arm) {
                self::ARMS['ADDRESS'] => SorobanCredentials::forAddressCredentialsLegacy($credentials),
                self::ARMS['ADDRESS_V2'] => SorobanCredentials::forAddressCredentialsV2($credentials),
                self::ARMS['ADDRESS_WITH_DELEGATES'] => SorobanCredentials::forAddressWithDelegates(
                    new SorobanAddressCredentialsWithDelegates($credentials, $delegates)),
            },
            $this->invocation());
    }

    private function invocation(): SorobanAuthorizedInvocation
    {
        return new SorobanAuthorizedInvocation(SorobanAuthorizedFunction::forContractFunction(
            Address::fromContractId(self::TOKEN_ID), 'transfer'));
    }

    /**
     * @param array<SorobanDelegateSignature> $nested
     */
    private function delegate(string $address, ?XdrSCVal $signature = null, array $nested = []): SorobanDelegateSignature
    {
        return new SorobanDelegateSignature(Address::fromStrKey($address)->toXdr(), $signature, $nested);
    }

    private function accountSignature(KeyPair $signer): XdrSCVal
    {
        return XdrSCVal::forVec([(new AccountEd25519Signature($signer->getPublicKey(), str_repeat("\x05", 64)))->toXdrSCVal()]);
    }

    /**
     * Asserts that the value is the account signature of exactly these signers in this order, each
     * verified against the payload of the entry; without signers, that the node is unsigned.
     *
     * @param array<KeyPair> $signers
     */
    private function assertSignedBy(array $signers, ?XdrSCVal $value, SorobanAuthorizationEntry $entry): void
    {
        $this->assertNotNull($value);
        $payload = Hash::generate($entry->buildPreimage($this->network)->encode());
        $expected = $signers === [] ? XdrSCVal::forVoid() : XdrSCVal::forVec(array_map(
            fn (KeyPair $signer) => (new AccountEd25519Signature($signer->getPublicKey(), $signer->sign($payload)))->toXdrSCVal(),
            $signers));
        $this->assertSame($expected->toBase64Xdr(), $value->toBase64Xdr());
    }

    /**
     * @param class-string<\Throwable> $class
     */
    private function assertThrows(string $class, string $message, Closure $call, string $label = ''): void
    {
        try {
            $call();
        } catch (\Throwable $e) {
            $this->assertSame([$class, $message], [get_class($e), $e->getMessage()], $label);
            return;
        }
        $this->fail("Expected $class: $message $label");
    }

    /** @return array<SorobanAuthorizationEntry> */
    private function authOf(?Transaction $transaction): array
    {
        $operation = $transaction?->getOperations()[0];
        $this->assertInstanceOf(InvokeHostFunctionOperation::class, $operation);
        return $operation->auth;
    }

    /** @return array<string> */
    private function encodedAuthOf(?Transaction $transaction): array
    {
        return array_map(fn (SorobanAuthorizationEntry $entry) => $entry->toBase64Xdr(), $this->authOf($transaction));
    }

    /** @return array<string> */
    private function requestedMethods(): array
    {
        return array_map(fn (array $exchange) => json_decode((string)$exchange['request']->getBody(), true)['method'],
            $this->history);
    }

    private function requestedTransaction(int $index): Transaction
    {
        return $this->transactionOf($this->history[$index]['request']);
    }

    private function transactionOf(RequestInterface $request): Transaction
    {
        $body = json_decode((string)$request->getBody(), true);
        $transaction = Transaction::fromEnvelopeBase64XdrString($body['params']['transaction']);
        $this->assertInstanceOf(Transaction::class, $transaction);
        return $transaction;
    }

    /** @param array<string, mixed> $result */
    private function rpcResult(array $result): Response
    {
        return new Response(200, [], (string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result]));
    }

    private function latestLedger(): Response
    {
        return $this->rpcResult(['id' => str_repeat('a', 64), 'sequence' => self::LATEST_LEDGER, 'protocolVersion' => 27]);
    }

    /** @param array<SorobanAuthorizationEntry> $entries */
    private function simulation(int $resourceFee, array $entries, bool $restorePreamble = false): Response
    {
        $data = (new XdrSorobanTransactionData(new XdrSorobanTransactionDataExt(0),
            new XdrSorobanResources(new XdrLedgerFootprint([], [XdrLedgerKey::forContractCode(str_repeat("\x01", 32))]), 0, 0, 0),
            $resourceFee))->toBase64Xdr();
        $result = [
            'minResourceFee' => (string)$resourceFee,
            'latestLedger' => self::LATEST_LEDGER,
            'transactionData' => $data,
            'results' => [['auth' => array_map(fn (SorobanAuthorizationEntry $entry) => $entry->toBase64Xdr(), $entries),
                'xdr' => XdrSCVal::forVoid()->toBase64Xdr()]],
        ];
        if ($restorePreamble) {
            $result['restorePreamble'] = ['transactionData' => $data, 'minResourceFee' => (string)$resourceFee];
        }
        return $this->rpcResult($result);
    }

    /**
     * A successful simulation that returns the entries of the requested transaction, as the RPC
     * server does when it enforces them.
     */
    private function enforcedSimulation(bool $restorePreamble = false): Closure
    {
        return fn (RequestInterface $request): Response => $this->simulation(self::ENFORCED_FEE,
            $this->authOf($this->transactionOf($request)), $restorePreamble);
    }

    /** @return array<Response> an accepted submission and its success */
    private function submission(): array
    {
        return [
            $this->rpcResult(['status' => 'PENDING', 'hash' => str_repeat('ab', 32), 'latestLedger' => self::LATEST_LEDGER,
                'latestLedgerCloseTime' => '1700000000']),
            $this->rpcResult(['status' => GetTransactionResponse::STATUS_SUCCESS, 'latestLedger' => self::LATEST_LEDGER,
                'latestLedgerCloseTime' => '1700000001', 'oldestLedger' => 1, 'oldestLedgerCloseTime' => '1600000000']),
        ];
    }

    private function accountResponse(int $sequence): Response
    {
        $entryData = new XdrLedgerEntryData(XdrLedgerEntryType::ACCOUNT());
        $entryData->account = new XdrAccountEntry(
            accountID: new XdrAccountID($this->source->getAccountId()),
            balance: new BigInteger(100000000),
            seqNum: new XdrSequenceNumber(new BigInteger($sequence)),
            numSubEntries: 0,
            flags: 0,
            homeDomain: '',
            thresholds: "\x01\x00\x00\x00",
            signers: [],
            ext: new XdrAccountEntryExt(0),
        );
        return $this->rpcResult([
            'entries' => [['key' => 'AAAAAA==', 'xdr' => $entryData->toBase64Xdr(), 'lastModifiedLedgerSeq' => 1000]],
            'latestLedger' => self::LATEST_LEDGER,
        ]);
    }
}
