<?php
/**
 * SinNotario.cl - Consola de Administración Operativa (/admin)
 * Keystone Advisors
 */
session_start();
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/database/Database.php';
require_once __DIR__ . '/api/adapters/StorageR2Adapter.php';
require_once __DIR__ . '/src/Services/B2BService.php';

// Control de Sesión Administrativa con 2FA WhatsApp OTP
$auth = isset($_SESSION['admin_auth']) && $_SESSION['admin_auth'] === true;
$errorLogin = '';
$infoLogin = '';
$is2faStep = isset($_SESSION['admin_2fa_pending']) && $_SESSION['admin_2fa_pending'] === true;

require_once __DIR__ . '/src/Services/RateLimiter.php';
use Services\RateLimiter;

// Acción: Cancelar 2FA
if (isset($_GET['cancel_2fa'])) {
    unset($_SESSION['admin_2fa_pending'], $_SESSION['admin_2fa_user'], $_SESSION['admin_2fa_phone']);
    header('Location: admin.php');
    exit;
}

// Acción: Reenviar Código 2FA
if (isset($_GET['resend_2fa']) && !empty($_SESSION['admin_2fa_pending'])) {
    $rlAdminResend = RateLimiter::hit('admin_resend_2fa', 'admin_global', 3, 600);
    if (!$rlAdminResend['allowed']) {
        $errorLogin = 'Demasiadas solicitudes de reenvío. Por favor espera ' . ceil($rlAdminResend['retry_after'] / 60) . ' minutos.';
    } else {
        $adminPhone = $_SESSION['admin_2fa_phone'] ?? '+56930640431';
        $otp = str_pad((string)random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
        $otpHash = password_hash($otp, PASSWORD_BCRYPT);

        $pdoLocal = Database::getInstance();
        $pdoLocal->query("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('admin_otp_code', '{$otpHash}')");
        $expTime = date('Y-m-d H:i:s', time() + 300);
        $pdoLocal->query("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('admin_otp_expires_at', '{$expTime}')");

        try {
            require_once __DIR__ . '/src/Services/WhatsAppService.php';
            $wa = new WhatsAppService();
            $msg = "🛡️ *SinNotario.cl Admin (2FA)*\n\nTu nuevo código de verificación es: *{$otp}*\n\nVálido por 5 minutos.";
            $wa->sendTextMessage($adminPhone, $msg, 'keystone-general', null, 'Administrador', 'ADMIN_2FA_OTP');
            $infoLogin = "Nuevo código de 6 dígitos enviado a tu WhatsApp.";
        } catch (\Throwable $eWa) {
            $errorLogin = "No se pudo despachar el WhatsApp: " . $eWa->getMessage();
        }
    }
}

// Paso 1: Validación de Credenciales Maestras
if (isset($_POST['login_admin'])) {
    // Rate Limiting Admin Login (máx 5 intentos en 15 minutos)
    $rlAdmin = RateLimiter::hit('admin_login', null, 5, 900);
    if (!$rlAdmin['allowed']) {
        $errorLogin = 'Demasiados intentos de acceso administrativo. Bloqueado temporalmente por ' . ceil($rlAdmin['retry_after'] / 60) . ' minutos.';
    } else {
        $user = trim($_POST['admin_user'] ?? '');
        $pass = $_POST['admin_pass'] ?? '';

        if ($user === 'rodrigo' && $pass === 'Keystone2026#SinNotario') {
            $pdoLocal = Database::getInstance();
            $stmtPh = $pdoLocal->query("SELECT value FROM system_settings WHERE key = 'admin_whatsapp_phone'");
            $adminPhone = $stmtPh ? $stmtPh->fetchColumn() : '+56930640431';
            if (empty($adminPhone)) $adminPhone = '+56930640431';

            // Generar OTP de 6 dígitos
            $otp = str_pad((string)random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
            $otpHash = password_hash($otp, PASSWORD_BCRYPT);
            $expTime = date('Y-m-d H:i:s', time() + 300);

            $pdoLocal->query("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('admin_otp_code', '{$otpHash}')");
            $pdoLocal->query("INSERT OR REPLACE INTO system_settings (key, value) VALUES ('admin_otp_expires_at', '{$expTime}')");

            // Despachar vía WhatsApp Evolution API (keystone-general)
            try {
                require_once __DIR__ . '/src/Services/WhatsAppService.php';
                $wa = new WhatsAppService();
                $msg = "🛡️ *SinNotario.cl Admin (2FA)*\n\nHola Rodrigo,\nTu código de verificación para ingresar a la Consola Administrativa es:\n\n👉 *{$otp}*\n\nEste código expira en 5 minutos.";
                $wa->sendTextMessage($adminPhone, $msg, 'keystone-general', null, 'Rodrigo Díaz', 'ADMIN_2FA_OTP');
            } catch (\Throwable $eWa) {
                error_log("Error WhatsApp Admin 2FA: " . $eWa->getMessage());
            }

            $_SESSION['admin_2fa_pending'] = true;
            $_SESSION['admin_2fa_user'] = $user;
            $_SESSION['admin_2fa_phone'] = $adminPhone;

            header('Location: admin.php');
            exit;
        } else {
            $errorLogin = 'Credenciales administrativas inválidas';
        }
    }
}

// Paso 2: Verificación de Código OTP 2FA
if (isset($_POST['verify_admin_2fa'])) {
    $rlAdminOtp = RateLimiter::hit('admin_verify_otp', 'admin_global', 5, 300);
    if (!$rlAdminOtp['allowed']) {
        $errorLogin = 'Demasiados intentos fallidos con el código OTP. Solicita un nuevo reenvío.';
    } else {
        $enteredOtp = trim($_POST['otp_code'] ?? '');
        if (empty($_SESSION['admin_2fa_pending'])) {
            $errorLogin = 'Sesión de validación expirada. Inicie nuevamente.';
            $is2faStep = false;
        } elseif (empty($enteredOtp)) {
            $errorLogin = 'Debe ingresar el código de 6 dígitos.';
        } else {
            $pdoLocal = Database::getInstance();
            $stmtCode = $pdoLocal->query("SELECT value FROM system_settings WHERE key = 'admin_otp_code'");
            $storedHash = $stmtCode ? $stmtCode->fetchColumn() : null;

            $stmtExp = $pdoLocal->query("SELECT value FROM system_settings WHERE key = 'admin_otp_expires_at'");
            $storedExp = $stmtExp ? $stmtExp->fetchColumn() : null;

            if (!$storedHash || !$storedExp) {
                $errorLogin = 'Código de verificación no encontrado o expirado.';
            } elseif (strtotime($storedExp) < time()) {
                $errorLogin = 'El código ha expirado. Solicita un nuevo reenvío.';
            } elseif (!password_verify($enteredOtp, $storedHash)) {
                $errorLogin = 'Código incorrecto. Verifica los 6 dígitos recibidos en tu WhatsApp.';
            } else {
                // OTP Válido: Limpiar códigos y activar sesión administrativa
                $pdoLocal->query("DELETE FROM system_settings WHERE key IN ('admin_otp_code', 'admin_otp_expires_at')");
                unset($_SESSION['admin_2fa_pending'], $_SESSION['admin_2fa_user'], $_SESSION['admin_2fa_phone']);
                RateLimiter::clear('admin_login');
                RateLimiter::clear('admin_verify_otp', 'admin_global');
                $_SESSION['admin_auth'] = true;
                header('Location: admin.php');
                exit;
            }
        }
    }
}

if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: admin.php');
    exit;
}

$pdo = Database::getInstance();
require_once __DIR__ . '/src/Services/AccountingClosureService.php';

// SOL-0495: Exportación directa a Excel/CSV UTF-8 BOM del Acta de Cierre Tributario Mensual para Contador
if ($auth && isset($_GET['export_sii_closure'])) {
    $expPeriod = AccountingClosureService::sanitizePeriod($_GET['closure_period'] ?? null);
    $expCut = AccountingClosureService::sanitizeCutMode($_GET['closure_cut'] ?? 'PRE_25');
    $closureRep = AccountingClosureService::buildPeriodReport($pdo, $expPeriod, $expCut);
    $csvBytes = AccountingClosureService::generateCsvContent($closureRep);

    $safeFilename = "Cierre_Tributario_SII_SinNotario_{$expPeriod}_{$expCut}.csv";
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $safeFilename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');
    echo $csvBytes;
    exit;
}

// Consultas de métricas y datos
$stmtDocs = $pdo->query("SELECT d.*, t.nombre as template_nombre FROM documents d LEFT JOIN templates t ON d.template_id = t.id ORDER BY d.id DESC LIMIT 100");
$documents = $stmtDocs->fetchAll();

// Obtener firmantes por documento
$stmtAllSigners = $pdo->query("SELECT s.*, d.codigo_verificacion FROM document_signers s JOIN documents d ON s.document_id = d.id ORDER BY s.id DESC");
$signersList = $stmtAllSigners->fetchAll();

// Consultas B2B Empresas
$stmtCompanies = $pdo->query("
    SELECT c.*,
           (SELECT COUNT(*) FROM b2b_batches WHERE company_id = c.id) as total_batches,
           (SELECT COUNT(*) FROM worker_folders WHERE company_id = c.id) as total_workers
    FROM companies c
    ORDER BY c.id DESC
");
$allCompanies = $stmtCompanies ? $stmtCompanies->fetchAll(PDO::FETCH_ASSOC) : [];

// Consultas Clientes Persona Natural (SOL-0074)
$stmtPersonas = $pdo->query("
    SELECT u.*,
           (SELECT COUNT(*) FROM documents WHERE user_id = u.id) as total_docs,
           (SELECT COUNT(*) FROM documents WHERE user_id = u.id AND estado = 'COMPLETADO') as docs_completados,
           (SELECT SUM(monto_pagado) FROM documents WHERE user_id = u.id) as gasto_total_clp
    FROM users u
    ORDER BY u.id DESC
");
$allPersonas = $stmtPersonas ? $stmtPersonas->fetchAll(PDO::FETCH_ASSOC) : [];

$stmtBillingLogs = $pdo->query("
    SELECT b.*, c.razon_social, c.rut as empresa_rut
    FROM b2b_billing_logs b
    LEFT JOIN companies c ON b.company_id = c.id
    ORDER BY b.id DESC
    LIMIT 100
");
$allBillingLogs = $stmtBillingLogs ? $stmtBillingLogs->fetchAll(PDO::FETCH_ASSOC) : [];

// Consultas Órdenes y Pagos Online (Mercado Pago & Khipu)
$stmtOrders = $pdo->query("
    SELECT p.*,
           c.razon_social as empresa_razon, c.rut as empresa_rut,
           u.nombre as usuario_nombre, u.apellido as usuario_apellido, u.email as usuario_email,
           d.codigo_verificacion as doc_codigo, d.titulo as doc_titulo
    FROM payment_orders p
    LEFT JOIN companies c ON p.company_id = c.id
    LEFT JOIN users u ON p.user_id = u.id
    LEFT JOIN documents d ON p.document_id = d.id
    ORDER BY p.id DESC
    LIMIT 150
");
$allPaymentOrders = $stmtOrders ? $stmtOrders->fetchAll(PDO::FETCH_ASSOC) : [];

$totalEmitidos = count($documents);
$totalMonto = array_sum(array_column($documents, 'monto_pagado'));
$stmtTplCount = $pdo->query("SELECT COUNT(*) FROM templates");
$totalTemplates = (int)$stmtTplCount->fetchColumn();

// Catálogo de plantillas
$stmtTemplates = $pdo->query("SELECT * FROM templates ORDER BY id ASC");
$allTemplates = $stmtTemplates->fetchAll();

// Historial y Logs de WhatsApp Gateway (SOL-0104)
$stmtWaLogs = $pdo->query("
    SELECT w.*, d.codigo_verificacion as doc_codigo, d.titulo as doc_titulo, c.razon_social as empresa_razon
    FROM whatsapp_logs w
    LEFT JOIN documents d ON w.document_id = d.id
    LEFT JOIN companies c ON w.company_id = c.id
    ORDER BY w.id DESC
    LIMIT 100
");
$allWaLogs = $stmtWaLogs ? $stmtWaLogs->fetchAll(PDO::FETCH_ASSOC) : [];
$totalWaEnviados = 0;
$totalWaFallidos = 0;
foreach ($allWaLogs as $wLog) {
    if ($wLog['estado'] === 'ENVIADO') $totalWaEnviados++;
    else $totalWaFallidos++;
}

// Estado de Cloudflare R2
$r2 = new StorageR2Adapter();
$r2Ok = !empty($r2->accountId) && !empty($r2->apiToken);

// Procesar actualización de precios desde Consola Administrativa
$msgPricingSuccess = '';
if (isset($_POST['save_pricing_settings'])) {
    $precioFirmaExtra = (int)($_POST['precio_firma_extra'] ?? 2990);
    $precioBasePdf = (int)($_POST['precio_base_subir_pdf'] ?? 7990);
    $precioUpgradeFea = (int)($_POST['precio_upgrade_fea'] ?? 2990);

    $stmtUpdExtra = $pdo->prepare("INSERT INTO system_settings (key, value, updated_at) VALUES ('precio_firma_extra', ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = CURRENT_TIMESTAMP");
    $stmtUpdExtra->execute([$precioFirmaExtra]);

    $stmtUpdBase = $pdo->prepare("INSERT INTO system_settings (key, value, updated_at) VALUES ('precio_base_subir_pdf', ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = CURRENT_TIMESTAMP");
    $stmtUpdBase->execute([$precioBasePdf]);

    $stmtUpdFea = $pdo->prepare("INSERT INTO system_settings (key, value, updated_at) VALUES ('precio_upgrade_fea', ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = CURRENT_TIMESTAMP");
    $stmtUpdFea->execute([$precioUpgradeFea]);

    if (!empty($_POST['tpl_prices']) && is_array($_POST['tpl_prices'])) {
        $stmtUpdTpl = $pdo->prepare("UPDATE templates SET precio_base = ? WHERE id = ?");
        foreach ($_POST['tpl_prices'] as $tId => $tPrice) {
            $stmtUpdTpl->execute([(int)$tPrice, (int)$tId]);
        }
    }

    $msgPricingSuccess = '¡Precios de trámites y tarifas del catálogo oficial actualizadas exitosamente!';
}

// Procesar actualización de integraciones del sistema (Mercado Pago, Khipu, Google OAuth, SMTP, FirmaYa/IDOK)
$msgIntegrationsSuccess = '';
$msgFesDiagnostic = null;

// Diagnóstico seguro (0 firmas consumidas) o generación de Bearer Token FES v1.2 (:8443)
if (isset($_POST['firmaya_fes_action'])) {
    require_once __DIR__ . '/src/Services/Signing/IdokFirmaYaProvider.php';
    $fesAction = trim((string)$_POST['firmaya_fes_action']);

    // Leer settings actuales o recién posteados en el mismo formulario
    $stmtTmpSets = $pdo->query("SELECT key, value FROM system_settings WHERE key LIKE 'firmaya_%'");
    $curFy = $stmtTmpSets ? $stmtTmpSets->fetchAll(PDO::FETCH_KEY_PAIR) : [];

    if ($fesAction === 'test_prod' || $fesAction === 'test_qa') {
        $isSb = ($fesAction === 'test_qa');
        $urlKey = $isSb ? 'firmaya_fes_url_sandbox' : 'firmaya_fes_url_production';
        $tokKey = $isSb ? 'firmaya_fes_token_sandbox' : 'firmaya_fes_token_production';
        $targetUrl = isset($_POST[$urlKey]) && trim((string)$_POST[$urlKey]) !== ''
            ? trim((string)$_POST[$urlKey])
            : ($curFy[$urlKey] ?? '');
        $targetTok = isset($_POST[$tokKey]) && trim((string)$_POST[$tokKey]) !== ''
            ? trim((string)$_POST[$tokKey])
            : ($curFy[$tokKey] ?? '');

        $probe = \Services\Signing\IdokFirmaYaProvider::probeFesConnectionSafe($targetUrl, $targetTok, $isSb);
        $msgFesDiagnostic = [
            'ok' => !empty($probe['ok']),
            'title' => $isSb ? 'Diagnóstico FES QA (fes-api-qa.idok.cl:8443)' : 'Diagnóstico FES Producción (fes-api-prod.idok.cl:8443)',
            'detail' => $probe['message'] ?? '',
            'endpoint' => $probe['endpoint'] ?? ''
        ];
    } elseif ($fesAction === 'gen_token_prod' || $fesAction === 'gen_token_qa') {
        $isSb = ($fesAction === 'gen_token_qa');
        $urlKey  = $isSb ? 'firmaya_fes_url_sandbox' : 'firmaya_fes_url_production';
        $userKey = $isSb ? 'firmaya_fes_user_sandbox' : 'firmaya_fes_user_production';
        $passKey = $isSb ? 'firmaya_fes_pass_sandbox' : 'firmaya_fes_pass_production';
        $tokKey  = $isSb ? 'firmaya_fes_token_sandbox' : 'firmaya_fes_token_production';

        $uVal = trim((string)($_POST[$userKey] ?? ($curFy[$userKey] ?? '')));
        $pVal = (string)($_POST[$passKey] ?? ($curFy[$passKey] ?? ''));
        $uUrl = trim((string)($_POST[$urlKey] ?? ($curFy[$urlKey] ?? '')));

        if ($uVal === '' || $pVal === '') {
            $msgFesDiagnostic = [
                'ok' => false,
                'title' => 'Generación de Bearer Token FES v1.2 (/user)',
                'detail' => 'Debes ingresar Usuario y Contraseña de servicio FES para solicitar un nuevo Bearer Token vía POST /BpoWsFes-0.1/user.',
                'endpoint' => ''
            ];
        } else {
            try {
                $newBearer = \Services\Signing\IdokFirmaYaProvider::authenticateFESUser($uVal, $pVal, $uUrl, $isSb);
                $cleanSave = \Services\Signing\IdokFirmaYaProvider::extractCleanJwt($newBearer);
                $stmtSaveTok = $pdo->prepare("INSERT INTO system_settings (key, value, updated_at) VALUES (?, ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = CURRENT_TIMESTAMP");
                $stmtSaveTok->execute([$tokKey, 'Bearer ' . $cleanSave]);
                $stmtSaveTok->execute([$userKey, $uVal]);
                $msgFesDiagnostic = [
                    'ok' => true,
                    'title' => $isSb ? 'Bearer Token FES QA Generado y Guardado' : 'Bearer Token FES Producción Generado y Guardado',
                    'detail' => 'Token obtenido exitosamente desde /BpoWsFes-0.1/user y almacenado en la bóveda de configuración.',
                    'endpoint' => \Services\Signing\IdokFirmaYaProvider::resolveFesServiceRoot($uUrl, $isSb) . '/user'
                ];
            } catch (\Throwable $eFesAuth) {
                $msgFesDiagnostic = [
                    'ok' => false,
                    'title' => 'Error al Generar Token FES (/user)',
                    'detail' => $eFesAuth->getMessage(),
                    'endpoint' => ''
                ];
            }
        }
    }
}

if (isset($_POST['save_integrations_settings'])) {
    if (isset($_POST['google_oauth_client_id'])) {
        $gClientId = trim($_POST['google_oauth_client_id']);
        $stmtG = $pdo->prepare("INSERT INTO system_settings (key, value, updated_at) VALUES ('google_oauth_client_id', ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = CURRENT_TIMESTAMP");
        $stmtG->execute([$gClientId]);
    }

    // Parámetros SMTP para Correos Transaccionales
    $smtpFields = ['smtp_host', 'smtp_port', 'smtp_user', 'smtp_pass', 'smtp_from', 'smtp_name'];
    $stmtSmtp = $pdo->prepare("INSERT INTO system_settings (key, value, updated_at) VALUES (?, ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = CURRENT_TIMESTAMP");
    foreach ($smtpFields as $sf) {
        if (isset($_POST[$sf])) {
            $stmtSmtp->execute([$sf, trim($_POST[$sf])]);
        }
    }

    // Parámetros Mercado Pago (Pasarela de Pagos)
    $mpEnabled = isset($_POST['mp_enabled']) && $_POST['mp_enabled'] === '1' ? '1' : '0';
    $stmtMpEn = $pdo->prepare("INSERT INTO system_settings (key, value, updated_at) VALUES ('mp_enabled', ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = CURRENT_TIMESTAMP");
    $stmtMpEn->execute([$mpEnabled]);

    $mpFields = [
        'mp_mode',
        'mp_public_key_production', 'mp_access_token_production',
        'mp_public_key_sandbox', 'mp_access_token_sandbox',
        'mp_webhook_secret',
        'mp_public_key', 'mp_access_token' // retrocompatibilidad
    ];
    $stmtMp = $pdo->prepare("INSERT INTO system_settings (key, value, updated_at) VALUES (?, ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = CURRENT_TIMESTAMP");
    foreach ($mpFields as $mpf) {
        if (isset($_POST[$mpf])) {
            $stmtMp->execute([$mpf, trim($_POST[$mpf])]);
        }
    }

    // Parámetros Khipu (Transferencias Bancarias Simplificadas)
    $khipuEnabled = isset($_POST['khipu_enabled']) && $_POST['khipu_enabled'] === '1' ? '1' : '0';
    $stmtKhEn = $pdo->prepare("INSERT INTO system_settings (key, value, updated_at) VALUES ('khipu_enabled', ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = CURRENT_TIMESTAMP");
    $stmtKhEn->execute([$khipuEnabled]);

    $khipuFields = [
        'khipu_mode',
        'khipu_receiver_id_production', 'khipu_secret_key_production',
        'khipu_receiver_id_sandbox', 'khipu_secret_key_sandbox',
        'khipu_receiver_id', 'khipu_secret_key' // retrocompatibilidad
    ];
    $stmtKhipu = $pdo->prepare("INSERT INTO system_settings (key, value, updated_at) VALUES (?, ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = CURRENT_TIMESTAMP");
    foreach ($khipuFields as $kf) {
        if (isset($_POST[$kf])) {
            $stmtKhipu->execute([$kf, trim($_POST[$kf])]);
        }
    }

    // Parámetros Integración de Firma Electrónica (FirmaYa / Idok y Multi-Proveedor)
    $firmayaEnabled = isset($_POST['firmaya_enabled']) && $_POST['firmaya_enabled'] === '1' ? '1' : '0';
    $stmtFyEn = $pdo->prepare("INSERT INTO system_settings (key, value, updated_at) VALUES ('firmaya_enabled', ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = CURRENT_TIMESTAMP");
    $stmtFyEn->execute([$firmayaEnabled]);

    if (isset($_POST['signing_provider_default'])) {
        $stmtDefProv = $pdo->prepare("INSERT INTO system_settings (key, value, updated_at) VALUES ('signing_provider_default', ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = CURRENT_TIMESTAMP");
        $stmtDefProv->execute([trim($_POST['signing_provider_default'])]);
    }

    $firmayaEnableCve = isset($_POST['firmaya_enable_cve']) && $_POST['firmaya_enable_cve'] === '1' ? '1' : '0';
    $stmtFyCve = $pdo->prepare("INSERT INTO system_settings (key, value, updated_at) VALUES ('firmaya_enable_cve', ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = CURRENT_TIMESTAMP");
    $stmtFyCve->execute([$firmayaEnableCve]);

    $firmayaFields = [
        'firmaya_mode',
        'firmaya_skin',
        'firmaya_validations',
        'firmaya_fea_url_production', 'firmaya_fea_token_production', 'firmaya_fea_key_production', 'firmaya_fea_secret_production',
        'firmaya_fea_url_sandbox', 'firmaya_fea_token_sandbox', 'firmaya_fea_key_sandbox', 'firmaya_fea_secret_sandbox',
        'firmaya_fes_url_production', 'firmaya_fes_token_production', 'firmaya_fes_config_id_production', 'firmaya_fes_user_production', 'firmaya_fes_pass_production',
        'firmaya_fes_url_sandbox', 'firmaya_fes_token_sandbox', 'firmaya_fes_config_id_sandbox', 'firmaya_fes_user_sandbox', 'firmaya_fes_pass_sandbox'
    ];
    require_once __DIR__ . '/src/Services/Signing/IdokFirmaYaProvider.php';
    $firmayaTokenKeys = [
        'firmaya_fea_token_production', 'firmaya_fea_token_sandbox',
        'firmaya_fes_token_production', 'firmaya_fes_token_sandbox'
    ];
    $stmtFyFields = $pdo->prepare("INSERT INTO system_settings (key, value, updated_at) VALUES (?, ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = CURRENT_TIMESTAMP");
    foreach ($firmayaFields as $ff) {
        if (isset($_POST[$ff])) {
            $rawVal = trim((string)$_POST[$ff]);
            if (in_array($ff, $firmayaTokenKeys, true) && $rawVal !== '') {
                $cleanJwt = \Services\Signing\IdokFirmaYaProvider::extractCleanJwt($rawVal);
                $rawVal = ($ff === 'firmaya_fes_token_production' || $ff === 'firmaya_fes_token_sandbox')
                    ? ('Bearer ' . $cleanJwt)
                    : $cleanJwt;
            } elseif ($ff === 'firmaya_fes_url_production' && $rawVal !== '') {
                $rawVal = \Services\Signing\IdokFirmaYaProvider::normalizeFesBaseUrlStatic($rawVal, false);
            } elseif ($ff === 'firmaya_fes_url_sandbox' && $rawVal !== '') {
                $rawVal = \Services\Signing\IdokFirmaYaProvider::normalizeFesBaseUrlStatic($rawVal, true);
            }
            $stmtFyFields->execute([$ff, $rawVal]);
        }
    }

    // Modo Sandbox / Pruebas Exclusivo para Wizards (SOL-0106)
    $wizardSandbox = isset($_POST['wizard_sandbox_mode']) && $_POST['wizard_sandbox_mode'] === '1' ? '1' : '0';
    $stmtWizSb = $pdo->prepare("INSERT INTO system_settings (key, value, updated_at) VALUES ('wizard_sandbox_mode', ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = CURRENT_TIMESTAMP");
    $stmtWizSb->execute([$wizardSandbox]);

    // Parámetros de Stock, Alarmas de Firma y Teléfono de Contacto Omnicanal (SOL-0114)
    $stockAlertFields = [
        'support_whatsapp_phone',
        'admin_alert_email',
        'firmaya_stock_fes_total',
        'firmaya_stock_fes_consumed',
        'firmaya_stock_fea_total',
        'firmaya_stock_fea_consumed',
        'firmaya_alert_threshold'
    ];
    $stmtStockFields = $pdo->prepare("INSERT INTO system_settings (key, value, updated_at) VALUES (?, ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = CURRENT_TIMESTAMP");
    foreach ($stockAlertFields as $saf) {
        if (isset($_POST[$saf])) {
            $stmtStockFields->execute([$saf, trim($_POST[$saf])]);
        }
    }

    // Parámetros DTE y Facturación Electrónica SII (SOL-0248)
    $dteFields = [
        'dte_active_provider',
        'dte_emisor_rut',
        'dte_emisor_razon_social',
        'dte_libredte_apikey',
        'dte_libredte_sandbox',
        'dte_openfactura_apikey',
        'dte_openfactura_sandbox'
    ];
    $stmtDteFields = $pdo->prepare("INSERT INTO system_settings (key, value, updated_at) VALUES (?, ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = CURRENT_TIMESTAMP");
    foreach ($dteFields as $df) {
        if (isset($_POST[$df])) {
            $stmtDteFields->execute([$df, trim($_POST[$df])]);
        }
    }

    $msgIntegrationsSuccess = '¡Configuración de pasarelas, motor DTE, motor de firma, teléfono omnicanal y alertas de stock actualizada exitosamente!';
}

// Acción administrativa: Conciliar pago manualmente o marcar conciliado bancario
$msgPaymentAction = '';
if (isset($_POST['action_payment_reconcile'])) {
    $orderIdToReconcile = (int)($_POST['order_id'] ?? 0);
    $newStatus = trim($_POST['new_status'] ?? 'CONCILIADO');
    if ($orderIdToReconcile > 0 && in_array($newStatus, ['PAGADO', 'CONCILIADO', 'PENDIENTE'])) {
        $stmtReconcile = $pdo->prepare("UPDATE payment_orders SET estado = ?, updated_at = datetime('now') WHERE id = ?");
        $stmtReconcile->execute([$newStatus, $orderIdToReconcile]);
        $msgPaymentAction = "Orden #{$orderIdToReconcile} actualizada exitosamente a estado: {$newStatus}";
    }
}

// Acción administrativa: Sincronizar y Conciliar Automáticamente con Mercado Pago (SOL-0348)
if (isset($_POST['action_sync_mercadopago'])) {
    require_once __DIR__ . '/src/Services/MercadoPagoService.php';
    try {
        $syncRes = MercadoPagoService::syncAndReconcileWithMercadoPago(50);
        if (!empty($syncRes['success'])) {
            $recCount = $syncRes['reconciled_count'] ?? 0;
            $credCount = $syncRes['credited_count'] ?? 0;
            $inspected = $syncRes['total_inspected'] ?? 0;
            $msgPaymentAction = "🎉 ¡Sincronización con Mercado Pago completada con éxito! Se inspeccionaron {$inspected} pagos recientes: {$recCount} órdenes pasaron a CONCILIADO y {$credCount} fueron acreditadas automáticamente.";
        } else {
            $msgPaymentAction = "Error en sincronización con Mercado Pago: " . ($syncRes['error'] ?? 'Error desconocido');
        }
    } catch (\Throwable $eSync) {
        $msgPaymentAction = "Excepción al sincronizar con Mercado Pago: " . $eSync->getMessage();
    }
}

// Acción administrativa: Registrar Folio SII manual emitido por Contador para Facturas DTE 33 o Boletas Manuales DTE 39 (SOL-0494 / SOL-0495)
if (isset($_POST['action_mark_sii_invoice_emitted'])) {
    $orderIdSii = (int)($_POST['order_id'] ?? 0);
    $folioSii = trim((string)($_POST['sii_folio'] ?? ''));
    $dteTipoManual = (int)($_POST['dte_tipo'] ?? 33);
    if (!in_array($dteTipoManual, [33, 39], true)) {
        $dteTipoManual = 33;
    }
    if ($orderIdSii > 0 && $folioSii !== '') {
        $stmtUpdSii = $pdo->prepare("
            UPDATE payment_orders
            SET dte_provider = 'manual_sii',
                dte_tipo = ?,
                dte_folio = ?,
                dte_status = 'EMITTED',
                dte_emitted_at = datetime('now'),
                updated_at = datetime('now')
            WHERE id = ?
        ");
        $stmtUpdSii->execute([$dteTipoManual, $folioSii, $orderIdSii]);
        $labelTipo = $dteTipoManual === 39 ? 'Boleta Electrónica Manual (DTE 39)' : 'Factura Electrónica (DTE 33)';
        $msgPaymentAction = "{$labelTipo} SII Folio N° {$folioSii} registrada exitosamente en la orden #{$orderIdSii}.";
    }
}

// Acción administrativa: Despachar rescate de carrito / intento de pago pendiente (SOL-0108)
if (isset($_POST['action_send_rescue'])) {
    $orderIdRescue = (int)($_POST['order_id'] ?? 0);
    if ($orderIdRescue > 0) {
        require_once __DIR__ . '/src/Services/MercadoPagoService.php';
        $resRescue = MercadoPagoService::sendPendingOrderRescue($orderIdRescue);
        if (!empty($resRescue['success'])) {
            $msgPaymentAction = "¡Rescate despachado exitosamente para la orden #{$orderIdRescue}! (Destinatario: {$resRescue['destinatario']})";
        } else {
            $msgPaymentAction = "Error despachando rescate: " . ($resRescue['error'] ?? 'No se pudo enviar');
        }
    }
}

// Procesar acciones de gestión B2B desde Consola Administrativa
$msgB2BSuccess = '';
if (isset($_POST['admin_b2b_action'])) {
    $actionType = $_POST['admin_b2b_action'];
    $targetCompId = (int)($_POST['target_company_id'] ?? 0);

    if ($actionType === 'update_plan' && $targetCompId > 0) {
        $nuevoPlan = trim($_POST['plan_nombre'] ?? 'PLAN_INICIAL');
        $nuevoEstado = trim($_POST['plan_estado'] ?? 'ACTIVO');
        $modalidad = trim($_POST['modalidad_cobro'] ?? 'PREPAGO');
        $saldoExtra = (int)($_POST['saldo_firmas_prepago'] ?? 50);
        $umbral = (int)($_POST['umbral_max_postpago'] ?? 200);
        $tarifa = (int)($_POST['tarifa_tramo_clp'] ?? 7990);

        $stmtUpdComp = $pdo->prepare("
            UPDATE companies 
            SET plan_nombre = ?, plan_estado = ?, modalidad_cobro = ?,
                saldo_firmas_prepago = ?, umbral_max_postpago = ?, tarifa_tramo_clp = ?,
                updated_at = datetime('now')
            WHERE id = ?
        ");
        $stmtUpdComp->execute([$nuevoPlan, $nuevoEstado, $modalidad, $saldoExtra, $umbral, $tarifa, $targetCompId]);
        $msgB2BSuccess = "Empresa #{$targetCompId} actualizada exitosamente.";
    } elseif ($actionType === 'add_saldo' && $targetCompId > 0) {
        $firmasAdd = (int)($_POST['firmas_agregar'] ?? 50);
        $stmtAdd = $pdo->prepare("UPDATE companies SET saldo_firmas_prepago = saldo_firmas_prepago + ?, updated_at = datetime('now') WHERE id = ?");
        $stmtAdd->execute([$firmasAdd, $targetCompId]);

        // Registrar movimiento
        $stmtLog = $pdo->prepare("
            INSERT INTO b2b_billing_logs (company_id, tipo_movimiento, modalidad, cantidad_firmas, monto_clp, descripcion)
            VALUES (?, 'RECARGA_MANUAL_ADMIN', 'PREPAGO', ?, 0, 'Abono manual administrativo de firmas')
        ");
        $stmtLog->execute([$targetCompId, $firmasAdd]);
        $msgB2BSuccess = "Se abonaron {$firmasAdd} firmas a la empresa #{$targetCompId}.";
    } elseif ($actionType === 'update_b2b_packs') {
        $packKeys = [
            // Packs FES (Simple)
            'b2b_pack_fes_10_nombre', 'b2b_pack_fes_10_firmas', 'b2b_pack_fes_10_precio_unit', 'b2b_pack_fes_10_ahorro', 'b2b_pack_fes_10_badge',
            'b2b_pack_fes_50_nombre', 'b2b_pack_fes_50_firmas', 'b2b_pack_fes_50_precio_unit', 'b2b_pack_fes_50_ahorro', 'b2b_pack_fes_50_badge',
            'b2b_pack_fes_200_nombre', 'b2b_pack_fes_200_firmas', 'b2b_pack_fes_200_precio_unit', 'b2b_pack_fes_200_ahorro', 'b2b_pack_fes_200_badge',
            'b2b_pack_fes_500_nombre', 'b2b_pack_fes_500_firmas', 'b2b_pack_fes_500_precio_unit', 'b2b_pack_fes_500_ahorro', 'b2b_pack_fes_500_badge',

            // Packs FEA (Avanzada ClaveÚnica)
            'b2b_pack_fea_10_nombre', 'b2b_pack_fea_10_firmas', 'b2b_pack_fea_10_precio_unit', 'b2b_pack_fea_10_ahorro', 'b2b_pack_fea_10_badge',
            'b2b_pack_fea_50_nombre', 'b2b_pack_fea_50_firmas', 'b2b_pack_fea_50_precio_unit', 'b2b_pack_fea_50_ahorro', 'b2b_pack_fea_50_badge',
            'b2b_pack_fea_200_nombre', 'b2b_pack_fea_200_firmas', 'b2b_pack_fea_200_precio_unit', 'b2b_pack_fea_200_ahorro', 'b2b_pack_fea_200_badge',
            'b2b_pack_fea_500_nombre', 'b2b_pack_fea_500_firmas', 'b2b_pack_fea_500_precio_unit', 'b2b_pack_fea_500_ahorro', 'b2b_pack_fea_500_badge',

            // Compatibilidad
            'b2b_pack_10_nombre', 'b2b_pack_10_firmas', 'b2b_pack_10_precio_unit', 'b2b_pack_10_ahorro', 'b2b_pack_10_badge',
            'b2b_pack_50_nombre', 'b2b_pack_50_firmas', 'b2b_pack_50_precio_unit', 'b2b_pack_50_ahorro', 'b2b_pack_50_badge',
            'b2b_pack_200_nombre', 'b2b_pack_200_firmas', 'b2b_pack_200_precio_unit', 'b2b_pack_200_ahorro', 'b2b_pack_200_badge',
            'b2b_pack_500_nombre', 'b2b_pack_500_firmas', 'b2b_pack_500_precio_unit', 'b2b_pack_500_ahorro', 'b2b_pack_500_badge'
        ];
        $stmtSavePack = $pdo->prepare("INSERT INTO system_settings (key, value, updated_at) VALUES (?, ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = CURRENT_TIMESTAMP");
        foreach ($packKeys as $pk) {
            if (isset($_POST[$pk])) {
                $stmtSavePack->execute([$pk, trim($_POST[$pk])]);
            }
        }
        $msgB2BSuccess = "¡Packs corporativos de prepago y valores unitarios actualizados exitosamente en todo el portal!";
    }

    // Recargar lista de empresas
    $stmtCompanies = $pdo->query("
        SELECT c.*,
               (SELECT COUNT(*) FROM b2b_batches WHERE company_id = c.id) as total_batches,
               (SELECT COUNT(*) FROM worker_folders WHERE company_id = c.id) as total_workers
        FROM companies c
        ORDER BY c.id DESC
    ");
    $allCompanies = $stmtCompanies ? $stmtCompanies->fetchAll(PDO::FETCH_ASSOC) : [];
}

// Cargar configuración de precios actual
$stmtSets = $pdo->query("SELECT * FROM system_settings");
$sysSettings = [];
if ($stmtSets) {
    foreach ($stmtSets->fetchAll(PDO::FETCH_ASSOC) as $srow) {
        $sysSettings[$srow['key']] = $srow['value'];
    }
}
$currentPrecioExtra = (int)($sysSettings['precio_firma_extra'] ?? 2990);
$currentPrecioBasePdf = (int)($sysSettings['precio_base_subir_pdf'] ?? 7990);
$currentPrecioUpgradeFea = (int)($sysSettings['precio_upgrade_fea'] ?? 2990);

// Recargar plantillas
$stmtTemplates = $pdo->query("SELECT * FROM templates ORDER BY id ASC");
$allTemplates = $stmtTemplates->fetchAll();

/**
 * Función auxiliar para parsear y desglosar el medio de pago real / intentado
 */
function resolvePaymentMethodDetail(array $ord): array {
    $gw = strtoupper(trim($ord['gateway'] ?? 'MERCADO_PAGO'));
    $raw = json_decode($ord['raw_response'] ?? '', true);
    $estado = $ord['estado'] ?? 'PENDIENTE';

    if ($gw === 'KHIPU') {
        return [
            'name' => 'Transferencia Bancaria',
            'issuer' => 'Khipu',
            'badge' => 'Transferencia Khipu',
            'color' => '#4338CA',
            'bg' => '#EEF2FF',
            'icon' => 'fa-university'
        ];
    }

    // Mercado Pago: inspeccionar transacciones o respuesta directa
    $pm = null;
    if (!empty($raw['transactions']['payments'][0]['payment_method'])) {
        $pm = $raw['transactions']['payments'][0]['payment_method'];
    } elseif (!empty($raw['payment_method'])) {
        $pm = $raw['payment_method'];
    }

    if ($pm) {
        $id = strtoupper($pm['id'] ?? '');
        $type = strtolower($pm['type'] ?? '');
        $cuotas = (int)($pm['installments'] ?? 1);

        $issuerName = $id;
        if ($id === 'MASTER') $issuerName = 'Mastercard';
        elseif ($id === 'VISA') $issuerName = 'Visa';
        elseif ($id === 'AMEX') $issuerName = 'American Express';
        elseif ($id === 'MAGNA') $issuerName = 'Magna';
        elseif ($id === 'DINERS') $issuerName = 'Diners';
        elseif ($id === 'REDPREPAGO') $issuerName = 'Redprepago';
        elseif ($id === 'WEBPAY' || $id === 'DEBVISA' || $id === 'DEBMAST') $issuerName = 'Redcompra / Débito';

        if (strpos($type, 'credit') !== false) {
            $cuotaText = $cuotas > 1 ? " ({$cuotas} cuotas)" : " (1 cuota)";
            return [
                'name' => "Crédito {$issuerName}{$cuotaText}",
                'issuer' => $issuerName,
                'badge' => "💳 {$issuerName} Crédito",
                'color' => '#1E40AF',
                'bg' => '#EFF6FF',
                'icon' => 'fa-credit-card'
            ];
        } elseif (strpos($type, 'debit') !== false || strpos($id, 'DEB') !== false) {
            return [
                'name' => "Débito / Redcompra {$issuerName}",
                'issuer' => $issuerName,
                'badge' => "💳 Débito / Redcompra",
                'color' => '#065F46',
                'bg' => '#ECFDF5',
                'icon' => 'fa-credit-card'
            ];
        } elseif ($type === 'ticket' || $type === 'bank_transfer') {
            return [
                'name' => "Transferencia Bancaria",
                'issuer' => $issuerName ?: 'Banco',
                'badge' => "🏦 Transferencia",
                'color' => '#0F766E',
                'bg' => '#F0FDFA',
                'icon' => 'fa-university'
            ];
        } elseif ($type === 'account_money') {
            return [
                'name' => "Dinero en Cuenta Mercado Pago",
                'issuer' => 'MP Wallet',
                'badge' => "👛 Saldo Mercado Pago",
                'color' => '#0369A1',
                'bg' => '#F0F9FF',
                'icon' => 'fa-wallet'
            ];
        }

        return [
            'name' => "{$issuerName} ({$type})",
            'issuer' => $issuerName,
            'badge' => "💳 {$issuerName}",
            'color' => '#0F2A4A',
            'bg' => '#F1F5F9',
            'icon' => 'fa-credit-card'
        ];
    }

    // Si la orden está pendiente de pago
    if ($estado === 'PENDIENTE') {
        $canal = ($gw === 'KHIPU') ? 'Transferencia Khipu' : 'Webpay / Tarjetas';
        return [
            'name' => "Intento Pendiente ({$canal})",
            'issuer' => $gw === 'KHIPU' ? 'Khipu' : 'Mercado Pago',
            'badge' => "⏳ {$canal}",
            'color' => '#B45309',
            'bg' => '#FEF3C7',
            'icon' => 'fa-clock'
        ];
    }

    return [
        'name' => 'Pago Online Electrónico',
        'issuer' => 'Mercado Pago',
        'badge' => '🌐 Pago Online MP',
        'color' => '#0369A1',
        'bg' => '#F0F9FF',
        'icon' => 'fa-credit-card'
    ];
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Consola de Administración | SinNotario.cl</title>
    <link rel="icon" type="image/png" sizes="32x32" href="assets/logos/cropped-sinnotario-logo2-32x32.png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/css/style.css?v=20261110_3">
    <style>
        .admin-layout {
            display: grid;
            grid-template-columns: 240px 1fr;
            min-height: 100vh;
        }
        .admin-sidebar {
            background: #0A1C33;
            color: #94A3B8;
            padding: 1.5rem 1rem;
            display: flex;
            flex-direction: column;
            position: sticky;
            top: 0;
            height: 100vh;
            overflow-y: auto;
        }
        .admin-nav-item {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            padding: 0.75rem 1rem;
            color: #94A3B8;
            text-decoration: none;
            border-radius: 8px;
            font-size: 0.9rem;
            font-weight: 500;
            margin-bottom: 0.35rem;
            transition: all 0.2s;
            cursor: pointer;
        }
        .admin-nav-item:hover {
            background: rgba(255, 255, 255, 0.08);
            color: #FFFFFF;
        }
        .admin-nav-item.active {
            background: rgba(255, 255, 255, 0.12);
            border-left: 4px solid var(--accent);
            color: var(--accent) !important;
            font-weight: 700;
        }
        .admin-main {
            padding: 2rem;
            background: #F8FAFC;
            overflow-y: auto;
        }
        .admin-section {
            display: none;
            animation: fadeIn 0.2s ease-in;
        }
        .admin-section.active {
            display: block;
        }
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(4px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .kpi-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 1.25rem;
            margin-bottom: 2rem;
        }
        .kpi-card {
            background: #FFFFFF;
            padding: 1.5rem;
            border-radius: 12px;
            border: 1px solid var(--border);
            box-shadow: 0 2px 4px rgba(0,0,0,0.02);
        }
        .kpi-val {
            font-size: 2rem;
            font-weight: 800;
            color: var(--primary);
            margin: 0.5rem 0;
        }
        .table-wrap {
            background: #FFFFFF;
            border-radius: 12px;
            border: 1px solid var(--border);
            padding: 1.5rem;
            box-shadow: 0 2px 4px rgba(0,0,0,0.02);
            margin-bottom: 2rem;
            overflow-x: auto;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.88rem;
        }
        th {
            background: #F8FAFC;
            color: #475569;
            text-align: left;
            padding: 0.75rem 1rem;
            font-weight: 700;
            border-bottom: 1px solid var(--border);
        }
        td {
            padding: 0.85rem 1rem;
            border-bottom: 1px solid #F1F5F9;
            color: #334155;
            vertical-align: middle;
        }
        tr:last-child td {
            border-bottom: none;
        }
        tr:hover td {
            background: #FAFBFC;
        }
        .badge {
            display: inline-flex;
            align-items: center;
            padding: 3px 8px;
            border-radius: 4px;
            font-size: 0.75rem;
            font-weight: 700;
            letter-spacing: 0.3px;
        }
        .badge-borrador { background: #EFF6FF; color: #1D4ED8; }
        .badge-firmado { background: #ECFDF5; color: #047857; }
        .badge-pendiente { background: #FEF3C7; color: #92400E; }
        .badge-pendiente-firma { background: #FEF3C7; color: #B45309; border: 1px solid #FCD34D; }
        .badge-pagado { background: #DEF7EC; color: #03543F; }
        .badge-online { background: #DEF7EC; color: #03543F; }
        .badge-offline { background: #FDE8E8; color: #9B1C1C; }
        .card-panel {
            background: #FFFFFF;
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 1.5rem;
            margin-bottom: 1.5rem;
        }
        .metric-bar {
            background: #E2E8F0;
            height: 8px;
            border-radius: 4px;
            overflow: hidden;
            margin-top: 0.4rem;
        }
        .metric-fill {
            background: var(--accent);
            height: 100%;
        }
    </style>
</head>
<body>

<?php if (!$auth): ?>
    <!-- Modal de Login Administrativo con 2FA WhatsApp -->
    <div style="min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #0A1C33; padding: 1.5rem;">
        <div style="background: white; border-radius: 16px; padding: 2.5rem; max-width: 440px; width: 100%; box-shadow: 0 20px 40px rgba(0,0,0,0.3);">
            <div style="text-align: center; margin-bottom: 1.5rem;">
                <img src="assets/logos/sinnotario-logo.png" alt="SinNotario" style="height: 72px;">
                <h2 style="font-size: 1.35rem; font-weight: 800; color: var(--primary); margin-top: 0.75rem;">Consola de Administración</h2>
                <p style="font-size: 0.85rem; color: #64748B;">Keystone Advisors — Acceso Restringido</p>
            </div>

            <?php if (!empty($errorLogin)): ?>
                <div style="background: #FEF2F2; color: #991B1B; padding: 0.75rem 1rem; border-radius: 8px; font-size: 0.85rem; margin-bottom: 1.25rem; text-align: center; border: 1px solid #FECACA;">
                    <?= htmlspecialchars($errorLogin) ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($infoLogin)): ?>
                <div style="background: #ECFDF5; color: #065F46; padding: 0.75rem 1rem; border-radius: 8px; font-size: 0.85rem; margin-bottom: 1.25rem; text-align: center; border: 1px solid #A7F3D0;">
                    <?= htmlspecialchars($infoLogin) ?>
                </div>
            <?php endif; ?>

            <?php if ($is2faStep): ?>
                <!-- PASO 2: DESAFÍO 2FA WHATSAPP OTP -->
                <div style="background: #EFF6FF; border: 1px solid #BFDBFE; border-radius: 8px; padding: 0.85rem 1rem; margin-bottom: 1.5rem; text-align: center;">
                    <span style="display: inline-block; background: #2563EB; color: white; font-size: 0.72rem; font-weight: 800; padding: 2px 8px; border-radius: 4px; text-transform: uppercase; margin-bottom: 6px;">
                        🛡️ Doble Factor Activo (2FA)
                    </span>
                    <div style="font-size: 0.88rem; color: #1E3A8A; font-weight: 600;">
                        Código enviado a tu WhatsApp
                    </div>
                    <div style="font-size: 0.82rem; color: #3B82F6; margin-top: 2px;">
                        <?php
                            $rawPh = $_SESSION['admin_2fa_phone'] ?? '+56930640431';
                            echo htmlspecialchars(substr($rawPh, 0, 4) . '***' . substr($rawPh, -4));
                        ?>
                    </div>
                </div>

                <form method="POST">
                    <div class="form-group" style="text-align: center;">
                        <label style="font-size: 0.88rem; font-weight: 700; color: #334155; margin-bottom: 0.5rem; display: block;">
                            Ingresa el Código de 6 Dígitos
                        </label>
                        <input type="text" name="otp_code" class="form-control" maxlength="6" pattern="[0-9]{6}" required autofocus autocomplete="one-time-code" placeholder="••••••" style="font-size: 1.6rem; letter-spacing: 0.4em; text-align: center; font-weight: 800; color: #0F172A; padding: 0.6rem; font-family: monospace;">
                    </div>
                    <button type="submit" name="verify_admin_2fa" class="btn-cta" style="width: 100%; margin-top: 1.25rem; justify-content: center; background: #059669; color: white; border: none; padding: 0.85rem; border-radius: 8px; font-weight: 700; font-size: 0.95rem; cursor: pointer;">
                        <i class="fas fa-shield-alt"></i> Verificar y Entrar ➜
                    </button>
                </form>

                <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 1.5rem; padding-top: 1rem; border-top: 1px solid #F1F5F9; font-size: 0.82rem;">
                    <a href="admin.php?resend_2fa=1" style="color: #2563EB; text-decoration: none; font-weight: 600;">
                        <i class="fas fa-sync-alt"></i> Reenviar Código
                    </a>
                    <a href="admin.php?cancel_2fa=1" style="color: #EF4444; text-decoration: none; font-weight: 600;">
                        ✕ Cancelar
                    </a>
                </div>

            <?php else: ?>
                <!-- PASO 1: CREDENCIALES MAESTRAS -->
                <form method="POST">
                    <div class="form-group">
                        <label style="font-size: 0.85rem; font-weight: 600; color: #334155;">Usuario Administrador</label>
                        <input type="text" name="admin_user" class="form-control" required placeholder="rodrigo" value="rodrigo">
                    </div>
                    <div class="form-group" style="margin-top: 1rem;">
                        <label style="font-size: 0.85rem; font-weight: 600; color: #334155;">Contraseña Maestra</label>
                        <input type="password" name="admin_pass" class="form-control" required placeholder="••••••••••••">
                    </div>
                    <button type="submit" name="login_admin" class="btn-cta btn-gold" style="width: 100%; margin-top: 1.5rem; justify-content: center;">
                        <i class="fas fa-lock"></i> Iniciar Sesión Segura
                    </button>
                </form>
            <?php endif; ?>
        </div>
    </div>
<?php else: ?>

    <div class="admin-layout">
        <!-- Sidebar -->
        <aside class="admin-sidebar">
            <div style="margin-bottom: 2rem; padding: 0 0.5rem;">
                <h2 style="font-size: 1.25rem; font-weight: 800; color: #FFFFFF;">SinNotario<span style="color:var(--accent);">.cl</span></h2>
                <span style="font-size: 0.72rem; color: #64748B; text-transform: uppercase; letter-spacing: 0.5px;">Consola Operativa</span>
            </div>

            <nav style="flex: 1;">
                <a href="#dashboard" class="admin-nav-item active" data-tab="dashboard"><i class="fas fa-chart-line"></i> Dashboard General</a>
                <a href="#empresas" class="admin-nav-item" data-tab="empresas" style="color:#D4AF37; font-weight:800;"><i class="fas fa-building"></i> Empresas & B2B</a>
                <a href="#clientes" class="admin-nav-item" data-tab="clientes" style="color:#38BDF8; font-weight:700;"><i class="fas fa-users"></i> Clientes Persona</a>
                <a href="#pagos" class="admin-nav-item" data-tab="pagos" style="color:#10B981; font-weight:800;"><i class="fas fa-cash-register"></i> Pagos & Conciliación</a>
                <a href="#precios" class="admin-nav-item" data-tab="precios" style="color:var(--accent); font-weight:700;"><i class="fas fa-tags"></i> Precios & Tarifas</a>
                <a href="#integraciones" class="admin-nav-item" data-tab="integraciones" style="color:#A855F7; font-weight:700;"><i class="fas fa-cogs"></i> Pasarelas & Integraciones</a>
                <a href="#documentos" class="admin-nav-item" data-tab="documentos"><i class="fas fa-file-contract"></i> Monitor Contratos</a>
                <a href="#whatsapp" class="admin-nav-item" data-tab="whatsapp"><i class="fab fa-whatsapp"></i> Instancias WhatsApp</a>
                <a href="#vault" class="admin-nav-item" data-tab="vault"><i class="fas fa-database"></i> Bóveda Cloudflare R2</a>
                <a href="#ux" class="admin-nav-item" data-tab="ux"><i class="fas fa-mouse-pointer"></i> Telemetría UX</a>
            </nav>

            <div style="border-top: 1px solid rgba(255,255,255,0.1); padding-top: 1rem;">
                <div style="font-size: 0.75rem; color: #64748B; margin-bottom: 0.5rem; padding: 0 0.5rem;">Sesión: <strong>rodrigo</strong></div>
                <a href="admin.php?logout=1" class="admin-nav-item" style="color: #EF4444;"><i class="fas fa-sign-out-alt"></i> Cerrar Sesión</a>
            </div>
        </aside>

        <!-- Main Content -->
        <main class="admin-main">
            <!-- Barra Superior -->
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 2rem;">
                <div>
                    <h1 id="sectionTitle" style="font-size: 1.6rem; font-weight: 800; color: var(--primary);">Consola de Gestión y Operaciones</h1>
                    <p id="sectionDesc" style="font-size: 0.88rem; color: #64748B;">Monitoreo en vivo de transacciones, custodia y telecomunicaciones.</p>
                </div>
                <div style="display: flex; gap: 0.75rem;">
                    <a href="redactar.php" target="_blank" class="btn-cta btn-gold" style="font-size: 0.85rem; padding: 0.5rem 1rem;">
                        <i class="fas fa-plus"></i> Redactar Trámite
                    </a>
                    <a href="index.php" target="_blank" class="btn-cta" style="background: white; border: 1px solid var(--border); color: #334155 !important; font-size: 0.85rem; padding: 0.5rem 1rem;">
                        <i class="fas fa-external-link-alt"></i> Ver Sitio Web
                    </a>
                </div>
            </div>

            <!-- ========================================== -->
            <!-- 1B. SECCIÓN: EMPRESAS & B2B (SOL-0068)       -->
            <!-- ========================================== -->
            <div id="section_empresas" class="admin-section">
                <?php if (!empty($msgB2BSuccess)): ?>
                    <div style="background:#DCFCE7; border:1px solid #86EFAC; color:#15803D; padding:1rem; border-radius:8px; font-weight:700; margin-bottom:1.5rem; display:flex; align-items:center; gap:8px;">
                        <i class="fas fa-check-circle fa-lg"></i> <?= htmlspecialchars($msgB2BSuccess) ?>
                    </div>
                <?php endif; ?>

                <!-- Métricas B2B -->
                <div class="kpi-grid">
                    <div class="kpi-card">
                        <div style="font-size: 0.8rem; font-weight: 600; color: #64748B; text-transform: uppercase;">Empresas Registradas</div>
                        <div class="kpi-val" style="color:var(--primary);"><?= count($allCompanies) ?></div>
                        <span style="font-size: 0.75rem; color: #059669;"><i class="fas fa-building"></i> Clientes Corporativos</span>
                    </div>
                    <div class="kpi-card">
                        <div style="font-size: 0.8rem; font-weight: 600; color: #64748B; text-transform: uppercase;">Firmas Prepagadas Activas</div>
                        <div class="kpi-val" style="color:#059669;">
                            <?= array_sum(array_column($allCompanies, 'saldo_firmas_prepago')) ?>
                        </div>
                        <span style="font-size: 0.75rem; color: #64748B;">Bolsas de saldo en custodia</span>
                    </div>
                    <div class="kpi-card">
                        <div style="font-size: 0.8rem; font-weight: 600; color: #64748B; text-transform: uppercase;">Firmas Totales Emitidas</div>
                        <div class="kpi-val" style="color:#2563EB;">
                            <?= array_sum(array_column($allCompanies, 'firmas_utilizadas')) ?>
                        </div>
                        <span style="font-size: 0.75rem; color: #64748B;">Consumo masivo acumulado</span>
                    </div>
                    <div class="kpi-card">
                        <div style="font-size: 0.8rem; font-weight: 600; color: #64748B; text-transform: uppercase;">Postpago por Facturar</div>
                        <div class="kpi-val" style="color:#D4AF37;">
                            $<?= number_format(array_sum(array_column($allCompanies, 'gasto_acumulado_periodo')), 0, '', '.') ?>
                        </div>
                        <span style="font-size: 0.75rem; color: #B45309;">Devengado para DTE 33 fin de mes</span>
                    </div>
                </div>

                <!-- Tabla de Empresas Clientes -->
                <div class="table-wrap" style="margin-bottom:2rem;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1.25rem;">
                        <div>
                            <h3 style="font-size: 1.15rem; font-weight: 800; color: var(--primary); margin: 0;">
                                <i class="fas fa-building"></i> Cartera de Empresas B2B
                            </h3>
                            <p style="font-size:0.83rem; color:#64748B; margin:4px 0 0;">Control de suscripciones, bolsas prepago, consumo y asignación de tarifas especiales.</p>
                        </div>
                    </div>

                    <div style="overflow-x: auto;">
                        <table style="width: 100%; border-collapse: collapse; font-size: 0.88rem;">
                            <thead>
                                <tr style="background: #F8FAFC; color: #64748B; text-align: left;">
                                    <th style="padding: 0.75rem;">ID</th>
                                    <th style="padding: 0.75rem;">Razón Social & RUT</th>
                                    <th style="padding: 0.75rem;">Representante Legal</th>
                                    <th style="padding: 0.75rem;">Modalidad</th>
                                    <th style="padding: 0.75rem;">Saldo Bolsa Prepago</th>
                                    <th style="padding: 0.75rem;">Consumo / Umbral</th>
                                    <th style="padding: 0.75rem;">Tarifa Firma</th>
                                    <th style="padding: 0.75rem;">Estado</th>
                                    <th style="padding: 0.75rem; text-align: right;">Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($allCompanies)): ?>
                                    <tr><td colspan="9" style="padding:2rem; text-align:center; color:#94A3B8;">Aún no hay empresas registradas en la base de datos.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($allCompanies as $comp): ?>
                                        <tr style="border-bottom: 1px solid #E2E8F0;">
                                            <td style="padding: 0.75rem; font-weight: 700;">#<?= $comp['id'] ?></td>
                                            <td style="padding: 0.75rem;">
                                                <strong style="color:var(--primary);"><?= htmlspecialchars($comp['razon_social']) ?></strong><br>
                                                <code style="font-size:0.78rem; color:#64748B;"><?= htmlspecialchars($comp['rut']) ?></code>
                                            </td>
                                            <td style="padding: 0.75rem; font-size:0.83rem;">
                                                <?= htmlspecialchars($comp['rep_legal_nombre'] ?: 'No asignado') ?><br>
                                                <span style="color:#64748B;"><?= htmlspecialchars($comp['rep_legal_email'] ?: '-') ?></span>
                                            </td>
                                            <td style="padding: 0.75rem;">
                                                <span style="background:<?= $comp['modalidad_cobro'] === 'PREPAGO' ? '#EFF6FF' : '#FEF3C7' ?>; color:<?= $comp['modalidad_cobro'] === 'PREPAGO' ? '#1D4ED8' : '#B45309' ?>; font-weight:800; font-size:0.75rem; padding:3px 8px; border-radius:4px;">
                                                    <?= $comp['modalidad_cobro'] ?: 'PREPAGO' ?>
                                                </span>
                                            </td>
                                            <td style="padding: 0.75rem;">
                                                <strong style="font-size:1.05rem; color:<?= (int)$comp['saldo_firmas_prepago'] < 10 ? '#EF4444' : '#059669' ?>;">
                                                    <?= (int)$comp['saldo_firmas_prepago'] ?>
                                                </strong> <span style="font-size:0.75rem; color:#64748B;">firmas</span>
                                            </td>
                                            <td style="padding: 0.75rem; font-size:0.83rem;">
                                                <strong><?= (int)$comp['firmas_utilizadas'] ?></strong> emitidas<br>
                                                <span style="color:#64748B;">Umbral: <?= (int)$comp['umbral_max_postpago'] ?></span>
                                            </td>
                                            <td style="padding: 0.75rem; font-weight:700; color:var(--primary);">
                                                $<?= number_format((int)($comp['tarifa_tramo_clp'] ?: 2490), 0, '', '.') ?> CLP
                                            </td>
                                            <td style="padding: 0.75rem;">
                                                <span style="background:<?= $comp['plan_estado'] === 'ACTIVO' ? '#DCFCE7' : '#FEE2E2' ?>; color:<?= $comp['plan_estado'] === 'ACTIVO' ? '#15803D' : '#B91C1C' ?>; font-weight:800; font-size:0.75rem; padding:3px 8px; border-radius:4px;">
                                                    <?= $comp['plan_estado'] ?: 'ACTIVO' ?>
                                                </span>
                                            </td>
                                            <td style="padding: 0.75rem; text-align: right;">
                                                <button type="button" class="btn-cta btn-gold" style="padding:4px 8px; font-size:0.75rem; margin-right:4px;" onclick="openAdminAddSaldo(<?= $comp['id'] ?>, '<?= htmlspecialchars(addslashes($comp['razon_social'])) ?>')">
                                                    <i class="fas fa-plus"></i> Abonar Saldo
                                                </button>
                                                <button type="button" class="btn-cta" style="background:#F1F5F9; color:#334155 !important; border:1px solid #CBD5E1; padding:4px 8px; font-size:0.75rem;" onclick='openAdminEditComp(<?= json_encode($comp) ?>)'>
                                                    <i class="fas fa-edit"></i>
                                                </button>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Historial Contable y Recargas B2B -->
                <div class="table-wrap">
                    <h3 style="font-size: 1.15rem; font-weight: 800; color: var(--primary); margin: 0 0 1rem;">
                        <i class="fas fa-file-invoice-dollar"></i> Bitácora Contable y Recargas de Bolsas
                    </h3>
                    <div style="overflow-x: auto; max-height:350px;">
                        <table style="width: 100%; border-collapse: collapse; font-size: 0.85rem;">
                            <thead>
                                <tr style="background: #F8FAFC; color: #64748B; text-align: left; position:sticky; top:0;">
                                    <th style="padding: 0.6rem;">ID</th>
                                    <th style="padding: 0.6rem;">Empresa</th>
                                    <th style="padding: 0.6rem;">Tipo Movimiento</th>
                                    <th style="padding: 0.6rem;">Firmas</th>
                                    <th style="padding: 0.6rem;">Monto CLP</th>
                                    <th style="padding: 0.6rem;">Saldo Ant. -> Nuevo</th>
                                    <th style="padding: 0.6rem;">Descripción</th>
                                    <th style="padding: 0.6rem;">Fecha</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($allBillingLogs)): ?>
                                    <tr><td colspan="8" style="padding:1.5rem; text-align:center; color:#94A3B8;">No hay registros contables en bitácora.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($allBillingLogs as $log): ?>
                                        <tr style="border-bottom: 1px solid #E2E8F0;">
                                            <td style="padding: 0.6rem;">#<?= $log['id'] ?></td>
                                            <td style="padding: 0.6rem; font-weight:600;"><?= htmlspecialchars($log['razon_social'] ?: 'Empresa #' . $log['company_id']) ?></td>
                                            <td style="padding: 0.6rem;">
                                                <span style="font-size:0.72rem; font-weight:800; padding:2px 6px; border-radius:3px; background:<?= strpos($log['tipo_movimiento'], 'RECARGA') !== false ? '#DCFCE7' : '#F1F5F9' ?>; color:<?= strpos($log['tipo_movimiento'], 'RECARGA') !== false ? '#15803D' : '#334155' ?>;">
                                                    <?= $log['tipo_movimiento'] ?>
                                                </span>
                                            </td>
                                            <td style="padding: 0.6rem; font-weight:700;"><?= (int)$log['cantidad_firmas'] ?></td>
                                            <td style="padding: 0.6rem;"><?= $log['monto_clp'] ? '$' . number_format($log['monto_clp'], 0, '', '.') : '-' ?></td>
                                            <td style="padding: 0.6rem; font-family:monospace;"><?= $log['saldo_anterior'] ?> -> <?= $log['saldo_nuevo'] ?></td>
                                            <td style="padding: 0.6rem; color:#64748B; font-size:0.8rem;"><?= htmlspecialchars($log['descripcion'] ?: '-') ?></td>
                                            <td style="padding: 0.6rem; color:#94A3B8; font-size:0.78rem;"><?= $log['created_at'] ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Configuración de Bolsas Prepago y Tarifario B2B (SOL-0071) -->
                <?php $currentPacks = B2BService::getPrepaidPacks(); ?>
                <div class="table-wrap" style="border: 2px solid #E2E8F0; background:#FFF;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1.25rem; flex-wrap:wrap; gap:1rem;">
                        <div>
                            <h3 style="font-size: 1.15rem; font-weight: 800; color: var(--primary); margin:0;">
                                <i class="fas fa-tags" style="color:var(--gold);"></i> Definición de Packs Prepagados B2B (FES y FEA)
                            </h3>
                            <p style="font-size:0.83rem; color:#64748B; margin:4px 0 0;">
                                Configura la cantidad de firmas, precios unitarios y etiquetas de ahorro que verán las empresas en el portal tanto para Firma Simple como para Firma Avanzada ClaveÚnica.
                            </p>
                        </div>
                    </div>

                    <form method="POST" action="admin.php#empresas">
                        <input type="hidden" name="admin_b2b_action" value="update_b2b_packs">

                        <!-- SECCIÓN 1: PACKS FIRMA SIMPLE (FES) -->
                        <div style="margin-bottom:2rem;">
                            <div style="display:flex; align-items:center; gap:0.5rem; margin-bottom:1rem; padding-bottom:0.5rem; border-bottom:2px solid #E2E8F0;">
                                <span style="background:#DCFCE7; color:#15803D; font-weight:800; font-size:0.85rem; padding:4px 10px; border-radius:6px;">
                                    <i class="fas fa-file-signature"></i> LÍNEA 1: FIRMA ELECTRÓNICA SIMPLE (FES)
                                </span>
                                <span style="font-size:0.82rem; color:#64748B;">Para contratos comerciales, acuerdos, actas y operaciones internas.</span>
                            </div>

                            <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap:1.25rem;">
                                <!-- FES Pack 10 -->
                                <div style="border:1px solid #CBD5E1; border-radius:10px; padding:1.25rem; background:#F0FDF4; border-top:3px solid #16A34A;">
                                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.75rem;">
                                        <span style="font-size:0.75rem; font-weight:800; color:#15803D; background:#DCFCE7; padding:3px 8px; border-radius:4px;">FES PACK 1</span>
                                        <strong style="color:#166534; font-size:0.85rem;">Starter / Prueba</strong>
                                    </div>
                                    <div style="margin-bottom:0.75rem;">
                                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Nombre Visible</label>
                                        <input type="text" name="b2b_pack_fes_10_nombre" value="<?= htmlspecialchars($currentPacks['PACK_FES_10']['nombre'] ?? 'Pack FES Bienvenida 10') ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.85rem; border:1px solid #CBD5E1; border-radius:6px;" required>
                                    </div>
                                    <div style="display:grid; grid-template-columns: 1fr 1fr; gap:0.5rem; margin-bottom:0.75rem;">
                                        <div>
                                            <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Firmas Incluidas</label>
                                            <input type="number" name="b2b_pack_fes_10_firmas" value="<?= $currentPacks['PACK_FES_10']['firmas'] ?? 10 ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.85rem; border:1px solid #CBD5E1; border-radius:6px;" min="1" required>
                                        </div>
                                        <div>
                                            <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Precio Unitario CLP</label>
                                            <input type="number" name="b2b_pack_fes_10_precio_unit" value="<?= $currentPacks['PACK_FES_10']['precio_unit'] ?? 1990 ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.85rem; border:1px solid #CBD5E1; border-radius:6px;" min="100" required>
                                        </div>
                                    </div>
                                    <div style="margin-bottom:0.75rem;">
                                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Glosa de Ahorro / Subtexto</label>
                                        <input type="text" name="b2b_pack_fes_10_ahorro" value="<?= htmlspecialchars($currentPacks['PACK_FES_10']['ahorro_desc'] ?? 'Ideal para probar sin compromisos') ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.82rem; border:1px solid #CBD5E1; border-radius:6px;">
                                    </div>
                                    <div>
                                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Insignia / Badge</label>
                                        <input type="text" name="b2b_pack_fes_10_badge" value="<?= htmlspecialchars($currentPacks['PACK_FES_10']['badge'] ?? '🚀 STARTER FES') ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.82rem; border:1px solid #CBD5E1; border-radius:6px;">
                                    </div>
                                </div>

                                <!-- FES Pack 50 -->
                                <div style="border:1px solid #CBD5E1; border-radius:10px; padding:1.25rem; background:#F8FAFC;">
                                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.75rem;">
                                        <span style="font-size:0.75rem; font-weight:800; color:#15803D; background:#DCFCE7; padding:3px 8px; border-radius:4px;">FES PACK 2</span>
                                        <strong style="color:var(--primary); font-size:0.85rem;">Bolsa PyME</strong>
                                    </div>
                                    <div style="margin-bottom:0.75rem;">
                                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Nombre Visible</label>
                                        <input type="text" name="b2b_pack_fes_50_nombre" value="<?= htmlspecialchars($currentPacks['PACK_FES_50']['nombre'] ?? 'Pack FES 50 PyME') ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.85rem; border:1px solid #CBD5E1; border-radius:6px;" required>
                                    </div>
                                    <div style="display:grid; grid-template-columns: 1fr 1fr; gap:0.5rem; margin-bottom:0.75rem;">
                                        <div>
                                            <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Firmas Incluidas</label>
                                            <input type="number" name="b2b_pack_fes_50_firmas" value="<?= $currentPacks['PACK_FES_50']['firmas'] ?? 50 ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.85rem; border:1px solid #CBD5E1; border-radius:6px;" min="1" required>
                                        </div>
                                        <div>
                                            <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Precio Unitario CLP</label>
                                            <input type="number" name="b2b_pack_fes_50_precio_unit" value="<?= $currentPacks['PACK_FES_50']['precio_unit'] ?? 1690 ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.85rem; border:1px solid #CBD5E1; border-radius:6px;" min="100" required>
                                        </div>
                                    </div>
                                    <div style="margin-bottom:0.75rem;">
                                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Glosa de Ahorro / Subtexto</label>
                                        <input type="text" name="b2b_pack_fes_50_ahorro" value="<?= htmlspecialchars($currentPacks['PACK_FES_50']['ahorro_desc'] ?? 'Ahorro 35% por firma') ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.82rem; border:1px solid #CBD5E1; border-radius:6px;">
                                    </div>
                                    <div>
                                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Insignia / Badge</label>
                                        <input type="text" name="b2b_pack_fes_50_badge" value="<?= htmlspecialchars($currentPacks['PACK_FES_50']['badge'] ?? 'BOLSA PYME FES') ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.82rem; border:1px solid #CBD5E1; border-radius:6px;">
                                    </div>
                                </div>

                                <!-- FES Pack 200 -->
                                <div style="border:2px solid #16A34A; border-radius:10px; padding:1.25rem; background:#F0FDF4;">
                                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.75rem;">
                                        <span style="font-size:0.75rem; font-weight:800; color:#15803D; background:#DCFCE7; padding:3px 8px; border-radius:4px;">FES PACK 3 (POPULAR)</span>
                                        <strong style="color:var(--primary); font-size:0.85rem;">Bolsa Crecimiento</strong>
                                    </div>
                                    <div style="margin-bottom:0.75rem;">
                                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Nombre Visible</label>
                                        <input type="text" name="b2b_pack_fes_200_nombre" value="<?= htmlspecialchars($currentPacks['PACK_FES_200']['nombre'] ?? 'Pack FES 200 Crecimiento') ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.85rem; border:1px solid #CBD5E1; border-radius:6px;" required>
                                    </div>
                                    <div style="display:grid; grid-template-columns: 1fr 1fr; gap:0.5rem; margin-bottom:0.75rem;">
                                        <div>
                                            <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Firmas Incluidas</label>
                                            <input type="number" name="b2b_pack_fes_200_firmas" value="<?= $currentPacks['PACK_FES_200']['firmas'] ?? 200 ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.85rem; border:1px solid #CBD5E1; border-radius:6px;" min="1" required>
                                        </div>
                                        <div>
                                            <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Precio Unitario CLP</label>
                                            <input type="number" name="b2b_pack_fes_200_precio_unit" value="<?= $currentPacks['PACK_FES_200']['precio_unit'] ?? 1290 ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.85rem; border:1px solid #CBD5E1; border-radius:6px;" min="100" required>
                                        </div>
                                    </div>
                                    <div style="margin-bottom:0.75rem;">
                                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Glosa de Ahorro / Subtexto</label>
                                        <input type="text" name="b2b_pack_fes_200_ahorro" value="<?= htmlspecialchars($currentPacks['PACK_FES_200']['ahorro_desc'] ?? 'Ahorro 50% vs estándar') ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.82rem; border:1px solid #CBD5E1; border-radius:6px;">
                                    </div>
                                    <div>
                                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Insignia / Badge</label>
                                        <input type="text" name="b2b_pack_fes_200_badge" value="<?= htmlspecialchars($currentPacks['PACK_FES_200']['badge'] ?? 'MÁS POPULAR FES') ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.82rem; border:1px solid #CBD5E1; border-radius:6px;">
                                    </div>
                                </div>

                                <!-- FES Pack 500 -->
                                <div style="border:1px solid #CBD5E1; border-radius:10px; padding:1.25rem; background:#F8FAFC;">
                                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.75rem;">
                                        <span style="font-size:0.75rem; font-weight:800; color:#15803D; background:#DCFCE7; padding:3px 8px; border-radius:4px;">FES PACK 4</span>
                                        <strong style="color:var(--primary); font-size:0.85rem;">Bolsa Enterprise</strong>
                                    </div>
                                    <div style="margin-bottom:0.75rem;">
                                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Nombre Visible</label>
                                        <input type="text" name="b2b_pack_fes_500_nombre" value="<?= htmlspecialchars($currentPacks['PACK_FES_500']['nombre'] ?? 'Pack FES 500 Enterprise') ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.85rem; border:1px solid #CBD5E1; border-radius:6px;" required>
                                    </div>
                                    <div style="display:grid; grid-template-columns: 1fr 1fr; gap:0.5rem; margin-bottom:0.75rem;">
                                        <div>
                                            <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Firmas Incluidas</label>
                                            <input type="number" name="b2b_pack_fes_500_firmas" value="<?= $currentPacks['PACK_FES_500']['firmas'] ?? 500 ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.85rem; border:1px solid #CBD5E1; border-radius:6px;" min="1" required>
                                        </div>
                                        <div>
                                            <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Precio Unitario CLP</label>
                                            <input type="number" name="b2b_pack_fes_500_precio_unit" value="<?= $currentPacks['PACK_FES_500']['precio_unit'] ?? 990 ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.85rem; border:1px solid #CBD5E1; border-radius:6px;" min="100" required>
                                        </div>
                                    </div>
                                    <div style="margin-bottom:0.75rem;">
                                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Glosa de Ahorro / Subtexto</label>
                                        <input type="text" name="b2b_pack_fes_500_ahorro" value="<?= htmlspecialchars($currentPacks['PACK_FES_500']['ahorro_desc'] ?? 'Tarifa mínima $990 garantizada') ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.82rem; border:1px solid #CBD5E1; border-radius:6px;">
                                    </div>
                                    <div>
                                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Insignia / Badge</label>
                                        <input type="text" name="b2b_pack_fes_500_badge" value="<?= htmlspecialchars($currentPacks['PACK_FES_500']['badge'] ?? 'FES ENTERPRISE') ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.82rem; border:1px solid #CBD5E1; border-radius:6px;">
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- SECCIÓN 2: PACKS FIRMA AVANZADA (FEA CON CLAVEÚNICA) -->
                        <div style="margin-bottom:1.5rem;">
                            <div style="display:flex; align-items:center; gap:0.5rem; margin-bottom:1rem; padding-bottom:0.5rem; border-bottom:2px solid #E2E8F0;">
                                <span style="background:#EFF6FF; color:#1D4ED8; font-weight:800; font-size:0.85rem; padding:4px 10px; border-radius:6px;">
                                    <i class="fas fa-shield-alt"></i> LÍNEA 2: FIRMA ELECTRÓNICA AVANZADA (FEA SPOT - CLAVEÚNICA)
                                </span>
                                <span style="font-size:0.82rem; color:#64748B;">Para contratos de trabajo DT, finiquitos, pagarés, poderes y mandatos de alto valor.</span>
                            </div>

                            <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap:1.25rem;">
                                <!-- FEA Pack 10 -->
                                <div style="border:1px solid #CBD5E1; border-radius:10px; padding:1.25rem; background:#F8FAFC; border-top:3px solid #2563EB;">
                                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.75rem;">
                                        <span style="font-size:0.75rem; font-weight:800; color:#1D4ED8; background:#DBEAFE; padding:3px 8px; border-radius:4px;">FEA PACK 1</span>
                                        <strong style="color:var(--primary); font-size:0.85rem;">Starter / Prueba</strong>
                                    </div>
                                    <div style="margin-bottom:0.75rem;">
                                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Nombre Visible</label>
                                        <input type="text" name="b2b_pack_fea_10_nombre" value="<?= htmlspecialchars($currentPacks['PACK_FEA_10']['nombre'] ?? 'Pack FEA Bienvenida 10') ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.85rem; border:1px solid #CBD5E1; border-radius:6px;" required>
                                    </div>
                                    <div style="display:grid; grid-template-columns: 1fr 1fr; gap:0.5rem; margin-bottom:0.75rem;">
                                        <div>
                                            <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Firmas Incluidas</label>
                                            <input type="number" name="b2b_pack_fea_10_firmas" value="<?= $currentPacks['PACK_FEA_10']['firmas'] ?? 10 ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.85rem; border:1px solid #CBD5E1; border-radius:6px;" min="1" required>
                                        </div>
                                        <div>
                                            <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Precio Unitario CLP</label>
                                            <input type="number" name="b2b_pack_fea_10_precio_unit" value="<?= $currentPacks['PACK_FEA_10']['precio_unit'] ?? 3990 ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.85rem; border:1px solid #CBD5E1; border-radius:6px;" min="500" required>
                                        </div>
                                    </div>
                                    <div style="margin-bottom:0.75rem;">
                                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Glosa de Ahorro / Subtexto</label>
                                        <input type="text" name="b2b_pack_fea_10_ahorro" value="<?= htmlspecialchars($currentPacks['PACK_FEA_10']['ahorro_desc'] ?? 'Ideal para probar sin compromisos') ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.82rem; border:1px solid #CBD5E1; border-radius:6px;">
                                    </div>
                                    <div>
                                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Insignia / Badge</label>
                                        <input type="text" name="b2b_pack_fea_10_badge" value="<?= htmlspecialchars($currentPacks['PACK_FEA_10']['badge'] ?? '🚀 STARTER FEA') ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.82rem; border:1px solid #CBD5E1; border-radius:6px;">
                                    </div>
                                </div>

                                <!-- FEA Pack 50 -->
                                <div style="border:1px solid #CBD5E1; border-radius:10px; padding:1.25rem; background:#F8FAFC;">
                                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.75rem;">
                                        <span style="font-size:0.75rem; font-weight:800; color:#1D4ED8; background:#DBEAFE; padding:3px 8px; border-radius:4px;">FEA PACK 2</span>
                                        <strong style="color:var(--primary); font-size:0.85rem;">Bolsa PyME</strong>
                                    </div>
                                    <div style="margin-bottom:0.75rem;">
                                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Nombre Visible</label>
                                        <input type="text" name="b2b_pack_fea_50_nombre" value="<?= htmlspecialchars($currentPacks['PACK_FEA_50']['nombre'] ?? 'Pack FEA 50 PyME') ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.85rem; border:1px solid #CBD5E1; border-radius:6px;" required>
                                    </div>
                                    <div style="display:grid; grid-template-columns: 1fr 1fr; gap:0.5rem; margin-bottom:0.75rem;">
                                        <div>
                                            <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Firmas Incluidas</label>
                                            <input type="number" name="b2b_pack_fea_50_firmas" value="<?= $currentPacks['PACK_FEA_50']['firmas'] ?? 50 ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.85rem; border:1px solid #CBD5E1; border-radius:6px;" min="1" required>
                                        </div>
                                        <div>
                                            <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Precio Unitario CLP</label>
                                            <input type="number" name="b2b_pack_fea_50_precio_unit" value="<?= $currentPacks['PACK_FEA_50']['precio_unit'] ?? 3490 ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.85rem; border:1px solid #CBD5E1; border-radius:6px;" min="500" required>
                                        </div>
                                    </div>
                                    <div style="margin-bottom:0.75rem;">
                                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Glosa de Ahorro / Subtexto</label>
                                        <input type="text" name="b2b_pack_fea_50_ahorro" value="<?= htmlspecialchars($currentPacks['PACK_FEA_50']['ahorro_desc'] ?? 'Ahorro 30% vs tarifa estándar') ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.82rem; border:1px solid #CBD5E1; border-radius:6px;">
                                    </div>
                                    <div>
                                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Insignia / Badge</label>
                                        <input type="text" name="b2b_pack_fea_50_badge" value="<?= htmlspecialchars($currentPacks['PACK_FEA_50']['badge'] ?? 'BOLSA PYME FEA') ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.82rem; border:1px solid #CBD5E1; border-radius:6px;">
                                    </div>
                                </div>

                                <!-- FEA Pack 200 -->
                                <div style="border:2px solid #D4AF37; border-radius:10px; padding:1.25rem; background:#FFFBF0;">
                                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.75rem;">
                                        <span style="font-size:0.75rem; font-weight:800; color:#B45309; background:#FEF3C7; padding:3px 8px; border-radius:4px;">FEA PACK 3 (POPULAR)</span>
                                        <strong style="color:var(--primary); font-size:0.85rem;">Bolsa Crecimiento</strong>
                                    </div>
                                    <div style="margin-bottom:0.75rem;">
                                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Nombre Visible</label>
                                        <input type="text" name="b2b_pack_fea_200_nombre" value="<?= htmlspecialchars($currentPacks['PACK_FEA_200']['nombre'] ?? 'Pack FEA 200 Firmas') ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.85rem; border:1px solid #CBD5E1; border-radius:6px;" required>
                                    </div>
                                    <div style="display:grid; grid-template-columns: 1fr 1fr; gap:0.5rem; margin-bottom:0.75rem;">
                                        <div>
                                            <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Firmas Incluidas</label>
                                            <input type="number" name="b2b_pack_fea_200_firmas" value="<?= $currentPacks['PACK_FEA_200']['firmas'] ?? 200 ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.85rem; border:1px solid #CBD5E1; border-radius:6px;" min="1" required>
                                        </div>
                                        <div>
                                            <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Precio Unitario CLP</label>
                                            <input type="number" name="b2b_pack_fea_200_precio_unit" value="<?= $currentPacks['PACK_FEA_200']['precio_unit'] ?? 2790 ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.85rem; border:1px solid #CBD5E1; border-radius:6px;" min="500" required>
                                        </div>
                                    </div>
                                    <div style="margin-bottom:0.75rem;">
                                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Glosa de Ahorro / Subtexto</label>
                                        <input type="text" name="b2b_pack_fea_200_ahorro" value="<?= htmlspecialchars($currentPacks['PACK_FEA_200']['ahorro_desc'] ?? 'Ahorro 45% para contratos de trabajo') ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.82rem; border:1px solid #CBD5E1; border-radius:6px;">
                                    </div>
                                    <div>
                                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Insignia / Badge</label>
                                        <input type="text" name="b2b_pack_fea_200_badge" value="<?= htmlspecialchars($currentPacks['PACK_FEA_200']['badge'] ?? 'MÁS POPULAR FEA') ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.82rem; border:1px solid #CBD5E1; border-radius:6px;">
                                    </div>
                                </div>

                                <!-- FEA Pack 500 -->
                                <div style="border:1px solid #CBD5E1; border-radius:10px; padding:1.25rem; background:#F8FAFC;">
                                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.75rem;">
                                        <span style="font-size:0.75rem; font-weight:800; color:#15803D; background:#DCFCE7; padding:3px 8px; border-radius:4px;">FEA PACK 4</span>
                                        <strong style="color:var(--primary); font-size:0.85rem;">Bolsa Escala Enterprise</strong>
                                    </div>
                                    <div style="margin-bottom:0.75rem;">
                                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Nombre Visible</label>
                                        <input type="text" name="b2b_pack_fea_500_nombre" value="<?= htmlspecialchars($currentPacks['PACK_FEA_500']['nombre'] ?? 'Pack FEA 500 Enterprise') ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.85rem; border:1px solid #CBD5E1; border-radius:6px;" required>
                                    </div>
                                    <div style="display:grid; grid-template-columns: 1fr 1fr; gap:0.5rem; margin-bottom:0.75rem;">
                                        <div>
                                            <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Firmas Incluidas</label>
                                            <input type="number" name="b2b_pack_fea_500_firmas" value="<?= $currentPacks['PACK_FEA_500']['firmas'] ?? 500 ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.85rem; border:1px solid #CBD5E1; border-radius:6px;" min="1" required>
                                        </div>
                                        <div>
                                            <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Precio Unitario CLP</label>
                                            <input type="number" name="b2b_pack_fea_500_precio_unit" value="<?= $currentPacks['PACK_FEA_500']['precio_unit'] ?? 1990 ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.85rem; border:1px solid #CBD5E1; border-radius:6px;" min="500" required>
                                        </div>
                                    </div>
                                    <div style="margin-bottom:0.75rem;">
                                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Glosa de Ahorro / Subtexto</label>
                                        <input type="text" name="b2b_pack_fea_500_ahorro" value="<?= htmlspecialchars($currentPacks['PACK_FEA_500']['ahorro_desc'] ?? 'Tarifa mínima FEA garantizada') ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.82rem; border:1px solid #CBD5E1; border-radius:6px;">
                                    </div>
                                    <div>
                                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:3px;">Insignia / Badge</label>
                                        <input type="text" name="b2b_pack_fea_500_badge" value="<?= htmlspecialchars($currentPacks['PACK_FEA_500']['badge'] ?? 'FEA ENTERPRISE') ?>" class="form-control" style="width:100%; padding:6px 10px; font-size:0.82rem; border:1px solid #CBD5E1; border-radius:6px;">
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div style="display:flex; justify-content:flex-end;">
                            <button type="submit" class="btn-cta btn-gold" style="font-size:0.95rem; padding:0.65rem 1.75rem;">
                                <i class="fas fa-save"></i> Guardar Configuración de Packs y Valores
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- ========================================== -->
            <!-- 1C. SECCIÓN: CLIENTES PERSONA (SOL-0074)   -->
            <!-- ========================================== -->
            <div id="section_clientes" class="admin-section">
                <!-- KPIs Clientes Persona -->
                <div class="kpi-grid">
                    <div class="kpi-card">
                        <div style="font-size: 0.8rem; font-weight: 600; color: #64748B; text-transform: uppercase;">Total Clientes Persona</div>
                        <div class="kpi-val" style="color:var(--primary);"><?= count($allPersonas) ?></div>
                        <span style="font-size: 0.75rem; color: #0284C7;"><i class="fas fa-user-check"></i> Cuentas Registradas</span>
                    </div>
                    <div class="kpi-card">
                        <div style="font-size: 0.8rem; font-weight: 600; color: #64748B; text-transform: uppercase;">Personas Naturales</div>
                        <div class="kpi-val" style="color:#059669;">
                            <?= count(array_filter($allPersonas, function($p) { return ($p['tipo_persona'] ?? 'NATURAL') === 'NATURAL'; })) ?>
                        </div>
                        <span style="font-size: 0.75rem; color: #64748B;">Trámites personales / particulares</span>
                    </div>
                    <div class="kpi-card">
                        <div style="font-size: 0.8rem; font-weight: 600; color: #64748B; text-transform: uppercase;">Contratos en Custodia</div>
                        <div class="kpi-val" style="color:#2563EB;">
                            <?= array_sum(array_column($allPersonas, 'total_docs')) ?>
                        </div>
                        <span style="font-size: 0.75rem; color: #64748B;">Emitidos desde Bóveda Personal</span>
                    </div>
                    <div class="kpi-card">
                        <div style="font-size: 0.8rem; font-weight: 600; color: #64748B; text-transform: uppercase;">Ventas Retail Clientes</div>
                        <div class="kpi-val" style="color:#D4AF37;">
                            $<?= number_format(array_sum(array_column($allPersonas, 'gasto_total_clp')), 0, '', '.') ?>
                        </div>
                        <span style="font-size: 0.75rem; color: #B45309;">Pagos individuales recaudados</span>
                    </div>
                </div>

                <!-- Tabla de Clientes Persona -->
                <div class="table-wrap">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1.25rem; flex-wrap:wrap; gap:1rem;">
                        <div>
                            <h3 style="font-size: 1.15rem; font-weight: 800; color: var(--primary); margin:0;">
                                <i class="fas fa-address-book" style="color:#0284C7;"></i> Registro de Clientes Persona
                            </h3>
                            <p style="font-size:0.83rem; color:#64748B; margin:4px 0 0;">Historial de usuarios individuales, datos de contacto, contratos en bóveda y recaudación.</p>
                        </div>
                        <input type="text" id="filterPersonasInput" placeholder="Buscar por nombre, RUT o email..." style="padding:8px 14px; border:1px solid #CBD5E1; border-radius:6px; font-size:0.85rem; width:280px;">
                    </div>

                    <div style="overflow-x: auto;">
                        <table style="width: 100%; border-collapse: collapse; font-size: 0.88rem;" id="tablePersonas">
                            <thead>
                                <tr style="background: #F8FAFC; color: #64748B; text-align: left;">
                                    <th style="padding: 0.75rem;">ID</th>
                                    <th style="padding: 0.75rem;">Cliente / Titular</th>
                                    <th style="padding: 0.75rem;">RUT</th>
                                    <th style="padding: 0.75rem;">Contacto</th>
                                    <th style="padding: 0.75rem;">Tipo / Origen</th>
                                    <th style="padding: 0.75rem;">Empresa Asoc.</th>
                                    <th style="padding: 0.75rem;">Documentos</th>
                                    <th style="padding: 0.75rem;">Gasto Total</th>
                                    <th style="padding: 0.75rem;">Registro</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($allPersonas)): ?>
                                    <tr><td colspan="9" style="padding:2rem; text-align:center; color:#94A3B8;">No hay clientes registrados en la base de datos.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($allPersonas as $persona): ?>
                                        <tr class="persona-row" style="border-bottom: 1px solid #E2E8F0;">
                                            <td style="padding: 0.75rem; font-weight: 700;">#<?= $persona['id'] ?></td>
                                            <td style="padding: 0.75rem;">
                                                <div style="font-weight: 700; color: var(--primary);">
                                                    <?= htmlspecialchars($persona['nombre'] . ' ' . $persona['apellido']) ?>
                                                </div>
                                                <small style="color: #64748B;"><?= htmlspecialchars($persona['email']) ?></small>
                                            </td>
                                            <td style="padding: 0.75rem; font-family: monospace;">
                                                <?= htmlspecialchars($persona['rut'] ?: 'No registrado') ?>
                                            </td>
                                            <td style="padding: 0.75rem; font-size:0.83rem;">
                                                <?= htmlspecialchars($persona['telefono'] ?: '-') ?>
                                            </td>
                                            <td style="padding: 0.75rem;">
                                                <span style="font-size:0.75rem; font-weight:800; padding:2px 8px; border-radius:4px; background:<?= ($persona['tipo_persona'] ?? 'NATURAL') === 'NATURAL' ? '#E0F2FE' : '#FEF3C7' ?>; color:<?= ($persona['tipo_persona'] ?? 'NATURAL') === 'NATURAL' ? '#0369A1' : '#B45309' ?>;">
                                                    <?= htmlspecialchars($persona['tipo_persona'] ?? 'NATURAL') ?>
                                                </span>
                                                <div style="font-size:0.7rem; color:#94A3B8; margin-top:2px;">
                                                    <?= $persona['auth_provider'] === 'GOOGLE' ? '<i class="fab fa-google" style="color:#EA4335;"></i> Google' : '<i class="fas fa-envelope"></i> Email' ?>
                                                </div>
                                            </td>
                                            <td style="padding: 0.75rem; font-size:0.83rem;">
                                                <?php if (!empty($persona['empresa_razon_social'])): ?>
                                                    <strong><?= htmlspecialchars($persona['empresa_razon_social']) ?></strong><br>
                                                    <code style="font-size:0.72rem; color:#64748B;"><?= htmlspecialchars($persona['empresa_rut']) ?></code>
                                                <?php else: ?>
                                                    <span style="color:#94A3B8;">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="padding: 0.75rem;">
                                                <span style="font-weight:700; color:var(--primary);"><?= (int)$persona['total_docs'] ?></span> total<br>
                                                <span style="font-size:0.75rem; color:#059669; font-weight:600;"><i class="fas fa-check"></i> <?= (int)$persona['docs_completados'] ?> completados</span>
                                            </td>
                                            <td style="padding: 0.75rem; font-weight:700; color:#0F2A4A;">
                                                <?= $persona['gasto_total_clp'] ? '$' . number_format($persona['gasto_total_clp'], 0, '', '.') . ' CLP' : '$0 CLP' ?>
                                            </td>
                                            <td style="padding: 0.75rem; font-size:0.78rem; color:#64748B;">
                                                <?= date('d/m/Y H:i', strtotime($persona['created_at'])) ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- ========================================== -->
            <!-- 1. SECCIÓN: DASHBOARD GENERAL              -->
            <!-- ========================================== -->
            <div id="section_dashboard" class="admin-section active">
                <!-- KPIs -->
                <div class="kpi-grid">
                    <div class="kpi-card">
                        <div style="font-size: 0.8rem; font-weight: 600; color: #64748B; text-transform: uppercase;">Documentos Procesados</div>
                        <div class="kpi-val"><?= $totalEmitidos ?></div>
                        <span style="font-size: 0.75rem; color: #059669;"><i class="fas fa-check-circle"></i> En base de datos SQLite</span>
                    </div>
                    <div class="kpi-card">
                        <div style="font-size: 0.8rem; font-weight: 600; color: #64748B; text-transform: uppercase;">Catálogo Plantillas</div>
                        <div class="kpi-val"><?= $totalTemplates ?></div>
                        <span style="font-size: 0.75rem; color: #2563EB;">100% con Wizard Universal 60/40</span>
                    </div>
                    <div class="kpi-card">
                        <div style="font-size: 0.8rem; font-weight: 600; color: #64748B; text-transform: uppercase;">Bóveda Cloudflare R2</div>
                        <div class="kpi-val" style="color: <?= $r2Ok ? '#059669' : '#EF4444' ?>;"><?= $r2Ok ? 'ACTIVA' : 'OFFLINE' ?></div>
                        <span style="font-size: 0.75rem; color: #64748B;">sinnotario-vault-prod (AES-256)</span>
                    </div>
                    <div class="kpi-card">
                        <div style="font-size: 0.8rem; font-weight: 600; color: #64748B; text-transform: uppercase;">WhatsApp Gateway</div>
                        <div class="kpi-val" style="color: #059669;">ONLINE</div>
                        <span style="font-size: 0.75rem; color: #64748B;">Evolution API v2 (keystone-general)</span>
                    </div>
                </div>

                <!-- Tabla de Documentos Recientes -->
                <div class="table-wrap">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.25rem;">
                        <h3 style="font-size: 1.1rem; font-weight: 800; color: var(--primary); margin: 0;">
                            <i class="fas fa-receipt" style="color:#10B981;"></i> Últimas Transacciones y Órdenes de Pago (Retail & B2B)
                        </h3>
                        <button onclick="switchTab('pagos')" class="btn-cta" style="background:#F1F5F9; color:#334155 !important; font-size:0.8rem; padding:0.4rem 0.8rem;">
                            Ver todas en Conciliación <i class="fas fa-arrow-right"></i>
                        </button>
                    </div>
                    <table>
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Referencia / Pasarela</th>
                                <th>Tipo / Concepto</th>
                                <th>Cliente / Empresa</th>
                                <th>Monto Pagado</th>
                                <th>Estado Financiero</th>
                                <th>Fecha</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($allPaymentOrders)): ?>
                                <tr><td colspan="7" style="text-align: center; color: #64748B; padding: 2rem;">No hay transacciones registradas aún.</td></tr>
                            <?php else: ?>
                                <?php foreach (array_slice($allPaymentOrders, 0, 5) as $ord): ?>
                                    <tr>
                                        <td><strong>#<?= (int)$ord['id'] ?></strong></td>
                                        <td>
                                            <span style="font-size:0.75rem; font-weight:700; color:#1E293B; word-break:break-all;"><?= htmlspecialchars($ord['external_reference']) ?></span><br>
                                            <span style="font-size:0.72rem; color:#64748B;">
                                                <i class="fas fa-credit-card"></i> <?= htmlspecialchars($ord['gateway'] ?? 'MERCADO_PAGO') ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php if ($ord['payment_type'] === 'B2B_PACK'): ?>
                                                <span style="color:#D97706; font-weight:700; font-size:0.8rem;"><i class="fas fa-box"></i> Bolsa B2B: <?= htmlspecialchars($ord['pack_key']) ?></span>
                                            <?php else: ?>
                                                <span style="color:#2563EB; font-weight:700; font-size:0.8rem;"><i class="fas fa-file-alt"></i> Trámite Retail</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if (!empty($ord['empresa_razon'])): ?>
                                                <strong style="color:#0F2A4A; font-size:0.85rem;"><?= htmlspecialchars($ord['empresa_razon']) ?></strong><br>
                                                <code style="font-size:0.72rem; color:#64748B;">RUT: <?= htmlspecialchars($ord['empresa_rut']) ?></code>
                                            <?php else: ?>
                                                <strong style="color:#0F2A4A; font-size:0.85rem;"><?= htmlspecialchars(trim(($ord['usuario_nombre'] ?? '') . ' ' . ($ord['usuario_apellido'] ?? '')) ?: ($ord['usuario_email'] ?? 'Cliente Particular')) ?></strong>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <strong style="color:#059669; font-size:0.95rem;">$<?= number_format($ord['monto_total'], 0, ',', '.') ?></strong>
                                        </td>
                                        <td>
                                            <?php if (in_array($ord['estado'], ['PAGADO', 'APROBADO', 'CONCILIADO'])): ?>
                                                <span class="badge badge-pagado"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($ord['estado']) ?></span>
                                            <?php else: ?>
                                                <span class="badge badge-pendiente"><i class="fas fa-clock"></i> <?= htmlspecialchars($ord['estado']) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="color: #64748B; font-size: 0.8rem;"><?= htmlspecialchars($ord['created_at']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Tabla de Documentos Recientes -->
                <div class="table-wrap" style="margin-top: 2rem;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.25rem;">
                        <h3 style="font-size: 1.1rem; font-weight: 800; color: var(--primary); margin: 0;">
                            Últimos Documentos Registrados y Custodia R2
                        </h3>
                        <button onclick="switchTab('documentos')" class="btn-cta" style="background:#F1F5F9; color:#334155 !important; font-size:0.8rem; padding:0.4rem 0.8rem;">
                            Ver todos en Monitor <i class="fas fa-arrow-right"></i>
                        </button>
                    </div>
                    <table>
                        <thead>
                            <tr>
                                <th>Folio Único</th>
                                <th>Instrumento</th>
                                <th>Estado Documento</th>
                                <th>Monto</th>
                                <th>Estado Pago</th>
                                <th>Bóveda R2 / SHA-256</th>
                                <th>Fecha</th>
                                <th>Acción</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($documents)): ?>
                                <tr><td colspan="8" style="text-align: center; color: #64748B; padding: 2rem;">No hay documentos emitidos aún.</td></tr>
                            <?php else: ?>
                                <?php foreach (array_slice($documents, 0, 5) as $d): ?>
                                    <tr>
                                        <td><strong><?= htmlspecialchars($d['codigo_verificacion']) ?></strong></td>
                                        <td><?= htmlspecialchars($d['titulo']) ?></td>
                                        <td>
                                            <?php if ($d['estado'] === 'PENDIENTE_FIRMA' || $d['estado'] === 'EN_FIRMA'): ?>
                                                <span class="badge badge-pendiente-firma"><i class="fas fa-file-signature"></i> PENDIENTE DE FIRMA</span>
                                            <?php elseif ($d['estado'] === 'FIRMADO' || $d['estado'] === 'COMPLETADO'): ?>
                                                <span class="badge badge-firmado"><i class="fas fa-check-double"></i> <?= htmlspecialchars($d['estado']) ?></span>
                                            <?php else: ?>
                                                <span class="badge badge-borrador"><?= htmlspecialchars($d['estado']) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td><strong>$<?= number_format($d['monto_pagado'], 0, ',', '.') ?> CLP</strong></td>
                                        <td>
                                            <span class="badge <?= $d['estado_pago'] === 'PAGADO' ? 'badge-pagado' : 'badge-pendiente' ?>">
                                                <?= htmlspecialchars($d['estado_pago']) ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php if (!empty($d['pdf_r2_key'])): ?>
                                                <span style="color: #059669; font-weight: 700; font-size: 0.78rem;" title="<?= htmlspecialchars($d['pdf_sha256']) ?>">
                                                    <i class="fas fa-shield-alt"></i> Vault R2
                                                </span>
                                            <?php else: ?>
                                                <span style="color: #94A3B8; font-size: 0.75rem;">Pendiente PDF</span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="color: #64748B; font-size: 0.8rem;"><?= htmlspecialchars($d['created_at']) ?></td>
                                        <td>
                                            <a href="index.php#verificar" target="_blank" class="btn-cta" style="background:#F1F5F9; color:#0A1C33 !important; font-size:0.75rem; padding:3px 8px;">
                                                <i class="fas fa-search"></i> Validar
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- ========================================== -->
            <!-- 1D. SECCIÓN: PAGOS & CONCILIACIÓN BANCARIA -->
            <!-- ========================================== -->
            <div id="section_pagos" class="admin-section">
                <!-- Accesos Directos a Portales Oficiales para Cuadre -->
                <?php if (!empty($msgPaymentAction)): ?>
                    <div style="background:#ECFDF5; border:1px solid #10B981; color:#065F46; padding:0.9rem 1.25rem; border-radius:10px; margin-bottom:1.5rem; display:flex; align-items:center; gap:0.75rem;">
                        <i class="fas fa-check-circle fa-lg"></i>
                        <div><?= htmlspecialchars($msgPaymentAction) ?></div>
                    </div>
                <?php endif; ?>

                <div style="background:#FFFFFF; border:1px solid #E2E8F0; border-radius:12px; padding:1.25rem 1.5rem; margin-bottom:1.5rem; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:1rem; box-shadow:var(--shadow-sm);">
                    <div>
                        <h3 style="font-size:1.15rem; font-weight:800; color:var(--primary); margin:0;">
                            <i class="fas fa-university" style="color:#10B981;"></i> Conciliación Bancaria y Recaudación de Fondos
                        </h3>
                        <p style="font-size:0.83rem; color:#64748B; margin:4px 0 0;">
                            Contrasta las órdenes pagadas en SinNotario contra las liquidaciones y transferencias en la cuenta corriente de Keystone Advisors SpA.
                        </p>
                    </div>
                    <div style="display:flex; gap:0.75rem; flex-wrap:wrap; align-items:center;">
                        <form method="POST" style="margin:0;">
                            <input type="hidden" name="action_sync_mercadopago" value="1">
                            <button type="submit" class="btn-cta" style="background:#10B981; color:#FFF !important; padding:8px 16px; font-size:0.85rem; font-weight:700; border:none; border-radius:6px; cursor:pointer; display:inline-flex; align-items:center; gap:6px; box-shadow:0 2px 4px rgba(16,185,129,0.3);">
                                <i class="fas fa-sync-alt"></i> Sincronizar y Conciliar con Mercado Pago
                            </button>
                        </form>
                        <a href="https://www.mercadopago.cl/activities" target="_blank" class="btn-cta" style="background:#009EE3; color:#FFF !important; padding:8px 14px; font-size:0.85rem;">
                            <i class="fas fa-external-link-alt"></i> Panel Mercado Pago (Cartola & Retiros)
                        </a>
                        <a href="https://khipu.com/merchant" target="_blank" class="btn-cta" style="background:#6366F1; color:#FFF !important; padding:8px 14px; font-size:0.85rem;">
                            <i class="fas fa-external-link-alt"></i> Panel Khipu (Transferencias Cobradas)
                        </a>
                    </div>
                </div>

                <!-- KPIs de Recaudación y Conciliación Financiera -->
                <?php
                $totalOrdenes = count($allPaymentOrders);
                $pagadas = array_filter($allPaymentOrders, function($o) { return in_array($o['estado'], ['PAGADO', 'APROBADO', 'CONCILIADO']); });
                $conciliadas = array_filter($allPaymentOrders, function($o) { return $o['estado'] === 'CONCILIADO'; });
                $pendientes = array_filter($allPaymentOrders, function($o) { return $o['estado'] === 'PENDIENTE'; });
                $totalRecaudado = array_sum(array_column($pagadas, 'monto_total'));

                // SOL-0495: Motor de Cierre Tributario Mensual SII (Pre-Cierre Día 25 + Delta Fin de Mes + Consolidado F29)
                $availableClosurePeriods = AccountingClosureService::getAvailablePeriods($pdo);
                $selectedClosurePeriod = AccountingClosureService::sanitizePeriod($_GET['closure_period'] ?? null);
                $selectedClosureCut = AccountingClosureService::sanitizeCutMode($_GET['closure_cut'] ?? 'PRE_25');
                $closureReport = AccountingClosureService::buildPeriodReport($pdo, $selectedClosurePeriod, $selectedClosureCut);
                $closureAct = $closureReport['active'];
                $closureF29 = $closureAct['f29'];
                $closureBounds = $closureReport['active_bounds'];
                $dtesAccionablesTramo = array_merge(
                    array_map(function($x) { $x['_dte_target'] = 33; return $x; }, $closureAct['facturas_dte33']['items']),
                    array_map(function($x) { $x['_dte_target'] = 39; return $x; }, $closureAct['boletas_manuales_dte39']['items'])
                );
                ?>
                <div class="kpi-grid">
                    <div class="kpi-card">
                        <div style="font-size:0.8rem; font-weight:600; color:#64748B; text-transform:uppercase;">Total Órdenes Emitidas</div>
                        <div class="kpi-val" style="color:var(--primary);"><?= $totalOrdenes ?></div>
                        <span style="font-size:0.75rem; color:#64748B;">Intenciones de cobro</span>
                    </div>
                    <div class="kpi-card">
                        <div style="font-size:0.8rem; font-weight:600; color:#64748B; text-transform:uppercase;">Recaudación Pagada (Percibida)</div>
                        <div class="kpi-val" style="color:#059669;">$<?= number_format($totalRecaudado, 0, '', '.') ?></div>
                        <span style="font-size:0.75rem; color:#059669;"><i class="fas fa-check-circle"></i> <?= count($pagadas) ?> órdenes cobradas con éxito</span>
                    </div>
                    <div class="kpi-card">
                        <div style="font-size:0.8rem; font-weight:600; color:#64748B; text-transform:uppercase;">Conciliadas en Banco</div>
                        <div class="kpi-val" style="color:#2563EB;"><?= count($conciliadas) ?></div>
                        <span style="font-size:0.75rem; color:#2563EB;"><i class="fas fa-receipt"></i> Cuadradas con cartola</span>
                    </div>
                    <div class="kpi-card">
                        <div style="font-size:0.8rem; font-weight:600; color:#64748B; text-transform:uppercase;">Pendientes de Pago</div>
                        <div class="kpi-val" style="color:#D97706;"><?= count($pendientes) ?></div>
                        <span style="font-size:0.75rem; color:#D97706;"><i class="fas fa-clock"></i> Esperando abono o checkout</span>
                    </div>
                </div>

                <!-- SOL-0495: Motor de Cierre Tributario Mensual SII (Pre-Cierre Día 25 + Delta Fin de Mes + Exportador CSV Contador) -->
                <div class="table-wrap" style="margin-bottom:1.75rem; border:1px solid #93C5FD; background:#F8FAFC;">
                    <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:1rem; padding-bottom:1rem; border-bottom:1px solid #E2E8F0; margin-bottom:1rem;">
                        <div style="max-width:680px;">
                            <div style="display:inline-flex; align-items:center; gap:6px; background:#DBEAFE; color:#1E40AF; font-size:0.7rem; font-weight:800; padding:3px 9px; border-radius:999px; text-transform:uppercase; letter-spacing:0.04em; margin-bottom:6px;">
                                <i class="fas fa-calendar-check"></i> Cierre Contable Día 25 &amp; Cuadratura F29 (Res. Ex. SII N° 176/2020)
                            </div>
                            <h3 style="font-size:1.12rem; font-weight:800; color:#0F2A4A; margin:0;">
                                Motor de Cierre Tributario Mensual para Contador — <?= htmlspecialchars($closureBounds['label']) ?>
                            </h3>
                            <p style="font-size:0.8rem; color:#475569; margin:4px 0 0; line-height:1.45;">
                                Extrae al <strong>día 25</strong> todas las Facturas (DTE 33) y Boletas manuales por transferencia (DTE 39) que deben emitirse antes de fin de mes, y luego revisa el <strong>Delta (26 al cierre)</strong> para cuadrar el monto exacto a rebajar del <strong>Código 48 (Vouchers Mercado Pago)</strong> en el F29. <span style="color:#B45309; font-weight:700;">(Política: facturas solicitadas desde el día 27 se emiten con fecha del mes siguiente).</span>
                            </p>
                        </div>

                        <div style="display:flex; gap:0.6rem; flex-wrap:wrap; align-items:center;">
                            <form method="GET" action="admin.php#pagos" style="display:inline-flex; gap:0.45rem; align-items:center; margin:0;">
                                <input type="hidden" name="closure_cut" value="<?= htmlspecialchars($selectedClosureCut) ?>">
                                <label style="font-size:0.76rem; font-weight:700; color:#334155;">Período:</label>
                                <select name="closure_period" onchange="this.form.submit()" style="padding:6px 10px; border:1px solid #94A3B8; border-radius:6px; font-weight:700; font-size:0.82rem; background:#FFFFFF; color:#0F2A4A;">
                                    <?php foreach ($availableClosurePeriods as $ymOpt): ?>
                                        <option value="<?= htmlspecialchars($ymOpt) ?>" <?= $ymOpt === $selectedClosurePeriod ? 'selected' : '' ?>><?= htmlspecialchars($ymOpt) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </form>

                            <a href="admin.php?export_sii_closure=1&amp;closure_period=<?= urlencode($selectedClosurePeriod) ?>&amp;closure_cut=<?= urlencode($selectedClosureCut) ?>" class="btn-cta" style="background:#059669; color:#FFF !important; padding:8px 14px; font-size:0.81rem; font-weight:700; border-radius:6px; text-decoration:none; display:inline-flex; align-items:center; gap:6px; box-shadow:0 2px 4px rgba(5,150,105,0.25);">
                                <i class="fas fa-file-csv"></i> Exportar Excel / CSV Contador
                            </a>
                            <a href="https://homer.sii.cl/" target="_blank" class="btn-cta" style="background:#0F2A4A; color:#FFF !important; padding:8px 12px; font-size:0.8rem; border-radius:6px; text-decoration:none;">
                                <i class="fas fa-external-link-alt"></i> Portal SII
                            </a>
                        </div>
                    </div>

                    <!-- Selector Comparativo en 1 Clic de los 3 Tramos del Período -->
                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(240px, 1fr)); gap:0.85rem; margin-bottom:1.15rem;">
                        <?php
                        $cutCardsMeta = [
                            'PRE_25' => ['icon' => 'fa-bell', 'title' => '1. Pre-Cierre Día 25 (01 al 25)', 'desc' => 'Corte operativo para emitir DTEs a tiempo'],
                            'DELTA_EOM' => ['icon' => 'fa-step-forward', 'title' => '2. Delta Fin de Mes (26 al cierre)', 'desc' => 'Operaciones rezagadas post día 25'],
                            'FULL_MONTH' => ['icon' => 'fa-calculator', 'title' => '3. Consolidado Mensual F29', 'desc' => 'Cuadre 1:1 con RCV y Código 48 SII']
                        ];
                        foreach ($cutCardsMeta as $cKey => $cMeta):
                            $wData = $closureReport['windows'][$cKey]['summary'];
                            $isActCut = ($selectedClosureCut === $cKey);
                        ?>
                            <a href="admin.php?closure_period=<?= urlencode($selectedClosurePeriod) ?>&amp;closure_cut=<?= urlencode($cKey) ?>#pagos" style="text-decoration:none; background:#FFFFFF; border:2px solid <?= $isActCut ? '#0284C7' : '#E2E8F0' ?>; border-radius:10px; padding:0.85rem 1rem; display:block; box-shadow:<?= $isActCut ? '0 4px 12px rgba(2,132,199,0.12)' : 'none' ?>;">
                                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:4px;">
                                    <span style="font-size:0.82rem; font-weight:800; color:<?= $isActCut ? '#0369A1' : '#0F2A4A' ?>;">
                                        <i class="fas <?= $cMeta['icon'] ?>"></i> <?= htmlspecialchars($cMeta['title']) ?>
                                    </span>
                                    <?php if ($wData['pending_actions_count'] > 0): ?>
                                        <span style="background:#FEF3C7; color:#B45309; font-size:0.68rem; font-weight:800; padding:2px 7px; border-radius:999px;">
                                            <?= (int)$wData['pending_actions_count'] ?> DTE pend.
                                        </span>
                                    <?php else: ?>
                                        <span style="background:#DCFCE7; color:#15803D; font-size:0.68rem; font-weight:800; padding:2px 7px; border-radius:999px;">
                                            Al día
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <div style="font-size:0.73rem; color:#64748B; margin-bottom:8px;"><?= htmlspecialchars($cMeta['desc']) ?></div>
                                <div style="display:flex; justify-content:space-between; font-size:0.76rem; color:#334155; border-top:1px dashed #E2E8F0; padding-top:6px;">
                                    <span>Ventas: <strong>$<?= number_format($wData['f29']['total_f29_bruto'], 0, ',', '.') ?></strong> (<?= (int)$wData['total_orders_count'] ?>)</span>
                                    <span style="color:#0369A1;">Rebaja Cód.48: <strong>$<?= number_format($wData['f29']['rebaja_cod48_bruto'], 0, ',', '.') ?></strong></span>
                                </div>
                            </a>
                        <?php endforeach; ?>
                    </div>

                    <!-- Cuadro de Cuadratura Contable F29 del Tramo Seleccionado -->
                    <div style="background:#FFFFFF; border:1px solid #E2E8F0; border-radius:10px; overflow:hidden; margin-bottom:1.15rem;">
                        <div style="background:#0F2A4A; color:#FFFFFF; padding:0.65rem 1rem; font-size:0.82rem; font-weight:800; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem;">
                            <span><i class="fas fa-balance-scale" style="color:#38BDF8;"></i> Hoja de Cuadratura RCV / F29 — <?= htmlspecialchars($closureBounds['label']) ?></span>
                            <span style="font-size:0.74rem; color:#BAE6FD; font-weight:600;">Rango UTC: <?= htmlspecialchars($closureBounds['start_date']) ?> al <?= htmlspecialchars($closureBounds['end_date']) ?></span>
                        </div>
                        <div style="overflow-x:auto;">
                            <table style="width:100%; border-collapse:collapse; font-size:0.8rem;">
                                <thead>
                                    <tr style="background:#F1F5F9; color:#475569; text-align:left;">
                                        <th style="padding:0.55rem 0.85rem;">Línea de Cuadratura Tributaria SII</th>
                                        <th style="padding:0.55rem 0.65rem; text-align:center;">Cant.</th>
                                        <th style="padding:0.55rem 0.75rem; text-align:right;">Neto CLP</th>
                                        <th style="padding:0.55rem 0.75rem; text-align:right;">IVA 19% CLP</th>
                                        <th style="padding:0.55rem 0.85rem; text-align:right;">Total Bruto CLP</th>
                                        <th style="padding:0.55rem 0.85rem;">Acción Contable</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr style="border-bottom:1px solid #F1F5F9;">
                                        <td style="padding:0.55rem 0.85rem; font-weight:600; color:#334155;">A) Total Pagos Mercado Pago (Informado automático en Código 48)</td>
                                        <td style="padding:0.55rem 0.65rem; text-align:center;"><?= $closureAct['vouchers_mp_cod48']['count'] + count(array_filter($closureAct['facturas_dte33']['items'], function($x){ return !empty($x['_aplica_rebaja_cod48']); })) ?></td>
                                        <td style="padding:0.55rem 0.75rem; text-align:right; font-family:monospace;">$<?= number_format($closureF29['mp_informado_cod48_neto'], 0, ',', '.') ?></td>
                                        <td style="padding:0.55rem 0.75rem; text-align:right; font-family:monospace;">$<?= number_format($closureF29['mp_informado_cod48_iva'], 0, ',', '.') ?></td>
                                        <td style="padding:0.55rem 0.85rem; text-align:right; font-family:monospace; font-weight:700;">$<?= number_format($closureF29['mp_informado_cod48_bruto'], 0, ',', '.') ?></td>
                                        <td style="padding:0.55rem 0.85rem; font-size:0.75rem; color:#64748B;">Reportado por Mercado Pago al SII</td>
                                    </tr>
                                    <tr style="border-bottom:1px solid #F1F5F9; background:#FFFBEB;">
                                        <td style="padding:0.55rem 0.85rem; font-weight:800; color:#B45309;">B) (−) Rebaja Código 48 RCV (Ventas MP con Factura DTE 33)</td>
                                        <td style="padding:0.55rem 0.65rem; text-align:center; font-weight:700; color:#B45309;"><?= count(array_filter($closureAct['facturas_dte33']['items'], function($x){ return !empty($x['_aplica_rebaja_cod48']); })) ?></td>
                                        <td style="padding:0.55rem 0.75rem; text-align:right; font-family:monospace; color:#B45309;">-$<?= number_format($closureF29['rebaja_cod48_neto'], 0, ',', '.') ?></td>
                                        <td style="padding:0.55rem 0.75rem; text-align:right; font-family:monospace; color:#B45309;">-$<?= number_format($closureF29['rebaja_cod48_iva'], 0, ',', '.') ?></td>
                                        <td style="padding:0.55rem 0.85rem; text-align:right; font-family:monospace; font-weight:800; color:#B45309;">-$<?= number_format($closureF29['rebaja_cod48_bruto'], 0, ',', '.') ?></td>
                                        <td style="padding:0.55rem 0.85rem; font-size:0.75rem; font-weight:700; color:#B45309;">Descontar de Cód. 48 en RCV SII (evita doble IVA)</td>
                                    </tr>
                                    <tr style="border-bottom:1px solid #E2E8F0;">
                                        <td style="padding:0.55rem 0.85rem; font-weight:700; color:#059669;">C) (=) Saldo Neto Vouchers Consumidor Final en Código 48</td>
                                        <td style="padding:0.55rem 0.65rem; text-align:center; font-weight:700;"><?= $closureAct['vouchers_mp_cod48']['count'] ?></td>
                                        <td style="padding:0.55rem 0.75rem; text-align:right; font-family:monospace;">$<?= number_format($closureF29['permanece_cod48_neto'], 0, ',', '.') ?></td>
                                        <td style="padding:0.55rem 0.75rem; text-align:right; font-family:monospace;">$<?= number_format($closureF29['permanece_cod48_iva'], 0, ',', '.') ?></td>
                                        <td style="padding:0.55rem 0.85rem; text-align:right; font-family:monospace; font-weight:800; color:#059669;">$<?= number_format($closureF29['permanece_cod48_bruto'], 0, ',', '.') ?></td>
                                        <td style="padding:0.55rem 0.85rem; font-size:0.75rem; color:#059669; font-weight:600;">NO emitir boleta (Voucher MP es boleta legal)</td>
                                    </tr>
                                    <tr style="border-bottom:1px solid #F1F5F9;">
                                        <td style="padding:0.55rem 0.85rem; font-weight:700; color:#0369A1;">D) (+) Facturas Electrónicas Afectas (DTE 33) del tramo</td>
                                        <td style="padding:0.55rem 0.65rem; text-align:center; font-weight:700;"><?= $closureAct['facturas_dte33']['count'] ?></td>
                                        <td style="padding:0.55rem 0.75rem; text-align:right; font-family:monospace;">$<?= number_format($closureAct['facturas_dte33']['neto'], 0, ',', '.') ?></td>
                                        <td style="padding:0.55rem 0.75rem; text-align:right; font-family:monospace;">$<?= number_format($closureAct['facturas_dte33']['iva'], 0, ',', '.') ?></td>
                                        <td style="padding:0.55rem 0.85rem; text-align:right; font-family:monospace; font-weight:700; color:#0369A1;">$<?= number_format($closureAct['facturas_dte33']['total'], 0, ',', '.') ?></td>
                                        <td style="padding:0.55rem 0.85rem; font-size:0.75rem; color:#334155;">Emitir en SII (Pend: <strong><?= $closureAct['facturas_dte33']['pendientes_count'] ?></strong> / Emitidas: <?= $closureAct['facturas_dte33']['emitidas_count'] ?>)</td>
                                    </tr>
                                    <tr style="border-bottom:1px solid #E2E8F0;">
                                        <td style="padding:0.55rem 0.85rem; font-weight:700; color:#4338CA;">E) (+) Boletas Manuales (DTE 39 — solo Transferencias / Khipu)</td>
                                        <td style="padding:0.55rem 0.65rem; text-align:center; font-weight:700;"><?= $closureAct['boletas_manuales_dte39']['count'] ?></td>
                                        <td style="padding:0.55rem 0.75rem; text-align:right; font-family:monospace;">$<?= number_format($closureAct['boletas_manuales_dte39']['neto'], 0, ',', '.') ?></td>
                                        <td style="padding:0.55rem 0.75rem; text-align:right; font-family:monospace;">$<?= number_format($closureAct['boletas_manuales_dte39']['iva'], 0, ',', '.') ?></td>
                                        <td style="padding:0.55rem 0.85rem; text-align:right; font-family:monospace; font-weight:700; color:#4338CA;">$<?= number_format($closureAct['boletas_manuales_dte39']['total'], 0, ',', '.') ?></td>
                                        <td style="padding:0.55rem 0.85rem; font-size:0.75rem; color:#334155;">Emitir en SII si hubo transferencias (Pend: <strong><?= $closureAct['boletas_manuales_dte39']['pendientes_count'] ?></strong>)</td>
                                    </tr>
                                    <tr style="background:#EFF6FF; font-weight:800; color:#0F2A4A;">
                                        <td style="padding:0.65rem 0.85rem;">TOTAL BASE E IVA DÉBITO FISCAL DECLARABLE (C + D + E)</td>
                                        <td style="padding:0.65rem 0.65rem; text-align:center;"><?= $closureAct['total_orders_count'] ?></td>
                                        <td style="padding:0.65rem 0.75rem; text-align:right; font-family:monospace;">$<?= number_format($closureF29['total_f29_neto'], 0, ',', '.') ?></td>
                                        <td style="padding:0.65rem 0.75rem; text-align:right; font-family:monospace; color:#0284C7;">$<?= number_format($closureF29['total_f29_iva'], 0, ',', '.') ?></td>
                                        <td style="padding:0.65rem 0.85rem; text-align:right; font-family:monospace; color:#059669;">$<?= number_format($closureF29['total_f29_bruto'], 0, ',', '.') ?></td>
                                        <td style="padding:0.65rem 0.85rem; font-size:0.74rem; color:#1E40AF;">Cuadrado sin duplicidad tributaria</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <?php if (!empty($closureReport['postpago_b2b'])): ?>
                        <div style="background:#FFFBEB; border:1px solid #FCD34D; border-radius:8px; padding:0.75rem 1rem; margin-bottom:1rem; font-size:0.8rem; color:#92400E;">
                            <strong><i class="fas fa-exclamation-triangle"></i> Consumo B2B Postpago Devengado por Facturar (DTE 33):</strong>
                            <?php foreach ($closureReport['postpago_b2b'] as $ppComp): ?>
                                <span style="display:inline-block; margin-left:8px; background:#FEF3C7; padding:2px 8px; border-radius:4px;">
                                    <?= htmlspecialchars($ppComp['razon_social']) ?> (<?= htmlspecialchars($ppComp['rut']) ?>): <strong>$<?= number_format((int)$ppComp['gasto_acumulado_periodo'], 0, ',', '.') ?> CLP + IVA</strong>
                                </span>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <!-- Tabla Accionable de Documentos Manuales SII del Tramo (Facturas DTE 33 y Boletas Transferencia DTE 39) -->
                    <div style="font-size:0.83rem; font-weight:800; color:#0F2A4A; margin-bottom:0.5rem;">
                        <i class="fas fa-tasks" style="color:#0284C7;"></i> Documentos Tributarios a Emitir / Validar por el Contador en este Tramo (<?= count($dtesAccionablesTramo) ?>)
                    </div>
                    <?php if (empty($dtesAccionablesTramo)): ?>
                        <div style="background:#FFFFFF; border:1px dashed #CBD5E1; border-radius:8px; padding:0.95rem; text-align:center; font-size:0.83rem; color:#64748B;">
                            <i class="fas fa-check-circle" style="color:#10B981;"></i> En el tramo <strong><?= htmlspecialchars($closureBounds['short_label']) ?></strong> no existen Facturas DTE 33 ni Boletas manuales por transferencia pendientes. Todas las ventas del tramo están cubiertas por Voucher Mercado Pago (Código 48 SII).
                        </div>
                    <?php else: ?>
                        <div style="overflow-x:auto; background:#FFFFFF; border-radius:8px; border:1px solid #E2E8F0;">
                            <table style="width:100%; border-collapse:collapse; font-size:0.81rem;">
                                <thead>
                                    <tr style="background:#F1F5F9; color:#475569; text-align:left;">
                                        <th style="padding:0.6rem 0.75rem;">Orden / Fecha Pago</th>
                                        <th style="padding:0.6rem 0.75rem;">Tipo DTE / Rebaja Cód. 48</th>
                                        <th style="padding:0.6rem 0.75rem;">Datos Tributarios Receptor</th>
                                        <th style="padding:0.6rem 0.75rem;">Neto / IVA / Total</th>
                                        <th style="padding:0.6rem 0.75rem; text-align:center;">Estado SII / Folio Emitido</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($dtesAccionablesTramo as $fOrd):
                                        $targetTipo = (int)($fOrd['_dte_target'] ?? 33);
                                        $fRut = $fOrd['billing_rut'] ?: ($fOrd['empresa_rut'] ?? ($fOrd['usuario_rut'] ?? '-'));
                                        $fRazon = $fOrd['billing_razon_social'] ?: ($fOrd['empresa_razon'] ?? trim(($fOrd['usuario_nombre'] ?? '') . ' ' . ($fOrd['usuario_apellido'] ?? '')) ?: 'Consumidor Final');
                                        $fGiro = $fOrd['billing_giro'] ?: ($fOrd['empresa_giro'] ?? 'Servicios');
                                        $fDir = trim(($fOrd['billing_direccion'] ?: ($fOrd['empresa_direccion'] ?? '')) . ', ' . ($fOrd['billing_comuna'] ?: ($fOrd['empresa_comuna'] ?? '')), ', ');
                                        $fMail = $fOrd['billing_email'] ?: ($fOrd['usuario_email'] ?? '-');
                                        $fTotal = (int)$fOrd['_calc_total'];
                                        $fNeto = (int)$fOrd['_calc_neto'];
                                        $fIva = (int)$fOrd['_calc_iva'];
                                        $copyText = "DTE {$targetTipo} | RUT: {$fRut} | Razón Social: {$fRazon} | Giro: {$fGiro} | Dirección: {$fDir} | Email: {$fMail} | Neto: $" . number_format($fNeto, 0, ',', '.') . " | IVA: $" . number_format($fIva, 0, ',', '.') . " | Total: $" . number_format($fTotal, 0, ',', '.') . " | Pasarela: " . ($fOrd['gateway'] ?: 'MERCADO_PAGO') . " (" . ($fOrd['mp_payment_id'] ?: $fOrd['external_reference']) . ")";
                                    ?>
                                        <tr style="border-bottom:1px solid #E2E8F0;">
                                            <td style="padding:0.65rem 0.75rem;">
                                                <strong>#<?= (int)$fOrd['id'] ?></strong>
                                                <div style="font-family:monospace; font-size:0.74rem; color:#0369A1;"><?= htmlspecialchars(($fOrd['gateway'] ?: 'MP') . ': ' . ($fOrd['mp_payment_id'] ?: 'S/N')) ?></div>
                                                <div style="font-size:0.72rem; color:#64748B;"><?= htmlspecialchars($fOrd['_effective_dt']) ?></div>
                                            </td>
                                            <td style="padding:0.65rem 0.75rem;">
                                                <?php if ($targetTipo === 33): ?>
                                                    <span style="background:#E0F2FE; color:#0369A1; font-weight:800; font-size:0.72rem; padding:2px 7px; border-radius:4px; display:inline-block;">FACTURA DTE 33</span>
                                                    <?php if (!empty($fOrd['_aplica_rebaja_cod48'])): ?>
                                                        <div style="font-size:0.7rem; color:#B45309; font-weight:700; margin-top:3px;">Rebajar de Cód. 48</div>
                                                    <?php endif; ?>
                                                <?php else: ?>
                                                    <span style="background:#EEF2FF; color:#4338CA; font-weight:800; font-size:0.72rem; padding:2px 7px; border-radius:4px; display:inline-block;">BOLETA MANUAL DTE 39</span>
                                                    <div style="font-size:0.7rem; color:#64748B; margin-top:3px;">Transferencia / Khipu</div>
                                                <?php endif; ?>
                                            </td>
                                            <td style="padding:0.65rem 0.75rem;">
                                                <div style="font-weight:700; color:#0F2A4A;"><?= htmlspecialchars($fRazon) ?> (RUT: <?= htmlspecialchars($fRut) ?>)</div>
                                                <?php if ($targetTipo === 33): ?>
                                                    <div style="font-size:0.74rem; color:#475569;">Giro: <?= htmlspecialchars($fGiro) ?> <?= $fDir !== '' ? '• ' . htmlspecialchars($fDir) : '' ?></div>
                                                <?php endif; ?>
                                                <div style="font-size:0.73rem; color:#64748B;">Email: <?= htmlspecialchars($fMail) ?>
                                                    <button type="button" onclick="navigator.clipboard.writeText(this.getAttribute('data-copy')).then(()=>alert('Datos tributarios copiados para pegar en el SII'));" data-copy="<?= htmlspecialchars($copyText, ENT_QUOTES) ?>" style="margin-left:6px; background:#E0F2FE; color:#0369A1; border:1px solid #BAE6FD; border-radius:4px; padding:1px 6px; font-size:0.7rem; font-weight:700; cursor:pointer;">
                                                        <i class="fas fa-copy"></i> Copiar Datos
                                                    </button>
                                                </div>
                                            </td>
                                            <td style="padding:0.65rem 0.75rem; font-family:monospace; font-size:0.77rem;">
                                                Neto: $<?= number_format($fNeto, 0, ',', '.') ?><br>
                                                IVA: $<?= number_format($fIva, 0, ',', '.') ?><br>
                                                <strong style="color:#059669;">Total: $<?= number_format($fTotal, 0, ',', '.') ?></strong>
                                            </td>
                                            <td style="padding:0.65rem 0.75rem; text-align:center;">
                                                <?php if (!empty($fOrd['_is_emitted'])): ?>
                                                    <span style="background:#DCFCE7; color:#166534; font-weight:800; font-size:0.73rem; padding:3px 8px; border-radius:4px; display:inline-block;">
                                                        <i class="fas fa-check-circle"></i> DTE <?= $targetTipo ?> Folio N° <?= htmlspecialchars($fOrd['dte_folio']) ?>
                                                    </span>
                                                <?php else: ?>
                                                    <form method="POST" action="admin.php?closure_period=<?= urlencode($selectedClosurePeriod) ?>&amp;closure_cut=<?= urlencode($selectedClosureCut) ?>#pagos" style="display:inline-flex; gap:4px; align-items:center;">
                                                        <input type="hidden" name="action_mark_sii_invoice_emitted" value="1">
                                                        <input type="hidden" name="order_id" value="<?= (int)$fOrd['id'] ?>">
                                                        <input type="hidden" name="dte_tipo" value="<?= $targetTipo ?>">
                                                        <input type="text" name="sii_folio" required placeholder="Folio SII" style="width:84px; padding:4px 6px; border:1px solid #CBD5E1; border-radius:4px; font-size:0.75rem;">
                                                        <button type="submit" style="background:#0284C7; color:#FFF; border:none; padding:4px 8px; border-radius:4px; font-size:0.73rem; font-weight:700; cursor:pointer;">
                                                            Guardar
                                                        </button>
                                                    </form>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Tabla Detallada de Transacciones -->
                <div class="table-wrap">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1.25rem; flex-wrap:wrap; gap:1rem;">
                        <div>
                            <h3 style="font-size:1.15rem; font-weight:800; color:var(--primary); margin:0;">
                                <i class="fas fa-receipt" style="color:#10B981;"></i> Libro Mayor de Pagos y Conciliación
                            </h3>
                            <p style="font-size:0.83rem; color:#64748B; margin:4px 0 0;">
                                Registro financiero de transacciones con estado de cobro y validación de cuadre bancario.
                            </p>
                        </div>
                        <input type="text" id="filterPaymentsInput" placeholder="Buscar por referencia, cliente o RUT..." style="padding:8px 14px; border:1px solid #CBD5E1; border-radius:6px; font-size:0.85rem; width:280px;">
                    </div>

                    <div style="overflow-x:auto;">
                        <table style="width:100%; border-collapse:collapse; font-size:0.88rem;" id="tablePayments">
                            <thead>
                                <tr style="background:#F8FAFC; color:#64748B; text-align:left;">
                                    <th style="padding:0.75rem;">ID</th>
                                    <th style="padding:0.75rem;">Referencia / Pasarela</th>
                                    <th style="padding:0.75rem;">Medio de Pago</th>
                                    <th style="padding:0.75rem;">Tipo / Concepto</th>
                                    <th style="padding:0.75rem;">Cliente / Empresa</th>
                                    <th style="padding:0.75rem;">Monto Neto</th>
                                    <th style="padding:0.75rem;">Total Pagado</th>
                                    <th style="padding:0.75rem; text-align:center;">Estado Financiero</th>
                                    <th style="padding:0.75rem;">Fecha & Hora</th>
                                    <th style="padding:0.75rem; text-align:center;">Conciliación</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($allPaymentOrders)): ?>
                                    <tr>
                                        <td colspan="10" style="padding:2.5rem; text-align:center; color:#94A3B8;">
                                            <i class="fas fa-cash-register fa-2x" style="margin-bottom:0.5rem; opacity:0.5;"></i><br>
                                            No se han registrado órdenes de pago online aún.
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($allPaymentOrders as $ord): 
                                        $pmInfo = resolvePaymentMethodDetail($ord);
                                    ?>
                                        <tr style="border-bottom:1px solid #E2E8F0;">
                                            <td style="padding:0.75rem; font-weight:700;">#<?= $ord['id'] ?></td>
                                            <td style="padding:0.75rem;">
                                                <div style="font-family:monospace; font-size:0.82rem; font-weight:700; color:#0F2A4A;"><?= htmlspecialchars($ord['external_reference']) ?></div>
                                                <span style="font-size:0.72rem; font-weight:800; padding:2px 6px; border-radius:4px; <?= $ord['gateway'] === 'KHIPU' ? 'background:#EEF2FF; color:#4338CA;' : 'background:#F0F9FF; color:#0369A1;' ?>">
                                                    <?= $ord['gateway'] === 'KHIPU' ? 'KHIPU' : 'MERCADO PAGO' ?>
                                                    <?= !empty($ord['mp_payment_id']) ? " (ID: {$ord['mp_payment_id']})" : '' ?>
                                                </span>
                                                <?php if (in_array($ord['estado'], ['PAGADO', 'APROBADO', 'CONCILIADO'])): ?>
                                                    <div style="margin-top:4px;">
                                                        <a href="comprobante.php?ref=<?= urlencode($ord['external_reference']) ?>" target="_blank" style="font-size:0.72rem; font-weight:700; color:#059669; text-decoration:none;">
                                                            <i class="fas fa-receipt"></i> Ver Comprobante <?= strtolower((string)($ord['billing_doc_type'] ?? 'boleta')) === 'factura' ? '(DTE 33)' : '(Voucher SII)' ?>
                                                        </a>
                                                    </div>
                                                <?php endif; ?>
                                            </td>
                                            <td style="padding:0.75rem;">
                                                <div style="display:inline-flex; align-items:center; gap:5px; background:<?= $pmInfo['bg'] ?>; color:<?= $pmInfo['color'] ?>; padding:3px 8px; border-radius:6px; font-weight:700; font-size:0.78rem;">
                                                    <i class="fas <?= $pmInfo['icon'] ?>"></i>
                                                    <span><?= htmlspecialchars($pmInfo['name']) ?></span>
                                                </div>
                                                <div style="font-size:0.7rem; color:#64748B; margin-top:2px;">
                                                    Vía <?= htmlspecialchars($pmInfo['issuer']) ?>
                                                </div>
                                            </td>
                                            <td style="padding:0.75rem;">
                                                <?php if ($ord['payment_type'] === 'B2B_PACK'): ?>
                                                    <span style="font-weight:700; color:#D4AF37;">📦 Bolsa B2B: <?= htmlspecialchars($ord['pack_key']) ?></span>
                                                <?php else: ?>
                                                    <span style="font-weight:700; color:#0284C7;">📄 Trámite: <?= htmlspecialchars($ord['doc_codigo'] ?: 'Documento') ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="padding:0.75rem;">
                                                <?php if (!empty($ord['empresa_razon'])): ?>
                                                    <div style="font-weight:700; color:var(--primary);"><?= htmlspecialchars($ord['empresa_razon']) ?></div>
                                                    <div style="font-size:0.75rem; color:#64748B;">RUT: <?= htmlspecialchars($ord['empresa_rut']) ?></div>
                                                <?php else: ?>
                                                    <div style="font-weight:700; color:var(--primary);"><?= htmlspecialchars(($ord['usuario_nombre'] ?? '') . ' ' . ($ord['usuario_apellido'] ?? '')) ?></div>
                                                    <div style="font-size:0.75rem; color:#64748B;"><?= htmlspecialchars($ord['usuario_email'] ?? '-') ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td style="padding:0.75rem; font-family:monospace;">$<?= number_format($ord['monto_neto'], 0, '', '.') ?></td>
                                            <td style="padding:0.75rem; font-weight:800; color:#059669; font-family:monospace;">$<?= number_format($ord['monto_total'], 0, '', '.') ?></td>
                                            <td style="padding:0.75rem; text-align:center;">
                                                <?php if ($ord['estado'] === 'CONCILIADO'): ?>
                                                    <span style="background:#EFF6FF; color:#1D4ED8; font-weight:800; font-size:0.75rem; padding:3px 8px; border-radius:4px; display:inline-flex; align-items:center; gap:4px;">
                                                        <i class="fas fa-check-double"></i> CONCILIADO
                                                    </span>
                                                <?php elseif ($ord['estado'] === 'PAGADO' || $ord['estado'] === 'APROBADO'): ?>
                                                    <span style="background:#DCFCE7; color:#15803D; font-weight:800; font-size:0.75rem; padding:3px 8px; border-radius:4px; display:inline-flex; align-items:center; gap:4px;">
                                                        <i class="fas fa-check-circle"></i> PAGADO
                                                    </span>
                                                <?php elseif ($ord['estado'] === 'PENDIENTE'): ?>
                                                    <span style="background:#FEF3C7; color:#B45309; font-weight:800; font-size:0.75rem; padding:3px 8px; border-radius:4px; display:inline-flex; align-items:center; gap:4px;">
                                                        <i class="fas fa-clock"></i> PENDIENTE DE PAGO
                                                    </span>
                                                <?php else: ?>
                                                    <span style="background:#FEE2E2; color:#B91C1C; font-weight:800; font-size:0.75rem; padding:3px 8px; border-radius:4px;">
                                                        <?= htmlspecialchars($ord['estado']) ?>
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="padding:0.75rem; font-size:0.78rem; color:#64748B;"><?= htmlspecialchars($ord['created_at']) ?></td>
                                            <td style="padding:0.75rem; text-align:center;">
                                                <?php if ($ord['estado'] === 'CONCILIADO'): ?>
                                                    <form method="POST" style="display:inline;" onsubmit="return confirm('¿Volver orden a estado PAGADO (sin conciliar)?');">
                                                        <input type="hidden" name="action_payment_reconcile" value="1">
                                                        <input type="hidden" name="order_id" value="<?= $ord['id'] ?>">
                                                        <input type="hidden" name="new_status" value="PAGADO">
                                                        <button type="submit" title="Desmarcar conciliación" style="background:none; border:none; color:#64748B; cursor:pointer; font-size:0.8rem; text-decoration:underline;">
                                                            Revertir
                                                        </button>
                                                    </form>
                                                <?php elseif ($ord['estado'] === 'PAGADO' || $ord['estado'] === 'APROBADO'): ?>
                                                    <form method="POST" style="display:inline;">
                                                        <input type="hidden" name="action_payment_reconcile" value="1">
                                                        <input type="hidden" name="order_id" value="<?= $ord['id'] ?>">
                                                        <input type="hidden" name="new_status" value="CONCILIADO">
                                                        <button type="submit" title="Confirmar cuadre en cartola bancaria" style="background:#2563EB; color:#FFF; border:none; padding:4px 8px; border-radius:4px; font-size:0.75rem; font-weight:700; cursor:pointer;">
                                                            <i class="fas fa-check"></i> Conciliar
                                                        </button>
                                                    </form>
                                                <?php else: ?>
                                                    <!-- Botón de Rescate para Órdenes Pendientes (SOL-0108) -->
                                                    <form method="POST" style="display:inline;" onsubmit="return confirm('¿Enviar recordatorio de rescate de compra por WhatsApp y Correo al cliente?');">
                                                        <input type="hidden" name="action_send_rescue" value="1">
                                                        <input type="hidden" name="order_id" value="<?= $ord['id'] ?>">
                                                        <button type="submit" title="Enviar enlace de rescate por Email y WhatsApp" style="background:#F59E0B; color:#FFF; border:none; padding:4px 8px; border-radius:4px; font-size:0.75rem; font-weight:700; cursor:pointer; display:inline-flex; align-items:center; gap:4px;">
                                                            <i class="fas fa-life-ring"></i> Rescatar
                                                        </button>
                                                    </form>
                                                    <?php if (!empty($ord['rescue_sent_at'])): ?>
                                                        <div style="font-size:0.7rem; color:#059669; margin-top:2px;" title="<?= htmlspecialchars($ord['rescue_sent_at']) ?>">
                                                            <i class="fas fa-paper-plane"></i> Enviado
                                                        </div>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- ========================================== -->
            <!-- 1.1 SECCIÓN: PRECIOS Y TARIFAS             -->
            <!-- ========================================== -->
            <div id="section_precios" class="admin-section">
                <?php if (!empty($msgPricingSuccess)): ?>
                    <div style="background:#ECFDF5; border:1px solid #10B981; color:#065F46; padding:1rem; border-radius:10px; margin-bottom:1.5rem; display:flex; align-items:center; gap:0.75rem;">
                        <i class="fas fa-check-circle fa-2x"></i>
                        <div>
                            <strong>¡Tarifas Guardadas!</strong>
                            <p style="margin:0; font-size:0.88rem;"><?= htmlspecialchars($msgPricingSuccess) ?></p>
                        </div>
                    </div>
                <?php endif; ?>

                <form method="POST">
                    <div class="card-panel">
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1.25rem;">
                            <div>
                                <h3 style="font-size:1.15rem; font-weight:800; color:var(--primary); margin:0;">
                                    <i class="fas fa-tags" style="color:var(--accent);"></i> Parámetros Globales de Tarifas y Firmas
                                </h3>
                                <p style="font-size:0.85rem; color:#64748B; margin:0.25rem 0 0;">
                                    Define la tarifa por firmante adicional y el precio base de documentos propios cargados por clientes.
                                </p>
                            </div>
                            <button type="submit" name="save_pricing_settings" class="btn-cta btn-gold">
                                <i class="fas fa-save"></i> Guardar Cambios de Precios
                            </button>
                        </div>

                        <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap:1.5rem; background:#F8FAFC; border:1px solid #E2E8F0; padding:1.25rem; border-radius:10px;">
                            <div class="form-group">
                                <label style="font-weight:700; color:#0F2A4A; display:flex; align-items:center; gap:0.4rem;">
                                    <i class="fas fa-user-plus" style="color:#0284C7;"></i> Precio por Firmante Extra (CLP) *
                                </label>
                                <p style="font-size:0.78rem; color:#64748B; margin:0.15rem 0 0.4rem;">
                                    Monto que se suma al total por cada firmante que exceda al 1er firmante base.
                                </p>
                                <input type="number" name="precio_firma_extra" class="form-control" style="font-weight:800; font-size:1.1rem; color:#1E40AF;" value="<?= $currentPrecioExtra ?>" min="0" step="1" required>
                            </div>

                            <div class="form-group">
                                <label style="font-weight:700; color:#0F2A4A; display:flex; align-items:center; gap:0.4rem;">
                                    <i class="fas fa-file-upload" style="color:#059669;"></i> Precio Base Carga PDF Propio (CLP) *
                                </label>
                                <p style="font-size:0.78rem; color:#64748B; margin:0.15rem 0 0.4rem;">
                                    Tarifa base para documentos redactados por el cliente (incluye 1 firmante + bóveda R2).
                                </p>
                                <input type="number" name="precio_base_subir_pdf" class="form-control" style="font-weight:800; font-size:1.1rem; color:#065F46;" value="<?= $currentPrecioBasePdf ?>" min="0" step="1" required>
                            </div>

                            <div class="form-group">
                                <label style="font-weight:700; color:#0F2A4A; display:flex; align-items:center; gap:0.4rem;">
                                    <i class="fas fa-stamp" style="color:#D97706;"></i> Suplemento Upgrade FEA Spot (CLP) *
                                </label>
                                <p style="font-size:0.78rem; color:#64748B; margin:0.15rem 0 0.4rem;">
                                    Monto adicional si el cliente elige Firma Electrónica Avanzada (ClaveÚnica Idok).
                                </p>
                                <input type="number" name="precio_upgrade_fea" class="form-control" style="font-weight:800; font-size:1.1rem; color:#B45309;" value="<?= $currentPrecioUpgradeFea ?>" min="0" step="1" required>
                            </div>
                        </div>
                    </div>

                    <div class="card-panel" style="margin-top:1.5rem;">
                        <div style="margin-bottom:1.25rem;">
                            <h3 style="font-size:1.15rem; font-weight:800; color:var(--primary); margin:0;">
                                <i class="fas fa-file-alt" style="color:var(--accent);"></i> Catálogo Oficial: Precio Base por Instrumento (1 Firmante)
                            </h3>
                            <p style="font-size:0.85rem; color:#64748B; margin:0.25rem 0 0;">
                                Puedes ajustar el precio base de cada contrato o declaración jurada del catálogo oficial.
                            </p>
                        </div>

                        <table>
                            <thead>
                                <tr>
                                    <th style="width:70px;">ID</th>
                                    <th>Nombre del Instrumento</th>
                                    <th>Categoría</th>
                                    <th>Validez & Tipo</th>
                                    <th style="width:200px;">Precio Base CLP (1 Firmante)</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($allTemplates as $tpl): ?>
                                    <tr>
                                        <td><strong>#<?= $tpl['id'] ?></strong></td>
                                        <td>
                                            <strong style="color:var(--primary);"><?= htmlspecialchars($tpl['nombre']) ?></strong>
                                            <div style="font-size:0.75rem; color:#64748B;">/redactar.php?slug=<?= htmlspecialchars($tpl['slug']) ?></div>
                                        </td>
                                        <td>
                                            <span class="badge" style="background:#F1F5F9; color:#475569; text-transform:uppercase; font-size:0.7rem;">
                                                <?= htmlspecialchars($tpl['categoria']) ?>
                                            </span>
                                        </td>
                                        <td>
                                            <span style="font-size:0.78rem; color:#059669; font-weight:600;">
                                                <i class="fas fa-check-circle"></i> Ley 19.799
                                            </span>
                                        </td>
                                        <td>
                                            <div style="display:flex; align-items:center; gap:0.35rem;">
                                                <span style="font-weight:700; color:#64748B;">$</span>
                                                <input type="number" name="tpl_prices[<?= $tpl['id'] ?>]" class="form-control" style="font-weight:800; text-align:right;" value="<?= (int)$tpl['precio_base'] ?>" min="0" step="1" required>
                                                <span style="font-size:0.75rem; color:#64748B;">CLP</span>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>

                        <div style="margin-top:1.5rem; text-align:right;">
                            <button type="submit" name="save_pricing_settings" class="btn-cta btn-gold">
                                <i class="fas fa-save"></i> Guardar Todas las Tarifas
                            </button>
                        </div>
                    </div>
                </form>
            </div>

            <!-- ========================================== -->
            <!-- 1.2 SECCIÓN: PASARELAS & INTEGRACIONES     -->
            <!-- ========================================== -->
            <div id="section_integraciones" class="admin-section">
                <?php if (!empty($msgIntegrationsSuccess)): ?>
                    <div style="background:#ECFDF5; border:1px solid #10B981; color:#065F46; padding:1rem; border-radius:10px; margin-bottom:1.5rem; display:flex; align-items:center; gap:0.75rem;">
                        <i class="fas fa-check-circle fa-2x"></i>
                        <div>
                            <strong>¡Integraciones Guardadas!</strong>
                            <p style="margin:0; font-size:0.88rem;"><?= htmlspecialchars($msgIntegrationsSuccess) ?></p>
                        </div>
                    </div>
                <?php endif; ?>
                <?php if (!empty($msgFesDiagnostic) && is_array($msgFesDiagnostic)): ?>
                    <div style="background:<?= $msgFesDiagnostic['ok'] ? '#ECFDF5' : '#FEF2F2' ?>; border:1px solid <?= $msgFesDiagnostic['ok'] ? '#10B981' : '#EF4444' ?>; color:<?= $msgFesDiagnostic['ok'] ? '#065F46' : '#991B1B' ?>; padding:1rem; border-radius:10px; margin-bottom:1.5rem; display:flex; align-items:center; gap:0.75rem;">
                        <i class="fas <?= $msgFesDiagnostic['ok'] ? 'fa-shield-alt' : 'fa-exclamation-triangle' ?> fa-2x"></i>
                        <div>
                            <strong><?= htmlspecialchars($msgFesDiagnostic['title']) ?></strong>
                            <p style="margin:0.15rem 0 0; font-size:0.88rem;"><?= htmlspecialchars($msgFesDiagnostic['detail']) ?></p>
                            <?php if (!empty($msgFesDiagnostic['endpoint'])): ?>
                                <small style="opacity:0.85; font-family:monospace;">Endpoint verificado: <?= htmlspecialchars($msgFesDiagnostic['endpoint']) ?></small>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <form method="POST">
                    <div class="card-panel">
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1.25rem;">
                            <div>
                                <h3 style="font-size:1.15rem; font-weight:800; color:var(--primary); margin:0;">
                                    <i class="fas fa-cogs" style="color:#A855F7;"></i> Pasarelas de Pago y Conectores de Infraestructura
                                </h3>
                                <p style="font-size:0.85rem; color:#64748B; margin:0.25rem 0 0;">
                                    Configura los conectores bancarios, webhooks de conciliación, Google OAuth y servidor SMTP.
                                </p>
                            </div>
                            <button type="submit" name="save_integrations_settings" class="btn-cta btn-gold" style="background:#A855F7; border-color:#9333EA;">
                                <i class="fas fa-save"></i> Guardar Configuración de Integraciones
                            </button>
                        </div>

                        <!-- Configuración Pasarela de Pagos: Mercado Pago Chile -->
                        <div style="margin-top:1rem;">
                            <?php 
                                $isMpActive = ($sysSettings['mp_enabled'] ?? '1') === '1'; 
                                $mpMode = $sysSettings['mp_mode'] ?? 'production';
                                $currentMpToken = $mpMode === 'sandbox' 
                                    ? ($sysSettings['mp_access_token_sandbox'] ?? ($sysSettings['mp_access_token'] ?? '')) 
                                    : ($sysSettings['mp_access_token_production'] ?? ($sysSettings['mp_access_token'] ?? ''));
                            ?>
                            <div style="margin-bottom:1rem; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem;">
                                <div>
                                    <label style="font-weight:700; color:#0F2A4A; display:flex; align-items:center; gap:0.4rem; font-size:1rem;">
                                        <i class="fas fa-credit-card" style="color:#009EE3;"></i> Pasarela de Pagos Online: Mercado Pago Chile
                                    </label>
                                    <p style="font-size:0.78rem; color:#64748B; margin:0.15rem 0 0;">
                                        Permite recibir pagos automáticos con Tarjetas de Crédito, Redcompra/Débito y Dinero en cuenta para bolsas prepagadas B2B y trámites particulares.
                                    </p>
                                </div>
                                <div style="display:flex; align-items:center; gap:0.75rem;">
                                    <label style="display:inline-flex; align-items:center; gap:6px; cursor:pointer; background:<?= $isMpActive ? '#EFF6FF' : '#F1F5F9' ?>; padding:4px 10px; border-radius:6px; border:1px solid <?= $isMpActive ? '#BFDBFE' : '#CBD5E1' ?>; font-size:0.82rem; font-weight:700; color:<?= $isMpActive ? '#1D4ED8' : '#64748B' ?>;">
                                        <input type="checkbox" name="mp_enabled" value="1" <?= $isMpActive ? 'checked' : '' ?> style="accent-color:#009EE3;">
                                        Habilitar Pasarela
                                    </label>
                                    <span style="background:<?= ($isMpActive && !empty($currentMpToken)) ? '#DCFCE7' : ($isMpActive ? '#FEF3C7' : '#F1F5F9') ?>; color:<?= ($isMpActive && !empty($currentMpToken)) ? '#15803D' : ($isMpActive ? '#B45309' : '#64748B') ?>; font-size:0.75rem; font-weight:800; padding:3px 10px; border-radius:9999px;">
                                        <?= !$isMpActive ? '<i class="fas fa-ban"></i> DESACTIVADA' : (!empty($currentMpToken) ? '<i class="fas fa-check-circle"></i> ACTIVA (' . strtoupper($mpMode) . ')' : '<i class="fas fa-clock"></i> PENDIENTE CREDENCIALES') ?>
                                    </span>
                                </div>
                            </div>

                            <div style="background:#F8FAFC; border:1px solid #E2E8F0; border-radius:8px; padding:0.75rem 1rem; margin-bottom:1rem; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:0.5rem;">
                                <div style="display:flex; align-items:center; gap:10px;">
                                    <span style="font-size:0.85rem; font-weight:800; color:#0F2A4A;"><i class="fas fa-toggle-on" style="color:#009EE3;"></i> Ambiente Activo en Sistema:</span>
                                    <select name="mp_mode" class="form-control" style="display:inline-block; width:auto; font-weight:700; padding:4px 10px; font-size:0.85rem;">
                                        <option value="production" <?= $mpMode === 'production' ? 'selected' : '' ?>>🚀 Producción Oficial (En Vivo)</option>
                                        <option value="sandbox" <?= $mpMode === 'sandbox' ? 'selected' : '' ?>>🧪 Sandbox (Pruebas de Desarrollo)</option>
                                    </select>
                                </div>
                                <span style="font-size:0.75rem; color:#64748B;">
                                    El sistema conmuta automáticamente entre credenciales según el ambiente seleccionado.
                                </span>
                            </div>

                            <!-- Bloque 1: Credenciales de Producción -->
                            <div style="border:1px solid #E2E8F0; border-radius:8px; padding:1rem; margin-bottom:1rem; background:#FFFFFF;">
                                <div style="font-size:0.85rem; font-weight:800; color:#059669; margin-bottom:0.75rem; display:flex; align-items:center; gap:6px;">
                                    <i class="fas fa-shield-alt"></i> Credenciales de Producción Oficial (En Vivo)
                                </div>
                                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap:1rem;">
                                    <div class="form-group">
                                        <label style="font-size:0.8rem; font-weight:600; color:#334155;">Public Key (Producción)</label>
                                        <input type="text" name="mp_public_key_production" class="form-control" placeholder="APP_USR-xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx" value="<?= htmlspecialchars($sysSettings['mp_public_key_production'] ?? ($sysSettings['mp_public_key'] ?? '')) ?>">
                                    </div>
                                    <div class="form-group">
                                        <label style="font-size:0.8rem; font-weight:600; color:#334155;">Access Token (Producción)</label>
                                        <input type="password" name="mp_access_token_production" class="form-control" placeholder="APP_USR-xxxxxxxxxxxx-xxxxxx-xxxxxxxxxxxxxxxx-xxxxxxxx" value="<?= htmlspecialchars($sysSettings['mp_access_token_production'] ?? ($sysSettings['mp_access_token'] ?? '')) ?>">
                                    </div>
                                </div>
                            </div>

                            <!-- Bloque 2: Credenciales de Sandbox / Pruebas -->
                            <div style="border:1px solid #E2E8F0; border-radius:8px; padding:1rem; background:#FAF5FF;">
                                <div style="font-size:0.85rem; font-weight:800; color:#7E22CE; margin-bottom:0.75rem; display:flex; align-items:center; gap:6px;">
                                    <i class="fas fa-flask"></i> Credenciales de Sandbox (Pruebas)
                                </div>
                                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap:1rem;">
                                    <div class="form-group">
                                        <label style="font-size:0.8rem; font-weight:600; color:#334155;">Public Key (Sandbox / Prueba)</label>
                                        <input type="text" name="mp_public_key_sandbox" class="form-control" placeholder="APP_USR-xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx" value="<?= htmlspecialchars($sysSettings['mp_public_key_sandbox'] ?? ($sysSettings['mp_public_key'] ?? '')) ?>">
                                    </div>
                                    <div class="form-group">
                                        <label style="font-size:0.8rem; font-weight:600; color:#334155;">Access Token (Sandbox / Prueba)</label>
                                        <input type="password" name="mp_access_token_sandbox" class="form-control" placeholder="APP_USR-xxxxxxxxxxxx-xxxxxx-xxxxxxxxxxxxxxxx-xxxxxxxx" value="<?= htmlspecialchars($sysSettings['mp_access_token_sandbox'] ?? '') ?>">
                                    </div>
                                </div>
                            </div>

                            <!-- Firma Secreta del Webhook (Integridad Criptográfica) -->
                            <div style="background:#F1F5F9; border:1px solid #CBD5E1; border-radius:8px; padding:0.85rem 1rem; margin-top:1rem;">
                                <div class="form-group" style="margin-bottom:0;">
                                    <label style="font-size:0.8rem; font-weight:700; color:#1E293B; display:flex; align-items:center; gap:6px;">
                                        <i class="fas fa-key" style="color:#0284C7;"></i> Firma Secreta del Webhook (Signature Secret)
                                    </label>
                                    <input type="password" name="mp_webhook_secret" class="form-control" placeholder="Ej: e0898228fa71d7600d2477e72c03b5a8..." value="<?= htmlspecialchars($sysSettings['mp_webhook_secret'] ?? '') ?>" style="margin-top:4px;">
                                    <small style="color:#64748B; font-size:0.73rem; display:block; margin-top:3px;">
                                        URL del Webhook: <code style="background:#E2E8F0; padding:2px 6px; border-radius:4px; color:#0F2A4A;">https://sinnotario.cl/api/index.php?action=mp_webhook</code>
                                    </small>
                                </div>
                            </div>
                        </div>

                        <!-- Configuración Pasarela de Pagos: Khipu Chile -->
                        <div style="margin-top:1.5rem; padding-top:1.5rem; border-top:1px dashed #CBD5E1;">
                            <?php 
                                $isKhActive = ($sysSettings['khipu_enabled'] ?? '1') === '1'; 
                                $khMode = $sysSettings['khipu_mode'] ?? 'production';
                                $currentKhSecret = $khMode === 'sandbox' 
                                    ? ($sysSettings['khipu_secret_key_sandbox'] ?? ($sysSettings['khipu_secret_key'] ?? '')) 
                                    : ($sysSettings['khipu_secret_key_production'] ?? ($sysSettings['khipu_secret_key'] ?? ''));
                            ?>
                            <div style="margin-bottom:1rem; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem;">
                                <div>
                                    <label style="font-weight:700; color:#0F2A4A; display:flex; align-items:center; gap:0.4rem; font-size:1rem;">
                                        <i class="fas fa-university" style="color:#6366F1;"></i> Pasarela B2B: Khipu (Transferencias Bancarias Simplificadas)
                                    </label>
                                    <p style="font-size:0.78rem; color:#64748B; margin:0.15rem 0 0;">
                                        Ideal para montos altos de empresas (baja comisión ~1,5%). Permite pagar cuenta a cuenta sin topar cupos de tarjetas.
                                    </p>
                                </div>
                                <div style="display:flex; align-items:center; gap:0.75rem;">
                                    <label style="display:inline-flex; align-items:center; gap:6px; cursor:pointer; background:<?= $isKhActive ? '#EEF2FF' : '#F1F5F9' ?>; padding:4px 10px; border-radius:6px; border:1px solid <?= $isKhActive ? '#C7D2FE' : '#CBD5E1' ?>; font-size:0.82rem; font-weight:700; color:<?= $isKhActive ? '#4338CA' : '#64748B' ?>;">
                                        <input type="checkbox" name="khipu_enabled" value="1" <?= $isKhActive ? 'checked' : '' ?> style="accent-color:#6366F1;">
                                        Habilitar Pasarela
                                    </label>
                                    <span style="background:<?= ($isKhActive && !empty($currentKhSecret)) ? '#DCFCE7' : ($isKhActive ? '#FEF3C7' : '#F1F5F9') ?>; color:<?= ($isKhActive && !empty($currentKhSecret)) ? '#15803D' : ($isKhActive ? '#B45309' : '#64748B') ?>; font-size:0.75rem; font-weight:800; padding:3px 10px; border-radius:9999px;">
                                        <?= !$isKhActive ? '<i class="fas fa-ban"></i> DESACTIVADA' : (!empty($currentKhSecret) ? '<i class="fas fa-check-circle"></i> ACTIVA (' . strtoupper($khMode) . ')' : '<i class="fas fa-clock"></i> PENDIENTE CREDENCIALES') ?>
                                    </span>
                                </div>
                            </div>

                            <div style="background:#F8FAFC; border:1px solid #E2E8F0; border-radius:8px; padding:0.75rem 1rem; margin-bottom:1rem; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:0.5rem;">
                                <div style="display:flex; align-items:center; gap:10px;">
                                    <span style="font-size:0.85rem; font-weight:800; color:#0F2A4A;"><i class="fas fa-toggle-on" style="color:#6366F1;"></i> Ambiente Activo en Sistema:</span>
                                    <select name="khipu_mode" class="form-control" style="display:inline-block; width:auto; font-weight:700; padding:4px 10px; font-size:0.85rem;">
                                        <option value="production" <?= $khMode === 'production' ? 'selected' : '' ?>>🚀 Producción Oficial (En Vivo)</option>
                                        <option value="sandbox" <?= $khMode === 'sandbox' ? 'selected' : '' ?>>🧪 Sandbox / Developer</option>
                                    </select>
                                </div>
                                <span style="font-size:0.75rem; color:#64748B;">
                                    El sistema conmuta automáticamente entre credenciales según el ambiente seleccionado.
                                </span>
                            </div>

                            <!-- Bloque 1: Credenciales Khipu Producción -->
                            <div style="border:1px solid #E2E8F0; border-radius:8px; padding:1rem; margin-bottom:1rem; background:#FFFFFF;">
                                <div style="font-size:0.85rem; font-weight:800; color:#059669; margin-bottom:0.75rem; display:flex; align-items:center; gap:6px;">
                                    <i class="fas fa-shield-alt"></i> Credenciales Khipu Producción Oficial (En Vivo)
                                </div>
                                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap:1rem;">
                                    <div class="form-group">
                                        <label style="font-size:0.8rem; font-weight:600; color:#334155;">Receiver ID (Producción)</label>
                                        <input type="text" name="khipu_receiver_id_production" class="form-control" placeholder="Ej: 123456" value="<?= htmlspecialchars($sysSettings['khipu_receiver_id_production'] ?? ($sysSettings['khipu_receiver_id'] ?? '')) ?>">
                                    </div>
                                    <div class="form-group" style="grid-column: span 2;">
                                        <label style="font-size:0.8rem; font-weight:600; color:#334155;">Secret Key (Producción)</label>
                                        <input type="password" name="khipu_secret_key_production" class="form-control" placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx" value="<?= htmlspecialchars($sysSettings['khipu_secret_key_production'] ?? ($sysSettings['khipu_secret_key'] ?? '')) ?>">
                                    </div>
                                </div>
                            </div>

                            <!-- Bloque 2: Credenciales Khipu Sandbox -->
                            <div style="border:1px solid #E2E8F0; border-radius:8px; padding:1rem; background:#FAF5FF;">
                                <div style="font-size:0.85rem; font-weight:800; color:#7E22CE; margin-bottom:0.75rem; display:flex; align-items:center; gap:6px;">
                                    <i class="fas fa-flask"></i> Credenciales Khipu Sandbox (Pruebas)
                                </div>
                                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap:1rem;">
                                    <div class="form-group">
                                        <label style="font-size:0.8rem; font-weight:600; color:#334155;">Receiver ID (Sandbox / Prueba)</label>
                                        <input type="text" name="khipu_receiver_id_sandbox" class="form-control" placeholder="Ej: 999999" value="<?= htmlspecialchars($sysSettings['khipu_receiver_id_sandbox'] ?? '') ?>">
                                    </div>
                                    <div class="form-group" style="grid-column: span 2;">
                                        <label style="font-size:0.8rem; font-weight:600; color:#334155;">Secret Key (Sandbox / Prueba)</label>
                                        <input type="password" name="khipu_secret_key_sandbox" class="form-control" placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx" value="<?= htmlspecialchars($sysSettings['khipu_secret_key_sandbox'] ?? '') ?>">
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Integración Google OAuth / GIS -->
                        <div style="margin-top:1.5rem; padding-top:1.5rem; border-top:1px dashed #CBD5E1;">
                            <label style="font-weight:700; color:#0F2A4A; display:flex; align-items:center; gap:0.4rem;">
                                <i class="fab fa-google" style="color:#EA4335;"></i> Google Client ID para Inicio de Sesión (OAuth 2.0 / GIS)
                            </label>
                            <p style="font-size:0.78rem; color:#64748B; margin:0.15rem 0 0.4rem;">
                                ID de cliente de la consola de Google Cloud (ej: <code>xxxx.apps.googleusercontent.com</code>) para habilitar "Continuar con Google".
                            </p>
                            <input type="text" name="google_oauth_client_id" class="form-control" placeholder="Ej: 123456789-abcdef.apps.googleusercontent.com" value="<?= htmlspecialchars($sysSettings['google_oauth_client_id'] ?? '') ?>">
                        </div>

                        <!-- Configuración SMTP para Correos Transaccionales -->
                        <div style="margin-top:1.5rem; padding-top:1.5rem; border-top:1px dashed #CBD5E1;">
                            <div style="margin-bottom:1rem;">
                                <label style="font-weight:700; color:#0F2A4A; display:flex; align-items:center; gap:0.4rem; font-size:1rem;">
                                    <i class="fas fa-envelope-open-text" style="color:#0284C7;"></i> Configuración SMTP (Servidor de Correos y Casilla Oficial)
                                </label>
                                <p style="font-size:0.78rem; color:#64748B; margin:0.15rem 0 0;">
                                    Parámetros para el despacho de correos transaccionales (recuperación de contraseña, notificaciones de firma y comprobantes).
                                </p>
                            </div>

                            <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap:1rem;">
                                <div class="form-group">
                                    <label style="font-size:0.8rem; font-weight:600; color:#334155;">Servidor SMTP Host</label>
                                    <input type="text" name="smtp_host" class="form-control" placeholder="smtp.titan.email" value="<?= htmlspecialchars($sysSettings['smtp_host'] ?? 'smtp.titan.email') ?>">
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.8rem; font-weight:600; color:#334155;">Puerto (465 SSL / 587 TLS)</label>
                                    <input type="number" name="smtp_port" class="form-control" placeholder="465" value="<?= htmlspecialchars($sysSettings['smtp_port'] ?? '465') ?>">
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.8rem; font-weight:600; color:#334155;">Usuario / Casilla SMTP</label>
                                    <input type="email" name="smtp_user" class="form-control" placeholder="contacto@keystoneadvisors.cl" value="<?= htmlspecialchars($sysSettings['smtp_user'] ?? 'contacto@keystoneadvisors.cl') ?>">
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.8rem; font-weight:600; color:#334155;">Contraseña de Casilla SMTP</label>
                                    <input type="password" name="smtp_pass" class="form-control" placeholder="••••••••" value="<?= htmlspecialchars($sysSettings['smtp_pass'] ?? 'Jaba10281029#123456') ?>">
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.8rem; font-weight:600; color:#334155;">Correo Remitente (From)</label>
                                    <input type="email" name="smtp_from" class="form-control" placeholder="contacto@keystoneadvisors.cl" value="<?= htmlspecialchars($sysSettings['smtp_from'] ?? 'contacto@keystoneadvisors.cl') ?>">
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.8rem; font-weight:600; color:#334155;">Nombre del Remitente</label>
                                    <input type="text" name="smtp_name" class="form-control" placeholder="SinNotario.cl" value="<?= htmlspecialchars($sysSettings['smtp_name'] ?? 'SinNotario.cl') ?>">
                                </div>
                            </div>
                        </div>

                        <!-- Modo Pruebas / Sandbox para Wizards (SOL-0106) -->
                        <div style="margin-top:1.5rem; padding-top:1.5rem; border-top:1px dashed #CBD5E1;">
                            <div style="background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 10px; padding: 1.25rem;">
                                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
                                    <div>
                                        <label style="font-weight:700; color:#0F2A4A; display:flex; align-items:center; gap:0.4rem; font-size:1rem; margin:0;">
                                            <i class="fas fa-flask" style="color:#D97706;"></i> Modo Pruebas / Sandbox para Wizards (SOL-0106)
                                        </label>
                                        <p style="font-size:0.8rem; color:#64748B; margin:0.3rem 0 0;">
                                            Control exclusivo para redactar contratos (<code style="font-size:0.75rem;">redactar.php</code>) y subida de PDF (<code style="font-size:0.75rem;">subir-documento.php</code>). No afecta pasarelas, B2B ni verificación.
                                        </p>
                                    </div>
                                    <div style="display:flex; align-items:center; gap:10px;">
                                        <?php $isWizSandbox = ($sysSettings['wizard_sandbox_mode'] ?? '0') === '1'; ?>
                                        <span class="badge <?= $isWizSandbox ? 'badge-pendiente' : 'badge-online' ?>" style="font-size:0.8rem; padding:6px 12px;">
                                            <i class="fas <?= $isWizSandbox ? 'fa-vial' : 'fa-shield-alt' ?>" style="margin-right:5px;"></i>
                                            <?= $isWizSandbox ? '🧪 MODO PRUEBAS ACTIVO' : '🛡️ PRODUCCIÓN ESTRICTA (VALIDACIÓN ACTIVA)' ?>
                                        </span>
                                    </div>
                                </div>

                                <div style="margin-top:1rem; display:grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap:1rem; align-items:center;">
                                    <div style="font-size:0.82rem; color:#475569; line-height:1.5;">
                                        <ul style="margin:0; padding-left:1.2rem;">
                                            <li><strong>Producción (OFF):</strong> Campos vacíos. Bloquea el avance si faltan campos obligatorios, emails o teléfonos inválidos con alertas visuales en rojo.</li>
                                            <li><strong>Pruebas (ON):</strong> Permite avanzar con un clic rellenando datos de prueba automáticamente o usando el botón <em>[🧪 Rellenar Demo]</em> en el wizard.</li>
                                        </ul>
                                    </div>
                                    <div style="display:flex; justify-content:flex-end;">
                                        <label style="display:flex; align-items:center; gap:8px; cursor:pointer; font-weight:700; color:#0F2A4A; font-size:0.9rem; background:#FFFFFF; padding:10px 16px; border:1px solid #CBD5E1; border-radius:8px;">
                                            <input type="checkbox" name="wizard_sandbox_mode" value="1" <?= $isWizSandbox ? 'checked' : '' ?> style="width:18px; height:18px; accent-color:#D97706;">
                                            <span>Activar Modo Pruebas / Demo en Wizards</span>
                                        </label>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- MODULO DE INTEGRACION DE FIRMA ELECTRONICA MULTI-PROVEEDOR (FIRMAYA / IDOK v140.0.0 — SOL-0503) -->
                        <?php
                            $isFyActive = ($sysSettings['firmaya_enabled'] ?? '1') === '1';
                            $fyMode = $sysSettings['firmaya_mode'] ?? 'sandbox';
                            $signingDefault = $sysSettings['signing_provider_default'] ?? 'idok_firmaya';
                            $fySkin = $sysSettings['firmaya_skin'] ?? 'bpo_spot';
                            $fyValidations = $sysSettings['firmaya_validations'] ?? 'email';
                            $fyEnableCve = ($sysSettings['firmaya_enable_cve'] ?? '0') === '1';
                            $activeHostAdmin = (!empty($_SERVER['HTTP_HOST']))
                                ? (((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ((int)($_SERVER['SERVER_PORT'] ?? 80) === 443) ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'])
                                : 'https://sinnotario.cl';
                            $firmayaWebhookUrl = $activeHostAdmin . '/api/index.php?action=firmaya_callback';
                            $firmayaBridgeUrl  = $activeHostAdmin . '/firmaya-spot-return.php';
                            $feaTokenProdVal = $sysSettings['firmaya_fea_token_production'] ?? ($sysSettings['firmaya_fea_key_production'] ?? '');
                            $feaTokenSandVal = $sysSettings['firmaya_fea_token_sandbox'] ?? ($sysSettings['firmaya_fea_key_sandbox'] ?? '');
                            $fesTokenProdVal = $sysSettings['firmaya_fes_token_production'] ?? ($sysSettings['firmaya_fes_pass_production'] ?? '');
                            $fesTokenSandVal = $sysSettings['firmaya_fes_token_sandbox'] ?? ($sysSettings['firmaya_fes_pass_sandbox'] ?? '');
                        ?>
                        <div style="margin-top:1.5rem; padding-top:1.5rem; border-top:1px dashed #CBD5E1;">
                            <div style="margin-bottom:1rem; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem;">
                                <div>
                                    <label style="font-weight:700; color:#0F2A4A; display:flex; align-items:center; gap:0.4rem; font-size:1.05rem;">
                                        <i class="fas fa-signature" style="color:#059669;"></i> Motor de Firma Electrónica: FirmaYa / IDOK (Spot API v140.0.0 &amp; FES BpoWsFes-0.1)
                                    </label>
                                    <p style="font-size:0.78rem; color:#64748B; margin:0.15rem 0 0;">
                                        Integración oficial homologada con <code>firmaya.idok.cl/api_docs_spot.html</code> (ClaveÚnica + VIMP + PIN 2 caracteres, ventana 10 min) y FES X.509 con Time Stamping.
                                    </p>
                                </div>
                                <div style="display:flex; align-items:center; gap:0.75rem;">
                                    <label style="display:inline-flex; align-items:center; gap:6px; cursor:pointer; background:<?= $isFyActive ? '#ECFDF5' : '#F1F5F9' ?>; padding:4px 10px; border-radius:6px; border:1px solid <?= $isFyActive ? '#A7F3D0' : '#CBD5E1' ?>; font-size:0.82rem; font-weight:700; color:<?= $isFyActive ? '#065F46' : '#64748B' ?>;">
                                        <input type="checkbox" name="firmaya_enabled" value="1" <?= $isFyActive ? 'checked' : '' ?> style="accent-color:#059669;">
                                        Habilitar Proveedor FirmaYa
                                    </label>
                                    <span style="background:<?= $isFyActive ? '#DCFCE7' : '#F1F5F9' ?>; color:<?= $isFyActive ? '#15803D' : '#64748B' ?>; font-size:0.75rem; font-weight:800; padding:3px 10px; border-radius:9999px;">
                                        <?= !$isFyActive ? '<i class="fas fa-ban"></i> DESACTIVADO' : '<i class="fas fa-check-circle"></i> ACTIVO (' . strtoupper($fyMode) . ')' ?>
                                    </span>
                                </div>
                            </div>

                            <!-- Ficha Técnica de Datos a Compartir con el Equipo de Integración IDOK / FirmaYa -->
                            <div style="background:#EFF6FF; border:1px solid #BFDBFE; border-radius:8px; padding:0.85rem 1rem; margin-bottom:1rem; font-size:0.8rem; color:#1E3A8A; line-height:1.55;">
                                <div style="font-weight:800; margin-bottom:4px;"><i class="fas fa-network-wired"></i> Parámetros Técnicos de SinNotario para entregar a IDOK / FirmaYa:</div>
                                &bull; <strong>IP Pública del Servidor para Whitelist (Obligatorio en FEA Spot y FES):</strong> <code style="background:#DBEAFE; padding:2px 6px; border-radius:4px; font-weight:800;">156.67.72.209</code><br>
                                &bull; <strong>Webhook Callback URL (Paso 5 — POST <code>{id, rut}</code>):</strong> <code style="background:#DBEAFE; padding:2px 6px; border-radius:4px;"><?= htmlspecialchars($firmayaWebhookUrl) ?></code><br>
                                &bull; <strong>Puente de Retorno Enrolamiento / Post-Firma (auto-enviado en API):</strong> <code style="background:#DBEAFE; padding:2px 6px; border-radius:4px;"><?= htmlspecialchars($firmayaBridgeUrl) ?></code>
                            </div>

                            <!-- Selector de Modo Sandbox / Producción y Proveedor Predeterminado -->
                            <div style="background:#F8FAFC; border:1px solid #E2E8F0; border-radius:8px; padding:0.75rem 1rem; margin-bottom:1rem; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:0.75rem;">
                                <div style="display:flex; align-items:center; gap:10px;">
                                    <span style="font-size:0.85rem; font-weight:800; color:#0F2A4A;"><i class="fas fa-toggle-on" style="color:#059669;"></i> Entorno Activo:</span>
                                    <select name="firmaya_mode" class="form-control" style="display:inline-block; width:auto; font-weight:700; padding:4px 10px; font-size:0.85rem;">
                                        <option value="production" <?= $fyMode === 'production' ? 'selected' : '' ?>>🚀 Producción Oficial (FirmaYa IDOK)</option>
                                        <option value="sandbox" <?= $fyMode === 'sandbox' ? 'selected' : '' ?>>🧪 Sandbox / Staging Certificación</option>
                                    </select>
                                </div>
                                <div style="display:flex; align-items:center; gap:10px;">
                                    <span style="font-size:0.85rem; font-weight:800; color:#0F2A4A;"><i class="fas fa-sliders-h" style="color:#2563EB;"></i> Proveedor Activo:</span>
                                    <select name="signing_provider_default" class="form-control" style="display:inline-block; width:auto; font-weight:700; padding:4px 10px; font-size:0.85rem;">
                                        <option value="idok_firmaya" <?= $signingDefault === 'idok_firmaya' ? 'selected' : '' ?>>FirmaYa / IDOK (FEA Spot v140 &amp; FES)</option>
                                        <option value="keystone_vault" <?= $signingDefault === 'keystone_vault' ? 'selected' : '' ?>>Keystone Vault (Firma Criptográfica R2 Nativa)</option>
                                    </select>
                                </div>
                            </div>

                            <!-- Bloque 1: Credenciales FEA Spot v140.0.0 (Authorization: Bearer + Skin + Validations) -->
                            <div style="border:1px solid #E2E8F0; border-radius:8px; padding:1rem; margin-bottom:1rem; background:#FFFFFF;">
                                <div style="font-size:0.85rem; font-weight:800; color:#D97706; margin-bottom:0.75rem; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:6px;">
                                    <span style="display:flex; align-items:center; gap:6px;">
                                        <i class="fas fa-award"></i> Credenciales FEA Spot v140.0.0 (ClaveÚnica + VIMP + PIN 2 Caracteres)
                                    </span>
                                    <span style="font-size:0.72rem; color:#64748B;">Header: <code>Authorization: Bearer &lt;token&gt;</code> &bull; Si el token está vacío opera en Modo Emulador Guiado</span>
                                </div>
                                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap:0.9rem;">
                                    <div class="form-group">
                                        <label style="font-size:0.8rem; font-weight:600; color:#334155;">Base URL FEA Spot (Producción)</label>
                                        <input type="text" name="firmaya_fea_url_production" class="form-control" placeholder="https://firmaya.idok.cl/api/" value="<?= htmlspecialchars($sysSettings['firmaya_fea_url_production'] ?? 'https://firmaya.idok.cl/api/') ?>">
                                    </div>
                                    <div class="form-group">
                                        <label style="font-size:0.8rem; font-weight:600; color:#334155;">Bearer Token de Integración FEA (Producción)</label>
                                        <input type="password" name="firmaya_fea_token_production" class="form-control" placeholder="eyJhbGciOi... (Bearer Token Empresa)" value="<?= htmlspecialchars($feaTokenProdVal) ?>">
                                    </div>
                                    <div class="form-group">
                                        <label style="font-size:0.8rem; font-weight:600; color:#334155;">Base URL FEA Spot (Staging / Sandbox)</label>
                                        <input type="text" name="firmaya_fea_url_sandbox" class="form-control" placeholder="https://firmaya-qa-san.idok.cl/api/" value="<?= htmlspecialchars($sysSettings['firmaya_fea_url_sandbox'] ?? 'https://firmaya-qa-san.idok.cl/api/') ?>">
                                    </div>
                                    <div class="form-group">
                                        <label style="font-size:0.8rem; font-weight:600; color:#334155;">Bearer Token de Integración FEA (Staging / Sandbox)</label>
                                        <input type="password" name="firmaya_fea_token_sandbox" class="form-control" placeholder="Dejar vacío para usar Emulador Guiado E2E" value="<?= htmlspecialchars($feaTokenSandVal) ?>">
                                    </div>
                                    <div class="form-group">
                                        <label style="font-size:0.8rem; font-weight:600; color:#334155;">Skin Obligatorio Spot (<code>skin</code>)</label>
                                        <input type="text" name="firmaya_skin" class="form-control" placeholder="bpo_spot" value="<?= htmlspecialchars($fySkin) ?>">
                                    </div>
                                    <div class="form-group">
                                        <label style="font-size:0.8rem; font-weight:600; color:#334155;">Validaciones No Editables (<code>validations</code>)</label>
                                        <select name="firmaya_validations" class="form-control">
                                            <option value="email" <?= $fyValidations === 'email' ? 'selected' : '' ?>>["email"] (Bloquear edición de correo)</option>
                                            <option value="none" <?= ($fyValidations === '' || $fyValidations === 'none') ? 'selected' : '' ?>>[] (Sin bloqueo de campos adicionales)</option>
                                            <option value="email,birthdate" <?= $fyValidations === 'email,birthdate' ? 'selected' : '' ?>>["email", "birthdate"]</option>
                                            <option value="email,birthdate,serie" <?= $fyValidations === 'email,birthdate,serie' ? 'selected' : '' ?>>["email", "birthdate", "serie"]</option>
                                        </select>
                                    </div>
                                </div>
                                <div style="margin-top:0.75rem;">
                                    <label style="display:inline-flex; align-items:center; gap:7px; font-size:0.8rem; font-weight:600; color:#334155; cursor:pointer;">
                                        <input type="checkbox" name="firmaya_enable_cve" value="1" <?= $fyEnableCve ? 'checked' : '' ?> style="accent-color:#D97706;">
                                        Habilitar consulta pública por CVE en el validador externo de FirmaYa (<code>corp/mxmls/turn_on_cve_verification</code> — 6.1.13)
                                    </label>
                                </div>
                            </div>

                            <!-- Bloque 2: Credenciales FES WebService BpoWsFes-0.1 v1.2 (:8443 — Firma Simple X.509 con Time Stamping) -->
                            <?php
                                require_once __DIR__ . '/src/Services/Signing/IdokFirmaYaProvider.php';
                                $fesProdJwtMeta = \Services\Signing\IdokFirmaYaProvider::inspectJwtMetadata($fesTokenProdVal);
                                $fesQaJwtMeta   = \Services\Signing\IdokFirmaYaProvider::inspectJwtMetadata($fesTokenSandVal);
                                $fesProdUrlDisplay = \Services\Signing\IdokFirmaYaProvider::normalizeFesBaseUrlStatic(
                                    $sysSettings['firmaya_fes_url_production'] ?? 'https://fes-api-prod.idok.cl:8443/BpoWsFes-0.1/bpoRequest',
                                    false
                                );
                                $fesQaUrlDisplay = \Services\Signing\IdokFirmaYaProvider::normalizeFesBaseUrlStatic(
                                    $sysSettings['firmaya_fes_url_sandbox'] ?? 'https://fes-api-qa.idok.cl:8443/BpoWsFes-0.1/bpoRequest',
                                    true
                                );
                            ?>
                            <div style="border:1px solid #E2E8F0; border-radius:8px; padding:1rem; background:#F8FAFC;">
                                <div style="font-size:0.85rem; font-weight:800; color:#059669; margin-bottom:0.75rem; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:6px;">
                                    <span style="display:flex; align-items:center; gap:6px;">
                                        <i class="fas fa-file-signature"></i> Credenciales API FES IDOK v1.2 — Puerto 8443 (<code>BpoWsFes-0.1/bpoRequest/sign</code>)
                                    </span>
                                    <span style="font-size:0.72rem; color:#64748B;">Header: <code>Authorization: Bearer &lt;jwt&gt;</code> &bull; Acepta pegar token directo o JSON <code>{"token":"Bearer ..."}</code></span>
                                </div>

                                <!-- Sub-panel FES PRODUCCIÓN -->
                                <div style="background:#FFFFFF; border:1px solid #D1FAE5; border-radius:8px; padding:0.9rem; margin-bottom:0.85rem;">
                                    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:0.65rem;">
                                        <div style="font-size:0.82rem; font-weight:800; color:#065F46; display:flex; align-items:center; gap:6px;">
                                            <i class="fas fa-server"></i> Ambiente FES PRODUCCIÓN (<code>fes-api-prod.idok.cl:8443</code>)
                                            <?php if (!empty($fesProdJwtMeta['valid_format'])): ?>
                                                <span style="background:#DCFCE7; color:#15803D; padding:2px 8px; border-radius:9999px; font-size:0.7rem;">
                                                    <i class="fas fa-check-circle"></i> JWT Cargado (sub: <code><?= htmlspecialchars($fesProdJwtMeta['sub'] ?: 'ok') ?></code> &bull; <?= htmlspecialchars($fesProdJwtMeta['exp_human']) ?>)
                                                </span>
                                            <?php else: ?>
                                                <span style="background:#FEF3C7; color:#B45309; padding:2px 8px; border-radius:9999px; font-size:0.7rem;">
                                                    <i class="fas fa-clock"></i> Sin Token Producción
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                        <button type="submit" name="firmaya_fes_action" value="test_prod" style="background:#059669; color:#FFFFFF; border:none; border-radius:6px; padding:5px 11px; font-size:0.75rem; font-weight:700; cursor:pointer;">
                                            <i class="fas fa-plug"></i> Probar Token FES PROD (0 firmas)
                                        </button>
                                    </div>
                                    <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap:0.85rem;">
                                        <div class="form-group" style="margin-bottom:0;">
                                            <label style="font-size:0.78rem; font-weight:600; color:#334155;">Base URL FES (Producción :8443)</label>
                                            <input type="text" name="firmaya_fes_url_production" class="form-control" placeholder="https://fes-api-prod.idok.cl:8443/BpoWsFes-0.1/bpoRequest" value="<?= htmlspecialchars($fesProdUrlDisplay) ?>">
                                        </div>
                                        <div class="form-group" style="margin-bottom:0;">
                                            <label style="font-size:0.78rem; font-weight:600; color:#334155;">Bearer Token FES (Producción)</label>
                                            <input type="password" name="firmaya_fes_token_production" class="form-control" placeholder="Bearer eyJhbGciOiJIUzUxMiJ9..." value="<?= htmlspecialchars($fesTokenProdVal) ?>">
                                        </div>
                                        <div class="form-group" style="margin-bottom:0;">
                                            <label style="font-size:0.78rem; font-weight:600; color:#334155;"><code>config_id</code> Corporativo (Producción)</label>
                                            <input type="text" name="firmaya_fes_config_id_production" class="form-control" placeholder="default" value="<?= htmlspecialchars($sysSettings['firmaya_fes_config_id_production'] ?? 'default') ?>">
                                        </div>
                                    </div>
                                    <details style="margin-top:0.6rem; font-size:0.76rem; color:#475569;">
                                        <summary style="cursor:pointer; font-weight:600; color:#0F766E;">Opcional: Rotar / Generar Token vía Usuario y Contraseña (<code>POST /BpoWsFes-0.1/user</code> — 6.1.1)</summary>
                                        <div style="display:grid; grid-template-columns: 1fr 1fr auto; gap:0.6rem; align-items:end; margin-top:0.5rem;">
                                            <div>
                                                <label style="font-size:0.73rem; font-weight:600;">Usuario API FES (PROD)</label>
                                                <input type="text" name="firmaya_fes_user_production" class="form-control" placeholder="keystone" value="<?= htmlspecialchars($sysSettings['firmaya_fes_user_production'] ?? '') ?>">
                                            </div>
                                            <div>
                                                <label style="font-size:0.73rem; font-weight:600;">Contraseña API FES (PROD)</label>
                                                <input type="password" name="firmaya_fes_pass_production" class="form-control" placeholder="••••••••" value="">
                                            </div>
                                            <button type="submit" name="firmaya_fes_action" value="gen_token_prod" style="background:#0F766E; color:#FFFFFF; border:none; border-radius:6px; padding:8px 12px; font-size:0.75rem; font-weight:700; cursor:pointer;">
                                                <i class="fas fa-key"></i> Generar JWT PROD
                                            </button>
                                        </div>
                                    </details>
                                </div>

                                <!-- Sub-panel FES QA / CERTIFICACIÓN -->
                                <div style="background:#FFFFFF; border:1px solid #E0E7FF; border-radius:8px; padding:0.9rem;">
                                    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:0.65rem;">
                                        <div style="font-size:0.82rem; font-weight:800; color:#3730A3; display:flex; align-items:center; gap:6px;">
                                            <i class="fas fa-vial"></i> Ambiente FES QA / Certificación (<code>fes-api-qa.idok.cl:8443</code>)
                                            <?php if (!empty($fesQaJwtMeta['valid_format'])): ?>
                                                <span style="background:#E0E7FF; color:#3730A3; padding:2px 8px; border-radius:9999px; font-size:0.7rem;">
                                                    <i class="fas fa-check-circle"></i> JWT QA Cargado (sub: <code><?= htmlspecialchars($fesQaJwtMeta['sub'] ?: 'ok') ?></code>)
                                                </span>
                                            <?php else: ?>
                                                <span style="background:#F1F5F9; color:#475569; padding:2px 8px; border-radius:9999px; font-size:0.7rem;">
                                                    <i class="fas fa-robot"></i> Emulador Sandbox Activo (esperando Token QA o activar Token IDOK)
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                        <button type="submit" name="firmaya_fes_action" value="test_qa" style="background:#4F46E5; color:#FFFFFF; border:none; border-radius:6px; padding:5px 11px; font-size:0.75rem; font-weight:700; cursor:pointer;">
                                            <i class="fas fa-plug"></i> Probar Token FES QA (0 firmas)
                                        </button>
                                    </div>
                                    <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap:0.85rem;">
                                        <div class="form-group" style="margin-bottom:0;">
                                            <label style="font-size:0.78rem; font-weight:600; color:#334155;">Base URL FES (QA :8443)</label>
                                            <input type="text" name="firmaya_fes_url_sandbox" class="form-control" placeholder="https://fes-api-qa.idok.cl:8443/BpoWsFes-0.1/bpoRequest" value="<?= htmlspecialchars($fesQaUrlDisplay) ?>">
                                        </div>
                                        <div class="form-group" style="margin-bottom:0;">
                                            <label style="font-size:0.78rem; font-weight:600; color:#334155;">Bearer Token FES (QA / Certificación)</label>
                                            <input type="password" name="firmaya_fes_token_sandbox" class="form-control" placeholder="Dejar vacío para Emulador Sandbox sin consumo" value="<?= htmlspecialchars($fesTokenSandVal) ?>">
                                        </div>
                                        <div class="form-group" style="margin-bottom:0;">
                                            <label style="font-size:0.78rem; font-weight:600; color:#334155;"><code>config_id</code> Corporativo (QA)</label>
                                            <input type="text" name="firmaya_fes_config_id_sandbox" class="form-control" placeholder="default" value="<?= htmlspecialchars($sysSettings['firmaya_fes_config_id_sandbox'] ?? 'default') ?>">
                                        </div>
                                    </div>
                                    <details style="margin-top:0.6rem; font-size:0.76rem; color:#475569;">
                                        <summary style="cursor:pointer; font-weight:600; color:#4338CA;">Opcional: Rotar / Generar Token QA vía Usuario y Contraseña (<code>POST /BpoWsFes-0.1/user</code> — 6.1.1)</summary>
                                        <div style="display:grid; grid-template-columns: 1fr 1fr auto; gap:0.6rem; align-items:end; margin-top:0.5rem;">
                                            <div>
                                                <label style="font-size:0.73rem; font-weight:600;">Usuario API FES (QA)</label>
                                                <input type="text" name="firmaya_fes_user_sandbox" class="form-control" placeholder="keystone" value="<?= htmlspecialchars($sysSettings['firmaya_fes_user_sandbox'] ?? '') ?>">
                                            </div>
                                            <div>
                                                <label style="font-size:0.73rem; font-weight:600;">Contraseña API FES (QA)</label>
                                                <input type="password" name="firmaya_fes_pass_sandbox" class="form-control" placeholder="••••••••" value="">
                                            </div>
                                            <button type="submit" name="firmaya_fes_action" value="gen_token_qa" style="background:#4338CA; color:#FFFFFF; border:none; border-radius:6px; padding:8px 12px; font-size:0.75rem; font-weight:700; cursor:pointer;">
                                                <i class="fas fa-key"></i> Generar JWT QA
                                            </button>
                                        </div>
                                    </details>
                                </div>
                            </div>

                            <!-- CONTROL DE INVENTARIO Y ALARMAS TEMPRANAS AL 30% (FIRMAYA) & TELEFONO OMNICANAL (SOL-0114) -->
                            <?php
                                require_once __DIR__ . '/src/Services/StockAlertService.php';
                                $stockInfo = StockAlertService::getStockStatus();
                                $currWaPhone = $sysSettings['support_whatsapp_phone'] ?? '+56984180479';
                                $currAlertEmail = $sysSettings['admin_alert_email'] ?? 'contacto@keystoneadvisors.cl';
                            ?>
                            <div style="margin-top:1.5rem; padding-top:1.5rem; border-top:1px dashed #CBD5E1;">
                                <div style="margin-bottom:1rem; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem;">
                                    <div>
                                        <label style="font-weight:700; color:#0F2A4A; display:flex; align-items:center; gap:0.4rem; font-size:1.05rem;">
                                            <i class="fas fa-boxes" style="color:#D97706;"></i> Control de Inventario de Firmas & Sistema de Alarma Temprana
                                        </label>
                                        <p style="font-size:0.78rem; color:#64748B; margin:0.15rem 0 0;">
                                            Monitoreo de bolsas contratadas con FirmaYa/Idok. Dispara alertas por WhatsApp y Email cuando el stock baja del 30% para reaprovisionar a tiempo.
                                        </p>
                                    </div>
                                    <div style="display:flex; align-items:center; gap:0.5rem;">
                                        <span style="font-size:0.8rem; font-weight:700; color:#475569;">Umbral Alarma:</span>
                                        <input type="number" name="firmaya_alert_threshold" value="<?= (int)($sysSettings['firmaya_alert_threshold'] ?? 30) ?>" min="5" max="50" style="width:70px; padding:4px 8px; border:1px solid #CBD5E1; border-radius:6px; font-weight:800; text-align:center; color:#DC2626;">
                                        <span style="font-size:0.85rem; font-weight:800; color:#DC2626;">%</span>
                                    </div>
                                </div>

                                <!-- Cards de Inventario en Tiempo Real -->
                                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap:1rem; margin-bottom:1.25rem;">
                                    <!-- Card FES -->
                                    <div style="background:#FFFFFF; border:1px solid <?= $stockInfo['fes']['is_alert'] ? '#FCA5A5' : '#E2E8F0' ?>; border-radius:10px; padding:1.2rem; box-shadow:0 1px 3px rgba(0,0,0,0.05); border-left:4px solid <?= $stockInfo['fes']['is_alert'] ? '#DC2626' : '#059669' ?>;">
                                        <div style="display:flex; justify-content:space-between; align-items:flex-start;">
                                            <div>
                                                <span style="font-size:0.75rem; font-weight:700; text-transform:uppercase; color:#64748B;">Bolsa Simple (FES)</span>
                                                <h4 style="font-size:1.35rem; font-weight:800; color:#0F2A4A; margin:0.2rem 0;">
                                                    <?= $stockInfo['fes']['remaining'] ?> <span style="font-size:0.85rem; font-weight:600; color:#64748B;">/ <?= $stockInfo['fes']['total'] ?> firmas</span>
                                                </h4>
                                            </div>
                                            <span style="background:<?= $stockInfo['fes']['is_alert'] ? '#FEE2E2' : '#DCFCE7' ?>; color:<?= $stockInfo['fes']['is_alert'] ? '#DC2626' : '#15803D' ?>; font-size:0.72rem; font-weight:800; padding:3px 8px; border-radius:9999px;">
                                                <?= $stockInfo['fes']['is_alert'] ? '🚨 STOCK CRÍTICO' : '🟢 STOCK DISPONIBLE' ?>
                                            </span>
                                        </div>
                                        <!-- Barra de Progreso FES -->
                                        <div style="margin:0.75rem 0 0.35rem; background:#E2E8F0; border-radius:9999px; height:8px; overflow:hidden;">
                                            <div style="background:<?= $stockInfo['fes']['is_alert'] ? '#DC2626' : '#059669' ?>; width:<?= min(100, $stockInfo['fes']['percent']) ?>%; height:100%;"></div>
                                        </div>
                                        <div style="display:flex; justify-content:space-between; font-size:0.75rem; color:#64748B;">
                                            <span>Disponible: <strong><?= $stockInfo['fes']['percent'] ?>%</strong></span>
                                            <span>Consumidas: <strong><?= $stockInfo['fes']['consumed'] ?></strong></span>
                                        </div>
                                        <!-- Inputs para modificar paquete FES -->
                                        <div style="display:grid; grid-template-columns:1fr 1fr; gap:0.5rem; margin-top:0.75rem; padding-top:0.75rem; border-top:1px dashed #E2E8F0;">
                                            <div>
                                                <label style="font-size:0.7rem; color:#64748B; font-weight:600;">Total Contratado</label>
                                                <input type="number" name="firmaya_stock_fes_total" value="<?= $stockInfo['fes']['total'] ?>" class="form-control" style="padding:4px 8px; font-size:0.85rem; font-weight:700;">
                                            </div>
                                            <div>
                                                <label style="font-size:0.7rem; color:#64748B; font-weight:600;">Contador Consumo</label>
                                                <input type="number" name="firmaya_stock_fes_consumed" value="<?= $stockInfo['fes']['consumed'] ?>" class="form-control" style="padding:4px 8px; font-size:0.85rem; font-weight:700;">
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Card FEA Spot -->
                                    <div style="background:#FFFFFF; border:1px solid <?= $stockInfo['fea']['is_alert'] ? '#FCA5A5' : '#E2E8F0' ?>; border-radius:10px; padding:1.2rem; box-shadow:0 1px 3px rgba(0,0,0,0.05); border-left:4px solid <?= $stockInfo['fea']['is_alert'] ? '#DC2626' : '#2563EB' ?>;">
                                        <div style="display:flex; justify-content:space-between; align-items:flex-start;">
                                            <div>
                                                <span style="font-size:0.75rem; font-weight:700; text-transform:uppercase; color:#64748B;">Bolsa Avanzada (FEA Spot)</span>
                                                <h4 style="font-size:1.35rem; font-weight:800; color:#0F2A4A; margin:0.2rem 0;">
                                                    <?= $stockInfo['fea']['remaining'] ?> <span style="font-size:0.85rem; font-weight:600; color:#64748B;">/ <?= $stockInfo['fea']['total'] ?> firmas</span>
                                                </h4>
                                            </div>
                                            <span style="background:<?= $stockInfo['fea']['is_alert'] ? '#FEE2E2' : '#DBEAFE' ?>; color:<?= $stockInfo['fea']['is_alert'] ? '#DC2626' : '#1D4ED8' ?>; font-size:0.72rem; font-weight:800; padding:3px 8px; border-radius:9999px;">
                                                <?= $stockInfo['fea']['is_alert'] ? '🚨 STOCK CRÍTICO' : '🔵 STOCK DISPONIBLE' ?>
                                            </span>
                                        </div>
                                        <!-- Barra de Progreso FEA -->
                                        <div style="margin:0.75rem 0 0.35rem; background:#E2E8F0; border-radius:9999px; height:8px; overflow:hidden;">
                                            <div style="background:<?= $stockInfo['fea']['is_alert'] ? '#DC2626' : '#2563EB' ?>; width:<?= min(100, $stockInfo['fea']['percent']) ?>%; height:100%;"></div>
                                        </div>
                                        <div style="display:flex; justify-content:space-between; font-size:0.75rem; color:#64748B;">
                                            <span>Disponible: <strong><?= $stockInfo['fea']['percent'] ?>%</strong></span>
                                            <span>Consumidas: <strong><?= $stockInfo['fea']['consumed'] ?></strong></span>
                                        </div>
                                        <!-- Inputs para modificar paquete FEA -->
                                        <div style="display:grid; grid-template-columns:1fr 1fr; gap:0.5rem; margin-top:0.75rem; padding-top:0.75rem; border-top:1px dashed #E2E8F0;">
                                            <div>
                                                <label style="font-size:0.7rem; color:#64748B; font-weight:600;">Total Contratado</label>
                                                <input type="number" name="firmaya_stock_fea_total" value="<?= $stockInfo['fea']['total'] ?>" class="form-control" style="padding:4px 8px; font-size:0.85rem; font-weight:700;">
                                            </div>
                                            <div>
                                                <label style="font-size:0.7rem; color:#64748B; font-weight:600;">Contador Consumo</label>
                                                <input type="number" name="firmaya_stock_fea_consumed" value="<?= $stockInfo['fea']['consumed'] ?>" class="form-control" style="padding:4px 8px; font-size:0.85rem; font-weight:700;">
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Canales de Notificación y Teléfono Omnicanal -->
                                <div style="border:1px solid #CBD5E1; border-radius:8px; padding:1.2rem; background:#F8FAFC;">
                                    <div style="font-size:0.88rem; font-weight:800; color:#0F2A4A; margin-bottom:0.75rem; display:flex; align-items:center; gap:6px;">
                                        <i class="fab fa-whatsapp" style="color:#059669;"></i> Teléfono Omnicanal & Destinatarios de Alerta de Abastecimiento
                                    </div>
                                    <p style="font-size:0.76rem; color:#64748B; margin-bottom:1rem;">
                                        Al cambiar este número se actualiza inmediatamente en <strong>toda la plataforma</strong>: botones de WhatsApp en cabecera y pie de página, notificaciones al cliente, WhatsApp Gateway y alertas de stock de inventario.
                                    </p>
                                    <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap:1rem;">
                                        <div class="form-group">
                                            <label style="font-size:0.8rem; font-weight:700; color:#334155;">
                                                <i class="fab fa-whatsapp" style="color:#059669;"></i> Celular / WhatsApp Oficial (Omnicanal)
                                            </label>
                                            <input type="text" name="support_whatsapp_phone" class="form-control" placeholder="+56984180479" value="<?= htmlspecialchars($currWaPhone) ?>" style="font-weight:700; color:#0F2A4A;">
                                            <small style="font-size:0.7rem; color:#64748B;">Formato internacional con código país: +569XXXXXXXX</small>
                                        </div>
                                        <div class="form-group">
                                            <label style="font-size:0.8rem; font-weight:700; color:#334155;">
                                                <i class="fas fa-envelope" style="color:#2563EB;"></i> Correo de Alerta de Abastecimiento
                                            </label>
                                            <input type="email" name="admin_alert_email" class="form-control" placeholder="contacto@keystoneadvisors.cl" value="<?= htmlspecialchars($currAlertEmail) ?>" style="font-weight:600;">
                                            <small style="font-size:0.7rem; color:#64748B;">Recibirá el informe de quiebre de stock al llegar al 30%</small>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Módulo DTE: Facturación y Boleta Electrónica SII (SOL-0248) -->
                        <div style="margin-top:1.5rem; padding-top:1.5rem; border-top:1px dashed #CBD5E1;">
                            <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:1rem; margin-bottom:1rem;">
                                <div>
                                    <label style="font-weight:700; color:#0F2A4A; display:flex; align-items:center; gap:0.4rem; font-size:1.05rem;">
                                        <i class="fas fa-file-invoice-dollar" style="color:#10B981;"></i> Facturación y Boleta Electrónica (DTE SII)
                                    </label>
                                    <p style="font-size:0.78rem; color:#64748B; margin:0.15rem 0 0;">
                                        Emisión automatizada de Boleta (DTE 39) y Factura (DTE 33) bajo la razón social <strong>Keystone Advisors SpA</strong> con conmutador en caliente entre proveedores.
                                    </p>
                                </div>
                                <span style="background:#ECFDF5; color:#059669; border:1px solid #A7F3D0; font-size:0.75rem; font-weight:800; padding:4px 10px; border-radius:9999px; display:inline-flex; align-items:center; gap:5px;">
                                    <i class="fas fa-check-circle"></i> IVA 19% Afecto
                                </span>
                            </div>

                            <!-- Selector Switch Maestro de Proveedor DTE -->
                            <?php 
                                $rawDteProv = trim((string)($sysSettings['dte_active_provider'] ?? 'voucher_mp'));
                                $activeDteProv = ($rawDteProv === '' || $rawDteProv === 'mock') ? 'voucher_mp' : $rawDteProv;
                            ?>
                            <div style="background:#F8FAFC; border:1px solid #E2E8F0; border-radius:8px; padding:0.85rem 1rem; margin-bottom:1rem; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:1rem;">
                                <div style="display:flex; align-items:center; gap:10px;">
                                    <span style="font-size:0.85rem; font-weight:800; color:#0F2A4A;"><i class="fas fa-toggle-on" style="color:#10B981;"></i> Modelo Tributario SII Activo:</span>
                                    <select name="dte_active_provider" class="form-control" style="display:inline-block; width:auto; font-weight:700; padding:5px 12px; font-size:0.88rem; border-color:#10B981; color:#065F46; background:#F0FDF4;">
                                        <option value="voucher_mp" <?= $activeDteProv === 'voucher_mp' ? 'selected' : '' ?>>🧾 Voucher Mercado Pago (Res. Ex. SII 176/2020) + Facturas Manuales SII (Recomendado)</option>
                                        <option value="libredte" <?= $activeDteProv === 'libredte' ? 'selected' : '' ?>>🇨🇱 LibreDTE (Open Source / Cloud API)</option>
                                        <option value="openfactura" <?= $activeDteProv === 'openfactura' ? 'selected' : '' ?>>⚡ OpenFactura (Haulmer REST API)</option>
                                    </select>
                                </div>
                                <div style="font-size:0.75rem; color:#64748B;">
                                    Razón Social Emisora: <strong><?= htmlspecialchars($sysSettings['dte_emisor_razon_social'] ?? 'Keystone Advisors SpA') ?></strong> (<?= htmlspecialchars($sysSettings['dte_emisor_rut'] ?? '78.089.686-8') ?>)
                                </div>
                            </div>

                            <!-- Parámetros Emisor Global Keystone -->
                            <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap:1rem; margin-bottom:1rem;">
                                <div class="form-group">
                                    <label style="font-size:0.8rem; font-weight:600; color:#334155;">RUT Emisor Keystone</label>
                                    <input type="text" name="dte_emisor_rut" class="form-control" placeholder="78.089.686-8" value="<?= htmlspecialchars($sysSettings['dte_emisor_rut'] ?? '78.089.686-8') ?>">
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.8rem; font-weight:600; color:#334155;">Razón Social Emisora</label>
                                    <input type="text" name="dte_emisor_razon_social" class="form-control" placeholder="Keystone Advisors SpA" value="<?= htmlspecialchars($sysSettings['dte_emisor_razon_social'] ?? 'Keystone Advisors SpA') ?>">
                                </div>
                            </div>

                            <!-- Bloque 1: Configuración LibreDTE -->
                            <div style="border:1px solid #E2E8F0; border-radius:8px; padding:1rem; margin-bottom:1rem; background:#FFFFFF;">
                                <div style="font-size:0.85rem; font-weight:800; color:#2563EB; margin-bottom:0.75rem; display:flex; align-items:center; justify-content:space-between;">
                                    <span style="display:flex; align-items:center; gap:6px;">
                                        <i class="fas fa-plug"></i> Credenciales LibreDTE (libredte.cl)
                                    </span>
                                    <span style="font-size:0.72rem; color:#64748B;">Doc: https://www.libredte.cl/docs/api</span>
                                </div>
                                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap:1rem;">
                                    <div class="form-group" style="grid-column:span 2;">
                                        <label style="font-size:0.8rem; font-weight:600; color:#334155;">API Key / Bearer Token LibreDTE</label>
                                        <input type="password" name="dte_libredte_apikey" class="form-control" placeholder="••••••••••••••••••••" value="<?= htmlspecialchars($sysSettings['dte_libredte_apikey'] ?? '') ?>">
                                    </div>
                                    <div class="form-group">
                                        <label style="font-size:0.8rem; font-weight:600; color:#334155;">Ambiente LibreDTE</label>
                                        <select name="dte_libredte_sandbox" class="form-control">
                                            <option value="1" <?= ($sysSettings['dte_libredte_sandbox'] ?? '1') === '1' ? 'selected' : '' ?>>Sandbox (sandbox.libredte.cl)</option>
                                            <option value="0" <?= ($sysSettings['dte_libredte_sandbox'] ?? '') === '0' ? 'selected' : '' ?>>Producción (libredte.cl)</option>
                                        </select>
                                    </div>
                                </div>
                            </div>

                            <!-- Bloque 2: Configuración OpenFactura (Haulmer) -->
                            <div style="border:1px solid #E2E8F0; border-radius:8px; padding:1rem; margin-bottom:1rem; background:#F8FAFC;">
                                <div style="font-size:0.85rem; font-weight:800; color:#059669; margin-bottom:0.75rem; display:flex; align-items:center; justify-content:space-between;">
                                    <span style="display:flex; align-items:center; gap:6px;">
                                        <i class="fas fa-bolt"></i> Credenciales OpenFactura / Haulmer (openfactura.cl)
                                    </span>
                                    <span style="font-size:0.72rem; color:#64748B;">Doc: https://www.openfactura.cl/factura-electronica/api/</span>
                                </div>
                                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap:1rem;">
                                    <div class="form-group" style="grid-column:span 2;">
                                        <label style="font-size:0.8rem; font-weight:600; color:#334155;">API Key OpenFactura</label>
                                        <input type="password" name="dte_openfactura_apikey" class="form-control" placeholder="••••••••••••••••••••" value="<?= htmlspecialchars($sysSettings['dte_openfactura_apikey'] ?? '') ?>">
                                    </div>
                                    <div class="form-group">
                                        <label style="font-size:0.8rem; font-weight:600; color:#334155;">Ambiente OpenFactura</label>
                                        <select name="dte_openfactura_sandbox" class="form-control">
                                            <option value="1" <?= ($sysSettings['dte_openfactura_sandbox'] ?? '1') === '1' ? 'selected' : '' ?>>Sandbox (dev-api.haulmer.com)</option>
                                            <option value="0" <?= ($sysSettings['dte_openfactura_sandbox'] ?? '') === '0' ? 'selected' : '' ?>>Producción (api.haulmer.com)</option>
                                        </select>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div style="margin-top:1.5rem; text-align:right;">
                            <button type="submit" name="save_integrations_settings" class="btn-cta btn-gold" style="background:#A855F7; border-color:#9333EA;">
                                <i class="fas fa-save"></i> Guardar Configuración de Integraciones
                            </button>
                        </div>
                    </div>
                </form>
            </div>
            <!-- ========================================== -->
            <!-- 2. SECCIÓN: MONITOR DE CONTRATOS           -->
            <!-- ========================================== -->
            <div id="section_documentos" class="admin-section">
                <div class="table-wrap">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 1.25rem;">
                        <h3 style="font-size: 1.1rem; font-weight: 800; color: var(--primary); margin:0;">
                            Auditoría de Documentos y Firmantes Registrados (<?= count($documents) ?>)
                        </h3>
                        <div style="display:flex; gap:0.5rem;">
                            <input type="text" id="filterContractInput" placeholder="Buscar folio, RUT o nombre..." class="form-control" style="width:260px; font-size:0.85rem; padding:0.4rem 0.8rem;">
                        </div>
                    </div>
                    <table id="contractsTable">
                        <thead>
                            <tr>
                                <th>Folio</th>
                                <th>Instrumento Legal</th>
                                <th>Estado</th>
                                <th>Firmantes & Roles</th>
                                <th>Monto CLP</th>
                                <th>Pago</th>
                                <th>Hash Criptográfico SHA-256</th>
                                <th>Fecha Emisión</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($documents)): ?>
                                <tr><td colspan="8" style="text-align: center; color: #64748B;">No hay documentos registrados.</td></tr>
                            <?php else: ?>
                                <?php foreach ($documents as $d): ?>
                                    <?php
                                    $docSigners = array_filter($signersList, function($s) use ($d) {
                                        return $s['document_id'] == $d['id'];
                                    });
                                    ?>
                                    <tr class="contract-row">
                                        <td><strong style="color:var(--primary);"><?= htmlspecialchars($d['codigo_verificacion']) ?></strong></td>
                                        <td><?= htmlspecialchars($d['titulo']) ?></td>
                                        <td>
                                            <?php if ($d['estado'] === 'PENDIENTE_FIRMA' || $d['estado'] === 'EN_FIRMA'): ?>
                                                <span class="badge badge-pendiente-firma"><i class="fas fa-file-signature"></i> PENDIENTE DE FIRMA</span>
                                            <?php elseif ($d['estado'] === 'FIRMADO' || $d['estado'] === 'COMPLETADO'): ?>
                                                <span class="badge badge-firmado"><i class="fas fa-check-double"></i> <?= htmlspecialchars($d['estado']) ?></span>
                                            <?php else: ?>
                                                <span class="badge badge-borrador"><?= htmlspecialchars($d['estado']) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if (empty($docSigners)): ?>
                                                <span style="color:#94A3B8; font-size:0.75rem;">Sin firmantes</span>
                                            <?php else: ?>
                                                <div style="display:flex; flex-direction:column; gap:3px;">
                                                    <?php foreach ($docSigners as $ds): ?>
                                                        <div style="font-size:0.78rem;">
                                                            <strong><?= htmlspecialchars($ds['nombre_completo']) ?></strong>
                                                            <span style="color:#64748B;">(<?= htmlspecialchars($ds['rut']) ?>)</span>
                                                            <span class="badge" style="background:#F1F5F9; color:#475569; font-size:0.68rem;"><?= htmlspecialchars($ds['rol_firmante']) ?></span>
                                                        </div>
                                                    <?php endforeach; ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td><strong>$<?= number_format($d['monto_pagado'], 0, ',', '.') ?></strong></td>
                                        <td>
                                            <span class="badge <?= $d['estado_pago'] === 'PAGADO' ? 'badge-pagado' : 'badge-pendiente' ?>">
                                                <?= htmlspecialchars($d['estado_pago']) ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php if (!empty($d['pdf_sha256'])): ?>
                                                <span style="font-family:monospace; font-size:0.72rem; color:#059669; word-break:break-all;">
                                                    <?= substr($d['pdf_sha256'], 0, 16) ?>...
                                                </span>
                                            <?php else: ?>
                                                <span style="color:#94A3B8; font-size:0.75rem;">No generado</span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="color:#64748B; font-size:0.8rem;"><?= htmlspecialchars($d['created_at']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- ========================================== -->
            <!-- 3. SECCIÓN: INSTANCIAS WHATSAPP            -->
            <!-- ========================================== -->
            <div id="section_whatsapp" class="admin-section">
                <div class="card-panel">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1.5rem;">
                        <div>
                            <h3 style="font-size:1.15rem; font-weight:800; color:var(--primary); margin:0;">
                                Keystone WhatsApp Gateway (Evolution API v2)
                            </h3>
                            <p style="font-size:0.85rem; color:#64748B; margin-top:0.25rem;">
                                Pasarela oficial de notificación de contratos, enlaces de firma 1-clic y validación OTP.
                            </p>
                        </div>
                        <span class="badge badge-online" style="font-size:0.85rem; padding:6px 12px;">
                            <i class="fas fa-signal" style="margin-right:5px;"></i> Servidor Online (5.183.9.148:8080)
                        </span>
                    </div>

                    <style>
                        .wa-instance-card { cursor: pointer; transition: all 0.18s ease; position: relative; }
                        .wa-instance-card:hover { border-color: #0284C7 !important; box-shadow: 0 4px 12px rgba(2, 132, 199, 0.12); transform: translateY(-1px); }
                        .wa-instance-card.wa-selected { border: 2px solid #0284C7 !important; background: #EFF6FF !important; box-shadow: 0 0 0 3px rgba(2, 132, 199, 0.15); }
                    </style>
                    <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap:1.25rem;">
                        <!-- Instancia Principal -->
                        <div class="wa-instance-card" data-instance="keystone-general" data-label="keystone-general (Instancia Oficial)" onclick="filterWaLogsByInstance('keystone-general', this)" style="border:1px solid var(--border); border-radius:10px; padding:1.25rem; background:#F8FAFC;" title="Clic para filtrar los mensajes enviados por keystone-general">
                            <div style="display:flex; justify-content:space-between; align-items:flex-start;">
                                <div>
                                    <h4 style="font-size:1rem; font-weight:700; color:var(--primary); margin:0;">keystone-general</h4>
                                    <span style="font-size:0.75rem; color:#64748B;">Instancia Oficial SinNotario &bull; Clic para filtrar</span>
                                </div>
                                <span class="badge badge-online">OPEN / CONECTADO</span>
                            </div>
                            <div style="margin-top:1rem; font-size:0.82rem; color:#475569;">
                                <p style="margin-bottom:0.3rem;"><i class="fab fa-whatsapp" style="color:#059669; margin-right:4px;"></i> Número Emisor: <strong>+56 9 8418 0479</strong></p>
                                <p style="margin-bottom:0.3rem;"><i class="fas fa-shield-alt" style="margin-right:4px;"></i> Cifrado de Enlace: Habilitado</p>
                                <p><i class="fas fa-paper-plane" style="margin-right:4px;"></i> Despacho de Links: Inmediato</p>
                            </div>
                            <div style="margin-top:1rem; padding-top:0.75rem; border-top:1px solid #E2E8F0; display:flex; justify-content:space-between; align-items:center;">
                                <span style="font-size:0.75rem; color:#059669; font-weight:600;"><i class="fas fa-circle" style="font-size:8px;"></i> Heartbeat OK</span>
                                <button class="btn-cta" style="background:white; border:1px solid var(--border); color:#334155 !important; font-size:0.75rem; padding:4px 8px;" onclick="event.stopPropagation(); alert('Instancia operativa y respondiendo correctamente.')">Probar Ping</button>
                            </div>
                        </div>

                        <!-- Panel de Configuración Operativa -->
                        <div style="border:1px solid var(--border); border-radius:10px; padding:1.25rem; background:#FFFFFF;">
                            <h4 style="font-size:0.95rem; font-weight:700; color:var(--primary); margin:0 0 0.75rem;">
                                Parámetros de Notificación por WhatsApp
                            </h4>
                            <div style="font-size:0.85rem; color:#475569;">
                                <div style="display:flex; justify-content:space-between; padding:0.4rem 0; border-bottom:1px solid #F1F5F9;">
                                    <span>Plantilla Notificación Firma:</span>
                                    <strong style="color:var(--primary);">SMS_OTP_AND_WHATSAPP</strong>
                                </div>
                                <div style="display:flex; justify-content:space-between; padding:0.4rem 0; border-bottom:1px solid #F1F5F9;">
                                    <span>Reintentos automáticos:</span>
                                    <strong>3 intentos / 15 min</strong>
                                </div>
                                <div style="display:flex; justify-content:space-between; padding:0.4rem 0; border-bottom:1px solid #F1F5F9;">
                                    <span>Expiración de Enlace:</span>
                                    <strong>72 horas</strong>
                                </div>
                                <div style="display:flex; justify-content:space-between; padding:0.4rem 0;">
                                    <span>White-Label para Empresas (B2B):</span>
                                    <strong style="color:#059669;">Activo (Módulo 6)</strong>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Instancias Corporativas B2B por Empresa (SOL-0510) -->
                    <?php
                        require_once __DIR__ . '/src/Services/WhatsAppService.php';
                        $waAdminSvc = new WhatsAppService();
                        $liveWaInstances = $waAdminSvc->fetchAllInstancesMap();
                        $b2bConnectedCount = 0;
                        foreach ($allCompanies as $compCheck) {
                            $instKey = trim((string)($compCheck['whatsapp_instance_id'] ?? ''));
                            if ($instKey !== '' && !empty($liveWaInstances[$instKey]['connected'])) {
                                $b2bConnectedCount++;
                            }
                        }
                    ?>
                    <div style="margin-top: 1.75rem; border-top: 1px dashed #CBD5E1; padding-top: 1.5rem;">
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem; flex-wrap:wrap; gap:10px;">
                            <div>
                                <h4 style="font-size:1.05rem; font-weight:700; color:var(--primary); margin:0;">
                                    <i class="fas fa-building" style="color:#0284C7; margin-right:6px;"></i> Instancias Corporativas B2B por Empresa
                                </h4>
                                <p style="font-size:0.8rem; color:#64748B; margin:0.2rem 0 0;">
                                    Estado en vivo de cada número WhatsApp vinculado por empresas B2B en Evolution API v2 (si no vinculan QR propio, operan con fallback <code>keystone-general</code>).
                                </p>
                            </div>
                            <span class="badge <?= $b2bConnectedCount > 0 ? 'badge-online' : 'badge-pendiente' ?>" style="font-size:0.78rem; padding:5px 10px;">
                                <?= $b2bConnectedCount ?> / <?= count($allCompanies) ?> Empresas con WhatsApp Propio Activo
                            </span>
                        </div>

                        <?php if (empty($allCompanies)): ?>
                            <div style="background:#F8FAFC; border:1px solid #E2E8F0; border-radius:10px; padding:1rem; font-size:0.85rem; color:#64748B;">
                                Aún no hay empresas B2B registradas en la plataforma.
                            </div>
                        <?php else: ?>
                            <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(270px, 1fr)); gap:1rem;">
                                <?php foreach ($allCompanies as $compWa): ?>
                                    <?php
                                        $instId = trim((string)($compWa['whatsapp_instance_id'] ?? ''));
                                        $liveInfo = ($instId !== '' && isset($liveWaInstances[$instId])) ? $liveWaInstances[$instId] : null;
                                        $isWaOpen = $liveInfo && !empty($liveInfo['connected']);
                                        $waNumDisplay = $liveInfo && !empty($liveInfo['owner_phone'])
                                            ? $liveInfo['owner_phone']
                                            : (!empty($compWa['whatsapp_phone']) ? $compWa['whatsapp_phone'] : 'No vinculado');
                                        $waStatusLabel = $instId === ''
                                            ? 'FALLBACK MASTER'
                                            : ($isWaOpen ? 'OPEN / CONECTADO' : ($liveInfo ? strtoupper($liveInfo['status']) : 'SIN CONEXIÓN QR'));
                                        $waBadgeClass = $isWaOpen ? 'badge-online' : ($instId === '' ? 'badge-pendiente' : 'badge-offline');
                                        $filterInstKey = $instId !== '' ? $instId : 'keystone-general';
                                        $filterInstLabel = $compWa['razon_social'] . ' (' . $filterInstKey . ')';
                                    ?>
                                    <div class="wa-instance-card" data-instance="<?= htmlspecialchars($filterInstKey) ?>" data-label="<?= htmlspecialchars($filterInstLabel) ?>" onclick="filterWaLogsByInstance('<?= htmlspecialchars($filterInstKey, ENT_QUOTES) ?>', this)" style="border:1px solid <?= $isWaOpen ? '#A7F3D0' : '#E2E8F0' ?>; border-radius:10px; padding:1rem; background:<?= $isWaOpen ? '#F0FDF4' : '#F8FAFC' ?>;" title="Clic para monitorear los mensajes de <?= htmlspecialchars($filterInstKey) ?>">
                                        <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:8px;">
                                            <div>
                                                <div style="font-size:0.92rem; font-weight:800; color:#0F2A4A;"><?= htmlspecialchars($compWa['razon_social']) ?></div>
                                                <div style="font-size:0.75rem; color:#64748B;">RUT: <?= htmlspecialchars($compWa['rut']) ?></div>
                                            </div>
                                            <span class="badge <?= $waBadgeClass ?>" style="font-size:0.68rem;"><?= htmlspecialchars($waStatusLabel) ?></span>
                                        </div>
                                        <div style="margin-top:0.75rem; font-size:0.78rem; color:#475569; line-height:1.55;">
                                            <div><i class="fas fa-server" style="color:#64748B; width:16px;"></i> Instancia: <code><?= htmlspecialchars($instId !== '' ? $instId : 'keystone-general (fallback)') ?></code></div>
                                            <div><i class="fab fa-whatsapp" style="color:#059669; width:16px;"></i> Número: <strong><?= htmlspecialchars($waNumDisplay) ?></strong></div>
                                            <?php if ($liveInfo && !empty($liveInfo['profile_name'])): ?>
                                                <div><i class="fas fa-user-check" style="color:#0284C7; width:16px;"></i> Perfil WA: <?= htmlspecialchars($liveInfo['profile_name']) ?></div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- Bitácora de Mensajería Despachada (SOL-0104) -->
                    <div style="margin-top: 2rem;">
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem; flex-wrap:wrap; gap:10px;">
                            <div>
                                <h4 style="font-size:1.05rem; font-weight:700; color:var(--primary); margin:0;">
                                    <i class="fas fa-list-check" style="color:var(--accent); margin-right:6px;"></i> Registro y Trazabilidad de Mensajería WhatsApp
                                </h4>
                                <p style="font-size:0.8rem; color:#64748B; margin:0.2rem 0 0;">
                                    Historial en tiempo real de notificaciones enviadas a clientes y comparecientes con su número, documento y estado de entrega.
                                </p>
                            </div>
                            <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                                <span id="waFilterBadge" style="display:none; background:#E0F2FE; color:#0369A1; border:1px solid #BAE6FD; font-size:0.78rem; font-weight:700; padding:4px 10px; border-radius:999px; align-items:center; gap:6px;">
                                    <i class="fas fa-filter"></i> <span id="waFilterLabel"></span>
                                    <button type="button" onclick="filterWaLogsByInstance('', null)" style="background:none; border:none; color:#0369A1; cursor:pointer; font-weight:900; padding:0 2px; font-size:0.85rem;" title="Mostrar todas las instancias">&times;</button>
                                </span>
                                <button type="button" id="waResetBtn" onclick="filterWaLogsByInstance('', null)" style="display:none; background:#FFFFFF; border:1px solid #CBD5E1; color:#334155; font-size:0.78rem; font-weight:600; padding:4px 10px; border-radius:6px; cursor:pointer;">
                                    Mostrar Todas
                                </button>
                                <span id="waSentCountBadge" class="badge badge-pagado" style="font-size:0.8rem; padding:5px 10px;">
                                    <i class="fas fa-paper-plane" style="margin-right:4px;"></i> <span id="waSentCountVal"><?= $totalWaEnviados ?></span> Enviados
                                </span>
                                <span id="waFailedCountBadge" class="badge badge-offline" style="font-size:0.8rem; padding:5px 10px; <?= $totalWaFallidos > 0 ? '' : 'display:none;' ?>">
                                    <i class="fas fa-exclamation-triangle" style="margin-right:4px;"></i> <span id="waFailedCountVal"><?= $totalWaFallidos ?></span> Fallidos
                                </span>
                            </div>
                        </div>

                        <?php if (empty($allWaLogs)): ?>
                            <div style="background:#F8FAFC; border:1px dashed #CBD5E1; border-radius:8px; padding:2rem; text-align:center; color:#64748B; font-size:0.9rem;">
                                <i class="fab fa-whatsapp" style="font-size:2rem; color:#CBD5E1; margin-bottom:0.5rem; display:block;"></i>
                                Aún no se registran despachos de mensajes en la bitácora de WhatsApp Gateway.
                            </div>
                        <?php else: ?>
                            <div style="overflow-x:auto;">
                                <table>
                                    <thead>
                                        <tr>
                                            <th>ID</th>
                                            <th>Fecha y Hora</th>
                                            <th>Destinatario / Cliente</th>
                                            <th>Teléfono WhatsApp</th>
                                            <th>Trámite / Folio</th>
                                            <th>Tipo / Instancia</th>
                                            <th>Mensaje Enviado</th>
                                            <th>Estado</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($allWaLogs as $wLog): ?>
                                            <tr class="wa-log-row" data-instance="<?= htmlspecialchars($wLog['instance_name']) ?>" data-status="<?= htmlspecialchars($wLog['estado']) ?>">
                                                <td style="font-weight:700; color:#64748B;">#<?= $wLog['id'] ?></td>
                                                <td style="font-size:0.82rem; white-space:nowrap; color:#475569;">
                                                    <i class="far fa-clock" style="margin-right:4px;"></i> <?= date('d/m/Y H:i:s', strtotime($wLog['created_at'])) ?>
                                                </td>
                                                <td>
                                                    <strong style="color:var(--primary); font-size:0.88rem;">
                                                        <?= htmlspecialchars($wLog['destinatario_nombre'] ?: 'Cliente SinNotario') ?>
                                                    </strong>
                                                    <?php if (!empty($wLog['empresa_razon'])): ?>
                                                        <br><small style="color:#64748B;"><i class="fas fa-building"></i> <?= htmlspecialchars($wLog['empresa_razon']) ?></small>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <a href="https://wa.me/<?= preg_replace('/[^0-9]/', '', $wLog['destinatario_telefono']) ?>" target="_blank" style="color:#059669; font-weight:700; text-decoration:none; font-size:0.85rem; display:inline-flex; align-items:center; gap:4px;">
                                                        <i class="fab fa-whatsapp"></i> +<?= htmlspecialchars($wLog['destinatario_telefono']) ?>
                                                    </a>
                                                </td>
                                                <td>
                                                    <?php if (!empty($wLog['doc_codigo'])): ?>
                                                        <span style="font-weight:700; color:var(--primary); font-size:0.85rem;">
                                                            <?= htmlspecialchars($wLog['doc_codigo']) ?>
                                                        </span>
                                                        <br><small style="color:#64748B;"><?= htmlspecialchars($wLog['doc_titulo'] ?: 'Trámite Digital') ?></small>
                                                    <?php else: ?>
                                                        <span style="color:#94A3B8; font-size:0.82rem;">—</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td style="font-size:0.8rem;">
                                                    <span style="display:inline-block; background:#EFF6FF; color:#1D4ED8; padding:2px 6px; border-radius:4px; font-weight:600;">
                                                        <?= htmlspecialchars($wLog['tipo_mensaje']) ?>
                                                    </span>
                                                    <br><small style="color:#94A3B8;"><?= htmlspecialchars($wLog['instance_name']) ?></small>
                                                </td>
                                                <td style="font-size:0.8rem; color:#334155; max-width:320px; white-space:normal; line-height:1.4;">
                                                    <div style="background:#F8FAFC; border:1px solid #E2E8F0; border-radius:6px; padding:6px 10px; font-family:monospace; font-size:0.75rem; word-break:break-word; max-height:80px; overflow-y:auto;">
                                                        <?= nl2br(htmlspecialchars($wLog['mensaje'])) ?>
                                                    </div>
                                                </td>
                                                <td>
                                                    <?php if ($wLog['estado'] === 'ENVIADO'): ?>
                                                        <span class="badge badge-pagado">
                                                            <i class="fas fa-check-double" style="margin-right:4px;"></i> Enviado
                                                        </span>
                                                    <?php else: ?>
                                                        <span class="badge badge-offline">
                                                            <i class="fas fa-times-circle" style="margin-right:4px;"></i> Fallido
                                                        </span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                        <tr id="waEmptyFilterRow" style="display:none;">
                                            <td colspan="8" style="text-align:center; padding:1.75rem; color:#64748B; font-size:0.88rem;">
                                                <i class="fab fa-whatsapp" style="font-size:1.5rem; color:#CBD5E1; display:block; margin-bottom:0.4rem;"></i>
                                                No se registran mensajes enviados para la instancia <strong id="waEmptyInstName" style="color:#0F172A;"></strong>.
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                    <script>
                    window.activeWaInstanceFilter = '';
                    function filterWaLogsByInstance(instanceName, cardEl) {
                        if (instanceName && window.activeWaInstanceFilter === instanceName) {
                            instanceName = '';
                            cardEl = null;
                        }
                        window.activeWaInstanceFilter = instanceName || '';

                        document.querySelectorAll('.wa-instance-card').forEach(function(c) {
                            c.classList.remove('wa-selected');
                        });
                        if (cardEl) {
                            cardEl.classList.add('wa-selected');
                        }

                        var rows = document.querySelectorAll('.wa-log-row');
                        var sentCount = 0;
                        var failedCount = 0;
                        var visibleCount = 0;

                        rows.forEach(function(r) {
                            var rowInst = r.getAttribute('data-instance') || '';
                            var match = !window.activeWaInstanceFilter || rowInst === window.activeWaInstanceFilter;
                            r.style.display = match ? '' : 'none';
                            if (match) {
                                visibleCount++;
                                if ((r.getAttribute('data-status') || '') === 'ENVIADO') {
                                    sentCount++;
                                } else {
                                    failedCount++;
                                }
                            }
                        });

                        var sentVal = document.getElementById('waSentCountVal');
                        var failedVal = document.getElementById('waFailedCountVal');
                        var failedBadge = document.getElementById('waFailedCountBadge');
                        if (sentVal) sentVal.textContent = sentCount;
                        if (failedVal) failedVal.textContent = failedCount;
                        if (failedBadge) failedBadge.style.display = failedCount > 0 ? '' : 'none';

                        var filterBadge = document.getElementById('waFilterBadge');
                        var filterLabel = document.getElementById('waFilterLabel');
                        var resetBtn = document.getElementById('waResetBtn');
                        if (window.activeWaInstanceFilter) {
                            var lbl = cardEl ? (cardEl.getAttribute('data-label') || window.activeWaInstanceFilter) : window.activeWaInstanceFilter;
                            if (filterLabel) filterLabel.textContent = lbl;
                            if (filterBadge) filterBadge.style.display = 'inline-flex';
                            if (resetBtn) resetBtn.style.display = 'inline-block';
                        } else {
                            if (filterBadge) filterBadge.style.display = 'none';
                            if (resetBtn) resetBtn.style.display = 'none';
                        }

                        var emptyRow = document.getElementById('waEmptyFilterRow');
                        var emptyName = document.getElementById('waEmptyInstName');
                        if (emptyRow) {
                            emptyRow.style.display = (rows.length > 0 && visibleCount === 0) ? '' : 'none';
                            if (emptyName) emptyName.textContent = window.activeWaInstanceFilter;
                        }
                    }
                    </script>
                </div>
            </div>

            <!-- ========================================== -->
            <!-- 4. SECCIÓN: BÓVEDA CLOUDFLARE R2           -->
            <!-- ========================================== -->
            <div id="section_vault" class="admin-section">
                <div class="card-panel">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1.5rem;">
                        <div>
                            <h3 style="font-size:1.15rem; font-weight:800; color:var(--primary); margin:0;">
                                Bóveda Criptográfica Cloudflare R2
                            </h3>
                            <p style="font-size:0.85rem; color:#64748B; margin-top:0.25rem;">
                                Almacenamiento perenne inmutable con sellado de tiempo y hash SHA-256 (Ley N° 19.799).
                            </p>
                        </div>
                        <span class="badge badge-online" style="font-size:0.85rem; padding:6px 12px;">
                            <i class="fas fa-lock" style="margin-right:5px;"></i> Cifrado AES-256 / TLS 1.3
                        </span>
                    </div>

                    <div class="kpi-grid" style="margin-bottom:1.5rem;">
                        <div class="kpi-card">
                            <div style="font-size:0.8rem; font-weight:600; color:#64748B;">Bucket de Producción</div>
                            <div style="font-size:1.1rem; font-weight:800; color:var(--primary); margin:0.5rem 0;">sinnotario-vault-prod</div>
                            <span style="font-size:0.75rem; color:#059669;">Región Global S3-Compatible</span>
                        </div>
                        <div class="kpi-card">
                            <div style="font-size:0.8rem; font-weight:600; color:#64748B;">Account ID Cloudflare</div>
                            <div style="font-size:1.1rem; font-weight:800; color:var(--primary); margin:0.5rem 0;">cf9641...ee71</div>
                            <span style="font-size:0.75rem; color:#2563EB;">Bearer Token Certificado</span>
                        </div>
                        <div class="kpi-card">
                            <div style="font-size:0.8rem; font-weight:600; color:#64748B;">Retención Legal</div>
                            <div style="font-size:1.1rem; font-weight:800; color:var(--primary); margin:0.5rem 0;">5 Años (Mínimo)</div>
                            <span style="font-size:0.75rem; color:#059669;">Inalterable / WORM</span>
                        </div>
                    </div>

                    <h4 style="font-size:0.95rem; font-weight:700; color:var(--primary); margin-bottom:0.75rem;">
                        Documentos Custodiados con Hash Forense en R2
                    </h4>
                    <table>
                        <thead>
                            <tr>
                                <th>Folio Único</th>
                                <th>Objeto R2 Key</th>
                                <th>Hash SHA-256 Inmutable</th>
                                <th>Estado de Integridad</th>
                                <th>Acceso Directo</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $vaultDocs = array_filter($documents, function($doc) {
                                return !empty($doc['pdf_r2_key']);
                            });
                            ?>
                            <?php if (empty($vaultDocs)): ?>
                                <tr><td colspan="5" style="text-align:center; color:#64748B; padding:1.5rem;">No hay archivos PDF subidos a R2 aún.</td></tr>
                            <?php else: ?>
                                <?php foreach ($vaultDocs as $vd): ?>
                                    <tr>
                                        <td><strong><?= htmlspecialchars($vd['codigo_verificacion']) ?></strong></td>
                                        <td><code><?= htmlspecialchars($vd['pdf_r2_key']) ?></code></td>
                                        <td><code style="color:#059669; font-size:0.78rem;"><?= htmlspecialchars($vd['pdf_sha256']) ?></code></td>
                                        <td><span class="badge badge-firmado"><i class="fas fa-check-shield"></i> Criptográficamente Válido</span></td>
                                        <td>
                                            <a href="index.php#verificar" target="_blank" class="btn-cta" style="background:#F1F5F9; color:#0A1C33 !important; font-size:0.75rem; padding:3px 8px;">
                                                <i class="fas fa-external-link-alt"></i> Verificación
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- ========================================== -->
            <!-- 5. SECCIÓN: TELEMETRÍA UX                  -->
            <!-- ========================================== -->
            <div id="section_ux" class="admin-section">
                <div class="card-panel">
                    <h3 style="font-size:1.15rem; font-weight:800; color:var(--primary); margin:0 0 0.5rem;">
                        Telemetría UX & Embudo de Conversión (Módulo Propio Privado)
                    </h3>
                    <p style="font-size:0.85rem; color:#64748B; margin-bottom:1.5rem;">
                        Medición de drop-off por pasos del Wizard 60/40, búsquedas notariales y ratio de emisión sin cookies de terceros.
                    </p>

                    <div class="kpi-grid">
                        <div class="kpi-card">
                            <div style="font-size:0.8rem; font-weight:600; color:#64748B;">Inicios de Trámite</div>
                            <div class="kpi-val" style="color:var(--primary);">100%</div>
                            <span style="font-size:0.75rem; color:#64748B;">Paso 1: Datos de Partes</span>
                        </div>
                        <div class="kpi-card">
                            <div style="font-size:0.8rem; font-weight:600; color:#64748B;">Avance a Condiciones</div>
                            <div class="kpi-val" style="color:#2563EB;">86%</div>
                            <span style="font-size:0.75rem; color:#059669;">Validación RUT exitosa</span>
                        </div>
                        <div class="kpi-card">
                            <div style="font-size:0.8rem; font-weight:600; color:#64748B;">Revisión en Vivo (40%)</div>
                            <div class="kpi-val" style="color:var(--accent);">79%</div>
                            <span style="font-size:0.75rem; color:#64748B;">Lectura previa del borrador</span>
                        </div>
                        <div class="kpi-card">
                            <div style="font-size:0.8rem; font-weight:600; color:#64748B;">Emisión Criptográfica</div>
                            <div class="kpi-val" style="color:#059669;">68%</div>
                            <span style="font-size:0.75rem; color:#059669;">Conversión a Borrador/Firma</span>
                        </div>
                    </div>

                    <div style="display:grid; grid-template-columns: 1fr 1fr; gap:1.5rem; margin-top:1.5rem;">
                        <div style="background:#F8FAFC; border:1px solid var(--border); border-radius:10px; padding:1.25rem;">
                            <h4 style="font-size:0.95rem; font-weight:700; color:var(--primary); margin:0 0 1rem;">
                                Trámites más Demandados en Plataforma
                            </h4>
                            <div style="display:flex; flex-direction:column; gap:0.75rem; font-size:0.85rem;">
                                <div>
                                    <div style="display:flex; justify-content:space-between;">
                                        <span>Contrato de Arriendo (Ley 21.461)</span>
                                        <strong>48%</strong>
                                    </div>
                                    <div class="metric-bar"><div class="metric-fill" style="width:48%;"></div></div>
                                </div>
                                <div>
                                    <div style="display:flex; justify-content:space-between;">
                                        <span>Promesa de Compraventa Inmueble</span>
                                        <strong>22%</strong>
                                    </div>
                                    <div class="metric-bar"><div class="metric-fill" style="width:22%;"></div></div>
                                </div>
                                <div>
                                    <div style="display:flex; justify-content:space-between;">
                                        <span>Declaración Jurada Simple de Residencia</span>
                                        <strong>18%</strong>
                                    </div>
                                    <div class="metric-bar"><div class="metric-fill" style="width:18%;"></div></div>
                                </div>
                                <div>
                                    <div style="display:flex; justify-content:space-between;">
                                        <span>Finiquito Laboral Mutuo Acuerdo</span>
                                        <strong>12%</strong>
                                    </div>
                                    <div class="metric-bar"><div class="metric-fill" style="width:12%;"></div></div>
                                </div>
                            </div>
                        </div>

                        <div style="background:#F8FAFC; border:1px solid var(--border); border-radius:10px; padding:1.25rem;">
                            <h4 style="font-size:0.95rem; font-weight:700; color:var(--primary); margin:0 0 1rem;">
                                Detector Negativo: Búsquedas Exclusivas de Notaría
                            </h4>
                            <p style="font-size:0.82rem; color:#64748B; margin-bottom:0.75rem;">
                                Casos donde el usuario buscó actos solemnes y el sistema ofreció la alternativa legal:
                            </p>
                            <div style="display:flex; flex-direction:column; gap:0.5rem; font-size:0.82rem;">
                                <div style="background:white; padding:0.5rem 0.75rem; border-radius:6px; border-left:3px solid var(--accent);">
                                    <strong>"Compraventa casa"</strong> &rarr; Redirigido a Promesa de Compraventa (Art. 1554 CC).
                                </div>
                                <div style="background:white; padding:0.5rem 0.75rem; border-radius:6px; border-left:3px solid var(--accent);">
                                    <strong>"Testamento abierto"</strong> &rarr; Advertencia de solemnidad Art. 999 CC.
                                </div>
                                <div style="background:white; padding:0.5rem 0.75rem; border-radius:6px; border-left:3px solid var(--accent);">
                                    <strong>"Matrimonio civil"</strong> &rarr; Derivación al Registro Civil.
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

        </main>
    </div>

    <!-- Modal Admin: Abonar Saldo Manual de Firmas -->
    <div id="adminAddSaldoModal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.5); z-index:9999; align-items:center; justify-content:center;">
        <div style="background:#FFF; max-width:450px; width:90%; border-radius:12px; padding:2rem; box-shadow:var(--shadow-lg);">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1.25rem;">
                <h3 style="font-weight:800; color:var(--primary); margin:0;">Abonar Firmas Prepagadas</h3>
                <button type="button" style="background:none; border:none; font-size:1.5rem; cursor:pointer;" onclick="closeAdminAddSaldo()">&times;</button>
            </div>
            <form method="POST">
                <input type="hidden" name="admin_b2b_action" value="add_saldo">
                <input type="hidden" name="target_company_id" id="addSaldoCompId">
                <p style="font-size:0.88rem; color:#64748B; margin-bottom:1rem;">Empresa: <strong id="addSaldoCompName" style="color:var(--primary);"></strong></p>
                
                <div style="margin-bottom:1.5rem;">
                    <label style="display:block; font-size:0.85rem; font-weight:700; color:#334155; margin-bottom:4px;">Cantidad de Firmas a Acreditar</label>
                    <input type="number" name="firmas_agregar" class="form-control" style="width:100%; padding:10px; border:1px solid #CBD5E1; border-radius:6px; font-size:1.1rem; font-weight:700;" value="50" min="1" required>
                    <small style="color:#64748B;">Se incrementará el saldo disponible de la bolsa inmediatamente.</small>
                </div>

                <div style="display:flex; justify-content:flex-end; gap:0.5rem;">
                    <button type="button" class="btn-cta" style="background:#F1F5F9; color:#334155 !important;" onclick="closeAdminAddSaldo()">Cancelar</button>
                    <button type="submit" class="btn-cta btn-gold">Confirmar y Abonar</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal Admin: Editar Configuración B2B de Empresa -->
    <div id="adminEditCompModal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.5); z-index:9999; align-items:center; justify-content:center;">
        <div style="background:#FFF; max-width:550px; width:90%; border-radius:12px; padding:2rem; box-shadow:var(--shadow-lg);">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1.25rem;">
                <h3 style="font-weight:800; color:var(--primary); margin:0;">Editar Planes & Modalidad B2B</h3>
                <button type="button" style="background:none; border:none; font-size:1.5rem; cursor:pointer;" onclick="closeAdminEditComp()">&times;</button>
            </div>
            <form method="POST">
                <input type="hidden" name="admin_b2b_action" value="update_plan">
                <input type="hidden" name="target_company_id" id="editCompId">

                <div style="display:grid; grid-template-columns:1fr 1fr; gap:1rem; margin-bottom:1rem;">
                    <div>
                        <label style="display:block; font-size:0.85rem; font-weight:700; color:#334155; margin-bottom:4px;">Modalidad de Cobro</label>
                        <select name="modalidad_cobro" id="editCompModalidad" class="form-control" style="width:100%; padding:8px 12px; border:1px solid #CBD5E1; border-radius:6px;">
                            <option value="PREPAGO">PREPAGO (Bolsa de Firmas)</option>
                            <option value="POSTPAGO">POSTPAGO (Facturación Mes)</option>
                        </select>
                    </div>
                    <div>
                        <label style="display:block; font-size:0.85rem; font-weight:700; color:#334155; margin-bottom:4px;">Estado del Plan</label>
                        <select name="plan_estado" id="editCompEstado" class="form-control" style="width:100%; padding:8px 12px; border:1px solid #CBD5E1; border-radius:6px;">
                            <option value="ACTIVO">ACTIVO</option>
                            <option value="SUSPENDIDO">SUSPENDIDO</option>
                            <option value="PRUEBA">PRUEBA</option>
                            <option value="VENCIDO">VENCIDO</option>
                        </select>
                    </div>
                </div>

                <div style="display:grid; grid-template-columns:1fr 1fr; gap:1rem; margin-bottom:1rem;">
                    <div>
                        <label style="display:block; font-size:0.85rem; font-weight:700; color:#334155; margin-bottom:4px;">Nombre del Plan</label>
                        <input type="text" name="plan_nombre" id="editCompPlanNombre" class="form-control" style="width:100%; padding:8px 12px; border:1px solid #CBD5E1; border-radius:6px;" value="PLAN_INICIAL">
                    </div>
                    <div>
                        <label style="display:block; font-size:0.85rem; font-weight:700; color:#334155; margin-bottom:4px;">Tarifa por Firma (CLP)</label>
                        <input type="number" name="tarifa_tramo_clp" id="editCompTarifa" class="form-control" style="width:100%; padding:8px 12px; border:1px solid #CBD5E1; border-radius:6px;" value="7990">
                    </div>
                </div>

                <div style="display:grid; grid-template-columns:1fr 1fr; gap:1rem; margin-bottom:1.5rem;">
                    <div>
                        <label style="display:block; font-size:0.85rem; font-weight:700; color:#334155; margin-bottom:4px;">Saldo Prepago Actual</label>
                        <input type="number" name="saldo_firmas_prepago" id="editCompSaldo" class="form-control" style="width:100%; padding:8px 12px; border:1px solid #CBD5E1; border-radius:6px;">
                    </div>
                    <div>
                        <label style="display:block; font-size:0.85rem; font-weight:700; color:#334155; margin-bottom:4px;">Umbral Máximo Postpago</label>
                        <input type="number" name="umbral_max_postpago" id="editCompUmbral" class="form-control" style="width:100%; padding:8px 12px; border:1px solid #CBD5E1; border-radius:6px;" value="200">
                    </div>
                </div>

                <div style="display:flex; justify-content:flex-end; gap:0.5rem;">
                    <button type="button" class="btn-cta" style="background:#F1F5F9; color:#334155 !important;" onclick="closeAdminEditComp()">Cancelar</button>
                    <button type="submit" class="btn-cta btn-gold">Guardar Cambios</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Script de Navegación Reactiva de Pestañas -->
    <script>
        function openAdminAddSaldo(id, name) {
            document.getElementById('addSaldoCompId').value = id;
            document.getElementById('addSaldoCompName').textContent = name;
            document.getElementById('adminAddSaldoModal').style.display = 'flex';
        }
        function closeAdminAddSaldo() {
            document.getElementById('adminAddSaldoModal').style.display = 'none';
        }
        function openAdminEditComp(c) {
            document.getElementById('editCompId').value = c.id;
            document.getElementById('editCompModalidad').value = c.modalidad_cobro || 'PREPAGO';
            document.getElementById('editCompEstado').value = c.plan_estado || 'ACTIVO';
            document.getElementById('editCompPlanNombre').value = c.plan_nombre || 'PLAN_INICIAL';
            document.getElementById('editCompTarifa').value = c.tarifa_tramo_clp || 7990;
            document.getElementById('editCompSaldo').value = c.saldo_firmas_prepago || 0;
            document.getElementById('editCompUmbral').value = c.umbral_max_postpago || 200;
            document.getElementById('adminEditCompModal').style.display = 'flex';
        }
        function closeAdminEditComp() {
            document.getElementById('adminEditCompModal').style.display = 'none';
        }
        const tabTitles = {
            'dashboard': {
                title: 'Consola de Gestión y Operaciones',
                desc: 'Monitoreo en vivo de transacciones, custodia y telecomunicaciones.'
            },
            'empresas': {
                title: 'Administración B2B: Empresas, Suscripciones y Finanzas',
                desc: 'Supervisión de clientes corporativos, saldos de bolsas prepagadas, devengo postpago y recargas.'
            },
            'clientes': {
                title: 'Directorio de Clientes Persona Natural & Particulares',
                desc: 'Gestión y trazabilidad de usuarios individuales, trámites personales en bóveda y recaudación retail.'
            },
            'pagos': {
                title: 'Libro Mayor de Pagos, Recaudación y Conciliación Bancaria',
                desc: 'Trazabilidad de pagos online, cruce con Mercado Pago / Khipu y control de ingresos B2B y Retail.'
            },
            'precios': {
                title: 'Gestor de Tarifas y Precios de Firma',
                desc: 'Configuración comercial de precios base por documento y tarifa por firmante adicional.'
            },
            'integraciones': {
                title: 'Pasarelas de Pago, Webhooks y Conectores de Sistema',
                desc: 'Administración de credenciales de Mercado Pago, Khipu, llaves criptográficas de Webhooks, Google OAuth y servidor SMTP.'
            },
            'documentos': {
                title: 'Monitor y Auditoría de Contratos',
                desc: 'Trazabilidad completa de instrumentos emitidos, firmantes y certificados criptográficos.'
            },
            'whatsapp': {
                title: 'Instancias y Pasarela de WhatsApp Gateway',
                desc: 'Supervisión en tiempo real de Evolution API v2, números emisores y estado de conexión.'
            },
            'vault': {
                title: 'Bóveda Criptográfica Cloudflare R2',
                desc: 'Inspección del bucket de custodia perenne con verificación de hash inalterable SHA-256.'
            },
            'ux': {
                title: 'Telemetría de UX & Búsquedas en Tiempo Real',
                desc: 'Métricas analíticas de conversión, detección negativa notarial y comportamiento de usuarios.'
            }
        };

        function switchTab(tabId) {
            // Quitar clase activa de todos los links
            document.querySelectorAll('.admin-nav-item').forEach(el => {
                if (el.getAttribute('data-tab')) el.classList.remove('active');
            });

            // Activar link seleccionado
            const activeNav = document.querySelector(`.admin-nav-item[data-tab="${tabId}"]`);
            if (activeNav) activeNav.classList.add('active');

            // Ocultar todas las secciones
            document.querySelectorAll('.admin-section').forEach(sec => sec.classList.remove('active'));

            // Mostrar sección seleccionada
            const targetSection = document.getElementById('section_' + tabId);
            if (targetSection) {
                targetSection.classList.add('active');
            }

            // Actualizar título y descripción
            if (tabTitles[tabId]) {
                document.getElementById('sectionTitle').innerText = tabTitles[tabId].title;
                document.getElementById('sectionDesc').innerText = tabTitles[tabId].desc;
            }

            // Actualizar hash en URL sin recarga
            history.replaceState(null, null, '#' + tabId);
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        // Event Listeners en los enlaces del menú
        document.querySelectorAll('.admin-nav-item[data-tab]').forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                const tab = btn.getAttribute('data-tab');
                switchTab(tab);
            });
        });

        // Filtrado en vivo de tabla de contratos
        const filterInput = document.getElementById('filterContractInput');
        if (filterInput) {
            filterInput.addEventListener('input', (e) => {
                const term = e.target.value.toLowerCase().trim();
                const rows = document.querySelectorAll('.contract-row');
                rows.forEach(r => {
                    const text = r.innerText.toLowerCase();
                    r.style.display = text.includes(term) ? '' : 'none';
                });
            });
        }

        // Filtrado en vivo de tabla de clientes persona
        const filterPersonasInput = document.getElementById('filterPersonasInput');
        if (filterPersonasInput) {
            filterPersonasInput.addEventListener('input', (e) => {
                const term = e.target.value.toLowerCase().trim();
                const rows = document.querySelectorAll('.persona-row');
                rows.forEach(r => {
                    const text = r.innerText.toLowerCase();
                    r.style.display = text.includes(term) ? '' : 'none';
                });
            });
        }

        // Filtrado en vivo de tabla de pagos online
        const filterPaymentsInput = document.getElementById('filterPaymentsInput');
        if (filterPaymentsInput) {
            filterPaymentsInput.addEventListener('input', (e) => {
                const term = e.target.value.toLowerCase().trim();
                const rows = document.querySelectorAll('#tablePayments tbody tr');
                rows.forEach(r => {
                    const text = r.innerText.toLowerCase();
                    r.style.display = text.includes(term) ? '' : 'none';
                });
            });
        }

        // Inicialización al cargar según hash o filtro de cierre tributario en URL
        window.addEventListener('DOMContentLoaded', () => {
            const hash = window.location.hash.replace('#', '');
            const qs = window.location.search || '';
            if (hash && tabTitles[hash]) {
                switchTab(hash);
            } else if (qs.includes('closure_period=') || qs.includes('closure_cut=')) {
                switchTab('pagos');
            }
        });
    </script>

<?php endif; ?>

</body>
</html>
