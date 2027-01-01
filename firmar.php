<?php
/**
 * SinNotario.cl - Portal Oficial de Firma y Gestión de Comparecientes (Spatial Vault V2 — SOL-0501)
 * Despacho, firma electrónica con ClaveÚnica / OTP, confirmación post-pago y distribución de enlaces.
 */
$config = require __DIR__ . '/config/app.php';
require_once __DIR__ . '/database/Database.php';
require_once __DIR__ . '/src/Services/AuthService.php';

$currentUser = AuthService::getCurrentUser();
$isB2bUser = $currentUser && (($currentUser['tipo_persona'] ?? '') === 'JURIDICA' || !empty($currentUser['empresa_rut']) || !empty($currentUser['empresa_razon_social']));

$supportWaUrl = 'https://wa.me/' . (is_array($config) ? ($config['support_whatsapp_digits'] ?? '56984180479') : '56984180479');

// Resolver URL base dinámica según ambiente (DEV / QA / PROD)
$activeBaseUrl = 'https://sinnotario.cl';
if (!empty($_SERVER['HTTP_HOST'])) {
    $hostClean = strtolower(trim($_SERVER['HTTP_HOST']));
    if (in_array($hostClean, ['sinnotario.cl', 'www.sinnotario.cl', 'qa.sinnotario.cl', 'dev.sinnotario.cl'], true)) {
        $isHttpsReq = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ((int)($_SERVER['SERVER_PORT'] ?? 80) === 443);
        $activeBaseUrl = ($isHttpsReq ? 'https://' : 'http://') . $hostClean;
    }
}

$code = isset($_GET['code']) ? trim($_GET['code']) : (isset($_GET['doc']) ? trim($_GET['doc']) : '');
$externalRef = isset($_GET['external_ref']) ? trim($_GET['external_ref']) : '';
$orderIdParam = isset($_GET['order_id']) ? trim($_GET['order_id']) : '';
$collectionIdParam = isset($_GET['collection_id']) ? trim($_GET['collection_id']) : (isset($_GET['payment_id']) ? trim($_GET['payment_id']) : '');
$paymentStatus = isset($_GET['payment_status']) ? trim($_GET['payment_status']) : (isset($_GET['collection_status']) ? trim($_GET['collection_status']) : '');
if ($paymentStatus === 'approved') {
    $paymentStatus = 'success';
}

// 1. Sincronización y Conciliación Inmediata de Pago
if ($externalRef || $orderIdParam || $collectionIdParam) {
    try {
        require_once __DIR__ . '/src/Services/MercadoPagoService.php';
        $mpSync = new MercadoPagoService();
        $payIdToProcess = $collectionIdParam ?: ($orderIdParam ?: null);

        if ($orderIdParam) {
            $orderData = $mpSync->getOrder($orderIdParam);
            if (!empty($orderData['success']) && in_array($orderData['data']['status'] ?? '', ['processed', 'approved'])) {
                $extRefOrder = $orderData['data']['external_reference'] ?? $externalRef;
                if ($extRefOrder) {
                    MercadoPagoService::processApprovedPayment($extRefOrder, $payIdToProcess, $orderData['data']);
                    $paymentStatus = 'success';
                }
            }
        } elseif ($collectionIdParam) {
            $payInfo = $mpSync->getPayment((int)$collectionIdParam);
            if (!empty($payInfo['status']) && $payInfo['status'] === 'approved') {
                $extRefPay = $payInfo['external_reference'] ?? $externalRef;
                if ($extRefPay) {
                    MercadoPagoService::processApprovedPayment($extRefPay, (string)$collectionIdParam, $payInfo);
                    $paymentStatus = 'success';
                }
            }
        } elseif ($externalRef && $paymentStatus === 'success') {
            MercadoPagoService::processApprovedPayment($externalRef, $payIdToProcess);
        }
    } catch (\Throwable $e) {
        error_log("Error en sincronización backup de firmar.php: " . $e->getMessage());
    }
}

// 2. Cargar Documento y Comparecientes
$pdo = Database::getInstance();
$document = null;
$signers = [];
$requestedSignerToken = isset($_GET['token']) ? trim($_GET['token']) : '';

