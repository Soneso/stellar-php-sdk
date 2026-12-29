<?php declare(strict_types=1);

// Copyright 2025 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDK\Soroban\Contract;

use GuzzleHttp\Exception\GuzzleException;
use Exception;
use DateTime;
use InvalidArgumentException;
use Soneso\StellarSDK\AbstractOperation;
use Soneso\StellarSDK\Account;
use Soneso\StellarSDK\Constants\NetworkConstants;
use Soneso\StellarSDK\Constants\StellarConstants;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\InvokeContractHostFunction;
use Soneso\StellarSDK\InvokeHostFunctionOperation;
use Soneso\StellarSDK\InvokeHostFunctionOperationBuilder;
use Soneso\StellarSDK\RestoreFootprintOperationBuilder;
use Soneso\StellarSDK\Soroban\AccountEd25519Signature;
use Soneso\StellarSDK\Soroban\Address;
use Soneso\StellarSDK\Soroban\Exceptions\SorobanRestoreRequiredException;
use Soneso\StellarSDK\Soroban\Exceptions\SorobanSendTransactionException;
use Soneso\StellarSDK\Soroban\Exceptions\SorobanSignaturesRequiredException;
use Soneso\StellarSDK\Soroban\Exceptions\SorobanSimulationException;
use Soneso\StellarSDK\Soroban\Exceptions\SorobanTransactionFailedException;
use Soneso\StellarSDK\Soroban\Exceptions\SorobanTransactionPendingException;
use Soneso\StellarSDK\Soroban\Requests\SimulateTransactionRequest;
use Soneso\StellarSDK\Soroban\Responses\GetTransactionResponse;
use Soneso\StellarSDK\Soroban\Responses\RestorePreamble;
use Soneso\StellarSDK\Soroban\Responses\SendTransactionResponse;
use Soneso\StellarSDK\Soroban\Responses\SimulateTransactionResponse;
use Soneso\StellarSDK\Soroban\ContractAddressGuard;
use Soneso\StellarSDK\Soroban\SecretSeedRedaction;
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\TimeBounds;
use Soneso\StellarSDK\Transaction;
use Soneso\StellarSDK\TransactionBuilder;
use Soneso\StellarSDK\Soroban\SorobanAddressCredentials;
use Soneso\StellarSDK\Soroban\SorobanAuthAddressGuard;
use Soneso\StellarSDK\Soroban\SorobanAuthorizationEntry;
use Soneso\StellarSDK\Soroban\SorobanCredentials;
use Soneso\StellarSDK\Soroban\SorobanDelegateSignature;
use Soneso\StellarSDK\Util\Hash;
use Soneso\StellarSDK\Xdr\XdrBuffer;
use Soneso\StellarSDK\Xdr\XdrDiagnosticEvent;
use Soneso\StellarSDK\Xdr\XdrJsonHelper;
use Soneso\StellarSDK\Xdr\XdrSCVal;
use Soneso\StellarSDK\Xdr\XdrSorobanCredentialsType;
use Soneso\StellarSDK\Xdr\XdrSorobanTransactionData;
use phpseclib3\Math\BigInteger;

/**
 * High-level transaction builder for Soroban smart contract interactions
 *
 * This class wraps a transaction-under-construction and provides convenient methods for the most
 * common Soroban workflows: simulating transactions, signing them, and sending them to the network.
 * It handles resource fees, footprint management, authorization entries, and automatic retries
 * for transactions that require state restoration.
 *
 * Most of the time, you will not construct an AssembledTransaction directly,
 * but instead receive one as the return value of a SorobanClient method.
 *
 * @package Soneso\StellarSDK\Soroban\Contract
 * @see SorobanClient For the high-level contract client that creates these transactions
 * @see https://developers.stellar.org/docs/smart-contracts Soroban Smart Contracts Documentation
 * @since 1.0.0
 *
 * Let's look at examples of how to use `AssembledTransaction` for a variety of
 * use-cases:
 *
 * #### 1. Simple read call
 *
 *  Since these only require simulation, you can get the `result` of the call
 *  right after constructing your `AssembledTransaction`:
 *
 * ```php
 *
 * $clientOptions = new ClientOptions(
 *      sourceAccountKeyPair: $sourceAccountKeyPair,
 *      contractId: 'C123…',
 *      network: Network::testnet(),
 *      rpcUrl: 'https://…',
 * );
 *
 * $txOptions = new AssembledTransactionOptions(
 *                  clientOptions: $clientOptions,
 *                  methodOptions: new MethodOptions(),
 *                  method: 'myReadMethod',
 *                  arguments: $args);
 *
 * $tx = AssembledTransaction::build($options);
 * $result = $tx->getSimulationData()->returnedValue;
 * ```
 *
 *
 * While that looks pretty complicated, most of the time you will use this in
 * conjunction with {@link SorobanClient}, which simplifies it to:
 *
 * ```php
 * $result = $client->invokeMethod(name: 'myReadMethod', args: $args);
 * ```
 *
 * #### 2. Simple write call
 *
 * For write calls that will be simulated and then sent to the network without
 * further manipulation, only one more step is needed:
 *
 * ```php
 * $tx = AssembledTransaction::build($options);
 * $response = $tx->signAndSend();
 *
 * if ($response->getStatus() === GetTransactionResponse::STATUS_SUCCESS) {
 *
 *     $result = $response->getResultValue();
 * }
 * ```
 *
 * If you are using it in conjunction with {@link SorobanClient}:
 *
 * ```php
 *  $result = $client->invokeMethod(name: 'myWriteMethod', args: $args);
 *  ```
 *
 * #### 3. More fine-grained control over transaction construction
 *
 * If you need more control over the transaction before simulating it, you can
 *  set various {@link MethodOptions} when constructing your
 *  `AssembledTransaction`. With a {@link SorobanClient}, this can be passed as an
 *  argument when calling `invokeMethod` or `buildInvokeMethodTx` :
 *
 * ```php
 * $methodOptions = new MethodOptions(
 *          fee: 10000,
 *          timeoutInSeconds: 20,
 *          simulate: false,
 * );
 *
 * $tx = $client->buildInvokeMethodTx(name: 'myWriteMethod', args: $args, methodOptions: $methodOptions);
 * ```
 *
 * Since we've skipped simulation, we can now edit the `raw` transaction builder and
 * then manually call `simulate`:
 *
 * ```php
 *  $tx->raw->setTimeBounds(new TimeBounds($opensAt, $closesAt));
 *  $tx->simulate();
 * ```
 *  If you need to inspect the simulation later, you can access it with
 *  `$tx->getSimulationData()`.
 *
 * #### 4. Multi-auth workflows
 *
 * Soroban, and Stellar in general, allows multiple parties to sign a
 * transaction.
 *
 * Let's consider an Atomic Swap contract. Alice wants to give some of her Token
 * A tokens to Bob for some of his Token B tokens.
 *
 * ```php
 * $swapMethodName = "swap";
 *
 * $amountA = XdrSCVal::forI128(new XdrInt128Parts(0,1000));
 * $minBForA = XdrSCVal::forI128(new XdrInt128Parts(0,4500));
 *
 * $amountB = XdrSCVal::forI128(new XdrInt128Parts(0,5000));
 * $minAForB = XdrSCVal::forI128(new XdrInt128Parts(0,950));
 *
 * $args = [
 *      Address::fromAccountId($aliceAccountId)->toXdrSCVal(),
 *      Address::fromAccountId($bobAccountId)->toXdrSCVal(),
 *      Address::fromContractId($tokenAContractId)->toXdrSCVal(),
 *      Address::fromContractId($tokenBContractId)->toXdrSCVal(),
 *      $amountA,
 *      $minBForA,
 *      $amountB,
 *      $minAForB
 * ];
 * ```
 *
 * Let's say Alice is also going to be the one signing the final transaction
 *  envelope, meaning she is the invoker. So your app, she
 *  simulates the `swap` call:
 *
 * ```php
 *  $tx = $atomicSwapClient->buildInvokeMethodTx(name: $swapMethodName, args: $args);
 *  ```
 * But your app can't `signAndSend` this right away, because Bob needs to sign
 *  it first. You can check this:
 *
 * ```php
 *  $whoElseNeedsToSign = tx->needsNonInvokerSigningBy()
 *  ```
 *
 * You can verify that `$whoElseNeedsToSign` is an array of length `1`,
 *  containing only Bob's public key.
 *
 * If you have Bob's secret key, you can sign it right away with:
 *
 * ```php
 * $bobsKeyPair = KeyPair::fromSeed('S...')
 * $tx->signAuthEntries(signerKeyPair: $bobsKeyPair);
 * ```
 * But if you don't have Bob's private key, and e.g. need to send it to another server for signing,
 * you can provide a callback function for signing the auth entry:
 *
 *  ```php
 *  $bobsPublicKeyKeyPair = KeyPair::fromAccountId($bobsAccountId);
 *  $tx->signAuthEntries(signerKeyPair: $bobPublicKeyKeyPair,
 *                      authorizeEntryCallback: function (SorobanAuthorizationEntry $entry,
 *                                                        Network $network) : SorobanAuthorizationEntry  {
 *
 *              // You can send it to some other server for signing by encoding it as a base64xdr string
 *              $base64Entry = $entry->toBase64Xdr();
 *              // send for signing ...
 *              // and on the other server you can decode it:
 *              $entryToSign = SorobanAuthorizationEntry::fromBase64Xdr($base64Entry);
 *              // sign it
 *              $entryToSign->sign($bobsSecretKeyPair, $network);
 *              // encode as a base64xdr string and send it back
 *              $signedBase64Entry = $entryToSign->toBase64Xdr();
 *              // here you can now decode it and return it
 *              return SorobanAuthorizationEntry::fromBase64Xdr($signedBase64Entry);
 *       },
 * );
 *  ```
 * If a smart wallet (a contract account, C...) has to authorize the call, or an account whose
 * signer is another key, use {@link AssembledTransaction::signAuthEntriesFor()}.
 *
 * To see an even more complicated example, where Alice swaps with Bob but the
 *  transaction is invoked by yet another party, check out in the SorobanClientTest.testAtomicSwap()
 */
