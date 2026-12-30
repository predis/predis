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

namespace Predis\Connection;

use Predis\Command\CommandInterface;
use Predis\Command\RawCommand;
use Predis\CommunicationException;
use Predis\Connection\Resource\Exception\StreamInitException;
use Predis\Connection\Resource\Stream;
use Predis\Connection\Resource\StreamFactory;
use Predis\Connection\Resource\StreamFactoryInterface;
use Predis\Consumer\Push\PushNotificationException;
use Predis\Consumer\Push\PushResponse;
use Predis\Observability\ObservabilityInstance;
use Predis\Protocol\Parser\Strategy\Resp2Strategy;
use Predis\Protocol\Parser\Strategy\Resp3Strategy;
use Predis\Protocol\Parser\UnexpectedTypeException;
use Predis\Response\Error;
use Predis\Response\ErrorInterface as ErrorResponseInterface;
use Predis\Response\ServerException;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

/**
 * Standard connection to Redis servers implemented on top of PHP's streams.
 * The connection parameters supported by this class are:.
 *
 *  - scheme: it can be either 'redis', 'tcp', 'rediss', 'tls' or 'unix'.
 *  - host: hostname or IP address of the server.
 *  - port: TCP port of the server.
 *  - path: path of a UNIX domain socket when scheme is 'unix'.
 *  - timeout: timeout to perform the connection (default is 5 seconds).
 *  - read_write_timeout: timeout of read / write operations.
 *  - async_connect: performs the connection asynchronously.
 *  - tcp_nodelay: enables or disables Nagle's algorithm for coalescing.
 *  - persistent: the connection is left intact after a GC collection.
 *  - ssl: context options array (see http://php.net/manual/en/context.ssl.php)
 *
 * @method StreamInterface getResource()
 */
class StreamConnection extends AbstractConnection
{
    /**
     * @var StreamFactoryInterface
     */
    protected $streamFactory;

    /**
     * @var string|null
     */
    protected $peerName;

    /**
     * @param ParametersInterface         $parameters
     * @param StreamFactoryInterface|null $factory
     */
    public function __construct(ParametersInterface $parameters, ?StreamFactoryInterface $factory = null)
    {
        parent::__construct($parameters);
        $this->streamFactory = $factory ?? new StreamFactory();
    }

    /**
     * Disconnects from the server and destroys the underlying resource when the
     * garbage collector kicks in only if the connection has not been marked as
     * persistent.
     */
    public function __destruct()
    {
        if ($this->isPersistent()) {
            return;
        }

        $this->disconnect();
    }

    /**
     * Returns whether the stream is persistent, by the same rules as the stream factory.
     *
     * @return bool
     */
    private function isPersistent(): bool
    {
        return false !== filter_var(
            $this->parameters->persistent,
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE
        );
    }

    /**
     * {@inheritdoc}
     */
    protected function createResource(): StreamInterface
    {
        return $this->streamFactory->createStream($this->parameters);
    }

    /**
     * {@inheritdoc}
     */
    public function connect()
    {
        if (!parent::connect()) {
            return;
        }

        $this->refreshPeerName();

        $responses = $this->isPersistent()
            ? $this->initializePersistentStream()
            : $this->sendPipeline($this->initCommands);

        if ($responses && $responses[0][0] instanceof ErrorResponseInterface) {
            // Error in HELLO command, Redis < 6.0.
            // We need to handle it separately and re-send other commands.
            $this->handleOnConnectResponse($responses[0][0], $responses[0][1]);
            $responses = $this->sendPipeline(array_slice($this->initCommands, 1));
        }

        foreach ($responses as $response) {
            $this->handleOnConnectResponse($response[0], $response[1]);
        }

        $this->replaySessionCommands();
        $this->onConnected();
    }

    /**
     * Sends the init commands on a persistent stream, which an earlier request may
     * have left with unread replies or session state (e.g. MULTI or Pub/Sub).
     *
     * RESET clears the session state (Redis >= 6.2, its error is ignored on older
     * versions) and the random ECHO proves that replies match their commands. The
     * stream is replaced if that fails.
     *
     * @return array<int, array>
     * @throws CommunicationException
     */
    private function initializePersistentStream(): array
    {
        $stream = $this->getResource();

        if (!$stream->eof() && !$stream->getMetadata('unread_bytes')) {
            $nonce = bin2hex(random_bytes(16));
            $reset = new RawCommand('RESET');
            $echo = new RawCommand('ECHO', [$nonce]);

            try {
                $responses = $this->sendPipeline(array_merge([$reset], $this->initCommands, [$echo]));

                if (array_pop($responses)[0] === $nonce) {
                    return array_slice($responses, 1);
                }
            } catch (Throwable $e) {
                // Unread replies can fail to parse in any way, the stream is replaced below.
            }
        }

        $this->disconnect();
        parent::connect();
        $this->refreshPeerName();

        return $this->sendPipeline($this->initCommands);
    }

