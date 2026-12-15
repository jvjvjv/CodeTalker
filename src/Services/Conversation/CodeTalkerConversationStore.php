<?php

namespace Jvjvjv\CodeTalker\Services\Conversation;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use LogicException;
use Jvjvjv\CodeTalker\Models\AiConversation;
use Jvjvjv\CodeTalker\Models\AiConversationMessage;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Exceptions\ApprovalMismatchException;
use Laravel\Ai\Files\File;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Throwable;

/**
 * laravel/ai's conversation store, backed by this package's tables.
 *
 * Bound over the framework default so an agent resumed onto a conversation
 * replays Code Talker's own history — including tool calls, tool results, and
 * attachments, none of which a transcript rebuilt from message text can carry.
 *
 * Two deliberate departures from the framework's store:
 *
 * - Conversation ids are this package's integer keys cast to string. The
 *   contract only ever round-trips the value, so the difference is invisible.
 * - `system` rows are excluded from replayed history. They hold the generated
 *   system prompt, which reaches the agent as instructions rather than as a
 *   turn; replaying one would duplicate it into the transcript. Upstream has no
 *   system role to contend with, so this rule is ours alone.
 */
class CodeTalkerConversationStore implements ConversationStore
{
    /**
     * Conversations belong to a user, so any other kind of participant has
     * none. The agent is ignored: none is recorded per conversation.
     */
    public function latestConversationId(string $participantType, string|int $participantId, string $agent): ?string
    {
        if (!$this->isUserType($participantType)) {
            return null;
        }

        $id = AiConversation::query()
            ->where('user_id', $participantId)
            ->orderByDesc('updated_at')
            ->value('id');

        return $id !== null ? (string) $id : null;
    }

    /**
     * Not supported: this package's conversations require an AiSystem (and
     * usually an AiPersona) that the contract gives no way to supply.
     *
     * The framework calls this only when an agent has a participant but no
     * current conversation. The package never takes that path — it always
     * resumes an existing conversation — so reaching here means a host asked an
     * agent to remember a conversation it never opened.
     *
     * @throws LogicException always
     */
    public function storeConversation(
        ?string $participantType,
        string|int|null $participantId,
        string $title,
        ?string $id = null,
    ): string {
        throw new LogicException(
            'Code Talker conversations cannot be created from a conversation store, because they '
            . 'require an AiSystem. Open one with AiPersonaConversationService::startConversation() '
            . '(or create an AiConversation directly), then resume the agent onto it with '
            . 'continue() or withStoredConversation().'
        );
    }

    public function storeUserMessage(
        string $conversationId,
        ?string $participantType,
        string|int|null $participantId,
        string $agent,
        UserMessage $message,
    ): string {
        return (string) AiConversationMessage::create([
            'ai_conversation_id' => $conversationId,
            'user_id' => $this->userIdFor($participantType, $participantId),
            'role' => 'user',
            'agent' => $agent,
            'content' => $message->content,
            'attachments' => $message->attachments->toArray(),
        ])->id;
    }

    /**
     * A failed run is stored as far as it got. The exception's text is left
     * out: it can carry request detail, and the caller receives it anyway.
     */
    public function storeAssistantMessage(
        string $conversationId,
        ?string $participantType,
        string|int|null $participantId,
        AgentPrompt $prompt,
        AgentResponse $response,
        ?Throwable $exception = null,
    ): ?string {
        return (string) AiConversationMessage::create([
            'ai_conversation_id' => $conversationId,
            'user_id' => $this->userIdFor($participantType, $participantId),
            'role' => 'assistant',
            'agent' => $prompt->agent::class,
            'content' => $response->text,
            'tool_calls' => $response->toolCalls->values()->toArray(),
            'tool_results' => $response->toolResults->values()->toArray(),
            'usage' => $response->usage?->toArray(),
            'metadata' => $response->meta?->toArray(),
        ])->id;
    }

    /**
     * Not supported: no tool this package builds asks for approval, so no turn
     * is ever stored paused.
     *
     * @throws ApprovalMismatchException always
     */
    public function storeApprovalResults(string $conversationId, array $toolResults): void
    {
        throw new ApprovalMismatchException('Code Talker conversations do not store turns paused for tool approval.', collect());
    }

