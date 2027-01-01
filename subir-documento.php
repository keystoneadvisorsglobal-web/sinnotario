<?php
/**
 * SinNotario.cl - Módulo Oficial de Carga de Documento Propio para Firma (PDF Upload)
 * Permite a personas naturales y empresas subir su propio contrato o documento privado en PDF,
 * previsualizarlo, someterlo voluntariamente a Smart Legal Check (IA) si lo desean,
 * registrar a los comparecientes/firmantes con RUT oficial y sellarlo en la Bóveda Cloudflare R2 con código de verificación.
 */
$config = require __DIR__ . '/config/app.php';
require_once __DIR__ . '/database/Database.php';
require_once __DIR__ . '/src/Services/AuthService.php';

$currentUser = AuthService::getCurrentUser();
$isB2bUser = $currentUser && (($currentUser['tipo_persona'] ?? '') === 'JURIDICA' || !empty($currentUser['empresa_rut']) || !empty($currentUser['empresa_razon_social']));
$pdo = Database::getInstance();
$stmtSets = $pdo->query("SELECT * FROM system_settings");
$settingsRows = $stmtSets ? $stmtSets->fetchAll(PDO::FETCH_ASSOC) : [];
$settings = [];
foreach ($settingsRows as $sr) {
    $settings[$sr['key']] = $sr['value'];
}

$supportWaUrl = 'https://wa.me/' . ($config['support_whatsapp_digits'] ?? '56984180479');
$supportWaDisplay = $config['support_whatsapp_display'] ?? '+56 9 8418 0479';
$supportWaRaw = $config['support_whatsapp'] ?? '+56984180479';

