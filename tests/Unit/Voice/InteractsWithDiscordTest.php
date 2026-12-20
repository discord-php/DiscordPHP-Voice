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
use Discord\Voice\Concerns\InteractsWithDiscord;
use Discord\Voice\Gateway\WS;
use Discord\Voice\Manager;
use Discord\Voice\VoiceClient;
use Psr\Log\NullLogger;
use React\EventLoop\Loop;

it('returns the Discord client, its logger and its loop', function (): void {
    [$discord, $logger, $loop] = makeDiscordForInteractsWithDiscordTest();

    $host = new class($discord) {
        use InteractsWithDiscord;

        public function __construct(protected Discord $discord)
        {
        }
    };

    expect($host->getDiscord())->toBe($discord)
        ->and($host->getLogger())->toBe($logger)
        ->and($host->getLoop())->toBe($loop);
});

it('is shared by the voice client, the manager and the voice gateway', function (string $class): void {
    expect(class_uses($class))->toContain(InteractsWithDiscord::class);
})->with([
    'VoiceClient' => [VoiceClient::class],
    'Manager' => [Manager::class],
    'Gateway\WS' => [WS::class],
]);

it('lets the voice client reach the logger without touching Discord::$logger', function (): void {
    [$discord, $logger] = makeDiscordForInteractsWithDiscordTest();

    $vc = (new \ReflectionClass(VoiceClient::class))->newInstanceWithoutConstructor();
    $vc->discord = $discord;

    expect($vc->getLogger())->toBe($logger);
});

// Helpers

/**
 * @return array{0: Discord, 1: NullLogger, 2: \React\EventLoop\LoopInterface}
 */
function makeDiscordForInteractsWithDiscordTest(): array
{
    $discord = (new \ReflectionClass(Discord::class))->newInstanceWithoutConstructor();
    $logger = new NullLogger();
    $loop = Loop::get();

    foreach (['logger' => $logger, 'loop' => $loop] as $name => $value) {
        $property = new \ReflectionProperty(Discord::class, $name);
        $property->setAccessible(true);
        $property->setValue($discord, $value);
    }

    return [$discord, $logger, $loop];
}
