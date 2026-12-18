<?php
declare(strict_types=1);

namespace Tests\Application;

use App\Application\ResolveCollectionContext;
use App\Domain\Model\{ApiToken, CollectionId, Username};
use App\Domain\Port\CollectionCredentialLookup;
use PHPUnit\Framework\TestCase;

final class ResolveCollectionContextTest extends TestCase
{
    public function testRotationPreservesCollectionAndRevocationIsScopedToOneToken(): void
    {
        $alice = new Username('alice');
        $bob = new Username('bob');
        $old = new ApiToken('fixture-old');
        $next = new ApiToken('fixture-next');
        $aliceId = new CollectionId(str_repeat('a', 32));
        $bobId = new CollectionId(str_repeat('b', 32));
        $lookup = new class implements CollectionCredentialLookup {
            /** @var array<string, array<string, CollectionId>> */
            public array $bindings = [];

            public function findActiveCollection(string $usernameHash, #[\SensitiveParameter] string $tokenHash): ?CollectionId
            {
                return $this->bindings[$usernameHash][$tokenHash] ?? null;
            }
        };
        $lookup->bindings = [
            $alice->hash() => [$old->hash() => $aliceId, $next->hash() => $aliceId],
            $bob->hash() => [$old->hash() => $bobId],
        ];
        $resolve = new ResolveCollectionContext($lookup);

        self::assertSame($aliceId, $resolve->resolve($alice, $old)?->collectionId);
        self::assertSame($aliceId, $resolve->resolve($alice, $next)?->collectionId);
        self::assertNull($resolve->resolve($bob, $next));
        unset($lookup->bindings[$alice->hash()][$old->hash()]);
        self::assertNull($resolve->resolve($alice, $old));
        self::assertSame($aliceId, $resolve->resolve($alice, $next)?->collectionId);
        self::assertSame($bobId, $resolve->resolve($bob, $old)?->collectionId);
    }

    public function testRejectedLookupReceivesOnlyHashesExactlyOnce(): void
    {
        $lookup = $this->createMock(CollectionCredentialLookup::class);
        $lookup->expects(self::once())->method('findActiveCollection')
            ->with(hash('sha256', 'alice'), hash('sha256', 'fixture-unknown'))
            ->willReturn(null);

        self::assertNull((new ResolveCollectionContext($lookup))->resolve(new Username('alice'), new ApiToken('fixture-unknown')));
    }

    public function testLookupFailureDoesNotProduceAContext(): void
    {
        $error = new \RuntimeException('Lookup unavailable');
        $lookup = $this->createMock(CollectionCredentialLookup::class);
        $lookup->expects(self::once())->method('findActiveCollection')->willThrowException($error);
        $this->expectExceptionObject($error);

        (new ResolveCollectionContext($lookup))->resolve(new Username('alice'), new ApiToken('fixture-token'));
    }
}
