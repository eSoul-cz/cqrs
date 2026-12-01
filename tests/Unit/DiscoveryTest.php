<?php

declare(strict_types=1);

namespace Tests\Unit;

use AllowDynamicProperties;
use Esoul\Cqrs\Helpers\Discovery;
use JsonSerializable;
use PHPUnit\Framework\TestCase;
use Tests\Stubs\DiscoveryClasses\ClassA;
use Tests\Stubs\DiscoveryClasses\ClassB;
use Tests\Stubs\DiscoveryClasses\Sub\ClassC;
use Tests\Stubs\DiscoveryClasses\Sub\SubSub\ClassD;
use Tests\Stubs\DiscoveryClasses\Sub\SubSub\ClassE;

class DiscoveryTest extends TestCase
{
    private ?string $cacheDirectory = null;

    protected function tearDown(): void {
        Discovery::setCacheDirectory(null);

        if ($this->cacheDirectory !== null && is_dir($this->cacheDirectory)) {
            array_map('unlink', glob($this->cacheDirectory . '/*') ?: []);
            rmdir($this->cacheDirectory);
        }

        $this->cacheDirectory = null;

        parent::tearDown();
    }

    public function test_discovery_in_dir(): void {
        $discovery = new Discovery(
            dirname(__DIR__) . '/Stubs/DiscoveryClasses',
            '\\Tests\\Stubs\\DiscoveryClasses',
        );

        $classes = $discovery->get();

        $this->assertCount(5, $classes);
        foreach ([
            ClassA::class,
            ClassB::class,
            ClassC::class,
            ClassD::class,
            ClassE::class,
        ] as $expectedClass) {
            $this->assertContains($expectedClass, $classes);
        }
    }

    public function test_discovery_in_dir_with_interface(): void {
        $discovery = new Discovery(
            dirname(__DIR__) . '/Stubs/DiscoveryClasses',
            '\\Tests\\Stubs\\DiscoveryClasses',
        );

        $classes = $discovery
            ->implements(JsonSerializable::class)
            ->get();

        $this->assertCount(2, $classes);
        foreach ([
            ClassC::class,
            ClassE::class,
        ] as $expectedClass) {
            $this->assertContains($expectedClass, $classes);
        }
    }

    public function test_discovery_in_dir_with_attribute(): void {
        $discovery = new Discovery(
            dirname(__DIR__) . '/Stubs/DiscoveryClasses',
            '\\Tests\\Stubs\\DiscoveryClasses',
        );

        $classes = $discovery
            ->withAttribute(AllowDynamicProperties::class)
            ->get();

        $this->assertCount(2, $classes);
        foreach ([
            ClassD::class,
            ClassE::class,
        ] as $expectedClass) {
            $this->assertContains($expectedClass, $classes);
        }
    }

    public function test_discovery_in_dir_with_interface_and_attribute(): void {
        $discovery = new Discovery(
            dirname(__DIR__) . '/Stubs/DiscoveryClasses',
            '\\Tests\\Stubs\\DiscoveryClasses',
        );

        $classes = $discovery
            ->implements(JsonSerializable::class)
            ->withAttribute(AllowDynamicProperties::class)
            ->get();

        $this->assertCount(1, $classes);
        foreach ([
            ClassE::class,
        ] as $expectedClass) {
            $this->assertContains($expectedClass, $classes);
        }
    }

    public function test_discovery_uses_cached_classes_when_cache_is_fresh(): void {
        $discovery = $this->createDiscovery()
            ->implements(JsonSerializable::class);
        $cacheDirectory = $this->configureCacheDirectory();

        $classes = $discovery->get('json-serializable');

        $this->assertEqualsCanonicalizing([ClassC::class, ClassE::class], $classes);
        // Only the cache file itself, no temporary files left behind
        $cacheFiles = glob($cacheDirectory . '/*') ?: [];
        $this->assertCount(1, $cacheFiles);
        $cacheFile = $cacheFiles[0];
        $this->assertMatchesRegularExpression('/discovery_[0-9a-f]{32}\.php$/', $cacheFile);

        $cached = require $cacheFile;
        $cached['classes'] = [ClassA::class];
        file_put_contents($cacheFile, '<?php return ' . var_export($cached, true) . ';');

        $this->assertSame([ClassA::class], $discovery->get('json-serializable'));
    }

