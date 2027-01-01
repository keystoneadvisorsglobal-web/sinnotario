<?php
/**
 * SinNotario.cl - Suite B2B Empresas & Carga Masiva Excel
 * Keystone Advisors
 */
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/database/Database.php';
require_once __DIR__ . '/src/Services/AuthService.php';
require_once __DIR__ . '/src/Services/B2BService.php';

$currentUser = AuthService::getCurrentUser();
$isGuest = empty($currentUser);

$serverCompany = null;
if (!$isGuest) {
    $pdoLocal = Database::getInstance();
    $stmtDirectComp = $pdoLocal->prepare("SELECT * FROM companies WHERE user_id = ?");
    $stmtDirectComp->execute([$currentUser['id']]);
    $serverCompany = $stmtDirectComp->fetch(PDO::FETCH_ASSOC);
    if (!$serverCompany && !empty($currentUser['empresa_rut'])) {
        $stmtRutComp = $pdoLocal->prepare("SELECT * FROM companies WHERE rut = ?");
        $stmtRutComp->execute([$currentUser['empresa_rut']]);
        $serverCompany = $stmtRutComp->fetch(PDO::FETCH_ASSOC);
    }
}

$pdo = Database::getInstance();
$stmtSets = $pdo->query("SELECT * FROM system_settings");
$settingsRows = $stmtSets ? $stmtSets->fetchAll(PDO::FETCH_ASSOC) : [];
$b2bSettings = [];
foreach ($settingsRows as $sr) {
    $b2bSettings[$sr['key']] = $sr['value'];
}
$mpB2bActive = ($b2bSettings['mp_enabled'] ?? '1') === '1';
$khipuB2bActive = ($b2bSettings['khipu_enabled'] ?? '1') === '1';
$defaultB2bGateway = $mpB2bActive ? 'MERCADO_PAGO' : ($khipuB2bActive ? 'KHIPU' : 'NONE');

// Sincronización y Backup de Notificaciones ante eventual retraso del Webhook
$externalRef = isset($_GET['external_ref']) ? trim($_GET['external_ref']) : '';
$paymentStatus = isset($_GET['payment_status']) ? trim($_GET['payment_status']) : '';
$orderIdParam = isset($_GET['order_id']) ? trim($_GET['order_id']) : '';

