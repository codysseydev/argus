<?php

declare(strict_types=1);

namespace Argus\Alerting;

use Argus\Contracts\AlertSink;
use InvalidArgumentException;

/**
 * The lookup table that maps a sink's {@see AlertSink::name()} to its instance.
 *
 * This is the single extension point for alert delivery: adding a destination
 * (PagerDuty, email, a second Slack workspace) is implementing {@see AlertSink} and
 * register()-ing it here. Nothing about the available channels is hardcoded, so the
 * evaluator and the queued delivery job resolve sinks purely by the string name a
 * rule stored. The class is intentionally mutable (it holds a map that the service
 * provider populates at boot) which is why it is a plain final class rather than a
 * readonly DTO.
 */
final class AlertSinkRegistry
{
    /** @var array<string, AlertSink> */
    private array $sinks = [];

    /**
     * Add (or replace) a sink, keyed by its own {@see AlertSink::name()}. Registering
     * a name that already exists overwrites the previous binding.
     */
    public function register(AlertSink $sink): void
    {
        $this->sinks[$sink->name()] = $sink;
    }

    public function has(string $name): bool
    {
        return isset($this->sinks[$name]);
    }

    /**
     * Resolve a sink by the name a rule references. Throws when no such sink was
     * registered, because a rule pointing at an unknown channel is a configuration
     * error, not a deliverable alert.
     */
    public function get(string $name): AlertSink
    {
        return $this->sinks[$name]
            ?? throw new InvalidArgumentException("Unknown argus alert sink [{$name}]");
    }

    /**
     * Every registered sink name, in registration order.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->sinks);
    }
}
