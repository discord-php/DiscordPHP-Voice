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

use Discord\Voice\VoiceClient;
use Psr\Log\LoggerInterface;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\PromiseInterface;
use React\Stream\ThroughStream;

use function React\Promise\reject;

/**
 * Bidirectional PCM audio bridge between a DiscordPHP-Voice {@see VoiceClient}
 * and a Rigmesh audio device or mixer bus (48 kHz, stereo, signed 16-bit LE).
 *
 * Outbound pulls 20 ms frames from Rigmesh into `VoiceClient::playRawStream()`.
 * Inbound forwards decoded Discord PCM frames to a fixed device or per-user
 * routed strip with bounded backpressure so the event loop never stalls.
 */
class RigmeshAudioBridge
{
    public const SAMPLE_RATE_HZ = 48000;
    public const CHANNELS = 2;
    public const FRAME_SAMPLES = 960;
    public const FRAME_BYTES = 3840;
    public const FRAME_INTERVAL_SECONDS = 0.02;
    public const MAX_PENDING_WRITES = 8;
    public const MAX_CONSECUTIVE_ERRORS = 10;

    protected ?RigmeshIpcClient $ipcClient;
    protected ?RigmeshLocalMixerAdapter $localMixer;
    protected LoopInterface $loop;
    protected ?LoggerInterface $logger;

    protected bool $inboundAttached = false;
    protected ?\Closure $inboundRouter = null;
    protected int $inboundSampleRateHz = self::SAMPLE_RATE_HZ;
    protected int $inboundChannels = self::CHANNELS;
    protected int $pendingWrites = 0;

    /** @var array<TimerInterface> */
    protected array $outboundTimers = [];

    /** @var array<ThroughStream> */
    protected array $outboundStreams = [];

    protected int $framesRead = 0;
    protected int $framesWritten = 0;
    protected int $framesDropped = 0;
    protected int $readErrors = 0;
    protected int $writeErrors = 0;
    protected int $silencePads = 0;

    public function __construct(
        ?RigmeshIpcClient $ipcClient = null,
        ?LoopInterface $loop = null,
        ?LoggerInterface $logger = null,
        ?RigmeshLocalMixerAdapter $localMixer = null
    ) {
        $this->ipcClient = $ipcClient;
        $this->loop = $loop ?? Loop::get();
        $this->logger = $logger;
        $this->localMixer = $localMixer;
    }

