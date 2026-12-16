<?php

namespace Sunnysideup\SiteWideSearch\QuickSearches\Implementations;

use DNADesign\Elemental\Models\BaseElement;
use Override;
use Sunnysideup\SiteWideSearch\QuickSearches\QuickSearchBaseClass;

/**
 * Only available if silverstripe-elemental is installed.
 */
class QuickSearchElementalBlock extends QuickSearchBaseClass
{
    #[Override]
    public function IsEnabled(): bool
    {
        return class_exists(BaseElement::class) && parent::IsEnabled();
    }

    public function getTitle(): string
    {
        return 'Content Blocks (Elemental)';
    }

    public function getClassesToSearch(): array
    {
        return [
            BaseElement::class,
        ];
    }

    public function getFieldsToSearch(): array
    {
        return [
            'Title',
            'HTML',
            'Content',
        ];
    }
}
