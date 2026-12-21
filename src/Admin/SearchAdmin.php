<?php

namespace Sunnysideup\SiteWideSearch\Admin;

use SilverStripe\Model\ArrayData;
use Override;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Admin\LeftAndMain;
use SilverStripe\Assets\File;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\FormAction;
use SilverStripe\Forms\HiddenField;
use SilverStripe\Forms\HTMLReadonlyField;
use SilverStripe\Forms\OptionsetField;
use SilverStripe\Forms\TextField;
use SilverStripe\Forms\ToggleCompositeField;
use SilverStripe\ORM\FieldType\DBField;
use SilverStripe\ORM\FieldType\DBHTMLText;
use SilverStripe\Security\PermissionProvider;
use SilverStripe\Security\SecurityToken;
use Sunnysideup\SiteWideSearch\Api\SearchApi;
use Sunnysideup\SiteWideSearch\QuickSearches\Implementations\QuickSearchPage;
use Sunnysideup\SiteWideSearch\QuickSearches\QuickSearchBaseClass;

/**
 * Class \Sunnysideup\SiteWideSearch\Admin\SearchAdmin
 *
 */
class SearchAdmin extends LeftAndMain implements PermissionProvider
{
    protected $listHTML = '';

    protected $keywords = '';

    protected $replace = '';

    protected $applyReplace = false;

    /**
     * What to search: 'all' or a QuickSearchBaseClass (named for backwards compatibility).
     */
    protected $quickSearchType = '';

    /**
     * How deep to search: 'quick' or 'full'.
     */
    protected $searchDepth = '';

    /**
     * Depth implied by a legacy scope value ('limited').
     */
    protected $legacyDepth = '';

    protected $searchWholePhrase = true;

    protected $matchWholeWords = false;

    protected $rawData;

    /**
     * Default scope (what to search): 'all' or a QuickSearchBaseClass.
     * The legacy value 'limited' still works and means everything, quick depth.
     */
    private static $default_quick_search_type = QuickSearchPage::class;

    /**
     * Default depth (how deep to search): 'quick' or 'full'.
     */
    private static $default_search_depth = 'quick';

    private static $url_segment = 'find';

    private static $menu_title = 'Search';

    // the general CMS magnifying glass, in the same style as the icons of the other menu items
    private static $menu_icon_class = 'font-icon-search';

    private static $menu_priority = 9999999999;

    private static $required_permission_codes = [
        'CMS_ACCESS_SITE_WIDE_SEARCH',
    ];

    #[Override]
    protected function init()
    {
        if ($this->request->param('Action') && empty($this->request->postVars())) {
            $this->redirect('/admin/find');
        }

        parent::init();
    }

