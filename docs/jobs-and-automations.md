# Background jobs

Mago can change many products at once in the background. This is off until a merchant switches it on
under **Stores > Configuration > Mago Assistant > General > Background Jobs**. It needs Magento cron.

## What a merchant gets

| Feature | In the chat | In the admin |
| --- | --- | --- |
| Bulk product updates | `product_bulk_update`: preview, then a card to approve | Stores > Mago Assistant > Background Jobs |
| Values from a spreadsheet | The "Attach a spreadsheet" button, or drop the file on the chat panel | The job and the Change Log |
| Texts written by AI per product | `product_bulk_update` with `generate_text`, optionally reviewed first | Approve or reject each text on the job page |
| What changed, by whom, before and after | | Stores > Mago Assistant > Change Log |
| Edit a proposed text before approving it | | Edit on the job page; checked against the job's rules |
| Store views with their own value | The preview lists them; `clear_store_values` also removes them | |

A spreadsheet stays in Magento: the AI sees its file name, column names and row count, the values of the
preview's sample products (at most 5) and the SKUs that are not in the catalog (at most 10), never the
whole file. Name files accordingly: a file name can say more than intended.

## Running it in production

**The queue consumer.** Jobs start through Magento's queue consumer `mago.jobs.run`. With Magento's
default setup, cron starts consumers when their queue has messages (`cron_consumers_runner`), so nothing
needs configuring. Two cases do:

- A consumer whitelist: when `cron_consumers_runner.consumers` in `app/etc/env.php` lists consumers, add
  `mago.jobs.run`. Without it, jobs still run, but only through cron, up to a minute later.
- Consumers under a process manager such as Supervisor: add `bin/magento queue:consumers:start mago.jobs.run`.

**Cron.** Magento cron must run. It is the fallback when the consumer does not run.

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

## How jobs start

Queueing, resuming or approving a job publishes a `mago.jobs.run` message. The `mago.jobs.run` consumer
picks it up within seconds and works through the waiting jobs. Shops that do not run that consumer (for
example because `cron_consumers_runner` has a whitelist without it) get their jobs done by the
`mago_run_jobs` cron task instead, within a minute. Both share one lock, so a job never runs twice at once.

## How unattended work stays safe

- **It runs as the admin who approved it.** Cron and the queue consumer have no admin session. `ActingAdmin`
  names the admin for the duration of the work, and the plugin `Plugin\Framework\AnswerForActingAdmin` on
  Magento's `Authorization` answers every permission check for that admin. Without an acting admin, which is
  every normal request, Magento's own check runs unchanged. Their permissions are checked again before every
  batch of a job. A deactivated admin, or a lost permission, pauses the job.
- **Approval is bound to what the admin saw.** `queue_update` needs the `plan_id` of `preview_update`.
  When the products or the change differ by the time the card is confirmed, nothing is queued.
- **Limits.** A job covers at most `mago/jobs/max_items_without_ai` products (default 1000), or
  `mago/jobs/max_items_per_job` (default 100) when the AI writes a text for each. Jobs that call the AI have a token budget
  (`mago/jobs/ai_token_budget`), a test batch of 10, and stop when more than 10% fail.
- **Interruptions are visible.** A job item is marked running before it is processed. An item that was
  still running when the next run starts becomes "Needs checking" and is never retried automatically.
- **Old values are kept.** Every outcome goes to the Change Log with the value before and after.

## Events

Other modules can act on jobs through Magento events, without changing Mago, for
example to post in a team chat or log to an ERP. Register an observer in your module's `etc/events.xml`.

| Event | When | Data |
| --- | --- | --- |
| `mago_job_created` | A job was stored | `job` |
| `mago_job_status_changed` | A job's status changed, e.g. to completed, failed or cancelled | `job` (as it is now), `previous_status` |
| `mago_job_awaits_approval` | A job stopped to wait for an admin to approve its changes | `job`, `proposals` (how many wait) |

`job` is an `Api\Job\Job` and `previous_status` an `Api\Job\JobStatus` (null when unknown). Observers run in the process that made the change (a web request, cron or the queue consumer), so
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
