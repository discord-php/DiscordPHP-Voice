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

namespace Discord\Voice\Exceptions\Libraries;

use Discord\Voice\Exceptions\VoiceException;

/**
 * Thrown when an optional Rigmesh integration feature is invoked while the
 * local Rigmesh daemon IPC endpoint or optional Composer package is unavailable.
 */
class RigmeshNotAvailableException extends \Exception implements VoiceException
{
    /**
     * Creates an exception for an unavailable local Rigmesh IPC endpoint.
     */
    public static function ipcUnavailable(?string $stateDir = null): self
    {
        $suffix = ($stateDir !== null && $stateDir !== '')
            ? ' Check that a Rigmesh node is running with --ipc-state pointing to that directory.'
            : ' Check that a Rigmesh node is running with local IPC enabled (rigmesh.ipc.v1).';

        return new self('Rigmesh local IPC endpoint is unavailable.'.$suffix);
    }

    /**
     * Creates an exception when an optional PHP 8.6+ Rigmesh package is not installed.
     */
    public static function packageNotInstalled(string $package, string $class): self
    {
        return new self("Optional Rigmesh package \"{$package}\" ({$class}) is not installed or autoloadable. Install it on PHP 8.6+ or use the zero-dependency RigmeshIpcClient instead.");
    }

    /**
     * Creates an exception from a runtime error description.
     */
    public static function fromRuntimeError(string $detail = ''): self
    {
        if ($detail !== '') {
            return new self($detail);
        }

        return new self('Rigmesh integration is not available in the current runtime.');
    }
}
