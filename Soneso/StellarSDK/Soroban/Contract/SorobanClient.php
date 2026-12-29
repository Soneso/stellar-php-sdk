<?php declare(strict_types=1);

// Copyright 2025 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDK\Soroban\Contract;

use Exception;
use GuzzleHttp\Exception\GuzzleException;
use Soneso\StellarSDK\CreateContractFromExternalRefWithConstructorHostFunction;
use Soneso\StellarSDK\CreateContractWithConstructorHostFunction;
use Soneso\StellarSDK\Crypto\StrKey;
use Soneso\StellarSDK\InvokeHostFunctionOperationBuilder;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\ContractAddressGuard;
use Soneso\StellarSDK\Soroban\Exceptions\SorobanContractParserException;
use Soneso\StellarSDK\Soroban\Exceptions\SorobanRestoreRequiredException;
use Soneso\StellarSDK\Soroban\Exceptions\SorobanSendTransactionException;
use Soneso\StellarSDK\Soroban\Exceptions\SorobanSignaturesRequiredException;
use Soneso\StellarSDK\Soroban\Exceptions\SorobanSimulationException;
use Soneso\StellarSDK\Soroban\Exceptions\SorobanTransactionFailedException;
use Soneso\StellarSDK\Soroban\Exceptions\SorobanTransactionPendingException;
use Soneso\StellarSDK\Soroban\Responses\GetTransactionResponse;
use Soneso\StellarSDK\Soroban\SecretSeedRedaction;
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\UploadContractWasmHostFunction;
use Soneso\StellarSDK\Xdr\XdrContractDataDurability;
use Soneso\StellarSDK\Xdr\XdrContractExecutableExternalRef;
use Soneso\StellarSDK\Xdr\XdrContractExecutableType;
use Soneso\StellarSDK\Xdr\XdrSCSpecEntry;
use Soneso\StellarSDK\Xdr\XdrSCSpecEntryKind;
use Soneso\StellarSDK\Xdr\XdrSCVal;

/**
 * High-level client for interacting with deployed Soroban smart contracts
 *
 * This class provides a convenient interface for calling contract methods, deploying contracts,
 * and installing contract code. It automatically handles contract spec parsing, type conversion,
 * transaction building, simulation, and signing.
 *
 * The client is initialized with contract specification entries that define the available methods
 * and types. These specs are extracted from the contract's WASM bytecode and enable type-safe
 * method invocation with automatic conversion between PHP and Soroban types.
 *
 * @package Soneso\StellarSDK\Soroban\Contract
 * @see AssembledTransaction For low-level transaction control
 * @see ContractSpec For type conversion and spec introspection
 * @see https://developers.stellar.org/docs/smart-contracts Soroban Smart Contracts Documentation
 * @since 1.0.0
 */
class SorobanClient
{

    private const CONSTRUCTOR_FUNC = "__constructor";
    /**
     * @var array<XdrSCSpecEntry> Contract specification entries defining functions and types
     */
    private array $specEntries = array();

    /**
     * @var ClientOptions Client configuration including contract ID, network, and RPC URL
     */
    private ClientOptions $options;

    /**
     * @var array<string> Cached list of contract method names
     */
    private array $methodNames = array();

    /**
     * @var bool Whether the transactions this client builds are read-only
     * (AssembledTransactionOptions::$readOnly)
     */
    private bool $readOnly;

    /**
     * Private constructor for SorobanClient
     *
     * Use the static factory methods SorobanClient::forClientOptions, SorobanClient::forSpecEntries
     * or SorobanClient::deploy to create instances. The constructor extracts method names from the
     * spec entries.
     *
     * @param array<XdrSCSpecEntry> $specEntries Contract specification entries
     * @param ClientOptions $options Client configuration
     * @param bool $readOnly Whether the transactions this client builds are read-only
     */
    private function __construct(array $specEntries, ClientOptions $options, bool $readOnly = false)
    {
        $this->specEntries = $specEntries;
        $this->options = $options;
        $this->readOnly = $readOnly;

        foreach ($this->specEntries as $entry) {
            switch ($entry->type->value) {
                case XdrSCSpecEntryKind::SC_SPEC_ENTRY_FUNCTION_V0:
                    $function = $entry->functionV0;
                    if ($function === null || $function->name === self::CONSTRUCTOR_FUNC) {
                        break;
                    }
                    array_push($this->methodNames, $function->name);
                    break;
                default:
                    break;
            }
        }
    }

