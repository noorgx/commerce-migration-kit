<?php

declare(strict_types=1);

namespace Cmk\Migrator;

use Cmk\Migrator\Http\HttpClient;
use Cmk\Migrator\Http\RetryPolicy;
use Cmk\Migrator\Source\MagentoSource;
use Cmk\Migrator\State\StateStore;
use Cmk\Migrator\Target\BigCommerceTarget;
use Cmk\Migrator\Target\ShopifyTarget;
use Cmk\Migrator\Target\Target;
use Psr\Log\LoggerInterface;

/** Builds source and targets from environment variables. Secrets never come from arguments. */
final class Factory
{
    public static function env(string $key, ?string $default = null): string
    {
        $v = getenv($key);
        if ($v === false || $v === '') {
            if ($default === null) {
                throw new \RuntimeException("missing environment variable {$key}");
            }
            return $default;
        }
        return $v;
    }

    public static function source(LoggerInterface $log): MagentoSource
    {
        $base = rtrim(self::env('MAGENTO_URL', 'http://localhost:8082'), '/');
        $token = getenv('MAGENTO_TOKEN') ?: self::magentoAdminToken($base);
        $http = new HttpClient($base . '/rest/V1', ['Authorization' => 'Bearer ' . $token], new RetryPolicy(), $log);
        return new MagentoSource($http, self::env('MAGENTO_MEDIA_URL', $base . '/media'), self::env('MAGENTO_URL_SUFFIX', '.html'));
    }

    public static function target(string $name, LoggerInterface $log): Target
    {
        return match ($name) {
            'shopify' => new ShopifyTarget(new HttpClient(self::env('SHOPIFY_URL'), ['X-Shopify-Access-Token' => self::env('SHOPIFY_TOKEN')], new RetryPolicy(), $log)),
            'bigcommerce' => new BigCommerceTarget(new HttpClient(self::env('BIGCOMMERCE_URL'), ['X-Auth-Token' => self::env('BIGCOMMERCE_TOKEN')], new RetryPolicy(), $log)),
            default => throw new \InvalidArgumentException("unknown target {$name}: use shopify or bigcommerce"),
        };
    }

    public static function state(): StateStore
    {
        return new StateStore(self::env('MIGRATOR_STATE', getcwd() . '/var/state.sqlite'));
    }

    private static function magentoAdminToken(string $base): string
    {
        $http = new HttpClient($base . '/rest/V1', []);
        $r = $http->send('POST', 'integration/admin/token', ['username' => self::env('MAGENTO_ADMIN_USER'), 'password' => self::env('MAGENTO_ADMIN_PASSWORD')]);
        if ($r['status'] !== 200 || !is_string($r['body'])) {
            throw new \RuntimeException('Magento login failed: ' . json_encode($r['body']));
        }
        return $r['body'];
    }
}
