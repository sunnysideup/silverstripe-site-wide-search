<?php

namespace Sunnysideup\SiteWideSearch\Api;

use SilverStripe\UserForms\Model\Submission\SubmittedFormField;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Model\ArrayData;
use SilverStripe\Control\Director;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Convert;
use SilverStripe\Security\Member;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Extensible;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\ORM\FieldType\DBField;
use SilverStripe\Security\LoginAttempt;
use SilverStripe\Security\MemberPassword;
use SilverStripe\Security\RememberLoginHash;
use SilverStripe\SessionManager\Models\LoginSession;
use SilverStripe\Versioned\ChangeSet;
use SilverStripe\Versioned\ChangeSetItem;
use SilverStripe\Versioned\Versioned;
use Sunnysideup\SiteWideSearch\Helpers\FindClassesAndFields;
use Sunnysideup\SiteWideSearch\Helpers\FindEditableObjects;

class SearchApi
{
    use Extensible;
    use Configurable;
    use Injectable;

    protected $debug = false;

    protected $showReplacements = false;

    protected $isQuickSearch = false;

    protected $dryRunForReplacement = false;

    protected $searchWholePhrase = false;

    protected $bypassCanMethods = false;

    protected $baseClass = DataObject::class;

    /**
     * Class name of the active scope, empty for everything.
     */
    protected $quickSearchType = '';

    protected $scopeObject;

    /**
     * True if full depth was explicitly asked for (setDepth('full')).
     * Then a scope no longer limits the fields, only the classes.
     */
    protected $scopeFullDepth = false;

    /**
     * Only match whole words (ear does not match earwax).
     */
    protected $matchWholeWords = false;

    protected $excludedClasses = [];

    protected $excludedClassesWithSubClassess = [];

    protected $includedClasses = [];

    protected $includedClassesWithSubClassess = [];

    protected $excludedFields = [];

    protected $includedFields = [];

    protected $includedClassFieldCombos = [];

    protected $defaultLists = [];

    protected $sortOverride;

    protected $words = [];

    protected $replace = '';

    private $objects = [];

    private static $limit_of_count_per_data_object = 999;

    private static $hours_back_for_recent = 48;

    private static $limit_per_class_for_recent = 5;

    private static $default_exclude_classes = [
        MemberPassword::class,
        LoginAttempt::class,
        ChangeSet::class,
        ChangeSetItem::class,
        RememberLoginHash::class,
        LoginSession::class,
        SubmittedFormField::class,
    ];

    private static $default_exclude_fields = [
        'ClassName',
        'LastEdited',
        'Created',
        'ID',
        'CanViewType',
        'CanEditType',
    ];

    private static $default_include_classes = [];

    private static $default_include_fields = [];

    private static $default_include_class_field_combos = [];

    private static $default_lists = [];

    public function setDebug(bool $b): SearchApi
    {
        $this->debug = $b;

        return $this;
    }

    public function setShowReplacements(bool $b): SearchApi
    {
        $this->showReplacements = $b;

        return $this;
    }

    protected function getCache()
    {
        return FindClassesAndFields::inst($this->baseClass);
    }

    /**
     * Legacy combined setter. Prefer setScope() + setDepth().
     *
     * - 'all': everything, full depth
     * - 'limited': everything, quick depth
     * - a QuickSearchBaseClass: that scope (depth is left as it is)
     */
    public function setQuickSearchType(string $nameOrType): SearchApi
    {
        if ($nameOrType === 'all') {
            $this->setScope('all')->setIsQuickSearch(false);
        } elseif ($nameOrType === 'limited') {
            $this->setScope('all')->setIsQuickSearch(true);
        } else {
            $this->setScope($nameOrType);
        }

        return $this;
    }

    /**
     * WHAT to search: 'all' (everything) or a QuickSearchBaseClass
     * that defines the classes (and lists, sorting) to search.
     * Independent of depth, see setDepth().
     */
    public function setScope(string $nameOrClass): SearchApi
    {
        if ($nameOrClass === 'all' || $nameOrClass === '') {
            $this->quickSearchType = '';
            $this->scopeObject = null;
        } elseif (class_exists($nameOrClass)) {
            $this->quickSearchType = $nameOrClass;
            $this->scopeObject = Injector::inst()->get($nameOrClass);
            $object = $this->scopeObject;
            $this->setIncludedClasses($object->getClassesToSearch());
            $this->setIncludedFields($object->getFieldsToSearch());
            $this->setIncludedClassFieldCombos($object->getIncludedClassFieldCombos());
            $this->setDefaultLists($object->getDefaultLists());
            $this->setSortOverride($object->getSortOverride());
        } else {
            user_error('Scope must be either "all" or a defined quick search class. Provided was: ' . $nameOrClass);
        }

        return $this;
    }

