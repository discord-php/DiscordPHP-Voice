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

/*
 * Checks that every runtime dependency DiscordPHP-Voice needs is installed and
 * loadable, and prints a fix for each one that is not.
 *
 *   php scripts/check-dependencies.php                                   from a checkout of this repo
 *   php vendor/discord-php-helpers/voice/scripts/check-dependencies.php  from a bot that requires the package
 *
 * Run it from the directory the bot is started from: libdave is also looked up
 * under ./.cache/libdave relative to the working directory.
 *
 * Exit code 0 when everything needed to join a voice channel and play audio is
 * present, 1 otherwise. Missing optional pieces (PCM decoding) only warn.
 */

use Discord\Voice\Dave\Runtime;
use Discord\Voice\Processes\Ffmpeg;
use Discord\Voice\Processes\OpusFfi;

$autoloaders = [
    dirname(__DIR__).'/vendor/autoload.php',    // checkout of this repo
    dirname(__DIR__, 3).'/autoload.php',        // vendor/discord-php-helpers/voice/scripts
];

$autoloaded = false;
foreach ($autoloaders as $autoloader) {
    if (is_file($autoloader)) {
        require $autoloader;
        $autoloaded = true;
        break;
    }
}

if (! $autoloaded) {
    // Still check native dependencies without `composer install`: this
    // package's own classes are all the checks below need.
    spl_autoload_register(static function (string $class): void {
        if (str_starts_with($class, 'Discord\\')) {
            $file = dirname(__DIR__).'/src/'.str_replace('\\', '/', $class).'.php';
            if (is_file($file)) {
                require $file;
            }
        }
    });
}

/** @var list<array{status: string, name: string, detail: string, fix: string}> $results */
$results = [];

/**
 * Records one check result.
 *
 * @param list<array{status: string, name: string, detail: string, fix: string}> $results
 */
function report(array &$results, string $status, string $name, string $detail, string $fix = ''): void
{
    $results[] = ['status' => $status, 'name' => $name, 'detail' => $detail, 'fix' => $fix];
}

/** Returns the platform-specific value from a [Linux, macOS, Windows] triple. */
function forOs(string $linux, string $macos, string $windows): string
{
    return match (PHP_OS_FAMILY) {
        'Darwin' => $macos,
        'Windows' => $windows,
        default => $linux,
    };
}

// PHP version
if (PHP_VERSION_ID >= 80300) {
    report($results, 'ok', 'PHP', PHP_VERSION);
} else {
    report($results, 'fail', 'PHP', PHP_VERSION.' (8.3 or newer required)', 'Upgrade PHP to 8.3 or newer.');
}

if (PHP_INT_SIZE === 4) {
    report(
        $results,
        extension_loaded('gmp') ? 'ok' : 'fail',
        'ext-gmp (32-bit PHP)',
        extension_loaded('gmp') ? 'loaded' : 'not loaded',
        'Enable extension=gmp in php.ini, or use a 64-bit PHP build.'
    );
}

// Extensions
$extensionFixes = [
    'json' => 'ext-json is bundled with PHP 8; rebuild PHP without --disable-json.',
    'sodium' => forOs('sudo apt install php-sodium (or dnf install php-sodium), then restart PHP.', 'brew install php (sodium is bundled).', 'Uncomment extension=sodium in php.ini.'),
    'ffi' => forOs('sudo apt install php-ffi (or dnf install php-ffi), then restart PHP.', 'brew install php (ffi is bundled).', 'Uncomment extension=ffi in php.ini.'),
];

foreach ($extensionFixes as $extension => $fix) {
    if (extension_loaded($extension)) {
        report($results, 'ok', "ext-{$extension}", 'loaded');
    } else {
        report($results, 'fail', "ext-{$extension}", 'not loaded', $fix.' Find the active php.ini with `php --ini`.');
    }
}

if (extension_loaded('ffi')) {
    $ffiEnable = strtolower((string) ini_get('ffi.enable'));
    $ffiUsable = in_array($ffiEnable, ['1', 'on', 'true', 'yes'], true) || ($ffiEnable === 'preload' && PHP_SAPI === 'cli');
    report(
        $results,
        $ffiUsable ? 'ok' : 'fail',
        'ffi.enable',
        $ffiEnable === '' ? '(empty)' : $ffiEnable,
        'Set ffi.enable=true in php.ini (the default "preload" only allows FFI in the CLI).'
    );
}

if (! $autoloaded) {
    report(
        $results,
        'fail',
        'Composer autoloader',
        'not found',
        'Run `composer install` (in this repo: COMPOSER_ROOT_VERSION=dev-main composer install).'
    );
}