    /**
     * @return Collection<int, Message>
     */
    public function getLatestConversationMessages(string $conversationId, int $limit): Collection
    {
        return AiConversationMessage::query()
            ->where('ai_conversation_id', $conversationId)
            // The system prompt is passed as instructions, not replayed as a turn.
            ->where('role', '!=', 'system')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values()
            ->flatMap(fn (AiConversationMessage $record): array => $this->toMessages($record));
    }

    /**
     * The key to store in `user_id`, which only ever refers to the host's user
     * model. Another model's key would name an unrelated user.
     *
     * @throws InvalidArgumentException when the participant is not a user
     */
    private function userIdFor(?string $participantType, string|int|null $participantId): string|int|null
    {
        if ($participantType !== null && !$this->isUserType($participantType)) {
            throw new InvalidArgumentException(
                "Code Talker conversations belong to the configured user model; [{$participantType}] cannot take part in one."
            );
        }

        return $participantId;
    }

    /**
     * Whether a participant type (a class name or its morph alias) is the
     * host's user model.
     */
    private function isUserType(string $participantType): bool
    {
        return is_a(
            Relation::getMorphedModel($participantType) ?? $participantType,
            (string) config('code-talker.user_model'),
            true,
        );
    }

    /**
     * One stored row can expand into two messages: an assistant turn that called
     * tools becomes the call plus its results.
     *
     * @return array<int, Message>
     */
    private function toMessages(AiConversationMessage $record): array
    {
        $content = (string) $record->content;

        if ($record->role === 'user') {
            $attachments = $this->rehydrateAttachments($record->attachments);

            return $attachments->isNotEmpty()
                ? [new UserMessage($content, $attachments)]
                : [new Message('user', $content)];
        }

        [$toolCalls, $toolResults] = $this->matchedToolActivity(
            collect($record->tool_calls ?? [])->values(),
            collect($record->tool_results ?? [])->values(),
        );

        if ($toolCalls->isEmpty()) {
            // Providers reject an empty assistant turn, which a cut-off
            // reasoning-only turn can leave behind.
            return filled($content) ? [new AssistantMessage($content)] : [];
        }

        $messages = [
            new AssistantMessage('', $toolCalls->map(ToolCall::fromArray(...))),
            new ToolResultMessage($toolResults->map(ToolResult::fromArray(...))),
        ];

        if (filled($content)) {
            $messages[] = new AssistantMessage($content);
        }

        return $messages;
    }

    /**
     * Keep only the tool calls that have a recorded result, and the results
     * that answer a kept call.
     *
     * A turn cut short between two tool results is persisted as it happened —
     * every call, but not every result. Replaying the unanswered call would
     * leave the provider waiting for a result that never comes, and it rejects
     * every later turn of the conversation for it.
     *
     * @param Collection<int, mixed> $toolCalls
     * @param Collection<int, mixed> $toolResults
     * @return array{0: Collection<int, array<string, mixed>>, 1: Collection<int, array<string, mixed>>}
     */
    private function matchedToolActivity(Collection $toolCalls, Collection $toolResults): array
    {
        $idOf = static fn (mixed $entry): ?string => is_array($entry) && isset($entry['id'])
            ? (string) $entry['id']
            : null;

        $answered = $toolResults->map($idOf)->reject(static fn (?string $id): bool => $id === null)->flip();
        $toolCalls = $toolCalls
            ->filter(static fn (mixed $call): bool => ($id = $idOf($call)) !== null && $answered->has($id))
            ->values();

        $called = $toolCalls->map($idOf)->flip();
        $toolResults = $toolResults
            ->filter(static fn (mixed $result): bool => ($id = $idOf($result)) !== null && $called->has($id))
            ->values();

        return [$toolCalls, $toolResults];
    }

    /**
     * @param array<int, mixed>|null $attachments
     * @return Collection<int, File>
     */
    private function rehydrateAttachments(?array $attachments): Collection
    {
        if ($attachments === null || $attachments === []) {
            return collect();
        }

        if (!array_is_list($attachments)) {
            throw new InvalidArgumentException('Stored conversation attachments must be a JSON array.');
        }

        return collect($attachments)
            ->map(static function (mixed $attachment) {
                if (!is_array($attachment)) {
                    throw new InvalidArgumentException('Stored conversation attachment entries must be objects.');
                }

                return File::fromArray($attachment);
            })
            ->filter()
            ->values();
    }
}
