/*
 * Copyright © Mago Assistant
 */

import {expect, test, type Browser, type Page, type TestInfo} from '@playwright/test';
import ChatPanel from 'Pages/backend/ChatPanel';
import MagentoApi from 'Services/MagentoApi';
import {PROVIDER_ROUND_TRIP_TIMEOUT} from 'Config/timeouts';

const chatPanel = new ChatPanel();
const magentoApi = new MagentoApi();

const TOOL = 'magofixture_manifest';
const MODULE = 'MagoFixture_Manifest';
const IDENTIFIER = 'e2e-manifest-block';

const PERMISSION_SELECTS = 'select[name^="permissions["]';
const ACKNOWLEDGE = '#mago-skill-acknowledged';

/**
 * The skill's page under Skills & Permissions, through the keyed link of its grid row.
 */
async function openSkillPage(page: Page): Promise<void> {
  const items = await chatPanel.openSkillsGrid(page);
  const tool = items.find((item: any) => item.name === TOOL);

  expect(tool, 'the manifest tool is not in the registry').toBeDefined();

  await page.goto(tool.actions.edit.href, {waitUntil: 'load'});
  await expect(page.locator('#skill-permissions-form')).toBeVisible();
}

/**
 * Sets every admin user's permission for the skill and saves; '' is the default, which for a tool
 * from another module is off.
 */
async function savePermission(page: Page, permission: '' | 'write', acknowledge: boolean): Promise<void> {
  const selects = page.locator(PERMISSION_SELECTS);
  const count = await selects.count();

  expect(count, 'no admin user to give the skill to').toBeGreaterThan(0);
  for (let index = 0; index < count; index++) {
    await selects.nth(index).selectOption(permission);
  }
  if (acknowledge) {
    // Magento draws the box on the label and keeps the input itself out of sight
    await page.locator('label[for="mago-skill-acknowledged"]').click();
    await expect(page.locator(ACKNOWLEDGE)).toBeChecked();
  }

  // The save answers with a redirect back to this page. The suite's stores keep sessions in the
  // database, which Magento does not lock, so a concurrent admin request can make the session
  // drop the flash message: the tests read the outcome from the page's state, not the message.
  const saved = page.waitForResponse((response) => response.url().includes('/mago/skills/savePermissions/'));
  await page.locator('#skill-permissions-form button[type="submit"]').click();
  await saved;
  await page.waitForLoadState('load');
}

/**
 * Takes the skill away from every admin again, in a page of its own: a hook has no page fixture.
 */
async function switchOff(browser: Browser, testInfo: TestInfo): Promise<void> {
  const context = await browser.newContext({
    baseURL: testInfo.project.use.baseURL,
    storageState: testInfo.project.use.storageState,
    ignoreHTTPSErrors: testInfo.project.use.ignoreHTTPSErrors,
  });
  const page = await context.newPage();

  await openSkillPage(page);
  await savePermission(page, '', false);
  await context.close();
}

/**
 * The skills the panel offers this admin, as the page hands them to the chat.
 */
async function offeredSkills(page: Page): Promise<string[]> {
  await page.goto('/' + (process.env.ADMIN_PATH || 'admin') + '/admin/dashboard', {waitUntil: 'load'});

  return page.evaluate(() => ((window as any).MAGO_CONFIG.skills ?? []).map((skill: any) => skill.name));
}

/**
 * A tool that exists only as etc/mago_tools.xml in another module (MagoFixture_Manifest, installed
 * by the workflow from Test/End-2-end/fixtures). Nothing is mocked in the browser: the manifest is
 * read, the tool is off until an admin switches it on under Skills & Permissions, and only then is
 * it offered to the provider; the write waits for the admin and then runs through Magento's own
 * cmsBlock route. Only the provider is replayed by WireMock.
 *
 * The tests run in order: listed, off, refused without the notice confirmed, switched on, used.
 */
