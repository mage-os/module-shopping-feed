# Documentation

These guides cover 1.3.0 and retain versioned history for earlier releases. Check the documentation baseline and review date on each page. Verification reports apply to the tested revision.

## Current guides

| Task | Guide |
| --- | --- |
| Install or upgrade | [Installation and upgrade](wiki/Installation-and-Upgrade.md) |
| Review 1.3.0 changes | [Release notes](releases/1.3.0.md) and [changelog](../CHANGELOG.md) |
| Confirm platform and theme support | [Status and compatibility](wiki/Status-and-Compatibility.md) |
| Create and operate feeds | [Wiki home](wiki/Home.md), [Quick start](wiki/Quick-Start.md), and the wiki sidebar |
| Configure conditional output (1.3.0) | [Conditional values](wiki/Conditional-Values.md) |
| Select products by attribute rules (1.3.0) | [Product selection](wiki/Product-Selection.md) |

| Configure XML and channel presets (1.3.0) | [XML output](wiki/XML-Output.md) |
| Transform column values (1.3.0) | [Per-column modifiers](wiki/Columns-and-Directives.md#per-column-modifiers-130) |
| Configure SFTP, FTP, or gzip | [Uploads](wiki/Uploads.md) |
| Move from Rocket Shopping Feeds | [Migration and coexistence](../MIGRATION.md) and [optional companion](wiki/Rocket-Web-Migration.md) |
| Customize the Admin editor | [Developer contract](ui-component-editor.md) |
| Run development checks | [Contributing](../CONTRIBUTING.md) and [Development and CI](wiki/Development-and-CI.md) |
| Validate a target store | [Acceptance plan](../ACCEPTANCE-TEST-PLAN.md) and [release evidence](wiki/Release-Acceptance.md) |
| Evaluate Magento 2.4.7-p10 | [Dependency guidance and optional backport](compatibility/magento-2.4.7-p10.md) |
| Maintain or publish the wiki | [Maintenance workflow](WIKI-MAINTENANCE.md) and [content map](WIKI-CONTENT-MAP.md) |
| Check a 1.3.0 upgrade | [Installation and upgrade](wiki/Installation-and-Upgrade.md#upgrading-to-130) and [release acceptance](wiki/Release-Acceptance.md#130-verification) |

## Upgrade requirements and limits

Check that your distribution allows 1.3.0 and Composer can install `magento/module-rule`. Run `bin/magento setup:upgrade` even from 1.2.5 to widen the shipping cache column. Compare existing feeds before enabling new rules or switching to XML. See the [release notes](releases/1.3.0.md) for rollback and extension compatibility.

For older upgrades, check the product exclusion attribute introduced in 1.2.5. Since 1.2.4, each SFTP destination requires a trusted SHA256 host-key fingerprint, and Test Feed requires **Generate Feed** permission. Upload passwords stay encrypted in model data. Custom transports must request decryption explicitly.

The known preset output-limit key mismatch remains in 1.3.0. Set explicit **Limit column output** rows. Meta does not reject overlong text locally; other catalog validators have their own length checks. Generated feed files remain publicly accessible under the configured media directory.

The [OpenAI Google-compatible beta](wiki/OpenAI-ChatGPT.md) differs from OpenAI's current public contract, including seller data, URLs, variants, and preorder values. The preset has not been updated to that contract. Confirm the exact sample with OpenAI before enabling any transfer.

## Evidence and history

The [October 20 Mage-OS 3.6 verification](https://github.com/mage-os/module-shopping-feed/blob/v1.2.5/docs/reviews/2026-10-20-standards-security-mageos36.md) records local 1.2.4 acceptance. All 37 [post-merge CI jobs](https://github.com/mage-os/module-shopping-feed/actions/runs/39372608509) passed for the tagged commit. Earlier reports under `reviews/`, the editor acceptance report, and plans under `plans/` are dated snapshots. Their test counts, deployment state, and remaining work describe their recorded revision, not the present state of a store.

Historical release notes remain under `releases/`; they do not replace the cumulative current upgrade checklist. Native Nebula UI Bridge rendering, strict Hyvä CSP themes, external recipient ingestion, and production capacity remain separate acceptance targets.

The public [GitHub Wiki](https://github.com/mage-os/module-shopping-feed/wiki) is a separate repository. A module release does not synchronize it. Composer dist archives exclude `docs/`, `dev/`, and contributor documents; use this repository or the wiki for those materials.
