<?php

namespace Jvjvjv\CodeTalker\Services\LaravelAi;

use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Streaming\Events\Error;
use Laravel\Ai\Streaming\Events\ReasoningDelta;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\StreamEvent;
use Laravel\Ai\Streaming\Events\StreamStart;
use Laravel\Ai\Streaming\Events\TextDelta;

/**
 * Translates laravel/ai stream events into the Anthropic-shaped SSE arrays the
 * browser chat UI already consumes (content_block_delta, reasoning_block_delta,
 * message_delta, message_stop, ...).
 *
 * The SDK's agentic loop can emit several StreamStart/StreamEnd pairs per
 * prompt (one per tool step); the browser turn gets exactly one message_start
 * and one terminal message_delta/message_stop pair, with usage accumulated
 * across steps. ToolCall/ToolResult events are intentionally not forwarded —
 * the browser never saw tool blocks under the previous implementation either.
 *
 * One translator instance spans one browser turn: keep it across max-token
 * continuation attempts and call finish() once, after the last attempt.
 *
 * With $showReasoning false, reasoning deltas are dropped rather than
 * translated. Providers can return reasoning that was never asked for (local
 * models, or an `off` that had to be sent as the lowest effort), so not
 * requesting it is not enough to keep it out of the turn.
 */
class StreamTranslator
{
    private bool $messageStarted = false;

    private ?string $lastReason = null;

    /**
     * Whether a provider request is open — a StreamStart has arrived without
     * its StreamEnd. True at the moment a turn is cut off mid-generation.
     */
    private bool $streamOpen = false;

    private TextUsage $usage;

    public function __construct(private readonly bool $showReasoning = true)
    {
        $this->usage = new TextUsage();
    }

    /**
     * Translate one laravel/ai stream event into zero or more browser events.
     *
     * @return array<int, array<string, mixed>>
     */
    public function translate(StreamEvent $event): array
    {
        return match (true) {
            $event instanceof StreamStart => $this->onStreamStart(),
            $event instanceof TextDelta => [[
                'type' => 'content_block_delta',
                'delta' => ['text' => $event->delta],
            ]],
            $event instanceof ReasoningDelta => $this->showReasoning ? [[
                'type' => 'reasoning_block_delta',
                'delta' => ['reasoning' => $event->delta],
            ]] : [],
            $event instanceof StreamEnd => $this->onStreamEnd($event),
            $event instanceof Error => [[
                'type' => 'error',
                'message' => $event->message,
            ]],
            default => [],
        };
    }

    /**
     * The terminal browser events for the turn. Call once, after every stream
     * attempt has been drained.
     *
     * @return array<int, array<string, mixed>>
     */
    public function finish(): array
    {
        // Read before the synthetic message_start below, which opens a stream
        // that no StreamEnd will ever close.
        $stopReason = $this->stopReason();

        $events = $this->messageStarted ? [] : $this->onStreamStart();

        $events[] = [
            'type' => 'message_delta',
            'delta' => ['stop_reason' => $stopReason],
            'usage' => [
                'input_tokens' => $this->inputTokens() ?: null,
                'output_tokens' => $this->outputTokens() ?: null,
            ],
        ];

        $events[] = ['type' => 'message_stop'];

        return $events;
    }

    /**
     * The last finish reason mapped to the legacy Anthropic-style stop_reason.
     *
     * A turn that never saw a StreamEnd — the browser hung up, or the duration
     * guard cut the generation off — reports 'incomplete'. It used to fall
     * through to 'end_turn', which made a truncated turn indistinguishable
     * from a clean one everywhere the reason is recorded.
     */
    public function stopReason(): string
    {
        if ($this->streamOpen || $this->lastReason === null) {
            return 'incomplete';
        }

        return match ($this->lastReason) {
            'tool_calls' => 'tool_use',
            'length' => 'max_tokens',
            default => 'end_turn',
        };
    }

    /**
     * The last laravel/ai finish reason, unmapped (e.g. 'length', 'stop').
     */
    public function lastReason(): ?string
    {
        return $this->lastReason;
    }

    /**
     * Input tokens billed at the full rate. laravel/ai's own total includes
     * tokens read from or written to a prompt cache, which providers price
     * differently; the usage records multiply this number by one input rate.
     */
    public function inputTokens(): int
    {
        return $this->usage->uncachedInputTokens();
    }

    public function outputTokens(): int
    {
        return $this->usage->outputTokens;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function onStreamStart(): array
    {
        // Set before the message_start guard below: the agentic loop opens one
        // provider request per step, and only the first of them emits a
        // browser-visible message_start.
        $this->streamOpen = true;

        if ($this->messageStarted) {
            return [];
        }

        $this->messageStarted = true;

        return [[
            'type' => 'message_start',
            'message' => [
                'usage' => [
                    'input_tokens' => null,
                ],
            ],
        ]];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function onStreamEnd(StreamEnd $event): array
    {
        $this->usage = $this->usage->add($event->usage);
        $this->lastReason = $event->reason;
        $this->streamOpen = false;

        return [];
    }
}
