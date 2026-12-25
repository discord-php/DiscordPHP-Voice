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

use Discord\Voice\Rigmesh\RigmeshAudioBridge;
use Discord\Voice\Rigmesh\RigmeshIpcClient;
use Discord\Voice\Rigmesh\RigmeshVoiceOffload;
use React\Promise\PromiseInterface;

/**
 * Optional Rigmesh integration concern for {@see \Discord\Voice\VoiceClient}.
 *
 * Every property defaults to null and all methods are strictly opt-in, so
 * existing bots pay zero overhead and see zero behavior changes unless they
 * explicitly attach a bridge/offload helper or invoke a Rigmesh method.
 */
trait IntegratesRigmesh
{
    /**
     * Optional bidirectional PCM bridge to a Rigmesh node.
     */
    protected ?RigmeshAudioBridge $rigmeshBridge = null;

    /**
     * Optional fail-soft TTS/transcode offload helper.
     */
    protected ?RigmeshVoiceOffload $rigmeshOffload = null;

    /**
     * Attaches (or clears) a {@see RigmeshAudioBridge} on this voice client.
     *
     * @return $this
     */
    public function setRigmeshBridge(?RigmeshAudioBridge $bridge): static
    {
        $this->rigmeshBridge = $bridge;

        return $this;
    }

    /**
     * Returns the currently attached {@see RigmeshAudioBridge}, if any.
     */
    public function getRigmeshBridge(): ?RigmeshAudioBridge
    {
        return $this->rigmeshBridge;
    }

    /**
     * Stops and detaches any attached {@see RigmeshAudioBridge}.
     */
    public function detachRigmeshBridge(): void
    {
        if ($this->rigmeshBridge !== null) {
            $this->rigmeshBridge->stop();
            $this->rigmeshBridge = null;
        }
    }

    /**
     * Attaches (or clears) a {@see RigmeshVoiceOffload} helper on this voice client.
     *
     * @return $this
     */
    public function setRigmeshOffload(?RigmeshVoiceOffload $offload): static
    {
        $this->rigmeshOffload = $offload;

        return $this;
    }

    /**
     * Returns the currently attached {@see RigmeshVoiceOffload} helper, if any.
     */
    public function getRigmeshOffload(): ?RigmeshVoiceOffload
    {
        return $this->rigmeshOffload;
    }

    /**
     * Streams a Rigmesh audio device or mixer bus into this Discord voice channel.
     *
     * @param string                $deviceId Rigmesh device ID (e.g. `virt-stream-out`).
     * @param RigmeshIpcClient|null $client   Optional IPC client; auto-discovers local IPC when null.
     * @param array<string, mixed>  $options  Forwarded to {@see RigmeshAudioBridge::streamDeviceToVoice()}.
     *
     * @return PromiseInterface<mixed>
     */
    public function playRigmeshDevice(
        string $deviceId,
        ?RigmeshIpcClient $client = null,
        array $options = []
    ): PromiseInterface {
        $bridge = $this->rigmeshBridge;
        if ($bridge === null || $client !== null) {
            $ipc = $client ?? new RigmeshIpcClient(loop: $this->getLoop());
            $bridge = new RigmeshAudioBridge($ipc, $this->getLoop(), $this->getLogger());
            $this->rigmeshBridge = $bridge;
        }

        return $bridge->streamDeviceToVoice($this, $deviceId, $options);
    }

    /**
     * Routes decoded inbound Discord voice PCM to a Rigmesh device or per-user strip callback.
     *
     * @param string|callable(string, int): ?string $targetDevice
     * @param RigmeshIpcClient|null                 $client
     * @param array<string, mixed>                  $options
     */
    public function bridgeToRigmesh(
        string|callable $targetDevice,
        ?RigmeshIpcClient $client = null,
        array $options = []
    ): RigmeshAudioBridge {
        $bridge = $this->rigmeshBridge;
        if ($bridge === null || $client !== null) {
            $ipc = $client ?? new RigmeshIpcClient(loop: $this->getLoop());
            $bridge = new RigmeshAudioBridge($ipc, $this->getLoop(), $this->getLogger());
            $this->rigmeshBridge = $bridge;
        }

        $bridge->attachInbound($targetDevice, $options);

        return $bridge;
    }

    /**
     * Synthesizes speech via an optional Rigmesh offload backend and plays it here.
     *
     * @param array<string, mixed>                                                     $options
     * @param (callable(array<string, mixed>, \Discord\Voice\VoiceClient): mixed)|null $localFallback
     * @param RigmeshVoiceOffload|null                                                 $offload
     *
     * @return PromiseInterface<mixed>
     */
    public function playRigmeshTts(
        string $text,
        array $options = [],
        ?callable $localFallback = null,
        ?RigmeshVoiceOffload $offload = null
    ): PromiseInterface {
        $helper = $offload ?? $this->rigmeshOffload ?? new RigmeshVoiceOffload(
            ipcClient: new RigmeshIpcClient(loop: $this->getLoop()),
            loop: $this->getLoop(),
            logger: $this->getLogger()
        );

        return $helper->playTts($this, $text, $options, $localFallback);
    }

    /**
     * Plays a local file using Rigmesh offload transcoding when available, falling
     * back seamlessly to {@see playFile()} on any offload miss, timeout, or URL.
     *
     * @param array<string, mixed>     $options
     * @param RigmeshVoiceOffload|null $offload
     *
     * @return PromiseInterface<mixed>
     */
    public function playFileWithRigmeshOffload(
        string $file,
        array $options = [],
        ?RigmeshVoiceOffload $offload = null
    ): PromiseInterface {
        $helper = $offload ?? $this->rigmeshOffload ?? new RigmeshVoiceOffload(
            ipcClient: new RigmeshIpcClient(loop: $this->getLoop()),
            loop: $this->getLoop(),
            logger: $this->getLogger()
        );

        return $helper->playFileWithOffload($this, $file, $options);
    }

    /**
     * Fast no-op forwarding hook invoked by {@see ManagesReceiving} on inbound PCM frames.
     */
    protected function forwardInboundPcmToRigmesh(string $pcm, string $userId, int $ssrc): void
    {
        if ($this->rigmeshBridge !== null) {
            $this->rigmeshBridge->handleInboundPcm($pcm, $userId, $ssrc);
        }
    }
}
