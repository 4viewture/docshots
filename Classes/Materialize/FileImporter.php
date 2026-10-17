<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Materialize;

use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Copies sample files into the default storage (folder "docshots/") once and returns their sys_file uid.
 */
final class FileImporter
{
    private const FOLDER = 'docshots';

    /** @var array<string, int> */
    private array $cache = [];

    public function __construct(private readonly StorageRepository $storageRepository) {}

    public function import(string $path): int
    {
        if (isset($this->cache[$path])) {
            return $this->cache[$path];
        }
        $absolute = str_starts_with($path, 'EXT:') ? GeneralUtility::getFileAbsFileName($path)
            : (str_starts_with($path, '/') ? $path : Environment::getProjectPath() . '/' . $path);
        if ($absolute === '' || !is_file($absolute)) {
            throw new \RuntimeException('Sample file not found: ' . $path, 1760620201);
        }

        $storage = $this->storageRepository->getDefaultStorage();
        if ($storage === null) {
            throw new \RuntimeException('No default file storage configured', 1760620202);
        }
        $identifier = '/' . self::FOLDER . '/';
        $folder = $storage->hasFolder($identifier) ? $storage->getFolder($identifier) : $storage->createFolder(self::FOLDER);
        $fileName = basename($absolute);

        if ($folder->hasFile($fileName)) {
            $file = $storage->getFileInFolder($fileName, $folder);
        } else {
            $file = $storage->addFile($absolute, $folder, $fileName, removeOriginal: false);
        }
        if (!$file instanceof File) {
            throw new \RuntimeException('Could not import sample file ' . $path, 1760620203);
        }
        return $this->cache[$path] = $file->getUid();
    }
}