    /**
     * Reads the peer name while the socket is open: a failure of the first operation
     * closes it before it is recorded.
     */
    private function refreshPeerName(): void
    {
        $this->peerName = null;

        if (ObservabilityInstance::getInstance()->getCollector()) {
            $this->getPeerName();
        }
    }

    /**
     * Replays registered session commands after a (re)connect.
     *
     * Replay is best-effort: a server error for a single command drops only that
     * entry and never tears down the connection (contrast with init commands,
     * whose failures raise a ConnectionException). Whatever state could not be
     * restored is surfaced later as the authoritative server error on the first
     * command that depends on it.
     *
     * @throws CommunicationException
     */
    protected function replaySessionCommands(): void
    {
        if (!$this->sessionCommands) {
            return;
        }

        $keys = array_keys($this->sessionCommands);
        $responses = $this->sendPipeline(array_values($this->sessionCommands));

        foreach ($responses as $index => $response) {
            if ($response[0] instanceof ErrorResponseInterface) {
                unset($this->sessionCommands[$keys[$index]]);
            }
        }
    }

    /**
     * Sends commands to the server as pipeline and returns responses.
     *
     * @param  CommandInterface[]     $commands
     * @return array<int, array>
     * @throws CommunicationException
     */
    protected function sendPipeline(array $commands): array
    {
        if (!$commands) {
            return [];
        }

        $serialisedCommands = '';

        foreach ($commands as $command) {
            $serialisedCommands .= $command->serializeCommand();
        }

        $this->write($serialisedCommands);
        $responses = [];

        foreach ($commands as $command) {
            $responses[] = [$this->readResponse($command), $command];
        }

        return $responses;
    }

    /**
     * Returns the address of the server the connection is, or was last, connected to.
     *
     * It is the resolved peer of the socket (for example "127.0.0.1:6379"), which may
     * differ from the host given in the connection parameters.
     *
     * @return string|null
     */
    public function getPeerName(): ?string
    {
        if ($this->peerName === null && $this->isConnected()) {
            $stream = $this->getResource();
            $this->peerName = $stream instanceof Stream ? $stream->getPeerName() : null;
        }

        return $this->peerName;
    }

    /**
     * {@inheritdoc}
     */
    public function disconnect()
    {
        if ($this->isConnected()) {
            $this->getResource()->close();

            parent::disconnect();
        }
    }

    /**
     * {@inheritDoc}
     * @throws CommunicationException
     */
    public function write(string $buffer): void
    {
        $stream = $this->getResource();

        while (($length = strlen($buffer)) > 0) {
            try {
                $written = $stream->write($buffer);
            } catch (RuntimeException $e) {
                $this->onStreamError($e, 'Error while writing bytes to the server.');
            }

            if ($length === $written) { // @phpstan-ignore-line
                return;
            }

            $buffer = substr($buffer, $written); // @phpstan-ignore-line
        }
    }

    /**
     * {@inheritdoc}
     * @throws PushNotificationException
     * @throws StreamInitException|CommunicationException
     */
    public function read()
    {
        $stream = $this->getResource();

        if ($stream->eof()) {
            $this->onStreamError(new RuntimeException('', 1), 'Stream is already at the end');
        }

        try {
            $chunk = $stream->read(-1);
        } catch (RuntimeException $e) {
            $this->onStreamError($e, 'Error while reading line from the server.');
        }

        try {
            $parsedData = $this->parserStrategy->parseData($chunk); // @phpstan-ignore-line
        } catch (UnexpectedTypeException $e) {
            $this->onProtocolError("Unknown response prefix: '{$e->getType()}'.");

            return;
        }

        if (!is_array($parsedData)) {
            return $parsedData;
        }

        switch ($parsedData['type']) {
            case Resp3Strategy::TYPE_PUSH:
                $data = [];

                for ($i = 0; $i < $parsedData['value']; ++$i) {
                    $data[$i] = $this->read();
                }

                return new PushResponse($data);
            case Resp2Strategy::TYPE_ARRAY:
                $data = [];

                for ($i = 0; $i < $parsedData['value']; ++$i) {
                    $data[$i] = $this->read();
                }

                return $data;

            case Resp2Strategy::TYPE_BULK_STRING:
                return $this->readByChunks($stream, $parsedData['value']);

            case Resp3Strategy::TYPE_VERBATIM_STRING:
                $bulkData = $this->readByChunks($stream, $parsedData['value']);

                return substr($bulkData, $parsedData['offset']);

            case Resp3Strategy::TYPE_BLOB_ERROR:
                $errorMessage = $this->readByChunks($stream, $parsedData['value']);

                return new Error($errorMessage);

            case Resp3Strategy::TYPE_MAP:
                $data = [];

                for ($i = 0; $i < $parsedData['value']; ++$i) {
                    $key = $this->read();
                    $data[$key] = $this->read();
                }

                return $data;

            case Resp3Strategy::TYPE_SET:
                $data = [];

                for ($i = 0; $i < $parsedData['value']; ++$i) {
                    $data[] = $this->read();
                }

                return $data;
        }

        return $parsedData;
    }

