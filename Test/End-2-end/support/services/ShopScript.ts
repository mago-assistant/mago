/*
 * Copyright © Mago Assistant
 */

import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';

/**
 * Runs a PHP script from support/seed against the shop and returns what it printed. Locally,
 * Playwright runs inside the shop's container, so php runs the script there directly. In CI the
 * shop is a container of its own, named in MAGO_SHOP_CONTAINER: the script is piped into php in
 * that container, with MAGENTO_ROOT set to the shop's root from MAGO_SHOP_ROOT.
 */
export function runShopScript(script: string, args: string[]): string {
  const container = process.env.MAGO_SHOP_CONTAINER ?? '';
  if (container === '') {
    return execFileSync('php', [script, ...args], {encoding: 'utf8'});
  }

  return execFileSync(
    'docker',
    ['exec', '-i', '-e', 'MAGENTO_ROOT=' + (process.env.MAGO_SHOP_ROOT ?? ''), container, 'php', '--', ...args],
    {encoding: 'utf8', input: readFileSync(script)},
  );
}
