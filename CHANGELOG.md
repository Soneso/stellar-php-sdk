# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.21.0] - 2026-12-29

### Added
- PHP's `count()` works with the collections of the SDK, such as the operations of a Horizon response or the topics of an event filter. `count($operations)` gives the same number as `$operations->count()`.
- `getLiquidityPoolId()` on `LiquidityPoolDepositOperation` and `LiquidityPoolWithdrawOperation` returns the ID of the pool.
- The contract client (`SorobanClient`, `AssembledTransaction`, `SACClient`) has an exception class for each of five cases that an app handles differently:
  - `SorobanTransactionPendingException`: the wait ended before the outcome was known. It holds the transaction hash.
  - `SorobanSendTransactionException`: the RPC server did not accept the transaction. It holds the response.
  - `SorobanTransactionFailedException`: the transaction failed on the network. It holds the response.
  - `SorobanRestoreRequiredException`: the call needs archived state that has to be restored first.
  - `SorobanSignaturesRequiredException`: signatures of other accounts are missing.

  All five extend `Exception` and keep the messages of 1.20.0, so `catch (Exception $e)` still catches them. `signAndSend()` still returns the response of a failed transaction.
- SEP-6: the deposit and withdraw requests, with and without exchange, take a `fundingMethod` and send it as `funding_method`. In the `/info` response, `fundingMethods` of an asset lists the methods that the anchor offers.
- SEP-24: a transaction has `feeDetails` with the total fee, its asset, and the single fees if the anchor lists them.
- `AssetTypePoolShare::getPoolId()` computes the ID of a liquidity pool from its two assets, without a request to Horizon. It throws a `RuntimeException` if the assets are identical or not in the order that the network requires.
- `AssembledTransaction::signAuthEntriesFor()` signs a contract call for a smart wallet (a contract account, `C...`): `$tx->signAuthEntriesFor($walletId, $signerKeyPair)`. If the wallet's contract expects another value than the signature of a key pair, pass a callback that returns it. The method also signs for an account (`G...`) with the key of another signer. After it, `signAndSend()` simulates the call again before it sends it. If you use `sign()` and `send()` instead, call `simulate()` between `signAuthEntriesFor()` and `sign()`.

### Changed
- The SDK works without the bcmath extension, and its `composer.json` does not require `ext-bcmath`. In 1.20.0, it did, so an app that calls bcmath functions itself has to name the extension in its own `composer.json`.

### Deprecated
- `getLiqudityPoolId()` on `LiquidityPoolDepositOperation` and `LiquidityPoolWithdrawOperation`. Its replacement is `getLiquidityPoolId()`.

### Fixed
- Horizon streams of records, such as payments and ledgers, continue after the last record they delivered when the SDK reconnects. In 1.20.0, every new connection started at the cursor passed to the SDK, so an app received the same records again, or could miss some with `cursor("now")`.
- `SorobanServer::getAccount()`, `getContractData()`, `loadWasmIdForExternalRef()` and the methods that load the code or the info of a contract throw the new `SorobanRpcException` when the RPC server answers with an error. Catch it where your code handles a failed request. In 1.20.0, these methods returned null, as for an account or an entry that does not exist, and a contract call then failed with "Account G... not found".
- SEP-6: `$how`, `$eta` and `$instructions` of a `DepositResponse` are null if the anchor leaves them out. In 1.20.0, reading such a property threw an `Error`.
- SEP-6: an anchor can refuse a deposit or withdrawal, with or without exchange, because the user has to log in, because customer data is missing, or because that data is pending or denied. The SDK throws `AuthenticationRequiredException`, `CustomerInformationNeededException` or `CustomerInformationStatusException`. In 1.20.0, all three cases threw Guzzle's `ClientException` with the default HTTP client. If your code handles them in a catch block for `ClientException` or `GuzzleException`, it has to catch the three exceptions, because they extend `Exception`.
- An asset code read from XDR-JSON has no zero bytes at the end, so `getCode() === 'USD'` is true, as for base64 XDR. In 1.20.0, a code that does not have exactly 4 or 12 characters ended with zero bytes, such as `"USD\0"`. The same holds for `AllowTrustOperation::getAssetCode()`.
- If you call `simulate()` on a contract call that the SDK has already simulated, the fee is the one from `MethodOptions` plus the resource fee of the new simulation. In 1.20.0, the new resource fee was added to the previous one, so the transaction offered a higher fee than it needed.
- A contract call with `force: true` throws `SorobanSimulationException` with the reason when its simulation has failed. In 1.20.0, the SDK sent the call anyway, and the exception did not name the reason.
- `TransferServerService::patchTransaction()`, the SEP-6 update for anchors that still use the deprecated `fields` of `/info`, sends its request to `/transactions/:id` and puts the values into the object `transaction`, as SEP-6 defines. In 1.20.0, the request went to `/transaction/:id`, with the values directly in the body.
- SEP-10: `WebAuth::jwtToken()` logs in at the domain you passed to `WebAuth::fromDomain()`, also when the server serves several domains or when you sign the login request with `authorizationSigner`. In 1.20.0, the request named this domain only if you passed it a second time, as `homeDomain`. Without it, a login could fail in these two cases, with `ChallengeValidationErrorInvalidHomeDomain` or `ChallengeRequestErrorResponse`.
- SEP-6 and SEP-31: `TransferServerService::transaction()` and `CrossBorderPaymentsService::info()` send the language you pass as `lang`. In 1.20.0, they left it out, so the anchor answered in its default language.

## [1.20.0] - 2026-12-10

### Added
- `SubmitAsyncTransactionResponse::getErrorResultXdr()` returns the result XDR of an asynchronous submission with status `ERROR`.
- `HorizonErrorResponseExtras` exposes `getResultCodesInnerTransaction()`, `getDiagnosticEvents()`, `getError()`, `getInvalidField()`, and `getReason()`. `ExtrasResultCodes::getInnerTransactionResultCode()` returns the inner result code of a fee bump transaction.
- `OperationResponse::getSponsor()` returns the reserve sponsor of a sponsored entry creation or signer change, and `RevokeSponsorshipOperationResponse::getTrustlineLiquidityPoolId()` returns the pool of a pool share trustline.
- Trustline authorization effects expose `getTrustor()`, and claimable balance sponsorship effects expose `getBalanceId()`.
- `LiquidityPoolRevokedEffectResponse::getReservesRevoked()` returns `RevokedReserveResponse` elements, a `ReserveResponse` subclass with `getClaimableBalanceId()`.
- `ClaimableBalanceResponse::getFlags()` returns a `ClaimableBalanceFlagsResponse` with `isClawbackEnabled()`, and the balance links expose `getTransactions()` and `getOperations()`.
- `AccountLinksResponse` exposes `getPayments()`, `getTrades()`, and `getData()`.
- `TransactionLinksResponse` exposes `getAccount()`, `getLedger()`, `getSelf()`, `getOperations()`, `getEffects()`, `getPrecedes()`, `getSucceeds()`, and `getTransaction()`.
- `RootResponse::getLinks()` returns a `RootLinksResponse` with a getter for each of the 24 links Horizon declares, Friendbot included.
- A security policy (`SECURITY.md`): vulnerabilities are reported through GitHub's private vulnerability reporting, and only the latest stable release receives security fixes.
- `AssetResponse::getContractId()` returns Horizon's `contract_id`, or null when absent, and `setContractId()` accepts a contract ID or null.
- `OfferResponse::getLastModifiedLedger()` returns Horizon's `last_modified_ledger` as `int`; `getLastModifiedTime()` returns `last_modified_time` as `?string`, null when absent or null.
- `AccountDataValueResponse::getSponsor()` returns Horizon's `sponsor`, or null when absent, and the constructor takes an optional sponsor account ID.
- `RootResponse::getSupportedProtocolVersion()` returns Horizon's `supported_protocol_version` as `int`.

