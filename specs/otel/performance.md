# OpenTelemetry metrics and performance

This spec describes what the OpenTelemetry metrics of Predis cost, where the cost comes from, how it
differs between the ways PHP runs, and what reduces it. The numbers come from a benchmark of the
release without metrics (`v3.8.0`) against the code with metrics, described under
[How it was measured](#how-it-was-measured).

For how the runtime affects the correctness of the metrics, see
[OpenTelemetry metrics and the PHP runtime](php-runtime.md). The integration itself is described in
[OpenTelemetry integration](design.md).

## Summary

- **Metrics that are not enabled cost nothing.** A client on which `init()` was never called performs
  the same as `v3.8.0`, within ±0.7% in every test.
- **Under PHP-FPM the cost is fixed per request: about 1 ms.** It is 0.8 to 1.0 ms with the default
  groups and 1.1 to 1.4 ms with the `command` group, whatever else the request does. What it means for
  throughput depends on how long a request takes: 3 to 6% for a 20 ms request, which stands for an
  application behind a framework. A request that only runs 28 Redis commands in 1.4 ms loses 32 to
  49%, but such requests are rare in practice.
- **In long-running processes the cost is per command.** The default groups cost about 4% and the
  `command` group about 17% of the throughput of a process that does nothing but Redis commands.
- **Most of the PHP-FPM cost is the export.** Sending the metrics at the end of each request is 67 to
  73% of the added time. Predis's own code is 17 to 18%.

## Where the cost comes from

Enabled metrics add three kinds of work:

| Work | When | Who does it |
| --- | --- | --- |
| Recording a measurement | Every command, pipeline, transaction and connection | Predis builds the attributes and times the call, the SDK stores the value |
| Building the SDK and calling `init()` | Once per PHP lifetime: every request under PHP-FPM, once in a long-running process | The application and Predis |
| Exporting | Every flush: every request under PHP-FPM, on a timer in a long-running process | The SDK and its exporter |

The OpenTelemetry PHP SDK exports synchronously. It has no background thread and no periodic reader,
so the process that recorded the metrics is busy until the collector has answered.

## How the runtime changes the cost

| | Per-request (PHP-FPM, mod_php, FrankenPHP classic mode) | Long-running (queue workers, Octane, Swoole, RoadRunner, FrankenPHP worker mode, daemons) |
| --- | --- | --- |
| SDK built and `init()` called | Every request | Once |
| Export | Every request | On a timer, for example every 5 seconds |
| Cost that grows with the number of commands | Recording | Recording |
| Cost that does not | SDK build, `init()`, export | None worth counting |
| Result | A fixed cost per request, about 1 ms | A cost per command, 1.5 to 10 µs |

Under PHP-FPM everything PHP built is destroyed when the request ends, so the metrics of a request
have to leave the process before it ends. A worker cannot keep them and send them with those of the
next request.

## What a framework adds to a request

A PHP-FPM request rarely consists of Redis commands alone. An application is built on a framework,
which boots its container, router and middleware in every request before any application code runs.
The table shows a published benchmark of a route that only returns "Hello World!", with production
settings and OPcache enabled:

| Framework | Requests per second | Time per request, compared with plain PHP |
| --- | --- | --- |
| Plain PHP | 39,414 | 1× |
| Slim 4.15 | 14,633 | 2.7× |
| Yii 2.0 | 12,255 | 3.2× |
| Symfony 7.4 | 7,289 | 5.4× |
| Lumen 10 | 6,204 | 6.4× |
| CakePHP 5.4 | 5,934 | 6.6× |
| CodeIgniter 4.7 | 3,087 | 12.8× |
| Laravel 13, API route | 1,012 | 39× |

Source: [PHP-Frameworks-Bench](https://github.com/myaaghubi/PHP-Frameworks-Bench), results of
2026-07-02 with PHP 8.5, Apache and OPcache. The last column is calculated from the first. The source
also lists the full Laravel 13 application at 92 requests per second, with a quarter of the requests
timing out, so that row is left out.

This is the floor of each framework: a route with no database query, no session, no template and no
call to another service. A request of a real application does those too, and they usually take longer
than the framework itself. The benchmark below therefore measures two requests:

- **A request of 20 ms**, which stands for an application behind a framework. This is the case to
  expect in production.
- **A request of 1.4 ms** that only runs Redis commands. No framework is involved, so it is rare in
  practice. It is the worst case and shows the cost undiluted.

## Benchmark results

Every figure compares the code with metrics against `v3.8.0`, which runs the same workload with no
metrics code at all. One iteration of the workload is 28 commands: key/value and hash commands, a
pipeline, a transaction, a command that fails, a publish, and stream writes and reads.

Scenarios:

| Scenario | Metric groups |
| --- | --- |
| `otel-off` | None, `init()` is never called |
| `default` | `connection-basic`, `resiliency` |
| `command` | The default groups and `command` |
| `pubsub` | The previous and `pubsub` |
| `streaming` | The previous and `streaming` |

Runtimes:

| Runtime | Description |
| --- | --- |
| PHP-FPM, short-lived | One Redis connection per request. The SDK is built and flushed in every request |
| PHP-FPM, persistent | Connections opened with `persistent => true` and reused by the requests of a worker. The SDK is built and flushed in every request |
| Long-running | Processes that connect and build the SDK once, loop over the workload, and flush every 5 seconds |

### Requests of 20 ms: an application behind a framework

The PHP-FPM tests with 20 ms of CPU work added to every request after the Redis commands, standing
for the framework and the rest of the application. A request takes 22 to 23 ms without metrics.

Change in throughput with metrics:

| Scenario | FPM short-lived, standalone | FPM short-lived, cluster | FPM persistent, standalone | FPM persistent, cluster |
| --- | --- | --- | --- | --- |
| `otel-off` | 0.0% | 0.0% | 0.0% | 0.0% |
| `default` | −3.3% | −3.7% | −4.1% | −4.3% |
| `command` | −4.9% | −4.3% | −5.7% | −5.2% |
| `pubsub` | −5.6% | −4.7% | −6.1% | −5.2% |
| `streaming` | −5.5% | −5.0% | −6.1% | −5.8% |

Worker time added to one request, measured to about ±0.08 ms:

| Scenario | FPM short-lived, standalone | FPM short-lived, cluster | FPM persistent, standalone | FPM persistent, cluster |
| --- | --- | --- | --- | --- |
| `default` | 0.78 ms | 0.89 ms | 0.96 ms | 1.03 ms |
| `command` | 1.19 ms | 1.07 ms | 1.36 ms | 1.24 ms |
| `pubsub` | 1.35 ms | 1.15 ms | 1.44 ms | 1.24 ms |
| `streaming` | 1.34 ms | 1.23 ms | 1.44 ms | 1.39 ms |

### Requests of 1.4 ms: Redis commands only

One request, or one loop of a long-running process, is one iteration of the workload and nothing
else: about 1.4 ms of worker time under PHP-FPM and 1.0 ms in a long-running process. This is the
worst case, because nothing dilutes the cost. Long-running processes were measured only this way.

Throughput of `v3.8.0`, in commands per second with 4 workers:

| | FPM short-lived | FPM persistent | Long-running |
| --- | --- | --- | --- |
| Standalone | 78,800 | 84,000 | 108,000 |
| Cluster | 65,200 | 71,400 | 99,400 |

Change in throughput with metrics:

| Scenario | FPM short-lived, standalone | FPM short-lived, cluster | FPM persistent, standalone | FPM persistent, cluster | Long-running, standalone | Long-running, cluster |
| --- | --- | --- | --- | --- | --- | --- |
| `otel-off` | 0.0% | −0.3% | +0.7% | −0.5% | +0.3% | −0.4% |
| `default` | −34.8% | −31.6% | −38.4% | −36.0% | −3.9% | −4.4% |
| `command` | −45.8% | −41.3% | −48.3% | −45.0% | −17.1% | −16.0% |
| `pubsub` | −46.8% | −42.2% | −48.5% | −45.0% | −18.7% | −15.2% |
| `streaming` | −48.1% | −42.9% | −48.7% | −45.6% | −18.8% | −16.7% |

Worker time added to one iteration:

| Scenario | FPM short-lived, standalone | FPM short-lived, cluster | FPM persistent, standalone | FPM persistent, cluster | Long-running, standalone | Long-running, cluster |
| --- | --- | --- | --- | --- | --- | --- |
| `default` | 0.76 ms | 0.81 ms | 0.83 ms | 0.88 ms | 0.04 ms | 0.05 ms |
| `command` | 1.21 ms | 1.22 ms | 1.24 ms | 1.29 ms | 0.22 ms | 0.22 ms |
| `pubsub` | 1.25 ms | 1.25 ms | 1.25 ms | 1.30 ms | 0.23 ms | 0.20 ms |
| `streaming` | 1.31 ms | 1.29 ms | 1.27 ms | 1.33 ms | 0.24 ms | 0.23 ms |

Under PHP-FPM the time added is the same as for the 20 ms requests. Only its share of the request
changed.

### What the results show

- A client without `init()` is as fast as `v3.8.0`.
- The `command` group is the expensive one. `pubsub` and `streaming` add at most 0.2 ms on top of it.
- Standalone and cluster pay the same.
- Persistent connections make PHP-FPM faster (84,000 against 78,800 commands per second) but do not
  make metrics cheaper. The SDK is still built and flushed in every request.
- Long-running processes are the fastest and pay the least for metrics.

## Breakdown of the cost

Measured by timing each phase of a request in a single PHP-FPM worker, with a standalone Redis and
short-lived connections. The request takes 866 µs without metrics.

| Phase | `default` | Share | `command` | Share |
| --- | --- | --- | --- | --- |
| Export at the end of the request | 396 µs | 73% | 617 µs | 67% |
| Recording during the 28 commands | 45 µs | 8% | 192 µs | 21% |
| Building the SDK | 46 µs | 8% | 46 µs | 5% |
| `init()` of Predis | 37 µs | 7% | 44 µs | 5% |
| Slower connect | 17 µs | 3% | 21 µs | 2% |
| Total | 543 µs | | 923 µs | |

The totals are lower than in the benchmark, where 4 workers compete for the machine.

### Inside the export

The export was timed as a whole. The split is an estimate that combines it with a separate
measurement of the transport.

| Step | `default` | `command` |
| --- | --- | --- |
| Collecting the data points from the SDK | 16 µs | 26 µs |
| Converting them to OTLP and serializing | about 200 µs | about 410 µs |
| HTTP request to a collector on the same host, on a new connection | about 180 µs | about 180 µs |

Serialization grows with the number of data points, not with the number of commands. The `command`
group creates one histogram series per command name and node, each with about nine attributes, so it
costs more to export than to record.

### By owner

| Owner | `default` | `command` |
| --- | --- | --- |
| OpenTelemetry SDK and exporter: export, SDK build, storing values | about 82% | about 83% |
| Predis: `init()`, the code around each command, connect | about 18% | about 17% |

### Per command

Measured in a loop, against a `GET` that takes 21.5 µs without metrics:

| Groups | Added to one command | Of which Predis |
| --- | --- | --- |
| `default` | 1.3 to 1.7 µs | All of it |
| `command` | about 10 µs | About half, the rest is the SDK recording the histogram value |

In a long-running process this is the whole cost. The export every few seconds is not measurable.

## Estimating the cost for an application

**PHP-FPM.** Take 0.9 ms per request for the default groups and 1.25 ms with `command`, and divide by
the duration of a request. Only the 20 ms row was measured, the others are calculated:

| Request duration | `default` | With `command` |
| --- | --- | --- |
| 5 ms | 15% | 20% |
| 10 ms | 8% | 11% |
| 20 ms | 3 to 4% | 4 to 6% |
| 50 ms | 1.8% | 2.4% |
| 100 ms | 0.9% | 1.2% |
| 200 ms | 0.4% | 0.6% |

The figure is the loss of throughput of a worker. It is also the latency added to each request, unless
the export runs after the response is sent (see below).

**Long-running processes.** Multiply the number of Redis commands by 1.5 µs for the default groups
or 10 µs with `command`. A job that runs 100 commands pays 0.15 ms or 1 ms.

## Reducing the cost

### Install the `protobuf` extension

Without it the metrics are serialized by PHP code. For the 20 data points of one request of the
benchmark this takes about 13 ms instead of 0.2 ms, which is more than everything else together.

```shell
pecl install protobuf
```

### Enable only the groups that are used

- The default groups (`connection-basic`, `resiliency`) are the cheapest.
- The `command` group adds about 0.4 ms per request under PHP-FPM and about 8 µs per command in a
  long-running process. Enable it where per-command durations are needed.
- Fewer series make the export cheaper. `include_commands` and `exclude_commands` limit the commands
  tracked by the `command` group, and `hide_pubsub_channel_names` and `hide_stream_names` remove the
  attributes that create a series per channel or stream. The effect of these options was not measured.

### Under PHP-FPM, export after the response is sent

`fastcgi_finish_request()` sends the response to the user and lets the script continue. Flushing after
it removes the export from the latency the user sees:

```php
register_shutdown_function(static function () {
    session_write_close();
    fastcgi_finish_request();
    Predis\Observability\ObservabilityInstance::getInstance()->forceFlush();
});
```

The worker is still busy until the export ends, so the throughput of the pool does not change. This
does not make the export asynchronous.

### Run long-lived workers

Under Octane, Swoole, RoadRunner or FrankenPHP worker mode the application is booted once per worker:

- Build the SDK and call `init()` when the worker boots, not in every request.
- Flush on a timer with `ObservabilityInstance::getInstance()->forceFlush()`, not in every request.

The cost then follows the long-running figures. These runtimes were not benchmarked themselves.

### Keep the collector close

Every PHP-FPM request opens a connection to the collector and waits for its answer. The benchmark used
a collector on the same host, which took about 180 µs. A collector reached over the network, or over
TLS, adds its round trip and handshake to every request. Run the collector on the same host or as a
sidecar and let it forward the metrics. This was not measured.

### What does not help

- **Persistent Redis connections.** They make requests faster but leave the cost of metrics unchanged.
- **Exporting to a file or a stream instead of HTTP.** The conversion and serialization are the same,
  and writing was not faster than the HTTP request to a local collector.
- **Collecting several requests into one export under PHP-FPM.** PHP state does not survive the request.

## How it was measured

- Two versions were compared: `v3.8.0`, the last release without metrics, and the code with the
  `connection-basic`, `resiliency`, `command`, `pubsub` and `streaming` groups.
- PHP 8.4.7 with OPcache and without JIT, Redis 7.4.5 as a standalone server and as a three-node
  cluster, OpenTelemetry SDK 1.18.0, OTLP exporter 1.6.0 over HTTP with protobuf, the `protobuf`
  extension 5.36.2, and OpenTelemetry Collector 0.166.0 on the same host, discarding what it receives.
- PHP-FPM ran 4 workers driven over FastCGI by 4 concurrent clients, with no web server in between.
  The long-running test ran 4 processes.
- Each test ran 5 rounds per version, interleaved, with 3 seconds of warm-up and 7 seconds measured.
  Differences were tested with a Mann-Whitney U test. Every difference reported for the scenarios with
  metrics has p = 0.008, the smallest value 5 rounds allow, with three exceptions: `default` in the two
  long-running tests (p = 0.03 and 0.10) and `command` in the 20 ms test with short-lived standalone
  connections (p = 0.11).
- Every run checked that the scenario exported exactly the metrics of its groups, that the collector
  received them, and that Redis saw the connections the runtime promises.
