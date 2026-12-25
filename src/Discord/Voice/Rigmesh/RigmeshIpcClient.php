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

namespace Discord\Voice\Rigmesh;

use Discord\Voice\Exceptions\Libraries\RigmeshNotAvailableException;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use React\Socket\ConnectionInterface;
use React\Socket\Connector;
use React\Socket\ConnectorInterface;

use function React\Promise\reject;

/**
 * Non-blocking loopback RM01 IPC client for a local Rigmesh node (`rigmesh.ipc.v1`).
 *
 * Works on PHP 8.3+ with zero Rigmesh Composer dependencies. Strictly dials
 * loopback hosts with DNS disabled and never exposes or logs auth tokens.
 */
class RigmeshIpcClient
{
    public const OP_PATTERN = '/^[a-z][a-z0-9_.-]{0,63}$/D';
    public const DEFAULT_TIMEOUT_SECONDS = 3.0;

    protected IpcDiscovery $discovery;
    protected LoopInterface $loop;
    protected ConnectorInterface $connector;
    protected Rm01Codec $codec;
    protected float $defaultTimeoutSeconds;

    public function __construct(
        ?IpcDiscovery $discovery = null,
        ?LoopInterface $loop = null,
        ?ConnectorInterface $connector = null,
        ?Rm01Codec $codec = null,
        float $defaultTimeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS
    ) {
        if (! is_finite($defaultTimeoutSeconds) || $defaultTimeoutSeconds <= 0.0) {
            throw new \InvalidArgumentException('defaultTimeoutSeconds must be a positive finite number.');
        }

        $this->discovery = $discovery ?? new IpcDiscovery();
        $this->loop = $loop ?? Loop::get();
        $this->defaultTimeoutSeconds = $defaultTimeoutSeconds;
        $this->connector = $connector ?? new Connector(
            ['dns' => false, 'timeout' => $defaultTimeoutSeconds],
            $this->loop
        );
        $this->codec = $codec ?? new Rm01Codec();
    }

    /**
     * Returns whether a valid local Rigmesh IPC endpoint is currently discoverable.
     */
    public function isAvailable(): bool
    {
        return $this->discovery->discover() !== null;
    }

    /**
     * Returns redacted endpoint metadata without exposing the IPC authentication token.
     *
     * @return array{host: string, port: int, pid: int, php_version: string|null, schema: string}|null
     */
    public function getEndpointInfo(): ?array
    {
        $endpoint = $this->discovery->discover();
        if ($endpoint === null) {
            return null;
        }

        return [
            'schema' => IpcDiscovery::SCHEMA,
            'host' => $endpoint['host'],
            'port' => $endpoint['port'],
            'pid' => $endpoint['pid'],
            'php_version' => $endpoint['php_version'],
        ];
    }

