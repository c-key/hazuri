<?php
declare(strict_types=1);

namespace App;

use App\Infrastructure\Http\HttpKernel;
use DI\ContainerBuilder;
use Psr\Container\ContainerInterface;

final class Bootstrap
{
    public function __construct(
        private readonly string $projectDir,
        private readonly bool $isProd = false,
    ) {}

    public function buildContainer(): ContainerInterface
    {
        $builder = new ContainerBuilder();
        $builder->useAutowiring(true);
        $builder->addDefinitions($this->projectDir . '/config/container.php');

        if ($this->isProd) {
            $builder->enableCompilation($this->projectDir . '/var/cache');
            $builder->writeProxiesToFile(true, $this->projectDir . '/var/cache/proxies');
        }

        return $builder->build();
    }

    public function run(): void
    {
        $this->buildContainer()->get(HttpKernel::class)->run();
    }
}
