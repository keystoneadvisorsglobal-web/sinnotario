<?php
/**
 * API Router & Endpoints - SinNotario.cl
 */
header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../database/Database.php';
require_once __DIR__ . '/adapters/StorageR2Adapter.php';
require_once __DIR__ . '/../src/Services/DocumentPdfService.php';
require_once __DIR__ . '/../src/Services/GeminiLegalService.php';
require_once __DIR__ . '/../src/Services/AuthService.php';
require_once __DIR__ . '/../src/Services/B2BService.php';
require_once __DIR__ . '/../src/Services/WhatsAppService.php';
require_once __DIR__ . '/../src/Services/RateLimiter.php';

use Services\RateLimiter;

$pdo = Database::getInstance();
$action = isset($_GET['action']) ? $_GET['action'] : '';

function jsonResponse($success, $data = null, $error = null, $code = 200) {
    http_response_code($code);
    $flags = JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | (defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0);
    $encoded = json_encode([
        'success' => $success,
        'data' => $data,
        'error' => $error,
        'timestamp' => date('c')
    ], $flags);
    if ($encoded === false) {
        $encoded = json_encode([
            'success' => false,
            'data' => null,
            'error' => 'Error serializando respuesta JSON: ' . json_last_error_msg(),
            'timestamp' => date('c')
        ], JSON_UNESCAPED_UNICODE);
    }
    echo $encoded;
    exit;
}

