=== Product Import Export with Excel & CSV for WooCommerce ===
Contributors: wpcodefactory, anbinder, karzin, omardabbas
Tags: product import, product export, excel, csv, woocommerce import
Requires at least: 5.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 13.0.2
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html

Import, update and export WooCommerce products and categories with Excel or CSV. Every file is checked before anything is saved.

== Description ==

Add new products, update prices and stock, or move a catalog between stores with a spreadsheet. The plugin reads .xlsx, .xls, .ods and .csv files, matches your columns to product fields, checks every row and shows what will change before it saves anything.

= What it does =

* **Import products**: simple, grouped and external products, with categories, tags, attributes, featured and gallery images by URL. Existing variable products can be updated.
* **Update products**: change prices, sale prices, stock and any other column. Only the columns in your file change; everything else stays as it was.
* **Choose per import**: add new products only, update existing ones only, or both. Find existing products by SKU, ID or name.
* **Check first**: every row is checked before the import. You see how many products will be added, updated or skipped, and the rows with problems, written back into the sheet so you can fix them.
* **Runs in the background**: big files keep going after you close the tab.
* **Export products**: every product (variable products without their variations), with the same columns the import reads, as .xlsx or .csv. Filter by product type or status.
* **Import categories and tags** with their parents, slugs and descriptions.
* **Import history**: the result of each row, failed rows to download, and a reference for support.
* **Shop managers** can use it too (a setting turns that off).
* **Your files stay private**: uploads are kept in a protected folder with random names and deleted after the import.

= Pro =

