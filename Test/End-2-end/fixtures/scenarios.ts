/*
 * Copyright © Mago Assistant
 */

import {type ChatScenario, textDeltas} from 'Actions/backend/ChatMock';

const CONVERSATION_ID = 4242;
const MESSAGE_ID = 100501;

export const createCmsPage: ChatScenario = {
    stream: [
        { event: 'conversation', data: { conversation_id: CONVERSATION_ID, admin_user: 'Tester' } },
        ...textDeltas('Sure, I will create that CMS page for you. '),
        {
            event: 'tool_call',
            data: {
                id: 'toolu_cms_1',
                name: 'cms_data',
                input: {
                    action: 'create_page',
                    identifier: 'summer-sale',
                    title: 'Summer Sale',
                    content: '<p>Everything must go.</p>',
                    is_active: true,
                },
            },
        },
        {
            event: 'confirm',
            data: {
                message_id: MESSAGE_ID,
                tools: [
                    {
                        name: 'cms_data',
                        description: 'Manage CMS pages and blocks',
                        input: { action: 'create_page', identifier: 'summer-sale', title: 'Summer Sale' },
                    },
                ],
            },
        },
        {
            event: 'done',
            data: { message_id: MESSAGE_ID, conversation_id: CONVERSATION_ID, pending_confirmation: true },
        },
    ],
    status: { message_id: MESSAGE_ID },
    confirm: [
        {
            event: 'tool_call',
            data: { id: 'toolu_cms_1', name: 'cms_data', input: { action: 'create_page' } },
        },
        ...textDeltas('Done. The page "Summer Sale" is live at /summer-sale.'),
        { event: 'done', data: { conversation_id: CONVERSATION_ID } },
    ],
}

export const createCoupon: ChatScenario = {
    stream: [
        { event: 'conversation', data: { conversation_id: CONVERSATION_ID, admin_user: 'Tester' } },
        ...textDeltas('I can set up a cart price rule with that coupon code. '),
        {
            event: 'tool_call',
            data: {
                id: 'toolu_coupon_1',
                name: 'coupon_manager',
                input: {
                    action: 'create_rule',
                    name: 'Summer 20',
                    discount_type: 'percent',
                    discount_amount: 20,
                    coupon_code: 'SUMMER20',
                },
            },
        },
        {
            event: 'confirm',
            data: {
                message_id: MESSAGE_ID,
                tools: [
                    {
                        name: 'coupon_manager',
                        description: 'Manage cart price rules and coupon codes',
                        input: {
                            action: 'create_rule',
                            name: 'Summer 20',
                            discount_type: 'percent',
                            discount_amount: 20,
                            coupon_code: 'SUMMER20',
                        },
                    },
                ],
            },
        },
        {
            event: 'done',
            data: { message_id: MESSAGE_ID, conversation_id: CONVERSATION_ID, pending_confirmation: true },
        },
    ],
    status: { message_id: MESSAGE_ID },
    confirm: [
        ...textDeltas('Created cart price rule "Summer 20" with coupon code SUMMER20.'),
        { event: 'done', data: { conversation_id: CONVERSATION_ID } },
    ],
    reject: { success: true },
}

export const declineProductCreation: ChatScenario = {
    stream: [
        { event: 'conversation', data: { conversation_id: CONVERSATION_ID, admin_user: 'Tester' } },
        ...textDeltas(
            'I cannot create products. My catalog tools are read-only, so you will have to add the '
            + 'Anti-musquito candle through Catalog > Products yourself.'
        ),
        {
            event: 'done',
            data: { message_id: MESSAGE_ID, conversation_id: CONVERSATION_ID, pending_confirmation: false },
        },
    ],
}

export const lookupProduct: ChatScenario = {
    stream: [
        { event: 'conversation', data: { conversation_id: CONVERSATION_ID, admin_user: 'Tester' } },
        {
            event: 'tool_call',
            data: { id: 'toolu_product_1', name: 'product_data', input: { action: 'search', query: 'candle' } },
        },
        ...textDeltas('I found 2 products matching "candle".'),
        {
            event: 'done',
            data: { message_id: MESSAGE_ID, conversation_id: CONVERSATION_ID, pending_confirmation: false },
        },
    ],
}

