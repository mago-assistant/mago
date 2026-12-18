# Background jobs and automations

Mago can change many products at once and do work on a schedule. Both are off until a merchant
switches them on under **Stores > Configuration > Mago Assistant > General**: **Background Jobs** and
**Automations**. Both need Magento cron.

## What a merchant gets

| Feature | In the chat | In the admin |
| --- | --- | --- |
| Bulk product updates | `product_bulk_update`: preview, then a card to approve | Stores > Mago Assistant > Background Jobs |
| Values from a spreadsheet | The "Attach a spreadsheet" button, or drop the file on the chat panel | The job and the Change Log |
| Texts written by AI per product | `product_bulk_update` with `generate_text`, optionally reviewed first | Approve or reject each text on the job page |
| Scheduled questions, product watches, category syncs, health checks | `automations` | Stores > Mago Assistant > Automations |
| What changed, by whom, before and after | | Stores > Mago Assistant > Change Log |
| Edit a proposed text before approving it | | Edit on the job page; checked against the job's rules |
| Undo a finished product update | | Undo These Changes on the job page: a new job proposes the old values |
| Store views with their own value | The preview lists them; `clear_store_values` also removes them | |
| One message a day instead of one per run | `digest: daily` on a product watch that reports | |

A spreadsheet stays in Magento: the AI sees its file name, column names and row count, the values of the
preview's sample products (at most 5) and the SKUs that are not in the catalog (at most 10), never the
whole file. Name files accordingly: a file name can say more than intended.

Answers to scheduled questions are kept out of the chat history (`Model\Automation\HideAutomationConversations`,
a conversation policy); they open from "Read the answer" in the automation's run history. Under each
answer, "Ask Mago about this" opens that run's conversation in the chat panel, so the admin asks on with
the report and its lookups as context; the owner's email has the same link (`follow_up` on the
automation page's address). Only the automation's owner gets it: the conversation is theirs, and the
chat loads no one else's.

## Running it in production

**The queue consumer.** Jobs start through Magento's queue consumer `mago.jobs.run`. With Magento's
default setup, cron starts consumers when their queue has messages (`cron_consumers_runner`), so nothing
needs configuring. Two cases do:

- A consumer whitelist: when `cron_consumers_runner.consumers` in `app/etc/env.php` lists consumers, add
  `mago.jobs.run`. Without it, jobs still run, but only through cron, up to a minute later.
- Consumers under a process manager such as Supervisor: add `bin/magento queue:consumers:start mago.jobs.run`.

**Cron.** Magento cron must run. It is the fallback for jobs and the only way automations start.

**After a deploy.** Running consumers keep the code they started with. After every deploy:

```bash
bin/magento setup:upgrade
bin/magento queue:consumers:restart
bin/magento cache:flush
```

Flush the cache after the restart: a consumer that still ran old code can write its old configuration
back into the cache, and admin pages then fail with errors such as "Cannot instantiate interface".

**Adobe Commerce.** Content staging is supported: the module reads the live version of products and
categories.

## Upkeep

The cron job `mago_job_housekeeping` runs every hour, at :15, and does three things in this order:

1. **Expires proposals.** Proposed changes nobody approved or rejected for `mago/jobs/proposal_expiry_days`
   (default 14) are rejected and not saved. A job is "touched" by any decision, status change or progress,
   so the clock starts again after each.
2. **Reminds.** When proposals waited `mago/jobs/remind_after_hours` (default 24), the job's owner gets one
   email and a notice in the admin inbox. A job that changes status and waits again gets a new reminder.
   Only while background jobs are switched on.
3. **Removes old records**, in chunks of 1000 per run: finished jobs after `mago/jobs/keep_jobs_days`
   (default 90; their Change Log entries stay), Change Log entries after `mago/jobs/keep_change_log_days`
   (default 365) and automation runs after `mago/automations/keep_runs_days` (default 90). A job's items are deleted
   before the job, 1000 at a time. A run that has an answer conversation stays as long as the conversation.

Any of these set to 0 switches that part off.

## How jobs start

Queueing, resuming or approving a job publishes a `mago.jobs.run` message. The `mago.jobs.run` consumer
picks it up within seconds and works through the waiting jobs. Shops that do not run that consumer (for
example because `cron_consumers_runner` has a whitelist without it) get their jobs done by the
`mago_run_jobs` cron task instead, within a minute. Both share one lock, so a job never runs twice at once.

A bulk update can also start later: `queue_update` takes `start_at` in the store's time (at least 5 minutes
and at most 30 days ahead). Such a job waits with status Scheduled and can be cancelled until then. The
`mago_run_jobs` cron task releases it when its moment comes and starts it through the queue like any other
job, so it still needs Magento cron to run.

