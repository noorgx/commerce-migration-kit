<?php

declare(strict_types=1);

namespace Cmk\Migrator\Command;

use Cmk\Migrator\Factory;
use Cmk\Migrator\Migrator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Logger\ConsoleLogger;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'migrate', description: 'Copy products, customers, orders and SEO redirects from Magento to a target store')]
final class MigrateCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('target', 't', InputOption::VALUE_REQUIRED, 'shopify or bigcommerce')
            ->addOption('entities', 'e', InputOption::VALUE_REQUIRED, 'comma list', implode(',', Migrator::ENTITIES))
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'only the first N of each entity (pilot run)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'read and map everything, write nothing')
            ->addOption('only-failed', null, InputOption::VALUE_NONE, 'retry the records in the failures table')
            ->addOption('force', null, InputOption::VALUE_NONE, 'rewrite records even when unchanged since the last run');
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        $io = new SymfonyStyle($in, $out);
        $log = new ConsoleLogger($out);
        $target = Factory::target((string) $in->getOption('target'), $log);
        $state = Factory::state();
        $only = null;
        if ($in->getOption('only-failed')) {
            $only = array_map(static fn (array $f): string => "{$f['entity']}:{$f['source_id']}", $state->failures($target->name()));
            $io->note(count($only) . ' failed records to retry');
        }
        $entities = array_values(array_intersect(Migrator::ENTITIES, explode(',', (string) $in->getOption('entities'))));
        $limit = $in->getOption('limit') !== null ? (int) $in->getOption('limit') : null;
        $stats = (new Migrator(Factory::source($log), $target, $state, $log))->run($entities, (bool) $in->getOption('dry-run'), $limit, $only, (bool) $in->getOption('force'));
        $io->table(['entity', 'seen', 'written', 'unchanged', 'failed', 'seconds'],
            array_map(static fn (string $e, array $s): array => [$e, $s['seen'], $s['created_or_updated'], $s['unchanged'], $s['failed'], $s['seconds'] ?? 0], array_keys($stats), $stats));
        $failed = array_sum(array_column($stats, 'failed'));
        $failed > 0 ? $io->warning("{$failed} records failed: see `migrate:status`, fix, then `migrate --only-failed`") : $io->success('done');
        return $failed > 0 ? 2 : Command::SUCCESS;
    }
}
