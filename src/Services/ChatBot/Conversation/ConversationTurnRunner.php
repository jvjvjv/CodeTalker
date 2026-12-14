<?php

namespace Jvjvjv\CodeTalker\Services\ChatBot\Conversation;

use Generator;
use Illuminate\Support\Facades\Log;
use Jvjvjv\CodeTalker\Models\AiConversation;
use Jvjvjv\CodeTalker\Models\AiLlmMessage;
use Jvjvjv\CodeTalker\Services\LaravelAi\AiSystemProviderConfigurator;
use Jvjvjv\CodeTalker\Services\LaravelAi\CodeTalkerAgent;
use Jvjvjv\CodeTalker\Services\LaravelAi\StreamTranslator;
use Jvjvjv\CodeTalker\Services\LaravelAi\Streaming\Heartbeat;
use Jvjvjv\CodeTalker\Services\RawExchange\RawExchangeContext;
use Jvjvjv\CodeTalker\Services\RawExchange\RawExchangeFrame;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Streaming\Events\Error as ErrorEvent;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\StreamEvent;
use Laravel\Ai\Streaming\Events\StreamStart;
use Laravel\Ai\Streaming\Events\ToolCall as ToolCallEvent;
use Laravel\Ai\Streaming\Events\ToolResult as ToolResultEvent;
use RuntimeException;

/**
 * Streams one conversation turn, re-prompting when the model stops on the
 * token limit rather than because it was finished.
 *
 * Tool-use iterations are not handled here — laravel/ai's agentic loop owns
 * those, and they do not count against the continuation budget.
 */
class ConversationTurnRunner
{
    /**
     * Maximum number of times a turn is re-prompted with "Continue." after the
     * model stops on the max-tokens limit.
     */
    private const MAX_CONTINUATION_ATTEMPTS = 3;

    public function __construct(
        private RawExchangeContext $rawExchangeContext,
        private AiSystemProviderConfigurator $providerConfigurator,
        private RequestPayloadBuilder $payloads,
        private TurnSequence $turns,
    ) {
    }