export const streamFailure: ChatScenario = {
    stream: [
        { event: 'conversation', data: { conversation_id: CONVERSATION_ID, admin_user: 'Tester' } },
        { event: 'error', data: { error: 'API error (HTTP 429) rate limit exceeded' } },
        { event: 'done', data: { conversation_id: CONVERSATION_ID } },
    ],
}

// Matches the form_apply directive contract from Task 005: the whole SSE `data` payload is the
// directive itself, not wrapped under another key.
export const formWriteDirective: Record<string, unknown> = {
    type: 'form_write',
    target: {
        namespace: 'product_form',
        entity_type: 'product',
        entity_id: '42',
        store_id: '',
    },
    changes: [
        {
            path: 'data.product.name',
            label: 'Product Name',
            previous_value: 'Chair',
            value: 'Sedia',
            clear_use_default: true,
        },
    ],
}

export const formApplyOnRead: ChatScenario = {
    stream: [
        { event: 'conversation', data: { conversation_id: CONVERSATION_ID, admin_user: 'Tester' } },
        ...textDeltas('Updating the product name. '),
        { event: 'form_apply', data: formWriteDirective },
        ...textDeltas('Done.'),
        {
            event: 'done',
            data: { message_id: MESSAGE_ID, conversation_id: CONVERSATION_ID, pending_confirmation: false },
        },
    ],
}

export const formApplyOnConfirm: ChatScenario = {
    stream: [
        { event: 'conversation', data: { conversation_id: CONVERSATION_ID, admin_user: 'Tester' } },
        ...textDeltas('I will update the product name for you. '),
        {
            event: 'tool_call',
            data: {
                id: 'toolu_form_write_1',
                name: 'write_fields',
                input: { action: 'apply', changes: [{ path: 'data.product.name', value: 'Sedia' }] },
            },
        },
        {
            event: 'confirm',
            data: {
                message_id: MESSAGE_ID,
                tools: [
                    {
                        name: 'write_fields',
                        description: 'Write staged field changes to the open form',
                        input: { action: 'apply' },
                    },
                ],
            },
        },
        {
            event: 'done',
            data: { message_id: MESSAGE_ID, conversation_id: CONVERSATION_ID, pending_confirmation: true },
        },
    ],
    status: { message_id: MESSAGE_ID },
    confirm: [
        { event: 'form_apply', data: formWriteDirective },
        ...textDeltas('Updated the product name.'),
        { event: 'done', data: { conversation_id: CONVERSATION_ID } },
    ],
}

// A page_form.write_fields proposal: what a real turn looks like once task 006's action exists.
// Distinct from formApplyOnConfirm above, which predates the real tool and stands in only for
// routing the form_apply event, not for the shape of a genuine write_fields tool call.
export const stageFieldChange: ChatScenario = {
    stream: [
        { event: 'conversation', data: { conversation_id: CONVERSATION_ID, admin_user: 'Tester' } },
        ...textDeltas('I will update the product name for you. '),
        {
            event: 'tool_call',
            data: {
                id: 'toolu_write_fields_1',
                name: 'page_form',
                input: {
                    action: 'write_fields',
                    form_namespace: 'product_form',
                    entity_id: '42',
                    store_id: '',
                    changes: [{ path: 'data.product.name', value: 'Sedia' }],
                },
            },
        },
        {
            event: 'confirm',
            data: {
                message_id: MESSAGE_ID,
                tools: [
                    {
                        name: 'page_form',
                        description: 'Read and write the admin form currently open in the browser',
                        input: {
                            action: 'write_fields',
                            form_namespace: 'product_form',
                            entity_id: '42',
                            store_id: '',
                            changes: [{ path: 'data.product.name', value: 'Sedia' }],
                        },
                    },
                ],
            },
        },
        {
            event: 'done',
            data: { message_id: MESSAGE_ID, conversation_id: CONVERSATION_ID, pending_confirmation: true },
        },
    ],
    status: { message_id: MESSAGE_ID },
    confirm: [
        { event: 'form_apply', data: formWriteDirective },
        ...textDeltas('Updated the product name.'),
        { event: 'done', data: { conversation_id: CONVERSATION_ID } },
    ],
    reject: { success: true },
}

