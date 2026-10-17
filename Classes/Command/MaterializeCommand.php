<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Command;

use FourViewture\Docshots\Configuration\SettingsResolver;
use FourViewture\Docshots\Materialize\BackendUserProvisioner;
use FourViewture\Docshots\Materialize\Materializer;
use FourViewture\Docshots\Registry\RegistryFile;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TYPO3\CMS\Core\Core\Bootstrap;

final class MaterializeCommand extends Command
{
    public function __construct(
        private readonly SettingsResolver $settingsResolver,
        private readonly Materializer $materializer,
        private readonly BackendUserProvisioner $backendUsers,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(<<<'TXT'
            Creates one page per content type below the docshot PID and one content element per variant.
            Unchanged elements are skipped (content hash), obsolete ones are hidden. Afterwards the lock file
            with uids, frontend URLs, selectors and backend URLs is written for the docshot runner.
            TXT);
        $this->addOption('type', 't', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only these type keys');
        $this->addOption('force', 'f', InputOption::VALUE_NONE, 'Rewrite all elements even if unchanged');
        $this->addOption('recreate', null, InputOption::VALUE_NONE, 'Delete and recreate the elements (needed after sample file changes)');
        $this->addOption('create-backend-user', null, InputOption::VALUE_NONE, 'Create the backend user if it does not exist');
        $this->addOption('reset-password', null, InputOption::VALUE_NONE, 'Set the password of an existing backend user');
        $this->addOption('backend-user-admin', null, InputOption::VALUE_NEGATABLE, 'Create the backend user as admin', true);
        $this->addOption('write-password', null, InputOption::VALUE_NONE, 'Store the password in the lock file (default: only the env variable name)');
        SettingsResolver::addOptions($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        Bootstrap::initializeBackendAuthentication();
        $settings = $this->settingsResolver->resolve($input);

        if ($input->getOption('create-backend-user') || $input->getOption('reset-password')) {
            $state = $this->backendUsers->ensure(
                $settings->backendUser,
                $settings->backendPassword,
                (bool)$input->getOption('backend-user-admin'),
                $settings->labelLanguage,
                (bool)$input->getOption('reset-password')
            );
            $io->writeln(sprintf('Backend user "%s": %s', $settings->backendUser, $state));
        }

        if (!is_file($settings->registryFile)) {
            $io->error('Registry not found: ' . $settings->registryFile . ' – run docshots:sync first.');
            return Command::FAILURE;
        }
        $io->writeln(sprintf('Registry: <info>%s</info>', $settings->registryFile));
        $registry = RegistryFile::load($settings->registryFile);
        $existingLock = is_file($settings->lockFile) ? (array)json_decode((string)file_get_contents($settings->lockFile), true) : [];
        $onlyTypes = $input->getOption('type') ?: null;

        $total = 0;
        foreach ($registry['contentTypes'] as $typeKey => $type) {
            if ($onlyTypes === null || in_array((string)$typeKey, $onlyTypes, true)) {
                $total += count($type['variants'] ?? []);
            }
        }
        $io->writeln(sprintf('Docshot PID: <info>%d</info>, content types: <info>%d</info>, variants: <info>%d</info>', $settings->pid, count($registry['contentTypes']), $total));

        $progress = $io->createProgressBar($total);
        $progress->setFormat(' %current%/%max% [%bar%] %percent:3s%% %elapsed:6s%/%estimated:-6s% %memory:6s%  %message%');
        $progress->setMessage('starting ...');
        $progress->start();
        $result = $this->materializer->materialize(
            $registry,
            $settings,
            $existingLock,
            $onlyTypes,
            (bool)$input->getOption('force'),
            (bool)$input->getOption('recreate'),
            (bool)$input->getOption('write-password'),
            static function (string $typeKey) use ($io, $progress): void {
                $progress->setMessage($typeKey);
                if ($io->isVerbose()) {
                    $progress->clear();
                    $io->writeln('  <info>' . $typeKey . '</info>');
                    $progress->display();
                }
            },
            static function (string $typeKey, string $variantKey, string $action) use ($io, $progress): void {
                if ($action === Materializer::ACTION_FAILED || $io->isVeryVerbose()) {
                    $progress->clear();
                    $io->writeln(sprintf(
                        '    %s %s',
                        $action === Materializer::ACTION_FAILED ? '<error>failed</error>' : '<comment>' . $action . '</comment>',
                        $variantKey
                    ));
                    $progress->display();
                }
                $progress->setMessage($typeKey . ' / ' . $variantKey);
                $progress->advance();
            },
        );
        // Variants of obsolete or skipped types are not visited, so fill the bar up
        $progress->setMessage('done');
        $progress->finish();
        $io->newLine(2);

        $dir = dirname($settings->lockFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($settings->lockFile, json_encode($result['lock'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

        $io->table(['Created', 'Updated', 'Unchanged', 'Hidden', 'Failed'], [array_values($result['stats'])]);
        $summary = sprintf(
            '%d elements in lock file %s (peak memory %d MB)',
            count($result['lock']['elements']),
            $settings->lockFile,
            intdiv(memory_get_peak_usage(true), 1024 * 1024)
        );
        if ($result['errors'] !== []) {
            $io->section(sprintf('Failed variants (%d)', count($result['errors'])));
            $io->definitionList(...array_map(
                static fn (string $key, string $message): array => [$key => $message],
                array_keys($result['errors']),
                $result['errors']
            ));
            $io->warning($summary . "\nFix the causes above or set \"skip: true\" on these variants in the registry.");
            return Command::FAILURE;
        }
        $io->success($summary);
        return Command::SUCCESS;
    }
}
