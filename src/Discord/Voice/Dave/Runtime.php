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

namespace Discord\Voice\Dave;

use Discord\Voice\Exceptions\Libraries\LibDaveNotFoundException;
use FFI;

class Runtime
{
    /**
     * Platform-specific typedefs prepended to FFI definitions.
     * PHP FFI::cdef() does not process C headers, so we provide these explicitly.
     */
    protected const FFI_TYPEDEF_PRELUDE = <<<'CDEF'
typedef unsigned char uint8_t;
typedef unsigned short uint16_t;
typedef unsigned int uint32_t;
typedef unsigned long size_t;
typedef unsigned long long uint64_t;
typedef _Bool bool;
CDEF;

    public const MEDIA_TYPE_AUDIO = 0;
    public const CODEC_OPUS = 1;

    protected const RESULT_SUCCESS = 0;

    protected static bool $loaded = false;

    protected static ?FFI $ffi = null;

    protected static bool $statefulRecognizedUsers = false;

    /** @var \WeakMap<SessionHandle, list<string>>|null */
    protected static ?\WeakMap $recognizedUsers = null;

    /**
     * Bindings that {@see reset()} let go of, kept so the library stays loaded.
     *
     * Releasing the last FFI binding unloads libdave. A native handle that outlives a reset
     * would then be freed through a fresh copy of the library, which crashes the process.
     *
     * @var list<FFI>
     */
    protected static array $retiredFfi = [];

    protected static ?string $lastLoadError = null;

    protected static ?string $lastDestroyError = null;

    /**
     * @var null|callable(string, int): ?string
     */
    protected static $frameEncryptor = null;

    /**
     * @var null|callable(string, int): false|string|null
     */
    protected static $frameDecryptor = null;

    /**
     * @var null|callable(string, int): ?string
     */
    protected static $mlsCommitWelcomeBuilder = null;

    /**
     * @var null|callable(?SessionHandle, string): ?array
     */
    protected static $processCommitCallback = null;

    /**
     * @var null|callable(?SessionHandle, string, array): bool
     */
    protected static $processWelcomeCallback = null;

    /**
     * @var null|callable(?string): ?SessionHandle
     */
    protected static $createSessionCallback = null;

    /**
     * @var null|callable(SessionHandle): ?string
     */
    protected static $keyPackageCallback = null;

    /**
     * @var null|callable(): ?DecryptorHandle
     */
    protected static $createDecryptorCallback = null;

    /**
     * @var null|callable(SessionHandle, string): ?KeyRatchetHandle
     */
    protected static $keyRatchetCallback = null;

    /**
     * @var null|callable(DecryptorHandle, bool): bool
     */
    protected static $decryptorPassthroughCallback = null;

    /**
     * @var null|callable(DecryptorHandle, KeyRatchetHandle): bool
     */
    protected static $decryptorKeyRatchetCallback = null;

    /**
     * @var null|callable(DecryptorHandle, string): string|false|null
     */
    protected static $decryptWithDecryptorCallback = null;

    protected static ?bool $availabilityOverride = null;

    /** Whether a working libdave FFI binding is loaded (honouring any `configureCallbacks()` availability override). */
    public static function isAvailable(): bool
    {
        if (self::$availabilityOverride !== null) {
            return self::$availabilityOverride;
        }

        self::load();

        return self::$ffi instanceof FFI;
    }

    /** The highest DAVE protocol version libdave reports support for, or 0 when unavailable. */
    public static function maxProtocolVersion(): int
    {
        self::load();

        if (! self::$ffi instanceof FFI) {
            return 0;
        }

        try {
            return (int) self::call(self::$ffi, 'daveMaxSupportedProtocolVersion');
        } catch (\Throwable $e) {
            self::$lastLoadError = $e->getMessage();

            return 0;
        }
    }

    /** The message from the most recent load/FFI failure, or null. */
    public static function getLastLoadError(): ?string
    {
        return self::$lastLoadError;
    }

    /** The message from the most recent native-handle destroy failure, or null. */
    public static function getLastDestroyError(): ?string
    {
        return self::$lastDestroyError;
    }

    /** Unloads the FFI binding and clears every injected callback and cached error. Primarily for tests. */
    public static function reset(): void
    {
        if (self::$ffi !== null) {
            self::$retiredFfi[] = self::$ffi;
        }

        self::$loaded = false;
        self::$ffi = null;
        self::$statefulRecognizedUsers = false;
        self::$recognizedUsers = null;
        self::$lastLoadError = null;
        self::$lastDestroyError = null;
        self::$frameEncryptor = null;
        self::$frameDecryptor = null;
        self::$mlsCommitWelcomeBuilder = null;
        self::$processCommitCallback = null;
        self::$processWelcomeCallback = null;
        self::$createSessionCallback = null;
        self::$keyPackageCallback = null;
        self::$createDecryptorCallback = null;
        self::$keyRatchetCallback = null;
        self::$decryptorPassthroughCallback = null;
        self::$decryptorKeyRatchetCallback = null;
        self::$decryptWithDecryptorCallback = null;
        self::$availabilityOverride = null;
    }

