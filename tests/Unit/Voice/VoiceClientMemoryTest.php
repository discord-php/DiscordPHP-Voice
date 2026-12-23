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

use Discord\Discord;
use Discord\Helpers\Collection;
use Discord\Voice\Client;
use Discord\Voice\Dave\MediaCryptoService;
use Discord\Voice\Dave\State;
use Discord\Voice\Gateway\WS;
use Discord\Voice\ReceiveStream;
use Discord\Voice\RecieveStream;
use Discord\Voice\Recording\WavWriter;
use Discord\Voice\Rtp\UDP;
use Discord\Voice\Speaking;
use Discord\Voice\VoiceClient;
use Discord\WebSockets\Op;
use Discord\WebSockets\Payload;
use Psr\Log\NullLogger;
use React\ChildProcess\Process;
use React\EventLoop\Loop;
use React\Stream\ThroughStream;

// ---------------------------------------------------------------------------
// Received audio
// ---------------------------------------------------------------------------

it('emits audio without keeping it when told not to', function (): void {
    $stream = new ReceiveStream(keepData: false);
    $heard = '';
    $stream->on('pcm', function (string $pcm) use (&$heard): void {
        $heard .= $pcm;
    });
    $stream->on('opus', function (string $opus) use (&$heard): void {
        $heard .= $opus;
    });

    $stream->writePCM('pcm');
    $stream->writeOpus('opus');

    expect($heard)->toBe('pcmopus')
        ->and(readMemoryTestProperty($stream, 'pcmData', RecieveStream::class))->toBe('')
        ->and(readMemoryTestProperty($stream, 'opusData', RecieveStream::class))->toBe('');
});

it('still keeps audio in a subclass whose constructor does not call the parent', function (): void {
    $stream = new class extends ReceiveStream {
        public function __construct()
        {
        }
    };

    $stream->writePCM('pcm');

    expect(readMemoryTestProperty($stream, 'pcmData', RecieveStream::class))->toBe('pcm');
});

// ---------------------------------------------------------------------------
// Users leaving
// ---------------------------------------------------------------------------

it('forgets a user who disconnects and leaves the others alone', function (): void {
    $vc = makeVcForMemoryTest();
    addMemoryTestSpeaker($vc, 'leaving', 11);
    addMemoryTestSpeaker($vc, 'staying', 22);
    $ws = connectMemoryTestVoice($vc);

    (new \ReflectionMethod(WS::class, 'handleClientDisconnect'))
        ->invoke($ws, new Payload(Op::VOICE_CLIENT_DISCONNECT, ['user_id' => 'leaving']));

    expect(array_keys($vc->users))->toBe(['staying'])
        ->and(array_keys($vc->voiceDecoders))->toBe([22])
        ->and(array_keys($vc->receiveStreams))->toBe([22])
        ->and(readMemoryTestProperty($vc, 'ssrcToUserId'))->toBe([22 => 'staying'])
        ->and(array_keys(readMemoryTestProperty($vc, 'ffiDecoders')))->toBe([22])
        ->and($vc->getReceiveStream('leaving'))->toBeNull()
        ->and($vc->getReceiveStream('staying'))->toBeInstanceOf(ReceiveStream::class)
        ->and(count(readMemoryTestProperty($vc, 'speakingStatus')))->toBe(1);
});

it('closes the receive stream of a user who left once their decoder has finished', function (): void {
    $vc = makeVcForMemoryTest();
    addMemoryTestSpeaker($vc, 'leaving', 11);
    $stream = $vc->receiveStreams[11];
    $decoder = $vc->voiceDecoders[11];
    $ended = false;
    $stream->on('end', function () use (&$ended): void {
        $ended = true;
    });

    $vc->forgetUser('leaving');

    expect($decoder->stdin->isWritable())->toBeFalse('the decoder is told there is no more input')
        ->and($ended)->toBeFalse('its last output has not arrived yet');

    $decoder->stdout->close();

    expect($ended)->toBeTrue();
});