### Changed
- Some Horizon response getters return non-nullable types because Horizon always sends their values: assets, `AssetResponse::getNumContracts()`, `getContractsAmount()`, `getAssetCode()`, and `getAssetIssuer()`; effects, `SignerEffectResponse::getKey()`, `TrustlineFlagsUpdatedEffectResponse::getTrustor()`, and `getAssetType()` on `TrustlineSponsorshipCreatedEffectResponse`, `TrustlineSponsorshipRemovedEffectResponse`, and `TrustlineSponsorshipUpdatedEffectResponse`; ledgers, `LedgerResponse::getSuccessfulTransactionCount()`; operations, `AllowTrustOperationResponse::getAuthorizeToMaintainLiabilities()`, `getAssetCode()`, `getAssetIssuer()`, `ChangeTrustOperationResponse::getLimit()`, `SetTrustlineFlagsOperationResponse::getAssetCode()`, and `getAssetIssuer()`; paging, `PagingLinksResponse::getNext()` and `getPrev()`; time bounds, `PreconditionsTimeBoundsResponse::getMinTime()`; transactions, `TransactionResponse::getFeeCharged()`, `getMaxFee()`, `getFeeMetaXdrBase64()`, and `getFeeMetaXdr()`. They returned nullable types in 1.19.0, and code that calls them needs no change. `AssetResponse::setNumContracts()` takes `int`, and `setContractsAmount()` takes `string`; a call with null throws a `TypeError`.
- `HorizonErrorResponse::getDetail()` and the public `$detail` property are nullable strings.
- `AccountFlagsUpdatedEffectResponse::isAuthRequired()`, `isAuthRevocable()`, and `isAuthImmutable()` return nullable booleans, null for a flag Horizon does not send. With Horizon 30, `isAuthRevocable()` returns null for every effect.
- `TrustlineEffectResponse::getLimit()`, `AccountResponse::getLastModifiedTime()`, and `LiquidityPoolResponse::getLastModifiedTime()` return nullable strings.
- `PathResponse::getLinks()` and `PageResponse::getLinks()` return nullable link objects.
- `CreateClaimableBalanceOperationResponse::getSponsor()`, `EndSponsoringFutureReservesOperationResponse::getBeginSponsor()`, and `ReserveResponse::getAsset()` return nullable values.
- Breaking: `SubmitTransactionRequestBuilder::buildUrl()` and `SubmitAsyncTransactionRequestBuilder::buildUrl()` return the URL without the `tx` query parameter. Code that submits with `request($builder->buildUrl())` must call `execute()` instead. In 1.19.0, the URL held `tx`.
- Breaking: `SubmitTransactionRequestBuilder::execute()` and `SubmitAsyncTransactionRequestBuilder::execute()` send submissions without calling `request()`. A subclass that overrides `request()` to intercept submissions must override `execute()` instead. In 1.19.0, `execute()` called `request()`.
- The agent skill describes when `getNextPage()` returns an empty page and when it returns null.

### Deprecated
- `AccountFlagsUpdatedEffectResponse::isAuthImmutable()`: Horizon's response does not expose the immutable flag.
- `RootResponse::getProtocolVersion()`: use `getCurrentProtocolVersion()`.

### Fixed
- `StellarSDK::submitTransaction()`, `submitTransactionEnvelopeXdrBase64()`, `submitAsyncTransaction()`, `submitAsyncTransactionEnvelopeXdrBase64()`, and `execute()` of `SubmitTransactionRequestBuilder` and `SubmitAsyncTransactionRequestBuilder`, send the envelope in the request body, so a large transaction is checked against Horizon's request size limit, 200 KiB by default. In 1.19.0, the envelope was sent as the `tx` query parameter, which counts toward Horizon's 64 KiB limit on the request line and headers.
- `AccountFlagsUpdatedEffectResponse` reads the flags from Horizon's keys `auth_required_flag` and `auth_revokable_flag`. Before this change, it read `auth_required` and `auth_revocable`, which Horizon does not send, so the flag getters threw an uninitialized property error.
- `TrustlineFlagsUpdatedEffectResponse::getAuthorizedToMaintainLiabilitiesFlag()` reads Horizon's key `authorized_to_maintain_liabilites_flag` first and keeps its value, false included. Before this change, the SDK read only `authorized_to_maintain_liabilities_flag`, which Horizon does not send.
- `TransactionResponse::getSourceAccountMuxed()` and `getSourceAccountMuxedId()` return Horizon's `account_muxed` and `account_muxed_id`, with `source_account_muxed` and `source_account_muxed_id` as fallbacks when Horizon's keys are missing. Before this change, they read only the second pair, which Horizon does not send, and returned null.
- The response getters named in this entry return null for a value that Horizon omits or sends as null. Before this change, they threw an uninitialized property error. In effects, this covers the flags of account and trustline flag effects and the limit of trustline authorization effects. In other resources, it covers: the links of payment paths and pages; the modification time of accounts and liquidity pools; transaction preconditions. In operations, it covers: the sponsor of a create claimable balance operation; the begin sponsor of a failed end sponsoring operation; the reserve asset of a failed liquidity pool operation.
- A page without links reports no next or previous page, and `getNextPage()` and `getPreviousPage()` return null without a request. Before this change, the page navigation threw an uninitialized property error.
- `LinkResponse::isTemplated()` returns false when Horizon omits `templated`, as HAL defines. Before this change, it threw an uninitialized property error.
- A Horizon problem response without `detail`, such as HTTP 406, becomes a `HorizonRequestException` with the problem's title as message, or the original exception message when the title is missing too. Before this change, the wrapping threw an uninitialized property error.
- `HorizonRequestException` accepts a null previous exception, so `RootRequestBuilder::execute()`, `FeeStatsRequestBuilder::execute()`, and `HealthRequestBuilder::execute()` throw it with the message "not supported". Before this change, they threw an `Error` for a method call on null.
- `RootResponse::getProtocolVersion()` returns Horizon's `current_protocol_version` when the root response has no `protocol_version`, where it threw an uninitialized property error.

## [1.19.0] - 2026-11-26

### Added
- `WebAuth::jwtToken()` takes an optional `authorizationSigner` for the `Authorization` header of the challenge request: a `KeyPair` signs an EdDSA JWT over the request claims with a lifetime of 900 seconds, and a callable returns a token for these claims.
- `ChallengeRequestBuilder::request()` takes an optional authorization token, sends it as a Bearer `Authorization` header in place of the HTTP client's authentication, and checks it before sending without repeating it in an error. It rejects an empty token or one of only spaces and tabs.
- `ChallengeResponse::getNetworkPassphrase()` returns the `network_passphrase` of the challenge response, or null when the field is absent or not a string.
- `WebAuthForContracts::verifySimulation()` simulates signed entries through Soroban RPC. Its `read_write` footprint may hold only nonces of the client, the server, and a client domain account with an entry, and restoration-listed contract code, web auth contract instance, and persistent non-nonce client data.
- `ContractChallengeValidationErrorSimulationFailed` reports a failed simulation or a disallowed footprint entry, and its `getRpcError()` and `getSimulationError()` return the RPC server's untrusted error details.
- `WebAuthForContracts::validateChallenge()` takes the requested client domain as an optional `$clientDomain` and compares it with the `client_domain` argument of the challenge.
- `ClaimantPredicateResponse::getBeforeAbsoluteTimeEpoch()` returns Horizon's `abs_before_epoch` string unchanged, with `absBeforeEpoch` as a fallback, or null when absent.
- `XdrBuffer::assertFullyConsumed()` checks that a buffer holds no unread bytes.
- `DeploySACWithAssetHostFunction` takes optional constructor arguments; with an argument list, including an empty one, it writes `HOST_FUNCTION_TYPE_CREATE_CONTRACT_V2`.
- `XdrJsonHelper::encodeText()` writes SEP-51 JSON text, and `XdrJsonHelper::JSON_DEPTH_LIMIT` holds its nesting limit of 1100 levels.
- `XdrBuffer::getPosition()` returns the number of bytes consumed from the buffer.