export const formApplyUnknownType: ChatScenario = {
    stream: [
        { event: 'conversation', data: { conversation_id: CONVERSATION_ID, admin_user: 'Tester' } },
        ...textDeltas('Updating the product name. '),
        { event: 'form_apply', data: { ...formWriteDirective, type: 'something_else' } },
        ...textDeltas('Done.'),
        {
            event: 'done',
            data: { message_id: MESSAGE_ID, conversation_id: CONVERSATION_ID, pending_confirmation: false },
        },
    ],
}

export const formApplyNotAnObject: ChatScenario = {
    stream: [
        { event: 'conversation', data: { conversation_id: CONVERSATION_ID, admin_user: 'Tester' } },
        ...textDeltas('Updating the product name. '),
        { event: 'form_apply', data: ['not', 'an', 'object'] as unknown as Record<string, unknown> },
        ...textDeltas('Done.'),
        {
            event: 'done',
            data: { message_id: MESSAGE_ID, conversation_id: CONVERSATION_ID, pending_confirmation: false },
        },
    ],
}

/* The panel escapes the answer's HTML before a ```mago block is parsed, but JSON's own \u003c escapes
   survive that and decode to markup inside the spec: this is how a model smuggles HTML to a builder. */
export const widgetAnswerWithUnicodeEscapedMarkup = (widgets: unknown): ChatScenario =>
    widgetAnswerJson(JSON.stringify(widgets).replace(/</g, '\\u003c').replace(/>/g, '\\u003e'));

export const widgetAnswer = (widgets: unknown): ChatScenario => widgetAnswerJson(JSON.stringify(widgets));

const widgetAnswerJson = (json: string): ChatScenario => ({
    stream: [
        { event: 'conversation', data: { conversation_id: CONVERSATION_ID, admin_user: 'Tester' } },
        { event: 'text', data: { text: 'Here you go.\n\n```mago\n' + json + '\n```\n' } },
        {
            event: 'done',
            data: { message_id: MESSAGE_ID, conversation_id: CONVERSATION_ID, pending_confirmation: false },
        },
    ],
})

/* One answer of plain markdown, the way a prompt-injected model would write it. */
export const markdownAnswer = (markdown: string): ChatScenario => ({
    stream: [
        { event: 'conversation', data: { conversation_id: CONVERSATION_ID, admin_user: 'Tester' } },
        { event: 'text', data: { text: markdown } },
        {
            event: 'done',
            data: { message_id: MESSAGE_ID, conversation_id: CONVERSATION_ID, pending_confirmation: false },
        },
    ],
})

/* An answer whose privacy tokens arrive the way the server sends them: intact in the text, with
   the value behind each one beside it, for the panel to put in as text. A token split across two
   deltas never happens (the server holds a partial one back), so each delta carries whole ones. */
export const vaultAnswer = (deltas: string[], tokens: Record<string, string>): ChatScenario => ({
    stream: [
        { event: 'conversation', data: { conversation_id: CONVERSATION_ID, admin_user: 'Tester' } },
        ...deltas.map((text) => ({ event: 'text', data: { text, tokens } })),
        {
            event: 'done',
            data: { message_id: MESSAGE_ID, conversation_id: CONVERSATION_ID, pending_confirmation: false },
        },
    ],
})

