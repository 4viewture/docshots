<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Materialize;

use FourViewture\Docshots\Configuration\DocshotsSettings;
use FourViewture\Docshots\Event\ModifySampleRecordEvent;
use FourViewture\Docshots\EventListener\RecordTables;
use FourViewture\Docshots\Variant\VariantKey;
use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Backend\Utility\BackendUtility;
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
 * Containers (b13/container) get child elements (ContainerChildren), keyed "<element key>::<colPos>-<n>";
 * they are rebuilt whenever the container itself is written.
 * Types that only make sense inside a container (accordion item, tab item …) are placed into a parent
 * container of their own ("<element key>::parent", ContainerChildren::parentFor); the frontend shot shows the parent.
 * Sample records of other tables (defaults.records, e.g. a news) are created on the docshot root page and can be
 * referenced as {record:<name>} in sampleContent, children fields and urlParameters. They are marked with
 * tx_docshots_key = "record:<name>" (tables of the extension configuration "recordTables").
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

    /** @var array<string, array<string, mixed>> registry content types (sample content and tabs of child elements) */
    private array $registryTypes = [];

    /** @var array<string, mixed> registry defaults */
    private array $defaults = [];

    /** @var array<string, int> sample record name => uid (defaults.records) */
    private array $records = [];

    private int $rootPid = 0;

    /** @var (callable(string $typeKey, string $variantKey, string $action): void)|null */
    private $onElement = null;

    public function __construct(
        private readonly DataHandlerRunner $dataHandler,
        private readonly SampleContentProvider $samples,
        private readonly FileImporter $files,
        private readonly FileFieldResolver $fileFields,
        private readonly TextFieldResolver $textFields,
        private readonly ContainerChildren $containers,
        private readonly RecordTables $recordTables,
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
        $this->defaults = $defaults;
        $this->registryTypes = (array)($registry['contentTypes'] ?? []);
        $lock = $existingLock + ['types' => [], 'elements' => [], 'records' => []];
        $this->rootPid = $rootPid;
        $this->records = $this->ensureRecords((array)($defaults['records'] ?? []));
        $lock['records'] = $this->records;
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
                $this->deleteElements(array_keys($existingElements));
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

                $parentKey = $globalKey . '::parent';
                $parent = $variantActive ? $this->containers->parentFor((string)($type['ctype'] ?? $typeKey), $type) : null;
                if ($parent === null) {
                    $this->hideElement($parentKey);
                }

                if (!$variantActive) {
                    if ($existing !== null && $existing['hidden'] === 0) {
                        $this->dataHandler->process(['tt_content' => [$existing['uid'] => ['hidden' => 1]]]);
                        $this->count(self::ACTION_HIDDEN, $typeKey, $variantKey);
                    }
                    unset($lock['elements'][$globalKey]);
                    continue;
                }

                try {
                    $placement = null;
                    if ($parent !== null) {
                        $parentUid = $this->ensureParent($parentKey, $parent['CType'], $pageUid, $previousElement, $rootPid);
                        $placement = ['uid' => $parentUid, 'colPos' => $parent['colPos']];
                    }
                    $uid = $this->writeElement($typeKey, $variantKey, $globalKey, $type, $variant, $defaults, $existing, $pageUid, $previousElement, $rootPid, $force, $placement);
                } catch (\Throwable $e) {
                    $this->errors[$globalKey] = $e->getMessage();
                    $this->count(self::ACTION_FAILED, $typeKey, $variantKey);
                    unset($lock['elements'][$globalKey]);
                    continue;
                }
                $previousElement = $placement['uid'] ?? $uid;
                $lock['elements'][$globalKey] = [
                    'type' => $typeKey,
                    'variant' => $variantKey,
                    'uid' => $uid,
                    'pageUid' => $pageUid,
                    'frontendUrl' => $this->frontendUrl($pageUid, $pageUrl, $uid, $placement['uid'] ?? $uid, $type, $variant, $settings),
                    'selector' => $this->selector($globalKey, $placement['uid'] ?? $uid, $type, $variant, $defaults),
                    'backendUrl' => $this->urls->backendOpenUrl($host, $settings, $globalKey),
                ];
                // limit the height of the frontend screenshot (CSS px), e.g. for very tall elements
                $maxHeight = (int)($variant['maxHeight'] ?? $type['maxHeight'] ?? $defaults['maxHeight'] ?? 0);
                if ($maxHeight > 0) {
                    $lock['elements'][$globalKey]['maxHeight'] = $maxHeight;
                }
            }

            // Elements of this type that are no longer in the registry at all (container children are handled with their parent)
            foreach ($existingElements as $key => $element) {
                if (!isset($seen[$key]) && !str_contains((string)$key, '::') && $element['hidden'] === 0) {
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
        // page.fields of the type, e.g. a special backend layout: { backend_layout: pagets__timeline }
        $fields = array_replace((array)$this->placeholders((array)($type['page']['fields'] ?? [])), $fields);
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
        ?array $placement = null,
    ): int {
        $sample = $this->placeholders($this->samples->forType(
            (string)($type['ctype'] ?? $typeKey),
            $type['listType'] ?? null,
            (array)($defaults['sampleContent'] ?? []),
            (array)($type['sampleContent'] ?? []),
            $rootPid,
            (array)($variant['sampleContent'] ?? [])
        ));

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
        // inside a parent container (accordion item …) the element is not a top-level list
        $children = $this->containers->plan((string)($type['ctype'] ?? $typeKey), $type, $placement !== null ? 1 : 0);
        $sample['files'] += $this->fileFields->dummies(
            (string)($type['ctype'] ?? $typeKey),
            (array)($type['tabs'] ?? []),
            array_keys($sample['files'])
        );
        $values = [];
        foreach ($type['variableFields'] ?? [] as $field => $spec) {
            $values[$field] = (string)($spec['default'] ?? '');
        }
        $values = array_replace(
            $values,
            array_map('strval', (array)($type['fields']['fixed'] ?? [])),
            // {record:<name>} also in variant settings, e.g. a manual variant pointing to another sample record
            array_map('strval', (array)$this->placeholders((array)($variant['settings'] ?? [])))
        );
        foreach ($values as $field => $value) {
            if (str_starts_with((string)$field, 'pi_flexform:')) {
                [, $sheet, $name] = explode(':', (string)$field, 3);
                $flexform[$sheet][$name] = $value;
            } else {
                $record[$field] = $value;
            }
        }
        if ($flexform !== []) {
            $record['pi_flexform'] = $this->flexformData($flexform);
        }

        $record['CType'] = (string)($type['ctype'] ?? $typeKey);
        if (($type['listType'] ?? null) !== null) {
            $record['list_type'] = (string)$type['listType'];
        }
        // inside its parent container, or on the page
        $record['colPos'] = $placement['colPos'] ?? 0;
        if ($placement !== null) {
            $record['tx_container_parent'] = $placement['uid'];
        }
        $record['hidden'] = 0;
        $record['tx_docshots_key'] = $globalKey;

        $event = $this->eventDispatcher->dispatch(new ModifySampleRecordEvent($typeKey, $variantKey, $record, $sample['files']));
        $record = $event->getRecord();
        $files = $event->getFiles();

        // the child plan only counts for containers – other elements keep their hash
        $inline = $sample['inline'];
        // child plan and inline records only count where they exist – other elements keep their hash
        $hash = md5((string)json_encode(array_merge(
            [self::HASH_VERSION, $record, $files],
            $children !== [] ? [$children] : [],
            $inline !== [] ? [$inline] : []
        )));
        // the hash is only stored once files, inline records and children are written – if one of them fails
        // (e.g. a sample file is missing), the element is retried on the next run instead of counting as unchanged
        $record['tx_docshots_hash'] = '';

        if ($existing !== null) {
            $unchanged = !$force && $existing['hash'] === $hash && $existing['hidden'] === 0 && $existing['pid'] === $pageUid;
            if ($unchanged) {
                $this->count(self::ACTION_UNCHANGED, $typeKey, $variantKey);
                return $existing['uid'];
            }
            $cmd = $existing['pid'] !== $pageUid ? ['tt_content' => [$existing['uid'] => ['move' => $pageUid]]] : [];
            $this->dataHandler->process(['tt_content' => [$existing['uid'] => $record]], $cmd);
            $this->attachFiles($existing['uid'], $pageUid, $files);
            $this->attachInline($existing['uid'], $pageUid, (string)($type['ctype'] ?? $typeKey), $inline);
            $this->writeChildren($existing['uid'], $globalKey, $pageUid, $children, $rootPid);
            $this->dataHandler->process(['tt_content' => [$existing['uid'] => ['tx_docshots_hash' => $hash]]]);
            $this->count(self::ACTION_UPDATED, $typeKey, $variantKey);
            return $existing['uid'];
        }

        $pid = $placement === null && $previousElement !== null ? -$previousElement : $pageUid;
        $map = $this->dataHandler->process(['tt_content' => ['NEW_ce' => ['pid' => $pid] + $record]]);
        $uid = $map['NEW_ce'];
        $this->attachFiles($uid, $pageUid, $files);
        $this->attachInline($uid, $pageUid, (string)($type['ctype'] ?? $typeKey), $inline);
        $this->writeChildren($uid, $globalKey, $pageUid, $children, $rootPid);
        $this->dataHandler->process(['tt_content' => [$uid => ['tx_docshots_hash' => $hash]]]);
        $this->count(self::ACTION_CREATED, $typeKey, $variantKey);
        return $uid;
    }

    /**
     * Creates or updates the sample records of defaults.records on the docshot root page:
     *   records: { news: { table: tx_news_domain_model_news, fields: { title: …, datetime: 1767225600 }, files: { fal_media: [EXT:…] } } }
     * Records are marked with tx_docshots_key = "record:<name>" (like EXT:styleguide marks its demo data);
     * marked records whose name is no longer configured are deleted. {pid} in field values = docshot root page.
     * Processed in registry order – fields may reference records defined before ({record:<name>}).
     *
     * @param array<string, array{table?: string, fields?: array<string, mixed>}> $records
     * @return array<string, int> name => uid
     */
    private function ensureRecords(array $records): array
    {
        $rootPid = $this->rootPid;
        $this->records = [];
        $existing = [];
        $seen = [];
        // registry order: a record can reference the ones defined before it, e.g. pages: { categories: '{record:category}' }
        foreach ($records as $name => $spec) {
            $name = (string)$name;
            $table = (string)($spec['table'] ?? '');
            if (!isset($GLOBALS['TCA'][$table]['columns'][RecordTables::COLUMN])) {
                throw new \RuntimeException(sprintf(
                    'defaults.records.%s: table "%s" has no %s column – add it to "recordTables" in the extension configuration and run "typo3 database:updateschema".',
                    $name,
                    $table,
                    RecordTables::COLUMN
                ), 1760621201);
            }
            $existing[$table] ??= $this->dataHandler->findKeyedRecords($table, 'record:');
            $fields = (array)($spec['fields'] ?? []);
            array_walk_recursive($fields, static function (&$value) use ($rootPid): void {
                if (is_string($value)) {
                    $value = str_replace('{pid}', (string)$rootPid, $value);
                }
            });
            $fields = (array)$this->placeholders($fields);
            $key = 'record:' . $name;
            $fields[RecordTables::COLUMN] = $key;
            // own parent, e.g. a sub page of another sample page: pid: '{record:page-1}' – default: docshot root page
            $pid = (int)($fields['pid'] ?? $rootPid);
            unset($fields['pid']);
            if (isset($existing[$table][$key])) {
                $uid = $existing[$table][$key];
                $current = BackendUtility::getRecord($table, $uid, 'pid');
                $move = $current !== null && (int)$current['pid'] !== $pid ? [$table => [$uid => ['move' => $pid]]] : [];
                $this->dataHandler->process([$table => [$uid => $fields]], $move);
            } else {
                // like the backend form: empty strings for text fields – some schemas have NOT NULL text columns without default
                $uid = $this->dataHandler->process([$table => ['NEWrecord' => ['pid' => $pid] + $fields + $this->emptyTextFields($table)]])['NEWrecord'];
            }
            if (($spec['files'] ?? []) !== []) {
                $this->attachFiles($uid, $table === 'pages' ? $uid : $pid, (array)$spec['files'], $table);
            }
            $this->records[$name] = $uid;
            $seen[$table][$key] = true;
        }

        // marked records that are no longer configured
        $tables = array_unique(array_merge($this->recordTables->tables(), array_keys($existing)));
        foreach ($tables as $table) {
            if (!isset($GLOBALS['TCA'][$table]['columns'][RecordTables::COLUMN])) {
                continue;
            }
            $stale = array_diff_key($existing[$table] ?? $this->dataHandler->findKeyedRecords($table, 'record:'), $seen[$table] ?? []);
            if ($stale !== []) {
                $this->dataHandler->process([], [$table => array_fill_keys(array_values($stale), ['delete' => 1])]);
            }
        }
        return $this->records;
    }

    /**
     * @return array<string, string> text-like columns of a table => ''
     */
    private function emptyTextFields(string $table): array
    {
        $result = [];
        foreach ($GLOBALS['TCA'][$table]['columns'] ?? [] as $column => $definition) {
            if (in_array($definition['config']['type'] ?? '', ['input', 'text', 'link', 'email'], true) && !($definition['config']['readOnly'] ?? false)) {
                $result[(string)$column] = '';
            }
        }
        return $result;
    }

    /**
     * Replaces {record:<name>} with the uid of a sample record (defaults.records), recursively.
     */
    private function placeholders(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->placeholders($item), $value);
        }
        if (!is_string($value) || !str_contains($value, '{record:')) {
            return $value;
        }
        return (string)preg_replace_callback('/\{record:([A-Za-z0-9_.-]+)\}/', function (array $m): string {
            if (!isset($this->records[$m[1]])) {
                throw new \RuntimeException(sprintf('Unknown sample record "%s" – define it in defaults.records.', $m[1]), 1760621202);
            }
            return (string)$this->records[$m[1]];
        }, $value);
    }

    /**
     * URL of the element: the type page, with "urlParameters" of the variant or type if there are any
     * (e.g. tx_news_pi1[news] for a news detail view). Placeholders: {uid} element, {pageUid} page.
     */
    private function frontendUrl(int $pageUid, string $pageUrl, int $uid, int $anchorUid, array $type, array $variant, DocshotsSettings $settings): string
    {
        $parameters = $variant['urlParameters'] ?? $type['urlParameters'] ?? [];
        if (!is_array($parameters) || $parameters === []) {
            return $pageUrl . '#c' . $anchorUid;
        }
        array_walk_recursive($parameters, static function (&$value) use ($uid, $pageUid): void {
            if (is_string($value)) {
                $value = strtr($value, ['{uid}' => (string)$uid, '{pageUid}' => (string)$pageUid]);
            }
        });
        $parameters = $this->placeholders($parameters);
        return $this->urls->pageUrl($pageUid, $settings, $parameters) . '#c' . $anchorUid;
    }

    /**
     * The parent container a type is shown in (accordion for an accordion item …), one per element.
     * It holds only this element – no automatic children.
     */
    private function ensureParent(string $key, string $ctype, int $pageUid, ?int $previousElement, int $rootPid): int
    {
        $existing = $this->dataHandler->findByKey('tt_content', $key);
        if ($existing !== null) {
            if ($existing['hidden'] === 1) {
                $this->dataHandler->process(['tt_content' => [$existing['uid'] => ['hidden' => 0]]]);
            }
            return $existing['uid'];
        }
        [$record, $files] = $this->childRecord($ctype, $rootPid);
        $record = array_replace($record, ['CType' => $ctype, 'colPos' => 0, 'hidden' => 0, 'tx_docshots_key' => $key]);
        $map = $this->dataHandler->process(['tt_content' => ['NEWparent' => ['pid' => $previousElement !== null ? -$previousElement : $pageUid] + $record]]);
        $this->attachFiles($map['NEWparent'], $pageUid, $files);
        return $map['NEWparent'];
    }

    private function hideElement(string $key): void
    {
        $existing = $this->dataHandler->findByKey('tt_content', $key);
        if ($existing !== null && $existing['hidden'] === 0) {
            $this->dataHandler->process(['tt_content' => [$existing['uid'] => ['hidden' => 1]]]);
        }
    }

    /**
     * Frontend selector of an element: variant > type > defaults, {uid} = uid of the element,
     * e.g. [data-twoclick-id="{uid}"]. Without a custom selector "#c{uid}" is used; containers also
     * match the parent of their first child, because some (accordion or tab items) render no anchor of their own.
     */
    private function selector(string $globalKey, int $uid, array $type, array $variant, array $defaults): string
    {
        $custom = $variant['selector'] ?? $type['selector'] ?? $defaults['selector'] ?? null;
        if ($custom !== null) {
            // {record:<name>} too: elements that only output another record (shortcut) have no wrapper of their own
            return (string)$this->placeholders(str_replace('{uid}', (string)$uid, (string)$custom));
        }
        $selector = '#c' . $uid;
        $plan = $this->containers->plan((string)($type['ctype'] ?? ''), $type);
        if ($plan !== []) {
            $child = $this->dataHandler->findByKey('tt_content', $globalKey . '::' . $plan[0]['colPos'] . '-1');
            if ($child !== null) {
                $selector .= ', :has(> #c' . $child['uid'] . ')';
            }
        }
        return $selector;
    }

    /**
     * @param array<string, array<string, mixed>> $flexform sheet => field => value
     */
    private function flexformData(array $flexform): array
    {
        $data = [];
        foreach ($flexform as $sheet => $fields) {
            foreach ($fields as $name => $value) {
                $data['data'][$sheet]['lDEF'][$name]['vDEF'] = (string)$value;
            }
        }
        return $data;
    }

    /**
     * Replaces the child elements of a container (all levels) with the planned ones.
     *
     * @param list<array{colPos: int, CType: string, count: int, fields: array<string, mixed>, children: list<array>}> $plan
     */
    private function writeChildren(int $parentUid, string $parentKey, int $pageUid, array $plan, int $rootPid): void
    {
        // only the children ("::<colPos>-<n>…") – not the parent container "::parent" the element itself sits in
        $children = array_filter(
            array_keys($this->dataHandler->findElementsWithPrefix($parentKey . '::')),
            static fn (string $key): bool => (bool)preg_match('/^' . preg_quote($parentKey, '/') . '::\d/', $key)
        );
        $this->deleteElements(array_values($children));
        $this->createChildren($parentUid, $parentKey, $pageUid, $plan, $rootPid);
    }

    private function createChildren(int $parentUid, string $parentKey, int $pageUid, array $plan, int $rootPid): void
    {
        // numbering per column across all nodes, so several nodes in one column get unique keys
        $offsets = [];
        $next = [];
        foreach ($plan as $index => $node) {
            $offsets[$index] = $next[$node['colPos']] ?? 0;
            $next[$node['colPos']] = $offsets[$index] + $node['count'];
        }
        // new records go to the top of the page – nodes and items are created last to first, so the first ends up first
        foreach (array_reverse($plan, true) as $index => $node) {
            // ("after the previous one" via a negative pid comes out reversed with b13/container)
            for ($n = $node['count']; $n >= 1; $n--) {
                $key = $parentKey . '::' . $node['colPos'] . '-' . ($offsets[$index] + $n);
                [$record, $files] = $this->childRecord($node['CType'], $rootPid);
                $record = array_replace($record, $this->placeholders($node['fields']));
                if ($node['count'] > 1 && is_string($record['header'] ?? null) && $record['header'] !== '') {
                    $record['header'] .= ' ' . $n;
                }
                $record = array_replace($record, [
                    'CType' => $node['CType'],
                    'colPos' => $node['colPos'],
                    'tx_container_parent' => $parentUid,
                    'sys_language_uid' => 0,
                    'hidden' => 0,
                    'tx_docshots_key' => $key,
                ]);
                $map = $this->dataHandler->process(['tt_content' => ['NEWchild' => ['pid' => $pageUid] + $record]]);
                $uid = $map['NEWchild'];
                $this->attachFiles($uid, $pageUid, $files);
                if ($node['children'] !== []) {
                    $this->createChildren($uid, $key, $pageUid, $node['children'], $rootPid);
                }
            }
        }
    }

    /**
     * Sample record of a child element: sample content, lorem ipsum and dummy files of its CType.
     *
     * @return array{0: array<string, mixed>, 1: array<string, list<string>>} record, files
     */
    private function childRecord(string $ctype, int $rootPid): array
    {
        $type = $this->registryTypes[$ctype] ?? [];
        $tabs = (array)($type['tabs'] ?? []);
        $sample = $this->placeholders($this->samples->forType($ctype, null, (array)($this->defaults['sampleContent'] ?? []), (array)($type['sampleContent'] ?? []), $rootPid));
        $sample['fields'] += $this->textFields->defaults($ctype, $tabs, array_merge(
            array_map('strval', array_keys($sample['fields'])),
            array_map('strval', (array)($this->defaults['excludeFields'] ?? [])),
            array_map('strval', (array)($this->defaults['hideFields'] ?? []))
        ));
        $sample['files'] += $this->fileFields->dummies($ctype, $tabs, array_keys($sample['files']));
        $record = $sample['fields'];
        if ($sample['flexform'] !== []) {
            $record['pi_flexform'] = $this->flexformData($sample['flexform']);
        }
        return [$record, $sample['files']];
    }

    /**
     * Deletes elements by key, parents first. b13/container may already have deleted the children
     * of a deleted container, so every key is looked up again before it is deleted.
     *
     * @param list<string> $keys
     */
    private function deleteElements(array $keys): void
    {
        usort($keys, static fn (string $a, string $b): int => substr_count($a, '::') <=> substr_count($b, '::'));
        foreach ($keys as $key) {
            // all records with this key – duplicates included
            while (($element = $this->dataHandler->findByKey('tt_content', $key)) !== null) {
                $this->dataHandler->process([], ['tt_content' => [$element['uid'] => ['delete' => 1]]]);
            }
        }
    }

    /**
     * Replaces the file references of an element.
     *
     * Done on the existing record: sys_file_reference.uid_foreign is a passthrough field,
     * a "NEW…" placeholder of the parent would not be replaced there.
     *
     * @param array<string, list<string>> $files field => sample file paths
     */
    /**
     * Replaces the inline child records of an element (sampleContent.inline), e.g. the entries of a link list.
     * Like attachFiles(): written on the existing record, the relation comes from the TCA (foreign_table, foreign_field).
     *
     * @param array<string, list<array<string, mixed>>> $inline inline field => child records ("_files" => file fields of a child)
     */
    private function attachInline(int $uid, int $pageUid, string $ctype, array $inline): void
    {
        foreach ($inline as $field => $rows) {
            $config = ColumnConfig::get($ctype, (string)$field);
            $table = (string)($config['foreign_table'] ?? '');
            $foreignField = (string)($config['foreign_field'] ?? '');
            if (($config['type'] ?? '') !== 'inline' || $table === '' || $foreignField === '') {
                throw new \RuntimeException(sprintf('sampleContent.inline.%s: no inline field with foreign_table/foreign_field', $field), 1760621301);
            }
            // import all files first – a missing sample file must not leave empty child records behind
            foreach ((array)$rows as $row) {
                foreach ((array)(((array)$row)['_files'] ?? []) as $paths) {
                    foreach ((array)$paths as $path) {
                        $this->files->import((string)$path);
                    }
                }
            }
            $old = $this->dataHandler->findInlineChildren($table, $foreignField, $uid);
            if ($old !== []) {
                $this->dataHandler->process([], [$table => array_fill_keys($old, ['delete' => 1])]);
            }
            $data = [];
            $ids = [];
            $rowFiles = [];
            foreach (array_values((array)$rows) as $i => $row) {
                // no "_" in NEW ids, see attachFiles()
                $id = 'NEWinline' . ($i + 1);
                // "_files": file fields of the child record, e.g. an icon per tile
                $row = (array)$row;
                $rowFiles[$id] = (array)($row['_files'] ?? []);
                unset($row['_files']);
                $data[$table][$id] = array_filter([
                    'pid' => $pageUid,
                    $foreignField => $uid,
                    (string)($config['foreign_table_field'] ?? '') => 'tt_content',
                ], static fn ($value, $key): bool => $key !== '', ARRAY_FILTER_USE_BOTH) + (array)$row;
                $ids[] = $id;
            }
            if ($ids !== []) {
                $data['tt_content'][$uid][(string)$field] = implode(',', $ids);
                $map = $this->dataHandler->process($data);
                foreach ($rowFiles as $id => $files) {
                    if ($files !== [] && isset($map[$id])) {
                        $this->attachFiles($map[$id], $pageUid, $files, $table);
                    }
                }
            }
        }
    }

    private function attachFiles(int $uid, int $pageUid, array $files, string $table = 'tt_content'): void
    {
        // import first – a missing sample file must not remove the current references
        foreach ($files as $paths) {
            foreach ((array)$paths as $path) {
                $this->files->import((string)$path);
            }
        }
        $old = $this->dataHandler->findFileReferences($table, $uid);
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
                    'tablenames' => $table,
                    'uid_foreign' => $uid,
                    'fieldname' => (string)$field,
                    'pid' => $pageUid,
                ];
                $references[] = $id;
            }
            if ($references !== []) {
                $data[$table][$uid][(string)$field] = implode(',', $references);
            }
        }
        if ($data !== []) {
            $this->dataHandler->process($data);
        }
    }
}
