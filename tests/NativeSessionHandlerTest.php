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

    public function testCloseFailureIsReportedRatherThanReturningSuccess(): void
    {
        $native = $this->createMock(\SessionHandlerInterface::class);
        $native->method('open')->willReturn(true);
        $native->method('write')->willReturn(true);
        $native->method('close')->willReturn(false);
        $this->expectException(StorageException::class);
        (new NativeSessionHandler($native))->write(new SessionId('abc'), 'data');
    }
}
