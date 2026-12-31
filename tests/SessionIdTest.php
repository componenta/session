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
    public function testStringValueAndRedactedDiagnosticsRemainDistinct(): void
    {
        $id = new SessionId('stored-session-id');

        self::assertSame('stored-session-id', (string) $id);
        self::assertSame(['value' => '[redacted]'], $id->__debugInfo());
    }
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
        foreach ([16, 32, 64] as $length) {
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

    public function testRejectsControlBytesAndOversizedOpaqueIdentifiers(): void
    {
        foreach (["x\0y", "x\r\n", "x\x7f", str_repeat('x', SessionId::MAX_BYTES + 1)] as $value) {
            try {
                new SessionId($value);
                self::fail('Invalid identifier accepted.');
            } catch (InvalidSessionIdException $error) {
                self::assertStringNotContainsString($value, $error->getMessage());
            }
        }
        self::assertSame('a+b c', (new SessionId('a+b c'))->value);
        self::assertSame(str_repeat('a', SessionId::MAX_BYTES), (new SessionId(str_repeat('a', SessionId::MAX_BYTES)))->value);
    }

    public function testRejectsInsecureGeneratorSize(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SessionIdGenerator(15);
    }

    public function testGeneratorCannotExceedDefaultCookieLimit(): void
    {
        $maximum = (new SessionIdGenerator(SessionIdGenerator::MAX_BYTES))->generate();
        self::assertSame(512, strlen($maximum->value));
        $this->expectException(InvalidArgumentException::class);
        new SessionIdGenerator(SessionIdGenerator::MAX_BYTES + 1);
    }

    public function testRestoringAnIdentifierRequiresAStringValue(): void
    {
        $class = SessionId::class;
        $payload = sprintf('O:%d:"%s":1:{s:5:"value";i:42;}', strlen($class), $class);

        $this->expectException(InvalidSessionIdException::class);
        unserialize($payload, ['allowed_classes' => [SessionId::class]]);
    }

    public function testSerializedIdentifierRoundTripsAndKeepsInvariant(): void
    {
        $id = new SessionId('opaque');
        self::assertTrue($id->equals(unserialize(serialize($id))));
        $this->expectException(InvalidSessionIdException::class);
        $class = SessionId::class;
        unserialize(sprintf('O:%d:"%s":1:{s:5:"value";s:0:"";}', strlen($class), $class));
    }
}