/* stageFieldChange, with a field value of the caller's choosing. */
export const stageFieldValue = (value: string): ChatScenario => {
    const input = {
        action: 'write_fields',
        form_namespace: 'product_form',
        entity_id: '42',
        store_id: '',
        changes: [{ path: 'data.product.name', value }],
    };

    return {
        ...stageFieldChange,
        stream: [
            { event: 'conversation', data: { conversation_id: CONVERSATION_ID, admin_user: 'Tester' } },
            ...textDeltas('I will update the product name for you. '),
            { event: 'tool_call', data: { id: 'toolu_write_fields_1', name: 'page_form', input } },
            {
                event: 'confirm',
                data: {
                    message_id: MESSAGE_ID,
                    tools: [{
                        name: 'page_form',
                        description: 'Read and write the admin form currently open in the browser',
                        input,
                    }],
                },
            },
            {
                event: 'done',
                data: { message_id: MESSAGE_ID, conversation_id: CONVERSATION_ID, pending_confirmation: true },
            },
        ],
    };
}

/* Two writes in one turn: a config value the summary line used to leave out entirely, and CMS
   content whose markup only starts after the first forty characters the summary showed. */
export const BATCH_CONFIG_VALUE = 'https://batch-e2e.example.com/';
export const BATCH_CMS_CONTENT = '<p>Spring collection is here, come and see it.</p><script>document.title="owned"</script>';

const batchConfigCall = {
    id: 'toolu_config_1',
    name: 'config_writer',
    input: { action: 'set', path: 'web/unsecure/base_link_url', scope: 'default', scope_id: 0, value: BATCH_CONFIG_VALUE },
};
const batchCmsCall = {
    id: 'toolu_cms_2',
    name: 'cms_data',
    input: { action: 'update_page', identifier: 'home', content: BATCH_CMS_CONTENT },
};

export const batchWrites: ChatScenario = {
    stream: [
        { event: 'conversation', data: { conversation_id: CONVERSATION_ID, admin_user: 'Tester' } },
        ...textDeltas('I will update the base link and the home page. '),
        { event: 'tool_call', data: batchConfigCall },
        { event: 'tool_call', data: batchCmsCall },
        {
            event: 'confirm',
            data: {
                message_id: MESSAGE_ID,
                tools: [
                    { ...batchConfigCall, description: 'Write store configuration' },
                    { ...batchCmsCall, description: 'Manage CMS pages and blocks' },
                ],
            },
        },
        {
            event: 'done',
            data: { message_id: MESSAGE_ID, conversation_id: CONVERSATION_ID, pending_confirmation: true },
        },
    ],
    status: { message_id: MESSAGE_ID },
    confirm: [
        ...textDeltas('Updated the home page.'),
        { event: 'done', data: { conversation_id: CONVERSATION_ID } },
    ],
    reject: { success: true },
}

const cancelOrderCall = {
    id: 'toolu_cancel_1',
    name: 'order_manager',
    input: { action: 'cancel', order_number: '000000100' },
};

/* One write that cannot be undone: the card asks for a ticked acknowledgement before it runs. */
export const irreversibleWrite: ChatScenario = {
    stream: [
        { event: 'conversation', data: { conversation_id: CONVERSATION_ID, admin_user: 'Tester' } },
        ...textDeltas('I will cancel order 000000100. '),
        { event: 'tool_call', data: cancelOrderCall },
        {
            event: 'confirm',
            data: {
                message_id: MESSAGE_ID,
                tools: [{
                    ...cancelOrderCall,
                    description: 'Manage orders',
                    irreversible: true,
                    impacts: ['Order #000000100 is canceled and cannot be reopened.'],
                }],
            },
        },
        {
            event: 'done',
            data: { message_id: MESSAGE_ID, conversation_id: CONVERSATION_ID, pending_confirmation: true },
        },
    ],
    status: { message_id: MESSAGE_ID },
    confirm: [
        ...textDeltas('Order 000000100 is canceled.'),
        { event: 'done', data: { conversation_id: CONVERSATION_ID } },
    ],
    reject: { success: true },
}

export const CHAINED_MESSAGE_ID = MESSAGE_ID + 1;

