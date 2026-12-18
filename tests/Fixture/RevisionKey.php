<?php

declare(strict_types=1);

namespace Clesson\MCPElemental\Tests\Fixture;

use SilverStripe\Core\Environment;

/**
 * Isolates the deployment secret required by content revision HMACs.
 *
 * Own copy of the fixture: the tests of the MCP core are not part of its Composer package.
 *
 * @package Clesson\MCPElemental
 * @subpackage Tests
 */
final class RevisionKey
{
    private mixed $previous = null;

    /** Supplies a random secret for tests with prevalidated SDK identities. */
    public function create(): void
    {
        $this->previous = Environment::getEnv('MCP_ENCRYPTION_KEY');
        Environment::setEnv('MCP_ENCRYPTION_KEY', base64_encode(random_bytes(32)));
    }

    /** Restores the deployment environment after each isolated scenario. */
    public function restore(): void
    {
        Environment::setEnv('MCP_ENCRYPTION_KEY', $this->previous);
    }
}
