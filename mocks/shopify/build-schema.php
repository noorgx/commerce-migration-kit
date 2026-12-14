<?php

declare(strict_types=1);

// Introspection JSON -> SDL -> cached AST (a PHP array file OPcache keeps in memory), so each
// request builds the 3,552-type schema lazily in milliseconds.
require __DIR__ . '/../vendor/autoload.php';

use GraphQL\Language\Parser;
use GraphQL\Utils\AST;
use GraphQL\Utils\BuildClientSchema;
use GraphQL\Utils\SchemaPrinter;

$json = json_decode((string) file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$sdl = SchemaPrinter::doPrint(BuildClientSchema::build($json['data']));
$ast = Parser::parse($sdl, ['noLocation' => true]);
file_put_contents($argv[2], "<?php\nreturn " . var_export(AST::toArray($ast), true) . ";\n");
echo 'wrote ' . $argv[2] . ' (' . round(filesize($argv[2]) / 1e6, 1) . " MB)\n";
