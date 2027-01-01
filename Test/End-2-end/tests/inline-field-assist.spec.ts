/*
 * Copyright © Mago Assistant
 */

import {expect, test, type Page} from '@playwright/test';
import ChatPanel from 'Pages/backend/ChatPanel';
import ChatMock, {type SseEvent, textDeltas} from 'Actions/backend/ChatMock';
import MagentoApi from 'Services/MagentoApi';

const chatPanel = new ChatPanel();
const chatMock = new ChatMock();
const magentoApi = new MagentoApi();

const CONVERSATION_ID = 9101;
const PRICE_PATH = 'data.product.price';
const META_DESCRIPTION_PATH = 'data.product.meta_description';
const VALUE_CAP = 20000;

const trigger = (page: Page) => page.locator('.mago-inline-trigger');
const popover = (page: Page) => page.locator('.mago-inline-popover');
const priceInput = (page: Page) => page.locator('[name="product[price]"]');
const metaDescriptionInput = (page: Page) => page.locator('[name="product[meta_description]"]');

/**
 * The stream answer of a field assist turn that proposes values: the same events the Stream
 * controller sends when field_assist propose_values ran, so no provider is involved.
 */
function proposalStream(productId: number, changes: Record<string, unknown>[], note = ''): SseEvent[] {
  return [
    {event: 'conversation', data: {conversation_id: CONVERSATION_ID, admin_user: 'Tester'}},
    {event: 'tool_status', data: {name: 'field_assist', status: 'running', message: 'Working out a value...'}},
    {
      event: 'form_apply',
      data: {
        type: 'inline_proposal',
        target: {namespace: 'product_form', entity_type: 'product', entity_id: String(productId), store_id: '', is_new: false},
        focused_path: changes[0].path,
        note,
        changes,
      },
    },
    ...textDeltas('Here is a proposal.'),
    {event: 'done', data: {message_id: 1, conversation_id: CONVERSATION_ID, pending_confirmation: false}},
  ];
}

async function openProduct(page: Page, productId: number) {
  const url = await chatPanel.keyedUrlFor(page, 'catalog/product/edit/id/' + productId);

  await page.goto(url, {waitUntil: 'load'});
  await chatPanel.waitForFormRegistered(page);
  await page.waitForFunction(() => {
    const requirejs = (window as any).require;

    return !!requirejs && typeof requirejs.defined === 'function' && requirejs.defined('MagoAssistant_Mago/js/inline-assist');
  });
}

async function askAbout(page: Page, input: ReturnType<typeof priceInput>, message: string) {
  await input.focus();
  await expect(trigger(page)).toBeVisible();
  await trigger(page).click();
  await expect(popover(page)).toBeVisible();
  await popover(page).locator('.mago-inline-input').fill(message);
  await popover(page).locator('.mago-inline-input').press('Enter');
}

