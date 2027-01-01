# Extending Mago

How another module builds on Mago without editing it, and what Mago promises not to break.

## What is `@api`

A class or interface marked `@api` in its docblock is a contract for other modules. Everything else
(`Model`, `Service`, `Controller`, `Block`, templates, JS modules, CSS class names) is internal and can
change in any release.

Today the PHP contracts are the interfaces under `Api/`, including:

| Contract | Use it for |
| --- | --- |
| `Api\ChatServiceInterface` | Ask the assistant from code, for example a workflow action calling `processMessage()` with a null conversation id |
| `Api\ConversationRepositoryInterface` | Read and write conversations and messages, scoped to an admin user |
| `Api\Tool\*`, `Api\Skill\*` | Add tools and skills, see [building-a-tool.md](building-a-tool.md) and [skills-architecture.md](skills-architecture.md) |
| `Api\Config\RepositoryInterface`, `Api\Privacy\*`, `Api\Command\*` | Configuration, privacy classes, slash commands |
| `Api\Guardrail\*` | Allow or deny a write through Mago with a merchant rule, see [Guardrails](#guardrails) |

Some methods on an `@api` interface are marked as the confirmation card's own protocol. They are
frozen with the rest, but you should not call them from another module. The docblock of the interface
says which.

## Versioning promise

Mago follows semantic versioning for `@api` code:

- A patch or minor release does not remove or change the signature of an `@api` method, and does not
  change what it documents.
- A minor release may add methods to an interface only when the change is documented, because a class
  implementing the interface must then add them. Prefer *calling* `@api` interfaces over implementing
  them.
- A method is deprecated with `@deprecated` and a `@see` to its replacement, and stays for at least
  one minor release. Removal happens in a major release.
- Anything not marked `@api` carries no promise.

## Plugin or seam

| You want to... | Use |
| --- | --- |
| Observe something (log it, measure it, react after it) | A Magento plugin. Mago does not promise to keep an internal method's shape, so keep the plugin tolerant |
| Change behaviour, or enforce a rule that must hold (who may act on a conversation, what goes in the prompt) | An `@api` seam: an interface Mago calls and you register with in `di.xml` |

If the behaviour you need has no seam, open an issue instead of plugging an internal class: a plugin
on a private detail breaks silently, a seam breaks loudly and is covered by a test.

## Guardrails

A guardrail enforces a merchant rule on writes through Mago, such as "Marketing may create cart price
rules with at most 30% off". Implement `Api\Guardrail\GuardrailInterface` and register it on
`MagoAssistant\Mago\Service\Guardrail\Guardrails` in `di.xml`. A complete example module that does
exactly this is in [examples/Vendor_MagoDiscountCap](examples/Vendor_MagoDiscountCap).

```php
public function evaluate(ActionContext $context): GuardrailDecision
{
    if ($context->toolName === 'coupon_manager' && $context->action === 'create_rule'
        && ($context->arguments['discount_type'] ?? 'percent') === 'percent'
        && (float)($context->arguments['discount_amount'] ?? 0) > 30
    ) {
        return GuardrailDecision::deny('Your role may create cart price rules with at most 30% off.');
    }

    return GuardrailDecision::allow();
}
```

What Mago does with it:

- **When**: for every write that needs confirmation, after Mago's own permission checks. Once before
  the card is shown (`ActionContext::PHASE_PROPOSAL`), and again with current rules and store data
  just before the confirmed calls run (`PHASE_CONFIRMATION`). Admin chat, REST and slash commands are
  checked the same way.
- **Arguments**: your guardrail sees the arguments as the model or the slash command gave them. Treat
  a missing value the way the tool does: `create_rule` saves a rule without `discount_type` as a
  percentage and refuses a type it does not know.
- **Deny**: the admin and the model get your reason and can revise the request; the write does not
  happen. A denied write never reaches the card: when the model proposes it together with writes you
  allow, none of them goes to the card and the model proposes the allowed ones again. When one call
  of a confirmed selection is denied, none of the selected calls runs. Unticked
  calls stay skipped.
- **Several guardrails**: every one is asked, and any denial wins, whatever the order of
  registration. A guardrail that throws blocks the write; the exception goes to the log and the
  admin is told the rule could not be checked.
- **Allow**: changes nothing. Permissions, skill access and the confirmation card stay in force: a
  guardrail can only take away.
- **No guardrails**: every write behaves as before.

`ActionContext` holds the acting admin, the tool, the action, the arguments the action takes (with real
values instead of privacy tokens) and the phase. An update only holds what changes, so look up the
saved record for the rest: in the example, an update of the amount alone is checked against the rule's
saved percentage type. Never change anything in `evaluate()`, and keep personal data and secrets out of
the reason.

## The JavaScript contract

The chat in the browser is built to be mounted by more than one page. Only what is listed here is
`@api` for JavaScript; every other module under `js/chat/`, and every element id and CSS class not named
here, is internal.

| Piece | Where | What it is |
| --- | --- | --- |
| `createChat(options)` | `MagoAssistant_Mago/js/chat/create-chat` | Mounts one chat on the conversation markup it finds under `options.root` and returns its API |
| Host object | `options.host` | What the chat needs from the page it sits on |
| Events | `chat.on()` | What the chat tells its host |
| `MagoUI.register()` | `MagoAssistant_Mago/js/mago-ui` | Adds an answer widget, see [widgets.md](widgets.md) |
| `window.MAGO_CONFIG` | `chat/bootstrap.phtml` | The endpoints and settings the chat reads |
| Theme tokens, `.is-embedded` | CSS | How a host themes and places the chat |

### Mounting

```js
var chat = createChat({
    root: document,                 // where #mago-messages, #mago-input, ... are looked up
    config: window.MAGO_CONFIG,     // the server's settings; see "Config" below
    ui: window.MagoUI,              // the widget builders
    host: myHost,                   // optional
    requestContext: function () {   // optional: namespaced data sent with every message
        return {myModule: {projectId: 5}};
    }
});
```

`requestContext` is read when a message is sent. Keep your data under your own key, so two modules never
collide. The server gives each key to the prompt contributors that ask for it (see
`PromptRequestContextInterface`), and treats it as untrusted input. A function that throws is ignored: sending
a message never depends on it.

`createChat` returns `null` when `root` has no `#mago-chat`. Render the conversation markup with the
`chat/conversation.phtml` partial (the panel does the same), so the ids the core looks up exist.

The returned API:

| Member | Does |
| --- | --- |
| `getConversationId()` | The id of the conversation on screen, or `null` |
| `loadConversation(id, title)` | Shows a stored conversation |
| `newChat()` | A blank conversation with the welcome state |
| `ask(text)` | Sends `text` as the admin's next message, as if typed. Ignored while an answer is still arriving |
| `clearConversation()` | Forgets the conversation on screen without the welcome state (it was deleted) |
| `showGreetingIfEmpty()`, `focusInput()`, `hideSlashMenu()` | Small helpers for a shell around the chat |
| `on(event, fn)`, `off(event, fn)` | Events; `on` returns the unsubscribe function |
| `destroy()` | Unbinds everything the chat bound and drops its listeners. Requests already under way finish silently. The elements stay yours to remove |
| `sessionLog` | The "changes this session" log (`read`, `render`, `hasEntries`) |

### Events

| Event | Payload | When |
| --- | --- | --- |
| `title` | `{title}` | A conversation was loaded (empty when the welcome state is shown) |
| `stream-end` | `{conversationId}` | A turn finished, failed to connect, or a confirmed action finished |
| `confirmation-pending` | `{messageId, conversationId}` | A confirmation card appeared |
| `confirmation-resolved` | `{messageId, outcome}` | `outcome` is `confirmed`, `failed`, `rejected`, or `superseded` when a newer message replaced the card before it was answered |
| `state` | `{}` | Something a shell stores across page loads may have changed |

A listener that throws never changes what the chat does: each runs on its own, and the error is
rethrown outside the chat's flow so it reaches `window.onerror`.

### Host

The host is what ties the chat to a page. A chat mounted without a
host gets the "not available here" answers, so it sees no form, cannot write to one and cannot
navigate. The admin side panel's host is `js/chat/panel-host.js`; read it as the reference.

| Member | Purpose |
| --- | --- |
| `start(ctx)` | Called once; `ctx` has the hooks `addAssistantMessage(text)` and `reportOutcome(result)` |
| `formAccess()` | The form bridge for the open form, or `null` |
| `pageContext()` | A description of the page the admin is on, sent with their message, or `null` |
| `whenSettled(callback)` | Calls back once the page is ready to be acted on |
| `applyDirective(directive, onOutcome)` | Applies a `form_write` or `form_navigate` directive and reports the outcome |

### Config

`window.MAGO_CONFIG` holds Mago's endpoint urls, limits and translations, plus whatever other modules
add through `Api\PanelConfigProviderInterface`. Core keys win: a provider can add keys but never
replace one of Mago's. The keys the JavaScript reads:

| Key | Effect |
| --- | --- |
| `expandUrl` | When set, the side panel's expand button goes there on the conversation on screen (`?chat=<id>` is added) instead of widening the panel. It must be on the same origin; anything else is ignored and the old full-size mode is used |

### Loading order

Magento applies requirejs mixins only to modules required after its `mixins` module has wrapped
`require()`. `chat/bootstrap.phtml` therefore requires `mixins` first, then `mago-ui`, then the panel.
Register widgets from a mixin on `MagoAssistant_Mago/js/mago-ui` (`MagoUI.register()`), never from a
script that runs before it, or the mixin may not apply. A page that mounts the chat itself should
render `bootstrap.phtml` (or follow the same order) so conversations reopened from history draw your
widgets too.

### CSS

- The theme is a set of `--mago-*` custom properties (for example `--mago-ink`, `--mago-surface`,
  `--mago-sunset`, `--mago-hairline`), emitted by `chat/theme-tokens.phtml`. A host may set them on a
  wrapper to restyle the chat.
- The side panel is `position: fixed` at 440px. To place the chat in the page flow, add
  `is-embedded` to `#mago-chat`: it becomes static, fills the box its host gives it, and loses the
  slide-in, border and shadow. Core never sets the class.