    /**
     * @param null|callable(string, int): ?string                     $frameEncryptor
     * @param null|callable(string, int): false|string|null           $frameDecryptor
     * @param null|callable(string, int): ?string                     $mlsCommitWelcomeBuilder
     * @param null|callable(?SessionHandle, string): ?array           $processCommitCallback
     * @param null|callable(?SessionHandle, string, array): bool      $processWelcomeCallback
     * @param null|callable(?string): ?SessionHandle                  $createSessionCallback
     * @param null|callable(SessionHandle): ?string                   $keyPackageCallback
     * @param null|callable(): ?DecryptorHandle                       $createDecryptorCallback
     * @param null|callable(SessionHandle, string): ?KeyRatchetHandle $keyRatchetCallback
     * @param null|callable(DecryptorHandle, bool): bool              $decryptorPassthroughCallback
     * @param null|callable(DecryptorHandle, KeyRatchetHandle): bool  $decryptorKeyRatchetCallback
     * @param null|callable(DecryptorHandle, string): string|null     $decryptWithDecryptorCallback
     */
    public static function configureCallbacks(
        ?callable $frameEncryptor = null,
        ?callable $frameDecryptor = null,
        ?callable $mlsCommitWelcomeBuilder = null,
        ?callable $processCommitCallback = null,
        ?callable $processWelcomeCallback = null,
        ?callable $createSessionCallback = null,
        ?bool $availabilityOverride = null,
        ?callable $keyPackageCallback = null,
        ?callable $createDecryptorCallback = null,
        ?callable $keyRatchetCallback = null,
        ?callable $decryptorPassthroughCallback = null,
        ?callable $decryptorKeyRatchetCallback = null,
        ?callable $decryptWithDecryptorCallback = null
    ): void {
        self::$frameEncryptor = $frameEncryptor;
        self::$frameDecryptor = $frameDecryptor;
        self::$mlsCommitWelcomeBuilder = $mlsCommitWelcomeBuilder;
        self::$processCommitCallback = $processCommitCallback;
        self::$processWelcomeCallback = $processWelcomeCallback;
        self::$createSessionCallback = $createSessionCallback;
        self::$availabilityOverride = $availabilityOverride;
        self::$keyPackageCallback = $keyPackageCallback;
        self::$createDecryptorCallback = $createDecryptorCallback;
        self::$keyRatchetCallback = $keyRatchetCallback;
        self::$decryptorPassthroughCallback = $decryptorPassthroughCallback;
        self::$decryptorKeyRatchetCallback = $decryptorKeyRatchetCallback;
        self::$decryptWithDecryptorCallback = $decryptWithDecryptorCallback;
    }

    /** Encrypts one media frame. Returns the frame unchanged in passthrough (`protocolVersion <= 0`); otherwise uses the injected encryptor callback, or null. Production uses {@see encryptWithEncryptor()} per handle instead. */
    public static function encryptMediaFrame(string $frame, int $protocolVersion): ?string
    {
        if ($protocolVersion <= 0) {
            return $frame;
        }

        if (is_callable(self::$frameEncryptor)) {
            return (self::$frameEncryptor)($frame, $protocolVersion);
        }

        if (! self::isAvailable()) {
            return null;
        }

        // @todo implement direct FFI path (currently only reachable via configureCallbacks in tests;
        //       production code uses encryptWithEncryptor() on a per-handle EncryptorHandle instead)
        return null;
    }

    /** Decrypts one media frame. Returns the frame unchanged in passthrough; otherwise uses the injected decryptor callback, or null. Production uses {@see decryptWithDecryptor()} per handle instead. */
    public static function decryptMediaFrame(string $frame, int $protocolVersion): string|false|null
    {
        if ($protocolVersion <= 0) {
            return $frame;
        }

        if (is_callable(self::$frameDecryptor)) {
            return (self::$frameDecryptor)($frame, $protocolVersion);
        }

        if (! self::isAvailable()) {
            return null;
        }

        // @todo implement direct FFI path (currently only reachable via configureCallbacks in tests;
        //       production code uses decryptWithDecryptor() on a per-handle DecryptorHandle instead)
        return null;
    }

