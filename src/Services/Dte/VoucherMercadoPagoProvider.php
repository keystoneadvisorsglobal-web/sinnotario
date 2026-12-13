<?php
/**
 * Proveedor Nativo: Comprobante de Pago Electrónico Mercado Pago + Gestión Manual Facturas SII
 * SinNotario.cl - Keystone Advisors SpA
 * Solución: SOL-0494
 *
 * Opera bajo el modelo oficial del SII (Resolución Exenta SII N° 176 de 2020):
 * "No emito Boleta de Ventas y Servicios cuando recibo un pago electrónico".
 * - Ventas B2C / Consumidor Final (Boleta): El comprobante electrónico (voucher) de Mercado Pago
 *   informado bajo Código 48 del RCV reemplaza legalmente a la Boleta Electrónica (DTE 39).
 * - Ventas con Factura Electrónica (DTE 33): Emite comprobante de recaudación inmediato con el ID
 *   de Mercado Pago y deja la orden en bandeja contable (PENDING_MANUAL_SII) para emisión manual
 *   en portal SII y rebaja mensual del Código 48 en el F29.
 */

namespace Services\Dte;

class VoucherMercadoPagoProvider implements DteProviderInterface {
    public function getProviderId(): string {
        return 'voucher_mp';
    }

    public function getProviderName(): string {
        return 'Voucher Mercado Pago (Res. Ex. SII N° 176/2020) + Facturas SII Manuales';
    }

    public function isEnabled(): bool {
        return true;
    }

    public function isSandbox(): bool {
        return false;
    }

    public function testConexion(): array {
        return [
            'success' => true,
            'message' => 'Modelo Voucher Electrónico SII (Res. Ex. N° 176/2020 — Código 48 RCV) activo sin dependencia de facturador externo',
            'latency_ms' => 1
        ];
    }

    public function emitirBoleta(array $receptor, array $items, int $montoTotal, array $extra = []): array {
        $extRef = trim((string)($extra['external_reference'] ?? ''));
        $mpPayId = trim((string)($extra['mp_payment_id'] ?? ''));
        $gateway = strtoupper(trim((string)($extra['gateway'] ?? 'MERCADO_PAGO')));
        $orderId = $extra['order_id'] ?? '';

        $pdfUrl = $extRef !== ''
            ? "/comprobante.php?ref=" . urlencode($extRef)
            : "/comprobante.php?order_id=" . urlencode((string)$orderId);

        // Si el pago fue por transferencia directa (ej. Khipu), no entra por Código 48 automático
        if ($gateway === 'KHIPU' || $gateway === 'TRANSFERENCIA') {
            return [
                'success' => true,
                'provider' => 'manual_sii',
                'tipo_dte' => 39,
                'tipo_dte_glosa' => 'Boleta Electrónica SII (Transferencia — Emisión Manual)',
                'folio' => $mpPayId ?: ($extRef ?: "ORD-{$orderId}"),
                'pdf_url' => $pdfUrl,
                'dte_xml_url' => '',
                'dte_status' => 'PENDING_MANUAL_SII',
                'raw_response' => [
                    'status' => 'PENDING_MANUAL_SII',
                    'normativa' => 'Transferencia bancaria requiere emisión manual en SII',
                    'receptor' => $receptor,
                    'total' => $montoTotal
                ],
                'error' => null
            ];
        }

        $folioVoucher = $mpPayId !== '' ? $mpPayId : ($extRef !== '' ? $extRef : "ORD-{$orderId}");

        return [
            'success' => true,
            'provider' => 'voucher_mp',
            'tipo_dte' => 48,
            'tipo_dte_glosa' => 'Comprobante de Pago Electrónico (Válido como Boleta — Res. Ex. SII N° 176/2020)',
            'folio' => $folioVoucher,
            'pdf_url' => $pdfUrl,
            'dte_xml_url' => '',
            'dte_status' => 'VOUCHER_MP_SII',
            'raw_response' => [
                'status' => 'VOUCHER_MP_SII',
                'normativa' => 'Resolución Exenta SII N° 176/2020 (Código 48 RCV)',
                'mp_payment_id' => $mpPayId,
                'external_reference' => $extRef,
                'receptor' => $receptor,
                'items' => $items,
                'total' => $montoTotal
            ],
            'error' => null
        ];
    }

    public function emitirFactura(array $receptor, array $items, int $montoNeto, int $montoIva, int $montoTotal, array $extra = []): array {
        $extRef = trim((string)($extra['external_reference'] ?? ''));
        $mpPayId = trim((string)($extra['mp_payment_id'] ?? ''));
        $orderId = $extra['order_id'] ?? '';

        $pdfUrl = $extRef !== ''
            ? "/comprobante.php?ref=" . urlencode($extRef)
            : "/comprobante.php?order_id=" . urlencode((string)$orderId);

        return [
            'success' => true,
            'provider' => 'manual_sii',
            'tipo_dte' => 33,
            'tipo_dte_glosa' => 'Factura Electrónica Afecta (Emisión Portal SII + Rebaja Cód. 48)',
            'folio' => null,
            'pdf_url' => $pdfUrl,
            'dte_xml_url' => '',
            'dte_status' => 'PENDING_MANUAL_SII',
            'raw_response' => [
                'status' => 'PENDING_MANUAL_SII',
                'normativa' => 'Emisión manual DTE 33 en SII y rebaja mensual Código 48 RCV',
                'mp_payment_id' => $mpPayId,
                'external_reference' => $extRef,
                'receptor' => $receptor,
                'neto' => $montoNeto,
                'iva' => $montoIva,
                'total' => $montoTotal
            ],
            'error' => null
        ];
    }

    public function consultarEstado(int $tipoDte, $folio): array {
        if ($tipoDte === 48) {
            return [
                'success' => true,
                'folio' => $folio,
                'estado_sii' => 'VOUCHER ELECTRÓNICO CÓD. 48 (RES. EX. SII 176/2020)',
                'glosa' => 'Informado automáticamente al SII por Mercado Pago Chile'
            ];
        }
        return [
            'success' => true,
            'folio' => $folio,
            'estado_sii' => !empty($folio) ? 'DTE 33 EMITIDO EN PORTAL SII' : 'PENDIENTE EMISIÓN CONTABLE EN PORTAL SII',
            'glosa' => 'Gestión contable directa en portal SII'
        ];
    }
}