    /**
     * Creates a readable 20 ms s16le stereo PCM stream fed from a Rigmesh audio device.
     *
     * Options:
     *  - `frame_samples` (int, default 960)
     *  - `sample_rate_hz` (int, default 48000)
     *  - `channels` (int, default 2)
     *  - `interval_seconds` (float, default 0.02)
     *  - `pad_silence` (bool, default true)
     *  - `max_errors` (int, default 10)
     *  - `read_handler` (callable(string, int, int, int): PromiseInterface|string) optional custom puller
     *
     * @param string               $deviceId Rigmesh device ID (e.g. `virt-stream-out`, `mic-1`).
     * @param array<string, mixed> $options
     */
    public function createOutboundPcmStream(string $deviceId, array $options = []): ThroughStream
    {
        if (trim($deviceId) === '') {
            throw new \InvalidArgumentException('deviceId must be non-empty.');
        }

        $frameSamples = isset($options['frame_samples']) && is_int($options['frame_samples']) && $options['frame_samples'] > 0
            ? $options['frame_samples']
            : self::FRAME_SAMPLES;
        $sampleRateHz = isset($options['sample_rate_hz']) && is_int($options['sample_rate_hz']) && $options['sample_rate_hz'] >= 8000
            ? $options['sample_rate_hz']
            : self::SAMPLE_RATE_HZ;
        $channels = isset($options['channels']) && is_int($options['channels']) && $options['channels'] >= 1 && $options['channels'] <= 2
            ? $options['channels']
            : self::CHANNELS;
        $interval = isset($options['interval_seconds']) && (is_int($options['interval_seconds']) || is_float($options['interval_seconds'])) && $options['interval_seconds'] > 0
            ? (float) $options['interval_seconds']
            : self::FRAME_INTERVAL_SECONDS;
        $padSilence = ! array_key_exists('pad_silence', $options) || (bool) $options['pad_silence'];
        $maxErrors = isset($options['max_errors']) && is_int($options['max_errors']) && $options['max_errors'] > 0
            ? $options['max_errors']
            : self::MAX_CONSECUTIVE_ERRORS;
        $silenceFrame = str_repeat("\x00", $frameSamples * $channels * 2);

        /** @var callable(string, int, int, int): mixed|null $readHandler */
        $readHandler = isset($options['read_handler']) && is_callable($options['read_handler'])
            ? $options['read_handler']
            : null;

        $stream = new ThroughStream();
        $inFlight = false;
        $stopped = false;
        $consecutiveErrors = 0;
        $streamKey = spl_object_id($stream);

        $cleanup = function () use (&$stopped, $streamKey, $stream): void {
            if ($stopped) {
                return;
            }
            $stopped = true;
            if (isset($this->outboundTimers[$streamKey])) {
                $this->loop->cancelTimer($this->outboundTimers[$streamKey]);
                unset($this->outboundTimers[$streamKey]);
            }
            unset($this->outboundStreams[$streamKey]);
            if ($stream->isWritable()) {
                $stream->end();
            }
        };

        $handlePcm = function (string $pcm) use (&$consecutiveErrors, &$stopped, $padSilence, $silenceFrame, $stream): void {
            if ($stopped || ! $stream->isWritable()) {
                return;
            }

            $consecutiveErrors = 0;
            if ($pcm === '') {
                if ($padSilence) {
                    $this->silencePads++;
                    $stream->write($silenceFrame);
                }

                return;
            }

            $this->framesRead++;
            $stream->write($pcm);
        };

        $handleFailure = function (\Throwable $e) use (&$consecutiveErrors, &$stopped, $maxErrors, $padSilence, $silenceFrame, $deviceId, $cleanup, $stream): void {
            if ($stopped) {
                return;
            }

            $this->readErrors++;
            $consecutiveErrors++;
            $this->logger?->warning('Rigmesh outbound audio read failed', [
                'device_id' => $deviceId,
                'consecutive_errors' => $consecutiveErrors,
                'error_class' => $e::class,
            ]);

            if ($consecutiveErrors >= $maxErrors) {
                $cleanup();

                return;
            }

            if ($padSilence && $stream->isWritable()) {
                $this->silencePads++;
                $stream->write($silenceFrame);
            }
        };

        $timer = $this->loop->addPeriodicTimer($interval, function () use (
            &$inFlight,
            &$stopped,
            $deviceId,
            $frameSamples,
            $sampleRateHz,
            $channels,
            $readHandler,
            $handlePcm,
            $handleFailure,
            $cleanup
        ): void {
            if ($stopped || $inFlight) {
                return;
            }

            if ($readHandler === null && $this->ipcClient === null) {
                $handleFailure(new \RuntimeException('No Rigmesh IPC client or read handler configured.'));
                $cleanup();

                return;
            }

            $inFlight = true;

            try {
                if ($readHandler !== null) {
                    $result = $readHandler($deviceId, $frameSamples, $sampleRateHz, $channels);
                } else {
                    $result = $this->ipcClient->audioRead($deviceId, $frameSamples, $sampleRateHz, $channels);
                }
            } catch (\Throwable $e) {
                $inFlight = false;
                $handleFailure($e);

                return;
            }

            if ($result instanceof PromiseInterface) {
                $result->then(
                    function (mixed $response) use (&$inFlight, $handlePcm, $handleFailure): void {
                        $inFlight = false;
                        if (is_array($response) && isset($response['payload']) && is_string($response['payload'])) {
                            $handlePcm($response['payload']);

                            return;
                        }
                        if (is_string($response)) {
                            $handlePcm($response);

                            return;
                        }
                        $handleFailure(new \RuntimeException('Unexpected Rigmesh audio-read response payload.'));
                    },
                    function (\Throwable $e) use (&$inFlight, $handleFailure): void {
                        $inFlight = false;
                        $handleFailure($e);
                    }
                );

                return;
            }

            $inFlight = false;
            if (is_string($result)) {
                $handlePcm($result);

                return;
            }
            if (is_array($result) && isset($result['payload']) && is_string($result['payload'])) {
                $handlePcm($result['payload']);

                return;
            }

            $handleFailure(new \RuntimeException('Unexpected Rigmesh audio-read response payload.'));
        });

        $this->outboundTimers[$streamKey] = $timer;
        $this->outboundStreams[$streamKey] = $stream;

        $stream->on('close', $cleanup);
        $stream->on('end', $cleanup);

        return $stream;
    }

