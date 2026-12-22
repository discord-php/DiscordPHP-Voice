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
use Discord\Parts\Channel\Channel;
use Discord\Voice\Client;
use Discord\Voice\Dave\State;
use Discord\Voice\Exceptions\ClientNotReadyException;
use Discord\Voice\Gateway\WS;
use Discord\Voice\Processes\OpusDecoderInterface;
use Discord\Voice\ReceiveStream;
use Discord\Voice\Rtp\Packet;
use Discord\Voice\Rtp\UDP;
use Discord\Voice\Speaking;
use Discord\Voice\VoiceClient;
use Discord\WebSockets\Op;
use Psr\Log\NullLogger;
use React\ChildProcess\Process;
use React\EventLoop\Loop;
use React\Stream\ThroughStream;

it('opens one connection however often the bot\'s voice state changes', function (): void {
    $vc = makeVcForCallChangesTest();
    $join = ['token' => 'token', 'endpoint' => 'one.discord.media', 'session' => 'session', 'dnsConfig' => '1.1.1.1'];

    $vc->setData($join);
    $vc->setData(['session' => 'session', 'mute' => true]);
    $vc->setData(['session' => 'session', 'mute' => false]);
    expect($vc->starts)->toBe(1);

    $vc->setData(['token' => 'another', 'endpoint' => 'two.discord.media']);
    expect($vc->starts)->toBe(2)
        ->and($vc->endpoint)->toBe('two.discord.media');
});

it('follows a voice server change without leaving the channel', function (): void {
    $vc = makeVcForCallChangesTest();
    $old = connectCallChangesTestVoice($vc);
    $vc->gateway = $old;
    $vc->data = ['token' => 'token', 'endpoint' => 'one.discord.media'];

    $vc->handleVoiceServerChange(['token' => 'another', 'endpoint' => 'two.discord.media:443']);

    expect($vc->starts)->toBe(1)
        ->and($vc->endpoint)->toBe('two.discord.media')
        ->and($vc->userClose)->toBeFalse()
        ->and($vc->reconnecting)->toBeTrue()
        ->and($vc->identifyAfresh)->toBeTrue('a new voice server does not know the old session')
        ->and($vc->udp->closed)->toBeTrue();
});

it('waits when the voice server is gone and no other is picked yet', function (): void {
    $vc = makeVcForCallChangesTest();
    $vc->gateway = connectCallChangesTestVoice($vc);
    $vc->data = ['token' => 'token', 'endpoint' => 'one.discord.media'];

    $vc->handleVoiceServerChange(['token' => 'token', 'endpoint' => null]);
    expect($vc->starts)->toBe(0)
        ->and($vc->udp->closed)->toBeTrue();

    $vc->handleVoiceServerChange(['token' => 'token', 'endpoint' => 'two.discord.media']);
    expect($vc->starts)->toBe(1);
});

it('tells a new session that it is still speaking', function (): void {
    $vc = makeVcForCallChangesTest();
    connectCallChangesTestVoice($vc);
    $vc->playOggStream(new ThroughStream())->then(null, static fn () => null);

    $new = connectCallChangesTestVoice($vc);
    $vc->resendSpeaking();

    expect($new->sent)->toHaveCount(1)
        ->and($new->sent[0]->op)->toBe(Op::VOICE_SPEAKING)
        ->and($new->sent[0]->d['speaking'])->toBe(VoiceClient::MICROPHONE);

    $vc->stop();
});

// ---------------------------------------------------------------------------
// Recording
// ---------------------------------------------------------------------------

it('hears the same people when it records again', function (): void {
    $vc = makeVcForCallChangesTest();
    addCallChangesTestSpeaker($vc, 'someone', 11);
    $vc->setDecoder(makeCallChangesTestDecoder());
    $heard = 0;
    $vc->on('raw', function () use (&$heard): void {
        ++$heard;
    });

    $vc->record();
    $vc->handleAudioData(makeCallChangesTestPacket(11));
    $vc->stopRecording();
    $vc->record();
    $vc->receiveStreams = [11 => new ReceiveStream(keepData: false)];
    $vc->voiceDecoders = [11 => makeCallChangesTestProcess()];
    $vc->handleAudioData(makeCallChangesTestPacket(11));

    expect($heard)->toBe(2);
});

