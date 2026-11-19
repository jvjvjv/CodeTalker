## Why

A tool that implements `shouldRegister()` is consulted only on the external MCP transport. In the local chat loop and in operator runs, a tool named in `allowed_tools` is offered to the model even when its own `shouldRegister()` says it should not be. A host that writes a permission or identity check into `shouldRegister()` reasonably expects it to apply wherever the tool is offered. Today it applies on one transport and is silently ignored on the other two.

## What Changes

- **BREAKING** A granted local tool whose `shouldRegister()` returns false is now withheld from the conversation: it is absent from the tool list sent to the model, and dispatching it by name reports an unknown tool. This applies to persona turns, operator runs, and any host registry built on `ChatBotToolRegistry`.
- The "expose all discovered tools" listing is unchanged. It still lists every discovered tool, whatever its `shouldRegister()` says, so an administrator can grant a tool they could not use themselves.
- Remote MCP tools are unaffected. Their visibility is still governed by the grant, the server's enabled flag, and the remote MCP master switch.
- `scan-memories` (whose `shouldRegister()` requires a user identity) is now withheld from conversations with no user id and no visitor email, which includes every operator run. It previously returned an empty result there.
- The persona and operator tool pickers, when scoped to one AI system, now hide a granted tool whose `shouldRegister()` fails for the context the listing is built with (the supplied user id for personas; no identity for operators).
- Documentation that says `shouldRegister()` applies only on the MCP transport is corrected: the `ScanMemoriesTool` docblock, the README's tool sections, and `AGENTS.md`.

## Capabilities

### New Capabilities
- `chat-tool-registration`: Which discovered tools a conversation's tool registry offers to the model, how the `allowed_tools` grant and a tool's own `shouldRegister()` combine, and how the admin "include all" listing differs.

### Modified Capabilities
<!-- None. Existing tool specs (`http-request-tool`, `temporal-information-tool`, `remote-mcp-tools`) state that tools are gated by `allowed_tools`; that remains true, and those tools either do not implement `shouldRegister()` or are remote. -->

## Impact

- **Code:** `src/Services/Mcp/ChatBotToolRegistry.php` (constructor, granted-tools path only); `src/Services/Mcp/Tools/ChatBot/ScanMemoriesTool.php` (docblock).
- **Callers whose tool lists change:** `AiPersonaConversationService::toolsFor()`, `AiOperatorRunner::toolsFor()`, `AiPersonaManager::availableTools()` and `AiOperatorManager::availableTools()` when scoped to a system, and host-app registries that construct `ChatBotToolRegistry` with an allow-list.
- **Host apps:** a `shouldRegister()` is now evaluated wherever the registry is built, including queue workers and the console. A check that depends on request-scoped state, such as the authenticated user of the current HTTP request, evaluates differently there and can hide the tool from everyone. Hosts must read identity from the injected `ToolContext` and check it directly before upgrading.
- **Tests:** existing tests that grant `scan-memories` to an identity-less conversation must give that conversation a user id.
- **Docs:** README (tool registration, external MCP server notes), `AGENTS.md` (Tool Context & Transports). No CHANGELOG edit: that happens in the release commit.
