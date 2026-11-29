<?php

declare(strict_types=1);

namespace Componenta\Session\Tests;

use Componenta\Session\Exception\AttributeNotFoundException;
use Componenta\Session\Exception\AttributeTypeMismatchException;
use Componenta\Session\SessionData;
use PHPUnit\Framework\TestCase;

final class SessionDataTest extends TestCase
{
    public function testStoresAndReadsAttributes(): void
    {
        $data = new SessionData(['name' => 'Ada', 'count' => 1]);

        self::assertSame('Ada', $data->getString('name'));
        self::assertSame(1, $data->getInt('count'));
        self::assertTrue($data->has('name'));
        self::assertSame(['name' => 'Ada'], $data->only('name'));
        self::assertSame(['count' => 1], $data->except('name'));
    }

    public function testThrowsForMissingAndMismatchedAttributes(): void
    {
        $data = new SessionData(['name' => 'Ada']);

        $this->expectException(AttributeTypeMismatchException::class);
        $data->getInt('name');
    }

    public function testPullRemovesAttribute(): void
    {
        $data = new SessionData(['token' => 'abc']);

        self::assertSame('abc', $data->pull('token'));
        self::assertFalse($data->has('token'));
    }

    public function testMissingAttributeThrowsWithoutDefault(): void
    {
        $this->expectException(AttributeNotFoundException::class);

        (new SessionData())->get('missing');
    }

    public function testFlashMessagesAreSerializedForNextRequest(): void
    {
        $data = new SessionData();
        $data->flash('success', 'Saved');

        self::assertSame(['Saved'], $data->peekFlashes('success'));

        $restored = SessionData::fromArray($data->toArray());

        self::assertSame(['Saved'], $restored->getFlashes('success'));
        self::assertSame([], $restored->getFlashes('success'));
    }

    public function testConsumedNewFlashesAreNotPersisted(): void
    {
        $data = new SessionData();
        $data->flash('notice', 'first');
        self::assertSame(['first'], $data->getFlashes('notice'));
        self::assertSame([], $data->getFlashes('notice'));
        self::assertFalse(SessionData::fromArray($data->toArray())->hasFlashes('notice'));
    }

    public function testReflashPreservesOldThenNewOrder(): void
    {
        $data = new SessionData(flashCurrent: ['notice' => ['old']]);
        $data->flash('notice', 'new');
        $data->reflash();
        self::assertSame(['old', 'new'], SessionData::fromArray($data->toArray())->getFlashes('notice'));
    }

    public function testInvalidBatchLeavesExistingFlashDataUntouched(): void
    {
        $data = new SessionData();
        $data->flash('notice', 'existing');
        try {
            $data->flashMany('notice', ['valid', 123]);
            self::fail('Invalid flash batch accepted.');
        } catch (\InvalidArgumentException) {
            self::assertSame(['existing'], $data->peekFlashes('notice'));
        }
    }

    public function testGetAllConsumesBothCurrentAndNewFlashes(): void
    {
        $data = new SessionData(flashCurrent: ['a' => ['old']]);
        $data->flash('b', 'new');
        self::assertSame(['a' => ['old'], 'b' => ['new']], $data->getAllFlashes());
        self::assertSame([], $data->getAllFlashes());
        self::assertTrue($data->isEmpty());
    }

    public function testFlashConstructorDoesNotRetainCallerOwnedScalarReferences(): void
    {
        $message = 'original';
        $data = new SessionData(flashCurrent: ['notice' => [&$message]]);
        $message = 123;
        self::assertSame(['original'], $data->peekFlashes('notice'));
    }
}