    /**
     * HOW deep to search: 'quick' (few fields) or 'full' (all fields).
     * With a scope, quick means the scope's own fields;
     * without a scope, quick means indexed fields only.
     */
    public function setDepth(string $depth): SearchApi
    {
        if (! in_array($depth, ['quick', 'full'], true)) {
            user_error('Depth must be "quick" or "full". Provided was: ' . $depth);
        }

        $this->setIsQuickSearch($depth === 'quick');
        $this->scopeFullDepth = $depth === 'full';

        return $this;
    }

    /**
     * If true, only whole words match: "ear" does not match "earwax".
     * Case-insensitive; the words around it can be punctuation, spaces or tags.
     */
    public function setMatchWholeWords(bool $b): SearchApi
    {
        $this->matchWholeWords = $b;

        return $this;
    }

    public function setIsQuickSearch(bool $b): SearchApi
    {
        $this->isQuickSearch = $b;

        return $this;
    }

    public function setDryRunForReplacement(bool $b): SearchApi
    {
        $this->dryRunForReplacement = $b;

        return $this;
    }

    public function setSearchWholePhrase(bool $b): SearchApi
    {
        $this->searchWholePhrase = $b;

        return $this;
    }

    public function setBypassCanMethods(bool $b): SearchApi
    {
        if (! Director::is_cli()) {
            user_error('setBypassCanMethods() is only available in CLI mode. Use with caution as it will bypass all canView() and canEdit() checks.', E_USER_WARNING);
        } else {
            $this->bypassCanMethods = $b;
        }

        return $this;
    }

    public function setBaseClass(string $class): SearchApi
    {
        if (class_exists($class)) {
            $this->baseClass = $class;
        }

        return $this;
    }

    public function setExcludedClasses(array $a): SearchApi
    {
        $this->excludedClasses = $a;

        return $this;
    }

    public function setIncludedClasses(array $a): SearchApi
    {
        $this->includedClasses = $a;
        return $this;
    }

    public function setExcludedFields(array $a): SearchApi
    {
        $this->excludedFields = $a;

        return $this;
    }

    public function setIncludedFields(array $a): SearchApi
    {
        $this->includedFields = $a;

        return $this;
    }

    public function setIncludedClassFieldCombos(array $a): SearchApi
    {
        $this->includedClassFieldCombos = $a;

        return $this;
    }

    public function setDefaultLists(array $a): SearchApi
    {
        $this->defaultLists = $a;

        return $this;
    }

    public function setSortOverride(?array $a = null): SearchApi
    {
        $this->sortOverride = $a;

        return $this;
    }

    public function setWordsAsString(string $s): SearchApi
    {
        $s = $this->securityCheckInput($s);
        $this->words = explode(' ', $s);

        return $this;
    }

    // public function __construct()
    // {
    //     Environment::increaseTimeLimitTo(300);
    //     Environment::setMemoryLimitMax(-1);
    //     Environment::increaseMemoryLimitTo(-1);
    // }

    protected string $cacheHasBeenBuilt = '';

    public function buildCache(?string $word = ''): SearchApi
    {
        if ($this->cacheHasBeenBuilt !== $word) {
            $this->getLinksInner($word);
            $this->cacheHasBeenBuilt = $word;
        }

        return $this;
    }

    public function getLinks(?string $word = '', ?string $type = ''): ArrayList
    {
        return $this->getLinksInner($word, $type);
    }

    protected function getLinksInner(?string $word = '', ?string $type = ''): ArrayList
    {
        $this->initCache();

        //always do first ...
        $matches = $this->getMatches($word, $type);

        $list = $this->turnMatchesIntoList($matches);

        $this->saveCache();
        return $list;
    }

    public function doReplacementURL(string $word, string $replace): int
    {
        return $this->doReplacement($word, $replace, 'url');
    }