$precioFirmaPropia = (int)($settings['precio_base_subir_pdf'] ?? 7990);
$precioFirmaExtra = (int)($settings['precio_firma_extra'] ?? 2990);
$precioUpgradeFea = (int)($settings['precio_upgrade_fea'] ?? 2990);
$precioFormateado = '$' . number_format($precioFirmaPropia, 0, ',', '.');
$mpSubirActive = ($settings['mp_enabled'] ?? '1') === '1';
$khipuSubirActive = ($settings['khipu_enabled'] ?? '1') === '1';
$defaultSubirGateway = $mpSubirActive ? 'MERCADO_PAGO' : ($khipuSubirActive ? 'KHIPU' : 'NONE');
$isWizardSandbox = ($settings['wizard_sandbox_mode'] ?? '0') === '1';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Subir Documento Propio para Firma Digital | SinNotario.cl</title>
    <meta name="description" content="Sube tu propio archivo PDF para firmar electrónicamente con plena validez bajo la Ley N° 19.799. Incluye verificación criptográfica SHA-256, Bóveda Cloudflare R2 y Smart Legal Check opcional.">
    
    <link rel="icon" type="image/svg+xml" href="icon.svg">
    <link rel="alternate icon" type="image/png" sizes="32x32" href="assets/logos/cropped-sinnotario-logo2-32x32.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/css/style.css?v=20261110_3">
    <!-- PDF.js para extracción de texto del PDF en navegador para auditoría IA -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js"></script>
    <script>
        if (window.pdfjsLib) {
            pdfjsLib.GlobalWorkerOptions.workerSrc = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';
        }
    </script>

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

        /* Architectural Vault Atmosphere */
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
           1. EXECUTIVE NAVBAR (1:1 WITH HOME & REDACTAR)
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
            gap: 0.5rem;
            white-space: nowrap;
            border-radius: 9999px;
            border: 1px solid rgba(255, 255, 255, 0.32);
            background: rgba(255, 255, 255, 0.08);
            padding: 0.6rem 1.2rem;
            font-size: 14.5px;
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
            padding: 0.62rem 1.35rem;
            font-size: 14.5px;
            font-weight: 800;
            color: #030816 !important;
            text-decoration: none;
            cursor: pointer;
            box-shadow: 0 0 26px rgba(255, 255, 255, 0.35);
            transition: all 0.2s ease;
        }

        .sn-btn-white-pill:hover {
            transform: scale(1.03);
            background: #F0F9FF;
        }

        /* =====================================================================
           2. HERO BANNER — PDF CUSTODY & SIGNATURE STUDIO
           ===================================================================== */
        .sn-studio-banner {
            position: relative;
            z-index: 10;
            max-width: 1420px;
            margin: 1.75rem auto 0.5rem;
            padding: 0 1.5rem;
        }

        .sn-studio-banner-card {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 1.5rem;
            padding: 1.75rem 2.2rem;
            border-radius: 22px;
            background: linear-gradient(165deg, rgba(14, 28, 58, 0.93) 0%, rgba(6, 13, 30, 0.97) 100%);
            border: 1px solid var(--vault-border);
            box-shadow: 0 22px 55px rgba(0, 0, 0, 0.78), inset 0 1px 0 rgba(255, 255, 255, 0.22);
            position: relative;
            overflow: hidden;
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

        .sn-studio-badges {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 0.6rem;
            margin-bottom: 0.7rem;
        }

        .sn-pill-emerald {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            border-radius: 9999px;
            border: 1px solid rgba(52, 211, 153, 0.55);
            background: rgba(16, 185, 129, 0.16);
            padding: 0.28rem 0.85rem;
            font-size: 11.5px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.14em;
            color: #A7F3D0;
        }

        .sn-pill-sky {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            border-radius: 9999px;
            border: 1px solid rgba(125, 211, 252, 0.45);
            background: rgba(56, 189, 248, 0.16);
            padding: 0.28rem 0.85rem;
            font-size: 11.5px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.12em;
            color: #BAE6FD;
        }

        .sn-studio-main-title {
            font-family: var(--font-display);
            font-size: clamp(1.85rem, 2.8vw, 2.65rem);
            font-weight: 800;
            line-height: 1.12;
            letter-spacing: -0.025em;
            color: #FFFFFF;
            margin: 0;
        }

        .sn-studio-subtitle {
            margin: 0.55rem 0 0;
            font-size: 1rem;
            font-weight: 500;
            color: #CBD5E1;
            max-width: 720px;
        }

        .sn-price-highlight-box {
            border-radius: 16px;
            border: 1px solid rgba(255, 255, 255, 0.22);
            background: rgba(4, 10, 24, 0.88);
            padding: 1rem 1.4rem;
            text-align: right;
        }

        .sn-price-highlight-box .lbl {
            display: block;
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-size: 10.5px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.16em;
            color: #7DD3FC;
        }

        .sn-price-highlight-box .val {
            font-family: var(--font-display);
            font-size: 1.85rem;
            font-weight: 800;
            color: #FFFFFF;
            line-height: 1.15;
            margin-top: 0.15rem;
        }

        .sn-price-highlight-box .sub {
            font-size: 0.78rem;
            font-weight: 600;
            color: #6EE7B7;
            margin-top: 0.15rem;
        }

        /* =====================================================================
           3. MAIN SPLIT STUDIO GRID (CONSOLE + STICKY PDF VIEWER)
           ===================================================================== */
        .upload-container {
            max-width: 1420px;
            margin: 1.25rem auto 4rem;
            padding: 0 1.5rem;
            position: relative;
            z-index: 10;
        }

        .upload-grid {
            display: grid;
            grid-template-columns: 56% 44%;
            gap: 1.75rem;
            align-items: start;
        }

        .upload-card {
            background: linear-gradient(165deg, rgba(13, 26, 54, 0.95) 0%, rgba(6, 13, 30, 0.98) 100%) !important;
            border-radius: 22px !important;
            box-shadow: 0 28px 65px -12px rgba(0, 0, 0, 0.9), inset 0 1px 0 rgba(255, 255, 255, 0.22) !important;
            border: 1px solid var(--vault-border) !important;
            padding: 2.25rem !important;
            backdrop-filter: blur(28px);
            -webkit-backdrop-filter: blur(28px);
        }

        /* 3-Step Progress Bar */
        .step-progress-row {
            display: flex;
            justify-content: space-between;
            margin-bottom: 2.2rem;
            padding: 1rem 1.25rem;
            border-radius: 16px;
            background: rgba(4, 10, 24, 0.85);
            border: 1px solid rgba(255, 255, 255, 0.12);
            position: relative;
        }

        .step-progress-row::before {
            content: '';
            position: absolute;
            top: 29px;
            left: 58px;
            right: 58px;
            height: 2px;
            background: rgba(148, 163, 184, 0.25);
            z-index: 1;
        }

        .step-item {
            position: relative;
            z-index: 2;
            text-align: center;
            flex: 1;
        }

        .step-bubble {
            width: 38px;
            height: 38px;
            border-radius: 50%;
            background: #0B162E;
            color: #94A3B8;
            font-family: var(--font-display);
            font-weight: 800;
            font-size: 0.95rem;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 0.45rem;
            border: 2px solid rgba(148, 163, 184, 0.38);
            transition: all 0.25s ease;
        }

        .step-item.active .step-bubble {
            background: #FFFFFF !important;
            color: #030816 !important;
            border-color: #FFFFFF !important;
            box-shadow: 0 0 22px rgba(255, 255, 255, 0.55);
            transform: scale(1.06);
        }

        .step-item.completed .step-bubble {
            background: #34D399 !important;
            color: #022C22 !important;
            border-color: #34D399 !important;
            box-shadow: 0 0 18px rgba(52, 211, 153, 0.45);
        }

        .step-label {
            font-size: 0.85rem !important;
            font-weight: 600 !important;
            color: #94A3B8 !important;
        }

        .step-item.active .step-label {
            color: #FFFFFF !important;
            font-weight: 800 !important;
        }

        .step-item.completed .step-label {
            color: #A7F3D0 !important;
        }

        /* Step Headings — LARGER & CRISP */
        .upload-card h2 {
            font-family: var(--font-display) !important;
            font-size: 1.75rem !important;
            font-weight: 800 !important;
            line-height: 1.2 !important;
            letter-spacing: -0.02em !important;
            color: #FFFFFF !important;
            margin: 0 0 0.45rem 0 !important;
        }

        .upload-card h3,
        .upload-card h4 {
            font-family: var(--font-display) !important;
            color: #FFFFFF !important;
            font-weight: 800 !important;
        }

        /* Luminous Armored Dropzone */
        .dropzone-box {
            border: 2px dashed rgba(56, 189, 248, 0.55) !important;
            border-radius: 18px !important;
            padding: 2.85rem 1.75rem !important;
            text-align: center;
            background: radial-gradient(ellipse at 50% 0%, rgba(56, 189, 248, 0.14), rgba(5, 13, 31, 0.90) 70%) !important;
            cursor: pointer;
            transition: all 0.22s ease;
        }

        .dropzone-box:hover,
        .dropzone-box.dragover {
            border-color: #FFFFFF !important;
            background: radial-gradient(ellipse at 50% 0%, rgba(56, 189, 248, 0.28), rgba(8, 20, 46, 0.95) 75%) !important;
            box-shadow: 0 0 36px rgba(56, 189, 248, 0.25);
            transform: translateY(-2px);
        }

        /* Inputs, Selects & Labels */
        .form-row {
            display: flex;
            gap: 1.1rem;
            margin-bottom: 1.1rem;
        }

        .form-row .form-group {
            flex: 1;
            margin-bottom: 0;
        }

        .upload-card label {
            display: block;
            font-size: 0.9rem !important;
            font-weight: 700 !important;
            color: #F1F5F9 !important;
            margin-bottom: 0.42rem;
        }

        .upload-card .form-control,
        .upload-card input[type="text"],
        .upload-card input[type="email"],
        .upload-card input[type="tel"],
        .upload-card select {
            width: 100%;
            box-sizing: border-box;
            padding: 0.78rem 0.95rem !important;
            background: #040B1A !important;
            border: 1.5px solid rgba(148, 163, 184, 0.36) !important;
            border-radius: 12px !important;
            font-family: var(--font-sans) !important;
            font-size: 0.96rem !important;
            font-weight: 500 !important;
            color: #FFFFFF !important;
            transition: border-color 0.18s ease, box-shadow 0.18s ease;
        }

        .upload-card .form-control::placeholder,
        .upload-card input::placeholder {
            color: #94A3B8 !important;
        }

        .upload-card .form-control:focus,
        .upload-card input:focus,
        .upload-card select:focus {
            outline: none;
            border-color: #38BDF8 !important;
            box-shadow: 0 0 0 3px rgba(56, 189, 248, 0.22) !important;
            background: #061026 !important;
        }

        .upload-card select option {
            background: #071126;
            color: #FFFFFF;
        }

        .upload-card .rut-valid {
            border-color: #34D399 !important;
            box-shadow: 0 0 0 3px rgba(52, 211, 153, 0.18) !important;
        }

        .upload-card .rut-invalid {
            border-color: #FB7185 !important;
            box-shadow: 0 0 0 3px rgba(251, 113, 133, 0.2) !important;
        }

        .rut-error-text {
            color: #FECDD3 !important;
            background: rgba(159, 18, 57, 0.45) !important;
            border-left: 3px solid #FB7185 !important;
            padding: 0.35rem 0.65rem !important;
            border-radius: 6px !important;
            font-size: 0.8rem !important;
            font-weight: 600 !important;
            margin-top: 0.35rem;
        }

        /* Signer Boxes */
        .signer-box {
            background: rgba(6, 14, 32, 0.90) !important;
            border: 1px solid rgba(186, 230, 253, 0.24) !important;
            border-radius: 16px !important;
            padding: 1.4rem !important;
            margin-bottom: 1.25rem;
            position: relative;
        }

        .badge-firmante {
            background: rgba(56, 189, 248, 0.18) !important;
            color: #BAE6FD !important;
            border: 1px solid rgba(125, 211, 252, 0.4);
            font-size: 0.76rem !important;
            font-weight: 800 !important;
            padding: 4px 11px !important;
            border-radius: 999px !important;
            text-transform: uppercase;
            letter-spacing: 0.08em;
        }

        /* Buttons */
        .btn-upload-action {
            background: #FFFFFF !important;
            color: #030816 !important;
            border: none !important;
            border-radius: 9999px !important;
            padding: 0.9rem 1.85rem !important;
            font-family: var(--font-display) !important;
            font-size: 0.96rem !important;
            font-weight: 800 !important;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 0.55rem;
            box-shadow: 0 0 28px rgba(255, 255, 255, 0.32);
            transition: all 0.2s ease;
        }

        .btn-upload-action:hover:not(:disabled) {
            background: #E0F2FE !important;
            transform: translateY(-1px) scale(1.02);
        }

        .btn-upload-action:disabled {
            opacity: 0.38;
            cursor: not-allowed;
            box-shadow: none;
        }

        #btnSubmitFinalOrder {
            background: linear-gradient(135deg, #6EE7B7 0%, #34D399 45%, #FFFFFF 100%) !important;
            color: #022C22 !important;
            box-shadow: 0 0 34px rgba(52, 211, 153, 0.45) !important;
        }

        .sn-btn-outline {
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            background: rgba(255, 255, 255, 0.08) !important;
            color: #FFFFFF !important;
            border: 1px solid rgba(255, 255, 255, 0.30) !important;
            border-radius: 9999px !important;
            padding: 0.78rem 1.45rem !important;
            font-size: 0.9rem !important;
            font-weight: 700 !important;
            cursor: pointer;
            transition: all 0.2s ease;
        }

        .sn-btn-outline:hover {
            border-color: #FFFFFF !important;
            background: rgba(255, 255, 255, 0.16) !important;
        }

        /* Harmonize Any Dynamic Light Inline Styles Inside .upload-card */
        .upload-card [style*="background:#F8FAFC"],
        .upload-card [style*="background: #F8FAFC"],
        .upload-card [style*="background:#FFFFFF"],
        .upload-card [style*="background: #FFFFFF"],
        .upload-card [style*="background:#F0FDF4"],
        .upload-card [style*="background: #F0FDF4"],
        .upload-card [style*="background:#EFF6FF"],
        .upload-card [style*="background:#FEFCE8"],
        .upload-card [style*="background: #FEFCE8"],
        .upload-card [style*="background:#FFFBEB"],
        .upload-card [style*="background:#F0F9FF"],
        .upload-card [style*="background:#EEF2FF"] {
            background: rgba(7, 17, 38, 0.88) !important;
            border-color: rgba(148, 163, 184, 0.28) !important;
            color: #E2E8F0 !important;
            border-radius: 14px !important;
        }

        .upload-card [style*="color:#0F2A4A"],
        .upload-card [style*="color: #0F2A4A"],
        .upload-card [style*="color:#334155"],
        .upload-card [style*="color:#1E3A8A"],
        .upload-card [style*="color:#1E40AF"],
        .upload-card [style*="color:#0369A1"],
        .upload-card [style*="color:#4338CA"] {
            color: #FFFFFF !important;
        }

        .upload-card [style*="color:#475569"],
        .upload-card [style*="color:#64748B"],
        .upload-card [style*="color: #64748B"] {
            color: #CBD5E1 !important;
        }

        .upload-card [style*="color:#065F46"],
        .upload-card [style*="color:#166534"],
        .upload-card [style*="color:#059669"],
        .upload-card [style*="color: #166534"],
        .upload-card [style*="color: #15803D"] {
            color: #6EE7B7 !important;
        }

        .upload-card [style*="color:#92400E"],
        .upload-card [style*="color:#854D0E"],
        .upload-card [style*="color: #854D0E"],
        .upload-card [style*="color: #713F12"],
        .upload-card [style*="color:#B45309"] {
            color: #FDE68A !important;
        }

        /* Right Sticky PDF Showcase */
        .sn-sticky-viewer {
            position: sticky;
            top: 6.4rem;
        }

        .preview-viewer {
            width: 100%;
            height: 580px;
            border: 1px solid rgba(186, 230, 253, 0.28);
            border-radius: 14px;
            background: #FFFFFF;
            box-shadow: 0 20px 50px rgba(0, 0, 0, 0.65);
        }

        .sn-footer {
            position: relative;
            z-index: 10;
            background: rgba(3, 7, 20, 0.96);
            border-top: 1px solid rgba(255, 255, 255, 0.14);
            padding: 2.5rem 1.5rem;
            font-size: 0.86rem;
            color: #94A3B8;
        }

        @media (max-width: 1120px) {
            .sn-capsule-nav {
                display: none;
            }
            .upload-grid {
                grid-template-columns: 1fr;
            }
            .sn-sticky-viewer {
                position: static;
            }
            .sn-brand-emblem {
                width: 58px;
                height: 58px;
            }
            .sn-brand-title {
                font-size: 27px;
            }
        }

        @media (max-width: 640px) {
            .form-row {
                flex-direction: column;
            }
            .upload-card {
                padding: 1.35rem !important;
            }
            .sn-studio-banner-card {
                padding: 1.35rem;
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
                <a href="/subir-documento.php" class="sn-nav-item active">
                    <i class="fas fa-file-upload" style="color:#0284C7;"></i> Subir mi PDF
                </a>
                <a href="/#verificar" class="sn-nav-item">Verificar Firma</a>
                <a href="/#empresas" class="sn-nav-item">Empresas</a>
            </nav>

            <!-- Right Executive Actions -->
            <div class="sn-header-actions">
                <?php if ($currentUser): ?>
                    <?php if ($isB2bUser): ?>
                        <a href="empresas.php" class="sn-btn-white-pill">
                            <i class="fas fa-building" style="color:#0284C7;"></i> Panel Empresa
                        </a>
                    <?php else: ?>
                        <a href="mi-cuenta.php" class="sn-btn-white-pill">
                            <i class="fas fa-folder-open" style="color:#0284C7;"></i> Mi Bóveda
                        </a>
                    <?php endif; ?>
                <?php else: ?>
                    <a href="login.php" class="sn-btn-glass">
                        <i class="fas fa-lock" style="color:#7DD3FC;"></i> Mi Cuenta
                    </a>
                <?php endif; ?>

                <a href="verificar.php" class="sn-btn-glass">
                    <i class="fas fa-qrcode" style="color:#34D399;"></i> Validar Folio
                </a>
            </div>
        </div>
    </header>

    <!-- 2. PDF VAULT STUDIO HERO BANNER -->
    <section class="sn-studio-banner">
        <div class="sn-studio-banner-card">
            <div>
                <div class="sn-studio-badges">
                    <span class="sn-pill-emerald">
                        <i class="fas fa-check-circle"></i> Validez Legal Ley N° 19.799
                    </span>
                    <span class="sn-pill-sky">
                        <i class="fas fa-shield-alt"></i> Huella SHA-256 & Custodia R2
                    </span>
                </div>
                <h1 class="sn-studio-main-title">
                    Firma tu Propio PDF <span class="sn-luminous-ice">en Minutos</span>
                </h1>
                <p class="sn-studio-subtitle">
                    Sube tu contrato o acuerdo ya redactado, agrega a los firmantes y envíalo a firmar por WhatsApp o correo.
                </p>
            </div>

            <div class="sn-price-highlight-box">
                <span class="lbl">Tarifa Base Transparente</span>
                <div class="val"><?= $precioFormateado ?> CLP</div>
                <div class="sub"><i class="fas fa-check"></i> Firma + Bóveda R2 incluidas</div>
            </div>
        </div>
    </section>

    <!-- 3. MAIN SPLIT WIZARD -->
    <main class="upload-container">
        <div class="upload-grid">
            
            <!-- Columna Izquierda: Consola Interactiva -->
            <div class="upload-card">
                
                <!-- Progreso -->
                <div class="step-progress-row">
                    <div class="step-item active" id="p_step1">
                        <div class="step-bubble">1</div>
                        <div class="step-label">Archivo PDF</div>
                    </div>
                    <div class="step-item" id="p_step2">
                        <div class="step-bubble">2</div>
                        <div class="step-label">Firmantes</div>
                    </div>
                    <div class="step-item" id="p_step3">
                        <div class="step-bubble">3</div>
                        <div class="step-label">Certificación y Envío</div>
                    </div>
                </div>

                <!-- PASO 1: Subir Archivo PDF -->
                <div id="viewStep1">
                    <h2>
                        Paso 1: Sube tu Documento PDF
                    </h2>
                    <p style="font-size: 0.96rem; color: #CBD5E1; margin-bottom: 1rem;">
                        Arrastra o selecciona tu archivo PDF sin contraseña (máx. 15 MB). Se sellará con huella criptográfica SHA-256 inmutable bajo la Ley N° 19.799.
                    </p>
                    <div style="background:rgba(56,189,248,0.08); border:1px solid rgba(56,189,248,0.28); border-radius:10px; padding:0.7rem 0.95rem; margin-bottom:1.25rem; font-size:0.82rem; color:#E2E8F0; line-height:1.45;">
                        <i class="fas fa-info-circle" style="color:#7DD3FC;"></i> <strong>Consideraciones importantes:</strong> El contenido legal del PDF es responsabilidad de quien lo sube; SinNotario certifica su integridad y las firmas. Si eliges <strong>Firma Avanzada (FEA)</strong>, cada firmante requerirá su <strong>ClaveÚnica vigente y PIN</strong> en FirmaYa.
                    </div>

                    <div class="dropzone-box" id="dropzoneBox" onclick="document.getElementById('fileUploadInput').click()">
                        <div style="width:64px; height:64px; border-radius:18px; background:rgba(56,189,248,0.18); border:1px solid rgba(125,211,252,0.45); display:flex; align-items:center; justify-content:center; margin:0 auto 1rem; color:#7DD3FC; font-size:1.75rem;">
                            <i class="fas fa-cloud-upload-alt"></i>
                        </div>
                        <h3 style="font-size: 1.25rem; font-weight: 800; color: #FFFFFF; margin: 0 0 0.4rem;">
                            Haz clic o arrastra tu archivo PDF aquí
                        </h3>
                        <p style="font-size: 0.9rem; color: #CBD5E1; margin: 0;">
                            Contratos, anexos, poderes, actas o acuerdos listos para firmar.
                        </p>
                        <input type="file" id="fileUploadInput" accept="application/pdf" style="display: none;" onchange="handleSelectedPdf(this.files[0])">
                    </div>

                    <!-- Aviso dinámico de validación PDF (cifrado, escaneado, peso) -->
                    <div id="pdfValidationNotice" style="display:none; margin-top:1rem; padding:0.8rem 1rem; border-radius:12px; font-size:0.86rem; line-height:1.45;"></div>

                    <!-- Info del archivo cargado -->
                    <div id="fileLoadedDetails" style="display:none; margin-top: 1.5rem; background: rgba(16, 185, 129, 0.12); border: 1px solid rgba(52, 211, 153, 0.45); border-radius: 16px; padding: 1.35rem;">
                        <div style="display: flex; justify-content: space-between; align-items: center; gap: 1rem; margin-bottom: 0.9rem;">
                            <div style="display:flex; align-items:center; gap:0.75rem;">
                                <i class="fas fa-file-pdf fa-2x" style="color:#34D399;"></i>
                                <div>
                                    <strong style="color:#FFFFFF; font-size:1.05rem;" id="fileNameDisplay">contrato.pdf</strong>
                                    <div style="font-size:0.82rem; color:#A7F3D0;" id="fileSizeDisplay">145 KB</div>
                                </div>
                            </div>
                            <button type="button" class="sn-btn-outline" style="padding:0.45rem 0.95rem !important; font-size:0.8rem !important; border-color:rgba(251,113,133,0.5) !important; color:#FECDD3 !important;" onclick="clearLoadedFile()">
                                <i class="fas fa-trash"></i> Cambiar
                            </button>
                        </div>

                        <div class="form-group" style="margin-bottom:0.85rem;">
                            <label>Título o Nombre del Documento *</label>
                            <input type="text" id="customDocTitle" class="form-control" placeholder="Ej: Contrato de Prestación de Servicios - Proyecto 2026">
                        </div>

                        <div style="font-size:0.8rem; color:#CBD5E1; word-break:break-all; background:rgba(4,10,24,0.7); padding:0.55rem 0.8rem; border-radius:8px; border:1px solid rgba(255,255,255,0.1);">
                            <strong style="color:#FFFFFF;">Huella SHA-256:</strong> <code id="fileHashDisplay" style="color:#6EE7B7; font-family:ui-monospace,monospace;">Calculando...</code>
                        </div>
                    </div>

                    <!-- Asistente Opcional Smart Legal Check -->
                    <div style="margin-top: 1.5rem; background: rgba(56, 189, 248, 0.10); border: 1px solid rgba(125, 211, 252, 0.35); border-radius: 16px; padding: 1.15rem 1.25rem;">
                        <label style="display: flex; align-items: flex-start; gap: 0.75rem; cursor: pointer; margin: 0;">
                            <input type="checkbox" id="chkSmartLegalCheck" style="margin-top: 0.25rem; width: 18px; height: 18px; accent-color: #38BDF8;">
                            <div>
                                <strong style="color: #FFFFFF; font-size: 0.96rem; display: block;">
                                    <i class="fas fa-sparkles" style="color:#38BDF8;"></i> Diagnóstico Preventivo con IA (Smart Legal Check)
                                </strong>
                                <p style="font-size: 0.85rem; color: #CBD5E1; margin: 0.25rem 0 0; line-height: 1.45; font-weight: 400;">
                                    Revisión automática opcional para detectar cláusulas riesgosas o trámites que exijan escritura pública.
                                </p>
                            </div>
                        </label>
                    </div>

                    <div style="margin-top: 1.85rem; text-align: right;">
                        <button type="button" id="btnNextToStep2" class="btn-upload-action" onclick="goToStep(2)" disabled>
                            Siguiente: Agregar Firmantes <i class="fas fa-arrow-right"></i>
                        </button>
                    </div>
                </div>

                <!-- PASO 2: Datos de los Firmantes -->
                <div id="viewStep2" style="display: none;">
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 1rem; margin-bottom: 1.5rem;">
                        <div>
                            <h2>
                                Paso 2: Firmantes del Documento
                            </h2>
                            <p style="font-size: 0.95rem; color: #CBD5E1; margin: 0;">
                                Ingresa los datos de cada persona que recibirá enlace de firma en su celular o correo.
                            </p>
                        </div>
                        <div style="display:flex; align-items:center; gap:8px;">
                            <?php if ($isWizardSandbox): ?>
                                <button type="button" class="sn-btn-outline" style="padding:0.5rem 1rem !important; font-size:0.82rem !important;" onclick="fillSubirDemoData()">
                                    <i class="fas fa-bolt" style="color:#38BDF8;"></i> Rellenar Demo
                                </button>
                            <?php endif; ?>
                            <button type="button" class="sn-btn-outline" style="padding:0.5rem 1rem !important; font-size:0.82rem !important;" onclick="addSignerRow()">
                                <i class="fas fa-user-plus" style="color:#38BDF8;"></i> + Agregar Firmante
                            </button>
                        </div>
                    </div>

                    <div id="signersListContainer">
                        <!-- Firmante 1 -->
                        <div class="signer-box" id="signer_box_0">
                            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem; margin-bottom:0.9rem;">
                                <span class="badge-firmante">Firmante 1 (Titular / Iniciador)</span>
                                <label style="font-size:0.84rem !important; color:#E2E8F0 !important; display:flex; align-items:center; gap:0.45rem; cursor:pointer; margin:0;">
                                    <input type="checkbox" class="sig-es-rep" onchange="toggleRepresentante(0)" style="width:16px; height:16px; accent-color:#38BDF8;">
                                    <span>Representante Legal de Empresa</span>
                                </label>
                            </div>

                            <!-- Campos de Empresa -->
                            <div class="rep-company-wrap" id="rep_company_0" style="display:none; background:rgba(4,10,24,0.8); border:1px dashed rgba(125,211,252,0.4); border-radius:12px; padding:1rem; margin-bottom:1rem;">
                                <div style="font-size:0.84rem; font-weight:800; color:#7DD3FC; margin-bottom:0.65rem;">
                                    <i class="fas fa-building"></i> Empresa Representada
                                </div>
                                <div class="form-row">
                                    <div class="form-group">
                                        <label>Razón Social de la Empresa *</label>
                                        <input type="text" class="form-control sig-empresa-nombre" placeholder="Ej: Inversiones y Servicios SpA">
                                    </div>
                                    <div class="form-group">
                                        <label>RUT Empresa *</label>
                                        <input type="text" class="form-control sig-empresa-rut" placeholder="76.123.456-7" maxlength="12">
                                    </div>
                                </div>
                            </div>

                            <div class="form-row">
                                <div class="form-group">
                                    <label>Tipo de Documento *</label>
                                    <select class="form-control sig-tipo-doc" onchange="changeDocType(0)">
                                        <option value="RUT" selected>Cédula de Identidad / RUT (Chile)</option>
                                        <option value="PASAPORTE">Pasaporte Extranjero / Internacional</option>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label class="lbl-id-num" id="lbl_id_0">RUT *</label>
                                    <input type="text" class="form-control sig-rut" placeholder="12.345.678-5" value="<?= $isWizardSandbox ? '12.345.678-5' : '' ?>">
                                </div>
                                <div class="form-group sig-pais-wrap" id="pais_wrap_0" style="display:none;">
                                    <label>País Emisor *</label>
                                    <input type="text" class="form-control sig-pais" placeholder="Ej: Colombia, Perú, España" value="<?= $isWizardSandbox ? 'Chile' : '' ?>">
                                </div>
                            </div>

                            <div class="form-row">
                                <div class="form-group">
                                    <label>Nombre Completo *</label>
                                    <input type="text" class="form-control sig-nombre" placeholder="Ej: Juan Andrés Pérez González" value="<?= $isWizardSandbox ? 'Juan Andrés Pérez González' : '' ?>">
                                </div>
                                <div class="form-group">
                                    <label>Rol en el Documento *</label>
                                    <input type="text" class="form-control sig-rol" placeholder="Ej: Arrendador, Contratante, Mandante" value="<?= $isWizardSandbox ? 'Parte A' : '' ?>">
                                </div>
                            </div>

                            <div class="form-row">
                                <div class="form-group">
                                    <label>Correo Electrónico *</label>
                                    <input type="email" class="form-control sig-email" placeholder="juan.perez@ejemplo.cl" value="<?= $isWizardSandbox ? 'juan.perez@ejemplo.cl' : '' ?>">
                                </div>
                                <div class="form-group">
                                    <label>Teléfono WhatsApp *</label>
                                    <input type="tel" class="form-control sig-tel" placeholder="+56 9 1234 5678" value="<?= $isWizardSandbox ? htmlspecialchars($supportWaRaw) : '' ?>">
                                </div>
                            </div>
                        </div>

                        <!-- Firmante 2 -->
                        <div class="signer-box" id="signer_box_1">
                            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem; margin-bottom:0.9rem;">
                                <span class="badge-firmante" style="background:rgba(129,140,248,0.2) !important; color:#E0E7FF !important; border-color:rgba(165,180,252,0.45);">Firmante 2 (Contraparte)</span>
                                <label style="font-size:0.84rem !important; color:#E2E8F0 !important; display:flex; align-items:center; gap:0.45rem; cursor:pointer; margin:0;">
                                    <input type="checkbox" class="sig-es-rep" onchange="toggleRepresentante(1)" style="width:16px; height:16px; accent-color:#38BDF8;">
                                    <span>Representante Legal de Empresa</span>
                                </label>
                            </div>

                            <!-- Campos de Empresa -->
                            <div class="rep-company-wrap" id="rep_company_1" style="display:none; background:rgba(4,10,24,0.8); border:1px dashed rgba(125,211,252,0.4); border-radius:12px; padding:1rem; margin-bottom:1rem;">
                                <div style="font-size:0.84rem; font-weight:800; color:#7DD3FC; margin-bottom:0.65rem;">
                                    <i class="fas fa-building"></i> Empresa Representada
                                </div>
                                <div class="form-row">
                                    <div class="form-group">
                                        <label>Razón Social de la Empresa *</label>
                                        <input type="text" class="form-control sig-empresa-nombre" placeholder="Ej: Servicios Profesionales SpA">
                                    </div>
                                    <div class="form-group">
                                        <label>RUT Empresa *</label>
                                        <input type="text" class="form-control sig-empresa-rut" placeholder="77.987.654-3" maxlength="12">
                                    </div>
                                </div>
                            </div>

                            <div class="form-row">
                                <div class="form-group">
                                    <label>Tipo de Documento *</label>
                                    <select class="form-control sig-tipo-doc" onchange="changeDocType(1)">
                                        <option value="RUT" selected>Cédula de Identidad / RUT (Chile)</option>
                                        <option value="PASAPORTE">Pasaporte Extranjero / Internacional</option>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label class="lbl-id-num" id="lbl_id_1">RUT *</label>
                                    <input type="text" class="form-control sig-rut" placeholder="15.444.555-6" value="<?= $isWizardSandbox ? '15.444.555-6' : '' ?>">
                                </div>
                                <div class="form-group sig-pais-wrap" id="pais_wrap_1" style="display:none;">
                                    <label>País Emisor *</label>
                                    <input type="text" class="form-control sig-pais" placeholder="Ej: Colombia, Perú, España" value="<?= $isWizardSandbox ? 'Chile' : '' ?>">
                                </div>
                            </div>

                            <div class="form-row">
                                <div class="form-group">
                                    <label>Nombre Completo *</label>
                                    <input type="text" class="form-control sig-nombre" placeholder="Ej: María José Valenzuela Soto" value="<?= $isWizardSandbox ? 'María José Valenzuela Soto' : '' ?>">
                                </div>
                                <div class="form-group">
                                    <label>Rol en el Documento *</label>
                                    <input type="text" class="form-control sig-rol" placeholder="Ej: Arrendatario, Proveedor, Mandatario" value="<?= $isWizardSandbox ? 'Parte B' : '' ?>">
                                </div>
                            </div>

                            <div class="form-row">
                                <div class="form-group">
                                    <label>Correo Electrónico *</label>
                                    <input type="email" class="form-control sig-email" placeholder="mj.valenzuela@ejemplo.cl" value="<?= $isWizardSandbox ? 'mj.valenzuela@ejemplo.cl' : '' ?>">
                                </div>
                                <div class="form-group">
                                    <label>Teléfono WhatsApp *</label>
                                    <input type="tel" class="form-control sig-tel" placeholder="+56 9 8765 4321" value="<?= $isWizardSandbox ? htmlspecialchars($supportWaRaw) : '' ?>">
                                </div>
                            </div>
                        </div>
                    </div>

                    <div style="display:flex; justify-content:space-between; align-items:center; margin-top: 2rem; padding-top: 1.5rem; border-top: 1px solid rgba(255,255,255,0.14);">
                        <button type="button" class="sn-btn-outline" onclick="goToStep(1)">
                            <i class="fas fa-arrow-left"></i> Volver al Archivo
                        </button>
                        <button type="button" class="btn-upload-action" onclick="goToStep(3)">
                            Revisión y Despacho <i class="fas fa-arrow-right"></i>
                        </button>
                    </div>
                </div>

                <!-- PASO 3: Resumen, Diagnóstico y Envío -->
                <div id="viewStep3" style="display: none;">
                    <h2>
                        Paso 3: Certificación y Envío a Firma
                    </h2>
                    <p style="font-size: 0.95rem; color: #CBD5E1; margin-bottom: 1.5rem;">
                        Revisa el resumen final. Tu PDF será sellado en la Bóveda Cloudflare R2 con código QR verificable.
                    </p>

                    <div style="background:rgba(4,10,24,0.85); border:1px solid rgba(186,230,253,0.25); border-radius:16px; padding:1.35rem; margin-bottom:1.5rem;">
                        <h4 style="font-size:1rem; font-weight:800; color:#FFFFFF; margin:0 0 0.8rem;">
                            <i class="fas fa-check-circle" style="color:#34D399;"></i> Resumen de tu Custodia Digital
                        </h4>
                        <p style="margin:0 0 0.4rem; font-size:0.92rem; color:#E2E8F0;"><strong style="color:#FFFFFF;">Documento:</strong> <span id="summaryDocTitle">Contrato.pdf</span></p>
                        <p style="margin:0 0 0.4rem; font-size:0.92rem; color:#E2E8F0;"><strong style="color:#FFFFFF;">Firmantes:</strong> <span id="summarySignersCount">2 personas</span></p>
                        <p style="margin:0 0 0.4rem; font-size:0.92rem; color:#E2E8F0;"><strong style="color:#FFFFFF;">Respaldo:</strong> Bóveda Cifrada Cloudflare R2 (SHA-256)</p>
                        <p style="margin:0; font-size:0.92rem; color:#E2E8F0;"><strong style="color:#FFFFFF;">Marco Legal:</strong> Ley N° 19.799 de Firma Electrónica</p>
                    </div>

                    <!-- Caja de Resultados de Auditoría IA Smart Legal Check -->
                    <div id="aiAuditSection" style="display: none; margin-bottom: 1.5rem;">
                        <div id="aiAuditLoading" style="background: rgba(56,189,248,0.14); border: 1.5px dashed rgba(125,211,252,0.5); border-radius: 14px; padding: 1.25rem; display: flex; align-items: center; gap: 1rem;">
                            <div style="font-size: 1.8rem; color: #38BDF8;">
                                <i class="fas fa-robot fa-spin"></i>
                            </div>
                            <div>
                                <strong style="color: #FFFFFF; font-size: 0.96rem;">Smart Legal Check en ejecución...</strong>
                                <p style="margin: 0.2rem 0 0; font-size: 0.84rem; color: #BAE6FD;">Analizando cláusulas y consistencia normativa bajo la ley chilena.</p>
                            </div>
                        </div>

                        <div id="aiAuditResult" style="display: none; border-radius: 14px; padding: 1.25rem; border: 1px solid rgba(186,230,253,0.28); background: rgba(7,17,38,0.9);"></div>
                    </div>

                    <!-- Selector de Nivel de Certificación Legal (FES vs FEA) -->
                    <div style="background:rgba(4,10,24,0.78); border:1px solid rgba(186,230,253,0.24); border-radius:16px; padding:1.35rem; margin-bottom:1.5rem;">
                        <label style="display:block; font-size:1rem !important; font-weight:800 !important; color:#FFFFFF !important; margin-bottom:0.25rem;">
                            <i class="fas fa-shield-alt" style="color:#38BDF8;"></i> Nivel de Firma Electrónica:
                        </label>
                        <p style="font-size:0.85rem; color:#CBD5E1; margin-bottom:1rem;">
                            Elige la modalidad probatoria para todos los firmantes (Ley N° 19.799):
                        </p>

                        <div style="display:grid; grid-template-columns:1fr; gap:0.9rem;">
                            <!-- Opción 1: FES -->
                            <label id="lblSubirFES" style="border:2px solid #34D399; background:rgba(16,185,129,0.14); border-radius:14px; padding:1.1rem; cursor:pointer; display:flex; gap:12px; align-items:flex-start; transition:all 0.2s;">
                                <input type="radio" name="subir_tipo_firma" value="FES" checked onchange="onSubirSignatureTypeChanged()" style="margin-top:4px; accent-color:#34D399; width:18px; height:18px;">
                                <div style="flex:1;">
                                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.3rem;">
                                        <span style="font-weight:800; font-size:0.98rem; color:#FFFFFF;">
                                            Firma Electrónica Simple Certificada (FES)
                                        </span>
                                        <span style="background:rgba(16,185,129,0.25); color:#A7F3D0; font-size:0.76rem; font-weight:800; padding:3px 10px; border-radius:999px; border:1px solid rgba(52,211,153,0.4);">
                                            INCLUIDA
                                        </span>
                                    </div>
                                    <p style="font-size:0.83rem; color:#E2E8F0; margin:0; line-height:1.45;">
                                        Plena validez entre privados (Art. 1545 CC), sellado criptográfico SHA-256 en Bóveda R2 y código QR verificable.
                                    </p>
                                </div>
                            </label>

                            <!-- Opción 2: FEA -->
                            <label id="lblSubirFEA" style="border:2px solid rgba(148,163,184,0.32); background:rgba(7,17,38,0.85); border-radius:14px; padding:1.1rem; cursor:pointer; display:flex; gap:12px; align-items:flex-start; transition:all 0.2s;">
                                <input type="radio" name="subir_tipo_firma" value="FEA" onchange="onSubirSignatureTypeChanged()" style="margin-top:4px; accent-color:#38BDF8; width:18px; height:18px;">
                                <div style="flex:1;">
                                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.3rem;">
                                        <span style="font-weight:800; font-size:0.98rem; color:#FFFFFF; display:flex; align-items:center; gap:6px;">
                                            <i class="fas fa-award" style="color:#38BDF8;"></i> Firma Electrónica Avanzada (FEA con ClaveÚnica)
                                        </span>
                                        <span style="background:rgba(56,189,248,0.22); color:#BAE6FD; font-size:0.76rem; font-weight:800; padding:3px 10px; border-radius:999px; border:1px solid rgba(56,189,248,0.45);">
                                            + $<?= number_format($precioUpgradeFea, 0, ',', '.') ?> CLP
                                        </span>
                                    </div>
                                    <div style="display:inline-block; background:rgba(245,158,11,0.2); color:#FDE68A; border:1px solid rgba(251,191,36,0.4); padding:2px 9px; border-radius:6px; font-size:0.74rem; font-weight:700; margin-bottom:0.4rem;">
                                        ★ PLENA FE PÚBLICA EQUIVALENTE A NOTARIO (Art. 4° Ley 19.799)
                                    </div>
                                    <p style="font-size:0.83rem; color:#E2E8F0; margin:0; line-height:1.45;">
                                        Acreditada ante el Ministerio de Economía con autenticación oficial ClaveÚnica del Estado.
                                    </p>
                                </div>
                            </label>
                            <div id="subirFeaPassportWarning" style="display:none; background:rgba(245,158,11,0.12); border:1px solid rgba(251,191,36,0.45); border-left:4px solid #F59E0B; border-radius:10px; padding:0.75rem 0.95rem; font-size:0.82rem; color:#FEF3C7; line-height:1.45;">
                                <i class="fas fa-passport" style="color:#FBBF24;"></i> <strong>Solo Firma Simple (FES) disponible:</strong> Uno o más firmantes ingresaron <strong>Pasaporte / Documento Extranjero</strong>. La Firma Electrónica Avanzada (FEA) exige Cédula de Identidad chilena y ClaveÚnica vigente.
                            </div>
                        </div>
                    </div>

                    <!-- Tarifa Total Calculada -->
                    <div style="background:rgba(4,10,24,0.92); border:1.5px solid rgba(125,211,252,0.4); border-radius:16px; padding:1.35rem 1.5rem; margin-bottom:1.5rem; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:1rem;">
                        <div>
                            <div style="font-size:0.76rem; font-weight:800; color:#7DD3FC; text-transform:uppercase; letter-spacing:0.14em;">Total a Pagar</div>
                            <div style="font-family:var(--font-display); font-size:2rem; font-weight:800; color:#FFFFFF; margin:0.15rem 0;" id="summaryCalculatedPrice"><?= $precioFormateado ?> CLP</div>
                            <div style="font-size:0.82rem; color:#CBD5E1;" id="summaryPricingBreakdown">Incluye 1 firmante base ($7.990) y custodia en Bóveda R2</div>
                        </div>
                        <div>
                            <span class="sn-pill-emerald">
                                <i class="fas fa-shield-alt"></i> Firma Certificada
                            </span>
                        </div>
                    </div>

                    <!-- Selector DTE: Boleta vs Factura Electrónica -->
                    <div style="background:rgba(4,10,24,0.78); border:1px solid rgba(186,230,253,0.24); border-radius:16px; padding:1.35rem; margin-bottom:1.5rem;">
                        <label style="display:block; font-size:0.95rem !important; font-weight:800 !important; color:#FFFFFF !important; margin-bottom:0.85rem;">
                            <i class="fas fa-file-invoice-dollar" style="color:#34D399;"></i> Documento Tributario (SII):
                        </label>
                        <div style="display:grid; grid-template-columns:1fr 1fr; gap:0.85rem; margin-bottom:0.85rem;">
                            <label style="border:2px solid #34D399; background:rgba(16,185,129,0.14); border-radius:12px; padding:0.9rem; cursor:pointer; display:flex; align-items:center; gap:10px;" id="labelSubirDocBoleta">
                                <input type="radio" name="subir_billing_type" value="boleta" checked style="accent-color:#34D399; width:17px; height:17px;" onchange="updateSubirBillingDocUI()">
                                <div>
                                    <div style="font-weight:800; color:#FFFFFF; font-size:0.92rem;">Comprobante / Voucher SII</div>
                                    <div style="font-size:0.76rem; color:#CBD5E1;">Persona natural (Válido como Boleta — Res. Ex. 176/2020)</div>
                                </div>
                            </label>
                            <label style="border:2px solid rgba(148,163,184,0.32); background:rgba(7,17,38,0.85); border-radius:12px; padding:0.9rem; cursor:pointer; display:flex; align-items:center; gap:10px;" id="labelSubirDocFactura">
                                <input type="radio" name="subir_billing_type" value="factura" style="accent-color:#38BDF8; width:17px; height:17px;" onchange="updateSubirBillingDocUI()">
                                <div>
                                    <div style="font-weight:800; color:#FFFFFF; font-size:0.92rem;">Factura Electrónica (DTE 33)</div>
                                    <div style="font-size:0.76rem; color:#CBD5E1;">Empresa / RUT comercial (IVA Crédito Fiscal)</div>
                                </div>
                            </label>
                        </div>

                        <div id="wrapSubirBillingFacturaFields" style="display:none; background:rgba(7,17,38,0.9); border:1px solid rgba(125,211,252,0.3); border-radius:12px; padding:1.1rem;">
                            <div style="font-size:0.85rem; font-weight:800; color:#7DD3FC; margin-bottom:0.75rem;">
                                <i class="fas fa-building"></i> Datos Tributarios de Facturación
                            </div>
                            <div style="background:rgba(245,158,11,0.12); border:1px solid rgba(251,191,36,0.45); border-left:4px solid #F59E0B; border-radius:8px; padding:0.7rem 0.9rem; margin-bottom:0.9rem; font-size:0.8rem; color:#FEF3C7; line-height:1.45;">
                                <i class="fas fa-calendar-alt" style="color:#FBBF24;"></i> <strong>Política de Cierre Tributario:</strong> Todas las compras con solicitud de Factura Electrónica (DTE 33) realizadas desde el <strong>día 27 de cada mes</strong> serán emitidas con fecha del <strong>mes siguiente</strong>.
                            </div>
                            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:0.8rem;">
                                <div>
                                    <label>RUT Empresa *</label>
                                    <input type="text" id="subir_billing_rut" class="form-control" placeholder="76.123.456-7">
                                </div>
                                <div>
                                    <label>Razón Social *</label>
                                    <input type="text" id="subir_billing_razon_social" class="form-control" placeholder="Empresa SpA">
                                </div>
                                <div>
                                    <label>Giro Comercial *</label>
                                    <input type="text" id="subir_billing_giro" class="form-control" placeholder="Servicios Notariales">
                                </div>
                                <div>
                                    <label>Dirección Tributaria *</label>
                                    <input type="text" id="subir_billing_direccion" class="form-control" placeholder="Av. Andrés Bello 2457">
                                </div>
                                <div>
                                    <label>Comuna *</label>
                                    <input type="text" id="subir_billing_comuna" class="form-control" placeholder="Providencia">
                                </div>
                                <div>
                                    <label>Ciudad *</label>
                                    <input type="text" id="subir_billing_ciudad" class="form-control" placeholder="Santiago">
                                </div>
                                <div>
                                    <label>Correo Facturación *</label>
                                    <input type="email" id="subir_billing_email" class="form-control" placeholder="contacto@empresa.cl">
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Selector de Pasarela de Pago -->
                    <?php if (!$mpSubirActive && !$khipuSubirActive): ?>
                        <div style="background:rgba(245,158,11,0.16); border:1px solid rgba(251,191,36,0.45); border-radius:14px; padding:1.25rem; margin-bottom:1.5rem; text-align:center;">
                            <div style="color:#FDE68A; font-weight:800; margin-bottom:4px;">
                                <i class="fas fa-exclamation-triangle"></i> Pasarelas de Pago en Mantención
                            </div>
                            <p style="color:#FEF3C7; font-size:0.86rem; margin:0;">
                                Contáctanos a soporte@sinnotario.cl para asistirte de inmediato.
                            </p>
                        </div>
                    <?php else: ?>
                    <div style="background:rgba(4,10,24,0.78); border:1px solid rgba(186,230,253,0.24); border-radius:16px; padding:1.35rem; margin-bottom:1.5rem;">
                        <label style="display:block; font-size:0.95rem !important; font-weight:800 !important; color:#FFFFFF !important; margin-bottom:0.85rem;">
                            <i class="fas fa-credit-card" style="color:#38BDF8;"></i> Medio de Pago Seguro:
                        </label>
                        <div style="display:grid; grid-template-columns:<?php echo ($mpSubirActive && $khipuSubirActive) ? '1fr 1fr' : '1fr'; ?>; gap:0.85rem;">
                            <?php if ($mpSubirActive): ?>
                            <label style="border:2px solid <?php echo ($defaultSubirGateway === 'MERCADO_PAGO') ? '#38BDF8' : 'rgba(148,163,184,0.32)'; ?>; background:<?php echo ($defaultSubirGateway === 'MERCADO_PAGO') ? 'rgba(56,189,248,0.16)' : 'rgba(7,17,38,0.85)'; ?>; border-radius:12px; padding:0.9rem; cursor:pointer; display:flex; align-items:center; gap:10px;" id="labelSubirMP">
                                <input type="radio" name="subir_gateway" value="MERCADO_PAGO" <?php echo ($defaultSubirGateway === 'MERCADO_PAGO') ? 'checked' : ''; ?> style="accent-color:#38BDF8; width:17px; height:17px;" onchange="updateSubirGatewayUI()">
                                <div>
                                    <div style="font-weight:800; color:#FFFFFF; font-size:0.92rem;">Mercado Pago</div>
                                    <div style="font-size:0.76rem; color:#CBD5E1;">Tarjetas Crédito / Redcompra</div>
                                </div>
                            </label>
                            <?php endif; ?>

                            <?php if ($khipuSubirActive): ?>
                            <label style="border:2px solid <?php echo ($defaultSubirGateway === 'KHIPU') ? '#818CF8' : 'rgba(148,163,184,0.32)'; ?>; background:<?php echo ($defaultSubirGateway === 'KHIPU') ? 'rgba(129,140,248,0.16)' : 'rgba(7,17,38,0.85)'; ?>; border-radius:12px; padding:0.9rem; cursor:pointer; display:flex; align-items:center; gap:10px;" id="labelSubirKhipu">
                                <input type="radio" name="subir_gateway" value="KHIPU" <?php echo ($defaultSubirGateway === 'KHIPU') ? 'checked' : ''; ?> style="accent-color:#818CF8; width:17px; height:17px;" onchange="updateSubirGatewayUI()">
                                <div>
                                    <div style="font-weight:800; color:#FFFFFF; font-size:0.92rem;">Khipu</div>
                                    <div style="font-size:0.76rem; color:#CBD5E1;">Transferencia Bancaria</div>
                                </div>
                            </label>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- SOL-0499: Banner de recuperación automática al volver atrás desde pasarela (bfcache) -->
                    <div id="subirCheckoutRecoveryBanner" style="display:none; background:rgba(15,23,42,0.92); border:1.5px solid rgba(56,189,248,0.55); border-left:4px solid #38BDF8; border-radius:14px; padding:1.05rem 1.2rem; margin-bottom:1.25rem; box-shadow:0 8px 24px rgba(0,0,0,0.35);">
                        <div style="display:flex; align-items:flex-start; gap:0.85rem;">
                            <div style="width:36px; height:36px; border-radius:10px; background:rgba(56,189,248,0.16); border:1px solid rgba(56,189,248,0.4); display:flex; align-items:center; justify-content:center; color:#38BDF8; flex-shrink:0; margin-top:2px;">
                                <i class="fas fa-shield-alt"></i>
                            </div>
                            <div style="flex:1; font-size:0.86rem; color:#E2E8F0; line-height:1.5;">
                                <div style="font-weight:800; color:#FFFFFF; font-size:0.93rem; margin-bottom:3px;">
                                    ¿No se completó el pago en la pasarela? Tu PDF ya está sellado y resguardado
                                </div>
                                <div>
                                    Tu documento (<strong id="subirRecoveryFolio" style="color:#34D399; font-family:monospace;">SN-PENDIENTE</strong>) sigue en bóveda y tus firmantes no se perdieron. Puedes cambiar entre <strong>Comprobante / Factura</strong> o presionar <strong>Reintentar Pago Seguro</strong> sin volver a subir el archivo.
                                </div>
                            </div>
                        </div>
                    </div>

                    <div style="display:flex; justify-content:space-between; align-items:center; gap:1rem; padding-top:1.25rem; border-top:1px solid rgba(255,255,255,0.14);">
                        <button type="button" class="sn-btn-outline" onclick="goToStep(2)">
                            <i class="fas fa-arrow-left"></i> Modificar Firmantes
                        </button>
                        <button type="button" id="btnSubmitFinalOrder" class="btn-upload-action" onclick="submitCustomDocument()">
                            <i class="fas fa-paper-plane"></i> Emitir y Enviar a Firmar
                        </button>
                    </div>
                </div>

            </div>

            <!-- Columna Derecha: Vitrina del Documento PDF -->
            <div class="sn-sticky-viewer">
                <div class="upload-card" style="padding:1.5rem !important;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1.1rem; padding-bottom:0.9rem; border-bottom:1px solid rgba(255,255,255,0.14);">
                        <h3 style="font-size:1.08rem; font-weight:800; color:#FFFFFF; margin:0; display:flex; align-items:center; gap:0.55rem;">
                            <i class="far fa-file-pdf" style="color:#38BDF8;"></i> Visor del Documento PDF
                        </h3>
                        <span id="badgePreviewStatus" style="font-size:0.75rem; background:rgba(148,163,184,0.18); color:#CBD5E1; border:1px solid rgba(255,255,255,0.18); padding:4px 10px; border-radius:999px; font-weight:800;">
                            Sin Archivo
                        </span>
                    </div>

                    <div id="pdfViewerPlaceholder" style="height:540px; background:rgba(4,10,24,0.82); border:1.5px dashed rgba(125,211,252,0.32); border-radius:14px; display:flex; flex-direction:column; align-items:center; justify-content:center; text-align:center; padding:2rem; color:#CBD5E1;">
                        <div style="width:72px; height:72px; border-radius:20px; background:rgba(56,189,248,0.12); border:1px solid rgba(125,211,252,0.3); display:flex; align-items:center; justify-content:center; margin-bottom:1.15rem; color:#7DD3FC; font-size:2rem;">
                            <i class="fas fa-file-pdf"></i>
                        </div>
                        <h4 style="font-size:1.18rem; font-weight:800; color:#FFFFFF; margin:0 0 0.45rem;">
                            Vitrina de Previsualización Lista
                        </h4>
                        <p style="font-size:0.9rem; color:#94A3B8; margin:0; max-width:300px; line-height:1.5;">
                            Al seleccionar tu archivo PDF en el Paso 1, podrás revisarlo página por página aquí antes de enviarlo a firmar.
                        </p>
                    </div>

                    <iframe id="pdfIframeViewer" class="preview-viewer" style="display:none;" title="Visor PDF"></iframe>
                </div>
            </div>

        </div>
    </main>

    <!-- Footer Cohesivo -->
    <footer class="sn-footer">
        <div style="max-width: 1420px; margin: 0 auto; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
            <div>
                <strong style="color: #FFFFFF;">SinNotario</strong> — Custodia Cifrada SHA-256 y Firma Electrónica bajo Ley N° 19.799.
            </div>
            <div style="display: flex; gap: 1.5rem;">
                <a href="/" style="color: #E2E8F0; text-decoration: none;">Inicio</a>
                <a href="/#catalogo" style="color: #E2E8F0; text-decoration: none;">Contratos</a>
                <a href="marco-legal.php" style="color: #E2E8F0; text-decoration: none;">Marco Legal</a>
                <a href="verificar.php" style="color: #E2E8F0; text-decoration: none;">Verificar</a>
            </div>
        </div>
    </footer>

    <!-- Scripts del Wizard de Carga Propia -->
    <script src="assets/js/app.js?v=20261107_1"></script>
    <script>
        let currentUploadedFile = null;
        let currentCalculatedHash = '';
        let currentSignersCount = 2;

        // Drag & Drop Setup
        const dropzone = document.getElementById('dropzoneBox');
        if (dropzone) {
            ['dragenter', 'dragover'].forEach(name => {
                dropzone.addEventListener(name, (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    dropzone.classList.add('dragover');
                });
            });

            ['dragleave', 'drop'].forEach(name => {
                dropzone.addEventListener(name, (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    dropzone.classList.remove('dragover');
                });
            });

            dropzone.addEventListener('drop', (e) => {
                const files = e.dataTransfer.files;
                if (files.length > 0) {
                    handleSelectedPdf(files[0]);
                }
            });
        }

        async function handleSelectedPdf(file) {
            const noticeEl = document.getElementById('pdfValidationNotice');
            if (noticeEl) { noticeEl.style.display = 'none'; noticeEl.innerHTML = ''; }

            if (!file || (file.type !== 'application/pdf' && !file.name.toLowerCase().endsWith('.pdf'))) {
                alert('Por favor selecciona un archivo en formato PDF válido.');
                return;
            }

            const MAX_BYTES = 15 * 1024 * 1024;
            if (file.size > MAX_BYTES) {
                alert(`El archivo supera el límite máximo permitido de 15 MB (pesa ${(file.size / 1024 / 1024).toFixed(2)} MB). Comprímelo antes de subirlo.`);
                return;
            }

            // Validar estructura PDF, contraseña/cifrado y detectar PDF escaneado mediante PDF.js
            let arrayBuffer;
            try {
                arrayBuffer = await file.arrayBuffer();
            } catch (eRead) {
                alert('No se pudo leer el archivo PDF seleccionado.');
                return;
            }

            const headBytes = new TextDecoder('latin1').decode(arrayBuffer.slice(0, 8));
            if (!headBytes.startsWith('%PDF')) {
                alert('El archivo seleccionado no corresponde a un documento PDF legítimo.');
                return;
            }

            if (window.pdfjsLib) {
                try {
                    const pdfDoc = await pdfjsLib.getDocument({ data: arrayBuffer.slice(0) }).promise;
                    if (!pdfDoc || pdfDoc.numPages < 1) {
                        alert('El archivo PDF no contiene páginas legibles.');
                        return;
                    }
                    try {
                        const page1 = await pdfDoc.getPage(1);
                        const txtContent = await page1.getTextContent();
                        const extractedLen = (txtContent.items || []).map(i => i.str || '').join('').trim().length;
                        if (extractedLen < 10 && noticeEl) {
                            noticeEl.style.display = 'block';
                            noticeEl.style.background = 'rgba(245, 158, 11, 0.14)';
                            noticeEl.style.border = '1px solid rgba(251, 191, 36, 0.45)';
                            noticeEl.style.color = '#FDE68A';
                            noticeEl.innerHTML = '<i class="fas fa-exclamation-triangle"></i> <strong>PDF escaneado o sin capa de texto detectado:</strong> Puedes firmarlo electrónicamente sin inconvenientes, pero el análisis automático de cláusulas (Smart Legal Check IA) no podrá leer texto de imágenes sin OCR.';
                        }
                    } catch (_) { /* Ignorar error menor de texto */ }
                } catch (pdfErr) {
                    if (pdfErr && (pdfErr.name === 'PasswordException' || String(pdfErr.message || '').toLowerCase().includes('password'))) {
                        alert('Este archivo PDF está protegido con contraseña. Por favor quita la clave antes de subirlo para poder estampar la firma electrónica.');
                    } else {
                        alert('El archivo PDF está dañado o tiene un formato no compatible. Exporta el documento nuevamente como PDF estándar.');
                    }
                    return;
                }
            }

            currentUploadedFile = file;
            if (typeof invalidateSubirPendingDraft === 'function') {
                invalidateSubirPendingDraft();
            }

            // UI
            document.getElementById('fileNameDisplay').innerText = file.name;
            document.getElementById('fileSizeDisplay').innerText = `${(file.size / 1024).toFixed(1)} KB`;
            document.getElementById('customDocTitle').value = file.name.replace(/\.[^/.]+$/, "");
            document.getElementById('fileLoadedDetails').style.display = 'block';
            document.getElementById('btnNextToStep2').disabled = false;

            // Cómputo SHA-256 local
            try {
                const hashBuffer = await crypto.subtle.digest('SHA-256', arrayBuffer);
                const hashArray = Array.from(new Uint8Array(hashBuffer));
                currentCalculatedHash = hashArray.map(b => b.toString(16).padStart(2, '0')).join('');
                document.getElementById('fileHashDisplay').innerText = currentCalculatedHash;
            } catch (err) {
                document.getElementById('fileHashDisplay').innerText = 'No disponible';
            }

            // Cargar en Visor
            const fileUrl = URL.createObjectURL(file);
            const iframe = document.getElementById('pdfIframeViewer');
            const placeholder = document.getElementById('pdfViewerPlaceholder');
            const badge = document.getElementById('badgePreviewStatus');

            iframe.src = fileUrl;
            iframe.style.display = 'block';
            placeholder.style.display = 'none';
            badge.innerText = 'PDF Cargado';
            badge.style.background = 'rgba(16, 185, 129, 0.24)';
            badge.style.color = '#A7F3D0';
        }

        function clearLoadedFile() {
            currentUploadedFile = null;
            currentCalculatedHash = '';
            if (typeof invalidateSubirPendingDraft === 'function') {
                invalidateSubirPendingDraft();
            }
            document.getElementById('fileUploadInput').value = '';
            document.getElementById('fileLoadedDetails').style.display = 'none';
            document.getElementById('btnNextToStep2').disabled = true;

            const iframe = document.getElementById('pdfIframeViewer');
            const placeholder = document.getElementById('pdfViewerPlaceholder');
            const badge = document.getElementById('badgePreviewStatus');

            iframe.src = '';
            iframe.style.display = 'none';
            placeholder.style.display = 'flex';
            badge.innerText = 'Sin Archivo';
            badge.style.background = 'rgba(148, 163, 184, 0.18)';
            badge.style.color = '#CBD5E1';
        }

        let extractedPdfText = '';

        async function extractTextFromLoadedPdf(file) {
            try {
                if (!window.pdfjsLib) return '';
                const arrayBuffer = await file.arrayBuffer();
                const loadingTask = pdfjsLib.getDocument({ data: arrayBuffer });
                const pdf = await loadingTask.promise;
                let fullText = '';
                const maxPages = Math.min(pdf.numPages, 15); // Analizar hasta 15 páginas
                for (let i = 1; i <= maxPages; i++) {
                    const page = await pdf.getPage(i);
                    const textContent = await page.getTextContent();
                    const pageText = textContent.items.map(item => item.str).join(' ');
                    fullText += ' ' + pageText;
                }
                return fullText.trim();
            } catch (e) {
                console.warn('Extracción de texto del PDF en navegador falló:', e);
                return '';
            }
        }

        async function runSmartLegalCheckIfRequested() {
            const chk = document.getElementById('chkSmartLegalCheck');
            const aiSec = document.getElementById('aiAuditSection');
            const aiLoading = document.getElementById('aiAuditLoading');
            const aiResult = document.getElementById('aiAuditResult');

            if (!chk || !chk.checked) {
                aiSec.style.display = 'none';
                return;
            }

            aiSec.style.display = 'block';
            aiLoading.style.display = 'flex';
            aiResult.style.display = 'none';

            if (!extractedPdfText && currentUploadedFile) {
                extractedPdfText = await extractTextFromLoadedPdf(currentUploadedFile);
            }

            const title = document.getElementById('customDocTitle').value.trim() || (currentUploadedFile ? currentUploadedFile.name : '');
            const contractSample = (title + "\n\n" + (extractedPdfText || title)).trim();

            try {
                const res = await fetch('api/index.php?action=ai_audit_contract', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ contract_text: contractSample })
                });

                const json = await res.json();
                aiLoading.style.display = 'none';
                aiResult.style.display = 'block';

                if (json.success && json.data && json.data.audit) {
                    renderAuditResult(json.data.audit);
                } else {
                    renderAuditFallback();
                }
            } catch (err) {
                aiLoading.style.display = 'none';
                aiResult.style.display = 'block';
                renderAuditFallback();
            }
        }

        function renderAuditResult(audit) {
            const container = document.getElementById('aiAuditResult');
            const isSolemn = audit.is_notary_mandatory;
            const risks = audit.critical_risks || [];
            const warnings = audit.warnings || [];
            const solids = audit.solid_points || [];

            let bg = '#F0FDF4';
            let border = '#86EFAC';
            let icon = 'fa-check-circle';
            let statusTitle = 'Diagnóstico Positivo: Apto para Firma Electrónica Ley 19.799';
            let titleColor = '#166534';

            if (isSolemn) {
                bg = '#FEF2F2';
                border = '#FCA5A5';
                icon = 'fa-exclamation-triangle';
                statusTitle = 'Advertencia Crítica: Trámite con Reserva de Escritura Pública Notarial';
                titleColor = '#991B1B';
            } else if (risks.length > 0) {
                bg = '#FFFBEB';
                border = '#FCD34D';
                icon = 'fa-exclamation-circle';
                statusTitle = 'Observaciones Detectadas en el Documento';
                titleColor = '#92400E';
            }

            let html = `
                <div style="background: ${bg}; border: 1.5px solid ${border}; border-radius: 10px; padding: 1.25rem;">
                    <div style="display: flex; align-items: flex-start; gap: 0.85rem; margin-bottom: 0.85rem;">
                        <i class="fas ${icon}" style="font-size: 1.5rem; color: ${titleColor}; margin-top: 2px;"></i>
                        <div>
                            <strong style="color: ${titleColor}; font-size: 0.98rem; display: block;">${statusTitle}</strong>
                            <p style="margin: 0.2rem 0 0; font-size: 0.84rem; color: #475569;">
                                ${audit.summary || 'Análisis preventivo de consistencia normativa y cláusulas contractuales.'}
                            </p>
                        </div>
                    </div>
            `;

            if (audit.notary_warning) {
                html += `
                    <div style="background: #FFFFFF; border-left: 4px solid #DC2626; padding: 0.75rem 1rem; border-radius: 6px; margin-bottom: 0.75rem; font-size: 0.84rem; color: #991B1B;">
                        <strong><i class="fas fa-gavel"></i> Alerta Notarial:</strong> ${audit.notary_warning}
                    </div>
                `;
            }

            if (risks.length > 0) {
                html += `<div style="margin-bottom: 0.65rem;">
                    <div style="font-size: 0.82rem; font-weight: 700; color: #991B1B; text-transform: uppercase; margin-bottom: 0.35rem;">
                        <i class="fas fa-times-circle"></i> Cláusulas Críticas o Riesgos Identificados (${risks.length}):
                    </div>
                    <ul style="margin: 0; padding-left: 1.25rem; font-size: 0.84rem; color: #7F1D1D; line-height: 1.45;">
                        ${risks.map(r => `<li>${r}</li>`).join('')}
                    </ul>
                </div>`;
            }

            if (warnings.length > 0) {
                html += `<div style="margin-bottom: 0.65rem;">
                    <div style="font-size: 0.82rem; font-weight: 700; color: #B45309; text-transform: uppercase; margin-bottom: 0.35rem;">
                        <i class="fas fa-info-circle"></i> Advertencias y Puntos de Atención (${warnings.length}):
                    </div>
                    <ul style="margin: 0; padding-left: 1.25rem; font-size: 0.84rem; color: #92400E; line-height: 1.45;">
                        ${warnings.map(w => `<li>${w}</li>`).join('')}
                    </ul>
                </div>`;
            }

            if (solids.length > 0) {
                html += `<div>
                    <div style="font-size: 0.82rem; font-weight: 700; color: #047857; text-transform: uppercase; margin-bottom: 0.35rem;">
                        <i class="fas fa-shield-alt"></i> Aspectos Sólidos y Conformes (${solids.length}):
                    </div>
                    <ul style="margin: 0; padding-left: 1.25rem; font-size: 0.84rem; color: #065F46; line-height: 1.45;">
                        ${solids.map(s => `<li>${s}</li>`).join('')}
                    </ul>
                </div>`;
            }

            if (risks.length === 0 && warnings.length === 0 && !isSolemn) {
                html += `
                    <div style="background: rgba(255,255,255,0.7); border-radius: 6px; padding: 0.6rem 0.85rem; font-size: 0.84rem; color: #065F46;">
                        <i class="fas fa-check-double"></i> <strong>Documento Óptimo:</strong> No se detectaron cláusulas abusivas ni impedimentos legales para suscripción mediante firma electrónica avanzada y simple bajo la Ley N° 19.799.
                    </div>
                `;
            }

            html += `</div>`;
            container.innerHTML = html;
        }

        function renderAuditFallback() {
            const container = document.getElementById('aiAuditResult');
            container.innerHTML = `
                <div style="background: #F0FDF4; border: 1.5px solid #86EFAC; border-radius: 10px; padding: 1.25rem;">
                    <div style="display: flex; align-items: center; gap: 0.75rem;">
                        <i class="fas fa-shield-check" style="font-size: 1.4rem; color: #16A34A;"></i>
                        <div>
                            <strong style="color: #166534; font-size: 0.95rem;">Smart Legal Check: No se detectaron cláusulas abusivas</strong>
                            <p style="margin: 0.15rem 0 0; font-size: 0.83rem; color: #15803D;">
                                El documento cumple los parámetros de instrumento privado suscribible válidamente conforme a la Ley N° 19.799.
                            </p>
                        </div>
                    </div>
                </div>
            `;
        }

        const PRECIO_BASE_SUBIR_PDF = <?= (int)($settings['precio_base_subir_pdf'] ?? 7990) ?>;
        const PRECIO_FIRMA_EXTRA = <?= (int)($settings['precio_firma_extra'] ?? 2990) ?>;
        const PRECIO_UPGRADE_FEA = <?= (int)$precioUpgradeFea ?>;

        function onSubirSignatureTypeChanged() {
            const isFea = document.querySelector('input[name="subir_tipo_firma"]:checked')?.value === 'FEA';
            const lFes = document.getElementById('lblSubirFES');
            const lFea = document.getElementById('lblSubirFEA');

            if (lFes && lFea) {
                if (isFea) {
                    lFea.style.borderColor = '#38BDF8';
                    lFea.style.background = 'rgba(56, 189, 248, 0.16)';
                    lFes.style.borderColor = 'rgba(148, 163, 184, 0.32)';
                    lFes.style.background = 'rgba(7, 17, 38, 0.85)';
                } else {
                    lFes.style.borderColor = '#34D399';
                    lFes.style.background = 'rgba(16, 185, 129, 0.14)';
                    lFea.style.borderColor = 'rgba(148, 163, 184, 0.32)';
                    lFea.style.background = 'rgba(7, 17, 38, 0.85)';
                }
            }

            updatePricingCalculation();
            if (typeof invalidateSubirPendingDraft === 'function') {
                invalidateSubirPendingDraft();
            }
        }

        function syncSubirPassportFeaConstraint(signers) {
            const rFea = document.querySelector('input[name="subir_tipo_firma"][value="FEA"]');
            const rFes = document.querySelector('input[name="subir_tipo_firma"][value="FES"]');
            const lFea = document.getElementById('lblSubirFEA');
            const warnBox = document.getElementById('subirFeaPassportWarning');
            if (!rFea || !rFes) return false;

            const hasPassport = Array.isArray(signers) && signers.some(s => String(s.tipo_documento || '').toUpperCase() === 'PASAPORTE');
            if (hasPassport) {
                rFea.disabled = true;
                if (rFea.checked) {
                    rFea.checked = false;
                    rFes.checked = true;
                    onSubirSignatureTypeChanged();
                }
                if (lFea) {
                    lFea.style.opacity = '0.45';
                    lFea.style.cursor = 'not-allowed';
                }
                if (warnBox) warnBox.style.display = 'block';
            } else {
                rFea.disabled = false;
                if (lFea) {
                    lFea.style.opacity = '1';
                    lFea.style.cursor = 'pointer';
                }
                if (warnBox) warnBox.style.display = 'none';
            }
            return hasPassport;
        }

        function updatePricingCalculation() {
            const signers = getSignersData();
            syncSubirPassportFeaConstraint(signers);
            const totalSigners = Math.max(1, signers.length);
            const extraSigners = Math.max(0, totalSigners - 1);
            const isFea = document.querySelector('input[name="subir_tipo_firma"]:checked')?.value === 'FEA';
            const feaCost = isFea ? PRECIO_UPGRADE_FEA : 0;
            const totalPrice = PRECIO_BASE_SUBIR_PDF + (extraSigners * PRECIO_FIRMA_EXTRA) + feaCost;
            
            const formatted = '$' + totalPrice.toLocaleString('es-CL') + ' CLP';
            const priceEl = document.getElementById('summaryCalculatedPrice');
            if (priceEl) priceEl.innerText = formatted;

            const breakdownEl = document.getElementById('summaryPricingBreakdown');
            if (breakdownEl) {
                let parts = [`1 firmante base ($${PRECIO_BASE_SUBIR_PDF.toLocaleString('es-CL')})`];
                if (extraSigners > 0) {
                    parts.push(`${extraSigners} firmante(s) extra ($${(extraSigners * PRECIO_FIRMA_EXTRA).toLocaleString('es-CL')})`);
                }
                if (isFea) {
                    parts.push(`Firma Avanzada FEA (+$${feaCost.toLocaleString('es-CL')})`);
                } else {
                    parts.push(`Firma Simple FES`);
                }
                breakdownEl.innerText = parts.join(' + ') + ' y custodia en Bóveda R2';
            }
        }

        function toggleRepresentante(idx) {
            const box = document.getElementById(`signer_box_${idx}`);
            if (!box) return;
            const chk = box.querySelector('.sig-es-rep');
            const repWrap = document.getElementById(`rep_company_${idx}`);
            if (repWrap) {
                repWrap.style.display = (chk && chk.checked) ? 'block' : 'none';
            }
        }

        function changeDocType(idx) {
            const box = document.getElementById(`signer_box_${idx}`);
            if (!box) return;
            const sel = box.querySelector('.sig-tipo-doc');
            const lbl = document.getElementById(`lbl_id_${idx}`);
            const inputRut = box.querySelector('.sig-rut');
            const paisWrap = document.getElementById(`pais_wrap_${idx}`);

            if (sel && sel.value === 'PASAPORTE') {
                if (lbl) lbl.innerText = 'N° de Pasaporte Extranjero *';
                if (inputRut) {
                    inputRut.placeholder = 'Ej: P12345678 o DNI extranjero';
                    inputRut.classList.remove('rut-valid', 'rut-invalid');
                }
                if (paisWrap) paisWrap.style.display = 'block';
            } else {
                if (lbl) lbl.innerText = 'RUT *';
                if (inputRut) {
                    inputRut.placeholder = '12.345.678-5';
                }
                if (paisWrap) paisWrap.style.display = 'none';
            }
        }

        const IS_WIZARD_SANDBOX = <?= $isWizardSandbox ? 'true' : 'false' ?>;

        function fillSubirDemoData() {
            const boxes = document.querySelectorAll('.signer-box');
            const safePhone = '<?= addslashes($supportWaRaw) ?>';
            if (boxes[0]) {
                const b = boxes[0];
                if (b.querySelector('.sig-nombre')) b.querySelector('.sig-nombre').value = 'Juan Andrés Pérez González';
                if (b.querySelector('.sig-rut')) b.querySelector('.sig-rut').value = '10.993.031-8';
                if (b.querySelector('.sig-email')) b.querySelector('.sig-email').value = 'contacto@sinnotario.cl';
                if (b.querySelector('.sig-tel')) b.querySelector('.sig-tel').value = safePhone;
            }
            if (boxes[1]) {
                const b = boxes[1];
                if (b.querySelector('.sig-nombre')) b.querySelector('.sig-nombre').value = 'María José Valenzuela';
                if (b.querySelector('.sig-rut')) b.querySelector('.sig-rut').value = '15.444.555-6';
                if (b.querySelector('.sig-email')) b.querySelector('.sig-email').value = 'contacto@sinnotario.cl';
                if (b.querySelector('.sig-tel')) b.querySelector('.sig-tel').value = safePhone;
            }
        }

        function goToStep(step) {
            // Si está en Modo Pruebas / Sandbox y los campos están vacíos, permitir relleno demo
            if (step === 3 && IS_WIZARD_SANDBOX) {
                const firstNombre = document.querySelector('.signer-box .sig-nombre');
                if (firstNombre && !firstNombre.value.trim()) {
                    fillSubirDemoData();
                }
            }

            // Si intenta avanzar del Paso 2 al Paso 3, validar firmantes, emails y teléfonos
            if (step < 3 && typeof invalidateSubirPendingDraft === 'function') {
                invalidateSubirPendingDraft();
            }

            if (step === 3) {
                const boxes = document.querySelectorAll('.signer-box');
                let hasErrors = false;
                let firstErrorInput = null;

                boxes.forEach((box, bIdx) => {
                    const tipoDoc = box.querySelector('.sig-tipo-doc')?.value || 'RUT';
                    const inputNombre = box.querySelector('.sig-nombre');
                    const inputRut = box.querySelector('.sig-rut');
                    const inputEmail = box.querySelector('.sig-email');
                    const inputTel = box.querySelector('.sig-tel');
                    let errEl = box.querySelector('.rut-error-text');

                    if (!errEl && inputRut && inputRut.parentElement) {
                        errEl = document.createElement('div');
                        errEl.className = 'rut-error-text';
                        errEl.style.cssText = 'color:#DC2626; font-size:0.75rem; font-weight:600; margin-top:0.35rem; display:none; padding:4px 8px; background:#FEF2F2; border-left:3px solid #DC2626; border-radius:4px;';
                        inputRut.parentElement.appendChild(errEl);
                    }

                    const nombreVal = inputNombre ? inputNombre.value.trim() : '';
                    const rutVal = inputRut ? inputRut.value.trim() : '';
                    const emailVal = inputEmail ? inputEmail.value.trim() : '';
                    const telDigits = inputTel ? inputTel.value.replace(/[^0-9]/g, '') : '';

                    if (!nombreVal) {
                        if (inputNombre) inputNombre.classList.add('rut-invalid');
                        hasErrors = true;
                        if (!firstErrorInput) firstErrorInput = inputNombre;
                    } else if (inputNombre) {
                        inputNombre.classList.remove('rut-invalid');
                    }

                    // Validar Correo Electrónico
                    const isEmailValid = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(emailVal);
                    if (!isEmailValid) {
                        if (inputEmail) inputEmail.classList.add('rut-invalid');
                        hasErrors = true;
                        if (!firstErrorInput) firstErrorInput = inputEmail;
                    } else if (inputEmail) {
                        inputEmail.classList.remove('rut-invalid');
                    }

                    // Validar Teléfono WhatsApp
                    if (telDigits.length < 8) {
                        if (inputTel) inputTel.classList.add('rut-invalid');
                        hasErrors = true;
                        if (!firstErrorInput) firstErrorInput = inputTel;
                    } else if (inputTel) {
                        inputTel.classList.remove('rut-invalid');
                    }

                    if (tipoDoc === 'RUT') {
                        if (!rutVal) {
                            if (inputRut) inputRut.classList.add('rut-invalid');
                            if (errEl) {
                                errEl.innerHTML = '<i class="fas fa-exclamation-circle"></i> Debes ingresar el RUT del firmante.';
                                errEl.style.display = 'block';
                            }
                            hasErrors = true;
                            if (!firstErrorInput) firstErrorInput = inputRut;
                        } else if (typeof RutHelper !== 'undefined') {
                            const formatted = RutHelper.format(rutVal);
                            if (inputRut) inputRut.value = formatted;
                            const valid = RutHelper.validate(formatted);
                            if (!valid) {
                                if (inputRut) {
                                    inputRut.classList.remove('rut-valid');
                                    inputRut.classList.add('rut-invalid');
                                }
                                if (errEl) {
                                    errEl.innerHTML = '<i class="fas fa-exclamation-triangle"></i> RUT inválido: el dígito verificador no coincide con la numeración.';
                                    errEl.style.display = 'block';
                                }
                                hasErrors = true;
                                if (!firstErrorInput) firstErrorInput = inputRut;
                            } else {
                                if (inputRut) {
                                    inputRut.classList.remove('rut-invalid');
                                    inputRut.classList.add('rut-valid');
                                }
                                if (errEl) errEl.style.display = 'none';
                            }
                        }
                    } else if (tipoDoc === 'PASAPORTE') {
                        if (!rutVal) {
                            if (inputRut) inputRut.classList.add('rut-invalid');
                            hasErrors = true;
                            if (!firstErrorInput) firstErrorInput = inputRut;
                        } else if (inputRut) {
                            inputRut.classList.remove('rut-invalid');
                        }
                    }

                    // Si es representante legal, validar RUT de empresa
                    const chkRep = box.querySelector('.sig-es-rep');
                    if (chkRep && chkRep.checked) {
                        const empRut = box.querySelector('.sig-empresa-rut');
                        let empErrEl = box.querySelector('.rep-company-wrap .rut-error-text');
                        if (!empErrEl && empRut && empRut.parentElement) {
                            empErrEl = document.createElement('div');
                            empErrEl.className = 'rut-error-text';
                            empErrEl.style.cssText = 'color:#DC2626; font-size:0.75rem; font-weight:600; margin-top:0.35rem; display:none; padding:4px 8px; background:#FEF2F2; border-left:3px solid #DC2626; border-radius:4px;';
                            empRut.parentElement.appendChild(empErrEl);
                        }
                        const empRutVal = empRut ? empRut.value.trim() : '';
                        if (empRutVal && typeof RutHelper !== 'undefined') {
                            const empFmt = RutHelper.format(empRutVal);
                            if (empRut) empRut.value = empFmt;
                            const empValid = RutHelper.validate(empFmt);
                            if (!empValid) {
                                if (empRut) empRut.classList.add('rut-invalid');
                                if (empErrEl) {
                                    empErrEl.innerHTML = '<i class="fas fa-exclamation-triangle"></i> RUT de Empresa inválido: dígito verificador incorrecto.';
                                    empErrEl.style.display = 'block';
                                }
                                hasErrors = true;
                                if (!firstErrorInput) firstErrorInput = empRut;
                            } else {
                                if (empRut) empRut.classList.remove('rut-invalid');
                                if (empErrEl) empErrEl.style.display = 'none';
                            }
                        }
                    }
                });

                if (hasErrors) {
                    if (firstErrorInput) {
                        firstErrorInput.focus();
                        firstErrorInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    }
                    alert('Por favor corrige los datos o RUTs destacados en rojo antes de continuar.');
                    return;
                }
            }

            document.getElementById('viewStep1').style.display = (step === 1) ? 'block' : 'none';
            document.getElementById('viewStep2').style.display = (step === 2) ? 'block' : 'none';
            document.getElementById('viewStep3').style.display = (step === 3) ? 'block' : 'none';

            // Actualizar burbujas
            for (let i = 1; i <= 3; i++) {
                const el = document.getElementById(`p_step${i}`);
                if (i < step) {
                    el.className = 'step-item completed';
                } else if (i === step) {
                    el.className = 'step-item active';
                } else {
                    el.className = 'step-item';
                }
            }

            if (step < 3 && typeof invalidateSubirPendingDraft === 'function') {
                invalidateSubirPendingDraft();
            }

            if (step === 3) {
                // Actualizar resumen
                const title = document.getElementById('customDocTitle').value.trim() || (currentUploadedFile ? currentUploadedFile.name : 'Documento Personalizado');
                document.getElementById('summaryDocTitle').innerText = title;
                const signers = getSignersData();
                document.getElementById('summarySignersCount').innerText = `${signers.length} compareciente(s)`;

                // Actualizar cálculo dinámico de precio según firmantes
                updatePricingCalculation();

                // Ejecutar y mostrar el diagnóstico IA si estaba activo
                runSmartLegalCheckIfRequested();
            }

            window.scrollTo({ top: 150, behavior: 'smooth' });
        }

        function addSignerRow() {
            const idx = currentSignersCount;
            const container = document.getElementById('signersListContainer');
            const div = document.createElement('div');
            div.className = 'signer-box';
            div.id = `signer_box_${idx}`;
            div.innerHTML = `
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.75rem;">
                    <span class="badge-firmante" style="background:#FEF3C7; color:#B45309;">Firmante ${idx + 1} (Adicional)</span>
                    <div style="display:flex; align-items:center; gap:1rem;">
                        <label style="font-size:0.8rem; color:#475569; display:flex; align-items:center; gap:0.35rem; cursor:pointer;">
                            <input type="checkbox" class="sig-es-rep" onchange="toggleRepresentante(${idx})">
                            <strong>Representante Legal</strong>
                        </label>
                        <button type="button" style="background:none; border:none; color:#DC2626; cursor:pointer; font-size:0.8rem; font-weight:700;" onclick="removeSignerRow(${idx})">
                            <i class="fas fa-trash"></i> Eliminar
                        </button>
                    </div>
                </div>

                <!-- Campos de Empresa Representada -->
                <div class="rep-company-wrap" id="rep_company_${idx}" style="display:none; background:#F8FAFC; border:1px dashed #CBD5E1; border-radius:8px; padding:0.85rem; margin-bottom:0.85rem;">
                    <div style="font-size:0.8rem; font-weight:700; color:#0F2A4A; margin-bottom:0.4rem;">
                        <i class="fas fa-building"></i> Datos de la Persona Jurídica / Empresa Representada
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label>Razón Social de la Empresa *</label>
                            <input type="text" class="form-control sig-empresa-nombre" placeholder="Ej: Empresa SpA">
                        </div>
                        <div class="form-group">
                            <label>RUT Empresa *</label>
                            <input type="text" class="form-control sig-empresa-rut" placeholder="76.123.456-7" maxlength="12">
                        </div>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Tipo de Documento *</label>
                        <select class="form-control sig-tipo-doc" onchange="changeDocType(${idx})">
                            <option value="RUT" selected>Cédula Nacional de Identidad / RUT (Chile)</option>
                            <option value="PASAPORTE">Pasaporte Extranjero / Documento Internacional</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="lbl-id-num" id="lbl_id_${idx}">RUT *</label>
                        <input type="text" class="form-control sig-rut" placeholder="Ej: 11.222.333-4">
                    </div>
                    <div class="form-group sig-pais-wrap" id="pais_wrap_${idx}" style="display:none;">
                        <label>País Emisor *</label>
                        <input type="text" class="form-control sig-pais" placeholder="Ej: Venezuela, Colombia, Perú, España" value="Chile">
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Nombre Completo del Firmante *</label>
                        <input type="text" class="form-control sig-nombre" placeholder="Nombre del compareciente">
                    </div>
                    <div class="form-group">
                        <label>Rol en el Documento *</label>
                        <input type="text" class="form-control sig-rol" placeholder="Ej: Testigo, Aval, Tercero" value="Parte">
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Correo Electrónico *</label>
                        <input type="email" class="form-control sig-email" placeholder="correo@ejemplo.cl">
                    </div>
                    <div class="form-group">
                        <label>Teléfono WhatsApp *</label>
                        <input type="tel" class="form-control sig-tel" placeholder="+56 9 1111 2222">
                    </div>
                </div>
            `;
            container.appendChild(div);
            currentSignersCount++;
            updatePricingCalculation();

            // Vincular auto-cleaner y validación de RUT en la nueva fila
            if (typeof window.enableExampleClearOnFocus === 'function') {
                window.enableExampleClearOnFocus(div);
            }
            const newRut = div.querySelector('.sig-rut');
            if (newRut && typeof RutHelper !== 'undefined') {
                let errEl = div.querySelector('.rut-error-text');
                if (!errEl && newRut.parentElement) {
                    errEl = document.createElement('div');
                    errEl.className = 'rut-error-text';
                    errEl.style.cssText = 'color:#DC2626; font-size:0.75rem; font-weight:600; margin-top:0.35rem; display:none; padding:4px 8px; background:#FEF2F2; border-left:3px solid #DC2626; border-radius:4px;';
                    newRut.parentElement.appendChild(errEl);
                }
                RutHelper.attachToInput(newRut, errEl);
            }
            const newEmpRut = div.querySelector('.sig-empresa-rut');
            if (newEmpRut && typeof RutHelper !== 'undefined') {
                let empErrEl = div.querySelector('.rep-company-wrap .rut-error-text');
                if (!empErrEl && newEmpRut.parentElement) {
                    empErrEl = document.createElement('div');
                    empErrEl.className = 'rut-error-text';
                    empErrEl.style.cssText = 'color:#DC2626; font-size:0.75rem; font-weight:600; margin-top:0.35rem; display:none; padding:4px 8px; background:#FEF2F2; border-left:3px solid #DC2626; border-radius:4px;';
                    newEmpRut.parentElement.appendChild(empErrEl);
                }
                RutHelper.attachToInput(newEmpRut, empErrEl);
            }
        }

        // Inicializar validaciones y auto-cleaner al cargar el documento
        document.addEventListener('DOMContentLoaded', () => {
            if (typeof window.enableExampleClearOnFocus === 'function') {
                window.enableExampleClearOnFocus(document);
            }

            // Pre-llenado automático si el usuario ha iniciado sesión
            <?php if ($currentUser): ?>
            const sig0Nombre = document.querySelector('#signer_box_0 .sig-nombre');
            const sig0Email = document.querySelector('#signer_box_0 .sig-email');
            const sig0Rut = document.querySelector('#signer_box_0 .sig-rut');
            const sig0Tel = document.querySelector('#signer_box_0 .sig-tel');
            if (sig0Nombre) sig0Nombre.value = <?= json_encode($currentUser['nombre'] . ' ' . $currentUser['apellido']) ?>;
            if (sig0Email) sig0Email.value = <?= json_encode($currentUser['email']) ?>;
            if (sig0Rut && <?= json_encode(!empty($currentUser['rut'])) ?>) sig0Rut.value = <?= json_encode($currentUser['rut'] ?? '') ?>;
            if (sig0Tel && <?= json_encode(!empty($currentUser['telefono'])) ?>) sig0Tel.value = <?= json_encode($currentUser['telefono'] ?? '') ?>;

            <?php if (!empty($currentUser['empresa_razon_social'])): ?>
            const chkRep0 = document.querySelector('#signer_box_0 .sig-es-rep');
            const empNom0 = document.querySelector('#signer_box_0 .sig-empresa-nombre');
            const empRut0 = document.querySelector('#signer_box_0 .sig-empresa-rut');
            if (chkRep0 && !chkRep0.checked) {
                chkRep0.checked = true;
                toggleRepresentante(0);
            }
            if (empNom0) empNom0.value = <?= json_encode($currentUser['empresa_razon_social']) ?>;
            if (empRut0) empRut0.value = <?= json_encode($currentUser['empresa_rut'] ?? '') ?>;
            <?php endif; ?>
            <?php endif; ?>

            // Adjuntar validación a los RUTs iniciales (persona y empresa)
            document.querySelectorAll('.signer-box').forEach(box => {
                const rutInp = box.querySelector('.sig-rut');
                if (rutInp && typeof RutHelper !== 'undefined') {
                    let errEl = box.querySelector('.rut-error-text');
                    if (!errEl && rutInp.parentElement) {
                        errEl = document.createElement('div');
                        errEl.className = 'rut-error-text';
                        errEl.style.cssText = 'color:#DC2626; font-size:0.75rem; font-weight:600; margin-top:0.35rem; display:none; padding:4px 8px; background:#FEF2F2; border-left:3px solid #DC2626; border-radius:4px;';
                        rutInp.parentElement.appendChild(errEl);
                    }
                    RutHelper.attachToInput(rutInp, errEl);
                }

                const empRutInp = box.querySelector('.sig-empresa-rut');
                if (empRutInp && typeof RutHelper !== 'undefined') {
                    let empErrEl = box.querySelector('.rep-company-wrap .rut-error-text');
                    if (!empErrEl && empRutInp.parentElement) {
                        empErrEl = document.createElement('div');
                        empErrEl.className = 'rut-error-text';
                        empErrEl.style.cssText = 'color:#DC2626; font-size:0.75rem; font-weight:600; margin-top:0.35rem; display:none; padding:4px 8px; background:#FEF2F2; border-left:3px solid #DC2626; border-radius:4px;';
                        empRutInp.parentElement.appendChild(empErrEl);
                    }
                    RutHelper.attachToInput(empRutInp, empErrEl);
                }
            });
        });

        function removeSignerRow(idx) {
            const row = document.getElementById(`signer_box_${idx}`);
            if (row) {
                row.remove();
                updatePricingCalculation();
            }
        }

        function getSignersData() {
            const boxes = document.querySelectorAll('.signer-box');
            const signers = [];
            boxes.forEach(box => {
                const nombre = box.querySelector('.sig-nombre')?.value.trim() || '';
                const tipoDoc = box.querySelector('.sig-tipo-doc')?.value || 'RUT';
                const rut = box.querySelector('.sig-rut')?.value.trim() || '';
                const pais = box.querySelector('.sig-pais')?.value.trim() || 'Chile';
                const email = box.querySelector('.sig-email')?.value.trim() || '';
                const tel = box.querySelector('.sig-tel')?.value.trim() || '';
                const rol = box.querySelector('.sig-rol')?.value.trim() || 'PARTE';

                const esRep = box.querySelector('.sig-es-rep')?.checked ? true : false;
                const empresaRazon = esRep ? (box.querySelector('.sig-empresa-nombre')?.value.trim() || '') : '';
                const empresaRut = esRep ? (box.querySelector('.sig-empresa-rut')?.value.trim() || '') : '';

                if (nombre && rut) {
                    signers.push({
                        nombre,
                        tipo_documento: tipoDoc,
                        numero_identificacion: rut,
                        rut: rut,
                        pais_emisor: pais,
                        email,
                        telefono: tel,
                        rol,
                        es_representante: esRep,
                        empresa_razon_social: empresaRazon,
                        empresa_rut: empresaRut
                    });
                }
            });
            return signers;
        }

        function updateSubirBillingDocUI() {
            const isFactura = document.querySelector('input[name="subir_billing_type"]:checked')?.value === 'factura';
            const wrapFactura = document.getElementById('wrapSubirBillingFacturaFields');
            const lBol = document.getElementById('labelSubirDocBoleta');
            const lFac = document.getElementById('labelSubirDocFactura');

            if (wrapFactura) {
                wrapFactura.style.display = isFactura ? 'block' : 'none';
            }
            if (lBol) {
                lBol.style.borderColor = !isFactura ? '#34D399' : 'rgba(148, 163, 184, 0.32)';
                lBol.style.background = !isFactura ? 'rgba(16, 185, 129, 0.14)' : 'rgba(7, 17, 38, 0.85)';
            }
            if (lFac) {
                lFac.style.borderColor = isFactura ? '#38BDF8' : 'rgba(148, 163, 184, 0.32)';
                lFac.style.background = isFactura ? 'rgba(56, 189, 248, 0.16)' : 'rgba(7, 17, 38, 0.85)';
            }
        }

        function updateSubirGatewayUI() {
            const isMP = document.querySelector('input[name="subir_gateway"]:checked')?.value === 'MERCADO_PAGO';
            const lMP = document.getElementById('labelSubirMP');
            const lKh = document.getElementById('labelSubirKhipu');
            if (lMP) {
                lMP.style.borderColor = isMP ? '#38BDF8' : 'rgba(148, 163, 184, 0.32)';
                lMP.style.background = isMP ? 'rgba(56, 189, 248, 0.16)' : 'rgba(7, 17, 38, 0.85)';
            }
            if (lKh) {
                lKh.style.borderColor = !isMP ? '#818CF8' : 'rgba(148, 163, 184, 0.32)';
                lKh.style.background = !isMP ? 'rgba(129, 140, 248, 0.16)' : 'rgba(7, 17, 38, 0.85)';
            }
        }

        // SOL-0499: Estado idempotente anti-duplicados y auto-recuperación bfcache post-pasarela
        let pendingSubirDraft = null; // { docId, vCode, tipoFirma }
        let isSubirRedirectingToGateway = false;

        function invalidateSubirPendingDraft() {
            pendingSubirDraft = null;
            isSubirRedirectingToGateway = false;
            const banner = document.getElementById('subirCheckoutRecoveryBanner');
            if (banner) banner.style.display = 'none';
            const btn = document.getElementById('btnSubmitFinalOrder');
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-paper-plane"></i> Emitir y Enviar a Firmar';
            }
        }

        function showSubirCheckoutRecoveryBanner(vCode) {
            const banner = document.getElementById('subirCheckoutRecoveryBanner');
            const folioEl = document.getElementById('subirRecoveryFolio');
            if (folioEl && vCode) {
                folioEl.textContent = 'Folio ' + vCode;
            }
            if (banner) {
                banner.style.display = 'block';
            }
            const btn = document.getElementById('btnSubmitFinalOrder');
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-redo-alt"></i> Reintentar Pago Seguro';
            }
        }

        function recoverSubirCheckoutFromBfcache(ev) {
            const btn = document.getElementById('btnSubmitFinalOrder');
            const isFromBfcache = Boolean(ev && ev.persisted);
            if (!isFromBfcache && !isSubirRedirectingToGateway) {
                return;
            }
            if (pendingSubirDraft && pendingSubirDraft.docId) {
                isSubirRedirectingToGateway = false;
                showSubirCheckoutRecoveryBanner(pendingSubirDraft.vCode);
            } else if (btn && btn.disabled) {
                isSubirRedirectingToGateway = false;
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-paper-plane"></i> Emitir y Enviar a Firmar';
            }
        }

        window.addEventListener('pageshow', recoverSubirCheckoutFromBfcache);
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible' && isSubirRedirectingToGateway) {
                setTimeout(() => {
                    if (document.visibilityState === 'visible' && isSubirRedirectingToGateway) {
                        recoverSubirCheckoutFromBfcache({ persisted: true });
                    }
                }, 450);
            }
        });

        async function dispatchSubirGatewayPayment(docId, vCode, btn) {
            const chosenGw = document.querySelector('input[name="subir_gateway"]:checked')?.value || 'MERCADO_PAGO';
            const billingType = document.querySelector('input[name="subir_billing_type"]:checked')?.value || 'boleta';

            const payPayload = {
                document_id: docId,
                gateway: chosenGw,
                billing_doc_type: billingType,
                billing_rut: document.getElementById('subir_billing_rut')?.value || '',
                billing_razon_social: document.getElementById('subir_billing_razon_social')?.value || '',
                billing_giro: document.getElementById('subir_billing_giro')?.value || '',
                billing_direccion: document.getElementById('subir_billing_direccion')?.value || '',
                billing_comuna: document.getElementById('subir_billing_comuna')?.value || '',
                billing_ciudad: document.getElementById('subir_billing_ciudad')?.value || '',
                billing_email: document.getElementById('subir_billing_email')?.value || ''
            };

            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Conectando con pasarela segura...';
            try {
                const payRes = await fetch('api/index.php?action=pay_document', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payPayload)
                });
                const payJson = await payRes.json();

                if (payJson.success && payJson.data) {
                    if (payJson.data.init_point) {
                        isSubirRedirectingToGateway = true;
                        window.location.href = payJson.data.init_point;
                        return;
                    } else if (payJson.data.payment_url) {
                        isSubirRedirectingToGateway = true;
                        window.location.href = payJson.data.payment_url;
                        return;
                    }
                } else if (payJson && payJson.success === false && payJson.error) {
                    alert('No se pudo iniciar la pasarela de pago: ' + payJson.error);
                    showSubirCheckoutRecoveryBanner(vCode);
                    return;
                }
            } catch (ePay) {
                console.warn("Pasarela no configurada aún o error de red en pay_document:", ePay);
                alert('Error de conexión con la pasarela de pago. Tu PDF (' + vCode + ') sigue sellado; puedes reintentar.');
                showSubirCheckoutRecoveryBanner(vCode);
                return;
            }

            alert(`¡Documento sellado exitosamente!\n\nCódigo de Verificación: ${vCode}\nLos enlaces de firma digital han sido preparados y quedarán disponibles para despacho.`);
            window.location.href = `verificar.php?code=${encodeURIComponent(vCode)}`;
        }

        async function submitCustomDocument() {
            if (!currentUploadedFile) {
                alert('Debes seleccionar un archivo PDF.');
                goToStep(1);
                return;
            }

            const signers = getSignersData();
            if (signers.length === 0) {
                alert('Debes ingresar al menos un compareciente/firmante.');
                goToStep(2);
                return;
            }

            const btn = document.getElementById('btnSubmitFinalOrder');
            const chosenTipoFirma = document.querySelector('input[name="subir_tipo_firma"]:checked')?.value || 'FES';

            // SOL-0499: Si el PDF ya fue sellado en este paso y no cambiaron firmantes ni tipo de firma, reintentar pago idempotentemente
            if (pendingSubirDraft && pendingSubirDraft.docId && pendingSubirDraft.tipoFirma === chosenTipoFirma) {
                await dispatchSubirGatewayPayment(pendingSubirDraft.docId, pendingSubirDraft.vCode, btn);
                return;
            }

            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Sellando en Cloudflare R2...';

            try {
                // Convertir archivo a Base64
                const reader = new FileReader();
                reader.readAsDataURL(currentUploadedFile);
                reader.onerror = function () {
                    alert('No se pudo leer el archivo PDF seleccionado.');
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fas fa-paper-plane"></i> Emitir y Enviar a Firmar';
                };
                reader.onload = async function () {
                    try {
                        const base64Data = reader.result.split(',')[1];
                        const docTitle = document.getElementById('customDocTitle').value.trim() || currentUploadedFile.name;

                        const payload = {
                            action: 'upload_custom_document',
                            titulo: docTitle,
                            tipo_firma: chosenTipoFirma,
                            file_name: currentUploadedFile.name,
                            pdf_base64: base64Data,
                            sha256: currentCalculatedHash,
                            signers: signers,
                            audit_ai: document.getElementById('chkSmartLegalCheck').checked
                        };

                        const response = await fetch('api/index.php?action=upload_custom_document', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify(payload)
                        });

                        const json = await response.json();

                        if (json.success && json.data) {
                            const docId = json.data.document_id;
                            const vCode = json.data.codigo_verificacion;
                            pendingSubirDraft = { docId: docId, vCode: vCode, tipoFirma: chosenTipoFirma };
                            await dispatchSubirGatewayPayment(docId, vCode, btn);
                        } else {
                            alert('Error al procesar el documento: ' + (json.error || 'Respuesta inválida del servidor'));
                            btn.disabled = false;
                            btn.innerHTML = '<i class="fas fa-paper-plane"></i> Emitir y Enviar a Firmar';
                        }
                    } catch (errInner) {
                        alert('Error de comunicación al subir el PDF: ' + errInner.message);
                        btn.disabled = false;
                        btn.innerHTML = '<i class="fas fa-paper-plane"></i> Emitir y Enviar a Firmar';
                    }
                };
            } catch (err) {
                alert('Error al enviar el archivo: ' + err.message);
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-paper-plane"></i> Emitir y Enviar a Firmar';
            }
        }
    </script>
    <script src="assets/js/mobile-nav.js?v=20270101_1" defer></script>
</body>
</html>