### Changed
- `WebAuth::jwtToken()` looks up and signs for a client domain only when the caller requests one and the challenge has a `client_domain` operation, and a domain key pair with a private key signs without the callback. To sign through the callback, pass no key pair or one with the public key only.
- `WebAuth::jwtToken()` checks that a `SIGNING_KEY` it reads from the client domain's `stellar.toml` is a valid G account ID and throws `InvalidArgumentException` for any other value.
- `WebAuth::jwtToken()` adds each decorated signature to the submitted challenge once, at most 20, also without a client domain callback, so a signer passed twice adds one signature.
- `WebAuth::jwtToken()` checks the client account, the signers, the client domain inputs, and the authorization signer before the challenge request, without repeating the account in an error, and sends every non-empty client domain, `"0"` included.
- `WebAuth` requires a valid G account ID as server signing key and throws `InvalidArgumentException` at construction for any other value.
- `ChallengeRequestBuilder` checks the account, memo, and client domain of its parameters, also those set through `forQueryParameters()`, and of a complete URL passed to `request()` before sending. Its errors do not repeat an invalid account, memo, or URL.
- `WebAuth::jwtToken()` accepts a V0 challenge envelope and keeps the V0 form through signing, also through a client domain callback; a fee bump envelope remains rejected.
- `WebAuth::jwtToken()` accepts a challenge with several signatures when one with the server key's hint verifies for the configured network, and keeps the other signatures, each once, in the submitted envelope.
- `WebAuth::jwtToken()` rejects a challenge for a G account that carries an ID memo, zero included, when the request had none, with `ChallengeValidationErrorInvalidMemoValue`.
- `WebAuth::jwtToken()` rejects a challenge whose minimum time is after its maximum time with `ChallengeValidationErrorInvalidTimeBounds`, also within the grace period.
- `WebAuth::jwtToken()` compares a `web_auth_domain` value with the endpoint host as a case-insensitive string, and also accepts `host:port` when the endpoint URL names a port.
- `WebAuth::jwtToken()` throws `ChallengeValidationError` before validating or signing a challenge whose response carries a non-empty `network_passphrase` other than that of the configured network.
- `ChallengeRequestBuilder::request()` accepts a challenge only with HTTP 200. Any other status, also in a Guzzle exception such as a refused redirect, throws `HorizonRequestException` with the server's string `error` or the status as message, never the body; `WebAuth::jwtToken()` passes message and status on in `ChallengeRequestErrorResponse`.
- `ChallengeRequestBuilder::request()` reports a Guzzle exception that carries an HTTP 200 response as a transfer failure: its `HorizonRequestException` keeps the exception message, the response, and the status, and does not read the body as a Horizon error.
- `WebAuth::jwtToken()` returns a token only from an HTTP 200 response without a non-empty `error`, counts `"0"` as a `token` or `error` value, and throws `SubmitCompletedChallengeErrorResponseException` for every HTTP 400 response.
- `WebAuthForContracts` defaults the Soroban RPC URL only for testnet, since the former public default `https://soroban.stellar.org` no longer serves RPC, and throws `InvalidArgumentException` for any other network without one. Pass `$sorobanRpcUrl` to the constructor or to `fromDomain()`, which takes it as a new optional parameter.
- `WebAuthForContracts::jwtToken()` runs `verifySimulation()` before the token request and needs a reachable Soroban RPC server. Errors the RPC server reports for the simulation and disallowed footprint entries throw `ContractChallengeValidationErrorSimulationFailed`; transport and decoding errors propagate.
- `WebAuthForContracts::signAuthorizationEntries()` applies a given expiration ledger to the client entry also without signers, throwing on a conflict with an existing signature; pass null to keep the stored one. Without signers, `jwtToken()` also fills a null one with the latest ledger plus 10.
- `WebAuthForContracts::jwtToken()` and `signAuthorizationEntries()` sign the client domain entry with a domain key pair that has a private key and do not invoke the callback. To sign through the callback, pass no key pair or one with the public key only.
- `WebAuthForContracts` checks the web auth contract id and the server signing key as complete strkeys at construction.
- `WebAuthForContracts` treats `"0"` as a value: as server home domain at construction, as a `stellar.toml` field in `fromDomain()`, and as a client domain, which `jwtToken()` and `getChallenge()` send.
- `WebAuthForContracts::jwtToken()` checks the client account, the signers, and the client domain inputs before the challenge request, without repeating the account in an error; `getChallenge()` checks account and domain, and `signAuthorizationEntries()` the signers.
- `WebAuthForContracts::validateChallenge()` requires one `Map<Symbol, String>` argument with unique keys and a non-empty `nonce`, equal across all entries. It rejects more than one entry for the client, the server, or the client domain account, or more than two when the server is the client domain account.
- `WebAuthForContracts::validateChallenge()` checks the `client_domain` and `client_domain_account` pair against the client domain account and optional domain the caller passes, and rejects it when the caller passes neither. `jwtToken()` looks up and signs for a client domain only when requested and present in the challenge.
- `WebAuthForContracts::jwtToken()` checks that a `SIGNING_KEY` it reads from the client domain's `stellar.toml` is a valid G account ID and throws `InvalidArgumentException` for any other value.
- `WebAuthForContracts::validateChallenge()` checks the server signature in the first signature vector element that carries the server's public key. One entry may serve the server and client domain roles when they share a key, and signing keeps such a server-signed entry unchanged.
- `WebAuthForContracts::validateChallenge()` compares `web_auth_domain` with the endpoint host case-insensitively and accepts both the host and `host:port` when the endpoint URL names a port.
- `WebAuthForContracts::jwtToken()` treats an empty `network_passphrase` in the challenge response as absent.
- `WebAuthForContracts::signAuthorizationEntries()` gives the client domain callback a copy of the entry and returns a decoded copy of an answer that changes only the top-level signature and its expiration ledger; other answers throw `InvalidArgumentException`.
- `ContractChallengeRequestBuilder::request()` accepts a challenge only with HTTP 200. Any other status, also in a Guzzle exception such as a refused redirect, throws `HorizonRequestException` with the server's non-empty `error` text or the status as message, never the body; `jwtToken()` and `getChallenge()` pass both on.
- `ContractChallengeRequestBuilder::request()` reports a Guzzle exception that carries an HTTP 200 response as a transfer failure: its `HorizonRequestException` keeps the exception message, the response, and the status, and does not read the body as a Horizon error.
- `WebAuthForContracts::sendSignedChallenge()` returns a token only from an HTTP 200 response without a non-empty `error`, counts `"0"` as a value, and throws `SubmitContractChallengeErrorResponseException` for every HTTP 400 response.
- The user documentation and the agent skill describe the SEP-45 client simulation with its `ContractChallengeValidationErrorSimulationFailed` exception and the Soroban RPC URL every network except testnet needs. For SEP-10 they cover memo values above `PHP_INT_MAX`, client domain signing and the `authorizationSigner` parameter. They name the Horizon server a SEP-7 submission uses per network and the nesting limit of XDR-JSON.

### Removed
- `XdrConfigUpgradeSetKeyBase`, `XdrInnerTransactionResultPairBase`, `XdrLiquidityPoolDepositOperationBase`, `XdrLiquidityPoolWithdrawOperationBase` and `XdrOperationResultTrBase`. The classes of the same name without `Base` are generated in full and keep their API.

