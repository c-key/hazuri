<?php
declare(strict_types=1);

namespace Tests\Infrastructure\Security;

use App\Domain\Model\ApiToken;
use App\Domain\Port\UserRepository;
use App\Infrastructure\Security\ApiTokenAuthenticator;
use PHPUnit\Framework\TestCase;

/**
 * London-Style (mockist) Tests für {@see ApiTokenAuthenticator}.
 *
 * Im Gegensatz zum klassischen Test wird hier der Port
 * {@see UserRepository} gemockt; geprüft werden ausschließlich die
 * Interaktionen (welche Methode mit welchen Argumenten wie oft
 * aufgerufen wird).
 */
final class ApiTokenAuthenticatorLondonTest extends TestCase
{
    public function testMalformedCredentialsNeverReachRepository(): void
    {
        $users = $this->createMock(\App\Domain\Port\UserRepository::class);
        $users->expects(self::never())->method('verify');
        $auth = new ApiTokenAuthenticator($users);
        self::assertNull($auth->authenticate(['authorization' => 'Bearer not valid'], 'alice'));
        self::assertNull($auth->authenticate(['authorization' => 'Bearer test'], '..'));
    }

    public function testReturnsApiTokenWhenRepositoryVerifies(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects(self::once())
            ->method('verify')
            ->with('alice', 'tok-123')
            ->willReturn(true);

        $auth = new ApiTokenAuthenticator($repo);
        $result = $auth->authenticate(['Authorization' => 'Bearer tok-123'], 'alice');

        self::assertInstanceOf(ApiToken::class, $result);
        self::assertSame('tok-123', $result->value());
    }

    public function testReturnsNullWhenRepositoryRejects(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects(self::once())
            ->method('verify')
            ->with('alice', 'wrong')
            ->willReturn(false);

        $auth = new ApiTokenAuthenticator($repo);

        self::assertNull(
            $auth->authenticate(['Authorization' => 'Bearer wrong'], 'alice')
        );
    }

    public function testDoesNotCallRepositoryWhenAuthorizationHeaderMissing(): void
    {
        $repo = $this->createMock(UserRepository::class);
        // Kernerwartung: ohne Header darf das Repository gar nicht erst befragt werden.
        $repo->expects(self::never())->method('verify');

        $auth = new ApiTokenAuthenticator($repo);

        self::assertNull($auth->authenticate([], 'alice'));
    }

    public function testDoesNotCallRepositoryWhenSchemeIsNotBearer(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects(self::never())->method('verify');

        $auth = new ApiTokenAuthenticator($repo);

        self::assertNull(
            $auth->authenticate(['Authorization' => 'Basic dXNlcjpwYXNz'], 'alice')
        );
    }

    public function testDoesNotCallRepositoryWhenUsernameEmpty(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects(self::never())->method('verify');

        $auth = new ApiTokenAuthenticator($repo);

        self::assertNull(
            $auth->authenticate(['Authorization' => 'Bearer tok'], '')
        );
    }
}
