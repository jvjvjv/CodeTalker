## Context

`ChatBotToolRegistry::__construct()` has three paths after discovery: expose everything (`$exposeAllDiscoveredTools`), expose nothing (null/empty allow-list), and filter by allow-list. Only the last one is what a conversation actually gets. It is used by `AiPersonaConversationService::toolsFor()`, `AiOperatorRunner::toolsFor()`, host registries, and the two management pickers when scoped to a system.

laravel/mcp already defines the check: `Primitive::eligibleForRegistration()` calls `shouldRegister()` through the container when the method exists, and returns true otherwise. `CodeTalkerServer` gets this for free when listing tools. The local registry never calls it.

Discovery passes the conversation's `ToolContext` to every constructor parameter typed `ToolContext`, so by the time the registry filters, each tool already holds the identity it would run under. `shouldRegister()` can read it.

## Goals / Non-Goals

**Goals:**
- One definition of "is this tool available here", shared by the MCP transport and the local loop.
- Keep the include-all admin listing complete.

**Non-Goals:**
- Applying any registration check to remote MCP tools.
- Catching or reinterpreting exceptions thrown by a host's `shouldRegister()`.
- Changing the legacy `AiToolHandlerContract` path. Those handlers have no `shouldRegister()` and are always eligible.

## Decisions

**Filter inside the existing allow-list `array_filter`, not as a second pass.**

```php
$granted = array_filter(
    $handlers,
    static fn (object $handler, string $name): bool => isset($allowedLookup[$name])
        && (! $handler instanceof Tool || $handler->eligibleForRegistration()),
    ARRAY_FILTER_USE_BOTH,
);
```

The `isset` short-circuit means `shouldRegister()` runs only for granted tools. An ungranted tool's check (which may hit the database or a gate) never runs. A separate pass over all handlers would evaluate checks for tools that could never be offered anyway.

**Call `eligibleForRegistration()`, not `shouldRegister()` directly.** It is laravel/mcp's public entry point. It handles the method-absent case and resolves any `shouldRegister()` parameters through the container, as the MCP transport does. If we called `shouldRegister()` ourselves, the two transports could drift as soon as a tool declared an injected parameter.

**Do not filter on the include-all path.** That path serves the admin picker's "show everything" mode, which exists so an administrator can grant tools. If it applied the checks under the admin's own context, the admin would be unable to grant any tool whose check they fail, e.g. one gated to a role the admin lacks, or `scan-memories` when no user id is passed.

**Remote tools stay out of the check by type, not by name.** `RemoteToolHandler` is not a `Tool`, so the `instanceof Tool` guard already passes it through. `withRemoteHandlers()` runs after the filter and is untouched.

**Let a throwing `shouldRegister()` propagate.** This matches the MCP transport, where laravel/mcp does not catch it either. A failing check then fails loudly when the registry is built (a turn error for a chat turn), instead of becoming a silent hide or a silent grant. Treating a throw as false would hide the tool with no signal. Treating it as true would grant the tool despite the check.

## Risks / Trade-offs

- **Host checks that depend on request-scoped state** (the current HTTP request's authenticated user, session, route) evaluate differently in a queue worker or the console, and may hide a tool from everyone. → The README and the proposal's Impact both tell hosts to read identity from the injected `ToolContext`. This is a behavior change for hosts, flagged as breaking.
- **Checks now run on every registry build**: every chat turn, every operator run, and every scoped admin listing. → Only granted tools are checked, so an expensive check costs at most one evaluation per build. A host check that queries should stay cheap. The README notes this.
- **The persona picker's scoped list depends on the supplied user id.** A granted tool whose check that admin fails disappears from the list. → Accepted. The include-all mode still shows it, and the scoped list now matches what that user would actually be offered.
- **`scan-memories` disappears from operator runs and anonymous conversations.** → This is the intended behavior. It could only ever return an empty result there, and memory analysis never applies to operator runs.

## Migration Plan

Ships in the next minor release. There is no schema or config change. Hosts with tools that implement `shouldRegister()` must confirm before upgrading that each check reads identity from `ToolContext` rather than request state. Rollback is reverting the registry change. Nothing persisted depends on it.