if (!empty($code)) {
    $stmtDoc = $pdo->prepare("
        SELECT d.*, t.nombre as template_nombre, t.categoria
        FROM documents d
        LEFT JOIN templates t ON d.template_id = t.id
        WHERE d.codigo_verificacion = ?
    ");
    $stmtDoc->execute([$code]);
    $document = $stmtDoc->fetch(PDO::FETCH_ASSOC);

    if ($document) {
        $stmtSig = $pdo->prepare("
            SELECT * FROM document_signers 
            WHERE document_id = ? 
            ORDER BY id ASC
        ");
        $stmtSig->execute([$document['id']]);
        $signers = $stmtSig->fetchAll(PDO::FETCH_ASSOC);
    }
} elseif (!empty($externalRef)) {
    $stmtOrder = $pdo->prepare("SELECT document_id FROM payment_orders WHERE external_reference = ?");
    $stmtOrder->execute([$externalRef]);
    $docId = $stmtOrder->fetchColumn();
    if ($docId) {
        $stmtDoc = $pdo->prepare("
            SELECT d.*, t.nombre as template_nombre, t.categoria
            FROM documents d
            LEFT JOIN templates t ON d.template_id = t.id
            WHERE d.id = ?
        ");
        $stmtDoc->execute([$docId]);
        $document = $stmtDoc->fetch(PDO::FETCH_ASSOC);
        if ($document) {
            $code = $document['codigo_verificacion'];
            $stmtSig = $pdo->prepare("SELECT * FROM document_signers WHERE document_id = ? ORDER BY id ASC");
            $stmtSig->execute([$document['id']]);
            $signers = $stmtSig->fetchAll(PDO::FETCH_ASSOC);
        }
    }
}

$totalSignersCount = count($signers);
$signedSignersCount = 0;
foreach ($signers as $sigRow) {
    if (($sigRow['estado_firma'] ?? '') === 'FIRMADO') {
        $signedSignersCount++;
    }
}
$allSignersCompleted = ($totalSignersCount > 0 && $signedSignersCount === $totalSignersCount) || (($document['estado'] ?? '') === 'FIRMADO');
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= !empty($document['titulo']) ? htmlspecialchars($document['titulo']) . ' — Firma Digital | SinNotario.cl' : 'Firma Electrónica | SinNotario.cl' ?></title>
    
    <!-- Metadatos OpenGraph para Previsualización en WhatsApp / Redes Sociales -->
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="SinNotario.cl">
    <meta property="og:title" content="<?= !empty($document['titulo']) ? 'Firma Digital: ' . htmlspecialchars($document['titulo']) : 'Firma Electrónica Segura | SinNotario.cl' ?>">
    <meta property="og:description" content="Trámite oficial bajo la Ley N° 19.799. Ingresa de forma segura para estampar tu firma electrónica o revisar el documento con validez legal.">
    <meta property="og:image" content="<?= htmlspecialchars($activeBaseUrl) ?>/assets/logos/sinnotario-og-banner.png">
    <meta property="og:image:secure_url" content="<?= htmlspecialchars($activeBaseUrl) ?>/assets/logos/sinnotario-og-banner.png">
    <meta property="og:image:type" content="image/png">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="SinNotario.cl — Tu Firma Electrónica con Respaldo Criptográfico">
    <meta property="og:url" content="<?= htmlspecialchars($activeBaseUrl) ?>/firmar.php?code=<?= htmlspecialchars($code) ?>">
    
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?= !empty($document['titulo']) ? 'Firma Digital: ' . htmlspecialchars($document['titulo']) : 'Firma Electrónica | SinNotario.cl' ?>">
    <meta name="twitter:description" content="Trámite oficial bajo la Ley N° 19.799. Firma electrónica con plena validez legal.">
    <meta name="twitter:image" content="<?= htmlspecialchars($activeBaseUrl) ?>/assets/logos/sinnotario-og-banner.png">

    <link rel="icon" type="image/svg+xml" href="icon.svg">
    <link rel="alternate icon" type="image/png" sizes="32x32" href="assets/logos/cropped-sinnotario-logo2-32x32.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/css/style.css?v=20261110_3">
    <style>
        :root {
            --vault-bg: #030816;
            --vault-card: rgba(7, 17, 38, 0.88);
            --vault-border: rgba(186, 230, 253, 0.22);
            --vault-sky: #38BDF8;
            --vault-emerald: #34D399;
            --vault-amber: #FBBF24;
            --font-display: 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif;
            --font-sans: 'Inter', system-ui, -apple-system, sans-serif;
        }

        * { box-sizing: border-box; }

        html, body {
            background-color: #030816 !important;
            color: #F8FAFC !important;
            font-family: var(--font-sans) !important;
            margin: 0;
            padding: 0;
            min-height: 100vh;
            overflow-x: hidden;
        }

        /* Monumental Vault Atmospheric Backdrop */
        .sn-vault-backdrop {
            position: fixed;
            inset: 0;
            z-index: 0;
            pointer-events: none;
            background:
                radial-gradient(ellipse 75% 50% at 50% 0%, rgba(56, 189, 248, 0.15) 0%, transparent 65%),
                radial-gradient(ellipse 55% 55% at 0% 35%, rgba(226, 232, 240, 0.07) 0%, transparent 60%),
                radial-gradient(ellipse 55% 55% at 100% 60%, rgba(16, 185, 129, 0.10) 0%, transparent 60%),
                linear-gradient(180deg, #030816 0%, #050E24 50%, #020611 100%);
        }

        .sn-vault-backdrop::before {
            content: '';
            position: absolute;
            inset: 0;
            background-size: 72px 72px;
            background-image:
                linear-gradient(to right, rgba(186, 230, 253, 0.04) 1px, transparent 1px),
                linear-gradient(to bottom, rgba(186, 230, 253, 0.035) 1px, transparent 1px);
            mask-image: radial-gradient(ellipse 90% 75% at 50% 30%, black 20%, transparent 85%);
            -webkit-mask-image: radial-gradient(ellipse 90% 75% at 50% 30%, black 20%, transparent 85%);
        }

        @keyframes snChromeSweep {
            0%, 15% { background-position: 0% 50%; }
            55%, 100% { background-position: 200% 50%; }
        }

        .sn-chrome-wordmark {
            font-family: var(--font-display);
            font-weight: 900;
            letter-spacing: -0.035em;
            line-height: 1;
            text-shadow: none !important;
            background-image: linear-gradient(
                112deg,
                #ffffff 0%,
                #e2e8f0 18%,
                #94a3b8 34%,
                #ffffff 47%,
                #f8fafc 53%,
                #64748b 66%,
                #f1f5f9 82%,
                #ffffff 100%
            );
            background-size: 220% auto;
            -webkit-background-clip: text;
            background-clip: text;
            color: transparent;
            -webkit-text-fill-color: transparent;
            filter: drop-shadow(0 2px 0 rgba(4, 7, 15, 0.98)) drop-shadow(0 6px 16px rgba(0, 0, 0, 0.92));
            animation: snChromeSweep 8s cubic-bezier(0.4, 0, 0.2, 1) infinite;
        }

        /* 1. EXECUTIVE NAVBAR (1:1 WITH SINNOTARIO VAULT) */
        .sn-vault-header {
            position: sticky;
            top: 0;
            z-index: 60;
            border-bottom: 1px solid rgba(255, 255, 255, 0.15);
            background: rgba(4, 9, 24, 0.92);
            backdrop-filter: blur(24px);
            -webkit-backdrop-filter: blur(24px);
        }

        .sn-vault-header-inner {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            width: 100%;
            padding: 0.75rem 1.5rem;
            box-sizing: border-box;
        }

        .sn-brand-link {
            display: inline-flex;
            align-items: center;
            gap: 1.15rem;
            text-decoration: none;
            flex-shrink: 0;
        }

        .sn-brand-emblem {
            width: 66px;
            height: 66px;
            flex-shrink: 0;
            transition: transform 0.28s cubic-bezier(0.22, 1, 0.36, 1);
            filter: drop-shadow(0 10px 22px rgba(0, 0, 0, 0.92));
        }

        .sn-brand-link:hover .sn-brand-emblem { transform: scale(1.05); }
        .sn-brand-title { font-size: 32px; }

        .sn-brand-sub {
            margin-top: 0.35rem;
            display: flex;
            align-items: center;
            gap: 0.55rem;
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-size: 12px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.22em;
            color: #E2E8F0;
        }

        .sn-brand-sub-line {
            width: 18px;
            height: 1.5px;
            background: linear-gradient(90deg, rgba(255,255,255,0.85), transparent);
        }

        .sn-capsule-nav {
            display: flex;
            align-items: center;
            gap: 0.35rem;
            padding: 0.38rem;
            border-radius: 9999px;
            border: 1px solid rgba(255, 255, 255, 0.20);
            background: rgba(10, 21, 46, 0.90);
            box-shadow: 0 12px 34px rgba(0, 0, 0, 0.75), inset 0 1px 0 rgba(255, 255, 255, 0.22);
        }

        .sn-nav-item {
            white-space: nowrap;
            border-radius: 9999px;
            padding: 0.50rem 1.1rem;
            font-size: 15px;
            font-weight: 600;
            letter-spacing: -0.01em;
            color: #FFFFFF;
            text-decoration: none;
            transition: all 0.2s ease;
        }

        .sn-nav-item:hover {
            background: rgba(255, 255, 255, 0.10);
            color: #FFFFFF;
        }

        .sn-header-actions {
            display: flex;
            align-items: center;
            gap: 0.6rem;
            flex-shrink: 0;
        }

        .sn-btn-glass {
            display: inline-flex;
            align-items: center;
            gap: 0.48rem;
            white-space: nowrap;
            border-radius: 9999px;
            border: 1px solid rgba(255, 255, 255, 0.28);
            background: rgba(255, 255, 255, 0.08);
            padding: 0.56rem 1.1rem;
            font-size: 13.8px;
            font-weight: 600;
            color: #FFFFFF !important;
            text-decoration: none;
            cursor: pointer;
            transition: all 0.2s ease;
        }

        .sn-btn-glass:hover {
            border-color: #38BDF8;
            background: rgba(56, 189, 248, 0.14);
        }

        @media (max-width: 1380px) {
            .sn-hide-laptop { display: none !important; }
            .sn-brand-emblem { width: 56px; height: 56px; }
            .sn-brand-title { font-size: 27px; }
            .sn-brand-sub { font-size: 10px; letter-spacing: 0.16em; }
        }
        @media (max-width: 1080px) {
            .sn-capsule-nav { display: none; }
        }

        /* 2. FIRMAR PORTAL LAYOUT & CARDS */
        .firm-container {
            position: relative;
            z-index: 5;
            max-width: 960px;
            margin: 2.5rem auto 4rem;
            padding: 0 1.35rem;
        }

        .firm-card {
            background: linear-gradient(165deg, rgba(10, 22, 48, 0.90) 0%, rgba(5, 12, 28, 0.96) 100%);
            border-radius: 22px;
            border: 1px solid var(--vault-border);
            box-shadow: 0 28px 65px rgba(0, 0, 0, 0.65), inset 0 1px 0 rgba(255, 255, 255, 0.14);
            backdrop-filter: blur(18px);
            -webkit-backdrop-filter: blur(18px);
            padding: 2.25rem;
            margin-bottom: 2rem;
        }

        /* Banners de Estado de Pago (Spatial Vault V2) */
        .badge-success-banner {
            background: linear-gradient(135deg, rgba(6, 46, 38, 0.92) 0%, rgba(5, 22, 34, 0.96) 100%);
            border: 1.5px solid rgba(52, 211, 153, 0.55);
            border-left: 5px solid #34D399;
            border-radius: 18px;
            padding: 1.35rem 1.6rem;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 1.15rem;
            margin-bottom: 1.85rem;
            box-shadow: 0 18px 45px rgba(0, 0, 0, 0.55), 0 0 28px rgba(16, 185, 129, 0.14);
        }

        .badge-icon {
            background: linear-gradient(135deg, #10B981 0%, #059669 100%);
            color: #FFFFFF;
            width: 48px;
            height: 48px;
            border-radius: 14px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.35rem;
            flex-shrink: 0;
            box-shadow: 0 8px 20px rgba(16, 185, 129, 0.35);
        }

        .btn-voucher-sii {
            background: rgba(52, 211, 153, 0.18);
            color: #A7F3D0 !important;
            border: 1px solid rgba(52, 211, 153, 0.55);
            text-decoration: none;
            padding: 0.65rem 1.15rem;
            border-radius: 11px;
            font-family: var(--font-display);
            font-size: 0.85rem;
            font-weight: 800;
            display: inline-flex;
            align-items: center;
            gap: 7px;
            white-space: nowrap;
            transition: all 0.2s ease;
        }

        .btn-voucher-sii:hover {
            background: #10B981;
            color: #030816 !important;
            border-color: #34D399;
            transform: translateY(-1px);
        }

        /* Píldoras de Metadatos */
        .meta-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: rgba(56, 189, 248, 0.14);
            color: #7DD3FC;
            border: 1px solid rgba(56, 189, 248, 0.38);
            padding: 5px 12px;
            border-radius: 8px;
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-size: 0.8rem;
            font-weight: 800;
            letter-spacing: 0.02em;
        }

        .pill-fea {
            background: rgba(245, 158, 11, 0.16);
            color: #FDE68A;
            border: 1px solid rgba(251, 191, 36, 0.42);
            font-size: 0.76rem;
            font-weight: 800;
            padding: 5px 11px;
            border-radius: 8px;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        .pill-fes {
            background: rgba(16, 185, 129, 0.16);
            color: #6EE7B7;
            border: 1px solid rgba(52, 211, 153, 0.42);
            font-size: 0.76rem;
            font-weight: 800;
            padding: 5px 11px;
            border-radius: 8px;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        .pill-doc-status {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            font-weight: 800;
            padding: 5px 12px;
            border-radius: 9999px;
        }

        .pill-doc-pending {
            background: rgba(245, 158, 11, 0.18);
            color: #FCD34D;
            border: 1px solid rgba(251, 191, 36, 0.45);
        }

        .pill-doc-signed {
            background: rgba(16, 185, 129, 0.22);
            color: #6EE7B7;
            border: 1px solid rgba(52, 211, 153, 0.5);
        }

        /* Bloque Lectura Íntegra Ley 19.799 */
        .sn-preview-callout {
            background: rgba(3, 8, 22, 0.72);
            border: 1px solid rgba(186, 230, 253, 0.22);
            border-radius: 16px;
            padding: 1.25rem 1.5rem;
            margin-bottom: 1.85rem;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 1rem;
        }

        .btn-preview-doc {
            background: rgba(56, 189, 248, 0.14);
            color: #BAE6FD;
            border: 1.5px solid rgba(56, 189, 248, 0.5);
            padding: 0.65rem 1.25rem;
            border-radius: 11px;
            font-family: var(--font-display);
            font-weight: 800;
            font-size: 0.88rem;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: all 0.2s ease;
        }

        .btn-preview-doc:hover {
            background: #38BDF8;
            color: #030816;
            border-color: #7DD3FC;
            box-shadow: 0 0 24px rgba(56, 189, 248, 0.35);
        }

        /* Filas de Comparecientes */
        .signer-row {
            background: rgba(4, 10, 25, 0.78);
            border: 1px solid rgba(148, 163, 184, 0.22);
            border-radius: 15px;
            padding: 1.25rem 1.5rem;
            margin-bottom: 0.95rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 1rem;
            transition: all 0.22s ease;
        }

        .signer-row:hover {
            border-color: rgba(56, 189, 248, 0.48);
            background: rgba(8, 18, 42, 0.92);
            box-shadow: 0 10px 28px rgba(0, 0, 0, 0.45);
        }

        .signer-info h4 {
            margin: 0 0 0.35rem;
            font-family: var(--font-display);
            font-size: 1.06rem;
            font-weight: 800;
            color: #FFFFFF;
        }

        .signer-info p {
            margin: 0;
            font-size: 0.84rem;
            color: #94A3B8;
            line-height: 1.5;
        }

        .signer-info p strong {
            color: #CBD5E1;
        }

        .btn-sign-now {
            background: linear-gradient(135deg, #0284C7 0%, #10B981 100%);
            color: #FFFFFF !important;
            padding: 0.68rem 1.35rem;
            border-radius: 11px;
            font-family: var(--font-display);
            font-weight: 800;
            font-size: 0.92rem;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            text-decoration: none;
            border: none;
            cursor: pointer;
            box-shadow: 0 8px 22px rgba(16, 185, 129, 0.28);
            transition: all 0.2s ease;
        }

        .btn-sign-now:hover:not(:disabled) {
            transform: translateY(-1px);
            box-shadow: 0 12px 28px rgba(56, 189, 248, 0.38);
        }

        .btn-sign-now:disabled {
            opacity: 0.65;
            cursor: not-allowed;
        }

        .btn-whatsapp-share {
            background: rgba(37, 211, 102, 0.16);
            color: #86EFAC !important;
            border: 1px solid rgba(37, 211, 102, 0.45);
            padding: 0.6rem 1rem;
            border-radius: 10px;
            font-weight: 700;
            font-size: 0.82rem;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            text-decoration: none;
            transition: all 0.2s ease;
        }

        .btn-whatsapp-share:hover {
            background: #25D366;
            color: #030816 !important;
        }

        .sn-continuity-note {
            background: rgba(3, 8, 22, 0.65);
            border: 1px dashed rgba(148, 163, 184, 0.30);
            border-radius: 14px;
            padding: 1.2rem 1.45rem;
            margin-top: 1.6rem;
            display: flex;
            align-items: center;
            gap: 1rem;
        }

        /* Footer */
        .sn-vault-footer {
            position: relative;
            z-index: 10;
            border-top: 1px solid rgba(255, 255, 255, 0.10);
            background: rgba(2, 6, 17, 0.92);
            padding: 1.75rem 1.5rem;
        }

        .sn-vault-footer-inner {
            max-width: 960px;
            margin: 0 auto;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 1rem;
            font-size: 0.82rem;
            color: #94A3B8;
        }

        .sn-vault-footer-links {
            display: flex;
            flex-wrap: wrap;
            gap: 1.25rem;
        }

        .sn-vault-footer-links a {
            color: #CBD5E1;
            text-decoration: none;
        }

        .sn-vault-footer-links a:hover { color: #38BDF8; }

        @media (max-width: 640px) {
            .firm-card { padding: 1.4rem; }
            .sn-preview-callout, .signer-row { padding: 1.05rem; }
        }
    </style>
    <link rel="stylesheet" href="assets/css/mobile-vault.css?v=20270101_1">
</head>
<body>

    <div class="sn-vault-backdrop" aria-hidden="true"></div>

    <!-- 1. EXECUTIVE NAVBAR (1:1 WITH SINNOTARIO SPATIAL VAULT V2) -->
    <header class="sn-vault-header">
        <div class="sn-vault-header-inner">
            <a href="/" class="sn-brand-link">
                <svg viewBox="0 0 120 120" fill="none" xmlns="http://www.w3.org/2000/svg" class="sn-brand-emblem" aria-label="SinNotario">
                    <defs>
                        <linearGradient id="snOuterChrome" x1="10" y1="6" x2="110" y2="114" gradientUnits="userSpaceOnUse">
                            <stop offset="0%" stop-color="#FFFFFF" />
                            <stop offset="22%" stop-color="#CBD5E1" />
                            <stop offset="46%" stop-color="#334155" />
                            <stop offset="53%" stop-color="#F8FAFC" />
                            <stop offset="78%" stop-color="#64748B" />
                            <stop offset="100%" stop-color="#E2E8F0" />
                        </linearGradient>
                        <linearGradient id="snInnerBevel" x1="18" y1="110" x2="102" y2="12" gradientUnits="userSpaceOnUse">
                            <stop offset="0%" stop-color="#020409" />
                            <stop offset="48%" stop-color="#334155" />
                            <stop offset="100%" stop-color="#F1F5F9" />
                        </linearGradient>
                        <radialGradient id="snObsidianCore" cx="50%" cy="34%" r="72%">
                            <stop offset="0%" stop-color="#141B29" />
                            <stop offset="52%" stop-color="#070A11" />
                            <stop offset="100%" stop-color="#020306" />
                        </radialGradient>
                        <linearGradient id="sn3dSidewall" x1="30" y1="30" x2="90" y2="95" gradientUnits="userSpaceOnUse">
                            <stop offset="0%" stop-color="#475569" />
                            <stop offset="50%" stop-color="#1E293B" />
                            <stop offset="100%" stop-color="#090D16" />
                        </linearGradient>
                        <linearGradient id="snLetterChromeBright" x1="25" y1="30" x2="65" y2="88" gradientUnits="userSpaceOnUse">
                            <stop offset="0%" stop-color="#FFFFFF" />
                            <stop offset="32%" stop-color="#F1F5F9" />
                            <stop offset="50%" stop-color="#64748B" />
                            <stop offset="56%" stop-color="#FFFFFF" />
                            <stop offset="84%" stop-color="#CBD5E1" />
                            <stop offset="100%" stop-color="#F8FAFC" />
                        </linearGradient>
                        <linearGradient id="snLetterPlatinum" x1="56" y1="28" x2="96" y2="90" gradientUnits="userSpaceOnUse">
                            <stop offset="0%" stop-color="#F8FAFC" />
                            <stop offset="36%" stop-color="#CBD5E1" />
                            <stop offset="51%" stop-color="#475569" />
                            <stop offset="58%" stop-color="#E2E8F0" />
                            <stop offset="100%" stop-color="#94A3B8" />
                        </linearGradient>
                    </defs>
                    <path d="M32 8 H88 L112 32 V88 L88 112 H32 L8 88 V32 Z" fill="#020307" transform="translate(0, 3.5)" />
                    <path d="M32 6 H88 L114 32 V88 L88 114 H32 L6 88 V32 Z" fill="url(#snOuterChrome)" />
                    <path d="M34.5 10.5 H85.5 L109.5 34.5 V85.5 L85.5 109.5 H34.5 L10.5 85.5 V34.5 Z" fill="url(#snInnerBevel)" />
                    <path d="M36.5 13.5 H83.5 L106.5 36.5 V83.5 L83.5 106.5 H36.5 L13.5 83.5 V36.5 Z" fill="url(#snObsidianCore)" />
                    <circle cx="60" cy="60" r="41.5" stroke="url(#snOuterChrome)" stroke-opacity="0.32" stroke-width="1.2" />
                    <circle cx="60" cy="60" r="37.5" stroke="#94A3B8" stroke-opacity="0.18" stroke-width="0.75" stroke-dasharray="3 4" />
                    <rect x="58.5" y="15.5" width="3" height="5.5" rx="1" fill="#E2E8F0" fill-opacity="0.75" />
                    <rect x="58.5" y="99" width="3" height="5.5" rx="1" fill="#94A3B8" fill-opacity="0.6" />
                    <rect x="15.5" y="58.5" width="5.5" height="3" rx="1" fill="#E2E8F0" fill-opacity="0.7" />
                    <rect x="99" y="58.5" width="5.5" height="3" rx="1" fill="#94A3B8" fill-opacity="0.6" />
                    <g transform="translate(2.2, 3.2)" fill="url(#sn3dSidewall)">
                        <path d="M53.5 36.5 H33.5 L26.5 43.5 V53.5 L33.5 59.5 H46.5 L48.5 61.5 V68.5 L46.5 70.5 H26.5 V80.5 H48.5 L56.5 72.5 V60.5 L49.5 54.5 H36.5 L35 53 V47.5 L37 45.5 H53.5 V36.5 Z" />
                        <path d="M61.5 80.5 V36.5 H71.5 L85.5 61.5 V36.5 H94.5 V80.5 H84.5 L70.5 55.5 V80.5 H61.5 Z" />
                    </g>
                    <g transform="translate(1.0, 1.5)" fill="#334155">
                        <path d="M53.5 36.5 H33.5 L26.5 43.5 V53.5 L33.5 59.5 H46.5 L48.5 61.5 V68.5 L46.5 70.5 H26.5 V80.5 H48.5 L56.5 72.5 V60.5 L49.5 54.5 H36.5 L35 53 V47.5 L37 45.5 H53.5 V36.5 Z" />
                        <path d="M61.5 80.5 V36.5 H71.5 L85.5 61.5 V36.5 H94.5 V80.5 H84.5 L70.5 55.5 V80.5 H61.5 Z" />
                    </g>
                    <path d="M53.5 36.5 H33.5 L26.5 43.5 V53.5 L33.5 59.5 H46.5 L48.5 61.5 V68.5 L46.5 70.5 H26.5 V80.5 H48.5 L56.5 72.5 V60.5 L49.5 54.5 H36.5 L35 53 V47.5 L37 45.5 H53.5 V36.5 Z" fill="url(#snLetterChromeBright)" stroke="#FFFFFF" stroke-opacity="0.7" stroke-width="0.75" />
                    <path d="M61.5 80.5 V36.5 H71.5 L85.5 61.5 V36.5 H94.5 V80.5 H84.5 L70.5 55.5 V80.5 H61.5 Z" fill="url(#snLetterPlatinum)" stroke="#FFFFFF" stroke-opacity="0.7" stroke-width="0.75" />
                    <polygon points="59,54 61.5,58.5 59,63 56.5,58.5" fill="#FFFFFF" fill-opacity="0.95" />
                </svg>
                <div>
                    <div class="sn-chrome-wordmark sn-brand-title">SinNotario</div>
                    <div class="sn-brand-sub">
                        <span class="sn-brand-sub-line"></span>
                        <span>Bóveda Legal Digital</span>
                    </div>
                </div>
            </a>

            <nav class="sn-capsule-nav" aria-label="Navegación principal">
                <a href="/" class="sn-nav-item">Inicio</a>
                <a href="/#catalogo" class="sn-nav-item">Contratos</a>
                <a href="/subir-documento.php" class="sn-nav-item">Subir mi PDF</a>
                <a href="/verificar.php<?= !empty($code) ? '?code=' . urlencode($code) : '' ?>" class="sn-nav-item">
                    <i class="fas fa-qrcode" style="color:#34D399;"></i> Verificar Firma
                </a>
                <a href="/empresas.php" class="sn-nav-item">Empresas</a>
            </nav>

            <div class="sn-header-actions">
                <a href="<?= htmlspecialchars($supportWaUrl) ?>?text=Hola,%20necesito%20asistencia%20con%20mi%20firma%20en%20SinNotario.cl" target="_blank" class="sn-btn-glass" title="Soporte Legal WhatsApp">
                    <i class="fab fa-whatsapp" style="color:#34D399;"></i> <span class="sn-hide-laptop">Asistencia</span>
                </a>
                <?php if ($currentUser): ?>
                    <a href="<?= $isB2bUser ? 'empresas.php' : 'mi-cuenta.php' ?>" class="sn-btn-glass">
                        <i class="fas fa-folder-open" style="color:#7DD3FC;"></i> <?= $isB2bUser ? 'Panel Empresa' : 'Mi Bóveda' ?>
                    </a>
                <?php else: ?>
                    <a href="login.php" class="sn-btn-glass">
                        <i class="fas fa-lock" style="color:#7DD3FC;"></i> <span class="sn-hide-laptop">Mi Cuenta</span>
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </header>

    <div class="firm-container">
        <?php if (!$document): ?>
            <div class="firm-card" style="text-align: center; padding: 3.5rem 1.75rem;">
                <div style="width: 72px; height: 72px; margin: 0 auto 1.25rem; border-radius: 20px; background: rgba(244, 63, 94, 0.14); border: 1px solid rgba(251, 113, 133, 0.4); display: flex; align-items: center; justify-content: center; font-size: 2rem; color: #FB7185;">
                    <i class="fas fa-file-circle-xmark"></i>
                </div>
                <h2 style="font-family: var(--font-display); color: #FFFFFF; margin: 0 0 0.6rem; font-size: 1.55rem; font-weight: 900;">Documento no Encontrado</h2>
                <p style="color: #94A3B8; max-width: 520px; margin: 0 auto 1.75rem; font-size: 0.94rem; line-height: 1.6;">
                    No pudimos localizar un instrumento legal asociado al código o referencia ingresada. Revisa el enlace recibido por WhatsApp o correo electrónico.
                </p>
                <div style="display: flex; justify-content: center; gap: 0.85rem; flex-wrap: wrap;">
                    <a href="/" class="btn-sign-now">
                        <i class="fas fa-home"></i> Ir a la Portada
                    </a>
                    <a href="verificar.php" class="sn-btn-glass" style="border-radius: 11px; padding: 0.68rem 1.35rem;">
                        <i class="fas fa-qrcode" style="color:#38BDF8;"></i> Buscar por Folio
                    </a>
                </div>
            </div>
        <?php else: ?>

            <!-- Banners de Resultado de Pago (Solo para pagador en retorno directo de pasarela, no para empleados de nómina) -->
            <?php 
            $isB2BOrPayroll = !empty($document['origen']) && in_array(strtoupper($document['origen']), ['B2B', 'EMPRESAS', 'NOMINA', 'SIMULACION']);
            $isDirectCheckoutReturn = ($paymentStatus === 'success' || !empty($_GET['collection_id']) || !empty($_GET['order_id']));
            $paidOrderDoc = null;
            $lastUnpaidOrderDoc = null;
            if (!$isB2BOrPayroll && !empty($document['id'])) {
                $stOrdDoc = $pdo->prepare("SELECT external_reference, mp_payment_id, billing_doc_type FROM payment_orders WHERE document_id = ? AND estado IN ('PAGADO', 'APROBADO', 'CONCILIADO') ORDER BY id DESC LIMIT 1");
                $stOrdDoc->execute([$document['id']]);
                $paidOrderDoc = $stOrdDoc->fetch(PDO::FETCH_ASSOC) ?: null;

                if (!$paidOrderDoc && ($document['estado_pago'] ?? '') !== 'PAGADO') {
                    $stUnpaid = $pdo->prepare("SELECT pasarela, billing_doc_type, billing_rut, billing_razon_social, billing_giro, billing_direccion, billing_comuna, billing_ciudad, billing_email FROM payment_orders WHERE document_id = ? ORDER BY id DESC LIMIT 1");
                    $stUnpaid->execute([$document['id']]);
                    $lastUnpaidOrderDoc = $stUnpaid->fetch(PDO::FETCH_ASSOC) ?: null;
                }
            }
            $isFailedOrPendingReturn = !$isB2BOrPayroll && (($document['estado_pago'] ?? '') !== 'PAGADO') && in_array($paymentStatus, ['failure', 'rejected', 'cancelled', 'pending', 'in_process'], true);
            $spotStatusParam = isset($_GET['spot_status']) ? trim((string)$_GET['spot_status']) : '';
            $isFeaDoc = strtoupper((string)($document['tipo_firma'] ?? 'FES')) === 'FEA';
            ?>

            <?php if ($spotStatusParam === 'signed'): ?>
                <div class="badge-success-banner">
                    <div style="display: flex; align-items: center; gap: 1rem; flex: 1;">
                        <div class="badge-icon"><i class="fas fa-award"></i></div>
                        <div>
                            <h3 style="margin: 0 0 4px; font-family: var(--font-display); color: #FFFFFF; font-size: 1.15rem; font-weight: 900;">
                                ¡Firma Electrónica Avanzada (FEA) Estampada!
                            </h3>
                            <p style="margin: 0; color: #D1FAE5; font-size: 0.88rem; line-height: 1.48;">
                                Tu identidad ClaveÚnica + VIMP fue certificada y el instrumento PDF quedó sellado criptográficamente en Bóveda Cloudflare R2.
                            </p>
                        </div>
                    </div>
                </div>
            <?php elseif ($spotStatusParam === 'cancelled' || $spotStatusParam === 'error'): ?>
                <div style="background: linear-gradient(135deg, rgba(54, 34, 6, 0.94) 0%, rgba(20, 14, 6, 0.96) 100%); border: 1.5px solid rgba(251, 191, 36, 0.55); border-left: 5px solid #F59E0B; border-radius: 18px; padding: 1.25rem 1.55rem; margin-bottom: 1.75rem; display: flex; align-items: center; gap: 1rem;">
                    <div style="background: rgba(245, 158, 11, 0.22); border: 1px solid rgba(251, 191, 36, 0.5); color: #FCD34D; width: 46px; height: 46px; border-radius: 13px; display: flex; align-items: center; justify-content: center; font-size: 1.25rem; flex-shrink: 0;">
                        <i class="fas fa-rotate-left"></i>
                    </div>
                    <div style="font-size: 0.88rem; color: #CBD5E1; line-height: 1.5;">
                        <strong style="color: #FFFFFF; font-size: 1rem;">El proceso de enrolamiento o firma FEA Spot no se completó</strong><br>
                        Si cancelaste o transcurrió la ventana de 10 minutos del certificado efímero, simplemente presiona <strong>Firmar Ahora</strong> para iniciar una nueva sesión con ClaveÚnica.
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($isFailedOrPendingReturn): ?>
                <?php $isPendingState = in_array($paymentStatus, ['pending', 'in_process'], true); ?>
                <div style="background: <?= $isPendingState ? 'linear-gradient(135deg, rgba(54, 34, 6, 0.94) 0%, rgba(20, 14, 6, 0.96) 100%)' : 'linear-gradient(135deg, rgba(56, 12, 24, 0.94) 0%, rgba(22, 8, 18, 0.96) 100%)' ?>; border: 1.5px solid <?= $isPendingState ? 'rgba(251, 191, 36, 0.55)' : 'rgba(251, 113, 133, 0.55)' ?>; border-left: 5px solid <?= $isPendingState ? '#F59E0B' : '#F43F5E' ?>; border-radius: 18px; padding: 1.35rem 1.6rem; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 1.1rem; margin-bottom: 1.85rem; box-shadow: 0 18px 45px rgba(0,0,0,0.55);">
                    <div style="display: flex; align-items: center; gap: 1rem; flex: 1; min-width: 260px;">
                        <div style="background: <?= $isPendingState ? 'rgba(245, 158, 11, 0.22)' : 'rgba(244, 63, 94, 0.22)' ?>; border: 1px solid <?= $isPendingState ? 'rgba(251, 191, 36, 0.5)' : 'rgba(251, 113, 133, 0.5)' ?>; color: <?= $isPendingState ? '#FCD34D' : '#FDA4AF' ?>; width: 48px; height: 48px; border-radius: 14px; display: flex; align-items: center; justify-content: center; font-size: 1.3rem; flex-shrink: 0;">
                            <i class="fas <?= $isPendingState ? 'fa-clock' : 'fa-triangle-exclamation' ?>"></i>
                        </div>
                        <div>
                            <h3 style="margin: 0 0 4px; font-family: var(--font-display); color: #FFFFFF; font-size: 1.12rem; font-weight: 800;">
                                <?= $isPendingState ? 'Pago en Proceso de Verificación' : 'El pago en la pasarela no pudo completarse' ?>
                            </h3>
                            <p style="margin: 0; color: #CBD5E1; font-size: 0.88rem; line-height: 1.5;">
                                Tu documento (Folio <strong style="color: #7DD3FC; font-family: monospace;"><?= htmlspecialchars($document['codigo_verificacion']) ?></strong>) sigue resguardado en bóveda. Puedes reintentar el pago ahora mismo sin volver a redactar tus datos.
                            </p>
                        </div>
                    </div>
                    <button type="button" id="btnRetryFirmarPayment" onclick="retryDocumentPaymentFromFirmar()" class="btn-sign-now">
                        <i class="fas fa-redo-alt"></i> Reintentar Pago Ahora
                    </button>
                </div>
            <?php endif; ?>

            <?php if (!$isB2BOrPayroll && $isDirectCheckoutReturn && ($document['estado_pago'] === 'PAGADO' || $paymentStatus === 'success')): ?>
                <div class="badge-success-banner">
                    <div style="display: flex; align-items: center; gap: 1rem; flex: 1; min-width: 260px;">
                        <div class="badge-icon">
                            <i class="fas fa-check"></i>
                        </div>
                        <div>
                            <div style="display: flex; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 5px;">
                                <h3 style="margin: 0; font-family: var(--font-display); color: #FFFFFF; font-size: 1.18rem; font-weight: 900;">
                                    ¡Pago Electrónico Acreditado!
                                </h3>
                                <?php if (!empty($paidOrderDoc['mp_payment_id'])): ?>
                                    <span style="font-size: 0.8rem; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-weight: 800; background: rgba(16, 185, 129, 0.22); color: #6EE7B7; border: 1px solid rgba(52, 211, 153, 0.45); padding: 3px 10px; border-radius: 7px;">
                                        Op. MP #<?= htmlspecialchars($paidOrderDoc['mp_payment_id']) ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                            <p style="margin: 0; color: #D1FAE5; font-size: 0.89rem; line-height: 1.48;">
                                Tu trámite está confirmado en Bóveda Criptográfica. Cada compareciente debe proceder con su firma electrónica conforme a la Ley N° 19.799.
                            </p>
                        </div>
                    </div>
                    <?php if (!empty($paidOrderDoc['external_reference'])): ?>
                        <a href="comprobante.php?ref=<?= urlencode($paidOrderDoc['external_reference']) ?>" target="_blank" class="btn-voucher-sii">
                            <i class="fas fa-receipt"></i> Ver Comprobante (Voucher SII)
                        </a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <!-- Tarjeta Principal del Documento -->
            <div class="firm-card">
                <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1.15rem; border-bottom: 1px solid rgba(186, 230, 253, 0.16); padding-bottom: 1.4rem; margin-bottom: 1.6rem;">
                    <div>
                        <div style="display: flex; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 0.75rem;">
                            <div class="meta-pill">
                                <i class="fas fa-fingerprint" style="color:#38BDF8;"></i> Folio Oficial: <?= htmlspecialchars($document['codigo_verificacion']) ?>
                            </div>
                            <?php if (($document['tipo_firma'] ?? 'FES') === 'FEA'): ?>
                                <span class="pill-fea">
                                    <i class="fas fa-award" style="color:#FBBF24;"></i> Firma Electrónica Avanzada (FEA Ley 19.799)
                                </span>
                            <?php else: ?>
                                <span class="pill-fes">
                                    <i class="fas fa-shield-check" style="color:#34D399;"></i> Firma Electrónica Simple (FES)
                                </span>
                            <?php endif; ?>
                        </div>
                        <h1 style="margin: 0; font-family: var(--font-display); color: #FFFFFF; font-size: 1.6rem; font-weight: 900; letter-spacing: -0.02em; line-height: 1.25;">
                            <?= htmlspecialchars($document['titulo'] ?: $document['template_nombre']) ?>
                        </h1>
                    </div>
                    <div style="text-align: right;">
                        <span class="pill-doc-status <?= $allSignersCompleted ? 'pill-doc-signed' : 'pill-doc-pending' ?>">
                            <i class="fas <?= $allSignersCompleted ? 'fa-circle-check' : 'fa-clock' ?>"></i>
                            <?= htmlspecialchars($document['estado']) ?>
                        </span>
                        <div style="font-size: 0.79rem; color: #94A3B8; margin-top: 6px;">
                            Emitido: <strong style="color:#CBD5E1;"><?= date('d/m/Y H:i', strtotime($document['created_at'])) ?></strong>
                        </div>
                    </div>
                </div>

                <!-- [SOL-0224 / SN-103] Visor y Lectura Previa del Documento (Ley 19.799) -->
                <div class="sn-preview-callout">
                    <div style="display: flex; align-items: center; gap: 14px; flex: 1; min-width: 250px;">
                        <div style="width: 48px; height: 48px; border-radius: 13px; background: rgba(56, 189, 248, 0.14); border: 1px solid rgba(56, 189, 248, 0.35); color: #38BDF8; display: flex; align-items: center; justify-content: center; font-size: 1.3rem; flex-shrink: 0;">
                            <i class="fas fa-file-contract"></i>
                        </div>
                        <div>
                            <h4 style="margin: 0 0 3px; font-family: var(--font-display); color: #FFFFFF; font-size: 1.02rem; font-weight: 800;">
                                Lectura Íntegra del Documento (Ley N° 19.799)
                            </h4>
                            <p style="margin: 0; font-size: 0.84rem; color: #94A3B8; line-height: 1.45;">
                                Conforme a la legislación chilena, examina las cláusulas y el instrumento PDF oficial antes de estampar tu firma.
                            </p>
                        </div>
                    </div>
                    <div style="display: flex; align-items: center; gap: 0.65rem; flex-wrap: wrap;">
                        <button type="button" onclick="openDocumentPreviewModal()" class="btn-preview-doc">
                            <i class="fas fa-eye"></i> Leer / Previsualizar Documento
                        </button>
                        <?php if ($allSignersCompleted): ?>
                            <a href="api/index.php?action=download_document_pdf&code=<?= urlencode($document['codigo_verificacion']) ?><?= !empty($requestedSignerToken) ? '&token=' . urlencode($requestedSignerToken) : '' ?>" target="_blank" class="btn-sign-now" style="padding: 0.65rem 1.2rem; font-size: 0.88rem;">
                                <i class="fas fa-file-arrow-down"></i> Descargar PDF Firmado
                            </a>
                        <?php endif; ?>
                    </div>
                </div>

                <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.5rem; margin-bottom: 1.1rem;">
                    <h3 style="margin: 0; font-family: var(--font-display); font-size: 1.08rem; font-weight: 800; color: #FFFFFF; display: flex; align-items: center; gap: 9px;">
                        <i class="fas fa-users" style="color: #38BDF8;"></i> Comparecientes y Firmas Requeridas
                    </h3>
                    <span style="font-size: 0.8rem; font-weight: 700; color: #94A3B8;">
                        Progreso: <strong style="color: <?= $allSignersCompleted ? '#34D399' : '#38BDF8' ?>;"><?= $signedSignersCount ?> de <?= $totalSignersCount ?></strong> firma(s)
                    </span>
                </div>

                <!-- Lista de Firmantes -->
                <div class="signers-list">
                    <?php foreach ($signers as $idx => $s): ?>
                        <?php
                        $isSigned = ($s['estado_firma'] === 'FIRMADO');
                        $rowSignerToken = $s['token_acceso'] ?? '';
                        $signDirectUrl = "firmar.php?code={$document['codigo_verificacion']}&token={$rowSignerToken}";
                        $wsShareUrl = "https://wa.me/" . preg_replace('/\D/', '', (string)($s['telefono'] ?? '')) . "?text=" . urlencode("Hola {$s['nombre_completo']}, en SinNotario.cl el trámite '{$document['titulo']}' está listo para tu firma electrónica: {$activeBaseUrl}/{$signDirectUrl}");
                        ?>
                        <div class="signer-row">
                            <div class="signer-info">
                                <h4><?= htmlspecialchars($s['nombre_completo']) ?></h4>
                                <p>
                                    <strong><?= htmlspecialchars($s['tipo_documento'] ?? 'RUT') ?>:</strong> <?= htmlspecialchars($s['rut'] ?: $s['numero_identificacion']) ?> &bull; 
                                    <strong>Rol:</strong> <?= htmlspecialchars($s['rol_firmante']) ?>
                                    <?php if (!empty($s['email'])): ?> &bull; <?= htmlspecialchars($s['email']) ?><?php endif; ?>
                                    <?php if (!empty($s['telefono'])): ?> &bull; <?= htmlspecialchars($s['telefono']) ?><?php endif; ?>
                                </p>
                            </div>
                            <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                                <?php if ($isSigned): ?>
                                    <span style="background: rgba(16, 185, 129, 0.20); color: #6EE7B7; border: 1px solid rgba(52, 211, 153, 0.45); font-weight: 800; font-size: 0.8rem; padding: 7px 14px; border-radius: 9px; display: inline-flex; align-items: center; gap: 6px;">
                                        <i class="fas fa-check-circle"></i> FIRMADO
                                    </span>
                                <?php else: ?>
                                    <?php if (($s['estado_firma'] ?? '') === 'EN_PROCESO_FEA'): ?>
                                        <span style="background: rgba(245, 158, 11, 0.16); color: #FDE68A; border: 1px solid rgba(251, 191, 36, 0.42); font-weight: 800; font-size: 0.75rem; padding: 6px 11px; border-radius: 8px; display: inline-flex; align-items: center; gap: 5px;">
                                            <i class="fas fa-stopwatch"></i> En proceso ClaveÚnica (10 min)
                                        </span>
                                    <?php endif; ?>
                                    <button type="button" class="btn-sign-now" onclick="openSignatureModal('<?= htmlspecialchars($s['id']) ?>', '<?= htmlspecialchars(addslashes($s['nombre_completo'])) ?>', '<?= htmlspecialchars($s['rut'] ?: $s['numero_identificacion']) ?>')">
                                        <i class="fas <?= $isFeaDoc ? 'fa-award' : 'fa-pen-fancy' ?>"></i>
                                        <?= (($s['estado_firma'] ?? '') === 'EN_PROCESO_FEA') ? 'Reanudar / Reintentar FEA' : ($isFeaDoc ? 'Firmar con ClaveÚnica (FEA)' : 'Firmar Ahora') ?>
                                    </button>

                                    <?php if (!empty($s['telefono'])): ?>
                                        <a href="<?= htmlspecialchars($wsShareUrl) ?>" target="_blank" class="btn-whatsapp-share" title="Enviar enlace directo por WhatsApp">
                                            <i class="fab fa-whatsapp"></i> Compartir Link
                                        </a>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- Aviso de Resguardo y Continuidad -->
                <div class="sn-continuity-note">
                    <div style="width: 40px; height: 40px; border-radius: 11px; background: rgba(56, 189, 248, 0.12); border: 1px solid rgba(56, 189, 248, 0.28); color: #7DD3FC; display: flex; align-items: center; justify-content: center; font-size: 1.1rem; flex-shrink: 0;">
                        <i class="fas fa-shield-halved"></i>
                    </div>
                    <p style="margin: 0; font-size: 0.85rem; color: #CBD5E1; line-height: 1.55;">
                        <strong style="color: #FFFFFF;">¿Deseas firmar desde otro dispositivo o continuar más tarde?</strong><br>
                        Hemos despachado el enlace cifrado y tu Folio <code style="color:#7DD3FC; background:rgba(56,189,248,0.12); padding:1px 6px; border-radius:5px;"><?= htmlspecialchars($document['codigo_verificacion']) ?></code> a tu correo electrónico<?= !empty($paidOrderDoc['external_reference']) ? ' junto con tu Comprobante de Pago Electrónico' : '' ?> para que cualquier compareciente retome el proceso en 1 clic.
                    </p>
                </div>
            </div>

        <?php endif; ?>
    </div>

    <footer class="sn-vault-footer">
        <div class="sn-vault-footer-inner">
            <div>&copy; <?= date('Y') ?> <strong>SinNotario.cl</strong> &bull; Infraestructura Criptográfica Ley N° 19.799</div>
            <div class="sn-vault-footer-links">
                <a href="verificar.php<?= !empty($code) ? '?code=' . urlencode($code) : '' ?>">Verificador SHA-256</a>
                <a href="marco-legal.php">Marco Legal</a>
                <a href="terminos-condiciones.php">Términos</a>
                <a href="politica-privacidad.php">Privacidad</a>
            </div>
        </div>
    </footer>

    <?php if ($document): ?>
    <?php $pdfDownloadToken = !empty($requestedSignerToken) ? $requestedSignerToken : ($signers[0]['token_acceso'] ?? ''); ?>
    <!-- Modal Visor de Lectura Íntegra del Documento (Spatial Vault V2 — SOL-0224 / SOL-0501) -->
    <div id="modalDocumentPreview" style="display: none; position: fixed; inset: 0; background: rgba(2, 6, 18, 0.82); z-index: 10000; align-items: center; justify-content: center; padding: 1.25rem; backdrop-filter: blur(10px); -webkit-backdrop-filter: blur(10px);">
        <div style="background: #071126; border: 1px solid rgba(186, 230, 253, 0.28); border-radius: 20px; max-width: 860px; width: 100%; height: 90vh; max-height: 860px; display: flex; flex-direction: column; box-shadow: 0 30px 70px rgba(0,0,0,0.85); overflow: hidden;">
            <!-- Cabecera Visor -->
            <div style="padding: 1.15rem 1.6rem; border-bottom: 1px solid rgba(186, 230, 253, 0.16); display: flex; justify-content: space-between; align-items: center; background: rgba(3, 8, 22, 0.9);">
                <div style="display: flex; align-items: center; gap: 12px;">
                    <div style="width: 38px; height: 38px; border-radius: 10px; background: rgba(56, 189, 248, 0.16); border: 1px solid rgba(56, 189, 248, 0.4); color: #38BDF8; display: flex; align-items: center; justify-content: center;">
                        <i class="fas fa-file-contract"></i>
                    </div>
                    <div>
                        <h3 style="margin: 0; font-family: var(--font-display); color: #FFFFFF; font-size: 1.08rem; font-weight: 800;">
                            <?= htmlspecialchars($document['titulo'] ?: 'Documento Legal') ?>
                        </h3>
                        <span style="font-size: 0.76rem; color: #94A3B8;">
                            Folio Oficial: <code style="color: #7DD3FC;"><?= htmlspecialchars($document['codigo_verificacion']) ?></code>
                        </span>
                    </div>
                </div>
                <button type="button" onclick="closeDocumentPreviewModal()" style="background: rgba(255,255,255,0.08); border: 1px solid rgba(255,255,255,0.18); width: 34px; height: 34px; border-radius: 9px; font-size: 1.25rem; color: #CBD5E1; cursor: pointer; line-height: 1;">&times;</button>
            </div>

            <!-- Cuerpo / Texto y PDF del Documento -->
            <div style="flex: 1; padding: 1.35rem; overflow-y: auto; background: #040A18;">
                <?php if (!empty($document['contenido_html'])): ?>
                    <div class="legal-document-content" style="background: #FFFFFF; border-radius: 12px; padding: 1.75rem 2rem; font-family: 'Georgia', serif; font-size: 1.02rem; line-height: 1.78; color: #0F172A; margin-bottom: 1.35rem; box-shadow: 0 12px 30px rgba(0,0,0,0.4);">
                        <?= $document['contenido_html'] ?>
                    </div>
                <?php endif; ?>

                <!-- Visor PDF embebido para lectura íntegra oficial (SOL-0257 / SN-110) -->
                <div style="border: 1px solid rgba(186, 230, 253, 0.22); border-radius: 12px; overflow: hidden; background: #071126;">
                    <div style="background: rgba(14, 165, 233, 0.14); border-bottom: 1px solid rgba(186, 230, 253, 0.18); color: #FFFFFF; padding: 10px 16px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; font-size: 0.86rem;">
                        <span style="font-weight: 700; display: flex; align-items: center; gap: 8px;">
                            <i class="fas fa-file-pdf" style="color: #38BDF8;"></i> Instrumento PDF Oficial Resguardado en Bóveda Cloudflare R2
                        </span>
                        <a href="api/index.php?action=download_document_pdf&code=<?= urlencode($document['codigo_verificacion']) ?><?= !empty($pdfDownloadToken) ? '&token=' . urlencode($pdfDownloadToken) : '' ?>" target="_blank" style="color: #BAE6FD; background: rgba(56, 189, 248, 0.16); border: 1px solid rgba(56, 189, 248, 0.45); padding: 5px 12px; border-radius: 8px; text-decoration: none; font-size: 0.8rem; font-weight: 700; display: inline-flex; align-items: center; gap: 6px;">
                            <i class="fas fa-external-link-alt"></i> Abrir PDF en Pestaña Nueva
                        </a>
                    </div>
                    <iframe src="api/index.php?action=download_document_pdf&code=<?= urlencode($document['codigo_verificacion']) ?><?= !empty($pdfDownloadToken) ? '&token=' . urlencode($pdfDownloadToken) : '' ?>#toolbar=0" style="width: 100%; height: 600px; border: none; display: block; background: #FFFFFF;" title="Visor Documento PDF"></iframe>
                </div>
            </div>

            <!-- Pie Visor -->
            <div style="padding: 0.95rem 1.6rem; border-top: 1px solid rgba(186, 230, 253, 0.16); background: rgba(3, 8, 22, 0.92); display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.75rem;">
                <div style="font-size: 0.8rem; color: #94A3B8; display: flex; align-items: center; gap: 7px;">
                    <i class="fas fa-scale-balanced" style="color: #34D399;"></i> Certificación bajo Ley N° 19.799 sobre Documentos Electrónicos
                </div>
                <button type="button" onclick="closeDocumentPreviewModal()" class="btn-sign-now" style="padding: 0.58rem 1.3rem; font-size: 0.88rem;">
                    Entendido / Cerrar Visor
                </button>
            </div>
        </div>
    </div>

    <!-- Modal de Confirmación y Estampa de Firma (Spatial Vault V2) -->
    <div id="modalSign" style="display: none; position: fixed; inset: 0; background: rgba(2, 6, 18, 0.82); z-index: 9999; align-items: center; justify-content: center; padding: 1rem; backdrop-filter: blur(10px); -webkit-backdrop-filter: blur(10px);">
        <div style="background: linear-gradient(165deg, #0B1936 0%, #050D20 100%); border: 1px solid rgba(186, 230, 253, 0.28); border-radius: 20px; max-width: 530px; width: 100%; padding: 2rem; box-shadow: 0 28px 65px rgba(0,0,0,0.85);">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.25rem;">
                <h3 style="margin: 0; font-family: var(--font-display); color: #FFFFFF; font-size: 1.22rem; font-weight: 900; display: flex; align-items: center; gap: 9px;">
                    <i class="fas fa-fingerprint" style="color: #34D399;"></i> Estampar Firma Digital
                </h3>
                <button type="button" onclick="closeSignatureModal()" style="background: rgba(255,255,255,0.08); border: 1px solid rgba(255,255,255,0.18); width: 32px; height: 32px; border-radius: 8px; font-size: 1.2rem; color: #CBD5E1; cursor: pointer;">&times;</button>
            </div>
            
            <p style="font-size: 0.92rem; color: #CBD5E1; line-height: 1.55; margin-bottom: 1.25rem;">
                Estás a punto de suscribir electrónicamente este instrumento como <strong id="modalSignerName" style="color: #FFFFFF;">-</strong> (ID/RUT: <span id="modalSignerRut" style="color: #7DD3FC; font-family: monospace;">-</span>) conforme a la <strong style="color: #FFFFFF;">Ley N° 19.799</strong> de Firma Electrónica en Chile.
            </p>

            <?php if (!empty($isFeaDoc)): ?>
                <div style="background: rgba(245, 158, 11, 0.14); border: 1px solid rgba(251, 191, 36, 0.45); border-radius: 12px; padding: 1rem 1.15rem; margin-bottom: 1rem; font-size: 0.84rem; color: #FEF3C7; line-height: 1.52;">
                    <div style="font-weight: 800; color: #FDE68A; margin-bottom: 4px;">
                        <i class="fas fa-key" style="color: #FBBF24;"></i> Importante — Flujo Oficial ClaveÚnica + PIN de 2 Caracteres:
                    </div>
                    1. Serás redirigido a la plataforma acreditada <strong>FirmaYa / IDOK</strong> para autenticarte con <strong>ClaveÚnica</strong> y preguntas de identidad (VIMP).<br>
                    2. Crearás un <strong>PIN de 2 caracteres alfanuméricos</strong> (ej. <code>A7</code>). <strong>Recuérdalo</strong>: dispondrás de una ventana de <strong>10 minutos</strong> para ingresarlo en la pantalla siguiente y aplicar tu Firma Electrónica Avanzada (sin OTP).
                </div>
            <?php endif; ?>

            <div style="background: rgba(16, 185, 129, 0.12); border: 1px solid rgba(52, 211, 153, 0.35); border-radius: 12px; padding: 1rem 1.15rem; margin-bottom: 1.5rem; font-size: 0.84rem; color: #D1FAE5; line-height: 1.5;">
                <i class="fas fa-lock" style="color: #34D399;"></i> Tu firma estampará sello de tiempo criptográfico, huella SHA-256 inmutable y custodia cifrada en Bóveda Cloudflare R2 con código QR verificable públicamente.
            </div>

            <div style="display: flex; justify-content: flex-end; gap: 0.75rem; flex-wrap: wrap;">
                <button type="button" onclick="closeSignatureModal()" class="sn-btn-glass" style="border-radius: 11px; padding: 0.65rem 1.2rem;">
                    Cancelar
                </button>
                <button type="button" id="btnConfirmSign" onclick="executeSign()" class="btn-sign-now">
                    <i class="fas <?= !empty($isFeaDoc) ? 'fa-arrow-up-right-from-square' : 'fa-check' ?>"></i>
                    <?= !empty($isFeaDoc) ? 'Ir a ClaveÚnica y Firmar (FEA)' : 'Confirmar y Firmar' ?>
                </button>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <script>
        let currentSignerId = null;

        function openDocumentPreviewModal() {
            const modal = document.getElementById('modalDocumentPreview');
            if (modal) modal.style.display = 'flex';
        }

        function closeDocumentPreviewModal() {
            const modal = document.getElementById('modalDocumentPreview');
            if (modal) modal.style.display = 'none';
        }

        function openSignatureModal(signerId, name, rut) {
            currentSignerId = signerId;
            document.getElementById('modalSignerName').innerText = name;
            document.getElementById('modalSignerRut').innerText = rut;
            document.getElementById('modalSign').style.display = 'flex';
        }

        function closeSignatureModal() {
            document.getElementById('modalSign').style.display = 'none';
            currentSignerId = null;
        }

        const IS_FEA_DOCUMENT = <?= !empty($isFeaDoc) ? 'true' : 'false' ?>;
        let isRedirectingToFirmaYaSpot = false;

        window.addEventListener('pageshow', (ev) => {
            const btnSign = document.getElementById('btnConfirmSign');
            if (btnSign && ((ev && ev.persisted) || isRedirectingToFirmaYaSpot)) {
                isRedirectingToFirmaYaSpot = false;
                btnSign.disabled = false;
                btnSign.innerHTML = IS_FEA_DOCUMENT
                    ? '<i class="fas fa-arrow-up-right-from-square"></i> Ir a ClaveÚnica y Firmar (FEA)'
                    : '<i class="fas fa-check"></i> Confirmar y Firmar';
            }
        });

        async function executeSign() {
            if (!currentSignerId) return;
            const btn = document.getElementById('btnConfirmSign');
            const defaultBtnHtml = IS_FEA_DOCUMENT
                ? '<i class="fas fa-arrow-up-right-from-square"></i> Ir a ClaveÚnica y Firmar (FEA)'
                : '<i class="fas fa-check"></i> Confirmar y Firmar';

            btn.disabled = true;
            btn.innerHTML = IS_FEA_DOCUMENT
                ? '<i class="fas fa-spinner fa-spin"></i> Conectando con FirmaYa / ClaveÚnica...'
                : '<i class="fas fa-spinner fa-spin"></i> Estampando Firma...';

            try {
                const res = await fetch('api/index.php?action=sign_document_signer', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ signer_id: currentSignerId })
                });
                const data = await res.json();
                if (data.success) {
                    const redirectTarget = (data.data && (data.data.signup_url || data.data.auth_url)) ? (data.data.signup_url || data.data.auth_url) : null;
                    if (data.data && data.data.requires_redirect && redirectTarget) {
                        isRedirectingToFirmaYaSpot = true;
                        window.location.href = redirectTarget;
                        return;
                    }
                    alert('¡Firma electrónica estampada exitosamente!');
                    window.location.reload();
                } else {
                    alert('Error: ' + (data.error || 'No se pudo iniciar o estampar la firma.'));
                    btn.disabled = false;
                    btn.innerHTML = defaultBtnHtml;
                }
            } catch (err) {
                alert('Error de conexión al procesar la firma del documento.');
                btn.disabled = false;
                btn.innerHTML = defaultBtnHtml;
            }
        }

        // SOL-0499: Reintentar pago desde firmar.php ante retorno failure/pending + recuperación bfcache
        let isFirmarRedirectingToGateway = false;
        const FIRMAR_RETRY_PAYLOAD = <?= json_encode([
            'document_id' => isset($document['id']) ? (int)$document['id'] : 0,
            'gateway' => !empty($lastUnpaidOrderDoc['pasarela']) ? $lastUnpaidOrderDoc['pasarela'] : 'MERCADO_PAGO',
            'billing_doc_type' => !empty($lastUnpaidOrderDoc['billing_doc_type']) ? $lastUnpaidOrderDoc['billing_doc_type'] : 'boleta',
            'billing_rut' => $lastUnpaidOrderDoc['billing_rut'] ?? '',
            'billing_razon_social' => $lastUnpaidOrderDoc['billing_razon_social'] ?? '',
            'billing_giro' => $lastUnpaidOrderDoc['billing_giro'] ?? '',
            'billing_direccion' => $lastUnpaidOrderDoc['billing_direccion'] ?? '',
            'billing_comuna' => $lastUnpaidOrderDoc['billing_comuna'] ?? '',
            'billing_ciudad' => $lastUnpaidOrderDoc['billing_ciudad'] ?? '',
            'billing_email' => $lastUnpaidOrderDoc['billing_email'] ?? '',
        ]) ?>;

        window.addEventListener('pageshow', (ev) => {
            const btn = document.getElementById('btnRetryFirmarPayment');
            if (btn && ((ev && ev.persisted) || isFirmarRedirectingToGateway)) {
                isFirmarRedirectingToGateway = false;
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-redo-alt"></i> Reintentar Pago Ahora';
            }
        });

        async function retryDocumentPaymentFromFirmar() {
            const btn = document.getElementById('btnRetryFirmarPayment');
            if (!btn || !FIRMAR_RETRY_PAYLOAD.document_id) return;
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Conectando con pasarela...';
            try {
                const res = await fetch('api/index.php?action=pay_document', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(FIRMAR_RETRY_PAYLOAD)
                });
                const json = await res.json();
                if (json.success && json.data && (json.data.init_point || json.data.payment_url)) {
                    isFirmarRedirectingToGateway = true;
                    window.location.href = json.data.init_point || json.data.payment_url;
                    return;
                }
                alert('No se pudo iniciar la pasarela: ' + (json.error || 'Intenta nuevamente'));
            } catch (e) {
                alert('Error de conexión con la pasarela de pago.');
            }
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-redo-alt"></i> Reintentar Pago Ahora';
        }
    </script>
    <script src="assets/js/mobile-nav.js?v=20270101_1" defer></script>
</body>
</html>
