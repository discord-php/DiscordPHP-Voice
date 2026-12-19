---
name: voice-install-dependencies
description: Install and verify everything DiscordPHP-Voice needs at runtime (PHP 8.3+, ext-ffi, ext-sodium, ffmpeg, libopus and the mandatory libdave for DAVE E2EE) on Linux, macOS or Windows, for a bot project or a checkout of this repo. Use when setting up voice, when LibDaveNotFoundException, FFmpegNotFoundException, OpusNotFoundException or LibSodiumNotFoundException appears, or when upgrading libdave.
---

# Installing DiscordPHP-Voice dependencies

Discord has required DAVE end-to-end encryption on every voice connection since 2026-03-01, so **libdave is not optional**: `Manager::__construct()` and the voice WebSocket throw `LibDaveNotFoundException` when `ext-ffi` or libdave cannot be loaded. There is no fallback to DAVE protocol version 0.

Work through the steps in order, then run the checker in step 6. Report which steps ran and which were skipped; never claim a dependency works without running the checker or the matching verify command.

## What is needed and why

| Dependency | Needed for | Required? |
| --- | --- | --- |
| PHP 8.3+ (64-bit, or `ext-gmp` on 32-bit) | everything | yes |
| `ext-json` | gateway payloads | yes (bundled with PHP 8) |
| `ext-sodium` | RTP packet encryption | yes |
| `ext-ffi` with `ffi.enable` allowing the CLI | loading libdave and libopus | yes |
| libdave (`libdave.so` / `.dylib` / `.dll` plus `include/dave/dave.h`) | DAVE E2EE on every connection | yes |
| `ffmpeg` on `PATH` | `playFile()`, `playRawStream()`, OGG recording | yes for playback |
| libopus (`libopus.so.0`) | decoding inbound audio to PCM / WAV (`record()`, `channel-pcm`) | only for receiving PCM |

## 1. Detect the setup

```bash
php -v
php --ini            # the php.ini to edit
php -m | grep -iE 'ffi|sodium|json|gmp'
uname -sm            # Linux/Darwin/MINGW*, x86_64/arm64
```

Decide which case applies:

- **Bot project** that requires the package: commands run from the bot's root, and package files live in `vendor/discord-php-helpers/voice/`.
- **Checkout of this repo** (contributing): commands run from the repo root.

On Windows use Git Bash for the shell scripts. In Git Bash, never run bare `python`; and a path starting with a single `/` is the Git install root, so use `/d/...` style or relative paths.

## 2. Install the package (bot project only)

```bash
composer require team-reflex/discord-php
```

`team-reflex/discord-php` already requires `discord-php-helpers/voice`, so there is nothing else to require. Just before `init`, DiscordPHP creates `$discord->voice` (a `Discord\Voice\Manager`) unless the `disableVoiceClient` option is set. **If libdave cannot load, that constructor throws, DiscordPHP only logs `failed to initialize voice class`, and `$discord->voice` stays `null`**, so a missing libdave usually shows up later as "Call to a member function joinChannel() on null". The `GUILD_VOICE_STATES` intent voice needs is in DiscordPHP's default intents; keep it if you pass custom intents.

For a checkout of this repo instead:

```bash
COMPOSER_ROOT_VERSION=dev-main composer install --no-interaction --prefer-dist
```

`COMPOSER_ROOT_VERSION` is required because the `team-reflex/discord-php` dev dependency requires this package back.

## 3. PHP extensions

| OS | Install |
| --- | --- |
| Debian/Ubuntu | `sudo apt install php8.3-ffi php8.3-sodium` (match your PHP version; `php-ffi php-sodium` for the distro default) |
| RHEL/Fedora | `sudo dnf install php-ffi php-sodium` |
| macOS (Homebrew) | `brew install php` (ffi and sodium are bundled) |
| Windows | `php_ffi.dll` and `php_sodium.dll` ship with PHP; uncomment `extension=ffi` and `extension=sodium` in `php.ini` |

Then in the active `php.ini`:

```ini
extension=ffi
extension=sodium
ffi.enable=true   ; the default "preload" also works, but only for the CLI
```

Restart any long-running PHP process after editing `php.ini`.

## 4. ffmpeg and libopus

| OS | ffmpeg | libopus |
| --- | --- | --- |
| Debian/Ubuntu | `sudo apt install ffmpeg` | `sudo apt install libopus0` |
| RHEL/Fedora | `sudo dnf install ffmpeg` (RPM Fusion) | `sudo dnf install opus` |
| macOS | `brew install ffmpeg` | `brew install opus` |
| Windows | build from <https://ffmpeg.org/download.html>, add its `bin\` to `PATH` | see note below |

