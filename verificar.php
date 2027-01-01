<?php
/**
 * SinNotario.cl - Portal Oficial de Verificación Pública y Trazabilidad Forense (Módulo 4)
 * Valida la autenticidad, autoría e integridad de cualquier documento bajo la Ley N° 19.799.
 * Soporta 3 vías de verificación:
 * 1. Código Alfanumérico Único de Verificación (Folio: SN-XXXX-XXXX).
 * 2. Escaneo Directo de Código QR Dinámico (?code=SN-XXXX / ?doc=SN-XXXX).
 * 3. Cotejo Forense por Carga de Archivo PDF (Cálculo y Contraste de Hash SHA-256).
 */
require_once __DIR__ . '/database/Database.php';
$config = require __DIR__ . '/config/app.php';
require_once __DIR__ . '/src/Services/AuthService.php';

$currentUser = AuthService::getCurrentUser();
$isB2bUser = $currentUser && (($currentUser['tipo_persona'] ?? '') === 'JURIDICA' || !empty($currentUser['empresa_rut']) || !empty($currentUser['empresa_razon_social']));

$supportWaUrl = 'https://wa.me/' . ($config['support_whatsapp_digits'] ?? '56984180479');
$supportWaDisplay = $config['support_whatsapp_display'] ?? '+56 9 8418 0479';

$code = isset($_GET['code']) ? trim($_GET['code']) : (isset($_GET['doc']) ? trim($_GET['doc']) : '');
$hashParam = isset($_GET['hash']) ? trim($_GET['hash']) : '';
$paymentStatus = isset($_GET['payment_status']) ? trim($_GET['payment_status']) : (isset($_GET['collection_status']) ? trim($_GET['collection_status']) : '');
if ($paymentStatus === 'approved') {
    $paymentStatus = 'success';
}
$externalRef = isset($_GET['external_ref']) ? trim($_GET['external_ref']) : '';
$orderIdParam = isset($_GET['order_id']) ? trim($_GET['order_id']) : '';
$collectionIdParam = isset($_GET['collection_id']) ? trim($_GET['collection_id']) : (isset($_GET['payment_id']) ? trim($_GET['payment_id']) : '');

