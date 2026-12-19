<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP project.
 *
 * Copyright (c) 2015-2022 David Cole <david.cole1340@gmail.com>
 * Copyright (c) 2020-present Valithor Obsidion <valithor@discordphp.org>
 * Copyright (c) 2025-present Alexandre Candeias (Sky) <sky@discordphp.org>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace Discord\Tests\Unit\Voice;

// The library follows DiscordPHP's rule: classes stay open for extension, so
// internal members are protected rather than private and no class is final.

/**
 * Every class, trait and enum declared under src/, by reflection.
 *
 * @return array<string, array{0: string}>
 */
function visibilityConventionsClasses(): array
{
    $root = dirname(__DIR__, 3).'/src';
    $classes = [];

    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $source = (string) file_get_contents($file->getPathname());
        if (! preg_match('/^namespace\s+([^;]+);/m', $source, $ns)
            || ! preg_match('/^(?:abstract\s+|final\s+|readonly\s+)*(?:class|trait|enum)\s+(\w+)/m', $source, $decl)) {
            continue; // aliases.php, interfaces
        }

        $class = $ns[1].'\\'.$decl[1];
        $classes[$class] = [$class];
    }

    ksort($classes);

    return $classes;
}

it('declares no final classes', function (string $class): void {
    $reflection = new \ReflectionClass($class);
    if ($reflection->isEnum()) {
        expect(true)->toBeTrue(); // PHP makes every enum final.

        return;
    }

    expect($reflection->isFinal())->toBeFalse();
})->with(visibilityConventionsClasses());

it('declares no private properties, methods or constants', function (string $class): void {
    $reflection = new \ReflectionClass($class);
    $private = [];

    foreach ($reflection->getProperties(\ReflectionProperty::IS_PRIVATE) as $property) {
        if ($property->getDeclaringClass()->getName() === $class) {
            $private[] = '$'.$property->getName();
        }
    }
    foreach ($reflection->getMethods(\ReflectionMethod::IS_PRIVATE) as $method) {
        if ($method->getDeclaringClass()->getName() === $class) {
            $private[] = $method->getName().'()';
        }
    }
    foreach ($reflection->getReflectionConstants(\ReflectionClassConstant::IS_PRIVATE) as $constant) {
        if ($constant->getDeclaringClass()->getName() === $class) {
            $private[] = $constant->getName();
        }
    }

    expect($private)->toBe([]);
})->with(visibilityConventionsClasses());