    /**
     * Streams audio from a Rigmesh device or bus into a DiscordPHP-Voice {@see VoiceClient}.
     *
     * Optionally configures mix-minus exclusion before starting playback when both
     * `mix_minus_bus` and `mix_minus_exclude_strip` options are provided.
     *
     * @param array<string, mixed> $options
     *
     * @return PromiseInterface<mixed>
     */
    public function streamDeviceToVoice(VoiceClient $vc, string $deviceId, array $options = []): PromiseInterface
    {
        $channels = isset($options['channels']) && is_int($options['channels']) && $options['channels'] >= 1 && $options['channels'] <= 2
            ? $options['channels']
            : self::CHANNELS;
        $sampleRateHz = isset($options['sample_rate_hz']) && is_int($options['sample_rate_hz']) && $options['sample_rate_hz'] >= 8000
            ? $options['sample_rate_hz']
            : self::SAMPLE_RATE_HZ;

        try {
            $stream = $this->createOutboundPcmStream($deviceId, $options);
        } catch (\Throwable $e) {
            return reject($e);
        }

        $this->configureOptionalMixMinus($options);

        $closeStream = static function () use ($stream): void {
            if ($stream->isWritable()) {
                $stream->end();
            }
            $stream->close();
        };

        return $vc->playRawStream($stream, $channels, $sampleRateHz)->then(
            static function (mixed $value) use ($closeStream): mixed {
                $closeStream();

                return $value;
            },
            static function (\Throwable $e) use ($closeStream): PromiseInterface {
                $closeStream();

                return reject($e);
            }
        );
    }

    /**
     * Attaches inbound Discord voice forwarding to a fixed Rigmesh device ID or a
     * per-user router callback `fn (string $userId, int $ssrc): ?string`.
     *
     * @param string|callable(string, int): ?string $targetDevice
     * @param array<string, mixed>                  $options
     */
    public function attachInbound(string|callable $targetDevice, array $options = []): void
    {
        if (is_string($targetDevice)) {
            if (trim($targetDevice) === '') {
                throw new \InvalidArgumentException('targetDevice must be non-empty.');
            }
            $fixed = $targetDevice;
            $this->inboundRouter = static fn (string $userId, int $ssrc): string => $fixed;
        } else {
            $this->inboundRouter = \Closure::fromCallable($targetDevice);
        }

        $this->inboundSampleRateHz = isset($options['sample_rate_hz']) && is_int($options['sample_rate_hz']) && $options['sample_rate_hz'] >= 8000
            ? $options['sample_rate_hz']
            : self::SAMPLE_RATE_HZ;
        $this->inboundChannels = isset($options['channels']) && is_int($options['channels']) && $options['channels'] >= 1 && $options['channels'] <= 2
            ? $options['channels']
            : self::CHANNELS;
        $this->inboundAttached = true;

        $this->configureOptionalMixMinus($options);
    }

