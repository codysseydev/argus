<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Alerting;

use Argus\Alerting\AlertNotification;
use Argus\Alerting\Sinks\SlackSink;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SlackSinkTest extends TestCase
{
    private function notification(): AlertNotification
    {
        return new AlertNotification(
            ruleId: 'rule-1',
            ruleName: 'Failed payments spike',
            savedSearchId: 'ss-1',
            savedSearchName: 'Payment failures',
            threshold: 10,
            count: 42,
            windowSeconds: 300,
            observedAt: CarbonImmutable::parse('2026-05-31T12:00:00+00:00'),
            observedValue: 42.0,
            conditionType: 'count',
        );
    }

    #[Test]
    public function it_posts_a_slack_message_with_text_and_blocks_to_the_webhook_url(): void
    {
        $http = new Factory;
        $http->fake(['https://hooks.slack.test/*' => $http->response([], 200)]);

        (new SlackSink($http, 'https://hooks.slack.test/T000/B000/xyz'))->send($this->notification());

        $http->assertSent(function (Request $request): bool {
            $body = $request->data();

            return $request->url() === 'https://hooks.slack.test/T000/B000/xyz'
                && $request->method() === 'POST'
                && is_string($body['text'])
                && str_contains($body['text'], 'Failed payments spike')
                && str_contains($body['text'], '42')
                && str_contains($body['text'], '10')
                && is_array($body['blocks'])
                && $body['blocks'][0]['type'] === 'section'
                && $this->fieldsContain($body['blocks'][0]['fields'], '42 / 10')
                && $this->fieldsContain($body['blocks'][0]['fields'], '300s')
                && $this->fieldsContain($body['blocks'][0]['fields'], '2026-05-31T12:00:00+00:00');
        });
    }

    #[Test]
    public function a_server_error_response_makes_send_throw(): void
    {
        $http = new Factory;
        $http->fake(['https://hooks.slack.test/*' => $http->response('boom', 500)]);

        $this->expectException(RequestException::class);

        (new SlackSink($http, 'https://hooks.slack.test/T000/B000/xyz'))->send($this->notification());
    }

    /** @param array<int, array{type: string, text: string}> $fields */
    private function fieldsContain(array $fields, string $needle): bool
    {
        foreach ($fields as $field) {
            if (str_contains($field['text'], $needle)) {
                return true;
            }
        }

        return false;
    }
}