### Fixed
- `ChallengeRequestBuilder::buildUrl()` appends the request parameters, encoded per RFC 3986, to an existing endpoint query before any fragment, and rejects an endpoint query with `account`, `memo`, `home_domain`, or `client_domain`.
- `WebAuth::jwtToken()` throws `ChallengeRequestErrorResponse` with code 0 when the challenge request fails with a transfer error and no HTTP response, and keeps the `HorizonRequestException` of a failed challenge request as previous exception.
- `WebAuthForContracts::signAuthorizationEntries()` passes the client domain entry to the callback and returns a list in input order also for an input array with sparse or string keys.
- `ContractChallengeRequestBuilder::buildUrl()` appends the request parameters, encoded per RFC 3986, to the endpoint query before any fragment, replacing endpoint fields of the same name, and rejects an endpoint query with `account`, `home_domain`, or `client_domain`. A `+` in an endpoint field name stays a plus sign when names are compared.
- `SecretSeedRedaction::keyForMessage()` redacts secret seeds and seed-like runs embedded inside longer strings through `redactSecretSeeds()`, keeping the whole-value `S`/`s` placeholders, so error messages from `Address::fromStrKey()`, `ContractSpec::nativeToXdrSCVal()`, `SignedPayloadSigner::fromAccountId()`, `MuxedContract`, and `SorobanAuthorizationEntry` do not echo an embedded secret seed. Before this change, `keyForMessage()` returned any value not starting with `S` or `s` unchanged, leaving an embedded secret seed in those exception messages.
- `BIP39` entropy validation anchors its lowercase hexadecimal check with `\A` and `\z`, throwing `Exception` ("Invalid entropy (requires hexadecimal)") without PHP warnings for strings with a trailing newline while continuing to reject upper-case hexadecimal digits. Before this change, `$` matched before a trailing newline, so 31 hexadecimal digits followed by `\n` reached `hex2bin()` and raised a PHP warning and a `TypeError`, and 32 hexadecimal digits followed by `\n` failed with an entropy length error.
- `BIP39::useEntropy()` checks that the entropy bit length matches the instance's configured entropy size before modifying instance state, throwing an `Exception` naming only the expected and supplied bit counts on mismatch and leaving any previously configured entropy usable. Before this change, `useEntropy()` accepted any supported BIP-39 length regardless of the configured word count and could produce mnemonics with the wrong word count and an invalid checksum.
- `BIP39::Entropy()`, `BIP39::Generate()`, and `BIP39::Words()` without a `$wordList` argument load the English word list with `WordList::getLanguage(WordList::LANGUAGE_ENGLISH)`. Before this change, they called the non-existent `WordList::English()` method and threw a PHP `Error`.
- `KeyPair::__debugInfo()` returns only `accountId` and `canSign`, so `var_dump()`, `print_r()` and `debug_zval_dump()` omit the secret seed and raw private key bytes. Before this change, dumping a signing `KeyPair` printed the secret seed and the raw private key bytes.
- `TransactionResponse` preserves the raw envelope, result, result metadata and fee metadata XDR strings and decodes each on first getter access, caching only validated values. Before this change, undecodable XDR threw during `fromJson()` and aborted transaction pages and responses embedding a transaction.
- `EffectResponse::fromJson()` preserves an unknown effect type as a base response with its common fields, so effects pages still parse. Before this change, an unknown type threw an `InvalidArgumentException` and aborted the page.
- `KeyPair::fromBip39SeedHex()` throws an `InvalidArgumentException` without echoing the input when `$bip39SeedHex` is empty, has odd length, or contains non-hexadecimal characters. Before this change, odd-length or non-hexadecimal input raised a PHP warning and a `TypeError`, and the empty string was accepted.
- `SorobanServer::loadContractCodeForWasmId()` and `SorobanServer::loadContractInfoForWasmId()` throw an `InvalidArgumentException` without echoing the input before building any request when `$wasmId` is not 64 hexadecimal digits. Before this change, odd-length or non-hexadecimal input raised a PHP warning and a `TypeError`, and other wrong-length hexadecimal values failed later during XDR encoding.
- `BIP39::reverse()` throws an `Exception` without echoing the input before processing words when `$words` does not have a supported word count (12, 15, 18, 21, or 24) or does not match the instance's configured word count, also when checksum verification is disabled. Before this change, a wrong word count could produce odd-length hexadecimal entropy and raise a PHP warning and a `TypeError`, fail with a checksum error, or return a malformed mnemonic when checksum verification was off.
- `TxRepHelper::parseAmount()` throws an `InvalidArgumentException` for a nonzero digit after the seventh decimal place, exponent notation, or a value outside the signed 64-bit stroop range, while accepting trailing fractional zeros and both range boundaries. Before this change, digits were cut without an error, exponent notation produced wrong results, and out-of-range values raised a `TypeError`.
- `XdrEncoder` rejects out-of-range int32, uint32, int64 and BigInteger uint64 values with `InvalidArgumentException`, and `unsignedInteger64()` accepts only PHP ints or decimal integer strings within the PHP int range while preserving negative int bit patterns. Before this change, invalid integers could wrap, change sign or silently saturate during binary encoding.
- `WebAuth::jwtToken()` accepts a challenge whose first operation names the requested home domain and refuses one that names another domain, including when the requested domain is "0". Before this change, validation always used the constructor's domain, rejecting a matching requested domain and accepting the constructor's domain instead, and the request omitted "0".
- `WebAuth::jwtToken()` requires a client domain signing callback to keep the validated transaction body and rejects a non-string answer with `InvalidArgumentException`. Before this change, a callback could replace the transaction that the user signs or remove the server signature.
- `WebAuth::jwtToken()` requires the challenge transaction source to be an unmuxed account equal to the server signing key. Before this change, a server-signed challenge with another transaction source, including a muxed server account, was accepted.
- `WebAuth::jwtToken()` requires operation 0's nonce to be a 64-byte base64 string that strictly decodes to 48 bytes. Before this change, missing, empty, short and invalid base64 nonce values were accepted.
- `XdrJsonHelper::safePreview()`, the generated XDR text readers (`fromJsonValue()`, `fromTxRep()`, `fromTxRepName()`), `TxRep::transactionEnvelopeXdrBase64FromTxRep()`, and the hand-written XDR and TxRep readers replace secret seeds and seed-like runs with `a secret seed (S...)` in their exception messages (before escaping and truncation in `safePreview()`). Before this change, a secret seed passed where another value or prefix was expected appeared in full in the exception message.
- `XdrJsonHelper::ksortRecursive()` throws an `InvalidArgumentException` when a value nests more arrays or objects than `$depth`, counting an empty one. Before this change, an empty array or object passed one level beyond `$depth`.
- `Price::fromString()` returns `false` for a value that is zero, negative, not a decimal number or not finite, and for a value whose continued fraction reaches a numerator or denominator above 2147483647. `ManageSellOfferOperationBuilder` and `ManageBuyOfferOperationBuilder` throw an `InvalidArgumentException` for such a price. Before this change, zero and text that is not a number raised a `DivisionByZeroError`, `1e-10` and `2147483648` gave a fraction outside the 32-bit range, and `1abc` gave 1/1.
- `TxRep::transactionEnvelopeXdrBase64FromTxRep()` throws an `InvalidArgumentException` that names the key for a `MEMO_HASH` or `MEMO_RETURN` value that is not 64 hexadecimal digits. Before this change, such a value raised a PHP warning or failed with a length error that did not name the key.
- A transaction read from a V0 envelope with `AbstractTransaction::fromEnvelopeXdr()`, `fromEnvelopeBase64XdrString()` or `Transaction::fromV0EnvelopeXdr()` writes a V0 envelope from `toEnvelopeXdr()` and `toEnvelopeXdrBase64()`. An unchanged transaction gives the bytes of the input. It writes a V1 envelope while it holds Soroban data or a precondition other than time bounds. The hash, `toXdr()` and the inner transaction of a fee bump keep the V1 form. Before this change, such a transaction was written as a V1 envelope.
- `TransactionResponse::fromJson()` reads a text memo from Horizon's `memo_bytes` field and returns its exact bytes; an invalid `memo_bytes` value throws an `InvalidArgumentException`. Before this change, a text memo with invalid UTF-8 or NUL bytes came back altered, and `fromJson()` threw when the altered text exceeded 28 bytes.
- `TransactionResponse::fromJson()` returns an id memo above `PHP_INT_MAX` as an unsigned decimal string, as `Memo::fromXdr()` does, and throws an `InvalidArgumentException` for a `memo` that is not an unsigned 64-bit integer. Before this change, every id from 2^63 to 2^64-1 became `PHP_INT_MAX`, and an invalid value such as `abc` or `1.5` became an integer.
- `fromBase64Xdr()` and the other readers of a complete XDR value throw when bytes follow the value: an `InvalidArgumentException`, or the `ContractChallengeValidationError` of `WebAuthForContracts::decodeAuthorizationEntries()`. Before this change, the trailing bytes were ignored.
- `XdrTransaction::fromTxRep()` and `XdrTransactionV0::fromTxRep()` build the transaction from valid TxRep. Before this change, they threw a `TypeError`.
- `XdrTimeBounds::fromTxRep()` returns its dates in UTC, as `decode()` does.
- `fromJson()` works on `XdrTransactionBase`, `XdrTransactionV0Base`, `XdrManageDataOperationBase` and `XdrTimeBoundsBase`.
- SEP-51 JSON of `XdrConfigUpgradeSetKey` and `XdrInnerTransactionResultPair` writes `content_hash` and `transaction_hash` as 64 hexadecimal characters. Before this change, it wrote 128, and the classes could not read the standard form.
- `XdrLiquidityPoolDepositOperation`, `XdrLiquidityPoolWithdrawOperation`, `XdrConfigUpgradeSetKey` and `XdrInnerTransactionResultPair` reject a malformed id or hash with an `InvalidArgumentException` in every writer. Before this change, a liquidity pool id or inner transaction hash that was too long was truncated, and one with non-hexadecimal characters was encoded as other bytes.
- A liquidity pool id given as an L address converts to SEP-51 JSON and is written to TxRep as hexadecimal, and `XdrConfigUpgradeSetKey` takes a C address as contract id. Before this change, `toJson()` and `encode()` threw for them, and TxRep wrote the L address.
- `TxRepHelper::hexToBytes()` and the TxRep readers built on it replace a secret seed inside an invalid hexadecimal value with `a secret seed (S...)` in the error message. Before this change, a value that held a quoted or prefixed secret seed appeared in full in the error.
- SEP-45 `WebAuthForContracts::jwtToken()` throws `ContractChallengeRequestErrorResponse` for a challenge response whose `authorization_entries` or a non-null `network_passphrase` is not a string. It throws `SubmitContractChallengeErrorResponseException` for a token response that is not a JSON object or array; a `token` or `error` value that is not a string counts as absent. Before this change, such responses threw a `TypeError`.
- SEP-10 `WebAuth::jwtToken()` throws `ChallengeRequestErrorResponse` for a challenge response without a string `transaction`, and `SubmitCompletedChallengeErrorResponseException` for a token response that is not a JSON object or array; a `token` or `error` value that is not a string counts as absent. `ChallengeResponse::getTransaction()` returns null for a response without a transaction. Before this change, such responses threw a PHP `Error` or `TypeError`.
- The Horizon and SEP request builders treat a response body that is valid JSON but neither an object nor an array, such as a string, a number or `null`, like an invalid JSON body. Before this change, such a body threw a `TypeError`.
- SEP-10 `WebAuth::jwtToken()` and `ChallengeRequestBuilder::forMemo()` take a memo id from 2^63 up as an unsigned decimal string, as `Memo::id()` does, and reject a negative id. Before this change, the memo was an int, so such an id could not be requested, and a negative int was sent unchanged.
- `XdrSponsorshipDescriptor` encodes and decodes its optional account id with the presence flag and takes a nullable key, and `XdrTxAdvertVector` and `XdrTxDemandVector` encode and decode their elements as 32-byte hashes. Before this change, the three classes did not read or write the XDR form of their types.
- `XdrDataValue::encode()` writes an empty value and `"0"` as present. It previously wrote both as absent; manage data operations were not affected.
- A transaction decoded from a V1 or fee bump envelope keeps `PRECOND_V2` preconditions, so its hash and its re-encoded envelope equal the original. Before this change, `PRECOND_V2` preconditions whose values were all defaults were rebuilt as `PRECOND_TIME` or `PRECOND_NONE`, a minimum sequence age from 2^63 up was dropped, and the hash differed from the network hash.
- Muxed ids from 2^63 up are readable as unsigned values: `MuxedAccount::getIdAsString()` and `MuxedContract::getIdAsString()` return the id as a decimal string. Before this change, `getId()` was the only accessor; it returns such ids as negative integers in two's complement form.
- SEP-51 JSON emission writes unsigned 64-bit values from 2^63 up as decimal strings. Before this change, `toJson()` threw for a memo id, a time bound or a duration in that range.
- `TimeBounds::getMinTimeAsString()`, `TimeBounds::getMaxTimeAsString()` and `TransactionPreconditions::getMinSeqAgeAsString()` return values from 2^63 up as unsigned decimal strings. Before this change, the only getters returned such a time bound as a date before 1970 and such an age as a negative integer.
- SEP-10 challenge validation rejects time bounds from 2^63 up. Before this change, a challenge with such a minimum time passed the time bounds check.
- Negative 64-bit XDR values held as `BigInteger` read as negative. Before this change, a decoded -1 read as 18446744073709551615, and TxRep and SEP-51 JSON wrote that number.
- On PHP 8.1, `XdrTimeBounds` keeps a time point of exactly 2^63 seconds when it decodes XDR or reads SEP-51 JSON. Before this change, it read the value as 2^63+1, so the re-encoded transaction differed.
- `GetTransactionResponse::getXdrTransactionMeta()` decodes `resultMetaXdr`. Before this change, it decoded `resultXdr` and threw or returned a wrong object.
- XDR decoding, encoding, TxRep, and SEP-51 JSON input reject arrays, strings, and opaque values longer than the maximum their XDR definition declares, and `TransactionBuilder::build()` rejects more than 100 operations. Before this change, the SDK accepted such values, for example a transaction with 101 operations or a 29-byte memo text.
- `SetOptionsOperation` writes a clear flags or set flags value of 0 and a home domain of "" or "0". Before this change, it dropped them, so clearing a home domain with "" sent nothing and an imported transaction with such a value got another hash. An inflation destination of "" or "0" throws `InvalidArgumentException`.
- `AbstractTransaction::fromEnvelopeXdr()`, `fromEnvelopeBase64XdrString()` and `AbstractOperation::fromXdr()` read an inflation operation as the new `InflationOperation`, which encodes it unchanged. Before this change, they threw "Unknown operation type: 9", so a transaction with inflation could not be read or hashed.
- XDR decoding rejects a string or variable-length opaque value whose padding bytes are not zero. Before this change, such a value decoded and re-encoded with zero padding, so two different byte strings decoded to the same value.
- `XdrDecoder::opaqueVariable()` and `XdrDecoder::string()` throw `InvalidArgumentException` for a length prefix, value, or padding that is cut off. Before this change, a cut-off length prefix raised a PHP warning and a `TypeError`, and a cut-off value or padding returned the available bytes.
- `DeploySACWithAssetHostFunction` keeps a `HOST_FUNCTION_TYPE_CREATE_CONTRACT_V2` host function with its constructor arguments when it reads one. Before this change, it wrote it back as `HOST_FUNCTION_TYPE_CREATE_CONTRACT`, so an imported transaction that deploys a Stellar Asset Contract this way got another hash.
- `toJson()` and `fromJson()` write and read SEP-51 JSON for every value the binary decoder accepts, nested up to 1100 levels, and throw a `JsonException` for deeper JSON. Before this change, JSON nested deeper than 512 levels could be neither written nor read.
- `XdrLedgerKey` XDR-JSON writes and reads the claimable balance and config setting keys with their `balance_id` and `config_setting_id` members, also inside transaction and ledger metadata. Before this change, it wrote both keys without the member and refused the form with it.
- `XdrLedgerKey` TxRep writes and reads a config setting key under `configSetting.configSettingID`. Before this change, it wrote and read the key without its member name.
- `ManageSellOfferOperation`, `ManageBuyOfferOperation`, and their builders accept any 64-bit signed offer id, so `AbstractOperation::fromXdr()` and `AbstractTransaction::fromEnvelopeBase64XdrString()` read, hash, and re-encode operations with a negative offer id. Before this change, a negative offer id threw `InvalidArgumentException`.
- `XdrLedgerKey` writes SEP-51 JSON and TxRep for a pool id given through `forLiquidityPoolId()` or `setLiquidityPoolID()`, and `fromJson()` and `fromTxRep()` set `getLiquidityPoolID()`, as `decode()` does. Before this change, `toJson()` and `toTxRep()` threw an `Error` for such a key, and `getLiquidityPoolID()` returned null after the two readers.
- `XdrLedgerKey` rejects a pool id given through `forLiquidityPoolId()` or `setLiquidityPoolID()` that is neither an L address nor 64 hexadecimal characters with an `InvalidArgumentException` in every writer. Before this change, `encode()` threw a `TypeError` for a pool id with non-hexadecimal characters.
- `XdrContractIDPreimage` writes SEP-51 JSON and TxRep for a preimage built with `forAddress()` or `forAsset()`, and `fromJson()` and `fromTxRep()` set `getAddress()`, `getSalt()` and `getAsset()`, as `decode()` does. Before this change, `toJson()` and `toTxRep()` threw an `Error` or a `TypeError` for such a preimage, and the three getters returned null after the two readers.
- An `InvokeHostFunctionOperation` that creates a contract or deploys a Stellar Asset Contract writes SEP-51 JSON and TxRep, and one read from them converts with `AbstractOperation::fromXdr()`. Before this change, the writers threw an `Error` or a `TypeError`, and `fromXdr()` threw an invalid argument `Exception`.
- `XdrOperationResultTr` writes SEP-51 JSON for a manage buy offer result set through `setManageOfferResult()`, and `fromJson()` sets `getManageOfferResult()` for a manage buy offer result, as `decode()` does. Before this change, `toJson()` threw an `Error`, and `getManageOfferResult()` returned null after `fromJson()`.
- The SEP-51 JSON and TxRep writers refuse a fixed-length opaque value whose length differs from its XDR definition, with an `InvalidArgumentException`. This includes an asset code longer than 4 or 12 bytes. The readers refuse such a value, except the TxRep readers that keep the hexadecimal text, such as for a liquidity pool id, which `encode()` checks. Before this change, the writers and the hexadecimal readers accepted such values.
- `URIScheme::signAndSubmitTransaction()` posts the signed transaction envelope to a `url:` callback in the form field `xdr`, URL-encoded once, as SEP-7 requires. Before this change, the field was URL-encoded twice, so a callback server read percent-encoded text instead of the base64 envelope.
- `URIScheme::signAndSubmitTransaction()` submits a transaction without a callback to the Horizon of the signing network: public, testnet, or futurenet. For any other network passphrase it throws `InvalidArgumentException`. Before this change, a transaction signed for futurenet or a custom network went to the public Horizon.
- `URIScheme::signAndSubmitTransaction()` throws `InvalidArgumentException` for a `callback` that does not start with `url:`, including an empty one, and sends nothing. Before this change, it submitted the transaction to Horizon.
- `URIScheme::getParameterValue()` returns null for a URI without a query, a URI that cannot be parsed, or a parameter given as an array, so `signAndSubmitTransaction()` throws its documented `InvalidArgumentException`. Before this change, these URIs raised a `TypeError`.
- `StellarSDK`, `SorobanServer`, the SEP clients, and the SEP-7 callback refuse a service URL that cannot be parsed or an `https` URL without a host with `InvalidArgumentException`. Before this change, a URL that could not be parsed raised a `TypeError`, and the check accepted an `https` URL without a host.
- `SorobanContractParser::parseContractByteCode()` reads contract byte code by its wasm sections and throws `SorobanContractParserException` with the byte offset for an invalid wasm header, section or entry. Before this change, it returned a shortened spec without an error when a spec entry did not decode, and threw for an empty spec section.
- `SorobanContractInfo::$metaEntries` combines the entries of every `contractmetav0` section in module order, with the values of repeated `sep` entries joined by a comma as SEP-47 defines, and `$supportedSeps` lists the SEPs among them. Before this change, the entries of later `contractmetav0` sections were lost, and only the last `sep` value of the first section counted.
- `SorobanClient::deploy()` and `SorobanClient::deployFromExternalRef()` throw `SorobanContractParserException` before they build the deployment transaction when they cannot parse the code entry from the RPC. Before this change, they ignored the parser error and went on with the deployment.

