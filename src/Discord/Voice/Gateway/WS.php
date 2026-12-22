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

namespace Discord\Voice\Gateway;

use Discord\Discord;
use Discord\Factory\SocketFactory;
use Discord\Parts\Voice\UserConnected;
use Discord\Voice\Any;
use Discord\Voice\Client;
use Discord\Voice\Dave\BinaryFrame;
use Discord\Voice\Dave\GatewayCoordinator;
use Discord\Voice\Dave\GatewayCoordinatorHost;
use Discord\Voice\Dave\Runtime as DaveRuntime;
use Discord\Voice\Dave\State as DaveState;
use Discord\Voice\Concerns\InteractsWithDiscord;
use Discord\Voice\Gateway\Concerns\HandlesDaveOpcodes;
use Discord\Voice\Exceptions\Libraries\LibDaveNotFoundException;
use Discord\Voice\Flags;
use Discord\Voice\Hello;
use Discord\Voice\Platform;
use Discord\Voice\Ready;
use Discord\Voice\Resumed;
use Discord\Voice\Rtp\EncryptionMode;
use Discord\Voice\Rtp\UDP;
use Discord\Voice\SessionDescription;
use Discord\Voice\Speaking;
use Discord\Voice\VoiceClient;
use Discord\Voice\VoiceSessions;
use Discord\WebSockets\Op;
use Discord\WebSockets\Payload;
use Discord\WebSockets\VoicePayload;
use Ratchet\Client\Connector;
use Ratchet\Client\WebSocket;
use Ratchet\RFC6455\Messaging\Frame;
use Ratchet\RFC6455\Messaging\Message;
use React\EventLoop\TimerInterface;
use React\Promise\PromiseInterface;

/**
 * Handles the Discord voice WebSocket connection.
 *
 * This class manages the WebSocket connection to the Discord voice gateway,
 * handling events, sending messages, and managing the voice connection state.
 *
 * @since 10.19.0
 */
class WS implements GatewayCoordinatorHost
{
    /**
     * The close codes with which Discord takes the client out of the call, and says not to reconnect: disconnected,
     * rate limited and call terminated.
     *
     * @link https://docs.discord.com/developers/topics/opcodes-and-status-codes#voice-voice-close-event-codes
     */
    protected const CALL_ENDED_CLOSE_CODES = [4014, 4021, 4022];

    /**
     * Seconds to wait for another voice server after one of {@see CALL_ENDED_CLOSE_CODES}.
     */
    protected const VOICE_SERVER_CHANGE_TIMEOUT = 10;

    use HandlesDaveOpcodes;
    use InteractsWithDiscord;

    /**
     * The maximum DAVE protocol version supported.
     */
    public const MAX_DAVE_PROTOCOL_VERSION = 1;

    /**
     * Opcode 15, Media Sink Wants: which users' voice data the client wants to receive.
     * Sent by both the client and the server. Core DiscordPHP names it `Op::VOICE_CLIENT_UNKNOWN_15`.
     *
     * @link https://docs.discord.com/developers/topics/voice-connections#media-sink-wants
     */
    public const OP_MEDIA_SINK_WANTS = 15;

    /**
     * Dispatch table mapping Discord Voice Gateway opcodes to handler methods.
     *
     * @var array<int,string> Method name indexed by opcode constant.
     */
    public const VOICE_OP_HANDLERS = [
        Op::VOICE_READY => 'handleReady',
        Op::VOICE_SESSION_DESCRIPTION => 'handleSessionDescription',
        Op::VOICE_SPEAKING => 'handleSpeaking',
        Op::VOICE_HEARTBEAT_ACK => 'handleHeartbeatAck',
        Op::VOICE_HELLO => 'handleHello',
        Op::VOICE_RESUMED => 'handleResumed',
        Op::VOICE_CLIENT_CONNECT => 'handleClientConnect',
        Op::VOICE_CLIENT_DISCONNECT => 'handleClientDisconnect',
        self::OP_MEDIA_SINK_WANTS => 'handleAny',
        Op::VOICE_CLIENT_UNKNOWN_18 => 'handleFlags',
        Op::VOICE_CLIENT_PLATFORM => 'handlePlatform',
        Op::VOICE_DAVE_PREPARE_TRANSITION => 'handleDavePrepareTransition',
        Op::VOICE_DAVE_EXECUTE_TRANSITION => 'handleDaveExecuteTransition',
        Op::VOICE_DAVE_PREPARE_EPOCH => 'handleDavePrepareEpoch',
        Op::VOICE_DAVE_MLS_EXTERNAL_SENDER => 'handleDaveMlsExternalSender',
        Op::VOICE_DAVE_MLS_PROPOSALS => 'handleDaveMlsProposals',
        Op::VOICE_DAVE_MLS_ANNOUNCE_COMMIT_TRANSITION => 'handleDaveMlsAnnounceCommitTransition',
        Op::VOICE_DAVE_MLS_WELCOME => 'handleDaveMlsWelcome',
        Op::VOICE_DAVE_TRANSITION_READY => 'handleDaveTransitionReady',
        Op::VOICE_DAVE_MLS_KEY_PACKAGE => 'handleDaveMlsKeyPackage',
        Op::VOICE_DAVE_MLS_COMMIT_WELCOME => 'handleDaveMlsCommitWelcome',
        Op::VOICE_DAVE_MLS_INVALID_COMMIT_WELCOME => 'handleDaveMlsInvalidCommitWelcome',

        Op::CLOSE_VOICE_DISCONNECTED => 'handleCloseVoiceDisconnected',
    ];