try {
    switch ($action) {
        // 1. Obtener catálogo de plantillas
        case 'get_templates':
            $categoria = isset($_GET['categoria']) ? $_GET['categoria'] : null;
            if ($categoria) {
                $stmt = $pdo->prepare("SELECT * FROM templates WHERE categoria = ? ORDER BY id ASC");
                $stmt->execute([$categoria]);
            } else {
                $stmt = $pdo->query("SELECT * FROM templates ORDER BY id ASC");
            }
            $templates = $stmt->fetchAll();
            jsonResponse(true, $templates);
            break;

        // 2. Obtener detalle de plantilla por slug
        case 'get_template_by_slug':
            $slug = isset($_GET['slug']) ? trim($_GET['slug']) : '';
            if (empty($slug)) {
                jsonResponse(false, null, 'Slug no especificado', 400);
            }
            $stmt = $pdo->prepare("SELECT * FROM templates WHERE slug = ?");
            $stmt->execute([$slug]);
            $template = $stmt->fetch();
            if (!$template) {
                jsonResponse(false, null, 'Plantilla no encontrada', 404);
            }
            jsonResponse(true, $template);
            break;

        // 2B. Obtener Pasarelas de Pago Habilitadas (para selectores dinámicos en Checkout)
        case 'get_payment_gateways':
            $stmtGw = $pdo->query("SELECT key, value FROM system_settings WHERE key IN ('mp_enabled', 'khipu_enabled')");
            $gwSettings = $stmtGw ? $stmtGw->fetchAll(PDO::FETCH_KEY_PAIR) : [];
            
            $mpEnabled = ($gwSettings['mp_enabled'] ?? '1') === '1';
            $khipuEnabled = ($gwSettings['khipu_enabled'] ?? '1') === '1';

            jsonResponse(true, [
                'mercadopago' => [
                    'id' => 'MERCADO_PAGO',
                    'nombre' => 'Mercado Pago',
                    'descripcion' => 'Tarjetas de Crédito, Débito / Redcompra',
                    'enabled' => $mpEnabled
                ],
                'khipu' => [
                    'id' => 'KHIPU',
                    'nombre' => 'Khipu',
                    'descripcion' => 'Transferencia Bancaria Directa',
                    'enabled' => $khipuEnabled
                ]
            ]);
            break;

        // 3B. Iniciar Pago de Documento Retail (Persona Natural - Redactar o Subir PDF)
        case 'pay_document':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(false, null, 'Método no permitido', 405);
            }

            $input = json_decode(file_get_contents('php://input'), true);
            $docId = (int)($input['document_id'] ?? 0);
            $gateway = strtoupper(trim($input['gateway'] ?? 'MERCADO_PAGO')); // MERCADO_PAGO o KHIPU

            if ($docId <= 0) {
                jsonResponse(false, null, 'ID de documento requerido', 400);
            }

            $stmtDoc = $pdo->prepare("SELECT * FROM documents WHERE id = ?");
            $stmtDoc->execute([$docId]);
            $doc = $stmtDoc->fetch(PDO::FETCH_ASSOC);

            if (!$doc) {
                jsonResponse(false, null, 'Documento no encontrado', 404);
            }

            // Obtener firmante principal o datos del pagador (incluyendo teléfono y tipo de documento / pasaporte)
            $stmtPayer = $pdo->prepare("SELECT nombre_completo, email, rut, telefono, tipo_documento, numero_identificacion, pais_emisor FROM document_signers WHERE document_id = ? ORDER BY id ASC LIMIT 1");
            $stmtPayer->execute([$docId]);
            $payer = $stmtPayer->fetch(PDO::FETCH_ASSOC) ?: [
                'nombre_completo' => 'Cliente SinNotario',
                'email' => 'contacto@sinnotario.cl',
                'rut' => '11111111-1',
                'telefono' => '',
                'tipo_documento' => 'RUT',
                'numero_identificacion' => '',
                'pais_emisor' => 'Chile'
            ];

            $montoTotal = (int)($doc['monto_pagado'] ?? 4990);
            $verifCode = $doc['codigo_verificacion'];
            $docTitle = $doc['titulo'] ?: 'Certificación Digital de Documento';
            $sessionUser = $_SESSION['user_id'] ?? ($doc['user_id'] ?? null);

            // Captura de datos tributarios para Boleta / Factura Electrónica (SOL-0248)
            $input = is_array($input) ? $input : [];
            $billingDocType = trim($input['billing_doc_type'] ?? ($_POST['billing_doc_type'] ?? 'boleta'));
            $billingRut = trim($input['billing_rut'] ?? ($_POST['billing_rut'] ?? ''));
            $billingRazonSocial = trim($input['billing_razon_social'] ?? ($_POST['billing_razon_social'] ?? ''));
            $billingGiro = trim($input['billing_giro'] ?? ($_POST['billing_giro'] ?? ''));
            $billingDireccion = trim($input['billing_direccion'] ?? ($_POST['billing_direccion'] ?? ''));
            $billingComuna = trim($input['billing_comuna'] ?? ($_POST['billing_comuna'] ?? ''));
            $billingCiudad = trim($input['billing_ciudad'] ?? ($_POST['billing_ciudad'] ?? ''));
            $billingEmail = trim($input['billing_email'] ?? ($_POST['billing_email'] ?? ''));

            if ($billingDocType === 'factura') {
                require_once __DIR__ . '/../src/Services/Dte/DteManager.php';
                if (empty($billingRut) || !\Services\Dte\DteManager::validarRut($billingRut)) {
                    jsonResponse(false, null, 'El RUT ingresado para la factura electrónica es inválido.', 400);
                }
                if (empty($billingRazonSocial)) {
                    jsonResponse(false, null, 'La Razón Social es obligatoria para emitir Factura Electrónica.', 400);
                }
            }

            $payerData = [
                'nombre' => $payer['nombre_completo'],
                'email' => $payer['email'],
                'rut' => $payer['rut'] ?: ($payer['numero_identificacion'] ?? '11111111-1'),
                'telefono' => $payer['telefono'] ?? '',
                'tipo_documento' => $payer['tipo_documento'] ?? 'RUT',
                'pais_emisor' => $payer['pais_emisor'] ?? 'Chile',
                'billing_doc_type' => $billingDocType,
                'billing_rut' => $billingRut ?: ($payer['rut'] ?? ''),
                'billing_razon_social' => $billingRazonSocial ?: $payer['nombre_completo'],
                'billing_giro' => $billingGiro,
                'billing_direccion' => $billingDireccion,
                'billing_comuna' => $billingComuna,
                'billing_ciudad' => $billingCiudad,
                'billing_email' => $billingEmail ?: $payer['email']
            ];

            if ($gateway === 'KHIPU') {
                require_once __DIR__ . '/../src/Services/KhipuService.php';
                $khipu = new KhipuService();
                if (!$khipu->isEnabled()) {
                    jsonResponse(false, null, 'El medio de pago Khipu se encuentra temporalmente deshabilitado por mantención.', 400);
                }
                if ($khipu->isConfigured()) {
                    $khipuRes = $khipu->createRetailDocumentPayment($docId, $verifCode, $docTitle, $montoTotal, $payerData, $sessionUser);
                    jsonResponse(true, $khipuRes);
                }
            }

            // Mercado Pago
            require_once __DIR__ . '/../src/Services/MercadoPagoService.php';
            $mp = new MercadoPagoService();
            if (!$mp->isEnabled()) {
                jsonResponse(false, null, 'El medio de pago Mercado Pago se encuentra temporalmente deshabilitado por mantención.', 400);
            }
            if ($mp->isConfigured()) {
                $prefResult = $mp->createRetailDocumentPreference($docId, $verifCode, $docTitle, $montoTotal, $payerData, $sessionUser);
                jsonResponse(true, $prefResult);
            } else {
                // Modo simulador demo
                jsonResponse(true, [
                    'configured' => false,
                    'document_id' => $docId,
                    'codigo_verificacion' => $verifCode,
                    'monto_total' => $montoTotal,
                    'redirect_url' => "verificar.php?code={$verifCode}",
                    'message' => 'Modo demostración: Las credenciales de pago están pendientes de configuración en el panel admin.'
                ]);
            }
            break;

        // 3. Verificación de documento público (/verificar)
        case 'verify_by_hash':
            $hash = isset($_GET['hash']) ? trim($_GET['hash']) : '';
            if (empty($hash) || strlen($hash) !== 64) {
                jsonResponse(false, null, 'Hash SHA-256 inválido o no proporcionado', 400);
            }

            $stmt = $pdo->prepare("SELECT d.*, t.nombre as template_nombre FROM documents d LEFT JOIN templates t ON d.template_id = t.id WHERE d.pdf_sha256 = ?");
            $stmt->execute([$hash]);
            $doc = $stmt->fetch();

            if (!$doc) {
                jsonResponse(false, null, 'No se encontró ningún documento con el hash especificado (posible alteración o documento no emitido en SinNotario)', 404);
            }

            // Obtener firmantes
            $stmtSigners = $pdo->prepare("SELECT rol_firmante, rut, tipo_documento, numero_identificacion, pais_emisor, nombre_completo, es_representante, empresa_razon_social, empresa_rut, estado_firma, metodo_firma, fecha_firma FROM document_signers WHERE document_id = ?");
            $stmtSigners->execute([$doc['id']]);
            $signers = $stmtSigners->fetchAll();

            unset($doc['datos_formulario']);
            unset($doc['token_pago']);

            jsonResponse(true, [
                'document' => $doc,
                'signers' => $signers,
                'is_valid' => in_array($doc['estado'], ['COMPLETADO', 'PENDIENTE_FIRMAS', 'BORRADOR']),
                'custody_vault' => 'Cloudflare R2 Encrypted Vault (Chile Law 19.799)'
            ]);
            break;

        case 'verify_document':
            $code = isset($_GET['code']) ? trim($_GET['code']) : '';
            if (empty($code)) {
                jsonResponse(false, null, 'Código de verificación requerido', 400);
            }

            $stmt = $pdo->prepare("SELECT d.*, t.nombre as template_nombre FROM documents d LEFT JOIN templates t ON d.template_id = t.id WHERE d.codigo_verificacion = ?");
            $stmt->execute([$code]);
            $doc = $stmt->fetch();

            if (!$doc) {
                jsonResponse(false, null, 'Documento no encontrado o código inválido', 404);
            }

            // Obtener firmantes
            $stmtSigners = $pdo->prepare("SELECT rol_firmante, rut, tipo_documento, numero_identificacion, pais_emisor, nombre_completo, es_representante, empresa_razon_social, empresa_rut, estado_firma, metodo_firma, fecha_firma FROM document_signers WHERE document_id = ?");
            $stmtSigners->execute([$doc['id']]);
            $signers = $stmtSigners->fetchAll();

            // Ocultar datos sensibles directos del formulario
            unset($doc['datos_formulario']);
            unset($doc['token_pago']);

            jsonResponse(true, [
                'document' => $doc,
                'signers' => $signers,
                'is_valid' => ($doc['estado'] === 'COMPLETADO'),
                'custody_vault' => 'Cloudflare R2 Encrypted Vault (Chile Law 19.799)'
            ]);
            break;

        // Descarga / visualización segura de PDF oficial de documento (SOL-0257 / SN-110 / SOL-0339)
        case 'download_document_pdf':
        case 'download_pdf':
            // Blindaje Rate Limiting (SOL-0339): máx 30 descargas por IP en 10 minutos
            $rlPdf = RateLimiter::hit('download_pdf', null, 30, 600);
            if (!$rlPdf['allowed']) {
                header('Content-Type: application/json');
                jsonResponse(false, null, 'Demasiadas solicitudes de descarga. Por favor espera ' . $rlPdf['retry_after'] . ' segundos antes de reintentar.', 429);
            }

            $code = isset($_GET['code']) ? trim($_GET['code']) : '';
            if (empty($code)) {
                header('Content-Type: application/json');
                jsonResponse(false, null, 'Código de verificación requerido', 400);
            }

            $stmt = $pdo->prepare("SELECT * FROM documents WHERE codigo_verificacion = ?");
            $stmt->execute([$code]);
            $doc = $stmt->fetch();

            if (!$doc) {
                header('Content-Type: application/json');
                jsonResponse(false, null, 'Documento no encontrado', 404);
            }

            // [SOL-0339] Blindaje de Acceso por Token / Sesión (Anti-Enumeración & Ley 19.628)
            // Si el documento NO está completamente finalizado ('COMPLETADO'), exigir que quien consulta
            // proporcione el token de acceso de firmante o sea el usuario creador autenticado.
            $isPubliclyAccessible = ($doc['estado'] === 'COMPLETADO');
            if (!$isPubliclyAccessible) {
                $providedToken = trim($_GET['token'] ?? '');
                $isAuthorized = false;

                // 1. Validar si el token coincide con algún firmante del documento
                if (!empty($providedToken)) {
                    $stmtTokenCheck = $pdo->prepare("SELECT id FROM document_signers WHERE document_id = ? AND token_acceso = ? LIMIT 1");
                    $stmtTokenCheck->execute([$doc['id'], $providedToken]);
                    if ($stmtTokenCheck->fetch()) {
                        $isAuthorized = true;
                    }
                }

                // 2. Validar si es el usuario dueño autenticado en sesión o firmante del documento
                if (!$isAuthorized) {
                    $sessionUser = AuthService::getCurrentUser();
                    if ($sessionUser) {
                        if ((int)$sessionUser['id'] === (int)$doc['user_id']) {
                            $isAuthorized = true;
                        } else {
                            $sessEmail = strtolower(trim((string)($sessionUser['email'] ?? '')));
                            $sessIsCorp = (($sessionUser['tipo_persona'] ?? '') === 'JURIDICA') || !empty($sessionUser['empresa_rut']) || !empty($sessionUser['empresa_razon_social']);
                            $sessRutNorm = $sessIsCorp ? '' : preg_replace('/[^0-9A-Za-z]/', '', strtoupper((string)($sessionUser['rut'] ?? '')));
                            $stmtSigAuth = $pdo->prepare("
                                SELECT id FROM document_signers
                                WHERE document_id = ?
                                  AND (LOWER(email) = ? OR (? != '' AND REPLACE(REPLACE(UPPER(rut), '.', ''), '-', '') = ?))
                                LIMIT 1
                            ");
                            $stmtSigAuth->execute([$doc['id'], $sessEmail, $sessRutNorm, $sessRutNorm]);
                            if ($stmtSigAuth->fetch()) {
                                $isAuthorized = true;
                            }
                        }
                    }
                }

                // 3. Validar si es administrador autenticado
                if (!$isAuthorized && !empty($_SESSION['admin_auth'])) {
                    $isAuthorized = true;
                }

                if (!$isAuthorized) {
                    header('Content-Type: application/json');
                    jsonResponse(false, null, 'Acceso restringido. Este documento está en proceso de firma y requiere el enlace oficial con token de firmante o inicio de sesión.', 403);
                }
            }

            // Si aún no tiene PDF generado o r2_key vacía, intentar generarlo en caliente
            if (empty($doc['pdf_r2_key'])) {
                require_once __DIR__ . '/../src/Services/DocumentPdfService.php';
                $genRes = DocumentPdfService::generateAndVaultDocument((int)$doc['id']);
                if (!empty($genRes['r2_key'])) {
                    $doc['pdf_r2_key'] = $genRes['r2_key'];
                }
            }

            $pdfContent = null;
            if (!empty($doc['pdf_r2_key'])) {
                require_once __DIR__ . '/adapters/StorageR2Adapter.php';
                $r2 = new StorageR2Adapter();
                $pdfContent = $r2->getDocumentContent($doc['pdf_r2_key']);
            }

            // Si R2 no está disponible o no devolvió el archivo, regenerar binario en memoria
            if (empty($pdfContent)) {
                require_once __DIR__ . '/../src/Services/DocumentPdfService.php';
                $genRes = DocumentPdfService::generateAndVaultDocument((int)$doc['id']);
                if (!empty($genRes['pdf_binary'])) {
                    $pdfContent = $genRes['pdf_binary'];
                }
            }

            if (!empty($pdfContent)) {
                $filename = 'Documento_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $code) . '.pdf';
                header('Content-Type: application/pdf');
                header('Content-Disposition: inline; filename="' . $filename . '"');
                header('Content-Length: ' . strlen($pdfContent));
                header('Cache-Control: private, max-age=0, must-revalidate');
                header('Pragma: public');
                echo $pdfContent;
                exit;
            } else {
                header('Content-Type: application/json');
                jsonResponse(false, null, 'El archivo PDF no pudo ser recuperado de la bóveda de almacenamiento.', 500);
            }
            break;

        // 4. Crear o guardar borrador de documento
        case 'create_draft':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(false, null, 'Método no permitido', 405);
            }

            $payload = json_decode(file_get_contents('php://input'), true);
            if (!$payload || !isset($payload['template_slug'])) {
                jsonResponse(false, null, 'Datos incompletos', 400);
            }

            $stmtTpl = $pdo->prepare("SELECT id, nombre, precio_base FROM templates WHERE slug = ?");
            $stmtTpl->execute([$payload['template_slug']]);
            $tpl = $stmtTpl->fetch();
            if (!$tpl) {
                jsonResponse(false, null, 'Plantilla inexistente', 404);
            }

            // Obtener configuración de precio extra por firmante y upgrade FEA
            $precioExtraPorFirmante = 2990;
            $stmtExtra = $pdo->prepare("SELECT value FROM system_settings WHERE key = 'precio_firma_extra'");
            $stmtExtra->execute();
            $valExtra = $stmtExtra->fetchColumn();
            if ($valExtra !== false && is_numeric($valExtra)) {
                $precioExtraPorFirmante = (int)$valExtra;
            }

            $precioUpgradeFea = 2990;
            $stmtFea = $pdo->prepare("SELECT value FROM system_settings WHERE key = 'precio_upgrade_fea'");
            $stmtFea->execute();
            $valFea = $stmtFea->fetchColumn();
            if ($valFea !== false && is_numeric($valFea)) {
                $precioUpgradeFea = (int)$valFea;
            }

            $tipoFirma = strtoupper(trim($payload['tipo_firma'] ?? 'FES'));
            if (!in_array($tipoFirma, ['FES', 'FEA'])) {
                $tipoFirma = 'FES';
            }

            // SOL-0526: Bloquear FEA si algún firmante utiliza Pasaporte / Documento Extranjero
            if ($tipoFirma === 'FEA' && !empty($payload['signers']) && is_array($payload['signers'])) {
                foreach ($payload['signers'] as $sCheck) {
                    if (strtoupper(trim($sCheck['tipo_documento'] ?? 'RUT')) === 'PASAPORTE') {
                        jsonResponse(false, null, 'Los firmantes con Pasaporte o Documento Extranjero solo pueden utilizar Firma Electrónica Simple (FES). La Firma Avanzada (FEA) requiere Cédula de Identidad chilena y ClaveÚnica.', 400);
                    }
                }
            }

            // Cálculo dinámico de precio: Precio base incluye 1 firmante. Cada firmante adicional suma $precioExtraPorFirmante
            $numFirmantes = count($payload['signers'] ?? []);
            $firmantesExtra = max(0, $numFirmantes - 1);
            $suplementoFea = ($tipoFirma === 'FEA') ? $precioUpgradeFea : 0;
            $montoTotal = (int)$tpl['precio_base'] + ($firmantesExtra * $precioExtraPorFirmante) + $suplementoFea;

            // Generar código único de verificación: SN-XXXX-XXXX
            $verifCode = 'SN-' . strtoupper(substr(md5(uniqid(mt_rand(), true)), 0, 4)) . '-' . strtoupper(substr(md5(uniqid(mt_rand(), true)), 4, 4));

            $stmtInsert = $pdo->prepare("INSERT INTO documents (codigo_verificacion, template_id, titulo, estado, datos_formulario, tipo_firma, monto_pagado, estado_pago) VALUES (?, ?, ?, 'BORRADOR', ?, ?, ?, 'PENDIENTE')");
            $stmtInsert->execute([
                $verifCode,
                $tpl['id'],
                $tpl['nombre'],
                json_encode($payload['form_data'] ?? [], JSON_UNESCAPED_UNICODE),
                $tipoFirma,
                $montoTotal
            ]);

            $docId = $pdo->lastInsertId();

            // Insertar firmantes si vienen
            if (!empty($payload['signers']) && is_array($payload['signers'])) {
                $stmtSig = $pdo->prepare("INSERT INTO document_signers (document_id, rol_firmante, rut, tipo_documento, numero_identificacion, pais_emisor, nombre_completo, es_representante, empresa_razon_social, empresa_rut, email, telefono, token_acceso) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                foreach ($payload['signers'] as $s) {
                    $token = bin2hex(random_bytes(24));
                    $tipoDoc = !empty($s['tipo_documento']) ? strtoupper(trim($s['tipo_documento'])) : 'RUT';
                    $numId = !empty($s['numero_identificacion']) ? trim($s['numero_identificacion']) : (!empty($s['rut']) ? trim($s['rut']) : '');
                    $pais = !empty($s['pais_emisor']) ? trim($s['pais_emisor']) : 'Chile';
                    $esRep = !empty($s['es_representante']) ? 1 : 0;
                    $empresaRazon = !empty($s['empresa_razon_social']) ? trim($s['empresa_razon_social']) : null;
                    $empresaRut = !empty($s['empresa_rut']) ? trim($s['empresa_rut']) : null;

                    $stmtSig->execute([
                        $docId,
                        $s['rol'] ?? 'PARTE',
                        $numId,
                        $tipoDoc,
                        $numId,
                        $pais,
                        $s['nombre'] ?? '',
                        $esRep,
                        $empresaRazon,
                        $empresaRut,
                        $s['email'] ?? '',
                        $s['telefono'] ?? '',
                        $token
                    ]);
                }
            }

            // Generar inmediatamente el PDF oficial y guardarlo en Cloudflare R2
            $pdfResult = DocumentPdfService::generateAndVaultDocument((int)$docId);
            // SOL-0496: Excluir binario PDF crudo (%PDF-1.4) para evitar fallo JSON_ERROR_UTF8 en json_encode
            if (is_array($pdfResult)) {
                unset($pdfResult['pdf_binary']);
            }

            jsonResponse(true, [
                'document_id' => $docId,
                'codigo_verificacion' => $verifCode,
                'precio_base' => (int)$tpl['precio_base'],
                'precio_extra_por_firmante' => $precioExtraPorFirmante,
                'precio_upgrade_fea' => $precioUpgradeFea,
                'tipo_firma' => $tipoFirma,
                'suplemento_fea' => $suplementoFea,
                'firmantes_count' => $numFirmantes,
                'precio_total' => $montoTotal,
                'precio' => $montoTotal,
                'pdf_vault' => $pdfResult,
                'message' => 'Borrador creado y PDF sellado en Cloudflare R2'
            ]);
            break;

        // 5. Diagnóstico de contrato con IA (Smart Legal Check)
        case 'ai_audit_contract':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonResponse(false, null, 'Método no permitido', 405);
            $payload = json_decode(file_get_contents('php://input'), true);
            $text = trim($payload['contract_text'] ?? '');
            if (empty($text)) jsonResponse(false, null, 'Texto del contrato no proporcionado', 400);

            $aiService = new GeminiLegalService();
            $result = $aiService->analyzeContractText($text);
            jsonResponse(true, $result);
            break;

        // 6. Redacción libre de contrato con IA (Smart Drafter)
        case 'ai_draft_contract':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonResponse(false, null, 'Método no permitido', 405);
            $payload = json_decode(file_get_contents('php://input'), true);
            $prompt = trim($payload['prompt'] ?? '');
            if (empty($prompt)) jsonResponse(false, null, 'Instrucción o prompt no proporcionado', 400);

            $aiService = new GeminiLegalService();
            $result = $aiService->draftContractFromPrompt($prompt, $payload['parameters'] ?? []);
            jsonResponse(true, $result);
            break;

        // 6b. Redacción asistida de una cláusula adicional (SOL-0520)
        case 'ai_suggest_clause':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonResponse(false, null, 'Método no permitido', 405);
            $payload = json_decode(file_get_contents('php://input'), true);
            $idea = trim((string)($payload['idea'] ?? ''));
            $tplTitle = trim((string)($payload['template_title'] ?? 'Instrumento Privado'));
            if (mb_strlen($idea, 'UTF-8') < 5) {
                jsonResponse(false, null, 'Describe brevemente qué deseas regular en la cláusula (mínimo 5 caracteres).', 400);
            }
            $aiService = new GeminiLegalService();
            $result = $aiService->suggestCustomClause($idea, $tplTitle);
            jsonResponse(true, $result);
            break;

        // 6c. Vista previa exacta 1:1 de cláusulas del PDF para el Visor en Vivo (SOL-0521)
        case 'preview_clauses':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonResponse(false, null, 'Método no permitido', 405);
            $payload = json_decode(file_get_contents('php://input'), true);
            $slug = trim((string)($payload['template_slug'] ?? ''));
            if ($slug === '') jsonResponse(false, null, 'template_slug requerido', 400);
            $formData = is_array($payload['form_data'] ?? null) ? $payload['form_data'] : [];
            $docMeta = [
                'titulo' => (string)($payload['template_nombre'] ?? 'Instrumento Privado'),
                'template_nombre' => (string)($payload['template_nombre'] ?? 'Instrumento Privado'),
            ];
            $clauses = DocumentPdfService::previewClauses($slug, $formData, $docMeta);
            jsonResponse(true, ['clauses' => $clauses]);
            break;

        // 7. Carga de Documento Propio (PDF externo)
        case 'upload_custom_document':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(false, null, 'Método no permitido', 405);
            }

            $payload = json_decode(file_get_contents('php://input'), true);
            if (!$payload || empty($payload['pdf_base64']) || empty($payload['titulo'])) {
                jsonResponse(false, null, 'Datos incompletos. Se requiere título y archivo PDF.', 400);
            }

            $binaryPdf = base64_decode($payload['pdf_base64']);
            if (!$binaryPdf || strlen($binaryPdf) < 10) {
                jsonResponse(false, null, 'Archivo PDF inválido o corrupto.', 400);
            }

            // Validar que empiece con %PDF
            if (substr($binaryPdf, 0, 4) !== '%PDF') {
                jsonResponse(false, null, 'El archivo cargado no tiene encabezado de formato PDF legítimo.', 400);
            }

            // Validar tamaño máximo real (15 MB)
            if (strlen($binaryPdf) > 15 * 1024 * 1024) {
                jsonResponse(false, null, 'El archivo PDF supera el límite máximo permitido de 15 MB. Comprímelo antes de subirlo.', 400);
            }

            // Rechazar PDFs cifrados o protegidos con contraseña (impide estampado FirmaYa)
            if (preg_match('/\/Encrypt\b/', $binaryPdf)) {
                jsonResponse(false, null, 'El archivo PDF está protegido con contraseña o restricciones de cifrado. Quita la clave antes de subirlo.', 400);
            }

            // Verificar que contenga al menos una página válida
            if (!preg_match('/\/Type\s*\/Page\b/', $binaryPdf) && !preg_match('/\/Count\s+[1-9]/', $binaryPdf)) {
                jsonResponse(false, null, 'El archivo PDF no contiene páginas legibles o está dañado.', 400);
            }

            $sessionUser = AuthService::getCurrentUser();
            $currentUserId = $sessionUser ? (int)$sessionUser['id'] : null;

            $sha256 = !empty($payload['sha256']) ? strtolower($payload['sha256']) : hash('sha256', $binaryPdf);
            $fileName = !empty($payload['file_name']) ? basename($payload['file_name']) : 'documento_propio.pdf';
            $titulo = trim($payload['titulo']);

            // Obtener configuración de precios para documento propio
            $precioBaseUpload = 7990;
            $stmtBaseUpload = $pdo->prepare("SELECT value FROM system_settings WHERE key = 'precio_base_subir_pdf'");
            $stmtBaseUpload->execute();
            $valBase = $stmtBaseUpload->fetchColumn();
            if ($valBase !== false && is_numeric($valBase)) {
                $precioBaseUpload = (int)$valBase;
            }

            $precioExtraPorFirmante = 2990;
            $stmtExtra = $pdo->prepare("SELECT value FROM system_settings WHERE key = 'precio_firma_extra'");
            $stmtExtra->execute();
            $valExtra = $stmtExtra->fetchColumn();
            if ($valExtra !== false && is_numeric($valExtra)) {
                $precioExtraPorFirmante = (int)$valExtra;
            }

            $precioUpgradeFea = 2990;
            $stmtFea = $pdo->prepare("SELECT value FROM system_settings WHERE key = 'precio_upgrade_fea'");
            $stmtFea->execute();
            $valFea = $stmtFea->fetchColumn();
            if ($valFea !== false && is_numeric($valFea)) {
                $precioUpgradeFea = (int)$valFea;
            }

            $tipoFirma = strtoupper(trim($payload['tipo_firma'] ?? 'FES'));
            if (!in_array($tipoFirma, ['FES', 'FEA'])) {
                $tipoFirma = 'FES';
            }

            $rawSigners = (!empty($payload['signers']) && is_array($payload['signers'])) ? $payload['signers'] : [];
            // SOL-0526: Bloquear FEA si algún firmante utiliza Pasaporte / Documento Extranjero
            if ($tipoFirma === 'FEA') {
                foreach ($rawSigners as $sCheck) {
                    if (strtoupper(trim($sCheck['tipo_documento'] ?? 'RUT')) === 'PASAPORTE') {
                        jsonResponse(false, null, 'Los firmantes con Pasaporte o Documento Extranjero solo pueden utilizar Firma Electrónica Simple (FES). La Firma Avanzada (FEA) requiere Cédula de Identidad chilena y ClaveÚnica.', 400);
                    }
                }
            }
            $numSigners = count($rawSigners);
            $extraSigners = max(0, $numSigners - 1);
            $suplementoFea = ($tipoFirma === 'FEA') ? $precioUpgradeFea : 0;
            $montoTotal = $precioBaseUpload + ($extraSigners * $precioExtraPorFirmante) + $suplementoFea;

            // Generar código único de verificación: SN-XXXX-XXXX
            $verifCode = 'SN-' . strtoupper(substr(md5(uniqid(mt_rand(), true)), 0, 4)) . '-' . strtoupper(substr(md5(uniqid(mt_rand(), true)), 4, 4));
            $r2Key = "documents/{$verifCode}.pdf";

            // Guardar en Cloudflare R2
            $r2Adapter = new StorageR2Adapter();
            $r2Upload = $r2Adapter->uploadDocument($r2Key, $binaryPdf, 'application/pdf');

            // Determinar si hay template o asociar a NULL
            $stmtInsert = $pdo->prepare("INSERT INTO documents (user_id, codigo_verificacion, template_id, titulo, estado, pdf_r2_key, pdf_sha256, datos_formulario, tipo_firma, monto_pagado, estado_pago) VALUES (?, ?, NULL, ?, 'PENDIENTE_FIRMAS', ?, ?, ?, ?, ?, 'PENDIENTE')");
            $formData = [
                'tipo_origen' => 'DOCUMENTO_PROPIO_PDF',
                'nombre_archivo_original' => $fileName,
                'tamano_bytes' => strlen($binaryPdf),
                'r2_subida_exitosa' => ($r2Upload !== false),
                'precio_base' => $precioBaseUpload,
                'precio_extra_por_firmante' => $precioExtraPorFirmante,
                'precio_upgrade_fea' => $precioUpgradeFea,
                'tipo_firma' => $tipoFirma,
                'suplemento_fea' => $suplementoFea,
                'firmantes_total' => $numSigners
            ];
            $stmtInsert->execute([
                $currentUserId,
                $verifCode,
                $titulo,
                $r2Key,
                $sha256,
                json_encode($formData, JSON_UNESCAPED_UNICODE),
                $tipoFirma,
                $montoTotal
            ]);

            $docId = $pdo->lastInsertId();

            // Insertar firmantes asociados con soporte de Pasaporte y Representante Legal
            $insertedSigners = [];
            if (!empty($rawSigners)) {
                $stmtSig = $pdo->prepare("INSERT INTO document_signers (document_id, rol_firmante, rut, tipo_documento, numero_identificacion, pais_emisor, nombre_completo, es_representante, empresa_razon_social, empresa_rut, email, telefono, token_acceso) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                foreach ($rawSigners as $s) {
                    $token = bin2hex(random_bytes(24));
                    $rol = !empty($s['rol']) ? trim($s['rol']) : 'Parte Firmante';
                    $tipoDoc = !empty($s['tipo_documento']) ? strtoupper(trim($s['tipo_documento'])) : 'RUT';
                    $numId = !empty($s['numero_identificacion']) ? trim($s['numero_identificacion']) : (!empty($s['rut']) ? trim($s['rut']) : '');
                    $pais = !empty($s['pais_emisor']) ? trim($s['pais_emisor']) : 'Chile';
                    $nombre = !empty($s['nombre']) ? trim($s['nombre']) : '';
                    $email = !empty($s['email']) ? trim($s['email']) : '';
                    $tel = !empty($s['telefono']) ? trim($s['telefono']) : '';
                    $esRep = !empty($s['es_representante']) ? 1 : 0;
                    $empresaRazon = !empty($s['empresa_razon_social']) ? trim($s['empresa_razon_social']) : null;
                    $empresaRut = !empty($s['empresa_rut']) ? trim($s['empresa_rut']) : null;

                    if (!empty($numId) || !empty($nombre)) {
                        $stmtSig->execute([
                            $docId,
                            $rol,
                            $numId,
                            $tipoDoc,
                            $numId,
                            $pais,
                            $nombre,
                            $esRep,
                            $empresaRazon,
                            $empresaRut,
                            $email,
                            $tel,
                            $token
                        ]);
                        $insertedSigners[] = [
                            'rol' => $rol,
                            'tipo_documento' => $tipoDoc,
                            'numero_identificacion' => $numId,
                            'pais_emisor' => $pais,
                            'nombre' => $nombre,
                            'es_representante' => (bool)$esRep,
                            'empresa_razon_social' => $empresaRazon,
                            'empresa_rut' => $empresaRut,
                            'email' => $email,
                            'telefono' => $tel
                        ];
                    }
                }
            }

            jsonResponse(true, [
                'document_id' => $docId,
                'codigo_verificacion' => $verifCode,
                'titulo' => $titulo,
                'sha256' => $sha256,
                'r2_key' => $r2Key,
                'precio_base' => $precioBaseUpload,
                'precio_extra_por_firmante' => $precioExtraPorFirmante,
                'precio_upgrade_fea' => $precioUpgradeFea,
                'tipo_firma' => $tipoFirma,
                'suplemento_fea' => $suplementoFea,
                'signers_count' => count($insertedSigners),
                'precio' => $montoTotal,
                'precio_total' => $montoTotal,
                'signers' => $insertedSigners,
                'message' => 'Documento PDF propio recibido, auditado criptográficamente y custodiado en Cloudflare R2'
            ]);
            break;

        // 8. Obtener configuraciones de precios y tarifas
        case 'get_pricing_settings':
            $stmt = $pdo->query("SELECT * FROM system_settings");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $settings = [];
            foreach ($rows as $r) {
                $settings[$r['key']] = $r['value'];
            }
            jsonResponse(true, [
                'precio_firma_extra' => (int)($settings['precio_firma_extra'] ?? 2990),
                'precio_base_subir_pdf' => (int)($settings['precio_base_subir_pdf'] ?? 7990),
                'precio_upgrade_fea' => (int)($settings['precio_upgrade_fea'] ?? 2990),
                'all' => $settings
            ]);
            break;

        // 9. Actualizar precio de plantilla o precio de firma extra
        case 'update_pricing':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(false, null, 'Método no permitido', 405);
            }
            $payload = json_decode(file_get_contents('php://input'), true);
            if (!$payload) jsonResponse(false, null, 'Datos inválidos', 400);

            if (isset($payload['precio_firma_extra'])) {
                $val = (int)$payload['precio_firma_extra'];
                $stmt = $pdo->prepare("INSERT INTO system_settings (key, value, updated_at) VALUES ('precio_firma_extra', ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = CURRENT_TIMESTAMP");
                $stmt->execute([$val]);
            }

            if (isset($payload['precio_base_subir_pdf'])) {
                $val = (int)$payload['precio_base_subir_pdf'];
                $stmt = $pdo->prepare("INSERT INTO system_settings (key, value, updated_at) VALUES ('precio_base_subir_pdf', ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = CURRENT_TIMESTAMP");
                $stmt->execute([$val]);
            }

            if (isset($payload['precio_upgrade_fea'])) {
                $val = (int)$payload['precio_upgrade_fea'];
                $stmt = $pdo->prepare("INSERT INTO system_settings (key, value, updated_at) VALUES ('precio_upgrade_fea', ?, CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = CURRENT_TIMESTAMP");
                $stmt->execute([$val]);
            }

            if (isset($payload['templates']) && is_array($payload['templates'])) {
                $stmtUpdTpl = $pdo->prepare("UPDATE templates SET precio_base = ? WHERE id = ?");
                foreach ($payload['templates'] as $t) {
                    if (isset($t['id']) && isset($t['precio_base'])) {
                        $stmtUpdTpl->execute([(int)$t['precio_base'], (int)$t['id']]);
                    }
                }
            }

            jsonResponse(true, ['message' => 'Tarifas y precios actualizados exitosamente']);
            break;

        // 9B. Estampar Firma de Compareciente con Orquestador Multi-Proveedor (FirmaYa Spot v140.0.0 / FES BPO / Keystone Vault — SOL-0503)
        case 'sign_document_signer':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(false, null, 'Método no permitido', 405);
            }
            $payload = json_decode(file_get_contents('php://input'), true);
            $signerId = (int)($payload['signer_id'] ?? 0);

            if ($signerId <= 0) {
                jsonResponse(false, null, 'ID de firmante requerido', 400);
            }

            $stmtSig = $pdo->prepare("
                SELECT s.*, d.tipo_firma, d.codigo_verificacion, d.pdf_r2_key, d.titulo, d.template_id
                FROM document_signers s
                JOIN documents d ON s.document_id = d.id
                WHERE s.id = ?
            ");
            $stmtSig->execute([$signerId]);
            $signer = $stmtSig->fetch(PDO::FETCH_ASSOC);

            if (!$signer) {
                jsonResponse(false, null, 'Firmante no encontrado', 404);
            }

            if ($signer['estado_firma'] === 'FIRMADO') {
                jsonResponse(true, ['already_signed' => true, 'message' => 'El compareciente ya se encuentra firmado.']);
            }

            $docId = (int)$signer['document_id'];
            $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
            $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
            $tipoFirma = strtoupper(trim((string)($signer['tipo_firma'] ?: 'FES')));

            require_once __DIR__ . '/../src/Services/Signing/SigningManager.php';
            require_once __DIR__ . '/../src/Services/Signing/SignatureFinalizerService.php';
            $signingMgr = new \Services\Signing\SigningManager();

            $pdfBinary = \Services\Signing\SignatureFinalizerService::fetchCurrentDocumentPdf($docId, $signer['pdf_r2_key'] ?? null);

            $isHttpsHost = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ((int)($_SERVER['SERVER_PORT'] ?? 80) === 443);
            $curHost = !empty($_SERVER['HTTP_HOST']) ? (($isHttpsHost ? 'https://' : 'http://') . $_SERVER['HTTP_HOST']) : 'https://sinnotario.cl';

            $signResult = $signingMgr->processSigner(
                $docId,
                $signer,
                $pdfBinary ?: '%PDF-1.4',
                $tipoFirma,
                [
                    'base_url'     => $curHost,
                    'redirect_url' => "{$curHost}/firmar.php?code={$signer['codigo_verificacion']}",
                    'serie'        => $payload['serie'] ?? '',
                    'birthdate'    => $payload['birthdate'] ?? ''
                ]
            );

            // CASO A: Flujo Asíncrono Regulatorio FEA Spot v140.0.0 (Requiere redirección a signup_url en FirmaYa)
            if (!empty($signResult['requires_redirect']) && !empty($signResult['signup_url'])) {
                $pdo->prepare("UPDATE document_signers SET estado_firma = 'EN_PROCESO_FEA', metodo_firma = 'FEA_CLAVEUNICA_SPOT' WHERE id = ? AND estado_firma != 'FIRMADO'")
                    ->execute([$signerId]);

                jsonResponse(true, [
                    'signer_id' => $signerId,
                    'document_id' => $docId,
                    'requires_redirect' => true,
                    'simulated' => !empty($signResult['simulated']),
                    'estado_firma' => 'EN_PROCESO_FEA',
                    'metodo_firma' => 'FEA_CLAVEUNICA_SPOT',
                    'provider' => $signResult['provider'] ?? 'idok_firmaya',
                    'session_token' => $signResult['session_token'] ?? null,
                    'transaction_id' => $signResult['transaction_id'] ?? null,
                    'signup_url' => $signResult['signup_url'],
                    'auth_url' => $signResult['signup_url'],
                    'message' => $signResult['message'] ?? 'Redirigiendo a enrolamiento ClaveÚnica + VIMP en FirmaYa.'
                ]);
            }

            // CASO B: Firma Síncrona M2M (FES BpoWsFes-0.1 con Time Stamping X.509 o Keystone Vault)
            $providerPdf = (!empty($signResult['signed_pdf']) && empty($signResult['simulated'])) ? $signResult['signed_pdf'] : null;
            unset($signResult['signed_pdf']); // No almacenar binario crudo dentro del JSON de evidencia_firma

            $metodoRegistrado = $signResult['metodo_firma'] ?? (($tipoFirma === 'FEA') ? 'FEA_KEYSTONE_SIM' : 'FES_FIRMAYA');

            $finalInfo = \Services\Signing\SignatureFinalizerService::completeSignerSignature(
                $signerId,
                $metodoRegistrado,
                $signResult,
                $providerPdf,
                $ip,
                $ua
            );

            jsonResponse(true, [
                'signer_id' => $signerId,
                'document_id' => $docId,
                'requires_redirect' => false,
                'estado_firma' => 'FIRMADO',
                'metodo_firma' => $metodoRegistrado,
                'provider' => $signResult['provider'] ?? 'idok_firmaya',
                'transaction_id' => $signResult['transaction_id'] ?? null,
                'documento_completado' => $finalInfo['documento_completado'],
                'message' => $signResult['message'] ?? 'Firma electrónica estampada exitosamente.'
            ]);
            break;

        // 9C. Webhook Callback Push Oficial desde FirmaYa Business API Spot v140.0.0 (Sección 6.2 — Paso 5 y 6)
        // Recibe POST JSON: { "id": "<mxml_id>", "rut": "12345678-9" }
        case 'firmaya_callback':
        case 'webhook_firmaya_spot':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(false, null, 'Método no permitido. Callback espera HTTP POST.', 405);
            }

            $rawBody = file_get_contents('php://input');
            $cbData = json_decode((string)$rawBody, true);
            $mxmlId = trim((string)($cbData['id'] ?? ($cbData['mxml_id'] ?? '')));
            $rawRut = trim((string)($cbData['rut'] ?? ''));

            if ($mxmlId === '' || $rawRut === '') {
                jsonResponse(false, null, 'Parámetros requeridos en callback: id (mxml_id) y rut.', 422);
            }

            require_once __DIR__ . '/../src/Services/Signing/IdokFirmaYaProvider.php';
            require_once __DIR__ . '/../src/Services/Signing/SignatureFinalizerService.php';

            $normRut = \Services\Signing\IdokFirmaYaProvider::formatRutForFirmaYa($rawRut);

            // 1. Localizar la sesión Spot activa por mxml_id exacto o por RUT reciente
            $stSpot = $pdo->prepare("
                SELECT * FROM firmaya_spot_sessions
                WHERE mxml_id = ?
                   OR (rut_formatted = ? AND status IN ('SIGN_READY', 'ENROLLED', 'INVITED', 'SIGNED'))
                ORDER BY CASE WHEN mxml_id = ? THEN 0 ELSE 1 END, id DESC
                LIMIT 1
            ");
            $stSpot->execute([$mxmlId, $normRut, $mxmlId]);
            $spotRow = $stSpot->fetch(PDO::FETCH_ASSOC);

            if (!$spotRow) {
                error_log("FirmaYa Callback: no se encontró sesión Spot para mxml_id={$mxmlId} rut={$normRut}");
                jsonResponse(false, null, 'Sesión Spot no localizada para el mxml_id/RUT informado.', 404);
            }

            $fyProvider = new \Services\Signing\IdokFirmaYaProvider();
            $downloadedPdf = null;
            $cveAllowed = false;

            // 2. Paso 6: Descargar PDF firmado (pdf64) desde POST corp/groups/download_document
            if ((int)($spotRow['is_simulated'] ?? 0) === 0 && $fyProvider->isConfiguredFEA()) {
                $downloadedPdf = $fyProvider->downloadSpotDocument($mxmlId);

                if ($fyProvider->isCveEnabled()) {
                    try {
                        $cveResp = $fyProvider->setSpotCveVerification($mxmlId, true);
                        $cveAllowed = !empty($cveResp['cve_verification_allowed']);
                    } catch (\Throwable $eCveCb) {
                        error_log("Aviso CVE en callback FirmaYa mxml_id={$mxmlId}: " . $eCveCb->getMessage());
                    }
                }
            }

            $pdo->prepare("
                UPDATE firmaya_spot_sessions
                SET mxml_id = ?,
                    status = 'SIGNED',
                    cve_enabled = CASE WHEN ? = 1 THEN 1 ELSE cve_enabled END,
                    raw_callback_json = ?,
                    signed_at = COALESCE(signed_at, CURRENT_TIMESTAMP),
                    updated_at = CURRENT_TIMESTAMP
                WHERE id = ?
            ")->execute([$mxmlId, $cveAllowed ? 1 : 0, (string)$rawBody, (int)$spotRow['id']]);

            $cbFinal = \Services\Signing\SignatureFinalizerService::completeSignerSignature(
                (int)$spotRow['signer_id'],
                'FEA_CLAVEUNICA_SPOT',
                [
                    'simulated' => (bool)$spotRow['is_simulated'],
                    'provider' => 'idok_firmaya',
                    'api_version' => '140.0.0',
                    'source' => 'firmaya_webhook_callback',
                    'group_id' => $spotRow['group_id'],
                    'mxml_id' => $mxmlId,
                    'rut' => $normRut,
                    'cve_verification_allowed' => $cveAllowed
                ],
                $downloadedPdf,
                $_SERVER['REMOTE_ADDR'] ?? 'firmaya-webhook',
                $_SERVER['HTTP_USER_AGENT'] ?? 'FirmaYa-Webhook'
            );

            jsonResponse(true, [
                'received' => true,
                'mxml_id' => $mxmlId,
                'rut' => $normRut,
                'document_id' => $cbFinal['document_id'],
                'documento_completado' => $cbFinal['documento_completado']
            ]);
            break;

        // ==========================================
        // MÓDULO DE AUTENTICACIÓN Y CLIENTES (PORTAL)
        // ==========================================

        // 10. Login con Email y Contraseña (SOL-0339: Rate Limiting)
        case 'auth_login':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(false, null, 'Método no permitido', 405);
            }

            // Rate Limit por IP (máx 10 intentos en 15 minutos)
            $rlLogin = RateLimiter::hit('login_ip', null, 10, 900);
            if (!$rlLogin['allowed']) {
                jsonResponse(false, null, 'Demasiados intentos fallidos de inicio de sesión. Por seguridad, tu acceso está pausado por ' . ceil($rlLogin['retry_after'] / 60) . ' minutos.', 429);
            }

            $input = json_decode(file_get_contents('php://input'), true);
            $email = trim($input['email'] ?? '');
            $password = $input['password'] ?? '';
            $remember = !empty($input['remember']);

            // Rate Limit por cuenta de email (máx 5 intentos en 15 minutos)
            if (!empty($email)) {
                $rlEmail = RateLimiter::hit('login_account', strtolower($email), 5, 900);
                if (!$rlEmail['allowed']) {
                    jsonResponse(false, null, 'Demasiados intentos sobre esta cuenta. Por favor espera ' . ceil($rlEmail['retry_after'] / 60) . ' minutos.', 429);
                }
            }

            try {
                $sessionData = AuthService::loginWithPassword($email, $password, $remember);
                RateLimiter::clear('login_account', strtolower($email));
                jsonResponse(true, $sessionData);
            } catch (Exception $e) {
                jsonResponse(false, null, $e->getMessage(), 401);
            }
            break;

        // 10b. Verificación de Código 2FA WhatsApp OTP (SOL-0123 / SOL-0339)
        case 'auth_verify_otp':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(false, null, 'Método no permitido', 405);
            }

            $input = json_decode(file_get_contents('php://input'), true);
            $email = trim($input['email'] ?? '');
            $otp = trim($input['otp_code'] ?? '');

            // Rate Limit de verificación OTP (máx 5 intentos de validación por correo en 5 minutos)
            $rlOtp = RateLimiter::hit('verify_otp', strtolower($email), 5, 300);
            if (!$rlOtp['allowed']) {
                jsonResponse(false, null, 'Has superado el límite de intentos para este código OTP. Por favor solicita un nuevo código.', 429);
            }

            try {
                $sessionData = AuthService::verifyOtp($email, $otp);
                RateLimiter::clear('verify_otp', strtolower($email));
                RateLimiter::clear('login_ip');
                jsonResponse(true, $sessionData);
            } catch (Exception $e) {
                jsonResponse(false, null, $e->getMessage(), 400);
            }
            break;

        // 10c. Reenvío de Código 2FA OTP (WhatsApp / Email - SOL-0127 / SOL-0339)
        case 'auth_resend_otp':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(false, null, 'Método no permitido', 405);
            }

            $input = json_decode(file_get_contents('php://input'), true);
            $email = trim($input['email'] ?? '');
            $channel = $input['channel'] ?? null;

            // Rate Limit de reenvío de OTP (máx 3 reenvíos cada 10 minutos para prevenir spam/abuso)
            $rlResend = RateLimiter::hit('resend_otp', strtolower($email), 3, 600);
            if (!$rlResend['allowed']) {
                jsonResponse(false, null, 'Has solicitado demasiados reenvíos. Por favor espera ' . ceil($rlResend['retry_after'] / 60) . ' minutos antes de pedir otro código.', 429);
            }

            try {
                $resData = AuthService::resendOtp($email, $channel);
                jsonResponse(true, $resData);
            } catch (Exception $e) {
                jsonResponse(false, null, $e->getMessage(), 400);
            }
            break;

        // 11. Registro de nuevo usuario (Soporta Persona y Empresa - SOL-0344)
        case 'auth_register':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(false, null, 'Método no permitido', 405);
            }
            $input = json_decode(file_get_contents('php://input'), true);
            $nombre = $input['nombre'] ?? '';
            $apellido = $input['apellido'] ?? '';
            $email = $input['email'] ?? '';
            $password = $input['password'] ?? '';
            $rut = $input['rut'] ?? null;
            $telefono = $input['telefono'] ?? null;
            $empresaRazonSocial = $input['empresa_razon_social'] ?? null;
            $empresaRut = $input['empresa_rut'] ?? null;
            $giroComercial = $input['giro_comercial'] ?? null;
            $repLegalRut = $input['rep_legal_rut'] ?? null;

            try {
                $sessionData = AuthService::registerUser(
                    $nombre, $apellido, $email, $password, $rut, $telefono,
                    $empresaRazonSocial, $empresaRut, $giroComercial, $repLegalRut
                );
                jsonResponse(true, $sessionData);
            } catch (Exception $e) {
                jsonResponse(false, null, $e->getMessage(), 400);
            }
            break;

        // 12. Autenticación con Google (One Tap / GIS OAuth)
        case 'auth_google':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(false, null, 'Método no permitido', 405);
            }
            $input = json_decode(file_get_contents('php://input'), true);
            $credential = $input['credential'] ?? '';

            try {
                $sessionData = AuthService::loginWithGoogle($credential);
                jsonResponse(true, $sessionData);
            } catch (Exception $e) {
                jsonResponse(false, null, $e->getMessage(), 400);
            }
            break;

        // 12b. Solicitar restablecimiento de contraseña (Forgot Password)
        case 'auth_forgot_password':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(false, null, 'Método no permitido', 405);
            }
            $input = json_decode(file_get_contents('php://input'), true);
            $email = $input['email'] ?? '';

            try {
                AuthService::requestPasswordReset($email);
                jsonResponse(true, ['message' => 'Si el correo está registrado, recibirás un enlace de recuperación en los próximos minutos.']);
            } catch (Exception $e) {
                jsonResponse(false, null, $e->getMessage(), 400);
            }
            break;

        // 12c. Restablecer contraseña con token
        case 'auth_reset_password':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(false, null, 'Método no permitido', 405);
            }
            $input = json_decode(file_get_contents('php://input'), true);
            $token = $input['token'] ?? '';
            $password = $input['password'] ?? '';

            try {
                AuthService::resetPasswordWithToken($token, $password);
                jsonResponse(true, ['message' => 'Tu contraseña ha sido restablecida exitosamente. Ya puedes iniciar sesión.']);
            } catch (Exception $e) {
                jsonResponse(false, null, $e->getMessage(), 400);
            }
            break;

        // 13. Obtener usuario autenticado actual
        case 'auth_current_user':
            $user = AuthService::getCurrentUser();
            if ($user) {
                jsonResponse(true, $user);
            } else {
                jsonResponse(false, null, 'No hay sesión activa', 401);
            }
            break;

        // 14. Cerrar sesión
        case 'auth_logout':
            AuthService::logout();
            jsonResponse(true, ['message' => 'Sesión cerrada correctamente']);
            break;

        // 15. Obtener documentos del portal privado del cliente
        case 'client_get_documents':
            $user = AuthService::getCurrentUser();
            if (!$user) {
                jsonResponse(false, null, 'Acceso no autorizado', 401);
            }

            // Buscar documentos: cuenta empresa solo por user_id + email corporativo (aislamiento de trámites personales);
            // cuenta personal (NATURAL) también cruza por su RUT en firmantes.
            $userEmail = strtolower(trim((string)$user['email']));
            $userId = (int)$user['id'];
            $isCorpVaultUser = (($user['tipo_persona'] ?? '') === 'JURIDICA') || !empty($user['empresa_rut']) || !empty($user['empresa_razon_social']);
            $userRutNorm = $isCorpVaultUser ? '' : preg_replace('/[^0-9A-Za-z]/', '', strtoupper((string)($user['rut'] ?? '')));

            $stmtDocs = $pdo->prepare("
                SELECT DISTINCT 
                    d.id,
                    d.codigo_verificacion,
                    d.titulo,
                    d.estado,
                    d.monto_pagado,
                    d.estado_pago,
                    d.pdf_r2_key,
                    d.pdf_sha256,
                    d.created_at,
                    t.nombre AS template_nombre,
                    t.categoria AS template_categoria,
                    t.icono AS template_icono
                FROM documents d
                LEFT JOIN templates t ON d.template_id = t.id
                LEFT JOIN document_signers s ON s.document_id = d.id
                WHERE d.user_id = ?
                   OR LOWER(s.email) = ?
                   OR (? != '' AND REPLACE(REPLACE(UPPER(s.rut), '.', ''), '-', '') = ?)
                ORDER BY d.id DESC
            ");
            $stmtDocs->execute([$userId, $userEmail, $userRutNorm, $userRutNorm]);
            $docs = $stmtDocs->fetchAll(PDO::FETCH_ASSOC);

            // Obtener estado de firmantes para cada documento
            foreach ($docs as &$doc) {
                $stmtSig = $pdo->prepare("
                    SELECT 
                        id, rol_firmante, rut, tipo_documento, nombre_completo, 
                        email, telefono, estado_firma, fecha_firma, es_representante,
                        empresa_razon_social, empresa_rut, token_acceso
                    FROM document_signers
                    WHERE document_id = ?
                    ORDER BY orden_firma ASC, id ASC
                ");
                $stmtSig->execute([$doc['id']]);
                $signersRows = $stmtSig->fetchAll(PDO::FETCH_ASSOC);

                $mySignerToken = null;
                $mySignerStatus = null;
                $mySignerRole = null;
                foreach ($signersRows as &$sr) {
                    $srEmail = strtolower(trim((string)($sr['email'] ?? '')));
                    $srRutNorm = preg_replace('/[^0-9A-Za-z]/', '', strtoupper((string)($sr['rut'] ?? '')));
                    $matchesByRut = ($userRutNorm !== '' && $srRutNorm !== '' && $srRutNorm === $userRutNorm);
                    $matchesByEmail = ($userRutNorm === '' || $srRutNorm === '') && ($userEmail !== '' && $srEmail === $userEmail);
                    if ($matchesByRut || $matchesByEmail) {
                        // Si ya encontramos un rol pendiente propio, priorizarlo; si ya firmamos y no hay otro match por RUT, conservar
                        if ($mySignerStatus === null || $sr['estado_firma'] !== 'FIRMADO') {
                            $mySignerToken = $sr['token_acceso'] ?? null;
                            $mySignerStatus = $sr['estado_firma'] ?? null;
                            $mySignerRole = $sr['rol_firmante'] ?? null;
                        }
                    }
                    unset($sr['token_acceso']); // No exponer tokens ajenos en la lista
                }
                unset($sr);

                $doc['signers'] = $signersRows;
                $doc['my_signer_token'] = $mySignerToken;
                $doc['my_signer_status'] = $mySignerStatus;
                $doc['my_signer_role'] = $mySignerRole;
                $doc['is_b2b_doc'] = (strpos((string)($doc['codigo_verificacion'] ?? ''), 'SN-B2B-') === 0);

                // SOL-0502: Vincular orden pagada (si existe) para acceso directo a Comprobante SII desde Mi Bóveda
                $stOrd = $pdo->prepare("SELECT external_reference, mp_payment_id FROM payment_orders WHERE document_id = ? AND estado IN ('PAGADO', 'APROBADO', 'CONCILIADO') ORDER BY id DESC LIMIT 1");
                $stOrd->execute([$doc['id']]);
                $ordRow = $stOrd->fetch(PDO::FETCH_ASSOC);
                $doc['paid_order_ref'] = $ordRow['external_reference'] ?? null;
                $doc['mp_payment_id'] = $ordRow['mp_payment_id'] ?? null;
            }

            jsonResponse(true, [
                'user' => $user,
                'documents' => $docs,
                'total' => count($docs)
            ]);
            break;

        // 16. Actualizar perfil de usuario
        case 'client_update_profile':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(false, null, 'Método no permitido', 405);
            }
            $user = AuthService::getCurrentUser();
            if (!$user) {
                jsonResponse(false, null, 'Acceso no autorizado', 401);
            }

            $input = json_decode(file_get_contents('php://input'), true);
            $nombre = trim($input['nombre'] ?? $user['nombre']);
            $apellido = trim($input['apellido'] ?? $user['apellido']);
            $telefono = trim($input['telefono'] ?? ($user['telefono'] ?? ''));
            $tipoDoc = strtoupper(trim($input['tipo_documento'] ?? ($user['tipo_documento'] ?? 'RUT')));
            if (!in_array($tipoDoc, ['RUT', 'PASAPORTE'], true)) $tipoDoc = 'RUT';
            $rut = trim($input['rut'] ?? ($user['rut'] ?? ''));
            $empresaNombre = trim($input['empresa_razon_social'] ?? ($user['empresa_razon_social'] ?? ''));
            $empresaRut = trim($input['empresa_rut'] ?? ($user['empresa_rut'] ?? ''));

            $stmtUpd = $pdo->prepare("
                UPDATE users 
                SET nombre = ?, apellido = ?, telefono = ?, tipo_documento = ?, rut = ?, empresa_razon_social = ?, empresa_rut = ?, updated_at = datetime('now')
                WHERE id = ?
            ");
            $stmtUpd->execute([$nombre, $apellido, $telefono, $tipoDoc, $rut, $empresaNombre, $empresaRut, $user['id']]);

            // Sincronizar también con companies si el usuario tiene perfil empresa vinculado
            $fullNameRep = trim($nombre . ' ' . $apellido);
            $stmtSyncComp = $pdo->prepare("
                UPDATE companies
                SET razon_social = CASE WHEN ? != '' THEN ? ELSE razon_social END,
                    rut = CASE WHEN ? != '' THEN ? ELSE rut END,
                    rep_legal_nombre = CASE WHEN ? != '' THEN ? ELSE rep_legal_nombre END,
                    rep_legal_rut = CASE WHEN ? != '' THEN ? ELSE rep_legal_rut END,
                    updated_at = datetime('now')
                WHERE user_id = ?
            ");
            $stmtSyncComp->execute([$empresaNombre, $empresaNombre, $empresaRut, $empresaRut, $fullNameRep, $fullNameRep, $rut, $rut, $user['id']]);

            jsonResponse(true, ['message' => 'Perfil actualizado exitosamente']);
            break;

        // ==========================================
        // ENDPOINTS BORRADORES EN PROGRESO (SOL-0531)
        // ==========================================
        case 'save_user_draft':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonResponse(false, null, 'Método no permitido', 405);
            require_once __DIR__ . '/../src/Services/AuthService.php';
            $user = AuthService::getCurrentUser();
            if (!$user) jsonResponse(false, null, 'Debes iniciar sesión para guardar borradores en tu Bóveda.', 401);

            $input = json_decode(file_get_contents('php://input'), true);
            $draftId = (int)($input['draft_id'] ?? 0);
            $slug = trim((string)($input['template_slug'] ?? ''));
            $tplNombre = trim((string)($input['template_nombre'] ?? 'Instrumento Privado'));
            $tituloPers = trim((string)($input['titulo_personalizado'] ?? $tplNombre));
            $stepActual = max(1, min(4, (int)($input['step_actual'] ?? 1)));
            $formDataJson = json_encode($input['form_data'] ?? [], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

            if ($slug === '') jsonResponse(false, null, 'Plantilla no especificada', 400);

            if ($draftId > 0) {
                $stChk = $pdo->prepare("SELECT id FROM user_drafts WHERE id = ? AND user_id = ?");
                $stChk->execute([$draftId, $user['id']]);
                if ($stChk->fetchColumn()) {
                    $stUpd = $pdo->prepare("UPDATE user_drafts SET template_slug = ?, template_nombre = ?, titulo_personalizado = ?, step_actual = ?, form_data_json = ?, updated_at = datetime('now') WHERE id = ? AND user_id = ?");
                    $stUpd->execute([$slug, $tplNombre, $tituloPers, $stepActual, $formDataJson, $draftId, $user['id']]);
                    jsonResponse(true, ['draft_id' => $draftId, 'message' => 'Borrador actualizado en tu Bóveda.']);
                }
            }

            $stIns = $pdo->prepare("INSERT INTO user_drafts (user_id, template_slug, template_nombre, titulo_personalizado, step_actual, form_data_json) VALUES (?, ?, ?, ?, ?, ?)");
            $stIns->execute([$user['id'], $slug, $tplNombre, $tituloPers, $stepActual, $formDataJson]);
            jsonResponse(true, ['draft_id' => (int)$pdo->lastInsertId(), 'message' => 'Borrador guardado en tu Bóveda.']);
            break;

        case 'list_user_drafts':
            require_once __DIR__ . '/../src/Services/AuthService.php';
            $user = AuthService::getCurrentUser();
            if (!$user) jsonResponse(false, null, 'Acceso no autorizado', 401);

            $stList = $pdo->prepare("SELECT id, template_slug, template_nombre, titulo_personalizado, step_actual, created_at, updated_at FROM user_drafts WHERE user_id = ? ORDER BY updated_at DESC, id DESC");
            $stList->execute([$user['id']]);
            jsonResponse(true, ['drafts' => $stList->fetchAll(PDO::FETCH_ASSOC)]);
            break;

        case 'get_user_draft':
            require_once __DIR__ . '/../src/Services/AuthService.php';
            $user = AuthService::getCurrentUser();
            if (!$user) jsonResponse(false, null, 'Acceso no autorizado', 401);

            $draftId = (int)($_GET['draft_id'] ?? 0);
            $stGet = $pdo->prepare("SELECT * FROM user_drafts WHERE id = ? AND user_id = ? LIMIT 1");
            $stGet->execute([$draftId, $user['id']]);
            $row = $stGet->fetch(PDO::FETCH_ASSOC);
            if (!$row) jsonResponse(false, null, 'Borrador no encontrado', 404);

            $row['form_data'] = json_decode((string)$row['form_data_json'], true) ?: [];
            unset($row['form_data_json']);
            jsonResponse(true, ['draft' => $row]);
            break;

        case 'delete_user_draft':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonResponse(false, null, 'Método no permitido', 405);
            require_once __DIR__ . '/../src/Services/AuthService.php';
            $user = AuthService::getCurrentUser();
            if (!$user) jsonResponse(false, null, 'Acceso no autorizado', 401);

            $input = json_decode(file_get_contents('php://input'), true);
            $draftId = (int)($input['draft_id'] ?? 0);
            $stDel = $pdo->prepare("DELETE FROM user_drafts WHERE id = ? AND user_id = ?");
            $stDel->execute([$draftId, $user['id']]);
            jsonResponse(true, ['deleted' => $stDel->rowCount() > 0]);
            break;

        // ==========================================
        // ENDPOINTS B2B EMPRESAS (SOL-0063)
        // ==========================================

        // 18. Obtener datos de empresa del usuario autenticado o crear perfil empresa
        case 'b2b_get_company':
            $user = AuthService::getCurrentUser();
            if (!$user) {
                jsonResponse(false, null, 'Sesión corporativa requerida', 401);
            }
            $userId = $user['id'];

            // 1. Si el usuario ya está asociado a una empresa por user_id, priorizarla directamente
            $stmtDirect = $pdo->prepare("SELECT * FROM companies WHERE user_id = ?");
            $stmtDirect->execute([$userId]);
            $company = $stmtDirect->fetch(PDO::FETCH_ASSOC);

            // 2. Si no, buscar por rut o crear según corresponda
            if (!$company) {
                $rutEmpresa = isset($_GET['rut']) ? trim($_GET['rut']) : ($user['empresa_rut'] ?? '78.089.686-8');
                $razonSocial = isset($_GET['razon_social']) ? trim($_GET['razon_social']) : ($user['empresa_razon_social'] ?? 'Keystone Advisors SpA');

                $company = B2BService::getOrCreateCompany($userId, [
                    'rut' => $rutEmpresa,
                    'razon_social' => $razonSocial,
                    'rep_legal_nombre' => ($user['nombre'] . ' ' . $user['apellido']),
                    'rep_legal_rut' => $user['rut'] ?? '17.297.004-4',
                    'rep_legal_email' => $user['email'] ?? 'contacto@sinnotario.cl'
                ]);
            }

            // Obtener historial de lotes emitidos
            $stmtBatches = $pdo->prepare("
                SELECT b.*, 
                       (SELECT COUNT(*) FROM b2b_batch_items WHERE batch_id = b.id AND status = 'FIRMADO') as firmados_count
                FROM b2b_batches b
                WHERE b.company_id = ? OR (b.user_id IS NOT NULL AND b.user_id = ?)
                ORDER BY b.id DESC
                LIMIT 20
            ");
            $stmtBatches->execute([$company['id'], $userId]);
            $batches = $stmtBatches->fetchAll(PDO::FETCH_ASSOC);

            jsonResponse(true, [
                'company' => $company,
                'batches' => $batches
            ]);
            break;

        // 19. Cargar y validar lote de nómina masiva
        case 'b2b_upload_batch':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(false, null, 'Método no permitido', 405);
            }

            $user = AuthService::getCurrentUser();
            $userId = $user ? $user['id'] : null;

            $input = json_decode(file_get_contents('php://input'), true);
            if (!$input) {
                jsonResponse(false, null, 'Payload JSON requerido', 400);
            }

            $titulo = trim($input['titulo'] ?? ('Lote Nómina - ' . date('d/m/Y H:i')));
            $templateSlug = trim($input['template_slug'] ?? 'contrato-individual-trabajo');
            $rows = $input['rows'] ?? [];

            if (empty($rows) || !is_array($rows)) {
                jsonResponse(false, null, 'No se proporcionaron filas para procesar', 400);
            }

            $companyData = $input['company'] ?? [
                'rut' => $user['empresa_rut'] ?? '78.089.686-8',
                'razon_social' => $user['empresa_razon_social'] ?? 'Keystone Advisors SpA',
                'rep_legal_nombre' => $user ? ($user['nombre'] . ' ' . $user['apellido']) : 'Representante Legal',
                'rep_legal_rut' => $user['rut'] ?? '17.297.004-4',
                'rep_legal_email' => !empty($user['email']) ? $user['email'] : 'contacto@sinnotario.cl'
            ];

            $company = B2BService::getOrCreateCompany($userId, $companyData);
            $tipoFirma = strtoupper(trim($input['tipo_firma'] ?? 'FES')) === 'FEA' ? 'FEA' : 'FES';
            $isSimulation = !empty($input['is_simulation']) ? 1 : 0;
            $simulationEmail = !empty($input['simulation_email']) ? trim($input['simulation_email']) : null;
            $batchResult = B2BService::processBatchUpload($userId, $company['id'], $titulo, $templateSlug, $rows, $tipoFirma, $isSimulation, $simulationEmail);

            jsonResponse(true, [
                'batch' => $batchResult,
                'company' => $company
            ]);
            break;

        // 20. Firmar masivamente lote en 1 Clic (Generación de contratos + PDFs con FEA/FES)
        case 'b2b_sign_batch':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(false, null, 'Método no permitido', 405);
            }

            $input = json_decode(file_get_contents('php://input'), true);
            $batchId = (int)($input['batch_id'] ?? 0);

            if ($batchId <= 0) {
                jsonResponse(false, null, 'ID de lote inválido', 400);
            }

            $repLegalData = $input['rep_legal'] ?? [];
            $resSign = B2BService::signBatch($batchId, $repLegalData);

            jsonResponse(true, $resSign);
            break;

        // 20B. Emisión y Difusión Masiva de PDF Único (Reglamento Interno, Ley Karin, EPP)
        case 'b2b_broadcast_pdf':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(false, null, 'Método no permitido', 405);
            }

            $input = json_decode(file_get_contents('php://input'), true);
            $companyId = (int)($input['company_id'] ?? 0);
            $userId = (int)($input['user_id'] ?? 0);
            $titulo = trim($input['titulo'] ?? 'Difusión y Firma Masiva de Documento');
            $categoria = trim($input['categoria'] ?? 'REGLAMENTO_INTERNO');
            $pdfBase64 = $input['pdf_base64'] ?? '';
            $fileName = trim($input['file_name'] ?? 'documento.pdf');
            $workers = $input['workers'] ?? [];
            $repLegal = $input['rep_legal'] ?? [];
            $tipoFirma = strtoupper(trim($input['tipo_firma'] ?? 'FES')) === 'FEA' ? 'FEA' : 'FES';

            if ($companyId <= 0 || empty($pdfBase64) || empty($workers)) {
                jsonResponse(false, null, 'Datos incompletos. Se requiere PDF y lista de trabajadores.', 400);
            }

            try {
                $resBroadcast = B2BService::broadcastPdfBatch($companyId, $userId, $titulo, $categoria, $pdfBase64, $fileName, $workers, $repLegal, $tipoFirma);
                jsonResponse(true, $resBroadcast);
            } catch (Exception $eBroad) {
                jsonResponse(false, null, $eBroad->getMessage(), 400);
            }
            break;

        // 20C. Eliminar lote B2B (SOLO pruebas/simulaciones sin firmas; prohibido eliminar documentos oficiales o firmados)
        case 'b2b_delete_batch':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(false, null, 'Método no permitido', 405);
            }

            $user = AuthService::getCurrentUser();
            if (!$user && empty($_SESSION['admin_auth'])) {
                jsonResponse(false, null, 'Debes iniciar sesión para ejecutar esta acción.', 401);
            }

            $input = json_decode(file_get_contents('php://input'), true);
            $batchId = (int)($input['batch_id'] ?? 0);
            $companyId = (int)($input['company_id'] ?? 0);

            if ($batchId <= 0 || $companyId <= 0) {
                jsonResponse(false, null, 'ID de lote o empresa inválido.', 400);
            }

            // Validar propiedad de la empresa contra el usuario autenticado
            if (empty($_SESSION['admin_auth'])) {
                $stmtOwner = $pdo->prepare("SELECT id FROM companies WHERE id = ? AND user_id = ?");
                $stmtOwner->execute([$companyId, (int)$user['id']]);
                if (!$stmtOwner->fetch()) {
                    jsonResponse(false, null, 'No tienes permisos para gestionar lotes de esta empresa.', 403);
                }
            }

            try {
                $resDel = B2BService::deleteBatch($batchId, $companyId);
                jsonResponse(true, $resDel);
            } catch (Exception $eDel) {
                jsonResponse(false, null, $eDel->getMessage(), 400);
            }
            break;

        // 21. Exportar Lote a Formato Libro Digital DT (Ley N° 21.327)
        case 'b2b_export_dt':
            $batchId = (int)($_GET['batch_id'] ?? 0);
            if ($batchId <= 0) {
                jsonResponse(false, null, 'ID de lote requerido', 400);
            }

            $csvData = B2BService::exportDtCsv($batchId);
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="Libro_Digital_DT_Lote_' . $batchId . '.csv"');
            echo "\xEF\xBB\xBF"; // UTF-8 BOM para Excel
            echo $csvData;
            exit;
            break;

        // 22. Recargar Bolsa Prepagada de Firmas (Vía Mercado Pago o Khipu)
        case 'b2b_recharge_bag':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(false, null, 'Método no permitido', 405);
            }

            $input = json_decode(file_get_contents('php://input'), true);
            $companyId = (int)($input['company_id'] ?? 0);
            $packType = trim($input['pack_type'] ?? 'PACK_50');
            $gateway = strtoupper(trim($input['gateway'] ?? 'MERCADO_PAGO')); // MERCADO_PAGO o KHIPU

            if ($companyId <= 0) {
                jsonResponse(false, null, 'ID de empresa inválido', 400);
            }

            // Obtener datos de la empresa
            $stmtC = $pdo->prepare("SELECT * FROM companies WHERE id = ?");
            $stmtC->execute([$companyId]);
            $company = $stmtC->fetch(PDO::FETCH_ASSOC);

            if (!$company) {
                jsonResponse(false, null, 'Empresa no encontrada', 404);
            }

            $packs = B2BService::getPrepaidPacks();
            if (!isset($packs[$packType])) {
                jsonResponse(false, null, 'Bolsa seleccionada no válida', 400);
            }

            $rawUserId = $_SESSION['user_id'] ?? ($company['user_id'] ?? null);
            $sessionUser = null;
            if (!empty($rawUserId)) {
                $stmtCheckUser = $pdo->prepare("SELECT id FROM users WHERE id = ?");
                $stmtCheckUser->execute([(int)$rawUserId]);
                if ($stmtCheckUser->fetchColumn()) {
                    $sessionUser = (int)$rawUserId;
                }
            }

            if ($gateway === 'KHIPU') {
                require_once __DIR__ . '/../src/Services/KhipuService.php';
                $khipu = new KhipuService();
                if (!$khipu->isEnabled()) {
                    jsonResponse(false, null, 'El medio de pago Khipu se encuentra temporalmente deshabilitado por mantención.', 400);
                }
                if ($khipu->isConfigured()) {
                    $khipuRes = $khipu->createB2BPackPayment($companyId, $packType, $packs[$packType], $company, (int)$sessionUser);
                    jsonResponse(true, $khipuRes);
                }
            }

            // Mercado Pago
            require_once __DIR__ . '/../src/Services/MercadoPagoService.php';
            $mp = new MercadoPagoService();
            if (!$mp->isEnabled()) {
                jsonResponse(false, null, 'El medio de pago Mercado Pago se encuentra temporalmente deshabilitado por mantención.', 400);
            }

            if ($mp->isConfigured()) {
                $prefResult = $mp->createB2BPackPreference($companyId, $packType, $packs[$packType], $company, (int)$sessionUser);
                jsonResponse(true, $prefResult);
            } else {
                // Modo simulador / abono administrativo hasta configurar credenciales en admin.php
                $resRecarga = B2BService::rechargePrepagoBag($companyId, $packType);
                jsonResponse(true, $resRecarga);
            }
            break;

        // 22C. Webhook de Notificaciones de Mercado Pago (IPN & Orders API)
        case 'mp_webhook':
            $inputRaw = file_get_contents('php://input');
            $data = json_decode($inputRaw, true) ?: [];
            $topic = $_GET['topic'] ?? ($_GET['type'] ?? ($data['type'] ?? ($data['action'] ?? 'payment')));
            $id = $_GET['id'] ?? ($_GET['data.id'] ?? ($data['data']['id'] ?? null));

            require_once __DIR__ . '/../src/Services/MercadoPagoService.php';
            $mp = new MercadoPagoService();

            // 1. Notificación tipo Orden (Orders API: order.processed / order)
            if (($topic === 'order' || strpos($topic, 'order') !== false) && $id) {
                try {
                    $orderData = $mp->getOrder((string)$id);
                    if (!empty($orderData['success']) && in_array($orderData['data']['status'] ?? '', ['processed', 'approved'])) {
                        $extRef = $orderData['data']['external_reference'] ?? '';
                        if ($extRef) {
                            MercadoPagoService::processApprovedPayment($extRef, (string)$id, $orderData['data']);
                            error_log("MP Webhook: Orden #{$id} acreditada exitosamente para ref {$extRef}");
                        }
                    }
                } catch (\Throwable $eOrd) {
                    error_log("MP Webhook Error procesando orden #{$id}: " . $eOrd->getMessage());
                }
            }

            // 2. Notificación tipo Pago (Payment API: payment.created / payment.updated)
            if (($topic === 'payment' || strpos($topic, 'payment') !== false) && $id) {
                try {
                    // Consultar detalles oficiales del pago en la API de Mercado Pago
                    $payInfo = $mp->getPayment((int)$id);
                    if (!empty($payInfo['external_reference']) && ($payInfo['status'] ?? '') === 'approved') {
                        MercadoPagoService::processApprovedPayment(
                            $payInfo['external_reference'],
                            (string)$id,
                            $payInfo
                        );
                        error_log("MP Webhook: Pago #{$id} acreditado exitosamente para ref {$payInfo['external_reference']}");
                    }
                } catch (\Throwable $e) {
                    error_log("MP Webhook Error procesando pago #{$id}: " . $e->getMessage());
                }
            }
            jsonResponse(true, ['status' => 'received']);
            break;

        // 22D. Webhook y Notificaciones de Khipu
        case 'khipu_webhook':
            $apiVer = $_POST['api_version'] ?? '';
            $notifToken = $_POST['notification_token'] ?? '';
            if (!empty($notifToken)) {
                error_log("Khipu Webhook recibido: token {$notifToken}");
            }
            echo "OK";
            exit;
            break;

        // 22B. Obtener Catálogo Dinámico de Packs Prepagados
        case 'b2b_get_packs':
            $packs = B2BService::getPrepaidPacks();
            jsonResponse(true, $packs);
            break;

        // 23. Obtener Historial de Facturación y Consumo B2B
        case 'b2b_get_billing_logs':
            $companyId = (int)($_GET['company_id'] ?? 0);
            if ($companyId <= 0) {
                jsonResponse(false, null, 'ID de empresa requerido', 400);
            }

            $stmtLogs = $pdo->prepare("SELECT * FROM b2b_billing_logs WHERE company_id = ? ORDER BY id DESC LIMIT 50");
            $stmtLogs->execute([$companyId]);
            $logs = $stmtLogs->fetchAll(PDO::FETCH_ASSOC);

            jsonResponse(true, $logs);
            break;

        // 24. Obtener Expedientes Digitales de Trabajadores (Paso 2)
        case 'b2b_get_worker_folders':
            $currUserWf = AuthService::getCurrentUser();
            if (empty($currUserWf)) {
                jsonResponse(false, null, 'Debes iniciar sesión como empresa para consultar expedientes.', 401);
            }
            $companyId = (int)($_GET['company_id'] ?? 0);
            if ($companyId <= 0) {
                jsonResponse(false, null, 'ID de empresa requerido', 400);
            }
            if (($currUserWf['role'] ?? '') !== 'admin') {
                $stmtOwnComp = $pdo->prepare("SELECT id FROM companies WHERE id = ? AND (user_id = ? OR (? != '' AND rut = ?) OR LOWER(rep_legal_email) = LOWER(?)) LIMIT 1");
                $rutWf = trim((string)($currUserWf['empresa_rut'] ?? ''));
                $emailWf = trim((string)($currUserWf['email'] ?? ''));
                $stmtOwnComp->execute([$companyId, $currUserWf['id'], $rutWf, $rutWf, $emailWf]);
                if (!$stmtOwnComp->fetchColumn()) {
                    jsonResponse(false, null, 'Acceso denegado: el expediente pertenece a otra empresa.', 403);
                }
            }

            $folders = B2BService::getCompanyWorkerFolders($companyId);
            jsonResponse(true, $folders);
            break;

        // 25. Obtener Detalle de Expediente Digital con sus Documentos
        case 'b2b_get_worker_folder_detail':
            $currUserWfd = AuthService::getCurrentUser();
            if (empty($currUserWfd)) {
                jsonResponse(false, null, 'Debes iniciar sesión como empresa para consultar expedientes.', 401);
            }
            $folderId = (int)($_GET['folder_id'] ?? 0);
            if ($folderId <= 0) {
                jsonResponse(false, null, 'ID de carpeta requerido', 400);
            }

            $detail = B2BService::getWorkerFolderDetail($folderId, $currUserWfd);
            jsonResponse(true, $detail);
            break;

        // 25b. Actualizar Datos de Empresa y Representante Legal (SOL-0522)
        case 'b2b_update_company':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(false, null, 'Método no permitido', 405);
            }
            $currUserUpd = AuthService::getCurrentUser();
            if (empty($currUserUpd)) {
                jsonResponse(false, null, 'Debes iniciar sesión para actualizar los datos de la empresa.', 401);
            }
            $inputUpd = json_decode(file_get_contents('php://input'), true) ?: [];
            $compIdUpd = (int)($inputUpd['company_id'] ?? 0);
            $razonUpd = trim((string)($inputUpd['razon_social'] ?? ''));
            $rutUpd = trim((string)($inputUpd['rut'] ?? ''));
            $giroUpd = trim((string)($inputUpd['giro'] ?? ''));
            $repNomUpd = trim((string)($inputUpd['rep_legal_nombre'] ?? ''));
            $repRutUpd = trim((string)($inputUpd['rep_legal_rut'] ?? ''));
            $repEmailUpd = trim((string)($inputUpd['rep_legal_email'] ?? ''));

            if ($compIdUpd <= 0 || $razonUpd === '' || $rutUpd === '' || $repNomUpd === '') {
                jsonResponse(false, null, 'Razón social, RUT de empresa y nombre del representante son obligatorios.', 400);
            }

            if (($currUserUpd['role'] ?? '') !== 'admin') {
                $stmtChkOwn = $pdo->prepare("SELECT id FROM companies WHERE id = ? AND (user_id = ? OR (? != '' AND rut = ?) OR LOWER(rep_legal_email) = LOWER(?)) LIMIT 1");
                $rutSes = trim((string)($currUserUpd['empresa_rut'] ?? ''));
                $emailSes = trim((string)($currUserUpd['email'] ?? ''));
                $stmtChkOwn->execute([$compIdUpd, $currUserUpd['id'], $rutSes, $rutSes, $emailSes]);
                if (!$stmtChkOwn->fetchColumn()) {
                    jsonResponse(false, null, 'No tienes permisos para modificar esta empresa.', 403);
                }
            }

            $stmtUpdComp = $pdo->prepare("
                UPDATE companies
                SET user_id = COALESCE(user_id, ?),
                    razon_social = ?, rut = ?, giro = ?,
                    rep_legal_nombre = ?, rep_legal_rut = ?, rep_legal_email = ?,
                    updated_at = datetime('now')
                WHERE id = ?
            ");
            $stmtUpdComp->execute([$currUserUpd['id'], $razonUpd, $rutUpd, $giroUpd, $repNomUpd, $repRutUpd, $repEmailUpd, $compIdUpd]);

            // Sincronizar también en users si corresponde al usuario dueño
            $stmtUpdUser = $pdo->prepare("UPDATE users SET empresa_razon_social = ?, empresa_rut = ?, tipo_persona = 'JURIDICA' WHERE id = ?");
            $stmtUpdUser->execute([$razonUpd, $rutUpd, $currUserUpd['id']]);

            $stmtGetComp = $pdo->prepare("SELECT * FROM companies WHERE id = ?");
            $stmtGetComp->execute([$compIdUpd]);
            jsonResponse(true, $stmtGetComp->fetch(PDO::FETCH_ASSOC));
            break;

        // 26. Guardar / Actualizar Plantilla Propia de Empresa (Paso 2)
        case 'b2b_save_company_template':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(false, null, 'Método no permitido', 405);
            }

            $input = json_decode(file_get_contents('php://input'), true);
            $companyId = (int)($input['company_id'] ?? 0);
            $titulo = trim($input['titulo'] ?? '');
            $cuerpo = trim($input['cuerpo_texto'] ?? '');
            $categoria = trim($input['categoria'] ?? 'laboral');
            $tplId = isset($input['template_id']) ? (int)$input['template_id'] : null;

            if ($companyId <= 0 || empty($titulo) || empty($cuerpo)) {
                jsonResponse(false, null, 'Datos obligatorios incompletos (título y cuerpo de contrato requeridos)', 400);
            }

            $resTpl = B2BService::saveCompanyTemplate($companyId, $titulo, $cuerpo, $categoria, $tplId);
            jsonResponse(true, $resTpl);
            break;

        // 27. Obtener Plantillas Propias de la Empresa
        case 'b2b_get_company_templates':
            $companyId = (int)($_GET['company_id'] ?? 0);
            if ($companyId <= 0) {
                jsonResponse(false, null, 'ID de empresa requerido', 400);
            }

            $tpls = B2BService::getCompanyTemplates($companyId);
            jsonResponse(true, $tpls);
            break;

        // 27B. Obtener texto base de plantilla oficial para clonar (SOL-0347)
        case 'b2b_get_official_template_clone':
            $slug = trim($_GET['slug'] ?? 'contrato-individual-trabajo');
            $cloneData = B2BService::getOfficialTemplateCloneText($slug);
            jsonResponse(true, $cloneData);
            break;

        // 28. Configurar WhatsApp Oficial Dedicado de la Empresa
        case 'b2b_update_whatsapp':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(false, null, 'Método no permitido', 405);
            }

            $input = json_decode(file_get_contents('php://input'), true);
            $companyId = (int)($input['company_id'] ?? 0);
            $phone = trim($input['whatsapp_phone'] ?? '');
            $instanceId = trim($input['whatsapp_instance_id'] ?? '');

            if ($companyId <= 0 || empty($phone)) {
                jsonResponse(false, null, 'Teléfono WhatsApp requerido', 400);
            }

            $resWa = B2BService::updateCompanyWhatsApp($companyId, $phone, $instanceId);
            jsonResponse(true, $resWa);
            break;

        // 29. Conectar Instancia WhatsApp de Empresa y Obtener QR
        case 'b2b_get_whatsapp_qr':
            $companyId = (int)($_GET['company_id'] ?? 0);
            if ($companyId <= 0) {
                jsonResponse(false, null, 'ID de empresa requerido', 400);
            }

            // Consultar datos de la empresa para resolver o asignar su instancia dedicada
            $stmtC = $pdo->prepare("SELECT id, rut, razon_social, whatsapp_phone, whatsapp_instance_id FROM companies WHERE id = ?");
            $stmtC->execute([$companyId]);
            $comp = $stmtC->fetch(PDO::FETCH_ASSOC);

            if (!$comp) {
                jsonResponse(false, null, 'Empresa no encontrada', 404);
            }

            $wa = new WhatsAppService();
            $instanceName = !empty($comp['whatsapp_instance_id']) ? $comp['whatsapp_instance_id'] : WhatsAppService::generateInstanceName($comp['id'], $comp['rut']);

            // Si no estaba persistido el instanceId en la BD, guardarlo
            if (empty($comp['whatsapp_instance_id'])) {
                $stmtUp = $pdo->prepare("UPDATE companies SET whatsapp_instance_id = ? WHERE id = ?");
                $stmtUp->execute([$instanceName, $companyId]);
            }

            $qrRes = $wa->getOrConnectInstance($instanceName);
            $qrRes['company_id'] = $companyId;
            $qrRes['instance_name'] = $instanceName;
            jsonResponse(true, $qrRes);
            break;

        // 30. Consultar Estado en Vivo de la Instancia WhatsApp de la Empresa
        case 'b2b_get_whatsapp_status':
            $companyId = (int)($_GET['company_id'] ?? 0);
            if ($companyId <= 0) {
                jsonResponse(false, null, 'ID de empresa requerido', 400);
            }

            $stmtC = $pdo->prepare("SELECT id, rut, whatsapp_instance_id FROM companies WHERE id = ?");
            $stmtC->execute([$companyId]);
            $comp = $stmtC->fetch(PDO::FETCH_ASSOC);

            if (!$comp) {
                jsonResponse(false, null, 'Empresa no encontrada', 404);
            }

            $instanceName = !empty($comp['whatsapp_instance_id']) ? $comp['whatsapp_instance_id'] : WhatsAppService::generateInstanceName($comp['id'], $comp['rut']);
            $wa = new WhatsAppService();
            $statusRes = $wa->getConnectionStatus($instanceName);
            jsonResponse(true, $statusRes);
            break;

        // 31. Desconectar Instancia WhatsApp de la Empresa
        case 'b2b_disconnect_whatsapp':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                jsonResponse(false, null, 'Método no permitido', 405);
            }

            $input = json_decode(file_get_contents('php://input'), true);
            $companyId = (int)($input['company_id'] ?? 0);
            if ($companyId <= 0) {
                jsonResponse(false, null, 'ID de empresa requerido', 400);
            }

            $stmtC = $pdo->prepare("SELECT id, rut, whatsapp_instance_id FROM companies WHERE id = ?");
            $stmtC->execute([$companyId]);
            $comp = $stmtC->fetch(PDO::FETCH_ASSOC);

            if ($comp && !empty($comp['whatsapp_instance_id'])) {
                $wa = new WhatsAppService();
                $wa->disconnectInstance($comp['whatsapp_instance_id']);
            }

            jsonResponse(true, ['message' => 'Instancia desconectada correctamente.']);
            break;

        // 17. Estado de salud / Check
        case 'health':
            $r2 = new StorageR2Adapter();
            $r2Configured = !empty($r2->accountId) && !empty($r2->apiToken);
            jsonResponse(true, [
                'platform' => 'SinNotario.cl',
                'status' => 'operational',
                'database' => 'SQLite 3 connected',
                'r2_vault' => $r2Configured ? 'Ready' : 'Missing credentials',
                'version' => '1.0.0'
            ]);
            break;

        default:
            jsonResponse(false, null, 'Acción no reconocida', 400);
            break;
    }
} catch (Exception $e) {
    jsonResponse(false, null, 'Error interno: ' . $e->getMessage(), 500);
}
