<?php

declare(strict_types=1);

namespace Clesson\MCPElemental\Tests\Fixture;

use DNADesign\Elemental\Extensions\ElementalPageExtension;
use DNADesign\Elemental\Models\ElementContent;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Dev\TestOnly;

/**
 * Provides a reviewed single-area page without changing the application Page class.
 *
 * @package Clesson\MCPElemental
 * @subpackage Tests
 */
class ElementPage extends SiteTree implements TestOnly
{
    private static string $table_name = 'MCPTest_ElementPage';
    private static array $extensions = [ElementalPageExtension::class];
    private static array $allowed_elements = [ElementContent::class];
    private static array $translate = ['ElementalAreaID'];
}
