<?php

declare(strict_types=1);

namespace Padosoft\AiGuardrails\Tests\Doubles;

use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\PendingStep;

/**
 * Builds a real laravel/ai 1.x PendingStep for middleware tests. Control B reads the last
 * user-role message; Control C only needs a step object to hand to `$next`.
 */
final class PendingStepFactory
{
    public static function make(string $prompt, int $number = 0, ?string $invocationId = 'inv-1'): PendingStep
    {
        return new PendingStep(
            number: $number,
            isFinalStep: true,
            provider: 'test',
            model: 'test-model',
            instructions: null,
            messages: [new UserMessage($prompt)],
            tools: [],
            schema: null,
            options: null,
            invocationId: $invocationId,
        );
    }
}
