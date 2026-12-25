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
use Discord\Voice\VoiceClient;
use Psr\Log\LoggerInterface;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Opt-in fail-soft TTS and audio transcode offload bridge for DiscordPHP-Voice.
 *
 * Matches the caps and timeout bounds of `Valgorithms\Rigmesh\Discord\Voice\MeshVoiceOffloadBridge`
 * while remaining PHP 8.3+-compatible with zero hard Rigmesh dependencies. Supports:
 *  1. A duck-typed `MeshVoiceOffloadBridge` instance (PHP 8.6+ optional dependency)
 *  2. A local `RigmeshIpcClient` dispatching over `delegate`
 *  3. Any injectable async transport callable `fn (string $op, array $payload): mixed`
 */
class RigmeshVoiceOffload
{
    public const OP_TTS_SYNTHESIZE = 'audio.tts_synthesize';
    public const OP_TRANSCODE = 'audio.transcode';

    public const MAX_TTS_TEXT_LENGTH = 2048;
    public const MAX_TTS_TEXT_BYTES = 8192;
    public const MAX_AUDIO_INPUT_BYTES = 4194304;
    public const MAX_AUDIO_OUTPUT_BYTES = 8388608;
    public const MAX_FIRST_CHUNK_TIMEOUT_SECONDS = 1.5;
    public const DEFAULT_TIMEOUT_SECONDS = 1.5;

    /** @var list<string> */
    public const ALLOWED_FORMATS = ['pcm_s16le', 'opus', 'ogg', 'wav'];

    public const VOICE_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/D';

    protected ?object $bridge;
    protected ?RigmeshIpcClient $ipcClient;
    protected ?\Closure $transport;
    protected LoopInterface $loop;
    protected ?LoggerInterface $logger;
    protected float $defaultTimeoutSeconds;

    /**
     * @param callable(string, array<string, mixed>): mixed|null $transport
     */
    public function __construct(
        ?object $bridge = null,
        ?RigmeshIpcClient $ipcClient = null,
        ?callable $transport = null,
        ?LoopInterface $loop = null,
        ?LoggerInterface $logger = null,
        float $defaultTimeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS
    ) {
        if ($bridge !== null && (! method_exists($bridge, 'synthesizeTts') || ! method_exists($bridge, 'transcode'))) {
            throw new \InvalidArgumentException('Offload bridge object must implement synthesizeTts() and transcode().');
        }

        $this->bridge = $bridge;
        $this->ipcClient = $ipcClient;
        $this->transport = $transport !== null ? \Closure::fromCallable($transport) : null;
        $this->loop = $loop ?? Loop::get();
        $this->logger = $logger;
        $this->defaultTimeoutSeconds = static::clampTimeout($defaultTimeoutSeconds);
    }

