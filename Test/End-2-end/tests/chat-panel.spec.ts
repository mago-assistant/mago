/*
 * Copyright © Mago Assistant
 */

import {expect, test} from '@playwright/test';
import ChatPanel from 'Pages/backend/ChatPanel';
import ChatMock from 'Actions/backend/ChatMock';
import {lookupProduct, streamFailure} from 'Fixtures/scenarios';

const chatPanel = new ChatPanel();
const chatMock = new ChatMock();

test('Greets the admin user with the welcome screen when the panel is opened', async ({page}) => {
  await chatMock.install(page, lookupProduct);

  await chatPanel.openOnDashboard(page);

  await expect(chatPanel.panel(page)).toHaveClass(/is-empty/);
  await expect(chatPanel.welcome(page)).toBeVisible();
  await expect(chatPanel.welcome(page)).toContainText('what needs doing?');
  await expect(chatPanel.assistantMessages(page)).toHaveCount(0);
});

test('Replaces the welcome screen with the conversation once a question is asked', async ({page}) => {
  await chatMock.install(page, lookupProduct);

  await chatPanel.openOnDashboard(page);
  await chatPanel.ask(page, 'Which products contain candle?');

  await expect(chatPanel.panel(page)).not.toHaveClass(/is-empty/);
  await expect(chatPanel.welcome(page)).toBeHidden();
  await expect(chatPanel.userMessages(page)).toHaveCount(1);
});

test('Keeps the conversation when the panel is closed and reopened', async ({page}) => {
  await chatMock.install(page, lookupProduct);

  await chatPanel.openOnDashboard(page);
  await chatPanel.ask(page, 'Which products contain candle?');
  await expect(chatPanel.assistantMessages(page)).toHaveCount(1);

  await chatPanel.close(page);
  await chatPanel.open(page);

  await expect(chatPanel.panel(page)).toHaveClass(/is-open/);
  await expect(chatPanel.assistantMessages(page)).toHaveCount(1);
});

test('Starts a fresh conversation in a second tab instead of sharing the first tab\'s', async ({page, context}) => {
  await chatMock.install(page, lookupProduct);
  await chatPanel.openOnDashboard(page);
  await chatPanel.ask(page, 'Which products contain candle?');
  await expect(chatPanel.assistantMessages(page)).toHaveCount(1);

  const secondTab = await context.newPage();
  await chatMock.install(secondTab, lookupProduct);
  await chatPanel.openOnDashboard(secondTab);

  const streamRequest = secondTab.waitForRequest(/\/mago\/chat\/stream/);
  await chatPanel.ask(secondTab, 'Which products contain candle?');
  const body = JSON.parse((await streamRequest).postData() ?? '{}');

  expect(body.conversation_id).toBeNull();
  await expect(chatPanel.userMessages(secondTab)).toHaveCount(1);
  await secondTab.close();
});

test('Filters skills in the slash menu and fills the input on selection', async ({page}) => {
  await chatMock.install(page, lookupProduct);

  await chatPanel.openOnDashboard(page);
  await chatPanel.input(page).pressSequentially('/');

  await expect(chatPanel.slashMenu(page)).toHaveClass(/is-visible/);
  const skillCount = await chatPanel.slashItems(page).count();

  await chatPanel.input(page).pressSequentially('coupon');

  await expect(chatPanel.slashItems(page).first()).toContainText('/coupon_manager');
  expect(await chatPanel.slashItems(page).count()).toBeLessThan(skillCount);

  await chatPanel.input(page).press('Enter');

  await expect(chatPanel.input(page)).toHaveValue('Use the coupon_manager skill to ');
  await expect(chatPanel.slashMenu(page)).not.toHaveClass(/is-visible/);
  await expect(chatPanel.userMessages(page)).toHaveCount(0);
});

