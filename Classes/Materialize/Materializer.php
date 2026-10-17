<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Materialize;

use FourViewture\Docshots\Configuration\DocshotsSettings;
use FourViewture\Docshots\Event\ModifySampleRecordEvent;
use FourViewture\Docshots\Variant\VariantKey;
use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Keeps the docshot instance in sync with the registry:
 * one page per content type below the docshot PID, one tt_content per variant.
 *
 * Records are matched by tx_docshots_key and only written when their content hash changed,
 * so repeated runs against a persistent instance are fast. Obsolete or skipped variants
 * are hidden, never deleted (unless --recreate).
 *
 * Every visible FAL field gets files: the sample files, otherwise a dummy (see FileFieldResolver).
 * Every visible text field gets lorem ipsum unless sample content or a variant sets it (TextFieldResolver).
 * Files are part of the hash, so changed sample files are re-attached on the next run.
 */
final class Materializer
{
    /** Bump to rewrite all elements once (e.g. after a fix in how records are written). */
    private const HASH_VERSION = 2;

    public const ACTION_CREATED = 'created';
    public const ACTION_UPDATED = 'updated';
    public const ACTION_UNCHANGED = 'unchanged';
    public const ACTION_HIDDEN = 'hidden';
    public const ACTION_FAILED = 'failed';