it('leaves a track playing when a recording stops', function (): void {
    $vc = makeVcForCallChangesTest();
    connectCallChangesTestVoice($vc);
    $vc->record();
    $vc->playOggStream(new ThroughStream())->then(null, static fn () => null);

    $vc->stopRecording();

    expect($vc->speaking)->toBe(VoiceClient::MICROPHONE);
    $vc->stop();
});

it('still hears speakers past the decoder process limit', function (): void {
    $vc = makeVcForCallChangesTest();
    for ($ssrc = 1; $ssrc <= 25; ++$ssrc) {
        addCallChangesTestSpeaker($vc, "user-$ssrc", $ssrc);
    }
    addCallChangesTestSpeaker($vc, 'user-26', 26);
    unset($vc->voiceDecoders[26], $vc->receiveStreams[26]);

    $vc->record();
    $vc->setDecoder(makeCallChangesTestDecoder());
    $heard = [];
    $vc->on('channel-pcm', function (string $pcm) use (&$heard): void {
        $heard[] = $pcm;
    });

    $vc->handleAudioData(makeCallChangesTestPacket(26));
    $vc->handleAudioData(makeCallChangesTestPacket(26));

    expect($heard)->toBe(['pcm', 'pcm'])
        ->and($vc->voiceDecoders)->toHaveCount(25);
});

// ---------------------------------------------------------------------------
// Playback
// ---------------------------------------------------------------------------

it('sends five frames of silence each time it stops', function (): void {
    $vc = makeVcForCallChangesTest();
    connectCallChangesTestVoice($vc);

    foreach ([5, 10] as $sent) {
        $vc->playOggStream(new ThroughStream())->then(null, static fn () => null);
        $vc->stop();
        expect($vc->udp->sent)->toBe($sent);
    }
});

it('settles the track once the client is closed, when no other can start', function (): void {
    $vc = makeVcForCallChangesTest();
    connectCallChangesTestVoice($vc);
    $vc->ws = $this->createMock(\Ratchet\Client\WebSocket::class);
    $vc->udp->closed = true; // so that close() has no channel to leave
    $refused = null;

    $vc->playOggStream(new ThroughStream())->then(function () use ($vc, &$refused): void {
        $vc->playOggStream(new ThroughStream())->then(null, function (\Throwable $e) use (&$refused): void {
            $refused = $e;
        });
    });
    // The header has been read, so nothing is waiting on the buffer: only the frame timer is left.
    $vc->buffer = null;

    $vc->close();

    expect($refused)->toBeInstanceOf(ClientNotReadyException::class)
        ->and($vc->speaking)->toBe(VoiceClient::NOT_SPEAKING);
});

it('keeps the RTP timestamp in range over a pause', function (): void {
    $vc = makeVcForCallChangesTest();
    connectCallChangesTestVoice($vc);
    $vc->playOggStream(new ThroughStream())->then(null, static fn () => null);
    $vc->timestamp = 2 ** 32 - 480;

    $vc->pause();
    $vc->unpause();

    expect($vc->timestamp)->toBeGreaterThanOrEqual(480)
        ->and($vc->timestamp)->toBeLessThan(48000);
    $vc->stop();
});