    /**
     * Sends a single authenticated RM01 IPC request over loopback TCP.
     *
     * @param string               $op             IPC operation name.
     * @param array<string, mixed> $header         Additional JSON header fields.
     * @param string               $payload        Optional raw binary payload bytes.
     * @param float|null           $timeoutSeconds Optional per-request timeout override.
     *
     * @return PromiseInterface<array{header: array<string, mixed>, payload: string}>
     */
    public function request(
        string $op,
        array $header = [],
        string $payload = '',
        ?float $timeoutSeconds = null
    ): PromiseInterface {
        if (preg_match(self::OP_PATTERN, $op) !== 1) {
            return reject(new \InvalidArgumentException("Invalid Rigmesh IPC op name \"{$op}\"."));
        }

        $timeout = $timeoutSeconds ?? $this->defaultTimeoutSeconds;
        if (! is_finite($timeout) || $timeout <= 0.0) {
            return reject(new \InvalidArgumentException('timeoutSeconds must be a positive finite number.'));
        }

        $endpoint = $this->discovery->discover();
        if ($endpoint === null) {
            return reject(RigmeshNotAvailableException::ipcUnavailable($this->discovery->getStateDir()));
        }

        $requestHeader = $header;
        $requestHeader['op'] = $op;
        $requestHeader['token'] = $endpoint['token'];

        try {
            $encoded = $this->codec->encode($requestHeader, $payload);
        } catch (\Throwable $e) {
            return reject($e);
        }

        $host = str_contains($endpoint['host'], ':') ? "[{$endpoint['host']}]" : $endpoint['host'];
        $uri = "{$host}:{$endpoint['port']}";

        /** @var Deferred<array{header: array<string, mixed>, payload: string}> $deferred */
        $deferred = new Deferred();
        $settled = false;
        /** @var ConnectionInterface|null $activeConn */
        $activeConn = null;
        /** @var TimerInterface|null $timer */
        $timer = null;

        $finish = function (bool $ok, mixed $value) use (&$settled, &$activeConn, &$timer, $deferred): void {
            if ($settled) {
                return;
            }
            $settled = true;

            if ($timer !== null) {
                $this->loop->cancelTimer($timer);
                $timer = null;
            }
            if ($activeConn !== null) {
                $activeConn->close();
                $activeConn = null;
            }

            if ($ok) {
                $deferred->resolve($value);
            } else {
                $deferred->reject($value);
            }
        };

        $connectPromise = $this->connector->connect($uri);
        $timer = $this->loop->addTimer($timeout, function () use (&$connectPromise, $op, $timeout, $finish): void {
            $connectPromise->cancel();
            $finish(false, new \RuntimeException("Rigmesh IPC request \"{$op}\" timed out after {$timeout}s."));
        });

        $connectPromise->then(
            function (ConnectionInterface $conn) use (&$settled, &$activeConn, $encoded, $finish): void {
                if ($settled) {
                    $conn->close();

                    return;
                }

                $activeConn = $conn;
                $buffer = '';

                $conn->on('data', function (string $chunk) use (&$buffer, $finish): void {
                    $buffer .= $chunk;

                    try {
                        $frames = $this->codec->drain($buffer);
                    } catch (\Throwable $e) {
                        $finish(false, RigmeshNotAvailableException::fromRuntimeError('Malformed Rigmesh IPC response: '.$e->getMessage()));

                        return;
                    }

                    if ($frames === []) {
                        return;
                    }

                    $frame = $frames[0];
                    if (isset($frame['header']['error']) && is_string($frame['header']['error']) && $frame['header']['error'] !== '') {
                        $finish(false, new \RuntimeException($frame['header']['error']));

                        return;
                    }

                    $finish(true, $frame);
                });

                $conn->on('error', function (\Throwable $e) use ($finish): void {
                    $finish(false, new \RuntimeException('Rigmesh IPC connection error: '.$e->getMessage(), 0, $e));
                });

                $conn->on('close', function () use ($finish): void {
                    $finish(false, new \RuntimeException('Rigmesh IPC connection closed before a response was received.'));
                });

                $conn->write($encoded);
            },
            function (\Throwable $e) use ($finish): void {
                $finish(false, RigmeshNotAvailableException::fromRuntimeError('Failed to connect to Rigmesh IPC: '.$e->getMessage()));
            }
        );

        return $deferred->promise();
    }

    /**
     * Queries node status.
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function status(): PromiseInterface
    {
        return $this->requestHeader('status');
    }

    /**
     * Lists audio devices exposed by the local Rigmesh node.
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function audioDevices(): PromiseInterface
    {
        return $this->requestHeader('audio-devices');
    }

    /**
     * Reads the current Rigmesh audio mixer state.
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function audioState(): PromiseInterface
    {
        return $this->requestHeader('audio-state');
    }

    /**
     * Reads raw signed 16-bit little-endian PCM frames from a Rigmesh audio device.
     *
     * @return PromiseInterface<array{header: array<string, mixed>, payload: string}>
     */
    public function audioRead(
        string $deviceId,
        int $frameCount = 960,
        int $sampleRateHz = 48000,
        int $channels = 2
    ): PromiseInterface {
        return $this->request('audio-read', [
            'device_id' => $deviceId,
            'frame_count' => $frameCount,
            'sample_rate_hz' => $sampleRateHz,
            'channels' => $channels,
            'codec' => 's16le',
        ]);
    }

