# Changelog

All notable changes to this project will be documented here.

## Unreleased

### Fixed

- Stop leaving out in-stock products that have no price index row. With out of stock products excluded, such a product was missing from the feed and from the log, for example when it is disabled in the default scope and enabled in the feed's store view. Such products are now exported; the feed never read their price from the index. A product of a type that Magento Open Source does not have, such as one added by another module, still needs its row (#57).
- Leave out the row of a dynamically priced bundle when a component that could lower its price can be bought but has no price index row, and name its SKU and what to check in the log. Magento finds these components in the index and ignores a missing one, so the feed published a wrong price without a warning, also with out of stock products included. The components keep their own rows. Bundles with a fixed price, missing optional components beside a required option, components that are sold out or short of the quantity the bundle needs, and feeds without the bundle's price are not affected (#57).
- Check the stock of the feed's website when out of stock products are excluded. Scheduled and command line runs checked the default website's stock, so a feed for a website with its own inventory stock left out products that are in stock only there. The price of a bundle still uses the components in stock on the default website, as before, so it can be empty, too high or too low when a component is in stock only on the feed's website. A bundle without a price index row stays out of the feed when its price is empty or uses the stock of another website, and the log now names it. **Feeds can gain products after the upgrade** (#57).
- Use the stock status index as well when out of stock products are excluded. On the default stock, Magento's filter reads only the product's own in-stock flag, which stays on when open orders use up the stock and for a bundle, configurable or grouped product in which nothing can be bought. These products are left out now, also when Magento displays out of stock products; **such feeds can lose sold-out products after the upgrade**. A bundle, configurable or grouped product without a component that can be bought in the feed's store is left out as well, and named in the log (#57).
- Log every skipped product at the end of a run and before a batch pauses at a PHP limit. The last names could be lost (#57).
- Report a generation that stops on an error as failed. A feed exception, such as a mapped attribute that no longer exists, was treated as a batch pause: the command exited successfully, the feed stayed on Processing, and cron restarted the same failure every minute. The feed now goes to Error with the reason in its log, the command returns a failure, and the queue item and partial file are removed. A failure before publication leaves the last published file in place, and the next schedule or manual request starts a new run. A direct command run that reaches PHP limits without a queue item also fails, because nothing could resume it (#55).
- Give every feed its own partial file, `<file>.<feed_id>.tmp` instead of `<file>.tmp`. Two feeds configured with the same file name used one partial file: batches of both ended up in the published file, and a failed feed could delete the progress of the other. The published file name does not change. When a file name changes between batches, the partial file under the old name stays and can be deleted. **A batch that is waiting during the upgrade starts again from the first product**, and a `.tmp` file left by 1.3.0 can be deleted (#55).
- Keep the published file when a generation exports no rows. An attribute set, category or stock filter that matched nothing, or an index that was empty at that moment, replaced the file with an empty one, uploaded it and marked the feed Completed. The feed now goes to Error, uploads are skipped, and the log says whether no products matched or every matching product was skipped. This applies to every feed type and format. **A feed that is meant to be empty now reports an error on each run; disable it and remove its published file instead** (#53).
- Store the exported and skipped row counts in the batch checkpoint. After an automatic switch to batch mode the next batch could continue from older counts. A batch that was waiting during the upgrade starts again from the first product (#53).
- Advance the batch offset past products that cannot be loaded or whose type is not enabled. A batch made up only of such products was repeated forever, and one at the end of a feed could write the last rows twice (#53).
- Publish and upload the Google Promotions file together with the product file it belongs to. The promotions file was replaced at the start of a run, so a run that failed afterwards left promotion IDs that did not match the published products. The next run saw no changes and never uploaded the file. The same happened when batches ran in separate processes. The file now replaces the published one right before the products are published, and it stays pending for each upload destination until that destination has received it. A changed file name or destination receives it as well; up to 1.3.0 a changed destination did not until the promotions changed. When two feeds share a promotions file name and run at the same time, neither sends the other's file any more; a feed whose file was replaced before the upload sends its own on the next run. A file without any included promotion is still published but not uploaded. **Each Google Shopping feed with promotions builds and uploads its promotions file once more after the upgrade.** For extensions: `isFileCreated()` and `setFileCreated()` of `Model\Promotions\Provider` are gone; the feed now records what each destination has received (#53).
- Keep products without a category when **Include products without a category** is on and a category is disabled in the Categories Map. Disabling any one category removed all of them from the feed. Products selected from the catalog that are only in disabled categories are still left out. **Feeds with both settings can gain products after the upgrade** (#56).
- Match Magento's special price dates. The feed read them as midnight UTC, so in New York it dropped `sale_price` 29 hours before Magento ended the sale and could show a sale the evening before it began. The feed now asks Magento's price model whether the special price applies, and `sale_price_effective_date` runs from the start of the From date to 23:59:59 on the To date, with the store's UTC offset, including days when the clocks change. A special price without an end date that started more than five years ago is no longer dropped. When a website overrides the timezone, the dates follow the default timezone, as Magento's prices do (#54).
- Write one cell for each mapping when a delimited feed maps a column more than once. Two mappings wrote four header cells and four values, three wrote nine. The cells are now in Columns Map order, and a blank value keeps its place. A list from a custom directive stays in one cell. **The number and position of cells change for feeds that map a column twice or use such a list; check importers that read cells by position.** XML output is unchanged (#59).
- Upload to the login directory when the **Path** of an upload destination is blank. A blank path was read back from the database as missing, so every transfer stopped with "Required config elements: host, username, password, path" in the feed log while the feed ended as Completed. **A destination saved with a blank path starts to receive files after the upgrade**, and a file with the same name in the login directory is replaced (#80).
- Find the right parent for **Complex Product Context Prioritization** on Adobe Commerce. The lookup compared the parent's entity ID with link tables that hold its row ID, so simple products were skipped for a product that is not their parent, and children of real parents were exported on their own (#60).
- Use the status of the feed's store view in the same lookup. A parent that is enabled by default but disabled in the feed's store view no longer keeps its child out of the feed. **Children without another enabled parent are exported on their own after the upgrade, on every edition** (#60).
- Build **Type by Magento Category Path** from category entity IDs. On Adobe Commerce the IDs were read from collection keys, which are row IDs there, so products got an empty path or the path of another category (#61).
- Read whether a category is active from the feed's store view for these paths. The default store view was checked instead, so a feed for another store view left out categories that are active only there. **Product type values can change for feeds of additional store views, on every edition**, and with them the products that **Skip Products with empty** keeps for that column (#61).
- Read the store's categories and each category path for **Type by Magento Category Path** once per generation instead of once for every product (#61).
- Leave empty cells unchanged when running **Prepend** and **Append** column modifiers. In 1.3.0, both modifiers ran on empty values, turning blank cells into bare prefixes or suffixes and preventing **Skip products with empty column** from dropping those rows. Non-empty values including `0` are still modified. **Feeds that relied on Prepend or Append to fill empty cells should use Replace Empty Values instead** (#58).
- Offer every eligible cart price rule in **Google Promotions** on Adobe Commerce. The customer group check compared the rule ID with the row ID of a rule version, so eligible rules were missing and rules that do not allow guests could be offered. **After the upgrade the missing rules can be selected; one whose earlier selection is still saved comes back selected. A selected rule that does not allow guests is removed at the next generation with Google Promotions enabled.** Mage-OS and Magento Open Source are not affected (#78).

## 1.3.0 - 2026-12-22

[Release notes and upgrade requirements](https://github.com/mage-os/module-shopping-feed/blob/main/docs/releases/1.3.0.md).

### Added

- **XML output (SHO-1):** Automatic RSS presets for Google Shopping, Local Inventory, Microsoft, Pinterest, TikTok, and Meta. Generic feeds support configurable wrappers, item elements, optional columns and CDATA. Delimited output remains the default; OpenAI remains delimited only.
- **Conditional Value (SHO-2):** All/Any product conditions choose between fixed text, product attributes, or percentage adjustments. Available in Columns Map and Replace Empty Values across all eight feed types.
- **Product Selection (SHO-3):** All/Any attribute conditions filter output products, with product/parent scope, SKU wildcards, image presence, visibility and status. Existing exclusions and eligibility checks remain in effect.
- **Per-column modifiers (SHO-5):** Ordered prepend/append, Unicode case changes, rounding, truncation, decimal padding, date and price formatting, Strip tags, Escape HTML and HTTPS rewriting. Chains run once per final value before output limits, with drag and keyboard ordering.

### Changed

- Composer now requires `magento/module-rule` for the condition editor. The PHP and Magento framework constraints are unchanged.
- The XML writer validates wrapper instructions and namespace declarations on save and generation. Only XML feeds can use `.xml` filenames. Delimited feeds and promotions accept `.txt`, `.csv` and `.tsv`.
- **Replace Empty Values now treats `0` as a value. This can change the output of existing feeds.** Up to 1.2.5 a replacement rule that produced `0` (a zero quantity, fee or price) was treated as empty: the next rule for that column ran, and a static replacement of `0` was ignored. A rule that produces `0` now ends the chain and `0` is written. Feeds with more than one replacement rule for a column, or with `0` as a static replacement, should be compared before and after the upgrade. Parent value inheritance is unchanged.
- XML output removes characters that XML 1.0 cannot carry (control characters such as a pasted vertical tab, and the noncharacters U+FFFE and U+FFFF) from product values and keeps the row. Text that is not valid UTF-8 still skips the row, with the SKU and column in the log.

### Fixed

- Read `allow_output_limit="false"` and `filter="false"` in `mageos_shopping_feed.xml` as false. Both attributes were kept as text, so `"false"` counted as true and a custom directive using it was offered in the output limit list and had its mapper filter turned on (#39).
- Use the same stock checks for CLI and scheduled generation. Configurable children on a second website could appear out of stock in CLI output when their parent was absent from the default website (#43).
- Preserve literal condition values, explicit clearing, structured parameters, Unicode wildcards, calendar-day comparisons, and shared parent context. Validate both conditional outputs and reject malformed imported rules.
- Initialize conditional editors after their data arrives, including switches from existing mappings. New mapping rows default to Static Value.
- Preserve composite row identifiers and preview diagnostics. Clear preview SKU filters before full generation and keep selection failures in the correct feed log.
- Skip XML rows whose text is not valid UTF-8 or whose compound value is malformed, with SKU/column diagnostics; preserve the prior file on configuration or write failure. Preserve multiline wrappers and structured shipping/image boundaries; omit optional empty fields, and keep zero values.
- Reject Escape HTML with unsafe unenclosed delimiters, including mixed separators crossing entity boundaries. Strip tags retains word boundaries and removes script/style bodies. Round produces plain decimal text independent of PHP precision settings.
- **Security:** Escape Admin save, test and grid messages. A column name containing markup could run script in another administrator's session when it appeared in a save error.
- Evaluate every Conditional Value row in Replace Empty Values. Rows for the same column previously reused the first row's cached result. A mapping without parameters can no longer read the cached results of mappings with parameters, and `0` from an earlier replacement row is kept instead of falling through to the next row (see Changed).
- Accept boolean attributes without a source model (bundle Dynamic Price, SKU and Weight) in conditions, where Yes selects the dynamic bundles, and attribute codes with uppercase letters. A code typed in the wrong case (`SKU`) is evaluated as the attribute's real code (`sku`); the saved rule keeps the spelling that was entered.
- Rebuild compiled modifiers and validated Conditional Value and Product Selection rules at the start of every generation, so a long-running process picks up changed feeds and attributes.
- Mass Enable and Disable write only the status column, so one feed with a drifted rule no longer stops the batch or skips queue cleanup, and a running generation's progress is not overwritten.
- Secure URL upgrades every URL in a delimited list, including lists with spaces after the separator and URLs whose query contains a comma. Strip tags joins Escape HTML in requiring a cell enclosure with entity-conflicting delimiters.
- Store XML shipping cache values in a text column and cache empty results. `setup:upgrade` widens `mageos_shopping_feed_shipping.value`. Reading a cached shipping value no longer renews it, so cached rates expire after the configured lifetime even when the feed runs more often.
- Reject XML columns from different sources that resolve to the same element name, on save and at generation, instead of silently overwriting one. Repeating one column for a repeatable element is still allowed.
- Offer the Shipping directive in the Meta, Pinterest and Microsoft presets. The Shipping guide now names the carriers feed generation skips.
- Send the Conditional Value condition definition once per edit form instead of once per mapping row, and share it between rows in the browser instead of copying it into each.
- Admin: the Mage-OS configuration tab shows the Mage-OS logo and sits between Catalog and Customers on Magento Open Source too, matching Mage-OS, where this module and the AI modules share the tab.
- Admin: every repeating table's header now ends flush with its rows and Add bar; tables with three fields or fewer (Schedules, Limit column output, Find and Replace, Value inheritance, price buckets) are narrower, and Upload Destinations uses the full width. One-line parameters show their label beside the control so fields in a mapping row line up.
- Admin: the mass Delete action in the feed grid asks for confirmation before deleting.
- Admin: keep each row's directive notes visible in mapping tables; only notes that repeat on every row are shown once. Show Test Feed progress messages as plain text.
- Admin: contain Test Feed progress and results in panels, show Completed in green and the feed file by name, align modifier rows, give every mapping table one width, shorten parameter lists, space the Categories Map buttons, and explain `%s` in File Name.
- New feeds no longer put the platform name in the public file name: defaults are now `shopping_feed_%s.txt`, `meta_catalog_%s.tsv` and so on, without the `mageos_` prefix. Saved feeds keep their stored File Name. The default folder and log names are unchanged.
- Resolve Google legacy and runtime-added column names consistently for modifiers. XML modifier processing uses UTF-8, ignores inactive delimiter settings and preserves repeated images and compound shipping values.
- Suggest Google category names in the **Taxonomy by Magento Category** inputs, instead of a list of `[object Object]` entries. The taxonomy provider lists `{id, label}` entries, which the datalist printed as they were.
- Publish **Product Review Average** and **Product Review Count** as 0 for products without reviews, instead of repeating the values of the last reviewed product before them. A product without a stock status row no longer takes the availability of the product before it (#46).
- Render Luma simple and configurable product pages when **Minify Html** is enabled, instead of failing with a PHP parse error. Since 1.2.4 the two storefront script templates held their scripts in nowdocs, which Magento's template minifier collapses into invalid PHP (#29).
- Remove HTML tags longer than about 8 KB, such as inline base64 images, from product text instead of stopping generation. If a value still exceeds the PCRE limits, generation stops with an error that names the limit, instead of publishing an empty value.
- Sort the feed's product query by product ID. Without an order, MySQL can return products in any order, so batch generation, which pages the query, could skip or repeat products between batches, and product selection could not preload parents for the products that follow.
- Read default feed configuration when a custom feed type omits the optional product columns.

### CI

- Remove the Predis 3.x advisory from the 2.x profiles. Track `PKSA-nv2f-trh5-8mb7` only in the PHP 8.1 tool profile that locks `laminas/laminas-db` to 2.21.0.
- Restore Magento fixture setup and PHPStan checks. Verify the exact upstream findings for each [dependency audit profile](https://github.com/mage-os/module-shopping-feed/blob/main/docs/wiki/Development-and-CI.md#dependency-audits).
- Accept the laminas-session advisory `PKSA-1hv9-tg79-ww3r` in the PHP 8.1 tool audit. Its fixed releases require PHP 8.2 or newer.

### Documentation

- Add guides and examples for XML, Conditional Value, Product Selection and modifiers, plus parent-value inheritance instructions, troubleshooting and cumulative upgrade/rollback guidance.
- Remove the dated review reports and the November 9 competitor comparison from the repository. The reports for 1.0.0 through 1.2.5 stay readable at the `v1.2.5` tag, and links to them now point there.

## 1.2.5 - 2026-10-22

[Release 1.2.5 notes and upgrade requirements](https://github.com/mage-os-lab/module-shopping-feed/blob/main/docs/releases/1.2.5.md).

### Fixed

- Create the **Skip from Being Submitted** Yes/No product attribute during `setup:upgrade`, under **Shopping Feed** in every existing product attribute set. It defaults to No and can be overridden per store view. Preserve any attribute merchants already created with the same code (#22).
- Read select and multiselect option labels for the feed's store view, with Magento's fallback to admin labels. Separate cached options by store, preserve the attribute's original store context, and skip custom-source option rows without a usable value instead of failing generation (#23).

### CI

- Keep the Magento 2.4.7-p10 compatibility profile on its release-tested Ubuntu 24.04 runner after `ubuntu-latest` advanced to Ubuntu 26. Stop at the first integration failure so its exception is reported before secondary transaction errors.

### Documentation

- Review the operating guides against 1.2.4, reconcile release/distribution and CI evidence, correct Test Feed permissions, and complete SFTP, credential, log-rotation, migration, and acceptance guidance.
- Qualify the historical OpenAI Google-compatible beta against the current public product-feed contract; record the unimplemented seller, URL, variant, and availability differences without claiming destination acceptance.
- Correct the Meta text-length guidance and retain the preset-limit workaround through 1.2.4. Make repository documentation and screenshots reachable from Composer dist archives, which omit `docs/`.

## 1.2.4 - 2026-10-20

[Release 1.2.4 notes and upgrade requirements](https://github.com/mage-os-lab/module-shopping-feed/blob/main/docs/releases/1.2.4.md).

### Fixed

- Use the MSI source-item interface when filtering website sources, and handle configurable shipping weights when no minimum-price product IDs are available.
- Keep saved upload passwords encrypted in loaded model data and preserve ciphertext when cloning destinations. Roll back a failed clone as one operation.
- Verify a complete, uniquely named gzip log archive before truncating the active log. Retain the original log if archiving fails.
- Require feed generation permission for Test Feed and its editor buttons. Remove a redundant coupon escape and the unused column-options renderer property, and correct stock-field assignment spacing.
- Show the store view name in the "To set microdata for ..." Admin message instead of a literal `{store}` placeholder, and keep the message on one line.
- Resolve table names through Magento's resource connection, including the store's table prefix, when checking whether a simple product belongs to an enabled configurable, bundle or grouped parent (**Complex Product Context Prioritization**). Stores with a table prefix previously queried unprefixed tables.
- Fall back to UTC for promotion dates when the store has no configured timezone instead of failing with "Unknown or bad timezone".
- Import Magento's tax configuration class in the catalog price helper, so `getTaxPriceIncludingTax()` no longer fails when called without an explicit "including tax" flag.

### Security

- Require a trusted SHA256 SFTP host-key fingerprint before authentication. Existing SFTP destinations need a fingerprint after `setup:upgrade` adds the new column.
- Reject unknown upload modes instead of falling back to unencrypted FTP, label FTP as unencrypted in Admin, and close transfer connections after use.

### Changed

- Translate the remaining Admin text: system configuration comments, menu and ACL titles, feed editor section and field labels, parameter labels and help texts, directive names, the grid's microdata badge, page titles and messages, the admin form scripts, and the retained legacy category and promotion templates. Add `i18n/en_US.csv`.
- Join Admin phrases that spanned several source lines into single-line phrases, so translation files can match them. Their source text changes slightly (whitespace, and "don;t" becomes "don't" in the concatenate help); a translation keyed on the old multi-line text needs the new key.
- Render the Luma configurable-selection and custom-option auto-selection scripts through Magento's `SecureHtmlRenderer`, so they run under a strict Content Security Policy.
- Rename the CI workflow to `.github/workflows/check-extension.yaml` and run it for pull requests against every branch. Pin Graycore's check-extension workflow to v8.12.0, add Mage-OS 3.6.0 beside 3.5.0, enable its PHPStan job, update the pinned GitHub actions, and add locked `composer audit` jobs for every normal platform profile and for the module's own runtime and development dependencies.
- Make Magento coding-standard warnings fail the build and resolve the existing warnings. One sniff is excluded for the retained legacy editor templates, and remaining inline exceptions name their reason.
- Add PHPStan level 8 with bitexpert/phpstan-magento and a reviewed baseline of existing debt, which CI only lets shrink.
- Add `security@mage-os.org` as the primary vulnerability reporting address.
- Exclude repository-only files (`.github`, `docs`, `dev`, contributor documents) from Composer dist archives.
- Add Dependabot updates for Composer and GitHub Actions.

### Documentation

- Credit [Rocket Web](https://rocketweb.com/) under OSL-3.0, clarify imported source notices, and remove wording that suggests separate commercial terms.
- Restructure the README around compatibility, installation, every setting with its default and scope, getting started, where the module shows up, and troubleshooting, with Admin screenshots.
- Correct the Wiki where it disagreed with the code: preset title and description limits are not applied automatically (see Known issues below), the progress log interval is 30 seconds rather than 30 products, "Scheduled" means enabled and idle, default file names differ per preset, the editor checks only promotion title length, and Local Inventory hides more controls than listed.

### Known issues

- The per-preset title and description limits in `etc/mageos_shopping_feed.xml` are stored under `filters_filters_output_limit`, a key nothing reads, so new feeds get no **Limit column output** rows. Fixing the key would also apply those limits to existing feeds whose saved list is empty, which changes their output; it is left for a separate decision.

## 1.2.3 - 2026-10-13

[Release 1.2.3 notes and upgrade requirements](https://github.com/mage-os-lab/module-shopping-feed/blob/main/docs/releases/1.2.3.md).

### Fixed

- Show the installed Composer package version in Admin's **Versions installed** field instead of the database schema version. Preserve the schema-version fallback for source installations and related modules (#17).
- Apply MSI reservations once to the selected website stock, preserve fractional quantities, and exclude disabled sources. Local Inventory rows report physical-source stock without assigning website reservations to each store.
- Preserve native title and SKU microdata when no replacement feed is selected, and HEX-encode configurable JSON embedded in scripts.
- Select configurable URL options after Magento finishes initializing dropdowns or swatches, including query-string deep links.
- Checkpoint manual feeds without schedules when switching automatically to batch mode, retain every skipped product ID, and reject unknown inheritance modes with a clear error.
- Recover from malformed Generate/View Log identities and hide Nebula actions without an ACL resource.
- Preserve active Nebula column filters when paging or sorting; explicit filter clearing still works.
- Persist new promotion configuration through its model, buffer promotion cache writes per generation batch, respect excluded rules, and normalize promotion titles for TSV output.
- Initialize feed configuration when a feed type is passed to the constructor, restore configuration and timestamp saving after status/message updates, remove unfinished markup fragments, and remove a redundant empty-column check.

### Compatibility

- Target Mage-OS 3.5.0 explicitly in CI and retain PHPUnit 9 data-provider compatibility. The [hardening review](https://github.com/mage-os-lab/module-shopping-feed/blob/v1.2.5/docs/reviews/2026-10-08-hardening-and-mageos-3.5-verification.md) and [native theme follow-up](https://github.com/mage-os-lab/module-shopping-feed/blob/v1.2.5/docs/reviews/2026-10-08-remote-ci-and-native-theme-acceptance.md) record the tested source and acceptance limits.

## 1.2.2 - 2026-10-05

[Release 1.2.2 notes and upgrade requirements](https://github.com/mage-os-lab/module-shopping-feed/blob/main/docs/releases/1.2.2.md).

### Fixed

- Remove HTML tags containing stray attribute quotes without losing the following description text. Preserve literal comparisons, quoted comparison attributes, escaped markup cleanup, and limits applied after cleaning (#14).

### Documentation

- Make the separately installed [Rocket Web migration companion](https://github.com/rocketweb/module-shopping-feed-migration-rocketweb) prominent for users migrating from Rocket Shopping Feeds. Document direct Packagist installation, replace outdated future-importer guidance, and retain explicit preview, import, activation, and rollback requirements.

## 1.2.1 - 2026-10-04

[Release 1.2.1 notes and upgrade requirements](https://github.com/mage-os-lab/module-shopping-feed/blob/main/docs/releases/1.2.1.md).

### Fixed

- Keep free required option values in configurable-child minimum pricing, resolve percentage prices through Magento, and preserve explicitly selected defaults independently of value order (#9).
- Honor inherited backorder settings. Aggregate configurable availability in the order in stock, backorder, preorder, then out of stock, while retaining an explicitly out-of-stock parent. A positive MSI source cannot be overridden by a later backordered source (#10).
- Clean raw and escaped Page Builder markup, remove style/script content, decode double-encoded entities, and apply column length limits to the cleaned text. Preserve literal comparisons, quoted attributes, and delimiter safety (#11 and its follow-up).

### Added

- Optional Rocket Web migration companion discovery on the feed management screen, with an ACL-controlled link to the installed tool or its installation guide. Stores without legacy data see no notice.
- Composer suggestion and migration guidance for `rocketweb/module-shopping-feed-migration-rocketweb`, prepared for its separate 1.0.0 launch. Installation, preview, import, and activation remain explicit operations.

## 1.2.0 - 2026-10-03

[Release 1.2.0 notes and upgrade requirements](https://github.com/mage-os-lab/module-shopping-feed/blob/main/docs/releases/1.2.0.md).

### Compatibility

- Add an exact Magento Open Source 2.4.7-p10 / PHP 8.3 CI profile with one visible upstream Flysystem advisory exception, rejection of additional advisories, and a separately tested optional Flysystem 2.5.0 backport. See the [platform guidance](https://github.com/mage-os-lab/module-shopping-feed/blob/main/docs/compatibility/magento-2.4.7-p10.md).
- Restore PHPUnit 9 data-provider annotations alongside attributes in 21 test methods so the same unit suite runs on older and newer supported test frameworks. No runtime or Composer requirement change is introduced by this compatibility work.

### Changed: Admin editor

- New/Edit Feed and Test Feed now use Magento UI Component forms, with collapsible sections, declarative dependencies, DynamicRows, explicit mapping order, and custom category/parameter controls. Routes, feed types, database schema, and server-side save permissions are retained.
- UI data-provider modifiers and declarative parameter definitions replace legacy PHP form observers, tab plugins, and PHTML parameter renderers on the default editor. Existing site-specific editor customizations require migration; see [the developer guide](https://github.com/mage-os-lab/module-shopping-feed/blob/main/docs/ui-component-editor.md). Retained legacy files are not an alternate editor mode.
- Form data preserves structured parameters, empty collections, zero/false values, and literal template-like text. Upload passwords are masked before provider serialization; failed saves require re-entry of new or changed passwords.
- The shared form reduces dependence on legacy editor rendering. The optional Nebula grid, standard-theme editor fallback, and menu handling remain; no native Nebula UI Bridge acceptance or removal of the grid integration is claimed.

### Fixed: Admin forms and previews

- Include category IDs in new mappings, validate submitted category rows, and recover missing embedded IDs from existing map keys before generator sorting.
- Keep promotion dates in `Y/m/d` storage while displaying the Admin locale's format. All four dates persist through reopening and an unchanged second save.
- Reject control characters in column names at model save without coercing literal values or structured parameters.
- Validate preview lookup modes, SKU shapes, and positive product IDs with recoverable errors; preserve numeric SKU identity.
- Default new non-Google feeds to `use_microdata=0`, preserving existing and explicitly selected values.
- Preserve null directive parameters through UI initialization and save. Magento's initial value links and base input defaults otherwise changed null to an empty string, removing Generic feeds' default shipping-weight unit. Docker browser/output checks reproduced the failure on Magento 2.4.8 and 2.4.9 and verified the fix.
- Hide standard-grid mutation controls when the Admin role lacks their save, generate, or delete permission. Read-only users retain Test Feed, View Log, and Export; an empty bulk-action menu is omitted. Six role profiles passed browser checks on Magento 2.4.8 and 2.4.9. See the [permission follow-up](https://github.com/mage-os-lab/module-shopping-feed/blob/v1.2.5/docs/reviews/2026-10-02-grid-permission-acceptance.md).

- Treat a null product-URL query parameter as an empty query string, avoiding a PHP 8.4 deprecation that Magento CLI turns into a failed preview.
- Prevent Test Now from also executing Magento's default button navigation. The UI-component preview submission now reaches its controller instead of redirecting to a missing page.

The [deployment report](https://github.com/mage-os-lab/module-shopping-feed/blob/v1.2.5/docs/reviews/2026-10-02-mageos-latest-deployment-acceptance.md) records the repaired candidate on `mageos-latest`, including two follow-ups included in this revision found by real CLI and browser checks. All eight presets preserve configuration and normalized generated output through unchanged saves. No data migration recovers already-erased dates. Intentional custom configuration support and retained classes with live callers are preserved.

### Fixed: inventory, frontend scope, and currency

- Apply feed stock settings independently of Magento's storefront out-of-stock visibility for simple, configurable, grouped, and bundle collections.
- Derive configurable Local Inventory parent sources from their children, and require an enabled child source item at the same source before reporting the parent in stock. See the [stock regression report](https://github.com/mage-os-lab/module-shopping-feed/blob/v1.2.5/docs/reviews/2026-10-02-stock-acceptance-fixes.md). Custom adapter subclasses overriding constructors must forward the new linked-product collection factory dependency.
- Honor website and store-view overrides for microdata, native price-schema suppression, Google Ads event enablement, and the optional destination ID. Existing scoped settings now take effect; review overrides and clear applicable caches. See the [frontend scope report](https://github.com/mage-os-lab/module-shopping-feed/blob/v1.2.5/docs/reviews/2026-10-03-frontend-scope-fix.md).
- Preserve an existing feed's effective generation currency when its saved currency is blank, so opening and saving the UI Component form does not substitute a different store default. New feeds still use the store default, and explicit selections remain unchanged. See the [currency correction](https://github.com/mage-os-lab/module-shopping-feed/blob/v1.2.5/docs/reviews/2026-10-03-existing-feed-currency-fix.md).

### Fixed: validation and security

- Hardened legacy editor escaping, request ID validation, schedule/status/file grid output, malformed URL handling, and log-rotation configuration.
- Corrected recursive promotion minimum-purchase condition handling and incomplete configuration handling; invalid legacy non-JSON rule conditions produce a recoverable error.
- Pinned direct CI workflow/action references to full commit hashes. See [the September 30 fix verification](https://github.com/mage-os-lab/module-shopping-feed/blob/v1.2.5/docs/reviews/2026-09-30-review-fixes.md) for reproduced defects, accepted limits, and installed-runtime checks. The subsequent editor repairs are recorded separately above.

### Added: catalog presets

- OpenAI / ChatGPT (Google-compatible, beta) TSV preset with required brand, explicit identifier exemptions, GTIN checksums, availability dates, configurable grouping, and sale validation. Includes the mobile-subscription zero-price exception, short expiration metadata, and onboarding guidance. OpenAI ingestion acceptance remains unverified.

- Pinterest Catalog preset with quoted UTF-8 TSV, native availability values, configurable grouping checks, five-level product category paths, and field validation. Includes primary and supplemental feed setup guidance. Pinterest import acceptance remains a release check.
- TikTok Catalog preset with quoted UTF-8 CSV, required `sku_id`, native availability values, configurable variants, comma-separated additional images, and field validation. TikTok import acceptance remains a release check.
- Microsoft Merchant Center preset with UTF-8 tab-delimited TXT, native availability and sale-price formatting, configurable variants, identifier mappings, and field validation. The required ID is emitted last to avoid trailing tabs. Microsoft import acceptance remains a release check.
- Meta Catalog (Facebook and Instagram) template with quoted UTF-8 TSV, currency prices, configurable variants, Google taxonomy, and editable identifier mappings.
- A reusable value-map formatter with Meta product-feed availability defaults. Backorders and preorders export as `out of stock` until available.
- Meta required-field (including brand), condition, availability, price-format, and URL validation in generation and Test Feed. Invalid rows are skipped with reasons; missing identifiers produce warnings.
- Meta setup guidance in the Admin and a catalog feed guide. Commerce Manager acceptance remains a release check.

## 1.1.0 - 2026-09-28

### Added

- Optional native Nebula Admin feed grid, with the existing standard Admin editor, preview, and logs retained. Standard installations require no Nebula package.
- Fresh Mage-OS 3.5.0 installation and browser acceptance without Nebula, plus Google and custom-feed regression coverage.

### Fixed

- Stopped inferring `identifier_exists=FALSE` from incomplete catalog identifiers; absence now requires explicit confirmation and no supplied brand, GTIN, or MPN.
- Replaced new Google feeds' default SKU-to-MPN mapping with empty MPN and GTIN attribute mappings. Existing saved mappings are preserved.
- Added an `availability_date` placeholder to new Google feeds and skip backorder/preorder rows with missing, invalid, expired, or more-than-one-year-ahead dates, with a log warning and skipped count.
- Prevented online backorders from overriding Local Inventory quantities and respected disabled source items.
- Serialized Generic comma-delimited feeds as quoted CSV, preserving embedded commas and escaping double quotes.
- Fixed Local Inventory configurable-child availability when the parent has zero legacy quantity. Parent inheritance uses salability under default stock (#3).
- Included guest and all-group single-unit tier discounts in sale detection and price calculation, without applying bulk-only tiers. The Tier Price directive respects quantity one and preserves the product's customer-group context (#4).
- Included Search-only simple products in Complex Product Context Prioritization so their grouping does not depend on product ID order (#5).
- Read the declared enclosure, escape, and empty-value configuration keys. Added Generic Admin controls and preserved embedded delimiters when enclosure is configured (#6).
- Rendered safe tab-notice links and formatting, restored tab navigation after sanitization, and corrected notice typos (#7).

- Preserved encrypted upload credentials through masked and repeated saves, rejected unreadable credentials, and expanded ciphertext storage from `varchar(255)` to `text`.
- Scoped saved upload and schedule IDs to the current feed.
- Recovered interrupted queue rows on the next worker run, with lock rechecks and restart from the beginning to avoid duplicated partial output.
- Included multiple selected promotion rules correctly and fixed the Admin promotion counter's initialization.
- Counted UTF-8 characters without splitting multibyte text when applying column limits.
- Required an explicitly selected microdata feed and preserved native price metadata when no eligible feed is available.
- Treated storefront option values as literal values, with safe handling of malformed URL fragments.
- Escaped preview values without translating product data and kept generation traces out of the Admin response.
- Added the full-text feed-name index for standard-grid keyword search and corrected category-map form initialization.
- Corrected optional Nebula grid filtering, pagination, exports, ACL-controlled actions, and standard-editor routing.
- Made regression data providers and mock responses compatible with PHPUnit 9, 10, and 12.

### Upgrade

- Run `bin/magento setup:upgrade` for the password column and feed-name index.
- Review existing identifier mappings and add real availability dates for Google backorders/preorders. Saved column maps are preserved.
- Check custom recipients before resuming uploads. Comma output uses CSV quoting by default; saved enclosure, escape, and empty-value settings now take effect. Review feeds using Tier Price for previous bulk-only values.

### Documentation

- Added 1.1.0 release notes, wiki navigation, and a complete upgrade checklist.
- Documented identifier confirmation, real availability dates, local inventory status, CSV parsing, and the settings to review when upgrading existing feeds.

## 1.0.0 - 2026-09-09

### Added

- New `MageOS_ShoppingFeed` module and `mage-os/module-shopping-feed` package identity
- Consolidated Generic, Google Shopping, Google Local Inventory, and Google Promotions feed support
- Isolated database, configuration, route, cron, CLI, event, layout, UI, JavaScript, log, and output identifiers
- Isolated dependency-injection array keys and application cache identifiers
- Isolated feed output, promotion cache, process lock, and log paths
- Isolated Admin session keys used when restoring failed form submissions
- Declarative schema whitelist regenerated from the consolidated database schema
- Repository validation and CI checks for identity isolation, merged feed definitions, XML, Composer metadata, and PHP syntax
- Portable Magento test bootstrap and an expanded regression suite
- Integration coverage for module dependency wiring and feed queue database contracts
- CI installation, unit, integration, coding-standard, and dependency-injection compilation checks across supported Magento Open Source and Mage-OS releases
- An explicit Mage-OS 3.4.0 compatibility matrix while the upstream matrix provider still reports an older Mage-OS release
- Private vulnerability reporting policy
- Explicit MSI source-code to Google store-code mapping for Local Inventory
- Streaming gzip generation for FTP and SFTP uploads
- Current Google Ads `view_item` events for selected configurable variants
- Production acceptance plan covering store, feed, MSI, delivery, recovery, and release checks

### Fixed

- Initialized simple-product custom options on Hyva without RequireJS, including option price updates
- Included numeric attribute IDs in configurable swatch URLs so Hyva selects the advertised variant while retaining legacy attribute codes
- Used parent salability instead of parent quantity when inheriting configurable stock status
- Restricted request-selected microdata to enabled children of the current configurable product on the current website
- Isolated queue queries so an already queued feed does not prevent other due feeds from being scheduled
- Sanitized encoded tabs and line breaks after HTML entity decoding to preserve feed column alignment
- Stopped FTP/SFTP validation and upload when the configured remote directory cannot be entered
- Preserved nonstandard ports in simple and grouped product URLs
- Preserved JSON-looking scalar settings and structured arrays as distinct types, including malformed legacy text
- Normalized empty column defaults before sanitization so saving feeds does not emit PHP 8.1+ deprecation notices
- Removed the duplicated Google Shopping `shipping_weight` default column
- Added the required encoding to the Local Inventory feed definition
- Replaced legacy DoubleClick remarketing pixels and globals with Google tag events
- Made configurable deep links work independently of the dynamic remarketing setting
- Added support for configurable dropdown deep links as well as swatches
- Updated Promotions enums and repeated destinations for Shopping ads and free listings
- Updated schema.org offer URLs to HTTPS
- Corrected cached uploader reuse so each FTP or SFTP destination uses its own credentials
- Applied the saved gzip setting to product and Promotions uploads with cleanup after transfer
- Fixed post-upload event data so Promotions uploads receive the destination object instead of a Boolean result
- Removed the original paid-module product skip attribute from the new module's runtime behavior
- Excluded historical data patches that could inspect or move legacy-package data and log files
- Fixed PHP 8 failures in filter sorting, empty delimiter handling, generator state restoration, and additional image mapping
- Hardened price formatting against nonnumeric strings and restored label mapping for array-valued select attributes
- Passed modern configurable-product dependencies explicitly to avoid runtime service-locator fallbacks
- Replaced the service-locator serializer wrapper with Magento's serializer interface
- Made stock handling safe when no legacy stock item is returned and avoided duplicate stock-status reads
- Made empty-column replacement and option concatenation safe for incomplete configuration data
- Corrected log-handler replacement so stale handlers are not retained
- Restricted feed, Promotions, and log output to approved Magento directories and safe file extensions
- Added explicit Admin ACL resources and POST-only contracts for feed mutations
- Protected grid AJAX and export data sources with the feed-view ACL
- Made manual and scheduled queue creation share the queue model's persistence invariants
- Made required feed and queue database fields safe for new manual queue entries
- Secured Google taxonomy downloads with HTTPS, locale validation, response-status checks, and deterministic connection cleanup
- Guaranteed cron generation locks are released and closed after all PHP failures
- Made the generation CLI return a failure exit code when queue processing fails
- Made both CLI commands compatible with Symfony Console 7 return-type contracts
- Made unit and integration tests compatible with PHPUnit 9 through 12
- Made Magento XML validation safe when the module is already installed in the validation checkout
- Made the shared Promotions cache hash-aware and atomically replaceable across concurrent feed processes
- Removed PHP 8.2 dynamic-property deprecations from the legacy unit-test fixtures
- Made catalog-rule sale dates use Magento's configured store timezone instead of the server timezone
- Made edited schedules eligible to run again on the same store day
- Preserved associated-product inventory context while generating source-specific Local Inventory rows
- Removed Local Inventory's production test-mode workaround and skipped duplicate rechecks only during source remapping
- Removed PHPUnit 12 mock notices from the unit suite
- Corrected the Google Shopping promotion header from `promotions_id` to `promotion_id`
- Added current Google item-group titles, variant options, and standard variant attributes to Shopping feeds
- Kept Google rows aligned with their headers without trailing tabs
- Preserved Google sale-price column names while writing feed headers
- Omitted Google sale prices and effective dates when the rendered sale price is not lower than the regular price
- Skipped shipping mapping when `shipping_country` is not an array instead of passing invalid configuration to `array_filter()`

### Migration

- No automatic migration from the Rocket Web packages is performed
- Existing package installations and data remain untouched

### Changed

- Aligned Composer metadata, source notices, and the bundled license on OSL-3.0
- Split Magento Open Source and Mage-OS CI matrices so each distribution installs from its official Composer repository
- Updated the reusable Magento extension checks to `graycoreio/github-actions-magento2` 8.9.0
