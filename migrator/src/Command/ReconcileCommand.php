<?php

declare(strict_types=1);

namespace Cmk\Migrator\Command;

use Cmk\Migrator\Factory;
use Cmk\Migrator\Reconciler;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Logger\ConsoleLogger;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'reconcile', description: 'Compare source and target; write var/reconcile-<target>.json and .md')]
final class ReconcileCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('target', 't', InputOption::VALUE_REQUIRED, 'shopify or bigcommerce')
            ->addOption('sample', 's', InputOption::VALUE_REQUIRED, 'products to check field by field', '50')
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'same limit as the migrate run, if any');
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        $log = new ConsoleLogger($out);
        $target = Factory::target((string) $in->getOption('target'), $log);
        $report = (new Reconciler(Factory::source($log), $target, Factory::state()))
            ->run((int) $in->getOption('sample'), $in->getOption('limit') !== null ? (int) $in->getOption('limit') : null);
        @mkdir('var', 0775, true);
        file_put_contents("var/reconcile-{$target->name()}.json", json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        file_put_contents("var/reconcile-{$target->name()}.md", $md = Reconciler::markdown($report));
        $out->writeln($md);
        return $report['ok'] ? Command::SUCCESS : 2;
    }
}
