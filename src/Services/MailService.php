<?php
/**
 * MailService - Servicio Centralizado de Notificaciones y Correos Transaccionales
 * Con despacho vía SMTP Autenticado (Titan Mail) y fallback resiliente.
 * SinNotario.cl - Keystone Advisors
 */
require_once __DIR__ . '/KeystoneSmtpClient.php';

class MailService {

    /**
     * Obtener configuración SMTP (Prioriza base de datos system_settings, luego variables de entorno)
     */
    private static function getSmtpConfig() {
        $dbConfig = [];
        try {
            require_once __DIR__ . '/../../database/Database.php';
            $pdo = Database::getInstance();
            $stmt = $pdo->query("SELECT key, value FROM system_settings WHERE key LIKE 'smtp_%'");
            if ($stmt) {
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $dbConfig[$row['key']] = $row['value'];
                }
            }
        } catch (Exception $e) {
            // Silencioso
        }

        return [
            'smtp_host' => $dbConfig['smtp_host'] ?? (getenv('SMTP_HOST') ?: 'smtp.titan.email'),
            'smtp_port' => (int)($dbConfig['smtp_port'] ?? (getenv('SMTP_PORT') ?: 465)),
            'smtp_user' => $dbConfig['smtp_user'] ?? (getenv('SMTP_USER') ?: 'contacto@keystoneadvisors.cl'),
            'smtp_pass' => $dbConfig['smtp_pass'] ?? (getenv('SMTP_PASS') ?: 'Jaba10281029#123456'),
            'smtp_from' => $dbConfig['smtp_from'] ?? (getenv('SMTP_FROM') ?: 'contacto@keystoneadvisors.cl'),
            'smtp_name' => $dbConfig['smtp_name'] ?? (getenv('SMTP_NAME') ?: 'SinNotario.cl')
        ];
    }

    /**
     * Enviar correo HTML transaccional
     */
    public static function send($to, $subject, $htmlBody, $replyTo = null) {
        $config = self::getSmtpConfig();

        // Sanitizar el asunto para eliminar emojis que clientes de correo/webmail (como Titan/Gmail)
        // transforman en etiquetas visibles <span class="theme-emoji">
        $cleanSubject = preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}]/u', '', $subject);
        $cleanSubject = trim(preg_replace('/\s+/', ' ', $cleanSubject));
        if (empty($cleanSubject)) {
            $cleanSubject = $subject;
        }

        // 1. Envolver en plantilla corporativa
        $fullHtml = self::wrapTemplate($cleanSubject, $htmlBody);

        // 2. Intento principal: SMTP Socket con SSL
        if (!empty($config['smtp_pass'])) {
            try {
                $client = new KeystoneSmtpClient($config);
                $sent = $client->send($to, $cleanSubject, $fullHtml);
                if ($sent) {
                    return true;
                }
            } catch (Exception $e) {
                error_log("Error SMTP en SinNotario MailService: " . $e->getMessage());
            }
        }

        // 3. Fallback: mail() nativo del servidor
        $fromEmail = $config['smtp_from'] ?? 'contacto@keystoneadvisors.cl';
        $fromName  = 'SinNotario.cl';

        $headers = [];
        $headers[] = 'MIME-Version: 1.0';
        $headers[] = 'Content-type: text/html; charset=UTF-8';
        $headers[] = "From: {$fromName} <{$fromEmail}>";
        $headers[] = "Reply-To: " . ($replyTo ?: $fromEmail);
        $headers[] = "X-Mailer: PHP/" . phpversion();

        return @mail($to, $cleanSubject, $fullHtml, implode("\r\n", $headers), "-f{$fromEmail}");
    }

    /**
     * Alias de compatibilidad para send()
     */
    public static function sendEmail($to, $subject, $htmlBody, $replyTo = null) {
        return self::send($to, $subject, $htmlBody, $replyTo);
    }

    /**
     * Resuelve dinámicamente la URL base según el ambiente activo (DEV, QA o PROD)
     */
    public static function resolveSiteUrl(): string {
        if (class_exists('AppUrl')) {
            return rtrim(AppUrl::getBaseUrl(), '/');
        }
        if (!empty($_SERVER['HTTP_HOST'])) {
            $host = strtolower(trim($_SERVER['HTTP_HOST']));
            $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['SERVER_PORT'] ?? 80) == 443;
            return ($isHttps ? 'https://' : 'http://') . $host;
        }
        return rtrim(getenv('APP_URL') ?: 'https://sinnotario.cl', '/');
    }

    /**
     * Enviar correo con enlace y código para restablecer contraseña (Look & Feel Spatial Vault V2)
     */
    public static function sendPasswordReset($toEmail, $nombre, $resetLink, $tokenCode) {
        $subject = "Recuperación de Contraseña — SinNotario.cl";
        
        $body = '
            <div style="margin-bottom:18px;">
                <span style="display:inline-block; background-color:#E0F2FE; border:1px solid #BAE6FD; color:#0369A1; font-size:11px; font-weight:700; padding:4px 12px; border-radius:999px; text-transform:uppercase; letter-spacing:0.8px;">
                    Seguridad de Acceso &bull; Bóveda Digital
                </span>
            </div>
            <p style="font-size:17px; color:#0F172A; margin:0 0 14px; font-weight:700;">
                Hola <strong style="color:#0F172A;">' . htmlspecialchars($nombre) . '</strong>,
            </p>
            <p style="font-size:14.5px; color:#334155; line-height:1.65; margin:0 0 22px;">
                Hemos recibido una solicitud para restablecer la contraseña de tu cuenta en <strong style="color:#0F172A;">SinNotario.cl</strong>. Puedes definir una nueva clave segura haciendo clic en el siguiente botón:
            </p>
            <div style="text-align:center; margin:28px 0;">
                <a href="' . htmlspecialchars($resetLink) . '" style="background-color:#0284C7; color:#FFFFFF; text-decoration:none; padding:13px 30px; border-radius:8px; font-weight:700; font-size:14.5px; display:inline-block;">
                    Restablecer mi Contraseña
                </a>
            </div>
            <div style="background-color:#F0F9FF; border:1px dashed #0284C7; border-radius:10px; padding:16px; margin:22px 0; text-align:center;">
                <span style="font-size:11px; color:#475569; display:block; margin-bottom:6px; text-transform:uppercase; letter-spacing:0.8px; font-weight:600;">Código de seguridad temporal</span>
                <strong style="font-size:22px; letter-spacing:4px; color:#0369A1; font-family:monospace;">' . htmlspecialchars(substr($tokenCode, 0, 8)) . '</strong>
            </div>
            <p style="font-size:12.5px; color:#64748B; line-height:1.55; margin:0 0 14px;">
                Si el botón no abre directamente, copia y pega este enlace en tu navegador:<br>
                <a href="' . htmlspecialchars($resetLink) . '" style="color:#0284C7; word-break:break-all;">' . htmlspecialchars($resetLink) . '</a>
            </p>
            <p style="font-size:12px; color:#64748B; line-height:1.55; margin:20px 0 0; border-top:1px solid #E2E8F0; padding-top:14px;">
                Este enlace expirará en <strong style="color:#334155;">1 hora</strong> por motivos de seguridad. Si no solicitaste restablecer tu contraseña, puedes ignorar este mensaje; tu clave actual permanecerá intacta.
            </p>
        ';

        return self::send($toEmail, $subject, $body);
    }

    /**
     * Enviar correo de bienvenida institucional para Empresas B2B (Corporate Vault Light)
     */
    public static function sendB2BWelcome($toEmail, $nombreRep, $razonSocial, $rutEmpresa) {
        $subject = "Bienvenido a SinNotario Empresas — Suite B2B Activada";
        $siteUrl = self::resolveSiteUrl();
        
        $body = '
            <div style="margin-bottom:18px;">
                <span style="display:inline-block; background-color:#DCFCE7; border:1px solid #BBF7D0; color:#15803D; font-size:11px; font-weight:700; padding:4px 12px; border-radius:999px; text-transform:uppercase; letter-spacing:0.8px;">
                    Suite Corporativa B2B Activada
                </span>
            </div>
            <p style="font-size:17px; color:#0F172A; margin:0 0 12px; font-weight:700;">
                Estimado(a) <strong style="color:#0F172A;">' . htmlspecialchars($nombreRep) . '</strong>,
            </p>
            <p style="font-size:14.5px; color:#334155; line-height:1.65; margin:0 0 14px;">
                Le damos la bienvenida a la <strong style="color:#0F172A;">Bóveda Corporativa B2B de SinNotario.cl</strong> habilitada para <strong style="color:#0284C7;">' . htmlspecialchars($razonSocial) . '</strong> (RUT: <strong style="color:#0F172A;">' . htmlspecialchars($rutEmpresa) . '</strong>).
            </p>
            <p style="font-size:14.5px; color:#334155; line-height:1.65; margin:0 0 20px;">
                Su organización ya puede autogestionar la emisión y firma masiva de contratos laborales y comerciales bajo la <strong style="color:#0F172A;">Ley N° 19.799</strong> y la <strong style="color:#0F172A;">Ley N° 21.327 (Dirección del Trabajo)</strong>, con bolsas prepagadas sin vencimiento ni contratos forzosos.
            </p>
            
            <div style="background-color:#F8FAFC; border:1px solid #E2E8F0; border-left:4px solid #0284C7; border-radius:10px; padding:18px; margin:20px 0;">
                <div style="margin:0 0 10px; color:#0F172A; font-size:14px; font-weight:700;">Flujo Operativo en 4 Pasos</div>
                <div style="font-size:13.5px; color:#334155; line-height:1.75;">
                    &bull; <strong style="color:#0F172A;">1. Carga Masiva:</strong> Sube tu nómina CSV/Excel y valida RUTs automáticamente.<br>
                    &bull; <strong style="color:#0F172A;">2. Plantillas Propias:</strong> Diseña o clona formatos legales con variables <code style="background:#E0F2FE; color:#0369A1; padding:1px 5px; border-radius:4px;">{{NOMBRE}}</code>, <code style="background:#E0F2FE; color:#0369A1; padding:1px 5px; border-radius:4px;">{{CARGO}}</code>.<br>
                    &bull; <strong style="color:#0F172A;">3. Despacho Multicanal:</strong> Envío simultáneo de enlaces de firma por Email y WhatsApp.<br>
                    &bull; <strong style="color:#0F172A;">4. Expediente Digital:</strong> Custodia criptográfica SHA-256 lista para fiscalización DT.
                </div>
            </div>

            <div style="text-align:center; margin:28px 0;">
                <a href="' . htmlspecialchars($siteUrl) . '/empresas.php" style="background-color:#0284C7; color:#FFFFFF; text-decoration:none; padding:12px 24px; border-radius:8px; font-weight:700; font-size:14px; display:inline-block; margin:4px;">
                    Ingresar a Suite Empresas
                </a>
                <a href="' . htmlspecialchars($siteUrl) . '/docs/manual-operativo-empresas.php" style="background-color:#FFFFFF; border:1px solid #CBD5E1; color:#0F172A; text-decoration:none; padding:11px 22px; border-radius:8px; font-weight:600; font-size:13.5px; display:inline-block; margin:4px;">
                    Ver Manual Operativo B2B
                </a>
            </div>

            <p style="font-size:12px; color:#64748B; line-height:1.55; margin:20px 0 0; border-top:1px solid #E2E8F0; padding-top:14px;">
                Soporte Corporativo: Si necesitas asistencia ejecutiva, escríbenos a <a href="mailto:contacto@sinnotario.cl" style="color:#0284C7;">contacto@sinnotario.cl</a> o vía WhatsApp al +56 9 8418 0479.
            </p>
        ';

        return self::send($toEmail, $subject, $body);
    }

    /**
     * Plantilla base corporativa HTML responsiva (Corporate Vault Light)
     */
    private static function wrapTemplate($title, $contentHtml) {
        $siteUrl = self::resolveSiteUrl();
        $logoUrl = rtrim($siteUrl, '/') . '/assets/logos/sinnotario-vault-horizontal-dark.png';
        $cleanTitle = preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}]/u', '', strip_tags($title));
        $cleanTitle = htmlspecialchars(trim(preg_replace('/\s+/', ' ', $cleanTitle)));
        return '<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light">
    <title>' . $cleanTitle . '</title>
