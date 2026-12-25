---
name: voice-library-usage
description: Write bot code that uses DiscordPHP-Voice — joining and leaving voice channels, playing files, URLs and streams, queues, pause/stop/volume, recording users to PCM, WAV or OGG, speaking events and error handling. Use when building or debugging a DiscordPHP bot's voice features, or writing examples and docs for this library.
---

# Using DiscordPHP-Voice in a bot

The library is the voice half of [DiscordPHP](https://github.com/discord-php/DiscordPHP). It runs inside DiscordPHP's ReactPHP event loop: every slow operation returns a promise, nothing blocks, and the bot is one long-running CLI process. Never use `sleep()`, `usleep()` or a busy loop; use `$discord->getLoop()->addTimer()` and promise chains.

If dependencies are not installed yet (libdave, ffmpeg, ext-ffi, ext-sodium), load `voice-install-dependencies` first. Runnable versions of the patterns below are in `examples/` (`play-file.php`, `queue.php`, `record.php`).

## Entry points

| Call | Returns | Notes |
| --- | --- | --- |
| `$discord->voice` | `Discord\Voice\Manager` or `null` | created just before `init`; `null` if the voice manager failed to start (usually libdave) or `disableVoiceClient` is set |
| `$discord->voice->joinChannel($channel, mute: false, deaf: true)` | promise of `Discord\Voice\VoiceClient` | resolves only once the client is **ready**, so you can play straight away |
| `$discord->voice->getClient($guildIdOrChannel)` | `VoiceClient` or `null` | the client already connected in that guild |
| `$vc->switchChannel($channel)` | `VoiceClient` | move within the same guild |
| `$vc->disconnect()` | `VoiceClient` | leave and close the client |

`Discord\Voice\Client` is a backwards-compatible alias of `VoiceClient`; type-hint `VoiceClient` in new code.

## Joining

Always do voice work inside `init`, and always handle the rejection:

```php
use Discord\Discord;
use Discord\Voice\Exceptions\VoiceException;
use Discord\Voice\VoiceClient;

$discord->on('init', function (Discord $discord): void {
    $channel = $discord->getChannel(getenv('CHANNEL_ID'));

    if ($discord->voice === null) {
        $discord->getLogger()->error('Voice is unavailable; run scripts/check-dependencies.php.');

        return;
    }

    $discord->voice->joinChannel($channel)->then(
        function (VoiceClient $vc): void {
            // ready: play, record, ...
        },
        function (\Throwable $e): void {
            echo ($e instanceof VoiceException ? 'Voice error: ' : 'Join failed: ').$e->getMessage().PHP_EOL;
        }
    );
});
```

`joinChannel()` rejects, rather than throws, with:

| Exception (`Discord\Voice\Exceptions\...`) | Cause |
| --- | --- |
| `Channels\ChannelMustAllowVoiceException` | not a voice or stage channel |
| `Channels\EnterChannelDeniedException` | bot lacks **Connect** |
| `Channels\CantSpeakInChannelException` | bot lacks **Speak** and `mute` is false |
| `Channels\CantJoinMoreThanOneChannelException` | already connected in that guild; use `getClient()` / `switchChannel()` |
| `Libraries\LibDaveNotFoundException` | libdave missing |

Every library exception implements `Exceptions\VoiceException`, so one `instanceof` / `catch` covers them all.

One bot can be in one voice channel **per guild**. `joinChannel()` defaults to `deaf: true`; pass `deaf: false` if the bot must hear anyone (see Recording).

## Playing audio

| Method | Input | Needs |
| --- | --- | --- |
| `playFile($pathOrUrl)` | local file or `https://` URL, any format ffmpeg reads | ffmpeg |
| `playRawStream($streamOrResource, $channels = 2, $rate = 48000)` | raw s16le PCM stream | ffmpeg |
| `playPcmFile($path, $channels = 2, $rate = 48000)` | raw s16le PCM file (e.g. a `RecordingFormat::PCM` recording) | ffmpeg |
| `playOggStream($stream)` | Ogg Opus stream, process or resource | nothing extra; sent without re-encoding |
| `playDCAStream($stream)` | legacy DCA | **legacy, don't use in new code** |

Every `play*()` returns a promise that **resolves when playback finishes** and rejects with:

- `FileNotFoundException` for a missing file, and `\InvalidArgumentException` for a URL that is not `https://`;
- `Exceptions\ClientNotReadyException` when called before the join promise resolved or after the client closed;
- `Exceptions\Channels\AudioAlreadyPlayingException` when something is already playing. There is no built-in queue: chain the next track off the previous promise.

```php
function playQueue(VoiceClient $vc, array $tracks): void
{
    if ($tracks === []) {
        $vc->disconnect();

        return;
    }

    $vc->playFile(array_shift($tracks))->then(
        fn () => playQueue($vc, $tracks),
        fn (\Throwable $e) => print('Playback error: '.$e->getMessage().PHP_EOL)
    );
}
```

### Controls

| Call | Behaviour |
| --- | --- |
| `pause()` / `unpause()` | keeps cadence by sending silence; throws `RuntimeException` if not playing / not paused |
| `stop()` | synchronous; drains, sends silence, resets speaking. The stopped track's promise **stays pending**, so a queue built like above stops too |
| `setVolume(0..100)` | applies to the **next** track; throws while playing |
| `setBitrate(8000..384000)` | bits per second |
| `setAudioApplication('voip' \| 'audio' \| 'lowdelay')` | Opus tuning; throws while playing |
| `setMuteDeaf($mute, $deaf)` | change server mute/deaf state |
| `$vc->speaking !== VoiceClient::NOT_SPEAKING` | "is something playing?" |

To skip: `stop()`, then start the next `playFile()`.

## Recording

Join with `deaf: false`, otherwise Discord sends the bot no audio:

```php
use Discord\Voice\Recording\RecordingFormat;

$discord->voice->joinChannel($channel, deaf: false)->then(function (VoiceClient $vc) use ($discord): void {
    $vc->record(RecordingFormat::WAV, fn (string $userId): string => __DIR__."/recording_{$userId}.wav");

    $discord->getLoop()->addTimer(30, function () use ($vc): void {
        $vc->stopRecording(); // finalises and closes every file
        $vc->disconnect();
    });
});
```

| Call | Output | Needs |
| --- | --- | --- |
| `record()` | `channel-pcm` / `channel-opus` events only | libopus for PCM |
| `record(RecordingFormat::PCM, $pathFn)` | events, plus raw s16le 48 kHz stereo per user | libopus |
| `record(RecordingFormat::WAV, $pathFn)` | one WAV per user (pure PHP) | libopus |
| `record(RecordingFormat::OGG, $pathFn)` | one Ogg Opus per user | ffmpeg |

`$pathFn` receives the user ID and returns the file path; it is required for WAV and OGG. `record()` throws `RuntimeException` if already recording and `stopRecording()` throws if not recording, so guard them in commands users can repeat.

Events on the `VoiceClient` while recording:

| Event | Arguments |
| --- | --- |
| `channel-pcm` | `string $pcm, VoiceClient $vc` (decoded 16-bit stereo 48 kHz, no user ID) |
| `channel-opus` | `string $opus, VoiceClient $vc` |
| `speaking` | `int $speaking, string $userId, VoiceClient $vc` |
| `speaking.{userId}` | `int $speaking, VoiceClient $vc` |

For per-user audio use the file formats, or `$vc->getReceiveStream($userIdOrSsrc)` (a `ReceiveStream` emitting `pcm` / `opus`) after that user has spoken. To ignore some users at the server, `setMediaSinkWants([$ssrc => 0])`; `setMediaSinkWants()` receives everyone again.

PCM decoding uses libopus through FFI and currently loads `libopus.so.0` (Linux). Elsewhere `channel-pcm`, PCM and WAV produce nothing unless you pass your own `OpusDecoderInterface` to `$vc->setDecoder()`; `channel-opus` and OGG still work.

## Lifecycle events

| Event | When |
| --- | --- |
| `ready` | client connected (the join promise already waits for this) |
| `resumed` | voice gateway resumed after a drop |
| `error` | gateway or DAVE error (`\Throwable $e`) |
| `close` | client closed; drop your reference to `$vc` |

Attach `$vc->on('error', ...)` in every bot so failures are logged.

## Mistakes to avoid

- Calling `play*()` before `joinChannel()` resolves, or after `disconnect()`.
- Starting a second track while one plays instead of chaining or `stop()`ping.
- Recording with the default `deaf: true`.
- Calling `$discord->voice->...` without checking for `null` when libdave might be missing.
- Blocking the loop (`sleep`, synchronous HTTP, `file_get_contents` on a URL) inside handlers: audio is sent one frame per 20 ms from the same loop and will stutter.
- Logging raw DAVE/MLS payloads, RTP payloads, secret keys or the bot token when reporting problems.

## Optional Rigmesh integration

`VoiceClient` also exposes opt-in helpers from `Concerns\IntegratesRigmesh` (zero required dependencies, PHP 8.3+ over loopback `rigmesh.ipc.v1`): `playRigmeshDevice()`, `bridgeToRigmesh()`, `playRigmeshTts()`, and `playFileWithRigmeshOffload()`, plus `RigmeshLocalMixerAdapter` when `valgorithms/rigmesh-audio` is installed on PHP 8.6+. See `docs/RIGMESH.md`. Never log IPC tokens, speech text, or raw PCM frames.

When behaviour looks wrong, check `docs/TROUBLESHOOTING.md`, then `docs/AUDIO_PIPELINE.md` (playback state machine) and `docs/DAVE.md`. For protocol details use the `discord-voice-spec` skill.