test('Opens the slash menu from the skills hint on the welcome screen', async ({page}) => {
  await chatMock.install(page, lookupProduct);
  await chatPanel.openOnDashboard(page);

  await chatPanel.skillsHint(page).click();

  await expect(chatPanel.slashMenu(page)).toHaveClass(/is-visible/);
  await expect(chatPanel.slashItems(page).first()).toBeVisible();
  await expect(chatPanel.input(page)).toHaveValue('/');
  await expect(chatPanel.input(page)).toBeFocused();

  await chatPanel.input(page).pressSequentially('coupon');
  await chatPanel.input(page).press('Enter');

  await expect(chatPanel.input(page)).toHaveValue('Use the coupon_manager skill to ');
});

test('Opens the menu on the command already typed when the skills hint is clicked', async ({page}) => {
  await chatMock.install(page, lookupProduct);
  await chatPanel.openOnDashboard(page);
  await chatPanel.input(page).fill('/coupon');
  await chatPanel.input(page).press('Escape');

  await chatPanel.skillsHint(page).click();

  await expect(chatPanel.input(page)).toHaveValue('/coupon');
  await expect(chatPanel.slashItems(page).first()).toContainText('/coupon_manager');
});

test('Puts the skill picked from the skills hint at the end of a typed question', async ({page}) => {
  await chatMock.install(page, lookupProduct);
  await chatPanel.openOnDashboard(page);
  await chatPanel.input(page).fill('Make sure to use');

  await chatPanel.skillsHint(page).click();

  await expect(chatPanel.input(page)).toHaveValue('Make sure to use /');
  await expect(chatPanel.slashItems(page).filter({hasText: /\/cache \w/})).toHaveCount(0);

  await chatPanel.slashItems(page).filter({hasText: '/coupon_manager'}).click();

  await expect(chatPanel.input(page)).toHaveValue('Make sure to use the coupon_manager skill ');
  await expect(chatPanel.slashMenu(page)).not.toHaveClass(/is-visible/);
  await expect(chatPanel.userMessages(page)).toHaveCount(0);
});

test('Inserts the first skill on Enter when the skills hint opened the menu over a typed question', async ({page}) => {
  await chatMock.install(page, lookupProduct);
  await chatPanel.openOnDashboard(page);
  await chatPanel.input(page).fill('Make sure to use');
  await chatPanel.skillsHint(page).click();

  await chatPanel.input(page).pressSequentially('coupon');
  await chatPanel.input(page).press('Enter');

  await expect(chatPanel.input(page)).toHaveValue('Make sure to use the coupon_manager skill ');
  await expect(chatPanel.userMessages(page)).toHaveCount(0);
});

test('Offers skills for a slash typed in the middle of a sentence', async ({page}) => {
  await chatMock.install(page, lookupProduct);
  await chatPanel.openOnDashboard(page);

  await chatPanel.input(page).pressSequentially('Make sure to use /');

  await expect(chatPanel.slashMenu(page)).toHaveClass(/is-visible/);
  await expect(chatPanel.slashItems(page).filter({hasText: /\/cache \w/})).toHaveCount(0);

  await chatPanel.input(page).pressSequentially('coupon');
  await chatPanel.input(page).press('Tab');

  await expect(chatPanel.input(page)).toHaveValue('Make sure to use the coupon_manager skill ');
  await expect(chatPanel.userMessages(page)).toHaveCount(0);
});

test('Inserts the mid-sentence skill the admin moved to with the arrow keys', async ({page}) => {
  await chatMock.install(page, lookupProduct);
  await chatPanel.openOnDashboard(page);
  await chatPanel.input(page).pressSequentially('Make sure to use /coupon');

  await chatPanel.input(page).press('ArrowDown');
  await chatPanel.input(page).press('Enter');

  await expect(chatPanel.input(page)).toHaveValue('Make sure to use the coupon_manager skill ');
  await expect(chatPanel.userMessages(page)).toHaveCount(0);
});

test('Replaces the whole slash word when a letter inside it was corrected', async ({page}) => {
  await chatMock.install(page, lookupProduct);
  await chatPanel.openOnDashboard(page);
  await chatPanel.input(page).pressSequentially('Make sure to use /cupon');

  for (const _letter of 'upon') {
    await chatPanel.input(page).press('ArrowLeft');
  }
  await chatPanel.input(page).pressSequentially('o');
  await expect(chatPanel.input(page)).toHaveValue('Make sure to use /coupon');
  await chatPanel.input(page).press('Tab');

  await expect(chatPanel.input(page)).toHaveValue('Make sure to use the coupon_manager skill ');
});

