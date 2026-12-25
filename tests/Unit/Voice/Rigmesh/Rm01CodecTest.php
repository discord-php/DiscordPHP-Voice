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

use Discord\Voice\Rigmesh\Rm01Codec;

it('round-trips JSON header and binary payload with chunked streaming drain', function (): void {
    $codec = new Rm01Codec();
    $payload = "\x00\x01\x7f\x80\xff".random_bytes(64);
    $encoded1 = $codec->encode(['op' => 'audio-write', 'device_id' => 'virt/system'], $payload);
    $encoded2 = $codec->encode(['op' => 'status'], '');

    expect(substr($encoded1, 0, 4))->toBe('RM01')
        ->and($encoded1)->toContain('virt/system');

    $combined = $encoded1.$encoded2;
    $buffer = substr($combined, 0, 7);
    expect($codec->drain($buffer))->toBe([]);

    $buffer .= substr($combined, 7, 25);
    expect($codec->drain($buffer))->toBe([]);

    $buffer .= substr($combined, 32);
    $frames = $codec->drain($buffer);

    expect($buffer)->toBe('')
        ->and($frames)->toHaveCount(2)
        ->and($frames[0]['header'])->toBe(['op' => 'audio-write', 'device_id' => 'virt/system'])
        ->and($frames[0]['payload'])->toBe($payload)
        ->and($frames[1]['header'])->toBe(['op' => 'status'])
        ->and($frames[1]['payload'])->toBe('');
});

it('rejects invalid frame magic, oversized headers/payloads, and trailing bytes', function (): void {
    $codec = new Rm01Codec(maxHeaderBytes: 64, maxPayloadBytes: 16);

    expect(fn () => new Rm01Codec(0, 16))->toThrow(\InvalidArgumentException::class)
        ->and(fn () => $codec->encode(['big' => str_repeat('a', 80)]))->toThrow(\InvalidArgumentException::class)
        ->and(fn () => $codec->encode(['op' => 'x'], str_repeat('b', 17)))->toThrow(\InvalidArgumentException::class);

    $badMagic = 'RM02'.pack('NN', 2, 0).'{}';
    expect(fn () => $codec->drain($badMagic))->toThrow(\RuntimeException::class, 'magic');

    $badHeaderLen = 'RM01'.pack('NN', 0, 0);
    expect(fn () => $codec->drain($badHeaderLen))->toThrow(\RuntimeException::class, 'header length');

    $badJson = 'RM01'.pack('NN', 3, 0).'abc';
    expect(fn () => $codec->drain($badJson))->toThrow(\RuntimeException::class, 'Malformed JSON');

    $nonArray = 'RM01'.pack('NN', 5, 0).'"str"';
    expect(fn () => $codec->drain($nonArray))->toThrow(\RuntimeException::class, 'JSON object');

    $singlePlusExtra = $codec->encode(['op' => 'ping']).'x';
    expect(fn () => $codec->decodeSingle($singlePlusExtra))->toThrow(\RuntimeException::class, 'exactly one');
});
