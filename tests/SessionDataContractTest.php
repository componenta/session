<?php

declare(strict_types=1);

namespace Componenta\Session\Tests;

use Componenta\Session\Exception\AttributeNotFoundException;
use Componenta\Session\Exception\AttributeTypeMismatchException;
use Componenta\Session\SessionData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SessionDataContractTest extends TestCase
{
    public function testTypedGettersPreserveStoredValuesAndDefaults(): void
    {
        $data = new SessionData(['null' => null, 'false' => false, 'empty' => '', 'zero' => 0, 'array' => [], 'float' => 1.25]);
        self::assertTrue($data->has('null'));
        self::assertNull($data->get('null', 'fallback'));
        self::assertFalse($data->getBool('false', true));
        self::assertSame('', $data->getString('empty', 'fallback'));
        self::assertSame(0, $data->getInt('zero', 5));
        self::assertSame(0.0, $data->getFloat('zero'));
        self::assertSame([], $data->getArray('array', ['fallback']));
        self::assertSame(1.25, $data->getFloat('float'));
        self::assertSame('fallback', $data->getString('missing', 'fallback'));
        self::assertSame(0, $data->getInt('missing', 0));
        self::assertFalse($data->getBool('missing', false));
        self::assertSame(1.5, $data->getFloat('missing', 1.5));
        self::assertSame([], $data->getArray('missing', []));
        self::assertFalse($data->has('missing'));
    }

    public static function getterCases(): iterable
    {
        yield ['getString', 123];
        yield ['getInt', '123'];
        yield ['getBool', 1];
        yield ['getFloat', '1.25'];
        yield ['getArray', new \stdClass()];
        yield ['getInt', null];
    }

    #[DataProvider('getterCases')]
    public function testTypedGettersRejectWrongTypesWithoutMutation(string $method, mixed $value): void
    {
        $data = new SessionData(['key' => $value]);
        try {
            $data->$method('key');
            self::fail('Invalid type was accepted.');
        } catch (AttributeTypeMismatchException) {
            self::assertTrue($data->has('key'));
            self::assertSame($value, $data->get('key'));
        }
    }

    public function testTypedMissingValueRaisesTheMissingAttributeError(): void
    {
        $this->expectException(AttributeNotFoundException::class);
        (new SessionData())->getBool('missing');
    }

    public function testPushDoesNotConvertExistingScalarOrNull(): void
    {
        $data = new SessionData(['scalar' => 0, 'null' => null, 'items' => ['a']]);
        $data->push('items', 'b');
        $data->push('new', null);
        self::assertSame(['a', 'b'], $data->getArray('items'));
        self::assertSame([null], $data->getArray('new'));

        foreach (['scalar', 'null'] as $key) {
            $original = $data->get($key);
            try {
                $data->push($key, 'unexpected');
                self::fail('Invalid append was accepted.');
            } catch (AttributeTypeMismatchException) {
                self::assertSame($original, $data->get($key));
            }
        }
    }

    public function testRememberDistinguishesNullFromAbsentAndPreservesFailure(): void
    {
        $data = new SessionData(['existing' => null]);
        $calls = 0;
        $callback = static function () use (&$calls): string {
            $calls++;
            return 'computed';
        };

        self::assertNull($data->remember('existing', $callback));
        self::assertSame(0, $calls);
        self::assertSame('computed', $data->remember('new', $callback));
        self::assertSame('computed', $data->remember('new', $callback));
        self::assertSame(1, $calls);

        $failure = new \RuntimeException('callback failed');
        try {
            $data->remember('failed', static fn () => throw $failure);
            self::fail('Failed callback was accepted.');
        } catch (\RuntimeException $error) {
            self::assertSame($failure, $error);
            self::assertFalse($data->has('failed'));
        }
    }

    public function testCollectionViewsAndClearRespectAttributeAndFlashBoundaries(): void
    {
        $data = new SessionData(['z' => null, 12 => 'numeric', 'a' => false], ['notice' => ['old']]);
        $data->flashMany('notice', ['new1', 'new2']);
        $data->flashMany('empty', []);
        self::assertSame(['z', 12, 'a'], $data->keys());
        self::assertSame(['z' => null, 12 => 'numeric', 'a' => false], iterator_to_array($data));
        self::assertCount(3, $data);
        self::assertSame(['old', 'new1', 'new2'], $data->peekFlashes('notice'));
        self::assertFalse($data->hasFlashes('empty'));
        self::assertTrue($data->hasFlashes('notice'));
        self::assertSame(['notice' => ['new1', 'new2']], $data->toArray()['_flash']);
        self::assertNull($data->pull('z'));
        self::assertFalse($data->has('z'));
        self::assertSame('fallback', $data->pull('missing', 'fallback'));
        $data->clearFlashes();
        self::assertFalse($data->hasFlashes('notice'));
        self::assertCount(2, $data);
        $data->flash('notice', 'again');
        $data->clear();
        self::assertTrue($data->isEmpty());
        self::assertSame([], $data->all());
        self::assertSame([], $data->peekAllFlashes());
    }

    public function testSignedCountersAndMissingKeys(): void
    {
        $data = new SessionData();
        self::assertSame(0, $data->increment('counter', 0));
        self::assertSame(-3, $data->increment('counter', -3));
        self::assertSame(2, $data->decrement('counter', -5));
        self::assertSame(-1, $data->decrement('missing'));
        self::assertSame(2, $data->getInt('counter'));
    }
}
