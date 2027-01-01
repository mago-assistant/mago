# Field Assist

> **Status:** Implemented — `MagoAssistant_Mago`

Field assist puts the assistant on the form field you are working on. Click a field on an admin
form and the Mago icon appears in front of its label. Click it, or press **Ctrl+I** (**Cmd+I** on a
Mac) in the field, and a small popover opens under the field. Ask for a value or ask a question:

| On the field | Ask | You get |
|---|---|---|
| Price | "Add 15%" | A preview: 19.99 → 22.99, "19.99 plus 15%" |
| Meta Description | "Write a good meta description" | A preview of the new text, with its length against the field's limit |
| Coupon Code (cart price rule) | "Come up with a code for this rule" | A preview of the code |
| Visibility | "What does this do?" | A short answer, no preview |
| Weight | "Find the weight" | An honest "I can't know that from this form", no invented number |

## For administrators

### Nothing changes until you use the value, nothing is saved until you click Save

A proposal is a preview next to the field: what it holds now and what it would hold. **Use this
value** puts it in the field, the same way typing it would, and highlights it. A line under the
field then says "Changed by Mago, not saved yet" with an **Undo** that stays until you leave the
page or change the field yourself. **Discard** drops the proposal. Nothing is written to Magento
until you click Save on the page, so Magento's own validation and ACL checks run as always.

Not what you wanted? Ask a follow-up in the same popover ("shorter", "more formal"): it refines the
last proposal. **Stop** cancels a slow answer and keeps your question.