    /**
     * Offloads TTS synthesis with strict text caps and <= 1.5 s first-chunk timeout.
     *
     * @param array<string, mixed> $options
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function synthesizeTts(string $text, array $options = []): PromiseInterface
    {
        try {
            $textChars = static::validateTtsText($text);
            $timeout = $this->resolveTimeout($options);
            $format = static::validateOptionalFormat($options['format'] ?? null, 'ogg');
            $safeOptions = static::filterTtsOptions($options);
        } catch (\InvalidArgumentException $e) {
            return reject($e);
        }

        if ($this->bridge !== null) {
            $bridgeOptions = array_merge($safeOptions, [
                'format' => $format,
                'timeout_seconds' => $timeout,
            ]);

            try {
                $raw = $this->bridge->{'synthesizeTts'}($text, $bridgeOptions);
            } catch (\Throwable $e) {
                $reason = static::classifyThrowable($e);
                $this->logFallback(self::OP_TTS_SYNTHESIZE, $reason, $timeout, ['text_chars' => $textChars, 'format' => $format], $e::class);

                return resolve($this->fallbackResult(self::OP_TTS_SYNTHESIZE, $reason, $timeout));
            }

            return $this->awaitNormalized($raw, self::OP_TTS_SYNTHESIZE, $format, $timeout, ['text_chars' => $textChars, 'format' => $format]);
        }

        $payload = array_merge($safeOptions, [
            'text' => $text,
            'format' => $format,
            'timeout_seconds' => $timeout,
        ]);

        return $this->dispatchOffload(self::OP_TTS_SYNTHESIZE, $payload, $format, $timeout, [
            'text_chars' => $textChars,
            'format' => $format,
        ]);
    }

    /**
     * Offloads audio transcoding with strict size caps, format allowlist, and <= 1.5 s timeout.
     *
     * @param array<string, mixed> $options
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function transcode(string $inputBytes, string $targetFormat, array $options = []): PromiseInterface
    {
        try {
            $inputLength = strlen($inputBytes);
            if ($inputLength === 0) {
                throw new \InvalidArgumentException('Audio input must be non-empty.');
            }
            if ($inputLength > self::MAX_AUDIO_INPUT_BYTES) {
                throw new \InvalidArgumentException('Audio input exceeds maximum size of 4194304 bytes.');
            }
            static::validateFormat($targetFormat, 'targetFormat');
            $timeout = $this->resolveTimeout($options);
            $safeOptions = static::filterTranscodeOptions($options);
        } catch (\InvalidArgumentException $e) {
            return reject($e);
        }

        if ($this->bridge !== null) {
            $bridgeOptions = array_merge($safeOptions, [
                'timeout_seconds' => $timeout,
            ]);

            try {
                $raw = $this->bridge->{'transcode'}($inputBytes, $targetFormat, $bridgeOptions);
            } catch (\Throwable $e) {
                $reason = static::classifyThrowable($e);
                $this->logFallback(self::OP_TRANSCODE, $reason, $timeout, ['input_bytes' => $inputLength, 'target_format' => $targetFormat], $e::class);

                return resolve($this->fallbackResult(self::OP_TRANSCODE, $reason, $timeout));
            }

            return $this->awaitNormalized($raw, self::OP_TRANSCODE, $targetFormat, $timeout, ['input_bytes' => $inputLength, 'target_format' => $targetFormat]);
        }

        $payload = array_merge($safeOptions, [
            'input_bytes' => $inputBytes,
            'target_format' => $targetFormat,
            'timeout_seconds' => $timeout,
        ]);

        return $this->dispatchOffload(self::OP_TRANSCODE, $payload, $targetFormat, $timeout, [
            'input_bytes' => $inputLength,
            'target_format' => $targetFormat,
        ]);
    }

    /**
     * Synthesizes TTS over Rigmesh and plays it directly on a {@see VoiceClient}.
     *
     * Ogg/Opus responses play via `playOggStream()` with zero local ffmpeg; PCM16
     * responses play via `playRawStream()`. When offload falls back, invokes
     * `$localFallback($result, $vc)` if supplied, otherwise rejects with
     * {@see RigmeshNotAvailableException}.
     *
     * @param array<string, mixed>                                      $options
     * @param (callable(array<string, mixed>, VoiceClient): mixed)|null $localFallback
     *
     * @return PromiseInterface<mixed>
     */
    public function playTts(
        VoiceClient $vc,
        string $text,
        array $options = [],
        ?callable $localFallback = null
    ): PromiseInterface {
        return $this->synthesizeTts($text, $options)->then(
            function (array $result) use ($vc, $localFallback): PromiseInterface {
                if (($result['ok'] ?? false) !== true || ! isset($result['audio_bytes']) || ! is_string($result['audio_bytes'])) {
                    if ($localFallback !== null) {
                        $fallbackOutcome = $localFallback($result, $vc);

                        return $fallbackOutcome instanceof PromiseInterface ? $fallbackOutcome : resolve($fallbackOutcome);
                    }

                    $reason = isset($result['reason']) && is_string($result['reason']) ? $result['reason'] : 'mesh_offline';

                    return reject(RigmeshNotAvailableException::fromRuntimeError("Rigmesh TTS offload unavailable ({$reason})."));
                }

                return $this->playBytesOnVoiceClient($vc, $result['audio_bytes'], (string) ($result['format'] ?? 'ogg'), $result);
            }
        );
    }

