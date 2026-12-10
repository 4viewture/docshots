<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Rst;

/**
 * Finds screenshot folders no docshot block produces any more (removed variants, skipped types …).
 *
 * The runner writes every screenshot to <screenshot dir>/<screenshot id>/…, the id is the block id
 * ("textmedia__default.frontend") or "<block id>-<shot name>" ("textmedia__default.backend-tab-1").
 * All .rst and .feature files of the documentation count – also hand-written pages with docshot blocks.
 * A folder is kept as well if its name is mentioned anywhere in these files.
 */
final class ImagePruner
{
    /**
     * @return list<string> absolute paths of the obsolete screenshot folders
     */
    public function obsolete(string $documentationDir, string $screenshotDir): array
    {
        if (!is_dir($screenshotDir)) {
            return [];
        }
        $blockIds = [];
        $text = '';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($documentationDir, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!in_array($file->getExtension(), ['rst', 'feature'], true)) {
                continue;
            }
            $content = (string)file_get_contents($file->getPathname());
            $text .= $content . "\n";
            if (preg_match_all('/^\s*\.\.\s+docshot:\s*(\S+)/m', $content, $matches)) {
                foreach ($matches[1] as $id) {
                    $blockIds[$id] = true;
                }
            }
        }

        $obsolete = [];
        foreach (glob(rtrim($screenshotDir, '/') . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (!$this->isProduced(basename($dir), $blockIds) && !str_contains($text, basename($dir))) {
                $obsolete[] = $dir;
            }
        }
        return $obsolete;
    }

    public function remove(string $dir): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($dir);
    }

    /**
     * @param array<string, true> $blockIds
     */
    private function isProduced(string $id, array $blockIds): bool
    {
        if (isset($blockIds[$id])) {
            return true;
        }
        // named shots: "<block id>-<name>", the block id itself may contain dashes
        for ($pos = strrpos($id, '-'); $pos !== false && $pos > 0; $pos = strrpos(substr($id, 0, $pos), '-')) {
            if (isset($blockIds[substr($id, 0, $pos)])) {
                return true;
            }
        }
        return false;
    }
}
