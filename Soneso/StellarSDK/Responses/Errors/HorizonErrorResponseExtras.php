<?php  declare(strict_types=1);

// Copyright 2021 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDK\Responses\Errors;

/**
 * Represents additional error information for transaction failures
 *
 * Contains extra details about failed transactions including XDR representations,
 * transaction and inner transaction result codes, transaction hash, diagnostic events,
 * asynchronous submission errors, and invalid parameter details. This information helps
 * diagnose why a request or transaction was rejected.
 *
 * @package Soneso\StellarSDK\Responses\Errors
 * @see HorizonErrorResponse For the parent error response
 * @since 1.0.0
 */
class HorizonErrorResponseExtras
{
    private ?string $envelopeXdr = null;
    private ?string $resultXdr = null;
    private ?string $resultCodesTransaction = null;
    private ?string $resultCodesInnerTransaction = null;
    /**
     * @var array<string>|null $resultCodesOperation
     */
    private ?array $resultCodesOperation = null;
    private ?string $txHash = null;
    /** @var list<string>|null */
    private ?array $diagnosticEvents = null;
    /** @var string|array<string, mixed>|null */
    private string|array|null $error = null;
    private ?string $invalidField = null;
    private ?string $reason = null;

    /**
     * Gets the base64-encoded TransactionEnvelope XDR
     *
     * Represents the transaction envelope whose failure triggered this response.
     *
     * @return string|null The envelope XDR, or null if not available
     */
    public function getEnvelopeXdr(): ?string
    {
        return $this->envelopeXdr;
    }

    /**
     * Gets the base64-encoded TransactionResult XDR
     *
     * Represents the transaction result returned by Stellar Core when submitting this transaction.
     *
     * @return string|null The result XDR, or null if not available
     */
    public function getResultXdr(): ?string
    {
        return $this->resultXdr;
    }

    /**
     * Gets the transaction result code
     *
     * The result code returned by Stellar Core can be used to look up more information
     * about the error in the documentation.
     *
     * @return string|null The transaction result code, or null if not available
     */
    public function getResultCodesTransaction(): ?string
    {
        return $this->resultCodesTransaction;
    }

    /**
     * Gets the inner transaction result code Horizon sends for fee bump failures
     *
     * @return string|null The value reported by Horizon, or null when absent
     */
    public function getResultCodesInnerTransaction(): ?string
    {
        return $this->resultCodesInnerTransaction;
    }

    /**
     * Gets the operation result codes
     *
     * An array of result codes returned by Stellar Core for each operation. These codes
     * can be used to look up more information about errors in the documentation.
     *
     * @return array<string>|null The operation result codes, or null if not available
     */
    public function getResultCodesOperation(): ?array
    {
        return $this->resultCodesOperation;
    }

    /**
     * Gets the transaction hash
     *
     * The hash of the transaction if it was submitted.
     *
     * @return string|null The transaction hash, or null if not available
     */
    public function getTxHash(): ?string
    {
        return $this->txHash;
    }

    /**
     * Gets the base64 XDR diagnostic events Horizon sends for transaction failures
     *
     * @return list<string>|null The value reported by Horizon, or null when absent
     */
    public function getDiagnosticEvents(): ?array
    {
        return $this->diagnosticEvents;
    }

    /**
     * Gets the error Horizon sends for asynchronous submission failures
     *
     * @return string|array<string, mixed>|null The value reported by Horizon, or null when absent
     */
    public function getError(): string|array|null
    {
        return $this->error;
    }

    /**
     * Gets the invalid_field detail Horizon sends for invalid request parameters
     *
     * @return string|null The value reported by Horizon, or null when absent
     */
    public function getInvalidField(): ?string
    {
        return $this->invalidField;
    }

    /**
     * Gets the reason detail Horizon sends for invalid request parameters
     *
     * @return string|null The value reported by Horizon, or null when absent
     */
    public function getReason(): ?string
    {
        return $this->reason;
    }

    protected function loadFromJson(array $json): void
    {
        if (isset($json['envelope_xdr'])) $this->envelopeXdr = $json['envelope_xdr'];
        if (isset($json['result_xdr'])) $this->resultXdr = $json['result_xdr'];
        if (isset($json['result_codes'])) {

            if (isset($json['result_codes']['transaction'])) $this->resultCodesTransaction = $json['result_codes']['transaction'];
            if (isset($json['result_codes']['inner_transaction'])) $this->resultCodesInnerTransaction = $json['result_codes']['inner_transaction'];

            $this->resultCodesOperation = array();
            if (isset($json['result_codes']['operations'])) {
                foreach ($json['result_codes']['operations'] as $resultCode) {
                    $this->resultCodesOperation[] = $resultCode;
                }
            }
        }
        if (isset($json['hash'])) $this->txHash = $json['hash'];
        if (isset($json['diagnostic_events'])) $this->diagnosticEvents = $json['diagnostic_events'];
        if (isset($json['error'])) $this->error = $json['error'];
        if (isset($json['invalid_field'])) $this->invalidField = $json['invalid_field'];
        if (isset($json['reason'])) $this->reason = $json['reason'];
    }

    public static function fromJson(array $json): HorizonErrorResponseExtras
    {
        $result = new HorizonErrorResponseExtras();
        $result->loadFromJson($json);
        return $result;
    }
}