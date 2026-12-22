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
use Discord\Parts\Channel\Channel;
use Discord\Voice\Client;
use Discord\Voice\Gateway\WS;
use Discord\Voice\Rtp\UDP;
use Discord\Voice\Dave\Runtime;
use Discord\Voice\Dave\State;
use Discord\WebSockets\Op;
use Discord\WebSockets\Payload;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Ratchet\Client\WebSocket;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;

afterEach(function (): void {
    Runtime::reset();
});

// ── Test 1: seq_ack is preserved after a non-critical close ───────────────

it('non-critical WS close preserves lastReceivedSequence in daveState', function (): void {
    $ws = makeWsForCloseTest($this);
    invokeCloseTestWsMethod($ws, 'recordGatewaySequence', [42]);

    $ws->handleClose(Op::CLOSE_VOICE_SERVER_CRASH, 'server crash');

    $state = getCloseTestDaveState($ws);
    expect($state->lastReceivedSequence)->toBe(42);
});

// ── Test 2: session_id is preserved after a non-critical close ─────────────

it('non-critical WS close preserves voice_sessions session id', function (): void {
    $discord = null;
    $ws = makeWsForCloseTest($this, discord: $discord);

    expect($discord->voice_sessions['guild-1'])->toBe('session-1');

    $ws->handleClose(Op::CLOSE_VOICE_SERVER_CRASH, 'server crash');

    expect($discord->voice_sessions['guild-1'])->not->toBeNull(
        'voice_sessions must remain set after a non-critical close so the reconnect can Resume'
    );
});

// ── Test 3: WS heartbeat timer is cancelled on close ───────────────────────

it('WS own heartbeat timer is cancelled when WebSocket closes', function (): void {
    $cancelledTimers = [];
    $ws = makeWsForCloseTest($this, cancelledTimers: $cancelledTimers);

    $heartbeatTimer = $this->getMockBuilder(TimerInterface::class)->getMock();

    $wsHeartbeatProp = new \ReflectionProperty(WS::class, 'heartbeat');
    $wsHeartbeatProp->setAccessible(true);
    $wsHeartbeatProp->setValue($ws, $heartbeatTimer);

    $ws->handleClose(Op::CLOSE_VOICE_SERVER_CRASH, 'server crash');

    expect($cancelledTimers)->toContain($heartbeatTimer);
});

// ── Test 4: vc->heartbeat IS correctly cancelled on close ─────────────────

it('vc heartbeat timer is cancelled when WebSocket closes', function (): void {
    $cancelledTimers = [];
    $ws = makeWsForCloseTest($this, cancelledTimers: $cancelledTimers);

    $vcHeartbeatTimer = $this->getMockBuilder(TimerInterface::class)->getMock();
    $ws->vc->heartbeat = $vcHeartbeatTimer;

    $ws->handleClose(Op::CLOSE_VOICE_SERVER_CRASH, 'server crash');

    expect($cancelledTimers)->toContain($vcHeartbeatTimer);
});

// ── Test 5: reconnect after resumable close sends Resume ───────────────────

it('reconnect after non-critical close sends Resume opcode 7 with seq_ack', function (): void {
    $sentPayloads = [];
    $discord = null;
    $ws = makeWsForCloseTest($this, discord: $discord, sentPayloads: $sentPayloads);

    invokeCloseTestWsMethod($ws, 'recordGatewaySequence', [55]);

    // Simulate an already-identified connection (sentLoginFrame = true).
    $sentLoginFrameProp = new \ReflectionProperty(WS::class, 'sentLoginFrame');
    $sentLoginFrameProp->setAccessible(true);
    $sentLoginFrameProp->setValue($ws, true);
    giveMediaSessionForCloseTest($ws);

    // Close with a resumable code; schedules vc->boot() via a mocked timer.
    $ws->handleClose(Op::CLOSE_VOICE_SERVER_CRASH, 'server crash');

    // Simulate what the scheduled reconnect timer callback does before
    // calling vc->boot() / creating a new WS.
    $ws->vc->reconnecting = true;
    $sentLoginFrameProp->setValue($ws, false);

    // Reset captured payloads — we only care about what the reconnect sends.
    $sentPayloads = [];

    // This mirrors what a real reconnect does: the new WS instance sends the
    // first frame while VoiceClient is marked as reconnecting.
    invokeCloseTestWsMethod($ws, 'handleSendingOfLoginFrame');

    expect($sentPayloads)->toHaveCount(1);
    $decoded = json_decode($sentPayloads[0], true, flags: JSON_THROW_ON_ERROR);

    expect($decoded['op'])->toBe(
        Op::VOICE_RESUME,
        'Reconnect after a resumable close should send Resume (op 7), not Identify (op 0)'
    );
    expect($decoded['d'])->toHaveKey('seq_ack');
    expect($decoded['d']['seq_ack'])->toBe(55);
});

