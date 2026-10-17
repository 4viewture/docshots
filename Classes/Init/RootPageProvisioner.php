<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Init;

use FourViewture\Docshots\Materialize\DataHandlerRunner;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * Finds or creates the page below which docshots:materialize creates one page per content type.
 * The page is marked with tx_docshots_key, so a second init finds it again.
 */
final class RootPageProvisioner
{
    public const KEY = '__docshots_root__';

    public function __construct(
        private readonly DataHandlerRunner $dataHandler,
        private readonly SiteFinder $siteFinder,
    ) {}

    /**
     * @return array{uid: int, state: 'configured'|'found'|'created', parent: ?int}
     */
    public function ensure(int $configuredPid, ?int $parent, string $title): array
    {
        if ($configuredPid > 0 && $this->dataHandler->pageExists($configuredPid)) {
            return ['uid' => $configuredPid, 'state' => 'configured', 'parent' => null];
        }
        $existing = $this->dataHandler->findByKey('pages', self::KEY);
        if ($existing !== null) {
            if ($existing['hidden'] === 1) {
                $this->dataHandler->process(['pages' => [$existing['uid'] => ['hidden' => 0]]]);
            }
            return ['uid' => $existing['uid'], 'state' => 'found', 'parent' => $existing['pid']];
        }

        $parent ??= $this->firstSiteRoot();
        if (!$this->dataHandler->pageExists($parent)) {
            throw new \RuntimeException(sprintf('Parent page %d does not exist (--parent).', $parent), 1760621001);
        }
        $map = $this->dataHandler->process(['pages' => ['NEW_root' => [
            'pid' => $parent,
            'title' => $title,
            'doktype' => 1,
            'hidden' => 0,
            'nav_hide' => 1,
            'no_search' => 1,
            'tx_docshots_key' => self::KEY,
        ]]]);
        return ['uid' => $map['NEW_root'], 'state' => 'created', 'parent' => $parent];
    }

    private function firstSiteRoot(): int
    {
        $sites = $this->siteFinder->getAllSites();
        if ($sites === []) {
            throw new \RuntimeException('No site configured – create one or pass --parent / --pid.', 1760621002);
        }
        return reset($sites)->getRootPageId();
    }
}
