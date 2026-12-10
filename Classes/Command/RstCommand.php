<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Command;

use FourViewture\Docshots\Configuration\SettingsResolver;
use FourViewture\Docshots\Registry\RegistryFile;
use FourViewture\Docshots\Rst\FeatureRenderer;
use FourViewture\Docshots\Rst\ImagePruner;
use FourViewture\Docshots\Rst\RstRenderer;
use FourViewture\Docshots\Rst\ScenarioBuilder;
use FourViewture\Docshots\Variant\VariantKey;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TYPO3\CMS\Core\Core\Environment;

final class RstCommand extends Command
{
    public function __construct(private readonly SettingsResolver $settingsResolver)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(<<<'TXT'
            Renders one RST file per content type plus Index.rst. Every variant section contains the
            frontend and backend figures and "..  docshot:" blocks for playwright-docshots (npx docshots test).
            The blocks need the TYPO3 bridge steps – see "typo3 docshots:init".
            The files are rewritten completely – manual texts belong in the registry YAML.
            TXT);
        $this->addOption('type', 't', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only these type keys');
        $this->addOption('text-language', null, InputOption::VALUE_REQUIRED, 'Language of the RST texts and the docshot steps (de, en)', 'de');
        $this->addOption('features', null, InputOption::VALUE_REQUIRED, 'Additionally write .feature files into this folder');
        $this->addOption('frontend-tags', null, InputOption::VALUE_REQUIRED, 'Tags of the frontend docshot blocks (viewport/scheme names from docshots.config.ts)', '@viewports:desktop @schemes:light');
        $this->addOption('backend-tags', null, InputOption::VALUE_REQUIRED, 'Tags of the backend docshot blocks', '@viewports:desktop @schemes:light');
        $this->addOption('overview-viewport', null, InputOption::VALUE_REQUIRED, 'Viewport of the overview images in Index.rst (one viewport: all images get the same size; "typo3 docshots:init" adds "overview", 640 px wide)', 'overview');
        $this->addOption('index-title', null, InputOption::VALUE_REQUIRED, 'Title of Index.rst', '');
        $this->addOption('keep-stale', null, InputOption::VALUE_NONE, 'Keep generated RST files of content types that are obsolete or skipped (default: delete them)');
        $this->addOption('prune-images', null, InputOption::VALUE_NONE, 'Delete screenshot folders no docshot block of the documentation produces any more (removed variants, skipped types …)');
        $this->addOption('documentation-dir', null, InputOption::VALUE_REQUIRED, 'Documentation root – the image template is relative to it, all its .rst/.feature files count for --prune-images', 'Documentation');
        $this->addOption('index-layout', null, InputOption::VALUE_REQUIRED, 'Overview in Index.rst: cards (card-grid of the TYPO3 docs theme) or table', 'cards');
        SettingsResolver::addOptions($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $settings = $this->settingsResolver->resolve($input);
        $layout = (string)$input->getOption('index-layout');
        if (!in_array($layout, RstRenderer::INDEX_LAYOUTS, true)) {
            $io->error(sprintf('Unknown --index-layout "%s" (%s)', $layout, implode(', ', RstRenderer::INDEX_LAYOUTS)));
            return Command::FAILURE;
        }
        if (!is_file($settings->registryFile)) {
            $io->error('Registry not found: ' . $settings->registryFile . ' – run docshots:sync first.');
            return Command::FAILURE;
        }
        $registry = RegistryFile::load($settings->registryFile);
        $language = (string)$input->getOption('text-language');
        $tags = static fn (string $option): array => preg_split('/\s+/', trim((string)$input->getOption($option)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $overviewViewport = (string)$input->getOption('overview-viewport');
        $scenarios = new ScenarioBuilder($language, $tags('frontend-tags'), $tags('backend-tags'), ['@viewports:' . $overviewViewport, '@schemes:light']);
        $rst = new RstRenderer($scenarios, $language, $settings->imageTemplate, RstRenderer::withViewport($settings->imageTemplate, $overviewViewport));
        $features = new FeatureRenderer($scenarios, $rst, $language === 'de' ? 'Standard' : 'Default');
        $onlyTypes = $input->getOption('type') ?: null;
        $featureDir = $input->getOption('features');
        if (is_string($featureDir) && $featureDir !== '' && !str_starts_with($featureDir, '/')) {
            $featureDir = rtrim(Environment::getProjectPath(), '/') . '/' . $featureDir;
        }

        $this->ensureDir($settings->rstOutput);
        $rendered = [];
        $written = 0;
        $expectedFiles = ['Index.rst' => true];
        foreach ($registry['contentTypes'] as $typeKey => $type) {
            $typeKey = (string)$typeKey;
            if (($type['status'] ?? 'active') === 'obsolete' || ($type['skip'] ?? false) === true) {
                continue;
            }
            $rendered[$typeKey] = $type;
            $fileName = VariantKey::typeSlug($typeKey) . '.rst';
            $expectedFiles[$fileName] = true;
            if ($onlyTypes !== null && !in_array($typeKey, $onlyTypes, true)) {
                continue;
            }
            file_put_contents($settings->rstOutput . '/' . $fileName, $rst->renderType($typeKey, $type, $registry['defaults']));
            $written++;
            if (is_string($featureDir) && $featureDir !== '') {
                $this->ensureDir($featureDir);
                file_put_contents($featureDir . '/' . VariantKey::typeSlug($typeKey) . '.feature', $features->renderType($typeKey, $type, $registry['defaults']));
            }
        }
        file_put_contents(
            $settings->rstOutput . '/Index.rst',
            $rst->renderIndex($rendered, (string)$input->getOption('index-title'), $registry['defaults'], $layout)
        );

        $stale = [];
        foreach (glob($settings->rstOutput . '/*.rst') ?: [] as $file) {
            if (!isset($expectedFiles[basename($file)]) && str_contains((string)file_get_contents($file, false, null, 0, 300), 'docshots:rst')) {
                $stale[] = basename($file);
            }
        }
        if ($stale !== [] && $input->getOption('keep-stale')) {
            $io->note('Generated RST files without active content type (kept): ' . implode(', ', $stale));
        } elseif ($stale !== []) {
            // their docshot blocks would still run and fail – the elements are no longer materialized
            foreach ($stale as $file) {
                unlink($settings->rstOutput . '/' . $file);
            }
            $io->note('Deleted generated RST files without active content type: ' . implode(', ', $stale));
        }

        $this->pruneImages($io, $settings->imageTemplate, (string)$input->getOption('documentation-dir'), (bool)$input->getOption('prune-images'));

        $io->success(sprintf('%d RST files written to %s', $written + 1, $settings->rstOutput));
        return Command::SUCCESS;
    }

    private function pruneImages(SymfonyStyle $io, string $imageTemplate, string $documentationDir, bool $delete): void
    {
        if (!str_contains($imageTemplate, '{id}')) {
            return;
        }
        if (!str_starts_with($documentationDir, '/')) {
            $documentationDir = rtrim(Environment::getProjectPath(), '/') . '/' . $documentationDir;
        }
        // "/Images/Screenshots/{id}/desktop-light-{lang}.png" → <documentation>/Images/Screenshots
        $screenshotDir = rtrim($documentationDir, '/') . '/' . trim(dirname(substr($imageTemplate, 0, (int)strpos($imageTemplate, '{id}')) . 'x'), '/');
        $pruner = new ImagePruner();
        $obsolete = $pruner->obsolete($documentationDir, $screenshotDir);
        if ($obsolete === []) {
            return;
        }
        $names = array_map('basename', $obsolete);
        if (!$delete) {
            $io->note(sprintf('%d screenshot folders without docshot block in %s – --prune-images deletes them.', count($obsolete), $screenshotDir));
            return;
        }
        foreach ($obsolete as $dir) {
            $pruner->remove($dir);
        }
        $io->note(sprintf('Deleted %d obsolete screenshot folders: %s', count($obsolete), implode(', ', $names)));
    }

    private function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create ' . $dir, 1760620701);
        }
    }
}