    /** Builds an MLS commit+welcome from a proposals payload via the injected builder callback, or null. Production uses {@see buildMlsCommitWelcomeWithSession()} instead. */
    public static function buildMlsCommitWelcome(string $proposalsPayload, int $protocolVersion): ?string
    {
        if ($protocolVersion <= 0) {
            return null;
        }

        if (is_callable(self::$mlsCommitWelcomeBuilder)) {
            return (self::$mlsCommitWelcomeBuilder)($proposalsPayload, $protocolVersion);
        }

        if (! self::isAvailable()) {
            return null;
        }

        // @todo implement direct FFI path (currently only reachable via configureCallbacks in tests;
        //       production code uses buildMlsCommitWelcomeWithSession() with a live SessionHandle instead)
        return null;
    }

    /** Creates a new libdave MLS session (optionally bound to `$authSessionId`), or null on failure. */
    public static function createSession(?string $authSessionId = null): ?SessionHandle
    {
        if (is_callable(self::$createSessionCallback)) {
            return (self::$createSessionCallback)($authSessionId);
        }

        $ffi = self::ffi();
        if (! $ffi instanceof FFI) {
            return null;
        }

        try {
            $session = self::call($ffi, 'daveSessionCreate', null, $authSessionId, null, null);

            return FFI::isNull($session) ? null : new SessionHandle($session);
        } catch (\Throwable $e) {
            self::$lastLoadError = $e->getMessage();

            return null;
        }
    }

    /** Initialises `$session` for the given protocol version, group id and self user id. */
    public static function initializeSession(SessionHandle $session, int $version, int $groupId, string $selfUserId): bool
    {
        $ffi = self::ffi();
        if (! $ffi instanceof FFI) {
            return false;
        }

        try {
            self::call($ffi, 'daveSessionInit', $session->raw(), $version, $groupId, $selfUserId);

            return true;
        } catch (\Throwable $e) {
            self::$lastLoadError = $e->getMessage();

            return false;
        }
    }

    /** Resets `$session` to its post-creation state. */
    public static function resetSession(SessionHandle $session): bool
    {
        $ffi = self::ffi();
        if (! $ffi instanceof FFI) {
            return false;
        }

        try {
            self::call($ffi, 'daveSessionReset', $session->raw());

            return true;
        } catch (\Throwable $e) {
            self::$lastLoadError = $e->getMessage();

            return false;
        }
    }

    /** Sets `$session`'s active protocol version. */
    public static function setSessionProtocolVersion(SessionHandle $session, int $version): bool
    {
        $ffi = self::ffi();
        if (! $ffi instanceof FFI) {
            return false;
        }

        try {
            self::call($ffi, 'daveSessionSetProtocolVersion', $session->raw(), $version);

            return true;
        } catch (\Throwable $e) {
            self::$lastLoadError = $e->getMessage();

            return false;
        }
    }

    /** `$session`'s active protocol version, or 0 on failure. */
    public static function getSessionProtocolVersion(SessionHandle $session): int
    {
        $ffi = self::ffi();
        if (! $ffi instanceof FFI) {
            return 0;
        }

        try {
            return (int) self::call($ffi, 'daveSessionGetProtocolVersion', $session->raw());
        } catch (\Throwable $e) {
            self::$lastLoadError = $e->getMessage();

            return 0;
        }
    }

    /** Installs the group's external-sender package on `$session`. */
    public static function setExternalSender(SessionHandle $session, string $externalSender): bool
    {
        $ffi = self::ffi();
        if (! $ffi instanceof FFI) {
            return false;
        }

        [$pointer, $length, $buffer] = self::makeBytePointer($externalSender);
        if ($pointer === null) {
            return false;
        }

        try {
            self::call($ffi, 'daveSessionSetExternalSender', $session->raw(), $pointer, $length);

            return true;
        } catch (\Throwable $e) {
            self::$lastLoadError = $e->getMessage();

            return false;
        }
    }

    /**
     * @param list<string> $recognizedUserIds
     */
    public static function buildMlsCommitWelcomeWithSession(SessionHandle $session, string $proposalsPayload, array $recognizedUserIds): ?string
    {
        $ffi = self::ffi();
        if (! $ffi instanceof FFI) {
            return null;
        }

        [$proposalPointer, $proposalLength, $proposalBuffer] = self::makeBytePointer($proposalsPayload);
        if ($proposalPointer === null) {
            return null;
        }
        [$recognizedPointers, $recognizedBuffers] = self::makeStringPointerArray($recognizedUserIds);
        [$buffer, $length] = self::makeOutputByteBuffer();

        try {
            self::synchronizeRecognizedUsers($ffi, $session, $recognizedUserIds);
            $recognizedArguments = self::$statefulRecognizedUsers ? [] : [$recognizedPointers, count($recognizedUserIds)];
            self::call(
                $ffi,
                'daveSessionProcessProposals',
                $session->raw(),
                $proposalPointer,
                $proposalLength,
                ...[...$recognizedArguments, FFI::addr($buffer[0]), FFI::addr($length[0])]
            );

            return self::takeOutputBytes($buffer, $length);
        } catch (\Throwable $e) {
            self::$lastLoadError = $e->getMessage();

            return null;
        }
    }

