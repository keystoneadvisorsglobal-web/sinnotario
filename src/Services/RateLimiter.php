<?php
/**
 * RateLimiter - Servicio de Protección contra Fuerza Bruta, DoS y Abuso de APIs
 * SinNotario.cl (SOL-0339)
 *
 * Implementa el algoritmo Token Bucket / Leaky Bucket persistido en SQLite
 * para limitar peticiones por IP, cuenta de usuario, teléfono o acción crítica.
 */

namespace Services;

use PDO;
use Database;

class RateLimiter {
    /**
     * Asegura la existencia de la tabla rate_limits en SQLite de forma idempotente
     */
    public static function initTable(PDO $pdo): void {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS rate_limits (
                key TEXT PRIMARY KEY,
                hits INTEGER NOT NULL DEFAULT 1,
                last_hit INTEGER NOT NULL,
                reset_time INTEGER NOT NULL
            );
            CREATE INDEX IF NOT EXISTS idx_rate_limits_reset ON rate_limits (reset_time);
        ");
    }

    /**
     * Obtiene la IP del cliente considerando proxies inversos / Cloudflare / LiteSpeed
     */
    public static function getClientIp(): string {
        $headers = [
            'HTTP_CF_CONNECTING_IP',
            'HTTP_X_REAL_IP',
            'HTTP_X_FORWARDED_FOR',
            'REMOTE_ADDR'
        ];

        foreach ($headers as $h) {
            if (!empty($_SERVER[$h])) {
                $ips = explode(',', $_SERVER[$h]);
                $ip = trim($ips[0]);
                if (filter_var($ip, FILTER_VALIDATE_IP)) {
                    return $ip;
                }
            }
        }
        return '127.0.0.1';
    }

    /**
     * Evalúa y registra un intento en una llave dada.
     *
     * @param string $action Nombre de la acción protegida (ej: 'login', '2fa_otp', 'verify_doc')
     * @param string|null $identifier Identificador secundario (ej: email, RUT, o null para usar IP)
     * @param int $maxHits Cantidad máxima de peticiones permitidas en la ventana
     * @param int $windowSeconds Ventana de tiempo en segundos (ej: 900 para 15 minutos)
     * @return array [
     *     'allowed' => bool,
     *     'remaining' => int,
     *     'retry_after' => int, // segundos hasta que se libere si está bloqueado
     *     'reset_time' => int
     * ]
     */
    public static function hit(string $action, ?string $identifier = null, int $maxHits = 10, int $windowSeconds = 900): array {
        $pdo = Database::getInstance();
        self::initTable($pdo);

        $id = $identifier !== null && $identifier !== '' ? trim($identifier) : self::getClientIp();
        $key = 'rl:' . strtolower($action) . ':' . hash('sha256', $id);
        $now = time();

        // Limpieza oportunista probabilística (1 en 50 ejecuciones)
        if (mt_rand(1, 50) === 1) {
            $pdo->prepare("DELETE FROM rate_limits WHERE reset_time < ?")->execute([$now]);
        }

        $stmt = $pdo->prepare("SELECT hits, reset_time FROM rate_limits WHERE key = ?");
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || $now >= (int)$row['reset_time']) {
            // Ventana nueva o registro expirado
            $resetTime = $now + $windowSeconds;
            $stmtIns = $pdo->prepare("
                INSERT INTO rate_limits (key, hits, last_hit, reset_time)
                VALUES (?, 1, ?, ?)
                ON CONFLICT(key) DO UPDATE SET hits = 1, last_hit = ?, reset_time = ?
            ");
            $stmtIns->execute([$key, $now, $resetTime, $now, $resetTime]);

            return [
                'allowed' => true,
                'remaining' => $maxHits - 1,
                'retry_after' => 0,
                'reset_time' => $resetTime
            ];
        }

        $currentHits = (int)$row['hits'];
        $resetTime = (int)$row['reset_time'];

        if ($currentHits >= $maxHits) {
            $retryAfter = max(1, $resetTime - $now);
            return [
                'allowed' => false,
                'remaining' => 0,
                'retry_after' => $retryAfter,
                'reset_time' => $resetTime
            ];
        }

        // Incrementar hit
        $newHits = $currentHits + 1;
        $stmtUpd = $pdo->prepare("UPDATE rate_limits SET hits = ?, last_hit = ? WHERE key = ?");
        $stmtUpd->execute([$newHits, $now, $key]);

        return [
            'allowed' => true,
            'remaining' => max(0, $maxHits - $newHits),
            'retry_after' => 0,
            'reset_time' => $resetTime
        ];
    }

    /**
     * Resetea el conteo de una acción tras un éxito (ej: login exitoso)
     */
    public static function clear(string $action, ?string $identifier = null): void {
        $pdo = Database::getInstance();
        $id = $identifier !== null && $identifier !== '' ? trim($identifier) : self::getClientIp();
        $key = 'rl:' . strtolower($action) . ':' . hash('sha256', $id);
        $pdo->prepare("DELETE FROM rate_limits WHERE key = ?")->execute([$key]);
    }
}
