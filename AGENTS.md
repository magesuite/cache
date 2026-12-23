# MageSuite_Cache

## Overview

- Module: `MageSuite_Cache`
- Namespace: `MageSuite\Cache`
- Package: `creativestyle/magesuite-cache`
- GitLab repo: `magesuite/cache`
- Project: reusable MageSuite module
- Depends on (none declared in `etc/module.xml`):
  - `Magento_Backend`, `Magento_Ui`: admin form on the Cache Management page, cleanup log grid
  - `Magento_CacheInvalidate`: Varnish purge of the `search_ajax_suggest` tag
  - `Magento_Search`: the plugin on the search suggest controller
  - `Magento_Inventory`, `Magento_InventoryCache`, `Magento_Catalog`: the configurable cache flush plugin
- Admin config: Advanced > System, groups `system/cache_cleanup_debugger` (Cache Cleanup Debugger) and `system/cache` (Entity Layout Handles); the latter retains config path `product_performance/cache/enable_layout_handle_for_entity`
- ACL: none of its own; both admin controllers use `Magento_Backend::cache`
- Config reader: `Helper/Configuration.php`
- Used by: `creativestyle/magesuite-reindex-and-cache-clear-notification` requires this package in `composer.json` (no code reference found)

## Summary

Tooling around Magento's cache: flushing the cache by tag from the CLI (`cache:clean:tag`) or from the admin Cache Management page by tag or by page URL, and an optional cache cleanup debugger that logs every cache clean, tag registration, type clean and flush with a deduplicated stack trace into the database, shown in an admin grid. It also lets admins drop entity-specific layout handles (`*_id_{ID}`) to reduce layout cache entries in Redis, and adds a Varnish-only "Search Ajax Suggest" cache type that tags and purges search suggest responses.

## Features

### 1. Clear cache by tag or URL (CLI and admin)

- Entry: `Console/Command/ClearCacheByTag.php` (`cache:clean:tag <tag>`, `CommandList` in `etc/di.xml`); admin form `Block/Adminhtml/Cache/Form.php` in `view/adminhtml/layout/adminhtml_cache_index.xml` posting to `Controller/Adminhtml/Cache/Clear.php` (route `cache_clear/cache/clear`, `etc/adminhtml/routes.xml`)
- Logic:
  - `Service/CacheCleaner.php` cleans the Magento cache by tags, registers the tags in `CacheContext` and dispatches `clean_cache_by_tags`, which makes the FPC/Varnish purge them too
  - admin `tag` may hold several comma-separated tags; `url` becomes the tag `md5(normalized URL)`
  - URL tag: `Block/CacheUrl.php` is added to `content` on every frontend page (`view/frontend/layout/default.xml`) and returns `md5()` of the current URL as its identity, so each FPC page carries that tag
  - `Helper/Url::normalize()` drops query string, scheme and trailing slash; both sides must use it or the hashes differ
- Gotchas:
  - `CacheUrl` uses `ORIGINAL_URI` (set by some web server setups) before the request URI; a mismatch with what admins enter makes URL flushing silently do nothing
  - the admin form has no `method`, so it submits as GET; `Clear` is an `HttpGetActionInterface` action that changes state

### 2. Cache cleanup debugger

- Why: find which code clears Redis/FPC cache too often
- Entry:
  - `Plugin/Framework/App/Cache/LogTagsCleanup.php` after `\Magento\Framework\App\Cache::clean()` (global)
  - `Plugin/Framework/App/Cache/LogTypeCleanup.php` after `TypeListInterface::cleanType()` (global)
  - `Plugin/Indexer/CacheContextPlugin/LogEntityRegistration.php` after `CacheContext::registerEntities()` / `registerTags()` (global)
  - observers: `Observer/LogFullPageCacheCleanup.php` on `clean_cache_by_tags` (global); `LogFlushStorage` on `adminhtml_cache_flush_all`, `LogFlushSystem` on `adminhtml_cache_flush_system` (adminhtml)
  - grid: `Controller/Adminhtml/Cache/Listing.php` (`cache_clear/cache/listing`, linked from the Cache Management page), UI component `cache_cleanup_log_listing`, quick filter buttons (MGS-5036)
  - cron `clean_cache_clear_logs` (`Cron/LogsCleanup.php`, daily 00:25)
- Config: `system/cache_cleanup_debugger/is_logging_enabled` (default `0`), `logging_retention_period` (days, default `3`)
- DB: `cache_cleanup_log` (`context` JSON, `executed_at`, `stacktrace_id`), `cache_cleanup_log_stacktrace` (`stacktrace`, md5 `hash`)
- Logic:
  - context holds URL or CLI command, admin user name, tags (in batches of 1000 per row), cache type or flush kind; the grid labels rows TAG REGISTRATION, VARNISH or REDIS
  - stack traces are stored once per md5 hash, without call arguments so identical paths deduplicate
  - a `clean()` with no tags is logged with `empty_tags` (it clears the whole cache; IPET-1794, cache cleared too often)
  - logging is skipped while the tables do not exist (`ResourceModel/CleanupLog::canSaveLog()`), so it is safe during setup
