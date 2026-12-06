<?php

declare(strict_types=1);

namespace MedEx\Core;

use MedEx\Auth\Authenticator;
use MedEx\Auth\PasswordHasher;
use MedEx\Auth\RateLimiter;
use MedEx\Auth\TokenService;
use MedEx\Services\AuditLog;
use MedEx\Services\InventoryLedger;
use MedEx\Services\Notifier;
use MedEx\Services\PayMongoService;
use MedEx\Services\RealtimeBus;
use MedEx\Services\ReportEscalationService;
use MedEx\Services\UploadService;

/**
 * Creates the shared services once per request and hands them to controllers
 * (simple dependency injection: controllers ask for what they need, nothing is global).
 */
final class Container
{
    private array $instances = [];

    public function __construct(private readonly ?Database $database = null)
    {
    }

    public function db(): Database
    {
        return $this->once(Database::class, fn () => $this->database ?? Database::fromEnv());
    }

    public function tokens(): TokenService
    {
        return $this->once(TokenService::class, fn () => new TokenService($this->db()));
    }

    public function passwords(): PasswordHasher
    {
        return $this->once(PasswordHasher::class, fn () => new PasswordHasher());
    }

    public function rateLimiter(): RateLimiter
    {
        return $this->once(RateLimiter::class, fn () => new RateLimiter($this->db()));
    }

    public function authenticator(): Authenticator
    {
        return $this->once(Authenticator::class, fn () => new Authenticator($this->db(), $this->tokens()));
    }

    public function realtime(): RealtimeBus
    {
        return $this->once(RealtimeBus::class, fn () => new RealtimeBus($this->db()));
    }

    public function notifier(): Notifier
    {
        return $this->once(Notifier::class, fn () => new Notifier($this->db()));
    }

    public function inventory(): InventoryLedger
    {
        return $this->once(InventoryLedger::class, fn () => new InventoryLedger($this->db(), $this->notifier()));
    }

    public function audit(): AuditLog
    {
        return $this->once(AuditLog::class, fn () => new AuditLog($this->db()));
    }

    public function uploads(): UploadService
    {
        return $this->once(UploadService::class, fn () => new UploadService());
    }

    public function payMongo(): PayMongoService
    {
        return $this->once(PayMongoService::class, fn () => new PayMongoService());
    }

    public function reportEscalation(): ReportEscalationService
    {
        return $this->once(ReportEscalationService::class, fn () => new ReportEscalationService($this->db(), $this->realtime()));
    }

    public function schema(): SchemaManager
    {
        return $this->once(SchemaManager::class, fn () => new SchemaManager($this->db()));
    }

    private function once(string $key, callable $factory): mixed
    {
        return $this->instances[$key] ??= $factory();
    }
}
