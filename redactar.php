<?php
/**
 * SinNotario.cl - Wizard Universal de Redacción y Live Preview (Split View 60/40)
 * Cubre el 100% de las 13 plantillas legales de la plataforma:
 * Inmobiliario, Laboral, Comercial y Declaraciones Juradas
 */
$config = require __DIR__ . '/config/app.php';
require_once __DIR__ . '/database/Database.php';
require_once __DIR__ . '/src/Services/AuthService.php';

$currentUser = AuthService::getCurrentUser();
$isB2bUser = $currentUser && (($currentUser['tipo_persona'] ?? '') === 'JURIDICA' || !empty($currentUser['empresa_rut']) || !empty($currentUser['empresa_razon_social']));
$userCompanyInfo = null;
$slug = isset($_GET['slug']) ? trim($_GET['slug']) : (isset($_GET['doc']) ? trim($_GET['doc']) : 'contrato-arriendo-ley-21461');
$pdo = Database::getInstance();

if ($currentUser) {
    $stmtUc = $pdo->prepare("SELECT razon_social, rut, rep_legal_nombre, rep_legal_rut, rep_legal_email FROM companies WHERE user_id = ? OR (? != '' AND rut = ?) OR (? != '' AND LOWER(rep_legal_email) = LOWER(?)) LIMIT 1");
    $uEmpRut = trim((string)($currentUser['empresa_rut'] ?? ''));
    $uEmpEmail = trim((string)($currentUser['email'] ?? ''));
    $stmtUc->execute([$currentUser['id'], $uEmpRut, $uEmpRut, $uEmpEmail, $uEmpEmail]);
    $userCompanyInfo = $stmtUc->fetch(PDO::FETCH_ASSOC) ?: null;
}

$prefillPersonNombre = '';
$prefillPersonRut = '';
$prefillPersonEmail = '';
$prefillPersonTel = '';
$prefillCompNombre = '';
$prefillCompRut = '';
if ($currentUser) {
    $rawUserFullName = trim(($currentUser['nombre'] ?? '') . ' ' . ($currentUser['apellido'] ?? ''));
    $prefillCompNombre = trim((string)(($userCompanyInfo['razon_social'] ?? '') ?: ($currentUser['empresa_razon_social'] ?? '')));
    $prefillCompRut = trim((string)(($userCompanyInfo['rut'] ?? '') ?: ($currentUser['empresa_rut'] ?? '')));
    // Si el nombre de usuario es igual a la razón social o existe rep_legal_nombre, usar los datos personales del representante
    if (!empty($userCompanyInfo['rep_legal_nombre']) && ($rawUserFullName === '' || strcasecmp($rawUserFullName, $prefillCompNombre) === 0 || $isB2bUser)) {
        $prefillPersonNombre = trim((string)$userCompanyInfo['rep_legal_nombre']);
    } else {
        $prefillPersonNombre = $rawUserFullName;
    }
    $prefillPersonRut = !empty($userCompanyInfo['rep_legal_rut']) ? trim((string)$userCompanyInfo['rep_legal_rut']) : trim((string)($currentUser['rut'] ?? ''));
    $prefillPersonEmail = !empty($userCompanyInfo['rep_legal_email']) ? trim((string)$userCompanyInfo['rep_legal_email']) : trim((string)($currentUser['email'] ?? ''));
    $prefillPersonTel = trim((string)($currentUser['telefono'] ?? ''));
}

$supportWaUrl = 'https://wa.me/' . ($config['support_whatsapp_digits'] ?? '56984180479');
$supportWaDisplay = $config['support_whatsapp_display'] ?? '+56 9 8418 0479';
$supportWaRaw = $config['support_whatsapp'] ?? '+56984180479';

$stmt = $pdo->prepare("SELECT * FROM templates WHERE slug = ?");
$stmt->execute([$slug]);
$tpl = $stmt->fetch();

if (!$tpl) {
    // Si no existe, fallback a contrato de arriendo
    $stmt = $pdo->prepare("SELECT * FROM templates WHERE slug = 'contrato-arriendo-ley-21461'");
    $stmt->execute();
    $tpl = $stmt->fetch();
    $slug = 'contrato-arriendo-ley-21461';
}

$precioFormatted = '$' . number_format($tpl['precio_base'], 0, ',', '.');

// Obtener todas las plantillas para el selector de cambio de plantilla en la cabecera
$allTemplatesStmt = $pdo->query("SELECT id, slug, nombre, categoria FROM templates ORDER BY categoria ASC, nombre ASC");
$allTemplatesList = $allTemplatesStmt ? $allTemplatesStmt->fetchAll(PDO::FETCH_ASSOC) : [];

$stmtSets = $pdo->query("SELECT * FROM system_settings");
$settingsRows = $stmtSets ? $stmtSets->fetchAll(PDO::FETCH_ASSOC) : [];
$sysSettings = [];
foreach ($settingsRows as $sr) {
    $sysSettings[$sr['key']] = $sr['value'];
}
$precioFirmaExtraRedactar = (int)($sysSettings['precio_firma_extra'] ?? 2990);
$precioUpgradeFea = (int)($sysSettings['precio_upgrade_fea'] ?? 2990);
$mpRetailActive = ($sysSettings['mp_enabled'] ?? '1') === '1';
$khipuRetailActive = ($sysSettings['khipu_enabled'] ?? '1') === '1';
$defaultRetailGateway = $mpRetailActive ? 'MERCADO_PAGO' : ($khipuRetailActive ? 'KHIPU' : 'NONE');
$isWizardSandbox = ($sysSettings['wizard_sandbox_mode'] ?? '0') === '1';

// Metadatos SEO enriquecidos por plantilla para Google Search y Redes Sociales
$seoMeta = [
    'contrato-arriendo-ley-21461' => [
        'title' => 'Contrato de Arriendo Residencial Online | SinNotario.cl',
        'desc' => 'Genera y firma tu contrato de arriendo completo bajo Ley N° 18.101 y Ley N° 21.461. Incluye títulos CBR, garantía, reparaciones, reajuste IPC, inventario y restitución. Firma 100% online.',
        'keywords' => 'contrato de arriendo chile, ley 18101, ley 21461, contrato arriendo online, firma digital arriendo'
    ],
    'declaracion-jurada-residencia' => [
        'title' => 'Declaración Jurada de Residencia Online con Firma Digital | SinNotario.cl',
        'desc' => 'Emite tu certificado o declaración jurada simple de domicilio y residencia en minutos. Válida para bancos, colegios y trámites en Chile (Ley 19.799).',
        'keywords' => 'declaracion jurada de residencia, certificado de residencia online, declaracion jurada domicilio notaria chile'
    ],
    'salvoconducto-mudanza' => [
        'title' => 'Declaración Jurada de Mudanza y Traslado de Enseres (Ley 20.227) | SinNotario.cl',
        'desc' => 'Obtén tu salvoconducto y declaración jurada para mudanza conforme a la Ley N° 20.227. Válido ante Carabineros de Chile de forma inmediata.',
        'keywords' => 'salvoconducto mudanza online, declaracion jurada traslado enseres, mudanza carabineros'
    ],
    'finiquito-laboral-mutuo-acuerdo' => [
        'title' => 'Finiquito Laboral por Mutuo Acuerdo Online | SinNotario.cl',
        'desc' => 'Redacta y ratifica el finiquito de trabajo según Arts. 159 y 177 del Código del Trabajo con firma electrónica avanzada y certificación.',
        'keywords' => 'finiquito laboral online, finiquito mutuo acuerdo chile, firma finiquito digital'
    ],
    'declaracion-jurada-ingresos-informales' => [
        'title' => 'Declaración Jurada de Ingresos Independientes / Informales | SinNotario.cl',
        'desc' => 'Acredita tus ingresos percibidos sin contrato laboral formal para bancos, subsidios o arriendos. Documento legal certificado al instante.',
        'keywords' => 'declaracion jurada de ingresos, acreditar ingresos informales chile, certificado de ingresos'
    ],
    'poder-especial-privado' => [
        'title' => 'Poder Especial Simple y Mandato Administrativo Online | SinNotario.cl',
        'desc' => 'Delega facultades y autorizaciones para trámites ante colegios, municipalidades, retiro de paquetes y gestiones privadas en Chile.',
        'keywords' => 'poder especial simple, poder notarial online, mandato privado chile'
    ],
    'promesa-compraventa-inmueble' => [
        'title' => 'Promesa de Compraventa de Inmueble Online (Art. 1554) | SinNotario.cl',
        'desc' => 'Contrato preparatorio de compraventa inmobiliaria con arras y penalidades bajo Art. 1554 Código Civil con firma digital certificada.',
        'keywords' => 'promesa compraventa inmueble, promesa de compraventa online chile'
    ],
    'contrato-individual-trabajo' => [
        'title' => 'Contrato Individual de Trabajo Online (Presencial o Teletrabajo) | SinNotario.cl',
        'desc' => 'Redacta el contrato laboral conforme a Arts. 9 y 10 del Código del Trabajo chileno. Firma electrónica válida entre empleador y trabajador.',
        'keywords' => 'contrato de trabajo chile, contrato laboral online, modelo contrato de trabajo'
    ],
    'reconocimiento-deuda-pagare-privado' => [
        'title' => 'Reconocimiento de Deuda y Pagaré Privado Online | SinNotario.cl',
        'desc' => 'Formaliza deudas con calendario de cuotas, intereses moratorios y valor probatorio mercantil con firma digital.',
        'keywords' => 'reconocimiento de deuda chile, pagare privado online, compromiso de pago'
    ],
    'acuerdo-confidencialidad-nda' => [
        'title' => 'Acuerdo de Confidencialidad y No Divulgación (NDA) | SinNotario.cl',
        'desc' => 'Protege secretos comerciales, software, ideas y datos sensibles con validez legal vinculante en Chile.',
        'keywords' => 'acuerdo de confidencialidad chile, contrato nda online'
    ],
    'prestacion-servicios-honorarios' => [
        'title' => 'Contrato de Prestación de Servicios a Honorarios | SinNotario.cl',
        'desc' => 'Contrato civil regulado por Arts. 2006 Código Civil. Blindaje contra subordinación laboral con firma electrónica inmediata.',
        'keywords' => 'contrato de prestacion de servicios, contrato a honorarios chile'
    ],
    'autorizacion-domicilio-tributario-sii' => [
        'title' => 'Autorización de Domicilio Tributario para el SII Online | SinNotario.cl',
        'desc' => 'Autorización de uso de inmueble para constitución de sociedad o cambio de domicilio ante el Servicio de Impuestos Internos.',
        'keywords' => 'domicilio tributario sii, autorizacion de uso inmueble sii'
    ],
    'acta-entrega-llaves-e-inventario' => [
        'title' => 'Acta de Entrega de Inmueble e Inventario de Propiedad | SinNotario.cl',
        'desc' => 'Constancia formal de recepción física y estado de conservación de inmuebles arrendados o vendidos con firma digital.',
        'keywords' => 'acta entrega llaves, inventario arriendo chile'
    ]
];

$currSeo = $seoMeta[$slug] ?? [
    'title' => htmlspecialchars($tpl['nombre']) . ' | SinNotario.cl',
    'desc' => htmlspecialchars($tpl['descripcion']),
    'keywords' => 'contratos online chile, notaria digital, firma electronica ley 19799'
];
$canonicalUrl = 'https://sinnotario.cl/redactar.php?slug=' . urlencode($slug);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($currSeo['title']) ?></title>
    <meta name="description" content="<?= htmlspecialchars($currSeo['desc']) ?>">
    <meta name="keywords" content="<?= htmlspecialchars($currSeo['keywords']) ?>">
    <link rel="canonical" href="<?= $canonicalUrl ?>">

    <!-- OpenGraph / Redes Sociales y WhatsApp -->
    <meta property="og:type" content="article">
    <meta property="og:locale" content="es_CL">
    <meta property="og:site_name" content="SinNotario.cl">
    <meta property="og:title" content="<?= htmlspecialchars($currSeo['title']) ?>">
    <meta property="og:description" content="<?= htmlspecialchars($currSeo['desc']) ?>">
    <meta property="og:url" content="<?= $canonicalUrl ?>">
    <meta property="og:image" content="https://sinnotario.cl/assets/logos/sinnotario-og-banner.png">

    <!-- Schema.org Product / Service para Rich Snippets en Google -->
    <script type="application/ld+json">
    {
      "@context": "https://schema.org/",
      "@type": "Product",
      "name": "<?= addslashes($tpl['nombre']) ?>",
      "description": "<?= addslashes($currSeo['desc']) ?>",
      "brand": {
        "@type": "Brand",
        "name": "SinNotario.cl"
      },
      "offers": {
        "@type": "Offer",
        "url": "<?= $canonicalUrl ?>",
        "priceCurrency": "CLP",
        "price": "<?= (int)$tpl['precio_base'] ?>",
        "priceValidUntil": "2027-12-31",
        "availability": "https://schema.org/InStock",
        "seller": {
          "@type": "LegalService",
          "name": "SinNotario.cl"
        }
      }
    }
    </script>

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
            --vault-panel: rgba(11, 22, 46, 0.95);
            --vault-panel-deep: #050D1F;
            --vault-border: rgba(186, 230, 253, 0.24);
            --vault-border-strong: rgba(125, 211, 252, 0.78);
            --vault-sky: #38BDF8;
            --vault-ice: #BAE6FD;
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

        /* Architectural Vault Background Atmosphere */
        .sn-vault-backdrop {
            position: fixed;
            inset: 0;
            z-index: 0;
            pointer-events: none;
            background:
                radial-gradient(ellipse 75% 50% at 50% 0%, rgba(56, 189, 248, 0.14) 0%, transparent 65%),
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

        /* Chrome Liquid Wordmark Sweep (Safari-Safe, NO inherited text-shadow) */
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
            background-image: linear-gradient(115deg, #ffffff 0%, #e0f2fe 30%, #7dd3fc 60%, #ffffff 100%);
            -webkit-background-clip: text;
            background-clip: text;
            color: transparent;
            -webkit-text-fill-color: transparent;
        }

        /* =====================================================================
           1. TOP EXECUTIVE NAVBAR (1:1 WITH HOME PAGE)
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

        /* Center Smoked-Glass Capsule Menu */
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
            box-shadow: 0 2px 10px rgba(255, 255, 255, 0.25);
        }

        .sn-nav-item-pdf {
            display: inline-flex;
            align-items: center;
            gap: 0.45rem;
            border: 1px solid rgba(125, 211, 252, 0.50);
            background: rgba(56, 189, 248, 0.18);
            color: #E0F2FE;
            font-weight: 700;
        }

        .sn-nav-item-pdf:hover {
            background: #38BDF8;
            color: #030816 !important;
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
           2. DOCUMENT STUDIO HERO BANNER + TEMPLATE SWITCHER
           ===================================================================== */
        .sn-studio-banner {
            position: relative;
            z-index: 10;
            max-width: 1480px;
            margin: 1.75rem auto 0.5rem;
            padding: 0 1.5rem;
        }

        .sn-studio-banner-card {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 1.5rem;
            padding: 1.65rem 2rem;
            border-radius: 20px;
            background: linear-gradient(165deg, rgba(14, 28, 58, 0.92) 0%, rgba(6, 13, 30, 0.96) 100%);
            border: 1px solid var(--vault-border);
            box-shadow: 0 20px 50px rgba(0, 0, 0, 0.75), inset 0 1px 0 rgba(255, 255, 255, 0.22);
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
            font-size: clamp(1.75rem, 2.6vw, 2.55rem);
            font-weight: 800;
            line-height: 1.12;
            letter-spacing: -0.025em;
            color: #FFFFFF;
            margin: 0;
        }

        .sn-studio-subtitle {
            margin: 0.5rem 0 0;
            font-size: 0.98rem;
            font-weight: 500;
            color: #CBD5E1;
            max-width: 780px;
        }

        .sn-switcher-box {
            display: flex;
            flex-direction: column;
            gap: 0.45rem;
            min-width: 310px;
            max-width: 400px;
        }

        .sn-switcher-label {
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.16em;
            color: #7DD3FC;
        }

        .sn-switcher-select-wrap {
            position: relative;
            display: flex;
            align-items: center;
        }

        #headerTemplateSwitcher {
            width: 100%;
            font-family: var(--font-sans);
            font-size: 0.92rem !important;
            font-weight: 700 !important;
            color: #FFFFFF !important;
            background: #040B1A !important;
            border: 1.5px solid rgba(125, 211, 252, 0.45) !important;
            border-radius: 12px !important;
            padding: 0.72rem 2.4rem 0.72rem 0.95rem !important;
            cursor: pointer;
            outline: none;
            appearance: none;
            -webkit-appearance: none;
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.5) !important;
            transition: border-color 0.2s ease;
        }

        #headerTemplateSwitcher:hover,
        #headerTemplateSwitcher:focus {
            border-color: #FFFFFF !important;
        }

        #headerTemplateSwitcher option {
            background: #071126;
            color: #FFFFFF;
        }

        /* =====================================================================
           3. SPLIT VIEW 56 / 44 — ARCHITECTURAL CONSOLE + LIVE PAPER VIEWER
           ===================================================================== */
        .wizard-container {
            position: relative;
            z-index: 10;
            display: grid;
            grid-template-columns: 56% 44%;
            gap: 1.75rem;
            max-width: 1480px;
            margin: 1.25rem auto 4rem;
            padding: 0 1.5rem;
            align-items: start;
        }

        /* Left Console (Form Pane) */
        .form-pane {
            position: relative;
            background: linear-gradient(165deg, rgba(13, 26, 54, 0.95) 0%, rgba(6, 13, 30, 0.98) 100%) !important;
            border-radius: 22px !important;
            border: 1px solid var(--vault-border) !important;
            box-shadow: 0 28px 65px -12px rgba(0, 0, 0, 0.9), inset 0 1px 0 rgba(255, 255, 255, 0.22) !important;
            padding: 2.25rem !important;
            backdrop-filter: blur(28px);
            -webkit-backdrop-filter: blur(28px);
        }

        /* 4-Step Progress Bar */
        .step-progress-bar {
            display: flex;
            justify-content: space-between;
            margin-bottom: 2.25rem;
            padding: 1rem 1.15rem;
            border-radius: 16px;
            background: rgba(4, 10, 24, 0.85);
            border: 1px solid rgba(255, 255, 255, 0.12);
            position: relative;
        }

        .step-progress-bar::before {
            content: '';
            position: absolute;
            top: 29px;
            left: 44px;
            right: 44px;
            height: 2px;
            background: rgba(148, 163, 184, 0.25);
            z-index: 1;
        }

        .step-item {
            position: relative;
            z-index: 2;
            text-align: center;
            background: transparent !important;
            padding: 0 0.5rem;
            cursor: pointer;
        }

        .step-bubble {
            width: 38px;
            height: 38px;
            border-radius: 50%;
            background: #0B162E;
            color: #94A3B8;
            border: 2px solid rgba(148, 163, 184, 0.38);
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: var(--font-display);
            font-size: 0.95rem;
            font-weight: 800;
            margin: 0 auto 0.45rem;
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
            font-size: 0.84rem !important;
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

        /* Step Headings — LARGER, BOLD, HIGH CONTRAST */
        .wizard-step {
            display: none;
            animation: fadeIn 0.25s ease;
        }
        .wizard-step.active {
            display: block;
        }

        .form-pane h2,
        #step1Title,
        #step2Title {
            font-family: var(--font-display) !important;
            font-size: 1.75rem !important;
            font-weight: 800 !important;
            line-height: 1.2 !important;
            letter-spacing: -0.02em !important;
            color: #FFFFFF !important;
            margin: 0 0 0.45rem 0 !important;
        }

        .form-pane h3,
        .form-pane h4 {
            font-family: var(--font-display) !important;
            color: #FFFFFF !important;
            font-size: 1.12rem !important;
            font-weight: 800 !important;
        }

        #step1Desc,
        #step2Desc,
        .wizard-step > p {
            font-size: 0.96rem !important;
            color: #CBD5E1 !important;
            margin-bottom: 1.65rem !important;
            line-height: 1.5 !important;
        }

        /* Form Rows, Labels & High-Contrast Inputs */
        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1.1rem;
            margin-bottom: 1.1rem;
        }

        .form-group {
            margin-bottom: 1.1rem;
        }

        .form-pane label {
            display: block;
            font-size: 0.9rem !important;
            font-weight: 700 !important;
            color: #F1F5F9 !important;
            margin-bottom: 0.42rem;
            letter-spacing: -0.005em;
        }

        .form-pane .form-control,
        .form-pane input[type="text"],
        .form-pane input[type="email"],
        .form-pane input[type="tel"],
        .form-pane input[type="number"],
        .form-pane input[type="date"],
        .form-pane select,
        .form-pane textarea {
            width: 100%;
            box-sizing: border-box;
            background: #040B1A !important;
            border: 1.5px solid rgba(148, 163, 184, 0.36) !important;
            border-radius: 12px !important;
            padding: 0.78rem 0.95rem !important;
            font-family: var(--font-sans) !important;
            font-size: 0.96rem !important;
            font-weight: 500 !important;
            color: #FFFFFF !important;
            outline: none;
            transition: border-color 0.18s ease, box-shadow 0.18s ease;
        }

        .form-pane .form-control::placeholder,
        .form-pane input::placeholder,
        .form-pane textarea::placeholder {
            color: #94A3B8 !important;
        }

        .form-pane .form-control:focus,
        .form-pane input:focus,
        .form-pane select:focus,
        .form-pane textarea:focus {
            border-color: #38BDF8 !important;
            box-shadow: 0 0 0 3px rgba(56, 189, 248, 0.22) !important;
            background: #061026 !important;
        }

        .form-pane select option {
            background: #071126;
            color: #FFFFFF;
        }

        .form-pane .rut-valid {
            border-color: #34D399 !important;
            box-shadow: 0 0 0 3px rgba(52, 211, 153, 0.18) !important;
        }

        .form-pane .rut-invalid {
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
            display: none;
        }

        /* Harmonize ALL Inline Light Sub-Cards Injected by Step 1 / Step 3 / Step 4 JS */
        .form-pane [style*="background:#F8FAFC"],
        .form-pane [style*="background: #F8FAFC"],
        .form-pane [style*="background:#FFFFFF"],
        .form-pane [style*="background: #FFFFFF"],
        .form-pane [style*="background:#F1F5F9"],
        .form-pane [style*="background:#EFF6FF"],
        .form-pane [style*="background:#F0FDF4"],
        .form-pane [style*="background:#FEFCE8"],
        .form-pane [style*="background:#FAF5FF"],
        .form-pane [style*="background:#FFFBEB"],
        .form-pane [style*="background:#F0F9FF"],
        .form-pane [style*="background:#EEF2FF"] {
            background: rgba(7, 17, 38, 0.88) !important;
            border-color: rgba(148, 163, 184, 0.28) !important;
            color: #E2E8F0 !important;
            border-radius: 14px !important;
        }

        .form-pane [style*="color:#0F2A4A"],
        .form-pane [style*="color: #0F2A4A"],
        .form-pane [style*="color:#334155"],
        .form-pane [style*="color:#1E3A8A"],
        .form-pane [style*="color:#1E40AF"],
        .form-pane [style*="color:#0369A1"],
        .form-pane [style*="color:#4338CA"],
        .form-pane [style*="color:#6B21A8"],
        .form-pane [style*="color:var(--primary)"] {
            color: #FFFFFF !important;
        }

        .form-pane [style*="color:#475569"],
        .form-pane [style*="color:#64748B"],
        .form-pane small,
        .form-pane .text-muted {
            color: #CBD5E1 !important;
        }

        .form-pane [style*="color:#065F46"],
        .form-pane [style*="color:#166534"],
        .form-pane [style*="color:#059669"] {
            color: #6EE7B7 !important;
        }

        .form-pane [style*="color:#92400E"],
        .form-pane [style*="color:#B45309"],
        .form-pane [style*="color:#854D0E"],
        .form-pane [style*="color:#D97706"] {
            color: #FDE68A !important;
        }

        .form-pane [style*="background:#DCFCE7"] {
            background: rgba(16, 185, 129, 0.22) !important;
            color: #A7F3D0 !important;
        }

        .form-pane [style*="background:#FEF3C7"] {
            background: rgba(245, 158, 11, 0.22) !important;
            color: #FDE68A !important;
            border-color: rgba(251, 191, 36, 0.45) !important;
        }

        /* Wizard Action Footer & Buttons */
        .wizard-actions {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 1rem;
            margin-top: 2.25rem;
            padding-top: 1.5rem;
            border-top: 1px solid rgba(255, 255, 255, 0.14) !important;
        }

        .form-pane .btn-cta {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.55rem;
            border-radius: 9999px !important;
            padding: 0.85rem 1.75rem !important;
            font-family: var(--font-display) !important;
            font-size: 0.95rem !important;
            font-weight: 800 !important;
            background: #FFFFFF !important;
            color: #030816 !important;
            border: none !important;
            cursor: pointer;
            box-shadow: 0 0 28px rgba(255, 255, 255, 0.30);
            transition: transform 0.2s ease, background 0.2s ease;
        }

        .form-pane .btn-cta:hover {
            transform: translateY(-1px) scale(1.02);
            background: #E0F2FE !important;
        }

        .form-pane .btn-secondary-vault {
            background: rgba(255, 255, 255, 0.08) !important;
            color: #FFFFFF !important;
            border: 1px solid rgba(255, 255, 255, 0.30) !important;
            box-shadow: none !important;
        }

        .form-pane .btn-secondary-vault:hover {
            background: rgba(255, 255, 255, 0.16) !important;
            border-color: #FFFFFF !important;
        }

        #btnEmitirUniversal {
            background: linear-gradient(135deg, #7DD3FC 0%, #38BDF8 45%, #FFFFFF 100%) !important;
            color: #030816 !important;
            padding: 0.95rem 2.1rem !important;
            font-size: 1rem !important;
            box-shadow: 0 0 34px rgba(56, 189, 248, 0.50) !important;
        }

        /* =====================================================================
           4. RIGHT PANE — LIVE LEGAL DOCUMENT SHOWCASE (44%)
           ===================================================================== */
        .preview-pane {
            position: sticky;
            top: 6.4rem;
            background: linear-gradient(165deg, rgba(13, 26, 54, 0.96) 0%, rgba(5, 11, 25, 0.98) 100%) !important;
            border-radius: 22px !important;
            border: 1px solid var(--vault-border) !important;
            box-shadow: 0 28px 65px -12px rgba(0, 0, 0, 0.92), inset 0 1px 0 rgba(255, 255, 255, 0.22) !important;
            display: flex;
            flex-direction: column;
            max-height: calc(100vh - 7.6rem);
            overflow: hidden;
        }

        .preview-header {
            padding: 1.05rem 1.4rem !important;
            border-bottom: 1px solid rgba(255, 255, 255, 0.14) !important;
            display: flex;
            justify-content: space-between;
            align-items: center;
            background: rgba(4, 10, 24, 0.92) !important;
        }

        .preview-header h3 {
            margin: 0;
            font-family: var(--font-display) !important;
            font-size: 1.05rem !important;
            font-weight: 800 !important;
            color: #FFFFFF !important;
            display: flex;
            align-items: center;
            gap: 0.6rem;
        }

        .sn-live-dot {
            width: 9px;
            height: 9px;
            border-radius: 50%;
            background: #34D399;
            box-shadow: 0 0 10px #34D399;
            display: inline-block;
        }

        .sn-preview-controls {
            display: flex;
            align-items: center;
            gap: 0.45rem;
        }

        .sn-zoom-btn {
            background: rgba(255, 255, 255, 0.10);
            border: 1px solid rgba(255, 255, 255, 0.22);
            color: #FFFFFF;
            border-radius: 8px;
            padding: 0.25rem 0.55rem;
            font-size: 0.75rem;
            font-weight: 700;
            cursor: pointer;
            transition: background 0.15s;
        }

        .sn-zoom-btn:hover {
            background: rgba(255, 255, 255, 0.22);
        }

        .sn-paper-stage {
            padding: 1.15rem;
            background: #060E20;
            overflow-y: auto;
            flex: 1;
        }

        /* Crisp White Notarial Legal Paper Inside the Dark Vault Frame */
        .preview-body {
            padding: 2.1rem 2rem !important;
            background: #FFFFFF !important;
            border-radius: 12px;
            box-shadow: 0 18px 45px rgba(0, 0, 0, 0.65), 0 0 0 1px rgba(226, 232, 240, 0.9);
            font-size: 0.88rem;
            line-height: 1.68;
            color: #1E293B !important;
            position: relative;
            min-height: 480px;
        }

        .watermark {
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%) rotate(-32deg);
            font-family: var(--font-display);
            font-size: 3.4rem;
            font-weight: 900;
            letter-spacing: 0.12em;
            color: rgba(15, 23, 42, 0.045);
            pointer-events: none;
            white-space: nowrap;
            text-transform: uppercase;
        }

        .preview-doc-title {
            text-align: center;
            font-family: var(--font-display);
            font-weight: 800;
            font-size: 1.18rem !important;
            color: #0F172A !important;
            margin-bottom: 0.4rem;
            text-transform: uppercase;
            letter-spacing: -0.01em;
        }

        .preview-doc-subtitle {
            text-align: center;
            font-size: 0.82rem;
            color: #475569 !important;
            margin-bottom: 1.5rem;
            padding-bottom: 0.9rem;
            border-bottom: 2px solid #E2E8F0;
            font-weight: 600;
        }

        .preview-clause-title {
            font-family: var(--font-display);
            font-weight: 800;
            color: #0F172A !important;
            margin-top: 1.15rem;
            margin-bottom: 0.35rem;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            flex-wrap: wrap;
        }

        .sn-clause-toggle-btn {
            font-family: var(--font-sans);
            font-size: 0.68rem;
            font-weight: 700;
            padding: 2px 8px;
            border-radius: 999px;
            border: 1px solid #CBD5E1;
            background: #F8FAFC;
            color: #475569;
            cursor: pointer;
            transition: all 0.15s ease;
        }

        .sn-clause-toggle-btn:hover {
            border-color: #EF4444;
            color: #DC2626;
            background: #FEF2F2;
        }

        .sn-clause-toggle-btn.is-excluded {
            border-color: #0284C7;
            color: #0369A1;
            background: #E0F2FE;
        }

        .sn-clause-excluded {
            opacity: 0.42;
            text-decoration: line-through;
        }

        .sn-custom-clause-card {
            background: rgba(15, 23, 42, 0.72);
            border: 1px solid rgba(56, 189, 248, 0.3);
            border-radius: 12px;
            padding: 0.9rem;
            margin-bottom: 0.75rem;
        }

        .highlight-var {
            background: #E0F2FE !important;
            padding: 1px 5px !important;
            border-radius: 4px !important;
            font-weight: 700 !important;
            color: #0369A1 !important;
            border-bottom: 1.5px solid #38BDF8;
        }

        @media (max-width: 1120px) {
            .sn-capsule-nav {
                display: none;
            }
            .wizard-container {
                grid-template-columns: 1fr;
            }
            .preview-pane {
                position: static;
                max-height: 640px;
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
                grid-template-columns: 1fr;
            }
            .form-pane {
                padding: 1.35rem !important;
            }
            .sn-studio-banner-card {
                padding: 1.25rem;
            }
            .sn-switcher-box {
                min-width: 100%;
            }
        }
    </style>
    <link rel="stylesheet" href="assets/css/mobile-vault.css?v=20270101_5">
</head>
<body>

    <!-- Architectural Vault Background -->
    <div class="sn-vault-backdrop" aria-hidden="true"></div>

    <!-- 1. EXECUTIVE NAVBAR (1:1 WITH SINNOTARIO VAULT HOME) -->
    <header class="sn-vault-header">
        <div class="sn-vault-header-inner">
            <!-- 3D Sculpted Chrome & Deep-Black Brand Mark (No .cl, Flush-Left) -->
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
                <a href="/#catalogo" class="sn-nav-item active">Contratos</a>
                <a href="/subir-documento.php" class="sn-nav-item sn-nav-item-pdf">
                    <i class="fas fa-file-upload"></i> Subir mi PDF
                </a>
                <a href="/#verificar" class="sn-nav-item">Verificar Firma</a>
                <a href="/#empresas" class="sn-nav-item">Empresas</a>
            </nav>

            <!-- Right Executive Actions -->
            <div class="sn-header-actions">
                <?php if ($isWizardSandbox): ?>
                    <button type="button" onclick="fillDemoData()" class="sn-btn-glass" title="Autocompletar con datos de prueba">
                        <i class="fas fa-bolt" style="color:#38BDF8;"></i> Rellenar Demo
                    </button>
                <?php endif; ?>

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

                <a href="/#catalogo" class="sn-btn-glass" title="Volver al catálogo">
                    <i class="fas fa-arrow-left"></i> Catálogo
                </a>
            </div>
        </div>
    </header>

    <!-- 2. DOCUMENT STUDIO HERO BANNER + LIVE TEMPLATE SWITCHER -->
    <section class="sn-studio-banner">
        <div class="sn-studio-banner-card">
            <div>
                <div class="sn-studio-badges">
                    <span class="sn-pill-emerald">
                        <i class="fas fa-check-circle"></i> Validez Legal Ley N° 19.799
                    </span>
                    <span class="sn-pill-sky">
                        <i class="fas fa-bolt"></i> <?= ucfirst(htmlspecialchars($tpl['categoria'])) ?> · ~<?= (int)($tpl['tiempo_estimado_min'] ?? 5) ?> min
                    </span>
                    <span class="sn-pill-sky">
                        <?= $precioFormatted ?> CLP · Firma Incluida
                    </span>
                </div>
                <h1 class="sn-studio-main-title">
                    <?= htmlspecialchars($tpl['nombre']) ?>
                </h1>
                <p class="sn-studio-subtitle">
                    Completa los datos a la izquierda y observa cómo se redacta tu documento legal en vivo a la derecha.
                </p>
            </div>

            <div class="sn-switcher-box">
                <span class="sn-switcher-label">Cambiar instrumento legal</span>
                <div class="sn-switcher-select-wrap">
                    <select id="headerTemplateSwitcher" onchange="if(this.value) window.location.href='redactar.php?slug='+this.value">
                        <?php foreach ($allTemplatesList as $at): ?>
                            <option value="<?= htmlspecialchars($at['slug']) ?>" <?= $at['slug'] === $tpl['slug'] ? 'selected' : '' ?>>
                                [<?= ucfirst(htmlspecialchars($at['categoria'])) ?>] <?= htmlspecialchars($at['nombre']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <i class="fas fa-chevron-down" style="position:absolute; right:14px; pointer-events:none; font-size:0.8rem; color:#7DD3FC;"></i>
                </div>
            </div>
        </div>
    </section>

    <!-- 3. WIZARD UNIVERSAL SPLIT VIEW (CONSOLE + LIVE DOCUMENT VIEWER) -->
    <main class="wizard-container">
        
        <!-- Formulario Izquierda -->
        <div class="form-pane">
            <div class="step-progress-bar">
                <div id="pStep1" class="step-item active" onclick="goToUniversalStep(1)">
                    <div class="step-bubble">1</div>
                    <div class="step-label" id="lblStep1">Titular / Parte A</div>
                </div>
                <div id="pStep2" class="step-item" onclick="goToUniversalStep(2)">
                    <div class="step-bubble">2</div>
                    <div class="step-label" id="lblStep2">Contraparte B</div>
                </div>
                <div id="pStep3" class="step-item" onclick="goToUniversalStep(3)">
                    <div class="step-bubble" id="bubbleStep3">3</div>
                    <div class="step-label" id="lblStep3">Condiciones</div>
                </div>
                <div id="pStep4" class="step-item" onclick="goToUniversalStep(4)">
                    <div class="step-bubble" id="bubbleStep4">4</div>
                    <div class="step-label" id="lblStep4">Revisión y Firma</div>
                </div>
            </div>

            <div id="userDraftSaveBar" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:1rem; padding:0.65rem 0.9rem; background:rgba(7,17,38,0.72); border:1px solid rgba(125,211,252,0.22); border-radius:12px;">
                <span id="userDraftStatusText" style="font-size:0.78rem; color:#94A3B8;">
                    <i class="fas fa-cloud" style="color:#38BDF8;"></i> Puedes guardar tu avance y retomarlo después.
                </span>
                <button type="button" id="btnSaveUserDraft" onclick="saveCurrentUserDraft()" style="background:rgba(56,189,248,0.16); color:#7DD3FC; border:1px solid rgba(56,189,248,0.42); border-radius:9px; padding:0.42rem 0.85rem; font-size:0.8rem; font-weight:700; cursor:pointer; display:inline-flex; align-items:center; gap:6px;">
                    <i class="fas fa-bookmark"></i> Guardar Borrador
                </button>
            </div>

            <form id="universalWizardForm" onsubmit="event.preventDefault();">
                
                <!-- PASO 1: PARTE A / TITULAR -->
                <div id="step1" class="wizard-step active">
                    <h2 id="step1Title">
                        Paso 1: Datos del Titular / Primer Compareciente
                    </h2>
                    <p id="step1Desc">
                        Ingresa los datos oficiales. Se validarán matemáticamente con RUT para la firma electrónica.
                    </p>

                    <div id="step1ModalidadSelectorWrap" style="display:none; margin-bottom:1.5rem;"></div>

                    <!-- Representación Legal de Empresa (Opcional) -->
                    <div style="background:rgba(7,17,38,0.88); border:1px solid rgba(148,163,184,0.28); border-radius:14px; padding:0.95rem 1.15rem; margin-bottom:1.35rem;">
                        <label style="display:flex; align-items:center; gap:0.65rem; font-size:0.9rem; font-weight:700; color:#FFFFFF; cursor:pointer; margin:0;">
                            <input type="checkbox" id="f_parte_a_es_rep" onchange="toggleParteARepresentante()" style="width:18px; height:18px; accent-color:#38BDF8;">
                            <span><i class="fas fa-building" style="color:#38BDF8; margin-right:4px;"></i> Comparece y firma como Representante Legal de una Empresa</span>
                        </label>
                        <div id="parteARepFields" style="display:none; margin-top:0.9rem; border-top:1px dashed rgba(148,163,184,0.3); padding-top:0.9rem;">
                            <div class="form-row">
                                <div class="form-group">
                                    <label>Razón Social de la Empresa Representada *</label>
                                    <input type="text" id="f_parte_a_empresa_nombre" class="form-control" placeholder="Ej: Keystone Advisors SpA">
                                </div>
                                <div class="form-group">
                                    <label>RUT Empresa Representada *</label>
                                    <input type="text" id="f_parte_a_empresa_rut" class="form-control" placeholder="Ej: 76.123.456-7" maxlength="12">
                                    <span id="err_parte_a_empresa_rut" class="rut-error-text">RUT inválido</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label>Tipo de Identificación *</label>
                            <select id="f_parte_a_tipo_doc" class="form-control" onchange="changeParteADocType()">
                                <option value="RUT" selected>Cédula de Identidad / RUT (Chile)</option>
                                <option value="PASAPORTE">Pasaporte Extranjero / Documento Internacional</option>
                            </select>
                        </div>
                        <div class="form-group" id="parte_a_pais_wrap" style="display:none;">
                            <label>País Emisor del Pasaporte *</label>
                            <input type="text" id="f_parte_a_pais" class="form-control" placeholder="Ej: Colombia, Venezuela, Perú, España, etc." value="Chile">
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label id="lbl_parte_a_nombre">Nombre Completo *</label>
                            <input type="text" id="f_parte_a_nombre" class="form-control" placeholder="Ej: Juan Andrés Pérez González" value="<?= $isWizardSandbox ? 'Juan Andrés Pérez González' : '' ?>">
                        </div>
                        <div class="form-group">
                            <label id="lbl_parte_a_rut">RUT *</label>
                            <input type="text" id="f_parte_a_rut" class="form-control" placeholder="12.345.678-5" value="<?= $isWizardSandbox ? '12.345.678-5' : '' ?>" maxlength="25">
                            <span id="err_parte_a_rut" class="rut-error-text">RUT inválido</span>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label>Nacionalidad y Estado Civil *</label>
                            <input type="text" id="f_parte_a_civil" class="form-control" placeholder="Ej: chileno, soltero" value="<?= $isWizardSandbox ? 'chileno, soltero' : '' ?>">
                        </div>
                        <div class="form-group">
                            <label>Profesión u Oficio *</label>
                            <input type="text" id="f_parte_a_profesion" class="form-control" placeholder="Ej: Ingeniero Comercial" value="<?= $isWizardSandbox ? 'Ingeniero Comercial' : '' ?>">
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label>Correo Electrónico (Recibirá enlace de firma) *</label>
                            <input type="email" id="f_parte_a_email" class="form-control" placeholder="juan.perez@ejemplo.cl" value="<?= $isWizardSandbox ? 'juan.perez@ejemplo.cl' : '' ?>">
                        </div>
                        <div class="form-group">
                            <label>Teléfono WhatsApp *</label>
                            <input type="tel" id="f_parte_a_tel" class="form-control" placeholder="+56 9 1234 5678" value="<?= $isWizardSandbox ? htmlspecialchars($supportWaRaw) : '' ?>">
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label>Domicilio Particular *</label>
                            <input type="text" id="f_parte_a_domicilio" class="form-control" placeholder="Av. Providencia 1234, Depto 402" value="<?= $isWizardSandbox ? 'Av. Providencia 1234, Depto 402' : '' ?>">
                        </div>
                        <div class="form-group">
                            <label>Comuna y Ciudad *</label>
                            <input type="text" id="f_parte_a_comuna" class="form-control" placeholder="Providencia, Santiago" value="<?= $isWizardSandbox ? 'Providencia, Santiago' : '' ?>">
                        </div>
                    </div>

                    <div class="wizard-actions">
                        <div></div>
                        <button type="button" class="btn-cta" onclick="nextUniversalStep(2)">
                            Siguiente Paso <i class="fas fa-arrow-right"></i>
                        </button>
                    </div>
                </div>

                <!-- PASO 2: PARTE B / CONTRAPARTE -->
                <div id="step2" class="wizard-step">
                    <h2 id="step2Title">
                        Paso 2: Datos de la Contraparte
                    </h2>
                    <p id="step2Desc">
                        Ingresa los datos de la segunda parte compareciente para enviarle su enlace de firma.
                    </p>

                    <div id="parteBFieldsWrap">
                        <div style="background:rgba(7,17,38,0.88); border:1px solid rgba(148,163,184,0.28); border-radius:14px; padding:0.95rem 1.15rem; margin-bottom:1.35rem;">
                            <label style="display:flex; align-items:center; gap:0.65rem; font-size:0.9rem; font-weight:700; color:#FFFFFF; cursor:pointer; margin:0;">
                                <input type="checkbox" id="f_parte_b_es_rep" onchange="toggleParteBRepresentante()" style="width:18px; height:18px; accent-color:#38BDF8;">
                                <span><i class="fas fa-building" style="color:#38BDF8; margin-right:4px;"></i> Comparece y firma como Representante Legal de una Empresa</span>
                            </label>
                            <div id="parteBRepFields" style="display:none; margin-top:0.9rem; border-top:1px dashed rgba(148,163,184,0.3); padding-top:0.9rem;">
                                <div class="form-row">
                                    <div class="form-group">
                                        <label>Razón Social de la Empresa Representada *</label>
                                        <input type="text" id="f_parte_b_empresa_nombre" class="form-control" placeholder="Ej: Servicios Profesionales Ltda.">
                                    </div>
                                    <div class="form-group">
                                        <label>RUT Empresa Representada *</label>
                                        <input type="text" id="f_parte_b_empresa_rut" class="form-control" placeholder="Ej: 77.654.321-0" maxlength="12">
                                        <span id="err_parte_b_empresa_rut" class="rut-error-text">RUT inválido</span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Tipo de Identificación *</label>
                                <select id="f_parte_b_tipo_doc" class="form-control" onchange="changeParteBDocType()">
                                    <option value="RUT" selected>Cédula de Identidad / RUT (Chile)</option>
                                    <option value="PASAPORTE">Pasaporte Extranjero / Documento Internacional</option>
                                </select>
                            </div>
                            <div class="form-group" id="parte_b_pais_wrap" style="display:none;">
                                <label>País Emisor del Pasaporte *</label>
                                <input type="text" id="f_parte_b_pais" class="form-control" placeholder="Ej: Colombia, Venezuela, Perú, España, etc." value="Chile">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label id="lbl_parte_b_nombre">Nombre Completo de la Contraparte *</label>
                                <input type="text" id="f_parte_b_nombre" class="form-control" placeholder="Ej: María José Valenzuela" value="<?= $isWizardSandbox ? 'María José Valenzuela' : '' ?>">
                            </div>
                            <div class="form-group">
                                <label id="lbl_parte_b_rut">RUT de la Contraparte *</label>
                                <input type="text" id="f_parte_b_rut" class="form-control" placeholder="15.444.555-6" value="<?= $isWizardSandbox ? '15.444.555-6' : '' ?>" maxlength="25">
                                <span id="err_parte_b_rut" class="rut-error-text">RUT inválido</span>
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Nacionalidad y Estado Civil *</label>
                                <input type="text" id="f_parte_b_civil" class="form-control" placeholder="Ej: chilena, casada" value="<?= $isWizardSandbox ? 'chilena, soltera' : '' ?>">
                            </div>
                            <div class="form-group">
                                <label>Profesión u Oficio *</label>
                                <input type="text" id="f_parte_b_profesion" class="form-control" placeholder="Ej: Médico Cirujano" value="<?= $isWizardSandbox ? 'Abogada' : '' ?>">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Domicilio Particular de la Contraparte *</label>
                                <input type="text" id="f_parte_b_domicilio" class="form-control" placeholder="Ej: Av. Apoquindo 4500, Las Condes" value="<?= $isWizardSandbox ? 'Av. Apoquindo 4500, Depto 801, Las Condes' : '' ?>">
                            </div>
                            <div class="form-group">
                                <label>Comuna y Ciudad *</label>
                                <input type="text" id="f_parte_b_comuna" class="form-control" placeholder="Las Condes, Santiago" value="<?= $isWizardSandbox ? 'Las Condes, Santiago' : '' ?>">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Correo Electrónico de la Contraparte *</label>
                                <input type="email" id="f_parte_b_email" class="form-control" placeholder="mj.valenzuela@ejemplo.cl" value="<?= $isWizardSandbox ? 'mj.valenzuela@ejemplo.cl' : '' ?>">
                            </div>
                            <div class="form-group">
                                <label>WhatsApp de la Contraparte *</label>
                                <input type="tel" id="f_parte_b_tel" class="form-control" placeholder="+56 9 8765 4321" value="<?= $isWizardSandbox ? htmlspecialchars($supportWaRaw) : '' ?>">
                            </div>
                        </div>
                    </div>

                    <!-- Firmantes Adicionales Dinámicos -->
                    <div id="extraSignersRedactarWrap" style="margin-top:1.5rem; border-top:1px solid rgba(255,255,255,0.14); padding-top:1.35rem;">
                        <div style="display:flex; justify-content:space-between; align-items:center; gap:1rem; flex-wrap:wrap; margin-bottom:0.75rem;">
                            <div>
                                <h4 style="margin:0;">
                                    <i class="fas fa-user-plus" style="color:#38BDF8;"></i> Firmantes Adicionales (Opcional)
                                </h4>
                                <p style="font-size:0.85rem; color:#CBD5E1; margin:0.25rem 0 0;">
                                    Incorpora avales, codeudores solidarios, testigos o socios adicionales.
                                </p>
                            </div>
                            <button type="button" class="btn-cta btn-secondary-vault" style="padding:0.55rem 1.15rem !important; font-size:0.84rem !important;" onclick="addRedactarExtraSigner()">
                                + Agregar Firmante
                            </button>
                        </div>
                        <div id="redactarExtraSignersList"></div>
                    </div>

                    <!-- Mensaje para declaraciones juradas unipersonales -->
                    <div id="unipersonalNotice" style="display:none; background:rgba(16,185,129,0.12); border:1px solid rgba(52,211,153,0.4); border-radius:14px; padding:1.5rem; text-align:center;">
                        <i class="fas fa-user-check fa-2x" style="color:#34D399; margin-bottom:0.5rem;"></i>
                        <h4 style="margin:0 0 0.35rem;">Trámite Unipersonal</h4>
                        <p style="font-size:0.9rem; color:#E2E8F0; margin:0;">Este documento solo requiere la firma del titular declarante.</p>
                    </div>

                    <div class="wizard-actions">
                        <button type="button" class="btn-cta btn-secondary-vault" onclick="prevUniversalStep(1)">
                            <i class="fas fa-arrow-left"></i> Volver
                        </button>
                        <button type="button" class="btn-cta" onclick="nextUniversalStep(3)">
                            Siguiente: Condiciones <i class="fas fa-arrow-right"></i>
                        </button>
                    </div>
                </div>

                <!-- PASO 3: DETALLES, CONDICIONES Y VARIABLES ESPECÍFICAS -->
                <div id="step3" class="wizard-step">
                    <h2 id="step3Title">
                        Paso 3: Condiciones del Documento
                    </h2>
                    <p>
                        Personaliza montos, fechas y cláusulas específicas; verás cada cambio reflejado de inmediato en el contrato.
                    </p>

                    <div id="dynamicSpecificFields"></div>

                    <!-- SOL-0520: Motor Universal de Cláusulas Personalizadas (Agregar / Quitar por Documento) -->
                    <div id="customClausesBuilder" style="margin-top:1.4rem; background:rgba(4,10,24,0.78); border:1px solid rgba(125,211,252,0.28); border-radius:14px; padding:1.1rem;">
                        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:0.65rem;">
                            <div>
                                <div style="font-size:0.95rem; font-weight:800; color:#FFFFFF;">
                                    <i class="fas fa-sliders-h" style="color:#38BDF8;"></i> Personalizar Cláusulas de este Documento
                                </div>
                                <div style="font-size:0.78rem; color:#94A3B8; margin-top:2px;">
                                    Agrega cláusulas a medida o usa el botón <strong>"Omitir"</strong> en el visor derecho para quitar cláusulas. Solo aplica a este documento; la plantilla base no se altera.
                                </div>
                            </div>
                            <button type="button" onclick="addCustomClause()" style="background:rgba(16,185,129,0.16); color:#34D399; border:1px solid rgba(52,211,153,0.45); border-radius:10px; padding:0.48rem 0.9rem; font-size:0.82rem; font-weight:700; cursor:pointer;">
                                <i class="fas fa-plus"></i> Agregar Cláusula
                            </button>
                        </div>

                        <div id="excludedClausesSummary" style="display:none; background:rgba(245,158,11,0.1); border:1px solid rgba(251,191,36,0.35); border-radius:10px; padding:0.65rem 0.85rem; margin-bottom:0.75rem; font-size:0.8rem; color:#FEF3C7;"></div>

                        <div id="customClausesListContainer"></div>
                    </div>

                    <div class="wizard-actions">
                        <button type="button" class="btn-cta btn-secondary-vault" onclick="prevUniversalStep(2)">
                            <i class="fas fa-arrow-left"></i> Volver
                        </button>
                        <button type="button" class="btn-cta" onclick="nextUniversalStep(4)">
                            Siguiente: Revisar y Firmar <i class="fas fa-arrow-right"></i>
                        </button>
                    </div>
                </div>

                <!-- PASO 4: REVISIÓN Y DESPACHO -->
                <div id="step4" class="wizard-step">
                    <h2 id="step4Title">
                        Paso 4: Certificación y Emisión
                    </h2>
                    <p>
                        Elige el tipo de firma electrónica y confirma la emisión con custodia criptográfica QR.
                    </p>

                    <!-- Selector de Nivel de Certificación Legal (FES vs FEA) -->
                    <div style="background:rgba(4,10,24,0.75); border:1px solid rgba(186,230,253,0.24); border-radius:16px; padding:1.35rem; margin-bottom:1.5rem;">
                        <label style="display:block; font-size:1rem !important; font-weight:800 !important; color:#FFFFFF !important; margin-bottom:0.25rem;">
                            <i class="fas fa-shield-alt" style="color:#38BDF8;"></i> Nivel de Firma Electrónica (Ley N° 19.799)
                        </label>
                        <p style="font-size:0.86rem; color:#CBD5E1; margin-bottom:1rem;">
                            Selecciona cómo firmarán las partes desde su celular o computador:
                        </p>

                        <div style="display:grid; grid-template-columns:1fr; gap:0.9rem;">
                            <!-- Opción 1: FES -->
                            <label id="lblFirmaFES" style="border:2px solid #34D399; background:rgba(16,185,129,0.14); border-radius:14px; padding:1.1rem; cursor:pointer; display:flex; gap:12px; align-items:flex-start; transition:all 0.2s;">
                                <input type="radio" name="tipo_firma_choice" value="FES" checked onchange="onSignatureTypeChanged()" style="margin-top:4px; accent-color:#34D399; width:18px; height:18px;">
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
                                        Plena validez legal entre privados (Art. 1545 CC), sellado SHA-256 en Bóveda R2 y verificación QR inmediata.
                                    </p>
                                </div>
                            </label>

                            <!-- Opción 2: FEA Upgrade -->
                            <label id="lblFirmaFEA" style="border:2px solid rgba(148,163,184,0.32); background:rgba(7,17,38,0.85); border-radius:14px; padding:1.1rem; cursor:pointer; display:flex; gap:12px; align-items:flex-start; transition:all 0.2s;">
                                <input type="radio" name="tipo_firma_choice" value="FEA" onchange="onSignatureTypeChanged()" style="margin-top:4px; accent-color:#38BDF8; width:18px; height:18px;">
                                <div style="flex:1;">
                                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.3rem;">
                                        <span style="font-weight:800; font-size:0.98rem; color:#FFFFFF; display:flex; align-items:center; gap:6px;">
                                            <i class="fas fa-award" style="color:#38BDF8;"></i> Firma Electrónica Avanzada (FEA con ClaveÚnica)
                                        </span>
                                        <span style="background:rgba(56,189,248,0.22); color:#BAE6FD; font-size:0.76rem; font-weight:800; padding:3px 10px; border-radius:999px; border:1px solid rgba(56,189,248,0.45);" id="badgeFeaPrice">
                                            + $<?= number_format($precioUpgradeFea, 0, ',', '.') ?> CLP
                                        </span>
                                    </div>
                                    <div style="display:inline-block; background:rgba(245,158,11,0.2); color:#FDE68A; border:1px solid rgba(251,191,36,0.4); padding:2px 9px; border-radius:6px; font-size:0.74rem; font-weight:700; margin-bottom:0.4rem;">
                                        ★ RECOMENDADA PARA ARRIENDOS LEY N° 21.461 (DEVUÉLVEME MI CASA)
                                    </div>
                                    <p style="font-size:0.83rem; color:#E2E8F0; margin:0; line-height:1.45;">
                                        Máximo peso probatorio acreditado ante el Ministerio de Economía con autenticación oficial ClaveÚnica.
                                    </p>
                                </div>
                            </label>
                            <div id="redactarFeaPassportWarning" style="display:none; background:rgba(245,158,11,0.12); border:1px solid rgba(251,191,36,0.45); border-left:4px solid #F59E0B; border-radius:10px; padding:0.75rem 0.95rem; font-size:0.82rem; color:#FEF3C7; line-height:1.45;">
                                <i class="fas fa-passport" style="color:#FBBF24;"></i> <strong>Solo Firma Simple (FES) disponible:</strong> Uno o más firmantes ingresaron <strong>Pasaporte / Documento Extranjero</strong>. La Firma Electrónica Avanzada (FEA) exige Cédula de Identidad chilena y ClaveÚnica vigente.
                            </div>
                        </div>
                    </div>

                    <!-- Resumen de Inversión -->
                    <div style="background:rgba(4,10,24,0.88); border:1px solid rgba(186,230,253,0.28); border-radius:16px; padding:1.35rem; margin-bottom:1.5rem; font-size:0.92rem;">
                        <div style="display:flex; justify-content:space-between; margin-bottom:0.65rem; color:#E2E8F0;">
                            <span><strong style="color:#FFFFFF;">Documento:</strong> <?= htmlspecialchars($tpl['nombre']) ?></span>
                            <strong id="summaryRedactarBasePrice" style="color:#FFFFFF;">$<?= number_format($tpl['precio_base'], 0, ',', '.') ?> CLP</strong>
                        </div>
                        <div id="summaryRedactarExtraSignersRow" style="display:none; justify-content:space-between; margin-bottom:0.65rem; color:#7DD3FC;">
                            <span id="summaryRedactarExtraLabel">Firmantes Adicionales (0 extras)</span>
                            <strong id="summaryRedactarExtraPrice">$0 CLP</strong>
                        </div>
                        <div id="summaryRedactarFeaRow" style="display:none; justify-content:space-between; margin-bottom:0.65rem; color:#BAE6FD;">
                            <span>Suplemento Firma Electrónica Avanzada (FEA Ley 19.799)</span>
                            <strong id="summaryRedactarFeaPrice">+$0 CLP</strong>
                        </div>
                        <div style="display:flex; justify-content:space-between; margin-bottom:0.65rem; color:#CBD5E1;">
                            <span>Custodia Cifrada en Bóveda Cloudflare R2</span>
                            <strong style="color:#34D399;">INCLUIDA</strong>
                        </div>
                        <div style="border-top:1px solid rgba(255,255,255,0.16); padding-top:0.85rem; display:flex; justify-content:space-between; font-family:var(--font-display); font-size:1.35rem; font-weight:800; color:#FFFFFF;">
                            <span>Total a Pagar:</span>
                            <span id="summaryRedactarTotalPrice" style="color:#7DD3FC;">$<?= number_format($tpl['precio_base'], 0, ',', '.') ?> CLP</span>
                        </div>
                    </div>

                    <!-- Selector DTE: Boleta vs Factura Electrónica -->
                    <div style="background:rgba(4,10,24,0.75); border:1px solid rgba(186,230,253,0.24); border-radius:16px; padding:1.35rem; margin-bottom:1.5rem;">
                        <label style="display:block; font-size:0.95rem !important; font-weight:800 !important; color:#FFFFFF !important; margin-bottom:0.85rem;">
                            <i class="fas fa-file-invoice-dollar" style="color:#34D399;"></i> Documento Tributario (SII):
                        </label>
                        <div style="display:grid; grid-template-columns:1fr 1fr; gap:0.85rem; margin-bottom:0.85rem;">
                            <label style="border:2px solid #34D399; background:rgba(16,185,129,0.14); border-radius:12px; padding:0.9rem; cursor:pointer; display:flex; align-items:center; gap:10px;" id="labelDocBoleta">
                                <input type="radio" name="retail_billing_type" value="boleta" checked style="accent-color:#34D399; width:17px; height:17px;" onchange="updateBillingDocUI()">
                                <div>
                                    <div style="font-weight:800; color:#FFFFFF; font-size:0.92rem;">Comprobante / Voucher SII</div>
                                    <div style="font-size:0.76rem; color:#CBD5E1;">Persona natural (Válido como Boleta — Res. Ex. 176/2020)</div>
                                </div>
                            </label>
                            <label style="border:2px solid rgba(148,163,184,0.32); background:rgba(7,17,38,0.85); border-radius:12px; padding:0.9rem; cursor:pointer; display:flex; align-items:center; gap:10px;" id="labelDocFactura">
                                <input type="radio" name="retail_billing_type" value="factura" style="accent-color:#38BDF8; width:17px; height:17px;" onchange="updateBillingDocUI()">
                                <div>
                                    <div style="font-weight:800; color:#FFFFFF; font-size:0.92rem;">Factura Electrónica (DTE 33)</div>
                                    <div style="font-size:0.76rem; color:#CBD5E1;">Empresa / RUT comercial (IVA Crédito Fiscal)</div>
                                </div>
                            </label>
                        </div>

                        <div id="wrapBillingFacturaFields" style="display:none; background:rgba(7,17,38,0.9); border:1px solid rgba(125,211,252,0.3); border-radius:12px; padding:1.1rem;">
                            <div style="font-size:0.85rem; font-weight:800; color:#7DD3FC; margin-bottom:0.75rem;">
                                <i class="fas fa-building"></i> Datos Tributarios de Facturación
                            </div>
                            <div style="background:rgba(245,158,11,0.12); border:1px solid rgba(251,191,36,0.45); border-left:4px solid #F59E0B; border-radius:8px; padding:0.7rem 0.9rem; margin-bottom:0.9rem; font-size:0.8rem; color:#FEF3C7; line-height:1.45;">
                                <i class="fas fa-calendar-alt" style="color:#FBBF24;"></i> <strong>Política de Cierre Tributario:</strong> Todas las compras con solicitud de Factura Electrónica (DTE 33) realizadas desde el <strong>día 27 de cada mes</strong> serán emitidas con fecha del <strong>mes siguiente</strong>.
                            </div>
                            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:0.8rem;">
                                <div>
                                    <label>RUT Empresa *</label>
                                    <input type="text" id="billing_rut" class="form-control" placeholder="76.123.456-7">
                                </div>
                                <div>
                                    <label>Razón Social *</label>
                                    <input type="text" id="billing_razon_social" class="form-control" placeholder="Empresa SpA">
                                </div>
                                <div>
                                    <label>Giro Comercial *</label>
                                    <input type="text" id="billing_giro" class="form-control" placeholder="Servicios Tecnológicos">
                                </div>
                                <div>
                                    <label>Dirección Tributaria *</label>
                                    <input type="text" id="billing_direccion" class="form-control" placeholder="Av. Providencia 1234, Of. 501">
                                </div>
                                <div>
                                    <label>Comuna *</label>
                                    <input type="text" id="billing_comuna" class="form-control" placeholder="Providencia">
                                </div>
                                <div>
                                    <label>Ciudad *</label>
                                    <input type="text" id="billing_ciudad" class="form-control" placeholder="Santiago">
                                </div>
                                <div>
                                    <label>Correo para Facturación *</label>
                                    <input type="email" id="billing_email" class="form-control" placeholder="facturas@empresa.cl">
                                </div>
                            </div>
                        </div>
                    </div>

                    <?php if (!$mpRetailActive && !$khipuRetailActive): ?>
                        <div style="background:rgba(245,158,11,0.16); border:1px solid rgba(251,191,36,0.45); border-radius:14px; padding:1.25rem; margin-bottom:1.5rem; text-align:center;">
                            <div style="color:#FDE68A; font-weight:800; margin-bottom:4px;">
                                <i class="fas fa-exclamation-triangle"></i> Pasarelas de Pago en Mantención
                            </div>
                            <p style="color:#FEF3C7; font-size:0.86rem; margin:0;">
                                Contáctanos a soporte@sinnotario.cl para asistirte de inmediato.
                            </p>
                        </div>
                    <?php else: ?>
                    <div style="background:rgba(4,10,24,0.75); border:1px solid rgba(186,230,253,0.24); border-radius:16px; padding:1.35rem; margin-bottom:1.5rem;">
                        <label style="display:block; font-size:0.95rem !important; font-weight:800 !important; color:#FFFFFF !important; margin-bottom:0.85rem;">
                            <i class="fas fa-credit-card" style="color:#38BDF8;"></i> Medio de Pago Seguro:
                        </label>
                        <div style="display:grid; grid-template-columns:<?php echo ($mpRetailActive && $khipuRetailActive) ? '1fr 1fr' : '1fr'; ?>; gap:0.85rem;">
                            <?php if ($mpRetailActive): ?>
                            <label style="border:2px solid <?php echo ($defaultRetailGateway === 'MERCADO_PAGO') ? '#38BDF8' : 'rgba(148,163,184,0.32)'; ?>; background:<?php echo ($defaultRetailGateway === 'MERCADO_PAGO') ? 'rgba(56,189,248,0.16)' : 'rgba(7,17,38,0.85)'; ?>; border-radius:12px; padding:0.9rem; cursor:pointer; display:flex; align-items:center; gap:10px;" id="labelRetailMP">
                                <input type="radio" name="retail_gateway" value="MERCADO_PAGO" <?php echo ($defaultRetailGateway === 'MERCADO_PAGO') ? 'checked' : ''; ?> style="accent-color:#38BDF8; width:17px; height:17px;" onchange="updateRetailGatewayUI()">
                                <div>
                                    <div style="font-weight:800; color:#FFFFFF; font-size:0.92rem;">Mercado Pago</div>
                                    <div style="font-size:0.76rem; color:#CBD5E1;">Tarjetas Crédito / Redcompra</div>
                                </div>
                            </label>
                            <?php endif; ?>

                            <?php if ($khipuRetailActive): ?>
                            <label style="border:2px solid <?php echo ($defaultRetailGateway === 'KHIPU') ? '#818CF8' : 'rgba(148,163,184,0.32)'; ?>; background:<?php echo ($defaultRetailGateway === 'KHIPU') ? 'rgba(129,140,248,0.16)' : 'rgba(7,17,38,0.85)'; ?>; border-radius:12px; padding:0.9rem; cursor:pointer; display:flex; align-items:center; gap:10px;" id="labelRetailKhipu">
                                <input type="radio" name="retail_gateway" value="KHIPU" <?php echo ($defaultRetailGateway === 'KHIPU') ? 'checked' : ''; ?> style="accent-color:#818CF8; width:17px; height:17px;" onchange="updateRetailGatewayUI()">
                                <div>
                                    <div style="font-weight:800; color:#FFFFFF; font-size:0.92rem;">Khipu</div>
                                    <div style="font-size:0.76rem; color:#CBD5E1;">Transferencia Bancaria</div>
                                </div>
                            </label>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <div style="margin-bottom:1.5rem;">
                        <label style="display:flex; align-items:flex-start; gap:0.65rem; font-size:0.88rem !important; font-weight:500 !important; color:#E2E8F0 !important; cursor:pointer;">
                            <input type="checkbox" id="chk_terminos" checked style="margin-top:3px; width:18px; height:18px; accent-color:#38BDF8;">
                            <span>Declaro que los antecedentes ingresados son fidedignos y acepto celebrar este instrumento privado con validez jurídica bajo la Ley N° 19.799.</span>
                        </label>
                    </div>

                    <!-- SOL-0499: Banner de recuperación automática al volver atrás desde pasarela (bfcache) -->
                    <div id="redactarCheckoutRecoveryBanner" style="display:none; background:rgba(15,23,42,0.92); border:1.5px solid rgba(56,189,248,0.55); border-left:4px solid #38BDF8; border-radius:14px; padding:1.05rem 1.2rem; margin-bottom:1.25rem; box-shadow:0 8px 24px rgba(0,0,0,0.35);">
                        <div style="display:flex; align-items:flex-start; gap:0.85rem;">
                            <div style="width:36px; height:36px; border-radius:10px; background:rgba(56,189,248,0.16); border:1px solid rgba(56,189,248,0.4); display:flex; align-items:center; justify-content:center; color:#38BDF8; flex-shrink:0; margin-top:2px;">
                                <i class="fas fa-shield-alt"></i>
                            </div>
                            <div style="flex:1; font-size:0.86rem; color:#E2E8F0; line-height:1.5;">
                                <div style="font-weight:800; color:#FFFFFF; font-size:0.93rem; margin-bottom:3px;">
                                    ¿No se completó el pago en la pasarela? Tus datos están resguardados
                                </div>
                                <div>
                                    Tu borrador criptográfico (<strong id="redactarRecoveryFolio" style="color:#34D399; font-family:monospace;">SN-PENDIENTE</strong>) ya quedó guardado y no perdiste tu redacción. Puedes ajustar tu opción de <strong>Comprobante / Factura</strong> o presionar <strong>Reintentar Pago Seguro</strong> para continuar sin duplicar el documento.
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="wizard-actions">
                        <button type="button" class="btn-cta btn-secondary-vault" onclick="prevUniversalStep(3)">
                            <i class="fas fa-arrow-left"></i> Volver
                        </button>
                        <button type="button" id="btnEmitirUniversal" class="btn-cta" onclick="emitirUniversalFinal()">
                            <i class="fas fa-shield-alt"></i> Emitir Documento y Firmar <i class="fas fa-arrow-right"></i>
                        </button>
                    </div>
                </div>

            </form>
        </div>

        <!-- Previsualizador Derecha (Visor del Documento en Tiempo Real) -->
        <div class="preview-pane">
            <div class="preview-header">
                <h3>
                    <span class="sn-live-dot"></span>
                    Visor del Documento en Vivo
                </h3>
                <div class="sn-preview-controls">
                    <button type="button" class="sn-zoom-btn" onclick="window.__snZoom(-0.06)" title="Reducir texto">A-</button>
                    <button type="button" class="sn-zoom-btn" onclick="window.__snZoom(0.06)" title="Aumentar texto">A+</button>
                    <span class="sn-pill-sky" style="font-size:10px; padding:0.22rem 0.65rem;">
                        BORRADOR EN TIEMPO REAL
                    </span>
                </div>
            </div>
            
            <div class="sn-paper-stage">
                <div class="preview-body" id="universalDocPreview">
                    <div class="watermark">SINNOTARIO</div>

                    <div class="preview-doc-title" id="pv_titulo_documento"><?= htmlspecialchars($tpl['nombre']) ?></div>
                    <div class="preview-doc-subtitle" id="pv_subtitulo_legal"><?= htmlspecialchars($tpl['alerta_legal']) ?></div>

                    <div id="pv_dynamic_body_content">
                        <!-- Contenido dinámico del contrato renderizado letra por letra -->
                    </div>

                    <div id="pv_signers_block" style="margin-top: 2.2rem; border-top: 1px dashed #CBD5E1; padding-top: 1.15rem; display: flex; justify-content: space-around; gap: 1rem; text-align: center; font-size: 0.78rem; color: #475569;">
                        <div>
                            <div style="border: 1px solid #CBD5E1; border-radius: 6px; padding: 0.55rem 1rem; background: #F8FAFC; color:#0F172A; font-weight:600;">[Sello de Firma Electrónica]</div>
                            <div style="margin-top: 0.35rem; font-weight: 700; color:#0F172A;" id="pv_sign_parte_a">Juan Andrés Pérez González</div>
                        </div>
                        <div id="pv_sign_parte_b_wrap">
                            <div style="border: 1px solid #CBD5E1; border-radius: 6px; padding: 0.55rem 1rem; background: #F8FAFC; color:#0F172A; font-weight:600;">[Sello de Firma Electrónica]</div>
                            <div style="margin-top: 0.35rem; font-weight: 700; color:#0F172A;" id="pv_sign_parte_b">María José Valenzuela</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

    </main>

    <script>
        window.__snDocScale = 0.88;
        window.__snZoom = function(delta) {
            window.__snDocScale = Math.min(1.18, Math.max(0.74, (window.__snDocScale || 0.88) + delta));
            var pv = document.getElementById('universalDocPreview');
            if (pv) pv.style.fontSize = window.__snDocScale + 'rem';
        };
    </script>

    <!-- Scripts Universal Wizard -->
    <script src="assets/js/app.js?v=20261107_1"></script>
    <script>
        // Funciones auxiliares seguras locales
        function escapeHtml(text) {
            if (!text) return '';
            return text.toString()
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }

        const PRECIO_BASE_REDACTAR = <?= (int)$tpl['precio_base'] ?>;
        const PRECIO_FIRMA_EXTRA_REDACTAR = <?= (int)$precioFirmaExtraRedactar ?>;
        const PRECIO_UPGRADE_FEA_REDACTAR = <?= (int)$precioUpgradeFea ?>;
        let redactarExtraSigners = [];

                // Funciones defensivas para evitar excepciones al manipular el DOM
        function setSafeText(id, text) {
            const el = document.getElementById(id);
            if (el) el.innerText = text;
        }
        function setSafeVal(id, val) {
            const el = document.getElementById(id);
            if (el) el.value = val;
        }

        const USER_COMPANY_PREFILL = {
            razon_social: <?= json_encode($prefillCompNombre) ?>,
            rut: <?= json_encode($prefillCompRut) ?>
        };

        function toggleParteARepresentante() {
            const chk = document.getElementById('f_parte_a_es_rep');
            const wrap = document.getElementById('parteARepFields');
            if (wrap) {
                wrap.style.display = (chk && chk.checked) ? 'block' : 'none';
            }
            if (chk && chk.checked && USER_COMPANY_PREFILL.razon_social) {
                const empNomA = document.getElementById('f_parte_a_empresa_nombre');
                const empRutA = document.getElementById('f_parte_a_empresa_rut');
                if (empNomA && !empNomA.value.trim()) empNomA.value = USER_COMPANY_PREFILL.razon_social;
                if (empRutA && !empRutA.value.trim() && USER_COMPANY_PREFILL.rut) empRutA.value = USER_COMPANY_PREFILL.rut;
            }
            updateUniversalPreview();
        }

        function toggleParteBRepresentante() {
            const chk = document.getElementById('f_parte_b_es_rep');
            const wrap = document.getElementById('parteBRepFields');
            if (wrap) {
                wrap.style.display = (chk && chk.checked) ? 'block' : 'none';
            }
            updateUniversalPreview();
        }

        function changeParteADocType() {
            const sel = document.getElementById('f_parte_a_tipo_doc');
            const lbl = document.getElementById('lbl_parte_a_rut');
            const input = document.getElementById('f_parte_a_rut');
            const wrapPais = document.getElementById('parte_a_pais_wrap');

            if (sel && sel.value === 'PASAPORTE') {
                if (lbl) lbl.innerText = 'N° de Pasaporte Extranjero *';
                if (input) {
                    input.placeholder = 'Ej: P12345678';
                    input.classList.remove('rut-valid', 'rut-invalid');
                }
                if (wrapPais) wrapPais.style.display = 'block';
            } else {
                if (lbl) lbl.innerText = 'RUT *';
                if (input) input.placeholder = '12.345.678-5';
                if (wrapPais) wrapPais.style.display = 'none';
            }
            updateUniversalPreview();
        }

        function changeParteBDocType() {
            const sel = document.getElementById('f_parte_b_tipo_doc');
            const lbl = document.getElementById('lbl_parte_b_rut');
            const input = document.getElementById('f_parte_b_rut');
            const wrapPais = document.getElementById('parte_b_pais_wrap');

            if (sel && sel.value === 'PASAPORTE') {
                if (lbl) lbl.innerText = 'N° de Pasaporte Extranjero *';
                if (input) {
                    input.placeholder = 'Ej: P87654321';
                    input.classList.remove('rut-valid', 'rut-invalid');
                }
                if (wrapPais) wrapPais.style.display = 'block';
            } else {
                if (lbl) lbl.innerText = 'RUT de la Contraparte *';
                if (input) input.placeholder = '15.444.555-6';
                if (wrapPais) wrapPais.style.display = 'none';
            }
            updateUniversalPreview();
        }

        function addRedactarExtraSigner() {
            const id = 'extra_sig_' + Date.now();
            const idx = redactarExtraSigners.length + 3;
            redactarExtraSigners.push({ id });

            const container = document.getElementById('redactarExtraSignersList');
            const div = document.createElement('div');
            div.id = id;
            div.className = 'signer-box';
            div.style.cssText = 'background:#F8FAFC; border:1px solid #CBD5E1; border-radius:8px; padding:1rem; margin-top:0.85rem;';
            div.innerHTML = `
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.6rem;">
                    <span class="badge" style="background:#FEF3C7; color:#B45309; font-size:0.75rem; font-weight:700;">Firmante Adicional ${redactarExtraSigners.length}</span>
                    <button type="button" style="background:none; border:none; color:#DC2626; cursor:pointer; font-weight:700; font-size:0.78rem;" onclick="removeRedactarExtraSigner('${id}')">
                        <i class="fas fa-trash"></i> Eliminar
                    </button>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label>Tipo de Documento *</label>
                        <select class="form-control extra-sig-tipo" onchange="changeExtraSignerDocType('${id}')">
                            <option value="RUT" selected>Cédula de Identidad / RUT (Chile)</option>
                            <option value="PASAPORTE">Pasaporte Extranjero / Documento Internacional</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="extra-sig-lbl-id">N° Identificación / RUT *</label>
                        <input type="text" class="form-control extra-sig-rut" placeholder="Ej: 11.222.333-4">
                    </div>
                    <div class="form-group extra-sig-pais-wrap" style="display:none;">
                        <label>País Emisor *</label>
                        <input type="text" class="form-control extra-sig-pais" placeholder="Ej: Colombia, España" value="Chile">
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label>Nombre Completo *</label>
                        <input type="text" class="form-control extra-sig-nombre" placeholder="Nombre del compareciente">
                    </div>
                    <div class="form-group">
                        <label>Rol en el Contrato *</label>
                        <input type="text" class="form-control extra-sig-rol" placeholder="Ej: Aval y Codeudor Solidario, Testigo, Socio" value="Aval Solidario">
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label>Correo Electrónico *</label>
                        <input type="email" class="form-control extra-sig-email" placeholder="correo@ejemplo.cl">
                    </div>
                    <div class="form-group">
                        <label>WhatsApp *</label>
                        <input type="tel" class="form-control extra-sig-tel" placeholder="+56 9 1111 2222">
                    </div>
                </div>
            `;
            container.appendChild(div);
            updateRedactarPricing();

            // Vincular auto-cleaner y validación de RUT en la fila extra
            if (typeof window.enableExampleClearOnFocus === 'function') {
                window.enableExampleClearOnFocus(div);
            }
            const extraRutInput = div.querySelector('.extra-sig-rut');
            if (extraRutInput && typeof RutHelper !== 'undefined') {
                let errEl = div.querySelector('.rut-error-text');
                if (!errEl && extraRutInput.parentElement) {
                    errEl = document.createElement('div');
                    errEl.className = 'rut-error-text';
                    errEl.style.cssText = 'color:#DC2626; font-size:0.75rem; font-weight:600; margin-top:0.35rem; display:none; padding:4px 8px; background:#FEF2F2; border-left:3px solid #DC2626; border-radius:4px;';
                    extraRutInput.parentElement.appendChild(errEl);
                }
                RutHelper.attachToInput(extraRutInput, errEl);
            }
        }

        function removeRedactarExtraSigner(id) {
            const el = document.getElementById(id);
            if (el) el.remove();
            redactarExtraSigners = redactarExtraSigners.filter(s => s.id !== id);
            updateRedactarPricing();
            if (typeof invalidateRedactarPendingDraft === 'function') {
                invalidateRedactarPendingDraft();
            }
        }

        function changeExtraSignerDocType(id) {
            const box = document.getElementById(id);
            if (!box) return;
            const sel = box.querySelector('.extra-sig-tipo');
            const lbl = box.querySelector('.extra-sig-lbl-id');
            const input = box.querySelector('.extra-sig-rut');
            const wrapPais = box.querySelector('.extra-sig-pais-wrap');

            if (sel && sel.value === 'PASAPORTE') {
                if (lbl) lbl.innerText = 'N° de Pasaporte Extranjero *';
                if (input) {
                    input.placeholder = 'Ej: P12345678';
                    input.classList.remove('rut-valid', 'rut-invalid');
                }
                if (wrapPais) wrapPais.style.display = 'block';
            } else {
                if (lbl) lbl.innerText = 'RUT *';
                if (input) input.placeholder = '11.222.333-4';
                if (wrapPais) wrapPais.style.display = 'none';
            }
        }

        function onSignatureTypeChanged() {
            const isFea = document.querySelector('input[name="tipo_firma_choice"]:checked')?.value === 'FEA';
            const lblFes = document.getElementById('lblFirmaFES');
            const lblFea = document.getElementById('lblFirmaFEA');

            if (lblFes && lblFea) {
                if (isFea) {
                    lblFea.style.borderColor = '#38BDF8';
                    lblFea.style.background = 'rgba(56, 189, 248, 0.16)';
                    lblFes.style.borderColor = 'rgba(148, 163, 184, 0.32)';
                    lblFes.style.background = 'rgba(7, 17, 38, 0.85)';
                } else {
                    lblFes.style.borderColor = '#34D399';
                    lblFes.style.background = 'rgba(16, 185, 129, 0.14)';
                    lblFea.style.borderColor = 'rgba(148, 163, 184, 0.32)';
                    lblFea.style.background = 'rgba(7, 17, 38, 0.85)';
                }
            }

            updateRedactarPricing();
            if (typeof invalidateRedactarPendingDraft === 'function') {
                invalidateRedactarPendingDraft();
            }
        }

        function updateRedactarPricing() {
            const extraCount = redactarExtraSigners.length;
            const extraCost = extraCount * PRECIO_FIRMA_EXTRA_REDACTAR;
            const isFea = document.querySelector('input[name="tipo_firma_choice"]:checked')?.value === 'FEA';
            const feaCost = isFea ? PRECIO_UPGRADE_FEA_REDACTAR : 0;
            const total = PRECIO_BASE_REDACTAR + extraCost + feaCost;

            const extraRow = document.getElementById('summaryRedactarExtraSignersRow');
            const extraLbl = document.getElementById('summaryRedactarExtraLabel');
            const extraPr = document.getElementById('summaryRedactarExtraPrice');
            const feaRow = document.getElementById('summaryRedactarFeaRow');
            const feaPr = document.getElementById('summaryRedactarFeaPrice');
            const totalPr = document.getElementById('summaryRedactarTotalPrice');

            if (extraRow && extraCount > 0) {
                extraRow.style.display = 'flex';
                if (extraLbl) extraLbl.innerText = `Firmantes Adicionales (${extraCount} extra${extraCount > 1 ? 's' : ''})`;
                if (extraPr) extraPr.innerText = `$${extraCost.toLocaleString('es-CL')} CLP`;
            } else if (extraRow) {
                extraRow.style.display = 'none';
            }

            if (feaRow) {
                if (isFea) {
                    feaRow.style.display = 'flex';
                    if (feaPr) feaPr.innerText = `+$${feaCost.toLocaleString('es-CL')} CLP`;
                } else {
                    feaRow.style.display = 'none';
                }
            }

            if (totalPr) totalPr.innerText = `$${total.toLocaleString('es-CL')} CLP`;
        }

        const CURRENT_TEMPLATE = <?= json_encode($tpl, JSON_UNESCAPED_UNICODE) ?>;
        let currentStep = 1;
        const isUnipersonal = ['declaracion-jurada-residencia', 'declaracion-jurada-ingresos-informales', 'salvoconducto-mudanza'].includes(CURRENT_TEMPLATE.slug);

        function syncRedactarPassportFeaConstraint() {
            const rFea = document.querySelector('input[name="tipo_firma_choice"][value="FEA"]');
            const rFes = document.querySelector('input[name="tipo_firma_choice"][value="FES"]');
            const lblFea = document.getElementById('lblFirmaFEA');
            const warnBox = document.getElementById('redactarFeaPassportWarning');
            if (!rFea || !rFes) return false;

            let hasPassport = false;
            const tipoA = document.getElementById('f_parte_a_tipo_doc')?.value;
            if (tipoA === 'PASAPORTE') hasPassport = true;

            const isActuallyUnipersonal = (typeof isUnipersonal !== 'undefined' && isUnipersonal) || (
                typeof CURRENT_TEMPLATE !== 'undefined' && CURRENT_TEMPLATE?.slug === 'autorizacion-domicilio-tributario-sii' && document.getElementById('f_sii_modalidad')?.value === 'opcion_c'
            );
            if (!isActuallyUnipersonal && document.getElementById('f_parte_b_tipo_doc')?.value === 'PASAPORTE') {
                hasPassport = true;
            }
            document.querySelectorAll('#redactarExtraSignersList .extra-sig-tipo').forEach(el => {
                if (el.value === 'PASAPORTE') hasPassport = true;
            });

            if (hasPassport) {
                rFea.disabled = true;
                if (rFea.checked) {
                    rFea.checked = false;
                    rFes.checked = true;
                }
                if (lblFea) {
                    lblFea.style.opacity = '0.45';
                    lblFea.style.cursor = 'not-allowed';
                }
                if (warnBox) warnBox.style.display = 'block';
                onSignatureTypeChanged();
            } else {
                rFea.disabled = false;
                if (lblFea) {
                    lblFea.style.opacity = '1';
                    lblFea.style.cursor = 'pointer';
                }
                if (warnBox) warnBox.style.display = 'none';
            }
            return hasPassport;
        }

        function initUniversalWizard() {
            // Si la plantilla es de arriendo, premarcar FEA por defecto solo si no hay firmante con Pasaporte
            try {
                if (CURRENT_TEMPLATE.slug === 'contrato-arriendo-ley-21461' && !syncRedactarPassportFeaConstraint()) {
                    const rFea = document.querySelector('input[name="tipo_firma_choice"][value="FEA"]');
                    if (rFea && !rFea.disabled) {
                        rFea.checked = true;
                        onSignatureTypeChanged();
                    }
                }
            } catch (errFea) {
                console.warn('Advertencia en selector FEA inicial:', errFea);
            }
            document.getElementById('f_parte_a_tipo_doc')?.addEventListener('change', syncRedactarPassportFeaConstraint);
            document.getElementById('f_parte_b_tipo_doc')?.addEventListener('change', syncRedactarPassportFeaConstraint);
            document.getElementById('redactarExtraSignersList')?.addEventListener('change', syncRedactarPassportFeaConstraint);

            // Asegurar que el selector de variantes de plantilla en el Paso 1 se renderice de forma prioritaria
            try {
                renderStep1ModalidadSelector();
            } catch (errSel) {
                console.warn('Advertencia en renderStep1ModalidadSelector:', errSel);
            }

            try {
                setupTemplateFields();
            } catch (errTpl) {
                console.warn('Advertencia en setupTemplateFields:', errTpl);
            }

            // Rut validation setup defensivo
            const rutA = document.getElementById('f_parte_a_rut');
            const errA = document.getElementById('err_parte_a_rut');
            if (rutA && typeof RutHelper !== 'undefined') {
                RutHelper.attachToInput(rutA, errA);
            }

            const rutEmpA = document.getElementById('f_parte_a_empresa_rut');
            const errEmpA = document.getElementById('err_parte_a_empresa_rut');
            if (rutEmpA && typeof RutHelper !== 'undefined') {
                RutHelper.attachToInput(rutEmpA, errEmpA);
            }

            const rutB = document.getElementById('f_parte_b_rut');
            const errB = document.getElementById('err_parte_b_rut');
            if (rutB && typeof RutHelper !== 'undefined') {
                RutHelper.attachToInput(rutB, errB);
            }

            const rutEmpB = document.getElementById('f_parte_b_empresa_rut');
            const errEmpB = document.getElementById('err_parte_b_empresa_rut');
            if (rutEmpB && typeof RutHelper !== 'undefined') {
                RutHelper.attachToInput(rutEmpB, errEmpB);
            }

            const rutAval = document.getElementById('f_deuda_aval_rut');
            if (rutAval && typeof RutHelper !== 'undefined') {
                RutHelper.attachToInput(rutAval);
            }

            // Habilitar limpiador inteligente de valores de ejemplo al hacer foco
            if (typeof window.enableExampleClearOnFocus === 'function') {
                window.enableExampleClearOnFocus(document.getElementById('universalWizardForm') || document);
            }

            // Sincronizar estado inicial de representantes si vinieran marcados
            const chkA = document.getElementById('f_parte_a_es_rep');
            const wrapA = document.getElementById('parteARepFields');
            if (chkA && wrapA) wrapA.style.display = chkA.checked ? 'block' : 'none';

            const chkB = document.getElementById('f_parte_b_es_rep');
            const wrapB = document.getElementById('parteBRepFields');
            if (chkB && wrapB) wrapB.style.display = chkB.checked ? 'block' : 'none';

            // Pre-llenado automático con datos PERSONALES del Titular/Representante (sin activar empresa por defecto)
            <?php if ($currentUser): ?>
            const nomA = document.getElementById('f_parte_a_nombre');
            const emailA = document.getElementById('f_parte_a_email');
            const rutAEl = document.getElementById('f_parte_a_rut');
            const telAEl = document.getElementById('f_parte_a_telefono');
            const tipoDocAEl = document.getElementById('f_parte_a_tipo_doc');
            const userTipoDoc = <?= json_encode(strtoupper($currentUser['tipo_documento'] ?? 'RUT') === 'PASAPORTE' ? 'PASAPORTE' : 'RUT') ?>;
            if (tipoDocAEl && userTipoDoc === 'PASAPORTE') {
                tipoDocAEl.value = 'PASAPORTE';
                if (typeof changeParteADocType === 'function') changeParteADocType();
            }
            if (nomA && <?= json_encode($prefillPersonNombre !== '') ?>) nomA.value = <?= json_encode($prefillPersonNombre) ?>;
            if (emailA && <?= json_encode($prefillPersonEmail !== '') ?>) emailA.value = <?= json_encode($prefillPersonEmail) ?>;
            if (rutAEl && <?= json_encode($prefillPersonRut !== '') ?>) rutAEl.value = <?= json_encode($prefillPersonRut) ?>;
            if (telAEl && <?= json_encode($prefillPersonTel !== '') ?>) telAEl.value = <?= json_encode($prefillPersonTel) ?>;
            <?php endif; ?>

            bindUniversalPreviewSync();
            updateUniversalPreview();
        }

        function toggleFiniquitoFields() {
            const sel = document.getElementById('f_fini_modalidad');
            if (!sel) return;
            const val = sel.value;
            const wrapB = document.getElementById('wrap_fini_opcion_b');
            const wrapC = document.getElementById('wrap_fini_opcion_c');
            const help = document.getElementById('fini_modalidad_help');

            if (wrapB) wrapB.style.display = (val === 'opcion_b') ? 'block' : 'none';
            if (wrapC) wrapC.style.display = (val === 'opcion_c') ? 'block' : 'none';

            if (help) {
                if (val === 'opcion_a') {
                    help.innerText = 'Modelo estándar homologable ante la Dirección del Trabajo (portal Mi DT) con ClaveÚnica (6 cláusulas).';
                } else if (val === 'opcion_b') {
                    help.innerText = 'Modelo de blindaje patronal: incluye acreditación de cotizaciones (Ley Bustos N° 19.631) y declaración de no accidentes laborales (9 cláusulas).';
                } else if (val === 'opcion_c') {
                    help.innerText = 'Modelo transaccional extrajudicial (Art. 2446 Código Civil) con acápite formal de reserva de derechos según jurisprudencia de la Corte Suprema.';
                }
            }
            updateUniversalPreview();
        }

        function toggleTrabajoFields() {
            const sel = document.getElementById('f_trab_modalidad_jornada');
            if (!sel) return;
            const val = sel.value;
            const wrapC = document.getElementById('wrap_trab_opcion_c');
            const wrapD = document.getElementById('wrap_trab_opcion_d');
            const help = document.getElementById('trab_modalidad_help');

            if (wrapC) wrapC.style.display = (val === 'teletrabajo') ? 'block' : 'none';
            if (wrapD) wrapD.style.display = (val === 'a_trato') ? 'block' : 'none';

            if (help) {
                if (val === 'ordinaria') {
                    help.innerText = 'Jornada ordinaria semanal sujeta a control de asistencia y límite legal de la Ley N° 21.561 (40 Horas).';
                } else if (val === 'art22') {
                    help.innerText = 'Exclusión de limitación horaria conforme al Art. 22 inc. 2° del Código del Trabajo (sin fiscalización inmediata).';
                } else if (val === 'teletrabajo') {
                    help.innerText = 'Modalidad a distancia o híbrida conforme a la Ley N° 21.220 con asignación de costos y derecho a desconexión digital.';
                } else if (val === 'a_trato') {
                    help.innerText = 'Modelo oficial DT Contrato a Trato: remuneración por pieza/unidad producida, rendimiento mínimo semanal y pactos Art. 10 N° 7 CdT.';
                }
            }
            updateUniversalPreview();
        }

        function toggleTrabajoDuracion() {
            const sel = document.getElementById('f_trab_duracion_tipo');
            const wrapPF = document.getElementById('wrap_trab_plazo_fijo');
            if (!sel || !wrapPF) return;
            wrapPF.style.display = (sel.value === 'Plazo Fijo') ? 'block' : 'none';
            updateUniversalPreview();
        }

        function numeroALetrasClp(num) {
            const n = parseInt(num, 10);
            if (isNaN(n) || n <= 0) return 'cero pesos';
            const unidades = ['', 'un', 'dos', 'tres', 'cuatro', 'cinco', 'seis', 'siete', 'ocho', 'nueve'];
            const especiales = ['diez', 'once', 'doce', 'trece', 'catorce', 'quince', 'dieciséis', 'diecisiete', 'dieciocho', 'diecinueve'];
            const decenas = ['', '', 'veinte', 'treinta', 'cuarenta', 'cincuenta', 'sesenta', 'setenta', 'ochenta', 'noventa'];
            const centenas = ['', 'ciento', 'doscientos', 'trescientos', 'cuatrocientos', 'quinientos', 'seiscientos', 'setecientos', 'ochocientos', 'novecientos'];
            function convMenor1000(x) {
                if (x === 0) return '';
                if (x === 100) return 'cien';
                let res = '';
                const c = Math.floor(x / 100), rest = x % 100;
                if (c > 0) res += centenas[c] + (rest > 0 ? ' ' : '');
                if (rest >= 10 && rest <= 19) return res + especiales[rest - 10];
                const d = Math.floor(rest / 10), u = rest % 10;
                if (d === 2 && u > 0) return res + 'veinti' + unidades[u];
                if (d > 0) res += decenas[d] + (u > 0 ? ' y ' : '');
                if (u > 0) res += unidades[u];
                return res;
            }
            const millones = Math.floor(n / 1000000);
            const miles = Math.floor((n % 1000000) / 1000);
            const resto = n % 1000;
            let txt = '';
            if (millones > 0) txt += (millones === 1 ? 'un millón' : convMenor1000(millones) + ' millones');
            if (miles > 0) txt += (txt ? ' ' : '') + (miles === 1 ? 'mil' : convMenor1000(miles) + ' mil');
            if (resto > 0) txt += (txt ? ' ' : '') + convMenor1000(resto);
            return (txt.trim() || 'cero') + ' pesos';
        }

        function toggleServiciosFields() {
            const sel = document.getElementById('f_serv_modalidad');
            if (!sel) return;
            const val = sel.value;
            const wrapB = document.getElementById('wrap_serv_opcion_b');
            const wrapC = document.getElementById('wrap_serv_opcion_c');
            const help = document.getElementById('serv_modalidad_help');

            if (wrapB) wrapB.style.display = (val === 'opcion_b') ? 'block' : 'none';
            if (wrapC) wrapC.style.display = (val === 'opcion_c') ? 'block' : 'none';

            if (help) {
                if (val === 'opcion_a') {
                    help.innerText = 'Exclusión probatoria de relación laboral: plena autonomía técnica, libertad horaria, sin exclusividad ni subordinación (8 cláusulas).';
                } else if (val === 'opcion_b') {
                    help.innerText = 'Servicios por proyectos cerrados: pagos contra hitos aprobados, entregables, garantía técnica y soporte correctivo (7 cláusulas).';
                } else if (val === 'opcion_c') {
                    help.innerText = 'SLA Corporativo continuo: tiempos de respuesta calificados, penalizaciones por demora y sustitución de personal clave (9 cláusulas).';
                }
            }
            updateUniversalPreview();
        }

        function toggleDeudaFields() {
            const sel = document.getElementById('f_deuda_modalidad');
            if (!sel) return;
            const val = sel.value;
            const wrapB = document.getElementById('wrap_deuda_opcion_b');
            const wrapC = document.getElementById('wrap_deuda_opcion_c');
            const help = document.getElementById('deuda_modalidad_help');

            if (wrapB) wrapB.style.display = (val === 'opcion_b') ? 'block' : 'none';
            if (wrapC) wrapC.style.display = (val === 'opcion_c') ? 'block' : 'none';

            if (help) {
                if (val === 'opcion_a') {
                    help.innerText = 'Obligación pura y simple, aceleración ipso facto e intereses penales al máximo legal permitido (6 cláusulas).';
                } else if (val === 'opcion_b') {
                    help.innerText = 'Fianza, aval y codeuda solidaria: comparece un tercero obligado principal a todas las cuotas (8 cláusulas).';
                } else if (val === 'opcion_c') {
                    help.innerText = 'Transaccional extrajudicial previa a juicio: confesión judicial de deuda y pacto procesal Art. 434 N° 5 CPC (7 cláusulas).';
                }
            }
            updateUniversalPreview();
        }

        function toggleActaFields() {
            const sel = document.getElementById('f_acta_modalidad');
            if (!sel) return;
            const val = sel.value;
            const wrapB = document.getElementById('wrap_acta_opcion_b');
            const wrapC = document.getElementById('wrap_acta_opcion_c');
            const help = document.getElementById('acta_modalidad_help');

            if (wrapB) wrapB.style.display = (val === 'opcion_b') ? 'block' : 'none';
            if (wrapC) wrapC.style.display = (val === 'opcion_c') ? 'block' : 'none';

            if (help) {
                if (val === 'opcion_a') {
                    help.innerText = 'Acta definitiva: llaves, lecturas completas de medidores, inventario y conservación por recintos (6 secciones).';
                } else if (val === 'opcion_b') {
                    help.innerText = 'Recepción provisoria: inventario, lecturas y lista de observaciones menores con plazo de subsanación (5 secciones).';
                } else if (val === 'opcion_c') {
                    help.innerText = 'Desocupación final y restitución: constata estado de salida, descuentos y saldo líquido de garantía a restituir (5 secciones).';
                }
            }
            updateUniversalPreview();
        }

        function toggleSiiFields() {
            const sel = document.getElementById('f_sii_modalidad');
            if (!sel) return;
            const val = sel.value;
            const wrapB = document.getElementById('wrap_sii_opcion_b');
            const wrapC = document.getElementById('wrap_sii_opcion_c');
            const help = document.getElementById('sii_modalidad_help');
            const parteBWrap = document.getElementById('parteBFieldsWrap');
            const signBWrap = document.getElementById('pv_sign_parte_b_wrap');

            if (wrapB) wrapB.style.display = (val === 'opcion_b') ? 'block' : 'none';
            if (wrapC) wrapC.style.display = (val === 'opcion_c') ? 'block' : 'none';

            // Si es Opción C (Declaración Unipersonal del propietario), ocultar Parte B en el formulario y firma
            if (val === 'opcion_c') {
                if (parteBWrap) parteBWrap.style.display = 'none';
                if (signBWrap) signBWrap.style.display = 'none';
                document.getElementById('lblStep1').innerText = 'Propietario';
                document.getElementById('lblStep2').innerText = 'Trámite SII';
                document.getElementById('step1Title').innerText = 'Paso 1: Datos del Propietario Declarante';
            } else {
                if (parteBWrap) parteBWrap.style.display = 'block';
                if (signBWrap) signBWrap.style.display = 'block';
                document.getElementById('lblStep1').innerText = 'Propietario';
                document.getElementById('lblStep2').innerText = 'Empresa';
                document.getElementById('step1Title').innerText = 'Paso 1: Datos del Propietario / Autorizante';
            }

            if (help) {
                if (val === 'opcion_a') {
                    help.innerText = 'Contrato bilateral de comodato precario gratuito conforme al Art. 2174 del Código Civil, aceptado por el SII (5 cláusulas).';
                } else if (val === 'opcion_b') {
                    help.innerText = 'Autorización de oficina virtual / Co-Work: acreditación de facultades de subarriendo o cesión de espacios (6 cláusulas).';
                } else if (val === 'opcion_c') {
                    help.innerText = 'Declaración jurada simple unipersonal del dueño bajo apercibimiento penal del Art. 210 CP para trámite directo en Mi SII (4 cláusulas).';
                }
            }
            updateUniversalPreview();
        }

        function toggleMudanzaFields() {
            const sel = document.getElementById('f_mud_modalidad');
            if (!sel) return;
            const val = sel.value;
            const wrapB = document.getElementById('wrap_mud_opcion_b');
            const wrapC = document.getElementById('wrap_mud_opcion_c');
            const help = document.getElementById('mud_modalidad_help');

            if (wrapB) wrapB.style.display = (val === 'opcion_b') ? 'block' : 'none';
            if (wrapC) wrapC.style.display = (val === 'opcion_c') ? 'block' : 'none';

            if (help) {
                if (val === 'opcion_a') {
                    help.innerText = 'Formato estándar Ley N° 20.227 con declaración de dominio o arriendo al día, datos de vehículo y chofer, sin impedimentos (5 cláusulas).';
                } else if (val === 'opcion_b') {
                    help.innerText = 'Traslado interregional de larga distancia con desglose de bultos mayores y artefactos electrónicos para controles de Carabineros/SAG (6 cláusulas).';
                } else if (val === 'opcion_c') {
                    help.innerText = 'Mudanza corporativa / empresarial: traslado de activos fijos, mobiliario, servidores y archivos entre sucursales (5 cláusulas).';
                }
            }
            updateUniversalPreview();
        }

        function togglePoderFields() {
            const sel = document.getElementById('f_poder_modalidad');
            if (!sel) return;
            const val = sel.value;
            const wrapB = document.getElementById('wrap_poder_opcion_b');
            const wrapC = document.getElementById('wrap_poder_opcion_c');
            const help = document.getElementById('poder_modalidad_help');

            if (wrapB) wrapB.style.display = (val === 'opcion_b') ? 'block' : 'none';
            if (wrapC) wrapC.style.display = (val === 'opcion_c') ? 'block' : 'none';

            if (help) {
                if (val === 'opcion_a') {
                    help.innerText = 'Mandato civil para gestiones administrativas cotidianas, cobro de vales vista menores, trámites municipales y encomiendas (5 cláusulas).';
                } else if (val === 'opcion_b') {
                    help.innerText = 'Poder especial para asambleas de copropietarios conforme a la Ley N° 21.442 de Copropiedad Inmobiliaria con voz y voto (4 cláusulas).';
                } else if (val === 'opcion_c') {
                    help.innerText = 'Mandato vehicular para trámites ante el Registro Civil, duplicados de padrón/placas y revisión técnica en PRT (5 cláusulas).';
                }
            }
            updateUniversalPreview();
        }

        function toggleDeclJuradaFields(slug) {
            const prefix = (slug === 'declaracion-jurada-residencia') ? 'f_res' : 'f_ing';
            const sel = document.getElementById(`${prefix}_modalidad`);
            if (!sel) return;
            const val = sel.value;
            const wrapB = document.getElementById(`wrap_${prefix}_opcion_b`);
            const wrapC = document.getElementById(`wrap_${prefix}_opcion_c`);
            const help = document.getElementById(`${prefix}_modalidad_help`);

            if (wrapB) wrapB.style.display = (val === 'opcion_b') ? 'block' : 'none';
            if (wrapC) wrapC.style.display = (val === 'opcion_c') ? 'block' : 'none';

            if (help) {
                if (val === 'opcion_a') {
                    help.innerText = 'Estándar Notarial con apercibimiento penal expreso del Art. 210 del Código Penal para trámites oficiales generales (4 cláusulas solemnes).';
                } else if (val === 'opcion_b') {
                    help.innerText = 'Acreditación socioeconómica / familiar para postulación a beneficios estatales (FUAS, gratuidad, Junji/Integra, subsidios) (5 cláusulas).';
                } else if (val === 'opcion_c') {
                    help.innerText = 'Acreditación independiente con respaldo de transferencias, depósitos y costos operacionales para bancos y arriendo (5 cláusulas).';
                }
            }
            updateUniversalPreview();
        }

        function renderStep1ModalidadSelector() {
            const wrap = document.getElementById('step1ModalidadSelectorWrap');
            if (!wrap) return;

            let html = '';

            switch (CURRENT_TEMPLATE.slug) {
                case 'contrato-individual-trabajo':
                    html = `
                        <div style="background:#F0FDF4; border:1px solid #BBF7D0; border-radius:8px; padding:1rem; box-shadow:0 1px 3px rgba(0,0,0,0.05);">
                            <label style="font-weight:700; color:#0F2A4A; font-size:0.95rem; display:flex; align-items:center; gap:0.5rem; margin-bottom:0.4rem;">
                                <i class="fas fa-briefcase" style="color:#059669;"></i> Modalidad del Contrato de Trabajo (Código del Trabajo) *
                            </label>
                            <p style="font-size:0.8rem; color:#475569; margin-bottom:0.6rem;">
                                Selecciona el régimen legal de jornada y modalidad laboral para estructurar las cláusulas del contrato:
                            </p>
                            <select id="f_trab_modalidad_jornada" class="form-control" onchange="toggleTrabajoFields()" style="font-weight:700; border-color:#059669; color:#0F2A4A; font-size:0.92rem;">
                                <option value="ordinaria" selected>Opción A: Jornada Ordinaria Ley 40 Horas (12 Cláusulas - Recomendado)</option>
                                <option value="art22">Opción B: Exento de Jornada Art. 22 Inciso 2° CdT (11 Cláusulas)</option>
                                <option value="teletrabajo">Opción C: Teletrabajo / Híbrido Ley N° 21.220 con Derecho a Desconexión (13 Cláusulas)</option>
                                <option value="a_trato">Opción D: Contrato a Trato (Por Pieza/Unidad — Modelo Oficial DT)</option>
                            </select>
                            <small class="form-text text-muted" id="trab_modalidad_help" style="display:block; margin-top:0.4rem; font-size:0.78rem;">Jornada ordinaria semanal sujeta a control de asistencia y límite legal de la Ley N° 21.561 (40 Horas).</small>
                        </div>
                    `;
                    break;
                case 'prestacion-servicios-honorarios':
                    html = `
                        <div style="background:#F0FDF4; border:1px solid #BBF7D0; border-radius:8px; padding:1rem; box-shadow:0 1px 3px rgba(0,0,0,0.05);">
                            <label style="font-weight:700; color:#0F2A4A; font-size:0.95rem; display:flex; align-items:center; gap:0.5rem; margin-bottom:0.4rem;">
                                <i class="fas fa-briefcase" style="color:#059669;"></i> Modalidad del Contrato de Servicios *
                            </label>
                            <p style="font-size:0.8rem; color:#475569; margin-bottom:0.6rem;">
                                Selecciona el enfoque contractual para ajustar la comparecencia y las cláusulas en la vista previa:
                            </p>
                            <select id="f_serv_modalidad" class="form-control" onchange="toggleServiciosFields()" style="font-weight:700; border-color:#059669; color:#0F2A4A; font-size:0.92rem;">
                                <option value="opcion_a" selected>Opción A: Civil Profesional con Blindaje Anti-Laboralidad (8 Cláusulas - Recomendado)</option>
                                <option value="opcion_b">Opción B: Por Hito / Proyecto Cerrado (7 Cláusulas)</option>
                                <option value="opcion_c">Opción C: SLA Corporativo / Servicios Continuos con Penalizaciones (9 Cláusulas)</option>
                            </select>
                            <small class="form-text text-muted" id="serv_modalidad_help" style="display:block; margin-top:0.4rem; font-size:0.78rem;">Exclusión probatoria de relación laboral: autonomía técnica, libertad de horarios y sin subordinación.</small>
                        </div>
                    `;
                    break;

                case 'finiquito-laboral-mutuo-acuerdo':
                    html = `
                        <div style="background:#EFF6FF; border:1px solid #BFDBFE; border-radius:8px; padding:1rem; box-shadow:0 1px 3px rgba(0,0,0,0.05);">
                            <label style="font-weight:700; color:#0F2A4A; font-size:0.95rem; display:flex; align-items:center; gap:0.5rem; margin-bottom:0.4rem;">
                                <i class="fas fa-file-contract" style="color:#2563EB;"></i> Modalidad del Finiquito Laboral *
                            </label>
                            <p style="font-size:0.8rem; color:#475569; margin-bottom:0.6rem;">
                                Selecciona el formato legal para la liquidación y ratificación ante ministro de fe:
                            </p>
                            <select id="f_fini_modalidad" class="form-control" onchange="toggleFiniquitoFields()" style="font-weight:700; border-color:#2563EB; color:#0F2A4A; font-size:0.92rem;">
                                <option value="opcion_a" selected>Opción 1: Estándar Dirección del Trabajo (Portal Mi DT - 6 Cláusulas - Recomendado)</option>
                                <option value="opcion_b">Opción 2: Blindaje Corporativo Patronal con Ley Bustos (9 Cláusulas)</option>
                                <option value="opcion_c">Opción 3: Transaccional Extrajudicial con Reserva de Derechos (8 Cláusulas)</option>
                            </select>
                            <small class="form-text text-muted" id="fini_modalidad_help" style="display:block; margin-top:0.4rem; font-size:0.78rem;">Modelo homologado por la Dirección del Trabajo para ratificación electrónica con ClaveÚnica.</small>
                        </div>
                    `;
                    break;

                case 'reconocimiento-deuda-pagare-privado':
                    html = `
                        <div style="background:#FEFCE8; border:1px solid #FEF08A; border-radius:8px; padding:1rem; box-shadow:0 1px 3px rgba(0,0,0,0.05);">
                            <label style="font-weight:700; color:#0F2A4A; font-size:0.95rem; display:flex; align-items:center; gap:0.5rem; margin-bottom:0.4rem;">
                                <i class="fas fa-coins" style="color:#D97706;"></i> Modalidad de Reconocimiento de Deuda *
                            </label>
                            <p style="font-size:0.8rem; color:#475569; margin-bottom:0.6rem;">
                                Selecciona el amparo legal de cobro y garantías asociadas (Ley N° 18.010):
                            </p>
                            <select id="f_deuda_modalidad" class="form-control" onchange="toggleDeudaFields()" style="font-weight:700; border-color:#D97706; color:#0F2A4A; font-size:0.92rem;">
                                <option value="opcion_a" selected>Opción A: Notarial Bancario con Cláusula de Aceleración y Pagaré (6 Cláusulas - Recomendado)</option>
                                <option value="opcion_b">Opción B: Con Codeudor Solidario / Fiador y Aval (8 Cláusulas)</option>
                                <option value="opcion_c">Opción C: Transaccional Judicial / Pre-Demanda con Confesión de Deuda Art. 434 CPC (7 Cláusulas)</option>
                            </select>
                            <small class="form-text text-muted" id="deuda_modalidad_help" style="display:block; margin-top:0.4rem; font-size:0.78rem;">Reconocimiento puro y simple con exigibilidad inmediata y pagaré en garantía ante simple retardo.</small>
                        </div>
                    `;
                    break;

                case 'acta-entrega-llaves-e-inventario':
                    html = `
                        <div style="background:#EFF6FF; border:1px solid #BFDBFE; border-radius:8px; padding:1rem; box-shadow:0 1px 3px rgba(0,0,0,0.05);">
                            <label style="font-weight:700; color:#0F2A4A; font-size:0.95rem; display:flex; align-items:center; gap:0.5rem; margin-bottom:0.4rem;">
                                <i class="fas fa-key" style="color:#2563EB;"></i> Modalidad del Acta de Entrega / Restitución *
                            </label>
                            <p style="font-size:0.8rem; color:#475569; margin-bottom:0.6rem;">
                                Selecciona el estado de la entrega para configurar inventario o liquidación de garantía:
                            </p>
                            <select id="f_acta_modalidad" class="form-control" onchange="toggleActaFields()" style="font-weight:700; border-color:#2563EB; color:#0F2A4A; font-size:0.92rem;">
                                <option value="opcion_a" selected>Opción A: Notarial Inmobiliaria Exhaustiva (6 Secciones - Recomendado)</option>
                                <option value="opcion_b">Opción B: Recepción Provisoria con Lista de Observaciones / "Snag List" (5 Secciones)</option>
                                <option value="opcion_c">Opción C: Acta de Desocupación y Restitución Final con Liquidación de Garantía (5 Secciones)</option>
                            </select>
                            <small class="form-text text-muted" id="acta_modalidad_help" style="display:block; margin-top:0.4rem; font-size:0.78rem;">Constancia fehaciente de llaves, lecturas exactas de servicios básicos, inventario y conservación por recintos.</small>
                        </div>
                    `;
                    break;

                case 'autorizacion-domicilio-tributario-sii':
                    html = `
                        <div style="background:#F0FDF4; border:1px solid #BBF7D0; border-radius:8px; padding:1rem; box-shadow:0 1px 3px rgba(0,0,0,0.05);">
                            <label style="font-weight:700; color:#0F2A4A; font-size:0.95rem; display:flex; align-items:center; gap:0.5rem; margin-bottom:0.4rem;">
                                <i class="fas fa-landmark" style="color:#059669;"></i> Modalidad de Acreditación ante el SII *
                            </label>
                            <p style="font-size:0.8rem; color:#475569; margin-bottom:0.6rem;">
                                Selecciona la figura legal aceptada según Circular N° 31/2007 del SII:
                            </p>
                            <select id="f_sii_modalidad" class="form-control" onchange="toggleSiiFields()" style="font-weight:700; border-color:#059669; color:#0F2A4A; font-size:0.92rem;">
                                <option value="opcion_a" selected>Opción A: Comodato Gratuito Inmobiliario - Formato Estándar SII Art. 2174 CC (5 Cláusulas - Recomendado)</option>
                                <option value="opcion_b">Opción B: Autorización por Subarrendamiento / Espacio Co-Work (6 Cláusulas)</option>
                                <option value="opcion_c">Opción C: Declaración Jurada Simple Unipersonal del Propietario (4 Cláusulas)</option>
                            </select>
                            <small class="form-text text-muted" id="sii_modalidad_help" style="display:block; margin-top:0.4rem; font-size:0.78rem;">Contrato bilateral de comodato precario gratuito conforme al Art. 2174 del Código Civil, aceptado por el SII.</small>
                        </div>
                    `;
                    break;

                case 'salvoconducto-mudanza':
                    html = `
                        <div style="background:#F0FDF4; border:1px solid #BBF7D0; border-radius:8px; padding:1rem; box-shadow:0 1px 3px rgba(0,0,0,0.05);">
                            <label style="font-weight:700; color:#0F2A4A; font-size:0.95rem; display:flex; align-items:center; gap:0.5rem; margin-bottom:0.4rem;">
                                <i class="fas fa-truck-moving" style="color:#059669;"></i> Modalidad de Traslado / Mudanza (Ley N° 20.227) *
                            </label>
                            <p style="font-size:0.8rem; color:#475569; margin-bottom:0.6rem;">
                                Selecciona el alcance del traslado para exhibir ante Carabineros y controles carreteros:
                            </p>
                            <select id="f_mud_modalidad" class="form-control" onchange="toggleMudanzaFields()" style="font-weight:700; border-color:#059669; color:#0F2A4A; font-size:0.92rem;">
                                <option value="opcion_a" selected>Opción A: Formato Ley 20.227 con Acreditación de Dominio / No Impedimento (5 Cláusulas - Recomendado)</option>
                                <option value="opcion_b">Opción B: Interregional de Larga Distancia con Declaración de Carga (6 Cláusulas)</option>
                                <option value="opcion_c">Opción C: Mudanza Corporativa / Traslado de Oficinas y Bienes de Capital (5 Cláusulas)</option>
                            </select>
                            <small class="form-text text-muted" id="mud_modalidad_help" style="display:block; margin-top:0.4rem; font-size:0.78rem;">Formato estándar Ley N° 20.227 con declaración de dominio o arriendo al día, datos de vehículo y chofer, sin impedimentos.</small>
                        </div>
                    `;
                    break;

                case 'poder-especial-privado':
                    html = `
                        <div style="background:#EFF6FF; border:1px solid #BFDBFE; border-radius:8px; padding:1rem; box-shadow:0 1px 3px rgba(0,0,0,0.05);">
                            <label style="font-weight:700; color:#0F2A4A; font-size:0.95rem; display:flex; align-items:center; gap:0.5rem; margin-bottom:0.4rem;">
                                <i class="fas fa-file-signature" style="color:#2563EB;"></i> Modalidad del Poder Especial (Código Civil) *
                            </label>
                            <p style="font-size:0.8rem; color:#475569; margin-bottom:0.6rem;">
                                Selecciona el ámbito de representación legal a otorgar:
                            </p>
                            <select id="f_poder_modalidad" class="form-control" onchange="togglePoderFields()" style="font-weight:700; border-color:#2563EB; color:#0F2A4A; font-size:0.92rem;">
                                <option value="opcion_a" selected>Opción A: Mandato Administrativo / Trámites y Encomiendas (5 Cláusulas - Recomendado)</option>
                                <option value="opcion_b">Opción B: Poder para Representación en Asambleas de Copropietarios (Ley 21.442 - 4 Cláusulas)</option>
                                <option value="opcion_c">Opción C: Poder para Trámites de Vehículos Motorizados (Registro Civil / PRT - 5 Cláusulas)</option>
                            </select>
                            <small class="form-text text-muted" id="poder_modalidad_help" style="display:block; margin-top:0.4rem; font-size:0.78rem;">Mandato civil para gestiones administrativas cotidianas, cobro de vales vista menores, trámites municipales y encomiendas.</small>
                        </div>
                    `;
                    break;

                case 'declaracion-jurada-residencia':
                    html = `
                        <div style="background:#F0FDF4; border:1px solid #BBF7D0; border-radius:8px; padding:1rem; box-shadow:0 1px 3px rgba(0,0,0,0.05);">
                            <label style="font-weight:700; color:#0F2A4A; font-size:0.95rem; display:flex; align-items:center; gap:0.5rem; margin-bottom:0.4rem;">
                                <i class="fas fa-home" style="color:#059669;"></i> Modalidad de Declaración de Residencia *
                            </label>
                            <p style="font-size:0.8rem; color:#475569; margin-bottom:0.6rem;">
                                Selecciona la finalidad de acreditación ante la entidad receptora:
                            </p>
                            <select id="f_res_modalidad" class="form-control" onchange="toggleDeclJuradaFields('declaracion-jurada-residencia')" style="font-weight:700; border-color:#059669; color:#0F2A4A; font-size:0.92rem;">
                                <option value="opcion_a" selected>Opción A: Estándar Notarial con Apercibimiento Penal Art. 210 CP (4 Cláusulas - Recomendado)</option>
                                <option value="opcion_b">Opción B: Familiar / Acreditación de Carga para Becas y Asignaciones (5 Cláusulas)</option>
                                <option value="opcion_c">Opción C: Independiente con Respaldo de Movimientos y Arriendo (5 Cláusulas)</option>
                            </select>
                            <small class="form-text text-muted" id="f_res_modalidad_help" style="display:block; margin-top:0.4rem; font-size:0.78rem;">Estándar Notarial con apercibimiento penal expreso del Art. 210 del Código Penal para trámites oficiales generales.</small>
                        </div>
                    `;
                    break;

                case 'declaracion-jurada-ingresos-informales':
                    html = `
                        <div style="background:#F0FDF4; border:1px solid #BBF7D0; border-radius:8px; padding:1rem; box-shadow:0 1px 3px rgba(0,0,0,0.05);">
                            <label style="font-weight:700; color:#0F2A4A; font-size:0.95rem; display:flex; align-items:center; gap:0.5rem; margin-bottom:0.4rem;">
                                <i class="fas fa-coins" style="color:#059669;"></i> Modalidad de Declaración de Ingresos *
                            </label>
                            <p style="font-size:0.8rem; color:#475569; margin-bottom:0.6rem;">
                                Selecciona el enfoque de acreditación socioeconómica o patrimonial:
                            </p>
                            <select id="f_ing_modalidad" class="form-control" onchange="toggleDeclJuradaFields('declaracion-jurada-ingresos-informales')" style="font-weight:700; border-color:#059669; color:#0F2A4A; font-size:0.92rem;">
                                <option value="opcion_a" selected>Opción A: Estándar Notarial con Apercibimiento Penal Art. 210 CP (4 Cláusulas - Recomendado)</option>
                                <option value="opcion_b">Opción B: Familiar / Acreditación de Carga para Becas y Asignaciones (5 Cláusulas)</option>
                                <option value="opcion_c">Opción C: Independiente con Respaldo de Movimientos y Transferencias (5 Cláusulas)</option>
                            </select>
                            <small class="form-text text-muted" id="f_ing_modalidad_help" style="display:block; margin-top:0.4rem; font-size:0.78rem;">Estándar Notarial con apercibimiento penal expreso del Art. 210 del Código Penal para trámites oficiales generales.</small>
                        </div>
                    `;
                    break;
            }

            if (html) {
                wrap.innerHTML = html;
                wrap.style.display = 'block';
            } else {
                wrap.style.display = 'none';
            }
        }

        // Ejecución inmediata o diferida según estado del DOM
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initUniversalWizard);
        } else {
            initUniversalWizard();
        }

        function setupTemplateFields() {
            const specificWrap = document.getElementById('dynamicSpecificFields');
            const parteBWrap = document.getElementById('parteBFieldsWrap');
            const unipersonalNotice = document.getElementById('unipersonalNotice');
            const signBWrap = document.getElementById('pv_sign_parte_b_wrap');

            // Restaurar numeración visual estándar 1-2-3-4 antes de aplicar modo unipersonal
            setSafeText('bubbleStep3', '3');
            setSafeText('bubbleStep4', '4');
            setSafeText('step3Title', 'Paso 3: Condiciones del Documento');
            setSafeText('step4Title', 'Paso 4: Certificación y Emisión');

            // Ajustar si es unipersonal (numeración visual continua 1 -> 2 -> 3 sin romper IDs internos 1,3,4)
            if (isUnipersonal) {
                if (parteBWrap) parteBWrap.style.display = 'none';
                if (unipersonalNotice) unipersonalNotice.style.display = 'block';
                if (signBWrap) signBWrap.style.display = 'none';
                const p2 = document.getElementById('pStep2');
                if (p2) p2.style.display = 'none';
                setSafeText('lblStep1', 'Declarante');
                setSafeText('lblStep3', 'Declaración');
                setSafeText('bubbleStep3', '2');
                setSafeText('bubbleStep4', '3');
                setSafeText('step1Title', 'Paso 1: Datos del Declarante');
                setSafeText('step3Title', 'Paso 2: Condiciones de la Declaración');
                setSafeText('step4Title', 'Paso 3: Certificación y Emisión');
            } else if (CURRENT_TEMPLATE.slug === 'contrato-individual-trabajo') {
                // Personalización para Contrato Individual de Trabajo (Código del Trabajo Art. 10)
                setSafeText('lblStep1', 'Empleador');
                setSafeText('lblStep2', 'Trabajador');
                setSafeText('step1Title', 'Paso 1: Datos del Empleador y Representante Legal');
                setSafeText('step1Desc', 'Individualización de la empresa empleadora (Razón Social, RUT, Giro, Domicilio) y su Representante Legal.');
                setSafeText('lbl_parte_a_nombre', 'Razón Social o Nombre del Empleador *');
                setSafeVal('f_parte_a_nombre', 'Servicios Tecnológicos SpA');
                setSafeVal('f_parte_a_rut', '76.987.654-3');
                setSafeVal('f_parte_a_civil', 'Giro: Consultoría en TI y Desarrollo de Software');
                setSafeVal('f_parte_a_profesion', 'Rep. Legal: Juan Andrés Pérez González, C.I. 12.345.678-5');
                setSafeVal('f_parte_a_domicilio', 'Av. Andrés Bello 2711, Piso 14');
                setSafeVal('f_parte_a_comuna', 'Las Condes, Santiago');

                setSafeText('step2Title', 'Paso 2: Datos del Trabajador');
                setSafeText('step2Desc', 'Individualización completa del trabajador para el contrato y su registro en la Dirección del Trabajo (REL).');
                setSafeText('lbl_parte_b_nombre', 'Nombre Completo del Trabajador *');
                setSafeVal('f_parte_b_nombre', 'María José Valenzuela Soto');
                setSafeVal('f_parte_b_rut', '15.444.555-6');
                setSafeVal('f_parte_b_civil', 'chilena, soltera, Nac. 15/04/1992');
                setSafeVal('f_parte_b_profesion', 'Ingeniera en Informática');
                setSafeVal('f_parte_b_domicilio', 'Av. Apoquindo 4500, Depto 801');
                setSafeVal('f_parte_b_comuna', 'Las Condes, Santiago');
            } else if (CURRENT_TEMPLATE.slug === 'finiquito-laboral-mutuo-acuerdo') {
                setSafeText('lblStep1', 'Empleador');
                setSafeText('lblStep2', 'Trabajador');
                setSafeText('step1Title', 'Paso 1: Datos del Empleador y Representante');
                setSafeText('step1Desc', 'Identificación de la empresa empleadora y de su representante legal que suscribe el finiquito.');
                setSafeText('lbl_parte_a_nombre', 'Razón Social o Nombre del Empleador *');
                setSafeVal('f_parte_a_nombre', 'Servicios Tecnológicos SpA');
                setSafeVal('f_parte_a_rut', '76.987.654-3');
                setSafeVal('f_parte_a_civil', 'Giro: Consultoría en TI y Desarrollo de Software');
                setSafeVal('f_parte_a_profesion', 'Rep. Legal: Juan Andrés Pérez González, C.I. 12.345.678-5');
                setSafeVal('f_parte_a_domicilio', 'Av. Andrés Bello 2711, Piso 14');
                setSafeVal('f_parte_a_comuna', 'Las Condes, Santiago');

                setSafeText('step2Title', 'Paso 2: Datos del Trabajador Finiquitado');
                setSafeText('step2Desc', 'Datos completos del trabajador para la ratificación del finiquito ante ministro de fe o portal Mi DT.');
                setSafeText('lbl_parte_b_nombre', 'Nombre Completo del Trabajador *');
                setSafeVal('f_parte_b_nombre', 'María José Valenzuela Soto');
                setSafeVal('f_parte_b_rut', '15.444.555-6');
                setSafeVal('f_parte_b_civil', 'chilena, soltera');
                setSafeVal('f_parte_b_profesion', 'Analista de Operaciones');
                setSafeVal('f_parte_b_domicilio', 'Av. Apoquindo 4500, Depto 801');
                setSafeVal('f_parte_b_comuna', 'Las Condes, Santiago');
            } else if (CURRENT_TEMPLATE.slug === 'acuerdo-confidencialidad-nda') {
                setSafeText('lblStep1', 'Parte A');
                setSafeText('lblStep2', 'Parte B');
                setSafeText('step1Title', 'Paso 1: Datos de la Primera Parte (Divulgante / Receptora)');
                setSafeText('step1Desc', 'Identificación de la primera parte que suscribe el Acuerdo de Confidencialidad.');
                setSafeText('step2Title', 'Paso 2: Datos de la Segunda Parte (Divulgante / Receptora)');
                setSafeText('step2Desc', 'Identificación de la segunda parte obligada a los deberes de confidencialidad y reserva.');
            } else if (CURRENT_TEMPLATE.slug === 'prestacion-servicios-honorarios') {
                setSafeText('lblStep1', 'Mandante');
                setSafeText('lblStep2', 'Profesional');
                setSafeText('step1Title', 'Paso 1: Datos del Mandante / Empresa Contratante');
                setSafeText('step1Desc', 'Identificación de la persona o empresa que encarga y contrata los servicios profesionales independientes.');
                setSafeText('lbl_parte_a_nombre', 'Razón Social o Nombre del Mandante *');
                setSafeVal('f_parte_a_nombre', 'Inversiones y Servicios Keystone SpA');
                setSafeVal('f_parte_a_rut', '76.890.123-4');
                setSafeVal('f_parte_a_civil', 'Giro: Consultoría y Gestión de Inversiones');
                setSafeVal('f_parte_a_profesion', 'Rep. Legal: Juan Andrés Pérez González, C.I. 12.345.678-5');
                setSafeVal('f_parte_a_domicilio', 'Av. Andrés Bello 2711, Piso 14');
                setSafeVal('f_parte_a_comuna', 'Las Condes, Santiago');

                setSafeText('step2Title', 'Paso 2: Datos del Profesional Independiente');
                setSafeText('step2Desc', 'Identificación del prestador de servicios que emitirá la boleta de honorarios electrónica (BHE).');
                setSafeText('lbl_parte_b_nombre', 'Nombre Completo del Profesional *');
                setSafeVal('f_parte_b_nombre', 'María José Valenzuela Soto');
                setSafeVal('f_parte_b_rut', '15.444.555-6');
                setSafeVal('f_parte_b_civil', 'chilena, soltera');
                setSafeVal('f_parte_b_profesion', 'Ingeniera Civil en Computación');
                setSafeVal('f_parte_b_domicilio', 'Av. Apoquindo 4500, Depto 801');
                setSafeVal('f_parte_b_comuna', 'Las Condes, Santiago');
            } else if (CURRENT_TEMPLATE.slug === 'reconocimiento-deuda-pagare-privado') {
                setSafeText('lblStep1', 'Acreedor');
                setSafeText('lblStep2', 'Deudor');
                setSafeText('step1Title', 'Paso 1: Datos del Acreedor / Beneficiario');
                setSafeText('step1Desc', 'Identificación de la persona o entidad a quien se le adeuda la suma comprometida.');
                setSafeText('lbl_parte_a_nombre', 'Nombre o Razón Social del Acreedor *');
                setSafeVal('f_parte_a_nombre', 'Inversiones y Capitales SpA');
                setSafeVal('f_parte_a_rut', '76.543.210-K');
                setSafeVal('f_parte_a_civil', 'Giro: Inversiones y Servicios Financieros');
                setSafeVal('f_parte_a_profesion', 'Rep. Legal: Juan Andrés Pérez González, C.I. 12.345.678-5');
                setSafeVal('f_parte_a_domicilio', 'Av. El Golf 150, Piso 8');
                setSafeVal('f_parte_a_comuna', 'Las Condes, Santiago');

                setSafeText('step2Title', 'Paso 2: Datos del Deudor Principal');
                setSafeText('step2Desc', 'Identificación del deudor que suscribe y asume la obligación de pago y los títulos ejecutivos.');
                setSafeText('lbl_parte_b_nombre', 'Nombre Completo del Deudor *');
                setSafeVal('f_parte_b_nombre', 'María José Valenzuela Soto');
                setSafeVal('f_parte_b_rut', '15.444.555-6');
                setSafeVal('f_parte_b_civil', 'chilena, soltera');
                setSafeVal('f_parte_b_profesion', 'Comerciante Independiente');
                setSafeVal('f_parte_b_domicilio', 'Av. Apoquindo 4500, Depto 801');
                setSafeVal('f_parte_b_comuna', 'Las Condes, Santiago');
            } else if (CURRENT_TEMPLATE.slug === 'acta-entrega-llaves-e-inventario') {
                setSafeText('lblStep1', 'Arrendador');
                setSafeText('lblStep2', 'Arrendatario');
                setSafeText('step1Title', 'Paso 1: Datos del Propietario / Arrendador');
                setSafeText('step1Desc', 'Identificación de la parte propietaria que entrega o restituye formalmente el inmueble.');
                setSafeText('lbl_parte_a_nombre', 'Nombre Completo del Arrendador *');
                setSafeVal('f_parte_a_nombre', 'Juan Andrés Pérez González');
                setSafeVal('f_parte_a_rut', '12.345.678-5');
                setSafeVal('f_parte_a_civil', 'chileno, soltero');
                setSafeVal('f_parte_a_profesion', 'Ingeniero Comercial');
                setSafeVal('f_parte_a_domicilio', 'Av. Providencia 1234, Depto 402');
                setSafeVal('f_parte_a_comuna', 'Providencia, Santiago');

                setSafeText('step2Title', 'Paso 2: Datos del Arrendatario');
                setSafeText('step2Desc', 'Identificación de la parte arrendataria que recibe o desocupa la propiedad.');
                setSafeText('lbl_parte_b_nombre', 'Nombre Completo del Arrendatario *');
                setSafeVal('f_parte_b_nombre', 'María José Valenzuela Soto');
                setSafeVal('f_parte_b_rut', '15.444.555-6');
                setSafeVal('f_parte_b_civil', 'chilena, soltera');
                setSafeVal('f_parte_b_profesion', 'Abogada');
                setSafeVal('f_parte_b_domicilio', 'Av. Apoquindo 4500, Depto 801');
                setSafeVal('f_parte_b_comuna', 'Las Condes, Santiago');
            } else if (CURRENT_TEMPLATE.slug === 'autorizacion-domicilio-tributario-sii') {
                setSafeText('lblStep1', 'Propietario');
                setSafeText('lblStep2', 'Empresa');
                setSafeText('step1Title', 'Paso 1: Datos del Propietario / Autorizante');
                setSafeText('step1Desc', 'Identificación del dueño del inmueble que autoriza fijar el domicilio tributario.');
                setSafeText('lbl_parte_a_nombre', 'Nombre Completo del Propietario *');
                setSafeVal('f_parte_a_nombre', 'Juan Andrés Pérez González');
                setSafeVal('f_parte_a_rut', '12.345.678-5');
                setSafeVal('f_parte_a_civil', 'chileno, soltero');
                setSafeVal('f_parte_a_profesion', 'Ingeniero Comercial');
                setSafeVal('f_parte_a_domicilio', 'Av. Providencia 1234, Depto 402');
                setSafeVal('f_parte_a_comuna', 'Providencia, Santiago');

                setSafeText('step2Title', 'Paso 2: Datos de la Empresa Beneficiaria');
                setSafeText('step2Desc', 'Razón Social, RUT y Representante Legal de la sociedad que fija su domicilio tributario ante el SII.');
                setSafeText('lbl_parte_b_nombre', 'Razón Social o Nombre de la Empresa *');
                setSafeVal('f_parte_b_nombre', 'Servicios y Tecnologías SpA');
                setSafeVal('f_parte_b_rut', '76.987.654-3');
                setSafeVal('f_parte_b_civil', 'Giro: Consultoría en TI y Desarrollo de Software');
                setSafeVal('f_parte_b_profesion', 'Rep. Legal: María José Valenzuela, C.I. 15.444.555-6');
                setSafeVal('f_parte_b_domicilio', 'Av. Providencia 1234, Depto 402');
                setSafeVal('f_parte_b_comuna', 'Providencia, Santiago');
            } else if (CURRENT_TEMPLATE.slug === 'salvoconducto-mudanza') {
                setSafeText('lblStep1', 'Declarante');
                setSafeText('lblStep2', 'Datos Destino');
                setSafeText('step1Title', 'Paso 1: Datos del Declarante / Propietario de Enseres');
                setSafeText('step1Desc', 'Identificación de la persona natural o jurídica que realiza el traslado de muebles y enseres.');
                setSafeText('lbl_parte_a_nombre', 'Nombre Completo o Razón Social *');
                setSafeVal('f_parte_a_nombre', 'Juan Andrés Pérez González');
                setSafeVal('f_parte_a_rut', '12.345.678-5');
                setSafeVal('f_parte_a_civil', 'chileno, soltero');
                setSafeVal('f_parte_a_profesion', 'Ingeniero Comercial');
                setSafeVal('f_parte_a_domicilio', 'Av. Grecia 1234, Depto 301');
                setSafeVal('f_parte_a_comuna', 'Ñuñoa, Santiago');
            } else if (CURRENT_TEMPLATE.slug === 'poder-especial-privado') {
                setSafeText('lblStep1', 'Mandante');
                setSafeText('lblStep2', 'Mandatario');
                setSafeText('step1Title', 'Paso 1: Datos del Mandante (Quien Otorga el Poder)');
                setSafeText('step1Desc', 'Identificación oficial de la persona que delega facultades específicas.');
                setSafeText('lbl_parte_a_nombre', 'Nombre Completo del Mandante *');
                setSafeVal('f_parte_a_nombre', 'Juan Andrés Pérez González');
                setSafeVal('f_parte_a_rut', '12.345.678-5');
                setSafeVal('f_parte_a_civil', 'chileno, soltero');
                setSafeVal('f_parte_a_profesion', 'Ingeniero Comercial');
                setSafeVal('f_parte_a_domicilio', 'Av. Providencia 1234, Depto 402');
                setSafeVal('f_parte_a_comuna', 'Providencia, Santiago');

                setSafeText('step2Title', 'Paso 2: Datos del Apoderado / Mandatario');
                setSafeText('step2Desc', 'Identificación de la persona que recibe el encargo y actuará en representación del mandante.');
                setSafeText('lbl_parte_b_nombre', 'Nombre Completo del Mandatario *');
                setSafeVal('f_parte_b_nombre', 'María José Valenzuela Soto');
                setSafeVal('f_parte_b_rut', '15.444.555-6');
                setSafeVal('f_parte_b_civil', 'chilena, soltera');
                setSafeVal('f_parte_b_profesion', 'Abogada');
                setSafeVal('f_parte_b_domicilio', 'Av. Apoquindo 4500, Depto 801');
                setSafeVal('f_parte_b_comuna', 'Las Condes, Santiago');
            }

            // Inyectar Selector de Modalidad en el Paso 1 para documentos con variantes
            renderStep1ModalidadSelector();

            let fieldsHtml = '';

            switch (CURRENT_TEMPLATE.slug) {
                case 'contrato-arriendo-ley-21461':
                    fieldsHtml = `
                        <div class="form-group">
                            <label>Dirección Completa del Inmueble a Arrendar *</label>
                            <input type="text" id="f_arr_direccion" class="form-control" value="Av. Providencia 1234, Depto 402, Providencia, Región Metropolitana">
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label>Destino / Uso Permitido *</label>
                                <select id="f_arr_destino" class="form-control">
                                    <option value="exclusivamente habitacional y trabajo remoto por parte del arrendatario" selected>Habitacional y Trabajo Remoto</option>
                                    <option value="exclusivamente habitacional familiar">Habitacional Exclusivo</option>
                                    <option value="comercial, oficina o prestación de servicios profesionales">Comercial / Oficina</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Fecha de Inicio de Vigencia *</label>
                                <input type="date" id="f_arr_fecha_inicio" class="form-control" value="${new Date().toISOString().split('T')[0]}">
                            </div>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label>Renta Mensual de Arriendo ($ CLP) *</label>
                                <input type="number" id="f_arr_renta" class="form-control" value="650000">
                            </div>
                            <div class="form-group">
                                <label>Garantía de Arriendo ($ CLP) *</label>
                                <input type="number" id="f_arr_garantia" class="form-control" value="650000">
                            </div>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label>Día de Pago Mensual (1 al 31) *</label>
                                <input type="number" id="f_arr_dia_pago" class="form-control" value="5" min="1" max="31">
                            </div>
                            <div class="form-group">
                                <label>Duración del Período Inicial (Meses) *</label>
                                <input type="number" id="f_arr_duracion" class="form-control" value="12" min="1">
                            </div>
                        </div>
                        <div class="form-group">
                            <label>Cuenta Bancaria para Transferencia de Renta (Banco, N° Cuenta, RUT)</label>
                            <input type="text" id="f_arr_banco_pago" class="form-control" placeholder="Ej: Cuenta Corriente N° 00-001-36643-02, Banco de Chile, RUT 15.484.176-8">
                        </div>

                        <details style="margin-top:0.85rem; background:rgba(15,23,42,0.55); border:1px solid rgba(148,163,184,0.22); border-radius:12px; padding:0.9rem 1rem;">
                            <summary style="cursor:pointer; font-weight:700; color:#38BDF8; font-size:0.88rem; user-select:none;">
                                <i class="fas fa-sliders-h"></i> Cláusulas Avanzadas y Opcionales (Títulos CBR, Reajuste, Mascotas, Multas, DICOM, Venta, Aval)
                            </summary>
                            <div style="margin-top:0.9rem; display:grid; gap:0.75rem;">
                                <div class="form-row">
                                    <div class="form-group">
                                        <label>Rol de Avalúo Fiscal (SII)</label>
                                        <input type="text" id="f_arr_rol_sii" class="form-control" placeholder="Ej: Rol N° 1115-78 de Villarrica">
                                    </div>
                                    <div class="form-group">
                                        <label>Inscripción CBR (Fojas, Número, Año, Comuna)</label>
                                        <input type="text" id="f_arr_cbr" class="form-control" placeholder="Ej: Fojas 3928 N° 2984 año 2022 CBR Villarrica">
                                    </div>
                                </div>
                                <div class="form-row">
                                    <div class="form-group">
                                        <label>Fecha de Entrega Material (si difiere del inicio)</label>
                                        <input type="date" id="f_arr_fecha_entrega" class="form-control">
                                    </div>
                                    <div class="form-group">
                                        <label>Pago Proporcional / Servicios Fijos (Opcional)</label>
                                        <input type="text" id="f_arr_servicios_fijos" class="form-control" placeholder="Ej: + $40.000 TV/Internet o proporcional ingreso">
                                    </div>
                                </div>
                                <div class="form-row">
                                    <div class="form-group">
                                        <label>Régimen de Reajuste de Renta</label>
                                        <select id="f_arr_reajuste" class="form-control">
                                            <option value="anual conforme a la variación del Índice de Precios al Consumidor (IPC)" selected>Reajuste Anual por IPC</option>
                                            <option value="semestral conforme a la variación del Índice de Precios al Consumidor (IPC)">Reajuste Semestral por IPC</option>
                                            <option value="según tramo fijo pactado para el segundo período y posteriormente ajustada por IPC">Tramo Fijo Pactado + IPC posterior</option>
                                            <option value="sin reajuste durante la vigencia inicial">Sin reajuste inicial</option>
                                        </select>
                                    </div>
                                    <div class="form-group">
                                        <label>Detalle de Reajuste Pactado (si aplica)</label>
                                        <input type="text" id="f_arr_reajuste_detalle" class="form-control" placeholder="Ej: $1.200.000 desde el 01/05/2027, luego IPC">
                                    </div>
                                </div>
                                <div class="form-row">
                                    <div class="form-group">
                                        <label>Multa por Atraso en Pago de Renta</label>
                                        <select id="f_arr_multa_mora" class="form-control">
                                            <option value="0,5 Unidades de Fomento (UF) por cada día de retraso hasta el pago efectivo" selected>0,5 UF diaria hasta pago efectivo</option>
                                            <option value="el interés corriente máximo convencional permitido por la Ley N° 18.010">Interés máximo convencional (Ley 18.010)</option>
                                            <option value="0,2 Unidades de Fomento (UF) por cada día de retraso">0,2 UF diaria hasta pago efectivo</option>
                                        </select>
                                    </div>
                                    <div class="form-group">
                                        <label>Cláusula Penal por Retardo en Restitución</label>
                                        <select id="f_arr_multa_restitucion" class="form-control">
                                            <option value="5% de la última renta mensual por cada día o fracción de día de atraso en la restitución" selected>5% de la renta por día de atraso</option>
                                            <option value="0,5 Unidades de Fomento (UF) por cada día de atraso en la restitución">0,5 UF diaria por atraso en restitución</option>
                                            <option value="la renta diaria proporcional más los perjuicios acreditados">Renta proporcional + perjuicios</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="form-row">
                                    <div class="form-group">
                                        <label>Tenencia de Mascotas</label>
                                        <select id="f_arr_mascotas" class="form-control">
                                            <option value="Están permitidas mascotas, debiendo el arrendatario evitar daños o deterioros y responder íntegramente por cualquier gasto de reparación que ocasionen" selected>Permitidas (con cargo por daños)</option>
                                            <option value="Queda prohibida la tenencia de mascotas en la propiedad sin autorización previa y escrita del arrendador">No permitidas (salvo autorización escrita)</option>
                                        </select>
                                    </div>
                                    <div class="form-group">
                                        <label>Plazo Observaciones Acta e Inventario</label>
                                        <select id="f_arr_plazo_obs_acta" class="form-control">
                                            <option value="30 días corridos" selected>30 días corridos desde la entrega</option>
                                            <option value="15 días corridos">15 días corridos desde la entrega</option>
                                            <option value="7 días corridos">7 días corridos desde la entrega</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="form-row">
                                    <div class="form-group">
                                        <label>Correo para Envío de Comprobantes</label>
                                        <input type="email" id="f_arr_email_comprobante" class="form-control" placeholder="Opcional (por defecto correo del Arrendador)">
                                    </div>
                                    <div class="form-group">
                                        <label>Corredor de Propiedades / Comisión (Opcional)</label>
                                        <input type="text" id="f_arr_corredor" class="form-control" placeholder="Ej: Corredor Los Ríos SpA — 50% + IVA cada parte">
                                    </div>
                                </div>
                                <div class="form-group">
                                    <label>Nombre y RUT del Aval / Codeudor Solidario (Opcional)</label>
                                    <input type="text" id="f_arr_aval" class="form-control" placeholder="Ej: Carlos Silva - 11.222.333-4">
                                </div>
                                <div style="display:flex; flex-direction:column; gap:0.5rem; font-size:0.84rem; color:#CBD5E1;">
                                    <label style="display:flex; align-items:center; gap:8px; cursor:pointer;">
                                        <input type="checkbox" id="f_arr_dicom" checked>
                                        <span>Incluir cláusula de Informe Comercial (SICOM / DICOM — Ley N° 19.628 / 21.719) por morosidad</span>
                                    </label>
                                    <label style="display:flex; align-items:center; gap:8px; cursor:pointer;">
                                        <input type="checkbox" id="f_arr_venta_enabled">
                                        <span>Incluir cláusula de propiedad en proceso de venta (visitas con 24h y término anticipado con 90 días)</span>
                                    </label>
                                </div>
                            </div>
                        </details>
                    `;
                    break;

                case 'promesa-compraventa-inmueble':
                    fieldsHtml = `
                        <div class="form-group">
                            <label>Dirección del Inmueble Objeto de la Promesa *</label>
                            <input type="text" id="f_propiedad_dir" class="form-control" value="Av. Las Condes 8900, Depto 1204, Las Condes, Santiago">
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label>Inscripción CBR (Fojas, Número y Año) *</label>
                                <input type="text" id="f_prop_cbr" class="form-control" value="Fojas 12.345 N° 18.920 del año 2018 del CBR de Santiago">
                            </div>
                            <div class="form-group">
                                <label>Rol de Avalúo Fiscal (SII) *</label>
                                <input type="text" id="f_prop_rol" class="form-control" value="3456-78 de Las Condes">
                            </div>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label>Precio Total Acordado (en UF o CLP) *</label>
                                <input type="text" id="f_precio_total" class="form-control" value="4.500 UF">
                            </div>
                            <div class="form-group">
                                <label>Monto de Arras / Garantía de la Promesa *</label>
                                <input type="text" id="f_arras" class="form-control" value="450 UF (10% del precio total)">
                            </div>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label>Forma de Pago del Saldo de Precio *</label>
                                <select id="f_forma_pago" class="form-control">
                                    <option value="Contado con fondos propios mediante vale vista bancario" selected>Contado (Vale Vista / Transferencia)</option>
                                    <option value="Crédito hipotecario aprobado en banco o institución financiera">Crédito Hipotecario Bancario</option>
                                    <option value="Mixto (Pie con fondos propios + Saldo con crédito hipotecario)">Mixto (Pie + Crédito Hipotecario)</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Plazo Máximo para Escriturar Compraventa Definitiva *</label>
                                <input type="date" id="f_fecha_limite" class="form-control">
                            </div>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label>Multa por Desistimiento (Cláusula Penal) *</label>
                                <input type="text" id="f_multa_penal" class="form-control" value="10% del precio total convenido">
                            </div>
                            <div class="form-group">
                                <label>Oportunidad de Entrega Material del Inmueble *</label>
                                <select id="f_entrega_inmueble" class="form-control">
                                    <option value="Contra inscripción de dominio a nombre del comprador en el CBR" selected>Al quedar inscrito en el Conservador (CBR)</option>
                                    <option value="Al momento de la suscripción de la escritura pública definitiva">Al firmar escritura pública definitiva</option>
                                    <option value="Entrega anticipada a la firma de la presente promesa">Entrega material anticipada</option>
                                </select>
                            </div>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label>Gastos de Notaría, Conservador e Impuestos *</label>
                                <select id="f_gastos_cbr" class="form-control">
                                    <option value="Ambas partes por mitades en Notaría; Comprador íntegro en inscripción CBR" selected>Notaría por mitades / CBR Comprador (Estándar)</option>
                                    <option value="100% de cargo exclusivo del Promitente Comprador">100% Cargo del Comprador</option>
                                    <option value="100% de los gastos divididos en partes iguales">50% y 50% entre ambas partes</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Comisión de Corretaje de Propiedades (Opcional)</label>
                                <input type="text" id="f_corretaje" class="form-control" placeholder="Ej: 2% más IVA pagadero por cada parte" value="2% más IVA pagadero a la firma de escritura">
                            </div>
                        </div>
                    `;
                    break;

                case 'finiquito-laboral-mutuo-acuerdo':
                    fieldsHtml = `
                        <div style="background:#EFF6FF; border:1px solid #BFDBFE; border-radius:6px; padding:0.8rem; margin-bottom:1.2rem; font-size:0.85rem; color:#1E40AF;">
                            <i class="fas fa-file-contract"></i> <strong>Finiquito de Trabajo y Término de Relación Laboral (Art. 159 y 177 CdT)</strong>:
                            Ingresa las fechas de la relación laboral y el desglose de haberes e indemnizaciones finales.
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Cargo Desempeñado por el Trabajador *</label>
                                <input type="text" id="f_cargo" class="form-control" value="Analista de Operaciones">
                            </div>
                            <div class="form-group">
                                <label>Causal Legal de Término *</label>
                                <select id="f_causal" class="form-control">
                                    <option value="Art. 159 N° 1 Mutuo acuerdo de las partes" selected>Art. 159 N° 1 Mutuo acuerdo de las partes</option>
                                    <option value="Art. 161 inc. 1° Necesidades de la empresa">Art. 161 inc. 1° Necesidades de la empresa</option>
                                    <option value="Art. 159 N° 4 Vencimiento del plazo del contrato">Art. 159 N° 4 Vencimiento del plazo</option>
                                    <option value="Art. 159 N° 2 Renuncia voluntaria del trabajador">Art. 159 N° 2 Renuncia voluntaria</option>
                                </select>
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Fecha de Inicio del Contrato *</label>
                                <input type="date" id="f_fini_fecha_inicio" class="form-control">
                            </div>
                            <div class="form-group">
                                <label>Fecha de Término Efectivo de Labores *</label>
                                <input type="date" id="f_fecha_termino" class="form-control">
                            </div>
                        </div>

                        <h4 style="font-size:0.95rem; font-weight:700; color:var(--primary); margin:1.25rem 0 0.75rem 0; border-bottom:1px solid #E2E8F0; padding-bottom:0.35rem;">
                            Liquidación y Desglose de Haberes Finales
                        </h4>
                        <div class="form-row">
                            <div class="form-group">
                                <label>Remuneraciones y Días Pendientes ($ CLP) *</label>
                                <input type="number" id="f_fini_haberes_dias" class="form-control" value="450000">
                            </div>
                            <div class="form-group">
                                <label>Feriado Proporcional / Vacaciones ($ CLP) *</label>
                                <input type="number" id="f_fini_feriado" class="form-control" value="380000">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Indemnización Años de Servicio / Voluntaria ($ CLP) *</label>
                                <input type="number" id="f_fini_indemnizacion" class="form-control" value="620000">
                            </div>
                            <div class="form-group">
                                <label>Monto Total Líquido a Pagar ($ CLP) *</label>
                                <input type="number" id="f_monto_finiquito" class="form-control" value="1450000" readonly style="background:#F1F5F9; font-weight:700;">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Medio y Forma de Pago *</label>
                                <input type="text" id="f_fini_forma_pago" class="form-control" value="Transferencia electrónica a la cuenta bancaria personal del trabajador">
                            </div>
                            <div class="form-group">
                                <label>Banco y Cuenta de Destino *</label>
                                <input type="text" id="f_fini_cuenta" class="form-control" value="Banco de Chile - Cuenta Vista N° 987-65432-10">
                            </div>
                        </div>

                        <!-- Campos específicos para Opción B (Ley Bustos y Seguridad) -->
                        <div id="wrap_fini_opcion_b" style="display:none; background:#FEFCE8; border:1px solid #FEF08A; border-radius:6px; padding:0.85rem; margin-top:1rem;">
                            <h5 style="font-size:0.9rem; font-weight:700; color:#854D0E; margin-bottom:0.5rem;">
                                <i class="fas fa-shield-alt"></i> Cláusulas de Blindaje Ley Bustos y Prevención de Riesgos
                            </h5>
                            <div class="form-row">
                                <div class="form-group">
                                    <label>Institución AFP y Certificado al Día *</label>
                                    <input type="text" id="f_fini_bustos_afp" class="form-control" value="AFP Habitat - Cotizaciones íntegramente pagadas al mes anterior">
                                </div>
                                <div class="form-group">
                                    <label>Institución de Salud y AFC al Día *</label>
                                    <input type="text" id="f_fini_bustos_salud" class="form-control" value="FONASA y AFC Chile sin deudas previsionales registradas">
                                </div>
                            </div>
                            <div class="form-group" style="margin-bottom:0;">
                                <label>Declaración de Accidentes del Trabajo (Ley 16.744) *</label>
                                <input type="text" id="f_fini_accidentes" class="form-control" value="Inexistencia de siniestros, accidentes laborales ni enfermedades profesionales pendientes">
                            </div>
                        </div>

                        <!-- Campos específicos para Opción C (Reserva de Derechos) -->
                        <div id="wrap_fini_opcion_c" style="display:none; background:#FAF5FF; border:1px solid #E9D5FF; border-radius:6px; padding:0.85rem; margin-top:1rem;">
                            <h5 style="font-size:0.9rem; font-weight:700; color:#6B21A8; margin-bottom:0.5rem;">
                                <i class="fas fa-pen-nib"></i> Declaración y Reserva de Derechos (Doctrina Corte Suprema)
                            </h5>
                            <div class="form-group" style="margin-bottom:0;">
                                <label>Texto de Reserva de Derechos por el Trabajador (Dejar vacío si no aplica)</label>
                                <textarea id="f_fini_reserva_derechos" class="form-control" rows="2" placeholder="Ej: Me reservo el derecho a reclamar judicialmente la restitución del aporte del empleador a la AFC y diferencias de horas extras.">Me reservo el derecho a reclamar administrativamente diferencias eventuales en la base de cálculo de feriado proporcional.</textarea>
                            </div>
                        </div>
                    `;
                    break;

                case 'acuerdo-confidencialidad-nda':
                    fieldsHtml = `
                        <div style="background:#F0FDF4; border:1px solid #BBF7D0; border-radius:6px; padding:0.8rem; margin-bottom:1.2rem; font-size:0.85rem; color:#166534;">
                            <i class="fas fa-shield-virus"></i> <strong>Acuerdo de Confidencialidad Bilateral Corporativo (Startups & Software)</strong>:
                            8 cláusulas exhaustivas de blindaje de secretos industriales, know-how, código fuente, excepciones legales y cláusula penal tasada.
                        </div>

                        <div class="form-group">
                            <label>Propósito del Acuerdo y Proyecto en Evaluación *</label>
                            <input type="text" id="f_proyecto_nda" class="form-control" value="Evaluación conjunta, integración tecnológica y desarrollo de plataforma fintech y arquitectura cloud">
                        </div>

                        <div class="form-group">
                            <label>Alcance de la Información Confidencial Protegida *</label>
                            <textarea id="f_nda_alcance" class="form-control" rows="3">Código fuente, arquitectura de sistemas, diagramas de base de datos, algoritmos, modelos financieros, secretos comerciales, listados de clientes y proveedores, metodologías de trabajo e información técnica no accesible públicamente.</textarea>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Vigencia del Deber de Confidencialidad *</label>
                                <select id="f_vigencia_nda" class="form-control">
                                    <option value="2 años" selected>2 años desde la firma</option>
                                    <option value="3 años">3 años desde la firma</option>
                                    <option value="5 años">5 años desde la firma</option>
                                    <option value="Indefinida respecto a secretos industriales">Indefinida para Secretos Industriales (Ley 19.039)</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Cláusula Penal Compensatoria por Infracción *</label>
                                <input type="text" id="f_multa_nda" class="form-control" value="500 UF (o su equivalente en pesos chilenos a la fecha de cobro)">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Procedimiento al Término de las Negociaciones *</label>
                                <select id="f_nda_destruccion" class="form-control">
                                    <option value="Devolución o destrucción certificada dentro de 10 días" selected>Devolución o destrucción certificada (10 días)</option>
                                    <option value="Borrado lógico seguro de medios digitales">Borrado lógico seguro inmediato</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Jurisdicción y Competencia Legal *</label>
                                <input type="text" id="f_nda_tribunales" class="form-control" value="Tribunales Ordinarios de Justicia de la comuna y ciudad de Santiago">
                            </div>
                        </div>
                    `;
                    break;

                case 'prestacion-servicios-honorarios':
                    fieldsHtml = `
                        <div style="background:#F0FDF4; border:1px solid #BBF7D0; border-radius:6px; padding:0.8rem; margin-bottom:1.2rem; font-size:0.85rem; color:#166534;">
                            <i class="fas fa-briefcase"></i> <strong>Contrato Civil de Prestación de Servicios Profesionales (Art. 2006 Código Civil)</strong>:
                            Regulado por el derecho civil y mercantil. Completa los honorarios y especificaciones acordadas para el encargo profesional.
                        </div>

                        <div class="form-group">
                            <label>Descripción Detallada de los Servicios Profesionales *</label>
                            <textarea id="f_servicio_desc" class="form-control" rows="3">Consultoría técnica especializada en arquitectura cloud, desarrollo de integraciones API, optimización de base de datos e informes de seguridad tecnológica.</textarea>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Honorario Bruto ($ CLP) *</label>
                                <input type="number" id="f_honorario_monto" class="form-control" value="1250000">
                            </div>
                            <div class="form-group">
                                <label>Régimen de Retención de Boleta de Honorarios (BHE) *</label>
                                <select id="f_retencion" class="form-control">
                                    <option value="Con retención legal efectuada por el mandante según tasa del SII vigente" selected>Con retención legal efectuada por Mandante (SII)</option>
                                    <option value="Con pago provisional mensual directo asumido por el profesional">Pago provisional directo del profesional</option>
                                </select>
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Forma y Oportunidad de Pago *</label>
                                <input type="text" id="f_serv_forma_pago" class="form-control" value="Dentro de los primeros 5 días hábiles siguientes contra entrega de la BHE emitida">
                            </div>
                            <div class="form-group">
                                <label>Plazo de Desahucio / Aviso Previo de Término Anticipado *</label>
                                <select id="f_serv_aviso_previo" class="form-control">
                                    <option value="30 días corridos de anticipación mediante comunicación escrita" selected>30 días corridos de anticipación</option>
                                    <option value="15 días corridos de anticipación mediante comunicación escrita">15 días corridos de anticipación</option>
                                    <option value="Inmediato por incumplimiento grave de obligaciones">Inmediato ante incumplimiento grave</option>
                                </select>
                            </div>
                        </div>

                        <!-- Campos específicos para Opción B (Hitos / Proyecto Cerrado) -->
                        <div id="wrap_serv_opcion_b" style="display:none; background:#FEFCE8; border:1px solid #FEF08A; border-radius:6px; padding:0.85rem; margin-top:1rem;">
                            <h5 style="font-size:0.9rem; font-weight:700; color:#854D0E; margin-bottom:0.5rem;">
                                <i class="fas fa-tasks"></i> Especificaciones de Hitos, Fases y Entregables
                            </h5>
                            <div class="form-group">
                                <label>Desglose de Fases, Entregables y Criterios de Aceptación *</label>
                                <textarea id="f_serv_hitos_detalle" class="form-control" rows="2">Fase 1 (40%): Diseño y arquitectura aprobada. Fase 2 (40%): Implementación y pruebas QA. Fase 3 (20%): Puesta en marcha y recepción final conforme.</textarea>
                            </div>
                            <div class="form-group" style="margin-bottom:0;">
                                <label>Garantía Técnica y Soporte Post-Entrega *</label>
                                <input type="text" id="f_serv_garantia_tecnica" class="form-control" value="60 días corridos de soporte correctivo sin costo adicional sobre fallas o bugs atribuibles al desarrollo">
                            </div>
                        </div>

                        <!-- Campos específicos para Opción C (SLA Corporativo) -->
                        <div id="wrap_serv_opcion_c" style="display:none; background:#EFF6FF; border:1px solid #BFDBFE; border-radius:6px; padding:0.85rem; margin-top:1rem;">
                            <h5 style="font-size:0.9rem; font-weight:700; color:#1E40AF; margin-bottom:0.5rem;">
                                <i class="fas fa-chart-line"></i> Acuerdos de Nivel de Servicio (SLA) y Penalizaciones
                            </h5>
                            <div class="form-row">
                                <div class="form-group">
                                    <label>Tiempos de Respuesta SLA (Crítico / Normal) *</label>
                                    <input type="text" id="f_serv_sla_tiempo" class="form-control" value="Incidencias críticas: 2 horas máx. / Requerimientos normales: 24 horas">
                                </div>
                                <div class="form-group">
                                    <label>Penalización por Incumplimiento de SLA *</label>
                                    <input type="text" id="f_serv_sla_multa" class="form-control" value="Descuento del 2% del honorario mensual por cada hora de retraso no justificado (tope 20%)">
                                </div>
                            </div>
                            <div class="form-group" style="margin-bottom:0;">
                                <label>Sustitución de Personal Clave y Responsabilidad Civil *</label>
                                <input type="text" id="f_serv_sla_seguro" class="form-control" value="Reemplazo de consultores en máx. 5 días hábiles previa aprobación del Mandante + deber de indemnidad patrimonial">
                            </div>
                        </div>
                    `;
                    break;

                case 'declaracion-jurada-residencia':
                    fieldsHtml = `
                        <div style="background:#F0FDF4; border:1px solid #BBF7D0; border-radius:6px; padding:0.8rem; margin-bottom:1.2rem; font-size:0.85rem; color:#166534;">
                            <i class="fas fa-home"></i> <strong>Declaración Jurada Simple de Residencia</strong>:
                            Acreditación oficial de domicilio habitual bajo solemnidad legal y responsabilidad penal del declarante.
                        </div>

                        <div class="form-group">
                            <label>Dirección Exacta del Domicilio Declarado (Calle, Número, Depto, Comuna y Ciudad) *</label>
                            <input type="text" id="f_decl_domicilio" class="form-control" value="Pasaje Los Copihues 456, Maipú, Santiago">
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Institución o Fin para el cual se Presenta *</label>
                                <input type="text" id="f_decl_destino" class="form-control" value="Acreditación de residencia para trámites bancarios, casas comerciales y matrícula escolar">
                            </div>
                            <div class="form-group">
                                <label>Tiempo de Residencia Continua en el Domicilio *</label>
                                <input type="text" id="f_res_antiguedad" class="form-control" value="Más de 3 años continuos e ininterrumpidos">
                            </div>
                        </div>

                        <!-- Campos específicos para Opción B (Familiar / Becas / Subsidios) -->
                        <div id="wrap_f_res_opcion_b" style="display:none; background:#EFF6FF; border:1px solid #BFDBFE; border-radius:6px; padding:0.85rem; margin-top:1rem;">
                            <h5 style="font-size:0.9rem; font-weight:700; color:#1E40AF; margin-bottom:0.5rem;">
                                <i class="fas fa-users"></i> Composición del Grupo Familiar y Acreditación Socioeconómica
                            </h5>
                            <div class="form-row" style="margin-bottom:0;">
                                <div class="form-group">
                                    <label>Cargas Familiares que Cohabitan en el Hogar *</label>
                                    <input type="text" id="f_res_cargas" class="form-control" value="Cónyuge y 2 hijos menores de edad acreditados en Registro Social de Hogares">
                                </div>
                                <div class="form-group">
                                    <label>Destino de Postulación Estatal *</label>
                                    <input type="text" id="f_res_programa" class="form-control" value="Postulación a beneficios estudiantiles FUAS, Gratuidad y subsidio habitacional MINVU">
                                </div>
                            </div>
                        </div>

                        <!-- Campos específicos para Opción C (Independiente / Arriendo / Cuentas) -->
                        <div id="wrap_f_res_opcion_c" style="display:none; background:#FEFCE8; border:1px solid #FEF08A; border-radius:6px; padding:0.85rem; margin-top:1rem;">
                            <h5 style="font-size:0.9rem; font-weight:700; color:#854D0E; margin-bottom:0.5rem;">
                                <i class="fas fa-receipt"></i> Comprobantes de Respaldo y Cuentas de Servicios
                            </h5>
                            <div class="form-row" style="margin-bottom:0;">
                                <div class="form-group">
                                    <label>Calidad sobre el Inmueble y Servicios a su Nombre *</label>
                                    <input type="text" id="f_res_servicios" class="form-control" value="Arrendatario con contrato vigente y boletas de servicios básicos (luz/internet) a su nombre">
                                </div>
                                <div class="form-group">
                                    <label>Finalidad Financiera / Comercial *</label>
                                    <input type="text" id="f_res_banco" class="form-control" value="Acreditación de domicilio para apertura de cuenta corriente y evaluación crediticia">
                                </div>
                            </div>
                        </div>
                    `;
                    break;

                case 'salvoconducto-mudanza':
                    fieldsHtml = `
                        <div style="background:#F0FDF4; border:1px solid #BBF7D0; border-radius:6px; padding:0.8rem; margin-bottom:1.2rem; font-size:0.85rem; color:#166534;">
                            <i class="fas fa-truck-moving"></i> <strong>Declaración Jurada de Traslado de Enseres / Mudanza (Ley N° 20.227)</strong>:
                            Documento legal obligatorio para el transporte de muebles y enseres domésticos o corporativos, acreditable ante Carabineros de Chile y controles carreteros.
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Dirección Exacta de Origen (Desde donde sale la mudanza) *</label>
                                <input type="text" id="f_mud_origen" class="form-control" value="Av. Grecia 1234, Depto 301, Ñuñoa, Santiago">
                            </div>
                            <div class="form-group">
                                <label>Dirección Exacta de Destino (Hacia donde se traslada) *</label>
                                <input type="text" id="f_mud_destino" class="form-control" value="Av. El Bosque 567, Reñaca, Viña del Mar">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Fecha y Horario Estimado del Traslado *</label>
                                <input type="text" id="f_mud_fecha" class="form-control" value="Sábado 15 de Noviembre de 2026, entre 08:00 y 18:00 horas">
                            </div>
                            <div class="form-group">
                                <label>Calidad Jurídica sobre el Inmueble de Origen *</label>
                                <select id="f_mud_calidad_inmueble" class="form-control">
                                    <option value="Propietario legítimo del inmueble de origen" selected>Propietario legítimo del inmueble</option>
                                    <option value="Arrendatario al día en el pago de rentas y servicios básicos">Arrendatario al día (contrato vigente y cuentas pagadas)</option>
                                    <option value="Ocupante legítimo autorizado por el titular">Ocupante legítimo autorizado</option>
                                </select>
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Datos del Vehículo de Carga (Marca, Modelo y Patente) *</label>
                                <input type="text" id="f_mud_vehiculo" class="form-control" value="Camión Hyundai HD78, Patente CJ-KL-89">
                            </div>
                            <div class="form-group">
                                <label>Datos del Conductor / Empresa de Flete (Nombre y RUT) *</label>
                                <input type="text" id="f_mud_conductor" class="form-control" value="Transportes Rápidos SpA / Conductor: Mario González - RUT 10.987.654-3">
                            </div>
                        </div>

                        <div class="form-group">
                            <label>Declaración de Inexistencia de Impedimentos Legales *</label>
                            <input type="text" id="f_mud_impedimentos" class="form-control" value="Se declara bajo juramento no existir orden judicial de embargo, precautoria, retención sobre enseres ni deuda de arriendo pendiente conforme al Art. 1° y 4° de la Ley N° 20.227">
                        </div>

                        <!-- Campos específicos para Opción B (Interregional de Larga Distancia) -->
                        <div id="wrap_mud_opcion_b" style="display:none; background:#EFF6FF; border:1px solid #BFDBFE; border-radius:6px; padding:0.85rem; margin-top:1rem;">
                            <h5 style="font-size:0.9rem; font-weight:700; color:#1E40AF; margin-bottom:0.5rem;">
                                <i class="fas fa-route"></i> Declaración Detallada de Carga y Controles Sanitarios / SAG
                            </h5>
                            <div class="form-group">
                                <label>Desglose de Bultos Mayores, Muebles y Electrodomésticos *</label>
                                <textarea id="f_mud_bultos" class="form-control" rows="2">Juegos de dormitorio, refrigerador Samsung No Frost, lavadora LG 14kg, televisor Smart TV 65 pulgadas, comedor 6 sillas, sillón seccional, 22 cajas de enseres selladas.</textarea>
                            </div>
                            <div class="form-row" style="margin-bottom:0;">
                                <div class="form-group">
                                    <label>Ruta Carretera Declarada *</label>
                                    <input type="text" id="f_mud_ruta" class="form-control" value="Ruta 68 directa Santiago - Valparaíso / Viña del Mar">
                                </div>
                                <div class="form-group">
                                    <label>Declaración Fitosanitaria y Aduanas Sanitarias (SAG) *</label>
                                    <input type="text" id="f_mud_sag" class="form-control" value="Carga libre de productos agrícolas no autorizados, vegetales frescos o elementos sujetos a barrera fitosanitaria del SAG">
                                </div>
                            </div>
                        </div>

                        <!-- Campos específicos para Opción C (Mudanza Corporativa) -->
                        <div id="wrap_mud_opcion_c" style="display:none; background:#FEFCE8; border:1px solid #FEF08A; border-radius:6px; padding:0.85rem; margin-top:1rem;">
                            <h5 style="font-size:0.9rem; font-weight:700; color:#854D0E; margin-bottom:0.5rem;">
                                <i class="fas fa-briefcase"></i> Traslado Corporativo de Mobiliario, TI y Archivos de Oficina
                            </h5>
                            <div class="form-group">
                                <label>Razón Social, RUT y Sucursales de la Empresa Propietaria *</label>
                                <input type="text" id="f_mud_empresa_datos" class="form-control" value="Keystone Advisors SpA - RUT 77.123.456-7 (Traslado de Casa Matriz a Sucursal Viña)">
                            </div>
                            <div class="form-row" style="margin-bottom:0;">
                                <div class="form-group">
                                    <label>Inventario de Equipos Computacionales y Servidores *</label>
                                    <textarea id="f_mud_ti_equipos" class="form-control" rows="2">12 Laptops Dell Latitude, 2 Servidores en rack HP ProLiant, 15 Monitores LG 27", 3 Impresoras multifuncionales láser y 8 puestos de trabajo ergonómicos.</textarea>
                                </div>
                                <div class="form-group">
                                    <label>Custodia de Archivos y Documentación Contable *</label>
                                    <textarea id="f_mud_archivos" class="form-control" rows="2">14 Cajas rotuladas con archivos tributarios y contables bajo precinto de seguridad, sin valores negociables ni dinero en efectivo.</textarea>
                                </div>
                            </div>
                        </div>
                    `;
                    break;

                case 'acta-entrega-llaves-e-inventario':
                    fieldsHtml = `
                        <div style="background:#EFF6FF; border:1px solid #BFDBFE; border-radius:6px; padding:0.8rem; margin-bottom:1.2rem; font-size:0.85rem; color:#1E40AF;">
                            <i class="fas fa-key"></i> <strong>Acta de Entrega Material, Inventario y Estado del Inmueble</strong>:
                            Constancia fehaciente para contratos de arriendo o compraventa. Selecciona la modalidad para adecuar las secciones y liquidaciones.
                        </div>

                        <div class="form-group">
                            <label>Dirección Exacta del Inmueble (Depto / Casa, Comuna y Ciudad) *</label>
                            <input type="text" id="f_acta_direccion" class="form-control" value="Av. Providencia 1234, Depto 402, Providencia, Santiago">
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Cantidad y Detalle de Juegos de Llaves Entregados *</label>
                                <input type="text" id="f_acta_llaves" class="form-control" value="3 juegos completos (chapas principales, bodega y portón de acceso)">
                            </div>
                            <div class="form-group">
                                <label>Lectura Medidor Eléctrico (kWh) *</label>
                                <input type="text" id="f_acta_luz" class="form-control" value="14.850 kWh">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Lectura Medidor de Agua Potable (m³) *</label>
                                <input type="text" id="f_acta_agua" class="form-control" value="1.230 m³">
                            </div>
                            <div class="form-group">
                                <label>Lectura Medidor / Suministro de Gas *</label>
                                <input type="text" id="f_acta_gas" class="form-control" value="450 m³ (Gas por cañería Metrogas al día)">
                            </div>
                        </div>

                        <div class="form-group">
                            <label>Estado de Conservación por Recintos (Pintura, Muros, Pisos y Grifería) *</label>
                            <textarea id="f_acta_estado" class="form-control" rows="2">Living y dormitorios con pintura látex en perfecto estado sin perforaciones; pisos flotantes limpios sin desniveles; baños y cocina con grifería operativa, sellos de silicona limpios y sin fugas.</textarea>
                        </div>

                        <div class="form-group">
                            <label>Inventario de Artefactos y Bienes Muebles Incluidos *</label>
                            <textarea id="f_acta_inventario" class="form-control" rows="2">Cocina encimera 4 platos vitrocerámica, horno empotrado, campana retráctil, cortinas roller dúo en ventanas, lámparas plafón LED instaladas en todos los recintos.</textarea>
                        </div>

                        <!-- Campos específicos para Opción B (Snag List / Plazo de Subsanación) -->
                        <div id="wrap_acta_opcion_b" style="display:none; background:#FEFCE8; border:1px solid #FEF08A; border-radius:6px; padding:0.85rem; margin-top:1rem;">
                            <h5 style="font-size:0.9rem; font-weight:700; color:#854D0E; margin-bottom:0.5rem;">
                                <i class="fas fa-clipboard-list"></i> Lista de Observaciones y Plazo Perentorio de Reparación
                            </h5>
                            <div class="form-group">
                                <label>Detalle de Observaciones Menores Detectadas *</label>
                                <textarea id="f_acta_snag_list" class="form-control" rows="2">1. Ajuste de cerradura puerta dormitorio principal. 2. Cambio de goma de sellado en desagüe lavamanos baño secundario.</textarea>
                            </div>
                            <div class="form-group" style="margin-bottom:0;">
                                <label>Plazo Acordado para Subsanación por el Propietario *</label>
                                <input type="text" id="f_acta_plazo_subsanar" class="form-control" value="10 días corridos contados desde la firma de la presente acta provisoria">
                            </div>
                        </div>

                        <!-- Campos específicos para Opción C (Restitución Final y Liquidación Garantía) -->
                        <div id="wrap_acta_opcion_c" style="display:none; background:#FAF5FF; border:1px solid #E9D5FF; border-radius:6px; padding:0.85rem; margin-top:1rem;">
                            <h5 style="font-size:0.9rem; font-weight:700; color:#6B21A8; margin-bottom:0.5rem;">
                                <i class="fas fa-receipt"></i> Desocupación Final y Liquidación de Garantía de Arriendo
                            </h5>
                            <div class="form-row">
                                <div class="form-group">
                                    <label>Monto de la Garantía Original ($ CLP) *</label>
                                    <input type="number" id="f_acta_garantia_monto" class="form-control" value="650000">
                                </div>
                                <div class="form-group">
                                    <label>Descuentos por Cuentas o Reparaciones ($ CLP) *</label>
                                    <input type="number" id="f_acta_descuentos_monto" class="form-control" value="50000">
                                </div>
                            </div>
                            <div class="form-row" style="margin-bottom:0;">
                                <div class="form-group">
                                    <label>Saldo Líquido a Devolver al Arrendatario ($ CLP) *</label>
                                    <input type="number" id="f_acta_saldo_garantia" class="form-control" value="600000" readonly style="background:#F1F5F9; font-weight:700;">
                                </div>
                                <div class="form-group">
                                    <label>Plazo y Medio de Devolución de Garantía *</label>
                                    <input type="text" id="f_acta_plazo_devolucion" class="form-control" value="Dentro de 15 días hábiles mediante transferencia bancaria">
                                </div>
                            </div>
                        </div>
                    `;
                    break;

                case 'contrato-individual-trabajo':
                    fieldsHtml = `
                        <div style="background:#F0FDF4; border:1px solid #BBF7D0; border-radius:6px; padding:0.8rem; margin-bottom:1.2rem; font-size:0.85rem; color:#166534;">
                            <i class="fas fa-balance-scale"></i> <strong>Contrato Legal Art. 10 Código del Trabajo, Ley 40 Horas (Ley 21.561) y Modelos Oficiales DT</strong>:
                            Individualización completa del trabajador, estipulaciones obligatorias, Plazo Fijo (Art. 159 N° 4), Contrato a Trato, gratificaciones y registro Mi DT.
                        </div>

                        <h4 style="font-size:0.95rem; font-weight:700; color:var(--primary); margin-bottom:0.75rem; border-bottom:1px solid #E2E8F0; padding-bottom:0.35rem;">
                            0. Individualización Legal del Trabajador (Art. 10 N° 2 CdT / DT)
                        </h4>
                        <div class="form-row">
                            <div class="form-group">
                                <label>Nacionalidad *</label>
                                <input type="text" id="f_trab_nacionalidad" class="form-control" value="Chilena">
                            </div>
                            <div class="form-group">
                                <label>Fecha de Nacimiento *</label>
                                <input type="date" id="f_trab_fecha_nac" class="form-control">
                            </div>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label>Estado Civil *</label>
                                <select id="f_trab_estado_civil" class="form-control">
                                    <option value="Soltero/a" selected>Soltero/a</option>
                                    <option value="Casado/a">Casado/a</option>
                                    <option value="Viudo/a">Viudo/a</option>
                                    <option value="Divorciado/a">Divorciado/a</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Profesión u Oficio *</label>
                                <input type="text" id="f_trab_profesion" class="form-control" value="Profesional / Técnico">
                            </div>
                            <div class="form-group">
                                <label>Procedencia (Ciudad de origen)</label>
                                <input type="text" id="f_trab_procedencia" class="form-control" value="Santiago">
                            </div>
                        </div>

                        <h4 style="font-size:0.95rem; font-weight:700; color:var(--primary); margin:1.25rem 0 0.75rem 0; border-bottom:1px solid #E2E8F0; padding-bottom:0.35rem;">
                            1. Cargo, Funciones y Lugar de Prestación
                        </h4>
                        <div class="form-row">
                            <div class="form-group">
                                <label>Cargo o Título del Puesto *</label>
                                <input type="text" id="f_trab_cargo" class="form-control" value="Desarrollador Full Stack / Consultor TI">
                            </div>
                            <div class="form-group">
                                <label>Lugar Específico de Prestación de Servicios *</label>
                                <input type="text" id="f_trab_lugar" class="form-control" value="Av. Andrés Bello 2711, Piso 14, Las Condes, Santiago">
                            </div>
                        </div>
                        <div class="form-group">
                            <label>Funciones Principales del Cargo (Enunciativas) *</label>
                            <textarea id="f_trab_funciones" class="form-control" rows="3">1. Desarrollo, arquitectura y mantención de sistemas y plataformas de software.
2. Integración de APIs, servicios en la nube y pruebas de aseguramiento de calidad (QA).
3. Documentación técnica y soporte a las unidades operativas de la empresa.</textarea>
                        </div>

                        <h4 style="font-size:0.95rem; font-weight:700; color:var(--primary); margin:1.25rem 0 0.75rem 0; border-bottom:1px solid #E2E8F0; padding-bottom:0.35rem;">
                            2. Jornada de Trabajo y Condiciones Laborales
                        </h4>
                        <div class="form-row">
                            <div class="form-group">
                                <label>Horas Semanales / Distribución *</label>
                                <input type="text" id="f_trab_horas_sem" class="form-control" value="40 horas semanales distribuidas de Lunes a Viernes de 09:00 a 18:00 horas">
                            </div>
                            <div class="form-group">
                                <label>Tiempo de Colación (No imputable a jornada) *</label>
                                <input type="text" id="f_trab_colacion_tiempo" class="form-control" value="60 minutos diarios">
                            </div>
                        </div>
                        <div class="form-group">
                            <label>Sistema de Control de Asistencia *</label>
                            <input type="text" id="f_trab_asistencia_sist" class="form-control" value="Reloj control digital con registro biométrico autorizado por la DT">
                        </div>

                        <!-- Campos específicos para Opción C (Teletrabajo / Híbrido Ley 21.220) -->
                        <div id="wrap_trab_opcion_c" style="display:none; background:#EFF6FF; border:1px solid #BFDBFE; border-radius:6px; padding:0.85rem; margin-top:1rem;">
                            <h5 style="font-size:0.9rem; font-weight:700; color:#1E40AF; margin-bottom:0.5rem;">
                                <i class="fas fa-laptop-house"></i> Modalidad de Trabajo a Distancia o Teletrabajo (Ley N° 21.220)
                            </h5>
                            <div class="form-row">
                                <div class="form-group">
                                    <label>Distribución Híbrida / Presencial y Remota *</label>
                                    <input type="text" id="f_trab_teletrabajo_dist" class="form-control" value="Modalidad híbrida: 3 días remotos (teletrabajo) y 2 días presenciales en dependencias de la empresa">
                                </div>
                                <div class="form-group">
                                    <label>Asignación Mensual por Costos de Operación (Internet/Luz) *</label>
                                    <input type="text" id="f_trab_teletrabajo_costo" class="form-control" value="$35.000 CLP mensuales por concepto de asignación de teletrabajo">
                                </div>
                            </div>
                            <div class="form-group" style="margin-bottom:0;">
                                <label>Mecanismo y Horario del Derecho a Desconexión Digital *</label>
                                <input type="text" id="f_trab_teletrabajo_desconexion" class="form-control" value="Desconexión total garantizada de al menos 12 horas continuas entre el término de una jornada y el inicio de la siguiente">
                            </div>
                        </div>

                        <!-- Campos específicos para Opción D (Contrato a Trato - Modelo Oficial DT) -->
                        <div id="wrap_trab_opcion_d" style="display:none; background:#FFFBEB; border:1px solid #FDE68A; border-radius:6px; padding:0.85rem; margin-top:1rem;">
                            <h5 style="font-size:0.9rem; font-weight:700; color:#92400E; margin-bottom:0.5rem;">
                                <i class="fas fa-tools"></i> Condiciones Específicas del Contrato a Trato (Modelo Oficial DT)
                            </h5>
                            <div class="form-group">
                                <label>Detalle de Piezas, Unidades o Trabajos Específicos a Ejecutar *</label>
                                <textarea id="f_trab_trato_piezas" class="form-control" rows="2">a.- Confección / ejecución de unidades operativas según orden de producción asignada.
b.- Terminación, control de calidad y entrega conforme a especificaciones técnicas.</textarea>
                            </div>
                            <div class="form-row">
                                <div class="form-group">
                                    <label>Rendimiento Mínimo Semanal (Unidades) *</label>
                                    <input type="text" id="f_trab_trato_minimo" class="form-control" value="50 unidades semanales">
                                </div>
                                <div class="form-group">
                                    <label>Valor por Pieza o Trabajo Ejecutado ($ CLP) *</label>
                                    <input type="number" id="f_trab_trato_valor" class="form-control" value="8500">
                                </div>
                                <div class="form-group">
                                    <label>Periodicidad de Pago del Trato *</label>
                                    <select id="f_trab_trato_periodo" class="form-control">
                                        <option value="Mensual" selected>Mensual</option>
                                        <option value="Quincenal">Quincenal</option>
                                        <option value="Semanal">Semanal</option>
                                    </select>
                                </div>
                            </div>
                            <div class="form-row">
                                <div class="form-group" style="margin-bottom:0;">
                                    <label>Pacto de Reemplazo Compatible (Art. 10 N° 7 CdT)</label>
                                    <select id="f_trab_trato_reemplazo" class="form-control">
                                        <option value="SI" selected>Sí, reemplazar en labores compatibles manteniendo remuneración</option>
                                        <option value="NO">No aplica pacto de reemplazo</option>
                                    </select>
                                </div>
                                <div class="form-group" style="margin-bottom:0;">
                                    <label>Prohibición de Negociaciones en el Giro (Art. 160 N° 2 CdT)</label>
                                    <select id="f_trab_trato_prohibicion" class="form-control">
                                        <option value="SI" selected>Sí, prohibido negociar dentro del giro o divulgar técnicas/materiales</option>
                                        <option value="NO">No incluir pacto especial</option>
                                    </select>
                                </div>
                            </div>
                        </div>

                        <h4 style="font-size:0.95rem; font-weight:700; color:var(--primary); margin:1.25rem 0 0.75rem 0; border-bottom:1px solid #E2E8F0; padding-bottom:0.35rem;">
                            3. Remuneración, Beneficios y Cuenta de Pago
                        </h4>
                        <div class="form-row">
                            <div class="form-group">
                                <label>Sueldo Base Mensual ($ CLP) *</label>
                                <input type="number" id="f_trab_sueldo" class="form-control" value="1200000">
                            </div>
                            <div class="form-group">
                                <label>Gratificación Legal *</label>
                                <select id="f_trab_gratificacion" class="form-control">
                                    <option value="Artículo 50 (25% mensual con tope legal de 4,75 IMM)" selected>Artículo 50 (25% mensual con tope 4,75 IMM)</option>
                                    <option value="Artículo 47 (30% de la utilidad líquida del ejercicio anual)">Artículo 47 (30% de la utilidad líquida)</option>
                                </select>
                            </div>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label>Asignación de Colación ($ CLP no remuneracional) *</label>
                                <input type="number" id="f_trab_colacion_monto" class="form-control" value="60000">
                            </div>
                            <div class="form-group">
                                <label>Asignación de Movilización ($ CLP no remuneracional) *</label>
                                <input type="number" id="f_trab_movilizacion_monto" class="form-control" value="40000">
                            </div>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label>Día de Pago de Remuneraciones *</label>
                                <input type="text" id="f_trab_dia_pago" class="form-control" value="Último día hábil de cada mes">
                            </div>
                            <div class="form-group">
                                <label>Datos Bancarios del Trabajador para Transferencia *</label>
                                <input type="text" id="f_trab_banco_datos" class="form-control" value="Banco de Chile - Cuenta Corriente N° 123-45678-90">
                            </div>
                        </div>

                        <div class="form-group">
                            <label>Otros Beneficios Adicionales Pactados (a, b, c — Opcional)</label>
                            <input type="text" id="f_trab_otros_beneficios" class="form-control" placeholder="Ej: a) Seguro complementario de salud; b) Bono de producción mensual; c) Ropa de trabajo y EPP">
                        </div>

                        <h4 style="font-size:0.95rem; font-weight:700; color:var(--primary); margin:1.25rem 0 0.75rem 0; border-bottom:1px solid #E2E8F0; padding-bottom:0.35rem;">
                            4. Previsión, Salud y Duración del Contrato
                        </h4>
                        <div class="form-row">
                            <div class="form-group">
                                <label>Institución Previsional (AFP) *</label>
                                <input type="text" id="f_trab_afp" class="form-control" value="AFP Habitat">
                            </div>
                            <div class="form-group">
                                <label>Institución de Salud (FONASA / ISAPRE) *</label>
                                <input type="text" id="f_trab_salud" class="form-control" value="FONASA Tramo D">
                            </div>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label>Modalidad de Duración *</label>
                                <select id="f_trab_duracion_tipo" class="form-control" onchange="toggleTrabajoDuracion()">
                                    <option value="Indefinida" selected>Indefinida</option>
                                    <option value="Plazo Fijo">Plazo Fijo</option>
                                    <option value="Por Obra o Faena">Por Obra o Faena Determinada</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Fecha de Inicio / Ingreso Efectivo *</label>
                                <input type="date" id="f_trab_fecha_inicio" class="form-control">
                            </div>
                        </div>
                        <div id="wrap_trab_plazo_fijo" style="display:none; background:#EFF6FF; border:1px solid #BFDBFE; border-radius:6px; padding:0.85rem; margin-top:0.5rem;">
                            <div class="form-row">
                                <div class="form-group" style="margin-bottom:0;">
                                    <label>Fecha de Término del Plazo Fijo *</label>
                                    <input type="date" id="f_trab_fecha_termino" class="form-control">
                                </div>
                                <div class="form-group" style="margin-bottom:0;">
                                    <label>Tope Legal Aplicable (Art. 159 N° 4 CdT)</label>
                                    <select id="f_trab_plazo_causal" class="form-control">
                                        <option value="1_ANO" selected>Regla General (Duración máxima 1 año)</option>
                                        <option value="2_ANOS">Gerente o Título Profesional/Técnico Superior (Hasta 2 años)</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                        <div class="form-group" style="margin-top:0.75rem;">
                            <label>Reglamento Interno de Orden, Higiene y Seguridad (RIOHS) *</label>
                            <select id="f_trab_riohs" class="form-control">
                                <option value="ENTREGA" selected>Existe en la empresa y se entrega ejemplar al Trabajador en este acto</option>
                                <option value="NO_APLICA">No exigible actualmente por dotación (aplica normativa laboral general)</option>
                            </select>
                        </div>
                    `;
                    break;

                case 'reconocimiento-deuda-pagare-privado':
                    fieldsHtml = `
                        <div style="background:#FEF3C7; border:1px solid #FDE68A; border-radius:6px; padding:0.8rem; margin-bottom:1.2rem; font-size:0.85rem; color:#92400E;">
                            <i class="fas fa-money-bill-wave"></i> <strong>Reconocimiento de Deuda y Compromiso de Pago (Ley N° 18.010)</strong>:
                            Selecciona la modalidad para estructurar la aceleración de cuotas, el tercero fiador y aval, o la confesión de deuda previa a juicio.
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Monto Total de la Deuda Reconocida ($ CLP) *</label>
                                <input type="number" id="f_deuda_total" class="form-control" value="3500000">
                            </div>
                            <div class="form-group">
                                <label>Número de Cuotas Mensuales Convenidas *</label>
                                <input type="number" id="f_deuda_cuotas" class="form-control" value="10" min="1">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Causa u Origen Lícito de la Deuda *</label>
                                <input type="text" id="f_deuda_causa" class="form-control" value="Saldo insoluto por compraventa de mercaderías, suministros y servicios comerciales">
                            </div>
                            <div class="form-group">
                                <label>Día de Vencimiento Mensual (1 al 31) *</label>
                                <input type="number" id="f_deuda_dia_pago" class="form-control" value="10" min="1" max="31">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Interés Penal por Mora (Ley N° 18.010) *</label>
                                <select id="f_deuda_interes" class="form-control">
                                    <option value="Interés Máximo Convencional fijado por la CMF" selected>Interés Máximo Convencional (CMF / Ley 18.010)</option>
                                    <option value="Interés Corriente para operaciones no reajustables">Interés Corriente para créditos comerciales</option>
                                    <option value="Sin intereses penales adicionales">Sin interés adicional en caso de mora</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Pagaré Notarial en Garantía *</label>
                                <select id="f_deuda_pagare" class="form-control">
                                    <option value="Con suscripción paralela de Pagaré a la vista a la orden del acreedor" selected>Con Pagaré a la vista en garantía (título ejecutivo)</option>
                                    <option value="Sin suscripción de pagaré paralelo">Solo reconocimiento privado sin pagaré</option>
                                </select>
                            </div>
                        </div>

                        <!-- Campos específicos para Opción B (Codeudor Solidario) -->
                        <div id="wrap_deuda_opcion_b" style="display:none; background:#FEFCE8; border:1px solid #FEF08A; border-radius:6px; padding:0.85rem; margin-top:1rem;">
                            <h5 style="font-size:0.9rem; font-weight:700; color:#854D0E; margin-bottom:0.5rem;">
                                <i class="fas fa-user-shield"></i> Individualización del Tercero Fiador, Aval y Codeudor Solidario
                            </h5>
                            <div class="form-row">
                                <div class="form-group">
                                    <label>Nombre Completo del Aval / Codeudor *</label>
                                    <input type="text" id="f_deuda_aval_nombre" class="form-control" value="Rodrigo Ignacio Morales Soto">
                                </div>
                                <div class="form-group">
                                    <label>RUT del Aval / Codeudor *</label>
                                    <input type="text" id="f_deuda_aval_rut" class="form-control" value="16.789.012-3">
                                </div>
                            </div>
                            <div class="form-row" style="margin-bottom:0;">
                                <div class="form-group">
                                    <label>Domicilio del Aval *</label>
                                    <input type="text" id="f_deuda_aval_domicilio" class="form-control" value="Av. Manquehue Norte 1200, Depto 502, Las Condes">
                                </div>
                                <div class="form-group">
                                    <label>Profesión y Estado Civil del Aval *</label>
                                    <input type="text" id="f_deuda_aval_prof" class="form-control" value="Empresario, casado en régimen de separación de bienes">
                                </div>
                            </div>
                        </div>

                        <!-- Campos específicos para Opción C (Transaccional Judicial / CPC) -->
                        <div id="wrap_deuda_opcion_c" style="display:none; background:#EFF6FF; border:1px solid #BFDBFE; border-radius:6px; padding:0.85rem; margin-top:1rem;">
                            <h5 style="font-size:0.9rem; font-weight:700; color:#1E40AF; margin-bottom:0.5rem;">
                                <i class="fas fa-gavel"></i> Estipulaciones Procesales para Cobro Ejecutivo Inmediato
                            </h5>
                            <div class="form-group" style="margin-bottom:0;">
                                <label>Pacto de Confesión Judicial y Notificación Electrónica (Art. 434 N° 5 CPC) *</label>
                                <input type="text" id="f_deuda_cpc_tribunal" class="form-control" value="Sometimiento expreso a gestión preparatoria de la vía ejecutiva de reconocimiento de firma y confesión de deuda ante Juzgados Civiles de Santiago">
                            </div>
                        </div>
                    `;
                    break;

                case 'declaracion-jurada-ingresos-informales':
                    fieldsHtml = `
                        <div style="background:#F0FDF4; border:1px solid #BBF7D0; border-radius:6px; padding:0.8rem; margin-bottom:1.2rem; font-size:0.85rem; color:#166534;">
                            <i class="fas fa-coins"></i> <strong>Declaración Jurada Simple de Ingresos (Independientes e Informales)</strong>:
                            Acreditación patrimonial de ingresos lícitos percibidos de forma autónoma o sin contrato laboral dependiente, con fe de juramento y apercibimiento penal.
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Actividad, Oficio o Rubro Generador de Ingresos *</label>
                                <input type="text" id="f_ingr_actividad" class="form-control" value="Comercio independiente, servicios técnicos y ventas autónomas">
                            </div>
                            <div class="form-group">
                                <label>Ingreso Promedio Mensual Líquido ($ CLP) *</label>
                                <input type="number" id="f_ingr_monto" class="form-control" value="950000">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Institución o Fin para el cual se Presenta *</label>
                                <input type="text" id="f_ingr_destino" class="form-control" value="Acreditación de solvencia económica para postulación a arriendo y créditos">
                            </div>
                            <div class="form-group">
                                <label>Tiempo Desarrollando la Actividad *</label>
                                <input type="text" id="f_ing_antiguedad" class="form-control" value="Más de 2 años de ejercicio continuo">
                            </div>
                        </div>

                        <!-- Campos específicos para Opción B (Familiar / Becas / FUAS) -->
                        <div id="wrap_f_ing_opcion_b" style="display:none; background:#EFF6FF; border:1px solid #BFDBFE; border-radius:6px; padding:0.85rem; margin-top:1rem;">
                            <h5 style="font-size:0.9rem; font-weight:700; color:#1E40AF; margin-bottom:0.5rem;">
                                <i class="fas fa-graduation-cap"></i> Acreditación Socioeconómica para Beneficios Estudiantiles y Subsidios
                            </h5>
                            <div class="form-row" style="margin-bottom:0;">
                                <div class="form-group">
                                    <label>Aporte al Sustento del Grupo Familiar *</label>
                                    <input type="text" id="f_ing_aporte_familiar" class="form-control" value="Sustentador principal del hogar, destinado íntegramente a alimentación, salud y educación de cargas">
                                </div>
                                <div class="form-group">
                                    <label>Programa o Beneficio Solicitado *</label>
                                    <input type="text" id="f_ing_programa_estatal" class="form-control" value="Acreditación socioeconómica para Formulario Único de Acreditación Socioeconómica (FUAS / Gratuidad) y JUNAEB">
                                </div>
                            </div>
                        </div>

                        <!-- Campos específicos para Opción C (Independiente con Transferencias y Costos) -->
                        <div id="wrap_f_ing_opcion_c" style="display:none; background:#FEFCE8; border:1px solid #FEF08A; border-radius:6px; padding:0.85rem; margin-top:1rem;">
                            <h5 style="font-size:0.9rem; font-weight:700; color:#854D0E; margin-bottom:0.5rem;">
                                <i class="fas fa-chart-line"></i> Respaldo Financiero, Depósitos y Costos Operativos
                            </h5>
                            <div class="form-row" style="margin-bottom:0;">
                                <div class="form-group">
                                    <label>Depósitos Bancarios / Transferencias Mensuales Brutas ($ CLP) *</label>
                                    <input type="text" id="f_ing_depositos" class="form-control" value="Abonos promedio mensuales de $1.400.000 CLP en cuenta bancaria acreditables con cartola">
                                </div>
                                <div class="form-group">
                                    <label>Costos Operativos y Margen Neto Estimado *</label>
                                    <input type="text" id="f_ing_costos" class="form-control" value="Costos operacionales de insumos de aprox. $450.000 CLP mensuales, arrojando un líquido disponible de $950.000 CLP">
                                </div>
                            </div>
                        </div>
                    `;
                    break;

                case 'poder-especial-privado':
                    fieldsHtml = `
                        <div style="background:#EFF6FF; border:1px solid #BFDBFE; border-radius:6px; padding:0.8rem; margin-bottom:1.2rem; font-size:0.85rem; color:#1E40AF;">
                            <i class="fas fa-file-signature"></i> <strong>Mandato y Poder Especial Privado (Arts. 2116 y ss. del Código Civil)</strong>:
                            Delegación solemne de representación legal con fijación de facultades delimitadas y vigencia acotada para trámites administrativos, vecinales o vehiculares.
                        </div>

                        <div class="form-group">
                            <label>Facultades y Gestiones Específicas Delegadas *</label>
                            <textarea id="f_poder_facultades" class="form-control" rows="3">Representar al mandante ante empresas de telecomunicaciones (WOM, Entel, Movistar, Claro), instituciones bancarias para trámites de mesón y cobro de vales vista menores a $1.500.000, retiro de encomiendas y correspondencia certificada en Correos de Chile, Chilexpress y Starken, gestiones municipales y obtención de certificados.</textarea>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Vigencia del Poder Especial *</label>
                                <select id="f_poder_vigencia" class="form-control">
                                    <option value="6 meses contados desde la firma digital" selected>6 Meses a contar de la firma</option>
                                    <option value="3 meses contados desde la firma digital">3 Meses a contar de la firma</option>
                                    <option value="1 año contados desde la firma digital">1 Año a contar de la firma</option>
                                    <option value="Válido exclusivamente para una única gestión específica">Para una única gestión específica</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Facultad de Delegar / Sustituir el Mandato *</label>
                                <select id="f_poder_delegar" class="form-control">
                                    <option value="Sin facultad de delegación ni sustitución en terceros" selected>No permite delegar en terceros (personalísimo)</option>
                                    <option value="Con facultad expresa de delegar en terceros">Permite delegar o sustituir en terceros</option>
                                </select>
                            </div>
                        </div>

                        <div class="form-group">
                            <label>Rendición de Cuentas y Responsabilidad Civil *</label>
                            <input type="text" id="f_poder_cuentas" class="form-control" value="El mandatario responderá de culpa leve conforme al Art. 2129 del Código Civil y rendirá cuenta detallada de su gestión al término del encargo">
                        </div>

                        <!-- Campos específicos para Opción B (Asamblea Copropietarios Ley 21.442) -->
                        <div id="wrap_poder_opcion_b" style="display:none; background:#EFF6FF; border:1px solid #BFDBFE; border-radius:6px; padding:0.85rem; margin-top:1rem;">
                            <h5 style="font-size:0.9rem; font-weight:700; color:#1E40AF; margin-bottom:0.5rem;">
                                <i class="fas fa-building"></i> Individualización de la Unidad y Asamblea de Copropietarios (Ley N° 21.442)
                            </h5>
                            <div class="form-row">
                                <div class="form-group">
                                    <label>Condominio / Edificio y Dirección *</label>
                                    <input type="text" id="f_poder_edificio" class="form-control" value="Comunidad Edificio Nueva Providencia, Av. Providencia 1234">
                                </div>
                                <div class="form-group">
                                    <label>Unidad / Departamento / Bodega y Estacionamiento *</label>
                                    <input type="text" id="f_poder_unidad" class="form-control" value="Departamento 402, Bodega 12 y Estacionamiento 45">
                                </div>
                            </div>
                            <div class="form-group" style="margin-bottom:0;">
                                <label>Tipo de Asamblea y Facultades de Voto *</label>
                                <input type="text" id="f_poder_asamblea_tipo" class="form-control" value="Voz y voto pleno para asamblea ordinaria o extraordinaria, aprobación de cuentas, elección de Comité de Administración y modificación de gastos comunes">
                            </div>
                        </div>

                        <!-- Campos específicos para Opción C (Trámites Vehiculares / Registro Civil / PRT) -->
                        <div id="wrap_poder_opcion_c" style="display:none; background:#FEFCE8; border:1px solid #FEF08A; border-radius:6px; padding:0.85rem; margin-top:1rem;">
                            <h5 style="font-size:0.9rem; font-weight:700; color:#854D0E; margin-bottom:0.5rem;">
                                <i class="fas fa-car"></i> Individualización del Vehículo Motorizado
                            </h5>
                            <div class="form-row">
                                <div class="form-group">
                                    <label>Placa Patente Única (PPU) *</label>
                                    <input type="text" id="f_poder_auto_patente" class="form-control" value="BB-CC-34">
                                </div>
                                <div class="form-group">
                                    <label>Marca, Modelo y Año del Vehículo *</label>
                                    <input type="text" id="f_poder_auto_datos" class="form-control" value="Toyota RAV4 2.5 Automático, Año 2022">
                                </div>
                            </div>
                            <div class="form-group" style="margin-bottom:0;">
                                <label>Trámites Vehiculares Habilitados *</label>
                                <input type="text" id="f_poder_auto_tramites" class="form-control" value="Obtención de duplicado de Certificado de Anotaciones Vigentes (CAV), duplicado de placas patentes en Registro Civil, ingreso a Planta de Revisión Técnica (PRT) y retiro de SOAP/Permiso de Circulación">
                            </div>
                        </div>
                    `;
                    break;

                case 'autorizacion-domicilio-tributario-sii':
                    fieldsHtml = `
                        <div style="background:#F0FDF4; border:1px solid #BBF7D0; border-radius:6px; padding:0.8rem; margin-bottom:1.2rem; font-size:0.85rem; color:#166534;">
                            <i class="fas fa-landmark"></i> <strong>Acreditación de Domicilio Tributario ante el SII (Circular N° 31/2007 SII)</strong>:
                            Autorización formal del inmueble para inicio de actividades, timbraje, facturación electrónica y verificación de actividad.
                        </div>

                        <div class="form-group">
                            <label>Dirección Exacta del Inmueble (Calle, Número, Oficina/Depto, Comuna y Ciudad) *</label>
                            <input type="text" id="f_sii_direccion" class="form-control" value="Av. Andrés Bello 2711, Piso 8, Oficina 802, Las Condes, Santiago">
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Rol de Avalúo Fiscal del Inmueble (SII) *</label>
                                <input type="text" id="f_sii_rol" class="form-control" value="1234-56 de Las Condes">
                            </div>
                            <div class="form-group">
                                <label>Destino o Finalidad Autorizada *</label>
                                <input type="text" id="f_sii_destino" class="form-control" value="Domicilio tributario, comercial, postal y administrativo exclusivo">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Vigencia de la Autorización *</label>
                                <select id="f_sii_vigencia" class="form-control">
                                    <option value="Indefinida mientras subsista el giro de la sociedad" selected>Indefinida (estándar para inicio de actividades)</option>
                                    <option value="1 año renovable tácita y automáticamente">1 Año renovable automáticamente</option>
                                    <option value="2 años renovables">2 Años renovables</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Procedimiento de Revocación / Restitución *</label>
                                <input type="text" id="f_sii_restitucion" class="form-control" value="Aviso escrito previo de 60 días corridos para que la empresa traslade su domicilio tributario en el SII">
                            </div>
                        </div>

                        <!-- Campos específicos para Opción B (Co-Work / Subarrendamiento) -->
                        <div id="wrap_sii_opcion_b" style="display:none; background:#EFF6FF; border:1px solid #BFDBFE; border-radius:6px; padding:0.85rem; margin-top:1rem;">
                            <h5 style="font-size:0.9rem; font-weight:700; color:#1E40AF; margin-bottom:0.5rem;">
                                <i class="fas fa-building"></i> Datos de la Administración del Co-Work / Centro de Negocios
                            </h5>
                            <div class="form-row" style="margin-bottom:0;">
                                <div class="form-group">
                                    <label>Facultad Expresa de Ceder Domicilio Tributario *</label>
                                    <input type="text" id="f_sii_facultad_cowork" class="form-control" value="Facultad expresa según contrato de arrendamiento matriz y estatutos del centro de negocios">
                                </div>
                                <div class="form-group">
                                    <label>Servicios de Oficina Virtual Incluidos *</label>
                                    <input type="text" id="f_sii_servicios_virtual" class="form-control" value="Recepción de correspondencia postal, notificación del SII y uso de salas de reuniones">
                                </div>
                            </div>
                        </div>

                        <!-- Campos específicos para Opción C (Declaración Unipersonal Propietario) -->
                        <div id="wrap_sii_opcion_c" style="display:none; background:#FEFCE8; border:1px solid #FEF08A; border-radius:6px; padding:0.85rem; margin-top:1rem;">
                            <h5 style="font-size:0.9rem; font-weight:700; color:#854D0E; margin-bottom:0.5rem;">
                                <i class="fas fa-file-signature"></i> Declaración Solemne Unipersonal ante el SII
                            </h5>
                            <div class="form-group" style="margin-bottom:0;">
                                <label>Apercibimiento Penal por Falsedad (Art. 210 Código Penal) *</label>
                                <input type="text" id="f_sii_apercibimiento" class="form-control" value="Bajo fe de juramento y apercibimiento del Art. 210 del Código Penal en caso de falsedad en declaración jurada ante la autoridad tributaria">
                            </div>
                        </div>
                    `;
                    break;

                default:
                    // Genérico para reconocimiento de deuda, poderes, contrato trabajo, etc.
                    fieldsHtml = `
                        <div class="form-group">
                            <label>Materia u Objeto Principal del Instrumento *</label>
                            <input type="text" id="f_gen_objeto" class="form-control" value="Celebración de acuerdo y compromiso voluntario entre las partes">
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label>Monto o Compromiso ($ CLP o UF)</label>
                                <input type="text" id="f_gen_monto" class="form-control" value="$1.000.000 CLP">
                            </div>
                            <div class="form-group">
                                <label>Plazo de Cumplimiento / Vigencia</label>
                                <input type="text" id="f_gen_plazo" class="form-control" value="12 Meses">
                            </div>
                        </div>
                    `;
                    break;
            }

            specificWrap.innerHTML = fieldsHtml;

            // Fecha por defecto hoy
            const today = new Date().toISOString().split('T')[0];
            const dateInputs = specificWrap.querySelectorAll('input[type="date"]');
            dateInputs.forEach(d => { if (!d.value) d.value = today; });
        }

        function bindUniversalPreviewSync() {
            const form = document.getElementById('universalWizardForm');
            if (form) {
                form.addEventListener('input', updateUniversalPreview);
                form.addEventListener('change', updateUniversalPreview);
            }
        }

        function updateUniversalPreview() {
            const nomA = document.getElementById('f_parte_a_nombre')?.value || 'Juan Andrés Pérez González';
            const rutA = document.getElementById('f_parte_a_rut')?.value || '12.345.678-5';
            const civilA = document.getElementById('f_parte_a_civil')?.value || 'chileno, soltero';
            const profA = document.getElementById('f_parte_a_profesion')?.value || 'Ingeniero Comercial';
            const domA = document.getElementById('f_parte_a_domicilio')?.value || 'Av. Providencia 1234, Depto 402';
            const comA = document.getElementById('f_parte_a_comuna')?.value || 'Providencia, Santiago';

            const nomB = document.getElementById('f_parte_b_nombre')?.value || 'María José Valenzuela';
            const rutB = document.getElementById('f_parte_b_rut')?.value || '15.444.555-6';
            const civilB = document.getElementById('f_parte_b_civil')?.value || 'chilena, soltera';
            const profB = document.getElementById('f_parte_b_profesion')?.value || 'Abogada';
            const domB = document.getElementById('f_parte_b_domicilio')?.value || 'Av. Apoquindo 4500, Depto 801, Las Condes';
            const comB = document.getElementById('f_parte_b_comuna')?.value || 'Las Condes, Santiago';
            const emailA = document.getElementById('f_parte_a_email')?.value || 'contacto@empresa.cl';
            const telA = document.getElementById('f_parte_a_tel')?.value || '+56 9 1234 5678';
            const emailB = document.getElementById('f_parte_b_email')?.value || 'trabajador@correo.cl';
            const telB = document.getElementById('f_parte_b_tel')?.value || '+56 9 8765 4321';

            // Identificación y Representación Legal Dinámica
            const esRepA_chk = document.getElementById('f_parte_a_es_rep')?.checked;
            const empNomA = document.getElementById('f_parte_a_empresa_nombre')?.value || '';
            const empRutA = document.getElementById('f_parte_a_empresa_rut')?.value || '';
            const repA_clausula = esRepA_chk ? `, en representación convencional y legal de <span class="highlight-var" style="font-weight:700;">${escapeHtml(empNomA || 'Empresa Representada')}</span>, RUT N° <span class="highlight-var">${escapeHtml(empRutA || '76.XXX.XXX-X')}</span>` : '';

            const esRepB_chk = document.getElementById('f_parte_b_es_rep')?.checked;
            const empNomB = document.getElementById('f_parte_b_empresa_nombre')?.value || '';
            const empRutB = document.getElementById('f_parte_b_empresa_rut')?.value || '';
            const repB_clausula = esRepB_chk ? `, en representación convencional y legal de <span class="highlight-var" style="font-weight:700;">${escapeHtml(empNomB || 'Empresa Representada')}</span>, RUT N° <span class="highlight-var">${escapeHtml(empRutB || '76.XXX.XXX-X')}</span>` : '';

            const tipoDocA = document.getElementById('f_parte_a_tipo_doc')?.value || 'RUT';
            const docA_label = tipoDocA === 'PASAPORTE' ? 'pasaporte extranjero' : 'cédula nacional de identidad';
            const tipoDocB = document.getElementById('f_parte_b_tipo_doc')?.value || 'RUT';
            const docB_label = tipoDocB === 'PASAPORTE' ? 'pasaporte extranjero' : 'cédula nacional de identidad';

            // Actualizar firmas visuales
            const pvSignA = document.getElementById('pv_sign_parte_a');
            if (pvSignA) {
                const repA = document.getElementById('f_parte_a_es_rep')?.checked ? ` (en rep. de ${document.getElementById('f_parte_a_empresa_nombre')?.value || 'Empresa'})` : '';
                pvSignA.innerText = nomA + repA;
            }
            const pvSignB = document.getElementById('pv_sign_parte_b');
            if (pvSignB) {
                const repB = document.getElementById('f_parte_b_es_rep')?.checked ? ` (en rep. de ${document.getElementById('f_parte_b_empresa_nombre')?.value || 'Empresa'})` : '';
                pvSignB.innerText = nomB + repB;
            }

            const bodyContainer = document.getElementById('pv_dynamic_body_content');
            if (!bodyContainer) return;

            let html = '';

            if (isUnipersonal) {
                html = `
                    <p>En la ciudad de Santiago, República de Chile, a ${new Date().toLocaleDateString('es-CL')}, comparece Don/Doña <span class="highlight-var">${escapeHtml(nomA)}</span>, de nacionalidad y estado civil <span class="highlight-var">${escapeHtml(civilA)}</span>, profesión u oficio <span class="highlight-var">${escapeHtml(profA)}</span>, cédula nacional de identidad número <span class="highlight-var">${escapeHtml(rutA)}</span>, domiciliado en <span class="highlight-var">${escapeHtml(domA)}</span>, comuna de <span class="highlight-var">${escapeHtml(comA)}</span>, quien en pleno ejercicio de sus derechos civiles y facultades viene en declarar libre y solemnemente lo siguiente:</p>
                `;
                if (CURRENT_TEMPLATE.slug === 'declaracion-jurada-residencia') {
                    const modRes = document.getElementById('f_res_modalidad')?.value || 'opcion_a';
                    const declDom = document.getElementById('f_decl_domicilio')?.value || domA;
                    const declFin = document.getElementById('f_decl_destino')?.value || 'fines pertinentes';
                    const antiguedad = document.getElementById('f_res_antiguedad')?.value || 'Más de 3 años continuos';

                    if (modRes === 'opcion_b') {
                        // Opción B: Familiar / Acreditación de Carga para Becas y Asignaciones (5 Cláusulas)
                        const cargas = document.getElementById('f_res_cargas')?.value || 'Cónyuge y cargas familiares acreditadas';
                        const prog = document.getElementById('f_res_programa')?.value || 'Beneficios estudiantiles FUAS y gratuidad';

                        html += `
                            <div class="preview-clause-title">CLÁUSULA PRIMERA: FIJACIÓN SOLEMNE DE DOMICILIO FAMILIAR</div>
                            <p>El declarante acredita bajo juramento que su morada habitual y residencia principal familiar corresponde al inmueble ubicado en: <span class="highlight-var" style="font-weight:600;">${escapeHtml(declDom)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA SEGUNDA: TIEMPO DE RESIDENCIA CONTINUA</div>
                            <p>Que habita dicho hogar en forma continua e ininterrumpida por un lapso no inferior a: <span class="highlight-var">${escapeHtml(antiguedad)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA TERCERA: COHABITACIÓN Y CARGAS FAMILIARES DEL HOGAR</div>
                            <p>Se deja expresa constancia de que en el domicilio residen bajo el mismo techo y bajo su sustento económico las siguientes cargas: <span class="highlight-var" style="font-weight:600;">${escapeHtml(cargas)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA CUARTA: DESTINO EXCLUSIVO PARA POSTULACIÓN A BENEFICIOS ESTATALES</div>
                            <p>La presente declaración se emite para los fines exclusivos de: <span class="highlight-var">${escapeHtml(prog)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA QUINTA: FE PÚBLICA Y RESPONSABILIDAD PENAL (ART. 210 CP)</div>
                            <p>El declarante asume plena responsabilidad legal sobre la exactitud de lo expresado, conociendo las sanciones penales contempladas en el artículo 210 del Código Penal en caso de falsedad en declaración jurada ante instituciones públicas.</p>
                        `;
                    } else if (modRes === 'opcion_c') {
                        // Opción C: Independiente con Respaldo de Movimientos y Arriendo (5 Cláusulas)
                        const serv = document.getElementById('f_res_servicios')?.value || 'Arrendatario con servicios a su nombre';
                        const banco = document.getElementById('f_res_banco')?.value || 'Acreditación ante instituciones financieras';

                        html += `
                            <div class="preview-clause-title">CLÁUSULA PRIMERA: ACREDITACIÓN DE MORADA Y DOMICILIO EFECTIVO</div>
                            <p>Que el declarante tiene su asiento legal y domicilio efectivo en la propiedad de: <span class="highlight-var" style="font-weight:600;">${escapeHtml(declDom)}</span>, con residencia de <span class="highlight-var">${escapeHtml(antiguedad)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA SEGUNDA: CALIDAD DE OCUPACIÓN Y SUMINISTROS BÁSICOS</div>
                            <p>Que detenta la ocupación del inmueble en calidad de: <span class="highlight-var" style="font-weight:600;">${escapeHtml(serv)}</span>, encontrándose las cuentas domiciliarias al día.</p>

                            <div class="preview-clause-title">CLÁUSULA TERCERA: DESTINO COMERCIAL Y FINANCIERO</div>
                            <p>La presente declaración jurada se otorga con destino a: <span class="highlight-var">${escapeHtml(banco)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA CUARTA: CORRESPONDENCIA Y NOTIFICACIONES</div>
                            <p>El declarante designa dicho domicilio como válido para la recepción de toda correspondencia bancaria, notificaciones y requerimientos legales emanados del trámite.</p>

                            <div class="preview-clause-title">CLÁUSULA QUINTA: DECLARACIÓN SOLEMNE Y APERCIBIMIENTO LEGAL</div>
                            <p>El declarante sostiene bajo fe de juramento la veracidad incondicional de los antecedentes expuestos, sometiéndose a las prescripciones legales del Art. 210 del Código Penal chileno.</p>
                        `;
                    } else {
                        // Opción A: Estándar Notarial con Apercibimiento Penal Art. 210 CP (4 Cláusulas - Recomendado)
                        html += `
                            <div class="preview-clause-title">CLÁUSULA PRIMERA: DECLARACIÓN SOLEMNE BAJO JURAMENTO</div>
                            <p>El compareciente individualizado en la comparecencia declara libre, espontáneamente y bajo fe de juramento de decir verdad ante las leyes de la República de Chile.</p>

                            <div class="preview-clause-title">CLÁUSULA SEGUNDA: FIJACIÓN Y ACREDITACIÓN DE RESIDENCIA HABITUAL</div>
                            <p>Que su residencia fija, permanente y morada habitual corresponde a la ubicada en: <span class="highlight-var" style="font-weight:600;">${escapeHtml(declDom)}</span>, donde habita en forma continua desde hace: <span class="highlight-var">${escapeHtml(antiguedad)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA TERCERA: DESTINO Y FINALIDAD DEL INSTRUMENTO</div>
                            <p>Que la presente declaración jurada se extiende para ser presentada ante: <span class="highlight-var" style="font-weight:600;">${escapeHtml(declFin)}</span>, para los efectos legales y administrativos a que haya lugar.</p>

                            <div class="preview-clause-title">CLÁUSULA CUARTA: APERCIBIMIENTO PENAL POR FALSO TESTIMONIO (ART. 210 CP)</div>
                            <p>El declarante manifiesta tener pleno y cabal conocimiento de que prestar declaración jurada falsa ante la autoridad o para efectos públicos constituye delito penado por el Artículo 210 del Código Penal chileno con penas de presidio menor y multas legales, ratificando la autenticidad íntegra de sus dichos mediante firma digital de plena validez probatoria (Ley N° 19.799).</p>
                        `;
                    }
                } else if (CURRENT_TEMPLATE.slug === 'salvoconducto-mudanza') {
                    const modMud = document.getElementById('f_mud_modalidad')?.value || 'opcion_a';
                    const origen = document.getElementById('f_mud_origen')?.value || 'Av. Grecia 1234, Depto 301, Ñuñoa, Santiago';
                    const destino = document.getElementById('f_mud_destino')?.value || 'Av. El Bosque 567, Reñaca, Viña del Mar';
                    const fechaMud = document.getElementById('f_mud_fecha')?.value || 'Fecha acordada';
                    const calidad = document.getElementById('f_mud_calidad_inmueble')?.value || 'Propietario legítimo del inmueble de origen';
                    const vehiculo = document.getElementById('f_mud_vehiculo')?.value || 'Camión de carga';
                    const chofer = document.getElementById('f_mud_conductor')?.value || 'Empresa de flete / Conductor autorizado';
                    const impedimentos = document.getElementById('f_mud_impedimentos')?.value || 'Sin orden judicial, embargo ni deuda de arriendo';

                    if (modMud === 'opcion_b') {
                        // Opción B: Interregional de Larga Distancia con Declaración de Carga (6 Cláusulas)
                        const bultos = document.getElementById('f_mud_bultos')?.value || 'Muebles de hogar y electrodomésticos';
                        const ruta = document.getElementById('f_mud_ruta')?.value || 'Ruta carretera interregional';
                        const sag = document.getElementById('f_mud_sag')?.value || 'Carga libre de productos agropecuarios restringidos';

                        html += `
                            <div class="preview-clause-title">CLÁUSULA PRIMERA: COMPARECENCIA Y CALIDAD JURÍDICA DEL DECLARANTE</div>
                            <p>Don/Doña <span class="highlight-var">${escapeHtml(nomA)}</span>, cédula de identidad N° <span class="highlight-var">${escapeHtml(rutA)}</span>, declara bajo fe de juramento ser: <strong><span class="highlight-var">${escapeHtml(calidad)}</span></strong> respecto del inmueble de origen.</p>

                            <div class="preview-clause-title">CLÁUSULA SEGUNDA: ITINERARIO INTERREGIONAL Y FECHA DE TRASLADO</div>
                            <p>El traslado de muebles, electrodomésticos y efectos personales se efectuará desde el inmueble de origen ubicado en <span class="highlight-var" style="font-weight:600;">${escapeHtml(origen)}</span> con destino definitivo a <span class="highlight-var" style="font-weight:600;">${escapeHtml(destino)}</span>, programado para el: <span class="highlight-var">${escapeHtml(fechaMud)}</span>, a través del trayecto vial: <span class="highlight-var">${escapeHtml(ruta)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA TERCERA: IDENTIFICACIÓN DEL VEHÍCULO DE TRANSPORTE Y CHOFER</div>
                            <p>El flete y transporte de la carga será ejecutado mediante el móvil: <span class="highlight-var" style="font-weight:600;">${escapeHtml(vehiculo)}</span>, a cargo del transportista/conductor: <span class="highlight-var">${escapeHtml(chofer)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA CUARTA: DESGLOSE DETALLADO DE BULTOS Y EFECTOS DECLARADOS</div>
                            <p>La carga transportada comprende estrictamente los siguientes enseres y bienes domésticos de propiedad del declarante:<br>
                            <span class="highlight-var" style="white-space:pre-line;">${escapeHtml(bultos)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA QUINTA: CUMPLIMIENTO SANITARIO, ADUANAS Y SAG</div>
                            <p>De conformidad a las regulaciones de barreras sanitarias y control fitozoosanitario interregional: <span class="highlight-var">${escapeHtml(sag)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA SEXTA: INEXISTENCIA DE IMPEDIMENTOS Y VALOR ANTE CARABINEROS (LEY 20.227)</div>
                            <p>El declarante reitera bajo juramento que: <span class="highlight-var">${escapeHtml(impedimentos)}</span>, extendiéndose el presente instrumento con valor de salvoconducto oficial ante Carabineros de Chile, inspectores fiscales y autoridades competentes.</p>
                        `;
                    } else if (modMud === 'opcion_c') {
                        // Opción C: Mudanza Corporativa / Traslado de Oficinas y Bienes de Capital (5 Cláusulas)
                        const datosEmp = document.getElementById('f_mud_empresa_datos')?.value || 'Razón social y sucursales de la empresa';
                        const equipTi = document.getElementById('f_mud_ti_equipos')?.value || 'Equipamiento informático e infraestructura TI';
                        const archCont = document.getElementById('f_mud_archivos')?.value || 'Archivos de oficina y documentación contable';

                        html += `
                            <div class="preview-clause-title">CLÁUSULA PRIMERA: PERSONERÍA Y TITULARIDAD DE ACTIVOS</div>
                            <p>El declarante comparece en representación de la entidad: <span class="highlight-var" style="font-weight:700; color:#0F2A4A;">${escapeHtml(datosEmp)}</span>, declarando ser legítima propietaria de los activos, equipos y mobiliario que se trasladan.</p>

                            <div class="preview-clause-title">CLÁUSULA SEGUNDA: SUCURSALES DE ORIGEN, DESTINO Y CALENDARIO</div>
                            <p>El traslado corporativo se realiza desde las oficinas ubicadas en <span class="highlight-var" style="font-weight:600;">${escapeHtml(origen)}</span> hacia las dependencias de <span class="highlight-var" style="font-weight:600;">${escapeHtml(destino)}</span>, durante la jornada de: <span class="highlight-var">${escapeHtml(fechaMud)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA TERCERA: INVENTARIO DE INFRAESTRUCTURA TI Y MOBILIARIO</div>
                            <p>La carga transportada está constituida por bienes de oficina y equipamiento tecnológico de la empresa:<br>
                            - <strong>Equipamiento TI y Servidores:</strong> <span class="highlight-var">${escapeHtml(equipTi)}</span>.<br>
                            - <strong>Archivos y Libros Contables:</strong> <span class="highlight-var">${escapeHtml(archCont)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA CUARTA: LOGÍSTICA DE TRANSPORTE Y GUÍAS DE TRASLADO</div>
                            <p>El porteo es realizado por el vehículo: <span class="highlight-var" style="font-weight:600;">${escapeHtml(vehiculo)}</span>, conducido por: <span class="highlight-var">${escapeHtml(chofer)}</span>, acompañándose la correspondiente Guía de Despacho de Traslado Interno sin venta conforme a las normativas del SII.</p>

                            <div class="preview-clause-title">CLÁUSULA QUINTA: INEXISTENCIA DE EMBARGOS Y ACREDITACIÓN LEY N° 20.227</div>
                            <p>La empresa y su compareciente declaran bajo fe de juramento que: <span class="highlight-var">${escapeHtml(impedimentos)}</span>, siendo un instrumento válido y vinculante para su exhibición ante la fuerza pública (Carabineros de Chile) e inspectores del Ministerio de Transportes.</p>
                        `;
                    } else {
                        // Opción A: Formato Ley 20.227 con Acreditación de Dominio / No Impedimento (5 Cláusulas - Recomendado)
                        html += `
                            <div class="preview-clause-title">CLÁUSULA PRIMERA: DECLARACIÓN BAJO FE DE JURAMENTO Y CALIDAD JURÍDICA</div>
                            <p>Don/Doña <span class="highlight-var">${escapeHtml(nomA)}</span>, cédula nacional de identidad número <span class="highlight-var">${escapeHtml(rutA)}</span>, expone bajo fe de juramento ser: <strong><span class="highlight-var">${escapeHtml(calidad)}</span></strong> respecto de la vivienda o recinto desde donde se efectúa el cambio de domicilio.</p>

                            <div class="preview-clause-title">CLÁUSULA SEGUNDA: DOMICILIOS DE ORIGEN Y DESTINO</div>
                            <p>El declarante fija expresamente el punto de partida del traslado de sus muebles y enseres de hogar en: <span class="highlight-var" style="font-weight:600;">${escapeHtml(origen)}</span>, siendo el lugar de destino y nueva residencia: <span class="highlight-var" style="font-weight:600;">${escapeHtml(destino)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA TERCERA: FECHA Y CONDICIONES DE LA MUDANZA</div>
                            <p>La operación de traslado material de los enseres se desarrollará el día: <span class="highlight-var" style="font-weight:600;">${escapeHtml(fechaMud)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA CUARTA: MEDIO DE TRANSPORTE Y OPERADOR DEL FLETE</div>
                            <p>El transporte de los bienes corporales muebles será llevado a cabo por el móvil de carga: <span class="highlight-var" style="font-weight:600;">${escapeHtml(vehiculo)}</span>, conducido y operado por: <span class="highlight-var">${escapeHtml(chofer)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA QUINTA: INEXISTENCIA DE IMPEDIMENTOS LEGALES Y SALVOCONDUCTO (LEY N° 20.227)</div>
                            <p>En cumplimiento a lo prescrito en los artículos 1°, 2°, 3° y 4° de la Ley N° 20.227, el declarante acredita y sostiene solemnemente: <span class="highlight-var" style="color:#059669; font-weight:600;">${escapeHtml(impedimentos)}</span>. Este documento constituye acreditación legal plena y salvoconducto habilitante para ser exhibido ante Carabineros de Chile durante el trayecto.</p>
                        `;
                    }
                } else if (CURRENT_TEMPLATE.slug === 'declaracion-jurada-ingresos-informales') {
                    const modIng = document.getElementById('f_ing_modalidad')?.value || 'opcion_a';
                    const activ = document.getElementById('f_ingr_actividad')?.value || 'Actividades comerciales independientes';
                    const montIng = document.getElementById('f_ingr_monto')?.value || '950000';
                    const destIng = document.getElementById('f_ingr_destino')?.value || 'fines pertinentes';
                    const antigIng = document.getElementById('f_ing_antiguedad')?.value || 'Más de 2 años de ejercicio continuo';
                    const ingFmt = new Intl.NumberFormat('es-CL').format(montIng);

                    if (modIng === 'opcion_b') {
                        // Opción B: Familiar / Acreditación de Carga para Becas y Asignaciones (5 Cláusulas)
                        const aporte = document.getElementById('f_ing_aporte_familiar')?.value || 'Sustentador principal del hogar destinado a educación y salud de cargas';
                        const progEst = document.getElementById('f_ing_programa_estatal')?.value || 'FUAS / Gratuidad y beneficios socioeconómicos estatales';

                        html += `
                            <div class="preview-clause-title">CLÁUSULA PRIMERA: DECLARACIÓN SOLEMNE DE ORIGEN DE FONDOS</div>
                            <p>El compareciente expone bajo fe de juramento que percibe ingresos económicos autónomos derivados de: <span class="highlight-var" style="font-weight:600;">${escapeHtml(activ)}</span>, actividad que realiza en forma lícita y constante desde hace: <span class="highlight-var">${escapeHtml(antigIng)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA SEGUNDA: CUANTIFICACIÓN MENSUAL DEL INGRESO PERCIBIDO</div>
                            <p>Que dichos ingresos corresponden a un promedio líquido mensual disponible de: <span class="highlight-var" style="font-weight:700; color:#0F2A4A;">$${ingFmt} CLP</span>, sin contar con liquidaciones de sueldo patronales bajo contrato de subordinación.</p>

                            <div class="preview-clause-title">CLÁUSULA TERCERA: DESTINACIÓN AL SUSTENTO FAMILIAR Y CARGAS</div>
                            <p>Que los recursos percibidos se destinan prioritariamente a: <span class="highlight-var">${escapeHtml(aporte)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA CUARTA: FINALIDAD SOCIOECONÓMICA Y BENEFICIOS ESTATALES</div>
                            <p>La presente declaración jurada se suscribe a efectos de: <span class="highlight-var">${escapeHtml(progEst)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA QUINTA: FE PÚBLICA Y RESPONSABILIDAD PENAL (ART. 210 CP)</div>
                            <p>El declarante declara bajo juramento que los antecedentes declarados son íntegramente verídicos, conociendo las sanciones penales de presidio menor y multas contempladas en el artículo 210 del Código Penal en caso de perjurio ante organismos del Estado.</p>
                        `;
                    } else if (modIng === 'opcion_c') {
                        // Opción C: Independiente con Respaldo de Movimientos y Transferencias (5 Cláusulas)
                        const dep = document.getElementById('f_ing_depositos')?.value || 'Abonos y transferencias bancarias mensuales';
                        const costos = document.getElementById('f_ing_costos')?.value || 'Costos operativos y margen líquido';

                        html += `
                            <div class="preview-clause-title">CLÁUSULA PRIMERA: ACTIVIDAD INDEPENDIENTE Y TRAYECTORIA</div>
                            <p>El declarante expone bajo juramento desempeñar de manera autónoma el rubro de: <span class="highlight-var" style="font-weight:600;">${escapeHtml(activ)}</span> con una antigüedad verificable de <span class="highlight-var">${escapeHtml(antigIng)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA SEGUNDA: FLUJO BRUTO DE INGRESOS Y TRANSFERENCIAS</div>
                            <p>Declara percibir abonos mediante transferencias electrónicas y depósitos bancarios conforme a: <span class="highlight-var" style="font-weight:600;">${escapeHtml(dep)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA TERCERA: COSTOS OPERATIVOS Y LÍQUIDO DISPONIBLE</div>
                            <p>Deducidos los gastos operacionales e insumos: <span class="highlight-var">${escapeHtml(costos)}</span>, fijando un ingreso neto mensual de: <span class="highlight-var" style="font-weight:700; color:#0F2A4A;">$${ingFmt} CLP</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA CUARTA: DESTINO FINANCIERO O ARRENDATICIO</div>
                            <p>El instrumento se extiende para acreditar solvencia económica ante: <span class="highlight-var">${escapeHtml(destIng)}</span>, autorizando el cruce de información respectivo.</p>

                            <div class="preview-clause-title">CLÁUSULA QUINTA: VALOR PROBATORIO Y RESPONSABILIDAD PENAL</div>
                            <p>Se asume plena responsabilidad civil y penal sobre la legitimidad de las cifras declaradas conforme al Art. 210 del Código Penal chileno, ratificando su suscripción digital fehaciente (Ley N° 19.799).</p>
                        `;
                    } else {
                        // Opción A: Estándar Notarial con Apercibimiento Penal Art. 210 CP (4 Cláusulas - Recomendado)
                        html += `
                            <div class="preview-clause-title">CLÁUSULA PRIMERA: DECLARACIÓN SOLEMNE BAJO FE DE JURAMENTO</div>
                            <p>El declarante comparece libre, voluntariamente y bajo juramento de decir verdad ante las leyes de la República de Chile.</p>

                            <div class="preview-clause-title">CLÁUSULA SEGUNDA: DECLARACIÓN DE ACTIVIDADES E INGRESOS PERCIBIDOS</div>
                            <p>Que percibe legítimamente ingresos de carácter autónomo o independiente derivados de: <span class="highlight-var" style="font-weight:600;">${escapeHtml(activ)}</span> por un promedio mensual líquido de: <span class="highlight-var" style="font-weight:700; color:#0F2A4A;">$${ingFmt} CLP</span>, careciendo de relación de dependencia laboral subordinada.</p>

                            <div class="preview-clause-title">CLÁUSULA TERCERA: DESTINO Y FINALIDAD DEL DOCUMENTO</div>
                            <p>Que la presente declaración jurada se otorga exclusivamente para ser presentada ante: <span class="highlight-var" style="font-weight:600;">${escapeHtml(destIng)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA CUARTA: APERCIBIMIENTO LEGAL Y RESPONSABILIDAD PENAL (ART. 210 CP)</div>
                            <p>El declarante manifiesta tener pleno conocimiento de que mentir o falsear antecedentes en una declaración jurada constituye delito de perjurio sancionado por el Artículo 210 del Código Penal con penas de privación de libertad e inhabilidades legales, ratificando la total veracidad de sus dichos mediante firma electrónica (Ley N° 19.799).</p>
                        `;
                    }
                }
            } else {
                const bilateralRolesMap = {
                    'contrato-arriendo-ley-21461': ['el Arrendador', 'el Arrendatario'],
                    'promesa-compraventa-inmueble': ['la Parte Promitente Vendedora', 'la Parte Promitente Compradora'],
                    'contrato-individual-trabajo': ['el Empleador', 'el Trabajador'],
                    'anexo-modificacion-contrato': ['el Empleador', 'el Trabajador'],
                    'pacto-horas-extraordinarias': ['el Empleador', 'el Trabajador'],
                    'comprobante-feriado-legal': ['el Empleador', 'el Trabajador'],
                    'carta-amonestacion': ['el Empleador', 'el Trabajador'],
                    'anexo-teletrabajo': ['el Empleador', 'el Trabajador'],
                    'constancia-odi-riesgos': ['el Empleador', 'el Trabajador'],
                    'acta-entrega-activos-ti': ['el Empleador', 'el Trabajador'],
                    'finiquito-laboral-mutuo-acuerdo': ['el Ex Empleador', 'el Ex Trabajador'],
                    'prestacion-servicios-honorarios': ['el Mandante', 'el Prestador de Servicios'],
                    'poder-simple-y-especial': ['el Mandante o Poderdante', 'el Mandatario o Apoderado'],
                    'acuerdo-confidencialidad-nda': ['la Parte Reveladora', 'la Parte Receptora'],
                    'autorizacion-domicilio-tributario-sii': ['el Propietario o Autorizante', 'el Beneficiario o Autorizado'],
                    'acta-entrega-llaves-e-inventario': ['el Propietario / Arrendador', 'el Ocupante / Arrendatario'],
                    'compraventa-bienes-muebles': ['el Vendedor', 'el Comprador']
                };
                const [rolA_lbl, rolB_lbl] = bilateralRolesMap[CURRENT_TEMPLATE.slug] || ['la Primera Parte', 'la Segunda Parte'];
                html = `
                    <p>En la ciudad de Santiago, República de Chile, a ${new Date().toLocaleDateString('es-CL')}, comparecen:</p>
                    <p style="margin-top:0.6rem;"><strong>POR UNA PARTE:</strong> Don/Doña <span class="highlight-var">${escapeHtml(nomA)}</span>${repA_clausula}, de nacionalidad y estado civil <span class="highlight-var">${escapeHtml(civilA)}</span>, profesión u oficio <span class="highlight-var">${escapeHtml(profA)}</span>, ${docA_label} número <span class="highlight-var">${escapeHtml(rutA)}</span>, domiciliado en <span class="highlight-var">${escapeHtml(domA)}</span>, comuna de <span class="highlight-var">${escapeHtml(comA)}</span>, en adelante indistintamente como <strong>"${escapeHtml(rolA_lbl)}"</strong> o "Primer Compareciente";</p>
                    <p style="margin-top:0.6rem;"><strong>Y POR LA OTRA PARTE:</strong> Don/Doña <span class="highlight-var">${escapeHtml(nomB)}</span>${repB_clausula}, de nacionalidad y estado civil <span class="highlight-var">${escapeHtml(civilB)}</span>, profesión u oficio <span class="highlight-var">${escapeHtml(profB)}</span>, ${docB_label} número <span class="highlight-var">${escapeHtml(rutB)}</span>, domiciliado en <span class="highlight-var">${escapeHtml(domB)}</span>, comuna de <span class="highlight-var">${escapeHtml(comB)}</span>, en adelante indistintamente como <strong>"${escapeHtml(rolB_lbl)}"</strong> o "Segunda Compareciente";</p>
                    <p style="margin-top:0.6rem;">Ambos comparecientes mayores de edad, quienes acreditan su identidad con sus respectivas cédulas de identidad y declaran convenir en el otorgamiento del presente instrumento bajo las siguientes estipulaciones:</p>
                `;

                if (CURRENT_TEMPLATE.slug === 'contrato-arriendo-ley-21461') {
                    const arrDir = document.getElementById('f_arr_direccion')?.value || 'Inmueble arrendado';
                    const arrRol = document.getElementById('f_arr_rol_sii')?.value || '';
                    const arrCbr = document.getElementById('f_arr_cbr')?.value || '';
                    const arrDestino = document.getElementById('f_arr_destino')?.value || 'exclusivamente habitacional y trabajo remoto por parte del arrendatario';
                    const arrInicio = document.getElementById('f_arr_fecha_inicio')?.value || new Date().toISOString().split('T')[0];
                    const arrEntrega = document.getElementById('f_arr_fecha_entrega')?.value || arrInicio;
                    const arrRenta = parseInt(document.getElementById('f_arr_renta')?.value || '650000', 10) || 650000;
                    const arrServ = document.getElementById('f_arr_servicios_fijos')?.value || '';
                    const arrGarantia = parseInt(document.getElementById('f_arr_garantia')?.value || String(arrRenta), 10) || arrRenta;
                    const arrDia = document.getElementById('f_arr_dia_pago')?.value || '5';
                    const arrDur = document.getElementById('f_arr_duracion')?.value || '12';
                    const arrBanco = document.getElementById('f_arr_banco_pago')?.value || 'Cuenta bancaria informada por el Arrendador';
                    const arrEmailComp = document.getElementById('f_arr_email_comprobante')?.value || (document.getElementById('f_parte_a_email')?.value || 'correo del Arrendador');
                    const arrReaj = document.getElementById('f_arr_reajuste')?.value || 'anual conforme a la variación del IPC';
                    const arrReajDet = document.getElementById('f_arr_reajuste_detalle')?.value || '';
                    const arrMora = document.getElementById('f_arr_multa_mora')?.value || '0,5 UF diaria hasta el pago efectivo';
                    const arrMultaRest = document.getElementById('f_arr_multa_restitucion')?.value || '5% de la última renta mensual por cada día de atraso';
                    const arrMascotas = document.getElementById('f_arr_mascotas')?.value || 'Están permitidas mascotas bajo responsabilidad por daños del arrendatario';
                    const arrObsActa = document.getElementById('f_arr_plazo_obs_acta')?.value || '30 días corridos';
                    const arrCorredor = document.getElementById('f_arr_corredor')?.value || '';
                    const arrAval = document.getElementById('f_arr_aval')?.value || '';
                    const arrDicom = document.getElementById('f_arr_dicom')?.checked;
                    const arrVenta = document.getElementById('f_arr_venta_enabled')?.checked;
                    const rentaFmt = new Intl.NumberFormat('es-CL').format(arrRenta);
                    const garFmt = new Intl.NumberFormat('es-CL').format(arrGarantia);
                    const titulosTxt = (arrRol || arrCbr) ? ` (${arrRol ? 'Rol SII ' + escapeHtml(arrRol) : ''}${arrRol && arrCbr ? ', ' : ''}${arrCbr ? 'inscrito a ' + escapeHtml(arrCbr) : ''})` : '';
                    html += `
                        <div class="preview-clause-title">1.- PROPIEDAD, TÍTULOS Y USO DEL INMUEBLE</div>
                        <p>El Arrendador da en arrendamiento al Arrendatario la propiedad ubicada en <span class="highlight-var">${escapeHtml(arrDir)}</span>${titulosTxt}, obligándose este a destinarla a un uso <span class="highlight-var">${escapeHtml(arrDestino)}</span>.</p>

                        <div class="preview-clause-title">2.- DURACIÓN, ENTREGA Y RESTITUCIÓN</div>
                        <p>Vigencia inicial de <span class="highlight-var">${escapeHtml(arrDur)} meses</span> desde el <span class="highlight-var">${escapeHtml(arrInicio)}</span> (entrega material el <span class="highlight-var">${escapeHtml(arrEntrega)}</span>), renovable tácita y sucesivamente por períodos iguales salvo aviso con al menos 60 días de anticipación. En caso de retardo en la restitución al término o desahucio, regirá una cláusula penal moratoria de <span class="highlight-var">${escapeHtml(arrMultaRest)}</span>.</p>

                        <div class="preview-clause-title">3.- RENTA, TRANSFERENCIA, REAJUSTE Y MORA (LEY N° 21.461)</div>
                        <p>La renta mensual será de <span class="highlight-var">$${rentaFmt} CLP (${numeroALetrasClp(arrRenta)})</span>${arrServ ? ' (' + escapeHtml(arrServ) + ')' : ''}, pagadera hasta el día <span class="highlight-var">${escapeHtml(arrDia)}</span> de cada mes en <span class="highlight-var">${escapeHtml(arrBanco)}</span>, enviando comprobante a <span class="highlight-var">${escapeHtml(arrEmailComp)}</span>. Se reajustará <span class="highlight-var">${escapeHtml(arrReaj)}</span>${arrReajDet ? ' (' + escapeHtml(arrReajDet) + ')' : ''}. El atraso devengará multa de <span class="highlight-var">${escapeHtml(arrMora)}</span>, facultando el término inmediato y el procedimiento monitorio de la Ley N° 21.461 y Ley N° 18.101.</p>

                        <div class="preview-clause-title">4.- CONSUMOS BÁSICOS, PROHIBICIONES Y MASCOTAS</div>
                        <p>Son de cargo del Arrendatario los consumos de luz, agua, gas, basura y gastos comunes. Se prohíbe subarrendar, ceder, efectuar modificaciones estructurales, causar molestias a vecinos o imputar la garantía al pago de rentas (infracción sancionada con multa de hasta 3 meses de renta). Mascotas: ${escapeHtml(arrMascotas)}.</p>

                        <div class="preview-clause-title">5.- REPARACIONES LOCATIVAS, MEJORAS Y GARANTÍA</div>
                        <p>Serán de cargo del Arrendatario las reparaciones locativas (vidrios, pinturas, enchufes, cerraduras, grifería); las mejoras necesarias o estructurales serán de cargo del Arrendador, y las mejoras voluntarias del Arrendatario quedarán a beneficio de la propiedad. Garantía entregada: <span class="highlight-var">$${garFmt} CLP (${numeroALetrasClp(arrGarantia)})</span>, reajustable con la renta y restituible dentro de 30 días tras la entrega conforme, previos descuentos por deterioros o cuentas impagas.</p>

                        <div class="preview-clause-title">6.- ACTA DE ENTREGA E INVENTARIO${arrDicom ? ' E INFORME COMERCIAL' : ''}</div>
                        <p>Forma parte integrante el Acta de Entrega e Inventario, disponiendo el Arrendatario de <span class="highlight-var">${escapeHtml(arrObsActa)}</span> para formular observaciones por escrito.${arrDicom ? ' Conforme a la Ley N° 19.628 / 21.719, el Arrendatario autoriza informar morosidades de rentas, gastos comunes y consumos a registros comerciales (SICOM/DICOM).' : ''}</p>
                    `;
                    if (arrVenta) {
                        html += `
                            <div class="preview-clause-title">7.- VISITAS Y EVENTUAL VENTA DEL INMUEBLE</div>
                            <p>El Arrendatario permitirá visitas de potenciales compradores o tasadores previa coordinación de 24 horas. En caso de concretarse la compraventa, el Arrendador podrá poner término anticipado mediante aviso escrito con al menos 90 días corridos de anticipación.</p>
                        `;
                    }
                    if (arrCorredor.trim()) {
                        html += `
                            <div class="preview-clause-title">INTERMEDIACIÓN DE CORRETAJE</div>
                            <p>Las partes dejan constancia de la intermediación de: <span class="highlight-var">${escapeHtml(arrCorredor)}</span>.</p>
                        `;
                    }
                    if (arrAval.trim()) {
                        html += `
                            <div class="preview-clause-title">AVAL Y CODEUDOR SOLIDARIO</div>
                            <p>Comparece además como fiador, aval y codeudor solidario Don/Doña <span class="highlight-var">${escapeHtml(arrAval)}</span>, obligándose solidariamente al cumplimiento íntegro del contrato.</p>
                        `;
                    }
                } else if (CURRENT_TEMPLATE.slug === 'promesa-compraventa-inmueble') {
                    const prop = document.getElementById('f_propiedad_dir')?.value || 'Av. Las Condes 8900, Depto 1204, Las Condes';
                    const cbr = document.getElementById('f_prop_cbr')?.value || 'Fojas 12.345 N° 18.920 del año 2018 del CBR de Santiago';
                    const rol = document.getElementById('f_prop_rol')?.value || '3456-78';
                    const precio = document.getElementById('f_precio_total')?.value || '4.500 UF';
                    const arras = document.getElementById('f_arras')?.value || '450 UF (10% del precio total)';
                    const formaPago = document.getElementById('f_forma_pago')?.value || 'Contado mediante vale vista bancario';
                    const fechaLim = document.getElementById('f_fecha_limite')?.value || 'Plazo máximo según condiciones';
                    const multa = document.getElementById('f_multa_penal')?.value || '10% del precio total';
                    const entrega = document.getElementById('f_entrega_inmueble')?.value || 'Contra inscripción de dominio a nombre del comprador en el CBR';
                    const gastos = document.getElementById('f_gastos_cbr')?.value || 'Ambas partes por mitades en Notaría; Comprador íntegro en inscripción CBR';
                    const corretaje = document.getElementById('f_corretaje')?.value || '';

                    html += `
                        <div class="preview-clause-title">CLÁUSULA PRIMERA: Individualización del Inmueble y Títulos de Dominio</div>
                        <p>El Promitente Vendedor declara ser único y exclusivo dueño del inmueble ubicado en <span class="highlight-var">${escapeHtml(prop)}</span>, inscrito a su nombre a <span class="highlight-var">${escapeHtml(cbr)}</span>, Rol de Avalúo Fiscal N° <span class="highlight-var">${escapeHtml(rol)}</span>.</p>
                        
                        <div class="preview-clause-title">CLÁUSULA SEGUNDA: Promesa Recíproca de Compraventa (Art. 1554 Código Civil)</div>
                        <p>Por el presente instrumento, el Promitente Vendedor promete, conviene y se obliga a vender, ceder y transferir, y el Promitente Comprador promete y se obliga a comprar, aceptar y adquirir para sí, el cien por ciento (100%) del inmueble singularizado en la cláusula precedente.</p>
                        
                        <div class="preview-clause-title">CLÁUSULA TERCERA: Estado de Conservación, Gravámenes y Saneamiento</div>
                        <p>La compraventa se celebrará ad corpus, en el estado en que actualmente se encuentra la propiedad y que es plenamente conocida del Promitente Comprador, con todos sus derechos, usos, costumbres y servidumbres activas y pasivas, completamente libre de hipotecas, gravámenes, embargos, litigios, medidas precautorias, prohibiciones y derechos preferentes de terceros, con sus cuentas de servicios básicos, gastos comunes y contribuciones territoriales al día. El Promitente Vendedor quedará legalmente obligado al saneamiento de la evicción conforme a la ley.</p>
                        
                        <div class="preview-clause-title">CLÁUSULA CUARTA: Precio Definitivo, Arras y Forma de Pago</div>
                        <p>El precio total y definitivo de la compraventa prometida asciende a la suma de <span class="highlight-var">${escapeHtml(precio)}</span>, el cual se solucionará en la siguiente forma: 
                        a) En garantía de seriedad y fiel cumplimiento de la promesa, el Promitente Comprador entrega en este acto la suma de <span class="highlight-var">${escapeHtml(arras)}</span> por concepto de arras penitenciales (Art. 1803 Código Civil); 
                        b) El saldo restante de precio se solucionará mediante <span class="highlight-var">${escapeHtml(formaPago)}</span>, quedando las instrucciones de pago resguardadas hasta que la propiedad se encuentre debidamente inscrita a nombre del comprador en el Conservador de Bienes Raíces respectivo libre de todo gravamen.</p>
                        
                        <div class="preview-clause-title">CLÁUSULA QUINTA: Plazo, Condiciones Suspensivas y Fecha Límite de Escrituración</div>
                        <p>Serán condiciones suspensivas y copulativas para la suscripción de la compraventa definitiva: que los títulos de dominio se encuentren conformes a derecho y que el inmueble se encuentre apto para su libre enajenación. Cumplidas dichas condiciones, la escritura pública definitiva de compraventa se otorgará a más tardar el día <span class="highlight-var">${escapeHtml(fechaLim)}</span> en la Notaría que las partes designen. Para efectos del Artículo 1552 del Código Civil, el deudor quedará constituido en mora desde el vencimiento del plazo pactado sin necesidad de requerimiento judicial ni interpelación previa.</p>
                        
                        <div class="preview-clause-title">CLÁUSULA SEXTA: Oportunidad de Entrega Material</div>
                        <p>La entrega material y física de la propiedad, desocupada de moradores y bienes, se verificará: <span class="highlight-var">${escapeHtml(entrega)}</span>.</p>
                        
                        <div class="preview-clause-title">CLÁUSULA SÉPTIMA: Cláusula Penal Tasada y Perjuicios Convencionales</div>
                        <p>Si cualquiera de las partes se negare injustificadamente a concurrir a la suscripción de la escritura pública de compraventa definitiva dentro del plazo convenido, o incurriere en incumplimiento de las obligaciones estipuladas, la parte diligente y cumplidora podrá, a su exclusivo arbitrio: a) Exigir el cumplimiento forzado de la promesa con indemnización de perjuicios; o b) Resolver y tener por desistido el contrato, cobrando ipso facto a título de indemnización de perjuicios compensatoria tasada anticipadamente la cantidad equivalente a <span class="highlight-var">${escapeHtml(multa)}</span>.</p>
                        
                        <div class="preview-clause-title">CLÁUSULA OCTAVA: Gastos de Escrituración e Inscripciones</div>
                        <p>Las partes acuerdan que los gastos notariales, derechos arancelarios y derechos de inscripción registral se distribuirán en la siguiente forma: <span class="highlight-var">${escapeHtml(gastos)}</span>.</p>
                    `;
                    if (corretaje.trim()) {
                        html += `
                            <div class="preview-clause-title">CLÁUSULA NOVENA: Honorarios de Intermediación y Corretaje</div>
                            <p>Las partes dejan constancia que la presente operación fue intermediada por corredores profesionales, pactándose una comisión de <span class="highlight-var">${escapeHtml(corretaje)}</span>.</p>
                        `;
                    }
                } else if (CURRENT_TEMPLATE.slug === 'finiquito-laboral-mutuo-acuerdo') {
                    const modFini = document.getElementById('f_fini_modalidad')?.value || 'opcion_a';
                    const cargo = document.getElementById('f_cargo')?.value || 'Analista de Operaciones';
                    const causal = document.getElementById('f_causal')?.value || 'Art. 159 N° 1 Mutuo acuerdo de las partes';
                    const fechaInicio = document.getElementById('f_fini_fecha_inicio')?.value || '01-03-2023';
                    const fechaTermino = document.getElementById('f_fecha_termino')?.value || new Date().toLocaleDateString('es-CL');
                    const diasPend = parseInt(document.getElementById('f_fini_haberes_dias')?.value || '0', 10);
                    const feriado = parseInt(document.getElementById('f_fini_feriado')?.value || '0', 10);
                    const indemn = parseInt(document.getElementById('f_fini_indemnizacion')?.value || '0', 10);
                    const totalLiq = diasPend + feriado + indemn;
                    const formaPago = document.getElementById('f_fini_forma_pago')?.value || 'Transferencia electrónica';
                    const cuentaBancaria = document.getElementById('f_fini_cuenta')?.value || 'Cuenta bancaria personal';

                    const totalFmt = new Intl.NumberFormat('es-CL').format(totalLiq);
                    const diasFmt = new Intl.NumberFormat('es-CL').format(diasPend);
                    const feriadoFmt = new Intl.NumberFormat('es-CL').format(feriado);
                    const indemnFmt = new Intl.NumberFormat('es-CL').format(indemn);

                    // Sincronizar input readonly si existe
                    const totalInput = document.getElementById('f_monto_finiquito');
                    if (totalInput) totalInput.value = totalLiq;

                    html = `
                        <p>En la ciudad de <strong>${escapeHtml(comA || 'Santiago')}</strong>, a <strong>${new Date().toLocaleDateString('es-CL')}</strong>, comparecen:</p>
                        
                        <p style="margin-top:0.6rem;">
                            <strong>POR UNA PARTE:</strong> ${esRepA_chk ? `La entidad empleadora <span class="highlight-var" style="font-weight:700;">${escapeHtml(empNomA || nomA)}</span>, RUT N° <span class="highlight-var">${escapeHtml(empRutA || rutA)}</span>, con domicilio en <span class="highlight-var">${escapeHtml(domA)}</span>, comuna de <span class="highlight-var">${escapeHtml(comA)}</span>, debidamente representada por Don/Doña <span class="highlight-var">${escapeHtml(nomA)}</span>, ${docA_label} N° <span class="highlight-var">${escapeHtml(rutA)}</span>` : `La parte empleadora Don/Doña <span class="highlight-var">${escapeHtml(nomA)}</span>, ${docA_label} N° <span class="highlight-var">${escapeHtml(rutA)}</span>, Actividad/Giro: <span class="highlight-var">${escapeHtml(civilA)}</span>, con domicilio en <span class="highlight-var">${escapeHtml(domA)}</span>, comuna de <span class="highlight-var">${escapeHtml(comA)}</span>`}, en adelante indistintamente el <strong>«Empleador»</strong>; y
                        </p>
                        
                        <p style="margin-top:0.6rem;">
                            <strong>POR LA OTRA PARTE:</strong> Don/Doña <span class="highlight-var">${escapeHtml(nomB)}</span>, cédula nacional de identidad número <span class="highlight-var">${escapeHtml(rutB)}</span>, antecedentes: <span class="highlight-var">${escapeHtml(civilB)}</span>, profesión u oficio <span class="highlight-var">${escapeHtml(profB)}</span>, con domicilio en <span class="highlight-var">${escapeHtml(domB)}</span>, comuna de <span class="highlight-var">${escapeHtml(comB)}</span>, en adelante el <strong>«Trabajador»</strong>.
                        </p>

                        <p style="margin-top:0.6rem;">
                            Ambos comparecientes mayores de edad, quienes acreditan sus respectivas identidades, convienen en suscribir el presente Finiquito de Contrato de Trabajo conforme a las siguientes estipulaciones:
                        </p>

                        <div class="preview-clause-title">PRIMERO: ANTECEDENTES Y RELACIÓN LABORAL</div>
                        <p>El Trabajador prestó servicios subordinados y dependientes para el Empleador desde el día <span class="highlight-var">${escapeHtml(fechaInicio)}</span>, desempeñando las labores de <span class="highlight-var">${escapeHtml(cargo)}</span>.</p>

                        <div class="preview-clause-title">SEGUNDO: CESE Y CAUSAL DE TÉRMINO</div>
                        <p>Las partes convienen formal y expresamente en poner término a la relación laboral con fecha <span class="highlight-var">${escapeHtml(fechaTermino)}</span>, por la causal consagrada en el <span class="highlight-var">${escapeHtml(causal)}</span> del Código del Trabajo de la República de Chile.</p>

                        <div class="preview-clause-title">TERCERO: LIQUIDACIÓN DE PRESTACIONES Y HABERES</div>
                        <p>El Empleador practica en este acto la liquidación final de todos los haberes devengados con motivo de la vigencia y cese del contrato de trabajo:<br>
                        a) Remuneraciones y días pendientes: <span class="highlight-var">$${diasFmt} CLP</span>.<br>
                        b) Feriado legal y proporcional adeudado: <span class="highlight-var">$${feriadoFmt} CLP</span>.<br>
                        c) Indemnización convenida o voluntaria de término: <span class="highlight-var">$${indemnFmt} CLP</span>.<br>
                        <strong>TOTAL LÍQUIDO A PAGAR:</strong> <span class="highlight-var" style="font-weight:700; color:#0F2A4A;">$${totalFmt} CLP</span>.</p>

                        <div class="preview-clause-title">CUARTO: PAGO EFECTIVO Y RECEPCIÓN CONFORME</div>
                        <p>El Trabajador declara haber recibido a su total y entera satisfacción la suma total liquidada en la cláusula anterior mediante <span class="highlight-var">${escapeHtml(formaPago)}</span> transferida a <span class="highlight-var">${escapeHtml(cuentaBancaria)}</span>, no existiendo saldos de remuneración pendientes.</p>
                    `;

                    if (modFini === 'opcion_b') {
                        // Opción 2: Blindaje Corporativo / Patronal con Ley Bustos y Prevención de Riesgos
                        const afpBustos = document.getElementById('f_fini_bustos_afp')?.value || 'AFP al día';
                        const saludBustos = document.getElementById('f_fini_bustos_salud')?.value || 'FONASA y AFC al día';
                        const accid = document.getElementById('f_fini_accidentes')?.value || 'Sin siniestros pendientes';

                        html += `
                            <div class="preview-clause-title">QUINTO: CUMPLIMIENTO PREVISIONAL ÍNTEGRO (LEY BUSTOS / LEY N° 19.631)</div>
                            <p>El Empleador declara haber integrado y pagado la totalidad de las imposiciones y cotizaciones de seguridad social devengadas durante la vigencia de la relación laboral hasta el último día del mes precedente al término, dando estricto cumplimiento al Artículo 162 del Código del Trabajo (Ley N° 19.631):<br>
                            - Administradora de Fondos de Pensiones (AFP): <span class="highlight-var">${escapeHtml(afpBustos)}</span>.<br>
                            - Salud y Seguro de Cesantía (AFC): <span class="highlight-var">${escapeHtml(saludBustos)}</span>.<br>
                            El Trabajador declara tener conocimiento fehaciente de la planilla de cotizaciones exhibida y ratificada.</p>

                            <div class="preview-clause-title">SEXTO: DECLARACIÓN DE ACCIDENTES Y ENFERMEDADES (LEY N° 16.744)</div>
                            <p>El Trabajador expone y declara expresamente que durante todo el tiempo servido no sufrió accidentes del trabajo ni contrajo enfermedades de índole profesional: <span class="highlight-var">${escapeHtml(accid)}</span>, declarando que el Empleador cumplió cabalmente con su deber de protección, seguridad y provisión de elementos de protección personal conforme al Artículo 184 del Código del Trabajo.</p>

                            <div class="preview-clause-title">SÉPTIMO: AMPLIO, COMPLETO Y RECÍPROCO FINIQUITO</div>
                            <p>En mérito de lo estipulado, las partes declaran que nada se adeudan por concepto alguno emanado de la relación laboral, horas extraordinarias, descansos, gratificaciones, feriados o indemnizaciones, otorgándose mutuamente el más amplio, total, irrevocable y definitivo finiquito.</p>

                            <div class="preview-clause-title">OCTAVO: RENUNCIA EXPRESA DE ACCIONES JUDICIALES Y ADMINISTRATIVAS</div>
                            <p>El Trabajador renuncia irrevocablemente a interponer cualquier demanda, acción, reclamo, denuncia o recurso en contra del Empleador ante los Tribunales de Justicia, la Dirección del Trabajo u otro órgano jurisdiccional, con valor de transacción extrajudicial conforme al Artículo 2446 del Código Civil.</p>

                            <div class="preview-clause-title">NOVENO: RATIFICACIÓN LEGAL ANTE MINISTRO DE FE (ART. 177 CÓDIGO DEL TRABAJO)</div>
                            <p>Para constancia y plena validez legal, el presente instrumento es suscrito y ratificado electrónicamente mediante firma digital con valor probatorio pleno en conformidad a la Ley N° 19.799 y la Ley N° 21.327 sobre modernización de la Dirección del Trabajo (portal Mi DT).</p>
                        `;
                    } else if (modFini === 'opcion_c') {
                        // Opción 3: Transaccional Extrajudicial con Reserva de Derechos
                        const txtReserva = document.getElementById('f_fini_reserva_derechos')?.value || '';

                        html += `
                            <div class="preview-clause-title">QUINTO: NATURALEZA TRANSACCIONAL EXTRAJUDICIAL (ART. 2446 CÓDIGO CIVIL)</div>
                            <p>Las partes dejan expresa constancia de que el presente finiquito reviste la naturaleza de una transacción extrajudicial en conformidad con los Artículos 2446 y siguientes del Código Civil chileno, produciendo el efecto de cosa juzgada en última instancia sobre las materias aquí reguladas.</p>

                            <div class="preview-clause-title">SEXTO: ALCANCE DEL FINIQUITO Y FINIQUITO RECÍPROCO</div>
                            <p>Sin perjuicio de la reserva formal estipulada en la cláusula siguiente, las partes se otorgan recíproco y amplio finiquito respecto de todos los rubros, estipulaciones contractuales y haberes laborales no expresamente controvertidos ni reservados.</p>
                        `;

                        if (txtReserva.trim()) {
                            html += `
                                <div class="preview-clause-title">SÉPTIMO: RESERVA DE DERECHOS FORMAL DEL TRABAJADOR</div>
                                <p style="background:#FAF5FF; border-left:3px solid #9333EA; padding:0.5rem 0.75rem;"><strong>Constancia expresa de Reserva de Derechos:</strong><br>
                                En conformidad a la doctrina uniforme de la Excma. Corte Suprema de Justicia respecto de la validez de la reserva formulada al momento de la suscripción del finiquito, el Trabajador deja constancia de la siguiente reserva explícita: <br>
                                <span class="highlight-var" style="font-weight:600; color:#581C87;">«${escapeHtml(txtReserva)}»</span>.<br>
                                El Empleador toma conocimiento de dicha reserva a los fines que en derecho correspondan.</p>
                            `;
                        } else {
                            html += `
                                <div class="preview-clause-title">SÉPTIMO: RENUNCIA VOLUNTARIA DE ACCIONES</div>
                                <p>El Trabajador manifiesta no formular reserva alguna de derechos, declarando encontrarse íntegramente satisfecho en todas las acreencias laborales y previsionales.</p>
                            `;
                        }

                        html += `
                            <div class="preview-clause-title">OCTAVO: RATIFICACIÓN ANTE MINISTRO DE FE Y VALIDEZ LEGAL</div>
                            <p>El presente documento es firmado electrónicamente al amparo de la Ley N° 19.799 y las disposiciones del Artículo 177 del Código del Trabajo, remitiéndose copia fidedigna para constancia de ambas partes.</p>
                        `;
                    } else {
                        // Opción 1: Estándar Dirección del Trabajo (Portal Mi DT - 6 Cláusulas)
                        html += `
                            <div class="preview-clause-title">QUINTO: RENUNCIA MUTUA DE ACCIONES Y FINIQUITO DEFINITIVO</div>
                            <p>Por medio del presente instrumento, y no existiendo prestaciones pendientes de ninguna especie, el Trabajador otorga al Empleador el más amplio, completo, total y definitivo finiquito por los servicios prestados, renunciando expresamente a cualquier acción, reclamo o demanda posterior en contra de este, ya sea por concepto de remuneraciones, cotizaciones previsionales, indemnizaciones o compensaciones derivadas directa o indirectamente de la relación laboral o de su término.</p>

                            <div class="preview-clause-title">SEXTO: RATIFICACIÓN ELECTRÓNICA ANTE LA DIRECCIÓN DEL TRABAJO (MI DT)</div>
                            <p>Las partes suscriben el presente instrumento en señal de aceptación y conformidad. Para constancia jurídica y en cumplimiento del Artículo 177 del Código del Trabajo y la Ley N° 21.327, el documento es ratificado electrónicamente con ClaveÚnica a través del portal institucional de la Dirección del Trabajo (Mi DT) o mediante firma electrónica avanzada amparada en la Ley N° 19.799.</p>
                        `;
                    }
                } else if (CURRENT_TEMPLATE.slug === 'acuerdo-confidencialidad-nda') {
                    const proy = document.getElementById('f_proyecto_nda')?.value || 'Proyecto tecnológico y comercial';
                    const alcance = document.getElementById('f_nda_alcance')?.value || 'Código fuente, bases de datos y algoritmos';
                    const vig = document.getElementById('f_vigencia_nda')?.value || '2 años desde la firma';
                    const multa = document.getElementById('f_multa_nda')?.value || '500 UF';
                    const destrucc = document.getElementById('f_nda_destruccion')?.value || 'Devolución o destrucción certificada dentro de 10 días';
                    const tribunales = document.getElementById('f_nda_tribunales')?.value || 'Tribunales de Santiago';

                    html = `
                        <p>En la ciudad de <strong>${escapeHtml(comA || 'Santiago')}</strong>, República de Chile, a <strong>${new Date().toLocaleDateString('es-CL')}</strong>, comparecen:</p>
                        
                        <p style="margin-top:0.6rem;">
                            <strong>DE UNA PARTE:</strong> Don/Doña / Entidad <span class="highlight-var">${escapeHtml(nomA)}</span>, RUT N° <span class="highlight-var">${escapeHtml(rutA)}</span>, representada para estos efectos por <span class="highlight-var">${escapeHtml(profA)}</span>, con domicilio en <span class="highlight-var">${escapeHtml(domA)}</span>, comuna de <span class="highlight-var">${escapeHtml(comA)}</span>, en adelante indistintamente la <strong>«Parte Divulgante»</strong> o <strong>«Parte Receptora»</strong>; y
                        </p>
                        
                        <p style="margin-top:0.6rem;">
                            <strong>DE LA OTRA PARTE:</strong> Don/Doña / Entidad <span class="highlight-var">${escapeHtml(nomB)}</span>, RUT N° <span class="highlight-var">${escapeHtml(rutB)}</span>, representada para estos efectos por <span class="highlight-var">${escapeHtml(profB)}</span>, con domicilio en <span class="highlight-var">${escapeHtml(domB)}</span>, comuna de <span class="highlight-var">${escapeHtml(comB)}</span>, en adelante indistintamente la <strong>«Parte Receptora»</strong> o <strong>«Parte Divulgante»</strong>.
                        </p>

                        <p style="margin-top:0.6rem;">
                            Ambas partes en conjunto denominadas las «Partes», quienes en el marco de sus negociaciones, alianzas y evaluaciones estratégicas convienen en celebrar el presente Acuerdo de Confidencialidad y No Divulgación sujeto a las siguientes 8 estipulaciones:
                        </p>

                        <div class="preview-clause-title">CLÁUSULA PRIMERA: PROPÓSITO DEL ACUERDO Y ANTECEDENTES</div>
                        <p>Las Partes declaran que se encuentran en un proceso de evaluación, análisis y desarrollo conjunto relativo al siguiente propósito específico: <span class="highlight-var">${escapeHtml(proy)}</span> (en adelante, el «Proyecto»). Para tales efectos, resultará indispensable el intercambio y revelación de información técnica, comercial, operativa y estratégica de carácter reservado.</p>

                        <div class="preview-clause-title">CLÁUSULA SEGUNDA: DEFINICIÓN AMPLIA DE INFORMACIÓN CONFIDENCIAL</div>
                        <p>Para todos los efectos del presente contrato, se entenderá por «Información Confidencial» toda aquella información de naturaleza técnica, científica, financiera, operativa, legal o de negocios transmitida por una de las Partes a la otra, ya sea en formato verbal, escrito, digital, visual o electromagnético, incluyendo especialmente pero sin limitarse a: <br>
                        <span class="highlight-var" style="font-weight:600;">${escapeHtml(alcance)}</span>.<br>
                        Asimismo, comprenderá todos los análisis, compilaciones, prototipos y desarrollos que contengan o se fundamenten en dicha información.</p>

                        <div class="preview-clause-title">CLÁUSULA TERCERA: DEBER DE CUSTODIA Y ESTÁNDAR DE DILIGENCIA</div>
                        <p>La Parte Receptora se compromete a: a) Mantener estricta confidencialidad de toda la información recibida, aplicándole el mismo grado de cuidado que emplea para resguardar su propia información confidencial más sensible, y en ningún caso menor a una diligencia calificada; b) Utilizar la información única y exclusivamente para los fines del Proyecto; c) No reproducir, duplicar ni realizar ingeniería inversa sobre la misma; y d) Limitar el acceso únicamente a aquellos dependientes, directores y asesores legales o técnicos que requieran conocerla para la ejecución del Proyecto, previa suscripción de obligaciones análogas de confidencialidad.</p>

                        <div class="preview-clause-title">CLÁUSULA CUARTA: EXCEPCIONES AL DEBER DE RESERVA</div>
                        <p>El deber de confidencialidad no será aplicable a aquella información que: a) Sea de dominio público al momento de su divulgación o adquiera tal calidad sin mediar infracción del presente Acuerdo; b) Se encontrare legítimamente en posesión de la Parte Receptora con anterioridad a su recepción; c) Haya sido recibida legalmente de un tercero libre de restricciones de confidencialidad; o d) Deba ser revelada por mandato imperativo de una ley o por orden de tribunal u órgano regulador competente, caso en el cual la Parte Receptora notificará de inmediato y por escrito a la Parte Divulgante para que pueda instar por las medidas cautelares o de protección pertinentes.</p>

                        <div class="preview-clause-title">CLÁUSULA QUINTA: PROPIEDAD INTELECTUAL E INEXISTENCIA DE LICENCIA</div>
                        <p>Toda la Información Confidencial continuará siendo de propiedad única y exclusiva de la Parte Divulgante. Nada de lo contenido en el presente Acuerdo se interpretará como la cesión, enajenación, licencia o transferencia de derechos de autor (Ley N° 17.336), patentes de invención, marcas comerciales o modelos industriales (Ley N° 19.039).</p>

                        <div class="preview-clause-title">CLÁUSULA SEXTA: VIGENCIA Y PROCEDIMIENTO DE DEVOLUCIÓN O DESTRUCCIÓN</div>
                        <p>El deber de confidencialidad y no divulgación permanecerá vigente por el plazo de <span class="highlight-var">${escapeHtml(vig)}</span> contados desde la firma del presente instrumento, subsistiendo indefinidamente respecto de secretos industriales y comerciales. A la conclusión del Proyecto o a requerimiento de la Parte Divulgante, la Parte Receptora procederá conforme a la siguiente modalidad: <span class="highlight-var">${escapeHtml(destrucc)}</span>, certificando dicho acto por escrito a través de su representante.</p>

                        <div class="preview-clause-title">CLÁUSULA SÉPTIMA: CLÁUSULA PENAL TASADA Y REPARACIÓN DEL DAÑO</div>
                        <p>En caso de contravención, revelación no autorizada o incumplimiento culpable o doloso de cualquiera de las obligaciones del presente instrumento por la Parte Receptora o sus dependientes, la parte infractora quedará obligada a pagar ipso facto a la Parte Divulgante, a título de Cláusula Penal tasada y convencional de perjuicios conforme al Artículo 1535 y siguientes del Código Civil, la suma de <span class="highlight-var" style="font-weight:700; color:#DC2626;">${escapeHtml(multa)}</span>, sin perjuicio del derecho de la Parte Divulgante a exigir la cesación inmediata del ilícito mediante medidas precautorias y accionar por la indemnización de mayores perjuicios que fueren acreditados.</p>

                        <div class="preview-clause-title">CLÁUSULA OCTAVA: DOMICILIO, LEY APLICABLE Y JURISDICCIÓN</div>
                        <p>El presente instrumento se rige íntegramente por las leyes de la República de Chile. Para todos los efectos legales que de él emanen, las Partes fijan su domicilio convencional en la comuna y ciudad de Santiago y se someten a la competencia de los <span class="highlight-var">${escapeHtml(tribunales)}</span>.</p>
                    `;
                } else if (CURRENT_TEMPLATE.slug === 'acta-entrega-llaves-e-inventario') {
                    const modActa = document.getElementById('f_acta_modalidad')?.value || 'opcion_a';
                    const dirActa = document.getElementById('f_acta_direccion')?.value || domA;
                    const llaves = document.getElementById('f_acta_llaves')?.value || '3 juegos de llaves';
                    const luz = document.getElementById('f_acta_luz')?.value || '14.850 kWh';
                    const agua = document.getElementById('f_acta_agua')?.value || '1.230 m³';
                    const gas = document.getElementById('f_acta_gas')?.value || '450 m³';
                    const estado = document.getElementById('f_acta_estado')?.value || 'Buen estado general';
                    const inv = document.getElementById('f_acta_inventario')?.value || 'Bienes incluidos en el inmueble';

                    html = `
                        <p>En la ciudad de <strong>${escapeHtml(comA || 'Santiago')}</strong>, República de Chile, a <strong>${new Date().toLocaleDateString('es-CL')}</strong>, comparecen:</p>
                        
                        <p style="margin-top:0.6rem;">
                            <strong>POR UNA PARTE:</strong> Don/Doña / Entidad <span class="highlight-var">${escapeHtml(nomA)}</span>, cédula nacional de identidad / RUT N° <span class="highlight-var">${escapeHtml(rutA)}</span>, con domicilio en <span class="highlight-var">${escapeHtml(domA)}</span>, comuna de <span class="highlight-var">${escapeHtml(comA)}</span>, en adelante el <strong>«Propietario / Arrendador»</strong>; y
                        </p>
                        
                        <p style="margin-top:0.6rem;">
                            <strong>POR LA OTRA PARTE:</strong> Don/Doña <span class="highlight-var">${escapeHtml(nomB)}</span>, cédula nacional de identidad número <span class="highlight-var">${escapeHtml(rutB)}</span>, antecedentes: <span class="highlight-var">${escapeHtml(civilB)}</span>, profesión u oficio <span class="highlight-var">${escapeHtml(profB)}</span>, con domicilio en <span class="highlight-var">${escapeHtml(domB)}</span>, comuna de <span class="highlight-var">${escapeHtml(comB)}</span>, en adelante el <strong>«Arrendatario / Receptor»</strong>.
                        </p>

                        <p style="margin-top:0.6rem;">
                            Las partes dejan formal y fidedigna constancia de la inspección física, recepción y condiciones del inmueble ubicado en <span class="highlight-var" style="font-weight:600;">${escapeHtml(dirActa)}</span>, con arreglo a las siguientes cláusulas y secciones:
                        </p>
                    `;

                    if (modActa === 'opcion_b') {
                        // Opción B: Recepción Provisoria con Lista de Observaciones / "Snag List" (5 Secciones)
                        const snagList = document.getElementById('f_acta_snag_list')?.value || 'Observaciones menores';
                        const plazoSub = document.getElementById('f_acta_plazo_subsanar')?.value || '10 días corridos';

                        html += `
                            <div class="preview-clause-title">SECCIÓN PRIMERA: CARÁCTER PROVISORIO DE LA RECEPCIÓN</div>
                            <p>El Arrendatario recibe materialmente el inmueble en calidad provisoria, sujeto a la verificación y subsanación obligatoria de las observaciones detalladas en la presente acta.</p>

                            <div class="preview-clause-title">SECCIÓN SEGUNDA: ENTREGA DE LLAVES Y LECTURA DE MEDIDORES</div>
                            <p>Se hace entrega formal de: <span class="highlight-var">${escapeHtml(llaves)}</span>.<br>
                            Lecturas exactas de servicios a la fecha de entrega:<br>
                            - Electricidad: <span class="highlight-var">${escapeHtml(luz)}</span> | Agua Potable: <span class="highlight-var">${escapeHtml(agua)}</span> | Gas: <span class="highlight-var">${escapeHtml(gas)}</span>.<br>
                            Los consumos devengados a partir de esta fecha serán de cargo exclusivo del Arrendatario.</p>

                            <div class="preview-clause-title">SECCIÓN TERCERA: LISTA DETALLADA DE OBSERVACIONES ("SNAG LIST")</div>
                            <p>Las partes constatan de mutuo acuerdo los siguientes detalles o reparaciones menores pendientes de subsanar por el Propietario:<br>
                            <span class="highlight-var" style="background:#FEFCE8; color:#854D0E; font-weight:600; white-space:pre-line;">${escapeHtml(snagList)}</span>.</p>

                            <div class="preview-clause-title">SECCIÓN CUARTA: PLAZO PERENTORIO Y COMPROMISO DE REPARACIÓN</div>
                            <p>El Propietario se compromete formalmente a reparar a su entero costo todos los ítems singularizados en la sección precedente dentro del plazo de <span class="highlight-var">${escapeHtml(plazoSub)}</span>, coordinando previamente las visitas técnicas pertinentes.</p>

                            <div class="preview-clause-title">SECCIÓN QUINTA: CONVERSIÓN EN RECEPCIÓN DEFINITIVA</div>
                            <p>Subsanadas las observaciones a entera conformidad del Arrendatario, o vencido el plazo sin reclamo fundado, la recepción se entenderá convertida de pleno derecho en definitiva para todos los efectos contractuales y legales.</p>
                        `;
                    } else if (modActa === 'opcion_c') {
                        // Opción C: Acta de Desocupación y Restitución Final con Liquidación de Garantía (5 Secciones)
                        const garOrig = parseInt(document.getElementById('f_acta_garantia_monto')?.value || '0', 10);
                        const descMonto = parseInt(document.getElementById('f_acta_descuentos_monto')?.value || '0', 10);
                        const saldoGar = Math.max(0, garOrig - descMonto);
                        const plazoDev = document.getElementById('f_acta_plazo_devolucion')?.value || 'Dentro de 15 días hábiles';

                        const garFmt = new Intl.NumberFormat('es-CL').format(garOrig);
                        const descFmt = new Intl.NumberFormat('es-CL').format(descMonto);
                        const saldoFmt = new Intl.NumberFormat('es-CL').format(saldoGar);

                        // Sincronizar input readonly
                        const saldoInput = document.getElementById('f_acta_saldo_garantia');
                        if (saldoInput) saldoInput.value = saldoGar;

                        html += `
                            <div class="preview-clause-title">SECCIÓN PRIMERA: RESTITUCIÓN Y DESOCUPACIÓN MATERIAL DEFINITIVA</div>
                            <p>El Arrendatario hace entrega y restitución material formal de la propiedad al Propietario, completamente desocupada de personas, muebles y enseres que no formen parte del inventario original.</p>

                            <div class="preview-clause-title">SECCIÓN SEGUNDA: DEVOLUCIÓN DE LLAVES Y CONSUMOS DE SALIDA</div>
                            <p>El Arrendatario devuelve la totalidad de las llaves: <span class="highlight-var">${escapeHtml(llaves)}</span>.<br>
                            Lecturas finales de servicios a la fecha de restitución:<br>
                            - Electricidad: <span class="highlight-var">${escapeHtml(luz)}</span> | Agua Potable: <span class="highlight-var">${escapeHtml(agua)}</span> | Gas: <span class="highlight-var">${escapeHtml(gas)}</span>.</p>

                            <div class="preview-clause-title">SECCIÓN TERCERA: INSPECCIÓN FÍSICA Y ESTADO DE SALIDA</div>
                            <p>El Propietario recibe el inmueble y deja constancia de su estado: <span class="highlight-var">${escapeHtml(estado)}</span>.<br>
                            Inventario revisado conforme: <span class="highlight-var">${escapeHtml(inv)}</span>.</p>

                            <div class="preview-clause-title">SECCIÓN CUARTA: LIQUIDACIÓN FORMAL DE LA GARANTÍA DE ARRIENDO</div>
                            <p>Las partes practican la liquidación de la garantía constituida al inicio del contrato:<br>
                            - Garantía original entregada: <span class="highlight-var">$${garFmt} CLP</span>.<br>
                            - Descuentos acordados por cuentas pendientes o reparaciones: <span class="highlight-var" style="color:#DC2626;">$${descFmt} CLP</span>.<br>
                            <strong>SALDO LÍQUIDO A RESTITUIR AL ARRENDATARIO:</strong> <span class="highlight-var" style="font-weight:700; color:#15803D;">$${saldoFmt} CLP</span>.<br>
                            Plazo y forma de devolución pactada: <span class="highlight-var">${escapeHtml(plazoDev)}</span>.</p>

                            <div class="preview-clause-title">SECCIÓN QUINTA: FINIQUITO RECÍPROCO DEL CONTRATO DE ARRENDAMIENTO</div>
                            <p>Con el pago del saldo de garantía y la entrega material, las partes se otorgan recíproco y completo finiquito respecto de las obligaciones derivadas del contrato de arriendo, no adeudándose suma alguna posterior.</p>
                        `;
                    } else {
                        // Opción A: Notarial Inmobiliaria Exhaustiva (6 Secciones - Recomendado)
                        html += `
                            <div class="preview-clause-title">SECCIÓN PRIMERA: ENTREGA FÍSICA Y JUEGOS DE LLAVES</div>
                            <p>El Propietario hace entrega real y efectiva al Arrendatario de las llaves correspondientes al inmueble: <span class="highlight-var" style="font-weight:600;">${escapeHtml(llaves)}</span>, declarando el Arrendatario recibirlas a su entera satisfacción.</p>

                            <div class="preview-clause-title">SECCIÓN SEGUNDA: LECTURAS OFICIALES DE MEDIDORES Y SERVICIOS BÁSICOS</div>
                            <p>Las partes constatan conjuntamente las siguientes lecturas de suministros básicos al momento exacto de la entrega material:<br>
                            - Medidor de Electricidad: <span class="highlight-var" style="font-weight:600;">${escapeHtml(luz)}</span>.<br>
                            - Medidor de Agua Potable: <span class="highlight-var" style="font-weight:600;">${escapeHtml(agua)}</span>.<br>
                            - Suministro de Gas: <span class="highlight-var" style="font-weight:600;">${escapeHtml(gas)}</span>.<br>
                            El Propietario declara que los consumos anteriores a esta fecha se encuentran completamente pagados o serán de su cargo exclusivo.</p>

                            <div class="preview-clause-title">SECCIÓN TERCERA: ESTADO DE CONSERVACIÓN DETALLADO POR RECINTOS</div>
                            <p>Las partes inspeccionan minuciosamente cada dependencia del inmueble (living-comedor, dormitorios, baños, cocina, terraza y logia), dejando constancia de su estado: <br>
                            <span class="highlight-var" style="white-space:pre-line;">${escapeHtml(estado)}</span>.</p>

                            <div class="preview-clause-title">SECCIÓN CUARTA: TABLA DE INVENTARIO DE ARTEFACTOS Y BIENES MUEBLES</div>
                            <p>Se deja expresa constancia de que el inmueble se entrega con los siguientes artefactos, electrodomésticos y bienes muebles en perfecto estado operativo y de conservación:<br>
                            <span class="highlight-var" style="white-space:pre-line;">${escapeHtml(inv)}</span>.</p>

                            <div class="preview-clause-title">SECCIÓN QUINTA: DEBER DE CUSTODIA Y MANTENCIÓN</div>
                            <p>El Arrendatario se compromete a custodiar el inmueble y los bienes inventariados con la diligencia debida, asumiendo las reparaciones locativas que por ley le correspondan y comprometiéndose a restituirlos al término del arriendo en el mismo buen estado recibido, salvo el deterioro legítimo por uso natural y paso del tiempo.</p>

                            <div class="preview-clause-title">SECCIÓN SEXTA: FIRMA DE CONFORMIDAD Y VALIDEZ LEGAL</div>
                            <p>Las partes firman electrónicamente la presente acta en señal de plena conformidad y veracidad probatoria, quedando incorporada como anexo vinculante al contrato de arrendamiento respectivo.</p>
                        `;
                    }
                } else if (CURRENT_TEMPLATE.slug === 'contrato-individual-trabajo') {
                    const nacTrab = document.getElementById('f_trab_nacionalidad')?.value || 'Chilena';
                    const fechaNacTrab = document.getElementById('f_trab_fecha_nac')?.value || 'no informada';
                    const estCivilTrab = document.getElementById('f_trab_estado_civil')?.value || 'Soltero/a';
                    const profTrab = document.getElementById('f_trab_profesion')?.value || (profB || 'Profesional / Técnico');
                    const procTrab = document.getElementById('f_trab_procedencia')?.value || (comB || 'Santiago');

                    const cargo = document.getElementById('f_trab_cargo')?.value || 'Desarrollador Full Stack';
                    const lugar = document.getElementById('f_trab_lugar')?.value || 'Av. Andrés Bello 2711, Las Condes';
                    const funciones = document.getElementById('f_trab_funciones')?.value || 'Funciones asignadas al cargo';
                    const modJornada = document.getElementById('f_trab_modalidad_jornada')?.value || 'ordinaria';
                    const horasSem = document.getElementById('f_trab_horas_sem')?.value || '40 horas semanales';
                    const colacionTiempo = document.getElementById('f_trab_colacion_tiempo')?.value || '60 minutos diarios';
                    const sistAsistencia = document.getElementById('f_trab_asistencia_sist')?.value || 'Reloj control digital con registro biométrico';
                    const sueldo = document.getElementById('f_trab_sueldo')?.value || '1200000';
                    const grat = document.getElementById('f_trab_gratificacion')?.value || 'Artículo 50';
                    const colacionMonto = document.getElementById('f_trab_colacion_monto')?.value || '60000';
                    const movilizacionMonto = document.getElementById('f_trab_movilizacion_monto')?.value || '40000';
                    const otrosBenef = document.getElementById('f_trab_otros_beneficios')?.value || '';
                    const diaPago = document.getElementById('f_trab_dia_pago')?.value || 'Último día hábil de cada mes';
                    const bancoDatos = document.getElementById('f_trab_banco_datos')?.value || 'Banco de Chile - Cta Corriente';
                    const afp = document.getElementById('f_trab_afp')?.value || 'AFP Habitat';
                    const salud = document.getElementById('f_trab_salud')?.value || 'FONASA';
                    const durTipo = document.getElementById('f_trab_duracion_tipo')?.value || 'Indefinida';
                    const fechaInicio = document.getElementById('f_trab_fecha_inicio')?.value || new Date().toISOString().split('T')[0];
                    const fechaTermino = document.getElementById('f_trab_fecha_termino')?.value || '';
                    const plazoCausal = document.getElementById('f_trab_plazo_causal')?.value || '1_ANO';
                    const riohsMode = document.getElementById('f_trab_riohs')?.value || 'ENTREGA';

                    const tratoPiezas = document.getElementById('f_trab_trato_piezas')?.value || 'Confección/ejecución de unidades asignadas';
                    const tratoMinimo = document.getElementById('f_trab_trato_minimo')?.value || '50 unidades semanales';
                    const tratoValor = document.getElementById('f_trab_trato_valor')?.value || '8500';
                    const tratoPeriodo = document.getElementById('f_trab_trato_periodo')?.value || 'Mensual';
                    const tratoReemplazo = document.getElementById('f_trab_trato_reemplazo')?.value || 'SI';
                    const tratoProhib = document.getElementById('f_trab_trato_prohibicion')?.value || 'SI';

                    const sueldoFmt = new Intl.NumberFormat('es-CL').format(sueldo);
                    const sueldoLetras = numeroALetrasClp(sueldo);
                    const tratoValorFmt = new Intl.NumberFormat('es-CL').format(tratoValor);
                    const tratoValorLetras = numeroALetrasClp(tratoValor);
                    const colacionFmt = new Intl.NumberFormat('es-CL').format(colacionMonto);
                    const movilFmt = new Intl.NumberFormat('es-CL').format(movilizacionMonto);

                    const teleDist = document.getElementById('f_trab_teletrabajo_dist')?.value || '3 días remotos y 2 presenciales';
                    const teleCosto = document.getElementById('f_trab_teletrabajo_costo')?.value || '$35.000 CLP mensuales por asignación de teletrabajo';
                    const teleDescon = document.getElementById('f_trab_teletrabajo_desconexion')?.value || 'Desconexión de al menos 12 horas continuas entre jornadas';

                    let jornadaClausulaHtml = '';
                    let extraTeletrabajoHtml = '';
                    let extraTratoPactosHtml = '';

                    if (modJornada === 'art22') {
                        jornadaClausulaHtml = `
                            <p><strong>Modalidad Exenta de Jornada (Art. 22 inciso 2° del Código del Trabajo):</strong><br>
                            El Trabajador queda formalmente excluido de la limitación de jornada ordinaria de trabajo de conformidad con lo preceptuado en el inciso segundo del artículo 22 del Código del Trabajo, por prestar servicios en razón de la naturaleza de las funciones de confianza y dirección técnica desempeñadas, y sin fiscalización superior inmediata.</p>
                        `;
                    } else if (modJornada === 'teletrabajo') {
                        jornadaClausulaHtml = `
                            <p><strong>Modalidad de Teletrabajo / Trabajo a Distancia (Ley N° 21.220):</strong><br>
                            Las partes pactan que la prestación de servicios se desarrollará bajo la modalidad de trabajo a distancia o teletrabajo regulada por el Capítulo IX del Título II del Libro I del Código del Trabajo, con la siguiente distribución: <span class="highlight-var">${escapeHtml(teleDist)}</span>.<br>
                            La jornada máxima semanal se ceñirá a las <span class="highlight-var">${escapeHtml(horasSem)}</span> con control de conexión digital y colación diaria de <span class="highlight-var">${escapeHtml(colacionTiempo)}</span>.</p>
                        `;
                        extraTeletrabajoHtml = `
                            <div class="preview-clause-title">DÉCIMO TERCERO: DERECHO A DESCONEXIÓN Y ASIGNACIÓN DE COSTOS (LEY 21.220)</div>
                            <p>1. <strong>Derecho a Desconexión Digital:</strong> En estricto cumplimiento del artículo 152 quáter J del Código del Trabajo, el Trabajador tendrá derecho a desconexión digital garantizada consistente en: <span class="highlight-var">${escapeHtml(teleDescon)}</span>, tiempo durante el cual no estará obligado a responder correos, llamados ni mensajes.<br>
                            2. <strong>Asignación y Equipamiento:</strong> El Empleador proporcionará los equipos necesarios y pagará una asignación mensual compensatoria no remuneracional de <span class="highlight-var">${escapeHtml(teleCosto)}</span> por los mayores costos de energía eléctrica y conectividad a internet incurridos con ocasión del trabajo remoto.</p>
                        `;
                    } else if (modJornada === 'a_trato') {
                        jornadaClausulaHtml = `
                            <p><strong>Modalidad de Trabajo a Trato (Modelo Oficial DT):</strong><br>
                            La jornada de trabajo será de <span class="highlight-var">${escapeHtml(horasSem)}</span>, con descanso diario de colación de <span class="highlight-var">${escapeHtml(colacionTiempo)}</span> no imputable a la jornada y registro mediante <span class="highlight-var">${escapeHtml(sistAsistencia)}</span>.<br>
                            <strong>Piezas / Unidades y Rendimiento Mínimo:</strong> El Trabajador deberá confeccionar o ejecutar:<br>
                            <span class="highlight-var" style="white-space:pre-line;">${escapeHtml(tratoPiezas)}</span><br>
                            El Trabajador tendrá como obligación rendir semanalmente un mínimo de <strong><span class="highlight-var">${escapeHtml(tratoMinimo)}</span></strong>.</p>
                        `;
                        if (tratoReemplazo === 'SI' || tratoProhib === 'SI') {
                            extraTratoPactosHtml = `<div class="preview-clause-title">PACTOS ESPECIALES DEL CONTRATO A TRATO (ART. 10 N° 7 CDT)</div><p>`;
                            if (tratoReemplazo === 'SI') {
                                extraTratoPactosHtml += `1. <strong>Pacto de Reemplazo Compatible:</strong> El Trabajador, aparte del trabajo específico encomendado, se compromete a reemplazar a otro trabajador cuando por razones de enfermedad u otras no concurra a sus labores y se trate de un trabajo compatible con el suyo, no percibiendo menos remuneración, manteniendo su trato.<br>`;
                            }
                            if (tratoProhib === 'SI') {
                                extraTratoPactosHtml += `2. <strong>Prohibición de Negociaciones dentro del Giro (Art. 160 N° 2 CdT):</strong> Queda estrictamente prohibido al Trabajador ejecutar negociaciones dentro del giro del negocio del Empleador o divulgar antecedentes de técnicas o materiales a la competencia. La infracción de esta prohibición dará lugar al término inmediato del contrato de trabajo sin derecho a indemnización.`;
                            }
                            extraTratoPactosHtml += `</p>`;
                        }
                    } else {
                        jornadaClausulaHtml = `
                            <p><strong>Modalidad de Jornada Ordinaria (Ley N° 21.561 de 40 Horas):</strong><br>
                            La jornada ordinaria semanal será de <span class="highlight-var">${escapeHtml(horasSem)}</span> distribuidas de conformidad con el límite legal de 40 horas.<br>
                            El Trabajador dispondrá de un tiempo de colación diario de <span class="highlight-var">${escapeHtml(colacionTiempo)}</span>, el cual no será imputable a la jornada de trabajo.<br>
                            El control de asistencia y determinación de horas de trabajo se efectuará mediante <span class="highlight-var">${escapeHtml(sistAsistencia)}</span>.</p>
                        `;
                    }

                    const remuBaseHtml = (modJornada === 'a_trato')
                        ? `1. <strong>Remuneración a Trato:</strong> Por cada pieza fabricada o trabajo específico ejecutado, el Trabajador recibirá la suma de <span class="highlight-var">$${tratoValorFmt} CLP (${escapeHtml(tratoValorLetras)})</span>, pagada con periodicidad <span class="highlight-var">${escapeHtml(tratoPeriodo)}</span> (garantizándose en todo caso el ingreso mínimo mensual proporcional a la jornada pactada y semana corrida conforme al Art. 45 del Código del Trabajo).<br>`
                        : `1. <strong>Sueldo Base:</strong> Una suma mensual fija de <span class="highlight-var">$${sueldoFmt} CLP (${escapeHtml(sueldoLetras)})</span>, que será liquidada y pagada por períodos mensuales vencidos y en forma proporcional a los días efectivamente trabajados.<br>`;

                    const duracionHtml = (durTipo === 'Plazo Fijo')
                        ? `El presente contrato tendrá una duración a <strong>Plazo Fijo</strong> desde el <span class="highlight-var">${escapeHtml(fechaInicio)}</span> hasta el <strong><span class="highlight-var">${escapeHtml(fechaTermino || '[Definir Fecha de Término]')}</span></strong>, rigiéndose íntegramente por el <strong>Art. 159 N° 4 del Código del Trabajo</strong> (tope legal de ${plazoCausal === '2_ANOS' ? '2 años por tratarse de gerente o profesional/técnico superior' : '1 año'}; admite una sola renovación; la segunda renovación o continuación de servicios tras expirar el plazo lo transforma en indefinido; y en contratos de 30 días o menos se entiende incluido el feriado proporcional). Se deja constancia expresa que el Trabajador ingresó al servicio del Empleador el <span class="highlight-var">${escapeHtml(fechaInicio)}</span>.`
                        : `El presente contrato tendrá una duración de modalidad <strong><span class="highlight-var">${escapeHtml(durTipo)}</span></strong>. Se deja expresa constancia de que el Trabajador ingresó a prestar servicios al Empleador el día <span class="highlight-var">${escapeHtml(fechaInicio)}</span>.`;

                    const riohsHtml = (riohsMode === 'ENTREGA')
                        ? ` y acatar en todas sus partes las normas del <strong>Reglamento Interno de Orden, Higiene y Seguridad (RIOHS)</strong> de la empresa, las que declara conocer, forman parte integrante del presente contrato y cuyo ejemplar recibe en este acto;`
                        : `;`;

                    html = `
                        <p>En la ciudad de <strong>${escapeHtml(comA || 'Santiago')}</strong>, a <strong>${new Date().toLocaleDateString('es-CL')}</strong>, entre:</p>
                        
                        <p style="margin-top:0.6rem;">
                            <strong>EMPLEADOR:</strong> Razón Social / Nombre: <span class="highlight-var">${escapeHtml(nomA)}</span>, RUT: <span class="highlight-var">${escapeHtml(rutA)}</span>, Actividad / Giro: <span class="highlight-var">${escapeHtml(civilA)}</span>, Domicilio: <span class="highlight-var">${escapeHtml(domA)}</span>, Comuna y Ciudad: <span class="highlight-var">${escapeHtml(comA)}</span>, Representante Legal: <span class="highlight-var">${escapeHtml(profA)}</span>, en adelante el <strong>«Empleador»</strong>; y
                        </p>
                        
                        <p style="margin-top:0.6rem;">
                            <strong>TRABAJADOR:</strong> Nombre Completo: <span class="highlight-var">${escapeHtml(nomB)}</span>, Nacionalidad: <span class="highlight-var">${escapeHtml(nacTrab)}</span>, Fecha de Nacimiento: <span class="highlight-var">${escapeHtml(fechaNacTrab)}</span>, Cédula Nacional de Identidad: <span class="highlight-var">${escapeHtml(rutB)}</span>, Estado Civil: <span class="highlight-var">${escapeHtml(estCivilTrab)}</span>, Profesión u Oficio: <span class="highlight-var">${escapeHtml(profTrab)}</span>, Procedencia: <span class="highlight-var">${escapeHtml(procTrab)}</span>, Domicilio: <span class="highlight-var">${escapeHtml(domB)}</span>, Comuna y Ciudad: <span class="highlight-var">${escapeHtml(comB)}</span>, Correo Electrónico: <span class="highlight-var">${escapeHtml(emailB)}</span>, Teléfono: <span class="highlight-var">${escapeHtml(telB)}</span>, en adelante el <strong>«Trabajador»</strong>.
                        </p>

                        <p style="margin-top:0.6rem;">
                            Las partes han convenido celebrar el siguiente Contrato Individual de Trabajo, sujeto a las disposiciones del Código del Trabajo de la República de Chile y a las estipulaciones siguientes:
                        </p>

                        <div class="preview-clause-title">PRIMERO: NATURALEZA DE LOS SERVICIOS Y CARGO</div>
                        <p>El Trabajador se compromete a prestar servicios personales y subordinados para el Empleador desempeñando el cargo de: <strong><span class="highlight-var">${escapeHtml(cargo)}</span></strong>.<br>
                        Las funciones principales, sin que la enumeración sea taxativa sino meramente enunciativa, comprenden:<br>
                        <span class="highlight-var" style="white-space:pre-line;">${escapeHtml(funciones)}</span><br>
                        Asimismo, realizará todas aquellas tareas conexas, complementarias y accesorias que resulten necesarias e inherentes a la adecuada ejecución de sus funciones principales.</p>

                        <div class="preview-clause-title">SEGUNDO: LUGAR DE PRESTACIÓN DE SERVICIOS</div>
                        <p>El Trabajador prestará sus servicios en las dependencias ubicadas en <span class="highlight-var">${escapeHtml(lugar)}</span>.<br>
                        De conformidad con lo dispuesto en el artículo 12 del Código del Trabajo, el Empleador podrá alterar la naturaleza de los servicios o el sitio o recinto en que ellos deban prestarse, a condición de que se trate de labores similares, que el nuevo sitio o recinto quede dentro de la misma localidad o ciudad, sin que ello importe menoscabo para el Trabajador.</p>

                        <div class="preview-clause-title">TERCERO: JORNADA DE TRABAJO (LEY N° 21.561)</div>
                        ${jornadaClausulaHtml}

                        <div class="preview-clause-title">CUARTO: REMUNERACIÓN Y BENEFICIOS</div>
                        <p>El Empleador pagará al Trabajador las siguientes prestaciones por concepto de remuneración y asignaciones no remuneracionales:<br>
                        ${remuBaseHtml}
                        2. <strong>Gratificación Legal:</strong> Se conviene el pago de gratificación legal conforme a la modalidad de <span class="highlight-var">${escapeHtml(grat)}</span> del Código del Trabajo.<br>
                        3. <strong>Asignación de Colación (No Remuneracional):</strong> Una asignación mensual de <span class="highlight-var">$${colacionFmt} CLP</span> por concepto de reembolso de gastos de alimentación (Art. 41 del Código del Trabajo).<br>
                        4. <strong>Asignación de Movilización (No Remuneracional):</strong> Una asignación mensual de <span class="highlight-var">$${movilFmt} CLP</span> por concepto de traslado entre el domicilio y el lugar de trabajo.<br>
                        ${otrosBenef ? `5. <strong>Otros Beneficios Pactados:</strong> <span class="highlight-var">${escapeHtml(otrosBenef)}</span>.<br>` : ''}
                        <strong>Forma y Fecha de Pago:</strong> Las remuneraciones se pagarán el <span class="highlight-var">${escapeHtml(diaPago)}</span> mediante transferencia bancaria a la cuenta personal del Trabajador: <span class="highlight-var">${escapeHtml(bancoDatos)}</span>.</p>

                        <div class="preview-clause-title">QUINTO: DESCUENTOS LEGALES Y PREVISIONALES</div>
                        <p>De las remuneraciones a pagar, el Empleador deducirá los impuestos que las graven, las cotizaciones de seguridad social (AFP, FONASA/ISAPRE, y Seguro de Cesantía de la Ley N° 19.728), y demás descuentos legalmente obligatorios o expresamente autorizados por escrito por el Trabajador en conformidad con el artículo 58 del Código del Trabajo.<br>
                        * Institución Previsional: <span class="highlight-var">${escapeHtml(afp)}</span> | Institución de Salud: <span class="highlight-var">${escapeHtml(salud)}</span>.</p>

                        <div class="preview-clause-title">SEXTO: DURACIÓN DEL CONTRATO Y FECHA DE INGRESO</div>
                        <p>${duracionHtml}</p>

                        <div class="preview-clause-title">SÉPTIMO: OBLIGACIONES, PROHIBICIONES Y REGLAMENTO INTERNO</div>
                        <p>El Trabajador se compromete a desempeñar sus labores con la debida diligencia, lealtad y cuidado; cumplir estrictamente con las órdenes e instrucciones que imparta su jefe inmediato o la gerencia${riohsHtml} y cumplir con las normativas sobre prevención de riesgos y uso de elementos de protección personal (EPP).</p>
                        ${extraTratoPactosHtml}

                        <div class="preview-clause-title">OCTAVO: CONFIDENCIALIDAD, PROPIEDAD INTELECTUAL Y DATOS PERSONALES</div>
                        <p>1. <strong>Confidencialidad:</strong> El Trabajador guardará estricta reserva y secreto profesional respecto de toda información técnica, financiera, comercial o secretos del negocio del Empleador.<br>
                        2. <strong>Propiedad Intelectual / Industrial:</strong> Todas las creaciones, desarrollos o programas computacionales generados pertenecerán al Empleador conforme a las Leyes 17.336 y 19.039.<br>
                        3. <strong>Protección de Datos Personales:</strong> El Empleador tratará los datos personales exclusivamente para los fines de la relación laboral y cumplimiento legal.</p>

                        <div class="preview-clause-title">NOVENO: PREVENCIÓN, ACOSO Y CONVIVENCIA LABORAL (LEY KARIN N° 21.643)</div>
                        <p>La empresa mantiene un compromiso de tolerancia cero frente a toda conducta de acoso laboral, acoso sexual o violencia en el trabajo. Las partes se comprometen a respetar los protocolos de prevención y de investigación de la Ley N° 21.643.</p>

                        <div class="preview-clause-title">DÉCIMO: TERMINACIÓN DEL CONTRATO</div>
                        <p>El presente contrato terminará por cualquiera de las causales señaladas en los artículos 159, 160 y 161 del Código del Trabajo, rigiendo los plazos, formalidades y comunicaciones prescritos en el artículo 162 del mismo cuerpo legal.</p>

                        <div class="preview-clause-title">DÉCIMO PRIMERO: DOMICILIO Y JURISDICCIÓN</div>
                        <p>Para todos los efectos legales derivados del presente contrato, las partes fijan su domicilio en la ciudad y comuna del lugar de prestación de servicios y se someten a la jurisdicción de los Juzgados de Letras del Trabajo competentes.</p>

                        <div class="preview-clause-title">DÉCIMO SEGUNDO: REGISTRO ELECTRÓNICO LABORAL (REL) Y ENTREGA DE EJEMPLARES</div>
                        <p>De conformidad con el artículo 9° del Código del Trabajo y la Ley N° 21.327, el Empleador registrará el presente contrato en el sitio electrónico de la Dirección del Trabajo (portal Mi DT) dentro de los plazos legales. El presente contrato se suscribe en dos ejemplares de idéntico tenor mediante firma electrónica certificada (Ley N° 19.799), declarando expresamente el Trabajador haber recibido su ejemplar íntegro en este acto como fiel reflejo de la relación laboral convenida.</p>
                        ${extraTeletrabajoHtml}
                    `;
                } else if (CURRENT_TEMPLATE.slug === 'reconocimiento-deuda-pagare-privado') {
                    const modDeuda = document.getElementById('f_deuda_modalidad')?.value || 'opcion_a';
                    const deuda = parseInt(document.getElementById('f_deuda_total')?.value || '0', 10);
                    const cuotas = parseInt(document.getElementById('f_deuda_cuotas')?.value || '1', 10);
                    const causa = document.getElementById('f_deuda_causa')?.value || 'Saldo comercial pendiente';
                    const diaPago = document.getElementById('f_deuda_dia_pago')?.value || '10';
                    const interes = document.getElementById('f_deuda_interes')?.value || 'Interés Máximo Convencional fijado por la CMF';
                    const pagare = document.getElementById('f_deuda_pagare')?.value || 'Con suscripción paralela de Pagaré';

                    const deudaFmt = new Intl.NumberFormat('es-CL').format(deuda);
                    const cuotaMonto = Math.round(deuda / (cuotas || 1));
                    const cuotaFmt = new Intl.NumberFormat('es-CL').format(cuotaMonto);

                    html = `
                        <p>En la ciudad de <strong>${escapeHtml(comA || 'Santiago')}</strong>, República de Chile, a <strong>${new Date().toLocaleDateString('es-CL')}</strong>, comparecen:</p>
                        
                        <p style="margin-top:0.6rem;">
                            <strong>POR UNA PARTE:</strong> La entidad o persona acreedora <span class="highlight-var">${escapeHtml(nomA)}</span>, RUT N° <span class="highlight-var">${escapeHtml(rutA)}</span>, Actividad / Giro: <span class="highlight-var">${escapeHtml(civilA)}</span>, con domicilio en <span class="highlight-var">${escapeHtml(domA)}</span>, comuna de <span class="highlight-var">${escapeHtml(comA)}</span>, debidamente representada por <span class="highlight-var">${escapeHtml(profA)}</span>, en adelante el <strong>«Acreedor»</strong>; y
                        </p>
                        
                        <p style="margin-top:0.6rem;">
                            <strong>POR LA OTRA PARTE:</strong> Don/Doña <span class="highlight-var">${escapeHtml(nomB)}</span>, cédula nacional de identidad número <span class="highlight-var">${escapeHtml(rutB)}</span>, antecedentes: <span class="highlight-var">${escapeHtml(civilB)}</span>, profesión u oficio <span class="highlight-var">${escapeHtml(profB)}</span>, con domicilio en <span class="highlight-var">${escapeHtml(domB)}</span>, comuna de <span class="highlight-var">${escapeHtml(comB)}</span>, en adelante el <strong>«Deudor»</strong>.
                        </p>
                    `;

                    if (modDeuda === 'opcion_b') {
                        // Opción B: Con Codeudor Solidario / Fiador y Aval (8 Cláusulas)
                        const avalNom = document.getElementById('f_deuda_aval_nombre')?.value || 'Fiador y Aval';
                        const avalRut = document.getElementById('f_deuda_aval_rut')?.value || '11.222.333-4';
                        const avalDom = document.getElementById('f_deuda_aval_domicilio')?.value || 'Santiago';
                        const avalProf = document.getElementById('f_deuda_aval_prof')?.value || 'Empresario';

                        html += `
                            <p style="margin-top:0.6rem;">
                                <strong>Y EN CALIDAD DE TERCERO GARANTE:</strong> Don/Doña <span class="highlight-var">${escapeHtml(avalNom)}</span>, cédula nacional de identidad número <span class="highlight-var">${escapeHtml(avalRut)}</span>, de profesión y estado civil <span class="highlight-var">${escapeHtml(avalProf)}</span>, con domicilio en <span class="highlight-var">${escapeHtml(avalDom)}</span>, en adelante el <strong>«Fiador, Aval y Codeudor Solidario»</strong>.
                            </p>
                            <p style="margin-top:0.6rem;">Los comparecientes convienen en celebrar el presente instrumento conforme a las siguientes 8 estipulaciones:</p>

                            <div class="preview-clause-title">CLÁUSULA PRIMERA: RECONOCIMIENTO EXPRESO Y LÍQUIDO DE LA DEUDA</div>
                            <p>El Deudor reconoce expresa, pura, simple y categóricamente adeudar al Acreedor la suma líquida de <span class="highlight-var" style="font-weight:700; color:#0F2A4A;">$${deudaFmt} CLP</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA SEGUNDA: CAUSA U ORIGEN LÍCITO DE LA OBLIGACIÓN</div>
                            <p>La deuda reconocida emana de: <span class="highlight-var">${escapeHtml(causa)}</span>, declarando el Deudor haber recibido conforme las contraprestaciones que dieron origen a este crédito.</p>

                            <div class="preview-clause-title">CLÁUSULA TERCERA: CALENDARIO DE PAGO EN CUOTAS MENSUALES</div>
                            <p>La obligación se solucionará en <span class="highlight-var">${escapeHtml(cuotas)} cuotas mensuales, iguales y sucesivas</span> de <span class="highlight-var">$${cuotaFmt} CLP</span> cada una, pagaderas a más tardar el día <span class="highlight-var">${escapeHtml(diaPago)}</span> de cada mes calendario.</p>

                            <div class="preview-clause-title">CLÁUSULA CUARTA: INTERÉS PENAL MORATORIO (LEY N° 18.010)</div>
                            <p>En caso de simple retardo o mora en el pago íntegro y oportuno de cualquiera de las cuotas, la suma adeudada devengará de pleno derecho: <span class="highlight-var">${escapeHtml(interes)}</span> hasta su pago efectivo.</p>

                            <div class="preview-clause-title">CLÁUSULA QUINTA: CLÁUSULA DE ACELERACIÓN Y CADUCIDAD DE PLAZOS</div>
                            <p>El no pago íntegro de cualquiera de las cuotas a su respectivo vencimiento facultará al Acreedor a hacer exigible de inmediato y sin necesidad de requerimiento judicial previo el total del saldo insoluto de la deuda, considerándose la obligación como de plazo vencido (Cláusula de Aceleración ipso facto).</p>

                            <div class="preview-clause-title">CLÁUSULA SEXTA: COMPARECENCIA DE FIADOR, AVAL Y CODEUDOR SOLIDARIO</div>
                            <p>Presente en este acto Don/Doña <span class="highlight-var">${escapeHtml(avalNom)}</span>, expone que se constituye en fiador, aval y codeudor solidario de todas y cada una de las obligaciones, cuotas, intereses y costas asumidas por el Deudor en este instrumento, renunciando formalmente a los beneficios de orden y excusión.</p>

                            <div class="preview-clause-title">CLÁUSULA SÉPTIMA: PAGARÉ EN GARANTÍA Y TÍTULO EJECUTIVO</div>
                            <p>En resguardo del crédito, se estipula: <span class="highlight-var">${escapeHtml(pagare)}</span>, sin que su otorgamiento constituya novación de la obligación civil subyacente.</p>

                            <div class="preview-clause-title">CLÁUSULA OCTAVA: DOMICILIO Y JURISDICCIÓN</div>
                            <p>Para todos los efectos legales, las partes y el codeudor solidario fijan domicilio en la ciudad de Santiago y prorrogan competencia ante sus Tribunales Ordinarios de Justicia.</p>
                        `;
                    } else if (modDeuda === 'opcion_c') {
                        // Opción C: Transaccional Judicial / Pre-Demanda con Confesión de Deuda Art. 434 CPC (7 Cláusulas)
                        const pactoProc = document.getElementById('f_deuda_cpc_tribunal')?.value || 'Sometimiento a gestión preparatoria de la vía ejecutiva Art. 434 N° 5 CPC';

                        html += `
                            <p style="margin-top:0.6rem;">Las partes mayores de edad convienen en celebrar la presente Transacción Extrajudicial con valor de cosa juzgada conforme a las siguientes estipulaciones:</p>

                            <div class="preview-clause-title">CLÁUSULA PRIMERA: NATURALEZA TRANSACCIONAL EXTRAJUDICIAL (ART. 2446 CÓDIGO CIVIL)</div>
                            <p>Las partes celebran el presente instrumento con el carácter de transacción extrajudicial para precaver un litigio judicial inminente, produciendo entre ellas el efecto de cosa juzgada en última instancia (Art. 2460 Código Civil).</p>

                            <div class="preview-clause-title">CLÁUSULA SEGUNDA: CONFESIÓN EXPRESA DE DEUDA LÍQUIDA Y DETERMINADA</div>
                            <p>El Deudor confiesa y reconoce pura y simplemente adeudar en favor del Acreedor la suma líquida, vencida y actualmente exigible de <span class="highlight-var" style="font-weight:700; color:#0F2A4A;">$${deudaFmt} CLP</span>, por concepto de <span class="highlight-var">${escapeHtml(causa)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA TERCERA: PLAN DE PAGO TRANSACCIONAL</div>
                            <p>El Acreedor concede gracia de pago al Deudor, quien se compromete a solucionar el total adeudado en <span class="highlight-var">${escapeHtml(cuotas)} cuotas mensuales</span> de <span class="highlight-var">$${cuotaFmt} CLP</span> pagaderas hasta el día <span class="highlight-var">${escapeHtml(diaPago)}</span> de cada mes.</p>

                            <div class="preview-clause-title">CLÁUSULA CUARTA: INTERESES MORATORIOS Y CLÁUSULA PENAL COMPENSATORIA</div>
                            <p>La mora devengará el interés penal máximo convencional legal (Ley N° 18.010). Asimismo, ante simple retardo, caducarán de inmediato todos los plazos otorgados, haciéndose exigible el total insoluto.</p>

                            <div class="preview-clause-title">CLÁUSULA QUINTA: PACTO PROCESAL PREPARATORIO DE VÍA EJECUTIVA (ART. 434 N° 5 CPC)</div>
                            <p>Para efectos de su cobro compulsivo en caso de incumplimiento, las partes pactan expresamente: <span class="highlight-var">${escapeHtml(pactoProc)}</span>, confiriendo mérito ejecutivo directo con habilitación de embargo inmediato de bienes.</p>

                            <div class="preview-clause-title">CLÁUSULA SEXTA: NOTIFICACIÓN ELECTRÓNICA Y DOMICILIO PROCESAL</div>
                            <p>El Deudor designa como domicilio procesal válido para toda notificación judicial el indicado en la comparecencia y autoriza expresamente su notificación por correo electrónico conforme a la Ley N° 20.886 sobre Tramitación Electrónica.</p>

                            <div class="preview-clause-title">CLÁUSULA SÉPTIMA: GASTOS Y COSTAS JUDICIALES</div>
                            <p>Todas las costas procesales y personales originadas por el cobro judicial de las cuotas impagas serán de cargo exclusivo del Deudor moroso.</p>
                        `;
                    } else {
                        // Opción A: Notarial Bancario con Cláusula de Aceleración y Pagaré (6 Cláusulas - Recomendado)
                        html += `
                            <p style="margin-top:0.6rem;">Las partes mayores de edad acuerdan celebrar el presente Reconocimiento de Deuda sujeto a las siguientes 6 estipulaciones:</p>

                            <div class="preview-clause-title">CLÁUSULA PRIMERA: RECONOCIMIENTO DE DEUDA LÍQUIDA Y EXIGIBLE</div>
                            <p>Don/Doña <span class="highlight-var">${escapeHtml(nomB)}</span> reconoce expresa, libre y espontáneamente adeudar a <span class="highlight-var">${escapeHtml(nomA)}</span> la suma total de <span class="highlight-var" style="font-weight:700; color:#0F2A4A;">$${deudaFmt} CLP</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA SEGUNDA: CAUSA Y ORIGEN DE LA OBLIGACIÓN</div>
                            <p>Se deja constancia de que la deuda proviene de: <span class="highlight-var">${escapeHtml(causa)}</span>, que el Deudor declara conocer, aceptar y liquidar a su total conformidad.</p>

                            <div class="preview-clause-title">CLÁUSULA TERCERA: FORMA Y CALENDARIO DE PAGO</div>
                            <p>La deuda reconocida se pagará en <span class="highlight-var">${escapeHtml(cuotas)} cuotas mensuales y consecutivas</span> de <span class="highlight-var">$${cuotaFmt} CLP</span> pagaderas hasta el día <span class="highlight-var">${escapeHtml(diaPago)}</span> de cada mes calendario mediante transferencia bancaria o vale vista.</p>

                            <div class="preview-clause-title">CLÁUSULA CUARTA: INTERESES PENALES MORATORIOS (LEY N° 18.010)</div>
                            <p>En caso de mora o retraso en el pago de cualquiera de las cuotas, se devengará de pleno derecho: <span class="highlight-var">${escapeHtml(interes)}</span>, computado diariamente sobre el saldo en mora.</p>

                            <div class="preview-clause-title">CLÁUSULA QUINTA: CLÁUSULA DE ACELERACIÓN Y RENUNCIA A REQUERIMIENTO</div>
                            <p>El no pago oportuno de una cualquiera de las cuotas convenidas facultará al Acreedor para considerar vencida y exigible la totalidad de la deuda no pagada, pudiendo demandar de inmediato el cobro total del saldo insoluto más intereses y costas (Cláusula de Aceleración ipso facto), renunciando el Deudor a todo requerimiento previo de pago o interpelación judicial.</p>

                            <div class="preview-clause-title">CLÁUSULA SEXTA: PAGARÉ EN GARANTÍA, DOMICILIO Y JURISDICCIÓN</div>
                            <p>Régimen de títulos ejecutivos: <span class="highlight-var">${escapeHtml(pagare)}</span>. Para todos los efectos legales, las partes fijan domicilio especial y único en la comuna y ciudad de Santiago, prorrogando expresamente jurisdicción y competencia ante sus Tribunales Ordinarios de Justicia.</p>
                        `;
                    }
                } else if (CURRENT_TEMPLATE.slug === 'poder-especial-privado') {
                    const modPoder = document.getElementById('f_poder_modalidad')?.value || 'opcion_a';
                    const fac = document.getElementById('f_poder_facultades')?.value || 'Representar al mandante en gestiones administrativas';
                    const vig = document.getElementById('f_poder_vigencia')?.value || '6 meses contados desde la firma digital';
                    const del = document.getElementById('f_poder_delegar')?.value || 'Sin facultad de delegación ni sustitución';
                    const cuentas = document.getElementById('f_poder_cuentas')?.value || 'Rendición de cuenta al término del encargo con culpa leve';

                    html = `
                        <p>En la ciudad de <strong>${escapeHtml(comA || 'Santiago')}</strong>, República de Chile, a <strong>${new Date().toLocaleDateString('es-CL')}</strong>, comparecen:</p>
                        
                        <p style="margin-top:0.6rem;">
                            <strong>POR UNA PARTE (MANDANTE):</strong> Don/Doña <span class="highlight-var">${escapeHtml(nomA)}</span>, cédula nacional de identidad número <span class="highlight-var">${escapeHtml(rutA)}</span>, de nacionalidad y estado civil <span class="highlight-var">${escapeHtml(civilA)}</span>, profesión u oficio <span class="highlight-var">${escapeHtml(profA)}</span>, con domicilio en <span class="highlight-var">${escapeHtml(domA)}</span>, comuna de <span class="highlight-var">${escapeHtml(comA)}</span>, en adelante el <strong>«Mandante»</strong>; y
                        </p>
                        
                        <p style="margin-top:0.6rem;">
                            <strong>POR LA OTRA PARTE (MANDATARIO):</strong> Don/Doña <span class="highlight-var">${escapeHtml(nomB)}</span>, cédula nacional de identidad número <span class="highlight-var">${escapeHtml(rutB)}</span>, de nacionalidad y estado civil <span class="highlight-var">${escapeHtml(civilB)}</span>, profesión u oficio <span class="highlight-var">${escapeHtml(profB)}</span>, con domicilio en <span class="highlight-var">${escapeHtml(domB)}</span>, comuna de <span class="highlight-var">${escapeHtml(comB)}</span>, en adelante el <strong>«Mandatario o Apoderado»</strong>.
                        </p>

                        <p style="margin-top:0.6rem;">Los comparecientes mayores de edad, plenamente capaces, acuerdan otorgar el presente mandato especial al tenor de las siguientes estipulaciones:</p>
                    `;

                    if (modPoder === 'opcion_b') {
                        // Opción B: Representación en Asambleas de Copropietarios (Ley 21.442 - 4 Cláusulas)
                        const edif = document.getElementById('f_poder_edificio')?.value || 'Comunidad Edificio Nueva Providencia';
                        const unidad = document.getElementById('f_poder_unidad')?.value || 'Departamento 402 y bodega';
                        const asamTipo = document.getElementById('f_poder_asamblea_tipo')?.value || 'Voz y voto pleno para asambleas de copropietarios';

                        html += `
                            <div class="preview-clause-title">CLÁUSULA PRIMERA: DOMINIO DE LA UNIDAD INMOBILIARIA</div>
                            <p>El Mandante declara ser legítimo y exclusivo propietario de la siguiente unidad: <span class="highlight-var" style="font-weight:600;">${escapeHtml(unidad)}</span>, ubicada en el condominio o edificio <span class="highlight-var" style="font-weight:600;">${escapeHtml(edif)}</span>, regido por la Ley N° 21.442 sobre Copropiedad Inmobiliaria.</p>

                            <div class="preview-clause-title">CLÁUSULA SEGUNDA: FACULTADES DE VOZ Y VOTO EN ASAMBLEAS (LEY N° 21.442)</div>
                            <p>Por este instrumento, el Mandante confiere poder especial suficiente al Mandatario para que en su nombre y representación asista con derecho a voz y voto a las Asambleas Ordinarias y Extraordinarias de Copropietarios, facultándolo expresamente para: <span class="highlight-var">${escapeHtml(asamTipo)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA TERCERA: VIGENCIA Y REVOCABILIDAD</div>
                            <p>El presente poder regirá por un plazo de: <span class="highlight-var">${escapeHtml(vig)}</span>, pudiendo ser revocado en cualquier momento por el Mandante mediante comunicación escrita a la Administración del Edificio, y se estipula: <span class="highlight-var">${escapeHtml(del)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA CUARTA: RESPONSABILIDAD Y FIRMA DE ACTAS</div>
                            <p>El Mandatario queda expresamente facultado para suscribir la lista de asistencia y las actas de asamblea correspondientes. Régimen de responsabilidad: <span class="highlight-var">${escapeHtml(cuentas)}</span>.</p>
                        `;
                    } else if (modPoder === 'opcion_c') {
                        // Opción C: Trámites de Vehículos Motorizados (Registro Civil / PRT - 5 Cláusulas)
                        const pat = document.getElementById('f_poder_auto_patente')?.value || 'BB-CC-34';
                        const auto = document.getElementById('f_poder_auto_datos')?.value || 'Vehículo motorizado';
                        const tramites = document.getElementById('f_poder_auto_tramites')?.value || 'Trámites de padrón y revisión técnica';

                        html += `
                            <div class="preview-clause-title">CLÁUSULA PRIMERA: INDIVIDUALIZACIÓN DEL VEHÍCULO MOTORIZADO</div>
                            <p>El Mandante declara ser legítimo propietario del vehículo motorizado: <strong><span class="highlight-var">${escapeHtml(auto)}</span></strong>, Placa Patente Única (PPU) <strong><span class="highlight-var">${escapeHtml(pat)}</span></strong>, inscrito a su nombre en el Registro de Vehículos Motorizados (RVM) del Servicio de Registro Civil e Identificación.</p>

                            <div class="preview-clause-title">CLÁUSULA SEGUNDA: FACULTADES ESPECIALES ANTE EL REGISTRO CIVIL Y PRT</div>
                            <p>El Mandante confiere poder especial amplio y suficiente al Mandatario para que en su representación tramite, gestione y suscriba: <span class="highlight-var">${escapeHtml(tramites)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA TERCERA: GESTIONES MUNICIPALES Y TRÁNSITO</div>
                            <p>El Mandatario queda habilitado para comparecer ante Direcciones de Tránsito municipales a efectos de pagar el Permiso de Circulación, contratar el Seguro Obligatorio de Accidentes Personales (SOAP) y tramitar duplicados de sellos verdes u homologaciones.</p>

                            <div class="preview-clause-title">CLÁUSULA CUARTA: VIGENCIA Y PROHIBICIÓN DE DISPOSICIÓN PATRIMONIAL</div>
                            <p>El presente poder tendrá una duración de: <span class="highlight-var">${escapeHtml(vig)}</span>, actuando <span class="highlight-var">${escapeHtml(del)}</span>. Se deja expresa constancia de que este mandato NO faculta al Mandatario para vender, donar, prendar ni transferir el dominio del vehículo.</p>

                            <div class="preview-clause-title">CLÁUSULA QUINTA: RENDICIÓN DE CUENTAS Y LEGISLACIÓN</div>
                            <p>El Mandatario responderá de sus actos conforme a las reglas del mandato civil: <span class="highlight-var">${escapeHtml(cuentas)}</span>, sometiéndose las partes a los tribunales ordinarios de Santiago.</p>
                        `;
                    } else {
                        // Opción A: Mandato Administrativo / Trámites y Encomiendas (5 Cláusulas - Recomendado)
                        html += `
                            <div class="preview-clause-title">CLÁUSULA PRIMERA: OBJETO DEL MANDATO Y ENCARGO</div>
                            <p>El Mandante confiere poder especial al Mandatario, quien acepta expresamente, para que en su nombre y representación realice todas las gestiones y actos jurídicos necesarios para el cumplimiento de los encargos encomendados en este instrumento.</p>

                            <div class="preview-clause-title">CLÁUSULA SEGUNDA: FACULTADES ESPECÍFICAS DELEGADAS</div>
                            <p>El Mandatario queda expresamente facultado para: <span class="highlight-var" style="font-weight:600;">${escapeHtml(fac)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA TERCERA: VIGENCIA DEL PODER ESPECIAL</div>
                            <p>El presente mandato tendrá una vigencia acotada de: <strong><span class="highlight-var">${escapeHtml(vig)}</span></strong>, vencida la cual cesarán de pleno derecho las facultades delegadas sin necesidad de notificación judicial.</p>

                            <div class="preview-clause-title">CLÁUSULA CUARTA: DELEGACIÓN Y SUSTITUCIÓN</div>
                            <p>Régimen de delegación: <strong><span class="highlight-var">${escapeHtml(del)}</span></strong>. Toda actuación ejecutada por un tercero no autorizado carecerá de validez frente al Mandante.</p>

                            <div class="preview-clause-title">CLÁUSULA QUINTA: RENDICIÓN DE CUENTAS, RESPONSABILIDAD Y JURISDICCIÓN</div>
                            <p>De conformidad a los Artículos 2129 y 2155 del Código Civil: <span class="highlight-var">${escapeHtml(cuentas)}</span>. Para todos los efectos legales, las partes fijan domicilio convencional en la comuna y ciudad de Santiago.</p>
                        `;
                    }
                } else if (CURRENT_TEMPLATE.slug === 'prestacion-servicios-honorarios') {
                    const modServ = document.getElementById('f_serv_modalidad')?.value || 'opcion_a';
                    const servDesc = document.getElementById('f_servicio_desc')?.value || 'Consultoría especializada y servicios técnicos';
                    const honorario = parseInt(document.getElementById('f_honorario_monto')?.value || '0', 10);
                    const honorFmt = new Intl.NumberFormat('es-CL').format(honorario);
                    const retencion = document.getElementById('f_retencion')?.value || 'Con retención legal efectuada por el mandante';
                    const formaPago = document.getElementById('f_serv_forma_pago')?.value || 'Dentro de los primeros 5 días hábiles';
                    const avisoPrevio = document.getElementById('f_serv_aviso_previo')?.value || '30 días corridos de anticipación';

                    html = `
                        <p>En la ciudad de <strong>${escapeHtml(comA || 'Santiago')}</strong>, República de Chile, a <strong>${new Date().toLocaleDateString('es-CL')}</strong>, comparecen:</p>
                        
                        <p style="margin-top:0.6rem;">
                            <strong>POR UNA PARTE:</strong> La entidad o persona <span class="highlight-var">${escapeHtml(nomA)}</span>, RUT N° <span class="highlight-var">${escapeHtml(rutA)}</span>, Actividad / Giro: <span class="highlight-var">${escapeHtml(civilA)}</span>, con domicilio en <span class="highlight-var">${escapeHtml(domA)}</span>, comuna de <span class="highlight-var">${escapeHtml(comA)}</span>, debidamente representada por <span class="highlight-var">${escapeHtml(profA)}</span>, en adelante el <strong>«Mandante»</strong>; y
                        </p>
                        
                        <p style="margin-top:0.6rem;">
                            <strong>POR LA OTRA PARTE:</strong> Don/Doña <span class="highlight-var">${escapeHtml(nomB)}</span>, cédula nacional de identidad número <span class="highlight-var">${escapeHtml(rutB)}</span>, antecedentes: <span class="highlight-var">${escapeHtml(civilB)}</span>, de profesión u oficio <span class="highlight-var">${escapeHtml(profB)}</span>, con domicilio en <span class="highlight-var">${escapeHtml(domB)}</span>, comuna de <span class="highlight-var">${escapeHtml(comB)}</span>, en adelante el <strong>«Profesional»</strong>.
                        </p>

                        <p style="margin-top:0.6rem;">
                            Las partes mayores de edad, en pleno ejercicio de sus facultades civiles, convienen en celebrar el presente Contrato de Prestación de Servicios Profesionales regulado por el Artículo 2006 y siguientes del Código Civil, al tenor de las siguientes estipulaciones:
                        </p>

                        <div class="preview-clause-title">CLÁUSULA PRIMERA: OBJETO Y ENCARGO PROFESIONAL</div>
                        <p>El Mandante encomienda al Profesional, quien acepta para sí, la prestación de los siguientes servicios técnicos y profesionales especializados:<br>
                        <span class="highlight-var" style="font-weight:600;">${escapeHtml(servDesc)}</span>.</p>

                        <div class="preview-clause-title">CLÁUSULA SEGUNDA: HONORARIOS Y RÉGIMEN TRIBUTARIO</div>
                        <p>Por la debida y oportuna ejecución de los servicios encomendados, el Mandante pagará al Profesional la suma bruta de <span class="highlight-var" style="font-weight:700; color:#0F2A4A;">$${honorFmt} CLP</span>.<br>
                        El pago se efectuará: <span class="highlight-var">${escapeHtml(formaPago)}</span>, previa emisión y envío de la respectiva Boleta de Honorarios Electrónica (BHE).<br>
                        Régimen tributario: <span class="highlight-var">${escapeHtml(retencion)}</span> conforme a las normas de la Ley sobre Impuesto a la Renta y circulares del SII.</p>
                    `;

                    if (modServ === 'opcion_b') {
                        // Opción B: Por Hito / Proyecto Cerrado (7 Cláusulas)
                        const hitos = document.getElementById('f_serv_hitos_detalle')?.value || 'Entregables por fases aprobadas';
                        const garantia = document.getElementById('f_serv_garantia_tecnica')?.value || '60 días de soporte correctivo';

                        html += `
                            <div class="preview-clause-title">CLÁUSULA TERCERA: FASES, ENTREGABLES Y CRITERIOS DE ACEPTACIÓN</div>
                            <p>La ejecución y los pagos parciales se estructuran bajo el siguiente esquema de hitos verificables:<br>
                            <span class="highlight-var" style="white-space:pre-line;">${escapeHtml(hitos)}</span>.<br>
                            Cada hito se entenderá completado una vez que el Mandante otorgue su aprobación formal por escrito dentro de los 5 días hábiles siguientes a su presentación.</p>

                            <div class="preview-clause-title">CLÁUSULA CUARTA: GARANTÍA TÉCNICA Y SOPORTE CORRECTIVO POST-ENTREGA</div>
                            <p>El Profesional garantiza la calidad técnica, estabilidad y funcionalidad de los entregables conforme a los estándares de la industria, obligándose a: <span class="highlight-var">${escapeHtml(garantia)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA QUINTA: PROPIEDAD INTELECTUAL DE LOS ENTREGABLES</div>
                            <p>Una vez pagada la totalidad de los honorarios correspondientes al hito o entrega final, la titularidad patrimonial sobre todos los informes, planos, código fuente, desarrollos o diseños elaborados se transferirá íntegra y exclusivamente al Mandante (Ley N° 17.336), conservando el Profesional únicamente sus derechos morales irrenunciables.</p>

                            <div class="preview-clause-title">CLÁUSULA SEXTA: CONFIDENCIALIDAD Y DEBER DE RESERVA</div>
                            <p>El Profesional se compromete a mantener estricta reserva de toda información técnica, financiera y estratégica del Mandante a la que acceda con ocasión del servicio, subsistiendo este deber indefinidamente tras la conclusión del proyecto.</p>

                            <div class="preview-clause-title">CLÁUSULA SÉPTIMA: TÉRMINO ANTICIPADO Y JURISDICCIÓN</div>
                            <p>Cualquiera de las partes podrá poner término anticipado al contrato con <span class="highlight-var">${escapeHtml(avisoPrevio)}</span>, liquidándose exclusivamente los hitos efectivamente concluidos y aprobados. Para todos los efectos legales, las partes fijan domicilio en la ciudad de Santiago y se someten a sus tribunales ordinarios.</p>
                        `;
                    } else if (modServ === 'opcion_c') {
                        // Opción C: SLA Corporativo / Servicios Continuos con Penalizaciones (9 Cláusulas)
                        const slaTiempo = document.getElementById('f_serv_sla_tiempo')?.value || 'Crítico: 2h / Normal: 24h';
                        const slaMulta = document.getElementById('f_serv_sla_multa')?.value || '2% por hora de retardo';
                        const slaSeguro = document.getElementById('f_serv_sla_seguro')?.value || 'Sustitución en 5 días y responsabilidad civil';

                        html += `
                            <div class="preview-clause-title">CLÁUSULA TERCERA: ACUERDOS DE NIVEL DE SERVICIO (SLA) Y DISPONIBILIDAD</div>
                            <p>El Profesional y su equipo técnico se comprometen a prestar los servicios continuos asegurando los siguientes niveles de atención:<br>
                            <span class="highlight-var" style="font-weight:600;">${escapeHtml(slaTiempo)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA CUARTA: AUDITORÍA DE CALIDAD Y PENALIZACIONES POR INCUMPLIMIENTO</div>
                            <p>El Mandante auditará mensualmente el cumplimiento de los indicadores SLA pactados. En caso de retraso o incumplimiento atribuible al Profesional, se aplicará la siguiente penalización deducible de la liquidación mensual: <br>
                            <span class="highlight-var" style="color:#DC2626; font-weight:600;">${escapeHtml(slaMulta)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA QUINTA: CONTINUIDAD OPERATIVA Y SUSTITUCIÓN DE PERSONAL CLAVE</div>
                            <p>El Profesional garantiza la asignación de profesionales idóneos y titulados para el servicio. Procedimiento de reemplazo y resguardo: <span class="highlight-var">${escapeHtml(slaSeguro)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA SEXTA: AUTONOMÍA TÉCNICA E INDEPENDENCIA PATRIMONIAL</div>
                            <p>El Profesional ejecutará las labores con total autonomía técnica y con sus propios medios materiales, asumiendo la exclusiva responsabilidad respecto de sus colaboradores y dependientes, sin que exista vínculo laboral alguno con el Mandante.</p>

                            <div class="preview-clause-title">CLÁUSULA SÉPTIMA: PROPIEDAD INTELECTUAL Y CONFIDENCIALIDAD</div>
                            <p>Todos los desarrollos, scripts, bases de datos y metodologías adaptadas pertenecerán en forma exclusiva al Mandante al amparo de las Leyes 17.336 y 19.039, rigiendo secreto profesional perpetuo.</p>

                            <div class="preview-clause-title">CLÁUSULA OCTAVA: VIGENCIA Y CONDICIONES DE RESCISIÓN</div>
                            <p>El presente contrato tendrá vigencia indefinida sujeta a evaluación periódica de SLAs, pudiendo rescindirlo unilateralmente cualquiera de las partes con <span class="highlight-var">${escapeHtml(avisoPrevio)}</span> o en forma inmediata por reiteración de multas graves.</p>

                            <div class="preview-clause-title">CLÁUSULA NOVENA: DOMICILIO Y TRIBUNALES COMPETENTES</div>
                            <p>Las partes fijan su domicilio convencional en la comuna y ciudad de Santiago, sometiéndose a la competencia de sus Juzgados Ordinarios de Letras en lo Civil.</p>
                        `;
                    } else {
                        // Opción A: Civil Profesional con Blindaje Anti-Laboralidad (8 Cláusulas - Recomendado)
                        html += `
                            <div class="preview-clause-title">CLÁUSULA TERCERA: EXCLUSIÓN CATEGÓRICA DE SUBORDINACIÓN Y DEPENDENCIA</div>
                            <p>Las partes declaran expresa y solemnemente que el presente contrato es de naturaleza estrictamente civil conforme al Artículo 2006 del Código Civil, careciendo de vínculo laboral de subordinación y dependencia. En consecuencia, el Profesional:<br>
                            a) No está sujeto a jornada de trabajo, registro de asistencia ni horario rígido impuesto por el Mandante;<br>
                            b) No recibe órdenes jerárquicas directas ni está sujeto a potestad disciplinaria patronal;<br>
                            c) Cuenta con plena y absoluta autonomía técnica para determinar la forma, lugar e instrumentos para prestar sus servicios;<br>
                            d) No goza de exclusividad, pudiendo prestar libremente servicios para otras personas naturales o jurídicas.</p>

                            <div class="preview-clause-title">CLÁUSULA CUARTA: PROVISIÓN DE MEDIOS E INDEMNIDAD</div>
                            <p>El Profesional utilizará sus propios medios computacionales, licencias, vehículos y herramientas para el cumplimiento de sus labores, no teniendo derecho a prestaciones laborales tales como feriado legal, gratificaciones, asignaciones de colación o movilización, ni cotizaciones de seguridad social patronales.</p>

                            <div class="preview-clause-title">CLÁUSULA QUINTA: PROPIEDAD INTELECTUAL Y ENTREGA DE RESULTADOS</div>
                            <p>Todos los estudios, informes, diagnósticos, creaciones técnicas, código y documentación generada con ocasión de este contrato pertenecerán íntegra y exclusivamente al Mandante una vez satisfechos los honorarios acordados, en conformidad a la Ley N° 17.336 sobre Propiedad Intelectual.</p>

                            <div class="preview-clause-title">CLÁUSULA SEXTA: CONFIDENCIALIDAD Y SECRETO PROFESIONAL</div>
                            <p>El Profesional se obliga a guardar estricta reserva y secreto profesional respecto de toda información, datos personales, estrategias y antecedentes técnicos o comerciales a los que tenga acceso en virtud de este contrato, manteniéndose vigente este deber por un lapso no inferior a tres años tras su término.</p>

                            <div class="preview-clause-title">CLÁUSULA SÉPTIMA: VIGENCIA Y TÉRMINO ANTICIPADO (DESAHUCIO CIVIL)</div>
                            <p>El presente contrato entrará en vigencia a contar de la firma electrónica. Cualquiera de las partes podrá ponerle término anticipado, sin necesidad de invocar causa y sin derecho a indemnización alguna, dando aviso escrito a la otra con a lo menos <span class="highlight-var">${escapeHtml(avisoPrevio)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA OCTAVA: DOMICILIO, LEY APLICABLE Y JURISDICCIÓN</div>
                            <p>Para todos los efectos legales y judiciales emanados del presente contrato, las partes fijan su domicilio en la comuna y ciudad de Santiago y prorrogan competencia en sus Tribunales Ordinarios de Justicia en lo Civil, renunciando a cualquier otro fuero.</p>
                        `;
                    }
                } else if (CURRENT_TEMPLATE.slug === 'autorizacion-domicilio-tributario-sii') {
                    const modSii = document.getElementById('f_sii_modalidad')?.value || 'opcion_a';
                    const siiDir = document.getElementById('f_sii_direccion')?.value || 'Av. Andrés Bello 2711, Piso 8, Oficina 802, Las Condes, Santiago';
                    const siiRol = document.getElementById('f_sii_rol')?.value || '1234-56 de Las Condes';
                    const siiDest = document.getElementById('f_sii_destino')?.value || 'Domicilio tributario, comercial, postal y administrativo exclusivo';
                    const siiVig = document.getElementById('f_sii_vigencia')?.value || 'Indefinida mientras subsista el giro de la sociedad';
                    const siiRest = document.getElementById('f_sii_restitucion')?.value || 'Aviso escrito previo de 60 días corridos para que la empresa traslade su domicilio tributario en el SII';

                    if (modSii === 'opcion_c') {
                        // Opción C: Declaración Jurada Simple Unipersonal del Propietario (4 Cláusulas)
                        const apercib = document.getElementById('f_sii_apercibimiento')?.value || 'Bajo fe de juramento y apercibimiento del Art. 210 del Código Penal en caso de falsedad en declaración jurada ante la autoridad tributaria';
                        
                        html = `
                            <p>En la ciudad de <strong>${escapeHtml(comA || 'Santiago')}</strong>, República de Chile, a <strong>${new Date().toLocaleDateString('es-CL')}</strong>, comparece:</p>
                            
                            <p style="margin-top:0.6rem;">
                                <strong>EL PROPIETARIO DECLARANTE:</strong> Don/Doña <span class="highlight-var">${escapeHtml(nomA)}</span>, cédula nacional de identidad número <span class="highlight-var">${escapeHtml(rutA)}</span>, de nacionalidad y estado civil <span class="highlight-var">${escapeHtml(civilA)}</span>, profesión u oficio <span class="highlight-var">${escapeHtml(profA)}</span>, con domicilio en <span class="highlight-var">${escapeHtml(domA)}</span>, comuna de <span class="highlight-var">${escapeHtml(comA)}</span>, quien en pleno uso de sus facultades civiles viene en formular la siguiente declaración solemne ante el Servicio de Impuestos Internos (SII):
                            </p>

                            <div class="preview-clause-title">DECLARACIÓN PRIMERA: CALIDAD DE PROPIETARIO Y ROL DE AVALÚO FISCAL</div>
                            <p>El declarante declara bajo fe de juramento ser el exclusivo y legítimo propietario del bien raíz ubicado en <span class="highlight-var" style="font-weight:600;">${escapeHtml(siiDir)}</span>, enrolado para efectos fiscales ante el Servicio de Impuestos Internos bajo el <strong>Rol N° <span class="highlight-var">${escapeHtml(siiRol)}</span></strong>.</p>

                            <div class="preview-clause-title">DECLARACIÓN SEGUNDA: AUTORIZACIÓN EXPRESA DE USO Y DESTINO TRIBUTARIO</div>
                            <p>Por el presente instrumento, autoriza en forma libre, expresa e irrevocable para los trámites tributarios pertinentes, que la persona jurídica o contribuyente <span class="highlight-var" style="font-weight:700; color:#0F2A4A;">${escapeHtml(nomB)}</span> (RUT N° <span class="highlight-var">${escapeHtml(rutB)}</span>) fije, acredite y mantenga su <strong>domicilio tributario, comercial y administrativo</strong> en el inmueble singularizado precedentemente, para efectos de inicio de actividades, verificación de actividad, timbraje y emisión de documentos tributarios electrónicos (DTE).</p>

                            <div class="preview-clause-title">DECLARACIÓN TERCERA: DESTINO EXCLUSIVO Y VIGENCIA</div>
                            <p>Se deja constancia de que la autorización se otorga con carácter de: <span class="highlight-var">${escapeHtml(siiDest)}</span>, con una vigencia de <span class="highlight-var">${escapeHtml(siiVig)}</span>, no existiendo gravamen, prohibición ni impedimento contractual alguno que limite la presente autorización.</p>

                            <div class="preview-clause-title">DECLARACIÓN CUARTA: APERCIBIMIENTO LEGAL Y RESPONSABILIDAD PENAL (ART. 210 CP)</div>
                            <p>El declarante asume plena responsabilidad legal sobre la autenticidad de lo manifestado, declarando expresamente conocer las sanciones prescritas en el artículo 210 del Código Penal en relación al perjurio y falsedad en declaraciones formuladas ante la autoridad pública y tributaria: <span class="highlight-var" style="color:#B45309; font-weight:600;">${escapeHtml(apercib)}</span>.</p>
                        `;
                    } else if (modSii === 'opcion_b') {
                        // Opción B: Autorización por Subarrendamiento / Espacio Co-Work (6 Cláusulas)
                        const facCowork = document.getElementById('f_sii_facultad_cowork')?.value || 'Facultad expresa según contrato de arrendamiento matriz y estatutos del centro de negocios';
                        const servVirt = document.getElementById('f_sii_servicios_virtual')?.value || 'Recepción de correspondencia postal, notificación del SII y uso de salas de reuniones';

                        html = `
                            <p>En la ciudad de <strong>${escapeHtml(comA || 'Santiago')}</strong>, República de Chile, a <strong>${new Date().toLocaleDateString('es-CL')}</strong>, comparecen:</p>
                            
                            <p style="margin-top:0.6rem;">
                                <strong>POR UNA PARTE:</strong> La entidad administradora y operadora del centro de negocios / espacio de trabajo colaborativo <span class="highlight-var">${escapeHtml(nomA)}</span>, RUT N° <span class="highlight-var">${escapeHtml(rutA)}</span>, Actividad / Giro: <span class="highlight-var">${escapeHtml(civilA)}</span>, con domicilio en <span class="highlight-var">${escapeHtml(domA)}</span>, debidamente representada por su Representante Legal <span class="highlight-var">${escapeHtml(profA)}</span>, en adelante el <strong>«Autorizante / Operador Co-Work»</strong>; y
                            </p>
                            
                            <p style="margin-top:0.6rem;">
                                <strong>POR LA OTRA PARTE:</strong> La sociedad o contribuyente <span class="highlight-var">${escapeHtml(nomB)}</span>, RUT N° <span class="highlight-var">${escapeHtml(rutB)}</span>, debidamente representada por don/doña <span class="highlight-var">${escapeHtml(profB)}</span>, cédula de identidad N° <span class="highlight-var">${escapeHtml(civilB)}</span>, con domicilio en <span class="highlight-var">${escapeHtml(domB)}</span>, comuna de <span class="highlight-var">${escapeHtml(comB)}</span>, en adelante el <strong>«Usuario / Contribuyente»</strong>.
                            </p>

                            <p style="margin-top:0.6rem;">Las partes comparecientes convienen en celebrar el presente contrato de autorización y cesión de domicilio al tenor de las siguientes 6 estipulaciones:</p>

                            <div class="preview-clause-title">CLÁUSULA PRIMERA: INMUEBLE, INSTALACIONES Y ROL DE AVALÚO FISCAL</div>
                            <p>El Operador Co-Work es legítimo poseedor y administrador del inmueble y dependencias comerciales ubicadas en <span class="highlight-var" style="font-weight:600;">${escapeHtml(siiDir)}</span>, enrolado en el Servicio de Impuestos Internos bajo el <strong>Rol N° <span class="highlight-var">${escapeHtml(siiRol)}</span></strong>.</p>

                            <div class="preview-clause-title">CLÁUSULA SEGUNDA: FACULTADES EXPRESAS DE CESIÓN Y SUBARRENDAMIENTO</div>
                            <p>El Operador declara y acredita contar con las debidas facultades legales y contractuales para autorizar el uso de domicilio tributario a terceros: <span class="highlight-var">${escapeHtml(facCowork)}</span>, cumpliendo cabalmente con las exigencias impartidas por el SII en su Circular N° 31 de 2007.</p>

                            <div class="preview-clause-title">CLÁUSULA TERCERA: SERVICIOS DE OFICINA VIRTUAL Y RECEPCIÓN TRIBUTARIA</div>
                            <p>El Operador autoriza formalmente al Usuario para fijar en el inmueble su domicilio tributario, comercial y postal oficial ante el SII y la Municipalidad respectiva, incluyendo los siguientes servicios anexos: <span class="highlight-var">${escapeHtml(servVirt)}</span>.</p>

                            <div class="preview-clause-title">CLÁUSULA CUARTA: DESTINO EXCLUSIVO Y FISCALIZACIÓN DEL SII</div>
                            <p>El inmueble será utilizado única y exclusivamente como: <span class="highlight-var">${escapeHtml(siiDest)}</span>. El Usuario se obliga a mantener disponible en el domicilio su documentación tributaria, patente comercial y autorizaciones sectoriales para facilitar las inspecciones y visitas de verificación de actividad de funcionarios del SII.</p>

                            <div class="preview-clause-title">CLÁUSULA QUINTA: VIGENCIA, PRÓRROGA Y TRASLADO DE DOMICILIO</div>
                            <p>La presente autorización tendrá una vigencia de <span class="highlight-var">${escapeHtml(siiVig)}</span>. Al término del contrato, regirá el siguiente procedimiento: <span class="highlight-var">${escapeHtml(siiRest)}</span>, debiendo acreditar el Usuario dicho cambio con el certificado respectivo emitido por el SII.</p>

                            <div class="preview-clause-title">CLÁUSULA SEXTA: DOMICILIO CONVENCIONAL Y JURISDICCIÓN</div>
                            <p>Para todos los efectos derivados de este contrato, las partes fijan domicilio convencional en la comuna y ciudad de Santiago y se someten a sus tribunales ordinarios de justicia.</p>
                        `;
                    } else {
                        // Opción A: Comodato Gratuito Inmobiliario - Formato Estándar SII Art. 2174 CC (5 Cláusulas - Recomendado)
                        html = `
                            <p>En la ciudad de <strong>${escapeHtml(comA || 'Santiago')}</strong>, República de Chile, a <strong>${new Date().toLocaleDateString('es-CL')}</strong>, comparecen:</p>
                            
                            <p style="margin-top:0.6rem;">
                                <strong>POR UNA PARTE:</strong> Don/Doña <span class="highlight-var">${escapeHtml(nomA)}</span>, cédula nacional de identidad número <span class="highlight-var">${escapeHtml(rutA)}</span>, de nacionalidad y estado civil <span class="highlight-var">${escapeHtml(civilA)}</span>, profesión u oficio <span class="highlight-var">${escapeHtml(profA)}</span>, con domicilio en <span class="highlight-var">${escapeHtml(domA)}</span>, comuna de <span class="highlight-var">${escapeHtml(comA)}</span>, en adelante el <strong>«Comodante / Propietario»</strong>; y
                            </p>
                            
                            <p style="margin-top:0.6rem;">
                                <strong>POR LA OTRA PARTE:</strong> La entidad o sociedad <span class="highlight-var">${escapeHtml(nomB)}</span>, RUT N° <span class="highlight-var">${escapeHtml(rutB)}</span>, debidamente representada por su Representante Legal don/doña <span class="highlight-var">${escapeHtml(profB)}</span>, cédula nacional de identidad número <span class="highlight-var">${escapeHtml(civilB)}</span>, con domicilio en <span class="highlight-var">${escapeHtml(domB)}</span>, comuna de <span class="highlight-var">${escapeHtml(comB)}</span>, en adelante la <strong>«Comodataria / Empresa»</strong>.
                            </p>

                            <p style="margin-top:0.6rem;">Las partes mayores de edad convienen en celebrar el siguiente contrato de comodato o préstamo de uso al amparo del Artículo 2174 y siguientes del Código Civil y Circular N° 31 de 2007 del SII, sujeto a las siguientes 5 estipulaciones:</p>

                            <div class="preview-clause-title">CLÁUSULA PRIMERA: INDIVIDUALIZACIÓN DEL INMUEBLE Y ROL DE AVALÚO FISCAL</div>
                            <p>El Comodante declara ser el único y legítimo dueño del bien raíz ubicado en <span class="highlight-var" style="font-weight:600;">${escapeHtml(siiDir)}</span>, individualizado ante el Servicio de Impuestos Internos con el <strong>Rol de Avalúo Fiscal N° <span class="highlight-var">${escapeHtml(siiRol)}</span></strong>.</p>

                            <div class="preview-clause-title">CLÁUSULA SEGUNDA: OTORGAMIENTO DE COMODATO GRATUITO (ART. 2174 CÓDIGO CIVIL)</div>
                            <p>Por este instrumento, el Comodante entrega en comodato o préstamo de uso a título enteramente gratuito a la Comodataria, quien acepta para sí, el uso y goce de una parte determinada o de la totalidad del inmueble singularizado precedentemente, autorizándola de modo expreso a señalarlo, acreditarlo y registrarlo como su <strong>domicilio tributario, comercial, postal y legal</strong> ante el Servicio de Impuestos Internos (SII), Municipalidades, Tesorería General de la República y organismos públicos pertinentes.</p>

                            <div class="preview-clause-title">CLÁUSULA TERCERA: DESTINO EXCLUSIVO Y PROHIBICIÓN DE CESIÓN</div>
                            <p>El inmueble prestado en comodato se destinará exclusivamente a: <span class="highlight-var">${escapeHtml(siiDest)}</span>. Queda expresamente prohibido a la Comodataria subarrendar, ceder o transferir a terceros, a cualquier título, el uso del inmueble o del domicilio tributario conferido sin la expresa y previa autorización escrita del Comodante.</p>

                            <div class="preview-clause-title">CLÁUSULA CUARTA: VIGENCIA Y PROCEDIMIENTO DE RESTITUCIÓN / REVOCACIÓN</div>
                            <p>El presente comodato tendrá una duración de: <span class="highlight-var">${escapeHtml(siiVig)}</span>. No obstante lo anterior, el Comodante podrá requerir la restitución del inmueble y el cese del domicilio tributario conforme al siguiente procedimiento: <span class="highlight-var">${escapeHtml(siiRest)}</span>, debiendo la Comodataria tramitar y acreditar ante el Comodante el cambio oficial de domicilio ante el SII.</p>

                            <div class="preview-clause-title">CLÁUSULA QUINTA: DOMICILIO CONVENCIONAL Y PRÓRROGA DE COMPETENCIA</div>
                            <p>Para todos los efectos legales que emanen del presente contrato, las partes fijan su domicilio convencional en la comuna y ciudad de Santiago, República de Chile, y prorrogan expresamente jurisdicción ante sus Tribunales Ordinarios de Justicia en lo Civil.</p>
                        `;
                    }
                }
            }

            const fechaFirmaHoy = new Date().toLocaleDateString('es-CL', { day: 'numeric', month: 'long', year: 'numeric' });
            const isUnipersonalSig = (typeof isUnipersonal !== 'undefined' && isUnipersonal) || (
                typeof CURRENT_TEMPLATE !== 'undefined' && CURRENT_TEMPLATE.slug === 'autorizacion-domicilio-tributario-sii' && document.getElementById('f_sii_modalidad')?.value === 'opcion_c'
            );

            html += `
                <div class="preview-clause-title">VALIDEZ LEGAL Y JURISDICCIÓN</div>
                <p>El presente documento produce plena fe probatoria conforme a la Ley N° 19.799 de Firma Electrónica, quedando custodiado en la bóveda criptográfica de SinNotario.cl.</p>
                <div style="margin-top:1.75rem; padding-top:1.25rem; border-top:1px dashed #CBD5E1;">
                    <div style="font-size:0.78rem; font-weight:800; color:#0F2A4A; text-transform:uppercase; letter-spacing:0.6px; margin-bottom:0.4rem;">
                        Firmas de las Partes y Fecha de Suscripción
                    </div>
                    <div style="font-size:0.8rem; color:#475569; margin-bottom:1.5rem;">
                        Otorgado en <strong>${escapeHtml(comA || 'Santiago de Chile')}</strong>, con fecha de firma: <strong>${escapeHtml(fechaFirmaHoy)}</strong>.
                    </div>
                    <div style="display:grid; grid-template-columns: ${isUnipersonalSig ? '1fr' : '1fr 1fr'}; gap:1.5rem; text-align:center;">
                        <div style="padding-top:1.5rem;">
                            <div style="border-top:1.5px solid #0F2A4A; width:82%; margin:0 auto 0.45rem;"></div>
                            <div style="font-size:0.82rem; font-weight:700; color:#0F2A4A;">${escapeHtml(nomA || 'Compareciente A')}</div>
                            <div style="font-size:0.74rem; color:#64748B;">RUT: ${escapeHtml(rutA || 'Por definir')}</div>
                            <div style="font-size:0.7rem; color:#94A3B8; margin-top:2px;">Firma Electrónica &bull; ${escapeHtml(fechaFirmaHoy)}</div>
                        </div>
                        ${isUnipersonalSig ? '' : `
                        <div style="padding-top:1.5rem;">
                            <div style="border-top:1.5px solid #0F2A4A; width:82%; margin:0 auto 0.45rem;"></div>
                            <div style="font-size:0.82rem; font-weight:700; color:#0F2A4A;">${escapeHtml(nomB || 'Compareciente B')}</div>
                            <div style="font-size:0.74rem; color:#64748B;">RUT: ${escapeHtml(rutB || 'Por definir')}</div>
                            <div style="font-size:0.7rem; color:#94A3B8; margin-top:2px;">Firma Electrónica &bull; ${escapeHtml(fechaFirmaHoy)}</div>
                        </div>
                        `}
                    </div>
                </div>
            `;

            bodyContainer.innerHTML = html;
            decoratePreviewWithDynamicClauses(bodyContainer);
            scheduleExactPdfPreviewSync(bodyContainer);
        }

        // SOL-0521: Sincronización 1:1 Visor en Vivo = PDF oficial (Única Fuente de la Verdad en DocumentPdfService)
        let previewSyncTimer = null;
        let previewSyncAbort = null;

        function collectLivePreviewFormData() {
            const fd = {
                parte_a_nombre: document.getElementById('f_parte_a_nombre')?.value || '',
                parte_a_rut: document.getElementById('f_parte_a_rut')?.value || '',
                parte_a_email: document.getElementById('f_parte_a_email')?.value || '',
                parte_a_tel: document.getElementById('f_parte_a_tel')?.value || '',
                parte_a_domicilio: document.getElementById('f_parte_a_domicilio')?.value || '',
                parte_a_comuna: document.getElementById('f_parte_a_comuna')?.value || '',
                parte_b_nombre: document.getElementById('f_parte_b_nombre')?.value || '',
                parte_b_rut: document.getElementById('f_parte_b_rut')?.value || '',
                parte_b_domicilio: document.getElementById('f_parte_b_domicilio')?.value || '',
                parte_b_comuna: document.getElementById('f_parte_b_comuna')?.value || ''
            };
            const dyn = document.getElementById('dynamicSpecificFields');
            if (dyn) {
                dyn.querySelectorAll('input, select, textarea').forEach(el => {
                    if (!el.id) return;
                    if (el.type === 'checkbox') {
                        fd[el.id] = el.checked ? '1' : '0';
                    } else {
                        fd[el.id] = el.value;
                    }
                });
            }
            fd.custom_clauses = (customClausesState || [])
                .filter(c => (c.body || '').trim() !== '')
                .map(c => ({ title: (c.title || '').trim(), body: (c.body || '').trim() }));
            fd.excluded_clauses = Object.values(excludedClausesState || {});
            return fd;
        }

        function scheduleExactPdfPreviewSync(bodyContainer) {
            if (!bodyContainer || typeof CURRENT_TEMPLATE === 'undefined' || !CURRENT_TEMPLATE?.slug) return;
            if (previewSyncTimer) clearTimeout(previewSyncTimer);
            previewSyncTimer = setTimeout(async () => {
                if (previewSyncAbort) previewSyncAbort.abort();
                previewSyncAbort = new AbortController();
                try {
                    const res = await fetch('api/index.php?action=preview_clauses', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        signal: previewSyncAbort.signal,
                        body: JSON.stringify({
                            template_slug: CURRENT_TEMPLATE.slug,
                            template_nombre: CURRENT_TEMPLATE.nombre || '',
                            form_data: collectLivePreviewFormData()
                        })
                    });
                    const json = await res.json();
                    if (!json?.success || !Array.isArray(json?.data?.clauses) || !json.data.clauses.length) return;
                    applyExactPdfClausesToPreview(bodyContainer, json.data.clauses);
                } catch (e) {
                    // Ignorar AbortError o usar fallback local ya renderizado
                }
            }, 150);
        }

        function applyExactPdfClausesToPreview(bodyContainer, clauses) {
            const titles = Array.from(bodyContainer.querySelectorAll('.preview-clause-title'));
            const validezEl = titles.find(el => normalizeClauseKey(el.textContent) === 'validez legal y jurisdiccion');
            if (!validezEl) return;

            // Conservar solo la comparecencia inicial (antes de la primera cláusula del cuerpo)
            const firstClauseEl = titles[0];
            if (firstClauseEl && firstClauseEl !== validezEl) {
                let cur = firstClauseEl;
                while (cur && cur !== validezEl) {
                    const next = cur.nextSibling;
                    cur.remove();
                    cur = next;
                }
            }

            const frag = document.createDocumentFragment();
            clauses.forEach((c) => {
                const rawTitle = (c.title || '').trim();
                const normKey = normalizeClauseKey(rawTitle);
                const isExcluded = Boolean(c.excluded) || Boolean(normKey && excludedClausesState[normKey]);

                const titleDiv = document.createElement('div');
                titleDiv.className = 'preview-clause-title' + (isExcluded ? ' sn-clause-excluded' : '');
                if (c.is_custom) {
                    titleDiv.style.setProperty('color', '#0369A1', 'important');
                }

                const spanTxt = document.createElement('span');
                spanTxt.textContent = rawTitle;
                titleDiv.appendChild(spanTxt);

                if (c.is_custom) {
                    const badge = document.createElement('span');
                    badge.style.cssText = 'font-size:0.65rem; background:#E0F2FE; color:#0369A1; padding:2px 7px; border-radius:999px;';
                    badge.textContent = 'AGREGADA';
                    titleDiv.appendChild(badge);
                } else if (normKey && normKey !== 'validez legal y jurisdiccion') {
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'sn-clause-toggle-btn' + (isExcluded ? ' is-excluded' : '');
                    btn.textContent = isExcluded ? 'Restaurar' : 'Omitir';
                    btn.title = isExcluded ? 'Volver a incluir esta cláusula en el PDF' : 'Quitar esta cláusula solo de este documento';
                    btn.onclick = () => toggleExcludePreviewClause(normKey, rawTitle, c.index ?? 0);
                    titleDiv.appendChild(btn);
                }

                const pEl = document.createElement('p');
                if (isExcluded) pEl.className = 'sn-clause-excluded';
                pEl.innerHTML = escapeHtml(c.text || '').replace(/\n/g, '<br>');

                frag.appendChild(titleDiv);
                frag.appendChild(pEl);
            });

            bodyContainer.insertBefore(frag, validezEl);
            renderExcludedClausesSummary();
        }

        // SOL-0520: Estado por documento de cláusulas agregadas y omitidas (sin alterar plantilla base)
        let customClausesState = [];
        let excludedClausesState = {}; // { normKey: { index, title } }

        function normalizeClauseKey(title) {
            return String(title || '')
                .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
                .toLowerCase()
                .replace(/^(clausula\s+|declaracion\s+|seccion\s+)?(primera|segunda|tercera|cuarta|quinta|sexta|septima|octava|novena|decima(\s+primera|\s+segunda)?|primero|segundo|tercero|cuarto|quinto|sexto|septimo|octavo|noveno|decimo(\s+primero|\s+segundo)?|\d+\s*[\.\-\)])\s*[:\.\-]?\s*/i, '')
                .replace(/[^a-z0-9\s]/g, ' ')
                .replace(/\s+/g, ' ')
                .trim();
        }

        function addCustomClause(title = '', body = '') {
            customClausesState.push({
                title: title || `CLÁUSULA ADICIONAL ${customClausesState.length + 1}: ESTIPULACIÓN ESPECIAL`,
                body: body || ''
            });
            renderCustomClausesEditor();
            updateUniversalPreview();
        }

        function removeCustomClause(idx) {
            customClausesState.splice(idx, 1);
            renderCustomClausesEditor();
            updateUniversalPreview();
        }

        function updateCustomClauseField(idx, field, val) {
            if (!customClausesState[idx]) return;
            customClausesState[idx][field] = val;
            updateUniversalPreview();
        }

        async function suggestCustomClauseWithAi(idx, btnEl) {
            const c = customClausesState[idx];
            if (!c) return;
            const idea = (c.body || '').trim() || (c.title || '').trim();
            if (idea.length < 5) {
                alert('Escribe primero una idea breve en el texto de la cláusula (ej: "Incluye estacionamiento N° 12 y bodega N° 4 sin costo extra") y luego presiona Redactar con IA.');
                return;
            }
            const origHtml = btnEl.innerHTML;
            btnEl.disabled = true;
            btnEl.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Redactando...';
            try {
                const res = await fetch('api/index.php?action=ai_suggest_clause', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        idea: idea,
                        template_title: (typeof CURRENT_TEMPLATE !== 'undefined' && CURRENT_TEMPLATE?.nombre) ? CURRENT_TEMPLATE.nombre : 'Contrato'
                    })
                });
                const json = await res.json();
                if (json.success && json.data) {
                    customClausesState[idx].title = json.data.title || customClausesState[idx].title;
                    customClausesState[idx].body = json.data.body || customClausesState[idx].body;
                    renderCustomClausesEditor();
                    updateUniversalPreview();
                } else {
                    alert(json.error || 'No se pudo generar la redacción asistida.');
                }
            } catch (e) {
                alert('Error de conexión al consultar al asistente jurídico.');
            } finally {
                btnEl.disabled = false;
                btnEl.innerHTML = origHtml;
            }
        }

        function renderCustomClausesEditor() {
            const container = document.getElementById('customClausesListContainer');
            if (!container) return;
            if (!customClausesState.length) {
                container.innerHTML = '';
                return;
            }
            container.innerHTML = customClausesState.map((c, idx) => `
                <div class="sn-custom-clause-card">
                    <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:0.55rem;">
                        <span style="font-size:0.78rem; font-weight:800; color:#7DD3FC;">Cláusula Adicional #${idx + 1}</span>
                        <div style="display:flex; gap:6px;">
                            <button type="button" onclick="suggestCustomClauseWithAi(${idx}, this)" style="background:rgba(56,189,248,0.16); color:#7DD3FC; border:1px solid rgba(56,189,248,0.4); border-radius:8px; padding:3px 9px; font-size:0.74rem; font-weight:700; cursor:pointer;">
                                <i class="fas fa-magic"></i> Mejorar redacción con IA
                            </button>
                            <button type="button" onclick="removeCustomClause(${idx})" style="background:rgba(239,68,68,0.16); color:#FCA5A5; border:1px solid rgba(239,68,68,0.4); border-radius:8px; padding:3px 9px; font-size:0.74rem; font-weight:700; cursor:pointer;">
                                <i class="fas fa-trash-alt"></i> Quitar
                            </button>
                        </div>
                    </div>
                    <input type="text" class="form-control" style="margin-bottom:0.5rem; font-weight:700;" placeholder="Título de la cláusula (ej: CLÁUSULA ADICIONAL: ESTACIONAMIENTO)" value="${escapeHtml(c.title)}" oninput="updateCustomClauseField(${idx}, 'title', this.value)">
                    <textarea class="form-control" rows="3" placeholder="Redacta aquí la condición o escribe una idea breve y presiona 'Mejorar redacción con IA'..." oninput="updateCustomClauseField(${idx}, 'body', this.value)">${escapeHtml(c.body)}</textarea>
                </div>
            `).join('');
        }

        function toggleExcludePreviewClause(normKey, rawTitle, idx) {
            if (!normKey) return;
            if (excludedClausesState[normKey]) {
                delete excludedClausesState[normKey];
            } else {
                excludedClausesState[normKey] = { index: idx, title: rawTitle };
            }
            updateUniversalPreview();
        }

        function restoreAllExcludedClauses() {
            excludedClausesState = {};
            updateUniversalPreview();
        }

        function renderExcludedClausesSummary() {
            const box = document.getElementById('excludedClausesSummary');
            if (!box) return;
            const entries = Object.entries(excludedClausesState);
            if (!entries.length) {
                box.style.display = 'none';
                box.innerHTML = '';
                return;
            }
            box.style.display = 'block';
            box.innerHTML = `
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                    <span><i class="fas fa-eye-slash"></i> <strong>${entries.length}</strong> cláusula(s) omitida(s) de la plantilla base en este documento.</span>
                    <button type="button" onclick="restoreAllExcludedClauses()" style="background:rgba(255,255,255,0.12); color:#FDE68A; border:1px solid rgba(251,191,36,0.45); border-radius:8px; padding:2px 9px; font-size:0.74rem; font-weight:700; cursor:pointer;">
                        Restaurar todas
                    </button>
                </div>
            `;
        }

        function decoratePreviewWithDynamicClauses(bodyContainer) {
            if (!bodyContainer) return;
            const titles = Array.from(bodyContainer.querySelectorAll('.preview-clause-title'));
            let bodyClauseIdx = 0;

            titles.forEach((titleEl) => {
                const rawTitle = (titleEl.textContent || '').trim();
                const normKey = normalizeClauseKey(rawTitle);
                // Proteger comparecencia inicial y validez/firmas finales
                if (!normKey || normKey === 'validez legal y jurisdiccion' || normKey.startsWith('comparecencia')) {
                    return;
                }
                const currentIdx = bodyClauseIdx++;
                const isExcluded = Boolean(excludedClausesState[normKey]);

                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'sn-clause-toggle-btn' + (isExcluded ? ' is-excluded' : '');
                btn.textContent = isExcluded ? 'Restaurar' : 'Omitir';
                btn.title = isExcluded ? 'Volver a incluir esta cláusula en el PDF' : 'Quitar esta cláusula solo de este documento';
                btn.onclick = () => toggleExcludePreviewClause(normKey, rawTitle, currentIdx);
                titleEl.appendChild(btn);

                if (isExcluded) {
                    titleEl.classList.add('sn-clause-excluded');
                    let sib = titleEl.nextElementSibling;
                    while (sib && !sib.classList.contains('preview-clause-title') && !sib.querySelector?.('.preview-clause-title')) {
                        if (sib.tagName === 'DIV' && sib.innerText?.includes('Firmas de las Partes')) break;
                        sib.classList.add('sn-clause-excluded');
                        sib = sib.nextElementSibling;
                    }
                }
            });

            // Insertar cláusulas personalizadas justo antes de "VALIDEZ LEGAL Y JURISDICCIÓN"
            const validCustom = customClausesState.filter(c => (c.body || '').trim() !== '');
            if (validCustom.length) {
                const validezEl = titles.find(el => normalizeClauseKey(el.textContent) === 'validez legal y jurisdiccion');
                const wrapper = document.createElement('div');
                wrapper.innerHTML = validCustom.map((c, idx) => `
                    <div class="preview-clause-title" style="color:#0369A1 !important;">
                        <span>${escapeHtml((c.title || ('CLÁUSULA ADICIONAL ' + (idx + 1))).trim())}</span>
                        <span style="font-size:0.65rem; background:#E0F2FE; color:#0369A1; padding:2px 7px; border-radius:999px;">AGREGADA</span>
                    </div>
                    <p>${escapeHtml(c.body).replace(/\n/g, '<br>')}</p>
                `).join('');
                if (validezEl && validezEl.parentNode === bodyContainer) {
                    bodyContainer.insertBefore(wrapper, validezEl);
                } else {
                    bodyContainer.appendChild(wrapper);
                }
            }

            renderExcludedClausesSummary();
        }

        const IS_WIZARD_SANDBOX = <?= $isWizardSandbox ? 'true' : 'false' ?>;

        function fillDemoData() {
            // Relleno rápido seguro para pruebas (SOL-0106)
            const safePhone = '<?= addslashes($supportWaRaw) ?>';
            if (document.getElementById('f_parte_a_nombre')) document.getElementById('f_parte_a_nombre').value = 'Juan Andrés Pérez González';
            if (document.getElementById('f_parte_a_rut')) document.getElementById('f_parte_a_rut').value = '10.993.031-8';
            if (document.getElementById('f_parte_a_civil')) document.getElementById('f_parte_a_civil').value = 'chileno, soltero';
            if (document.getElementById('f_parte_a_profesion')) document.getElementById('f_parte_a_profesion').value = 'Ingeniero Comercial';
            if (document.getElementById('f_parte_a_email')) document.getElementById('f_parte_a_email').value = 'contacto@sinnotario.cl';
            if (document.getElementById('f_parte_a_tel')) document.getElementById('f_parte_a_tel').value = safePhone;
            if (document.getElementById('f_parte_a_domicilio')) document.getElementById('f_parte_a_domicilio').value = 'Av. Providencia 1234, Depto 402';
            if (document.getElementById('f_parte_a_comuna')) document.getElementById('f_parte_a_comuna').value = 'Providencia, Santiago';

            if (document.getElementById('f_parte_b_nombre')) document.getElementById('f_parte_b_nombre').value = 'María José Valenzuela';
            if (document.getElementById('f_parte_b_rut')) document.getElementById('f_parte_b_rut').value = '15.444.555-6';
            if (document.getElementById('f_parte_b_civil')) document.getElementById('f_parte_b_civil').value = 'chilena, soltera';
            if (document.getElementById('f_parte_b_profesion')) document.getElementById('f_parte_b_profesion').value = 'Abogada';
            if (document.getElementById('f_parte_b_email')) document.getElementById('f_parte_b_email').value = 'contacto@sinnotario.cl';
            if (document.getElementById('f_parte_b_tel')) document.getElementById('f_parte_b_tel').value = safePhone;
            if (document.getElementById('f_parte_b_domicilio')) document.getElementById('f_parte_b_domicilio').value = 'Av. Apoquindo 4500, Depto 801';
            if (document.getElementById('f_parte_b_comuna')) document.getElementById('f_parte_b_comuna').value = 'Las Condes, Santiago';

            // Actualizar vista previa
            updatePreview();
        }

        function nextUniversalStep(step) {
            // Si está activo el Modo Pruebas / Sandbox, permitir bypass rápido si el usuario lo desea
            if (IS_WIZARD_SANDBOX) {
                // Auto-completar si los campos están vacíos para agilizar la prueba sin bloquear
                const inputNombreA = document.getElementById('f_parte_a_nombre');
                if (inputNombreA && !inputNombreA.value.trim()) {
                    fillDemoData();
                }
            }

            // Validación dinámica y destacada al avanzar de pasos
            if (currentStep === 1) {
                const tipoDocA = document.getElementById('f_parte_a_tipo_doc')?.value || 'RUT';
                const inputNombreA = document.getElementById('f_parte_a_nombre');
                const inputRutA = document.getElementById('f_parte_a_rut');
                const inputEmailA = document.getElementById('f_parte_a_email');
                const inputTelA = document.getElementById('f_parte_a_tel');
                const errA = document.getElementById('err_parte_a_rut');
                let hasErr = false;
                let firstErr = null;

                // Validar nombre
                if (!inputNombreA || !inputNombreA.value.trim()) {
                    if (inputNombreA) inputNombreA.classList.add('rut-invalid');
                    hasErr = true;
                    if (!firstErr) firstErr = inputNombreA;
                } else if (inputNombreA) {
                    inputNombreA.classList.remove('rut-invalid');
                }

                // Validar RUT titular
                if (tipoDocA === 'RUT' && inputRutA) {
                    if (typeof RutHelper !== 'undefined') {
                        inputRutA.value = RutHelper.format(inputRutA.value);
                    }
                    const rut = inputRutA.value.trim();
                    const isValid = (typeof RutHelper !== 'undefined' && rut.length >= 8) ? RutHelper.validate(rut) : false;
                    if (!isValid) {
                        inputRutA.classList.remove('rut-valid');
                        inputRutA.classList.add('rut-invalid');
                        if (errA) {
                            errA.innerHTML = '<i class="fas fa-exclamation-triangle"></i> RUT inválido: el dígito verificador no coincide con la numeración.';
                            errA.style.display = 'block';
                        }
                        hasErr = true;
                        if (!firstErr) firstErr = inputRutA;
                    } else {
                        inputRutA.classList.remove('rut-invalid');
                        inputRutA.classList.add('rut-valid');
                        if (errA) {
                            errA.innerHTML = '';
                            errA.style.display = 'none';
                        }
                    }
                } else if (tipoDocA === 'PASAPORTE' && inputRutA) {
                    if (!inputRutA.value.trim()) {
                        inputRutA.classList.add('rut-invalid');
                        hasErr = true;
                        if (!firstErr) firstErr = inputRutA;
                    } else {
                        inputRutA.classList.remove('rut-invalid');
                    }
                }

                // Validar Correo Titular (Obligatorio en producción)
                if (inputEmailA) {
                    const emailVal = inputEmailA.value.trim();
                    const isEmailValid = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(emailVal);
                    if (!isEmailValid) {
                        inputEmailA.classList.add('rut-invalid');
                        hasErr = true;
                        if (!firstErr) firstErr = inputEmailA;
                    } else {
                        inputEmailA.classList.remove('rut-invalid');
                    }
                }

                // Validar Teléfono Titular (Obligatorio en producción)
                if (inputTelA) {
                    const telVal = inputTelA.value.replace(/[^0-9]/g, '');
                    if (telVal.length < 8) {
                        inputTelA.classList.add('rut-invalid');
                        hasErr = true;
                        if (!firstErr) firstErr = inputTelA;
                    } else {
                        inputTelA.classList.remove('rut-invalid');
                    }
                }

                // Si es representante legal, validar RUT empresa
                const esRepA = document.getElementById('f_parte_a_es_rep')?.checked;
                if (esRepA) {
                    const inputEmpRutA = document.getElementById('f_parte_a_empresa_rut');
                    const errEmpA = document.getElementById('err_parte_a_empresa_rut');
                    if (inputEmpRutA) {
                        if (typeof RutHelper !== 'undefined') {
                            inputEmpRutA.value = RutHelper.format(inputEmpRutA.value);
                        }
                        const rEmp = inputEmpRutA.value.trim();
                        const isEmpValid = (typeof RutHelper !== 'undefined' && rEmp.length >= 8) ? RutHelper.validate(rEmp) : false;
                        if (!isEmpValid) {
                            inputEmpRutA.classList.remove('rut-valid');
                            inputEmpRutA.classList.add('rut-invalid');
                            if (errEmpA) {
                                errEmpA.innerHTML = '<i class="fas fa-exclamation-triangle"></i> RUT de Empresa inválido: dígito verificador incorrecto.';
                                errEmpA.style.display = 'block';
                            }
                            hasErr = true;
                            if (!firstErr) firstErr = inputEmpRutA;
                        } else {
                            inputEmpRutA.classList.remove('rut-invalid');
                            inputEmpRutA.classList.add('rut-valid');
                            if (errEmpA) {
                                errEmpA.innerHTML = '';
                                errEmpA.style.display = 'none';
                            }
                        }
                    }
                }

                if (hasErr) {
                    if (firstErr) {
                        firstErr.focus();
                        firstErr.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    }
                    return;
                }
            } else if (currentStep === 2 && !isUnipersonal) {
                const tipoDocB = document.getElementById('f_parte_b_tipo_doc')?.value || 'RUT';
                const inputNombreB = document.getElementById('f_parte_b_nombre');
                const inputRutB = document.getElementById('f_parte_b_rut');
                const errB = document.getElementById('err_parte_b_rut');
                let hasErr = false;
                let firstErr = null;

                // Validar nombre
                if (!inputNombreB || !inputNombreB.value.trim()) {
                    if (inputNombreB) inputNombreB.classList.add('rut-invalid');
                    hasErr = true;
                    if (!firstErr) firstErr = inputNombreB;
                } else if (inputNombreB) {
                    inputNombreB.classList.remove('rut-invalid');
                }

                // Validar RUT
                if (tipoDocB === 'RUT' && inputRutB) {
                    if (typeof RutHelper !== 'undefined') {
                        inputRutB.value = RutHelper.format(inputRutB.value);
                    }
                    const rut = inputRutB.value.trim();
                    const isValid = (typeof RutHelper !== 'undefined' && rut.length >= 8) ? RutHelper.validate(rut) : false;
                    if (!isValid) {
                        inputRutB.classList.remove('rut-valid');
                        inputRutB.classList.add('rut-invalid');
                        if (errB) {
                            errB.innerHTML = '<i class="fas fa-exclamation-triangle"></i> RUT de Contraparte inválido: el dígito verificador no coincide.';
                            errB.style.display = 'block';
                        }
                        hasErr = true;
                        if (!firstErr) firstErr = inputRutB;
                    } else {
                        inputRutB.classList.remove('rut-invalid');
                        inputRutB.classList.add('rut-valid');
                        if (errB) {
                            errB.innerHTML = '';
                            errB.style.display = 'none';
                        }
                    }
                } else if (tipoDocB === 'PASAPORTE' && inputRutB) {
                    if (!inputRutB.value.trim()) {
                        inputRutB.classList.add('rut-invalid');
                        hasErr = true;
                        if (!firstErr) firstErr = inputRutB;
                    } else {
                        inputRutB.classList.remove('rut-invalid');
                    }
                }

                // Validar Correo Contraparte (Obligatorio en producción)
                const inputEmailB = document.getElementById('f_parte_b_email');
                if (inputEmailB) {
                    const emailValB = inputEmailB.value.trim();
                    const isEmailValidB = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(emailValB);
                    if (!isEmailValidB) {
                        inputEmailB.classList.add('rut-invalid');
                        hasErr = true;
                        if (!firstErr) firstErr = inputEmailB;
                    } else {
                        inputEmailB.classList.remove('rut-invalid');
                    }
                }

                // Validar Teléfono Contraparte (Obligatorio en producción)
                const inputTelB = document.getElementById('f_parte_b_tel');
                if (inputTelB) {
                    const telValB = inputTelB.value.replace(/[^0-9]/g, '');
                    if (telValB.length < 8) {
                        inputTelB.classList.add('rut-invalid');
                        hasErr = true;
                        if (!firstErr) firstErr = inputTelB;
                    } else {
                        inputTelB.classList.remove('rut-invalid');
                    }
                }

                // Si es representante legal, validar RUT empresa contraparte
                const esRepB = document.getElementById('f_parte_b_es_rep')?.checked;
                if (esRepB) {
                    const inputEmpRutB = document.getElementById('f_parte_b_empresa_rut');
                    const errEmpB = document.getElementById('err_parte_b_empresa_rut');
                    if (inputEmpRutB) {
                        if (typeof RutHelper !== 'undefined') {
                            inputEmpRutB.value = RutHelper.format(inputEmpRutB.value);
                        }
                        const rEmp = inputEmpRutB.value.trim();
                        const isEmpValid = (typeof RutHelper !== 'undefined' && rEmp.length >= 8) ? RutHelper.validate(rEmp) : false;
                        if (!isEmpValid) {
                            inputEmpRutB.classList.remove('rut-valid');
                            inputEmpRutB.classList.add('rut-invalid');
                            if (errEmpB) {
                                errEmpB.innerHTML = '<i class="fas fa-exclamation-triangle"></i> RUT de Empresa inválido: dígito verificador incorrecto.';
                                errEmpB.style.display = 'block';
                            }
                            hasErr = true;
                            if (!firstErr) firstErr = inputEmpRutB;
                        } else {
                            inputEmpRutB.classList.remove('rut-invalid');
                            inputEmpRutB.classList.add('rut-valid');
                            if (errEmpB) {
                                errEmpB.innerHTML = '';
                                errEmpB.style.display = 'none';
                            }
                        }
                    }
                }

                if (hasErr) {
                    if (firstErr) {
                        firstErr.focus();
                        firstErr.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    }
                    return;
                }
            }

            // Quick Win SOL-0340: En trámites unipersonales, omitir automáticamente el paso 2 de contraparte
            let nextStep = step;
            if (isUnipersonal) {
                if (currentStep === 1 && step === 2) {
                    nextStep = 3;
                }
            }

            goToUniversalStep(nextStep);
        }

        function prevUniversalStep(step) {
            let prevStep = step;
            if (isUnipersonal && currentStep === 3 && step === 2) {
                prevStep = 1;
            }
            goToUniversalStep(prevStep);
        }

        function goToUniversalStep(step) {
            document.querySelectorAll('.wizard-step').forEach(el => el.classList.remove('active'));
            document.querySelectorAll('.step-item').forEach(el => el.classList.remove('active'));

            const targetStep = document.getElementById('step' + step);
            if (targetStep) targetStep.classList.add('active');

            for (let i = 1; i <= 4; i++) {
                const pItem = document.getElementById('pStep' + i);
                if (!pItem) continue;
                if (i < step) {
                    pItem.classList.add('completed');
                    pItem.classList.remove('active');
                } else if (i === step) {
                    pItem.classList.add('active');
                    pItem.classList.remove('completed');
                } else {
                    pItem.classList.remove('active', 'completed');
                }
            }

            currentStep = step;
            if (step < 4 && typeof invalidateRedactarPendingDraft === 'function') {
                invalidateRedactarPendingDraft();
            }
            window.scrollTo({ top: 80, behavior: 'smooth' });
        }

        function updateBillingDocUI() {
            const isFactura = document.querySelector('input[name="retail_billing_type"]:checked')?.value === 'factura';
            const wrapFactura = document.getElementById('wrapBillingFacturaFields');
            const lBol = document.getElementById('labelDocBoleta');
            const lFac = document.getElementById('labelDocFactura');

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

        function updateRetailGatewayUI() {
            const isMP = document.querySelector('input[name="retail_gateway"]:checked')?.value === 'MERCADO_PAGO';
            const lMP = document.getElementById('labelRetailMP');
            const lKh = document.getElementById('labelRetailKhipu');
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
        let pendingRedactarDraft = null; // { docId, vCode, tipoFirma }
        let isRedactarRedirectingToGateway = false;

        function invalidateRedactarPendingDraft() {
            pendingRedactarDraft = null;
            isRedactarRedirectingToGateway = false;
            const banner = document.getElementById('redactarCheckoutRecoveryBanner');
            if (banner) banner.style.display = 'none';
            const btn = document.getElementById('btnEmitirUniversal');
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-shield-alt"></i> Emitir Documento y Firmar <i class="fas fa-arrow-right"></i>';
            }
        }

        function showRedactarCheckoutRecoveryBanner(vCode) {
            const banner = document.getElementById('redactarCheckoutRecoveryBanner');
            const folioEl = document.getElementById('redactarRecoveryFolio');
            if (folioEl && vCode) {
                folioEl.textContent = 'Folio ' + vCode;
            }
            if (banner) {
                banner.style.display = 'block';
            }
            const btn = document.getElementById('btnEmitirUniversal');
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-redo-alt"></i> Reintentar Pago Seguro <i class="fas fa-arrow-right"></i>';
            }
        }

        function recoverRedactarCheckoutFromBfcache(ev) {
            const btn = document.getElementById('btnEmitirUniversal');
            const isFromBfcache = Boolean(ev && ev.persisted);
            if (!isFromBfcache && !isRedactarRedirectingToGateway) {
                return;
            }
            if (pendingRedactarDraft && pendingRedactarDraft.docId) {
                isRedactarRedirectingToGateway = false;
                showRedactarCheckoutRecoveryBanner(pendingRedactarDraft.vCode);
            } else if (btn && btn.disabled) {
                isRedactarRedirectingToGateway = false;
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-shield-alt"></i> Emitir Documento y Firmar <i class="fas fa-arrow-right"></i>';
            }
        }

        window.addEventListener('pageshow', recoverRedactarCheckoutFromBfcache);
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible' && isRedactarRedirectingToGateway) {
                setTimeout(() => {
                    if (document.visibilityState === 'visible' && isRedactarRedirectingToGateway) {
                        recoverRedactarCheckoutFromBfcache({ persisted: true });
                    }
                }, 450);
            }
        });

        async function dispatchRedactarGatewayPayment(docId, vCode, btn) {
            const chosenGw = document.querySelector('input[name="retail_gateway"]:checked')?.value || 'MERCADO_PAGO';
            const billingType = document.querySelector('input[name="retail_billing_type"]:checked')?.value || 'boleta';

            const payPayload = {
                document_id: docId,
                gateway: chosenGw,
                billing_doc_type: billingType,
                billing_rut: document.getElementById('billing_rut')?.value || '',
                billing_razon_social: document.getElementById('billing_razon_social')?.value || '',
                billing_giro: document.getElementById('billing_giro')?.value || '',
                billing_direccion: document.getElementById('billing_direccion')?.value || '',
                billing_comuna: document.getElementById('billing_comuna')?.value || '',
                billing_ciudad: document.getElementById('billing_ciudad')?.value || '',
                billing_email: document.getElementById('billing_email')?.value || ''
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
                        isRedactarRedirectingToGateway = true;
                        window.location.href = payJson.data.init_point;
                        return;
                    } else if (payJson.data.payment_url) {
                        isRedactarRedirectingToGateway = true;
                        window.location.href = payJson.data.payment_url;
                        return;
                    }
                } else if (payJson && payJson.success === false && payJson.error) {
                    alert('No se pudo iniciar la pasarela de pago: ' + payJson.error);
                    showRedactarCheckoutRecoveryBanner(vCode);
                    return;
                }
            } catch (ePay) {
                console.warn("Pasarela no configurada aún o error de red en pay_document:", ePay);
                alert('Error de conexión con la pasarela de pago. Tu documento (' + vCode + ') sigue guardado; puedes reintentar.');
                showRedactarCheckoutRecoveryBanner(vCode);
                return;
            }

            alert(`¡Borrador Creado con Éxito!\n\nDocumento: ${CURRENT_TEMPLATE.nombre}\nCódigo Único: ${vCode}\n\nLos enlaces de firma han sido preparados.`);
            window.location.href = `verificar.php?code=${encodeURIComponent(vCode)}`;
        }

        async function emitirUniversalFinal() {
            const chkTerminos = document.getElementById('chk_terminos');
            if (!chkTerminos || !chkTerminos.checked) {
                alert('Debes aceptar los Términos y Condiciones para emitir el trámite.');
                return;
            }

            const btn = document.getElementById('btnEmitirUniversal');
            const chosenTipoFirma = document.querySelector('input[name="tipo_firma_choice"]:checked')?.value || 'FES';

            // SOL-0499: Si el borrador ya fue emitido en este paso y no cambiaron datos ni tipo de firma, reintentar pago idempotentemente
            if (pendingRedactarDraft && pendingRedactarDraft.docId && pendingRedactarDraft.tipoFirma === chosenTipoFirma) {
                await dispatchRedactarGatewayPayment(pendingRedactarDraft.docId, pendingRedactarDraft.vCode, btn);
                return;
            }

            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Generando borrador criptográfico...';

            const isActuallyUnipersonal = isUnipersonal || (CURRENT_TEMPLATE.slug === 'autorizacion-domicilio-tributario-sii' && document.getElementById('f_sii_modalidad')?.value === 'opcion_c');

            const esRepA = document.getElementById('f_parte_a_es_rep')?.checked ? true : false;
            const signers = [
                {
                    rol: isActuallyUnipersonal ? 'DECLARANTE' : 'PARTE_A',
                    nombre: document.getElementById('f_parte_a_nombre').value,
                    tipo_documento: document.getElementById('f_parte_a_tipo_doc')?.value || 'RUT',
                    numero_identificacion: document.getElementById('f_parte_a_rut').value,
                    rut: document.getElementById('f_parte_a_rut').value,
                    pais_emisor: document.getElementById('f_parte_a_pais')?.value || 'Chile',
                    es_representante: esRepA,
                    empresa_razon_social: esRepA ? (document.getElementById('f_parte_a_empresa_nombre')?.value || '') : '',
                    empresa_rut: esRepA ? (document.getElementById('f_parte_a_empresa_rut')?.value || '') : '',
                    email: document.getElementById('f_parte_a_email').value,
                    telefono: document.getElementById('f_parte_a_tel').value
                }
            ];

            if (!isActuallyUnipersonal) {
                const esRepB = document.getElementById('f_parte_b_es_rep')?.checked ? true : false;
                signers.push({
                    rol: 'PARTE_B',
                    nombre: document.getElementById('f_parte_b_nombre').value,
                    tipo_documento: document.getElementById('f_parte_b_tipo_doc')?.value || 'RUT',
                    numero_identificacion: document.getElementById('f_parte_b_rut').value,
                    rut: document.getElementById('f_parte_b_rut').value,
                    pais_emisor: document.getElementById('f_parte_b_pais')?.value || 'Chile',
                    es_representante: esRepB,
                    empresa_razon_social: esRepB ? (document.getElementById('f_parte_b_empresa_nombre')?.value || '') : '',
                    empresa_rut: esRepB ? (document.getElementById('f_parte_b_empresa_rut')?.value || '') : '',
                    email: document.getElementById('f_parte_b_email').value,
                    telefono: document.getElementById('f_parte_b_tel').value
                });
            }

            // Agregar firmantes extras si existen
            const extraBoxes = document.querySelectorAll('#redactarExtraSignersList .signer-box');
            extraBoxes.forEach(box => {
                const n = box.querySelector('.extra-sig-nombre')?.value.trim();
                const r = box.querySelector('.extra-sig-rut')?.value.trim();
                const t = box.querySelector('.extra-sig-tipo')?.value || 'RUT';
                const p = box.querySelector('.extra-sig-pais')?.value.trim() || 'Chile';
                const em = box.querySelector('.extra-sig-email')?.value.trim();
                const tel = box.querySelector('.extra-sig-tel')?.value.trim();
                const rol = box.querySelector('.extra-sig-rol')?.value.trim() || 'FIRMANTE_EXTRA';

                if (n && r) {
                    signers.push({
                        rol: rol,
                        nombre: n,
                        tipo_documento: t,
                        numero_identificacion: r,
                        rut: r,
                        pais_emisor: p,
                        es_representante: false,
                        email: em,
                        telefono: tel
                    });
                }
            });

            const payload = {
                template_slug: CURRENT_TEMPLATE.slug,
                tipo_firma: chosenTipoFirma,
                signers: signers,
                form_data: {
                    parte_a_nombre: document.getElementById('f_parte_a_nombre').value,
                    parte_a_rut: document.getElementById('f_parte_a_rut').value,
                    parte_a_email: document.getElementById('f_parte_a_email').value,
                    parte_a_tel: document.getElementById('f_parte_a_tel').value,
                    parte_a_domicilio: document.getElementById('f_parte_a_domicilio').value,
                    parte_a_comuna: document.getElementById('f_parte_a_comuna').value,
                    f_arr_direccion: document.getElementById('f_arr_direccion')?.value,
                    f_arr_rol_sii: document.getElementById('f_arr_rol_sii')?.value,
                    f_arr_cbr: document.getElementById('f_arr_cbr')?.value,
                    f_arr_destino: document.getElementById('f_arr_destino')?.value,
                    f_arr_fecha_inicio: document.getElementById('f_arr_fecha_inicio')?.value,
                    f_arr_fecha_entrega: document.getElementById('f_arr_fecha_entrega')?.value,
                    f_arr_duracion: document.getElementById('f_arr_duracion')?.value,
                    f_arr_renta: document.getElementById('f_arr_renta')?.value,
                    f_arr_servicios_fijos: document.getElementById('f_arr_servicios_fijos')?.value,
                    f_arr_garantia: document.getElementById('f_arr_garantia')?.value,
                    f_arr_dia_pago: document.getElementById('f_arr_dia_pago')?.value,
                    f_arr_banco_pago: document.getElementById('f_arr_banco_pago')?.value,
                    f_arr_email_comprobante: document.getElementById('f_arr_email_comprobante')?.value,
                    f_arr_reajuste: document.getElementById('f_arr_reajuste')?.value,
                    f_arr_reajuste_detalle: document.getElementById('f_arr_reajuste_detalle')?.value,
                    f_arr_multa_mora: document.getElementById('f_arr_multa_mora')?.value,
                    f_arr_multa_restitucion: document.getElementById('f_arr_multa_restitucion')?.value,
                    f_arr_mascotas: document.getElementById('f_arr_mascotas')?.value,
                    f_arr_plazo_obs_acta: document.getElementById('f_arr_plazo_obs_acta')?.value,
                    f_arr_corredor: document.getElementById('f_arr_corredor')?.value,
                    f_arr_aval: document.getElementById('f_arr_aval')?.value,
                    f_arr_dicom: document.getElementById('f_arr_dicom')?.checked ? '1' : '0',
                    f_arr_venta_enabled: document.getElementById('f_arr_venta_enabled')?.checked ? '1' : '0',
                    f_sii_modalidad: document.getElementById('f_sii_modalidad')?.value,
                    f_sii_direccion: document.getElementById('f_sii_direccion')?.value,
                    f_sii_rol: document.getElementById('f_sii_rol')?.value,
                    f_sii_destino: document.getElementById('f_sii_destino')?.value,
                    f_sii_vigencia: document.getElementById('f_sii_vigencia')?.value,
                    f_sii_restitucion: document.getElementById('f_sii_restitucion')?.value,
                    f_sii_facultad_cowork: document.getElementById('f_sii_facultad_cowork')?.value,
                    f_sii_servicios_virtual: document.getElementById('f_sii_servicios_virtual')?.value,
                    f_sii_apercibimiento: document.getElementById('f_sii_apercibimiento')?.value,
                    f_mud_modalidad: document.getElementById('f_mud_modalidad')?.value,
                    f_mud_origen: document.getElementById('f_mud_origen')?.value,
                    f_mud_destino: document.getElementById('f_mud_destino')?.value,
                    f_mud_fecha: document.getElementById('f_mud_fecha')?.value,
                    f_mud_calidad_inmueble: document.getElementById('f_mud_calidad_inmueble')?.value,
                    f_mud_vehiculo: document.getElementById('f_mud_vehiculo')?.value,
                    f_mud_conductor: document.getElementById('f_mud_conductor')?.value,
                    f_mud_impedimentos: document.getElementById('f_mud_impedimentos')?.value,
                    f_mud_bultos: document.getElementById('f_mud_bultos')?.value,
                    f_mud_ruta: document.getElementById('f_mud_ruta')?.value,
                    f_mud_sag: document.getElementById('f_mud_sag')?.value,
                    f_mud_empresa_datos: document.getElementById('f_mud_empresa_datos')?.value,
                    f_mud_ti_equipos: document.getElementById('f_mud_ti_equipos')?.value,
                    f_mud_archivos: document.getElementById('f_mud_archivos')?.value,
                    f_poder_modalidad: document.getElementById('f_poder_modalidad')?.value,
                    f_poder_facultades: document.getElementById('f_poder_facultades')?.value,
                    f_poder_vigencia: document.getElementById('f_poder_vigencia')?.value,
                    f_poder_delegar: document.getElementById('f_poder_delegar')?.value,
                    f_poder_cuentas: document.getElementById('f_poder_cuentas')?.value,
                    f_poder_edificio: document.getElementById('f_poder_edificio')?.value,
                    f_poder_unidad: document.getElementById('f_poder_unidad')?.value,
                    f_poder_asamblea_tipo: document.getElementById('f_poder_asamblea_tipo')?.value,
                    f_poder_auto_patente: document.getElementById('f_poder_auto_patente')?.value,
                    f_poder_auto_datos: document.getElementById('f_poder_auto_datos')?.value,
                    f_poder_auto_tramites: document.getElementById('f_poder_auto_tramites')?.value,
                    f_res_modalidad: document.getElementById('f_res_modalidad')?.value,
                    f_decl_domicilio: document.getElementById('f_decl_domicilio')?.value,
                    f_decl_destino: document.getElementById('f_decl_destino')?.value,
                    f_res_antiguedad: document.getElementById('f_res_antiguedad')?.value,
                    f_res_cargas: document.getElementById('f_res_cargas')?.value,
                    f_res_programa: document.getElementById('f_res_programa')?.value,
                    f_res_servicios: document.getElementById('f_res_servicios')?.value,
                    f_res_banco: document.getElementById('f_res_banco')?.value,
                    f_ing_modalidad: document.getElementById('f_ing_modalidad')?.value,
                    f_ingr_actividad: document.getElementById('f_ingr_actividad')?.value,
                    f_ingr_monto: document.getElementById('f_ingr_monto')?.value,
                    f_ingr_destino: document.getElementById('f_ingr_destino')?.value,
                    f_ing_antiguedad: document.getElementById('f_ing_antiguedad')?.value,
                    f_ing_aporte_familiar: document.getElementById('f_ing_aporte_familiar')?.value,
                    f_ing_programa_estatal: document.getElementById('f_ing_programa_estatal')?.value,
                    f_ing_depositos: document.getElementById('f_ing_depositos')?.value,
                    f_ing_costos: document.getElementById('f_ing_costos')?.value,
                    f_trab_nacionalidad: document.getElementById('f_trab_nacionalidad')?.value,
                    f_trab_fecha_nac: document.getElementById('f_trab_fecha_nac')?.value,
                    f_trab_estado_civil: document.getElementById('f_trab_estado_civil')?.value,
                    f_trab_profesion: document.getElementById('f_trab_profesion')?.value,
                    f_trab_procedencia: document.getElementById('f_trab_procedencia')?.value,
                    f_trab_modalidad_jornada: document.getElementById('f_trab_modalidad_jornada')?.value,
                    f_trab_cargo: document.getElementById('f_trab_cargo')?.value,
                    f_trab_lugar: document.getElementById('f_trab_lugar')?.value,
                    f_trab_funciones: document.getElementById('f_trab_funciones')?.value,
                    f_trab_horas_sem: document.getElementById('f_trab_horas_sem')?.value,
                    f_trab_colacion_tiempo: document.getElementById('f_trab_colacion_tiempo')?.value,
                    f_trab_asistencia_sist: document.getElementById('f_trab_asistencia_sist')?.value,
                    f_trab_teletrabajo_dist: document.getElementById('f_trab_teletrabajo_dist')?.value,
                    f_trab_teletrabajo_costo: document.getElementById('f_trab_teletrabajo_costo')?.value,
                    f_trab_teletrabajo_desconexion: document.getElementById('f_trab_teletrabajo_desconexion')?.value,
                    f_trab_trato_piezas: document.getElementById('f_trab_trato_piezas')?.value,
                    f_trab_trato_minimo: document.getElementById('f_trab_trato_minimo')?.value,
                    f_trab_trato_valor: document.getElementById('f_trab_trato_valor')?.value,
                    f_trab_trato_periodo: document.getElementById('f_trab_trato_periodo')?.value,
                    f_trab_trato_reemplazo: document.getElementById('f_trab_trato_reemplazo')?.value,
                    f_trab_trato_prohibicion: document.getElementById('f_trab_trato_prohibicion')?.value,
                    f_trab_sueldo: document.getElementById('f_trab_sueldo')?.value,
                    f_trab_gratificacion: document.getElementById('f_trab_gratificacion')?.value,
                    f_trab_colacion_monto: document.getElementById('f_trab_colacion_monto')?.value,
                    f_trab_movilizacion_monto: document.getElementById('f_trab_movilizacion_monto')?.value,
                    f_trab_otros_beneficios: document.getElementById('f_trab_otros_beneficios')?.value,
                    f_trab_dia_pago: document.getElementById('f_trab_dia_pago')?.value,
                    f_trab_banco_datos: document.getElementById('f_trab_banco_datos')?.value,
                    f_trab_afp: document.getElementById('f_trab_afp')?.value,
                    f_trab_salud: document.getElementById('f_trab_salud')?.value,
                    f_trab_duracion_tipo: document.getElementById('f_trab_duracion_tipo')?.value,
                    f_trab_fecha_inicio: document.getElementById('f_trab_fecha_inicio')?.value,
                    f_trab_fecha_termino: document.getElementById('f_trab_fecha_termino')?.value,
                    f_trab_plazo_causal: document.getElementById('f_trab_plazo_causal')?.value,
                    f_trab_riohs: document.getElementById('f_trab_riohs')?.value,
                    custom_clauses: (customClausesState || []).filter(c => (c.body || '').trim() !== '').map(c => ({ title: (c.title || '').trim(), body: (c.body || '').trim() })),
                    excluded_clauses: Object.values(excludedClausesState || {})
                }
            };

            try {
                const res = await fetch('api/index.php?action=create_draft', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });
                const json = await res.json();

                if (json.success && json.data) {
                    const docId = json.data.document_id;
                    const vCode = json.data.codigo_verificacion;
                    pendingRedactarDraft = { docId: docId, vCode: vCode, tipoFirma: chosenTipoFirma };
                    if (typeof cleanupSavedUserDraftOnEmit === 'function') {
                        cleanupSavedUserDraftOnEmit();
                    }
                    await dispatchRedactarGatewayPayment(docId, vCode, btn);
                } else {
                    alert('Error al generar borrador: ' + (json.error || 'Error en servidor'));
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fas fa-shield-alt"></i> Emitir Documento y Firmar <i class="fas fa-arrow-right"></i>';
                }
            } catch (err) {
                alert('Error de conexión al emitir el documento.');
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-shield-alt"></i> Emitir Documento y Firmar <i class="fas fa-arrow-right"></i>';
            }
        }
    </script>
    <script>
        // SOL-0531: Guardar y Retomar Borradores en Progreso (Bóveda + Respaldo Local)
        const IS_USER_LOGGED_IN = <?= $currentUser ? 'true' : 'false' ?>;
        let activeUserDraftId = parseInt(new URLSearchParams(window.location.search).get('draft_id') || '0', 10) || 0;

        function serializeWizardSnapshot() {
            const fields = {};
            document.querySelectorAll('#universalWizardForm input, #universalWizardForm select, #universalWizardForm textarea').forEach(el => {
                if (!el.id) return;
                if (el.type === 'checkbox') fields[el.id] = el.checked ? '1' : '0';
                else if (el.type === 'radio') { if (el.checked) fields[el.name] = el.value; }
                else fields[el.id] = el.value;
            });
            const extraSigners = [];
            document.querySelectorAll('#redactarExtraSignersList .signer-box').forEach(box => {
                extraSigners.push({
                    nombre: box.querySelector('.extra-sig-nombre')?.value || '',
                    rut: box.querySelector('.extra-sig-rut')?.value || '',
                    tipo: box.querySelector('.extra-sig-tipo')?.value || 'RUT',
                    pais: box.querySelector('.extra-sig-pais')?.value || 'Chile',
                    email: box.querySelector('.extra-sig-email')?.value || '',
                    tel: box.querySelector('.extra-sig-tel')?.value || '',
                    rol: box.querySelector('.extra-sig-rol')?.value || 'FIRMANTE_EXTRA'
                });
            });
            return {
                fields,
                extraSigners,
                custom_clauses: (typeof customClausesState !== 'undefined' && Array.isArray(customClausesState)) ? customClausesState : [],
                excluded_clauses: (typeof excludedClausesState !== 'undefined' && excludedClausesState) ? excludedClausesState : {}
            };
        }

        function applyWizardSnapshot(snap, targetStep = 1) {
            if (!snap || typeof snap !== 'object') return;
            const fields = snap.fields || {};
            Object.entries(fields).forEach(([k, v]) => {
                const el = document.getElementById(k);
                if (!el) return;
                if (el.type === 'checkbox') el.checked = (v === '1' || v === true);
                else el.value = v ?? '';
            });
            if (Array.isArray(snap.custom_clauses) && typeof customClausesState !== 'undefined') {
                customClausesState = snap.custom_clauses;
                if (typeof renderCustomClausesEditor === 'function') renderCustomClausesEditor();
            }
            if (snap.excluded_clauses && typeof snap.excluded_clauses === 'object' && typeof excludedClausesState !== 'undefined') {
                excludedClausesState = snap.excluded_clauses;
            }
            if (Array.isArray(snap.extraSigners) && snap.extraSigners.length && typeof addRedactarExtraSigner === 'function') {
                const listEl = document.getElementById('redactarExtraSignersList');
                if (listEl) listEl.innerHTML = '';
                if (typeof redactarExtraSigners !== 'undefined') redactarExtraSigners.length = 0;
                snap.extraSigners.forEach(s => {
                    addRedactarExtraSigner();
                    const boxes = document.querySelectorAll('#redactarExtraSignersList .signer-box');
                    const box = boxes[boxes.length - 1];
                    if (box) {
                        if (box.querySelector('.extra-sig-nombre')) box.querySelector('.extra-sig-nombre').value = s.nombre || '';
                        if (box.querySelector('.extra-sig-rut')) box.querySelector('.extra-sig-rut').value = s.rut || '';
                        if (box.querySelector('.extra-sig-tipo')) box.querySelector('.extra-sig-tipo').value = s.tipo || 'RUT';
                        if (box.querySelector('.extra-sig-pais')) box.querySelector('.extra-sig-pais').value = s.pais || 'Chile';
                        if (box.querySelector('.extra-sig-email')) box.querySelector('.extra-sig-email').value = s.email || '';
                        if (box.querySelector('.extra-sig-tel')) box.querySelector('.extra-sig-tel').value = s.tel || '';
                        if (box.querySelector('.extra-sig-rol')) box.querySelector('.extra-sig-rol').value = s.rol || 'FIRMANTE_EXTRA';
                    }
                });
            }
            if (typeof syncRedactarPassportFeaConstraint === 'function') syncRedactarPassportFeaConstraint();
            if (typeof updateUniversalPreview === 'function') updateUniversalPreview();
            if (targetStep > 1 && typeof goToUniversalStep === 'function') goToUniversalStep(targetStep);
        }

        async function saveCurrentUserDraft() {
            const btn = document.getElementById('btnSaveUserDraft');
            const stTxt = document.getElementById('userDraftStatusText');
            const snap = serializeWizardSnapshot();
            const nomB = (document.getElementById('f_parte_b_nombre')?.value || '').trim();
            const tituloPers = nomB ? `${CURRENT_TEMPLATE.nombre} — ${nomB}` : CURRENT_TEMPLATE.nombre;

            if (!IS_USER_LOGGED_IN) {
                try {
                    localStorage.setItem('sn_anon_draft_' + CURRENT_TEMPLATE.slug, JSON.stringify({ step: currentStep, snap, ts: Date.now() }));
                    if (stTxt) stTxt.innerHTML = '<i class="fas fa-check-circle" style="color:#34D399;"></i> Guardado en este navegador. <a href="login.php" style="color:#38BDF8; text-decoration:underline;">Inicia sesión</a> para guardarlo en tu Bóveda.';
                } catch (e) {}
                return;
            }

            if (btn) { btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Guardando...'; }
            try {
                const res = await fetch('api/index.php?action=save_user_draft', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        draft_id: activeUserDraftId,
                        template_slug: CURRENT_TEMPLATE.slug,
                        template_nombre: CURRENT_TEMPLATE.nombre,
                        titulo_personalizado: tituloPers,
                        step_actual: currentStep || 1,
                        form_data: snap
                    })
                });
                const json = await res.json();
                if (json.success && json.data?.draft_id) {
                    activeUserDraftId = parseInt(json.data.draft_id, 10);
                    const url = new URL(window.location.href);
                    url.searchParams.set('draft_id', String(activeUserDraftId));
                    window.history.replaceState({}, '', url.toString());
                    const hora = new Date().toLocaleTimeString('es-CL', { hour: '2-digit', minute: '2-digit' });
                    if (stTxt) stTxt.innerHTML = `<i class="fas fa-check-circle" style="color:#34D399;"></i> Guardado en tu Bóveda (${hora}).`;
                } else {
                    alert(json.error || 'No se pudo guardar el borrador.');
                }
            } catch (e) {
                alert('Error de conexión al guardar el borrador.');
            } finally {
                if (btn) { btn.disabled = false; btn.innerHTML = '<i class="fas fa-bookmark"></i> Guardar Borrador'; }
            }
        }

        function cleanupSavedUserDraftOnEmit() {
            try { localStorage.removeItem('sn_anon_draft_' + CURRENT_TEMPLATE.slug); } catch (e) {}
            if (activeUserDraftId > 0 && IS_USER_LOGGED_IN) {
                fetch('api/index.php?action=delete_user_draft', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ draft_id: activeUserDraftId })
                }).catch(() => {});
            }
        }

        document.addEventListener('DOMContentLoaded', async () => {
            if (activeUserDraftId > 0 && IS_USER_LOGGED_IN) {
                try {
                    const res = await fetch(`api/index.php?action=get_user_draft&draft_id=${activeUserDraftId}`);
                    const json = await res.json();
                    if (json.success && json.data?.draft) {
                        const d = json.data.draft;
                        setTimeout(() => {
                            applyWizardSnapshot(d.form_data, parseInt(d.step_actual || '1', 10));
                            const stTxt = document.getElementById('userDraftStatusText');
                            if (stTxt) stTxt.innerHTML = '<i class="fas fa-history" style="color:#38BDF8;"></i> Borrador recuperado desde tu Bóveda.';
                        }, 180);
                    }
                } catch (e) {}
            } else if (!IS_USER_LOGGED_IN) {
                try {
                    const raw = localStorage.getItem('sn_anon_draft_' + CURRENT_TEMPLATE.slug);
                    if (raw) {
                        const parsed = JSON.parse(raw);
                        if (parsed?.snap) {
                            setTimeout(() => {
                                applyWizardSnapshot(parsed.snap, parseInt(parsed.step || '1', 10));
                                const stTxt = document.getElementById('userDraftStatusText');
                                if (stTxt) stTxt.innerHTML = '<i class="fas fa-history" style="color:#38BDF8;"></i> Avance recuperado de este navegador.';
                            }, 180);
                        }
                    }
                } catch (e) {}
            }
        });
    </script>
    <script src="assets/js/mobile-nav.js?v=20270101_5" defer></script>
</body>
</html>