    public function test_discovery_rebuilds_cache_when_source_file_changes(): void {
        $discovery = $this->createDiscovery()
            ->implements(JsonSerializable::class);
        $cacheDirectory = $this->configureCacheDirectory();
        $sourceFile = dirname(__DIR__) . '/Stubs/DiscoveryClasses/Sub/ClassC.php';
        $originalSourceMTime = filemtime($sourceFile);
        $this->assertNotFalse($originalSourceMTime);

        $discovery->get('json-serializable');
        $cacheFile = (glob($cacheDirectory . '/discovery_*.php') ?: [])[0];
        $cached = require $cacheFile;
        $cached['classes'] = [ClassA::class];
        file_put_contents($cacheFile, '<?php return ' . var_export($cached, true) . ';');

        // An older modification time must invalidate the cache as well (e.g. after switching branches)
        touch($sourceFile, $originalSourceMTime - 10);
        clearstatcache();

        try {
            $this->assertEqualsCanonicalizing([ClassC::class, ClassE::class], $discovery->get('json-serializable'));
        } finally {
            touch($sourceFile, $originalSourceMTime);
        }
    }

    public function test_discovery_scopes_cache_by_directory_and_filters(): void {
        $cacheDirectory = $this->configureCacheDirectory();

        $jsonSerializable = $this->createDiscovery()
            ->implements(JsonSerializable::class)
            ->get('shared-key');
        $all = $this->createDiscovery()->get('shared-key');
        $subDirectory = new Discovery(
            dirname(__DIR__) . '/Stubs/DiscoveryClasses/Sub',
            '\\Tests\\Stubs\\DiscoveryClasses\\Sub',
        )->get('shared-key');

        $this->assertEqualsCanonicalizing([ClassC::class, ClassE::class], $jsonSerializable);
        $this->assertCount(5, $all);
        $this->assertEqualsCanonicalizing([ClassC::class, ClassD::class, ClassE::class], $subDirectory);
        $this->assertCount(3, glob($cacheDirectory . '/discovery_*.php') ?: []);
    }

    public function test_discovery_rebuilds_corrupted_or_outdated_cache(): void {
        $discovery = $this->createDiscovery()
            ->implements(JsonSerializable::class);
        $cacheDirectory = $this->configureCacheDirectory();

        $discovery->get('json-serializable');
        $cacheFile = (glob($cacheDirectory . '/discovery_*.php') ?: [])[0];

        foreach ([
            '<?php return array (0 => \'Tests\\\\Stubs', // Partially written file
            '<?php return ' . var_export([ClassA::class], true) . ';', // Cache format of version 1.0.1
        ] as $content) {
            file_put_contents($cacheFile, $content);

            $this->assertEqualsCanonicalizing([ClassC::class, ClassE::class], $discovery->get('json-serializable'));
            $this->assertArrayHasKey('fingerprint', require $cacheFile);
        }
    }

    public function test_set_cache_directory_accepts_existing_directory_and_null(): void {
        $cacheDirectory = $this->configureCacheDirectory();
        Discovery::setCacheDirectory($cacheDirectory . '/');
        Discovery::setCacheDirectory(null);

        $this->createDiscovery()->get('no-cache');

        $this->assertDirectoryExists($cacheDirectory);
        $this->assertSame([], glob($cacheDirectory . '/*'));
    }

    private function createDiscovery(): Discovery {
        return new Discovery(
            dirname(__DIR__) . '/Stubs/DiscoveryClasses',
            '\\Tests\\Stubs\\DiscoveryClasses',
        );
    }

    private function configureCacheDirectory(): string {
        $this->cacheDirectory = sys_get_temp_dir() . '/discovery-test-' . bin2hex(random_bytes(8));
        Discovery::setCacheDirectory($this->cacheDirectory);

        return $this->cacheDirectory;
    }
}