    /**
     * The SocketFactory instance for creating UDP sockets.
     */
    protected SocketFactory $udpfac;

    /**
     * The WebSocket instance for the voice connection.
     */
    protected WebSocket $socket;

    /**
     * The Discord voice gateway version.
     *
     * @see https://discord.com/developers/docs/topics/voice-connections#voice-gateway-versioning-gateway-versions
     */
    protected static $version = 8;

    /**
     * The Voice WebSocket mode.
     *
     * Negotiated from the modes offered in Ready (op 2) and confirmed by the session
     * description (op 4); see {@see EncryptionMode::negotiate()}.
     *
     * @link https://discord.com/developers/docs/topics/voice-connections#transport-encryption-modes
     */
    public string $mode = 'aead_aes256_gcm_rtpsize';

    /**
     * The secret key used for encrypting voice.
     */
    protected ?string $secretKey = null;

    /**
     * The raw secret key.
     */
    protected ?array $rawKey = null;

    /**
     * The SSRC identifier for the voice connection client.
     */
    public null|string|int $ssrc;

    /**
     * Indicates whether the login frame has been sent.
     */
    protected bool $sentLoginFrame = false;

    /**
     * The heartbeat timer for the voice connection.
     */
    protected ?TimerInterface $heartbeat = null;

    /**
     * The heartbeat interval for the voice connection.
     */
    protected $hbInterval;

    /**
     * The heartbeat sequence number.
     *
     * This is used to track the sequence of heartbeat messages sent to the voice gateway.
     */
    protected int $hbSequence = 0;

    /**
     * DAVE protocol state for this voice connection.
     */
    protected DaveState $daveState;

    /**
     * Maximum supported DAVE protocol version for this runtime.
     */
    protected int $maxDaveProtocolVersion = self::MAX_DAVE_PROTOCOL_VERSION;

    /**
     * The DAVE gateway coordinator for this voice connection.
     */
    protected ?GatewayCoordinator $coordinator = null;

    /**
     * Whether this connection has closed or been given up.
     */
    protected bool $closed = false;

    /**
     * Whether a newer connection resumed this one's session and now owns its UDP connection and DAVE session.
     */
    protected bool $handedOver = false;

    /**
     * Whether this connection was given up for good, so it must not reconnect.
     */
    protected bool $retired = false;

    /**
     * The WebSocket connection for the voice client.
     *
     * This is used to send and receive messages over the WebSocket connection.
     */
    public function __construct(
        public Client $vc,
        protected ?Discord $discord = null,
        public ?array $data = [],
    ) {
        $this->data ??= $this->vc->data;
        $this->discord ??= $this->vc->discord;
        $this->daveState = new DaveState();
        $this->daveState->setIdentity(
            (string) ($this->data['user_id'] ?? $this->discord->id ?? ''),
            $this->resolveDaveGroupId()
        );
        // Never advertise a protocol version beyond what both this library and the runtime can support.
        if (! DaveRuntime::isAvailable()) {
            throw LibDaveNotFoundException::fromRuntimeError();
        }
        $this->maxDaveProtocolVersion = min(self::MAX_DAVE_PROTOCOL_VERSION, DaveRuntime::maxProtocolVersion());
        $this->coordinator = new GatewayCoordinator($this);

        if (! isset($this->data['endpoint'])) {
            throw new \InvalidArgumentException('Endpoint is required for the voice WebSocket connection.');
        }

        $this->getLogger()->debug('Creating new voice websocket', ['endpoint' => $this->data['endpoint']]);

        $f = new Connector();

        /** @var PromiseInterface<WebSocket> */
        $f('wss://'.$this->data['endpoint'].'?v='.self::$version)->then(
            fn (WebSocket $ws) => $this->handleConnection($ws),
            function (\Throwable $e): void {
                $this->getLogger()->error('Failed to connect to voice gateway: {error}', ['error' => $e->getMessage()]);

                if ($this->isSuperseded()) {
                    return;
                }

                // Nothing will resume the closed connection's session now.
                $this->vc->resumeFrom?->closeMediaSession();
                $this->vc->resumeFrom = null;
                $this->vc->identifyAfresh = true;
                $this->vc->emit('error', [$e]);
            }
        );
    }

