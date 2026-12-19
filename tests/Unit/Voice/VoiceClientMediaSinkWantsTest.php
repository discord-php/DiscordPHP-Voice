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

use Discord\Voice\Gateway\WS;
use Discord\Voice\Rtp\UDP;
use Discord\Voice\VoiceClient;

it('sends media sink wants as opcode 15 keyed by SSRC with an any default', function (): void {
    $sent = [];
    $vc = makeVoiceClientForMediaSinkWantsTest($this->getMockBuilder(\Ratchet\Client\WebSocket::class), $sent);

    $vc->setMediaSinkWants([2 => 0, 7 => 100], 100);

    expect($sent)->toHaveCount(1);
    $decoded = json_decode($sent[0], true);
    expect($decoded['op'])->toBe(15);
    expect($decoded['d'])->toBe(['any' => 100, '2' => 0, '7' => 100]);
    expect($sent[0])->toContain('"d":{"any":100,"2":0,"7":100}');
});

it('can receive only the listed SSRCs', function (): void {
    $sent = [];
    $vc = makeVoiceClientForMediaSinkWantsTest($this->getMockBuilder(\Ratchet\Client\WebSocket::class), $sent);

    $vc->setMediaSinkWants([2 => 100], 0);

    expect(json_decode($sent[0], true)['d'])->toBe(['any' => 0, '2' => 100]);
});

it('resets to receiving everyone with no arguments', function (): void {
    $sent = [];
    $vc = makeVoiceClientForMediaSinkWantsTest($this->getMockBuilder(\Ratchet\Client\WebSocket::class), $sent);

    $vc->setMediaSinkWants();

    expect($sent[0])->toContain('"d":{"any":100}');
});

it('rejects values outside 0 to 100 and keys that are not SSRCs without sending', function (array $wants, int $any): void {
    $sent = [];
    $vc = makeVoiceClientForMediaSinkWantsTest($this->getMockBuilder(\Ratchet\Client\WebSocket::class), $sent);

    expect(fn () => $vc->setMediaSinkWants($wants, $any))->toThrow(\InvalidArgumentException::class);
    expect($sent)->toBeEmpty();
})->with([
    'value above 100' => [[2 => 101], 100],
    'negative value' => [[2 => -1], 100],
    'any above 100' => [[], 101],
    'user id string key' => [['abc' => 0], 100],
    'non-integer value' => [[2 => '50'], 100],
]);

it('refuses to send media sink wants before the client is ready', function (): void {
    $sent = [];
    $vc = makeVoiceClientForMediaSinkWantsTest($this->getMockBuilder(\Ratchet\Client\WebSocket::class), $sent);
    $vc->ready = false;

    expect(fn () => $vc->setMediaSinkWants())->toThrow(\RuntimeException::class);
    expect($sent)->toBeEmpty();
});

it('routes opcode 15 from the server to handleAny', function (): void {
    expect(WS::VOICE_OP_HANDLERS[WS::OP_MEDIA_SINK_WANTS])->toBe('handleAny');
});

// Helpers

function makeVoiceClientForMediaSinkWantsTest(\PHPUnit\Framework\MockObject\MockBuilder $socketBuilder, array &$sent): VoiceClient
{
    $ws = (new \ReflectionClass(WS::class))->newInstanceWithoutConstructor();

    $socket = $socketBuilder
        ->disableOriginalConstructor()
        ->onlyMethods(['send'])
        ->getMock();
    $socket->method('send')->willReturnCallback(function (string $raw) use (&$sent): void {
        $sent[] = $raw;
    });

    $socketProp = new \ReflectionProperty(WS::class, 'socket');
    $socketProp->setValue($ws, $socket);

    $udp = (new \ReflectionClass(UDP::class))->newInstanceWithoutConstructor();
    $wsProp = new \ReflectionProperty(UDP::class, 'ws');
    $wsProp->setValue($udp, $ws);

    $vc = (new \ReflectionClass(VoiceClient::class))->newInstanceWithoutConstructor();
    $vc->ready = true;
    $vc->udp = $udp;

    return $vc;
}
