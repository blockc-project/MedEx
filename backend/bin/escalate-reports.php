<?php

declare(strict_types=1);

// Cron job (optional): move overdue pharmacy reports to Customer Service.
//   */15 * * * * php /path/to/backend/bin/escalate-reports.php
// The API also runs this automatically while people use the app.

require dirname(__DIR__) . '/bootstrap.php';

$container = new MedEx\Core\Container();
if (!$container->db()->isConnected()) {
    fwrite(STDERR, "MySQL is not connected.\n");
    exit(1);
}
$container->schema()->ensure();
$count = $container->reportEscalation()->run();
echo "Auto-escalated {$count} overdue pharmacy report(s).\n";