class AssembledTransaction
{
    private const TRANSACTION_POLL_WAIT_SECONDS = 3.0;

    /**
     * @var TransactionBuilder|null The TransactionBuilder as constructed in `AssembledTransaction::build`
     * Feel free set `simulate: false` in the method options to modify
     *  this object before calling `tx->simulate()` manually. Example:
     *
     * ```php
     *  $methodOptions = new MethodOptions(
     *           simulate: false,
     *  );
     *
     *  $tx = $client->buildInvokeMethodTx(name: 'myWriteMethod', args: $args, methodOptions: $methodOptions);
     *  $tx->raw->setTimeBounds(new TimeBounds($opensAt, $closesAt));
     *  $tx->simulate();
     *  ```
     */
    public ?TransactionBuilder $raw = null;

    /**
     * The transaction that simulate() simulates and sign() signs. simulate() builds it from `$raw`
     * while it is null; after a successful automatic restore it holds the rebuilt transaction.
     */
    public ?Transaction $tx = null;

    /**
     * The response of the transaction simulation. This is set after the first call
     * to `simulate`.
     */
    public ?SimulateTransactionResponse $simulationResponse = null;

    /**
     * @var SimulateHostFunctionResult|null The result extracted from the simulation response if it was successful.
     * To receive this you can call `$tx->getSimulationData()`
     */
    private ?SimulateHostFunctionResult $simulationResult = null;

    /**
     * @var SorobanServer The Soroban server to use for all RPC calls. This is constructed from the
     *  `rpcUrl` in the constructor arguments.
     */
    private SorobanServer $server;

    /**
     * @var Transaction|null $signed The signed transaction. Null if not yet signed.
     */
    public ?Transaction $signed = null;

    /**
     * @var bool whether signAuthEntriesFor() signed auth entries that no successful simulation has enforced yet.
     */
    private bool $needsSimulation = false;

    /**
     * @var AssembledTransactionOptions the options for constructing and managing this AssembledTransaction.
     */
    public AssembledTransactionOptions $options;

    /**
     * Private constructor for AssembledTransaction
     *
     * Use the static factory methods AssembledTransaction::build or AssembledTransaction::buildWithOp
     * to create instances. The constructor initializes the Soroban RPC server connection.
     *
     * @param AssembledTransactionOptions $options Configuration options for the transaction
     */
    private function __construct(AssembledTransactionOptions $options)
    {
        $this->options= $options;
        $this->server = $options->clientOptions->server
            ?? new SorobanServer(endpoint: $options->clientOptions->rpcUrl);
        if ($options->logger !== null) {
            $this->server->setLogger($options->logger);
        }

    }

    /**
     * Constructs a new AssembledTransaction for invoking a contract method
     *
     * This is the main factory method for creating AssembledTransactions. It fetches the source
     * account from the network to get the current sequence number, builds a transaction with an
     * InvokeContractHostFunction operation, and optionally simulates it to get resource fees.
     *
     * If you need to use a different host function type (e.g., CreateContractWithConstructorHostFunction),
     * use AssembledTransaction::buildWithOp instead.
     *
     * The contract id must be a "C..." strkey or the contract hash as 64 hexadecimal characters.
     *
     * Invocation simulation failures are retained on the returned transaction and raised by
     * getSimulationData(), isReadCall() or sign(), also with force. Automatic restore simulation
     * failures propagate immediately as SorobanSimulationException with structured data.
     *
     * @param AssembledTransactionOptions $options Configuration including contract id, method name, and arguments
     * @return AssembledTransaction The assembled and optionally simulated transaction
     * @throws SorobanSimulationException If an automatic restore simulation fails, carrying events and a reported contract error
     * @throws SorobanRestoreRequiredException If the restore simulation itself requests restoration
     * @throws SorobanSendTransactionException If submission of the automatic restore is refused
     * @throws SorobanTransactionPendingException If polling expires before the restore outcome is known
     * @throws SorobanTransactionFailedException If the automatic restore fails on chain
     * @throws \InvalidArgumentException If the contract id is not a contract address, before any request
     * @throws GuzzleException If fetching the account or simulation fails
     * @throws Exception If transaction construction fails
     */
    public static function build(AssembledTransactionOptions $options): AssembledTransaction {
        $invokeContractHostFunction = new InvokeContractHostFunction($options->clientOptions->contractId,
            $options->method, $options->arguments);
        $builder = new InvokeHostFunctionOperationBuilder($invokeContractHostFunction);
        return self::buildWithOp($builder->build(), $options);
    }

    /**
     * Constructs an AssembledTransaction with a custom host function operation
     *
     * Use this factory method when you need to use a host function other than InvokeContractHostFunction,
     * such as CreateContractWithConstructorHostFunction for deploying contracts or
     * UploadContractWasmHostFunction for installing contract code.
     * An InvokeContractHostFunction must name a "C..." strkey or 64 hexadecimal characters.
     *
     * Invocation simulation failures are retained on the returned transaction and raised by
     * getSimulationData(), isReadCall() or sign(), also with force. Automatic restore simulation
     * failures propagate immediately as SorobanSimulationException with structured data.
     *
     * @param InvokeHostFunctionOperation $operation The host function operation to include in the transaction
     * @param AssembledTransactionOptions $options Configuration for the transaction
     * @return AssembledTransaction The assembled and optionally simulated transaction
     * @throws SorobanSimulationException If an automatic restore simulation fails, carrying events and a reported contract error
     * @throws SorobanRestoreRequiredException If the restore simulation itself requests restoration
     * @throws SorobanSendTransactionException If submission of the automatic restore is refused
     * @throws SorobanTransactionPendingException If polling expires before the restore outcome is known
     * @throws SorobanTransactionFailedException If the automatic restore fails on chain
     * @throws \InvalidArgumentException If an invoked contract id is not a contract address, before any request
     * @throws GuzzleException If fetching the account or simulation fails
     * @throws Exception If transaction construction fails
     */
    public static function buildWithOp(InvokeHostFunctionOperation $operation,
                                       AssembledTransactionOptions $options): AssembledTransaction {
        if ($operation->function instanceof InvokeContractHostFunction) {
            ContractAddressGuard::requireContractId($operation->function->contractId,
                ContractAddressGuard::CONTRACT_TO_INVOKE);
        }
        $tx = new AssembledTransaction(options: $options);
        $account = $tx->getSourceAccount();
        $tx->raw = new TransactionBuilder(sourceAccount: $account);
        $tx->raw->setTimeBounds(new TimeBounds((new DateTime())->modify("- " . NetworkConstants::DEFAULT_TIME_BOUNDS_OFFSET_SECONDS . " seconds"),
            (new DateTime())->modify("+ " . $tx->options->methodOptions->timeoutInSeconds ." seconds")));
        $tx->raw->addOperation($operation);
        $tx->raw->setMaxOperationFee($tx->options->methodOptions->fee);
        if ($options->methodOptions->simulate) {
            $tx->simulate();
        }
        return $tx;
    }

