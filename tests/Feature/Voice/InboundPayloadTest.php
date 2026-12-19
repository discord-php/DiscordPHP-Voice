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

namespace Discord\Tests\Feature\Voice;

use Discord\Discord;
use Discord\Factory\Factory;
use Discord\Factory\SocketFactory;
use Discord\Http\Http;
use Discord\Parts\Channel\Channel;
use Discord\Parts\Voice\UserConnected;
use Discord\Voice\Client;
use Discord\Voice\Dave\Runtime;
use Discord\Voice\Dave\State;
use Discord\Voice\Gateway\WS;
use Discord\Voice\Rtp\EncryptionMode;
use Discord\Voice\Rtp\UDP;
use Psr\Log\NullLogger;
use Ratchet\Client\WebSocket;
use Ratchet\RFC6455\Messaging\Frame;
use Ratchet\RFC6455\Messaging\Message;
use React\EventLoop\Loop;
use React\Promise\Promise;

/*
 * What the voice gateway sends, read offline.
 *
 * Each fixture in tests/Fixtures/Gateway is a whole voice gateway message as Discord sends it, based
 * on the examples in Discord's voice connections documentation. Each is fed through the gateway's
 * real message handler, and the test checks that the fields reach the voice client with the right
 * values and types. When Discord adds or reshapes a field, update the fixture and the expectations.
 */

afterEach(function (): void {
    Runtime::reset();
});

it('starts heartbeating at the interval from Hello', function (): void {
    [$ws, $vc, $sent] = makeHarnessForInboundPayloadTest();

    receiveFixtureForInboundPayloadTest($ws, 'hello');

    expect($vc->heartbeatInterval)->toBe(41250)
        ->and(end($sent->payloads)['op'])->toBe(3);

    invokeMethodForInboundPayloadTest($ws, 'cancelHeartbeats');
});

it('takes the SSRC and encryption mode from Ready', function (string $fixture): void {
    [$ws, $vc] = makeHarnessForInboundPayloadTest();

    receiveFixtureForInboundPayloadTest($ws, $fixture);

    // The top-level ssrc is this connection's audio SSRC; a stream's ssrc is a video stream's.
    expect($vc->ssrc)->toBe(1)
        ->and($ws->mode)->toBeIn(['aead_aes256_gcm_rtpsize', 'aead_xchacha20_poly1305_rtpsize']);
})->with(['ready', 'ready_with_streams']);

it('readies the client with the key and mode from Session Description', function (): void {
    [$ws, $vc] = makeHarnessForInboundPayloadTest();
    $ready = 0;
    $vc->on('ready', function () use (&$ready): void {
        $ready++;
    });

    receiveFixtureForInboundPayloadTest($ws, 'session_description');

    expect($vc->ready)->toBeTrue()
        ->and($ready)->toBe(1)
        ->and($ws->getEncryptionMode())->toBe(EncryptionMode::AEAD_AES256_GCM_RTPSIZE)
        ->and($ws->getSecretKey())->toBe(pack('C*', ...range(1, 32)))
        ->and($ws->getRawKey())->toBe(range(1, 32))
        ->and($ws->getDaveProtocolVersion())->toBe(0);
});

it('maps a speaking user to their SSRC and records the sequence', function (): void {
    [$ws, $vc] = makeHarnessForInboundPayloadTest();
    $events = [];
    $vc->on('speaking', function (...$args) use (&$events): void {
        $events[] = $args;
    });

    receiveFixtureForInboundPayloadTest($ws, 'speaking');

    expect($vc->ssrcToUserId)->toBe([2 => '104694319306248192'])
        ->and($events)->toHaveCount(1)
        ->and($events[0][1])->toBe('104694319306248192')
        ->and($ws->getDaveState()->lastReceivedSequence)->toBe(10);
});

it('reports the round trip from a Heartbeat ACK', function (): void {
    [$ws, $vc] = makeHarnessForInboundPayloadTest();
    $acked = null;
    $vc->on('ws-heartbeat-ack', function ($t) use (&$acked): void {
        $acked = $t;
    });

    receiveFixtureForInboundPayloadTest($ws, 'heartbeat_ack');

    expect($acked)->toBe(1501184119);
});

it('accepts Resumed with null data', function (): void {
    [$ws] = makeHarnessForInboundPayloadTest();

    receiveFixtureForInboundPayloadTest($ws, 'resumed');

    expect($ws->getDaveProtocolVersion())->toBe(0);
});

it('tracks users who connect and disconnect', function (): void {
    [$ws, $vc] = makeHarnessForInboundPayloadTest();

    receiveFixtureForInboundPayloadTest($ws, 'clients_connect');

    expect($vc->users)->toHaveKey('104694319306248192')
        ->and($vc->users['104694319306248192'])->toBeInstanceOf(UserConnected::class)
        ->and($vc->users['104694319306248192']->user_id)->toBe('104694319306248192')
        ->and($ws->getDaveState()->recognizedUsers())->toBe(['104694319306248192']);

    receiveFixtureForInboundPayloadTest($ws, 'client_disconnect');

    expect($ws->getDaveState()->recognizedUsers())->toBe([])
        ->and($ws->getDaveState()->lastReceivedSequence)->toBe(12);
});

