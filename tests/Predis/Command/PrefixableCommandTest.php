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

namespace Predis\Command;

use PredisTestCase;

class PrefixableCommandTest extends PredisTestCase
{
    private $testClass;

    protected function setUp(): void
    {
        $this->testClass = new class extends PrefixableCommand {
            public function getId()
            {
                return 'test';
            }

            public function prefixKeys($prefix)
            {
                return 'test';
            }
        };
    }

    /**
     * @group disconnected
     * @return void
     */
    public function testApplyPrefixForAllArguments(): void
    {
        $arguments = ['arg1', 'arg2', 'arg3'];
        $expectedArguments = ['prefix:arg1', 'prefix:arg2', 'prefix:arg3'];
        $prefix = 'prefix:';

        $this->testClass->setArguments($arguments);
        $this->testClass->applyPrefixForAllArguments($prefix);

        $this->assertSame($expectedArguments, $this->testClass->getArguments());
    }

    /**
     * @dataProvider firstArgumentProvider
     * @group disconnected
     * @param  array $actualArguments
     * @param  array $expectedArguments
     * @return void
     */
    public function testApplyPrefixForFirstArgument(array $actualArguments, array $expectedArguments): void
    {
        $prefix = 'prefix:';

        $this->testClass->setArguments($actualArguments);
        $this->testClass->applyPrefixForFirstArgument($prefix);

        $this->assertSame($expectedArguments, $this->testClass->getArguments());
    }

    /**
     * @dataProvider interleavedArgumentsProvider
     * @group disconnected
     * @param  array $actualArguments
     * @param  array $expectedArguments
     * @return void
     */
    public function testApplyPrefixForInterleavedArgument(array $actualArguments, array $expectedArguments): void
    {
        $prefix = 'prefix:';

        $this->testClass->setArguments($actualArguments);
        $this->testClass->applyPrefixForInterleavedArgument($prefix);

        $this->assertSame($expectedArguments, $this->testClass->getArguments());
    }

    /**
     * @dataProvider skippingLastArgumentsProvider
     * @group disconnected
     * @param  array $actualArguments
     * @param  array $expectedArguments
     * @return void
     */
    public function testApplyPrefixSkippingLastArgument(array $actualArguments, array $expectedArguments): void
    {
        $prefix = 'prefix:';

        $this->testClass->setArguments($actualArguments);
        $this->testClass->applyPrefixSkippingLastArgument($prefix);

        $this->assertSame($expectedArguments, $this->testClass->getArguments());
    }

    /**
     * @dataProvider skippingFirstArgumentsProvider
     * @group disconnected
     * @param  array $actualArguments
     * @param  array $expectedArguments
     * @return void
     */
    public function testApplyPrefixSkippingFirstArgument(array $actualArguments, array $expectedArguments): void
    {
        $prefix = 'prefix:';

        $this->testClass->setArguments($actualArguments);
        $this->testClass->applyPrefixSkippingFirstArgument($prefix);

        $this->assertSame($expectedArguments, $this->testClass->getArguments());
    }

    /**
     * @dataProvider firstTwoArgumentsProvider
     * @group disconnected
     * @param  array $actualArguments
     * @param  array $expectedArguments
     * @return void
     */
    public function testApplyPrefixForFirstTwoArguments(array $actualArguments, array $expectedArguments): void
    {
        $this->testClass->setRawArguments($actualArguments);
        $this->testClass->applyPrefixForFirstTwoArguments('prefix:');

        $this->assertSame($expectedArguments, $this->testClass->getArguments());
    }

    /**
     * @dataProvider numkeysArgumentsProvider
     * @group disconnected
     * @param  array $actualArguments
     * @param  int   $numkeysOffset
     * @param  array $expectedArguments
     * @return void
     */
    public function testApplyPrefixForNumkeysArguments(
        array $actualArguments,
        int $numkeysOffset,
        array $expectedArguments
    ): void {
        $this->testClass->setRawArguments($actualArguments);
        $this->testClass->applyPrefixForNumkeysArguments('prefix:', $numkeysOffset);

        $this->assertSame($expectedArguments, $this->testClass->getArguments());
    }

    public function firstArgumentProvider(): array
    {
        return [
            'with empty arguments' => [
                [],
                [],
            ],
            'with non-empty arguments' => [
                ['arg1', 'arg2', 'arg3'],
                ['prefix:arg1', 'arg2', 'arg3'],
            ],
        ];
    }

    public function firstTwoArgumentsProvider(): array
    {
        return [
            'with empty arguments' => [
                [],
                [],
            ],
            'with one argument' => [
                ['arg1'],
                ['prefix:arg1'],
            ],
            'with trailing arguments' => [
                ['arg1', 'arg2', 'arg3'],
                ['prefix:arg1', 'prefix:arg2', 'arg3'],
            ],
            'with gaps in indexes' => [
                [0 => 'arg1', 1 => 'arg2', 3 => 'arg3'],
                ['prefix:arg1', 'prefix:arg2', 'arg3'],
            ],
        ];
    }

    public function numkeysArgumentsProvider(): array
    {
        return [
            'with empty arguments' => [
                [],
                0,
                [],
            ],
            'with numkeys first' => [
                [2, 'key1', 'key2', 'LIMIT', 10],
                0,
                [2, 'prefix:key1', 'prefix:key2', 'LIMIT', 10],
            ],
            'with numkeys after another argument' => [
                ['script', 1, 'key1', 'arg1'],
                1,
                ['script', 1, 'prefix:key1', 'arg1'],
            ],
            'with numkeys exceeding arguments' => [
                [3, 'key1', 'key2'],
                0,
                [3, 'prefix:key1', 'prefix:key2'],
            ],
            'with gaps in indexes' => [
                [0 => 2, 1 => 'key1', 2 => 'key2', 4 => 'APPROX'],
                0,
                [2, 'prefix:key1', 'prefix:key2', 'APPROX'],
            ],
        ];
    }

    public function interleavedArgumentsProvider(): array
    {
        return [
            'with empty arguments' => [
                [],
                [],
            ],
            'with non-empty arguments' => [
                ['arg1', 'arg2', 'arg3', 'arg4'],
                ['prefix:arg1', 'arg2', 'prefix:arg3', 'arg4'],
            ],
        ];
    }

    public function skippingLastArgumentsProvider(): array
    {
        return [
            'with empty arguments' => [
                [],
                [],
            ],
            'with non-empty arguments' => [
                ['arg1', 'arg2', 'arg3', 'arg4'],
                ['prefix:arg1', 'prefix:arg2', 'prefix:arg3', 'arg4'],
            ],
        ];
    }

    public function skippingFirstArgumentsProvider(): array
    {
        return [
            'with empty arguments' => [
                [],
                [],
            ],
            'with non-empty arguments' => [
                ['arg1', 'arg2', 'arg3', 'arg4'],
                ['arg1', 'prefix:arg2', 'prefix:arg3', 'prefix:arg4'],
            ],
        ];
    }
}
