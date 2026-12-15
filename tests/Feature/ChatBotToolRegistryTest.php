<?php

namespace Jvjvjv\CodeTalker\Tests\Feature;

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Http;
use Jvjvjv\CodeTalker\CodeTalkerServiceProvider;
use Jvjvjv\CodeTalker\Models\AiConversation;
use Jvjvjv\CodeTalker\Services\Mcp\ChatBotToolRegistry;
use Jvjvjv\CodeTalker\Tests\TestCase;

class ChatBotToolRegistryTest extends TestCase
{
    private const CONTEXT_AWARE_DIRECTORY = __DIR__ . '/../Fixtures/ContextAware';

    private const METHOD_CONTEXT_DIRECTORY = __DIR__ . '/../Fixtures/MethodContext';

    protected function tearDown(): void
    {
        $property = new \ReflectionProperty(CodeTalkerServiceProvider::class, 'toolDirectories');
        $directories = $property->getValue();
        unset($directories[self::CONTEXT_AWARE_DIRECTORY], $directories[self::METHOD_CONTEXT_DIRECTORY]);
        $property->setValue(null, $directories);

        parent::tearDown();
    }

    private function registry(?array $allowedTools): ChatBotToolRegistry
    {
        // A user id, so scan-memories passes its shouldRegister() identity check.
        $conversation = new AiConversation(['feature' => 'persona:test', 'user_id' => 1]);

        return new ChatBotToolRegistry($conversation, $allowedTools);
    }

    public function test_to_api_tools_exposes_the_kebab_named_package_tools(): void
    {
        $tools = $this->registry(['fetch-web-page', 'http-request', 'get-temporal-information', 'search-web', 'scan-memories'])->toApiTools();

        $byName = collect($tools)->keyBy('name');

        $this->assertEqualsCanonicalizing(
            ['fetch-web-page', 'http-request', 'get-temporal-information', 'search-web', 'scan-memories'],
            $byName->keys()->all(),
        );

        foreach ($tools as $tool) {
            $this->assertArrayHasKey('name', $tool);
            $this->assertArrayHasKey('description', $tool);
            $this->assertNotSame('', $tool['description']);
            $this->assertArrayHasKey('input_schema', $tool);
            $this->assertSame('object', $tool['input_schema']['type']);
        }

        $this->assertArrayHasKey('url', $byName['fetch-web-page']['input_schema']['properties']);
        $this->assertArrayHasKey('query', $byName['search-web']['input_schema']['properties']);
        $this->assertArrayHasKey('topics', $byName['scan-memories']['input_schema']['properties']);
        $this->assertArrayHasKey('request_policy', $byName['http-request']['input_schema']['properties']);
        $this->assertArrayHasKey('timezone', $byName['get-temporal-information']['input_schema']['properties']);
    }

    /**
     * Tool discovery walks the ChatBot tools directory recursively, so any
     * collaborator class added in a subdirectory is visited too. This pins the
     * discovered tool set so a helper that accidentally extends Tool (or
     * implements the legacy contract) shows up here rather than in production.
     */
    public function test_discovery_finds_exactly_the_package_tools(): void
    {
        $conversation = new AiConversation(['feature' => 'persona:test']);

        $registry = new ChatBotToolRegistry(
            $conversation,
            allowedToolNames: null,
            exposeAllDiscoveredTools: true,
        );

        $this->assertEqualsCanonicalizing(
            ['fetch-web-page', 'http-request', 'get-temporal-information', 'search-web', 'scan-memories'],
            array_column($registry->toApiTools(), 'name'),
        );
    }

    public function test_allowed_tools_filters_the_exposed_tools(): void
    {
        $tools = $this->registry(['fetch-web-page'])->toApiTools();

        $this->assertSame(['fetch-web-page'], array_column($tools, 'name'));
    }

    public function test_null_or_empty_allowed_tools_exposes_nothing(): void
    {
        $this->assertSame([], $this->registry(null)->toApiTools());
        $this->assertSame([], $this->registry([])->toApiTools());
    }