</head>
<body style="margin:0; padding:0; background-color:#F1F5F9; color:#1E293B; font-family:\'Inter\', -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, Helvetica, Arial, sans-serif; -webkit-font-smoothing:antialiased;">
    <table border="0" cellpadding="0" cellspacing="0" width="100%" style="background-color:#F1F5F9; padding:28px 14px;">
        <tr>
            <td align="center">
                <table border="0" cellpadding="0" cellspacing="0" width="100%" style="max-width:600px; background-color:#FFFFFF; border-radius:12px; overflow:hidden; border:1px solid #E2E8F0; box-shadow:0 4px 16px rgba(15,23,42,0.06);">
                    <!-- Barra Superior Corporativa -->
                    <tr>
                        <td style="height:3px; background-color:#0284C7; background-image:linear-gradient(90deg, #0284C7 0%, #10B981 100%); font-size:0; line-height:0;">&nbsp;</td>
                    </tr>
                    <!-- Cabecera Compacta Navy -->
                    <tr>
                        <td align="center" style="background-color:#071126; padding:20px 24px 18px; border-bottom:1px solid #1E3A5F;">
                            <img src="' . htmlspecialchars($logoUrl) . '" alt="SinNotario.cl" height="40" style="display:block; margin:0 auto; height:40px; width:auto; border:0;" />
                            <span style="display:block; color:#94A3B8; font-size:10.5px; margin-top:8px; text-transform:uppercase; letter-spacing:1.3px; font-weight:600;">Bóveda Legal Criptográfica &bull; Ley N° 19.799</span>
                        </td>
                    </tr>
                    <!-- Cuerpo del Mensaje (Papel Blanco) -->
                    <tr>
                        <td style="padding:32px 28px; background-color:#FFFFFF; color:#1E293B; font-size:14.5px; line-height:1.65;">
                            ' . $contentHtml . '
                        </td>
                    </tr>
                    <!-- Pie Institucional -->
                    <tr>
                        <td align="center" style="background-color:#F8FAFC; border-top:1px solid #E2E8F0; padding:18px 24px; font-size:11px; color:#64748B; line-height:1.6;">
                            <strong style="color:#0F172A;">SinNotario.cl &bull; Keystone Advisors SpA</strong> (RUT 78.089.686-8)<br>
                            Infraestructura de Firma Electrónica y Custodia Criptográfica SHA-256.<br>
                            Santiago de Chile &bull; Todos los derechos reservados.
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>';
    }
}
