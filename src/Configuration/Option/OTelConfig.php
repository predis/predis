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
use Predis\Configuration\OptionInterface;
use Predis\Configuration\OptionsInterface;
use Predis\Observability\OTelConfig as ObservabilityConfig;

/**
 * Configures OpenTelemetry for a single client.
 *
 * Accepts a Predis\Observability\OTelConfig instance. Only the custom attributes of its
 * metrics configuration are used: they are added to the metrics recorded for the client,
 * after the ones of the configuration given to ObservabilityInstance::init(). Every other
 * setting comes from that configuration.
 */
class OTelConfig implements OptionInterface
{
    /**
     * {@inheritdoc}
     */
    public function filter(OptionsInterface $options, $value)
    {
        if ($value === null || $value instanceof ObservabilityConfig) {
            return $value;
        }

        throw new InvalidArgumentException(
            'Invalid value for the otel_config option: expected a Predis\Observability\OTelConfig instance.'
        );
    }

    /**
     * {@inheritdoc}
     */
    public function getDefault(OptionsInterface $options)
    {
        return null;
    }
}