    /**
     * Feeds an MLS commit to `$session`; returns `['failed' => bool, 'ignored' => bool]`, or null on failure.
     *
     * @param list<string>|null $recognizedUserIds Current signaling roster, required by production callers for libdave 1.3 validation.
     */
    public static function processCommit(SessionHandle $session, string $commit, ?array $recognizedUserIds = null): ?array
    {
        if (is_callable(self::$processCommitCallback)) {
            return (self::$processCommitCallback)($session, $commit);
        }

        $ffi = self::ffi();
        if (! $ffi instanceof FFI) {
            return null;
        }

        [$commitPointer, $commitLength, $commitBuffer] = self::makeBytePointer($commit);
        if ($commitPointer === null) {
            return null;
        }

        try {
            if ($recognizedUserIds !== null) {
                self::synchronizeRecognizedUsers($ffi, $session, $recognizedUserIds);
            }
            $result = self::call($ffi, 'daveSessionProcessCommit', $session->raw(), $commitPointer, $commitLength);
            if (FFI::isNull($result)) {
                return null;
            }

            try {
                return [
                    'failed' => (bool) self::call($ffi, 'daveCommitResultIsFailed', $result),
                    'ignored' => (bool) self::call($ffi, 'daveCommitResultIsIgnored', $result),
                ];
            } finally {
                self::call($ffi, 'daveCommitResultDestroy', $result);
            }
        } catch (\Throwable $e) {
            self::$lastLoadError = $e->getMessage();

            return null;
        }
    }

    /**
     * @param list<string> $recognizedUserIds
     */
    public static function processWelcome(SessionHandle $session, string $welcome, array $recognizedUserIds): bool
    {
        if (is_callable(self::$processWelcomeCallback)) {
            return (self::$processWelcomeCallback)($session, $welcome, $recognizedUserIds);
        }

        $ffi = self::ffi();
        if (! $ffi instanceof FFI) {
            return false;
        }

        [$welcomePointer, $welcomeLength, $welcomeBuffer] = self::makeBytePointer($welcome);
        if ($welcomePointer === null) {
            return false;
        }
        [$recognizedPointers, $recognizedBuffers] = self::makeStringPointerArray($recognizedUserIds);

        try {
            self::synchronizeRecognizedUsers($ffi, $session, $recognizedUserIds);
            $recognizedArguments = self::$statefulRecognizedUsers ? [] : [$recognizedPointers, count($recognizedUserIds)];
            $result = self::call(
                $ffi,
                'daveSessionProcessWelcome',
                $session->raw(),
                $welcomePointer,
                $welcomeLength,
                ...$recognizedArguments
            );
            if ($result === null || FFI::isNull($result)) {
                return false;
            }

            self::call($ffi, 'daveWelcomeResultDestroy', $result);

            return true;
        } catch (\Throwable $e) {
            self::$lastLoadError = $e->getMessage();

            return false;
        }
    }

    /**
     * Synchronizes the current signaling roster before any MLS operation (libdave 1.3+).
     *
     * @param list<string> $userIds
     */
    protected static function synchronizeRecognizedUsers(FFI $ffi, SessionHandle $session, array $userIds): void
    {
        if (! self::$statefulRecognizedUsers) {
            return;
        }

        $userIds = array_values(array_unique(array_map('strval', $userIds)));
        self::$recognizedUsers ??= new \WeakMap();
        $previous = self::$recognizedUsers[$session] ?? [];
        foreach (array_diff($previous, $userIds) as $userId) {
            self::call($ffi, 'daveSessionRemoveRecognizedUser', $session->raw(), $userId);
        }
        foreach (array_diff($userIds, $previous) as $userId) {
            self::call($ffi, 'daveSessionAddRecognizedUser', $session->raw(), $userId);
        }
        // Native recognition persists across Init/Reset, just as this snapshot does.
        self::$recognizedUsers[$session] = $userIds;
    }

    /** The serialised MLS key package for `$session`, or null. */
    public static function getMarshalledKeyPackage(SessionHandle $session): ?string
    {
        if (is_callable(self::$keyPackageCallback)) {
            return (self::$keyPackageCallback)($session);
        }

        $ffi = self::ffi();
        if (! $ffi instanceof FFI) {
            return null;
        }

        [$buffer, $length] = self::makeOutputByteBuffer();

        try {
            self::call($ffi, 'daveSessionGetMarshalledKeyPackage', $session->raw(), FFI::addr($buffer[0]), FFI::addr($length[0]));

            return self::takeOutputBytes($buffer, $length);
        } catch (\Throwable $e) {
            self::$lastLoadError = $e->getMessage();

            return null;
        }
    }

