<?php

/*
 * This file is part of the Predis package.
 *
 * (c) 2009-2020 Daniele Alessandri
 * (c) 2021-2026 Till Krüss
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Predis\Connection\Resource;

use Error;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

class Stream implements StreamInterface
{
    /**
     * @see https://www.php.net/manual/en/function.fopen.php
     * @see https://www.php.net/manual/en/function.gzopen.php
     */
    private const READABLE_MODES = '/r|a\+|ab\+|w\+|wb\+|x\+|xb\+|c\+|cb\+/';
    private const WRITABLE_MODES = '/a|w|r\+|rb\+|rw|x|c/';

    /**
     * @var resource
     */
    private $stream;

    /**
     * @var bool
     */
    private $seekable;

    /**
     * @var bool
     */
    private $readable;

    /**
     * @var bool
     */
    private $writable;

    /**
     * @var float|null
     */
    private $readDeadline;

    /**
     * @param  resource                 $stream
     * @throws InvalidArgumentException if stream is not a valid resource.
     */
    public function __construct($stream)
    {
        if (!is_resource($stream)) {
            throw new InvalidArgumentException('Given stream is not a valid resource');
        }

        $this->stream = $stream;
        $metadata = stream_get_meta_data($this->stream);
        $this->seekable = $metadata['seekable'];
        $this->readable = (bool) preg_match(self::READABLE_MODES, $metadata['mode']);
        $this->writable = (bool) preg_match(self::WRITABLE_MODES, $metadata['mode']);
    }

    /**
     * {@inheritDoc}
     */
    public function __toString(): string
    {
        if ($this->isSeekable()) {
            $this->seek(0);
        }

        return $this->getContents();
    }

    /**
     * {@inheritDoc}
     */
    public function close(): void
    {
        if (isset($this->stream)) {
            fclose($this->stream);
        }

        $this->detach();
    }

    /**
     * {@inheritDoc}
     */
    public function detach()
    {
        if (!isset($this->stream)) {
            return null;
        }

        $result = $this->stream;
        unset($this->stream);
        $this->readable = $this->writable = $this->seekable = false;

        return $result;
    }

    /**
     * {@inheritDoc}
     */
    public function getSize(): ?int
    {
        if (!isset($this->stream)) {
            return null;
        }

        $stats = fstat($this->stream);
        if (is_array($stats) && isset($stats['size'])) {
            return $stats['size'];
        }

        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function tell(): int
    {
        if (!isset($this->stream)) {
            throw new RuntimeException('Stream is detached');
        }

        $result = ftell($this->stream);

        if ($result === false) {
            throw new RuntimeException('Unable to determine stream position');
        }

        return $result;
    }

    /**
     * {@inheritDoc}
     */
    public function eof(): bool
    {
        if (!isset($this->stream)) {
            throw new RuntimeException('Stream is detached');
        }

        return feof($this->stream);
    }

    /**
     * {@inheritDoc}
     */
    public function isSeekable(): bool
    {
        return $this->seekable;
    }

    /**
     * {@inheritDoc}
     */
    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        if (!isset($this->stream)) {
            throw new RuntimeException('Stream is detached');
        }

        if (!$this->isSeekable()) {
            throw new RuntimeException('Stream is not seekable');
        }

        if (fseek($this->stream, $offset, $whence) === -1) {
            throw new RuntimeException("Unable to seek stream from offset {$offset} to whence {$whence}");
        }
    }

    /**
     * {@inheritDoc}
     */
    public function rewind(): void
    {
        $this->seek(0);
    }

    /**
     * {@inheritDoc}
     */
    public function isWritable(): bool
    {
        return $this->writable;
    }

    /**
     * {@inheritDoc}
     * @throws RuntimeException
     */
    public function write(string $string): int
    {
        if (!isset($this->stream)) {
            throw new RuntimeException('Stream is detached');
        }

        if (!$this->isWritable()) {
            throw new RuntimeException('Cannot write to a non-writable stream');
        }

        // Suppressed: some error handlers (Laravel, Symfony, Laminas) convert engine
        // notices/warnings into thrown exceptions, which would otherwise bypass the
        // return-value handling below and leave a dead connection looking "connected".
        $result = @fwrite($this->stream, $string);

        if ($result === false || $result === 0) {
            $metadata = $this->getMetadata();

            if ($this->eof()) {
                throw new RuntimeException('Connection closed by peer during write', 1);
            }

            if (!is_resource($this->stream)) {
                throw new RuntimeException(
                    'Stream resource is no longer valid',
                    1
                );
            }

            if (array_key_exists('timed_out', $metadata) && $metadata['timed_out']) {
                throw new RuntimeException(
                    'Stream has been timed out',
                    2
                );
            }

            throw new RuntimeException('Unable to write to stream', 1);
        }

        return $result;
    }

    /**
     * {@inheritDoc}
     */
    public function isReadable(): bool
    {
        return $this->readable;
    }

    /**
     * {@inheritDoc}
     * @param  int              $length If length = -1, reads a stream line by line (e.g fgets())
     * @throws RuntimeException
     */
    public function read(int $length): string
    {
        if (!isset($this->stream)) {
            throw new RuntimeException('Stream is detached');
        }

        if (!$this->isReadable()) {
            throw new RuntimeException('Cannot read from non-readable stream');
        }

        if ($length < -1) {
            throw new RuntimeException('Length parameter cannot be negative');
        }

        if (0 === $length) {
            return '';
        }

        if ($this->readDeadline !== null) {
            return $this->readUntilDeadline($length, $this->readDeadline);
        }

        // Suppressed: see the note in write() above.
        if ($length === -1) {
            $string = @fgets($this->stream);
        } else {
            $string = @fread($this->stream, $length);
        }

        if (false === $string || ('' === $string && $this->eof())) {
            $metadata = $this->getMetadata();

            if ($this->eof()) {
                throw new RuntimeException('Connection closed by peer during read', 1);
            }

            if (!is_resource($this->stream)) {
                throw new RuntimeException(
                    'Stream resource is no longer valid',
                    1
                );
            }

            if (array_key_exists('timed_out', $metadata) && $metadata['timed_out']) {
                throw new RuntimeException(
                    'Stream has been timed out',
                    2
                );
            }

            throw new RuntimeException('Unable to read from stream', 1);
        }

        return $string;
    }

    /**
     * @internal
     *
     * @return mixed
     */
    public function withReadDeadline(float $deadline, callable $read)
    {
        $previous = $this->readDeadline;
        $this->readDeadline = $previous === null ? $deadline : min($previous, $deadline);

        try {
            return $read();
        } finally {
            $this->readDeadline = $previous;
        }
    }

    /**
     * Socket readiness promises bytes, so a line can need more than one read.
     */
    private function readUntilDeadline(int $length, float $deadline): string
    {
        $blocked = $this->getMetadata('blocked');
        if ($blocked && !stream_set_blocking($this->stream, false)) {
            throw new RuntimeException('Unable to read from stream without blocking', 1);
        }

        try {
            $line = '';
            while (($remaining = $deadline - microtime(true)) > 0) {
                $chunk = $length === -1 ? @fgets($this->stream) : @fread($this->stream, $length);
                if ($chunk !== false && $chunk !== '') {
                    if ($length !== -1) {
                        return $chunk;
                    }
                    $line .= $chunk;
                    if (substr($line, -1) === "\n") {
                        return $line;
                    }
                }

                if (microtime(true) >= $deadline) {
                    break;
                }

                if ($this->eof()) {
                    throw new RuntimeException('Connection closed by peer during read', 1);
                }

                if ($chunk === false || $chunk === '') {
                    usleep((int) ceil(min($remaining, 0.001) * 1000000));
                }
            }

            throw new RuntimeException('Stream has been timed out', 2);
        } finally {
            if ($blocked) {
                stream_set_blocking($this->stream, true);
            }
        }
    }

    /**
     * {@inheritDoc}
     */
    public function getContents(): string
    {
        if (!isset($this->stream)) {
            throw new RuntimeException('Stream is detached');
        }

        if (!$this->isReadable()) {
            throw new RuntimeException('Cannot read from non-readable stream');
        }

        return stream_get_contents($this->stream);
    }

    /**
     * Returns the address of the remote end of a socket stream, such as "127.0.0.1:6379".
     *
     * @return string|null
     */
    public function getPeerName(): ?string
    {
        if (!isset($this->stream)) {
            return null;
        }

        return stream_socket_get_name($this->stream, true) ?: null;
    }

    /**
     * {@inheritDoc}
     * @return mixed
     */
    public function getMetadata(?string $key = null)
    {
        if (!isset($this->stream)) {
            return null;
        }

        if (!$key) {
            return stream_get_meta_data($this->stream);
        }

        $metadata = stream_get_meta_data($this->stream);

        return $metadata[$key] ?? null;
    }

    /**
     * Checks whether the stream has buffered or immediately readable data
     * (or has reached EOF) without blocking.
     *
     * @return bool
     */
    public function hasDataToRead(): bool
    {
        if (!isset($this->stream) || !$this->isReadable()) {
            return false;
        }

        // Treat EOF on an open stream as readable so read() surfaces peer closure.
        if ($this->eof()) {
            return true;
        }

        $metadata = stream_get_meta_data($this->stream);

        if (isset($metadata['unread_bytes']) && $metadata['unread_bytes'] > 0) {
            return true;
        }

        $read = [$this->stream];
        $write = null;
        $except = null;

        // Capture stream_select() warnings without leaking them to application
        // error handlers: non-selectable streams emit a warning and return
        // false on PHP 7.x (or throw ValueError on PHP 8.0+), while FD >=
        // FD_SETSIZE emits a warning and returns 0 on PHP 7.x or false on 8.x.
        $selectFailed = false;
        $nonSelectable = false;
        set_error_handler(static function (int $severity, string $message) use (&$selectFailed, &$nonSelectable): bool {
            $selectFailed = true;

            if (false !== strpos($message, 'cannot represent a stream')) {
                $nonSelectable = true;
            }

            return true;
        });

        try {
            $ready = stream_select($read, $write, $except, 0, 0);
        } catch (Error $e) {
            return false;
        } finally {
            restore_error_handler();
        }

        if ($ready === false || $selectFailed) {
            if ($nonSelectable) {
                return false;
            }

            $streamType = $metadata['stream_type'] ?? '';

            // If stream_select() fails or cannot monitor a selectable stream
            // (e.g. FD >= FD_SETSIZE), treat it as readable so callers do not
            // skip waiting data forever.
            return !in_array($streamType, ['MEMORY', 'TEMP', 'user-space'], true);
        }

        return $ready > 0;
    }
}