    /**
     * Creates a new instance of the WS class.
     *
     * @param Client       $vc
     * @param null|Discord $discord
     * @param null|array   $data
     *
     * @return WS
     */
    public static function make(Client $vc, ?Discord $discord = null, ?array $data = null): self
    {
        return new self($vc, $discord, $data);
    }

    /**
     * Handles a WebSocket connection.
     */
    public function handleConnection(WebSocket $ws): void
    {
        if ($this->closed || $this->isSuperseded()) {
            $ws->close();

            return;
        }

        $this->getLogger()->debug('connected to voice websocket');

        $this->udpfac = new SocketFactory(ws: $this);

        $this->socket = $this->vc->ws = $ws;

        $ws->on('message', function (Message $message): void {
            $payload = $message->getPayload();

            $data = json_decode($payload, true);
            if (! is_array($data)) {
                $this->handleBinaryVoiceMessage($payload);

                return;
            }

            $this->recordGatewaySequence(isset($data['seq']) ? (int) $data['seq'] : null);
            $data = Payload::fromArray($data);

            $this->vc->emit('ws-message', [$message, $this->vc]);

            if (isset(self::VOICE_OP_HANDLERS[$data->op])) {
                $handler = self::VOICE_OP_HANDLERS[$data->op];
                $this->$handler($data);
            } else {
                $this->getLogger()->debug('unknown voice op', ['op' => $data->op]);
                $this->handleUndocumented($data);
            }
        });

        $ws->on('error', function ($e): void {
            $this->getLogger()->error('error with voice websocket', ['e' => $e->getMessage()]);
            $this->vc->emit('ws-error', [$e]);
        });

        $ws->on('close', [$this, 'handleClose']);

        if (! $this->sentLoginFrame) {
            $this->handleSendingOfLoginFrame();
            $this->sentLoginFrame = true;
        } elseif ($this->canResume()) {
            $this->handleResume();
        } else {
            $this->getLogger()->debug('existing voice session or data not found, re-sending identify', ['guild_id' => $this->vc->channel->guild_id]);
            $this->handleSendingOfLoginFrame();
        }
    }

    /**
     * Sends a message to the voice websocket.
     */
    public function send(VoicePayload|array $data): void
    {
        $this->socket->send(json_encode($data));
    }

    /**
     * Sends a DAVE binary payload over the voice websocket.
     */
    public function sendDaveBinary(int $opcode, string $payload = ''): void
    {
        $this->getLogger()->debug('sending DAVE binary packet', [
            'opcode' => $opcode,
            'payload_length' => strlen($payload),
        ]);

        $this->socket->send(new Frame(
            (new BinaryFrame(null, $opcode, $payload))->toClientPayload(),
            true,
            Frame::OP_BINARY
        ));
    }

    /**
     * Closes the underlying WebSocket connection.
     */
    public function closeConnection(): void
    {
        $this->socket->close();
    }

    /**
     * Returns the VoiceClient associated with this connection.
     */
    public function getVoiceClient(): VoiceClient
    {
        return $this->vc;
    }

    /**
     * Returns the maximum DAVE protocol version supported at runtime.
     */
    public function getMaxDaveProtocolVersion(): int
    {
        return $this->maxDaveProtocolVersion;
    }

    /**
     * Returns the GatewayCoordinator, creating it lazily if needed.
     *
     * Lazy initialisation allows tests that bypass the constructor to still
     * exercise DAVE methods without explicitly injecting the coordinator.
     */
    protected function getCoordinator(): GatewayCoordinator
    {
        if ($this->coordinator === null) {
            $this->coordinator = new GatewayCoordinator($this);
        }

        return $this->coordinator;
    }

