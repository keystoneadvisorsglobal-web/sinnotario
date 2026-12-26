<?php
/**
 * Instructivo Operativo y Manual de Usuario para Empresas B2B
 * SinNotario.cl - Keystone Advisors SpA
 * Generación imprimible y descargable a PDF vía browser nativo / descarga
 */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../database/Database.php';
require_once __DIR__ . '/../src/Services/AuthService.php';

$currentUser = AuthService::getCurrentUser();
if (empty($currentUser)) {
    $nextUrl = '/docs/manual-operativo-empresas.php' . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '');
    header('Location: /login.php?next=' . urlencode($nextUrl));
    exit;
}

if (($currentUser['role'] ?? '') !== 'admin') {
    $pdoAuthCheck = Database::getInstance();
    $stmtCompCheck = $pdoAuthCheck->prepare("SELECT id FROM companies WHERE user_id = ? OR (? != '' AND rut = ?) LIMIT 1");
    $empRutCheck = trim((string)($currentUser['empresa_rut'] ?? ''));
    $stmtCompCheck->execute([$currentUser['id'], $empRutCheck, $empRutCheck]);
    if (!$stmtCompCheck->fetchColumn()) {
        header('Location: /empresas.php');
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Instructivo Operativo Suite B2B Empresas | SinNotario.cl</title>
    <link rel="icon" type="image/svg+xml" href="/icon.svg">
    <link rel="alternate icon" type="image/png" sizes="32x32" href="../assets/logos/sinnotario-logo.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        @page {
            size: A4;
            margin: 18mm;
        }

        :root {
            --vault-bg: #030816;
            --vault-border: rgba(186, 230, 253, 0.25);
            --vault-sky: #38BDF8;
            --vault-emerald: #34D399;
            --font-display: 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif;
            --font-sans: 'Inter', system-ui, -apple-system, sans-serif;
        }

        html, body {
            background-color: #030816;
            color: #FFFFFF;
            font-family: var(--font-sans);
            line-height: 1.55;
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
            padding-block: 0.06em;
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

        .sn-btn-white-pill,
        .btn-print {
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            white-space: nowrap;
            border-radius: 9999px;
            border: none;
            background: #FFFFFF;
            padding: 0.62rem 1.35rem;
            font-family: var(--font-display);
            font-size: 14px;
            font-weight: 800;
            color: #030816 !important;
            text-decoration: none;
            cursor: pointer;
            box-shadow: 0 0 26px rgba(255, 255, 255, 0.32);
            transition: all 0.2s ease;
        }

        .sn-btn-white-pill:hover,
        .btn-print:hover {
            transform: scale(1.03);
            background: #E0F2FE;
        }

        @media (max-width: 1150px) {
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
           2. B2B OPERATIONAL MANUAL VAULT CONTAINER
           ===================================================================== */
        .manual-main-wrap {
            position: relative;
            z-index: 10;
            max-width: 980px;
            margin: 2.5rem auto 4.5rem;
            padding: 0 1.5rem;
        }

        .doc-container {
            position: relative;
            background: linear-gradient(165deg, rgba(13, 27, 58, 0.95) 0%, rgba(5, 11, 26, 0.98) 100%);
            padding: 2.75rem 2.75rem 2.5rem;
            border-radius: 24px;
            box-shadow: 0 30px 70px rgba(0, 0, 0, 0.88), inset 0 1px 0 rgba(255, 255, 255, 0.22);
            border: 1px solid var(--vault-border);
            backdrop-filter: blur(28px);
            -webkit-backdrop-filter: blur(28px);
            overflow: hidden;
        }

        .doc-container::before {
            content: '';
            position: absolute;
            top: 0;
            left: 2.5rem;
            right: 2.5rem;
            height: 3px;
            border-radius: 0 0 999px 999px;
            background: linear-gradient(90deg, transparent, #38BDF8 25%, #FFFFFF 50%, #34D399 75%, transparent);
        }

        .header-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 1rem;
            border-bottom: 1px solid rgba(186, 230, 253, 0.20);
            padding-bottom: 1.35rem;
            margin-bottom: 1.85rem;
        }

        .sn-manual-pill {
            display: inline-flex;
            align-items: center;
            gap: 0.45rem;
            border-radius: 9999px;
            border: 1.5px solid rgba(110, 231, 183, 0.8);
            background: linear-gradient(90deg, rgba(6, 40, 34, 0.95), rgba(10, 56, 48, 0.95));
            padding: 0.35rem 1rem;
            font-size: 0.76rem;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.14em;
            color: #ECFDF5;
            box-shadow: 0 0 22px rgba(52, 211, 153, 0.28);
        }

        .print-only-brand {
            display: none;
        }

        h1 {
            font-family: var(--font-display);
            color: #FFFFFF;
            font-size: clamp(1.75rem, 2.8vw, 2.35rem);
            font-weight: 800;
            letter-spacing: -0.025em;
            line-height: 1.18;
            margin: 0 0 0.75rem;
        }

        .manual-lead {
            color: #CBD5E1;
            font-size: 1rem;
            line-height: 1.6;
            margin: 0 0 1.5rem;
        }

        h2 {
            font-family: var(--font-display);
            color: #FFFFFF;
            font-size: 1.35rem;
            font-weight: 800;
            letter-spacing: -0.015em;
            margin: 2.25rem 0 1rem;
            display: flex;
            align-items: center;
            gap: 0.6rem;
        }

        h2 i {
            color: #38BDF8;
        }

        .callout {
            background: rgba(56, 189, 248, 0.13);
            border: 1px solid rgba(125, 211, 252, 0.38);
            border-left: 4px solid #38BDF8;
            padding: 1rem 1.25rem;
            border-radius: 12px;
            font-size: 0.94rem;
            color: #E0F2FE;
            margin: 1.25rem 0 1.75rem;
        }

        .callout strong {
            color: #FFFFFF;
        }

        .step-box {
            background: rgba(4, 10, 24, 0.82);
            border: 1px solid rgba(186, 230, 253, 0.20);
            border-radius: 16px;
            padding: 1.15rem 1.35rem;
            margin-bottom: 0.95rem;
            transition: border-color 0.2s ease, transform 0.2s ease;
        }

        .step-box:hover {
            border-color: rgba(125, 211, 252, 0.5);
            transform: translateX(2px);
        }

        .step-box-header {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            margin-bottom: 0.45rem;
        }

        .step-num {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: linear-gradient(135deg, rgba(56, 189, 248, 0.25), rgba(16, 185, 129, 0.22));
            border: 1px solid rgba(125, 211, 252, 0.55);
            color: #FFFFFF;
            font-family: var(--font-display);
            font-weight: 800;
            width: 30px;
            height: 30px;
            border-radius: 9px;
            font-size: 0.88rem;
            flex-shrink: 0;
        }

        .step-box strong {
            font-family: var(--font-display);
            font-size: 1.02rem;
            font-weight: 800;
            color: #FFFFFF;
        }

        .step-box p {
            margin: 0;
            padding-left: 2.6rem;
            font-size: 0.92rem;
            color: #CBD5E1;
            line-height: 1.6;
        }

        .step-box code {
            background: rgba(56, 189, 248, 0.16);
            color: #BAE6FD;
            border: 1px solid rgba(125, 211, 252, 0.35);
            padding: 1px 6px;
            border-radius: 5px;
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-size: 0.82rem;
        }

        /* Pricing Table */
        .table-vault-wrap {
            overflow-x: auto;
            border: 1px solid rgba(186, 230, 253, 0.22);
            border-radius: 14px;
            background: rgba(4, 10, 24, 0.78);
            margin: 1rem 0 1.75rem;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.9rem;
        }

        th {
            background: #061024;
            color: #BAE6FD;
            font-family: var(--font-display);
            font-weight: 700;
            font-size: 0.78rem;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            padding: 12px 14px;
            text-align: left;
            border-bottom: 1px solid rgba(186, 230, 253, 0.22);
        }

        td {
            padding: 12px 14px;
            color: #F1F5F9;
            border-bottom: 1px solid rgba(148, 163, 184, 0.15);
        }

        tr.popular-row {
            background: rgba(16, 185, 129, 0.14);
        }

        tr.popular-row td {
            color: #FFFFFF;
        }

        .support-vault-box {
            background: rgba(4, 10, 24, 0.82);
            border: 1px solid rgba(186, 230, 253, 0.22);
            border-radius: 16px;
            padding: 1.25rem 1.5rem;
            font-size: 0.92rem;
            color: #CBD5E1;
            line-height: 1.75;
        }

        .support-vault-box strong {
            color: #FFFFFF;
        }

        .manual-doc-footer {
            margin-top: 2.25rem;
            text-align: center;
            font-size: 0.82rem;
            color: #94A3B8;
            border-top: 1px solid rgba(186, 230, 253, 0.18);
            padding-top: 1.25rem;
        }

        /* Site Footer */
        .sn-vault-footer {
            position: relative;
            z-index: 10;
            border-top: 1px solid rgba(255, 255, 255, 0.12);
            background: rgba(2, 6, 17, 0.92);
            padding: 1.5rem;
        }

        .sn-vault-footer-inner {
            max-width: 980px;
            margin: 0 auto;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 1rem;
            font-size: 0.84rem;
            color: #94A3B8;
        }

        @media (max-width: 640px) {
            .doc-container {
                padding: 1.75rem 1.35rem;
            }
            .step-box p {
                padding-left: 0;
                margin-top: 0.35rem;
            }
        }

        /* =====================================================================
           3. CLEAN A4 PAPER EXPORT (@media print -> window.print() PDF)
           ===================================================================== */
        @media print {
            html, body {
                background: #FFFFFF !important;
                color: #0F172A !important;
                padding: 0 !important;
            }
            .sn-vault-backdrop,
            .sn-vault-header,
            .sn-vault-footer,
            .no-print {
                display: none !important;
            }
            .manual-main-wrap {
                max-width: 100% !important;
                margin: 0 !important;
                padding: 0 !important;
            }
            .doc-container {
                background: #FFFFFF !important;
                box-shadow: none !important;
                border: none !important;
                padding: 0 !important;
                color: #0F172A !important;
            }
            .doc-container::before {
                display: none !important;
            }
            .print-only-brand {
                display: block !important;
                font-size: 1.45rem;
                font-weight: 900;
                color: #0A1C33;
            }
            .sn-manual-pill {
                background: #ECFDF5 !important;
                color: #065F46 !important;
                border: 1px solid #6EE7B7 !important;
                box-shadow: none !important;
            }
            h1, h2, .step-box strong, .callout strong, .support-vault-box strong {
                color: #0A1C33 !important;
            }
            .manual-lead, .step-box p, .support-vault-box {
                color: #334155 !important;
            }
            .callout {
                background: #F0F9FF !important;
                border-color: #0284C7 !important;
                color: #0F172A !important;
            }
            .step-box, .support-vault-box {
                background: #F8FAFC !important;
                border: 1px solid #CBD5E1 !important;
                page-break-inside: avoid;
            }
            .step-num {
                background: #0A1C33 !important;
                color: #FFFFFF !important;
                border: none !important;
            }
            .step-box code {
                background: #EFF6FF !important;
                color: #1D4ED8 !important;
                border-color: #BFDBFE !important;
            }
            .table-vault-wrap {
                background: #FFFFFF !important;
                border: 1px solid #CBD5E1 !important;
            }
            th {
                background: #0A1C33 !important;
                color: #FFFFFF !important;
            }
            td {
                color: #0F172A !important;
                border-bottom: 1px solid #CBD5E1 !important;
            }
            tr.popular-row {
                background: #ECFDF5 !important;
            }
        }
    </style>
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
                <a href="/verificar.php" class="sn-nav-item">Verificar Firma</a>
                <a href="/empresas.php" class="sn-nav-item active">
                    <i class="fas fa-building" style="color:#0284C7;"></i> Empresas
                </a>
            </nav>

            <!-- Right Executive Actions -->
            <div class="sn-header-actions">
                <a href="/empresas.php" class="sn-btn-glass">
                    <i class="fas fa-arrow-left" style="color:#7DD3FC;"></i> Suite Empresas
                </a>
                <button type="button" class="sn-btn-white-pill" onclick="window.print()">
                    <i class="fas fa-print" style="color:#0284C7;"></i> Imprimir / PDF
                </button>
            </div>
        </div>
    </header>

    <!-- 2. B2B MANUAL DOCUMENT CARD -->
    <main class="manual-main-wrap">
        <div class="doc-container">
            
            <div class="header-bar">
                <div>
                    <div class="print-only-brand">SinNotario · Suite B2B Empresas</div>
                    <div class="sn-manual-pill">
                        <i class="fas fa-check-circle" style="color:#34D399;"></i>
                        <span>Keystone Advisors SpA · Guía Oficial Empresas · Ley N° 21.327</span>
                    </div>
                </div>
                <div class="no-print">
                    <button type="button" class="btn-print" onclick="window.print()">
                        <i class="fas fa-print" style="color:#0284C7;"></i> Imprimir o Guardar PDF
                    </button>
                </div>
            </div>

            <h1>
                Guía Rápida &amp; Instructivo Operativo: <span class="sn-luminous-ice">Suite B2B Empresas</span>
            </h1>
            <p class="manual-lead">
                Aprende a emitir cientos de contratos con certificación legal en segundos, autogestionar tus bolsas de firmas prepagadas y cumplir con el Libro Digital de la Dirección del Trabajo (Ley N° 21.327).
            </p>

            <div class="callout">
                <strong>💡 Modelo Prepago 100% Flexible:</strong> Sin contratos forzosos mensuales ni permanencia. Tu empresa compra bolsas de firmas con hasta 45% de descuento y las utiliza cuando las necesite.
            </div>

            <h2><i class="fas fa-layer-group"></i> 1. Estructura y Funcionamiento de las 4 Pestañas</h2>
            
            <div class="step-box">
                <div class="step-box-header">
                    <span class="step-num">1</span>
                    <strong>Smart Bulk &amp; Emisión Masiva (CSV Específico por Plantilla)</strong>
                </div>
                <p>
                    <strong>Importante:</strong> Cada tipo de documento requiere columnas distintas en su planilla CSV/Excel. Selecciona primero la plantilla en <em>"1. Selecciona la Plantilla para Emisión Masiva"</em> y presiona <strong>"Descargar Planilla Modelo (.csv)"</strong> para obtener el formato exacto con las columnas de esa plantilla (todas comparten <code>nombre, rut, email, telefono</code> y añaden las variables propias del contrato). Al subirla, el motor valida el algoritmo Módulo 11 de cada RUT automáticamente.
                </p>
            </div>

            <div class="step-box">
                <div class="step-box-header">
                    <span class="step-num">2</span>
                    <strong>Firma en 1 Clic del Representante Legal (FES o FEA ClaveÚnica)</strong>
                </div>
                <p>
                    El representante legal no necesita firmar documento por documento: presiona <em>"Firmar Lote con 1 Clic"</em>. Si el lote es <strong>Simple (FES)</strong>, la firma del empleador se estampa automáticamente en todo el lote; si es <strong>Avanzada ClaveÚnica (FEA Spot)</strong>, el gerente realiza <strong>1 solo enrolamiento y 1 solo ingreso de PIN de 2 caracteres</strong> para firmar todos los contratos del lote simultáneamente, quedando custodiados con hash SHA-256 antes de convocar a los trabajadores.
                </p>
            </div>

            <div class="step-box">
                <div class="step-box-header">
                    <span class="step-num">3</span>
                    <strong>Exportación para Mi DT (Dirección del Trabajo)</strong>
                </div>
                <p>
                    Haz clic en <em>"Exportar Libro DT"</em>. El sistema generará el archivo CSV codificado con las columnas y formato exacto exigido por el portal Mi DT para registrar los contratos dentro de los 15 días legales y evitar multas.
                </p>
            </div>

            <div class="step-box">
                <div class="step-box-header">
                    <span class="step-num">4</span>
                    <strong>Mis Plantillas Propias (Variables Dinámicas a la Medida)</strong>
                </div>
                <p>
                    Si tu empresa tiene su propio contrato redactado por sus abogados, ve a la pestaña <em>"2. Mis Plantillas Propias"</em>, clona una plantilla oficial o crea una nueva con el editor enriquecido e inserta variables como <code>{{NOMBRE}}</code>, <code>{{RUT}}</code>, <code>{{CARGO}}</code>, <code>{{SUELDO}}</code>. Al descargar su CSV modelo, el sistema generará una columna exacta por cada variable que hayas definido.
                </p>
            </div>

            <div class="step-box">
                <div class="step-box-header">
                    <span class="step-num">5</span>
                    <strong>Expediente Digital del Trabajador y WhatsApp Propio</strong>
                </div>
                <p>
                    En la pestaña <em>"3. Expediente del Trabajador"</em> puedes buscar a cualquier colaborador por RUT o nombre para ver su carpeta digital completa (contratos, anexos, pactos, ODI y finiquitos). En <em>"4. WhatsApp Oficial"</em> puedes vincular el número corporativo de tu empresa por QR.
                </p>
            </div>

            <h2><i class="fas fa-file-csv"></i> 2. Diccionario de Columnas CSV / Excel por Plantilla</h2>
            <p style="font-size:0.88rem; color:#CBD5E1; margin-bottom:1rem;">
                Selecciona una plantilla para ver exactamente qué columnas debe tener tu archivo CSV/Excel al emitir en masa (los campos de empresa <code>{{EMPRESA_RAZON_SOCIAL}}</code>, <code>{{EMPRESA_RUT}}</code> y <code>{{REPRESENTANTE_LEGAL}}</code> se completan automáticamente desde tu perfil):
            </p>
            <?php
            $csvGuideTemplates = [
                'contrato-individual-trabajo' => ['Contrato Individual de Trabajo', 'nombre, rut, email, telefono, cargo, sueldo', 'Contrato indefinido 40h (Ley 21.561) y Ley Karin.'],
                'finiquito-laboral-mutuo-acuerdo' => ['Finiquito Laboral por Mutuo Acuerdo', 'nombre, rut, email, telefono, cargo, fecha_ingreso, fecha_egreso, monto_total_finiquito', 'Incluye liquidación de haberes y mención Art. 177 CdT.'],
                'prestacion-servicios-honorarios' => ['Prestación de Servicios Profesionales / Honorarios', 'nombre, rut, email, telefono, servicio_descripcion, honorario_mensual_bruto, fecha_inicio', 'Contrato civil Art. 2006 CC con BHE Ley 21.133.'],
                'acuerdo-confidencialidad-nda' => ['Acuerdo de Confidencialidad (NDA)', 'nombre, rut, email, telefono, cargo, finalidad_reunion', 'Reserva técnica/comercial con cláusula penal Art. 1542 CC.'],
                'contrato-arriendo-ley-21461' => ['Contrato de Arriendo Ley N° 21.461', 'nombre, rut, email, telefono, direccion_inmueble, canon_arriendo_mensual, meses_garantia', 'Arriendo habitacional con procedimiento monitorio.'],
                'anexo-modificacion-contrato' => ['Anexo Modificación de Contrato (Art. 11 CdT)', 'nombre, rut, email, telefono, fecha_contrato_original, fecha_vigencia, detalle_modificacion', 'Cambio de sueldo, jornada, cargo o funciones.'],
                'pacto-horas-extraordinarias' => ['Pacto Trimestral Horas Extras (Art. 32 CdT)', 'nombre, rut, email, telefono, motivo_horas_extra, horas_max_dia, fecha_inicio, fecha_termino', 'Máximo 2 horas/día con recargo legal 50%, vigencia 3 meses.'],
                'comprobante-feriado-legal' => ['Comprobante Feriado Legal / Vacaciones', 'nombre, rut, email, telefono, dias_habiles, fecha_salida, fecha_retorno, saldo_pendiente', 'Otorgamiento formal Art. 67 CdT y DS N° 969.'],
                'carta-amonestacion-laboral' => ['Carta de Amonestación Laboral (Art. 154 CdT)', 'nombre, rut, email, telefono, fecha_hechos, hechos_amonestacion, norma_infringida', 'Notificación formal de incumplimiento reglamentario.'],
                'anexo-teletrabajo-ley-21220' => ['Anexo de Teletrabajo (Ley N° 21.220)', 'nombre, rut, email, telefono, distribucion_teletrabajo, lugar_teletrabajo, asignacion_teletrabajo, desconexion_horas', 'Incluye asignación de conectividad y desconexión ≥12h.'],
                'constancia-odi-riesgos-ds44' => ['Constancia ODI Riesgos Laborales (DS N° 44)', 'nombre, rut, email, telefono, cargo, riesgos_identificados, epp_entregados', 'Obligación de informar riesgos y entrega de EPP.'],
                'acta-entrega-activos-ti' => ['Acta Entrega Activos TI / Corporativos', 'nombre, rut, email, telefono, detalle_activos, valor_referencial', 'Notebooks, celulares, tarjetas de acceso y herramientas.'],
                'consentimiento-datos-personales' => ['Consentimiento Datos Personales (Ley 21.719)', 'nombre, rut, email, telefono, categorias_datos, finalidad_datos', 'Autorización informada con derechos ARCO-P vigentes.'],
                'acuerdo-sla-dpa' => ['Acuerdo SLA y Protección de Datos (DPA)', 'nombre, rut, email, telefono, disponibilidad_sla, penalidad_sla, alcance_dpa', 'Niveles de servicio B2B y encargo de tratamiento de datos.'],
                'declaracion-conflicto-intereses-compliance' => ['Declaración Conflicto de Intereses y Compliance', 'nombre, rut, email, telefono, modelo_prevencion, declaracion_vinculos', 'Adhesión Leyes N° 20.393 y N° 21.595 (Delitos Económicos).'],
                'compraventa-bienes-muebles' => ['Compraventa de Bienes Muebles B2B', 'nombre, rut, email, telefono, detalle_bienes, precio_total, garantia_bienes', 'Transferencia mercantil con detalle de garantía.'],
                'orden-compra-aceptacion-comercial' => ['Orden de Compra y Aceptación Comercial', 'nombre, rut, email, telefono, numero_oc, alcance_propuesta, monto_total, plazo_entrega', 'Aceptación vinculante Art. 97 Código de Comercio.'],
            ];
            $requestedSlug = trim((string)($_GET['slug'] ?? ''));
            ?>
            <div style="margin-bottom:1rem;">
                <select id="manualTplFilter" onchange="filterManualCsvTable(this.value)" style="width:100%; max-width:480px; padding:9px 12px; border-radius:10px; border:1px solid rgba(56,189,248,0.4); background:#071126; color:#F8FAFC; font-size:0.88rem; font-weight:600;">
                    <option value="">Mostrar todas las plantillas (17 formatos oficiales)</option>
                    <?php foreach ($csvGuideTemplates as $tSlug => $tInfo): ?>
                        <option value="<?= htmlspecialchars($tSlug) ?>" <?= $requestedSlug === $tSlug ? 'selected' : '' ?>><?= htmlspecialchars($tInfo[0]) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="table-vault-wrap">
                <table id="manualCsvTable">
                    <thead>
                        <tr>
                            <th>Plantilla</th>
                            <th>Columnas Exactas del CSV / Excel</th>
                            <th>Alcance Operativo</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($csvGuideTemplates as $tSlug => $tInfo): ?>
                        <tr class="manual-csv-row" data-slug="<?= htmlspecialchars($tSlug) ?>" style="<?= ($requestedSlug !== '' && $requestedSlug !== $tSlug) ? 'display:none;' : '' ?>">
                            <td><strong style="color:#FFFFFF;"><?= htmlspecialchars($tInfo[0]) ?></strong><br><code style="font-size:0.74rem; color:#7DD3FC;"><?= htmlspecialchars($tSlug) ?></code></td>
                            <td><code style="font-size:0.78rem; color:#6EE7B7; word-break:break-word;"><?= htmlspecialchars($tInfo[1]) ?></code></td>
                            <td style="font-size:0.82rem; color:#CBD5E1;"><?= htmlspecialchars($tInfo[2]) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <script>
            function filterManualCsvTable(slug) {
                document.querySelectorAll('.manual-csv-row').forEach(function(tr) {
                    tr.style.display = (!slug || tr.getAttribute('data-slug') === slug) ? '' : 'none';
                });
            }
            </script>

            <h2><i class="fas fa-tags"></i> 3. Tarifario de Bolsas Prepagadas con Descuento (Sin Mensualidad)</h2>
            <div class="table-vault-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Bolsa / Pack</th>
                            <th>Tipo de Firma</th>
                            <th>Valor Unitario (+ IVA)</th>
                            <th>Total Prepago (+ IVA)</th>
                            <th>Uso Recomendado</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td><strong style="color:#FFFFFF;">Starter FES 10</strong></td>
                            <td>Firma Simple (FES)</td>
                            <td>$1.990 CLP</td>
                            <td>$19.900 CLP</td>
                            <td style="color:#BAE6FD;">Piloto y primeros documentos</td>
                        </tr>
                        <tr>
                            <td><strong style="color:#FFFFFF;">Pack FES 50</strong></td>
                            <td>Firma Simple (FES)</td>
                            <td>$1.690 CLP</td>
                            <td>$84.500 CLP</td>
                            <td style="color:#BAE6FD;">Anexos, ODI y constancias (40% ahorro)</td>
                        </tr>
                        <tr class="popular-row">
                            <td><strong style="color:#6EE7B7;">Pack FES 200 (Popular)</strong></td>
                            <td>Firma Simple (FES)</td>
                            <td><strong>$1.290 CLP</strong></td>
                            <td><strong>$258.000 CLP</strong></td>
                            <td><strong style="color:#6EE7B7;">Nómina masiva (55% ahorro)</strong></td>
                        </tr>
                        <tr>
                            <td><strong style="color:#FFFFFF;">Pack FES 500</strong></td>
                            <td>Firma Simple (FES)</td>
                            <td>$990 CLP</td>
                            <td>$495.000 CLP</td>
                            <td style="color:#BAE6FD;">Escala corporativa mínima</td>
                        </tr>
                        <tr>
                            <td><strong style="color:#FFFFFF;">Starter FEA 10</strong></td>
                            <td>Avanzada ClaveÚnica (FEA)</td>
                            <td>$3.990 CLP</td>
                            <td>$39.900 CLP</td>
                            <td style="color:#7DD3FC;">Contratos y finiquitos puntuales</td>
                        </tr>
                        <tr>
                            <td><strong style="color:#FFFFFF;">Pack FEA 50</strong></td>
                            <td>Avanzada ClaveÚnica (FEA)</td>
                            <td>$3.490 CLP</td>
                            <td>$174.500 CLP</td>
                            <td style="color:#7DD3FC;">30% de ahorro en FEA</td>
                        </tr>
                        <tr>
                            <td><strong style="color:#FFFFFF;">Pack FEA 200</strong></td>
                            <td>Avanzada ClaveÚnica (FEA)</td>
                            <td>$2.790 CLP</td>
                            <td>$558.000 CLP</td>
                            <td style="color:#7DD3FC;">45% de ahorro para contratos de trabajo</td>
                        </tr>
                        <tr>
                            <td><strong style="color:#FFFFFF;">Pack FEA 500 Enterprise</strong></td>
                            <td>Avanzada ClaveÚnica (FEA)</td>
                            <td>$1.990 CLP</td>
                            <td>$995.000 CLP</td>
                            <td style="color:#7DD3FC;">Tarifa mínima FEA garantizada</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <h2><i class="fas fa-headset"></i> 4. Soporte y Atención Corporativa</h2>
            <div class="support-vault-box">
                Para asistencia en la configuración de la instancia de WhatsApp de tu empresa o consultas operativas:<br>
                • Correo de Operaciones: <strong>contacto@sinnotario.cl</strong><br>
                • WhatsApp de Soporte: <strong><?= htmlspecialchars(AppSettings::getWhatsAppPhoneDisplay()) ?></strong><br>
                • Portal Corporativo: <strong>https://sinnotario.cl/empresas.php</strong>
            </div>

            <div class="manual-doc-footer">
                Documento Informativo Oficial SinNotario • Keystone Advisors SpA • Santiago de Chile
            </div>

        </div>
    </main>

    <footer class="sn-vault-footer">
        <div class="sn-vault-footer-inner">
            <div><strong style="color:#FFFFFF;">SinNotario</strong> — Bóveda Legal Digital &amp; Suite Corporativa B2B · Keystone Advisors.</div>
            <div>Ley N° 19.799 &amp; Ley N° 21.327 · Custodia Cloudflare R2</div>
        </div>
    </footer>

</body>
</html>
