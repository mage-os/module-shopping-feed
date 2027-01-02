# Google Promotions

Google Promotions is a companion file generated from an enabled Google Shopping feed. It maps selected Magento cart price rules into promotion rows and can add matching promotion IDs to product rows.

> Documentation baseline: 1.3.0. Earlier acceptance is identified by version. Last reviewed: 2026-12-22.

**Date persistence in 1.2.0:** localized date display is separate from `Y/m/d` storage. All four effective/display dates pass two saves and companion generation in disposable Mage-OS, Magento 2.4.8/2.4.9 Docker, and the updated `mageos-latest` deployment. Already-erased dates require recovery from a configuration backup; the fix does not reconstruct them. See [Admin UI Component forms](Admin-UI-Component-Forms).

Version 1.2.3 corrects creation and updates of promotion settings, honors explicitly excluded rules, and buffers product-promotion cache writes until each generation batch completes. Promotion titles have tabs, line breaks, and excess whitespace normalized before TSV output; missing titles fall back to the rule name. Verify saved settings, product IDs, and the companion file together.

Version 1.2.4 falls back to UTC when no store timezone is configured. Review effective/display periods in the generated companion file after upgrading. The companion uses the parent feed's upload settings, including the required trusted SFTP fingerprint; see [Uploads](Uploads).

## Prerequisites

* A configured Google Shopping feed
* Eligible Magento cart price rules
* Access to Google's Promotions program
* A non-serving Promotions test destination

Review Google's current [Promotions data specification](https://support.google.com/merchants/answer/2906014?hl=en) and editorial requirements. Program and account eligibility remain Google's decision.

## Configure product linkage

In the Google Shopping feed's Columns Map, add:

| Column | Directive |
| --- | --- |
| `promotion_id` | Promotion ID |

The header is singular. The directive returns IDs for configured promotions that apply to the product.

## Configure the companion feed

Open **Google Promotions**, a tab in 1.1 and a collapsible section in 1.2.0:

1. Set **Enable feed** to **Yes**.
2. Select the cart price rules to include.
3. Review each promotion title.
4. Review effective and display date ranges.
5. Confirm coupon-code requirements.
6. Save the feed before generating it.

The list has the active cart price rules of the feed's website that include the **NOT LOGGED IN** customer group. It does not check the dates of a rule. A generation with Google Promotions enabled removes a saved selection that is no longer in this list.

Up to 1.3.0, the list was wrong on Adobe Commerce: eligible rules could be missing, and rules that do not allow guests could be offered. Review the selected rules after the upgrade. Rules that were missing appear unselected, unless an earlier selection is still saved.

Version 1.1 preserves all selected included rule IDs rather than treating a list as one ID. Test a product eligible for more than one selected rule.

The Admin limits titles to 60 characters and notes when a shipping promotion has no coupon code; it does not check Google's other editorial rules. Google remains the authority for final policy and editorial acceptance.

## Generated file

The default companion filename is:

```text
pub/media/mageos-shopping-feed/shopping_feed_promotion_<feed_id>.txt
```

The Promotions file stays tab-delimited even when the product feed uses XML. Keep a separate `.txt`, `.tsv` or `.csv` filename for it. If both files have the same name, only the products are published and uploaded, and the feed log has a warning.

The file includes promotion ID, product applicability, title, effective dates, display dates, redemption channel, Shopping ads and free-listing destinations, offer type, coupon code, and minimum purchase amount.

## Change detection

The module hashes the saved promotion configuration. If the configuration has not changed and the existing file is still the one it published, it does not rebuild the companion file. A file without any included promotion is built again on each run. Give each feed its own companion file name, for example with `%s` for the feed ID. Feeds that share a name overwrite each other's file, and a run that finds other contents builds and sends its own again. The first run after an upgrade from 1.3.0 or earlier builds it once more.

After 1.3.0, the values of the included cart price rules count as well. A new coupon code or minimum subtotal, or a switch between all and specific products, builds the companion file again in the next run. The promotion IDs of the products are looked up in every run, so products that join or leave a rule follow without a new companion file. If a rule changes while the feed is generated in batches, the generation can start again from the first product. Up to 1.3.0, only a change to the feed's own settings counted, and `var/cache/mageos_shopping_feed_promotions.cache` kept the IDs of each product until then. That file is no longer used and can be deleted.

After 1.3.0, a changed companion file is first written to `promotions.<feed_id>.tmp` in the same folder. It replaces the published file right before the product file of the same generation does. If that generation fails before then, both published files stay as they were and the next successful run publishes both. The two files are replaced one after the other: if replacing the product file itself fails, for example because of file permissions, a new companion file is already in place on the server. Nothing is uploaded in that case, and the next successful run brings both files back together. Up to 1.3.0 the companion file was replaced at the start of the run.

### Changes to an approved promotion

Google [does not accept changes to an approved promotion in a file](https://support.google.com/merchants/answer/13506134?hl=en), whether you edited its title and dates in the feed or the cart price rule. A promotion that is still under review or was disapproved can be updated with the same ID. For an approved one:

1. Click **Submit as new promotion** in the feed. All promotions of the feed get new IDs, so Google reviews all of them again.
2. Save the feed and generate it.
3. End the old promotions in Google Merchant Center.

After 1.3.0, the feed log and the **Google Promotions** section name each promotion that differs from the first version published with the same ID. The module cannot see whether Google has approved a promotion. The hint therefore stays until the promotion has a new ID or its first values again.

## Upload behavior

The Promotions file uses the Google Shopping feed's configured upload destinations. After 1.3.0, each destination receives it after a successful upload of the product file: once for every new companion file, and again when the file name or the destination's mode, host, port, username, path or gzip setting changes. A new password alone does not send it again. A companion file without any included promotion is published on the server but not sent, so the destination keeps its last promotions until they end or you remove them there. If that transfer fails, or the generation stops before it, the next successful run sends the file. Up to 1.3.0 only the run that created the file uploaded it. If gzip is enabled for a destination, the module compresses the Promotions file for transfer and removes the temporary gzip file afterward.

## Verification

1. Confirm the product feed contains expected `promotion_id` values.
2. Confirm only selected and eligible cart rules appear in the Promotions file.
3. Check titles, dates, coupon codes, applicability, destinations, and minimum purchase values. Verify effective-from, effective-to, display-from, and display-to after reopening and again after an unchanged save; then compare them with the generated companion file.
4. Submit to a non-serving Promotions destination.
5. Record Google processing results before enabling a production schedule.