    /**
     * Yields browser SSE frames and returns how the turn ended.
     *
     * @param bool $includeToolPayloads whether `tool_use_progress` frames carry
     *        the tool's raw arguments/result. Off by default — arguments and
     *        results can carry whatever the model or a scraped page put in
     *        them, which is not something to expose to every browser by
     *        default. A host typically only turns this on outside production.
     * @return Generator<int, string, mixed, TurnOutcome>
     */
    public function run(
        AiConversation $conversation,
        CodeTalkerAgent $agent,
        StreamTranslator $translator,
        ResponseBlocks $blocks,
        TurnGuards $guards,
        TurnRequestPayload $requestPayload,
        string $userMessage,
        int $turnNumber,
        float $startedAt,
        ?string $systemPrompt,
        bool $includeToolPayloads = false,
    ): Generator {
        $system = $conversation->aiSystem;
        $resolvedModel = $system->model;
        $maxTokens = $system->max_tokens;
        $temperature = $conversation->aiPersona?->resolvedTemperature();
        $maxStreamSeconds = (int) config('code-talker.conversations.max_stream_seconds', 300);

        $prompt = $userMessage;
        $clientAborted = false;
        $maxDurationExceeded = false;
        $maxDurationMessage = null;
        $durationMs = 0;

        // Bounds a single provider request, not the whole turn: reset on
        // every StreamStart, since each continuation attempt AND each
        // internal tool-call step (laravel/ai's TextGenerationLoop issues
        // one HTTP request per step) is a fresh generation that deserves
        // its own budget rather than a shrinking share of the turn's.
        $stepStartedAt = $startedAt;

        // Accumulated across continuation attempts, because the whole turn is
        // persisted as a single assistant message. Resetting these per attempt
        // would drop the tool activity of every attempt but the last.
        $recordedToolCalls = [];
        $recordedToolResults = [];

        for ($attempt = 0; $attempt < self::MAX_CONTINUATION_ATTEMPTS; $attempt++) {
            $attemptTurnNumber = $this->turns->labelFor($turnNumber, $attempt);

            $requestPayload->record($this->payloads->build(
                $resolvedModel,
                $maxTokens,
                $temperature,
                $systemPrompt,
                $agent->messages(),
                $prompt,
            ));

            $requestMessage = AiLlmMessage::create([
                'ai_conversation_id' => $conversation->id,
                'direction' => 'request',
                'turn_number' => $attemptTurnNumber,
                'request_data' => $requestPayload->latest(),
                'created_at' => now(),
            ]);

            /** @var array<int, StreamEvent> $events */
            $events = [];
            $toolCalls = [];

            // What this attempt alone said. $blocks holds the whole turn, which
            // is what gets persisted, but the history already carries earlier
            // attempts' text — feeding $blocks back would repeat it.
            $attemptText = '';

            $this->rawExchangeContext->push(RawExchangeFrame::forSystem(
                $system,
                $this->providerConfigurator,
                aiConversationId: $conversation->id,
                aiLlmMessageId: $requestMessage->id,
            ));

            try {
                foreach ($agent->stream($prompt) as $event) {
                    // The browser can abort an in-flight turn (Cancel button / ESC),
                    // which closes the HTTP connection. Stop generating as soon as the
                    // disconnect is visible so we neither keep paying for tokens nor
                    // spin through further continuation attempts. Whatever streamed so
                    // far is still persisted by the caller as a partial turn.
                    if ($guards->clientAborted()) {
                        $clientAborted = true;

                        break;
                    }

                    // A tick, not model output. It is deliberately not logged
                    // and not appended to $events — a turn with minute-long
                    // gaps would otherwise fill response_data with hundreds of
                    // them — and it deliberately does not reset the step
                    // clock, which would put the duration guard out of reach.
                    $isHeartbeat = $event instanceof Heartbeat;

                    if (! $isHeartbeat) {
                        Log::debug('Chat bot API stream event', [
                            'conversation_id' => $conversation->id,
                            'ai_persona_id' => $conversation->ai_persona_id,
                            'ai_system_id' => $conversation->ai_system_id,
                            'turn_number' => $turnNumber,
                            'attempt' => $attempt,
                            'event_type' => class_basename($event),
                        ]);

                        $events[] = $event;
                    }

                    if ($event instanceof ToolResultEvent) {
                        $recordedToolResults[] = $event->toolResult->toArray();

                        if ($includeToolPayloads) {
                            yield [
                                'type' => 'tool_use_progress',
                                'text' => '',
                                'tools' => [$event->toolResult->name],
                                'output' => $event->toolResult->result,
                                'successful' => $event->successful,
                            ];
                        }

                        // `_page_reload` is a side-channel a tool's structured
                        // result can carry (see ToolResultConverter) to tell the
                        // browser server state changed and the page should
                        // reload. `toolResult->result` is the raw JSON string
                        // BridgedTool::handle() returned, not a decoded array.
                        $decodedResult = json_decode((string) $event->toolResult->result, true);

                        if (is_array($decodedResult) && ($decodedResult['_page_reload'] ?? false) === true) {
                            yield ['type' => 'page_reload'];
                        }
                    }

                    // Each provider request (a continuation attempt, or an
                    // internal tool-call step within the same attempt) starts
                    // with its own StreamStart, so this is a fresh generation
                    // that deserves a fresh budget rather than what's left of
                    // the turn's.
                    if ($event instanceof StreamStart) {
                        $stepStartedAt = microtime(true);
                    }

                    // A non-recoverable provider error can arrive as an in-stream
                    // event (e.g. LM Studio returns HTTP 200 then an SSE
                    // "event: error" like "Context size has been exceeded.").
                    // Fail the turn instead of finishing it as a silent success.
                    if ($event instanceof ErrorEvent && ! $event->recoverable) {
                        throw new RuntimeException($event->message);
                    }

                    // Bound wall-clock time for the current request so a runaway
                    // generation (e.g. a reasoning model looping until it
                    // overflows the context window) cannot hang indefinitely.
                    // This stops the turn like a client abort (above) rather than
                    // throwing, so whatever streamed so far — including
                    // reasoning-only content, e.g. a model stuck deliberating
                    // and never producing an answer — is still persisted
                    // instead of silently vanishing.
                    if ($maxStreamSeconds > 0 && $guards->elapsedSince($stepStartedAt) > $maxStreamSeconds) {
                        $maxDurationExceeded = true;
                        $maxDurationMessage = "The response exceeded the maximum stream duration of {$maxStreamSeconds}s and was aborted.";

                        break;
                    }

                    if ($isHeartbeat) {
                        yield ['type' => 'heartbeat'];

                        continue;
                    }

                    if ($event instanceof ToolCallEvent) {
                        $toolCalls[] = [
                            'id' => $event->toolCall->id,
                            'name' => $event->toolCall->name,
                        ];

                        // The full structures, kept so the conversation store
                        // can rebuild this turn as a tool call plus its result
                        // rather than flattening it to text.
                        $recordedToolCalls[] = $event->toolCall->toArray();

                        // Browser-visible only — StreamTranslator deliberately
                        // never forwards ToolCall/ToolResult events (they carry
                        // provider-shaped payloads, not display text), which
                        // otherwise leaves a multi-tool-call turn showing
                        // nothing but silence between reasoning/text deltas.
                        // Mirrors the same frame TargetedResumeService's own
                        // turn loop already emits, so the frontend needs no
                        // changes — see ChatInterface.tsx's ToolUseProgressEvent.
                        yield [
                            'type' => 'tool_use_progress',
                            'text' => '',
                            'tools' => [$event->toolCall->name],
                            ...($includeToolPayloads ? ['input' => $event->toolCall->arguments] : []),
                        ];
                    }

                    foreach ($translator->translate($event) as $browserEvent) {
                        if ($browserEvent['type'] === 'content_block_delta') {
                            $blocks->append('text', $browserEvent['delta']['text']);
                            $attemptText .= $browserEvent['delta']['text'];
                        } elseif ($browserEvent['type'] === 'reasoning_block_delta') {
                            $blocks->append('reasoning', $browserEvent['delta']['reasoning']);
                        }

                        yield $browserEvent;
                    }
                }
            } finally {
                $this->rawExchangeContext->pop();
            }

            $attemptUsage = StreamEnd::combineUsage($events);
            $durationMs = (int) ((microtime(true) - $startedAt) * 1000);

            AiLlmMessage::create([
                'ai_conversation_id' => $conversation->id,
                'direction' => 'response',
                'turn_number' => $attemptTurnNumber,
                'request_data' => $requestPayload->latest(),
                'response_data' => [
                    'events' => array_map(static fn (StreamEvent $event): array => $event->toArray(), $events),
                    'stop_reason' => $translator->stopReason(),
                    'input_tokens' => $attemptUsage->uncachedInputTokens() ?: null,
                    'output_tokens' => $attemptUsage->outputTokens ?: null,
                    'model' => $resolvedModel,
                    'tool_calls' => $toolCalls,
                ],
                'duration_ms' => $durationMs,
                'created_at' => now(),
            ]);

            if ($clientAborted || $maxDurationExceeded) {
                break;
            }

            if ($translator->lastReason() !== 'length') {
                break;
            }

            // An attempt that spent its budget without any text (reasoning
            // only) has nothing to feed back, and providers reject an empty
            // assistant turn. Re-send the same prompt instead.
            if ($attemptText === '') {
                continue;
            }

            // The model ran out of room mid-answer: feed back what this attempt
            // said and ask it to keep going.
            $agent->append(new UserMessage($prompt), new AssistantMessage($attemptText));
            $prompt = 'Continue.';
        }

        return new TurnOutcome(
            clientAborted: $clientAborted,
            maxDurationExceeded: $maxDurationExceeded,
            maxDurationMessage: $maxDurationMessage,
            durationMs: $durationMs,
            toolCalls: $recordedToolCalls,
            toolResults: $recordedToolResults,
        );
    }
}
