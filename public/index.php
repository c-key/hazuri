<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

// Chris (bc6c9cae3f1915993b4f97184a141b711e2f7b8893d5f99238e8e7a89ffc71bb)
// 9ea69b74-88cd-4770-949b-3dd271b68fe7 (c7fb9d6ff1ccf7004a540f37978887acb61c248daf61f5eaf1966fabd83078ad)

(new App\Bootstrap(
    projectDir: dirname(__DIR__),
    isProd: ($_SERVER['APP_ENV'] ?? 'dev') === 'prod',
))->run();
