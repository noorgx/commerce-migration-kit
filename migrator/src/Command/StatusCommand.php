<?php

declare(strict_types=1);

namespace Cmk\Migrator\Command;

use Cmk\Migrator\Factory;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'migrate:status', description: 'Migrated counts and failures from the local state')]
final class StatusCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('target', 't', InputOption::VALUE_REQUIRED, 'shopify or bigcommerce');
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        $io = new SymfonyStyle($in, $out);
        $state = Factory::state();
        $t = (string) $in->getOption('target');
        $io->table(['entity', 'migrated'], array_map(null, array_keys($state->counts($t)), array_values($state->counts($t))));
        $f = $state->failures($t);
        $io->section(count($f) . ' failures');
        $io->table(['entity', 'source id', 'attempts', 'error'], array_map(static fn (array $r): array => [$r['entity'], $r['source_id'], $r['attempts'], mb_substr($r['error'], 0, 120)], $f));
        return Command::SUCCESS;
    }
}
