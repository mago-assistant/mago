/*
 * Copyright © Mago Assistant
 */

import {expect, test, type Page} from '@playwright/test';
import {PROVIDER_ROUND_TRIP_TIMEOUT} from 'Config/timeouts';

const CONDITIONS = '[id^="catalog_rule_formrule_conditions_fieldset_"]';

/**
 * The catalog price rule has one condition tree, which products get the discount. One sentence
 * fills it in next to the fields, through the real server path (WireMock answers as the model
 * would), and Magento's own Save stores it. Catalog rules have no REST API, so the saved rule is
 * read back from its own edit page and deleted from there.
 */
async function openNewCatalogPriceRule(page: Page) {
  const adminPath = process.env.ADMIN_PATH || 'admin';

  await page.goto('/' + adminPath + '/admin/dashboard', {waitUntil: 'load'});
  await page.goto(String(await page.locator('a[href*="catalog_rule/promo_catalog/index"]').first().getAttribute('href')), {waitUntil: 'load'});
  await page.locator('#add').click();
  await page.waitForFunction(() => !!(window as any).magoFormBridge && (window as any).magoFormBridge.snapshot().hasForm);
  await page.waitForFunction(() => (window as any).require.defined('MagoAssistant_Mago/js/inline-assist'));
}

async function deleteOpenRule(page: Page) {
  if (!(await page.locator('#delete').count())) {
    return;
  }
  await page.locator('#delete').click();
  await page.locator('.modal-popup.confirm .action-accept').click();
  await page.waitForLoadState('load');
}

test('it fills in a catalog price rule with its conditions, ready to tweak and save', async ({page}) => {
  test.setTimeout(120000);
  await openNewCatalogPriceRule(page);
  await page.locator('[name="name"]').focus();
  await page.locator('[name="name"]').press('Control+i');
  await page.locator('.mago-inline-input').fill('E2E Field Assist Catalog Rule Check: 10% off everything in the default category');
  await page.locator('.mago-inline-input').press('Enter');

  await expect(page.locator('.mago-inline-preview .mago-inline-change-label')).toContainText(['Rule Name', 'Conditions'], {timeout: PROVIDER_ROUND_TRIP_TIMEOUT});
  await page.locator('.mago-inline-popover').getByRole('button', {name: 'Use these values'}).click();
  await expect(page.locator('.mago-inline-done')).toContainText('The conditions are set.');
  await page.locator('.mago-inline-input').press('Escape');

  await expect(page.locator(`${CONDITIONS} [name="rule[conditions][1--1][attribute]"]`)).toHaveValue('category_ids');
  await expect(page.locator(`${CONDITIONS} [name="rule[conditions][1--1][value]"]`)).toHaveValue('2');
  await expect(page.locator('[name="from_date"]')).toHaveValue('12/16/2026');
  await expect(page.locator('[name="to_date"]')).toHaveValue('12/31/2026');

  await page.locator('#save_and_continue').click();
  await expect(page.locator('.message-success').first()).toBeVisible({timeout: 30000});
  try {
    await page.waitForFunction(() => !!(window as any).magoFormBridge && (window as any).magoFormBridge.snapshot().hasForm);
    await expect(page.locator('[name="name"]')).toHaveValue('E2E Field Assist Catalog Rule');
    await expect(page.locator('[name="from_date"]')).toHaveValue('12/16/2026');
    await expect(page.locator('[name="to_date"]')).toHaveValue('12/31/2026');
    await page.locator('[data-index="block_promo_catalog_edit_tab_conditions"] .fieldset-wrapper-title').click();
    await expect(page.locator(`${CONDITIONS} [name="rule[conditions][1--1][attribute]"]`)).toHaveValue('category_ids');
    await expect(page.locator(`${CONDITIONS} [name="rule[conditions][1--1][value]"]`)).toHaveValue('2');
  } finally {
    await deleteOpenRule(page);
  }
});