it('keeps the receive stream of a user who left while they are being recorded to a file', function (): void {
    $vc = makeVcForMemoryTest();
    addMemoryTestSpeaker($vc, 'leaving', 11);
    $writer = (new \ReflectionClass(WavWriter::class))->newInstanceWithoutConstructor();
    writeMemoryTestProperty($vc, 'recordingWriters', [11 => $writer]);

    $vc->forgetUser('leaving');

    expect(array_keys($vc->receiveStreams))->toBe([11])
        ->and($vc->receiveStreams[11]->isReadable())->toBeTrue()
        ->and($vc->voiceDecoders)->toBeEmpty();

    writeMemoryTestProperty($vc, 'recordingWriters', []);
});

it('ignores a user it never heard from', function (): void {
    $vc = makeVcForMemoryTest();
    addMemoryTestSpeaker($vc, 'staying', 22);

    $vc->forgetUser('unknown');

    expect(array_keys($vc->receiveStreams))->toBe([22]);
});

// ---------------------------------------------------------------------------
// Playback
// ---------------------------------------------------------------------------

it('does not let a stopped track write into the next one', function (): void {
    $vc = makeVcForMemoryTest();
    connectMemoryTestVoice($vc);
    $old = new ThroughStream();
    $new = new ThroughStream();

    $vc->playOggStream($old)->then(null, static fn () => null);
    $first = $vc->buffer;
    $vc->stop();
    $vc->playOggStream($new)->then(null, static fn () => null);
    $second = $vc->buffer;

    $old->write('late');
    $old->end();

    expect($second)->not->toBe($first)
        ->and(readMemoryTestProperty($second, 'buffer', $second::class))->toBe('')
        ->and($second->isWritable())->toBeTrue('the old track ending must not end the new one');

    $vc->stop();
});

it('stops the ffmpeg process it started when playback stops', function (): void {
    $vc = makeVcForMemoryTest();
    connectMemoryTestVoice($vc);
    $process = makeMemoryTestProcess();
    writeMemoryTestProperty($vc, 'playbackProcess', $process);

    $vc->playOggStream($process)->then(null, static fn () => null);
    $vc->stop();

    expect($process->terminated)->toBe(1)
        ->and($process->stdin->isWritable())->toBeFalse()
        ->and($process->stdout->isReadable())->toBeFalse()
        ->and(readMemoryTestProperty($vc, 'playbackProcess'))->toBeNull();
});

it('leaves a process the caller passed in running', function (): void {
    $vc = makeVcForMemoryTest();
    connectMemoryTestVoice($vc);
    $process = makeMemoryTestProcess();

    $vc->playOggStream($process)->then(null, static fn () => null);
    $vc->stop();

    expect($process->terminated)->toBe(0)
        ->and($process->stdout->isReadable())->toBeTrue();
});

it('settles the promise of a track that is stopped between two packets', function (string $play): void {
    $vc = makeVcForMemoryTest();
    connectMemoryTestVoice($vc);
    $settled = 0;
    $next = null;

    $vc->{$play}(new ThroughStream())->then(function () use ($vc, &$settled, &$next): void {
        $settled++;
        $next = $vc->playOggStream(new ThroughStream());
        $next->then(null, static fn () => null);
    });
    // The header has been read, so nothing is waiting on the buffer: only the frame timer is left.
    $vc->buffer = null;
    (new \ReflectionMethod($vc, 'scheduleFirstFrame'))->invoke($vc, static fn () => null);

    $vc->stop();

    expect($settled)->toBe(1)
        ->and($next)->not->toBeNull()
        ->and($vc->speaking)->toBe(VoiceClient::MICROPHONE, 'the next track must survive the stop');

    $vc->stop();
})->with(['playOggStream', 'playDCAStream']);

// ---------------------------------------------------------------------------
// Reconnecting
// ---------------------------------------------------------------------------

it('does not add listeners each time it boots again', function (): void {
    $vc = makeVcForMemoryTest();
    $mine = 0;
    $vc->on('close', function () use (&$mine): void {
        ++$mine;
    });

    for ($i = 0; $i < 5; ++$i) {
        expect($vc->boot())->toBeTrue();
    }

    expect($vc->listeners('ready'))->toHaveCount(1)
        ->and($vc->listeners('error'))->toHaveCount(1)
        ->and($vc->listeners('close'))->toHaveCount(2, 'the library listener and the one added by the bot');
});

