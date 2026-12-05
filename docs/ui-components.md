# Mago UI kit

The chat panel answers with a small set of reusable widgets and skill cards. They
are built by `view/adminhtml/web/js/mago-ui.js` and styled by
`view/adminhtml/web/css/source/module/_components.less`. The design source is the
"Mago Widget Kit" (W01–W21) and "Mago Skill Actions" (S01–S14) pages of the Mago
admin chatbot design project.

## Using the kit

[ui-components-examples.md](ui-components-examples.md) shows every builder with sample data and the call
that produced it. The live version, [ui-components-examples.html](ui-components-examples.html), loads the
module's own JS and LESS; serve the module root over HTTP (`python3 -m http.server 8080`) and open
`/docs/ui-components-examples.html`. `docs/render-examples.sh` refreshes the captures.

The module is an AMD module (`MagoAssistant_Mago/js/mago-ui`) and also sets
`window.MagoUI`. Every builder takes one options object and returns a detached
`HTMLElement`; append it wherever it belongs.

```js
require(['MagoAssistant_Mago/js/mago-ui'], function (MagoUI) {
    var card = MagoUI.stat({label: 'Revenue, 7 days', value: '€38.410', delta: {value: '12,4%', direction: 'up', suffix: 'vs last week'}});
    container.appendChild(card);
});
```

Text options are inserted as plain text. Pass `{html: '...'}` for trusted markup
(for example the output of the markdown renderer) or a DOM node.

The widgets use the CSS custom properties the panel defines (`--mago-ink`,
`--mago-hairline`, `--mago-accent`, ...), so they follow the configured accent
colour. Outside the panel, put the widgets inside an element with class
`mago-kit` so the semantic tokens (success, warning, danger, chart ramp) apply.

Labels default to English and can be overridden per call through `labels`
(`MagoUI.skillAsk({..., labels: {allow: 'Toestaan'}})`) or globally through
`MagoUI.labels`. A widget drawn from an answer (`renderJson`) never takes
`labels` from its spec: the panel's words are the only ones shown.

## Widgets from an answer

An assistant answer can carry widgets in a fenced block with language `mago`
containing one spec or an array of specs. `type` names the builder, the rest are
its options:

````markdown
Revenue is up this week.

```mago
[
  {"type": "stats", "items": [{"label": "Revenue", "value": "€38.410", "delta": {"value": "12,4%", "direction": "up"}}, {"label": "Orders", "value": "412"}]},
  {"type": "rankedBars", "label": "By category", "items": [{"label": "Accessories", "value": 61}, {"label": "Lighting", "value": 38}]}
]
```
````

While the block is still streaming, a skeleton holds its place; an invalid spec
falls back to a code block. `MagoUI.render(spec)` and `MagoUI.renderJson(json)`
expose the same mapping for other callers. Event handlers cannot travel through
JSON, so specs should use `href` for clickable items.

The assistant learns this format from the `[Answer widgets]` section that
`Service/Ai/AnswerWidgets` adds to the system prompt: the fence, the rules (tool
data only, display strings for numbers, `href` for admin links, no HTML, at most
three widgets per answer) and one example shape per type. Interactive cards are
not offered to the model; the panel builds those from tool events. The section is
controlled by *Stores > Configuration > Mago Assistant > Chat Settings > Answer
Widgets* (`mago/chat/answer_widgets`, default Yes); switching it off keeps the
renderer but stops the model from being told about it.

Inside an answer, clicks work through two attributes the panel handles for every
widget: `data-mago-send="text"` (`MagoUI.sendAttr`) sends the text as the admin's
next message and `data-mago-focus` (`MagoUI.focusAttr`) focuses the input. Chips
and suggestion cards without their own `onClick` or `href` carry
`data-mago-send` with their label. Whatever a builder returns is scrubbed before
it reaches the page (no scripts, event attributes or unsafe links), and a
builder that throws is skipped.

Another module can add its own widget type with `MagoUI.register(type, builder)`
and the `widgets` argument of `AnswerWidgets` in its `di.xml`; see
[widgets.md](widgets.md) for the full walkthrough and
[examples/Vendor_MagoStockAlert](examples/Vendor_MagoStockAlert) for a working
module.

## Widgets (W01–W22)