/* A reversible write whose follow-up turn proposes a write that cannot be undone. */
export const chainedIrreversibleWrite: ChatScenario = {
    stream: [
        { event: 'conversation', data: { conversation_id: CONVERSATION_ID, admin_user: 'Tester' } },
        ...textDeltas('I will update the home page first. '),
        { event: 'tool_call', data: batchCmsCall },
        { event: 'confirm', data: { message_id: MESSAGE_ID, tools: [{ ...batchCmsCall, description: 'Manage CMS pages and blocks' }] } },
        {
            event: 'done',
            data: { message_id: MESSAGE_ID, conversation_id: CONVERSATION_ID, pending_confirmation: true },
        },
    ],
    status: { message_id: MESSAGE_ID },
    confirm: [
        ...textDeltas('The home page is updated. Next I will cancel order 000000100. '),
        { event: 'tool_call', data: cancelOrderCall },
        {
            event: 'confirm',
            data: {
                message_id: CHAINED_MESSAGE_ID,
                tools: [{
                    ...cancelOrderCall,
                    description: 'Manage orders',
                    irreversible: true,
                    impacts: ['Order #000000100 is canceled and cannot be reopened.'],
                }],
            },
        },
        {
            event: 'done',
            data: { message_id: CHAINED_MESSAGE_ID, conversation_id: CONVERSATION_ID, pending_confirmation: true },
        },
    ],
    reject: { success: true },
}

/* A batch where the config write carries a caution and the CMS write does not. */
export const batchWritesWithCaution: ChatScenario = {
    ...batchWrites,
    stream: batchWrites.stream.map((event) => event.event !== 'confirm' ? event : {
        event: 'confirm',
        data: {
            message_id: MESSAGE_ID,
            tools: [
                {
                    ...batchConfigCall,
                    description: 'Write store configuration',
                    caution: true,
                    impacts: ['Changes the address of every storefront link.'],
                },
                { ...batchCmsCall, description: 'Manage CMS pages and blocks' },
            ],
        },
    }),
}

/* A cautioned page update whose impact line names only one of its three changes, with a masked value:
   the card must keep every argument in sight, not only the line about the page going offline. */
const cautionedPageCall = {
    id: 'aB3dE5gH7',
    name: 'cms_data',
    input: { action: 'update_page', page_id: 4, title: 'About Mago', content: 'Written by mago://name_1', is_active: false },
};

export const cautionedPageUpdate: ChatScenario = {
    stream: [
        { event: 'conversation', data: { conversation_id: CONVERSATION_ID, admin_user: 'Tester' } },
        ...textDeltas('I will update the About us page. '),
        { event: 'tool_call', data: cautionedPageCall },
        {
            event: 'confirm',
            data: {
                message_id: MESSAGE_ID,
                tools: [{
                    ...cautionedPageCall,
                    description: 'Manage CMS pages and blocks',
                    caution: true,
                    sensitive: true,
                    impacts: ['The page "About us" goes off the storefront.'],
                }],
            },
        },
        {
            event: 'done',
            data: { message_id: MESSAGE_ID, conversation_id: CONVERSATION_ID, pending_confirmation: true },
        },
    ],
    status: { message_id: MESSAGE_ID },
    confirm: [
        ...textDeltas('The About us page is updated.'),
        { event: 'done', data: { conversation_id: CONVERSATION_ID } },
    ],
    reject: { success: true },
}

/* A form write with more fields than the card used to list, one of them longer than its fold. */
export const LONG_FIELD_VALUE = 'A long description that keeps going well past the point where the card folds it, '
    + 'and ends with <b>markup</b> the admin must still be able to read in full.';

const manyFieldChanges = [
    ...Array.from({ length: 11 }, (_, i) => ({ path: 'data.product.custom_field_' + (i + 1), value: 'Value ' + (i + 1) })),
    { path: 'data.product.description', value: LONG_FIELD_VALUE },
];

const stageManyFieldsInput = {
    action: 'write_fields',
    form_namespace: 'product_form',
    entity_id: '42',
    store_id: '',
    changes: manyFieldChanges,
};