test('Replaces only the typed slash word when the caret moved before the pick', async ({page}) => {
  await chatMock.install(page, lookupProduct);
  await chatPanel.openOnDashboard(page);
  await chatPanel.input(page).pressSequentially('Make sure to use /coupon');

  await chatPanel.input(page).press('Home');
  await chatPanel.input(page).press('Tab');

  await expect(chatPanel.input(page)).toHaveValue('Make sure to use the coupon_manager skill ');
});

test('Keeps the menu closed for a path that only a skill description mentions', async ({page}) => {
  await chatMock.install(page, lookupProduct);
  await chatPanel.openOnDashboard(page);

  await chatPanel.input(page).pressSequentially('Why are there 404s on /checkout');

  await expect(chatPanel.slashMenu(page)).not.toHaveClass(/is-visible/);
});

test('Sends a question ending in a path that matches a skill name when Enter is pressed', async ({page}) => {
  await chatMock.install(page, lookupProduct);
  await chatPanel.openOnDashboard(page);
  await chatPanel.input(page).pressSequentially('Why does the storefront 404 on /customer');
  await expect(chatPanel.slashMenu(page)).toHaveClass(/is-visible/);

  await chatPanel.input(page).press('Enter');

  await expect(chatPanel.userMessages(page)).toHaveCount(1);
  await expect(chatPanel.userMessages(page)).toContainText('Why does the storefront 404 on /customer');
  await expect(chatPanel.input(page)).toHaveValue('');
});

test('Sends a question ending in a bare slash when Enter is pressed', async ({page}) => {
  await chatMock.install(page, lookupProduct);
  await chatPanel.openOnDashboard(page);
  await chatPanel.input(page).pressSequentially('Split it 1 /');

  await chatPanel.input(page).press('Enter');

  await expect(chatPanel.userMessages(page)).toHaveCount(1);
  await expect(chatPanel.input(page)).toHaveValue('');
});

test('Lists commands for a slash after leading spaces', async ({page}) => {
  await chatMock.install(page, lookupProduct);
  await chatPanel.openOnDashboard(page);

  await chatPanel.input(page).pressSequentially('  /cache');

  await expect(chatPanel.slashItems(page).filter({hasText: /\/cache \w/}).first()).toBeVisible();
});

test('Leaves a slash inside a word alone', async ({page}) => {
  await chatMock.install(page, lookupProduct);
  await chatPanel.openOnDashboard(page);

  await chatPanel.input(page).pressSequentially('Show new and/or');

  await expect(chatPanel.slashMenu(page)).not.toHaveClass(/is-visible/);
});

test('Fills the start-of-message skill prompt again after a mid-sentence menu closed', async ({page}) => {
  await chatMock.install(page, lookupProduct);
  await chatPanel.openOnDashboard(page);
  await chatPanel.input(page).fill('Which products sold best');
  await chatPanel.skillsHint(page).click();
  await chatPanel.input(page).press('Escape');
  await chatPanel.input(page).fill('');

  await chatPanel.input(page).pressSequentially('/coupon');
  await chatPanel.input(page).press('Enter');

  await expect(chatPanel.input(page)).toHaveValue('Use the coupon_manager skill to ');
});

test('Surfaces a streamed error instead of failing silently', async ({page}) => {
  await chatMock.install(page, streamFailure);

  await chatPanel.openOnDashboard(page);
  await chatPanel.ask(page, 'Give me the revenue for last month');

  await expect(chatPanel.lastAssistantMessage(page)).toContainText('rate limit exceeded');
  await expect(chatPanel.sendButton(page)).toBeEnabled();
});

