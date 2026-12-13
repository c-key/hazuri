<?php
declare(strict_types=1);

namespace Tests\Application;

use App\Application\SaveUrlService;
use App\Domain\Model\ApiToken;
use App\Domain\Model\Url;
use App\Domain\Model\Username;
use App\Domain\Port\UrlRepository;
use PHPUnit\Framework\TestCase;

/**
 * London-Style (mockist) Tests für {@see SaveUrlService}.
 *
 * Fokus liegt auf den Interaktionen zwischen dem Service und seinem
 * Kollaborator (Port {@see UrlRepository}). Es wird kein echtes Dateisystem
 * benutzt – stattdessen werden Erwartungen an die Aufrufe gestellt
 * (Verhalten statt Zustand).
 */
final class SaveUrlServiceLondonTest extends TestCase
{
    private Username $user;
    private ApiToken $token;
    private Url $url;

    protected function setUp(): void
    {
        $this->user  = new Username('alice');
        $this->token = new ApiToken('s3cret-token');
        $this->url   = new Url('https://example.com/foo');
    }

    public function testSavesUrlWhenItDoesNotExistYet(): void
    {
        $repo = $this->createMock(UrlRepository::class);

        $repo->expects(self::once())
            ->method('exists')
            ->with(
                self::identicalTo($this->user),
                self::identicalTo($this->token),
                self::identicalTo($this->url),
            )
            ->willReturn(false);

        $repo->expects(self::once())
            ->method('save')
            ->with(
                self::identicalTo($this->user),
                self::identicalTo($this->token),
                self::identicalTo($this->url),
            );

        $service = new SaveUrlService($repo);

        self::assertTrue($service->save($this->user, $this->token, $this->url));
    }

    public function testDoesNotSaveWhenUrlAlreadyExists(): void
    {
        $repo = $this->createMock(UrlRepository::class);

        $repo->expects(self::once())
            ->method('exists')
            ->willReturn(true);

        // Wichtigste London-Erwartung: save() darf NICHT aufgerufen werden.
        $repo->expects(self::never())
            ->method('save');

        $service = new SaveUrlService($repo);

        self::assertFalse($service->save($this->user, $this->token, $this->url));
    }

    public function testExistsIsCalledBeforeSave(): void
    {
        $repo = $this->createMock(UrlRepository::class);

        $calls = [];
        $repo->method('exists')
            ->willReturnCallback(function () use (&$calls): bool {
                $calls[] = 'exists';
                return false;
            });
        $repo->method('save')
            ->willReturnCallback(function () use (&$calls): void {
                $calls[] = 'save';
            });

        (new SaveUrlService($repo))->save($this->user, $this->token, $this->url);

        self::assertSame(['exists', 'save'], $calls);
    }
}