    /**
     * Handles binary voice websocket frames.
     */
    protected function handleBinaryVoiceMessage(string $payload): void
    {
        $frame = BinaryFrame::fromServerPayload($payload);
        if ($frame === null) {
            return;
        }

        $this->recordGatewaySequence($frame->sequence);
        $this->vc->emit('ws-binary-message', [$frame, $this->vc]);

        if (! isset(self::VOICE_OP_HANDLERS[$frame->opcode])) {
            $this->getLogger()->debug('unknown voice binary op', ['op' => $frame->opcode]);

            return;
        }

        $handler = self::VOICE_OP_HANDLERS[$frame->opcode];
        $this->$handler($frame);
    }

    /**
     * Handles the "ready" event for the voice client, initializing UDP connection and heartbeat.
     *
     * @param Payload $data The data object containing voice server connection details:
     *                      - $data->d['ssrc']:  The synchronization source identifier.
     *                      - $data->d['ip']:    The IP address for the UDP connection.
     *                      - $data->d['port']:  The port for the UDP connection.
     *                      - $data->d['modes']: Supported encryption modes.
     */
    protected function handleReady(Payload $data): void
    {
        /** @var Ready */
        $ready = $this->discord->factory(Ready::class, (array) $data->d, true);

        // The top-level `ssrc` is this connection's audio SSRC. Read it from the payload: Ready::$ssrc
        // reads the first video stream's SSRC instead, and fails when Discord sends no streams.
        $ssrc = (int) $data->d['ssrc'];
        $this->vc->ssrc = $ssrc;
        $this->getLogger()->debug('received voice ready packet', ['data' => $this->payloadDataForLog($data)]);

        // Select Protocol (sent once IP discovery answers) carries whatever mode is chosen here.
        $offered = $data->d['modes'] ?? [];
        $mode = EncryptionMode::negotiate(is_array($offered) ? $offered : []);
        if ($mode !== null) {
            $this->mode = $mode->value;
        } else {
            $this->getLogger()->warning('voice server offered no encryption mode this machine supports', ['modes' => $offered, 'mode' => $this->mode]);
        }

        /** @var PromiseInterface */
        $this->udpfac->createClient("{$ready->ip}:".$ready->port)->then(function (UDP $client) use ($ready, $ssrc): void {
            if ($this->closed) {
                $client->close();

                return;
            }

            $this->vc->udp = $client;
            $client->handleSsrcSending()
                ->handleHeartbeat()
                ->handleErrors()
                ->decodeOnce();

            $client->ip = $ready->ip;
            $client->port = $ready->port;
            $client->ssrc = $ssrc;
        }, function (\Throwable $e): void {
            $this->getLogger()->error('error while connecting to udp', ['e' => $e->getMessage()]);
            $this->vc->emit('error', [$e]);
        });
    }

    /**
     * Handles the session description packet received from the Discord voice server.
     *
     * @param Payload $data
     */
    protected function handleSessionDescription(Payload $data): void
    {
        /** @var SessionDescription */
        $sd = $this->discord->factory(SessionDescription::class, (array) $data->d, true);

        $this->vc->ready = true;
        // The server confirms the mode we selected. Should it name one this machine cannot
        // run, keep ours: packets have to be encrypted with something we can actually compute.
        $confirmed = EncryptionMode::tryFrom((string) $sd->mode);
        if ($confirmed?->isAvailable()) {
            $this->mode = $confirmed->value;
        } else {
            $this->getLogger()->warning('voice session description named an unsupported encryption mode', ['mode' => $sd->mode, 'selected' => $this->mode]);
        }

        $this->rawKey = $data->d['secret_key'];
        $this->secretKey = $sd->secret_key;

        $protocolVersion = $this->resolveDaveProtocolVersion($this->extractProtocolVersion($data->d));
        if ($protocolVersion > 0) {
            if ($this->initializeDaveRuntimeState($protocolVersion)) {
                $this->sendDaveKeyPackage();
            }
        } else {
            $this->daveState->resetProtocolState();
            $this->daveState->setProtocolVersion(0);
        }

        $this->getLogger()->debug('received description packet, vc ready', ['data' => $sd->__debugInfo()]);

        if (! $this->vc->reconnecting) {
            $this->vc->emit('ready', [$this->vc]);
        } else {
            $this->vc->reconnecting = false;
            $this->vc->identifyAfresh = false;
            $this->vc->emit('resumed', [$this->vc]);
            $this->vc->resendSpeaking();
        }

        // Registered while deafened too, since the client may be undeafened later: it drops audio until then.
        if ($this->secretKey && isset($this->vc->udp)) {
            $this->vc->udp->handleMessages($this->secretKey);
        }
    }

