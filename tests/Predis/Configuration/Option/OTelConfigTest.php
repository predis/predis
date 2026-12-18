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

namespace Predis\Configuration\Option;

use InvalidArgumentException;
use Predis\Configuration\Options;
use Predis\Configuration\OptionsInterface;
use Predis\Observability\MetricsConfig;
use Predis\Observability\OTelConfig as ObservabilityConfig;
use PredisTestCase;

class OTelConfigTest extends PredisTestCase
{
    /**
     * @group disconnected
     */
    public function testDefaultOptionValue(): void
    {
        $option = new OTelConfig();

        /** @var OptionsInterface */
        $options = $this->getMockBuilder('Predis\Configuration\OptionsInterface')->getMock();

        $this->assertNull($option->getDefault($options));
    }

    /**
     * @group disconnected
     */
    public function testAcceptsConfigurationInstance(): void
    {
        $option = new OTelConfig();

        /** @var OptionsInterface */
        $options = $this->getMockBuilder('Predis\Configuration\OptionsInterface')->getMock();

        $config = new ObservabilityConfig(new MetricsConfig(['custom_attributes' => ['tenant' => 'a']]));

        $this->assertSame($config, $option->filter($options, $config));
        $this->assertNull($option->filter($options, null));
    }

    /**
     * @group disconnected
     */
    public function testThrowsExceptionOnInvalidValue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid value for the otel_config option');

        $option = new OTelConfig();

        /** @var OptionsInterface */
        $options = $this->getMockBuilder('Predis\Configuration\OptionsInterface')->getMock();

        $option->filter($options, ['custom_attributes' => ['tenant' => 'a']]);
    }

    /**
     * @group disconnected
     */
    public function testIsExposedByOptionsContainer(): void
    {
        $config = new ObservabilityConfig();

        $this->assertNull((new Options())->otel_config);
        $this->assertSame($config, (new Options(['otel_config' => $config]))->otel_config);
    }
}
