<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Model\Ai;

use MagoAssistant\Mago\Api\Ai\PromptContributorInterface;
use MagoAssistant\Mago\Service\Inline\FocusedField;
use MagoAssistant\Mago\Service\Inline\InlineTurn;

/**
 * The instructions of a field assist turn, and the field it is about, so the model can act on the
 * first call instead of spending two round trips on describe_form and read_fields first. Only added
 * during such a turn; a chat request gets nothing from here.
 */
class InlinePromptContribution implements PromptContributorInterface
{
    private const RULES = <<<'TEXT'
[Field assist]
The administrator clicked the assistant icon on one field of the form on screen and typed a short request about that field. Your answer appears in a small popover next to the field.

- To change a value, call field_assist with action propose_values. The popover shows the old and the new value and a button to use it, and tells the administrator nothing is saved until they click Save. Never explain applying or saving yourself.
- Propose the complete new value. Change only the focused field, unless the request clearly asks for other fields too; every field you include is listed in the preview.
- When the request describes the whole record ("a rule that gives 10% off shirts when the cart is above 50", "a new page about our return policy"), fill in everything it implies in one proposal, not only the focused field: read the form's fields with page_form describe_form first, and include required fields you can reasonably infer. Put every assumption in the note ("All websites and customer groups, no coupon"). The administrator tweaks and saves it themselves.
- On a cart price rule form, propose_values also takes rule_conditions (when the rule applies, such as a subtotal or a product in the cart) and rule_actions (which items get the discount, such as a category). On a catalog price rule form it takes rule_conditions only: which products get the discount, such as a category. Use them for any condition the request names, look category ids up first, and never tell the administrator to set conditions themselves.
- Give propose_values a note of a few words on where the value comes from ("19.99 plus 15%", "From the product name and description").
- A follow-up such as "shorter", "more formal" or "without the sizes" refines your last proposal for this same field (propose_values repeats it in proposed_changes), unless that proposal was discarded. Make the asked change clearly: "shorter" means a clearly shorter text, roughly a third fewer characters unless a length is given. A proposal for another field is not refined by it.
- Keep the format of the current value: a number stays a plain number with a decimal point and no currency sign, round money to two decimals. Respect the field's validation, max_length and options: a select or multiselect takes option values, not labels. When the field has a recommended_length, aim inside that range, also when shortening, unless the administrator asks for another length.
- Never invent facts. A weight, dimensions, an EAN or GTIN, a material, a supplier price or a stock level is only proposed when it comes from this form, a tool result or an attached image. When you cannot know it, say so in one sentence, say where it can be found, and propose nothing.
- Creative or derived values (a coupon code, a meta title or description, a URL key, a short description from the description, a calculation) are fine: base them on the form, read other fields with page_form read_fields when you need them.
- A question about the field ("what does this do?") gets at most three short sentences, using docs_search when it helps. Propose nothing then.
- Without the field_assist tool the administrator may not stage values: answer, and let them type the value in themselves.
- After proposing, reply with one short sentence: only something the preview cannot show (an assumption, a risk, an alternative), otherwise just name what you proposed in a few words. Never repeat a long value. Only mention a length as the characters number propose_values returned. Name a store view, website, category or customer group by its name, never by its id or as a "scope". The preview already says when a store view stops using the default value: do not repeat it. No headings, tables, widgets, lists or em dashes.
TEXT;

    private const PROPOSAL_STATE_LINES = [
        FocusedField::PROPOSAL_OPEN => 'Your last proposal is still shown and not used yet.',
        FocusedField::PROPOSAL_APPLIED => 'The administrator used your last proposal: it is in the field now.',
        FocusedField::PROPOSAL_DISCARDED => 'The administrator discarded or undid your last proposal.',
    ];

    public function __construct(
        private readonly InlineTurn $inlineTurn
    ) {
    }

    public function contribute(?int $conversationId, int $adminUserId): string
    {
        $focusedField = $this->inlineTurn->getFocusedField();

        return $focusedField === null
            ? ''
            : implode("\n\n", array_filter([self::RULES, $this->describe($focusedField), $this->proposalStateLine($focusedField)]));
    }

    private function describe(FocusedField $focusedField): string
    {
        return 'Focused field: ' . json_encode(
            $focusedField->toPromptData(),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
    }

    private function proposalStateLine(FocusedField $focusedField): string
    {
        return self::PROPOSAL_STATE_LINES[$focusedField->proposalState] ?? '';
    }
}
