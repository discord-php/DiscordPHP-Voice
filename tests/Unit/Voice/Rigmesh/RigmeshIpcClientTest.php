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

use Discord\Voice\Exceptions\Libraries\RigmeshNotAvailableException;
use Discord\Voice\Rigmesh\IpcDiscovery;
use Discord\Voice\Rigmesh\RigmeshIpcClient;
use Discord\Voice\Rigmesh\Rm01Codec;
use React\EventLoop\StreamSelectLoop;
use React\Socket\ConnectionInterface;
use React\Socket\TcpServer;

it('redacts the auth token in getEndpointInfo and rejects missing IPC cleanly', function (): void {
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dphp-rigmesh-cli-'.bin2hex(random_bytes(4));
    mkdir($dir, 0750, true);
    $loop = new StreamSelectLoop();

    try {
        $client = new RigmeshIpcClient(new IpcDiscovery($dir), $loop);
        expect($client->isAvailable())->toBeFalse()
            ->and($client->getEndpointInfo())->toBeNull();

        $caught = null;
        $client->status()->then(null, function (\Throwable $e) use (&$caught): void {
            $caught = $e;
        });
        expect($caught)->toBeInstanceOf(RigmeshNotAvailableException::class);

        $token = str_repeat('ef', 32);
        file_put_contents($dir.'/ipc.json', json_encode([
            'schema' => 'rigmesh.ipc.v1',
            'host' => '127.0.0.1',
            'port' => 45199,
            'pid' => 42,
            'php_version' => '8.6.1',
            'token_file' => 'ipc-token',
        ]));
        file_put_contents($dir.'/ipc-token', $token);

        $info = $client->getEndpointInfo();
        expect($client->isAvailable())->toBeTrue()
            ->and($info)->toBe([
                'schema' => 'rigmesh.ipc.v1',
                'host' => '127.0.0.1',
                'port' => 45199,
                'pid' => 42,
                'php_version' => '8.6.1',
            ])
            ->and($info)->not->toHaveKey('token');
    } finally {
        @unlink($dir.'/ipc.json');
        @unlink($dir.'/ipc-token');
        @rmdir($dir);
    }
});

it('round-trips binary PCM audio-write/audio-read and control ops over loopback RM01 TCP', function (): void {
    $loop = new StreamSelectLoop();
    $codec = new Rm01Codec();
    $token = bin2hex(random_bytes(32));
    $storedPcm = '';
    $receivedOps = [];

    $server = new TcpServer('127.0.0.1:0', $loop);
    $server->on('connection', function (ConnectionInterface $conn) use ($codec, $token, &$storedPcm, &$receivedOps): void {
        $buf = '';
        $conn->on('data', function (string $chunk) use ($conn, $codec, $token, &$buf, &$storedPcm, &$receivedOps): void {
            $buf .= $chunk;
            foreach ($codec->drain($buf) as $frame) {
                $h = $frame['header'];
                if (($h['token'] ?? '') !== $token) {
                    $conn->write($codec->encode(['error' => 'Unauthorized']));
                    $conn->end();

                    return;
                }
                $op = (string) ($h['op'] ?? '');
                $receivedOps[] = $op;
                if ($op === 'audio-write') {
                    $storedPcm = $frame['payload'];
                    $conn->write($codec->encode(['ok' => true, 'written_bytes' => strlen($storedPcm)]));
                } elseif ($op === 'audio-read') {
                    $conn->write($codec->encode([
                        'ok' => true,
                        'device_id' => $h['device_id'] ?? '',
                        'frame_count' => $h['frame_count'] ?? 0,
                    ], $storedPcm));
                } elseif ($op === 'audio-mix-minus') {
                    $conn->write($codec->encode(['ok' => true, 'bus_id' => $h['bus_id'], 'exclude' => $h['exclude_strip_id']]));
                } else {
                    $conn->write($codec->encode(['error' => 'Unknown op']));
                }
                $conn->end();
            }
        });
    });

    $port = (int) parse_url((string) $server->getAddress(), PHP_URL_PORT);
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dphp-rigmesh-ipc-'.bin2hex(random_bytes(4));
    mkdir($dir, 0750, true);
    file_put_contents($dir.'/ipc.json', json_encode([
        'schema' => 'rigmesh.ipc.v1',
        'host' => '127.0.0.1',
        'port' => $port,
        'pid' => getmypid() ?: 1,
        'token_file' => 'ipc-token',
    ]));
    file_put_contents($dir.'/ipc-token', $token);

    $pcm = random_bytes(128);
    $writeRes = null;
    $readRes = null;
    $mmRes = null;
    $badOpError = null;
    $serverError = null;

    try {
        $client = new RigmeshIpcClient(new IpcDiscovery($dir), $loop);
        $client->audioWrite('virt-chat', $pcm)->then(function (array $r) use (&$writeRes, $client, &$readRes, &$mmRes, &$serverError, $loop): void {
            $writeRes = $r;
            $client->audioRead('virt-chat', 32)->then(function (array $rr) use (&$readRes, $client, &$mmRes, &$serverError, $loop): void {
                $readRes = $rr;
                $client->audioMixMinus('B2', 'VIRT3')->then(function (array $mr) use (&$mmRes, $client, &$serverError, $loop): void {
                    $mmRes = $mr;
                    $client->request('unknown-op')->then(null, function (\Throwable $e) use (&$serverError, $loop): void {
                        $serverError = $e;
                        $loop->stop();
                    });
                });
            });
        });

        $client->request('BAD OP!')->then(null, function (\Throwable $e) use (&$badOpError): void {
            $badOpError = $e;
        });

        $timer = $loop->addTimer(3.0, fn () => $loop->stop());
        $loop->run();
        $loop->cancelTimer($timer);

        expect($writeRes['ok'] ?? false)->toBeTrue()
            ->and($writeRes['written_bytes'] ?? 0)->toBe(128)
            ->and($readRes['payload'] ?? null)->toBe($pcm)
            ->and($mmRes['exclude'] ?? null)->toBe('VIRT3')
            ->and($badOpError)->toBeInstanceOf(\InvalidArgumentException::class)
            ->and($serverError)->toBeInstanceOf(\RuntimeException::class)
            ->and($serverError?->getMessage())->toBe('Unknown op')
            ->and($receivedOps)->toBe(['audio-write', 'audio-read', 'audio-mix-minus', 'unknown-op']);
    } finally {
        $server->close();
        @unlink($dir.'/ipc.json');
        @unlink($dir.'/ipc-token');
        @rmdir($dir);
    }
});
