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

class BinaryFrame
{
    /** 1 byte: opcode (uint8). */
    protected const CLIENT_MIN_HEADER_SIZE = 1;
    /** 3 bytes: sequence (uint16 big-endian) + opcode (uint8). */
    protected const SERVER_MIN_HEADER_SIZE = 3;
    protected const SERVER_HEADER_UNPACK_FORMAT = 'nsequence/Copcode';
    protected const CLIENT_HEADER_UNPACK_FORMAT = 'Copcode';

    /**
     * @param int|null $sequence Gateway sequence number (server frames only; null for client frames).
     * @param int      $opcode   DAVE binary opcode.
     * @param string   $payload  Raw MLS/DAVE payload following the header.
     */
    public function __construct(
        public readonly ?int $sequence,
        public readonly int $opcode,
        public readonly string $payload = ''
    ) {
    }

    /**
     * @param  string      $payload Raw binary payload received from the voice gateway server.
     * @return static|null Null if the payload is too short to contain the server header or unpack fails.
     */
    public static function fromServerPayload(string $payload): ?self
    {
        if (strlen($payload) < self::SERVER_MIN_HEADER_SIZE) {
            return null; // payload too short to contain the 3-byte server header
        }

        $header = unpack(self::SERVER_HEADER_UNPACK_FORMAT, substr($payload, 0, self::SERVER_MIN_HEADER_SIZE));
        if (! $header) {
            return null; // unpack failed — malformed header bytes
        }

        return new self(
            $header['sequence'],
            $header['opcode'],
            substr($payload, self::SERVER_MIN_HEADER_SIZE)
        );
    }

    /**
     * @deprecated Use {@see self::fromServerPayload()} instead.
     */
    public static function fromPayload(string $payload): ?self
    {
        return self::fromServerPayload($payload);
    }

    /**
     * @param  string      $payload Raw binary payload received from a voice gateway client.
     * @return static|null Null if the payload is too short to contain the client header or unpack fails.
     */
    public static function fromClientPayload(string $payload): ?self
    {
        if (strlen($payload) < self::CLIENT_MIN_HEADER_SIZE) {
            return null; // payload too short to contain the 1-byte client header
        }

        $header = unpack(self::CLIENT_HEADER_UNPACK_FORMAT, substr($payload, 0, self::CLIENT_MIN_HEADER_SIZE));
        if (! $header) {
            return null; // unpack failed — malformed header byte
        }

        return new self(
            null,
            $header['opcode'],
            substr($payload, self::CLIENT_MIN_HEADER_SIZE)
        );
    }

    /**
     * Serialises this frame with the 3-byte server header (uint16 big-endian sequence + uint8 opcode).
     *
     * @throws \RuntimeException if this frame has no sequence number.
     */
    public function toServerPayload(): string
    {
        if ($this->sequence === null) {
            throw new \RuntimeException('Server DAVE binary frames require a sequence number.');
        }

        return pack('nC', $this->sequence, $this->opcode).$this->payload;
    }

    /**
     * @deprecated Use {@see self::toServerPayload()} instead.
     */
    public function toPayload(): string
    {
        return $this->toServerPayload();
    }

    /** Serialises this frame with the 1-byte client header (uint8 opcode). */
    public function toClientPayload(): string
    {
        return pack('C', $this->opcode).$this->payload;
    }
}