### Security
- The SEP-10 challenge and token requests to an HTTPS URL and `StellarToml::fromDomain()` follow redirects only to HTTPS; disabled redirects and the other redirect settings of the HTTP client stay as configured. When the redirect protocols of the HTTP client exclude HTTPS, these requests follow no redirect.
- The SEP-45 challenge and token requests to an HTTPS URL follow redirects only to HTTPS; disabled redirects and the other redirect settings of the HTTP client stay as configured. When the redirect protocols of the HTTP client exclude HTTPS, these requests follow no redirect.
- `SubmitContractChallengeUnknownResponseException` names only the HTTP status in its message, since the response body can carry a token; `getResponseBody()` still returns the body.
- The SDK requires phpseclib 3.0.58 or newer, the version that fixes the advisory GHSA-w3p9-g4p2-h3rr about parsing encrypted keys. The SDK parses no encrypted keys with phpseclib.

## [1.18.0] - 2026-11-14

### Added
- `ReportedContractError` and `SimulateTransactionResponse::reportedContractError()` return an immutable code, provenance and optional emitting contract ID selected from the host header or diagnostic events.
- `SorobanSimulationException` carries an immutable base64 diagnostic-event snapshot, the reported contract error and the original JSON-RPC error when a Soroban client simulation fails.
- `LedgerEntry::getLedgerKeyXdr()` decodes the response key as an `XdrLedgerKey`.
- `SACClient` opens a Stellar Asset Contract from an `Asset` or a contract id without an RPC request. It has typed `balance`, `transfer`, `transferAndSend`, `decimals`, `name`, and `symbol`, `toBaseUnits()` for decimal amounts, and a read-only mode without a keypair.
- `Asset::getContractId()` derives the asset's Stellar Asset Contract id.
- `SACSpec` embeds the Stellar Asset Contract spec at upstream commit 4f08d14.
- `SorobanClient::forSpecEntries()` builds a client from spec entries without an RPC request. With `readOnly: true`, carried in `AssembledTransactionOptions::$readOnly`, its transactions simulate without loading the source account and refuse to sign and to send.

