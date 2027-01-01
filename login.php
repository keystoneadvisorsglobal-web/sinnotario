<?php
/**
 * SinNotario.cl - Portal de Acceso y Registro de Clientes
 * Compatible con Login Google One Tap / GIS y Credenciales Tradicionales
 */
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/src/Services/AuthService.php';
require_once __DIR__ . '/database/Database.php';

$currentUser = AuthService::getCurrentUser();
if ($currentUser) {
    $isB2bUser = ($currentUser['tipo_persona'] ?? '') === 'JURIDICA' || !empty($currentUser['empresa_rut']) || !empty($currentUser['empresa_razon_social']);
    $dest = !empty($_GET['redirect']) ? $_GET['redirect'] : ($isB2bUser ? 'empresas.php' : 'mi-cuenta.php');
    header("Location: " . $dest);
    exit;
}

$tab = isset($_GET['tab']) && $_GET['tab'] === 'registro' ? 'registro' : 'login';
$accountType = isset($_GET['account_type']) && $_GET['account_type'] === 'empresa' ? 'empresa' : 'persona';
if (!isset($_GET['account_type']) && isset($_GET['redirect']) && strpos($_GET['redirect'], 'empresas.php') !== false) {
    $accountType = 'empresa';
}
$redirectUrl = isset($_GET['redirect']) ? htmlspecialchars($_GET['redirect']) : '';
$msg = isset($_GET['msg']) ? trim($_GET['msg']) : '';

