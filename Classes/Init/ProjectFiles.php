<?php

declare(strict_types=1);

namespace FourViewture\Docshots\Init;

/**
 * Project side of "typo3 docshots:init": composer scripts, .gitignore, .env, docshots.config.ts
 * of playwright-docshots and the TYPO3 bridge step file.
 *
 * Everything is idempotent. Existing values are only replaced with $force.
 * docshots.config.ts is only patched in small, well-defined places; anything else is reported.
 */
final class ProjectFiles
{
    public const NPM_DEFAULT_OUTPUT = 'Documentation/Images/Screenshots/{id}/{viewport}-{scheme}-{lang}.png';
    private const TEMPLATES = __DIR__ . '/../../Resources/Private/Playwright/';
    private const BRIDGE_FILE = 'typo3.steps.ts';
    public const SETUP_FILE = 'typo3.setup.ts';

    public function __construct(private readonly string $root) {}

    public function relative(string $path): string
    {
        $root = rtrim($this->root, '/') . '/';
        return str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
    }

    // ── composer.json ────────────────────────────────────────────────────────

    /**
     * Uses the prefix of existing "…:sync" docshots scripts if there are any.
     */
    public function detectScriptPrefix(string $fallback): string
    {
        foreach ((array)($this->readComposer()?->scripts ?? []) as $name => $command) {
            if (is_string($command) && str_contains($command, 'docshots:sync') && str_ends_with((string)$name, ':sync')) {
                return substr((string)$name, 0, -5);
            }
        }
        return $fallback;
    }

    /**
     * @param array<string, string|list<string>> $scripts
     * @return list<array{0: string, 1: string}> [state, message]
     */
    public function composerScripts(array $scripts, bool $force): array
    {
        $composer = $this->readComposer();
        if ($composer === null) {
            return [['skipped', 'composer.json not found']];
        }
        $composer->scripts ??= new \stdClass();
        $report = [];
        $changed = false;
        foreach ($scripts as $name => $command) {
            $current = $composer->scripts->{$name} ?? null;
            if ($current === $command) {
                $report[] = ['unchanged', $name];
                continue;
            }
            if ($current !== null && !$force) {
                $report[] = ['kept', sprintf('%s (differs, --force replaces it with: %s)', $name, is_array($command) ? implode(', ', $command) : $command)];
                continue;
            }
            $report[] = [$current === null ? 'added' : 'replaced', $name];
            $composer->scripts->{$name} = $command;
            $changed = true;
        }
        if ($changed) {
            $this->writeComposer($composer);
        }
        return $report;
    }

    // ── .gitignore ───────────────────────────────────────────────────────────

    /**
     * @param list<string> $entries
     * @return list<string> added entries
     */
    public function gitignore(array $entries): array
    {
        $file = $this->root . '/.gitignore';
        $current = is_file($file) ? (string)file_get_contents($file) : '';
        $lines = array_map(static fn (string $line): string => '/' . ltrim(rtrim(trim($line), '/'), '/'), explode("\n", $current));
        $added = [];
        foreach ($entries as $entry) {
            if (!in_array('/' . ltrim(rtrim($entry, '/'), '/'), $lines, true)) {
                $added[] = $entry;
            }
        }
        if ($added !== []) {
            $prefix = $current === '' || str_ends_with($current, "\n") ? '' : "\n";
            file_put_contents($file, $current . $prefix . "# docshots\n" . implode("\n", $added) . "\n");
        }
        return $added;
    }

    // ── .env ─────────────────────────────────────────────────────────────────