    /**
     * Attempts Rigmesh offload transcoding to Ogg/Opus for small local files (<= 4 MiB),
     * seamlessly falling back to `$vc->playFile($file)` for URLs, oversized files, or
     * any offload failure/timeout.
     *
     * @param array<string, mixed> $options
     *
     * @return PromiseInterface<mixed>
     */
    public function playFileWithOffload(VoiceClient $vc, string $file, array $options = []): PromiseInterface
    {
        if (str_contains($file, '://') || ! is_file($file) || ! is_readable($file)) {
            return $vc->playFile($file);
        }

        $size = @filesize($file);
        if ($size === false || $size <= 0 || $size > self::MAX_AUDIO_INPUT_BYTES) {
            return $vc->playFile($file);
        }

        $bytes = @file_get_contents($file);
        if (! is_string($bytes) || $bytes === '') {
            return $vc->playFile($file);
        }

        $transcodeOptions = $options;
        unset($transcodeOptions['target_format']);

        return $this->transcode($bytes, 'ogg', $transcodeOptions)->then(
            function (array $result) use ($vc, $file): PromiseInterface {
                if (($result['ok'] ?? false) !== true || ! isset($result['audio_bytes']) || ! is_string($result['audio_bytes'])) {
                    return $vc->playFile($file);
                }

                return $this->playBytesOnVoiceClient($vc, $result['audio_bytes'], 'ogg', $result);
            },
            static fn (): PromiseInterface => $vc->playFile($file)
        );
    }

    /**
     * Streams synthesized or transcoded bytes into the appropriate `VoiceClient` play method.
     *
     * @param array<string, mixed> $result
     *
     * @return PromiseInterface<mixed>
     */
    protected function playBytesOnVoiceClient(
        VoiceClient $vc,
        string $audioBytes,
        string $format,
        array $result
    ): PromiseInterface {
        $handle = fopen('php://temp', 'r+b');
        if ($handle === false) {
            return reject(new \RuntimeException('Failed to open temporary memory stream for Rigmesh audio playback.'));
        }

        fwrite($handle, $audioBytes);
        rewind($handle);

        $closeHandle = static function () use ($handle): void {
            if (is_resource($handle)) {
                fclose($handle);
            }
        };

        if ($format === 'ogg' || $format === 'opus') {
            $promise = $vc->playOggStream($handle);
        } elseif ($format === 'pcm_s16le') {
            $rate = isset($result['sample_rate']) && is_int($result['sample_rate']) ? $result['sample_rate'] : 48000;
            $promise = $vc->playRawStream($handle, 2, $rate);
        } else {
            $closeHandle();

            return reject(new \InvalidArgumentException("Unsupported direct playback format \"{$format}\"."));
        }

        return $promise->then(
            static function (mixed $value) use ($closeHandle): mixed {
                $closeHandle();

                return $value;
            },
            static function (\Throwable $e) use ($closeHandle): PromiseInterface {
                $closeHandle();

                return reject($e);
            }
        );
    }

    /**
     * @param array<string, mixed>  $payload
     * @param array<string, scalar> $logMeta
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    protected function dispatchOffload(
        string $op,
        array $payload,
        string $expectedFormat,
        float $timeoutSeconds,
        array $logMeta
    ): PromiseInterface {
        if ($this->transport === null && $this->ipcClient === null) {
            $this->logFallback($op, 'mesh_offline', $timeoutSeconds, $logMeta);

            return resolve($this->fallbackResult($op, 'mesh_offline', $timeoutSeconds));
        }

        try {
            if ($this->transport !== null) {
                $raw = ($this->transport)($op, $payload);
            } else {
                $raw = $this->ipcClient->delegate(
                    ['required_features' => [$op === self::OP_TTS_SYNTHESIZE ? 'tts' : 'ffmpeg']],
                    [
                        'workload_id' => $op,
                        'op' => $op,
                        'payload' => $this->encodeIpcPayload($op, $payload),
                    ],
                    $timeoutSeconds
                )->then(static function (array $frame) use ($expectedFormat): array {
                    $decoded = json_decode($frame['payload'], true);
                    if (is_array($decoded)) {
                        if (isset($decoded['audio_b64']) && is_string($decoded['audio_b64'])) {
                            $audio = base64_decode($decoded['audio_b64'], true);
                            if ($audio !== false) {
                                $decoded['audio_bytes'] = $audio;
                            }
                        }

                        return $decoded;
                    }

                    return [
                        'ok' => $frame['payload'] !== '',
                        'audio_bytes' => $frame['payload'],
                        'format' => $expectedFormat,
                    ];
                });
            }
        } catch (\Throwable $e) {
            $reason = static::classifyThrowable($e);
            $this->logFallback($op, $reason, $timeoutSeconds, $logMeta, $e::class);

            return resolve($this->fallbackResult($op, $reason, $timeoutSeconds));
        }

        return $this->awaitNormalized($raw, $op, $expectedFormat, $timeoutSeconds, $logMeta);
    }

    /**
     * Wraps a sync or async backend response with a hard <= 1.5 s first-chunk timeout.
     *
     * @param array<string, scalar> $logMeta
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    protected function awaitNormalized(
        mixed $raw,
        string $op,
        string $expectedFormat,
        float $timeoutSeconds,
        array $logMeta
    ): PromiseInterface {
        if (! $raw instanceof PromiseInterface) {
            return resolve($this->normalizeResponse($op, $raw, $expectedFormat, $timeoutSeconds, $logMeta));
        }

        /** @var Deferred<array<string, mixed>> $deferred */
        $deferred = new Deferred();
        $settled = false;
        /** @var TimerInterface|null $timer */
        $timer = null;

