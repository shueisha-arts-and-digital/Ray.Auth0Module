<?php

declare(strict_types=1);

namespace Ray\Auth0Module\Http;

use Auth0\SDK\Configuration\SdkConfiguration;
use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;
use Ray\Auth0Module\Auth\Auth;
use Ray\Auth0Module\Provider\AuthenticationClientProvider;
use ReflectionProperty;

class HttpClientFactoryTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $config = [
        'domain' => 'example.auth0.com',
        'clientId' => 'AUTH0_CLIENT_ID',
        'clientSecret' => 'AUTH0_CLIENT_SECRET',
        'audience' => ['https://api.example.com'],
    ];

    public function testReturnsNullWithoutTimeout() : void
    {
        $this->assertNull(HttpClientFactory::fromConfig($this->config));
    }

    public function testTimeoutOnly() : void
    {
        $client = HttpClientFactory::fromConfig(['timeout' => 1.5] + $this->config);

        $this->assertInstanceOf(Client::class, $client);
        $this->assertSame(1.5, $client->getConfig('timeout'));
        $this->assertNull($client->getConfig('connect_timeout'));
    }

    public function testAuthenticationUsesTimeoutClient() : void
    {
        $authentication = (new AuthenticationClientProvider(['timeout' => 10] + $this->config))->get();
        $client = $authentication->getConfiguration()->getHttpClient();

        $this->assertInstanceOf(Client::class, $client);
        $this->assertSame(10.0, $client->getConfig('timeout'));
    }

    public function testExplicitHttpClientIsPreferred() : void
    {
        $explicit = new Client();
        $authentication = (new AuthenticationClientProvider(['timeout' => 10, 'httpClient' => $explicit] + $this->config))->get();

        $this->assertSame($explicit, $authentication->getConfiguration()->getHttpClient());
    }

    public function testAuthUsesTimeoutClient() : void
    {
        $auth = new Auth(['timeout' => 10] + $this->config);
        $configuration = (new ReflectionProperty(Auth::class, 'configuration'))->getValue($auth);
        $this->assertInstanceOf(SdkConfiguration::class, $configuration);
        $client = $configuration->getHttpClient();

        $this->assertInstanceOf(Client::class, $client);
        $this->assertSame(10.0, $client->getConfig('timeout'));
    }
}
