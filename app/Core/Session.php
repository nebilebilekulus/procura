<?php
declare(strict_types=1);

namespace Procura\Core;

final class Session
{
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        if (headers_sent()) {
            throw new CodedRuntimeException('common.error.generic', 'Session cannot start after response output.');
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.cookie_httponly', Config::bool('SESSION_HTTP_ONLY', true) ? '1' : '0');

        $secure = Config::bool('SESSION_SECURE', true);
        $sameSite = Config::get('SESSION_SAME_SITE', 'Lax') ?? 'Lax';
        if (!in_array($sameSite, ['Strict', 'Lax', 'None'], true)) {
            throw new CodedRuntimeException('common.error.generic', 'SESSION_SAME_SITE must be Strict, Lax, or None.');
        }
        if ($sameSite === 'None' && !$secure) {
            throw new CodedRuntimeException('common.error.generic', 'SameSite=None requires secure session cookies.');
        }

        session_name('PROCURA_SESSION');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $secure,
            'httponly' => Config::bool('SESSION_HTTP_ONLY', true),
            'samesite' => $sameSite,
        ]);

        if (!session_start()) {
            throw new CodedRuntimeException('common.error.generic', 'Session could not be started.');
        }
    }

    public static function regenerate(): void
    {
        self::start();
        if (!session_regenerate_id(true)) {
            throw new CodedRuntimeException('common.error.generic', 'Session ID could not be regenerated.');
        }
    }

    public static function destroy(): void
    {
        self::start();
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'] ?: '/',
                'domain' => $params['domain'] ?? '',
                'secure' => (bool) $params['secure'],
                'httponly' => (bool) $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }

        session_destroy();
    }
}
