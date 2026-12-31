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

    public function testSignedCounterStepsCanReachEitherIntegerLimit(): void
    {
        $data = new SessionData(['up' => PHP_INT_MAX - 2, 'down' => PHP_INT_MIN + 2]);
        self::assertSame(PHP_INT_MAX, $data->increment('up', 2));
        self::assertSame(PHP_INT_MIN, $data->increment('down', -2));

        $data->set('up', PHP_INT_MAX - 2);
        $data->set('down', PHP_INT_MIN + 2);
        self::assertSame(PHP_INT_MAX, $data->decrement('up', -2));
        self::assertSame(PHP_INT_MIN, $data->decrement('down', 2));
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

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function malformedSessionData(): iterable
    {
        yield 'non-array attributes' => [['_attributes' => false, '_flash' => []]];
        yield 'missing flashes' => [['_attributes' => []]];
        yield 'scalar flash group' => [['_attributes' => [], '_flash' => ['notice' => 'saved']]];
        yield 'sparse flash list' => [['_attributes' => [], '_flash' => ['notice' => [1 => 'saved']]]];
    }

    #[DataProvider('malformedSessionData')]
    public function testRestoringMalformedDataFailsWithoutDroppingInvalidFields(array $stored): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SessionData::fromArray($stored);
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

    public function testBatchedFlashesAppendWithoutReplacingEitherGeneration(): void
    {
        $data = new SessionData(flashCurrent: ['notice' => ['old']]);
        self::assertFalse($data->isEmpty());
        self::assertTrue($data->hasFlashes('notice'));

        $data->flash('notice', 'first');
        $data->flash('notice', 'second');
        $data->flashMany('notice', ['third', 'fourth']);
        self::assertSame(['old', 'first', 'second', 'third', 'fourth'], $data->peekFlashes('notice'));

        $restored = SessionData::fromArray($data->toArray());
        self::assertSame(['first', 'second', 'third', 'fourth'], $restored->getFlashes('notice'));
        self::assertTrue($restored->isEmpty());
    }

    public function testDebugInfoReportsOnlyCountsAcrossBothFlashGenerations(): void
    {
        $data = new SessionData(
            ['user' => 'Ada', 'email' => 'ada@example.test'],
            ['notice' => ['shown']],
            ['notice' => ['queued'], 'warning' => ['pending']],
        );

        self::assertSame(['attributes' => 2, 'flashTypes' => 2], $data->__debugInfo());
        self::assertSame(['shown', 'queued'], $data->peekAllFlashes()['notice']);
    }

    public function testNewFlashMakesAnAttributeFreeSessionNonEmptyUntilConsumed(): void
    {
        $data = new SessionData();
        $data->flash('notice', 'saved');

        self::assertFalse($data->isEmpty());
        self::assertTrue($data->hasFlashes('notice'));
        self::assertSame(['notice' => ['saved']], $data->getAllFlashes());
        self::assertTrue($data->isEmpty());
    }

    public function testCountersReachEitherIntegerLimitAndAcceptAZeroStepAtThatLimit(): void
    {
        $data = new SessionData(['high' => PHP_INT_MAX - 1, 'low' => PHP_INT_MIN + 1]);

        self::assertSame(PHP_INT_MAX, $data->increment('high'));
        self::assertSame(PHP_INT_MAX, $data->increment('high', 0));
        self::assertSame(PHP_INT_MIN, $data->decrement('low'));
        self::assertSame(PHP_INT_MIN, $data->decrement('low', 0));
        self::assertSame(PHP_INT_MAX - 1, $data->decrement('high'));
        self::assertSame(PHP_INT_MAX, $data->decrement('high', -1));
        self::assertSame(PHP_INT_MIN + 1, $data->increment('low'));
        self::assertSame(PHP_INT_MIN, $data->increment('low', -1));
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
