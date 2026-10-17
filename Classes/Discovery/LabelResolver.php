<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Discovery;

use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;

final class LabelResolver
{
    private ?LanguageService $languageService = null;

    public function __construct(private readonly LanguageServiceFactory $factory) {}

    public function setLanguage(string $language): void
    {
        $this->languageService = $this->factory->create($language !== '' ? $language : 'default');
    }

    public function resolve(mixed $label): string
    {
        if (!is_string($label)) {
            return '';
        }
        // FlexForm XML often wraps labels in line breaks and indentation
        $label = trim((string)preg_replace('/\s+/u', ' ', $label));
        if (!str_starts_with($label, 'LLL:')) {
            return $label;
        }
        $this->languageService ??= $this->factory->create('default');
        $resolved = trim((string)preg_replace('/\s+/u', ' ', $this->languageService->sL($label)));
        return $resolved !== '' ? $resolved : $label;
    }
}