A proposal can touch more than the field you clicked ("add 15% to the price and the special
price"). Every field it touches is listed in the preview before you apply it.

### A whole record from one sentence

When a request describes the whole record, field assist fills in everything it implies in one
proposal, not only the field you clicked. On a new cart price rule, "a rule that gives 10% off
men's tees when the cart total is above 50" proposes the name, description, discount, websites,
customer groups and label, **and** the Conditions ("subtotal is more than 50") and the "Apply to"
items (category Men > Tops > Tees). The note lists what it assumed ("All websites and customer
groups, no coupon"). When a name matches more than one thing (three "Tees" categories), it asks
which one first.

A catalog price rule works the same way: "10% off all bags" proposes the fields and the
Conditions (category Gear > Bags), which on a catalog price rule decide which products get the
discount.

The conditions land in Magento's own condition builder, opened for you, so you can change any of
them (click "50", type 75) before you save. Undo puts back the conditions that were there. They are
rendered by Magento itself, so Save stores them exactly as if you had clicked them together.

### How the preview reads

- A short field shows the old value crossed out and the new value under it.
- A select shows option labels, not ids.
- A multiselect (categories, websites) lists what is added and what is removed.
- A textarea shows a word diff and the character count, with the field's limit and recommended
  range, also the ones Magento only states in the field's note (meta description: at most 255,
  150 to 160 recommended). Over the limit, the main button becomes **Shorten**.
- A change that would leave the field as it is, is left out.

### Which fields get the icon

Every field of a UI component form the assistant may read (product, category, CMS page and block,
cart and catalog price rules, and any third-party form built the same way), except:

- fields on customer, order, invoice, shipment, credit memo, admin user and newsletter subscriber
  forms (the [form deny list](form-access.md#which-forms-are-off-limits));
- hidden fields, password and other secret fields;
- disabled fields, and the design configuration fields `config_writer` never changes. A store view
  field that follows the default value does get the icon: using a proposal there unticks "Use
  Default Value", which the preview says, and Undo ticks it again;
- rich text fields (TinyMCE and Page Builder), for now: no icon, and a proposal made on another
  field is refused when it touches one. The chat can still write them;
- a field holding more than 20,000 characters keeps its icon, but a question on it is refused
  before anything is sent: the model would only see part of the value, and its proposal would
  replace the whole field.

Stores > Configuration (system configuration) is not a UI component form and has no icon yet.

### It does not make things up

Field assist is told never to invent facts. A weight, dimensions, an EAN or GTIN, a material or a
supplier price is only proposed when it comes from the form itself, from store data a tool returned,
or from an image attached in the chat. Otherwise it says it cannot know, and where to look.
Creative and derived values (a code, a meta description from the product name, a calculation) are
what it is for. The note under the preview says where a value came from.

### Who can use it

Field assist needs the `MagoAssistant_Mago::assistant_read` resource, the same as the chat. Proposing
values follows the admin's write access to `page_form`: the `MagoAssistant_Mago::assistant_write`
resource, or a write grant under Skills & Permissions. An admin without it gets the icon too, but
the popover only answers questions.

### Continuing in the chat

Every question you ask on one page goes into one conversation, so a follow-up ("make it shorter")
knows what came before. **Open in chat** continues that conversation in the chat panel. Field
assist conversations are listed under Conversations with **Started From: Field assist**, and
Statistics shows their requests, tokens and cost next to the chat's.

### Configuration

`Stores > Configuration > Mago Assistant > Field Assist`

| Field | Config path | Default | Purpose |
|---|---|---|---|
| Enabled | `mago/inline/enabled` | `1` | Show the icon on form fields |
| AI Service | `mago/inline/ai_service` | Same as chat | The AI service field assist runs on. Short questions often do fine on a faster, cheaper model |

Field assist is on by default, like the chat bar.

## For developers

### The request

The popover posts to the chat's own stream endpoint (`mago/chat/stream`) with the usual
`message`, `conversation_id` and `page_context`, plus an `inline` part naming the field:

```json
{
  "inline": {
    "path": "data.product.meta_description",
    "value": "the full, untruncated value",
    "validation": {"max_text_length": 255}
  }
}
```

`InlineTurnStarter` turns that into a `FocusedField` through `InlineRequestNormalizer`. The field is
looked up in the page context, which `PageContextNormalizer` already checked against `FormPolicy`
and the snapshot caps, so a field the snapshot left out or redacted can never be the subject of a
turn. Only the full value and the validation rules come from the `inline` part itself. A request
naming a hidden, secret, disabled, rich text or unknown field, or one whose value is over 20,000
characters, is refused before anything is stored. Slash commands are not run in a field assist turn.

### What changes during a field assist turn

`InlineTurn` is the request-scoped flag. While it is set:

| Where | What | How |
|---|---|---|
| Tools | Only the tools listed in `InlineToolSet`'s `allowedToolNames` (di.xml), cut down to their read actions, plus `field_assist` | `Plugin\Inline\RestrictToolsDuringInlineTurn` on `ToolRegistry` |
| Writes | Any write action is refused, before a confirmation card could be built | `Plugin\Inline\RefuseWritesDuringInlineTurn` on `ToolCallGate` |
| Prompt | The field assist rules and the focused field, as JSON | `Model\Ai\InlinePromptContribution`, a prompt contributor |
| Prompt | No answer widget guide | `Plugin\Inline\SkipAnswerWidgetsDuringInlineTurn` |
| AI service | The Field Assist AI service, when one is picked | `Plugin\Inline\UseInlineAiService` |
| Conversation | A new conversation is tagged `source = inline` | `Model\Conversation\ConversationSource` |

The source is stored on the conversation, once, so the usage statistics split by where a
conversation started: turns sent after "Open in chat" still count as field assist.

Add a read tool to field assist through di.xml:

```xml
<type name="MagoAssistant\Mago\Service\Inline\InlineToolSet">
    <arguments>
        <argument name="allowedToolNames" xsi:type="array">
            <item name="vendor_tool" xsi:type="string">vendor_tool</item>
        </argument>
    </arguments>
</type>
```

### Price rule conditions

On `sales_rule_form` (cart price rules) `propose_values` also takes `rule_conditions` and
`rule_actions`; on `catalog_rule_form` (catalog price rules) it takes `rule_conditions` only, in the
product rule grammar of the cart rule's `rule_actions`, since a catalog rule's one tree says which
products get the discount. Both are in the vocabulary `coupon_manager` uses (`RuleConditionVocabulary`), and they are checked by its
`RuleConditionValidator` (shape, and that every category, attribute and country exists) and
described by its `RuleConditionDescriber`. On other forms the parameters are not in the schema at
all, so their long description costs no tokens there.

`RuleTreeRenderer` builds the tree with `RuleConditionBuilder`, turns it into the flat shape the
form posts (`RuleTreePostFormat`: `"1"`, `"1--1"`, ...), loads it into an unsaved `Rule` with the
id of the rule on screen, and renders Magento's own Conditions and Actions tab blocks for it (for a catalog rule: the cart
rule's product classes swapped for `Magento\CatalogRule\Model\Rule\Condition\*`, and the catalog
rule's Conditions block). `Magento_CatalogRule` is optional, so its rule is created through
`CatalogRuleServices` when needed, never injected. The
directive carries that HTML per tree (`rule_trees`). In the browser, `inline-assist/rule-trees.js`
opens the section (Magento only renders a collapsed section's tree once it is opened), swaps the
form's tree for the new one and gives it its own `VarienRulesForm`, so it is editable as usual. The
old tree is kept, with its script object, for Undo. Magento's form re-reads every
`[data-form-part]` input when it validates on Save, so the new tree's inputs are what is saved.

### `field_assist`: proposing, not writing

`field_assist` (`Service/Skills/Form/FieldAssist.php`) has one action, `propose_values`. It is not in
the `ToolRegistry` list, so the chat, the Skills grid and the slash legend never see it. It is
read-only on purpose: it checks every change through `ProposedChangeValidator` (the field is on the
form, visible, enabled, not rich text and not write-blocked; a select value is one of its options;
a value is at most 20,000 characters; no control character and no privacy token the vault could not
resolve, in the values, the condition trees or the note) and the page's own ACL resource through
`PageAccess`, then hands the browser an `inline_proposal` directive through the same
`client_directive` channel `write_fields` uses:

```json
{
  "type": "inline_proposal",
  "target": {"namespace": "product_form", "entity_type": "product", "entity_id": "42", "store_id": "", "is_new": false},
  "focused_path": "data.product.price",
  "note": "19.99 plus 15%",
  "changes": [
    {"path": "data.product.price", "label": "Price", "type": "input", "previous_value": "19.99", "value": "22.99", "clear_use_default": false}
  ]
}
```

A proposal is shown whole or refused, never cut short: one with more than 20 changes, a value over
20,000 characters, or a change whose value is not a single string is refused with a reason the model
can act on.

The model is only told `{"proposed": true, "field_count": 1}`. "Use this value" hands the changes to
`form-bridge.js`'s `apply()` as an ordinary `form_write` directive, so the target check, the
"Use Default Value" handling, the highlight and the staging are exactly those of a confirmed
`write_fields`. The administrator's click on "Use this value" takes the place of the confirmation card:
nothing is persisted either way until they click Save.

### The browser side

| File | Does |
|---|---|
| `view/adminhtml/web/js/inline-assist.js` | Icon, Ctrl/Cmd+I, popover, Use this value, Undo, Open in chat |
| `view/adminhtml/web/js/inline-assist/stream.js` | Posts the message and reads the SSE events |
| `view/adminhtml/web/js/inline-assist/preview.js` | Renders the preview per field kind, word diff included |
| `form-bridge.js` `isAssistableField()`, `describeField()`, `fieldAt()` | Which fields get the icon, and what is sent about them |

`chat-panel.js` loads `inline-assist.js` only when `MAGO_CONFIG.inlineAssist.enabled` is true
(published by `Model\Inline\PanelConfig`, a panel config provider).

### Known limits

- Rich text fields (TinyMCE, Page Builder) and Stores > Configuration have no icon yet.
- Undo lasts until the page is left.
- A field other than the focused one shows the page snapshot's value as its previous value in the
  stored conversation, cut at 500 characters; the preview itself reads the live field.
