<?php
/**
 * SinNotario.cl - Portal Privado de Clientes (/mi-cuenta.php — Spatial Vault V2 — SOL-0502)
 * Bóveda Criptográfica Personal, Tracker de Firmas, Comprobantes SII y Perfil
 */
$config = require __DIR__ . '/config/app.php';
require_once __DIR__ . '/src/Services/AuthService.php';

$currentUser = AuthService::getCurrentUser();
if (!$currentUser) {
    header("Location: login.php?redirect=mi-cuenta.php");
    exit;
}

// Segregación nativa: si el usuario es empresa y no solicita explícitamente modo personal, redirigir a su suite B2B
$isB2bUser = ($currentUser['tipo_persona'] ?? '') === 'JURIDICA' || !empty($currentUser['empresa_rut']) || !empty($currentUser['empresa_razon_social']);
if ($isB2bUser && !isset($_GET['personal_mode'])) {
    header("Location: empresas.php");
    exit;
}

$userDisplayName = htmlspecialchars(trim(($currentUser['nombre'] ?? '') . ' ' . ($currentUser['apellido'] ?? '')));
$userEmail = htmlspecialchars($currentUser['email'] ?? '');
$userAvatar = !empty($currentUser['avatar_url']) ? htmlspecialchars($currentUser['avatar_url']) : null;
$userRut = htmlspecialchars($currentUser['rut'] ?? '');
$userTel = htmlspecialchars($currentUser['telefono'] ?? '');
$userEmpresaNombre = htmlspecialchars($currentUser['empresa_razon_social'] ?? '');
$userEmpresaRut = htmlspecialchars($currentUser['empresa_rut'] ?? '');
$userNombreForm = $currentUser['nombre'] ?? '';
$userApellidoForm = $currentUser['apellido'] ?? '';

