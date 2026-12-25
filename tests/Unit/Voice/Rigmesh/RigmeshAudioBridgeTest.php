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

use Discord\Voice\Rigmesh\RigmeshAudioBridge;
use Discord\Voice\Rigmesh\RigmeshIpcClient;
use Discord\Voice\VoiceClient;
use React\EventLoop\StreamSelectLoop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

it('pumps outbound PCM frames from read_handler and stops cleanly on stop()', function (): void {
    $loop = new StreamSelectLoop();
    $bridge = new RigmeshAudioBridge(loop: $loop);
    $frame = str_repeat("\x10\x00\x20\x00", 8);
    $received = [];

    $calls = 0;
    $stream = $bridge->createOutboundPcmStream('virt-stream-out', [
        'frame_samples' => 8,
        'interval_seconds' => 0.005,
        'read_handler' => function () use (&$calls, $frame): PromiseInterface {
            $calls++;

            return resolve(['payload' => $calls === 2 ? '' : $frame]);
        },
    ]);

    $stream->on('data', function (string $chunk) use (&$received, $bridge): void {
        $received[] = $chunk;
        if (count($received) >= 3) {
            $bridge->stop();
        }
    });

    $timer = $loop->addTimer(1.0, fn () => $bridge->stop());
    $loop->run();
    $loop->cancelTimer($timer);

    $stats = $bridge->getStats();
    expect($received)->toHaveCount(3)
        ->and($received[0])->toBe($frame)
        ->and($received[1])->toBe(str_repeat("\x00", 32))
        ->and($stats['frames_read'])->toBe(2)
        ->and($stats['silence_pads'])->toBe(1)
        ->and($stats['active_outbound_streams'])->toBe(0);
});

it('forwards inbound PCM with per-user routing, mix-minus, and bounded backpressure drop cap', function (): void {
    $loop = new StreamSelectLoop();
    $writes = [];
    $mixMinusCalls = [];
    /** @var list<Deferred<array<string, mixed>>> $deferreds */
    $deferreds = [];

    $ipc = $this->getMockBuilder(RigmeshIpcClient::class)
        ->disableOriginalConstructor()
        ->onlyMethods(['audioWrite', 'audioMixMinus'])
        ->getMock();

    $ipc->method('audioMixMinus')->willReturnCallback(function (string $bus, ?string $exclude) use (&$mixMinusCalls): PromiseInterface {
        $mixMinusCalls[] = [$bus, $exclude];

        return resolve(['ok' => true]);
    });

    $ipc->method('audioWrite')->willReturnCallback(function (string $deviceId, string $pcm) use (&$writes, &$deferreds): PromiseInterface {
        $writes[] = [$deviceId, strlen($pcm)];
        $d = new Deferred();
        $deferreds[] = $d;

        return $d->promise();
    });

    $bridge = new RigmeshAudioBridge($ipc, $loop);
    $bridge->attachInbound(
        fn (string $userId, int $ssrc): ?string => $userId === 'ignored' ? null : "strip-{$userId}",
        ['mix_minus_bus' => 'B2', 'mix_minus_exclude_strip' => 'VIRT3']
    );

    $bridge->handleInboundPcm('abcd', 'ignored', 1);
    for ($i = 0; $i < 12; $i++) {
        $bridge->handleInboundPcm('abcd', 'user1', 100);
    }

    expect($mixMinusCalls)->toBe([['B2', 'VIRT3']])
        ->and($writes)->toHaveCount(RigmeshAudioBridge::MAX_PENDING_WRITES)
        ->and($bridge->getStats()['frames_dropped'])->toBe(4)
        ->and($bridge->getStats()['pending_writes'])->toBe(RigmeshAudioBridge::MAX_PENDING_WRITES);

    foreach ($deferreds as $d) {
        $d->resolve(['ok' => true]);
    }

    expect($bridge->getStats()['pending_writes'])->toBe(0)
        ->and($bridge->getStats()['frames_written'])->toBe(RigmeshAudioBridge::MAX_PENDING_WRITES);
});

it('attaches and detaches RigmeshAudioBridge on VoiceClient without requiring constructor', function (): void {
    $vc = makeBareVoiceClientForRigmeshTest();
    $loop = new StreamSelectLoop();
    $bridge = new RigmeshAudioBridge(loop: $loop);

    expect($vc->getRigmeshBridge())->toBeNull();
    $vc->setRigmeshBridge($bridge);
    expect($vc->getRigmeshBridge())->toBe($bridge);

    $vc->detachRigmeshBridge();
    expect($vc->getRigmeshBridge())->toBeNull()
        ->and($bridge->getStats()['inbound_attached'])->toBeFalse();
});

// Helpers

function makeBareVoiceClientForRigmeshTest(): VoiceClient
{
    return (new \ReflectionClass(VoiceClient::class))->newInstanceWithoutConstructor();
}
