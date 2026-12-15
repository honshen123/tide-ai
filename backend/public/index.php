<?php
declare(strict_types=1);

namespace think;

require __DIR__ . '/../vendor/autoload.php';
\app\common\EnvLoader::load();
\app\common\SecurityConfig::assertProductionSecrets();

$http = (new App())->http;
$response = $http->run();
$response->send();
$http->end($response);
