# Mage-OS Shopping Feed

**Version 1.3.0** combines [XML output](XML-Output), [Conditional Value](Conditional-Values), [Product Selection](Product-Selection), and [per-column modifiers](Columns-and-Directives#per-column-modifiers-130). See [Release 1.3.0](Release-1-3-0) and the [upgrade checklist](Installation-and-Upgrade#upgrading-to-130).

**Migrating from Rocket Shopping Feeds?** Use the separate [Rocket Web migration companion](https://github.com/rocketweb/module-shopping-feed-migration-rocketweb). See the [installation and migration guide](Rocket-Web-Migration) for preview, import, output comparison, activation, and rollback.

[![Check Extension on main](https://github.com/mage-os/module-shopping-feed/actions/workflows/check-extension.yaml/badge.svg?branch=main)](https://github.com/mage-os/module-shopping-feed/actions/workflows/check-extension.yaml?query=branch%3Amain)

> Documentation baseline: 1.3.0. Earlier acceptance is identified by version. Last reviewed: 2026-12-22.

Mage-OS Shopping Feed generates product feeds from Mage-OS and Magento Open Source. Start with [one test feed](Quick-Start) or review [platform and theme compatibility](Status-and-Compatibility).

**Upgrading to 1.3.0** requires `bin/magento setup:upgrade` to widen the shipping cache column, even from 1.2.5. For earlier versions, check the product exclusion attribute introduced in 1.2.5 and the SFTP host-key fingerprints required since 1.2.4. Follow the [upgrade checklist](Installation-and-Upgrade#upgrading-to-130) before resuming transfers.

**OpenAI beta:** the bundled Google-compatible preset differs from the current public OpenAI product-feed contract. Confirm acceptance of an actual sample before use; see [the documented format gaps](OpenAI-ChatGPT).

## Conditions and selection in 1.3.0

[Conditional Value](Conditional-Values) chooses a column value using product conditions. [Product Selection](Product-Selection) filters whole output products using attribute conditions. Both are available across all eight feed types in 1.3.0. The guides cover setup, parent context, examples, and verification.

## XML output in 1.3.0

[XML Output](XML-Output) adds automatic presets for Google Shopping, Google Local Inventory, Microsoft, Pinterest, TikTok, and Meta. Generic feeds support manual XML configuration. The guide covers switching formats, filenames, optional tags, CDATA, and validation. This feature first appears in 1.3.0.

## What the module does

The module gives a merchant control over which products enter a feed, how Magento data maps into columns, how complex products are represented, and when completed files are transferred.

Current capabilities include:

* Generic feeds with delimited output or a custom XML structure
* Meta, Microsoft, TikTok, and Pinterest catalog presets, plus an OpenAI Google-compatible beta with onboarding confirmation
* A Google Shopping template with current item-group and variant columns
* Google Local Inventory output with optional Multi-Source Inventory support
* Google Promotions generated alongside a Google Shopping feed
* Category filtering and Google taxonomy mapping
* Column mapping, static values, transformations, and output limits
* Configurable, grouped, bundle, and custom-option handling
* Scheduled and manual generation through a dedicated queue
* FTP (unencrypted) or SFTP delivery with a required trusted SHA256 host-key fingerprint, plus optional streaming gzip compression
* Storefront schema.org offer data for automatic product updates
* Configurable-product deep links and Google Ads `view_item` events

## Start here

New installation:

1. Read [Status and compatibility](Status-and-Compatibility).
2. Follow [Installation and upgrade](Installation-and-Upgrade).
3. Build and test one feed with [Quick start](Quick-Start).
4. Configure the feed in detail using the Configuration section in the sidebar.
5. Complete the [release acceptance](Release-Acceptance) checks before enabling production schedules or uploads.

Existing Rocket Web installation:

1. Read [Migration and coexistence](Migration-and-Coexistence) first.
2. Follow the [optional migration companion guide](Rocket-Web-Migration) on staging with schedules and uploads disabled.
3. Preview and explicitly import one feed, or recreate it manually. Compare actual output before planning production cutover.

## Admin locations

Manage feeds at **Catalog > Mage-OS Shopping Feed > Feeds Management**.

Global settings are at **Stores > Configuration > Mage-OS > Mage-OS Shopping Feed**.

## A necessary boundary

This module has its own Composer package, Magento module, PHP namespace, database tables, configuration paths, Admin route, cron group, events, logs, and output directory. It does not replace or migrate an installed Rocket Web package.

## Earlier releases

The [installation guide](Installation-and-Upgrade) includes upgrade steps for older releases. See [release acceptance](Release-Acceptance) for version-specific test records covering the Admin editor, theme integrations, grid permissions and generated output.

## Documentation publication

These pages are maintained in the module repository under `docs/wiki` and copied into this separate GitHub Wiki repository after review. A module commit, merge, or release does not automatically synchronize the wiki.

## Getting help

For setup and troubleshooting, use the [Shopping Feed support bot on Rocket Web](https://rocketweb.com/mage-os-shopping-feeds). Select **Open support chat** on the product page.

Use [GitHub Issues](https://github.com/mage-os/module-shopping-feed/issues) for reproducible defects and feature requests. Do not post credentials, private feed files, customer data, or internal paths.

Report security issues through the repository's [private vulnerability reporting process](https://github.com/mage-os/module-shopping-feed/security/policy).
