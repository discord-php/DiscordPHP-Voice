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
use Discord\Http\Http;
use Discord\Factory\Factory;
use Discord\Parts\Channel\Channel;
use Discord\Voice\Client;
use Discord\Voice\Dave\BinaryFrame;
use Discord\Voice\Dave\Runtime;
use Discord\Voice\Dave\State;
use Discord\Voice\Gateway\WS;
use Discord\Voice\Rtp\UDP;
use Discord\Voice\VoiceClient;
use Discord\WebSockets\Op;
use Discord\WebSockets\Payload;
use Psr\Log\NullLogger;
use Ratchet\Client\WebSocket;

/*
 * What the voice client sends, checked offline against recorded payloads.
 *
 * Each case compares the whole payload with tests/Fixtures/Payloads/<case>.json, so a change to
 * what the library sends shows up as a fixture diff, as in DiscordPHP's MessageBuilderTest. The
 * fixtures were checked against the examples in Discord's voice connections documentation.
 * Set DPHP_RECORD_PAYLOADS=1 to rewrite them after an intended change, and review the diff.
 */

afterEach(function (): void {
    Runtime::reset();
});

it('sends the recorded payload', function (callable $send): void {
    [$ws, $vc, $sent] = makeHarnessForOutboundPayloadTest();
    $send($ws, $vc);

    expect($sent->payloads)->toHaveCount(1);
    $actual = $sent->payloads[0];

    // The heartbeat nonce is the send time; pin it so the fixture can match.
    if ($actual['op'] === Op::VOICE_HEARTBEAT) {
        expect($actual['d']['t'])->toBeInt();
        $actual['d']['t'] = 1501184119;
    }

    $path = dirname(__DIR__, 2).'/Fixtures/Payloads/'.outboundPayloadFixtureName($this->dataName()).'.json';

    if (getenv('DPHP_RECORD_PAYLOADS')) {
        file_put_contents($path, json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL);
    }

    expect($path)->toBeFile('Record the payload with DPHP_RECORD_PAYLOADS=1 and review it.')
        ->and($actual)->toBe(json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR));
})->with([
    'voice_identify' => [function (WS $ws): void {
        $ws->handleSendingOfLoginFrame();
    }],
    'voice_resume' => [function (WS $ws, VoiceClient $vc): void {
        $vc->reconnecting = true;
        invokeMethodForOutboundPayloadTest($ws, 'recordGatewaySequence', [10]);
        $ws->handleSendingOfLoginFrame();
    }],
    'voice_heartbeat' => [function (WS $ws): void {
        invokeMethodForOutboundPayloadTest($ws, 'recordGatewaySequence', [10]);
        $ws->sendHeartbeat();
    }],
    'voice_select_protocol' => [function (WS $ws, VoiceClient $vc): void {
        // IP discovery response: type 0x2, length 70, SSRC, null-padded address, port.
        $vc->udp->decodeOnce();
        $vc->udp->emit('message', [pack('nnN', 2, 70, 1).str_pad('127.0.0.1', 64, "\0").pack('n', 1337)]);
    }],
    'voice_speaking' => [function (WS $ws, VoiceClient $vc): void {
        $vc->setSpeaking(VoiceClient::MICROPHONE | VoiceClient::PRIORITY_SPEAKER);
    }],
    'voice_media_sink_wants' => [function (WS $ws, VoiceClient $vc): void {
        $vc->setMediaSinkWants([2 => 0], 100);
    }],
    'voice_dave_transition_ready' => [function (WS $ws): void {
        Runtime::configureCallbacks(availabilityOverride: true);
        invokeMethodForOutboundPayloadTest($ws, 'handleDavePrepareTransition', [Payload::fromArray(['op' => Op::VOICE_DAVE_PREPARE_TRANSITION, 'd' => ['protocol_version' => 1, 'transition_id' => 3]])]);
    }],
    'update_voice_state_join' => [function (WS $ws, VoiceClient $vc): void {
        $vc->switchChannel($vc->channel);
    }],
    'update_voice_state_leave' => [function (WS $ws, VoiceClient $vc): void {
        $vc->disconnect();
    }],
]);

it('sends DAVE binary frames as opcode byte then payload', function (): void {
    [$ws, , $sent] = makeHarnessForOutboundPayloadTest();

    $ws->sendDaveBinary(Op::VOICE_DAVE_MLS_KEY_PACKAGE, 'key-package');

    expect($sent->frames)->toHaveCount(1)
        ->and($sent->frames[0])->toBe(chr(Op::VOICE_DAVE_MLS_KEY_PACKAGE).'key-package')
        ->and(BinaryFrame::fromClientPayload($sent->frames[0])->opcode)->toBe(Op::VOICE_DAVE_MLS_KEY_PACKAGE);
});

// Helpers

/** Pest prefixes the dataset name; the fixture is named after the case. */
function outboundPayloadFixtureName(string $dataName): string
{
    return preg_match('/"([^"]+)"/', $dataName, $m) ? $m[1] : $dataName;
}

/**
 * A voice gateway, voice client and UDP socket wired together without network access,
 * with the documented example ids. Text frames sent on the gateway or the main
 * gateway are decoded into $sent->payloads, binary frames kept in $sent->frames.
 *
 * @return array{0: WS, 1: VoiceClient, 2: object}
 */
function makeHarnessForOutboundPayloadTest(): array
{
    $sent = new class() {
        /** @var list<array<string, mixed>> */
        public array $payloads = [];

        /** @var list<string> */
        public array $frames = [];
    };

    $discord = new class() extends Discord {
        public object $sentTo;

        // VoiceSessions reads the session id from here.
        public array $voice_sessions = ['41771983423143937' => 'my_session_id'];

        public function __construct()
        {
        }

        public function send($payload, bool $force = false): void
        {
            $this->sentTo->payloads[] = json_decode(json_encode($payload, JSON_THROW_ON_ERROR), true);
        }
    };
    $discord->sentTo = $sent;
    foreach ([
        'logger' => new NullLogger(),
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
    $vc->ready = true;
    $vc->ssrc = 1;
    $vc->mute = false;
    $vc->deaf = false;
    $vc->reconnecting = false;
    $vc->sentLoginFrame = false;
    $vc->data = ['user_id' => '104694319306248192', 'token' => 'my_token', 'session' => 'my_session_id'];

    $socket = new class($sent) extends WebSocket {
        public function __construct(public object $sentTo)
        {
        }

        public function send($msg): void
        {
            if ($msg instanceof \Ratchet\RFC6455\Messaging\Frame) {
                $this->sentTo->frames[] = $msg->getPayload();

                return;
            }

            $this->sentTo->payloads[] = json_decode((string) $msg, true, 512, JSON_THROW_ON_ERROR);
        }
    };

    $ws = (new \ReflectionClass(WS::class))->newInstanceWithoutConstructor();
    $state = new State();
    $state->setIdentity('104694319306248192', '127121515262115840');
    foreach ([
        'discord' => $discord,
        'socket' => $socket,
        'daveState' => $state,
        'data' => $vc->data,
    ] as $property => $value) {
        (new \ReflectionProperty(WS::class, $property))->setValue($ws, $value);
    }
    $ws->vc = $vc;

    $udp = (new \ReflectionClass(UDP::class))->newInstanceWithoutConstructor();
    $udp->ws = $ws;
    $vc->udp = $udp;

    return [$ws, $vc, $sent];
}

/**
 * @param array<int, mixed> $arguments
 */
function invokeMethodForOutboundPayloadTest(object $object, string $method, array $arguments = []): mixed
{
    return (new \ReflectionMethod($object, $method))->invokeArgs($object, $arguments);
}
