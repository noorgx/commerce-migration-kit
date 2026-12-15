<?php

declare(strict_types=1);

namespace Cmk\Migrator\Tests\Contract;

use GraphQL\GraphQL;
use GraphQL\Type\Schema;
use GraphQL\Utils\BuildClientSchema;

/** Shopify Admin 2026-07 schema, from Shopify's public introspection (contracts/shopify). */
final class ShopifySchema
{
    private static ?Schema $schema = null;

    public static function get(): Schema
    {
        if (self::$schema === null) {
            $json = json_decode((string) file_get_contents(__DIR__ . '/../../../contracts/shopify/admin-2026-07.json'), true, 512, JSON_THROW_ON_ERROR);
            self::$schema = BuildClientSchema::build($json['data']);
        }
        return self::$schema;
    }

    /**
     * Validates the document and coerces the variables against the schema. Execution uses
     * the default resolver (nulls), so only contract errors are reported.
     * @param array<string, mixed> $variables
     * @return list<string>
     */
    public static function errors(string $query, array $variables): array
    {
        $result = GraphQL::executeQuery(self::get(), $query, null, null, $variables);
        $errors = [];
        foreach ($result->errors as $e) {
            $msg = $e->getMessage();
            // Non-null fields resolved to null by the default resolver are not contract errors.
            if (str_contains($msg, 'Cannot return null for non-nullable field')) {
                continue;
            }
            $errors[] = $msg;
        }
        return $errors;
    }
}
