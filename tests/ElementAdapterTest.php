<?php

declare(strict_types=1);

namespace Clesson\MCPElemental\Tests;

use Clesson\MCP\Content\RecordService;
use Clesson\MCP\Content\RequestContext;
use Clesson\MCP\Constant\Access;
use Clesson\MCP\Exception\ContentException;
use Clesson\MCP\Model\AuditEvent;
use Clesson\MCP\Model\RuntimeState;
use Clesson\MCP\Service\ServerConfiguration;
use Clesson\MCP\Service\ToolServer;
use Clesson\MCPElemental\Content\ElementAdapter;
use Clesson\MCPElemental\Tests\Fixture\ElementPage;
use Clesson\MCPElemental\Tests\Fixture\RevisionKey;
use DNADesign\Elemental\Models\BaseElement;
use DNADesign\Elemental\Models\ElementContent;
use DNADesign\Elemental\Models\ElementalArea;
use Mcp\Server\Authorization\AccessToken;
use Mcp\Server\Transport\StreamableHttpTransport;
use GuzzleHttp\Psr7\ServerRequest;
use Clesson\MCPFluent\Content\FluentContext;
use TractorCow\Fluent\Model\Locale;
use TractorCow\Fluent\State\FluentState;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\Connect\MySQLDatabase;
use SilverStripe\ORM\DB;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;
use SilverStripe\Versioned\Versioned;

require_once __DIR__ . '/Fixture/ElementPage.php';

/**
 * Exercises native Elemental ownership independently of permissive orphan resolution.
 *
 * @package Clesson\MCPElemental
 * @subpackage Tests
 */
final class ElementAdapterTest extends SapphireTest
{
    protected $usesDatabase = true;
    protected $usesTransactions = false;
    protected static $extra_dataobjects = [ElementPage::class, BaseElement::class,
        ElementContent::class, ElementalArea::class, AuditEvent::class, RuntimeState::class];
    private Member $member;
    private RevisionKey $revisionKey;
    private ?string $locale = null;
    private ?string $previousLocale = null;

    /** Registers only the fixture text block and its safe area adapter. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->revisionKey = new RevisionKey();
        $this->revisionKey->create();
        $this->member = $this->createMemberWithPermission(['ADMIN']);
        Security::setCurrentUser($this->member);
        Versioned::set_stage(Versioned::DRAFT);
        Config::modify()->set(ServerConfiguration::class, 'locale_provider', null);
        $this->configureFluent();
        Config::modify()->set(ServerConfiguration::class, 'types', ['page' => [
            'class' => ElementPage::class, 'reviewed_writes' => true, 'elemental_areas' => ['ElementalArea'],
            'fields' => ['Title' => ['type' => 'string', 'readable' => true, 'writable' => true]],
        ], 'text' => [
            'class' => ElementContent::class, 'adapter' => ElementAdapter::class, 'reviewed_writes' => true,
            'fields' => ['Title' => ['type' => 'string', 'readable' => true, 'writable' => true]],
        ]]);
        Config::modify()->set(ServerConfiguration::class, 'clients', ['elements' => [
            'enabled' => true, 'name' => 'Elements', 'redirect_uris' => ['https://client.example.test/callback'],
            'scopes' => [Access::READ, Access::CREATE, Access::UPDATE],
        ]]);
    }

    /** Restores the revision secret between native scenarios. */
    protected function tearDown(): void
    {
        if ($this->locale !== null) {
            FluentState::singleton()->setLocale($this->previousLocale);
        }
        $this->revisionKey->restore();
        parent::tearDown();
    }

    /** Co-installed Fluent uses real localized page relations instead of bypassing its native hooks. */
    private function configureFluent(): void
    {
        if (!class_exists(FluentContext::class)) {
            return;
        }
        $this->locale = 'en_US';
        $this->previousLocale = FluentState::singleton()->getLocale();
        FluentState::singleton()->setLocale($this->locale);
        Locale::create(['Title' => 'English', 'Locale' => $this->locale, 'URLSegment' => 'en'])->write();
        Locale::clearCached();
        Config::modify()->set(FluentContext::class, 'allowed_locales', [$this->locale]);
        Config::modify()->set(ElementPage::class, 'translate', ['Title', 'ElementalAreaID']);
        Config::modify()->set(ServerConfiguration::class, 'locale_provider', FluentContext::class);
    }

