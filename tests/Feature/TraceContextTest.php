<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Log;
use Tests\TestCase;

final class TraceContextTest extends TestCase
{
    private const string TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';

    public function test_trace_id_from_a_valid_traceparent_is_logged_and_returned(): void
    {
        $this->getJson('/up', ['traceparent' => '00-'.self::TRACE_ID.'-00f067aa0ba902b7-01'])
            ->assertOk()
            ->assertHeader('X-Trace-Id', self::TRACE_ID);

        $this->assertSame(['trace_id' => self::TRACE_ID], Log::sharedContext());
    }

    public function test_a_new_trace_id_is_generated_when_traceparent_is_missing_or_invalid(): void
    {
        $invalid = [
            null,
            'garbage',
            '00-'.strtoupper(self::TRACE_ID).'-00f067aa0ba902b7-01',
            '00-'.str_repeat('0', 32).'-00f067aa0ba902b7-01',
            '00-'.self::TRACE_ID.'-'.str_repeat('0', 16).'-01',
            'ff-'.self::TRACE_ID.'-00f067aa0ba902b7-01',
            '00-'.self::TRACE_ID.'-00f067aa0ba902b7-01-extra',
        ];

        $seen = [];
        foreach ($invalid as $traceparent) {
            $traceId = $this->getJson('/up', $traceparent === null ? [] : ['traceparent' => $traceparent])
                ->assertOk()
                ->headers->get('X-Trace-Id');

            $this->assertIsString($traceId);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $traceId);
            $this->assertNotSame(self::TRACE_ID, $traceId);
            $this->assertSame(['trace_id' => $traceId], Log::sharedContext());
            $seen[] = $traceId;
        }

        $this->assertCount(count($invalid), array_unique($seen));
    }

    public function test_future_versions_with_extra_fields_are_accepted(): void
    {
        $this->getJson('/up', ['traceparent' => '01-'.self::TRACE_ID.'-00f067aa0ba902b7-01-future'])
            ->assertHeader('X-Trace-Id', self::TRACE_ID);
    }

    public function test_error_responses_also_carry_the_trace_id(): void
    {
        $traceparent = ['traceparent' => '00-'.self::TRACE_ID.'-00f067aa0ba902b7-01'];

        $this->getJson(route('api.v1.wallet.show'), $traceparent)->assertUnauthorized()->assertHeader('X-Trace-Id', self::TRACE_ID);
        $this->postJson(route('api.v1.transfers.store'), [], $traceparent)->assertUnauthorized()->assertHeader('X-Trace-Id', self::TRACE_ID);
        $this->getJson('/api/v1/nao-existe', $traceparent)->assertNotFound()->assertHeader('X-Trace-Id', self::TRACE_ID);
    }
}