// ffmpeg (playback encoding, OGG recording)
if (class_exists(Ffmpeg::class)) {
    $ffmpegFound = Ffmpeg::checkForFFmpeg();
} else {
    $ffmpegFound = trim((string) shell_exec(forOs('command -v ffmpeg', 'command -v ffmpeg', 'where ffmpeg 2>NUL'))) !== '';
}
report(
    $results,
    $ffmpegFound ? 'ok' : 'fail',
    'ffmpeg',
    $ffmpegFound ? 'found on PATH' : 'not found on PATH',
    forOs(
        'sudo apt install ffmpeg (or dnf install ffmpeg).',
        'brew install ffmpeg.',
        'Download a build from https://ffmpeg.org/download.html and add its bin\\ folder to PATH.'
    )
);

// libopus (inbound PCM decoding for record() / channel-pcm)
if (extension_loaded('ffi') && class_exists(OpusFfi::class)) {
    $opus = OpusFfi::isAvailable();
    report(
        $results,
        $opus ? 'ok' : 'warn',
        'libopus (PCM decoding)',
        $opus ? 'loaded through FFI' : 'libopus.so.0 could not be loaded',
        forOs(
            'sudo apt install libopus0 (or dnf install opus). Only needed to receive audio as PCM or WAV.',
            'The FFI decoder currently loads libopus.so.0, a Linux name, so PCM decoding is Linux-only for now. Playback is unaffected.',
            'The FFI decoder currently loads libopus.so.0, a Linux name, so PCM decoding is Linux-only for now. Playback is unaffected.'
        )
    );
}

// libdave (DAVE E2EE, required for every voice connection)
if (extension_loaded('ffi') && class_exists(Runtime::class)) {
    $override = getenv('DISCORDPHP_DAVE_LIBRARY');
    if (Runtime::isAvailable()) {
        report(
            $results,
            'ok',
            'libdave',
            'loaded, max DAVE protocol version '.Runtime::maxProtocolVersion()
                .($override !== false && $override !== '' ? " (DISCORDPHP_DAVE_LIBRARY={$override})" : ' (auto-discovered under .cache/libdave)')
        );
    } else {
        $setup = str_contains(str_replace('\\', '/', __DIR__), '/vendor/')
            ? 'bash vendor/discord-php-helpers/voice/scripts/setup-libdave.sh'
            : './scripts/setup-libdave.sh';
        report(
            $results,
            'fail',
            'libdave',
            (string) Runtime::getLastLoadError(),
            "Run `{$setup}` from the directory the bot starts in"
                .forOs('', '', ' (use Git Bash)')
                .', or set DISCORDPHP_DAVE_LIBRARY to the absolute path of '
                .forOs('libdave.so', 'libdave.dylib', 'libdave.dll')
                .' (its include/dave/dave.h must sit next to the lib/ or bin/ folder).'
        );
    }
}

// Optional Rigmesh integration (never required; never fails exit code)
if (class_exists(\Discord\Voice\Rigmesh\IpcDiscovery::class)) {
    $rigmeshDiscovery = new \Discord\Voice\Rigmesh\IpcDiscovery();
    $rigmeshEndpoint = $rigmeshDiscovery->discover();
    if ($rigmeshEndpoint !== null) {
        report(
            $results,
            'ok',
            'Rigmesh IPC (optional)',
            "available at {$rigmeshEndpoint['host']}:{$rigmeshEndpoint['port']} (pid {$rigmeshEndpoint['pid']})"
        );
    } else {
        report(
            $results,
            'info',
            'Rigmesh IPC (optional)',
            'not running (optional; install/start a Rigmesh node with rigmesh.ipc.v1 to bridge devices or offload TTS/transcoding)'
        );
    }

    $optionalPackages = [];
    if (class_exists('Valgorithms\\Rigmesh\\Audio\\Dsp\\AudioMixerEngine')) {
        $optionalPackages[] = 'rigmesh-audio';
    }
    if (class_exists('Valgorithms\\Rigmesh\\Discord\\Voice\\MeshVoiceOffloadBridge')) {
        $optionalPackages[] = 'rigmesh-discord';
    }
    if ($optionalPackages !== []) {
        report(
            $results,
            'ok',
            'Rigmesh packages (optional)',
            'installed: '.implode(', ', $optionalPackages)
        );
    } else {
        report(
            $results,
            'info',
            'Rigmesh packages (optional)',
            'not installed (optional PHP 8.6+ in-process mixer/offload packages)'
        );
    }
}

$failed = false;
foreach ($results as $result) {
    $label = match ($result['status']) {
        'ok' => '[ OK ]',
        'warn' => '[WARN]',
        'info' => '[INFO]',
        default => '[FAIL]',
    };
    echo "{$label} {$result['name']}: {$result['detail']}\n";
    if ($result['status'] !== 'ok' && $result['fix'] !== '') {
        echo "       fix: {$result['fix']}\n";
    }
    $failed = $failed || $result['status'] === 'fail';
}

echo $failed ? "\nSome required dependencies are missing.\n" : "\nAll required dependencies are available.\n";

exit($failed ? 1 : 0);
