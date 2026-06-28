<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Alerting;

use Argus\Alerting\AlertNotification;
use Argus\Alerting\Sinks\WebhookSink;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class WebhookSinkTest extends TestCase
{
    private function notification(): AlertNotification
    {
        return new AlertNotification(
            ruleId: 'rule-9',
            ruleName: 'Stuck queue',
            savedSearchId: 'ss-9',
            savedSearchName: 'Long queue',
            threshold: 5,
            count: 7,
            windowSeconds: 600,
            observedAt: CarbonImmutable::parse('2026-05-31T08:30:00+00:00'),
            observedValue: 7.0,
            conditionType: 'stuck_count',
        );
    }

    #[Test]
    public function it_posts_the_exact_envelope_with_custom_headers_to_the_url(): void
    {
        $http = new Factory;
        $http->fake(['https://ingest.test/*' => $http->response([], 200)]);

        (new WebhookSink($http, 'https://ingest.test/alerts', ['X-Argus-Token' => 'secret-123']))
            ->send($this->notification());

        $http->assertSent(function (Request $request): bool {
            return $request->url() === 'https://ingest.test/alerts'
                && $request->method() === 'POST'
                && $request->hasHeader('X-Argus-Token', 'secret-123')
                && $request->data() === [
                    'event' => 'argus.alert.triggered',
                    'rule' => ['id' => 'rule-9', 'name' => 'Stuck queue'],
                    'saved_search' => ['id' => 'ss-9', 'name' => 'Long queue'],
                    'threshold' => 5,
                    'count' => 7,
                    'window_seconds' => 600,
                    'observed_at' => '2026-05-31T08:30:00+00:00',
                ];
        });
    }

    #[Test]
    public function a_server_error_response_makes_send_throw(): void
    {
        $http = new Factory;
        $http->fake(['https://ingest.test/*' => $http->response('boom', 500)]);

        $this->expectException(RequestException::class);

        (new WebhookSink($http, 'https://ingest.test/alerts'))->send($this->notification());
    }
}
