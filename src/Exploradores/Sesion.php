<?php
declare(strict_types=1);

namespace Exploradores;

/** La sesión del docente es una cookie firmada con la clave de administración: dura 12 horas y no se guarda nada. */
final class Sesion
{
    private const COOKIE = 'exploradores_docente';

    private static function firma(array $config, string $vence): string
    {
        return hash_hmac('sha256', "exploradores|{$config['admin_user']}|$vence", (string)$config['admin_pass_hash']);
    }

    public static function vale(array $config): bool
    {
        if (empty($config['admin_user']) || empty($config['admin_pass_hash'])) {
            return false;
        }
        [$vence, $f] = explode('.', (string)($_COOKIE[self::COOKIE] ?? ''), 2) + ['', ''];
        return ctype_digit($vence) && (int)$vence > time() && hash_equals(self::firma($config, $vence), $f);
    }

    /** @param string $carpeta dirección de la carpeta exploradores, terminada en / */
    public static function abrir(array $config, string $carpeta): void
    {
        $vence = time() + 12 * 3600;
        self::cookie("$vence." . self::firma($config, (string)$vence), $vence, $carpeta);
    }

    public static function cerrar(string $carpeta): void
    {
        self::cookie('', 1, $carpeta);
    }

    private static function cookie(string $valor, int $vence, string $carpeta): void
    {
        setcookie(self::COOKIE, $valor, [
            'expires' => $vence, 'path' => $carpeta,
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'httponly' => true, 'samesite' => 'Strict',
        ]);
    }
}