### Changed
- `SorobanClient::forClientOptions()` opens Stellar Asset Contracts with the embedded spec.
- The user documentation and the agent skill describe the Stellar Asset Contract client and reading the reported contract error of a failed simulation from `SorobanSimulationException`. The skill lists that exception in its exception hierarchy and names the messages the TxRep parser throws. After a restore, its example says to rebuild the original transaction from a freshly loaded account.

### Deprecated
- `LedgerEntry::getKeyXdr()` decodes the ledger key bytes as an `XdrSCVal`, which does not yield the key; use `getLedgerKeyXdr()`.

### Fixed
- Soroban client simulation failures include reported contract errors hidden by constructor or authorization failures in their messages when diagnostic events provide them.
- Soroban client JSON-RPC simulation failures name the RPC code and message and retain the original RPC error.
- TxRep parsing rejects a malformed integer or a value outside the field's XDR width with an `InvalidArgumentException` that names the field key and the text, replaces anything in the text that may be a secret seed with `a secret seed (S...)`, and reads and writes uint64 values at or above 2^63 unsigned.
- Binary XDR decoding of the self-containing types (`XdrSCVal`, `XdrClaimPredicate`, `XdrSCSpecTypeDef`, `XdrSorobanAuthorizedInvocation` and others) stops at 500 nested levels with an `InvalidArgumentException`, and a failed decode leaves the buffer's depth counter unchanged.
- `ContractSpec::nativeToXdrSCVal` rejects a u32 or i32 integer outside its range and a `BytesN` string of another byte length with an `InvalidArgumentException` that names the value or length and the bound.
- `ContractSpec::nativeToXdrSCVal` and `funcArgsToXdrSCValues` convert a struct, union, or enum value when an earlier function, event, or error enum has the same name, instead of throwing an `InvalidArgumentException` "failed to parse udt".
- `AssembledTransaction::send` and `signAndSend` poll every three seconds until `timeoutInSeconds`, retry status requests that fail in transport or with an RPC error, bound each request by the remaining time and the client's own limits, and name the last error when polling expires.
- Errors for an invalid address, id, signer key, wasm hash, or hex string leave out a value that starts with `S` or `s`. They name it as `a secret seed (S...)` or as a value starting with S. Errors that show other caller text replace each run of 40 or more letters and digits that starts with `S` or `s` with `a secret seed (S...)`. This also covers a seed with a changed, missing, or added character. Such text includes amounts, asset codes and types, federation addresses, executable tags, duplicate map keys, pool share assets, SEP-51 JSON numbers and keys, and TxRep values and field keys. It also includes the names of Soroban functions, methods, and enum cases. The `ContractSpec` u64, timepoint, and duration conversion errors use `a secret seed (S...)` in place of `[redacted seed]`.
- `TxRepHelper::parseTrustlineAsset` and `TxRep::transactionEnvelopeXdrBase64FromTxRep` throw only an `InvalidArgumentException` for a trust line asset of 64 characters that is not a hexadecimal pool id, and raise no PHP warning before it.
- `AssembledTransaction::simulate` refreshes the source sequence after automatic restore, preserves operations, memo, preconditions and inclusion fee, and re-simulates the rebuilt transaction so it is ready to sign and send.

