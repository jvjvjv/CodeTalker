# chat-tool-registration Specification

## Purpose
Defines which discovered tools a conversation offers to the model: how the `allowed_tools` grant and a tool's own registration check combine, and how the administrative "include all" listing differs from what a conversation is offered.
## Requirements

### Requirement: A granted local tool that declines registration is withheld
When the registry is built from an allow-list, a local tool SHALL be offered only if its name is in the allow-list **and** its `shouldRegister()` check passes for the conversation's tool context. A tool that does not implement `shouldRegister()` SHALL be treated as passing. A withheld tool SHALL be absent from the tool list sent to the model and SHALL NOT be dispatchable by name. Dispatching it SHALL return the same unknown-tool result as a name that was never granted.

#### Scenario: Granted tool whose check fails is left out of the model's tool list
- **WHEN** a registry is built with an allow-list naming a local tool whose `shouldRegister()` returns false for the conversation
- **THEN** that tool does not appear in the registry's API tool list
- **AND** it does not appear in the registry's laravel/ai tool list

#### Scenario: Granted tool whose check passes is offered
- **WHEN** a registry is built with an allow-list naming a local tool whose `shouldRegister()` returns true for the conversation
- **THEN** that tool appears in both the API tool list and the laravel/ai tool list

#### Scenario: Withheld tool cannot be dispatched
- **WHEN** the model calls a granted tool that was withheld because its `shouldRegister()` returned false
- **THEN** dispatch returns an unknown-tool error and the tool's handler is not invoked

#### Scenario: Tool without a registration check is unaffected
- **WHEN** a registry is built with an allow-list naming a local tool that does not implement `shouldRegister()`
- **THEN** that tool is offered exactly as before

#### Scenario: Memory tool is withheld from an identity-less conversation
- **WHEN** `scan-memories` is granted and the conversation has neither a user id nor a visitor email
- **THEN** `scan-memories` is not offered to the model

#### Scenario: Memory tool is offered to an identified conversation
- **WHEN** `scan-memories` is granted and the conversation has a user id or a visitor email
- **THEN** `scan-memories` is offered to the model

### Requirement: The include-all listing ignores registration checks
When the registry is built to expose every discovered tool, it SHALL list every discovered local tool regardless of its `shouldRegister()` result, so an administrator can grant a tool whose check they would not themselves pass.

#### Scenario: Include-all lists a tool whose check fails
- **WHEN** a registry is built to expose all discovered tools for a context in which a tool's `shouldRegister()` returns false
- **THEN** that tool still appears in the registry's tool list

#### Scenario: Admin picker in include-all mode is unchanged
- **WHEN** a persona or operator tool picker is requested with include-all set
- **THEN** it lists every discovered tool, including `scan-memories`, whether or not a user id is supplied

### Requirement: Scoped tool pickers reflect what the conversation would be offered
A persona or operator tool picker scoped to one AI system SHALL list the tools that system's allow-list grants **and** that pass their registration check for the context the picker is built with. For a persona picker, that context SHALL carry the supplied user id. For an operator picker, it SHALL carry no identity, matching an operator run.

#### Scenario: Persona picker without a user id hides the memory tool
- **WHEN** a persona tool picker is scoped to a system whose allow-list grants `scan-memories` and no user id is supplied
- **THEN** `scan-memories` is not listed

#### Scenario: Persona picker with a user id shows the memory tool
- **WHEN** a persona tool picker is scoped to a system whose allow-list grants `scan-memories` and a user id is supplied
- **THEN** `scan-memories` is listed

#### Scenario: Operator picker hides the memory tool
- **WHEN** an operator tool picker is scoped to a system whose allow-list grants `scan-memories`
- **THEN** `scan-memories` is not listed

### Requirement: Remote tools are not subject to local registration checks
Remote MCP tools SHALL continue to be offered according to the grant, the server's enabled state, and the remote MCP master switch alone. Applying local registration checks SHALL NOT add, remove, or reorder remote tools.

#### Scenario: Granted remote tool is still offered
- **WHEN** a registry is built with an allow-list naming an exposable remote tool from an enabled server
- **THEN** the remote tool is offered exactly as it was before this change
