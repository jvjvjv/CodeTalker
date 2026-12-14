<?php

namespace Jvjvjv\CodeTalker\Services\LaravelAi;

use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\RemembersConversations as RemembersConversationsContract;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * Generic laravel/ai agent configured at runtime from an AiSystem record.
 *
 * One class serves every AiSystem: laravel/ai resolves provider, model, and
 * generation options from same-named instance methods before falling back to
 * class attributes, so all per-system values are plain constructor state.
 * Build instances via AgentFactory, not directly.
 */
class CodeTalkerAgent implements Agent, HasProviderOptions, HasTools, RemembersConversationsContract
{
    use Promptable;

    // The trait's messages() reads stored history; this class needs it combined
    // with the in-turn messages append() adds, so it is aliased rather than used
    // directly. A class-defined method silently wins over a trait one, so
    // without the alias the stored history would never be read at all.
    use RemembersConversations {
        messages as private storedMessages;
        forParticipant as private startForParticipant;
        continue as private continueConversation;
        continueLastConversation as private continueLatestConversation;
    }

    /**
     * The conversation whose stored history is replayed, kept apart from the
     * trait's own conversation id. See withStoredConversation().
     */
    private ?string $replayedConversationId = null;

    /**
     * @param array<int, Message> $messages
     * @param array<int, object> $tools
     * @param array<string, mixed> $providerOptions
     */
    public function __construct(
        protected string $providerName,
        protected string|Stringable $instructions = '',
        protected array $messages = [],
        protected array $tools = [],
        protected ?string $model = null,
        protected ?int $maxTokens = null,
        protected ?float $temperature = null,
        protected int $maxSteps = 6,
        protected int $timeout = 60,
        protected array $providerOptions = [],
        protected bool $showThinking = true,
    ) {
    }

    /**
     * Whether reasoning/"thinking" output should be surfaced to the caller:
     * true only when the system's thinking level is above `off`.
     *
     * Deliberately not part of providerOptions() — that array is merged
     * straight into the outgoing HTTP request body, and this is read
     * out-of-band by ReasoningOpenAiCompatibleGateway via the agent instance.
     */
    public function showThinking(): bool
    {
        return $this->showThinking;
    }

    public function instructions(): Stringable|string
    {
        return $this->instructions;
    }

    /**
     * Stored history first, then anything appended within this turn.
     *
     * @return array<int, Message>
     */
    public function messages(): iterable
    {
        $stored = $this->replayedConversationId !== null
            ? app(ConversationStore::class)->getLatestConversationMessages(
                $this->replayedConversationId,
                $this->maxConversationMessages(),
            )->all()
            : $this->storedMessages();

        return [...$stored, ...$this->messages];
    }

    /**
     * Replay a stored conversation's history without arming the framework's
     * remembering middleware.
     *
     * That middleware persists a turn whenever the agent has a participant or a
     * current conversation, from a `then()` callback that fires after the
     * stream is fully consumed — which never happens when the turn runner
     * breaks out early on a client abort or the duration guard. So this package
     * reads history through the store and keeps writing through TurnRecorder,
     * which persists partial turns too. The id is therefore held outside the
     * trait: currentConversation() stays null, or every turn would be written
     * twice.
     *
     * Hosts wanting the framework's behaviour instead can call continue(). The
     * two replace each other: whichever is called last decides.
     */
    public function withStoredConversation(string $conversationId): static
    {
        $this->replayedConversationId = $conversationId;
        $this->conversationId = null;
        $this->conversationUser = null;

        return $this;
    }

    // forUser() and continueOrStart() go through these, so all five of the
    // framework's ways to choose a conversation end a replay.

    public function forParticipant(object $participant): static
    {
        $this->replayedConversationId = null;

        return $this->startForParticipant($participant);
    }

    public function continue(string $conversationId, ?object $as = null): static
    {
        $this->replayedConversationId = null;

        return $this->continueConversation($conversationId, $as);
    }

    public function continueLastConversation(object $as): static
    {
        $this->replayedConversationId = null;

        return $this->continueLatestConversation($as);
    }

    /**
     * @return array<int, object>
     */
    public function tools(): iterable
    {
        return $this->tools;
    }

    /**
     * Append prior-turn messages, e.g. when continuing after a length stop.
     */
    public function append(Message ...$messages): self
    {
        array_push($this->messages, ...$messages);

        return $this;
    }

    public function provider(): string
    {
        return $this->providerName;
    }

    public function model(): ?string
    {
        return $this->model;
    }

    public function maxTokens(): ?int
    {
        return $this->maxTokens;
    }

    public function temperature(): ?float
    {
        // claude-opus-4-7 rejects explicit temperature values.
        if ($this->model === 'claude-opus-4-7') {
            return null;
        }

        return $this->temperature;
    }

    public function maxSteps(): int
    {
        return $this->maxSteps;
    }

    public function timeout(): int
    {
        return $this->timeout;
    }

    /**
     * @return array<string, mixed>
     */
    public function providerOptions(Lab|string $provider): array
    {
        return $this->providerOptions;
    }
}