// ── Test 6: handleResume includes seq_ack even right after a non-critical close

it('handleResume sends op 7 with seq_ack regardless of voice_sessions state', function (): void {
    $sentPayloads = [];
    $ws = makeWsForCloseTest($this, sentPayloads: $sentPayloads);

    invokeCloseTestWsMethod($ws, 'recordGatewaySequence', [99]);

    // Close, then immediately call handleResume directly.
    // This verifies that the resume payload construction itself is correct;
    // the bug is only in whether handleResume() is ever *called* by the
    // reconnect decision logic after a close (see Tests 2 and 5).
    $ws->handleClose(Op::CLOSE_VOICE_SERVER_CRASH, 'server crash');
    $sentPayloads = [];

    invokeCloseTestWsMethod($ws, 'handleResume');

    expect($sentPayloads)->toHaveCount(1);
    $decoded = json_decode($sentPayloads[0], true, flags: JSON_THROW_ON_ERROR);
    expect($decoded['op'])->toBe(Op::VOICE_RESUME);
    expect($decoded['d']['seq_ack'])->toBe(99);
});

// ── The connection that resumes ────────────────────────────────────────────

it('carries on with the closed connection\'s UDP client, key, mode and DAVE state', function (): void {
    $old = makeWsForCloseTest($this);
    $udp = giveMediaSessionForCloseTest($old);
    $old->mode = 'aead_xchacha20_poly1305_rtpsize';
    invokeCloseTestWsMethod($old, 'recordGatewaySequence', [7]);
    $vc = $old->vc;
    $vc->gateway = $old;

    $old->handleClose(Op::CLOSE_VOICE_SERVER_CRASH, 'server crash');
    expect($udp->isClosed())->toBeFalse('the media session outlives the socket');

    $sent = [];
    $new = reconnectForCloseTest($this, $vc, $sent);
    $new->handleSendingOfLoginFrame();
    $old->retire();

    expect(json_decode($sent[0], true)['op'])->toBe(Op::VOICE_RESUME)
        ->and(json_decode($sent[0], true)['d']['seq_ack'])->toBe(7)
        ->and($udp->isClosed())->toBeFalse('giving the old connection up must not close what the new one uses')
        ->and($udp->ws)->toBe($new)
        ->and($new->getSecretKey())->toBe($old->getSecretKey())
        ->and($new->mode)->toBe($old->mode)
        ->and($new->getDaveState())->toBe($old->getDaveState());

    (new \ReflectionProperty(WS::class, 'discord'))->setValue($new, new class($new) extends Discord {
        public function __construct(WS $ws)
        {
            $this->logger = new NullLogger();
        }

        public function factory(string $class, $data = [], bool $created = false)
        {
            return (object) [];
        }
    });
    invokeCloseTestWsMethod($new, 'handleResumed', [new Payload(Op::VOICE_RESUMED, null)]);

    expect($vc->reconnecting)->toBeFalse()
        ->and($vc->resumeFrom)->toBeNull();
});

it('identifies afresh when a resume fails', function (): void {
    $old = makeWsForCloseTest($this);
    $udp = giveMediaSessionForCloseTest($old);
    $vc = $old->vc;
    $vc->gateway = $old;
    $old->handleClose(Op::CLOSE_VOICE_SERVER_CRASH, 'server crash');

    $sent = [];
    $resuming = reconnectForCloseTest($this, $vc, $sent);
    $resuming->handleSendingOfLoginFrame();
    $resuming->handleClose(1006, 'gone again');

    expect($udp->isClosed())->toBeTrue()
        ->and($vc->resumeFrom)->toBeNull();

    $sent = [];
    reconnectForCloseTest($this, $vc, $sent)->handleSendingOfLoginFrame();
    expect(json_decode($sent[0], true)['op'])->toBe(Op::VOICE_IDENTIFY);
});

