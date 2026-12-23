<?php

declare(strict_types=1);

namespace Gnango\Tests;

use PHPUnit\Framework\TestCase;

/** The PHP counterpart of the Python import-linter contracts. */
final class ArchitectureTest extends TestCase
{
    private const SERVICES = ['Account', 'Catalog', 'Inventory', 'Marketing', 'Sales'];

    /** @return list<array{string, string}> path and file content */
    private function files(string $glob): array
    {
        $found = [];
        foreach (glob($glob, GLOB_BRACE) ?: [] as $path) {
            $found[] = [$path, (string) file_get_contents($path)];
        }

        return $found;
    }

    /** @return list<string> the namespaces a file imports with `use` */
    private function imports(string $code): array
    {
        preg_match_all('/^use\s+([A-Za-z0-9_\\\\]+)/m', $code, $m);

        return $m[1];
    }

    public function testTheDomainIsFrameworkFree(): void
    {
        foreach (self::SERVICES as $svc) {
            foreach ($this->files(dirname(__DIR__).'/services/'.strtolower($svc).'/src/Domain/*.php') as [$path, $code]) {
                foreach ($this->imports($code) as $use) {
                    $own = 'Gnango\\'.$svc.'\\Domain\\';
                    self::assertTrue(
                        str_starts_with($use, 'Gnango\\Kernel\\') || str_starts_with($use, $own) || str_starts_with($use, 'libphonenumber\\'), // phone numbers: a pure parsing library, no I/O
                        "{$path} imports {$use}: the domain only knows the kernel's plain types",
                    );
                    self::assertStringNotContainsString('Symfony', $use, "{$path} imports {$use}");
                    self::assertStringNotContainsString('Infrastructure', $use, "{$path} imports {$use}");
                    self::assertStringNotContainsString('Interfaces', $use, "{$path} imports {$use}");
                }
            }
        }
    }

    public function testApplicationDoesNotKnowInfrastructureOrHttp(): void
    {
        foreach (self::SERVICES as $svc) {
            foreach ($this->files(dirname(__DIR__).'/services/'.strtolower($svc).'/src/Application/*.php') as [$path, $code]) {
                foreach ($this->imports($code) as $use) {
                    self::assertStringNotContainsString('\\Infrastructure\\', $use, "{$path} imports {$use}");
                    self::assertStringNotContainsString('\\Interfaces\\', $use, "{$path} imports {$use}");
                    self::assertStringNotContainsString('Symfony', $use, "{$path} imports {$use}");
                }
            }
        }
    }

    public function testServicesAreIndependent(): void
    {
        foreach (self::SERVICES as $svc) {
            foreach ($this->files(dirname(__DIR__).'/services/'.strtolower($svc).'/src/{*,*/*,*/*/*}.php') as [$path, $code]) {
                foreach ($this->imports($code) as $use) {
                    foreach (self::SERVICES as $other) {
                        if ($other !== $svc) {
                            self::assertStringStartsNotWith("Gnango\\{$other}\\", $use, "{$path} reaches into {$other}: services talk through events and HTTP");
                        }
                    }
                }
            }
        }
    }

    public function testTheKernelLibraryKnowsNoService(): void
    {
        foreach ($this->files(dirname(__DIR__).'/libs/kernel/src/{*,*/*}.php') as [$path, $code]) {
            foreach ($this->imports($code) as $use) {
                foreach (self::SERVICES as $svc) {
                    self::assertStringStartsNotWith("Gnango\\{$svc}\\", $use, "{$path} imports {$use}");
                }
            }
        }
    }
}
