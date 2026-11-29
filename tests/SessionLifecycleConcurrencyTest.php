<?php

declare(strict_types=1);

namespace Componenta\Session\Tests;

use Componenta\Clock\FrozenClock;
use Componenta\Session\Exception\SessionConflictException;
use Componenta\Session\Middleware\SessionMiddleware;
use Componenta\Session\SessionConfig;
use Componenta\Session\SessionId;
use Componenta\Session\SessionIdGeneratorInterface;
use Componenta\Session\SessionManager;
use Componenta\Session\Storage\ArraySessionStorage;
use Componenta\Session\Storage\FileSessionStorage;
use Componenta\Session\Storage\SessionStorageInterface;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class SessionLifecycleConcurrencyTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/componenta-session-' . bin2hex(random_bytes(16));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public static function backends(): iterable
    {
        yield 'array' => [false];
        yield 'file' => [true];
    }

    /** @return array{SessionManager, SessionManager, SessionStorageInterface, FrozenClock} */
    private function managers(bool $file): array
    {
        $clock = new FrozenClock('2030-01-01', 'UTC');
        $storage = $file ? new FileSessionStorage($this->directory, clock: $clock) : new ArraySessionStorage($clock);
        $other = $file ? new FileSessionStorage($this->directory, clock: $clock) : $storage;
        return [new SessionManager($storage, clock: $clock), new SessionManager($other, clock: $clock), $storage, $clock];
    }

    #[DataProvider('backends')]
    public function testConcurrentUpdateCannotOverwriteCommittedData(bool $file): void
    {
        [$first, $second] = $this->managers($file);
        $session = $first->start();
        $first->save($session);
        $stale = $second->start($session->id);
        $session->data->set('value', 'committed');
        $first->save($session);
        $stale->data->set('value', 'stale');

        try {
            $second->save($stale);
            self::fail('Stale save succeeded.');
        } catch (SessionConflictException) {
            self::assertSame('committed', $first->start($session->id)->data->get('value'));
        }
    }

    #[DataProvider('backends')]
    public function testConcurrentDestroyCannotBeUndoneByStaleSave(bool $file): void
    {
        [$first, $second, $storage] = $this->managers($file);
        $session = $first->start();
        $first->save($session);
        $stale = $second->start($session->id);
        $first->destroy($session);
        $first->save($session);
        self::assertTrue($first->isDestroyed($session));
        self::assertFalse($storage->exists($session->id));
        try {
            $second->save($stale);
            self::fail('Destroyed session was restored.');
        } catch (SessionConflictException) {
            self::assertFalse($storage->exists($session->id));
        }
    }

    #[DataProvider('backends')]
    public function testRegenerationPersistsBeforeInvalidatingOldId(bool $file): void
    {
        [$first, $second, $storage] = $this->managers($file);
        $session = $first->start();
        $session->data->set('value', 'before');
        $first->save($session);
        $old = $session->id;
        $stale = $second->start($old);
        $session->data->set('value', 'after');
        $first->regenerate($session);
        self::assertFalse($old->equals($session->id));
        self::assertFalse($storage->exists($old));
        self::assertSame('after', $second->start($session->id)->data->get('value'));
        $first->save($session);
        try {
            $second->save($stale);
            self::fail('Stale ID was restored.');
        } catch (SessionConflictException) {
            self::assertFalse($storage->exists($old));
        }
    }

    #[DataProvider('backends')]
    public function testRegenerationCollisionLeavesOriginalSessionUnchanged(bool $file): void
    {
        [$first, , $storage, $clock] = $this->managers($file);
        $session = $first->start();
        $first->save($session);
        $occupied = new SessionId('occupied');
        $storage->write($occupied, 'other', 60);
        $generator = new class ($occupied) implements SessionIdGeneratorInterface {
            public function __construct(private SessionId $id) {}
            public function generate(): SessionId { return $this->id; }
        };
        $manager = new SessionManager($storage, idGenerator: $generator, clock: $clock);
        $original = $manager->start($session->id);
        try {
            $manager->regenerate($original);
            self::fail('Rotation overwrote an occupied ID.');
        } catch (SessionConflictException) {
            self::assertTrue($session->id->equals($original->id));
            self::assertTrue($storage->exists($session->id));
            self::assertSame('other', $storage->read($occupied));
        }
    }

    public function testMetadataUsesClock(): void
    {
        $clock = new FrozenClock('2030-01-01', 'UTC');
        $manager = new SessionManager(new ArraySessionStorage($clock), clock: $clock);
        $session = $manager->start();
        $created = $clock->now()->getTimestamp();
        self::assertSame($created, $session->metadata->createdAt->getTimestamp());
        $manager->save($session);
        $clock->advance('+15 seconds');
        $resumed = $manager->start($session->id);
        self::assertSame($created, $resumed->metadata->createdAt->getTimestamp());
        self::assertSame($created + 15, $resumed->metadata->lastUsedAt->getTimestamp());
    }

    public function testMiddlewareExpiresDestroyedSessionInsteadOfSavingIt(): void
    {
        $storage = new ArraySessionStorage();
        $manager = new SessionManager($storage, config: new SessionConfig(gcProbability: 0));
        $session = $manager->start();
        $manager->save($session);
        $middleware = new SessionMiddleware($manager);
        $handler = new class ($manager) implements RequestHandlerInterface {
            public function __construct(private SessionManager $manager) {}
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->manager->destroy($request->getAttribute(SessionMiddleware::REQUEST_ATTRIBUTE));
                return new Response();
            }
        };
        $request = (new ServerRequest('GET', '/'))->withCookieParams(['__Host-id' => $session->id->value]);
        $response = $middleware->process($request, $handler);
        self::assertStringContainsString('Max-Age=0', $response->getHeaderLine('Set-Cookie'));
        self::assertFalse($storage->exists($session->id));
    }
}
