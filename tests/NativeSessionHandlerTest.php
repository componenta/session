<?php

declare(strict_types=1);

namespace Componenta\Session\Tests;

use Componenta\Session\Exception\StorageException;
use Componenta\Session\SessionId;
use Componenta\Session\Storage\NativeSessionHandler;
use Componenta\Session\Storage\SessionStorageInterface;
use PHPUnit\Framework\TestCase;

final class NativeSessionHandlerTest extends TestCase
{
    public function testDoesNotClaimSessionStorageGuaranteesAndClosesEachOperation(): void
    {
        $native = $this->createMock(\SessionHandlerInterface::class);
        $native->expects(self::exactly(2))->method('open')->willReturn(true);
        $native->expects(self::exactly(2))->method('close')->willReturn(true);
        $native->expects(self::once())->method('write')->with('abc', 'data')->willReturn(true);
        $native->expects(self::once())->method('read')->with('abc')->willReturn('data');
        $adapter = new NativeSessionHandler($native);
        self::assertNotInstanceOf(SessionStorageInterface::class, $adapter);
        $adapter->write(new SessionId('abc'), 'data');
        self::assertSame('data', $adapter->read(new SessionId('abc')));
    }

    public function testFailedReadStillClosesHandler(): void
    {
        $native = $this->createMock(\SessionHandlerInterface::class);
        $native->expects(self::once())->method('open')->willReturn(true);
        $native->expects(self::once())->method('close')->willReturn(true);
        $native->expects(self::once())->method('read')->willReturn(false);
        $this->expectException(StorageException::class);
        (new NativeSessionHandler($native))->read(new SessionId('abc'));
    }

    public function testCloseFailurePreventsReusingTheHandler(): void
    {
        $native = $this->createMock(\SessionHandlerInterface::class);
        $native->expects(self::once())->method('open')->willReturn(true);
        $native->expects(self::once())->method('write')->with('abc', 'data')->willReturn(true);
        $native->expects(self::once())->method('close')->willReturn(false);
        $adapter = new NativeSessionHandler($native);
        $id = new SessionId('abc');

        try {
            $adapter->write($id, 'data');
            self::fail('Failed close was accepted.');
        } catch (StorageException $error) {
            self::assertStringContainsString('close', $error->getMessage());
        }

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('cannot be reused');
        $adapter->write($id, 'data');
    }

    public function testReadAbsenceAndGarbageCollectionZeroAreNotFailures(): void
    {
        $native = $this->createMock(\SessionHandlerInterface::class);
        $native->expects(self::exactly(3))->method('open')->willReturn(true);
        $native->expects(self::exactly(3))->method('close')->willReturn(true);
        $native->expects(self::once())->method('read')->with('abc')->willReturn('');
        $native->expects(self::once())->method('destroy')->with('abc')->willReturn(true);
        $native->expects(self::once())->method('gc')->with(60)->willReturn(0);
        $adapter = new NativeSessionHandler($native);
        $id = new SessionId('abc');

        self::assertFalse($adapter->exists($id));
        self::assertSame(0, $adapter->gc(60));
        $adapter->destroy($id);
    }

    public function testOpenFailureDoesNotExecuteOrCloseTheOperation(): void
    {
        $native = $this->createMock(\SessionHandlerInterface::class);
        $native->expects(self::once())->method('open')->willReturn(false);
        $native->expects(self::never())->method('read');
        $native->expects(self::never())->method('close');
        $this->expectException(StorageException::class);
        (new NativeSessionHandler($native))->read(new SessionId('abc'));
    }

    public function testOperationFailureWithSuccessfulCloseAllowsRetry(): void
    {
        $native = $this->createMock(\SessionHandlerInterface::class);
        $native->expects(self::exactly(2))->method('open')->willReturn(true);
        $native->expects(self::exactly(2))->method('close')->willReturn(true);
        $native->expects(self::exactly(2))->method('gc')->with(60)->willReturnOnConsecutiveCalls(false, 2);
        $adapter = new NativeSessionHandler($native);

        try {
            $adapter->gc(60);
            self::fail('Failed GC was accepted.');
        } catch (StorageException) {
            self::assertSame(2, $adapter->gc(60));
        }
    }
}
