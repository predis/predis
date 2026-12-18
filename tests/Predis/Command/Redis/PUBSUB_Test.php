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

namespace Predis\Command\Redis;

use Predis\Command\PrefixableCommand;

/**
 * @group commands
 * @group realm-pubsub
 */
class PUBSUB_Test extends PredisCommandTestCase
{
    /**
     * {@inheritdoc}
     */
    protected function getExpectedCommand(): string
    {
        return 'Predis\Command\Redis\PUBSUB';
    }

    /**
     * {@inheritdoc}
     */
    protected function getExpectedId(): string
    {
        return 'PUBSUB';
    }

    /**
     * @group disconnected
     */
    public function testFilterArguments(): void
    {
        $arguments = ['channels', 'predis:*'];
        $expected = ['channels', 'predis:*'];

        $command = $this->getCommand();
        $command->setArguments($arguments);

        $this->assertSame($expected, $command->getArguments());
    }

    /**
     * @group disconnected
     */
    public function testParseResponse(): void
    {
        $response = ['predis:incoming', 'predis:outgoing'];
        $expected = ['predis:incoming', 'predis:outgoing'];

        $command = $this->getCommandWithArguments('channels', 'predis:*');

        $this->assertSame($expected, $command->parseResponse($response));
    }

    /**
     * @group disconnected
     */
    public function testPubsubNumsub(): void
    {
        $response = ['predis:incoming', '10', 'predis:outgoing', '8'];
        $expected = ['predis:incoming' => '10', 'predis:outgoing' => '8'];

        $command = $this->getCommandWithArguments('numsub', 'predis:incoming', 'predis:outgoing');

        $this->assertSame($expected, $command->parseResponse($response));
    }

    /**
     * @group disconnected
     */
    public function testPubsubNumpat(): void
    {
        $response = 6;
        $expected = 6;

        $command = $this->getCommandWithArguments('numpat');

        $this->assertSame($expected, $command->parseResponse($response));
    }

    /**
     * @group disconnected
     * @dataProvider prefixKeysProvider
     */
    public function testPrefixKeys(array $actualArguments, array $expectedArguments): void
    {
        /** @var PrefixableCommand $command */
        $command = $this->getCommand();
        $prefix = 'prefix:';

        $command->setArguments($actualArguments);
        $command->prefixKeys($prefix);

        $this->assertSame($expectedArguments, $command->getArguments());
    }

    public function prefixKeysProvider(): array
    {
        return [
            'CHANNELS without pattern' => [
                ['CHANNELS'],
                ['CHANNELS'],
            ],
            'CHANNELS with pattern' => [
                ['CHANNELS', 'news:*'],
                ['CHANNELS', 'prefix:news:*'],
            ],
            'lowercase channels with pattern' => [
                ['channels', 'news:*'],
                ['channels', 'prefix:news:*'],
            ],
            'SHARDCHANNELS without pattern' => [
                ['SHARDCHANNELS'],
                ['SHARDCHANNELS'],
            ],
            'SHARDCHANNELS with pattern' => [
                ['SHARDCHANNELS', 'news:*'],
                ['SHARDCHANNELS', 'prefix:news:*'],
            ],
            'NUMSUB without channels' => [
                ['NUMSUB'],
                ['NUMSUB'],
            ],
            'NUMSUB with channels' => [
                ['NUMSUB', 'ch1', 'ch2'],
                ['NUMSUB', 'prefix:ch1', 'prefix:ch2'],
            ],
            'SHARDNUMSUB without channels' => [
                ['SHARDNUMSUB'],
                ['SHARDNUMSUB'],
            ],
            'SHARDNUMSUB with channels' => [
                ['SHARDNUMSUB', 'ch1', 'ch2'],
                ['SHARDNUMSUB', 'prefix:ch1', 'prefix:ch2'],
            ],
            'NUMPAT' => [
                ['NUMPAT'],
                ['NUMPAT'],
            ],
            'HELP' => [
                ['HELP'],
                ['HELP'],
            ],
        ];
    }
}