test.describe('Field assist on the product form', () => {
  test.describe.configure({mode: 'serial'});

  let sku: string;
  let productId: number;

  test.beforeAll(async ({request}) => {
    const product = await magentoApi.createProduct(request);

    sku = product.sku;
    productId = product.id;
  });

  test.afterAll(async ({request}) => {
    await magentoApi.deleteProduct(request, sku);
  });

  test('it shows the icon next to the label of the field the admin is on', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);

    await priceInput(page).focus();

    await expect(trigger(page)).toBeVisible();
    await expect(trigger(page)).toHaveAttribute('aria-label', /Price/);
    const icon = await trigger(page).boundingBox();
    const label = await page.locator('.admin__field[data-index="price"] .admin__field-label').boundingBox();
    const control = await page.locator('.admin__field[data-index="price"] .admin__field-control').boundingBox();
    expect(icon!.y + icon!.height / 2).toBeGreaterThan(label!.y);
    expect(icon!.y + icon!.height / 2).toBeLessThan(label!.y + label!.height);
    expect(icon!.x + icon!.width).toBeLessThanOrEqual(control!.x);
  });

  test('it shows no icon outside a form field', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    await priceInput(page).focus();
    await expect(trigger(page)).toBeVisible();

    await page.mouse.move(1, 1);
    await page.locator('#mago-dock-input').focus();

    await expect(trigger(page)).toBeHidden();
  });

  test('it sends the field it is about along with the form', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    await chatMock.install(page, {stream: proposalStream(productId, [
      {path: PRICE_PATH, label: 'Price', type: 'input', previous_value: '19.99', value: '22.99', clear_use_default: false},
    ])});
    const sent = page.waitForRequest(/\/mago\/chat\/stream/);

    await askAbout(page, priceInput(page), 'Add 15%');

    const body = (await sent).postDataJSON();
    expect(body.message).toBe('Add 15%');
    expect(body.inline.path).toBe(PRICE_PATH);
    expect(body.page_context.namespace).toBe('product_form');
    expect(body.page_context.route).toContain('/catalog/product/edit/');
  });

  test('it previews a proposal and stages it only on Apply', async ({page, request}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    await chatMock.install(page, {stream: proposalStream(productId, [
      {path: PRICE_PATH, label: 'Price', type: 'input', previous_value: '19.99', value: '22.99', clear_use_default: false},
    ], '19.99 plus 15%')});

    await askAbout(page, priceInput(page), 'Add 15%');

    await expect(popover(page).locator('.mago-inline-new ins')).toHaveText('22.99');
    await expect(popover(page).locator('.mago-inline-note')).toHaveText('19.99 plus 15%');
    await expect(priceInput(page)).toHaveValue('19.99');

    await popover(page).getByRole('button', {name: 'Use this value'}).click();

    await expect(priceInput(page)).toHaveValue('22.99');
    await expect(popover(page).locator('.mago-inline-done')).toContainText('Not saved yet');
    await expect(popover(page).getByRole('button', {name: 'Undo'})).toBeFocused();
    expect((await magentoApi.findProduct(request, sku)).price).toBe(19.99);
  });

  test('it undoes an applied proposal', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    await chatMock.install(page, {stream: proposalStream(productId, [
      {path: PRICE_PATH, label: 'Price', type: 'input', previous_value: '19.99', value: '22.99', clear_use_default: false},
    ])});
    await askAbout(page, priceInput(page), 'Add 15%');
    await popover(page).getByRole('button', {name: 'Use this value'}).click();
    await expect(priceInput(page)).toHaveValue('22.99');

    await popover(page).getByRole('button', {name: 'Undo'}).click();

    await expect(priceInput(page)).toHaveValue('19.99');
    await expect(popover(page).locator('.mago-inline-hint')).toContainText('Undone.');
  });

  test('it discards a proposal without touching the field', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    await chatMock.install(page, {stream: proposalStream(productId, [
      {path: PRICE_PATH, label: 'Price', type: 'input', previous_value: '19.99', value: '22.99', clear_use_default: false},
    ])});
    await askAbout(page, priceInput(page), 'Add 15%');

    await popover(page).getByRole('button', {name: 'Discard'}).click();

    await expect(popover(page).locator('.mago-inline-preview')).toHaveCount(0);
    await expect(priceInput(page)).toHaveValue('19.99');
  });

  test('it lists every field a proposal touches', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    await chatMock.install(page, {stream: proposalStream(productId, [
      {path: PRICE_PATH, label: 'Price', type: 'input', previous_value: '19.99', value: '22.99', clear_use_default: false},
      {path: META_DESCRIPTION_PATH, label: 'Meta Description', type: 'textarea', previous_value: '', value: 'Now 15% more', clear_use_default: false},
    ])});

    await askAbout(page, priceInput(page), 'Add 15% and say so in the meta description');

    await expect(popover(page).locator('.mago-inline-change-label')).toHaveText(['Price', 'Meta Description']);
  });

  test('it shows a long text as a word diff', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    await page.locator('[data-index="search-engine-optimization"] .fieldset-wrapper-title').click();
    await metaDescriptionInput(page).fill('A warm jacket for cold days.');
    await chatMock.install(page, {stream: proposalStream(productId, [
      {path: META_DESCRIPTION_PATH, label: 'Meta Description', type: 'textarea', previous_value: 'A warm jacket for cold days.', value: 'A warm waterproof jacket for cold days.', clear_use_default: false},
    ])});

    await askAbout(page, metaDescriptionInput(page), 'Mention it is waterproof');

    await expect(popover(page).locator('.mago-inline-text ins')).toContainText('waterproof');
    await expect(popover(page).locator('.mago-inline-length')).toContainText('39 characters · 150 to 160 recommended · at most 255');
  });

  test('it shows the reply when nothing is proposed', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    await chatMock.install(page, {stream: [
      {event: 'conversation', data: {conversation_id: CONVERSATION_ID, admin_user: 'Tester'}},
      ...textDeltas('I cannot know the weight from this form. Check the supplier sheet.'),
      {event: 'done', data: {message_id: 1, conversation_id: CONVERSATION_ID, pending_confirmation: false}},
    ]});

    await askAbout(page, priceInput(page), 'Find the weight');

    await expect(popover(page).locator('.mago-inline-reply')).toHaveText('I cannot know the weight from this form. Check the supplier sheet.');
    await expect(popover(page).getByRole('button', {name: 'Use this value'})).toHaveCount(0);
  });

  test('it shows a refusal from the server', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    await chatMock.install(page, {stream: [
      {event: 'error', data: {error: 'That field is disabled on this form.'}},
      {event: 'done', data: {}},
    ]});

    await askAbout(page, priceInput(page), 'Add 15%');

    await expect(popover(page).locator('.mago-inline-reply')).toHaveText('That field is disabled on this form.');
  });

  test('it refuses a field over the value cap without asking anyone', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    await page.locator('[data-index="search-engine-optimization"] .fieldset-wrapper-title').click();
    let requests = 0;
    await page.route(/\/mago\/chat\/stream/, async (route) => {
      requests++;
      await route.abort();
    });
    await metaDescriptionInput(page).fill('x'.repeat(VALUE_CAP) + ' Final clause: honor warranty.');

    await askAbout(page, metaDescriptionInput(page), 'Make it more formal');

    await expect(popover(page).locator('.mago-inline-reply')).toHaveText(
      'This field holds more than 20000 characters, too long for field assist. Ask in the chat instead.'
    );
    expect(requests).toBe(0);
    await expect(metaDescriptionInput(page)).toHaveValue(/Final clause: honor warranty\.$/);
  });

  test('it sends a value of exactly the cap whole', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    await page.locator('[data-index="search-engine-optimization"] .fieldset-wrapper-title').click();
    const value = 'x'.repeat(VALUE_CAP - 29) + 'Final clause: honor warranty.';
    await metaDescriptionInput(page).fill(value);
    await chatMock.install(page, {stream: [...textDeltas('Done.'), {event: 'done', data: {}}]});
    const sent = page.waitForRequest(/\/mago\/chat\/stream/);

    await askAbout(page, metaDescriptionInput(page), 'Make it more formal');

    expect((await sent).postDataJSON().inline.value).toBe(value);
  });

  test('it opens with Ctrl+I and closes with Escape, back on the field', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    await priceInput(page).focus();

    await priceInput(page).press('Control+i');
    await expect(popover(page)).toBeVisible();
    await expect(popover(page).locator('.mago-inline-input')).toBeFocused();

    await popover(page).locator('.mago-inline-input').press('Escape');
    await expect(popover(page)).toHaveCount(0);
    await expect(priceInput(page)).toBeFocused();
  });

  test('it keeps an Undo under the field after the popover closes', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    await chatMock.install(page, {stream: proposalStream(productId, [
      {path: PRICE_PATH, label: 'Price', type: 'input', previous_value: '19.99', value: '22.99', clear_use_default: false},
    ])});
    await askAbout(page, priceInput(page), 'Add 15%');
    await popover(page).getByRole('button', {name: 'Use this value'}).click();
    await popover(page).locator('.mago-inline-input').press('Escape');
    await expect(popover(page)).toHaveCount(0);

    const marker = page.locator('.admin__field[data-index="price"] .mago-inline-applied');
    await expect(marker).toContainText('not saved yet');
    await marker.getByRole('button', {name: 'Undo'}).click();

    await expect(priceInput(page)).toHaveValue('19.99');
    await expect(marker).toHaveCount(0);
  });

  test('it closes on a click outside and on Escape in the field', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    await priceInput(page).focus();
    await priceInput(page).press('Control+i');
    await expect(popover(page)).toBeVisible();

    await page.locator('.page-title').click();
    await expect(popover(page)).toHaveCount(0);

    await priceInput(page).focus();
    await priceInput(page).press('Control+i');
    await priceInput(page).focus();
    await priceInput(page).press('Escape');
    await expect(popover(page)).toHaveCount(0);
  });

  test('it keeps Tab inside the popover', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    await priceInput(page).focus();
    await priceInput(page).press('Control+i');

    for (let i = 0; i < 4; i++) {
      await page.keyboard.press('Tab');
      expect(await page.evaluate(() => !!document.activeElement && !!document.activeElement.closest('.mago-inline-popover'))).toBe(true);
    }
  });

  test('it leaves out a change that changes nothing', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    await chatMock.install(page, {stream: proposalStream(productId, [
      {path: PRICE_PATH, label: 'Price', type: 'input', previous_value: '19.99', value: '19.99', clear_use_default: false},
    ])});

    await askAbout(page, priceInput(page), 'Round it');

    await expect(popover(page).locator('.mago-inline-unchanged')).toBeVisible();
    await expect(popover(page).getByRole('button', {name: 'Use this value'})).toHaveCount(0);
  });

  test('it lets the admin stop a slow answer and keeps the question', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    await page.route(/\/mago\/chat\/stream/, () => {});

    await askAbout(page, priceInput(page), 'Add 15%');
    await popover(page).getByRole('button', {name: 'Stop'}).click();

    await expect(popover(page).locator('.mago-inline-reply')).toHaveText('Stopped.');
    await expect(popover(page).locator('.mago-inline-input')).toHaveValue('Add 15%');
  });

  test('it names categories instead of showing their ids', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    const categoryId = await page.evaluate(() => {
      const component = (window as any).magoFormBridge.fieldAt('data.product.category_ids');
      const options = (window as any).magoFormBridge.describeField(component, 100).options;

      return String(options.filter((option: any) => option.label.indexOf(' / ') !== -1)[0].value);
    });
    await chatMock.install(page, {stream: proposalStream(productId, [
      {path: 'data.product.category_ids', label: 'Categories', type: 'multiselect', previous_value: '', value: categoryId, clear_use_default: false},
    ])});

    await askAbout(page, page.locator('.admin__field[data-index="category_ids"] .admin__action-multiselect-wrap'), 'Add it to a category');

    await expect(popover(page).locator('.mago-inline-added .mago-inline-chip')).toContainText(' / ');
  });

  test('it offers to shorten a text over the limit Magento only states in the field note', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    await page.locator('[data-index="search-engine-optimization"] .fieldset-wrapper-title').click();
    await chatMock.install(page, {stream: proposalStream(productId, [
      {path: META_DESCRIPTION_PATH, label: 'Meta Description', type: 'textarea', previous_value: '', value: 'x'.repeat(277), clear_use_default: false},
    ])});

    await askAbout(page, metaDescriptionInput(page), 'Write a meta description');

    await expect(popover(page).getByRole('button', {name: 'Shorten to 160 characters'})).toBeVisible();
    await expect(popover(page).getByRole('button', {name: 'Use anyway'})).toBeVisible();
  });

  test('it tells the model about a proposal only for the field it was made for', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    await chatMock.install(page, {stream: proposalStream(productId, [
      {path: PRICE_PATH, label: 'Price', type: 'input', previous_value: '19.99', value: '22.99', clear_use_default: false},
    ])});
    await askAbout(page, priceInput(page), 'Add 15%');
    await expect(popover(page).getByRole('button', {name: 'Use this value'})).toBeVisible();
    await popover(page).locator('.mago-inline-input').press('Escape');

    const sent = page.waitForRequest(/\/mago\/chat\/stream/);
    await askAbout(page, page.locator('[name="product[name]"]'), 'Suggest a name');
    const firstBody = (await sent).postDataJSON();
    expect(firstBody.inline.path).toBe('data.product.name');
    expect(firstBody.inline.proposal_state).toBe('');

    await popover(page).locator('.mago-inline-input').press('Escape');
    const again = page.waitForRequest(/\/mago\/chat\/stream/);
    await askAbout(page, priceInput(page), 'Round it');
    expect((await again).postDataJSON().inline.proposal_state).toBe('discarded');
  });

  test('it keeps a running answer when the admin clicks elsewhere', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    await page.route(/\/mago\/chat\/stream/, () => {});

    await askAbout(page, priceInput(page), 'Add 15%');
    await page.locator('.page-title').click();

    await expect(popover(page)).toBeVisible();
    await expect(popover(page).getByRole('button', {name: 'Stop'})).toBeVisible();
  });

  test('it leaves the focus in the field the admin went on typing in', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    let release: () => void = () => {};
    const answered = new Promise<void>((resolve) => { release = resolve; });
    await page.route(/\/mago\/chat\/stream/, async (route) => {
      await answered;
      await route.fulfill({
        status: 200,
        headers: {'content-type': 'text/event-stream'},
        body: proposalStream(productId, [
          {path: PRICE_PATH, label: 'Price', type: 'input', previous_value: '19.99', value: '22.99', clear_use_default: false},
        ]).map(({event, data}) => `event: ${event}\ndata: ${JSON.stringify(data)}\n\n`).join(''),
      });
    });
    await askAbout(page, priceInput(page), 'Add 15%');

    const weight = page.locator('[name="product[weight]"]');
    await weight.click();
    await weight.fill('0.2');
    release();
    await expect(popover(page).getByRole('button', {name: 'Use this value'})).toBeVisible();
    await page.keyboard.type('5');

    await expect(weight).toHaveValue('0.25');
    await expect(weight).toBeFocused();
  });

  test('it never opens under the sticky page header', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    await page.locator('[data-index="search-engine-optimization"] .fieldset-wrapper-title').click();
    await metaDescriptionInput(page).evaluate((element) => element.scrollIntoView({block: 'center'}));
    await chatMock.install(page, {stream: proposalStream(productId, [
      {path: META_DESCRIPTION_PATH, label: 'Meta Description', type: 'textarea', previous_value: '', value: 'A warm jacket. '.repeat(20), clear_use_default: false},
    ])});

    await askAbout(page, metaDescriptionInput(page), 'Write one');
    await expect(popover(page).getByRole('button', {name: 'Use anyway'})).toBeVisible();

    const header = await page.locator('.page-actions._fixed').boundingBox();
    const box = await popover(page).boundingBox();
    if (header) {
      expect(box!.y).toBeGreaterThanOrEqual(header.y + header.height);
    }
    await expect(popover(page).locator('.mago-inline-close')).toBeInViewport();
  });

  test('it leaves a date field as it was when the date cannot be read', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    await page.locator('.admin__field[data-index="price"] [data-index="advanced_pricing_button"], [data-index="advanced_pricing_button"]').first().click();
    const dateInput = page.locator('[name="product[special_from_date]"]');
    await dateInput.waitFor();

    const results = await page.evaluate(async () => {
      const bridge = (window as any).magoFormBridge;
      const id = bridge.formIdentity();
      const stage = (value: string) => new Promise<any>((resolve) => bridge.apply({
        type: 'form_write',
        target: {namespace: id.namespace, entity_id: id.entityId, store_id: id.storeId || ''},
        changes: [{path: 'data.product.special_from_date', label: 'Special Price From', value}],
        focus: false,
      }, resolve));

      await stage('2026-12-31');
      const unreadable = await stage('2026-02-30');
      const component = bridge.fieldAt('data.product.special_from_date');

      return {failed: unreadable.failed.length, value: component.value(), shown: component.shiftedValue()};
    });

    expect(results).toEqual({failed: 1, value: '12/31/2026', shown: '12/31/2026'});
    await expect(dateInput).toHaveValue('12/31/2026');
  });

  test('it continues the conversation in the chat panel', async ({page}) => {
    test.setTimeout(40000);
    await openProduct(page, productId);
    await chatMock.install(page, {stream: proposalStream(productId, [
      {path: PRICE_PATH, label: 'Price', type: 'input', previous_value: '19.99', value: '22.99', clear_use_default: false},
    ])});
    const loaded = page.waitForRequest(/\/mago\/chat\/load/);
    await askAbout(page, priceInput(page), 'Add 15%');

    await popover(page).getByRole('button', {name: 'Open in chat'}).click();

    expect((await loaded).postData()).toContain(String(CONVERSATION_ID));
    await expect(chatPanel.panel(page)).toHaveClass(/is-open/);
    await expect(popover(page)).toHaveCount(0);
  });
});