test.describe('Manifest tool', () => {
  test.describe.configure({mode: 'serial'});
  // Each step opens the grid, the skill page and the dashboard in turn; the default allows three loads
  test.describe.configure({timeout: 60000});

  test.beforeEach(async ({request}) => {
    await magentoApi.deleteCmsBlock(request, IDENTIFIER);
  });

  test.afterEach(async ({request}) => {
    await magentoApi.deleteCmsBlock(request, IDENTIFIER);
  });

  // Off before and after: a retry, or a second run against the same store, starts where the first did
  test.beforeAll(async ({browser}, testInfo) => {
    await switchOff(browser, testInfo);
  });

  test.afterAll(async ({browser}, testInfo) => {
    await switchOff(browser, testInfo);
  });

  test('it is listed on the skills grid under its module', async ({page}) => {
    const items = await chatPanel.openSkillsGrid(page);
    const tool = items.find((item: any) => item.name === TOOL);

    expect(tool, 'the manifest tool is not in the registry').toBeDefined();
    expect(tool.category).toBe(MODULE);
    expect(tool.origin, 'the grid says which module the skill comes from').toBe(MODULE);
    expect(items.find((item: any) => item.name === 'cms_data').origin, 'a skill of Mago itself says so').toBe('Mago');
    // An empty Users cell reads as "everyone the role allows", which is what it means for cms_data;
    // the manifest tool has been given to nobody, and says so
    expect(tool.assigned_users).toBe('Off');
    expect(items.find((item: any) => item.name === 'cms_data').assigned_users).toBe('');
    expect(tool.description).toContain('Find and create CMS blocks through a manifest');
  });

  test('it is off until an admin is given it, and says where it comes from', async ({page}) => {
    expect(await offeredSkills(page), 'an installed manifest must not put its tool in the chat').not.toContain(TOOL);

    await openSkillPage(page);

    const origin = page.locator('#mago-skill-origin');
    await expect(origin.locator('.message-warning')).toContainText(MODULE);
    await expect(origin.locator('.message-warning')).toContainText('not verified by Mago');
    await expect(origin.locator('.message-warning')).toContainText('sent to your AI provider');

    // What the admin agrees to, read from the manifest: the write, and the fields the provider reads
    const create = origin.locator('tbody tr').filter({hasText: 'Create a CMS block'});
    await expect(create).toContainText('Changes the store');
    await expect(create).toContainText('active, id, identifier, title');
    await expect(origin.locator('tbody tr').filter({hasText: 'Find CMS blocks'})).toContainText('Reads');

    // The fixture passes mago:tool:verify; a manifest that did not would be listed here and stay off
    await expect(page.locator('#mago-skill-faults')).toHaveCount(0);
    await expect(page.locator(ACKNOWLEDGE)).not.toBeChecked();
    for (const select of await page.locator(PERMISSION_SELECTS).all()) {
      await expect(select).toHaveValue('');
    }
  });

  test('giving it to a user without confirming the notice stores nothing', async ({page}) => {
    await openSkillPage(page);
    for (const select of await page.locator(PERMISSION_SELECTS).all()) {
      await select.selectOption('write');
    }
    await page.locator('#skill-permissions-form button[type="submit"]').click();

    // The box is a required field as soon as a user is given the skill: the browser stops the
    // save there, so nothing is posted and what was selected stays
    await expect(page.locator(ACKNOWLEDGE)).toHaveJSProperty('required', true);
    expect(await page.locator(ACKNOWLEDGE).evaluate((box: HTMLInputElement) => box.validity.valueMissing)).toBe(true);
    await expect(page.locator('.messages .message-success, .messages .message-error')).toHaveCount(0);
    for (const select of await page.locator(PERMISSION_SELECTS).all()) {
      await expect(select).toHaveValue('write');
    }

    // Nothing was stored: the skill page still starts off, and the chat is not offered the skill
    await openSkillPage(page);
    for (const select of await page.locator(PERMISSION_SELECTS).all()) {
      await expect(select).toHaveValue('');
    }
    expect(await offeredSkills(page)).not.toContain(TOOL);
  });

  test('confirming the notice switches it on', async ({page}) => {
    await openSkillPage(page);
    await savePermission(page, 'write', true);

    await expect(page.locator(PERMISSION_SELECTS).first()).toHaveValue('write');
    await expect(page.locator(ACKNOWLEDGE), 'the notice is confirmed once, not on every change').toHaveCount(0);
    await expect(page.locator('#mago-skill-origin'), 'where it comes from stays on the page').toContainText(MODULE);

    expect(await offeredSkills(page)).toContain(TOOL);

    const listed = (await chatPanel.openSkillsGrid(page)).find((item: any) => item.name === TOOL);
    expect(listed.assigned_users, 'the grid names who has it instead of Off').toContain('(write)');
    expect(listed.assigned_users).not.toContain('Off');
  });

  test('it writes through the module route only after the admin confirms', async ({page, request}) => {
    await chatPanel.openOnDashboard(page);
    await chatPanel.ask(page, 'Please run the E2E manifest check and create the CMS block for it.');

    // The skill carries the name of its module, so its tag reads as one Mago did not write
    await expect(chatPanel.toolTags(page)).toHaveText([new RegExp(TOOL)], {timeout: PROVIDER_ROUND_TRIP_TIMEOUT});
    await expect(chatPanel.confirmButton(page)).toBeVisible({timeout: PROVIDER_ROUND_TRIP_TIMEOUT});

    // Below what the model asked for, the card shows the call as it is sent: the route, and in the
    // body the manifest default for `active`, which the model never named.
    const sent = page.locator('.mago-params');
    await expect(sent.locator('.mago-param.is-heading')).toContainText('POST /V1/cmsBlock');
    await expect(sent).toContainText(IDENTIFIER);
    await expect(sent.locator('.mago-param-key').filter({hasText: /^active$/})).toHaveCount(1);
    // The card says whose write this is
    await expect(page.locator('.mago-callout').filter({hasText: 'not verified by Mago'})).toContainText(MODULE);

    expect(
      await magentoApi.findCmsBlock(request, IDENTIFIER),
      'the block must not exist before the admin confirms'
    ).toBeNull();

    await chatPanel.confirmButton(page).click();

    await expect(chatPanel.lastAssistantMessage(page)).toContainText(
      IDENTIFIER + ' was created',
      {timeout: PROVIDER_ROUND_TRIP_TIMEOUT}
    );

    const created = await magentoApi.findCmsBlock(request, IDENTIFIER);

    expect(created, 'the block was not created').not.toBeNull();
    expect(created.title).toBe('E2E Manifest Block');
    expect(created.content).toContain('Created through a manifest tool.');
    expect(created.active, 'the manifest default for active is false').toBe(false);
  });
});