// Sincronización y Backup de Notificaciones: si el usuario retorna tras pagar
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
        error_log("Error en sincronización backup de verificar.php: " . $e->getMessage());
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verificador Oficial de Documentos y Firmas | SinNotario.cl</title>
    <meta name="description" content="Portal público de verificación de autenticidad y cotejo forense SHA-256 para contratos y documentos firmados bajo la Ley N° 19.799 en SinNotario.cl.">
    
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
            --vault-border: rgba(186, 230, 253, 0.25);
            --vault-sky: #38BDF8;
            --vault-emerald: #34D399;
            --font-display: 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif;
            --font-sans: 'Inter', system-ui, -apple-system, sans-serif;
        }

        html, body {
            background-color: #030816 !important;
            color: #FFFFFF !important;
            font-family: var(--font-sans) !important;
            overflow-x: hidden;
            margin: 0;
            padding: 0;
            min-height: 100vh;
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
                radial-gradient(ellipse 55% 55% at 100% 60%, rgba(16, 185, 129, 0.09) 0%, transparent 60%),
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

        .sn-luminous-ice {
            display: inline-block;
            padding-block: 0.08em;
            text-shadow: none !important;
            background-image: linear-gradient(115deg, #ffffff 0%, #bae6fd 26%, #38bdf8 55%, #ffffff 100%);
            -webkit-background-clip: text;
            background-clip: text;
            color: transparent;
            -webkit-text-fill-color: transparent;
        }

        /* =====================================================================
           1. EXECUTIVE NAVBAR (1:1 WITH SINNOTARIO VAULT)
           ===================================================================== */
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
            width: 72px;
            height: 72px;
            flex-shrink: 0;
            transition: transform 0.28s cubic-bezier(0.22, 1, 0.36, 1);
            filter: drop-shadow(0 10px 22px rgba(0, 0, 0, 0.92));
        }

        .sn-brand-link:hover .sn-brand-emblem {
            transform: scale(1.05);
        }

        .sn-brand-title {
            font-size: 34px;
        }

        .sn-brand-sub {
            margin-top: 0.4rem;
            display: flex;
            align-items: center;
            gap: 0.55rem;
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-size: 12.5px;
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
            padding: 0.52rem 1.15rem;
            font-size: 15.5px;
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

        .sn-nav-item.active {
            background: #FFFFFF;
            color: #030816 !important;
            font-weight: 800;
            box-shadow: 0 2px 12px rgba(255, 255, 255, 0.28);
            display: inline-flex;
            align-items: center;
            gap: 0.45rem;
        }

        .sn-header-actions {
            display: flex;
            align-items: center;
            gap: 0.65rem;
            flex-shrink: 0;
        }

        .sn-btn-glass {
            display: inline-flex;
            align-items: center;
            gap: 0.48rem;
            white-space: nowrap;
            border-radius: 9999px;
            border: 1px solid rgba(255, 255, 255, 0.30);
            background: rgba(255, 255, 255, 0.08);
            padding: 0.58rem 1.15rem;
            font-size: 14px;
            font-weight: 600;
            color: #FFFFFF !important;
            text-decoration: none;
            cursor: pointer;
            transition: all 0.2s ease;
        }

        .sn-btn-glass:hover {
            border-color: #FFFFFF;
            background: rgba(255, 255, 255, 0.16);
        }

        .sn-btn-white-pill {
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            white-space: nowrap;
            border-radius: 9999px;
            border: none;
            background: #FFFFFF;
            padding: 0.6rem 1.3rem;
            font-size: 14px;
            font-weight: 800;
            color: #030816 !important;
            text-decoration: none;
            cursor: pointer;
            box-shadow: 0 0 26px rgba(255, 255, 255, 0.32);
            transition: all 0.2s ease;
        }

        .sn-btn-white-pill:hover {
            transform: scale(1.03);
            background: #F0F9FF;
        }

        @media (max-width: 1460px) {
            .sn-vault-header-inner {
                padding: 0.65rem 1.15rem;
                gap: 0.65rem;
            }
            .sn-brand-link {
                gap: 0.85rem;
            }
            .sn-brand-emblem {
                width: 60px;
                height: 60px;
            }
            .sn-brand-title {
                font-size: 29px;
            }
            .sn-brand-sub {
                font-size: 10.5px;
                letter-spacing: 0.18em;
            }
            .sn-capsule-nav {
                gap: 0.2rem;
                padding: 0.3rem;
            }
            .sn-nav-item {
                padding: 0.46rem 0.85rem;
                font-size: 14px;
            }
            .sn-header-actions {
                gap: 0.45rem;
            }
            .sn-btn-glass,
            .sn-btn-white-pill {
                padding: 0.52rem 0.98rem;
                font-size: 13.5px;
            }
            .sn-hide-laptop {
                display: none !important;
            }
        }

        @media (max-width: 1140px) {
            .sn-capsule-nav {
                display: none;
            }
            .sn-brand-emblem {
                width: 54px;
                height: 54px;
            }
            .sn-brand-title {
                font-size: 26px;
            }
        }

        /* =====================================================================
           2. VERIFICATION HERO & FORENSIC STUDIO CONSOLE
           ===================================================================== */
        .verif-hero {
            position: relative;
            z-index: 10;
            max-width: 1120px;
            margin: 2.25rem auto 1.5rem;
            padding: 0 1.5rem;
            text-align: center;
        }

        .verif-badge-top {
            display: inline-flex;
            align-items: center;
            gap: 0.55rem;
            background: linear-gradient(90deg, rgba(6, 40, 34, 0.95), rgba(10, 56, 48, 0.95), rgba(6, 40, 34, 0.95));
            color: #ECFDF5;
            border: 1.5px solid rgba(110, 231, 183, 0.85);
            padding: 0.45rem 1.2rem;
            border-radius: 9999px;
            font-size: 0.82rem;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.14em;
            margin-bottom: 1.15rem;
            box-shadow: 0 0 26px rgba(52, 211, 153, 0.32), 0 8px 24px rgba(0, 0, 0, 0.8);
        }

        .verif-hero h1 {
            font-family: var(--font-display);
            font-size: clamp(2rem, 3.2vw, 2.85rem);
            font-weight: 800;
            margin: 0 auto 0.75rem;
            letter-spacing: -0.025em;
            line-height: 1.14;
            color: #FFFFFF;
            max-width: 820px;
        }

        .verif-hero p {
            font-size: 1.04rem;
            color: #CBD5E1;
            max-width: 720px;
            margin: 0 auto;
            line-height: 1.6;
        }

        .verif-container {
            max-width: 1080px;
            margin: 1.5rem auto 4.5rem;
            padding: 0 1.5rem;
            position: relative;
            z-index: 10;
        }

        .verif-methods-card {
            position: relative;
            background: linear-gradient(165deg, rgba(13, 27, 58, 0.95) 0%, rgba(5, 11, 26, 0.98) 100%);
            border-radius: 24px;
            box-shadow: 0 30px 70px rgba(0, 0, 0, 0.88), inset 0 1px 0 rgba(255, 255, 255, 0.22);
            border: 1px solid var(--vault-border);
            padding: 2.25rem;
            backdrop-filter: blur(28px);
            -webkit-backdrop-filter: blur(28px);
            overflow: hidden;
        }

        .verif-methods-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 2.5rem;
            right: 2.5rem;
            height: 3px;
            border-radius: 0 0 999px 999px;
            background: linear-gradient(90deg, transparent, #38BDF8 25%, #FFFFFF 50%, #34D399 75%, transparent);
        }

        /* Capsule Tabs */
        .tab-nav {
            display: flex;
            flex-wrap: wrap;
            gap: 0.45rem;
            margin-bottom: 1.75rem;
            padding: 0.42rem;
            border-radius: 16px;
            background: rgba(4, 10, 24, 0.90);
            border: 1px solid rgba(255, 255, 255, 0.18);
        }

        .tab-btn {
            flex: 1;
            min-width: 240px;
            background: transparent;
            border: none;
            border-radius: 12px;
            padding: 0.78rem 1.25rem;
            font-family: var(--font-display);
            font-size: 0.95rem;
            font-weight: 700;
            color: #CBD5E1;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.55rem;
            transition: all 0.2s ease;
        }

        .tab-btn:hover {
            color: #FFFFFF;
            background: rgba(255, 255, 255, 0.08);
        }

        .tab-btn.active {
            color: #030816 !important;
            background: #FFFFFF !important;
            font-weight: 800;
            box-shadow: 0 4px 18px rgba(255, 255, 255, 0.28);
        }

        .tab-btn.active i {
            color: #0284C7 !important;
        }

        .tab-content {
            display: none;
        }

        .tab-content.active {
            display: block;
        }

        /* Folio Input & Submit */
        .search-box-row {
            display: flex;
            gap: 0.85rem;
            flex-wrap: wrap;
        }

        .search-box-input {
            flex: 1;
            min-width: 260px;
            padding: 0.98rem 1.35rem;
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-size: 1.08rem;
            font-weight: 700;
            background: #040B1A;
            border: 1.5px solid rgba(125, 211, 252, 0.45);
            border-radius: 14px;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            color: #FFFFFF;
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }

        .search-box-input::placeholder {
            color: #64748B;
            text-transform: none;
            letter-spacing: normal;
            font-family: var(--font-sans);
            font-weight: 500;
        }

        .search-box-input:focus {
            outline: none;
            border-color: #FFFFFF;
            box-shadow: 0 0 0 3px rgba(56, 189, 248, 0.28);
        }

        .btn-verif-submit {
            background: #FFFFFF;
            color: #030816;
            border: 1px solid #FFFFFF;
            border-radius: 14px;
            padding: 0.95rem 1.85rem;
            font-family: var(--font-display);
            font-size: 0.98rem;
            font-weight: 800;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.6rem;
            box-shadow: 0 0 26px rgba(255, 255, 255, 0.30);
            transition: all 0.2s ease;
        }

        .btn-verif-submit i {
            color: #0284C7;
        }

        .btn-verif-submit:hover:not(:disabled) {
            background: #E0F2FE;
            transform: translateY(-1px);
            box-shadow: 0 0 32px rgba(125, 211, 252, 0.45);
        }

        .btn-verif-submit:disabled {
            opacity: 0.65;
            cursor: not-allowed;
        }

        /* Forensic SHA-256 Dropzone */
        .dropzone-area {
            border: 2px dashed rgba(125, 211, 252, 0.50);
            border-radius: 18px;
            padding: 2.75rem 1.5rem;
            text-align: center;
            background: radial-gradient(circle at 50% 0%, rgba(56, 189, 248, 0.14), rgba(4, 10, 24, 0.9) 70%);
            cursor: pointer;
            transition: all 0.25s ease;
        }

        .dropzone-area:hover,
        .dropzone-area.dragover {
            border-color: #7DD3FC;
            background: radial-gradient(circle at 50% 0%, rgba(56, 189, 248, 0.22), rgba(7, 16, 36, 0.95) 75%);
            transform: translateY(-2px);
        }

        /* Dynamic Verification Certificate Cards */
        .result-card {
            margin-top: 2rem;
            border-radius: 20px;
            padding: 2rem;
            animation: fadeIn 0.3s ease-in-out;
        }

        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .result-valid {
            background: linear-gradient(165deg, rgba(6, 32, 30, 0.94) 0%, rgba(5, 13, 28, 0.98) 100%);
            border: 1.5px solid rgba(52, 211, 153, 0.65);
            box-shadow: 0 22px 55px rgba(0, 0, 0, 0.8), 0 0 32px rgba(16, 185, 129, 0.16);
        }

        .result-invalid {
            background: linear-gradient(165deg, rgba(42, 10, 22, 0.94) 0%, rgba(10, 8, 22, 0.98) 100%);
            border: 1.5px solid rgba(251, 113, 133, 0.60);
            box-shadow: 0 22px 55px rgba(0, 0, 0, 0.8), 0 0 32px rgba(244, 63, 94, 0.16);
        }

        .status-header {
            display: flex;
            align-items: center;
            gap: 1.25rem;
            padding-bottom: 1.5rem;
            border-bottom: 1px solid rgba(186, 230, 253, 0.18);
            margin-bottom: 1.5rem;
        }

        .status-icon {
            width: 62px;
            height: 62px;
            border-radius: 18px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.8rem;
            flex-shrink: 0;
        }

        .status-icon-valid {
            background: rgba(16, 185, 129, 0.20);
            border: 1px solid rgba(52, 211, 153, 0.55);
            color: #34D399;
        }

        .status-icon-invalid {
            background: rgba(244, 63, 94, 0.20);
            border: 1px solid rgba(251, 113, 133, 0.55);
            color: #FDA4AF;
        }

        .meta-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(230px, 1fr));
            gap: 1rem;
            margin-bottom: 1.5rem;
        }

        .meta-item {
            background: rgba(4, 10, 24, 0.82);
            border: 1px solid rgba(186, 230, 253, 0.20);
            border-radius: 12px;
            padding: 1rem 1.15rem;
        }

        .meta-item label {
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.08em;
            font-weight: 700;
            color: #94A3B8;
            display: block;
            margin-bottom: 0.35rem;
        }

        .meta-item value {
            font-family: var(--font-display);
            font-size: 0.98rem;
            font-weight: 700;
            color: #FFFFFF;
            display: block;
            word-break: break-all;
        }

        .signers-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 0.75rem;
            font-size: 0.88rem;
            background: rgba(4, 10, 24, 0.75);
            border-radius: 12px;
            overflow: hidden;
        }

        .signers-table th {
            background: #061024;
            color: #BAE6FD;
            padding: 0.75rem 0.9rem;
            text-align: left;
            font-family: var(--font-display);
            font-size: 0.78rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            border-bottom: 1px solid rgba(186, 230, 253, 0.22);
        }

        .signers-table td {
            padding: 0.8rem 0.9rem;
            color: #F1F5F9;
            border-bottom: 1px solid rgba(148, 163, 184, 0.15);
        }

        .badge-pill {
            display: inline-flex;
            align-items: center;
            gap: 0.35rem;
            padding: 0.28rem 0.72rem;
            border-radius: 9999px;
            font-size: 0.75rem;
            font-weight: 800;
        }

        .badge-pill-success {
            background: rgba(16, 185, 129, 0.20);
            color: #6EE7B7;
            border: 1px solid rgba(52, 211, 153, 0.45);
        }

        .badge-pill-pending {
            background: rgba(245, 158, 11, 0.20);
            color: #FDE68A;
            border: 1px solid rgba(251, 191, 36, 0.45);
        }

        .forensic-hash-box {
            background: #030814;
            border: 1px solid rgba(52, 211, 153, 0.35);
            border-radius: 10px;
            padding: 0.9rem 1.1rem;
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            font-size: 0.84rem;
            color: #6EE7B7;
            word-break: break-all;
            margin-top: 0.5rem;
        }

        /* 4 Legal & Cryptographic Pillars */
        .sn-pillars-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(235px, 1fr));
            gap: 1.25rem;
            margin-top: 2.5rem;
        }

        .sn-pillar-card {
            background: linear-gradient(165deg, rgba(13, 26, 54, 0.92) 0%, rgba(6, 13, 30, 0.97) 100%);
            border: 1px solid rgba(186, 230, 253, 0.22);
            border-radius: 18px;
            padding: 1.5rem;
            box-shadow: 0 18px 44px rgba(0, 0, 0, 0.72), inset 0 1px 0 rgba(255, 255, 255, 0.16);
            transition: transform 0.22s ease, border-color 0.22s ease;
        }

        .sn-pillar-card:hover {
            transform: translateY(-3px);
            border-color: rgba(125, 211, 252, 0.55);
        }

        /* Footer */
        .sn-vault-footer {
            position: relative;
            z-index: 10;
            border-top: 1px solid rgba(255, 255, 255, 0.12);
            background: rgba(2, 6, 17, 0.92);
            padding: 2rem 1.5rem;
        }

        .sn-vault-footer-inner {
            max-width: 1140px;
            margin: 0 auto;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 1rem;
            font-size: 0.85rem;
            color: #94A3B8;
        }

        .sn-vault-footer-links {
            display: flex;
            flex-wrap: wrap;
            gap: 1.35rem;
        }

        .sn-vault-footer-links a {
            color: #CBD5E1;
            text-decoration: none;
            transition: color 0.2s ease;
        }

        .sn-vault-footer-links a:hover {
            color: #FFFFFF;
        }

        /* Print-Friendly Validation Certificate */
        @media print {
            html, body {
                background: #FFFFFF !important;
                color: #0F172A !important;
            }
            .sn-vault-backdrop,
            .sn-vault-header,
            .verif-hero,
            .tab-nav,
            #tab-folio,
            #tab-hash,
            .sn-pillars-grid,
            .sn-vault-footer,
            .no-print {
                display: none !important;
            }
            .verif-methods-card {
                background: #FFFFFF !important;
                border: none !important;
                box-shadow: none !important;
                padding: 0 !important;
            }
            .result-card,
            .meta-item,
            .forensic-hash-box,
            .signers-table,
            .signers-table th,
            .signers-table td {
                background: #FFFFFF !important;
                color: #0F172A !important;
                border-color: #CBD5E1 !important;
                box-shadow: none !important;
            }
            .meta-item value {
                color: #0F172A !important;
            }
        }
    </style>
    <link rel="stylesheet" href="assets/css/mobile-vault.css?v=20270101_1">
