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
use Discord\Voice\Rigmesh\RigmeshVoiceOffload;
use Discord\Voice\VoiceClient;
use Psr\Log\AbstractLogger;
use React\EventLoop\StreamSelectLoop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

it('validates TTS/transcode bounds and format allowlists', function (): void {
    $offload = new RigmeshVoiceOffload(loop: new StreamSelectLoop());

    $emptyTts = null;
    $offload->synthesizeTts('   ')->then(null, function (\Throwable $e) use (&$emptyTts): void {
        $emptyTts = $e;
    });
    expect($emptyTts)->toBeInstanceOf(\InvalidArgumentException::class);

    $longTts = null;
    $offload->synthesizeTts(str_repeat('x', 2049))->then(null, function (\Throwable $e) use (&$longTts): void {
        $longTts = $e;
    });
    expect($longTts)->toBeInstanceOf(\InvalidArgumentException::class);

    $badFmt = null;
    $offload->transcode('pcm', 'mp3')->then(null, function (\Throwable $e) use (&$badFmt): void {
        $badFmt = $e;
    });
    expect($badFmt)->toBeInstanceOf(\InvalidArgumentException::class);

    $huge = null;
    $offload->transcode(str_repeat('a', RigmeshVoiceOffload::MAX_AUDIO_INPUT_BYTES + 1), 'ogg')->then(null, function (\Throwable $e) use (&$huge): void {
        $huge = $e;
    });
    expect($huge)->toBeInstanceOf(\InvalidArgumentException::class);
});

it('clamps timeout <= 1.5s, falls back on timeout, and never logs speech text or audio bytes', function (): void {
    $loop = new StreamSelectLoop();
    $records = [];
    $logger = new class($records) extends AbstractLogger {
        /** @var list<array{level: string, message: string, context: array<mixed>}> */
        public array $ref;

        /** @param list<array{level: string, message: string, context: array<mixed>}> $records */
        public function __construct(array &$records)
        {
            $this->ref = &$records;
        }

        public function log($level, string|\Stringable $message, array $context = []): void
        {
            $this->ref[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
        }
    };

    $capturedTimeout = null;
    $offload = new RigmeshVoiceOffload(
        transport: function (string $op, array $payload) use (&$capturedTimeout): PromiseInterface {
            $capturedTimeout = $payload['timeout_seconds'];

            return (new Deferred())->promise();
        },
        loop: $loop,
        logger: $logger,
        defaultTimeoutSeconds: 10.0
    );

    $secretText = 'PRIVATE_SPOKEN_SECRET_PHRASE';
    $result = null;
    $offload->synthesizeTts($secretText, ['timeout_seconds' => 0.02])->then(function (array $r) use (&$result, $loop): void {
        $result = $r;
        $loop->stop();
    });

    $loop->run();

    expect($capturedTimeout)->toBe(0.02)
        ->and($result['ok'] ?? true)->toBeFalse()
        ->and($result['fallback'] ?? false)->toBeTrue()
        ->and($result['reason'] ?? null)->toBe('mesh_timeout');

    $serializedLogs = json_encode($records, JSON_THROW_ON_ERROR);
    expect($serializedLogs)->not->toContain($secretText)
        ->and($serializedLogs)->toContain('text_chars');

    $clamped = null;
    $offload2 = new RigmeshVoiceOffload(
        transport: function (string $op, array $payload) use (&$clamped): array {
            $clamped = $payload['timeout_seconds'];

            return ['ok' => true, 'audio_bytes' => 'OggS-data', 'format' => 'ogg'];
        },
        loop: new StreamSelectLoop(),
        defaultTimeoutSeconds: 99.0
    );
    $res2 = null;
    $offload2->synthesizeTts('hello')->then(function (array $r) use (&$res2): void {
        $res2 = $r;
    });
    expect($clamped)->toBe(RigmeshVoiceOffload::MAX_FIRST_CHUNK_TIMEOUT_SECONDS)
        ->and($res2['ok'] ?? false)->toBeTrue();
});

it('supports playTts Ogg direct playback, local fallback, playFileWithOffload fallback, and duck-typed bridge', function (): void {
    $loop = new StreamSelectLoop();
    $oggPlayed = '';
    $filePlayed = '';

    $vc = $this->getMockBuilder(VoiceClient::class)
        ->disableOriginalConstructor()
        ->onlyMethods(['playOggStream', 'playFile'])
        ->getMock();

    $vc->method('playOggStream')->willReturnCallback(function ($stream) use (&$oggPlayed): PromiseInterface {
        $oggPlayed = is_resource($stream) ? (string) stream_get_contents($stream) : '';

        return resolve('played-ogg');
    });
    $vc->method('playFile')->willReturnCallback(function (string $path) use (&$filePlayed): PromiseInterface {
        $filePlayed = $path;

        return resolve('played-file');
    });

    $bridge = new class {
        public function synthesizeTts(string $text, array $options = []): PromiseInterface
        {
            return resolve(['ok' => true, 'audio_bytes' => 'OggS-mock', 'format' => 'ogg', 'provenance' => 'simulated']);
        }

        public function transcode(string $inputBytes, string $targetFormat, array $options = []): PromiseInterface
        {
            return resolve(['ok' => false, 'fallback' => true, 'reason' => 'mesh_offline']);
        }
    };

    $offload = new RigmeshVoiceOffload(bridge: $bridge, loop: $loop);

    $ttsOut = null;
    $offload->playTts($vc, 'hi')->then(function (mixed $v) use (&$ttsOut): void {
        $ttsOut = $v;
    });
    expect($ttsOut)->toBe('played-ogg')
        ->and($oggPlayed)->toBe('OggS-mock');

    $tmpFile = tempnam(sys_get_temp_dir(), 'dphp-rm-file-');
    file_put_contents($tmpFile, 'fake-mp3-bytes');
    try {
        $fileOut = null;
        $offload->playFileWithOffload($vc, $tmpFile)->then(function (mixed $v) use (&$fileOut): void {
            $fileOut = $v;
        });
        expect($fileOut)->toBe('played-file')
            ->and($filePlayed)->toBe($tmpFile);
    } finally {
        @unlink($tmpFile);
    }

    $offline = new RigmeshVoiceOffload(loop: $loop);
    $fallbackCalled = false;
    $offline->playTts($vc, 'hi', [], function () use (&$fallbackCalled): string {
        $fallbackCalled = true;

        return 'local-tts';
    });
    expect($fallbackCalled)->toBeTrue();

    $rejected = null;
    $offline->playTts($vc, 'hi')->then(null, function (\Throwable $e) use (&$rejected): void {
        $rejected = $e;
    });
    expect($rejected)->toBeInstanceOf(RigmeshNotAvailableException::class);
});
