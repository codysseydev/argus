<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Contracts;

use Argus\Contracts\TransitionBuffer;
use Argus\Contracts\TransitionQuery;
use Argus\Contracts\TransitionStore;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ContractsExistTest extends TestCase
{
    #[Test]
    public function the_store_contract_declares_a_record_method(): void
    {
        $this->assertTrue(interface_exists(TransitionStore::class));
        $this->assertTrue(method_exists(TransitionStore::class, 'record'));
    }

    #[Test]
    public function the_buffer_contract_declares_push_drain_and_ack(): void
    {
        $this->assertTrue(interface_exists(TransitionBuffer::class));
        $this->assertTrue(method_exists(TransitionBuffer::class, 'push'));
        $this->assertTrue(method_exists(TransitionBuffer::class, 'drain'));
        $this->assertTrue(method_exists(TransitionBuffer::class, 'ack'));
    }

    #[Test]
    public function the_query_contract_is_declared_as_a_phase_two_placeholder(): void
    {
        $this->assertTrue(interface_exists(TransitionQuery::class));
    }
}
