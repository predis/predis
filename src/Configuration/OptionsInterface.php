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

namespace Predis\Configuration;

use Predis\Command\Processor\ProcessorInterface;
use Predis\Connection\FactoryInterface;
use Predis\Connection\ParametersInterface;
use Predis\Himport\HimportOptions;
use Predis\Observability\OTelConfig;

/**
 * @property callable                  $aggregate       Custom aggregate connection initializer
 * @property callable                  $cluster         Aggregate connection initializer for clustering
 * @property FactoryInterface          $connections     Connection factory for creating new connections
 * @property bool                      $exceptions      Toggles exceptions in client for -ERR responses
 * @property ProcessorInterface        $prefix          Key prefixing strategy using the supplied string as prefix
 * @property FactoryInterface          $commands        Command factory for creating Redis commands
 * @property array|ParametersInterface $parameters      Parameters associated with connection.
 * @property callable                  $replication     Aggregate connection initializer for replication
 * @property int                       $readTimeout     Timeout in milliseconds between read operations on reading from multiple connections.
 * @property string|string[]           $upstream_driver Upstream driver info for CLIENT SETINFO.
 * @property HimportOptions            $himport         HIMPORT fieldset registry and auto-recovery configuration.
 * @property OTelConfig|null           $otel_config     OpenTelemetry configuration of the client, only its custom attributes are used.
 */
interface OptionsInterface
{
    /**
     * Returns the default value for the given option.
     *
     * @param string $option Name of the option
     *
     * @return mixed|null
     */
    public function getDefault($option);

    /**
     * Checks if the given option has been set by the user upon initialization.
     *
     * @param string $option Name of the option
     *
     * @return bool
     */
    public function defined($option);

    /**
     * Checks if the given option has been set and does not evaluate to NULL.
     *
     * @param string $option Name of the option
     *
     * @return bool
     */
    public function __isset($option);

    /**
     * Returns the value of the given option.
     *
     * @param string $option Name of the option
     *
     * @return mixed|null
     */
    public function __get($option);

    /**
     * Set the value of the given option.
     *
     * @param string $option Name of the option
     * @param mixed  $value  option value
     *
     * @return void
     */
    public function __set($option, $value);
}
