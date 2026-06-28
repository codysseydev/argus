# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.1.0] - 2026-06-28

### Added

- Queue job lifecycle recording: captures every transition (queued, processing,
  processed, failed, released) via queue event listeners without slowing job processing.
- Redis list buffer: listeners do an O(1) `LPUSH` and return immediately; a dedicated
  `argus:ship` daemon drains the buffer in batches and writes to the store. Nothing
  is written directly on the hot path.
- PostgreSQL 16+ storage backend with daily partitioning; `argus:partitions` command
  manages partition creation and drops partitions older than `retention_days`.
- MySQL 8+ storage backend as an alternative to PostgreSQL.
- Swappable storage interface (`Argus\Contracts\TransitionStore` /
  `Argus\Contracts\TransitionQuery`): switching backends requires one config value change.
- Query seam (`Argus\Query\JobQueryService`): search current job state, replay a job's
  full lifecycle, and group failures by exception fingerprint. Returns typed DTOs
  (`JobSummary`, `TransitionRecord`, `FailureGroup`); never raw rows, never payload data.
- `FilterBuilder` for composing backend-agnostic queries (tenant, status, queue,
  attempt range, time window, correlation fields, limit/offset).
- Saved searches (`Argus\SavedSearches\SavedSearchService`): persist and re-run named
  `JobFilter` instances through the same swappable storage seam.
- Alerting rules (`Argus\Alerting\AlertService`): attach a rule to a saved search with
  a threshold, rolling window, cooldown, and one or more sinks. Evaluator fires on
  the transition into breach only; cooldown suppresses flapping re-alerts.
- Richer alert conditions: failure rate, stuck-count, and latency p95 in addition to
  the basic count threshold.
- Append-only alert firing history: every firing is recorded so you can audit when a
  rule fired and what triggered it.
- Built-in alert sinks: Slack webhook and generic HTTP webhook. Custom sinks implement
  `Argus\Contracts\AlertSink` and register on `AlertSinkRegistry`.
- Alert delivery via a queued `DeliverAlertJob` (retries + backoff); delivery failures
  never stall the evaluator.
- `argus:evaluate-alerts` scheduled every 5 minutes (configurable).
- `argus:partitions` scheduled daily at a configurable time.
- Laravel 12 and Laravel 13 support.
- PHP 8.5+ requirement.

[Unreleased]: https://github.com/codysseydev/argus/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/codysseydev/argus/releases/tag/v0.1.0
