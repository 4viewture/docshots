<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Command;

use FourViewture\Docshots\Configuration\SettingsResolver;
use FourViewture\Docshots\Discovery\ContentTypeDiscovery;
use FourViewture\Docshots\Discovery\LabelResolver;
use FourViewture\Docshots\Registry\RegistryFile;
use FourViewture\Docshots\Registry\Synchronizer;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TYPO3\CMS\Core\Core\Bootstrap;

final class SyncCommand extends Command
{
    public function __construct(
        private readonly SettingsResolver $settingsResolver,
        private readonly LabelResolver $labels,
        private readonly ContentTypeDiscovery $discovery,
        private readonly Synchronizer $synchronizer,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(<<<'TXT'
            Reads all CTypes (and list_type plugins on TYPO3 13) from the TCA, applies the page TSconfig
            of the docshot PID, generates the variants and merges everything into the registry YAML.
            Manual fields (description, title, skip, strategy, fields, sampleContent, backendTabs, ...)
            are preserved; vanished types/variants are marked "status: obsolete".
            TXT);
        $this->addOption('type', 't', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only sync these type keys (e.g. textmedia, list:news_pi1)');
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show the result, do not write the registry');
        SettingsResolver::addOptions($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        Bootstrap::initializeBackendAuthentication();
        $settings = $this->settingsResolver->resolve($input);
        $this->labels->setLanguage($settings->labelLanguage);

        $io->writeln(sprintf('Registry: <info>%s</info>', $settings->registryFile));
        $registry = RegistryFile::load($settings->registryFile);
        $io->writeln(sprintf('Existing content types: <info>%d</info>', count($registry['contentTypes'])));
        $onlyTypes = $input->getOption('type') ?: null;
        if ($settings->pid <= 0) {
            $io->note('No PID given – page TSconfig (TCEFORM removeItems etc.) is not applied.');
        }

        $progress = $io->createProgressBar();
        $progress->setFormat(' %current% types [%bar%] %elapsed:6s% %memory:6s%  %message%');
        $progress->setMessage('discovering ...');
        $progress->start();
        $result = $this->synchronizer->sync(
            $registry,
            $this->discovery->discover($settings->pid),
            $onlyTypes,
            static function (string $typeKey, string $label, ?int $variantCount) use ($io, $progress): void {
                if ($io->isVerbose()) {
                    $progress->clear();
                    $io->writeln(sprintf(
                        '  %s <info>%s</info> (%s) %s',
                        $variantCount === null ? '<comment>skip</comment>' : '<info>sync</info>',
                        $typeKey,
                        $label,
                        $variantCount === null ? '' : $variantCount . ' variants'
                    ));
                    $progress->display();
                }
                $progress->setMessage($typeKey);
                $progress->advance();
            }
        );
        $progress->setMessage('done');
        $progress->finish();
        $io->newLine(2);

        $io->table(['Type', 'Label', 'Variants', 'Strategy'], $result['summary']);
        foreach (['added' => 'New', 'reactivated' => 'Reactivated', 'obsolete' => 'Obsolete'] as $key => $label) {
            if ($result['report'][$key] !== []) {
                $io->section(sprintf('%s (%d)', $label, count($result['report'][$key])));
                $io->listing(array_slice($result['report'][$key], 0, 50));
            }
        }

        if ($input->getOption('dry-run')) {
            $io->warning('Dry run – registry not written.');
            return Command::SUCCESS;
        }
        RegistryFile::save($settings->registryFile, $result['registry']);
        $io->success(sprintf(
            'Registry written: %s (%d content types, peak memory %d MB)',
            $settings->registryFile,
            count($result['registry']['contentTypes']),
            intdiv(memory_get_peak_usage(true), 1024 * 1024)
        ));
        return Command::SUCCESS;
    }
}
