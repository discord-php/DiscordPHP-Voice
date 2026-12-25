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

/**
 * Optional zero-IPC adapter wrapping `Valgorithms\Rigmesh\Audio\Dsp\AudioMixerEngine`
 * when `valgorithms/rigmesh-audio` is installed (PHP 8.6+).
 *
 * Uses dynamic class lookup with no hard `Valgorithms\*` imports so DiscordPHP-Voice
 * remains PHP 8.3+-compatible and passes static analysis without Rigmesh installed.
 */
class RigmeshLocalMixerAdapter
{
    public const MIXER_CLASS = 'Valgorithms\\Rigmesh\\Audio\\Dsp\\AudioMixerEngine';
    public const PACKAGE_NAME = 'valgorithms/rigmesh-audio';

    protected object $mixer;

    /**
     * @param object $mixer Instance of `AudioMixerEngine` or a duck-typed equivalent.
     */
    public function __construct(object $mixer)
    {
        foreach (['processBlock', 'updateStrip', 'updateBus', 'setRoute', 'applyMixMinus', 'panicMuteAll', 'meters'] as $method) {
            if (! method_exists($mixer, $method)) {
                throw new \InvalidArgumentException("Mixer object is missing required method \"{$method}()\".");
            }
        }

        $this->mixer = $mixer;
    }

    /**
     * Returns whether `valgorithms/rigmesh-audio` is installed and autoloadable.
     */
    public static function isPackageAvailable(): bool
    {
        return class_exists(self::MIXER_CLASS);
    }

    /**
     * Instantiates the default RODE Unify / VoiceMeeter-style studio mixer without IPC.
     *
     * @throws RigmeshNotAvailableException when `valgorithms/rigmesh-audio` is not installed.
     */
    public static function createDefaultStudio(
        string $peerId = 'discord-voice',
        int $sampleRateHz = 48000,
        int $blockSizeFrames = 960
    ): self {
        if (! static::isPackageAvailable()) {
            throw RigmeshNotAvailableException::packageNotInstalled(self::PACKAGE_NAME, self::MIXER_CLASS);
        }

        $class = self::MIXER_CLASS;
        /** @var callable(string, int, int): object $factory */
        $factory = [$class, 'createDefaultStudio'];
        $mixer = $factory($peerId, $sampleRateHz, $blockSizeFrames);

        return new self($mixer);
    }

    /**
     * Converts raw signed 16-bit little-endian PCM bytes into normalized floats in `[-1.0, 1.0]`.
     *
     * Matches `Valgorithms\Rigmesh\Audio\Dsp\PcmMath::s16leToFloats()`.
     *
     * @return list<float>
     */
    public static function pcmS16leToFloats(string $pcm): array
    {
        $len = intdiv(strlen($pcm), 2) * 2;
        if ($len === 0) {
            return [];
        }

        /** @var array<int, int>|false $samples */
        $samples = unpack('v*', substr($pcm, 0, $len));
        if ($samples === false) {
            return [];
        }

        $out = [];
        foreach ($samples as $u16) {
            $s16 = $u16 >= 0x8000 ? $u16 - 0x10000 : $u16;
            $out[] = max(-1.0, min(1.0, $s16 / 32768.0));
        }

        return $out;
    }

    /**
     * Converts normalized float samples in `[-1.0, 1.0]` into signed 16-bit little-endian PCM bytes.
     *
     * Matches `Valgorithms\Rigmesh\Audio\Dsp\PcmMath::floatsToS16le()`.
     *
     * @param list<float> $samples
     */
    public static function floatsToPcmS16le(array $samples): string
    {
        if ($samples === []) {
            return '';
        }

        $ints = [];
        foreach ($samples as $sample) {
            $clamped = is_finite($sample) ? max(-1.0, min(1.0, $sample)) : 0.0;
            $scaled = (int) round($clamped * 32767.0);
            if ($scaled < -32768) {
                $scaled = -32768;
            } elseif ($scaled > 32767) {
                $scaled = 32767;
            }
            $ints[] = $scaled & 0xFFFF;
        }

        return pack('v*', ...$ints);
    }

    /**
     * Mixes interleaved stereo s16le PCM inputs across all strips and returns bus s16le buffers.
     *
     * @param array<string, string> $stripPcmInputs Map of strip ID => raw interleaved stereo s16le PCM.
     * @param int|null              $frameCount     Optional explicit frame count; inferred from longest strip when null.
     *
     * @return array<string, string> Map of bus ID => mixed interleaved stereo s16le PCM.
     */
    public function mixPcmBlock(array $stripPcmInputs, ?int $frameCount = null): array
    {
        $floatsByStrip = [];
        $maxSamples = 0;

        foreach ($stripPcmInputs as $stripId => $pcm) {
            $samples = static::pcmS16leToFloats($pcm);
            $floatsByStrip[(string) $stripId] = $samples;
            $count = count($samples);
            if ($count > $maxSamples) {
                $maxSamples = $count;
            }
        }

        $frames = $frameCount !== null ? max(0, $frameCount) : intdiv($maxSamples, 2);

        /** @var array<string, list<float>> $mixedFloats */
        $mixedFloats = $this->mixer->{'processBlock'}($floatsByStrip, $frames);

        $out = [];
        foreach ($mixedFloats as $busId => $samples) {
            $out[(string) $busId] = static::floatsToPcmS16le($samples);
        }

        return $out;
    }

    /**
     * Updates a mixer input strip.
     *
     * @param array<string, mixed> $updates
     */
    public function setStrip(string $channelId, array $updates): mixed
    {
        return $this->mixer->{'updateStrip'}($channelId, $updates);
    }

    /**
     * Updates a mixer output bus.
     *
     * @param array<string, mixed> $updates
     */
    public function setBus(string $busId, array $updates): mixed
    {
        return $this->mixer->{'updateBus'}($busId, $updates);
    }

    /**
     * Updates a strip-to-bus routing crosspoint.
     */
    public function setRoute(
        string $stripId,
        string $busId,
        bool $enabled,
        float $sendGainDb = 0.0,
        bool $preFader = false
    ): mixed {
        return $this->mixer->{'setRoute'}($stripId, $busId, $enabled, $sendGainDb, $preFader);
    }

    /**
     * Applies mix-minus exclusion on a bus.
     */
    public function applyMixMinus(string $busId, ?string $excludeStripId): void
    {
        $this->mixer->{'applyMixMinus'}($busId, $excludeStripId);
    }

    /**
     * Mutes all outputs immediately.
     */
    public function panicMute(): void
    {
        $this->mixer->{'panicMuteAll'}();
    }

    /**
     * Returns current strip/bus peak and RMS meter readings.
     *
     * @return array<string, mixed>
     */
    public function getMeters(): array
    {
        /** @var array<string, mixed> $meters */
        $meters = $this->mixer->{'meters'}();

        return $meters;
    }

    /**
     * Returns the underlying mixer instance.
     */
    public function getMixer(): object
    {
        return $this->mixer;
    }
}