it('uses the DAVE state of the current voice connection', function (): void {
    $vc = makeVcForMemoryTest();
    $getMediaCrypto = new \ReflectionMethod(VoiceClient::class, 'getMediaCrypto');

    $first = connectMemoryTestVoice($vc);
    $crypto = $getMediaCrypto->invoke($vc);
    expect($getMediaCrypto->invoke($vc))->toBe($crypto);

    $second = connectMemoryTestVoice($vc);
    $renewed = $getMediaCrypto->invoke($vc);

    expect($renewed)->not->toBe($crypto)
        ->and(readMemoryTestProperty($crypto, 'state', MediaCryptoService::class))->toBe($first->getDaveState())
        ->and(readMemoryTestProperty($renewed, 'state', MediaCryptoService::class))->toBe($second->getDaveState());
});

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function makeVcForMemoryTest(): VoiceClient
{
    $discord = (new \ReflectionClass(Discord::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(Discord::class, 'logger'))->setValue($discord, new NullLogger());
    (new \ReflectionProperty(Discord::class, 'loop'))->setValue($discord, Loop::get());

    $class = new class extends Client {
        public function __construct()
        {
        }

        public function start(): bool
        {
            return true;
        }
    };
    $class->discord = $discord;
    $class->users = [];
    $class->clientsConnected = [];
    $class->ready = true;
    $class->ssrc = 1;
    writeMemoryTestProperty($class, 'speakingStatus', Collection::for(Speaking::class, 'ssrc'));

    return $class;
}

/** Gives the client a new voice gateway and UDP connection, as a reconnect does. */
function connectMemoryTestVoice(VoiceClient $vc): WS
{
    $ws = new class extends WS {
        public function __construct()
        {
        }

        public function send(mixed $data): void
        {
        }
    };
    $ws->vc = $vc;
    (new \ReflectionProperty(WS::class, 'discord'))->setValue($ws, $vc->discord);
    (new \ReflectionProperty(WS::class, 'daveState'))->setValue($ws, new State());

    $vc->udp = new class extends UDP {
        public function __construct()
        {
        }

        public function insertSilence(): void
        {
        }

        public function sendBuffer(string $data): void
        {
        }
    };
    $vc->udp->ws = $ws;

    return $ws;
}

function addMemoryTestSpeaker(VoiceClient $vc, string $userId, int $ssrc): void
{
    $speaking = (new \ReflectionClass(Speaking::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(Speaking::class, 'attributes'))
        ->setValue($speaking, ['ssrc' => $ssrc, 'user_id' => $userId, 'speaking' => 1, 'delay' => 0]);
    $vc->updateSpeakingStatus($speaking);

    $vc->users[$userId] = $userId;
    $vc->clientsConnected[$userId] = $userId;
    $vc->receiveStreams[$ssrc] = new ReceiveStream(keepData: false);
    $vc->voiceDecoders[$ssrc] = makeMemoryTestProcess();
    $decoders = readMemoryTestProperty($vc, 'ffiDecoders');
    $decoders[$ssrc] = new \stdClass();
    writeMemoryTestProperty($vc, 'ffiDecoders', $decoders);
}

/** A process that counts terminate() calls instead of running anything. */
function makeMemoryTestProcess(): Process
{
    return new class extends Process {
        public int $terminated = 0;

        public function __construct()
        {
            $this->stdin = new ThroughStream();
            $this->stdout = new ThroughStream();
            $this->stderr = new ThroughStream();
        }

        public function isRunning(): bool
        {
            return $this->terminated === 0;
        }

        public function terminate($signal = null): bool
        {
            ++$this->terminated;

            return true;
        }
    };
}

function readMemoryTestProperty(object $object, string $name, string $class = VoiceClient::class): mixed
{
    return (new \ReflectionProperty($class, $name))->getValue($object);
}

function writeMemoryTestProperty(object $object, string $name, mixed $value): void
{
    (new \ReflectionProperty(VoiceClient::class, $name))->setValue($object, $value);
}