require_once __DIR__ . '/database/Database.php';
$pdoVaultComp = Database::getInstance();
$stmtVaultComp = $pdoVaultComp->prepare("SELECT razon_social, rut, rep_legal_nombre, rep_legal_rut FROM companies WHERE user_id = ? OR (? != '' AND rut = ?) OR (? != '' AND LOWER(rep_legal_email) = LOWER(?)) LIMIT 1");
$empRutRaw = trim((string)($currentUser['empresa_rut'] ?? ''));
$empEmailRaw = trim((string)($currentUser['email'] ?? ''));
$stmtVaultComp->execute([$currentUser['id'], $empRutRaw, $empRutRaw, $empEmailRaw, $empEmailRaw]);
$vaultCompRow = $stmtVaultComp->fetch(PDO::FETCH_ASSOC);
if ($vaultCompRow) {
    if (!empty($vaultCompRow['razon_social'])) $userEmpresaNombre = htmlspecialchars($vaultCompRow['razon_social']);
    if (!empty($vaultCompRow['rut'])) $userEmpresaRut = htmlspecialchars($vaultCompRow['rut']);
    if (empty($userRut) && !empty($vaultCompRow['rep_legal_rut'])) $userRut = htmlspecialchars($vaultCompRow['rep_legal_rut']);
    if (!empty($vaultCompRow['rep_legal_nombre']) && ($userNombreForm === '' || strcasecmp(trim($userNombreForm . ' ' . $userApellidoForm), 'test keystone') === 0)) {
        $partsRep = preg_split('/\s+/', trim($vaultCompRow['rep_legal_nombre']), 2);
        $userNombreForm = $partsRep[0] ?? $userNombreForm;
        $userApellidoForm = $partsRep[1] ?? '';
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mi Bóveda | Contratos & Firmas — SinNotario.cl</title>
    <meta name="description" content="Gestiona tus contratos legales, revisa el estado de firmas en vivo, comprobantes electrónicos SII y descarga copias oficiales selladas.">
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

        .sn-vault-backdrop {
            position: fixed;
            inset: 0;
            z-index: 0;
            pointer-events: none;
            background:
                radial-gradient(ellipse 75% 50% at 50% 0%, rgba(56, 189, 248, 0.16) 0%, transparent 65%),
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

        /* Executive Navbar */
        .sn-vault-header {
            position: sticky;
            top: 0;
            z-index: 100;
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
            padding: 0.72rem 1.5rem;
        }

        .sn-brand-link {
            display: inline-flex;
            align-items: center;
            gap: 1.05rem;
            text-decoration: none;
            flex-shrink: 0;
        }

        .sn-brand-emblem {
            width: 62px;
            height: 62px;
            flex-shrink: 0;
            transition: transform 0.28s cubic-bezier(0.22, 1, 0.36, 1);
            filter: drop-shadow(0 10px 22px rgba(0, 0, 0, 0.92));
        }

        .sn-brand-link:hover .sn-brand-emblem { transform: scale(1.05); }
        .sn-brand-title { font-size: 30px; }

        .sn-brand-sub {
            margin-top: 0.32rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.20em;
            color: #E2E8F0;
        }

        .sn-brand-sub-line {
            width: 16px;
            height: 1.5px;
            background: linear-gradient(90deg, rgba(255,255,255,0.85), transparent);
        }

        .sn-capsule-nav {
            display: flex;
            align-items: center;
            gap: 0.3rem;
            padding: 0.35rem;
            border-radius: 9999px;
            border: 1px solid rgba(255, 255, 255, 0.20);
            background: rgba(10, 21, 46, 0.90);
            box-shadow: 0 12px 34px rgba(0, 0, 0, 0.75), inset 0 1px 0 rgba(255, 255, 255, 0.22);
        }

        .sn-nav-item {
            white-space: nowrap;
            border-radius: 9999px;
            padding: 0.48rem 1rem;
            font-size: 14.5px;
            font-weight: 600;
            color: #FFFFFF;
            text-decoration: none;
            transition: all 0.2s ease;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        .sn-nav-item:hover { background: rgba(255, 255, 255, 0.10); }
        .sn-nav-item.active {
            background: #FFFFFF;
            color: #030816 !important;
            font-weight: 800;
            box-shadow: 0 2px 12px rgba(255, 255, 255, 0.28);
        }

        .portal-user-badge {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .portal-avatar {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background: linear-gradient(135deg, #0284C7 0%, #10B981 100%);
            color: #FFFFFF;
            font-family: var(--font-display);
            font-weight: 800;
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            font-size: 0.98rem;
            border: 1.5px solid rgba(125, 211, 252, 0.55);
            flex-shrink: 0;
        }

        .portal-avatar img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        .portal-user-info {
            text-align: right;
            line-height: 1.25;
        }

        .portal-user-name {
            font-weight: 800;
            font-size: 0.9rem;
            color: #FFFFFF;
        }

        .portal-user-email {
            font-size: 0.76rem;
            color: #94A3B8;
        }

        .btn-logout {
            background: rgba(244, 63, 94, 0.14);
            color: #FDA4AF !important;
            border: 1px solid rgba(251, 113, 133, 0.4);
            padding: 0.5rem 0.95rem;
            border-radius: 999px;
            font-size: 0.82rem;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.2s;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        .btn-logout:hover {
            background: rgba(244, 63, 94, 0.28);
            color: #FFFFFF !important;
            border-color: #FB7185;
        }

        @media (max-width: 1220px) {
            .sn-capsule-nav { display: none; }
        }
        @media (max-width: 720px) {
            .portal-user-info { display: none; }
        }

        /* Hero / Welcome Banner */
        .portal-hero {
            position: relative;
            z-index: 5;
            padding: 2.6rem 1.5rem 2.2rem;
            border-bottom: 1px solid rgba(186, 230, 253, 0.12);
            background: linear-gradient(180deg, rgba(14, 165, 233, 0.09) 0%, transparent 100%);
        }

        .portal-hero-container {
            max-width: 1180px;
            margin: 0 auto;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 1.5rem;
        }

        .portal-hero-text h1 {
            font-family: var(--font-display);
            font-size: 2rem;
            font-weight: 900;
            letter-spacing: -0.025em;
            margin: 0 0 0.45rem 0;
            color: #FFFFFF;
        }

        .portal-hero-text p {
            color: #94A3B8;
            margin: 0;
            font-size: 0.95rem;
            max-width: 600px;
            line-height: 1.5;
        }

        .portal-hero-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
        }

        .btn-b2b-gold {
            background: rgba(245, 158, 11, 0.16);
            color: #FDE68A !important;
            border: 1px solid rgba(251, 191, 36, 0.48);
            padding: 0.72rem 1.2rem;
            border-radius: 11px;
            font-family: var(--font-display);
            font-weight: 800;
            font-size: 0.88rem;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: all 0.2s ease;
        }

        .btn-b2b-gold:hover {
            background: rgba(245, 158, 11, 0.28);
            color: #FFFFFF !important;
            transform: translateY(-1px);
        }

        .btn-new-doc {
            background: linear-gradient(135deg, #0284C7 0%, #10B981 100%);
            color: #FFFFFF !important;
            padding: 0.72rem 1.25rem;
            border-radius: 11px;
            font-family: var(--font-display);
            font-weight: 800;
            font-size: 0.9rem;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            box-shadow: 0 8px 22px rgba(16, 185, 129, 0.28);
            transition: all 0.2s ease;
        }

        .btn-new-doc:hover {
            transform: translateY(-1px);
            box-shadow: 0 12px 28px rgba(56, 189, 248, 0.35);
        }

        .btn-upload-doc {
            background: rgba(15, 23, 42, 0.82);
            color: #E2E8F0 !important;
            border: 1px solid rgba(186, 230, 253, 0.32);
            padding: 0.72rem 1.2rem;
            border-radius: 11px;
            font-family: var(--font-display);
            font-weight: 800;
            font-size: 0.9rem;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: all 0.2s ease;
        }

        .btn-upload-doc:hover {
            border-color: #38BDF8;
            color: #FFFFFF !important;
            background: rgba(56, 189, 248, 0.14);
        }

        /* Métricas Rápidas */
        .portal-metrics {
            position: relative;
            z-index: 5;
            max-width: 1180px;
            margin: 1.75rem auto 2rem;
            padding: 0 1.5rem;
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 1.15rem;
        }

        .metric-card {
            background: linear-gradient(165deg, rgba(11, 24, 52, 0.90) 0%, rgba(5, 12, 28, 0.96) 100%);
            border-radius: 18px;
            padding: 1.35rem 1.5rem;
            border: 1px solid var(--vault-border);
            box-shadow: 0 18px 42px rgba(0, 0, 0, 0.55), inset 0 1px 0 rgba(255, 255, 255, 0.12);
            display: flex;
            align-items: center;
            gap: 1.1rem;
        }

        .metric-icon {
            width: 50px;
            height: 50px;
            border-radius: 14px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.35rem;
            flex-shrink: 0;
        }

        .metric-icon.blue { background: rgba(56, 189, 248, 0.16); color: #38BDF8; border: 1px solid rgba(56, 189, 248, 0.38); }
        .metric-icon.amber { background: rgba(245, 158, 11, 0.16); color: #FBBF24; border: 1px solid rgba(251, 191, 36, 0.38); }
        .metric-icon.green { background: rgba(16, 185, 129, 0.16); color: #34D399; border: 1px solid rgba(52, 211, 153, 0.38); }

        .metric-val {
            font-family: var(--font-display);
            font-size: 1.75rem;
            font-weight: 900;
            color: #FFFFFF;
            line-height: 1;
        }

        .metric-lbl {
            font-size: 0.82rem;
            color: #94A3B8;
            margin-top: 5px;
            font-weight: 600;
        }

        /* Contenido Principal & Pestañas */
        .portal-main {
            position: relative;
            z-index: 5;
            max-width: 1180px;
            margin: 0 auto 4rem;
            padding: 0 1.5rem;
        }

        .portal-tabs {
            display: flex;
            gap: 10px;
            border-bottom: 1px solid rgba(186, 230, 253, 0.16);
            margin-bottom: 1.75rem;
            flex-wrap: wrap;
        }

        .tab-btn {
            background: none;
            border: none;
            padding: 0.85rem 1.35rem;
            font-family: var(--font-display);
            font-size: 0.96rem;
            font-weight: 800;
            color: #94A3B8;
            cursor: pointer;
            border-bottom: 3px solid transparent;
            margin-bottom: -1px;
            transition: all 0.2s;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .tab-btn:hover { color: #E2E8F0; }

        .tab-btn.active {
            color: #38BDF8;
            border-bottom-color: #38BDF8;
        }

        /* Tarjetas de Documentos */
        .doc-card {
            background: linear-gradient(165deg, rgba(10, 22, 48, 0.90) 0%, rgba(5, 12, 28, 0.96) 100%);
            border-radius: 18px;
            border: 1px solid var(--vault-border);
            box-shadow: 0 20px 48px rgba(0, 0, 0, 0.55);
            margin-bottom: 1.35rem;
            overflow: hidden;
            transition: all 0.22s ease;
        }

        .doc-card:hover {
            border-color: rgba(56, 189, 248, 0.5);
            transform: translateY(-2px);
        }

        .doc-card-header {
            padding: 1rem 1.4rem;
            background: rgba(3, 8, 22, 0.72);
            border-bottom: 1px solid rgba(186, 230, 253, 0.14);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
        }

        .doc-folio {
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-weight: 800;
            font-size: 0.86rem;
            color: #7DD3FC;
            background: rgba(56, 189, 248, 0.14);
            padding: 4px 10px;
            border-radius: 7px;
            border: 1px solid rgba(56, 189, 248, 0.38);
        }

        .doc-card-body { padding: 1.4rem; }

        .doc-title {
            font-family: var(--font-display);
            font-size: 1.22rem;
            font-weight: 800;
            color: #FFFFFF;
            margin: 0 0 0.55rem 0;
        }

        .doc-meta {
            display: flex;
            flex-wrap: wrap;
            gap: 16px;
            font-size: 0.84rem;
            color: #94A3B8;
            margin-bottom: 1.1rem;
        }

        .doc-meta i { color: #38BDF8; margin-right: 4px; }

        /* Tracker de Firmantes */
        .signers-tracker {
            background: rgba(3, 8, 22, 0.72);
            border-radius: 13px;
            padding: 1rem 1.15rem;
            border: 1px solid rgba(148, 163, 184, 0.18);
            margin-top: 0.75rem;
        }

        .signers-tracker-title {
            font-size: 0.76rem;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.07em;
            color: #94A3B8;
            margin-bottom: 0.65rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .signer-pill {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 0.5rem;
            padding: 0.6rem 0;
            border-bottom: 1px dashed rgba(148, 163, 184, 0.18);
            font-size: 0.86rem;
            color: #E2E8F0;
        }

        .signer-pill:last-child { border-bottom: none; }

        .badge-status {
            padding: 4px 10px;
            border-radius: 999px;
            font-size: 0.74rem;
            font-weight: 800;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }

        .badge-firmado { background: rgba(16, 185, 129, 0.18); color: #6EE7B7; border: 1px solid rgba(52, 211, 153, 0.42); }
        .badge-pendiente { background: rgba(245, 158, 11, 0.18); color: #FCD34D; border: 1px solid rgba(251, 191, 36, 0.42); }
        .badge-completado { background: rgba(56, 189, 248, 0.18); color: #7DD3FC; border: 1px solid rgba(56, 189, 248, 0.45); }

        .doc-actions {
            display: flex;
            gap: 10px;
            margin-top: 1.15rem;
            padding-top: 1.1rem;
            border-top: 1px solid rgba(148, 163, 184, 0.14);
            flex-wrap: wrap;
        }

        .btn-action {
            padding: 0.56rem 1.05rem;
            border-radius: 10px;
            font-size: 0.84rem;
            font-weight: 700;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            cursor: pointer;
            transition: all 0.2s;
            border: 1px solid transparent;
        }

        .btn-action-primary {
            background: linear-gradient(135deg, #0284C7 0%, #10B981 100%);
            color: #FFFFFF !important;
        }

        .btn-action-primary:hover {
            transform: translateY(-1px);
            box-shadow: 0 8px 20px rgba(16, 185, 129, 0.28);
        }

        .btn-action-secondary {
            background: rgba(15, 23, 42, 0.85);
            color: #CBD5E1 !important;
            border-color: rgba(186, 230, 253, 0.25);
        }

        .btn-action-secondary:hover {
            border-color: #38BDF8;
            color: #FFFFFF !important;
            background: rgba(56, 189, 248, 0.14);
        }

        .btn-action-voucher {
            background: rgba(16, 185, 129, 0.14);
            color: #A7F3D0 !important;
            border-color: rgba(52, 211, 153, 0.42);
        }

        .btn-action-voucher:hover {
            background: rgba(16, 185, 129, 0.26);
            color: #FFFFFF !important;
        }

        .empty-boveda {
            background: linear-gradient(165deg, rgba(10, 22, 48, 0.88) 0%, rgba(5, 12, 28, 0.95) 100%);
            border-radius: 20px;
            border: 1.5px dashed rgba(125, 211, 252, 0.35);
            padding: 4rem 2rem;
            text-align: center;
        }

        .empty-boveda > i {
            font-size: 3.2rem;
            color: #38BDF8;
            margin-bottom: 1rem;
        }

        /* Formulario de Perfil */
        .profile-card {
            background: linear-gradient(165deg, rgba(10, 22, 48, 0.92) 0%, rgba(5, 12, 28, 0.98) 100%);
            border-radius: 20px;
            border: 1px solid var(--vault-border);
            box-shadow: 0 22px 52px rgba(0, 0, 0, 0.6);
            padding: 2.15rem;
            max-width: 720px;
        }

        .profile-label {
            display: block;
            font-size: 0.84rem;
            font-weight: 700;
            color: #CBD5E1;
            margin-bottom: 6px;
        }

        .profile-input {
            width: 100%;
            padding: 0.78rem 0.95rem;
            background: rgba(3, 8, 22, 0.85);
            border: 1.5px solid rgba(148, 163, 184, 0.30);
            border-radius: 10px;
            font-size: 0.94rem;
            color: #FFFFFF;
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }

        .profile-input:focus {
            outline: none;
            border-color: #38BDF8;
            box-shadow: 0 0 0 3px rgba(56, 189, 248, 0.22);
        }

        .profile-input:disabled {
            background: rgba(15, 23, 42, 0.65);
            color: #64748B;
            border-color: rgba(148, 163, 184, 0.16);
            cursor: not-allowed;
        }

        .profile-grid-2 {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 14px;
            margin-bottom: 1.15rem;
        }

        .profile-grid-company {
            display: grid;
            grid-template-columns: 1.5fr 1fr;
            gap: 14px;
            margin-bottom: 1.65rem;
        }

        @media (max-width: 640px) {
            .profile-grid-2, .profile-grid-company { grid-template-columns: 1fr; }
        }

        .sn-vault-footer {
            position: relative;
            z-index: 10;
            border-top: 1px solid rgba(255, 255, 255, 0.10);
            background: rgba(2, 6, 17, 0.92);
            padding: 1.6rem 1.5rem;
            text-align: center;
            font-size: 0.82rem;
            color: #94A3B8;
        }
    </style>
    <link rel="stylesheet" href="assets/css/mobile-vault.css?v=20270101_5">
</head>
<body>

    <div class="sn-vault-backdrop" aria-hidden="true"></div>

    <!-- Header Portal (Spatial Vault V2) -->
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

            <nav class="sn-capsule-nav" aria-label="Navegación portal clientes">
                <a href="/" class="sn-nav-item">Inicio</a>
                <a href="/#catalogo" class="sn-nav-item">Contratos</a>
                <a href="subir-documento.php" class="sn-nav-item">Subir mi PDF</a>
                <a href="mi-cuenta.php" class="sn-nav-item active">
                    <i class="fas fa-vault" style="color:#0284C7;"></i> Mi Bóveda
                </a>
            </nav>

            <div class="portal-user-badge">
                <div class="portal-avatar">
                    <?php if ($userAvatar): ?>
                        <img src="<?= $userAvatar ?>" alt="Avatar">
                    <?php else: ?>
                        <?= strtoupper(substr($currentUser['nombre'] ?? 'U', 0, 1)) ?>
                    <?php endif; ?>
                </div>
                <div class="portal-user-info">
                    <div class="portal-user-name"><?= $userDisplayName ?></div>
                    <div class="portal-user-email"><?= $userEmail ?></div>
                </div>
                <a href="javascript:void(0)" onclick="logoutPortal()" class="btn-logout">
                    <i class="fas fa-sign-out-alt"></i> Salir
                </a>
            </div>
        </div>
    </header>

    <!-- Hero / Bienvenida -->
    <div class="portal-hero">
        <div class="portal-hero-container">
            <div class="portal-hero-text">
                <h1>Bóveda Privada de Contratos</h1>
                <p>Monitorea tus instrumentos legales, el estado de tus comparecientes en tiempo real, tus comprobantes electrónicos SII y descarga copias certificadas bajo la Ley N° 19.799.</p>
            </div>
            <div class="portal-hero-actions">
                <a href="/#catalogo" class="btn-new-doc">
                    <i class="fas fa-pen-nib"></i> Redactar Trámite
                </a>
                <a href="subir-documento.php" class="btn-upload-doc">
                    <i class="fas fa-file-upload" style="color:#38BDF8;"></i> Subir PDF Propio
                </a>
            </div>
        </div>
    </div>

    <!-- Métricas -->
    <div class="portal-metrics">
        <div class="metric-card">
            <div class="metric-icon blue"><i class="fas fa-folder-open"></i></div>
            <div>
                <div class="metric-val" id="metricTotal">0</div>
                <div class="metric-lbl">Total Documentos en Bóveda</div>
            </div>
        </div>
        <div class="metric-card">
            <div class="metric-icon amber"><i class="fas fa-clock"></i></div>
            <div>
                <div class="metric-val" id="metricPendientes">0</div>
                <div class="metric-lbl">Pendientes de Firma</div>
            </div>
        </div>
        <div class="metric-card">
            <div class="metric-icon green"><i class="fas fa-check-double"></i></div>
            <div>
                <div class="metric-val" id="metricListos">0</div>
                <div class="metric-lbl">Firmados &amp; Sellados</div>
            </div>
        </div>
    </div>

    <!-- Main Content -->
    <div class="portal-main">
        <div class="portal-tabs">
            <button type="button" class="tab-btn active" id="tabBtnDocs" onclick="showPortalTab('docs')">
                <i class="fas fa-file-contract"></i> Mis Documentos (<span id="tabCountDocs">0</span>)
            </button>
            <button type="button" class="tab-btn" id="tabBtnDrafts" onclick="showPortalTab('drafts')">
                <i class="fas fa-bookmark"></i> Borradores (<span id="tabCountDrafts">0</span>)
            </button>
            <button type="button" class="tab-btn" id="tabBtnProfile" onclick="showPortalTab('profile')">
                <i class="fas fa-user-cog"></i> Mis Datos &amp; Empresa
            </button>
        </div>

        <!-- TAB 1: LISTA DE DOCUMENTOS -->
        <div id="portalSectionDocs">
            <div id="vaultFilterBar" style="display:none; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:1.25rem; padding:0.75rem 1rem; background:rgba(7,17,38,0.65); border:1px solid rgba(148,163,184,0.18); border-radius:12px;">
                <span style="font-size:0.78rem; font-weight:700; color:#94A3B8; text-transform:uppercase; letter-spacing:0.5px; margin-right:4px;"><i class="fas fa-filter"></i> Filtrar lista:</span>
                <button type="button" class="vault-filter-btn active" data-filter="all" onclick="filterVaultDocs('all', this)" style="padding:5px 12px; font-size:0.8rem; border-radius:999px; border:1px solid rgba(56,189,248,0.45); background:rgba(2,132,199,0.22); color:#E0F2FE; font-weight:700; cursor:pointer;">Todos (<span id="fCountAll">0</span>)</button>
                <button type="button" class="vault-filter-btn" data-filter="personal" onclick="filterVaultDocs('personal', this)" style="padding:5px 12px; font-size:0.8rem; border-radius:999px; border:1px solid rgba(148,163,184,0.25); background:rgba(15,23,42,0.7); color:#CBD5E1; font-weight:600; cursor:pointer;">Mis Trámites Personales (<span id="fCountPersonal">0</span>)</button>
                <button type="button" class="vault-filter-btn" data-filter="b2b" onclick="filterVaultDocs('b2b', this)" style="padding:5px 12px; font-size:0.8rem; border-radius:999px; border:1px solid rgba(148,163,184,0.25); background:rgba(15,23,42,0.7); color:#CBD5E1; font-weight:600; cursor:pointer;">Emisiones B2B (<span id="fCountB2b">0</span>)</button>
                <button type="button" class="vault-filter-btn" data-filter="pending_me" onclick="filterVaultDocs('pending_me', this)" style="padding:5px 12px; font-size:0.8rem; border-radius:999px; border:1px solid rgba(148,163,184,0.25); background:rgba(15,23,42,0.7); color:#CBD5E1; font-weight:600; cursor:pointer;">Pendientes de mi Firma (<span id="fCountPendMe">0</span>)</button>
            </div>
            <div id="docsLoading" style="text-align:center; padding:3.5rem 1.5rem; color:#94A3B8;">
                <i class="fas fa-spinner fa-spin fa-2x" style="color:#38BDF8;"></i>
                <p style="margin-top:1rem; font-size:0.92rem;">Desencriptando e indexando tu bóveda personal...</p>
            </div>

            <div id="docsContainer" style="display:none;"></div>

            <!-- Empty State -->
            <div id="docsEmpty" class="empty-boveda" style="display:none;">
                <i class="fas fa-folder-open"></i>
                <h3 style="font-family:var(--font-display); color:#FFFFFF; font-size:1.35rem; margin:0 0 0.5rem;">Aún no tienes documentos en tu bóveda</h3>
                <p style="color:#94A3B8; max-width:500px; margin:0 auto 1.65rem; font-size:0.92rem; line-height:1.55;">
                    Redacta tu primer contrato inteligente asistido o sube un instrumento PDF propio para enviarlo a firma digital con custodia en Cloudflare R2.
                </p>
                <div style="display:flex; justify-content:center; flex-wrap:wrap; gap:10px;">
                    <a href="/#catalogo" class="btn-new-doc"><i class="fas fa-plus"></i> Iniciar Trámite</a>
                    <a href="subir-documento.php" class="btn-upload-doc"><i class="fas fa-file-upload" style="color:#38BDF8;"></i> Subir Documento</a>
                </div>
            </div>
        </div>

        <!-- TAB 1B: BORRADORES EN PROGRESO (SOL-0531) -->
        <div id="portalSectionDrafts" style="display:none;">
            <div id="draftsContainer"></div>
            <div id="draftsEmpty" class="empty-boveda" style="display:none;">
                <i class="fas fa-bookmark"></i>
                <h3 style="font-family:var(--font-display); color:#FFFFFF; font-size:1.3rem; margin:0 0 0.5rem;">No tienes borradores incompletos guardados</h3>
                <p style="color:#94A3B8; max-width:500px; margin:0 auto 1.4rem; font-size:0.9rem; line-height:1.55;">
                    Mientras redactas cualquier trámite puedes presionar <strong>Guardar Borrador</strong> para retomarlo cuando consigas los datos faltantes.
                </p>
                <a href="/#catalogo" class="btn-new-doc"><i class="fas fa-plus"></i> Redactar Trámite</a>
            </div>
        </div>

        <!-- TAB 2: PERFIL & DATOS PRE-LLENADO -->
        <div id="portalSectionProfile" style="display:none;">
            <div class="profile-card">
                <h2 style="font-family:var(--font-display); font-size:1.4rem; font-weight:900; color:#FFFFFF; margin-top:0; margin-bottom:0.4rem;">Datos Personales &amp; Empresa</h2>
                <p style="color:#94A3B8; font-size:0.88rem; margin-bottom:1.6rem; line-height:1.5;">
                    Estos datos se utilizan para pre-completar automáticamente tus comparecencias en cualquier contrato que redactes o subas a firmar.
                </p>

                <div id="profileAlert" style="display:none; padding:0.85rem 1.05rem; border-radius:11px; margin-bottom:1.25rem; font-size:0.86rem;"></div>

                <form onsubmit="saveProfile(event)">
                    <div class="profile-grid-2">
                        <div>
                            <label class="profile-label" for="profNombre">Nombre *</label>
                            <input type="text" id="profNombre" class="form-control profile-input" value="<?= htmlspecialchars($userNombreForm) ?>" required>
                        </div>
                        <div>
                            <label class="profile-label" for="profApellido">Apellidos *</label>
                            <input type="text" id="profApellido" class="form-control profile-input" value="<?= htmlspecialchars($userApellidoForm) ?>" required>
                        </div>
                    </div>

                    <div class="profile-grid-2">
                        <div>
                            <label class="profile-label" for="profTipoDoc">Tipo de Identificación</label>
                            <select id="profTipoDoc" class="form-control profile-input" onchange="toggleProfileDocType()">
                                <option value="RUT" <?= strtoupper($currentUser['tipo_documento'] ?? 'RUT') !== 'PASAPORTE' ? 'selected' : '' ?>>Cédula / RUT (Chile)</option>
                                <option value="PASAPORTE" <?= strtoupper($currentUser['tipo_documento'] ?? 'RUT') === 'PASAPORTE' ? 'selected' : '' ?>>Pasaporte Extranjero</option>
                            </select>
                        </div>
                        <div>
                            <label class="profile-label" for="profRut" id="lblProfRut"><?= strtoupper($currentUser['tipo_documento'] ?? 'RUT') === 'PASAPORTE' ? 'N° de Pasaporte / Doc. Extranjero' : 'RUT Personal' ?></label>
                            <input type="text" id="profRut" class="form-control profile-input" value="<?= $userRut ?>" placeholder="<?= strtoupper($currentUser['tipo_documento'] ?? 'RUT') === 'PASAPORTE' ? 'Ej: P12345678' : '12.345.678-9' ?>" maxlength="<?= strtoupper($currentUser['tipo_documento'] ?? 'RUT') === 'PASAPORTE' ? '25' : '12' ?>">
                        </div>
                    </div>

                    <div style="margin-bottom:1.15rem;">
                        <label class="profile-label" for="profTel">Teléfono WhatsApp</label>
                        <input type="text" id="profTel" class="form-control profile-input" value="<?= $userTel ?>" placeholder="+56 9 1234 5678">
                    </div>

                    <div style="margin-bottom:1.35rem;">
                        <label class="profile-label">Correo Electrónico (Identificador de Bóveda)</label>
                        <input type="email" class="form-control profile-input" value="<?= $userEmail ?>" disabled>
                    </div>

                    <hr style="border:none; border-top:1px solid rgba(186,230,253,0.16); margin:1.65rem 0;">

                    <h3 style="font-family:var(--font-display); font-size:1.12rem; font-weight:800; color:#FFFFFF; margin:0 0 0.4rem;">
                        <i class="fas fa-building" style="color:#FBBF24;"></i> Datos de Empresa Representada (Opcional)
                    </h3>
                    <p style="color:#94A3B8; font-size:0.84rem; margin:0 0 1.15rem; line-height:1.45;">
                        Si habitualmente compareces como representante legal de una persona jurídica, regístrala aquí para acelerar tus trámites.
                    </p>

                    <div class="profile-grid-company">
                        <div>
                            <label class="profile-label" for="profEmpresaNombre">Razón Social</label>
                            <input type="text" id="profEmpresaNombre" class="form-control profile-input" value="<?= $userEmpresaNombre ?>" placeholder="Ej: Inversiones Globales SpA">
                        </div>
                        <div>
                            <label class="profile-label" for="profEmpresaRut">RUT Empresa</label>
                            <input type="text" id="profEmpresaRut" class="form-control profile-input" value="<?= $userEmpresaRut ?>" placeholder="76.123.456-7" maxlength="12">
                        </div>
                    </div>

                    <div style="display:flex; justify-content:flex-start; align-items:center; flex-wrap:wrap; gap:12px;">
                        <button type="submit" id="btnSaveProfile" class="btn-new-doc" style="border:none; cursor:pointer;">
                            <i class="fas fa-save"></i> Guardar Cambios
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <footer class="sn-vault-footer">
        &copy; <?= date('Y') ?> <strong>SinNotario.cl</strong> &bull; Bóveda Criptográfica Personal bajo Ley N° 19.799
    </footer>

    <!-- Scripts -->
    <script src="assets/js/app.js?v=20261107_3"></script>
    <script>
        function escapeVaultHtml(str) {
            return String(str == null ? '' : str)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        }

        function showPortalTab(tab) {
            const btnDocs = document.getElementById('tabBtnDocs');
            const btnProfile = document.getElementById('tabBtnProfile');
            const secDocs = document.getElementById('portalSectionDocs');
            const secProfile = document.getElementById('portalSectionProfile');

            if (tab === 'docs') {
                btnDocs.classList.add('active');
                btnProfile.classList.remove('active');
                secDocs.style.display = 'block';
                secProfile.style.display = 'none';
            } else {
                btnProfile.classList.add('active');
                btnDocs.classList.remove('active');
                secProfile.style.display = 'block';
                secDocs.style.display = 'none';
            }
        }

        async function loadDocuments() {
            const loading = document.getElementById('docsLoading');
            const container = document.getElementById('docsContainer');
            const empty = document.getElementById('docsEmpty');

            try {
                const res = await fetch('api/index.php?action=client_get_documents');
                const data = await res.json();

                loading.style.display = 'none';

                if (data.success && data.data && data.data.documents) {
                    const docs = data.data.documents;
                    document.getElementById('metricTotal').textContent = docs.length;
                    document.getElementById('tabCountDocs').textContent = docs.length;

                    let countPendientes = 0;
                    let countListos = 0;

                    if (docs.length === 0) {
                        empty.style.display = 'block';
                        container.style.display = 'none';
                        return;
                    }

                    empty.style.display = 'none';
                    container.style.display = 'block';
                    container.innerHTML = '';
                    const filterBar = document.getElementById('vaultFilterBar');
                    if (filterBar) filterBar.style.display = 'flex';
                    let cntPersonal = 0, cntB2b = 0, cntPendMe = 0;

                    docs.forEach(doc => {
                        const rawEstado = String(doc.estado || '').toUpperCase();
                        const isCompletado = rawEstado === 'COMPLETADO' || rawEstado === 'FIRMADO';
                        const isB2bDoc = !!doc.is_b2b_doc || String(doc.codigo_verificacion || '').indexOf('SN-B2B-') === 0;
                        const isPendingMe = !!(doc.my_signer_token && doc.my_signer_status && doc.my_signer_status !== 'FIRMADO');
                        if (isB2bDoc) cntB2b++; else cntPersonal++;
                        if (isPendingMe) cntPendMe++;
                        if (isCompletado) countListos++;
                        else countPendientes++;

                        const card = document.createElement('div');
                        card.className = 'doc-card';
                        card.setAttribute('data-b2b', isB2bDoc ? '1' : '0');
                        card.setAttribute('data-pending-me', isPendingMe ? '1' : '0');

                        let statusBadge = '';
                        if (isCompletado) {
                            statusBadge = '<span class="badge-status badge-completado"><i class="fas fa-check-circle"></i> Firmado &amp; Completado</span>';
                        } else if (rawEstado.indexOf('PENDIENTE') !== -1) {
                            statusBadge = '<span class="badge-status badge-pendiente"><i class="fas fa-clock"></i> Pendiente de Firmas</span>';
                        } else {
                            statusBadge = '<span class="badge-status badge-pendiente"><i class="fas fa-file-pen"></i> ' + escapeVaultHtml(doc.estado || 'Borrador') + '</span>';
                        }

                        // Firmantes HTML
                        let signersHtml = '';
                        if (doc.signers && doc.signers.length > 0) {
                            doc.signers.forEach(sig => {
                                const sigFirmado = sig.estado_firma === 'FIRMADO';
                                const sigBadge = sigFirmado 
                                    ? '<span class="badge-status badge-firmado"><i class="fas fa-check"></i> Firmado</span>'
                                    : '<span class="badge-status badge-pendiente"><i class="fas fa-hourglass-half"></i> Pendiente</span>';
                                
                                const empresaText = sig.es_representante && sig.empresa_razon_social 
                                    ? `<span style="font-size:0.78rem; color:#7DD3FC;"> &bull; Rep. ${escapeVaultHtml(sig.empresa_razon_social)}</span>` 
                                    : '';

                                signersHtml += `
                                    <div class="signer-pill">
                                        <div>
                                            <strong style="color:#FFFFFF;">${escapeVaultHtml(sig.nombre_completo)}</strong>
                                            <span style="color:#94A3B8;">(${escapeVaultHtml(sig.rol_firmante)})</span> ${empresaText}
                                            <div style="font-size:0.76rem; color:#94A3B8; margin-top:2px;">${escapeVaultHtml(sig.email || '—')} &bull; ${escapeVaultHtml(sig.rut || '—')}</div>
                                        </div>
                                        <div>${sigBadge}</div>
                                    </div>
                                `;
                            });
                        }

                        // Botones de acción
                        let actionButtons = '';
                        if (isPendingMe) {
                            const roleLbl = doc.my_signer_role ? ` (${escapeVaultHtml(doc.my_signer_role)})` : '';
                            actionButtons += `
                                <a href="firmar.php?code=${encodeURIComponent(doc.codigo_verificacion)}&token=${encodeURIComponent(doc.my_signer_token)}" class="btn-action btn-action-primary" style="background:linear-gradient(135deg,#059669,#10B981);">
                                    <i class="fas fa-pen-nib"></i> Firmar Ahora${roleLbl}
                                </a>
                            `;
                        }
                        actionButtons += `
                            <a href="firmar.php?code=${encodeURIComponent(doc.codigo_verificacion)}" class="btn-action btn-action-secondary">
                                <i class="fas fa-file-signature" style="color:#38BDF8;"></i> ${isCompletado ? 'Ver Expediente de Firma' : 'Ir a Firmar / Estado'}
                            </a>
                            <a href="verificar.php?code=${encodeURIComponent(doc.codigo_verificacion)}" target="_blank" class="btn-action btn-action-secondary">
                                <i class="fas fa-qrcode" style="color:#34D399;"></i> Verificación Pública
                            </a>
                        `;

                        if (doc.paid_order_ref) {
                            actionButtons += `
                                <a href="comprobante.php?ref=${encodeURIComponent(doc.paid_order_ref)}" target="_blank" class="btn-action btn-action-voucher">
                                    <i class="fas fa-receipt"></i> Comprobante SII
                                </a>
                            `;
                        }

                        if (doc.pdf_r2_key || isCompletado) {
                            actionButtons += `
                                <a href="api/index.php?action=download_pdf&code=${encodeURIComponent(doc.codigo_verificacion)}" class="btn-action btn-action-primary" target="_blank">
                                    <i class="fas fa-file-pdf"></i> ${isCompletado ? 'Descargar PDF Certificado' : 'Descargar Borrador (PDF)'}
                                </a>
                            `;
                        }

                        card.innerHTML = `
                            <div class="doc-card-header">
                                <div style="display:flex; align-items:center; flex-wrap:wrap; gap:10px;">
                                    <span class="doc-folio"><i class="fas fa-fingerprint"></i> ${escapeVaultHtml(doc.codigo_verificacion)}</span>
                                    <span style="font-size:0.74rem; font-weight:700; padding:2px 8px; border-radius:999px; ${isB2bDoc ? 'background:rgba(56,189,248,0.14); color:#7DD3FC; border:1px solid rgba(56,189,248,0.3);' : 'background:rgba(16,185,129,0.14); color:#6EE7B7; border:1px solid rgba(52,211,153,0.3);'}">${isB2bDoc ? '🏢 Emisión B2B' : '👤 Trámite Personal'}</span>
                                    <span style="font-size:0.8rem; color:#94A3B8;"><i class="far fa-calendar-alt"></i> ${escapeVaultHtml(doc.created_at || '')}</span>
                                </div>
                                <div>${statusBadge}</div>
                            </div>
                            <div class="doc-card-body">
                                <h3 class="doc-title">${escapeVaultHtml(doc.titulo)}</h3>
                                <div class="doc-meta">
                                    ${doc.template_nombre ? `<span><i class="fas fa-layer-group"></i> Plantilla: ${escapeVaultHtml(doc.template_nombre)}</span>` : '<span><i class="fas fa-file-upload"></i> Documento Externo Subido</span>'}
                                    ${doc.pdf_sha256 ? `<span style="font-family:monospace; font-size:0.78rem; color:#6EE7B7;"><i class="fas fa-shield-halved" style="color:#34D399;"></i> SHA-256: ${escapeVaultHtml(doc.pdf_sha256.substring(0, 16))}...</span>` : ''}
                                </div>

                                <div class="signers-tracker">
                                    <div class="signers-tracker-title">
                                        <span><i class="fas fa-users" style="color:#38BDF8;"></i> Cadena de Firmantes (${doc.signers ? doc.signers.length : 0})</span>
                                    </div>
                                    ${signersHtml || '<div style="font-size:0.82rem; color:#94A3B8;">Sin firmantes registrados</div>'}
                                </div>

                                <div class="doc-actions">
                                    ${actionButtons}
                                </div>
                            </div>
                        `;
                        container.appendChild(card);
                    });

                    document.getElementById('metricPendientes').textContent = countPendientes;
                    document.getElementById('metricListos').textContent = countListos;
                    const setTxt = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
                    setTxt('fCountAll', docs.length);
                    setTxt('fCountPersonal', cntPersonal);
                    setTxt('fCountB2b', cntB2b);
                    setTxt('fCountPendMe', cntPendMe);
                } else {
                    empty.style.display = 'block';
                }
            } catch (err) {
                loading.innerHTML = '<p style="color:#FB7185;"><i class="fas fa-exclamation-triangle"></i> Error al cargar documentos: ' + escapeVaultHtml(err.message) + '</p>';
            }
        }

        async function saveProfile(e) {
            e.preventDefault();
            const btn = document.getElementById('btnSaveProfile');
            const alertEl = document.getElementById('profileAlert');

            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Guardando...';

            const payload = {
                nombre: document.getElementById('profNombre').value.trim(),
                apellido: document.getElementById('profApellido').value.trim(),
                tipo_documento: document.getElementById('profTipoDoc')?.value || 'RUT',
                rut: document.getElementById('profRut').value.trim(),
                telefono: document.getElementById('profTel').value.trim(),
                empresa_razon_social: document.getElementById('profEmpresaNombre').value.trim(),
                empresa_rut: document.getElementById('profEmpresaRut').value.trim(),
            };

            try {
                const res = await fetch('api/index.php?action=client_update_profile', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });
                const data = await res.json();

                if (data.success) {
                    alertEl.style.cssText = 'display:block; background:rgba(16,185,129,0.16); color:#A7F3D0; border:1px solid rgba(52,211,153,0.5); padding:0.85rem 1.05rem; border-radius:11px; margin-bottom:1.25rem; font-size:0.86rem;';
                    alertEl.innerHTML = '<i class="fas fa-check-circle"></i> Perfil y datos de empresa guardados correctamente.';
                } else {
                    alertEl.style.cssText = 'display:block; background:rgba(244,63,94,0.14); color:#FECDD3; border:1px solid rgba(251,113,133,0.5); padding:0.85rem 1.05rem; border-radius:11px; margin-bottom:1.25rem; font-size:0.86rem;';
                    alertEl.innerHTML = '<i class="fas fa-exclamation-triangle"></i> ' + escapeVaultHtml(data.error || 'No fue posible guardar');
                }
            } catch (err) {
                alertEl.style.cssText = 'display:block; background:rgba(244,63,94,0.14); color:#FECDD3; border:1px solid rgba(251,113,133,0.5); padding:0.85rem 1.05rem; border-radius:11px; margin-bottom:1.25rem; font-size:0.86rem;';
                alertEl.innerHTML = '<i class="fas fa-exclamation-triangle"></i> Fallo de conexión: ' + escapeVaultHtml(err.message);
            } finally {
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-save"></i> Guardar Cambios';
            }
        }

        function filterVaultDocs(mode, btn) {
            document.querySelectorAll('.vault-filter-btn').forEach(b => {
                b.classList.remove('active');
                b.style.borderColor = 'rgba(148,163,184,0.25)';
                b.style.background = 'rgba(15,23,42,0.7)';
                b.style.color = '#CBD5E1';
            });
            if (btn) {
                btn.classList.add('active');
                btn.style.borderColor = 'rgba(56,189,248,0.45)';
                btn.style.background = 'rgba(2,132,199,0.22)';
                btn.style.color = '#E0F2FE';
            }
            document.querySelectorAll('#docsContainer .doc-card').forEach(c => {
                const isB2b = c.getAttribute('data-b2b') === '1';
                const isPend = c.getAttribute('data-pending-me') === '1';
                let show = true;
                if (mode === 'personal') show = !isB2b;
                else if (mode === 'b2b') show = isB2b;
                else if (mode === 'pending_me') show = isPend;
                c.style.display = show ? '' : 'none';
            });
        }

        async function logoutPortal() {
            try {
                await fetch('api/index.php?action=auth_logout');
            } catch (e) {}
            window.location.href = '/';
        }

        function toggleProfileDocType() {
            const sel = document.getElementById('profTipoDoc');
            const lbl = document.getElementById('lblProfRut');
            const inp = document.getElementById('profRut');
            if (!sel || !inp) return;
            if (sel.value === 'PASAPORTE') {
                if (lbl) lbl.textContent = 'N° de Pasaporte / Doc. Extranjero';
                inp.placeholder = 'Ej: P12345678';
                inp.maxLength = 25;
            } else {
                if (lbl) lbl.textContent = 'RUT Personal';
                inp.placeholder = '12.345.678-9';
                inp.maxLength = 12;
                if (typeof RutHelper !== 'undefined' && inp.value.trim()) {
                    inp.value = RutHelper.format(inp.value);
                }
            }
        }

        document.addEventListener('DOMContentLoaded', () => {
            loadDocuments();

            const profRut = document.getElementById('profRut');
            if (profRut && typeof RutHelper !== 'undefined') {
                const formatIfRut = () => {
                    const sel = document.getElementById('profTipoDoc');
                    if (!sel || sel.value !== 'PASAPORTE') {
                        const clean = RutHelper.clean(profRut.value);
                        if (clean.length >= 2) profRut.value = RutHelper.format(profRut.value);
                    }
                };
                profRut.addEventListener('blur', formatIfRut);
                profRut.addEventListener('change', formatIfRut);
            }
            const empRut = document.getElementById('profEmpresaRut');
            if (empRut && typeof RutHelper !== 'undefined') {
                RutHelper.attachToInput(empRut);
            }
        });
    </script>
    <script src="assets/js/mobile-nav.js?v=20270101_5" defer></script>
    <script>
        // SOL-0531: Carga y gestión de Borradores en Progreso
        const origShowPortalTab = typeof showPortalTab === 'function' ? showPortalTab : null;
        window.showPortalTab = function(tab) {
            const sDocs = document.getElementById('portalSectionDocs');
            const sDrafts = document.getElementById('portalSectionDrafts');
            const sProf = document.getElementById('portalSectionProfile');
            const bDocs = document.getElementById('tabBtnDocs');
            const bDrafts = document.getElementById('tabBtnDrafts');
            const bProf = document.getElementById('tabBtnProfile');
            [sDocs, sDrafts, sProf].forEach(el => { if (el) el.style.display = 'none'; });
            [bDocs, bDrafts, bProf].forEach(el => { if (el) el.classList.remove('active'); });
            if (tab === 'drafts') {
                if (sDrafts) sDrafts.style.display = 'block';
                if (bDrafts) bDrafts.classList.add('active');
            } else if (tab === 'profile') {
                if (sProf) sProf.style.display = 'block';
                if (bProf) bProf.classList.add('active');
            } else {
                if (sDocs) sDocs.style.display = 'block';
                if (bDocs) bDocs.classList.add('active');
            }
        };

        async function loadUserDrafts() {
            const cont = document.getElementById('draftsContainer');
            const empty = document.getElementById('draftsEmpty');
            const cntEl = document.getElementById('tabCountDrafts');
            if (!cont || !empty) return;
            try {
                const res = await fetch('api/index.php?action=list_user_drafts');
                const json = await res.json();
                const drafts = (json.success && json.data?.drafts) ? json.data.drafts : [];
                if (cntEl) cntEl.textContent = drafts.length;
                if (!drafts.length) {
                    cont.innerHTML = '';
                    empty.style.display = 'block';
                    return;
                }
                empty.style.display = 'none';
                cont.innerHTML = drafts.map(d => `
                    <div class="doc-card">
                        <div class="doc-card-head">
                            <div>
                                <div class="doc-meta-top">
                                    <span class="badge-status badge-pendiente"><i class="fas fa-pen-to-square"></i> Paso ${parseInt(d.step_actual || 1, 10)} de 4</span>
                                    <span style="color:#94A3B8; font-size:0.78rem;"><i class="far fa-clock"></i> ${escapeVaultHtml(d.updated_at || '')}</span>
                                </div>
                                <h3 class="doc-title">${escapeVaultHtml(d.titulo_personalizado || d.template_nombre || 'Borrador')}</h3>
                                <div style="font-size:0.82rem; color:#94A3B8;">Plantilla: ${escapeVaultHtml(d.template_nombre || d.template_slug)}</div>
                            </div>
                        </div>
                        <div class="doc-card-actions" style="margin-top:0.9rem;">
                            <a href="redactar.php?slug=${encodeURIComponent(d.template_slug)}&draft_id=${d.id}" class="btn-new-doc" style="text-decoration:none;">
                                <i class="fas fa-play"></i> Continuar Editando
                            </a>
                            <button type="button" onclick="deleteUserDraft(${d.id})" class="btn-upload-doc" style="border-color:rgba(239,68,68,0.45); color:#FCA5A5; cursor:pointer;">
                                <i class="fas fa-trash-alt"></i> Eliminar
                            </button>
                        </div>
                    </div>
                `).join('');
            } catch (e) {}
        }

        async function deleteUserDraft(draftId) {
            if (!confirm('¿Eliminar este borrador guardado?')) return;
            try {
                const res = await fetch('api/index.php?action=delete_user_draft', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ draft_id: draftId })
                });
                const json = await res.json();
                if (json.success) loadUserDrafts();
            } catch (e) {}
        }

        document.addEventListener('DOMContentLoaded', loadUserDrafts);
    </script>
</body>
</html>
