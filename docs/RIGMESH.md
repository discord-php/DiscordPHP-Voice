# Optional Rigmesh Integration

DiscordPHP-Voice includes an **optional, zero-dependency, PHP 8.3+-compatible** integration layer for [Rigmesh](https://github.com/Valgorithms/rigmesh) under `Discord\Voice\Rigmesh\*` and the opt-in `Discord\Voice\Concerns\IntegratesRigmesh` trait on `VoiceClient`.

Because `discord-php-helpers/voice` supports PHP `^8.3` while `valgorithms/rigmesh-*` packages require PHP `^8.6`, Rigmesh is **never** added to `composer.json` `require` and uses no git submodules. Existing bots that do not call Rigmesh methods pay zero overhead and see zero behavior changes.

## Architecture

```mermaid
flowchart LR
    subgraph Bot["DiscordPHP Bot (PHP 8.3+)"]
        VC["VoiceClient<br/>(IntegratesRigmesh trait)"]
        BRIDGE["RigmeshAudioBridge<br/>48 kHz stereo s16le"]
        OFFLOAD["RigmeshVoiceOffload<br/><= 1.5s fail-soft"]
        IPC["RigmeshIpcClient<br/>RM01 loopback client"]
        ADAPTER["RigmeshLocalMixerAdapter<br/>optional PHP 8.6+"]
    end

    subgraph Node["Local Rigmesh Node (rigmesh.ipc.v1)"]
        DAEMON["127.0.0.1:PORT<br/>ipc.json + ipc-token"]
        MIXER["rigmesh-audio<br/>Mixer / DSP / Mix-Minus"]
        DELEG["Capability Delegation<br/>TTS / Transcode"]
    end

    VC <-->|"playRawStream / channel PCM"| BRIDGE
    VC -->|"playOggStream / playFile fallback"| OFLOAD
    BRIDGE --> IPC
    OFFLOAD --> IPC
    BRIDGE -.->|"optional in-process"| ADAPTER
    IPC <-->|"RM01 + auth token"| DAEMON
    DAEMON --> MIXER
    DAEMON --> DELEG
```

## Components

| Class | Purpose | Requirement |
| --- | --- | --- |
| `Discord\Voice\Rigmesh\Rm01Codec` | Pure-PHP codec matching `RM01` framing (`FrameCodec`) | PHP 8.3+ |
| `Discord\Voice\Rigmesh\IpcDiscovery` | Discovers `rigmesh.ipc.v1` (`ipc.json` + `ipc-token`) | PHP 8.3+ |
| `Discord\Voice\Rigmesh\RigmeshIpcClient` | Non-blocking ReactPHP loopback TCP client (DNS disabled) | PHP 8.3+ |
| `Discord\Voice\Rigmesh\RigmeshAudioBridge` | Bidirectional 20 ms 48 kHz stereo s16le PCM bridge with bounded backpressure | PHP 8.3+ |
| `Discord\Voice\Rigmesh\RigmeshVoiceOffload` | Bounded fail-soft TTS (`audio.tts_synthesize`) and transcode (`audio.transcode`) offload | PHP 8.3+ |
| `Discord\Voice\Rigmesh\RigmeshLocalMixerAdapter` | Optional duck-typed zero-IPC wrapper around `AudioMixerEngine` | PHP 8.6+ & `valgorithms/rigmesh-audio` |
| `Discord\Voice\Exceptions\Libraries\RigmeshNotAvailableException` | Implements `VoiceException` for missing IPC/packages | PHP 8.3+ |

## Zero-Dependency Usage (PHP 8.3+ via Local IPC)

Start a Rigmesh node locally with IPC enabled (`rigmesh.ipc.v1`). `IpcDiscovery::defaultStateDir()` checks:

1. `RIGMESH_IPC_STATE`
2. `RIGMESH_STATE_DIR`
3. Windows: `%LOCALAPPDATA%\Rigmesh\state`, then `%USERPROFILE%\.rigmesh\state`
4. POSIX: `$XDG_CONFIG_HOME/rigmesh/state`, then `$HOME/.config/rigmesh/state`

### Stream a Rigmesh device or mixer bus into Discord

```php
use Discord\Voice\Rigmesh\RigmeshIpcClient;
use Discord\Voice\VoiceClient;

$client = new RigmeshIpcClient(loop: $discord->getLoop());

$discord->voice->joinChannel($channel)->then(function (VoiceClient $vc) use ($client): void {
    $vc->playRigmeshDevice('virt-stream-out', $client, [
        'mix_minus_bus' => 'B2',
        'mix_minus_exclude_strip' => 'VIRT3',
    ]);
});
```

### Forward Discord voice into Rigmesh (fixed device or per-user strip)

Join with `deaf: false` so Discord sends inbound voice frames:

```php
$discord->voice->joinChannel($channel, deaf: false)->then(function (VoiceClient $vc) use ($client): void {
    // Route every speaker to one virtual input, or map per user ID / SSRC.
    $vc->bridgeToRigmesh(
        fn (string $userId, int $ssrc): ?string => 'virt-chat',
        $client,
        [
            'mix_minus_bus' => 'B2',
            'mix_minus_exclude_strip' => 'VIRT3',
        ]
    );
});
```

When `$vc->close()` runs, `detachRigmeshBridge()` stops all outbound timers and detaches inbound forwarding automatically.

### Fail-soft TTS and transcode offload

`RigmeshVoiceOffload` enforces strict bounds matching `MeshVoiceOffloadBridge`:

- Max TTS text: `2048` characters / `8192` UTF-8 bytes
- Max transcode input: `4 MiB`; max output: `8 MiB`
- Format allowlist: `pcm_s16le`, `opus`, `ogg`, `wav`
- First-chunk timeout clamped to `<= 1.5` seconds

```php
use Discord\Voice\Rigmesh\RigmeshIpcClient;
use Discord\Voice\Rigmesh\RigmeshVoiceOffload;

$offload = new RigmeshVoiceOffload(
    ipcClient: new RigmeshIpcClient(loop: $discord->getLoop()),
    loop: $discord->getLoop(),
    logger: $discord->getLogger(),
);

// For local files <= 4 MiB, offloads Ogg/Opus transcoding; falls back to local playFile() on any miss.
$vc->playFileWithRigmeshOffload('/path/to/track.mp3', offload: $offload);

// Plays returned Ogg/Opus directly without local ffmpeg; invokes fallback callback on timeout/offline.
$vc->playRigmeshTts('Hello from Rigmesh.', localFallback: function (array $result, VoiceClient $vc): void {
    // Handle local TTS fallback here.
}, offload: $offload);
```

## Optional PHP 8.6+ Composer Packages

On PHP 8.6+, bots may optionally install:

- `valgorithms/rigmesh-audio` — in-process multi-bus software mixer, DSP chain, and WAV recorder via `RigmeshLocalMixerAdapter::createDefaultStudio()`.
- `valgorithms/rigmesh-discord` — pass a `Valgorithms\Rigmesh\Discord\Voice\MeshVoiceOffloadBridge` instance directly into `new RigmeshVoiceOffload(bridge: $bridge)`.
- `valgorithms/rigmesh-protocol` — RM01 framing and protocol DTOs.

## Security & Privacy Guarantees

- **Loopback only:** `IpcDiscovery` rejects non-loopback hosts, path traversal in `token_file`, and symlinks on the state directory, `ipc.json`, and token file. `RigmeshIpcClient` connects with `dns => false`.
- **No secret/media logging:** Auth tokens, speech text, and raw PCM payloads are never written to logs or returned by `getEndpointInfo()` / `getStats()`.
- **Bounded backpressure:** `RigmeshAudioBridge` caps pending inbound IPC writes (`MAX_PENDING_WRITES = 8`), dropping excess frames instead of blocking the ReactPHP event loop.
- **No mandatory dependencies:** `scripts/check-dependencies.php` reports Rigmesh IPC and optional packages as `[INFO]` when absent and never exits non-zero because of them.
