<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Configuration;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\Environment;

/**
 * Resolves the docshot settings: CLI option > environment variable > extension configuration.
 */
final class SettingsResolver
{
    /**
     * setting => [cli option, env variable, ext conf key, default]
     */
    private const MAP = [
        'backendUser' => ['be-user', 'DOCSHOTS_BE_USER', 'backendUser', 'docshots'],
        'backendPassword' => ['be-password', 'DOCSHOTS_BE_PASSWORD', 'backendPassword', ''],
        'siteBaseUrl' => ['base-url', 'DOCSHOTS_BASE_URL', 'siteBaseUrl', ''],
        'pid' => ['pid', 'DOCSHOTS_PID', 'pid', '0'],
        'backendPath' => ['backend-path', 'DOCSHOTS_BACKEND_PATH', 'backendPath', '/typo3'],
        'registryFile' => ['registry', 'DOCSHOTS_REGISTRY', 'registryFile', 'tests/docshots_typo3/registry.yaml'],
        'lockFile' => ['lock', 'DOCSHOTS_LOCK', 'lockFile', 'tests/docshots_typo3/docshots.lock.json'],
        'rstOutput' => ['output', 'DOCSHOTS_RST_OUTPUT', 'rstOutput', 'Documentation/ContentElements'],
        'imageTemplate' => ['image-template', 'DOCSHOTS_IMAGE_TEMPLATE', 'imageTemplate', '/Images/Screenshots/{id}/desktop-light-{lang}.png'],
        'labelLanguage' => ['language', 'DOCSHOTS_LANGUAGE', 'labelLanguage', 'default'],
    ];

    private const DESCRIPTIONS = [
        'be-user' => 'Backend username for the docshot runner',
        'be-password' => 'Backend password (prefer the env variable DOCSHOTS_BE_PASSWORD)',
        'base-url' => 'Scheme + host the runner reaches the instance with, e.g. https://docshots.ddev.site',
        'pid' => 'Page below which the docshot pages are created (TSconfig context for discovery)',
        'backend-path' => 'Backend entry point',
        'registry' => 'Registry YAML (relative to project root), the content types are in content-elements/ next to it',
        'lock' => 'Lock file JSON (relative to project root)',
        'output' => 'RST output folder (relative to project root)',
        'image-template' => 'Figure path of a screenshot in RST ({id}, {lang}) – must match "output" in docshots.config.ts',
        'language' => 'Label language for TCA labels (default, de, ...)',
    ];

    public function __construct(private readonly ExtensionConfiguration $extensionConfiguration) {}

    public static function addOptions(Command $command): void
    {
        foreach (self::MAP as [$option]) {
            $command->addOption($option, null, InputOption::VALUE_REQUIRED, self::DESCRIPTIONS[$option] ?? '');
        }
    }

    public function resolve(?InputInterface $input = null): DocshotsSettings
    {
        try {
            $extConf = (array)$this->extensionConfiguration->get('docshots');
        } catch (\Throwable) {
            $extConf = [];
        }

        $values = [];
        foreach (self::MAP as $name => [$option, $env, $confKey, $default]) {
            $value = null;
            if ($input !== null && $input->hasOption($option) && $input->getOption($option) !== null) {
                $value = (string)$input->getOption($option);
            }
            if ($value === null && ($envValue = getenv($env)) !== false && $envValue !== '') {
                $value = $envValue;
            }
            if ($value === null && isset($extConf[$confKey]) && (string)$extConf[$confKey] !== '') {
                $value = (string)$extConf[$confKey];
            }
            $values[$name] = $value ?? $default;
        }

        return new DocshotsSettings(
            backendUser: $values['backendUser'],
            backendPassword: $values['backendPassword'],
            siteBaseUrl: rtrim($values['siteBaseUrl'], '/'),
            pid: (int)$values['pid'],
            backendPath: '/' . trim($values['backendPath'], '/'),
            registryFile: $this->absolute($values['registryFile']),
            lockFile: $this->absolute($values['lockFile']),
            rstOutput: $this->absolute($values['rstOutput']),
            imageTemplate: $values['imageTemplate'],
            labelLanguage: $values['labelLanguage'],
        );
    }

    public function isOpenRouteEnabled(): bool
    {
        try {
            return (bool)($this->extensionConfiguration->get('docshots', 'enableOpenRoute') ?? true);
        } catch (\Throwable) {
            return true;
        }
    }

    private function absolute(string $path): string
    {
        if ($path === '' || str_starts_with($path, '/')) {
            return $path;
        }
        return rtrim(Environment::getProjectPath(), '/') . '/' . $path;
    }
}
