<?php
declare(strict_types=1);
namespace Tests\Application;

use App\Application\SaveUrlService;
use App\Domain\Model\{ApiToken, Url, Username};
use App\Domain\Port\{DuplicateUrl, UrlRepository};
use App\Shared\Result\Result;
use PHPUnit\Framework\TestCase;

final class SaveUrlServiceLondonTest extends TestCase
{
    private Username $user;
    private ApiToken $token;
    private Url $url;

    protected function setUp(): void
    {
        $this->user = new Username('alice');
        $this->token = new ApiToken('test');
        $this->url = new Url('https://example.com/foo');
    }

    public function testSavesOnlyAfterCheckingExistence(): void
    {
        $repo = $this->createMock(UrlRepository::class);
        $checked = false;
        $repo->expects(self::once())->method('exists')->with($this->user, $this->token, $this->url)
            ->willReturnCallback(static function () use (&$checked): bool {
                $checked = true;
                return false;
            });
        $repo->expects(self::once())->method('save')->with($this->user, $this->token, $this->url)
            ->willReturnCallback(function () use (&$checked): Result {
                self::assertTrue($checked);
                return Result::success($this->url);
            });
        self::assertTrue((new SaveUrlService($repo))->save($this->user, $this->token, $this->url)->isSuccess());
    }

    public function testDoesNotSaveKnownDuplicate(): void
    {
        $repo = $this->createMock(UrlRepository::class);
        $repo->expects(self::once())->method('exists')->willReturn(true);
        $repo->expects(self::never())->method('save');
        $result = (new SaveUrlService($repo))->save($this->user, $this->token, $this->url);
        self::assertEquals(Result::failure(DuplicateUrl::AlreadyExists), $result);
    }

    public function testConcurrentConflictPassesThrough(): void
    {
        $repo = $this->createStub(UrlRepository::class);
        $repo->method('exists')->willReturn(false);
        $conflict = Result::failure(DuplicateUrl::AlreadyExists);
        $repo->method('save')->willReturn($conflict);
        self::assertSame($conflict, (new SaveUrlService($repo))->save($this->user, $this->token, $this->url));
    }

    public function testStorageFailureIsNotADuplicate(): void
    {
        $repo = $this->createStub(UrlRepository::class);
        $repo->method('exists')->willReturn(false);
        $repo->method('save')->willThrowException(new \RuntimeException('disk error'));
        $this->expectException(\RuntimeException::class);
        (new SaveUrlService($repo))->save($this->user, $this->token, $this->url);
    }
}
