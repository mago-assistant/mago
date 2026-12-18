/*
 * Copyright © Mago Assistant
 */

import {execFileSync} from 'node:child_process';
import path from 'node:path';
import {expect, type Page, test} from '@playwright/test';
import ChatPanel from 'Pages/backend/ChatPanel';
import ChatMock from 'Actions/backend/ChatMock';
import {lookupProduct} from 'Fixtures/scenarios';

const chatPanel = new ChatPanel();
const chatMock = new ChatMock();

const FILE_PREFIX = 'e2e-spreadsheet-' + Date.now().toString(36) + '-';
const DATA_FILES_SCRIPT = path.resolve(__dirname, '../support/seed/data-files.php');
const SKU_LIST = 'sku,price\n24-MB01,10\n24-MB02,12\n24-MB03,14\n';

type DroppedFile = {name: string; type: string; content: string};

const spreadsheetButton = (page: Page) => page.locator('#mago-input-area .mago-data-file-btn');
const spreadsheetChips = (page: Page) => page.locator('.mago-data-files-preview .mago-attachment-chip');
const dropNotice = (page: Page) => page.locator('p.mago-drop-notice');
const uploadRequest = (page: Page) => page.waitForResponse((response) => response.url().includes('/mago/chat/uploadData'));

/**
 * Drops files on the chat panel the way the browser does: dragenter, dragover and drop events that
 * carry a DataTransfer with the files. Playwright has no native file drag from outside the page.
 */
async function dropOnChat(page: Page, files: DroppedFile[]) {
  await page.evaluate((dropped) => {
    const target = document.querySelector('#mago-chat') as HTMLElement;
    const transfer = new DataTransfer();
    dropped.forEach((file) => transfer.items.add(new File([file.content], file.name, {type: file.type})));

    ['dragenter', 'dragover', 'drop'].forEach((type) => {
      target.dispatchEvent(new DragEvent(type, {bubbles: true, cancelable: true, dataTransfer: transfer}));
    });
  }, files);
}

const csv = (name: string): DroppedFile => ({name: FILE_PREFIX + name, type: 'text/csv', content: SKU_LIST});
const pdf = (name: string): DroppedFile => ({name: FILE_PREFIX + name, type: 'application/pdf', content: '%PDF-1.4 not a spreadsheet'});

async function openWithMock(page: Page) {
  await chatMock.install(page, lookupProduct);
  await chatPanel.openOnDashboard(page);
}

/**
 * A spreadsheet with a column of SKUs can be attached to a message, with its button or by dropping
 * it on the chat. The upload goes to the real mago/chat/uploadData endpoint, which only parses the
 * file; no AI is involved.
 */
test.describe('Spreadsheet upload', () => {
  test.afterAll(() => {
    execFileSync('php', [DATA_FILES_SCRIPT, 'delete', FILE_PREFIX]);
  });

  test('Has a button to attach a spreadsheet next to the input', async ({page}) => {
    await openWithMock(page);

    await expect(spreadsheetButton(page)).toBeVisible();
    await expect(spreadsheetButton(page)).toHaveAttribute('aria-label', 'Attach a spreadsheet (CSV, TSV or TXT) with a column of SKUs');
  });

  test('Shows a dropped CSV as a chip with its rows and columns', async ({page}) => {
    await openWithMock(page);
    const uploaded = uploadRequest(page);

    await dropOnChat(page, [csv('skus.csv')]);
    await uploaded;

    await expect(spreadsheetChips(page)).toHaveCount(1);
    await expect(spreadsheetChips(page).first()).toContainText(FILE_PREFIX + 'skus.csv');
    await expect(spreadsheetChips(page).first()).toContainText('3 rows · columns: sku, price');
    await expect(dropNotice(page)).toBeHidden();
  });

  test('Explains once what it reads when a PDF is dropped, also after a second one', async ({page}) => {
    const uploads = chatMock.countRequestsTo(page, /\/mago\/chat\/uploadData/);
    await openWithMock(page);

    await dropOnChat(page, [pdf('invoice.pdf')]);
    await expect(dropNotice(page)).toBeVisible();
    await expect(dropNotice(page)).toContainText(/CSV, TSV or TXT spreadsheets\. Save an Excel sheet as CSV and add it again\./);
    await dropOnChat(page, [pdf('second.pdf')]);

    await expect(dropNotice(page)).toHaveCount(1);
    await expect(dropNotice(page)).toBeVisible();
    await expect(spreadsheetChips(page)).toHaveCount(0);
    await expect(chatPanel.assistantMessages(page)).toHaveCount(0);
    expect(uploads.total()).toBe(0);
  });

  test('Hides the notice once a spreadsheet is dropped after a file it cannot read', async ({page}) => {
    await openWithMock(page);
    await dropOnChat(page, [pdf('invoice.pdf')]);
    await expect(dropNotice(page)).toBeVisible();
    const uploaded = uploadRequest(page);

    await dropOnChat(page, [csv('after-pdf.csv')]);
    await uploaded;

    await expect(spreadsheetChips(page)).toHaveCount(1);
    await expect(dropNotice(page)).toBeHidden();
  });

  test('Leaves a paste of text with a picture of the cells to the input', async ({page}) => {
    const uploads = chatMock.countRequestsTo(page, /\/mago\/chat\/uploadData/);
    await openWithMock(page);

    const isPrevented = await page.evaluate(() => {
      const transfer = new DataTransfer();
      transfer.setData('text/plain', '24-MB01\n24-MB02');
      transfer.items.add(new File(['not really a png'], 'cells.png', {type: 'image/png'}));
      const paste = new ClipboardEvent('paste', {bubbles: true, cancelable: true, clipboardData: transfer});
      document.querySelector('#mago-input')!.dispatchEvent(paste);

      return paste.defaultPrevented;
    });

    expect(isPrevented).toBe(false);
    await expect(dropNotice(page)).toBeHidden();
    await expect(spreadsheetChips(page)).toHaveCount(0);
    await expect(page.locator('#mago-attachments-preview .mago-attachment-chip')).toHaveCount(0);
    expect(uploads.total()).toBe(0);
  });
});