    #[Override]
    public function getEditForm($id = null, $fields = null)
    {
        $form = parent::getEditForm($id, $fields);
        $fields = $form->Fields();

        // if ($form instanceof HTTPResponse) {
        //     return $form;
        // }
        $fields->push(
            (TextField::create('Keywords', 'Keyword(s)', $this->keywords ?? ''))
                ->setAttribute('placeholder', 'e.g. agreement')
        );
        $fields->push(
            (HiddenField::create('IsSubmitHiddenField', 'IsSubmitHiddenField', 1))
        );

        $fields->push(
            OptionsetField::create(
                'QuickSearchType',
                'What to search',
                QuickSearchBaseClass::get_list_of_scopes()
            )->setValue($this->bestSearchType())
        );
        $fields->push(
            OptionsetField::create(
                'SearchDepth',
                'Depth',
                [
                    'quick' => 'Quick',
                    'full' => 'Full',
                ]
            )
                ->setValue($this->bestSearchDepth())
                ->setDescription('Quick only searches key fields like titles. Full searches all fields: please use with care, if you have a lot of content this may, for a few seconds, put some strain on your website.')
        );

        $fields->push(
            ToggleCompositeField::create(
                'MatchingToggle',
                _t(self::class . '.MatchingToggle', 'Matching options (whole words, exact phrase)'),
                [
                    (CheckboxField::create('MatchWholeWords', 'Match whole words only', $this->matchWholeWords))
                        ->setDescription('If ticked, "ear" will not find "earwax".'),
                    (CheckboxField::create('SearchWholePhrase', 'Search exact phrase', $this->searchWholePhrase))
                        ->setDescription('If ticked, whole phrase matches are shown only (e.g. only show matches for "New Zealand", rather than anything that includes the word "New" OR "Zealand")'),
                ]
            )->setHeadingLevel(4)
        );
        $fields->push(
            ToggleCompositeField::create(
                'ReplaceToggle',
                _t(self::class . '.ReplaceToggle', 'Replace with ... (optional - make a backup first!)'),
                [
                    (CheckboxField::create('ApplyReplace', 'Run replace (please make sure to make a backup first!)', $this->applyReplace))
                        ->setDescription('Check this to replace the searched value set above with its replacement value. Note that searches ignore uppercase / lowercase, but replace actions will only search and replace values with the same upper / lowercase.'),
                    (TextField::create('ReplaceWith', 'Replace (optional - careful!)', $this->replace ?? ''))
                        ->setAttribute('placeholder', 'e.g. contract - make sure to also tick checkbox below'),
                ]
            )->setHeadingLevel(4)
        );

        if (! $this->getRequest()->requestVar('Keywords')) {
            $lastResults = $this->lastSearchResults();
            $resultsTitle = $lastResults instanceof ArrayList ? 'Last Results' : 'Last Edited';
            $this->listHTML = $this->renderWith(self::class . '_Results');
        } else {
            $resultsTitle = 'Search Results';
        }

        $form->setFormMethod('get', false);

        $fields->push(
            (HTMLReadonlyField::create('List', $resultsTitle, DBField::create_field('HTMLText', $this->listHTML)))
                // lets search.css remove the grey box the CMS puts around readonly fields
                ->addExtraClass('site-wide-search-results-field')
        );
        $form->Actions()->push(
            FormAction::create('search', 'Find')
                ->addExtraClass('btn-primary')
                ->setUseButtonTag(true)
        );
        // the form searches with GET, but a replace is submitted with POST
        $form->Actions()->push(
            FormAction::create('replace', 'Find and replace')
                ->addExtraClass('btn-outline-danger site-wide-search-replace-action')
                ->setAttribute('formmethod', 'post')
                ->setUseButtonTag(true)
        );
        $form->addExtraClass('root-form cms-edit-form center fill-height');
        // $form->disableSecurityToken();
        // $form->setFormMethod('get');

        return $form;
    }

    public function search(array $data, Form $form): HTTPResponse
    {
        if (empty($data['Keywords'])) {
            $form->sessionMessage('Please enter one or more keywords', 'bad');

            return $this->redirectBack();
        }

        $request = $this->getRequest();

        $this->rawData = $data;
        $this->listHTML = $this->renderWith(self::class . '_Results');
        // Existing or new record?

        return $this->getResponseNegotiator()->respond($request);
    }

    public function replace(array $data, Form $form): HTTPResponse
    {
        return $this->search($data, $form);
    }

    /**
     * Only show first element, as the profile form is limited to editing
     * the current member it doesn't make much sense to show the member name
     * in the breadcrumbs.
     *
     * @param bool $unlinked
     *
     * @return ArrayList
     */
    #[Override]
    public function Breadcrumbs($unlinked = false)
    {
        $items = parent::Breadcrumbs($unlinked);

        return ArrayList::create([$items[0]]);
    }

    public function IsQuickSearch(): bool
    {
        return $this->searchDepth === 'quick';
    }

    public function SearchResults(): ?ArrayList
    {
        Environment::increaseTimeLimitTo(300);
        Environment::setMemoryLimitMax(-1);
        Environment::increaseMemoryLimitTo(-1);
        if (empty($this->rawData)) {
            $lastResults = $this->lastSearchResults();
            if ($lastResults instanceof ArrayList) {
                return $lastResults;
            }
        }

        $this->keywords = $this->workOutString('Keywords', $this->rawData);
        $this->quickSearchType = $this->workOutString('QuickSearchType', $this->rawData, $this->bestSearchType());
        $this->searchDepth = $this->workOutString('SearchDepth', $this->rawData, $this->bestSearchDepth());
        // only accept known values from the request
        if (! array_key_exists($this->quickSearchType, QuickSearchBaseClass::get_list_of_scopes())) {
            $this->quickSearchType = 'all';
        }

        $this->searchDepth = $this->searchDepth === 'full' ? 'full' : 'quick';
        $this->rememberInSession();
        $this->searchWholePhrase = $this->workOutBoolean('SearchWholePhrase', $this->rawData, false);
        $this->matchWholeWords = $this->workOutBoolean('MatchWholeWords', $this->rawData, false);
        $this->applyReplace = isset($this->rawData['ReplaceWith']) && $this->workOutBoolean('ApplyReplace', $this->rawData, false)
            && $this->getRequest()->isPOST() // a replace changes data, so never on a GET request
            && SecurityToken::inst()->checkRequest($this->getRequest());
        $this->replace = $this->workOutString('ReplaceWith', $this->rawData);
        if ($this->applyReplace) {
            Injector::inst()->get(SearchApi::class)
                ->setScope($this->quickSearchType)
                ->setDepth($this->searchDepth)
                ->setMatchWholeWords($this->matchWholeWords)
                ->setSearchWholePhrase(true) // always true
                ->setWordsAsString($this->keywords)
                ->doReplacement($this->keywords, $this->replace)
            ;
            $this->applyReplace = false;
        }

        $results = Injector::inst()->get(SearchApi::class)
            ->setScope($this->quickSearchType)
            ->setDepth($this->searchDepth)
            ->setMatchWholeWords($this->matchWholeWords)
            ->setSearchWholePhrase($this->searchWholePhrase)
            ->setWordsAsString($this->keywords)
            ->getLinks();
        if ($results->count() === 1) {
            $result = $results->first();
            // files do not re-redirect nicely...
            if ($result->HasCMSEditLink && $result->CMSEditLink && ! in_array(File::class, ClassInfo::ancestry($result->ClassName), true)) {
                // this is a variable, not a method!
                $this->redirect($result->CMSEditLink);
            }
        }

        // Accessing the session
        $session = $this->getRequest()->getSession();
        if ($session) {
            $session->set('QuickSearchLastResults', serialize($results->toArray()));
        }

        return $results;
    }