    /** A {@see KeyRatchetHandle} for `$userId` derived from `$session`, or null. */
    public static function getKeyRatchet(SessionHandle $session, string $userId): ?KeyRatchetHandle
    {
        if (is_callable(self::$keyRatchetCallback)) {
            return (self::$keyRatchetCallback)($session, $userId);
        }

        $ffi = self::ffi();
        if (! $ffi instanceof FFI) {
            return null;
        }

        try {
            $keyRatchet = self::call($ffi, 'daveSessionGetKeyRatchet', $session->raw(), $userId);

            return FFI::isNull($keyRatchet) ? null : new KeyRatchetHandle($keyRatchet);
        } catch (\Throwable $e) {
            self::$lastLoadError = $e->getMessage();

            return null;
        }
    }

    /** Creates a libdave media {@see EncryptorHandle}, or null on failure. */
    public static function createEncryptor(): ?EncryptorHandle
    {
        $ffi = self::ffi();
        if (! $ffi instanceof FFI) {
            return null;
        }

        try {
            $encryptor = self::call($ffi, 'daveEncryptorCreate');

            return FFI::isNull($encryptor) ? null : new EncryptorHandle($encryptor);
        } catch (\Throwable $e) {
            self::$lastLoadError = $e->getMessage();

            return null;
        }
    }

    /** Creates a libdave media {@see DecryptorHandle}, or null on failure. */
    public static function createDecryptor(): ?DecryptorHandle
    {
        if (is_callable(self::$createDecryptorCallback)) {
            return (self::$createDecryptorCallback)();
        }

        $ffi = self::ffi();
        if (! $ffi instanceof FFI) {
            return null;
        }

        try {
            $decryptor = self::call($ffi, 'daveDecryptorCreate');

            return FFI::isNull($decryptor) ? null : new DecryptorHandle($decryptor);
        } catch (\Throwable $e) {
            self::$lastLoadError = $e->getMessage();

            return null;
        }
    }

    /** Toggles passthrough (no-op encryption) on `$encryptor`. */
    public static function configureEncryptorPassthrough(EncryptorHandle $encryptor, bool $passthroughMode): bool
    {
        $ffi = self::ffi();
        if (! $ffi instanceof FFI) {
            return false;
        }

        try {
            self::call($ffi, 'daveEncryptorSetPassthroughMode', $encryptor->raw(), $passthroughMode);

            return true;
        } catch (\Throwable $e) {
            self::$lastLoadError = $e->getMessage();

            return false;
        }
    }

    /** Binds `$keyRatchet` as `$encryptor`'s key source. */
    public static function configureEncryptorKeyRatchet(EncryptorHandle $encryptor, KeyRatchetHandle $keyRatchet): bool
    {
        $ffi = self::ffi();
        if (! $ffi instanceof FFI) {
            return false;
        }

        try {
            self::call($ffi, 'daveEncryptorSetKeyRatchet', $encryptor->raw(), $keyRatchet->raw());

            return true;
        } catch (\Throwable $e) {
            self::$lastLoadError = $e->getMessage();

            return false;
        }
    }

    /** Encrypts `$frame` for `$ssrc` (codec `$codec`) with `$encryptor`; returns the ciphertext, or null on failure. */
    public static function encryptWithEncryptor(EncryptorHandle $encryptor, string $frame, int $ssrc, int $codec = self::CODEC_OPUS): ?string
    {
        $ffi = self::ffi();
        if (! $ffi instanceof FFI) {
            return null;
        }

        [$framePointer, $frameLength, $frameBuffer] = self::makeBytePointer($frame);
        if ($framePointer === null) {
            return null;
        }

        try {
            self::call($ffi, 'daveEncryptorAssignSsrcToCodec', $encryptor->raw(), $ssrc, $codec);

            $maxCiphertextSize = (int) self::call(
                $ffi,
                'daveEncryptorGetMaxCiphertextByteSize',
                $encryptor->raw(),
                self::MEDIA_TYPE_AUDIO,
                $frameLength
            );
            if ($maxCiphertextSize <= 0) {
                return null;
            }

            $encryptedFrame = $ffi->new("uint8_t[{$maxCiphertextSize}]");
            $bytesWritten = $ffi->new('size_t[1]');

            $result = (int) self::call(
                $ffi,
                'daveEncryptorEncrypt',
                $encryptor->raw(),
                self::MEDIA_TYPE_AUDIO,
                $ssrc,
                $framePointer,
                $frameLength,
                FFI::addr($encryptedFrame[0]),
                $maxCiphertextSize,
                FFI::addr($bytesWritten[0])
            );

            if ($result !== self::RESULT_SUCCESS) {
                return null;
            }

            return FFI::string(FFI::addr($encryptedFrame[0]), (int) $bytesWritten[0]);
        } catch (\Throwable $e) {
            self::$lastLoadError = $e->getMessage();

            return null;
        }
    }