        $settle = function (array $outcome) use (&$settled, &$timer, $deferred): void {
            if ($settled) {
                return;
            }
            $settled = true;
            if ($timer !== null) {
                $this->loop->cancelTimer($timer);
                $timer = null;
            }
            $deferred->resolve($outcome);
        };

        $raw->then(
            function (mixed $value) use ($settle, $op, $expectedFormat, $timeoutSeconds, $logMeta): void {
                $settle($this->normalizeResponse($op, $value, $expectedFormat, $timeoutSeconds, $logMeta));
            },
            function (\Throwable $e) use ($settle, $op, $timeoutSeconds, $logMeta): void {
                $reason = static::classifyThrowable($e);
                $this->logFallback($op, $reason, $timeoutSeconds, $logMeta, $e::class);
                $settle($this->fallbackResult($op, $reason, $timeoutSeconds));
            }
        );

        if (! $settled) {
            $timer = $this->loop->addTimer($timeoutSeconds, function () use ($raw, $settle, $op, $timeoutSeconds, $logMeta): void {
                $raw->cancel();
                $this->logFallback($op, 'mesh_timeout', $timeoutSeconds, $logMeta);
                $settle($this->fallbackResult($op, 'mesh_timeout', $timeoutSeconds));
            });
        }

        return $deferred->promise();
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    protected function encodeIpcPayload(string $op, array $payload): array
    {
        if ($op === self::OP_TRANSCODE && isset($payload['input_bytes']) && is_string($payload['input_bytes'])) {
            $payload['input_b64'] = base64_encode($payload['input_bytes']);
            unset($payload['input_bytes']);
        }

        return $payload;
    }

    /**
     * @param array<string, scalar> $logMeta
     *
     * @return array<string, mixed>
     */
    protected function normalizeResponse(
        string $op,
        mixed $response,
        string $expectedFormat,
        float $timeoutSeconds,
        array $logMeta
    ): array {
        if (! is_array($response)) {
            $this->logFallback($op, 'mesh_error', $timeoutSeconds, $logMeta);

            return $this->fallbackResult($op, 'mesh_error', $timeoutSeconds);
        }

        if (($response['ok'] ?? false) !== true) {
            $reason = static::normalizeReason($response['reason'] ?? null);
            $this->logFallback($op, $reason, $timeoutSeconds, $logMeta);

            return $this->fallbackResult($op, $reason, $timeoutSeconds);
        }

        $audioBytes = $response['audio_bytes'] ?? null;
        if (! is_string($audioBytes) || $audioBytes === '' || strlen($audioBytes) > self::MAX_AUDIO_OUTPUT_BYTES) {
            $this->logFallback($op, 'mesh_error', $timeoutSeconds, $logMeta);

            return $this->fallbackResult($op, 'mesh_error', $timeoutSeconds);
        }

        $format = $response['format'] ?? $expectedFormat;
        if (
            ! is_string($format)
            || ! in_array($format, self::ALLOWED_FORMATS, true)
            || ($op === self::OP_TRANSCODE && $format !== $expectedFormat)
        ) {
            $this->logFallback($op, 'mesh_error', $timeoutSeconds, $logMeta);

            return $this->fallbackResult($op, 'mesh_error', $timeoutSeconds);
        }

        $out = [
            'ok' => true,
            'fallback' => false,
            'op' => $op,
            'audio_bytes' => $audioBytes,
            'output_bytes' => strlen($audioBytes),
            'format' => $format,
            'timeout_seconds' => $timeoutSeconds,
        ];

        if (isset($response['sample_rate']) && is_int($response['sample_rate']) && $response['sample_rate'] >= 8000 && $response['sample_rate'] <= 192000) {
            $out['sample_rate'] = $response['sample_rate'];
        }
        if (isset($response['provenance']) && is_string($response['provenance']) && in_array($response['provenance'], ['measured', 'simulated', 'untested'], true)) {
            $out['provenance'] = $response['provenance'];
        }

        $this->logger?->info('Rigmesh voice offload completed', array_merge($logMeta, [
            'op' => $op,
            'output_bytes' => $out['output_bytes'],
            'format' => $format,
            'timeout_seconds' => $timeoutSeconds,
        ]));

        return $out;
    }

