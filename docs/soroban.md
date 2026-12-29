# Soroban Smart Contracts

Deploy and interact with Soroban smart contracts using the Stellar PHP SDK.

**Protocol details**: [Soroban Documentation](https://developers.stellar.org/docs/smart-contracts)

## Quick Start

Install WASM, deploy a contract, and call a method in one go.

```php
<?php

use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Contract\ClientOptions;
use Soneso\StellarSDK\Soroban\Contract\DeployRequest;
use Soneso\StellarSDK\Soroban\Contract\InstallRequest;
use Soneso\StellarSDK\Soroban\Contract\SorobanClient;
use Soneso\StellarSDK\Xdr\XdrSCVal;

$keyPair = KeyPair::fromSeed('SXXX...');
$rpcUrl = 'https://soroban-testnet.stellar.org';

// 1. Install WASM
$wasmHash = SorobanClient::install(new InstallRequest(
    wasmBytes: file_get_contents('hello.wasm'),
    rpcUrl: $rpcUrl,
    network: Network::testnet(),
    sourceAccountKeyPair: $keyPair
));

// 2. Deploy
$client = SorobanClient::deploy(new DeployRequest(
    rpcUrl: $rpcUrl,
    network: Network::testnet(),
    sourceAccountKeyPair: $keyPair,
    wasmHash: $wasmHash
));

// 3. Invoke
$result = $client->invokeMethod('hello', [XdrSCVal::forSymbol('World')]);
echo $result->vec[0]->sym . ', ' . $result->vec[1]->sym; // Hello, World
```

## SorobanServer

Direct communication with Soroban RPC nodes for low-level operations.

### Connecting to RPC

Connect to a Soroban RPC node to send requests and receive responses. The constructor takes an optional Guzzle `Client` as its second argument for timeouts, proxies, and middleware, and creates its own client without one.

```php
<?php
use Soneso\StellarSDK\Soroban\SorobanServer;
use Psr\Log\LoggerInterface;

$server = new SorobanServer('https://soroban-testnet.stellar.org');

// Optional: enable debug logging with any PSR-3 logger
// $server->setLogger($yourLogger);
```

### Health Check

Verify the RPC node is operational before making requests.

```php
<?php
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\Soroban\Responses\GetHealthResponse;

$server = new SorobanServer('https://soroban-testnet.stellar.org');

$health = $server->getHealth();
if ($health->status === GetHealthResponse::HEALTHY) {
    echo "Node healthy\n";
}
```

### Network Information

Get network passphrase and protocol version.

```php
<?php
use Soneso\StellarSDK\Soroban\SorobanServer;

$server = new SorobanServer('https://soroban-testnet.stellar.org');

$network = $server->getNetwork();
echo "Passphrase: {$network->passphrase}\n";
echo "Protocol version: {$network->protocolVersion}\n";
```

### Latest Ledger

Get the current ledger sequence for transaction timing.

```php
<?php
use Soneso\StellarSDK\Soroban\SorobanServer;

$server = new SorobanServer('https://soroban-testnet.stellar.org');

$ledger = $server->getLatestLedger();
echo "Sequence: {$ledger->sequence}\n";
```

### Account Data

Load account information (needed for transaction building).

```php
<?php
use Soneso\StellarSDK\Soroban\SorobanServer;

$server = new SorobanServer('https://soroban-testnet.stellar.org');

// getAccount() returns null when the account does not exist on the network
$account = $server->getAccount('GB3ARMCOZUG5BFMVS7WWR5AAV42FVQDLRCUOJRN5MDGSXMKUTSFF3VMX');
if ($account !== null) {
    echo "Sequence: {$account->getSequenceNumber()}\n";
}
```

### Contract Data

Read persistent or temporary data stored by a contract. Pass the contract as its `C...` strkey or as its 64-character hex id. The key must not be a muxed account (`M...`) or muxed contract (`W...`) address or hold one at any depth inside its vectors and maps. Both checks throw `InvalidArgumentException` before any request.

```php
<?php
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\Xdr\XdrContractDataDurability;
use Soneso\StellarSDK\Xdr\XdrSCVal;

$server = new SorobanServer('https://soroban-testnet.stellar.org');

$entry = $server->getContractData(
    contractId: 'CA3D5KRYM6CB7OWQ6TWYRR3Z4T7GNZLKERYNZGGA5SOAOPIFY6YQGAXE',
    key: XdrSCVal::forSymbol('counter'),
    durability: XdrContractDataDurability::PERSISTENT()
);

if ($entry !== null) {
    echo "Value: " . $entry->getLedgerEntryDataXdr()->contractData->val->u32 . "\n";
}
```

### Contract Info

Load contract specification and metadata.

```php
<?php
use Soneso\StellarSDK\Soroban\SorobanServer;

$server = new SorobanServer('https://soroban-testnet.stellar.org');

// By contract ID
$info = $server->loadContractInfoForContractId('CA3D5KRYM6CB7OWQ6TWYRR3Z4T7GNZLKERYNZGGA5SOAOPIFY6YQGAXE');
if ($info !== null) {
    echo "Spec entries: " . count($info->specEntries) . "\n";
}

// By WASM ID (hash of uploaded code)
$info = $server->loadContractInfoForWasmId($wasmId);
```

### Get Ledger Entries

Query raw ledger entries by their keys. Use when you need direct access to ledger state data.

```php
<?php
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\Xdr\XdrLedgerEntryType;
use Soneso\StellarSDK\Xdr\XdrLedgerKey;
use Soneso\StellarSDK\Xdr\XdrLedgerKeyContractCode;

$server = new SorobanServer('https://soroban-testnet.stellar.org');

// Build ledger key for contract code
$ledgerKey = new XdrLedgerKey(XdrLedgerEntryType::CONTRACT_CODE());
$ledgerKey->contractCode = new XdrLedgerKeyContractCode(hex2bin($wasmId));

// Request ledger entries
$response = $server->getLedgerEntries([$ledgerKey->toBase64Xdr()]);

foreach ($response->entries as $entry) {
    echo "Ledger: " . $entry->lastModifiedLedgerSeq . "\n";
}
```

### Load Contract Code

Helper methods to load contract bytecode from the network. An instance created from a CAP-85
external reference resolves automatically; a Stellar asset contract has no wasm, so it
yields `null`.

```php
<?php
use Soneso\StellarSDK\Soroban\SorobanServer;

$server = new SorobanServer('https://soroban-testnet.stellar.org');

// By contract ID
$contractCodeEntry = $server->loadContractCodeForContractId('CA3D5KRYM6CB7OWQ6TWYRR3Z4T7GNZLKERYNZGGA5SOAOPIFY6YQGAXE');
if ($contractCodeEntry !== null) {
    $bytecode = $contractCodeEntry->code->value;
    echo "Code size: " . strlen($bytecode) . " bytes\n";
}

// By WASM ID
$contractCodeEntry = $server->loadContractCodeForWasmId($wasmId);
```

### External Reference Executables (CAP-85)

From Protocol 28 on, a contract can be created from an external reference: instead of
carrying its own wasm hash, the instance names an owner contract and a tag, and the owner
holds a persistent contract data entry under that tag whose value is the 32-byte hash of an
already uploaded wasm. `loadContractCodeForContractId()` and `loadContractInfoForContractId()`
resolve such instances without any extra step. To resolve a reference directly, use
`loadWasmIdForExternalRef()`:

```php
<?php
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\Xdr\XdrContractDataDurability;
use Soneso\StellarSDK\Xdr\XdrContractExecutableType;
use Soneso\StellarSDK\Xdr\XdrSCVal;

$server = new SorobanServer('https://soroban-testnet.stellar.org');

// A contract's executable lives on its instance entry, which is always persistent.
$entry = $server->getContractData(
    contractId: 'CA3D5KRYM6CB7OWQ6TWYRR3Z4T7GNZLKERYNZGGA5SOAOPIFY6YQGAXE',
    key: XdrSCVal::forLedgerKeyContractInstance(),
    durability: XdrContractDataDurability::PERSISTENT()
);

$executable = $entry?->getLedgerEntryDataXdr()->contractData?->val->instance?->executable;
if ($executable !== null
    && $executable->type->value === XdrContractExecutableType::CONTRACT_EXECUTABLE_EXTERNAL_REF
    && $executable->externalRef !== null) {
    // The tag entry on the owner contract holds the wasm hash the instance runs.
    $wasmId = $server->loadWasmIdForExternalRef($executable->externalRef);
    if ($wasmId !== null) {
        $codeEntry = $server->loadContractCodeForWasmId($wasmId);
    }
}
```

`loadWasmIdForExternalRef()` returns the hex-encoded wasm id, or `null` if the owner has no
entry under the tag. It throws `InvalidArgumentException` if the reference's owner is not a
contract address or the tag entry does not hold a 32-byte wasm hash. The owner contract is
read, never invoked.

To deploy a contract from an external reference, see "Create Contract from an External
Reference (Protocol 28)" further down.

## SorobanClient

High-level API for contract interaction.

### Creating a Client

Set up a SorobanClient instance for interacting with a specific contract.

```php
<?php

use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Contract\ClientOptions;
use Soneso\StellarSDK\Soroban\Contract\SorobanClient;

$client = SorobanClient::forClientOptions(new ClientOptions(
    sourceAccountKeyPair: KeyPair::fromSeed('SXXX...'),
    contractId: 'CA3D5KRYM6CB7OWQ6TWYRR3Z4T7GNZLKERYNZGGA5SOAOPIFY6YQGAXE',
    network: Network::testnet(),
    rpcUrl: 'https://soroban-testnet.stellar.org'
));

$methodNames = $client->getMethodNames();
$spec = $client->getContractSpec();
```

### Invoking Methods

Call contract functions to read data or submit state changes.

```php
<?php

use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Contract\ClientOptions;
use Soneso\StellarSDK\Soroban\Contract\MethodOptions;
use Soneso\StellarSDK\Soroban\Contract\SorobanClient;
use Soneso\StellarSDK\Xdr\XdrSCVal;

$client = SorobanClient::forClientOptions(new ClientOptions(
    sourceAccountKeyPair: KeyPair::fromSeed('SXXX...'),
    contractId: 'CA3D5KRYM6CB7OWQ6TWYRR3Z4T7GNZLKERYNZGGA5SOAOPIFY6YQGAXE',
    network: Network::testnet(),
    rpcUrl: 'https://soroban-testnet.stellar.org'
));

// Read-only (returns simulation result)
$balance = $client->invokeMethod('balance', [
    Address::fromAccountId('GB3ARMCOZUG5BFMVS7WWR5AAV42FVQDLRCUOJRN5MDGSXMKUTSFF3VMX')->toXdrSCVal()
]);

// Write (auto-signs and submits)
$result = $client->invokeMethod('transfer', [
    Address::fromAccountId('GAS352EOY437UJGADYGB4BQDMQ6YYMPP6C4XUZA2H5CDDRUSGYIKEQOJ')->toXdrSCVal(), // from
    Address::fromAccountId('GB342ZKLPOH2VP2N5IUFKJ7E7LBGH5AY2FAI2I7MFPEAGFZCDVPFIHXC')->toXdrSCVal(), // to
    XdrSCVal::forI128BigInt(1000)
]);

// Custom options
$methodOptions = new MethodOptions(
    fee: 10000,
    timeoutInSeconds: 30,
    restore: true  // Auto-restore expired state
);
$result = $client->invokeMethod('expensive_op', [], methodOptions: $methodOptions);
```

## Stellar Asset Contracts (SAC)

Every classic asset, the native asset included, has a Stellar Asset Contract: the built-in token contract that lets Soroban contracts and accounts move the asset. Its contract id derives from the asset and the network, so you know it without a lookup. `SACClient` wraps the contract with typed calls. Amounts are i128 base units: a SAC has 7 decimals, so 1 unit of the asset is 10,000,000 base units.

### Opening a SAC Client

`Asset::getContractId()` returns the contract id ("C...") of an asset's SAC on a network. `SACClient::forAsset()` opens the client from the asset, and `SACClient::forContractId()` from an id you already have. Neither sends a request, because the client carries the contract spec.

```php
<?php

use Soneso\StellarSDK\Asset;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Contract\SACClient;

$keyPair = KeyPair::fromSeed('SXXX...');
$rpcUrl = 'https://soroban-testnet.stellar.org';
$asset = Asset::createNonNativeAsset('TESTASSET', 'GDUKMGUGDZQK6YHYA5Z6AY2G4XDSZPSZ3SW5UN3ARVMO6QSRDWP5YLEX');

echo $asset->getContractId(Network::testnet()) . PHP_EOL;
// CBEFNXB7GMEO2PKBCOSKRUQBDWAH4PVA2RIREKPV335KM7MBK2HRLRGB

$sac = SACClient::forAsset($asset, $keyPair, Network::testnet(), $rpcUrl);

// The same contract, opened by its id
$sac = SACClient::forContractId(
    'CBEFNXB7GMEO2PKBCOSKRUQBDWAH4PVA2RIREKPV335KM7MBK2HRLRGB',
    $keyPair,
    Network::testnet(),
    $rpcUrl
);
```

The id differs per network: on the public network, call `getContractId(Network::public())`. A liquidity pool share has no SAC, so `getContractId()` throws a `RuntimeException` for one. `SorobanClient::forClientOptions()` also opens a SAC by its id. For the functions without a typed method, such as `allowance` or `approve`, use `$sac->getSorobanClient()`.

### Read-Only Client

Reads need no keypair. `SACClient::readOnlyForAsset()` and `SACClient::readOnlyForContractId()` build their transactions for the placeholder source account `SACClient::READ_ONLY_SOURCE_ACCOUNT_ID`, and simulation needs no account entry for it.

```php
<?php

use Soneso\StellarSDK\Asset;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Contract\SACClient;

$xlm = SACClient::readOnlyForAsset(Asset::native(), Network::testnet(), 'https://soroban-testnet.stellar.org');

echo $xlm->getContractId() . PHP_EOL; // CDLZFC3SYJYDZT7K67VZ75HPJVIEUVNIXF47ZG2FB2RMQQVU2HHGCYSC
echo $xlm->decimals() . PHP_EOL;      // 7
echo $xlm->name() . PHP_EOL;          // native
echo $xlm->symbol() . PHP_EOL;        // native

$balance = $xlm->balance(Address::fromAccountId('GB3ARMCOZUG5BFMVS7WWR5AAV42FVQDLRCUOJRN5MDGSXMKUTSFF3VMX'));
echo gmp_strval($balance) . PHP_EOL;
```

For an issued asset, `name()` returns `CODE:ISSUER` and `symbol()` the asset code.

A read-only client can build a transfer, but it can't sign one: `sign()` and `signAndSend()` throw an `Exception` that names the placeholder account, and `transferAndSend()` throws before any request. Reads never restore archived state, on any client. When ledger entries a read needs are archived, the read throws a `RuntimeException` naming the contract and the function. To restore them, invoke the function through `getSorobanClient()` of a client opened with a funded account's keypair; `MethodOptions` restores archived state by default.

### Reading a Balance

`balance()` takes an account (G...) or contract (C...) address and returns the balance in base units as `GMP`. A contract without a balance reads 0. A missing account or trustline is not a zero balance: the read throws a `SorobanSimulationException`. Its `getReportedContractError()` returns the contract error, whose code is 6 for a missing account and 13 for a missing trustline.

```php
<?php

use Soneso\StellarSDK\Asset;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Contract\SACClient;
use Soneso\StellarSDK\Soroban\Exceptions\SorobanSimulationException;

$sac = SACClient::readOnlyForAsset(
    Asset::createNonNativeAsset('TESTASSET', 'GDUKMGUGDZQK6YHYA5Z6AY2G4XDSZPSZ3SW5UN3ARVMO6QSRDWP5YLEX'),
    Network::testnet(),
    'https://soroban-testnet.stellar.org'
);

// The holder arrives at runtime, so the read can fail
$holderId = 'GB3ARMCOZUG5BFMVS7WWR5AAV42FVQDLRCUOJRN5MDGSXMKUTSFF3VMX';

try {
    $balance = $sac->balance(Address::fromAccountId($holderId));
    echo gmp_strval($balance) . PHP_EOL; // 125000000 is 12.5 units
} catch (\InvalidArgumentException $e) {
    echo "Not a balance holder: {$e->getMessage()}\n";
} catch (\Exception $e) {
    $code = $e instanceof SorobanSimulationException ? $e->getReportedContractError()?->getCode() : null;
    if ($code === 6) {
        echo "The account does not exist\n";
    } elseif ($code === 13) {
        echo "The account has no trustline for the asset\n";
    } else {
        echo "Balance read failed: {$e->getMessage()}\n";
    }
}

// A contract holder
$poolBalance = $sac->balance(Address::fromContractId('CA3D5KRYM6CB7OWQ6TWYRR3Z4T7GNZLKERYNZGGA5SOAOPIFY6YQGAXE'));
```

Balances belong to the base account, so a muxed holder is rejected before any request. `balance()` throws an `InvalidArgumentException` for an M... or W... address, and the message names the base account or contract to query. `MuxedAccount::fromAccountId($muxedId)->getEd25519AccountId()` returns the base account of an M... address.

### Sending a Transfer

`SACClient::toBaseUnits()` converts a decimal amount such as `'12.5'` to base units. It accepts digits with at most 7 fractional digits up to `17014118346046923173168730371588.4105727`, the largest i128 amount, and throws an `InvalidArgumentException` for anything else, including a larger value. `transfer()` and `transferAndSend()` take the amount in base units as `GMP`, `int`, or a string of digits.

`transferAndSend()` sends from the client's source account, signs, submits, and waits for the result:

```php
<?php

use Soneso\StellarSDK\Asset;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Contract\SACClient;

$sac = SACClient::forAsset(
    Asset::createNonNativeAsset('TESTASSET', 'GDUKMGUGDZQK6YHYA5Z6AY2G4XDSZPSZ3SW5UN3ARVMO6QSRDWP5YLEX'),
    KeyPair::fromSeed('SXXX...'),
    Network::testnet(),
    'https://soroban-testnet.stellar.org'
);

$amount = SACClient::toBaseUnits('12.5'); // 125000000

$response = $sac->transferAndSend(
    Address::fromAccountId('GB3ARMCOZUG5BFMVS7WWR5AAV42FVQDLRCUOJRN5MDGSXMKUTSFF3VMX'),
    $amount
);
echo $response->txHash . PHP_EOL;
```

A failed transaction throws an `Exception` with the result XDR.

The recipient can also be a muxed account (M...) or, on protocol 30 and later, a muxed contract (W...). The contract credits the base address, and the transfer event carries the muxed id as `to_muxed_id`. `transfer()` returns the simulated `AssembledTransaction`; with the source account as sender, `signAndSend()` submits it:

```php
<?php

use Soneso\StellarSDK\Asset;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\MuxedAccount;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Contract\SACClient;
use Soneso\StellarSDK\Xdr\XdrContractEvent;

$keyPair = KeyPair::fromSeed('SXXX...');
$sac = SACClient::forAsset(
    Asset::createNonNativeAsset('TESTASSET', 'GDUKMGUGDZQK6YHYA5Z6AY2G4XDSZPSZ3SW5UN3ARVMO6QSRDWP5YLEX'),
    $keyPair,
    Network::testnet(),
    'https://soroban-testnet.stellar.org'
);

// Customer 4242 of an exchange account
$muxedId = (new MuxedAccount('GB3ARMCOZUG5BFMVS7WWR5AAV42FVQDLRCUOJRN5MDGSXMKUTSFF3VMX', 4242))->getAccountId();

$tx = $sac->transfer(
    Address::fromAccountId($keyPair->getAccountId()),
    Address::fromMuxedAccountId($muxedId),
    SACClient::toBaseUnits('25')
);
$response = $tx->signAndSend();

// Events of the first (and only) operation
$eventsXdr = $response->getEvents()?->contractEventsXdr[0] ?? [];
foreach ($eventsXdr as $eventXdr) {
    $body = XdrContractEvent::fromBase64Xdr($eventXdr)->body->v0;
    if ($body !== null && ($body->topics[0]->sym ?? null) === 'transfer') {
        $data = $body->data->toNative(); // ['amount' => GMP, 'to_muxed_id' => int]
        echo $data['to_muxed_id'] . PHP_EOL; // 4242
    }
}
```

`transfer()` and `transferAndSend()` check the amount and the addresses before any request: a decimal string, a negative amount, or one above 2^127 - 1 throws an `InvalidArgumentException`.

### Transfers Authorized by Another Account

A transfer needs the authorization of its sender (`from`). When the sender is an account (G...) other than the source account, the sender signs its authorization entry and the source account submits. `needsNonInvokerSigningBy()` lists the accounts that still have to sign. See [Authorization](#authorization) for remote signing.

```php
<?php

use Soneso\StellarSDK\Asset;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Contract\SACClient;

$alice = KeyPair::fromSeed('SALICE...'); // submits and pays the fee
$bob = KeyPair::fromSeed('SBOB...');     // sends the tokens

$sac = SACClient::forAsset(
    Asset::createNonNativeAsset('TESTASSET', 'GDUKMGUGDZQK6YHYA5Z6AY2G4XDSZPSZ3SW5UN3ARVMO6QSRDWP5YLEX'),
    $alice,
    Network::testnet(),
    'https://soroban-testnet.stellar.org'
);

$tx = $sac->transfer(
    Address::fromAccountId($bob->getAccountId()),
    Address::fromAccountId('GB3ARMCOZUG5BFMVS7WWR5AAV42FVQDLRCUOJRN5MDGSXMKUTSFF3VMX'),
    SACClient::toBaseUnits('10.5')
);

print_r($tx->needsNonInvokerSigningBy()); // [Bob's account id]

$tx->signAuthEntries(signerKeyPair: $bob);
$response = $tx->signAndSend();
```

When the sender is a smart wallet (a contract account, `C...`), the wallet's contract checks the signature. Name the wallet and the key pair of its signer:

```php
$amount = SACClient::toBaseUnits('10.5');
$tx = $sac->transfer(Address::fromContractId($walletId), $recipient, $amount);
$tx->signAuthEntriesFor($walletId, $signerKeyPair);
$response = $tx->signAndSend();
```

If the wallet needs several signatures, call `signAuthEntriesFor()` once for each key pair. `signAndSend()` simulates the call again before it sends it, because the first simulation does not run the wallet's signature check. If you use `sign()` and `send()` instead of `signAndSend()`, call `simulate()` after `signAuthEntriesFor()`.

A key pair signs in the form that Stellar accounts use, a list of public keys with their signatures. If the wallet's contract checks another form, pass a callback that returns the signature in that form. The source code or the documentation of the wallet's contract shows it.

The signature can also arrive in a later request, for example from a passkey in the browser. In the first request, the callback only hands out the hash to sign. Send the hash to the signer and store the unsigned authorization entry:

```php
$validUntilLedger = $server->getLatestLedger()->getSequence() + 720; // about one hour; after that, start again with a new hash
$tx = $sac->transfer(Address::fromContractId($walletId), $recipient, $amount);
$tx->signAuthEntriesFor($walletId, function (string $payload) use (&$hash): XdrSCVal {
    $hash = $payload; // 32 bytes, the challenge for the browser
    return XdrSCVal::forVoid(); // no signature yet
}, $validUntilLedger);
$entry = $tx->tx->getOperations()[0]->getAuth()[0]->toBase64Xdr(); // store it with $validUntilLedger and the transfer's arguments
```

The second request builds the same transfer again, takes over the stored entry, and adds the signature:

```php
$tx = $sac->transfer(Address::fromContractId($walletId), $recipient, $amount);
$tx->tx->setSorobanAuth([SorobanAuthorizationEntry::fromBase64Xdr($entry)]);
// $walletSignature: an XdrSCVal in the form that the wallet's contract checks
$tx->signAuthEntriesFor($walletId, fn (): XdrSCVal => $walletSignature, $validUntilLedger);
$response = $tx->signAndSend();
```

Use the same entry, `$validUntilLedger`, and transfer arguments in both requests. Otherwise the hash is another one, and the wallet refuses the signature.

An issued asset's SAC is deployed once per network before its first use; see [Deploy Stellar Asset Contract (SAC)](#deploy-stellar-asset-contract-sac). The native asset's SAC exists on every network.

## Installing and Deploying

Put your contract on the network. Install uploads the WASM bytecode once; deploy creates contract instances from that code.

### Installation

Upload WASM bytecode (do once per contract version):

```php
<?php

use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Contract\InstallRequest;
use Soneso\StellarSDK\Soroban\Contract\SorobanClient;

$wasmHash = SorobanClient::install(new InstallRequest(
    wasmBytes: file_get_contents('contract.wasm'),
    rpcUrl: 'https://soroban-testnet.stellar.org',
    network: Network::testnet(),
    sourceAccountKeyPair: KeyPair::fromSeed('SXXX...')
));

// Returns existing hash if already installed (use force: true to re-install)
```

### Deployment

Create contract instance from installed WASM:

```php
<?php

use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Contract\DeployRequest;
use Soneso\StellarSDK\Soroban\Contract\SorobanClient;
use Soneso\StellarSDK\Xdr\XdrSCVal;

// Basic deployment
$client = SorobanClient::deploy(new DeployRequest(
    rpcUrl: 'https://soroban-testnet.stellar.org',
    network: Network::testnet(),
    sourceAccountKeyPair: KeyPair::fromSeed('SXXX...'),
    wasmHash: $wasmHash
));

// With constructor (protocol 22+)
$client = SorobanClient::deploy(new DeployRequest(
    rpcUrl: 'https://soroban-testnet.stellar.org',
    network: Network::testnet(),
    sourceAccountKeyPair: KeyPair::fromSeed('SXXX...'),
    wasmHash: $wasmHash,
    constructorArgs: [XdrSCVal::forSymbol('MyToken'), XdrSCVal::forU32(8)]
));
```

### Deployment from an External Reference (Protocol 28)

Create a contract instance that runs the wasm named by a CAP-85 external reference:
the owner contract holds a persistent entry under a tag, and its value is the hash of
the wasm the instance runs. There is no install step; the owner already holds the tag
entry. The reference is resolved before the transaction is built, so an unresolvable
reference fails with a message naming the owner and the tag.

```php
<?php

use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Contract\DeployFromExternalRefRequest;
use Soneso\StellarSDK\Soroban\Contract\SorobanClient;

$client = SorobanClient::deployFromExternalRef(new DeployFromExternalRefRequest(
    rpcUrl: 'https://soroban-testnet.stellar.org',
    network: Network::testnet(),
    sourceAccountKeyPair: KeyPair::fromSeed('SXXX...'),
    executableOwner: Address::fromContractId('CA3D5KRYM6CB7OWQ6TWYRR3Z4T7GNZLKERYNZGGA5SOAOPIFY6YQGAXE'),
    tag: 'token-v1'  // Tag of the executable entry on the owner; matched byte for byte
));
```

`constructorArgs` and `salt` work as in `DeployRequest`; the create operation uses the
`CREATE_CONTRACT_V2` host function form with an empty constructor-argument vector when
`constructorArgs` is not given, as `deploy()` does. The contract spec is loaded
from the resolved wasm before submission and the returned client is ready to invoke.

### Deriving a Contract Id Before Deploying

`Address::deriveContractId()` returns the contract id ("C...") a deployment by a given
deployer with a given salt creates on a given network. The id derives from the
deployer, the salt and the network only; the executable (wasm hash, external reference
or Stellar asset) does not enter the derivation. Use it when the address is needed
before the deployment, for example in constructor arguments of another contract.

```php
<?php

use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Address;

$deployer = Address::fromAccountId('GBYC2T4GYXFCMZVJQATGL3475PASGITLBLWNLQ63B4U2D4ATO5X67XML');
$salt = random_bytes(32);

$futureContractId = Address::deriveContractId($deployer, $salt, Network::testnet());
```

## AssembledTransaction

Fine-grained control over the transaction lifecycle. Use `buildInvokeMethodTx()` instead of `invokeMethod()` when you need to inspect simulation results, change the transaction before its simulation, or handle multi-signature workflows.

### Building Without Submitting

Build a transaction to inspect it before submission.

```php
<?php
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Contract\ClientOptions;
use Soneso\StellarSDK\Soroban\Contract\SorobanClient;
use Soneso\StellarSDK\Xdr\XdrSCVal;

$client = SorobanClient::forClientOptions(new ClientOptions(
    sourceAccountKeyPair: KeyPair::fromSeed('SXXX...'),
    contractId: 'CA3D5KRYM6CB7OWQ6TWYRR3Z4T7GNZLKERYNZGGA5SOAOPIFY6YQGAXE',
    network: Network::testnet(),
    rpcUrl: 'https://soroban-testnet.stellar.org'
));

// Build without submitting
$tx = $client->buildInvokeMethodTx('transfer', [
    Address::fromAccountId('GAS352EOY437UJGADYGB4BQDMQ6YYMPP6C4XUZA2H5CDDRUSGYIKEQOJ')->toXdrSCVal(), // from
    Address::fromAccountId('GB342ZKLPOH2VP2N5IUFKJ7E7LBGH5AY2FAI2I7MFPEAGFZCDVPFIHXC')->toXdrSCVal(), // to
    XdrSCVal::forI128BigInt(1000)
]);
```

### Accessing Simulation Results

Get simulation data including return values and resource estimates.

```php
<?php
// Access simulation results
$simData = $tx->getSimulationData();
$returnValue = $simData->returnedValue;
$minResourceFee = $tx->simulationResponse->minResourceFee;
```

### Read-Only vs Write Calls

Check if a call is read-only (simulation only) or requires submission.

```php
<?php
if ($tx->isReadCall()) {
    // Read-only: result available from simulation
    $result = $tx->getSimulationData()->returnedValue;
} else {
    // Write: must sign and submit
    $response = $tx->signAndSend();
    $result = $response->getResultValue();
}
```

### Modifying Before Submission

Skip automatic simulation to modify the transaction before simulating, for example to set a fixed time window.

```php
<?php
use Soneso\StellarSDK\Soroban\Contract\MethodOptions;
use Soneso\StellarSDK\TimeBounds;

// Build without auto-simulation
$tx = $client->buildInvokeMethodTx(
    'my_method', 
    [], 
    methodOptions: new MethodOptions(simulate: false)
);

// Modify the raw transaction
$tx->raw->setTimeBounds(new TimeBounds($opensAt, $closesAt)); // two DateTime objects

// Now simulate and submit
$tx->simulate();
$response = $tx->signAndSend();
```

## Authorization

Handle multi-party signing for operations like swaps, escrow, and transfers that require consent from multiple accounts.

### Check Who Needs to Sign

Before submission, check which accounts need to authorize the transaction.

```php
<?php
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Contract\ClientOptions;
use Soneso\StellarSDK\Soroban\Contract\SorobanClient;
use Soneso\StellarSDK\Xdr\XdrSCVal;

$alice = KeyPair::fromSeed('SALICE...');
$bob = KeyPair::fromSeed('SBOB...');

$client = SorobanClient::forClientOptions(new ClientOptions(
    sourceAccountKeyPair: $alice,
    contractId: 'CSWAP...',
    network: Network::testnet(),
    rpcUrl: 'https://soroban-testnet.stellar.org'
));

$tx = $client->buildInvokeMethodTx('swap', [
    Address::fromAccountId($alice->getAccountId())->toXdrSCVal(),
    Address::fromAccountId($bob->getAccountId())->toXdrSCVal(),
    Address::fromContractId('CTOKEN1...')->toXdrSCVal(),
    Address::fromContractId('CTOKEN2...')->toXdrSCVal(),
    XdrSCVal::forI128BigInt(1000), // amount_a
    XdrSCVal::forI128BigInt(450),  // min_b_for_a
    XdrSCVal::forI128BigInt(500),  // amount_b
    XdrSCVal::forI128BigInt(950)   // min_a_for_b
]);

// Check who needs to sign (returns array of account IDs)
$neededSigners = $tx->needsNonInvokerSigningBy();
// e.g., ['GBOB...'] - Bob needs to authorize
```

### Local Signing

Sign auth entries when you have the private key locally.

`signAuthEntries` keeps the stored expiration once any node of an entry carries a signature. A node carries a signature when its value is neither void nor an empty vector. A conflicting `validUntilLedgerSeq` throws `InvalidArgumentException`. Entries needing the default expiration share at most one latest-ledger lookup, with an offset of 100 ledgers. It skips source-account entries and entries in which no node names the signer. The transaction's auth entries are replaced only after every matching signing step succeeds.

```php
<?php
// Sign Bob's auth entries (Bob's keypair available locally)
$tx->signAuthEntries(signerKeyPair: $bob);

// Submit (Alice signs the transaction envelope)
$response = $tx->signAndSend();
```

### Remote Signing

Sign auth entries when the private key is on another server (e.g., custody service).

```php
<?php
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\SorobanAuthorizationEntry;

// Only have Bob's public key locally
$bobPublicKey = KeyPair::fromAccountId('GBOB...');

$tx->signAuthEntries(
    signerKeyPair: $bobPublicKey,
    authorizeEntryCallback: function (
        SorobanAuthorizationEntry $entry,
        Network $network
    ): SorobanAuthorizationEntry {
        // Send to remote server for signing
        $base64Entry = $entry->toBase64Xdr();
        $signedBase64 = sendToRemoteServer($base64Entry); // Your implementation
        return SorobanAuthorizationEntry::fromBase64Xdr($signedBase64);
    }
);

// Submit after all auth entries are signed
$response = $tx->signAndSend();
```

Muxed (M..., W...) credential addresses and `forAddress` targets throw `InvalidArgumentException` before that entry's expiration write or callback. Building a delegate tree with a muxed delegate address throws `InvalidArgumentException`.

### Protocol 27 Credentials (CAP-71)

Protocol 27 adds two address-credential arms to `SorobanCredentials`:

- `ADDRESS_V2` carries the same `SorobanAddressCredentials` body as the legacy `ADDRESS` arm, but the signature payload additionally binds the credential address.
- `ADDRESS_WITH_DELEGATES` extends V2 with a tree of delegate signatures, letting additional addresses co-sign one authorization entry.

`ADDRESS_V2` is the default arm: simulation requests it, and `SorobanCredentials::forAddress()` / `forAddressCredentials()` build it. The legacy `ADDRESS` arm stays fully valid; use it on a network below protocol 27, where the newer arms invalidate the transaction — request it from simulation with `useUpgradedAuth: false` and build it with `forAddressLegacy()` / `forAddressCredentialsLegacy()`.

All signing APIs (`signAuthEntries`, `SorobanAuthorizationEntry::sign`, SEP-45) support all three arms and preserve the arm on write-back. `needsNonInvokerSigningBy` reports the address of every node whose signature is void or an empty vector, including each unsigned delegate node of a `WITH_DELEGATES` entry. Use `$credentials->getAddressCredentials()` to read the inner `SorobanAddressCredentials` of any address arm (it returns `null` only for source-account credentials), and `$credentials->getCredentialType()` / `$credentials->isSourceAccount()` to inspect the arm. Factories: `SorobanCredentials::forAddress()` / `forAddressCredentials()` build `ADDRESS_V2` (as does the explicit `forAddressCredentialsV2()`), `forAddressLegacy()` / `forAddressCredentialsLegacy()` build legacy `ADDRESS`, and `forAddressWithDelegates()` builds the delegated arm.

#### V2 Entries from Simulation

Simulation requests `ADDRESS_V2` credential arms by default (`useUpgradedAuth` is `true` on `MethodOptions` and `SimulateTransactionRequest`, and the key is always sent in the JSON-RPC params). The flag is honored only on RPC servers that support it and only in recording mode: `authMode` "record" or "record_allow_nonroot", or `authMode` unset on a transaction without attached auth entries — the RPC then defaults to recording, as in the examples below. RPC servers without support silently ignore it and return legacy `ADDRESS` entries — detect support by inspecting the credential arm of the returned entries, never by expecting an error. Set `useUpgradedAuth` to `false` to request legacy `ADDRESS` entries, for example on a network below protocol 27.

**Prerequisites for the example below:** a contract of your own, deployed on the target network, whose spec exposes a `swap(address, i128)` method, and a funded source account that holds its seed. Replace `$contractId` and the seed with your own — the id shown is a placeholder and does not resolve to a deployed contract, and a contract id is not interchangeable between examples, since each example's contract needs its own methods and storage.

```php
<?php
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\InvokeContractHostFunction;
use Soneso\StellarSDK\InvokeHostFunctionOperationBuilder;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Contract\ClientOptions;
use Soneso\StellarSDK\Soroban\Contract\SorobanClient;
use Soneso\StellarSDK\Soroban\Requests\SimulateTransactionRequest;
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\TransactionBuilder;
use Soneso\StellarSDK\Xdr\XdrInt128Parts;
use Soneso\StellarSDK\Xdr\XdrSCVal;
use Soneso\StellarSDK\Xdr\XdrSorobanCredentialsType;

$rpcUrl = 'https://soroban-testnet.stellar.org';
$contractId = 'CA3D5KRYM6CB7OWQ6TWYRR3Z4T7GNZLKERYNZGGA5SOAOPIFY6YQGAXE';
$keyPair = KeyPair::fromSeed('SXXX...');

// Arguments of the contract's swap(address, i128) method
$args = [
    Address::fromAccountId($keyPair->getAccountId())->toXdrSCVal(),
    XdrSCVal::forI128(new XdrInt128Parts(0, 1000000)),
];

$client = SorobanClient::forClientOptions(new ClientOptions(
    sourceAccountKeyPair: $keyPair,
    contractId: $contractId,
    network: Network::testnet(),
    rpcUrl: $rpcUrl,
));

// Contract client: ADDRESS_V2 entries are requested by default
$tx = $client->buildInvokeMethodTx(
    name: 'swap',
    args: $args,
);

// Detect whether the RPC honored the flag
$entries = $tx->getSimulationData()->auth ?? [];
$gotV2 = false;
foreach ($entries as $entry) {
    if ($entry->credentials->getCredentialType()
        === XdrSorobanCredentialsType::SOROBAN_CREDENTIALS_ADDRESS_V2) {
        $gotV2 = true;
    }
}

// Low-level: request legacy ADDRESS entries on the simulate request
$server = new SorobanServer($rpcUrl);

// getAccount() returns null when the account does not exist on the network
$account = $server->getAccount($keyPair->getAccountId());
if ($account === null) {
    throw new \RuntimeException(
        'Source account not found. It must exist and be funded on the network before simulating.'
    );
}

$invokeOp = (new InvokeHostFunctionOperationBuilder(
    new InvokeContractHostFunction($contractId, 'swap', $args)
))->build();

$transaction = (new TransactionBuilder($account))->addOperation($invokeOp)->build();

$request = new SimulateTransactionRequest($transaction, useUpgradedAuth: false);
$response = $server->simulateTransaction($request);
```

#### Delegated Authorization

A `WITH_DELEGATES` entry lets delegate addresses co-sign a single authorization entry. Simulation never returns `WITH_DELEGATES` entries; clients assemble the tree from an `ADDRESS` or `ADDRESS_V2` entry using `SorobanAuthorizationEntry::withDelegates`.

Rules enforced by the host and handled by the SDK builder:

- Every delegate array must be sorted ascending by the XDR-encoded bytes of the delegate address, with no duplicates within one array. The builder sorts automatically and throws on duplicates — always construct trees through `withDelegates` rather than assembling the XDR by hand.
- Every signer in the tree — top-level and delegates at any depth — signs the same payload, which is bound to the top-level credential address. Delegates carry no nonce and no expiration; only the top-level credentials do.
- An account (`G...`) at the top level authenticates with the signatures of its own node, whatever the delegates carry. `AssembledTransaction::sign()` throws while that node is unsigned. A custom account contract (`C...`) may leave its top-level signature void when its `__check_auth` accepts the delegate signatures alone. A contract address without a signature never makes `sign()` throw.

```php
<?php
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\SorobanAddressCredentials;
use Soneso\StellarSDK\Soroban\SorobanAuthorizationEntry;
use Soneso\StellarSDK\Soroban\SorobanAuthorizedFunction;
use Soneso\StellarSDK\Soroban\SorobanAuthorizedInvocation;
use Soneso\StellarSDK\Soroban\SorobanCredentials;
use Soneso\StellarSDK\Soroban\SorobanDelegateDescriptor;
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\Xdr\XdrSCVal;

$server = new SorobanServer('https://soroban-testnet.stellar.org');

// Top-level credential account and a delegate signer's account
$topLevelKeyPair = KeyPair::fromSeed('STOPLEVEL...');
$delegateKeyPair = KeyPair::fromSeed('SDELEGATE...');

// An ADDRESS or ADDRESS_V2 entry bound to the top-level account. In practice
// this comes from simulation ($tx->getSimulationData()->auth[0]);
// it is built explicitly here so the snippet is self-contained.
$sourceEntry = new SorobanAuthorizationEntry(
    SorobanCredentials::forAddressCredentialsV2(new SorobanAddressCredentials(
        Address::fromAccountId($topLevelKeyPair->getAccountId()),
        1234,             // nonce
        0,                // signatureExpirationLedger (set by withDelegates below)
        XdrSCVal::forVoid(),
    )),
    new SorobanAuthorizedInvocation(
        SorobanAuthorizedFunction::forContractFunction(
            Address::fromContractId('CA3D5KRYM6CB7OWQ6TWYRR3Z4T7GNZLKERYNZGGA5SOAOPIFY6YQGAXE'),
            'swap',
            [],
        ),
    ),
);

// Latest ledger sequence, used to set the signature expiration
$latestLedger = $server->getLatestLedger();
$expirationLedger = $latestLedger->getSequence() + 100;

// Build the WITH_DELEGATES entry. The builder sorts the delegate array,
// rejects duplicates, and resets the top-level signature to void.
$delegated = SorobanAuthorizationEntry::withDelegates(
    $sourceEntry,
    $expirationLedger,
    [new SorobanDelegateDescriptor($delegateKeyPair->getAccountId())],
);

// The top-level account signs its own node; only a custom account contract may leave it void.
// When one node needs multiple classical (G-address) signatures, add them in
// ascending public-key order — the host requires that order and the SDK
// appends signatures in the order you call sign().
$delegated->sign($topLevelKeyPair, Network::testnet());

// Delegate signer: forAddress routes the signature into the matching node
// (top-level or any delegate, depth-first) and throws when no node matches.
$delegated->sign(
    $delegateKeyPair,
    Network::testnet(),
    forAddress: $delegateKeyPair->getAccountId(),
);
```

`SorobanDelegateDescriptor` supports nesting via `nestedDelegates` and accepts a pre-built `signature` (default void) for nodes signed externally, such as contract addresses.

`WITH_DELEGATES` entries are never returned by simulation, so the delegated arm is always assembled client-side and submitted at the `SorobanServer` level. `ADDRESS_V2` entries come from a supporting RPC by default (`useUpgradedAuth`), or client-side from `SorobanCredentials::forAddressCredentialsV2` when converting an entry in place.

After attaching the signed entries with `$transaction->setSorobanAuth(...)`, re-simulate in enforcing mode before submitting. The first (recording) simulation does not run the authorizing account's `__check_auth`, so it plans too few resources. For a custom (contract) account whose `__check_auth` reads storage or calls into delegates, it also omits the footprint entries that authorization touches. Re-simulate with the signed entry attached and `authMode` set to `enforce` (`new SimulateTransactionRequest(transaction: $transaction, authMode: 'enforce')`), then apply the returned data before signing: `$transaction->setSorobanTransactionData($response->getTransactionData())` and `$transaction->addResourceFee($response->getMinResourceFee())`. The already-signed auth is preserved.

When converting a simulated `ADDRESS` entry to `ADDRESS_V2` in place, reuse its nonce — `SorobanCredentials::forAddressCredentialsV2($credentials->getAddressCredentials())` carries the nonce over; a fresh nonce will not match the recorded footprint and then relies on the enforcing re-simulation above.

#### Constructing Credentials Directly

The `SorobanCredentials` constructor takes `int|SorobanAddressCredentials $credentialType` first, then the optional `$addressCredentials` and `$addressWithDelegates`. An `int` selects the arm from the `XdrSorobanCredentialsType` constants; a `SorobanAddressCredentials` passed in that first position selects the ADDRESS arm directly, which is what `SorobanCredentials::forAddressCredentialsLegacy(...)` does by name. `XdrSorobanCredentialsType`, `XdrEnvelopeType` and `XdrHashIDPreimage` each carry cases for the V2 and delegated arms, so an exhaustive `match`/`switch` over them needs a `default` arm.

## Type Conversions

Convert between PHP native types and Soroban XDR values.

### Creating XdrSCVal

Create XDR values manually for contract arguments.

#### Primitives

Basic data types like numbers, booleans, and strings.

```php
<?php
use Soneso\StellarSDK\Xdr\XdrSCVal;

$bool = XdrSCVal::forBool(true);
$u32 = XdrSCVal::forU32(42);
$i32 = XdrSCVal::forI32(-42);
$u64 = XdrSCVal::forU64(1000000);
$i64 = XdrSCVal::forI64(-1000000);
$string = XdrSCVal::forString('Hello');
$symbol = XdrSCVal::forSymbol('transfer');
$bytes = XdrSCVal::forBytes(hex2bin('deadbeef'));
$void = XdrSCVal::forVoid();
```

#### Big Integers (128/256-bit)

Handle integers that exceed PHP's native range using strings or GMP.

```php
<?php
use Soneso\StellarSDK\Xdr\XdrInt128Parts;
use Soneso\StellarSDK\Xdr\XdrSCVal;

// From string (recommended for large values)
$u128 = XdrSCVal::forU128BigInt('340282366920938463463374607431768211455');
$i128 = XdrSCVal::forI128BigInt('-170141183460469231731687303715884105728');

// From GMP for calculations
$u256 = XdrSCVal::forU256BigInt(gmp_pow(2, 200));
$i256 = XdrSCVal::forI256BigInt(gmp_neg(gmp_pow(2, 200)));

// Small integers work directly
$i128 = XdrSCVal::forI128BigInt(42);

// Legacy method (still supported)
$i128Legacy = XdrSCVal::forI128(new XdrInt128Parts(hi: 0, lo: 1000));

// Converting back to BigInt
$bigInt = $u128->toBigInt();  // Returns GMP resource
echo gmp_strval($bigInt);
```

#### Addresses

Account and contract addresses for referencing entities on the network.

A Stellar Asset Contract `transfer` accepts a muxed contract as its `to` argument, which has type `MuxedAddress`.

```php
<?php
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\MuxedContract;

// Account address (G...)
$account = Address::fromAccountId('GB3ARMCOZUG5BFMVS7WWR5AAV42FVQDLRCUOJRN5MDGSXMKUTSFF3VMX')->toXdrSCVal();

// Contract address (C...)
$contract = Address::fromContractId('CA3D5KRYM6CB7OWQ6TWYRR3Z4T7GNZLKERYNZGGA5SOAOPIFY6YQGAXE')->toXdrSCVal();

// Stellar Asset Contract transfer recipient (MuxedAddress)
$to = (new MuxedContract('CA3D5KRYM6CB7OWQ6TWYRR3Z4T7GNZLKERYNZGGA5SOAOPIFY6YQGAXE', 123456))->toAddress()->toXdrSCVal();
echo $to->address->toStrKey() . PHP_EOL;
```

#### Collections

Arrays (vectors) and key-value pairs (maps) for structured data.

`forMap` orders entries by Soroban host key order. Keys equal in host order throw `InvalidArgumentException`.

```php
<?php
use Soneso\StellarSDK\Xdr\XdrSCMapEntry;
use Soneso\StellarSDK\Xdr\XdrSCVal;

// Vector (array)
$vec = XdrSCVal::forVec([
    XdrSCVal::forSymbol('a'),
    XdrSCVal::forSymbol('b')
]);

// Map (key-value pairs)
$map = XdrSCVal::forMap([
    new XdrSCMapEntry(XdrSCVal::forSymbol('name'), XdrSCVal::forString('Alice')),
    new XdrSCMapEntry(XdrSCVal::forSymbol('age'), XdrSCVal::forU32(30))
]);
```

### Using ContractSpec

Auto-convert native PHP values based on contract specification. The spec is loaded from the contract and knows the expected types.

An `Address` parameter accepts G... or C... strings or account and contract `Address` objects. A `MuxedAddress` parameter also accepts M... and W... strings or the corresponding `Address` objects. A prebuilt `XdrSCVal` for an `Address` or `MuxedAddress` parameter passes through unchanged. Only void and optional types accept `null`. Claimable balance and liquidity pool addresses, malformed strings, and other value types throw `InvalidArgumentException`. For rejected address inputs, the message names the parameter type and the value or its type. A `u64`, `timepoint`, or `duration` parameter accepts a non-negative `int` or a decimal string across the full unsigned 64-bit range, and a prebuilt `XdrSCVal` passes through unchanged. Any other input for these types throws `InvalidArgumentException`, and the message names the parameter type and the value or its type.

```php
<?php
$spec = $client->getContractSpec();

// Convert function arguments (uses spec to determine types)
$args = $spec->funcArgsToXdrSCValues('swap', [
    'a' => 'GALICE...',      // Auto-converts to Address
    'b' => 'GBOB...',
    'token_a' => 'CTOKEN1...',
    'token_b' => 'CTOKEN2...',
    'amount_a' => 1000,       // Auto-converts to i128
    'min_b_for_a' => 450,
    'amount_b' => 500,
    'min_a_for_b' => 950
]);

// Explore contract functions
$functions = $spec->funcs();
$swapFunc = $spec->getFunc('swap');

// Find custom types
$myUnion = $spec->findEntry('myUnion');
```

### Advanced Type Conversions

For low-level control, use `nativeToXdrSCVal()` with explicit type definitions.

#### Void and Option (Nullable)

Empty values and nullable types for optional data.

```php
<?php
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeDef;
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeOption;

// Void
$def = XdrSCSpecTypeDef::VOID();
$val = $spec->nativeToXdrSCVal(null, $def);

// Option (nullable) - returns string or void
$def = XdrSCSpecTypeDef::forOption(
    new XdrSCSpecTypeOption(valueType: XdrSCSpecTypeDef::STRING())
);
$val = $spec->nativeToXdrSCVal("a string", $def);  // String value
$val = $spec->nativeToXdrSCVal(null, $def);        // Void (none)
```

#### Vectors with Element Type

Strongly-typed arrays where all elements share the same type.

```php
<?php
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeDef;
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeVec;

$def = XdrSCSpecTypeDef::forVec(
    new XdrSCSpecTypeVec(elementType: XdrSCSpecTypeDef::SYMBOL())
);
$val = $spec->nativeToXdrSCVal(["a", "b", "c"], $def);
```

#### Maps with Key/Value Types

Strongly-typed key-value mappings with specific types for keys and values.

```php
<?php
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeDef;
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeMap;

$mapType = new XdrSCSpecTypeMap(
    keyType: XdrSCSpecTypeDef::STRING(),
    valueType: XdrSCSpecTypeDef::ADDRESS()
);
$def = XdrSCSpecTypeDef::forMap($mapType);
$val = $spec->nativeToXdrSCVal([
    "alice" => "GALICE...",
    "bob" => "GBOB..."
], $def);
```

`ContractSpec` maps and map-encoded structs use Soroban host key order. Keys equal in host order throw `InvalidArgumentException`.

> **PHP Limitation**: PHP only accepts `int` or `string` as array keys. If a map key must be a type that cannot be constructed from int/string (e.g., bool, vec, another map), you must construct the `XdrSCVal` manually.

#### Tuples

Fixed-size collections of values where each position has a specific type.

```php
<?php
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeDef;
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeTuple;

$tuple = new XdrSCSpecTypeTuple(valueTypes: [
    XdrSCSpecTypeDef::STRING(),
    XdrSCSpecTypeDef::BOOL(),
    XdrSCSpecTypeDef::U32()
]);
$def = XdrSCSpecTypeDef::forTuple($tuple);
$val = $spec->nativeToXdrSCVal(["hello", true, 42], $def);
```

#### Bytes and BytesN

Binary data of variable or fixed length for hashes, keys, and raw data.

```php
<?php
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeDef;
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeBytesN;

// Variable-length bytes
$def = XdrSCSpecTypeDef::BYTES();
$val = $spec->nativeToXdrSCVal($keyPair->getPublicKey(), $def);

// Fixed-length bytes (e.g., 32 bytes for a hash)
$def = XdrSCSpecTypeDef::forBytesN(new XdrSCSpecTypeBytesN(n: 32));
$val = $spec->nativeToXdrSCVal($keyPair->getPublicKey(), $def);
```

#### User-Defined Types (Enum, Struct, Union)

**Enum** — pass the integer value:

```php
<?php
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeDef;
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeUDT;

$def = XdrSCSpecTypeDef::forUDT(new XdrSCSpecTypeUDT(name: "MyEnum"));
$val = $spec->nativeToXdrSCVal(2, $def);  // Enum case with value 2
```

**Struct** — pass an associative array:

```php
<?php
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeDef;
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeUDT;

$def = XdrSCSpecTypeDef::forUDT(new XdrSCSpecTypeUDT(name: "MyStruct"));
$val = $spec->nativeToXdrSCVal([
    "field1" => 100,
    "field2" => "hello",
    "field3" => true
], $def);
```

> **Note**: If all struct field names are numeric strings, pass a sequential array instead — the result will be `SCV_VEC` rather than `SCV_MAP`.

**Union** — use `NativeUnionVal`:

```php
<?php
use Soneso\StellarSDK\Soroban\Contract\NativeUnionVal;
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeDef;
use Soneso\StellarSDK\Xdr\XdrSCSpecTypeUDT;

$def = XdrSCSpecTypeDef::forUDT(new XdrSCSpecTypeUDT(name: "MyUnion"));

// Void case (no values)
$val = $spec->nativeToXdrSCVal(new NativeUnionVal("voidCase"), $def);

// Tuple case (with values)
$val = $spec->nativeToXdrSCVal(
    new NativeUnionVal("tupleCase", values: ["hello", 42]),
    $def
);
```

### Reading Return Values

Access return values by their XDR type.

```php
<?php
use Soneso\StellarSDK\Xdr\XdrSCValType;

$result = $client->invokeMethod('get_data', []);

// Only the property of the value's own type is set, all others are null
switch ($result->type->value) {
    case XdrSCValType::SCV_U32:
        $count = $result->u32;
        break;
    case XdrSCValType::SCV_STRING:
        $name = $result->str;
        break;
    case XdrSCValType::SCV_BOOL:
        $flag = $result->b;
        break;
    case XdrSCValType::SCV_U128:
    case XdrSCValType::SCV_I128:
    case XdrSCValType::SCV_U256:
    case XdrSCValType::SCV_I256:
        echo gmp_strval($result->toBigInt()) . "\n";
        break;
    case XdrSCValType::SCV_VEC:
        // Elements are XdrSCVal too, here symbols
        foreach ($result->vec ?? [] as $item) {
            echo $item->sym . "\n";
        }
        break;
    case XdrSCValType::SCV_MAP:
        // Here with symbol keys and string values
        foreach ($result->map ?? [] as $entry) {
            echo $entry->key->sym . ": " . $entry->val->str . "\n";
        }
        break;
}
```

#### Converting to Native PHP Values

`toNative()` recursively converts an `XdrSCVal` tree into native PHP values, so you don't have to walk `vec`/`map` entries or branch on `$result->type` by hand. It's opt-in — nothing in the SDK calls it for you, `invokeMethod()` and simulation responses still return `XdrSCVal` — and it never throws. When a value has no faithful native representation, `toNative()` returns that `XdrSCVal` (sub)value unchanged instead of raising an exception, so you can always check the result type before using it.

Conversion outcomes by XDR type:

| XDR type | Native result |
|---|---|
| Bool | `bool` |
| Void | `null` |
| U32, I32, I64 | `int` |
| U64, Timepoint, Duration | `int`, or an unsigned decimal `string` when the value exceeds `PHP_INT_MAX` |
| U128, I128, U256, I256 | `GMP` (same as `toBigInt()`) |
| Bytes | `string` (raw binary) |
| String, Symbol | `string` |
| Vec | list `array`, elements converted recursively, order preserved |
| Map | keyed `array` (rules below), or the `XdrSCVal` itself when the map can't convert |
| Address | `Address` |
| Error, Contract Instance, Ledger Key Contract Instance, Ledger Key Nonce, Executable Tag, and any other/future type | the `XdrSCVal` itself |

Map keys follow narrower rules than values, since a PHP array key can only be `int` or `string`:

- Symbol and String keys become `string`; U32, I32, I64 keys become `int`; U64/Timepoint/Duration follow the same int-or-decimal-string rule as values; U128/I128/U256/I256 keys become decimal `string`; Bytes keys become the raw binary `string`.
- An address *key* converts to its StrKey string (`G...`/`C...`/...), not to an `Address` object — the opposite of an address *value*, which converts to `Address`. Objects can't be PHP array keys, so the key has to be the string form.
- Any other key type (bool, vec, map, and so on) is unrepresentable, and PHP coerces canonical integer-decimal string keys to `int` (a symbol key `"123"` becomes the int key `123`).
- The whole map falls back to the `XdrSCVal` itself, values left unconverted, when either a key is unrepresentable or two entries collide on the same PHP key after coercion (for example a symbol key `"1"` and a `U32` key `1`).

```php
<?php

use Soneso\StellarSDK\Xdr\XdrSCMapEntry;
use Soneso\StellarSDK\Xdr\XdrSCVal;

// Build a value tree the way a contract result would arrive on the wire.
$result = XdrSCVal::forMap([
    new XdrSCMapEntry(XdrSCVal::forSymbol('name'), XdrSCVal::forString('Alice')),
    new XdrSCMapEntry(XdrSCVal::forSymbol('balance'), XdrSCVal::forI128BigInt('1000000000000000000')),
    new XdrSCMapEntry(XdrSCVal::forSymbol('tags'), XdrSCVal::forVec([
        XdrSCVal::forSymbol('vip'),
        XdrSCVal::forSymbol('verified'),
    ])),
]);

$native = $result->toNative();

echo $native['name'] . "\n";                // Alice
echo gmp_strval($native['balance']) . "\n"; // 1000000000000000000
echo implode(', ', $native['tags']) . "\n"; // vip, verified
```

Since a fallback returns the same `XdrSCVal` instance, check for it with `instanceof` before treating the result as a converted value:

```php
<?php

use Soneso\StellarSDK\Xdr\XdrSCMapEntry;
use Soneso\StellarSDK\Xdr\XdrSCVal;

// A map with a bool key has no PHP array key equivalent, so the whole map
// falls back to the XdrSCVal itself instead of a partially converted array.
$mapWithBoolKey = XdrSCVal::forMap([
    new XdrSCMapEntry(XdrSCVal::forBool(true), XdrSCVal::forU32(1)),
]);

$native = $mapWithBoolKey->toNative();

if ($native instanceof XdrSCVal) {
    // Fall back to manual inspection when toNative() can't represent the value.
    foreach ($native->map ?? [] as $entry) {
        echo $entry->key->b ? 'true' : 'false';
        echo ' => ' . $entry->val->u32 . "\n";
    }
}
```

## Events

Query contract events emitted during execution. Useful for tracking transfers, state changes, and other contract activity.

### Basic Event Query

Query events starting from a specific ledger.

```php
<?php
use Soneso\StellarSDK\Soroban\Requests\GetEventsRequest;
use Soneso\StellarSDK\Soroban\SorobanServer;

$server = new SorobanServer('https://soroban-testnet.stellar.org');

// Get events starting 1000 ledgers back
$startLedger = $server->getLatestLedger()->sequence - 1000;
$response = $server->getEvents(new GetEventsRequest(startLedger: $startLedger));

foreach ($response->events as $event) {
    echo "Ledger: {$event->ledger}\n";
    echo "Contract: {$event->contractId}\n";
    echo "Topics: " . json_encode($event->topic) . "\n";
}
```

### Filtering by Contract and Topic

Filter events by contract ID and topic values.

```php
<?php
use Soneso\StellarSDK\Crypto\StrKey;
use Soneso\StellarSDK\Soroban\Requests\EventFilter;
use Soneso\StellarSDK\Soroban\Requests\EventFilters;
use Soneso\StellarSDK\Soroban\Requests\GetEventsRequest;
use Soneso\StellarSDK\Soroban\Requests\TopicFilter;
use Soneso\StellarSDK\Soroban\Requests\TopicFilters;
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\Xdr\XdrSCVal;

$server = new SorobanServer('https://soroban-testnet.stellar.org');

// Contract ID must be C-prefixed strkey
$contractId = 'CA3D5KRYM6CB7OWQ6TWYRR3Z4T7GNZLKERYNZGGA5SOAOPIFY6YQGAXE';

// Filter: "transfer" as first topic, any further topics
$topicFilter = new TopicFilter([
    XdrSCVal::forSymbol('transfer')->toBase64Xdr(),
    '**'  // Wildcard for all further topics
]);

$eventFilter = new EventFilter(
    type: 'contract',
    contractIds: [$contractId],
    topics: new TopicFilters($topicFilter)
);

$filters = new EventFilters();
$filters->add($eventFilter);

$response = $server->getEvents(new GetEventsRequest(
    startLedger: $server->getLatestLedger()->sequence - 1000,
    filters: $filters
));

foreach ($response->events as $event) {
    echo "Ledger: {$event->ledger}, Value: {$event->value}\n";
}
```

## Error Handling

Handle errors at different stages: client creation, simulation, and transaction submission.

### Debug Logging

Enable logging to diagnose issues.

```php
<?php
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Contract\ClientOptions;
use Soneso\StellarSDK\Soroban\Contract\SorobanClient;

$client = SorobanClient::forClientOptions(new ClientOptions(
    sourceAccountKeyPair: KeyPair::fromSeed('SXXX...'),
    contractId: 'CA3D5KRYM6CB7OWQ6TWYRR3Z4T7GNZLKERYNZGGA5SOAOPIFY6YQGAXE',
    network: Network::testnet(),
    rpcUrl: 'https://soroban-testnet.stellar.org',
    // logger: $yourPsr3Logger  // Optional: PSR-3 logger for debug output
));
```

### Method Not Found

Handle invalid method names or arguments.

```php
<?php
try {
    $tx = $client->buildInvokeMethodTx('nonexistent', []);
} catch (\Exception $e) {
    echo "Error: {$e->getMessage()}\n";
}
```

### Simulation Errors

Check the simulation for errors before submission. `getSimulationData()` throws a `SorobanSimulationException` when the simulation failed.

```php
<?php
use Soneso\StellarSDK\Soroban\Exceptions\SorobanSimulationException;

try {
    $tx = $client->buildInvokeMethodTx('my_method', []);
    $tx->getSimulationData();
} catch (SorobanSimulationException $e) {
    echo "Simulation failed: {$e->getMessage()}\n";
    $code = $e->getReportedContractError()?->getCode(); // the contract error code, or null
    // Don't submit - fix the issue first
}
```

The exception carries the diagnostic events, the reported contract error and the JSON-RPC error of the failed simulation. For a contract error raised in a constructor or in `__check_auth`, the error text of stellar-rpc 30.0.1 names only the host error, `Error(Context, ...)` or `Error(Auth, ...)`. The code is then only in the diagnostic events. `getReportedContractError()` reads it from there, and the exception message names it.

### Transaction Failures

Handle failures after submission.

```php
<?php
use Soneso\StellarSDK\Soroban\Exceptions\SorobanTransactionPendingException;
use Soneso\StellarSDK\Soroban\Responses\GetTransactionResponse;

try {
    $response = $tx->signAndSend();
    echo $response->status === GetTransactionResponse::STATUS_SUCCESS
        ? "Success!\n" : "Transaction failed: {$response->resultXdr}\n";
} catch (SorobanTransactionPendingException $e) {
    // It can still succeed: don't send again, ask SorobanServer::getTransaction($hash) later
    $hash = $e->getTransactionHash();
} catch (\Exception $e) {
    echo "Submission error: {$e->getMessage()}\n";
}
```

### Auto-Restore Expired State

Automatically restore expired contract state before invocation.

```php
<?php
use Soneso\StellarSDK\Soroban\Contract\MethodOptions;

// If contract state has expired, restore it automatically
$result = $client->invokeMethod(
    'my_method',
    [],
    methodOptions: new MethodOptions(restore: true)
);
```

## Contract Bindings

Generate type-safe PHP classes from contract specifications. This provides IDE autocompletion and type checking.

### Generate Bindings

Use [stellar-contract-bindings](https://github.com/lightsail-network/stellar-contract-bindings) to generate PHP classes:

```bash
pip install stellar-contract-bindings

stellar-contract-bindings php \
  --contract-id YOUR_CONTRACT_ID \
  --rpc-url https://soroban-testnet.stellar.org \
  --output ./generated \
  --namespace MyApp\\Contracts \
  --class-name TokenClient
```

Or use the [web interface](https://stellar-contract-bindings.fly.dev/).

### Use Generated Client

The generated client provides type-safe method calls with native PHP types.

```php
<?php
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Contract\ClientOptions;
use MyApp\Contracts\TokenClient;

$client = TokenClient::forClientOptions(new ClientOptions(
    sourceAccountKeyPair: KeyPair::fromSeed('SXXX...'),
    contractId: 'CA3D5KRYM6CB7OWQ6TWYRR3Z4T7GNZLKERYNZGGA5SOAOPIFY6YQGAXE',
    network: Network::testnet(),
    rpcUrl: 'https://soroban-testnet.stellar.org'
));

// Type-safe calls with native PHP types
$balance = $client->balance(
    Address::fromAccountId('GB3ARMCOZUG5BFMVS7WWR5AAV42FVQDLRCUOJRN5MDGSXMKUTSFF3VMX')
);  // i128 as decimal string
$client->transfer(
    Address::fromAccountId('GAS352EOY437UJGADYGB4BQDMQ6YYMPP6C4XUZA2H5CDDRUSGYIKEQOJ'), // from
    Address::fromAccountId('GB342ZKLPOH2VP2N5IUFKJ7E7LBGH5AY2FAI2I7MFPEAGFZCDVPFIHXC'), // to
    '1000',  // i128 amount as decimal string
);
```

## Low-Level Operations

Manual operations for custom workflows requiring full control over the transaction process.

### Upload WASM

Upload contract bytecode to the network. Returns a WASM hash for deployment.

```php
<?php
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\InvokeHostFunctionOperationBuilder;
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\Requests\SimulateTransactionRequest;
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\Soroban\Responses\GetTransactionResponse;
use Soneso\StellarSDK\TransactionBuilder;
use Soneso\StellarSDK\UploadContractWasmHostFunction;

$keyPair = KeyPair::fromSeed('SXXX...');
$server = new SorobanServer('https://soroban-testnet.stellar.org');

// Build upload operation
$uploadOp = (new InvokeHostFunctionOperationBuilder(
    new UploadContractWasmHostFunction(file_get_contents('contract.wasm'))
))->build();

// Build and simulate transaction
$account = $server->getAccount($keyPair->getAccountId());
$tx = (new TransactionBuilder($account))->addOperation($uploadOp)->build();

$sim = $server->simulateTransaction(new SimulateTransactionRequest($tx));
$tx->setSorobanTransactionData($sim->transactionData);
$tx->addResourceFee($sim->minResourceFee);
$tx->sign($keyPair, Network::testnet());

// Submit
$sendResponse = $server->sendTransaction($tx);

// Get the result; repeat while the status is NOT_FOUND
$txResponse = $server->getTransaction($sendResponse->hash);
if ($txResponse->status === GetTransactionResponse::STATUS_SUCCESS) {
    $wasmHash = $txResponse->getWasmId();
}
```

### Create Contract Instance

Deploy a contract instance from an uploaded WASM hash.

```php
<?php
use Soneso\StellarSDK\CreateContractHostFunction;
use Soneso\StellarSDK\InvokeHostFunctionOperationBuilder;
use Soneso\StellarSDK\Soroban\Address;

$createOp = (new InvokeHostFunctionOperationBuilder(
    new CreateContractHostFunction(
        Address::fromAccountId($keyPair->getAccountId()),
        $wasmHash
    )
))->build();

// Build, simulate, set auth, sign, and send
$tx = (new TransactionBuilder($account))->addOperation($createOp)->build();
$sim = $server->simulateTransaction(new SimulateTransactionRequest($tx));

$tx->setSorobanTransactionData($sim->transactionData);
$tx->setSorobanAuth($sim->getSorobanAuth());
$tx->addResourceFee($sim->minResourceFee);
$tx->sign($keyPair, Network::testnet());

$sendResponse = $server->sendTransaction($tx);
```

### Create Contract with Constructor (Protocol 22+)

Deploy contracts that have constructors.

```php
<?php
use Soneso\StellarSDK\CreateContractWithConstructorHostFunction;
use Soneso\StellarSDK\InvokeHostFunctionOperationBuilder;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Xdr\XdrSCVal;

$createOp = (new InvokeHostFunctionOperationBuilder(
    new CreateContractWithConstructorHostFunction(
        Address::fromAccountId($keyPair->getAccountId()),
        $wasmHash,
        [XdrSCVal::forSymbol('MyToken'), XdrSCVal::forU32(8)]  // Constructor args
    )
))->build();

// Build, simulate, sign, and send (same pattern)
```

### Create Contract from an External Reference (Protocol 28)

Deploy a contract instance that runs the wasm named by a CAP-85 external reference
(see External Reference Executables above). The owner contract already holds the tag
entry, so there is no upload step. The executable owner must be a contract address —
only a contract can hold the tag entry; the constructor, setExecutableOwner(), and
toXdr() of both builder classes reject any other address type. For the one-call
variant, see "Deployment from an External Reference (Protocol 28)" under Installing
and Deploying.

```php
<?php
use Soneso\StellarSDK\CreateContractFromExternalRefHostFunction;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\InvokeHostFunctionOperationBuilder;
use Soneso\StellarSDK\Soroban\Address;

$keyPair = KeyPair::fromSeed('SXXX...');

$createOp = (new InvokeHostFunctionOperationBuilder(
    new CreateContractFromExternalRefHostFunction(
        Address::fromAccountId($keyPair->getAccountId()),
        Address::fromContractId('CA3D5KRYM6CB7OWQ6TWYRR3Z4T7GNZLKERYNZGGA5SOAOPIFY6YQGAXE'),
        'token-v1'  // Tag of the executable entry on the owner; matched byte for byte
    )
))->build();
```

Build, simulate, set auth, sign and send `$createOp` exactly as in
[Create Contract Instance](#create-contract-instance) above.

For constructor arguments, use `CreateContractFromExternalRefWithConstructorHostFunction`
and pass the argument list after the tag.

### Invoke Contract (Low-Level)

Invoke a contract method without using SorobanClient.

```php
<?php
use Soneso\StellarSDK\InvokeContractHostFunction;
use Soneso\StellarSDK\InvokeHostFunctionOperationBuilder;
use Soneso\StellarSDK\Xdr\XdrSCVal;

$invokeOp = (new InvokeHostFunctionOperationBuilder(
    new InvokeContractHostFunction(
        $contractId,
        'hello',
        [XdrSCVal::forSymbol('World')]
    )
))->build();

// Build transaction
$tx = (new TransactionBuilder($account))->addOperation($invokeOp)->build();

// Simulate to get resource requirements
$sim = $server->simulateTransaction(new SimulateTransactionRequest($tx));
$tx->setSorobanTransactionData($sim->transactionData);
$tx->addResourceFee($sim->minResourceFee);
$tx->sign($keyPair, Network::testnet());

// Submit and get result
$sendResponse = $server->sendTransaction($tx);
// Poll getTransaction until success, then get result:
$result = $txResponse->getResultValue();
```

### Deploy Stellar Asset Contract (SAC)

Wrap a classic Stellar asset as a Soroban token contract. The protocol requires a `FROM_ASSET` contract ID preimage, so SAC deployment uses `DeploySACWithAssetHostFunction` with the asset to wrap.

```php
<?php
use Soneso\StellarSDK\Asset;
use Soneso\StellarSDK\DeploySACWithAssetHostFunction;
use Soneso\StellarSDK\InvokeHostFunctionOperationBuilder;

$asset = Asset::createNonNativeAsset('USDC', 'GISSUER...');

$sacOp = (new InvokeHostFunctionOperationBuilder(
    new DeploySACWithAssetHostFunction($asset)
))->build();

// Build, simulate, sign, and send
```

### Direct Authorization Signing

For advanced auth workflows, sign authorization entries directly.

```php
<?php
use Soneso\StellarSDK\Network;
use Soneso\StellarSDK\Soroban\SorobanAuthorizationEntry;

// Get auth entries from simulation
$auth = $simulateResponse->getSorobanAuth();
$latestLedger = $server->getLatestLedger();

foreach ($auth as $entry) {
    if ($entry instanceof SorobanAuthorizationEntry) {
        $credentials = $entry->credentials->getAddressCredentials();
        if ($credentials !== null) {
            // The expiration is checked against signatures on every node
            $entry->sign(
                $signerKeyPair,
                Network::testnet(),
                signatureExpirationLedger: $latestLedger->sequence + 10,
            );
        }
    }
}

// Set signed auth on transaction
$transaction->setSorobanAuth($auth);
```

> **Tip**: The SDK accepts a contract ID as a `C...` strkey or as the 64-character hex id of the contract. To convert from hex, use `StrKey::encodeContractIdHex($hexContractId)`. It takes exactly 64 hexadecimal characters (the 32-byte hash) and throws `InvalidArgumentException` for anything else.

## Contract Parser

Parse contract bytecode to access specifications (SEP-48), metadata (SEP-46), the SEPs a contract declares (SEP-47), and environment information without deploying.

### Parse from Bytecode

Parse a local WASM file directly.

```php
<?php
use Soneso\StellarSDK\Soroban\SorobanContractParser;

$bytecode = file_get_contents('contract.wasm');
$contractInfo = SorobanContractParser::parseContractByteCode($bytecode);

// Environment metadata (protocol and pre-release version)
$envProtocol = $contractInfo->envMetaProtocol;
$envPreRelease = $contractInfo->envMetaPreRelease;

// Contract spec (functions, structs, unions)
foreach ($contractInfo->specEntries as $entry) {
    // Each entry is an XdrSCSpecEntry
    echo $entry->type->value . "\n";
}

// Contract meta (arbitrary metadata as key-value pairs)
$meta = $contractInfo->metaEntries;

// SEP numbers the contract declares in its `sep` meta entry
$declaredSeps = $contractInfo->supportedSeps;
```

### Parse from Network

Load and parse contract info from a deployed contract. A contract created from a CAP-85
external reference (Protocol 28) is resolved automatically.

```php
<?php
use Soneso\StellarSDK\Soroban\Contract\ContractSpec;
use Soneso\StellarSDK\Soroban\SorobanServer;

$server = new SorobanServer('https://soroban-testnet.stellar.org');

// By contract ID
$contractInfo = $server->loadContractInfoForContractId('CA3D5KRYM6CB7OWQ6TWYRR3Z4T7GNZLKERYNZGGA5SOAOPIFY6YQGAXE');

// By WASM ID
$contractInfo = $server->loadContractInfoForWasmId($wasmId);

if ($contractInfo !== null) {
    // Use ContractSpec for type conversions
    $spec = new ContractSpec($contractInfo->specEntries);
    $functions = $spec->funcs();
    
    foreach ($functions as $func) {
        echo "Function: " . $func->name . "\n";
    }
}
```

## Further Reading

- [SorobanClientTest.php](https://github.com/Soneso/stellar-php-sdk/blob/main/Soneso/StellarSDKTests/Integration/SorobanClientTest.php) — High-level API tests
- [SorobanAuthTest.php](https://github.com/Soneso/stellar-php-sdk/blob/main/Soneso/StellarSDKTests/Integration/SorobanAuthTest.php) — Authorization tests
- [SorobanParserTest.php](https://github.com/Soneso/stellar-php-sdk/blob/main/Soneso/StellarSDKTests/Unit/Soroban/SorobanParserTest.php) — Contract parsing
- [Soroban Docs](https://developers.stellar.org/docs/smart-contracts) — Protocol details
- [Soroban Examples](https://github.com/stellar/soroban-examples) — Official example contracts
- [RPC API Reference](https://developers.stellar.org/docs/data/rpc/api-reference) — Soroban RPC methods
- [SEP Protocols](sep/README.md) — Stellar Ecosystem Proposals

---

**Navigation:** [← SDK Usage](sdk-usage.md) | [SEP Protocols →](sep/README.md)