    public function doReplacement(string $word, string $replace, ?string $type = ''): int
    {
        $count = 0;
        $dryRunNote = $this->dryRunForReplacement ? ' (DRY RUN) ' : '';
        if ($word !== '' && $word !== '0') {
            $this->buildCache($word);
            $replace = $this->securityCheckInput($replace);
            if (str_contains('://', $word)) {
                $type = 'url';
            }

            foreach ($this->objects as $item) {
                if ($this->isNeverReplaceClass($item)) {
                    continue;
                }

                if ($item->canEdit() || $this->bypassCanMethods) {
                    $className = $item->ClassName;
                    $fields = $this->getAllValidFields($className);
                    foreach ($fields as $field) {
                        if (! $item->{$field} || ! is_string($item->{$field})) {
                            continue;
                        }

                        if (!str_contains($item->{$field}, $word)) {
                            continue;
                        }

                        if (! $this->includeFieldTest($className, $field)) {
                            continue;
                        }

                        if ($type === 'url') {
                            $escapedFrom = preg_quote($word, '/');
                            // It replaces exact matches of $escapedFrom in $item->{$field} only if it is full word, followed by space, quote, ?, #, or end of string, preserving the slash if present.
                            $new = preg_replace_callback(
                                '/\b' . $escapedFrom . '(\/?)(?=[\s"\']|\?|#|$)/',
                                fn ($matches) => $replace . ($matches[1] ?? ''),
                                $item->{$field}
                            );
                        } elseif ($this->matchWholeWords) {
                            $new = preg_replace_callback(
                                $this->wholeWordPattern($word),
                                fn () => $replace,
                                $item->{$field}
                            ) ?? $item->{$field};
                        } else {
                            $new = str_replace($word, $replace, $item->{$field});
                        }

                        if ($new === $item->{$field}) {
                            continue;
                        }

                        ++$count;
                        if ($this->showReplacements) {
                            DB::alteration_message(
                                '.... .... ' . $dryRunNote .
                                    $item->ClassName . '.' . $item->ID .
                                    ' replace ' . Convert::raw2xml($word) . ' with ' . Convert::raw2xml($replace) .
                                    ' (' . $type . ') in field ' . $field,
                                'changed'
                            );
                        }

                        if ($this->dryRunForReplacement) {
                            continue;
                        }

                        $item->{$field} = $new;
                        $this->writeAndPublishIfAppropriate($item);
                    }
                } elseif ($this->showReplacements) {
                    DB::alteration_message('.... .... ' . $item->ClassName . '.' . $item->ID . ' cannot be edited, so no replacement done', 'deleted');
                }
            }
        }

        return $count;
    }

    /**
     * Records of these classes (and subclasses) are searched but never changed by a replacement.
     */
    private static array $never_replace_classes = [
        Member::class,
    ];

    protected function isNeverReplaceClass($item): bool
    {
        foreach ((array) static::config()->get('never_replace_classes') as $class) {
            if ($item instanceof $class) {
                return true;
            }
        }

        return false;
    }

    protected function saveCache(): self
    {
        $this->getCache()->saveCache();

        return $this;
    }

    protected function initCache(): self
    {
        $this->getCache()->initCache();

        return $this;
    }

    protected function writeAndPublishIfAppropriate($item)
    {
        if ($item->hasExtension(Versioned::class)) {
            $myStage = Versioned::get_stage();
            Versioned::set_stage(Versioned::DRAFT);
            // is it on live and is live the same as draft
            $canBePublished = $item->isPublished() && ! $item->isModifiedOnDraft();
            $item->writeToStage(Versioned::DRAFT);
            if ($canBePublished) {
                $item->publishSingle();
            }

            Versioned::set_stage($myStage);
        } else {
            $item->write();
        }
    }

