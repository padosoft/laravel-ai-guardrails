<?php

declare(strict_types=1);

namespace Padosoft\AiGuardrails\Tests\Doubles;

use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;

final class StepResponseFactory
{
    /**
     * @param  array<string, mixed>|null  $structured
     * @param  list<ToolCall|array<string, mixed>>  $toolCalls
     */
    public static function make(string $text, ?array $structured = null, array $toolCalls = []): StepResponse
    {
        return new StepResponse(
            $text,
            $toolCalls,
            FinishReason::Stop,
            new TextUsage,
            new Meta,
            $structured,
        );
    }
}
