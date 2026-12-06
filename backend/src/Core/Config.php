<?php

declare(strict_types=1);

namespace MedEx\Core;

/**
 * Typed access to every setting the API uses. One place to read when asked
 * "where does the app get its database password / secret / upload folder?".
 */
final class Config
{
    /**
     * Database settings from MYSQL_* variables, or from a MYSQL_URL / DATABASE_URL
     * connection string (Sevalla provides one). Returns null when not configured.
     *
     * @return array{host:string,port:int,user:string,password:string,database:string,ssl:bool,sslCa:?string,sslVerify:bool}|null
     */
    public static function mysql(): ?array
    {
        $url = Env::get('MYSQL_URL') ?: Env::get('DATABASE_URL') ?: '';
        $fromUrl = ['host' => '', 'port' => 3306, 'user' => '', 'password' => '', 'database' => '', 'ssl' => false];
        if ($url !== '' && preg_match('#^mysql2?://#i', $url)) {
            $parts = parse_url($url);
            if (is_array($parts)) {
                $fromUrl['host'] = (string) ($parts['host'] ?? '');
                $fromUrl['port'] = (int) ($parts['port'] ?? 3306);
                $fromUrl['user'] = rawurldecode((string) ($parts['user'] ?? ''));
                $fromUrl['password'] = rawurldecode((string) ($parts['pass'] ?? ''));
                $fromUrl['database'] = rawurldecode(ltrim((string) ($parts['path'] ?? ''), '/'));
                parse_str((string) ($parts['query'] ?? ''), $q);
                $mode = strtolower((string) ($q['ssl-mode'] ?? $q['sslmode'] ?? $q['ssl'] ?? ''));
                $fromUrl['ssl'] = $mode !== '' && !in_array($mode, ['false', '0', 'disabled'], true);
            }
        }

        $host = Env::get('MYSQL_HOST') ?: $fromUrl['host'];
        $user = Env::get('MYSQL_USER') ?: $fromUrl['user'];
        $database = Env::get('MYSQL_DATABASE') ?: $fromUrl['database'];
        $envPassword = Env::get('MYSQL_PASSWORD');
        $password = ($envPassword !== null && $envPassword !== '') ? $envPassword : $fromUrl['password'];
        $port = (int) (Env::get('MYSQL_PORT') ?: $fromUrl['port'] ?: 3306);

        if ($host === '' || $user === '' || $database === '') {
            return null;
        }
        foreach ([$host, $user, $database] as $v) {
            if (str_contains($v, 'YOUR_MYSQL')) {
                return null;
            }
        }

        $sslFlag = strtolower(Env::get('MYSQL_SSL', '') ?? '');
        $sslCaPath = Env::get('MYSQL_SSL_CA_PATH') ?: null;
        $ssl = in_array($sslFlag, ['true', '1', 'require', 'required', 'preferred'], true)
            || (!in_array($sslFlag, ['false', '0', 'disabled'], true) && ($fromUrl['ssl'] || $sslCaPath !== null));
        $sslVerify = strtolower(Env::get('MYSQL_SSL_REJECT_UNAUTHORIZED', 'false') ?? 'false') === 'true';

        return [
            'host' => $host,
            'port' => $port > 0 ? $port : 3306,
            'user' => $user,
            'password' => $password,
            'database' => $database,
            'ssl' => $ssl,
            'sslCa' => $sslCaPath,
            'sslVerify' => $sslVerify,
        ];
    }

    public static function sessionSecret(): ?string
    {
        $secret = Env::get('SESSION_SECRET', '') ?? '';
        if (strlen($secret) >= 16 && !str_contains($secret, 'YOUR_SESSION_SECRET')) {
            return $secret;
        }
        return null;
    }

    public static function adminInitialPassword(): ?string
    {
        $pw = Env::get('ADMIN_INITIAL_PASSWORD', '') ?? '';
        if (strlen($pw) < 8 || str_contains($pw, 'YOUR_ADMIN_PASSWORD')) {
            return null;
        }
        return $pw;
    }

    public static function appUrl(): ?string
    {
        $url = Env::get('APP_URL', '') ?? '';
        if ($url === '' || $url === 'MY_APP_URL') {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || empty($parts['host'])) {
            return null;
        }
        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    public static function payMongoSecretKey(): ?string
    {
        $key = Env::get('PAYMONGO_SECRET_KEY', '') ?? '';
        if ($key === '' || str_contains($key, 'YOUR_PAYMONGO')) {
            return null;
        }
        return (str_starts_with($key, 'sk_test_') || str_starts_with($key, 'sk_live_')) ? $key : null;
    }

    public static function payMongoWebhookSecret(): ?string
    {
        $secret = Env::get('PAYMONGO_WEBHOOK_SECRET', '') ?? '';
        return ($secret === '' || str_contains($secret, 'YOUR_PAYMONGO')) ? null : $secret;
    }

    /**
     * Folder for uploaded files: the project's uploads/ folder by default (same place the
     * old Node server used, so existing files keep working). It is outside the public web
     * root (backend/public), so private files cannot be opened directly.
     */
    public static function uploadsDir(): string
    {
        $dir = Env::get('UPLOADS_DIR', '') ?? '';
        if ($dir === '') {
            $dir = MEDEX_PROJECT_ROOT . '/uploads';
        } elseif (!str_starts_with($dir, '/') && !preg_match('#^[A-Za-z]:[\\\\/]#', $dir)) {
            $dir = MEDEX_PROJECT_ROOT . '/' . $dir;
        }
        return rtrim($dir, '/\\');
    }

    /** Built React app (npm run build). Served by public/index.php in production. */
    public static function frontendDistDir(): string
    {
        $dir = Env::get('FRONTEND_DIST_DIR', '') ?? '';
        return rtrim($dir !== '' ? $dir : MEDEX_PROJECT_ROOT . '/dist', '/\\');
    }

    public static function isProduction(): bool
    {
        return strtolower(Env::get('APP_ENV', Env::get('NODE_ENV', 'development')) ?? '') === 'production';
    }
}