    /** Real SDK provider dispatch returns verified areas and reorders only Draft records. */
    public function testAreaDiscoveryAndReorderTransport(): void
    {
        [$page, $first, $second] = $this->blocks();
        $area = $this->discover($page);
        $arguments = ['page_type' => 'page', 'page_id' => $page->ID, 'area_id' => $area['id'],
            'expected_revision' => $area['revision'], 'ids' => [$second['id'], $first['id']]];
        $reply = $this->dispatch('ext_elemental_reorder', $arguments);
        self::assertFalse($reply['result']['isError'] ?? false, json_encode($reply));
        self::assertSame([$second['id'], $first['id']], array_column($reply['result']['structuredContent']['elements'], 'id'));
        self::assertSame(1, (int) Versioned::get_by_stage(ElementContent::class, Versioned::LIVE)->byID($first['id'])->Sort);
        self::assertSame(2, (int) Versioned::get_by_stage(ElementContent::class, Versioned::LIVE)->byID($second['id'])->Sort);
        self::assertTrue($this->dispatch('ext_elemental_reorder', $arguments)['result']['isError']);
    }

    /** Partial, duplicate or foreign membership lists cannot mutate an area. */
    public function testInvalidReorderMembershipTransport(): void
    {
        [$page, $first, $second] = $this->blocks();
        $area = $this->discover($page);
        foreach ([[$first['id']], [$first['id'], $first['id']], [$first['id'], $second['id'], 999999]] as $ids) {
            $reply = $this->dispatch('ext_elemental_reorder', [
                'page_type' => 'page', 'page_id' => $page->ID, 'area_id' => $area['id'],
                'expected_revision' => $area['revision'], 'ids' => $ids,
            ]);
            self::assertTrue(isset($reply['error']) || ($reply['result']['isError'] ?? false), json_encode($reply));
        }
        self::assertSame([$first['id'], $second['id']], array_column($this->discover($page)['elements'], 'id'));
    }

    /** Even provider tools with valid arguments must pass the central scope and audit gate. */
    public function testReadScopeCannotReorderTransport(): void
    {
        [$page, $first, $second] = $this->blocks();
        $area = $this->discover($page);
        $previous = Security::getCurrentUser();
        $reply = $this->dispatch('ext_elemental_reorder', [
            'page_type' => 'page', 'page_id' => $page->ID, 'area_id' => $area['id'],
            'expected_revision' => $area['revision'], 'ids' => [$second['id'], $first['id']],
        ], [Access::READ]);
        self::assertTrue($reply['result']['isError'], json_encode($reply));
        self::assertSame($previous, Security::getCurrentUser());
        self::assertGreaterThan(0, AuditEvent::get()->count());
    }

    /** Named-area exposure must be explicit independently of block exposure. */
    public function testUnapprovedAreaIsNotDiscovered(): void
    {
        [$page] = $this->blocks();
        $types = ServerConfiguration::config()->get('types');
        $types['page']['elemental_areas'] = [];
        Config::modify()->set(ServerConfiguration::class, 'types', $types);
        $reply = $this->dispatch('ext_elemental_areas', ['page_type' => 'page', 'page_id' => $page->ID]);
        self::assertSame([], $reply['result']['structuredContent']['areas']);
    }

    /** Unknown block types cannot be silently hidden from a reorder membership list. */
    public function testUnexposedBlockDeniesAreaDiscovery(): void
    {
        [$page] = $this->blocks();
        $types = ServerConfiguration::config()->get('types');
        unset($types['text']);
        Config::modify()->set(ServerConfiguration::class, 'types', $types);
        self::assertTrue($this->dispatch('ext_elemental_areas', [
            'page_type' => 'page', 'page_id' => $page->ID,
        ])['result']['isError']);
    }

