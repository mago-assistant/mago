/*
 * Copyright © Mago Assistant
 */

import {expect, test} from '@playwright/test';
import ChatPanel from 'Pages/backend/ChatPanel';
import ChatMock from 'Actions/backend/ChatMock';
import {BATCH_CMS_CONTENT, BATCH_CONFIG_VALUE, batchWrites} from 'Fixtures/scenarios';

const chatPanel = new ChatPanel();
const chatMock = new ChatMock();

/**
 * Several writes proposed in one turn share one card where the admin ticks what runs. Nothing may
 * be ticked for them, and what a row runs has to be readable in full before it is ticked: the one
 * line summary is a reminder, not the review.
 */
test.describe('Batch write confirmation', () => {
  test('Keeps the plan and limit per operation visible as the selection changes', async ({page}) => {
    const codes = (quantity: number) => ({
      id: 'codes_' + quantity, name: 'coupon_manager', caution: true,
      input: {action: 'create_coupon', rule_id: 5, quantity},
      bulk: {type: 'coupon_codes', count: quantity, total: 100, limit: 100},
    });
    const links = {
      id: 'links', name: 'product_links', caution: true,
      input: {action: 'remove_links', skus: ['A'], link_type: 'related'},
      bulk: {type: 'product_links', count: 41, total: 41, limit: 50},
    };
    await chatMock.install(page, {
      stream: [
        {event: 'conversation', data: {conversation_id: 1}},
        {event: 'confirm', data: {message_id: 2, tools: [codes(60), links, codes(40)]}},
        {event: 'done', data: {message_id: 2, pending_confirmation: true}},
      ],
      confirm: [
        {event: 'text', data: {text: 'This request includes 41 product link changes. The limit is 40 per confirmation. Nothing was saved.'}},
        {event: 'done', data: {message_id: 3, pending_confirmation: false, superseded: true}},
      ],
    });
    await chatPanel.openOnDashboard(page);
    await chatPanel.ask(page, 'Generate codes and remove related products');
    const limits = page.locator('.mago-confirm-limit');
    await expect(limits).toHaveCount(2);
    await expect(limits).toContainText(['Coupon codes', 'Product link changes']);
    await expect(limits).toContainText(['100 planned · Limit 100', '41 planned · Limit 50']);
    const selected = limits.locator('.mago-limit-selected');
    await expect(selected).toHaveText(['0 selected', '0 selected']);
    for (const row of await chatPanel.batchRows(page).all()) {
      await row.click();
    }
    await expect(selected).toHaveText(['100 selected', '41 selected']);
    await chatPanel.batchRows(page).nth(0).click();
    await expect(selected).toHaveText(['40 selected', '41 selected']);
    await expect(limits.first()).toContainText('100 planned · Limit 100');
    await expect(chatPanel.confirmButton(page)).toBeDisabled();
    await chatPanel.acknowledgement(page).click();
    await chatPanel.confirmButton(page).click();
    await expect(chatPanel.lastAssistantMessage(page)).toContainText('The limit is 40 per confirmation.');
    await expect(chatPanel.confirmActions(page)).toHaveCount(0);
    await expect(page.locator('#mago-messages .mago-line.is-skipped')).toContainText('not run');
  });

  test('Starts with every action unticked and nothing to run', async ({page}) => {
    await chatMock.install(page, batchWrites);

    await chatPanel.openOnDashboard(page);
    await chatPanel.ask(page, 'Update the base link and the home page');

    await expect(chatPanel.batchRows(page)).toHaveCount(2);
    for (const row of await chatPanel.batchRows(page).all()) {
      await expect(row).toHaveAttribute('aria-checked', 'false');
    }
    await expect(chatPanel.confirmButton(page)).toBeDisabled();
  });

  test('Shows every argument of every action in full, as text', async ({page}) => {
    await chatMock.install(page, batchWrites);

    await chatPanel.openOnDashboard(page);
    await chatPanel.ask(page, 'Update the base link and the home page');

    await expect(chatPanel.batchArguments(page)).toHaveCount(2);
    for (const details of await chatPanel.batchArguments(page).all()) {
      await details.locator('summary').click();
    }

    const configArguments = chatPanel.batchArguments(page).nth(0);
    const cmsArguments = chatPanel.batchArguments(page).nth(1);
    await expect(configArguments).toContainText('web/unsecure/base_link_url');
    await expect(configArguments).toContainText(BATCH_CONFIG_VALUE);
    await expect(cmsArguments).toContainText(BATCH_CMS_CONTENT);
    await expect(page.locator('#mago-messages script')).toHaveCount(0);
    expect(await page.title()).not.toBe('owned');
  });

  test('Opening the arguments does not tick the row', async ({page}) => {
    await chatMock.install(page, batchWrites);

    await chatPanel.openOnDashboard(page);
    await chatPanel.ask(page, 'Update the base link and the home page');
    await chatPanel.batchArguments(page).nth(0).locator('summary').click();

    await expect(chatPanel.batchRows(page).nth(0)).toHaveAttribute('aria-checked', 'false');
    await expect(chatPanel.confirmButton(page)).toBeDisabled();
  });

  test('Runs only the ticked action, once, even on a double click', async ({page}) => {
    await chatMock.install(page, batchWrites);
    const confirmCalls = chatMock.countRequestsTo(page, /\/mago\/chat\/confirm/);

    await chatPanel.openOnDashboard(page);
    await chatPanel.ask(page, 'Update the base link and the home page');
    await chatPanel.batchRows(page).nth(1).click();
    await expect(chatPanel.confirmButton(page)).toBeEnabled();

    const confirmRequest = page.waitForRequest(/\/mago\/chat\/confirm/);
    await chatPanel.confirmButton(page).dblclick();

    expect(JSON.parse((await confirmRequest).postData() ?? '{}')).toMatchObject({tool_call_ids: ['toolu_cms_2']});
    await expect(chatPanel.lastAssistantMessage(page)).toContainText('Updated the home page.');
    expect(confirmCalls.total()).toBe(1);
  });
});
