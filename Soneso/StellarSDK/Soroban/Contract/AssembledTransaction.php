<?php declare(strict_types=1);

// Copyright 2025 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDK\Soroban\Contract;

use GuzzleHttp\Exception\GuzzleException;
use Exception;
use DateTime;
use Soneso\StellarSDK\AbstractOperation;
use Soneso\StellarSDK\Account;
use Soneso\StellarSDK\Constants\NetworkConstants;
use Soneso\StellarSDK\Constants\StellarConstants;
use Soneso\StellarSDK\Crypto\KeyPair;
use Soneso\StellarSDK\InvokeContractHostFunction;
use Soneso\StellarSDK\InvokeHostFunctionOperation;
use Soneso\StellarSDK\InvokeHostFunctionOperationBuilder;
use Soneso\StellarSDK\RestoreFootprintOperationBuilder;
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
use Soneso\StellarSDK\Soroban\SorobanServer;
use Soneso\StellarSDK\TimeBounds;
use Soneso\StellarSDK\Transaction;
use Soneso\StellarSDK\TransactionBuilder;
use Soneso\StellarSDK\Soroban\SorobanAuthAddressGuard;
use Soneso\StellarSDK\Soroban\SorobanAuthorizationEntry;
use Soneso\StellarSDK\Xdr\XdrDiagnosticEvent;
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
 *  $tx->raw->addMemo(Memo::text("Hello!"));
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
     *  $tx->raw->addMemo(Memo::text("Hello!"));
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
     * getSimulationData(), isReadCall() or sign() without force. Automatic restore simulation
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
     * getSimulationData(), isReadCall() or sign() without force. Automatic restore simulation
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
     * When restore is enabled and the response carries a restore preamble, a restore transaction is
     * signed and sent with the source account keypair of the client options. After its success the
     * transaction is rebuilt on the current sequence number of its own source account, with its
     * operations, memo, preconditions, inclusion fee and Soroban data, and simulated again with the
     * same restore decision. When the transaction carries Soroban data, the rebuilt data has a
     * resource fee of zero and the rebuilt transaction has no auth entries. A failed automatic
     * restore stops re-simulation and exposes the restore response through
     * SorobanTransactionFailedException.
     *
     * Invocation simulation failures are retained in simulationResponse until getSimulationData(),
     * isReadCall() or sign() without force validates them. Automatic restore simulation failures
     * propagate immediately with their events and reported contract error.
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
    }

    /**
     * Signs the transaction and sends it to the network, waiting for completion
     *
     * Signs the transaction with the source account's private key, submits it to the network,
     * and polls for transaction completion up to the configured timeout. Read-only calls will
     * throw an exception unless force is set to true.
     *
     * @param KeyPair|null $sourceAccountKeyPair The keypair with private key to sign with (overrides options)
     * @param bool $force Force signing and sending even if it is a read-only call (default: false)
     * @return GetTransactionResponse The final response, including status FAILED for an on-chain failure
     * @throws SorobanSimulationException If simulation validation fails during signing when force is false
     * @throws SorobanRestoreRequiredException If signing without force finds archived state
     * @throws SorobanSignaturesRequiredException If account authorizations still need signatures
     * @throws SorobanSendTransactionException If the RPC does not confirm submission
     * @throws SorobanTransactionPendingException If polling expires before the outcome is known
     * @throws Exception If signing fails, the client is read-only or the submission lacks a hash
     * @throws GuzzleException If the sendTransaction request fails
     * @see sign() For signing without sending
     * @see send() For sending an already-signed transaction
     */
    public function signAndSend(?KeyPair $sourceAccountKeyPair = null, bool $force = false) : GetTransactionResponse {
        if ($this->signed === null) {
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
     * @security WARNING: This method requires access to private keys. Never expose private keys in client-side
     *           code, logs, or error messages. Use secure key storage such as hardware wallets or key management
     *           systems. Never send private keys over unencrypted connections. For production applications,
     *           implement signing on secure backend servers with proper key management infrastructure.
     *
     * @param KeyPair|null $sourceAccountKeyPair The keypair with private key to sign with (overrides options)
     * @param bool $force Force signing even if it is a read-only call (default: false)
     * @return void Sets the $signed property to the signed transaction clone
     * @throws SorobanSimulationException If simulation validation fails when force is false
     * @throws SorobanRestoreRequiredException If signing without force finds archived state
     * @throws SorobanSignaturesRequiredException If account authorizations still need signatures
     * @throws Exception If simulation or the private key is missing, or the call is read-only without force
     * @throws Exception If the transaction was built by a read-only client (AssembledTransactionOptions::$readOnly),
     *  also with force or a keypair override
     * @see signAuthEntries() For signing authorization entries in multi-signature workflows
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
        if ($this->options->readOnly) {
            throw $this->readOnlyRefusal();
        }
        $signerKp = $sourceAccountKeyPair !== null ? $sourceAccountKeyPair: $this->options->clientOptions->sourceAccountKeyPair;
        if ($signerKp->getPrivateKey() === null) {
            throw new Exception('Source account keypair has no private key, but needed for signing.');
        }

        // Every unsigned account node of an address-arm entry blocks, at the top level and in
        // the delegate tree. Contract addresses never block.
        $blockingSigners = $this->getBlockingNonInvokerSigners();
        if (count($blockingSigners) > 0) {
            throw new SorobanSignaturesRequiredException("Transaction requires signatures from multiple signers. " .
                "See `needsNonInvokerSigningBy` for details.");
        }

        $clonedTx = clone $this->tx;
        $clonedTx->sign($signerKp, $this->options->clientOptions->network);
        $this->signed = $clonedTx;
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
        if ($this->tx === null) {
            throw new Exception("Transaction has not yet been simulated");
        }

        $defaultExpirationLedger = null;

        $ops = $this->tx->getOperations();
        if(count($ops) ===0) {
            throw new Exception("Unexpected Transaction type; no operations found.");
        }
        $invokeHostFuncOp = $ops[0];
        if ($invokeHostFuncOp instanceof InvokeHostFunctionOperation) {
            $authEntries = $invokeHostFuncOp->auth;
            for ($i = 0; $i < count($authEntries); $i++) {
                $entry = $authEntries[$i];
                $credType = $entry->credentials->credentialType;

                // Source-account entries require no signature; skip them.
                if ($credType === XdrSorobanCredentialsType::SOROBAN_CREDENTIALS_SOURCE_ACCOUNT) {
                    continue;
                }

                // Reject unknown arms rather than silently skipping them.
                if ($credType !== XdrSorobanCredentialsType::SOROBAN_CREDENTIALS_ADDRESS
                    && $credType !== XdrSorobanCredentialsType::SOROBAN_CREDENTIALS_ADDRESS_V2
                    && $credType !== XdrSorobanCredentialsType::SOROBAN_CREDENTIALS_ADDRESS_WITH_DELEGATES) {
                    throw new Exception("Unsupported SorobanCredentials arm ({$credType}) in auth entry {$i}");
                }

                // Determine whether the signer address appears in this entry: check the top-level
                // address and every delegate node address (depth-first). For ADDRESS_WITH_DELEGATES
                // the top-level address may differ from any delegate's address; both are valid matches.
                $entryMatchesTopLevel = false;
                $entryMatchesDelegate = false;

                $topLevelAddressCreds = $entry->credentials->getAddressCredentials();
                if ($topLevelAddressCreds !== null) {
                    $topStrkey = $topLevelAddressCreds->address->accountId
                        ?? $topLevelAddressCreds->address->contractId;
                    if ($topStrkey === $signerAddress) {
                        $entryMatchesTopLevel = true;
                    }
                }

                if ($credType === XdrSorobanCredentialsType::SOROBAN_CREDENTIALS_ADDRESS_WITH_DELEGATES) {
                    $withDelegates = $entry->credentials->addressWithDelegates;
                    if ($withDelegates !== null && $this->delegateTreeContainsAddress($withDelegates->delegates, $signerAddress, 0)) {
                        $entryMatchesDelegate = true;
                    }
                }

                if (!$entryMatchesTopLevel && !$entryMatchesDelegate) {
                    // This entry does not involve the signer; skip it.
                    continue;
                }

                $entry = SorobanAuthorizationEntry::fromBase64Xdr($entry->toBase64Xdr());
                $credentialAddressCreds = $entry->credentials->getAddressCredentials();
                if ($credentialAddressCreds !== null) {
                    SorobanAuthAddressGuard::requireCredentialAddress($credentialAddressCreds->address);
                }
                $expirationLedger = $entry->resolveSignatureExpirationLedger($validUntilLedgerSeq);
                if ($expirationLedger === null) {
                    if ($defaultExpirationLedger === null) {
                        $latest = $this->server->getLatestLedger();
                        if ($latest->sequence === null) {
                            throw new Exception("Could not fetch latest ledger sequence from server");
                        }
                        $defaultExpirationLedger = $latest->sequence + StellarConstants::DEFAULT_LEDGER_EXPIRATION_OFFSET;
                    }
                    $expirationLedger = $defaultExpirationLedger;
                }
                $topCreds = $entry->credentials->getAddressCredentials();
                if ($topCreds !== null) {
                    $topCreds->signatureExpirationLedger = $expirationLedger;
                    $entry->credentials->writeBackAddressCredentials($topCreds);
                }

                if ($authorizeEntryCallback !== null) {
                    $authorized = $authorizeEntryCallback($entry, $this->options->clientOptions->network);
                } else {
                    if ($entryMatchesDelegate) {
                        // Route the signature to the matching delegate node(s) via forAddress.
                        $entry->sign(
                            signer:   $signerKeyPair,
                            network:  $this->options->clientOptions->network,
                            forAddress: $signerAddress,
                        );
                    } else {
                        // Top-level match: sign the top-level credentials (forAddress = null).
                        $entry->sign(
                            signer:  $signerKeyPair,
                            network: $this->options->clientOptions->network,
                        );
                    }
                    $authorized = $entry;
                }
                $authEntries[$i] = $authorized;
            }
            $this->tx->setSorobanAuth($authEntries);
        } else {
            throw new Exception("Unexpected Transaction type; no invoke host function operations found.");
        }
    }

    /**
     * Recursively checks whether $address appears in any node within a flat delegate array.
     *
     * Respects the depth limit applied during delegate tree traversal. Returns true as soon
     * as one match is found.
     *
     * @param array<\Soneso\StellarSDK\Soroban\SorobanDelegateSignature> $delegates the delegates to search
     * @param string $address the strkey to match against node addresses
     * @param int $depth current nesting depth
     * @return bool true if any node in the subtree matches $address
     */
    private function delegateTreeContainsAddress(array $delegates, string $address, int $depth): bool
    {
        if ($depth > 128) {
            return false;
        }
        foreach ($delegates as $delegate) {
            if ($delegate->address->toStrKey() === $address) {
                return true;
            }
            if ($this->delegateTreeContainsAddress($delegate->nestedDelegates, $address, $depth + 1)) {
                return true;
            }
        }
        return false;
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
        if ($this->simulationResponse->error !== null || $this->simulationResponse->resultError !== null || $this->simulationResponse->transactionData === null) {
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
     * entries.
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
        if ($data !== null) {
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
