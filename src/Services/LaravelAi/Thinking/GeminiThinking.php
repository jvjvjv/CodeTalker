<?php

namespace Jvjvjv\CodeTalker\Services\LaravelAi\Thinking;

use Jvjvjv\CodeTalker\Enums\ThinkingLevel;
use Jvjvjv\CodeTalker\Models\AiSystem;

/**
 * Gemini takes `thinking_level` and `thinking_summaries` inside the
 * Interactions API's `generation_config`, where laravel/ai merges provider
 * options:
 *
 * - Gemini 3 Pro takes low and high, 3.1 Pro adds medium, and Flash takes
 *   minimal through high. None stops thinking entirely.
 * - Gemini 2.5 takes low through high. The Interactions API has no token
 *   budget, which was the only way to turn 2.5 Flash's thinking off. 2.5
 *   Flash-Lite does not think unless asked to, so `off` sends nothing.
 *
 * Older models have no thinking, and an unrecognised id is treated as Gemini 3
 * Pro, the narrowest current shape. Summaries are returned only when asked for.
 */
class GeminiThinking implements ThinkingMapper
{
    public function profile(AiSystem $system): ThinkingProfile
    {
        $model = $this->model($system);

        return match (true) {
            $this->isLevelModel($model) && str_contains($model, 'flash') => ThinkingProfile::effort(
                [ThinkingLevel::Minimal, ThinkingLevel::Low, ThinkingLevel::Medium, ThinkingLevel::High],
                canDisable: false,
            ),
            str_starts_with($model, 'gemini-3.1-pro') => ThinkingProfile::effort(
                [ThinkingLevel::Low, ThinkingLevel::Medium, ThinkingLevel::High],
                canDisable: false,
            ),
            str_starts_with($model, 'gemini-2.5') => ThinkingProfile::effort(
                [ThinkingLevel::Low, ThinkingLevel::Medium, ThinkingLevel::High],
                canDisable: str_contains($model, 'flash-lite'),
            ),
            $this->isLegacyModel($model) => ThinkingProfile::visibilityOnly(),
            default => ThinkingProfile::effort([ThinkingLevel::Low, ThinkingLevel::High], canDisable: false),
        };
    }

    public function options(ThinkingLevel $level, AiSystem $system, ?int $maxTokens): array
    {
        return $level === ThinkingLevel::Off
            ? []
            : ['thinking_level' => $level->value, 'thinking_summaries' => 'auto'];
    }

    private function isLevelModel(string $model): bool
    {
        return preg_match('/^gemini-[3-9]/', $model) === 1;
    }

    private function isLegacyModel(string $model): bool
    {
        return preg_match('/^gemini-(1|2\.0)/', $model) === 1;
    }

    private function model(AiSystem $system): string
    {
        return ModelId::normalize((string) $system->model, 'gemini-');
    }
}
