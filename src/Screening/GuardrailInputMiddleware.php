<?php

declare(strict_types=1);

namespace Padosoft\AiGuardrails\Screening;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Events\Dispatcher;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Messages\MessageRole;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Padosoft\AiGuardrails\Audit\InjectionAttempt;
use Padosoft\AiGuardrails\Contracts\InjectionAuditStore;
use Padosoft\AiGuardrails\Contracts\InjectionScreener;
use Padosoft\AiGuardrails\Events\InjectionBlocked;
use Padosoft\AiGuardrails\Events\InjectionObserved;
use Padosoft\AiGuardrails\Support\ControlMode;

/**
 * laravel/ai agent middleware (Control B). Screens the user prompt BEFORE the model is called; in
 * `enforce` mode a block refuses by returning a fabricated StepResponse WITHOUT invoking $next (the
 * model is never reached). In `monitor` mode the detection is audited (`blocked=false`, rule id set)
 * but the step is passed through. EVERY first-step attempt — blocked, observed, and allowed — is
 * appended to the append-only audit. `off` → pure pass-through.
 *
 * laravel/ai 1.x wraps EACH generation step, not the whole run. Control B screens only the first
 * step of a run (`PendingStep::isFirstStep()`), matching the 0.x behaviour of screening the inbound
 * user prompt once. Later tool-loop steps pass through so the same prompt is not re-audited.
 */
final readonly class GuardrailInputMiddleware
{
    /** @param (Closure():(int|string|null))|null $principalResolver */
    public function __construct(
        private InjectionScreener $screener,
        private InjectionAuditStore $audit,
        private ?Closure $principalResolver = null,
        private bool $enabled = true,
        private ?ControlMode $mode = null,
        private ?Dispatcher $events = null,
    ) {}

    public function handle(PendingStep $step, Closure $next): mixed
    {
        // Explicit mode wins; otherwise the legacy `enabled` flag maps true→enforce, false→off.
        $mode = $this->mode ?? ($this->enabled ? ControlMode::Enforce : ControlMode::Off);

        // Control off → true pass-through: no screening, no audit, no auth resolution.
        if (! $mode->isActive()) {
            return $next($step);
        }

        // Tool-loop follow-up steps are not a new user prompt. Screening them would duplicate the
        // audit row written on step 0 and would treat tool results as if the user had typed them.
        if (! $step->isFirstStep()) {
            return $next($step);
        }

        $prompt = $this->userPrompt($step);
        $verdict = $this->screener->screen($prompt);

        $principal = $this->principalResolver !== null ? ($this->principalResolver)() : null;

        // In monitor mode the prompt is NOT blocked, so the audit records blocked=false but keeps the
        // matched rule id — distinguishing an observed injection from a clean allow.
        $willBlock = $verdict->blocked && $mode->enforces();

        $attempt = new InjectionAttempt(
            $prompt,
            $willBlock,
            $verdict->ruleId,
            $principal !== null ? (string) $principal : null,
            new DateTimeImmutable('now', new DateTimeZone('UTC')),
            $verdict->rulesetVersion,
            $verdict->erroredRuleIds,
            $verdict->matchedSpan,
        );

        // Emit BEFORE the audit append so the domain event is independent of persistence success.
        // A DB outage must not silence the SIEM signal. enforce → Blocked; monitor → Observed.
        // Clean allows (verdict->blocked=false) produce no event.
        if ($verdict->blocked) {
            $this->events?->dispatch($willBlock ? new InjectionBlocked($attempt) : new InjectionObserved($attempt));
        }

        $this->audit->append($attempt);

        if ($willBlock) {
            // Refuse without calling the model: $next is never invoked. laravel/ai 1.x requires
            // middleware to return a StepResult or a StepResponse; a StepResponse short-circuits
            // the step and becomes the run's answer.
            return new StepResponse(
                $verdict->refusalMessage ?? 'This request was blocked by the input guardrails.',
                [],
                FinishReason::Stop,
                new TextUsage,
                new Meta,
            );
        }

        return $next($step);
    }

    /**
     * The current user prompt is the last user-role message on the step. laravel/ai 1.x no longer
     * hands middleware the AgentPrompt; the inbound text lives on PendingStep::$messages.
     */
    private function userPrompt(PendingStep $step): string
    {
        for ($i = count($step->messages) - 1; $i >= 0; $i--) {
            $message = $step->messages[$i];
            if ($message->role === MessageRole::User) {
                return (string) ($message->content ?? '');
            }
        }

        return '';
    }
}