    /**
     * Creates a SorobanClient for an existing deployed contract
     *
     * Loads the contract specification with SorobanServer::loadContractInfoForContractId(), which
     * reads the contract instance and parses the spec from the WASM bytecode of a wasm executable
     * or a CAP-85 external reference. When that load finds no spec, the contract instance is read
     * once more: a Stellar Asset Contract has no wasm and opens with the embedded spec
     * (SACClient::specEntries()) after these two instance reads, and any other contract throws.
     * The spec is used for type-safe method invocation.
     *
     * The contract ID must be a "C..." strkey or the contract hash as 64 hexadecimal characters.
     *
     * @param ClientOptions $options Client configuration including contract ID, network, and RPC URL
     * @return SorobanClient The initialized client ready to invoke contract methods
     * @throws \InvalidArgumentException If the contract ID is not a contract address, before any request
     * @throws GuzzleException If the RPC request fails
     * @throws Exception If the contract is not found or spec parsing fails
     * @see SACClient For typed calls on a Stellar Asset Contract
     */
    public static function forClientOptions(ClientOptions $options) : SorobanClient {
        ContractAddressGuard::requireContractId($options->contractId, ContractAddressGuard::CONTRACT_TO_LOAD);
        $server = $options->server ?? new SorobanServer($options->rpcUrl);
        if ($options->logger !== null) {
            $server->setLogger($options->logger);
        }
        $info = $server->loadContractInfoForContractId($options->contractId);
        if ($info !== null) {
            return new SorobanClient($info->specEntries, $options);
        }
        // The load returns null for a Stellar Asset Contract, which has no wasm, as it does for a
        // missing contract or code entry. A second read of the contract instance tells them apart,
        // so a Stellar Asset Contract opens after two instance reads.
        $instanceEntry = $server->getContractData($options->contractId,
            XdrSCVal::forLedgerKeyContractInstance(), XdrContractDataDurability::PERSISTENT());
        $executable = $instanceEntry?->getLedgerEntryDataXdr()->contractData?->val->instance?->executable;
        if ($executable?->type->value === XdrContractExecutableType::CONTRACT_EXECUTABLE_STELLAR_ASSET) {
            return new SorobanClient(SACClient::specEntries(), $options);
        }
        throw new Exception("Could not load contract info for the contract: {$options->contractId}");
    }

    /**
     * Creates a SorobanClient from contract specification entries without a request
     *
     * Use it when the spec is known in advance, such as the embedded spec of a Stellar Asset
     * Contract. The contract ID is checked when a method is invoked.
     *
     * A read-only client builds transactions for a source account without a keypair: they
     * simulate without loading the source account, and refuse to sign and to restore archived
     * state (AssembledTransactionOptions::$readOnly).
     *
     * @param array<XdrSCSpecEntry> $specEntries Contract specification entries
     * @param ClientOptions $options Client configuration including contract ID, network, and RPC URL
     * @param bool $readOnly Whether the transactions this client builds are read-only (default: false)
     * @return SorobanClient The client for the contract
     * @see SACClient For typed calls on a Stellar Asset Contract
     */
    public static function forSpecEntries(array $specEntries, ClientOptions $options, bool $readOnly = false) : SorobanClient {
        return new SorobanClient($specEntries, $options, $readOnly);
    }