    /**
     * Writes raw signed 16-bit little-endian PCM frames to a Rigmesh audio device.
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function audioWrite(
        string $deviceId,
        string $pcmS16le,
        int $sampleRateHz = 48000,
        int $channels = 2
    ): PromiseInterface {
        return $this->requestHeader('audio-write', [
            'device_id' => $deviceId,
            'sample_rate_hz' => $sampleRateHz,
            'channels' => $channels,
            'codec' => 's16le',
        ], $pcmS16le);
    }

    /**
     * Updates a Rigmesh mixer input strip (gain, pan, mute, solo, DSP, etc.).
     *
     * @param array<string, mixed> $updates
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function audioStripSet(string $channelId, array $updates): PromiseInterface
    {
        return $this->requestHeader('audio-strip-set', [
            'channel_id' => $channelId,
            'updates' => $updates,
        ]);
    }

    /**
     * Updates a Rigmesh mixer output bus.
     *
     * @param array<string, mixed> $updates
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function audioBusSet(string $busId, array $updates): PromiseInterface
    {
        return $this->requestHeader('audio-bus-set', [
            'bus_id' => $busId,
            'updates' => $updates,
        ]);
    }

    /**
     * Updates a routing matrix crosspoint between a strip and a bus.
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function audioRouteSet(
        string $stripId,
        string $busId,
        bool $enabled,
        float $sendGainDb = 0.0,
        bool $preFader = false
    ): PromiseInterface {
        return $this->requestHeader('audio-route-set', [
            'strip_id' => $stripId,
            'bus_id' => $busId,
            'enabled' => $enabled,
            'send_gain_db' => $sendGainDb,
            'pre_fader' => $preFader,
        ]);
    }

    /**
     * Configures mix-minus exclusion on a bus (prevents hearing a caller's own voice back).
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function audioMixMinus(string $busId, ?string $excludeStripId): PromiseInterface
    {
        return $this->requestHeader('audio-mix-minus', [
            'bus_id' => $busId,
            'exclude_strip_id' => $excludeStripId,
        ]);
    }

    /**
     * Loads a named audio mixer scene.
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function audioSceneLoad(string $scene): PromiseInterface
    {
        return $this->requestHeader('audio-scene-load', [
            'name' => $scene,
            'scene' => $scene,
        ]);
    }

    /**
     * Triggers master panic mute and emergency stop on the local Rigmesh audio server.
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function audioPanicMute(): PromiseInterface
    {
        return $this->requestHeader('audio-panic-mute');
    }

    /**
     * Starts a server-side multi-track WAV recording session on the Rigmesh node.
     *
     * @param list<string> $tracks
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function audioRecordStart(string $sessionName, array $tracks = ['B3']): PromiseInterface
    {
        return $this->requestHeader('audio-record-start', [
            'session_name' => $sessionName,
            'tracks' => array_values($tracks),
        ]);
    }

    /**
     * Stops the active server-side recording session on the Rigmesh node.
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function audioRecordStop(): PromiseInterface
    {
        return $this->requestHeader('audio-record-stop');
    }

    /**
     * Dispatches a capability-delegated workload through the local Rigmesh node.
     *
     * @param array<string, mixed> $requirement
     * @param array<string, mixed> $payload
     * @param float|null           $timeoutSeconds
     *
     * @return PromiseInterface<array{header: array<string, mixed>, payload: string}>
     */
    public function delegate(array $requirement, array $payload = [], ?float $timeoutSeconds = null): PromiseInterface
    {
        try {
            $encodedPayload = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (\JsonException $e) {
            return reject(new \InvalidArgumentException('Delegate payload is not JSON-encodable.', 0, $e));
        }

        $header = [
            'capability_requirement' => $requirement,
        ];
        if (isset($payload['workload_id']) && is_string($payload['workload_id'])) {
            $header['workload_id'] = $payload['workload_id'];
        }

        return $this->request('delegate', $header, $encodedPayload, $timeoutSeconds);
    }

    /**
     * Helper returning only the decoded RM01 response header array.
     *
     * @param array<string, mixed> $header
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    protected function requestHeader(string $op, array $header = [], string $payload = ''): PromiseInterface
    {
        return $this->request($op, $header, $payload)->then(
            static fn (array $frame): array => $frame['header']
        );
    }
}
