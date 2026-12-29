# Categories and taxonomy

Categories Map filters the catalog and maps Magento categories to marketplace taxonomy or product-type values.

> Documentation baseline: 1.3.0. Earlier acceptance is identified by version. Last reviewed: 2026-12-22.

**Category persistence in 1.2.0:** `9f07e46` omitted IDs needed during category generation. The repair includes those IDs on save and recovers missing IDs from existing map keys before sorting. New-mapping preview and full generation pass in disposable Mage-OS, both Magento Docker versions, and the historical 1.2.0 `mageos-latest` deployment. Zero priority persists; invalid priority values produce a recoverable validation error. See [Admin UI Component forms](Admin-UI-Component-Forms).

In 1.3.0, taxonomy suggestions display category labels. If an older editor displayed `[object Object]`, reopen **Categories Map**, search for a category and select the intended label. Save and reopen the feed, then check the mapped value in a generated row. See [issue #42](https://github.com/mage-os/module-shopping-feed/issues/42).

## Feed Localization

Localization selects the taxonomy locale used by a feed type that provides taxonomy data. Product titles, descriptions, and other catalog attributes still come from the selected store view.

Use a taxonomy locale that matches the language and target market of the product data. Save and retest category mappings after changing the feed's store view or locale.

## Include products without a category

When enabled, the feed can include products without an applicable enabled category. Those rows may not have a taxonomy value. Use a required-field filter or a replace-empty rule if the recipient requires one.

| Product is assigned to | Setting on | Setting off |
| --- | --- | --- |
| No category | Included | Left out |
| Only disabled categories | Left out | Left out |
| An enabled category, with or without disabled ones | Included | Included |

The table describes the products the feed selects from the catalog. Rows for the associated products of a selected configurable, grouped or bundle product follow the settings of that product type; their own categories are not checked.

Up to 1.3.0, disabling any category also removed every product without a category, even with this setting on. Compare product counts after upgrading a feed that uses both.

## Category priority

Products can belong to several categories. Category priority controls which applicable category wins when the feed needs one mapped value. Review products assigned across several category depths before relying on a global result.

* **Priority through all category depths** uses the lowest priority number among the product's mapped categories, whatever their depth.
* **Priority on categories of the same depth** uses the deepest mapped category first. The priority number decides only between mapped categories of the same depth.

Only categories with a value for the mapped output count: a category with a product type but no taxonomy cannot win for taxonomy. A blank priority sorts before `0`. Disabling a category only affects which products are selected: for a product that is also in an enabled category, the disabled category's own values can still win, so clear them if they should not be used. A mapped category outside the feed's root category or below its **Category Depth** counts as the shallowest.

Up to 1.3.0, the second mode often read the wrong depth and could choose a shallower category, even with every priority at 0. Compare category values after upgrading a feed that uses it.

## Mapping fields

The category tree can provide two distinct outputs:

* **Taxonomy** for the recipient's category identifier, such as `google_product_category`
* **Type** for a merchant-defined product type, often written to `product_type`

The mapped output only appears when Columns Map contains the matching directive.

**Type by Magento Category Path** does not use the mapped values. It writes the names of the product's own categories, for example `Shop > Lighting > Path Lights`, longest path first. A path is written for each assigned category that is active in the feed's store view, below its root category and not disabled in the category tree, up to the number set in the directive's parameter (3 when none is set). Categories that give the same path count once. The path also names its active parent categories, including parents that are disabled in the tree. A category named "Default", "Default Category", "Root" or "Root Catalog" is left out of the path, and a root category with another name is part of it.

Up to 1.3.0, this directive returned empty or wrong paths on Adobe Commerce, and on every edition it checked in the default store view whether a category is active.

## Filtering with the category tree

Use the category tree to include or exclude the intended catalog scope. Test:

* Products in an included category
* Products in an excluded category
* Products assigned to both
* Products in a disabled category
* Products with no category

## Google taxonomy

The Google Shopping feed downloads and searches taxonomy data for the selected locale. Treat the downloaded taxonomy as external data and confirm current accepted categories against Google's product data documentation.

## Local Inventory source mapping

Google Local Inventory changes this section. It removes taxonomy localization and category-priority fields, then adds **Inventory Source to Google Store Code**.

Enter one mapping per line:

```text
warehouse_indy=INDIANAPOLIS-01
warehouse_chicago=CHICAGO-01
```

The left side is a Magento MSI source code. The right side is the store code expected by Google. Unmapped sources keep their Magento source code.

Verify mappings against the selected website stock. Sources that are not linked to that stock should not produce rows.
