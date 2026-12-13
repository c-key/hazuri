<?php
declare(strict_types=1);

namespace Tests\Infrastructure\Security;

use App\Domain\Model\ApiToken;
use App\Infrastructure\Persistence\FileUserRepository;
use App\Infrastructure\Security\ApiTokenAuthenticator;
use PHPUnit\Framework\TestCase;

final class ApiTokenAuthenticatorTest extends TestCase
{
    private string $baseDir;

    protected function setUp(): void
    {
        $this->baseDir = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'auth_' . bin2hex(random_bytes(6));
        mkdir($this->baseDir, 0775, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->baseDir)) {
            return;
        }
        foreach (scandir($this->baseDir) ?: [] as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            $p = $this->baseDir . DIRECTORY_SEPARATOR . $e;
            if (is_dir($p)) {
                @rmdir($p);
            } else {
                @unlink($p);
            }
        }
        @rmdir($this->baseDir);
    }

    private function createUser(string $user, string $token): void
    {
        $dir = $this->baseDir . DIRECTORY_SEPARATOR
            . hash('sha256', $user) . '_' . hash('sha256', $token);
        mkdir($dir, 0775, true);
    }

    private function makeAuth(): ApiTokenAuthenticator
    {
        return new ApiTokenAuthenticator(new FileUserRepository($this->baseDir));
    }

    public function testAuthenticatesValidBearerToken(): void
    {
        $this->createUser('alice', 'my-secret-token');
        $auth = $this->makeAuth();

        $result = $auth->authenticate(['Authorization' => 'Bearer my-secret-token'], 'alice');

        self::assertInstanceOf(ApiToken::class, $result);
        self::assertSame('my-secret-token', $result->value());
    }

    public function testAcceptsLowerCaseHeaderName(): void
    {
        $this->createUser('alice', 'tok');
        $auth = $this->makeAuth();

        self::assertNotNull($auth->authenticate(['authorization' => 'Bearer tok'], 'alice'));
    }

    public function testAcceptsCaseInsensitiveBearerPrefix(): void
    {
        $this->createUser('alice', 'tok');
        $auth = $this->makeAuth();

        self::assertNotNull($auth->authenticate(['Authorization' => 'bearer tok'], 'alice'));
        self::assertNotNull($auth->authenticate(['Authorization' => 'BEARER tok'], 'alice'));
    }

    public function testRejectsMissingHeader(): void
    {
        $this->createUser('alice', 'tok');
        $auth = $this->makeAuth();

        self::assertNull($auth->authenticate([], 'alice'));
    }

    public function testRejectsNonBearerScheme(): void
    {
        $this->createUser('alice', 'tok');
        $auth = $this->makeAuth();

        self::assertNull($auth->authenticate(['Authorization' => 'Basic dG9rOg=='], 'alice'));
    }

    public function testRejectsEmptyToken(): void
    {
        $this->createUser('alice', 'tok');
        $auth = $this->makeAuth();

        self::assertNull($auth->authenticate(['Authorization' => 'Bearer '], 'alice'));
    }

    public function testRejectsEmptyUsername(): void
    {
        $this->createUser('alice', 'tok');
        $auth = $this->makeAuth();

        self::assertNull($auth->authenticate(['Authorization' => 'Bearer tok'], ''));
    }

    public function testRejectsWrongToken(): void
    {
        $this->createUser('alice', 'right');
        $auth = $this->makeAuth();

        self::assertNull($auth->authenticate(['Authorization' => 'Bearer wrong'], 'alice'));
    }

    public function testRejectsUnknownUser(): void
    {
        $this->createUser('alice', 'tok');
        $auth = $this->makeAuth();

        self::assertNull($auth->authenticate(['Authorization' => 'Bearer tok'], 'bob'));
    }

    public function testRejectsTokenWithControlCharactersEvenIfDirExists(): void
    {
        // Falls jemand manuell ein Verzeichnis für einen ungültigen Token-Klartext
        // angelegt hat, darf der ApiToken-VO-Check trotzdem ablehnen.
        $bad = "abc\ndef";
        $this->createUser('alice', $bad);
        $auth = $this->makeAuth();

        self::assertNull($auth->authenticate(['Authorization' => 'Bearer ' . $bad], 'alice'));
    }
}
