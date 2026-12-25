<?php declare(strict_types=1);

// Copyright 2025 The Stellar PHP SDK Authors. All rights reserved.
// Use of this source code is governed by a license that can be
// found in the LICENSE file.

namespace Soneso\StellarSDKTests\Integration;

use PHPUnit\Framework\TestCase;
use Soneso\StellarSDK\StellarSDK;
use Soneso\StellarSDK\Responses\Health\HealthResponse;
use Soneso\StellarSDK\Exceptions\HorizonRequestException;

class HealthTest extends TestCase
{
    private string $testOn = 'testnet'; // 'futurenet' or 'testnet'
    private StellarSDK $sdk;

    public function setUp(): void
    {
        if ($this->testOn === 'testnet') {
            $this->sdk = StellarSDK::getTestNetInstance();
        } elseif ($this->testOn === 'futurenet') {
            $this->sdk = StellarSDK::getFutureNetInstance();
        }
    }

    /**
     * Test the health endpoint against live Horizon testnet
     */
    public function testHealthEndpointLive(): void
    {
        $this->assertHealthy($this->sdk->health());
    }

    /**
     * Test getting health status from public network
     */
    public function testHealthOnPublicNet(): void
    {
        $sdk = StellarSDK::getPublicNetInstance();

        try {
            $healthResponse = $sdk->health();
        } catch (HorizonRequestException $e) {
            $status = $e->getStatusCode();
            if ($status !== null && $status < 500) {
                throw $e;
            }
            $this->markTestSkipped('Public network is not reachable: ' . $e->getMessage());
        }
        $this->assertHealthy($healthResponse);
    }

    private function assertHealthy(HealthResponse $health): void
    {
        $this->assertTrue($health->getDatabaseConnected());
        $this->assertTrue($health->getCoreUp());
        $this->assertTrue($health->getCoreSynced());
    }
}
