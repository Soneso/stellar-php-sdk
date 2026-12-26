<?php

namespace Soneso\StellarSDKTests\Integration;

use PHPUnit\Framework\TestCase;
use Soneso\StellarSDK\SEP\Toml\StellarToml;

class SEP001Test extends TestCase
{
    public function testTomlDomain(): void
    {
        $stellarToml = StellarToml::fromDomain("soneso.com");
        $generalInformation = $stellarToml->getGeneralInformation();
        $this->assertNotNull($generalInformation);
        $this->assertEquals("2.0.0", $generalInformation->version);
        $this->assertEquals("Public Global Stellar Network ; September 2015", $generalInformation->networkPassphrase);
        $this->assertEquals("GBBHQ7H4V6RRORKYLHTCAWP6MOHNORRFJSDPXDFYDGJB2LPZUFPXUEW3", $generalInformation->signingKey);

        $principals = $stellarToml->getPrincipals();
        $this->assertNotNull($principals);
        $this->assertCount(1, $principals);
        $this->assertEquals("Jane Jedidiah Johnson", $principals->toArray()[0]->name);

        $currencies = $stellarToml->getCurrencies()->toArray();
        $this->assertCount(4, $currencies);
        $this->assertEquals("USD", $currencies[0]->code);
        $this->assertEquals("GCZJM35NKGVK47BB4SPBDV25477PZYIYPVVG453LPYFNXLS3FGHDXOCM", $currencies[0]->issuer);

        // The fourth currency links to a file of its own.
        $this->assertEquals("https://soneso.com/.well-known/TESTC.toml", $currencies[3]->toml);
        $currency = StellarToml::currencyFromUrl($currencies[3]->toml);
        $this->assertEquals("TESTC", $currency->code);
        $this->assertEquals("GCPWPTAX6QVJQIQARN2WESISHVLN65D4HAGQECHLCAV22UST3W2Q6QTA", $currency->issuer);
    }

}