    /** @var array{created: int, updated: int, unchanged: int, hidden: int, failed: int} */
    private array $stats = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'hidden' => 0, 'failed' => 0];

    /** @var array<string, string> global variant key => error message */
    private array $errors = [];

    /** @var (callable(string $typeKey, string $variantKey, string $action): void)|null */
    private $onElement = null;

    public function __construct(
        private readonly DataHandlerRunner $dataHandler,
        private readonly SampleContentProvider $samples,
        private readonly FileImporter $files,
        private readonly FileFieldResolver $fileFields,
        private readonly TextFieldResolver $textFields,
        private readonly UrlBuilder $urls,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {}

    /**
     * One failing variant (e.g. a broken form definition) is recorded in "errors" and skipped,
     * it does not abort the whole run.
     *
     * @param list<string>|null $onlyTypes
     * @param (callable(string $typeKey): void)|null $progress called when a content type starts
     * @param (callable(string $typeKey, string $variantKey, string $action): void)|null $onElement
     *        called after each variant with one of the ACTION_* constants
     * @return array{lock: array<string, mixed>, stats: array{created: int, updated: int, unchanged: int, hidden: int, failed: int}, errors: array<string, string>}
     */
    public function materialize(
        array $registry,
        DocshotsSettings $settings,
        array $existingLock,
        ?array $onlyTypes = null,
        bool $force = false,
        bool $recreate = false,
        bool $writePassword = false,
        ?callable $progress = null,
        ?callable $onElement = null,
    ): array {
        $this->onElement = $onElement;
        $rootPid = $settings->requirePid();
        if (!$this->dataHandler->pageExists($rootPid)) {
            throw new \RuntimeException(sprintf('Docshot PID %d does not exist.', $rootPid), 1760620501);
        }
        $defaults = $registry['defaults'] ?? [];
        $lock = $existingLock + ['types' => [], 'elements' => []];
        $host = null;
        $previousPage = null;

        foreach ($registry['contentTypes'] ?? [] as $typeKey => $type) {
            $typeKey = (string)$typeKey;
            $typeSlug = VariantKey::typeSlug($typeKey);
            $existingPage = $this->dataHandler->findByKey('pages', $typeKey);
            if ($onlyTypes !== null && !in_array($typeKey, $onlyTypes, true)) {
                $previousPage = $existingPage['uid'] ?? $previousPage;
                continue;
            }

            $typeActive = ($type['status'] ?? 'active') !== 'obsolete' && ($type['skip'] ?? false) !== true;
            if (!$typeActive) {
                if ($existingPage !== null && $existingPage['hidden'] === 0) {
                    $this->dataHandler->process(['pages' => [$existingPage['uid'] => ['hidden' => 1]]]);
                    $this->stats['hidden']++;
                }
                unset($lock['types'][$typeKey]);
                foreach (array_keys($lock['elements']) as $key) {
                    if (str_starts_with($key, $typeSlug . '__')) {
                        unset($lock['elements'][$key]);
                    }
                }
                continue;
            }

            $progress && $progress($typeKey);
            $pageUid = $this->ensurePage($typeKey, $type, $existingPage, $rootPid, $previousPage);
            $previousPage = $pageUid;
            $pageUrl = $this->urls->pageUrl($pageUid, $settings);
            $host ??= $this->urls->host($pageUid, $settings);

            $existingElements = $this->dataHandler->findElementsWithPrefix($typeSlug . '__');
            if ($recreate && $existingElements !== []) {
                $cmd = [];
                foreach ($existingElements as $element) {
                    $cmd['tt_content'][$element['uid']]['delete'] = 1;
                }
                $this->dataHandler->process([], $cmd);
                $existingElements = [];
            }

            $lock['types'][$typeKey] = [
                'label' => $type['label'] ?? $typeKey,
                'pageUid' => $pageUid,
                'pageUrl' => $pageUrl,
                'tabs' => $type['tabs'] ?? [],
            ];

            $previousElement = null;
            $seen = [];
            foreach ($type['variants'] ?? [] as $variantKey => $variant) {
                $variantKey = (string)$variantKey;
                $globalKey = VariantKey::global($typeKey, $variantKey);
                $seen[$globalKey] = true;
                $variantActive = ($variant['status'] ?? 'active') !== 'obsolete' && ($variant['skip'] ?? false) !== true;
                $existing = $this->dataHandler->findByKey('tt_content', $globalKey);

                if (!$variantActive) {
                    if ($existing !== null && $existing['hidden'] === 0) {
                        $this->dataHandler->process(['tt_content' => [$existing['uid'] => ['hidden' => 1]]]);
                        $this->count(self::ACTION_HIDDEN, $typeKey, $variantKey);
                    }
                    unset($lock['elements'][$globalKey]);
                    continue;
                }

                try {
                    $uid = $this->writeElement($typeKey, $variantKey, $globalKey, $type, $variant, $defaults, $existing, $pageUid, $previousElement, $rootPid, $force);
                } catch (\Throwable $e) {
                    $this->errors[$globalKey] = $e->getMessage();
                    $this->count(self::ACTION_FAILED, $typeKey, $variantKey);
                    unset($lock['elements'][$globalKey]);
                    continue;
                }
                $previousElement = $uid;
                $lock['elements'][$globalKey] = [
                    'type' => $typeKey,
                    'variant' => $variantKey,
                    'uid' => $uid,
                    'pageUid' => $pageUid,
                    'frontendUrl' => $pageUrl . '#c' . $uid,
                    'selector' => str_replace('{uid}', (string)$uid, (string)($type['selector'] ?? $defaults['selector'] ?? '#c{uid}')),
                    'backendUrl' => $this->urls->backendOpenUrl($host, $settings, $globalKey),
                ];
            }

            // Elements of this type that are no longer in the registry at all
            foreach ($existingElements as $key => $element) {
                if (!isset($seen[$key]) && $element['hidden'] === 0) {
                    $this->dataHandler->process(['tt_content' => [$element['uid'] => ['hidden' => 1]]]);
                    $this->stats['hidden']++;
                    unset($lock['elements'][$key]);
                }
            }
        }

        $lock = array_merge($lock, [
            'version' => 1,
            'generatedAt' => date(DATE_ATOM),
            'typo3' => GeneralUtility::makeInstance(Typo3Version::class)->getVersion(),
            'frontend' => ['baseUrl' => $host ?? $settings->siteBaseUrl],
            'backend' => array_filter([
                'loginUrl' => $this->urls->backendLoginUrl($host ?? $settings->siteBaseUrl, $settings),
                'username' => $settings->backendUser,
                'passwordEnv' => 'DOCSHOTS_BE_PASSWORD',
                'password' => $writePassword ? $settings->backendPassword : null,
            ], static fn ($value) => $value !== null),
        ]);
        ksort($lock['elements']);

        return ['lock' => $lock, 'stats' => $this->stats, 'errors' => $this->errors];
    }

    private function count(string $action, string $typeKey, string $variantKey): void
    {
        $this->stats[$action]++;
        if ($this->onElement !== null) {
            ($this->onElement)($typeKey, $variantKey, $action);
        }
    }

    private function ensurePage(string $typeKey, array $type, ?array $existing, int $rootPid, ?int $previousPage): int
    {
        $title = 'Docshots: ' . ($type['label'] ?? $typeKey);
        $fields = [
            'title' => $title,
            'nav_hide' => 1,
            'hidden' => 0,
            'tx_docshots_key' => $typeKey,
        ];
        if ($existing !== null) {
            $this->dataHandler->process(['pages' => [$existing['uid'] => $fields]]);
            return $existing['uid'];
        }
        $map = $this->dataHandler->process(['pages' => ['NEW_page' => ['pid' => $previousPage !== null ? -$previousPage : $rootPid, 'doktype' => 1] + $fields]]);
        return $map['NEW_page'];
    }

    private function writeElement(
        string $typeKey,
        string $variantKey,
        string $globalKey,
        array $type,
        array $variant,
        array $defaults,
        ?array $existing,
        int $pageUid,
        ?int $previousElement,
        int $rootPid,
        bool $force,
    ): int {
        $sample = $this->samples->forType(
            (string)($type['ctype'] ?? $typeKey),
            $type['listType'] ?? null,
            (array)($defaults['sampleContent'] ?? []),
            (array)($type['sampleContent'] ?? []),
            $rootPid
        );

        $sample['fields'] += $this->textFields->defaults(
            (string)($type['ctype'] ?? $typeKey),
            (array)($type['tabs'] ?? []),
            array_merge(
                array_map('strval', array_keys($sample['fields'])),
                array_map('strval', array_keys((array)($type['variableFields'] ?? []))),
                array_map('strval', (array)($defaults['excludeFields'] ?? [])),
                array_map('strval', array_keys((array)($type['fields']['fixed'] ?? [])))
            )
        );
        $record = $sample['fields'];
        $flexform = $sample['flexform'];
        $sample['files'] += $this->fileFields->dummies(
            (string)($type['ctype'] ?? $typeKey),
            (array)($type['tabs'] ?? []),
            array_keys($sample['files'])
        );
        $values = [];
        foreach ($type['variableFields'] ?? [] as $field => $spec) {
            $values[$field] = (string)($spec['default'] ?? '');
        }
        $values = array_replace($values, array_map('strval', (array)($type['fields']['fixed'] ?? [])), array_map('strval', (array)($variant['settings'] ?? [])));
        foreach ($values as $field => $value) {
            if (str_starts_with((string)$field, 'pi_flexform:')) {
                [, $sheet, $name] = explode(':', (string)$field, 3);
                $flexform[$sheet][$name] = $value;
            } else {
                $record[$field] = $value;
            }
        }
        if ($flexform !== []) {
            $data = [];
            foreach ($flexform as $sheet => $fields) {
                foreach ($fields as $name => $value) {
                    $data['data'][$sheet]['lDEF'][$name]['vDEF'] = (string)$value;
                }
            }
            $record['pi_flexform'] = $data;
        }

        $record['CType'] = (string)($type['ctype'] ?? $typeKey);
        if (($type['listType'] ?? null) !== null) {
            $record['list_type'] = (string)$type['listType'];
        }
        $record['colPos'] = 0;
        $record['hidden'] = 0;
        $record['tx_docshots_key'] = $globalKey;

        $event = $this->eventDispatcher->dispatch(new ModifySampleRecordEvent($typeKey, $variantKey, $record, $sample['files']));
        $record = $event->getRecord();
        $files = $event->getFiles();

        $hash = md5((string)json_encode([self::HASH_VERSION, $record, $files]));
        $record['tx_docshots_hash'] = $hash;

        if ($existing !== null) {
            $unchanged = !$force && $existing['hash'] === $hash && $existing['hidden'] === 0 && $existing['pid'] === $pageUid;
            if ($unchanged) {
                $this->count(self::ACTION_UNCHANGED, $typeKey, $variantKey);
                return $existing['uid'];
            }
            $cmd = $existing['pid'] !== $pageUid ? ['tt_content' => [$existing['uid'] => ['move' => $pageUid]]] : [];
            $this->dataHandler->process(['tt_content' => [$existing['uid'] => $record]], $cmd);
            $this->attachFiles($existing['uid'], $pageUid, $files);
            $this->count(self::ACTION_UPDATED, $typeKey, $variantKey);
            return $existing['uid'];
        }

        $map = $this->dataHandler->process(['tt_content' => ['NEW_ce' => ['pid' => $previousElement !== null ? -$previousElement : $pageUid] + $record]]);
        $uid = $map['NEW_ce'];
        $this->attachFiles($uid, $pageUid, $files);
        $this->count(self::ACTION_CREATED, $typeKey, $variantKey);
        return $uid;
    }

    /**
     * Replaces the file references of an element.
     *
     * Done on the existing record: sys_file_reference.uid_foreign is a passthrough field,
     * a "NEW…" placeholder of the parent would not be replaced there.
     *
     * @param array<string, list<string>> $files field => sample file paths
     */
    private function attachFiles(int $uid, int $pageUid, array $files): void
    {
        $old = $this->dataHandler->findFileReferences('tt_content', $uid);
        if ($old !== []) {
            $this->dataHandler->process([], ['sys_file_reference' => array_fill_keys($old, ['delete' => 1])]);
        }
        $data = [];
        $counter = 0;
        foreach ($files as $field => $paths) {
            $references = [];
            foreach ((array)$paths as $path) {
                // no "_" in NEW ids: DataHandler reads "a_b" in relation lists as "<table>_<id>"
                $id = 'NEWref' . (++$counter);
                $data['sys_file_reference'][$id] = [
                    'uid_local' => $this->files->import((string)$path),
                    'tablenames' => 'tt_content',
                    'uid_foreign' => $uid,
                    'fieldname' => (string)$field,
                    'pid' => $pageUid,
                ];
                $references[] = $id;
            }
            if ($references !== []) {
                $data['tt_content'][$uid][(string)$field] = implode(',', $references);
            }
        }
        if ($data !== []) {
            $this->dataHandler->process($data);
        }
    }
}