if ($externalRef || $orderIdParam) {
    try {
        require_once __DIR__ . '/src/Services/MercadoPagoService.php';
        $mpSync = new MercadoPagoService();
        if ($orderIdParam) {
            $orderData = $mpSync->getOrder($orderIdParam);
            if (!empty($orderData['success']) && ($orderData['data']['status'] ?? '') === 'processed') {
                $extRefOrder = $orderData['data']['external_reference'] ?? $externalRef;
                if ($extRefOrder) {
                    MercadoPagoService::processApprovedPayment($extRefOrder, $orderIdParam, $orderData['data']);
                    $paymentStatus = 'success';
                }
            }
        } elseif ($externalRef && $paymentStatus === 'success') {
            MercadoPagoService::processApprovedPayment($externalRef, $orderIdParam ?: null);
        }
    } catch (\Throwable $e) {
        error_log("Error en sincronización backup de empresas.php: " . $e->getMessage());
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Suite B2B Empresas & Emisión Masiva | SinNotario.cl</title>
    <meta name="robots" content="noindex, nofollow, noarchive, nosnippet">
    <link rel="icon" type="image/svg+xml" href="icon.svg">
    <link rel="alternate icon" type="image/png" sizes="32x32" href="assets/logos/sinnotario-logo.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/css/style.css?v=20261110_3">
    <!-- Librerías Locales Autónomas (Sin Dependencias Externas de CDN) -->
    <script src="assets/vendor/papaparse.min.js?v=5.4.1"></script>
    <link rel="stylesheet" href="assets/vendor/quill/quill.snow.min.css?v=1.3.7">
    <script src="assets/vendor/quill/quill.min.js?v=1.3.7"></script>
    <style>
        :root {
            --vault-bg: #030816;
            --vault-border: rgba(186, 230, 253, 0.24);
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
                radial-gradient(ellipse 55% 55% at 100% 60%, rgba(14, 165, 233, 0.10) 0%, transparent 60%),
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
            text-shadow: none !important;
            background-image: linear-gradient(115deg, #ffffff 0%, #e0f2fe 28%, #7dd3fc 58%, #ffffff 100%);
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
            gap: 0.6rem;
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
            padding: 0.58rem 1.1rem;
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

        @media (max-width: 640px) {
            .sn-hide-sm {
                display: none !important;
            }
        }

        /* =====================================================================
           2. B2B SUITE ARCHITECTURAL LAYOUT & MODULES
           ===================================================================== */
        .b2b-layout {
            position: relative;
            z-index: 10;
            max-width: 1360px;
            margin: 2rem auto 4.5rem;
            padding: 0 1.5rem;
        }

        .sn-pill-emerald {
            display: inline-flex;
            align-items: center;
            gap: 0.42rem;
            border-radius: 9999px;
            border: 1px solid rgba(52, 211, 153, 0.55);
            background: rgba(16, 185, 129, 0.16);
            padding: 0.32rem 0.9rem;
            font-size: 11.5px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.13em;
            color: #A7F3D0;
        }

        .sn-pill-sky {
            display: inline-flex;
            align-items: center;
            gap: 0.42rem;
            border-radius: 9999px;
            border: 1px solid rgba(125, 211, 252, 0.48);
            background: rgba(56, 189, 248, 0.16);
            padding: 0.32rem 0.9rem;
            font-size: 11.5px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.12em;
            color: #BAE6FD;
        }

        .sn-vault-card {
            background: linear-gradient(165deg, rgba(14, 28, 58, 0.93) 0%, rgba(6, 13, 30, 0.97) 100%) !important;
            border: 1px solid var(--vault-border) !important;
            border-radius: 20px !important;
            box-shadow: 0 22px 55px rgba(0, 0, 0, 0.78), inset 0 1px 0 rgba(255, 255, 255, 0.20) !important;
            backdrop-filter: blur(24px);
            -webkit-backdrop-filter: blur(24px);
            color: #FFFFFF;
        }

        .sn-studio-banner-card {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 1.5rem;
            padding: 1.85rem 2.25rem;
            border-radius: 22px;
            background: linear-gradient(165deg, rgba(14, 28, 58, 0.94) 0%, rgba(6, 13, 30, 0.98) 100%);
            border: 1px solid var(--vault-border);
            box-shadow: 0 22px 55px rgba(0, 0, 0, 0.8), inset 0 1px 0 rgba(255, 255, 255, 0.22);
            position: relative;
            overflow: hidden;
            margin-bottom: 1.5rem;
        }

        .sn-studio-banner-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 2rem;
            right: 2rem;
            height: 3px;
            border-radius: 0 0 999px 999px;
            background: linear-gradient(90deg, transparent, #38BDF8 25%, #FFFFFF 50%, #34D399 75%, transparent);
        }

        .company-badge-bar {
            background: linear-gradient(165deg, rgba(13, 26, 55, 0.95) 0%, rgba(5, 11, 26, 0.98) 100%) !important;
            border: 1px solid rgba(186, 230, 253, 0.26) !important;
            border-radius: 18px !important;
            padding: 1.35rem 1.75rem !important;
            margin-bottom: 2rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 1.25rem;
            box-shadow: 0 18px 45px rgba(0, 0, 0, 0.72), inset 0 1px 0 rgba(255, 255, 255, 0.18) !important;
        }

        /* Pack Cards */
        .sn-pack-card {
            background: linear-gradient(165deg, rgba(12, 24, 52, 0.94) 0%, rgba(6, 13, 29, 0.98) 100%) !important;
            border: 1px solid rgba(186, 230, 253, 0.22) !important;
            border-radius: 16px !important;
            padding: 1.35rem !important;
            box-shadow: 0 14px 36px rgba(0, 0, 0, 0.65), inset 0 1px 0 rgba(255, 255, 255, 0.14) !important;
            transition: transform 0.22s ease, border-color 0.22s ease;
        }

        .sn-pack-card:hover {
            transform: translateY(-3px);
            border-color: rgba(125, 211, 252, 0.55) !important;
        }

        .sn-pack-card.featured-fes {
            border: 2px solid #34D399 !important;
            box-shadow: 0 18px 42px rgba(16, 185, 129, 0.22), inset 0 1px 0 rgba(255, 255, 255, 0.2) !important;
        }

        .sn-pack-card.featured-fea {
            border: 2px solid #38BDF8 !important;
            box-shadow: 0 18px 42px rgba(56, 189, 248, 0.24), inset 0 1px 0 rgba(255, 255, 255, 0.2) !important;
        }

        /* Tabs Bar & Buttons */
        .sn-b2b-tabs-bar {
            display: flex;
            flex-wrap: wrap;
            gap: 0.45rem;
            margin-bottom: 1.75rem;
            padding: 0.45rem;
            border-radius: 16px;
            background: rgba(8, 17, 38, 0.92);
            border: 1px solid rgba(255, 255, 255, 0.18);
            box-shadow: 0 14px 36px rgba(0, 0, 0, 0.65), inset 0 1px 0 rgba(255, 255, 255, 0.15);
        }

        .tab-btn-b2b {
            background: transparent;
            border: 1px solid transparent;
            font-family: var(--font-display);
            font-size: 0.95rem;
            font-weight: 700;
            color: #CBD5E1;
            padding: 0.65rem 1.2rem;
            border-radius: 12px;
            cursor: pointer;
            transition: all 0.2s ease;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }

        .tab-btn-b2b:hover {
            color: #FFFFFF;
            background: rgba(255, 255, 255, 0.08);
        }

        .tab-btn-b2b.active {
            color: #030816 !important;
            background: #FFFFFF !important;
            border-color: #FFFFFF !important;
            font-weight: 800;
            box-shadow: 0 4px 18px rgba(255, 255, 255, 0.28);
        }

        .tab-btn-b2b.active i {
            color: #0284C7 !important;
        }

        .b2b-tab-pane {
            display: none;
        }

        .b2b-tab-pane.active {
            display: block;
        }

        /* Dropzones */
        .upload-dropzone {
            border: 2px dashed rgba(52, 211, 153, 0.50) !important;
            border-radius: 20px !important;
            padding: 3rem 2rem !important;
            text-align: center;
            background: radial-gradient(circle at 50% 0%, rgba(16, 185, 129, 0.12), rgba(5, 12, 28, 0.92) 70%) !important;
            cursor: pointer;
            transition: all 0.25s ease;
            box-shadow: 0 18px 45px rgba(0, 0, 0, 0.65), inset 0 1px 0 rgba(255, 255, 255, 0.12);
        }

        .upload-dropzone:hover {
            border-color: #34D399 !important;
            background: radial-gradient(circle at 50% 0%, rgba(16, 185, 129, 0.20), rgba(8, 18, 40, 0.96) 75%) !important;
            transform: translateY(-2px);
        }

        .upload-dropzone code,
        .b2b-layout code {
            background: rgba(56, 189, 248, 0.15);
            color: #BAE6FD;
            border: 1px solid rgba(125, 211, 252, 0.3);
            padding: 2px 7px;
            border-radius: 6px;
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-size: 0.82rem;
        }

        /* Tables & History Cards */
        .parsed-table-wrap {
            display: none;
            margin-top: 2rem;
            background: linear-gradient(165deg, rgba(13, 26, 54, 0.95) 0%, rgba(6, 13, 30, 0.98) 100%) !important;
            border-radius: 18px !important;
            border: 1px solid var(--vault-border) !important;
            padding: 1.65rem !important;
            box-shadow: 0 22px 50px rgba(0, 0, 0, 0.78) !important;
            animation: fadeIn 0.3s ease;
        }

        .history-card {
            background: linear-gradient(165deg, rgba(13, 26, 54, 0.95) 0%, rgba(6, 13, 30, 0.98) 100%) !important;
            border: 1px solid var(--vault-border) !important;
            border-radius: 18px !important;
            padding: 1.65rem !important;
            margin-top: 2.25rem;
            box-shadow: 0 22px 50px rgba(0, 0, 0, 0.78) !important;
        }

        .b2b-layout table th {
            background: #061024 !important;
            color: #BAE6FD !important;
            font-family: var(--font-display);
            font-weight: 700;
            font-size: 0.8rem;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            border-bottom: 1px solid rgba(186, 230, 253, 0.22) !important;
        }

        .b2b-layout table td {
            color: #F1F5F9;
            border-bottom: 1px solid rgba(148, 163, 184, 0.15);
        }

        .metric-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 5px 13px;
            border-radius: 9999px;
            font-size: 0.84rem;
            font-weight: 800;
        }

        .metric-valid {
            background: rgba(16, 185, 129, 0.18) !important;
            color: #6EE7B7 !important;
            border: 1px solid rgba(52, 211, 153, 0.45);
        }

        .metric-invalid {
            background: rgba(244, 63, 94, 0.18) !important;
            color: #FDA4AF !important;
            border: 1px solid rgba(251, 113, 133, 0.45);
        }

        /* Form Inputs & Buttons inside Dark Vault */
        .b2b-layout .form-control,
        .sn-modal-vault .form-control,
        #workerSearchInput {
            background-color: #040B1A !important;
            color: #FFFFFF !important;
            border: 1px solid rgba(148, 163, 184, 0.36) !important;
            border-radius: 11px !important;
            font-family: var(--font-sans);
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }

        .b2b-layout .form-control:focus,
        .sn-modal-vault .form-control:focus,
        #workerSearchInput:focus {
            outline: none !important;
            border-color: #38BDF8 !important;
            box-shadow: 0 0 0 3px rgba(56, 189, 248, 0.22) !important;
        }

        .b2b-layout select.form-control option,
        .b2b-layout select.form-control optgroup,
        .sn-modal-vault select.form-control option {
            background-color: #071126;
            color: #FFFFFF;
        }

        /* Unified High-Contrast CTA Buttons */
        .btn-cta {
            border-radius: 9999px !important;
            font-family: var(--font-display) !important;
            font-weight: 700 !important;
            letter-spacing: -0.01em;
            transition: all 0.2s ease !important;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.45rem;
            cursor: pointer;
        }

        .btn-cta.btn-gold {
            background: #FFFFFF !important;
            color: #030816 !important;
            border: 1px solid #FFFFFF !important;
            font-weight: 800 !important;
            box-shadow: 0 0 24px rgba(255, 255, 255, 0.28) !important;
        }

        .btn-cta.btn-gold:hover:not(:disabled) {
            background: #E0F2FE !important;
            transform: translateY(-1px);
            box-shadow: 0 0 30px rgba(125, 211, 252, 0.45) !important;
        }

        .btn-cta.btn-gold i {
            color: #0284C7 !important;
        }

        .sn-btn-ghost {
            background: rgba(255, 255, 255, 0.08) !important;
            color: #FFFFFF !important;
            border: 1px solid rgba(186, 230, 253, 0.32) !important;
        }

        .sn-btn-ghost:hover:not(:disabled) {
            background: rgba(255, 255, 255, 0.16) !important;
            border-color: #FFFFFF !important;
        }

        /* Modals */
        .sn-modal-backdrop {
            background: rgba(2, 6, 18, 0.82) !important;
            backdrop-filter: blur(10px) !important;
            -webkit-backdrop-filter: blur(10px) !important;
        }

        .sn-modal-vault {
            background: linear-gradient(165deg, #0E1D3D 0%, #050C1D 100%) !important;
            border: 1px solid rgba(186, 230, 253, 0.30) !important;
            border-radius: 22px !important;
            color: #FFFFFF !important;
            box-shadow: 0 30px 70px rgba(0, 0, 0, 0.92), inset 0 1px 0 rgba(255, 255, 255, 0.22) !important;
        }

        /* Estilos Personalizados para Editor Quill Legal B2B (Papel Contractual Blanco Nítido) */
        .ql-toolbar.ql-snow {
            border-top-left-radius: 12px;
            border-top-right-radius: 12px;
            border-color: #CBD5E1 !important;
            background: #F1F5F9 !important;
        }

        .ql-container.ql-snow {
            border-bottom-left-radius: 12px;
            border-bottom-right-radius: 12px;
            border-color: #CBD5E1 !important;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif;
            font-size: 0.96rem;
            line-height: 1.65;
            background: #FFFFFF !important;
            color: #0F172A !important;
        }

        .ql-editor {
            min-height: 280px;
            max-height: 48vh;
            overflow-y: auto;
            color: #0F172A !important;
        }

        .ql-editor.ql-blank::before {
            color: #64748B !important;
        }

        .var-chip {
            background: rgba(56, 189, 248, 0.16);
            color: #BAE6FD;
            border: 1px solid rgba(125, 211, 252, 0.40);
            padding: 4px 10px;
            border-radius: 8px;
            font-size: 0.76rem;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.15s ease;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }

        .var-chip:hover {
            background: rgba(56, 189, 248, 0.28);
            border-color: #7DD3FC;
            color: #FFFFFF;
            transform: translateY(-1px);
        }

        /* Footer */
        .sn-vault-footer {
            position: relative;
            z-index: 10;
            border-top: 1px solid rgba(255, 255, 255, 0.12);
            background: rgba(2, 6, 17, 0.92);
            padding: 1.75rem 1.5rem;
            margin-top: 3rem;
        }

        .sn-vault-footer-inner {
            max-width: 1360px;
            margin: 0 auto;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 1rem;
            font-size: 0.86rem;
            color: #94A3B8;
        }

        @media (max-width: 820px) {
            .broadcast-dual-grid,
            #waQrBoxGrid {
                grid-template-columns: 1fr !important;
            }
        }
    </style>
    <link rel="stylesheet" href="assets/css/mobile-vault.css?v=20270101_1">
</head>
<body>

    <div class="sn-vault-backdrop" aria-hidden="true"></div>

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
                <a href="/#verificar" class="sn-nav-item">Verificar Firma</a>
                <a href="/empresas.php" class="sn-nav-item active">
                    <i class="fas fa-building" style="color:#0284C7;"></i> Empresas
                </a>
            </nav>

            <!-- Right Executive Actions (Clean 2-Pill Budget so Zero Viewport Overflow) -->
            <div class="sn-header-actions">
                <?php if ($isGuest): ?>
                    <a href="docs/manual-operativo-empresas.php" target="_blank" class="sn-btn-glass sn-hide-sm" title="Manual Operativo B2B en PDF">
                        <i class="fas fa-file-pdf" style="color:#7DD3FC;"></i> Instructivo PDF
                    </a>
                    <a href="login.php?redirect=empresas.php" class="sn-btn-white-pill">
                        <i class="fas fa-sign-in-alt" style="color:#0284C7;"></i> Acceso Empresas
                    </a>
                <?php else: ?>
                    <a href="api/index.php?action=auth_logout" class="sn-btn-glass" style="border-color:rgba(251,113,133,0.45); color:#FECDD3 !important;" title="Cerrar Sesión Corporativa">
                        <i class="fas fa-sign-out-alt" style="color:#FB7185;"></i> Salir
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </header>

    <main class="b2b-layout">
        
        <?php if ($isGuest): ?>
            <!-- Hero Comercial B2B: Bóveda Corporativa de Alto Contraste -->
            <div class="sn-vault-card" style="padding: 3.75rem 2.75rem; margin-bottom: 3.25rem; text-align: center; position: relative; overflow: hidden;">
                <div style="position:absolute; top:0; left:15%; right:15%; height:3px; background:linear-gradient(90deg, transparent, #38BDF8 25%, #FFFFFF 50%, #34D399 75%, transparent);"></div>

                <div style="display:flex; justify-content:center; flex-wrap:wrap; gap:0.65rem; margin-bottom:1.35rem;">
                    <span class="sn-pill-emerald">
                        <i class="fas fa-check-circle"></i> Válido DT Ley N° 21.327 & Ley N° 19.799
                    </span>
                    <span class="sn-pill-sky">
                        <i class="fas fa-briefcase"></i> RRHH · Corredoras · Estudios Jurídicos
                    </span>
                </div>
                
                <h1 style="font-family: var(--font-display); font-size: clamp(2.15rem, 3.8vw, 3.35rem); font-weight: 800; line-height: 1.12; margin: 0 auto 1.2rem; color: #FFFFFF; letter-spacing: -0.028em; max-width: 920px;">
                    Firma Masiva de Contratos Corporativos en <span class="sn-luminous-ice">1 Clic</span>
                </h1>
                
                <p style="color: #E2E8F0; font-size: 1.12rem; line-height: 1.6; max-width: 780px; margin: 0 auto 2.25rem;">
                    Despacha cientos de contratos laborales, anexos y arriendos con plena validez jurídica. Tus colaboradores firman desde su celular o WhatsApp sin descargar apps, con custodia inmutable en Bóveda Digital.
                </p>
                
                <!-- CTAs Principales de Conversión -->
                <div style="display: flex; justify-content: center; align-items: center; gap: 1rem; flex-wrap: wrap;">
                    <a href="login.php?tab=registro&account_type=empresa&redirect=empresas.php" class="sn-btn-white-pill" style="padding: 0.9rem 1.9rem; font-size: 1.02rem;">
                        <i class="fas fa-rocket" style="color:#0284C7;"></i> Crear Cuenta Empresa Gratis
                    </a>
                    <a href="login.php?redirect=empresas.php" class="sn-btn-glass" style="padding: 0.9rem 1.65rem; font-size: 0.98rem;">
                        <i class="fas fa-sign-in-alt" style="color:#7DD3FC;"></i> Iniciar Sesión B2B
                    </a>
                    <a href="https://wa.me/56984180479?text=Hola,%20solicito%20una%20demostraci%C3%B3n%20comercial%20de%20SinNotario%20Empresas" target="_blank" class="btn-cta" style="background: #059669; color: #FFFFFF !important; border: 1px solid rgba(52,211,153,0.6); padding: 0.9rem 1.65rem; font-size: 0.98rem; text-decoration:none; box-shadow: 0 8px 25px rgba(16,185,129,0.32);">
                        <i class="fab fa-whatsapp"></i> Hablar con un Ejecutivo
                    </a>
                </div>
                
                <!-- Métricas de Impacto Comercial -->
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 1.5rem; max-width: 880px; margin: 3rem auto 0; padding-top: 2rem; border-top: 1px solid rgba(186,230,253,0.18);">
                    <div>
                        <div style="font-family: var(--font-display); font-size: 2.35rem; font-weight: 800; color: #FFFFFF;">98%</div>
                        <div style="font-size: 0.88rem; color: #BAE6FD; font-weight: 600;">Tasa de firma en 24h</div>
                    </div>
                    <div>
                        <div style="font-family: var(--font-display); font-size: 2.35rem; font-weight: 800; color: #34D399;">-85%</div>
                        <div style="font-size: 0.88rem; color: #CBD5E1; font-weight: 600;">Ahorro en trámites y notarías</div>
                    </div>
                    <div>
                        <div style="font-family: var(--font-display); font-size: 2.35rem; font-weight: 800; color: #7DD3FC;">1 Clic</div>
                        <div style="font-size: 0.88rem; color: #CBD5E1; font-weight: 600;">Emisión para todo el personal</div>
                    </div>
                    <div>
                        <div style="font-family: var(--font-display); font-size: 2.35rem; font-weight: 800; color: #FFFFFF;">100%</div>
                        <div style="font-size: 0.88rem; color: #A7F3D0; font-weight: 600;">Válido DT y Ley 19.799</div>
                    </div>
                </div>
            </div>

            <!-- Sección: Cómo Funciona en 3 Simples Pasos -->
            <div style="margin-bottom: 3.75rem;">
                <div style="text-align: center; max-width: 680px; margin: 0 auto 2.25rem;">
                    <span class="sn-pill-sky">Flujo Automatizado</span>
                    <h2 style="font-family: var(--font-display); font-size: 2.15rem; font-weight: 800; color: #FFFFFF; margin: 0.65rem 0 0.45rem; letter-spacing: -0.02em;">¿Cómo funciona para tu empresa?</h2>
                    <p style="color: #CBD5E1; font-size: 1.02rem; margin: 0;">Cero papel, cero filas y trazabilidad legal inmediata en tres etapas.</p>
                </div>
                
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(290px, 1fr)); gap: 1.5rem;">
                    <!-- Paso 1 -->
                    <div class="sn-vault-card" style="padding: 2rem; display: flex; flex-direction: column;">
                        <div style="width: 50px; height: 50px; border-radius: 14px; background: rgba(16,185,129,0.18); border: 1px solid rgba(52,211,153,0.45); color: #6EE7B7; display: flex; align-items: center; justify-content: center; font-family: var(--font-display); font-size: 1.4rem; font-weight: 800; margin-bottom: 1.25rem;">
                            1
                        </div>
                        <h3 style="font-family: var(--font-display); font-size: 1.3rem; font-weight: 800; color: #FFFFFF; margin: 0 0 0.6rem;">Carga tu Nómina</h3>
                        <p style="font-size: 0.95rem; color: #CBD5E1; line-height: 1.6; margin: 0 0 1.15rem; flex-grow: 1;">
                            Importa tu planilla Excel o CSV con los datos de tus colaboradores. El motor valida cada RUT con Módulo 11 y arma los contratos al instante.
                        </p>
                        <div style="background: rgba(4,10,24,0.75); border: 1px solid rgba(255,255,255,0.1); border-radius: 10px; padding: 0.65rem 0.9rem; font-size: 0.82rem; color: #A7F3D0; font-weight: 600;">
                            <i class="fas fa-check-circle"></i> Plantillas oficiales o propias de tu empresa
                        </div>
                    </div>
                    
                    <!-- Paso 2 -->
                    <div class="sn-vault-card" style="padding: 2rem; display: flex; flex-direction: column;">
                        <div style="width: 50px; height: 50px; border-radius: 14px; background: rgba(56,189,248,0.18); border: 1px solid rgba(125,211,252,0.45); color: #7DD3FC; display: flex; align-items: center; justify-content: center; font-family: var(--font-display); font-size: 1.4rem; font-weight: 800; margin-bottom: 1.25rem;">
                            2
                        </div>
                        <h3 style="font-family: var(--font-display); font-size: 1.3rem; font-weight: 800; color: #FFFFFF; margin: 0 0 0.6rem;">Despacho Multicanal</h3>
                        <p style="font-size: 0.95rem; color: #CBD5E1; line-height: 1.6; margin: 0 0 1.15rem; flex-grow: 1;">
                            Cada firmante recibe notificación directa por <strong>WhatsApp Corporativo y Correo</strong> con enlace cifrado para firmar desde su teléfono.
                        </p>
                        <div style="background: rgba(4,10,24,0.75); border: 1px solid rgba(255,255,255,0.1); border-radius: 10px; padding: 0.65rem 0.9rem; font-size: 0.82rem; color: #BAE6FD; font-weight: 600;">
                            <i class="fas fa-mobile-alt"></i> Firma en 1 toque sin instalar aplicaciones
                        </div>
                    </div>
                    
                    <!-- Paso 3 -->
                    <div class="sn-vault-card" style="padding: 2rem; display: flex; flex-direction: column;">
                        <div style="width: 50px; height: 50px; border-radius: 14px; background: rgba(255,255,255,0.12); border: 1px solid rgba(255,255,255,0.35); color: #FFFFFF; display: flex; align-items: center; justify-content: center; font-family: var(--font-display); font-size: 1.4rem; font-weight: 800; margin-bottom: 1.25rem;">
                            3
                        </div>
                        <h3 style="font-family: var(--font-display); font-size: 1.3rem; font-weight: 800; color: #FFFFFF; margin: 0 0 0.6rem;">Custodia y Carpeta DT</h3>
                        <p style="font-size: 0.95rem; color: #CBD5E1; line-height: 1.6; margin: 0 0 1.15rem; flex-grow: 1;">
                            El Representante Legal firma todo el lote en paralelo. Cada documento queda sellado con <strong>QR y Hash SHA-256</strong> listo para Mi DT.
                        </p>
                        <div style="background: rgba(4,10,24,0.75); border: 1px solid rgba(255,255,255,0.1); border-radius: 10px; padding: 0.65rem 0.9rem; font-size: 0.82rem; color: #E2E8F0; font-weight: 600;">
                            <i class="fas fa-shield-alt" style="color:#38BDF8;"></i> Bóveda inalterable Cloudflare R2
                        </div>
                    </div>
                </div>
            </div>

            <!-- Precios y Bolsas de Firmas Públicas para Prospección -->
            <?php 
            $activePacks = B2BService::getPrepaidPacks(); 
            $fes10 = $activePacks['PACK_FES_10'];
            $fes50 = $activePacks['PACK_FES_50'];
            $fes200 = $activePacks['PACK_FES_200'];
            $fes500 = $activePacks['PACK_FES_500'];

            $fea10 = $activePacks['PACK_FEA_10'];
            $fea50 = $activePacks['PACK_FEA_50'];
            $fea200 = $activePacks['PACK_FEA_200'];
            $fea500 = $activePacks['PACK_FEA_500'];
            ?>
            <div style="margin-bottom: 3.75rem;">
                <div style="text-align:center; margin-bottom:1.65rem;">
                    <span class="sn-pill-emerald"><i class="fas fa-tags"></i> Sin Mensualidades · Las Bolsas No Vencen</span>
                    <h2 style="font-family:var(--font-display); font-size:2.1rem; font-weight:800; color:#FFFFFF; margin:0.65rem 0 0.4rem; letter-spacing:-0.02em;">
                        Planes y Tarifas Corporativas por Volumen
                    </h2>
                    <p style="font-size:1rem; color:#CBD5E1; margin:0;">
                        Paga solo por lo que firmas: Firma Electrónica Simple (FES) o Firma Avanzada con ClaveÚnica (FEA).
                    </p>
                </div>

                <!-- Selector de Modalidad FES vs FEA -->
                <div style="display:flex; justify-content:center; gap:0.5rem; margin-bottom:1.75rem;">
                    <button type="button" class="btn-cta" id="btnToggleLineFesGuest" style="background:#059669; color:#FFFFFF !important; border:1px solid rgba(52,211,153,0.6); padding:10px 22px; font-size:0.95rem;" onclick="switchGuestPackLine('FES')">
                        <i class="fas fa-file-signature"></i> Firma Simple (FES)
                    </button>
                    <button type="button" class="btn-cta" id="btnToggleLineFeaGuest" style="background:rgba(255,255,255,0.06); color:#CBD5E1 !important; border:1px solid rgba(255,255,255,0.18); padding:10px 22px; font-size:0.95rem;" onclick="switchGuestPackLine('FEA')">
                        <i class="fas fa-shield-alt"></i> Avanzada ClaveÚnica (FEA)
                    </button>
                </div>

                <!-- Grilla de Packs FES Públicos -->
                <div id="packLineFES" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(250px, 1fr)); gap:1.15rem;">
                    <div class="sn-pack-card" style="display:flex; flex-direction:column; justify-content:space-between;">
                        <div>
                            <span style="font-size:0.74rem; font-weight:800; color:#6EE7B7; background:rgba(16,185,129,0.18); border:1px solid rgba(52,211,153,0.35); padding:3px 9px; border-radius:6px;"><?= htmlspecialchars($fes10['badge']) ?></span>
                            <h4 style="font-family:var(--font-display); margin:10px 0 4px; font-size:1.5rem; color:#FFFFFF; font-weight:800;">$<?= number_format($fes10['precio_unit'], 0, '', '.') ?> <span style="font-size:0.82rem; font-weight:500; color:#94A3B8;">+ IVA / firma</span></h4>
                            <p style="margin:0; font-size:0.86rem; color:#CBD5E1;"><?= htmlspecialchars($fes10['nombre']) ?> ($<?= number_format($fes10['total'], 0, '', '.') ?> CLP)</p>
                        </div>
                        <a href="login.php?redirect=<?= urlencode('empresas.php?buy_pack=PACK_FES_10') ?>" class="btn-cta" style="background:#059669; color:#FFF !important; padding:10px 16px; font-size:0.88rem; margin-top:1.25rem; text-decoration:none;">
                            Comenzar con 10 Firmas
                        </a>
                    </div>
                    <div class="sn-pack-card" style="display:flex; flex-direction:column; justify-content:space-between;">
                        <div>
                            <span style="font-size:0.74rem; font-weight:800; color:#6EE7B7; background:rgba(16,185,129,0.18); border:1px solid rgba(52,211,153,0.35); padding:3px 9px; border-radius:6px;"><?= htmlspecialchars($fes50['badge']) ?></span>
                            <h4 style="font-family:var(--font-display); margin:10px 0 4px; font-size:1.5rem; color:#FFFFFF; font-weight:800;">$<?= number_format($fes50['precio_unit'], 0, '', '.') ?> <span style="font-size:0.82rem; font-weight:500; color:#94A3B8;">+ IVA / firma</span></h4>
                            <p style="margin:0; font-size:0.86rem; color:#CBD5E1;"><?= htmlspecialchars($fes50['ahorro_desc']) ?> ($<?= number_format($fes50['total'], 0, '', '.') ?> CLP)</p>
                        </div>
                        <a href="login.php?redirect=<?= urlencode('empresas.php?buy_pack=PACK_FES_50') ?>" class="btn-cta sn-btn-ghost" style="padding:10px 16px; font-size:0.88rem; margin-top:1.25rem; text-decoration:none;">
                            Adquirir Pack 50
                        </a>
                    </div>
                    <div class="sn-pack-card featured-fes" style="display:flex; flex-direction:column; justify-content:space-between; position:relative;">
                        <span style="position:absolute; top:-11px; right:14px; background:#10B981; color:#022C22; font-size:0.7rem; font-weight:900; padding:3px 10px; border-radius:999px; letter-spacing:0.05em;">MÁS POPULAR FES</span>
                        <div>
                            <span style="font-size:0.75rem; font-weight:800; color:#A7F3D0; background:rgba(16,185,129,0.22); border:1px solid rgba(52,211,153,0.45); padding:3px 9px; border-radius:6px;"><?= htmlspecialchars($fes200['nombre']) ?></span>
                            <h4 style="font-family:var(--font-display); margin:10px 0 4px; font-size:1.5rem; color:#FFFFFF; font-weight:800;">$<?= number_format($fes200['precio_unit'], 0, '', '.') ?> <span style="font-size:0.82rem; font-weight:500; color:#94A3B8;">+ IVA / firma</span></h4>
                            <p style="margin:0; font-size:0.86rem; color:#CBD5E1;"><?= htmlspecialchars($fes200['ahorro_desc']) ?> ($<?= number_format($fes200['total'], 0, '', '.') ?> CLP)</p>
                        </div>
                        <a href="login.php?redirect=<?= urlencode('empresas.php?buy_pack=PACK_FES_200') ?>" class="btn-cta btn-gold" style="padding:10px 16px; font-size:0.88rem; margin-top:1.25rem; text-decoration:none;">
                            Adquirir Pack 200
                        </a>
                    </div>
                    <div class="sn-pack-card" style="display:flex; flex-direction:column; justify-content:space-between;">
                        <div>
                            <span style="font-size:0.74rem; font-weight:800; color:#6EE7B7; background:rgba(16,185,129,0.18); border:1px solid rgba(52,211,153,0.35); padding:3px 9px; border-radius:6px;"><?= htmlspecialchars($fes500['badge']) ?></span>
                            <h4 style="font-family:var(--font-display); margin:10px 0 4px; font-size:1.5rem; color:#FFFFFF; font-weight:800;">$<?= number_format($fes500['precio_unit'], 0, '', '.') ?> <span style="font-size:0.82rem; font-weight:500; color:#94A3B8;">+ IVA / firma</span></h4>
                            <p style="margin:0; font-size:0.86rem; color:#CBD5E1;"><?= htmlspecialchars($fes500['ahorro_desc']) ?> ($<?= number_format($fes500['total'], 0, '', '.') ?> CLP)</p>
                        </div>
                        <a href="login.php?redirect=<?= urlencode('empresas.php?buy_pack=PACK_FES_500') ?>" class="btn-cta sn-btn-ghost" style="padding:10px 16px; font-size:0.88rem; margin-top:1.25rem; text-decoration:none;">
                            Adquirir Pack 500
                        </a>
                    </div>
                </div>

                <!-- Grilla de Packs FEA Públicos -->
                <div id="packLineFEA" style="display:none; grid-template-columns:repeat(auto-fit, minmax(250px, 1fr)); gap:1.15rem;">
                    <div class="sn-pack-card" style="display:flex; flex-direction:column; justify-content:space-between;">
                        <div>
                            <span style="font-size:0.74rem; font-weight:800; color:#BAE6FD; background:rgba(56,189,248,0.18); border:1px solid rgba(125,211,252,0.4); padding:3px 9px; border-radius:6px;"><?= htmlspecialchars($fea10['badge']) ?></span>
                            <h4 style="font-family:var(--font-display); margin:10px 0 4px; font-size:1.5rem; color:#FFFFFF; font-weight:800;">$<?= number_format($fea10['precio_unit'], 0, '', '.') ?> <span style="font-size:0.82rem; font-weight:500; color:#94A3B8;">+ IVA / firma</span></h4>
                            <p style="margin:0; font-size:0.86rem; color:#CBD5E1;"><?= htmlspecialchars($fea10['nombre']) ?> ($<?= number_format($fea10['total'], 0, '', '.') ?> CLP)</p>
                        </div>
                        <a href="login.php?redirect=<?= urlencode('empresas.php?buy_pack=PACK_FEA_10') ?>" class="btn-cta" style="background:#0284C7; color:#FFF !important; padding:10px 16px; font-size:0.88rem; margin-top:1.25rem; text-decoration:none;">
                            Comenzar con 10 FEA
                        </a>
                    </div>
                    <div class="sn-pack-card" style="display:flex; flex-direction:column; justify-content:space-between;">
                        <div>
                            <span style="font-size:0.74rem; font-weight:800; color:#BAE6FD; background:rgba(56,189,248,0.18); border:1px solid rgba(125,211,252,0.4); padding:3px 9px; border-radius:6px;"><?= htmlspecialchars($fea50['badge']) ?></span>
                            <h4 style="font-family:var(--font-display); margin:10px 0 4px; font-size:1.5rem; color:#FFFFFF; font-weight:800;">$<?= number_format($fea50['precio_unit'], 0, '', '.') ?> <span style="font-size:0.82rem; font-weight:500; color:#94A3B8;">+ IVA / firma</span></h4>
                            <p style="margin:0; font-size:0.86rem; color:#CBD5E1;"><?= htmlspecialchars($fea50['ahorro_desc']) ?> ($<?= number_format($fea50['total'], 0, '', '.') ?> CLP)</p>
                        </div>
                        <a href="login.php?redirect=<?= urlencode('empresas.php?buy_pack=PACK_FEA_50') ?>" class="btn-cta sn-btn-ghost" style="padding:10px 16px; font-size:0.88rem; margin-top:1.25rem; text-decoration:none;">
                            Adquirir FEA 50
                        </a>
                    </div>
                    <div class="sn-pack-card featured-fea" style="display:flex; flex-direction:column; justify-content:space-between; position:relative;">
                        <span style="position:absolute; top:-11px; right:14px; background:#38BDF8; color:#030816; font-size:0.7rem; font-weight:900; padding:3px 10px; border-radius:999px; letter-spacing:0.05em;">MEJOR PRECIO FEA</span>
                        <div>
                            <span style="font-size:0.75rem; font-weight:800; color:#BAE6FD; background:rgba(56,189,248,0.22); border:1px solid rgba(125,211,252,0.5); padding:3px 9px; border-radius:6px;"><?= htmlspecialchars($fea200['nombre']) ?></span>
                            <h4 style="font-family:var(--font-display); margin:10px 0 4px; font-size:1.5rem; color:#FFFFFF; font-weight:800;">$<?= number_format($fea200['precio_unit'], 0, '', '.') ?> <span style="font-size:0.82rem; font-weight:500; color:#94A3B8;">+ IVA / firma</span></h4>
                            <p style="margin:0; font-size:0.86rem; color:#CBD5E1;"><?= htmlspecialchars($fea200['ahorro_desc']) ?> ($<?= number_format($fea200['total'], 0, '', '.') ?> CLP)</p>
                        </div>
                        <a href="login.php?redirect=<?= urlencode('empresas.php?buy_pack=PACK_FEA_200') ?>" class="btn-cta btn-gold" style="padding:10px 16px; font-size:0.88rem; margin-top:1.25rem; text-decoration:none;">
                            Adquirir FEA 200
                        </a>
                    </div>
                    <div class="sn-pack-card" style="display:flex; flex-direction:column; justify-content:space-between;">
                        <div>
                            <span style="font-size:0.74rem; font-weight:800; color:#BAE6FD; background:rgba(56,189,248,0.18); border:1px solid rgba(125,211,252,0.4); padding:3px 9px; border-radius:6px;"><?= htmlspecialchars($fea500['badge']) ?></span>
                            <h4 style="font-family:var(--font-display); margin:10px 0 4px; font-size:1.5rem; color:#FFFFFF; font-weight:800;">$<?= number_format($fea500['precio_unit'], 0, '', '.') ?> <span style="font-size:0.82rem; font-weight:500; color:#94A3B8;">+ IVA / firma</span></h4>
                            <p style="margin:0; font-size:0.86rem; color:#CBD5E1;"><?= htmlspecialchars($fea500['ahorro_desc']) ?> ($<?= number_format($fea500['total'], 0, '', '.') ?> CLP)</p>
                        </div>
                        <a href="login.php?redirect=<?= urlencode('empresas.php?buy_pack=PACK_FEA_500') ?>" class="btn-cta sn-btn-ghost" style="padding:10px 16px; font-size:0.88rem; margin-top:1.25rem; text-decoration:none;">
                            Adquirir FEA 500
                        </a>
                    </div>
                </div>
            </div>

            <!-- Bondades Tecnológicas y Legales B2B -->
            <div class="sn-vault-card" style="padding:2.75rem 2.25rem; margin-bottom:3.5rem;">
                <div style="text-align:center; max-width:700px; margin:0 auto 2.25rem;">
                    <span class="sn-pill-sky">Diferenciales Exclusivos</span>
                    <h3 style="font-family:var(--font-display); font-size:1.95rem; font-weight:800; color:#FFFFFF; margin:0.6rem 0 0.4rem;">¿Por qué las empresas eligen SinNotario?</h3>
                    <p style="color:#CBD5E1; font-size:0.98rem; margin:0;">Arquitectura diseñada para departamentos de RRHH, Corredoras de Propiedades y Estudios Jurídicos.</p>
                </div>
                <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(250px, 1fr)); gap:1.35rem;">
                    <div style="background:rgba(4,10,24,0.75); padding:1.5rem; border-radius:16px; border:1px solid rgba(186,230,253,0.18);">
                        <div style="width:44px; height:44px; border-radius:12px; background:rgba(16,185,129,0.18); color:#34D399; display:flex; align-items:center; justify-content:center; font-size:1.25rem; margin-bottom:1rem;">
                            <i class="fas fa-file-excel"></i>
                        </div>
                        <h4 style="font-family:var(--font-display); font-size:1.1rem; font-weight:800; color:#FFFFFF; margin:0 0 0.5rem;">Emisión Masiva desde Excel</h4>
                        <p style="font-size:0.9rem; color:#CBD5E1; margin:0; line-height:1.55;">Arrastra tu planilla Excel o CSV y genera cientos de contratos individuales validados con Módulo 11 en segundos.</p>
                    </div>
                    <div style="background:rgba(4,10,24,0.75); padding:1.5rem; border-radius:16px; border:1px solid rgba(186,230,253,0.18);">
                        <div style="width:44px; height:44px; border-radius:12px; background:rgba(52,211,153,0.18); color:#6EE7B7; display:flex; align-items:center; justify-content:center; font-size:1.25rem; margin-bottom:1rem;">
                            <i class="fab fa-whatsapp"></i>
                        </div>
                        <h4 style="font-family:var(--font-display); font-size:1.1rem; font-weight:800; color:#FFFFFF; margin:0 0 0.5rem;">WhatsApp Oficial Propio</h4>
                        <p style="font-size:0.9rem; color:#CBD5E1; margin:0; line-height:1.55;">Conecta el número corporativo de tu empresa. Tus colaboradores reciben sus enlaces de firma con máxima confianza.</p>
                    </div>
                    <div style="background:rgba(4,10,24,0.75); padding:1.5rem; border-radius:16px; border:1px solid rgba(186,230,253,0.18);">
                        <div style="width:44px; height:44px; border-radius:12px; background:rgba(56,189,248,0.18); color:#7DD3FC; display:flex; align-items:center; justify-content:center; font-size:1.25rem; margin-bottom:1rem;">
                            <i class="fas fa-stamp"></i>
                        </div>
                        <h4 style="font-family:var(--font-display); font-size:1.1rem; font-weight:800; color:#FFFFFF; margin:0 0 0.5rem;">Firma en 1 Clic del Rep. Legal</h4>
                        <p style="font-size:0.9rem; color:#CBD5E1; margin:0; line-height:1.55;">El Representante Legal autoriza una sola vez y estampa todo el lote contractual en paralelo.</p>
                    </div>
                    <div style="background:rgba(4,10,24,0.75); padding:1.5rem; border-radius:16px; border:1px solid rgba(186,230,253,0.18);">
                        <div style="width:44px; height:44px; border-radius:12px; background:rgba(255,255,255,0.12); color:#FFFFFF; display:flex; align-items:center; justify-content:center; font-size:1.25rem; margin-bottom:1rem;">
                            <i class="fas fa-file-invoice-dollar"></i>
                        </div>
                        <h4 style="font-family:var(--font-display); font-size:1.1rem; font-weight:800; color:#FFFFFF; margin:0 0 0.5rem;">Factura Electrónica con IVA</h4>
                        <p style="font-size:0.9rem; color:#CBD5E1; margin:0; line-height:1.55;">Emisión de Factura Afecta DTE 33 para aprovechar el 100% del gasto tributario e IVA crédito fiscal (compras desde el día 27 se facturan con fecha del mes siguiente).</p>
                    </div>
                </div>
            </div>

            <!-- Vitrina Comercial B2B: 25 Plantillas Oficiales para RRHH, Compliance y Operaciones (SOL-0509) -->
            <div id="catalogo-b2b" style="margin-bottom:3.5rem;">
                <div style="text-align:center; margin-bottom:2rem;">
                    <span style="display:inline-flex; align-items:center; gap:7px; background:rgba(56,189,248,0.14); border:1px solid rgba(56,189,248,0.42); color:#BAE6FD; padding:5px 14px; border-radius:999px; font-size:0.75rem; font-weight:800; letter-spacing:0.06em; text-transform:uppercase; margin-bottom:0.8rem;">
                        <i class="fas fa-layer-group" style="color:#38BDF8;"></i> Catálogo Corporativo Ampliado &bull; 25 Instrumentos Legales
                    </span>
                    <h3 style="font-family:var(--font-display); font-size:2rem; font-weight:900; color:#FFFFFF; margin:0 0 0.5rem;">
                        Todo el Ciclo de RRHH, Compliance y Operaciones en 1 Clic
                    </h3>
                    <p style="color:#CBD5E1; font-size:0.98rem; max-width:740px; margin:0 auto; line-height:1.55;">
                        Además de los 13 contratos base, tu empresa dispone de <strong>12 nuevas plantillas laborales y corporativas</strong> listas para emisión masiva por Excel/CSV o edición personalizada.
                    </p>
                </div>

                <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(260px, 1fr)); gap:1.15rem;">
                    <div class="sn-vault-card" style="padding:1.35rem; border-top:3px solid #38BDF8;">
                        <div style="font-size:0.72rem; font-weight:800; color:#38BDF8; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:0.35rem;">Art. 11 Código del Trabajo</div>
                        <h4 style="font-family:var(--font-display); font-size:1.02rem; font-weight:800; color:#FFFFFF; margin:0 0 0.4rem;">Anexo de Modificación de Contrato</h4>
                        <p style="font-size:0.85rem; color:#CBD5E1; margin:0; line-height:1.5;">Reajustes de sueldo, cambios de cargo, adecuación a 40 horas o cambio de sucursal sin reimprimir contratos.</p>
                    </div>
                    <div class="sn-vault-card" style="padding:1.35rem; border-top:3px solid #38BDF8;">
                        <div style="font-size:0.72rem; font-weight:800; color:#38BDF8; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:0.35rem;">Art. 32 Código del Trabajo</div>
                        <h4 style="font-family:var(--font-display); font-size:1.02rem; font-weight:800; color:#FFFFFF; margin:0 0 0.4rem;">Pacto Trimestral de Horas Extras</h4>
                        <p style="font-size:0.85rem; color:#CBD5E1; margin:0; line-height:1.5;">Acuerdo escrito obligatorio ante fiscalización DT con tope diario, recargo 50% y vigencia de 3 meses.</p>
                    </div>
                    <div class="sn-vault-card" style="padding:1.35rem; border-top:3px solid #38BDF8;">
                        <div style="font-size:0.72rem; font-weight:800; color:#38BDF8; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:0.35rem;">Art. 67 CdT &bull; DS N° 969</div>
                        <h4 style="font-family:var(--font-display); font-size:1.02rem; font-weight:800; color:#FFFFFF; margin:0 0 0.4rem;">Comprobante de Feriado Legal</h4>
                        <p style="font-size:0.85rem; color:#CBD5E1; margin:0; line-height:1.5;">Solicitud, aprobación y saldo pendiente de vacaciones firmado digitalmente por trabajador y empleador.</p>
                    </div>
                    <div class="sn-vault-card" style="padding:1.35rem; border-top:3px solid #38BDF8;">
                        <div style="font-size:0.72rem; font-weight:800; color:#38BDF8; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:0.35rem;">Ley N° 21.220</div>
                        <h4 style="font-family:var(--font-display); font-size:1.02rem; font-weight:800; color:#FFFFFF; margin:0 0 0.4rem;">Anexo de Teletrabajo y Desconexión</h4>
                        <p style="font-size:0.85rem; color:#CBD5E1; margin:0; line-height:1.5;">Modalidad remota/híbrida, asignación de internet/luz y derecho irrenunciable a 12h de desconexión.</p>
                    </div>
                    <div class="sn-vault-card" style="padding:1.35rem; border-top:3px solid #34D399;">
                        <div style="font-size:0.72rem; font-weight:800; color:#34D399; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:0.35rem;">DS N° 44 &bull; Ley 16.744</div>
                        <h4 style="font-family:var(--font-display); font-size:1.02rem; font-weight:800; color:#FFFFFF; margin:0 0 0.4rem;">Constancia ODI Riesgos Laborales</h4>
                        <p style="font-size:0.85rem; color:#CBD5E1; margin:0; line-height:1.5;">Obligación de Informar (ex Derecho a Saber) y entrega de EPP exigible por Mutualidades y DT.</p>
                    </div>
                    <div class="sn-vault-card" style="padding:1.35rem; border-top:3px solid #34D399;">
                        <div style="font-size:0.72rem; font-weight:800; color:#34D399; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:0.35rem;">Custodia Patrimonial TI</div>
                        <h4 style="font-family:var(--font-display); font-size:1.02rem; font-weight:800; color:#FFFFFF; margin:0 0 0.4rem;">Acta de Entrega de Activos y Equipos</h4>
                        <p style="font-size:0.85rem; color:#CBD5E1; margin:0; line-height:1.5;">Respaldo de entrega y restitución de notebooks, celulares, vehículos y tarjetas de acceso.</p>
                    </div>
                    <div class="sn-vault-card" style="padding:1.35rem; border-top:3px solid #34D399;">
                        <div style="font-size:0.72rem; font-weight:800; color:#34D399; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:0.35rem;">Art. 154 N° 10 CdT</div>
                        <h4 style="font-family:var(--font-display); font-size:1.02rem; font-weight:800; color:#FFFFFF; margin:0 0 0.4rem;">Carta de Amonestación Laboral</h4>
                        <p style="font-size:0.85rem; color:#CBD5E1; margin:0; line-height:1.5;">Notificación formal de faltas al RIOHS con constancia de recepción y resguardo de descargos.</p>
                    </div>
                    <div class="sn-vault-card" style="padding:1.35rem; border-top:3px solid #34D399;">
                        <div style="font-size:0.72rem; font-weight:800; color:#34D399; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:0.35rem;">Ley N° 21.719 &amp; Ley 19.628</div>
                        <h4 style="font-family:var(--font-display); font-size:1.02rem; font-weight:800; color:#FFFFFF; margin:0 0 0.4rem;">Consentimiento Datos &amp; Biometría</h4>
                        <p style="font-size:0.85rem; color:#CBD5E1; margin:0; line-height:1.5;">Autorización informada para control biométrico, GPS corporativo, imagen y derechos ARCO.</p>
                    </div>
                    <div class="sn-vault-card" style="padding:1.35rem; border-top:3px solid #A78BFA;">
                        <div style="font-size:0.72rem; font-weight:800; color:#C4B5FD; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:0.35rem;">Ley N° 21.595 &amp; Ley 20.393</div>
                        <h4 style="font-family:var(--font-display); font-size:1.02rem; font-weight:800; color:#FFFFFF; margin:0 0 0.4rem;">Declaración Conflicto de Intereses</h4>
                        <p style="font-size:0.85rem; color:#CBD5E1; margin:0; line-height:1.5;">Compliance anual anticorrupción y delitos económicos para colaboradores, directores y proveedores.</p>
                    </div>
                    <div class="sn-vault-card" style="padding:1.35rem; border-top:3px solid #A78BFA;">
                        <div style="font-size:0.72rem; font-weight:800; color:#C4B5FD; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:0.35rem;">B2B Tech &amp; Servicios</div>
                        <h4 style="font-family:var(--font-display); font-size:1.02rem; font-weight:800; color:#FFFFFF; margin:0 0 0.4rem;">Acuerdo SLA + DPA Datos</h4>
                        <p style="font-size:0.85rem; color:#CBD5E1; margin:0; line-height:1.5;">Niveles de servicio (Uptime), créditos por falla y anexo de encargado de tratamiento de datos.</p>
                    </div>
                    <div class="sn-vault-card" style="padding:1.35rem; border-top:3px solid #A78BFA;">
                        <div style="font-size:0.72rem; font-weight:800; color:#C4B5FD; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:0.35rem;">Código de Comercio</div>
                        <h4 style="font-family:var(--font-display); font-size:1.02rem; font-weight:800; color:#FFFFFF; margin:0 0 0.4rem;">Compraventa Bienes Muebles B2B</h4>
                        <p style="font-size:0.85rem; color:#CBD5E1; margin:0; line-height:1.5;">Venta de equipamiento, maquinaria e insumos con factura, guía de despacho y garantía técnica.</p>
                    </div>
                    <div class="sn-vault-card" style="padding:1.35rem; border-top:3px solid #A78BFA;">
                        <div style="font-size:0.72rem; font-weight:800; color:#C4B5FD; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:0.35rem;">Art. 97 Código de Comercio</div>
                        <h4 style="font-family:var(--font-display); font-size:1.02rem; font-weight:800; color:#FFFFFF; margin:0 0 0.4rem;">Orden de Compra Vinculante</h4>
                        <p style="font-size:0.85rem; color:#CBD5E1; margin:0; line-height:1.5;">Aceptación formal de propuestas y cotizaciones comerciales con fuerza contractual inmediata.</p>
                    </div>
                </div>

                <div style="text-align:center; margin-top:1.75rem;">
                    <a href="login.php?tab=registro&tipo=empresa&redirect=empresas.php" class="btn-cta btn-gold" style="padding:13px 28px; font-size:0.98rem;">
                        <i class="fas fa-rocket"></i> Crear Cuenta Empresa y Usar las 25 Plantillas Gratis
                    </a>
                </div>
            </div>

            <!-- Sección Preguntas Frecuentes Corporativas -->
            <div style="max-width:880px; margin:0 auto 3.5rem;">
                <div style="text-align:center; margin-bottom:2rem;">
                    <h3 style="font-family:var(--font-display); font-size:1.9rem; font-weight:800; color:#FFFFFF; margin:0 0 0.4rem;">Preguntas Frecuentes Empresas</h3>
                    <p style="color:#CBD5E1; font-size:0.98rem; margin:0;">Respaldo normativo y operativo para tu equipo legal y de RRHH.</p>
                </div>
                
                <div style="display:flex; flex-direction:column; gap:1rem;">
                    <div class="sn-vault-card" style="padding:1.4rem 1.65rem;">
                        <h4 style="font-family:var(--font-display); font-size:1.05rem; font-weight:800; color:#FFFFFF; margin:0 0 0.45rem;">
                            <i class="fas fa-check-circle" style="color:#34D399;"></i> ¿Tiene validez ante la Dirección del Trabajo (DT)?
                        </h4>
                        <p style="font-size:0.92rem; color:#CBD5E1; margin:0; line-height:1.55;">
                            Sí, 100%. Cumple con la Ley N° 21.327 y Circular N° 34, permitiendo exportar contratos y anexos firmados para su carga directa en el Registro Electrónico Laboral (Mi DT).
                        </p>
                    </div>
                    
                    <div class="sn-vault-card" style="padding:1.4rem 1.65rem;">
                        <h4 style="font-family:var(--font-display); font-size:1.05rem; font-weight:800; color:#FFFFFF; margin:0 0 0.45rem;">
                            <i class="fas fa-mobile-alt" style="color:#38BDF8;"></i> ¿Los trabajadores deben descargar alguna aplicación o registrarse?
                        </h4>
                        <p style="font-size:0.92rem; color:#CBD5E1; margin:0; line-height:1.55;">
                            No. Reciben un enlace directo por WhatsApp o correo con token cifrado para leer su contrato y firmar en segundos desde el navegador de cualquier celular.
                        </p>
                    </div>
                    
                    <div class="sn-vault-card" style="padding:1.4rem 1.65rem;">
                        <h4 style="font-family:var(--font-display); font-size:1.05rem; font-weight:800; color:#FFFFFF; margin:0 0 0.45rem;">
                            <i class="fas fa-infinity" style="color:#7DD3FC;"></i> ¿Las bolsas de firmas tienen fecha de vencimiento?
                        </h4>
                        <p style="font-size:0.92rem; color:#CBD5E1; margin:0; line-height:1.55;">
                            No expiran. Las firmas prepagadas quedan abonadas en la bóveda de tu empresa hasta utilizarlas, sin mensualidades ni cobros fijos.
                        </p>
                    </div>
                </div>
            </div>

            <!-- Call to Action Final para Visitantes -->
            <div class="sn-vault-card" style="text-align:center; padding:2.75rem 2rem; margin-bottom:1rem;">
                <h3 style="font-family:var(--font-display); font-size:1.95rem; font-weight:800; color:#FFFFFF; margin:0 0 0.65rem;">¿Listo para activar la Bóveda Corporativa?</h3>
                <p style="color:#CBD5E1; font-size:1.02rem; margin:0 auto 1.65rem; max-width:600px;">Crea tu cuenta institucional en menos de 2 minutos y habilita la consola de carga masiva.</p>
                <div style="display:flex; justify-content:center; gap:1rem; flex-wrap:wrap;">
                    <a href="login.php?tab=registro&account_type=empresa&redirect=empresas.php" class="sn-btn-white-pill" style="padding:0.85rem 1.9rem; font-size:1rem;">
                        <i class="fas fa-user-plus" style="color:#0284C7;"></i> Registrar Empresa Ahora
                    </a>
                    <a href="docs/manual-operativo-empresas.php" target="_blank" class="sn-btn-glass" style="padding:0.85rem 1.5rem; font-size:0.95rem;">
                        <i class="fas fa-file-pdf" style="color:#7DD3FC;"></i> Descargar Instructivo PDF
                    </a>
                </div>
            </div>

        <?php else: ?>
            <!-- CONSOLA PRIVADA DE EMPRESA (AUTENTICADO) -->
            <div class="sn-studio-banner-card">
                <div>
                    <div style="display:flex; align-items:center; flex-wrap:wrap; gap:0.6rem; margin-bottom:0.65rem;">
                        <span class="sn-pill-emerald">
                            <i class="fas fa-shield-alt"></i> Ley N° 19.799 & Ley N° 21.327 (Mi DT)
                        </span>
                        <span class="sn-pill-sky">
                            <i class="fas fa-building"></i> RRHH · Corredoras · Operaciones
                        </span>
                    </div>
                    <h1 style="font-family: var(--font-display); font-size: clamp(1.9rem, 2.9vw, 2.65rem); font-weight: 800; color: #FFFFFF; margin: 0; letter-spacing: -0.025em; line-height: 1.12;">
                        Suite B2B: Emisión Masiva y Firma <span class="sn-luminous-ice">en 1 Clic</span>
                    </h1>
                    <p style="color: #CBD5E1; font-size: 0.98rem; max-width: 780px; margin: 0.55rem 0 0; line-height: 1.5;">
                        Carga tu planilla Excel/CSV o difunde un PDF único a toda tu nómina con validación Módulo 11, custodia SHA-256 y despacho por WhatsApp y correo.
                    </p>
                </div>
                <div style="display:flex; align-items:center; gap:0.65rem; flex-wrap:wrap;">
                    <a href="docs/manual-operativo-empresas.php" target="_blank" class="sn-btn-glass" title="Manual Operativo B2B en PDF">
                        <i class="fas fa-file-pdf" style="color:#7DD3FC;"></i> Instructivo PDF
                    </a>
                    <a href="https://wa.me/56984180479?text=Hola,%20solicito%20soporte%20corporativo%20B2B%20en%20SinNotario.cl" target="_blank" class="sn-btn-glass" title="Contactar Ejecutivo B2B">
                        <i class="fab fa-whatsapp" style="color:#34D399;"></i> Contactar Ejecutivo
                    </a>
                </div>
            </div>

            <!-- Barra de Empresa y Métricas de Plan / Suscripción -->
            <?php if ($paymentStatus === 'success' && !empty($externalRef)): ?>
                <div style="background: rgba(16, 185, 129, 0.14); border: 1px solid rgba(52, 211, 153, 0.45); border-radius: 16px; padding: 1.1rem 1.4rem; margin-bottom: 1.35rem; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
                    <div style="display: flex; align-items: center; gap: 0.85rem;">
                        <div style="width: 40px; height: 40px; border-radius: 10px; background: rgba(16, 185, 129, 0.25); color: #34D399; display: flex; align-items: center; justify-content: center; font-size: 1.2rem;">
                            <i class="fas fa-check-circle"></i>
                        </div>
                        <div>
                            <div style="font-family: var(--font-display); font-weight: 800; color: #FFFFFF; font-size: 1rem;">¡Recarga Corporativa Acreditada con Éxito!</div>
                            <div style="font-size: 0.82rem; color: #CBD5E1;">Tu bolsa de firmas ya está activa y tu comprobante electrónico de recaudación se encuentra disponible.</div>
                        </div>
                    </div>
                    <a href="comprobante.php?ref=<?= urlencode($externalRef) ?>" target="_blank" class="btn-cta" style="background: linear-gradient(135deg, #0284C7, #10B981); color: #FFFFFF !important; padding: 8px 16px; font-size: 0.84rem; border-radius: 10px; text-decoration: none; font-weight: 700;">
                        <i class="fas fa-receipt"></i> Ver / Descargar Comprobante de Pago
                    </a>
                </div>
            <?php endif; ?>
            <div class="company-badge-bar">
                <div style="display: flex; align-items: center; gap: 1.1rem;">
                    <div style="width: 54px; height: 54px; border-radius: 14px; background: linear-gradient(145deg, rgba(56,189,248,0.22), rgba(15,23,42,0.9)); border: 1px solid rgba(125,211,252,0.45); color: #7DD3FC; display: flex; align-items: center; justify-content: center; font-size: 1.45rem; flex-shrink: 0;">
                        <i class="fas fa-building"></i>
                    </div>
                    <div>
                        <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                            <span style="font-family: var(--font-display); font-weight: 800; font-size: 1.2rem; color: #FFFFFF;" id="dispRazonSocial">Keystone Advisors SpA</span>
                            <span style="background:rgba(16,185,129,0.18); color:#6EE7B7; border:1px solid rgba(52,211,153,0.45); font-size:0.74rem; font-weight:800; padding:2px 9px; border-radius:999px;" id="dispPlanEstado">PLAN ACTIVO</span>
                            <span style="background:rgba(56,189,248,0.18); color:#BAE6FD; border:1px solid rgba(125,211,252,0.45); font-size:0.74rem; font-weight:800; padding:2px 9px; border-radius:999px;" id="dispModalidadCobro">PREPAGO</span>
                        </div>
                        <div style="font-size: 0.86rem; color: #CBD5E1; display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin-top:4px;">
                            <span>RUT: <strong style="color:#FFFFFF;" id="dispRutEmpresa">78.089.686-8</strong> &bull; Bolsas desde: <strong style="color:#7DD3FC;" id="dispTarifaTramo">$990 FES &middot; $1.990 FEA (+ IVA)</strong></span>
                            <a href="https://www.keystoneadvisors.cl/trust/?domain=sinnotario.cl" target="_blank" rel="noopener" title="Ver Telemetría en Vivo de Ciberseguridad TrustZero" style="display:inline-flex; align-items:center;">
                                <img src="https://www.keystoneadvisors.cl/api/trust/badge.php?domain=sinnotario.cl" alt="TrustZero Verified" style="height:20px; border-radius:3px; vertical-align:middle;">
                            </a>
                        </div>
                    </div>
                </div>
                <div style="display: flex; align-items: center; gap: 1.15rem; flex-wrap: wrap;">
                    <!-- Widget Financiero: Bolsa Prepago o Facturación Postpago (Dual FES / FEA SOL-0116) -->
                    <div style="background: rgba(4, 10, 24, 0.88); border: 1px solid rgba(186, 230, 253, 0.24); border-radius: 14px; padding: 0.65rem 1.15rem; text-align: right;" id="widgetFinanciero">
                        <div style="font-size: 0.7rem; color: #94A3B8; font-weight: 800; letter-spacing: 0.08em; text-transform: uppercase;" id="lblSaldoModalidad">BOLSAS DISPONIBLES</div>
                        <div style="display:flex; align-items:center; justify-content:flex-end; gap:0.65rem; margin-top:4px;" id="valSaldoModalidad">
                            <span style="font-size: 0.92rem; font-weight: 800; color: #6EE7B7; background:rgba(16,185,129,0.18); border:1px solid rgba(52,211,153,0.4); padding:3px 9px; border-radius:8px;" title="Firmas Electrónicas Simples Disponibles">
                                <i class="fas fa-file-signature"></i> FES: <strong id="dispSaldoPrepago"><?= $serverCompany ? (int)$serverCompany['saldo_firmas_prepago'] : 0 ?></strong>
                            </span>
                            <span style="font-size: 0.92rem; font-weight: 800; color: #BAE6FD; background:rgba(56,189,248,0.18); border:1px solid rgba(125,211,252,0.4); padding:3px 9px; border-radius:8px;" title="Firmas Avanzadas ClaveÚnica Disponibles">
                                <i class="fas fa-shield-alt"></i> FEA: <strong id="dispSaldoFea"><?= $serverCompany ? (int)$serverCompany['saldo_firmas_fea'] : 0 ?></strong>
                            </span>
                        </div>
                        <div style="font-size: 0.74rem; color: #94A3B8; margin-top:4px;" id="subSaldoModalidad">Total histórico emitido: <strong style="color:#E2E8F0;" id="dispHistoricoUsadas">0</strong></div>
                    </div>
                    
                    <div style="display:flex; flex-direction:column; gap:6px;">
                        <button type="button" class="btn-cta btn-gold" style="padding:7px 14px; font-size:0.84rem;" onclick="openRechargeModal()">
                            <i class="fas fa-shopping-cart"></i> Comprar Bolsa
                        </button>
                        <button type="button" class="btn-cta sn-btn-ghost" style="padding:5px 12px; font-size:0.8rem;" onclick="openCompanyModal()">
                            <i class="fas fa-cog"></i> Configurar
                        </button>
                    </div>
                </div>
            </div>

        <!-- Banner de Selección de Bolsas con Descuento (Dual FES vs FEA SOL-0116) -->
        <?php 
        $activePacks = B2BService::getPrepaidPacks(); 
        $fes10 = $activePacks['PACK_FES_10'];
        $fes50 = $activePacks['PACK_FES_50'];
        $fes200 = $activePacks['PACK_FES_200'];
        $fes500 = $activePacks['PACK_FES_500'];

        $fea10 = $activePacks['PACK_FEA_10'];
        $fea50 = $activePacks['PACK_FEA_50'];
        $fea200 = $activePacks['PACK_FEA_200'];
        $fea500 = $activePacks['PACK_FEA_500'];
        ?>
        <div style="margin-bottom: 2.25rem;">
            <!-- Selector de Tipo de Firma para Packs -->
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1.15rem; flex-wrap:wrap; gap:0.85rem;">
                <div>
                    <h3 style="font-family:var(--font-display); font-size:1.3rem; font-weight:800; color:#FFFFFF; margin:0;">
                        <i class="fas fa-tags" style="color:#38BDF8;"></i> Bolsas Prepagadas con Descuento por Volumen
                    </h3>
                    <p style="font-size:0.88rem; color:#CBD5E1; margin:3px 0 0;">
                        Elige Firma Simple (FES) o Firma Avanzada con ClaveÚnica (FEA). Tus créditos nunca expiran.
                    </p>
                </div>
                <div style="display:inline-flex; background:rgba(8,17,38,0.92); border:1px solid rgba(255,255,255,0.18); padding:4px; border-radius:999px; gap:4px;">
                    <button type="button" id="tabPackFesBtn" onclick="togglePackLine('FES')" style="padding:7px 16px; border-radius:999px; font-size:0.83rem; font-weight:800; border:none; cursor:pointer; background:#059669; color:#FFFFFF; transition:all 0.2s;">
                        <i class="fas fa-file-signature"></i> Firma Simple (FES)
                    </button>
                    <button type="button" id="tabPackFeaBtn" onclick="togglePackLine('FEA')" style="padding:7px 16px; border-radius:999px; font-size:0.83rem; font-weight:800; border:none; cursor:pointer; background:transparent; color:#CBD5E1; transition:all 0.2s;">
                        <i class="fas fa-shield-alt"></i> Avanzada ClaveÚnica (FEA)
                    </button>
                </div>
            </div>

            <!-- GRILLA PACKS FES -->
            <div id="gridPacksFES" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 1rem;">
                <div class="sn-pack-card" style="display:flex; justify-content:space-between; align-items:center; gap:0.75rem;">
                    <div>
                        <span style="font-size:0.72rem; font-weight:800; color:#6EE7B7; background:rgba(16,185,129,0.18); border:1px solid rgba(52,211,153,0.35); padding:2px 8px; border-radius:5px;"><?= htmlspecialchars($fes10['badge']) ?></span>
                        <h4 style="font-family:var(--font-display); margin:6px 0 3px; font-size:1.25rem; color:#FFFFFF; font-weight:800;">$<?= number_format($fes10['precio_unit'], 0, '', '.') ?> <span style="font-size:0.78rem; font-weight:500; color:#94A3B8;">+ IVA / firma</span></h4>
                        <p style="margin:0; font-size:0.78rem; color:#CBD5E1;"><?= htmlspecialchars($fes10['nombre']) ?> ($<?= number_format($fes10['total'], 0, '', '.') ?> CLP)</p>
                    </div>
                    <button type="button" class="btn-cta" style="background:#059669; color:#FFF !important; border:none; padding:7px 14px; font-size:0.82rem;" onclick="rechargePack('PACK_FES_10')">
                        Probar
                    </button>
                </div>

                <div class="sn-pack-card" style="display:flex; justify-content:space-between; align-items:center; gap:0.75rem;">
                    <div>
                        <span style="font-size:0.72rem; font-weight:800; color:#6EE7B7; background:rgba(16,185,129,0.18); border:1px solid rgba(52,211,153,0.35); padding:2px 8px; border-radius:5px;"><?= htmlspecialchars($fes50['badge']) ?></span>
                        <h4 style="font-family:var(--font-display); margin:6px 0 3px; font-size:1.25rem; color:#FFFFFF; font-weight:800;">$<?= number_format($fes50['precio_unit'], 0, '', '.') ?> <span style="font-size:0.78rem; font-weight:500; color:#94A3B8;">+ IVA / firma</span></h4>
                        <p style="margin:0; font-size:0.78rem; color:#CBD5E1;"><?= htmlspecialchars($fes50['ahorro_desc']) ?> ($<?= number_format($fes50['total'], 0, '', '.') ?> CLP)</p>
                    </div>
                    <button type="button" class="btn-cta sn-btn-ghost" style="padding:7px 14px; font-size:0.82rem;" onclick="rechargePack('PACK_FES_50')">
                        Recargar
                    </button>
                </div>

                <div class="sn-pack-card featured-fes" style="display:flex; justify-content:space-between; align-items:center; gap:0.75rem; position:relative;">
                    <span style="position:absolute; top:-10px; right:14px; background:#10B981; color:#022C22; font-size:0.68rem; font-weight:900; padding:2px 9px; border-radius:999px;"><?= htmlspecialchars($fes200['badge']) ?></span>
                    <div>
                        <span style="font-size:0.74rem; font-weight:800; color:#A7F3D0; background:rgba(16,185,129,0.22); padding:2px 8px; border-radius:5px;"><?= htmlspecialchars($fes200['nombre']) ?></span>
                        <h4 style="font-family:var(--font-display); margin:6px 0 3px; font-size:1.25rem; color:#FFFFFF; font-weight:800;">$<?= number_format($fes200['precio_unit'], 0, '', '.') ?> <span style="font-size:0.78rem; font-weight:500; color:#94A3B8;">+ IVA / firma</span></h4>
                        <p style="margin:0; font-size:0.78rem; color:#CBD5E1;"><?= htmlspecialchars($fes200['ahorro_desc']) ?> ($<?= number_format($fes200['total'], 0, '', '.') ?> CLP)</p>
                    </div>
                    <button type="button" class="btn-cta btn-gold" style="padding:7px 14px; font-size:0.82rem;" onclick="rechargePack('PACK_FES_200')">
                        Recargar
                    </button>
                </div>

                <div class="sn-pack-card" style="display:flex; justify-content:space-between; align-items:center; gap:0.75rem;">
                    <div>
                        <span style="font-size:0.72rem; font-weight:800; color:#6EE7B7; background:rgba(16,185,129,0.18); border:1px solid rgba(52,211,153,0.35); padding:2px 8px; border-radius:5px;"><?= htmlspecialchars($fes500['badge']) ?></span>
                        <h4 style="font-family:var(--font-display); margin:6px 0 3px; font-size:1.25rem; color:#FFFFFF; font-weight:800;">$<?= number_format($fes500['precio_unit'], 0, '', '.') ?> <span style="font-size:0.78rem; font-weight:500; color:#94A3B8;">+ IVA / firma</span></h4>
                        <p style="margin:0; font-size:0.78rem; color:#CBD5E1;"><?= htmlspecialchars($fes500['ahorro_desc']) ?> ($<?= number_format($fes500['total'], 0, '', '.') ?> CLP)</p>
                    </div>
                    <button type="button" class="btn-cta sn-btn-ghost" style="padding:7px 14px; font-size:0.82rem;" onclick="rechargePack('PACK_FES_500')">
                        Recargar
                    </button>
                </div>
            </div>

            <!-- GRILLA PACKS FEA -->
            <div id="gridPacksFEA" style="display: none; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 1rem;">
                <div class="sn-pack-card" style="display:flex; justify-content:space-between; align-items:center; gap:0.75rem;">
                    <div>
                        <span style="font-size:0.72rem; font-weight:800; color:#BAE6FD; background:rgba(56,189,248,0.18); border:1px solid rgba(125,211,252,0.4); padding:2px 8px; border-radius:5px;"><?= htmlspecialchars($fea10['badge']) ?></span>
                        <h4 style="font-family:var(--font-display); margin:6px 0 3px; font-size:1.25rem; color:#FFFFFF; font-weight:800;">$<?= number_format($fea10['precio_unit'], 0, '', '.') ?> <span style="font-size:0.78rem; font-weight:500; color:#94A3B8;">+ IVA / firma</span></h4>
                        <p style="margin:0; font-size:0.78rem; color:#CBD5E1;"><?= htmlspecialchars($fea10['nombre']) ?> ($<?= number_format($fea10['total'], 0, '', '.') ?> CLP)</p>
                    </div>
                    <button type="button" class="btn-cta" style="background:#0284C7; color:#FFF !important; border:none; padding:7px 14px; font-size:0.82rem;" onclick="rechargePack('PACK_FEA_10')">
                        Probar
                    </button>
                </div>

                <div class="sn-pack-card" style="display:flex; justify-content:space-between; align-items:center; gap:0.75rem;">
                    <div>
                        <span style="font-size:0.72rem; font-weight:800; color:#BAE6FD; background:rgba(56,189,248,0.18); border:1px solid rgba(125,211,252,0.4); padding:2px 8px; border-radius:5px;"><?= htmlspecialchars($fea50['badge']) ?></span>
                        <h4 style="font-family:var(--font-display); margin:6px 0 3px; font-size:1.25rem; color:#FFFFFF; font-weight:800;">$<?= number_format($fea50['precio_unit'], 0, '', '.') ?> <span style="font-size:0.78rem; font-weight:500; color:#94A3B8;">+ IVA / firma</span></h4>
                        <p style="margin:0; font-size:0.78rem; color:#CBD5E1;"><?= htmlspecialchars($fea50['ahorro_desc']) ?> ($<?= number_format($fea50['total'], 0, '', '.') ?> CLP)</p>
                    </div>
                    <button type="button" class="btn-cta sn-btn-ghost" style="padding:7px 14px; font-size:0.82rem;" onclick="rechargePack('PACK_FEA_50')">
                        Recargar
                    </button>
                </div>

                <div class="sn-pack-card featured-fea" style="display:flex; justify-content:space-between; align-items:center; gap:0.75rem; position:relative;">
                    <span style="position:absolute; top:-10px; right:14px; background:#38BDF8; color:#030816; font-size:0.68rem; font-weight:900; padding:2px 9px; border-radius:999px;"><?= htmlspecialchars($fea200['badge']) ?></span>
                    <div>
                        <span style="font-size:0.74rem; font-weight:800; color:#BAE6FD; background:rgba(56,189,248,0.22); padding:2px 8px; border-radius:5px;"><?= htmlspecialchars($fea200['nombre']) ?></span>
                        <h4 style="font-family:var(--font-display); margin:6px 0 3px; font-size:1.25rem; color:#FFFFFF; font-weight:800;">$<?= number_format($fea200['precio_unit'], 0, '', '.') ?> <span style="font-size:0.78rem; font-weight:500; color:#94A3B8;">+ IVA / firma</span></h4>
                        <p style="margin:0; font-size:0.78rem; color:#CBD5E1;"><?= htmlspecialchars($fea200['ahorro_desc']) ?> ($<?= number_format($fea200['total'], 0, '', '.') ?> CLP)</p>
                    </div>
                    <button type="button" class="btn-cta btn-gold" style="padding:7px 14px; font-size:0.82rem;" onclick="rechargePack('PACK_FEA_200')">
                        Recargar
                    </button>
                </div>

                <div class="sn-pack-card" style="display:flex; justify-content:space-between; align-items:center; gap:0.75rem;">
                    <div>
                        <span style="font-size:0.72rem; font-weight:800; color:#BAE6FD; background:rgba(56,189,248,0.18); border:1px solid rgba(125,211,252,0.4); padding:2px 8px; border-radius:5px;"><?= htmlspecialchars($fea500['badge']) ?></span>
                        <h4 style="font-family:var(--font-display); margin:6px 0 3px; font-size:1.25rem; color:#FFFFFF; font-weight:800;">$<?= number_format($fea500['precio_unit'], 0, '', '.') ?> <span style="font-size:0.78rem; font-weight:500; color:#94A3B8;">+ IVA / firma</span></h4>
                        <p style="margin:0; font-size:0.78rem; color:#CBD5E1;"><?= htmlspecialchars($fea500['ahorro_desc']) ?> ($<?= number_format($fea500['total'], 0, '', '.') ?> CLP)</p>
                    </div>
                    <button type="button" class="btn-cta sn-btn-ghost" style="padding:7px 14px; font-size:0.82rem;" onclick="rechargePack('PACK_FEA_500')">
                        Recargar
                    </button>
                </div>
            </div>
        </div>

        <!-- Navegación por Pestañas Corporativas B2B -->
        <div class="sn-b2b-tabs-bar">
            <button type="button" class="tab-btn-b2b active" onclick="switchB2BTab('emision', this)">
                <i class="fas fa-file-excel"></i> 1. Smart Bulk & Emisión
            </button>
            <button type="button" class="tab-btn-b2b" onclick="switchB2BTab('plantillas', this)">
                <i class="fas fa-layer-group"></i> 2. Mis Plantillas Propias
            </button>
            <button type="button" class="tab-btn-b2b" onclick="switchB2BTab('expediente', this)">
                <i class="fas fa-folder-open"></i> 3. Expediente del Trabajador
            </button>
            <button type="button" class="tab-btn-b2b" onclick="switchB2BTab('whatsapp', this)">
                <i class="fab fa-whatsapp"></i> 4. WhatsApp Oficial
            </button>
        </div>

        <!-- PESTAÑA 1: SMART BULK & EMISIÓN -->
        <div id="pane_emision" class="b2b-tab-pane active">

            <!-- Selector de Modo de Emisión: Planilla vs PDF Único -->
            <div style="background:rgba(8,17,38,0.92); border:1px solid rgba(255,255,255,0.16); border-radius:14px; padding:0.4rem; margin-bottom:1.5rem; display:flex; flex-wrap:wrap; gap:0.45rem; max-width:680px;">
                <button type="button" id="btnModeSpreadsheet" class="tab-btn-b2b active" style="flex:1; justify-content:center; padding:10px 14px; font-size:0.9rem;" onclick="switchEmisionMode('spreadsheet')">
                    <i class="fas fa-file-excel"></i> Opción A: Contratos con Variables (Planilla Excel)
                </button>
                <button type="button" id="btnModeBroadcast" class="tab-btn-b2b" style="flex:1; justify-content:center; padding:10px 14px; font-size:0.9rem;" onclick="switchEmisionMode('broadcast')">
                    <i class="fas fa-bullhorn"></i> Opción B: Difusión Masiva de PDF Único
                </button>
            </div>

            <!-- CONTENEDOR MODO A: PLANILLA DINÁMICA -->
            <div id="modeSpreadsheetWrap">
                <!-- Barra Superior de Selección de Plantilla y Tipo de Certificación (Dual FES vs FEA) -->
                <div class="sn-vault-card" style="padding:1.4rem 1.65rem; margin-bottom:1.5rem; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:1.15rem;">
                    <div style="flex:1; min-width:280px;">
                        <label style="display:block; font-size:0.88rem; font-weight:800; color:#FFFFFF; margin-bottom:6px;">
                            <i class="fas fa-file-signature" style="color:#38BDF8;"></i> 1. Selecciona la Plantilla para Emisión Masiva:
                        </label>
                        <select id="selectBatchTemplate" class="form-control" style="width:100%; padding:10px 14px; font-size:0.92rem; font-weight:700;" onchange="handleBatchTemplateChange()">
                            <optgroup label="📋 Gestión Laboral &amp; RRHH B2B (Código del Trabajo)">
                                <option value="contrato-individual-trabajo" data-type="official" selected>Contrato Individual de Trabajo (Ley 40 Horas N° 21.561)</option>
                                <option value="anexo-modificacion-contrato" data-type="official">Anexo de Modificación de Contrato (Art. 11 CdT)</option>
                                <option value="pacto-horas-extraordinarias" data-type="official">Pacto Trimestral de Horas Extraordinarias (Art. 32 CdT)</option>
                                <option value="comprobante-feriado-legal" data-type="official">Comprobante de Feriado Legal / Vacaciones (Art. 67 CdT)</option>
                                <option value="carta-amonestacion-laboral" data-type="official">Carta de Amonestación Laboral (Art. 154 CdT)</option>
                                <option value="anexo-teletrabajo-ley-21220" data-type="official">Anexo de Teletrabajo / Trabajo a Distancia (Ley N° 21.220)</option>
                                <option value="constancia-odi-riesgos-ds44" data-type="official">Constancia de Obligación de Informar Riesgos (ODI / DS N° 44)</option>
                                <option value="acta-entrega-activos-ti" data-type="official">Acta de Entrega de Activos y Equipamiento TI</option>
                                <option value="consentimiento-datos-personales" data-type="official">Consentimiento Datos Personales y Biometría (Ley 21.719)</option>
                                <option value="finiquito-laboral-mutuo-acuerdo" data-type="official">Finiquito Laboral por Mutuo Acuerdo (Código del Trabajo)</option>
                            </optgroup>
                            <optgroup label="⚖️ Cumplimiento, Comercial &amp; Inmobiliario">
                                <option value="prestacion-servicios-honorarios" data-type="official">Contrato de Prestación de Servicios Profesionales / Honorarios</option>
                                <option value="acuerdo-confidencialidad-nda" data-type="official">Acuerdo de Confidencialidad y No Divulgación (NDA)</option>
                                <option value="acuerdo-sla-dpa" data-type="official">Acuerdo de Nivel de Servicio (SLA) y Protección de Datos (DPA)</option>
                                <option value="declaracion-conflicto-intereses-compliance" data-type="official">Declaración de Conflicto de Intereses y Compliance (Ley 21.595)</option>
                                <option value="compraventa-bienes-muebles" data-type="official">Compraventa / Suministro de Bienes Muebles B2B</option>
                                <option value="orden-compra-aceptacion-comercial" data-type="official">Orden de Compra y Aceptación de Propuesta Comercial</option>
                                <option value="contrato-arriendo-ley-21461" data-type="official">Contrato de Arriendo Residencial</option>
                                <option value="promesa-compraventa-inmueble" data-type="official">Promesa de Compraventa de Inmueble</option>
                                <option value="acta-entrega-llaves-e-inventario" data-type="official">Acta de Entrega de Inmueble e Inventario</option>
                                <option value="reconocimiento-deuda-pagare-privado" data-type="official">Reconocimiento de Deuda y Compromiso de Pago</option>
                                <option value="autorizacion-domicilio-tributario-sii" data-type="official">Autorización de Domicilio Tributario (SII)</option>
                                <option value="salvoconducto-mudanza" data-type="official">Declaración Jurada de Traslado de Enseres (Mudanza)</option>
                                <option value="poder-especial-privado" data-type="official">Poder Especial y Delegación de Facultades</option>
                                <option value="declaracion-jurada-residencia" data-type="official">Declaración Jurada Simple de Residencia</option>
                                <option value="declaracion-jurada-ingresos-informales" data-type="official">Declaración Jurada de Ingresos (Independientes)</option>
                            </optgroup>
                            <optgroup label="🏢 Mis Plantillas Propias Personalizadas" id="optgroupCustomTemplates">
                                <option value="" disabled>Cargando plantillas propias...</option>
                            </optgroup>
                        </select>
                    </div>

                    <!-- Selector de Certificación Legal (FES vs FEA) -->
                    <div style="min-width:260px;">
                        <label style="display:block; font-size:0.88rem; font-weight:800; color:#FFFFFF; margin-bottom:6px;">
                            <i class="fas fa-shield-alt" style="color:#34D399;"></i> 2. Tipo de Firma y Certificación:
                        </label>
                        <div style="display:flex; background:#040B1A; padding:4px; border-radius:10px; gap:4px; border:1px solid rgba(148,163,184,0.32);">
                            <button type="button" id="btnBatchCertFes" onclick="selectBatchCertType('FES')" style="flex:1; padding:7px 10px; font-size:0.8rem; font-weight:800; border:none; border-radius:7px; cursor:pointer; background:#059669; color:#FFF; transition:all 0.2s;">
                                <i class="fas fa-file-signature"></i> Simple (FES)
                            </button>
                            <button type="button" id="btnBatchCertFea" onclick="selectBatchCertType('FEA')" style="flex:1; padding:7px 10px; font-size:0.8rem; font-weight:800; border:none; border-radius:7px; cursor:pointer; background:transparent; color:#CBD5E1; transition:all 0.2s;">
                                <i class="fas fa-shield-alt"></i> ClaveÚnica (FEA)
                            </button>
                        </div>
                        <div id="batchCertHint" style="font-size:0.76rem; color:#6EE7B7; margin-top:5px; font-weight:700;">
                            🟢 Bolsa FES: <strong id="hintSaldoFes"><?= $serverCompany ? (int)$serverCompany['saldo_firmas_prepago'] : 0 ?></strong> disponibles
                        </div>
                    </div>

                    <div style="display:flex; align-items:flex-end; gap:0.55rem; flex-wrap:wrap;">
                        <button type="button" class="btn-cta sn-btn-ghost" style="padding:9px 14px; font-size:0.84rem;" onclick="downloadSampleCsv()">
                            <i class="fas fa-download" style="color:#7DD3FC;"></i> Planilla (.csv)
                        </button>
                        <a href="javascript:void(0)" onclick="openTemplateWizardPreview()" class="btn-cta sn-btn-ghost" style="padding:9px 14px; font-size:0.84rem; text-decoration:none;" title="Ver estructura y redacción de la plantilla">
                            <i class="fas fa-eye" style="color:#38BDF8;"></i> Ver Plantilla
                        </a>
                        <button type="button" class="btn-cta btn-gold" id="btnCloneBatchTemplate" style="padding:9px 15px; font-size:0.84rem;" onclick="cloneAndEditSelectedTemplate()" title="Clonar esta plantilla oficial, personalizar sus cláusulas y guardarla como propia">
                            <i class="fas fa-copy"></i> Clonar y Editar como Plantilla de mi Empresa
                        </button>
                    </div>
                </div>

                <!-- Zona de Carga Masiva Drag-and-Drop -->
                <div class="upload-dropzone" id="dropzone" onclick="document.getElementById('excelFileInput').click()">
                    <input type="file" id="excelFileInput" accept=".csv, .txt, .xlsx" style="display: none;" onchange="handleExcelUpload(event)">
                    <div style="width:68px; height:68px; border-radius:18px; background:rgba(16,185,129,0.18); border:1px solid rgba(52,211,153,0.45); display:flex; align-items:center; justify-content:center; margin:0 auto 1.1rem; color:#34D399; font-size:2rem;">
                        <i class="fas fa-file-excel"></i>
                    </div>
                    <h3 style="font-family: var(--font-display); font-size: 1.4rem; font-weight: 800; color: #FFFFFF; margin: 0 0 0.45rem;">Arrastra tu planilla CSV/Excel o haz clic para cargar</h3>
                    <p style="color: #CBD5E1; font-size: 0.92rem; margin: 0 auto; max-width: 680px; line-height: 1.55;">
                        Formatos admitidos: <code>.csv</code> (separado por coma o punto y coma). Columnas recomendadas: <code>nombre</code>, <code>rut</code>, <code>email</code>, <code>telefono</code>, <code>cargo</code>, <code>sueldo</code>.
                    </p>
                    <div style="margin-top: 1.65rem; display: flex; justify-content: center; gap: 0.9rem; flex-wrap: wrap;">
                        <button type="button" class="btn-cta sn-btn-ghost" style="padding:10px 18px; font-size:0.88rem;" onclick="event.stopPropagation(); downloadSampleCsv();">
                            <i class="fas fa-download" style="color:#7DD3FC;"></i> Descargar Planilla Modelo (.csv)
                        </button>
                        <button type="button" class="btn-cta btn-gold" style="padding:10px 20px; font-size:0.88rem;" onclick="event.stopPropagation(); openSimulationModal();">
                            <i class="fas fa-flask"></i> Simular Emisión Piloto (Prueba Sin Consumo)
                        </button>
                    </div>
                </div>
            </div>

            <!-- CONTENEDOR MODO B: DIFUSIÓN Y FIRMA MASIVA DE PDF ÚNICO -->
            <div id="modeBroadcastWrap" style="display: none;">
                <div class="sn-vault-card" style="padding:1.75rem; margin-bottom:1.5rem;">
                    <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:1.35rem; flex-wrap:wrap; gap:1rem;">
                        <div>
                            <h3 style="font-family:var(--font-display); font-size:1.3rem; font-weight:800; color:#FFFFFF; margin:0;">
                                <i class="fas fa-bullhorn" style="color:#38BDF8;"></i> Difusión y Acuse de Recibo Masivo de PDF Único
                            </h3>
                            <p style="color:#CBD5E1; font-size:0.9rem; margin:5px 0 0;">
                                Sube un documento común (Reglamento Interno, Protocolo Ley Karin, Entrega de EPP) y despáchalo a toda tu nómina con archivo automático en cada Expediente Digital.
                            </p>
                        </div>
                        <span class="sn-pill-sky">
                            <i class="fas fa-balance-scale"></i> Plena Validez Ley N° 19.799
                        </span>
                    </div>

                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(280px, 1fr)); gap:1.25rem; margin-bottom:1.5rem;">
                        <div>
                            <label style="display:block; font-size:0.86rem; font-weight:700; color:#E2E8F0; margin-bottom:6px;">
                                Título del Documento Corporativo:
                            </label>
                            <input type="text" id="broadcastDocTitle" class="form-control" placeholder="Ej: Reglamento Interno de Orden, Higiene y Seguridad 2026" style="width:100%; padding:10px 14px; font-size:0.92rem;" value="Reglamento Interno de Orden, Higiene y Seguridad">
                        </div>
                        <div>
                            <label style="display:block; font-size:0.86rem; font-weight:700; color:#E2E8F0; margin-bottom:6px;">
                                Tipo / Categoría de Documento:
                            </label>
                            <select id="broadcastDocCategory" class="form-control" style="width:100%; padding:10px 14px; font-size:0.92rem;">
                                <option value="REGLAMENTO_INTERNO" selected>Reglamento Interno (RIOHS - Código del Trabajo)</option>
                                <option value="LEY_KARIN">Protocolo de Acoso y Violencia (Ley Karin N° 21.643)</option>
                                <option value="EPP">Entrega de Equipos de Protección Personal (EPP)</option>
                                <option value="POLITICA_INTERNA">Política de Seguridad de la Información / Privacidad</option>
                                <option value="COMUNICADO_OFICIAL">Circular / Comunicado General de Empresa</option>
                            </select>
                        </div>
                        <div>
                            <label style="display:block; font-size:0.86rem; font-weight:700; color:#E2E8F0; margin-bottom:6px;">
                                Tipo de Firma y Certificación:
                            </label>
                            <div style="display:flex; background:#040B1A; padding:4px; border-radius:10px; gap:4px; border:1px solid rgba(148,163,184,0.32);">
                                <button type="button" id="btnBroadcastCertFes" onclick="selectBroadcastCertType('FES')" style="flex:1; padding:7px 10px; font-size:0.8rem; font-weight:800; border:none; border-radius:7px; cursor:pointer; background:#059669; color:#FFF; transition:all 0.2s;">
                                    <i class="fas fa-file-signature"></i> Simple (FES)
                                </button>
                                <button type="button" id="btnBroadcastCertFea" onclick="selectBroadcastCertType('FEA')" style="flex:1; padding:7px 10px; font-size:0.8rem; font-weight:800; border:none; border-radius:7px; cursor:pointer; background:transparent; color:#CBD5E1; transition:all 0.2s;">
                                    <i class="fas fa-shield-alt"></i> ClaveÚnica (FEA)
                                </button>
                            </div>
                            <div id="broadcastCertHint" style="font-size:0.76rem; color:#6EE7B7; margin-top:5px; font-weight:700;">
                                🟢 Bolsa FES: <strong id="hintBroadcastSaldoFes">0</strong> disponibles
                            </div>
                        </div>
                    </div>

                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:1.5rem;" class="broadcast-dual-grid">
                        <!-- Columna 1: Subida de PDF Único -->
                        <div style="border:2px dashed rgba(125,211,252,0.5); background:rgba(4,10,24,0.8); border-radius:16px; padding:1.75rem; text-align:center; cursor:pointer; transition:all 0.2s;" onclick="document.getElementById('broadcastPdfInput').click()">
                            <input type="file" id="broadcastPdfInput" accept=".pdf" style="display:none;" onchange="handleBroadcastPdfUpload(event)">
                            <i class="fas fa-file-pdf fa-3x" style="color:#38BDF8; margin-bottom:0.85rem;"></i>
                            <h4 style="font-family:var(--font-display); font-size:1.1rem; font-weight:800; color:#FFFFFF; margin:0 0 5px;" id="broadcastPdfNameText">
                                Haz clic o arrastra el archivo PDF Único
                            </h4>
                            <p style="color:#CBD5E1; font-size:0.84rem; margin:0;" id="broadcastPdfInfoText">
                                Archivo PDF estándar sin contraseña (máx. 15 MB). El contenido legal es responsabilidad del emisor; SinNotario certifica integridad SHA-256 y firmas.
                            </p>
                        </div>

                        <!-- Columna 2: Subida de Nómina de Trabajadores -->
                        <div style="border:2px dashed rgba(52,211,153,0.5); background:rgba(4,10,24,0.8); border-radius:16px; padding:1.75rem; text-align:center; cursor:pointer; transition:all 0.2s;" onclick="document.getElementById('broadcastCsvInput').click()">
                            <input type="file" id="broadcastCsvInput" accept=".csv, .txt, .xlsx" style="display:none;" onchange="handleBroadcastCsvUpload(event)">
                            <i class="fas fa-users fa-3x" style="color:#34D399; margin-bottom:0.85rem;"></i>
                            <h4 style="font-family:var(--font-display); font-size:1.1rem; font-weight:800; color:#FFFFFF; margin:0 0 5px;" id="broadcastCsvNameText">
                                Carga la Nómina de Trabajadores (.csv)
                            </h4>
                            <p style="color:#CBD5E1; font-size:0.84rem; margin:0;" id="broadcastCsvInfoText">
                                Columnas: <code>nombre, rut, email, telefono, cargo</code>
                            </p>
                            <div style="margin-top:0.9rem; display:flex; justify-content:center; gap:0.5rem; flex-wrap:wrap;">
                                <button type="button" class="btn-cta sn-btn-ghost" style="padding:5px 12px; font-size:0.78rem;" onclick="event.stopPropagation(); downloadBroadcastSampleCsv();">
                                    <i class="fas fa-download" style="color:#34D399;"></i> Descargar Planilla Nómina (.csv)
                                </button>
                                <button type="button" class="btn-cta sn-btn-ghost" style="padding:5px 12px; font-size:0.78rem;" onclick="event.stopPropagation(); loadBroadcastSampleData();">
                                    <i class="fas fa-magic" style="color:#38BDF8;"></i> Cargar Muestra (4)
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Resumen Previo de Convocatoria -->
                    <div id="broadcastPreviewWrap" style="display:none; margin-top:1.5rem; padding-top:1.35rem; border-top:1px solid rgba(186,230,253,0.18);">
                        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:1rem; margin-bottom:1rem;">
                            <div>
                                <span style="font-family:var(--font-display); font-weight:800; color:#FFFFFF; font-size:1.05rem;" id="broadcastTotalWorkersHeader">0 Colaboradores Listos</span>
                                <span style="font-size:0.82rem; color:#94A3B8; margin-left:8px;" id="broadcastPdfHashPreview">Hash: -</span>
                            </div>
                            <div>
                                <button type="button" class="btn-cta btn-gold" id="btnEmitBroadcast" onclick="submitBroadcastBatch()" style="padding:10px 20px; font-size:0.95rem;">
                                    <i class="fas fa-paper-plane"></i> Emitir, Difundir y Notificar por WhatsApp
                                </button>
                            </div>
                        </div>
                        <div style="max-height:240px; overflow-y:auto; border:1px solid rgba(186,230,253,0.2); border-radius:12px; background:rgba(4,10,24,0.75);">
                            <table style="width:100%; border-collapse:collapse; font-size:0.86rem;">
                                <thead>
                                    <tr style="position:sticky; top:0; z-index:5;">
                                        <th style="padding:8px 12px; text-align:left;">#</th>
                                        <th style="padding:8px 12px; text-align:left;">Nombre</th>
                                        <th style="padding:8px 12px; text-align:left;">RUT</th>
                                        <th style="padding:8px 12px; text-align:left;">Email</th>
                                        <th style="padding:8px 12px; text-align:left;">WhatsApp</th>
                                        <th style="padding:8px 12px; text-align:left;">Cargo</th>
                                    </tr>
                                </thead>
                                <tbody id="broadcastWorkersTbody">
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tabla de Mapeo y Validación Previa -->
            <div id="parsedWrap" class="parsed-table-wrap">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.25rem; flex-wrap: wrap; gap: 1rem;">
                    <div>
                        <h3 style="font-family: var(--font-display); font-size: 1.25rem; font-weight: 800; color: #FFFFFF; margin:0;">
                            Lote Procesado: <span style="color:#7DD3FC;" id="batchTitleHeader">Nómina de Contratos</span>
                        </h3>
                        <div style="display: flex; gap: 10px; margin-top: 8px; flex-wrap: wrap;">
                            <span class="metric-pill metric-valid" id="validCountPill"><i class="fas fa-check-circle"></i> 0 Válidos</span>
                            <span class="metric-pill metric-invalid" id="invalidCountPill"><i class="fas fa-exclamation-triangle"></i> 0 Inválidos</span>
                            <span style="font-size: 0.86rem; color: #CBD5E1; align-self: center;" id="totalRecordsText">Total: 0 registros</span>
                        </div>
                    </div>
                    <div style="display: flex; gap: 0.75rem; flex-wrap: wrap;">
                        <button class="btn-cta sn-btn-ghost" style="padding:9px 16px; font-size:0.86rem;" id="btnExportDt" onclick="exportCurrentBatchDt()" disabled>
                            <i class="fas fa-file-export" style="color:#7DD3FC;"></i> Exportar Libro DT (Ley 21.327)
                        </button>
                        <button class="btn-cta btn-gold" style="padding:9px 18px; font-size:0.9rem;" id="btnSignBatch" onclick="signBatchConfirm()">
                            <i class="fas fa-signature"></i> Firmar Lote con 1 Clic
                        </button>
                    </div>
                </div>

                <div style="overflow-x: auto; max-height: 420px; border: 1px solid rgba(186,230,253,0.2); border-radius: 12px; background: rgba(4,10,24,0.75);">
                    <table style="width: 100%; border-collapse: collapse; font-size: 0.88rem;">
                        <thead>
                            <tr style="text-align:left; position: sticky; top:0; z-index: 10;">
                                <th style="padding:0.8rem;">#</th>
                                <th style="padding:0.8rem;">Nombre Colaborador</th>
                                <th style="padding:0.8rem;">RUT</th>
                                <th style="padding:0.8rem;">Correo</th>
                                <th style="padding:0.8rem;">Teléfono / WhatsApp</th>
                                <th style="padding:0.8rem;">Cargo</th>
                                <th style="padding:0.8rem;">Sueldo</th>
                                <th style="padding:0.8rem; text-align:center;">Estado / Validación</th>
                            </tr>
                        </thead>
                        <tbody id="parsedTableBody">
                            <!-- Inyectado dinámicamente -->
                        </tbody>
                    </table>
                </div>

                <div style="margin-top: 1.25rem; padding-top: 1rem; border-top: 1px solid rgba(186,230,253,0.18); display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.75rem; font-size: 0.85rem; color: #CBD5E1;">
                    <div>
                        <i class="fas fa-shield-alt" style="color: #34D399;"></i> Certificación criptográfica con hash SHA-256 e integración con la Dirección del Trabajo.
                    </div>
                    <div id="batchStatusFooter" style="color:#BAE6FD; font-weight:600;">Estado: Listo para emisión</div>
                </div>
            </div>

            <!-- Historial de Lotes Emitidos -->
            <div class="history-card">
                <h3 style="font-family: var(--font-display); font-size: 1.2rem; font-weight: 800; color: #FFFFFF; margin: 0 0 1.1rem;">
                    <i class="fas fa-history" style="color:#38BDF8;"></i> Historial de Lotes y Contratos Masivos
                </h3>
                <div style="overflow-x: auto; border: 1px solid rgba(186,230,253,0.18); border-radius: 12px; background: rgba(4,10,24,0.7);">
                    <table style="width: 100%; border-collapse: collapse; font-size: 0.88rem;">
                        <thead>
                            <tr style="text-align:left;">
                                <th style="padding:0.8rem;">ID Lote</th>
                                <th style="padding:0.8rem;">Título</th>
                                <th style="padding:0.8rem;">Fecha Creación</th>
                                <th style="padding:0.8rem;">Registros</th>
                                <th style="padding:0.8rem;">Estado</th>
                                <th style="padding:0.8rem; text-align:right;">Acciones</th>
                            </tr>
                        </thead>
                        <tbody id="batchesHistoryBody">
                            <tr><td colspan="6" style="padding: 1.75rem; text-align: center; color: #94A3B8;">Cargando historial de lotes...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- PESTAÑA 2: PLANTILLAS PROPIAS DE LA EMPRESA -->
        <div id="pane_plantillas" class="b2b-tab-pane">
            <div class="sn-vault-card" style="padding:1.75rem; margin-bottom:1.5rem;">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1.35rem; flex-wrap:wrap; gap:1rem;">
                    <div>
                        <h3 style="font-family:var(--font-display); font-size:1.3rem; font-weight:800; color:#FFFFFF; margin:0;">
                            <i class="fas fa-layer-group" style="color:#38BDF8;"></i> Diseña y Carga tus Propios Contratos
                        </h3>
                        <p style="color:#CBD5E1; font-size:0.9rem; margin:5px 0 0;">
                            Pega el texto legal de tu empresa y utiliza variables entre dobles llaves como <code>{{NOMBRE}}</code>, <code>{{RUT}}</code>, <code>{{CARGO}}</code>, <code>{{SUELDO}}</code>.
                        </p>
                    </div>
                    <button type="button" class="btn-cta btn-gold" style="padding:10px 18px; font-size:0.9rem;" onclick="openTemplateEditor()">
                        <i class="fas fa-plus"></i> Crear Nueva Plantilla Propia
                    </button>
                </div>

                <div id="companyTemplatesList" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(300px, 1fr)); gap:1.1rem;">
                    <div style="padding:2rem; text-align:center; color:#94A3B8; grid-column:1/-1;">Cargando plantillas de la empresa...</div>
                </div>
            </div>
        </div>

        <!-- PESTAÑA 3: EXPEDIENTE DIGITAL DEL TRABAJADOR -->
        <div id="pane_expediente" class="b2b-tab-pane">
            <div class="sn-vault-card" style="padding:1.75rem;">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1.35rem; flex-wrap:wrap; gap:1rem;">
                    <div>
                        <h3 style="font-family:var(--font-display); font-size:1.3rem; font-weight:800; color:#FFFFFF; margin:0;">
                            <i class="fas fa-folder-open" style="color:#38BDF8;"></i> Carpetas Digitales por Colaborador
                        </h3>
                        <p style="color:#CBD5E1; font-size:0.9rem; margin:5px 0 0;">
                            Historial centralizado de contratos primitivos, anexos de 40 Horas, comprobantes y finiquitos bajo custodia certificada.
                        </p>
                    </div>
                    <input type="text" id="workerSearchInput" placeholder="Buscar por nombre o RUT..." style="padding:10px 14px; font-size:0.88rem; width:270px;" oninput="filterWorkerFolders()">
                </div>

                <div style="overflow-x: auto; border: 1px solid rgba(186,230,253,0.18); border-radius: 12px; background: rgba(4,10,24,0.7);">
                    <table style="width: 100%; border-collapse: collapse; font-size: 0.88rem;">
                        <thead>
                            <tr style="text-align:left;">
                                <th style="padding:0.8rem;">Colaborador</th>
                                <th style="padding:0.8rem;">RUT</th>
                                <th style="padding:0.8rem;">Cargo Actual</th>
                                <th style="padding:0.8rem;">Documentos</th>
                                <th style="padding:0.8rem;">Estado</th>
                                <th style="padding:0.8rem; text-align:right;">Acción</th>
                            </tr>
                        </thead>
                        <tbody id="workerFoldersTableBody">
                            <tr><td colspan="6" style="padding: 1.75rem; text-align: center; color: #94A3B8;">Cargando expedientes de colaboradores...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- PESTAÑA 4: WHATSAPP OFICIAL DEDICADO -->
        <div id="pane_whatsapp" class="b2b-tab-pane">
            <div class="sn-vault-card" style="padding:2.15rem; max-width:900px; margin:0 auto;">
                <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:1.5rem; flex-wrap:wrap; gap:1rem;">
                    <div style="display:flex; align-items:center; gap:1rem;">
                        <div style="width:56px; height:56px; border-radius:16px; background:rgba(16,185,129,0.18); border:1px solid rgba(52,211,153,0.45); color:#34D399; display:flex; align-items:center; justify-content:center; font-size:1.85rem;">
                            <i class="fab fa-whatsapp"></i>
                        </div>
                        <div>
                            <h3 style="font-family:var(--font-display); font-size:1.35rem; font-weight:800; color:#FFFFFF; margin:0;">WhatsApp Oficial de tu Propia Empresa</h3>
                            <p style="color:#CBD5E1; font-size:0.9rem; margin:4px 0 0;">
                                Conecta el número corporativo de tu empresa escaneando el código QR. Modelo $0 costo de plantillas Meta.
                            </p>
                        </div>
                    </div>
                    <div id="waStatusBadgeHeader">
                        <span style="background:rgba(245,158,11,0.18); color:#FDE68A; border:1px solid rgba(251,191,36,0.45); font-weight:800; font-size:0.82rem; padding:6px 14px; border-radius:999px; display:inline-flex; align-items:center; gap:6px;">
                            <i class="fas fa-circle-notch fa-spin"></i> Verificando conexión...
                        </span>
                    </div>
                </div>

                <!-- Tarjeta Interactiva de Escaneo de QR -->
                <div style="display:grid; grid-template-columns: 1fr 1fr; gap:1.5rem; margin-bottom:1.75rem; background:rgba(4,10,24,0.78); border:1px solid rgba(186,230,253,0.2); border-radius:16px; padding:1.5rem;" id="waQrBoxGrid">
                    <!-- Columna Izquierda: Visualizador QR (Quiet-Zone Blanca sobre IMG QR) -->
                    <div style="display:flex; flex-direction:column; align-items:center; justify-content:center; background:rgba(8,18,40,0.9); border:2px dashed rgba(125,211,252,0.38); border-radius:14px; padding:1.5rem; min-height:280px; text-align:center;">
                        <div id="waQrLoading" style="color:#CBD5E1; font-size:0.88rem;">
                            <i class="fas fa-spinner fa-spin fa-2x" style="color:#38BDF8; margin-bottom:0.75rem;"></i><br>
                            Consultando Gateway WhatsApp...
                        </div>
                        <img id="imgWaQrCode" src="" alt="Código QR WhatsApp" style="display:none; max-width:225px; width:100%; background:#FFFFFF; padding:12px; border-radius:14px; box-shadow:0 12px 32px rgba(0,0,0,0.65); margin-bottom:0.85rem;" />
                        <div id="waConnectedNotice" style="display:none; text-align:center; padding:1rem;">
                            <div style="width:64px; height:64px; border-radius:50%; background:rgba(16,185,129,0.2); border:1px solid rgba(52,211,153,0.5); color:#34D399; font-size:2rem; display:flex; align-items:center; justify-content:center; margin:0 auto 1rem;">
                                <i class="fas fa-check"></i>
                            </div>
                            <h4 style="font-family:var(--font-display); font-weight:800; color:#6EE7B7; margin:0 0 4px;">¡WhatsApp Vinculado y Operativo!</h4>
                            <p style="font-size:0.84rem; color:#CBD5E1; margin:0;" id="waConnectedSubtext">Tu instancia está transmitiendo en vivo.</p>
                        </div>
                        <div style="margin-top:0.5rem; display:flex; gap:0.5rem;" id="waQrActionButtons">
                            <button type="button" class="btn-cta sn-btn-ghost" style="padding:5px 12px; font-size:0.78rem;" onclick="loadCompanyWhatsAppQr()">
                                <i class="fas fa-sync-alt" style="color:#7DD3FC;"></i> Regenerar QR
                            </button>
                            <button type="button" id="btnDisconnectWa" class="btn-cta" style="background:rgba(244,63,94,0.2); color:#FECDD3 !important; border:1px solid rgba(251,113,133,0.45); padding:5px 12px; font-size:0.78rem; display:none;" onclick="disconnectCompanyWhatsApp()">
                                <i class="fas fa-power-off"></i> Desvincular
                            </button>
                        </div>
                    </div>

                    <!-- Columna Derecha: Pasos de Vinculación -->
                    <div style="display:flex; flex-direction:column; justify-content:center;">
                        <h4 style="font-family:var(--font-display); font-size:1.05rem; font-weight:800; color:#FFFFFF; margin:0 0 0.85rem;">
                            <i class="fas fa-qrcode" style="color:#38BDF8;"></i> ¿Cómo vincular tu WhatsApp corporativo?
                        </h4>
                        <ol style="font-size:0.86rem; color:#CBD5E1; padding-left:1.2rem; line-height:1.65; margin:0 0 1.1rem;">
                            <li>Abre <strong>WhatsApp</strong> o <strong>WhatsApp Business</strong> en el teléfono celular de la empresa.</li>
                            <li>Ve a <strong>Menú (o Configuración)</strong> &gt; <strong>Dispositivos vinculados</strong>.</li>
                            <li>Toca <strong>Vincular un dispositivo</strong> y apunta tu cámara al código QR de la izquierda.</li>
                            <li>¡Listo! Los contratos y notificaciones saldrán con el <strong>nombre y logotipo</strong> de tu propia empresa.</li>
                        </ol>
                        <div style="background:rgba(56,189,248,0.12); border-left:4px solid #38BDF8; padding:0.75rem 0.95rem; border-radius:8px; font-size:0.82rem; color:#E0F2FE;">
                            <strong>Ahorro Total:</strong> Sin costos por mensaje ni validaciones engorrosas de Meta. Infraestructura dedicada Evolution API de Keystone Advisors.
                        </div>
                    </div>
                </div>

                <!-- Formulario de Metadatos y Teléfono -->
                <form onsubmit="saveCompanyWhatsApp(event)">
                    <div style="display:grid; grid-template-columns: 1fr 1fr; gap:1rem; margin-bottom:1.25rem;" class="broadcast-dual-grid">
                        <div>
                            <label style="display:block; font-size:0.86rem; font-weight:700; color:#E2E8F0; margin-bottom:5px;">Número de WhatsApp Corporativo</label>
                            <input type="text" id="cfgWaPhone" class="form-control" style="width:100%; padding:10px 14px;" placeholder="+56912345678" value="+56984180479">
                            <small style="color:#94A3B8; display:block; margin-top:4px;">Identificador visible para los trabajadores que reciben los contratos.</small>
                        </div>
                        <div>
                            <label style="display:block; font-size:0.86rem; font-weight:700; color:#E2E8F0; margin-bottom:5px;">Identificador de Instancia Dedicada (Evolution API)</label>
                            <input type="text" id="cfgWaInstance" class="form-control" style="width:100%; padding:10px 14px; font-family:monospace; opacity:0.85;" placeholder="sn-empresa-instance" readonly>
                            <small style="color:#94A3B8; display:block; margin-top:4px;">Instancia aislada asignada a la empresa.</small>
                        </div>
                    </div>

                    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.85rem; border-top:1px solid rgba(186,230,253,0.18); padding-top:1.25rem;">
                        <span id="waStatusBottomLabel" style="font-size:0.85rem; color:#CBD5E1; font-weight:500;">
                            <i class="fas fa-info-circle" style="color:#38BDF8;"></i> Puedes cambiar el número telefónico visible en cualquier momento.
                        </span>
                        <button type="submit" class="btn-cta btn-gold" style="padding:10px 20px; font-size:0.9rem;">
                            <i class="fas fa-save"></i> Guardar Número WhatsApp
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <?php endif; ?>

    </main>

    <?php if (!$isGuest): ?>
    <!-- Modal de Configuración de Empresa y Plan -->
    <div id="companyModal" class="sn-modal-backdrop" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; z-index:9999; align-items:center; justify-content:center; padding:1rem;">
        <div class="sn-modal-vault" style="max-width:600px; width:94%; padding:2rem; max-height:92vh; overflow-y:auto;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1.35rem;">
                <h3 style="font-family:var(--font-display); font-weight:800; color:#FFFFFF; margin:0; font-size:1.3rem;">Configuración de Empresa &amp; Representante Legal</h3>
                <button type="button" style="background:none; border:none; font-size:1.6rem; cursor:pointer; color:#CBD5E1;" onclick="closeCompanyModal()">&times;</button>
            </div>
            
            <!-- Resumen de Cuenta Prepago (Sin Planes Mensuales ni UF) -->
            <div style="background:rgba(4,10,24,0.85); border:1px solid rgba(186,230,253,0.22); border-radius:12px; padding:1rem 1.15rem; margin-bottom:1.5rem;">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                    <span style="font-weight:700; color:#E2E8F0; font-size:0.9rem;">Modalidad de Operación B2B:</span>
                    <span style="background:rgba(16,185,129,0.18); color:#6EE7B7; border:1px solid rgba(52,211,153,0.4); font-weight:800; font-size:0.76rem; padding:2px 9px; border-radius:999px;" id="modalPlanBadge">CUENTA PREPAGO ACTIVA</span>
                </div>
                <div style="font-size:0.84rem; color:#CBD5E1; display:grid; grid-template-columns:1fr 1fr; gap:8px;">
                    <div>Saldo Simple (FES): <strong style="color:#34D399;" id="modalSaldoFes">0 firmas</strong></div>
                    <div>Saldo Avanzada (FEA): <strong style="color:#38BDF8;" id="modalSaldoFea">0 firmas</strong></div>
                    <div>Firmas Consumidas: <strong style="color:#FFFFFF;" id="modalPlanConsumo">0 firmas</strong></div>
                    <div>Vigencia Créditos: <strong style="color:#6EE7B7;">Sin vencimiento (Sin mensualidad)</strong></div>
                </div>
            </div>

            <form id="companyForm" onsubmit="saveCompanyData(event)">
                <div style="margin-bottom:1rem;">
                    <label style="font-size:0.85rem; font-weight:700; color:#E2E8F0; display:block; margin-bottom:5px;">Razón Social Empresa</label>
                    <input type="text" id="cfgRazonSocial" class="form-control" style="width:100%; padding:9px 12px;" required value="Keystone Advisors SpA">
                </div>
                <div style="display:grid; grid-template-columns:1fr 1fr; gap:1rem; margin-bottom:1rem;">
                    <div>
                        <label style="font-size:0.85rem; font-weight:700; color:#E2E8F0; display:block; margin-bottom:5px;">RUT Empresa</label>
                        <input type="text" id="cfgRutEmpresa" class="form-control" style="width:100%; padding:9px 12px;" required value="78.089.686-8">
                    </div>
                    <div>
                        <label style="font-size:0.85rem; font-weight:700; color:#E2E8F0; display:block; margin-bottom:5px;">Giro Comercial</label>
                        <input type="text" id="cfgGiro" class="form-control" style="width:100%; padding:9px 12px;" value="Servicios Legales y Tecnológicos">
                    </div>
                </div>
                <div style="margin-bottom:1rem;">
                    <label style="font-size:0.85rem; font-weight:700; color:#E2E8F0; display:block; margin-bottom:5px;">Nombre Representante Legal</label>
                    <input type="text" id="cfgRepNombre" class="form-control" style="width:100%; padding:9px 12px;" required value="Maritza Vásquez">
                </div>
                <div style="display:grid; grid-template-columns:1fr 1fr; gap:1rem; margin-bottom:1.5rem;">
                    <div>
                        <label style="font-size:0.85rem; font-weight:700; color:#E2E8F0; display:block; margin-bottom:5px;">RUT Rep. Legal</label>
                        <input type="text" id="cfgRepRut" class="form-control" style="width:100%; padding:9px 12px;" required value="17.297.004-4">
                    </div>
                    <div>
                        <label style="font-size:0.85rem; font-weight:700; color:#E2E8F0; display:block; margin-bottom:5px;">Email Rep. Legal</label>
                        <input type="email" id="cfgRepEmail" class="form-control" style="width:100%; padding:9px 12px;" required value="contacto@sinnotario.cl">
                    </div>
                </div>
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.75rem;">
                    <button type="button" onclick="closeCompanyModal(); openRechargeModal('PACK_FES_50');" style="background:none; border:none; padding:0; font-size:0.85rem; color:#7DD3FC; font-weight:700; text-decoration:underline; cursor:pointer;">
                        <i class="fas fa-shopping-bag"></i> Recargar Bolsa Prepago
                    </button>
                    <div style="display:flex; gap:0.5rem;">
                        <button type="button" class="btn-cta sn-btn-ghost" style="padding:8px 16px;" onclick="closeCompanyModal()">Cancelar</button>
                        <button type="submit" class="btn-cta btn-gold" style="padding:8px 18px;">Guardar Configuración</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal de Creación / Edición de Plantilla Propia con Editor Quill.js -->
    <div id="templateModal" class="sn-modal-backdrop" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; z-index:9999; align-items:center; justify-content:center; padding:1rem;">
        <div class="sn-modal-vault" style="max-width:900px; width:95%; padding:2rem; max-height:92vh; display:flex; flex-direction:column;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem; border-bottom:1px solid rgba(186,230,253,0.18); padding-bottom:0.85rem;">
                <div style="display:flex; align-items:center; gap:0.85rem;">
                    <div style="width:44px; height:44px; border-radius:12px; background:rgba(56,189,248,0.18); border:1px solid rgba(125,211,252,0.4); color:#7DD3FC; display:flex; align-items:center; justify-content:center; font-size:1.25rem;">
                        <i class="fas fa-file-contract"></i>
                    </div>
                    <div>
                        <h3 style="font-family:var(--font-display); font-weight:800; color:#FFFFFF; margin:0; font-size:1.25rem;">Editor Enriquecido de Plantillas Corporativas</h3>
                        <p style="margin:2px 0 0; font-size:0.82rem; color:#CBD5E1;">Personaliza el formato legal sobre hoja contractual y añade variables dinámicas en 1 clic.</p>
                    </div>
                </div>
                <button type="button" style="background:none; border:none; font-size:1.6rem; cursor:pointer; color:#CBD5E1;" onclick="closeTemplateModal()">&times;</button>
            </div>

            <form onsubmit="saveCustomTemplate(event)" style="display:flex; flex-direction:column; overflow-y:auto; padding-right:4px;">
                <input type="hidden" id="tplIdInput" value="">
                
                <div style="display:grid; grid-template-columns: 2fr 1fr; gap:1rem; margin-bottom:1rem;">
                    <div>
                        <label style="display:block; font-size:0.85rem; font-weight:700; color:#E2E8F0; margin-bottom:5px;">Título de la Plantilla</label>
                        <input type="text" id="tplTitleInput" class="form-control" style="width:100%; padding:9px 12px; font-size:0.92rem;" placeholder="Ej. Contrato Faena Minera Antofagasta" required>
                    </div>
                    <div>
                        <label style="display:block; font-size:0.85rem; font-weight:700; color:#E2E8F0; margin-bottom:5px;">Categoría</label>
                        <select id="tplCategorySelect" class="form-control" style="width:100%; padding:9px 12px; font-size:0.92rem;">
                            <option value="laboral">Laboral & RRHH (Contratos y Anexos)</option>
                            <option value="comercial">Comercial & Servicios</option>
                            <option value="arriendo">Inmobiliario & Arriendos</option>
                        </select>
                    </div>
                </div>

                <!-- Barra de Variables en 1 Clic -->
                <div style="background:rgba(4,10,24,0.85); border:1px solid rgba(186,230,253,0.22); border-radius:12px; padding:0.85rem 1rem; margin-bottom:0.85rem;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px; flex-wrap:wrap; gap:6px;">
                        <span style="font-size:0.78rem; font-weight:800; color:#BAE6FD; text-transform:uppercase; letter-spacing:0.06em;">
                            <i class="fas fa-magic" style="color:#38BDF8;"></i> Variables en 1 Clic (haz clic para insertar en el cursor):
                        </span>
                        <span style="font-size:0.74rem; color:#94A3B8;">Se auto-mapean en la planilla Excel</span>
                    </div>
                    <div style="display:flex; flex-wrap:wrap; gap:6px;">
                        <button type="button" class="var-chip" onclick="insertTemplateVariable('NOMBRE')"><i class="fas fa-user"></i> {{NOMBRE}}</button>
                        <button type="button" class="var-chip" onclick="insertTemplateVariable('RUT')"><i class="fas fa-id-card"></i> {{RUT}}</button>
                        <button type="button" class="var-chip" onclick="insertTemplateVariable('EMAIL')"><i class="fas fa-envelope"></i> {{EMAIL}}</button>
                        <button type="button" class="var-chip" onclick="insertTemplateVariable('TELEFONO')"><i class="fas fa-phone"></i> {{TELEFONO}}</button>
                        <button type="button" class="var-chip" onclick="insertTemplateVariable('CARGO')"><i class="fas fa-briefcase"></i> {{CARGO}}</button>
                        <button type="button" class="var-chip" onclick="insertTemplateVariable('SUELDO')"><i class="fas fa-coins"></i> {{SUELDO}}</button>
                        <button type="button" class="var-chip" onclick="insertTemplateVariable('FECHA_INICIO')"><i class="fas fa-calendar-alt"></i> {{FECHA_INICIO}}</button>
                        <button type="button" class="var-chip" onclick="insertTemplateVariable('DIRECCION')"><i class="fas fa-map-marker-alt"></i> {{DIRECCION}}</button>
                        <button type="button" class="var-chip" onclick="insertTemplateVariable('COMUNA')"><i class="fas fa-city"></i> {{COMUNA}}</button>
                        <button type="button" class="var-chip" onclick="insertTemplateVariable('EMPRESA_RAZON_SOCIAL')"><i class="fas fa-building"></i> {{EMPRESA_RAZON_SOCIAL}}</button>
                        <button type="button" class="var-chip" onclick="insertTemplateVariable('EMPRESA_RUT')"><i class="fas fa-fingerprint"></i> {{EMPRESA_RUT}}</button>
                        <button type="button" class="var-chip" onclick="promptCustomVariable()" style="background:rgba(16,185,129,0.18); color:#6EE7B7; border-color:rgba(52,211,153,0.45);"><i class="fas fa-plus-circle"></i> Otra variable...</button>
                    </div>
                </div>

                <!-- Contenedor Editor Quill Enriquecido (Hoja Blanca Legal) -->
                <div style="margin-bottom:1rem;">
                    <label style="display:block; font-size:0.85rem; font-weight:700; color:#E2E8F0; margin-bottom:6px;">Cuerpo del Contrato y Cláusulas</label>
                    <div id="quillTemplateEditor"></div>
                    <textarea id="tplBodyInput" style="display:none; background:#FFFFFF; color:#0F172A;"></textarea>
                </div>

                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.75rem; border-top:1px solid rgba(186,230,253,0.18); padding-top:1rem; margin-top:auto;">
                    <div style="font-size:0.82rem; color:#CBD5E1;">
                        <i class="fas fa-shield-alt" style="color:#34D399;"></i> Compatible con exportación PDF en Cloudflare R2 y firma con ClaveÚnica.
                    </div>
                    <div style="display:flex; gap:0.5rem;">
                        <button type="button" class="btn-cta sn-btn-ghost" style="padding:8px 16px;" onclick="closeTemplateModal()">Cancelar</button>
                        <button type="submit" class="btn-cta btn-gold" style="padding:8px 18px;" id="btnSaveTemplateModal">
                            <i class="fas fa-save"></i> Guardar Plantilla y Mapear Variables
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal Detalle Expediente del Trabajador -->
    <div id="workerDetailModal" class="sn-modal-backdrop" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; z-index:9999; align-items:center; justify-content:center; padding:1rem;">
        <div class="sn-modal-vault" style="max-width:720px; width:94%; padding:2rem; max-height:86vh; overflow-y:auto;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1.25rem;">
                <div>
                    <h3 style="font-family:var(--font-display); font-weight:800; color:#FFFFFF; margin:0; font-size:1.3rem;" id="workerModalName">Patricio Alarcón Soto</h3>
                    <p style="color:#BAE6FD; font-size:0.86rem; margin:4px 0 0;" id="workerModalRut">RUT: 14.234.567-6 | Cargo: Operador Técnico</p>
                </div>
                <button type="button" style="background:none; border:none; font-size:1.6rem; cursor:pointer; color:#CBD5E1;" onclick="closeWorkerDetailModal()">&times;</button>
            </div>

            <div style="border-top:1px solid rgba(186,230,253,0.18); padding-top:1rem;">
                <h4 style="font-family:var(--font-display); font-size:0.98rem; font-weight:800; color:#E2E8F0; margin-bottom:0.85rem;">Documentos en Custodia del Trabajador</h4>
                <div id="workerDocsContainer">
                    <p style="color:#94A3B8; font-size:0.86rem;">Cargando documentos del expediente...</p>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal de Checkout / Compra de Bolsas Prepagadas con Pasarelas de Pago -->
    <div id="rechargeModal" class="sn-modal-backdrop" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; z-index:9999; align-items:center; justify-content:center; padding:1rem;">
        <div class="sn-modal-vault" style="max-width:660px; width:94%; padding:2rem; max-height:90vh; overflow-y:auto;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1.25rem;">
                <div>
                    <h3 style="font-family:var(--font-display); font-weight:800; color:#FFFFFF; margin:0; font-size:1.35rem;">
                        <i class="fas fa-shopping-cart" style="color:#38BDF8;"></i> Comprar Bolsa Prepagada de Firmas
                    </h3>
                    <p style="font-size:0.86rem; color:#CBD5E1; margin:4px 0 0;">
                        Selecciona el volumen de firmas y el medio de pago electrónico preferido.
                    </p>
                </div>
                <button type="button" style="background:none; border:none; font-size:1.6rem; cursor:pointer; color:#CBD5E1;" onclick="closeRechargeModal()">&times;</button>
            </div>

            <!-- Paso 1: Elegir Línea y Pack de Firmas -->
            <div style="margin-bottom:1.5rem;">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px; flex-wrap:wrap; gap:8px;">
                    <label style="font-size:0.88rem; font-weight:800; color:#FFFFFF; margin:0;">
                        1. Selecciona el Tipo y Pack de Firmas:
                    </label>
                    <div style="display:inline-flex; background:#040B1A; border:1px solid rgba(148,163,184,0.3); padding:3px; border-radius:999px; gap:3px;">
                        <button type="button" id="modalLineFesBtn" onclick="switchModalPackLine('FES')" style="padding:5px 12px; border-radius:999px; font-size:0.76rem; font-weight:800; border:none; cursor:pointer; background:#059669; color:#FFFFFF;">
                            FES (Simple)
                        </button>
                        <button type="button" id="modalLineFeaBtn" onclick="switchModalPackLine('FEA')" style="padding:5px 12px; border-radius:999px; font-size:0.76rem; font-weight:800; border:none; cursor:pointer; background:transparent; color:#CBD5E1;">
                            FEA (ClaveÚnica)
                        </button>
                    </div>
                </div>

                <!-- PACKS FES EN MODAL -->
                <div id="modalPacksFES" style="display:grid; grid-template-columns:1fr; gap:0.75rem;">
                    <label style="display:flex; justify-content:space-between; align-items:center; padding:1rem; border:2px solid #34D399; background:rgba(16,185,129,0.16); border-radius:12px; cursor:pointer; transition:all 0.2s;" id="labelPackFes10" onclick="selectCheckoutPack('PACK_FES_10')">
                        <div style="display:flex; align-items:center; gap:12px;">
                            <input type="radio" name="checkout_pack" value="PACK_FES_10" checked style="accent-color:#34D399; transform:scale(1.2);">
                            <div>
                                <span style="background:rgba(16,185,129,0.22); color:#6EE7B7; font-size:0.68rem; font-weight:800; padding:2px 7px; border-radius:4px;"><?= htmlspecialchars($fes10['badge']) ?></span>
                                <div style="font-weight:800; color:#FFFFFF; font-size:0.96rem; margin-top:3px;"><?= htmlspecialchars($fes10['nombre']) ?></div>
                                <div style="font-size:0.78rem; color:#CBD5E1;"><?= htmlspecialchars($fes10['ahorro_desc']) ?> ($<?= number_format($fes10['precio_unit'], 0, '', '.') ?> + IVA c/u)</div>
                            </div>
                        </div>
                        <div style="text-align:right;">
                            <div style="font-family:var(--font-display); font-weight:800; color:#6EE7B7; font-size:1.1rem;">$<?= number_format($fes10['total'], 0, '', '.') ?> CLP</div>
                            <div style="font-size:0.74rem; color:#94A3B8;">+ IVA ($<?= number_format(round($fes10['total'] * 1.19), 0, '', '.') ?> total)</div>
                        </div>
                    </label>

                    <label style="display:flex; justify-content:space-between; align-items:center; padding:1rem; border:2px solid rgba(148,163,184,0.25); background:rgba(6,14,32,0.85); border-radius:12px; cursor:pointer; transition:all 0.2s;" id="labelPackFes50" onclick="selectCheckoutPack('PACK_FES_50')">
                        <div style="display:flex; align-items:center; gap:12px;">
                            <input type="radio" name="checkout_pack" value="PACK_FES_50" style="accent-color:#34D399; transform:scale(1.2);">
                            <div>
                                <span style="background:rgba(16,185,129,0.22); color:#6EE7B7; font-size:0.68rem; font-weight:800; padding:2px 7px; border-radius:4px;"><?= htmlspecialchars($fes50['badge']) ?></span>
                                <div style="font-weight:800; color:#FFFFFF; font-size:0.96rem; margin-top:3px;"><?= htmlspecialchars($fes50['nombre']) ?></div>
                                <div style="font-size:0.78rem; color:#CBD5E1;"><?= htmlspecialchars($fes50['ahorro_desc']) ?> ($<?= number_format($fes50['precio_unit'], 0, '', '.') ?> + IVA c/u)</div>
                            </div>
                        </div>
                        <div style="text-align:right;">
                            <div style="font-family:var(--font-display); font-weight:800; color:#FFFFFF; font-size:1.1rem;">$<?= number_format($fes50['total'], 0, '', '.') ?> CLP</div>
                            <div style="font-size:0.74rem; color:#94A3B8;">+ IVA ($<?= number_format(round($fes50['total'] * 1.19), 0, '', '.') ?> total)</div>
                        </div>
                    </label>

                    <label style="display:flex; justify-content:space-between; align-items:center; padding:1rem; border:2px solid #34D399; background:rgba(16,185,129,0.16); border-radius:12px; cursor:pointer; transition:all 0.2s;" id="labelPackFes200" onclick="selectCheckoutPack('PACK_FES_200')">
                        <div style="display:flex; align-items:center; gap:12px;">
                            <input type="radio" name="checkout_pack" value="PACK_FES_200" style="accent-color:#34D399; transform:scale(1.2);">
                            <div>
                                <span style="background:rgba(16,185,129,0.22); color:#6EE7B7; font-size:0.68rem; font-weight:800; padding:2px 7px; border-radius:4px;"><?= htmlspecialchars($fes200['badge']) ?></span>
                                <div style="font-weight:800; color:#FFFFFF; font-size:0.96rem; margin-top:3px;"><?= htmlspecialchars($fes200['nombre']) ?></div>
                                <div style="font-size:0.78rem; color:#CBD5E1;"><?= htmlspecialchars($fes200['ahorro_desc']) ?> ($<?= number_format($fes200['precio_unit'], 0, '', '.') ?> + IVA c/u)</div>
                            </div>
                        </div>
                        <div style="text-align:right;">
                            <div style="font-family:var(--font-display); font-weight:800; color:#FFFFFF; font-size:1.1rem;">$<?= number_format($fes200['total'], 0, '', '.') ?> CLP</div>
                            <div style="font-size:0.74rem; color:#94A3B8;">+ IVA ($<?= number_format(round($fes200['total'] * 1.19), 0, '', '.') ?> total)</div>
                        </div>
                    </label>

                    <label style="display:flex; justify-content:space-between; align-items:center; padding:1rem; border:2px solid rgba(148,163,184,0.25); background:rgba(6,14,32,0.85); border-radius:12px; cursor:pointer; transition:all 0.2s;" id="labelPackFes500" onclick="selectCheckoutPack('PACK_FES_500')">
                        <div style="display:flex; align-items:center; gap:12px;">
                            <input type="radio" name="checkout_pack" value="PACK_FES_500" style="accent-color:#34D399; transform:scale(1.2);">
                            <div>
                                <span style="background:rgba(16,185,129,0.22); color:#6EE7B7; font-size:0.68rem; font-weight:800; padding:2px 7px; border-radius:4px;"><?= htmlspecialchars($fes500['badge']) ?></span>
                                <div style="font-weight:800; color:#FFFFFF; font-size:0.96rem; margin-top:3px;"><?= htmlspecialchars($fes500['nombre']) ?></div>
                                <div style="font-size:0.78rem; color:#CBD5E1;"><?= htmlspecialchars($fes500['ahorro_desc']) ?> ($<?= number_format($fes500['precio_unit'], 0, '', '.') ?> + IVA c/u)</div>
                            </div>
                        </div>
                        <div style="text-align:right;">
                            <div style="font-family:var(--font-display); font-weight:800; color:#FFFFFF; font-size:1.1rem;">$<?= number_format($fes500['total'], 0, '', '.') ?> CLP</div>
                            <div style="font-size:0.74rem; color:#94A3B8;">+ IVA ($<?= number_format(round($fes500['total'] * 1.19), 0, '', '.') ?> total)</div>
                        </div>
                    </label>
                </div>

                <!-- PACKS FEA EN MODAL -->
                <div id="modalPacksFEA" style="display:none; grid-template-columns:1fr; gap:0.75rem;">
                    <label style="display:flex; justify-content:space-between; align-items:center; padding:1rem; border:2px solid rgba(148,163,184,0.25); background:rgba(6,14,32,0.85); border-radius:12px; cursor:pointer; transition:all 0.2s;" id="labelPackFea10" onclick="selectCheckoutPack('PACK_FEA_10')">
                        <div style="display:flex; align-items:center; gap:12px;">
                            <input type="radio" name="checkout_pack" value="PACK_FEA_10" style="accent-color:#38BDF8; transform:scale(1.2);">
                            <div>
                                <span style="background:rgba(56,189,248,0.22); color:#BAE6FD; font-size:0.68rem; font-weight:800; padding:2px 7px; border-radius:4px;"><?= htmlspecialchars($fea10['badge']) ?></span>
                                <div style="font-weight:800; color:#FFFFFF; font-size:0.96rem; margin-top:3px;"><?= htmlspecialchars($fea10['nombre']) ?></div>
                                <div style="font-size:0.78rem; color:#CBD5E1;"><?= htmlspecialchars($fea10['ahorro_desc']) ?> ($<?= number_format($fea10['precio_unit'], 0, '', '.') ?> + IVA c/u)</div>
                            </div>
                        </div>
                        <div style="text-align:right;">
                            <div style="font-family:var(--font-display); font-weight:800; color:#7DD3FC; font-size:1.1rem;">$<?= number_format($fea10['total'], 0, '', '.') ?> CLP</div>
                            <div style="font-size:0.74rem; color:#94A3B8;">+ IVA ($<?= number_format(round($fea10['total'] * 1.19), 0, '', '.') ?> total)</div>
                        </div>
                    </label>

                    <label style="display:flex; justify-content:space-between; align-items:center; padding:1rem; border:2px solid rgba(148,163,184,0.25); background:rgba(6,14,32,0.85); border-radius:12px; cursor:pointer; transition:all 0.2s;" id="labelPackFea50" onclick="selectCheckoutPack('PACK_FEA_50')">
                        <div style="display:flex; align-items:center; gap:12px;">
                            <input type="radio" name="checkout_pack" value="PACK_FEA_50" style="accent-color:#38BDF8; transform:scale(1.2);">
                            <div>
                                <span style="background:rgba(56,189,248,0.22); color:#BAE6FD; font-size:0.68rem; font-weight:800; padding:2px 7px; border-radius:4px;"><?= htmlspecialchars($fea50['badge']) ?></span>
                                <div style="font-weight:800; color:#FFFFFF; font-size:0.96rem; margin-top:3px;"><?= htmlspecialchars($fea50['nombre']) ?></div>
                                <div style="font-size:0.78rem; color:#CBD5E1;"><?= htmlspecialchars($fea50['ahorro_desc']) ?> ($<?= number_format($fea50['precio_unit'], 0, '', '.') ?> + IVA c/u)</div>
                            </div>
                        </div>
                        <div style="text-align:right;">
                            <div style="font-family:var(--font-display); font-weight:800; color:#FFFFFF; font-size:1.1rem;">$<?= number_format($fea50['total'], 0, '', '.') ?> CLP</div>
                            <div style="font-size:0.74rem; color:#94A3B8;">+ IVA ($<?= number_format(round($fea50['total'] * 1.19), 0, '', '.') ?> total)</div>
                        </div>
                    </label>

                    <label style="display:flex; justify-content:space-between; align-items:center; padding:1rem; border:2px solid #38BDF8; background:rgba(56,189,248,0.16); border-radius:12px; cursor:pointer; transition:all 0.2s;" id="labelPackFea200" onclick="selectCheckoutPack('PACK_FEA_200')">
                        <div style="display:flex; align-items:center; gap:12px;">
                            <input type="radio" name="checkout_pack" value="PACK_FEA_200" style="accent-color:#38BDF8; transform:scale(1.2);">
                            <div>
                                <span style="background:rgba(56,189,248,0.25); color:#BAE6FD; font-size:0.68rem; font-weight:800; padding:2px 7px; border-radius:4px;"><?= htmlspecialchars($fea200['badge']) ?></span>
                                <div style="font-weight:800; color:#FFFFFF; font-size:0.96rem; margin-top:3px;"><?= htmlspecialchars($fea200['nombre']) ?></div>
                                <div style="font-size:0.78rem; color:#CBD5E1;"><?= htmlspecialchars($fea200['ahorro_desc']) ?> ($<?= number_format($fea200['precio_unit'], 0, '', '.') ?> + IVA c/u)</div>
                            </div>
                        </div>
                        <div style="text-align:right;">
                            <div style="font-family:var(--font-display); font-weight:800; color:#FFFFFF; font-size:1.1rem;">$<?= number_format($fea200['total'], 0, '', '.') ?> CLP</div>
                            <div style="font-size:0.74rem; color:#94A3B8;">+ IVA ($<?= number_format(round($fea200['total'] * 1.19), 0, '', '.') ?> total)</div>
                        </div>
                    </label>

                    <label style="display:flex; justify-content:space-between; align-items:center; padding:1rem; border:2px solid rgba(148,163,184,0.25); background:rgba(6,14,32,0.85); border-radius:12px; cursor:pointer; transition:all 0.2s;" id="labelPackFea500" onclick="selectCheckoutPack('PACK_FEA_500')">
                        <div style="display:flex; align-items:center; gap:12px;">
                            <input type="radio" name="checkout_pack" value="PACK_FEA_500" style="accent-color:#38BDF8; transform:scale(1.2);">
                            <div>
                                <span style="background:rgba(56,189,248,0.22); color:#BAE6FD; font-size:0.68rem; font-weight:800; padding:2px 7px; border-radius:4px;"><?= htmlspecialchars($fea500['badge']) ?></span>
                                <div style="font-weight:800; color:#FFFFFF; font-size:0.96rem; margin-top:3px;"><?= htmlspecialchars($fea500['nombre']) ?></div>
                                <div style="font-size:0.78rem; color:#CBD5E1;"><?= htmlspecialchars($fea500['ahorro_desc']) ?> ($<?= number_format($fea500['precio_unit'], 0, '', '.') ?> + IVA c/u)</div>
                            </div>
                        </div>
                        <div style="text-align:right;">
                            <div style="font-family:var(--font-display); font-weight:800; color:#FFFFFF; font-size:1.1rem;">$<?= number_format($fea500['total'], 0, '', '.') ?> CLP</div>
                            <div style="font-size:0.74rem; color:#94A3B8;">+ IVA ($<?= number_format(round($fea500['total'] * 1.19), 0, '', '.') ?> total)</div>
                        </div>
                    </label>
                </div>
            </div>

            <!-- Paso 2: Elegir Medio de Pago -->
            <?php if (!$mpB2bActive && !$khipuB2bActive): ?>
                <div style="background:rgba(245,158,11,0.14); border:1px solid rgba(251,191,36,0.45); border-radius:12px; padding:1.25rem; margin-bottom:1.5rem; text-align:center;">
                    <div style="color:#FDE68A; font-weight:800; margin-bottom:4px;">
                        <i class="fas fa-exclamation-triangle"></i> Pasarelas de Pago en Mantención
                    </div>
                    <p style="color:#FEF3C7; font-size:0.85rem; margin:0;">
                        Los pagos electrónicos están temporalmente deshabilitados por mantención programada. Contáctanos a soporte@sinnotario.cl.
                    </p>
                </div>
            <?php else: ?>
            <div style="margin-bottom:1.5rem;">
                <label style="display:block; font-size:0.88rem; font-weight:800; color:#FFFFFF; margin-bottom:8px;">
                    2. Selecciona la Pasarela de Pago:
                </label>
                <div style="display:grid; grid-template-columns:<?php echo ($mpB2bActive && $khipuB2bActive) ? '1fr 1fr' : '1fr'; ?>; gap:0.75rem;">
                    <?php if ($mpB2bActive): ?>
                    <label style="border:2px solid <?php echo ($defaultB2bGateway === 'MERCADO_PAGO') ? '#38BDF8' : 'rgba(148,163,184,0.25)'; ?>; background:<?php echo ($defaultB2bGateway === 'MERCADO_PAGO') ? 'rgba(56,189,248,0.16)' : 'rgba(6,14,32,0.85)'; ?>; border-radius:12px; padding:1rem; cursor:pointer; display:flex; align-items:center; gap:10px;" id="labelGatewayMP" onclick="selectCheckoutGateway('MERCADO_PAGO')">
                        <input type="radio" name="checkout_gateway" value="MERCADO_PAGO" <?php echo ($defaultB2bGateway === 'MERCADO_PAGO') ? 'checked' : ''; ?> style="accent-color:#38BDF8;">
                        <div>
                            <div style="font-weight:800; color:#7DD3FC; font-size:0.94rem;">
                                <i class="fas fa-credit-card"></i> Mercado Pago
                            </div>
                            <div style="font-size:0.76rem; color:#CBD5E1;">Tarjetas de Crédito, Débito / Webpay</div>
                        </div>
                    </label>
                    <?php endif; ?>

                    <?php if ($khipuB2bActive): ?>
                    <label style="border:2px solid <?php echo ($defaultB2bGateway === 'KHIPU') ? '#818CF8' : 'rgba(148,163,184,0.25)'; ?>; background:<?php echo ($defaultB2bGateway === 'KHIPU') ? 'rgba(129,140,248,0.16)' : 'rgba(6,14,32,0.85)'; ?>; border-radius:12px; padding:1rem; cursor:pointer; display:flex; align-items:center; gap:10px;" id="labelGatewayKhipu" onclick="selectCheckoutGateway('KHIPU')">
                        <input type="radio" name="checkout_gateway" value="KHIPU" <?php echo ($defaultB2bGateway === 'KHIPU') ? 'checked' : ''; ?> style="accent-color:#818CF8;">
                        <div>
                            <div style="font-weight:800; color:#A5B4FC; font-size:0.94rem;">
                                <i class="fas fa-university"></i> Khipu
                            </div>
                            <div style="font-size:0.76rem; color:#CBD5E1;">Transferencia Bancaria Directa</div>
                        </div>
                    </label>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>

            <div style="background:rgba(4,10,24,0.85); border:1px solid rgba(186,230,253,0.22); border-radius:12px; padding:0.95rem 1.1rem; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem; margin-bottom:0.85rem; font-size:0.86rem;">
                <span style="color:#CBD5E1;"><i class="fas fa-file-invoice-dollar" style="color:#34D399;"></i> Comprobante electrónico inmediato (Op. Mercado Pago) + Factura Electrónica afecta a IVA (DTE 33 SII).</span>
                <span style="font-family:var(--font-display); font-weight:800; color:#FFFFFF; font-size:1rem;" id="checkoutTotalDisplay">$207.655 CLP (IVA incl.)</span>
            </div>
            <div style="background:rgba(245,158,11,0.12); border:1px solid rgba(251,191,36,0.45); border-left:4px solid #F59E0B; border-radius:10px; padding:0.75rem 1rem; margin-bottom:1.25rem; font-size:0.81rem; color:#FEF3C7; line-height:1.45;">
                <i class="fas fa-calendar-alt" style="color:#FBBF24;"></i> <strong>Aviso de Facturación Mensual:</strong> Todas las compras realizadas desde el <strong>día 27 de cada mes</strong> serán facturadas (DTE 33) con fecha del <strong>mes siguiente</strong>.
            </div>

            <!-- SOL-0499: Banner de recuperación automática al volver atrás desde pasarela (bfcache) -->
            <div id="b2bCheckoutRecoveryBanner" style="display:none; background:rgba(15,23,42,0.94); border:1.5px solid rgba(56,189,248,0.55); border-left:4px solid #38BDF8; border-radius:12px; padding:0.9rem 1.05rem; margin-bottom:1.25rem; font-size:0.84rem; color:#E2E8F0; line-height:1.45;">
                <div style="font-weight:800; color:#FFFFFF; margin-bottom:2px;">
                    <i class="fas fa-shield-alt" style="color:#38BDF8;"></i> ¿No se completó el pago en la pasarela?
                </div>
                <div>
                    No se realizó ningún cargo a tu empresa. Puedes cambiar la bolsa o pasarela seleccionada y presionar <strong>Reintentar Pago Seguro</strong>.
                </div>
            </div>

            <div style="display:flex; justify-content:space-between; align-items:center; gap:0.75rem;">
                <button type="button" class="btn-cta sn-btn-ghost" style="padding:10px 18px;" onclick="closeRechargeModal()">Cancelar</button>
                <button type="button" id="btnConfirmCheckout" class="btn-cta btn-gold" style="padding:10px 24px; font-size:0.98rem;" onclick="executePackCheckout()">
                    <i class="fas fa-lock"></i> Continuar al Pago Seguro
                </button>
            </div>
        </div>
    </div>

    <!-- MODAL DE VISTA PREVIA CORPORATIVA DE PLANTILLA B2B (SOL-0511 — Sin Flujo de Pago Retail) -->
    <div id="modalB2BTemplatePreview" class="sn-modal-backdrop" style="display:none; position:fixed; inset:0; z-index:9999; align-items:center; justify-content:center; padding:1.25rem;">
        <div class="sn-modal-vault" style="max-width:860px; width:100%; max-height:92vh; display:flex; flex-direction:column; overflow:hidden; padding:0;">
            <div style="padding:1.2rem 1.6rem; border-bottom:1px solid rgba(186,230,253,0.18); display:flex; justify-content:space-between; align-items:center; gap:1rem; background:rgba(3,8,22,0.9);">
                <div>
                    <span class="sn-pill-emerald" style="font-size:0.72rem; margin-bottom:5px; display:inline-flex;">
                        <i class="fas fa-building"></i> Vista Previa Corporativa B2B &bull; Datos de tu Empresa Precargados
                    </span>
                    <h3 id="b2bPreviewTitle" style="font-family:var(--font-display); font-size:1.22rem; font-weight:800; color:#FFFFFF; margin:4px 0 0;">
                        Cargando plantilla...
                    </h3>
                </div>
                <button type="button" onclick="closeB2BTemplatePreview()" style="background:rgba(255,255,255,0.08); border:1px solid rgba(255,255,255,0.18); width:34px; height:34px; border-radius:8px; font-size:1.3rem; color:#CBD5E1; cursor:pointer;">&times;</button>
            </div>

            <div style="flex:1; overflow-y:auto; padding:1.4rem; background:#040A18;">
                <div style="background:rgba(56,189,248,0.10); border:1px solid rgba(56,189,248,0.32); border-radius:10px; padding:0.75rem 1rem; margin-bottom:1.1rem; font-size:0.82rem; color:#BAE6FD; display:flex; align-items:center; gap:9px;">
                    <i class="fas fa-info-circle" style="color:#38BDF8; font-size:1rem;"></i>
                    <span>Los datos de tu empresa ya están insertados. Las etiquetas resaltadas en celeste (<code>{{VARIABLE}}</code>) se completarán automáticamente por cada fila de tu planilla CSV/Excel al emitir el lote.</span>
                </div>
                <div id="b2bPreviewDocumentSheet" style="background:#FFFFFF; color:#0F172A; border-radius:12px; padding:2.1rem 2.3rem; font-family:'Georgia', serif; font-size:0.96rem; line-height:1.72; box-shadow:0 14px 34px rgba(0,0,0,0.45); white-space:pre-wrap;">
                    Cargando contenido legal...
                </div>
            </div>

            <div style="padding:1rem 1.6rem; border-top:1px solid rgba(186,230,253,0.16); background:rgba(3,8,22,0.92); display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.75rem;">
                <div style="display:flex; gap:0.6rem; flex-wrap:wrap;">
                    <button type="button" class="btn-cta sn-btn-ghost" style="padding:8px 14px; font-size:0.84rem;" onclick="downloadSampleCsv()">
                        <i class="fas fa-download" style="color:#7DD3FC;"></i> Descargar Planilla (.csv)
                    </button>
                    <button type="button" class="btn-cta btn-gold" style="padding:8px 16px; font-size:0.84rem;" onclick="closeB2BTemplatePreview(); cloneAndEditSelectedTemplate();">
                        <i class="fas fa-copy"></i> Clonar y Editar como Propia
                    </button>
                </div>
                <button type="button" class="btn-cta sn-btn-ghost" style="padding:8px 18px; font-size:0.86rem;" onclick="closeB2BTemplatePreview()">
                    Cerrar
                </button>
            </div>
        </div>
    </div>

    <!-- MODAL DE SIMULACIÓN Y PRUEBA PILOTO B2B (SOL-0121) -->
    <div id="simulationModal" class="sn-modal-backdrop" style="display:none; position:fixed; inset:0; z-index:9999; align-items:center; justify-content:center; padding:1.5rem;">
        <div class="sn-modal-vault" style="max-width:590px; width:100%; padding:2rem; max-height:92vh; overflow-y:auto;">
            <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:1.25rem;">
                <div>
                    <span class="sn-pill-emerald">
                        <i class="fas fa-flask"></i> Entorno de Ensayo Corporativo
                    </span>
                    <h3 style="font-family:var(--font-display); font-size:1.4rem; font-weight:800; color:#FFFFFF; margin:8px 0 0;">
                        Simulación de Emisión Piloto
                    </h3>
                </div>
                <button type="button" onclick="closeSimulationModal()" style="background:none; border:none; font-size:1.6rem; color:#CBD5E1; cursor:pointer;">&times;</button>
            </div>

            <div style="background:rgba(56,189,248,0.12); border:1px solid rgba(125,211,252,0.35); border-radius:12px; padding:1rem 1.15rem; margin-bottom:1.5rem;">
                <p style="font-size:0.86rem; color:#E0F2FE; margin:0; line-height:1.55;">
                    <strong>¿Cómo funciona el Piloto?</strong><br>
                    Generamos 1 documento contractual de muestra para que puedas <strong>recibirlo en tu correo institucional y probar el enlace de firma en vivo</strong> antes de emitirlo formalmente a toda la nómina.<br>
                    <span style="color:#6EE7B7; font-weight:700;"><i class="fas fa-check-circle"></i> No consume firmas de tu bolsa ni afecta tus estadísticas laborales.</span>
                </p>
            </div>

            <div style="margin-bottom:1.25rem;">
                <label style="display:block; font-size:0.85rem; font-weight:700; color:#E2E8F0; margin-bottom:5px;">
                    Correo donde recibirás el documento piloto:
                </label>
                <input type="email" id="simEmail" class="form-control" style="width:100%; padding:10px 12px; font-size:0.95rem;" placeholder="ejemplo: rrhh@tuempresa.cl">
                <span style="font-size:0.76rem; color:#94A3B8; display:block; margin-top:4px;">Te enviaremos el contrato con marca de agua y el botón de prueba de firma digital.</span>
            </div>

            <div style="display:grid; grid-template-columns:1fr 1fr; gap:1rem; margin-bottom:1.25rem;">
                <div>
                    <label style="display:block; font-size:0.85rem; font-weight:700; color:#E2E8F0; margin-bottom:5px;">
                        Nombre del Colaborador (Piloto):
                    </label>
                    <input type="text" id="simWorkerName" class="form-control" style="width:100%; padding:9px 12px; font-size:0.9rem;" value="Patricio Alarcón Soto">
                </div>
                <div>
                    <label style="display:block; font-size:0.85rem; font-weight:700; color:#E2E8F0; margin-bottom:5px;">
                        RUT Colaborador (Piloto):
                    </label>
                    <input type="text" id="simWorkerRut" class="form-control" style="width:100%; padding:9px 12px; font-size:0.9rem;" value="14.234.567-6">
                </div>
            </div>

            <div style="display:grid; grid-template-columns:1fr 1fr; gap:1rem; margin-bottom:1.5rem;">
                <div>
                    <label style="display:block; font-size:0.85rem; font-weight:700; color:#E2E8F0; margin-bottom:5px;">
                        Cargo de Prueba:
                    </label>
                    <input type="text" id="simWorkerCargo" class="form-control" style="width:100%; padding:9px 12px; font-size:0.9rem;" value="Operador Técnico">
                </div>
                <div>
                    <label style="display:block; font-size:0.85rem; font-weight:700; color:#E2E8F0; margin-bottom:5px;">
                        Sueldo Base de Prueba:
                    </label>
                    <input type="text" id="simWorkerSueldo" class="form-control" style="width:100%; padding:9px 12px; font-size:0.9rem;" value="750.000">
                </div>
            </div>

            <div style="display:flex; justify-content:space-between; align-items:center; gap:0.75rem; border-top:1px solid rgba(186,230,253,0.18); padding-top:1.25rem;">
                <button type="button" class="btn-cta sn-btn-ghost" style="padding:10px 18px;" onclick="closeSimulationModal()">Cancelar</button>
                <button type="button" id="btnExecuteSimulation" class="btn-cta btn-gold" style="padding:10px 22px; font-size:0.94rem;" onclick="executeSimulationBatch()">
                    <i class="fas fa-paper-plane"></i> Generar y Enviar Piloto a Mi Correo
                </button>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <footer class="sn-vault-footer">
        <div class="sn-vault-footer-inner">
            <div><strong style="color:#FFFFFF;">SinNotario</strong> — Bóveda Legal Digital &amp; Suite Corporativa B2B · Keystone Advisors.</div>
            <div>WhatsApp Oficial vía Evolution API v2 · Conector Dirección del Trabajo Ley N° 21.327</div>
        </div>
    </footer>

    <script src="assets/js/app.js"></script>
    <script>
        const IS_GUEST_USER = <?= $isGuest ? 'true' : 'false' ?>;
        const CURRENT_USER_EMAIL = '<?= htmlspecialchars($currentUser['email'] ?? '', ENT_QUOTES) ?>';
        const CURRENT_USER_NAME = '<?= htmlspecialchars(($currentUser['nombre'] ?? '') . ' ' . ($currentUser['apellido'] ?? ''), ENT_QUOTES) ?>';
        let currentBatch = null;
        let parsedRows = [];
        let currentCompany = <?= $serverCompany ? json_encode($serverCompany, JSON_UNESCAPED_UNICODE) : '{"rut":"","razon_social":"","rep_legal_nombre":"","rep_legal_rut":"","rep_legal_email":""}' ?>;

        document.addEventListener('DOMContentLoaded', () => {
            const urlParams = new URLSearchParams(window.location.search);
            const spotBatch = urlParams.get('spot_batch');
            const spotBatchId = urlParams.get('batch_id');
            if (spotBatch === 'signed') {
                setTimeout(() => {
                    alert(`✅ ¡Firma Masiva del Gerente Completada (Lote #${spotBatchId || ''})!\n\nFirmaYa Spot estampó tu Firma Electrónica Avanzada en todos los documentos del lote en un solo acto y los PDFs certificados quedaron resguardados en Bóveda R2.`);
                }, 300);
            } else if (spotBatch === 'cancelled') {
                setTimeout(() => {
                    alert(`⚠️ Firma Masiva cancelada para el Lote #${spotBatchId || ''}. Puedes reintentar la firma cuando estés listo.`);
                }, 300);
            } else if (spotBatch === 'error') {
                setTimeout(() => {
                    alert(`❌ Ocurrió un inconveniente durante la firma masiva Spot del Lote #${spotBatchId || ''}. Verifica tu conexión o reintenta.`);
                }, 300);
            }

            if (!IS_GUEST_USER) {
                loadCompanyProfile();
                loadCompanyTemplates();
            }
        });

        // Cargar datos de empresa y lotes anteriores
        async function loadCompanyProfile() {
            if (IS_GUEST_USER) return;
            try {
                const res = await fetch('api/index.php?action=b2b_get_company');
                const json = await res.json();
                if (json.success && json.data) {
                    if (json.data.company) {
                        currentCompany = json.data.company;
                        updateCompanyUI();
                    }
                    renderBatchesHistory(json.data.batches || []);
                }
            } catch (e) {
                console.error("Error al cargar perfil empresa:", e);
            }
        }

        function updateCompanyUI() {
            document.getElementById('dispRazonSocial').textContent = currentCompany.razon_social || '';
            document.getElementById('dispRutEmpresa').textContent = currentCompany.rut || '';
            document.getElementById('dispTarifaTramo').textContent = '$990 FES · $1.990 FEA (+ IVA)';
            document.getElementById('dispPlanEstado').textContent = currentCompany.plan_estado || 'ACTIVO';
            
            const modalidad = currentCompany.modalidad_cobro || 'PREPAGO';
            document.getElementById('dispModalidadCobro').textContent = modalidad;

            if (modalidad === 'PREPAGO') {
                document.getElementById('lblSaldoModalidad').textContent = 'BOLSAS PREPAGADAS ACTIVAS';
                const saldoFes = parseInt(currentCompany.saldo_firmas_prepago || 0);
                const saldoFea = parseInt(currentCompany.saldo_firmas_fea || 0);
                document.getElementById('dispSaldoPrepago').textContent = saldoFes;
                document.getElementById('dispSaldoFea').textContent = saldoFea;
                document.getElementById('subSaldoModalidad').innerHTML = `Total firmas consumidas: <strong>${currentCompany.firmas_utilizadas || 0}</strong>`;

                // Sincronizar hints de saldo en selectores de emisión
                const hintBatchFes = document.getElementById('hintSaldoFes');
                if (hintBatchFes) hintBatchFes.textContent = saldoFes;
                const hintBroadFes = document.getElementById('hintBroadcastSaldoFes');
                if (hintBroadFes) hintBroadFes.textContent = saldoFes;

                updateCertHints();
            } else {
                document.getElementById('lblSaldoModalidad').textContent = 'CRÉDITO POSTPAGO MENSUAL';
                const gasto = Number(currentCompany.gasto_acumulado_periodo || 0).toLocaleString('es-CL');
                const umbral = currentCompany.umbral_max_postpago || 200;
                document.getElementById('valSaldoModalidad').innerHTML = `<span style="color:#7DD3FC; font-weight:800;">$${gasto} CLP</span> <span style="font-size:0.8rem; font-weight:400; color:#CBD5E1;">a facturar</span>`;
                document.getElementById('subSaldoModalidad').innerHTML = `Consumo: <strong>${currentCompany.firmas_utilizadas || 0}</strong> / Umbral máx: <strong>${umbral}</strong>`;
            }
            
            // Modal fields
            document.getElementById('cfgRazonSocial').value = currentCompany.razon_social || '';
            document.getElementById('cfgRutEmpresa').value = currentCompany.rut || '';
            document.getElementById('cfgRepNombre').value = currentCompany.rep_legal_nombre || '';
            document.getElementById('cfgRepRut').value = currentCompany.rep_legal_rut || '';
            document.getElementById('cfgRepEmail').value = currentCompany.rep_legal_email || '';

            // WhatsApp tab fields
            if (currentCompany.whatsapp_phone) {
                document.getElementById('cfgWaPhone').value = currentCompany.whatsapp_phone;
            }
            if (currentCompany.whatsapp_instance_id) {
                document.getElementById('cfgWaInstance').value = currentCompany.whatsapp_instance_id;
            }
        }

        // Variables de estado del Checkout Modal
        let selectedPackKey = 'PACK_FES_200';
        let selectedGateway = 'MERCADO_PAGO';

        // Variables globales de Certificación Masiva (FES vs FEA)
        let selectedBatchCertType = 'FES';
        let selectedBroadcastCertType = 'FES';

        function selectBatchCertType(type) {
            selectedBatchCertType = type === 'FEA' ? 'FEA' : 'FES';
            const btnFes = document.getElementById('btnBatchCertFes');
            const btnFea = document.getElementById('btnBatchCertFea');
            if (selectedBatchCertType === 'FES') {
                btnFes.style.background = '#059669';
                btnFes.style.color = '#FFF';
                btnFea.style.background = 'transparent';
                btnFea.style.color = '#CBD5E1';
            } else {
                btnFea.style.background = '#0284C7';
                btnFea.style.color = '#FFF';
                btnFes.style.background = 'transparent';
                btnFes.style.color = '#CBD5E1';
            }
            updateCertHints();
        }

        function selectBroadcastCertType(type) {
            selectedBroadcastCertType = type === 'FEA' ? 'FEA' : 'FES';
            const btnFes = document.getElementById('btnBroadcastCertFes');
            const btnFea = document.getElementById('btnBroadcastCertFea');
            if (selectedBroadcastCertType === 'FES') {
                btnFes.style.background = '#059669';
                btnFes.style.color = '#FFF';
                btnFea.style.background = 'transparent';
                btnFea.style.color = '#CBD5E1';
            } else {
                btnFea.style.background = '#0284C7';
                btnFea.style.color = '#FFF';
                btnFes.style.background = 'transparent';
                btnFes.style.color = '#CBD5E1';
            }
            updateCertHints();
        }

        function updateCertHints() {
            const saldoFes = parseInt(currentCompany.saldo_firmas_prepago || 0);
            const saldoFea = parseInt(currentCompany.saldo_firmas_fea || 0);

            // Hint Batch
            const hintBatch = document.getElementById('batchCertHint');
            if (hintBatch) {
                if (selectedBatchCertType === 'FES') {
                    hintBatch.innerHTML = `🟢 Bolsa FES: <strong>${saldoFes}</strong> disponibles`;
                    hintBatch.style.color = saldoFes > 0 ? '#6EE7B7' : '#FDA4AF';
                } else {
                    hintBatch.innerHTML = `🔵 Bolsa FEA (ClaveÚnica): <strong>${saldoFea}</strong> disponibles`;
                    hintBatch.style.color = saldoFea > 0 ? '#7DD3FC' : '#FDA4AF';
                }
            }

            // Hint Broadcast
            const hintBroad = document.getElementById('broadcastCertHint');
            if (hintBroad) {
                if (selectedBroadcastCertType === 'FES') {
                    hintBroad.innerHTML = `🟢 Bolsa FES: <strong>${saldoFes}</strong> disponibles`;
                    hintBroad.style.color = saldoFes > 0 ? '#6EE7B7' : '#FDA4AF';
                } else {
                    hintBroad.innerHTML = `🔵 Bolsa FEA (ClaveÚnica): <strong>${saldoFea}</strong> disponibles`;
                    hintBroad.style.color = saldoFea > 0 ? '#7DD3FC' : '#FDA4AF';
                }
            }
        }

        // Alternar vista del Banner Principal entre FES y FEA
        function togglePackLine(line) {
            const gridFes = document.getElementById('gridPacksFES');
            const gridFea = document.getElementById('gridPacksFEA');
            const btnFes = document.getElementById('tabPackFesBtn');
            const btnFea = document.getElementById('tabPackFeaBtn');

            if (line === 'FES') {
                gridFes.style.display = 'grid';
                gridFea.style.display = 'none';
                btnFes.style.background = '#059669';
                btnFes.style.color = '#FFFFFF';
                btnFea.style.background = 'transparent';
                btnFea.style.color = '#CBD5E1';
            } else {
                gridFes.style.display = 'none';
                gridFea.style.display = 'grid';
                btnFea.style.background = '#0284C7';
                btnFea.style.color = '#FFFFFF';
                btnFes.style.background = 'transparent';
                btnFes.style.color = '#CBD5E1';
            }
        }

        // Alternar vista de tarifas públicas en Landing Invitado (SOL-0342)
        function switchGuestPackLine(line) {
            const boxFes = document.getElementById('packLineFES');
            const boxFea = document.getElementById('packLineFEA');
            const btnFes = document.getElementById('btnToggleLineFesGuest');
            const btnFea = document.getElementById('btnToggleLineFeaGuest');

            if (!boxFes || !boxFea || !btnFes || !btnFea) return;

            if (line === 'FES') {
                boxFes.style.display = 'grid';
                boxFea.style.display = 'none';
                btnFes.style.background = '#059669';
                btnFes.style.color = '#FFFFFF';
                btnFes.style.border = '1px solid rgba(52,211,153,0.6)';
                btnFea.style.background = 'rgba(255,255,255,0.06)';
                btnFea.style.color = '#CBD5E1';
                btnFea.style.border = '1px solid rgba(255,255,255,0.18)';
            } else {
                boxFes.style.display = 'none';
                boxFea.style.display = 'grid';
                btnFea.style.background = '#0284C7';
                btnFea.style.color = '#FFFFFF';
                btnFea.style.border = '1px solid rgba(56,189,248,0.6)';
                btnFes.style.background = 'rgba(255,255,255,0.06)';
                btnFes.style.color = '#CBD5E1';
                btnFes.style.border = '1px solid rgba(255,255,255,0.18)';
            }
        }

        // Alternar vista dentro del Modal de Compra
        function switchModalPackLine(line) {
            const boxFes = document.getElementById('modalPacksFES');
            const boxFea = document.getElementById('modalPacksFEA');
            const btnFes = document.getElementById('modalLineFesBtn');
            const btnFea = document.getElementById('modalLineFeaBtn');

            if (line === 'FES') {
                boxFes.style.display = 'grid';
                boxFea.style.display = 'none';
                btnFes.style.background = '#059669';
                btnFes.style.color = '#FFFFFF';
                btnFea.style.background = 'transparent';
                btnFea.style.color = '#CBD5E1';
                selectCheckoutPack('PACK_FES_200');
            } else {
                boxFes.style.display = 'none';
                boxFea.style.display = 'grid';
                btnFea.style.background = '#0284C7';
                btnFea.style.color = '#FFFFFF';
                btnFes.style.background = 'transparent';
                btnFes.style.color = '#CBD5E1';
                selectCheckoutPack('PACK_FEA_200');
            }
        }

        const PACK_TOTALS = {
            // Línea FES
            'PACK_FES_10': { neto: 19900, total: 23681, label: '$23.681 CLP (IVA incl.)' },
            'PACK_FES_50': { neto: 84500, total: 100555, label: '$100.555 CLP (IVA incl.)' },
            'PACK_FES_200': { neto: 258000, total: 307020, label: '$307.020 CLP (IVA incl.)' },
            'PACK_FES_500': { neto: 495000, total: 589050, label: '$589.050 CLP (IVA incl.)' },

            // Línea FEA
            'PACK_FEA_10': { neto: 39900, total: 47481, label: '$47.481 CLP (IVA incl.)' },
            'PACK_FEA_50': { neto: 174500, total: 207655, label: '$207.655 CLP (IVA incl.)' },
            'PACK_FEA_200': { neto: 558000, total: 664020, label: '$664.020 CLP (IVA incl.)' },
            'PACK_FEA_500': { neto: 995000, total: 1184050, label: '$1.184.050 CLP (IVA incl.)' },

            // Retrocompatibilidad
            'PACK_10': { neto: 39900, total: 47481, label: '$47.481 CLP (IVA incl.)' },
            'PACK_50': { neto: 174500, total: 207655, label: '$207.655 CLP (IVA incl.)' },
            'PACK_200': { neto: 558000, total: 664020, label: '$664.020 CLP (IVA incl.)' },
            'PACK_500': { neto: 995000, total: 1184050, label: '$1.184.050 CLP (IVA incl.)' }
        };

        function openRechargeModal(preselectedPack = 'PACK_FES_200') {
            if (typeof IS_GUEST_USER !== 'undefined' && IS_GUEST_USER) {
                window.location.href = 'login.php?redirect=' + encodeURIComponent('empresas.php?buy_pack=' + preselectedPack) + '&msg=b2b_auth_required';
                return;
            }
            const isFea = preselectedPack.indexOf('FEA') !== -1;
            switchModalPackLine(isFea ? 'FEA' : 'FES');
            selectCheckoutPack(preselectedPack);
            if (typeof resetB2BCheckoutButtonState === 'function') {
                resetB2BCheckoutButtonState(false);
            }
            document.getElementById('rechargeModal').style.display = 'flex';
        }

        function closeRechargeModal() {
            if (typeof resetB2BCheckoutButtonState === 'function') {
                resetB2BCheckoutButtonState(false);
            }
            document.getElementById('rechargeModal').style.display = 'none';
        }

        function selectCheckoutPack(packKey) {
            // Mapear claves legacy
            if (packKey === 'PACK_10') packKey = 'PACK_FEA_10';
            if (packKey === 'PACK_50') packKey = 'PACK_FEA_50';
            if (packKey === 'PACK_200') packKey = 'PACK_FEA_200';
            if (packKey === 'PACK_500') packKey = 'PACK_FEA_500';

            selectedPackKey = packKey;
            const allPacks = ['PACK_FES_10', 'PACK_FES_50', 'PACK_FES_200', 'PACK_FES_500', 'PACK_FEA_10', 'PACK_FEA_50', 'PACK_FEA_200', 'PACK_FEA_500'];
            
            allPacks.forEach(k => {
                let idSuffix = '';
                if (k.startsWith('PACK_FES_')) idSuffix = 'PackFes' + k.replace('PACK_FES_', '');
                else if (k.startsWith('PACK_FEA_')) idSuffix = 'PackFea' + k.replace('PACK_FEA_', '');

                const label = document.getElementById('label' + idSuffix);
                const radio = label ? label.querySelector('input[type="radio"]') : null;
                if (label) {
                    if (k === packKey) {
                        label.style.borderColor = k.indexOf('FEA') !== -1 ? '#38BDF8' : '#34D399';
                        label.style.background = k.indexOf('FEA') !== -1 ? 'rgba(56, 189, 248, 0.16)' : 'rgba(16, 185, 129, 0.16)';
                        if (radio) radio.checked = true;
                    } else {
                        label.style.borderColor = 'rgba(148, 163, 184, 0.25)';
                        label.style.background = 'rgba(6, 14, 32, 0.85)';
                        if (radio) radio.checked = false;
                    }
                }
            });

            if (PACK_TOTALS[packKey]) {
                document.getElementById('checkoutTotalDisplay').textContent = PACK_TOTALS[packKey].label;
            }
        }

        function selectCheckoutGateway(gw) {
            selectedGateway = gw;
            const labelMP = document.getElementById('labelGatewayMP');
            const labelKhipu = document.getElementById('labelGatewayKhipu');
            const radioMP = labelMP ? labelMP.querySelector('input[type="radio"]') : null;
            const radioKhipu = labelKhipu ? labelKhipu.querySelector('input[type="radio"]') : null;

            if (gw === 'MERCADO_PAGO' && labelMP) {
                labelMP.style.borderColor = '#38BDF8';
                labelMP.style.background = 'rgba(56, 189, 248, 0.16)';
                if (labelKhipu) {
                    labelKhipu.style.borderColor = 'rgba(148, 163, 184, 0.25)';
                    labelKhipu.style.background = 'rgba(6, 14, 32, 0.85)';
                }
                if (radioMP) radioMP.checked = true;
                if (radioKhipu) radioKhipu.checked = false;
            } else if (labelKhipu) {
                labelKhipu.style.borderColor = '#818CF8';
                labelKhipu.style.background = 'rgba(129, 140, 248, 0.16)';
                if (labelMP) {
                    labelMP.style.borderColor = 'rgba(148, 163, 184, 0.25)';
                    labelMP.style.background = 'rgba(6, 14, 32, 0.85)';
                }
                if (radioKhipu) radioKhipu.checked = true;
                if (radioMP) radioMP.checked = false;
            }
        }

        function rechargePack(packType) {
            openRechargeModal(packType);
        }

        // SOL-0499: Recuperación bfcache en checkout B2B de bolsas de firmas
        let isB2BRedirectingToGateway = false;

        function resetB2BCheckoutButtonState(showRecoveryBanner) {
            isB2BRedirectingToGateway = false;
            const btn = document.getElementById('btnConfirmCheckout');
            const banner = document.getElementById('b2bCheckoutRecoveryBanner');
            if (banner) {
                banner.style.display = showRecoveryBanner ? 'block' : 'none';
            }
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = showRecoveryBanner
                    ? '<i class="fas fa-redo-alt"></i> Reintentar Pago Seguro'
                    : '<i class="fas fa-lock"></i> Continuar al Pago Seguro';
            }
        }

        window.addEventListener('pageshow', (ev) => {
            const btn = document.getElementById('btnConfirmCheckout');
            if ((ev && ev.persisted) || isB2BRedirectingToGateway) {
                if (isB2BRedirectingToGateway || (btn && btn.disabled)) {
                    resetB2BCheckoutButtonState(true);
                }
            }
        });

        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible' && isB2BRedirectingToGateway) {
                setTimeout(() => {
                    if (document.visibilityState === 'visible' && isB2BRedirectingToGateway) {
                        resetB2BCheckoutButtonState(true);
                    }
                }, 450);
            }
        });

        async function executePackCheckout() {
            if (!currentCompany || !currentCompany.id) {
                alert("Identificando empresa...");
                return;
            }

            const btn = document.getElementById('btnConfirmCheckout');
            btn.disabled = true;
            btn.innerHTML = `<i class="fas fa-spinner fa-spin"></i> Conectando con pasarela segura...`;

            try {
                const res = await fetch('api/index.php?action=b2b_recharge_bag', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        company_id: currentCompany.id,
                        pack_type: selectedPackKey,
                        gateway: selectedGateway
                    })
                });
                const json = await res.json();
                if (json.success) {
                    if (json.data && json.data.init_point) {
                        // Redirigir a Mercado Pago
                        isB2BRedirectingToGateway = true;
                        window.location.href = json.data.init_point;
                        return;
                    } else if (json.data && json.data.payment_url) {
                        // Redirigir a Khipu
                        isB2BRedirectingToGateway = true;
                        window.location.href = json.data.payment_url;
                        return;
                    } else if (json.data && json.data.saldo_nuevo !== undefined) {
                        // Modo simulador demo sin credenciales configuradas aún
                        resetB2BCheckoutButtonState(false);
                        alert(`✅ ¡Recarga Exitosa (Modo Simulación)!\n\n${json.data.message}\nNuevo Saldo: ${json.data.saldo_nuevo} firmas.`);
                        closeRechargeModal();
                        loadCompanyProfile();
                        return;
                    } else {
                        resetB2BCheckoutButtonState(false);
                        alert(json.data.message || "Orden de compra generada exitosamente.");
                        closeRechargeModal();
                        return;
                    }
                } else {
                    alert("Error en recarga: " + (json.error || 'No se pudo iniciar el pago'));
                    resetB2BCheckoutButtonState(true);
                }
            } catch (e) {
                alert("Error de comunicación con la pasarela de pagos: " + e.message);
                resetB2BCheckoutButtonState(true);
            }
        }

        function openCompanyModal() {
            if (typeof currentCompany === 'object' && currentCompany) {
                const setVal = (id, v) => { const el = document.getElementById(id); if (el && v !== undefined && v !== null) el.value = v; };
                setVal('cfgRazonSocial', currentCompany.razon_social || '');
                setVal('cfgRutEmpresa', currentCompany.rut || '');
                setVal('cfgGiro', currentCompany.giro || '');
                setVal('cfgRepNombre', currentCompany.rep_legal_nombre || '');
                setVal('cfgRepRut', currentCompany.rep_legal_rut || '');
                setVal('cfgRepEmail', currentCompany.rep_legal_email || '');

                const fes = parseInt(currentCompany.saldo_firmas_prepago || 0, 10);
                const fea = parseInt(currentCompany.saldo_firmas_fea || 0, 10);
                const used = parseInt(currentCompany.firmas_utilizadas || 0, 10);
                const elFes = document.getElementById('modalSaldoFes');
                const elFea = document.getElementById('modalSaldoFea');
                const elUsed = document.getElementById('modalPlanConsumo');
                if (elFes) elFes.textContent = `${fes} firmas`;
                if (elFea) elFea.textContent = `${fea} firmas`;
                if (elUsed) elUsed.textContent = `${used} firmas`;
            }
            document.getElementById('companyModal').style.display = 'flex';
        }

        function closeCompanyModal() {
            document.getElementById('companyModal').style.display = 'none';
        }

        async function saveCompanyData(e) {
            e.preventDefault();
            const payload = {
                company_id: (currentCompany && currentCompany.id) ? currentCompany.id : 0,
                razon_social: document.getElementById('cfgRazonSocial').value.trim(),
                rut: document.getElementById('cfgRutEmpresa').value.trim(),
                giro: document.getElementById('cfgGiro').value.trim(),
                rep_legal_nombre: document.getElementById('cfgRepNombre').value.trim(),
                rep_legal_rut: document.getElementById('cfgRepRut').value.trim(),
                rep_legal_email: document.getElementById('cfgRepEmail').value.trim()
            };

            try {
                const res = await fetch('api/index.php?action=b2b_update_company', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });
                const json = await res.json();
                if (!json.success) {
                    alert("Error al guardar configuración: " + (json.error || 'Error desconocido'));
                    return;
                }
                if (json.data) {
                    currentCompany = Object.assign({}, currentCompany, json.data);
                } else {
                    currentCompany = Object.assign({}, currentCompany, payload);
                }
                updateCompanyUI();
                closeCompanyModal();
                alert("✅ Datos de la empresa y representante legal guardados correctamente.");
            } catch (err) {
                alert("Error de conexión al guardar configuración: " + err.message);
            }
        }

        let cachedCompanyTemplates = [];

        // Cambiar plantilla seleccionada para emisión masiva
        function handleBatchTemplateChange() {
            const select = document.getElementById('selectBatchTemplate');
            const selectedOpt = select.options[select.selectedIndex];
            const isCustom = selectedOpt ? selectedOpt.getAttribute('data-type') === 'custom' : false;
            const btnClone = document.getElementById('btnCloneBatchTemplate');
            if (btnClone) {
                if (isCustom) {
                    btnClone.innerHTML = '<i class="fas fa-edit"></i> Editar Plantilla Propia';
                    btnClone.title = 'Editar el texto y variables de esta plantilla en tu repositorio privado';
                } else {
                    btnClone.innerHTML = '<i class="fas fa-copy"></i> Clonar y Editar como Plantilla de mi Empresa';
                    btnClone.title = 'Clonar esta plantilla oficial, personalizar sus cláusulas y guardarla como propia';
                }
            }
            console.log("Plantilla seleccionada para lote:", select.value);
        }

        // Clonar y personalizar plantilla oficial o editar plantilla propia (SOL-0347)
        async function cloneAndEditSelectedTemplate() {
            const select = document.getElementById('selectBatchTemplate');
            const slug = select.value;
            const selectedOpt = select.options[select.selectedIndex];
            const isCustom = selectedOpt ? selectedOpt.getAttribute('data-type') === 'custom' : false;

            if (isCustom) {
                // Editar plantilla propia existente
                const tplObj = cachedCompanyTemplates.find(t => String(t.id) === String(slug));
                if (tplObj) {
                    openTemplateEditor(tplObj);
                }
                return;
            }

            // Clonar plantilla oficial
            try {
                const res = await fetch(`api/index.php?action=b2b_get_official_template_clone&slug=${encodeURIComponent(slug)}`);
                const json = await res.json();
                if (json.success && json.data) {
                    const data = json.data;
                    const compName = (currentCompany && currentCompany.razon_social) ? currentCompany.razon_social : 'Mi Empresa';
                    
                    // Inyectar razón social y rut si están disponibles
                    let body = data.cuerpo_texto || '';
                    if (currentCompany && currentCompany.razon_social) {
                        body = body.replace(/\{\{EMPRESA_RAZON_SOCIAL\}\}/g, currentCompany.razon_social);
                    }
                    if (currentCompany && currentCompany.rut) {
                        body = body.replace(/\{\{EMPRESA_RUT\}\}/g, currentCompany.rut);
                    }

                    openTemplateEditor({
                        id: '',
                        titulo: `${data.titulo} - ${compName}`,
                        categoria: data.categoria || 'laboral',
                        cuerpo_texto: body
                    });
                } else {
                    alert("No se pudo obtener el texto base de la plantilla.");
                }
            } catch (err) {
                console.error("Error al clonar plantilla:", err);
                alert("Error al obtener la plantilla oficial para clonar: " + err.message);
            }
        }

        function closeB2BTemplatePreview() {
            const m = document.getElementById('modalB2BTemplatePreview');
            if (m) m.style.display = 'none';
        }

        async function openTemplateWizardPreview() {
            const select = document.getElementById('selectBatchTemplate');
            const slug = select.value;
            const selectedOpt = select.options[select.selectedIndex];
            const isCustom = selectedOpt ? selectedOpt.getAttribute('data-type') === 'custom' : false;

            const modal = document.getElementById('modalB2BTemplatePreview');
            const titleEl = document.getElementById('b2bPreviewTitle');
            const sheetEl = document.getElementById('b2bPreviewDocumentSheet');
            if (!modal || !titleEl || !sheetEl) return;

            titleEl.textContent = selectedOpt ? selectedOpt.textContent.trim() : 'Vista Previa de Plantilla';
            sheetEl.innerHTML = '<div style="text-align:center; padding:2rem; color:#64748B; font-family:Inter, sans-serif;"><i class="fas fa-spinner fa-spin"></i> Generando vista previa corporativa...</div>';
            modal.style.display = 'flex';

            let rawBody = '';
            try {
                if (isCustom) {
                    const tplObj = cachedCompanyTemplates.find(t => String(t.id) === String(slug));
                    if (tplObj) {
                        titleEl.textContent = tplObj.titulo || titleEl.textContent;
                        rawBody = tplObj.cuerpo_texto || '';
                    }
                } else {
                    const res = await fetch(`api/index.php?action=b2b_get_official_template_clone&slug=${encodeURIComponent(slug)}`);
                    const json = await res.json();
                    if (json.success && json.data) {
                        titleEl.textContent = json.data.titulo || titleEl.textContent;
                        rawBody = json.data.cuerpo_texto || '';
                    }
                }
            } catch (err) {
                sheetEl.innerHTML = '<div style="color:#DC2626; font-family:Inter, sans-serif;">Error al cargar la vista previa de la plantilla.</div>';
                return;
            }

            if (!rawBody) {
                sheetEl.innerHTML = '<div style="color:#64748B; font-family:Inter, sans-serif;">No se encontró texto base para esta plantilla.</div>';
                return;
            }

            // Reemplazar datos reales de la empresa conectada y fecha/ciudad de suscripción
            const compName = (currentCompany && currentCompany.razon_social) ? currentCompany.razon_social : 'TU EMPRESA SPA';
            const compRut = (currentCompany && currentCompany.rut) ? currentCompany.rut : '76.XXX.XXX-X';
            const repName = (currentCompany && currentCompany.rep_legal_nombre) ? currentCompany.rep_legal_nombre : 'Representante Legal';
            const todayEs = new Date().toLocaleDateString('es-CL', { day: 'numeric', month: 'long', year: 'numeric' });
            const docTitleClean = titleEl.textContent || 'Instrumento Legal Corporativo';

            let populated = rawBody
                .replace(/\{\{\s*EMPRESA_RAZON_SOCIAL\s*\}\}/gi, compName)
                .replace(/\{\{\s*EMPRESA_RUT\s*\}\}/gi, compRut)
                .replace(/\{\{\s*REPRESENTANTE_LEGAL\s*\}\}/gi, repName)
                .replace(/\{\{\s*CIUDAD_FIRMA\s*\}\}/gi, 'Santiago de Chile')
                .replace(/\{\{\s*FECHA_FIRMA\s*\}\}/gi, todayEs);

            // Separar bloque de firmas si viene en texto plano para renderizarlo en grilla CSS profesional 2 columnas
            const looksLikeHtml = /<[a-z][\s\S]*>/i.test(populated);
            let bodyPart = populated;
            let sigHtmlBlock = '';
            if (!looksLikeHtml) {
                const sigMatch = populated.match(/\n+(FIRMAS DE LAS PARTES Y FECHA DE SUSCRIPCIÓN|FIRMA DEL DECLARANTE Y FECHA DE SUSCRIPCIÓN)[\s\S]*$/);
                if (sigMatch) {
                    bodyPart = populated.slice(0, sigMatch.index);
                    const isUnilateralSig = sigMatch[1].indexOf('DECLARANTE') !== -1;
                    sigHtmlBlock = `
                        <div style="margin-top:2rem; padding-top:1.25rem; border-top:1px dashed #CBD5E1; font-family:Inter, sans-serif;">
                            <div style="font-size:0.78rem; font-weight:800; color:#0F2A4A; text-transform:uppercase; letter-spacing:0.6px; margin-bottom:0.4rem;">
                                ${sigMatch[1]}
                            </div>
                            <p style="font-size:0.82rem; color:#475569; margin:0 0 1.5rem; line-height:1.5;">
                                En comprobante y señal de íntegra aceptación, las partes suscriben electrónicamente el presente instrumento en <strong>Santiago de Chile</strong>, con fecha <strong>${todayEs}</strong>, quedando custodiado con sello criptográfico SHA-256 bajo la Ley N° 19.799.
                            </p>
                            <div style="display:grid; grid-template-columns: ${isUnilateralSig ? '1fr' : '1fr 1fr'}; gap:2rem; text-align:center;">
                                ${isUnilateralSig ? '' : `
                                <div style="padding-top:1.75rem;">
                                    <div style="border-top:1.5px solid #0F2A4A; width:85%; margin:0 auto 0.5rem;"></div>
                                    <div style="font-size:0.7rem; font-weight:800; color:#0284C7; text-transform:uppercase; letter-spacing:0.5px; margin-bottom:2px;">Firma Empleador / Empresa</div>
                                    <div style="font-size:0.85rem; font-weight:700; color:#0F2A4A;">${compName}</div>
                                    <div style="font-size:0.76rem; color:#475569;">Rep. Legal: ${repName}</div>
                                    <div style="font-size:0.74rem; color:#64748B;">RUT: ${compRut}</div>
                                    <div style="font-size:0.72rem; color:#94A3B8; margin-top:3px;">Fecha de firma: ${todayEs}</div>
                                </div>
                                `}
                                <div style="padding-top:1.75rem;">
                                    <div style="border-top:1.5px solid #0F2A4A; width:85%; margin:0 auto 0.5rem;"></div>
                                    <div style="font-size:0.7rem; font-weight:800; color:#059669; text-transform:uppercase; letter-spacing:0.5px; margin-bottom:2px;">${isUnilateralSig ? 'Firma del Declarante' : 'Firma Trabajador / Prestador / Contraparte'}</div>
                                    <div style="font-size:0.85rem; font-weight:700; color:#0F2A4A;"><span style="background:#E0F2FE; color:#0369A1; border:1px solid #BAE6FD; padding:1px 6px; border-radius:4px; font-family:ui-monospace, monospace; font-size:0.85em;">{{NOMBRE}}</span></div>
                                    <div style="font-size:0.76rem; color:#475569; margin-top:3px;">RUT: <span style="background:#E0F2FE; color:#0369A1; border:1px solid #BAE6FD; padding:1px 6px; border-radius:4px; font-family:ui-monospace, monospace; font-size:0.85em;">{{RUT}}</span></div>
                                    <div style="font-size:0.72rem; color:#94A3B8; margin-top:3px;">Fecha de firma: ${todayEs}</div>
                                </div>
                            </div>
                        </div>
                    `;
                }
            }

            let renderedHtml = looksLikeHtml
                ? bodyPart
                : bodyPart
                    .replace(/&/g, '&amp;')
                    .replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;')
                    .replace(/^((?:PRIMERO|SEGUNDO|TERCERO|CUARTO|QUINTO|SEXTO|SÉPTIMO|OCTAVO|NOVENO|DÉCIMO):?.*)$/gm, '<strong style="color:#0F2A4A; display:inline-block; margin-top:0.5rem;">$1</strong>')
                    .replace(/\n/g, '<br>');

            // Resaltar variables pendientes de nómina CSV {{VARIABLE}}
            renderedHtml = renderedHtml.replace(/\{\{([A-Z0-9_]+)\}\}/gi, '<span style="background:#E0F2FE; color:#0369A1; border:1px solid #BAE6FD; padding:1px 6px; border-radius:4px; font-family:ui-monospace, monospace; font-size:0.85em; font-weight:700;">{{$1}}</span>');

            sheetEl.innerHTML = `
                <div style="border-bottom:2px solid #0F2A4A; padding-bottom:0.85rem; margin-bottom:1.25rem; display:flex; justify-content:space-between; align-items:flex-end; flex-wrap:wrap; gap:0.5rem; font-family:Inter, sans-serif;">
                    <div>
                        <div style="font-size:0.72rem; text-transform:uppercase; letter-spacing:0.08em; color:#64748B; font-weight:700;">Tipo de Documento Corporativo</div>
                        <div style="font-size:1.1rem; font-weight:800; color:#0F2A4A;">${docTitleClean}</div>
                        <div style="font-size:0.82rem; font-weight:600; color:#475569; margin-top:2px;">Emitido por: ${compName} (${compRut}) &bull; Fecha: ${todayEs}</div>
                    </div>
                    <span style="background:#ECFDF5; color:#065F46; border:1px solid #A7F3D0; padding:3px 10px; border-radius:999px; font-size:0.72rem; font-weight:800;">BORRADOR DE PLANTILLA B2B</span>
                </div>
                <div style="font-size:0.93rem; line-height:1.7; color:#1E293B;">${renderedHtml}${sigHtmlBlock}</div>
            `;
        }

        // Descarga de CSV modelo según la plantilla seleccionada
        function downloadSampleCsv() {
            const select = document.getElementById('selectBatchTemplate');
            const slug = select.value;
            const selectedOpt = select.options[select.selectedIndex];
            const isCustom = selectedOpt ? selectedOpt.getAttribute('data-type') === 'custom' : false;

            let csvContent = "";
            let fileName = "planilla_modelo_" + slug + ".csv";

            if (isCustom) {
                // Obtener variables de la plantilla propia
                const tplObj = cachedCompanyTemplates.find(t => String(t.id) === String(slug));
                if (tplObj && Array.isArray(tplObj.variables) && tplObj.variables.length > 0) {
                    csvContent = tplObj.variables.map(v => v.toLowerCase()).join(',') + "\n";
                    // Fila de ejemplo
                    csvContent += tplObj.variables.map(v => {
                        const vl = v.toLowerCase();
                        if (vl.includes('rut')) return '14.234.567-6';
                        if (vl.includes('nombre')) return 'Patricio Alarcón Soto';
                        if (vl.includes('email') || vl.includes('correo')) return 'patricio.alarcon@empresa.cl';
                        if (vl.includes('telefono') || vl.includes('tel')) return '+56991122334';
                        if (vl.includes('sueldo') || vl.includes('monto') || vl.includes('renta')) return '750000';
                        if (vl.includes('cargo') || vl.includes('puesto')) return 'Operador Técnico';
                        return 'Ejemplo ' + v;
                    }).join(',') + "\n";
                } else {
                    csvContent = "nombre,rut,email,telefono,cargo,sueldo\nPatricio Alarcón Soto,14.234.567-6,patricio.alarcon@empresa.cl,+56991122334,Operador Técnico,750000\n";
                }
            } else if (slug === 'finiquito-laboral-mutuo-acuerdo') {
                csvContent = "nombre,rut,email,telefono,cargo,fecha_ingreso,fecha_egreso,monto_total_finiquito\n" +
                    "Patricio Alarcón Soto,14.234.567-6,patricio.alarcon@empresa.cl,+56991122334,Operador Técnico,01/03/2023,31/10/2026,1850000\n" +
                    "Daniela Morales Vega,16.789.012-1,daniela.morales@empresa.cl,+56987654321,Jefa de Turno,15/01/2022,31/10/2026,3400000\n";
            } else if (slug === 'prestacion-servicios-honorarios') {
                csvContent = "nombre,rut,email,telefono,servicio_descripcion,honorario_mensual_bruto,fecha_inicio\n" +
                    "Cristián Fuentes Parra,18.456.789-K,cristian.fuentes@empresa.cl,+56977889900,Asesoría en Transformación Digital,1200000,01/11/2026\n";
            } else if (slug === 'acuerdo-confidencialidad-nda') {
                csvContent = "nombre,rut,email,telefono,cargo,finalidad_reunion\n" +
                    "Marcela Silva Henríquez,19.123.456-1,marcela.silva@empresa.cl,+56966554433,Consultora Externa,Evaluación de Alianza Estratégica B2B\n";
            } else if (slug === 'contrato-arriendo-ley-21461') {
                csvContent = "nombre,rut,email,telefono,direccion_inmueble,canon_arriendo_mensual,meses_garantia\n" +
                    "Patricio Alarcón Soto,14.234.567-6,patricio.alarcon@empresa.cl,+56991122334,Av. Las Condes 1020 Depto 402,650000,1\n";
            } else if (slug === 'anexo-modificacion-contrato') {
                csvContent = "nombre,rut,email,telefono,fecha_contrato_original,fecha_vigencia,detalle_modificacion\n" +
                    "Patricio Alarcón Soto,14.234.567-6,patricio.alarcon@empresa.cl,+56991122334,01/03/2024,01/01/2027,Reajuste de sueldo base a $920.000 CLP y cambio a jornada de 40 horas semanales\n";
            } else if (slug === 'pacto-horas-extraordinarias') {
                csvContent = "nombre,rut,email,telefono,motivo_horas_extra,horas_max_dia,fecha_inicio,fecha_termino\n" +
                    "Patricio Alarcón Soto,14.234.567-6,patricio.alarcon@empresa.cl,+56991122334,Cierre contable y balance trimestral,2 horas diarias,01/01/2027,31/03/2027\n";
            } else if (slug === 'comprobante-feriado-legal') {
                csvContent = "nombre,rut,email,telefono,dias_habiles,fecha_salida,fecha_retorno,saldo_pendiente\n" +
                    "Patricio Alarcón Soto,14.234.567-6,patricio.alarcon@empresa.cl,+56991122334,10 dias habiles,05/01/2027,19/01/2027,5 dias habiles\n";
            } else if (slug === 'carta-amonestacion-laboral') {
                csvContent = "nombre,rut,email,telefono,fecha_hechos,hechos_amonestacion,norma_infringida\n" +
                    "Patricio Alarcón Soto,14.234.567-6,patricio.alarcon@empresa.cl,+56991122334,20/12/2026,Atraso reiterado injustificado en ingreso a turno,Art. 14 del Reglamento Interno RIOHS\n";
            } else if (slug === 'anexo-teletrabajo-ley-21220') {
                csvContent = "nombre,rut,email,telefono,distribucion_teletrabajo,lugar_teletrabajo,asignacion_teletrabajo,desconexion_horas\n" +
                    "Daniela Morales Vega,16.789.012-1,daniela.morales@empresa.cl,+56987654321,3 dias remotos y 2 presenciales,Domicilio particular registrado,$35.000 CLP mensuales,12 horas continuas\n";
            } else if (slug === 'constancia-odi-riesgos-ds44') {
                csvContent = "nombre,rut,email,telefono,cargo,riesgos_identificados,epp_entregados\n" +
                    "Cristián Fuentes Parra,18.456.789-K,cristian.fuentes@empresa.cl,+56977889900,Supervisor Faena,Caidas distinto nivel y riesgo electrico,Casco + Zapatos dielectricos + Chaleco reflectante\n";
            } else if (slug === 'acta-entrega-activos-ti') {
                csvContent = "nombre,rut,email,telefono,detalle_activos,valor_referencial\n" +
                    "Daniela Morales Vega,16.789.012-1,daniela.morales@empresa.cl,+56987654321,Notebook MacBook Pro M3 Serie C02XY123 + Cargador USB-C,$1.890.000 CLP\n";
            } else if (slug === 'consentimiento-datos-personales') {
                csvContent = "nombre,rut,email,telefono,categorias_datos,finalidad_datos\n" +
                    "Patricio Alarcón Soto,14.234.567-6,patricio.alarcon@empresa.cl,+56991122334,Datos identificatorios y huella biometrica,Control de asistencia autorizado ante la DT\n";
            } else if (slug === 'acuerdo-sla-dpa') {
                csvContent = "nombre,rut,email,telefono,disponibilidad_sla,penalidad_sla,alcance_dpa\n" +
                    "Marcela Silva Henríquez,19.123.456-1,marcela.silva@empresa.cl,+56966554433,99.9% mensual / Respuesta 2h,2% descuento por punto bajo SLA,Procesamiento de nominas bajo Ley 21.719\n";
            } else if (slug === 'declaracion-conflicto-intereses-compliance') {
                csvContent = "nombre,rut,email,telefono,modelo_prevencion,declaracion_vinculos\n" +
                    "Marcela Silva Henríquez,19.123.456-1,marcela.silva@empresa.cl,+56966554433,MPD Ley 20.393 y Ley 21.595,Sin conflictos de interes ni parentesco con contrapartes\n";
            } else if (slug === 'compraventa-bienes-muebles') {
                csvContent = "nombre,rut,email,telefono,detalle_bienes,precio_total,garantia_bienes\n" +
                    "Cristián Fuentes Parra,18.456.789-K,cristian.fuentes@empresa.cl,+56977889900,10 Estaciones de Trabajo Industriales Dell,$8.500.000 CLP + IVA,12 meses por defectos de fabrica\n";
            } else if (slug === 'orden-compra-aceptacion-comercial') {
                csvContent = "nombre,rut,email,telefono,numero_oc,alcance_propuesta,monto_total,plazo_entrega\n" +
                    "Marcela Silva Henríquez,19.123.456-1,marcela.silva@empresa.cl,+56966554433,OC-2026-089,Implementacion ERP Modulos Finanzas y RRHH,$4.200.000 CLP + IVA,45 dias corridos\n";
            } else {
                // Por defecto Contrato Individual de Trabajo
                csvContent = "nombre,rut,email,telefono,cargo,sueldo\n" +
                    "Patricio Alarcón Soto,14.234.567-6,patricio.alarcon@empresa.cl,+56991122334,Operador Técnico,750000\n" +
                    "Daniela Morales Vega,16.789.012-1,daniela.morales@empresa.cl,+56987654321,Jefa de Turno,1200000\n" +
                    "Cristián Fuentes Parra,18.456.789-K,cristian.fuentes@empresa.cl,+56977889900,Supervisor Faena,950000\n" +
                    "Marcela Silva Henríquez,19.123.456-1,marcela.silva@empresa.cl,+56966554433,Prevencionista de Riesgos,1100000\n";
            }
            
            const blob = new Blob(["\uFEFF" + csvContent], { type: 'text/csv;charset=utf-8;' });
            const link = document.createElement("a");
            link.href = URL.createObjectURL(blob);
            link.download = fileName;
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
        }

        // Modal de simulación y prueba piloto B2B (SOL-0121 / SOL-0346)
        function openSimulationModal() {
            // El correo prioritario debe ser SIEMPRE el del usuario autenticado que está realizando la simulación
            const defaultEmail = CURRENT_USER_EMAIL || currentCompany.rep_legal_email || '';
            document.getElementById('simEmail').value = defaultEmail;
            
            // Opcional: Si el usuario tiene nombre, sugerirlo en el colaborador o dejar el de muestra
            if (CURRENT_USER_NAME.trim() && !document.getElementById('simWorkerName').value) {
                document.getElementById('simWorkerName').value = CURRENT_USER_NAME.trim();
            }
            
            document.getElementById('simulationModal').style.display = 'flex';
        }

        function closeSimulationModal() {
            document.getElementById('simulationModal').style.display = 'none';
        }

        async function executeSimulationBatch() {
            const email = document.getElementById('simEmail').value.trim();
            if (!email || !email.includes('@')) {
                alert("Por favor ingresa un correo electrónico válido para recibir el documento de prueba.");
                document.getElementById('simEmail').focus();
                return;
            }

            const nombre = document.getElementById('simWorkerName').value.trim() || 'Patricio Alarcón Soto';
            const rut = document.getElementById('simWorkerRut').value.trim() || '14.234.567-6';
            const cargo = document.getElementById('simWorkerCargo').value.trim() || 'Operador Técnico';
            const sueldo = document.getElementById('simWorkerSueldo').value.trim() || '750.000';

            const btn = document.getElementById('btnExecuteSimulation');
            btn.disabled = true;
            btn.innerHTML = `<i class="fas fa-spinner fa-spin"></i> Generando y despachando piloto...`;

            try {
                const sampleRows = [{
                    nombre: nombre,
                    rut: rut,
                    email: email, // Enviar al email corporativo de prueba
                    telefono: '+56984180479',
                    cargo: cargo,
                    sueldo: sueldo
                }];

                const title = "🧪 Piloto de Ensayo - " + new Date().toLocaleDateString('es-CL') + " " + new Date().toLocaleTimeString('es-CL', {hour: '2-digit', minute:'2-digit'});
                
                // 1. Subir lote como simulación
                const selectedSlug = document.getElementById('selectBatchTemplate') ? document.getElementById('selectBatchTemplate').value : 'contrato-individual-trabajo';
                const payloadUpload = {
                    titulo: title,
                    template_slug: selectedSlug,
                    tipo_firma: selectedBatchCertType || 'FES',
                    rows: sampleRows,
                    company: currentCompany,
                    is_simulation: 1,
                    simulation_email: email
                };

                const resUp = await fetch('api/index.php?action=b2b_upload_batch', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payloadUpload)
                });
                const jsonUp = await resUp.json();

                if (!jsonUp.success || !jsonUp.data.batch) {
                    alert("Error creando lote piloto: " + (jsonUp.error || 'Error desconocido'));
                    btn.disabled = false;
                    btn.innerHTML = `<i class="fas fa-paper-plane"></i> Generar y Enviar Piloto a Mi Correo`;
                    return;
                }

                const simBatch = jsonUp.data.batch;

                // 2. Firmar y generar automáticamente el documento piloto sin descontar saldo
                const resSign = await fetch('api/index.php?action=b2b_sign_batch', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        batch_id: simBatch.batch_id,
                        rep_legal: {
                            nombre: currentCompany.rep_legal_nombre || CURRENT_USER_NAME || 'Representante Legal',
                            rut: currentCompany.rep_legal_rut || '17.297.004-4',
                            email: email
                        }
                    })
                });
                const jsonSign = await resSign.json();

                closeSimulationModal();
                btn.disabled = false;
                btn.innerHTML = `<i class="fas fa-paper-plane"></i> Generar y Enviar Piloto a Mi Correo`;

                if (jsonSign.success) {
                    alert(`🎉 ¡Simulación Piloto Ejecutada Exitosamente!\n\n` +
                          `• Hemos generado el contrato de prueba con marca de agua.\n` +
                          `• Te enviamos el correo a ${email} con el enlace para revisar y probar la firma.\n` +
                          `• Saldo consumido: 0 firmas (Tu bolsa se mantiene intacta).\n\n` +
                          `Cuando estés listo, puedes cargar tu nómina definitiva.`);
                    
                    currentBatch = simBatch;
                    renderBatchUI(currentBatch);
                    loadCompanyProfile(); // Actualizar historial con badge de simulación
                } else {
                    alert("Aviso en la emisión del piloto: " + (jsonSign.error || 'Verifica la consola'));
                }

            } catch (err) {
                alert("Error ejecutando simulación: " + err.message);
                btn.disabled = false;
                btn.innerHTML = `<i class="fas fa-paper-plane"></i> Generar y Enviar Piloto a Mi Correo`;
            }
        }

        // Carga de muestra automática legacy (redirigido a modal de simulación)
        function loadSampleData() {
            openSimulationModal();
        }

        // Manejo de archivo subido
        function handleExcelUpload(e) {
            const file = e.target.files[0];
            if (!file) return;

            Papa.parse(file, {
                header: true,
                skipEmptyLines: true,
                dynamicTyping: false,
                complete: function(results) {
                    if (!results.data || results.data.length === 0) {
                        alert("No se detectaron registros en el archivo CSV.");
                        return;
                    }
                    const title = "Lote " + file.name.replace(/\.[^/.]+$/, "") + " - " + new Date().toLocaleDateString('es-CL');
                    uploadBatchToServer(title, results.data);
                },
                error: function(err) {
                    alert("Error leyendo archivo CSV: " + err.message);
                }
            });
        }

        // Enviar batch a la API backend
        async function uploadBatchToServer(titulo, rows) {
            try {
                const selectedSlug = document.getElementById('selectBatchTemplate') ? document.getElementById('selectBatchTemplate').value : 'contrato-individual-trabajo';
                document.getElementById('batchStatusFooter').textContent = 'Procesando lote y validando RUTs en el servidor...';
                const payload = {
                    titulo: titulo,
                    template_slug: selectedSlug,
                    tipo_firma: selectedBatchCertType,
                    rows: rows,
                    company: currentCompany
                };

                const res = await fetch('api/index.php?action=b2b_upload_batch', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });
                const json = await res.json();

                if (!json.success) {
                    alert("Error al procesar lote: " + (json.error || 'Error desconocido'));
                    return;
                }

                currentBatch = json.data.batch;
                renderBatchUI(currentBatch);
                loadCompanyProfile(); // Refrescar historial

            } catch (e) {
                alert("Error de conexión al subir lote B2B: " + e.message);
            }
        }

        // Renderizar vista del lote
        function renderBatchUI(batch) {
            document.getElementById('batchTitleHeader').textContent = batch.titulo;
            document.getElementById('validCountPill').innerHTML = `<i class="fas fa-check-circle"></i> ${batch.valid_records} Válidos`;
            document.getElementById('invalidCountPill').innerHTML = `<i class="fas fa-exclamation-triangle"></i> ${batch.invalid_records} Inválidos`;
            document.getElementById('totalRecordsText').textContent = `Total: ${batch.total_records} registros`;

            const tbody = document.getElementById('parsedTableBody');
            tbody.innerHTML = batch.items.map(r => `
                <tr style="border-bottom: 1px solid rgba(148,163,184,0.16); background: ${r.is_valid ? 'rgba(8,18,40,0.65)' : 'rgba(244,63,94,0.14)'};">
                    <td style="padding:0.75rem; color:#94A3B8;">#${r.fila_num}</td>
                    <td style="padding:0.75rem; font-weight:700; color:#FFFFFF;">${r.colaborador_nombre}</td>
                    <td style="padding:0.75rem; font-family:monospace; color:#BAE6FD;">${r.colaborador_rut}</td>
                    <td style="padding:0.75rem; color:#CBD5E1;">${r.colaborador_email || '-'}</td>
                    <td style="padding:0.75rem; color:#CBD5E1;">${r.colaborador_telefono || '-'}</td>
                    <td style="padding:0.75rem; color:#E2E8F0;">${r.cargo || '-'}</td>
                    <td style="padding:0.75rem; color:#FFFFFF; font-weight:600;">$${r.sueldo || '-'}</td>
                    <td style="padding:0.75rem; text-align:center;">
                        ${r.is_valid ? 
                            `<span style="background:rgba(16,185,129,0.2); color:#6EE7B7; border:1px solid rgba(52,211,153,0.45); font-weight:800; font-size:0.75rem; padding:3px 9px; border-radius:6px;">
                                <i class="fas fa-check"></i> ${r.status === 'FIRMADO' ? 'FIRMADO' : 'RUT Válido'}
                            </span>` : 
                            `<span style="background:rgba(244,63,94,0.2); color:#FDA4AF; border:1px solid rgba(251,113,133,0.45); font-weight:800; font-size:0.75rem; padding:3px 9px; border-radius:6px;" title="${r.error_detalle}">
                                <i class="fas fa-times"></i> ${r.error_detalle || 'Error'}
                            </span>`
                        }
                    </td>
                </tr>
            `).join('');

            document.getElementById('parsedWrap').style.display = 'block';
            document.getElementById('btnExportDt').disabled = false;
            document.getElementById('btnSignBatch').disabled = (batch.valid_records === 0);
            document.getElementById('batchStatusFooter').textContent = `Lote #${batch.batch_id} listo. Haz clic en "Firmar Lote con 1 Clic" para emitir todos los contratos certificados.`;
            document.getElementById('parsedWrap').scrollIntoView({ behavior: 'smooth' });
        }

        // Confirmar y firmar el lote en 1 clic
        async function signBatchConfirm() {
            if (!currentBatch || !currentBatch.batch_id) {
                alert("No hay ningún lote activo cargado.");
                return;
            }

            const tipoFirma = (currentBatch.tipo_firma || selectedBatchCertType || 'FES').toUpperCase();
            const tipoLabel = tipoFirma === 'FEA' ? 'Firma Avanzada ClaveÚnica (FEA)' : 'Firma Simple (FES)';
            const saldoCol = tipoFirma === 'FEA' ? 'saldo_firmas_fea' : 'saldo_firmas_prepago';
            const saldoDisp = parseInt(currentCompany[saldoCol] || 0);
            const modalidad = (currentCompany.modalidad_cobro || 'PREPAGO').toUpperCase();

            // Validación de saldo preventivo en UI
            if (modalidad === 'PREPAGO' && saldoDisp < currentBatch.valid_records) {
                alert(`Saldo insuficiente de ${tipoLabel}:\nTienes ${saldoDisp} firmas disponibles y necesitas ${currentBatch.valid_records} para este lote.\n\nPor favor, recarga un pack de ${tipoLabel} para continuar.`);
                openRechargeModal(tipoFirma === 'FEA' ? 'PACK_FEA_50' : 'PACK_FES_50');
                return;
            }

            if (!confirm(`¿Confirmas la emisión y firma masiva en 1 Clic con ${tipoLabel} para los ${currentBatch.valid_records} contratos válidos de este lote a nombre de ${currentCompany.razon_social}?`)) {
                return;
            }

            const btn = document.getElementById('btnSignBatch');
            const originalText = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = `<i class="fas fa-spinner fa-spin"></i> Emitiendo contratos y firmando...`;

            try {
                const res = await fetch('api/index.php?action=b2b_sign_batch', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        batch_id: currentBatch.batch_id,
                        rep_legal: {
                            nombre: currentCompany.rep_legal_nombre,
                            rut: currentCompany.rep_legal_rut,
                            email: currentCompany.rep_legal_email
                        }
                    })
                });
                const json = await res.json();

                if (!json.success) {
                    alert("Error al firmar lote: " + (json.error || 'Error desconocido'));
                    return;
                }

                if (json.data && json.data.requires_spot_redirect && json.data.spot_signup_url) {
                    alert(`🔐 Lote #${json.data.batch_id} preparado (${json.data.signed_count} documentos).\n\nSerás redirigido a FirmaYa (ClaveÚnica + PIN de 2 caracteres) para firmar TODOS los documentos del lote en un solo acto.`);
                    window.location.href = json.data.spot_signup_url;
                    return;
                }

                alert(`✅ ¡Lote Firmado Exitosamente!\n\nSe emitieron ${json.data.signed_count} contratos de trabajo con certificación legal.\nSe convocó a cada trabajador por correo para completar su firma.`);
                loadCompanyProfile(); // Actualizar tabla de historial

                // Actualizar visualmente la tabla
                currentBatch.items.forEach(item => {
                    if (item.is_valid) item.status = 'FIRMADO';
                });
                renderBatchUI(currentBatch);

            } catch (e) {
                alert("Error de comunicación con el motor de firma: " + e.message);
            } finally {
                btn.disabled = false;
                btn.innerHTML = originalText;
            }
        }

        // Exportar a Libro Digital DT
        function exportCurrentBatchDt() {
            if (!currentBatch || !currentBatch.batch_id) {
                alert("Carga un lote antes de exportar.");
                return;
            }
            window.location.href = `api/index.php?action=b2b_export_dt&batch_id=${currentBatch.batch_id}`;
        }

        // Alternar modo de emisión: Planilla dinámica vs Difusión Masiva PDF
        function switchEmisionMode(mode) {
            const btnA = document.getElementById('btnModeSpreadsheet');
            const btnB = document.getElementById('btnModeBroadcast');
            const wrapA = document.getElementById('modeSpreadsheetWrap');
            const wrapB = document.getElementById('modeBroadcastWrap');

            if (mode === 'broadcast') {
                btnA.classList.remove('active');
                btnB.classList.add('active');
                wrapA.style.display = 'none';
                wrapB.style.display = 'block';
            } else {
                btnB.classList.remove('active');
                btnA.classList.add('active');
                wrapB.style.display = 'none';
                wrapA.style.display = 'block';
            }
        }

        // ==========================================
        // FUNCIONES DE DIFUSIÓN MASIVA DE PDF ÚNICO
        // ==========================================
        let broadcastPdfFile = null;
        let broadcastPdfBase64 = null;
        let broadcastWorkers = [];

        async function handleBroadcastPdfUpload(e) {
            const file = e.target.files[0];
            if (!file) return;

            if (file.type !== 'application/pdf' && !file.name.toLowerCase().endsWith('.pdf')) {
                alert("Por favor selecciona un archivo PDF válido.");
                e.target.value = '';
                return;
            }

            if (file.size > 15 * 1024 * 1024) {
                alert(`El archivo PDF supera el límite máximo de 15 MB (${(file.size / 1024 / 1024).toFixed(2)} MB). Comprímelo antes de subirlo.`);
                e.target.value = '';
                return;
            }

            try {
                const buf = await file.slice(0, 4096).arrayBuffer();
                const head = new TextDecoder('latin1').decode(buf.slice(0, 8));
                if (!head.startsWith('%PDF')) {
                    alert("El archivo seleccionado no tiene un encabezado PDF válido.");
                    e.target.value = '';
                    return;
                }
            } catch (_) {}

            broadcastPdfFile = file;
            document.getElementById('broadcastPdfNameText').textContent = file.name;
            document.getElementById('broadcastPdfInfoText').textContent = `Tamaño: ${(file.size / 1024 / 1024).toFixed(2)} MB | Listo para emitir`;

            const reader = new FileReader();
            reader.onload = function(evt) {
                const base64 = evt.target.result.split(',')[1];
                broadcastPdfBase64 = base64;
                checkBroadcastReady();
            };
            reader.readAsDataURL(file);
        }

        function handleBroadcastCsvUpload(e) {
            const file = e.target.files[0];
            if (!file) return;

            Papa.parse(file, {
                header: true,
                skipEmptyLines: true,
                dynamicTyping: false,
                complete: function(results) {
                    if (!results.data || results.data.length === 0) {
                        alert("No se detectaron registros en la nómina.");
                        return;
                    }
                    parseBroadcastWorkers(results.data, file.name);
                },
                error: function(err) {
                    alert("Error leyendo nómina CSV: " + err.message);
                }
            });
        }

        function parseBroadcastWorkers(data, fileName = '') {
            broadcastWorkers = [];
            data.forEach((row, i) => {
                const nombre = row.nombre || row.NOMBRE || row.colaborador || row.trabajador || '';
                const rut = row.rut || row.RUT || row.run || '';
                const email = row.email || row.EMAIL || row.correo || '';
                const telefono = row.telefono || row.TELEFONO || row.whatsapp || row.celular || '';
                const cargo = row.cargo || row.CARGO || row.puesto || 'Colaborador';

                if (nombre.trim() && rut.trim()) {
                    broadcastWorkers.push({
                        nombre: nombre.trim(),
                        rut: rut.trim(),
                        email: email.trim(),
                        telefono: telefono.trim(),
                        cargo: cargo.trim()
                    });
                }
            });

            if (broadcastWorkers.length === 0) {
                alert("No se encontraron registros válidos con 'nombre' y 'rut'.");
                return;
            }

            document.getElementById('broadcastCsvNameText').textContent = fileName ? `Nómina: ${fileName}` : `${broadcastWorkers.length} Colaboradores cargados`;
            document.getElementById('broadcastCsvInfoText').textContent = `${broadcastWorkers.length} colaboradores listos para recibir y firmar`;

            renderBroadcastWorkersPreview();
            checkBroadcastReady();
        }

        function downloadBroadcastSampleCsv() {
            const csv = "nombre,rut,email,telefono,cargo\r\n" +
                        "Patricio Alarcón Soto,14.234.567-6,patricio.alarcon@empresa.cl,+56991122334,Operador Técnico\r\n" +
                        "Daniela Morales Vega,16.789.012-1,daniela.morales@empresa.cl,+56987654321,Jefa de Turno\r\n" +
                        "Cristián Fuentes Parra,18.456.789-K,cristian.fuentes@empresa.cl,+56977889900,Supervisor Faena\r\n" +
                        "Marcela Silva Henríquez,19.123.456-1,marcela.silva@empresa.cl,+56966554433,Prevencionista de Riesgos\r\n";
            const blob = new Blob(["\uFEFF" + csv], { type: 'text/csv;charset=utf-8;' });
            const link = document.createElement("a");
            link.href = URL.createObjectURL(blob);
            link.download = "nomina_trabajadores_difusion.csv";
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
        }

        function loadBroadcastSampleData() {
            const sampleData = [
                { nombre: 'Patricio Alarcón Soto', rut: '14.234.567-6', email: 'patricio.alarcon@empresa.cl', telefono: '+56991122334', cargo: 'Operador Técnico' },
                { nombre: 'Daniela Morales Vega', rut: '16.789.012-1', email: 'daniela.morales@empresa.cl', telefono: '+56987654321', cargo: 'Jefa de Turno' },
                { nombre: 'Cristián Fuentes Parra', rut: '18.456.789-K', email: 'cristian.fuentes@empresa.cl', telefono: '+56977889900', cargo: 'Supervisor Faena' },
                { nombre: 'Marcela Silva Henríquez', rut: '19.123.456-1', email: 'marcela.silva@empresa.cl', telefono: '+56966554433', cargo: 'Prevencionista de Riesgos' }
            ];
            parseBroadcastWorkers(sampleData, "Muestra Corporativa (4 trabajadores)");
        }

        function renderBroadcastWorkersPreview() {
            const tbody = document.getElementById('broadcastWorkersTbody');
            tbody.innerHTML = broadcastWorkers.map((w, idx) => `
                <tr style="border-bottom:1px solid rgba(148,163,184,0.16);">
                    <td style="padding:8px 12px; color:#94A3B8;">${idx + 1}</td>
                    <td style="padding:8px 12px; font-weight:700; color:#FFFFFF;">${w.nombre}</td>
                    <td style="padding:8px 12px; font-family:monospace; color:#BAE6FD;">${w.rut}</td>
                    <td style="padding:8px 12px; color:#CBD5E1;">${w.email || '-'}</td>
                    <td style="padding:8px 12px; color:#CBD5E1;">${w.telefono || '-'}</td>
                    <td style="padding:8px 12px; color:#E2E8F0;">${w.cargo || '-'}</td>
                </tr>
            `).join('');

            document.getElementById('broadcastTotalWorkersHeader').textContent = `${broadcastWorkers.length} Colaboradores en Nómina`;
        }

        function checkBroadcastReady() {
            const previewWrap = document.getElementById('broadcastPreviewWrap');
            if (broadcastPdfBase64 && broadcastWorkers.length > 0) {
                previewWrap.style.display = 'block';
                previewWrap.scrollIntoView({ behavior: 'smooth' });
            }
        }

        async function submitBroadcastBatch() {
            if (!broadcastPdfBase64) {
                alert("Debes cargar el archivo PDF antes de emitir.");
                return;
            }
            if (broadcastWorkers.length === 0) {
                alert("Debes cargar la nómina de colaboradores.");
                return;
            }

            const docTitle = document.getElementById('broadcastDocTitle').value.trim() || 'Documento Corporativo';
            const categoria = document.getElementById('broadcastDocCategory').value;

            // Validar saldo prepago disponible según línea FES vs FEA
            const tipoFirma = (selectedBroadcastCertType || 'FES').toUpperCase();
            const tipoLabel = tipoFirma === 'FEA' ? 'Firma Avanzada ClaveÚnica (FEA)' : 'Firma Simple (FES)';
            const saldoCol = tipoFirma === 'FEA' ? 'saldo_firmas_fea' : 'saldo_firmas_prepago';
            const saldoDisp = parseInt(currentCompany[saldoCol] || 0);
            const modalidad = (currentCompany.modalidad_cobro || 'PREPAGO').toUpperCase();

            if (modalidad === 'PREPAGO' && saldoDisp < broadcastWorkers.length) {
                alert(`Saldo insuficiente de ${tipoLabel}:\nTienes ${saldoDisp} firmas disponibles y necesitas ${broadcastWorkers.length} para esta nómina.\n\nPor favor, recarga una bolsa de firmas de ${tipoLabel} para continuar.`);
                openRechargeModal(tipoFirma === 'FEA' ? 'PACK_FEA_50' : 'PACK_FES_50');
                return;
            }

            if (!confirm(`¿Confirmas la emisión y difusión masiva con ${tipoLabel}?\n\n• Documento: "${docTitle}" (${broadcastPdfFile ? broadcastPdfFile.name : 'PDF'})\n• Destinatarios: ${broadcastWorkers.length} colaboradores\n• Créditos a descontar: ${broadcastWorkers.length} firma(s) ${tipoFirma}\n\nImportante: Una vez que exista al menos una firma estampada, los documentos son inmutables (Ley N° 19.799) y no podrán eliminarse.`)) {
                return;
            }

            const btn = document.getElementById('btnEmitBroadcast');
            const originalText = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = `<i class="fas fa-spinner fa-spin"></i> Emitiendo, certificando y despachando...`;

            try {
                const payload = {
                    company_id: currentCompany.id,
                    user_id: currentCompany.user_id,
                    titulo: docTitle,
                    categoria: categoria,
                    tipo_firma: tipoFirma,
                    pdf_base64: broadcastPdfBase64,
                    file_name: broadcastPdfFile ? broadcastPdfFile.name : 'documento.pdf',
                    workers: broadcastWorkers,
                    rep_legal: {
                        nombre: currentCompany.rep_legal_nombre,
                        rut: currentCompany.rep_legal_rut,
                        email: currentCompany.rep_legal_email
                    }
                };

                const res = await fetch('api/index.php?action=b2b_broadcast_pdf', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });
                const json = await res.json();

                if (!json.success) {
                    alert("Error en la emisión masiva: " + (json.error || 'Error desconocido'));
                    return;
                }

                alert(`✅ ¡Difusión Masiva Emitida con Éxito!\n\n${json.data.message}\n\nLote ID: #${json.data.batch_id}\nSe han enviado las notificaciones de firma y los expedientes digitales han sido actualizados.`);
                
                // Recargar perfil de empresa (saldo e historial)
                await loadCompanyProfile();

                // Cambiar a la pestaña de expedientes para visualizar las carpetas
                switchB2BTab('expediente', document.querySelector("button[onclick*='expediente']"));

            } catch (e) {
                alert("Error de conexión con el servidor: " + e.message);
            } finally {
                btn.disabled = false;
                btn.innerHTML = originalText;
            }
        }

        // ==========================================
        // FUNCIONALIDADES PASO 2: PESTAÑAS, EXPEDIENTES, PLANTILLAS & WHATSAPP
        // ==========================================
        let allWorkerFolders = [];

        function switchB2BTab(tabId, btn) {
            document.querySelectorAll('.sn-b2b-tabs-bar .tab-btn-b2b').forEach(b => b.classList.remove('active'));
            document.querySelectorAll('.b2b-tab-pane').forEach(p => p.classList.remove('active'));

            if (btn) btn.classList.add('active');
            const target = document.getElementById('pane_' + tabId);
            if (target) target.classList.add('active');

            if (tabId === 'plantillas') loadCompanyTemplates();
            if (tabId === 'expediente') loadWorkerFolders();
            if (tabId === 'whatsapp') {
                if (currentCompany.whatsapp_phone) {
                    document.getElementById('cfgWaPhone').value = currentCompany.whatsapp_phone;
                }
                loadCompanyWhatsAppQr();
            } else {
                stopWhatsAppPolling();
            }
        }

        // Cargar plantillas propias
        async function loadCompanyTemplates() {
            if (!currentCompany || !currentCompany.id) return;
            try {
                const res = await fetch(`api/index.php?action=b2b_get_company_templates&company_id=${currentCompany.id}`);
                const json = await res.json();
                const container = document.getElementById('companyTemplatesList');
                const optGroup = document.getElementById('optgroupCustomTemplates');

                if (json.success && json.data) {
                    cachedCompanyTemplates = json.data;

                    // Actualizar el selector de la Pestaña 1
                    if (optGroup) {
                        if (cachedCompanyTemplates.length === 0) {
                            optGroup.innerHTML = `<option value="" disabled>(No has creado plantillas propias aún)</option>`;
                        } else {
                            optGroup.innerHTML = cachedCompanyTemplates.map(t => `
                                <option value="${t.id}" data-type="custom">🏢 ${t.titulo} (${t.variables ? t.variables.length : 0} variables)</option>
                            `).join('');
                        }
                    }

                    if (container) {
                        if (cachedCompanyTemplates.length > 0) {
                            container.innerHTML = cachedCompanyTemplates.map(t => `
                                <div style="background:rgba(6,14,32,0.85); border:1px solid rgba(186,230,253,0.22); border-radius:14px; padding:1.35rem;">
                                    <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:8px;">
                                        <h4 style="font-family:var(--font-display); font-weight:800; color:#FFFFFF; margin:0 0 8px; font-size:1.05rem;">${t.titulo}</h4>
                                        <span style="font-size:0.72rem; font-weight:800; background:rgba(56,189,248,0.18); color:#BAE6FD; border:1px solid rgba(125,211,252,0.35); padding:2px 8px; border-radius:6px; text-transform:uppercase;">${t.categoria}</span>
                                    </div>
                                    <div style="font-size:0.82rem; color:#CBD5E1; margin-bottom:12px;">
                                        Variables detectadas (${t.variables.length}):<br>
                                        ${t.variables.map(v => `<code style="margin:3px 2px; display:inline-block;">{{${v}}}</code>`).join('')}
                                    </div>
                                    <div style="display:flex; gap:0.5rem; justify-content:flex-end; flex-wrap:wrap;">
                                        <button type="button" class="btn-cta sn-btn-ghost" style="padding:5px 12px; font-size:0.78rem;" onclick="openTemplateEditorById('${t.id}')">
                                            <i class="fas fa-edit" style="color:#38BDF8;"></i> Editar Plantilla
                                        </button>
                                        <button type="button" class="btn-cta sn-btn-ghost" style="padding:5px 12px; font-size:0.78rem;" onclick="downloadCustomTemplateCsv(${t.id}, '${t.titulo}', ${JSON.stringify(t.variables).replace(/"/g, '&quot;')})">
                                            <i class="fas fa-file-csv" style="color:#34D399;"></i> Descargar Excel Modelo
                                        </button>
                                    </div>
                                </div>
                            `).join('');
                        } else {
                            container.innerHTML = `
                                <div style="padding:2.5rem; text-align:center; color:#94A3B8; grid-column:1/-1;">
                                    <i class="fas fa-file-contract fa-3x" style="margin-bottom:0.75rem; color:#CBD5E1;"></i>
                                    <p style="margin:0; font-size:0.95rem;">Aún no has registrado plantillas propias para tu empresa.</p>
                                    <button type="button" class="btn-cta btn-gold" style="margin-top:1rem; font-size:0.85rem;" onclick="openTemplateEditor()">
                                        <i class="fas fa-plus"></i> Crear Mi Primera Plantilla
                                    </button>
                                </div>
                            `;
                        }
                    }
                }
            } catch (e) {
                console.error("Error al cargar plantillas:", e);
            }
        }

        // Instancia global de Quill para edición enriquecida legal
        let quillTemplate = null;

        function initQuillTemplateEditor() {
            if (quillTemplate) return;
            const editorEl = document.getElementById('quillTemplateEditor');
            const textareaEl = document.getElementById('tplBodyInput');
            if (!editorEl) return;

            if (typeof Quill === 'undefined') {
                console.warn("Quill no está definido o fue bloqueado por el navegador. Usando textarea en fallback defensivo.");
                editorEl.style.display = 'none';
                if (textareaEl) {
                    textareaEl.style.display = 'block';
                    textareaEl.style.width = '100%';
                    textareaEl.style.minHeight = '280px';
                    textareaEl.style.padding = '12px';
                    textareaEl.style.border = '1px solid #CBD5E1';
                    textareaEl.style.borderRadius = '8px';
                    textareaEl.style.fontFamily = 'monospace';
                    textareaEl.style.fontSize = '0.9rem';
                    textareaEl.style.lineHeight = '1.5';
                }
                return;
            }

            try {
                quillTemplate = new Quill('#quillTemplateEditor', {
                    theme: 'snow',
                    placeholder: 'Escribe o pega el texto contractual aquí...',
                    modules: {
                        toolbar: [
                            [{ 'header': [1, 2, 3, false] }],
                            ['bold', 'italic', 'underline'],
                            [{ 'align': [] }],
                            [{ 'list': 'ordered' }, { 'list': 'bullet' }],
                            ['clean']
                        ]
                    }
                });
                editorEl.style.display = 'block';
                if (textareaEl) textareaEl.style.display = 'none';
            } catch (err) {
                console.error("Error al inicializar Quill:", err);
                editorEl.style.display = 'none';
                if (textareaEl) textareaEl.style.display = 'block';
            }
        }

        function openTemplateEditorById(tplId) {
            const tplObj = cachedCompanyTemplates.find(t => String(t.id) === String(tplId));
            if (tplObj) {
                openTemplateEditor(tplObj);
            } else {
                console.warn("No se encontró la plantilla con ID:", tplId);
                openTemplateEditor(null);
            }
        }

        function openTemplateEditor(tpl = null) {
            initQuillTemplateEditor();
            const modal = document.getElementById('templateModal');
            modal.style.display = 'flex';

            const textareaEl = document.getElementById('tplBodyInput');

            if (tpl) {
                document.getElementById('tplIdInput').value = tpl.id || '';
                document.getElementById('tplTitleInput').value = tpl.titulo || '';
                document.getElementById('tplCategorySelect').value = tpl.categoria || 'laboral';
                const bodyText = tpl.cuerpo_texto || '';
                if (textareaEl) textareaEl.value = bodyText;
                if (quillTemplate) {
                    quillTemplate.setText(bodyText);
                }
            } else {
                document.getElementById('tplIdInput').value = '';
                document.getElementById('tplTitleInput').value = '';
                document.getElementById('tplCategorySelect').value = 'laboral';
                if (textareaEl) textareaEl.value = '';
                if (quillTemplate) {
                    quillTemplate.setText('');
                }
            }
        }

        function closeTemplateModal() {
            document.getElementById('templateModal').style.display = 'none';
        }

        // Inserción de variables dinámicas en el cursor del editor Quill en 1 clic
        function insertTemplateVariable(varName) {
            if (!varName) return;
            initQuillTemplateEditor();
            const placeholder = `{{${varName.toUpperCase().trim()}}}`;
            
            if (quillTemplate) {
                const range = quillTemplate.getSelection(true);
                const index = range ? range.index : quillTemplate.getLength();
                quillTemplate.insertText(index, placeholder + ' ', {
                    'bold': true,
                    'color': '#1D4ED8'
                });
                quillTemplate.setSelection(index + placeholder.length + 1);
                quillTemplate.focus();
            } else {
                // Fallback directo en Textarea
                const tplBody = document.getElementById('tplBodyInput');
                if (tplBody) {
                    const start = tplBody.selectionStart || tplBody.value.length;
                    const end = tplBody.selectionEnd || tplBody.value.length;
                    const text = tplBody.value;
                    tplBody.value = text.substring(0, start) + placeholder + ' ' + text.substring(end);
                    tplBody.focus();
                    tplBody.setSelectionRange(start + placeholder.length + 1, start + placeholder.length + 1);
                }
            }
        }

        function promptCustomVariable() {
            const v = prompt("Ingresa el nombre de la variable personalizada (ej: BONO_COLACION, TURNO, VEHICULO):");
            if (v && v.trim()) {
                const sanitized = v.trim().replace(/[^a-zA-Z0-9_]/g, '_').toUpperCase();
                insertTemplateVariable(sanitized);
            }
        }

        async function saveCustomTemplate(e) {
            e.preventDefault();
            const tplId = document.getElementById('tplIdInput').value.trim();
            const titulo = document.getElementById('tplTitleInput').value.trim();
            const categoria = document.getElementById('tplCategorySelect').value;
            
            let cuerpo = '';
            if (quillTemplate) {
                cuerpo = quillTemplate.getText().trim();
            } else {
                cuerpo = document.getElementById('tplBodyInput').value.trim();
            }

            if (!titulo || !cuerpo) {
                alert("Por favor ingresa un título y el cuerpo del contrato.");
                return;
            }

            const btnSave = document.getElementById('btnSaveTemplateModal');
            const originalHtml = btnSave.innerHTML;
            btnSave.disabled = true;
            btnSave.innerHTML = `<i class="fas fa-spinner fa-spin"></i> Guardando y mapeando variables...`;

            try {
                const payload = {
                    company_id: currentCompany.id,
                    titulo: titulo,
                    cuerpo_texto: cuerpo,
                    categoria: categoria
                };
                if (tplId) {
                    payload.template_id = parseInt(tplId);
                }

                const res = await fetch('api/index.php?action=b2b_save_company_template', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });
                const json = await res.json();
                if (json.success) {
                    alert(`✅ Plantilla Guardada Exitosamente.\nSe detectaron ${json.data.total_variables} variables dinámicas:\n` + json.data.variables.map(v => '• {{' + v + '}}').join('\n'));
                    closeTemplateModal();
                    await loadCompanyTemplates();
                    // Seleccionar la nueva plantilla en el selector de lote automáticamente
                    const select = document.getElementById('selectBatchTemplate');
                    if (select && json.data.id) {
                        select.value = String(json.data.id);
                        handleBatchTemplateChange();
                    }
                } else {
                    alert("Error al guardar: " + json.error);
                }
            } catch (e) {
                alert("Error de comunicación: " + e.message);
            } finally {
                btnSave.disabled = false;
                btnSave.innerHTML = originalHtml;
            }
        }

        function downloadCustomTemplateCsv(id, title, vars) {
            const defaultCols = vars.length > 0 ? vars : ['nombre', 'rut', 'email', 'telefono', 'cargo', 'sueldo'];
            const header = defaultCols.join(',') + "\n";
            const sampleRow = defaultCols.map(v => 'Ejemplo_' + v).join(',') + "\n";
            const blob = new Blob(["\uFEFF" + header + sampleRow], { type: 'text/csv;charset=utf-8;' });
            const link = document.createElement("a");
            link.href = URL.createObjectURL(blob);
            link.download = `plantilla_${title.toLowerCase().replace(/\s+/g, '_')}.csv`;
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
        }

        // Cargar expedientes digitales
        async function loadWorkerFolders() {
            if (!currentCompany || !currentCompany.id) return;
            try {
                const res = await fetch(`api/index.php?action=b2b_get_worker_folders&company_id=${currentCompany.id}`);
                const json = await res.json();
                const tbody = document.getElementById('workerFoldersTableBody');

                if (json.success && json.data) {
                    allWorkerFolders = json.data;
                    renderWorkerFolders(allWorkerFolders);
                }
            } catch (e) {
                console.error("Error al cargar expedientes:", e);
            }
        }

        function renderWorkerFolders(folders) {
            const tbody = document.getElementById('workerFoldersTableBody');
            if (!folders || folders.length === 0) {
                tbody.innerHTML = `<tr><td colspan="6" style="padding:2rem; text-align:center; color:#94A3B8;">No hay trabajadores registrados en el expediente digital todavía. Se crearán automáticamente con cada emisión de contrato.</td></tr>`;
                return;
            }

            tbody.innerHTML = folders.map(f => `
                <tr style="border-bottom: 1px solid rgba(148,163,184,0.16);">
                    <td style="padding:0.8rem; font-weight:700; color:#FFFFFF;">${f.colaborador_nombre}</td>
                    <td style="padding:0.8rem; font-family:monospace; color:#BAE6FD;">${f.colaborador_rut}</td>
                    <td style="padding:0.8rem; color:#CBD5E1;">${f.cargo_actual || 'Operador'}</td>
                    <td style="padding:0.8rem;">
                        <span style="background:rgba(56,189,248,0.18); color:#BAE6FD; border:1px solid rgba(125,211,252,0.4); font-weight:800; font-size:0.78rem; padding:3px 9px; border-radius:999px;">
                            ${f.total_documentos || 1} doc(s)
                        </span>
                    </td>
                    <td style="padding:0.8rem;">
                        <span style="background:rgba(16,185,129,0.18); color:#6EE7B7; border:1px solid rgba(52,211,153,0.4); font-weight:800; font-size:0.75rem; padding:3px 9px; border-radius:6px;">
                            ${f.estado_laboral || 'ACTIVO'}
                        </span>
                    </td>
                    <td style="padding:0.8rem; text-align:right;">
                        <button type="button" class="btn-cta btn-gold" style="padding:5px 12px; font-size:0.78rem;" onclick="viewWorkerFolderDetail(${f.id})">
                            <i class="fas fa-folder-open"></i> Ver Expediente
                        </button>
                    </td>
                </tr>
            `).join('');
        }

        function filterWorkerFolders() {
            const q = document.getElementById('workerSearchInput').value.toLowerCase().trim();
            const filtered = allWorkerFolders.filter(f => 
                (f.colaborador_nombre && f.colaborador_nombre.toLowerCase().includes(q)) ||
                (f.colaborador_rut && f.colaborador_rut.toLowerCase().includes(q))
            );
            renderWorkerFolders(filtered);
        }

        async function viewWorkerFolderDetail(folderId) {
            try {
                const res = await fetch(`api/index.php?action=b2b_get_worker_folder_detail&folder_id=${folderId}`);
                const json = await res.json();
                if (json.success && json.data) {
                    const f = json.data.folder;
                    const docs = json.data.documents || [];

                    document.getElementById('workerModalName').textContent = f.colaborador_nombre;
                    document.getElementById('workerModalRut').textContent = `RUT: ${f.colaborador_rut} | Cargo: ${f.cargo_actual || 'Colaborador'} | Correo: ${f.colaborador_email || '-'}`;

                    const container = document.getElementById('workerDocsContainer');
                    if (docs.length === 0) {
                        container.innerHTML = `<p style="color:#94A3B8; font-size:0.85rem;">No hay documentos registrados aún.</p>`;
                    } else {
                        container.innerHTML = docs.map(d => {
                            const isSigned = !!d.is_fully_signed || d.estado_real === 'FIRMADO';
                            const isUnlinked = d.estado_real === 'SIN_PDF_B2B';
                            const totalS = parseInt(d.total_signers || 0, 10);
                            const signedS = parseInt(d.signed_count || 0, 10);
                            const statusBadge = isUnlinked
                                ? `<span style="background:rgba(148,163,184,0.18); color:#CBD5E1; border:1px solid rgba(148,163,184,0.35); font-weight:700; font-size:0.72rem; padding:2px 8px; border-radius:999px;"><i class="fas fa-info-circle"></i> SIN PDF EMITIDO</span>`
                                : (isSigned
                                    ? `<span style="background:rgba(16,185,129,0.18); color:#6EE7B7; border:1px solid rgba(52,211,153,0.4); font-weight:800; font-size:0.72rem; padding:2px 8px; border-radius:999px;"><i class="fas fa-check-circle"></i> FIRMADO COMPLETO</span>`
                                    : `<span style="background:rgba(245,158,11,0.18); color:#FCD34D; border:1px solid rgba(251,191,36,0.4); font-weight:800; font-size:0.72rem; padding:2px 8px; border-radius:999px;"><i class="fas fa-clock"></i> PENDIENTE (${signedS}/${totalS || 2} firmas)</span>`);

                            const signersHtml = Array.isArray(d.signers) && d.signers.length > 0
                                ? `<div style="display:flex; flex-wrap:wrap; gap:6px; margin-top:6px;">` + d.signers.map(s => {
                                    const ok = s.estado_firma === 'FIRMADO';
                                    return `<span style="font-size:0.72rem; padding:2px 8px; border-radius:6px; background:${ok ? 'rgba(16,185,129,0.12)' : 'rgba(245,158,11,0.12)'}; color:${ok ? '#A7F3D0' : '#FDE68A'}; border:1px solid ${ok ? 'rgba(52,211,153,0.28)' : 'rgba(251,191,36,0.28)'};">
                                        ${ok ? '✓' : '⏳'} <strong>${s.rol_firmante}:</strong> ${s.estado_firma}${ok && s.fecha_firma ? ' (' + String(s.fecha_firma).substring(0, 10) + ')' : ''}
                                    </span>`;
                                }).join('') + `</div>`
                                : '';

                            const shaVal = d.doc_sha || d.pdf_sha256 || '';
                            const codeEsc = d.codigo_verificacion ? encodeURIComponent(d.codigo_verificacion) : '';

                            return `
                            <div style="background:rgba(4,10,24,0.85); border:1px solid rgba(186,230,253,0.2); border-radius:12px; padding:1rem 1.1rem; margin-bottom:0.75rem; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.85rem;">
                                <div style="flex:1; min-width:240px;">
                                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                                        <span style="font-weight:800; color:#FFFFFF; font-size:0.94rem;">${d.titulo}</span>
                                        ${statusBadge}
                                    </div>
                                    <div style="font-size:0.8rem; color:#CBD5E1; margin-top:4px;">
                                        Tipo: <strong style="color:#BAE6FD;">${d.tipo_documento}</strong> · Fecha: ${d.fecha_emision || d.created_at}${d.codigo_verificacion ? ` · Folio: <code style="color:#7DD3FC;">${d.codigo_verificacion}</code>` : ''}
                                    </div>
                                    ${signersHtml}
                                    ${shaVal ? `<div style="font-size:0.72rem; font-family:monospace; color:#94A3B8; margin-top:5px;">SHA-256: ${shaVal.substring(0,24)}...</div>` : ''}
                                </div>
                                <div style="display:flex; gap:6px; flex-wrap:wrap; align-items:center;">
                                    ${d.codigo_verificacion ? `
                                        <a href="api/index.php?action=download_pdf&code=${codeEsc}" target="_blank" class="btn-cta" style="background:linear-gradient(135deg,#0284C7,#10B981); color:#FFFFFF !important; border:none; padding:6px 12px; font-size:0.78rem; font-weight:700; text-decoration:none; border-radius:8px; display:inline-flex; align-items:center; gap:5px;">
                                            <i class="fas fa-file-pdf"></i> ${isSigned ? 'Descargar PDF Firmado' : 'Descargar PDF'}
                                        </a>
                                        <a href="verificar.php?code=${codeEsc}" target="_blank" class="btn-cta sn-btn-ghost" style="padding:5px 11px; font-size:0.76rem; text-decoration:none;">
                                            <i class="fas fa-qrcode" style="color:#34D399;"></i> Verificar
                                        </a>
                                    ` : ''}
                                </div>
                            </div>`;
                        }).join('');
                    }

                    document.getElementById('workerDetailModal').style.display = 'flex';
                }
            } catch (e) {
                alert("Error al cargar expediente: " + e.message);
            }
        }

        function closeWorkerDetailModal() {
            document.getElementById('workerDetailModal').style.display = 'none';
        }

        let whatsappQrPollingTimer = null;

        // Cargar QR y estado de WhatsApp
        async function loadCompanyWhatsAppQr() {
            if (!currentCompany || !currentCompany.id) return;

            const qrLoading = document.getElementById('waQrLoading');
            const imgQr = document.getElementById('imgWaQrCode');
            const connectedNotice = document.getElementById('waConnectedNotice');
            const statusBadge = document.getElementById('waStatusBadgeHeader');
            const btnDisconnect = document.getElementById('btnDisconnectWa');

            if (qrLoading) {
                qrLoading.style.display = 'block';
                qrLoading.innerHTML = '<i class="fas fa-spinner fa-spin fa-2x" style="color:#38BDF8; margin-bottom:0.75rem;"></i><br>Generando enlace dinámico con WhatsApp...';
            }
            if (imgQr) imgQr.style.display = 'none';
            if (connectedNotice) connectedNotice.style.display = 'none';

            try {
                const res = await fetch(`api/index.php?action=b2b_get_whatsapp_qr&company_id=${currentCompany.id}`);
                const json = await res.json();

                if (json.success && json.data) {
                    const data = json.data;
                    document.getElementById('cfgWaInstance').value = data.instance || data.instance_name || '';

                    if (data.connected || data.state === 'open') {
                        // Ya está conectado
                        showWhatsAppConnectedState(data.instance);
                    } else if (data.base64) {
                        // QR disponible para escaneo
                        const qrSrc = data.base64.startsWith('data:') ? data.base64 : `data:image/png;base64,${data.base64}`;
                        if (imgQr) {
                            imgQr.src = qrSrc;
                            imgQr.style.display = 'block';
                        }
                        if (qrLoading) qrLoading.style.display = 'none';
                        if (statusBadge) {
                            statusBadge.innerHTML = `<span style="background:rgba(245,158,11,0.18); color:#FDE68A; border:1px solid rgba(251,191,36,0.45); font-weight:800; font-size:0.82rem; padding:6px 14px; border-radius:999px; display:inline-flex; align-items:center; gap:6px;">
                                <i class="fas fa-qrcode"></i> Esperando escaneo QR
                            </span>`;
                        }
                        if (btnDisconnect) btnDisconnect.style.display = 'none';

                        // Iniciar sondeo inteligente de conexión (polling cada 3 segundos)
                        startWhatsAppPolling();
                    } else {
                        if (qrLoading) {
                            qrLoading.innerHTML = `<span style="color:#D97706;"><i class="fas fa-exclamation-circle fa-2x"></i><br>Instancia inicializando en el gateway. Reintentando...</span>`;
                        }
                        setTimeout(loadCompanyWhatsAppQr, 4000);
                    }
                } else {
                    if (qrLoading) {
                        qrLoading.innerHTML = `<span style="color:#DC2626;"><i class="fas fa-times-circle fa-2x"></i><br>Error: ${json.error || 'No fue posible contactar Evolution API'}</span>`;
                    }
                }
            } catch (e) {
                if (qrLoading) {
                    qrLoading.innerHTML = `<span style="color:#DC2626;"><i class="fas fa-times-circle fa-2x"></i><br>Error de comunicación: ${e.message}</span>`;
                }
            }
        }

        function showWhatsAppConnectedState(instanceName) {
            stopWhatsAppPolling();
            const qrLoading = document.getElementById('waQrLoading');
            const imgQr = document.getElementById('imgWaQrCode');
            const connectedNotice = document.getElementById('waConnectedNotice');
            const statusBadge = document.getElementById('waStatusBadgeHeader');
            const btnDisconnect = document.getElementById('btnDisconnectWa');

            if (qrLoading) qrLoading.style.display = 'none';
            if (imgQr) imgQr.style.display = 'none';
            if (connectedNotice) connectedNotice.style.display = 'block';
            if (btnDisconnect) btnDisconnect.style.display = 'inline-block';

            if (statusBadge) {
                statusBadge.innerHTML = `<span style="background:rgba(16,185,129,0.2); color:#6EE7B7; border:1px solid rgba(52,211,153,0.45); font-weight:800; font-size:0.82rem; padding:6px 14px; border-radius:999px; display:inline-flex; align-items:center; gap:6px;">
                    <i class="fas fa-check-circle"></i> Conectado en Vivo (Baileys)
                </span>`;
            }
        }

        function startWhatsAppPolling() {
            stopWhatsAppPolling();
            whatsappQrPollingTimer = setInterval(async () => {
                if (!currentCompany || !currentCompany.id) return;
                try {
                    const res = await fetch(`api/index.php?action=b2b_get_whatsapp_status&company_id=${currentCompany.id}`);
                    const json = await res.json();
                    if (json.success && json.data) {
                        if (json.data.connected || json.data.state === 'open') {
                            showWhatsAppConnectedState(json.data.instance);
                        }
                    }
                } catch (e) {
                    console.log("Polling WhatsApp:", e);
                }
            }, 3000);
        }

        function stopWhatsAppPolling() {
            if (whatsappQrPollingTimer) {
                clearInterval(whatsappQrPollingTimer);
                whatsappQrPollingTimer = null;
            }
        }

        async function disconnectCompanyWhatsApp() {
            if (!confirm("¿Seguro que deseas desvincular el WhatsApp corporativo de esta empresa? Los próximos contratos deberán enviarse por correo hasta que vuelvas a escanear el QR.")) {
                return;
            }

            try {
                const res = await fetch('api/index.php?action=b2b_disconnect_whatsapp', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ company_id: currentCompany.id })
                });
                const json = await res.json();
                if (json.success) {
                    alert("Instancia desconectada con éxito.");
                    loadCompanyWhatsAppQr();
                } else {
                    alert("Error: " + json.error);
                }
            } catch (e) {
                alert("Error: " + e.message);
            }
        }

        async function saveCompanyWhatsApp(e) {
            e.preventDefault();
            const phone = document.getElementById('cfgWaPhone').value.trim();
            const instance = document.getElementById('cfgWaInstance').value.trim();

            try {
                const res = await fetch('api/index.php?action=b2b_update_whatsapp', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        company_id: currentCompany.id,
                        whatsapp_phone: phone,
                        whatsapp_instance_id: instance
                    })
                });
                const json = await res.json();
                if (json.success) {
                    alert("✅ " + json.data.message);
                    currentCompany.whatsapp_phone = phone;
                } else {
                    alert("Error: " + json.error);
                }
            } catch (e) {
                alert("Error al guardar WhatsApp: " + e.message);
            }
        }

        // Renderizar historial de lotes
        function renderBatchesHistory(batches) {
            const tbody = document.getElementById('batchesHistoryBody');
            if (!batches || batches.length === 0) {
                tbody.innerHTML = `<tr><td colspan="6" style="padding: 1.5rem; text-align: center; color: #94A3B8;">Aún no se han procesado lotes corporativos.</td></tr>`;
                return;
            }

            tbody.innerHTML = batches.map(b => {
                const isSim = parseInt(b.is_simulation || 0) === 1;
                return `
                <tr style="border-bottom: 1px solid rgba(148,163,184,0.16); background: ${isSim ? 'rgba(245,158,11,0.10)' : 'rgba(8,18,40,0.55)'};">
                    <td style="padding:0.8rem; font-weight:700; color:#BAE6FD;">#${b.id}</td>
                    <td style="padding:0.8rem; font-weight:700; color:#FFFFFF;">
                        ${b.titulo}
                        ${isSim ? `<span style="background:rgba(245,158,11,0.2); color:#FDE68A; border:1px solid rgba(251,191,36,0.45); font-size:0.7rem; font-weight:800; padding:2px 7px; border-radius:5px; margin-left:6px;"><i class="fas fa-flask"></i> PILOTO / NO OFICIAL</span>` : ''}
                    </td>
                    <td style="padding:0.8rem; color:#CBD5E1;">${b.created_at}</td>
                    <td style="padding:0.8rem; color:#CBD5E1;">
                        <span style="font-weight:800; color:#6EE7B7;">${b.valid_records}</span> / ${b.total_records}
                    </td>
                    <td style="padding:0.8rem;">
                        <span style="background:${b.status === 'EN_FIRMA' ? 'rgba(16,185,129,0.2)' : 'rgba(148,163,184,0.18)'}; color:${b.status === 'EN_FIRMA' ? '#6EE7B7' : '#E2E8F0'}; border:1px solid ${b.status === 'EN_FIRMA' ? 'rgba(52,211,153,0.45)' : 'rgba(148,163,184,0.3)'}; font-size:0.75rem; font-weight:800; padding:3px 9px; border-radius:6px;">
                            ${b.status}
                        </span>
                    </td>
                    <td style="padding:0.8rem; text-align:right; white-space:nowrap;">
                        ${!isSim ? `
                        <a href="api/index.php?action=b2b_export_dt&batch_id=${b.id}" class="btn-cta sn-btn-ghost" style="padding:5px 11px; font-size:0.76rem; margin-right:5px; text-decoration:none;">
                            <i class="fas fa-file-csv" style="color:#7DD3FC;"></i> Descargar DT
                        </a>
                        <span style="display:inline-flex; align-items:center; gap:4px; background:rgba(16,185,129,0.12); color:#6EE7B7; border:1px solid rgba(52,211,153,0.3); font-size:0.72rem; font-weight:700; padding:4px 9px; border-radius:6px;" title="Los lotes oficiales emitidos o firmados son inmutables bajo Ley N° 19.799">
                            <i class="fas fa-lock"></i> Inmutable
                        </span>` : `
                        <button type="button" class="btn-cta" style="background:rgba(244,63,94,0.2); color:#FECDD3 !important; border:1px solid rgba(251,113,133,0.4); padding:5px 11px; font-size:0.76rem;" onclick="deleteBatchConfirm(${b.id}, ${isSim})" title="Limpiar lote piloto de simulación">
                            <i class="fas fa-trash-alt"></i> Limpiar Prueba
                        </button>`}
                    </td>
                </tr>
            `}).join('');
        }

        async function deleteBatchConfirm(batchId, isSim) {
            const promptText = isSim 
                ? `¿Deseas eliminar este lote piloto de prueba (#${batchId}) para mantener tu historial completamente limpio?`
                : `¿Confirmas que deseas eliminar el lote #${batchId}?`;
            if (!confirm(promptText)) return;

            try {
                const res = await fetch('api/index.php?action=b2b_delete_batch', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ batch_id: batchId, company_id: currentCompany.id })
                });
                const json = await res.json();
                if (json.success) {
                    alert("✅ Lote eliminado exitosamente.");
                    loadCompanyProfile();
                } else {
                    alert("Error: " + (json.error || 'No se pudo eliminar el lote'));
                }
            } catch (e) {
                alert("Error de comunicación: " + e.message);
            }
        }
    </script>
    <script src="assets/js/mobile-nav.js?v=20270101_1" defer></script>
</body>
</html>
