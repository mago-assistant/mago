/*
 * Copyright © Mago Assistant
 */

import {expect, test} from '@playwright/test';
import ChatPanel from 'Pages/backend/ChatPanel';
import ChatMock from 'Actions/backend/ChatMock';

const chatPanel = new ChatPanel();
const chatMock = new ChatMock();

const CONVERSATION_ID = 4469;

/**
 * The lookups of a turn are stored as their own row, and a reload draws them in the bubble of the
 * answer that follows. When that answer came back empty, they belong to their own turn, not under
 * the next, unrelated answer.
 */
test('A lookup followed by an empty answer stays in its own turn after a reload', async ({page}) => {
  await chatMock.install(page, {
    stream: [],
    history: {conversations: [{entity_id: CONVERSATION_ID, title: 'Low stock', updated_at: '2026-01-01 10:00:00'}]},
  });
  await page.route(/\/mago\/chat\/load/, (route) => route.fulfill({
    status: 200,
    headers: {'content-type': 'application/json'},
    body: JSON.stringify({
      entity_id: CONVERSATION_ID,
      title: 'Low stock',
      tokens: {},
      messages: [
        {entity_id: 1, role: 'user', content: 'Which products are low on stock?', tool_calls: null, created_at: '2026-01-01 10:00:00'},
        {
          entity_id: 2,
          role: 'assistant',
          content: '',
          created_at: '2026-01-01 10:00:01',
          tool_calls: JSON.stringify([{
            id: 'aB3dE5gH7',
            name: 'inventory_report',
            input: {action: 'low_stock'},
            stored_read: true,
            status: 'done',
            status_message: 'Checking low stock...',
            status_done_message: 'Checked low stock',
          }]),
        },
        {entity_id: 4, role: 'assistant', content: '', tool_calls: null, created_at: '2026-01-01 10:00:02'},
        {entity_id: 5, role: 'user', content: 'What is the store name?', tool_calls: null, created_at: '2026-01-01 10:01:00'},
        {entity_id: 6, role: 'assistant', content: 'The store is called Luma.', tool_calls: null, created_at: '2026-01-01 10:01:01'},
      ],
    }),
  }));

  await chatPanel.openOnDashboard(page);
  await page.locator('#mago-history').click();
  await page.locator('.mago-history-item-title', {hasText: 'Low stock'}).click();

  await expect(chatPanel.lastAssistantMessage(page)).toContainText('The store is called Luma.');
  await expect(chatPanel.lastAssistantMessage(page)).not.toContainText('Checked low stock');
  await expect(chatPanel.assistantMessages(page)).toHaveCount(2);
  await expect(chatPanel.assistantMessages(page).first()).toContainText('Checked low stock');
});
