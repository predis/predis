# OpenTelemetry metrics and the PHP runtime

This spec describes how the way PHP runs affects the metrics Predis records, how the export pipeline
must be set up so that the numbers are correct, and which metrics are meaningful only in long-running
processes. It applies to every metric group of `src/Observability/`.

## The two ways PHP runs

| | Per-request (PHP-FPM, mod_php, FrankenPHP classic mode) | Long-running (queue workers, Horizon, Octane, Swoole, RoadRunner, FrankenPHP worker mode, daemons, CLI consumers) |
| --- | --- | --- |
| Lifetime of PHP state | One request. Everything built in PHP is destroyed when the request ends, even though the worker process itself stays alive and serves the next request. | The whole process: minutes to days. |
| Meter provider | A new one for every request. | One for the life of the process. |
| Counters | Start from zero in every request. | Keep growing. |
| Redis connections | Opened and closed within the request (or reused from the previous request when the `persistent` parameter is set, which PHP code cannot observe). | Stay open across many units of work. |
| Concurrency | One request at a time per worker, many workers in parallel. | One process, or several, each long-lived. |

The consequence that drives everything below: under the per-request model **no PHP code can keep a
running total**. A request only knows what happened during that request.

## How the OpenTelemetry PHP SDK exports

- There is no background exporter and no periodic reader. Metrics leave the process only when the
  meter provider is flushed (`forceFlush()`) or shut down.
- Per-request: the flush normally happens once, when the request ends.
- Long-running: nothing is exported until the application flushes, so it has to flush on a timer or
  after each unit of work. `ObservabilityInstance::getInstance()->forceFlush()` forwards to the provider.
- Predis never creates, configures or shuts down a provider. Temporality, resource attributes and the
  moment of the flush belong to the application.

## Temporality

A metric can be reported in two ways:

- **Cumulative**: "the total since I started". The sender keeps the running total.
- **Delta**: "what happened since my last report". The receiver adds the reports up.

Per-request PHP cannot keep a running total, so it can only report deltas truthfully. The table shows
what a backend that stores totals (Prometheus) ends up with after one worker served three requests, each
running one command:

| Sent by PHP | Stored for the worker | Result |
| --- | --- | --- |
| Cumulative: 1, 1, 1 | 1 | Wrong. The value never grows, so `rate()` is zero. |
| Delta: +1, +1, +1, summed by a collector | 3 | Correct. |

### What the SDK sends by default

The OTLP exporter takes an optional temporality preference:

| Preference | Counters and histograms | Up/down counters |
| --- | --- | --- |
| not set | delta | delta |
| `delta` | delta | cumulative |
| `cumulative` | cumulative | cumulative |

The preference is set with `OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE` or by passing a
`TemporalityPreference` to the exporter. It must be set explicitly: with no preference, up/down counters
are sent as deltas, and a request that reports `+1` for a connection it never reports closing makes the
total grow forever.

## Setup for per-request PHP

Three things are required. Leaving out any of them gives wrong numbers.

### 1. Delta temporality

```php
use OpenTelemetry\Contrib\Otlp\MetricExporter;
use OpenTelemetry\SDK\Metrics\TemporalityPreference;

$exporter = new MetricExporter($transport, TemporalityPreference::delta());
```

or `OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE=delta`.

### 2. One `service.instance.id` per worker process

```php
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Resource\ResourceInfo;

$resource = ResourceInfo::create(Attributes::create([
    'service.name' => 'my-app',
    'service.instance.id' => gethostname() . '-' . getmypid(),
]));
```

A worker keeps its process id across requests and serves one request at a time, so its reports reach
the collector in order.

| Identifier | Effect |
| --- | --- |
| One per worker process | Correct. |
| One per host or pod, shared by all workers | Reports of concurrent requests arrive interleaved and part of them is dropped. |
| Random per request (the SDK default when none is set) | Every request creates new series; their number grows without bound. |

### 3. A collector that turns deltas into totals

```yaml
receivers:
  otlp:
    protocols:
      http:
        endpoint: 0.0.0.0:4318

processors:
  deltatocumulative:

exporters:
  prometheus:
    endpoint: 0.0.0.0:8889

service:
  pipelines:
    metrics:
      receivers: [otlp]
      processors: [deltatocumulative]
      exporters: [prometheus]
```

Constraints of the processor:

- It keeps the running totals in memory, so **all reports of a worker must reach the same collector
  instance**. Use a collector on the same host (agent, sidecar, DaemonSet with node-local routing), or
  route by `service.instance.id`. Several replicas behind a load balancer each build their own totals.
- A report older than the last one received for the same series is dropped.
- A series that receives nothing for a while (`max_stale`, five minutes by default) restarts from zero.
  Backends treat that as an ordinary counter reset.
- Collector 0.163 accepts `deltatocumulative` as a deprecated alias of `delta_to_cumulative`.

A backend that accepts delta values directly needs no collector-side conversion.

## Setup for long-running PHP

- Give each process its own `service.instance.id`, as above.
- Flush periodically, or after each job or request. Nothing is exported otherwise.
- Either temporality works, because the process keeps its own totals. Use cumulative with backends that
  store totals when no converting collector is in the path; the delta setup above works as well.
- Stop processes gracefully so that the last flush runs.

## Which metrics are meaningful where

