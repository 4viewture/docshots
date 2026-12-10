<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Command;

use FourViewture\Docshots\Configuration\DocshotsSettings;
use FourViewture\Docshots\Configuration\SettingsResolver;
use FourViewture\Docshots\Init\ProjectFiles;
use FourViewture\Docshots\Init\RootPageProvisioner;
use FourViewture\Docshots\Materialize\BackendUserProvisioner;
use FourViewture\Docshots\Materialize\UrlBuilder;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\Bootstrap;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Http\Uri;

/**
 * Wires EXT:docshots and playwright-docshots (npx docshots) together.
 * Run "npx docshots init" first, it creates docshots.config.ts and the steps entry point.
 */
final class InitCommand extends Command
{
    public function __construct(
        private readonly SettingsResolver $settingsResolver,
        private readonly ExtensionConfiguration $extensionConfiguration,
        private readonly RootPageProvisioner $rootPage,
        private readonly BackendUserProvisioner $backendUsers,
        private readonly UrlBuilder $urls,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(<<<'TXT'
            Sets up everything the content element docshots need – idempotent, safe to run again:

              1. docshot root page   uses --pid / the configured PID, or creates a hidden "Docshots" page
              2. backend user        creates the runner's user (password from DOCSHOTS_BE_PASSWORD, .env or generated)
              3. extension config    pid, backendUser, labelLanguage, imageTemplate (and siteBaseUrl if needed)
              4. .env / .gitignore   DOCSHOTS_BE_PASSWORD in .env; .env, lock file and .docshots/ ignored
              5. composer scripts    <prefix>:sync, :materialize, :rst, :shots and <prefix> for all TYPO3 steps
              6. playwright bridge   typo3.steps.ts next to the steps entry point of docshots.config.ts,
                                     typo3.ts + typo3.setup.ts (prepare step: logs in all TYPO3 backends once,
                                     registered as globalSetup) and backends.ts (yours) one folder up,
                                     sources.rst extended to the RST output if needed

            Run "npx docshots init" before, it creates docshots.config.ts and the steps entry point.
            Existing files and scripts are only replaced with --force.
            TXT);
        $this->addOption('parent', null, InputOption::VALUE_REQUIRED, 'Parent page of a new docshot root page (default: root page of the first site)');
        $this->addOption('page-title', null, InputOption::VALUE_REQUIRED, 'Title of a new docshot root page', 'Docshots');
        $this->addOption('script-prefix', null, InputOption::VALUE_REQUIRED, 'Prefix of the composer scripts (default: prefix of existing docshots scripts, else "docshots")');
        $this->addOption('docshots-config', null, InputOption::VALUE_REQUIRED, 'Config of playwright-docshots', 'docshots.config.ts');
        $this->addOption('viewport', null, InputOption::VALUE_REQUIRED, 'Viewport of the figures and docshot blocks (name from docshots.config.ts)', 'desktop');
        $this->addOption('scheme', null, InputOption::VALUE_REQUIRED, 'Color scheme of the figures and docshot blocks', 'light');
        $this->addOption('skip-page', null, InputOption::VALUE_NONE, 'Do not create a docshot root page');
        $this->addOption('skip-user', null, InputOption::VALUE_NONE, 'Do not create the backend user');
        $this->addOption('skip-composer', null, InputOption::VALUE_NONE, 'Do not add composer scripts');
        $this->addOption('skip-playwright', null, InputOption::VALUE_NONE, 'Do not touch docshots.config.ts and the step files');
        $this->addOption('force', 'f', InputOption::VALUE_NONE, 'Replace existing composer scripts and the generated bridge files (backends.ts is never replaced)');
        SettingsResolver::addOptions($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        Bootstrap::initializeBackendAuthentication();
        $settings = $this->settingsResolver->resolve($input);
        $files = new ProjectFiles(Environment::getProjectPath());
        $force = (bool)$input->getOption('force');
        $viewport = (string)$input->getOption('viewport');
        $scheme = (string)$input->getOption('scheme');
        $language = in_array($settings->labelLanguage, ['de', 'en'], true) ? $settings->labelLanguage : 'en';
        $extConf = [];
        $problems = [];

        // 1. docshot root page
        $pid = $settings->pid;
        if (!$input->getOption('skip-page')) {
            $io->section('Docshot root page');
            $parent = $input->getOption('parent') !== null ? (int)$input->getOption('parent') : null;
            $page = $this->rootPage->ensure($settings->pid, $parent, (string)$input->getOption('page-title'));
            $pid = $page['uid'];
            $io->writeln(match ($page['state']) {
                'configured' => sprintf('  = page %d (configured)', $pid),
                'found' => sprintf('  = page %d (created by an earlier init)', $pid),
                'created' => sprintf('  + page %d "%s" below page %d', $pid, $input->getOption('page-title'), $page['parent']),
            });
            $extConf['pid'] = (string)$pid;
        }

        // site base URL: only needed if the site router produces no host
        $baseUrl = $settings->siteBaseUrl;
        if ($pid > 0) {
            try {
                $host = (new Uri($this->urls->pageUrl($pid, $settings)))->getHost();
            } catch (\Throwable) {
                $host = '';
            }
            if ($host === '' && $baseUrl === '' && (string)getenv('DDEV_PRIMARY_URL') !== '') {
                $baseUrl = rtrim((string)getenv('DDEV_PRIMARY_URL'), '/');
                $extConf['siteBaseUrl'] = $baseUrl;
            } elseif ($host === '' && $baseUrl === '') {
                $problems[] = 'The site of the docshot page has no host – set --base-url (e.g. https://my-project.ddev.site).';
            }
            if ($input->getOption('base-url') !== null) {
                $extConf['siteBaseUrl'] = $baseUrl;
            }
        }

        // 2. backend user + password in .env
        $password = $settings->backendPassword !== '' ? $settings->backendPassword : ($files->envValue('DOCSHOTS_BE_PASSWORD') ?? '');
        if (!$input->getOption('skip-user')) {
            $io->section('Backend user');
            if ($this->backendUsers->isForeignUser($settings->backendUser)) {
                $io->writeln(sprintf('  = "%s" exists and was not created by docshots – left untouched', $settings->backendUser));
                if ($password === '') {
                    $problems[] = sprintf('Put the password of "%s" into .env: DOCSHOTS_BE_PASSWORD=…', $settings->backendUser);
                }
            } else {
                $generated = $password === '';
                if ($generated) {
                    $password = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
                }
                $state = $this->backendUsers->ensure($settings->backendUser, $password, true, $settings->labelLanguage, true);
                $io->writeln(sprintf('  %s "%s" (admin)%s', ['created' => '+', 'updated' => '~', 'unchanged' => '='][$state],$settings->backendUser, $generated ? ', new password generated' : ''));
            }
        }
        if ($password !== '' && $files->envValue('DOCSHOTS_BE_PASSWORD') !== $password) {
            $files->setEnvValue('DOCSHOTS_BE_PASSWORD', $password);
            $io->writeln('  + DOCSHOTS_BE_PASSWORD in .env');
        }
        $extConf['backendUser'] = $settings->backendUser;
        $extConf['labelLanguage'] = $settings->labelLanguage;

        // 6. playwright-docshots (before the ext conf, it decides the image template)
        if (!$input->getOption('skip-playwright')) {
            $io->section('playwright-docshots');
            $configFile = (string)$input->getOption('docshots-config');
            $config = $files->readDocshotsConfig($configFile);
            if ($config === null) {
                $problems[] = sprintf('%s not found – run "npx docshots init" and then this command again.', $configFile);
            } else {
                $problems = array_merge($problems, $this->wirePlaywright($io, $files, $config, $settings, $language, $viewport, $scheme, $force, $extConf));
            }
        }

        // 3. extension configuration
        $io->section('Extension configuration');
        $current = (array)$this->extensionConfiguration->get('docshots');
        $changes = array_diff_assoc($extConf, array_map('strval', array_intersect_key($current, $extConf)));
        $obsolete = array_intersect_key($current, ['imagePath' => true]);
        if ($changes !== [] || $obsolete !== []) {
            $this->extensionConfiguration->set('docshots', array_diff_key(array_replace($current, $changes), $obsolete));
        }
        foreach (array_keys($obsolete) as $key) {
            $io->writeln(sprintf('  - %s (obsolete)', $key));
        }
        foreach ($extConf as $key => $value) {
            $io->writeln(sprintf('  %s %s = %s', isset($changes[$key]) ? '+' : '=', $key, $value));
        }

        // 4. .gitignore
        $io->section('.gitignore');
        $added = $files->gitignore(['/.env', '/' . $files->relative($settings->lockFile), '.docshots/']);
        $io->writeln($added === [] ? '  = nothing to add' : '  + ' . implode(', ', $added));

        // 5. composer scripts
        if (!$input->getOption('skip-composer')) {
            $io->section('Composer scripts');
            $prefix = (string)($input->getOption('script-prefix') ?? $files->detectScriptPrefix('docshots'));
            $typo3 = '@php vendor/bin/typo3 ';
            $rstOptions = ' --text-language=' . $language;
            if ($viewport !== 'desktop' || $scheme !== 'light') {
                $tags = sprintf('@viewports:%s @schemes:%s', $viewport, $scheme);
                $rstOptions .= sprintf(' --frontend-tags="%1$s" --backend-tags="%1$s"', $tags);
            }
            $scripts = [
                $prefix . ':sync' => $typo3 . 'docshots:sync',
                $prefix . ':materialize' => $typo3 . 'docshots:materialize',
                $prefix . ':rst' => $typo3 . 'docshots:rst' . $rstOptions,
                $prefix . ':shots' => 'npx docshots update',
                $prefix => ['@' . $prefix . ':sync', '@' . $prefix . ':materialize', '@' . $prefix . ':rst'],
            ];
            $marks = ['added' => '+', 'replaced' => '~', 'unchanged' => '=', 'kept' => '!', 'skipped' => '-'];
            foreach ($files->composerScripts($scripts, $force) as [$state, $message]) {
                $io->writeln(sprintf('  %s %s', $marks[$state] ?? ' ', $message));
            }
        }

        if ($problems !== []) {
            $io->warning(implode("\n", $problems));
        }
        $prefix ??= 'docshots';
        $io->success('docshots initialized.');
        $io->writeln([
            'Next steps:',
            sprintf('  1. composer %s           (TYPO3: sync → materialize → rst)', $prefix),
            '  2. npx docshots lint',
            sprintf('  3. npx docshots test --grep "%s"   (one element first), then: composer %s:shots', 'textmedia__default', $prefix),
        ]);
        return $problems === [] ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @param array{file: string, code: string, steps: list<string>, rst: list<string>, output: string} $config
     * @param array<string, string> $extConf
     * @return list<string> problems
     */
    private function wirePlaywright(
        SymfonyStyle $io,
        ProjectFiles $files,
        array $config,
        DocshotsSettings $settings,
        string $language,
        string $viewport,
        string $scheme,
        bool $force,
        array &$extConf,
    ): array {
        $problems = [];
        $io->writeln('  = ' . $files->relative($config['file']));

        $steps = $files->stepsLocation($config);
        if ($steps['entry'] === null) {
            $problems[] = sprintf('No step file in %s calls registerDocshotSteps() – run "npx docshots init".', $files->relative($steps['dir']));
        } else {
            foreach ($files->writeBridge($steps['dir'], $steps['entry'], $settings->lockFile, $force) as [$state, $file]) {
                $hint = $state === 'kept' ? (basename($file) === 'backends.ts' ? ' (yours, never replaced)' : ' (differs, --force replaces it)') : '';
                $io->writeln(sprintf('  %s %s%s', ['created' => '+', 'updated' => '~', 'unchanged' => '=', 'kept' => '!'][$state], $files->relative($file), $hint));
            }
            match ($files->ensureGlobalSetup($config, dirname($steps['dir']) . '/' . ProjectFiles::SETUP_FILE)) {
                'present' => $io->writeln('  = globalSetup (TYPO3 sessions)'),
                'added' => $io->writeln('  + globalSetup (TYPO3 sessions) in ' . $files->relative($config['file'])),
                'failed' => $problems[] = sprintf('Add globalSetup: \'./%s\' to "base" in %s.', $files->relative(dirname($steps['dir']) . '/' . ProjectFiles::SETUP_FILE), $files->relative($config['file'])),
            };
        }

        // re-read: the globalSetup patch above may have changed the file
        $config = $files->readDocshotsConfig($config['file']) ?? $config;
        $rst = $files->ensureRstSource($config, $settings->rstOutput);
        match ($rst) {
            'covered' => $io->writeln(sprintf('  = sources.rst covers %s', $files->relative($settings->rstOutput))),
            'added' => $io->writeln(sprintf('  + sources.rst: %s/*.rst', $files->relative($settings->rstOutput))),
            'failed' => $problems[] = sprintf('Add "%s/*.rst" to sources.rst in %s.', $files->relative($settings->rstOutput), $files->relative($config['file'])),
        };

        match ($files->ensureOverviewViewport($config)) {
            'present' => $io->writeln('  = viewport "overview" (Index.rst)'),
            'added' => $io->writeln('  + viewport "overview" (Index.rst, 640 px) in ' . $files->relative($config['file'])),
            'failed' => $problems[] = sprintf('Add the viewport overview: { width: 1280, height: 800, deviceScaleFactor: 0.5 } to %s.', $files->relative($config['file'])),
        };
        $config = $files->readDocshotsConfig($config['file']) ?? $config;
        foreach ($files->missingNames($config, 'viewports', [$viewport]) as $name) {
            $problems[] = sprintf('Viewport "%s" is not defined in %s – add it or use --viewport.', $name, $files->relative($config['file']));
        }
        foreach ($files->missingNames($config, 'languages', [$language]) as $name) {
            $problems[] = sprintf('Language "%s" is missing in variants.languages of %s – the docshot blocks are written in it.', $name, $files->relative($config['file']));
        }

        $template = $files->imageTemplate($config['output'], $viewport, $scheme);
        if ($template === null) {
            $problems[] = sprintf('"output" (%s) is not below Documentation/ – set imageTemplate in the extension configuration by hand.', $config['output']);
        } else {
            $extConf['imageTemplate'] = $template;
        }
        return $problems;
    }
}
