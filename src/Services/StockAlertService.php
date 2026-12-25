<?php
/**
 * Servicio de Control de Stock y Alerta de Abastecimiento de Firmas Electrónicas (FirmaYa / Idok)
 * SinNotario.cl - Keystone Advisors
 */
require_once __DIR__ . '/../../config/settings.php';
require_once __DIR__ . '/WhatsAppService.php';
require_once __DIR__ . '/MailService.php';

class StockAlertService {

    /**
     * Obtiene el estado actual de las bolsas de firmas FES y FEA
     */
    public static function getStockStatus(): array {
        $fesTotal = (int)AppSettings::get('firmaya_stock_fes_total', 100);
        $fesConsumed = (int)AppSettings::get('firmaya_stock_fes_consumed', 0);
        $fesRemaining = max(0, $fesTotal - $fesConsumed);
        $fesPct = $fesTotal > 0 ? round(($fesRemaining / $fesTotal) * 100, 1) : 0;

        $feaTotal = (int)AppSettings::get('firmaya_stock_fea_total', 100);
        $feaConsumed = (int)AppSettings::get('firmaya_stock_fea_consumed', 0);
        $feaRemaining = max(0, $feaTotal - $feaConsumed);
        $feaPct = $feaTotal > 0 ? round(($feaRemaining / $feaTotal) * 100, 1) : 0;

        $threshold = (int)AppSettings::get('firmaya_alert_threshold', 30);

        return [
            'threshold' => $threshold,
            'fes' => [
                'name' => 'Firma Electrónica Simple (FES)',
                'total' => $fesTotal,
                'consumed' => $fesConsumed,
                'remaining' => $fesRemaining,
                'percent' => $fesPct,
                'is_alert' => ($fesPct <= $threshold) && ($fesTotal > 0)
            ],
            'fea' => [
                'name' => 'Firma Electrónica Avanzada Spot (FEA)',
                'total' => $feaTotal,
                'consumed' => $feaConsumed,
                'remaining' => $feaRemaining,
                'percent' => $feaPct,
                'is_alert' => ($feaPct <= $threshold) && ($feaTotal > 0)
            ]
        ];
    }

    /**
     * Consume 1 o más firmas del inventario y dispara alertas si llega al umbral
     */
    public static function consumeSignature(string $tipoFirma, int $quantity = 1, ?int $documentId = null): array {
        $tipo = strtoupper(trim($tipoFirma)) === 'FEA' ? 'fea' : 'fes';
        $keyConsumed = "firmaya_stock_{$tipo}_consumed";

        $currentConsumed = (int)AppSettings::get($keyConsumed, 0);
        $newConsumed = $currentConsumed + $quantity;
        AppSettings::set($keyConsumed, (string)$newConsumed);

        // Comprobar estado tras el consumo
        $status = self::getStockStatus();
        $stockItem = $status[$tipo];

        // Verificar si cruzó el umbral y disparar notificación si corresponde
        if ($stockItem['is_alert']) {
            self::triggerStockAlert($tipo, $stockItem, $status['threshold'], $documentId);
        }

        return [
            'success' => true,
            'tipo' => $tipo,
            'consumed' => $newConsumed,
            'remaining' => $stockItem['remaining'],
            'percent' => $stockItem['percent'],
            'alert_triggered' => $stockItem['is_alert']
        ];
    }