- Gotchas:
  - the quick filter phrases `cat_p"`, `cat_c"`, `cat_b"` end with a quote on purpose: they match the JSON-encoded general tag, not `cat_p_<id>`
  - each log write is an extra insert inside every cache clean; keep logging off in production except while debugging
  - the system.xml comment mentions `var/log/cache_cleanup.log`; logs go only to the database

### 3. Block cache tags preview

- Entry: `Plugin/Framework/View/Layout/DisplayCacheTagsPerBlock.php` after `\Magento\Framework\View\Layout::getOutput()` (global)
- Config: `system/cache_cleanup_debugger/is_block_tags_preview_enabled`, default `0`
- Logic:
  - with the request param `show_block_identities` set, prepends an HTML comment listing every `IdentityInterface` block and its identities

### 4. Disable entity-specific layout handles (MGS-5376)

- Why: handles like `catalog_product_view_id_{ID}` create a separate layout cache entry per entity and fill Redis
- Entry: `Plugin/Framework/View/Result/Page/RemoveEntityCache.php`, around `\Magento\Framework\View\Result\Page::addPageLayoutHandles()`, `etc/frontend/di.xml`, sortOrder 10
- Config: `product_performance/cache/enable_layout_handle_for_entity`, default `1` in `config.xml` (handles enabled); set to `0` to remove entity-specific handles
- Logic:
  - calls with `$entitySpecific = true` are skipped completely, including their base handle; type and attribute set handles stay
- Gotchas:
  - layout files bound to an entity ID or SKU (`catalog_product_view_id_*`, `catalog_product_view_sku_*`, `catalog_category_view_id_*`, `cms_page_view_id_*`) apply by default; setting the option to No prevents them from applying
  - the ticket asked to keep handles matching `widget_instance_page` paths; the code does not

### 5. Search Ajax Suggest cache type (IPET-2230)

- Why: search suggest results stayed stale after product changes, because Varnish kept serving them
- Entry: cache type `search_ajax_suggest` (`etc/cache.xml`, `Model/Cache/Type/SearchAjaxSuggest.php`); `Plugin/Magento/Search/Controller/Ajax/Suggest/AddCacheTagToResponse.php` after `Suggest::execute()` (`etc/frontend/di.xml`, sortOrder 10); observer `PurgeSearchAjaxSuggestAfterFlushSystem` on `adminhtml_cache_flush_system`
- Logic:
  - the suggest response gets `X-Magento-Tags: search_ajax_suggest`
  - refreshing the cache type or "Flush Magento Cache" sends a Varnish purge for that tag (`Service/CacheCleanSearchAjaxSuggest.php`); errors are logged, not thrown
  - the type stores nothing in Magento's own cache; it exists only for the purge

### 6. Flush configurable parents after source item reindex (KRG-1751)

- Why: a configurable PDP kept showing a sold-out variant as available
- Entry: `Plugin/InventoryCache/Plugin/InventoryIndexer/Indexer/SourceItem/Strategy/Sync/CacheFlush/CacheFlushForConfigurableProducts.php`, after-plugin on a Magento plugin class (`etc/di.xml`, global)
- Logic:
  - resolves parent IDs from `catalog_product_super_link` for the saved source items and flushes their product cache tags
- Gotchas:
  - the target class `\Magento\InventoryCache\Plugin\InventoryIndexer\Indexer\SourceItem\Strategy\Sync\CacheFlush` does not exist in the installed Magento 2.4.9 (`module-inventory-cache` now has only Stock-level plugins), so this plugin never runs
  - it joins `super_link.product_id` on the product link field and passes `parent_id` as entity IDs; on Adobe Commerce both are `row_id`-based, so the IDs would be wrong there

## Dead code

- `Plugin/.../CacheFlushForConfigurableProducts.php`: its target class is missing in Magento 2.4.9 (see feature 6)
- `Api/Data/CleanupLogInterface.php`: empty marker interface

## Known inaccuracies

- `etc/module.xml` declares no `<sequence>` despite the dependencies listed above
- system.xml comment for "Enable Logging" names a log file that is never written
- `db_schema.xml` comments the `context` column as "Access Token"
- `Model/Command/CleanLogs.php` uses the adapter's `getTableName()`, which does not add a table prefix

## Tests

- `Test/Integration/Console/Command/ClearCacheByTagTest.php`: `cache:clean:tag` removes only the entries with the tag
- `vendor/bin/phing tests:integration -Dfolder=vendor/creativestyle/magesuite-cache/Test/` (run as in `mgs-cli`)
- Not covered: debugger logging, URL flushing, entity handle removal, search suggest purge