### Security
- The Horizon request builders, the `StellarSDK` methods that use them, and the FriendBot helpers throw an `InvalidArgumentException` before any request for a value that starts with `S` or `s`. This holds for an account id, signer, sponsor, claimant, asset issuer, liquidity pool id, or transaction hash, so a secret seed passed by mistake is not sent.

## [1.17.0] - 2026-10-24

### Added
- `ContractCreditedEffectResponse` exposes the muxed contract destination through `getContractMuxed()` and `getContractMuxedId()` when Horizon reports a transfer or mint to a muxed contract address.
- `SorobanServer` and `URIScheme` accept an optional Guzzle `Client` as their last constructor parameter. `SorobanServer` sends its RPC requests through it, `URIScheme` its stellar.toml fetches and callback submissions, so applications can set timeouts, proxies and middleware.

### Changed
- The `InvokeContractHostFunction` constructor, `InvokeContractHostFunction::setContractId` and `AssembledTransaction::buildWithOp` accept only a `C...` strkey or 64 hexadecimal characters as the contract to invoke and reject any other id with an `InvalidArgumentException` such as "The contract to invoke must be a contract (C...) address, got a muxed contract (W...) address: W...; use its base contract (C...) address"; `AssembledTransaction::build` and `buildWithOp` reject it before any request, while `InvokeContractHostFunction::fromXdr` and `toXdr` decode and re-encode every address kind unchanged.
- `SorobanServer::loadContractCodeForContractId`, `SorobanServer::loadContractInfoForContractId` and `SorobanClient::forClientOptions` reject a contract id that is not a contract address before any request with an `InvalidArgumentException` such as "The contract to load must be a contract (C...) address, got <kind> address: <id>"; a muxed contract id gets the advice to use its base contract (C...) address, and the message names a secret seed by its kind only.
- `SorobanServer::getContractData` rejects an owner that is not a contract address with an `InvalidArgumentException` such as "The contract data owner must be a contract (C...) address, got <kind> address: <id>", and a key that is or holds a muxed account or muxed contract address, inside vectors and maps at any depth, with "Contract data keys cannot contain muxed account (M...) or muxed contract (W...) addresses", both before any request.
- The user documentation and the agent skill cover the contract id forms and key rule of `SorobanServer::getContractData`, the optional Guzzle client of `SorobanServer` and `URIScheme`, and the six response classes of the payments stream. They name the stellar.toml errors for a mistyped field, a non-empty `DOCUMENTATION` list, or an empty currency file, and the malformed-response error of `TransferServerService::transaction`. They list the unsigned 64-bit input forms of `ContractSpec` and attribute the `W...` strkey to SEP-23. The offer and effect examples call `getOfferId()`, `Asset::canonicalForm()`, and `getHumanReadableEffectType()`.

### Deprecated
- `EventInfo::$inSuccessfulContractCall`: Stellar RPC 30 and later omit the field; the SDK still reads it from older servers.

### Fixed
- `InvokeContractHostFunction::toXdr` rejects an id that names no address with an `InvalidArgumentException` that names the id instead of raising a PHP Error.
- `TransferServerService::transaction` rejects a SEP-6 response without a `transaction` object with an `InvalidArgumentException` that names the missing member instead of raising a PHP warning and a `TypeError`.
- `TxRepHelper::unescapeString` passes a `\x` escape without two hex digits through literally without raising a PHP deprecation.
- `PaymentsRequestBuilder::stream` delivers `invoke_host_function` records (Stellar Asset Contract transfers) as `InvokeHostFunctionOperationResponse` instead of ending the stream with an `UnhandledMatchError`.
- `EventInfo` reads the operation and transaction indexes of each event returned by `SorobanServer::getEvents` from the `operationIndex` and `transactionIndex` fields stellar-rpc sends, so `getOpIndex()` and `getTxIndex()` return them instead of null.
- `StellarToml`, `fromDomain` and `currencyFromUrl` reject a field of the wrong type with an `Exception` that names the field and the type found instead of raising a `TypeError`.
- `currencyFromUrl` rejects currency TOML files with no fields, and `StellarToml` rejects non-empty `DOCUMENTATION` lists, with an `Exception` naming the URL or field and what was found.
- `LedgerEntry` reads the entry extension from the `extXdr` key that `getLedgerEntries` returns.
- `ContractSpec::nativeToXdrSCVal` converts u64, timepoint and duration values from non-negative integers or decimal strings across the full unsigned 64-bit range.

## [1.16.0] - 2026-10-14

Migration guide: [docs/migration/1.16.0.md](docs/migration/1.16.0.md)

### Added
- Muxed contract addresses (`W...`, CAP-0084).
  `StrKey::encodeMuxedContractId`, `decodeMuxedContractId`, and `isValidMuxedContractId` encode,
  decode, and validate the SEP-0023 strkey, whose payload is the 32-byte contract id followed by the
  8-byte big-endian id. `Address` gains `TYPE_MUXED_CONTRACT`, `getMuxedContractId`,
  `setMuxedContractId`, `fromMuxedContractId`, `fromMuxedContract`, and `fromStrKey`; `fromAnyId`
  accepts `W...`. `MuxedContract` takes a contract id as a `C...` strkey or 64 hexadecimal
  characters and an optional integer id. `getAddress` returns `W...` with an id and `C...` without;
  `fromAddress`, `fromXdrSCAddress`, `toXdrSCAddress`, and `toAddress` convert between
  representations. Ids above `PHP_INT_MAX` use negative integers in two's complement form.
  `XdrSCAddress::forMuxedContractId` builds the address, and `XdrSCVal::toNative` returns an
  `Address` for the new arm. TxRep writes a muxed contract as `.muxedContract.id` and
  `.muxedContract.contractId`. `VersionByte::MUXED_CONTRACT_ID` is `22 << 3`,
  `CryptoConstants::STRKEY_MUXED_CONTRACT_ID_LENGTH` is 69, and
  `StellarConstants::MUXED_CONTRACT_DECODED_LENGTH` is 40.
- The [SEP-23 compatibility matrix](compatibility/sep/SEP-0023_COMPATIBILITY_MATRIX.md) documents
  strkey format support and specification test vectors.

