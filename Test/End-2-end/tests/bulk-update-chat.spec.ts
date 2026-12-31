/*
 * Copyright © Mago Assistant
 */

import {expect, type Page, test} from '@playwright/test';
import ChatPanel from 'Pages/backend/ChatPanel';
import ChatMock from 'Actions/backend/ChatMock';
import {
  BULK_UPDATE_CATEGORY,
  BULK_UPDATE_IMPACTS,
  BULK_UPDATE_JOB_ID,
  bulkUpdateJobProgress,
  bulkUpdateQueue,
} from 'Fixtures/scenarios';

const chatPanel = new ChatPanel();
const chatMock = new ChatMock();

const QUESTION = 'Add 24-MB01, 24-MB02 and 24-MB03 to Gear > Bags';

const previewTable = (page: Page) => chatPanel.lastAssistantMessage(page).locator('table');
const impactLines = (page: Page) => page.locator('#mago-messages .mago-impact');
const jobCard = (page: Page) => page.locator('#mago-messages .mago-job-card[data-job-id="' + BULK_UPDATE_JOB_ID + '"]');

/**
 * The job card reads the job's progress from mago/jobs/progress. The job of this scenario only
 * exists in the replayed stream, so its progress is replayed too.
 */
async function installWithJobProgress(page: Page) {
  await chatMock.install(page, bulkUpdateQueue);
  await page.route(/\/mago\/jobs\/progress/, (route) => route.fulfill({
    status: 200,
    headers: {'content-type': 'application/json'},
    body: JSON.stringify(bulkUpdateJobProgress),
  }));
}

/**
 * A bulk update is previewed first and then queued as a background job. The preview shows what
 * changes in words ("added to Gear > Bags", never category ids), the card asks with the job's impact
 * lines, and once allowed the answer links the job with a live card.
 */
test.describe('Bulk update in the chat', () => {
  test('Renders the preview as a table with readable changes', async ({page}) => {
    await installWithJobProgress(page);
    await chatPanel.openOnDashboard(page);

    await chatPanel.askAndAwaitReply(page, QUESTION);

    await expect(previewTable(page).locator('tbody tr')).toHaveCount(3);
    await expect(previewTable(page).locator('thead')).toContainText('Change');
    await expect(previewTable(page).locator('tbody tr').first()).toContainText('24-MB01');
    await expect(previewTable(page).locator('tbody tr').first()).toContainText('added to ' + BULK_UPDATE_CATEGORY);
  });

  test('Asks with every impact line of the job and an acknowledgement', async ({page}) => {
    await installWithJobProgress(page);
    await chatPanel.openOnDashboard(page);

    await chatPanel.askAndAwaitReply(page, QUESTION);

    await expect(impactLines(page)).toHaveCount(BULK_UPDATE_IMPACTS.length);
    for (const [index, line] of BULK_UPDATE_IMPACTS.entries()) {
      await expect(impactLines(page).nth(index)).toContainText(line);
    }
    await expect(chatPanel.acknowledgement(page)).toBeVisible();
    await expect(chatPanel.confirmButton(page)).toBeDisabled();
  });

  test('Allowing sends the confirmation and shows a card for the job', async ({page}) => {
    await installWithJobProgress(page);
    await chatPanel.openOnDashboard(page);
    await chatPanel.askAndAwaitReply(page, QUESTION);
    await chatPanel.acknowledgement(page).click();

    const confirmRequest = page.waitForRequest(/\/mago\/chat\/confirm/);
    await chatPanel.confirmButton(page).click();

    expect(JSON.parse((await confirmRequest).postData() ?? '{}')).toMatchObject({acknowledged: true});
    await expect(jobCard(page)).toBeVisible();
    await expect(jobCard(page).locator('.mago-job-card-title')).toHaveText('Job #' + BULK_UPDATE_JOB_ID + ' · ' + bulkUpdateJobProgress.title);
    await expect(jobCard(page).locator('.mago-job-card-text')).toHaveText(bulkUpdateJobProgress.text);
    await expect(jobCard(page).locator('.mago-job-card-action')).toHaveText(bulkUpdateJobProgress.action);
  });
});
