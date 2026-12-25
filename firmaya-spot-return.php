<?php
/**
 * Controlador Puente de Orquestación — FirmaYa Business API Spot v140.0.0 (SOL-0503)
 * SinNotario.cl - Keystone Advisors SpA (Spatial Vault V2)
 *
 * Gestiona los saltos regulatorios obligatorios dentro de la ventana efímera de 10 minutos:
 * 1) `action=enroll_success` (`enroll_success_redirect` desde FirmaYa tras ClaveÚnica + VIMP + creación de PIN):
 *    - Muestra pantalla Spatial Vault V2 de procesamiento ("Preparando tu documento dentro de la ventana de 10 min...")
 *    - vía AJAX `action=ajax_prepare_sign` ejecuta automáticamente Paso 2 (`corp/groups/create`) + Paso 4 (`corp/groups/massive_sign`)
 *      y redirige de inmediato al usuario a `members[].sign_url`.
 * 2) `action=post_sign` (`url_redirect` tras estampar la firma con PIN de 2 caracteres en FirmaYa):
 *    - Verifica si el webhook ya descargó el PDF o consulta `groups/show` + `groups/download_document` (`pdf64`) como respaldo inmediato,
 *      activa opcionalmente CVE (`turn_on_cve_verification`), sella Cloudflare R2 y redirige a `firmar.php?code=...&spot_status=signed`.
 * 3) `action=cancel_enroll` / `action=cancel_sign`:
 *    - Marca la sesión Spot como `CANCELLED`, restaura al firmante a `PENDIENTE` y permite reintentar desde Paso 1 en `firmar.php`.
 * 4) `action=sim_enrol` y `action=sim_sign`:
 *    - Emulador E2E guiado (únicamente cuando aún no hay Bearer Token comercial configurado) que reproduce exactamente
 *      los 2 saltos regulatorios (ClaveÚnica + PIN de 2 caracteres -> Puente Pasos 2-4 -> Firma con PIN -> Retorno).
 */

require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/database/Database.php';
require_once __DIR__ . '/src/Services/Signing/IdokFirmaYaProvider.php';
require_once __DIR__ . '/src/Services/Signing/SignatureFinalizerService.php';

use Services\Signing\IdokFirmaYaProvider;
use Services\Signing\SignatureFinalizerService;

$pdo = Database::getInstance();
$action = trim((string)($_GET['action'] ?? 'enroll_success'));
$sessionToken = trim((string)($_GET['st'] ?? ''));

if ($sessionToken === '') {
    header('Location: /');
    exit;
}

