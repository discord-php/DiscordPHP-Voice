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

namespace Discord\Voice\Rigmesh;

/**
 * Discovers a running local Rigmesh node's loopback IPC endpoint (`rigmesh.ipc.v1`).
 *
 * Enforces symlink rejection, basename-only token file lookup, strict loopback-only
 * hosts, valid ports and PIDs, and minimum token length.
 */
class IpcDiscovery
{
    public const SCHEMA = 'rigmesh.ipc.v1';
    public const INFO_FILE = 'ipc.json';
    public const TOKEN_FILE = 'ipc-token';
    public const MIN_TOKEN_LENGTH = 16;

    protected ?string $stateDir;

    public function __construct(?string $stateDir = null)
    {
        $this->stateDir = ($stateDir !== null && trim($stateDir) !== '')
            ? rtrim(trim($stateDir), '/\\')
            : null;
    }

    /**
     * Resolves the default Rigmesh state directory using the same precedence as
     * `Valgorithms\Rigmesh\PersistentNodeState::defaultStateDir()`.
     */
    public static function defaultStateDir(): string
    {
        foreach (['RIGMESH_IPC_STATE', 'RIGMESH_STATE_DIR'] as $envKey) {
            $envDir = getenv($envKey);
            if (is_string($envDir) && trim($envDir) !== '') {
                return rtrim(trim($envDir), '/\\');
            }
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $localAppData = getenv('LOCALAPPDATA');
            if (is_string($localAppData) && trim($localAppData) !== '') {
                return rtrim($localAppData, '/\\').DIRECTORY_SEPARATOR.'Rigmesh'.DIRECTORY_SEPARATOR.'state';
            }
            $userProfile = getenv('USERPROFILE');
            if (is_string($userProfile) && trim($userProfile) !== '') {
                return rtrim($userProfile, '/\\').DIRECTORY_SEPARATOR.'.rigmesh'.DIRECTORY_SEPARATOR.'state';
            }
        }

        $xdg = getenv('XDG_CONFIG_HOME');
        if (is_string($xdg) && trim($xdg) !== '') {
            return rtrim($xdg, '/\\').DIRECTORY_SEPARATOR.'rigmesh'.DIRECTORY_SEPARATOR.'state';
        }

        $home = getenv('HOME');
        if (is_string($home) && trim($home) !== '') {
            return rtrim($home, '/\\').DIRECTORY_SEPARATOR.'.config'.DIRECTORY_SEPARATOR.'rigmesh'.DIRECTORY_SEPARATOR.'state';
        }

        return rtrim(sys_get_temp_dir(), '/\\').DIRECTORY_SEPARATOR.'rigmesh-state';
    }

    /**
     * Returns the configured state directory or the platform default.
     */
    public function getStateDir(): string
    {
        return $this->stateDir ?? static::defaultStateDir();
    }

    /**
     * Reads and validates `ipc.json` and its referenced token file.
     *
     * Returns null when missing, symlinked, malformed, non-loopback, or unsafe.
     *
     * @param string|null $stateDir Override directory for this lookup.
     *
     * @return array{host: string, port: int, pid: int, token: string, state_dir: string, php_version: string|null}|null
     */
    public function discover(?string $stateDir = null): ?array
    {
        $dir = ($stateDir !== null && trim($stateDir) !== '')
            ? rtrim(trim($stateDir), '/\\')
            : $this->getStateDir();

        if ($dir === '' || is_link($dir) || ! is_dir($dir)) {
            return null;
        }

        $infoPath = $dir.DIRECTORY_SEPARATOR.self::INFO_FILE;
        if (is_link($infoPath) || ! is_file($infoPath)) {
            return null;
        }

        $rawInfo = @file_get_contents($infoPath);
        if (! is_string($rawInfo) || trim($rawInfo) === '') {
            return null;
        }

        try {
            $info = json_decode($rawInfo, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (! is_array($info)) {
            return null;
        }

        if (($info['schema'] ?? null) !== self::SCHEMA) {
            return null;
        }

        $host = $this->normalizeLoopbackHost($info['host'] ?? null);
        if ($host === null) {
            return null;
        }

        $port = $info['port'] ?? null;
        if (! is_int($port) || $port < 1 || $port > 65535) {
            return null;
        }

        $pid = $info['pid'] ?? null;
        if (! is_int($pid) || $pid <= 0) {
            return null;
        }

        $tokenFile = $info['token_file'] ?? self::TOKEN_FILE;
        if (! is_string($tokenFile) || ! $this->isSafeBasename($tokenFile)) {
            return null;
        }

        $tokenPath = $dir.DIRECTORY_SEPARATOR.$tokenFile;
        if (is_link($tokenPath) || ! is_file($tokenPath)) {
            return null;
        }

        $rawToken = @file_get_contents($tokenPath);
        if (! is_string($rawToken)) {
            return null;
        }

        $token = trim($rawToken);
        if (strlen($token) < self::MIN_TOKEN_LENGTH || preg_match('/[\r\n\0]/', $token) === 1) {
            return null;
        }

        $phpVersion = isset($info['php_version']) && is_string($info['php_version']) && $info['php_version'] !== ''
            ? $info['php_version']
            : null;

        return [
            'host' => $host,
            'port' => $port,
            'pid' => $pid,
            'token' => $token,
            'state_dir' => $dir,
            'php_version' => $phpVersion,
        ];
    }

    /**
     * Normalizes loopback-only hosts, rejecting any non-loopback address or hostname.
     */
    protected function normalizeLoopbackHost(mixed $host): ?string
    {
        if (! is_string($host)) {
            return null;
        }

        $trimmed = strtolower(trim($host));

        return match ($trimmed) {
            '127.0.0.1', 'localhost' => '127.0.0.1',
            '::1' => '::1',
            default => null,
        };
    }

    /**
     * Ensures `$filename` is a plain single-segment basename without traversal or separators.
     */
    protected function isSafeBasename(string $filename): bool
    {
        if ($filename === '' || $filename === '.' || $filename === '..') {
            return false;
        }

        if (str_contains($filename, '/') || str_contains($filename, '\\') || str_contains($filename, "\0")) {
            return false;
        }

        return basename($filename) === $filename;
    }
}
