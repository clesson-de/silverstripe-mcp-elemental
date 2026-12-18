<?php

declare(strict_types=1);

use SilverStripe\CMS\Model\SiteTree;

/**
 * Global base page for running the tests without a project (loaded by tests/bootstrap.php only).
 *
 * The folder is excluded from the manifest, so it never collides with app/src/Page.php.
 *
 * @package Clesson\MCPElemental
 * @subpackage Tests
 */
class Page extends SiteTree
{
}
