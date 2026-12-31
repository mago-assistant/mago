/*
 * Copyright © Mago Assistant
 */

import {expect, test} from '@playwright/test';
import JobPage from 'Pages/backend/JobPage';
import JobsGrid from 'Pages/backend/JobsGrid';
import JobSeeder from 'Services/JobSeeder';

const jobPage = new JobPage();
const jobsGrid = new JobsGrid();
const seeder = new JobSeeder('jobs-filters');

const WAITING_FOR_APPROVAL = 'Waiting for approval';

/**
 * Jobs and their products can be filtered on status: chips with counts above the jobs grid, and
 * links with counts above a job's products. The seeded jobs point at products that do not exist.
 */
test.describe('Job filters', () => {
  test.describe.configure({mode: 'serial'});

  test.beforeAll(() => {
    seeder.create({
      title: 'waiting',
      status: 'paused',
      status_message: '1 change is ready for your review. Check it below, then Approve or Reject it.',
      items: [{label: 'E2E-FILTER-1', status: 'proposed', old: 'Old text.', new: 'New text.'}],
    });
    seeder.create({
      title: 'done',
      status: 'completed',
      items: [{label: 'E2E-FILTER-DONE', status: 'applied'}],
    });
  });

  test.afterAll(() => seeder.deleteAll());

  /* Other specs seed and approve jobs at the same time, so the grid's total keeps moving: the test
     checks this spec's own jobs, the waiting one in the list and the finished one out of it. */
  test('Filters the jobs grid on a chip', async ({page}) => {
    await jobsGrid.open(page);
    const chip = jobsGrid.chip(page, WAITING_FOR_APPROVAL);
    expect(await jobsGrid.chipCount(chip)).toBeGreaterThan(0);

    try {
      await jobsGrid.select(page, chip);

      await expect(chip).toHaveAttribute('aria-pressed', 'true');
      await expect(jobsGrid.allJobsChip(page)).toHaveAttribute('aria-pressed', 'false');
      await expect(page.locator('.data-grid tbody')).toContainText(seeder.prefix + 'waiting');
      await expect(page.locator('.data-grid tbody')).not.toContainText(seeder.prefix + 'done');
    } finally {
      if (!page.isClosed()) {
        await jobsGrid.select(page, jobsGrid.allJobsChip(page));
      }
    }
  });

  test('All jobs takes the chip filter off again', async ({page}) => {
    await jobsGrid.open(page);
    await jobsGrid.select(page, jobsGrid.chip(page, WAITING_FOR_APPROVAL));
    const filtered = await jobsGrid.recordCount(page);

    await jobsGrid.select(page, jobsGrid.allJobsChip(page));

    await expect(jobsGrid.allJobsChip(page)).toHaveAttribute('aria-pressed', 'true');
    await expect(jobsGrid.chip(page, WAITING_FOR_APPROVAL)).toHaveAttribute('aria-pressed', 'false');
    expect(await jobsGrid.recordCount(page)).toBeGreaterThan(filtered);
  });

  test('Filters the products of a job on their status', async ({page}) => {
    const jobId = seeder.create({
      title: 'finished with a failure',
      status: 'completed',
      status_message: '1 product could not be changed.',
      items: [
        {label: 'E2E-FILTER-SAVED-1', status: 'applied'},
        {label: 'E2E-FILTER-SAVED-2', status: 'applied'},
        {label: 'E2E-FILTER-FAILED', status: 'failed', message: 'E2E: this product does not exist.'},
      ],
    });
    await jobPage.open(page, jobId);
    await expect(jobPage.itemFilter(page, 'All')).toContainText('3');
    await expect(jobPage.itemFilter(page, 'Failed')).toContainText('1');

    await jobPage.itemFilter(page, 'Failed').click();
    await jobPage.view(page).waitFor();

    await expect(jobPage.itemFilter(page, 'Failed')).toHaveAttribute('aria-current', 'true');
    await expect(jobPage.rows(page)).toHaveCount(1);
    await expect(jobPage.row(page, 'E2E-FILTER-FAILED')).toBeVisible();
  });

  test('Says there are no products with a status the job no longer has', async ({page}) => {
    const jobId = seeder.create({
      title: 'nothing waiting any more',
      status: 'completed',
      items: [
        {label: 'E2E-FILTER-DONE-1', status: 'applied'},
        {label: 'E2E-FILTER-DONE-2', status: 'rejected'},
      ],
    });

    await jobPage.open(page, jobId, 'proposed');

    await expect(jobPage.emptyRow(page)).toHaveText('No products with this status any more.');
    await expect(jobPage.itemFilter(page, WAITING_FOR_APPROVAL)).toHaveAttribute('aria-current', 'true');
  });
});
