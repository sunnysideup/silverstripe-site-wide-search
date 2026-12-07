# Breaking changes: 5 -> main

Compared: `5` (13fce2b) -> `main` (02b0643), generated 2026-12-07.

## Summary

The `main` branch targets Silverstripe 6 only (`silverstripe/recipe-core ^6.0`), drops support for Silverstripe 4 and 5, and turns the search build task into a Symfony console command. The replace action in the CMS now also requires a CSRF token.

## Breaking changes

### PHP

- `Sunnysideup\SiteWideSearch\Tasks\SiteWideSearch` was rewritten as a CLI-style task:
  - `run($request)` is replaced by `execute(InputInterface, PolyOutput): int`. Any code calling or overriding `run()` will break.
  - The web form (find / replace / debug inputs) and HTML output are gone. Input now comes from CLI options `--word` (`-w`, required), `--replace` (`-r`) and `--debug` (`-d`). Running without `--word` now fails with an error.
  - The URL segment config `segment` (`/dev/tasks/search-and-replace`) is removed. The task now uses `$commandName = 'search-and-replace'`, so run it as `sake tasks:search-and-replace --word=...`.
  - The `$enabled = false` property is removed. Review whether the task is now enabled in your environment.
  - `$title` is now typed `protected string`, and `$description` is `protected static string`. Subclasses that redeclare them untyped will break.
  - Output format changed to plain console text (`[CMS]` / `[No CMS]` plus the link) instead of HTML links.
- `SearchAdmin`: the replace action only runs if a valid CSRF token is present (`SecurityToken::inst()->checkRequest()`). Replace requests without a token (for example, hand-built or bookmarked URLs) will silently not replace anything. Submit through the CMS form.
- `SearchAdmin::workOutString()` now casts the value to string. Non-string input is coerced rather than causing errors.
- `Cache::getCacheValues()` now unserializes with `allowed_classes => false` and returns `[]` if the result is not an array. Cached objects are no longer restored. Only plain arrays work.
- Class constants `FindClassesAndFields::CACHE_NAME` / `BASIC_FIELDS` and `FindEditableObjects::CACHE_NAME` are now typed (`const string` / `const array`). Subclasses that redeclare them untyped will break. PHP 8.3+ is required.
- `FindClassesAndFields`: indexed field detection now stores the field name as the value, instead of `$dbFields[$key]`. Results for composite index lookups may differ.
- Public API types now use the Silverstripe 6 namespaces. `ArrayList` is `SilverStripe\Model\List\ArrayList` and `ArrayData` is `SilverStripe\Model\ArrayData`. Code that checks `instanceof` on the results of `SearchApi` or `SearchAdmin`, or that type-hints the old classes, needs to be updated. This follows the framework change.

### Composer

- `silverstripe/recipe-core` is now `^6.0` (was `^4.0 || ^5.0`). Silverstripe 4 and 5 sites can no longer install this branch.
- `silverstripe/framework` `^6.3.10` is added as a direct requirement.
- `sunnysideup/cms_edit_link_field` changed from `5.x-dev` to `dev-main`. Make sure your minimum-stability and other constraints allow this.