    protected function getMatches(?string $word = '', ?string $type = ''): array
    {
        $startInner = 0;
        $startOuter = 0;
        if ($this->debug) {
            $startOuter = microtime(true);
        }

        $this->workOutInclusionsAndExclusions();

        // important to do this first
        if ($word) {
            $this->setWordsAsString($word);
        }

        $this->workOutWordsForSearching();
        if ($this->debug) {
            DB::alteration_message('Words searched for ' . Convert::raw2xml(print_r($this->words, true)));
        }

        $array = [];

        if (count($this->words) > 0) {
            foreach ($this->getAllDataObjects() as $className) {
                if (! $this->includeClassTest($className)) {
                    continue;
                }

                $array[$className] = [];
                $fields = $this->getAllValidFields($className);
                $filterAny = [];
                $searchedFields = [];
                foreach ($fields as $field) {
                    if (! $this->includeFieldTest($className, $field)) {
                        continue;
                    }

                    $searchedFields[] = $field;
                    $filterAny[$field . ':PartialMatch'] = $this->words;
                    if ($this->debug) {
                        DB::alteration_message(' ... ... Searching in ' . $className . '.' . $field);
                    }
                }

                if ([] !== $filterAny) {
                    if ($this->debug) {
                        $startInner = microtime(true);
                        DB::alteration_message(' ... Filter: ' . implode(', ', array_keys($filterAny)));
                    }

                    $defaultList = $this->getDefaultList($className);
                    if ($defaultList === []) {
                        $array[$className] = $className::get();
                    }

                    $array[$className] = $array[$className]->filter(['ClassName' => $className]);
                    $array[$className] = $array[$className]
                        ->filterAny($filterAny)
                        ->limit($this->Config()->get('limit_of_count_per_data_object'))
                        ->columnUnique('ID');
                    if ($this->matchWholeWords) {
                        $array[$className] = $this->filterToWholeWordMatches(
                            $className,
                            $array[$className],
                            $searchedFields
                        );
                    }

                    if ($this->debug) {
                        $elaps = microtime(true) - $startInner;
                        DB::alteration_message('search for ' . $className . ' taken : ' . $elaps);
                    }
                }

                if ($this->debug) {
                    DB::alteration_message(' ... No fields in ' . $className);
                }
            }
        } else {
            $array = $this->getDefaultResults();
        }

        if ($this->debug) {
            $elaps = microtime(true) - $startOuter;
            DB::alteration_message('seconds taken find results: ' . $elaps);
        }

        return $array;
    }

    /**
     * The database does the partial match (LIKE) to find candidates,
     * then we keep only records where at least one searched word
     * is present as a whole word in at least one searched field.
     * Done in PHP so it works the same on every database.
     *
     * @return int[]
     */
    protected function filterToWholeWordMatches(string $className, array $ids, array $fields): array
    {
        if ($ids === []) {
            return [];
        }

        $keep = [];
        foreach ($className::get()->filter(['ID' => $ids, 'ClassName' => $className]) as $item) {
            foreach ($fields as $field) {
                $value = $item->relField($field);
                if (is_scalar($value) && $this->hasWholeWord((string) $value)) {
                    $keep[] = $item->ID;

                    break;
                }
            }
        }

        return $keep;
    }

    protected function hasWholeWord(string $text): bool
    {
        // tags become spaces, so <p>ear</p><p>wax</p> is not "earwax"
        $text = html_entity_decode(preg_replace('/<[^>]*>/', ' ', $text) ?? $text);
        foreach ($this->words as $word) {
            if (preg_match($this->wholeWordPattern((string) $word, 'i'), $text) === 1) {
                return true;
            }
        }

        return false;
    }

    protected function wholeWordPattern(string $word, string $modifiers = ''): string
    {
        return '/(?<![\p{L}\p{N}_])' . preg_quote($word, '/') . '(?![\p{L}\p{N}_])/u' . $modifiers;
    }

    protected function getDefaultResults(): array
    {
        $back = $this->config()->get('hours_back_for_recent') ?: 24;
        $limit = $this->Config()->get('limit_per_class_for_recent') ?: 5;
        $threshold = strtotime('-' . $back . ' hours', DBDatetime::now()->getTimestamp());
        if (! $threshold) {
            $threshold = time() - 86400;
        }

        $array = [];
        $classNames = $this->getAllDataObjects();
        foreach ($classNames as $className) {
            if ($this->includeClassTest($className)) {
                $array[$className] = $className::get()
                    ->filter('LastEdited:GreaterThan', date('Y-m-d H:i:s', $threshold))
                    ->sort(['LastEdited' => 'DESC'])
                    ->limit($limit)
                    ->column('ID');
            }
        }

        return $array;
    }

