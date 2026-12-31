<?php

declare(strict_types=1);

namespace Componenta\Session\Tests;

use Componenta\Session\Exception\StorageException;
use Componenta\Session\SessionId;
use Componenta\Session\Storage\NativeSessionHandler;
use Componenta\Session\Storage\SessionStorageInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NativeSessionHandlerTest extends TestCase
{
    public function testDoesNotClaimSessionStorageGuaranteesAndClosesEachOperation(): void
    {
        $native = $this->createMock(\SessionHandler::class);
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
        $native = $this->createMock(\SessionHandler::class);
        $native->expects(self::once())->method('open')->willReturn(true);
        $native->expects(self::once())->method('close')->willReturn(true);
        $native->expects(self::once())->method('read')->willReturn(false);
        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('Failed to read session.');
        (new NativeSessionHandler($native))->read(new SessionId('abc'));
    }

    #[DataProvider('failedWrites')]
    public function testARejectedMutationClosesTheHandler(string $method): void
    {
        $native = $this->createMock(\SessionHandler::class);
        $native->expects(self::once())->method('open')->willReturn(true);
        $native->expects(self::once())->method('close')->willReturn(true);
        $native->expects(self::once())->method($method)->willReturn(false);
        $id = new SessionId('abc');
        $adapter = new NativeSessionHandler($native);

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage("Failed to $method session.");
        match ($method) {
            'write' => $adapter->write($id, 'data'),
            'destroy' => $adapter->destroy($id),
        };
    }

    /** @return iterable<string,array{string}> */
    public static function failedWrites(): iterable
    {
        yield 'write' => ['write'];
        yield 'destroy' => ['destroy'];
    }

    public function testInvalidGarbageCollectionLifetimeNeverOpensTheHandler(): void
    {
        $native = $this->createMock(\SessionHandler::class);
        $native->expects(self::never())->method('open');

        $this->expectException(\InvalidArgumentException::class);
        (new NativeSessionHandler($native))->gc(0);
    }

    public function testSimultaneousOperationAndCloseFailuresRetainTheOperationCause(): void
    {
        $fault = new \RuntimeException('Native read failed');
        $native = $this->createMock(\SessionHandler::class);
        $native->expects(self::once())->method('open')->willReturn(true);
        $native->expects(self::once())->method('read')->willThrowException($fault);
        $native->expects(self::once())->method('close')->willReturn(false);
        $adapter = new NativeSessionHandler($native);

        try {
            $adapter->read(new SessionId('abc'));
            self::fail('Both failures were hidden.');
        } catch (StorageException $failure) {
            self::assertSame('Native session operation and close both failed.', $failure->getMessage());
            self::assertSame($fault, $failure->getPrevious());
        }
    }

    public function testCallbackCannotReenterTheSameHandler(): void
    {
        $native = $this->createMock(\SessionHandler::class);
        $native->expects(self::once())->method('open')->willReturn(true);
        $native->expects(self::once())->method('close')->willReturn(true);
        $adapter = new NativeSessionHandler($native);
        $id = new SessionId('abc');
        $native->expects(self::once())->method('read')->willReturnCallback(static function () use ($adapter, $id): string {
            try {
                $adapter->read($id);
                self::fail('A native session operation was allowed to reenter.');
            } catch (StorageException $failure) {
                self::assertSame('Native session handler is already in use.', $failure->getMessage());
            }
            return 'available';
        });

        self::assertSame('available', $adapter->read($id));
    }

    public function testCloseFailurePreventsReusingTheHandler(): void
    {
        $native = $this->createMock(\SessionHandler::class);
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
        $native = $this->createMock(\SessionHandler::class);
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
        $native = $this->createMock(\SessionHandler::class);
        $native->expects(self::once())->method('open')->willReturn(false);
        $native->expects(self::never())->method('read');
        $native->expects(self::never())->method('close');
        $this->expectException(StorageException::class);
        (new NativeSessionHandler($native))->read(new SessionId('abc'));
    }

    public function testThrownReadFailureRetainsItsCauseAndAllowsRetryAfterClose(): void
    {
        $cause = new \RuntimeException('Temporary read failure');
        $native = $this->createStub(\SessionHandler::class);
        $native->method('open')->willReturn(true);
        $native->method('close')->willReturn(true);
        $native->method('read')->willReturnOnConsecutiveCalls($this->throwException($cause), 'available');
        $adapter = new NativeSessionHandler($native);
        $id = new SessionId('abc');

        try {
            $adapter->read($id);
            self::fail('The failed read was accepted.');
        } catch (StorageException $failure) {
            self::assertSame($cause, $failure->getPrevious());
        }
        self::assertSame('available', $adapter->read($id));
    }

    public function testNativeCollectionAcceptsOneSecondAndRejectsNegativeCounts(): void
    {
        $native = $this->createStub(\SessionHandler::class);
        $native->method('open')->willReturn(true);
        $native->method('close')->willReturn(true);
        $native->method('gc')->willReturnOnConsecutiveCalls(1, -1);
        $adapter = new NativeSessionHandler($native);

        self::assertSame(1, $adapter->gc(1));
        $this->expectException(StorageException::class);
        $adapter->gc(1);
    }

    public function testOperationFailureWithSuccessfulCloseAllowsRetry(): void
    {
        $native = $this->createMock(\SessionHandler::class);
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
