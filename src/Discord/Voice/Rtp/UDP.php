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

namespace Discord\Voice\Rtp;

use Discord\Voice\ByteBuffer\Buffer;
use Discord\Voice\Gateway\WS;
use Discord\WebSockets\Op;
use Psr\Log\LoggerInterface;
use React\EventLoop\TimerInterface;
use React\Datagram\Socket;
use React\EventLoop\LoopInterface;

/**
 * Handles the UDP connection & events for Discord voice.
 * This class manages the UDP socket for sending and receiving audio data,
 * handling heartbeats, and managing the voice connection state.
 *
 * @since 10.19.0
 */
class UDP extends Socket
{
    /**
     * The Parent Voice WebSocket Client.
     */
    public WS $ws;

    /**
     * Silence Frame Remain Count.
     */
    public int $silenceRemaining = 5;

    /**
     * The Opus Silence Frame.
     */
    public const string SILENCE_FRAME = "\xF8\xFF\xFE";

    /**
     * The stream time of the last packet.
     */
    public int $streamTime = 0;

    /**
     * Current heartbeat timer.
     */
    public ?TimerInterface $heartbeat = null;

    /**
     * Heartbeat interval in milliseconds.
     * The interval at which the heartbeat is sent.
     */
    public ?int $hbInterval = null;

    /**
     * Heartbeat sequence number.
     * This is used to keep track of the heartbeat messages sent.
     */
    protected int $hbSequence = 0;

    /**
     * The IP address of the UDP server.
     */
    public string $ip;

    /**
     * The port of the UDP server.
     */
    public int $port;

    /**
     * The SSRC identifier.
     * This is used to identify the source of the audio stream.
     */
    public null|string|int $ssrc;

    /**
     * @param \React\EventLoop\LoopInterface $loop
     * @param resource                       $socket
     * @param null|Buffer                    $buffer
     * @param null|WS                        $ws
     */
    public function __construct($loop, $socket, $buffer = null, ?WS $ws = null)
    {
        parent::__construct($loop, $socket, $buffer);

        if ($ws !== null) {
            $this->ws = $ws;

            if (null === $this->hbInterval) {
                // Set the heartbeat interval to the default value if not set.
                $this->hbInterval = $this->ws->vc->heartbeatInterval;
            }
        }
    }

    /**
     * Handles incoming messages from the UDP server.
     * This is where we handle the audio data received from the server.
     */
    public function handleMessages(string $secret): self
    {
        // The key and the mode both come from the same session description.
        $mode = $this->ws->getEncryptionMode();

        return $this->on('message', function (string $message) use ($secret, $mode) {
            // Minimum valid RTP+encryption overhead: 12 (header) + 4 (nonce) + 16 (auth tag) = 32 bytes
            if (strlen($message) < 32) {
                return null;
            }

            // Per RFC 5761: reject non-RTP-v2 packets and RTCP packets (PT 72-95, which maps to
            // RTCP payload types 200-223 after stripping the marker bit). Discord voice RTP uses
            // PT=0x78 (120), so this will not affect legitimate audio packets.
            $byte0 = ord($message[0]);
            $byte1 = ord($message[1]);
            $pt = $byte1 & 0x7F;
            if (($byte0 & 0xC0) !== 0x80 || ($pt >= 72 && $pt <= 95)) {
                return null;
            }

            if ($this->ws->vc->deaf) {
                return null;
            }

            return $this->ws->vc->handleAudioData(new Packet(
                $message,
                key: $secret,
                inboundFrameDecryptor: [$this->ws->vc, 'decryptDaveFrame'],
                mode: $mode,
            ));
        });
    }

    /**
     * Handles the sending of the SSRC to the server.
     * This is necessary for the server to know which SSRC we are using.
     */
    public function handleSsrcSending(): self
    {
        $buffer = new Buffer(74);
        $buffer[1] = "\x01";
        $buffer[3] = "\x46";
        $buffer->writeUInt32BE($this->ws->vc->ssrc, 4);
        $this->getLoop()->addTimer(0.1, fn () => $this->send($buffer->__toString()));

        return $this;
    }

    /**
     * Handles the heartbeat for the UDP client.
     * To keep the connection open and responsive.
     */
    public function handleHeartbeat(): self
    {
        if (empty($this->hbInterval)) {
            $this->hbInterval = $this->ws->vc->heartbeatInterval;
        }

        if (null === $this->getLoop()) {
            $this->getLogger()->error('No event loop found. Cannot handle heartbeat.');

            return $this;
        }

        $this->heartbeat = $this->getLoop()->addPeriodicTimer(
            $this->hbInterval / 1000,
            function (): void {
                $buffer = new Buffer(9);
                $buffer[0] = 0xC9;
                $buffer->writeUInt64LE($this->hbSequence, 1);
                ++$this->hbSequence;

                $this->send($buffer->__toString());
                $this->ws->vc->emit('udp-heartbeat', []);

                $this->getLogger()->debug('sent UDP heartbeat');
            }
        );

        return $this;
    }