it('leaves the client alone when an older connection closes', function (): void {
    $old = makeWsForCloseTest($this);
    $vc = $old->vc;
    $sent = [];
    $new = reconnectForCloseTest($this, $vc, $sent);
    $udp = giveMediaSessionForCloseTest($new);
    $vc->clientsConnected = ['someone' => true];

    $old->handleClose(Op::CLOSE_INVALID_SESSION, 'moved');

    expect($udp->isClosed())->toBeFalse()
        ->and($vc->clientsConnected)->toHaveKey('someone');
});

it('waits for another voice server instead of reconnecting when Discord ends the call', function (int $code): void {
    $ws = makeWsForCloseTest($this, discord: $discord);
    $udp = giveMediaSessionForCloseTest($ws);
    $timers = [];
    $loop = $this->getMockBuilder(LoopInterface::class)->getMock();
    $loop->method('addTimer')->willReturnCallback(function (float $interval, callable $callback) use (&$timers): TimerInterface {
        $timers[] = [$interval, $callback];

        return $this->getMockBuilder(TimerInterface::class)->getMock();
    });
    (new \ReflectionProperty(Discord::class, 'loop'))->setValue($discord, $loop);
    $vc = $this->getMockBuilder(Client::class)->disableOriginalConstructor()->onlyMethods(['emit', 'boot', 'close'])->getMock();
    $vc->channel = $ws->vc->channel;
    $vc->udp = $udp;
    $vc->ready = true;
    $vc->gateway = $ws;
    $ws->vc = $vc;
    $vc->expects($this->never())->method('boot');
    $vc->expects($this->once())->method('close');

    $ws->handleClose($code, 'disconnected');
    expect($udp->isClosed())->toBeTrue()
        ->and($timers)->toHaveCount(1)
        ->and($timers[0][0])->toBeGreaterThan(2.0);
    $timers[0][1]();

    // Once a server change has replaced the connection, the wait is over.
    $vc->gateway = makeWsForCloseTest($this);
    $timers[0][1]();
})->with([Op::CLOSE_VOICE_DISCONNECTED, 4021, 4022]);

it('does not send audio before the new session has a key', function (): void {
    $ws = makeWsForCloseTest($this);
    $udp = giveMediaSessionForCloseTest($ws);
    $ws->vc->ready = true;
    (new \ReflectionProperty(WS::class, 'secretKey'))->setValue($ws, null);

    $udp->sendBuffer('an opus frame');

    expect($udp->sent)->toBeEmpty();
});

// ── Helpers ────────────────────────────────────────────────────────────────

/**
 * Build a WS instance wired with a mock Discord, mock VoiceClient, mock
 * WebSocket, and a mock event loop.
 *
 * @param array<TimerInterface> $cancelledTimers Receives every timer passed to loop->cancelTimer()
 * @param array<string>         $sentPayloads    Receives every raw JSON string passed to socket->send()
 * @param Discord|null          $discord         Receives the Discord instance (output by reference)
 */
