<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Tests\Unit;

use FourViewture\Docshots\Init\ProjectFiles;
use PHPUnit\Framework\TestCase;

final class ProjectFilesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/docshots-init-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/tests/docshots/steps', 0777, true);
        file_put_contents($this->root . '/docshots.config.ts', <<<'TS'
            import { defineDocshotConfig } from '@fucodo/playwright-docshots';
            export default defineDocshotConfig({
              language: 'de',
              sources: {
                rst: ['Documentation/Manual/**/*.rst'],
              },
              steps: ['tests/docshots/steps/**/*.ts'],
              variants: {
                viewports: {
                  desktop: { width: 1280, height: 800 },
                  mobile: 'iPhone 13',
                },
                languages: { de: {} },
              },
            });
            TS);
        file_put_contents($this->root . '/tests/docshots/steps/index.ts', "export const { Given } = registerDocshotSteps(test, {});\n");
        file_put_contents($this->root . '/composer.json', "{\n\t\"name\": \"a/b\",\n\t\"extra\": {},\n\t\"scripts\": {\n\t\t\"x:sync\": \"@php vendor/bin/typo3 docshots:sync --pid 1\"\n\t}\n}\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testDocshotsConfigIsReadAndRstSourceAdded(): void
    {
        $files = new ProjectFiles($this->root);
        $config = $files->readDocshotsConfig('docshots.config.ts');
        self::assertSame(['tests/docshots/steps/**/*.ts'], $config['steps']);
        self::assertSame(ProjectFiles::NPM_DEFAULT_OUTPUT, $config['output']);
        self::assertSame([], $files->missingNames($config, 'viewports', ['desktop']));
        self::assertSame(['wide'], $files->missingNames($config, 'viewports', ['wide']));
        self::assertSame(['en'], $files->missingNames($config, 'languages', ['de', 'en']));

        self::assertSame('added', $files->ensureRstSource($config, $this->root . '/Documentation/ContentElements'));
        self::assertStringContainsString("rst: ['Documentation/ContentElements/*.rst', 'Documentation/Manual/**/*.rst']", (string)file_get_contents($this->root . '/docshots.config.ts'));
        $config = $files->readDocshotsConfig('docshots.config.ts');
        self::assertSame('covered', $files->ensureRstSource($config, $this->root . '/Documentation/ContentElements'));
        self::assertSame('covered', $files->ensureRstSource($config, $this->root . '/Documentation/Manual/Ctypes'));
    }

    public function testBridgeImportsTheStepsEntryPoint(): void
    {
        $files = new ProjectFiles($this->root);
        $steps = $files->stepsLocation($files->readDocshotsConfig('docshots.config.ts'));
        self::assertSame($this->root . '/tests/docshots/steps', $steps['dir']);
        self::assertSame($this->root . '/tests/docshots/steps/index.ts', $steps['entry']);

        $lock = $this->root . '/Build/Docshots/docshots.lock.json';
        $written = $files->writeBridge($steps['dir'], $steps['entry'], $lock, false);
        self::assertSame([
            ['created', $this->root . '/tests/docshots/typo3.ts'],
            ['created', $this->root . '/tests/docshots/typo3.setup.ts'],
            ['created', $this->root . '/tests/docshots/backends.ts'],
            ['created', $this->root . '/tests/docshots/steps/typo3.steps.ts'],
        ], $written);
        $stepsCode = (string)file_get_contents($this->root . '/tests/docshots/steps/typo3.steps.ts');
        self::assertStringContainsString("import { Given } from './index';", $stepsCode);
        self::assertStringContainsString("import { backends } from '../backends';", $stepsCode);
        self::assertStringContainsString("} from '../typo3';", $stepsCode);
        self::assertStringContainsString("?? 'Build/Docshots/docshots.lock.json'", (string)file_get_contents($this->root . '/tests/docshots/typo3.ts'));
        foreach ($written as [, $file]) {
            self::assertStringNotContainsString('__DOCSHOTS_', (string)file_get_contents($file));
        }
        self::assertSame(['unchanged', 'unchanged', 'unchanged', 'unchanged'], array_column($files->writeBridge($steps['dir'], $steps['entry'], $lock, false), 0));

        // backends.ts belongs to the project – not even --force replaces it
        file_put_contents($this->root . '/tests/docshots/backends.ts', 'mine');
        file_put_contents($this->root . '/tests/docshots/typo3.ts', 'old');
        self::assertSame(['updated', 'unchanged', 'kept', 'unchanged'], array_column($files->writeBridge($steps['dir'], $steps['entry'], $lock, true), 0));
        self::assertSame('mine', file_get_contents($this->root . '/tests/docshots/backends.ts'));

        // the bridge itself is never taken as entry point
        self::assertSame($this->root . '/tests/docshots/steps/index.ts', $files->stepsLocation($files->readDocshotsConfig('docshots.config.ts'))['entry']);
    }

    public function testGlobalSetupIsAddedToBase(): void
    {
        $files = new ProjectFiles($this->root);
        $setup = $this->root . '/tests/docshots/typo3.setup.ts';
        $config = $files->readDocshotsConfig('docshots.config.ts');
        self::assertSame('added', $files->ensureGlobalSetup($config, $setup));
        self::assertStringContainsString("defineDocshotConfig({\n  base: {\n    globalSetup: './tests/docshots/typo3.setup.ts',", (string)file_get_contents($this->root . '/docshots.config.ts'));
        self::assertSame('present', $files->ensureGlobalSetup($files->readDocshotsConfig('docshots.config.ts'), $setup));

        file_put_contents($this->root . '/docshots.config.ts', "export default defineDocshotConfig({\n  base: baseConfig,\n  steps: [],\n});\n");
        self::assertSame('added', $files->ensureGlobalSetup($files->readDocshotsConfig('docshots.config.ts'), $setup));
        self::assertStringContainsString("  base: {\n    ...baseConfig,\n    globalSetup: './tests/docshots/typo3.setup.ts',", (string)file_get_contents($this->root . '/docshots.config.ts'));

        file_put_contents($this->root . '/docshots.config.ts', "export default defineDocshotConfig({\n  base: {\n    ...baseConfig,\n  },\n});\n");
        self::assertSame('added', $files->ensureGlobalSetup($files->readDocshotsConfig('docshots.config.ts'), $setup));
        self::assertStringContainsString("  base: {\n    ...baseConfig,\n    globalSetup: './tests/docshots/typo3.setup.ts',", (string)file_get_contents($this->root . '/docshots.config.ts'));
    }

    public function testOverviewViewportIsAdded(): void
    {
        $files = new ProjectFiles($this->root);
        file_put_contents($this->root . '/docshots.config.ts', "export default defineDocshotConfig({\n  variants: {\n    viewports: {\n      desktop: { width: 1280, height: 800 },\n    },\n  },\n});\n");
        self::assertSame('added', $files->ensureOverviewViewport($files->readDocshotsConfig('docshots.config.ts')));
        self::assertStringContainsString("viewports: {\n      overview: { width: 1280, height: 800, deviceScaleFactor: 0.5 },", (string)file_get_contents($this->root . '/docshots.config.ts'));
        self::assertSame('present', $files->ensureOverviewViewport($files->readDocshotsConfig('docshots.config.ts')));
    }

    public function testComposerScriptsKeepFormattingAndExistingValues(): void
    {
        $files = new ProjectFiles($this->root);
        self::assertSame('x', $files->detectScriptPrefix('docshots'));

        $report = $files->composerScripts(['x:sync' => '@php vendor/bin/typo3 docshots:sync', 'x' => ['@x:sync']], false);
        self::assertSame('kept', $report[0][0]);
        self::assertSame(['added', 'x'], $report[1]);
        $json = (string)file_get_contents($this->root . '/composer.json');
        self::assertStringContainsString("\n\t\"extra\": {},\n", $json);
        self::assertStringContainsString("\t\t\"x:sync\": \"@php vendor/bin/typo3 docshots:sync --pid 1\",\n", $json);

        $files->composerScripts(['x:sync' => '@php vendor/bin/typo3 docshots:sync'], true);
        self::assertStringContainsString('"x:sync": "@php vendor/bin/typo3 docshots:sync"', (string)file_get_contents($this->root . '/composer.json'));
    }

    public function testEnvAndGitignore(): void
    {
        $files = new ProjectFiles($this->root);
        file_put_contents($this->root . '/.env', "OTHER=1\n");
        $files->setEnvValue('DOCSHOTS_BE_PASSWORD', 'a b"c');
        self::assertSame('a b"c', $files->envValue('DOCSHOTS_BE_PASSWORD'));
        $files->setEnvValue('DOCSHOTS_BE_PASSWORD', 'simple');
        self::assertSame("OTHER=1\nDOCSHOTS_BE_PASSWORD=simple\n", file_get_contents($this->root . '/.env'));

        file_put_contents($this->root . '/.gitignore', ".docshots/\n/vendor");
        self::assertSame(['/.env'], $files->gitignore(['/.env', '.docshots/']));
        self::assertSame([], $files->gitignore(['.env']));
        self::assertSame(".docshots/\n/vendor\n# docshots\n/.env\n", file_get_contents($this->root . '/.gitignore'));
    }

    public function testImageTemplateFromOutput(): void
    {
        $files = new ProjectFiles($this->root);
        self::assertSame('/Images/Screenshots/{id}/desktop-light-{lang}.png', $files->imageTemplate(ProjectFiles::NPM_DEFAULT_OUTPUT, 'desktop', 'light'));
        self::assertNull($files->imageTemplate('Build/{id}.png', 'desktop', 'light'));
    }
}