Metrics fall into two kinds:

- **Event metrics** record that something happened (counters and histograms). Each request reports its
  own events and the collector adds them up, so they are correct under both models.
- **State metrics** report how things are right now (up/down counters and gauges). They need a process
  that lives long enough to keep reporting, so they are correct only in long-running processes.

A third case is an event metric whose events carry information only for long-lived resources.

| Metric | Group | Kind | Per-request | Long-running |
| --- | --- | --- | --- | --- |
| `db.client.operation.duration` | `command` | event | meaningful | meaningful |
| `redis.client.errors` | `resiliency` | event | meaningful | meaningful |
| `db.client.connection.create_time` | `connection-basic` | event | meaningful | meaningful |
| `db.client.connection.count` | `connection-persistent` | state | not meaningful: reports the connections of the last request of each worker | meaningful |
| `redis.client.connection.closed` | `connection-persistent` | event | not meaningful: a connection closing at the end of a request is the expected outcome, and closes caused by errors are already counted by `redis.client.errors` | meaningful: a long-lived connection that closes is worth observing |
| `redis.client.pubsub.messages`, published | `pubsub` | event | meaningful | meaningful |
| `redis.client.pubsub.messages`, received | `pubsub` | event | never recorded: a subscriber is a long-running process by nature | meaningful |
| `redis.client.stream.lag` | `streaming` | event | meaningful wherever stream entries are read | meaningful |

### Rule

> A metric that is meaningful only in long-running processes must not be part of a metric group that is
> enabled by default.

The default groups are `connection-basic` and `resiliency`, and most PHP applications run per-request.
A metric they would get without asking must be correct for them.

- `db.client.connection.count` and `redis.client.connection.closed` are the two metrics of this kind.
  They belong together in one group that is disabled by default and documented as intended for
  long-running processes.
- `pubsub` and `streaming` need no separation. They are disabled by default, their metrics are correct
  wherever they are recorded, and the side that only exists in long-running processes (receiving) simply
  records nothing elsewhere.
- Metrics that describe a connection pool or a request queue (`db.client.connection.pending_requests`,
  `db.client.connection.wait_time`) cannot be recorded at all: Predis is synchronous and has no pool.

**Decision.** The two metrics form the `connection-persistent` group, disabled by default;
`connection-basic` keeps `db.client.connection.create_time` only. The group is about connections that
outlive a request, which covers both long-running processes and sockets opened with the `persistent`
parameter under PHP-FPM:

- A persistent socket is reused between the requests of one worker and is never shared between workers.
  The connection leaves the count when its client is destroyed, although the socket stays open, and enters
  it again when the next client picks the socket up. No close is recorded for it.
- A socket closed while no PHP code runs is never recorded: persistent sockets of a worker that is
  recycled or stopped, and every socket of a process that is killed.
- In a long-running process a graceful stop is recorded, provided the application disconnects its clients
  before the last flush. PHP runs shutdown functions before it destroys objects, so a flush registered at
  shutdown otherwise goes out before the connections are closed.

## Evidence

Measured against OpenTelemetry Collector contrib 0.163.1 with the Prometheus exporter and Redis 8.
Each simulated request was a separate PHP CLI process with its own meter provider that ran one
successful `SET` and one failing `LPUSH` over one connection, then flushed while still connected.

| Scenario | Counters and histograms | `db.client.connection.count` |
| --- | --- | --- |
| Cumulative, no converter, 3 requests per worker | 1 per worker | 1 per worker |
| Delta, no converter, 3 requests per worker | 1 per worker | 1 per worker |
| Cumulative, converter, 5 requests per worker | 1 per worker | 1 per worker |
| Delta, converter, 5 requests per worker, one at a time | 5 per worker | 1 per worker |
| No preference, converter, 5 requests per worker | 5 per worker | 5 per worker and growing |
| Delta, converter, 200 requests, 16 at a time, one shared identifier | 124, 146 and 146 of 200 in three rounds | 1 |
| Delta, converter, 16 workers in parallel with their own identifier, 13 requests each | 208 of 208 in two rounds | 1 per worker |

Without the converter, the Prometheus exporter of the collector also drops up/down counters sent as
deltas.

### Not verified

- A real PHP-FPM pool. Requests were simulated with separate CLI processes, which reproduces the
  per-request lifetime of the meter provider but not FPM itself.
- Several collector replicas, the `max_stale` restart and reports arriving out of order over the
  network. These constraints come from the documentation of the processor and of
  `keepsuit/laravel-opentelemetry`.
- Backends that ingest delta values directly.

## References

- [open-telemetry/opentelemetry-php#970](https://github.com/open-telemetry/opentelemetry-php/issues/970):
  counters overwritten under PHP-FPM, closed as expected behaviour of a shared-nothing runtime.
- [keepsuit/laravel-opentelemetry#105](https://github.com/keepsuit/laravel-opentelemetry/issues/105) and
  the "Metrics in per-request runtimes" section of its README: delta temporality with `deltatocumulative`.
- [nWidart/metrics-store](https://github.com/nWidart/metrics-store): totals kept in Redis instead of a
  collector.
- [OpenTelemetry PHP instrumentation docs](https://opentelemetry.io/docs/languages/php/instrumentation/):
  metrics are exported on `forceFlush()` or `shutdown()`.
