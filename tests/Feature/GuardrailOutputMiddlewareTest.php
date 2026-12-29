<?php

declare(strict_types=1);

namespace Padosoft\AiGuardrails\Tests\Feature;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Event;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\StepResult;
use Laravel\Ai\Responses\Data\ToolCall;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Padosoft\AiGuardrails\Contracts\OutputStatStore;
use Padosoft\AiGuardrails\Contracts\PiiRedaction;
use Padosoft\AiGuardrails\Contracts\ReportingPiiRedaction;
use Padosoft\AiGuardrails\Events\OutputSanitized;
use Padosoft\AiGuardrails\Output\ArrayOutputStatStore;
use Padosoft\AiGuardrails\Output\GuardrailOutputMiddleware;
use Padosoft\AiGuardrails\Output\HtmlMarkdownSanitizer;
use Padosoft\AiGuardrails\Output\NullPiiRedaction;
use Padosoft\AiGuardrails\Output\OutputStatKind;
use Padosoft\AiGuardrails\Output\PiiRedactionReport;
use Padosoft\AiGuardrails\Support\ControlMode;
use Padosoft\AiGuardrails\Tests\Doubles\PendingStepFactory;
use Padosoft\AiGuardrails\Tests\Doubles\StepResponseFactory;
use Padosoft\AiGuardrails\Tests\TestCase;

final class GuardrailOutputMiddlewareTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    public function test_rewrites_response_text_with_sanitized_output(): void
    {
        $middleware = new GuardrailOutputMiddleware(new HtmlMarkdownSanitizer, new NullPiiRedaction);

        $response = $middleware->handle(
            PendingStepFactory::make('hi'),
            static fn ($step) => StepResponseFactory::make('<script>x</script> ![img](http://evil.test/leak)'),
        );

        self::assertInstanceOf(StepResponse::class, $response);
        self::assertStringContainsString('&lt;script&gt;', $response->text);
        self::assertStringNotContainsString('evil.test', $response->text);
    }

    public function test_sanitizes_a_step_result_via_then_callback(): void
    {
        // Production laravel/ai 1.x middleware receives a StepResult from $next, not a bare response.
        $middleware = new GuardrailOutputMiddleware(new HtmlMarkdownSanitizer, new NullPiiRedaction);
        $inner = StepResponseFactory::make('<script>x</script>');

        $result = $middleware->handle(
            PendingStepFactory::make('hi'),
            static fn ($step) => new StepResult($inner),
        );

        self::assertInstanceOf(StepResult::class, $result);
        $response = $result->response();
        self::assertInstanceOf(StepResponse::class, $response);
        self::assertStringContainsString('&lt;script&gt;', $response->text);
    }

    public function test_composes_sanitize_then_pii_redaction(): void
    {
        $pii = new class implements PiiRedaction
        {
            public function redact(string $text): string
            {
                return str_replace('john@example.com', '[email]', $text);
            }
        };

        $middleware = new GuardrailOutputMiddleware(new HtmlMarkdownSanitizer, $pii);

        $response = $middleware->handle(
            PendingStepFactory::make('hi'),
            static fn ($step) => StepResponseFactory::make('contact john@example.com'),
        );

        self::assertStringContainsString('[email]', $response->text);
    }

    public function test_sanitizes_structured_response_fields_recursively(): void
    {
        $middleware = new GuardrailOutputMiddleware(new HtmlMarkdownSanitizer, new NullPiiRedaction);

        $structured = StepResponseFactory::make(
            'plain <b>text</b>',
            ['summary' => '<script>x</script>', 'nested' => ['link' => '![a](http://evil.test/leak)']],
        );

        $response = $middleware->handle(
            PendingStepFactory::make('hi'),
            static fn ($step) => $structured,
        );

        self::assertInstanceOf(StepResponse::class, $response);
        self::assertStringContainsString('&lt;b&gt;', $response->text); // text field escaped
        self::assertIsArray($response->structured);
        self::assertStringContainsString('&lt;script&gt;', $response->structured['summary']);
        self::assertStringNotContainsString('evil.test', $response->structured['nested']['link']);
    }

    public function test_tool_calls_pass_through_untouched(): void
    {
        // By DEFAULT (sanitize_tool_calls off): Control C only rewrites text/structured; the model's
        // tool calls are governed by Controls A (firewall) and D (HITL), not sanitized here.
        $response = StepResponseFactory::make(
            '<script>x</script>',
            toolCalls: [['amount' => '<b>10</b>']],
        );

        $out = (new GuardrailOutputMiddleware(new HtmlMarkdownSanitizer, new NullPiiRedaction))->handle(
            PendingStepFactory::make('hi'),
            static fn ($step) => $response,
        );

        self::assertSame([['amount' => '<b>10</b>']], $out->toolCalls); // untouched
        self::assertStringContainsString('&lt;script&gt;', $out->text); // text still sanitized
    }

    public function test_tool_call_arguments_sanitized_when_opted_in(): void
    {
        // L3 opt-in: string leaves of the tool-call arguments are cleaned (plain-array shape).
        $response = StepResponseFactory::make(
            'hi',
            toolCalls: [['amount' => '<b>10</b>', 'note' => ['deep' => '<script>x</script>']]],
        );

        $out = (new GuardrailOutputMiddleware(new HtmlMarkdownSanitizer, new NullPiiRedaction, sanitizeToolCalls: true))->handle(
            PendingStepFactory::make('hi'),
            static fn ($step) => $response,
        );

        $args = $out->toolCalls[0];
        self::assertStringContainsString('&lt;b&gt;', $args['amount']);
        self::assertStringContainsString('&lt;script&gt;', $args['note']['deep']); // nested leaf cleaned
    }

    public function test_tool_call_object_arguments_sanitized_when_opted_in(): void
    {
        // Production shape: a ToolCall object whose ->arguments array is cleaned in place.
        $response = StepResponseFactory::make(
            'hi',
            toolCalls: [new ToolCall('id-1', 'refund', ['memo' => '<i>x</i>'])],
        );

        $out = (new GuardrailOutputMiddleware(new HtmlMarkdownSanitizer, new NullPiiRedaction, sanitizeToolCalls: true))->handle(
            PendingStepFactory::make('hi'),
            static fn ($step) => $response,
        );

        self::assertStringContainsString('&lt;i&gt;', $out->toolCalls[0]->arguments['memo']);
    }

    public function test_tool_calls_not_mutated_in_monitor_mode(): void
    {
        // Monitor records would-sanitize stats but must NOT rewrite tool-call args (shadow rollout).
        $stats = new ArrayOutputStatStore;
        $response = StepResponseFactory::make(
            'hi',
            toolCalls: [['amount' => '<b>10</b>']],
        );

        $out = (new GuardrailOutputMiddleware(
            new HtmlMarkdownSanitizer,
            new NullPiiRedaction,
            stats: $stats,
            mode: ControlMode::Monitor,
            sanitizeToolCalls: true,
        ))->handle(PendingStepFactory::make('hi'), static fn ($step) => $response);

        self::assertSame([['amount' => '<b>10</b>']], $out->toolCalls); // unchanged
        self::assertGreaterThan(0, $stats->count()); // but the would-sanitize stat was recorded
    }

    public function test_tool_call_object_not_mutated_in_monitor_mode(): void
    {
        // ToolCall object shape: monitor must not reassign ->arguments (even to an identical copy).
        $stats = new ArrayOutputStatStore;
        $original = new ToolCall('id-1', 'refund', ['memo' => '<i>x</i>']);
        $originalArgs = $original->arguments;

        $response = StepResponseFactory::make('hi', toolCalls: [$original]);

        $out = (new GuardrailOutputMiddleware(
            new HtmlMarkdownSanitizer,
            new NullPiiRedaction,
            stats: $stats,
            mode: ControlMode::Monitor,
            sanitizeToolCalls: true,
        ))->handle(PendingStepFactory::make('hi'), static fn ($step) => $response);

        $call = $out->toolCalls[0];
        self::assertSame($originalArgs, $call->arguments); // exact same array reference — not replaced
        self::assertSame('<i>x</i>', $call->arguments['memo']); // HTML not escaped
        self::assertGreaterThan(0, $stats->count()); // would-sanitize stat recorded
    }

    public function test_disabled_middleware_leaves_response_untouched(): void
    {
        $middleware = new GuardrailOutputMiddleware(new HtmlMarkdownSanitizer, new NullPiiRedaction, enabled: false);

        $response = $middleware->handle(
            PendingStepFactory::make('hi'),
            static fn ($step) => StepResponseFactory::make('<b>raw</b>'),
        );

        self::assertSame('<b>raw</b>', $response->text);
    }

    public function test_records_html_and_markdown_and_pii_stats(): void
    {
        $stats = new ArrayOutputStatStore;
        $pii = new class implements PiiRedaction
        {
            public function redact(string $text): string
            {
                return str_replace('john@example.com', '[email]', $text);
            }
        };
        $middleware = new GuardrailOutputMiddleware(new HtmlMarkdownSanitizer, $pii, stats: $stats);

        $middleware->handle(
            PendingStepFactory::make('hi'),
            static fn ($step) => StepResponseFactory::make('<b>hi</b> ![x](http://evil.test/leak) john@example.com'),
        );

        $totals = $stats->totals();
        self::assertSame(1, $totals[OutputStatKind::HtmlStripped->value]);
        self::assertSame(1, $totals[OutputStatKind::MarkdownSanitized->value]);
        self::assertSame(1, $totals[OutputStatKind::PiiRedaction->value]);
    }

    public function test_records_nothing_when_output_is_clean(): void
    {
        $stats = new ArrayOutputStatStore;
        $middleware = new GuardrailOutputMiddleware(new HtmlMarkdownSanitizer, new NullPiiRedaction, stats: $stats);

        $middleware->handle(
            PendingStepFactory::make('hi'),
            static fn ($step) => StepResponseFactory::make('a perfectly clean sentence'),
        );

        self::assertSame(0, $stats->count());
    }

    public function test_stat_store_failure_does_not_break_sanitization(): void
    {
        // A failing stat store must never abort the sanitization pass (that would leak un-neutralised
        // output). The response is still sanitized; the failure is swallowed (logged).
        $throwingStore = new class implements OutputStatStore
        {
            public function record(OutputStatKind $kind, int $count = 1, ?string $detector = null): void
            {
                throw new \RuntimeException('DB down');
            }

            public function totals(?\DateTimeImmutable $from = null, ?\DateTimeImmutable $to = null): array
            {
                return [];
            }

            public function byDetector(?\DateTimeImmutable $from = null, ?\DateTimeImmutable $to = null): array
            {
                return [];
            }

            public function count(): int
            {
                return 0;
            }
        };
        $middleware = new GuardrailOutputMiddleware(new HtmlMarkdownSanitizer, new NullPiiRedaction, stats: $throwingStore);

        $response = $middleware->handle(
            PendingStepFactory::make('hi'),
            static fn ($step) => StepResponseFactory::make('<script>x</script>'),
        );

        self::assertStringContainsString('&lt;script&gt;', $response->text);
    }

    // ── ReportingPiiRedaction: multi-detector single-text path ───────────────────

    /**
     * Fix 1 + Fix 2: when a ReportingPiiRedaction fires two detectors on a single text,
     * (a) pii_redaction total == sum of all detector counts,
     * (b) by_detector reflects each detector separately,
     * (c) the OutputSanitized event carries pii_redaction EXACTLY ONCE.
     */
    public function test_multi_detector_pii_records_correct_totals_and_kinds_once(): void
    {
        Event::fake();

        $reportingPii = new class implements ReportingPiiRedaction
        {
            public function redact(string $text): string
            {
                return '[redacted]';
            }

            public function redactReport(string $text): PiiRedactionReport
            {
                // Simulate two detectors firing: email×2, phone×1.
                return new PiiRedactionReport('[redacted]', ['email' => 2, 'phone' => 1]);
            }
        };

        $stats = new ArrayOutputStatStore;
        $middleware = new GuardrailOutputMiddleware(
            new HtmlMarkdownSanitizer,
            $reportingPii,
            stats: $stats,
            mode: ControlMode::Enforce,
            events: $this->app->make(Dispatcher::class),
        );

        $middleware->handle(
            PendingStepFactory::make('hi'),
            static fn ($p) => StepResponseFactory::make('contact john@example.com or call 555-1234'),
        );

        // (a) pii_redaction total == 2 + 1 == 3
        $totals = $stats->totals();
        self::assertSame(3, $totals[OutputStatKind::PiiRedaction->value]);

        // (b) by_detector reflects per-detector breakdown
        self::assertSame(['email' => 2, 'phone' => 1], $stats->byDetector());

        // (c) OutputSanitized event carries pii_redaction exactly once
        Event::assertDispatched(OutputSanitized::class, static function (OutputSanitized $e): bool {
            $piiEntries = array_filter($e->kinds, static fn (string $k): bool => $k === OutputStatKind::PiiRedaction->value);

            return count($piiEntries) === 1;
        });
    }

    /**
     * Fix 2: text changed but countsByDetector is empty (engine changed text without detector
     * attribution) → pii_redaction total == 1, by_detector == {}, $kinds has pii_redaction once.
     */
    public function test_pii_text_changed_no_detector_attribution_records_aggregate_row(): void
    {
        Event::fake();

        $reportingPii = new class implements ReportingPiiRedaction
        {
            public function redact(string $text): string
            {
                return '[redacted]';
            }

            public function redactReport(string $text): PiiRedactionReport
            {
                // Text IS changed (different from $text) but no detector attribution.
                return new PiiRedactionReport('[redacted]', []);
            }
        };

        $stats = new ArrayOutputStatStore;
        $middleware = new GuardrailOutputMiddleware(
            new HtmlMarkdownSanitizer,
            $reportingPii,
            stats: $stats,
            mode: ControlMode::Enforce,
            events: $this->app->make(Dispatcher::class),
        );

        $middleware->handle(
            PendingStepFactory::make('hi'),
            static fn ($p) => StepResponseFactory::make('some sensitive text'),
        );

        // pii_redaction total == 1 (the single aggregate null-detector row)
        $totals = $stats->totals();
        self::assertSame(1, $totals[OutputStatKind::PiiRedaction->value]);

        // by_detector == {} (null-detector row is silently omitted)
        self::assertSame([], $stats->byDetector());

        // OutputSanitized event carries pii_redaction exactly once
        Event::assertDispatched(OutputSanitized::class, static function (OutputSanitized $e): bool {
            $piiEntries = array_filter($e->kinds, static fn (string $k): bool => $k === OutputStatKind::PiiRedaction->value);

            return count($piiEntries) === 1;
        });
    }

    /**
     * Fix 2: when text did NOT change (redactReport returned unchanged text), nothing is recorded.
     */
    public function test_pii_text_unchanged_records_nothing(): void
    {
        Event::fake();

        $reportingPii = new class implements ReportingPiiRedaction
        {
            public function redact(string $text): string
            {
                return $text; // unchanged
            }

            public function redactReport(string $text): PiiRedactionReport
            {
                // Returns same text — even though a detector "reported" something; should not record.
                return new PiiRedactionReport($text, ['phantom' => 1]);
            }
        };

        $stats = new ArrayOutputStatStore;
        $middleware = new GuardrailOutputMiddleware(
            new HtmlMarkdownSanitizer,
            $reportingPii,
            stats: $stats,
            mode: ControlMode::Enforce,
            events: $this->app->make(Dispatcher::class),
        );

        $middleware->handle(
            PendingStepFactory::make('hi'),
            static fn ($p) => StepResponseFactory::make('clean text'),
        );

        // No stats written, no event dispatched.
        self::assertSame(0, $stats->count());
        Event::assertNotDispatched(OutputSanitized::class);
    }
}
