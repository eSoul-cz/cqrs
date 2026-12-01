<?php

declare(strict_types=1);

namespace Esoul\Cqrs\Helpers;

use FilesystemIterator;
use ParseError;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionException;
use RuntimeException;
use SplFileInfo;

/**
 * Simple helper class to discover classes in a given directory
 */
final class Discovery
{
    /** @var class-string[] */
    private array $attributes = [];

    /** @var class-string[] */
    private array $interfaces = [];

    private readonly string $directory;

    /** @var non-empty-string|null */
    private static ?string $cacheDirectory = null;

    public function __construct(
        string $directory,
        private readonly string $rootNamespace = '\\App',
    ) {
        if (str_starts_with($directory, '/')) {
            $this->directory = $directory; // Absolute path
        } else {
            $rootDir = dirname(__DIR__, 3);
            $this->directory = $rootDir . '/' . $directory;
        }
    }

    /**
     * Set the cache directory for discovered classes.
     *
     * If a cache key is provided when calling get(), the results will be cached in this directory and reused while the discovered source files stay the same.
     * Pass null to disable caching.
     *
     * Safe to call from concurrent processes (e.g. parallel test runners) sharing the same directory.
     *
     * @param  non-empty-string|null  $cacheDirectory
     *
     * @throws RuntimeException If the cache directory cannot be created
     */
    public static function setCacheDirectory(?string $cacheDirectory): void {
        if ($cacheDirectory !== null) {
            // Ensure cache directory path does not end with a slash
            $cacheDirectory = rtrim($cacheDirectory, "\\/ \n\r\t\v\0");
            assert( ! empty($cacheDirectory), 'Cache directory cannot be empty');

            // Another process may create the directory between is_dir() and mkdir(), so a failed mkdir() is only an error when the directory still
            // does not exist. The warning is suppressed, because error handlers (e.g. Laravel's) turn it into an exception before the recheck runs.
            if ( ! is_dir($cacheDirectory) && ! @mkdir($cacheDirectory, 0755, true) && ! is_dir($cacheDirectory)) {
                throw new RuntimeException(sprintf('Cache directory "%s" could not be created', $cacheDirectory));
            }
        }

        self::$cacheDirectory = $cacheDirectory;
    }

    /**
     * Filter classes containing the given attribute
     *
     * @param  class-string  $attribute
     * @return $this
     */
    public function withAttribute(string $attribute): Discovery {
        $this->attributes[] = $attribute;

        return $this;
    }

    /**
     * Filter classes implementing the given interface
     *
     * @param  class-string  $interface
     * @return $this
     */
    public function implements(string $interface): Discovery {
        $this->interfaces[] = $interface;

        return $this;
    }

    /**
     * @param  non-empty-string|null  $cacheKey
     * @return class-string[]
     *
     * @throws ReflectionException
     * @throws RuntimeException If the cache file cannot be written
     */
    public function get(?string $cacheKey = null): array {
        $files = $this->findFiles();
        if ($cacheKey === null || self::$cacheDirectory === null) {
            return $this->filterClasses($files);
        }

        // The cache file is scoped to the discovery setup, so the same key used for different directories or filters does not share entries.
        // The name is hashed to avoid issues with special characters and length limits.
        $cacheFile = self::$cacheDirectory . '/discovery_' . md5(serialize([$cacheKey, $this->directory, $this->rootNamespace, $this->attributes, $this->interfaces])) . '.php';
        // Any added, removed or modified source file invalidates the cache
        $fingerprint = md5(serialize($files));

        $cached = self::readCache($cacheFile);
        if ($cached !== null && $cached['fingerprint'] === $fingerprint) {
            return $cached['classes'];
        }

        $classes = $this->filterClasses($files);
        self::writeCache($cacheFile, ['fingerprint' => $fingerprint, 'classes' => $classes]);

        return $classes;
    }

    /**
     * @return array{fingerprint: string, classes: class-string[]}|null Null when the cache file is missing or unusable
     */
    private static function readCache(string $cacheFile): ?array {
        if ( ! is_file($cacheFile)) {
            return null;
        }

        try {
            // Returns false if another process removed the file in the meantime
            $data = @include $cacheFile;
        } catch (ParseError) {
            // Corrupted cache file (e.g. a partial write by an older version); it gets rebuilt
            return null;
        }

        if ( ! is_array($data) || ! is_string($data['fingerprint'] ?? null) || ! is_array($data['classes'] ?? null)) {
            return null;
        }

        /** @var array{fingerprint: string, classes: class-string[]} $data */
        return $data;
    }

    /**
     * Write the cache atomically, so a concurrent reader never includes a partially written file
     *
     * @param  array{fingerprint: string, classes: class-string[]}  $data
     *
     * @throws RuntimeException If the cache file cannot be written
     */
    private static function writeCache(string $cacheFile, array $data): void {
        // The temporary file lives in the same directory, so rename() stays on one filesystem and replaces the target atomically
        $tempFile = $cacheFile . '.' . bin2hex(random_bytes(8)) . '.tmp';
        if (@file_put_contents($tempFile, '<?php return ' . var_export($data, true) . ';' . PHP_EOL) === false) {
            throw new RuntimeException(sprintf('Failed to write discovery cache file "%s"', $tempFile));
        }

        if ( ! @rename($tempFile, $cacheFile)) {
            @unlink($tempFile);
            // Some platforms refuse to replace a file another process is renaming at the same time; its content is equivalent
            if ( ! is_file($cacheFile)) {
                throw new RuntimeException(sprintf('Failed to write discovery cache file "%s"', $cacheFile));
            }
        }

        // Make sure a cached opcode version of the previous cache file is not served
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($cacheFile, true);
        }
    }

    /**
     * Find all PHP files in the discovery directory
     *
     * @return array<string, int> Modification times keyed by file path relative to the discovery directory, sorted by path
     */
    private function findFiles(): array {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS),
        );

        $files = [];
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ( ! $file->isFile() || strcasecmp($file->getExtension(), 'php') !== 0) {
                continue;
            }
            $files[str_replace($this->directory . '/', '', $file->getPathname())] = $file->getMTime();
        }
        ksort($files, SORT_STRING);

        return $files;
    }

    /**
     * Load classes from the discovered files and filter them by the configured attributes and interfaces
     *
     * @param  array<string, int>  $files
     * @return class-string[]
     *
     * @throws ReflectionException
     */
    private function filterClasses(array $files): array {
        $classes = [];
        foreach (array_keys($files) as $relativePath) {
            // Normalize file path to class name
            $className = ltrim($this->rootNamespace . '\\' . str_replace('/', '\\', substr($relativePath, 0, -4)), '\\');
            if ( ! class_exists($className)) {
                continue;
            }

            $reflection = new ReflectionClass($className);

            // Filter attributes
            if (array_any($this->attributes, fn ($attribute) => count($reflection->getAttributes($attribute, ReflectionAttribute::IS_INSTANCEOF)) === 0)) {
                continue;
            }

            // Filter interfaces
            if (array_any($this->interfaces, fn ($interface) => ! $reflection->implementsInterface($interface))) {
                continue;
            }

            $classes[] = $className;
        }

        return $classes;
    }
}