    /**
     * Handles the speaking state of a user.
     *
     * @param Payload $data The data object received from the WebSocket.
     */
    protected function handleSpeaking(Payload $data): void
    {
        /** @var Speaking */
        $speaking = $this->discord->factory(Speaking::class, (array) $data->d, true);

        $this->getLogger()->debug('received speaking packet', ['data' => $this->payloadDataForLog($data)]);
        $this->vc->updateSpeakingStatus($speaking);
        $this->vc->emit('speaking', [$speaking->speaking, $speaking->user_id, $this->vc]);
        $this->vc->emit("speaking.{$speaking->user_id}", [$speaking->speaking, $this->vc]);
    }

    /**
     * Handles the heartbeat acknowledgement from the voice WebSocket connection.
     *
     * @param Payload $data
     */
    public function handleHeartbeatAck(Payload $data): void
    {
        $diff = (microtime(true) - $data->d['t']) * 1000;

        $this->getLogger()->debug('received heartbeat ack', ['response_time' => $diff]);
        $this->vc->emit('ws-ping', [$diff]);
        $this->vc->emit('ws-heartbeat-ack', [$data->d['t']]);
    }

    /**
     * Handles the "Hello" event from the Discord voice server.
     *
     * @param Payload $data
     */
    protected function handleHello(Payload $data): void
    {
        /** @var Hello */
        $hello = $this->discord->factory(Hello::class, (array) $data->d, true);

        $this->hbInterval = $this->vc->heartbeatInterval = $hello->heartbeat_interval;
        $this->sendHeartbeat();
        $this->heartbeat = $this->getLoop()->addPeriodicTimer(
            $this->hbInterval / 1000,
            fn () => $this->sendHeartbeat()
        );
    }

    /**
     * Handles the 'resumed' event for the voice client.
     *
     * @param Payload $data
     */
    protected function handleResumed(Payload $data): void
    {
        /** @var Resumed */
        $resumed = $this->discord->factory(Resumed::class, (array) $data->d, true);
        $this->getLogger()->debug('received resumed packet', ['data' => $resumed]);

        $rawVersion = $this->extractProtocolVersion(is_array($data->d) ? $data->d : []);
        if ($rawVersion > 0) {
            $this->daveState->setProtocolVersion($this->resolveDaveProtocolVersion($rawVersion));
        }

        if ($this->vc->reconnecting) {
            $this->vc->reconnecting = false;
            $this->vc->resumeFrom = null;
            $this->vc->emit('resumed', [$this->vc]);
        }
    }

    /**
     * Handles the event when a client connects to the voice server.
     *
     * @param Payload $data
     */
    protected function handleClientConnect(Payload $data): void
    {
        $this->getLogger()->debug('received client connect packet', ['data' => $data]);
        // "d" contains an array with ['user_ids' => array<string>]
        $userIds = is_array($data->d['user_ids'] ?? null) ? $data->d['user_ids'] : [];
        $this->daveState->addRecognizedUsers($userIds);
        foreach ($userIds as $userId) {
            $this->vc->users[$userId] = $this->discord->getFactory()->part(UserConnected::class, ['user_id' => $userId]);
        }
    }

    /**
     * Handles the event when a client disconnects from the voice server.
     *
     * @param Payload $data
     */
    protected function handleClientDisconnect(Payload $data): void
    {
        $this->getLogger()->debug('received client disconnected packet', ['data' => $data]);
        $this->daveState->removeRecognizedUser($data->d['user_id']);
        unset($this->vc->clientsConnected[$data->d['user_id']]);
        $this->vc->forgetUser((string) $data->d['user_id']);
    }

    /**
     * Handles the server's Media Sink Wants (opcode 15), whose `any` says what it sends by default.
     *
     * @param Payload $data
     */
    public function handleAny(Payload $data): void
    {
        $this->logReceivedPart(Any::class, $data, 'any');
    }

    /**
     * Handles the flags event from the voice server.
     *
     * @param Payload $data
     */
    protected function handleFlags(Payload $data): void
    {
        $this->logReceivedPart(Flags::class, $data, 'flags');
    }

    /**
     * Handles the platform event from the voice server.
     *
     * @param Payload $data
     */
    protected function handlePlatform(Payload $data): void
    {
        $this->logReceivedPart(Platform::class, $data, 'platform');
    }