    /**
     * Decodes the first UDP message received from the server.
     * To discover which IP and port we should connect to.
     *
     * @see https://discord.com/developers/docs/topics/voice-connections#ip-discovery
     */
    public function decodeOnce(): self
    {
        return $this->once('message', function (string $message) {
            /**
             * Unpacks the message into an array.
             *
             * C2 (unsigned char)   | Type      | 2 bytes   | Values 0x1 and 0x2 indicate request and response, respectively
             * n (unsigned short)   | Length    | 2 bytes   | Length of the following data
             * I (unsigned int)     | SSRC      | 4 bytes   | The SSRC of the sender
             * A64 (string)         | Address   | 64 bytes  | The IP address of the sender
             * n (unsigned short)   | Port      | 2 bytes   | The port of the sender
             *
             * @see https://discord.com/developers/docs/topics/voice-connections#ip-discovery
             * @see https://www.php.net/manual/en/function.unpack.php
             * @see https://www.php.net/manual/en/function.pack.php For the formats
             */
            $unpackedMessageArray = \unpack('C2Type/nLength/NSSRC/A64Address/nPort', $message);

            $discoveredSsrc = $unpackedMessageArray['SSRC'];
            if ($this->ws->vc->ssrc !== null && $discoveredSsrc !== $this->ws->vc->ssrc) {
                $this->getLogger()->warning('IP discovery SSRC mismatch — keeping expected SSRC', [
                    'expected' => $this->ws->vc->ssrc,
                    'discovered' => $discoveredSsrc,
                ]);
            } else {
                $this->ws->vc->ssrc = $discoveredSsrc;
            }
            $ip = rtrim($unpackedMessageArray['Address'], "\0");
            $port = $unpackedMessageArray['Port'];

            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                $this->getLogger()->warning('IP discovery returned an invalid IP address', ['ip' => $ip]);

                return;
            }

            if ($port < 1 || $port > 65535) {
                $this->getLogger()->warning('IP discovery returned an out-of-range port', ['port' => $port]);

                return;
            }

            $this->getLogger()->debug('received our IP and port', ['ip' => $ip, 'port' => $port]);

            $this->ws->send([
                'op' => Op::VOICE_SELECT_PROTOCOL,
                'd' => [
                    'protocol' => 'udp',
                    'data' => [
                        'address' => $ip,
                        'port' => $port,
                        'mode' => $this->ws->mode,
                    ],
                ],
            ]);
        });
    }

    /**
     * Handles errors that occur during UDP communication.
     */
    public function handleErrors(): self
    {
        return $this->on('error', function (\Throwable $e): void {
            $this->getLogger()->error('UDP error', ['e' => $e->getMessage()]);
            $this->ws->vc->emit('udp-error', [$e]);
        });
    }

    /**
     * Insert 5 frames of silence.
     *
     * @link https://discord.com/developers/docs/topics/voice-connections#voice-data-interpolation
     */
    public function insertSilence(): void
    {
        while ($this->silenceRemaining-- > 0) {
            $this->sendBuffer(self::SILENCE_FRAME);
        }
    }

    /**
     * Sends a buffer to the UDP socket.
     */
    public function sendBuffer(string $data): void
    {
        // Hot path (~50 calls/s per stream): resolve the voice client once
        // instead of walking `$this->ws->vc` on every field access below.
        $vc = $this->ws->vc;

        // While a reconnect negotiates a new session there is no key to encrypt with yet.
        if (! $vc->ready || $this->ws->getSecretKey() === null) {
            return;
        }

        $packet = new Packet(
            $data,
            $vc->ssrc,
            $vc->seq,
            $vc->timestamp,
            false,
            $this->ws->getSecretKey(),
            [$vc, 'encryptDaveFrame'],
            null,
            $vc->nonce,
            $this->ws->getEncryptionMode(),
        );
        $this->send($packet->getEncryptedMessage());

        $this->streamTime = (int) microtime(true);
        $vc->emit('packet-sent', [$packet]);

        // Advance counters — shared path for both audio and silence frames.
        if (++$vc->seq >= 2 ** 16) {
            $vc->seq = 0;
        }

        if (++$vc->nonce >= 2 ** 32) {
            $vc->nonce = 0;
            $vc->getLogger()->critical(
                'Voice nonce counter wrapped at 2^32. Triggering reconnect.',
                ['guild' => $vc->channel->guild_id ?? null]
            );
            $vc->handleVoiceServerChange($vc->data);
        }

        if (($vc->timestamp += ($vc->frameSize * 48)) >= 2 ** 32) {
            $vc->timestamp = 0;
        }
    }

    /**
     * Closes the UDP client and cancels the heartbeat timer.
     */
    public function close(): void
    {
        if ($this->heartbeat) {
            $this->getLoop()->cancelTimer($this->heartbeat);
            $this->heartbeat = null;
        }

        parent::close();
    }

    /**
     * Whether the socket is already closed.
     */
    public function isClosed(): bool
    {
        return ! $this->socket;
    }

    /**
     * Refreshes the silence frames.
     */
    public function refreshSilenceFrames(): void
    {
        if (! $this->ws->vc->paused) {
            // If the voice client is paused, we don't need to refresh the silence frames.
            return;
        }

        $this->silenceRemaining = 5;
    }

    /**
     * Gets the logger instance.
     */
    protected function getLogger(): LoggerInterface
    {
        return $this->ws->getLogger();
    }

    /**
     * Gets the event loop instance.
     */
    protected function getLoop(): LoopInterface
    {
        return $this->ws->getLoop();
    }
}