    public function envValue(string $name): ?string
    {
        $file = $this->root . '/.env';
        if (!is_file($file)) {
            return null;
        }
        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^\s*(?:export\s+)?' . preg_quote($name, '/') . '\s*=\s*(.*?)\s*$/', $line, $match)) {
                return preg_replace('/^([\'"])(.*)\1$/', '$2', $match[1]);
            }
        }
        return null;
    }

    public function setEnvValue(string $name, string $value): void
    {
        $file = $this->root . '/.env';
        $current = is_file($file) ? (string)file_get_contents($file) : '';
        if (!preg_match('/^[A-Za-z0-9_.\/:@-]*$/', $value) && str_contains($value, "'")) {
            throw new \InvalidArgumentException('Values with single quotes cannot be written to .env, set ' . $name . ' by hand.', 1760621101);
        }
        $line = $name . '=' . (preg_match('/^[A-Za-z0-9_.\/:@-]*$/', $value) ? $value : "'" . $value . "'");
        $pattern = '/^\s*(?:export\s+)?' . preg_quote($name, '/') . '\s*=.*$/m';
        if (preg_match($pattern, $current)) {
            $current = (string)preg_replace_callback($pattern, static fn (): string => $line, $current, 1);
        } else {
            $current .= ($current === '' || str_ends_with($current, "\n") ? '' : "\n") . $line . "\n";
        }
        file_put_contents($file, $current);
        @chmod($file, 0600);
    }

    // ── docshots.config.ts (playwright-docshots) ─────────────────────────────

    /**
     * Reads the parts of docshots.config.ts init needs. Static text analysis – the file is not executed.
     *
     * @return array{file: string, code: string, steps: list<string>, rst: list<string>, output: string}|null
     */
    public function readDocshotsConfig(string $file): ?array
    {
        $path = $this->absolute($file);
        if (!is_file($path)) {
            return null;
        }
        $code = (string)file_get_contents($path);
        return [
            'file' => $path,
            'code' => $code,
            'steps' => $this->stringArray($code, 'steps'),
            'rst' => $this->stringArray($code, 'rst'),
            'output' => preg_match('/\boutput\s*:\s*([\'"])(.*?)\1/', $code, $m) ? $m[2] : self::NPM_DEFAULT_OUTPUT,
        ];
    }

    /**
     * Adds "<rstDir>/*.rst" to sources.rst unless an existing glob already covers the generated files.
     *
     * @return 'covered'|'added'|'failed'
     */
    public function ensureRstSource(array $config, string $rstDir): string
    {
        $sample = trim($this->relative($rstDir), '/') . '/Index.rst';
        foreach ($config['rst'] as $glob) {
            if (preg_match($this->globToRegex($glob), $sample)) {
                return 'covered';
            }
        }
        $glob = trim($this->relative($rstDir), '/') . '/*.rst';
        $code = (string)preg_replace('/(\brst\s*:\s*\[)/', "$1'" . $glob . "', ", $config['code'], 1, $count);
        if ($count === 0) {
            $code = (string)preg_replace('/(\bsources\s*:\s*\{)/', "$1\n    rst: ['" . $glob . "'],", $config['code'], 1, $count);
        }
        if ($count === 0) {
            return 'failed';
        }
        file_put_contents($config['file'], $code);
        return 'added';
    }

    /**
     * True if the config mentions every name, e.g. viewport "desktop" and language "de".
     *
     * @param list<string> $names
     * @return list<string> missing names
     */
    public function missingNames(array $config, string $section, array $names): array
    {
        if (!preg_match('/\b' . preg_quote($section, '/') . '\s*:\s*([\[{])/', $config['code'], $m, PREG_OFFSET_CAPTURE)) {
            return $names;
        }
        $body = $this->balanced($config['code'], $m[1][1]);
        return array_values(array_filter(
            $names,
            static fn (string $name): bool => !preg_match('/(^|[\s{,\[])[\'"]?' . preg_quote($name, '/') . '[\'"]?\s*[:,\]]/', $body)
        ));
    }

    /**
     * Figure path for docshots:rst from the "output" of docshots.config.ts:
     * Documentation/Images/Screenshots/{id}/{viewport}-{scheme}-{lang}.png → /Images/Screenshots/{id}/desktop-light-{lang}.png
     */
    public function imageTemplate(string $output, string $viewport, string $scheme, string $documentationDir = 'Documentation'): ?string
    {
        $prefix = trim($documentationDir, '/') . '/';
        if (!str_starts_with($output, $prefix)) {
            return null;
        }
        return '/' . strtr(substr($output, strlen($prefix)), ['{viewport}' => $viewport, '{scheme}' => $scheme, '{project}' => $viewport . '-' . $scheme . '-{lang}']);
    }

    // ── bridge step file ─────────────────────────────────────────────────────

    /**
     * Directory of the step files and the file that calls registerDocshotSteps() (exports Given).
     *
     * @return array{dir: string, entry: ?string}
     */
    public function stepsLocation(array $config): array
    {
        $glob = $config['steps'][0] ?? 'Tests/Playwright/docshots/steps/**/*.ts';
        $dir = rtrim((string)preg_replace('#/?[^/]*[*?{\[].*$#', '', $glob), '/');
        $dir = $this->absolute($dir === '' ? '.' : $dir);
        $entry = null;
        if (is_dir($dir)) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->isFile() && preg_match('/\.(ts|js|mts)$/', $file->getFilename()) && $file->getFilename() !== self::BRIDGE_FILE
                    && preg_match('/\bregisterDocshotSteps\s*\(/', (string)file_get_contents($file->getPathname()))) {
                    $entry = $file->getPathname();
                    break;
                }
            }
        }
        return ['dir' => $dir, 'entry' => $entry];
    }

    /**
     * Writes the TYPO3 bridge:
     *   <support>/typo3.ts         shared code: lock file, sessions, login   (generated)
     *   <support>/typo3.setup.ts   prepare step (globalSetup)                 (generated)
     *   <support>/backends.ts      TYPO3 backends to log in to                (created once, never overwritten)
     *   <steps>/typo3.steps.ts     steps                                     (generated)
     * <support> is the parent of the steps folder, so the shared files are not loaded as step files.
     *
     * @return list<array{0: 'created'|'updated'|'unchanged'|'kept', 1: string}> state, file
     */
    public function writeBridge(string $stepsDir, string $entryFile, string $lockFile, bool $force): array
    {
        $supportDir = dirname($stepsDir);
        $replacements = [
            '__DOCSHOTS_STEPS_IMPORT__' => $this->importPath($stepsDir, $entryFile),
            '__DOCSHOTS_SUPPORT_IMPORT__' => $this->importPath($stepsDir, $supportDir . '/typo3.ts'),
            '__DOCSHOTS_BACKENDS_IMPORT__' => $this->importPath($stepsDir, $supportDir . '/backends.ts'),
            '__DOCSHOTS_LOCK__' => $this->relative($lockFile),
        ];
        $files = [
            [$supportDir . '/typo3.ts', 'typo3.ts', $force],
            [$supportDir . '/' . self::SETUP_FILE, self::SETUP_FILE, $force],
            [$supportDir . '/backends.ts', 'backends.ts', false],
            [$stepsDir . '/' . self::BRIDGE_FILE, self::BRIDGE_FILE, $force],
        ];
        $result = [];
        foreach ($files as [$target, $template, $replace]) {
            $result[] = [$this->writeGenerated($target, strtr((string)file_get_contents(self::TEMPLATES . $template), $replacements), $replace), $target];
        }
        return $result;
    }

    /**
     * Registers the prepare step as globalSetup in the "base" of docshots.config.ts
     * (playwright-docshots passes base on to Playwright).
     *
     * @return 'present'|'added'|'failed'
     */
    public function ensureGlobalSetup(array $config, string $setupFile): string
    {
        $path = './' . $this->relative($setupFile);
        if (str_contains($config['code'], self::SETUP_FILE)) {
            return 'present';
        }
        $entry = "globalSetup: '" . $path . "',            // logs in all TYPO3 backends once (backends.ts)";
        $patterns = [
            '/\bbase\s*:\s*(\w+)\s*,/' => static fn (array $m): string => 'base: {' . "\n    ...{$m[1]},\n    " . $entry . "\n  },",
            // after a leading "...baseConfig," so a globalSetup of the base config does not override it
            '/\bbase\s*:\s*\{(\s*\.\.\.[\w.]+\s*,[^\n]*)?/' => static fn (array $m): string => $m[0] . "\n    " . $entry,
            '/\bdefineDocshotConfig\s*\(\s*\{/' => static fn (array $m): string => $m[0] . "\n  base: {\n    " . $entry . "\n  },",
        ];
        foreach ($patterns as $pattern => $replacement) {
            $code = (string)preg_replace_callback($pattern, $replacement, $config['code'], 1, $count);
            if ($count > 0) {
                file_put_contents($config['file'], $code);
                return 'added';
            }
        }
        return 'failed';
    }

    /**
     * Adds the viewport of the overview images of Index.rst: desktop layout, half resolution (640 × 400 px files).
     *
     * @return 'present'|'added'|'failed'
     */
    public function ensureOverviewViewport(array $config, string $name = 'overview'): string
    {
        if ($this->missingNames($config, 'viewports', [$name]) === []) {
            return 'present';
        }
        $entry = $name . ": { width: 1280, height: 800, deviceScaleFactor: 0.5 },   // Index.rst overview images, 640 px wide";
        $code = (string)preg_replace('/(\bviewports\s*:\s*\{)/', "$1\n      " . $entry, $config['code'], 1, $count);
        if ($count === 0) {
            return 'failed';
        }
        file_put_contents($config['file'], $code);
        return 'added';
    }

    /**
     * @return 'created'|'updated'|'unchanged'|'kept'
     */
    private function writeGenerated(string $target, string $content, bool $replace): string
    {
        if (is_file($target)) {
            if ((string)file_get_contents($target) === $content) {
                return 'unchanged';
            }
            if (!$replace) {
                return 'kept';
            }
            file_put_contents($target, $content);
            return 'updated';
        }
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0775, true);
        }
        file_put_contents($target, $content);
        return 'created';
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function absolute(string $path): string
    {
        if (str_starts_with($path, '/')) {
            return $path;
        }
        $path = str_starts_with($path, './') ? substr($path, 2) : $path;
        return rtrim(rtrim($this->root, '/') . '/' . $path, '/.');
    }

    private function readComposer(): ?\stdClass
    {
        $file = $this->root . '/composer.json';
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string)file_get_contents($file), false, 512, JSON_THROW_ON_ERROR);
        return $data instanceof \stdClass ? $data : null;
    }

    /**
     * Keeps the indentation style of the file (tabs or 4 spaces); objects stay objects ({}).
     */
    private function writeComposer(\stdClass $data): void
    {
        $file = $this->root . '/composer.json';
        $useTabs = str_contains((string)file_get_contents($file), "\n\t");
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if ($useTabs) {
            $json = (string)preg_replace_callback('/^(?: {4})+/m', static fn (array $m): string => str_repeat("\t", intdiv(strlen($m[0]), 4)), $json);
        }
        file_put_contents($file, $json . "\n");
    }

    /**
     * @return list<string>
     */
    private function stringArray(string $code, string $key): array
    {
        if (!preg_match('/\b' . preg_quote($key, '/') . '\s*:\s*\[([^\]]*)\]/', $code, $m)) {
            return [];
        }
        preg_match_all('/([\'"])(.*?)\1/', $m[1], $strings);
        return $strings[2];
    }

    /** Text between the bracket at $offset and its partner. */
    private function balanced(string $code, int $offset): string
    {
        $open = $code[$offset];
        $close = $open === '{' ? '}' : ']';
        $depth = 0;
        for ($i = $offset, $length = strlen($code); $i < $length; $i++) {
            if ($code[$i] === $open) {
                $depth++;
            } elseif ($code[$i] === $close && --$depth === 0) {
                return substr($code, $offset, $i - $offset + 1);
            }
        }
        return substr($code, $offset);
    }

    private function globToRegex(string $glob): string
    {
        $regex = '';
        for ($i = 0, $length = strlen($glob); $i < $length; $i++) {
            $char = $glob[$i];
            if ($char === '*' && ($glob[$i + 1] ?? '') === '*') {
                $regex .= ($glob[$i + 2] ?? '') === '/' ? '(?:.*/)?' : '.*';
                $i += ($glob[$i + 2] ?? '') === '/' ? 2 : 1;
            } elseif ($char === '*') {
                $regex .= '[^/]*';
            } elseif ($char === '?') {
                $regex .= '[^/]';
            } else {
                $regex .= preg_quote($char, '#');
            }
        }
        return '#^' . $regex . '$#';
    }

    private function importPath(string $fromDir, string $file): string
    {
        $from = explode('/', trim($fromDir, '/'));
        $to = explode('/', trim((string)preg_replace('/\.(ts|js|mts)$/', '', $file), '/'));
        while ($from !== [] && $to !== [] && $from[0] === $to[0]) {
            array_shift($from);
            array_shift($to);
        }
        $path = str_repeat('../', count($from)) . implode('/', $to);
        return str_starts_with($path, '.') ? $path : './' . $path;
    }
}
