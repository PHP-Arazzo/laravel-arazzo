<?php

declare(strict_types=1);

namespace PHPArazzo\Laravel\Tests\Architecture;

use ReflectionClass;

use function class_exists;
use function file_get_contents;
use function glob;
use function interface_exists;
use function preg_match_all;
use function str_starts_with;

/**
 * Contract conformance: every class in src/ that `implements` a php-arazzo
 * interface must reference an interface that actually exists, and every
 * `PHPArazzo\Laravel\*` or `Alama\Arazzo\*` class referenced by `use`/type-hint
 * in src/ must exist. php-arazzo is authoritative — laravel-arazzo adapts to
 * it, never the reverse.
 */
it('every implemented interface exists in php-arazzo', function (): void {
    $srcFiles = glob(__DIR__.'/../../../src/**/*.php');

    $missingInterfaces = [];
    $nonInterfaceImplements = [];

    foreach ($srcFiles as $file) {
        $source = file_get_contents($file);
        if ($source === false) {
            continue;
        }

        preg_match_all('/implements\s+([^;{]+)/', $source, $matches);
        foreach ($matches[1] as $implementsList) {
            foreach (explode(',', $implementsList) as $rawInterface) {
                $interface = trim($rawInterface);
                // Strip leading backslash and any trailing comments/whitespace
                $interface = trim(ltrim($interface, '\\'));

                // Skip PHP internal interfaces (ShouldQueue, etc.)
                if (! str_starts_with($interface, 'Alama\\Arazzo\\')) {
                    continue;
                }

                if (! interface_exists($interface)) {
                    $missingInterfaces[] = $interface.' (in '.basename($file).')';
                } elseif (! (new ReflectionClass($interface))->isInterface()) {
                    $nonInterfaceImplements[] = $interface.' (in '.basename($file).')';
                }
            }
        }
    }

    expect($missingInterfaces)->toBeEmpty();
    expect($nonInterfaceImplements)->toBeEmpty();
});

it('every PHPArazzo\Laravel\* and Alama\Arazzo\* class referenced in src/ exists', function (): void {
    $srcFiles = glob(__DIR__.'/../../../src/**/*.php');

    $missingClasses = [];

    foreach ($srcFiles as $file) {
        $source = file_get_contents($file);
        if ($source === false) {
            continue;
        }

        // Check internal PHPArazzo\Laravel\* references
        preg_match_all('/use\s+(PHPArazzo\\\\Laravel\\\\[^;]+);/', $source, $matches);
        foreach ($matches[1] as $class) {
            $class = trim($class);
            if (! class_exists($class) && ! interface_exists($class)) {
                $missingClasses[] = $class.' (in '.basename($file).')';
            }
        }

        // Check external Alama\Arazzo\* references
        preg_match_all('/use\s+(Alama\\\\Arazzo\\\\[^;]+);/', $source, $matches);
        foreach ($matches[1] as $class) {
            $class = trim($class);
            if (! class_exists($class) && ! interface_exists($class)) {
                $missingClasses[] = $class.' (in '.basename($file).')';
            }
        }
    }

    expect($missingClasses)->toBeEmpty();
});
