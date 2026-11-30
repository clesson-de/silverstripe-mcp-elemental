<?php

declare(strict_types=1);

namespace Clesson\MCPElemental\Service;

use Clesson\MCP\Constant\Access;
use Clesson\MCP\Constant\Exposure;
use Clesson\MCP\Content\RecordPolicy;
use Clesson\MCP\Content\RecordSerializer;
use Clesson\MCP\Content\RequestContext;
use Clesson\MCP\Content\TypeRegistry;
use Clesson\MCP\Exception\ContentException;
use Clesson\MCP\Service\ToolProvider;
use Clesson\MCP\Service\ToolRegistry;
use Clesson\MCPElemental\Constant\Configuration;
use Clesson\MCPElemental\Constant\Tool;
use Clesson\MCPElemental\Content\ElementAdapter;
use DNADesign\Elemental\Models\BaseElement;
use DNADesign\Elemental\Models\ElementalArea;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\ORM\DB;

/**
 * Offers verified named-area discovery and atomic complete-set reordering.
 *
 * @package Clesson\MCPElemental
 * @subpackage Service
 */
final class ElementTools implements ToolProvider
{
    /** Content creation and editing use core tools with the dedicated ElementAdapter. */
    public function register(ToolRegistry $registry): void
    {
        $base = ['page_type' => ['type' => 'string'], 'page_id' => ['type' => 'integer', 'minimum' => 1]];
        $registry->add(
            Tool::AREAS,
            Access::READ,
            fn (array $args, RequestContext $context, ?string $locale): array => $this->areas($args, $context, $locale),
            $this->schema($base)
        );
        $registry->add(
            Tool::REORDER,
            Access::UPDATE,
            fn (array $args, RequestContext $context, ?string $locale): array
                => $this->reorder($args, $context, $locale),
            $this->schema($base + $this->orderProperties())
        );
    }

    /** Complete membership and an opaque persisted-state revision are mandatory for reordering. */
    private function orderProperties(): array
    {
        return [
            'area_id' => ['type' => 'integer', 'minimum' => 1],
            'expected_revision' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
            'ids' => ['type' => 'array', 'maxItems' => 500, 'uniqueItems' => true,
                'items' => ['type' => 'integer', 'minimum' => 1]],
        ];
    }

    /** Lists only the areas of an explicitly exposed, currently visible page. */
    private function areas(array $args, RequestContext $context, ?string $locale): array
    {
        $page = $this->page($args, $context, $locale, false);
        $allowed = (new TypeRegistry())->get($args['page_type'])[Configuration::AREAS] ?? [];
        $areas = [];
        foreach ($page->getElementalRelations() as $relation) {
            if (!in_array($relation, $allowed, true)) {
                continue;
            }
            $area = (new ElementAdapter())->area($page->getField($relation . 'ID'));
            (new ElementAdapter())->owner($area, $context->member(), false);
            $areas[] = ['name' => $relation] + $this->snapshot($page, $area, $context, $locale, false);
        }
        return ['areas' => $areas];
    }

    /** Locks the parent row and requires the exact currently authorized membership set. */
    private function reorder(array $args, RequestContext $context, ?string $locale): array
    {
        DB::prepared_query('SELECT "ID" FROM "SiteTree" WHERE "ID" = ? FOR UPDATE', [$args['page_id']]);
        $page = $this->page($args, $context, $locale, true);
        $area = (new ElementAdapter())->area($args['area_id']);
        $this->belongsTo($page, $area);
        (new ElementAdapter())->owner($area, $context->member(), true);
        $current = $this->snapshot($page, $area, $context, $locale, true);
        $this->order($args, $current);
        foreach ($args['ids'] as $position => $id) {
            $element = BaseElement::get()->byID($id);
            $element->Sort = $position + 1;
            $element->write();
        }
        return $this->snapshot($page, $area, $context, $locale, true);
    }

    /** Refuses inaccessible/non-exposed blocks rather than allowing a blind destructive reorder. */
    private function snapshot(
        SiteTree $page,
        ElementalArea $area,
        RequestContext $context,
        ?string $locale,
        bool $write
    ): array {
        $elements = BaseElement::get()->filter('ParentID', $area->ID)
            ->sort(['Sort' => 'ASC', 'ID' => 'ASC'])->limit(501);
        $records = [];
        foreach ($elements as $element) {
            if (count($records) >= 500) {
                throw new ContentException('This content area exceeds the supported operation limit.');
            }
            $descriptor = $this->descriptor($element);
            (new RecordPolicy())->check($element, $descriptor, $context->member(), $write);
            (new TypeRegistry())->locale()->validate($element, $locale, $write);
            $records[] = (new RecordSerializer())->snapshot($element, $descriptor, $locale);
        }
        return ['id' => $area->ID, 'elements' => $records,
            'revision' => $this->areaRevision($page, $area, $records, $locale)];
    }

    /** Area revisions bind owner and area state to the exact authorized ordered block snapshots. */
    private function areaRevision(SiteTree $page, ElementalArea $area, array $records, ?string $locale): string
    {
        $serializer = new RecordSerializer();
        return hash('sha256', json_encode([
            $serializer->revision($page, $locale), $serializer->revision($area, $locale), $records,
        ], JSON_THROW_ON_ERROR));
    }

    /** Every element must be explicitly registered with the mandatory area adapter. */
    private function descriptor(BaseElement $element): array
    {
        foreach ((new TypeRegistry())->aliases() as $alias) {
            $descriptor = (new TypeRegistry())->get($alias);
            if (
                $descriptor[Exposure::MODEL] === get_class($element)
                && ($descriptor[Exposure::ADAPTER] ?? null) === ElementAdapter::class
            ) {
                return $descriptor;
            }
        }
        throw new ContentException('The content area contains an element outside the granted exposure.');
    }

    /** Page identity cannot be a client-supplied PHP class or an unregistered record. */
    private function page(array $args, RequestContext $context, ?string $locale, bool $write): SiteTree
    {
        $descriptor = (new TypeRegistry())->get($args['page_type']);
        $class = $descriptor[Exposure::MODEL];
        $page = $class::get()->filter('ClassName', $class)->byID($args['page_id']);
        if (!$page instanceof SiteTree || !$page->hasMethod('getElementalRelations')) {
            throw new ContentException('The requested elemental page is not available.');
        }
        (new RecordPolicy())->check($page, $descriptor, $context->member(), $write);
        (new TypeRegistry())->locale()->validate($page, $locale, $write);
        return $page;
    }

    /** A valid area ID alone does not authorize a relationship to another page. */
    private function belongsTo(SiteTree $page, ElementalArea $area): void
    {
        foreach ($page->getElementalRelations() as $relation) {
            if ($page->getField($relation . 'ID') === $area->ID) {
                return;
            }
        }
        throw new ContentException('The content area does not belong to this page.');
    }

    /** Stale or partial lists cannot silently overwrite a concurrently changed area. */
    private function order(array $args, array $current): void
    {
        $actual = array_column($current['elements'], 'id');
        $supplied = $args['ids'];
        sort($actual);
        sort($supplied);
        if ($actual !== $supplied || !hash_equals($current['revision'], $args['expected_revision'])) {
            throw new ContentException('Area revision or element membership conflict.');
        }
    }

    /** Provider schemas forbid arbitrary object properties and require all declared inputs. */
    private function schema(array $properties): array
    {
        return ['type' => 'object', 'required' => array_keys($properties),
            'properties' => $properties, 'additionalProperties' => false];
    }
}