    /**
     * Simulates the transaction and updates it with the simulation results
     *
     * Calls the Soroban RPC simulateTransaction method to get resource fees and footprint data.
     * The results are applied to the transaction: Soroban transaction data, authorization entries
     * and the fee, which becomes the inclusion fee plus the response's minResourceFee. The inclusion
     * fee is the current fee less the resource fee of the attached Soroban data if the fee covers it.
     * A repeated call therefore replaces the previous resource fee, and a fee set with
     * Transaction::setFee() counts as the total.
     *
     * While the transaction holds no auth entries, the RPC server records the ones the call needs,
     * without running the __check_auth of a contract account. With auth entries the server enforces
     * them, so the resources cover the signature check and a refused signature fails the
     * simulation. After signAuthEntriesFor() the transaction needs such a simulation before sign().
     *
     * When restore is enabled and the response carries a restore preamble, a restore transaction is
     * signed and sent with the source account keypair of the client options. After its success the
     * transaction is rebuilt on the current sequence number of its own source account, with its
     * operations, memo, preconditions, inclusion fee and Soroban data, and simulated again with the
     * same restore decision. When the transaction carries Soroban data, the rebuilt data has a
     * resource fee of zero and the rebuilt transaction has no auth entries. While the simulation
     * after signAuthEntriesFor() is due, it keeps all its auth entries. A failed automatic restore stops
     * re-simulation and exposes the restore response through SorobanTransactionFailedException.
     *
     * Invocation simulation failures are retained in simulationResponse until getSimulationData(),
     * isReadCall() or sign() reports them. sign() with force does so only while the transaction holds no
     * Soroban data of an earlier simulation, or while the simulation after signAuthEntriesFor() is due.
     * Automatic restore simulation failures propagate immediately with their events and reported
     * contract error.
     *
     * @param bool|null $restore Whether to automatically restore expired ledger entries. If null, uses the
     *                          restore setting from method options. If true, automatically handles archived
     *                          entries by building and executing a RestoreFootprint transaction before re-simulating.
     *                          Requires source account keypair with private key. Default: null (uses method options)
     * @return void
     * @throws SorobanSimulationException If an automatic restore simulation fails, carrying its structured failure data
     * @throws SorobanRestoreRequiredException If the restore simulation itself requests restoration
     * @throws SorobanSendTransactionException If submission of the automatic restore is refused
     * @throws SorobanTransactionPendingException If polling expires before the restore outcome is known
     * @throws SorobanTransactionFailedException If the automatic restore fails on chain
     * @throws Exception If the transaction is not assembled or the restore cannot be built or signed
     * @throws Exception If a restore would run and the transaction was built by a read-only client
     *  (AssembledTransactionOptions::$readOnly), which has no keypair to sign the restore with
     * @throws GuzzleException If the RPC request fails
     * @see getSimulationData() For accessing the simulation results
     */
    public function simulate(?bool $restore = null) : void {
        if ($this->tx === null) {
            if ($this->raw === null) {
                throw new Exception('Transaction has not yet been assembled; call "AssembledTransaction.build" first.');
            }
            $this->tx = $this->raw->build();
        }

        $shouldRestore = $restore ?? $this->options->methodOptions->restore;
        $this->simulationResult = null;
        // Thread useUpgradedAuth from MethodOptions into the request; the key is always sent with the
        // current flag value. RPCs without Protocol 27 support silently ignore the flag.
        $this->simulationResponse = $this->server->simulateTransaction(new SimulateTransactionRequest(
            transaction: $this->tx,
            useUpgradedAuth: $this->options->methodOptions->useUpgradedAuth,
        ));
        if ($shouldRestore && $this->simulationResponse->restorePreamble !== null) {
            if ($this->options->readOnly) {
                throw $this->readOnlyRefusal();
            }
            if ($this->options->clientOptions->sourceAccountKeyPair->getPrivateKey() === null) {
                throw new Exception('Source account keypair has no private key, but needed for automatic restore.');
            }
            $result = $this->restoreFootprint($this->simulationResponse->restorePreamble);
            if ($result->status === GetTransactionResponse::STATUS_SUCCESS) {
                $this->tx = $this->rebuiltOnCurrentSequence($this->tx);
                $this->simulate($shouldRestore);
                return;
            }
            throw new SorobanTransactionFailedException(
                "Automatic restore failed! You set 'restore: true' but the \n" .
                "            attempted restore did not work. Status: {$result->status} , transaction result xdr: {$result->resultXdr}",
                $result
            );
        }
        if ($this->simulationResponse->transactionData !== null) { //success
            // The inclusion fee depends on the resource fee of the data replaced below.
            $this->tx->setFee(self::inclusionFee($this->tx));
            $this->tx->setSorobanTransactionData($this->simulationResponse->transactionData);
            $this->tx->addResourceFee($this->simulationResponse->minResourceFee);
            $this->tx->setSorobanAuth($this->simulationResponse->getSorobanAuth());
        }
        if (!self::simulationFailed($this->simulationResponse) && $this->simulationResponse->restorePreamble === null) {
            $this->needsSimulation = false;
        }
    }

    /**
     * Signs the transaction and sends it to the network, waiting for completion
     *
     * Signs the transaction with the source account's private key, submits it to the network,
     * and polls for transaction completion up to the configured timeout. Read-only calls will
     * throw an exception unless force is set to true.
     *
     * After signAuthEntriesFor() it first calls simulate(), unless a simulate() since then succeeded or
     * account signatures are still missing. A signature that the simulation refuses ends in a
     * SorobanSimulationException, also with force, and nothing is sent. A read-only client and a key pair
     * without private key are refused before that simulation.
     *
     * @param KeyPair|null $sourceAccountKeyPair The keypair with private key to sign with (overrides options)
     * @param bool $force Force signing and sending even if it is a read-only call (default: false)
     * @return GetTransactionResponse The final response, including status FAILED for an on-chain failure
     * @throws SorobanSimulationException If the simulation failed. With force only if the transaction holds no
     *  Soroban data of an earlier simulation, or if the simulation that signAuthEntriesFor() requires fails
     * @throws SorobanRestoreRequiredException If signing without force finds archived state, or if the
     *  simulation that signAuthEntriesFor() requires does
     * @throws SorobanSignaturesRequiredException If account authorizations still need signatures
     * @throws SorobanSendTransactionException If the RPC does not confirm submission
     * @throws SorobanTransactionPendingException If polling expires before the outcome is known
     * @throws SorobanTransactionFailedException If an automatic restore fails on chain
     * @throws Exception If signing fails, the client is read-only or the submission lacks a hash
     * @throws GuzzleException If the sendTransaction request or a request of the simulation fails
     * @see sign() For signing without sending
     * @see send() For sending an already-signed transaction
     */
    public function signAndSend(?KeyPair $sourceAccountKeyPair = null, bool $force = false) : GetTransactionResponse {
        if ($this->signed === null) {
            if ($this->needsSimulation && $this->getBlockingNonInvokerSigners() === []) {
                $this->requireSourceSigner($sourceAccountKeyPair);
                $this->simulate();
            }
            $this->sign($sourceAccountKeyPair, $force);
        }
        return $this->send();
    }

    /**
     * Sends the signed transaction to the network and waits for completion
     *
     * Submits the transaction via the sendTransaction RPC method and polls getTransaction
     * for SUCCESS or FAILED until the polling deadline.
     *
     * @return GetTransactionResponse The final response, including status FAILED for an on-chain failure
     * @throws SorobanSendTransactionException If the RPC does not confirm submission
     * @throws SorobanTransactionPendingException If polling expires before the outcome is known
     * @throws Exception If the transaction has not been signed or the submission lacks a hash
     * @throws Exception If the transaction was built by a read-only client (AssembledTransactionOptions::$readOnly),
     *  before any request, also when $signed was set by hand
     * @throws GuzzleException If the sendTransaction request fails
     */
    public function send() :GetTransactionResponse {
        if ($this->options->readOnly) {
            throw $this->readOnlyRefusal();
        }
        if ($this->signed === null) {
            throw new Exception("The transaction has not yet been signed. Run `sign` first, or use `signAndSend` instead.");
        }
        $sendTxResponse = $this->server->sendTransaction($this->signed);
        // A PENDING submission was accepted into the queue, and a DUPLICATE one
        // names a transaction the network already knows, so both poll to their
        // true outcome. Any other status reports a submission the network did
        // not accept, so polling its hash cannot find a result.
        if ($sendTxResponse->status !== SendTransactionResponse::STATUS_PENDING
            && $sendTxResponse->status !== SendTransactionResponse::STATUS_DUPLICATE) {
            $message = "Send transaction failed with status: " . ($sendTxResponse->status ?? "unknown");
            if ($sendTxResponse->errorResultXdr !== null) {
                $message .= ", error result xdr: {$sendTxResponse->errorResultXdr}";
                try {
                    $parsed = $sendTxResponse->getErrorXdrTransactionResult();
                    if ($parsed !== null) {
                        $message .= ", parsed error: " . $parsed->toJson();
                    }
                } catch (Exception $e) {
                    $message .= " (could not parse error XDR: {$e->getMessage()})";
                }
            }
            if ($sendTxResponse->diagnosticEvents !== null && count($sendTxResponse->diagnosticEvents) > 0) {
                $eventsXdr = array_map(
                    fn (XdrDiagnosticEvent $event) => $event->toBase64Xdr(),
                    $sendTxResponse->diagnosticEvents,
                );
                $message .= ", diagnostic events: " . implode(", ", $eventsXdr);
            }
            throw new SorobanSendTransactionException($message, $sendTxResponse);
        }
        if ($sendTxResponse->hash === null) {
            throw new Exception("Send transaction response carries no transaction hash");
        }
        return $this->pollStatus($sendTxResponse->hash);
    }