    /**
     * @return array{ok: false, fallback: true, reason: string, op: string, timeout_seconds: float}
     */
    protected function fallbackResult(string $op, string $reason, float $timeoutSeconds): array
    {
        return [
            'ok' => false,
            'fallback' => true,
            'reason' => $reason,
            'op' => $op,
            'timeout_seconds' => $timeoutSeconds,
        ];
    }

    /**
     * Logs strictly bounded operational metadata — never speech text, audio bytes, or tokens.
     *
     * @param array<string, scalar> $logMeta
     */
    protected function logFallback(
        string $op,
        string $reason,
        float $timeoutSeconds,
        array $logMeta,
        ?string $errorClass = null
    ): void {
        if ($this->logger === null) {
            return;
        }

        $context = array_merge($logMeta, [
            'op' => $op,
            'fallback' => true,
            'reason' => $reason,
            'timeout_seconds' => $timeoutSeconds,
        ]);
        if ($errorClass !== null) {
            $context['error_class'] = $errorClass;
        }

        $this->logger->warning('Rigmesh voice offload fell back to local audio', $context);
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function resolveTimeout(array $options): float
    {
        if (! array_key_exists('timeout_seconds', $options) || $options['timeout_seconds'] === null) {
            return $this->defaultTimeoutSeconds;
        }

        $raw = $options['timeout_seconds'];
        if (! is_int($raw) && ! is_float($raw)) {
            throw new \InvalidArgumentException('timeout_seconds must be a positive finite number.');
        }

        return static::clampTimeout((float) $raw);
    }

    protected static function clampTimeout(float $timeoutSeconds): float
    {
        if (! is_finite($timeoutSeconds) || $timeoutSeconds <= 0.0) {
            throw new \InvalidArgumentException('timeout_seconds must be a positive finite number.');
        }

        return min($timeoutSeconds, self::MAX_FIRST_CHUNK_TIMEOUT_SECONDS);
    }

    protected static function validateTtsText(string $text): int
    {
        if (trim($text) === '') {
            throw new \InvalidArgumentException('TTS text must be non-empty.');
        }

        $charLength = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
        if ($charLength > self::MAX_TTS_TEXT_LENGTH || strlen($text) > self::MAX_TTS_TEXT_BYTES) {
            throw new \InvalidArgumentException('TTS text exceeds maximum length of 2048 characters.');
        }

        return $charLength;
    }

    protected static function validateFormat(string $format, string $label): void
    {
        if (! in_array($format, self::ALLOWED_FORMATS, true)) {
            throw new \InvalidArgumentException("Unsupported {$label}: must be one of pcm_s16le, opus, ogg, wav.");
        }
    }

    protected static function validateOptionalFormat(mixed $format, string $default): string
    {
        if ($format === null) {
            return $default;
        }
        if (! is_string($format)) {
            throw new \InvalidArgumentException('Unsupported format: must be one of pcm_s16le, opus, ogg, wav.');
        }
        static::validateFormat($format, 'format');

        return $format;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    protected static function filterTtsOptions(array $options): array
    {
        $filtered = [];

        if (isset($options['voice'])) {
            if (
                ! is_string($options['voice'])
                || preg_match(self::VOICE_PATTERN, $options['voice']) !== 1
                || filter_var($options['voice'], FILTER_VALIDATE_IP) !== false
            ) {
                throw new \InvalidArgumentException('Invalid voice identifier.');
            }
            $filtered['voice'] = $options['voice'];
        }

        if (isset($options['sample_rate'])) {
            if (! is_int($options['sample_rate']) || $options['sample_rate'] < 8000 || $options['sample_rate'] > 48000) {
                throw new \InvalidArgumentException('sample_rate must be an integer between 8000 and 48000.');
            }
            $filtered['sample_rate'] = $options['sample_rate'];
        }

        if (isset($options['speed'])) {
            if ((! is_int($options['speed']) && ! is_float($options['speed'])) || ! is_finite((float) $options['speed']) || $options['speed'] < 0.5 || $options['speed'] > 2.0) {
                throw new \InvalidArgumentException('speed must be a finite number between 0.5 and 2.0.');
            }
            $filtered['speed'] = (float) $options['speed'];
        }

        return $filtered;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    protected static function filterTranscodeOptions(array $options): array
    {
        $filtered = [];

        if (isset($options['source_format'])) {
            if (! is_string($options['source_format'])) {
                throw new \InvalidArgumentException('Unsupported source_format: must be one of pcm_s16le, opus, ogg, wav.');
            }
            static::validateFormat($options['source_format'], 'source_format');
            $filtered['source_format'] = $options['source_format'];
        }

        if (isset($options['sample_rate'])) {
            if (! is_int($options['sample_rate']) || $options['sample_rate'] < 8000 || $options['sample_rate'] > 48000) {
                throw new \InvalidArgumentException('sample_rate must be an integer between 8000 and 48000.');
            }
            $filtered['sample_rate'] = $options['sample_rate'];
        }

        if (isset($options['channels'])) {
            if (! is_int($options['channels']) || ($options['channels'] !== 1 && $options['channels'] !== 2)) {
                throw new \InvalidArgumentException('channels must be 1 or 2.');
            }
            $filtered['channels'] = $options['channels'];
        }

        if (isset($options['bitrate_kbps'])) {
            if (! is_int($options['bitrate_kbps']) || $options['bitrate_kbps'] < 16 || $options['bitrate_kbps'] > 512) {
                throw new \InvalidArgumentException('bitrate_kbps must be an integer between 16 and 512.');
            }
            $filtered['bitrate_kbps'] = $options['bitrate_kbps'];
        }

        return $filtered;
    }

    protected static function classifyThrowable(\Throwable $e): string
    {
        $msg = strtolower($e->getMessage());
        $cls = strtolower($e::class);

        if (str_contains($cls, 'timeout') || str_contains($msg, 'timeout') || str_contains($msg, 'timed out')) {
            return 'mesh_timeout';
        }
        if (
            str_contains($msg, 'busy')
            || str_contains($msg, 'overload')
            || str_contains($msg, 'queue_full')
            || str_contains($msg, 'backpressure')
            || str_contains($msg, 'rate_limit')
        ) {
            return 'mesh_busy';
        }
        if (
            str_contains($msg, 'offline')
            || str_contains($msg, 'disconnect')
            || str_contains($msg, 'unreachable')
            || str_contains($msg, 'connection refused')
            || str_contains($msg, 'no peer')
            || str_contains($msg, 'closed')
        ) {
            return 'mesh_offline';
        }

        return 'mesh_error';
    }

    protected static function normalizeReason(mixed $reason): string
    {
        if (! is_string($reason)) {
            return 'mesh_error';
        }

        return match (strtolower(trim($reason))) {
            'mesh_offline', 'offline', 'disconnected' => 'mesh_offline',
            'mesh_timeout', 'timeout', 'timed_out' => 'mesh_timeout',
            'mesh_busy', 'busy', 'overloaded', 'queue_full' => 'mesh_busy',
            default => 'mesh_error',
        };
    }
}