    /**
     * weeds out doubles
     */
    protected function turnArrayIntoObjects(array $matches, ?int $limit = 0): array
    {
        $start = 0;
        $fullListCheck = [];

        if (empty($this->objects)) {
            if ($limit === null || $limit === 0) {
                $limit = (int) $this->Config()->get('limit_of_count_per_data_object');
            }

            $this->objects = [];
            if ($this->debug) {
                DB::alteration_message('number of classes: ' . count($matches));
            }

            foreach ($matches as $className => $ids) {
                if ($this->debug) {
                    $start = microtime(true);
                    DB::alteration_message(' ... number of matches for : ' . $className . ': ' . count($ids));
                }

                if (count($ids) > 0) {
                    $className = (string) $className;
                    $items = $className::get()
                        ->filter(['ID' => $ids, 'ClassName' => $className])
                        ->limit($limit);
                    foreach ($items as $item) {
                        if (isset($fullListCheck[$item->ClassName][$item->ID])) {
                            continue;
                        }

                        if ($item->canView() || $this->bypassCanMethods) {
                            $fullListCheck[$item->ClassName][$item->ID] = true;
                            $this->objects[] = $item;
                        } else {
                            $fullListCheck[$item->ClassName][$item->ID] = false;
                        }
                    }
                }

                if ($this->debug) {
                    $elaps = microtime(true) - $start;
                    DB::alteration_message('seconds taken to find objects in: ' . $className . ': ' . $elaps);
                }
            }
        }

        return $this->objects;
    }

    protected function turnMatchesIntoList(array $matches): ArrayList
    {
        // helper
        //return values
        $list = ArrayList::create();
        $finder = Injector::inst()->get(FindEditableObjects::class);
        $finder->initCache(hash('sha256', serialize($this->excludedClassesWithSubClassess)))
            ->setExcludedClasses($this->excludedClassesWithSubClassess);

        $items = $this->turnArrayIntoObjects($matches);
        foreach ($items as $item) {
            if ($item->canView() || $this->bypassCanMethods) {
                $link = $finder->getLink($item);
                $cmsEditLink = trim($item->canEdit() ? $finder->getCMSEditLink($item) : '');
                $list->push(
                    ArrayData::create(
                        [
                            'HasLink' => (bool) $link,
                            'HasCMSEditLink' => (bool) $cmsEditLink,
                            'Link' => $link,
                            'CMSEditLink' => $cmsEditLink,
                            'ID' => $item->ID,
                            'LastEdited' => $item->LastEdited,
                            'Title' => $item->getTitle(),
                            'ClassName' => $item->ClassName,
                            'SingularName' => $item->i18n_singular_name(),
                            'SiteWideSearchSortValue' => $this->getSortValue($item),
                            'CMSThumbnail' => DBField::create_field('HTMLText', $finder->getCMSThumbnail($item)),
                        ]
                    )
                );
            }
        }

        $finder->saveCache();

        if (! empty($this->sortOverride)) {
            return $list->sort($this->sortOverride);
        }
        return $list->sort(['SiteWideSearchSortValue' => 'ASC']);
    }

    protected function getSortValue($item)
    {
        $className = $item->ClassName;
        $fields = $this->getAllValidFields($className);
        $fullWords = implode(' ', $this->words);

        $done = false;
        $score = 0;
        if ($fullWords !== '' && $fullWords !== '0') {
            $fieldValues = [];
            $fieldValuesAll = '';
            foreach ($fields as $field) {
                $fieldValues[$field] = strtolower(strip_tags((string) $item->{$field}));
            }

            $fieldValuesAll = implode(' ', $fieldValues);
            $testWords = array_merge(
                [$fullWords],
                $this->words
            );
            $testWords = array_unique($testWords);
            foreach ($testWords as $wordKey => $word) {
                //match a exact field to full words / one word
                $fullWords = ! (bool) $wordKey;
                if (false === $done) {
                    $count = 0;
                    foreach ($fieldValues as $fieldValue) {
                        ++$count;
                        if ($fieldValue === $word) {
                            $score += (int) $wordKey + $count;
                            $done = true;

                            break;
                        }
                    }
                }

                // the full string / any of the words are present?
                if (false === $done) {
                    $pos = strpos($fieldValuesAll, (string) $word);
                    if (false !== $pos) {
                        $score += (($pos + 1) / strlen((string) $word)) * 1000;
                        $done = true;
                    }
                }

                // all individual words are present
                if (false === $done && $fullWords) {
                    $score += 1000;
                    $allMatch = true;
                    foreach ($this->words as $tmpWord) {
                        $pos = strpos($fieldValuesAll, (string) $tmpWord);
                        if (false === $pos) {
                            $allMatch = false;

                            break;
                        }
                    }

                    if ($allMatch) {
                        $done = true;
                    }
                }
            }
        }

        //the older the item, the higher the scoare
        //1104622247 = 1 jan 2005
        return $score + (1 / (strtotime((string) $item->LastEdited) - 1104537600));
    }