    /**
     * Signs the transaction with the source account's private key
     *
     * Signs the transaction envelope with the invoker's keypair. This does not submit the transaction.
     * The original transaction object is cloned before signing to preserve the unsigned version.
     * Read-only calls will throw an exception unless force is set to true. Multi-signature transactions
     * should use signAuthEntries for additional signers.
     *
     * This method makes no request. After signAuthEntriesFor() it needs a successful simulate() first,
     * also with force, so that the resources cover the signature check.
     *
     * @security WARNING: This method requires access to private keys. Never expose private keys in client-side
     *           code, logs, or error messages. Use secure key storage such as hardware wallets or key management
     *           systems. Never send private keys over unencrypted connections. For production applications,
     *           implement signing on secure backend servers with proper key management infrastructure.
     *
     * @param KeyPair|null $sourceAccountKeyPair The keypair with private key to sign with (overrides options)
     * @param bool $force Force signing even if it is a read-only call (default: false)
     * @return void Sets the $signed property to the signed transaction clone
     * @throws SorobanSimulationException If the simulation failed. With force only if the transaction holds no
     *  Soroban data of an earlier simulation, or if the simulation that signAuthEntriesFor() requires failed
     * @throws SorobanRestoreRequiredException If signing without force finds archived state, or if the
     *  simulation that signAuthEntriesFor() requires did
     * @throws SorobanSignaturesRequiredException If account authorizations still need signatures
     * @throws Exception If simulation or the private key is missing, or the call is read-only without force
     * @throws Exception If simulate() was not called after signAuthEntriesFor()
     * @throws Exception If the transaction was built by a read-only client (AssembledTransactionOptions::$readOnly),
     *  also with force or a keypair override
     * @see signAuthEntries() For signing authorization entries in multi-signature workflows
     * @see signAuthEntriesFor() For signing the authorization entries of a contract account
     * @see signAndSend() For signing and sending in a single operation
     */
    public function sign(?KeyPair $sourceAccountKeyPair = null, bool $force = false) : void {
        if($this->tx === null) {
            throw new Exception("Transaction has not yet been simulated");
        }
        if (!$force && $this->isReadCall()) {
            throw new Exception( "This is a read call. It requires no signature or sending. " .
                "Use `force: true` to sign and send anyway.");
        }
        $signerKp = $this->requireSourceSigner($sourceAccountKeyPair);

        // Every unsigned account node of an address-arm entry blocks, at the top level and in
        // the delegate tree. Contract addresses never block.
        $blockingSigners = $this->getBlockingNonInvokerSigners();
        if (count($blockingSigners) > 0) {
            throw new SorobanSignaturesRequiredException("Transaction requires signatures from multiple signers. " .
                "See `needsNonInvokerSigningBy` for details.");
        }

        if ($this->needsSimulation) {
            // Throws the failure when the last simulation failed.
            $this->getSimulationData();
            throw new Exception("The auth entries were signed with `signAuthEntriesFor` after the last simulation. " .
                "Call `simulate` before `sign`, so that the resources cover the signature check.");
        }

        if ($this->simulationResponse !== null && self::simulationFailed($this->simulationResponse)
            && $this->tx->getSorobanTransactionData() === null) {
            // The network accepts no contract call without Soroban data. Throws the failure.
            $this->getSimulationData();
        }

        $clonedTx = clone $this->tx;
        $clonedTx->sign($signerKp, $this->options->clientOptions->network);
        $this->signed = $clonedTx;
    }

    /**
     * Returns the key pair that signs the transaction envelope.
     *
     * @param KeyPair|null $sourceAccountKeyPair the key pair to use instead of the one of the client options
     * @return KeyPair the key pair with its private key
     * @throws Exception If the transaction was built by a read-only client, or the key pair has no private key
     */
    private function requireSourceSigner(?KeyPair $sourceAccountKeyPair): KeyPair
    {
        if ($this->options->readOnly) {
            throw $this->readOnlyRefusal();
        }
        $signerKp = $sourceAccountKeyPair ?? $this->options->clientOptions->sourceAccountKeyPair;
        if ($signerKp->getPrivateKey() === null) {
            throw new Exception('Source account keypair has no private key, but needed for signing.');
        }
        return $signerKp;
    }

    /**
     * Signs and updates the auth entries related to the public key of the $signerKeyPair provided.
     *
     * @security WARNING: This method handles sensitive authorization entries and private keys. When using a custom
     *           authorization callback, ensure the callback securely handles sensitive data and validates the
     *           authorization entry before signing. Never send unencrypted private keys over the network. Implement
     *           proper key management and consider using hardware security modules for production environments.
     *           If transmitting entries for remote signing, use secure channels and validate all returned data.
     *
     * @param KeyPair $signerKeyPair The keypair of the signer for the auth entry.
     *  By default, this function will sign all auth entries that are connected to the signerKeyPair public key by using SorobanAuthorizationEntry->sign().
     *  The signerKeyPair must contain the private key for signing for this default case. If you don't have the signer's private key, provide the signers
     *  KeyPair containing only the public key and provide a callback function for signing by using the $authorizeEntryCallback parameter.
     * @param callable|null $authorizeEntryCallback an optional callback used to sign the auth entry.
     *  By default, the function will use SorobanAuthorizationEntry->sign(). If you need to sign on another server or
     *  if you have a pro use-case and need to use your own function rather than the default `SorobanAuthorizationEntry->sign()`
     *  function you can do that by providing a callback function here! Your function needs to take following arguments: (SorobanAuthorizationEntry $entry, Network $network)
     *  and it must return the signed SorobanAuthorizationEntry.
     * @param int|null $validUntilLedgerSeq When to set each auth entry to expire. Could be any number of blocks in
     *  the future. Defaults to the stored expiration when any node carries a signature,
     *  otherwise current sequence + 100. A conflicting explicit expiration throws.
     *  Auth entries are replaced only after every signing step succeeds.
     *
     * @return void
     * @throws GuzzleException If the RPC request fails
     * @throws Exception If no auth entries need signing, signer address not found, or transaction not simulated
     * @throws \InvalidArgumentException If an entry to sign has a muxed account (M...) or muxed contract (W...)
     * credential address; it is refused before its expiration is written or the callback runs
     * @see sign() For signing the main transaction envelope
     * @see signAuthEntriesFor() For signing for a contract account, or for an account with another signer key
     * @see needsNonInvokerSigningBy() For determining which accounts need to sign
     */
    public function signAuthEntries(KeyPair $signerKeyPair, ?callable $authorizeEntryCallback = null, ?int $validUntilLedgerSeq = null) : void {

        $signerAddress = $signerKeyPair->getAccountId();

        if ($authorizeEntryCallback === null) {
            $neededSigning = $this->needsNonInvokerSigningBy();
            if (count($neededSigning) === 0) {
                throw new Exception("No unsigned non-invoker auth entries; maybe you already signed?");
            }
            if (!in_array($signerAddress, $neededSigning)) {
                throw new Exception("No auth entries for public key {$signerAddress}");
            }
            if ($signerKeyPair->getPrivateKey() === null) {
                throw new Exception("You must provide a signer keypair containing the private key.");
            }
        }

        $network = $this->options->clientOptions->network;
        $this->signEntriesWithNode($signerAddress, $validUntilLedgerSeq,
            function (SorobanAuthorizationEntry $entry) use ($signerKeyPair, $authorizeEntryCallback, $signerAddress, $network) {
                if ($authorizeEntryCallback !== null) {
                    return $authorizeEntryCallback($entry, $network);
                }
                $entry->sign(signer: $signerKeyPair, network: $network, forAddress: $signerAddress);
                return $entry;
            });
    }

