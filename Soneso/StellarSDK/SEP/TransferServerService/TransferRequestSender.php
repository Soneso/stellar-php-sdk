<?php declare(strict_types=1);

// Copyright 2026 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDK\SEP\TransferServerService;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Soneso\StellarSDK\Constants\NetworkConstants;

/**
 * Sends a SEP-6 deposit or withdraw request and throws the corresponding SDK exception
 * for a 403 response with a type defined by SEP-6, whether http_errors is enabled or disabled.
 *
 * @package Soneso\StellarSDK\SEP\TransferServerService
 * @internal
 * @see https://github.com/stellar/stellar-protocol/blob/master/ecosystem/sep-0006.md#deposit-and-withdraw-shared-responses
 */
final class TransferRequestSender
{
    /**
     * For all other errors, the exception of the HTTP client reaches the caller unchanged.
     *
     * @param Client $client
     * @param RequestInterface $request
     * @param string $authenticationMessage Endpoint-specific authentication error
     * @return ResponseInterface
     * @throws AuthenticationRequiredException
     * @throws CustomerInformationNeededException
     * @throws CustomerInformationStatusException
     * @throws GuzzleException
     */
    public static function send(Client $client, RequestInterface $request, string $authenticationMessage): ResponseInterface
    {
        try {
            $response = $client->send($request);
        } catch (ClientException $error) {
            $response = $error->getResponse();
        }

        if ($response->getStatusCode() === NetworkConstants::HTTP_FORBIDDEN) {
            $body = $response->getBody();
            $data = json_decode((string) $body, true);
            $type = $data['type'] ?? null;
            if ($type === 'authentication_required') {
                throw new AuthenticationRequiredException($authenticationMessage);
            }
            if ($type === 'non_interactive_customer_info_needed') {
                throw new CustomerInformationNeededException(CustomerInformationNeededResponse::fromJson($data));
            }
            if ($type === 'customer_info_status' && is_string($data['status'] ?? null)) {
                throw new CustomerInformationStatusException(CustomerInformationStatusResponse::fromJson($data));
            }
            if ($body->isSeekable()) {
                $body->rewind();
            }
        }
        if (isset($error)) {
            throw $error;
        }
        return $response;
    }
}