    /**
     * Forwards a decoded inbound Discord PCM frame to the configured Rigmesh device.
     *
     * Uses bounded backpressure ({@see MAX_PENDING_WRITES}) so slow IPC writes drop
     * excess frames instead of blocking or leaking memory on the DiscordPHP loop.
     */
    public function handleInboundPcm(string $pcmS16le, string $userId, int $ssrc): void
    {
        if (! $this->inboundAttached || $this->inboundRouter === null || $pcmS16le === '') {
            return;
        }

        $deviceId = ($this->inboundRouter)($userId, $ssrc);
        if (! is_string($deviceId) || trim($deviceId) === '') {
            return;
        }

        if ($this->pendingWrites >= self::MAX_PENDING_WRITES) {
            $this->framesDropped++;

            return;
        }

        if ($this->ipcClient === null) {
            $this->framesDropped++;

            return;
        }

        $this->pendingWrites++;

        try {
            $promise = $this->ipcClient->audioWrite(
                $deviceId,
                $pcmS16le,
                $this->inboundSampleRateHz,
                $this->inboundChannels
            );
        } catch (\Throwable $e) {
            $this->pendingWrites = max(0, $this->pendingWrites - 1);
            $this->writeErrors++;
            $this->logger?->warning('Rigmesh inbound audio write threw synchronously', [
                'device_id' => $deviceId,
                'error_class' => $e::class,
            ]);

            return;
        }

        $promise->then(
            function (): void {
                $this->pendingWrites = max(0, $this->pendingWrites - 1);
                $this->framesWritten++;
            },
            function (\Throwable $e) use ($deviceId): void {
                $this->pendingWrites = max(0, $this->pendingWrites - 1);
                $this->writeErrors++;
                $this->logger?->warning('Rigmesh inbound audio write failed', [
                    'device_id' => $deviceId,
                    'error_class' => $e::class,
                ]);
            }
        );
    }

    /**
     * Detaches inbound Discord PCM forwarding without closing existing outbound streams.
     */
    public function detachInbound(): void
    {
        $this->inboundAttached = false;
        $this->inboundRouter = null;
    }

    /**
     * Detaches inbound forwarding and stops all active outbound timers and streams.
     */
    public function stop(): void
    {
        $this->detachInbound();

        foreach ($this->outboundTimers as $key => $timer) {
            $this->loop->cancelTimer($timer);
            unset($this->outboundTimers[$key]);
        }

        $streams = $this->outboundStreams;
        $this->outboundStreams = [];
        foreach ($streams as $stream) {
            if ($stream->isWritable()) {
                $stream->end();
            }
            $stream->close();
        }
    }

    /**
     * Returns bounded operational counters only — never audio bytes, user IDs, or tokens.
     *
     * @return array{
     *     inbound_attached: bool,
     *     active_outbound_streams: int,
     *     pending_writes: int,
     *     frames_read: int,
     *     frames_written: int,
     *     frames_dropped: int,
     *     read_errors: int,
     *     write_errors: int,
     *     silence_pads: int
     * }
     */
    public function getStats(): array
    {
        return [
            'inbound_attached' => $this->inboundAttached,
            'active_outbound_streams' => count($this->outboundStreams),
            'pending_writes' => $this->pendingWrites,
            'frames_read' => $this->framesRead,
            'frames_written' => $this->framesWritten,
            'frames_dropped' => $this->framesDropped,
            'read_errors' => $this->readErrors,
            'write_errors' => $this->writeErrors,
            'silence_pads' => $this->silencePads,
        ];
    }

    /**
     * Applies optional mix-minus exclusion on either the local mixer adapter or IPC client.
     *
     * @param array<string, mixed> $options
     */
    protected function configureOptionalMixMinus(array $options): void
    {
        $busId = $options['mix_minus_bus'] ?? null;
        if (! is_string($busId) || trim($busId) === '') {
            return;
        }

        $exclude = isset($options['mix_minus_exclude_strip']) && is_string($options['mix_minus_exclude_strip'])
            ? $options['mix_minus_exclude_strip']
            : null;

        if ($this->localMixer !== null) {
            $this->localMixer->applyMixMinus($busId, $exclude);

            return;
        }

        if ($this->ipcClient !== null) {
            $this->ipcClient->audioMixMinus($busId, $exclude)->then(
                static function (): void {
                },
                function (\Throwable $e) use ($busId): void {
                    $this->logger?->warning('Rigmesh mix-minus configuration failed', [
                        'bus_id' => $busId,
                        'error_class' => $e::class,
                    ]);
                }
            );
        }
    }
}
