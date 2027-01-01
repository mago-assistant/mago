/*
 * Copyright © Mago Assistant
 */

import {expect, test, type Page} from '@playwright/test';
import MagentoApi from 'Services/MagentoApi';
import {PROVIDER_ROUND_TRIP_TIMEOUT} from 'Config/timeouts';

const magentoApi = new MagentoApi();
const RULE_NAME = 'E2E Field Assist Rule';
const CONDITIONS = '#sales_rule_formrule_conditions_fieldset_';
const ACTIONS = '#sales_rule_formrule_actions_fieldset_';

/**
 * One sentence on a new cart price rule fills in the fields and both condition trees, staged and
 * not saved, through the real server path: WireMock answers as the model would, with one
 * field_assist call carrying fields, rule_conditions and rule_actions. Magento renders the trees,
 * the popover swaps them in, and Magento's own Save stores them.
 */
async function openNewCartPriceRule(page: Page) {
  const adminPath = process.env.ADMIN_PATH || 'admin';

  await page.goto('/' + adminPath + '/admin/dashboard', {waitUntil: 'load'});
  await page.goto(String(await page.locator('a[href*="sales_rule/promo_quote/index"]').first().getAttribute('href')), {waitUntil: 'load'});
  await page.locator('#add').click();
  await page.waitForFunction(() => !!(window as any).magoFormBridge && (window as any).magoFormBridge.snapshot().hasForm);
  await page.waitForFunction(() => (window as any).require.defined('MagoAssistant_Mago/js/inline-assist'));
}

async function askOnRuleName(page: Page) {
  await page.locator('[name="name"]').focus();
  await page.locator('[name="name"]').press('Control+i');
  await page.locator('.mago-inline-input').fill('E2E Field Assist Rule Check: 10% off when the cart is above 50');
  await page.locator('.mago-inline-input').press('Enter');
  await expect(page.locator('.mago-inline-preview')).toBeVisible({timeout: PROVIDER_ROUND_TRIP_TIMEOUT});
}

test.describe('Field assist on a cart price rule', () => {
  /* The canned answer always names the rule the same, so a parallel test's cleanup would delete
     the rule another one just saved */
  test.describe.configure({mode: 'serial'});

  test.afterEach(async ({request}) => {
    await magentoApi.deleteCartPriceRule(request, RULE_NAME);
  });

  test('it previews the fields and the conditions in one proposal', async ({page}) => {
    test.setTimeout(60000);
    await openNewCartPriceRule(page);

    await askOnRuleName(page);

    const preview = page.locator('.mago-inline-preview');
    await expect(preview.locator('.mago-inline-change-label')).toContainText(['Rule Name', 'Discount Amount', 'Conditions', 'Apply to these items']);
    await expect(preview).toContainText('subtotal');
    await expect(page.locator(`${CONDITIONS} [name="rule[conditions][1--1][value]"]`)).toHaveCount(0);
  });

  test('it stages the conditions so they can be tweaked and saved', async ({page, request}) => {
    test.setTimeout(90000);
    await openNewCartPriceRule(page);
    await askOnRuleName(page);

    await page.locator('.mago-inline-popover').getByRole('button', {name: 'Use these values'}).click();
    await expect(page.locator('.mago-inline-done')).toContainText('The conditions are set.');
    await page.locator('.mago-inline-input').press('Escape');

    await expect(page.locator(`${CONDITIONS} [name="rule[conditions][1--1][attribute]"]`)).toHaveValue('base_subtotal');
    await expect(page.locator(`${ACTIONS} [name="rule[actions][1--1][attribute]"]`)).toHaveValue('category_ids');
    await page.locator(`${CONDITIONS} .rule-param a:has-text("50")`).first().click();
    await page.locator(`${CONDITIONS} input[name="rule[conditions][1--1][value]"]`).fill('75');
    await page.locator(`${CONDITIONS} input[name="rule[conditions][1--1][value]"]`).press('Enter');
    await page.locator('#save').click();
    await expect(page.locator('.message-success')).toContainText('You saved the rule.', {timeout: 30000});

    const rule = await magentoApi.findCartPriceRule(request, RULE_NAME);
    expect(rule.discount_amount).toBe(10);
    expect(rule.condition.conditions[0]).toMatchObject({attribute_name: 'base_subtotal', operator: '>', value: '75'});
    expect(rule.action_condition.conditions[0]).toMatchObject({attribute_name: 'category_ids', value: '2'});
  });

  test('it puts the original conditions back on Undo', async ({page}) => {
    test.setTimeout(60000);
    await openNewCartPriceRule(page);
    await askOnRuleName(page);
    await page.locator('.mago-inline-popover').getByRole('button', {name: 'Use these values'}).click();
    await expect(page.locator(`${CONDITIONS} [name="rule[conditions][1--1][value]"]`)).toHaveCount(1);

    await page.locator('.mago-inline-popover').getByRole('button', {name: 'Undo'}).click();

    await expect(page.locator(`${CONDITIONS} [name="rule[conditions][1--1][value]"]`)).toHaveCount(0);
    await expect(page.locator('[name="name"]')).toHaveValue('');
  });
});
