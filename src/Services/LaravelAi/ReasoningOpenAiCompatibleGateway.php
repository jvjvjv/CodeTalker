<?php

namespace Jvjvjv\CodeTalker\Services\LaravelAi;

use Generator;
use Jvjvjv\CodeTalker\Services\LaravelAi\Concerns\HeartbeatsIdleSseReads;
use Jvjvjv\CodeTalker\Services\LaravelAi\Streaming\Heartbeat;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Gateway\OpenAiCompatible\OpenAiCompatibleGateway;
use Laravel\Ai\Gateway\StepContext;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Providers\Provider;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Streaming\Events\Error;
use Laravel\Ai\Streaming\Events\ReasoningDelta;
use Laravel\Ai\Streaming\Events\ReasoningEnd;
use Laravel\Ai\Streaming\Events\ReasoningStart;
use Laravel\Ai\Streaming\Events\StreamStart;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\TextEnd;
use Laravel\Ai\Streaming\Events\TextStart;
use Laravel\Ai\Streaming\Events\ToolCall as ToolCallEvent;

/**
 * laravel/ai's openai-compatible text gateway, adjusted for local servers.
 *
 * Both methods below are copies of laravel/ai v1.6.0
 * (Gateway\OpenAiCompatible\Concerns\HandlesTextStreaming::processTextStream and
 * Concerns\PerformsChatCompletionSteps::generateStreamStep), because there is no
 * smaller seam to hook. They differ from upstream only in that they:
 *
 * - forward Heartbeat ticks from the idle-aware SSE reader;
 * - recognise LM Studio's flat error frames and keep the error's detail;
 * - emit reasoning only when the requesting AiSystem's thinking level is above
 *   `off` (CodeTalkerAgent::showThinking()). StreamTranslator applies the same
 *   gate for every provider;
 * - accept a stream that ends without a finish_reason, where upstream fails the
 *   step, so a server that never sends one still completes its turn.
 *
 * Re-check the copies whenever laravel/ai is upgraded.
 */
class ReasoningOpenAiCompatibleGateway extends OpenAiCompatibleGateway
{
    use HeartbeatsIdleSseReads;

    /**
     * Stream text for a single Chat Completions step.
     *
     * Overridden only to thread the agent's showThinking() flag into
     * processTextStream(). See the class docblock.
     */
    public function generateStreamStep(
        string $invocationId,
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        ?int $timeout,
        StepContext $stepContext,
    ): Generator {
        $body = $this->buildStepBody($provider, $model, $instructions, $messages, $tools, $schema, $options, $stepContext);

        $body['stream'] = true;

        if (filled($streamOptions = $this->streamOptions($provider))) {
            $body['stream_options'] = $streamOptions;
        }

        $response = $this->withErrorHandling(
            $provider->name(),
            fn () => $this->client($provider, $timeout)
                ->withOptions(['stream' => true])
                ->withBody($this->encodeBody($body))
                ->post('chat/completions'),
        );

        $showThinking = $options?->agent instanceof CodeTalkerAgent
            ? $options->agent->showThinking()
            : true;

        return yield from $this->processTextStream($invocationId, $provider, $model, $response->getBody(), $showThinking);
    }

