<?php

declare(strict_types=1);

namespace Argus\Tests\Integration;

use Argus\Contracts\TransitionBuffer;
use Argus\Ingestion\QueueEventSubscriber;
use Argus\Query\FilterBuilder;
use Argus\Query\JobQueryService;
use Argus\Storage\Postgres\PartitionManager;
use Argus\Storage\Postgres\PostgresTransitionStore;
use Argus\Support\CorrelationExtractor;
use Argus\Support\ExceptionFingerprinter;
use Argus\Support\JobTransition;
use Argus\Support\MessageScrubber;
use Argus\Support\NullTenantResolver;
use Argus\Support\SequenceAssigner;
use Argus\Tests\IntegrationTestCase;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobQueued;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * The hard guarantee: nothing outside the correlation whitelist is ever stored
 * or returned, and free-text exception messages carry no embedded identifiers.
 * This drives the REAL ingestion path (whitelist extractor + message scrubber),
 * persists, then reads back through every query method and asserts no secret
 * survives anywhere in the results.
 */
final class RedactionGuaranteeTest extends IntegrationTestCase
{
    private const JOB = '00000000-0000-4000-8000-0000000000aa';

    // Secrets that must NEVER appear in any stored or returned data.
    private const SECRET_CORRELATION = 'acct-deadbeefcafef00d';

    private const SECRET_EMAIL = 'victim@example.com';

    private const SECRET_ID = '7654321';

    private const SECRET_TOKEN = 'sk0123456789abcdef0123';

    /** @var list<JobTransition> */
    private array $captured = [];

    private function buffer(): TransitionBuffer
    {
        $test = $this;

        return new class($test) implements TransitionBuffer
        {
            public function __construct(private RedactionGuaranteeTest $test) {}

            public function push(JobTransition $transition): void
            {
                $this->test->capture($transition);
            }

            public function drain(int $max): array
            {
                return [];
            }

            public function ack(array $transitions): void {}
        };
    }

    public function capture(JobTransition $transition): void
    {
        $this->captured[] = $transition;
    }

    private function subscriber(TransitionBuffer $buffer): QueueEventSubscriber
    {
        return new QueueEventSubscriber(
            buffer: $buffer,
            sequence: new SequenceAssigner,
            fingerprinter: new ExceptionFingerprinter(5, ''),
            correlation: new CorrelationExtractor(['request_id']), // ONLY request_id whitelisted
            tenant: new NullTenantResolver,
            logger: new NullLogger,
            scrubber: new MessageScrubber,
            except: [],
            messageMaxLength: 1000,
        );
    }

    private function ingestThroughRealPipeline(): void
    {
        $subscriber = $this->subscriber($this->buffer());

        // A job carrying a whitelisted id AND a non-whitelisted secret field.
        $job = new class
        {
            public string $request_id = 'r-1';

            public string $account_secret = 'acct-deadbeefcafef00d';
        };

        $subscriber->handleQueued(new JobQueued(
            connectionName: 'redis',
            queue: 'emails',
            id: 'id-1',
            job: $job,
            payload: json_encode(['uuid' => self::JOB, 'displayName' => 'App\\Jobs\\Secret']),
            delay: null,
        ));

        // The failure carries secrets embedded in its free-text message.
        $failingJob = new class(self::JOB)
        {
            public function __construct(private string $jobUuid) {}

            public function uuid(): string
            {
                return $this->jobUuid;
            }

            public function resolveName(): string
            {
                return 'App\\Jobs\\Secret';
            }

            public function getQueue(): string
            {
                return 'emails';
            }

            public function attempts(): int
            {
                return 1;
            }

            /** @return array<string, mixed> */
            public function payload(): array
            {
                return [];
            }
        };

        $message = 'User '.self::SECRET_ID.' with token '.self::SECRET_TOKEN.' leaked to '.self::SECRET_EMAIL;
        $subscriber->handleFailed(new JobFailed('redis', $failingJob, new RuntimeException($message)));

        // Persist exactly what the real pipeline captured.
        (new PostgresTransitionStore($this->db(), new PartitionManager($this->db())))->record($this->captured);
    }

    private function service(): JobQueryService
    {
        return new JobQueryService(new PostgresTransitionStore($this->db(), new PartitionManager($this->db())));
    }

    /** Every secret string we must never see. */
    private function secrets(): array
    {
        return [self::SECRET_CORRELATION, self::SECRET_EMAIL, self::SECRET_ID, self::SECRET_TOKEN];
    }

    private function assertNoSecretsIn(string $haystack, string $context): void
    {
        foreach ($this->secrets() as $secret) {
            $this->assertStringNotContainsString($secret, $haystack, "secret leaked in {$context}");
        }
    }

    #[Test]
    public function only_whitelisted_correlation_is_ever_stored(): void
    {
        $this->ingestThroughRealPipeline();

        $rows = $this->db()->table('job_correlation')->where('job_uuid', self::JOB)->get();

        $keys = array_map(static fn ($r) => $r->key, $rows->all());
        $this->assertSame(['request_id'], $keys, 'non-whitelisted correlation keys must never be stored');

        $values = array_map(static fn ($r) => $r->value, $rows->all());
        $this->assertNotContains(self::SECRET_CORRELATION, $values);
    }

    #[Test]
    public function the_non_whitelisted_key_cannot_be_searched_because_it_was_never_stored(): void
    {
        $this->ingestThroughRealPipeline();

        $hit = $this->service()->search(FilterBuilder::make()->correlation('account_secret', self::SECRET_CORRELATION)->build());
        $this->assertSame([], $hit);

        // ...while the whitelisted id still resolves the job.
        $found = $this->service()->search(FilterBuilder::make()->correlation('request_id', 'r-1')->build());
        $this->assertCount(1, $found);
        $this->assertSame(self::JOB, $found[0]->jobUuid);
    }

    #[Test]
    public function exception_messages_are_scrubbed_in_the_history_view(): void
    {
        $this->ingestThroughRealPipeline();

        $records = $this->service()->getHistory(self::JOB);
        $messages = array_filter(array_map(static fn ($r) => $r->exceptionMessage, $records));

        $this->assertNotEmpty($messages, 'expected a failed transition with a message');
        foreach ($messages as $message) {
            $this->assertNoSecretsIn((string) $message, 'history message');
        }
    }

    #[Test]
    public function exception_messages_are_scrubbed_in_the_failure_grouping_view(): void
    {
        $this->ingestThroughRealPipeline();

        $groups = $this->service()->groupFailures(FilterBuilder::make()->build());

        $this->assertNotEmpty($groups);
        foreach ($groups as $group) {
            $this->assertNoSecretsIn((string) $group->representativeMessage, 'failure group message');
        }
    }

    #[Test]
    public function no_secret_appears_anywhere_across_all_query_results(): void
    {
        $this->ingestThroughRealPipeline();

        $service = $this->service();
        $dump = json_encode([
            'search' => $service->search(FilterBuilder::make()->build()),
            'history' => $service->getHistory(self::JOB),
            'failures' => $service->groupFailures(FilterBuilder::make()->build()),
        ]);

        $this->assertNoSecretsIn((string) $dump, 'serialized query results');
    }
}
