<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Event;

/**
 * Dispatched by docshots:sync after the variants of a content type were generated.
 * Listeners may add, remove or change variants (e.g. for custom CTypes).
 */
final class ModifyVariantsEvent
{
    /**
     * @param array<string, mixed> $definition discovered content type (label, tabs, variableFields, ...)
     * @param array<string, array{settings: array<string, string>, changedFields: list<string>}> $variants
     */
    public function __construct(
        public readonly string $typeKey,
        public readonly array $definition,
        private array $variants,
    ) {}

    public function getVariants(): array
    {
        return $this->variants;
    }

    public function setVariants(array $variants): void
    {
        $this->variants = $variants;
    }
}