    /** A real sibling translation sharing this exact area denies English writes even outside the allowlist. */
    public function testTranslatedSharedAreaRejectsTransportReorder(): void
    {
        if ($this->locale === null) {
            self::markTestSkipped('The combined Fluent installation supplies this contract.');
        }
        [$page, $first, $second] = $this->blocks();
        $this->translateOwner($page, true);
        $area = $this->discover($page);
        $reply = $this->dispatch('ext_elemental_reorder', [
            'page_type' => 'page', 'page_id' => $page->ID, 'area_id' => $area['id'],
            'expected_revision' => $area['revision'], 'ids' => [$second['id'], $first['id']],
        ]);
        self::assertTrue($reply['result']['isError'], json_encode($reply));
        self::assertSame([$first['id'], $second['id']], array_column($this->discover($page)['elements'], 'id'));
    }

    /** A distinct persisted German area and title remain unchanged by an English transport reorder. */
    public function testTranslatedDistinctAreaRemainsIsolated(): void
    {
        if ($this->locale === null) {
            self::markTestSkipped('The combined Fluent installation supplies this contract.');
        }
        [$page, $first, $second] = $this->blocks();
        $germanArea = $this->translateOwner($page, false);
        $area = $this->discover($page);
        $reply = $this->dispatch('ext_elemental_reorder', [
            'page_type' => 'page', 'page_id' => $page->ID, 'area_id' => $area['id'],
            'expected_revision' => $area['revision'], 'ids' => [$second['id'], $first['id']],
        ]);
        self::assertFalse($reply['result']['isError'] ?? false, json_encode($reply));
        $this->assertGermanOwner($page->ID, $germanArea);
    }

    /** Native CMS translation setup does not use the English-only MCP locale allowlist. */
    private function translateOwner(ElementPage $page, bool $shared): int
    {
        Locale::create(['Title' => 'German', 'Locale' => 'de_DE', 'URLSegment' => 'de'])->write();
        Locale::clearCached();
        return FluentState::singleton()->withState(function (FluentState $state) use ($page, $shared): int {
            $state->setLocale('de_DE');
            $areaId = $shared ? $page->ElementalAreaID
                : ElementalArea::create(['OwnerClassName' => ElementPage::class])->write();
            $translated = ElementPage::get()->byID($page->ID);
            $translated->Title = 'German owner';
            $translated->ElementalAreaID = $areaId;
            $translated->write();
            self::assertSame($areaId, ElementPage::get()->byID($page->ID)->ElementalAreaID);
            return $areaId;
        });
    }

    /** Confirms actual sibling-language persistence after the English mutation commits. */
    private function assertGermanOwner(int $pageId, int $areaId): void
    {
        FluentState::singleton()->withState(function (FluentState $state) use ($pageId, $areaId): void {
            $state->setLocale('de_DE');
            $page = ElementPage::get()->byID($pageId);
            self::assertSame('German owner', $page->Title);
            self::assertSame($areaId, $page->ElementalAreaID);
            self::assertSame(0, BaseElement::get()->filter('ParentID', $areaId)->count());
        });
    }

    /** Creates two published blocks through reviewed core placement for transport scenarios. */
    private function blocks(): array
    {
        $page = ElementPage::create(['Title' => 'Transport owner']);
        $page->write();
        $placement = ['page_id' => $page->ID, 'area_id' => $page->ElementalAreaID];
        $first = $this->service()->create('text', ['Title' => 'First'], str_repeat('a', 16), $placement, $this->locale);
        $second = $this->service()->create('text', ['Title' => 'Second'], str_repeat('b', 16), $placement, $this->locale);
        ElementContent::get()->byID($first['id'])->publishSingle();
        ElementContent::get()->byID($second['id'])->publishSingle();
        return [$page, $first, $second];
    }