    /**
     * Deploys a new contract instance and creates a SorobanClient for it
     *
     * Creates a new contract instance from previously installed WASM code, optionally calling
     * the contract's constructor with the provided arguments. Returns a client for the newly
     * deployed contract.
     *
     * The contract WASM must be installed first using SorobanClient::install.
     * To attempt a deployment without the SDK reading the contract's metadata, build the operation
     * directly from CreateContractWithConstructorHostFunction with
     * InvokeHostFunctionOperationBuilder.
     *
     * @param DeployRequest $deployRequest Deployment parameters including WASM hash, constructor args, and salt
     * @return SorobanClient The client for the newly deployed contract
     * @throws SorobanContractParserException If parsing fails before deployment, or when loading
     * the contract by its ID after deployment if the initial code entry was missing
     * @throws SorobanSimulationException If an invocation or automatic restore simulation fails
     * @throws SorobanRestoreRequiredException If simulation data requires archived state
     * @throws SorobanSignaturesRequiredException If account authorizations still need signatures
     * @throws SorobanSendTransactionException If submission of the deployment or automatic restore is refused
     * @throws SorobanTransactionPendingException If polling expires for the deployment or automatic restore
     * @throws SorobanTransactionFailedException If the deployment or automatic restore fails on chain
     * @throws Exception If deployment fails or contract ID cannot be extracted
     * @throws GuzzleException If the RPC request fails
     */
    public static function deploy(DeployRequest $deployRequest) : SorobanClient {
        // Parse the uploaded code before building the deployment transaction. A parser
        // error stops deployment. If the RPC has no code entry, load by contract id
        // after deployment; otherwise reuse the spec to avoid instance ingestion lag.
        $specServer = $deployRequest->server ?? new SorobanServer($deployRequest->rpcUrl);
        if ($deployRequest->logger !== null) {
            $specServer->setLogger($deployRequest->logger);
        }
        $contractInfo = $specServer->loadContractInfoForWasmId($deployRequest->wasmHash);

        $sourceAddress = Address::fromAccountId($deployRequest->sourceAccountKeyPair->getAccountId());
        $createContractHostFunction = new CreateContractWithConstructorHostFunction(
            address: $sourceAddress,
            wasmId: $deployRequest->wasmHash,
            constructorArgs: $deployRequest->constructorArgs ?? [],
            salt: $deployRequest->salt);

        $builder = new InvokeHostFunctionOperationBuilder($createContractHostFunction);
        $op = $builder->build();
        $clientOptions = new ClientOptions(
            sourceAccountKeyPair: $deployRequest->sourceAccountKeyPair,
            contractId: "ignored",
            network: $deployRequest->network,
            rpcUrl: $deployRequest->rpcUrl,
            logger: $deployRequest->logger,
            server: $deployRequest->server
        );
        $options = new AssembledTransactionOptions(
            clientOptions:$clientOptions,
            methodOptions: $deployRequest->methodOptions,
            method: self::CONSTRUCTOR_FUNC,
            arguments: $deployRequest->constructorArgs,
            logger: $deployRequest->logger);

        $tx = AssembledTransaction::buildWithOp(operation: $op, options: $options);
        $response = $tx->signAndSend();
        $contractId = $response->getCreatedContractId();
        if ($contractId === null) {
            throw self::missingResult($response, "Could not get contract id for deployed contract");
        }
        $clientOptions->contractId = StrKey::encodeContractIdHex($contractId);
        if ($contractInfo !== null) {
            return new SorobanClient($contractInfo->specEntries, $clientOptions);
        }
        return SorobanClient::forClientOptions(options: $clientOptions);
    }