it('reads Media Sink Wants from the server without errors', function (): void {
    [$ws, $vc] = makeHarnessForInboundPayloadTest();
    $messages = 0;
    $vc->on('ws-message', function () use (&$messages): void {
        $messages++;
    });

    receiveFixtureForInboundPayloadTest($ws, 'media_sink_wants');

    expect($messages)->toBe(1);
});

it('keeps every field of a connected user', function (): void {
    [$ws] = makeHarnessForInboundPayloadTest();
    $discord = (new \ReflectionProperty(WS::class, 'discord'))->getValue($ws);

    $user = $discord->getFactory()->part(UserConnected::class, ['user_id' => '104694319306248192'], true);
    $partial = $discord->getFactory()->part(UserConnected::class, [], true);

    expect($user->user_id)->toBe('104694319306248192')
        ->and($user->jsonSerialize())->toBe(['user_id' => '104694319306248192'])
        ->and($partial->user_id)->toBeNull();
});

// Helpers

/** Feeds tests/Fixtures/Gateway/<name>.json to the gateway as a text frame. */
function receiveFixtureForInboundPayloadTest(WS $ws, string $name): void
{
    $json = (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/Gateway/'.$name.'.json');
    $message = new Message();
    $message->addFrame(new Frame($json, true, Frame::OP_TEXT));

    $ws->vc->ws->emit('message', [$message]);
}

/**
 * A voice gateway connected to a fake socket, so incoming frames go through its real
 * message handler. Text frames the gateway sends are decoded into $sent->payloads.
 *
 * @return array{0: WS, 1: Client, 2: object}
 */
function makeHarnessForInboundPayloadTest(): array
{
    Runtime::configureCallbacks(availabilityOverride: true);

    $sent = new class() {
        /** @var list<array<string, mixed>> */
        public array $payloads = [];
    };

    $discord = new class() extends Discord {
        public array $voice_sessions = ['41771983423143937' => 'my_session_id'];

        public function __construct()
        {
        }
    };
    foreach ([
        'logger' => new NullLogger(),
        'loop' => Loop::get(),
        'http' => (new \ReflectionClass(Http::class))->newInstanceWithoutConstructor(),
        'factory' => new Factory($discord),
    ] as $property => $value) {
        (new \ReflectionProperty(Discord::class, $property))->setValue($discord, $value);
    }

    $channel = (new \ReflectionClass(Channel::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(Channel::class, 'attributes'))->setValue($channel, ['guild_id' => '41771983423143937', 'id' => '127121515262115840', 'type' => Channel::TYPE_GUILD_VOICE]);

    $vc = (new \ReflectionClass(Client::class))->newInstanceWithoutConstructor();
    $vc->discord = $discord;
    $vc->channel = $channel;
    $vc->ready = false;
    $vc->deaf = false;
    $vc->reconnecting = false;
    $vc->sentLoginFrame = false;
    $vc->users = [];
    $vc->clientsConnected = [];
    $vc->data = ['user_id' => '104694319306248192', 'token' => 'my_token', 'session' => 'my_session_id', 'dnsConfig' => '127.0.0.1'];
    (new \ReflectionProperty(Client::class, 'speakingStatus'))->setValue($vc, \Discord\Helpers\Collection::for(\Discord\Voice\Speaking::class, 'ssrc'));

    $socket = new class($sent) extends WebSocket {
        public function __construct(public object $sentTo)
        {
        }

        public function send($msg): void
        {
            if (! $msg instanceof Frame) {
                $this->sentTo->payloads[] = json_decode((string) $msg, true, 512, JSON_THROW_ON_ERROR);
            }
        }

        public function close($code = 1000, $reason = ''): void
        {
        }
    };

    $ws = (new \ReflectionClass(WS::class))->newInstanceWithoutConstructor();
    $state = new State();
    $state->setIdentity('104694319306248192', '127121515262115840');
    foreach (['discord' => $discord, 'daveState' => $state, 'data' => $vc->data] as $property => $value) {
        (new \ReflectionProperty(WS::class, $property))->setValue($ws, $value);
    }
    $ws->vc = $vc;

    // Connects for real: registers the message handler and sends Identify.
    $ws->handleConnection($socket);
    $sent->payloads = [];

    // Keep Ready offline: hand back a UDP client without opening a socket.
    $udp = (new \ReflectionClass(UDP::class))->newInstanceWithoutConstructor();
    $udp->ws = $ws;
    $vc->udp = $udp;
    $udpFactory = new class($udp) extends SocketFactory {
        public function __construct(public UDP $udp)
        {
        }

        public function createClient($address)
        {
            // Never settles: the UDP handshake is outside what these tests read.
            return new Promise(function (): void {
            });
        }
    };
    (new \ReflectionProperty(WS::class, 'udpfac'))->setValue($ws, $udpFactory);

    return [$ws, $vc, $sent];
}

/**
 * @param array<int, mixed> $arguments
 */
function invokeMethodForInboundPayloadTest(object $object, string $method, array $arguments = []): mixed
{
    return (new \ReflectionMethod($object, $method))->invokeArgs($object, $arguments);
}
