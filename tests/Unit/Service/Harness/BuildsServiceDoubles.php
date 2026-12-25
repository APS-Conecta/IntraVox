<?php
declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service\Harness;

use OCA\IntraVox\Service\Folder\FolderContext;
use OCP\ICache;
use OCP\ICacheFactory;

/**
 * Facade-free service-double helper (COMMIT 0, fase-10 harness split).
 * doubleOrBuild() mocks a class, or builds a real one over recursively-doubled
 * deps when it is final. Lifted verbatim out of BuildsPageService.
 */
trait BuildsServiceDoubles {
    /** A cache over $store; no entry expires by itself. @param array<string, mixed> $store */
    protected function arrayCache(array &$store): ICache {
        $cache = $this->createMock(ICache::class);
        $cache->method('get')->willReturnCallback(static function (string $key) use (&$store): mixed { return $store[$key] ?? null; });
        $cache->method('hasKey')->willReturnCallback(static function (string $key) use (&$store): bool { return isset($store[$key]); });
        $cache->method('set')->willReturnCallback(static function (string $key, mixed $value) use (&$store): bool {
            $store[$key] = $value;
            return true;
        });
        $cache->method('remove')->willReturnCallback(static function (string $key) use (&$store): bool {
            unset($store[$key]);
            return true;
        });
        return $cache;
    }

    /** A factory whose distributed caches all keep their entries in $store. @param array<string, mixed> $store */
    protected function arrayCacheFactory(array &$store): ICacheFactory {
        $factory = $this->createMock(ICacheFactory::class);
        $factory->method('isAvailable')->willReturn(true);
        $factory->method('createDistributed')->willReturn($this->arrayCache($store));
        return $factory;
    }

    /**
     * Mock $class, or — when it is final and therefore not doubleable — build a
     * real one and recurse for its own final dependencies (PageShapeSanitizer
     * takes three final leaf sanitizers).
     */
    protected function doubleOrBuild(string $class): object {
        try {
            return $this->createMock($class);
        } catch (\PHPUnit\Framework\MockObject\Generator\ClassIsFinalException $e) {
            $ctor = (new \ReflectionClass($class))->getConstructor();
            $args = [];
            foreach ($ctor?->getParameters() ?? [] as $param) {
                $pType = $param->getType();
                $name = $pType instanceof \ReflectionNamedType ? $pType->getName() : null;
                if ($name === \Closure::class) {
                    // A final service that keeps a \Closure ctor param (e.g. FolderContext's
                    // optional seam closures): take the default, else a no-op closure. These
                    // are never invoked on the paths a doubled leaf is reached through.
                    $args[] = $param->isDefaultValueAvailable()
                        ? $param->getDefaultValue()
                        : ($param->allowsNull() ? null : static function (): void {});
                } elseif ($name !== null && !$pType->isBuiltin()
                    && (class_exists($name) || interface_exists($name))) {
                    $args[] = $this->doubleOrBuild($name);
                } elseif ($param->isDefaultValueAvailable()) {
                    $args[] = $param->getDefaultValue();
                } else {
                    $args[] = null;
                }
            }
            return new $class(...$args);
        }
    }

    /** A real $class over $given, each where its constructor asks for that type, and doubles elsewhere. */
    protected function buildOver(string $class, object ...$given): object {
        $args = array_map(function (\ReflectionParameter $param) use ($given): object {
            $type = $param->getType()->getName();
            foreach ($given as $object) {
                if ($object instanceof $type) {
                    return $object;
                }
            }
            return $this->doubleOrBuild($type);
        }, (new \ReflectionClass($class))->getConstructor()->getParameters());
        return new $class(...$args);
    }
}