    /**
     * Deploys a new contract instance from a CAP-85 external reference and creates a
     * SorobanClient for it
     *
     * The executable of the new instance names an owner contract and a tag; the owner's
     * persistent entry under that tag holds the hash of the wasm the instance runs.
     * Nothing is installed as part of the deployment. The reference is resolved before
     * the transaction is built, so an unresolvable reference fails here instead of
     * on-chain.
     *
     * The create operation uses the CREATE_CONTRACT_V2 host function form with the given
     * constructor arguments (an empty vector when none are given), as deploy() does. For
     * the plain CREATE_CONTRACT form, build the operation directly with
     * CreateContractFromExternalRefHostFunction.
     * To attempt a deployment without the SDK reading the contract's metadata, build the operation
     * directly from CreateContractFromExternalRefWithConstructorHostFunction with
     * InvokeHostFunctionOperationBuilder.
     *
     * @param DeployFromExternalRefRequest $deployRequest Deployment parameters including the
     * executable owner, the tag, constructor args, and salt
     * @return SorobanClient The client for the newly deployed contract
     * @throws SorobanContractParserException If parsing the resolved code fails before deployment,
     * or when loading the contract by its ID after deployment if the initial code entry was missing
     * @throws SorobanSimulationException If an invocation or automatic restore simulation fails
     * @throws SorobanRestoreRequiredException If simulation data requires archived state
     * @throws SorobanSignaturesRequiredException If account authorizations still need signatures
     * @throws SorobanSendTransactionException If submission of the deployment or automatic restore is refused
     * @throws SorobanTransactionPendingException If polling expires for the deployment or automatic restore
     * @throws SorobanTransactionFailedException If the deployment or automatic restore fails on chain
     * @throws Exception If the reference does not resolve (the owner holds no entry under
     * the tag; the message shows the tag with anything that may be a secret seed replaced),
     * if deployment fails, or if the contract ID cannot be extracted
     * @throws \InvalidArgumentException If the reference is malformed (the owner is not a
     * contract address, or the tag entry does not hold a 32-byte wasm hash)
     * @throws GuzzleException If the RPC request fails
     */
    public static function deployFromExternalRef(DeployFromExternalRefRequest $deployRequest) : SorobanClient {
        $server = $deployRequest->server ?? new SorobanServer($deployRequest->rpcUrl);
        if ($deployRequest->logger !== null) {
            $server->setLogger($deployRequest->logger);
        }

        $ref = new XdrContractExecutableExternalRef(
            $deployRequest->executableOwner->toXdr(), $deployRequest->tag);
        $wasmId = $server->loadWasmIdForExternalRef($ref);
        if ($wasmId === null) {
            throw new Exception("external reference does not resolve: owner contract "
                . $deployRequest->executableOwner->toStrKey()
                . " holds no entry under tag " . SecretSeedRedaction::redactSecretSeeds($deployRequest->tag));
        }

        // Parse the resolved code before building the deployment transaction. A parser
        // error stops deployment. If the RPC has no code entry, load by contract id
        // after deployment; otherwise reuse the spec to avoid instance ingestion lag.
        $contractInfo = $server->loadContractInfoForWasmId($wasmId);

        $sourceAddress = Address::fromAccountId($deployRequest->sourceAccountKeyPair->getAccountId());
        $createContractHostFunction = new CreateContractFromExternalRefWithConstructorHostFunction(
            address: $sourceAddress,
            executableOwner: $deployRequest->executableOwner,
            tag: $deployRequest->tag,
            constructorArgs: $deployRequest->constructorArgs ?? [],
            salt: $deployRequest->salt);

        $builder = new InvokeHostFunctionOperationBuilder($createContractHostFunction);
        $op = $builder->build();
        $clientOptions = new ClientOptions(
            sourceAccountKeyPair: $deployRequest->sourceAccountKeyPair,
            contractId: "ignored",
            network: $deployRequest->network,
            rpcUrl: $deployRequest->rpcUrl,
            logger: $deployRequest->logger,
            server: $deployRequest->server
        );
        $options = new AssembledTransactionOptions(
            clientOptions:$clientOptions,
            methodOptions: $deployRequest->methodOptions,
            method: self::CONSTRUCTOR_FUNC,
            arguments: $deployRequest->constructorArgs,
            logger: $deployRequest->logger);

        $tx = AssembledTransaction::buildWithOp(operation: $op, options: $options);
        $response = $tx->signAndSend();
        $contractId = $response->getCreatedContractId();
        if ($contractId === null) {
            throw self::missingResult($response, "Could not get contract id for deployed contract");
        }
        $clientOptions->contractId = StrKey::encodeContractIdHex($contractId);
        if ($contractInfo !== null) {
            return new SorobanClient($contractInfo->specEntries, $clientOptions);
        }
        return SorobanClient::forClientOptions(options: $clientOptions);
    }