    /** Toggles passthrough (no-op decryption) on `$decryptor`. */
    public static function configureDecryptorPassthrough(DecryptorHandle $decryptor, bool $passthroughMode): bool
    {
        if (is_callable(self::$decryptorPassthroughCallback)) {
            return (bool) (self::$decryptorPassthroughCallback)($decryptor, $passthroughMode);
        }

        $ffi = self::ffi();
        if (! $ffi instanceof FFI) {
            return false;
        }

        try {
            self::call($ffi, 'daveDecryptorTransitionToPassthroughMode', $decryptor->raw(), $passthroughMode);

            return true;
        } catch (\Throwable $e) {
            self::$lastLoadError = $e->getMessage();

            return false;
        }
    }

    /** Binds `$keyRatchet` as `$decryptor`'s key source. */
    public static function configureDecryptorKeyRatchet(DecryptorHandle $decryptor, KeyRatchetHandle $keyRatchet): bool
    {
        if (is_callable(self::$decryptorKeyRatchetCallback)) {
            return (bool) (self::$decryptorKeyRatchetCallback)($decryptor, $keyRatchet);
        }

        $ffi = self::ffi();
        if (! $ffi instanceof FFI) {
            return false;
        }

        try {
            self::call($ffi, 'daveDecryptorTransitionToKeyRatchet', $decryptor->raw(), $keyRatchet->raw());

            return true;
        } catch (\Throwable $e) {
            self::$lastLoadError = $e->getMessage();

            return false;
        }
    }

    /** Decrypts `$frame` with `$decryptor`; returns the plaintext, false on a decrypt failure, or null when unavailable. */
    public static function decryptWithDecryptor(DecryptorHandle $decryptor, string $frame): string|false|null
    {
        if (is_callable(self::$decryptWithDecryptorCallback)) {
            return (self::$decryptWithDecryptorCallback)($decryptor, $frame);
        }

        $ffi = self::ffi();
        if (! $ffi instanceof FFI) {
            return null;
        }

        [$framePointer, $frameLength, $frameBuffer] = self::makeBytePointer($frame);
        if ($framePointer === null) {
            return false;
        }

        try {
            $maxPlaintextSize = (int) self::call(
                $ffi,
                'daveDecryptorGetMaxPlaintextByteSize',
                $decryptor->raw(),
                self::MEDIA_TYPE_AUDIO,
                $frameLength
            );
            if ($maxPlaintextSize <= 0) {
                return false;
            }

            $plaintextFrame = $ffi->new("uint8_t[{$maxPlaintextSize}]");
            $bytesWritten = $ffi->new('size_t[1]');

            $result = (int) self::call(
                $ffi,
                'daveDecryptorDecrypt',
                $decryptor->raw(),
                self::MEDIA_TYPE_AUDIO,
                $framePointer,
                $frameLength,
                FFI::addr($plaintextFrame[0]),
                $maxPlaintextSize,
                FFI::addr($bytesWritten[0])
            );

            if ($result !== self::RESULT_SUCCESS) {
                return false;
            }

            return FFI::string(FFI::addr($plaintextFrame[0]), (int) $bytesWritten[0]);
        } catch (\Throwable $e) {
            self::$lastLoadError = $e->getMessage();

            return null;
        }
    }

    /** Calls libdave `$destroyMethod` on `$handle`, recording any error in {@see getLastDestroyError()}. */
    public static function destroyNativeHandle(mixed $handle, string $destroyMethod): void
    {
        $ffi = self::ffi();
        if (! $ffi instanceof FFI || $handle === null) {
            return;
        }

        try {
            self::call($ffi, $destroyMethod, $handle);
        } catch (\Throwable $e) {
            self::$lastDestroyError = "{$destroyMethod}: {$e->getMessage()}";
        }
    }

    /**
     * Loads the libdave shared library and its `dave.h` FFI definitions once,
     * discovering the library under `.cache/libdave/` or `DISCORDPHP_DAVE_LIBRARY`.
     * Failures are swallowed and surfaced via {@see getLastLoadError()}.
     */
    protected static function load(): void
    {
        if (self::$loaded) {
            return;
        }

        self::$loaded = true;

        if (! extension_loaded('ffi')) {
            self::$lastLoadError = 'ext-ffi is not loaded.';

            return;
        }

        $libraryPath = getenv('DISCORDPHP_DAVE_LIBRARY');
        if ($libraryPath === false || $libraryPath === '') {
            try {
                $libraryPath = self::resolveDefaultLibraryPath();
            } catch (\Exception $e) {
                self::$lastLoadError = $e->getMessage();

                return;
            }
        } elseif (! self::isAbsolutePath($libraryPath)) {
            self::$lastLoadError = 'DISCORDPHP_DAVE_LIBRARY must be an absolute path; got: '.$libraryPath;

            return;
        }

        try {
            $definitions = self::resolveDefinitions($libraryPath);
            self::$statefulRecognizedUsers = str_contains($definitions, 'daveSessionAddRecognizedUser(');

            self::$ffi = FFI::cdef(
                $definitions,
                $libraryPath
            );
        } catch (\Throwable $e) {
            self::$ffi = null;
            self::$lastLoadError = $e->getMessage();
        }
    }

