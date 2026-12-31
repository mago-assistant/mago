/*
 * Copyright © Mago Assistant
 */

import {type Locator, type Page} from '@playwright/test';
import AdminModals from 'Pages/backend/AdminModals';

const LISTING = 'mago_jobs_listing';

/**
 * Stores > Mago Assistant > Background Jobs: the jobs grid with its row of view chips above it
 */
export default class JobsGrid {
  private readonly adminModals = new AdminModals();

  /**
   * The grid needs the secret key of its menu link, so it is opened from the dashboard menu
   */
  async open(page: Page) {
    const adminPath = process.env.ADMIN_PATH || 'admin';

    this.adminModals.watch(page);
    await page.goto('/' + adminPath + '/admin/dashboard', {waitUntil: 'load'});
    const href = await page.locator('a[href*="/mago/jobs/index/"]').first().getAttribute('href');
    if (!href) {
      throw new Error('No keyed menu link to the Background Jobs grid; the admin user may lack the permission.');
    }

    const rendered = this.waitForRender(page);
    await page.goto(href, {waitUntil: 'load'});
    await rendered;
    await this.chips(page).first().waitFor();
  }

  waitForRender(page: Page) {
    return page.waitForResponse((response) => response.url().includes('mui/index/render') && response.url().includes(LISTING));
  }

  chips(page: Page): Locator {
    return page.locator('.mago-job-views [data-mago-job-view]');
  }

  chip(page: Page, label: string): Locator {
    return this.chips(page).filter({hasText: label});
  }

  allJobsChip(page: Page): Locator {
    return page.locator('.mago-job-views [data-mago-job-view=""]');
  }

  async chipCount(chip: Locator): Promise<number> {
    return Number(await chip.locator('.mago-job-view-count').textContent());
  }

  recordsFound(page: Page): Locator {
    return page.locator('.admin__data-grid-header .admin__control-support-text').first();
  }

  async recordCount(page: Page): Promise<number> {
    return Number(((await this.recordsFound(page).textContent()) ?? '').replace(/\D+/g, ''));
  }

  /**
   * Clicks a chip once the grid's filters are bound: until then the click does nothing
   */
  async select(page: Page, chip: Locator) {
    await page.waitForFunction(() => {
      const registry = (window as any).require?.('uiRegistry');

      return !!registry?.get('mago_jobs_listing.mago_jobs_listing.listing_top.listing_filters');
    }).catch(() => {});
    // The grid keeps its filter in the admin's saved view: a chip that is already on loads nothing
    if (await chip.getAttribute('aria-pressed') === 'true') {
      return;
    }
    const rendered = this.waitForRender(page);
    await chip.click();
    await rendered;
  }
}
