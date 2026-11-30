<?php

declare(strict_types=1);

namespace Clesson\MCPElemental\Content;

use Clesson\MCP\Constant\Exposure;
use Clesson\MCP\Content\ModelAdapter;
use Clesson\MCP\Content\TypeRegistry;
use Clesson\MCP\Exception\ContentException;
use Clesson\MCPElemental\Constant\Configuration;
use DNADesign\Elemental\Models\BaseElement;
use DNADesign\Elemental\Models\ElementalArea;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\ClassInfo;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;
use SilverStripe\Versioned\Versioned;

/**
 * Verifies area ownership independently of Elemental's permissive orphan fallbacks.
 *
 * @package Clesson\MCPElemental
 * @subpackage Content
 */
final class ElementAdapter implements ModelAdapter
{
    /** New elements may only append to a verified editable owner area. */
    public function create(DataObject $record, array $context, Member $member): void
    {
        if (!$record instanceof BaseElement || array_diff(array_keys($context), ['page_id', 'area_id']) !== []) {
            throw new ContentException('Element creation requires verified page and area context.');
        }
        $area = $this->area((int) ($context['area_id'] ?? 0));
        $page = $this->owner($area, $member, true);
        if (
            $page->ID !== ($context['page_id'] ?? null)
            || !isset($page->getElementalTypes()[get_class($record)])
        ) {
            throw new ContentException('This element type is not allowed in the requested owner page.');
        }
        $record->ParentID = $area->ID;
        $record->Sort = 0;
    }

    /** Existing elements cannot bypass owner, area, obsolete-class or locale checks. */
    public function check(DataObject $record, Member $member, bool $write): void
    {
        if (!$record instanceof BaseElement || $record->ObsoleteClassName) {
            throw new ContentException('Only valid concrete content elements can be accessed.');
        }
        $area = $this->area($record->ParentID);
        $page = $this->owner($area, $member, $write);
        if ($write && !isset($page->getElementalTypes()[get_class($record)])) {
            throw new ContentException('The owning page does not allow this element type.');
        }
    }

    /** Requires a persisted area with an existing declared owner class. */
    public function area(int $id): ElementalArea
    {
        $area = ElementalArea::get()->byID($id);
        if ($area === null || !is_a($area->OwnerClassName, SiteTree::class, true)) {
            throw new ContentException('The requested content area is not available.');
        }
        return $area;
    }

    /** Finds all actual owner references without calling getOwnerPage's write-on-read fallback. */
    public function owner(ElementalArea $area, Member $member, bool $write): SiteTree
    {
        $owners = $this->owners($area);
        if ($owners === []) {
            throw new ContentException('Orphaned content areas are not available.');
        }
        if ($write && count($owners) !== 1) {
            throw new ContentException('Shared content areas are read-only.');
        }
        foreach ($owners as $page) {
            $this->ownerAccess($page, $area, $member, $write);
        }
        $page = reset($owners);
        $this->areaAccess($area, $page, $member, $write);
        return $page;
    }

    /** Persisted ownership metadata never substitutes for the area's native access restrictions. */
    private function areaAccess(ElementalArea $area, SiteTree $page, Member $member, bool $write): void
    {
        if ($area->OwnerClassName !== get_class($page)) {
            throw new ContentException('Content area owner metadata must be repaired in the CMS first.');
        }
        if (!$area->canView($member) || ($write && !$area->canEdit($member))) {
            throw new ContentException('The content area is not available for this operation.');
        }
    }

    /** Every owner must pass native permissions and translated relationship isolation. */
    private function ownerAccess(SiteTree $page, ElementalArea $area, Member $member, bool $write): void
    {
        $provider = (new TypeRegistry())->locale();
        $provider->validate($page, $provider->current(), $write);
        $provider->validate($area, $provider->current(), $write);
        $this->exposedArea($page, $area);
        foreach ($page->getElementalRelations() as $relation) {
            if ($page->getField($relation . 'ID') === $area->ID) {
                $provider->validateOwnership($page, $relation, $area->ID, $write);
            }
        }
        if (
            !$page->canView($member) || !$page->canViewStage(Versioned::DRAFT, $member)
            || ($write && !$page->canEdit($member))
        ) {
            throw new ContentException('The owning page is not available for this operation.');
        }
    }

    /** An exposed block class does not implicitly expose every owner class or named area. */
    private function exposedArea(SiteTree $page, ElementalArea $area): void
    {
        foreach ((new TypeRegistry())->aliases() as $alias) {
            $descriptor = (new TypeRegistry())->get($alias);
            if ($descriptor[Exposure::MODEL] !== get_class($page)) {
                continue;
            }
            foreach ($descriptor[Configuration::AREAS] ?? [] as $relation) {
                if (
                    in_array($relation, $page->getElementalRelations(), true)
                    && $page->getField($relation . 'ID') === $area->ID
                ) {
                    return;
                }
            }
        }
        throw new ContentException('The owner page and named content area are not exposed.');
    }

    /** Checks every page class, including owners not exposed as MCP content types. */
    private function owners(ElementalArea $area): array
    {
        $owners = [];
        foreach (ClassInfo::subclassesFor(SiteTree::class) as $class) {
            $prototype = $class::create();
            if (!$prototype->hasMethod('getElementalRelations')) {
                continue;
            }
            foreach ($prototype->getElementalRelations() as $relation) {
                $this->relationOwners($class, $relation, $area, $owners);
            }
        }
        return $owners;
    }

    /** Bounds each lookup and the aggregate distinct owner set across all page relations. */
    private function relationOwners(string $class, string $relation, ElementalArea $area, array &$owners): void
    {
        $candidates = $class::get()->filter([
            $relation . 'ID' => $area->ID, 'ClassName' => $class,
        ])->limit(101);
        foreach ($candidates as $page) {
            $owners[$page->ID] = $page;
            if (count($owners) > 100) {
                throw new ContentException('This content area exceeds the supported ownership limit.');
            }
        }
    }
}
