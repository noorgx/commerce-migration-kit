<?php

declare(strict_types=1);

namespace Cmk\Migrator\Tests\Contract;

use League\OpenAPIValidation\PSR7\Exception\NoPath;
use League\OpenAPIValidation\PSR7\RequestValidator;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Yaml\Yaml;

/** BigCommerce's published OpenAPI files (contracts/bigcommerce): find the spec for a request and validate it. */
final class BigCommerceSpecs
{
    public const BASE = 'https://api.bigcommerce.com/stores/abc123/';

    /** @var list<RequestValidator>|null */
    private static ?array $validators = null;

    /** @return list<RequestValidator> */
    private static function validators(): array
    {
        if (self::$validators === null) {
            self::$validators = [];
            foreach (glob(__DIR__ . '/../../../contracts/bigcommerce/*.yaml') ?: [] as $file) {
                $spec = self::withoutVerbRequired(Yaml::parseFile($file));
                self::$validators[] = (new ValidatorBuilder())->fromJson((string) json_encode($spec))->getRequestValidator();
            }
        }
        return self::$validators;
    }

    /**
     * Spec quirks (both seen in products.v3.yaml). First: BigCommerce marks per-method requirement as `required: [post]` inside property
     * schemas (e.g. on `name`). In JSON Schema that keyword means "required properties", so strict
     * validators reject every valid value. Lists made only of HTTP verbs are dropped; real
     * `required` lists (property names) stay.
     */
    private static function withoutVerbRequired(mixed $node): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        // A property can itself be named "required" (then the value is a schema object, not a list).
        $req = $node['required'] ?? null;
        if (is_array($req) && $req !== [] && array_is_list($req) && array_filter($req, 'is_string') === $req
            && array_diff($req, ['get', 'post', 'put', 'patch', 'delete']) === []) {
            unset($node['required']);
        }
        // Second quirk: `maximum`/`minimum` on array schemas (categories: 1000 / 0) where
        // `maxItems`/`minItems` are meant.
        if (($node['type'] ?? null) === 'array') {
            foreach (['maximum' => 'maxItems', 'minimum' => 'minItems'] as $wrong => $right) {
                if (isset($node[$wrong])) {
                    $node[$right] = $node[$wrong];
                    unset($node[$wrong]);
                }
            }
        }
        foreach ($node as $k => $v) {
            $node[$k] = self::withoutVerbRequired($v);
        }
        return $node;
    }

    /** @return string|null error, or null when the request matches its spec */
    public static function validate(RequestInterface $request): ?string
    {
        foreach (self::validators() as $v) {
            try {
                $v->validate($request);
                return null;
            } catch (NoPath) {
                continue; // not this spec's path
            } catch (\Throwable $e) {
                $msg = $e->getMessage();
                for ($p = $e->getPrevious(); $p !== null; $p = $p->getPrevious()) {
                    $crumb = method_exists($p, 'dataBreadCrumb') && $p->dataBreadCrumb() ? implode('.', $p->dataBreadCrumb()->buildChain()) : '';
                    $msg .= ' | ' . ($crumb !== '' ? "at {$crumb}: " : '') . $p->getMessage();
                }
                return $msg;
            }
        }
        return 'no published spec covers ' . $request->getMethod() . ' ' . $request->getUri()->getPath();
    }
}