    /**
     * Installs contract WASM bytecode to the network
     *
     * Uploads the compiled contract WASM code to the ledger, making it available for deployment.
     * If the code is already installed (detected via simulation), the existing WASM hash is returned
     * without submitting a transaction unless force is true.
     *
     * @param InstallRequest $installRequest Installation parameters including WASM bytes
     * @param bool $force Force transaction submission even if code is already installed (default: false)
     * @return string The WASM hash (hex-encoded) of the installed contract code
     * @throws SorobanSimulationException If simulation validation fails, including an automatic restore simulation
     * @throws SorobanRestoreRequiredException If simulation data requires archived state
     * @throws SorobanSignaturesRequiredException If account authorizations still need signatures
     * @throws SorobanSendTransactionException If submission of the installation or automatic restore is refused
     * @throws SorobanTransactionPendingException If polling expires for the installation or automatic restore
     * @throws SorobanTransactionFailedException If the installation or automatic restore fails on chain
     * @throws GuzzleException If the RPC request fails
     * @throws Exception If installation fails or WASM hash cannot be extracted
     */
    public static function install(InstallRequest $installRequest, bool $force = false) : string {

        $uploadContractHostFunction = new UploadContractWasmHostFunction($installRequest->wasmBytes);
        $op = (new InvokeHostFunctionOperationBuilder($uploadContractHostFunction))->build();
        $clientOptions = new ClientOptions(
            sourceAccountKeyPair: $installRequest->sourceAccountKeyPair,
            contractId: "ignored",
            network: $installRequest->network,
            rpcUrl: $installRequest->rpcUrl,
            logger: $installRequest->logger,
            server: $installRequest->server
        );
        $options = new AssembledTransactionOptions(
            clientOptions:$clientOptions,
            methodOptions: new MethodOptions(),
            method: "ignored",
            logger: $installRequest->logger);

        $tx = AssembledTransaction::buildWithOp(operation: $op, options: $options);
        if (!$force && $tx->isReadCall()) {
            $simulationData = $tx->getSimulationData();
            $returnedValue = $simulationData->returnedValue;
            if ($returnedValue->bytes === null) {
                throw new Exception("Could not extract wasm hash from simulation result");
            } else {
                return bin2hex($returnedValue->bytes->value);
            }
        }
        $response = $tx->signAndSend(force: $force);
        $wasmHash = $response->getWasmId();

        if ($wasmHash === null) {
            throw self::missingResult($response, "Could not get wasm hash for installed contract");
        }
        return $wasmHash;
    }

    /**
     * Both a failed transaction and a success without result metadata yield a null value.
     *
     * @param GetTransactionResponse $response The final deployment or installation response
     * @param string $message The missing contract ID or WASM hash message
     * @return Exception The failure with its response, or a plain extraction error on success
     */
    private static function missingResult(GetTransactionResponse $response, string $message): Exception
    {
        if ($response->getStatus() !== GetTransactionResponse::STATUS_SUCCESS) {
            return new SorobanTransactionFailedException($message, $response);
        }
        return new Exception($message);
    }

    /**
     * Retrieves the contract ID of the contract this client represents
     *
     * @return string The C-prefixed contract ID address
     */
    public function getContractId() : string {
        return $this->options->contractId;
    }

    /**
     * Retrieves the contract specification entries
     *
     * @return array<XdrSCSpecEntry> Array of parsed spec entries from the contract WASM
     */
    public function getSpecEntries(): array
    {
        return $this->specEntries;
    }

    /**
     * Gets the contract specification utility for type conversion
     *
     * Returns a ContractSpec instance that can be used for advanced type conversion,
     * function argument parsing, and contract introspection.
     *
     * @return ContractSpec The contract spec utility
     */
    public function getContractSpec(): ContractSpec
    {
        return new ContractSpec($this->specEntries);
    }

    /**
     * Retrieves the client options configuration
     *
     * @return ClientOptions The client configuration
     */
    public function getOptions(): ClientOptions
    {
        return $this->options;
    }