export const stageManyFieldChanges: ChatScenario = {
    stream: [
        { event: 'conversation', data: { conversation_id: CONVERSATION_ID, admin_user: 'Tester' } },
        ...textDeltas('I will fill in these fields. '),
        { event: 'tool_call', data: { id: 'toolu_write_fields_many', name: 'page_form', input: stageManyFieldsInput } },
        {
            event: 'confirm',
            data: {
                message_id: MESSAGE_ID,
                tools: [
                    {
                        name: 'page_form',
                        description: 'Read and write the admin form currently open in the browser',
                        input: stageManyFieldsInput,
                    },
                ],
            },
        },
        {
            event: 'done',
            data: { message_id: MESSAGE_ID, conversation_id: CONVERSATION_ID, pending_confirmation: true },
        },
    ],
    status: { message_id: MESSAGE_ID },
    reject: { success: true },
}

/* An irreversible write proposed under an answer long enough to scroll the message list, the
   shape a long conversation reloads into (issue #280). */
export const invoiceOrderAfterLongAnswer: ChatScenario = {
    stream: [
        { event: 'conversation', data: { conversation_id: CONVERSATION_ID, admin_user: 'Tester' } },
        { event: 'text', data: { text: Array.from({length: 40}, (_, i) => 'Order line ' + (i + 1) + '.').join('\n\n') } },
        {
            event: 'tool_call',
            data: { id: 'toolu_invoice_1', name: 'order_manager', input: { action: 'create_invoice', order_number: '000000006' } },
        },
        {
            event: 'confirm',
            data: {
                message_id: MESSAGE_ID,
                tools: [
                    {
                        name: 'order_manager',
                        description: 'Manage orders',
                        input: { action: 'create_invoice', order_number: '000000006' },
                        irreversible: true,
                    },
                ],
            },
        },
        {
            event: 'done',
            data: { message_id: MESSAGE_ID, conversation_id: CONVERSATION_ID, pending_confirmation: true },
        },
    ],
    status: { message_id: MESSAGE_ID },
}

export const EXPORT_CONVERSATION_ID = CONVERSATION_ID;

/* A read whose full result the admin can download (#298), or one the server did not mark */
export const lowStockRead = (
    exportable: boolean,
    isPendingConfirmation = false,
    answer = '50 products came back at or below 5 in stock.',
): ChatScenario => ({
    stream: [
        { event: 'conversation', data: { conversation_id: CONVERSATION_ID, admin_user: 'Tester' } },
        { event: 'tool_call', data: { id: 'toolu_low_1', name: 'product_data', input: { action: 'low_stock' } } },
        {
            event: 'tool_status',
            data: { name: 'product_data', tool_call_id: 'toolu_low_1', status: 'running', message: 'Checking low stock...' },
        },
        {
            event: 'tool_status',
            data: {
                name: 'product_data',
                tool_call_id: 'toolu_low_1',
                status: 'done',
                duration_ms: 12,
                done_message: 'Checked low stock',
                ...(exportable ? { exportable: true, export_title: 'Full low stock list', export_row_count: 23 } : {}),
            },
        },
        ...textDeltas(answer),
        {
            event: 'done',
            data: { message_id: MESSAGE_ID, conversation_id: CONVERSATION_ID, pending_confirmation: isPendingConfirmation },
        },
    ],
});

/* A turn that runs the same read many times (#312); failAt marks one call as failed */
export const manyReads = (count: number, failAt?: number): ChatScenario => ({
    stream: [
        { event: 'conversation', data: { conversation_id: CONVERSATION_ID, admin_user: 'Tester' } },
        ...Array.from({ length: count }, (_, i) => {
            const id = `toolu_sales_${i + 1}`;
            const failed = i + 1 === failAt;
            return [
                { event: 'tool_call', data: { id, name: 'sales_data', input: { action: 'revenue' } } },
                { event: 'tool_status', data: { name: 'sales_data', tool_call_id: id, status: 'running', message: 'Calculating revenue...' } },
                {
                    event: 'tool_status',
                    data: failed
                        ? { name: 'sales_data', tool_call_id: id, status: 'failed', message: 'Lookup failed' }
                        : { name: 'sales_data', tool_call_id: id, status: 'done', duration_ms: 5, done_message: `Revenue for month ${i + 1}` },
                },
            ];
        }).flat(),
        ...textDeltas('Revenue was highest in March.'),
        { event: 'done', data: { message_id: MESSAGE_ID, conversation_id: CONVERSATION_ID, pending_confirmation: false } },
    ],
});