    /**
     * Signs the auth entries of an address with a signer that the address accepts.
     *
     * Use it for a smart wallet, a contract account (C...) whose __check_auth verifies the signature, and
     * for an account (G...) whose signer is another key than its master key. For an account that signs with
     * its own key, signAuthEntries() is enough.
     *
     * The signature goes to every node with this address: the top-level credentials of an entry and its
     * delegates at any depth.
     *
     * A key pair signs in the form of an account signature, a vector of public key and signature pairs. If
     * the address needs several signers, call the method once for each, in any order: the signatures stay
     * sorted by public key, as the network demands, and a key that signed already is not added again.
     *
     * ```php
     * $tx = $sac->transfer(Address::fromContractId($walletId), $recipient, 1000);
     * $tx->signAuthEntriesFor($walletId, $signerKeyPair);
     * $response = $tx->signAndSend();
     * ```
     *
     * A callback serves a wallet that checks another kind of signature, or a signer on another server. It
     * runs once for each entry that has a node with this address, and gets the 32 bytes that the wallet's
     * __check_auth verifies and the preimage they are the SHA-256 hash of, which shows what is signed. The
     * value it returns is the complete signature in the form that the wallet expects. It replaces an
     * earlier signature of this address, so a callback for a second signer has to return the first
     * signature too.
     *
     * ```php
     * // The wallet of this example takes the 64 signature bytes of a remote signer.
     * $tx->signAuthEntriesFor($walletId,
     *     fn (string $payload, XdrHashIDPreimage $preimage): XdrSCVal => XdrSCVal::forBytes($remoteSigner->sign($payload)));
     * ```
     *
     * The transaction needs a new simulation afterwards. The first one runs without the signatures: it
     * leaves out the __check_auth of a wallet and counts one signature for an account. Its resources,
     * above all the CPU instructions, therefore do not cover the check of a wallet or of several signers,
     * and the transaction can fail on the network. The new fee is usually lower, because the first one
     * includes the rent for the longest possible signature expiration. signAndSend() runs the simulation.
     * Call simulate() yourself to look at the fee first, or if you use sign() and send(). $signed becomes
     * null, so a transaction signed before this call is not sent.
     *
     * @security WARNING: The signature authorizes the invocations of the entry. Check what is signed before you
     *           sign for a transaction that somebody else built, and use a secure channel to a remote signer.
     *
     * @param string $address The account (G...) or the contract, as C... or as 64 hexadecimal characters
     * @param KeyPair|callable $signer The key pair with the private key, or a callback with the signature
     *  function (string $payload, XdrHashIDPreimage $preimage): XdrSCVal
     * @param int|null $validUntilLedgerSeq The ledger until which the signature is valid. Defaults to the stored
     *  expiration when any node of the entry carries a signature, otherwise to the latest ledger + 100. A value that
     *  conflicts with the stored expiration of a signed entry throws.
     *  The bytes to sign depend on this ledger, so a signature made in an earlier request needs the same value again.
     *  Auth entries are replaced only after every signing step succeeds.
     * @return void
     * @throws InvalidArgumentException If the address is neither an account nor a contract, before any request
     * @throws InvalidArgumentException If the callback returns something else than an XdrSCVal, the expiration conflicts,
     *  an existing signature has another form than the one of a key pair, or the entry has a muxed credential address
     * @throws GuzzleException If the RPC request for the latest ledger fails
     * @throws Exception If no auth entry has a node with the address, the key pair has no private key, or the
     *  transaction has not been simulated
     * @see signAuthEntries() For an account that signs with its own key
     * @see needsNonInvokerSigningBy() For the addresses that have not signed yet
     */
    public function signAuthEntriesFor(string $address, KeyPair|callable $signer, ?int $validUntilLedgerSeq = null): void
    {
        $strKey = self::requireSigningAddress($address);
        if ($signer instanceof KeyPair && $signer->getPrivateKey() === null) {
            throw new Exception("You must provide a signer keypair containing the private key.");
        }

        $signed = $this->signEntriesWithNode($strKey, $validUntilLedgerSeq,
            function (SorobanAuthorizationEntry $entry) use ($strKey, $signer): SorobanAuthorizationEntry {
                $preimage = $entry->buildPreimage($this->options->clientOptions->network);
                $payload = Hash::generate($preimage->encode());
                $nodes = self::nodesWithAddress($entry->credentials, $strKey);
                if ($signer instanceof KeyPair) {
                    $signature = new AccountEd25519Signature($signer->getPublicKey(), $signer->sign($payload));
                    foreach ($nodes as $node) {
                        $node->signature = self::withAccountSignature($node->signature, $signature, $strKey);
                    }
                    return $entry;
                }
                $value = $signer($payload, $preimage);
                if (!$value instanceof XdrSCVal) {
                    throw new InvalidArgumentException("The callback that signs for {$strKey} must return an XdrSCVal, got "
                        . get_debug_type($value));
                }
                foreach ($nodes as $node) {
                    // SorobanAuthorizationEntry::sign() appends to the value of a node in place.
                    $node->signature = clone $value;
                }
                return $entry;
            });
        if (!$signed) {
            throw new Exception("No auth entries for address {$strKey}");
        }
        $this->signed = null;
        $this->needsSimulation = true;
    }

    /**
     * Returns the strkey of the account or contract that signAuthEntriesFor() signs for.
     *
     * @param string $address the address as given
     * @return string the account (G...) or contract (C...) strkey
     * @throws InvalidArgumentException for any other value; the message never holds a secret seed
     */
    private static function requireSigningAddress(string $address): string
    {
        $parsed = Address::fromAnyId($address);
        if ($parsed === null || !in_array($parsed->type, [Address::TYPE_ACCOUNT, Address::TYPE_CONTRACT], true)) {
            throw new InvalidArgumentException('The address to sign for must be an account (G...) or a contract '
                . '(C... or 64 hexadecimal characters), got: '
                . (SecretSeedRedaction::seedKind($address) ?? XdrJsonHelper::safePreview($address)));
        }
        return $parsed->toStrKey();
    }

    /**
     * Returns the signature value of a node with the signature of one more key pair, sorted by raw public
     * key. The network demands this order for an account and refuses two signatures of one key. A key that
     * signed already keeps its signature.
     *
     * @param XdrSCVal $current the signature value of the node
     * @param AccountEd25519Signature $signature the signature to add
     * @param string $address the strkey of the node, for the error message
     * @return XdrSCVal the new signature value
     * @throws InvalidArgumentException if the node carries a signature of another form
     */
    private static function withAccountSignature(XdrSCVal $current, AccountEd25519Signature $signature, string $address): XdrSCVal
    {
        $signatures = self::accountSignaturesByPublicKey($current);
        if ($signatures === null) {
            throw new InvalidArgumentException("The existing signature of {$address} is not in the form of an account "
                . "signature, so a key pair cannot add to it. Pass a callback that returns the complete signature.");
        }
        $signatures[$signature->publicKey] ??= $signature->toXdrSCVal();
        ksort($signatures, SORT_STRING);
        return XdrSCVal::forVec(array_values($signatures));
    }

    /**
     * Returns the single signatures of an account signature, a vector of public key and signature pairs.
     *
     * @param XdrSCVal $value the signature value of a node
     * @return array<string, XdrSCVal>|null the signatures by raw public key, empty for an unsigned node, or
     *  null if the value has another form
     */
    private static function accountSignaturesByPublicKey(XdrSCVal $value): ?array
    {
        if (!SorobanAuthorizationEntry::carriesSignature($value)) {
            return [];
        }
        if ($value->vec === null) {
            return null;
        }
        $signatures = [];
        foreach ($value->vec as $element) {
            $publicKey = self::publicKeyOfAccountSignature($element);
            if ($publicKey === null) {
                return null;
            }
            $signatures[$publicKey] = $element;
        }
        return $signatures;
    }

