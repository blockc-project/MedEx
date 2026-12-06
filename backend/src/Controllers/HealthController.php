<?php

declare(strict_types=1);

namespace MedEx\Controllers;

use MedEx\Core\Config;
use MedEx\Http\Request;
use MedEx\Http\Response;

/** GET /api/health — is the API up, is the database connected, which payment mode is active. */
final class HealthController extends Controller
{
    public function show(Request $request): Response
    {
        $configured = $this->db->isConfigured();
        return $this->ok([
            'service' => 'MedEx PHP API',
            'phase' => 'php_oop_mysql',
            'runtime' => 'PHP ' . PHP_VERSION,
            'databaseEngine' => 'mysql',
            'databaseConfigured' => $configured,
            'databaseConnected' => $configured && $this->db->isConnected(),
            'paymongoMode' => $this->container->payMongo()->mode(),
            'webhookConfigured' => Config::payMongoWebhookSecret() !== null,
            'timestamp' => gmdate('Y-m-d\TH:i:s.v\Z'),
        ]);
    }
}
