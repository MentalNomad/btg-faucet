<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

require __DIR__ . '/../app.php';
try {
    $config = faucet_config();
    $report = faucet_service($config)->recover();
    echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, "Recovery stopped. Check the instance configuration, claim database and Core identity.\n");
    exit(1);
}
