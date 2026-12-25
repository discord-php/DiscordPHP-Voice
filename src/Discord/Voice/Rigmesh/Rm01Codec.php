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
 * Pure-PHP, PHP 8.3+-compatible codec for Rigmesh RM01 binary framing.
 *
 * Wire format (matches Valgorithms\Rigmesh\Protocol\Framing\FrameCodec):
 *   4 bytes: ASCII magic "RM01"
 *   4 bytes: big-endian uint32 header JSON length
 *   4 bytes: big-endian uint32 raw payload length
 *   N bytes: UTF-8 JSON header
 *   M bytes: raw binary payload
 */
class Rm01Codec
{
    public const MAGIC = 'RM01';
    public const PREFIX_BYTES = 12;
    public const DEFAULT_MAX_HEADER_BYTES = 262144;
    public const DEFAULT_MAX_PAYLOAD_BYTES = 16777216;

    protected int $maxHeaderBytes;
    protected int $maxPayloadBytes;

    public function __construct(
        int $maxHeaderBytes = self::DEFAULT_MAX_HEADER_BYTES,
        int $maxPayloadBytes = self::DEFAULT_MAX_PAYLOAD_BYTES
    ) {
        if ($maxHeaderBytes <= 0 || $maxPayloadBytes < 0) {
            throw new \InvalidArgumentException('Invalid RM01 frame size limits.');
        }

        $this->maxHeaderBytes = $maxHeaderBytes;
        $this->maxPayloadBytes = $maxPayloadBytes;
    }

    /**
     * Encodes an RM01 frame from a JSON-serializable header array and raw binary payload.
     *
     * @param array<string, mixed> $header
     * @param string               $payload
     */
    public function encode(array $header, string $payload = ''): string
    {
        try {
            $headerJson = json_encode($header, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('RM01 frame header is not JSON-encodable.', 0, $e);
        }

        $headerLen = strlen($headerJson);
        $payloadLen = strlen($payload);

        if ($headerLen > $this->maxHeaderBytes) {
            throw new \InvalidArgumentException("RM01 header exceeds max size ({$headerLen} > {$this->maxHeaderBytes}).");
        }
        if ($payloadLen > $this->maxPayloadBytes) {
            throw new \InvalidArgumentException("RM01 payload exceeds max size ({$payloadLen} > {$this->maxPayloadBytes}).");
        }

        return self::MAGIC.pack('NN', $headerLen, $payloadLen).$headerJson.$payload;
    }

    /**
     * Extracts all complete frames from a streaming byte buffer, mutating `$buffer`
     * to keep any trailing partial bytes.
     *
     * @param string $buffer
     *
     * @return list<array{header: array<string, mixed>, payload: string}>
     */
    public function drain(string &$buffer): array
    {
        $frames = [];
        $offset = 0;
        $total = strlen($buffer);

        while ($total - $offset >= self::PREFIX_BYTES) {
            $magic = substr($buffer, $offset, 4);
            if ($magic !== self::MAGIC) {
                throw new \RuntimeException('Invalid RM01 frame magic.');
            }

            /** @var array{1: int, 2: int}|false $lengths */
            $lengths = unpack('N2', substr($buffer, $offset + 4, 8));
            if ($lengths === false) {
                throw new \RuntimeException('Failed to unpack RM01 frame prefix.');
            }

            $headerLen = $lengths[1];
            $payloadLen = $lengths[2];

            if ($headerLen <= 0 || $headerLen > $this->maxHeaderBytes) {
                throw new \RuntimeException("RM01 frame header length out of bounds: {$headerLen}.");
            }
            if ($payloadLen > $this->maxPayloadBytes) {
                throw new \RuntimeException("RM01 frame payload length out of bounds: {$payloadLen}.");
            }

            $frameSize = self::PREFIX_BYTES + $headerLen + $payloadLen;
            if ($total - $offset < $frameSize) {
                break;
            }

            $headerRaw = substr($buffer, $offset + self::PREFIX_BYTES, $headerLen);
            $payload = substr($buffer, $offset + self::PREFIX_BYTES + $headerLen, $payloadLen);

            try {
                $decoded = json_decode($headerRaw, true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new \RuntimeException('Malformed JSON RM01 frame header.', 0, $e);
            }

            if (! is_array($decoded)) {
                throw new \RuntimeException('RM01 frame header must decode to a JSON object.');
            }

            /** @var array<string, mixed> $decoded */
            $frames[] = [
                'header' => $decoded,
                'payload' => $payload,
            ];
            $offset += $frameSize;
        }

        if ($offset > 0) {
            $buffer = substr($buffer, $offset);
        }

        return $frames;
    }

    /**
     * Decodes a byte string containing exactly one complete RM01 frame.
     *
     * @param string $bytes
     *
     * @return array{header: array<string, mixed>, payload: string}
     */
    public function decodeSingle(string $bytes): array
    {
        $buffer = $bytes;
        $frames = $this->drain($buffer);
        if (count($frames) !== 1 || $buffer !== '') {
            throw new \RuntimeException('Expected exactly one complete RM01 frame.');
        }

        return $frames[0];
    }
}