    /**
     * Process a Chat Completions streaming response for a single turn and yield Laravel stream events.
     */
    protected function processTextStream(
        string $invocationId,
        Provider $provider,
        string $model,
        $streamBody,
        bool $showThinking = true,
    ): Generator {
        $messageId = $this->generateEventId();
        $reasoningId = null;
        $streamStartEmitted = false;
        $textStartEmitted = false;
        $currentText = '';
        $currentReasoning = '';
        $reasoningField = 'reasoning';
        $toolCalls = [];
        $pendingToolCalls = [];
        $usage = null;
        $finishReason = null;
        $responseModel = $model;

        foreach ($this->parseServerSentEvents($streamBody) as $data) {
            // A tick, not model output: forward it and read on. Everything
            // below this line assumes $data is a decoded provider frame.
            if ($data instanceof Heartbeat) {
                yield $data->withInvocationId($invocationId);

                continue;
            }

            // OpenAI-shaped errors nest under an "error" key. LM Studio's own
            // engine-level failures (e.g. "context size exceeded") instead
            // arrive as a flat frame — {"code", "message", "type"} with no
            // "choices" — so both shapes must be recognized or the frame is
            // silently treated as a contentless delta and the detail is lost.
            $errorPayload = $data['error']
                ?? (! isset($data['choices']) && isset($data['message']) ? $data : null);

            if ($errorPayload !== null) {
                $errorPayload = is_array($errorPayload) ? $errorPayload : ['message' => (string) $errorPayload];

                $type = (string) ($errorPayload['type'] ?? $errorPayload['code'] ?? 'unknown_error');
                $detail = (string) ($errorPayload['message'] ?? json_encode($errorPayload));
                $message = $type !== 'unknown_error' && $type !== '' && ! str_contains($detail, $type)
                    ? "{$detail} ({$type})"
                    : $detail;

                yield (new Error(
                    $this->generateEventId(),
                    $type,
                    $message,
                    false,
                    time(),
                    $errorPayload,
                ))->withInvocationId($invocationId);

                return null;
            }

            $choice = $data['choices'][0] ?? null;

            if (! $choice) {
                if (isset($data['usage'])) {
                    $usage = $this->extractUsage($data);
                }

                continue;
            }

            $delta = $choice['delta'] ?? [];

            if (! $streamStartEmitted) {
                $streamStartEmitted = true;
                $responseModel = $data['model'] ?? $model;

                yield (new StreamStart(
                    $this->generateEventId(),
                    $provider->name(),
                    $data['model'] ?? $model,
                    time(),
                ))->withInvocationId($invocationId);
            }

            // LM Studio streams `reasoning_content`; some other
            // openai-compatible servers use `reasoning`. StreamTranslator maps
            // ReasoningDelta -> the browser's reasoning_block_delta.
            $reasoning = $delta['reasoning_content'] ?? $delta['reasoning'] ?? null;

            if (is_string($reasoning) && $reasoning !== '') {
                // Kept even when hidden: it is replayed to the model between
                // tool steps, which some reasoning models require.
                $reasoningField = isset($delta['reasoning_content']) ? 'reasoning_content' : 'reasoning';
                $currentReasoning .= $reasoning;

                if ($showThinking) {
                    if ($reasoningId === null) {
                        $reasoningId = $this->generateEventId();

                        yield (new ReasoningStart(
                            $this->generateEventId(),
                            $reasoningId,
                            time(),
                        ))->withInvocationId($invocationId);
                    }

                    yield (new ReasoningDelta(
                        $this->generateEventId(),
                        $reasoningId,
                        $reasoning,
                        time(),
                    ))->withInvocationId($invocationId);
                }
            }

            if ($reasoningId !== null && ((isset($delta['content']) && $delta['content'] !== '') || isset($delta['tool_calls']))) {
                yield (new ReasoningEnd(
                    $this->generateEventId(),
                    $reasoningId,
                    time(),
                ))->withInvocationId($invocationId);

                $reasoningId = null;
            }

            if (isset($delta['content']) && $delta['content'] !== '') {
                if (! $textStartEmitted) {
                    $textStartEmitted = true;

                    yield (new TextStart(
                        $this->generateEventId(),
                        $messageId,
                        time(),
                    ))->withInvocationId($invocationId);
                }

                $currentText .= $delta['content'];

                yield (new TextDelta(
                    $this->generateEventId(),
                    $messageId,
                    $delta['content'],
                    time(),
                ))->withInvocationId($invocationId);
            }

            if (isset($delta['tool_calls'])) {
                foreach ($delta['tool_calls'] as $tcDelta) {
                    $idx = $tcDelta['index'] ?? $this->inferToolCallIndex($pendingToolCalls, $tcDelta);

                    if (! isset($pendingToolCalls[$idx])) {
                        $pendingToolCalls[$idx] = [
                            'id' => $tcDelta['id'] ?? '',
                            'name' => $tcDelta['function']['name'] ?? '',
                            'arguments' => '',
                        ];

                        yield from $this->toolInputStart($invocationId, $pendingToolCalls[$idx]['id'], $pendingToolCalls[$idx]['name']);
                    }

                    if (isset($tcDelta['function']['arguments'])) {
                        $pendingToolCalls[$idx]['arguments'] .= $tcDelta['function']['arguments'];

                        yield from $this->toolInputDelta($invocationId, $pendingToolCalls[$idx]['id'], $pendingToolCalls[$idx]['name'], $tcDelta['function']['arguments']);
                    }
                }
            }

            if (isset($choice['finish_reason']) && $choice['finish_reason'] !== null) {
                $finishReason = $choice['finish_reason'];
            }

            if (isset($data['usage'])) {
                $usage = $this->extractUsage($data);
            }
        }

        if ($reasoningId !== null) {
            yield (new ReasoningEnd(
                $this->generateEventId(),
                $reasoningId,
                time(),
            ))->withInvocationId($invocationId);
        }

        if ($textStartEmitted) {
            yield (new TextEnd(
                $this->generateEventId(),
                $messageId,
                time(),
            ))->withInvocationId($invocationId);
        }

        // Some servers finish a tool turn with "stop" rather than "tool_calls".
        if (filled($pendingToolCalls) && in_array($finishReason, ['tool_calls', 'stop'], true)) {
            $toolCalls = $this->mapStreamToolCalls($pendingToolCalls);

            foreach ($toolCalls as $toolCall) {
                yield (new ToolCallEvent(
                    $this->generateEventId(),
                    $toolCall,
                    time(),
                ))->withInvocationId($invocationId);
            }
        }

        return new StepResponse(
            text: $currentText,
            toolCalls: $toolCalls,
            finishReason: $toolCalls !== []
                ? FinishReason::ToolCalls
                : $this->extractFinishReason(['finish_reason' => $finishReason ?? '']),
            usage: $usage ?? new TextUsage(0, 0),
            meta: new Meta($provider->name(), $responseModel),
            replayBlocks: $currentReasoning === '' ? [] : [['type' => 'reasoning', $reasoningField => $currentReasoning]],
        );
    }
}
