/*
 * Copyright © Mago Assistant
 */

import {expect, test} from '@playwright/test';
import JobPage from 'Pages/backend/JobPage';
import JobSeeder, {type SeededItem} from 'Services/JobSeeder';

const jobPage = new JobPage();
const seeder = new JobSeeder('jobs-page');

const REVIEW_MESSAGE = '2 changes are ready for your review. Approve or reject them one by one below, or click Approve All.';

const proposal = (label: string, before: string, proposed: string): SeededItem => ({
  label,
  status: 'proposed',
  old: before,
  new: proposed,
});

const reviewJob = (title: string, pending: number = 0) => seeder.create({
  title,
  status: 'paused',
  status_message: REVIEW_MESSAGE,
  items: [
    proposal('E2E-BAG-1', 'An old text for the first bag.', 'A proposed text for the first bag.'),
    proposal('E2E-BAG-2', 'An old text for the second bag.', 'A proposed text for the second bag.'),
    ...Array.from({length: pending}, (_, index): SeededItem => ({label: 'E2E-BAG-' + (index + 3), status: 'pending'})),
  ],
});

/**
 * A job that writes texts for review stops with its proposals on its page: every product shows what
 * it had and what Mago proposes, and the admin approves or rejects them one by one. The products of
 * these seeded jobs do not exist, so approving writes nothing to the catalog.
 */
test.describe('Job page of a job waiting for review', () => {
  test.afterAll(() => seeder.deleteAll());

  test('Lists every proposal with its value before and the proposed value', async ({page}) => {
    const jobId = reviewJob('lists proposals');

    await jobPage.open(page, jobId);

    const row = jobPage.row(page, 'E2E-BAG-1');
    await expect(jobPage.rows(page)).toHaveCount(2);
    await expect(jobPage.itemStatus(row)).toHaveText('Waiting for approval');
    await expect(row.locator('.mago-job-change dd').nth(0)).toContainText('Before:');
    await expect(row.locator('.mago-job-change dd').nth(0)).toContainText('An old text for the first bag.');
    await expect(row.locator('.mago-job-change-new')).toContainText('Proposed:');
    await expect(row.locator('.mago-job-change-new')).toContainText('A proposed text for the first bag.');
    await expect(row.getByRole('button', {name: 'Approve', exact: true})).toBeVisible();
    await expect(row.getByRole('button', {name: 'Reject', exact: true})).toBeVisible();
  });

  test('Shows why the job is paused above the products', async ({page}) => {
    const jobId = reviewJob('pause line');

    await jobPage.open(page, jobId);

    await expect(jobPage.statusLine(page)).toHaveText(REVIEW_MESSAGE);
    await expect(jobPage.headerButton(page, 'Approve All (2)')).toBeVisible();
  });

  test('Approving one proposal leaves the other one waiting', async ({page}) => {
    const jobId = reviewJob('approve one');
    await jobPage.open(page, jobId);

    await jobPage.row(page, 'E2E-BAG-1').getByRole('button', {name: 'Approve', exact: true}).click();

    await expect(jobPage.toast(page)).toContainText('The change is approved and saved in a moment.');
    await expect(jobPage.row(page, 'E2E-BAG-1').getByRole('button', {name: 'Approve', exact: true})).toHaveCount(0);
    await expect(jobPage.itemStatus(jobPage.row(page, 'E2E-BAG-1'))).not.toHaveText('Waiting for approval');
    await expect(jobPage.itemStatus(jobPage.row(page, 'E2E-BAG-2'))).toHaveText('Waiting for approval');
  });

  test('Rejecting one proposal marks it rejected and offers to undo that', async ({page}) => {
    const jobId = reviewJob('reject one');
    await jobPage.open(page, jobId);

    await jobPage.row(page, 'E2E-BAG-2').getByRole('button', {name: 'Reject', exact: true}).click();

    await expect(jobPage.toast(page)).toContainText('The change is rejected and will not be saved.');
    await expect(jobPage.itemStatus(jobPage.row(page, 'E2E-BAG-2'))).toHaveText('Rejected');
    await expect(jobPage.itemStatus(jobPage.row(page, 'E2E-BAG-1'))).toHaveText('Waiting for approval');
    await expect(jobPage.headerButton(page, 'Approve All (1)')).toBeVisible();
  });

  test('Offers to resume the products not done yet, and says the proposals stay', async ({page}) => {
    const jobId = reviewJob('resume the other', 3);
    await jobPage.open(page, jobId);

    await jobPage.headerButton(page, 'Resume the Other 3').click();

    await expect(jobPage.modal(page)).toContainText('Continue with the products not done yet?');
    await expect(jobPage.modal(page)).toContainText(
      'The job goes on with the 3 products it has not done yet. The 2 changes that wait for your approval stay here until you approve or reject them.'
    );
    await jobPage.modal(page).getByRole('button', {name: 'Not yet'}).click();
    await expect(jobPage.modal(page)).toHaveCount(0);
    await expect(jobPage.headerButton(page, 'Resume the Other 3')).toBeVisible();
  });
});
