/*
 * Copyright © Mago Assistant
 */

import {type Locator, type Page} from '@playwright/test';
import AdminModals from 'Pages/backend/AdminModals';

/**
 * The page of one background job (mago/jobs/view). It is a public action, opened from emails and
 * the inbox, so it needs no secret key in its address.
 */
export default class JobPage {
  private readonly adminModals = new AdminModals();

  url(jobId: number, itemStatus?: string): string {
    const adminPath = process.env.ADMIN_PATH || 'admin';

    return '/' + adminPath + '/mago/jobs/view/id/' + jobId + '/' + (itemStatus ? 'item_status/' + itemStatus + '/' : '');
  }

  async open(page: Page, jobId: number, itemStatus?: string) {
    this.adminModals.watch(page);
    await page.goto(this.url(jobId, itemStatus), {waitUntil: 'load'});
    await this.view(page).waitFor();
  }

  view(page: Page): Locator {
    return page.locator('.mago-job-view');
  }

  statusLine(page: Page): Locator {
    return this.view(page).locator('> .message').first();
  }

  rows(page: Page): Locator {
    return page.locator('table.mago-job-items tbody tr');
  }

  row(page: Page, sku: string): Locator {
    return this.rows(page).filter({has: page.locator('.mago-job-item-sku', {hasText: sku})});
  }

  emptyRow(page: Page): Locator {
    return page.locator('table.mago-job-items tr.data-grid-tr-no-data');
  }

  itemStatus(row: Locator): Locator {
    return row.locator('.mago-job-item-status');
  }

  itemFilters(page: Page): Locator {
    return page.locator('nav.mago-job-item-filters a');
  }

  itemFilter(page: Page, label: string): Locator {
    return this.itemFilters(page).filter({hasText: new RegExp('^\\s*' + label + '\\s')});
  }

  headerButton(page: Page, label: string | RegExp): Locator {
    return page.locator('.page-actions-buttons button').filter({hasText: label});
  }

  modal(page: Page): Locator {
    return page.locator('.modal-popup.confirm._show');
  }

  toast(page: Page): Locator {
    return page.locator('.mago-toast');
  }
}
