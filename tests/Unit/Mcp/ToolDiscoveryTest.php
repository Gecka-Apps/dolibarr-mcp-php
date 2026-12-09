<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Mcp\Servers\DolibarrServer;
use App\Mcp\Tools\DolibarrTool;

it('finds the tools of the domain folders, in a stable order', function () {
    $classes = DolibarrServer::toolClasses();
    $byPath = $classes;
    usort($byPath, fn(string $a, string $b): int => strcmp(str_replace('\\', '/', $a), str_replace('\\', '/', $b)));

    expect($classes)->not->toBe([])
        ->each->toStartWith('App\\Mcp\\Tools\\')
        ->and($classes)->not->toContain(DolibarrTool::class)
        ->and($classes)->toBe($byPath);

    foreach ($classes as $class) {
        expect(is_subclass_of($class, DolibarrTool::class))->toBeTrue()
            ->and(substr_count($class, '\\'))->toBe(4);
    }
});

it('declares in each domain file the class its path names', function () {
    $files = glob(app_path('Mcp/Tools/*/*.php')) ?: [];

    foreach ($files as $file) {
        $class = 'App\\Mcp\\Tools\\' . basename(dirname($file)) . '\\' . basename($file, '.php');

        expect(class_exists($class) || interface_exists($class) || trait_exists($class))
            ->toBeTrue("{$file} does not declare {$class}.");
    }
});

it('gives every tool its own name', function () {
    $names = array_map(fn(string $class): string => app($class)->name(), DolibarrServer::toolClasses());

    expect(array_diff_assoc($names, array_unique($names)))->toBe([]);
});