### Changed
- Breaking: `ContractSpec::nativeToXdrSCVal` and `funcArgsToXdrSCValues` accept `G...` or `C...`
  strkeys or account or contract `Address` objects for an `Address` parameter. A `MuxedAddress`
  parameter also accepts `M...` and `W...` strkeys or the corresponding `Address` objects. Callers
  passing a muxed address to an `Address` parameter must use its underlying account or contract
  address, or a contract function with a `MuxedAddress` parameter. Claimable balance and liquidity
  pool addresses, malformed strings, objects that cannot encode, and other value types throw
  `InvalidArgumentException` naming the parameter type and the value or its type. Prebuilt
  `XdrSCVal` values pass through for `Address` and `MuxedAddress` parameters; `null` is accepted
  only for void or optional types. Before this change, an `Address` parameter also accepted an
  `M...` strkey and passed any `Address` object through unchecked, and a `MuxedAddress` parameter
  threw for every string.
- Breaking: Soroban authorization rejects muxed account (`M...`) and muxed contract (`W...`)
  addresses with `InvalidArgumentException`. Use the underlying `G...` or `C...` address for
  credentials, signing targets, and delegates. `SorobanAuthorizationEntry::sign` checks the
  credential address and `forAddress`; `withDelegates` and the `SorobanCredentials` address
  factories check credentials and delegates. `AssembledTransaction::signAuthEntries` and
  `WebAuthForContracts::signAuthorizationEntries` check the credentials they sign before writing an
  expiration or invoking a signing callback. Before this change, an `M...` `forAddress` target or
  delegate was rejected with other messages, and a muxed credential address was signed without a
  check.
- Breaking: the SDK requires PHP 8.1 or higher; `composer.json` declares `php >=8.1`. Projects on
  PHP 8.0 stay on 1.15.0 until they move to 8.1. The floor was 8.0, a version without security
  support since 2023-11 and outside the CI matrix.
- XDR definitions support CAP-0084 muxed contract addresses and CAP-0087 ML-DSA cost types.
  `XdrSCAddressType::SC_ADDRESS_TYPE_MUXED_CONTRACT` has value 5, and `XdrSCAddress` gains the
  `muxedContract` arm with an `XdrMuxedContract` whose constructor takes `id`, then `contractId`.
  `XdrContractCostType` gains nine members from `MlDsa44DecodeVerifyingKey` (86) through
  `VerifyMlDsa87Sig` (94). XDR-JSON renders a muxed contract as its `W...` strkey and adds the enum
  names `muxed_contract` and `ml_dsa44_decode_verifying_key` through `verify_ml_dsa87_sig`. Code
  that dispatches on these values must handle the new cases when receiving them. Before this change,
  decoding `SC_ADDRESS_TYPE_MUXED_CONTRACT` or a cost type from 86 to 94 threw
  `InvalidArgumentException` for an unknown enum value.
- XDR definitions support millisecond ledger close times (CAP-0088). `XdrStellarValueType` gains
  `STELLAR_VALUE_SIGNED_MS` (3) and `STELLAR_VALUE_EMPTY_TX_SET_MS` (4). `XdrStellarValueExt` gains
  `signedMsValue` (`XdrStellarValueSignedMsValue`) and `proposedMsValue`
  (`XdrStellarValueProposedMsValue`), carrying `closeTimeMs` as a PHP integer. XDR-JSON uses
  `signed_ms`, `empty_tx_set_ms`, and `close_time_ms`. Code that dispatches on these values must
  handle the new members; existing values and JSON keys retain their meaning. Before this change,
  decoding `STELLAR_VALUE_SIGNED_MS` or `STELLAR_VALUE_EMPTY_TX_SET_MS` threw
  `InvalidArgumentException` for an unknown enum value.
- SEP compatibility matrices state the specification version and status that the assessment uses.
- The Horizon compatibility matrix targets Horizon v29.0.0 and the Soroban RPC matrix targets
  stellar-rpc v29.0.1; both retain their reported coverage.
- The [SEP guide index](docs/sep/README.md) and [contract parser
  guide](docs/soroban.md#contract-parser) document SEP-46 metadata, SEP-47 interface discovery, and
  SEP-48 interface specifications. The parser example shows the declared SEP numbers in the
  `supportedSeps` property of `SorobanContractInfo`. The README lists 23 supported SEPs, and the
  agent skill documents the same three SEPs.
- The user documentation and the agent skill describe the behavior of this release: muxed contract
  addresses in every strkey list and section, the `ContractSpec` address rules, the address guards
  of Soroban authorization, the expiration rule of `signAuthEntries`, the host key order of map
  arguments, the pool-share asset order, the PHP 8.1 floor, the count of 31 streaming endpoints,
  the unsigned placeholder in the SEP-45 example, and the top-level signature rule of entries with
  delegates.
- The repository documents its build, test, generation and contribution rules in `AGENTS.md` and
  `CONTRIBUTING.md`; CI checks that every path `AGENTS.md` names exists.

### Fixed
- Breaking: `AssembledTransaction::signAuthEntries` and `SorobanAuthorizationEntry::sign` keep
  `signatureExpirationLedger` when any top-level or delegate node already carries a signature,
  preserving earlier signatures when another signer signs the entry. Callers must omit an explicit
  expiration or pass the stored value; a conflicting `validUntilLedgerSeq` or
  `signatureExpirationLedger` throws `InvalidArgumentException` naming both values.
  `signAuthEntries` fetches the latest ledger at most once, only for unsigned entries that need the
  default of the latest ledger plus 100. It signs copies and replaces the transaction's auth entries
  only after every matching entry signs successfully, so a failure leaves them unchanged.
  `SorobanAuthorizationEntry::resolveSignatureExpirationLedger` exposes the same expiration check.
  Before this change, `signAuthEntries` passed a fresh expiration ledger on every call. A second
  signer whose call computed a later default or passed another explicit value therefore signed a
  different payload than the first, and the host rejected the entry. A signature value of void or an
  empty vector counts as unsigned, which matches the placeholder js-stellar-sdk writes.
  `SorobanAuthorizationEntry::carriesSignature` exposes the check.
- Breaking: `XdrSCVal::forMap` and maps and map-encoded structs built by `ContractSpec` use the
  Soroban host's key order, fixing host rejection of arguments emitted in insertion order. Callers
  must supply distinct keys; keys equal in host order throw `InvalidArgumentException` naming the
  duplicate key. The public `ScValHostOrder::compare` comparator covers every value type, including
  signed integer and nonce ordering. Decoding preserves the wire order.
- Breaking: `AssetTypePoolShare` validates credit assets of the same type and code by the issuers'
  raw 32-byte public keys, matching stellar-core. Strkey text orders some issuer pairs differently.
  Construction and `Asset::fromXdrChangeTrustAsset` accept the correct order and reject the reversed
  pair with `RuntimeException` naming both assets. Before this change, the SDK used that text order,
  so for such a pair it rejected the order stellar-core accepts and accepted the reversed one.
- `TransactionInfo` reads `diagnosticEventsXdr` from each transaction returned by
  `SorobanServer::getTransactions`, exposing the server's diagnostic events. Before this change the
  property stayed null because the SDK read the absent `diagnostic_events` key.
- The [SEP-29 guide](docs/sep/sep-29.md) replaces vanished example accounts with variables whose
  comments describe the required funded accounts and memo settings, so callers can run the examples
  with their own accounts.
- `HorizonRequestException::__construct` and the `stream()` methods of the effects, ledgers,
  operations, payments, and transactions request builders declare their optional parameters as
  nullable types. PHP 8.4 and later reported an implicit-nullable deprecation when these classes
  loaded.
- `AssembledTransaction::sign` stops on an unsigned account at the top level of a
  `SOROBAN_CREDENTIALS_ADDRESS_WITH_DELEGATES` entry whatever its delegate nodes carry, and blocks
  on every unsigned account `needsNonInvokerSigningBy` reports. Before this change, the check
  treated such an account as satisfied when every delegate node carried a signature or the entry
  had no delegate nodes, so `sign` produced an envelope the host rejects when it authenticates the
  entry: an account address authenticates with its own signatures (CAP-71). A custom account
  contract at the top level never blocks.
