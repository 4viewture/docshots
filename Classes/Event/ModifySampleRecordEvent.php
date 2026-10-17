<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Event;

/**
 * Dispatched by docshots:materialize before a docshot element is written.
 * Listeners may change the record fields and the sample files (field => list of paths).
 */
final class ModifySampleRecordEvent
{
    /**
     * @param array<string, mixed> $record tt_content fields (pi_flexform as array)
     * @param array<string, list<string>> $files
     */
    public function __construct(
        public readonly string $typeKey,
        public readonly string $variantKey,
        private array $record,
        private array $files,
    ) {}

    public function getRecord(): array
    {
        return $this->record;
    }

    public function setRecord(array $record): void
    {
        $this->record = $record;
    }

    public function getFiles(): array
    {
        return $this->files;
    }

    public function setFiles(array $files): void
    {
        $this->files = $files;
    }
}
