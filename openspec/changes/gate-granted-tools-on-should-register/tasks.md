## 1. Tests first

- [ ] 1.1 In `tests/Feature/ChatBotToolRegistryTest.php`, add a test that a registry granting `scan-memories` to a conversation with no user id and no visitor email leaves it out of `toApiTools()` and `toLaravelAiTools()`. Verify the test fails before the registry change.
- [ ] 1.2 Add a test that the same identity-less conversation, built with `exposeAllDiscoveredTools: true`, still lists `scan-memories`. Verify it passes before and after the change.
- [ ] 1.3 Add a test that granting `scan-memories` to a conversation with a `user_id`, and separately with only a `visitor_email`, offers it. Verify both pass.
- [ ] 1.4 Add a test that `dispatch('scan-memories', …)` on the identity-less registry returns the unknown-tool error. Verify it fails before the change.
- [ ] 1.5 In `tests/Feature/ManagementServicesTest.php`, add tests that `AiPersonaManager::availableTools($systemId)` hides a granted `scan-memories` without a user id and lists it with one, and that `AiOperatorManager::availableTools($systemId)` hides it. Verify they fail before the change.

## 2. Registry change

- [ ] 2.1 In `src/Services/Mcp/ChatBotToolRegistry.php`, extend the allow-list `array_filter` to also require `! $handler instanceof Tool || $handler->eligibleForRegistration()`. Leave the include-all and empty-list paths untouched. Verify the tests from section 1 pass.
- [ ] 2.2 Give the identity-less conversations that grant `scan-memories` a `user_id`: the `registry()` helper in `ChatBotToolRegistryTest` (used by `test_to_api_tools_exposes_the_kebab_named_package_tools`) and the `registry()` helper in `tests/Feature/BridgedToolTest.php`. Verify those files pass with `vendor/bin/phpunit tests/Feature/ChatBotToolRegistryTest.php tests/Feature/BridgedToolTest.php`.
- [ ] 2.3 Confirm remote tools are unaffected: run the remote MCP tests (`vendor/bin/phpunit --filter Remote`) and verify they pass unchanged.

## 3. Documentation

- [ ] 3.1 Rewrite the `ScanMemoriesTool::shouldRegister()` docblock to say the check is consulted on the MCP transport and by the local registry for granted tools. Verify that the "is not consulted by the local chat loop" sentence is gone.
- [ ] 3.2 In `AGENTS.md` (Tool Context & Transports), replace "`shouldRegister()` applies only on the MCP transport" with the new rule: the local loop requires both the `allowed_tools` grant and `shouldRegister()`, except in the include-all listing. Verify by grep that no claim of MCP-only `shouldRegister()` remains.
- [ ] 3.3 In `README.md`, document under tool registration that a granted tool is withheld when its `shouldRegister()` returns false, that the check runs in queue workers and the console and so must read identity from `ToolContext` rather than request state, and that it runs on every registry build. Update the `scan-memories` note in the external MCP server section so it no longer implies the gate is MCP-only. Do not touch `CHANGELOG.md` or the "Migrating between versions" table.

## 4. Verification

- [ ] 4.1 Run `composer test` and verify the full suite passes.
- [ ] 4.2 Run `openspec validate gate-granted-tools-on-should-register --strict` and verify it passes.
