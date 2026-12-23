<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance;

/**
 * The list of the code files one version ships, with their SHA-256
 * (issue #1938).
 *
 * An update copies the new version over the live tree and never deletes, so
 * a file removed from a version (a `public/` script, a whole module with its
 * `schema.sql`) stayed on every site forever, and a rollback kept the files
 * the failed version had added. The manifest is what makes deletion safe: a
 * file is removed only if it was in the manifest of the version being left
 * and is absent from the one being installed. A file that was in NO manifest
 * (an operator's own file) is never touched.
 *
 * The manifest lives at `core/files.manifest`: inside a backed-up tree, so a
 * rollback restores the previous one together with the previous code.
 *
 * Format: a first line `scoutmagic-files-v1`, then one `<sha256>  <path>`
 * per line, sorted by path.
 *
 * Limit, stated plainly: the manifest travels in the archive it describes.
 * It protects against a corrupt or partially extracted archive and decides
 * what to delete; it does not protect against a malicious archive.
 */
final class FileManifest
{
    public const PATH = 'core/files.manifest';
    private const HEADER = 'scoutmagic-files-v1';

    /** Top-level entries that belong to the site, never to a version. */
    private const SITE_OWNED_TOP_LEVEL = ['storage', 'config', 'VERSION'];

    /**
     * @return array<string, string> path => sha256, sorted by path
     */
    public static function build(string $root): array
    {
        $files = [];
        self::collect($root, '', $files);
        ksort($files, SORT_STRING);

        return $files;
    }

    /**
     * @param array<string, string> $files
     */
    private static function collect(string $root, string $relative, array &$files): void
    {
        $dir = $relative === '' ? $root : $root . '/' . $relative;
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $relative === '' ? $entry : $relative . '/' . $entry;
            if ($relative === '' && in_array($entry, self::SITE_OWNED_TOP_LEVEL, true)) {
                continue;
            }
            if ($path === self::PATH) {
                continue;
            }
            $absolute = $root . '/' . $path;
            if (is_link($absolute)) {
                continue;
            }
            if (is_dir($absolute)) {
                self::collect($root, $path, $files);
            } elseif (is_file($absolute)) {
                $hash = hash_file('sha256', $absolute);
                if ($hash !== false) {
                    $files[$path] = $hash;
                }
            }
        }
    }

    /**
     * @param array<string, string> $files
     */
    public static function serialize(array $files): string
    {
        ksort($files, SORT_STRING);
        $lines = [self::HEADER];
        foreach ($files as $path => $hash) {
            $lines[] = $hash . '  ' . $path;
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @return array<string, string>|null null when the text is not a valid manifest
     */
    public static function parse(string $text): ?array
    {
        $lines = explode("\n", rtrim($text, "\n"));
        if (array_shift($lines) !== self::HEADER) {
            return null;
        }
        $files = [];
        foreach ($lines as $line) {
            if (preg_match('/^([0-9a-f]{64})  (.+)$/', $line, $m) !== 1 || !self::isSafePath($m[2])) {
                return null;
            }
            $files[$m[2]] = $m[1];
        }

        return $files;
    }

    /**
     * The manifest of the tree at $root, or null when it has none or it is
     * unreadable — which always means « delete nothing ».
     *
     * @return array<string, string>|null
     */
    public static function read(string $root): ?array
    {
        $file = $root . '/' . self::PATH;
        if (!is_file($file)) {
            return null;
        }
        $text = @file_get_contents($file);

        return $text === false ? null : self::parse($text);
    }

    public static function write(string $root, string $text): void
    {
        $file = $root . '/' . self::PATH;
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0755, true);
        }
        if (@file_put_contents($file, $text) === false) {
            throw new UpdateException('Impossible d\'écrire la liste des fichiers de la version.');
        }
    }

    /**
     * What the tree does not match: missing files, altered files, and files
     * the manifest does not list.
     *
     * @param array<string, string> $manifest
     * @return list<string> relative paths, sorted
     */
    public static function problems(string $root, array $manifest): array
    {
        $problems = [];
        foreach ($manifest as $path => $hash) {
            $absolute = $root . '/' . $path;
            if (!is_file($absolute) || is_link($absolute) || hash_file('sha256', $absolute) !== $hash) {
                $problems[] = $path;
            }
        }
        foreach (array_keys(self::build($root)) as $path) {
            if (!isset($manifest[$path])) {
                $problems[] = $path;
            }
        }
        sort($problems, SORT_STRING);

        return array_values(array_unique($problems));
    }

    /**
     * @param array<string, string> $old
     * @param array<string, string> $new
     * @return list<string>
     */
    public static function removedFiles(array $old, array $new): array
    {
        $removed = array_keys(array_diff_key($old, $new));
        sort($removed, SORT_STRING);

        return $removed;
    }

    /**
     * The paths of $paths under one of the top-level directories $trees —
     * never a file at the root (issue #2044).
     *
     * @param string[] $paths
     * @param string[] $trees
     * @return string[]
     */
    public static function under(array $paths, array $trees): array
    {
        return array_values(array_filter(
            $paths,
            static function (string $path) use ($trees): bool {
                $slash = strpos($path, '/');

                return $slash !== false && in_array(substr($path, 0, $slash), $trees, true);
            }
        ));
    }

    public static function isSafePath(string $path): bool
    {
        if ($path === '' || $path[0] === '/' || str_contains($path, '\\') || str_contains($path, "\0")) {
            return false;
        }
        $segments = explode('/', $path);
        if (count($segments) < 2 && in_array($path, self::SITE_OWNED_TOP_LEVEL, true)) {
            return false;
        }
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return !in_array($segments[0], self::SITE_OWNED_TOP_LEVEL, true) && $path !== self::PATH;
    }

    /**
     * Delete the given files from $root, then the directories they leave
     * empty (never a top-level one).
     *
     * @param list<string> $paths
     * @return int number of files removed
     * @throws UpdateException when a file cannot be removed
     */
    public static function prune(string $root, array $paths): int
    {
        $removed = 0;
        foreach ($paths as $path) {
            if (!self::isSafePath($path)) {
                continue;
            }
            $absolute = $root . '/' . $path;
            if (!is_file($absolute) && !is_link($absolute)) {
                continue;
            }
            if (!@unlink($absolute)) {
                throw new UpdateException(
                    'Impossible de supprimer le fichier obsolète ' . $path . '.'
                );
            }
            $removed++;
            $dir = dirname($path);
            while (str_contains($dir, '/')) {
                if (!@rmdir($root . '/' . $dir)) {
                    break;
                }
                $dir = dirname($dir);
            }
        }

        return $removed;
    }
}