    /**
     * Returns the raw public key of a value that has the form AccountEd25519Signature::toXdrSCVal() writes.
     *
     * @param XdrSCVal $value the value to read
     * @return string|null the 32 bytes of the public key, or null if the value has another form
     */
    private static function publicKeyOfAccountSignature(XdrSCVal $value): ?string
    {
        $fields = $value->map ?? [];
        if (count($fields) !== 2 || $fields[0]->key->sym !== 'public_key' || $fields[1]->key->sym !== 'signature') {
            return null;
        }
        $publicKey = $fields[0]->val->bytes?->getValue();
        $signature = $fields[1]->val->bytes?->getValue();
        if ($publicKey === null || strlen($publicKey) !== StellarConstants::ED25519_PUBLIC_KEY_LENGTH_BYTES
            || $signature === null || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return null;
        }
        return $publicKey;
    }

    /**
     * Signs a copy of every auth entry that has a node with the given address and attaches the copies
     * after all of them are signed. Sets the expiration of a copy before it is signed.
     *
     * @param string $address the account (G...) or contract (C...) strkey
     * @param int|null $validUntilLedgerSeq the requested expiration, or null for the stored one of a signed
     *  entry and the default one of an unsigned entry
     * @param callable $signEntry gets the copy and returns the signed entry
     * @return bool whether any entry has such a node
     * @throws GuzzleException If the RPC request for the latest ledger fails
     * @throws InvalidArgumentException If the expiration conflicts or the credential address is muxed
     * @throws Exception If the transaction has not been simulated or holds no invoke host function operation
     */
    private function signEntriesWithNode(string $address, ?int $validUntilLedgerSeq, callable $signEntry): bool
    {
        if ($this->tx === null) {
            throw new Exception("Transaction has not yet been simulated");
        }
        $ops = $this->tx->getOperations();
        if (count($ops) === 0) {
            throw new Exception("Unexpected Transaction type; no operations found.");
        }
        $invokeHostFuncOp = $ops[0];
        if (!($invokeHostFuncOp instanceof InvokeHostFunctionOperation)) {
            throw new Exception("Unexpected Transaction type; no invoke host function operations found.");
        }

        $signed = false;
        $defaultExpirationLedger = null;
        $authEntries = $invokeHostFuncOp->auth;
        foreach ($authEntries as $i => $entry) {
            $credentials = $entry->credentials;
            // Source-account entries require no signature; skip them.
            if ($credentials->isSourceAccount()) {
                continue;
            }
            // Reject unknown arms rather than silently skipping them.
            if (!$credentials->isAddressBased()) {
                throw new Exception("Unsupported SorobanCredentials arm ({$credentials->credentialType}) in auth entry {$i}");
            }
            if (self::nodesWithAddress($credentials, $address) === []) {
                continue;
            }

            $entry = SorobanAuthorizationEntry::fromBase64Xdr($entry->toBase64Xdr());
            $topCreds = $entry->credentials->getAddressCredentials();
            if ($topCreds !== null) {
                SorobanAuthAddressGuard::requireCredentialAddress($topCreds->address);
                $topCreds->signatureExpirationLedger = $entry->resolveSignatureExpirationLedger($validUntilLedgerSeq)
                    ?? ($defaultExpirationLedger ??= $this->defaultExpirationLedger());
            }
            $authEntries[$i] = $signEntry($entry);
            $signed = true;
        }
        $this->tx->setSorobanAuth($authEntries);
        return $signed;
    }

    /**
     * Fetches the latest ledger and returns the expiration ledger of an auth entry without a requested one.
     *
     * @return int the latest ledger sequence plus the default offset
     * @throws GuzzleException If the RPC request fails
     * @throws Exception If the response carries no ledger sequence
     */
    private function defaultExpirationLedger(): int
    {
        $latest = $this->server->getLatestLedger();
        if ($latest->sequence === null) {
            throw new Exception("Could not fetch latest ledger sequence from server");
        }
        return $latest->sequence + StellarConstants::DEFAULT_LEDGER_EXPIRATION_OFFSET;
    }

    /**
     * Returns the nodes of the credentials that have the given address: the top-level credentials and
     * the delegates at any depth.
     *
     * @param SorobanCredentials $credentials the credentials of any address arm
     * @param string $address the account (G...) or contract (C...) strkey
     * @return array<SorobanAddressCredentials|SorobanDelegateSignature> the matching nodes
     */
    private static function nodesWithAddress(SorobanCredentials $credentials, string $address): array
    {
        $nodes = $credentials->credentialType === XdrSorobanCredentialsType::SOROBAN_CREDENTIALS_ADDRESS_WITH_DELEGATES
            ? self::delegatesWithAddress($credentials->addressWithDelegates->delegates ?? [], $address, 0)
            : [];
        $topCreds = $credentials->getAddressCredentials();
        if ($topCreds?->address->toStrKey() === $address) {
            $nodes[] = $topCreds;
        }
        return $nodes;
    }

    /**
     * Returns the nodes of a delegate tree that have the given address. The depth limit is the one of
     * the walk that finds the nodes blocking sign(), so that each of them can be signed.
     *
     * @param array<SorobanDelegateSignature> $delegates the delegates to search
     * @param string $address the strkey to match against the node addresses
     * @param int $depth the nesting depth of the delegates
     * @return array<SorobanDelegateSignature> the matching nodes
     */
    private static function delegatesWithAddress(array $delegates, string $address, int $depth): array
    {
        if ($depth > XdrBuffer::RECURSION_LIMIT) {
            return [];
        }
        $nodes = [];
        foreach ($delegates as $delegate) {
            if ($delegate->address->toStrKey() === $address) {
                $nodes[] = $delegate;
            }
            array_push($nodes, ...self::delegatesWithAddress($delegate->nestedDelegates, $address, $depth + 1));
        }
        return $nodes;
    }

    /**
     * Returns the account (G...) addresses whose missing signatures block submission.
     *
     * A node is unsigned when its signature value is void or an empty vector
     * (see SorobanAuthorizationEntry::carriesSignature()). An address blocks when it is:
     * - the unsigned top-level account of an ADDRESS, ADDRESS_V2 or WITH_DELEGATES entry, or
     * - an unsigned account node at any depth of the delegate tree of a WITH_DELEGATES entry.
     *
     * The host authenticates an account with the signatures of its own node, whatever the
     * delegate nodes of its entry carry (CAP-71). Contract (C...) addresses never block: the
     * contract's __check_auth decides which signature value it accepts.
     * needsNonInvokerSigningBy() lists every unsigned node, so every blocking address appears
     * in its list.
     *
     * @return array<string> G-address strkeys that block submission
     * @throws Exception if the transaction has not yet been simulated
     */
    private function getBlockingNonInvokerSigners(): array
    {
        if ($this->tx === null) {
            throw new Exception("Transaction has not yet been simulated");
        }
        $ops = $this->tx->getOperations();
        if (count($ops) === 0) {
            return [];
        }
        $invokeHostFuncOp = $ops[0];
        if (!($invokeHostFuncOp instanceof InvokeHostFunctionOperation)) {
            return [];
        }

        /** @var array<string> $blocking */
        $blocking = [];
        $authEntries = $invokeHostFuncOp->auth;

        foreach ($authEntries as $entry) {
            $credType = $entry->credentials->credentialType;
            if ($credType === XdrSorobanCredentialsType::SOROBAN_CREDENTIALS_SOURCE_ACCOUNT) {
                continue;
            }

            // Top-level node of any address arm; a contract address has no accountId.
            $topCreds = $entry->credentials->getAddressCredentials();
            if ($topCreds !== null && !SorobanAuthorizationEntry::carriesSignature($topCreds->signature)) {
                $topStrkey = $topCreds->getAddress()->accountId;
                if ($topStrkey !== null && !in_array($topStrkey, $blocking, true)) {
                    $blocking[] = $topStrkey;
                }
            }

            // Delegate nodes (ADDRESS_WITH_DELEGATES only).
            if ($credType === XdrSorobanCredentialsType::SOROBAN_CREDENTIALS_ADDRESS_WITH_DELEGATES) {
                $withDelegates = $entry->credentials->addressWithDelegates;
                if ($withDelegates !== null) {
                    $this->collectUnsignedDelegateGAddresses($withDelegates->delegates, $blocking, 0);
                }
            }
        }
        return $blocking;
    }