    /**
     * Resolves the default library path by probing known locations.
     *
     * Probe order:
     * 1. Package root (relative to __DIR__): .cache/libdave/lib/libdave.{ext}
     * 2. Working directory: .cache/libdave/lib/libdave.{ext}
     *
     * @throws LibDaveNotFoundException when the library cannot be found in either location.
     */
    protected static function resolveDefaultLibraryPath(): string
    {
        $relative = match (PHP_OS_FAMILY) {
            'Darwin' => '.cache/libdave/lib/libdave.dylib',
            'Windows' => '.cache/libdave/bin/libdave.dll',
            default => '.cache/libdave/lib/libdave.so',
        };

        // Package root: __DIR__ is src/Discord/Voice/Dave — walk up 4 dirs
        $packageRoot = dirname(__DIR__, 4);
        $packagePath = $packageRoot.DIRECTORY_SEPARATOR.$relative;
        if (is_file($packagePath)) {
            return $packagePath;
        }

        // Working directory
        $cwdPath = getcwd().DIRECTORY_SEPARATOR.$relative;
        if (is_file($cwdPath)) {
            return $cwdPath;
        }

        throw LibDaveNotFoundException::fromRuntimeError(
            'libdave library not found in package cache or absolute path. Install with scripts/setup-libdave.sh or set DISCORDPHP_DAVE_LIBRARY.'
        );
    }

    /** Whether `$path` is absolute (leading `/`, or a `C:\` / `C:/` drive prefix on Windows). */
    protected static function isAbsolutePath(string $path): bool
    {
        // Unix absolute path starts with /
        // Windows absolute path starts with a drive letter like C:\ or C:/
        return str_starts_with($path, '/') || (PHP_OS_FAMILY === 'Windows' && preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1);
    }

    /**
     * Resolves FFI C definitions from the dave.h header file co-located with
     * the resolved library. Throws if the header cannot be found or parsed.
     */
    protected static function resolveDefinitions(string $libraryPath): string
    {
        $headerPath = self::deriveHeaderPath($libraryPath);

        if ($headerPath === null) {
            throw new \RuntimeException(
                'dave.h header not found alongside library at '.$libraryPath.'. '
                .'Run scripts/setup-libdave.sh to install both the library and headers.'
            );
        }

        $parsed = self::loadHeaderDefinitions($headerPath);
        if ($parsed === null) {
            throw new \RuntimeException(
                'Failed to parse dave.h header at '.$headerPath.'. '
                .'The file may be empty or unreadable.'
            );
        }

        return self::FFI_TYPEDEF_PRELUDE."\n".$parsed;
    }

    /**
     * Derives the dave.h header path from a resolved library path.
     *
     * Expected layout:
     *   Linux/macOS: {root}/.cache/libdave/lib/libdave.{so|dylib}
     *   Windows:     {root}/.cache/libdave/bin/libdave.dll
     * Header:        {root}/.cache/libdave/include/dave/dave.h
     */
    protected static function deriveHeaderPath(string $libraryPath): ?string
    {
        $libDir = dirname($libraryPath);
        $dirName = basename($libDir);
        if ($dirName !== 'lib' && $dirName !== 'bin') {
            return null;
        }

        $headerPath = dirname($libDir).'/include/dave/dave.h';

        return is_file($headerPath) ? $headerPath : null;
    }