    /**
     * Builds the voice Part for an informational opcode and logs it at debug level.
     *
     * @param class-string<\Discord\Parts\Part> $class The Part the payload data hydrates.
     * @param Payload                           $data  The received payload.
     * @param string                            $name  The packet name used in the log message.
     *
     * @since 8.4.0
     */
    protected function logReceivedPart(string $class, Payload $data, string $name): void
    {
        $part = $this->discord->factory($class, (array) $data->d, true);

        $this->getLogger()->debug("received {$name} packet", ['data' => $part->__debugInfo()]);
    }

    /**
     * Handles undocumented voice opcodes not intended for use by bots.
     *
     * @param Payload $data
     */
    protected function handleUndocumented(Payload $data): void
    {
    }

    /**
     * @param array<mixed> $data
     */
    protected function extractProtocolVersion(array $data): int
    {
        return $this->getCoordinator()->extractProtocolVersion($data);
    }

    /** Delegates to {@see \Discord\Voice\Dave\GatewayCoordinator::resolveDaveProtocolVersion()}. */
    protected function resolveDaveProtocolVersion(int $protocolVersion): int
    {
        return $this->getCoordinator()->resolveDaveProtocolVersion($protocolVersion);
    }

    /** Delegates to {@see \Discord\Voice\Dave\GatewayCoordinator::initializeDaveRuntimeState()}. */
    protected function initializeDaveRuntimeState(int $protocolVersion, bool $resetState = false): bool
    {
        return $this->getCoordinator()->initializeDaveRuntimeState($protocolVersion, $resetState);
    }

    /** Delegates to {@see \Discord\Voice\Dave\GatewayCoordinator::sendDaveKeyPackage()}. */
    protected function sendDaveKeyPackage(): void
    {
        $this->getCoordinator()->sendDaveKeyPackage();
    }

    /** Records the last gateway sequence in the DAVE state and mirrors it into `$this->data['seq']` for resume. */
    protected function recordGatewaySequence(?int $sequence): void
    {
        $this->daveState->recordGatewaySequence($sequence);

        if ($sequence !== null) {
            $this->data['seq'] = $sequence;
        }
    }

    /** Handles a VOICE_DISCONNECTED close opcode (logs it; the reconnect path is driven elsewhere). */
    public function handleCloseVoiceDisconnected(Payload $data): void
    {
        $this->getLogger()->debug('Voice disconnected close opcode received.', ['data' => $data]);
    }

    /** The MLS group id for this connection: the channel id, falling back to the guild id. */
    protected function resolveDaveGroupId(): int|string|null
    {
        $channelId = $this->vc->channel->id;
        if ($channelId !== null) {
            return $channelId;
        }

        return $this->vc->channel->guild_id ?? null;
    }

    /** The active DAVE protocol version for this connection. */
    public function getDaveProtocolVersion(): int
    {
        return $this->daveState->protocolVersion;
    }

    /** The per-connection {@see DaveState}. */
    public function getDaveState(): DaveState
    {
        return $this->daveState;
    }

    /**
     * Sends a heartbeat to the voice WebSocket.
     */
    public function sendHeartbeat(): void
    {
        $this->send(VoicePayload::new(Op::VOICE_HEARTBEAT, $this->withSeqAck(['t' => (int) microtime(true)])));
        $this->getLogger()->debug('sending heartbeat');
        $this->vc->emit('ws-heartbeat', []);
    }