[Pro](https://wpfactory.com/item/woocommerce-products-import-export-with-excel/) adds undo for any import, delete products by sheet, scheduled imports and exports (from a web address, FTP or SFTP, emailed or saved), saved column templates, and extra columns: custom fields, SEO fields, ACF, languages and plugin fields.

== Installation ==

1. Install the plugin from the Plugins screen, or upload it to `/wp-content/plugins` and activate it.
2. Open **WPFactory > Product Import Export**.
3. Download the sample file from the start screen, or use your own: row 1 holds the column names, each row below is one product.
4. Upload the file, check the matched columns, run the check, then import.

== Frequently Asked Questions ==

= Which columns can my file have? =
Any of the product fields: name, SKU, prices, stock, descriptions, categories, tags, images, attributes and more. Column names from our earlier versions, from WooCommerce's own CSV export and from Shopify are matched automatically; you can change any match by hand.

= How do I update prices or stock only? =
Make a file with the SKU (or ID, or name) column and the columns you want to change, choose "Update only" and match by that column. Columns not in the file are not touched.

= Can I import variable products? =
Adding variable products and importing or exporting their variations is in Pro. The free plugin exports variable products and updates their own fields (name, description, categories and more), matched by SKU, ID or name.

= Can I undo an import? =
Undo is in Pro. In the free plugin, run the check first: nothing is saved until you start the import.

= Can someone other than an administrator use it? =
Shop managers can, unless you turn that off in Settings. The `wpeieWoo` capability from earlier versions still works for any role.

= Does the plugin connect to external services? =
Only for optional features you start yourself. See "External services" below.

== External services ==

This plugin can use WPFactory AI (https://ai.wpfactory.com), a service by WPFactory, to help with an import: match the file's columns, match its values (such as categories or stock statuses), explain the problems a check found, and write missing product text. It is paid with WPFactory AI credits. Nothing is sent until a site administrator connects the site with an email address and a 6-digit code sent to it. When connecting, the site address and that email address are sent.

After that, data is sent only when a user clicks an AI button: the column names and up to 3 sample rows, each cell cut to 60 characters; columns that look personal (email, phone, name, address) are sent as a description of their shape only. Value matching sends the distinct values of the columns being matched. Product text sends that product's own name, categories, attributes and existing text. WPFactory AI passes the request to its AI provider, Anthropic, to produce the answer, and keeps only numbers about each request (credits, time), never the text. Terms: https://wpfactory.com/terms-conditions/#wpfactory-ai Privacy: https://wpfactory.com/privacy-policy/#wpfactory-ai

The "Recommendations" page lists other WPFactory plugins from wpfactory.com. No personal data is sent. Terms: https://wpfactory.com/terms-conditions/ Privacy: https://wpfactory.com/privacy-policy/

== Screenshots ==

1. The start screen: recent imports, the sample file and what each screen does.
2. Matching your file's columns to product fields.
3. The check: what will be added, updated or skipped, and the rows with problems.
4. The result of an import, with failed rows to download.
5. Exporting products.

== Changelog ==

= 13.0.2 - 29/12/2026 =
* Fix - Field names show on the column matching screen.
* Fix - The file is checked again after AI matches values.
* Fix - AI product text made only of placeholders is no longer saved.
* Fix - A saved matching applies its columns when you pick it.
* Fix - Numbers such as 1,234 are read as one thousand two hundred thirty-four when your store uses a dot for decimals.
* Fix - Dates such as 25/12/2026 are read day first.
* Fix - SEO variables such as %%category%% are kept.
* Fix - An unknown shipping class no longer clears the product's class; the check warns about it.
* Fix - An image cell with only a file name is reported in the check.
* Fix - Columns such as Description or Shipping get sample values for AI matching.
* Fix - Failed rows of an XML import download with their cells.
* Fix - Old links to the Delete products tab open the import screen.

= 13.0.0 - 22/12/2026 =
* New - New screens: a start screen, an import in four steps (file, columns, check, import), export, categories, history and settings. Works on phones.
* New - Every file is checked before anything is saved; the rows with problems are listed and written back into the sheet.
* New - Imports run in the background and keep going after the tab is closed.
* New - Choose per import: add, update or both, and match products by SKU, ID or name.
* New - Grouped and external products, attributes, featured and gallery images by URL.
* New - .csv, .xls and .ods files besides .xlsx.
* New - Export products with the same columns as the import, as .xlsx or .csv, built in the background.
* New - Import history with the result of each row and failed rows to download.
* New - Shop managers can use the plugin (a setting turns it off; stores upgrading from 12.x keep it off).
* Fix - An update changes only the columns in the file: drafts are no longer published and slugs, short descriptions and authors stay.
* Fix - A page or post with the same title is never turned into a product or changed.
* Fix - A product on sale stays on sale when only its regular price is updated.
* Fix - Uploaded files are no longer stored in the plugin folder, where anyone could download them; they are kept in a protected folder and deleted after the import. Old files are removed on update.
* Fix - Product HTML descriptions keep their formatting.
* Dev - Products are saved through WooCommerce, so its hooks, price lookup table and stock statuses stay correct.
* Dev - The old import, export and categories screens, the deactivation survey and the discount signup were removed.
* Tested up to: 7.2.

= 12.2.0 - 10/12/2026 =
* Fix - Export now includes all product types (removed the simple-product-only restriction, which was a locked Pro feature).
* Dev - Consolidated all Composer dependencies (PhpSpreadsheet and its dependencies) into the root vendor/ folder, managed by a single composer.json.
* Dev - Namespaced every bundled third-party library under the WPFactory\PEIE\Vendor\ prefix to prevent conflicts with other plugins loading the same libraries, and prefixed the deactivation-survey library identifiers.
* Dev - Prefixed the plugin's script and style handles (`wpfactory-peie-*`) to avoid collisions with other plugins.
* Dev - Prefixed the deactivation-survey filter hooks (`wpfactory_peie_vendor_codecabin_*`) to avoid collisions with other plugins.
* Tested up to: 7.2.

= 12.1.9 - 01/12/2026 =
* Fix - Category importer now imports into any product taxonomy selected in the dropdown (removed the Pro-only taxonomy restriction and now honors the selected taxonomy).
* Fix - Removed the raw `<style>` allowance from the extensions popup HTML sanitization.
* Fix - Added nonce and capability checks to the notification-dismiss and rating-dismiss AJAX handlers (and removed their unauthenticated `nopriv` registrations).
* Fix - Updated the WPFactory Cross-Selling library to v1.2.3.
* Dev - Excluded unused PhpSpreadsheet components (chart renderers, sample helpers, legacy XLS/OLE reader/writer) and vendor dev files from the plugin package.
* Dev - Renamed the internal "premium" CSS class to "woopei-locked" for locked Pro-feature placeholders.
* Dev - Removed unused code and assets.

= 12.1.8 - 25/11/2026 =
* Dev - Code cleanup and improvements.

= 12.1.7 - 23/11/2026 =
* Dev - Code refactoring.
* Fix - Added `Requires PHP: 8.1` to the plugin header to match the bundled dependencies.
* Fix - Documented the external services (extend-wp.com and wpfactory.com) in a dedicated "External services" section with terms and privacy policy links.
* Fix - Added direct-file-access guards to the generated Composer autoloader files under Classes/ and removed dev/tooling files from the vendored dependency tree.
* Fix - Prefixed the export and category-import classes and scoped admin assets to the plugin screen.
* Fix - The `wpeieWoo` capability is now added on `admin_init` with a guard, preventing a fatal error when the administrator role is unavailable.
* Fix - Import no longer raises "Undefined array key" notices when optional columns are left unmapped.

= 12.1.6 - 23/11/2026 =
* WC tested up to: 11.3.
* Dev - WPFactory Admin Menu - Library updated (to v1.1.4).
* Dev - WPFactory Cross-Selling - Library updated (to v1.1.7).

= 7.0.6 - 29/10/2026 =
* Fix - Import loop now processes every data row of the Excel file (fixed off-by-one that skipped all rows after the first and never showed "Job Done").
* Dev - Bundled PhpSpreadsheet updated from 3.4.0 to 3.10.8 via Composer (dependency tree regenerated; unused markbaker function files dropped).
* Dev - Signup and deactivation feedback forms now submit through the site's own AJAX endpoint instead of the browser contacting extend-wp.com directly; external services documented in the FAQ.
* Dev - Outdated SheetJS xlsx.js (v0.8.8) replaced with SheetJS CE 0.20.3.
* Dev - Cleaned up plugin files to fix Plugin Check errors (hidden files, dev-only files, Word lock file and badly named files removed).
* Dev - Moved the PhpSpreadsheet "PHP Charting Libraries" reference to documentation/php-charting-libraries.txt.
* Dev - Sanitized and validated form inputs and added nonce verification across the import/export flows.
* Fix - File uploads now use wp_handle_upload() and the uploaded file is deleted after import.
* Fix - Categories import now handles empty parent cells and WP_Error responses without fatal errors; term hierarchy fixed for modern WordPress.
* Fix - Categories import now checks the uploaded file exists before processing.
* Fix - "More extensions" popup now shows a fallback message when the extend-wp.com API is unavailable.
* Dev - Enqueued scripts and styles now use the plugin version; removed redundant enqueue calls and the discouraged load_plugin_textdomain() call; minimum WordPress version raised to 5.9.
* Dev - Deactivation survey library now blocks direct file access.
* Fix - Import now requires a mapped TITLE column and skips rows with an empty TITLE cell instead of creating empty-title products.
* Dev - Import JS validation now requires the TITLE field only (SKU/Product-ID update references removed; update is by title only).
* Dev - Readme: removed the "along with their images" claim from the description and removed Free-supported fields from the Pro "FIELDS SUPPORTED" list.
* Tested up to: 7.1.
* WC tested up to: 11.2.

= 7.0.5 - 24/05/2026 =
* Tested up to: 7.0.
* WC tested up to: 10.7.

= 7.0.4 - 21/01/2026 =
* Fix - Fixed wrong totals on products import.
* WC tested up to: 10.4.
* Tested up to: 6.9.

= 7.0.3 - 13/10/2025 =
* WPFactory Admin Menu - Library updated (to v1.0.8).
* WPFactory Recommendations - Library updated (to v1.0.6).
* WC tested up to: 10.2.

= 7.0.2 - 10/06/2025 =
* Fix - Fix plugin icon.

= 7.0.1 - 06/06/2025 =
* Dev - Updated plugin icon and banner.

= 7.0.0 - 22/05/2025 =
* Fix - Translation loading fixed.
* Dev - Plugin settings moved to the "WPFactory" menu.
* Dev - "Recommendations" added.
* Dev - Code refactoring and cleanup.
* WC tested up to: 9.8.
* Tested up to: 6.8.

= 6.0 =
* PhpSpreadsheet updated to 3.4 version.

= 5.9 =
* Check woo compatibility.

= 5.8 =
* Rewrite import code to insert products in chunks and avoid any php memory limit.
* Compatibility woocommerce 8.7.

= 5.7 =
* Run js due to popup.

= 5.6 =
* Fix signup repeatedly showing.
* Check compatibility.

= 5.5 =
* Show signup only on plugin page.

= 5.4 =
* Fix dismiss note.
* Add product gallery  import and export functionality.

= 5.3 =
* Fix export issues.

= 5.2 =
* Add product Image import and export functionality.
* Fix export issues.

= 5.1 =
* Check wp compatibility.

= 5.0 =
* Check PHP 8.2 compatibility.

= 4.9 =
* Localization fix.

= 4.8 =
* Fix PHP 8.06 compatibility.

= 4.7 =
* Added feature to import product categories tree with excel.

= 4.6 =
* Extra check for wc_product return.

= 4.5 =
* Fixed set_sale price.

= 4.4 =
* Fix product import index based on meta - SKU on backend - update WooCommerce table wc_product_meta_lookup.

= 4.3 =
* Added feature for Automatching Excel Columns to Product Fields if Excel Label the same with product field.
* Fixed bug when importing Excel with empty Column.

= 4.2 =
* Compatibility checks, change descriptions.

= 4.1 =
* Remove Sale price by adding 0 to excel cell.
* Fix Setting stock to zero by adding 0 to excel cell.
* Fix updating prices and stock number with values less than zero ( 0 ).

= 4.0 =
* Replace PHPExcel Library with PHPSpreadsheet.

= 3.9 =
* Fixed export duplicates.

= 3.8 =
* Added capability for user other than admin to access - check compatibility.

= 3.7 =
* Add post status to import.

= 3.6 =
* Fixed compatibility with wp 5.5.

= 3.5 =
* Added option to import also parent product categories.

= 3.3 =
* Fixed php error on calculation/functions.php.
* Checked wooCommerce 3.7 compatibility.

= 3.2 =
* Changed export functionality - export directly to .xlsx.

= 3.1 =
* Export fix in chrome.
* Check WooCommerce compatibility 3.6.5.

= 3.0 =
* Export Simple Products to Excel for WooCommerce added.
* Bug fixes on import functionality.
* Wordpress 5.1 compatibility.

= 2.0 =
* Check Wordpress 5.0 compatibility.
* Check latest WooCommerce version compatibility.
* Added Features: Import Author id, import URL Slug, Virtual Product.

= 1.7 =
* Bug fix for decimal values on weight, prices etc.

= 1.6 =
* Short Description field - Excerpt support for import.

= 1.5 =
* Drag n Drop for Excel Files.

= 1.4 =
* If description column not selected, during update previous content will be preserved

= 1.3 =
* Properly refresh the view for price changes for products - delete product_transients.

= 1.2 =
* Functionality to add multiple categories or tags from one cell comma separated.
* Fix UI.
* Avoid css conflicts.

= 1.1 =
* Fix bug with empty excel columns.

= 1.0 =
* Initial release.

== Upgrade Notice ==

= 6.0 =
PHPSpreadsheet updated to 3.4 version.
