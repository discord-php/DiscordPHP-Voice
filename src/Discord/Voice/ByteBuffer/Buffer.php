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

namespace Discord\Voice\ByteBuffer;

/**
 * Helper class for handling binary data.
 *
 * @author alexandre433
 *
 * @throws \InvalidArgumentException If invalid arguments are provided or buffer overflows.
 */
class Buffer extends AbstractBuffer implements \ArrayAccess
{
    use BufferArrayAccessTrait;

    protected \SplFixedArray $buffer;

    /**
     * @param string|int $argument A binary string to wrap, or a non-negative integer size to zero-fill.
     *
     * @throws \OutOfRangeException      When an integer size is negative.
     * @throws \InvalidArgumentException When the argument is neither a string nor an integer.
     */
    public function __construct($argument)
    {
        if (is_int($argument) && $argument < 0) {
            throw new \OutOfRangeException("Buffer size cannot be negative: {$argument}");
        }

        is_string($argument)
            ? $this->initializeStructs(strlen($argument), $argument)
            : (is_int($argument)
                ? $this->initializeStructs($argument, pack(FormatPackEnum::x->value."$argument"))
                : throw new \InvalidArgumentException('Constructor argument must be an binary string or integer'));
    }

    /** @return string The buffer's bytes as a raw binary string. */
    public function __toString(): string
    {
        return implode('', $this->buffer->toArray());
    }

    /**
     * Convenience factory equivalent to `new static($argument)`.
     *
     * @param string|int $argument
     */
    public static function make($argument): static
    {
        return new static($argument);
    }

    /**
     * Allocates the backing {@see \SplFixedArray} of `$length` bytes and copies
     * `$content` into it.
     *
     * @param int    $length
     * @param string $content
     */
    protected function initializeStructs($length, string $content): void
    {
        $this->buffer = new \SplFixedArray($length);
        for ($i = 0; $i < $length; $i++) {
            $this->buffer[$i] = $content[$i];
        }
    }

    /**
     * Inserts a value into the buffer at the specified offset.
     *
     * @param  FormatPackEnum|string $format
     * @param  mixed                 $value
     * @param  int                   $offset
     * @param  ?int                  $length
     * @return Buffer
     */
    protected function insert($format, $value, int $offset, ?int $length = null): self
    {
        $bytes = pack($format?->value ?? $format, $value);

        if (null === $length) {
            $length = strlen($bytes);
        }

        for ($i = 0; $i < strlen($bytes); $i++) {
            $this->buffer[$offset++] = $bytes[$i];
        }

        return $this;
    }

    /**
     * Extracts a value from the buffer at the specified offset.
     *
     * @param  FormatPackEnum|string $format
     * @param  int                   $offset
     * @param  int                   $length
     * @return mixed
     */
    protected function extract(FormatPackEnum|string $format, int $offset, int $length)
    {
        if ($offset < 0 || $length < 0 || ($offset + $length) > $this->buffer->getSize()) {
            throw new \OutOfRangeException(sprintf(
                'ByteBuffer read out of bounds: offset=%d, length=%d, buffer size=%d',
                $offset,
                $length,
                $this->buffer->getSize()
            ));
        }

        $encoded = '';
        for ($i = 0; $i < $length; $i++) {
            $encoded .= $this->buffer->offsetGet($offset + $i);
        }

        if ($format == FormatPackEnum::N && PHP_INT_SIZE <= 4) {
            [, $h, $l] = unpack('n*', $encoded);
            $result = $l + $h * 0x010000;
        } elseif ($format == FormatPackEnum::V && PHP_INT_SIZE <= 4) {
            [, $h, $l] = unpack('v*', $encoded);
            $result = $h + $l * 0x010000;
        } else {
            [, $result] = unpack($format instanceof FormatPackEnum ? $format->value : $format, $encoded);
        }

        return $result;
    }