| # | Builder | Options |
|---|---------|---------|
| W01 | `stat` | `label`, `value`, `delta: {value, direction: up\|down\|flat, suffix}`, `note` |
| W02 | `stats` | `items: [statOptions, statOptions]` (max two) |
| W03 | `sparkline` | `label`, `value`, `points: [n, ...]`, `delta` |
| W04 | `meter` | `label`, `value`, `max`, `valueText`, `note` |
| W05 | `ring` | `label`, `percent`, `valueText`, `legend: [{label, value, color}]` |
| W06 | `composition` | `label`, `segments: [{label, value, valueText, color}]` |
| W07 | `rankedBars` | `label`, `max` (optional, e.g. 100 for percentages; default the largest value), `items: [{label, value, valueText, color, onClick}]` |
| W08 | `columns` | `label`, `currency`, `points: [{label, value, valueText, highlight}]` |
| W09 | `lines` | `label`, `currency`, `series: [{label, points, style: solid\|dashed}]`, `xLabels` |
| W10 | `stackedColumns` | `label`, `currency`, `series: [{label, color}]`, `points: [{label, values}]` |
| W11 | `heatmap` | `label`, `rows: [label]`, `values: [[n, ...]]`, `scale: [low, high]` |
| W12 | `funnel` | `label`, `steps: [{label, value, valueText}]` |
| W13 | `entityList` | `items: [{title, meta, thumb, href, onClick, action: {label, href, onClick}}]` (five shown, the rest in a `<details>` behind "Show N more", labels `showMore` / `showLess`), `more: {count, label, href, onClick}` (a bare `count`, or any `more` from an answer, renders as a note) |
| W14 | `table` | `columns: [{key, label, align, width, num}]`, `rows: [{key: value \| {text, badge, tone, strong, num}}]`, `onRowClick` |
| W15 | `record` | `title`, `badge: {text, tone}`, `rows: [{label, value, strong, num}]` |
| W16 | `confirmWrite` | `title`, `text`, `diff: {from, to, delta}`, `onConfirm`, `onCancel` |
| W17 | `toolTrace` | `steps: [{label, state: done\|active\|pending\|failed, tool}]` |
| W18 | `callout` | `tone: warn\|danger\|ok\|info`, `text`, `action: {label, href, onClick}` |
| W19 | `suggestions` | `cards: [{label, icon, href, onClick}]`, `chips: [{label, onClick}]` |
| W19b | `choices` | `options: [{label, onClick}]`, `other` (label, default "Something else…"; `false` hides it), `onOther` |
| W22 | `productForm` | `fields: [price\|qty\|weight\|description\|short_description\|category\|website]`, `required: [...]`, `values: {key: value}`, `currency` (symbol, max 3 characters) |
| W20 | `answerFooter` | `primary: {label, href, onClick, external}`, `onCopy`, `onFeedback(vote)` |
| W21 | `empty`, `skeleton` | `title`, `text`, `icon` / `widths` |

`choices` is what Mago answers with when a question is too vague to act on: the
options are buttons, and inside an answer the chat panel sends a picked option's
label as the next message (`data-mago-send`) and focuses the input for "other"
(`data-mago-focus`).

`productForm` is the one question `create_product` asks when a request has no
price or nothing beyond a name: every relevant field at once, so the admin gives
the whole product in one answer. It is the only answer widget with inputs, and it
can only draw the fixed fields above, labelled by the panel (translatable through
`ChatPanel::getPanelTranslations()`); the model picks which fields appear, which
are required and what is prefilled (one line, at most 300 characters, so nothing
hides out of view), never what a field is called. The panel's
submit sends one `Label: value` line per filled field as the next message, points
at an empty required field instead of sending, and locks the form once sent.
Enter in a one-line field sends it too.

Chart colours follow the ramp: the first (highest) item is the accent, the next
ones peach, and from four items on the last one is grey ("the remainder").
Numbers are rendered with tabular figures; pass preformatted strings when the
locale formatting matters, or use `MagoUI.formatNumber(n)`.

`columns`, `lines` and `stackedColumns` show a y-axis with three ticks (top,
middle, bottom of the plot: the peak, half of it and zero; for `lines` the
highest, middle and lowest value, as the line is drawn between those) and the
exact value of a point in a tooltip on hover and keyboard focus. `composition`
segments and `heatmap` cells show the same tooltip on hover. The tooltip is
plain CSS, so it survives the scrub every answer widget goes through. With
`currency` (an ISO code such as `"EUR"`) the ticks and tooltips of these three
charts are formatted as money in the admin locale: "€7,409" in English,
"€ 7.409" in Dutch. Past seven points `columns` and `stackedColumns` label
every second (or third) point, counted from the peak; the tooltip names each one.

## Skill actions (S01–S14)

A write action has one card with a fixed life cycle: ask, run, done. The card
changes in place, it does not move.

