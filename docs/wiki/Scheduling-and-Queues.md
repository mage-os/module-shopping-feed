# Scheduling and queues

Schedules decide when work enters the queue. A separate worker consumes queued work and generates feed files.

> Documentation baseline: 1.3.0. Earlier acceptance is identified by version. Last reviewed: 2026-12-22.

## Enable module cron processing

Go to **Stores > Configuration > Mage-OS > Mage-OS Shopping Feed > General Info** and set **Cron Enabled** to **Yes** when Magento cron should manage the module.

The module defines its own `mageos_shopping_feed` cron group:

| Job | Built-in schedule | Purpose |
| --- | --- | --- |
| `mageos_shopping_feed_schedule` | Minute 10 of every hour | Adds feeds due in the current store-timezone hour to the queue |
| `mageos_shopping_feed_process` | Every minute | Processes one queue item |

Magento's normal cron runner must be installed and healthy. Saving a feed schedule does not replace the platform cron requirement.

## Configure a feed schedule

Open a feed and select **Run Schedule** in 1.1, or **Schedule** in the [UI Component editor](Admin-UI-Component-Forms), then add one or more rows:

* **Start At** selects the daily hour.
* **Batch Mode** splits one complete generation across multiple worker runs.
* **Batch Limit** sets the maximum number of product objects processed per batch.

New feeds can start with a default daily schedule. Remove all schedule rows and save when generation should remain manual; final-row deletion was verified in the UI Component editor. Verify the cron installation on each target store.

Version 1.2.0 also passes controlled scheduler and interrupted-batch checks on Magento Open Source 2.4.8 and 2.4.9. Due/future/disabled feeds, same-day edits, duplicate prevention, the cron switch, restart after a killed worker, and competing writers were verified. The repository's [`docs/reviews/2026-10-02-docker-operations-acceptance.md`](https://github.com/mage-os/module-shopping-feed/blob/v1.2.5/docs/reviews/2026-10-02-docker-operations-acceptance.md) records the exact scope. Two real hourly schedule cycles also pass on each version, producing identical per-platform files and clearing their queues. The repository's [`docs/reviews/2026-10-03-local-acceptance.md`](https://github.com/mage-os/module-shopping-feed/blob/v1.2.5/docs/reviews/2026-10-03-local-acceptance.md) records the timestamps, complete observation window, and cleanup.

Allow enough time between schedules for the earlier generation and any uploads to finish. The first schedule row's batch settings are also used by **Run Now**.

Version 1.2.3 also checkpoints and resumes manual feeds with no saved schedules when generation switches automatically to batch mode. Removing the final schedule no longer prevents queue state from being saved. The [hardening verification](https://github.com/mage-os/module-shopping-feed/blob/v1.2.3/docs/reviews/2026-10-08-hardening-and-mageos-3.5-verification.md) records the native zero-schedule recovery check.

## Queue behavior

* Manual requests are selected before scheduled requests when both are waiting.
* The oldest unread item is processed first within that priority.
* A worker handles one queue item per invocation.
* A schedule does not enqueue the same feed again while queued or running work for that feed exists.
* Queue lookups remain independent across feeds. An already queued feed does not suppress another due feed, and a previously empty lookup does not hide newly queued work.
* In 1.3.0 the next worker resumes at the saved offset when the partial file and feed settings still match. If the partial file is missing, the settings change or a checkpoint predates the configuration signature or, after 1.3.0, has no row counts, the worker logs a restart and begins at the first product. If a run restarts, check the feed name, store, output path, filename and, for RSS, the preset and store base URL. The previous final file stays in place until the last batch completes.

**Recovery in 1.1:** a queue row left marked running is eligible on the next worker invocation, including the same day. The worker acquires the feed lock and reloads the row before starting. If another worker completed it, no duplicate generation starts. An interrupted run restarts from the beginning so partially appended output cannot duplicate rows. Completed batches still resume normally.

**Failed generations (after 1.3.0):** a generation that stops on an error sets the feed to **Error**, writes the reason to the feed log and makes the command return a failure. Its queue item and its own partial file are removed; feeds that write to the same file name do not share a partial file. If the file name or directory changed since the previous batch, the partial file under the old name stays and can be deleted. A failure before publication leaves the last published file in place. When the feed itself cannot be loaded there is no feed log yet, so the reason is in Magento's `var/log`. Cron does not repeat the failed run every minute. Correct the cause, then use **Run Now** or wait for the next schedule. In 1.3.0 and earlier the queue item stayed and was retried on every process run. A worker that is killed before it can clean up still leaves its queue item, and the next worker restarts it as described above.

A pause at the PHP time or memory limit is not a failure: the queue item keeps the offset, and the next worker continues. A direct `mage-os:shopping-feed:generate <feed_id>` run without a waiting queue item has nowhere to save that offset, so reaching the limit there is an error. Raise `memory_limit` or `max_execution_time`, or use **Run Now**.

File locks require workers to share the same lock filesystem. This is not a distributed lease across independent hosts.

## Standalone command scheduling

If **Cron Enabled** is **No**, arrange both commands in the hosting scheduler. The CLI commands run in detached mode and are allowed even when module cron processing is disabled:

```text
10 * * * * cd /path/to/magento && php bin/magento mage-os:shopping-feed:schedule
* * * * * cd /path/to/magento && php bin/magento mage-os:shopping-feed:generate
```

Use the correct PHP binary, Magento filesystem user, and absolute application path for the environment. Do not run both Magento cron and these standalone entries unless duplicate invocations are understood and monitored.

## Verify scheduling

1. Choose an upcoming **Start At** hour in the store timezone and save before the schedule job runs at minute 10 of that hour. The editor selects an hour, not an arbitrary minute.
2. Confirm the schedule runner creates a **Pending** item.
3. Confirm the process runner changes the feed to **Processing**, then **Completed**.
4. Check the final file timestamp and feed log.

If the feed stays pending, see [Logs and troubleshooting](Logs-and-Troubleshooting).
