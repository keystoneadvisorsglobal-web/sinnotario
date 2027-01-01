<?php
/**
 * Recuperar y Restablecer Contraseña — SinNotario.cl (Spatial Vault V2 — SOL-0502)
 * Keystone Advisors SpA
 */
$config = require __DIR__ . '/config/app.php';
require_once __DIR__ . '/src/Services/AuthService.php';

$supportWaUrl = 'https://wa.me/' . (is_array($config) ? ($config['support_whatsapp_digits'] ?? '56984180479') : '56984180479');

$token = trim($_GET['token'] ?? '');
$tokenValid = false;
$tokenUser = null;

if (!empty($token)) {
    $tokenUser = AuthService::validatePasswordResetToken($token);
    if ($tokenUser) {
        $tokenValid = true;
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Recuperar Contraseña | SinNotario.cl</title>
    <meta name="robots" content="noindex, nofollow">
    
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

        * { box-sizing: border-box; }

        html, body {
            background-color: #030816 !important;
            color: #FFFFFF !important;
            font-family: var(--font-sans) !important;
            overflow-x: hidden;
            margin: 0;
            padding: 0;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }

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

        /* Executive Navbar */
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
        }

        .sn-brand-link {
            display: inline-flex;
            align-items: center;
            gap: 1.15rem;
            text-decoration: none;
            flex-shrink: 0;
        }

        .sn-brand-emblem {
            width: 64px;
            height: 64px;
            flex-shrink: 0;
            transition: transform 0.28s cubic-bezier(0.22, 1, 0.36, 1);
            filter: drop-shadow(0 10px 22px rgba(0, 0, 0, 0.92));
        }

        .sn-brand-link:hover .sn-brand-emblem { transform: scale(1.05); }
        .sn-brand-title { font-size: 31px; }

        .sn-brand-sub {
            margin-top: 0.35rem;
            display: flex;
            align-items: center;
            gap: 0.55rem;
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-size: 11.5px;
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
            padding: 0.48rem 1.05rem;
            font-size: 14.8px;
            font-weight: 600;
            color: #FFFFFF;
            text-decoration: none;
            transition: all 0.2s ease;
        }

        .sn-nav-item:hover { background: rgba(255, 255, 255, 0.10); }

        .sn-header-actions {
            display: flex;
            align-items: center;
            gap: 0.6rem;
        }

        .sn-btn-glass {
            display: inline-flex;
            align-items: center;
            gap: 0.48rem;
            white-space: nowrap;
            border-radius: 9999px;
            border: 1px solid rgba(255, 255, 255, 0.28);
            background: rgba(255, 255, 255, 0.08);
            padding: 0.56rem 1.15rem;
            font-size: 13.8px;
            font-weight: 600;
            color: #FFFFFF !important;
            text-decoration: none;
            transition: all 0.2s ease;
        }

        .sn-btn-glass:hover {
            border-color: #38BDF8;
            background: rgba(56, 189, 248, 0.14);
        }

        @media (max-width: 1120px) {
            .sn-capsule-nav { display: none; }
            .sn-hide-laptop { display: none !important; }
        }

        /* Auth Vault Card */
        .auth-wrapper {
            position: relative;
            z-index: 5;
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 3rem 1.35rem;
        }

        .auth-card {
            background: linear-gradient(165deg, rgba(10, 22, 48, 0.92) 0%, rgba(5, 11, 26, 0.98) 100%);
            border-radius: 22px;
            box-shadow: 0 28px 65px rgba(0, 0, 0, 0.72), inset 0 1px 0 rgba(255, 255, 255, 0.14);
            border: 1px solid var(--vault-border);
            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);
            width: 100%;
            max-width: 490px;
            overflow: hidden;
        }

        .auth-header {
            background: linear-gradient(135deg, rgba(14, 165, 233, 0.14) 0%, rgba(16, 185, 129, 0.08) 100%);
            border-bottom: 1px solid rgba(186, 230, 253, 0.16);
            padding: 2rem 2rem 1.65rem;
            text-align: center;
        }

        .auth-header-icon {
            width: 54px;
            height: 54px;
            margin: 0 auto 1rem;
            border-radius: 15px;
            background: rgba(56, 189, 248, 0.15);
            border: 1px solid rgba(56, 189, 248, 0.42);
            color: #38BDF8;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.4rem;
            box-shadow: 0 0 24px rgba(56, 189, 248, 0.18);
        }

        .auth-header h1 {
            font-family: var(--font-display);
            font-size: 1.48rem;
            font-weight: 900;
            letter-spacing: -0.02em;
            margin: 0 0 0.4rem;
            color: #FFFFFF;
        }

        .auth-header p {
            font-size: 0.88rem;
            color: #94A3B8;
            margin: 0;
            line-height: 1.45;
        }

        .auth-body {
            padding: 2rem;
        }

        .form-floating-custom {
            margin-bottom: 1.3rem;
        }

        .form-floating-custom label {
            display: block;
            font-size: 0.84rem;
            font-weight: 700;
            color: #CBD5E1;
            margin-bottom: 0.45rem;
        }

        .form-floating-custom label i {
            color: #38BDF8;
            margin-right: 4px;
        }

        .form-floating-custom input {
            width: 100%;
            padding: 0.82rem 1rem;
            background: rgba(3, 8, 22, 0.82);
            border: 1.5px solid rgba(148, 163, 184, 0.30);
            border-radius: 11px;
            font-size: 0.95rem;
            color: #FFFFFF;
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

        .btn-submit-auth {
            width: 100%;
            padding: 0.9rem 1.5rem;
            background: linear-gradient(135deg, #0284C7 0%, #10B981 100%);
            color: #FFFFFF !important;
            border: none;
            border-radius: 12px;
            font-family: var(--font-display);
            font-size: 0.98rem;
            font-weight: 800;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            box-shadow: 0 10px 26px rgba(16, 185, 129, 0.25);
            transition: all 0.2s ease;
            text-decoration: none;
        }

        .btn-submit-auth:hover:not(:disabled) {
            transform: translateY(-1px);
            box-shadow: 0 14px 32px rgba(56, 189, 248, 0.36);
        }

        .btn-submit-auth:disabled {
            opacity: 0.65;
            cursor: not-allowed;
        }

        .auth-alert {
            padding: 0.85rem 1.05rem;
            border-radius: 12px;
            font-size: 0.86rem;
            line-height: 1.45;
            margin-bottom: 1.25rem;
            display: none;
        }

        .auth-alert.error {
            background: rgba(244, 63, 94, 0.14);
            color: #FECDD3;
            border: 1px solid rgba(251, 113, 133, 0.5);
        }

        .auth-alert.success {
            background: rgba(16, 185, 129, 0.16);
            color: #A7F3D0;
            border: 1px solid rgba(52, 211, 153, 0.5);
        }

        .sn-vault-footer {
            position: relative;
            z-index: 10;
            border-top: 1px solid rgba(255, 255, 255, 0.10);
            background: rgba(2, 6, 17, 0.92);
            padding: 1.4rem 1.5rem;
            text-align: center;
            font-size: 0.8rem;
            color: #94A3B8;
        }
    </style>
    <link rel="stylesheet" href="assets/css/mobile-vault.css?v=20270101_1">
</head>
<body>

    <div class="sn-vault-backdrop" aria-hidden="true"></div>

    <!-- Executive Vault Navbar -->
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
                <a href="/verificar.php" class="sn-nav-item">Verificar Firma</a>
                <a href="/empresas.php" class="sn-nav-item">Empresas</a>
            </nav>

            <div class="sn-header-actions">
                <a href="<?= htmlspecialchars($supportWaUrl) ?>?text=Hola,%20necesito%20ayuda%20con%20mi%20acceso%20en%20SinNotario.cl" target="_blank" class="sn-btn-glass" title="Soporte WhatsApp">
                    <i class="fab fa-whatsapp" style="color:#34D399;"></i> <span class="sn-hide-laptop">Asistencia</span>
                </a>
                <a href="login.php" class="sn-btn-glass">
                    <i class="fas fa-sign-in-alt" style="color:#7DD3FC;"></i> Iniciar Sesión
                </a>
            </div>
        </div>
    </header>

    <div class="auth-wrapper">
        <div class="auth-card">
            <div class="auth-header">
                <div class="auth-header-icon">
                    <i class="fas <?= $tokenValid ? 'fa-key' : 'fa-user-shield' ?>"></i>
                </div>
                <h1><?= $tokenValid ? 'Crear Nueva Contraseña' : 'Recuperar Contraseña' ?></h1>
                <p><?= $tokenValid ? 'Ingresa y confirma tu nueva clave de acceso para tu Bóveda Digital' : 'Recibe un enlace criptográfico seguro en tu correo electrónico' ?></p>
            </div>

            <div class="auth-body">
                <div id="authAlert" class="auth-alert"></div>

                <?php if ($token && !$tokenValid): ?>
                    <!-- Token Inválido o Expirado -->
                    <div style="text-align:center; padding:1rem 0 0.5rem;">
                        <div style="width:64px; height:64px; background:rgba(244,63,94,0.16); border:1px solid rgba(251,113,133,0.45); color:#FB7185; border-radius:18px; display:flex; align-items:center; justify-content:center; margin:0 auto 1.25rem; font-size:1.65rem;">
                            <i class="fas fa-triangle-exclamation"></i>
                        </div>
                        <h3 style="font-family:var(--font-display); font-size:1.18rem; font-weight:800; color:#FFFFFF; margin:0 0 0.55rem;">Enlace Inválido o Expirado</h3>
                        <p style="font-size:0.89rem; color:#94A3B8; line-height:1.55; margin:0 0 1.5rem;">
                            El enlace que utilizaste ya fue usado o superó el tiempo límite de seguridad (1 hora). Solicita uno nuevo en segundos.
                        </p>
                        <a href="recuperar.php" class="btn-submit-auth">
                            <i class="fas fa-redo"></i> Solicitar Nuevo Enlace
                        </a>
                    </div>

                <?php elseif ($tokenValid): ?>
                    <!-- Formulario de Restablecimiento de Contraseña (Con Token Válido) -->
                    <form id="formResetPass" onsubmit="submitResetPassword(event)">
                        <input type="hidden" id="resetToken" value="<?= htmlspecialchars($token) ?>">
                        
                        <div style="background:rgba(56,189,248,0.12); border:1px solid rgba(56,189,248,0.38); border-radius:12px; padding:0.9rem 1.05rem; margin-bottom:1.35rem; font-size:0.85rem; color:#BAE6FD; line-height:1.45;">
                            <i class="fas fa-user-check" style="color:#38BDF8;"></i> Restableciendo acceso para:<br>
                            <strong style="color:#FFFFFF;"><?= htmlspecialchars($tokenUser['nombre'] . ' ' . $tokenUser['apellido']) ?></strong> (<?= htmlspecialchars($tokenUser['email']) ?>)
                        </div>

                        <div class="form-floating-custom">
                            <label for="newPass"><i class="fas fa-lock"></i> Nueva Contraseña *</label>
                            <input type="password" id="newPass" required placeholder="Mínimo 6 caracteres" minlength="6" autocomplete="new-password">
                        </div>

                        <div class="form-floating-custom">
                            <label for="confirmPass"><i class="fas fa-lock"></i> Confirmar Nueva Contraseña *</label>
                            <input type="password" id="confirmPass" required placeholder="Repite tu nueva contraseña" minlength="6" autocomplete="new-password">
                        </div>

                        <button type="submit" class="btn-submit-auth" id="btnResetSubmit">
                            <i class="fas fa-check-circle"></i> Guardar Nueva Contraseña
                        </button>
                    </form>

                <?php else: ?>
                    <!-- Formulario de Solicitud de Recuperación (Sin Token) -->
                    <form id="formForgotPass" onsubmit="submitForgotPassword(event)">
                        <p style="font-size:0.89rem; color:#CBD5E1; line-height:1.55; margin:0 0 1.35rem;">
                            Ingresa el correo electrónico asociado a tu cuenta de SinNotario.cl. Te enviaremos de inmediato las instrucciones y un enlace temporal cifrado.
                        </p>

                        <div class="form-floating-custom">
                            <label for="forgotEmail"><i class="fas fa-envelope"></i> Correo Electrónico</label>
                            <input type="email" id="forgotEmail" required placeholder="tu@email.com" autocomplete="email">
                        </div>

                        <button type="submit" class="btn-submit-auth" id="btnForgotSubmit">
                            <i class="fas fa-paper-plane"></i> Enviar Enlace de Recuperación
                        </button>
                    </form>

                    <div style="text-align:center; margin-top:1.5rem; padding-top:1.25rem; border-top:1px solid rgba(148,163,184,0.16);">
                        <a href="login.php" style="font-size:0.86rem; color:#7DD3FC; text-decoration:none; font-weight:700; display:inline-flex; align-items:center; gap:6px;">
                            <i class="fas fa-arrow-left"></i> Volver a Iniciar Sesión
                        </a>
                    </div>
                <?php endif; ?>

            </div>
        </div>
    </div>

    <footer class="sn-vault-footer">
        &copy; <?= date('Y') ?> <strong>SinNotario.cl</strong> &bull; Seguridad Criptográfica bajo Ley N° 19.799
    </footer>

    <script>
        function showAlert(msg, isSuccess = false) {
            const el = document.getElementById('authAlert');
            el.className = 'auth-alert ' + (isSuccess ? 'success' : 'error');
            el.innerHTML = (isSuccess ? '<i class="fas fa-check-circle"></i> ' : '<i class="fas fa-exclamation-circle"></i> ') + msg;
            el.style.display = 'block';
            el.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }

        async function submitForgotPassword(e) {
            e.preventDefault();
            const btn = document.getElementById('btnForgotSubmit');
            const email = document.getElementById('forgotEmail').value.trim();

            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Enviando...';

            try {
                const res = await fetch('api/index.php?action=auth_forgot_password', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ email })
                });
                const data = await res.json();

                if (data.success) {
                    showAlert(data.data.message || 'Si tu correo está registrado, recibirás un enlace en breve.', true);
                    document.getElementById('formForgotPass').reset();
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fas fa-check"></i> Enlace Enviado';
                } else {
                    showAlert(data.error || 'Ocurrió un error al procesar la solicitud.');
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fas fa-paper-plane"></i> Enviar Enlace de Recuperación';
                }
            } catch (err) {
                showAlert('Error de conexión: ' + err.message);
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-paper-plane"></i> Enviar Enlace de Recuperación';
            }
        }

        async function submitResetPassword(e) {
            e.preventDefault();
            const btn = document.getElementById('btnResetSubmit');
            const token = document.getElementById('resetToken').value;
            const newPass = document.getElementById('newPass').value;
            const confirmPass = document.getElementById('confirmPass').value;

            if (newPass !== confirmPass) {
                showAlert('Las contraseñas no coinciden. Por favor verifícalas.');
                return;
            }

            if (newPass.length < 6) {
                showAlert('La contraseña debe tener un mínimo de 6 caracteres.');
                return;
            }

            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Guardando...';

            try {
                const res = await fetch('api/index.php?action=auth_reset_password', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ token, password: newPass })
                });
                const data = await res.json();

                if (data.success) {
                    showAlert(data.data.message || 'Contraseña actualizada con éxito. Redirigiendo...', true);
                    setTimeout(() => {
                        window.location.href = 'login.php';
                    }, 1500);
                } else {
                    showAlert(data.error || 'No fue posible restablecer la contraseña.');
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fas fa-check-circle"></i> Guardar Nueva Contraseña';
                }
            } catch (err) {
                showAlert('Error de conexión: ' + err.message);
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-check-circle"></i> Guardar Nueva Contraseña';
            }
        }
    </script>
    <script src="assets/js/mobile-nav.js?v=20270101_1" defer></script>
</body>
</html>
