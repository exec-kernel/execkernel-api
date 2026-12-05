<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Integration;

use Composer\InstalledVersions;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\SessionStore\SessionStatePersistenceSerializer;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class EngineDependencyTest extends TestCase
{
    public function testInstalledEngineMatchesLockedSourceAndDistribution(): void
    {
        $root = dirname(__DIR__, 2);
        $manifest = json_decode(file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $lock = json_decode(file_get_contents($root . '/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
        $packages = array_values(array_filter(
            $lock['packages'],
            static fn (array $package): bool => $package['name'] === 'execkernel/execkernel',
        ));
        self::assertCount(1, $packages);
        $package = $packages[0];
        $reference = $package['source']['reference'];
        self::assertMatchesRegularExpression('/^[a-f0-9]{40}$/D', $reference);
        self::assertSame($reference, $package['dist']['reference']);
        self::assertSame($reference, InstalledVersions::getReference('execkernel/execkernel'));
        self::assertSame($package['version'], InstalledVersions::getPrettyVersion('execkernel/execkernel'));

        $constraint = $manifest['require']['execkernel/execkernel'];
        if (str_contains($constraint, '#')) {
            self::assertSame($package['version'] . '#' . $reference, $constraint);
        }

        $directory = realpath($root . '/vendor/execkernel/execkernel');
        self::assertNotFalse($directory);
        $installed = json_decode(file_get_contents($directory . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach (['name', 'require', 'autoload', 'bin', 'type'] as $field) {
            self::assertEquals($package[$field], $installed[$field], $field);
        }
    }

    public function testEnginePublicTypesResolveFromInstalledComposerPackage(): void
    {
        $directory = realpath(dirname(__DIR__, 2) . '/vendor/execkernel/execkernel');
        self::assertNotFalse($directory);
        foreach ([GraphLoaderInterface::class, ExecKernel::class, SessionStatePersistenceSerializer::class] as $type) {
            $source = (new ReflectionClass($type))->getFileName();
            self::assertIsString($source);
            self::assertStringStartsWith($directory . DIRECTORY_SEPARATOR, realpath($source));
        }
    }
}