    protected function workOutInclusionsAndExclusions()
    {
        $this->excludedClasses = array_unique(
            array_merge(
                $this->Config()->get('default_exclude_classes'),
                $this->excludedClasses
            )
        );
        $this->excludedClassesWithSubClassess = $this->includeSubClasses($this->excludedClasses);
        $this->includedClasses = array_unique(
            array_merge(
                $this->Config()->get('default_include_classes'),
                $this->includedClasses
            )
        );
        $this->includedClassesWithSubClassess = $this->includeSubClasses($this->includedClasses);
        $this->excludedFields = array_unique(
            array_merge(
                $this->Config()->get('default_exclude_fields'),
                $this->excludedFields
            )
        );

        $this->includedFields = array_unique(
            array_merge(
                $this->Config()->get('default_include_fields'),
                $this->includedFields
            )
        );
        $this->includedClassFieldCombos = array_unique(
            array_merge(
                $this->Config()->get('default_include_class_field_combos'),
                $this->includedClassFieldCombos
            )
        );
        $this->defaultLists = array_unique(
            array_merge(
                $this->Config()->get('default_lists'),
                $this->defaultLists
            )
        );
    }

    protected function workOutWordsForSearching()
    {
        if ($this->searchWholePhrase) {
            $this->words = [implode(' ', $this->words)];
        }

        if (count($this->words) === 0) {
            user_error('No word has been provided');
        }

        $this->words = array_map(trim(...), $this->words);
        $this->words = array_map(strtolower(...), $this->words);
        $this->words = array_unique($this->words);
        $this->words = array_filter($this->words);
    }

    protected function getAllDataObjects(): array
    {
        return $this->getCache()->getAllDataObjects();
    }

    protected function getAllValidFields(string $className): array
    {
        // quick search within a scope: only the fields the scope asks for
        if ($this->scopeObject && ! $this->scopeFullDepth && $this->includedFields !== []) {
            $fields = $this->getCache()->getAllValidFields($className, false, $this->includedFields, $this->includedClassFieldCombos);
            $combos = $this->includedClassFieldCombos[$className] ?? [];

            return array_values(
                array_filter(
                    $fields,
                    fn ($field) => in_array($field, $this->includedFields, true) || in_array($field, $combos, true)
                )
            );
        }

        return $this->getCache()->getAllValidFields($className, $this->isQuickSearch, $this->includedFields, $this->includedClassFieldCombos);
    }

    protected function includeClassTest(string $className): bool
    {
        if (count($this->includedClassesWithSubClassess) && ! in_array($className, $this->includedClassesWithSubClassess, true)) {
            if ($this->debug) {
                DB::alteration_message(' ... Skipping as not included ' . $className);
            }

            return false;
        }

        if (count($this->excludedClassesWithSubClassess) && in_array($className, $this->excludedClassesWithSubClassess, true)) {
            if ($this->debug) {
                DB::alteration_message(' ... Skipping as excluded ' . $className);
            }

            return false;
        }

        if ($this->debug) {
            DB::alteration_message(' ... including ' . $className);
        }

        return true;
    }

    protected function includeFieldTest(string $className, string $field): bool
    {
        // full depth within a scope: all fields of the scope's classes
        if ($this->scopeObject && $this->scopeFullDepth) {
            return ! in_array($field, $this->excludedFields, true);
        }

        if (isset($this->includedClassFieldCombos[$className][$field])) {
            return true;
        }
        if (count($this->includedFields) > 0) {
            return in_array($field, $this->includedFields, true);
        }
        if (count($this->excludedFields) > 0) {
            return ! in_array($field, $this->excludedFields, true);
        }
        return false;
    }

    protected function includeSubClasses(array $classes): array
    {
        $toAdd = [];
        foreach ($classes as $class) {
            $toAdd = array_merge($toAdd, ClassInfo::subclassesFor($class, false));
        }

        return array_unique(array_merge($classes, $toAdd));
    }

    protected function securityCheckInput(string $word): string
    {
        // values only go through the ORM (parameterised queries) or string replacement:
        // escaping them for SQL here would double-escape what is searched for / written.
        return trim($word);
    }

    protected function getDefaultList(string $className): array
    {
        return $this->defaultLists[$className] ?? [];
    }
}
