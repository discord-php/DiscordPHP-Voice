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

use Discord\WebSockets\Op;
use Discord\WebSockets\VoicePayload;

it('builds the Update Voice State payload that joins a channel', function (): void {
    $payload = VoicePayload::updateVoiceState('guild-1', 'channel-1', true, false)->jsonSerialize();

    expect($payload['op'])->toBe(Op::OP_UPDATE_VOICE_STATE)
        ->and($payload['d'])->toBe([
            'guild_id' => 'guild-1',
            'channel_id' => 'channel-1',
            'self_mute' => true,
            'self_deaf' => false,
        ]);
});

it('sends a null channel id to leave the voice channel', function (): void {
    $payload = VoicePayload::updateVoiceState('guild-1', null, false, true)->jsonSerialize();

    expect($payload['d'])->toHaveKey('channel_id')
        ->and($payload['d']['channel_id'])->toBeNull()
        ->and($payload['d']['self_deaf'])->toBeTrue();
});

it('adds no voice token to the main gateway payload', function (): void {
    $payload = VoicePayload::updateVoiceState('guild-1', 'channel-1', false, false);

    expect($payload->getToken())->toBeNull()
        ->and($payload->jsonSerialize()['d'])->not->toHaveKey('token');
});