    /**
     * Checks if the actual value exceeds the expected maximum size.
     *
     * @param  mixed                     $excpectedMax
     * @param  mixed                     $actual
     * @throws \InvalidArgumentException
     * @return static
     */
    protected function checkForOverSize($expectedMax, string|int $actual): self
    {
        if (is_int($actual) && $actual < 0) {
            throw new \OutOfRangeException("Buffer size cannot be negative: {$actual}");
        }

        if ($actual > $expectedMax) {
            throw new \InvalidArgumentException('actual exceeded expectedMax limit');
        }

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function length(): int
    {
        return $this->buffer->getSize();
    }

    /**
     * @inheritDoc
     */
    public function getLastEmptyPosition(): int
    {
        foreach ($this->buffer as $key => $value) {
            if (empty(trim($value))) {
                return $key;
            }
        }

        return 0;
    }

    /**
     * Writes a string to the buffer at the specified offset.
     *
     * @param  string   $value  The value that will be written.
     * @param  int|null $offset The offset that the value will be written at.
     * @return static
     *
     * @todo Next major release: narrow the native return type from `self` to `static`; it already returns `$this`.
     *       Not before, because `Buffer` is not final and a subclass overriding this with `: self` would fail to load.
     */
    public function write($value, ?int $offset = null): self
    {
        if (null === $offset) {
            $offset = $this->getLastEmptyPosition();
        }

        $length = strlen($value);
        $this->insert('a'.$length, $value, $offset, $length);

        return $this;
    }

    /**
     * Writes an 8-bit signed integer to the buffer at the specified offset.
     *
     * @param  int      $value  The value that will be written.
     * @param  int|null $offset The offset that the value will be written at.
     * @return static
     *
     * @todo Next major release: narrow the native return type from `self` to `static`; it already returns `$this`.
     *       Not before, because `Buffer` is not final and a subclass overriding this with `: self` would fail to load.
     */
    public function writeInt8($value, ?int $offset = null): self
    {
        if (null === $offset) {
            $offset = $this->getLastEmptyPosition();
        }

        $format = FormatPackEnum::C;
        $this->checkForOverSize(0xff, $value);
        $this->insert($format, $value, $offset, $format->getLength());

        return $this;
    }

    /**
     * Writes a 16-bit signed integer to the buffer at the specified offset.
     *
     * @param  int      $value  The value that will be written.
     * @param  int|null $offset The offset that the value will be written at.
     * @return static
     *
     * @todo Next major release: narrow the native return type from `self` to `static`; it already returns `$this`.
     *       Not before, because `Buffer` is not final and a subclass overriding this with `: self` would fail to load.
     */
    public function writeInt16BE($value, ?int $offset = null): self
    {
        if (null === $offset) {
            $offset = $this->getLastEmptyPosition();
        }

        $format = FormatPackEnum::n;
        $this->checkForOverSize(0xffff, $value);
        $this->insert($format, $value, $offset, $format->getLength());

        return $this;
    }

    /**
     * Writes a 16-bit signed integer to the buffer at the specified offset.
     *
     * @param  int      $value  The value that will be written.
     * @param  int|null $offset The offset that the value will be written at.
     * @return static
     *
     * @todo Next major release: narrow the native return type from `self` to `static`; it already returns `$this`.
     *       Not before, because `Buffer` is not final and a subclass overriding this with `: self` would fail to load.
     */
    public function writeInt16LE($value, ?int $offset = null): self
    {
        if (null === $offset) {
            $offset = $this->getLastEmptyPosition();
        }

        $format = FormatPackEnum::v;
        $this->checkForOverSize(0xffff, $value);
        $this->insert($format, $value, $offset, $format->getLength());

        return $this;
    }

    /**
     * Writes a 32-bit signed integer to the buffer at the specified offset.
     *
     * @param  int      $value  The value that will be written.
     * @param  int|null $offset The offset that the value will be written at.
     * @return static
     *
     * @todo Next major release: narrow the native return type from `self` to `static`; it already returns `$this`.
     *       Not before, because `Buffer` is not final and a subclass overriding this with `: self` would fail to load.
     */
    public function writeInt32BE($value, ?int $offset = null): self
    {
        if (null === $offset) {
            $offset = $this->getLastEmptyPosition();
        }

        $format = FormatPackEnum::N;
        $this->checkForOverSize(0xffffffff, $value);
        $this->insert($format, $value, $offset, $format->getLength());

        return $this;
    }

    /**
     * Writes a 32-bit signed integer to the buffer at the specified offset.
     *
     * @param  int      $value  The value that will be written.
     * @param  int|null $offset The offset that the value will be written at.
     * @return static
     *
     * @todo Next major release: narrow the native return type from `self` to `static`; it already returns `$this`.
     *       Not before, because `Buffer` is not final and a subclass overriding this with `: self` would fail to load.
     */
    #[\Override]
    public function writeInt32LE($value, ?int $offset = null): self
    {
        if (null === $offset) {
            $offset = $this->getLastEmptyPosition();
        }

        $format = FormatPackEnum::V;
        $this->checkForOverSize(0xffffffff, $value);
        $this->insert($format, $value, $offset, $format->getLength());

        return $this;
    }

    /**
     * Reads a string from the buffer at the specified offset.
     *
     * @param  int    $offset The offset to read from.
     * @param  int    $length The length of the string to read.
     * @return string The data read.
     *
     * @todo Next major release: declare the native return type `string`.
     *       Not before, because `Buffer` is not final and a subclass overriding this without a return type would fail to load.
     */
    public function read(int $offset, int $length)
    {
        return $this->extract('a'.$length, $offset, $length);
    }

    /**
     * @inheritDoc
     *
     * @todo Next major release: declare the native return type `int`.
     *       Not before, because `Buffer` is not final and a subclass overriding this without a return type would fail to load.
     */
    public function readInt8(int $offset)
    {
        $format = FormatPackEnum::C;

        return $this->extract($format, $offset, $format->getLength());
    }

    /**
     * @inheritDoc
     *
     * @todo Next major release: declare the native return type `int`.
     *       Not before, because `Buffer` is not final and a subclass overriding this without a return type would fail to load.
     */
    public function readInt16BE(int $offset)
    {
        $format = FormatPackEnum::n;

        return $this->extract($format, $offset, $format->getLength());
    }

    /**
     * @inheritDoc
     *
     * @todo Next major release: declare the native return type `int`.
     *       Not before, because `Buffer` is not final and a subclass overriding this without a return type would fail to load.
     */
    public function readInt16LE(int $offset)
    {
        $format = FormatPackEnum::v;

        return $this->extract($format, $offset, $format->getLength());
    }

    /**
     * @inheritDoc
     *
     * @todo Next major release: declare the native return type `int|float`. On 32-bit PHP, a value above
     *       `PHP_INT_MAX` comes back as a float, so `int` alone would not hold on every path.
     *       Not before, because `Buffer` is not final and a subclass overriding this without a return type would fail to load.
     */
    public function readInt32BE(int $offset)
    {
        $format = FormatPackEnum::N;

        return $this->extract($format, $offset, $format->getLength());
    }

    /**
     * @inheritDoc
     *
     * @todo Next major release: declare the native return type `int|float`. On 32-bit PHP, a value above
     *       `PHP_INT_MAX` comes back as a float, so `int` alone would not hold on every path.
     *       Not before, because `Buffer` is not final and a subclass overriding this without a return type would fail to load.
     */
    public function readInt32LE(int $offset)
    {
        $format = FormatPackEnum::V;

        return $this->extract($format, $offset, $format->getLength());
    }
}
