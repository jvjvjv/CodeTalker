<?php

namespace Jvjvjv\CodeTalker\Tests\Fixtures\MethodContext;

use Jvjvjv\CodeTalker\Support\ToolContext;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;

/**
 * Takes its ToolContext through shouldRegister() rather than the constructor.
 */
#[Name('method-gated')]
#[Description('Offered to user 42 only.')]
class MethodGatedTool extends Tool
{
    public function shouldRegister(ToolContext $caller): bool
    {
        return (string) $caller->userId === '42';
    }

    public function handle(Request $request): Response
    {
        return Response::text('ran');
    }
}