    /**
     * Walks a delegate array and appends the G-address strkeys of unsigned nodes (void or empty
     * vector signature) to $blocking.
     *
     * Only G-address (account) nodes are included; contract (C-address) nodes cannot sign independently.
     *
     * @param array<\Soneso\StellarSDK\Soroban\SorobanDelegateSignature> $delegates
     * @param array<string> $blocking accumulator (modified in place)
     * @param int $depth current nesting depth
     */
    private function collectUnsignedDelegateGAddresses(array $delegates, array &$blocking, int $depth): void
    {
        if ($depth > 128) {
            return;
        }
        foreach ($delegates as $delegate) {
            if (!SorobanAuthorizationEntry::carriesSignature($delegate->signature)) {
                $nodeStrkey = $delegate->address->toStrKey();
                // Only G-address (account) nodes block submission; C-address contracts cannot sign.
                if (str_starts_with($nodeStrkey, 'G') && !in_array($nodeStrkey, $blocking, true)) {
                    $blocking[] = $nodeStrkey;
                }
            }
            $this->collectUnsignedDelegateGAddresses($delegate->nestedDelegates, $blocking, $depth + 1);
        }
    }

    /**
     * Returns a list of addresses — other than the invoker — that still need to sign auth entries.
     *
     * Reports EVERY unsigned node, one whose signature value is void or an empty vector
     * (see SorobanAuthorizationEntry::carriesSignature()): the top-level address of any address-arm
     * entry AND each unsigned delegate node within a WITH_DELEGATES entry. A top-level signature
     * alongside delegates is a legal pattern; both may appear in the returned list independently.
     *
     * Note: sign() blocks on every unsigned account (G...) node in this list, at the top level and
     * in the delegate tree. An unsigned contract (C...) node does not block sign(), because the
     * contract's __check_auth decides which signature value it accepts.
     *
     * @param bool $includeAlreadySigned when true, includes signers whose nodes already carry signatures.
     * @return array<string> strkeys of addresses that need (or needed) to sign auth entries.
     * @throws Exception if the transaction has not yet been simulated.
     */
    public function needsNonInvokerSigningBy(bool $includeAlreadySigned = false) : array {
        if ($this->tx === null) {
            throw new Exception("Transaction has not yet been simulated");
        }
        $ops = $this->tx->getOperations();
        if (count($ops) === 0) {
            throw new Exception("Unexpected Transaction type; no operations found.");
        }
        /**
         * @var array<string> $needed
         */
        $needed = [];
        $invokeHostFuncOp = $ops[0];
        if (!($invokeHostFuncOp instanceof InvokeHostFunctionOperation)) {
            return $needed;
        }

        $authEntries = $invokeHostFuncOp->auth;
        foreach ($authEntries as $entry) {
            $credType = $entry->credentials->credentialType;
            if ($credType === XdrSorobanCredentialsType::SOROBAN_CREDENTIALS_SOURCE_ACCOUNT) {
                continue;
            }

            // Top-level address node.
            $topCreds = $entry->credentials->getAddressCredentials();
            if ($topCreds !== null) {
                $unsigned = !SorobanAuthorizationEntry::carriesSignature($topCreds->signature);
                if ($includeAlreadySigned || $unsigned) {
                    $addrStr = $topCreds->getAddress()->accountId ?? $topCreds->getAddress()->contractId;
                    if ($addrStr !== null && !in_array($addrStr, $needed, true)) {
                        $needed[] = $addrStr;
                    }
                }
            }

            // Delegate nodes (ADDRESS_WITH_DELEGATES only).
            if ($credType === XdrSorobanCredentialsType::SOROBAN_CREDENTIALS_ADDRESS_WITH_DELEGATES) {
                $withDelegates = $entry->credentials->addressWithDelegates;
                if ($withDelegates !== null) {
                    $this->collectUnsignedDelegateAddresses($withDelegates->delegates, $needed, $includeAlreadySigned, 0);
                }
            }
        }
        return $needed;
    }

    /**
     * Walks a delegate array depth-first and appends unsigned (or all, when $includeAlreadySigned)
     * delegate node addresses to $needed.
     *
     * @param array<\Soneso\StellarSDK\Soroban\SorobanDelegateSignature> $delegates the delegate array to walk
     * @param array<string> $needed accumulator (modified in place via reference)
     * @param bool $includeAlreadySigned when true, includes signed nodes too
     * @param int $depth current nesting depth (guard against hostile deep trees)
     */
    private function collectUnsignedDelegateAddresses(array $delegates, array &$needed, bool $includeAlreadySigned, int $depth): void
    {
        if ($depth > 128) {
            return;
        }
        foreach ($delegates as $delegate) {
            $unsigned = !SorobanAuthorizationEntry::carriesSignature($delegate->signature);
            if ($includeAlreadySigned || $unsigned) {
                $nodeStrkey = $delegate->address->toStrKey();
                if (!in_array($nodeStrkey, $needed, true)) {
                    $needed[] = $nodeStrkey;
                }
            }
            $this->collectUnsignedDelegateAddresses($delegate->nestedDelegates, $needed, $includeAlreadySigned, $depth + 1);
        }
    }

    /**
     * Determines if this is a read-only transaction
     *
     * Read-only transactions have no authorization entries and an empty read-write footprint,
     * meaning they don't modify any ledger state. These transactions only need simulation and
     * don't require signing or submission to the network.
     *
     * @return bool True if the transaction is read-only, false if it modifies state
     * @throws SorobanSimulationException If the simulation fails or transaction data is missing
     * @throws SorobanRestoreRequiredException If the simulation requires archived state
     * @throws Exception If the transaction has not been simulated
     */
    public function isReadCall() : bool {
        $res = $this->getSimulationData();
        $authsCount = 0;
        if ($res->auth !== null && count($res->auth) > 0) {
            $authsCount = count($res->auth);
        }
        $writeLength = count($res->transactionData->resources->footprint->readWrite);
        return ($authsCount === 0 && $writeLength === 0);
    }

    /**
     * Retrieves the simulation results from the transaction
     *
     * Returns the parsed simulation data including the returned value, transaction data,
     * and authorization entries. This method caches the result after first call.
     *
     * A failed response raises SorobanSimulationException with its event snapshot, heuristic
     * contract-error selection and original JSON-RPC error when present.
     *
     * @return SimulateHostFunctionResult The simulation result with return value and transaction data
     * @throws SorobanSimulationException If the simulation fails or transaction data is missing
     * @throws SorobanRestoreRequiredException If the simulation requires archived state
     * @throws Exception If the transaction has not been simulated
     */
    public function getSimulationData() : SimulateHostFunctionResult {
        if ($this->simulationResult !== null) {
            return $this->simulationResult;
        }
        if ($this->simulationResponse === null) {
            throw new Exception("Transaction has not yet been simulated");
        }
        if (self::simulationFailed($this->simulationResponse)) {
            $response = $this->simulationResponse;
            $reason = $response->resultError;
            if ($reason === null && $response->error !== null) {
                $code = $response->error->code ?? 'null';
                $message = $response->error->message ?? 'null';
                $reason = "JSON-RPC error {$code}: {$message}";
            }
            throw new SorobanSimulationException(
                "Transaction simulation failed: {$reason}",
                $response->resultError !== null ? ($response->events ?? []) : [],
                $response->reportedContractError(),
                $response->error
            );
        }
        if ($this->simulationResponse->restorePreamble !== null) {
            throw new SorobanRestoreRequiredException("You need to restore some contract state before you can invoke this method.\n" .
                "You can set `restore` to true in the options in order to " .
                "automatically restore the contract state when needed.");
        }
        $resultValue = XdrSCVal::forVoid();
        if ($this->simulationResponse->results !== null) {
            $resultsArray = $this->simulationResponse->results->toArray();
            if (count($resultsArray) > 0) {
                $xdr = $resultsArray[0]->getXdr();
                $resultValue = XdrSCVal::fromBase64Xdr($xdr);
            }
        }
        $this->simulationResult = new SimulateHostFunctionResult($this->simulationResponse->transactionData, $resultValue, $this->simulationResponse->getSorobanAuth());
        return $this->simulationResult;
    }

    /**
     * Returns whether the response reports an error or carries no transaction data.
     *
     * @param SimulateTransactionResponse $response the simulation response
     * @return bool true if the simulation failed
     */
    private static function simulationFailed(SimulateTransactionResponse $response): bool
    {
        return $response->error !== null || $response->resultError !== null || $response->transactionData === null;
    }