// Consultar Google Client ID configurado (en BD o .env)
$pdo = Database::getInstance();
$stmtG = $pdo->query("SELECT value FROM system_settings WHERE key = 'google_oauth_client_id'");
$googleClientId = $stmtG ? $stmtG->fetchColumn() : '';
if (empty($googleClientId)) {
    $googleClientId = getenv('GOOGLE_CLIENT_ID') ?: '';
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Iniciar Sesión o Crear Cuenta | SinNotario.cl</title>
    <meta name="description" content="Accede a tu bóveda personal o corporativa de contratos y documentos con firma digital certificada en SinNotario.cl.">
    
    <!-- Favicon & Typography -->
    <link rel="icon" type="image/svg+xml" href="icon.svg">
    <link rel="alternate icon" type="image/png" sizes="32x32" href="assets/logos/cropped-sinnotario-logo2-32x32.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800;900&display=swap" rel="stylesheet">
    
    <!-- FontAwesome 6 -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    
    <!-- Estilos Principales -->
    <link rel="stylesheet" href="assets/css/style.css?v=20261110_3">
    
    <!-- Google Identity Services (GIS) para Google Sign-In oficial -->
    <script src="https://accounts.google.com/gsi/client" async defer></script>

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
                radial-gradient(ellipse 75% 50% at 50% 0%, rgba(56, 189, 248, 0.16) 0%, transparent 65%),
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

        @media (max-width: 1120px) {
            .sn-capsule-nav {
                display: none;
            }
            .sn-brand-emblem {
                width: 58px;
                height: 58px;
            }
            .sn-brand-title {
                font-size: 28px;
            }
        }

        /* =====================================================================
           2. VAULT AUTHENTICATION & CORPORATE REGISTRATION CONSOLE
           ===================================================================== */
        .auth-wrapper {
            position: relative;
            z-index: 10;
            min-height: calc(100vh - 165px);
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 2.75rem 1.25rem 3.5rem;
        }

        .auth-card {
            position: relative;
            background: linear-gradient(165deg, rgba(13, 27, 58, 0.95) 0%, rgba(5, 11, 26, 0.98) 100%);
            border-radius: 24px;
            box-shadow: 0 30px 70px rgba(0, 0, 0, 0.88), inset 0 1px 0 rgba(255, 255, 255, 0.22);
            border: 1px solid var(--vault-border);
            width: 100%;
            max-width: 580px;
            overflow: hidden;
            backdrop-filter: blur(28px);
            -webkit-backdrop-filter: blur(28px);
        }

        .auth-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 2rem;
            right: 2rem;
            height: 3px;
            border-radius: 0 0 999px 999px;
            background: linear-gradient(90deg, transparent, #38BDF8 25%, #FFFFFF 50%, #34D399 75%, transparent);
            z-index: 2;
        }

        .auth-header {
            padding: 2.25rem 2.25rem 1.35rem;
            text-align: center;
            color: #FFFFFF;
        }

        .sn-auth-badge {
            display: inline-flex;
            align-items: center;
            gap: 0.45rem;
            border-radius: 9999px;
            border: 1px solid rgba(52, 211, 153, 0.5);
            background: rgba(16, 185, 129, 0.15);
            padding: 0.28rem 0.9rem;
            font-size: 11px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.14em;
            color: #A7F3D0;
            margin-bottom: 0.85rem;
        }

        .auth-header h1 {
            font-family: var(--font-display);
            font-size: clamp(1.7rem, 2.5vw, 2.15rem);
            font-weight: 800;
            letter-spacing: -0.025em;
            line-height: 1.15;
            margin: 0 0 0.45rem;
            color: #FFFFFF;
        }

        .auth-header p {
            font-size: 0.94rem;
            color: #CBD5E1;
            margin: 0 auto;
            max-width: 440px;
            line-height: 1.5;
        }

        /* Main Login / Register Capsule Tabs */
        .auth-tabs {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 6px;
            margin: 0 2.25rem;
            padding: 5px;
            border-radius: 9999px;
            background: rgba(4, 10, 24, 0.9);
            border: 1px solid rgba(255, 255, 255, 0.18);
            box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.1);
        }

        .auth-tab-btn {
            padding: 0.72rem 1rem;
            text-align: center;
            font-family: var(--font-display);
            font-weight: 700;
            font-size: 0.95rem;
            color: #CBD5E1;
            background: transparent;
            border: none;
            border-radius: 9999px;
            cursor: pointer;
            transition: all 0.2s ease;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.45rem;
        }

        .auth-tab-btn:hover {
            color: #FFFFFF;
            background: rgba(255, 255, 255, 0.08);
        }

        .auth-tab-btn.active {
            color: #030816 !important;
            background: #FFFFFF !important;
            font-weight: 800;
            box-shadow: 0 4px 16px rgba(255, 255, 255, 0.28);
        }

        .auth-tab-btn.active i {
            color: #0284C7 !important;
        }

        .auth-body {
            padding: 1.75rem 2.25rem 2.25rem;
        }

        /* Google Official Button */
        .btn-google {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 12px;
            width: 100%;
            padding: 0.82rem 1.15rem;
            border: 1px solid rgba(255, 255, 255, 0.85);
            border-radius: 9999px;
            background: #FFFFFF;
            color: #0F172A;
            font-family: var(--font-display);
            font-weight: 700;
            font-size: 0.95rem;
            cursor: pointer;
            transition: all 0.2s ease;
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.35);
        }

        .btn-google:hover {
            background: #F0F9FF;
            transform: translateY(-1px);
            box-shadow: 0 10px 28px rgba(56, 189, 248, 0.28);
        }

        .btn-google svg {
            width: 20px;
            height: 20px;
            flex-shrink: 0;
        }

        .auth-divider {
            display: flex;
            align-items: center;
            text-align: center;
            margin: 1.4rem 0;
            color: #94A3B8;
            font-size: 0.76rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.08em;
        }

        .auth-divider::before,
        .auth-divider::after {
            content: '';
            flex: 1;
            border-bottom: 1px solid rgba(186, 230, 253, 0.18);
        }

        .auth-divider:not(:empty)::before {
            margin-right: 0.85em;
        }

        .auth-divider:not(:empty)::after {
            margin-left: 0.85em;
        }

        /* High-Contrast Vault Form Controls */
        .form-floating-custom {
            margin-bottom: 1.15rem;
        }

        .form-floating-custom label {
            display: block;
            font-size: 0.86rem;
            font-weight: 700;
            color: #E2E8F0;
            margin-bottom: 0.42rem;
        }

        .form-floating-custom label i {
            color: #38BDF8;
            margin-right: 4px;
        }

        .form-floating-custom input {
            width: 100%;
            padding: 0.78rem 1rem;
            background: #040B1A;
            border: 1px solid rgba(148, 163, 184, 0.36);
            border-radius: 12px;
            font-family: var(--font-sans);
            font-size: 0.95rem;
            color: #FFFFFF;
            box-sizing: border-box;
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }

        .form-floating-custom input::placeholder {
            color: #64748B;
        }

        .form-floating-custom input:focus {
            outline: none;
            border-color: #38BDF8;
            box-shadow: 0 0 0 3px rgba(56, 189, 248, 0.22);
        }

        /* Primary Submit Pill */
        .btn-submit-auth {
            width: 100%;
            padding: 0.92rem 1.5rem;
            background: #FFFFFF;
            color: #030816;
            border: 1px solid #FFFFFF;
            border-radius: 9999px;
            font-family: var(--font-display);
            font-size: 1rem;
            font-weight: 800;
            letter-spacing: -0.01em;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            box-shadow: 0 0 28px rgba(255, 255, 255, 0.30);
            transition: all 0.2s ease;
        }

        .btn-submit-auth i {
            color: #0284C7;
        }

        .btn-submit-auth:hover:not(:disabled) {
            background: #E0F2FE;
            transform: translateY(-1px);
            box-shadow: 0 0 34px rgba(125, 211, 252, 0.48);
        }

        .btn-submit-auth:disabled {
            opacity: 0.65;
            cursor: not-allowed;
        }

        /* Dynamic Alerts */
        .auth-alert {
            padding: 0.85rem 1rem;
            border-radius: 12px;
            font-size: 0.86rem;
            font-weight: 600;
            margin-bottom: 1.25rem;
            display: none;
            line-height: 1.45;
        }

        .auth-alert.error {
            background: rgba(244, 63, 94, 0.16);
            color: #FECDD3;
            border: 1px solid rgba(251, 113, 133, 0.45);
        }

        .auth-alert.success {
            background: rgba(16, 185, 129, 0.16);
            color: #A7F3D0;
            border: 1px solid rgba(52, 211, 153, 0.45);
        }

        /* Corporate / Legal Sub-Modules */
        .sn-reg-submodule-sky {
            background: rgba(4, 10, 24, 0.82);
            border: 1px solid rgba(125, 211, 252, 0.30);
            border-radius: 16px;
            padding: 1.15rem;
            margin-bottom: 1.25rem;
        }

        .sn-reg-submodule-emerald {
            background: rgba(4, 14, 24, 0.82);
            border: 1px solid rgba(52, 211, 153, 0.32);
            border-radius: 16px;
            padding: 1.15rem;
            margin-bottom: 1.25rem;
        }

        /* Footer */
        .sn-vault-footer {
            position: relative;
            z-index: 10;
            border-top: 1px solid rgba(255, 255, 255, 0.12);
            background: rgba(2, 6, 17, 0.92);
            padding: 1.35rem 1.5rem;
        }

        .sn-vault-footer-inner {
            max-width: 1360px;
            margin: 0 auto;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 0.75rem;
            font-size: 0.84rem;
            color: #94A3B8;
        }

        @media (max-width: 600px) {
            .auth-header {
                padding: 1.75rem 1.35rem 1.15rem;
            }
            .auth-tabs {
                margin: 0 1.35rem;
            }
            .auth-body {
                padding: 1.5rem 1.35rem 1.85rem;
            }
            .sn-dual-row {
                grid-template-columns: 1fr !important;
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
                <a href="/#verificar" class="sn-nav-item">Verificar Firma</a>
                <a href="/empresas.php" class="sn-nav-item">Empresas</a>
            </nav>

            <!-- Right Executive Actions -->
            <div class="sn-header-actions">
                <a href="verificar.php" class="sn-btn-glass">
                    <i class="fas fa-qrcode" style="color:#34D399;"></i> Validar Folio
                </a>
                <a href="/" class="sn-btn-white-pill">
                    <i class="fas fa-arrow-left" style="color:#0284C7;"></i> Volver al Portal
                </a>
            </div>
        </div>
    </header>

    <div class="auth-wrapper">
        <div class="auth-card">
            <?php if ($msg === 'b2b_auth_required'): ?>
                <div style="background:rgba(56,189,248,0.14); border-bottom:1px solid rgba(125,211,252,0.35); color:#E0F2FE; padding:1rem 1.5rem; font-size:0.88rem; display:flex; align-items:center; gap:12px;">
                    <i class="fas fa-lock fa-lg" style="color:#38BDF8;"></i>
                    <div>
                        <strong style="color:#FFFFFF;">Acceso Corporativo Protegido:</strong>
                        <div style="color:#BAE6FD;">Inicia sesión o registra tu empresa para entrar a la Suite B2B y gestionar tus bolsas de firmas.</div>
                    </div>
                </div>
            <?php endif; ?>

            <div class="auth-header">
                <div class="sn-auth-badge">
                    <i class="fas fa-shield-alt"></i> Acceso Cifrado · Ley N° 19.799
                </div>
                <h1>Acceso a tu <span class="sn-luminous-ice">Bóveda Legal</span></h1>
                <p>Gestiona tus contratos certificados, firmas electrónicas y custodia documental en un solo lugar.</p>
            </div>

            <!-- Selector de Pestañas -->
            <div class="auth-tabs">
                <button type="button" class="auth-tab-btn <?= $tab === 'login' ? 'active' : '' ?>" id="tabBtnLogin" onclick="switchTab('login')">
                    <i class="fas fa-sign-in-alt"></i> Iniciar Sesión
                </button>
                <button type="button" class="auth-tab-btn <?= $tab === 'registro' ? 'active' : '' ?>" id="tabBtnRegister" onclick="switchTab('registro')">
                    <i class="fas fa-user-plus"></i> Crear Cuenta
                </button>
            </div>

            <div class="auth-body">
                <!-- Alerta Dinámica -->
                <div id="authAlert" class="auth-alert"></div>

                <!-- SELECTOR DE TIPO DE REGISTRO: PERSONA VS EMPRESA (SOL-0344) -->
                <div id="boxAccountTypeSelector" style="<?= $tab === 'registro' ? 'display:flex;' : 'display:none;' ?> gap:6px; margin-bottom:1.5rem; background:rgba(4,10,24,0.88); border:1px solid rgba(186,230,253,0.22); padding:5px; border-radius:14px;">
                    <button type="button" class="btn-cta" id="btnTypePersona" style="flex:1; padding:9px 12px; font-size:0.88rem; font-weight:800; border-radius:10px; cursor:pointer; transition:all 0.2s; <?= $accountType === 'persona' ? 'background:#0284C7; color:#FFFFFF !important; border:1px solid rgba(125,211,252,0.55);' : 'background:transparent; color:#CBD5E1 !important; border:1px solid transparent;' ?>" onclick="switchAccountType('persona')">
                        <i class="fas fa-user"></i> Cuenta Persona
                    </button>
                    <button type="button" class="btn-cta" id="btnTypeEmpresa" style="flex:1; padding:9px 12px; font-size:0.88rem; font-weight:800; border-radius:10px; cursor:pointer; transition:all 0.2s; <?= $accountType === 'empresa' ? 'background:#0284C7; color:#FFFFFF !important; border:1px solid rgba(125,211,252,0.55);' : 'background:transparent; color:#CBD5E1 !important; border:1px solid transparent;' ?>" onclick="switchAccountType('empresa')">
                        <i class="fas fa-building"></i> Cuenta Empresa
                    </button>
                </div>

                <!-- Botón de Google OAuth Oficial (Solo para Login y Registro Persona) -->
                <div id="boxGoogleAuth" style="<?= ($tab === 'login' || ($tab === 'registro' && $accountType === 'persona')) ? 'display:block;' : 'display:none;' ?>">
                    <button type="button" class="btn-google" id="btnGoogleAuth" onclick="handleGoogleSignIn()">
                        <svg viewBox="0 0 24 24">
                            <path fill="#4285F4" d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z"/>
                            <path fill="#34A853" d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z"/>
                            <path fill="#FBBC05" d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.06H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.94l2.85-2.22.81-.63z"/>
                            <path fill="#EA4335" d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.06l3.66 2.84c.87-2.6 3.3-4.52 6.16-4.52z"/>
                        </svg>
                        Continuar con Google
                    </button>

                    <?php if (!empty($googleClientId)): ?>
                    <!-- Contenedor oficial de Google GIS -->
                    <div id="g_id_onload"
                         data-client_id="<?= htmlspecialchars($googleClientId) ?>"
                         data-context="signin"
                         data-ux_mode="popup"
                         data-callback="onGoogleTokenReceived"
                         data-auto_prompt="false">
                    </div>
                    <?php endif; ?>

                    <div class="auth-divider" id="dividerAuthEmail">o ingresa con tu correo</div>
                </div>

                <!-- FORMULARIO 1: INICIAR SESIÓN -->
                <form id="formLogin" style="<?= $tab === 'login' ? 'display:block;' : 'display:none;' ?>" onsubmit="submitLogin(event)">
                    <div class="form-floating-custom">
                        <label for="loginEmail"><i class="fas fa-envelope"></i> Correo Electrónico</label>
                        <input type="email" id="loginEmail" required placeholder="tu@email.com" autocomplete="email">
                    </div>

                    <div class="form-floating-custom">
                        <label for="loginPassword"><i class="fas fa-lock"></i> Contraseña</label>
                        <input type="password" id="loginPassword" required placeholder="••••••••" autocomplete="current-password">
                    </div>

                    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:1.5rem; font-size:0.86rem;">
                        <label style="display:flex; align-items:center; gap:7px; cursor:pointer; color:#CBD5E1;">
                            <input type="checkbox" id="loginRemember" checked style="accent-color:#38BDF8; width:16px; height:16px;"> Recordarme en este equipo
                        </label>
                        <a href="recuperar.php" style="color:#7DD3FC; text-decoration:none; font-weight:700;">¿Olvidaste tu contraseña?</a>
                    </div>

                    <button type="submit" class="btn-submit-auth" id="btnLoginSubmit">
                        <i class="fas fa-sign-in-alt"></i> Entrar a mi Bóveda
                    </button>
                </form>

                <!-- FORMULARIO 2FA DUAL (WHATSAPP + FALLBACK EMAIL - SOL-0127) -->
                <form id="form2FA" style="display:none;" onsubmit="submit2FA(event)">
                    <div style="background:rgba(16,185,129,0.14); border:1px solid rgba(52,211,153,0.45); border-radius:14px; padding:1.25rem 1rem; margin-bottom:1.5rem; text-align:center;">
                        <div style="font-size:1.85rem; margin-bottom:0.35rem;" id="icon2FaBadge">🛡️</div>
                        <div style="font-family:var(--font-display); font-weight:800; color:#6EE7B7; font-size:1.05rem; margin-bottom:0.25rem;">Doble Factor Activo (2FA)</div>
                        <div style="font-size:0.86rem; color:#D1FAE5;" id="txt2FaTargetPhone">Código de seguridad enviado a tu WhatsApp</div>
                    </div>

                    <div class="form-floating-custom" style="text-align:center;">
                        <label for="input2FaCode" style="text-align:center; display:block; margin-bottom:0.6rem; font-weight:700; color:#FFFFFF;"><i class="fas fa-key"></i> Ingrese el Código de 6 Dígitos:</label>
                        <input type="text" id="input2FaCode" maxlength="6" pattern="[0-9]{6}" required placeholder="••••••" style="text-align:center; font-size:1.85rem; letter-spacing:0.5rem; font-weight:800; color:#FFFFFF; background:#040B1A;" autocomplete="one-time-code">
                    </div>

                    <button type="submit" class="btn-submit-auth" id="btn2FaSubmit" style="background:#10B981; color:#022C22; border-color:#34D399; box-shadow:0 0 26px rgba(16,185,129,0.35);">
                        <i class="fas fa-shield-alt" style="color:#022C22;"></i> Verificar y Entrar ➜
                    </button>

                    <!-- Acciones Alternativas de Canal -->
                    <div style="margin-top:1.2rem; text-align:center; padding:0.7rem; background:rgba(4,10,24,0.8); border:1px solid rgba(186,230,253,0.18); border-radius:10px; font-size:0.83rem;" id="boxSwitchChannel">
                        <a href="javascript:void(0)" onclick="resend2FaCode('email')" style="color:#7DD3FC; text-decoration:none; font-weight:700;" id="lnkSwitchToEmail">
                            <i class="fas fa-envelope"></i> ¿No tienes acceso a tu WhatsApp? Recibir por correo
                        </a>
                        <a href="javascript:void(0)" onclick="resend2FaCode('whatsapp')" style="color:#6EE7B7; text-decoration:none; font-weight:700; display:none;" id="lnkSwitchToWa">
                            <i class="fab fa-whatsapp"></i> ¿Prefieres recibirlo en WhatsApp? Enviar al celular
                        </a>
                    </div>

                    <div style="display:flex; justify-content:space-between; align-items:center; margin-top:1.25rem; font-size:0.86rem;">
                        <a href="javascript:void(0)" onclick="resend2FaCode()" style="color:#7DD3FC; text-decoration:none; font-weight:700;"><i class="fas fa-sync-alt"></i> Reenviar Código</a>
                        <a href="javascript:void(0)" onclick="cancel2Fa()" style="color:#FDA4AF; text-decoration:none; font-weight:700;"><i class="fas fa-times"></i> Cancelar</a>
                    </div>
                </form>

                <!-- FORMULARIO 2A: REGISTRO PERSONA NATURAL -->
                <form id="formRegisterPersona" style="<?= ($tab === 'registro' && $accountType === 'persona') ? 'display:block;' : 'display:none;' ?>" onsubmit="submitRegisterPersona(event)">
                    <div class="sn-dual-row" style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                        <div class="form-floating-custom">
                            <label for="regNombre">Nombre *</label>
                            <input type="text" id="regNombre" required placeholder="Ej: Rodrigo">
                        </div>
                        <div class="form-floating-custom">
                            <label for="regApellido">Apellidos *</label>
                            <input type="text" id="regApellido" required placeholder="Ej: Díaz Castro">
                        </div>
                    </div>

                    <div class="form-floating-custom">
                        <label for="regEmail"><i class="fas fa-envelope"></i> Correo Electrónico *</label>
                        <input type="email" id="regEmail" required placeholder="tu@email.com" autocomplete="email">
                    </div>

                    <div class="sn-dual-row" style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                        <div class="form-floating-custom">
                            <label for="regRut">RUT Personal (Opcional)</label>
                            <input type="text" id="regRut" placeholder="12.345.678-9" maxlength="12">
                            <small id="regRutError" style="color:#FDA4AF; font-size:0.74rem; display:none; margin-top:3px;"></small>
                        </div>
                        <div class="form-floating-custom">
                            <label for="regTelefono">WhatsApp (Opcional)</label>
                            <input type="text" id="regTelefono" placeholder="+56 9 1234 5678">
                        </div>
                    </div>

                    <div class="form-floating-custom">
                        <label for="regPassword"><i class="fas fa-lock"></i> Crear Contraseña *</label>
                        <input type="password" id="regPassword" required placeholder="Mínimo 6 caracteres" minlength="6" autocomplete="new-password">
                    </div>

                    <p style="font-size:0.78rem; color:#CBD5E1; line-height:1.5; margin-bottom:1.35rem;">
                        Al registrarte aceptas los <a href="terminos-condiciones.php" target="_blank" style="color:#7DD3FC; font-weight:600;">Términos y Condiciones</a> y la <a href="politica-privacidad.php" target="_blank" style="color:#7DD3FC; font-weight:600;">Política de Privacidad</a> de SinNotario.cl.
                    </p>

                    <button type="submit" class="btn-submit-auth" id="btnRegisterPersonaSubmit">
                        <i class="fas fa-user-check"></i> Crear mi Cuenta Personal Gratis
                    </button>
                </form>

                <!-- FORMULARIO 2B: REGISTRO EMPRESA CORPORATIVA (B2B ESTRICTO - SOL-0344) -->
                <form id="formRegisterEmpresa" style="<?= ($tab === 'registro' && $accountType === 'empresa') ? 'display:block;' : 'display:none;' ?>" onsubmit="submitRegisterEmpresa(event)">
                    <div class="sn-reg-submodule-sky">
                        <div style="font-size:0.78rem; font-weight:800; color:#BAE6FD; letter-spacing:0.08em; text-transform:uppercase; margin-bottom:0.85rem; display:flex; align-items:center; gap:7px;">
                            <i class="fas fa-building" style="color:#38BDF8;"></i> Datos Tributarios de la Empresa
                        </div>
                        
                        <div class="form-floating-custom" style="margin-bottom:0.85rem;">
                            <label for="regEmpRazonSocial">Razón Social Empresa *</label>
                            <input type="text" id="regEmpRazonSocial" required placeholder="Ej. Constructora del Norte SpA">
                        </div>

                        <div class="sn-dual-row" style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                            <div class="form-floating-custom" style="margin-bottom:0;">
                                <label for="regEmpRut">RUT Empresa *</label>
                                <input type="text" id="regEmpRut" required placeholder="78.089.686-8" maxlength="12">
                                <small id="regEmpRutError" style="color:#FDA4AF; font-size:0.74rem; display:none; margin-top:3px;"></small>
                            </div>
                            <div class="form-floating-custom" style="margin-bottom:0;">
                                <label for="regEmpGiro">Giro Comercial / Rubro</label>
                                <input type="text" id="regEmpGiro" placeholder="Ej. Servicios de Construcción">
                            </div>
                        </div>
                    </div>

                    <div class="form-floating-custom">
                        <label for="regEmpEmail"><i class="fas fa-envelope"></i> Correo Electrónico Corporativo *</label>
                        <input type="email" id="regEmpEmail" required placeholder="contacto@tuempresa.cl" autocomplete="email">
                        <small style="color:#94A3B8; font-size:0.76rem; margin-top:4px; display:block;">Dominio corporativo activo para facturación DTE y recepción de lotes.</small>
                    </div>

                    <!-- Datos del Representante Legal -->
                    <div class="sn-reg-submodule-emerald">
                        <div style="font-size:0.78rem; font-weight:800; color:#6EE7B7; letter-spacing:0.08em; text-transform:uppercase; margin-bottom:0.85rem; display:flex; align-items:center; gap:7px;">
                            <i class="fas fa-user-tie" style="color:#34D399;"></i> Representante Legal o Administrador B2B
                        </div>
                        <div class="sn-dual-row" style="display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-bottom:0.85rem;">
                            <div class="form-floating-custom" style="margin-bottom:0;">
                                <label for="regEmpRepNombre">Nombre *</label>
                                <input type="text" id="regEmpRepNombre" required placeholder="Ej: Rodrigo">
                            </div>
                            <div class="form-floating-custom" style="margin-bottom:0;">
                                <label for="regEmpRepApellido">Apellidos *</label>
                                <input type="text" id="regEmpRepApellido" required placeholder="Ej: Díaz Castro">
                            </div>
                        </div>
                        <div class="sn-dual-row" style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                            <div class="form-floating-custom" style="margin-bottom:0;">
                                <label for="regEmpRepRut">RUT Representante *</label>
                                <input type="text" id="regEmpRepRut" required placeholder="12.345.678-9" maxlength="12">
                                <small id="regEmpRepRutError" style="color:#FDA4AF; font-size:0.74rem; display:none; margin-top:3px;"></small>
                            </div>
                            <div class="form-floating-custom" style="margin-bottom:0;">
                                <label for="regEmpTelefono">WhatsApp Corporativo *</label>
                                <input type="text" id="regEmpTelefono" required placeholder="+56 9 1234 5678">
                            </div>
                        </div>
                    </div>

                    <div class="form-floating-custom">
                        <label for="regEmpPassword"><i class="fas fa-lock"></i> Contraseña de Acceso B2B *</label>
                        <input type="password" id="regEmpPassword" required placeholder="Mínimo 6 caracteres" minlength="6" autocomplete="new-password">
                    </div>

                    <p style="font-size:0.78rem; color:#CBD5E1; line-height:1.5; margin-bottom:1.35rem;">
                        Al registrar la empresa aceptas los <a href="terminos-condiciones.php" target="_blank" style="color:#7DD3FC; font-weight:600;">Términos y Condiciones</a> y la emisión de facturación electrónica DTE con validez tributaria.
                    </p>

                    <button type="submit" class="btn-submit-auth" id="btnRegisterEmpresaSubmit">
                        <i class="fas fa-rocket"></i> Registrar Empresa y Activar Suite B2B
                    </button>
                </form>
            </div>
        </div>
    </div>

    <footer class="sn-vault-footer">
        <div class="sn-vault-footer-inner">
            <div><strong style="color:#FFFFFF;">SinNotario</strong> — Bóveda Legal Digital · Ley N° 19.799 &amp; Ley N° 21.327</div>
            <div>Custodia Criptográfica SHA-256 · Cloudflare R2</div>
        </div>
    </footer>

    <!-- Script de Gestión de Autenticación -->
    <script src="assets/js/app.js?v=20261123_SOL0341"></script>
    <script>
        const explicitRedirect = <?= json_encode($redirectUrl) ?>;

        function resolvePostLoginRedirect(userData) {
            if (explicitRedirect && explicitRedirect.trim() !== '') {
                return explicitRedirect;
            }
            if (userData && (userData.is_b2b || userData.tipo_persona === 'JURIDICA' || userData.default_redirect === 'empresas.php')) {
                return 'empresas.php';
            }
            return 'mi-cuenta.php';
        }

        let currentAccountType = <?= json_encode($accountType) ?>;

        function switchTab(tab) {
            const btnLogin = document.getElementById('tabBtnLogin');
            const btnReg = document.getElementById('tabBtnRegister');
            const formLogin = document.getElementById('formLogin');
            const formRegPersona = document.getElementById('formRegisterPersona');
            const formRegEmpresa = document.getElementById('formRegisterEmpresa');
            const boxSelector = document.getElementById('boxAccountTypeSelector');
            const boxGoogle = document.getElementById('boxGoogleAuth');
            const alertEl = document.getElementById('authAlert');
            alertEl.style.display = 'none';

            if (tab === 'login') {
                btnLogin.classList.add('active');
                btnReg.classList.remove('active');
                formLogin.style.display = 'block';
                formRegPersona.style.display = 'none';
                formRegEmpresa.style.display = 'none';
                boxSelector.style.display = 'none';
                boxGoogle.style.display = 'block';
            } else {
                btnReg.classList.add('active');
                btnLogin.classList.remove('active');
                formLogin.style.display = 'none';
                boxSelector.style.display = 'flex';
                switchAccountType(currentAccountType);
            }
        }

        function switchAccountType(type) {
            currentAccountType = type;
            const btnPersona = document.getElementById('btnTypePersona');
            const btnEmpresa = document.getElementById('btnTypeEmpresa');
            const formRegPersona = document.getElementById('formRegisterPersona');
            const formRegEmpresa = document.getElementById('formRegisterEmpresa');
            const boxGoogle = document.getElementById('boxGoogleAuth');
            const alertEl = document.getElementById('authAlert');
            alertEl.style.display = 'none';

            if (type === 'empresa') {
                btnEmpresa.style.background = '#0284C7';
                btnEmpresa.style.color = '#FFFFFF';
                btnEmpresa.style.borderColor = 'rgba(125,211,252,0.55)';
                btnPersona.style.background = 'transparent';
                btnPersona.style.color = '#CBD5E1';
                btnPersona.style.borderColor = 'transparent';
                formRegEmpresa.style.display = 'block';
                formRegPersona.style.display = 'none';
                boxGoogle.style.display = 'none'; // Sin Google para cuentas jurídicas
            } else {
                btnPersona.style.background = '#0284C7';
                btnPersona.style.color = '#FFFFFF';
                btnPersona.style.borderColor = 'rgba(125,211,252,0.55)';
                btnEmpresa.style.background = 'transparent';
                btnEmpresa.style.color = '#CBD5E1';
                btnEmpresa.style.borderColor = 'transparent';
                formRegPersona.style.display = 'block';
                formRegEmpresa.style.display = 'none';
                boxGoogle.style.display = 'block'; // Disponible para personas
            }
        }

        function showAlert(msg, isSuccess = false) {
            const el = document.getElementById('authAlert');
            el.className = 'auth-alert ' + (isSuccess ? 'success' : 'error');
            el.innerHTML = (isSuccess ? '<i class="fas fa-check-circle"></i> ' : '<i class="fas fa-exclamation-triangle"></i> ') + msg;
            el.style.display = 'block';
        }

        let active2FaEmail = '';

        // 1. Enviar Login
        async function submitLogin(e) {
            e.preventDefault();
            const btn = document.getElementById('btnLoginSubmit');
            const email = document.getElementById('loginEmail').value.trim();
            const password = document.getElementById('loginPassword').value;
            const remember = document.getElementById('loginRemember').checked;

            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Validando...';

            try {
                const res = await fetch('api/index.php?action=auth_login', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ email, password, remember })
                });
                const data = await res.json();

                if (data.success) {
                    if (data.data && data.data.requires_2fa) {
                        // Activar pantalla de Desafío 2FA Dual (WhatsApp / Email)
                        active2FaEmail = data.data.email;
                        document.getElementById('formLogin').style.display = 'none';
                        document.getElementById('btnGoogleAuth').style.display = 'none';
                        document.querySelector('.auth-divider').style.display = 'none';
                        document.querySelector('.auth-tabs').style.display = 'none';

                        const isEmail = data.data.channel === 'email';
                        const targetText = isEmail 
                            ? `Hemos enviado un código a tu correo <strong>${data.data.masked_destination}</strong>`
                            : `Hemos enviado un código a tu WhatsApp <strong>${data.data.masked_destination}</strong>`;
                        document.getElementById('txt2FaTargetPhone').innerHTML = targetText;
                        document.getElementById('icon2FaBadge').textContent = isEmail ? '✉️' : '🛡️';

                        // Conmutadores de canal
                        if (isEmail) {
                            document.getElementById('lnkSwitchToEmail').style.display = 'none';
                            document.getElementById('lnkSwitchToWa').style.display = data.data.has_phone ? 'inline-block' : 'none';
                        } else {
                            document.getElementById('lnkSwitchToEmail').style.display = 'inline-block';
                            document.getElementById('lnkSwitchToWa').style.display = 'none';
                        }

                        document.getElementById('form2FA').style.display = 'block';
                        document.getElementById('input2FaCode').focus();
                        showAlert(data.data.message || 'Código de seguridad enviado.', true);
                    } else {
                        const targetUrl = resolvePostLoginRedirect(data.data);
                        const msgWelcome = (data.data && data.data.is_b2b) ? '¡Bienvenido! Entrando a tu Suite Empresas B2B...' : '¡Bienvenido! Redirigiendo a tu bóveda...';
                        showAlert(msgWelcome, true);
                        setTimeout(() => {
                            window.location.href = targetUrl;
                        }, 800);
                    }
                } else {
                    showAlert(data.error || 'Credenciales incorrectas');
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fas fa-sign-in-alt"></i> Entrar a mi Bóveda';
                }
            } catch (err) {
                showAlert('Error de conexión con el servidor: ' + err.message);
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-sign-in-alt"></i> Entrar a mi Bóveda';
            }
        }

        // 1b. Enviar Desafío 2FA (SOL-0123 / SOL-0127)
        async function submit2FA(e) {
            e.preventDefault();
            const btn = document.getElementById('btn2FaSubmit');
            const otpCode = document.getElementById('input2FaCode').value.trim();

            if (otpCode.length !== 6) {
                showAlert('Por favor ingresa los 6 dígitos del código.');
                return;
            }

            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin" style="color:#022C22;"></i> Verificando...';

            try {
                const res = await fetch('api/index.php?action=auth_verify_otp', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ email: active2FaEmail, otp_code: otpCode })
                });
                const data = await res.json();

                if (data.success) {
                    const targetUrl = resolvePostLoginRedirect(data.data);
                    const msgOk = (data.data && data.data.is_b2b) ? '¡Identidad verificada! Entrando a tu Suite Empresas...' : '¡Identidad verificada exitosamente! Entrando a tu bóveda...';
                    showAlert(msgOk, true);
                    setTimeout(() => {
                        window.location.href = targetUrl;
                    }, 800);
                } else {
                    showAlert(data.error || 'Código incorrecto o expirado.');
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fas fa-shield-alt" style="color:#022C22;"></i> Verificar y Entrar ➜';
                    document.getElementById('input2FaCode').select();
                }
            } catch (err) {
                showAlert('Error al verificar: ' + err.message);
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-shield-alt" style="color:#022C22;"></i> Verificar y Entrar ➜';
            }
        }

        // 1c. Reenviar Código 2FA (WhatsApp o Email)
        async function resend2FaCode(forceChannel = null) {
            if (!active2FaEmail) return;
            const targetName = forceChannel === 'email' ? 'tu correo...' : (forceChannel === 'whatsapp' ? 'tu WhatsApp...' : 'tu destino...');
            showAlert(`Reenviando código a ${targetName}`, true);

            try {
                const payload = { email: active2FaEmail };
                if (forceChannel) payload.channel = forceChannel;

                const res = await fetch('api/index.php?action=auth_resend_otp', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });
                const data = await res.json();
                if (data.success) {
                    const info = data.data || {};
                    showAlert(info.message || 'Nuevo código despachado exitosamente.', true);
                    if (info.masked_destination) {
                        const isEmail = info.channel === 'email';
                        document.getElementById('txt2FaTargetPhone').innerHTML = isEmail
                            ? `Hemos enviado un código a tu correo <strong>${info.masked_destination}</strong>`
                            : `Hemos enviado un código a tu WhatsApp <strong>${info.masked_destination}</strong>`;
                        document.getElementById('icon2FaBadge').textContent = isEmail ? '✉️' : '🛡️';

                        if (isEmail) {
                            document.getElementById('lnkSwitchToEmail').style.display = 'none';
                            document.getElementById('lnkSwitchToWa').style.display = 'inline-block';
                        } else {
                            document.getElementById('lnkSwitchToEmail').style.display = 'inline-block';
                            document.getElementById('lnkSwitchToWa').style.display = 'none';
                        }
                    }
                    document.getElementById('input2FaCode').value = '';
                    document.getElementById('input2FaCode').focus();
                } else {
                    showAlert(data.error || 'No fue posible reenviar el código.');
                }
            } catch (err) {
                showAlert('Error al reenviar código: ' + err.message);
            }
        }

        // 1d. Cancelar 2FA
        function cancel2Fa() {
            active2FaEmail = '';
            document.getElementById('form2FA').style.display = 'none';
            document.getElementById('formLogin').style.display = 'block';
            document.getElementById('btnGoogleAuth').style.display = 'flex';
            document.querySelector('.auth-divider').style.display = 'flex';
            document.querySelector('.auth-tabs').style.display = 'grid';
            document.getElementById('input2FaCode').value = '';
            const btn = document.getElementById('btnLoginSubmit');
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-sign-in-alt"></i> Entrar a mi Bóveda';
            document.getElementById('authAlert').style.display = 'none';
        }

        // 2a. Enviar Registro de Persona Natural
        async function submitRegisterPersona(e) {
            e.preventDefault();
            const btn = document.getElementById('btnRegisterPersonaSubmit');
            const nombre = document.getElementById('regNombre').value.trim();
            const apellido = document.getElementById('regApellido').value.trim();
            const email = document.getElementById('regEmail').value.trim();
            const rut = document.getElementById('regRut').value.trim();
            const telefono = document.getElementById('regTelefono').value.trim();
            const password = document.getElementById('regPassword').value;

            // Validar RUT si fue ingresado
            if (rut !== '' && typeof RutHelper !== 'undefined') {
                if (!RutHelper.validate(rut)) {
                    showAlert('El RUT personal ingresado es inválido. Verifica el dígito verificador.');
                    document.getElementById('regRut').focus();
                    return;
                }
            }

            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Creando cuenta personal...';

            try {
                const res = await fetch('api/index.php?action=auth_register', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        nombre, apellido, email, rut, telefono, password,
                        empresa_razon_social: null,
                        empresa_rut: null
                    })
                });
                const data = await res.json();

                if (data.success) {
                    const targetUrl = resolvePostLoginRedirect(data.data);
                    showAlert('¡Cuenta personal creada exitosamente! Ingresando a tu zona privada...', true);
                    setTimeout(() => {
                        window.location.href = targetUrl;
                    }, 800);
                } else {
                    showAlert(data.error || 'No fue posible crear la cuenta personal');
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fas fa-user-check"></i> Crear mi Cuenta Personal Gratis';
                }
            } catch (err) {
                showAlert('Error de conexión: ' + err.message);
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-user-check"></i> Crear mi Cuenta Personal Gratis';
            }
        }

        // 2b. Enviar Registro de Empresa B2B (Estricto - SOL-0344)
        async function submitRegisterEmpresa(e) {
            e.preventDefault();
            const btn = document.getElementById('btnRegisterEmpresaSubmit');
            const razonSocial = document.getElementById('regEmpRazonSocial').value.trim();
            const rutEmpresa = document.getElementById('regEmpRut').value.trim();
            const giro = document.getElementById('regEmpGiro').value.trim();
            const email = document.getElementById('regEmpEmail').value.trim();
            const repNombre = document.getElementById('regEmpRepNombre').value.trim();
            const repApellido = document.getElementById('regEmpRepApellido').value.trim();
            const repRut = document.getElementById('regEmpRepRut').value.trim();
            const telefono = document.getElementById('regEmpTelefono').value.trim();
            const password = document.getElementById('regEmpPassword').value;

            // 1. Validar RUT Empresa con Módulo 11
            if (typeof RutHelper !== 'undefined') {
                if (!RutHelper.validate(rutEmpresa)) {
                    showAlert('El RUT de la Empresa es inválido. Verifica el número y su dígito verificador.');
                    document.getElementById('regEmpRut').focus();
                    return;
                }
                if (!RutHelper.validate(repRut)) {
                    showAlert('El RUT del Representante Legal es inválido. Verifica el número y su dígito verificador.');
                    document.getElementById('regEmpRepRut').focus();
                    return;
                }
            }

            // 2. Validar estructura de Dominio de Correo
            const emailParts = email.split('@');
            if (emailParts.length !== 2 || !emailParts[1].includes('.')) {
                showAlert('El correo electrónico corporativo debe poseer un dominio válido (ej. contacto@tuempresa.cl).');
                document.getElementById('regEmpEmail').focus();
                return;
            }

            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Registrando Empresa & Activando Suite...';

            try {
                const res = await fetch('api/index.php?action=auth_register', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        nombre: repNombre,
                        apellido: repApellido,
                        email: email,
                        rut: repRut,
                        telefono: telefono,
                        password: password,
                        empresa_razon_social: razonSocial,
                        empresa_rut: rutEmpresa,
                        giro_comercial: giro,
                        rep_legal_rut: repRut
                    })
                });
                const data = await res.json();

                if (data.success) {
                    const targetUrl = resolvePostLoginRedirect(data.data);
                    showAlert('¡Empresa registrada exitosamente! Abriendo tu Suite B2B...', true);
                    setTimeout(() => {
                        window.location.href = targetUrl;
                    }, 800);
                } else {
                    showAlert(data.error || 'No fue posible registrar la empresa');
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fas fa-rocket"></i> Registrar Empresa y Activar Suite B2B';
                }
            } catch (err) {
                showAlert('Error de conexión: ' + err.message);
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-rocket"></i> Registrar Empresa y Activar Suite B2B';
            }
        }

        // 3. Callback de Google Identity Services
        async function onGoogleTokenReceived(response) {
            if (!response || !response.credential) {
                showAlert('No se recibió la credencial de Google.');
                return;
            }

            showAlert('Verificando cuenta con Google...', true);
            try {
                const res = await fetch('api/index.php?action=auth_google', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ credential: response.credential })
                });
                const data = await res.json();

                if (data.success) {
                    const targetUrl = resolvePostLoginRedirect(data.data);
                    showAlert('¡Identidad confirmada! Redirigiendo...', true);
                    setTimeout(() => {
                        window.location.href = targetUrl;
                    }, 800);
                } else {
                    showAlert(data.error || 'Error al autenticar con Google');
                }
            } catch (err) {
                showAlert('Fallo de red al comunicar con Google: ' + err.message);
            }
        }

        const hasGoogleClientId = <?= json_encode(!empty($googleClientId)) ?>;

        function handleGoogleSignIn() {
            if (!hasGoogleClientId) {
                showAlert('El acceso con Google se encuentra en fase de configuración de credenciales. Por favor utiliza tu correo y contraseña o crea tu cuenta en la pestaña "Crear Cuenta".');
                return;
            }
            if (typeof google !== 'undefined' && google.accounts && google.accounts.id) {
                google.accounts.id.prompt();
            } else {
                showAlert('Inicializando servicios de Google, por favor reintenta en un momento.');
            }
        }

        // Auto-formateo del RUT en registro si está disponible RutHelper
        document.addEventListener('DOMContentLoaded', () => {
            const rutInp = document.getElementById('regRut');
            if (rutInp && typeof RutHelper !== 'undefined') {
                RutHelper.attachToInput(rutInp);
            }
            const empRutInp = document.getElementById('regEmpRut');
            if (empRutInp && typeof RutHelper !== 'undefined') {
                RutHelper.attachToInput(empRutInp);
            }
            const repRutInp = document.getElementById('regEmpRepRut');
            if (repRutInp && typeof RutHelper !== 'undefined') {
                RutHelper.attachToInput(repRutInp);
            }
        });
    </script>
    <script src="assets/js/mobile-nav.js?v=20270101_1" defer></script>
</body>
</html>
