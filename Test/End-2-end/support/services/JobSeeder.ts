/*
 * Copyright © Mago Assistant
 */

import {execFileSync} from 'node:child_process';
import path from 'node:path';

const SEED_SCRIPT = path.resolve(__dirname, '../seed/jobs.php');

export type SeededItem = {
  label: string;
  status: 'pending' | 'proposed' | 'applied' | 'failed' | 'rejected';
  old?: string;
  new?: string;
  message?: string;
};

export type SeededJob = {
  title: string;
  status: 'paused' | 'queued' | 'running' | 'completed' | 'failed' | 'cancelled' | 'scheduled';
  status_message?: string;
  items: SeededItem[];
};

/**
 * Jobs written straight into the database by support/seed/jobs.php, which runs next to Playwright
 * inside the Magento container. Their products do not exist, so approving one of their changes
 * writes nothing to the catalog. Every title starts with "E2E " and a run id, so a spec removes
 * exactly its own jobs in afterAll and never touches anyone else's.
 */
export default class JobSeeder {
  readonly prefix: string;

  constructor(spec: string) {
    this.prefix = 'E2E ' + spec + ' ' + Date.now().toString(36) + ' ';
  }

  create(job: Omit<SeededJob, 'title'> & {title: string}): number {
    const output = this.run('create', JSON.stringify({...job, title: this.prefix + job.title}));

    return (JSON.parse(output) as {id: number}).id;
  }

  deleteAll() {
    this.run('delete', this.prefix);
  }

  private run(command: string, argument: string): string {
    return execFileSync('php', [SEED_SCRIPT, command, argument], {encoding: 'utf8'});
  }
}