/* A product_bulk_update turn: the preview_update read, the AI's table of the sample with readable
   values, then a queue_update that asks with its impact lines. Allowing it answers with a link to
   the job, which the panel turns into a live job card. */
export const BULK_UPDATE_JOB_ID = 987654;
export const BULK_UPDATE_CATEGORY = 'Gear > Bags';
export const BULK_UPDATE_IMPACTS = [
    'Changes 3 products in the background: Categories: add to ' + BULK_UPDATE_CATEGORY,
    'Applies to: all store views (categories are the same in every store view)',
    'Example 24-MB01: Categories: added to ' + BULK_UPDATE_CATEGORY,
];

const bulkUpdateQueueCall = {
    id: 'toolu_bulk_queue_1',
    name: 'product_bulk_update',
    input: {
        action: 'queue_update',
        skus: ['24-MB01', '24-MB02', '24-MB03'],
        categories: { mode: 'add', category_ids: [4] },
        plan_id: 'e2e0plan0000001',
        title: 'Add 3 bags to Gear > Bags',
    },
};

export const bulkUpdateQueue: ChatScenario = {
    stream: [
        { event: 'conversation', data: { conversation_id: CONVERSATION_ID, admin_user: 'Tester' } },
        {
            event: 'tool_call',
            data: {
                id: 'toolu_bulk_preview_1',
                name: 'product_bulk_update',
                input: { action: 'preview_update', skus: ['24-MB01', '24-MB02', '24-MB03'], categories: { mode: 'add', category_ids: [4] } },
            },
        },
        ...textDeltas('This adds 3 products to ' + BULK_UPDATE_CATEGORY + ', in all store views:\n\n'),
        { event: 'text', data: { text: '| SKU | Product | Change |\n|---|---|---|\n' } },
        { event: 'text', data: { text: '| 24-MB01 | Joust Duffle Bag | added to ' + BULK_UPDATE_CATEGORY + ' |\n' } },
        { event: 'text', data: { text: '| 24-MB02 | Fusion Backpack | added to ' + BULK_UPDATE_CATEGORY + ' |\n' } },
        { event: 'text', data: { text: '| 24-MB03 | Crown Summit Backpack | added to ' + BULK_UPDATE_CATEGORY + ' |\n\n' } },
        ...textDeltas('Shall I run it in the background?'),
        { event: 'tool_call', data: bulkUpdateQueueCall },
        {
            event: 'confirm',
            data: {
                message_id: MESSAGE_ID,
                tools: [{
                    ...bulkUpdateQueueCall,
                    description: 'Change many products at once in the background.',
                    caution: true,
                    impacts: BULK_UPDATE_IMPACTS,
                }],
            },
        },
        {
            event: 'done',
            data: { message_id: MESSAGE_ID, conversation_id: CONVERSATION_ID, pending_confirmation: true },
        },
    ],
    status: { message_id: MESSAGE_ID },
    confirm: [
        { event: 'tool_call', data: { id: 'toolu_bulk_queue_1', name: 'product_bulk_update', input: { action: 'queue_update' } } },
        ...textDeltas('The update runs in the background as '),
        { event: 'text', data: { text: '[job #' + BULK_UPDATE_JOB_ID + '](/admin/mago/jobs/view/id/' + BULK_UPDATE_JOB_ID + '/).' } },
        { event: 'done', data: { conversation_id: CONVERSATION_ID } },
    ],
    reject: { success: true },
}

export const bulkUpdateJobProgress = {
    id: BULK_UPDATE_JOB_ID,
    title: 'Add 3 bags to Gear > Bags',
    status: 'completed',
    status_label: 'Completed',
    text: '3 of 3 products changed',
    message: '',
    percentage: 100,
    prepared_percentage: 100,
    is_moving: false,
    url: '/admin/mago/jobs/view/id/' + BULK_UPDATE_JOB_ID + '/',
    action: 'See the changes',
};