    /**
     * Handles the close event of the WebSocket connection.
     *
     * @param int    $op     The opcode of the close event.
     * @param string $reason The reason for closing the connection.
     */
    public function handleClose(int $op, string $reason): void
    {
        $this->getLogger()->warning('voice websocket closed', ['op' => $op, 'reason' => $reason]);
        $this->vc->emit('ws-close', [$op, $reason, $this]);

        if ($this->closed || $this->isSuperseded()) {
            $this->retire();

            return;
        }

        $this->closed = true;
        $this->vc->clientsConnected = [];

        $this->cancelHeartbeats();

        $critical = in_array($op, Op::getCriticalVoiceCloseCodes()) || $this->vc->userClose;
        $callEnded = in_array($op, self::CALL_ENDED_CLOSE_CODES, true);

        // Resuming carries on with the same UDP connection, keys and DAVE session, so they stay open for the next
        // connection. One that closes before it was resumed has failed to: the next identifies afresh.
        if (! $critical && ! $callEnded && $this->hasMediaSession() && ! ($this->vc->reconnecting && $this->vc->resumeFrom !== null)) {
            $this->vc->resumeFrom = $this;
            $this->vc->identifyAfresh = false;
        } else {
            $this->vc->resumeFrom = null;
            $this->vc->identifyAfresh = true;
            $this->closeMediaSession();
        }

        $this->socket->close();

        // Don't reconnect on a critical opcode or if closed by user.
        if ($critical) {
            $this->getLogger()->warning('received critical opcode - not reconnecting', ['op' => $op, 'reason' => $reason]);
            VoiceSessions::invalidate($this->discord, $this->vc->channel->guild_id);
            if ($op === Op::CLOSE_INVALID_SESSION) {
                $this->getLogger()->debug('sessions', ['voice_sessions' => $this->discord->voice_sessions]);
            }
            $this->giveUp();

            return;
        }

        if ($callEnded) {
            // Discord closes the old connection like this when it moves the call too, and says where to next.
            $this->getLogger()->warning('disconnected from the call, waiting for another voice server', ['op' => $op, 'reason' => $reason]);
            $this->getLoop()->addTimer(self::VOICE_SERVER_CHANGE_TIMEOUT, function (): void {
                if (! $this->vc->userClose && ! $this->retired && ! $this->isSuperseded()) {
                    $this->giveUp();
                }
            });

            return;
        }

        $this->getLogger()->warning('reconnecting in 2 seconds');

        // Retry connect after 2 seconds
        $this->getLoop()->addTimer(2, function (): void {
            // The client was closed, or moved to another voice server, in the meantime.
            if ($this->vc->userClose || $this->retired || $this->isSuperseded()) {
                return;
            }

            $this->vc->reconnecting = true;
            $this->vc->sentLoginFrame = false;
            $this->sentLoginFrame = false;

            $this->vc->boot();
        });
    }

    /**
     * Closes the client, which has no connection left.
     */
    protected function giveUp(): void
    {
        // prevent race conditions
        if ($this->vc->ready) {
            $this->vc->close();
        } elseif (! $this->vc->userClose) {
            // Refused before it was ever ready: whoever is waiting to join has to hear about it.
            $this->vc->emit('close');
        }
    }

    /**
     * Gives up this connection for good, without reconnecting, along with its UDP connection and DAVE session.
     *
     * @internal
     */
    public function retire(): void
    {
        $this->retired = true;

        if (isset($this->heartbeat)) {
            $this->getLoop()->cancelTimer($this->heartbeat);
            $this->heartbeat = null;
        }

        // Once a newer connection has taken the session over, it is no longer this one's to close.
        if ($this->vc->resumeFrom !== $this && ! $this->handedOver) {
            $this->closeMediaSession();
        }

        if (! $this->closed) {
            $this->closed = true;

            if (isset($this->socket)) {
                $this->socket->close();
            }
        }
    }

    /**
     * Whether the client has moved on to a newer voice gateway connection.
     */
    protected function isSuperseded(): bool
    {
        return $this->vc->gateway !== null && $this->vc->gateway !== $this;
    }

    /**
     * Whether this connection got as far as a session with a key and a UDP connection, which can be resumed.
     */
    protected function hasMediaSession(): bool
    {
        return $this->secretKey !== null && isset($this->vc->udp->ws) && $this->vc->udp->ws === $this && ! $this->vc->udp->isClosed();
    }

    /**
     * Closes the UDP connection, if it is this connection's, and the DAVE session.
     */
    protected function closeMediaSession(): void
    {
        if (isset($this->vc->udp) && (! isset($this->vc->udp->ws) || $this->vc->udp->ws === $this || ! $this->isSuperseded())) {
            $this->getLogger()->debug('closing UDP client');
            $this->vc->udp->close();
        }

        $this->daveState->close();
    }

    /**
     * Takes over the UDP connection, keys and DAVE session of the closed connection being resumed.
     */
    protected function takeOverMediaSession(WS $previous): void
    {
        $this->daveState = $previous->daveState;
        $this->secretKey = $previous->secretKey;
        $this->rawKey = $previous->rawKey;
        $this->mode = $previous->mode;
        $this->vc->udp->ws = $this;
        $previous->handedOver = true;
    }

    /**
     * The payload's `d` as plain arrays, for log context.
     *
     * @since 8.4.0
     */
    protected function payloadDataForLog(Payload $data): mixed
    {
        return json_decode(json_encode($data->d), true);
    }

