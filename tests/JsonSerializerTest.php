<?php

declare(strict_types=1);

namespace Componenta\Session\Tests;

use Componenta\Session\Exception\SerializationException;
use Componenta\Session\Serializer\JsonSerializer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JsonSerializerTest extends TestCase
{
    #[DataProvider('invalidCapacity')]
    public function testRejectsInvalidJsonLimits(int $maxDepth, int $maxBytes): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new JsonSerializer($maxDepth, $maxBytes);
    }

    /** @return iterable<string,array{int,int}> */
    public static function invalidCapacity(): iterable
    {
        yield 'depth below minimum' => [0, 100];
        yield 'depth above maximum' => [513, 100];
        yield 'cannot fit an empty array' => [1, 1];
    }

    public function testFalseFitsExactlyInSevenBytesIncludingArrayBrackets(): void
    {
        $serializer = new JsonSerializer(maxBytes: 7);
        self::assertSame('[false]', $serializer->serialize([false]));
        self::assertSame([false], $serializer->unserialize('[false]'));

        $this->expectException(SerializationException::class);
        (new JsonSerializer(maxBytes: 6))->serialize([false]);
    }

    public function testDefaultSizeLimitIncludesJsonDelimiters(): void
    {
        $serializer = new JsonSerializer();
        $value = str_repeat('a', 1_048_576 - 4);
        self::assertSame(1_048_576, strlen($serializer->serialize([$value])));

        $this->expectException(SerializationException::class);
        $serializer->serialize([$value . 'b']);
    }

    public function testDefaultDepthCountsTheRootArray(): void
    {
        $serializer = new JsonSerializer();
        $json = str_repeat('[', 128) . '0' . str_repeat(']', 128);
        self::assertSame($json, $serializer->serialize($serializer->unserialize($json)));

        $this->expectException(SerializationException::class);
        $serializer->unserialize('[' . $json . ']');
    }

    public function testMaximumSupportedDepthCanBeUsedInBothDirections(): void
    {
        $serializer = new JsonSerializer(maxDepth: 512);
        $json = str_repeat('[', 512) . 'true' . str_repeat(']', 512);
        self::assertSame($json, $serializer->serialize($serializer->unserialize($json)));
    }

    public function testExactBudgetForNullAndTrueInAJsonObject(): void
    {
        $json = '{"value":true,"other":null}';
        $serializer = new JsonSerializer(maxBytes: strlen($json));
        self::assertSame($json, $serializer->serialize($serializer->unserialize($json)));
    }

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

    public function testExactDepthBoundaryRoundTrips(): void
    {
        foreach ([1 => [], 2 => [[1]], 3 => [[[1]]]] as $depth => $data) {
            $serializer = new JsonSerializer($depth);
            self::assertSame($data, $serializer->unserialize($serializer->serialize($data)));
        }
    }

    public function testExactEncodedSizeBoundaryRoundTrips(): void
    {
        foreach ([[], ['a'], ['' => 1], [2 => 'a'], ["\n"], ['é']] as $data) {
            $encoded = (new JsonSerializer())->serialize($data);
            $serializer = new JsonSerializer(maxBytes: strlen($encoded));
            self::assertSame($encoded, $serializer->serialize($data));
            self::assertSame($data, $serializer->unserialize($encoded));
        }
    }

    public function testRejectsSizeExcessOnBothBoundaries(): void
    {
        $serializer = new JsonSerializer(maxBytes: 5);
        foreach ([
            fn () => $serializer->serialize(["\n"]),
            fn () => $serializer->unserialize('["ab"]'),
        ] as $operation) {
            try {
                $operation();
                self::fail('Oversized payload accepted.');
            } catch (SerializationException $error) {
                self::assertInstanceOf(\UnexpectedValueException::class, $error->getPrevious());
            }
        }
    }

    public function testSharedArrayExpansionIsBoundedBeforeEncoding(): void
    {
        $data = ['x'];
        for ($i = 0; $i < 24; $i++) {
            $data = [$data, $data];
        }
        $this->expectException(SerializationException::class);
        (new JsonSerializer(maxBytes: 64))->serialize($data);
    }

    public function testInputLimitIsCheckedIndependentlyOfDecodedValueSize(): void
    {
        $serializer = new JsonSerializer(maxBytes: 5);
        self::assertSame([], $serializer->unserialize(' [ ] '));

        // Both documents decode to the same small array. Only the original
        // wire byte count can distinguish the allowed and rejected input.
        $this->expectException(SerializationException::class);
        $serializer->unserialize(' [ ]  ');
    }
}