    /**
     * Invokes a contract method with automatic read/write detection
     *
     * This is the main method for calling contract functions. It builds and simulates the transaction,
     * and for read-only calls returns the simulation result immediately. For state-changing calls,
     * it signs and sends the transaction, then waits for completion and returns the result.
     *
     * Read-only calls are detected automatically based on empty authorization and read-write footprint.
     *
     * @param string $name The name of the contract method to invoke
     * @param array<XdrSCVal>|null $args Array of XDR SCVal arguments for the method (optional)
     * @param bool $force Force signing and sending even for read-only calls (default: false)
     * @param MethodOptions|null $methodOptions Options for simulation, fees, and timeouts (optional)
     * @return XdrSCVal The method return value as an XDR SCVal
     * @throws SorobanSimulationException If simulation validation fails, including an automatic restore simulation
     * @throws SorobanRestoreRequiredException If simulation data requires archived state
     * @throws SorobanSignaturesRequiredException If account authorizations still need signatures
     * @throws SorobanSendTransactionException If submission of the invocation or automatic restore is refused
     * @throws SorobanTransactionPendingException If polling expires for the invocation or automatic restore
     * @throws SorobanTransactionFailedException If the invocation or automatic restore fails on chain
     * @throws GuzzleException If the RPC request fails
     * @throws Exception If the method does not exist or invocation fails
     */
    public function invokeMethod(string $name, ?array $args = null, bool $force = false, ?MethodOptions $methodOptions = null) : XdrSCVal {
        $tx = $this->buildInvokeMethodTx($name, $args, $methodOptions);

        if(!$force && $tx->isReadCall()) {
            return $tx->getSimulationData()->returnedValue;
        }

        $response = $tx->signAndSend(force:$force);
        if ($response->error !== null) {
            throw new Exception("invoke {$name} failed with message: {$response->error->message} and code: {$response->error->code}");
        }

        if ($response->getStatus() !== GetTransactionResponse::STATUS_SUCCESS) {
            throw new SorobanTransactionFailedException("invoke {$name} failed with result: {$response->resultXdr}", $response);
        }

        $result = $response->getResultValue();

        if ($result === null) {
            throw new Exception("could not extract return value from {$name} invocation");
        }
        return $result;
    }

    /**
     * Builds a transaction for invoking a contract method without sending it
     *
     * Creates and simulates an AssembledTransaction for the specified method. This is useful
     * when you need to inspect the transaction, sign authorization entries for multi-signature
     * workflows, or manually control the signing and sending process.
     *
     * Invocation simulation failures are retained on the returned transaction and raised by
     * AssembledTransaction::getSimulationData(), isReadCall() or sign(), also with force. Automatic restore simulation
     * failures propagate immediately as SorobanSimulationException with structured data.
     *
     * @param string $name The name of the contract method to invoke
     * @param array|null $args Array of XDR SCVal arguments for the method (optional)
     * @param MethodOptions|null $methodOptions Options for simulation, fees, and timeouts (optional)
     * @return AssembledTransaction The assembled transaction ready for signing and sending
     * @throws SorobanSimulationException If an automatic restore simulation fails, carrying its structured failure data
     * @throws SorobanRestoreRequiredException If the restore simulation itself requests restoration
     * @throws SorobanSendTransactionException If submission of the automatic restore is refused
     * @throws SorobanTransactionPendingException If polling expires before the restore outcome is known
     * @throws SorobanTransactionFailedException If the automatic restore fails on chain
     * @throws GuzzleException If the RPC request fails
     * @throws Exception If the method does not exist or transaction building fails
     */
    public function buildInvokeMethodTx(string $name, ?array $args = null, ?MethodOptions $methodOptions = null) : AssembledTransaction {
        if(!in_array($name, $this->methodNames)) {
            throw new Exception("Method '" . SecretSeedRedaction::redactSecretSeeds($name) . "' does not exist");
        }
        $options = new AssembledTransactionOptions(
            clientOptions: $this->options,
            methodOptions: $methodOptions ?? new MethodOptions(),
            method: $name,
            arguments: $args,
            logger: $this->options->logger,
            readOnly: $this->readOnly);
        return AssembledTransaction::build($options);
    }

    /**
     * Retrieves all available method names from the contract
     *
     * Returns the list of callable function names extracted from the contract specification,
     * excluding the constructor function.
     *
     * @return array<string> Array of method names available for invocation
     */
    public function getMethodNames(): array
    {
        return $this->methodNames;
    }

}