it('ignores raw UDP messages after undeafening', function (): void {
    $vc = makeVcForCallChangesTest();
    connectCallChangesTestVoice($vc);
    $vc->discord = new class extends Discord {
        public function __construct()
        {
        }

        public function send(object|array $data, bool $force = false): void
        {
        }
    };
    $vc->channel = (new \ReflectionClass(Channel::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(Channel::class, 'attributes'))->setValue($vc->channel, ['id' => '100', 'guild_id' => '10']);

    $vc->setMuteDeaf(false, false);

    expect($vc->udp->listeners('message'))->toBeEmpty('the voice gateway already listens, and passes on decrypted packets');
});

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function makeVcForCallChangesTest(): VoiceClient
{
    $discord = (new \ReflectionClass(Discord::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(Discord::class, 'logger'))->setValue($discord, new NullLogger());
    (new \ReflectionProperty(Discord::class, 'loop'))->setValue($discord, Loop::get());

    $class = new class extends Client {
        public function __construct()
        {
        }

        public int $starts = 0;

        public function start(): bool
        {
            ++$this->starts;

            return true;
        }
    };
    $class->discord = $discord;
    $class->data = [];
    $class->users = [];
    $class->clientsConnected = [];
    $class->ready = true;
    $class->ssrc = 1;
    writeCallChangesTestProperty($class, 'speakingStatus', Collection::for(Speaking::class, 'ssrc'));

    return $class;
}

/** Gives the client a new voice gateway and UDP connection, as a reconnect does. */
function connectCallChangesTestVoice(VoiceClient $vc): WS
{
    $ws = new class extends WS {
        /** @var list<mixed> */
        public array $sent = [];

        public function __construct()
        {
        }

        public function send(mixed $data): void
        {
            $this->sent[] = $data;
        }
    };
    $ws->vc = $vc;
    (new \ReflectionProperty(WS::class, 'discord'))->setValue($ws, $vc->discord);
    (new \ReflectionProperty(WS::class, 'daveState'))->setValue($ws, new State());

    $vc->udp = new class extends UDP {
        public int $sent = 0;

        public bool $closed = false;

        public function __construct()
        {
        }

        public function sendBuffer(string $data): void
        {
            ++$this->sent;
        }

        public function close(): void
        {
            $this->closed = true;
        }

        public function isClosed(): bool
        {
            return $this->closed;
        }
    };
    $vc->udp->ws = $ws;

    return $ws;
}

/** Stands in for libopus, which may or may not be installed. */
function makeCallChangesTestDecoder(): OpusDecoderInterface
{
    return new class implements OpusDecoderInterface {
        public function decode($data, int $channels = 2, int $audioRate = 48000): string
        {
            return 'pcm';
        }
    };
}

function makeCallChangesTestPacket(int $ssrc): Packet
{
    $packet = (new \ReflectionClass(Packet::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(Packet::class, 'ssrc'))->setValue($packet, $ssrc);
    (new \ReflectionProperty(Packet::class, 'timestamp'))->setValue($packet, 0);
    $packet->decryptedAudio = str_repeat('a', 40);

    return $packet;
}

function addCallChangesTestSpeaker(VoiceClient $vc, string $userId, int $ssrc): void
{
    $speaking = (new \ReflectionClass(Speaking::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(Speaking::class, 'attributes'))
        ->setValue($speaking, ['ssrc' => $ssrc, 'user_id' => $userId, 'speaking' => 1, 'delay' => 0]);
    $vc->updateSpeakingStatus($speaking);

    $vc->users[$userId] = $userId;
    $vc->clientsConnected[$userId] = $userId;
    $vc->receiveStreams[$ssrc] = new ReceiveStream(keepData: false);
    $vc->voiceDecoders[$ssrc] = makeCallChangesTestProcess();
    $decoders = readCallChangesTestProperty($vc, 'ffiDecoders');
    $decoders[$ssrc] = new \stdClass();
    writeCallChangesTestProperty($vc, 'ffiDecoders', $decoders);
}

/** A process that counts terminate() calls instead of running anything. */
function makeCallChangesTestProcess(): Process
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

function readCallChangesTestProperty(object $object, string $name, string $class = VoiceClient::class): mixed
{
    return (new \ReflectionProperty($class, $name))->getValue($object);
}

function writeCallChangesTestProperty(object $object, string $name, mixed $value): void
{
    (new \ReflectionProperty(VoiceClient::class, $name))->setValue($object, $value);
}
