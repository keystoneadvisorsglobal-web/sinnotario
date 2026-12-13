<?php
/**
 * AccountingClosureService — Motor de Cierre Tributario Mensual SII (Pre-Cierre Día 25 + Delta F29)
 * SinNotario.cl - Keystone Advisors SpA
 * Solución: SOL-0495
 *
 * Implementa el flujo operativo-contable bajo Resolución Exenta SII N° 176/2020:
 * 1. PRE_25 (Días 01 al 25): Corte anticipado al día 25 para que el Contador valide y emita
 *    todas las Facturas Electrónicas (DTE 33) y Boletas manuales por transferencia (DTE 39)
 *    dentro del mismo mes tributario.
 * 2. DELTA_EOM (Días 26 al cierre de mes): Captura las operaciones de los últimos días del mes
 *    para completar la emisión de DTEs rezagados y cerrar la cifra exacta a rebajar del Código 48.
 * 3. FULL_MONTH (Días 01 al cierre de mes): Consolidado mensual 1:1 contra el Registro de Compras
 *    y Ventas (RCV) del SII y declaración de Formulario 29 (F29).
 */

class AccountingClosureService {

    /**
     * Normaliza el período YYYY-MM (por defecto mes actual)
     */
    public static function sanitizePeriod(?string $period): string {
        $p = trim((string)$period);
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $p)) {
            return $p;
        }
        return date('Y-m');
    }

    /**
     * Normaliza el modo de corte ('PRE_25', 'DELTA_EOM', 'FULL_MONTH')
     */
    public static function sanitizeCutMode(?string $cutMode): string {
        $m = strtoupper(trim((string)$cutMode));
        if (in_array($m, ['PRE_25', 'DELTA_EOM', 'FULL_MONTH'], true)) {
            return $m;
        }
        // Si hoy es día >= 26, sigue siendo útil mostrar PRE_25 o FULL_MONTH; por defecto PRE_25 según regla día 25
        return 'PRE_25';
    }

    /**
     * Retorna los rangos de fechas [start, end, label, short_label] de un período YYYY-MM y modo de corte
     */
    public static function getWindowBounds(string $periodYm, string $cutMode): array {
        $firstDayTs = strtotime($periodYm . '-01');
        $lastDayNum = (int)date('t', $firstDayTs);
        $lastDayStr = sprintf('%s-%02d', $periodYm, $lastDayNum);

        if ($cutMode === 'PRE_25') {
            return [
                'mode' => 'PRE_25',
                'start_date' => "{$periodYm}-01",
                'end_date' => "{$periodYm}-25",
                'start_dt' => "{$periodYm}-01 00:00:00",
                'end_dt' => "{$periodYm}-25 23:59:59",
                'label' => "Pre-Cierre Día 25 (01 al 25 de {$periodYm})",
                'short_label' => "Pre-Cierre 01–25"
            ];
        }

        if ($cutMode === 'DELTA_EOM') {
            return [
                'mode' => 'DELTA_EOM',
                'start_date' => "{$periodYm}-26",
                'end_date' => $lastDayStr,
                'start_dt' => "{$periodYm}-26 00:00:00",
                'end_dt' => "{$lastDayStr} 23:59:59",
                'label' => "Delta Fin de Mes (26 al {$lastDayNum} de {$periodYm})",
                'short_label' => "Delta 26–{$lastDayNum}"
            ];
        }

        return [
            'mode' => 'FULL_MONTH',
            'start_date' => "{$periodYm}-01",
            'end_date' => $lastDayStr,
            'start_dt' => "{$periodYm}-01 00:00:00",
            'end_dt' => "{$lastDayStr} 23:59:59",
            'label' => "Consolidado Mensual F29 (01 al {$lastDayNum} de {$periodYm})",
            'short_label' => "Mes Completo F29 (01–{$lastDayNum})"
        ];
    }

    /**
     * Lista los últimos períodos YYYY-MM disponibles en payment_orders + mes actual y anterior
     */
    public static function getAvailablePeriods(PDO $pdo): array {
        $periods = [
            date('Y-m'),
            date('Y-m', strtotime('first day of last month'))
        ];

        $stmt = $pdo->query("
            SELECT DISTINCT substr(COALESCE(updated_at, created_at), 1, 7) AS ym
            FROM payment_orders
            WHERE estado IN ('PAGADO', 'APROBADO', 'CONCILIADO')
              AND COALESCE(updated_at, created_at) IS NOT NULL
            ORDER BY ym DESC
            LIMIT 24
        ");
        if ($stmt) {
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $ym) {
                if (is_string($ym) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) {
                    $periods[] = $ym;
                }
            }
        }

        $periods = array_values(array_unique($periods));
        rsort($periods);
        return $periods;
    }

    /**
     * Clasifica un conjunto de órdenes pagadas en las cubetas contables SII y calcula la cuadratura F29
     */
    private static function analyzeOrders(array $orders): array {
        $facturasDte33 = [];
        $boletasManualesDte39 = [];
        $vouchersMpCod48 = [];

        $mpBrutoInformadoCod48 = 0;
        $mpNetoInformadoCod48 = 0;
        $mpIvaInformadoCod48 = 0;

        $rebajaCod48Bruto = 0;
        $rebajaCod48Neto = 0;
        $rebajaCod48Iva = 0;

        $facturasTotalBruto = 0;
        $facturasTotalNeto = 0;
        $facturasTotalIva = 0;
        $facturasPendientesCount = 0;
        $facturasEmitidasCount = 0;

        $boletasManualTotalBruto = 0;
        $boletasManualTotalNeto = 0;
        $boletasManualTotalIva = 0;
        $boletasManualPendientesCount = 0;
        $boletasManualEmitidasCount = 0;

        $vouchersTotalBruto = 0;
        $vouchersTotalNeto = 0;
        $vouchersTotalIva = 0;

        foreach ($orders as $ord) {
            $total = (int)($ord['monto_total'] ?? 0);
            $neto = (int)($ord['monto_neto'] ?: round($total / 1.19));
            $iva = max(0, $total - $neto);

            $docType = strtolower(trim((string)($ord['billing_doc_type'] ?? 'boleta')));
            $gateway = strtoupper(trim((string)($ord['gateway'] ?? 'MERCADO_PAGO')));
            $isElectronicVoucherGateway = !in_array($gateway, ['KHIPU', 'TRANSFERENCIA'], true);
            $isEmitted = (($ord['dte_status'] ?? '') === 'EMITTED' && !empty($ord['dte_folio']));

            $ord['_calc_neto'] = $neto;
            $ord['_calc_iva'] = $iva;
            $ord['_calc_total'] = $total;
            $ord['_effective_dt'] = $ord['effective_dt'] ?? ($ord['updated_at'] ?? $ord['created_at']);
            $ord['_is_mp_cod48'] = $isElectronicVoucherGateway;
            $ord['_is_emitted'] = $isEmitted;

            // Todo pago procesado por Mercado Pago es reportado por MP en el bolsón Código 48 del SII
            if ($isElectronicVoucherGateway) {
                $mpBrutoInformadoCod48 += $total;
                $mpNetoInformadoCod48 += $neto;
                $mpIvaInformadoCod48 += $iva;
            }

            if ($docType === 'factura') {
                $ord['_aplica_rebaja_cod48'] = $isElectronicVoucherGateway;
                $facturasDte33[] = $ord;
                $facturasTotalBruto += $total;
                $facturasTotalNeto += $neto;
                $facturasTotalIva += $iva;

                if ($isEmitted) {
                    $facturasEmitidasCount++;
                } else {
                    $facturasPendientesCount++;
                }

                if ($isElectronicVoucherGateway) {
                    $rebajaCod48Bruto += $total;
                    $rebajaCod48Neto += $neto;
                    $rebajaCod48Iva += $iva;
                }
            } else {
                // Venta con Boleta
                if ($isElectronicVoucherGateway) {
                    // Cubierta 100% por Voucher Mercado Pago (Res. Ex. SII N° 176/2020 — NO emitir boleta)
                    $vouchersMpCod48[] = $ord;
                    $vouchersTotalBruto += $total;
                    $vouchersTotalNeto += $neto;
                    $vouchersTotalIva += $iva;
                } else {
                    // Pago por transferencia / Khipu -> Requiere emitir Boleta Electrónica DTE 39 manual en SII
                    $boletasManualesDte39[] = $ord;
                    $boletasManualTotalBruto += $total;
                    $boletasManualTotalNeto += $neto;
                    $boletasManualTotalIva += $iva;
                    if ($isEmitted) {
                        $boletasManualEmitidasCount++;
                    } else {
                        $boletasManualPendientesCount++;
                    }
                }
            }
        }

        $netoPermaneceCod48Bruto = max(0, $mpBrutoInformadoCod48 - $rebajaCod48Bruto);
        $netoPermaneceCod48Neto = max(0, $mpNetoInformadoCod48 - $rebajaCod48Neto);
        $netoPermaneceCod48Iva = max(0, $mpIvaInformadoCod48 - $rebajaCod48Iva);

        $totalF29Bruto = $netoPermaneceCod48Bruto + $facturasTotalBruto + $boletasManualTotalBruto;
        $totalF29Neto = $netoPermaneceCod48Neto + $facturasTotalNeto + $boletasManualTotalNeto;
        $totalF29Iva = $netoPermaneceCod48Iva + $facturasTotalIva + $boletasManualTotalIva;

        return [
            'total_orders_count' => count($orders),
            'pending_actions_count' => $facturasPendientesCount + $boletasManualPendientesCount,
            'facturas_dte33' => [
                'items' => $facturasDte33,
                'count' => count($facturasDte33),
                'pendientes_count' => $facturasPendientesCount,
                'emitidas_count' => $facturasEmitidasCount,
                'neto' => $facturasTotalNeto,
                'iva' => $facturasTotalIva,
                'total' => $facturasTotalBruto
            ],
            'boletas_manuales_dte39' => [
                'items' => $boletasManualesDte39,
                'count' => count($boletasManualesDte39),
                'pendientes_count' => $boletasManualPendientesCount,
                'emitidas_count' => $boletasManualEmitidasCount,
                'neto' => $boletasManualTotalNeto,
                'iva' => $boletasManualTotalIva,
                'total' => $boletasManualTotalBruto
            ],
            'vouchers_mp_cod48' => [
                'items' => $vouchersMpCod48,
                'count' => count($vouchersMpCod48),
                'neto' => $vouchersTotalNeto,
                'iva' => $vouchersTotalIva,
                'total' => $vouchersTotalBruto
            ],
            'f29' => [
                'mp_informado_cod48_bruto' => $mpBrutoInformadoCod48,
                'mp_informado_cod48_neto' => $mpNetoInformadoCod48,
                'mp_informado_cod48_iva' => $mpIvaInformadoCod48,
                'rebaja_cod48_bruto' => $rebajaCod48Bruto,
                'rebaja_cod48_neto' => $rebajaCod48Neto,
                'rebaja_cod48_iva' => $rebajaCod48Iva,
                'permanece_cod48_bruto' => $netoPermaneceCod48Bruto,
                'permanece_cod48_neto' => $netoPermaneceCod48Neto,
                'permanece_cod48_iva' => $netoPermaneceCod48Iva,
                'total_f29_bruto' => $totalF29Bruto,
                'total_f29_neto' => $totalF29Neto,
                'total_f29_iva' => $totalF29Iva
            ]
        ];
    }

    /**
     * Construye el reporte completo del período seleccionado + matriz comparativa de los 3 cortes (01-25, 26-Fin, Mes F29)
     */
    public static function buildPeriodReport(PDO $pdo, ?string $periodYm = null, ?string $cutMode = null): array {
        $period = self::sanitizePeriod($periodYm);
        $mode = self::sanitizeCutMode($cutMode);

        $fullBounds = self::getWindowBounds($period, 'FULL_MONTH');
        $pre25Bounds = self::getWindowBounds($period, 'PRE_25');
        $deltaBounds = self::getWindowBounds($period, 'DELTA_EOM');
        $activeBounds = self::getWindowBounds($period, $mode);

        // Traer todas las órdenes pagadas del mes completo en una sola consulta preparada
        $stmt = $pdo->prepare("
            SELECT p.*,
                   COALESCE(p.updated_at, p.created_at) AS effective_dt,
                   c.razon_social AS empresa_razon, c.rut AS empresa_rut, c.giro AS empresa_giro,
                   c.direccion AS empresa_direccion, c.comuna AS empresa_comuna,
                   u.nombre AS usuario_nombre, u.apellido AS usuario_apellido, u.email AS usuario_email, u.rut AS usuario_rut,
                   d.codigo_verificacion AS doc_codigo, d.titulo AS doc_titulo
            FROM payment_orders p
            LEFT JOIN companies c ON p.company_id = c.id
            LEFT JOIN users u ON p.user_id = u.id
            LEFT JOIN documents d ON p.document_id = d.id
            WHERE p.estado IN ('PAGADO', 'APROBADO', 'CONCILIADO')
              AND COALESCE(p.updated_at, p.created_at) >= ?
              AND COALESCE(p.updated_at, p.created_at) <= ?
            ORDER BY COALESCE(p.updated_at, p.created_at) ASC, p.id ASC
        ");
        $stmt->execute([$fullBounds['start_dt'], $fullBounds['end_dt']]);
        $monthOrders = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $ordersPre25 = [];
        $ordersDelta = [];
        foreach ($monthOrders as $o) {
            $dt = (string)($o['effective_dt'] ?? '');
            if ($dt <= $pre25Bounds['end_dt']) {
                $ordersPre25[] = $o;
            } else {
                $ordersDelta[] = $o;
            }
        }

        $analysisPre25 = self::analyzeOrders($ordersPre25);
        $analysisDelta = self::analyzeOrders($ordersDelta);
        $analysisFull = self::analyzeOrders($monthOrders);

        $activeAnalysis = $mode === 'PRE_25'
            ? $analysisPre25
            : ($mode === 'DELTA_EOM' ? $analysisDelta : $analysisFull);

        // Consultar si existen empresas B2B con consumo postpago devengado por facturar
        $stPost = $pdo->query("
            SELECT id, rut, razon_social, giro, direccion, comuna, rep_legal_email, firmas_utilizadas, gasto_acumulado_periodo
            FROM companies
            WHERE modalidad_cobro = 'POSTPAGO' AND COALESCE(gasto_acumulado_periodo, 0) > 0
            ORDER BY gasto_acumulado_periodo DESC
        ");
        $postpagoPending = $stPost ? $stPost->fetchAll(PDO::FETCH_ASSOC) : [];

        // Datos del emisor
        $stSys = $pdo->query("SELECT key, value FROM system_settings WHERE key IN ('dte_emisor_rut', 'dte_emisor_razon_social')");
        $sysCfg = $stSys ? $stSys->fetchAll(PDO::FETCH_KEY_PAIR) : [];

        return [
            'period' => $period,
            'cut_mode' => $mode,
            'emisor_rut' => $sysCfg['dte_emisor_rut'] ?? '78.089.686-8',
            'emisor_razon' => $sysCfg['dte_emisor_razon_social'] ?? 'Keystone Advisors SpA',
            'generated_at' => date('Y-m-d H:i:s'),
            'active_bounds' => $activeBounds,
            'active' => $activeAnalysis,
            'windows' => [
                'PRE_25' => ['bounds' => $pre25Bounds, 'summary' => $analysisPre25],
                'DELTA_EOM' => ['bounds' => $deltaBounds, 'summary' => $analysisDelta],
                'FULL_MONTH' => ['bounds' => $fullBounds, 'summary' => $analysisFull],
            ],
            'postpago_b2b' => $postpagoPending
        ];
    }

    /**
     * Genera archivo CSV compatible nativamente con Microsoft Excel en español/Chile (UTF-8 BOM + separador ';')
     */
    public static function generateCsvContent(array $report): string {
        $fh = fopen('php://temp', 'r+');
        // BOM UTF-8 para apertura directa en Microsoft Excel sin corrupción de tildes ni eñes
        fwrite($fh, "\xEF\xBB\xBF");

        $act = $report['active'];
        $f29 = $act['f29'];
        $bounds = $report['active_bounds'];

        fputcsv($fh, ['ACTA DE CIERRE TRIBUTARIO Y CUADRATURA SII — SINNOTARIO.CL'], ';');
        fputcsv($fh, ['Sociedad Emisora', $report['emisor_razon'], 'RUT Emisor', $report['emisor_rut']], ';');
        fputcsv($fh, ['Período Tributario', $report['period'], 'Tramo Seleccionado', $bounds['label']], ';');
        fputcsv($fh, ['Rango Exacto UTC', $bounds['start_dt'] . ' al ' . $bounds['end_dt'], 'Generado el', $report['generated_at']], ';');
        fputcsv($fh, ['Normativa Aplicada', 'Resolución Exenta SII N° 176/2020 (No emito Boleta cuando recibo pago electrónico — Voucher MP Código 48)'], ';');
        fputcsv($fh, [], ';');

        // BLOQUE 0: CUADRATURA EJECUTIVA F29 Y REBAJA CÓDIGO 48
        fputcsv($fh, ['1. RESUMEN EJECUTIVO DE CUADRATURA RCV / FORMULARIO 29 (TRAMO SELECCIONADO)'], ';');
        fputcsv($fh, ['Concepto Tributario SII', 'Cant. Operaciones', 'Monto Neto (CLP)', 'IVA 19% (CLP)', 'Total Bruto (CLP)', 'Instrucción para el Contador'], ';');
        fputcsv($fh, [
            'A) Total Informado por Mercado Pago al SII (Bolsón Código 48 RCV)',
            count($act['vouchers_mp_cod48']['items']) + count(array_filter($act['facturas_dte33']['items'], fn($x) => !empty($x['_aplica_rebaja_cod48']))),
            $f29['mp_informado_cod48_neto'],
            $f29['mp_informado_cod48_iva'],
            $f29['mp_informado_cod48_bruto'],
            'Monto automático reportado por Mercado Pago Chile al SII'
        ], ';');
        fputcsv($fh, [
            'B) (-) REBAJA CÓDIGO 48 RCV (Ventas MP con Factura Electrónica DTE 33)',
            count(array_filter($act['facturas_dte33']['items'], fn($x) => !empty($x['_aplica_rebaja_cod48']))),
            -$f29['rebaja_cod48_neto'],
            -$f29['rebaja_cod48_iva'],
            -$f29['rebaja_cod48_bruto'],
            'REBAJAR ESTE MONTO DEL CÓDIGO 48 EN EL RCV SII ANTES DE DECLARAR EL F29 (Evita doble pago de IVA)'
        ], ';');
        fputcsv($fh, [
            'C) (=) Saldo Neto Vouchers Consumidor Final que permanece en Código 48',
            $act['vouchers_mp_cod48']['count'],
            $f29['permanece_cod48_neto'],
            $f29['permanece_cod48_iva'],
            $f29['permanece_cod48_bruto'],
            'NO emitir Boletas DTE 39 por estas ventas (el Voucher MP ya es la boleta legal)'
        ], ';');
        fputcsv($fh, [
            'D) (+) Facturas Electrónicas Afectas (DTE 33) del tramo',
            $act['facturas_dte33']['count'],
            $act['facturas_dte33']['neto'],
            $act['facturas_dte33']['iva'],
            $act['facturas_dte33']['total'],
            'Emitir en Portal SII (Pendientes: ' . $act['facturas_dte33']['pendientes_count'] . ' / Emitidas: ' . $act['facturas_dte33']['emitidas_count'] . ')'
        ], ';');
        fputcsv($fh, [
            'E) (+) Boletas Electrónicas Manuales (DTE 39 — Transferencias / Khipu)',
            $act['boletas_manuales_dte39']['count'],
            $act['boletas_manuales_dte39']['neto'],
            $act['boletas_manuales_dte39']['iva'],
            $act['boletas_manuales_dte39']['total'],
            'Emitir Boleta DTE 39 en SII solo por pagos vía transferencia no informados en Cód. 48'
        ], ';');
        fputcsv($fh, [
            'TOTAL VENTAS REALES E IVA DÉBITO FISCAL DEL TRAMO (C + D + E)',
            $act['total_orders_count'],
            $f29['total_f29_neto'],
            $f29['total_f29_iva'],
            $f29['total_f29_bruto'],
            'Base tributaria limpia 100% libre de duplicidad'
        ], ';');
        fputcsv($fh, [], ';');

        // BLOQUE COMPARATIVO MES COMPLETO (01-25 vs 26-FIN vs TOTAL MES)
        fputcsv($fh, ['2. COMPARATIVO MENSUAL DE CORTES (PRE-CIERRE DÍA 25 + DELTA FIN DE MES = CONSOLIDADO F29)'], ';');
        fputcsv($fh, ['Tramo del Mes', 'Órdenes Pagadas', 'Facturas DTE 33 (Pendientes)', 'Boletas Manuales DTE 39 (Pendientes)', 'Vouchers MP Cód. 48', 'Monto a Rebajar Cód. 48 (Bruto CLP)', 'Total Ventas Tramo (Bruto CLP)'], ';');
        foreach (['PRE_25', 'DELTA_EOM', 'FULL_MONTH'] as $wKey) {
            $w = $report['windows'][$wKey];
            $ws = $w['summary'];
            fputcsv($fh, [
                $w['bounds']['label'],
                $ws['total_orders_count'],
                $ws['facturas_dte33']['count'] . ' (' . $ws['facturas_dte33']['pendientes_count'] . ' pend.)',
                $ws['boletas_manuales_dte39']['count'] . ' (' . $ws['boletas_manuales_dte39']['pendientes_count'] . ' pend.)',
                $ws['vouchers_mp_cod48']['count'],
                $ws['f29']['rebaja_cod48_bruto'],
                $ws['f29']['total_f29_bruto']
            ], ';');
        }
        fputcsv($fh, [], ';');

        // BLOQUE 3: DETALLE DE FACTURAS ELECTRÓNICAS DTE 33 A EMITIR / REVISAR
        fputcsv($fh, ['3. NÓMINA DETALLADA DE FACTURAS ELECTRÓNICAS AFECTAS (DTE 33) DEL TRAMO'], ';');
        fputcsv($fh, [
            'Orden #', 'Fecha Pago', 'Pasarela', 'N° Operación MP', 'Referencia Interna',
            'RUT Receptor', 'Razón Social', 'Giro Comercial', 'Dirección', 'Comuna', 'Ciudad', 'Email Facturación',
            'Glosa / Servicio', 'Neto CLP', 'IVA 19% CLP', 'Total Bruto CLP',
            'Aplica Rebaja Cód. 48', 'Estado SII', 'Folio DTE 33 SII'
        ], ';');
        if (empty($act['facturas_dte33']['items'])) {
            fputcsv($fh, ['Sin facturas DTE 33 registradas en este tramo'], ';');
        } else {
            foreach ($act['facturas_dte33']['items'] as $fo) {
                $concepto = ($fo['payment_type'] === 'B2B_PACK')
                    ? ('Recarga Bolsa Firmas B2B ' . ($fo['pack_key'] ?? ''))
                    : ('Certificación Digital Documento ' . ($fo['doc_codigo'] ?: '#' . ($fo['document_id'] ?? '')));
                fputcsv($fh, [
                    $fo['id'],
                    $fo['_effective_dt'],
                    $fo['gateway'] ?: 'MERCADO_PAGO',
                    $fo['mp_payment_id'] ?: 'S/N',
                    $fo['external_reference'],
                    $fo['billing_rut'] ?: ($fo['empresa_rut'] ?? ''),
                    $fo['billing_razon_social'] ?: ($fo['empresa_razon'] ?? ''),
                    $fo['billing_giro'] ?: ($fo['empresa_giro'] ?? 'Servicios'),
                    $fo['billing_direccion'] ?: ($fo['empresa_direccion'] ?? ''),
                    $fo['billing_comuna'] ?: ($fo['empresa_comuna'] ?? ''),
                    $fo['billing_ciudad'] ?: 'Santiago',
                    $fo['billing_email'] ?: ($fo['usuario_email'] ?? ''),
                    $concepto,
                    $fo['_calc_neto'],
                    $fo['_calc_iva'],
                    $fo['_calc_total'],
                    !empty($fo['_aplica_rebaja_cod48']) ? 'SI (Rebajar de Cod. 48)' : 'NO (Transferencia)',
                    !empty($fo['_is_emitted']) ? 'EMITIDA EN SII' : 'PENDIENTE EMITIR EN SII',
                    $fo['dte_folio'] ?: ''
                ], ';');
            }
        }
        fputcsv($fh, [], ';');

        // BLOQUE 4: DETALLE DE BOLETAS MANUALES DTE 39 (SOLO TRANSFERENCIAS / KHIPU)
        fputcsv($fh, ['4. NÓMINA DE BOLETAS ELECTRÓNICAS MANUALES (DTE 39 — SOLO TRANSFERENCIAS / KHIPU NO INFORMADAS POR MP)'], ';');
        fputcsv($fh, [
            'Orden #', 'Fecha Pago', 'Pasarela', 'ID Transacción', 'Referencia Interna',
            'Cliente', 'RUT', 'Email', 'Neto CLP', 'IVA 19% CLP', 'Total Bruto CLP', 'Estado SII', 'Folio DTE 39 SII'
        ], ';');
        if (empty($act['boletas_manuales_dte39']['items'])) {
            fputcsv($fh, ['Sin pagos por transferencia directa en este tramo (0 boletas manuales requeridas)'], ';');
        } else {
            foreach ($act['boletas_manuales_dte39']['items'] as $bo) {
                $nom = trim(($bo['billing_razon_social'] ?? '') ?: (($bo['usuario_nombre'] ?? '') . ' ' . ($bo['usuario_apellido'] ?? '')));
                fputcsv($fh, [
                    $bo['id'],
                    $bo['_effective_dt'],
                    $bo['gateway'],
                    $bo['mp_payment_id'] ?: 'S/N',
                    $bo['external_reference'],
                    $nom ?: 'Consumidor Final',
                    $bo['billing_rut'] ?: ($bo['usuario_rut'] ?? ''),
                    $bo['billing_email'] ?: ($bo['usuario_email'] ?? ''),
                    $bo['_calc_neto'],
                    $bo['_calc_iva'],
                    $bo['_calc_total'],
                    !empty($bo['_is_emitted']) ? 'EMITIDA EN SII' : 'PENDIENTE EMITIR BOLETA SII',
                    $bo['dte_folio'] ?: ''
                ], ';');
            }
        }
        fputcsv($fh, [], ';');

        // BLOQUE 5: DETALLE DE VOUCHERS MERCADO PAGO (CÓDIGO 48 — NO EMITIR BOLETA)
        fputcsv($fh, ['5. RESPALDO DE VOUCHERS ELECTRÓNICOS MERCADO PAGO (CÓDIGO 48 RCV — RES. EX. SII 176/2020 — NO EMITIR BOLETA)'], ';');
        fputcsv($fh, [
            'Orden #', 'Fecha Pago', 'N° Operación Mercado Pago (Voucher SII)', 'Referencia Interna',
            'Cliente', 'Email', 'Folio Trámite', 'Neto CLP', 'IVA 19% CLP', 'Total Bruto CLP', 'Estado Tributario'
        ], ';');
        if (empty($act['vouchers_mp_cod48']['items'])) {
            fputcsv($fh, ['Sin vouchers consumidor final en este tramo'], ';');
        } else {
            foreach ($act['vouchers_mp_cod48']['items'] as $vo) {
                $nom = trim(($vo['billing_razon_social'] ?? '') ?: (($vo['usuario_nombre'] ?? '') . ' ' . ($vo['usuario_apellido'] ?? '')));
                fputcsv($fh, [
                    $vo['id'],
                    $vo['_effective_dt'],
                    $vo['mp_payment_id'] ?: $vo['external_reference'],
                    $vo['external_reference'],
                    $nom ?: 'Consumidor Final',
                    $vo['billing_email'] ?: ($vo['usuario_email'] ?? ''),
                    $vo['doc_codigo'] ?: '-',
                    $vo['_calc_neto'],
                    $vo['_calc_iva'],
                    $vo['_calc_total'],
                    'CUBIERTO AUTOMÁTICAMENTE POR VOUCHER MP CÓD. 48 (NO EMITIR BOLETA)'
                ], ';');
            }
        }

        rewind($fh);
        $csv = stream_get_contents($fh);
        fclose($fh);
        return (string)$csv;
    }
}
