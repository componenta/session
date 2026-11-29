<?php

declare(strict_types=1);

namespace Componenta\Session\Tests;

use Componenta\Session\SessionId;
use Componenta\Session\SessionManager;
use Componenta\Session\Storage\ArraySessionStorage;
use PHPUnit\Framework\TestCase;

final class SessionManagerSecurityTest extends TestCase
{
    public function testUnknownIdentifierIsNotAdopted(): void
    {
        $storage = new ArraySessionStorage();
        $manager = new SessionManager($storage);
        $unrecognized = new SessionId('client-supplied-id');
        $session = $manager->start($unrecognized);
        self::assertFalse($session->id->equals($unrecognized));
        $manager->save($session);
        self::assertFalse($storage->exists($unrecognized));
        self::assertTrue($manager->start($session->id)->id->equals($session->id));
    }
}