    /**
     * {@inheritdoc}
     */
    public function writeRequest(CommandInterface $command)
    {
        $buffer = $command->serializeCommand();
        $this->write($buffer);
    }

    /**
     * {@inheritDoc}
     */
    public function hasDataToRead(): bool
    {
        if (!$this->isConnected()) {
            return false;
        }

        $stream = $this->getResource();

        return $stream instanceof Stream ? $stream->hasDataToRead() : !$stream->eof();
    }

    /**
     * Reads the payload in chunks and consumes its trailing CRLF.
     *
     * @param  StreamInterface        $stream
     * @param  int                    $chunkSize
     * @return string
     * @throws CommunicationException
     */
    private function readByChunks(StreamInterface $stream, int $chunkSize): string
    {
        $string = '';
        $bytesLeft = $chunkSize + 2;

        do {
            try {
                $chunk = $stream->read(min($bytesLeft, 4096));
                $bytesLeft -= strlen($chunk);

                // The final CR and LF may arrive in separate reads.
                $string .= $bytesLeft < 2 ? substr($chunk, 0, $bytesLeft - 2) : $chunk;
            } catch (RuntimeException $e) {
                $this->onStreamError($e, 'Error while reading bytes from the server.');
            }
        } while ($bytesLeft > 0);

        return $string;
    }

    /**
     * Handle response from on-connect command.
     *
     * @param                         $response
     * @param  CommandInterface       $command
     * @return void
     * @throws CommunicationException
     */
    private function handleOnConnectResponse($response, CommandInterface $command): void
    {
        if ($response instanceof ErrorResponseInterface) {
            $this->handleError($response, $command);
        }

        if ($command->getId() === 'HELLO' && is_array($response)) {
            // Searching for the CLIENT ID in RESP2 connection tricky because no dictionaries.
            if (
                $this->getParameters()->protocol == 2
                && false !== $key = array_search('id', $response, true)
            ) {
                $this->clientId = $response[$key + 1];
            } elseif ($this->getParameters()->protocol == 3) {
                $this->clientId = $response['id'];
            }
        }
    }

    /**
     * Handle server errors.
     *
     * @param  ErrorResponseInterface $error
     * @param  CommandInterface       $failedCommand
     * @return void
     * @throws CommunicationException
     */
    private function handleError(ErrorResponseInterface $error, CommandInterface $failedCommand): void
    {
        if ($failedCommand->getId() === 'CLIENT') {
            // Do nothing on CLIENT SETINFO command failure
            return;
        }

        if ($failedCommand->getId() === 'HELLO') {
            if (in_array('AUTH', $failedCommand->getArguments(), true)) {
                $parameters = $this->getParameters();

                // If Redis <= 6.0
                $auth = new RawCommand('AUTH', [$parameters->password]);
                $response = $this->executeCommand($auth);

                if ($response instanceof ErrorResponseInterface) {
                    $this->onConnectionError("Failed: {$response->getMessage()}", 0, new ServerException($response->getMessage()));
                }
            }

            $setName = new RawCommand('CLIENT', ['SETNAME', 'predis']);
            $response = $this->executeCommand($setName);
            $this->handleOnConnectResponse($response, $setName);

            return;
        }

        $this->onConnectionError("Failed: {$error->getMessage()}", 0, new ServerException($error->getMessage()));
    }

    /**
     * Handles stream-related exceptions.
     *
     * @param  RuntimeException                        $e
     * @param  string|null                             $message
     * @throws RuntimeException|CommunicationException
     */
    protected function onStreamError($e, ?string $message = null)
    {
        // Code = 1 represents issues related to read/write operation, connection broken.
        if ($e->getCode() === 1) {
            $this->onConnectionError($message);
        } elseif ($e->getCode() === 2) {
            // Operation has been timed out, connection not necessarily broken.
            $this->onTimeoutError();
        }

        throw $e;
    }
}
