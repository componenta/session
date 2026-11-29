<?php

declare(strict_types=1);

namespace Componenta\Session\Tests;

use Componenta\Session\Exception\SerializationException;
use Componenta\Session\Serializer\JsonSerializer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JsonSerializerTest extends TestCase
{
    public function testRoundTripPreservesSupportedScalarTypesAndNestedArrays(): void
    {
        $serializer = new JsonSerializer();
        $data = ['bool' => true, 'int' => PHP_INT_MAX, 'float' => 1.0, 'null' => null, 'nested' => ['a', 0, '']];
        self::assertSame($data, $serializer->unserialize($serializer->serialize($data)));
    }

    public function testObjectIsRejectedBeforeSerializationCallbackExecutes(): void
    {
        $object = new class implements \JsonSerializable {
            public int $calls = 0;

            public function jsonSerialize(): mixed
            {
                $this->calls++;
                return ['data' => 1];
            }
        };

        try {
            (new JsonSerializer())->serialize(['nested' => ['object' => $object]]);
            self::fail('Object was encoded.');
        } catch (SerializationException) {
            self::assertSame(0, $object->calls);
        }
    }

    public static function invalidJson(): iterable
    {
        yield 'empty' => [''];
        yield 'scalar' => ['null'];
        yield 'incomplete' => ['{"x":'];
        yield 'PHP payload' => ['a:0:{}'];
        yield 'nonfinite' => ['[1e400]'];
    }

    #[DataProvider('invalidJson')]
    public function testRejectsInvalidOrUnsupportedPayload(string $payload): void
    {
        $this->expectException(SerializationException::class);
        (new JsonSerializer())->unserialize($payload);
    }

    public static function invalidValues(): iterable
    {
        yield 'nonfinite' => [INF];
        yield 'nan' => [NAN];
        yield 'invalid UTF8' => ["\xff"];
    }

    #[DataProvider('invalidValues')]
    public function testRejectsUnsupportedValues(mixed $value): void
    {
        $this->expectException(SerializationException::class);
        (new JsonSerializer())->serialize(['value' => $value]);
    }

    public function testRejectsRecursiveArrays(): void
    {
        $array = [];
        $array['self'] = &$array;
        $this->expectException(SerializationException::class);
        (new JsonSerializer())->serialize($array);
    }

    public function testRejectsDeeplyNestedArrays(): void
    {
        $serializer = new JsonSerializer(maxDepth: 2);
        $this->expectException(SerializationException::class);
        $serializer->serialize([[[]]]);
    }
}