`Processes\OpusFfi` currently loads the Linux soname `libopus.so.0`, so FFI PCM decoding only works on Linux today. On macOS and Windows playback still works (ffmpeg encodes Opus), but `channel-pcm`, WAV recording and PCM files need a Linux host or a custom `OpusDecoderInterface` passed to `VoiceClient::setDecoder()`.

## 5. libdave

Use the bundled script. It detects OS and architecture (Linux, macOS, Windows; x64 and ARM64), downloads the matching `discord/libdave` release asset, verifies its SHA-256 against GitHub's release digest, and extracts it to `.cache/libdave/` **relative to the current directory**. Re-running it is a no-op when the same version is already installed.

```bash
# checkout of this repo
./scripts/setup-libdave.sh

# bot project: run from the directory the bot is started from
bash vendor/discord-php-helpers/voice/scripts/setup-libdave.sh
```

Needs `curl`, `unzip`, and `sha256sum` or `shasum` (`jq` optional). The last line it prints is the library path **relative to the current directory**; `DISCORDPHP_DAVE_LIBRARY` needs it absolute, so prefix it with `$PWD` as below. If it prints `no checksum found ... skipping verification`, the GitHub API lookup failed (rate limit or proxy) and the zip was not verified: rerun later, or compare `sha256sum .cache/libdave/libdave.zip` with the digest on the release page.

### How the runtime finds libdave

`Dave\Runtime` loads the first of:

1. `DISCORDPHP_DAVE_LIBRARY`, which must be an **absolute** path.
2. `.cache/libdave/{lib/libdave.so | lib/libdave.dylib | bin/libdave.dll}` under the package root.
3. The same path under the current working directory.

The FFI declarations are read from `include/dave/dave.h` next to the `lib/` or `bin/` folder; a library without its header fails to load. So if the bot is started from a different directory than the one the script ran in, set the variable:

```bash
export DISCORDPHP_DAVE_LIBRARY="$PWD/.cache/libdave/lib/libdave.so"     # Linux
export DISCORDPHP_DAVE_LIBRARY="$PWD/.cache/libdave/lib/libdave.dylib"  # macOS
export DISCORDPHP_DAVE_LIBRARY="$(cygpath -m "$PWD")/.cache/libdave/bin/libdave.dll"  # Windows, Git Bash
```

For a service (systemd, Docker, a process manager), set it in that service's environment, not only in your shell.

### Versions and upgrades

The script defaults to libdave `v1.2.2/cpp`; use 1.2.2 or newer, which fixes nonce reuse on reinstalled sender ratchets and wrong cached MLS state on competing commits. Override with environment variables only when asked:

| Variable | Default |
| --- | --- |
| `LIBDAVE_VERSION` | `v1.2.2/cpp` |
| `LIBDAVE_ASSET` | `libdave-<OS>-<ARCH>-boringssl.zip` |
| `LIBDAVE_DEST_DIR` | `.cache/libdave` |

To upgrade, rerun the updated script and restart every voice process. A library selected through `DISCORDPHP_DAVE_LIBRARY` outside `.cache/libdave` has to be replaced by hand.

If the download fails with HTTP 403, retry once with a `User-Agent` header (a generic client name); behind a proxy make sure `curl` uses it. Do not skip checksum verification to get past an error.

## 6. Verify

```bash
php scripts/check-dependencies.php                                   # checkout of this repo
php vendor/discord-php-helpers/voice/scripts/check-dependencies.php  # bot project
```

Run it from the directory the bot starts in and with the same environment. It prints `[ OK ]`, `[WARN]` or `[FAIL]` per dependency with a fix for each problem, and exits 1 if anything required is missing. libopus only warns, since it is needed just for PCM decoding.

In a checkout of this repo you can also run the native libdave tests:

```bash
./vendor/bin/pest tests/Unit/Dave/RuntimeTest.php
```

Tests that need libdave are skipped, not failed, when it is missing, so check the skip count.

## Troubleshooting pointers

| Symptom | Cause |
| --- | --- |
| `LibDaveNotFoundException ... must be an absolute path` | `DISCORDPHP_DAVE_LIBRARY` is relative |
| `dave.h header not found alongside library` | library copied without its `include/` folder |
| `libdave library not found in package cache` | script ran in another directory; set `DISCORDPHP_DAVE_LIBRARY` |
| `FFI API is restricted by "ffi.enable"` | running under a non-CLI SAPI with `ffi.enable=preload`; set `true` |
| `Call to a member function joinChannel() on null` | voice manager failed to start, usually libdave; check the log for `failed to initialize voice class` |
| Joins work, inbound audio silent | see `docs/TROUBLESHOOTING.md`, "DAVE decrypt failures" |

Full error-by-error fixes are in `docs/TROUBLESHOOTING.md`. For protocol questions use the `discord-voice-spec` skill; for using the library once it is installed use `voice-library-usage`.
