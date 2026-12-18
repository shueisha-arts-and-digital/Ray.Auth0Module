<?php

declare(strict_types=1);

namespace Ray\Auth0Module\Http;

use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;
use function is_float;
use function is_int;

use Psr\Http\Client\ClientInterface;
use Ray\Auth0Module\Exception\InvalidConfiguration;
use function sprintf;

/**
 * config の timeout / connectTimeout から、タイムアウト付きの HTTP クライアントを作る
 *
 * SDK が自動で用意するクライアントにはタイムアウトがない。
 * また 9.x の ManagementClientOptions::$timeout は、Wrapper が HTTP クライアントを独自の PSR-18 実装で包むため効かず、
 * トークン取得にも適用されない。そのため、タイムアウトはクライアント自体に設定して渡す。
 */
final class HttpClientFactory
{
    /**
     * @param array<string, mixed> $config
     */
    public static function fromConfig(array $config) : ?ClientInterface
    {
        $timeout = self::optionalSeconds($config, 'timeout');
        $connectTimeout = self::optionalSeconds($config, 'connectTimeout');
        if ($timeout === null && $connectTimeout === null) {
            return null;
        }

        $options = [];
        if ($timeout !== null) {
            $options[RequestOptions::TIMEOUT] = $timeout;
        }

        if ($connectTimeout !== null) {
            $options[RequestOptions::CONNECT_TIMEOUT] = $connectTimeout;
        }

        return new Client($options);
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function optionalSeconds(array $config, string $key) : ?float
    {
        $value = $config[$key] ?? null;
        if ($value === null) {
            return null;
        }

        if ((! is_int($value) && ! is_float($value)) || $value <= 0) {
            throw new InvalidConfiguration(sprintf('Auth0 config "%s" must be a positive number of seconds.', $key));
        }

        return (float) $value;
    }
}