| # | Builder | Notes |
|---|---------|-------|
| S01 | `skillAsk` | `title`, `tool`, `text`, `params: [{key, value, mono, muted}]`, `onAllow`, `onAlways` (optional), `onLater`. `MagoUI.paramsFromInput(toolInput)` turns a tool input object into rows. `classes: {actions, allow, later}` adds hook classes for tests. |
| S02 | `skillRunning` | `title`, `elapsed`, `progress`, `steps`, `onStop`. The element exposes `magoUpdate({progress, elapsed, steps})` and `magoAddStep(step)`; a step exposes `magoSetState(state)`. |
| S03 / S05 | `skillLine` | Collapsed result line: `title`, `action`, `duration`, `state: done\|failed\|skipped`, `request`, `response`, `expanded`. Expands on click when a payload is given. |
| S04 | `skillFailed` | `title`, `code`, `text`, `details`, `onRetry`, `onDetails` |
| S06 | `readLine` | `text`, `tool`, `action`, `state: done\|active` — one quiet line per read-only call |
| S06b | `downloadRow` | `title`, `links: [{label, href, title, ariaLabel}]` — the full result of a lookup as a file, one row under the answer |
| S07 | `skillIrreversible` | `title`, `tool`, `text`, `impacts: [...]`, `ackLabel`, `confirmLabel`, `onConfirm`, `onCancel`. The confirm button stays disabled until the acknowledgement is ticked. |
| S08 | `skillBulk` | `title`, `items: [{id, label, meta, params, checked, disabled, needsAck}]`, `ackLabel`, `confirmLabel(n)`, `onConfirm(ids, items, event, acknowledged)`, `onLater`. Items start unticked unless `checked: true`. `params` (rows as for S01) fold out under the row with every argument in full. An item with `needsAck` adds an acknowledgement; while such an item is ticked the button stays disabled until it is ticked too. |
| S09 | `skillPlan` | `title`, `current`, `total`, `steps: [{title, meta, state: done\|active\|ask\|pending}]`, `onAllowAll`, `onPause` |
| S10 | `paramPrompt` | `text`, `prefix`, `value`, `placeholder`, `type`, `onSubmit(value)`, `chips: [{label, value}]` |
| S11 | `undoCallout` | `text`, `onUndo`, `undoLabel`, `expiresText` |
| S12 | `sessionLog` | `title`, `entries: [{text, time, tone}]`, `onExport` |
| S14 | `skillMenu` | `skills: [{name, title, description, risk: read\|write\|irreversible, group}]`, `title`, `activeIndex`, `onSelect(skill, index)`, `itemClass`. A `group` opens a heading row above the entry, so one menu can hold several kinds of entry; `activeIndex` and the `onSelect` index stay flat over all of them. Exposes `magoSetActive(index)`. With `onSelect` the rows are listbox options that take no focus: drive them from a text field through `aria-controls` (`magoListId`) and `aria-activedescendant` (`magoItems[i].id`). Without it the menu is a static list. |

## Where the panel uses them

`chat-panel.js` wires the kit into the streaming flow:

- a `confirm` event with one reversible write renders the S01 card with the
  tool's parameters. Allow turns it into the S02 progress card, which collects
  the `tool_status` events of the confirmed run and collapses into an S03 line
  with the duration when the run is done; a `tool_status` of `failed` (the tool
  answered with an error) turns it into the S04 card with the tool's message
  instead. "Not now" leaves a muted line and makes no write call;
- a write whose action implements `IrreversibleActionInterface` arrives with
  `irreversible: true` and an `impacts` list and renders as the S07 card: the
  Allow button stays disabled until the acknowledgement is ticked;
- several writes in one turn render as the S08 tick list. Nothing starts
  ticked, and every row folds out to all of its arguments in full; the ticked
  tool call ids go to the confirm endpoint as `tool_call_ids`, unticked calls are
  answered with a "skipped" tool result and never run. An irreversible or
  cautioned write in the list adds an acknowledgement checkbox;
- a ticked acknowledgement (S07 or S08) is sent as `acknowledged: true`, and the
  server refuses an irreversible or cautioned write without it;
- `tool_status` events for read-only tools render as S06 lines above the answer,
  a failed read shows the error in the line's tooltip. A finished line reads in
  the past tense ("Checked low stock") from the event's `done_message`;
- a read the server marks `exportable` gets an S06b download row with "CSV ·
  Excel" links to `mago/chat/export`. With one such read and a list in the answer
  (a table, a product list or a markdown table), the row sits right under that
  list and says how many rows the file holds ("All 50 rows"); a product list's
  "N more not shown" note becomes the row. Otherwise each read gets a row with
  its `export_title` between the answer and its thumbs. The tooltips give the
  `export_row_count`. The rows appear once the answer is
  stored (not on a turn that ends waiting for a confirmation) and again after a
  reload. A click fetches the file in the background, so the admin stays on the
  page; a refusal shows as a danger callout under the row;
- `error` events render as a danger callout (W18);
- the slash menu is the S14 skill menu, coloured green for read-only skills and
  orange for skills that write. A `/` at the start lists commands and skills;
  a `/` after a space mid-sentence lists skills only, matched on name, and the
  pick replaces the `/word` with "the <skill> skill". Mid-sentence nothing is
  highlighted, so Enter still sends ("404s on /customer"); the arrow keys and
  Enter, Tab, or a click insert. The "/ for skills" hint on the welcome screen
  types the `/` for the admin, after any question already typed, and starts on
  the first row;
- ```` ```mago ```` fenced blocks in an answer render as widgets. Chips and
  suggestion cards send their label as the next question; the S10 value prompt
  sends the typed or picked value;
- the list icon in the header opens the S12 session log: every write the
  assistant ran, skipped or failed in this browser session, kept in
  `sessionStorage`.

Not wired yet: the S09 plan card (needs a planner that announces its steps up
front) and the S11 undo callout (needs reversible tool results on the backend).
Both builders exist for when that lands. "Always allow" (S01) has no backend
either and is not offered; the builder supports it through `onAlways`.