</head>
<body>

    <div class="sn-vault-backdrop" aria-hidden="true"></div>

    <!-- 1. EXECUTIVE NAVBAR (1:1 WITH SINNOTARIO VAULT) -->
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

            <!-- Center Smoked-Glass Capsule Menu -->
            <nav class="sn-capsule-nav" aria-label="Navegación principal">
                <a href="/" class="sn-nav-item">Inicio</a>
                <a href="/#catalogo" class="sn-nav-item">Contratos</a>
                <a href="/subir-documento.php" class="sn-nav-item">Subir mi PDF</a>
                <a href="/verificar.php" class="sn-nav-item active">
                    <i class="fas fa-qrcode" style="color:#059669;"></i> Verificar Firma
                </a>
                <a href="/empresas.php" class="sn-nav-item">Empresas</a>
            </nav>

            <!-- Right Executive Actions -->
            <div class="sn-header-actions">
                <a href="<?= $supportWaUrl ?>?text=Hola,%20necesito%20asistencia%20legal%20en%20SinNotario.cl" target="_blank" class="sn-btn-glass" title="Soporte Legal WhatsApp">
                    <i class="fab fa-whatsapp" style="color:#34D399;"></i> <span class="sn-hide-laptop">Asistencia</span>
                </a>
                <?php if ($currentUser): ?>
                    <a href="<?= $isB2bUser ? 'empresas.php' : 'mi-cuenta.php' ?>" class="sn-btn-glass">
                        <i class="fas fa-folder-open" style="color:#7DD3FC;"></i> <?= $isB2bUser ? 'Panel Empresa' : 'Mi Bóveda' ?>
                    </a>
                <?php else: ?>
                    <a href="login.php" class="sn-btn-glass">
                        <i class="fas fa-lock" style="color:#7DD3FC;"></i> Mi Cuenta
                    </a>
                <?php endif; ?>
                <a href="/#catalogo" class="sn-btn-white-pill">
                    <i class="fas fa-file-signature" style="color:#0284C7;"></i> Firmar Ahora
                </a>
            </div>
        </div>
    </header>

    <!-- 2. HERO SECTION -->
    <section class="verif-hero">
        <div class="verif-badge-top">
            <i class="fas fa-check-circle" style="color:#34D399;"></i>
            <span>Validez Legal Ley N° 19.799 · Bóveda Cloudflare R2</span>
        </div>
        <h1>
            Verificador Oficial y <span class="sn-luminous-ice">Cotejo Forense</span>
        </h1>
        <p>
            Comprueba en tiempo real la autenticidad, autoría, fecha cierta e integridad criptográfica SHA-256 de cualquier documento emitido en SinNotario.
        </p>
    </section>

    <!-- 3. MAIN VERIFICATION CONSOLE -->
    <main class="verif-container">
        <!-- Banner de Retorno Exitoso de Pago / Reanudación de Firma -->
        <?php if ($paymentStatus === 'success'): ?>
            <div style="background:rgba(16,185,129,0.16); border:1.5px solid rgba(52,211,153,0.60); border-radius:18px; padding:1.35rem 1.65rem; margin-bottom:1.65rem; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:1rem; box-shadow:0 16px 40px rgba(0,0,0,0.7), 0 0 28px rgba(16,185,129,0.2);">
                <div style="display:flex; align-items:center; gap:1rem;">
                    <div style="background:rgba(16,185,129,0.25); border:1px solid rgba(52,211,153,0.6); color:#34D399; width:48px; height:48px; border-radius:14px; display:flex; align-items:center; justify-content:center; font-size:1.35rem; flex-shrink:0;">
                        <i class="fas fa-check"></i>
                    </div>
                    <div>
                        <h3 style="font-family:var(--font-display); font-size:1.15rem; font-weight:800; color:#FFFFFF; margin:0;">
                            ¡Pago Acreditado Exitosamente!
                        </h3>
                        <p style="font-size:0.9rem; color:#D1FAE5; margin:4px 0 0;">
                            Tu trámite está asegurado bajo la Ley N° 19.799. Ya puedes continuar con la firma electrónica de los comparecientes.
                        </p>
                    </div>
                </div>
                <div>
                    <a href="#firmantes-seccion" onclick="document.getElementById('formVerifyCode').dispatchEvent(new Event('submit'));" class="sn-btn-white-pill" style="padding:0.7rem 1.4rem; font-size:0.92rem;">
                        ✍️ Proceder a Firmar
                    </a>
                </div>
            </div>
        <?php endif; ?>

        <div class="verif-methods-card">
            <!-- Tabs -->
            <div class="tab-nav">
                <button type="button" class="tab-btn active" onclick="switchVerifTab('tab-folio')">
                    <i class="fas fa-barcode"></i> Verificación por Folio / QR
                </button>
                <button type="button" class="tab-btn" onclick="switchVerifTab('tab-hash')">
                    <i class="fas fa-fingerprint"></i> Cotejo Forense de Archivo (Hash SHA-256)
                </button>
            </div>

            <!-- Tab 1: Código Folio -->
            <div id="tab-folio" class="tab-content active">
                <p style="color: #CBD5E1; font-size: 0.96rem; margin: 0 0 1.25rem; line-height: 1.55;">
                    Ingresa el código alfanumérico único impreso en el pie de cada página o escaneado desde el sello QR del documento:
                </p>
                <form id="formVerifyCode" onsubmit="event.preventDefault(); verifyByCode();">
                    <div class="search-box-row">
                        <input type="text" id="inputFolio" class="search-box-input" placeholder="Ej: SN-297C-BA91" value="<?= htmlspecialchars($code) ?>">
                        <button type="submit" id="btnSubmitFolio" class="btn-verif-submit">
                            <i class="fas fa-search"></i> Validar Documento
                        </button>
                    </div>
                </form>
            </div>

            <!-- Tab 2: Cotejo de Archivo PDF -->
            <div id="tab-hash" class="tab-content">
                <p style="color: #CBD5E1; font-size: 0.96rem; margin: 0 0 1.25rem; line-height: 1.55;">
                    Arrastra o selecciona el archivo PDF que recibiste. Calcularemos su huella criptográfica SHA-256 localmente en tu navegador para contrastarla con el original sellado en bóveda:
                </p>
                <div class="dropzone-area" id="pdfDropzone" onclick="document.getElementById('filePdfInput').click()">
                    <div style="width:64px; height:64px; border-radius:18px; background:rgba(56,189,248,0.18); border:1px solid rgba(125,211,252,0.45); display:flex; align-items:center; justify-content:center; margin:0 auto 1rem; color:#7DD3FC; font-size:1.85rem;">
                        <i class="fas fa-file-pdf"></i>
                    </div>
                    <h3 style="font-family: var(--font-display); font-size: 1.2rem; font-weight: 800; color: #FFFFFF; margin: 0 0 0.4rem;">
                        Haz clic o arrastra aquí tu archivo PDF
                    </h3>
                    <p style="font-size: 0.88rem; color: #CBD5E1; margin: 0;">
                        Verificación criptográfica local instantánea sin exponer contenido confidencial.
                    </p>
                    <input type="file" id="filePdfInput" accept="application/pdf" style="display: none;" onchange="handleFileUpload(this.files[0])">
                </div>
                <div id="fileHashStatus" style="margin-top: 1.15rem; display: none;"></div>
            </div>

            <!-- Contenedor Dinámico de Resultados -->
            <div id="verifResultContainer" style="display: none;"></div>
        </div>

        <!-- Garantías Legales y Pilares -->
        <div class="sn-pillars-grid">
            <div class="sn-pillar-card">
                <div style="display: flex; align-items: center; gap: 0.75rem; margin-bottom: 0.85rem;">
                    <div style="background: rgba(56,189,248,0.18); border: 1px solid rgba(125,211,252,0.4); color: #7DD3FC; width: 42px; height: 42px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 1.15rem;">
                        <i class="fas fa-balance-scale"></i>
                    </div>
                    <h4 style="font-family: var(--font-display); font-size: 1.05rem; font-weight: 800; color: #FFFFFF; margin: 0;">Ley N° 19.799</h4>
                </div>
                <p style="font-size: 0.88rem; color: #CBD5E1; line-height: 1.55; margin: 0;">
                    Equivalencia legal plena entre soporte electrónico y papel. Plena fe probatoria ante tribunales civiles, laborales e instituciones.
                </p>
            </div>

            <div class="sn-pillar-card">
                <div style="display: flex; align-items: center; gap: 0.75rem; margin-bottom: 0.85rem;">
                    <div style="background: rgba(16,185,129,0.18); border: 1px solid rgba(52,211,153,0.4); color: #34D399; width: 42px; height: 42px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 1.15rem;">
                        <i class="fas fa-shield-virus"></i>
                    </div>
                    <h4 style="font-family: var(--font-display); font-size: 1.05rem; font-weight: 800; color: #FFFFFF; margin: 0;">Anti-Adulteración</h4>
                </div>
                <p style="font-size: 0.88rem; color: #CBD5E1; line-height: 1.55; margin: 0;">
                    Cualquier modificación posterior a la firma altera el hash SHA-256 del archivo, detectándose de inmediato ante cualquier tercero.
                </p>
            </div>

            <div class="sn-pillar-card">
                <div style="display: flex; align-items: center; gap: 0.75rem; margin-bottom: 0.85rem;">
                    <div style="background: rgba(255,255,255,0.12); border: 1px solid rgba(255,255,255,0.32); color: #FFFFFF; width: 42px; height: 42px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 1.15rem;">
                        <i class="fas fa-cloud"></i>
                    </div>
                    <h4 style="font-family: var(--font-display); font-size: 1.05rem; font-weight: 800; color: #FFFFFF; margin: 0;">Cloudflare R2 Vault</h4>
                </div>
                <p style="font-size: 0.88rem; color: #CBD5E1; line-height: 1.55; margin: 0;">
                    Custodia distribuida y cifrada en reposo con AES-256. Disponibilidad 24/7 y respaldo permanente para bancos y juzgados.
                </p>
            </div>

            <div class="sn-pillar-card" style="display: flex; flex-direction: column; justify-content: space-between;">
                <div>
                    <div style="display: flex; align-items: center; gap: 0.75rem; margin-bottom: 0.85rem;">
                        <div style="background: rgba(16,185,129,0.18); border: 1px solid rgba(52,211,153,0.4); color: #6EE7B7; width: 42px; height: 42px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 1.15rem;">
                            <i class="fas fa-user-shield"></i>
                        </div>
                        <h4 style="font-family: var(--font-display); font-size: 1.05rem; font-weight: 800; color: #FFFFFF; margin: 0;">TrustZero Verified</h4>
                    </div>
                    <p style="font-size: 0.88rem; color: #CBD5E1; line-height: 1.55; margin: 0 0 1rem;">
                        Telemetría continua en tiempo real de ciberseguridad perimetral, SSL/TLS y endurecimiento criptográfico.
                    </p>
                </div>
                <div style="padding-top: 0.75rem; border-top: 1px dashed rgba(186,230,253,0.2);">
                    <a href="https://www.keystoneadvisors.cl/trust/?domain=sinnotario.cl" target="_blank" rel="noopener" title="Ver Telemetría en Vivo de Ciberseguridad TrustZero" style="display: inline-block;">
                        <img src="https://www.keystoneadvisors.cl/api/trust/badge.php?domain=sinnotario.cl" alt="TrustZero Verified" style="height: 28px; border-radius: 4px; vertical-align: middle;">
                    </a>
                </div>
            </div>
        </div>
    </main>

    <!-- Footer -->
    <footer class="sn-vault-footer">
        <div class="sn-vault-footer-inner">
            <div>
                <strong style="color: #FFFFFF;">SinNotario</strong> — Bóveda Legal Digital y Firma Electrónica bajo la Ley N° 19.799.
            </div>
            <div class="sn-vault-footer-links">
                <a href="/">Inicio</a>
                <a href="marco-legal.php">Marco Legal</a>
                <a href="terminos-condiciones.php">Términos &amp; Condiciones</a>
                <a href="politica-privacidad.php">Privacidad</a>
            </div>
        </div>
    </footer>

    <!-- Scripts de Validación -->
    <script>
        function escapeHtml(text) {
            if (!text) return '';
            return text.toString()
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }

        function switchVerifTab(tabId) {
            document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
            document.querySelectorAll('.tab-content').forEach(c => c.classList.remove('active'));
            
            if (tabId === 'tab-folio') {
                document.querySelectorAll('.tab-btn')[0].classList.add('active');
                document.getElementById('tab-folio').classList.add('active');
            } else {
                document.querySelectorAll('.tab-btn')[1].classList.add('active');
                document.getElementById('tab-hash').classList.add('active');
            }
        }

        async function verifyByCode(overrideCode = null) {
            const input = document.getElementById('inputFolio');
            const code = overrideCode || (input ? input.value.trim().toUpperCase() : '');
            const btn = document.getElementById('btnSubmitFolio');
            const container = document.getElementById('verifResultContainer');

            if (!code) {
                alert('Por favor ingresa un código de folio válido (Ej: SN-297C-BA91)');
                return;
            }

            if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Consultando Bóveda...';
            }

            container.style.display = 'block';
            container.innerHTML = `
                <div style="text-align: center; padding: 2.25rem; color: #CBD5E1;">
                    <i class="fas fa-spinner fa-spin fa-2x" style="color: #38BDF8; margin-bottom: 0.75rem;"></i>
                    <p style="margin: 0; font-weight: 600;">Verificando credenciales criptográficas y sellos de tiempo...</p>
                </div>
            `;

            try {
                const res = await fetch(`api/index.php?action=verify_document&code=${encodeURIComponent(code)}`);
                const json = await res.json();

                if (json.success && json.data && json.data.document) {
                    renderValidDocument(json.data.document, json.data.signers, json.data.is_valid);
                } else {
                    renderInvalidDocument(code, json.error || 'El código ingresado no existe o no corresponde a un documento emitido por SinNotario.cl.');
                }
            } catch (err) {
                container.innerHTML = `
                    <div style="margin-top: 1.5rem; background: rgba(244,63,94,0.16); border: 1px solid rgba(251,113,133,0.45); border-radius: 14px; padding: 1.5rem; color: #FECDD3; text-align: center;">
                        <i class="fas fa-exclamation-triangle fa-2x" style="color: #FDA4AF; margin-bottom: 0.5rem;"></i>
                        <h4 style="font-size: 1.1rem; font-weight: 800; color: #FFFFFF; margin: 0 0 0.4rem;">Error de Conexión</h4>
                        <p style="font-size: 0.9rem; margin: 0;">No fue posible conectar con el servicio de verificación. Inténtalo nuevamente.</p>
                    </div>
                `;
            } finally {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fas fa-search"></i> Validar Documento';
                }
            }
        }

        function renderValidDocument(doc, signers, isValid) {
            const container = document.getElementById('verifResultContainer');
            const isCompleted = (doc.estado === 'COMPLETADO');
            const badgeColor = isCompleted ? '#6EE7B7' : '#FDE68A';
            const badgeBg = isCompleted ? 'rgba(16,185,129,0.22)' : 'rgba(245,158,11,0.22)';
            const badgeBorder = isCompleted ? 'rgba(52,211,153,0.5)' : 'rgba(251,191,36,0.5)';
            const statusText = isCompleted ? 'DOCUMENTO VÁLIDO Y FIRMADO ELECTRÓNICAMENTE' : 'DOCUMENTO REGISTRADO EN TRÁMITE / BORRADOR ACTIVO';
            const statusDesc = isCompleted 
                ? 'El presente instrumento cuenta con plena validez jurídica conforme al Artículo 3° de la Ley N° 19.799 y se encuentra sellado criptográficamente en la Bóveda Cloudflare R2.'
                : 'El documento existe en la plataforma SinNotario.cl y se encuentra en etapa de emisión o firma de los comparecientes.';

            let signersHtml = '';
            if (signers && signers.length > 0) {
                signersHtml = `
                    <div id="firmantes-seccion" style="margin-top: 1.65rem;">
                        <h4 style="font-family: var(--font-display); font-size: 0.92rem; font-weight: 800; color: #BAE6FD; margin-bottom: 0.65rem; text-transform: uppercase; letter-spacing: 0.08em;">
                            <i class="fas fa-users" style="color:#38BDF8;"></i> Cadena de Custodia de Firmantes
                        </h4>
                        <div style="overflow-x:auto; border:1px solid rgba(186,230,253,0.2); border-radius:12px;">
                            <table class="signers-table" style="margin-top:0;">
                                <thead>
                                    <tr>
                                        <th>Compareciente</th>
                                        <th>RUT Oficial</th>
                                        <th>Rol</th>
                                        <th>Estado de Firma</th>
                                        <th>Fecha y Hora</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    ${signers.map(s => `
                                        <tr>
                                            <td><strong style="color:#FFFFFF;">${escapeHtml(s.nombre_completo)}</strong></td>
                                            <td style="font-family:ui-monospace,monospace; color:#BAE6FD;">${escapeHtml(s.rut)}</td>
                                            <td><span style="color:#CBD5E1; font-weight:600;">${escapeHtml(s.rol_firmante)}</span></td>
                                            <td>
                                                ${s.estado_firma === 'FIRMADO' 
                                                    ? `<span class="badge-pill badge-pill-success"><i class="fas fa-check-circle"></i> FIRMADO (${escapeHtml(s.metodo_firma)})</span>`
                                                    : `<span class="badge-pill badge-pill-pending"><i class="fas fa-clock"></i> ${escapeHtml(s.estado_firma)}</span>`}
                                            </td>
                                            <td style="color:#CBD5E1;">${s.fecha_firma ? escapeHtml(s.fecha_firma) : 'Pendiente'}</td>
                                        </tr>
                                    `).join('')}
                                </tbody>
                            </table>
                        </div>
                    </div>
                `;
            }

            container.innerHTML = `
                <div class="result-card result-valid">
                    <div class="status-header">
                        <div class="status-icon status-icon-valid">
                            <i class="fas fa-shield-alt"></i>
                        </div>
                        <div>
                            <span style="background:${badgeBg}; color:${badgeColor}; font-weight:800; font-size:0.75rem; padding:3px 11px; border-radius:9999px; text-transform:uppercase; letter-spacing:0.06em; border:1px solid ${badgeBorder};">
                                ${escapeHtml(doc.estado)}
                            </span>
                            <h3 style="font-family: var(--font-display); font-size: 1.3rem; font-weight: 800; color: #FFFFFF; margin: 0.45rem 0 0.25rem;">
                                ${statusText}
                            </h3>
                            <p style="font-size: 0.9rem; color: #D1FAE5; margin: 0; line-height: 1.55;">
                                ${statusDesc}
                            </p>
                        </div>
                    </div>

                    <div class="meta-grid">
                        <div class="meta-item">
                            <label>Nombre del Instrumento</label>
                            <value>${escapeHtml(doc.titulo || doc.template_nombre)}</value>
                        </div>
                        <div class="meta-item">
                            <label>Código de Folio Oficial</label>
                            <value style="color: #7DD3FC; font-family: ui-monospace, monospace;">${escapeHtml(doc.codigo_verificacion)}</value>
                        </div>
                        <div class="meta-item">
                            <label>Fecha de Emisión y Registro</label>
                            <value>${escapeHtml(doc.created_at)}</value>
                        </div>
                        <div class="meta-item">
                            <label>Bóveda de Custodia</label>
                            <value><i class="fas fa-server" style="color:#34D399;"></i> Cloudflare R2 Vault (Chile)</value>
                        </div>
                    </div>

                    ${doc.pdf_sha256 ? `
                        <div style="margin-top: 1rem;">
                            <label style="font-size:0.78rem; text-transform:uppercase; letter-spacing:0.08em; font-weight:700; color:#BAE6FD;">
                                <i class="fas fa-fingerprint" style="color:#34D399;"></i> Huella Digital Criptográfica Original (Hash SHA-256)
                            </label>
                            <div class="forensic-hash-box">
                                ${escapeHtml(doc.pdf_sha256)}
                            </div>
                        </div>
                    ` : ''}

                    ${signersHtml}

                    <div class="no-print" style="margin-top: 1.65rem; padding-top: 1.25rem; border-top: 1px dashed rgba(186,230,253,0.22); display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:1rem;">
                        <div style="font-size:0.82rem; color:#CBD5E1;">
                            <i class="fas fa-lock" style="color:#34D399;"></i> Sellado bajo estándar ISO/IEC 27001 con firma electrónica según Ley N° 19.799.
                        </div>
                        <button type="button" class="btn-verif-submit" style="padding:0.68rem 1.35rem; font-size:0.88rem;" onclick="window.print()">
                            <i class="fas fa-print"></i> Imprimir Certificado de Validación
                        </button>
                    </div>
                </div>
            `;
        }

        function renderInvalidDocument(code, reason) {
            const container = document.getElementById('verifResultContainer');
            container.innerHTML = `
                <div class="result-card result-invalid">
                    <div class="status-header">
                        <div class="status-icon status-icon-invalid">
                            <i class="fas fa-times"></i>
                        </div>
                        <div>
                            <span style="background:rgba(244,63,94,0.22); color:#FECDD3; font-weight:800; font-size:0.75rem; padding:3px 11px; border-radius:9999px; text-transform:uppercase; letter-spacing:0.06em; border:1px solid rgba(251,113,133,0.45);">
                                ADVERTENCIA DE SEGURIDAD
                            </span>
                            <h3 style="font-family: var(--font-display); font-size: 1.3rem; font-weight: 800; color: #FFFFFF; margin: 0.45rem 0 0.25rem;">
                                DOCUMENTO NO ENCONTRADO O CÓDIGO NO VÁLIDO
                            </h3>
                            <p style="font-size: 0.9rem; color: #FECDD3; margin: 0; line-height: 1.55;">
                                El folio consultado no coincide con ningún registro activo o firmado en la plataforma.
                            </p>
                        </div>
                    </div>
                    <div style="background:rgba(15,4,10,0.65); border:1px solid rgba(251,113,133,0.35); border-radius:12px; padding:1.25rem; font-size:0.9rem; color:#FFE4E6;">
                        <p style="margin: 0 0 0.5rem;"><strong>Código Consultado:</strong> <code style="font-weight:700; color:#FDA4AF; font-family:ui-monospace,monospace;">${escapeHtml(code)}</code></p>
                        <p style="margin: 0; line-height: 1.55; color:#FECDD3;">${escapeHtml(reason)}</p>
                    </div>
                </div>
            `;
        }

        // Manejo de drag and drop para el cotejo forense SHA-256
        const dropzone = document.getElementById('pdfDropzone');
        if (dropzone) {
            ['dragenter', 'dragover'].forEach(eventName => {
                dropzone.addEventListener(eventName, (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    dropzone.classList.add('dragover');
                }, false);
            });

            ['dragleave', 'drop'].forEach(eventName => {
                dropzone.addEventListener(eventName, (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    dropzone.classList.remove('dragover');
                }, false);
            });

            dropzone.addEventListener('drop', (e) => {
                const dt = e.dataTransfer;
                const files = dt.files;
                if (files.length > 0) {
                    handleFileUpload(files[0]);
                }
            }, false);
        }

        async function handleFileUpload(file) {
            if (!file || file.type !== 'application/pdf') {
                alert('Por favor selecciona un archivo PDF válido.');
                return;
            }

            const status = document.getElementById('fileHashStatus');
            status.style.display = 'block';
            status.innerHTML = `
                <div style="background: rgba(56,189,248,0.14); border: 1px solid rgba(125,211,252,0.4); border-radius: 12px; padding: 1rem 1.15rem; color: #E0F2FE; font-size: 0.9rem;">
                    <i class="fas fa-spinner fa-spin" style="color:#38BDF8;"></i> Leyendo archivo <strong>${escapeHtml(file.name)}</strong> (${(file.size / 1024).toFixed(1)} KB) y computando huella SHA-256...
                </div>
            `;

            try {
                const arrayBuffer = await file.arrayBuffer();
                const hashBuffer = await crypto.subtle.digest('SHA-256', arrayBuffer);
                const hashArray = Array.from(new Uint8Array(hashBuffer));
                const computedHash = hashArray.map(b => b.toString(16).padStart(2, '0')).join('');

                status.innerHTML = `
                    <div style="background: rgba(16,185,129,0.14); border: 1px solid rgba(52,211,153,0.45); border-radius: 12px; padding: 1.1rem 1.2rem; color: #D1FAE5; font-size: 0.9rem;">
                        <p style="margin:0 0 0.5rem; color:#FFFFFF;"><strong><i class="fas fa-check-circle" style="color:#34D399;"></i> Archivo Procesado Localmente:</strong> ${escapeHtml(file.name)}</p>
                        <p style="margin:0; font-size:0.8rem; color:#A7F3D0;">Hash SHA-256 Computado:</p>
                        <div class="forensic-hash-box" style="margin-top:0.4rem;">${computedHash}</div>
                    </div>
                `;

                // Consultar a la API por el hash computado
                queryByHash(computedHash);

            } catch (err) {
                status.innerHTML = `<div style="color: #FDA4AF; padding: 0.5rem 0;">Error al calcular el hash del archivo: ${escapeHtml(err.message)}</div>`;
            }
        }

        async function queryByHash(hash) {
            const container = document.getElementById('verifResultContainer');
            container.style.display = 'block';
            container.innerHTML = `
                <div style="text-align: center; padding: 2.25rem; color: #CBD5E1;">
                    <i class="fas fa-spinner fa-spin fa-2x" style="color: #38BDF8; margin-bottom: 0.75rem;"></i>
                    <p style="margin: 0; font-weight: 600;">Contrastando huella criptográfica contra los documentos sellados en la bóveda...</p>
                </div>
            `;

            try {
                const res = await fetch(`api/index.php?action=verify_by_hash&hash=${encodeURIComponent(hash)}`);
                const json = await res.json();

                if (json.success && json.data && json.data.document) {
                    renderValidDocument(json.data.document, json.data.signers, json.data.is_valid);
                } else {
                    renderInvalidDocument(hash.substring(0, 16) + '...', 'El archivo PDF subido no coincide con ningún documento sellado en la bóveda de SinNotario.cl. Si el archivo fue editado o alterado posteriormente a la firma, el hash resultante deja de coincidir.');
                }
            } catch (err) {
                container.innerHTML = '<div style="color:#FDA4AF; text-align:center; padding:1.5rem;">Error al cotejar hash con el servidor.</div>';
            }
        }

        // Si viene un código por URL (?code= o ?doc=), ejecutar automáticamente
        document.addEventListener('DOMContentLoaded', () => {
            const urlCode = "<?= addslashes($code) ?>";
            if (urlCode.trim().length > 0) {
                verifyByCode(urlCode.trim());
            }
        });
    </script>
    <script src="assets/js/mobile-nav.js?v=20270101_1" defer></script>
</body>
</html>