    public function test_dispatch_returns_the_normalized_array_the_loop_consumes(): void
    {
        Http::fake([
            'https://example.com/page' => Http::response(
                '<html><head><title>Hi</title></head><body><p>Body text.</p></body></html>',
                200,
                ['Content-Type' => 'text/html; charset=UTF-8'],
            ),
        ]);

        $result = $this->registry(['fetch-web-page'])->dispatch('fetch-web-page', [
            'url' => 'https://example.com/page',
        ]);

        $this->assertSame('https://example.com/page', $result['url']);
        $this->assertSame('Hi', $result['title']);
        $this->assertStringContainsString('Body text.', $result['content']);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function registryFor(array $attributes, bool $exposeAll = false): ChatBotToolRegistry
    {
        $conversation = new AiConversation(array_merge(['feature' => 'persona:test'], $attributes));

        return new ChatBotToolRegistry(
            $conversation,
            $exposeAll ? null : ['scan-memories', 'fetch-web-page'],
            exposeAllDiscoveredTools: $exposeAll,
        );
    }

    public function test_a_granted_tool_whose_should_register_fails_is_withheld(): void
    {
        $registry = $this->registryFor([]);

        $this->assertSame(['fetch-web-page'], array_column($registry->toApiTools(), 'name'));
        $this->assertSame(
            ['fetch-web-page'],
            array_map(static fn ($tool): string => $tool->name(), $registry->toLaravelAiTools()),
        );
    }

    public function test_the_include_all_listing_ignores_should_register(): void
    {
        $names = array_column($this->registryFor([], exposeAll: true)->toApiTools(), 'name');

        $this->assertContains('scan-memories', $names);
    }

    public function test_a_granted_tool_whose_should_register_passes_is_offered(): void
    {
        foreach ([['user_id' => 7], ['visitor_email' => 'visitor@example.com']] as $identity) {
            $names = array_column($this->registryFor($identity)->toApiTools(), 'name');

            $this->assertEqualsCanonicalizing(['scan-memories', 'fetch-web-page'], $names);
        }
    }

    public function test_a_withheld_tool_cannot_be_dispatched(): void
    {
        $result = $this->registryFor([])->dispatch('scan-memories', ['topics' => ['php']]);

        $this->assertSame(['error' => 'Unknown tool: scan-memories'], $result);
    }

    /**
     * The container's default ToolContext describes the signed-in user, who in
     * an operator run or a queued turn is not who the run is for.
     */
    public function test_a_tool_context_injected_into_should_register_is_the_runs_own(): void
    {
        CodeTalkerServiceProvider::addToolDirectory(
            self::METHOD_CONTEXT_DIRECTORY,
            'Jvjvjv\\CodeTalker\\Tests\\Fixtures\\MethodContext\\',
        );

        $offered = static fn (?int $userId): array => array_column((new ChatBotToolRegistry(
            new AiConversation(['feature' => 'persona:test', 'user_id' => $userId]),
            ['method-gated'],
        ))->toApiTools(), 'name');

        $this->assertSame(['method-gated'], $offered(42));

        $this->actingAs((new User())->forceFill(['id' => 42]));

        $this->assertSame([], $offered(null));
        $this->assertSame([], $offered(7));
    }

    public function test_dispatch_reports_unknown_tools(): void
    {
        $result = $this->registry(['fetch-web-page'])->dispatch('does-not-exist', []);

        $this->assertSame('Unknown tool: does-not-exist', $result['error']);
    }

    /**
     * makeWith() overrides match by parameter name, so a tool whose
     * ToolContext is not called `$context` used to get the container's
     * default — the MCP transport's context, with no conversation.
     */
    public function test_a_tool_context_parameter_with_any_name_receives_the_conversation(): void
    {
        CodeTalkerServiceProvider::addToolDirectory(
            self::CONTEXT_AWARE_DIRECTORY,
            'Jvjvjv\\CodeTalker\\Tests\\Fixtures\\ContextAware\\',
        );

        $conversation = new AiConversation(['feature' => 'persona:test']);
        $conversation->id = 4242;
        $conversation->user_id = 7;

        $result = (new ChatBotToolRegistry($conversation, ['report-context']))->dispatch('report-context', []);

        $this->assertSame(['conversation_id' => 4242, 'user_id' => 7], $result);
    }
}