test('Places the toggle in the admin header next to search and notifications, not floating over the page', async ({page}) => {
  await chatMock.install(page, lookupProduct);

  await chatPanel.openOnDashboard(page);

  await expect(page.locator('.mago-toggle-tab')).toHaveCount(0);
  await expect(page.locator('.page-header #mago-toggle')).toHaveCount(1);

  // Magento and Mage-OS order the header actions differently, so only assert
  // that the toggle sits in the same row as search and notifications. Search
  // reserves a box wider than its visible icon (the icon itself is right-aligned
  // inside it), so comparing left edges avoids being tripped up by that overlap.
  const searchBox = await page.locator('.search-global').boundingBox();
  const toggleBox = await page.locator('#mago-toggle').boundingBox();
  const notificationsBox = await page.locator('.notifications-wrapper').boundingBox();
  const toggleCenterY = toggleBox.y + toggleBox.height / 2;

  expect(toggleBox.x).toBeGreaterThan(searchBox.x);
  expect(toggleCenterY).toBeGreaterThan(notificationsBox.y);
  expect(toggleCenterY).toBeLessThan(notificationsBox.y + notificationsBox.height);
});

test('Makes it obvious the header icon closes Mago once the panel is open', async ({page}) => {
  await chatMock.install(page, lookupProduct);

  await chatPanel.openOnDashboard(page);

  const toggle = page.locator('#mago-toggle');
  await expect(toggle).toHaveAttribute('aria-expanded', 'true');
  await expect(toggle).toHaveAttribute('title', /Close/);

  await toggle.click();

  await expect(chatPanel.panel(page)).not.toHaveClass(/is-open/);
  await expect(toggle).toHaveAttribute('aria-expanded', 'false');
  await expect(toggle).toHaveAttribute('title', /Open/);
});

test('Colors the header icon with the configured accent color so it stands out', async ({page}) => {
  await chatMock.install(page, lookupProduct);

  await page.goto('/' + (process.env.ADMIN_PATH || 'admin') + '/admin/dashboard', {waitUntil: 'load'});

  const toggle = page.locator('#mago-toggle');
  const accent = await page.evaluate(
    () => getComputedStyle(document.documentElement).getPropertyValue('--mago-accent').trim()
  );
  const iconColor = await toggle.evaluate((el) => getComputedStyle(el).color);
  const accentRgb = await page.evaluate((hex) => {
    const probe = document.createElement('div');
    probe.style.color = hex;
    document.body.appendChild(probe);
    const rgb = getComputedStyle(probe).color;
    probe.remove();
    return rgb;
  }, accent);

  expect(iconColor).toBe(accentRgb);
});

test('Does not push search, notifications or the user menu away from their original position', async ({page}) => {
  await chatMock.install(page, lookupProduct);

  await page.goto('/' + (process.env.ADMIN_PATH || 'admin') + '/admin/dashboard', {waitUntil: 'load'});

  // Before Mago's icon existed, these three were floated right and sat flush
  // against the actions column's own right edge. Adding a fourth icon must
  // claim the column's spare width, not re-anchor the whole group to the left
  // and leave a gap where the user menu used to end.
  const actionsBox = await page.locator('.page-header-actions').boundingBox();
  const userBox = await page.locator('.admin-user').boundingBox();

  expect(Math.abs((userBox.x + userBox.width) - (actionsBox.x + actionsBox.width))).toBeLessThan(2);
});

test('Lines the header icon up with the icons it sits between', async ({page}) => {
  await chatMock.install(page, lookupProduct);

  await page.goto('/' + (process.env.ADMIN_PATH || 'admin') + '/admin/dashboard', {waitUntil: 'load'});

  // Admin themes size their header icons differently, so the toggle takes its
  // box from the theme rather than from fixed pixels: same height and same
  // center line as the icons on either side of it, whatever the theme picks.
  const toggleBox = await page.locator('#mago-toggle').boundingBox();
  const notificationsBox = await page.locator('.notifications-action').boundingBox();
  const userBox = await page.locator('.admin-user .admin__action-dropdown').boundingBox();

  const centerY = (box: {y: number, height: number}): number => box.y + box.height / 2;

  expect(Math.abs(toggleBox.height - notificationsBox.height)).toBeLessThan(2);
  expect(Math.abs(centerY(toggleBox) - centerY(notificationsBox))).toBeLessThan(2);
  expect(Math.abs(centerY(toggleBox) - centerY(userBox))).toBeLessThan(2);
});