    /**
     * Reads and preprocesses the dave.h C header into FFI-compatible declarations.
     *
     * Handles: preprocessor directives, DAVE_EXPORT attribute, opaque-handle
     * macro expansion, extern "C" blocks, and C doc comments.
     */
    public static function loadHeaderDefinitions(string $headerPath): ?string
    {
        $content = @file_get_contents($headerPath);
        if ($content === false) {
            return null;
        }

        // The Windows libdave release ships dave.h with CRLF line endings
        $content = str_replace(["\r\n", "\r"], "\n", $content);

        // Strip block comments (/** ... */ and /* ... */)
        $content = (string) preg_replace('/\/\*[\s\S]*?\*\//', '', $content);

        // Strip single-line comments (// ...)
        $content = (string) preg_replace('/\/\/[^\n]*/', '', $content);

        $lines = explode("\n", $content);
        $result = [];
        $ifdefDepth = 0;
        $insideIfdef = false;

        foreach ($lines as $line) {
            $trimmed = ltrim($line);

            // Skip preprocessor directives, tracking #if depth
            if (str_starts_with($trimmed, '#')) {
                if (preg_match('/^#\s*(?:if|ifdef|ifndef)\b/', $trimmed)) {
                    $ifdefDepth++;
                    $insideIfdef = true;
                } elseif (preg_match('/^#\s*endif\b/', $trimmed)) {
                    $ifdefDepth--;
                    if ($ifdefDepth <= 0) {
                        $ifdefDepth = 0;
                        $insideIfdef = false;
                    }
                }

                continue;
            }

            // Skip extern "C" { and its closing }
            if (preg_match('/^\s*extern\s+"C"\s*\{/', $trimmed)) {
                continue;
            }

            // Expand DECLARE_OPAQUE_HANDLE(Name) or DAVE_DECLARE_OPAQUE_HANDLE(Name)
            // → typedef struct Name_s* Name
            $expanded = preg_replace(
                '/^(?:DAVE_)?DECLARE_OPAQUE_HANDLE\(\s*(\w+)\s*\)\s*;$/',
                'typedef struct ${1}_s* ${1};',
                $trimmed
            );
            if ($expanded !== $trimmed) {
                $result[] = $expanded;

                continue;
            }

            // Strip DAVE_EXPORT attribute from function declarations
            $stripped = str_replace('DAVE_EXPORT ', '', $trimmed);

            // Skip empty lines and lone closing braces (from extern "C")
            if ($stripped === '' || $stripped === '}') {
                continue;
            }

            $result[] = $stripped;
        }

        $output = implode("\n", $result);

        return trim($output) !== '' ? $output : null;
    }

    /** The loaded {@see \FFI} binding (loading it on first call), or null when libdave is unavailable. */
    protected static function ffi(): ?FFI
    {
        self::load();

        return self::$ffi;
    }

    /**
     * @return array{0:mixed,1:int,2:mixed}
     */
    protected static function makeBytePointer(string $bytes): array
    {
        $ffi = self::$ffi;
        $length = strlen($bytes);
        if (! $ffi instanceof FFI || $length === 0) {
            return [null, $length, null];
        }

        $buffer = $ffi->new("uint8_t[{$length}]", false);
        FFI::memcpy($buffer, $bytes, $length);

        return [FFI::addr($buffer[0]), $length, $buffer];
    }

    /**
     * @param list<string> $strings
     *
     * @return array{0:mixed,1:list<mixed>}
     */
    protected static function makeStringPointerArray(array $strings): array
    {
        $ffi = self::$ffi;
        if (! $ffi instanceof FFI || $strings === []) {
            return [null, []];
        }

        $pointers = $ffi->new('char*['.count($strings).']', false);
        $buffers = [];

        foreach (array_values($strings) as $index => $string) {
            // Copy the string plus its trailing NUL in one memcpy. Offset-assigning the
            // terminator separately ($buffer[len] = "\0") makes PHPStan on PHP 8.3 infer
            // $buffer as array<int, string> and reject the FFI::cast() below.
            $nullTerminated = $string."\0";
            $buffer = $ffi->new('char['.strlen($nullTerminated).']', false);
            FFI::memcpy($buffer, $nullTerminated, strlen($nullTerminated));
            $buffers[] = $buffer;
            $pointers[$index] = $ffi->cast('char*', $buffer);
        }

        return [$pointers, $buffers];
    }

    /**
     * @return array{0:mixed,1:mixed}
     */
    protected static function makeOutputByteBuffer(): array
    {
        $ffi = self::$ffi;

        return [
            $ffi->new('uint8_t*[1]'),
            $ffi->new('size_t[1]'),
        ];
    }

    /** Reads `$length` bytes from a libdave-allocated output buffer and frees it. Returns null when the buffer pointer is null. */
    protected static function takeOutputBytes(mixed $buffer, mixed $length): ?string
    {
        $ffi = self::$ffi;
        if (! $ffi instanceof FFI || FFI::isNull($buffer[0])) {
            return null;
        }

        try {
            return FFI::string($ffi->cast('char*', $buffer[0]), (int) $length[0]);
        } finally {
            self::call($ffi, 'daveFree', $buffer[0]);
        }
    }

    /** Invokes libdave function `$method` on the FFI binding with `$arguments` (an indirection that keeps static analysers happy about the dynamic call). */
    protected static function call(FFI $ffi, string $method, mixed ...$arguments): mixed
    {
        /** @var mixed $native */
        $native = $ffi;

        return $native->$method(...$arguments);
    }
}