    /**
     * Dispara la alerta por WhatsApp y Correo al teléfono/contacto administrativo
     */
    public static function triggerStockAlert(string $tipo, array $stockItem, int $threshold, ?int $documentId = null): void {
        $lastAlertKey = "firmaya_last_alert_{$tipo}_at";
        $lastAlert = AppSettings::get($lastAlertKey, '');

        // Evitar inundar: notificar máximo una vez cada 6 horas para el mismo tipo salvo que queden 0
        if (!empty($lastAlert) && $stockItem['remaining'] > 0) {
            $lastTime = strtotime($lastAlert);
            if ($lastTime && (time() - $lastTime) < (6 * 3600)) {
                return;
            }
        }

        AppSettings::set($lastAlertKey, date('Y-m-d H:i:s'));

        $destPhone = AppSettings::getWhatsAppPhone(true);
        $destEmail = AppSettings::get('admin_alert_email', 'contacto@keystoneadvisors.cl');
        $nombreFirma = $stockItem['name'];
        $rem = $stockItem['remaining'];
        $pct = $stockItem['percent'];
        $tot = $stockItem['total'];

        $mensajeWa = "🚨 *ALERTA DE STOCK DE FIRMAS - SINNOTARIO.CL*\n\n"
                   . "Se ha alcanzado el umbral crítico de abastecimiento:\n\n"
                   . "• *Tipo de Firma:* {$nombreFirma}\n"
                   . "• *Firmas Restantes:* {$rem} de {$tot}\n"
                   . "• *Stock Remanente:* {$pct}% (Umbral: {$threshold}%)\n\n"
                   . "⚠️ *Recomendación:* Se sugiere gestionar la recarga del siguiente paquete con el ejecutivo de FirmaYa / Idok para asegurar continuidad operativa.\n\n"
                   . "Panel Administrativo: https://sinnotario.cl/admin.php#integraciones";

        // Despacho por WhatsApp Gateway
        try {
            $waService = new WhatsAppService();
            $waService->sendTextMessage(
                $destPhone,
                $mensajeWa,
                'keystone-general',
                $documentId,
                'Administrador SinNotario',
                'ALERTA_STOCK_FIRMAS'
            );
        } catch (\Throwable $eWa) {
            error_log("Error enviando alerta stock WhatsApp: " . $eWa->getMessage());
        }

        // Despacho por Correo Electrónico (Spatial Vault V2)
        try {
            $subject = "Alerta Crítica: Stock de {$nombreFirma} al {$pct}% en SinNotario.cl";
            $siteUrl = class_exists('MailService') ? MailService::resolveSiteUrl() : 'https://sinnotario.cl';
            $htmlBody = "
                <div style='margin-bottom:16px;'>
                    <span style='display:inline-block; background-color:#FFE4E6; border:1px solid #FECDD3; color:#BE123C; font-size:11px; font-weight:700; padding:4px 12px; border-radius:999px; text-transform:uppercase; letter-spacing:0.8px;'>
                        Alerta de Abastecimiento &bull; Telemetría de Firmas
                    </span>
                </div>
                <p style='font-size:15px; color:#BE123C; font-weight:700; margin:0 0 16px;'>
                    El stock disponible de firmas ha descendido por debajo del {$threshold}% del paquete activo.
                </p>
                <table style='width:100%; border-collapse:collapse; margin:18px 0; background-color:#F8FAFC; border:1px solid #E2E8F0; border-radius:10px; overflow:hidden; font-size:13.5px;'>
                    <tr style='border-bottom:1px solid #E2E8F0;'>
                        <td style='padding:10px 14px; color:#475569; font-weight:600;'>Paquete Activo:</td>
                        <td style='padding:10px 14px; color:#0F172A; font-weight:700;' align='right'>" . htmlspecialchars($nombreFirma) . "</td>
                    </tr>
                    <tr style='border-bottom:1px solid #E2E8F0;'>
                        <td style='padding:10px 14px; color:#475569; font-weight:600;'>Firmas Restantes:</td>
                        <td style='padding:10px 14px; color:#BE123C; font-weight:700;' align='right'>{$rem} firmas</td>
                    </tr>
                    <tr style='border-bottom:1px solid #E2E8F0;'>
                        <td style='padding:10px 14px; color:#475569; font-weight:600;'>Total Contratado:</td>
                        <td style='padding:10px 14px; color:#334155;' align='right'>{$tot} firmas</td>
                    </tr>
                    <tr>
                        <td style='padding:10px 14px; color:#475569; font-weight:600;'>Porcentaje Disponible:</td>
                        <td style='padding:10px 14px; color:#D97706; font-weight:700;' align='right'>{$pct}%</td>
                    </tr>
                </table>
                <p style='color:#334155; font-size:14px; line-height:1.6;'>
                    Para prevenir rechazos en el proceso de checkout y firma de clientes, gestiona la recarga del siguiente tramo en el proveedor mayorista.
                </p>
                <div style='text-align:center; margin-top:24px;'>
                    <a href='{$siteUrl}/admin.php#integraciones' style='background-color:#0284C7; color:#FFFFFF; text-decoration:none; padding:12px 24px; border-radius:8px; font-weight:700; display:inline-block; font-size:14px;'>
                        Abrir Telemetría en Consola Admin
                    </a>
                </div>
            ";
            MailService::sendEmail($destEmail, $subject, $htmlBody);
        } catch (\Throwable $eMail) {
            error_log("Error enviando alerta stock Correo: " . $eMail->getMessage());
        }
    }
}
