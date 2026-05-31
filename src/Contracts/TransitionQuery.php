<?php

declare(strict_types=1);

namespace Argus\Contracts;

/**
 * Read side. Phase 2 fleshes these out; declared now to lock the seam so the
 * storage backend can implement reads without changing the write contract.
 *
 * Planned methods (Phase 2):
 *   public function currentState(string $jobUuid): ?object;
 *   public function history(string $jobUuid): iterable;
 *   public function search(object $filter): iterable;
 */
interface TransitionQuery
{
}