    /**
     * Cancels the heartbeat timers: this socket's own and the voice client's.
     *
     * @since 8.4.0
     */
    protected function cancelHeartbeats(): void
    {
        if (isset($this->heartbeat)) {
            $this->getLoop()->cancelTimer($this->heartbeat);
            $this->heartbeat = null;
        }

        if (null !== $this->vc->heartbeat) {
            $this->getLoop()->cancelTimer($this->vc->heartbeat);
            $this->vc->heartbeat = null;
        }
    }

    /**
     * Handles sending the login frame to the voice WebSocket.
     *
     * This method sends the initial identification payload to the voice gateway
     * to establish the voice connection.
     *
     * @link https://discord.com/developers/docs/topics/voice-connections#establishing-a-voice-websocket-connection-example-voice-identify-payload
     */
    public function handleSendingOfLoginFrame(): void
    {
        if ($this->sentLoginFrame) {
            return;
        }

        // Only a reconnect may resume; initial connects already have the VOICE_STATE_UPDATE session id.
        if ($this->canResume()) {
            if ($this->vc->resumeFrom !== null && $this->vc->resumeFrom !== $this) {
                $this->takeOverMediaSession($this->vc->resumeFrom);
            }

            $this->handleResume();
            $this->markLoginFrameSent();

            return;
        }

        $data = [
            'server_id' => $this->vc->channel->guild_id,
            'user_id' => $this->data['user_id'],
            'token' => $this->data['token'],
            'max_dave_protocol_version' => $this->maxDaveProtocolVersion,
        ];
        if (null !== $sessionId = VoiceSessions::sessionId($this->discord, $this->vc->channel->guild_id)) {
            $this->data['session'] = $sessionId;
            $data['session_id'] = $sessionId;
        }

        $payload = VoicePayload::new(Op::VOICE_IDENTIFY, $data);

        $this->getLogger()->debug('sending identify', ['op' => $payload->op]);

        $this->send($payload);
        $this->markLoginFrameSent();
    }

    /**
     * Whether this connection should resume rather than identify: only a
     * reconnect that still has its token, a voice session id and the media
     * session of the connection that closed may resume.
     *
     * @since 8.4.0
     */
    protected function canResume(): bool
    {
        return $this->vc->reconnecting
            && ! $this->vc->identifyAfresh
            && isset($this->data['token'])
            && null !== VoiceSessions::sessionId($this->discord, $this->vc->channel->guild_id);
    }

    /**
     * Records that identify or resume went out, on this socket and on the voice client.
     *
     * @since 8.4.0
     */
    protected function markLoginFrameSent(): void
    {
        $this->sentLoginFrame = true;
        $this->vc->sentLoginFrame = true;
    }

    /**
     * Adds the last received gateway sequence as `seq_ack`, which heartbeats and
     * resumes carry from voice gateway v8.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     *
     * @since 8.4.0
     */
    protected function withSeqAck(array $data): array
    {
        if ($this->daveState->lastReceivedSequence !== null) {
            $data['seq_ack'] = $this->daveState->lastReceivedSequence;
        }

        return $data;
    }

    /**
     * Resumes a previously established voice connection.
     */
    protected function handleResume(): void
    {
        $payload = VoicePayload::new(Op::VOICE_RESUME, $this->withSeqAck([
            'server_id' => $this->vc->channel->guild_id,
            'session_id' => VoiceSessions::sessionId($this->discord, $this->vc->channel->guild_id),
            'token' => $this->data['token'],
            'max_dave_protocol_version' => $this->maxDaveProtocolVersion,
        ]));

        $this->getLogger()->debug('sending identify (resume)', ['packet' => $payload->__debugInfo()]);

        $this->send($payload);
    }

    /**
     * Returns the secret key for voice encryption.
     *
     * @internal
     */
    public function getSecretKey(): ?string
    {
        return $this->secretKey;
    }

    /**
     * Returns the negotiated transport encryption mode.
     *
     * @throws \ValueError If {@see self::$mode} was set to a mode this library does not implement.
     *
     * @since 8.2.0
     *
     * @internal
     */
    public function getEncryptionMode(): EncryptionMode
    {
        return EncryptionMode::from($this->mode);
    }

    /**
     * Returns the raw secret key array.
     *
     * @internal
     */
    public function getRawKey(): ?array
    {
        return $this->rawKey;
    }

    /**
     * Redacts sensitive cryptographic material from debug output.
     */
    public function __debugInfo(): array
    {
        $info = get_object_vars($this);
        if (isset($info['secretKey'])) {
            $info['secretKey'] = '[REDACTED]';
        }
        if (isset($info['rawKey'])) {
            $info['rawKey'] = '[REDACTED]';
        }

        return $info;
    }
}
