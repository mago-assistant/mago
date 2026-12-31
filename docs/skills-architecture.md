# Skills Architecture

> **Status:** Draft — `MagoAssistant_Mago` v1.0.0
> **Last updated:** 2026-09-07

## Table of Contents

1. [What is a Skill](#what-is-a-skill)
2. [Architecture](#architecture)
3. [Built-in Skills](#built-in-skills)
4. [Slash Commands](#slash-commands)
5. [ACL & Permissions](#acl--permissions)
6. [Building Custom Skills](#building-custom-skills)
7. [Examples](#examples)
8. [MCP Compatibility](#mcp-compatibility)
9. [Configuration](#configuration)
10. [Data & Privacy](#data--privacy)

---

## What is a Skill

A **Skill** is a self-contained capability that Mago Assistant can invoke during a conversation. Skills give the AI access to Magento data and actions — reading sales figures, updating CMS content, generating product descriptions — while enforcing ACL permissions and requiring user confirmation for write operations.

### Skill vs Tool

In the current codebase, skills are implemented as **Tools** (`ToolInterface`). The terms are used interchangeably, but there is a conceptual distinction:

| | Tool | Skill |
|---|---|---|
| **Scope** | Single atomic operation | Can group multiple tools under one domain |
| **Example** | `config_reader` — reads a config path | "Store Configuration" — reads + writes config |
| **Granularity** | Fine-grained, one action | Coarse-grained, a capability area |
| **User perspective** | Implementation detail | Something the assistant "can do" |

In practice, a skill maps to one or more tools registered in the `ToolRegistry`. Third-party developers register tools; the assistant surfaces them as skills to the admin user.

---

## Architecture

### Core Interfaces

#### `ToolInterface`

```
MagoAssistant\Mago\Api\Tool\ToolInterface
```

Every tool implements this contract:

```php
interface ToolInterface
{
    public function getName(): string;
    public function getDescription(): string;
    public function getParameterSchema(): array;
    public function execute(array $params): array;
    public function isReadOnly(): bool;
    public function isReadOnlyAction(array $input): bool;
    public function getInstructions(): string;
    public function getMagentoAcl(array $input = []): string;
}
```

| Method | Purpose |
|--------|---------|
| `getName()` | Unique identifier, e.g. `sales_data` |
| `getDescription()` | Short description sent to the LLM with every request so it knows the tool exists |
| `getParameterSchema()` | JSON Schema defining accepted parameters |
| `execute(array $params)` | Runs the tool logic against Magento, returns structured data |
| `isReadOnly()` | `true` = all actions are read-only; `false` = tool has at least one write action |
| `isReadOnlyAction(array $input)` | Checks if a specific invocation is read-only based on input parameters. For tools with mixed read/write sub-actions (e.g. `cms_data`), this checks the actual action. |
| `getInstructions()` | Detailed usage instructions injected only when the tool is invoked (JIT). Keeps the base prompt lean. |
| `getMagentoAcl(array $input)` | Native Magento ACL resource for a specific invocation (e.g. `Magento_Backend::cache` for a cache `status` read, `Magento_Backend::flush_cache_storage` for `flush`). Mixed tools return the resource matching the action in `$input`; empty or unknown input must resolve to the most restrictive resource (fail closed). Checked in addition to the assistant skill permissions. A tool that touches no Magento data returns `Acl::MAGO_PER_USER` instead; an empty string is refused for everyone (see [Access control](#acl--permissions)). |

#### Just-in-Time Instructions

Tool descriptions (`getDescription()`) are sent with every request so the LLM knows which tools exist. Detailed instructions — edge cases, formatting rules, domain-specific guidance — go in `getInstructions()` instead.

The `ChatService` injects a tool's instructions into the conversation **only when that tool is actually called** (once per tool per conversation). This keeps the base prompt lean regardless of how many tools are registered.

```
Request 1:  system prompt + 20 tool descriptions (short)     → LLM picks sales_data
Request 2:  + sales_data instructions (detailed)             → LLM executes with full context
            + sales_data result
```

**For tool authors:** Keep `getDescription()` under ~100 tokens — just enough for the LLM to know when to pick the tool. Put formatting rules, edge cases, and domain knowledge in `getInstructions()`.

For `AbstractSkill`-based tools, override `getBaseInstructions()` for skill-level instructions. Individual actions implement `getInstructions()` via `ActionInterface`. The `AbstractSkill` aggregates both automatically.

#### `ToolRegistry`

```
MagoAssistant\Mago\Service\Tool\ToolRegistry
```

Central registry that collects all tools via DI injection:

```php
class ToolRegistry
{
    public function __construct(?PermissionChecker $permissionChecker = null, array $tools = []); // ToolInterface[] injected via di.xml
    public function getEnabledTools(?int $adminUserId = null): array;              // Tools the admin may invoke
    public function getToolDefinitions(?int $adminUserId = null): array;           // Specs for the AI provider, as the admin may use them
    public function getToolDefinition(ToolInterface $tool, ?int $adminUserId): array; // One spec, narrowed to the admin's grant
    public function getTool(string $name, ?int $adminUserId = null): ?ToolInterface; // Retrieve by name (enabled tools only)
    public function isCallAllowed(ToolInterface $tool, array $input, ?int $adminUserId): bool;
    public function hasWriteAccess(ToolInterface $tool, ?int $adminUserId): bool;
}
```

Parameter schemas and the derived read-only action lists are memoized per tool for the lifetime of the registry (one request), so a tool's `getParameterSchema()` is built once no matter how often the registry consults it.

#### `IrreversibleActionInterface` / `IrreversibleToolInterface`

A write that has no reverse (a delete, an order cancellation, a refund) implements
`MagoAssistant\Mago\Api\Skill\IrreversibleActionInterface` instead of the plain
`ActionInterface`. Its one extra method, `getImpacts(array $params, int $adminUserId): string[]`,
describes what the call will do to the store in plain words, one consequence per line, reading
the current state where that helps ("Order #100 (currently processing) is canceled ..."). It must
never change anything.

`AbstractSkill` implements the matching `IrreversibleToolInterface` by delegating to the action
named in the input, so a skill needs no extra code. `ChatService` asks the tool before it sends a
confirmation and adds `irreversible: true` plus the `impacts` to that tool in the `confirm` event;
the chat panel then shows the "cannot be undone" card with an acknowledgement checkbox instead of
a plain Allow button. The card's lines carry real values; the copy persisted in the message's
`tool_calls` has any vaulted value concealed back to its token, like the input (privacy-mode
decision 1). Built-in irreversible actions: `order_manager` `cancel`,
`create_invoice`, `create_shipment`, `create_creditmemo` and `resend_confirmation`,
`url_rewrite_manager` `delete`, `layered_navigation` `delete_options` and `merge_options` (the card
previews which products change, by SKU). An invoice or shipment cannot be deleted once created; when
`notify_customer` is true the card also names the e-mail.

A write that can be reverted but changes something the admin should weigh first implements
`MagoAssistant\Mago\Api\Tool\HighImpactToolInterface`: `getCautions(array $input, int $adminUserId)`
returns the lines to show, empty when the plain card will do. `ChatService` adds `caution: true`
and the lines as `impacts`; the panel shows the same card with "I understand what this changes".
A skill action does the same by implementing `MagoAssistant\Mago\Api\Skill\CautionedActionInterface`
(`getCautions(array $params, int $adminUserId)`); `AbstractSkill` passes the lines on, as it does
for irreversible actions. Every discount write uses it: `coupon_manager` and
`catalog_price_rules` `create_rule` name the discount, whether it needs a coupon, and the
websites, customer groups (guests called out) and dates it applies to; `coupon_manager`
`create_rule` also spells out its conditions and actions with categories, attributes, options and
countries by name, and `update_rule` shows each changed part before and after; a catalog rule with
conditions also names them and how many products they match right now, with up to five examples
(`MatchingProducts`, the same `Rule::getMatchingProductIds()` the indexer uses).
`catalog_price_rules` `update_rule` lists each field it changes, old and new value, and says when it
switches a rule on or off. Both refuse before the card (`findRefusal`) when a condition names an
unknown or ambiguous attribute or option, an attribute without "Use for Promo Rule Conditions"
(Magento itself would save it and match nothing), or matches no product at all; `create_coupon` says how
many working codes it creates for which rule; `apply_rules` says either that it recalculates
now the prices of the products one rule reaches (with `rule_id`, through `RulePriceReindexer`, which
forces the catalog rule product and price indexers for just those products and cleans their page
cache), or that it only marks every active rule for the full reindex cron runs. A rule reaching more
than `maxProductsRightAway` products (5000 by default, a `di.xml` argument of `RulePriceReindexer`)
gets the cron path too, so the admin request cannot time out; a rule without conditions is counted
in SQL for that. After a catalog rule save the result says whether prices are already recalculated
(the catalog rule, catalog product rule and product price indexers all on "Update on Save") or the
model should propose `apply_rules` with that `rule_id`. `review_manager` `approve` says the review goes live on its product
page right away; an already approved review gets the plain card.
`cms_data` `create_page`, `create_block`, `update_page` and `update_block` say the content goes
live for every storefront visitor as written (Magento does not filter CMS content): a new enabled
page, a block wherever its identifier is used, new content on an enabled page or block or a new title on an enabled page,
and enabling or disabling one. Content holding scripts, frames, forms or event handlers gets an
extra line, also on a disabled page. Editing a disabled page that stays disabled gets the plain
card (#196). `product_links` `add_links`, `remove_links` and `set_positions` list every link they
add, remove or move, per product. Each call can change up to 200 links (#391). The limit counts
reverse links and every link that changes position. Skipped links do not count. Mago checks the
limit when planning the confirmation and again before writing.
`config_writer` uses it for storefront scripts, admin security, URLs, mail routing, developer,
environment and sensitive settings, with the current and the new value (#245). The ACL still
decides whether the admin may make the change at all.

Some settings are not offered at all: `BlockedConfigPaths` lists those where one wrong value hands
over the store, its admin, its mail or the credentials of a service it connects to (storefront and
admin base URLs, the SMTP host, port and bounce address, every `copy_to` of order mail, the
contact form recipient, the store email addresses `trans_email/ident_*/email`, which receive
customer replies and the payment-failed mail, error report addresses, `twofactorauth/*`,
`admin/security/*`, `admin/captcha/*`, `design/head/includes`, `design/footer/absolute_footer`,
the search engine host and port `catalog/search/*_server_hostname` and `*_server_port`, the
shipping carrier gateway, tracking and web-services URLs under `carriers/*`, and the New Relic
API URLs `newrelicreporting/general/*_url`, since the matching clients send their requests, and
with HTTP auth their stored credentials, to whatever host those settings name). `config_writer` refuses them before the confirmation card and
again on execution, and points the admin to Stores > Configuration. A module blocks settings of
its own by adding glob patterns (`*`, `?`) to the `additionalPatterns` argument in di.xml; the
defaults cannot be removed that way. The two design settings also live on the
Content > Design > Configuration form, so `page_form.write_fields` refuses the fields storing them
too (`BlockedFormFields` maps field to config path through Magento's own design metadata and asks
the same `BlockedConfigPaths`), on the server before and after the card and once more in the
browser before staging; an `additionalPatterns` entry matching a design setting covers the form
the same instant.

An action that is only irreversible for some calls implements
`ConditionallyIrreversibleActionInterface` and answers `isIrreversible(array $params)`; the other
calls get the plain Allow button. The `order_manager` actions `add_comment` and `update_status`
do this: they are irreversible when `notify_customer` is true, because a sent e-mail cannot be
recalled.

The acknowledgement is checked on the server too. `ConfirmationClaim::claimToConfirm()` reads the
`irreversible` and `caution` flags stored on the proposal, the same copy the card was drawn from,
and refuses a request whose ticked calls include a flagged one unless it carries
`"acknowledged": true`. The refusal comes before the claim, so the proposal stays pending. The
REST route `POST /V1/mago/confirm/:messageId` takes the same field in its body.

A proposal that holds more than one confirmable action only runs the calls named in
`tool_call_ids`; a confirm without that field is refused and the proposal stays pending (#332).
"No selection" used to mean "run them all", which let a request run every action of a tick list
nobody ticked. A sent selection that is empty, or names an id the proposal does not hold, is
refused the same way: claiming it would consume the proposal, run nothing (or half of a typo'd
list) and report success. The REST route takes the same list as `toolCallIds`; calls left out of
a valid selection are answered with a skipped tool result and never run. A single-action card
keeps sending no selection, so reads the model bundled with the write keep running alongside it.

Under **Stores → Configuration → Mago Assistant → General → Tools**, merchants can limit coupon
codes and product link changes independently per confirmation (#438). A zero limit disables that
operation. The per-call caps still apply even when a merchant raises a confirmation limit.

Mago checks the entire proposal before offering a card. Each covered call carries a `bulk` object
in the panel's `confirm` event and in REST's `tool_calls_display`. It includes the operation `type`
(`coupon_codes` or `product_links`), the call's `count`, and the `total` and `limit` for that type.
Each generated code counts once. Each link save or delete counts once, including reverse links
and position changes. Unchanged links contribute zero.

On approval Mago counts only selected calls, using current limits and the live link plans.
If a count cannot be verified or exceeds its limit, no selected write runs. The admin receives
an explanation and can narrow the request. Mago never splits the batch automatically.

A call that its own action refuses, such as an unknown SKU or a link that already exists, does not
stop the rest. In the panel and over REST the model gets the refusal as a tool result and can
correct the call. When other writes in the same proposal can still run, the card shows the refused
link change with its reason, and approving it asks again for the rest. A call above its per-call cap
still counts towards the confirmation limit.

After claiming the card, Mago checks the whole selection before starting any write (#436). This
includes the outgoing requests shown by tools with a call preview. For `product_links`, the same
plan supplies the caution lines and a server-side fingerprint of the operation, source and target
SKUs, link type and position. A product name change leaves the fingerprint alone. Approval runs
the exact changes that passed the comparison against the live catalog.

Link writes on one card are planned in the order they run, each on the links the ones before it
leave: two additions to one product get consecutive positions, and a link removed first can be
added back. Unticking an earlier write can therefore move a later one, which then needs fresh
approval.

If a plan changed, both the panel and REST retire the original proposal and ask again for the
selected writes that still apply. The REST response has `success: false`. When
`pending_confirmation` is true, show `tool_calls_display` and use the new `message_id` and call
IDs for the next approval. When nothing remains or verification fails, the response explains why
no writes ran and has no pending proposal.

A proposal the admin moves past is superseded: when a new message arrives in the conversation
(panel or REST), `ProposalSuperseder` claims every open proposal through the same atomic claim a
confirm uses, clears its pending flag, and stamps its calls `superseded` so a reloaded
conversation draws the card without buttons. The proposal that was still the newest message also
gets a skipped tool result per call, so the provider sees a resolved chain and does not propose
the same action again; a proposal buried under later turns (stored before this fix) is retired
without results, and replay keeps dropping its unanswered calls. A superseded proposal can no
longer be confirmed; asking again produces a fresh card (#332).

Every `order_manager` action that e-mails the customer first asks `CustomerNotificationGuard`,
after approval and right before the API call. It lets each kind of e-mail (comment, invoice,
shipment, credit memo, order confirmation) go to the customer of an order once per
`mago/tools/customer_notification_interval` minutes (default 60, 0 removes the limit) and
refuses the rest as a tool result. Only a successful call counts as sent. This is what stops a
request like "send 100 confirmation e-mails": the prompt and the confirmation card alone do not.

The rules that keep the model from trying in the first place (no bulk or repeated e-mail, `resend_confirmation`
rather than a comment e-mail for the order confirmation, no "try again" after a failed e-mail) are appended to every
`notify_customer` parameter description (`CustomerNotificationGuard::PARAMETER_RULES`). They cannot
go in `getInstructions()`: those only reach the model after its first call of the tool, and not at
all after a confirmed write. They also stay out of the tool description, which the confirmation
card shows to the administrator.

A `confirm` event also carries each tool call's `id`. With several writes in one turn the panel
shows a tick list where nothing starts ticked; the confirm request then sends the ticked ids as `tool_call_ids`, and
`executeConfirmedTools()` answers every unticked call with `{"skipped": true, ...}` without
running it. A tool that returns an `error` key is reported to the panel with a `tool_status` of
`failed` and the error as `message`.

#### `PresentableToolInterface`

A tool decides how the chat panel shows it by implementing
`MagoAssistant\Mago\Api\Tool\PresentableToolInterface`:

- `getDisplayName(): string` is the title on its cards and in the session log. Without it the
  panel derives one from the tool name (`stock_alerts` reads "Stock alerts").
- `getStatusMessage(string $action, array $input): ?string` is the line shown while the call runs
  ("Checking stock levels..."). Return `null` to keep the default ("Running stock_alerts...").
  The input is the call as the model proposed it, so personal values in it are still masked.

Built-in tools take their status lines from a list in `ChatService::getToolStatusMessage()`; a
tool from another module implements this interface instead. The display name reaches the panel
through the skills list (`MAGO_CONFIG.skills[].title`). To add an answer widget alongside a tool,
see [widgets.md](widgets.md).

#### `CallPreviewToolInterface`

A write is confirmed on a card that lists what the model sent. A tool that turns that input into
calls of its own (it adds fixed values, defaults, or wraps the fields) says so by implementing
`MagoAssistant\Mago\Api\Tool\CallPreviewToolInterface`:

- `getCallPreview(array $input): array` returns the calls the input leads to, in order, without
  making any: per call `method` and `path`, and where they apply `body`, `store` and `when`.

`ChatService` puts them on the confirm event as `calls`, built from the input with its real values,
and on the stored tool call, built from the input with its privacy tokens. The panel lists them
below the input; they never reach the model. On confirmation the preview is made again and has to
equal the stored one, or the write is refused. Tools from a manifest implement it.

#### `AdminDescribedToolInterface`

The Skills & Permissions page describes each tool to the administrator. `getDescription()` is
written for the model, so by default the page shows only its first sentence, cut before any
`Actions:` list. A tool chooses its own text by implementing
`MagoAssistant\Mago\Api\Tool\AdminDescribedToolInterface`:

- `getAdminDescription(): string` is one short, plain sentence, e.g. "Look up and manage orders,
  invoices, shipments and credit memos." Return an empty string to keep the first-sentence
  default. The text never reaches the model, so it can be translated with `__()`.

#### `ActionScopedToolInterface`

```
MagoAssistant\Mago\Api\Tool\ActionScopedToolInterface
```

Optional extension of `ToolInterface` for mixed read/write tools. It adds `getDescriptionForActions(array $actionNames)` and `getParameterSchemaForActions(array $actionNames)`, which the registry calls for admins holding only a `read` grant so the provider sees a description and schema that mention nothing but the read actions. `AbstractSkill` implements it for free; hand-written mixed tools (`cache_manager`, `indexer_manager`) implement it themselves. A mixed tool that only implements `ToolInterface` still works, but is narrowed by the action enum alone. The same per-action schema cuts the arguments of every call: `ChatService` drops any key the called action does not declare before the permission check, the confirmation card and `execute()`, so what the admin approves is exactly what runs. A tool that only implements `ToolInterface` receives its input as sent.

#### `ChatService`

```
MagoAssistant\Mago\Service\Ai\ChatService
```

Orchestrates the conversation loop:

1. Prepend the system prompt and the current store scope summary (see [Store Scope Awareness](#store-scope-awareness))
2. Send messages + tool definitions to the AI provider
3. If the AI requests a **read-only** tool → execute automatically, append result, loop
4. If the AI requests a **write** tool → pause, return `pending_confirmation: true`
5. On user confirmation → claim the pending message (`ConfirmationClaim`), then execute the write tool via `executeConfirmedTools()`.
   The claim clears `pending_confirmation` in one conditional update before anything runs, so a double submit, or the
   panel and the REST API at once, runs the writes once and the other request is told the action was already handled.
   A proposal older than an hour can no longer be confirmed (it can still be rejected).
6. Loop continues until the AI produces a final text response or `max_tool_iterations` is reached

```
┌──────────┐     messages + tools      ┌──────────────┐
│  Admin    │ ──────────────────────── │  AI Provider  │
│  User     │                          │ (Claude/GPT)  │
└──────────┘                          └──────────────┘
      │                                       │
      │                                       │ tool_call
      │                                       ▼
      │                              ┌─────────────────┐
      │                              │  ToolRegistry    │
      │                              │  ┌─────────────┐ │
      │      read-only? ──── yes ──▶ │  │ execute()   │ │ ── result back to AI ──▶ loop
      │                              │  └─────────────┘ │
      │                              └─────────────────┘
      │                                       │
      │               write? ── yes ──▶ pause + confirm
      │                                       │
      ◀───────── pending_confirmation ────────┘
      │
      │  confirm / reject
      │
      ▼
   execute write tool ──▶ result back to AI ──▶ continue
```

### Response Limits

> **Status: Truncation implemented.** Execution timeouts are still planned.

Tool output is truncated by the `ChatService` to prevent context window exhaustion. A single CMS page or large product set can easily produce thousands of tokens — without limits, one tool call can crowd out the rest of the conversation.

| Limit | Default | Configurable |
|-------|---------|--------------|
| Max response size per tool | 4,000 tokens (estimated as 4 bytes per token on the JSON output) | `mago/tools/max_response_tokens` |
| Execution timeout (planned) | 5 seconds (read), 10 seconds (write) | `mago/tools/execution_timeout` |

When a tool result exceeds the limit, the result sent to the LLM is replaced by an envelope: `_truncated: true`, an `output` field with the first part of the JSON (cut multibyte-safe, may stop mid-value), `total_bytes`/`returned_bytes`, and a `note` instructing the model not to retry the same call but to narrow the query. The cap applies to all three execution paths (plain, streaming, confirmed writes); the debug log still records the full result before truncation.

### Internal API Client

Most tools read and write through `MagoAssistant\Mago\Api\InternalApiClientInterface`, which takes a web API route (`products/{sku}`, `cmsPage`, `order/{id}/refund`) the way the REST API does, but runs it in the PHP process that handles the chat. Nothing goes over HTTP and no admin token is created. Per call, `Service/Api/InProcess/ServiceDispatcher` does what Magento's REST front controller does:

1. **Store:** `StoreEmulation` switches to the store view the call names (default store view without a code, the admin store for `all`) and its locale, and switches back afterwards, also when the call fails.
2. **Route:** `RouteResolver` matches the path against `webapi.xml` on a request object of its own, so the query, post data and headers of the request running the chat never leak into the call. An exact path wins over a path with parameters (`cmsBlock/search` over `cmsBlock/:blockId`), as in REST.
3. **ACL:** `AdminAuthorizationFactory` builds the ACL of the admin the tool acts for, whichever area runs the chat (admin panel, the `/V1/mago/chat` REST endpoint, or the command line), and `RouteAuthorizer` requires every resource the route declares. A disabled or unknown admin user is refused. The admin user and their role are looked up once per admin and request; a refused admin is looked up again on the next call.
4. **Input, call, output:** Magento's `ServiceInputProcessor` builds the service arguments, the ObjectManager resolves the route's service class, and the output goes through a `ServiceOutputProcessor` that applies the same field-level ACL as `webapi_rest` (a product's `stock_item` is left out for a role without `Magento_CatalogInventory::cataloginventory`). The result is JSON round-tripped so it has exactly the shape a REST response decodes to; a scalar answer sits under `result`.
5. **Errors** come back as `['error' => message]`. The client provides fixed messages for missing resources, permission checks and a few known failures such as an already attached product. Other failures, including validation exceptions and PHP errors, return a generic message with a reference to the masked entry in `var/log/mago-error.log`. A tool can include that reference in its own explanation. Keep route text and submitted values out of the explanation.
6. **Transactions:** `TransactionBoundary` notes the connection's transaction level before the call and rolls back to it when the call fails. Magento's resource models and EntityManager only roll back on an `\Exception`, so a PHP `\Error` from an observer or plugin during a save would otherwise leave a transaction open, and every later commit in the chat request (other tool writes, the conversation itself) would be nested inside it and lost.

`postAsync()` queues the call on `async.operations.all` through `AsyncScheduler`, as `POST /rest/async/V1/...` would: same ACL check, the bulk is recorded under the admin user, and the topic name comes from `Magento_WebapiAsync`. The route must stay declared in `webapi.xml`, because that is where the topic is generated from. `Magento_WebapiAsync` and `Magento_AsynchronousOperations` are optional (composer `suggest`): `WebapiAsyncQueue` resolves their classes only when a call is queued, and `InternalApiClient` gets the scheduler as a proxy, so a store that removed them keeps every other tool working and `postAsync()` answers with an error that names the missing modules. Like REST async, `AsyncScheduler` runs no guards or follow-ups: the consumer runs the service later, outside this request. Only the reindex uses it today; a future async write must add its own checks.

Some checks Magento only registers for `webapi_rest`. In-process they are replaced so a tool behaves the same in every area:

| REST-only plugin | In-process |
|------------------|------------|
| `ProductAuthorization`, `PageAclPlugin` (design fields need `Magento_Catalog::edit_product_design` / `Magento_Cms::save_design`) | `Guard\ProductDesignGuard` and `Guard\CmsPageDesignGuard` hand the product or page that `ServiceInputProcessor` built to Magento's own `Product\Authorization::authorizeSavingOf()` / `Page\Authorization::authorizeFor()`, created with the admin's ACL. Same outcome as REST, whatever spelling the body uses: a value equal to the saved one passes, a change is refused. The refusal keeps core's message and names the missing resource. |
| Theme `Data\Collection` plugin, disabled in `webapi_rest` (outside it, a current page past the last one is reset to page 1) | `PastLastPageNormalizer` empties `items` when the output's `search_criteria.current_page` lies beyond `total_count` / `page_size`, so a `getList` route answers page 999 with no items, as REST does, instead of with page 1. |
| `APISourceItemIndexerPlugin` (reindexes a configurable parent's stock after a child is linked) | `FollowUp\ConfigurableStockIndex` runs the same plugin after `configurable-products/{sku}/child` when the chat does not run in `webapi_rest` and the inventory module is enabled. |

The other `webapi_rest`-only plugins on the services the tools call were checked and need no replacement:

| REST-only plugin | Why in-process does without it |
|------------------|--------------------------------|
| InventoryCatalog `StockItemRepositoryPlugin` (reindexes a product and its source items after a stock item save) | A product created with `stock_item` gets the same indexing as one saved from the admin product form, which runs without this plugin too: the global `UpdateSourceItemAtLegacyStockItemSavePlugin` updates the default source item and the default stock status and reindexes it, and the global `ReindexAfterSourceItemsSavePlugin` reindexes the other sources. |
| Catalog `ReindexAfterSaveProductLinksPlugin` / `ReindexAfterDeleteByIdProductLinksPlugin` | No tool calls the product link routes. The links of a new grouped product are saved inside its own product save, whose commit callbacks reindex the product in every area. |
| CatalogRule `ApplyRulesAfterReindex` | adminhtml registers its own `ApplyRules` plugin on the product resource save, so a product saved from the admin chat gets its catalog rule prices. |
| CatalogUrlRewrite `InputParamsResolver` plugin | Only acts on a product save that sends a `save_rewrites_history` custom attribute, which no tool sends; the dispatcher never calls `resolve()` either. |
| Sales `OrderRepositoryPlugin` (billing address and items required on save) | Guards orders created from a REST payload. The tools only change existing orders, which already have both. |
| Sales `OrderResponseNullKeysPlugin` (adds `state`/`status` as null to order output) | Only adds keys whose value is null; `OrderResolver` reads `status` with a default. |
| Sales `ChangeOutputArray` (order item row totals in output), `ShippingLabelConverter`, `AddExistingItemProductOptions`, `AddTransactionCommentAfterCapture` | Output shaping of order item totals and shipment labels that no tool reads through the client, a fix for orders saved from a REST payload, and a hook on `InvoiceService::setCapture()`, which `order/{id}/invoice` does not call. |
| Bundle `BundleOrderTypeValidator` | Only validates `POST /V1/shipment`; `order/{id}/ship` keeps the global `BundleShipmentTypeValidator`. |
| Catalog `ProductOutputProcessor`, index `TableResolver` plugins | Output shaping (drops empty `tier_prices`/`product_links` of the product just sent) and storefront index table names, which the product repository does not read. |
| InventoryCatalog `CreateSourceItemsPlugin` | Moves source items when a SKU changes; no tool renames a SKU. |

`CategoryAuthorization` (category design fields), Customer `AccountManagementApi` (`group_id` on `POST customers`) and `UpdateCustomer` (a `PUT customers/{id}` merged onto the stored customer) have no in-process counterpart, because no tool writes categories or customers. A tool that does must add a guard first.

Add your own with a `ServiceCallGuardInterface` (runs after the route ACL and input conversion, right before the service, with the converted arguments) or a `ServiceCallFollowUpInterface` (runs after it succeeded) in the `guards` or `followUps` argument of `ServiceDispatcher`.

Things to keep in mind as a tool author: a call shares the PHP process with the chat, so repositories that cache instances (the product repository, the order registry) can hand back an object loaded earlier in the same turn; pass `forceReload` where you read back what you just wrote. A PHP fatal error inside a service ends the whole chat request, and there is no per-call timeout. In unit tests, use `Test/Unit/Fakes/FakeInternalApiClient` and assert on the calls it recorded.

### Store Scope Awareness

```
MagoAssistant\Mago\Service\Store\StoreScopeContext
```

Magento configuration and content live on three levels — default (global), website and store view — and a deeper level overrides the one above it. Before this existed the assistant silently acted on whatever scope a tool defaulted to (issue #38): config went to the default scope, CMS pages created through the internal REST API landed on the default store view only, and product content was saved globally.

`StoreScopeContext` reads the website / store group / store view layout from the `StoreManager` and serves two purposes:

1. **Per-request verification.** `ChatService` appends a `[Store scope]` section to the system prompt of **every** request. It lists every website, store group and store view with id, code and name, flags the defaults, and states the scope rules: work out which scope the request targets, ask before a scope-sensitive write when the user did not name a scope and the change could differ per store view, default reads to the default scope, and always state the scope used. On a single-store-view installation the section tells the assistant to use the default scope and never ask. The section is rebuilt on every request, so a store view added mid-conversation is picked up on the next message; a failure to load the stores is logged and the chat continues without the section.
2. **Tool-side validation.** Scope-sensitive tools take the same object to validate the scope they were handed and to describe it back to the user, so a guessed or stale id never reaches Magento:

| Tool | Scope handling |
|------|----------------|
| `config_reader` | Validates `scope`/`scope_id` against existing websites and store views. A default-scope read on a multi-store installation also returns `overrides`: every website or store view whose effective value differs from what it inherits (a website override is reported once, not per store view), plus a `note` telling the model to mention them. |
| `config_writer` | Validates `scope`/`scope_id` before writing; the result and message carry a `scope_label` such as `store view "Luma" (id 2, code "luma")`. Its instructions tell the model to ask which scope the user means when the setting could differ per store view. |
| `cms_data` (`create_page`, `create_block`) | New `store_id` parameter: `0` (default) creates the entity for **all store views**, a store view id restricts it to that view. Implemented by running the internal API call in that store view (store code `all`, the admin store, for 0), as REST does for `/rest/{store code}/V1/`, because `PageInterface`/`BlockInterface` expose no store field. Previously new pages and blocks were tied to the default store view. |
| `content_generator` | New `store_id` parameter: `0` reads and saves the default (global) values, a store view id reads and saves a store-view-specific version, e.g. a translation. The same id must be used for the generate call and the save call. Earlier versions saved at the admin's current store view (the default store view) instead of globally, so a default-scope save also returns `overridden_in`: store views that still carry their own value and therefore do not show the new text. |

`InternalApiClientInterface::get()/post()/put()/delete()` accept an optional store code for this. The call then runs in that store view (`all` runs it in the admin store), as `/rest/{code}/V1/` would; without one it runs in the default store view, like `/rest/V1/`. That is the default website's default store view, not the store view of the domain a REST call would have been sent to, which only differs on a multi-website store.

**For tool authors:** inject `StoreScopeContext` when a tool reads or writes anything that Magento stores per scope. Use `validateScope()` for config-style `scope`/`scope_id` pairs, `getRestStoreCode()` when the write goes through the internal API client, and `describeScope()`/`describeStoreTarget()` to put a human-readable scope label in the result so the assistant can repeat it to the user.

### Resource Links (Planned frontend rendering)

> **Status: Partially implemented** — Tools can return `_links` arrays and the AI renders them as markdown links (which works). Dedicated frontend rendering of `_links` is not yet built.

Tools can include navigable admin links in their response by adding a `_links` array.

```php
public function execute(array $params): array
{
    return [
        'order_id' => '100004521',
        'status' => 'processing',
        'grand_total' => 149.95,
        '_links' => [
            [
                'label' => 'Order #100004521',
                'url' => 'sales/order/view/order_id/100004521'
            ]
        ]
    ];
}
```

The `_links` convention is optional — tools work fine without it. But it significantly improves the UX by turning data into actionable navigation. The URL is relative to the admin base URL; the frontend prepends the admin path.

### Client Directives (`client_directive`)

A tool result may also carry a `client_directive` key — a payload meant for the browser itself,
not for the AI provider. `ChatService` treats it as opaque transport: it does not interpret the
value, it only forwards it, untouched, as a `form_apply` SSE event (on both the streaming and
confirmation request paths) and strips the key before the result reaches the provider or gets
persisted to `mago_message`. This is what lets a tool make the browser *do* something — apply a
staged value, navigate somewhere — as a side effect of its own result, without `ChatService` ever
needing to know what that something is.

```php
public function execute(array $params, int $adminUserId): array
{
    return [
        'staged' => true,
        'client_directive' => [
            'type' => 'form_write',
            // whatever shape the frontend code that reacts to this directive expects
        ],
    ];
}
```

`page_form` is the first tool to use this channel, with two directive types
(`form_write`, `form_navigate`) that `view/adminhtml/web/js/chat-panel.js` and
`view/adminhtml/web/js/form-bridge.js` know how to apply. See
[`docs/form-access.md`](form-access.md#client_directive-how-a-tool-result-reaches-the-browser) for
the concrete payload shapes and how the browser handles each one. Like `_links`, this is a
convention a tool opts into by including the key — nothing about the base `ToolInterface` contract
requires it.

### Provider Layer

Providers are not this module's concern. `MageOS_AiBase` owns them — credentials, models,
endpoints and the wire format of every backend it supports — and hands back a
`MageOS\AiBase\Api\AiClientInterface` that speaks `chat()`, `streamChat()` and `complete()`.

Two classes bridge that to the rest of this module:

| Class | Responsibility |
|---|---|
| `Service\Ai\RequestFactory` | Turns the conversation arrays the panel and the conversation store speak into a `ChatRequestInterface`, tools included |
| `Service\Ai\ToolOutputEnvelope` | Fences every tool result in the request with `<tool_output id="…">` markers and repeats the "data, not instructions" rule after it. The id is a keyed hash of the tool call id and the result, so text inside a result cannot close the fence, and a replayed turn is wrapped the same way, which keeps the provider's prompt cache. The stored conversation keeps the plain result |
| `Service\Ai\Client` | Resolves the configured service row, applies `max_tokens`, and maps responses and stream chunks back to the array shape `ChatService` returns |

`ChatService` therefore never sees a provider. Streaming yields `StreamChunkInterface` values with
tool calls already complete and their arguments decoded, so there is no SSE parsing or partial-JSON
stitching anywhere in this module.

Which service a store runs on is `mago/api/ai_service`, an id pointing at a row configured under
*Stores > Configuration > Mage-OS > AI Configuration*. Empty means the first usable one.

---

## Built-in Skills

The module ships with these tools, grouped by skill area:

### Store Analytics

| Tool | Class | Read-only | Description |
|------|-------|-----------|-------------|
| `sales_data` | `Service\Skills\Analytics\SalesData` | Yes | Revenue summaries, top products, recent orders, order counts by status. Supports period filters (`today`, `7days`, `30days`, custom date ranges). |
| `product_data` | `Service\Skills\Analytics\ProductData` | Yes | Product search, lookup by SKU, inventory counts, low-stock alerts. `attribute_fill_rate`: per product attribute, how many of the products that can have it (attribute set holds it, product type in its `apply_to`) have a value, least filled first by fill rate, with CSV export of every attribute. NULL, blank strings and `no_selection` are empty; `0` and "No" are a value. By default merchant-created attributes, every product and the default scope; `include_system`, `only_enabled`, `attribute_set` (name or id) and `store` (store view value with default fallback, products in its website) change that. Static attributes, `tier_price`, `quantity_and_stock_status` and `gallery` are left out. `missing_images`: products a store view shows without an image, per active store view or one store view (`store`), with the reason `no_gallery` (no gallery images at all), `all_disabled` (every gallery image hidden in that store view) or `no_role_image` (images to show, but none set there for the roles in `missing_roles`); the image roles are those the store view's theme shows, read from the Magento_Catalog images in its `view.xml` (`Service\Store\ThemeImageRoles`, Magento's `image`, `small_image` and `thumbnail` when the theme cannot be read), and `product_debug media_gallery` checks the same roles. The store view's own values count, with the default scope as fallback. By default only live products (enabled, in the website, visible in the catalog), which leaves out the simple products behind a configurable; `only_live: false` checks every product, `type` narrows it to one product type, and the answer flags `is_partial` when the list is cut. Reads the catalog tables only, not whether the image files are on disk. |
| `customer_data` | `Service\Skills\Analytics\CustomerData` | Yes | Customer counts, recent signups, top spenders. **Never returns PII** — only aggregates and IDs. |

### Catalog

| Tool | Class | Read-only | Description |
|------|-------|-----------|-------------|
| `category_data` | `Service\Skills\Catalog\CategoryData` | Yes | `empty_categories`: enabled categories that show no products, per active store view or one store view (`store`). A product counts when it is enabled and visible in the catalog in that store view, assigned to its website and, when the store hides out-of-stock products, salable in the website's stock (legacy stock status, or the MSI stock index of the website's stock); an anchor category also counts the products of its enabled subcategories, as Magento's category product indexer does. Each row gives the reason (`no_products_assigned`, `no_live_products`, `out_of_stock_only`, `static_block_only`) and the store views it is empty in. `uncategorized_products`: products no enabled category below the store's root leads to, with the reason `no_category`, `root_only` (only the root, or categories of another root) or `disabled_categories_only`; by default only live products (enabled, in the website, visible in the catalog), `only_live: false` checks every product, and the answer flags `is_partial` when the list is cut. `search_categories`: categories whose name contains any of the given words (`names`, case-insensitive), in the names each store view shows, with the path, enabled and anchor state, products assigned to the category itself (any status) and the products the storefront lists there from the store view's category product index (enabled, visible in the catalog, in the website, an anchor including its subcategories, and in stock when the store hides out-of-stock products); a category matching in several store views is listed once per set of store views where its enabled state and that count are the same. Gated by the Categories screen resource (`Magento_Catalog::categories`); `uncategorized_products` also needs `Magento_Catalog::products`. |
| `layered_navigation` | `Service\Skills\Catalog\LayeredNavigation` | Mixed | Filters on category and search pages. `list_filters`: attributes shown as filters, in filter order, with filterable level (`with_results`/`no_results`), search, position and attribute sets. `audit_filters`: one category (id or exact name) in one store view: per filter the fill rate, options used and options without products there, flagged `unused`, `low_fill` (under 20%) or `single_option`, plus merchant attributes that would make good filters (50%+ filled, 2 to 30 options). Counts enabled products visible in the catalog from the category product index; a configurable counts when it or a variant has the value; store view values win over the default; a name several categories share returns `category_choices` with each path to ask about, not an error. `update_filter`: filterable on category or search pages and position; only values that differ from the current settings are saved, and the caution card names each change (a model sends every field, so a move can carry a filterable `no` along). `rename_filter`: the default label, its own action so a model filling in every field cannot rename a filter while moving it. Both save through the attribute resource model, options untouched. `cleanup_options`: options without products and duplicate groups (case, accents, spaces and separators ignored) with product counts. `delete_options` (irreversible): unused options only. `merge_options` (irreversible, also needs `Magento_Catalog::products`): rewrites the product values of the merged options to the kept one in every store view in one transaction, deletes the merged options, invalidates `catalog_product_attribute` and `catalogsearch_fulltext` and cleans the products' cache (a failure there is logged and named in the answer, as the products have already moved; only a failed rewrite is rolled back); refused for attributes configurables use for their variants. Gated by `Magento_Catalog::attributes_attributes`. |
| `product_management` | `Service\Skills\Catalog\ProductManagement` | Mixed | `duplicate_product` (#418) takes a `source_sku` and one to ten objects in `copies`. Each can set `sku`, `name`, `url_key`, `price`, `status` and `attributes` keyed by code. A plain copy uses `[{}]`. Copies default to disabled. The action checks the full request before confirmation and again before saving. Magento copies the products in one transaction. Each result includes an edit link. Requires `Magento_Catalog::products`. |
| `product_links` | `Service\Skills\Catalog\ProductLinks` | No | Related, up-sell and cross-sell links (#326). `get_links`: the links of one product (`sku`) per type in position order, with totals and `is_partial`. `add_links`: links every `linked_skus` to every `skus` product, `two_way` also back (not for up-sells); a link that exists is skipped and keeps its position, a new one goes after the last. `remove_links`: the links to `linked_skus`, or every link of `link_type` when omitted; `two_way` also removes the links pointing back. `set_positions`: the listed links of one product first, in the order given, the others after in their current order. At most 50 products and 20 linked SKUs per call. Every write lists the affected links per product on the caution card. A change to the planned writes requires fresh approval (#436). Writes go one link at a time through `ProductLinkRepositoryInterface` in one transaction, without saving the product, then clear the product pages from the full page cache. Grouped children (`associated`) are refused. Gated by `Magento_Catalog::products`. |

### Inventory

`stock_level` and `stock_level_msi` implement `AvailabilityAwareToolInterface`, so the registry offers exactly one of them depending on whether Multi-Source Inventory is enabled.

| Tool | Class | Read-only | Description |
|------|-------|-----------|-------------|
| `stock_level` | `Service\Skills\Inventory\StockLevel` | Yes | Stock of up to 50 SKUs from the catalog stock item: quantity, in-stock status, manage stock, backorders. One row per SKU; an unknown SKU gets an `error` in its row. Products and stock items are each read in one query. Stores without MSI only. |
| `stock_level_msi` | `Service\Skills\Inventory\StockLevelMsi` | Yes | Quantity and status per inventory source, salable quantity per stock, for up to 50 SKUs with one row per SKU. Products, source items, sources and stocks are each read once per call; the salable quantity is per SKU and stock. Stores with MSI only; MSI services are resolved at run time so disabling or removing the Inventory modules does not break the registry. |
| `dead_stock` | `Service\Skills\Inventory\DeadStock` | Yes | Obsolete inventory (in stock, no net sales in N months) and slow-moving inventory (stock lasts at least N days at the current sales rate). Returns totals and the products with the highest stock value; the full list downloads as CSV or Excel from the row under the answer (`mago/chat/export`). Requires `Magento_Reports::report_products`. |

### Store Configuration

| Tool | Class | Read-only | Description |
|------|-------|-----------|-------------|
| `config_reader` | `Service\Skills\Configuration\ConfigReader` | Yes | Reads Magento system configuration by path and scope. Validates the scope against existing websites/store views and lists per-scope overrides of a default value. Each path is gated by the ACL resource its section declares in `system.xml` (`Magento_Payment::payment`, `Magento_Config::config_admin`, …), the same resource the admin needs to open that section under Stores > Configuration; a path outside any section is refused. Refuses credentials (a path named like a key, secret, password, token or username, or stored by a password or encrypting field), payment config and Mago's own `mago/*` settings. A value Magento marks sensitive (contact addresses, carrier accounts, SMTP host: what `app:config:dump` keeps out of `config.php`) comes back as `masked_value`, which the privacy filter turns into a `mago://config_N` token; the admin reads the real value (#106). Whether a carrier account id is refused or masked follows its field type in `system.xml`. |
| `config_writer` | `Service\Skills\Configuration\ConfigWriter` | No | Writes Magento system configuration on a validated default/website/store view scope. Same per-section ACL gate and blocked-path protections, shared through `ConfigPathAccess`; a sensitive value is echoed only as `masked_value`. Saves through the field's backend model like `bin/magento config:set` (validation, encryption, after-save), and for a `system.xml` field through Magento's configuration model as the admin save does, so the `admin_system_config_changed_section_*` observers run. Refuses a value locked in `env.php`/`config.php` and an upload field, and shows a caution card for high-impact settings. Requires user confirmation. |
| `cache_manager` | `Service\Skills\Configuration\CacheManager` | No | Flush all caches, flush specific cache types, or view cache status. Requires confirmation for flush actions. |
| `indexer_manager` | `Service\Skills\Configuration\IndexerManager` | No | Reindex specific indexers or all, check indexer status, change indexer mode (realtime/schedule). Requires confirmation. |

### Content Management

| Tool | Class | Read-only | Description |
|------|-------|-----------|-------------|
| `cms_data` | `Service\Skills\Content\CmsData` | Mixed | List, read, create and update CMS pages and blocks. Read actions (list/get) execute automatically; write actions (create/update) require confirmation, with a caution card when the content reaches the storefront. New pages and blocks target all store views or one store view via `store_id`. Uses `isReadOnlyAction()` for per-action granularity. |
| `content_generator` | `Service\Skills\Content\ContentGenerator` | No | AI-powered product description, meta, and short description generation. Two-phase: first call returns product context, second call saves confirmed content. Works on the default scope or on one store view via `store_id`. |

### Navigation

| Tool | Class | Read-only | Description |
|------|-------|-----------|-------------|
| `admin_navigator` | `Service\Skills\Navigation\AdminNavigator` | Yes | Searches admin pages by keyword and returns direct URLs. Used for navigating to specific admin sections. |

---

## Slash Commands

Typing `/` in the chat input opens an autocomplete menu with two kinds of entries:

1. **Commands** — `/cache flush`, `/index status`, … These run directly against Magento through the
   assistant's tools, without a round-trip to the AI provider. They work even when no provider is
   configured and answer in a deterministic Markdown format.
2. **Skills** — `/cache_manager`, `/sales_data`, … Selecting one expands to a prompt
   ("Use the cache_manager skill to ") that the admin completes and sends to the assistant.

Both lists are filtered by what the admin types next and by what the admin is allowed to do.

### Built-in Commands

| Command | Does | Tool action |
|---------|------|-------------|
| `/cache flush` | Flushes all caches, including the cache storage | `cache_manager.flush` |
| `/cache clean <type> [type...]` | Cleans the given cache types, e.g. `config full_page` | `cache_manager.flush_type` per type |
| `/cache status` | Lists all cache types and whether they are enabled | `cache_manager.status` |
| `/index list` | Lists all indexers with their ID and mode | `indexer_manager.status` |
| `/index status` | Shows the status of all indexers and how many need a reindex | `indexer_manager.status` |
| `/index reindex [indexer_id...]` | Reindexes all indexers, or only the given indexer IDs | `indexer_manager.reindex_all` / `reindex` per ID |
| `/help` | Lists the commands available to the current admin | — |

A command without a subcommand (`/cache`) or with an unknown one prints its usage. Command
and subcommand names are case-insensitive. A slash message that matches no registered command
(`/revenue today`) is sent to the assistant as a normal prompt.

### How a Command Runs

```
Admin types "/cache clean config"
        │
        ▼
Controller\Adminhtml\Chat\Stream ── CommandRunner::isCommand() ── yes ──▶ CommandRunner::run()
        │                                                                       │
        │  persists the user message and the reply                              ▼
        │  like a normal turn; streams the reply as one "text" chunk    CacheCommand::execute('clean', ['config'])
        │                                                                       │
        ▼                                                                       ▼
   SSE: conversation → tool_status → text → done            ChatServiceInterface::executeConfirmedTools()
                                                              ├─ skill permission (PermissionChecker)
                                                              ├─ native Magento ACL (getMagentoAcl)
                                                              └─ cache_manager->execute([...])
```

The admin typed the exact action, so a write command needs no confirmation card. Everything else
is enforced exactly as for an AI-initiated tool call:

- `MagoAssistant_Mago::assistant_write` is required for write subcommands (`flush`, `clean`, `reindex`)
- the skill grant on the underlying tool decides which subcommands exist for the admin
  (a read grant on `cache_manager` shows only `/cache status`)
- the tool's native Magento ACL (`Magento_Backend::flush_cache_storage`, `Magento_Indexer::invalidate`, …)
  is checked on execution and returned as an error when missing

### Registering Custom Commands

Implement `MagoAssistant\Mago\Api\Command\CommandInterface` and add it to the
`CommandRegistry` via `di.xml`:

```xml
<type name="MagoAssistant\Mago\Service\Command\CommandRegistry">
    <arguments>
        <argument name="commands" xsi:type="array">
            <item name="server" xsi:type="object">Vendor\HostingIntegration\Command\ServerCommand</item>
        </argument>
    </arguments>
</type>
```

When the command wraps one of the assistant's tools, extend
`MagoAssistant\Mago\Service\Command\AbstractToolCommand`: declare `getToolName()`, list the
subcommands with `getSubcommands()` (name, argument hint, description, read/write) and map each
subcommand to a tool input in `execute()` through `runTool()`. Permission filtering, the
`tool_status` events and error rendering come for free; `renderTable()` formats tabular results.

`CacheCommand` and `IndexCommand` are the reference implementations.

---

## ACL & Permissions

### Resource Tree

```
Magento_Backend::admin
├── Magento_Backend::stores
│   └── Magento_Backend::stores_settings
│       └── Magento_Config::config
│           └── MagoAssistant_Mago::config          # Module configuration access
│
└── MagoAssistant_Mago::assistant                    # Parent resource
    ├── MagoAssistant_Mago::assistant_read           # Read operations
    ├── MagoAssistant_Mago::assistant_write          # Write operations
    ├── MagoAssistant_Mago::conversations            # Conversations screen (every admin's transcripts)
    │   └── MagoAssistant_Mago::conversations_delete
    ├── MagoAssistant_Mago::flags                    # Answer feedback (also needs conversations)
    │   ├── MagoAssistant_Mago::flags_export
    │   └── MagoAssistant_Mago::flags_delete
    ├── MagoAssistant_Mago::statistics               # Statistics and dashboard
    └── MagoAssistant_Mago::skills                   # Per-user skill permissions
        ├── MagoAssistant_Mago::skills_read
        └── MagoAssistant_Mago::skills_write
```

`page_form` declares `Magento_Backend::admin` as its floor, because the resource that matters is the one guarding the admin page the form is on, and that page comes from the request rather than the call's input. Its actions resolve the open page's route (and `write_fields`' navigation target) through `AdminRouteAcl` and refuse when the admin lacks that resource or the route cannot be resolved; see [form-access.md](form-access.md#the-pages-own-acl-resource-pageaccess).

`config_reader` and `config_writer` are not gated by `Magento_Config::config`: every call needs the resource of the section its path belongs to (`Magento_Config::web`, `Magento_Payment::payment`, `Magento_Config::config_admin`, ...), resolved from `system.xml` by `ConfigPathAccess` and checked again on the path `execute()` uses. `Magento_Config::config` only answers a call without a path.

### How It Works

1. **Every tool is gated by the assistant resources** (`assistant_read` for read actions, `assistant_write` for write actions), enforced per invocation by the tool path.
2. **Every call also declares what it touches**, through `getMagentoAcl(array $input)` on the tool and, for a skill, `getAclResource()` on the action. Both must allow the call: an action can only narrow what its skill requires, never replace it with something broader. `Service\Acl\ToolAccess` reads that declaration the same way wherever a tool is reached — the chat, the welcome screen's example questions, `mago:tool:verify` — and it is one of three things:
   - **a Magento resource id** (`Magento_Customer::manage`): the admin must hold it, exactly as the admin screen for that data requires. Where the data has an admin screen, derive the resource from it rather than naming it: `EntityRouteMap::getAclResource()` / `getListAclResource()` ask `AdminRouteAcl`, which resolves the route the way Magento's router does and reads `ADMIN_RESOURCE` off the controller — so the tool is gated by whatever Magento enforces on that screen today, and `cms/page/edit` comes out as `Magento_Cms::save` without anyone having to know that;
   - **`Acl::MAGO_PER_USER`**: the tool touches no Magento data (an external tracker, the assistant's own docs). It is gated by the per-user skill permission alone, and only by an explicit grant there — holding the assistant is not the same as having been given this tool;
   - **nothing** (`''` or `null`): the tool forgot to say. **It is refused for everyone.** An empty resource used to mean "no check", which is how a tool reading customer records came to be reachable by any admin with the chat grant (#148). `mago:tool:verify` fails on it.
3. **Read tools** require `assistant_read` — analytics queries, config reading.
4. **Write tools** require `assistant_write` — config changes, CMS updates, content generation.
5. **ACL is checked before execution**, not just at the API level. Even if the AI requests a tool, it won't execute if the admin user's role lacks the required resource.
6. **Admin roles** in Magento's `System > Permissions > User Roles` control which skills are available per user. An admin with only `assistant_read` will never see write tools offered by the AI — they are excluded from the tool definitions sent to the provider.

### Per-Role Behavior

| Role has | Tools available | Write confirmation |
|----------|----------------|-------------------|
| `assistant_read` | Read tools - each still only for the data the role's Magento resources cover (`customer_data` needs `Magento_Customer::manage`, `product_data` `Magento_Catalog::products`, ...) | N/A |
| `assistant_read` + `assistant_write` | Read and write tools, under the same Magento resources | Required for write tools |
| None | Chat only, no tools | N/A |

A tool declaring `Acl::MAGO_PER_USER` runs only for an admin with an explicit row for it under Stores > Mago Assistant > Skills & Permissions, whatever the role holds. Without one it stays in the model's tool list, with its read actions only when it has any (a write-only tool keeps its actions), so the model relays the refusal instead of answering with another tool; it is left out of the slash legend and the command menu. An explicit Disabled row hides it from the model as well. Declare `MAGO_PER_USER` for the whole tool, not for single actions: the legend, the menu and the advertised actions read the tool-level answer.

A tool implementing `OptInToolInterface` is off until granted in the same way, with two differences. It keeps its Magento resource: the row comes on top of the ACL instead of replacing it. And without a row it is left out of the model's tool list altogether, so nothing about it reaches the AI provider. It is for a tool Mago did not write, which a manifest tool always is (see [manifest-tools.md](manifest-tools.md), section 4); the tool's page on the Skills screen names the module it comes from, and the first grant is stored only with that notice confirmed.

### Per-User Skill Permissions

On top of role ACL, the **Skills** admin screen (Stores > Mago Assistant > Skills & Permissions) stores a per-admin-user permission per skill in the `mago_skill_permission` table: `disabled`, `read`, or `write`. `PermissionChecker` resolves these; when a user has no row for a skill, the role ACL above is the fallback, except for a per-user tool and a tool that is off until granted: those need a row of their own. Unknown values in a row are treated as `disabled` (fail closed).

Enforcement happens at three points, all keyed on the acting admin user id, which the chat controllers pass through `ChatService` into `ToolRegistry`:

1. **Advertising** — `ToolRegistry::getToolDefinitions($adminUserId)` excludes skills the user may not use at all. Availability requires the grant to cover the skill's least-privileged side: `read` suffices for read-only and mixed skills, write-only skills require `write`.
2. **Action filtering** — for a user with only a `read` grant, a mixed skill (e.g. `cms_data`) stays available but its advertised definition is narrowed to its read-only actions: the `action` enum, and for `ActionScopedToolInterface` tools also the description and the write-only parameters. The model is never told about actions the user cannot invoke.
3. **Execution** — `ToolRegistry::isCallAllowed($tool, $input, $adminUserId)` re-checks every invocation per action (`isReadOnlyAction($input)`), including tool calls executed via the Confirm flow. A missing user id routes through the ACL fallback rather than allowing everything.

Should the model nevertheless emit a write action the user may not perform, `ChatService` does not start the confirmation round-trip: the call is executed straight away, `executeTool()` returns the "Access denied" error as the tool result, and the loop continues so the model can answer within the same turn. The same holds for a native Magento ACL denial. JIT tool instructions (`getInstructions()`) are only injected after a call that was actually permitted.

The chat panel's slash-command legend is fed from `ToolRegistry::getEnabledTools($adminUserId)` with the same narrowed definitions, so an admin only sees the skills (and actions) they can invoke; a mixed skill is badged `read` when the admin lacks a write grant.

Per-user rows only apply to genuine admin users. Integration-token ids live in a different table than `admin_user`, so a colliding id must never select another admin's permission rows or conversations. The REST endpoints (`Model/WebApi/ChatManagement.php`) therefore require an admin user token: any other user type (`USER_TYPE_INTEGRATION`, customer, guest) receives an authorization error before any conversation or tool work happens.

Unlike the admin panel, the REST endpoints return message content with the privacy-mode values already in place. That content is untrusted: it can quote text a customer wrote (a review, a nickname) and markup the model was steered into writing. A REST client must show it as plain text, or sanitize it as strictly as the panel does (see `privacy-mode/README.md`).

`getAllTools()` / `getToolByName()` remain unfiltered — they serve the Skills admin UI and JIT instruction lookup, not tool access.

---

## Building Custom Skills

Third-party modules (hosting providers, PSPs, marketplace integrations) can register their own tools.

A module that already has a REST API needs no PHP for that: it declares its tools in `etc/mago_tools.xml`, and Mago
builds a `ManifestTool` per declaration that calls the module's `webapi.xml` routes through the internal API client.
The parts a review of what the model can reach has to read are classes of their own in `Service/Manifest`:
`LoadGuard` (what no manifest may declare), `ParamResolver` (what the model sent, held against the declared type,
enum and items), `RouteGuard` (a value may not move a call to another route), `StepRequest` (the body and store view of a call) and `CallPreview` (the calls
shown on the confirmation card, built from the same `ParamResolver` and `StepRequest` as the calls themselves).
The module keeps no dependency on Mago, so it installs on stores without it; see [manifest-tools.md](manifest-tools.md).
A manifest tool implements `OptInToolInterface`: it is off until an admin is given it under Skills & Permissions (see Permissions below).
`ToolRegistry` takes these from `ToolProviderInterface` implementations after the tools `di.xml` lists, and a provided
tool whose name a listed tool already has is left out.

For a tool that needs PHP, the quickest route is `bin/magento mago:tool:create` to scaffold the module and `bin/magento mago:tool:verify` to check
it; [building-a-tool.md](building-a-tool.md) is the step-by-step guide. The steps below show what the scaffold contains.

### Step 1: Implement `ToolInterface`

```php
<?php

declare(strict_types=1);

namespace Vendor\HostingIntegration\Service\Tool;

use MagoAssistant\Mago\Api\Tool\ToolInterface;
use MagoAssistant\Mago\Service\Privacy\PiiClass;

class ServerStatus implements ToolInterface
{
    public function getName(): string
    {
        return 'server_status';
    }

    public function getDescription(): string
    {
        return 'Get current server performance metrics including CPU, memory, disk usage, and PHP worker status.';
    }

    public function getParameterSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'metric' => [
                    'type' => 'string',
                    'enum' => ['overview', 'php_workers', 'disk', 'database'],
                    'description' => 'Specific metric category to retrieve'
                ]
            ],
            'required' => ['metric']
        ];
    }

    public function execute(array $params): array
    {
        // Your implementation — call hosting API, read server stats, etc.
        return [
            'cpu_usage' => 42.5,
            'memory_usage' => 68.2,
            'disk_usage' => 55.0,
            'php_workers_active' => 12,
            'php_workers_total' => 20
        ];
    }

    public function isReadOnly(): bool
    {
        return true; // No side effects
    }

    public function isReadOnlyAction(array $input): bool
    {
        return $this->isReadOnly();
    }

    public function getInstructions(): string
    {
        return ''; // Return detailed instructions here if needed (injected JIT)
    }

    public function getMagentoAcl(array $input = []): string
    {
        // The Magento resource guarding the data this touches; mixed tools switch on
        // $input['action']. A tool that touches no Magento data returns Acl::MAGO_PER_USER.
        // Never '': an empty declaration is refused for everyone.
        return 'Vendor_HostingIntegration::server_status';
    }

    public function getFieldClassification(string $action = ''): array
    {
        // Required since 2.0.0: how each output field crosses to the LLM. Undeclared
        // is never public (stripped). See docs/privacy-mode/README.md for the cookbook.
        return [
            'cpu_usage' => [PiiClass::PUBLIC],
            'memory_usage' => [PiiClass::PUBLIC],
            'disk_usage' => [PiiClass::PUBLIC],
            'php_workers_active' => [PiiClass::PUBLIC],
            'php_workers_total' => [PiiClass::PUBLIC],
        ];
    }
}
```

### Step 2: Register via `di.xml`

```xml
<!-- Vendor/HostingIntegration/etc/di.xml -->
<config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
        xsi:noNamespaceSchemaLocation="urn:magento:framework:ObjectManager/etc/config.xsd">

    <type name="MagoAssistant\Mago\Service\Tool\ToolRegistry">
        <arguments>
            <argument name="tools" xsi:type="array">
                <item name="server_status" xsi:type="object">
                    Vendor\HostingIntegration\Service\Tool\ServerStatus
                </item>
            </argument>
        </arguments>
    </type>
</config>
```

That's it. The `ToolRegistry` picks up the new tool, includes it in AI provider calls, and handles execution within the existing conversation loop.

### Step 3: Declare the ACL resource

Every tool declares one (see [Access control](#acl--permissions)); a tool whose data has no Magento screen of its own declares a resource of its module, so a role can be given or denied exactly this:

```xml
<!-- Vendor/HostingIntegration/etc/acl.xml -->
<config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
        xsi:noNamespaceSchemaLocation="urn:magento:framework:Acl/etc/acl.xsd">
    <acl>
        <resources>
            <resource id="Magento_Backend::admin">
                <resource id="MagoAssistant_Mago::assistant">
                    <resource id="Vendor_HostingIntegration::server_status"
                              title="Hosting - Server Status" sortOrder="100"/>
                </resource>
            </resource>
        </resources>
    </acl>
</config>
```

### Step 4: Add config toggle (optional)

Add a `system.xml` field under `Stores > Configuration > Mago Assistant > Tools` so store admins can enable/disable your tool independently.

### Guidelines for Tool Authors

- **Keep `getDescription()` short** (~100 tokens). The LLM sees every tool's description on every request. Be specific about what the tool does, but save the detail for `getInstructions()`.
- **Put domain knowledge in `getInstructions()`** — formatting rules, edge cases, enum explanations, example queries. These are only injected when your tool is called, so they don't pollute the base prompt.
- **`getParameterSchema()` must be valid JSON Schema** — the LLM uses this to construct the call. Include `description` on each property.
- **Return structured data** — arrays with clear keys. Avoid returning raw HTML or unstructured text.
- **Keep responses under 4,000 tokens** — output beyond the limit is truncated. If your tool can return large datasets, support pagination or filtering via parameters.
- **Include `_links` for navigable records** — if your tool returns orders, products, or other admin-viewable entities, add a `_links` array so the admin can click through to the relevant page.
- **Set `isReadOnly()` correctly** — if your tool has any side effects (writes, API calls that change state), return `false`. This triggers the user confirmation flow.
- **Classify every output field** (`getFieldClassification()`, required since 2.0.0) — the privacy filter strips any field you do not declare, so an incomplete map silently empties your tool's output. Fields that can carry personal data are `PiiClass::STRIP` (or `TOKENISE` for bare linkable ids); see `docs/privacy-mode/README.md` for the four canonical shapes.
- **Depend on an optional module? Implement `AvailabilityAwareToolInterface`** — return `false` from `isAvailable()` when the module is off, and the registry leaves the tool out entirely. Do not inject services of that module in the constructor: the registry instantiates every tool, so a missing dependency breaks all of them. `Service\Skills\Inventory\StockLevelMsi` shows the pattern.
- **Never return secrets** — API keys, passwords, tokens should never appear in tool output. They would be sent to the LLM.
- **Handle errors gracefully** — throw exceptions with clear messages. The ChatService catches them and reports to the user.

---

## Examples

### Hypernode Hosting Skill

A hosting provider like Hypernode could register multiple tools as a single skill area:

```xml
<type name="MagoAssistant\Mago\Service\Tool\ToolRegistry">
    <arguments>
        <argument name="tools" xsi:type="array">
            <item name="hypernode_server_status" xsi:type="object">
                Hypernode\MagentoIntegration\Service\Tool\ServerStatus
            </item>
            <item name="hypernode_php_config" xsi:type="object">
                Hypernode\MagentoIntegration\Service\Tool\PhpConfig
            </item>
            <item name="hypernode_varnish_status" xsi:type="object">
                Hypernode\MagentoIntegration\Service\Tool\VarnishStatus
            </item>
            <item name="hypernode_cron_status" xsi:type="object">
                Hypernode\MagentoIntegration\Service\Tool\CronStatus
            </item>
        </argument>
    </arguments>
</type>
```

This enables conversations like:

> **Admin:** "My site feels slow today, what's going on?"
> **Assistant:** Let me check your server metrics.
> *[calls `hypernode_server_status`]*
> Your CPU usage is at 94% and 18 of 20 PHP workers are active. Let me check what's causing the load.
> *[calls `hypernode_cron_status`]*
> The `catalog_product_flat_reindex` cron job has been running for 47 minutes. This is consuming most of your PHP workers. You could wait for it to complete, or I can check if there's a stuck index process.

### Mollie Payments Skill

A PSP like Mollie could expose payment insights:

```xml
<type name="MagoAssistant\Mago\Service\Tool\ToolRegistry">
    <arguments>
        <argument name="tools" xsi:type="array">
            <item name="mollie_payment_methods" xsi:type="object">
                Mollie\Payment\Service\Tool\PaymentMethods
            </item>
            <item name="mollie_transaction_status" xsi:type="object">
                Mollie\Payment\Service\Tool\TransactionStatus
            </item>
            <item name="mollie_settlement_report" xsi:type="object">
                Mollie\Payment\Service\Tool\SettlementReport
            </item>
        </argument>
    </arguments>
</type>
```

Example conversation:

> **Admin:** "A customer says their iDEAL payment failed but we received an order. What happened?"
> **Assistant:** Let me look up the order and check the payment status.
> *[calls `sales_data` with `recent_orders`]*
> *[calls `mollie_transaction_status`]*
> Order #100004521 has status "processing" in Magento but the Mollie transaction `tr_abc123` shows status `expired`. This means the payment webhook hasn't been received yet. The payment was initiated but not completed. I'd recommend checking the webhook URL configuration and resyncing this order's payment status.

---

## MCP Compatibility

### Current State

The module implements its own tool protocol via `ToolInterface`. This is conceptually similar to the [Model Context Protocol (MCP)](https://modelcontextprotocol.io/) but is not MCP-compliant.

### Mapping to MCP

The architecture was designed to be adaptable to MCP:

| Mago Assistant | MCP Equivalent |
|----------------|----------------|
| `ToolInterface` | MCP Tool |
| `ToolRegistry` | MCP Server (tool provider) |
| `getParameterSchema()` | MCP `inputSchema` |
| `execute()` | MCP tool handler |
| `getDescription()` | MCP tool description |
| `isReadOnly()` | MCP `readOnlyHint` annotation |

### Future: MCP Server Mode

A future version could expose the `ToolRegistry` as an MCP server, allowing external AI clients (Claude Desktop, Cursor, other MCP-compatible tools) to use Magento skills directly:

```
┌─────────────────┐         MCP (stdio/SSE)        ┌────────────────────┐
│  External AI     │ ◀──────────────────────────── │  Magento MCP       │
│  (Claude Desktop)│                                │  Server            │
└─────────────────┘                                │  ┌──────────────┐  │
                                                    │  │ ToolRegistry │  │
                                                    │  └──────────────┘  │
                                                    └────────────────────┘
```

This would require:

1. An MCP server transport layer (SSE endpoint or stdio bridge)
2. Authentication via Magento admin tokens or integration tokens
3. ACL mapping from MCP client identity to Magento admin roles
4. A manifest endpoint exposing available tools in MCP format

The existing `ToolInterface` methods map 1:1 to MCP tool definitions, making this a transport-layer change rather than an architectural rewrite.

---

## Configuration

### Admin UI Location

`Stores > Configuration > Mago Assistant`

### Sections

#### General
| Path | Description | Default |
|------|-------------|---------|
| `mago/general/enabled` | Enable/disable the module | No |

#### AI Provider
| Path | Description | Default |
|------|-------------|---------|
| `mago/api/ai_service` | Row id of the `MageOS_AiBase` service to run on; empty means the first usable one | — |
| `mago/api/max_tokens` | Maximum response tokens | `4096` |
| `mago/api/streaming` | Enable SSE streaming | Yes |

#### Chat Behavior
| Path | Description | Default |
|------|-------------|---------|
| `mago/chat/system_prompt` | System instruction sent with every request | — |
| `mago/chat/max_tool_iterations` | Max tool execution loops per message | `10` |

#### Tools
| Path | Description | Default |
|------|-------------|---------|
| `mago/tools/max_response_tokens` | Estimated token cap per tool result before truncation | `4000` |
| `mago/tools/coupon_codes_per_confirmation` | Maximum coupon codes per confirmation across all rules | `100` |
| `mago/tools/product_links_per_confirmation` | Maximum product link changes per confirmation across all link types | `200` |

#### Debug & Logging
| Path | Description | Default |
|------|-------------|---------|
| `mago/debug/debug` | Debug log, and full request/response payloads in the usage log | No |
| `mago/debug/payload_retention_days` | Days before a daily cron removes stored payloads from the usage log (0 keeps forever); token statistics are never deleted | `30` |

#### Per-Tool Toggles (Not implemented)

> **Status: Not planned** — Per-tool config toggles are superseded by the DB-based `PermissionChecker` system which provides per-user granularity. No additional config UI needed.

~~Third-party tools can add their own toggles under the same section.~~

---

## Data & Privacy

### What Goes to the LLM

| Data type | Sent to LLM | Notes |
|-----------|-------------|-------|
| Admin user messages | Yes | The conversation itself |
| Tool definitions (names, descriptions, schemas) | Yes | So the LLM knows what tools are available |
| Tool execution results | Yes | The LLM needs results to formulate its response |
| Sales aggregates (revenue, counts, AOV) | Yes | Via `sales_data` tool |
| Product catalog data (SKU, name, price, status) | Yes | Via `product_data` tool |
| CMS content (page/block HTML) | Yes | Via `cms_data` tool |
| Config values (non-sensitive paths) | Yes | Via `config_reader` tool |

### What Never Goes to the LLM

| Data type | Protection mechanism |
|-----------|---------------------|
| API keys, secrets, passwords, tokens, usernames | Blocked path names in `ConfigPathAccess` (`ConfigReader`, `ConfigWriter`) |
| Payment configuration (`payment/*`), Mago's own settings (`mago/*`) | Hardcoded path block in config tools |
| Encrypted and password config fields | Blocked by the field's `system.xml` type or backend model (subclasses and virtual types of `Encrypted` included; a backend model that resolves to no class is blocked too) |
| Config values Magento marks sensitive | Returned as `masked_value`, tokenised by the privacy filter |
| Customer PII (names, emails, addresses) | Privacy mode (see `privacy-mode/README.md`): every tool classifies its output fields; direct identifiers are stripped, bare linkable ids are tokenised, undeclared fields never pass |
| Admin passwords | Never exposed via any tool |
| Database credentials | Blocked by sensitive path detection |

### Sensitive Path Blocking

The `ConfigReader` and `ConfigWriter` tools block any config path containing:

- `key`
- `secret`
- `password`
- `token`
- `credential`
- `private`
- `encrypt`
- Any path under `payment/*`

### Data Flow

```
Admin types message
       │
       ▼
┌──────────────┐
│ ChatService   │ ── adds system prompt + tool definitions
│               │ ── sends to AI provider API
└──────────────┘
       │
       ▼
┌──────────────┐
│ AI Provider   │ ── processes on provider's infrastructure
│ (Anthropic/   │ ── returns text + tool calls
│  OpenAI)      │
└──────────────┘
       │
       ▼
┌──────────────┐
│ Tool          │ ── executes against Magento database/APIs
│ Execution     │ ── result sent back to AI provider for next iteration
└──────────────┘
       │
       ▼
  Response displayed to admin
```

### Recommendations for Store Owners

- **Review the system prompt** — it's sent with every request. Don't include credentials or internal URLs.
- **Disable unused tools** — if you don't need CMS editing via the assistant, disable `cms_data`.
- **Use ACL roles** — give catalog managers `assistant_read` only. Reserve `assistant_write` for senior admins.
- **Audit conversations** — conversations are stored in `mago_conversation` and `mago_message` tables. Review periodically.
- **Usage log** — `mago_usage_log` always records token counts and skill names for accounting. The full request/response payloads are only stored while Debug Mode is on, and a daily cron removes stored payloads older than `mago/debug/payload_retention_days` (default 30 days).
- **Be aware of AI provider data policies** — messages and tool results are processed by the selected AI provider (Anthropic or OpenAI). Review their data retention and usage policies.
