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

namespace Discord\Voice\Concerns;

use Discord\Discord;
use Psr\Log\LoggerInterface;
use React\EventLoop\LoopInterface;

/**
 * Shared access to the DiscordPHP client's runtime services for classes that
 * hold it in a `$discord` property: the client itself, its logger and its loop.
 *
 * Use these accessors instead of reaching into `$this->discord->logger` or
 * `$this->discord->loop`, which are protected on {@see Discord}.
 *
 * @property Discord|null $discord
 *
 * @since 8.4.0
 */
trait InteractsWithDiscord
{
    /**
     * The DiscordPHP client this object works for.
     */
    public function getDiscord(): Discord
    {
        return $this->discord;
    }

    /**
     * The PSR-3 logger of the DiscordPHP client.
     */
    public function getLogger(): LoggerInterface
    {
        return $this->discord->getLogger();
    }

    /**
     * The ReactPHP event loop of the DiscordPHP client.
     */
    public function getLoop(): LoopInterface
    {
        return $this->discord->getLoop();
    }
}