    protected function workOutBoolean(string $fieldName, ?array $data = null, ?bool $default = false): bool
    {
        return (bool) (isset($data['IsSubmitHiddenField']) ? ! empty($data[$fieldName]) : $default);
    }

    protected function workOutString(string $fieldName, ?array $data = null, ?string $default = ''): string
    {
        return trim((string) ($data[$fieldName] ?? $default));
    }

    #[Override]
    public function providePermissions()
    {
        return [
            'CMS_ACCESS_SITE_WIDE_SEARCH' => [
                'name' => 'Access to Search Website in the CMS',
                'category' => _t('SilverStripe\\Security\\Permission.CMS_ACCESS_CATEGORY', 'CMS Access'),
                'help' => 'Allow users to search for documents (all documents will also be checked to see if they are allowed to be viewed)',
            ],
        ];
    }

    protected function bestSearchType(): string
    {
        // Accessing the session
        $session = $this->getRequest()->getSession();
        if ($this->quickSearchType) {
            $session->set('QuickSearchType', $this->quickSearchType);
        } elseif ($session) {
            $this->quickSearchType = $session->get('QuickSearchType');
            if (isset($_GET['flush'])) {
                $this->quickSearchType = '';
                $session->set('QuickSearchType', '');
            }
        }

        if (! $this->quickSearchType) {
            $this->quickSearchType = $this->Config()->get('default_quick_search_type');
        }

        // legacy value: 'limited' was "everything, quick"
        if ($this->quickSearchType === 'limited') {
            $this->quickSearchType = 'all';
            $this->legacyDepth = 'quick';
        }

        return (string) $this->quickSearchType;
    }

    protected function bestSearchDepth(): string
    {
        $session = $this->getRequest()->getSession();
        if ($this->searchDepth) {
            $depth = $this->searchDepth;
        } else {
            $depth = $this->legacyDepth;
            if (! $depth && $session && ! isset($_GET['flush'])) {
                $depth = (string) $session->get('SearchDepth');
            }

            if (! $depth) {
                $depth = (string) $this->Config()->get('default_search_depth');
            }
        }

        return $depth === 'full' ? 'full' : 'quick';
    }

    protected function rememberInSession(): void
    {
        $session = $this->getRequest()->getSession();
        if ($session) {
            $session->set('QuickSearchType', $this->quickSearchType);
            $session->set('SearchDepth', $this->searchDepth);
        }
    }

    protected function lastSearchResults(): ?ArrayList
    {
        // Accessing the session
        $session = $this->getRequest()->getSession();
        if ($session) {
            if (isset($_GET['flush'])) {
                $session->clear('QuickSearchLastResults');
            } else {
                $data = $session->get('QuickSearchLastResults');
                if ($data) {
                    // the results are ArrayData objects (with an HTMLText field): do not allow any other class
                    $array = unserialize($data, ['allowed_classes' => [ArrayData::class, DBHTMLText::class]]);
                    $al = ArrayList::create();
                    foreach (is_array($array) ? $array : [] as $item) {
                        $al->push($item);
                    }

                    return $al;
                }
            }
        }

        return null;
    }
}
