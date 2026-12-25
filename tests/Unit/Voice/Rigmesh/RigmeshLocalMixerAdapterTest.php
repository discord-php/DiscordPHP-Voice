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

namespace Discord\Tests\Unit\Voice\Rigmesh;

use Discord\Voice\Exceptions\Libraries\RigmeshNotAvailableException;
use Discord\Voice\Rigmesh\RigmeshLocalMixerAdapter;

it('round-trips s16le PCM and normalized floats with clamping', function (): void {
    $samples = [-1.5, -0.5, 0.0, 0.5, 1.5, NAN];
    $pcm = RigmeshLocalMixerAdapter::floatsToPcmS16le($samples);
    $back = RigmeshLocalMixerAdapter::pcmS16leToFloats($pcm);

    expect(strlen($pcm))->toBe(12)
        ->and($back)->toHaveCount(6)
        ->and($back[0])->toBeLessThan(-0.999)
        ->and(abs($back[1] + 0.5))->toBeLessThan(0.001)
        ->and($back[2])->toBe(0.0)
        ->and(abs($back[3] - 0.5))->toBeLessThan(0.001)
        ->and($back[4])->toBeGreaterThan(0.999)
        ->and($back[5])->toBe(0.0)
        ->and(RigmeshLocalMixerAdapter::pcmS16leToFloats(''))->toBe([])
        ->and(RigmeshLocalMixerAdapter::floatsToPcmS16le([]))->toBe('');
});

it('delegates mixPcmBlock and mixer control methods to a duck-typed mixer object', function (): void {
    $fakeMixer = new class {
        public array $calls = [];

        public function processBlock(array $inputFloatsByStrip, int $frameCount): array
        {
            $this->calls[] = ['processBlock', array_keys($inputFloatsByStrip), $frameCount];

            return ['B1' => $inputFloatsByStrip['IN1'] ?? []];
        }

        public function updateStrip(string $channelId, array $updates): array
        {
            $this->calls[] = ['updateStrip', $channelId, $updates];

            return ['ok' => true];
        }

        public function updateBus(string $busId, array $updates): array
        {
            $this->calls[] = ['updateBus', $busId, $updates];

            return ['ok' => true];
        }

        public function setRoute(string $stripId, string $busId, bool $enabled, float $sendGainDb = 0.0, bool $preFader = false): array
        {
            $this->calls[] = ['setRoute', $stripId, $busId, $enabled, $sendGainDb, $preFader];

            return ['ok' => true];
        }

        public function applyMixMinus(string $busId, ?string $excludeStripId): void
        {
            $this->calls[] = ['applyMixMinus', $busId, $excludeStripId];
        }

        public function panicMuteAll(): void
        {
            $this->calls[] = ['panicMuteAll'];
        }

        public function meters(): array
        {
            return ['master_muted' => false];
        }
    };

    $adapter = new RigmeshLocalMixerAdapter($fakeMixer);
    $pcmIn = RigmeshLocalMixerAdapter::floatsToPcmS16le([0.25, -0.25, 0.5, -0.5]);
    $out = $adapter->mixPcmBlock(['IN1' => $pcmIn]);

    $adapter->setStrip('IN1', ['muted' => false]);
    $adapter->setBus('B1', ['gain_db' => -1.0]);
    $adapter->setRoute('IN1', 'B1', true, 0.0, false);
    $adapter->applyMixMinus('B2', 'VIRT3');
    $adapter->panicMute();

    expect($out)->toHaveKey('B1')
        ->and($out['B1'])->toBe($pcmIn)
        ->and($adapter->getMeters())->toBe(['master_muted' => false])
        ->and($fakeMixer->calls)->toHaveCount(6);
});

it('throws RigmeshNotAvailableException when valgorithms/rigmesh-audio is absent', function (): void {
    if (RigmeshLocalMixerAdapter::isPackageAvailable()) {
        $this->markTestSkipped('valgorithms/rigmesh-audio is installed in this environment.');
    }

    expect(fn () => RigmeshLocalMixerAdapter::createDefaultStudio())
        ->toThrow(RigmeshNotAvailableException::class);
    expect(fn () => new RigmeshLocalMixerAdapter(new \stdClass()))
        ->toThrow(\InvalidArgumentException::class);
});
