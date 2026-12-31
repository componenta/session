<?php

declare(strict_types=1);

namespace Componenta\Session\Tests;

use Componenta\Clock\FrozenClock;
use Componenta\Session\Cookie\SessionCookieManager;
use Componenta\Session\Exception\SerializationException;
use Componenta\Session\Serializer\PhpSerializer;
use Componenta\Session\SessionConfig;
use Componenta\Session\SessionCookieOptions;
use Componenta\Session\SessionId;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SessionConfigurationAndSerializationTest extends TestCase
{
    public static function invalidConfigs(): iterable
    {
        yield [0, 1, 1];
        yield [1, 0, 1];
        yield [1, 1, -1];
        yield [1, 1, 101];
    }

    #[DataProvider('invalidConfigs')]
    public function testRejectsInvalidConfiguration(int $ttl, int $gcLifetime, int $probability): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SessionConfig($ttl, $gcLifetime, $probability);
    }

    public function testCookieExpiryUsesInjectedClock(): void
    {
        $clock = new FrozenClock('2030-01-01T00:00:00Z', 'UTC');
        $manager = new SessionCookieManager(clock: $clock);
        $header = $manager->write(new Response(), new SessionId('abc'), new SessionCookieOptions(lifetime: 60))
            ->getHeaderLine('Set-Cookie');
        self::assertStringContainsString('Expires=Tue, 01 Jan 2030 00:01:00 GMT', $header);
        self::assertStringContainsString('Max-Age=60', $header);
    }

    public function testDefaultSerializerRejectsObjectsWithoutInvokingWakeup(): void
    {
        SessionSerializationProbe::$wakeups = 0;
        $payload = serialize(['value' => new SessionSerializationProbe()]);
        try {
            (new PhpSerializer())->unserialize($payload);
            self::fail('Disallowed object was restored.');
        } catch (SerializationException) {
            self::assertSame(0, SessionSerializationProbe::$wakeups);
        }
        $this->expectException(SerializationException::class);
        (new PhpSerializer())->serialize(['value' => new SessionSerializationProbe()]);
    }

    public function testExplicitClassAllowlistAndRecursiveArraysRoundTrip(): void
    {
        SessionSerializationProbe::$wakeups = 0;
        $serializer = new PhpSerializer([SessionSerializationProbe::class]);
        $value = [];
        $value['self'] = &$value;
        $value['probe'] = new SessionSerializationProbe();
        $value['binary'] = "a\0b";
        $roundTrip = $serializer->unserialize($serializer->serialize($value));
        self::assertInstanceOf(SessionSerializationProbe::class, $roundTrip['probe']);
        self::assertSame("a\0b", $roundTrip['self']['binary']);
        self::assertSame(1, SessionSerializationProbe::$wakeups);
    }

    public static function invalidPayloads(): iterable
    {
        yield [''];
        yield ['not serialized'];
        yield ['a:0:{}trailing'];
        yield ['b:0;'];
        yield ['a:1:{'];
    }

    #[DataProvider('invalidPayloads')]
    public function testRejectsMalformedOrNonArrayPayload(string $payload): void
    {
        $this->expectException(SerializationException::class);
        (new PhpSerializer())->unserialize($payload);
    }

    /** @return iterable<string, array{bool|array<array-key, mixed>, int}> */
    public static function invalidSerializerConfigurations(): iterable
    {
        yield 'zero depth' => [false, 0];
        yield 'associative allowlist' => [['probe' => SessionSerializationProbe::class], 10];
        yield 'non-class allowlist entry' => [[42], 10];
        yield 'empty class name' => [[''], 10];
        yield 'embedded null in class name' => [["Invalid\0Name"], 10];
    }

    /** @param bool|array<array-key, mixed> $allowedClasses */
    #[DataProvider('invalidSerializerConfigurations')]
    public function testRejectsInvalidPhpSerializerConfigurations(bool|array $allowedClasses, int $depth): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new PhpSerializer($allowedClasses, $depth);
    }

    public function testExplicitAllowlistRejectsUnlistedObjectsOnWrite(): void
    {
        $serializer = new PhpSerializer([SessionSerializationProbe::class]);

        $this->expectException(SerializationException::class);
        $serializer->serialize(['value' => new \stdClass()]);
    }

    public function testDefaultPhpDepthLimitAllowsExactly512Levels(): void
    {
        $serializer = new PhpSerializer();
        $data = [];
        for ($level = 1; $level < 512; ++$level) {
            $data = [$data];
        }
        self::assertSame(serialize($data), $serializer->serialize($data));

        $this->expectException(SerializationException::class);
        $serializer->serialize([$data]);
    }

    public function testAnAllowedObjectCountsAsOneNestingLevel(): void
    {
        $entry = (object) ['name' => 'example'];
        $serializer = new PhpSerializer([\stdClass::class], maxDepth: 2);
        self::assertEquals([$entry], $serializer->unserialize($serializer->serialize([$entry])));

        $this->expectException(SerializationException::class);
        (new PhpSerializer([\stdClass::class], maxDepth: 1))->serialize([$entry]);
    }

    public function testRepeatedReferencesDoNotHideAnUnsupportedSibling(): void
    {
        $shared = ['item'];
        $allowed = new \stdClass();
        $data = [0, &$shared, &$shared, $allowed, $allowed, new SessionSerializationProbe()];

        $this->expectException(SerializationException::class);
        (new PhpSerializer([\stdClass::class]))->serialize($data);
    }

    public function testValidSerializedFalseIsReportedAsAnInvalidSessionShape(): void
    {
        try {
            (new PhpSerializer())->unserialize('b:0;');
            self::fail('A scalar cannot represent a session.');
        } catch (SerializationException $failure) {
            self::assertInstanceOf(\UnexpectedValueException::class, $failure->getPrevious());
        }
    }

    public function testMalformedPhpInputPreservesTheNativeDiagnostic(): void
    {
        try {
            (new PhpSerializer())->unserialize('a:1:{');
            self::fail('Truncated input must be rejected.');
        } catch (SerializationException $failure) {
            self::assertInstanceOf(\ErrorException::class, $failure->getPrevious());
        }
    }

    public function testEmptyPhpSessionArrayRoundTrips(): void
    {
        $serializer = new PhpSerializer();
        self::assertSame([], $serializer->unserialize($serializer->serialize([])));
    }

    public function testRejectsPayloadsExceedingTheConfiguredEncodeDepth(): void
    {
        $serializer = new PhpSerializer(maxDepth: 2);
        $atLimit = ['parent' => ['value' => 1]];
        self::assertSame($atLimit, $serializer->unserialize($serializer->serialize($atLimit)));

        $this->expectException(SerializationException::class);

        $serializer->serialize(['parent' => ['child' => ['value' => 1]]]);
    }

    public function testRejectsResourceInsteadOfSilentlyChangingItToInteger(): void
    {
        $handle = fopen('php://memory', 'r+');
        try {
            $this->expectException(SerializationException::class);
            (new PhpSerializer())->serialize(['resource' => $handle]);
        } finally {
            fclose($handle);
        }
    }
}

final class SessionSerializationProbe
{
    public static int $wakeups = 0;

    public function __wakeup(): void
    {
        self::$wakeups++;
    }
}
