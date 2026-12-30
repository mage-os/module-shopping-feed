# Commands, paths, and settings

This is the compact operational reference for the current Mage-OS module identity.

> Documentation baseline: 1.3.0. Earlier acceptance is identified by version. Last reviewed: 2026-12-22.

## Identity

| Item | Current value |
| --- | --- |
| Composer package | `mage-os/module-shopping-feed` |
| Magento module | `MageOS_ShoppingFeed` |
| PHP namespace | `MageOS\ShoppingFeed` |
| License | `OSL-3.0` |

## Admin paths

| Purpose | Path |
| --- | --- |
| Manage feeds | **Catalog > Mage-OS Shopping Feed > Feeds Management** |
| Global settings | **Stores > Configuration > Mage-OS > Mage-OS Shopping Feed** |

## Commands

| Purpose | Command |
| --- | --- |
| Process one unread queue item | `bin/magento mage-os:shopping-feed:generate` |
| Generate one feed directly | `bin/magento mage-os:shopping-feed:generate <feed_id>` |
| Test one SKU | `bin/magento mage-os:shopping-feed:generate <feed_id> <sku>` |
| Add due schedules to the queue | `bin/magento mage-os:shopping-feed:schedule` |

## Runtime paths

| Purpose | Path or pattern |
| --- | --- |
| Default feed directory | `pub/media/mageos-shopping-feed` |
| Default feed filename | Generic, Google Shopping and Local Inventory: `shopping_feed_%s.txt`. Meta: `meta_catalog_%s.tsv`. Pinterest: `pinterest_catalog_%s.tsv`. TikTok: `tiktok_catalog_%s.csv`. Microsoft: `microsoft_%s.txt`. OpenAI: `openai_google_compatible_%s.tsv` |
| Default Promotions filename | `shopping_feed_promotion_%s.txt` |
| Feed log | `var/log/mageos_shopping_feed_<feed_id>.log` |
| Per-feed lock | `var/tmp/mageos_shopping_feed_<feed_id>.lock` |
| In-progress feed | Configured final path with `.<feed_id>.tmp` appended. In 1.3.0 and earlier only `.tmp`. |

Feed output is restricted to `pub/media/mageos-shopping-feed` and safe subdirectories.

The filename defaults apply to new feeds. Check **General > File Name** for an existing feed. `%s` expands to the feed ID. Delimited files and the Promotions companion accept `.txt`, `.csv` or `.tsv`. The `.xml` extension is reserved for [XML output](XML-Output). Changing the format leaves the filename unchanged.

## Global settings

| Group | Setting | Purpose |
| --- | --- | --- |
| General Info | Cron Enabled | Allows the module's Magento cron jobs to schedule and process feeds |
| Log Settings | Logging Level | Minimum Debug, Info, Notice, Warning, or Error level written; generation reads Default Config scope |
| Log Settings | Log rotate (Kb) | Archives a log after the configured size |
| Google | Enable Automatic Updates (Microdata) | Adds supported schema.org product data to selected Google Shopping product pages |
| Google | Enable Google Ads Dynamic Remarketing Events | Calls `gtag` with a `view_item` event after a complete configurable selection |
| Google | Google Ads Destination ID | Optional `send_to` value such as `AW-123456789` |

## Upload requirements

Since 1.2.4, each SFTP destination requires a trusted **SFTP Host Key Fingerprint** (`SHA256:...`) after `bin/magento setup:upgrade`. Missing or mismatched pins prevent authentication. FTP is explicitly unencrypted. See [Uploads](Uploads) for credential retention and verification. Admin Test Feed requires **Generate Feed** permission; View Log uses the grid permission.

## Built-in cron schedule

| Job | Schedule |
| --- | --- |
| Schedule due feeds | `10 * * * *` |
| Process the queue | `* * * * *` |

See [Manual and CLI generation](Manual-and-CLI-Generation), [Scheduling and queues](Scheduling-and-Queues), and [Logs and troubleshooting](Logs-and-Troubleshooting) for operating procedures.
