<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

$app = new Illuminate\Foundation\Application(__DIR__);

foreach (require __DIR__ . '/bootstrap/providers.php' as $provider) {
    $app->register($provider);
}

$app->boot();
$logger = $app->make(Psr\Log\LoggerInterface::class);
if (!$logger instanceof Monolog\Logger) {
    throw new RuntimeException('The fixture provider did not bind Monolog.');
}
$logger->info('Dependency purpose fixture');
echo "Laravel provider and logger binding OK\n";

$config = new Illuminate\Config\Repository(['dpe' => require __DIR__ . '/config/dpe.php']);
$configuredLogger = $config->get('dpe.logger_class');
if (!$logger instanceof $configuredLogger) {
    throw new RuntimeException('The container logger does not match the configured class alias.');
}
echo "Configured logger class alias OK\n";
