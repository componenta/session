<?php

declare(strict_types=1);

namespace Componenta\Session\Tests;

use Componenta\Session\Exception\InvalidSessionIdException;
use Componenta\Session\SessionId;
use Componenta\Session\SessionIdGenerator;
use Componenta\Stdlib\RandomToken;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SessionIdTest extends TestCase
{
    public function testStoresStringValueAndComparesIds(): void
    {
        $id = new SessionId('abc');

        self::assertSame('abc', $id->value);
        self::assertSame('abc', (string) $id);
        self::assertTrue($id->equals(new SessionId('abc')));
        self::assertFalse($id->equals(new SessionId('def')));
    }

    public function testRejectsEmptyId(): void
    {
        $this->expectException(InvalidSessionIdException::class);

        new SessionId('');
    }
    public function testGeneratedIdsKeepTheConfiguredLowercaseHexFormat(): void
    {
        $default = (new SessionIdGenerator())->generate();
        self::assertTrue(RandomToken::matchesHex($default->value, 32));
        foreach ([1, 16, 32, 64] as $length) {
            $id = (new SessionIdGenerator($length))->generate();
            self::assertTrue(RandomToken::matchesHex($id->value, $length));
            self::assertSame($length * 2, strlen($id->value));
        }
    }

    public function testRejectsNonpositiveGenerationSize(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new SessionIdGenerator(0))->generate();
    }
}
