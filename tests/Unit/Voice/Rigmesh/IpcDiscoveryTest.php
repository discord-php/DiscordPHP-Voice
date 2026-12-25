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

namespace Discord\Tests\Unit\Voice\Rigmesh;

use Discord\Voice\Rigmesh\IpcDiscovery;

it('discovers a valid rigmesh.ipc.v1 state directory and normalizes localhost', function (): void {
    $dir = makeIpcTempDir();

    try {
        $token = str_repeat('ab', 32);
        writeIpcFixture($dir, [
            'schema' => 'rigmesh.ipc.v1',
            'host' => 'localhost',
            'port' => 45123,
            'pid' => 12345,
            'php_version' => '8.6.1',
            'token_file' => 'ipc-token',
        ], $token);

        $discovery = new IpcDiscovery($dir);
        $info = $discovery->discover();

        expect($info)->not->toBeNull()
            ->and($info['host'])->toBe('127.0.0.1')
            ->and($info['port'])->toBe(45123)
            ->and($info['pid'])->toBe(12345)
            ->and($info['token'])->toBe($token)
            ->and($info['php_version'])->toBe('8.6.1');
    } finally {
        removeIpcTempDir($dir);
    }
});

it('rejects non-loopback hosts, bad schema, path traversal, short tokens, and invalid ports/pids', function (array $overrides, string $token): void {
    $dir = makeIpcTempDir();

    try {
        $base = [
            'schema' => 'rigmesh.ipc.v1',
            'host' => '127.0.0.1',
            'port' => 45123,
            'pid' => 12345,
            'token_file' => 'ipc-token',
        ];
        writeIpcFixture($dir, array_merge($base, $overrides), $token);

        expect((new IpcDiscovery($dir))->discover())->toBeNull();
    } finally {
        removeIpcTempDir($dir);
    }
})->with([
    'non-loopback ip' => [['host' => '192.0.2.10'], str_repeat('a', 32)],
    'wrong schema' => [['schema' => 'rigmesh.ipc.v9'], str_repeat('a', 32)],
    'zero port' => [['port' => 0], str_repeat('a', 32)],
    'high port' => [['port' => 70000], str_repeat('a', 32)],
    'zero pid' => [['pid' => 0], str_repeat('a', 32)],
    'path traversal' => [['token_file' => '../secret'], str_repeat('a', 32)],
    'nested token path' => [['token_file' => 'sub/ipc-token'], str_repeat('a', 32)],
    'short token' => [[], 'short'],
]);

it('rejects symlinked state directories, ipc.json, and token files', function (): void {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('POSIX symlink test.');
    }

    $root = makeIpcTempDir();
    $real = $root.'/real';
    $linkDir = $root.'/link';
    mkdir($real, 0750, true);
    $token = str_repeat('cd', 32);
    writeIpcFixture($real, [
        'schema' => 'rigmesh.ipc.v1',
        'host' => '127.0.0.1',
        'port' => 45123,
        'pid' => 12345,
        'token_file' => 'ipc-token',
    ], $token);

    try {
        symlink($real, $linkDir);
        expect((new IpcDiscovery($linkDir))->discover())->toBeNull();

        $dir2 = $root.'/dir2';
        mkdir($dir2, 0750, true);
        symlink($real.'/ipc.json', $dir2.'/ipc.json');
        copy($real.'/ipc-token', $dir2.'/ipc-token');
        expect((new IpcDiscovery($dir2))->discover())->toBeNull();

        $dir3 = $root.'/dir3';
        mkdir($dir3, 0750, true);
        copy($real.'/ipc.json', $dir3.'/ipc.json');
        symlink($real.'/ipc-token', $dir3.'/ipc-token');
        expect((new IpcDiscovery($dir3))->discover())->toBeNull();
    } finally {
        removeIpcTempDir($root);
    }
});

// Helpers

function makeIpcTempDir(): string
{
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dphp-rigmesh-disc-'.bin2hex(random_bytes(4));
    mkdir($dir, 0750, true);

    return $dir;
}

/**
 * @param array<string, mixed> $info
 */
function writeIpcFixture(string $dir, array $info, string $token): void
{
    file_put_contents($dir.DIRECTORY_SEPARATOR.'ipc.json', json_encode($info, JSON_THROW_ON_ERROR));
    file_put_contents($dir.DIRECTORY_SEPARATOR.'ipc-token', $token);
}

function removeIpcTempDir(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }
    $it = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $entry) {
        if ($entry->isDir() && ! $entry->isLink()) {
            @rmdir($entry->getPathname());
        } else {
            @unlink($entry->getPathname());
        }
    }
    @rmdir($dir);
}
