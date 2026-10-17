<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Configuration;

final class DocshotsSettings
{
    public function __construct(
        public readonly string $backendUser,
        public readonly string $backendPassword,
        public readonly string $siteBaseUrl,
        public readonly int $pid,
        public readonly string $backendPath,
        public readonly string $registryFile,
        public readonly string $lockFile,
        public readonly string $rstOutput,
        public readonly string $imageTemplate,
        public readonly string $labelLanguage,
    ) {}

    public function requirePid(): int
    {
        if ($this->pid <= 0) {
            throw new \RuntimeException(
                'No docshot PID configured. Use --pid, DOCSHOTS_PID or the extension configuration "pid".',
                1760620101
            );
        }
        return $this->pid;
    }
}