## How unattended work stays safe

- **It runs as the admin who approved it.** Cron and the queue consumer have no admin session. `ActingAdmin`
  names the admin for the duration of the work, and the plugin `Plugin\Framework\AnswerForActingAdmin` on
  Magento's `Authorization` answers every permission check for that admin. Without an acting admin, which is
  every normal request, Magento's own check runs unchanged. Their permissions are checked again before every
  batch of a job and every run of an automation. A deactivated admin, or a lost permission, pauses the
  work.
- **Approval is bound to what the admin saw.** `queue_update` needs the `plan_id` of `preview_update`.
  When the products or the change differ by the time the card is confirmed, nothing is queued.
- **Limits.** A job covers at most `mago/jobs/max_items_without_ai` products (default 1000), or
  `mago/jobs/max_items_per_job` (default 100) when the AI writes a text for each. An unattended
  automation run that would change more than `mago/automations/max_changes_per_run` products (default
  50) changes nothing, pauses and tells the recipients. Jobs that call the AI have a token budget
  (`mago/jobs/ai_token_budget`) and stop when more than 10% fail. Before such a job is confirmed, a
  dry run has the AI write the texts of 5 products for real, without saving them; the preview and the
  card show them, and the job saves those same texts. `queue_update` refuses a text job whose dry run
  is missing or older than two hours.
- **Interruptions are visible.** A job item is marked running before it is processed. An item that was
  still running when the next run starts becomes "Needs checking" and is never retried automatically.
- **Old values are kept.** Every outcome goes to the Change Log with the value before and after.
- **Customer data in emails.** An automation's answer comes from a conversation and carries privacy
  tokens. An admin whose role holds `Magento_Customer::manage` gets the real values; any other
  recipient reads `[hidden]`. The admin inbox only gets a summary without customer data.

## Events

Other modules can act on jobs and automations through Magento events, without changing Mago, for
example to post in a team chat or log to an ERP. Register an observer in your module's `etc/events.xml`.

| Event | When | Data |
| --- | --- | --- |
| `mago_job_created` | A job was stored | `job` |
| `mago_job_status_changed` | A job's status changed, e.g. to completed, failed or cancelled | `job` (as it is now), `previous_status` |
| `mago_job_awaits_approval` | A job stopped to wait for an admin to approve its changes | `job`, `proposals` (how many wait) |
| `mago_automation_run_finished` | An automation finished a run, also one that paused it | `automation`, `result`, `notified` |

`job` is an `Api\Job\Job`, `previous_status` an `Api\Job\JobStatus` (null when unknown), `automation` an
`Api\Automation\Automation`, `result` an `Api\Automation\RunResult` and `notified` says who heard about the
run. Observers run in the process that made the change (a web request, cron or the queue consumer), so
keep them quick and send slow work to a queue of your own.

## Adding a job type

Implement `Api\Job\JobHandlerInterface` and register it under its type:

```xml
<type name="MagoAssistant\Mago\Service\Job\JobHandlerPool">
    <arguments>
        <argument name="handlers" xsi:type="array">
            <item name="vendor_price_import" xsi:type="object">Vendor\Module\Model\PriceImportHandler</item>
        </argument>
    </arguments>
</type>
```

Queue a job with `Service\Job\JobScheduler::queue(new Api\Job\NewJob(...))`. `processItem()` runs as the
job's admin. Read the current value before writing and return it in the `ItemOutcome`, so the Change
Log keeps it. Return `ItemOutcome::proposed()` to have the admin approve an item before it is written;
the item comes back to your handler with the proposal in its payload once approved.

## Adding a kind of automation

Implement `Api\Automation\AutomationHandlerInterface` (and `PreviewableAutomationInterface` when you can
say what the first run would do), and register it:

```xml
<type name="MagoAssistant\Mago\Service\Automation\AutomationHandlerPool">
    <arguments>
        <argument name="handlers" xsi:type="array">
            <item name="vendor_feed_check" xsi:type="object">Vendor\Module\Model\FeedCheckHandler</item>
        </argument>
    </arguments>
</type>
```

`run()` returns a `RunResult`. A result without a message notifies nobody, so a check that found nothing
stays quiet. Keep what the run saw in `state`; the next run gets it back on the `Automation`. Return
`shouldPause: true` when the run needs an admin before it may go on. To let admins create it in the
chat, add an `AutomationKindInterface` and a `CreateAutomationAction` virtual type for it, as `etc/di.xml`
does for the built-in kinds.