$stmtSess = $pdo->prepare("
    SELECT fs.*,
           d.codigo_verificacion, d.titulo AS doc_titulo, d.pdf_r2_key,
           s.nombre_completo AS signer_nombre, s.rut AS signer_rut, s.token_acceso AS signer_token, s.estado_firma
    FROM firmaya_spot_sessions fs
    JOIN documents d ON fs.document_id = d.id
    JOIN document_signers s ON fs.signer_id = s.id
    WHERE fs.session_token = ?
    LIMIT 1
");
$stmtSess->execute([$sessionToken]);
$spotSession = $stmtSess->fetch(PDO::FETCH_ASSOC);

if (!$spotSession) {
    http_response_code(404);
    echo "Sesión de firma FEA Spot no encontrada o expirada.";
    exit;
}

$baseUrl = IdokFirmaYaProvider::resolveActiveBaseUrl();
$batchId = (int)($spotSession['batch_id'] ?? 0);
$isBatchSpot = ($batchId > 0 && !empty($spotSession['batch_docs_json']));
$batchDocs = $isBatchSpot ? (json_decode((string)$spotSession['batch_docs_json'], true) ?: []) : [];
$docCode = (string)$spotSession['codigo_verificacion'];
$signerAccessToken = (string)($spotSession['signer_token'] ?? '');
$returnToFirmarBase = $isBatchSpot
    ? "{$baseUrl}/empresas.php?batch_id={$batchId}"
    : "{$baseUrl}/firmar.php?code=" . urlencode($docCode) . ($signerAccessToken !== '' ? '&token=' . urlencode($signerAccessToken) : '');
$retryParamSep = (strpos($returnToFirmarBase, '?') !== false) ? '&' : '?';

// =========================================================================
// ENDPOINT AJAX INTERNO: Ejecuta Pasos 2, (3 opcional multi-doc) y 4
// =========================================================================
if ($action === 'ajax_prepare_sign') {
    header('Content-Type: application/json; charset=UTF-8');
    try {
        $provider = new IdokFirmaYaProvider();
        $postSignUrl   = "{$baseUrl}/firmaya-spot-return.php?action=post_sign&st=" . urlencode($sessionToken);
        $cancelSignUrl = "{$baseUrl}/firmaya-spot-return.php?action=cancel_sign&st=" . urlencode($sessionToken);

        if ($isBatchSpot && !empty($batchDocs)) {
            $docsWithPdf = [];
            foreach ($batchDocs as $bDoc) {
                $bPdf = SignatureFinalizerService::fetchCurrentDocumentPdf((int)$bDoc['document_id'], $bDoc['pdf_r2_key'] ?? null);
                if ($bPdf === '') {
                    throw new Exception("No fue posible recuperar el PDF del documento #" . (int)$bDoc['document_id'] . " desde Bóveda R2.");
                }
                $docsWithPdf[] = [
                    'document_id' => (int)$bDoc['document_id'],
                    'signer_id'   => (int)$bDoc['signer_id'],
                    'titulo'      => (string)$bDoc['titulo'],
                    'pdf_r2_key'  => $bDoc['pdf_r2_key'] ?? null,
                    'pdf_binary'  => $bPdf
                ];
            }

            $prep = $provider->createBatchSpotGroupAndActivateSign(
                $spotSession,
                $docsWithPdf,
                $postSignUrl,
                $cancelSignUrl
            );
        } else {
            $pdfBinary = SignatureFinalizerService::fetchCurrentDocumentPdf((int)$spotSession['document_id'], $spotSession['pdf_r2_key'] ?? null);
            if ($pdfBinary === '') {
                throw new Exception("No fue posible recuperar el archivo PDF base del documento desde Bóveda R2.");
            }

            $prep = $provider->createSpotGroupAndActivateSign(
                $spotSession,
                (string)$spotSession['doc_titulo'],
                $pdfBinary,
                $postSignUrl,
                $cancelSignUrl
            );
        }

        echo json_encode([
            'success' => true,
            'sign_url' => $prep['sign_url'],
            'group_id' => $prep['group_id'] ?? null,
            'mxml_id' => $prep['mxml_id'] ?? null
        ], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => $e->getMessage(),
            'retry_url' => $returnToFirmarBase . $retryParamSep . ($isBatchSpot ? 'spot_batch=error' : 'spot_status=error')
        ], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// =========================================================================
// CANCELACIÓN DE ENROLAMIENTO O DE FIRMA
// =========================================================================
if ($action === 'cancel_enroll' || $action === 'cancel_sign') {
    $pdo->prepare("UPDATE firmaya_spot_sessions SET status = 'CANCELLED', updated_at = CURRENT_TIMESTAMP WHERE id = ?")
        ->execute([(int)$spotSession['id']]);
    if ($isBatchSpot) {
        foreach ($batchDocs as $bDoc) {
            $pdo->prepare("UPDATE document_signers SET estado_firma = 'PENDIENTE' WHERE id = ? AND estado_firma != 'FIRMADO'")
                ->execute([(int)$bDoc['signer_id']]);
        }
        header('Location: ' . $returnToFirmarBase . '&spot_batch=cancelled');
    } else {
        if (($spotSession['estado_firma'] ?? '') !== 'FIRMADO') {
            $pdo->prepare("UPDATE document_signers SET estado_firma = 'PENDIENTE' WHERE id = ?")
                ->execute([(int)$spotSession['signer_id']]);
        }
        header('Location: ' . $returnToFirmarBase . '&spot_status=cancelled');
    }
    exit;
}

// =========================================================================
// FINALIZACIÓN DE SIMULADOR GUIADO E2E (Solo cuando is_simulated = 1)
// =========================================================================
if ($action === 'sim_complete' && $_SERVER['REQUEST_METHOD'] === 'POST' && (int)$spotSession['is_simulated'] === 1) {
    $pinEntered = strtoupper(trim((string)($_POST['sim_pin'] ?? 'A1')));
    $pdo->prepare("UPDATE firmaya_spot_sessions SET status = 'SIGNED', signed_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE id = ?")
        ->execute([(int)$spotSession['id']]);

    if ($isBatchSpot && !empty($batchDocs)) {
        foreach ($batchDocs as $bDoc) {
            SignatureFinalizerService::completeSignerSignature(
                (int)$bDoc['signer_id'],
                'FEA_CLAVEUNICA_SPOT',
                [
                    'simulated' => true,
                    'provider' => 'idok_firmaya',
                    'api_version' => '140.0.0',
                    'batch_id' => $batchId,
                    'session_token' => $sessionToken,
                    'group_id' => $spotSession['group_id'],
                    'mxml_id' => $bDoc['mxml_id'] ?? null,
                    'auth_flow' => 'CLAVEUNICA_VIMP_PIN2_BATCH_SANDBOX',
                    'pin_verified' => (strlen($pinEntered) === 2)
                ],
                null
            );
        }
        $pdo->prepare("UPDATE b2b_batch_items SET status = 'FIRMADO', fecha_firma = datetime('now') WHERE batch_id = ? AND is_valid = 1")
            ->execute([$batchId]);
        $pdo->prepare("UPDATE b2b_batches SET status = 'EN_FIRMA', updated_at = datetime('now') WHERE id = ?")
            ->execute([$batchId]);

        header('Location: ' . $returnToFirmarBase . '&spot_batch=signed');
        exit;
    }

    SignatureFinalizerService::completeSignerSignature(
        (int)$spotSession['signer_id'],
        'FEA_CLAVEUNICA_SPOT',
        [
            'simulated' => true,
            'provider' => 'idok_firmaya',
            'api_version' => '140.0.0',
            'session_token' => $sessionToken,
            'group_id' => $spotSession['group_id'],
            'mxml_id' => $spotSession['mxml_id'],
            'auth_flow' => 'CLAVEUNICA_VIMP_PIN2_SANDBOX',
            'pin_verified' => (strlen($pinEntered) === 2)
        ],
        null
    );

    header('Location: ' . $returnToFirmarBase . '&spot_status=signed');
    exit;
}

// =========================================================================
// RETORNO POST-FIRMA REAL DESDE FIRMAYA (`url_redirect` — Paso 6 de respaldo)
// =========================================================================
if ($action === 'post_sign') {
    if ($isBatchSpot && !empty($batchDocs) && (int)$spotSession['is_simulated'] === 0) {
        try {
            $provider = new IdokFirmaYaProvider();
            $groupDocs = [];
            if (!empty($spotSession['group_id'])) {
                $grpInfo = $provider->getSpotGroup((string)$spotSession['group_id']);
                $groupDocs = $grpInfo['documents'] ?? [];
            }

            foreach ($batchDocs as $idx => $bDoc) {
                $mxmlId = trim((string)($bDoc['mxml_id'] ?? ($groupDocs[$idx]['id'] ?? '')));
                if ($mxmlId === '') continue;

                $signedPdfBin = $provider->downloadSpotDocument($mxmlId);
                $cveActivated = 0;
                if ($provider->isCveEnabled()) {
                    try {
                        $cveRes = $provider->setSpotCveVerification($mxmlId, true);
                        $cveActivated = !empty($cveRes['cve_verification_allowed']) ? 1 : 0;
                    } catch (\Throwable $eCve) {
                        error_log("Aviso CVE lote mxml_id={$mxmlId}: " . $eCve->getMessage());
                    }
                }

                SignatureFinalizerService::completeSignerSignature(
                    (int)$bDoc['signer_id'],
                    'FEA_CLAVEUNICA_SPOT',
                    [
                        'simulated' => false,
                        'provider' => 'idok_firmaya',
                        'api_version' => '140.0.0',
                        'source' => 'post_sign_batch_redirect',
                        'batch_id' => $batchId,
                        'group_id' => $spotSession['group_id'],
                        'mxml_id' => $mxmlId,
                        'cve_verification_allowed' => (bool)$cveActivated
                    ],
                    $signedPdfBin
                );
            }

            $pdo->prepare("UPDATE firmaya_spot_sessions SET status = 'SIGNED', signed_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE id = ?")
                ->execute([(int)$spotSession['id']]);
            $pdo->prepare("UPDATE b2b_batch_items SET status = 'FIRMADO', fecha_firma = datetime('now') WHERE batch_id = ? AND is_valid = 1")
                ->execute([$batchId]);
            $pdo->prepare("UPDATE b2b_batches SET status = 'EN_FIRMA', updated_at = datetime('now') WHERE id = ?")
                ->execute([$batchId]);
        } catch (\Throwable $eBatchPost) {
            error_log("Error post_sign lote B2B #{$batchId}: " . $eBatchPost->getMessage());
        }

        header('Location: ' . $returnToFirmarBase . '&spot_batch=signed');
        exit;
    }

    if (($spotSession['estado_firma'] ?? '') !== 'FIRMADO' && (int)$spotSession['is_simulated'] === 0) {
        try {
            $provider = new IdokFirmaYaProvider();
            $mxmlId = trim((string)($spotSession['mxml_id'] ?? ''));

            // Si mxml_id aún no estaba poblado, obtenerlo desde corp/groups/show
            if ($mxmlId === '' && !empty($spotSession['group_id'])) {
                $grpInfo = $provider->getSpotGroup((string)$spotSession['group_id']);
                if (!empty($grpInfo['documents'][0]['id'])) {
                    $mxmlId = (string)$grpInfo['documents'][0]['id'];
                    $pdo->prepare("UPDATE firmaya_spot_sessions SET mxml_id = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?")
                        ->execute([$mxmlId, (int)$spotSession['id']]);
                }
            }

            if ($mxmlId !== '') {
                $signedPdfBin = $provider->downloadSpotDocument($mxmlId);

                $cveActivated = 0;
                if ($provider->isCveEnabled()) {
                    try {
                        $cveRes = $provider->setSpotCveVerification($mxmlId, true);
                        $cveActivated = !empty($cveRes['cve_verification_allowed']) ? 1 : 0;
                    } catch (\Throwable $eCve) {
                        error_log("Aviso activando CVE en FirmaYa mxml_id={$mxmlId}: " . $eCve->getMessage());
                    }
                }

                $pdo->prepare("UPDATE firmaya_spot_sessions SET status = 'SIGNED', cve_enabled = ?, signed_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE id = ?")
                    ->execute([$cveActivated, (int)$spotSession['id']]);

                SignatureFinalizerService::completeSignerSignature(
                    (int)$spotSession['signer_id'],
                    'FEA_CLAVEUNICA_SPOT',
                    [
                        'simulated' => false,
                        'provider' => 'idok_firmaya',
                        'api_version' => '140.0.0',
                        'source' => 'post_sign_redirect',
                        'group_id' => $spotSession['group_id'],
                        'mxml_id' => $mxmlId,
                        'cve_verification_allowed' => (bool)$cveActivated
                    ],
                    $signedPdfBin
                );
            }
        } catch (\Throwable $ePost) {
            error_log("Aviso descarga respaldo post_sign FirmaYa Spot (esperando callback): " . $ePost->getMessage());
        }
    }

    header('Location: ' . $returnToFirmarBase . '&spot_status=signed');
    exit;
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Certificación FEA ClaveÚnica &bull; FirmaYa Spot | SinNotario.cl</title>
    <meta name="robots" content="noindex, nofollow">
    <link rel="icon" type="image/svg+xml" href="icon.svg">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root {
            --vault-bg: #030816;
            --vault-border: rgba(186, 230, 253, 0.25);
            --vault-sky: #38BDF8;
            --vault-emerald: #34D399;
            --font-display: 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif;
            --font-sans: 'Inter', system-ui, -apple-system, sans-serif;
        }
        * { box-sizing: border-box; }
        html, body {
            margin: 0;
            padding: 0;
            min-height: 100vh;
            background: #030816;
            color: #F8FAFC;
            font-family: var(--font-sans);
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .sn-vault-backdrop {
            position: fixed;
            inset: 0;
            z-index: 0;
            pointer-events: none;
            background:
                radial-gradient(ellipse 75% 50% at 50% 0%, rgba(56, 189, 248, 0.16) 0%, transparent 65%),
                radial-gradient(ellipse 55% 55% at 100% 60%, rgba(16, 185, 129, 0.10) 0%, transparent 60%),
                linear-gradient(180deg, #030816 0%, #050E24 50%, #020611 100%);
        }
        .spot-card {
            position: relative;
            z-index: 5;
            width: 100%;
            max-width: 540px;
            margin: 1.5rem;
            background: linear-gradient(165deg, rgba(10, 22, 48, 0.94) 0%, rgba(5, 11, 26, 0.98) 100%);
            border: 1px solid var(--vault-border);
            border-radius: 22px;
            padding: 2.25rem 2rem;
            box-shadow: 0 28px 65px rgba(0, 0, 0, 0.78), inset 0 1px 0 rgba(255, 255, 255, 0.14);
            text-align: center;
        }
        .spot-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: rgba(245, 158, 11, 0.16);
            color: #FDE68A;
            border: 1px solid rgba(251, 191, 36, 0.45);
            padding: 5px 13px;
            border-radius: 999px;
            font-size: 0.75rem;
            font-weight: 800;
            letter-spacing: 0.05em;
            text-transform: uppercase;
            margin-bottom: 1.2rem;
        }
        .btn-primary {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            width: 100%;
            padding: 0.9rem 1.4rem;
            border: none;
            border-radius: 12px;
            background: linear-gradient(135deg, #0284C7 0%, #10B981 100%);
            color: #FFFFFF;
            font-family: var(--font-display);
            font-size: 0.98rem;
            font-weight: 800;
            cursor: pointer;
            text-decoration: none;
            box-shadow: 0 10px 26px rgba(16, 185, 129, 0.28);
            transition: all 0.2s ease;
        }
        .btn-secondary {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            margin-top: 0.85rem;
            color: #94A3B8;
            font-size: 0.84rem;
            text-decoration: none;
        }
        .pin-input {
            width: 120px;
            text-align: center;
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-size: 1.65rem;
            font-weight: 900;
            letter-spacing: 0.25em;
            text-transform: uppercase;
            padding: 0.6rem;
            border-radius: 12px;
            background: rgba(3, 8, 22, 0.9);
            border: 2px solid #38BDF8;
            color: #FFFFFF;
            margin: 0.5rem auto 1.25rem;
            display: block;
        }
    </style>
</head>
<body>
    <div class="sn-vault-backdrop"></div>

    <?php if ($action === 'sim_enrol' && (int)$spotSession['is_simulated'] === 1): ?>
        <!-- EMULADOR SANDBOX PASO 1: Enrolamiento ClaveÚnica + VIMP + Creación PIN 2 Caracteres -->
        <div class="spot-card">
            <div class="spot-badge"><i class="fas fa-flask"></i> Emulador Sandbox FirmaYa Spot v140.0.0 &bull; Paso 1</div>
            <h1 style="font-family:var(--font-display); font-size:1.42rem; font-weight:900; margin:0 0 0.55rem;">
                Enrolamiento Efímero ClaveÚnica + VIMP
            </h1>
            <p style="color:#94A3B8; font-size:0.88rem; line-height:1.55; margin:0 0 1.25rem;">
                Compareciente: <strong style="color:#FFFFFF;"><?= htmlspecialchars($spotSession['signer_nombre']) ?></strong>
                (<code style="color:#7DD3FC;"><?= htmlspecialchars($spotSession['rut_formatted']) ?></code>)<br>
                <em>(Modo Simulador activo mientras se carga el Bearer Token productivo de IDOK).</em>
            </p>
            <div style="background:rgba(56,189,248,0.10); border:1px solid rgba(56,189,248,0.35); border-radius:13px; padding:1rem; text-align:left; font-size:0.84rem; color:#CBD5E1; line-height:1.5; margin-bottom:1.35rem;">
                <strong style="color:#FFFFFF;"><i class="fas fa-key" style="color:#38BDF8;"></i> Creación de PIN Spot (2 caracteres alfanuméricos):</strong><br>
                En FirmaYa real, tras validar ClaveÚnica y preguntas VIMP, creas un PIN de 2 caracteres (ej. <code>A7</code>) válido por <strong>10 minutos</strong>.
            </div>
            <a href="firmaya-spot-return.php?action=enroll_success&st=<?= urlencode($sessionToken) ?>" class="btn-primary">
                <i class="fas fa-user-check"></i> Simular Enrolamiento Exitoso (Disparar Pasos 2 y 4)
            </a>
            <a href="firmaya-spot-return.php?action=cancel_enroll&st=<?= urlencode($sessionToken) ?>" class="btn-secondary">
                Cancelar y volver al documento
            </a>
        </div>

    <?php elseif ($action === 'sim_sign' && (int)$spotSession['is_simulated'] === 1): ?>
        <!-- EMULADOR SANDBOX PASO 4: Acto de Firma con PIN de 2 caracteres (Sin OTP) -->
        <div class="spot-card">
            <div class="spot-badge" style="background:rgba(16,185,129,0.16); color:#6EE7B7; border-color:rgba(52,211,153,0.45);">
                <i class="fas fa-stopwatch"></i> Ventana Spot 10 Min Activa &bull; Acto de Firma
            </div>
            <h1 style="font-family:var(--font-display); font-size:1.42rem; font-weight:900; margin:0 0 0.5rem;">
                Aplicar Firma Electrónica Avanzada
            </h1>
            <p style="color:#94A3B8; font-size:0.88rem; line-height:1.5; margin:0 0 1rem;">
                Documento: <strong style="color:#FFFFFF;"><?= htmlspecialchars($spotSession['doc_titulo']) ?></strong><br>
                Ingresa tu PIN de 2 caracteres alfanuméricos (sin OTP):
            </p>
            <form method="POST" action="firmaya-spot-return.php?action=sim_complete&st=<?= urlencode($sessionToken) ?>">
                <input type="text" name="sim_pin" maxlength="2" minlength="2" value="A7" required class="pin-input" pattern="[A-Za-z0-9]{2}">
                <button type="submit" class="btn-primary">
                    <i class="fas fa-fingerprint"></i> Firmar con Certificado FEA Spot
                </button>
            </form>
            <a href="firmaya-spot-return.php?action=cancel_sign&st=<?= urlencode($sessionToken) ?>" class="btn-secondary">
                Cancelar firma
            </a>
        </div>

    <?php else: ?>
        <!-- PUENTE OFICIAL ENROLL_SUCCESS_REDIRECT: Ejecuta automáticamente Pasos 2 y 4 dentro de la ventana de 10 minutos -->
        <div class="spot-card">
            <div class="spot-badge">
                <i class="fas fa-shield-halved"></i> Ventana Criptográfica 10 Minutos Iniciada
            </div>
            <div id="spotLoadingState">
                <div style="width:64px; height:64px; border-radius:18px; background:rgba(56,189,248,0.14); border:1px solid rgba(56,189,248,0.4); color:#38BDF8; display:flex; align-items:center; justify-content:center; font-size:1.75rem; margin:0 auto 1.2rem;">
                    <i class="fas fa-circle-notch fa-spin"></i>
                </div>
                <h1 style="font-family:var(--font-display); font-size:1.4rem; font-weight:900; margin:0 0 0.55rem;">
                    Identidad Validada &bull; Preparando Firma FEA
                </h1>
                <p style="color:#CBD5E1; font-size:0.9rem; line-height:1.55; margin:0 0 1.25rem;">
                    Estamos vinculando tu certificado efímero con <strong style="color:#FFFFFF;"><?= htmlspecialchars($spotSession['doc_titulo']) ?></strong>. En unos segundos pasarás a estampar tu firma usando el <strong>PIN de 2 caracteres</strong> que acabas de crear.
                </p>
                <div style="font-size:0.78rem; color:#7DD3FC; font-family:monospace;">
                    Orquestando grupo Spot y activando massive_sign en FirmaYa...
                </div>
            </div>

            <div id="spotErrorState" style="display:none;">
                <div style="width:60px; height:60px; border-radius:16px; background:rgba(244,63,94,0.16); border:1px solid rgba(251,113,133,0.45); color:#FB7185; display:flex; align-items:center; justify-content:center; font-size:1.6rem; margin:0 auto 1rem;">
                    <i class="fas fa-triangle-exclamation"></i>
                </div>
                <h2 style="font-family:var(--font-display); font-size:1.25rem; font-weight:800; margin:0 0 0.5rem;">
                    No fue posible activar la orden de firma
                </h2>
                <p id="spotErrorMsg" style="color:#FECDD3; font-size:0.86rem; line-height:1.5; margin:0 0 1.35rem;"></p>
                <a href="<?= htmlspecialchars($returnToFirmarBase) ?>" class="btn-primary">
                    <i class="fas fa-redo-alt"></i> Volver al Documento y Reintentar
                </a>
            </div>
        </div>

        <script>
            (async function runSpotSteps2And4() {
                try {
                    const res = await fetch('firmaya-spot-return.php?action=ajax_prepare_sign&st=<?= urlencode($sessionToken) ?>', {
                        method: 'POST',
                        headers: { 'Accept': 'application/json' }
                    });
                    const json = await res.json();
                    if (json && json.success && json.sign_url) {
                        window.location.replace(json.sign_url);
                        return;
                    }
                    throw new Error((json && json.error) ? json.error : 'Respuesta inválida al activar massive_sign.');
                } catch (err) {
                    document.getElementById('spotLoadingState').style.display = 'none';
                    document.getElementById('spotErrorState').style.display = 'block';
                    document.getElementById('spotErrorMsg').textContent = err.message;
                }
            })();
        </script>
    <?php endif; ?>
</body>
</html>