    /**
     * Builds a transaction to restore expired ledger entries
     *
     * Creates a RestoreFootprint operation with the necessary transaction data and fees
     * to restore archived contract state back to the ledger.
     *
     * @internal This is an internal helper method used by the automatic restore functionality
     *
     * @param AssembledTransactionOptions $options Configuration for the restore transaction
     * @param XdrSorobanTransactionData $transactionData The footprint data identifying entries to restore
     * @param int $fee The minimum resource fee for the restore operation
     * @return AssembledTransaction The restore transaction ready to be signed and sent
     * @throws GuzzleException If fetching the account or simulation fails
     */
    private static function buildFootprintRestoreTransaction(AssembledTransactionOptions $options,
                                                             XdrSorobanTransactionData   $transactionData,
                                                             int                         $fee): AssembledTransaction {

        $restoreTx = new AssembledTransaction(options: $options);
        $restoreOp = (new RestoreFootprintOperationBuilder())->build();
        $sourceAccount = $restoreTx->getSourceAccount();
        $restoreTx->raw = (new TransactionBuilder(sourceAccount: $sourceAccount))->addOperation($restoreOp)
            ->setMaxOperationFee($options->methodOptions->fee + $fee)
            ->setTimeBounds(new TimeBounds((new DateTime())->modify("- " . NetworkConstants::DEFAULT_TIME_BOUNDS_OFFSET_SECONDS . " seconds"),
                (new DateTime())->modify("+ " . $restoreTx->options->methodOptions->timeoutInSeconds ." seconds")));
        $restoreTx->tx = $restoreTx->raw->build();
        $restoreTx->tx->setSorobanTransactionData($transactionData);
        $restoreTx->simulate(restore:false);
        return $restoreTx;
    }
    /**
     * Restores expired ledger entries required by the transaction
     *
     * When contract state entries have been archived, they must be restored before the contract
     * can be invoked. This method builds, signs, and sends a RestoreFootprint transaction to
     * restore the necessary ledger entries back to the active state.
     *
     * The restore preamble is typically received from a simulation response when archived entries
     * are detected. The method requires a source account with private key to sign the restore transaction.
     *
     * @param RestorePreamble $restorePreamble The restore data from simulation including footprint and fees
     * @return GetTransactionResponse The restore response, including status FAILED for an on-chain failure
     * @throws SorobanSimulationException If the restore simulation fails, carrying its events and reported contract error
     * @throws SorobanRestoreRequiredException If the restore simulation itself requests restoration
     * @throws SorobanSendTransactionException If the RPC does not confirm submission
     * @throws SorobanTransactionPendingException If polling expires before the outcome is known
     * @throws GuzzleException If the RPC request fails
     * @throws Exception If the restore cannot be built or signed or the submission lacks a hash
     * @throws Exception If the transaction was built by a read-only client (AssembledTransactionOptions::$readOnly),
     *  before any request
     */
    public function restoreFootprint(RestorePreamble $restorePreamble) : GetTransactionResponse {
        if ($this->options->readOnly) {
            throw $this->readOnlyRefusal();
        }

        $restoreTx = self::buildFootprintRestoreTransaction($this->options,
            $restorePreamble->transactionData, $restorePreamble->minResourceFee);

        return $restoreTx->signAndSend();
    }

    /**
     * Polls the transaction status until it reaches a terminal state
     *
     * Waits up to three seconds before each request after the first, never past the deadline.
     * Each request is bounded by the remaining time and the client's limits; the
     * final request at expiry gets up to three seconds. Status request errors are
     * retained for the timeout exception while polling continues.
     *
     * @internal This is an internal helper method used by send()
     *
     * @param string $transactionId The hash of the transaction to poll
     * @return GetTransactionResponse The final transaction status
     * @throws SorobanTransactionPendingException If polling expires, including the last status request error when present
     */
    private function pollStatus(string $transactionId) : GetTransactionResponse {
        $timeout = $this->options->methodOptions->timeoutInSeconds;
        $started = hrtime(true);
        $firstRequest = true;
        $lastError = null;
        while (true) {
            $remaining = $timeout - (hrtime(true) - $started) / 1e9;
            $lastRequest = $remaining <= 0;
            if (!$firstRequest && $remaining > 0) {
                $lastRequest = $remaining <= self::TRANSACTION_POLL_WAIT_SECONDS;
                usleep((int)(min(self::TRANSACTION_POLL_WAIT_SECONDS, $remaining) * 1000000));
            }
            $firstRequest = false;
            $remaining = $timeout - (hrtime(true) - $started) / 1e9;
            $lastRequest = $lastRequest || $remaining <= 0;
            try {
                $response = $this->server->getTransactionWithTimeout(
                    $transactionId, $lastRequest ? self::TRANSACTION_POLL_WAIT_SECONDS : $remaining,
                );
                if ($response->error !== null) {
                    $lastError = "RPC error code: {$response->error->code}, message: {$response->error->message}";
                } elseif ($response->status === GetTransactionResponse::STATUS_SUCCESS
                    || $response->status === GetTransactionResponse::STATUS_FAILED) {
                    return $response;
                }
            } catch (GuzzleException|\RuntimeException|\InvalidArgumentException $error) {
                $lastError = $error->getMessage();
            }
            if ($lastRequest) {
                break;
            }
        }
        throw new SorobanTransactionPendingException("Interrupted after waiting {$timeout} seconds (options->methodOptions->timeoutInSeconds)"
            . " for the transaction {$transactionId} to complete."
            . ($lastError === null ? '' : " Last status request error: {$lastError}"), $transactionId);
    }
    /**
     * Returns a copy of the transaction on the current sequence number of its source account
     *
     * The copy keeps the source with its muxed id, the memo and the preconditions, and holds copies
     * of the operations. Its fee is the inclusion fee. With Soroban data it holds a copy of the
     * data with a resource fee of zero, and its invoke host function operations have no auth
     * entries, so that the next simulation records them. While the simulation after
     * signAuthEntriesFor() is due, all auth entries stay: an authorization does not depend on the
     * sequence number, and sign() would accept a newly recorded, unsigned entry of a contract.
     *
     * @param Transaction $transaction The transaction to copy
     * @return Transaction The copy on the next sequence number of its source account
     * @throws Exception If the source account is not found
     * @throws GuzzleException If the RPC request fails
     */
    private function rebuiltOnCurrentSequence(Transaction $transaction): Transaction {
        $source = $transaction->getSourceAccount();
        $account = $this->getSourceAccount($source->getEd25519AccountId());
        $fee = self::inclusionFee($transaction);
        $data = $transaction->getSorobanTransactionData();
        if ($data !== null) {
            $data = XdrSorobanTransactionData::fromBase64Xdr($data->toBase64Xdr());
            $data->setResourceFee(0);
        }
        $operations = array_map(fn (AbstractOperation $operation) => AbstractOperation::fromXdr($operation->toXdr()),
            $transaction->getOperations());
        $rebuilt = new Transaction($source, $account->getIncrementedSequenceNumber(), $operations,
            $transaction->getMemo(), $transaction->getPreconditions(), $fee, $data);
        if ($data !== null && !$this->needsSimulation) {
            $rebuilt->setSorobanAuth([]);
        }
        return $rebuilt;
    }

    /**
     * Returns the transaction's inclusion fee by subtracting the resource fee of its attached
     * Soroban data when the fee covers it.
     *
     * @param Transaction $transaction The transaction to read the fee from
     * @return int The inclusion fee in stroops
     */
    private static function inclusionFee(Transaction $transaction): int {
        $fee = $transaction->getFee();
        $data = $transaction->getSorobanTransactionData();
        if ($data !== null && $fee >= $data->resourceFee) {
            return $fee - $data->resourceFee;
        }
        return $fee;
    }

    /**
     * Fetches the source account from the ledger
     *
     * Retrieves the account data including the current sequence number from the RPC server.
     * A read-only transaction is only simulated, and simulation needs no account entry, so it
     * uses the source account at sequence number 0 without a request; the builder increments
     * it to 1.
     *
     * @internal This is an internal helper method used during transaction construction
     *
     * @param string|null $accountId The account (G...) to fetch; the account of the source account
     *  keypair of the client options when null
     * @return Account The source account object
     * @throws Exception If the account is not found
     * @throws GuzzleException If the RPC request fails
     */
    private function getSourceAccount(?string $accountId = null): Account {
        $accountId = $accountId ?? $this->options->clientOptions->sourceAccountKeyPair->getAccountId();
        if ($this->options->readOnly) {
            return new Account($accountId, new BigInteger(0));
        }
        $account = $this->server->getAccount($accountId);
        if ($account === null) {
            throw new Exception("Account {$accountId} not found");
        }
        return $account;
    }

    /**
     * Builds the error for signing, sending, or restoring state for, a transaction of a read-only client.
     *
     * @return Exception the refusal naming the source account
     */
    private function readOnlyRefusal(): Exception {
        $accountId = $this->options->clientOptions->sourceAccountKeyPair->getAccountId();
        return new Exception("This transaction was built by a read-only client for source account {$accountId}, "
            . "which has no keypair to sign with; build it from a client opened with the submitting account's keypair");
    }

}
