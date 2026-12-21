# Silverstripe Site Wide Search

[![Build Status](https://travis-ci.org/sunnysideup/silverstripe-site-wide-search.svg?branch=master)](https://travis-ci.org/sunnysideup/silverstripe-site-wide-search)
[![Scrutinizer Code Quality](https://scrutinizer-ci.com/g/sunnysideup/silverstripe-site-wide-search/badges/quality-score.png?b=master)](https://scrutinizer-ci.com/g/sunnysideup/silverstripe-site-wide-search/?branch=master)
[![codecov.io](https://codecov.io/github/sunnysideup/silverstripe-site-wide-search/coverage.svg?branch=master)](https://codecov.io/github/sunnysideup/silverstripe-site-wide-search?branch=master)

[![Latest Stable Version](https://poser.pugx.org/sunnysideup/site-wide-search/version)](https://packagist.org/packages/sunnysideup/site-wide-search)
[![License](https://poser.pugx.org/sunnysideup/site-wide-search/license)](https://packagist.org/packages/sunnysideup/site-wide-search)
[![Monthly Downloads](https://poser.pugx.org/sunnysideup/site-wide-search/d/monthly)](https://packagist.org/packages/sunnysideup/site-wide-search)

## TL;DR

Use one of these two links to see if it works for you:

- `dev/tasks/search-and-replace`
- `admin/find/`

If it does then you can build your own presentation layer using the API:

```php

//use statements need to be added !

$myLinks = Injector::inst()->get(SearchApi::class)
    ->setSearchTemplateName(MyQuickSearch::class)
    ->setBaseClass(DataObject::class)
    ->setExcludedClasses([MyMemberDetails::class])
    ->setExcludedFields(['SecretStuff'])
    // ->setIncludedClasses([MyOnlyThingWeCareAbout::class])
    // ->setIncludedFields(['Title'])
    ->setIsQuickSearch(false)
    ->setWords(['MyNiceWord', 'OtherWord'])
    ->getLinks();

```

OR

```php

$myLinks = Injector::inst()->get(SearchApi::class)
    ->setWords(['MyNiceWord', 'OtherWord'])
    ->getLinks();
```

### quick search field in the CMS menu

`client/dist/search.js` turns the label of the "Search" menu item into a search field. The item keeps the normal CMS menu markup (icon + label), so it has the same height, icon and colours as the other items, and collapses like them (clicking the icon then opens `admin/find`). Press `/` (when not typing in a field) or `Ctrl+K` / `Cmd+K` to jump to it. A small `/` hint shows in the field until it is focused or has text, and is hidden when the menu is collapsed. Styling is in `client/dist/search.css`.

### what to search (scope) and how deep (depth)

These are two separate choices, in the CMS (two option sets) and in the API:

```php
$myLinks = Injector::inst()->get(SearchApi::class)
    ->setScope(QuickSearchPage::class) // or 'all' for everything
    ->setDepth('full')                 // 'quick' (few fields) or 'full' (all fields)
    ->setWordsAsString('hello')
    ->getLinks();
```

- Scope `all`: everything. Depth `quick` searches indexed fields only, `full` searches all fields.
- Scope is a quick search class: only the classes it names. Depth `quick` searches only the fields from its `getFieldsToSearch()` (and `getIncludedClassFieldCombos()`), `full` searches all fields of those classes.
- `setQuickSearchType('all' | 'limited' | MyQuickSearch::class)` still works as before.
- `QuickSearchElementalBlock` ("Content Blocks (Elements)") is only offered if `silverstripe-elemental` is installed.
- A record with no view link or thumbnail of its own only borrows one from a related record if it has exactly one `has_one` / `belongs_to` relation (e.g. a block belonging to a page). `has_many` / `many_many` relations are never followed for these, as that would be guessing. CMS edit links are unchanged.
- Members only get a CMS edit link, never a view link or thumbnail (otherwise they would borrow one from a related record). Change this with `Sunnysideup\SiteWideSearch\Helpers\FindEditableObjects.classes_edit_link_only`.
- `setMatchWholeWords(true)` (CMS: "Match whole words only", under the "Matching options" toggle, which is closed by default): "ear" will not find "earwax". The database finds candidates, then whole words are checked in PHP (case-insensitive, HTML tags count as word breaks). Also applies to search and replace.
- Replace is only run on a POST request (CMS: the "Find and replace" button, which only shows when "Run replace" is ticked, sits apart from "Find" and asks "are you sure?" first) with a valid CSRF token. Records of the classes in `SearchApi.never_replace_classes` (default: `Member`) are searched but never changed by a replace.

### creating your own searches:

Also consider:

```yml
---
Name: app-search-quick
After:
  - site-wide-search
---
Sunnysideup\SiteWideSearch\Admin\SearchAdmin:
  default_quick_search_type: Website\App\QuickSearches\MyQuickSearch # what to search, or 'all'
  default_search_depth: quick # or full
```

And then create your own quick search class:

```php
<?php
namespace Website\App\QuickSearches;


use Website\App\MyDataObject;
use SilverStripe\Core\ClassInfo;
use Sunnysideup\SiteWideSearch\QuickSearches\QuickSearchBaseClass;

class QuickSearchPage extends QuickSearchBaseClass
{
    public function getTitle(): string
    {
        return 'Pages';
    }
    public function getClassesToSearch(): array
    {
        return ClassInfo::subclassesFor(MyDataObject::class, false);
    }
    public function getFieldsToSearch(): array
    {
        return [
            'Title',
            'URLSegment',
            'MenuTitle',
        ];
    }

}

```

Here is another example:

```php
<?php
namespace Website\App\QuickSearches;


use Sunnysideup\SiteWideSearch\QuickSearches\QuickSearchBaseClass;

class QuickSearchOrder extends QuickSearchBaseClass
{
    public function getTitle(): string
    {
        return 'Orders ';
    }
    public function getClassesToSearch(): array
    {
        return [
            Order::class,
        ];
    }
    public function getFieldsToSearch(): array
    {
        return [
            'ID',
        ];

    }

    public function getIncludedClassFieldCombos(): array
    {
        return [
            Order::class => [
                'Member.Email' => 'Varchar',
            ],
        ];
    }

    public function getSortOverride(): array
    {
        return [
            'ID' => 'DESC',
        ];

    }
}
```

## Requirements

See [composer.json](composer.json) for details

### Suggested Modules

See [composer.json](composer.json) for details

## Installation

```
composer require sunnysideup/site-wide-search
```

### Configuration

In the `_config` folder you will find the `site-wide-search.yml.example`
file that shows options for the configuration of this module.

We recommend that you:

1. copy these `site-wide-search.yml.example` files into your
   `mysite/_config` folder (where available - otherwise search for `private static $` in the module to see what can be configured)
2. remove the .example extension,
3. delete the lines you do not care about, and
4. adjust the configurations that you would like to use.

## Contributing

We welcome any contributions. See [CONTRIBUTING.md](CONTRIBUTING.md) for more details.

## Paid assistance

You can pay us to create an improved / adapted version of this module for your own projects. Please contact us if you like to find out more: [www.sunnysideup.co.nz](http://www.sunnysideup.co.nz). For exmaple, we can write tests for this module.

## Author

Sunny Side Up Ltd.

## Care to see more modules?

To find other modules, please visit [ssmods.com](http://ssmods.com/).