function makeWsForCloseTest(
    TestCase $test,
    array &$cancelledTimers = [],
    array &$sentPayloads = [],
    ?Discord &$discord = null,
): WS {
    Runtime::configureCallbacks(availabilityOverride: false);

    $ws = (new \ReflectionClass(WS::class))->newInstanceWithoutConstructor();
    $discordInstance = (new \ReflectionClass(DiscordForCloseTest::class))->newInstanceWithoutConstructor();
    $state = new State();

    // Logger
    $loggerProp = new \ReflectionProperty(Discord::class, 'logger');
    $loggerProp->setAccessible(true);
    $loggerProp->setValue($discordInstance, new NullLogger());

    // voice_sessions (public array property on DiscordForCloseTest)
    $discordInstance->voice_sessions = ['guild-1' => 'session-1'];

    // Mock event loop — capture cancelTimer calls; silently swallow addTimer.
    $loop = invokeCloseTestWsMethod($test, 'getMockBuilder', [LoopInterface::class])
        ->getMock();
    $loop->method('cancelTimer')->willReturnCallback(
        function (TimerInterface $timer) use (&$cancelledTimers): void {
            $cancelledTimers[] = $timer;
        }
    );
    $loop->method('addTimer')->willReturn(null);

    $loopProp = new \ReflectionProperty(Discord::class, 'loop');
    $loopProp->setAccessible(true);
    $loopProp->setValue($discordInstance, $loop);

    // VoiceClient mock (only emit is mocked; properties use real defaults)
    $voiceClient = invokeCloseTestWsMethod($test, 'getMockBuilder', [Client::class])
        ->disableOriginalConstructor()
        ->onlyMethods(['emit'])
        ->getMock();
    $voiceClient->method('emit')->willReturn(null);

    $channel = (new \ReflectionClass(Channel::class))->newInstanceWithoutConstructor();
    $attrProp = new \ReflectionProperty(Channel::class, 'attributes');
    $attrProp->setAccessible(true);
    $attrProp->setValue($channel, ['guild_id' => 'guild-1', 'id' => 'channel-1']);
    $voiceClient->channel = $channel;

    // WebSocket mock — capture send() calls; no-op close().
    $socket = invokeCloseTestWsMethod($test, 'getMockBuilder', [WebSocket::class])
        ->disableOriginalConstructor()
        ->onlyMethods(['send', 'close'])
        ->getMock();
    $socket->method('send')->willReturnCallback(
        function (string $payload) use (&$sentPayloads): void {
            $sentPayloads[] = $payload;
        }
    );
    $socket->method('close')->willReturn(null);

    // Inject all dependencies into WS via reflection
    $daveStateProp = new \ReflectionProperty(WS::class, 'daveState');
    $daveStateProp->setAccessible(true);
    $daveStateProp->setValue($ws, $state);

    $discordProp = new \ReflectionProperty(WS::class, 'discord');
    $discordProp->setAccessible(true);
    $discordProp->setValue($ws, $discordInstance);

    $socketProp = new \ReflectionProperty(WS::class, 'socket');
    $socketProp->setAccessible(true);
    $socketProp->setValue($ws, $socket);

    $dataProp = new \ReflectionProperty(WS::class, 'data');
    $dataProp->setAccessible(true);
    $dataProp->setValue($ws, ['token' => 'voice-token', 'user_id' => 'self-user']);

    $maxDaveProp = new \ReflectionProperty(WS::class, 'maxDaveProtocolVersion');
    $maxDaveProp->setAccessible(true);
    $maxDaveProp->setValue($ws, 2);

    $ws->vc = $voiceClient;
    $discord = $discordInstance;

    return $ws;
}

/** Gives the connection the key and open UDP client it has once connected, which is what a resume carries on with. */
function giveMediaSessionForCloseTest(WS $ws): UDP
{
    $ws->vc->udp = new class extends UDP {
        public bool $open = true;

        /** @var string[] */
        public array $sent = [];

        public function __construct()
        {
        }

        public function send($data, $remoteAddress = null)
        {
            $this->sent[] = $data;
        }

        public function isClosed(): bool
        {
            return ! $this->open;
        }

        public function close(): void
        {
            $this->open = false;
        }
    };
    $ws->vc->udp->ws = $ws;
    (new \ReflectionProperty(WS::class, 'secretKey'))->setValue($ws, str_repeat('k', 32));

    return $ws->vc->udp;
}

/**
 * The connection a reconnect opens for the same client, which becomes the current one.
 *
 * @param array<string> $sentPayloads
 */
function reconnectForCloseTest(TestCase $test, Client $vc, array &$sentPayloads): WS
{
    $ws = makeWsForCloseTest($test, sentPayloads: $sentPayloads);
    $ws->vc = $vc;
    $vc->reconnecting = true;
    $vc->gateway = $ws;

    return $ws;
}

function getCloseTestDaveState(WS $ws): State
{
    $prop = new \ReflectionProperty(WS::class, 'daveState');
    $prop->setAccessible(true);

    return $prop->getValue($ws);
}

/**
 * @param array<int, mixed> $arguments
 */
function invokeCloseTestWsMethod(object $object, string $method, array $arguments = []): mixed
{
    $reflectionMethod = new \ReflectionMethod($object, $method);
    $reflectionMethod->setAccessible(true);

    return $reflectionMethod->invokeArgs($object, $arguments);
}

/**
 * A client that keeps voice sessions in an array, as DiscordPHP did before 10.66, whichever DiscordPHP is
 * installed. {@see \Discord\Voice\VoiceSessions} handles both; these tests are about the voice gateway.
 */
final class DiscordForCloseTest extends Discord
{
    public array $voice_sessions = [];
}