    /** Requires a successful actual SDK discovery response, not a direct provider method call. */
    private function discover(ElementPage $page): array
    {
        $reply = $this->dispatch('ext_elemental_areas', ['page_type' => 'page', 'page_id' => $page->ID]);
        self::assertFalse($reply['result']['isError'] ?? false, json_encode($reply));
        return $reply['result']['structuredContent']['areas'][0];
    }

    /** Passes precisely the authorization attribute consumed by the SDK request context. */
    private function dispatch(string $name, array $arguments, array $scopes = [Access::READ, Access::CREATE, Access::UPDATE]): array
    {
        $token = new AccessToken($scopes, ['sub' => (string) $this->member->ID, 'client_id' => 'elements']);
        $request = (new ServerRequest('POST', 'http://localhost/mcp', [
            'Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream',
        ], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => ['arguments' => $arguments, 'locale' => $this->locale]]],
            JSON_THROW_ON_ERROR)))
            ->withAttribute(AccessToken::class, $token);
        $response = (new ToolServer())->build()->run(new StreamableHttpTransport($request, middleware: []));
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** Valid creation appends to the supplied verified owner and remains Draft-only. */
    public function testCreateInVerifiedArea(): void
    {
        $page = ElementPage::create(['Title' => 'Owner']);
        $page->write();
        $result = $this->service()->create('text', ['Title' => 'Block'], str_repeat('e', 16),
            ['page_id' => $page->ID, 'area_id' => $page->ElementalAreaID], $this->locale);
        self::assertSame($page->ElementalAreaID, ElementContent::get()->byID($result['id'])->ParentID);
        self::assertNull(Versioned::get_by_stage(ElementContent::class, Versioned::LIVE)->byID($result['id']));
    }

    /** Area IDs belonging to another page cannot be attached by supplying an unrelated owner. */
    public function testForeignAreaIsRejected(): void
    {
        $first = ElementPage::create(['Title' => 'First']);
        $first->write();
        $second = ElementPage::create(['Title' => 'Second']);
        $second->write();
        $this->expectException(ContentException::class);
        $this->service()->create('text', ['Title' => 'Foreign'], str_repeat('f', 16),
            ['page_id' => $first->ID, 'area_id' => $second->ElementalAreaID], $this->locale);
    }

    /** Orphan checks do not invoke Elemental's write-on-read owner repair fallback. */
    public function testOrphanLookupDoesNotWriteOwnerMetadata(): void
    {
        $area = ElementalArea::create(['OwnerClassName' => ElementPage::class]);
        $area->write();
        $revision = $area->LastEdited;
        try {
            (new ElementAdapter())->owner($area, $this->member, true);
            self::fail('An orphan cannot be writable.');
        } catch (ContentException $exception) {
            self::assertSame('Orphaned content areas are not available.', $exception->getMessage());
        }
        self::assertSame($revision, ElementalArea::get()->byID($area->ID)->LastEdited);
    }

    /** Shared ownership cannot silently choose the first page and mutate both owners. */
    public function testSharedAreaIsReadOnly(): void
    {
        $first = ElementPage::create(['Title' => 'First owner']);
        $first->write();
        $second = ElementPage::create(['Title' => 'Second owner', 'ElementalAreaID' => $first->ElementalAreaID]);
        $second->write();
        $this->expectException(ContentException::class);
        (new ElementAdapter())->owner($first->ElementalArea(), $this->member, true);
    }

    /** The MCP core keeps rate limits and locks in MySQL advisory locks, which SQLite does not provide. */
    private function requireSharedDatabase(): void
    {
        if (!DB::get_conn() instanceof MySQLDatabase) {
            self::markTestSkipped('MCP operations require MySQL or MariaDB (GET_LOCK).');
        }
    }

    /** Uses the same native Member/scope context as actual MCP handlers. */
    private function service(): RecordService
    {
        $this->requireSharedDatabase();
        return new RecordService(new RequestContext(new AccessToken([Access::READ, Access::CREATE, Access::UPDATE], [
            'sub' => (string) $this->member->ID, 'client_id' => 'elements',
        ])));
    }
}
